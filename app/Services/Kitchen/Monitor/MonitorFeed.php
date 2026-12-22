<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The Live Kitchen Monitor's data (phase3-implementation.md, 2, 4 and 7), built from the
 * APPLICATION database only. No method here opens a Quinos connection: any number of screens
 * polling this feed adds no Quinos query (the collector alone reads Quinos).
 *
 * Cards are one Quinos kitchen order (one send) at one station: a bill sent three times gives
 * three cards, each showing which send it is, so additional orders stay tied to their bill.
 *
 * Item states at `now`: cancelled (Quinos voidQuantity or a voided bill, confirmed), acknowledged,
 * scheduled (display eligibility in the future), untimed (timing outside coverage or unknown: no
 * threshold applies), normal, warning, overdue (time since display eligibility).
 */
final class MonitorFeed
{
    public const STATE_ORDER = ['overdue' => 6, 'warning' => 5, 'normal' => 4, 'untimed' => 3, 'scheduled' => 2, 'acknowledged' => 1, 'cancelled' => 0];

    public function __construct(private readonly KitchenSettings $settings)
    {
    }

    /**
     * @param list<int> $stationIds stations the viewer may see (already checked server-side)
     * @param array{q?: ?string, station?: ?int, unassigned?: bool, ack_station_ids?: list<int>, viewer_id?: int, links?: array<string, bool>} $opt
     * @return array<string, mixed>
     */
    public function build(array $stationIds, array $opt, string $now): array
    {
        $nowC = Carbon::parse($now);
        $windowStart = $nowC->copy()->subHours($this->settings->get('monitor.window_hours'))->format('Y-m-d H:i:s');
        $ackStart = $nowC->copy()->subMinutes($this->settings->get('monitor.acknowledged_visible_minutes'))->format('Y-m-d H:i:s');
        $keys = $stationIds;
        if ($opt['unassigned'] ?? false) {
            $keys[] = WorkItem::UNASSIGNED;
        }
        $stations = Station::query()->whereIn('id', $stationIds)->orderBy('sort_order')->orderBy('name')->get()->keyBy('id');
        $thresholds = [];
        foreach ($stationIds as $sid) {
            $thresholds[$sid] = $this->settings->thresholds($sid);
        }
        $thresholds[0] = $this->settings->thresholds(null);

        $items = $keys === [] ? collect() : WorkItem::query()->whereIn('station_key', $keys)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'pending')->where('eligible_at', '>=', $windowStart))
                ->orWhere(fn ($q) => $q->where('status', 'acknowledged')->where('acknowledged_at', '>=', $ackStart)))
            ->where(fn ($q) => $q->where('assignment', '!=', 'ignored'))
            ->orderBy('eligible_at')->orderBy('id')->get();

        $lines = SourceLine::query()->whereIn('id', $items->pluck('source_line_id')->unique())->get()->keyBy('id');
        // A line sent before the window (an old send first observed late, e.g. a development backfill) is not current work.
        $items = $items->filter(function (WorkItem $w) use ($lines, $windowStart) {
            $l = $lines->get($w->source_line_id);

            return $l !== null && ($l->source_created_at === null || $l->source_created_at->format('Y-m-d H:i:s') >= $windowStart || $w->status === 'acknowledged');
        });
        $orders = SourceOrder::query()->whereIn('id', $items->pluck('source_order_id')->filter()->unique())->get()->keyBy('id');
        $links = LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'remark'])
            ->get(['source_line_id', 'sales_line_snapshot_id', 'link_kind', 'confidence']);
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->pluck('sales_line_snapshot_id')->unique())
            ->get(['id', 'quinos_sales_line_id', 'quinos_sales_id', 'quinos_item_id', 'quantity', 'void_quantity', 'void_reason', 'source_void_at', 'presence'])->keyBy('id');
        $billIds = $orders->pluck('quinos_sales_id_at_send')->merge($sales->pluck('quinos_sales_id'))->filter()->unique();
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $billIds)->get(['quinos_sales_id', 'table_name', 'void_check', 'void_reason', 'closed'])->keyBy('quinos_sales_id');
        $sends = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $orders->pluck('quinos_sales_id_at_send')->unique())
            ->orderBy('source_created_at')->orderBy('id')->get(['id', 'quinos_kitchen_order_id', 'quinos_sales_id_at_send', 'order_no', 'source_created_at'])
            ->groupBy('quinos_sales_id_at_send');
        $orderBill = $sends->flatten()->mapWithKeys(fn ($o) => [(int) $o->id => (int) $o->quinos_sales_id_at_send]);
        $voidSends = SourceLine::query()->whereIn('source_order_id', $orderBill->keys())->where('quantity_sent', '<', 0)
            ->get(['source_order_id', 'description', 'quantity_sent'])->groupBy(fn ($l) => $orderBill[(int) $l->source_order_id] ?? 0);
        $staff = StaffUser::query()->whereIn('id', $items->pluck('acknowledged_by')->filter()->unique())->pluck('name', 'id');
        $linkBy = $links->groupBy('source_line_id');

        // ── Item views ───────────────────────────────────────────────────────────────
        $ackable = array_flip($opt['ack_station_ids'] ?? []);
        $views = [];
        foreach ($items as $w) {
            $l = $lines->get($w->source_line_id);
            $itemLink = $linkBy->get($l->id)?->firstWhere('link_kind', 'item');
            $remarkLink = $linkBy->get($l->id)?->firstWhere('link_kind', 'remark');
            $s = $itemLink ? $sales->get($itemLink->sales_line_snapshot_id) : null;
            $void = self::voidState($l, $s, $s ? $bills->get($s->quinos_sales_id) : ($l->source_order_id ? $bills->get($orders->get($l->source_order_id)?->quinos_sales_id_at_send) : null), $itemLink !== null);
            $state = $this->state($w, $void, $nowC, $thresholds[$w->station_key] ?? $thresholds[0]);
            $views[$w->id] = [
                'id' => $w->id, 'line' => $l, 'w' => $w, 'sales_line' => $remarkLink?->sales_line_snapshot_id ?? $itemLink?->sales_line_snapshot_id,
                'kind' => $remarkLink !== null ? 'instruction' : 'item',
                'view' => [
                    'work_item_id' => $w->id, 'source_line_id' => $l->id, 'quinos_line_id' => (int) $l->quinos_kitchen_order_line_id,
                    'description' => $l->description, 'quantity_sent' => (float) $l->quantity_sent, 'quantity_effective' => $void['effective'],
                    'void' => $void, 'modifiers' => self::modifiers($l->modifiers_raw), 'kind' => $remarkLink !== null ? 'instruction' : 'item',
                    'eligible_at' => $w->eligible_at?->toIso8601String(), 'timing_basis' => $w->timing_basis, 'prep_delay_seconds' => $w->prep_delay_seconds,
                    'sent_at' => $l->source_created_at?->toIso8601String(), 'state' => $state,
                    'routing' => ['status' => $w->routing_status, 'class' => $w->routing_class, 'note' => $w->routing_note,
                        'uncertain' => $w->assignment !== 'mapped' || $w->routing_class !== 'inferred' || $w->routing_note !== null],
                    'ack' => $w->status === 'acknowledged' ? ['by' => $staff[$w->acknowledged_by] ?? ('staff #' . $w->acknowledged_by),
                        'at' => $w->acknowledged_at?->toIso8601String(), 'mine' => (int) $w->acknowledged_by === (int) ($opt['viewer_id'] ?? 0)] : null,
                    'quinos_completed_at' => $l->source_completed_at?->toIso8601String(),
                    'ackable' => $w->status === 'pending' && $void['state'] !== 'full' && $void['state'] !== 'bill_void'
                        && $w->station_key !== WorkItem::UNASSIGNED && isset($ackable[$w->station_key]),
                    'children' => [], 'instructions' => [],
                ],
            ];
        }

        // ── Cards: one send at one station; children and instructions nest under their item ──
        $cards = [];
        foreach ($views as $id => $v) {
            $key = ($v['w']->source_order_id ?? 0) . '-' . $v['w']->station_key;
            $cards[$key]['ids'][] = $id;
        }
        $out = [];
        foreach ($cards as $key => $c) {
            $members = array_map(fn ($id) => $views[$id], $c['ids']);
            $byQuinosLine = [];
            foreach ($members as $m) {
                $byQuinosLine[(int) $m['line']->quinos_kitchen_order_line_id] = $m['id'];
            }
            $itemBySales = [];
            foreach ($members as $m) {
                if ($m['kind'] === 'item' && $m['sales_line'] !== null && $m['line']->quinos_parent_line_id === null) {
                    $itemBySales[$m['sales_line']] ??= $m['id'];
                }
            }
            $nested = [];
            foreach ($members as $m) {
                $parent = $m['line']->quinos_parent_line_id !== null ? ($byQuinosLine[(int) $m['line']->quinos_parent_line_id] ?? null) : null;
                if ($parent === null && $m['kind'] === 'instruction' && $m['sales_line'] !== null) {
                    $parent = $itemBySales[$m['sales_line']] ?? null;
                }
                if ($parent !== null && $parent !== $m['id']) {
                    $nested[$m['id']] = $parent;
                }
            }
            $top = [];
            foreach ($members as $m) {
                if (! isset($nested[$m['id']])) {
                    $top[$m['id']] = $m['view'];
                }
            }
            foreach ($members as $m) {
                if (isset($nested[$m['id']]) && isset($top[$nested[$m['id']]])) {
                    $child = $m['view'];
                    $child['ackable'] = false;   // acknowledged with its item
                    $top[$nested[$m['id']]][$m['kind'] === 'instruction' ? 'instructions' : 'children'][] = $child;
                } elseif (isset($nested[$m['id']])) {
                    $top[$m['id']] = $m['view'];   // parent outside this card (deeper nesting): stays on its own
                }
            }
            $first = $members[0]['w'];
            $order = $first->source_order_id ? $orders->get($first->source_order_id) : null;
            $card = $this->card($key, $first->station_key, $stations->get($first->station_key), $order, array_values($top), $sends, $bills, $voidSends, $opt['links'] ?? []);
            $out[] = $card;
        }

        $out = $this->filter($out, $opt);
        usort($out, static fn ($a, $b) => [self::STATE_ORDER[$b['state']] >= 3 ? 1 : 0, $a['eligible_at'] ?? ''] <=> [self::STATE_ORDER[$a['state']] >= 3 ? 1 : 0, $b['eligible_at'] ?? '']);
        $max = (int) config('kitchen.monitor.max_cards', 200);

        $counts = [];
        foreach ([...$stationIds, ...(($opt['unassigned'] ?? false) ? [0] : [])] as $sid) {
            $counts[$sid] = array_fill_keys(['waiting', 'normal', 'warning', 'overdue', 'untimed', 'scheduled', 'acknowledged', 'cancelled'], 0);
        }
        foreach ($views as $v) {
            $sk = $v['w']->station_key;
            if (! isset($counts[$sk])) {
                continue;
            }
            $st = $v['view']['state'];
            $counts[$sk][$st]++;
            $counts[$sk]['waiting'] += (int) in_array($st, ['normal', 'warning', 'overdue', 'untimed'], true);
        }

        $content = [
            'stations' => array_values(array_map(fn ($sid) => [
                'id' => $sid, 'code' => $stations->get($sid)?->code, 'name' => $stations->get($sid)?->name, 'thresholds' => $thresholds[$sid],
                'counts' => $counts[$sid] ?? [], 'screen_seen_at' => self::screenSeen($sid),
            ], $stationIds)),
            'unassigned' => ($opt['unassigned'] ?? false) ? ['counts' => $counts[0]] : null,
            'cards' => array_slice($out, 0, $max),
            'truncated' => count($out) > $max,
            'card_total' => count($out),
        ];

        return $content + [
            'version' => sha1(json_encode($content)),
            'server_time' => $nowC->toIso8601String(),
            'health' => $this->health($nowC),
            'settings' => ['refresh_seconds' => $this->settings->get('monitor.refresh_seconds'),
                'hidden_refresh_seconds' => $this->settings->get('monitor.hidden_refresh_seconds'), 'default_thresholds' => $thresholds[0]],
        ];
    }

    /** Monitoring health shown on every screen: collection, coverage, configuration evidence. */
    public function health(Carbon $now): array
    {
        $global = CollectorState::query()->find(CollectorStateRepository::GLOBAL);
        $last = $global?->last_success_at;
        $age = $last === null ? null : (int) $now->diffInSeconds($last, true);
        $maxLag = (int) config('kitchen.collector.coverage_max_lag_seconds', 300);
        $state = match (true) {
            $last === null => 'unavailable',
            $age <= 30 => 'live',
            $age <= $maxLag => 'delayed',
            default => 'stale',
        };
        $period = CoveragePeriod::query()->where('stream', KitchenSync::LINES)->orderByDesc('covered_from')->first(['covered_from', 'covered_to', 'ended_reason']);
        $config = (new ConfigTimeline())->freshness($this->settings->get('routing.stale_after_seconds'), $now->format('Y-m-d H:i:s'));

        return [
            'collector' => ['state' => $state, 'last_success_at' => $last?->toIso8601String(), 'age_seconds' => $age,
                'last_error_code' => $global?->last_error_code, 'enabled' => (bool) config('kitchen.collector.enabled')],
            'coverage' => ['covered' => $period !== null && $period->covered_to === null && $state !== 'stale' && $state !== 'unavailable',
                'since' => $period?->covered_from?->toIso8601String(), 'ended_at' => $period?->covered_to?->toIso8601String(), 'ended_reason' => $period?->ended_reason],
            'config' => ['state' => $config['state'], 'last_success_at' => $config['last_success_at'] ? Carbon::parse($config['last_success_at'])->toIso8601String() : null],
        ];
    }

    /** Record that a station screen polled (cache only, at most every 15 s per station). */
    public static function screenPolled(int $stationId, string $now): void
    {
        $key = "kitchen.monitor.seen.{$stationId}";
        $prev = Cache::get($key);
        if ($prev === null || Carbon::parse($now)->diffInSeconds(Carbon::parse($prev), true) >= 15) {
            Cache::put($key, $now, 3600);
        }
    }

    public static function screenSeen(int $stationId): ?string
    {
        $v = Cache::get("kitchen.monitor.seen.{$stationId}");

        return $v === null ? null : Carbon::parse($v)->toIso8601String();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @return array{state: string, effective: ?float, voided: float, evidence: string, reason: ?string} */
    public static function voidState(SourceLine $l, ?SalesLineSnapshot $s, ?BillSnapshot $bill, bool $linked): array
    {
        $sent = (float) $l->quantity_sent;
        if ($bill?->void_check) {
            return ['state' => 'bill_void', 'effective' => 0.0, 'voided' => $sent, 'evidence' => 'confirmed', 'reason' => $bill->void_reason];
        }
        if (! $linked || $s === null) {
            return ['state' => 'unavailable', 'effective' => null, 'voided' => 0.0, 'evidence' => 'unavailable',
                'reason' => 'No sales-line link: voids cannot be detected for this line.'];
        }
        $effective = max(0.0, $s->effectiveQuantity());
        $state = match (true) {
            $effective <= 0 => 'full',
            $effective < $sent => 'partial',
            default => 'none',
        };

        return ['state' => $state, 'effective' => $effective, 'voided' => (float) $s->void_quantity, 'evidence' => 'confirmed', 'reason' => $s->void_reason];
    }

    private function state(WorkItem $w, array $void, Carbon $now, array $t): string
    {
        if (in_array($void['state'], ['full', 'bill_void'], true)) {
            return 'cancelled';
        }
        if ($w->status === 'acknowledged') {
            return 'acknowledged';
        }
        if ($w->eligible_at === null || in_array($w->timing_basis, ['outside_coverage', 'unavailable'], true)) {
            return $w->eligible_at !== null && $w->eligible_at->gt($now) ? 'scheduled' : 'untimed';
        }
        if ($w->eligible_at->gt($now)) {
            return 'scheduled';
        }
        $elapsed = (int) $w->eligible_at->diffInSeconds($now, true);

        return match (true) {
            $elapsed >= $t['overdue'] => 'overdue',
            $elapsed >= $t['warning'] => 'warning',
            default => 'normal',
        };
    }

    private function card(string $key, int $stationKey, ?Station $station, ?SourceOrder $order, array $items, Collection $sends, Collection $bills, Collection $voidSends, array $links): array
    {
        $bill = $order?->quinos_sales_id_at_send;
        $siblings = $bill ? ($sends->get($bill) ?? collect()) : collect();
        $seq = $order ? $siblings->search(fn ($o) => $o->id === $order->id) : false;
        $billNow = $bill ? $bills->get($bill) : null;
        $flat = [];
        foreach ($items as $i) {
            $flat[] = $i;
            foreach ([...$i['children'], ...$i['instructions']] as $c) {
                $flat[] = $c;
            }
        }
        $states = array_map(static fn ($i) => $i['state'], $flat);
        $pending = array_filter($states, static fn ($s) => ! in_array($s, ['acknowledged', 'cancelled'], true));
        $worst = 'cancelled';
        foreach ($pending === [] ? $states : $pending as $s) {
            if (self::STATE_ORDER[$s] > self::STATE_ORDER[$worst]) {
                $worst = $s;
            }
        }
        $eligible = array_filter(array_map(static fn ($i) => $i['eligible_at'], $flat));
        sort($eligible);

        return [
            'key' => $key,
            'station' => $station ? ['id' => $station->id, 'code' => $station->code, 'name' => $station->name] : null,
            'unassigned' => $stationKey === WorkItem::UNASSIGNED,
            'order' => $order ? [
                'id' => $order->id, 'quinos_kitchen_order_id' => (int) $order->quinos_kitchen_order_id, 'order_no' => $order->order_no,
                'table' => $order->table_name_at_send, 'table_now' => $billNow?->table_name, 'type' => $order->type, 'customer' => $order->customer_name, 'pax' => $order->pax,
                'bill' => $bill, 'bill_closed' => (bool) $billNow?->closed, 'sent_at' => $order->source_created_at?->toIso8601String(),
                'send_seq' => $seq === false ? null : $seq + 1, 'send_count' => $siblings->count(),
                'other_sends' => $siblings->filter(fn ($o) => $o->id !== $order->id)->map(fn ($o) => ['order_no' => $o->order_no,
                    'quinos_kitchen_order_id' => (int) $o->quinos_kitchen_order_id, 'sent_at' => $o->source_created_at?->toIso8601String()])->values()->all(),
                'void_sends' => ($voidSends->get((int) $bill) ?? collect())->map(fn ($l) => ['description' => $l->description, 'quantity' => (float) $l->quantity_sent])->values()->all(),
            ] : null,
            'eligible_at' => $eligible[0] ?? null,
            'state' => $worst,
            'pending' => count($pending),
            'items' => $items,
            'ackable_ids' => array_values(array_map(static fn ($i) => $i['work_item_id'], array_filter($items, static fn ($i) => $i['ackable']))),
            'links' => [
                'investigation' => ($links['investigation'] ?? false) && $bill ? route('kitchen.investigation.show', $bill) : null,
                'exceptions' => ($links['exceptions'] ?? false) && $bill ? route('kitchen.exceptions', ['q' => $bill, 'queue' => 'all']) : null,
            ],
        ];
    }

    /** Search by bill, table, order number, item and station (supervisor view). */
    private function filter(array $cards, array $opt): array
    {
        $q = mb_strtolower(trim((string) ($opt['q'] ?? '')));
        $station = $opt['station'] ?? null;

        return array_values(array_filter($cards, function ($c) use ($q, $station) {
            if ($station !== null && ($station === 0 ? ! $c['unassigned'] : ($c['station']['id'] ?? null) !== $station)) {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $hay = [(string) ($c['order']['bill'] ?? ''), (string) ($c['order']['order_no'] ?? ''), (string) ($c['order']['quinos_kitchen_order_id'] ?? ''),
                (string) ($c['order']['table'] ?? ''), (string) ($c['order']['table_now'] ?? ''), (string) ($c['station']['code'] ?? ''), (string) ($c['station']['name'] ?? '')];
            foreach ($c['items'] as $i) {
                $hay[] = (string) $i['description'];
                foreach ($i['children'] as $ch) {
                    $hay[] = (string) $ch['description'];
                }
            }

            return str_contains(mb_strtolower(implode("\n", $hay)), $q);
        }));
    }

    /** @return list<string> */
    public static function modifiers(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode('|', $raw)), static fn ($m) => $m !== ''));
    }
}
