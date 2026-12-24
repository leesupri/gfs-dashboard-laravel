<?php

namespace Tests\Feature\Kitchen;

use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Collector\KitchenCollector;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.2 final acceptance refinements (phase6c2-implementation.md §15): analytics permission separation
 * (kitchen.analytics.allStations), the station-isolation regression with deliberately different per-station values,
 * acknowledgement thresholds from the setting history, earlier unresolved work, basic coverage states for every
 * viewer, and exception status at period end rebuilt from the status events. Expected figures are worked out by hand
 * from the fixture below.
 */
class AnalyticsAcceptanceTest extends TestCase
{
    use KitchenAnalyticsFixture, KitchenStaff;

    private const D = '2026-12-20';

    private const OLD = '2026-12-15';

    /** Station names: unique tokens, so any leak shows up as a string in the HTML or the chart data. */
    private const NAMES = ['HOT' => 'Qhotzz Grill', 'BAR' => 'Qbarzz Drinks', 'PASTRY' => 'Qpastryzz Desserts'];

    /** Text that belongs to one station only (name, item, department, category, table, investigation drill-down). */
    private const TOKENS = [
        'HOT' => ['Qhotzz', 'HotDishAlpha', 'DEPT_HOT_QX', 'TH-', '/bills/61000'],
        'BAR' => ['Qbarzz', 'BarDrinkBeta', 'DEPT_BAR_QX', 'CAT_BAR_QX', 'TB-', '/bills/72000'],
        'PASTRY' => ['Qpastryzz', 'PastryCakeGamma', 'DEPT_PASTRY_QX', 'CAT_PASTRY_QX', 'TP-', '/bills/83000'],
    ];

    private const ANALYTICS_MANAGER = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
        foreach (self::NAMES as $code => $name) {
            DB::table('kitchen_stations')->where('id', $this->stations[$code])->update(['name' => $name]);
        }
        $this->travelTo(Carbon::parse(self::D . ' 21:00:00', 'Asia/Jakarta'));
    }

    // ── Fixture: every station different ────────────────────────────────────────────────────

    /**
     * Today (21:00 now), sends / bills / items by station, deliberately different:
     *   HOT     3 single-station sends, all served                        + the combo  = 4
     *   BAR     6 acknowledgement-only sends (b1..b6): b1 ack 120 s at 12:00, b2 ack 120 s at 15:00, b3 ack 180 s at
     *           12:30, b4..b6 pending (eligible 16:00:05, 17:00:05, 20:59:20), b1..b3 served direct  = 6
     *   PASTRY  7 single-station sends, ready, never collected            + the combo  = 8
     *   combo   1 send, one line at HOT (ready) and PASTRY (pending since 13:00:05)
     * Whole kitchen 17. HOT+BAR 10. Recovery requests: HOT 1, BAR 2, PASTRY 5 (4 + the combo), whole kitchen 8.
     * BAR thresholds (setting history): from 14:00 warning 30 s, overdue 60 s (defaults 120 / 300 before).
     * Earlier (2026-12-15, before the horizon): one pending HOT send and one pending BAR send.
     */
    private function kitchen(): void
    {
        $d = self::D;
        for ($i = 1; $i <= 3; $i++) {
            $s = $this->send(610000 + $i, "$d 1{$i}:00:00", ['table' => "TH-$i"]);
            $l = $this->line($s, 'HotDishAlpha', 1, ['item' => 11]);
            $this->work($l, 'HOT', ['ack' => "$d 1{$i}:01:05", 'prep' => "$d 1{$i}:02:05", 'ready' => "$d 1{$i}:1{$i}:05"]);
            $this->service($l, 'full', [['collected', 1, "$d 1{$i}:20:05"], ['served', 1, "$d 1{$i}:25:05"]]);
            if ($i === 1) {
                $this->recoveryAttempt($s, 'HOT', "$d 11:30:00");
            }
        }
        $bar = [1 => ['12:00:00', '12:02:05'], 2 => ['15:00:00', '15:02:05'], 3 => ['12:30:00', '12:33:05'], 4 => ['16:00:00', null], 5 => ['17:00:00', null], 6 => ['20:59:15', null]];
        foreach ($bar as $i => [$at, $ack]) {
            $s = $this->send(720000 + $i, "$d $at", ['table' => "TB-$i", 'type' => 'Take Away']);
            $l = $this->line($s, 'BarDrinkBeta', 1, ['item' => 21]);
            $this->work($l, 'BAR', ['mode' => 'acknowledgement', 'service' => 'direct'] + ($ack ? ['ack' => "$d $ack"] : []));
            if ($ack) {
                $this->service($l, 'direct', [['served_direct', 1, $this->plusSeconds("$d $ack", 30)]]);
            }
            if ($i <= 2) {
                $this->recoveryAttempt($s, 'BAR', $this->plusSeconds("$d $at", 600));
            }
        }
        for ($i = 1; $i <= 7; $i++) {
            $s = $this->send(830000 + $i, sprintf('%s %02d:00:00', $d, 9 + $i), ['table' => "TP-$i"]);
            $l = $this->line($s, 'PastryCakeGamma', 1, ['item' => 31]);
            $at = sprintf('%s %02d:', $d, 9 + $i);
            $this->work($l, 'PASTRY', ['ack' => $at . '02:05', 'prep' => $at . '05:05', 'ready' => $at . '25:05']);
            if ($i <= 4) {
                $this->recoveryAttempt($s, 'PASTRY', $at . '40:00');
            }
        }
        $combo = $this->send(940001, "$d 13:00:00", ['table' => 'T-COMBO']);
        $l = $this->line($combo, 'ComboPlateDelta', 1, ['item' => 41]);
        $this->work($l, 'HOT', ['ack' => "$d 13:01:05", 'prep' => "$d 13:02:05", 'ready' => "$d 13:12:05"]);
        $this->work($l, 'PASTRY');
        $this->recoveryAttempt($combo, 'PASTRY', "$d 13:30:00");

        // Departments and categories, one of each per station (filter choices must follow the scope).
        foreach (['HotDishAlpha' => ['DEPT_HOT_QX', null], 'BarDrinkBeta' => ['DEPT_BAR_QX', 801], 'PastryCakeGamma' => ['DEPT_PASTRY_QX', 901],
            'ComboPlateDelta' => ['DEPT_COMBO_QX', null]] as $desc => [$dept, $cat]) {
            $routing = $cat === null ? null : DB::table('kitchen_item_routing_snapshots')->insertGetId(['quinos_item_id' => $cat, 'name' => $desc, 'category_id' => $cat,
                'routing_hash' => 'r' . $cat, 'observed_from' => '2026-12-01 00:00:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
            DB::table('kitchen_sales_line_snapshots')->where('description', $desc)->update(['department' => $dept, 'routing_snapshot_id' => $routing]);
        }
        foreach ([801 => 'CAT_BAR_QX', 901 => 'CAT_PASTRY_QX'] as $id => $name) {
            DB::table('kitchen_category_snapshots')->insert(['quinos_category_id' => $id, 'name' => $name, 'config_hash' => 'c' . $id, 'observed_from' => '2026-12-01 00:00:00',
                'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        }

        // BAR thresholds changed at 14:00 (KitchenSettings::set writes the change row and the current row together).
        foreach (['monitor.ack_warning_seconds' => '30', 'monitor.ack_overdue_seconds' => '60'] as $key => $value) {
            DB::table('kitchen_setting_changes')->insert(['scope' => 'station', 'scope_id' => $this->stations['BAR'], 'key' => $key, 'old_value' => null,
                'new_value' => $value, 'reason' => 'busy bar', 'actor_id' => 1, 'created_at' => "$d 14:00:00"]);
            DB::table('kitchen_settings')->insert(['scope' => 'station', 'scope_id' => $this->stations['BAR'], 'key' => $key, 'value' => $value, 'version' => 1,
                'updated_by' => 1, 'created_at' => "$d 14:00:00", 'updated_at' => "$d 14:00:00"]);
        }

        // Earlier unresolved work: before yesterday, never acknowledged.
        foreach (['HOT' => [650001, 'TH-OLD'], 'BAR' => [750001, 'TB-OLD']] as $station => [$bill, $table]) {
            $s = $this->send($bill, self::OLD . ' 19:00:00', ['table' => $table]);
            $this->work($this->line($s, $station === 'HOT' ? 'HotDishAlpha' : 'BarDrinkBeta', 1), $station);
        }

        // Monitoring covered the whole day; the collector is current.
        foreach (KitchenCollector::COVERAGE_STREAMS as $stream) {
            $this->coverage($stream, self::OLD . ' 00:00:00', null);
        }
        $this->collector("$d 20:59:30");
    }

    private function plusSeconds(string $at, int $s): string
    {
        return date('Y-m-d H:i:s', strtotime($at) + $s);
    }

    private function collector(?string $lastSuccess, int $failures = 0): void
    {
        foreach (['collector', ...KitchenCollector::COVERAGE_STREAMS] as $stream) {
            DB::table('kitchen_collector_state')->updateOrInsert(['stream' => $stream], ['last_success_at' => $lastSuccess, 'last_attempt_at' => $lastSuccess,
                'consecutive_failures' => $stream === 'collector' ? $failures : 0, 'created_at' => self::D . ' 00:00:00', 'updated_at' => self::D . ' 00:00:00']);
        }
    }

    /** @param list<string> $stations station codes assigned */
    private function analyst(array $permissions, array $stations, string $name): StaffUser
    {
        $u = $this->kitchenStaff($permissions, $name);
        foreach ($stations as $code) {
            DB::table('kitchen_station_staff')->insert(['station_id' => $this->stations[$code], 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1,
                'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        }

        return $u;
    }

    private function page(StaffUser $u, array $query = ['preset' => 'today'], string $route = 'kitchen.analytics'): string
    {
        return $this->actingAsStaff($u)->get(route($route, $query))->assertOk()->getContent();
    }

    private function payload(string $html): ?array
    {
        return preg_match('#<script type="application/json" id="kitchen-analytics-data">(.*?)</script>#s', $html, $m)
            ? json_decode($m[1], true, 512, JSON_THROW_ON_ERROR) : null;
    }

    private function kpi(string $html, string $id): ?string
    {
        return preg_match('#data-kpi="' . preg_quote($id, '#') . '".*?data-kpi-value>\s*(.*?)\s*</#s', $html, $m) ? html_entity_decode(trim($m[1])) : null;
    }

    private function live(string $html, string $id): string
    {
        $this->assertSame(1, preg_match('#data-live="' . $id . '".*?tabular-nums[^>]*>\s*(.*?)\s*<#s', $html, $m), "live card $id");

        return html_entity_decode(trim($m[1]));
    }

    /** @param list<string> $visible station codes */
    private function assertOnlyStations(string $html, array $visible, string $who): void
    {
        foreach (self::TOKENS as $code => $tokens) {
            foreach ($tokens as $t) {
                if (! in_array($code, $visible, true)) {
                    $this->assertStringNotContainsString($t, $html, "$who must not see $code ($t)");
                } elseif ($t === $tokens[0]) {
                    $this->assertStringContainsString($t, $html, "$who should see $code ($t)");   // its name; items appear only in lists
                }
            }
        }
    }

    private function metrics(): KitchenMetrics
    {
        return new KitchenMetrics(new AnalyticsDataset());
    }

    // ── 1. Permission separation ─────────────────────────────────────────────────────────────

    public function test_whole_kitchen_analytics_needs_the_all_stations_permission_not_the_monitor_permission(): void
    {
        $this->kitchen();
        $all = $this->page($this->kitchenStaff(self::ANALYTICS_MANAGER, 'Manager'));
        $this->assertSame('17', $this->kpi($all, 'sends'));

        // Live Monitor "all stations" alone no longer gives whole-kitchen analytics: assignments decide (documented change).
        $monitorAll = $this->analyst(['kitchen.analytics.view', 'kitchen.monitor.all'], ['PASTRY'], 'Monitor all');
        $this->assertSame('8', $this->kpi($this->page($monitorAll), 'sends'));
        $unassigned = $this->kitchenStaff(['kitchen.analytics.view', 'kitchen.monitor.all'], 'Monitor all, unassigned');
        $html = $this->page($unassigned);
        $this->assertStringContainsString('data-empty-state="no_stations"', $html);

        // An assignment needs no Live Monitor permission for analytics.
        $this->assertSame('4', $this->kpi($this->page($this->analyst(['kitchen.analytics.view'], ['HOT'], 'Hot only')), 'sends'));

        // allStations without the view permission opens nothing.
        $this->actingAsStaff($this->kitchenStaff(['kitchen.analytics.allStations'], 'No view'))->get(route('kitchen.analytics'))->assertForbidden();
        $this->actingAsStaff($this->kitchenStaff(['kitchen.analytics.allStations'], 'No view 2'))->get(route('kitchen.analytics.earlier'))->assertForbidden();
    }

    public function test_an_analytics_only_manager_gains_no_operational_access(): void
    {
        $this->kitchen();
        $u = $this->kitchenStaff(self::ANALYTICS_MANAGER, 'Analytics manager');
        $order = (int) DB::table('kitchen_source_orders')->value('id');
        $exception = (int) DB::table('kitchen_exceptions')->insertGetId(['reference' => 'KEX-1', 'origin' => 'integrity_check', 'check_type' => 'transaction',
            'code' => 'TXN_EXPECTED_NOT_OBSERVED', 'severity' => 'warning', 'fingerprint' => 'fp-x', 'title' => 'x', 'status' => 'open',
            'first_observed_at' => self::D . ' 12:00:00', 'last_observed_at' => self::D . ' 12:00:00', 'recurrence_count' => 0, 'subject_at' => self::D . ' 12:00:00',
            'created_at' => self::D . ' 12:00:00', 'updated_at' => self::D . ' 12:00:00']);
        $hot = $this->stations['HOT'];

        foreach ([
            route('kitchen.overview'), route('kitchen.monitor'), route('kitchen.monitor.station', $hot), route('kitchen.monitor.history'), route('kitchen.monitor.settings'),
            route('kitchen.expo'), route('kitchen.expo.coordination'), route('kitchen.expo.collection'), route('kitchen.service'), route('kitchen.investigation'),
            route('kitchen.investigation.show', 610001), route('kitchen.investigation.raw', ['type' => 'order', 'id' => $order]), route('kitchen.recovery'),
            route('kitchen.recovery.show', ['order' => $order, 'station' => $hot]), route('kitchen.exceptions'), route('kitchen.exceptions.show', $exception),
            route('kitchen.incidents'), route('kitchen.health'), route('kitchen.stations'), route('kitchen.routing'), route('kitchen.rules'), route('kitchen.printers'),
        ] as $url) {
            $this->assertContains($this->actingAsStaff($u)->get($url)->status(), [302, 403], "GET $url");
        }
        foreach ([
            route('kitchen.monitor.acknowledge'), route('kitchen.monitor.progress'), route('kitchen.monitor.correct'), route('kitchen.monitor.settings.update'),
            route('kitchen.service.act'), route('kitchen.recovery.store', ['order' => $order, 'station' => $hot]), route('kitchen.exceptions.take', $exception),
            route('kitchen.exceptions.status', $exception), route('kitchen.incidents.store'), route('kitchen.stations.store'),
        ] as $url) {
            $this->assertContains($this->actingAsStaff($u)->post($url, [])->status(), [302, 403, 419], "POST $url");
        }
        $this->assertSame(1, DB::table('kitchen_exceptions')->count());
        $this->assertSame(0, DB::table('kitchen_exception_events')->count());

        // Its pages carry no operational, investigation, recovery or exception link and no staff analysis; there is no export.
        foreach ([$this->page($u), $this->page($u, [], 'kitchen.analytics.earlier')] as $html) {
            foreach (['/kitchen/investigation', '/kitchen/recovery', '/kitchen/exceptions', '/kitchen/monitor', '/kitchen/expo', '/kitchen/service', '/kitchen/health'] as $path) {
                $this->assertStringNotContainsString($path, $html);
            }
            $this->assertStringNotContainsString('staff_user_id', $html);
        }
        $this->assertFalse(collect(Route::getRoutes()->getRoutesByName())->keys()->contains(fn ($n) => str_starts_with($n, 'kitchen.analytics') && str_contains($n, 'export')));
        // Recovery and exception figures stay with their own permissions.
        $html = $this->page($u);
        $this->assertSame('Unavailable', $this->kpi($html, 'recovery'));
        $this->assertNull($this->payload($html)['recovery']);
        $this->assertNull($this->payload($html)['oversight']);
    }

    // ── 2. Station isolation ─────────────────────────────────────────────────────────────────

    public function test_station_isolation_for_no_one_several_and_all_stations(): void
    {
        $this->kitchen();
        $perms = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.recovery.view', 'kitchen.investigation.view', 'kitchen.exceptions.view'];
        $cases = [
            'none' => [$this->kitchenStaff($perms, 'Nobody'), [], null],
            'hot' => [$this->analyst($perms, ['HOT'], 'Hot'), ['HOT'], ['sends' => '4', 'orders' => '4', 'items' => '4', 'recovery' => '1']],
            'hot+bar' => [$this->analyst($perms, ['HOT', 'BAR'], 'Hot bar'), ['HOT', 'BAR'], ['sends' => '10', 'orders' => '10', 'items' => '10', 'recovery' => '3']],
            'pastry (monitor.all)' => [$this->analyst([...$perms, 'kitchen.monitor.all'], ['PASTRY'], 'Pastry'), ['PASTRY'], ['sends' => '8', 'orders' => '8', 'items' => '8', 'recovery' => '5']],
            'all' => [$this->kitchenStaff([...$perms, 'kitchen.analytics.allStations'], 'All'), ['HOT', 'BAR', 'PASTRY'], ['sends' => '17', 'orders' => '17', 'items' => '17', 'recovery' => '8']],
        ];
        foreach ($cases as $who => [$u, $visible, $kpis]) {
            $html = $this->page($u);
            $this->assertOnlyStations($html, $visible, $who);
            $p = $this->payload($html);
            if ($kpis === null) {
                $this->assertStringContainsString('data-empty-state="no_stations"', $html);
                $this->assertSame([], $p['stations'] ?? []);
                continue;
            }
            foreach ($kpis as $id => $expected) {
                $this->assertSame($expected, $this->kpi($html, $id), "$who $id");
            }
            $ids = array_map(fn ($c) => $this->stations[$c], $visible);
            sort($ids);
            $seen = array_column($p['stations'], 'id');
            sort($seen);
            $this->assertSame($ids, $seen, "$who chart stations");
            $this->assertEmpty(array_diff(array_column($p['recovery'], 'id'), $ids), "$who recovery chart");
            $json = json_encode($p);
            foreach (array_diff(array_keys(self::NAMES), $visible) as $code) {
                $this->assertStringNotContainsString(self::NAMES[$code], $json, "$who payload");
            }
            if ($who === 'all') {
                $this->assertStringContainsString('/kitchen/investigation/bills/', $html);   // drill-down links exist, so their absence above means something
            }
            // Whole-kitchen sections only with the whole kitchen.
            $who === 'all' ? $this->assertNotNull($p['oversight']) : $this->assertNull($p['oversight']);
        }

        // Live attention follows the scope: pending requirements now (L4) and earlier unresolved work (L8).
        $hotPage = $this->page($cases['hot'][0]);
        $this->assertSame('0', $this->live($hotPage, 'L4'));
        $this->assertSame('1', $this->live($hotPage, 'L8'));
        $this->assertSame('3', $this->live($this->page($cases['hot+bar'][0]), 'L4'));   // b4, b5, b6
        $this->assertSame('1', $this->live($this->page($cases['pastry (monitor.all)'][0]), 'L4'));   // the combo
        $allPage = $this->page($cases['all'][0]);
        $this->assertSame('4', $this->live($allPage, 'L4'));
        $this->assertSame('2', $this->live($allPage, 'L8'));
    }

    public function test_a_direct_request_for_a_station_outside_the_scope_is_refused(): void
    {
        $this->kitchen();
        $hot = $this->analyst(['kitchen.analytics.view', 'kitchen.analytics.performance'], ['HOT'], 'Hot');
        foreach (['kitchen.analytics', 'kitchen.analytics.earlier'] as $route) {
            $this->actingAsStaff($hot)->get(route($route, ['stations' => [$this->stations['BAR']]]))->assertForbidden();
            $this->actingAsStaff($hot)->get(route($route, ['stations' => [$this->stations['HOT'], $this->stations['PASTRY']]]))->assertForbidden();
            $this->actingAsStaff($hot)->get(route($route, ['stations' => [0]]))->assertForbidden();   // unassigned work
            $this->actingAsStaff($hot)->get(route($route, ['stations' => [$this->stations['HOT']]]))->assertOk();
        }
        // A whole-kitchen viewer narrowing to one station sees that station only.
        $all = $this->kitchenStaff([...self::ANALYTICS_MANAGER, 'kitchen.recovery.view'], 'All');
        $html = $this->page($all, ['preset' => 'today', 'stations' => [$this->stations['BAR']]]);
        $this->assertSame('6', $this->kpi($html, 'sends'));
        $this->assertSame('2', $this->kpi($html, 'recovery'));
        $this->assertSame([$this->stations['BAR']], array_column($this->payload($html)['stations'], 'id'));
        $this->assertSame([$this->stations['BAR']], array_column($this->payload($html)['recovery'], 'id'));
    }

    public function test_filter_choices_follow_the_scope(): void
    {
        $this->kitchen();
        $html = $this->page($this->analyst(['kitchen.analytics.view'], ['BAR'], 'Bar'));
        $this->assertStringContainsString('DEPT_BAR_QX', $html);
        $this->assertStringContainsString('CAT_BAR_QX', $html);
        foreach (['DEPT_HOT_QX', 'DEPT_PASTRY_QX', 'CAT_PASTRY_QX', 'DEPT_COMBO_QX', 'Qhotzz', 'Qpastryzz'] as $t) {
            $this->assertStringNotContainsString($t, $html);
        }
    }

    public function test_earlier_unresolved_work_is_scoped_and_never_hidden_by_the_date_boundary(): void
    {
        $this->kitchen();
        $hot = $this->analyst(['kitchen.analytics.view', 'kitchen.investigation.view'], ['HOT'], 'Hot');
        $html = $this->page($hot, [], 'kitchen.analytics.earlier');
        $this->assertStringContainsString('TH-OLD', $html);
        $this->assertStringNotContainsString('TB-OLD', $html);
        $this->assertStringNotContainsString('Qbarzz', $html);

        $all = $this->page($this->kitchenStaff(self::ANALYTICS_MANAGER, 'All'), [], 'kitchen.analytics.earlier');
        $this->assertStringContainsString('TH-OLD', $all);
        $this->assertStringContainsString('TB-OLD', $all);

        $m = $this->metrics();
        $this->assertSame(2, $m->earlierUnacknowledged('2026-12-19 00:00:00', null)['requirements']);
        $this->assertSame(1, $m->earlierUnacknowledged('2026-12-19 00:00:00', [$this->stations['BAR']])['requirements']);
        $this->assertSame(0, $m->earlierUnacknowledged('2026-12-19 00:00:00', [$this->stations['PASTRY']])['requirements']);
        // Acknowledged later: no longer unresolved.
        DB::table('kitchen_work_items')->where('station_key', $this->stations['BAR'])->whereNull('acknowledged_at')
            ->whereIn('source_order_id', DB::table('kitchen_source_orders')->where('source_created_at', '<', '2026-12-19 00:00:00')->pluck('id'))
            ->update(['status' => 'acknowledged', 'acknowledged_at' => self::D . ' 08:00:00']);
        $this->assertSame(1, $m->earlierUnacknowledged('2026-12-19 00:00:00', null)['requirements']);
        // No station: nothing is listed, and the page still opens.
        $this->page($this->kitchenStaff(['kitchen.analytics.view'], 'Nobody'), [], 'kitchen.analytics.earlier');
    }

    // ── 3. Acknowledgement thresholds ────────────────────────────────────────────────────────

    public function test_acknowledgement_uses_the_threshold_in_force_when_the_work_became_eligible(): void
    {
        $this->kitchen();
        $bar = [$this->stations['BAR']];
        $w = AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, self::D . ' 21:00:00');
        $q1 = $this->metrics()->cohort($w, ['scope' => $bar, 'ack_thresholds' => new AckThresholds()])['quality']['Q1_ack_compliance'];
        // b1 120 s at 12:00 (overdue 300, warning 120): on time, within warning; b3 180 s at 12:30: on time; b2 120 s at
        // 15:00 (overdue 60): late; b4, b5 pending past 60 s: overdue open; b6 waited 40 s: not yet due.
        $this->assertSame(2, $q1['numerator']);
        $this->assertSame(5, $q1['denominator']);
        $this->assertSame(0.4, $q1['rate']);
        $this->assertSame(1, $q1['late']);
        $this->assertSame(2, $q1['overdue_open']);
        $this->assertSame(1, $q1['within_warning']);
        $this->assertNull($q1['threshold_seconds']);
        $this->assertStringContainsString('setting history', $q1['threshold_basis']);

        // The current BAR setting (60 s) applied to the whole day would give 0 on time; the default (300 s) 3: neither is used.
        $t = new AckThresholds();
        $this->assertSame(['warning' => 120, 'overdue' => 300], array_intersect_key($t->at($bar[0], strtotime(self::D . ' 12:00:05')), ['warning' => 1, 'overdue' => 1]));
        $this->assertSame(['warning' => 30, 'overdue' => 60], array_intersect_key($t->at($bar[0], strtotime(self::D . ' 15:00:05')), ['warning' => 1, 'overdue' => 1]));
        $this->assertSame(300, $t->at($this->stations['HOT'], strtotime(self::D . ' 15:00:05'))['overdue']);

        // The dashboard shows the same, with its basis.
        $html = $this->page($this->kitchenStaff(self::ANALYTICS_MANAGER, 'Manager'), ['preset' => 'today', 'stations' => $bar]);
        $this->assertSame('40%', $this->kpi($html, 'ack_on_time'));
        $this->assertStringContainsString('setting history', $html);
    }

    public function test_the_threshold_memo_is_exact_at_every_change_and_stays_small(): void
    {
        // Phase 6D: the memo is keyed by the interval between recorded changes, not by the moment. One reused instance
        // must answer exactly as a fresh instance (no memo) at every change time, one second either side, and across the day.
        $this->kitchen();
        DB::table('kitchen_setting_changes')->insert(['scope' => 'system', 'scope_id' => 0, 'key' => 'monitor.ack_overdue_seconds', 'old_value' => null,
            'new_value' => '240', 'reason' => 'test', 'actor_id' => 1, 'created_at' => self::D . ' 13:30:00']);
        $times = [];
        foreach (DB::table('kitchen_setting_changes')->pluck('created_at') as $c) {
            $t = strtotime((string) $c);
            array_push($times, $t - 1, $t, $t + 1);
        }
        for ($t = strtotime(self::D . ' 00:00:00'); $t < strtotime(self::D . ' 23:59:59'); $t += 977) {
            $times[] = $t;
        }
        $reused = new AckThresholds();
        $stations = [...array_values($this->stations), 0];
        foreach ($times as $t) {
            foreach ($stations as $sid) {
                $this->assertSame((new AckThresholds())->at((int) $sid, $t), $reused->at((int) $sid, $t), "station {$sid} at " . date('H:i:s', $t));
            }
        }
        $memo = (fn () => count($this->memo))->call($reused);
        $changes = DB::table('kitchen_setting_changes')->count();
        $this->assertLessThanOrEqual(count($stations) * ($changes + 1), $memo, 'one entry per station and interval');
        $this->assertGreaterThan(1, $memo);
    }

    public function test_pending_work_now_uses_the_current_threshold_of_each_station(): void
    {
        $this->kitchen();
        $m = $this->metrics();
        $w = AnalyticsWindow::days('2026-12-19', self::D, AnalyticsWindow::COHORT, self::D . ' 21:00:00');
        $l4 = $m->outstandingWork($w, null, 10, new AckThresholds())['L4_awaiting_acknowledgement'];
        // Pending now: BAR b4, b5 (overdue past 60 s), b6 (40 s: past the 30 s warning), the combo at PASTRY (8 h: past 300 s).
        $this->assertSame(4, $l4['requirements']);
        $this->assertSame(3, $l4['overdue']);
        $this->assertSame(1, $l4['warning']);
        $this->assertSame(60, $l4['thresholds'][$this->stations['BAR']]['overdue']);
        $this->assertSame(300, $l4['thresholds'][$this->stations['PASTRY']]['overdue']);

        $hot = $m->outstandingWork($w, [$this->stations['HOT']], 10, new AckThresholds())['L4_awaiting_acknowledgement'];
        $this->assertSame(0, $hot['requirements']);
    }

    public function test_without_setting_history_the_reference_target_is_labelled(): void
    {
        $this->kitchen();
        DB::table('kitchen_setting_changes')->delete();
        DB::table('kitchen_settings')->delete();
        $t = new AckThresholds();
        $this->assertSame('default', $t->at($this->stations['BAR'], strtotime(self::D . ' 15:00:05'))['basis']);
        // History tables exist but are empty: the defaults apply and are disclosed as such.
        $q1 = $this->metrics()->cohort(AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, self::D . ' 21:00:00'),
            ['scope' => [$this->stations['BAR']], 'ack_thresholds' => $t])['quality']['Q1_ack_compliance'];
        $this->assertSame(3, $q1['numerator']);   // 300 s overdue all day
        $this->assertSame([], $q1['thresholds']['changes']);
    }

    // ── 5. Coverage and data quality for every viewer ────────────────────────────────────────

    public function test_basic_coverage_states_reach_every_viewer_without_detail(): void
    {
        $this->kitchen();
        $hot = $this->analyst(['kitchen.analytics.view'], ['HOT'], 'Hot');
        $html = $this->page($hot);
        $this->assertStringContainsString('data-coverage-state="complete"', $html);
        $this->assertNull($this->payload($html)['coverage']);
        $this->assertStringNotContainsString('20:59:30', $html);   // the last collection time is infrastructure detail

        // Interrupted for 30 minutes: incomplete, for the station viewer too, without stream or time.
        DB::table('kitchen_coverage_periods')->where('stream', 'kitchen_orders')->delete();
        $this->coverage('kitchen_orders', self::OLD . ' 00:00:00', self::D . ' 14:00:00', 'failure');
        $this->coverage('kitchen_orders', self::D . ' 14:30:00', null);
        $html = $this->page($hot);
        $this->assertStringContainsString('data-empty-state="incomplete_coverage"', $html);
        $this->assertStringNotContainsString('kitchen_orders', $html);
        $this->assertNull($this->payload($html)['coverage']);
        $diag = $this->page($this->kitchenStaff(self::ANALYTICS_MANAGER, 'Diag'));
        $this->assertNotNull($this->payload($diag)['coverage']);

        // No coverage at all.
        DB::table('kitchen_coverage_periods')->delete();
        $html = $this->page($hot);
        $this->assertStringContainsString('data-empty-state="no_coverage"', $html);
        // Phase 6C.2G: no live coverage is never presented as missing orders: the records were read afterwards and are counted.
        $this->assertStringContainsString('Not watched live in this period', $html);
        $this->assertStringContainsString('read from Quinos afterwards', $html);
        $this->assertStringNotContainsString('Nothing was being monitored', $html);

        // Stale evidence: the last collection 10 minutes ago (lag limit 300 s); failing; never run.
        $this->collector(self::D . ' 20:50:00');
        $this->assertStringContainsString('data-empty-state="stale_evidence"', $this->page($hot));
        $this->collector(self::D . ' 20:59:50', 3);
        $this->assertStringContainsString('data-empty-state="stale_evidence"', $this->page($hot));
        $this->collector(null);
        $this->assertStringContainsString('data-empty-state="collector_unavailable"', $this->page($hot));
    }

    public function test_no_orders_missing_timestamps_and_missing_business_dates_are_distinct(): void
    {
        $this->kitchen();
        $hot = $this->analyst(['kitchen.analytics.view', 'kitchen.analytics.performance'], ['HOT'], 'Hot');
        $html = $this->page($hot, ['preset' => 'yesterday']);
        $this->assertStringContainsString('data-empty-state="no_orders"', $html);
        $this->assertStringNotContainsString('data-empty-state="missing_timestamps"', $html);

        $html = $this->page($hot);
        $this->assertStringNotContainsString('data-empty-state="missing_timestamps"', $html);
        // A HOT step without its time: counted as missing, left out of the duration.
        DB::table('kitchen_work_items')->where('station_key', $this->stations['HOT'])->whereNotNull('ready_at')->orderBy('id')->limit(1)->update(['prep_started_at' => null]);
        $html = $this->page($hot);
        $this->assertStringContainsString('data-empty-state="missing_timestamps"', $html);
        // A missing time at another station is not the HOT viewer's.
        $bar = $this->analyst(['kitchen.analytics.view', 'kitchen.analytics.performance'], ['BAR'], 'Bar');
        $this->assertStringNotContainsString('data-empty-state="missing_timestamps"', $this->page($bar));
    }

    // ── 6. Exception status at period end ────────────────────────────────────────────────────

    private function exceptionWithEvents(string $code, string $status, array $events): int
    {
        $first = $events[0][2];
        $id = (int) DB::table('kitchen_exceptions')->insertGetId(['reference' => 'KEX-' . uniqid(), 'origin' => 'integrity_check', 'check_type' => 'transaction',
            'code' => $code, 'severity' => 'warning', 'fingerprint' => uniqid('fp'), 'title' => $code, 'status' => $status, 'first_observed_at' => $first,
            'last_observed_at' => $first, 'recurrence_count' => 0, 'subject_at' => $first, 'created_at' => $first, 'updated_at' => $first]);
        foreach ($events as [$event, $from, $at, $to]) {
            DB::table('kitchen_exception_events')->insert(['exception_id' => $id, 'event' => $event, 'from_value' => $from, 'to_value' => $to, 'actor_type' => 'system',
                'created_at' => $at]);
        }

        return $id;
    }

    public function test_exception_status_at_period_end_is_rebuilt_only_when_the_events_prove_it(): void
    {
        $y = '2026-12-19';
        $code = 'TXN_EXPECTED_NOT_OBSERVED';
        // X1 open at the end of yesterday, resolved this morning. X2 auto-cleared yesterday, reopened today. X3 rejected
        // yesterday. X4 recurred (no status change), open throughout.
        $this->exceptionWithEvents($code, 'resolved', [['created', null, "$y 10:00:00", 'open'], ['status_changed', 'open', self::D . ' 09:00:00', 'resolved']]);
        $this->exceptionWithEvents($code, 'open', [['created', null, "$y 11:00:00", 'open'], ['auto_cleared', 'open', "$y 15:00:00", 'auto_cleared'],
            ['reopened', 'auto_cleared', self::D . ' 10:00:00', 'open']]);
        $this->exceptionWithEvents($code, 'rejected', [['created', null, "$y 12:00:00", 'open'], ['status_changed', 'open', "$y 13:00:00", 'rejected']]);
        $this->exceptionWithEvents($code, 'open', [['created', null, "$y 12:30:00", 'open'], ['recurred', 'open', "$y 18:00:00", null]]);

        $w = AnalyticsWindow::days($y, $y, AnalyticsWindow::COHORT, self::D . ' 21:00:00');
        $q14 = $this->metrics()->exceptionsByCode($w);
        $this->assertTrue($q14['history']['proven']);
        $this->assertSame(4, $q14['by_code'][$code]['total']);
        $this->assertSame(2, $q14['by_code'][$code]['active_at_end']);   // X1, X4
        $this->assertSame(2, $q14['by_code'][$code]['active_now']);      // X2, X4
        $this->assertStringContainsString('period end', $q14['status_basis']);

        // A chain break (a status event that does not start from the previous status) disproves it.
        $broken = $this->exceptionWithEvents($code, 'resolved', [['created', null, "$y 14:00:00", 'open'], ['status_changed', 'investigating', "$y 16:00:00", 'resolved']]);
        $q14 = $this->metrics()->exceptionsByCode($w);
        $this->assertFalse($q14['history']['proven']);
        $this->assertSame(1, $q14['history']['mismatched']);
        $this->assertNull($q14['by_code'][$code]['active_at_end']);
        $this->assertStringContainsString('current status only', $q14['status_basis']);

        // So does a stored status the replay does not reach, and an exception with no events at all.
        DB::table('kitchen_exception_events')->where('exception_id', $broken)->delete();
        $this->assertFalse($this->metrics()->exceptionsByCode($w)['history']['proven']);
        DB::table('kitchen_exceptions')->where('id', $broken)->delete();
        $this->assertTrue($this->metrics()->exceptionsByCode($w)['history']['proven']);
        DB::table('kitchen_exceptions')->where('status', 'rejected')->update(['status' => 'open']);
        $this->assertFalse($this->metrics()->exceptionsByCode($w)['history']['proven']);
    }
}
