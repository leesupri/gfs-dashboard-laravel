<?php

namespace App\Services\MenuCost;

use App\Models\MenuCostSnapshot;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recipe-cost history of sales items (application database).
 *
 *  - A snapshot is stored only when the item's state changed since its latest snapshot of the
 *    same price level and cost basis (price, price source, cost, completeness, ingredient costs).
 *  - Incomplete calculations are stored as such (complete = 0) and are never used as a
 *    comparison base: previousVerified() returns complete snapshots only.
 *  - Retention: snapshots older than snapshot_retention_days are removed, and at most
 *    snapshot_max_per_item are kept per item (the newest).
 */
class MenuCostSnapshots
{
    public function __construct(private MenuCostSettings $settings, private MenuCostEvaluator $evaluator)
    {
    }

    /**
     * Record the rows of one calculation. @return int snapshots written
     *
     * @param  iterable  $rows   menu rows of ItemEngineeringReport::run()
     * @param  array     $evals  item id => MenuCostEvaluator::evaluate() result
     */
    public function record(iterable $rows, array $evals, int $priceLevel, string $basis, CarbonInterface $calculatedAt): int
    {
        $rows = collect($rows)->filter(fn ($r) => isset($evals[$r['id']]));
        if ($rows->isEmpty()) {
            return 0;
        }
        $latest = $this->latestHashes($rows->pluck('id')->all(), $priceLevel, $basis);
        $insert = [];
        $now = now();

        foreach ($rows as $r) {
            $e = $evals[$r['id']];
            $ingredients = MenuCostEvaluator::ingredients($r);
            $hash = sha1(json_encode([
                round((float) $r['price'], 2), $e['price_source'], round((float) $r['cost'], 4), $e['complete'], $e['cost_source'],
                array_map(fn ($i) => [$i['item_id'], $i['unit_cost'], $i['cost'], $i['ok']], $ingredients),
            ]));
            if (($latest[$r['id']] ?? null) === $hash) {
                continue;
            }
            $insert[] = [
                'item_id'       => (int) $r['id'],
                'item_code'     => mb_substr((string) $r['code'], 0, 60),
                'item_name'     => mb_substr((string) $r['name'], 0, 200),
                'price_level'   => $priceLevel,
                'cost_basis'    => $basis,
                'price'         => round((float) $r['price'], 2),
                'price_source'  => $e['price_source'],
                'cost_source'   => $e['cost_source'],
                'cost'          => round((float) $r['cost'], 4),
                'cost_pct'      => $e['complete'] && $r['costPct'] !== null ? round((float) $r['costPct'], 2) : null,
                'margin'        => $e['complete'] && $r['margin'] !== null ? round((float) $r['margin'], 2) : null,
                'severity'      => $e['severity'],
                'complete'      => $e['complete'],
                'ingredients'   => json_encode($ingredients),
                'state_hash'    => $hash,
                'calculated_at' => $calculatedAt,
                'created_at'    => $now,
            ];
        }
        foreach (array_chunk($insert, 200) as $chunk) {
            DB::connection('mysql')->table('menu_cost_snapshots')->insert($chunk);
        }

        return count($insert);
    }

    /**
     * Latest COMPLETE snapshot per item calculated before $before (same level and basis).
     *
     * @return array<int, array> item id => snapshot as array
     */
    public function previousVerified(array $itemIds, int $priceLevel, string $basis, CarbonInterface $before): array
    {
        if ($itemIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($itemIds, 500) as $ids) {
            $latestIds = MenuCostSnapshot::query()
                ->selectRaw('MAX(id) AS id')
                ->whereIn('item_id', $ids)
                ->where('price_level', $priceLevel)
                ->where('cost_basis', $basis)
                ->where('complete', true)
                ->where('calculated_at', '<', $before)
                ->groupBy('item_id')
                ->pluck('id');
            foreach (MenuCostSnapshot::whereIn('id', $latestIds)->get() as $s) {
                $out[$s->item_id] = [
                    'cost'          => $s->cost,
                    'price'         => $s->price,
                    'margin'        => $s->margin,
                    'severity'      => $s->severity,
                    'complete'      => $s->complete,
                    'ingredients'   => $s->ingredients ?? [],
                    'calculated_at' => $s->calculated_at?->toIso8601String(),
                ];
            }
        }

        return $out;
    }

    /** Whether any verified history exists for this level and basis (enables the "Cost increased" filter). */
    public function hasHistory(int $priceLevel, string $basis, CarbonInterface $before): bool
    {
        return MenuCostSnapshot::where('price_level', $priceLevel)->where('cost_basis', $basis)
            ->where('complete', true)->where('calculated_at', '<', $before)->exists();
    }

    /** History of one item, newest first. */
    public function history(int $itemId, int $limit = 30): Collection
    {
        return MenuCostSnapshot::where('item_id', $itemId)->orderByDesc('calculated_at')->orderByDesc('id')->limit($limit)->get();
    }

    /** Apply the retention policy. @return int rows removed */
    public function prune(): int
    {
        $s = $this->settings->all();
        $removed = MenuCostSnapshot::where('calculated_at', '<', now()->subDays($s['snapshot_retention_days']))->delete();

        $max = $s['snapshot_max_per_item'];
        $over = MenuCostSnapshot::query()->select('item_id', 'price_level', 'cost_basis')
            ->groupBy('item_id', 'price_level', 'cost_basis')->havingRaw('COUNT(*) > ?', [$max])->get();
        foreach ($over as $o) {
            $keep = MenuCostSnapshot::where('item_id', $o->item_id)->where('price_level', $o->price_level)->where('cost_basis', $o->cost_basis)
                ->orderByDesc('calculated_at')->orderByDesc('id')->limit($max)->pluck('id');
            $removed += MenuCostSnapshot::where('item_id', $o->item_id)->where('price_level', $o->price_level)->where('cost_basis', $o->cost_basis)
                ->whereNotIn('id', $keep)->delete();
        }

        return $removed;
    }

    /** @return array<int, string> item id => state hash of its latest snapshot */
    private function latestHashes(array $itemIds, int $priceLevel, string $basis): array
    {
        $out = [];
        foreach (array_chunk($itemIds, 500) as $ids) {
            $latestIds = MenuCostSnapshot::query()->selectRaw('MAX(id) AS id')->whereIn('item_id', $ids)
                ->where('price_level', $priceLevel)->where('cost_basis', $basis)->groupBy('item_id')->pluck('id');
            foreach (MenuCostSnapshot::whereIn('id', $latestIds)->get(['item_id', 'state_hash']) as $s) {
                $out[$s->item_id] = $s->state_hash;
            }
        }

        return $out;
    }
}
