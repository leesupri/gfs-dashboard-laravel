<?php

namespace Tests\Feature\Kitchen;

use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\CohortState;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Reports\KitchenReports;
use App\Services\Kitchen\Reports\ReportRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\Support\KitchenReportsFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.3: Kitchen Reports (phase6c3-implementation.md). Every report reconciled with KitchenMetrics for the same
 * selection; permissions, station isolation and restricted details on every request; multi-station items counted once;
 * the investigation filters applied inside the calculation; server-side pages; the 31-day limit; application database
 * only, read only, with a query count that does not grow with the rows.
 */
class KitchenReportsTest extends TestCase
{
    use KitchenAnalyticsFixture, KitchenReportsFixture, KitchenStaff;

    private const D = '2026-12-20';

    private const SUPERVISOR = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations',
        'kitchen.analytics.details', 'kitchen.exceptions.view', 'kitchen.recovery.view', 'kitchen.health.view', 'kitchen.investigation.view'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
        $this->travelTo(Carbon::parse(self::D . ' 21:00:00', 'Asia/Jakarta'));
    }

    private function supervisor(array $without = []): StaffUser
    {
        return $this->kitchenStaff(array_values(array_diff(self::SUPERVISOR, $without)), 'Rina');
    }

    private function hotViewer(array $permissions): StaffUser
    {
        $u = $this->kitchenStaff($permissions, 'Hot Analyst');
        DB::table('kitchen_station_staff')->insert(['station_id' => $this->stations['HOT'], 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);

        return $u;
    }

    private function page(StaffUser $u, string $report, array $query = ['preset' => 'today']): string
    {
        return $this->actingAsStaff($u)->get(route('kitchen.reports.show', [$report] + $query))->assertOk()->getContent();
    }

    /** The report's view model, built by the service as the controller builds it. */
    private function vm(StaffUser $u, string $report, array $in = ['preset' => 'today'], ?array $scope = null): array
    {
        $access = new AnalyticsAccess($u);
        $req = ReportRequest::fromInput($in, $u->hasAccess(KitchenReports::PERM_DETAILS), $u->hasAccess('kitchen.exceptions.view'), self::D);

        return app(KitchenReports::class)->build($report, $req, $access, $u, $scope ?? $access->scope($req->query->stations));
    }

    private function metrics(): KitchenMetrics
    {
        return new KitchenMetrics(new AnalyticsDataset());
    }

    private function window(): AnalyticsWindow
    {
        return AnalyticsWindow::operationalDays(self::D, self::D, AnalyticsWindow::COHORT);
    }

    private function cohort(array $opt = []): array
    {
        return $this->metrics()->cohort($this->window(), $opt + ['ack_thresholds' => new AckThresholds()]);
    }

    private function table(array $vm, string $id = 'main'): array
    {
        foreach ($vm['tables'] as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }
        $this->fail("No table {$id}");
    }

    private function card(array $vm, string $id): array
    {
        foreach ($vm['cards'] as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        $this->fail("No card {$id}");
    }

    // ── Reconciliation ───────────────────────────────────────────────────────────────────

    public function test_one_group_of_every_fact_gives_exactly_the_cohort_figures(): void
    {
        $this->kitchen();
        $opt = ['ack_thresholds' => new AckThresholds()];
        $m = $this->metrics();
        $states = $m->cohortGroups($this->window(), $opt, fn (array $s, array $facts) => ['all' => $facts]);
        $this->assertEquals($this->cohort(), $m->fromStates($this->window(), $opt, $states));
        // Item groups partition the items: their order lines add up to V3, their sends never exceed V2.
        $groups = $m->cohortGroups($this->window(), $opt, function (array $s, array $facts) {
            $g = [];
            foreach ($facts as $f) {
                $g[$f['item_key']][] = $f;
            }

            return $g;
        });
        $v3 = array_sum(array_map(fn ($st) => $m->groupFigures($st, $opt)['volume']['V3_order_lines'], $groups));
        $this->assertSame($this->cohort()['volume']['V3_order_lines'], $v3);

        // Phase 6D: a timing projection (the item and category rows of Item Preparation and Preparation Time) gives the
        // same figures as a complete state for everything it keeps; the other durations are null, never zero.
        $item = function (array $s, array $facts) {
            $g = [];
            foreach ($facts as $f) {
                $g[$f['item_key']][] = $f;
            }

            return $g;
        };
        $projected = $m->cohortGroups($this->window(), $opt, $item, null, fn (string $k) => CohortState::timing(['T3', 'T5']));
        $this->assertSame(array_keys($groups), array_keys($projected));
        foreach ($groups as $key => $full) {
            $a = $m->groupFigures($full, $opt);
            $b = $m->groupFigures($projected[$key], $opt);
            foreach (['T3', 'T5'] as $k) {
                $expected = $a['time'][$k];
                unset($expected['by_station']);
                $this->assertEquals($expected, $b['time'][$k], "{$key} {$k}");
            }
            foreach (array_diff(CohortState::T_KEYS, ['T3', 'T5']) as $k) {
                $this->assertNull($b['time'][$k], "{$key} {$k} is not described by the projection");
            }
            unset($a['time'], $b['time']);
            $this->assertEquals($a, $b, "{$key}: every count, quantity and rate is the complete state's");
        }
        $this->assertGreaterThan(0, array_sum(array_map(fn ($st) => $m->groupFigures($st, $opt)['time']['T5']['n'], $projected)), 'the fixture has T5 samples');
        $this->expectException(\LogicException::class);
        reset($projected)->toArray();
    }

    public function test_every_report_reconciles_with_kitchen_metrics_for_the_same_selection(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $c = $this->cohort();
        $w = $this->window();
        $m = $this->metrics();

        $j = $this->vm($u, 'order-journey');
        $this->assertSame($c['volume']['V2_sends'], $j['reconcile']['V2_sends']);
        $this->assertSame(8, $j['reconcile']['V2_sends']);
        $this->assertSame($c['volume']['V3_order_lines'], $j['reconcile']['V3_order_lines']);
        $this->assertEquals($c['volume']['V10_order_completion'], $j['reconcile']['V10']);
        $this->assertSame(8, $this->table($j)['total'], 'one row per send');

        $mr = $this->vm($u, 'missing-records');
        $this->assertEquals($m->oversight($w)['Q6_missing_kitchen_records'], $mr['reconcile']['Q6']);
        $this->assertSame(1, $this->card($mr, 'Q6')['value']);
        $this->assertSame(1, $this->card($mr, 'U')['value'], 'the inferred finding is counted apart, never as missing');

        $sa = $this->vm($u, 'station-activity');
        $this->assertEquals($c['volume']['V4_station_work_items'], $sa['reconcile']['V4']);
        $this->assertEquals($c['volume']['V7_station_status'], $sa['reconcile']['V7']);

        $ip = $this->vm($u, 'item-preparation');
        $this->assertEquals($c['volume']['V5_customer_quantity'], $ip['reconcile']['V5']);
        $this->assertEquals($c['quality']['Q2_preparation_completion'], $ip['reconcile']['Q2']);

        $ack = $this->vm($u, 'acknowledgement');
        $this->assertEquals($c['time']['T2'], $ack['reconcile']['T2']);
        $this->assertEquals($c['quality']['Q1_ack_compliance'], $ack['reconcile']['Q1']);

        $pt = $this->vm($u, 'preparation-time');
        foreach (['T3', 'T4', 'T5'] as $k) {
            $this->assertEquals($c['time'][$k], $pt['reconcile'][$k]);
        }

        $cs = $this->vm($u, 'collection-serving');
        $this->assertEquals($c['quality']['Q3_collection_completion'], $cs['reconcile']['Q3']);
        $this->assertEquals($c['quality']['Q4_serving_completion'], $cs['reconcile']['Q4']);
        $this->assertEquals($c['volume']['V8_service_quantity'], $cs['reconcile']['V8']);

        $this->assertEquals($c['quality']['Q5_cancellation'], $this->vm($u, 'cancellations')['reconcile']['Q5']);
        $rc = $this->vm($u, 'recovery');
        $this->assertEquals($c['quality']['Q7_recovery_requests'], $rc['reconcile']['Q7']);
        $this->assertEquals($c['quality']['Q8_recovery_receipt_reported'], $rc['reconcile']['Q8']);
        $this->assertSame([['what' => 'Reprint kitchen order', 'n' => 1, 'bills' => 1], ['what' => 'Reprint receipt', 'n' => 0, 'bills' => 0]], $this->table($rc, 'quinos')['rows']);

        $ex = $this->vm($u, 'exceptions');
        $this->assertSame($m->exceptionsByCode($w)['total'], $ex['reconcile']['Q14']);
        $this->assertSame(3, $ex['reconcile']['Q14']);

        $cov = $this->vm($u, 'coverage');
        $this->assertEquals($m->monitoringCoverage($w), $cov['reconcile']['Q10']);
        $this->assertEquals($c['checks'], $cov['reconcile']['checks']);
    }

    public function test_every_report_renders_with_cards_tables_and_the_paper_note(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $hub = $this->actingAsStaff($u)->get(route('kitchen.reports'))->assertOk()->getContent();
        foreach (array_keys(KitchenReports::REPORTS) as $r) {
            $this->assertStringContainsString('href="' . route('kitchen.reports.show', $r) . '"', $hub);
            $html = $this->page($u, $r);
            $this->assertStringContainsString('data-report="' . $r . '"', $html);
            $this->assertStringContainsString('Physical paper printing is not observable', $html);
        }
        foreach (glob(resource_path('views/kitchen/reports/*.blade.php')) as $view) {
            $this->assertStringNotContainsString('dark:', file_get_contents($view), basename($view) . ': the design uses CSS variables, never dark: variants');
            // A table scrolls inside its card: the scroller is the containing block, so an sr-only header cannot escape it
            // and widen the page (Part G, 390 px: the "Links" header added 790 px of page overflow).
            preg_match_all('/class="([^"]*overflow-x-auto[^"]*)"/', file_get_contents($view), $m);
            foreach ($m[1] as $class) {
                $this->assertContains('relative', explode(' ', $class), basename($view) . ": scroller without relative: $class");
            }
        }
        // A bill is an identifier: plain digits, never grouped like a count.
        $journey = $this->page($u, 'order-journey');
        $this->assertMatchesRegularExpression('/data-sort="5001">\s*5001\s*</', $journey);
        $this->assertStringNotContainsString('5,001', $journey);
        $this->assertStringContainsString('href="' . route('kitchen.reports') . '"', $this->actingAsStaff($u)->get(route('kitchen.analytics', ['preset' => 'today']))->getContent(),
            'the Analytics dashboard links to the hub');
    }

    // ── Permissions, isolation, restricted details ───────────────────────────────────────

    public function test_each_report_needs_its_own_permission(): void
    {
        $this->kitchen();
        $viewer = $this->kitchenStaff(['kitchen.analytics.view', 'kitchen.analytics.allStations'], 'Viewer');
        $hub = $this->actingAsStaff($viewer)->get(route('kitchen.reports'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-report="order-journey" data-blocked="1"#', $hub);
        $this->assertMatchesRegularExpression('#data-report="station-activity" data-blocked="0"#', $hub);
        foreach (['order-journey', 'missing-records', 'acknowledgement', 'preparation-time', 'recovery', 'exceptions', 'coverage'] as $r) {
            $this->actingAsStaff($viewer)->get(route('kitchen.reports.show', $r))->assertForbidden();
        }
        foreach (['station-activity', 'item-preparation', 'coordination', 'collection-serving'] as $r) {
            $html = $this->page($viewer, $r);
            $this->assertStringContainsString('need kitchen.analytics.performance', str_replace('needs', 'need', $html));
        }
        $this->actingAsStaff($viewer)->get(route('kitchen.reports.journey', 5001))->assertForbidden();
        $this->actingAsStaff($viewer)->get(route('kitchen.reports.show', 'no-such-report'))->assertNotFound();
        $this->actingAsStaff($this->kitchenStaff(['kitchen.exceptions.view'], 'Ops'))->get(route('kitchen.reports'))->assertForbidden();
        // Missing records and exceptions need the whole kitchen: a station-scoped viewer with the Exception Centre is refused.
        $hot = $this->hotViewer(['kitchen.analytics.view', 'kitchen.exceptions.view', 'kitchen.analytics.details']);
        $this->actingAsStaff($hot)->get(route('kitchen.reports.show', 'missing-records'))->assertForbidden();
    }

    public function test_a_station_viewer_sees_only_their_stations_in_every_report_and_journey(): void
    {
        $this->kitchen();
        $u = $this->hotViewer(['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.details', 'kitchen.recovery.view']);
        $vm = $this->vm($u, 'order-journey');
        $bills = array_column($this->table($vm)['rows'], 'bill');
        sort($bills);
        $this->assertSame([5001, 5003, 5005, 5007, 5008], $bills, 'BAR-only and PASTRY-only sends are absent');
        $html = $this->page($u, 'order-journey');
        $this->assertStringNotContainsString('Kopi', $html);
        $this->assertStringNotContainsString('TA1', $html);
        $sa = $this->table($this->vm($u, 'station-activity'));
        $this->assertSame(['Hot'], array_column($sa['rows'], 'station'));
        $this->assertNull($this->card($this->vm($u, 'cancellations'), 'V3c')['value'], 'whole-kitchen figures are null under a scope');
        // The journey of a bill with nothing at HOT does not exist for this viewer; a requested station outside scope is refused.
        $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5002))->assertNotFound();
        $this->actingAsStaff($u)->get(route('kitchen.reports.show', ['order-journey', 'preset' => 'today', 'stations' => [$this->stations['BAR']]]))->assertForbidden();
        $j = $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5003))->assertOk()->getContent();
        $this->assertStringContainsString('Partly in your scope', $j);
        $this->assertStringNotContainsString('Es Jeruk', $j, 'sales lines without a record name no station: whole kitchen only');
        $this->assertStringNotContainsString('>Bar<', $j);
        // Recovery at BAR is outside the HOT scope.
        $this->assertSame([], $this->table($this->vm($u, 'recovery'))['rows']);
    }

    public function test_restricted_filters_and_columns_need_the_details_permission(): void
    {
        $this->kitchen();
        $u = $this->supervisor(['kitchen.analytics.details']);
        $html = $this->page($u, 'station-activity', ['preset' => 'today', 'bill' => 5001, 'item' => 'Nasi']);
        $this->assertStringContainsString('data-ignored', $html);
        $vm = $this->vm($u, 'station-activity', ['preset' => 'today', 'bill' => 5001]);
        $this->assertSame(['bill'], $vm['ignored']);
        $this->assertEquals($this->cohort()['volume']['V4_station_work_items'], $vm['reconcile']['V4'], 'an ignored filter changes nothing');
        $this->assertStringNotContainsString('id="rp-bill"', $html);
        $mr = $this->vm($u, 'missing-records');
        $this->assertArrayNotHasKey('bill', array_flip(array_column($this->table($mr)['columns'], 'key')));
        $this->assertNull($this->table($mr)['rows'][0]['bill']);
        $this->assertStringNotContainsString('T03', $this->page($u, 'missing-records'));
    }

    // ── Multi-station, filters, pages, limits ────────────────────────────────────────────

    public function test_a_multi_station_item_is_one_order_item_and_station_work_at_each_station(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $co = $this->vm($u, 'coordination');
        $this->assertSame(1, $this->card($co, 'X1')['value']);
        $this->assertSame([['stations' => 'Hot + Bar', 'items' => 1]], $this->table($co, 'combinations')['rows']);
        $rows = $this->table($co)['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame('Platter', $rows[0]['item']);
        // X2: BAR is not ready yet, so the spread is outstanding, not zero.
        $this->assertNull($this->card($co, 'X2')['value']);
        $ip = $this->table($this->vm($u, 'item-preparation'));
        $platter = array_values(array_filter($ip['rows'], fn ($r) => $r['item'] === 'Platter'))[0];
        $this->assertSame(1, $platter['lines'], 'counted once');
        $this->assertSame('Hot, Bar', $platter['stations']);
    }

    public function test_investigation_filters_narrow_the_facts_inside_the_calculation(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $byBill = $this->vm($u, 'order-journey', ['preset' => 'today', 'bill' => 5003]);
        $this->assertSame([5003], array_column($this->table($byBill)['rows'], 'bill'));
        $this->assertSame(1, $this->card($byBill, 'V2')['value']);
        $this->assertSame([5003], array_column($this->table($this->vm($u, 'order-journey', ['preset' => 'today', 'table' => 't03']))['rows'], 'bill'));
        $item = $this->table($this->vm($u, 'item-preparation', ['preset' => 'today', 'item' => 'kop']));
        $this->assertSame(['Kopi'], array_column($item['rows'], 'item'));
        $this->assertSame(['Kopi'], array_column($this->table($this->vm($u, 'item-preparation', ['preset' => 'today', 'terminal' => 'POS2']))['rows'], 'item'));
        $hist = $this->vm($u, 'order-journey', ['preset' => 'today', 'coverage' => 'historical']);
        $this->assertSame([5009], array_column($this->table($hist)['rows'], 'bill'));
        $time = $this->vm($u, 'order-journey', ['preset' => 'today', 'time_from' => '15:00', 'time_to' => '16:30']);
        $this->assertSame([5006, 5007], array_values(array_map(fn ($r) => $r['bill'], array_reverse($this->table($time)['rows']))));
        $exc = $this->vm($u, 'order-journey', ['preset' => 'today', 'exception' => DB::table('kitchen_exceptions')->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->value('reference')]);
        $this->assertSame([5003], array_column($this->table($exc)['rows'], 'bill'));
        $none = $this->vm($u, 'order-journey', ['preset' => 'today', 'confidence' => 'low']);
        $this->assertSame([], $this->table($none)['rows']);
        $this->assertStringContainsString('No kitchen send matches this selection.', $this->page($u, 'order-journey', ['preset' => 'today', 'confidence' => 'low']));
        // The filtered figures are the KitchenMetrics figures of the kept facts: restricted, so whole-kitchen figures are null.
        $this->assertNull($this->card($this->vm($u, 'cancellations', ['preset' => 'today', 'item' => 'Sup']), 'V3c')['value']);
        $mr = $this->vm($u, 'missing-records', ['preset' => 'today', 'item' => 'jeruk']);
        $this->assertCount(1, $this->table($mr)['rows']);
        $this->assertSame('Es Jeruk', $this->table($mr)['rows'][0]['items']);
    }

    public function test_invalid_selections_calculate_nothing(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        foreach ([['preset' => 'custom', 'from' => '2026-11-01', 'to' => '2026-12-20'], ['preset' => 'today', 'bill' => 'abc'], ['preset' => 'today', 'time_from' => '25:00'],
            ['preset' => 'today', 'time_from' => '18:00', 'time_to' => '09:00'], ['preset' => 'today', 'confidence' => 'certain']] as $q) {
            $html = $this->page($u, 'order-journey', $q);
            $this->assertStringContainsString('Nothing was calculated', $html);
            $this->assertStringNotContainsString('data-calc', $html);
        }
        $ok = $this->page($u, 'order-journey', ['preset' => 'custom', 'from' => '2026-11-20', 'to' => '2026-12-20']);
        $this->assertStringContainsString('31 days', $ok);
        $this->assertStringContainsString('data-calc', $ok);
    }

    public function test_server_side_pages_and_sort_with_unavailable_values_last(): void
    {
        $u = $this->supervisor();
        for ($i = 0; $i < 30; $i++) {
            $o = $this->send(8000 + $i, self::D . ' 12:' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . ':00');
            $this->work($this->line($o, 'Item ' . $i, 1, ['item' => 100 + $i]), 'HOT', $i % 3 ? ['ack' => self::D . ' 12:45:00'] : []);
        }
        $p1 = $this->table($this->vm($u, 'order-journey', ['preset' => 'today', 'sort' => 'bill', 'dir' => 'asc']));
        $this->assertSame(30, $p1['total']);
        $this->assertSame(2, $p1['pages']);
        $this->assertCount(25, $p1['rows']);
        $this->assertSame(8000, $p1['rows'][0]['bill']);
        $p2 = $this->table($this->vm($u, 'order-journey', ['preset' => 'today', 'sort' => 'bill', 'dir' => 'asc', 'page' => 2]));
        $this->assertSame([8025, 8026, 8027, 8028, 8029], array_column($p2['rows'], 'bill'));
        $this->assertCount(30, $this->table($this->vm($u, 'order-journey', ['preset' => 'today', 'per_page' => 50]))['rows']);
        $bad = $this->table($this->vm($u, 'order-journey', ['preset' => 'today', 'sort' => 'nonexistent']));
        $this->assertSame('send_at', $bad['sort'], 'unknown sort keys fall back to the default');
        // Observation-only work has no acknowledgement to count: unavailable, last in both directions (never sorted as 0).
        $obs = $this->send(8100, self::D . ' 13:30:00');
        $this->work($this->line($obs, 'Observed', 1, ['item' => 200]), 'PASTRY', ['mode' => 'observation']);
        foreach (['asc', 'desc'] as $dir) {
            $all = $this->table($this->vm($u, 'order-journey', ['preset' => 'today', 'sort' => 'acknowledged', 'dir' => $dir, 'per_page' => 100]))['rows'];
            $this->assertSame(8100, end($all)['bill'], $dir);
            $this->assertSame('Observation only', end($all)['acknowledged']['text']);
        }
        $html = $this->page($u, 'order-journey', ['preset' => 'today']);
        $this->assertStringContainsString('Page 1 of 2', $html);
        $this->assertStringContainsString('rel="next"', $html);
    }

    public function test_historical_imports_and_observation_only_stations_never_give_staff_timings(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $before = $this->vm($u, 'acknowledgement');
        // A historical import with an acknowledgement time recorded: excluded, never a sample. The builder gives a line
        // first seen late, long after its send time, the timing basis outside_coverage (WorkItemBuilder::timing()).
        $late = $this->send(5100, self::D . ' 19:00:00', ['late' => true, 'seen' => self::D . ' 20:40:00']);
        $this->work($this->line($late, 'Late', 1, ['item' => 300, 'late' => true]), 'HOT', ['ack' => self::D . ' 20:41:00', 'basis' => 'outside_coverage']);
        $after = $this->vm($u, 'acknowledgement');
        $this->assertSame($before['reconcile']['T2']['n'], $after['reconcile']['T2']['n']);
        $this->assertSame(1, $after['reconcile']['T2']['excluded_by_reason']['not_observed_live'] ?? 0);
        $this->assertStringContainsString('not observed live', implode(' ', $after['notes']));
        // Observation-only PASTRY: no sample, nothing awaiting acknowledgement, excluded with its reason (never a zero time).
        $pastry = array_values(array_filter($this->table($after)['rows'], fn ($r) => $r['label'] === 'Pastry'))[0];
        $this->assertSame([0, null, 0, ['observation_only' => 1]], [$pastry['n'], $pastry['median'], $pastry['outstanding'], $pastry['reasons']]);
        $this->assertSame(0, $after['reconcile']['Q1']['overdue_open'] - $before['reconcile']['Q1']['overdue_open']);
        // The Order Journey row of the historical send never reads "0 / n" (or "1 / 1" from an imported time).
        $journey = array_values(array_filter($this->table($this->vm($u, 'order-journey'))['rows'], fn ($r) => $r['bill'] === 5100))[0];
        $this->assertSame(['Not observed live', null], [$journey['acknowledged']['text'], $journey['acknowledged']['sort']]);
        $html = $this->page($u, 'station-activity');
        $this->assertStringContainsString('Observation-only stations display work without recording staff actions', $html);
        $this->assertStringContainsString('were not observed live (historical import or outside monitoring coverage)', $html);
    }

    public function test_business_date_basis_discloses_sends_without_a_business_date(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $vm = $this->vm($u, 'order-journey', ['preset' => 'today', 'basis' => AnalyticsWindow::BUSINESS]);
        $card = $this->card($vm, 'V2c');
        $this->assertSame($this->metrics()->cohort(AnalyticsWindow::operationalDays(self::D, self::D, AnalyticsWindow::BUSINESS), ['ack_thresholds' => new AckThresholds()])['volume']['V2c_sends_without_business_date'], $card['value']);
        $this->assertGreaterThan(0, $card['value']);
    }

    // ── Journey ──────────────────────────────────────────────────────────────────────────

    public function test_the_journey_keeps_every_stage_apart_and_never_claims_paper(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        // A modifier sales line carried on its parent's kitchen line (link kind modifier) is recorded, never "without a record".
        $mod = $this->salesOnly(5003, 'Sambal Pisah', self::D . ' 13:00:00', [1]);
        DB::table('kitchen_line_links')->insert(['source_line_id' => $this->lineOf['C'], 'sales_line_snapshot_id' => $mod, 'link_kind' => 'modifier', 'pass' => 1,
            'confidence' => 'medium', 'rule_version' => 1, 'state' => 'auto', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        $html = $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5003))->assertOk()->getContent();
        $this->assertStringNotContainsString('Sambal Pisah', $html);
        foreach (['Sale recorded', 'Kitchen record observed', 'Paper printed', 'Expected station', 'Observed routing', 'Screen observation', 'Staff acknowledgement',
            'Preparation started', 'Ready', 'Collected', 'Served', 'Reprint requested in Quinos', 'Sales lines without a kitchen record'] as $stage) {
            $this->assertStringContainsString($stage, $html);
        }
        $this->assertMatchesRegularExpression('#data-stage="paper" data-state="not_observable"#', $html);
        $this->assertStringNotContainsString('data-stage="paper" data-state="recorded"', $html);
        $this->assertStringContainsString('Es Jeruk', $html);
        $this->assertStringContainsString('Missing kitchen record (system-detected)', $html);
        $this->assertStringContainsString('Reprint kitchen order', $html);
        $this->assertStringContainsString('href="' . route('kitchen.investigation.show', 5003) . '"', $html);
        $ex = (int) DB::table('kitchen_exceptions')->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->value('id');
        $this->assertStringContainsString('href="' . route('kitchen.exceptions.show', $ex) . '"', $html);
        // The uncertain finding on 5001 is labelled inferred.
        $this->assertStringContainsString('Uncertain kitchen record (inferred)', $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5001))->getContent());
        // Observation only, historical import: no staff action, no time used.
        $obs = $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5009))->assertOk()->getContent();
        $this->assertStringContainsString('data-historical', $obs);
        $this->assertStringContainsString('Observation-only station: no staff action is owed', $obs);
        $this->assertMatchesRegularExpression('#data-stage="acknowledged" data-state="not_applicable"#', $obs);
        // Phase 6D: a time recorded anyway on Observation Only work (for example a supervisor correction) is shown as optional
        // information, never hidden and never measured.
        $this->assertSame(1, DB::table('kitchen_work_items')->where('workflow_mode', 'observation')->whereNull('acknowledged_at')->limit(1)
            ->update(['acknowledged_at' => self::D . ' 14:00:00']));
        $obs = $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 5009))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#data-stage="acknowledged" data-state="recorded"#', $obs);
        $this->assertStringContainsString('Optional (Observation Only): recorded for information, not measured', $obs);
        $this->actingAsStaff($u)->get(route('kitchen.reports.journey', 999999))->assertNotFound();
    }

    // ── Standards: application database only, read only, bounded queries ────────────────

    public function test_reports_read_the_application_database_only_and_never_write(): void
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
        $this->actingAsStaff($u)->get(route('kitchen.reports'))->assertOk();
        foreach (array_keys(KitchenReports::REPORTS) as $r) {
            $this->page($u, $r, ['preset' => 'last_30']);
        }
        foreach ([5001, 5003, 5009] as $bill) {
            $this->actingAsStaff($u)->get(route('kitchen.reports.journey', $bill))->assertOk();
        }
        $this->assertSame(0, $foreign);
        $this->assertSame([], $writes);
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        $u = $this->supervisor();
        $add = function (int $from, int $n): void {
            for ($i = 0; $i < $n; $i++) {
                $o = $this->send($from + $i, self::D . ' 12:' . str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT) . ':00');
                $l = $this->line($o, 'Nasi ' . $i, 1, ['item' => 11]);
                $this->work($l, $i % 2 ? 'HOT' : 'BAR', ['ack' => self::D . ' 12:59:00', 'prep' => self::D . ' 12:59:30', 'ready' => self::D . ' 13:05:00']);
                $this->work($l, 'PASTRY', ['mode' => 'observation']);
                $this->service($l, 'full', [['collected', 1, self::D . ' 13:06:00'], ['served', 1, self::D . ' 13:08:00']]);
            }
        };
        $counts = function () use ($u): array {
            $out = [];
            foreach (array_keys(KitchenReports::REPORTS) as $r) {
                $this->assertSame(1, preg_match('#ms · (\d+) queries#', $this->page($u, $r), $m), $r);
                $out[$r] = (int) $m[1];
            }

            return $out;
        };
        $add(7000, 3);
        $few = $counts();
        $add(7100, 60);
        $this->assertSame($few, $counts(), 'no query per row, per send or per station');
    }

    public function test_navigation_has_one_reports_item_for_every_report(): void
    {
        $this->kitchen();
        $u = $this->supervisor();
        $html = $this->page($u, 'coordination');
        $this->assertStringContainsString('href="' . route('kitchen.reports') . '"', $html);
        foreach (array_keys(KitchenReports::REPORTS) as $r) {
            $this->assertStringNotContainsString('href="' . route('kitchen.reports.show', $r) . '" class="nav', $html);
        }
        $this->assertStringContainsString('<title>Expo and Multi-Station Coordination — ', $html);
        $const = new \ReflectionClassConstant(\App\Services\Navigation\NavigationMenu::class, 'GROUPS');
        $items = collect($const->getValue())->flatMap(fn ($g) => $g['items'] ?? [])->filter(fn ($i) => str_starts_with($i['route'] ?? '', 'kitchen.reports'));
        $this->assertCount(1, $items);
    }
}
