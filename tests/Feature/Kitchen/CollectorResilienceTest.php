<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Collector\Sleeper;
use App\Services\Kitchen\Source\SourceConnectionFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PDOException;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Delayed records, interruption and recovery, Quinos cleanup, coverage, terminal clock evidence,
 * backoff and the circuit, and the single-collector lock.
 */
class CollectorResilienceTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
    }

    /** Make the Quinos connection fail as MySQL does when the server is down. */
    private function quinosDown(): void
    {
        $this->app->instance(SourceConnectionFactory::class, new class extends SourceConnectionFactory {
            public function connect(): ConnectionInterface
            {
                throw new QueryException('kitchen_quinos', 'SELECT NOW() AS now', [],
                    new PDOException('SQLSTATE[HY000] [2002] Connection refused'));
            }
        });
    }

    private function quinosUp(): void
    {
        $this->app->forgetInstance(SourceConnectionFactory::class);
        $this->app->singleton(SourceConnectionFactory::class);
    }

    private function runOnce(bool $loop = false): CollectorRun
    {
        return app(CollectorRunner::class)->run('manual', $loop);
    }

    public function test_a_record_committed_out_of_id_order_is_reconciled_and_marked_late(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9003, 5001, 102, 'Es Teh');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenLine(403, 301, 'Es Teh', 1, 'BAR');
        $this->collect();
        $this->assertSame(403, (int) CollectorState::query()->find('kitchen_lines')->watermark_id);

        // Ids 402 / 9002 commit after 403 / 9003 were read: below the watermark.
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng');
        $this->kitchenLine(402, 301, 'Nasi Goreng');
        $this->activity(7001, 'Reprint order 1 Nasi Goreng', 5001);
        $this->collect();
        $this->activity(6999, 'Print checker', 5001);   // below the activity watermark
        $this->collect();

        $late = SourceLine::query()->where('quinos_kitchen_order_line_id', 402)->firstOrFail();
        $this->assertTrue($late->observed_late);
        $this->assertSame('linked', $late->match_status);
        $this->assertFalse(SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->value('observed_late'));
        $this->assertTrue(SalesLineSnapshot::query()->where('quinos_sales_line_id', 9002)->firstOrFail()->observed_late);
        $this->assertTrue((bool) ActivityEvent::query()->where('quinos_activity_log_id', 6999)->value('observed_late'));
    }

    public function test_a_kitchen_line_visible_before_its_order_fetches_the_order_by_key(): void
    {
        $this->bill(5001);
        $this->kitchenOrder(305, 5001);
        $this->kitchenLine(401, 305, 'Nasi Goreng');
        $this->collect();
        // Order 302 commits late; its line 402 is above the line watermark and is read first.
        $this->kitchenOrder(302, 5001);
        $this->quinos()->table('tbl_kitchen_orders')->where('id', 302)->update(['created' => '2026-12-20 12:00:05']);
        $this->kitchenLine(402, 302, 'Es Teh', 1, 'BAR');
        $this->collect();

        $order = SourceOrder::query()->where('quinos_kitchen_order_id', 302)->firstOrFail();
        $this->assertTrue($order->observed_late);
        $this->assertSame($order->id, (int) SourceLine::query()->where('quinos_kitchen_order_line_id', 402)->value('source_order_id'));
    }

    public function test_a_failed_cycle_writes_nothing_and_the_next_cycle_recovers(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->quinos()->getSchemaBuilder()->rename('tbl_kitchen_orders', 'tbl_kitchen_orders_hidden');   // fails mid-cycle

        $this->tick();
        $run = $this->runOnce();
        $this->assertSame(['failed', 'query_error'], [$run->status, $run->error_code]);
        $this->assertSame(0, SalesLineSnapshot::query()->count(), 'the rolled-back cycle left rows behind');
        $this->assertSame(0, (int) CollectorState::query()->find('sales_lines')->watermark_id);
        $g = CollectorState::query()->find('collector');
        $this->assertSame([1, 'query_error'], [(int) $g->consecutive_failures, $g->last_error_code]);
        $this->assertNotNull($g->backoff_until);

        $this->quinos()->getSchemaBuilder()->rename('tbl_kitchen_orders_hidden', 'tbl_kitchen_orders');
        $this->tick(2);
        $this->assertSame('backoff', $this->runOnce()->status);   // still inside the backoff window

        $this->collect(10);
        $g = CollectorState::query()->find('collector');
        $this->assertSame(0, (int) $g->consecutive_failures);
        $this->assertNull($g->backoff_until);
        $this->assertSame('linked', SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->value('match_status'));
    }

    public function test_connection_failures_back_off_open_the_circuit_and_recover(): void
    {
        $this->quinosDown();
        $delays = [];
        foreach (range(1, 5) as $i) {
            $run = $this->runOnce();
            $this->assertSame(['failed', 'connection_refused'], [$run->status, $run->error_code]);
            $g = CollectorState::query()->find('collector');
            $delays[] = (int) Carbon::now()->diffInSeconds($g->backoff_until, true);
            Carbon::setTestNow($g->backoff_until->copy()->addSecond());
        }
        $this->assertSame([5, 10, 20, 40, 60], $delays);   // exponential, then one probe per 60 s
        $this->assertNotNull(CollectorState::query()->find('collector')->circuit_open_since);

        $this->quinosUp();
        $this->collect(1);
        $g = CollectorState::query()->find('collector');
        $this->assertNull($g->circuit_open_since);
        $this->assertSame(0, (int) $g->consecutive_failures);
    }

    public function test_an_outage_longer_than_the_lag_limit_closes_coverage_with_its_reason(): void
    {
        $this->collect();
        $this->quinosDown();
        $this->tick(30);
        $this->runOnce();
        $this->quinosUp();
        Carbon::setTestNow(Carbon::now()->addMinutes(10));
        $this->collect(1);

        $periods = CoveragePeriod::query()->where('stream', 'kitchen_lines')->orderBy('id')->get();
        $this->assertCount(2, $periods);
        $this->assertSame('quinos_unreachable', $periods[0]->ended_reason);
        $this->assertNotNull($periods[0]->covered_to);
        $this->assertNull($periods[1]->covered_to);
    }

    public function test_the_loop_adapts_its_interval_and_stops_before_the_next_scheduled_run(): void
    {
        config(['kitchen.collector.loop_seconds' => 50]);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');   // activity: short interval
        $this->tick();
        $run = $this->runOnce(true);

        $this->assertSame('ok', $run->status);
        $this->assertGreaterThan(1, $run->cycles);
        $slept = app(Sleeper::class)->slept;
        $this->assertSame(5, $slept[0]);   // active interval
    }

    public function test_only_one_collector_runs_at_a_time(): void
    {
        $lock = Cache::lock(CollectorRunner::LOCK, 120);
        $this->assertTrue($lock->get());
        $this->tick();
        $run = $this->runOnce();
        $this->assertSame('skipped_locked', $run->status);
        $lock->release();
    }

    public function test_quinos_cleanup_of_bumped_orders_is_expected_and_other_removals_are_not(): void
    {
        $this->bill(5001);
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['created' => '2026-12-10 12:00:00', 'bumped' => 1, 'bumpedTime' => '2026-12-10 12:20:00']);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['created' => '2026-12-10 12:00:00']);
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Es Teh', 1, 'BAR');
        $this->collect();

        // Quinos deleteBumped removes bumped orders older than 7 days; 302 disappears unexpectedly.
        $this->quinos()->table('tbl_kitchen_order_lines')->whereIn('kitchen_order_id', [301, 302])->delete();
        $this->quinos()->table('tbl_kitchen_orders')->whereIn('id', [301, 302])->delete();
        $this->collect(1000);   // past the slow re-check interval (bumped orders)

        $o301 = SourceOrder::query()->where('quinos_kitchen_order_id', 301)->firstOrFail();
        $o302 = SourceOrder::query()->where('quinos_kitchen_order_id', 302)->firstOrFail();
        $this->assertSame(['removed', true], [$o301->presence, $o301->removal_expected]);
        $this->assertSame(['removed', false], [$o302->presence, $o302->removal_expected]);
        $l401 = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail();
        $this->assertSame(['removed', true], [$l401->presence, $l401->removal_expected]);
        $this->assertSame('removed', SourceLine::query()->where('quinos_kitchen_order_line_id', 402)->value('presence'));
    }

    public function test_bump_and_completion_are_picked_up_by_the_recheck(): void
    {
        $this->bill(5001);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $this->quinos()->table('tbl_kitchen_order_lines')->where('id', 401)->update(['completed' => '2026-12-20 12:09:00', 'employee_id' => 7]);
        $this->quinos()->table('tbl_kitchen_orders')->where('id', 301)->update(['bumped' => 1, 'bumpedTime' => '2026-12-20 12:09:30']);
        $this->collect(40);

        $this->assertTrue(SourceOrder::query()->where('quinos_kitchen_order_id', 301)->firstOrFail()->source_bumped);
        $this->assertSame('2026-12-20 12:09:00', SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail()
            ->source_completed_at->format('Y-m-d H:i:s'));
    }

    public function test_deleted_sales_line_is_kept_as_removed(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        $this->collect();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9002)->delete();
        $this->updateBill(5001, []);
        $this->collect();

        $this->assertSame('removed', SalesLineSnapshot::query()->where('quinos_sales_line_id', 9002)->value('presence'));
        $this->assertSame('present', SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('presence'));
    }

    public function test_terminal_clock_bounds_come_from_continuous_reads_only(): void
    {
        $this->collect();   // previous cycle at T
        // An activity row stamped 40 s ahead of the portal clock by terminal POS-2.
        $this->tick(10);
        $this->activity(7001, 'LOGIN', 0, 'POS-2', Carbon::now()->addSeconds(40)->format('Y-m-d H:i:s'));
        $this->collect(0);

        $clock = TerminalClock::query()->where('terminal', 'POS-2')->firstOrFail();
        $this->assertSame(40, (int) $clock->offset_min_seconds);      // certain: fast by at least 40 s
        $this->assertSame(50, (int) $clock->offset_max_seconds);      // estimate: not visible at the previous cycle
        $this->assertTrue(\App\Services\Kitchen\Clock\ClockEvidence::known('POS-2', Carbon::now()->toDateString(), 5)['known']);

        // After a gap longer than the lag limit no samples are taken.
        Carbon::setTestNow(Carbon::now()->addMinutes(10));
        $this->activity(7002, 'LOGIN', 0, 'POS-3', Carbon::now()->format('Y-m-d H:i:s'));
        $this->collect(0);
        $this->assertNull(TerminalClock::query()->where('terminal', 'POS-3')->first());
    }
}
