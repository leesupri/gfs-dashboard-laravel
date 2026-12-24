<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\KitchenSetting;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Monitor\WorkItemIntegrity;
use App\Services\Kitchen\Monitor\WorkItemIntegrityException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6C.2F, Part 1 (phase6c2f-implementation.md): work items are inserted explicitly, never with INSERT IGNORE.
 * Existing placements are read (locking read) and left alone; new ones are validated and inserted with a plain INSERT;
 * an invalid row, a database rejection or an unexpected conflict rolls the cycle back, and the next cycle completes.
 */
class WorkItemInsertionTest extends TestCase
{
    use KitchenQuinosFixture;

    private Station $hot;

    private Station $bar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function station(string $code, int $printer): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);

        return $s;
    }

    private function lineId(int $quinosLine): int
    {
        return (int) SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id');
    }

    /** @return list<int> station keys of a kitchen line's work items */
    private function stations(int $quinosLine): array
    {
        return WorkItem::query()->where('source_line_id', $this->lineId($quinosLine))->orderBy('station_key')->pluck('station_key')->map(fn ($v) => (int) $v)->all();
    }

    private function sharedOrder(int $bill = 5001, int $order = 301, int $line = 401): void
    {
        $this->bill($bill);
        $this->salesLine($bill * 10, $bill, 103, 'Mixed Platter');
        $this->kitchenOrder($order, $bill, 'KITCHENBAR');
        $this->kitchenLine($line, $order, 'Mixed Platter', 1, 'KITCHENBAR');
    }

    private function failedRun(): \App\Models\Kitchen\CollectorRun
    {
        $this->tick(10);

        return app(CollectorRunner::class)->run('manual', false);
    }

    // ── Validation: the same rules on every database ─────────────────────────────────

    public function test_the_validator_rejects_missing_invalid_and_oversized_values(): void
    {
        $valid = ['source_line_id' => 7, 'source_order_id' => 3, 'station_key' => 2, 'station_id' => 2, 'printer_ids' => [1], 'assignment' => 'mapped',
            'routing_status' => 'exact', 'routing_class' => 'confirmed', 'routing_note' => null, 'eligible_at' => '2026-12-20 12:00:00', 'timing_basis' => 'observed',
            'prep_delay_seconds' => 0, 'status' => 'pending', 'version' => 1, 'created_at' => '2026-12-20 12:00:00', 'updated_at' => '2026-12-20 12:00:00'];
        $this->assertSame([], WorkItemIntegrity::problems($valid));
        $this->assertSame('[1]', WorkItemIntegrity::row($valid)['printer_ids']);

        $cases = [
            'assignment is missing' => ['assignment' => null],
            'timing_basis is missing' => ['timing_basis' => ''],
            'status is missing' => ['status' => null],
            'routing_note is longer than 255' => ['routing_note' => str_repeat('x', 256)],
            'routing_status is longer than 30' => ['routing_status' => str_repeat('s', 31)],
            'assignment "assigned" is not one of' => ['assignment' => 'assigned'],
            'timing_basis "late" is not one of' => ['timing_basis' => 'late'],
            'a mapped item needs a station' => ['station_id' => null],
            'printer_ids is not a list of printer ids' => ['printer_ids' => ['KITCHEN']],
            'unknown column colour' => ['colour' => 'red'],
            'eligible_at is not a date and time' => ['eligible_at' => 'soon'],
            'workflow_mode "busy" is not a workflow mode' => ['workflow_mode' => 'busy'],
            'source_line_id is not a positive integer' => ['source_line_id' => '7'],
        ];
        foreach ($cases as $expected => $change) {
            $problems = implode('; ', WorkItemIntegrity::problems($change + $valid));
            $this->assertStringContainsString($expected, $problems, json_encode($change));
        }
        $this->assertStringContainsString('has no station', implode('; ', WorkItemIntegrity::problems(['assignment' => 'unassigned'] + $valid)));
        $this->expectException(WorkItemIntegrityException::class);
        WorkItemIntegrity::row(['routing_note' => str_repeat('x', 256)] + $valid);
    }

    public function test_every_row_the_builder_writes_meets_the_rules(): void
    {
        $this->sharedOrder();
        $this->kitchenOrder(302, 5001, 'GRILL');
        $this->kitchenLine(402, 302, 'Sate', 1, 'GRILL');   // unknown station text: unassigned
        $this->collect();
        $rows = DB::connection('mysql')->table('kitchen_work_items')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(3, $rows);
        foreach ($rows as $r) {
            $planned = array_intersect_key($r, array_flip(['source_line_id', 'source_order_id', 'station_key', 'station_id', 'assignment', 'routing_status',
                'routing_class', 'routing_note', 'eligible_at', 'timing_basis', 'prep_delay_seconds', 'status', 'version', 'created_at', 'updated_at']));
            $planned = array_map(fn ($v) => is_numeric($v) && ! str_contains((string) $v, '-') && ! str_contains((string) $v, '.') ? (int) $v : $v, $planned);
            $planned['printer_ids'] = $r['printer_ids'] === null ? null : json_decode($r['printer_ids'], true);
            $this->assertSame([], WorkItemIntegrity::problems($planned), json_encode($r));
        }
    }

    // ── Database rejection, conflicts and partial failures roll the cycle back ──────

    public function test_a_database_rejection_of_a_work_item_fails_the_cycle_and_the_next_cycle_places_every_line(): void
    {
        // A required value the database refuses (simulated with a trigger: what NOT NULL / CHECK does on MariaDB in strict mode).
        DB::connection('mysql')->unprepared("CREATE TRIGGER reject_work_item BEFORE INSERT ON kitchen_work_items WHEN NEW.station_key = {$this->bar->id}
            BEGIN SELECT RAISE(ABORT, 'NOT NULL constraint failed: kitchen_work_items.timing_basis'); END");
        $this->sharedOrder();
        $wm = CollectorState::query()->where('stream', '!=', WorkItemBuilder::LOCK_STREAM)->pluck('watermark_id', 'stream')->all();
        $run = $this->failedRun();
        $this->assertSame('failed', $run->status, 'never skipped: OR IGNORE would have dropped the BAR row and moved on');
        $this->assertSame(0, WorkItem::query()->count(), 'the HOT row of the same INSERT and the cycle rolled back');
        $this->assertSame(0, SourceLine::query()->count());
        $this->assertSame($wm, CollectorState::query()->where('stream', '!=', WorkItemBuilder::LOCK_STREAM)->pluck('watermark_id', 'stream')->all());

        DB::connection('mysql')->unprepared('DROP TRIGGER reject_work_item');
        $this->tick(600);
        $this->collect(0);
        $this->assertSame([$this->hot->id, $this->bar->id], $this->stations(401));
    }

    public function test_an_unexpected_conflict_fails_the_cycle_instead_of_being_ignored(): void
    {
        $this->sharedOrder();
        // A writer that bypasses the builder lock stores the BAR item after the builder read the existing pairs.
        $planted = false;
        DB::listen(function (QueryExecuted $q) use (&$planted) {
            if (! $planted && str_contains($q->sql, 'from "kitchen_work_items" where "source_line_id" in')) {
                $planted = true;
                $line = (int) SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->value('id');
                DB::connection('mysql')->table('kitchen_work_items')->insert(['source_line_id' => $line, 'station_key' => $this->bar->id, 'station_id' => $this->bar->id,
                    'assignment' => 'mapped', 'timing_basis' => 'observed', 'status' => 'acknowledged', 'version' => 1, 'routing_note' => 'PLANTED',
                    'created_at' => $this->now(), 'updated_at' => $this->now()]);
            }
        });
        $run = $this->failedRun();
        $this->assertSame('failed', $run->status, 'a unique-key conflict is an error');
        $this->assertSame(0, WorkItem::query()->count(), 'the planted row was in the cycle transaction and rolled back with it');

        $this->tick(600);
        $this->collect(0);
        $this->assertSame([$this->hot->id, $this->bar->id], $this->stations(401));
        $this->assertSame(0, WorkItem::query()->where('routing_note', 'PLANTED')->count());
        $this->assertSame(['pending'], WorkItem::query()->pluck('status')->unique()->values()->all());
    }

    public function test_a_failure_in_the_second_insert_chunk_rolls_back_the_first_and_a_restart_places_everything_once(): void
    {
        $this->bill(5001);
        $this->salesLine(50010, 5001, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(301, 5001);
        foreach (range(1, WorkItemBuilder::INSERT_CHUNK + 15) as $i) {
            $this->kitchenLine(1000 + $i, 301, 'Nasi Goreng');
        }
        $inserts = 0;
        $armed = true;
        DB::listen(function (QueryExecuted $q) use (&$inserts, &$armed) {
            if ($armed && str_starts_with($q->sql, 'insert into "kitchen_work_items"') && ++$inserts === 2) {
                $armed = false;
                throw new \RuntimeException('injected failure in the second chunk of work items');
            }
        });
        $run = $this->failedRun();
        $this->assertSame('failed', $run->status);
        $this->assertSame(0, WorkItem::query()->count(), 'the first chunk of 200 rolled back with the cycle');
        $this->assertSame(0, SourceLine::query()->count());

        $this->tick(600);
        $this->collect(0);
        $this->assertSame(WorkItemBuilder::INSERT_CHUNK + 15, WorkItem::query()->count());
        $this->assertSame(0, WorkItem::query()->selectRaw('source_line_id, station_key, count(*) n')->groupBy('source_line_id', 'station_key')
            ->havingRaw('count(*) > 1')->get()->count(), 'no duplicate after the restart');
        $this->assertSame(SourceLine::query()->count(), WorkItem::query()->distinct()->count('source_line_id'), 'no line without work (no gap)');
    }

    // ── Existing work is kept; repeated and concurrent builders are idempotent ──────

    public function test_an_existing_placement_is_kept_untouched_and_only_the_missing_one_is_inserted(): void
    {
        $this->sharedOrder();
        // The builder's cursor is a plain read: on MariaDB (REPEATABLE READ) a long cycle transaction may read it from a snapshot
        // older than another writer's commit. Simulated: right after the cursor read, the HOT item appears (and the cook started it).
        $locked = false;
        $done = false;
        DB::listen(function (QueryExecuted $q) use (&$locked, &$done) {
            if (str_contains($q->sql, 'from "kitchen_collector_state" where "stream" = ?') && in_array(WorkItemBuilder::LOCK_STREAM, $q->bindings, true)) {
                $locked = true;
            }
            if ($locked && ! $done && str_contains($q->sql, 'select max("source_line_id")')) {
                $done = true;
                $line = (int) SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->value('id');
                DB::connection('mysql')->table('kitchen_work_items')->insert(['source_line_id' => $line, 'station_key' => $this->hot->id, 'station_id' => $this->hot->id,
                    'assignment' => 'mapped', 'timing_basis' => 'observed', 'status' => 'preparing', 'qty_started' => 1, 'version' => 3,
                    'routing_note' => 'placed earlier', 'created_at' => '2026-12-20 11:00:00', 'updated_at' => '2026-12-20 11:05:00']);
            }
        });
        $this->collect();
        $hot = WorkItem::query()->where('station_key', $this->hot->id)->sole();
        // (The reconciler later in the cycle records the source quantities it saw; the builder itself changed nothing.)
        $this->assertSame(['preparing', 3, 1.0, 'placed earlier', '2026-12-20 11:00:00'],
            [$hot->status, (int) $hot->version, (float) $hot->qty_started, $hot->routing_note, $hot->created_at->format('Y-m-d H:i:s')], 'progress and history untouched');
        $this->assertSame([$this->hot->id, $this->bar->id], $this->stations(401));
        $this->assertSame('pending', WorkItem::query()->where('station_key', $this->bar->id)->sole()->status);
    }

    public function test_repeated_builders_create_nothing_twice_and_take_one_lock_row(): void
    {
        $this->sharedOrder();
        $this->collect();
        $before = WorkItem::query()->orderBy('id')->get()->toArray();
        $builder = new WorkItemBuilder();
        $again = $builder->sync($this->now());
        $this->assertSame(0, $again['created']);
        // A builder that would re-read lines already placed (as after a snapshot older than another builder's commit).
        DB::connection('mysql')->table('kitchen_work_items')->where('station_key', $this->bar->id)->delete();
        $rebuilt = (new WorkItemBuilder())->sync($this->now());
        $this->assertSame(0, $rebuilt['created'], 'the cursor has moved past the line: a deleted row is reported by the audit, never recreated silently');
        $this->assertSame(1, CollectorState::query()->where('stream', WorkItemBuilder::LOCK_STREAM)->count());
        $this->assertCount(count($before) - 1, WorkItem::query()->get());
    }

    public function test_the_monitor_feed_catch_up_and_the_collector_share_the_builder_without_duplicates(): void
    {
        $this->sharedOrder();
        // Lines stored without work items (as before the monitor migration): the feed places them, the next cycle adds nothing.
        $this->collect();
        DB::connection('mysql')->table('kitchen_work_items')->delete();
        DB::connection('mysql')->table('kitchen_collector_state')->where('stream', WorkItemBuilder::LOCK_STREAM)->delete();
        $this->assertTrue(WorkItemBuilder::behind());
        $first = (new WorkItemBuilder())->sync($this->now());
        $this->assertSame(2, $first['created']);
        $this->collect();
        $this->assertSame([$this->hot->id, $this->bar->id], $this->stations(401));
        $this->assertFalse(WorkItemBuilder::behind());
    }

    public function test_a_long_running_builder_records_the_operating_mode_staff_changed_since_its_previous_run(): void
    {
        // Phase 6C.2G, MariaDB verification (round wb-a7): the scheduled collector runs its cycles in ONE process for about
        // 50 s, and the container's KitchenSettings keeps the rows it read first. A change saved by another process (the
        // settings page) must still reach the next cycle's new work.
        $mode = fn (int $m) => KitchenSetting::query()->updateOrCreate(['scope' => 'station', 'scope_id' => $this->hot->id, 'key' => 'monitor.operating_mode'],
            ['value' => (string) $m, 'updated_by' => 1]);
        $send = function (int $n) {
            $this->bill(5100 + $n);
            $this->salesLine((5100 + $n) * 10, 5100 + $n, 101, 'Nasi Goreng');
            $this->kitchenOrder(600 + $n, 5100 + $n);
            $this->kitchenLine(700 + $n, 600 + $n, 'Nasi Goreng', 1);
        };
        $mode(KitchenSettings::MODE_FULL);
        $send(1);
        $this->collect();
        $this->assertSame(KitchenSettings::MODE_FULL, app(KitchenSettings::class)->operatingMode($this->hot->id), 'this process has read the settings');
        $first = WorkItem::query()->where('source_line_id', $this->lineId(701))->sole();
        $this->assertSame(WorkItem::MODE_PREPARATION, $first->workflow_mode);

        $mode(KitchenSettings::MODE_ACKNOWLEDGEMENT);   // saved by another process: this process's container instance is not told
        $send(2);
        $this->collect();

        $second = WorkItem::query()->where('source_line_id', $this->lineId(702))->sole();
        $this->assertSame([WorkItem::MODE_ACKNOWLEDGEMENT, 'configured_at_creation'], [$second->workflow_mode, $second->workflow_mode_basis],
            'new work records the mode in force when it is created');
        $this->assertSame(WorkItem::MODE_PREPARATION, $first->refresh()->workflow_mode, 'existing work keeps the mode it was created with');
    }

    // ── The read-only audit ─────────────────────────────────────────────────────────

    public function test_the_audit_reports_gaps_and_malformed_rows_and_writes_nothing(): void
    {
        $this->sharedOrder();
        $this->sharedOrder(5002, 302, 402);
        $this->collect();
        $this->sharedOrder(5003, 303, 403);
        $this->collect();
        $db = DB::connection('mysql');
        // A gap behind the cursor (a skipped row) and a malformed row (an empty value a database defaulted).
        $db->table('kitchen_work_items')->where('source_line_id', $this->lineId(402))->delete();
        $db->table('kitchen_work_items')->where('source_line_id', $this->lineId(401))->where('station_key', $this->bar->id)->update(['timing_basis' => '']);
        $count = $db->table('kitchen_work_items')->count();

        $writes = 0;
        DB::listen(function (QueryExecuted $q) use (&$writes) {
            if (! preg_match('/^\s*(select|pragma)/i', $q->sql)) {
                $writes++;
            }
        });
        $this->assertSame(1, Artisan::call('kitchen:work-item-audit', ['--json' => true]), 'problems found: exit code 1');
        $report = json_decode(Artisan::output(), true);
        $this->assertSame(0, $writes, 'read only');
        $this->assertSame($count, $db->table('kitchen_work_items')->count());
        $this->assertSame([402], array_column($report['lines_without_work'], 'quinos_kitchen_order_line_id'));
        $this->assertSame(1, $report['summary']['malformed_rows']);
        $this->assertStringContainsString('timing_basis is missing', $report['malformed'][0]['problems'][0]);
        $this->assertSame(0, $report['summary']['duplicates']);
        $this->assertFalse($report['repairs_made']);
    }
}
