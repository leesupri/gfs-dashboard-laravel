<?php

namespace Tests\Feature\Kitchen;

use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsDashboard;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsFilter;
use App\Services\Kitchen\Analytics\AnalyticsQuery;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.2: the Kitchen Analytics dashboard over HTTP (phase6c2-implementation.md). Permissions and station scope
 * (nothing outside them in the HTML or the chart payload), filters, the 31-day limit, empty states, live attention,
 * and every displayed figure reconciled with KitchenMetrics for the same selection. Hand-worked expectations are
 * written next to the fixture they come from.
 */
class AnalyticsDashboardTest extends TestCase
{
    use KitchenAnalyticsFixture, KitchenStaff;

    private const D = '2026-12-20';

    private const SUPERVISOR = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations',
        'kitchen.exceptions.view', 'kitchen.recovery.view', 'kitchen.health.view', 'kitchen.investigation.view'];

    /** @var array<string, int> send ids by letter */
    private array $send = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
        $this->travelTo(Carbon::parse(self::D . ' 21:00:00', 'Asia/Jakarta'));
    }

    // ── Fixture: one day, every service path ─────────────────────────────────────────────────

    /**
     * A  5001 12:00 Dine In   Nasi    HOT  full      ready 12:10:05, collected 12:12:05, served 12:14:05   completed
     * B  5002 12:30 Take Away Kopi    BAR  takeaway  ready 12:35:05, handed over 12:40:05                  completed
     * C  5003 13:00 Dine In   Platter HOT + BAR full HOT ready 13:10:05, BAR pending (eligible 13:00:05)    outstanding
     * E  5005 14:00 Dine In   Sup     HOT  full      fully voided, never started                          cancelled
     * F  5006 15:00 Dine In   Air     BAR  direct    served direct 15:01:05                               completed
     * G  5007 16:00 Dine In   Steak   HOT  full      ready 16:10:05, collected 16:12:35, not served        outstanding (in hand)
     * H  5008 17:00 Dine In   Ikan    HOT  full      ready 17:10:05, not collected                         outstanding (at the pass)
     * Orders (V1) 7, sends (V2) 7, items (V3) 7; V10 completed 3, outstanding 3, cancelled 1: rate 3 / 6 = 0.5.
     * Live now (21:00): L4 1 requirement (BAR on C), L5 1 item (H), L6 1 item (G), L7 3 orders, oldest C.
     */
    private function kitchen(): void
    {
        $d = self::D;
        $this->send['A'] = $a = $this->send(5001, "$d 12:00:00", ['table' => 'T01']);
        $l = $this->line($a, 'Nasi', 1, ['item' => 11]);
        DB::table('kitchen_sales_line_snapshots')->where('description', 'Nasi')->update(['department' => 'FOOD']);
        $this->work($l, 'HOT', ['ack' => "$d 12:01:05", 'prep' => "$d 12:02:05", 'ready' => "$d 12:10:05"]);
        $this->service($l, 'full', [['collected', 1, "$d 12:12:05"], ['served', 1, "$d 12:14:05"]]);

        $this->send['B'] = $b = $this->send(5002, "$d 12:30:00", ['type' => 'Take Away', 'table' => 'TA1']);
        $l = $this->line($b, 'Kopi', 1, ['item' => 21]);
        DB::table('kitchen_sales_line_snapshots')->where('description', 'Kopi')->update(['department' => 'BEVERAGE']);
        $this->work($l, 'BAR', ['ack' => "$d 12:31:05", 'prep' => "$d 12:31:35", 'ready' => "$d 12:35:05", 'service' => 'takeaway']);
        $this->service($l, 'takeaway', [['handed_over', 1, "$d 12:40:05"]]);

        $this->send['C'] = $c = $this->send(5003, "$d 13:00:00", ['table' => 'T03']);
        $l = $this->line($c, 'Platter', 1, ['item' => 31]);
        $this->work($l, 'HOT', ['ack' => "$d 13:01:05", 'prep' => "$d 13:02:05", 'ready' => "$d 13:10:05"]);
        $this->work($l, 'BAR');

        $this->send['E'] = $e = $this->send(5005, "$d 14:00:00", ['table' => 'T05']);
        $l = $this->line($e, 'Sup', 1, ['item' => 41, 'void' => 1]);
        $this->work($l, 'HOT');

        $this->send['F'] = $f = $this->send(5006, "$d 15:00:00", ['table' => 'T06']);
        $l = $this->line($f, 'Air', 1, ['item' => 51]);
        $this->work($l, 'BAR', ['mode' => 'acknowledgement', 'ack' => "$d 15:00:35", 'service' => 'direct']);
        $this->service($l, 'direct', [['served_direct', 1, "$d 15:01:05"]]);

        $this->send['G'] = $g = $this->send(5007, "$d 16:00:00", ['table' => 'T07']);
        $l = $this->line($g, 'Steak', 1, ['item' => 61]);
        $this->work($l, 'HOT', ['ack' => "$d 16:01:05", 'prep' => "$d 16:02:05", 'ready' => "$d 16:10:05"]);
        $this->service($l, 'full', [['collected', 1, "$d 16:12:35"]]);

        $this->send['H'] = $h = $this->send(5008, "$d 17:00:00", ['table' => 'T08']);
        $l = $this->line($h, 'Ikan', 1, ['item' => 71]);
        $this->work($l, 'HOT', ['ack' => "$d 17:01:05", 'prep' => "$d 17:02:05", 'ready' => "$d 17:10:05"]);

        // Oversight: a missing kitchen record on C, a staff incident, an unknown recovery outcome at BAR, two coverage gaps.
        $this->exception('TXN_EXPECTED_NOT_OBSERVED', ['bill' => 5003, 'subject_at' => "$d 13:00:00", 'first' => "$d 13:05:00"]);
        $this->exception('INCIDENT_REPORT', ['origin' => 'manual', 'category' => 'missing_ticket', 'reported_at' => "$d 18:00:00", 'first' => "$d 18:00:00"]);
        $this->recoveryAttempt($c, 'BAR', "$d 13:20:00", ['status' => 'outcome_unknown', 'handed' => "$d 13:21:00", 'unknown' => "$d 13:30:00"]);
        $this->coverage('kitchen_orders', "$d 00:00:00", "$d 10:00:00", 'failure');
        $this->coverage('kitchen_orders', "$d 11:00:00", "$d 20:00:00", 'failure');
    }

    private function supervisor(array $extra = []): StaffUser
    {
        return $this->kitchenStaff([...self::SUPERVISOR, ...$extra], 'Rina');
    }

    private function hotViewer(array $permissions): StaffUser
    {
        $u = $this->kitchenStaff($permissions, 'Hot Analyst');
        DB::table('kitchen_station_staff')->insert(['station_id' => $this->stations['HOT'], 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        return $u;
    }

    private function page(StaffUser $u, array $query = ['preset' => 'today']): string
    {
        return $this->actingAsStaff($u)->get(route('kitchen.analytics', $query))->assertOk()->getContent();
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

    private function cohort(array $opt = [], ?string $first = null, ?string $last = null): array
    {
        return (new KitchenMetrics(new AnalyticsDataset()))->cohort(AnalyticsWindow::days($first ?? self::D, $last ?? self::D, AnalyticsWindow::COHORT, self::D . ' 21:00:00'), $opt);
    }

    // ── Reconciliation: every displayed figure is the KitchenMetrics figure ──────────────────

    public function test_every_displayed_figure_is_the_kitchen_metrics_figure_of_the_same_selection(): void
    {
        $this->kitchen();
        $html = $this->page($this->supervisor());
        $p = $this->payload($html);
        $r = $this->cohort();
        $v = $r['volume'];

        // Hand-worked (fixture docblock) and the service output agree.
        $this->assertSame([7, 7, 7], [$v['V1_bills'], $v['V2_sends'], $v['V3_order_lines']]);
        $this->assertSame(['completed' => 3, 'outstanding' => 3, 'cancelled' => 1, 'not_determinable' => 0, 'without_items' => 0, 'numerator' => 3, 'denominator' => 6, 'rate' => 0.5],
            array_diff_key($v['V10_order_completion'], ['basis' => 1]));

        // Displayed KPIs.
        $this->assertSame('7', $this->kpi($html, 'orders'));
        $this->assertSame('7', $this->kpi($html, 'sends'));
        $this->assertSame('7', $this->kpi($html, 'items'));
        $this->assertSame('3', $this->kpi($html, 'completed'));
        $this->assertSame('3', $this->kpi($html, 'outstanding'));
        $this->assertSame('50%', $this->kpi($html, 'completion_rate'));
        $this->assertSame((string) $r['quality']['Q7_recovery_requests']['numerator'], $this->kpi($html, 'recovery'));
        $this->assertSame('1', $this->kpi($html, 'cancellations'));   // E fully voided
        $this->assertSame('2', $this->kpi($html, 'open_exceptions'));   // the missing record and the incident, current
        $this->assertStringContainsString('Provisional', $html);   // today is still open

        // Timing KPIs: the median shown, with the four statistics in the card for the control.
        foreach (['ack' => 'T2', 'prep' => 'T5', 'collect' => 'T7', 'deliver' => 'T9'] as $id => $t) {
            $this->assertSame(1, preg_match('#data-kpi="' . $id . '"\s+data-kpi-stats=\'(.*?)\'#s', $html, $m), $id);
            $stats = json_decode(html_entity_decode($m[1]), true);
            foreach (['avg', 'median', 'p90', 'p95'] as $k) {
                $this->assertEquals($r['time'][$t][$k], $stats[$k], "$id $k");   // JSON writes 55.0 as 55
            }
        }
        $this->assertSame('8 min 00 s', $this->kpi($html, 'prep'));   // T5 samples 480, 480, 480, 480, 210 (B): median 480

        // Charts: hourly bills add up to V1 (12:00 holds A and B), stations to V4, journey and distribution to T figures.
        $this->assertSame(['12:00', '13:00', '14:00', '15:00', '16:00', '17:00'], $p['hourly']['labels']);
        $this->assertSame([2, 1, 1, 1, 1, 1], $p['hourly']['bills']);
        $this->assertSame($v['V2_sends'], array_sum($p['hourly']['sends']));
        $this->assertSame($v['V4_station_work_items']['by_station'], array_column($p['stations'], 'work_items', 'id'));
        foreach (AnalyticsDashboard::JOURNEY as $t => $label) {
            $this->assertSame($r['time'][$t]['median'], $p['journey'][$t]['median'], $t);
            $this->assertSame($r['time'][$t]['n'], $p['journey'][$t]['n'], $t);
        }
        $this->assertSame($r['time']['T7']['n'], array_sum($p['distribution']['counts']));
        $this->assertSame(2, $r['time']['T7']['n']);   // A 120 s and G 150 s: both "2-3 min"
        $this->assertSame([0, 0, 2, 0, 0, 0, 0, 0], $p['distribution']['counts']);
        $this->assertCount(count(AnalyticsDashboard::COLLECTION_LABELS), $p['distribution']['counts']);
        $this->assertNull($p['daily']);   // one day: no daily chart

        // Whole-kitchen evidence.
        $this->assertSame([self::D => ['Q6_bills_with_missing_records' => 1, 'Q6b_staff_reported_incidents' => 1]], $p['oversight']['by_day']);
        $this->assertSame(2, array_sum(array_column($p['oversight']['q14'], 'total')));
        $this->assertSame([['id' => $this->stations['BAR'], 'name' => 'Bar', 'colour' => AnalyticsDashboard::stationColour($this->stations['BAR']), 'requested' => 1, 'outcome_unknown' => 1]], $p['recovery']);
        $orders = collect($p['coverage'])->firstWhere('stream', 'Kitchen orders');
        $this->assertSame(19 * 3600, $orders['covered_seconds']);   // 00:00-10:00 and 11:00-20:00 of 21 elapsed hours

        // Live attention (as of 21:00).
        $this->assertMatchesRegularExpression('#data-live="L4">.*?>\s*1\s*<#s', $html);
        $this->assertMatchesRegularExpression('#data-live="L5">.*?>\s*1\s*<#s', $html);
        $this->assertMatchesRegularExpression('#data-live="L6">.*?>\s*1\s*<#s', $html);
        $this->assertMatchesRegularExpression('#data-live="L7">.*?>\s*3\s*<#s', $html);
        $this->assertMatchesRegularExpression('#data-live="L3">.*?>\s*1\s*<#s', $html);
        $this->assertStringContainsString(route('kitchen.investigation.show', 5003), $html);   // oldest outstanding, linked
        $this->assertStringContainsString('Interruption: Kitchen orders', $html);
    }

    public function test_live_attention_reads_the_current_position_by_hand(): void
    {
        $this->kitchen();
        $live = (new KitchenMetrics(new AnalyticsDataset()))->attention(null, self::D . ' 21:00:00');
        $this->assertSame(1, $live['L4_awaiting_acknowledgement']['requirements']);   // BAR on C
        $this->assertSame(self::D . ' 13:00:05', $live['L4_awaiting_acknowledgement']['oldest_eligible_at']);
        $this->assertSame(1, $live['L4_awaiting_acknowledgement']['overdue']);
        $this->assertSame(['items' => 1, 'orders' => 1, 'oldest_ready_at' => self::D . ' 17:10:05'], $live['L5_ready_awaiting_collection']);   // H
        $this->assertSame(['items' => 1, 'orders' => 1, 'oldest_collected_at' => self::D . ' 16:12:35'], $live['L6_collected_awaiting_service']);   // G
        $this->assertSame(3, $live['L7_longest_outstanding']['count']);
        $this->assertSame([5003, 5007, 5008], array_column($live['L7_longest_outstanding']['oldest'], 'quinos_sales_id'));
        $this->assertSame(['awaiting acknowledgement', 'collected, awaiting service', 'ready, awaiting collection'], array_column($live['L7_longest_outstanding']['oldest'], 'stage'));
        $this->assertSame('T03', $live['L7_longest_outstanding']['oldest'][0]['table']);
        $this->assertSame(2, $live['L1_open_exceptions']);
        $this->assertSame(1, $live['L2_unresolved_incidents']['count']);
        $this->assertSame(1, $live['L3_recovery_outcome_unknown']['count']);
        $this->assertSame(0, $live['excluded_historical']['pending_requirements']);

        // A pending requirement observed outside monitoring coverage is never "awaiting acknowledgement".
        $o = $this->send(5009, self::D . ' 18:00:00');
        $this->work($this->line($o, 'Teh', 1), 'BAR', ['basis' => 'outside_coverage']);
        $live = (new KitchenMetrics(new AnalyticsDataset()))->attention(null, self::D . ' 21:00:00');
        $this->assertSame(1, $live['L4_awaiting_acknowledgement']['requirements']);
        $this->assertSame(1, $live['excluded_historical']['pending_requirements']);

        // Yesterday's sends are in the live horizon; the day before is not (C, G, H and the 18:00 send above stay 4).
        $old = $this->send(4001, '2026-12-18 12:00:00');
        $this->work($this->line($old, 'Lama', 1), 'HOT', ['ack' => '2026-12-18 12:01:00', 'prep' => '2026-12-18 12:02:00', 'ready' => '2026-12-18 12:09:00']);
        $this->assertSame(4, (new KitchenMetrics(new AnalyticsDataset()))->attention(null, self::D . ' 21:00:00')['L7_longest_outstanding']['count']);
        $y = $this->send(4002, '2026-12-19 22:00:00');
        $this->work($this->line($y, 'Kemarin', 1), 'HOT', ['ack' => '2026-12-19 22:01:00']);
        $this->assertSame(5, (new KitchenMetrics(new AnalyticsDataset()))->attention(null, self::D . ' 21:00:00')['L7_longest_outstanding']['count']);
    }

    // ── Permissions and station scope ────────────────────────────────────────────────────────

    public function test_the_page_needs_the_analytics_permission(): void
    {
        $this->kitchen();
        $this->actingAsStaff($this->kitchenStaff(self::KITCHEN_ALL, 'Ops'))->get(route('kitchen.analytics'))->assertForbidden();
        $this->actingAsStaff($this->kitchenStaff(['kitchen.analytics.allStations', 'kitchen.monitor.all', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics'], 'No view'))
            ->get(route('kitchen.analytics'))->assertForbidden();
        $this->assertContains($this->get(route('kitchen.analytics'))->status(), [302, 403]);   // not signed in: refused by staff.auth
    }

    public function test_a_station_viewer_sees_their_stations_only_in_html_and_chart_data(): void
    {
        $this->kitchen();
        $u = $this->hotViewer(['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.monitor.station', 'kitchen.exceptions.view', 'kitchen.recovery.view']);
        $html = $this->page($u);
        $p = $this->payload($html);
        $hot = $this->stations['HOT'];

        $this->assertSame([$hot], array_column($p['stations'], 'id'));
        $this->assertNull($p['oversight']);   // whole-kitchen: not with a station scope, even with the Exception Centre permission
        $this->assertNull($p['coverage']);
        $this->assertSame([], $p['recovery']);   // the only attempt was at BAR
        $this->assertStringNotContainsString('"Bar"', json_encode($p));
        $this->assertStringNotContainsString('Bar', implode(' ', array_column($p['stations'], 'name')));
        $this->assertStringNotContainsString('TA1', $html);   // B (BAR only) never described
        $this->assertStringNotContainsString('>Kopi<', $html);
        $this->assertSame('Unavailable', $this->kpi($html, 'open_exceptions'));
        $this->assertStringNotContainsString('data-chart-card="anMissing"', $html);
        $this->assertStringNotContainsString('Reconciliation checks', $html);   // no diagnostics permission

        // Same figures as KitchenMetrics with the HOT scope: A, C (HOT part), E, G, H.
        $r = $this->cohort(['scope' => [$hot]]);
        $this->assertSame((string) $r['volume']['V2_sends'], $this->kpi($html, 'sends'));
        $this->assertSame(5, $r['volume']['V2_sends']);
        $this->assertSame(1, $r['volume']['V10_order_completion']['not_determinable']);   // C: its BAR part is outside the scope
        $this->assertSame((string) $r['volume']['V10_order_completion']['outstanding'], $this->kpi($html, 'outstanding'));
        $this->assertNull($r['volume']['V2b_sends_without_send_time']);
        // C is visible to HOT, but its only recovery attempt is at BAR: not counted for a HOT viewer (Q7 scoped by case station).
        $this->assertSame(0, $r['quality']['Q7_recovery_requests']['numerator']);
        $this->assertSame(1, $this->cohort()['quality']['Q7_recovery_requests']['numerator']);
        $this->assertSame('0', $this->kpi($html, 'recovery'));

        // Live: only what HOT can see; C's BAR acknowledgement is not described.
        $this->assertMatchesRegularExpression('#data-live="L4">.*?>\s*0\s*<#s', $html);
        $this->assertMatchesRegularExpression('#data-live="L7">.*?>\s*2\s*<#s', $html);
        $this->assertStringNotContainsString(route('kitchen.investigation.show', 5007), $html);   // no investigation permission: no link

        // Asking for a station outside the scope is refused, not silently dropped.
        $this->actingAsStaff($u)->get(route('kitchen.analytics', ['preset' => 'today', 'stations' => [$this->stations['BAR']]]))->assertForbidden();
        $this->actingAsStaff($u)->get(route('kitchen.analytics', ['preset' => 'today', 'stations' => [999]]))->assertForbidden();
    }

    public function test_analytics_alone_has_no_station_and_no_timing(): void
    {
        $this->kitchen();
        $html = $this->page($this->kitchenStaff(['kitchen.analytics.view'], 'Analyst'));
        $p = $this->payload($html);
        $this->assertStringContainsString('data-empty-state="no_stations"', $html);
        $this->assertSame('0', $this->kpi($html, 'sends'));
        $this->assertSame([], $p['stations']);
        $this->assertNull($p['journey']);
        $this->assertNull($p['distribution']);
        $this->assertNull($p['oversight']);
        $this->assertNull($p['recovery']);
        $this->assertSame('Unavailable', $this->kpi($html, 'recovery'));   // recovery figures need the Recovery Centre permission
        $this->assertStringNotContainsString('data-kpi="ack"', $html);
        $this->assertStringNotContainsString('data-analytics-stat-control', $html);
        $this->assertStringNotContainsString('Unresolved incidents</h3>', $html);
    }

    public function test_timing_and_diagnostics_follow_their_permissions(): void
    {
        $this->kitchen();
        $basic = $this->page($this->kitchenStaff(['kitchen.analytics.view', 'kitchen.analytics.allStations'], 'Basic'));
        $this->assertStringNotContainsString('data-kpi="prep"', $basic);
        $this->assertStringNotContainsString('data-chart-card="anJourney"', $basic);
        $this->assertStringNotContainsString('Reconciliation checks', $basic);
        $this->assertNull($this->payload($basic)['coverage']);
        $this->assertNull($this->payload($basic)['oversight']);   // no Exception Centre permission

        $diag = $this->page($this->kitchenStaff(['kitchen.analytics.view', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations'], 'Diag'));
        $this->assertStringContainsString('Reconciliation checks (R1 / R2 / R3)', $diag);
        $this->assertNotNull($this->payload($diag)['coverage']);
        $this->assertStringNotContainsString('data-kpi="prep"', $diag);
    }

    public function test_a_whole_kitchen_viewer_narrowing_to_a_station_loses_the_whole_kitchen_sections(): void
    {
        $this->kitchen();
        $html = $this->page($this->supervisor(), ['preset' => 'today', 'stations' => [$this->stations['BAR']]]);
        $p = $this->payload($html);
        $this->assertSame([$this->stations['BAR']], array_column($p['stations'], 'id'));
        $this->assertNull($p['oversight']);
        $this->assertSame('Unavailable', $this->kpi($html, 'open_exceptions'));
        $this->assertSame((string) $this->cohort(['scope' => [$this->stations['BAR']]])['volume']['V2_sends'], $this->kpi($html, 'sends'));
        $this->assertStringContainsString('Stations: <strong>Bar</strong>', $html);
    }

    public function test_links_lead_only_where_the_viewer_may_go_and_never_to_raw_evidence(): void
    {
        $this->kitchen();
        $html = $this->page($this->supervisor());
        $this->assertStringContainsString(route('kitchen.investigation.show', 5003), $html);
        $this->assertStringContainsString('/kitchen/recovery/attempts/', $html);
        $this->assertStringContainsString('/kitchen/exceptions/', $html);
        $this->assertStringNotContainsString('/raw', $html);

        $html = $this->page($this->kitchenStaff(['kitchen.analytics.view', 'kitchen.analytics.allStations'], 'No links'));
        $this->assertStringNotContainsString('/kitchen/investigation/bills/', $html);
        $this->assertStringNotContainsString('/kitchen/recovery/attempts/', $html);
        $this->assertStringNotContainsString('/kitchen/exceptions/', $html);
    }

    // ── Filters, dates and validation ────────────────────────────────────────────────────────

    public function test_filters_are_applied_inside_the_calculation(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $routing = DB::table('kitchen_item_routing_snapshots')->insertGetId(['quinos_item_id' => 11, 'name' => 'Nasi', 'category_id' => 7, 'routing_hash' => 'x',
            'observed_from' => '2026-12-01 00:00:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        DB::table('kitchen_sales_line_snapshots')->where('description', 'Nasi')->update(['routing_snapshot_id' => $routing]);
        DB::table('kitchen_category_snapshots')->insert(['quinos_category_id' => 7, 'name' => 'Makanan', 'config_hash' => 'c', 'observed_from' => '2026-12-01 00:00:00',
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        foreach ([
            [['order_types' => ['Take Away']], new AnalyticsFilter(orderTypes: ['Take Away']), 1],
            [['service_modes' => ['direct']], new AnalyticsFilter(serviceModes: ['direct']), 1],
            [['departments' => ['FOOD']], new AnalyticsFilter(departments: ['FOOD']), 1],
            [['categories' => [7]], new AnalyticsFilter(categories: [7]), 1],
            [['service_modes' => ['full', 'takeaway']], new AnalyticsFilter(serviceModes: ['full', 'takeaway']), 6],   // A B C E G H (E: full, cancelled)
        ] as [$q, $filter, $sends]) {
            $html = $this->page($u, ['preset' => 'today'] + $q);
            $r = $this->cohort(['filter' => $filter]);
            $this->assertSame($sends, $r['volume']['V2_sends'], json_encode($q));
            $this->assertSame((string) $sends, $this->kpi($html, 'sends'), json_encode($q));
            $this->assertSame(array_column($this->payload($html)['stations'], 'work_items', 'id'), $r['volume']['V4_station_work_items']['by_station']);
        }
        $html = $this->page($u, ['preset' => 'today', 'categories' => [7]]);
        $this->assertStringContainsString('Category: <strong>Makanan</strong>', $html);
        $this->assertStringContainsString('value="Take Away"', $html);   // order types offered from the period

        $this->actingAsStaff($u)->get(route('kitchen.analytics', ['preset' => 'today', 'service_modes' => ['bogus']]))->assertOk()->assertSee('Unknown service workflow');
    }

    public function test_the_range_is_at_most_31_days_and_never_in_the_future(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        foreach ([
            ['2026-11-01', self::D, 'at most 31 days (50 selected)'],
            ['2026-12-21', '2026-12-22', 'cannot end in the future'],
            [self::D, '2026-12-19', 'start date is after the end date'],
        ] as [$from, $to, $message]) {
            $html = $this->page($u, ['preset' => 'custom', 'from' => $from, 'to' => $to]);
            $this->assertStringContainsString($message, $html);
            $this->assertStringContainsString('Nothing was calculated', $html);
            $this->assertNull($this->payload($html), "$from..$to computes nothing");
        }
        $html = $this->page($u, ['preset' => 'custom', 'from' => '2026-11-20', 'to' => self::D]);   // exactly 31 days
        $this->assertNotNull($p = $this->payload($html));
        $this->assertCount(31, $p['daily']['labels']);
        $this->assertSame($this->cohort([], '2026-11-20')['volume']['V2_sends'], array_sum($p['daily']['sends']));
    }

    public function test_presets_are_asia_jakarta_calendar_ranges(): void
    {
        $t = '2026-12-20';
        $this->assertSame([$t, $t], AnalyticsQuery::presetRange('today', $t));
        $this->assertSame(['2026-12-19', '2026-12-19'], AnalyticsQuery::presetRange('yesterday', $t));
        $this->assertSame(['2026-12-14', $t], AnalyticsQuery::presetRange('last_7', $t));
        $this->assertSame(['2026-12-07', $t], AnalyticsQuery::presetRange('last_14', $t));
        $this->assertSame(['2026-11-21', $t], AnalyticsQuery::presetRange('last_30', $t));
        $this->assertSame(['2026-12-01', $t], AnalyticsQuery::presetRange('this_month', $t));
        $this->assertSame(['2026-11-01', '2026-11-30'], AnalyticsQuery::presetRange('previous_month', $t));
        $this->assertSame(['2026-02-01', '2026-02-28'], AnalyticsQuery::presetRange('previous_month', '2026-03-31'));
        // The default is today in Asia/Jakarta: 23:30 UTC on the 19th is already the 20th in WIB.
        $this->travelTo(Carbon::parse('2026-12-19 23:30:00', 'UTC'));
        $this->assertSame($t, AnalyticsQuery::fromInput([])->from);
    }

    public function test_multi_day_periods_add_daily_charts_and_the_oversight_trend(): void
    {
        $this->kitchen();
        $p = $this->payload($this->page($this->supervisor(), ['preset' => 'last_7']));
        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', self::D], $p['daily']['labels']);
        $this->assertSame([0, 0, 0, 0, 0, 0, 7], $p['daily']['sends']);
        $this->assertSame([null, null, null, null, null, null, 0.5], $p['daily']['completion_rate']);   // no sends: no rate, never 0
        $this->assertCount(7, $p['oversight']['by_day']);
        $this->assertSame(1, array_sum(array_column($p['oversight']['by_day'], 'Q6_bills_with_missing_records')));
    }

    public function test_business_date_basis(): void
    {
        $this->kitchen();
        DB::table('kitchen_bill_snapshots')->delete();
        foreach ([5001, 5002, 5003, 5005, 5006, 5007] as $bill) {
            $this->bill($bill, self::D . ' 11:00:00', ['business' => self::D]);
        }
        $this->bill(5008, self::D . ' 11:00:00');   // no business date recorded
        $html = $this->page($this->supervisor(), ['preset' => 'today', 'basis' => 'business']);
        $this->assertStringContainsString('Date basis: <strong>Quinos business date</strong>', $html);
        $this->assertSame('6', $this->kpi($html, 'sends'));
        $this->assertStringContainsString('data-empty-state="missing_business_dates"', $html);
        $this->assertMatchesRegularExpression('#Sends without a business date</dt><dd[^>]*>1 #', $html);
    }

    // ── Empty, degraded and remembered states ────────────────────────────────────────────────

    public function test_empty_period_says_so_and_never_shows_zero_durations(): void
    {
        $html = $this->page($this->supervisor());
        $p = $this->payload($html);
        $this->assertStringContainsString('data-empty-state="no_orders"', $html);
        $this->assertStringContainsString('data-empty-state="collector_unavailable"', $html);
        $this->assertStringContainsString('data-empty-state="no_coverage"', $html);
        $this->assertStringContainsString('No kitchen orders in this period.', $html);
        $this->assertSame([], $p['hourly']['hours']);
        $this->assertSame('—', $this->kpi($html, 'prep'));
        $this->assertSame('—', $this->kpi($html, 'completion_rate'));
    }

    public function test_insufficient_timing_evidence(): void
    {
        $o = $this->send(6001, self::D . ' 12:00:00');
        $this->work($this->line($o, 'Nasi', 1), 'HOT', ['basis' => 'outside_coverage']);
        $html = $this->page($this->supervisor());
        $this->assertStringContainsString('data-empty-state="insufficient_timing"', $html);
        $this->assertSame('—', $this->kpi($html, 'ack'));
    }

    public function test_the_selection_is_remembered_in_the_session_and_reset_forgets_it(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $this->page($u, ['preset' => 'yesterday', 'stat' => 'p90']);
        $html = $this->actingAsStaff($u)->get(route('kitchen.analytics'))->assertOk()->getContent();
        $this->assertStringContainsString('Yesterday · 1 day', $html);
        $this->assertSame('p90', $this->payload($html)['stat']);
        $html = $this->actingAsStaff($u)->get(route('kitchen.analytics', ['reset' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('Today · 1 day', $html);
    }

    // ── Safety and performance ───────────────────────────────────────────────────────────────

    public function test_the_page_reads_the_application_database_only_and_never_writes(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $foreign = 0;
        $writes = [];
        DB::listen(function ($q) use (&$foreign, &$writes) {
            $foreign += $q->connectionName !== 'mysql' ? 1 : 0;
            if (preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)\b.*\bkitchen_/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        $this->page($u);
        $this->page($u, ['preset' => 'last_30']);
        $this->assertSame(0, $foreign);
        $this->assertSame([], $writes);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_orders(): void
    {
        $u = $this->supervisor();
        $queries = function () use ($u): int {
            $html = $this->page($u);
            $this->assertSame(1, preg_match('#ms · (\d+) queries#', $html, $m));

            return (int) $m[1];
        };
        $add = function (int $from, int $n): void {
            for ($i = 0; $i < $n; $i++) {
                $o = $this->send($from + $i, self::D . ' 12:' . str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT) . ':00');
                $l = $this->line($o, 'Nasi ' . $i, 1, ['item' => 11]);
                $this->work($l, $i % 2 ? 'HOT' : 'BAR', ['ack' => self::D . ' 12:59:00', 'prep' => self::D . ' 12:59:30', 'ready' => self::D . ' 13:05:00']);
                $this->service($l, 'full', [['collected', 1, self::D . ' 13:06:00'], ['served', 1, self::D . ' 13:08:00']]);
            }
        };
        $add(7000, 3);
        $few = $queries();
        $add(7100, 40);
        $this->assertSame($few, $queries(), 'no query per order or per station');
    }

    public function test_hours_run_from_the_first_to_the_last_active_hour_and_wrap_overnight(): void
    {
        $c = array_fill(0, 24, 0);
        $c[10] = 3;
        $c[13] = 1;
        $this->assertSame([10, 11, 12, 13], AnalyticsDashboard::hourOrder($c));   // empty 11 and 12 kept
        $c = array_fill(0, 24, 0);
        foreach ([18, 20, 22, 23, 0, 1] as $h) {
            $c[$h] = 1;
        }
        $this->assertSame([18, 19, 20, 21, 22, 23, 0, 1], AnalyticsDashboard::hourOrder($c));   // one block across midnight
        $this->assertSame([], AnalyticsDashboard::hourOrder(array_fill(0, 24, 0)));
        $this->assertSame(range(0, 23), AnalyticsDashboard::hourOrder(array_fill(0, 24, 1)));

        // Over HTTP: a send at 23:30 and one at 00:20 the next day read as one service block.
        $this->travelTo(Carbon::parse('2026-12-21 06:00:00', 'Asia/Jakarta'));
        $this->send(8001, self::D . ' 23:30:00');
        $this->line($this->send['x'] = $this->send(8002, '2026-12-21 00:20:00'), 'Late', 1);
        $this->line(DB::table('kitchen_source_orders')->where('quinos_sales_id_at_send', 8001)->value('id'), 'Supper', 1);
        $p = $this->payload($this->page($this->supervisor(), ['preset' => 'custom', 'from' => self::D, 'to' => '2026-12-21']));
        $this->assertSame(['23:00', '00:00'], $p['hourly']['labels']);
    }

    public function test_interruptions_and_exception_breakdown_by_hand(): void
    {
        $this->kitchen();
        $m = new KitchenMetrics(new AnalyticsDataset());
        $w = AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, self::D . ' 21:00:00');
        $gaps = $m->interruptions($w, ['kitchen_orders', 'bills']);
        // kitchen_orders covered 00:00-10:00 and 11:00-20:00 of 21 elapsed hours: gaps 10:00-11:00 and 20:00-21:00.
        $this->assertSame([['from' => self::D . ' 10:00:00', 'to' => self::D . ' 11:00:00', 'seconds' => 3600],
            ['from' => self::D . ' 20:00:00', 'to' => self::D . ' 21:00:00', 'seconds' => 3600]], $gaps['kitchen_orders']);
        // A stream with no period: one interruption over the whole elapsed window.
        $this->assertSame([['from' => self::D . ' 00:00:00', 'to' => self::D . ' 21:00:00', 'seconds' => 21 * 3600]], $gaps['bills']);
        // Q10 and Q10b describe the same evidence: covered + interrupted = elapsed.
        $q10 = $m->oversight($w)['Q10_monitoring_coverage'];
        $this->assertSame($q10['elapsed_seconds'], $q10['by_stream']['kitchen_orders']['covered_seconds'] + array_sum(array_column($gaps['kitchen_orders'], 'seconds')));

        $q14 = $m->exceptionsByCode($w);
        $this->assertSame(2, $q14['total']);
        $this->assertSame(['total' => 1, 'active_now' => 1], array_intersect_key($q14['by_code']['TXN_EXPECTED_NOT_OBSERVED'], ['total' => 1, 'active_now' => 1]));
        DB::table('kitchen_exceptions')->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->update(['status' => 'resolved']);
        $this->assertSame(0, $m->exceptionsByCode($w)['by_code']['TXN_EXPECTED_NOT_OBSERVED']['active_now']);   // still counted as first observed
        $this->assertSame([$this->stations['BAR'] => ['requested' => 1, 'outcome_unknown' => 1]], $m->recoveryByStation($w));
        $this->assertSame([], $m->recoveryByStation($w, [$this->stations['HOT']]));
    }

    public function test_station_colours_follow_the_station_never_its_rank(): void
    {
        $this->assertSame(AnalyticsDashboard::stationColour(3), AnalyticsDashboard::stationColour(3));
        $this->assertNotSame(AnalyticsDashboard::stationColour(1), AnalyticsDashboard::stationColour(2));
        $this->assertSame(AnalyticsDashboard::UNASSIGNED_COLOUR, AnalyticsDashboard::stationColour(0));
        $this->assertNotContains('#A64B36', AnalyticsDashboard::STATION_COLOURS);   // status red is reserved
    }

    public function test_navigation_and_page_title(): void
    {
        $this->kitchen();
        $html = $this->page($this->supervisor());
        $this->assertStringContainsString('<title>Kitchen Analytics — ', $html);
        $this->assertStringContainsString('href="' . route('kitchen.analytics') . '"', $html);
        $other = $this->actingAsStaff($this->kitchenStaff(self::KITCHEN_ALL, 'Ops'))->get('/welcome')->assertOk()->getContent();
        $this->assertStringNotContainsString(route('kitchen.analytics') . '"', $other);
    }
}
