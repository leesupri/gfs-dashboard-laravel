<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;

/**
 * A parent item with the lines that follow it at one station (phase4-implementation.md, 3): child
 * kitchen lines (modifiers with their own kitchen line, such as a paid extra) and preparation
 * instructions (remark lines linked to the same sales line). They are acknowledged, started and made
 * ready with their parent and are never counted as portions of their own.
 */
final class WorkItemGroups
{
    /**
     * Each requested item with the child lines and instruction lines that go with it
     * (same kitchen order, same station). The requested item is always first.
     *
     * @param \Illuminate\Support\Collection<int, WorkItem> $requested
     * @return array<int, list<WorkItem>>
     */
    public static function expand($requested): array
    {
        if ($requested->isEmpty()) {
            return [];
        }
        $siblings = WorkItem::query()->whereIn('source_order_id', $requested->pluck('source_order_id')->filter()->unique())
            ->whereIn('station_key', $requested->pluck('station_key')->unique())->get();
        $lines = SourceLine::query()->whereIn('id', $siblings->pluck('source_line_id')->merge($requested->pluck('source_line_id'))->unique())
            ->get(['id', 'quinos_kitchen_order_line_id', 'quinos_parent_line_id'])->keyBy('id');
        $links = LineLink::query()->whereIn('source_line_id', $lines->keys())->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'remark'])
            ->get(['source_line_id', 'sales_line_snapshot_id', 'link_kind'])->groupBy('source_line_id');
        $out = [];
        foreach ($requested as $w) {
            $l = $lines->get($w->source_line_id);
            $sales = $links->get($w->source_line_id)?->firstWhere('link_kind', 'item')?->sales_line_snapshot_id;
            $group = [$w];
            foreach ($siblings as $s) {
                if ($s->id === $w->id || $s->station_key !== $w->station_key || $s->source_order_id !== $w->source_order_id) {
                    continue;
                }
                $sl = $lines->get($s->source_line_id);
                $child = $l !== null && $sl?->quinos_parent_line_id !== null && (int) $sl->quinos_parent_line_id === (int) $l->quinos_kitchen_order_line_id;
                $remark = $sales !== null && $links->get($s->source_line_id)?->contains(fn ($k) => $k->link_kind === 'remark' && $k->sales_line_snapshot_id === $sales);
                if ($child || $remark) {
                    $group[] = $s;
                }
            }
            $out[$w->id] = $group;
        }

        return $out;
    }


    /**
     * Work item ids that follow another item on the same card (children and instructions).
     *
     * @param \Illuminate\Support\Collection<int, WorkItem> $items
     * @return array<int, int> follower id => parent id
     */
    public static function followers($items): array
    {
        $out = [];
        foreach (self::expand($items) as $parent => $group) {
            foreach (array_slice($group, 1) as $f) {
                $out[$f->id] ??= $parent;
            }
        }
        return $out;
    }
}
