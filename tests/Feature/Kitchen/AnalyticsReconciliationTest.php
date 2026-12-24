<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\DurationStats;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Monitor\Quantity;
use Illuminate\Support\Facades\DB;
use Tests\Support\AnalyticsEquivalence;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\TestCase;

/**
 * Phase 6C.1, Part B: the analytics foundation reconciled against synthetic fixtures (analytics-reconciliation.md).
 * Every expected figure below is worked out by hand from the fixture in the same test (the arithmetic is written
 * next to it), never read back from the implementation.
 */
class AnalyticsReconciliationTest extends TestCase
{
    use AnalyticsEquivalence;
    use KitchenAnalyticsFixture;

    private const D = '2026-12-20';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
    }

    private function metrics(): KitchenMetrics
    {
        return new KitchenMetrics(new AnalyticsDataset(2));   // chunks of two sends: the chunk boundary is exercised too
    }

    private function cohort(string $first = self::D, ?string $last = null, string $asOf = '2026-12-21 06:00:00', array $opt = []): array
    {
        $w = AnalyticsWindow::days($first, $last ?? $first, AnalyticsWindow::COHORT, $asOf);
        $r = $this->metrics()->cohort($w, $opt);
        $this->assertReconciles($r);
        // Phase 6C.1A: every scenario here is also the optimised = reference comparison, and per-day states = direct.
        $this->assertSameAsReference($w, $opt, $r);

        return $r;
    }

    /** R1 for every item key: each sent portion is in exactly one place (cancelled, not left the pass, served, in hand, returned, withdrawn). */
    private function assertReconciles(array $r): void
    {
        $this->assertSame(0, $r['checks']['R1_stage_identity_breaks']);
        $this->assertSame(0, $r['checks']['R3_service_counter_replay_mismatches']);
        foreach ($r['volume']['V5_customer_quantity'] as $key => $c) {
            $s = $r['volume']['V8_service_quantity'][$key];
            $rhs = Quantity::milli($c['cancelled']) + Quantity::milli($s['not_left']) + Quantity::milli($s['served_total']) + Quantity::milli($s['in_hand'])
                + Quantity::milli($s['return_pending']) + Quantity::milli($s['withdrawn']) - Quantity::milli($s['excess_left']);
            $this->assertSame(Quantity::milli($c['sent']), $rhs, "R1 for {$key}");
            $this->assertSame(Quantity::milli($c['sent']), Quantity::milli($c['active']) + Quantity::milli($c['cancelled']), "sent = active + cancelled for {$key}");
            $this->assertSame(Quantity::milli($s['served_total']), Quantity::milli($s['served']) + Quantity::milli($s['handed_over']) + Quantity::milli($s['direct']), "served total for {$key}");
        }
    }

    private function samples(array $stat): array
    {
        return ['n' => $stat['n'], 'min' => $stat['min'], 'median' => $stat['median'], 'max' => $stat['max']];
    }

    // ── Volumes, stages and durations ─────────────────────────────────────────────────────────────

    public function test_a_normal_order_reconciles_volume_stages_and_durations(): void
    {
        $this->bill(5001, self::D . ' 12:00:00');
        $o = $this->send(5001, self::D . ' 12:00:00');                       // observed 12:00:05
        $nasi = $this->line($o, 'Nasi Goreng', 2, ['item' => 101]);
        $teh = $this->line($o, 'Es Teh', 1, ['item' => 201]);
        $this->work($nasi, 'HOT', ['ack' => self::D . ' 12:01:05', 'prep' => self::D . ' 12:02:05', 'first' => self::D . ' 12:08:05', 'ready' => self::D . ' 12:10:05']);
        $this->work($teh, 'BAR', ['ack' => self::D . ' 12:00:35', 'prep' => self::D . ' 12:00:35', 'ready' => self::D . ' 12:03:05']);
        $this->service($nasi, 'full', [['collected', 2, self::D . ' 12:12:05'], ['served', 2, self::D . ' 12:14:05']]);
        $this->service($teh, 'full', [['collected', 1, self::D . ' 12:04:05'], ['served', 1, self::D . ' 12:05:05']]);

        $r = $this->cohort();
        $v = $r['volume'];
        $this->assertSame([1, 1, 2], [$v['V1_bills'], $v['V2_sends'], $v['V3_order_lines']]);
        $this->assertSame([$this->stations['HOT'] => 1, $this->stations['BAR'] => 1], $v['V4_station_work_items']['by_station']);
        $this->assertSame(['label' => 'Nasi Goreng', 'linked' => true, 'lines' => 1, 'sent' => 2.0, 'active' => 2.0, 'cancelled' => 0.0], $v['V5_customer_quantity']['item:101']);
        $this->assertSame(['full' => 2, 'direct' => 0, 'takeaway' => 0, 'not_recorded' => 0], $v['V9_service_modes']);

        $t = $r['time'];
        // T2 eligibility → acknowledgement: HOT 12:00:05 → 12:01:05 = 60, BAR 12:00:05 → 12:00:35 = 30. Nearest rank: median = rank 1 of 2 = 30.
        $this->assertSame(['n' => 2, 'avg' => 45.0, 'median' => 30, 'p90' => 60, 'p95' => 60, 'min' => 30, 'max' => 60], array_intersect_key($t['T2'], array_flip(['n', 'avg', 'median', 'p90', 'p95', 'min', 'max'])));
        $this->assertSame([60], [$t['T2']['by_station'][$this->stations['HOT']]['median']]);
        $this->assertSame(['n' => 2, 'min' => 0, 'median' => 0, 'max' => 60], $this->samples($t['T3']));        // 60 and 0 (acknowledge and start together)
        $this->assertSame(['n' => 2, 'min' => 150, 'median' => 150, 'max' => 360], $this->samples($t['T4']));   // 12:02:05→12:08:05 and 12:00:35→12:03:05
        $this->assertSame(['n' => 2, 'min' => 150, 'median' => 150, 'max' => 480], $this->samples($t['T5']));
        $this->assertSame(['n' => 2, 'min' => 60, 'median' => 60, 'max' => 120], $this->samples($t['T6']));    // ready → collected
        $this->assertSame(['n' => 2, 'min' => 60, 'median' => 60, 'max' => 120], $this->samples($t['T9']));
        $this->assertSame(['n' => 2, 'min' => 300, 'median' => 300, 'max' => 840], $this->samples($t['T12'])); // 12:00:05 → 12:05:05 / 12:14:05
        $this->assertSame(['clock_unverified' => 1], $t['T1']['excluded_by_reason'], 'no clock evidence: terminal and portal times are never compared');

        $q = $r['quality'];
        $this->assertSame([2, 2], [$q['Q1_ack_compliance']['numerator'], $q['Q1_ack_compliance']['denominator']]);
        $this->assertSame(1.0, $q['Q2_preparation_completion']['rate']);
        $this->assertSame(1.0, $q['Q4_serving_completion']['rate']);
        $this->assertSame(0.0, $q['Q5_cancellation']['rate']);
    }

    public function test_a_multi_station_item_is_one_customer_line_and_followers_are_never_counted(): void
    {
        $this->bill(5002, self::D . ' 13:00:00');
        $o = $this->send(5002, self::D . ' 13:00:00');
        $platter = $this->line($o, 'Mixed Platter', 2, ['item' => 301]);
        $cheese = $this->line($o, 'extra cheese', 1, ['item' => 302, 'parent' => $platter]);      // modifier with its own kitchen line
        $this->line($o, 'no onion', 1, ['remark_of' => $platter]);                                  // preparation instruction
        $this->line($o, 'Mixed Platter', -1, ['unlinked' => true]);                                 // the void send Quinos adds: evidence only
        $this->work($platter, 'HOT', ['ack' => self::D . ' 13:01:00', 'prep' => self::D . ' 13:01:00', 'ready' => self::D . ' 13:05:00']);
        $this->work($platter, 'BAR', ['ack' => self::D . ' 13:02:00', 'prep' => self::D . ' 13:02:00', 'ready' => self::D . ' 13:09:00']);
        $this->work($cheese, 'HOT', ['ack' => self::D . ' 13:01:00']);
        $this->service($platter, 'full', [['collected', 2, self::D . ' 13:10:00'], ['served', 2, self::D . ' 13:11:00']]);

        $r = $this->cohort();
        $v = $r['volume'];
        $this->assertSame(1, $v['V3_order_lines']);
        $this->assertSame([2, 1], [$v['V3b_follower_lines'], $v['V3c_void_send_lines']]);
        $this->assertSame([$this->stations['HOT'] => 1, $this->stations['BAR'] => 1], $v['V4_station_work_items']['by_station'], 'the modifier work item is not a requirement');
        $this->assertSame(['item:301'], array_keys($v['V5_customer_quantity']));
        $this->assertSame(2.0, $v['V5_customer_quantity']['item:301']['sent'], 'customer quantity counted once');
        $this->assertSame(2.0, $v['V6_station_preparation_quantity'][$this->stations['HOT']]['item:301']);
        $this->assertSame(2.0, $v['V6_station_preparation_quantity'][$this->stations['BAR']]['item:301'], 'each station prepares its share: a station figure');
        // The item is ready when the last station is (13:09); collected at 13:10.
        $this->assertSame(['n' => 1, 'min' => 60, 'median' => 60, 'max' => 60], $this->samples($r['time']['T6']));
        $this->assertSame(['n' => 2, 'min' => 240, 'median' => 240, 'max' => 420], $this->samples($r['time']['T5']));
    }

    public function test_partial_preparation_collection_and_service_by_different_people(): void
    {
        $this->bill(5003, self::D . ' 14:00:00');
        $o = $this->send(5003, self::D . ' 14:00:00');
        $sate = $this->line($o, 'Sate', 3, ['item' => 401]);
        $this->work($sate, 'HOT', ['ack' => self::D . ' 14:01:05', 'prep' => self::D . ' 14:01:05', 'first' => self::D . ' 14:05:05', 'ready' => self::D . ' 14:09:05']);
        $this->service($sate, 'full', [
            ['collected', 2, self::D . ' 14:10:05', 'self_reported'],
            ['served', 1, self::D . ' 14:11:05', 'self_reported'],
            ['collected', 1, self::D . ' 14:12:05', 'selected_on_shared_screen'],
            ['served', 2, self::D . ' 14:15:05', 'selected_on_shared_screen'],
        ]);

        $t = $this->cohort()['time'];
        $this->assertSame(240, $t['T4']['median']);   // first readiness 14:05:05 - start 14:01:05
        $this->assertSame(480, $t['T5']['median']);   // full readiness 14:09:05
        $this->assertSame(60, $t['T6']['median']);    // first collection 14:10:05
        $this->assertSame(180, $t['T7']['median']);   // full collection 14:12:05 (2 + 1)
        $this->assertSame(60, $t['T8']['median']);    // first service 14:11:05 - first collection 14:10:05
        $this->assertSame(300, $t['T9']['median']);   // full service 14:15:05 (1 + 2)
        // T10, each service event against the oldest portion in hand: 14:11:05 - 14:10:05 = 60; 14:15:05 - 14:10:05 = 300.
        $this->assertSame(['n' => 2, 'min' => 60, 'median' => 60, 'max' => 300], $this->samples($t['T10']));
        $q = $this->cohort()['quality'];
        $this->assertSame(['selected_on_shared_screen' => 2, 'self_reported' => 2], $q['Q13_handler_attribution_basis'], 'who handled food is reported by basis, never as verified performance');
    }

    public function test_direct_service_and_takeaway_handover_are_separate_quantities(): void
    {
        $this->bill(5004, self::D . ' 15:00:00');
        $o = $this->send(5004, self::D . ' 15:00:00');
        $kopi = $this->line($o, 'Kopi', 2, ['item' => 501]);
        $this->work($kopi, 'BAR', ['ack' => self::D . ' 15:00:35', 'prep' => self::D . ' 15:00:35', 'ready' => self::D . ' 15:02:05', 'service' => 'direct']);
        $this->service($kopi, 'direct', [['served_direct', 2, self::D . ' 15:03:05']]);
        $this->bill(5005, self::D . ' 15:30:00');
        $t = $this->send(5005, self::D . ' 15:30:00', ['type' => 'Take Away']);
        $mie = $this->line($t, 'Mie', 1, ['item' => 601]);
        $this->work($mie, 'HOT', ['ack' => self::D . ' 15:31:05', 'prep' => self::D . ' 15:31:05', 'ready' => self::D . ' 15:40:05', 'service' => 'takeaway']);
        $this->service($mie, 'takeaway', [['collected', 1, self::D . ' 15:41:05'], ['handed_over', 1, self::D . ' 15:45:05']]);

        $r = $this->cohort();
        $s = $r['volume']['V8_service_quantity'];
        $this->assertSame([0.0, 0.0, 2.0, 2.0], [$s['item:501']['collected'], $s['item:501']['served'], $s['item:501']['direct'], $s['item:501']['served_total']]);
        $this->assertSame([1.0, 0.0, 1.0, 1.0], [$s['item:601']['collected'], $s['item:601']['served'], $s['item:601']['handed_over'], $s['item:601']['served_total']]);
        $this->assertSame(['full' => 0, 'direct' => 1, 'takeaway' => 1, 'not_recorded' => 0], $r['volume']['V9_service_modes']);
        $this->assertSame(300, $r['time']['T11']['median']);           // ready 15:40:05 → handed over 15:45:05
        $this->assertSame(1, $r['time']['T6']['n'], 'only the takeaway item is collected');
        $this->assertSame(0, $r['time']['T8']['n'], 'collection → service is a full-service duration');
        $this->assertSame(['n' => 2, 'min' => 180, 'median' => 180, 'max' => 900], $this->samples($r['time']['T12']));   // 15:00:05→15:03:05, 15:30:05→15:45:05
    }

    public function test_returns_and_withdrawals_keep_every_portion_accounted_for(): void
    {
        $this->bill(5006, self::D . ' 16:00:00');
        $o = $this->send(5006, self::D . ' 16:00:00');
        $ayam = $this->line($o, 'Ayam', 2, ['item' => 701]);
        $ikan = $this->line($o, 'Ikan', 1, ['item' => 702]);
        foreach ([$ayam, $ikan] as $l) {
            $this->work($l, 'HOT', ['ack' => self::D . ' 16:01:00', 'prep' => self::D . ' 16:01:00', 'ready' => self::D . ' 16:10:00']);
        }
        $this->service($ayam, 'full', [['collected', 2, self::D . ' 16:11:00'], ['returned', 1, self::D . ' 16:12:00'], ['return_released', 1, self::D . ' 16:13:00'],
            ['collected', 1, self::D . ' 16:14:00'], ['served', 2, self::D . ' 16:15:00']]);
        $this->service($ikan, 'full', [['collected', 1, self::D . ' 16:11:00'], ['returned', 1, self::D . ' 16:12:00'], ['return_withdrawn', 1, self::D . ' 16:13:00']]);

        $r = $this->cohort();
        $s = $r['volume']['V8_service_quantity'];
        // Ayam: collected 2+1 = 3, returned 1, released 1, served 2 → in hand 3-2-1 = 0, nothing owed.
        $this->assertSame([3.0, 1.0, 1.0, 0.0, 2.0, 0.0, 0.0], [$s['item:701']['collected'], $s['item:701']['returned'], $s['item:701']['released'],
            $s['item:701']['withdrawn'], $s['item:701']['served_total'], $s['item:701']['in_hand'], $s['item:701']['outstanding']]);
        // Ikan: collected 1, returned 1, withdrawn 1: never served, nothing more to serve from this line.
        $this->assertSame([1.0, 1.0, 0.0, 0.0, 0.0], [$s['item:702']['withdrawn'], $s['item:702']['returned'], $s['item:702']['served_total'], $s['item:702']['return_pending'], $s['item:702']['outstanding']]);
        $this->assertSame(['numerator' => 1, 'denominator' => 2, 'rate' => 0.5], array_diff_key($r['quality']['Q4_serving_completion'], ['excluded' => 1]));
        // T10 (first in, first out): the return took one of the 16:11 portions; the 16:15 service starts from the other 16:11 portion → 240 s.
        $this->assertSame(['n' => 1, 'min' => 240, 'median' => 240, 'max' => 240], $this->samples($r['time']['T10']));
    }

    public function test_additional_sends_and_transfers_stay_with_the_bill_at_send(): void
    {
        $this->bill(5007, self::D . ' 17:00:00');
        $a = $this->send(5007, self::D . ' 17:00:00');
        $this->line($a, 'Sup', 1, ['item' => 801, 'bill_now' => 5099]);                     // fully transferred, same sales line (reliable)
        $b = $this->send(5007, self::D . ' 17:20:00');                                        // an additional send on the same bill
        $this->line($b, 'Nasi', 1, ['item' => 802]);
        $this->bill(5008, self::D . ' 17:30:00');
        $c = $this->send(5008, self::D . ' 17:30:00');
        $this->line($c, 'Teh', 1, ['item' => 803, 'bill_now' => 5098, 'confidence' => 'low']);  // moved, matched only by table: identity uncertain

        $r = $this->cohort();
        $this->assertSame([2, 3, 3], [$r['volume']['V1_bills'], $r['volume']['V2_sends'], $r['volume']['V3_order_lines']], 'bills counted at send: 5007 and 5008');
        $this->assertSame(['numerator' => 2, 'denominator' => 3, 'rate' => 0.6667, 'linked' => 3], $r['quality']['Q11_high_confidence_matching']);
    }

    public function test_cancellations_at_every_stage(): void
    {
        $this->bill(5010, self::D . ' 18:00:00');
        $o = $this->send(5010, self::D . ' 18:00:00');
        $a = $this->line($o, 'Cancel before ack', 1, ['item' => 901, 'void' => 1]);
        $b = $this->line($o, 'Cancel after start', 3, ['item' => 902, 'void' => 2]);
        $c = $this->line($o, 'Cancel after collection', 1, ['item' => 903, 'void' => 1]);
        $this->work($a, 'HOT');
        $this->work($b, 'HOT', ['ack' => self::D . ' 18:01:00', 'prep' => self::D . ' 18:01:00']);
        $this->work($c, 'HOT', ['ack' => self::D . ' 18:01:00', 'prep' => self::D . ' 18:01:00', 'ready' => self::D . ' 18:05:00']);
        $this->service($c, 'full', [['collected', 1, self::D . ' 18:06:00']]);
        $this->bill(5011, self::D . ' 18:10:00', ['void' => true]);
        $d = $this->send(5011, self::D . ' 18:10:00');
        $vd = $this->line($d, 'Bill voided', 2, ['item' => 904]);
        $this->work($vd, 'HOT');

        $r = $this->cohort();
        $v = $r['volume'];
        $this->assertSame([1.0, 2.0, 1.0, 2.0], array_map(fn ($k) => $v['V5_customer_quantity'][$k]['cancelled'], ['item:901', 'item:902', 'item:903', 'item:904']));
        $this->assertSame(['cancelled' => 3, 'preparing' => 1], $v['V7_station_status'][$this->stations['HOT']]);
        $this->assertSame(['numerator' => 3, 'denominator' => 4, 'rate' => 0.75, 'partly_cancelled_lines' => 1], $r['quality']['Q5_cancellation']);
        // Cancelled after collection: one portion is out beyond the active quantity (0): shown as excess, nothing owed.
        $this->assertSame([1.0, 1.0, 0.0], [$v['V8_service_quantity']['item:903']['in_hand'], $v['V8_service_quantity']['item:903']['excess_left'], $v['V8_service_quantity']['item:903']['outstanding']]);
        $this->assertSame(0, $r['time']['T2']['outstanding'], 'a cancelled pending item is not waiting for acknowledgement');
        $this->assertSame(1, $r['time']['T5']['outstanding'], 'the partly cancelled item is still being prepared');
        $this->assertSame(['numerator' => 0, 'denominator' => 1, 'rate' => 0.0], array_diff_key($r['quality']['Q2_preparation_completion'], ['excluded' => 1]));
    }

    public function test_missing_records_staff_reports_recovery_coverage_and_open_investigations(): void
    {
        foreach ([5020, 5021, 5022] as $i => $bill) {
            $this->bill($bill, self::D . ' 1' . $i . ':00:00');
        }
        $this->bill(5023, '2026-12-21 10:00:00');                                                       // the next day: not in the denominator
        $this->exception('TXN_EXPECTED_NOT_OBSERVED', ['bill' => 5020]);
        $this->exception('TXN_EXPECTED_NOT_OBSERVED', ['bill' => 5020]);                                // same bill: counted once
        $this->exception('TXN_GROUP_SHORT', ['bill' => 5021, 'status' => 'confirmed']);
        $this->exception('TXN_EXPECTED_NOT_OBSERVED', ['bill' => 5022, 'status' => 'auto_cleared', 'recurrence' => 1]);   // the record appeared
        $this->exception('INCIDENT_PAPER_TICKET_MISSING', ['origin' => 'manual', 'category' => 'paper_ticket_missing', 'reported_at' => self::D . ' 13:00:00', 'status' => 'investigating']);
        $this->exception('INCIDENT_MISSING_ITEM', ['origin' => 'manual', 'category' => 'missing_item', 'reported_at' => self::D . ' 14:00:00', 'status' => 'resolved']);
        $this->coverage('lines', self::D . ' 00:00:00', self::D . ' 12:00:00', 'collector_stopped');
        $this->coverage('lines', self::D . ' 13:00:00', null);
        DB::table('kitchen_collector_state')->insert(['stream' => 'lines', 'last_success_at' => '2026-12-21 00:00:00', 'created_at' => self::D . ' 00:00:00', 'updated_at' => self::D . ' 00:00:00']);

        $o = $this->metrics()->oversight(AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, '2026-12-21 06:00:00'));
        $this->assertSame([2, 3, 0.6667], [$o['Q6_missing_kitchen_records']['numerator'], $o['Q6_missing_kitchen_records']['denominator'], $o['Q6_missing_kitchen_records']['rate']]);
        $this->assertSame(['missing_item' => 1, 'paper_ticket_missing' => 1], $o['Q6b_staff_reported_incidents']['by_category']);
        $this->assertSame(['numerator' => 1, 'denominator' => 6, 'rate' => 0.1667], $o['Q9_exception_recurrence']);
        $this->assertSame(3, $o['Q12_unresolved_investigations']['open']);   // two open, one investigating
        // 00:00-12:00 and 13:00-24:00 (open period, last success at midnight) = 23 h of 24.
        $this->assertSame(['covered_seconds' => 82800, 'rate' => 0.9583], $o['Q10_monitoring_coverage']['by_stream']['lines']);

        // Recovery: two attempts on one send, both handed off, one receipt reported by staff.
        $s = $this->send(5020, self::D . ' 10:00:00');
        $this->line($s, 'Rendang', 1, ['item' => 1201]);
        $this->recoveryAttempt($s, 'HOT', self::D . ' 10:20:00', ['handed' => self::D . ' 10:21:00', 'reported' => self::D . ' 10:25:00']);
        $this->recoveryAttempt($s, 'BAR', self::D . ' 10:30:00', ['handed' => self::D . ' 10:31:00', 'unknown' => self::D . ' 10:40:00']);
        $q = $this->cohort()['quality'];
        $this->assertSame([2, 1, 2.0], [$q['Q7_recovery_requests']['numerator'], $q['Q7_recovery_requests']['denominator'], $q['Q7_recovery_requests']['rate']]);
        $this->assertSame([1, 2, 1], [$q['Q8_recovery_receipt_reported']['numerator'], $q['Q8_recovery_receipt_reported']['denominator'], $q['Q7_recovery_requests']['outcome_unknown']]);
    }

    public function test_untrustworthy_times_are_excluded_by_reason_never_replaced(): void
    {
        $this->clock('POS1', self::D, 3, 7);       // fast by 3-7 s: known within 4 s
        $this->clock('POS3', self::D, 0, 120);     // known only within 120 s: too wide
        $this->bill(5040, self::D . ' 19:00:00');
        $a = $this->send(5040, self::D . ' 19:00:00', ['seen' => self::D . ' 19:00:10']);
        $la = $this->line($a, 'A', 1, ['item' => 1301, 'terminal' => 'POS1']);
        $b = $this->send(5040, self::D . ' 19:05:00', ['seen' => self::D . ' 19:05:10']);
        $lb = $this->line($b, 'B', 1, ['item' => 1302, 'terminal' => 'POS2']);
        $c = $this->send(5040, self::D . ' 19:10:00', ['late' => true, 'seen' => self::D . ' 21:00:00']);
        $lc = $this->line($c, 'C', 1, ['item' => 1303, 'terminal' => 'POS1']);
        $d = $this->send(5040, self::D . ' 19:15:00', ['seen' => self::D . ' 19:15:10']);
        $ld = $this->line($d, 'D', 1, ['item' => 1304, 'terminal' => 'POS3']);
        $this->work($la, 'HOT', ['eligible' => null, 'ack' => self::D . ' 19:01:00']);                                 // eligibility missing
        $this->work($lb, 'HOT', ['basis' => 'outside_coverage', 'ack' => self::D . ' 19:06:00']);                      // not observed live
        $this->work($lc, 'HOT', ['eligible' => self::D . ' 21:00:00', 'ack' => self::D . ' 20:59:00']);                 // acknowledged before eligible
        $this->work($ld, 'HOT', ['ack' => self::D . ' 19:16:10', 'prep' => self::D . ' 19:16:10', 'ready' => self::D . ' 19:20:10']);
        $this->service($lc, 'full', [['collected', 1, self::D . ' 21:05:00'], ['served', 1, self::D . ' 21:06:00']]);

        $t = $this->cohort()['time'];
        // T1: A is POS1, offset 3..7 → 5: true send 18:59:55, observed 19:00:10 → 15 s. B: no clock. C: observed late. D: band too wide.
        $this->assertSame(['n' => 1, 'min' => 15, 'median' => 15, 'max' => 15], $this->samples($t['T1']));
        $this->assertSame(['clock_unverified' => 2, 'observed_late' => 1], $t['T1']['excluded_by_reason']);
        $this->assertSame(['missing_timestamp' => 1, 'negative_interval' => 1, 'not_observed_live' => 1], $t['T2']['excluded_by_reason']);
        $this->assertSame(['n' => 1, 'min' => 60, 'median' => 60, 'max' => 60], $this->samples($t['T2']));   // D: 19:15:10 → 19:16:10
        $this->assertSame(['observed_late' => 1], $t['T12']['excluded_by_reason'], 'a late observation cannot start an end-to-end time');
    }

    public function test_an_overnight_order_belongs_to_its_send_date_and_activity_to_each_event_date(): void
    {
        $this->bill(5050, self::D . ' 23:49:00');
        $o = $this->send(5050, self::D . ' 23:50:00');
        $l = $this->line($o, 'Late Supper', 1, ['item' => 1401]);
        $this->work($l, 'HOT', ['ack' => self::D . ' 23:51:05', 'prep' => self::D . ' 23:51:05', 'ready' => self::D . ' 23:59:05']);
        $this->service($l, 'full', [['collected', 1, '2026-12-21 00:05:05'], ['served', 1, '2026-12-21 00:10:05']]);

        $d = $this->cohort();
        $this->assertSame(1, $d['volume']['V2_sends']);
        $this->assertSame(1200, $d['time']['T12']['median']);   // 23:50:05 → 00:10:05 next day
        $this->assertSame(0, $this->cohort('2026-12-21')['volume']['V2_sends'], 'the next day has no send in its cohort');

        $m = $this->metrics();
        $actD = $m->activity(AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::ACTIVITY, '2026-12-21 06:00:00'));
        $actN = $m->activity(AnalyticsWindow::days('2026-12-21', '2026-12-21', AnalyticsWindow::ACTIVITY, '2026-12-21 06:00:00'));
        $this->assertSame([$this->stations['HOT'] => 1], $actD['A1_acknowledgements']);
        $this->assertSame([$this->stations['HOT'] => 1], $actD['A4_full_readiness']);
        $this->assertSame([], $actD['A5_service_events']);
        $this->assertSame([], $actN['A1_acknowledgements']);
        $this->assertSame(['collected' => 1, 'served' => 1], $actN['A5_service_events']);
        $this->assertSame(['item:1401' => ['collected' => 1.0, 'served' => 1.0]], $actN['A6_service_quantity']);

        // As of 23:59:59 the food had not been collected yet: the replay stops there.
        $early = $this->cohort(self::D, null, self::D . ' 23:59:59');
        $this->assertSame([0, 1], [$early['time']['T6']['n'], $early['time']['T6']['outstanding']]);
        $this->assertSame(0.0, $early['volume']['V8_service_quantity']['item:1401']['collected']);
    }

    public function test_supervisor_corrections_are_excluded_from_durations_and_counters_replay_exactly(): void
    {
        $this->bill(5060, self::D . ' 20:00:00');
        $o = $this->send(5060, self::D . ' 20:00:00');
        $l = $this->line($o, 'Gado', 2, ['item' => 1501]);
        $w = $this->work($l, 'HOT', ['ack' => self::D . ' 20:01:00', 'prep' => self::D . ' 20:01:00', 'ready' => self::D . ' 20:20:00']);
        $this->workEvent($w, 'reopened', self::D . ' 20:10:00');
        $sl = $this->service($l, 'full', [['collected', 2, self::D . ' 20:21:00'], ['served', 1, self::D . ' 20:22:00'],
            ['corrected', null, self::D . ' 20:30:00', 'supervisor_recorded', ['before' => ['served' => 1], 'after' => ['collected' => 2, 'served' => 2]]]]);

        $r = $this->cohort();
        $this->assertSame(['corrected' => 1], $r['time']['T5']['excluded_by_reason']);
        $this->assertSame(['corrected' => 1], $r['time']['T6']['excluded_by_reason']);
        $this->assertSame(2.0, $r['volume']['V8_service_quantity']['item:1501']['served_total'], 'the correction is the record');

        DB::table('kitchen_service_lines')->where('id', $sl)->update(['qty_served' => 5]);   // a stored counter that no event explains
        $broken = $this->metrics()->cohort(AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, '2026-12-21 06:00:00'));
        $this->assertSame(1, $broken['checks']['R3_service_counter_replay_mismatches'], 'reported, never hidden');
    }

    public function test_mixed_units_and_restricted_station_visibility(): void
    {
        $this->bill(5070, self::D . ' 20:00:00');
        $o = $this->send(5070, self::D . ' 20:00:00');
        $beef = $this->line($o, 'Beef (kg)', 0.5, ['item' => 1601]);
        $soup = $this->line($o, 'Soup', 2, ['item' => 1602]);
        $plat = $this->line($o, 'Platter', 1, ['item' => 1603]);
        $this->work($beef, 'HOT');
        $this->work($soup, 'BAR');
        $this->work($plat, 'HOT');
        $this->work($plat, 'BAR');

        $all = $this->cohort();
        $this->assertSame(['item:1601', 'item:1602', 'item:1603'], array_keys($all['volume']['V5_customer_quantity']), 'quantities stay per item: no cross-item total');
        $this->assertSame(0.5, $all['volume']['V5_customer_quantity']['item:1601']['sent']);

        $hot = $this->cohort(self::D, null, '2026-12-21 06:00:00', ['scope' => [$this->stations['HOT']]]);
        $v = $hot['volume'];
        $this->assertSame([2, 1], [$v['V3_order_lines'], $v['V3a_order_lines_partly_visible']], 'the soup (bar only) is not described at all');
        $this->assertSame(['item:1601'], array_keys($v['V5_customer_quantity']), 'a partly visible item is not given a customer quantity');
        $this->assertSame([$this->stations['HOT'] => 2], $v['V4_station_work_items']['by_station']);
        $this->assertSame(['item:1601' => 0.5, 'item:1603' => 1.0], $v['V6_station_preparation_quantity'][$this->stations['HOT']]);
        $this->assertNull($v['V3b_follower_lines']);
    }

    public function test_unrecorded_policies_are_not_filled_in_from_the_current_configuration(): void
    {
        $this->bill(5080, self::D . ' 11:00:00');
        $o = $this->send(5080, self::D . ' 11:00:00');
        $l = $this->line($o, 'Old work', 1, ['item' => 1701]);
        $this->work($l, 'HOT', ['mode' => null, 'role' => null, 'service' => null, 'ack' => self::D . ' 11:01:00']);
        $this->service($l, 'full', [['collected', 1, self::D . ' 11:05:00']]);   // the service line records its own mode
        $l2 = $this->line($o, 'Older work', 1, ['item' => 1702]);
        $this->work($l2, 'HOT', ['mode' => null, 'role' => null, 'service' => null, 'ack' => self::D . ' 11:01:00']);

        $r = $this->cohort();
        $this->assertSame(['full' => 1, 'direct' => 0, 'takeaway' => 0, 'not_recorded' => 1], $r['volume']['V9_service_modes']);
        $this->assertSame(0, $r['time']['T3']['n'] + $r['time']['T3']['outstanding'], 'preparation tracking not recorded and not started: no preparation duration');
        $this->assertSame(['numerator' => 0, 'denominator' => 0, 'rate' => null], array_diff_key($r['quality']['Q2_preparation_completion'], ['excluded' => 1]));
    }

    // ── Method and safety ─────────────────────────────────────────────────────────────────────────

    public function test_one_percentile_method_nearest_rank(): void
    {
        $ten = [10, 20, 30, 40, 50, 60, 70, 80, 90, 100];
        $s = DurationStats::of($ten);
        $this->assertSame([10, 55.0, 50, 90, 100, 10, 100], [$s['n'], $s['avg'], $s['median'], $s['p90'], $s['p95'], $s['min'], $s['max']]);   // ranks 5, 9, 10
        $twenty = range(1, 20);
        $s = DurationStats::of($twenty);
        $this->assertSame([10, 18, 19], [$s['median'], $s['p90'], $s['p95']]);   // ranks 10, 18, 19
        $one = DurationStats::of([42], ['corrected' => 2], 3);
        $this->assertSame([1, 42, 42, 42, 2, 3], [$one['n'], $one['median'], $one['p90'], $one['p95'], $one['excluded'], $one['outstanding']]);
        $none = DurationStats::of([], ['missing_timestamp' => 1]);
        $this->assertSame([0, null, null, 1], [$none['n'], $none['avg'], $none['median'], $none['excluded']], 'no sample: no figure, never zero');
    }

    public function test_windows_are_asia_jakarta_days_and_reject_bad_input(): void
    {
        $w = AnalyticsWindow::days('2026-12-20', '2026-12-21', AnalyticsWindow::COHORT, '2026-12-22 00:00:00');
        $this->assertSame(['2026-12-20 00:00:00', '2026-12-22 00:00:00'], [$w->fromString(), $w->toString()]);
        $this->assertSame(172800, $w->elapsedSeconds());
        $this->assertSame('2026-12-19', AnalyticsWindow::days('2026-12-20', '2026-12-20', AnalyticsWindow::COHORT, null, '04:00')->operationalDate('2026-12-20 03:59:59'));
        $this->expectException(\InvalidArgumentException::class);
        AnalyticsWindow::days('2026-12-21', '2026-12-20');
    }

    public function test_calculations_read_the_application_database_only_and_never_write(): void
    {
        $this->bill(5090, self::D . ' 12:00:00');
        $o = $this->send(5090, self::D . ' 12:00:00');
        $l = $this->line($o, 'X', 1, ['item' => 1801]);
        $this->work($l, 'HOT', ['ack' => self::D . ' 12:01:00']);
        $log = [];
        DB::listen(function ($q) use (&$log) {
            $log[] = [$q->connectionName, strtolower(strtok(ltrim($q->sql), ' '))];
        });
        $m = $this->metrics();
        $w = AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, '2026-12-21 06:00:00');
        $m->cohort($w);
        $m->oversight($w);
        $m->activity(AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::ACTIVITY, '2026-12-21 06:00:00'));
        $this->assertNotEmpty($log);
        $this->assertSame(['mysql'], array_values(array_unique(array_column($log, 0))), 'no Quinos connection');
        $this->assertSame(['select'], array_values(array_unique(array_column($log, 1))), 'read-only');
    }
}
