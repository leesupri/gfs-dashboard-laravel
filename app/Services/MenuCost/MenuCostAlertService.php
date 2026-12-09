<?php

namespace App\Services\MenuCost;

use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertItem;
use App\Models\MenuCostRecipientGroup;
use App\Models\StaffUser;
use App\Services\Reports\ItemEngineeringReport;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alert GENERATION: turns already-calculated Menu Engineering rows into immutable alert
 * snapshots. It never queries Quinos and never sends anything; delivery is
 * MenuCostAlertDispatcher's job, so other channels can be added later without touching this.
 */
class MenuCostAlertService
{
    /** Preview tokens live this long (seconds). */
    public const PREVIEW_TTL = 1800;

    /** Most items one manual alert may hold. */
    public const MAX_ITEMS = 200;

    public function __construct(
        private MenuCostEvaluator $evaluator,
        private MenuCostSnapshots $snapshots,
    ) {
    }

    /**
     * Evaluate rows against the policies and the previous verified snapshot (before today).
     *
     * @return array<int, array> item id => evaluation
     */
    public function evaluateRows(iterable $rows, int $priceLevel, string $basis, ?CarbonInterface $now = null): array
    {
        $rows = collect($rows);
        $before = ($now ?? now())->copy()->timezone(config('app.timezone'))->startOfDay();
        $previous = $this->snapshots->previousVerified($rows->pluck('id')->all(), $priceLevel, $basis, $before);
        $out = [];
        foreach ($rows as $r) {
            $out[$r['id']] = $this->evaluator->evaluate($r, $priceLevel, $previous[$r['id']] ?? null);
        }

        return $out;
    }

    /**
     * Snapshot payload of the given rows (what is stored and e-mailed). Pure: uses only the rows.
     *
     * @param  array  $f  the Item Engineering filters the rows were calculated with
     */
    public function payload(Collection $rows, array $evals, array $f, ?array $period, CarbonInterface $calculatedAt): array
    {
        $items = [];
        foreach ($rows as $r) {
            $e = $evals[$r['id']];
            $withSales = $period !== null;
            $items[] = [
                'item_id'      => (int) $r['id'],
                'item_code'    => (string) $r['code'],
                'item_name'    => (string) $r['name'],
                'department'   => (string) $r['department'],
                'category'     => (string) $r['category'],
                'price'        => round((float) $r['price'], 2),
                'price_source' => $e['price_source'],
                'cost_source'  => $e['cost_source'],
                'cost'         => $e['complete'] ? round((float) $r['cost'], 4) : ((float) $r['cost'] > 0 ? round((float) $r['cost'], 4) : null),
                'cost_pct'     => $e['complete'] && $r['costPct'] !== null ? round((float) $r['costPct'], 2) : null,
                // Financial figures only from a verified cost (the report leaves them null otherwise).
                'margin'       => $e['complete'] && $r['margin'] !== null ? round((float) $r['margin'], 2) : null,
                'cm_unit'      => $e['complete'] && $withSales && $r['qty'] > 0 && $r['cmUnit'] !== null ? round((float) $r['cmUnit'], 2) : null,
                'qty'          => $withSales ? round((float) $r['qty'], 3) : null,
                'net_sales'    => $withSales ? round((float) $r['net'], 2) : null,
                'cm_total'     => $e['complete'] && $withSales && $r['cmTotal'] !== null ? round((float) $r['cmTotal'], 2) : null,
                'cost_at_sale' => $r['quinosCost'] === null ? null : round((float) $r['quinosCost'], 4),
                'class'        => $r['class'],
                'severity'     => $e['severity'],
                'complete'     => $e['complete'],
                'reasons'      => $e['reasons'],
                'thresholds'   => $e['thresholds'],
                'previous'     => $e['change'] ? $e['change'] + [] : null,
                'ingredients'  => MenuCostEvaluator::ingredients($r),
            ];
        }
        $rank = MenuCostAlert::SEVERITY_RANK;
        usort($items, fn ($a, $b) => [$rank[$b['severity']], $b['cost_pct'] ?? -1] <=> [$rank[$a['severity']], $a['cost_pct'] ?? -1]);

        return [
            'items'         => $items,
            'period'        => $period ? [$period[0]->toDateString(), $period[1]->toDateString()] : null,
            'calculated_at' => $calculatedAt->toIso8601String(),
            'price_level'   => (int) $f['price_level'],
            'cost_basis'    => (string) $f['basis'],
            'scope'         => (string) $f['scope'],
            'severity'      => MenuCostAlert::highest(array_column($items, 'severity')),
            'summary'       => self::summarise($items),
        ];
    }

    /** KPI figures of a set of item snapshots. */
    public static function summarise(array $items): array
    {
        $complete = array_filter($items, fn ($i) => $i['complete']);
        $pcts = array_filter(array_column($complete, 'cost_pct'), fn ($v) => $v !== null);
        $count = fn (string $sev) => count(array_filter($items, fn ($i) => $i['severity'] === $sev));

        return [
            'items'         => count($items),
            'critical'      => $count('critical'),
            'high'          => $count('high'),
            'warning'       => $count('warning'),
            'data_issue'    => $count('data_issue'),
            'negative'      => count(array_filter($complete, fn ($i) => $i['margin'] !== null && $i['margin'] < 0)),
            'increased'     => count(array_filter($items, fn ($i) => in_array('cost_increase', $i['reasons'], true))),
            'avg_cost_pct'  => $pcts ? round(array_sum($pcts) / count($pcts), 2) : null,
            'max_cost_pct'  => $pcts ? max($pcts) : null,
            'qty'           => array_sum(array_map(fn ($i) => (float) ($i['qty'] ?? 0), $items)),
            'cm_total'      => array_sum(array_map(fn ($i) => (float) ($i['cm_total'] ?? 0), $items)),
            'fallback'      => count(array_filter($items, fn ($i) => $i['price_source'] === 'price1_fallback')),
        ];
    }

    /** Keep a preview for the confirmation step, so sending needs no second Quinos query. */
    public function storePreview(array $payload, int $staffId): string
    {
        $token = Str::random(40);
        Cache::put('menu-cost-preview:' . $token, ['staff' => $staffId, 'payload' => $payload], self::PREVIEW_TTL);

        return $token;
    }

    /** The preview stored by this staff member, or null when unknown, expired or someone else's. */
    public function preview(string $token, int $staffId): ?array
    {
        if (!preg_match('/^[A-Za-z0-9]{40}$/', $token)) {
            return null;
        }
        $data = Cache::get('menu-cost-preview:' . $token);

        return is_array($data) && (int) ($data['staff'] ?? 0) === $staffId ? $data['payload'] : null;
    }

    public function forgetPreview(string $token): void
    {
        Cache::forget('menu-cost-preview:' . $token);
    }

    /**
     * Recipient snapshot of chosen groups (only active groups with addresses).
     *
     * @param  Collection<int, MenuCostRecipientGroup>  $groups
     */
    public static function recipientSnapshot(Collection $groups): array
    {
        return $groups->map(fn (MenuCostRecipientGroup $g) => [
            'group_id' => $g->id, 'key' => $g->key, 'name' => $g->name, 'emails' => $g->addresses(),
        ])->filter(fn ($g) => $g['emails'] !== [])->values()->all();
    }

    /**
     * Store an alert and its item snapshots. Status starts as draft; the dispatcher sends it.
     *
     * @param  string  $type    single, batch, digest, detection
     * @param  string  $source  manual, schedule
     */
    public function create(array $payload, string $type, string $source, ?StaffUser $sender, array $recipients, ?string $notes): MenuCostAlert
    {
        return DB::connection('mysql')->transaction(function () use ($payload, $type, $source, $sender, $recipients, $notes) {
            $alert = MenuCostAlert::create([
                'type'            => $type,
                'source'          => $source,
                'severity'        => $payload['severity'],
                'sender_staff_id' => $sender?->id,
                'sender_name'     => $sender ? mb_substr((string) $sender->name, 0, 100) : 'System',
                'subject'         => 'pending',
                'period_from'     => $payload['period'][0] ?? null,
                'period_to'       => $payload['period'][1] ?? null,
                'calculated_at'   => $payload['calculated_at'],
                'price_level'     => $payload['price_level'],
                'cost_basis'      => $payload['cost_basis'],
                'scope'           => $payload['scope'],
                'item_count'      => count($payload['items']),
                'summary'         => $payload['summary'],
                'recipients'      => $recipients,
                'notes'           => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 2000) : null,
                'delivery_status' => 'draft',
                'workflow_status' => 'open',
            ]);
            $reference = 'MCA-' . $alert->created_at->format('ymd') . '-' . str_pad((string) $alert->id, 5, '0', STR_PAD_LEFT);
            $alert->forceFill([
                'reference' => $reference,
                'subject'   => self::subject($type, $payload['severity'], $payload['items'], $reference),
            ])->save();

            foreach ($payload['items'] as $i) {
                MenuCostAlertItem::create(['alert_id' => $alert->id] + $i);
            }

            return $alert;
        });
    }

    /** E-mail subject, e.g. "[GFS] Critical · Menu cost alert · Bread · MCA-261209-00012". */
    public static function subject(string $type, string $severity, array $items, ?string $reference = null): string
    {
        $what = match ($type) {
            'digest'    => 'Menu cost digest · ' . count($items) . ' ' . Str::plural('item', count($items)),
            'detection' => 'Menu cost changes · ' . count($items) . ' ' . Str::plural('item', count($items)),
            default     => count($items) === 1
                ? 'Menu cost alert · ' . Str::limit((string) ($items[0]['item_name'] ?? 'item'), 60, '…')
                : 'Menu cost alert · ' . count($items) . ' items',
        };

        return Str::limit('[GFS] ' . (MenuCostAlert::SEVERITIES[$severity] ?? ucfirst($severity)) . ' · ' . $what
            . ($reference ? ' · ' . $reference : ''), 200, '…');
    }

    /** Price source label for screens and e-mails. */
    public static function priceSourceLabel(string $source): string
    {
        return $source === 'price1_fallback' ? 'Price 1 (fallback: no Price 2)' : 'Price ' . substr($source, 5);
    }

    /** "warning 45% · high 60%" with the thresholds' own precision (45,5% stays 45,5%). */
    public static function thresholdLabel(?array $th): string
    {
        $f = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 1, ',', '.'), '0'), ',') . '%';

        return 'warning ' . $f($th['warning'] ?? null) . ' · high ' . $f($th['high'] ?? null);
    }

    /** Short cost source label next to a cost figure. */
    public static function costSourceShort(?string $source): string
    {
        return [
            'recipe'            => 'recipe cost',
            'recipe_incomplete' => 'recipe incomplete',
            'inventory_average' => 'avg cost · reference',
            'purchase_price'    => 'purchase price · reference',
            'last_purchase'     => 'last purchase · reference',
            'unknown'           => 'no cost data',
        ][$source ?? ''] ?? 'recipe cost';
    }

    /** Cost text: a verified cost, an unverified reference cost with "*", or n/a. */
    public static function costText(?float $cost, bool $complete): string
    {
        if ($cost === null || (!$complete && $cost <= 0)) {
            return 'n/a';
        }

        return number_format($cost, $cost < 100 ? 2 : 0, ',', '.') . ($complete ? '' : '*');
    }

    /** Rupiah for e-mails: "Rp 39.130", "-Rp 19.331"; "—" when unknown. */
    public static function rupiah(?float $value, int $decimals = 0): string
    {
        if ($value === null) {
            return '—';
        }
        $negative = round($value, $decimals) < 0;

        return ($negative ? '-' : '') . 'Rp ' . number_format(abs($value), $decimals, ',', '.');
    }

    /** Cost in Rupiah with the costText rules: verified, unverified with "*", or n/a. */
    public static function costRupiah(?float $cost, bool $complete): string
    {
        if ($cost === null || (!$complete && $cost <= 0)) {
            return 'n/a';
        }

        return self::rupiah($cost, $cost < 100 ? 2 : 0) . ($complete ? '' : '*');
    }

    public static function classLabel(?string $class): string
    {
        return $class ? (ItemEngineeringReport::CLASSES[$class] ?? $class) : '—';
    }
}
