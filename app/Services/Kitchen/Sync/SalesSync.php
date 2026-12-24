<?php

namespace App\Services\Kitchen\Sync;

use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceOrder;
use App\Repositories\Kitchen\ActivityEventRepository;
use App\Repositories\Kitchen\SalesSnapshotRepository;
use App\Services\Kitchen\Activity\ActivityLogParser;
use App\Services\Kitchen\Collector\CycleContext;
use App\Services\Kitchen\Routing\RoutingResolver;
use App\Services\Kitchen\Support\BulkInsert;

/**
 * tbl_sales_lines (order and instruction lines) and tbl_sales (bills).
 *
 * New lines come from the incremental read. Changes to stored lines (voids, transfers, merges)
 * come from re-reading the lines of bills whose row changed: every cycle reads the open bills
 * (tbl_sales `closed` index), and a bill whose version or values changed, or that closed, has
 * its lines re-read (tbl_sales_lines `sales_id` index). A stored line that its bill no longer
 * returns is read by key: on another bill it moved; not returned at all it was removed.
 */
final class SalesSync
{
    use IncrementalReads;

    public const LINES = 'sales_lines';

    public const BILLS = 'bills';

    public function __construct(
        private readonly SalesSnapshotRepository $sales,
        private readonly ActivityEventRepository $events,
        private readonly RoutingResolver $routing,
        private readonly int $batch,
        private readonly int $lookback,
    ) {
    }

    public function lines(CycleContext $c, bool $previousBacklog): void
    {
        $rows = $this->readNew($c, self::LINES, $this->batch, fn ($id, $n) => $c->src->salesLinesAfter($id, $n));
        $this->saveLines($c, $rows, false);
        if ($c->samplesAllowed(self::LINES, $previousBacklog)) {
            // Sales lines are stamped when added on the POS, before they are saved: lower bound only.
            foreach ($rows as $row) {
                $c->clocks->sample($row['createdAt'] ?? null, $row['created'] ?? null, $c->now, $c->previousCycleAt, false);
            }
        }
    }

    public function reconcile(CycleContext $c): void
    {
        $this->saveLines($c, $this->readMissed($c, self::LINES, $this->lookback, fn ($f, $t) => $c->src->salesLinesBetween($f, $t),
            fn ($ids) => SalesLineSnapshot::query()->whereIn('quinos_sales_line_id', $ids)->pluck('quinos_sales_line_id')->map(fn ($v) => (int) $v)->all()), true);
    }

    /**
     * Open bills, bills that closed since the last cycle, and bills touched in this cycle that
     * are not stored yet. $startWatermark is the sales-line watermark before this cycle's read:
     * a line first seen here with an id at or below it was missed by the incremental read.
     */
    public function bills(CycleContext $c, ?int $startWatermark): void
    {
        $rows = [];
        foreach ($c->src->openBills() as $row) {
            $rows[(int) $row['id']] = $row;
        }
        $c->read('open_bills', count($rows));

        $closedSince = BillSnapshot::query()->where('closed', false)->where('presence', 'present')
            ->whereNotIn('quinos_sales_id', array_keys($rows) ?: [0])->pluck('quinos_sales_id')->map(fn ($v) => (int) $v)->all();
        $unknown = array_values(array_diff(array_keys($c->bills), array_keys($rows),
            BillSnapshot::query()->whereIn('quinos_sales_id', array_keys($c->bills) ?: [0])->pluck('quinos_sales_id')->map(fn ($v) => (int) $v)->all()));
        $byKey = array_values(array_unique(array_merge($closedSince, $unknown)));
        $returned = [];
        foreach ($byKey === [] ? [] : $c->src->billsByIds($byKey) as $row) {
            $rows[(int) $row['id']] = $row;
            $returned[(int) $row['id']] = true;
        }
        $c->read('bills_by_key', count($returned));
        foreach ($closedSince as $id) {
            if (! isset($returned[$id])) {
                BillSnapshot::query()->where('quinos_sales_id', $id)->update(['presence' => 'removed', 'updated_at' => $c->now]);
                $c->count('bills_removed');
            }
        }

        $reread = [];
        // Phase 6C.2C (P4): every open bill is read each cycle; the stored snapshots are loaded in one query and an
        // unchanged bill's last_seen_at is written in one statement (it was a read and a save per bill).
        $known = [];
        foreach (array_chunk(array_keys($rows), 1000) as $chunk) {
            foreach (BillSnapshot::query()->whereIn('quinos_sales_id', $chunk)->get() as $b) {
                $known[(int) $b->quinos_sales_id] = $b;
            }
        }
        $this->sales->deferSeenBills();
        foreach ($rows as $id => $row) {
            $r = $this->sales->upsertBill($row, $c->now, true, $known[(int) $id] ?? null);
            if ($r['new']) {
                $c->count('bills_new');
                $reread[] = $id;
            } elseif ($r['changes'] !== [] || $r['model']->wasChanged('version')) {
                $c->count('bills_changed');
                $reread[] = $id;
                $c->touch($id);
                $this->linkTableChange($r, $id);
            }
        }
        $this->sales->flushSeenBills($c->now);
        $this->rereadLines($c, $reread, $startWatermark);
    }

    private function linkTableChange(array $result, int $billId): void
    {
        if (! isset($result['changes']['table_name'])) {
            return;
        }
        $event = $this->events->changeTableEvent($billId, $result['changes']['table_name'][1]);
        if ($event !== null) {
            BillHistory::query()->where('bill_snapshot_id', $result['model']->id)->where('field', 'table_name')
                ->whereNull('activity_event_id')->orderByDesc('id')->limit(1)->update(['activity_event_id' => $event->id]);
        }
    }

    /** @param list<int> $billIds */
    private function rereadLines(CycleContext $c, array $billIds, ?int $startWatermark): void
    {
        if ($billIds === []) {
            return;
        }
        $rows = $c->src->salesLinesForBills($billIds);
        $c->read('sales_lines_by_bill', count($rows));
        $returned = [];
        foreach ($rows as $row) {
            $returned[(int) $row['id']] = true;
        }
        $this->saveLines($c, $rows, false, $startWatermark);

        $gone = SalesLineSnapshot::query()->whereIn('quinos_sales_id', $billIds)->where('presence', 'present')
            ->whereNotIn('quinos_sales_line_id', array_keys($returned) ?: [0])->get()->keyBy('quinos_sales_line_id');
        if ($gone->isEmpty()) {
            return;
        }
        $found = $c->src->salesLinesByIds($gone->keys()->all());
        $c->read('sales_lines_by_key', count($found));
        $foundIds = [];
        foreach ($found as $row) {
            $foundIds[(int) $row['id']] = true;
        }
        $this->saveLines($c, $found, false);
        foreach ($gone as $qid => $line) {
            if (! isset($foundIds[$qid])) {
                $this->sales->markLineRemoved($line, $c->now);
                $c->count('sales_lines_removed');
                $c->touch((int) $line->quinos_sales_id);
            }
        }
    }

    /**
     * Phase 6C.2D: the stored lines are read in chunks of 1,000; new lines are inserted in chunks (write_chunk) and an
     * unchanged line's seen time is written in bulk. A changed line keeps the per-line path (history, moves, merges),
     * and every queued insert is written before it, so records and relations are written in the same order as when
     * each line was saved in turn. The routing at send time is worked out for new lines only (it is used on creation).
     *
     * @param list<array<string, mixed>> $rows
     */
    private function saveLines(CycleContext $c, array $rows, bool $late, ?int $startWatermark = null): void
    {
        if ($rows === []) {
            return;
        }
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;   // a repeated id keeps its first position and the last row read
        }
        $this->routing->loadItems(array_map(fn ($r) => (int) ($r['item_id'] ?? 0), $byId));
        $known = $this->sales->storedLines(array_keys($byId));
        $chunk = BulkInsert::chunk();
        $this->sales->deferLines();
        $flush = function () use ($c) {
            foreach ($this->sales->flushNewLines() as $line) {
                $this->partialTransfer($c, $line);
            }
        };
        foreach ($byId as $id => $row) {
            $existing = $known[$id] ?? null;
            if ($existing !== null && $this->sales->lineChanged($existing, $row)) {
                $flush();
            }
            $created = $row['created'] ?? null;
            $routing = $existing !== null ? [] : $this->routing->kdsPrintersForItem(isset($row['item_id']) ? (int) $row['item_id'] : null,
                $created === null ? null : substr((string) $created, 0, 19));
            $missed = $late || ($startWatermark !== null && ! isset($c->initialised[self::LINES]) && (int) $row['id'] <= $startWatermark);
            $catchUp = ! $missed && $c->catchUp($created);
            $missed = $missed || $catchUp;
            $r = $this->sales->upsertLine($row, $c->now, $missed, $routing, true, $existing);
            $line = $r['model'];
            $c->touch((int) $line->quinos_sales_id);
            if ($r['new']) {
                $c->count('sales_lines_new');
                $c->count('sales_lines_late', $missed ? 1 : 0);
                $c->count('sales_lines_catch_up', $catchUp ? 1 : 0);
                $known[$id] = $line;
                if ($this->sales->queuedLines() >= $chunk) {
                    $flush();
                }
            } elseif ($r['changes'] !== []) {
                $c->count('sales_lines_changed');
                $this->moved($c, $line, $r['changes']);
            }
        }
        $flush();
        $this->sales->flushSeenLines($c->now);
    }

    /** A new line written by a partial transfer: "Trans from TBL <table>-<type> by <employee>". */
    private function partialTransfer(CycleContext $c, SalesLineSnapshot $line): void
    {
        $t = ActivityLogParser::arRemarkTransfer($line->ar_remark);
        if ($t === null || $line->quinos_parent_id !== null) {
            return;
        }
        $this->touchSentFrom($c, $t['from_table'], $line);
        if ($t['kind'] !== 'transfer_partial') {
            return;
        }
        $this->sales->relate(['from_table' => $t['from_table'], 'to_quinos_sales_id' => (int) $line->quinos_sales_id,
            'relation' => 'transfer_partial', 'sales_line_snapshot_id' => $line->id, 'evidence' => 'ar_remark'], $c->now);
        $c->count('bill_relations');
    }

    /**
     * Phase 6C.2D (Part 3): a line first seen with a transfer mark may be the sales line of a kitchen record sent from
     * the table it names, stored earlier and still unlinked (the line was read late: a catch-up, or a bill that closed
     * before the collector saw it). The bills of kitchen orders sent from that table within the widest matching window
     * are matched again in this cycle. Nothing is linked here; the matcher decides as it always does.
     */
    private function touchSentFrom(CycleContext $c, ?string $table, SalesLineSnapshot $line): void
    {
        $at = $line->source_created_at;
        if ($table === null || $table === '' || $at === null) {
            return;
        }
        $w = max((int) config('kitchen.matching.pass1_extended_window_seconds', 1800), (int) config('kitchen.matching.pass2_window_seconds', 60),
            (int) config('kitchen.matching.pass3_window_seconds', 600));
        $bills = SourceOrder::query()->where('table_name_at_send', $table)
            ->whereBetween('source_created_at', [$at->copy()->subSeconds($w)->format('Y-m-d H:i:s'), $at->copy()->addSeconds($w)->format('Y-m-d H:i:s')])
            ->distinct()->pluck('quinos_sales_id_at_send')->map(fn ($v) => (int) $v)->all();
        $c->touch(...$bills);
        $c->count('bills_touched_by_transfer_mark', count($bills));
    }

    /** A stored line now on another bill (same line id): a whole-bill transfer or a merge. */
    private function moved(CycleContext $c, SalesLineSnapshot $line, array $changes): void
    {
        if (! isset($changes['quinos_sales_id'])) {
            return;
        }
        [$from, $to] = $changes['quinos_sales_id'];
        $c->touch((int) $from, (int) $to);
        $c->count('sales_lines_moved');
        $t = ActivityLogParser::arRemarkTransfer($line->ar_remark);
        $full = $t !== null && $t['kind'] === 'transfer_full';
        $this->sales->relate(['from_quinos_sales_id' => $from === null ? null : (int) $from, 'to_quinos_sales_id' => $to === null ? null : (int) $to,
            'from_table' => $full ? $t['from_table'] : null, 'relation' => $full ? 'transfer_full' : 'merge',
            'sales_line_snapshot_id' => $line->id, 'evidence' => $full ? 'ar_remark' : 'line_moved'], $c->now);
        $c->count('bill_relations');
    }
}
