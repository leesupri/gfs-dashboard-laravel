<?php

namespace App\Services\Kitchen\Sync;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Repositories\Kitchen\KitchenRecordRepository;
use App\Services\Kitchen\Collector\CycleContext;
use App\Services\Kitchen\Routing\RoutingResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * tbl_kitchen_orders / tbl_kitchen_order_lines: new records, missed records, and the tiered
 * re-check of stored records by primary key (bumps, completions, removals).
 *
 * A kitchen record says only that Quinos wrote a Kitchen Display record. It is never evidence
 * that a paper ticket printed (docs/kitchen-operations/reprint-and-recovery.md).
 */
final class KitchenSync
{
    use IncrementalReads;

    public const ORDERS = 'kitchen_orders';

    public const LINES = 'kitchen_lines';

    public const RECHECK = 'kitchen_recheck';

    public function __construct(
        private readonly KitchenRecordRepository $records,
        private readonly RoutingResolver $routing,
        private readonly array $batch,
        private readonly int $lookback,
        private readonly array $recheck,
    ) {
    }

    public function orders(CycleContext $c): void
    {
        $rows = $this->readNew($c, self::ORDERS, $this->batch['kitchen_orders'], fn ($id, $n) => $c->src->kitchenOrdersAfter($id, $n));
        $known = $this->storedOrders(array_map(fn ($r) => (int) $r['id'], $rows));
        $this->records->deferSeen();
        foreach ($rows as $row) {
            $this->saveOrder($c, $row, false, $known);
        }
        $this->records->flushSeen($c->now);
    }

    public function lines(CycleContext $c): void
    {
        $rows = $this->readNew($c, self::LINES, $this->batch['kitchen_lines'], fn ($id, $n) => $c->src->kitchenLinesAfter($id, $n));
        $this->saveLines($c, $rows, false);
    }

    public function reconcile(CycleContext $c): void
    {
        // Phase 6C.2D: readMissed() returns only orders not stored, so none is looked up again; they are inserted in chunks.
        $this->records->deferSeen();
        foreach ($this->readMissed($c, self::ORDERS, $this->lookback, fn ($f, $t) => $c->src->kitchenOrdersBetween($f, $t),
            fn ($ids) => $this->ids(SourceOrder::query()->whereIn('quinos_kitchen_order_id', $ids)->pluck('quinos_kitchen_order_id'))) as $row) {
            $this->saveOrder($c, $row, true, []);
        }
        $this->records->flushSeen($c->now);
        $this->saveLines($c, $this->readMissed($c, self::LINES, $this->lookback, fn ($f, $t) => $c->src->kitchenLinesBetween($f, $t),
            fn ($ids) => $this->ids(SourceLine::query()->whereIn('quinos_kitchen_order_line_id', $ids)->pluck('quinos_kitchen_order_line_id'))), true);
    }

    /**
     * Re-read stored records still present, by primary key, in tiers by age (first seen):
     *   fast   < fast_max_age_hours, not bumped           every fast_every_seconds
     *   slow   bumped, or older, up to daily_after_days    every slow_every_seconds
     *   daily  older than daily_after_days                 once a day
     * A record Quinos no longer returns is marked removed (expected when bumped and older than
     * 7 days: Quinos' own cleanup).
     */
    public function recheck(CycleContext $c): void
    {
        $now = Carbon::parse($c->now);
        $fastSince = $now->copy()->subHours((int) $this->recheck['fast_max_age_hours'])->format('Y-m-d H:i:s');
        $dailySince = $now->copy()->subDays((int) $this->recheck['daily_after_days'])->format('Y-m-d H:i:s');
        $limit = (int) $this->batch['pk_list'];
        $before = fn (int $seconds) => $now->copy()->subSeconds($seconds)->format('Y-m-d H:i:s');
        // Phase 6C.2D: id breaks ties (orders seen in one cycle share last_rechecked_at): without it MariaDB and SQLite
        // chose different orders within the limit, so an isolated replay could not reproduce a cycle.
        $present = fn () => SourceOrder::query()->where('presence', 'present')->orderBy('last_rechecked_at')->orderBy('id')->limit($limit);

        $tiers = [
            $present()->where('source_bumped', false)->where('first_seen_at', '>=', $fastSince)
                ->where('last_rechecked_at', '<', $before((int) $this->recheck['fast_every_seconds'])),
            $present()->where('first_seen_at', '>=', $dailySince)
                ->where(fn ($q) => $q->where('source_bumped', true)->orWhere('first_seen_at', '<', $fastSince))
                ->where('last_rechecked_at', '<', $before((int) $this->recheck['slow_every_seconds'])),
            $present()->where('first_seen_at', '<', $dailySince)->where('last_rechecked_at', '<', $before(86400)),
        ];
        $orders = new Collection();
        foreach ($tiers as $query) {
            $orders = $orders->merge($query->get());
        }
        $orders = $orders->unique('id')->keyBy('quinos_kitchen_order_id');
        if ($orders->isEmpty()) {
            return;
        }

        $found = [];
        $this->records->deferSeen();
        foreach ($c->src->kitchenOrdersByIds($orders->keys()->all()) as $row) {
            $found[(int) $row['id']] = true;
            $this->saveOrder($c, $row, false, $orders->all());
        }
        $this->records->flushSeen($c->now);
        $c->read('kitchen_orders_recheck', count($found));
        foreach ($orders as $qid => $order) {
            if (! isset($found[$qid]) && $this->records->markOrderRemoved($order, $c->now)) {
                $c->count($order->removal_expected ? 'kitchen_orders_removed_expected' : 'kitchen_orders_removed_unexpected');
                $c->touch((int) $order->quinos_sales_id_at_send);
            }
        }

        $lines = SourceLine::query()->whereIn('source_order_id', $orders->pluck('id'))->where('presence', 'present')->get()
            ->keyBy('quinos_kitchen_order_line_id');
        $seen = [];
        $rows = $lines->isEmpty() ? [] : $c->src->kitchenLinesByIds($lines->keys()->all());
        $c->read('kitchen_lines_recheck', count($rows));
        foreach ($rows as $row) {
            $seen[(int) $row['id']] = true;
        }
        $this->saveLines($c, $rows, false);
        $byOrder = $orders->keyBy('id');
        foreach ($lines as $qid => $line) {
            if (isset($seen[$qid])) {
                continue;
            }
            $order = $byOrder[$line->source_order_id]->fresh();
            $expected = $order->presence === 'removed' ? (bool) $order->removal_expected : false;
            if ($this->records->markLineRemoved($line, $c->now, $expected)) {
                $c->count($expected ? 'kitchen_lines_removed_expected' : 'kitchen_lines_removed_unexpected');
                $c->touch((int) $order->quinos_sales_id_at_send);
            }
        }
    }

    /** @param array<int, SourceOrder>|null $known stored orders by Quinos id, read in bulk (null: look each one up) */
    private function saveOrder(CycleContext $c, array $row, bool $late, ?array $known = null): SourceOrder
    {
        $catchUp = ! $late && $c->catchUp($row['created'] ?? null);
        $c->count('kitchen_orders_catch_up', $catchUp ? 1 : 0);
        $late = $late || $catchUp;
        $r = $this->records->upsertOrder($row, $c->now, $late, $known !== null, $known[(int) $row['id']] ?? null);
        $order = $r['model'];
        if ($r['new']) {
            $c->count('kitchen_orders_new');
            $c->count('kitchen_orders_late', $late ? 1 : 0);
            $c->touch((int) $order->quinos_sales_id_at_send);
        } elseif ($r['changes'] !== []) {
            $c->count('kitchen_orders_changed');
            $c->touch((int) $order->quinos_sales_id_at_send);
        }

        return $order;
    }

    /** @param list<array<string, mixed>> $rows */
    private function saveLines(CycleContext $c, array $rows, bool $late): void
    {
        if ($rows === []) {
            return;
        }
        $orderIds = array_values(array_unique(array_filter(array_map(fn ($r) => (int) ($r['kitchen_order_id'] ?? 0), $rows))));
        $orders = SourceOrder::query()->whereIn('quinos_kitchen_order_id', $orderIds)->get()->keyBy('quinos_kitchen_order_id');

        // A line whose order was not read yet (committed out of id order): fetch the order by key. Phase 6C.2D: these
        // orders are known not to be stored (no lookup each) and are inserted in chunks before their lines.
        $missing = array_values(array_diff($orderIds, $this->ids($orders->keys())));
        if ($missing !== []) {
            $this->records->deferSeen();
            foreach ($c->src->kitchenOrdersByIds($missing) as $row) {
                $order = $this->saveOrder($c, $row, true, []);
                $orders[(int) $row['id']] = $order;
            }
            $this->records->flushSeen($c->now);
        }

        // Phase 6C.2C (P4): stored lines read in one query, and the routing decomposition (used on creation only)
        // computed only for new lines; a re-check of unchanged lines writes their seen times in one statement.
        $known = [];
        foreach (array_chunk(array_map(fn ($r) => (int) $r['id'], $rows), 1000) as $chunk) {
            foreach (SourceLine::query()->whereIn('quinos_kitchen_order_line_id', $chunk)->get() as $line) {
                $known[(int) $line->quinos_kitchen_order_line_id] = $line;
            }
        }
        $this->records->deferSeen();
        foreach ($rows as $row) {
            $order = $orders->get((int) ($row['kitchen_order_id'] ?? 0));
            $created = $row['created'] ?? null;
            $d = null;
            $routing = function () use ($row, $created, &$d) {
                $d = $this->routing->decomposeAt($row['station'] ?? null, $created === null ? null : substr((string) $created, 0, 19));

                return ['routing_status' => $d['status'], 'routing_basis' => $d['basis'],
                    'routing_printer_ids' => $d['printer_ids'], 'routing_candidates' => $d['candidates'] ?: null];
            };
            $catchUp = ! $late && $c->catchUp($created);
            $r = $this->records->upsertLine($row, $c->now, $late || $catchUp, $routing, $order?->id, true, $known[(int) $row['id']] ?? null);
            if ($r['new'] && $catchUp) {
                $c->count('kitchen_lines_catch_up');
            }
            if ($r['new']) {
                $c->count('kitchen_lines_new');
                $c->count('kitchen_lines_late', $late ? 1 : 0);
                $c->count('routing_' . $d['status']);
            } elseif ($r['changes'] !== []) {
                $c->count('kitchen_lines_changed');
            }
            if ($order !== null && ($r['new'] || $r['changes'] !== [])) {
                $c->touch((int) $order->quinos_sales_id_at_send);
            }
        }
        $this->records->flushSeen($c->now);
    }

    /** @return array<int, SourceOrder> stored orders by Quinos id */
    private function storedOrders(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (SourceOrder::query()->whereIn('quinos_kitchen_order_id', $chunk)->get() as $o) {
                $out[(int) $o->quinos_kitchen_order_id] = $o;
            }
        }

        return $out;
    }

    /** @return list<int> */
    private function ids(iterable $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $out[] = (int) $v;
        }

        return $out;
    }
}
