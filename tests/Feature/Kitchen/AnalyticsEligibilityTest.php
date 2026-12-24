<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Monitor\KitchenSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\TestCase;

/**
 * Phase 6C.4 Part B (phase6c4-implementation.md): operational compliance judges eligible work only. Every expected
 * figure below is worked out by hand from the fixture, independently of the calculation:
 *  - acknowledgement (T2, Q1): work a screen showed live; never Observation Only or work not observed live (6C.3);
 *  - preparation completion (Q2): preparation-tracked work that was observed live or worked on; a historical import with
 *    no staff action is excluded `not_observed_live`, never "not ready";
 *  - collection and serving (Q3, Q4, T6-T11, V10): never a historical import (observed late, no action, no service
 *    event) nor Observation Only work (no readiness);
 *  - zero eligible records give an unavailable rate (null, shown "Not available"), never 0% or 100%;
 *  - volumes (V2-V4) keep every record; the mode recorded on the work decides, never the current setting.
 */
class AnalyticsEligibilityTest extends TestCase
{
    use KitchenAnalyticsFixture;

    private const D = '2026-12-20';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
        $this->travelTo(Carbon::parse(self::D . ' 21:00:00', 'Asia/Jakarta'));
    }

    private function figures(string $from = self::D, string $to = self::D): array
    {
        return (new KitchenMetrics(new AnalyticsDataset()))->cohort(AnalyticsWindow::operationalDays($from, $to, AnalyticsWindow::COHORT),
            ['ack_thresholds' => new AckThresholds()]);
    }

    /** A live order: acknowledged, prepared, ready, collected and served. */
    private function live(int $bill, string $at, string $station = 'HOT'): int
    {
        $s = $this->send($bill, $at);
        $l = $this->line($s, 'Nasi Goreng', 1, ['item' => $bill]);
        $t = strtotime($at);
        $f = fn (int $sec) => date('Y-m-d H:i:s', $t + $sec);
        $this->work($l, $station, ['ack' => $f(65), 'prep' => $f(125), 'ready' => $f(605)]);
        $this->service($l, 'full', [['collected', 1, $f(725)], ['served', 1, $f(845)]]);

        return $l;
    }

    /** A historical import: recorded after the fact, never on a screen, no action; the work carries a service mode. */
    private function historical(int $bill, string $at, string $station = 'HOT', string $mode = 'preparation'): int
    {
        $s = $this->send($bill, $at, ['late' => true, 'seen' => date('Y-m-d H:i:s', strtotime($at) + 7200)]);
        $l = $this->line($s, 'Es Teh Manis', 2, ['item' => $bill, 'late' => true]);
        $this->work($l, $station, ['basis' => 'outside_coverage', 'mode' => $mode]);

        return $l;
    }

    public function test_historical_imports_leave_every_compliance_denominator_and_keep_their_volumes(): void
    {
        $d = self::D;
        $this->live(7001, "$d 12:00:00");
        $this->historical(7002, "$d 13:00:00");
        $r = $this->figures();
        $v = $r['volume'];
        $q = $r['quality'];
        // Volumes: both sends, both items, both station work items (routing and volume stay available).
        $this->assertSame([2, 1, 2], [$v['V2_sends'], $v['V2a_sends_observed_late'], $v['V3_order_lines']]);
        $this->assertSame([$this->stations['HOT'] => 2], $v['V4_station_work_items']['by_station']);
        // Acknowledgement: the live work only.
        $this->assertSame([1, 1, 1.0], [$q['Q1_ack_compliance']['numerator'], $q['Q1_ack_compliance']['denominator'], $q['Q1_ack_compliance']['rate']]);
        $this->assertSame(['not_observed_live' => 1], $r['time']['T2']['excluded_by_reason']);
        // Preparation, collection and serving: 1 of 1 eligible, the historical import excluded with its reason.
        foreach (['Q2_preparation_completion' => ['not_observed_live' => 1], 'Q3_collection_completion' => ['not_observed_live' => 1, 'observation_only' => 0],
            'Q4_serving_completion' => ['not_observed_live' => 1, 'observation_only' => 0]] as $k => $excluded) {
            $this->assertSame([1, 1, 1.0, $excluded], [$q[$k]['numerator'], $q[$k]['denominator'], $q[$k]['rate'], $q[$k]['excluded']], $k);
        }
        // Order completion: the live order completed; the historical one cannot be judged (never "outstanding").
        $this->assertSame([1, 0, 1], [$v['V10_order_completion']['completed'], $v['V10_order_completion']['outstanding'], $v['V10_order_completion']['not_determinable']]);
        // Durations: the live samples only; nothing taken from the import, no zero (T2 from the first observation, 5 s
        // after the send).
        foreach (['T2' => 60, 'T3' => 60, 'T5' => 480, 'T7' => 120, 'T9' => 120] as $k => $sec) {
            $this->assertSame([1, $sec], [$r['time'][$k]['n'], $r['time'][$k]['median']], $k);
        }
    }

    public function test_zero_eligible_records_give_unavailable_rates_never_zero_or_full(): void
    {
        $d = self::D;
        $this->historical(7011, "$d 12:00:00");
        $this->historical(7012, "$d 12:30:00", 'PASTRY', 'observation');
        $r = $this->figures();
        foreach (['Q1_ack_compliance', 'Q2_preparation_completion', 'Q3_collection_completion', 'Q4_serving_completion'] as $k) {
            $this->assertSame([0, 0, null], [$r['quality'][$k]['numerator'], $r['quality'][$k]['denominator'], $r['quality'][$k]['rate']], "$k is unavailable");
        }
        foreach (['T2', 'T3', 'T5', 'T7', 'T9'] as $k) {
            $this->assertSame([0, null, null, null], [$r['time'][$k]['n'], $r['time'][$k]['median'], $r['time'][$k]['p90'], $r['time'][$k]['p95']], "$k has no sample");
        }
        $this->assertSame([2, 2], [$r['volume']['V2_sends'], $r['volume']['V3_order_lines']]);
        $this->assertSame(2, $r['volume']['V10_order_completion']['not_determinable']);
        $this->assertNull($r['volume']['V10_order_completion']['rate']);
    }

    public function test_work_that_appeared_late_and_was_worked_on_is_judged_and_timed(): void
    {
        // A monitoring interruption: the send was seen late (outside coverage), then staff worked on it live.
        $d = self::D;
        $s = $this->send(7021, "$d 12:00:00", ['late' => true, 'seen' => "$d 12:20:00"]);
        $l = $this->line($s, 'Mie Goreng', 1, ['item' => 21, 'late' => true]);
        $this->work($l, 'HOT', ['basis' => 'outside_coverage', 'ack' => "$d 12:21:00", 'prep' => "$d 12:22:00", 'ready' => "$d 12:30:00"]);
        $this->service($l, 'full', [['collected', 1, "$d 12:32:00"], ['served', 1, "$d 12:34:00"]]);
        $r = $this->figures();
        $q = $r['quality'];
        // T2 is never taken from a late eligibility (6C.3); the staff actions after it are observed live and count.
        $this->assertSame(['not_observed_live' => 1], $r['time']['T2']['excluded_by_reason']);
        $this->assertSame([0, 0], [$q['Q1_ack_compliance']['denominator'], $r['time']['T2']['n']]);
        foreach (['Q2_preparation_completion', 'Q3_collection_completion', 'Q4_serving_completion'] as $k) {
            $this->assertSame([1, 1], [$q[$k]['numerator'], $q[$k]['denominator']], $k);
            $this->assertSame(0, $q[$k]['excluded']['not_observed_live'], $k);
        }
        $this->assertSame([1, 480], [$r['time']['T5']['n'], $r['time']['T5']['median']]);
        $this->assertSame([1, 120], [$r['time']['T7']['n'], $r['time']['T7']['median']]);
        // T12 (end to end from the first observation) is never taken from a late observation.
        $this->assertSame([0, ['observed_late' => 1]], [$r['time']['T12']['n'], $r['time']['T12']['excluded_by_reason']]);
    }

    public function test_observation_only_work_is_outside_acknowledgement_preparation_and_service_compliance(): void
    {
        $d = self::D;
        $this->live(7031, "$d 12:00:00");
        $s = $this->send(7032, "$d 13:00:00");
        $l = $this->line($s, 'Croissant', 1, ['item' => 32]);
        $this->work($l, 'PASTRY', ['mode' => 'observation']);   // live, on a screen, but no staff action is recorded
        $r = $this->figures();
        $q = $r['quality'];
        $this->assertSame(['observation_only' => 1], $r['time']['T2']['by_station'][$this->stations['PASTRY']]['excluded_by_reason']);
        $this->assertSame(0, $r['time']['T2']['by_station'][$this->stations['PASTRY']]['outstanding']);
        $this->assertSame([1, 1], [$q['Q1_ack_compliance']['denominator'], $q['Q2_preparation_completion']['denominator']]);
        $this->assertSame([1, 1], [$q['Q3_collection_completion']['excluded']['observation_only'], $q['Q4_serving_completion']['excluded']['observation_only']]);
        $this->assertSame([1, 1, 1.0], [$q['Q3_collection_completion']['numerator'], $q['Q3_collection_completion']['denominator'], $q['Q3_collection_completion']['rate']]);
        // The observed order is not "outstanding": no service is owed by an Observation Only station.
        $this->assertSame([1, 0, 1], [$r['volume']['V10_order_completion']['completed'], $r['volume']['V10_order_completion']['outstanding'],
            $r['volume']['V10_order_completion']['not_determinable']]);
        // Its volume and routing stay: one item, one station work item at PASTRY, recorded status pending.
        $this->assertSame(1, $r['volume']['V4_station_work_items']['by_station'][$this->stations['PASTRY']]);
        $this->assertSame(['pending' => 1], $r['volume']['V7_station_status'][$this->stations['PASTRY']]);
    }

    /**
     * Phase 6D Part A: optional staff interaction on Observation Only work (a supervisor correction, direct service at an
     * observation station such as the Gelato Bar) never introduces a compulsory measurement. Two days with the same orders:
     * on the second day the Observation Only work carries an acknowledgement, a preparation start, readiness and a full
     * collection and service. Every compliance rate and every duration sample is identical on both days; the recorded
     * events are excluded `observation_only`, never samples, never outstanding.
     */
    public function test_optional_staff_actions_on_observation_only_work_never_create_a_compliance_measurement(): void
    {
        $day = function (string $d, bool $acted, int $bill) {
            $this->live($bill, "$d 12:00:00");
            $s = $this->send($bill + 1, "$d 13:00:00");
            $l = $this->line($s, 'Gelato Cup', 1, ['item' => $bill + 1]);
            $this->work($l, 'PASTRY', ['mode' => 'observation'] + ($acted ? ['ack' => "$d 13:01:00", 'prep' => "$d 13:02:00", 'ready' => "$d 13:09:00"] : []));
            if ($acted) {
                $this->service($l, 'full', [['collected', 1, "$d 13:10:00"], ['served', 1, "$d 13:12:00"]]);
            }
        };
        $day('2026-12-19', false, 7071);
        $day(self::D, true, 7081);
        $plain = $this->figures('2026-12-19', '2026-12-19');
        $acted = $this->figures();
        $pastry = $this->stations['PASTRY'];
        foreach (['Q1_ack_compliance', 'Q2_preparation_completion', 'Q3_collection_completion', 'Q4_serving_completion'] as $k) {
            $this->assertSame([$plain['quality'][$k]['numerator'], $plain['quality'][$k]['denominator'], $plain['quality'][$k]['rate']],
                [$acted['quality'][$k]['numerator'], $acted['quality'][$k]['denominator'], $acted['quality'][$k]['rate']], $k);
        }
        $this->assertSame([1, 1], [$acted['quality']['Q3_collection_completion']['excluded']['observation_only'], $acted['quality']['Q4_serving_completion']['excluded']['observation_only']]);
        foreach (['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T12'] as $k) {
            $this->assertSame([$plain['time'][$k]['n'], $plain['time'][$k]['median'], $plain['time'][$k]['outstanding']],
                [$acted['time'][$k]['n'], $acted['time'][$k]['median'], $acted['time'][$k]['outstanding']], "$k: no sample from optional interaction");
        }
        $this->assertSame(['observation_only' => 1], $acted['time']['T2']['by_station'][$pastry]['excluded_by_reason']);
        $this->assertSame([0, 0], [$acted['time']['T5']['by_station'][$pastry]['n'] ?? 0, $acted['time']['T5']['by_station'][$pastry]['outstanding'] ?? 0]);
        foreach (['T6', 'T7', 'T8', 'T9', 'T12'] as $k) {
            $this->assertSame(1, $acted['time'][$k]['excluded_by_reason']['observation_only'] ?? 0, "$k excluded with its reason");
        }
        // Volumes keep the work; the order stays "not determinable", never completed by optional service.
        $this->assertSame([2, 2], [$acted['volume']['V2_sends'], $acted['volume']['V3_order_lines']]);
        $this->assertSame([1, 0, 1], [$acted['volume']['V10_order_completion']['completed'], $acted['volume']['V10_order_completion']['outstanding'],
            $acted['volume']['V10_order_completion']['not_determinable']]);
    }

    public function test_the_mode_recorded_on_the_work_decides_never_the_current_setting(): void
    {
        $d = self::D;
        // PASTRY work created in Observation Only; HOT work created with the full workflow.
        $s = $this->send(7041, "$d 12:00:00");
        $this->work($this->line($s, 'Roti', 1, ['item' => 41]), 'PASTRY', ['mode' => 'observation']);
        $s = $this->send(7042, "$d 12:10:00");
        $this->work($this->line($s, 'Sup', 1, ['item' => 42]), 'HOT', ['ack' => "$d 12:11:00", 'prep' => "$d 12:12:00"]);
        $before = $this->figures();
        // The stations' modes change afterwards (PASTRY to the full workflow, HOT to Observation Only).
        foreach (['PASTRY' => KitchenSettings::MODE_FULL, 'HOT' => KitchenSettings::MODE_OBSERVATION] as $code => $mode) {
            DB::table('kitchen_settings')->insert(['scope' => 'station', 'scope_id' => $this->stations[$code], 'key' => 'monitor.operating_mode', 'value' => (string) $mode,
                'updated_by' => 1, 'created_at' => "$d 20:00:00", 'updated_at' => "$d 20:00:00"]);
        }
        $after = $this->figures();
        $this->assertSame($before['quality'], $after['quality']);
        $this->assertSame($before['time'], $after['time']);
        // HOT (recorded full workflow) is judged: preparing, not ready yet; PASTRY (recorded observation) is not.
        $this->assertSame([0, 1, 0.0], [$after['quality']['Q2_preparation_completion']['numerator'], $after['quality']['Q2_preparation_completion']['denominator'],
            $after['quality']['Q2_preparation_completion']['rate']]);
        $this->assertSame(1, $after['time']['T5']['outstanding']);
    }

    public function test_missing_timestamps_are_excluded_never_counted_as_zero(): void
    {
        $d = self::D;
        $s = $this->send(7051, "$d 12:00:00");
        $l = $this->line($s, 'Ayam Bakar', 1, ['item' => 51]);
        // Ready recorded, but the preparation start was never recorded (a skipped step).
        $this->work($l, 'HOT', ['ack' => "$d 12:01:00", 'ready' => "$d 12:15:00"]);
        $r = $this->figures();
        foreach (['T4', 'T5'] as $k) {
            $this->assertSame([0, null, ['missing_timestamp' => 1]], [$r['time'][$k]['n'], $r['time'][$k]['min'], $r['time'][$k]['excluded_by_reason']], $k);
        }
        $this->assertSame([1, 1], [$r['quality']['Q2_preparation_completion']['numerator'], $r['quality']['Q2_preparation_completion']['denominator']]);
    }

    public function test_a_mixed_period_judges_the_live_days_and_merges_exactly(): void
    {
        // 20 Dec: historical imports only. 21 Dec: one live order, one historical import.
        $this->historical(7061, '2026-12-20 12:00:00');
        $this->historical(7062, '2026-12-20 13:00:00');
        $this->travelTo(Carbon::parse('2026-12-21 21:00:00', 'Asia/Jakarta'));
        $this->live(7063, '2026-12-21 12:00:00');
        $this->historical(7064, '2026-12-21 13:00:00');
        $metrics = new KitchenMetrics(new AnalyticsDataset());
        $w = AnalyticsWindow::operationalDays('2026-12-20', '2026-12-21', AnalyticsWindow::COHORT);
        $opt = ['ack_thresholds' => new AckThresholds()];
        $r = $metrics->cohort($w, $opt);
        $this->assertSame([4, 3], [$r['volume']['V2_sends'], $r['volume']['V2a_sends_observed_late']]);
        foreach (['Q1_ack_compliance', 'Q2_preparation_completion', 'Q3_collection_completion', 'Q4_serving_completion'] as $k) {
            $this->assertSame([1, 1, 1.0], [$r['quality'][$k]['numerator'], $r['quality'][$k]['denominator'], $r['quality'][$k]['rate']], $k);
        }
        $this->assertSame(3, $r['quality']['Q2_preparation_completion']['excluded']['not_observed_live']);
        // The day states merged equal the window computed directly (the dashboard's per-day cache).
        $merged = $metrics->fromStates($w, $opt, $metrics->cohortByDay($w, $opt));
        $this->assertSame($r['quality'], $merged['quality']);
        $this->assertSame($r['time'], $merged['time']);
        // The historical day alone: every rate unavailable.
        $day = $metrics->cohort(AnalyticsWindow::operationalDays('2026-12-20', '2026-12-20', AnalyticsWindow::COHORT), $opt);
        $this->assertNull($day['quality']['Q2_preparation_completion']['rate']);
    }
}
