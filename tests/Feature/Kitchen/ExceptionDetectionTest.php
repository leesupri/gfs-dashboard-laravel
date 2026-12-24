<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionObservation;
use App\Models\Kitchen\NoPreparationRule;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 1A integrity checks over the local snapshots: missing kitchen records, duplicate items,
 * ambiguous matches, coverage, collector outages, deduplication, recurrence, auto-clear and bursts.
 */
class ExceptionDetectionTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    /** Keep collecting (gaps under the 300 s coverage limit) until the 300 s grace period has passed. */
    private function pastGrace(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
    }

    private function ofCode(string $code)
    {
        return ExceptionCase::query()->where('code', $code)->get();
    }

    public function test_missing_kitchen_record_raises_one_exception_with_sourced_findings(): void
    {
        $this->bill(5001, 'HALL A1');
        $this->salesLine(9001, 5001, 101, 'Carnivore Pizza');
        $this->salesLine(9002, 5001, 104, 'Air Mineral');   // paper printer only: no kitchen record expected
        $this->collect();

        $this->check();
        $this->assertCount(0, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'), 'nothing inside the grace period');

        $this->pastGrace();
        $r = $this->check();
        $this->assertSame(1, $r['created']);
        $ex = $this->ofCode('TXN_EXPECTED_NOT_OBSERVED')->sole();
        $this->assertSame('open', $ex->status);
        $this->assertSame('KEX-' . str_pad((string) $ex->id, 6, '0', STR_PAD_LEFT), $ex->reference);
        $this->assertSame('Expected kitchen record not observed: Carnivore Pizza', $ex->title);
        $this->assertSame([5001, 'KITCHEN', 'POS-1'], [(int) $ex->quinos_sales_id, $ex->station, $ex->terminal]);
        $this->assertStringNotContainsStringIgnoringCase('unsent', $ex->title);

        $findings = $ex->findings()->orderBy('id')->get();
        $this->assertSame(['confirmed', 'inferred', 'inferred', 'unavailable'], $findings->pluck('evidence_class')->all());
        $this->assertSame(['tbl_sales_lines', 9001], [$findings[0]->source_table, (int) $findings[0]->source_id]);
        foreach ($findings as $f) {
            $this->assertNotNull($f->observed_at, 'every finding has an observation time');
            $this->assertNotNull($f->source_table ?? $f->rule_code, 'every finding names its source');
        }
        $this->assertStringContainsString('Not observable', $findings[3]->summary);
        $this->assertSame(['sales_line', 'bill', 'item'], $ex->subjects()->orderBy('id')->pluck('subject_type')->all());
        $this->assertSame(['created'], ExceptionEvent::query()->where('exception_id', $ex->id)->pluck('event')->all());
    }

    public function test_repeated_detection_updates_the_same_exception_and_limits_observations(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $this->check();
        $this->collect(60);
        $r = $this->check();
        $this->assertSame([0, 1], [$r['created'], $r['observed']]);

        $ex = $this->ofCode('TXN_EXPECTED_NOT_OBSERVED')->sole();
        $this->assertSame(1, (int) $ex->observation_count, 'a held condition is written at most every 15 minutes');
        $this->assertSame(1, ExceptionObservation::query()->where('exception_id', $ex->id)->count());

        foreach (range(1, 4) as $i) {
            $this->collect(240);
        }
        $this->check();
        $ex->refresh();
        $this->assertSame(2, (int) $ex->observation_count);
        $this->assertSame(1, ExceptionCase::query()->count(), 'no duplicate exception');
        $this->assertSame(Carbon::now()->format('Y-m-d H:i:s'), $ex->last_observed_at->format('Y-m-d H:i:s'));
    }

    public function test_a_late_kitchen_record_auto_clears_the_exception_and_keeps_the_delay_visible(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $this->check();

        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $r = $this->check();

        $ex = $this->ofCode('TXN_EXPECTED_NOT_OBSERVED')->sole();
        $this->assertSame(1, $r['cleared']);
        $this->assertSame('auto_cleared', $ex->status);
        $this->assertNotNull($ex->auto_cleared_at);
        $event = ExceptionEvent::query()->where('exception_id', $ex->id)->where('event', 'auto_cleared')->sole();
        $this->assertStringContainsString('kitchen line 401', $event->reason);
        $this->assertStringContainsString('after it was first observed', $event->reason);
    }

    public function test_an_exception_being_worked_keeps_its_status_when_the_condition_stops(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $this->check();
        $ex = $this->ofCode('TXN_EXPECTED_NOT_OBSERVED')->sole();
        $ex->forceFill(['status' => 'investigating'])->save();

        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $this->check();

        $ex->refresh();
        $this->assertSame('investigating', $ex->status);
        $this->assertNotNull($ex->condition_cleared_at);
    }

    public function test_a_line_whose_grace_period_falls_in_a_coverage_gap_is_not_raised(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->collect(1000);   // collector down for 1000 s: the period closes and a gap is recorded
        $this->pastGrace();
        $r = $this->check();

        $this->assertCount(0, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'));
        $this->assertSame(1, $r['skipped']['outside_coverage']);
        $gap = $this->ofCode('COL_COVERAGE_GAP')->sole();
        $this->assertSame('collector', $gap->origin);
        $this->assertSame('outside_coverage', $gap->findings()->value('evidence_class'));
    }

    public function test_collector_outage_raises_one_stale_exception_that_clears_when_collection_resumes(): void
    {
        $this->tick(400);   // nothing collected for 400 s
        $this->check();
        $this->tick(60);
        $this->check();
        $stale = $this->ofCode('COL_COLLECTOR_STALE')->sole();
        $this->assertSame('error', $stale->severity);
        $this->assertSame('outside_coverage', $stale->findings()->value('evidence_class'));

        $this->collect();
        $this->check();
        $this->assertSame('auto_cleared', $stale->refresh()->status);
        $this->assertCount(1, $this->ofCode('COL_COVERAGE_GAP'), 'the outage stays visible as a gap');
    }

    public function test_no_preparation_rule_excludes_an_item(): void
    {
        NoPreparationRule::query()->create(['match_type' => 'description_prefix', 'match_value' => 'Sudah Keluar', 'reason' => 'Already served', 'created_by' => 1]);
        $this->item(105, 'Sudah Keluar,Jangan Dibuat', [1]);
        $this->collect(160);
        $this->collect(160);   // the configuration is snapshotted every 300 s
        $this->bill(5001);
        $this->salesLine(9001, 5001, 105, 'Sudah Keluar,Jangan Dibuat');
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $this->assertCount(0, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'));
        $this->assertSame(1, $r['skipped']['excluded_by_rule']);
    }

    public function test_a_fully_voided_line_is_not_raised(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 1, ['voidQuantity' => 1]);
        $this->collect();
        $this->pastGrace();
        $this->check();
        $this->assertCount(0, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'));
    }

    public function test_duplicate_items_short_by_one_raise_one_group_exception(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Putih');
        $this->salesLine(9002, 5001, 101, 'Nasi Putih');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Putih');
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $group = $this->ofCode('TXN_GROUP_SHORT')->sole();
        $this->assertSame('1 of 2 not observed: Nasi Putih', $group->title);
        $this->assertCount(0, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'), 'never raised per line: which one is missing is unknown');
        $this->assertSame(1, $r['skipped']['in_short_group']);
        $this->assertContains('uncertain', $group->findings()->pluck('evidence_class')->all());
    }

    public function test_a_backfilled_short_group_is_not_raised_but_a_surplus_still_is(): void
    {
        // Bills saved two days before monitoring began (a development backfill): the routing in force
        // at the time is unknown, so "short" cannot be assessed. A surplus rests on records that exist.
        $old = Carbon::now()->subDays(2)->format('Y-m-d H:i:s');
        $this->bill(5001, 'HALL A1', ['created' => $old]);
        $this->salesLine(9001, 5001, 101, 'Nasi Putih', 1, ['created' => $old]);
        $this->salesLine(9002, 5001, 101, 'Nasi Putih', 1, ['created' => $old]);
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['created' => $old]);
        $this->kitchenLine(401, 301, 'Nasi Putih', 1, 'KITCHEN', ['created' => $old]);
        $this->bill(5002, 'HALL A2', ['created' => $old]);
        $this->salesLine(9003, 5002, 101, 'Nasi Goreng', 1, ['created' => $old]);
        $this->kitchenOrder(302, 5002, 'KITCHEN', ['created' => $old]);
        $this->kitchenLine(402, 302, 'Nasi Goreng', 1, 'KITCHEN', ['created' => $old]);
        $this->kitchenOrder(303, 5002, 'KITCHEN', ['created' => $old]);
        $this->kitchenLine(403, 303, 'Nasi Goreng', 1, 'KITCHEN', ['created' => $old]);
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $this->assertCount(0, $this->ofCode('TXN_GROUP_SHORT'));
        $this->assertCount(0, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'));
        $this->assertGreaterThanOrEqual(1, $r['skipped']['routing_basis_unavailable']);
        $this->assertCount(1, $this->ofCode('TXN_DUPLICATE_KITCHEN_RECORD'));
    }

    public function test_more_kitchen_records_than_sales_lines_is_a_possible_duplicate(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $this->check();

        $this->assertSame('2 kitchen records for 1 sales line(s): Nasi Goreng', $this->ofCode('TXN_DUPLICATE_KITCHEN_RECORD')->sole()->title);
    }

    public function test_multiple_sends_on_one_bill_raise_nothing(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $this->tick(600);
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        $this->kitchenOrder(302, 5001, 'BAR');
        $this->kitchenLine(402, 302, 'Es Teh', 1, 'BAR', ['printerName' => 'BAR']);
        $this->collect();
        $this->pastGrace();
        $this->check();

        $this->assertSame(0, ExceptionCase::query()->whereNotIn('code', ['COL_COVERAGE_GAP'])->count());
    }

    public function test_ambiguous_kitchen_match_and_unlinked_kitchen_line(): void
    {
        $this->bill(5001, 'VIP 1');
        $this->bill(5003, 'VIP 1');
        $this->bill(5004, 'VIP 1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->salesLine(9001, 5003, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5004, 101, 'Nasi Goreng');
        $this->bill(5005, 'TEST');
        $this->kitchenOrder(302, 5005, 'KITCHEN', ['tableName' => 'TEST']);
        $this->kitchenLine(402, 302, 'Steak test');
        $this->collect();
        $this->pastGrace();
        $this->check();

        $amb = $this->ofCode('TXN_LINK_LOW_CONFIDENCE')->sole();
        $this->assertSame('Ambiguous kitchen match: Nasi Goreng', $amb->title);
        $this->assertSame(2, $amb->details['candidates']);
        $this->assertSame('Kitchen record without a sales line: Steak test', $this->ofCode('TXN_KITCHEN_LINE_UNLINKED')->sole()->title);
        // The two candidate lines have no kitchen record of their own: they are raised per line.
        $this->assertCount(2, $this->ofCode('TXN_EXPECTED_NOT_OBSERVED'));
    }

    public function test_a_kitchen_record_whose_line_left_by_a_logged_transfer_to_an_unnamed_bill_is_info_not_unlinked(): void
    {
        // Phase 6C.2C (the asian-printer history rows): the line was sent on bill 5010, then moved off it by a logged
        // transfer whose target Quinos does not name ("#000000"). The portal saw bill 5010 only afterwards.
        $this->bill(5010, 'HALL G01');
        $this->kitchenOrder(310, 5010, 'KITCHEN', ['tableName' => 'HALL G01']);
        $this->kitchenLine(410, 310, 'Nasi Goreng');
        // Same table, no log: stays a kitchen record without a sales line.
        $this->bill(5011, 'HALL G02');
        $this->kitchenOrder(311, 5011, 'KITCHEN', ['tableName' => 'HALL G02']);
        $this->kitchenLine(411, 311, 'Nasi Goreng');
        // A logged transfer of ANOTHER item off bill 5011 is not evidence for this one.
        $this->activity(9101, 'Transfer 1 Es Teh to  #000000 from  #5011', 5011, 'POS-1', Carbon::now()->addSeconds(30)->format('Y-m-d H:i:s'));
        $this->activity(9102, 'Transfer 1.0 ~ Nasi Goreng to  #000000 from  #5010', 5010, 'POS-1', Carbon::now()->addSeconds(60)->format('Y-m-d H:i:s'));
        $this->collect(60);
        $this->pastGrace();
        $this->check();

        $moved = $this->ofCode('TXN_KITCHEN_LINE_MOVED_OUT')->sole();
        $this->assertSame('info', $moved->severity);
        $this->assertSame(5010, (int) $moved->quinos_sales_id);
        $this->assertSame(410, $moved->details['kitchen_line']);
        $this->assertSame('a bill the log does not name', $moved->details['to']);
        $this->assertStringContainsString('it is not linked', $moved->findings()->where('finding_code', 'MOVED_BY_TRANSFER')->sole()->summary);
        $unlinked = $this->ofCode('TXN_KITCHEN_LINE_UNLINKED')->sole();
        $this->assertSame(411, $unlinked->details['kitchen_line']);
        // Nothing was linked: both kitchen lines stay unlinked.
        $this->assertSame(2, \App\Models\Kitchen\SourceLine::query()->where('match_status', 'unlinked')->count());
    }

    public function test_a_transfer_already_explained_by_a_linked_kitchen_record_is_not_used_again(): void
    {
        // Bill 5012: Es Teh sent twice to the kitchen, one sales line. The sales line then moves to bill 5013 by a
        // logged table transfer. That one transfer belongs to the linked record; the second record stays unlinked.
        $this->bill(5012, 'HALL G03');
        $this->bill(5013, 'HALL G03');
        $this->kitchenOrder(312, 5012, 'BAR', ['tableName' => 'HALL G03']);
        $this->salesLine(9012, 5012, 102, 'Es Teh');
        $this->kitchenLine(412, 312, 'Es Teh', 1, 'BAR');
        $this->collect(30);
        $this->kitchenOrder(313, 5012, 'BAR', ['tableName' => 'HALL G03']);
        $this->kitchenLine(413, 313, 'Es Teh', 1, 'BAR');
        $this->collect(30);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9012)->update(['sales_id' => 5013]);
        $this->updateBill(5012, ['pax' => 1]);
        $this->updateBill(5013, ['pax' => 1]);
        $this->activity(9103, 'Transfer 1 Es Teh to TBL HALL G03 from TBL HALL G03', 5012, 'POS-1', Carbon::now()->addSeconds(30)->format('Y-m-d H:i:s'));
        $this->collect(60);
        $this->pastGrace();
        $this->check();

        $this->assertSame(5013, (int) \App\Models\Kitchen\SalesLineSnapshot::query()->where('quinos_sales_line_id', 9012)->value('quinos_sales_id'));
        $this->assertSame(0, $this->ofCode('TXN_KITCHEN_LINE_MOVED_OUT')->count());
        $this->assertSame('linked', \App\Models\Kitchen\SourceLine::query()->where('quinos_kitchen_order_line_id', 412)->value('match_status'));
    }

    public function test_a_closed_exception_is_never_reopened_and_recurrence_goes_to_review(): void
    {
        $rec = app(ExceptionRecorder::class);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $d = ['code' => 'TXN_KITCHEN_LINE_UNLINKED', 'fingerprint' => 'TXN_KITCHEN_LINE_UNLINKED|source_line:1', 'subjects' => [['type' => 'source_line', 'id' => 1]]];
        $this->assertSame('created', $rec->observe($d, $now, 'r1'));
        $ex = ExceptionCase::query()->sole();
        $ex->forceFill(['status' => 'resolved', 'resolution_code' => 'test_transaction', 'recurrence_reviewed' => true])->save();

        $this->assertSame('observed', $rec->observe($d, $now, 'r2'), 'still holding after the decision: no recurrence');
        $rec->conditionCleared($ex->refresh(), $now, 'Gone.');
        $this->assertSame('recurred', $rec->observe($d, $now, 'r3'));
        $ex->refresh();
        $this->assertSame('resolved', $ex->status, 'never reopened automatically');
        $this->assertSame(1, (int) $ex->recurrence_count);
        $this->assertFalse($ex->recurrence_reviewed);

        // A new primary record with the same condition is also a recurrence.
        $rec->observe(['subjects' => [['type' => 'source_line', 'id' => 2]]] + $d, $now, 'r4');
        $this->assertSame(2, (int) $ex->refresh()->recurrence_count);
        $this->assertSame(1, ExceptionCase::query()->count());
    }

    public function test_recurrence_after_an_intended_resolution_is_recorded_silently(): void
    {
        $rec = app(ExceptionRecorder::class);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $d = ['code' => 'TXN_KITCHEN_LINE_UNLINKED', 'fingerprint' => 'fp-silent', 'subjects' => [['type' => 'source_line', 'id' => 1]]];
        $rec->observe($d, $now, 'r1');
        $ex = ExceptionCase::query()->sole();
        $ex->forceFill(['status' => 'resolved', 'resolution_code' => 'not_required'])->save();
        $rec->conditionCleared($ex->refresh(), $now, 'Gone.');
        $rec->observe($d, $now, 'r2');

        $ex->refresh();
        $this->assertSame(1, (int) $ex->recurrence_count);
        $this->assertTrue($ex->recurrence_reviewed, 'no Recurred queue entry');
    }

    public function test_a_burst_is_grouped_under_one_parent_that_never_changes_its_children(): void
    {
        foreach (range(1, 10) as $i) {
            $this->bill(5000 + $i);
            $this->salesLine(9000 + $i, 5000 + $i, 101, 'Nasi Goreng');
        }
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $burst = $this->ofCode('BURST')->sole();
        $this->assertSame(10, $r['grouped_in_bursts']);
        $this->assertStringStartsWith('10 × Expected kitchen record not observed', $burst->title);
        $this->assertSame(10, ExceptionCase::query()->where('parent_exception_id', $burst->id)->count());

        DB::connection('mysql')->table('kitchen_exceptions')->where('id', $burst->id)->update(['status' => 'resolved']);
        $this->collect(60);
        $this->check();
        $this->assertSame(10, ExceptionCase::query()->where('parent_exception_id', $burst->id)->where('status', 'open')->count());
        $this->assertSame(1, $this->ofCode('BURST')->count(), 'the same burst, not a second one');
    }

    public function test_the_check_reads_no_quinos_connection(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();

        $connections = [];
        DB::listen(function ($q) use (&$connections) { $connections[$q->connectionName] = true; });
        $this->check();
        $this->assertSame(['mysql'], array_keys($connections));
        $this->assertNull(CollectorState::query()->find('integrity'), 'the check keeps no collector state');
    }
}
