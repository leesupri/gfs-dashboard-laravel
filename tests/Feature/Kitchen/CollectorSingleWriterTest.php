<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\KitchenSetting;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Routing\PrinterClassification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.3, Part A (phase6c3-implementation.md, section 2).
 *
 * Settings consistency: the scheduled collector runs its cycles in ONE PHP process for about 50 s. Every cycle reads
 * the kitchen settings and the printer classification once (one snapshot), uses that snapshot for every line of the
 * cycle, and a change saved by another process applies from the next cycle. Work already created keeps its mode.
 *
 * Single writer: every entry point that creates work items takes the builder lock row before inserting, none of them
 * except the collector cycle writes kitchen lines, and a collector run refused by the run lock writes nothing.
 */
class CollectorSingleWriterTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = Station::query()->create(['code' => 'HOT', 'name' => 'Hot kitchen', 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $this->hot->id, 'quinos_printer_id' => 1, 'quinos_printer_name' => 'KITCHEN', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);
        $this->collect();
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function send(int $n, int $item = 101, string $name = 'Nasi Goreng', string $printer = 'KITCHEN'): void
    {
        $this->bill(5100 + $n);
        $this->salesLine((5100 + $n) * 10, 5100 + $n, $item, $name);
        $this->kitchenOrder(600 + $n, 5100 + $n, $printer);
        $this->kitchenLine(700 + $n, 600 + $n, $name, 1, $printer);
    }

    private function workOf(int $n): WorkItem
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 700 + $n)->value('id'))->sole();
    }

    /** Saved the way another process (the settings page) saves it: this process's instances are not told. */
    private function savedElsewhere(int $mode): void
    {
        DB::connection('mysql')->table('kitchen_settings')->updateOrInsert(['scope' => 'station', 'scope_id' => $this->hot->id, 'key' => 'monitor.operating_mode'],
            ['value' => (string) $mode, 'updated_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
    }

    private static function isSnapshotRead(string $sql): bool
    {
        return (bool) preg_match('/^select .* from "kitchen_settings"$/i', trim($sql));
    }

    // ── Settings consistency ─────────────────────────────────────────────────────────

    public function test_a_change_saved_during_a_cycle_waits_for_the_next_cycle_and_the_cycle_reads_settings_once(): void
    {
        $this->savedElsewhere(KitchenSettings::MODE_FULL);
        $this->collect();
        $this->send(1);
        $this->send(2);
        $this->send(3);

        // The change is committed right after the cycle took its snapshot, while its lines are still being placed.
        $snapshots = 0;
        $armed = true;
        DB::listen(function (QueryExecuted $q) use (&$snapshots, &$armed) {
            if (! self::isSnapshotRead($q->sql)) {
                return;
            }
            $snapshots++;
            if ($armed) {
                $armed = false;
                $this->savedElsewhere(KitchenSettings::MODE_ACKNOWLEDGEMENT);
            }
        });
        $this->collect();
        $this->assertSame(1, $snapshots, 'one settings read for the whole cycle: never one per line or per station');
        foreach ([1, 2, 3] as $n) {
            $this->assertSame([WorkItem::MODE_PREPARATION, 'configured_at_creation'], [$this->workOf($n)->workflow_mode, $this->workOf($n)->workflow_mode_basis],
                "line {$n}: every line of one cycle records the same snapshot");
        }

        $this->send(4);
        $this->collect();
        $this->assertSame(WorkItem::MODE_ACKNOWLEDGEMENT, $this->workOf(4)->workflow_mode, 'the change applies from the next cycle');
        $this->assertSame(WorkItem::MODE_PREPARATION, $this->workOf(1)->refresh()->workflow_mode, 'existing work keeps the mode it was created with');
    }

    public function test_a_printer_classified_legacy_by_another_process_applies_from_the_next_cycle(): void
    {
        $this->printer(5, 'asian');
        $this->item(106, 'Dim Sum', [5]);
        $this->collect(301);   // the configuration cycle (every 300 s) observes the new printer before the first line is sent
        $this->send(1, 106, 'Dim Sum', 'asian');
        $this->collect();
        $first = $this->workOf(1);
        $this->assertNotSame('ignored', $first->assignment, 'not classified yet');

        // Saved by another process 10 s later: inside this process's 30 s classification cache, which the cycle flushes.
        DB::connection('mysql')->table('kitchen_settings')->insert(['scope' => PrinterClassification::SCOPE, 'scope_id' => 5, 'key' => PrinterClassification::KEY,
            'value' => (string) PrinterClassification::LEGACY, 'updated_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        $this->send(2, 106, 'Dim Sum', 'asian');
        $this->collect();

        $second = $this->workOf(2);
        $this->assertSame('ignored', $second->assignment);
        $this->assertStringContainsString('Legacy printer #5', (string) $second->routing_note);
        $this->assertSame($first->assignment, $first->refresh()->assignment, 'earlier work is not remapped');
    }

    public function test_kitchen_check_places_lines_with_the_snapshot_its_checkers_use(): void
    {
        $this->savedElsewhere(KitchenSettings::MODE_ACKNOWLEDGEMENT);
        $this->send(1);
        $this->collect();
        // Lines stored without work items (as before the monitor migration): kitchen:check places them.
        DB::connection('mysql')->table('kitchen_work_items')->delete();
        $this->app->forgetScopedInstances();

        $snapshots = 0;
        DB::listen(function (QueryExecuted $q) use (&$snapshots) {
            $snapshots += (int) self::isSnapshotRead($q->sql);
        });
        $this->tick(5);
        app(AcknowledgementChecker::class)->run($this->now());
        $this->assertSame(WorkItem::MODE_ACKNOWLEDGEMENT, $this->workOf(1)->workflow_mode);
        $this->assertSame(1, $snapshots, 'the builder and the checkers of one kitchen:check run share one settings read');
    }

    // ── Single writer ────────────────────────────────────────────────────────────────

    /**
     * @return array{sql: list<string>, lock_at: ?int, first_insert: ?int, line_writes: int}
     */
    private function recordWrites(callable $act): array
    {
        $sql = [];
        DB::listen(function (QueryExecuted $q) use (&$sql) {
            $sql[] = ['sql' => $q->sql, 'bindings' => $q->bindings];
        });
        $act();
        $lockAt = $firstInsert = null;
        $lineWrites = 0;
        foreach ($sql as $i => $q) {
            if ($lockAt === null && preg_match('/^select .* from "kitchen_collector_state" where "stream" = \?/i', $q['sql']) && ($q['bindings'][0] ?? null) === WorkItemBuilder::LOCK_STREAM) {
                $lockAt = $i;
            }
            if ($firstInsert === null && preg_match('/^insert into "kitchen_work_items"/i', $q['sql'])) {
                $firstInsert = $i;
            }
            $lineWrites += (int) (bool) preg_match('/^(insert into|update|delete from) "kitchen_source_lines"/i', $q['sql']);
        }

        return ['sql' => array_column($sql, 'sql'), 'lock_at' => $lockAt, 'first_insert' => $firstInsert, 'line_writes' => $lineWrites];
    }

    private function unplaced(): void
    {
        $this->send(1);
        $this->collect();
        DB::connection('mysql')->table('kitchen_work_items')->delete();
        $this->assertTrue(WorkItemBuilder::behind());
    }

    public function test_the_collector_cycle_takes_the_builder_lock_before_inserting_work(): void
    {
        $this->send(1);
        $w = $this->recordWrites(fn () => $this->collect());
        $this->assertNotNull($w['first_insert']);
        $this->assertNotNull($w['lock_at']);
        $this->assertLessThan($w['first_insert'], $w['lock_at']);
        $this->assertGreaterThan(0, $w['line_writes'], 'the collector cycle is the only writer of kitchen lines');
    }

    public function test_the_monitor_feed_catch_up_takes_the_builder_lock_and_writes_no_kitchen_lines(): void
    {
        $this->unplaced();
        $viewer = $this->kitchenStaff(['kitchen.monitor.all'], 'Lead');
        $w = $this->recordWrites(fn () => $this->actingAsStaff($viewer)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->assertOk());
        $this->assertNotNull($w['first_insert'], 'the feed placed the lines');
        $this->assertLessThan($w['first_insert'], $w['lock_at']);
        $this->assertSame(0, $w['line_writes']);
        $this->assertFalse(WorkItemBuilder::behind());
    }

    public function test_kitchen_check_takes_the_builder_lock_and_writes_no_kitchen_lines(): void
    {
        $this->unplaced();
        $this->tick(5);
        $w = $this->recordWrites(fn () => app(AcknowledgementChecker::class)->run($this->now()));
        $this->assertNotNull($w['first_insert']);
        $this->assertLessThan($w['first_insert'], $w['lock_at']);
        $this->assertSame(0, $w['line_writes']);
        $this->assertSame(1, CollectorState::query()->where('stream', WorkItemBuilder::LOCK_STREAM)->count());
    }

    public function test_a_collector_run_refused_by_the_run_lock_writes_nothing(): void
    {
        $this->send(1);
        $lock = Cache::lock(CollectorRunner::LOCK, 120);
        $this->assertTrue($lock->get());
        try {
            $this->tick();
            $w = $this->recordWrites(function () use (&$run) {
                $run = app(CollectorRunner::class)->run('scheduled', false);
            });
        } finally {
            $lock->release();
        }
        $this->assertSame('skipped_locked', $run->status);
        $writes = array_values(array_filter($w['sql'], fn ($s) => preg_match('/^(insert|update|delete)/i', $s)));
        $this->assertSame(1, count($writes), 'only the run record itself');
        $this->assertMatchesRegularExpression('/^insert into "kitchen_collector_runs"/i', $writes[0]);
        $this->assertSame(0, SourceLine::query()->where('quinos_kitchen_order_line_id', 701)->count());
        $this->assertSame(CollectorRun::query()->latest('id')->value('id'), $run->id);
    }
}
