<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\KitchenSetting;
use App\Models\Kitchen\KitchenSettingChange;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffAuditLog;
use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Monitor\Acknowledgement;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\StationAccess;
use App\Services\Kitchen\Routing\ConfigObservation;
use App\Services\Kitchen\Routing\PrinterClassification;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.2B (phase6c2b-implementation.md): collector reliability after an outage and real-world routing.
 *
 *  - configuration observation gaps: unchanged (bracketed), changed (unobserved), changed without effect (agreed);
 *  - missing-record levels: confirmed, probable (kitchen-record evidence), possible (routing uncertain);
 *  - catch-up rows are history: stored late, no live timing;
 *  - terminals keeping the previous routing after an observed change; bill movements without a transfer record;
 *  - station operating modes; legacy printer classification; exact printer names; idempotent re-runs.
 */
class CollectorReliabilityTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->printer(4, 'GELATO', false);             // Kitchen Display off when monitoring starts
        $this->item(105, 'Gelato Cup', [4]);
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

    private function codes(?int $bill = null): array
    {
        return ExceptionCase::query()->when($bill !== null, fn ($q) => $q->where('quinos_sales_id', $bill))
            ->whereNull('condition_cleared_at')->pluck('code')->sort()->values()->all();
    }

    /** Monitoring runs, then stops for $seconds (no cycle at all); $during runs at $at seconds into the outage. */
    private function outage(int $seconds, array $during): void
    {
        $this->collect();
        $this->collect(60);
        $elapsed = 0;
        ksort($during);
        foreach ($during as $at => $fn) {
            $this->tick($at - $elapsed);
            $elapsed = $at;
            $fn();
        }
        $this->tick($seconds - $elapsed);
        $this->collect(0);
    }

    // ── P1-1 configuration uncertainty ───────────────────────────────────────────────

    public function test_unchanged_configuration_across_an_outage_is_bracketed_and_a_missing_record_is_confirmed(): void
    {
        $this->outage(3600, [1200 => function () {
            $this->bill(5001);
            $this->salesLine(9001, 5001, 101, 'Nasi Goreng');   // never sent to the kitchen
        }]);
        $gap = (new ConfigObservation())->gaps();
        $this->assertCount(1, $gap, 'the configuration was not observed during the outage');

        $s = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->sole();
        $this->assertSame([ConfigObservation::BRACKETED, [1]], [$s->routing_basis, array_map('intval', (array) $s->kds_printer_ids)]);
        $this->assertTrue((bool) $s->observed_late, 'caught up after the outage');

        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5001));
    }

    public function test_a_configuration_change_during_an_outage_makes_a_missing_record_possible_not_confirmed(): void
    {
        $this->outage(3600, [
            600 => fn () => $this->printer(4, 'GELATO', true),   // Kitchen Display switched on while nobody observed
            1500 => function () {
                $this->bill(5001);
                $this->salesLine(9001, 5001, 105, 'Gelato Cup');
            },
        ]);
        $s = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->sole();
        $this->assertSame(ConfigObservation::UNOBSERVED, $s->routing_basis, 'never the last known configuration as if it stayed valid');

        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_POSSIBLE_NOT_OBSERVED'], $this->codes(5001));
        $ex = ExceptionCase::query()->where('code', 'TXN_POSSIBLE_NOT_OBSERVED')->sole();
        $this->assertSame('review', $ex->severity);
        $this->assertSame('possible', $ex->details['level'] ?? null);
    }

    public function test_a_burst_of_possible_missing_records_stays_uncertain_and_names_the_send_times(): void
    {
        // 23 Dec resume replay: 97 possible findings caught up at once were grouped under a burst of severity "error".
        config(['kitchen.exceptions.burst.threshold' => 3]);
        $this->outage(3600, [
            600 => fn () => $this->printer(4, 'GELATO', true),
            1500 => function () {
                foreach ([1, 2, 3] as $i) {
                    $this->bill(5000 + $i);
                    $this->salesLine(9000 + $i, 5000 + $i, 105, 'Gelato Cup');
                }
            },
        ]);
        $this->pastGrace();
        $this->check();

        $burst = ExceptionCase::query()->where('code', 'BURST')->sole();
        $this->assertSame('review', $burst->severity, 'a burst of uncertain findings is not shown as a failure');
        $this->assertTrue((bool) ($burst->details['uncertain'] ?? false));
        $sent = Carbon::parse(SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('source_created_at'));
        $this->assertStringStartsWith('3 × Possible missing kitchen record', $burst->title);
        $this->assertStringContainsString('(sent ' . $sent->format('j M H:i'), $burst->title);
        $this->assertStringContainsString('not confirmed failures', (string) $burst->findings()->value('summary'));
        $this->assertSame(3, ExceptionCase::query()->where('parent_exception_id', $burst->id)->where('severity', 'review')->count());
    }

    public function test_a_kitchen_record_inside_the_gap_makes_the_missing_record_probable(): void
    {
        $this->outage(3600, [
            200 => fn () => $this->printer(4, 'GELATO', true),
            300 => function () {
                $this->bill(5000);
                $this->salesLine(9000, 5000, 105, 'Gelato Cup');
                $this->kitchenOrder(7000, 5000, 'GELATO');
                $this->kitchenLine(8000, 7000, 'Gelato Cup', 1, 'GELATO');   // proves the flag was on
            },
            1500 => function () {
                $this->bill(5001);
                $this->salesLine(9001, 5001, 105, 'Gelato Cup');
            },
        ]);
        $this->pastGrace();
        $this->check();
        $this->assertSame([], $this->codes(5000), 'the sent line is linked');
        $this->assertSame(['TXN_PROBABLE_NOT_OBSERVED'], $this->codes(5001));
        $this->assertSame('warning', ExceptionCase::query()->where('code', 'TXN_PROBABLE_NOT_OBSERVED')->sole()->severity);
    }

    public function test_a_change_without_effect_on_kitchen_display_routing_is_agreed(): void
    {
        $this->outage(3600, [
            600 => fn () => $this->printer(3, 'CASHIER 2', false),   // a paper printer renamed
            1500 => function () {
                $this->bill(5001);
                $this->salesLine(9001, 5001, 103, 'Mixed Platter');
            },
        ]);
        $this->assertSame(ConfigObservation::BRACKETED, SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('routing_basis'),
            'the item itself and its Kitchen Display printers did not change');
        $this->item(106, 'Sate', [1]);
        $this->outage(3600, [
            600 => fn () => $this->item(106, 'Sate', [1, 3]),   // a paper slot added: the Kitchen Display set is the same
            1500 => function () {
                $this->bill(5002);
                $this->salesLine(9002, 5002, 106, 'Sate');
            },
        ]);
        $this->assertSame(ConfigObservation::AGREED, SalesLineSnapshot::query()->where('quinos_sales_line_id', 9002)->value('routing_basis'));
        $this->pastGrace();
        $this->check();
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5002));
    }

    // ── P1-2 catch-up is history ─────────────────────────────────────────────────────

    public function test_rows_caught_up_after_an_outage_are_late_and_raise_no_live_timing(): void
    {
        $this->outage(3600, [600 => function () {
            $this->bill(5001);
            $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
            $this->kitchenOrder(7001, 5001);
            $this->kitchenLine(8001, 7001, 'Nasi Goreng');
        }]);
        $this->bill(5002);
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->kitchenOrder(7002, 5002);
        $this->kitchenLine(8002, 7002, 'Nasi Goreng');
        $run = $this->collect(10);

        $this->assertTrue((bool) SourceLine::query()->where('quinos_kitchen_order_line_id', 8001)->value('observed_late'));
        $this->assertTrue((bool) SourceOrder::query()->where('quinos_kitchen_order_id', 7001)->value('observed_late'));
        $this->assertFalse((bool) SourceLine::query()->where('quinos_kitchen_order_line_id', 8002)->value('observed_late'), 'a live send stays live');
        $this->assertSame('outside_coverage', WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 8001)->value('id'))->value('timing_basis'));
        $this->assertNotNull($run);
        $this->assertNotNull(CoveragePeriod::query()->where('stream', 'kitchen_lines')->whereNull('covered_to')->first());
    }

    public function test_repeated_collector_and_check_runs_change_nothing(): void
    {
        $this->outage(3600, [1200 => function () {
            $this->bill(5001);
            $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        }]);
        $this->pastGrace();
        $this->check();
        $counts = fn () => [SalesLineSnapshot::query()->count(), SourceLine::query()->count(), ExceptionCase::query()->count(),
            ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count()];
        $before = $counts();
        $again = $this->check();
        $this->collect(0);
        $this->collect(5);
        $this->check();
        $this->assertSame(0, $again['created']);
        $this->assertSame($before, $counts(), 'recovery is idempotent: no duplicate rows or exceptions');
    }

    // ── P2-1 terminal configuration caching ──────────────────────────────────────────

    public function test_a_terminal_still_using_the_previous_routing_is_reported_once_as_previous_routing(): void
    {
        $this->collect();
        $this->item(102, 'Es Teh', [1]);   // moved from BAR to KITCHEN
        foreach (range(1, 5) as $i) {
            $this->collect(90);            // a configuration read observes the change
        }
        $this->tick(200);
        $this->bill(5002);
        $this->salesLine(9002, 5002, 102, 'Es Teh');
        $this->kitchenOrder(7002, 5002, 'BAR');
        $this->kitchenLine(8002, 7002, 'Es Teh', 1, 'BAR');   // the terminal kept the old routing
        $this->bill(5003);
        $this->salesLine(9003, 5003, 102, 'Es Teh');          // no kitchen record under either routing
        $this->collect();
        $this->pastGrace();
        $this->check();

        $this->assertSame([], $this->codes(5002), 'no routing error on the bill itself');
        $prev = ExceptionCase::query()->where('code', 'ROUTING_PREVIOUS_IN_USE')->sole();   // one per item and change, not per record
        $this->assertSame('info', $prev->severity);
        $this->assertStringStartsWith('ROUTING_PREVIOUS_IN_USE|item:102@', $prev->fingerprint);
        $this->assertSame(['TXN_EXPECTED_NOT_OBSERVED'], $this->codes(5003), 'every candidate routes it: still a confirmed missing record');
    }

    // ── P2-2 bill movement without a transfer record ─────────────────────────────────

    public function test_a_kitchen_record_on_another_bill_is_a_move_candidate_not_a_missing_record(): void
    {
        $this->collect();
        $this->bill(5001, 'HALL A1');
        $this->bill(5002, 'HALL B2');
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(7002, 5002, 'KITCHEN', ['tableName' => 'HALL B2']);
        $this->kitchenLine(8002, 7002, 'Nasi Goreng');   // sent under the other bill (another table), which has no such line
        $this->collect();
        $this->pastGrace();
        $this->check();

        $this->assertSame(['TXN_UNLOGGED_MOVE_CANDIDATE'], $this->codes(5001));
        $this->assertSame(0, ExceptionCase::query()->whereIn('code', ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_KITCHEN_LINE_UNLINKED'])->count());
        $this->assertSame('unlinked', SourceLine::query()->where('quinos_kitchen_order_line_id', 8002)->value('match_status'), 'nothing is linked by guessing');
    }

    // ── Part B: exact names and legacy printers ──────────────────────────────────────

    public function test_printer_names_are_kept_exactly_including_trailing_spaces(): void
    {
        $this->printer(6, 'cake printer ');
        $this->item(107, 'Tiramisu', [6]);
        $this->collect();
        $this->bill(5001);
        $this->salesLine(9001, 5001, 107, 'Tiramisu');
        $this->kitchenOrder(7001, 5001, 'cake printer ');
        $this->kitchenLine(8001, 7001, 'Tiramisu', 1, 'cake printer ');
        $this->collect();

        $this->assertSame('cake printer ', PrinterSnapshot::query()->where('quinos_printer_id', 6)->whereNull('observed_to')->value('name'));
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 8001)->sole();
        $this->assertSame(['cake printer ', [6]], [$k->station_raw, array_map('intval', (array) $k->routing_printer_ids)]);
    }

    public function test_a_printer_classified_legacy_creates_no_station_work_and_is_reported_as_legacy_routing(): void
    {
        $this->printer(5, 'asian', true, false);   // inactive, but Kitchen Display on: Quinos still writes records
        $this->item(106, 'Dim Sum', [5]);
        $this->collect();
        app(ConfigIntegrityChecker::class)->run($this->now());
        $this->assertTrue(ExceptionCase::query()->where('fingerprint', 'ROUTING_UNMAPPED_PRINTER|printer:5')->whereNull('condition_cleared_at')->exists());

        $admin = $this->kitchenStaff(['kitchen.stations.manage', 'kitchen.stations.view'], 'Admin');
        $this->actingAsStaff($this->kitchenStaff(['kitchen.stations.view'], 'Viewer'))
            ->post(route('kitchen.printers.classify', 5), ['class' => 1, 'reason' => 'Asian printer is no longer used'])->assertForbidden();
        $this->actingAsStaff($admin)->get(route('kitchen.printers.show', 5))->assertOk()->assertSee('Portal classification')->assertSee('Not classified');
        $this->actingAsStaff($admin)->post(route('kitchen.printers.classify', 5), ['class' => 1, 'reason' => 'Asian printer is no longer used', 'expected' => 0])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue(PrinterClassification::isLegacy(5));
        $this->assertTrue(KitchenSettingChange::query()->where(['scope' => 'printer', 'scope_id' => 5, 'key' => PrinterClassification::KEY])->exists());
        $this->assertTrue(StaffAuditLog::query()->where('action', 'kitchen_printer.classify')->exists());

        $this->tick(10);
        app(ConfigIntegrityChecker::class)->run($this->now());
        $this->assertNotNull(ExceptionCase::query()->where('fingerprint', 'ROUTING_UNMAPPED_PRINTER|printer:5')->value('condition_cleared_at'));
        $legacy = ExceptionCase::query()->where('fingerprint', 'CFG_LEGACY_PRINTER_ROUTED|printer:5')->sole();
        $this->assertSame('info', $legacy->severity);

        $this->bill(5001);
        $this->salesLine(9001, 5001, 106, 'Dim Sum');
        $this->kitchenOrder(7001, 5001, 'asian');
        $this->kitchenLine(8001, 7001, 'Dim Sum', 1, 'asian');
        $this->collect();
        $w = WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 8001)->value('id'))->sole();
        $this->assertSame('ignored', $w->assignment);
        $this->assertStringContainsString('Legacy printer #5', (string) $w->routing_note);
    }

    public function test_new_records_on_a_legacy_printer_are_reported_and_earlier_ones_stay_history(): void
    {
        // Phase 6C.2F Part 4: legacy routes keep their historical evidence and report unexpected new activity.
        $this->printer(5, 'asian', true, false);
        $this->item(106, 'Dim Sum', [5]);
        $this->collect();
        $this->bill(5001);
        $this->salesLine(9001, 5001, 106, 'Dim Sum');
        $this->kitchenOrder(7001, 5001, 'asian');
        $this->kitchenLine(8001, 7001, 'Dim Sum', 1, 'asian');   // before the classification: history
        $this->collect();
        $this->tick(60);
        app(PrinterClassification::class)->set($this->kitchenStaff(['kitchen.stations.manage'], 'Admin'), 5, PrinterClassification::LEGACY, 'Asian printer retired', null);
        $this->tick(60);
        $this->bill(5002);
        $this->salesLine(9002, 5002, 106, 'Dim Sum');
        $this->kitchenOrder(7002, 5002, 'asian');
        $this->kitchenLine(8002, 7002, 'Dim Sum', 1, 'asian');   // after it: unexpected
        $this->collect();
        $this->pastGrace();
        $this->check();
        $this->check();

        $ex = ExceptionCase::query()->where('code', 'ROUTING_LEGACY_PRINTER_ACTIVITY')->sole();
        $this->assertSame('review', $ex->severity);
        $this->assertSame([8002], $ex->details['kitchen_lines'], 'only the record sent after the classification');
        $this->assertSame(1, (int) $ex->details['records']);
        $this->assertSame(['LEGACY_CLASSIFICATION', 'KITCHEN_RECORDS_AFTER_CLASSIFICATION'], $ex->findings()->orderBy('id')->pluck('finding_code')->all());
        $work = fn (int $k) => WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $k)->value('id'))->sole();
        $this->assertSame(['unassigned', 0], [$work(8001)->assignment, (int) $work(8001)->station_key], 'placed before the classification: kept as it was');
        $this->assertSame(['ignored', 0], [$work(8002)->assignment, (int) $work(8002)->station_key], 'no station work from a legacy printer');
        $this->assertSame(2, SourceLine::query()->whereIn('quinos_kitchen_order_line_id', [8001, 8002])->where('presence', 'present')->count(), 'evidence kept');
    }

    public function test_a_long_running_collector_keeps_no_matching_or_placement_state_between_cycles(): void
    {
        // Phase 6C.2C (P4): the runner keeps one collector for a whole --loop; the matcher and the work-item builder
        // held the last cycle's models (8,192 sales lines after one catch-up cycle on the local copy) until the next.
        $collector = app(\App\Services\Kitchen\Collector\KitchenCollector::class);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 201, 'Extra Telur', 1, ['parent_id' => 9001]);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => 'Extra Telur']);
        $this->tick(10);
        $collector->cycle($this->now());
        $this->assertSame(1, WorkItem::query()->count());

        $state = function (object $o, array $names): array {
            $out = [];
            foreach ($names as $n) {
                $p = new \ReflectionProperty($o, $n);
                $v = $p->isInitialized($o) ? $p->getValue($o) : null;
                $out[$n] = is_countable($v) ? count($v) : ($v === null ? 0 : ($v instanceof \App\Services\Kitchen\Routing\RoutingRules ? (int) ! $v->isEmpty() : 1));
            }

            return $out;
        };
        $matcher = (new \ReflectionProperty($collector, 'matcher'))->getValue($collector);
        $builder = (new \ReflectionProperty($collector, 'workItems'))->getValue($collector);
        $matcherState = ['orders', 'open', 'sales', 'used', 'rejected', 'linked', 'ambiguous', 'desired', 'groups', 'confirmedSales'];
        $this->assertSame(array_fill_keys($matcherState, 0), $state($matcher, $matcherState));
        $this->assertSame(array_fill_keys(['subjects', 'placedByQuinos', 'rules'], 0), $state($builder, ['subjects', 'placedByQuinos', 'rules']));
    }

    public function test_a_recheck_of_unchanged_records_writes_their_seen_times_in_bulk_and_still_finds_a_bump(): void
    {
        // Phase 6C.2C (P4): the fast re-check read and saved every kitchen order and line one by one (two queries per
        // record, and the routing decomposed again for every line), and every open bill likewise. Unchanged records now
        // get their seen times in one statement; a changed one is still saved with its change.
        for ($i = 0; $i < 30; $i++) {
            $this->bill(5100 + $i);
            $this->salesLine(9100 + $i, 5100 + $i, 101, 'Nasi Goreng');
            $this->kitchenOrder(3100 + $i, 5100 + $i);
            $this->kitchenLine(4100 + $i, 3100 + $i, 'Nasi Goreng');
        }
        $this->collect();
        $this->quinos()->table('tbl_kitchen_orders')->where('id', 3105)->update(['bumped' => 1, 'bumpedTime' => $this->now()]);

        $perRow = 0;
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$perRow) {
            if (preg_match('/"quinos_kitchen_order(_line)?_id" = \?|update "kitchen_source_(orders|lines)" set "last_seen_at" .* where "id" = \?|from "kitchen_bill_snapshots" where "quinos_sales_id" = \?|update "kitchen_bill_snapshots" set "last_seen_at" = \?, "updated_at" = \? where "id" = \?/', $q->sql)) {
                $perRow++;
            }
        });
        $this->collect(31);   // past fast_every_seconds: every order is due for its re-check

        $now = $this->now();
        $this->assertSame(0, $perRow, 'records were read or saved one by one');
        $this->assertTrue((bool) SourceOrder::query()->where('quinos_kitchen_order_id', 3105)->value('source_bumped'));
        $this->assertSame(30, SourceOrder::query()->where('last_rechecked_at', $now)->where('last_seen_at', $now)->count());
        $this->assertSame(30, SourceLine::query()->where('last_rechecked_at', $now)->where('last_seen_at', $now)->count());
        $this->assertSame(30, SourceLine::query()->where('routing_status', 'exact')->count());
        $this->assertSame(30, \App\Models\Kitchen\BillSnapshot::query()->where('last_seen_at', $now)->count());   // open bills, read every cycle
    }

    public function test_the_printer_classification_cache_never_outlives_its_application_or_thirty_seconds(): void
    {
        // Regression (found by the full Kitchen run): a process-wide cache leaked one test's legacy printer into the next.
        $this->assertFalse(PrinterClassification::isLegacy(6));
        KitchenSetting::query()->create(['scope' => PrinterClassification::SCOPE, 'scope_id' => 6, 'key' => PrinterClassification::KEY, 'value' => '1',
            'updated_by' => $this->kitchenStaff([], 'Other')->id]);
        $this->assertFalse(PrinterClassification::isLegacy(6));          // a write made elsewhere is reused for a short time only
        $this->travel(31)->seconds();
        $this->assertTrue(PrinterClassification::isLegacy(6));

        $this->refreshApplication();                                       // a new application (request, test, command) reads afresh
        $this->setUpKitchen();
        $this->assertFalse(PrinterClassification::isLegacy(6));
    }

    // ── Part D: station operating modes ──────────────────────────────────────────────

    public function test_operating_mode_resolution_defaults_to_observation_and_reads_the_former_switch(): void
    {
        config(['kitchen.monitor.operating_mode' => 1]);
        $settings = app(KitchenSettings::class);
        $staff = $this->kitchenStaff(['kitchen.monitor.configure'], 'Config');
        $this->assertSame([KitchenSettings::MODE_OBSERVATION, 'default'], [$settings->operatingMode(null), $settings->describeOperatingMode(null)['source']]);

        $settings->set($staff, 'monitor.track_preparation', 0, null, 'Former switch: acknowledgement only', null);
        $this->assertSame([KitchenSettings::MODE_ACKNOWLEDGEMENT, 'legacy_system'], [$settings->operatingMode(null), $settings->describeOperatingMode(null)['source']]);
        $settings->set($staff, 'monitor.operating_mode', 3, null, 'Full workflow for the kitchen', null);
        $this->assertSame([KitchenSettings::MODE_FULL, 'system'], [$settings->operatingMode(null), $settings->describe('monitor.operating_mode')['source']]);
        $settings->set($staff, 'monitor.track_preparation', 0, 7, 'Station 7 works from tickets', null);
        $this->assertSame([KitchenSettings::MODE_ACKNOWLEDGEMENT, WorkItem::MODE_ACKNOWLEDGEMENT], [$settings->operatingMode(7), $settings->workflowMode(7)]);
        $settings->set($staff, 'monitor.operating_mode', 1, 7, 'Station 7 observed only', null);
        $this->assertSame([WorkItem::MODE_OBSERVATION, 'station'], [$settings->workflowMode(7), $settings->describeOperatingMode(7)['source']]);
        $this->assertSame(KitchenSettings::MODE_FULL, $settings->operatingMode(8), 'other stations follow the system setting');
    }

    public function test_an_observation_only_station_raises_no_workflow_alert_but_missing_records_are_still_found(): void
    {
        config(['kitchen.monitor.operating_mode' => 1]);
        $this->collect();
        $s = Station::query()->create(['code' => 'HOT', 'name' => 'Hot kitchen', 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => 1, 'quinos_printer_name' => 'KITCHEN', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);
        $this->collect();
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 103, 'Mixed Platter');   // never sent
        $this->kitchenOrder(7001, 5001);
        $this->kitchenLine(8001, 7001, 'Nasi Goreng');
        $this->collect();

        $w = WorkItem::query()->where('station_key', $s->id)->sole();
        $this->assertSame([WorkItem::MODE_OBSERVATION, WorkItem::ROLE_OBSERVER], [$w->workflow_mode, $w->coord_role]);
        $cook = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.acknowledge'], 'Cook');
        $r = app(Acknowledgement::class)->acknowledge($cook, new StationAccess($cook), [$w->id], 'req-obs-1', 'item', null, $this->now());
        $this->assertSame('observation_only', $r['results'][0]['result']);
        $this->assertSame('pending', $w->refresh()->status);

        $this->pastGrace();
        $ack = app(AcknowledgementChecker::class)->run($this->now());
        $this->check();
        $this->assertSame(0, ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->count(), json_encode($ack));
        $this->assertContains('TXN_EXPECTED_NOT_OBSERVED', $this->codes(5001));
    }
}
