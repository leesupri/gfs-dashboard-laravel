<?php

namespace App\Services\Kitchen\Expo;

use App\Models\Kitchen\SourceLine;
use Illuminate\Support\Collection;

/**
 * ONE rule for what counts as a customer-facing item in a send, shared by the Expo coordination (Coordination) and the
 * kitchen analytics (Analytics\AnalyticsDataset), so a screen and a report can never count the same send differently
 * (phase6a-implementation.md, section 3; analytics-metric-dictionary.md, V3).
 *
 * A logical item is one top-level kitchen line. A line follows another (and is never counted on its own) when:
 *  - child        its Quinos parent line (quinos_parent_line_id) is a line of the same send (a modifier with its own
 *                 kitchen line, such as a paid extra);
 *  - instruction  it is linked to a sales line as a remark, and that sales line's item line is in the same send.
 * A line whose parent is itself a follower stays a logical item (one level of nesting, as Quinos sends it).
 * Pure: no query.
 */
final class LogicalItems
{
    /**
     * @param iterable<SourceLine> $orderLines the lines of ONE send (kitchen order)
     * @param Collection<int|string, Collection> $links non-rejected item and remark links, grouped by source_line_id
     * @return array<int, array{line: SourceLine, children: list<SourceLine>, instructions: list<SourceLine>}> keyed by source line id
     */
    public static function partition(iterable $orderLines, Collection $links): array
    {
        // The item and remark link of each line, looked up once (the groups are small; no Collection scan per lookup).
        $item = [];
        $remark = [];
        foreach ($orderLines as $l) {
            foreach ($links->get($l->id) ?? [] as $k) {
                if ($k->link_kind === 'item') {
                    $item[$l->id] ??= $k->sales_line_snapshot_id;
                } elseif ($k->link_kind === 'remark') {
                    $remark[$l->id] ??= $k->sales_line_snapshot_id;
                }
            }
        }

        return self::partitionIndexed($orderLines, $item, $remark);
    }

    /**
     * The same rule with the links already indexed (the analytics index a whole chunk of sends once). Lines may be models
     * or plain rows: only id, quinos_kitchen_order_line_id and quinos_parent_line_id are read.
     *
     * @param iterable<object> $orderLines the lines of ONE send
     * @param array<int, int|string> $item source line id => its (first) item link's sales line snapshot id
     * @param array<int, int|string> $remark source line id => its (first) remark link's sales line snapshot id
     * @return array<int, array{line: object, children: list<object>, instructions: list<object>}>
     */
    public static function partitionIndexed(iterable $orderLines, array $item, array $remark): array
    {
        $byQuinos = [];
        $itemBySales = [];
        foreach ($orderLines as $l) {
            $byQuinos[(int) $l->quinos_kitchen_order_line_id] = $l->id;
            if (! isset($remark[$l->id]) && isset($item[$l->id]) && $l->quinos_parent_line_id === null) {
                $itemBySales[$item[$l->id]] ??= $l->id;
            }
        }
        $parentOf = [];
        foreach ($orderLines as $l) {
            $parent = $l->quinos_parent_line_id !== null ? ($byQuinos[(int) $l->quinos_parent_line_id] ?? null) : null;
            $isRemark = isset($remark[$l->id]);
            if ($parent === null && $isRemark) {
                $parent = $itemBySales[$remark[$l->id]] ?? null;
            }
            if ($parent !== null && $parent !== $l->id) {
                $parentOf[$l->id] = [$parent, $isRemark ? 'instruction' : 'child'];
            }
        }
        $logical = [];
        foreach ($orderLines as $l) {
            if (isset($parentOf[$l->id]) && ! isset($parentOf[$parentOf[$l->id][0]])) {
                continue;   // follows its item
            }
            $logical[$l->id] = ['line' => $l, 'children' => [], 'instructions' => []];
        }
        foreach ($orderLines as $l) {
            if (isset($parentOf[$l->id]) && isset($logical[$parentOf[$l->id][0]]) && ! isset($logical[$l->id])) {
                $logical[$parentOf[$l->id][0]][$parentOf[$l->id][1] === 'instruction' ? 'instructions' : 'children'][] = $l;
            }
        }

        return $logical;
    }
}
