<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6C.2D (phase6c2d-implementation.md): batched collector writes, watermark integrity and the re-evaluation of
 * history when its supporting evidence arrives late.
 *
 *  Part 1/4  new records written in chunks are the records one-by-one writes stored; a failure part-way through the
 *            chunks rolls the whole cycle back and the next cycle completes; a conflicting row fails the cycle and is
 *            never ignored or overwritten.
 *  Part 2    records read ahead of their stream's watermark (bill re-reads, parents of kitchen lines) are met again
 *            by the stream without a duplicate, a skip or a change to their first observation.
 *  Part 3    a finding whose evidence is still being caught up (kitchen records, transfers, Back Office saves, sales
 *            lines) is neither raised nor cleared; it is evaluated once the evidence is complete, however old it is.
 */
class HistoricalRecoveryTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->printer(4, 'GELATO', false);
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run($this->now());
    }

    private function pastGrace(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
    }

    /** @return list<string> open codes (condition still holding) */
    private function codes(?int $bill = null): array
    {
        return ExceptionCase::query()->when($bill !== null, fn ($q) => $q->where('quinos_sales_id', $bill))
            ->whereNull('condition_cleared_at')->pluck('code')->sort()->values()->all();
    }

    private function batch(array $sizes): void
    {
        config(['kitchen.collector.batch' => $sizes + config('kitchen.collector.batch')]);
    }

    private function backlog(string $stream): bool
    {
        return (bool) ((CollectorState::query()->find($stream)?->extra ?? [])['backlog'] ?? false);
    }

    /** Irrelevant activity rows (not recorded) that keep the activity stream busy for a few cycles. */
    private function activityFillers(int $from, int $n): void
    {
        foreach (range($from, $from + $n - 1) as $id) {
            $this->activity($id, 'Open Drawer', 0, 'POS-1');
        }
    }

    // ── Part 1 / 4: chunked writes ───────────────────────────────────────────────────

    public function test_records_written_in_chunks_are_the_records_and_order_of_one_by_one_writes(): void
    {
        config(['kitchen.collector.write_chunk' => 2]);
        foreach ([5001, 5002, 5003] as $n => $bill) {
            $this->bill($bill, 'HALL A' . ($n + 1));
            $this->salesLine(9001 + $n * 2, $bill, 101, 'Nasi Goreng');
            $this->salesLine(9002 + $n * 2, $bill, 102, 'Es Teh');
            $this->kitchenOrder(301 + $n, $bill);
            $this->kitchenLine(401 + $n, 301 + $n, 'Nasi Goreng');
        }
        $this->activity(7001, 'Change table from HALL A1 to HALL A9', 5001);
        $this->collect();

        $lines = SalesLineSnapshot::query()->orderBy('id')->get();
        $this->assertSame(range(9001, 9006), $lines->pluck('quinos_sales_line_id')->map(fn ($v) => (int) $v)->all(),
            'every line once, ids in the order of the reads (as one create() after another)');
        $this->assertSame([[1], [2], [1], [2], [1], [2]], $lines->map(fn ($s) => array_map('intval', (array) $s->kds_printer_ids))->all());
        $this->assertSame(['snapshot_at_send'], $lines->pluck('routing_basis')->unique()->values()->all());
        $this->assertSame([301, 302, 303], SourceOrder::query()->orderBy('id')->pluck('quinos_kitchen_order_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(3, LineLink::query()->where('link_kind', 'item')->count());
        $this->assertSame(['linked'], SourceLine::query()->pluck('match_status')->unique()->values()->all());
        $this->assertSame(1, ActivityEvent::query()->count());
        $this->assertNotNull(ActivityEvent::query()->sole()->id);

        // Repeated cycles change nothing (idempotent): no duplicate, no history, the same links.
        $links = LineLink::query()->orderBy('id')->get(['id', 'source_line_id', 'sales_line_snapshot_id'])->toArray();
        $this->collect();
        $this->collect();
        $this->assertSame(6, SalesLineSnapshot::query()->count());
        $this->assertSame(0, SalesLineHistory::query()->count());
        $this->assertSame($links, LineLink::query()->orderBy('id')->get(['id', 'source_line_id', 'sales_line_snapshot_id'])->toArray());
    }

    public function test_a_failure_part_way_through_the_chunks_rolls_back_the_whole_cycle_and_the_next_cycle_completes(): void
    {
        config(['kitchen.collector.write_chunk' => 2]);
        $this->bill(5001);
        foreach (range(9001, 9007) as $id) {
            $this->salesLine($id, 5001, 101, 'Nasi Goreng');
        }
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $wm = CollectorState::query()->pluck('watermark_id', 'stream')->all();

        $inserts = 0;
        $armed = true;
        DB::listen(function (QueryExecuted $q) use (&$inserts, &$armed) {
            if ($armed && str_starts_with($q->sql, 'insert into "kitchen_sales_line_snapshots"') && ++$inserts === 2) {
                $armed = false;
                throw new \RuntimeException('injected failure after the second chunk of new sales lines');
            }
        });
        $this->tick(10);
        $run = app(CollectorRunner::class)->run('manual', false);
        $this->assertSame('failed', $run->status);
        $this->assertSame(0, SalesLineSnapshot::query()->count(), 'the first chunk was rolled back with the cycle');
        $this->assertSame(0, SourceOrder::query()->count());
        $this->assertSame($wm, CollectorState::query()->pluck('watermark_id', 'stream')->all(), 'no watermark moved');

        // Restart after the failed cycle (past its backoff): everything once.
        $this->tick(600);
        $this->collect(0);
        $this->assertSame(range(9001, 9007), SalesLineSnapshot::query()->orderBy('id')->pluck('quinos_sales_line_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, SourceOrder::query()->count());
        $this->assertSame(1, LineLink::query()->where('link_kind', 'item')->count());
    }

    public function test_a_row_that_already_exists_fails_the_cycle_instead_of_being_ignored_or_overwritten(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        // A concurrent writer stores 9002 after the cycle looked it up and before the cycle's insert.
        $planted = false;
        DB::listen(function (QueryExecuted $q) use (&$planted) {
            if (! $planted && str_contains($q->sql, 'from "kitchen_sales_line_snapshots" where "quinos_sales_line_id" in')) {
                $planted = true;
                DB::connection('mysql')->table('kitchen_sales_line_snapshots')->insert(['quinos_sales_line_id' => 9002, 'quinos_sales_id' => 5001,
                    'description' => 'PLANTED', 'presence' => 'present', 'row_hash' => 'planted', 'first_seen_at' => $this->now(), 'last_seen_at' => $this->now()]);
            }
        });
        $this->tick(10);
        $run = app(CollectorRunner::class)->run('manual', false);
        $this->assertSame('failed', $run->status, 'a unique-index conflict is an error, never INSERT IGNORE');
        $this->assertSame(0, SalesLineSnapshot::query()->count(), 'the cycle, and the planted row in its transaction, rolled back');

        $this->tick(600);
        $this->collect(0);
        $this->assertSame(['Nasi Goreng', 'Es Teh'], SalesLineSnapshot::query()->orderBy('quinos_sales_line_id')->pluck('description')->all(),
            'nothing was overwritten by a planted value');
    }

    // ── Part 2: records ahead of the watermark ──────────────────────────────────────

    public function test_lines_read_ahead_of_the_watermark_are_met_again_without_a_duplicate_skip_or_new_observation(): void
    {
        $this->batch(['sales_lines' => 2]);
        $this->bill(5001);
        foreach (range(9001, 9006) as $id) {
            $this->salesLine($id, 5001, 101, 'Nasi Goreng');
        }
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $first = $this->collect();

        // The stream read two lines; the new kitchen order's bill was re-read in full (four lines ahead of the watermark).
        $this->assertSame(9002, (int) CollectorState::query()->find('sales_lines')->watermark_id);
        $this->assertTrue($this->backlog('sales_lines'));
        $stored = SalesLineSnapshot::query()->orderBy('id')->get()->keyBy('quinos_sales_line_id');
        $this->assertSame(range(9001, 9006), $stored->keys()->map(fn ($v) => (int) $v)->all());
        $seen = $stored->map(fn ($s) => [$s->id, $s->first_seen_at->format('Y-m-d H:i:s'), (bool) $s->observed_late])->all();

        for ($i = 0; $i < 4; $i++) {
            $this->collect();
        }
        $this->assertSame(9006, (int) CollectorState::query()->find('sales_lines')->watermark_id, 'the stream reached the end');
        $this->assertFalse($this->backlog('sales_lines'));
        $after = SalesLineSnapshot::query()->orderBy('id')->get()->keyBy('quinos_sales_line_id');
        $this->assertSame($seen, $after->map(fn ($s) => [$s->id, $s->first_seen_at->format('Y-m-d H:i:s'), (bool) $s->observed_late])->all(),
            'same rows, same first observation, never marked late by the stream meeting them again');
        $this->assertSame(0, SalesLineHistory::query()->count());
        $this->assertSame(1, LineLink::query()->where('link_kind', 'item')->count());
    }

    public function test_kitchen_orders_loaded_as_parents_of_kitchen_lines_ahead_of_the_order_watermark_are_stored_once(): void
    {
        $this->batch(['kitchen_orders' => 1, 'kitchen_lines' => 10]);
        $this->bill(5001);
        foreach ([301, 302, 303] as $n => $order) {
            $this->salesLine(9001 + $n, 5001, 101, 'Nasi Goreng');
            $this->kitchenOrder($order, 5001);
            $this->kitchenLine(401 + $n, $order, 'Nasi Goreng');
        }
        $this->collect();
        // The order stream read one order; the other two came as the parents of the kitchen lines.
        $this->assertSame(301, (int) CollectorState::query()->find('kitchen_orders')->watermark_id);
        $this->assertSame([301, 302, 303], SourceOrder::query()->orderBy('id')->pluck('quinos_kitchen_order_id')->map(fn ($v) => (int) $v)->all());
        $firstSeen = SourceOrder::query()->orderBy('id')->pluck('first_seen_at')->map(fn ($v) => (string) $v)->all();

        $this->collect();
        $this->collect();
        $this->assertSame(303, (int) CollectorState::query()->find('kitchen_orders')->watermark_id);
        $this->assertSame(3, SourceOrder::query()->count(), 'met again by the stream: no duplicate');
        $this->assertSame($firstSeen, SourceOrder::query()->orderBy('id')->pluck('first_seen_at')->map(fn ($v) => (string) $v)->all());
        $this->assertSame(3, LineLink::query()->where('link_kind', 'item')->count());
    }

    // ── Part 3: evidence that arrives late ──────────────────────────────────────────

    public function test_no_missing_record_is_reported_while_the_kitchen_records_are_still_being_caught_up(): void
    {
        $this->batch(['kitchen_lines' => 1, 'kitchen_orders' => 1]);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->bill(5002, 'HALL A2');
        foreach (range(0, 5) as $n) {
            $this->kitchenOrder(301 + $n, 5002, 'KITCHEN', ['tableName' => 'HALL A2']);
            $this->kitchenLine(401 + $n, 301 + $n, 'Es Teh', 1, 'BAR');
        }
        $this->kitchenOrder(310, 5001);
        $this->kitchenLine(410, 310, 'Nasi Goreng');   // the record of 9001, after the backlog
        $this->collect();
        $this->pastGrace();
        $this->assertTrue($this->backlog('kitchen_lines'));
        $r = $this->check();
        $this->assertSame([], $this->codes(5001), 'the record may simply not be read yet');
        $this->assertGreaterThanOrEqual(1, $r['skipped']['kitchen_backlog']);
        $this->assertSame(1, $r['evidence_pending']['subjects']);

        $this->batch(['kitchen_lines' => 250, 'kitchen_orders' => 125]);
        $this->collect();
        $this->check();
        $this->assertSame([], $this->codes(5001), 'the record arrived: linked, never reported');
        $this->assertNull((CollectorState::query()->find(IntegrityChecker::STATE_STREAM)?->extra ?? [])['pending_since'] ?? null);
    }

    public function test_an_open_finding_is_held_not_cleared_while_its_evidence_is_pending_and_cleared_with_its_reason_after(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5001));
        $ex = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole();
        $ex->forceFill(['status' => 'investigating'])->save();   // a supervisor decision

        // A catch-up starts: kitchen lines are being read in small batches.
        $this->batch(['kitchen_lines' => 1, 'kitchen_orders' => 1]);
        $this->bill(5002, 'HALL A2');
        foreach (range(0, 3) as $n) {
            $this->kitchenOrder(301 + $n, 5002, 'KITCHEN', ['tableName' => 'HALL A2']);
            $this->kitchenLine(401 + $n, 301 + $n, 'Es Teh', 1, 'BAR');
        }
        $this->kitchenOrder(310, 5001);
        $this->kitchenLine(410, 310, 'Nasi Goreng');   // the missing record, written late
        $this->collect();
        $this->assertTrue($this->backlog('kitchen_lines'));
        $r = $this->check();
        $this->assertSame(1, $r['held_evidence_pending']);
        $ex->refresh();
        $this->assertNull($ex->condition_cleared_at, 'held: neither cleared nor rewritten');
        $this->assertSame('investigating', $ex->status);

        $this->batch(['kitchen_lines' => 250, 'kitchen_orders' => 125]);
        $this->collect();
        $this->check();
        $ex->refresh();
        $this->assertNotNull($ex->condition_cleared_at);
        $this->assertSame('investigating', $ex->status, 'the supervisor decision is kept');
        $event = ExceptionEvent::query()->where('exception_id', $ex->id)->where('event', 'condition_cleared')->sole();
        $this->assertStringStartsWith('A kitchen record is now linked: kitchen line 410', $event->reason);
        $this->assertGreaterThan(0, $ex->observations()->count(), 'the original observations are kept');
    }

    public function test_a_finding_deferred_for_pending_evidence_is_still_evaluated_after_the_look_back_window(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');   // never sent to the kitchen
        $this->collect();
        $this->pastGrace();
        // The kitchen-line stream is still catching up (as during a long recovery).
        $state = CollectorState::query()->find('kitchen_lines');
        $state->extra = ['backlog' => true] + ($state->extra ?? []);
        $state->save();
        $r = $this->check();
        $this->assertSame([], $this->codes(5001));
        $this->assertSame(1, $r['evidence_pending']['subjects']);

        // 30 hours later (longer than check_lookback_hours = 24) the catch-up has finished.
        $this->tick(30 * 3600);
        $state->extra = ['backlog' => false] + ($state->extra ?? []);
        $state->save();
        $r = $this->check();
        $this->assertTrue($r['scope_widened']);
        $this->assertContains('TXN_EXPECTED_NOT_OBSERVED', $this->codes(5001), 'deferred, not lost');
        $this->assertSame(0, $r['evidence_pending']['subjects']);

        // Without the pending scope it would have left the window: a later run keeps the normal window.
        $r = $this->check();
        $this->assertFalse($r['scope_widened']);
    }

    public function test_a_transfer_still_being_read_raises_no_missing_record_and_links_the_line_when_it_arrives(): void
    {
        $this->batch(['activity_logs' => 1]);
        $this->bill(5001, 'HALL A1');
        $this->bill(5002, 'HALL B1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'HALL A1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->tick(2);
        // Partial transfer before the first read, recorded only in the activity log (no transfer mark on the line).
        $this->salesLine(9005, 5002, 101, 'Nasi Goreng');
        $this->activityFillers(7001, 8);
        $this->activity(7020, 'Transfer 1  Nasi Goreng to  SalesID 5002 from  SalesID 5001', 5001);
        $this->collect();
        $this->pastGrace();
        $this->assertTrue($this->backlog('activity_logs'));
        $r = $this->check();
        $this->assertSame([], $this->codes(), 'neither a missing record on 5002 nor an unlinked record on 5001');
        $this->assertGreaterThanOrEqual(2, $r['skipped']['activity_backlog']);

        $this->batch(['activity_logs' => 250]);
        $this->collect();
        $this->check();
        $this->assertSame([], $this->codes());
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->sole();
        $link = LineLink::query()->where('source_line_id', $k->id)->where('link_kind', 'item')->sole();
        $this->assertSame([2, 'medium'], [(int) $link->pass, $link->confidence], 'linked through the transfer evidence once it was read');
    }

    public function test_a_kitchen_record_whose_sales_line_is_still_being_read_is_not_reported_unlinked(): void
    {
        $this->batch(['sales_lines' => 1]);
        // Lines of a closed bill keep the sales-line stream busy (a closed bill is read only by the stream).
        $this->bill(5009, 'HALL C9', ['closed' => 1]);
        foreach (range(9001, 9006) as $id) {
            $this->salesLine($id, 5009, 102, 'Es Teh');
        }
        $this->bill(5001, 'HALL A1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'HALL A1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->tick(2);
        // Moved by a partial transfer to a bill that is already closed: the line is known only once the stream reaches it.
        $this->bill(5002, 'HALL B1', ['closed' => 1]);
        $this->salesLine(9010, 5002, 101, 'Nasi Goreng', 1, ['arRemark' => 'Trans from TBL HALL A1-DINE IN by Reza']);
        $this->collect();
        $this->pastGrace();
        $this->assertTrue($this->backlog('sales_lines'));
        $this->assertFalse(SalesLineSnapshot::query()->where('quinos_sales_line_id', 9010)->exists());
        $r = $this->check();
        $this->assertSame([], $this->codes(5001), 'not reported as a kitchen record without a sales line');
        $this->assertGreaterThanOrEqual(1, $r['skipped']['sales_backlog']);

        $this->batch(['sales_lines' => 250]);
        $this->collect();
        $this->check();
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->sole();
        $this->assertSame('linked', $k->match_status, 'linked through the transfer mark once the line was read');
        $this->assertSame([], $this->codes(5001));
    }

    public function test_a_back_office_save_still_being_read_is_used_before_a_possible_missing_record_is_reported(): void
    {
        // Outage: the GELATO printer's Kitchen Display flag is switched on, and saved in Back Office, long after a send.
        $this->batch(['activity_logs' => 1]);
        $this->collect(60);
        $this->tick(300);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->tick(1700);
        $this->printer(4, 'GELATO', true);
        $this->activityFillers(7001, 8);
        $this->activity(7020, 'SAVE / UPDATE: GELATO', 0, 'BACKOFFICE');
        $this->tick(1600);
        $this->collect(0);
        $s = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->sole();
        $this->assertSame('config_unobserved', $s->routing_basis);
        $snapshots = [PrinterSnapshot::query()->orderBy('id')->get()->toArray(), ItemRoutingSnapshot::query()->orderBy('id')->get()->toArray()];

        $this->pastGrace();
        $this->assertTrue($this->backlog('activity_logs'));
        $r = $this->check();
        $this->assertSame([], $this->codes(5001), 'the save that dates the change is not read yet: not reported as possible');
        $this->assertGreaterThanOrEqual(1, $r['skipped']['activity_backlog']);

        $this->batch(['activity_logs' => 250]);
        $this->collect();
        $r = $this->check();
        $this->assertSame([], $this->codes(5001), 'saved more than the tolerance after the send: the earlier flag (off) applied');
        $this->assertSame(1, $r['skipped']['not_routed_before_logged_change']);
        $this->assertSame($snapshots, [PrinterSnapshot::query()->orderBy('id')->get()->toArray(), ItemRoutingSnapshot::query()->orderBy('id')->get()->toArray()],
            'the configuration history is never rewritten by re-evaluation');
    }

    public function test_a_finding_reclassified_by_late_evidence_is_cleared_with_its_new_class_and_the_original_is_kept(): void
    {
        // Possible (Kitchen Display flag of GELATO unknown during the outage) ...
        $this->collect(60);
        $this->tick(200);
        $this->printer(4, 'GELATO', true);
        $this->tick(1300);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Gelato Cup');
        $this->tick(2100);
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_POSSIBLE_NOT_OBSERVED'], $this->codes(5001));
        $possible = ExceptionCase::query()->where('code', 'TXN_POSSIBLE_NOT_OBSERVED')->sole();
        $this->assertSame(['saved', 'observed', 'effective_at_terminal'], array_keys($possible->details['configuration']));
        $this->assertStringStartsWith('Not observed: no read between', $possible->details['configuration']['observed']);
        $this->assertStringStartsWith('No Back Office save', $possible->details['configuration']['saved']);
        $this->assertStringStartsWith('Not observable directly', $possible->details['configuration']['effective_at_terminal']);

        // ... until a kitchen record of the GELATO printer, written inside the outage 1200 s before the send, arrives late.
        $at = Carbon::now()->subSeconds(3660)->format('Y-m-d H:i:s');
        $this->bill(5000, 'HALL A3');
        $this->kitchenOrder(300, 5000, 'GELATO', ['created' => $at]);
        $this->kitchenLine(399, 300, 'Gelato Cup', 1, 'GELATO', ['created' => $at]);
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_PROBABLE_NOT_OBSERVED'], $this->codes(5001));
        $possible->refresh();
        $this->assertNotNull($possible->condition_cleared_at);
        $note = ExceptionEvent::query()->where('exception_id', $possible->id)->where('event', 'auto_cleared')->sole()->reason;
        $this->assertStringStartsWith('Reassessed with the evidence collected since: now reported as TXN_PROBABLE_NOT_OBSERVED', $note);
        $this->assertGreaterThan(0, $possible->findings()->count(), 'the original evidence is kept');
    }
}
