<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.4B (Part C): late changes to bills that already closed. The Christmas Day replay changed the quantity of a
 * line on a bill closed that morning and the portal never saw it: closed bills were not read again. They are now re-read
 * by primary key in a bounded rotation; a change is recorded with the time it was first observed and goes to a supervisor.
 */
class ClosedBillRecheckTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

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

    /** A bill with one sent line, paid and closed, collected. */
    private function closedBill(int $bill, int $line, int $order): void
    {
        $this->bill($bill);
        $this->salesLine($line, $bill, 101, 'Nasi Goreng');
        $this->kitchenOrder($order, $bill);
        $this->kitchenLine($order + 100, $order, 'Nasi Goreng');
        $this->collect();
        $this->updateBill($bill, ['closed' => 1]);
        $this->collect();
    }

    /** @return list<string> the SQL of every Quinos query run by $fn */
    private function quinosQueries(callable $fn): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            if ($q->connectionName === config('kitchen.collector.source_connection')) {
                $sql[] = $q->sql;
            }
        });
        $fn();

        return $sql;
    }

    public function test_a_quantity_change_on_a_closed_bill_is_seen_and_sent_for_review_with_the_time_it_was_observed(): void
    {
        $this->closedBill(5001, 9001, 301);
        $this->tick(3600);
        $this->collect();
        $editedAt = Carbon::now()->copy();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['quantity' => 2]);
        $this->updateBill(5001, []);   // Quinos saves the bill again (version + 1)
        // closed an hour ago, so re-read about every 20 minutes (a quarter of its age): within five cycles of five minutes
        foreach (range(1, 5) as $i) {
            $this->collect(300);
        }
        $this->check();

        $this->assertSame(2.0, (float) SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('quantity'));
        $h = SalesLineHistory::query()->where('field', 'quantity')->sole();
        $this->assertSame(['1', '2'], [rtrim(rtrim((string) $h->old_value, '0'), '.'), rtrim(rtrim((string) $h->new_value, '0'), '.')]);
        $this->assertTrue($h->observed_at->gte($editedAt), 'first observed when it was read, never backdated to the sale');

        $ex = ExceptionCase::query()->where('code', 'TXN_CHANGED_AFTER_CLOSE')->sole();
        $this->assertSame('review', $ex->severity);
        $this->assertSame(5001, (int) $ex->quinos_sales_id);
        $this->assertStringContainsString('quantity changed', $ex->title);
        $this->assertSame($h->observed_at->format('Y-m-d H:i:s'), $ex->details['first_observed_at']);
        $this->assertStringContainsString('nothing is backdated', $ex->findings()->value('summary'));

        $this->check();
        $this->assertCount(1, ExceptionCase::query()->where('code', 'TXN_CHANGED_AFTER_CLOSE')->get(), 'one finding per bill and close');

        $user = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
        $html = $this->actingAsStaff($user)->get(route('kitchen.exceptions.show', $ex))->assertOk()->getContent();
        $this->assertStringContainsString('Changes after closing', $html);
        $this->assertStringContainsString('Line 9001 Nasi Goreng: quantity', $html);
        $html = $this->actingAsStaff($user)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('data-fact="changed_after_close"', $html);
        $this->assertStringContainsString('The bill changed after it closed', $html);
    }

    public function test_a_cancellation_after_close_and_a_line_moved_off_a_closed_bill_are_recorded(): void
    {
        $this->closedBill(5001, 9001, 301);
        $this->closedBill(5002, 9002, 302);
        $this->tick(600);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['voidQuantity' => 1]);
        $this->updateBill(5001, []);
        $this->bill(5003, 'HALL B2');
        $this->quinos()->table('tbl_sales_lines')->where('id', 9002)->update(['sales_id' => 5003]);
        $this->updateBill(5002, []);
        foreach (range(1, 3) as $i) {
            $this->collect(300);
        }
        $this->check();

        $titles = ExceptionCase::query()->where('code', 'TXN_CHANGED_AFTER_CLOSE')->orderBy('quinos_sales_id')->pluck('title', 'quinos_sales_id')->all();
        $this->assertStringContainsString('cancellation', $titles[5001]);
        $this->assertStringContainsString('line moved', $titles[5002]);
    }

    public function test_a_reopened_bill_is_recorded(): void
    {
        $this->closedBill(5001, 9001, 301);
        $this->tick(900);
        $this->updateBill(5001, ['closed' => 0]);
        $this->collect();   // open bills are read every cycle
        $this->updateBill(5001, ['closed' => 1]);
        $this->collect(60);
        $this->check();
        $ex = ExceptionCase::query()->where('code', 'TXN_CHANGED_AFTER_CLOSE')->sole();
        $this->assertStringContainsString('reopened', $ex->title);
        $this->assertTrue($ex->details['reopened']);
    }

    public function test_activity_naming_a_closed_bill_rereads_it_at_once(): void
    {
        $this->closedBill(5001, 9001, 301);
        $this->collect(60);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['voidQuantity' => 1]);
        $this->activity(7001, 'REPRINT RECEIPT #000123', 5001);   // a recognised event naming the bill
        $this->collect(20);   // well before the rotation would be due
        $this->assertSame(1.0, (float) SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('void_quantity'));
    }

    public function test_the_recheck_is_bounded_per_cycle_and_by_age_and_reads_by_primary_key(): void
    {
        foreach (range(1, 60) as $i) {
            $this->bill(5000 + $i);
            $this->salesLine(9000 + $i, 5000 + $i, 102, 'Es Teh');
        }
        $this->collect();
        foreach (range(1, 60) as $i) {
            $this->updateBill(5000 + $i, ['closed' => 1]);
        }
        $this->collect();
        $this->tick(400);
        $sql = $this->quinosQueries(fn () => $this->collect(0));
        $byKey = array_values(array_filter($sql, fn ($q) => str_contains($q, 'FROM tbl_sales WHERE id IN')));
        $this->assertCount(1, $byKey, 'one primary-key list query for the closed bills');
        $this->assertSame(25, substr_count($byKey[0], '?'), 'at most per_cycle bills in a cycle');
        foreach ($sql as $q) {
            $this->assertDoesNotMatchRegularExpression('/FROM tbl_sales WHERE (?!id IN|closed = 0)/', $q, 'no scan of tbl_sales');
        }

        // after the lookback, a closed bill is never read again
        $this->tick(25 * 3600);
        $this->collect(0);
        $this->collect(400);
        $sql = $this->quinosQueries(fn () => $this->collect(400));
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'FROM tbl_sales WHERE id IN'))));
    }

    public function test_bills_a_catch_up_first_stores_already_closed_are_not_treated_as_just_closed(): void
    {
        // a catch-up stores, already closed, bills that opened days ago: their closed_seen_at is only when they were first
        // read. The 25 Dec replay swept 896 such bills (opened as far back as 8 Dec) as if they had just closed.
        $old = Carbon::now()->copy()->subDays(3)->format('Y-m-d H:i:s');
        foreach (range(1, 30) as $i) {
            $this->bill(5000 + $i, 'HALL A1', ['closed' => 1, 'created' => $old]);
            $this->salesLine(9000 + $i, 5000 + $i, 102, 'Es Teh');
        }
        // one that opened two hours ago and closed while the collector was not reading: still recent, so still rechecked
        $this->bill(5100, 'HALL A2', ['closed' => 1, 'created' => Carbon::now()->copy()->subHours(2)->format('Y-m-d H:i:s')]);
        $this->salesLine(9100, 5100, 102, 'Es Teh');
        $this->collect();
        $this->assertSame(31, BillSnapshot::query()->where('closed', true)->whereColumn('first_seen_at', 'closed_seen_at')->count());

        $ids = [];
        // opened two hours ago, so first due after about half an hour (a quarter of its age); an hour of cycles
        foreach (range(1, 12) as $i) {
            foreach ($this->quinosQueries(fn () => $this->collect(300)) as $q) {
                if (str_contains($q, 'FROM tbl_sales WHERE id IN')) {
                    $ids[] = substr_count($q, '?');
                }
            }
        }
        $this->assertNotSame([], $ids, 'the recent bill is still rechecked');
        $this->assertSame(1, max($ids), 'only the bill that opened within the lookback, never the 30 old ones');
    }

    public function test_bills_due_within_a_minute_of_each_other_are_read_in_one_query(): void
    {
        $this->bill(5001);
        $this->bill(5002);
        $this->collect();
        $this->updateBill(5001, ['closed' => 1]);
        $this->collect(5);
        $this->updateBill(5002, ['closed' => 1]);
        $this->collect(40);   // closed 40 s after 5001
        $reads = [];
        for ($i = 0; $i < 70; $i++) {   // the 5 s active interval, for almost six minutes
            $sql = $this->quinosQueries(fn () => $this->collect(5));
            foreach ($sql as $q) {
                if (str_contains($q, 'FROM tbl_sales WHERE id IN')) {
                    $reads[] = substr_count($q, '?');
                }
            }
        }
        $this->assertSame([2], $reads, 'one query for both bills, not one each');
    }

    public function test_an_unchanged_closed_bill_is_rechecked_on_a_widening_schedule(): void
    {
        $this->closedBill(5001, 9001, 301);
        $reads = [];
        $at = Carbon::now()->getTimestamp();
        for ($t = 0; $t < 6 * 3600; $t += 60) {
            $before = BillSnapshot::query()->where('quinos_sales_id', 5001)->value('last_seen_at');
            $this->collect(60);
            if (BillSnapshot::query()->where('quinos_sales_id', 5001)->value('last_seen_at') != $before) {
                $reads[] = Carbon::now()->getTimestamp() - $at;
            }
        }
        $this->assertGreaterThanOrEqual(6, count($reads));
        $this->assertLessThanOrEqual(20, count($reads), 'about 13 reads in six hours, not one a cycle');
        $gaps = array_map(fn ($a, $b) => $b - $a, array_slice($reads, 0, -1), array_slice($reads, 1));
        $this->assertGreaterThanOrEqual(300, min($gaps));
        $this->assertLessThanOrEqual(3600 + 60, max($gaps));
    }

    public function test_a_scheduled_reread_of_an_unchanged_closed_bill_does_not_match_it_again(): void
    {
        // Regression (Phase 6E.4B Part F): the scheduled re-read touched every bill whose lines it read, so the matcher ran
        // again on unchanged closed bills hours later and, against bills that had arrived since, changed a first-observed
        // link (25 Dec replay: 186289 went from a pass-3 link to "ambiguous").
        $this->closedBill(5001, 9001, 301);
        $links = LineLink::query()->orderBy('id')->get(['id', 'source_line_id', 'sales_line_snapshot_id', 'state', 'pass'])->toArray();
        $rechecks = 0;
        for ($i = 0; $i < 20; $i++) {
            $this->tick(60);
            $rep = null;
            app(CollectorRunner::class)->run('manual', false, [], function ($r) use (&$rep) { $rep = $r; }, false);
            if (($rep['counts']['closed_bills_lines_rechecked'] ?? 0) > 0) {
                $rechecks++;
                $this->assertSame(0, $rep['bills_matched'], 'an unchanged closed bill is read, not matched again');
            }
        }
        $this->assertGreaterThan(0, $rechecks, 'the lines were re-read in the first hour');
        $this->assertSame($links, LineLink::query()->orderBy('id')->get(['id', 'source_line_id', 'sales_line_snapshot_id', 'state', 'pass'])->toArray(), 'links unchanged');

        // a real change is still matched and seen
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['quantity' => 2]);
        $this->updateBill(5001, []);
        $rep = null;
        $this->tick(600);
        app(CollectorRunner::class)->run('manual', false, [], function ($r) use (&$rep) { $rep = $r; }, false);
        $this->assertSame(1, $rep['bills_matched']);
        $this->assertSame(2.0, (float) SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('quantity'));
    }

    public function test_a_supervisor_decision_is_kept_when_more_changes_are_seen(): void
    {
        $this->closedBill(5001, 9001, 301);
        $this->tick(600);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['quantity' => 2]);
        $this->updateBill(5001, []);
        $this->collect(300);
        $this->collect(300);
        $this->check();
        $ex = ExceptionCase::query()->where('code', 'TXN_CHANGED_AFTER_CLOSE')->sole();
        $ex->forceFill(['status' => 'resolved', 'resolution_code' => 'other'])->save();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['quantity' => 3]);
        $this->updateBill(5001, []);
        $this->collect(900);
        $this->collect(900);
        $this->check();
        $this->assertSame('resolved', $ex->refresh()->status, 'a decision is never overwritten');
    }
}
