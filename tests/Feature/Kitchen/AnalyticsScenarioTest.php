<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Simulation\AnalyticsScenario;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6C.2 acceptance (phase6c2-implementation.md §15.7): the deterministic analytics scenario, built into in-memory
 * SQLite here exactly as `kitchen:simulate analytics` builds it into the analytics profile's files. Every planned
 * duration statistic must equal the KitchenMetrics figure, and the same anchor must give the same rows.
 */
class AnalyticsScenarioTest extends TestCase
{
    use KitchenQuinosFixture;

    private const NOW = '2026-12-20 21:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        // Fifteen days of synthetic kitchen evidence (about 1,100 sends and 2,500 items) in memory, built and read back:
        // after other tests in the same process the default 128 MB is not always enough. This class only.
        ini_set('memory_limit', '512M');
        $this->setUpKitchen(self::NOW);
    }

    private function build(): AnalyticsScenario
    {
        $s = new AnalyticsScenario(Carbon::parse(self::NOW, AnalyticsWindow::TIMEZONE));
        $s->build();

        return $s;
    }

    public function test_every_planned_figure_equals_the_kitchen_metrics_figure(): void
    {
        $checks = $this->build()->verify();
        $this->assertGreaterThanOrEqual(50, count($checks));
        $failed = array_filter($checks, fn ($c) => ! $c['pass']);
        $this->assertSame([], array_values(array_map(fn ($c) => "{$c['scenario']}: {$c['check']} ({$c['detail']})", $failed)));
    }

    public function test_the_scenario_is_deterministic_and_realistic(): void
    {
        $this->build();
        $fingerprint = fn () => sha1(json_encode([
            // Station codes, not ids (ids keep counting after the delete below).
            DB::table('kitchen_work_items as w')->join('kitchen_stations as s', 's.id', '=', 'w.station_key')->orderBy('w.id')
                ->get(['s.code', 'w.eligible_at', 'w.acknowledged_at', 'w.prep_started_at', 'w.ready_at', 'w.timing_basis'])->all(),
            DB::table('kitchen_service_events')->orderBy('id')->get(['event', 'quantity', 'created_at'])->all(),
            DB::table('kitchen_exception_events')->orderBy('id')->get(['event', 'from_value', 'to_value', 'created_at'])->all(),
        ]));
        $first = $fingerprint();
        foreach (['kitchen_work_items', 'kitchen_service_events', 'kitchen_service_lines', 'kitchen_exception_events', 'kitchen_exceptions', 'kitchen_line_links',
            'kitchen_sales_line_snapshots', 'kitchen_source_lines', 'kitchen_source_orders', 'kitchen_bill_snapshots', 'kitchen_recovery_attempts', 'kitchen_recovery_cases',
            'kitchen_coverage_periods', 'kitchen_terminal_clocks', 'kitchen_settings', 'kitchen_setting_changes', 'kitchen_item_routing_snapshots',
            'kitchen_category_snapshots', 'kitchen_station_staff', 'kitchen_stations', 'security_permissions', 'staff_users'] as $table) {
            DB::table($table)->delete();
        }
        $this->build();
        $this->assertSame($first, $fingerprint());

        // Every path the acceptance asks for is present.
        $this->assertSame(4, DB::table('kitchen_stations')->count());
        $this->assertGreaterThan(900, DB::table('kitchen_source_orders')->count());
        foreach (['served_direct', 'handed_over', 'collected', 'served'] as $event) {
            $this->assertTrue(DB::table('kitchen_service_events')->where('event', $event)->exists(), $event);
        }
        $this->assertTrue(DB::table('kitchen_work_items')->where('timing_basis', 'outside_coverage')->exists());        // coverage interruption
        $this->assertTrue(DB::table('kitchen_source_orders')->where('observed_late', true)->exists());
        $this->assertTrue(DB::table('kitchen_source_orders')->whereNull('source_created_at')->exists());                 // missing send time
        $this->assertTrue(DB::table('kitchen_work_items')->whereNotNull('ready_at')->whereNull('prep_started_at')->exists());   // missing start
        $this->assertTrue(DB::table('kitchen_work_items')->whereColumn('first_ready_at', '<', 'ready_at')->exists());   // partial preparation
        $this->assertTrue(DB::table('kitchen_bill_snapshots')->whereNull('source_business_date')->exists());
        $this->assertTrue(DB::table('kitchen_terminal_clocks')->whereRaw('offset_max_seconds - offset_min_seconds > 60')->exists());   // uncertain clock
        $this->assertTrue(DB::table('kitchen_sales_line_snapshots')->whereColumn('void_quantity', '=', 'quantity')->exists());     // cancellations
        $this->assertTrue(DB::table('kitchen_recovery_attempts')->where('status', 'outcome_unknown')->exists());
        $this->assertTrue(DB::table('kitchen_exception_events')->where('event', 'reopened')->exists());
        $this->assertGreaterThan(0, DB::table('kitchen_work_items')->select('source_line_id')->groupBy('source_line_id')->havingRaw('COUNT(*) > 1')->get()->count());   // multi-station
        $this->assertSame(0, DB::table('kitchen_work_items')->whereColumn('acknowledged_at', '<', 'eligible_at')->count());
        $this->assertSame(0, DB::table('kitchen_work_items')->where('ready_at', '>', self::NOW)->count());   // nothing after the build time
    }

    public function test_the_analytics_action_needs_the_analytics_profile(): void
    {
        $this->artisan('kitchen:simulate analytics')->assertFailed();
        $this->assertSame(0, DB::table('kitchen_source_orders')->count());
    }
}
