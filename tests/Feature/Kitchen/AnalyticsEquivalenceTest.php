<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use Illuminate\Support\Facades\DB;
use Tests\Support\AnalyticsEquivalence;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\TestCase;

/**
 * Phase 6C.1A, reconciliation: the optimised calculation against the frozen Phase 6C.1 calculation on a seeded, mixed
 * synthetic history (phase6c1a-implementation.md, section 9). Every scenario of the reconciliation list is generated
 * together, on several days, so they also meet each other inside one chunk: mixed station responsibilities (observer,
 * ignored, unassigned, acknowledgement-only), partial quantities, shared bills (additional sends), modifiers and
 * instructions, void-send lines, direct service, takeaway, returns, releases, withdrawals, supervisor corrections,
 * cancellations (line voids, bill voids), missing links and timestamps, sends observed late, sends without a send time,
 * events after asOf (late-arriving), cross-midnight work, transfers, removed sales lines, weak links, clock evidence and
 * recovery attempts. Compared for single days, a week-like span and the whole period; several as-of moments; every
 * station scope; chunk sizes 1, 3 and 500. Unexpected differences: zero.
 */
class AnalyticsEquivalenceTest extends TestCase
{
    use AnalyticsEquivalence;
    use KitchenAnalyticsFixture;

    private const DAYS = ['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'];

    private const ITEMS = [101 => 'Nasi Goreng', 102 => 'Mie Ayam', 103 => 'Sate Ayam', 104 => 'Soto', 201 => 'Es Teh', 202 => 'Kopi Susu',
        301 => 'Pisang Goreng', 302 => 'Extra Keju'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
        mt_srand(61001);   // seeded: the same history on every run
        $this->history();
    }

    private function r(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }

    private function at(string $base, int $seconds): string
    {
        return date('Y-m-d H:i:s', strtotime($base) + $seconds);
    }

    private function history(): void
    {
        $bill = 7000;
        foreach (self::DAYS as $d) {
            $this->clock('POS1', $d, -5, 20);                          // POS1 offset known within 25 s
            $this->clock('POS2', $d, -50, 40);                         // POS2 too wide: T1 clock_unverified
            $open = [];
            for ($i = 0; $i < 22; $i++) {
                // Mostly the evening, some just before midnight (work after midnight), a few in the small hours.
                $minute = match (true) { $i < 3 => mt_rand(0, 120), $i > 18 => 1420 + mt_rand(0, 19), default => mt_rand(600, 1380) };
                $sendAt = $this->at("{$d} 00:00:00", $minute * 60 + mt_rand(0, 59));
                if ($open !== [] && $this->r(25)) {
                    $b = $open[array_rand($open)];                      // an additional send on an open bill
                } else {
                    $b = ++$bill;
                    $this->bill($b, $sendAt, ['void' => $this->r(4), 'table' => 'T' . mt_rand(1, 9)]);
                    $open[] = $b;
                }
                $o = $this->send($b, $sendAt, [
                    'late' => $this->r(6), 'send_at' => $this->r(3) ? null : $sendAt,
                    'seen' => $this->r(3) ? $this->at($sendAt, 86400 * 9) : $this->at($sendAt, mt_rand(2, 40)),   // some first observed after every asOf
                ]);
                $this->order($o, $sendAt, $b);
            }
        }
        // A service record whose kitchen line is gone (activity: item unknown), and one exception and incident per day.
        $orphan = (int) DB::table('kitchen_service_lines')->insertGetId(['source_line_id' => 999999, 'source_order_id' => 999999, 'service_mode' => 'full',
            'service_basis' => 'configured_at_creation', 'created_at' => '2026-12-16 12:00:00', 'updated_at' => '2026-12-16 12:00:00']);
        DB::table('kitchen_service_events')->insert(['service_line_id' => $orphan, 'event' => 'collected', 'quantity' => 1.5, 'actor_staff_id' => 1, 'handler_staff_id' => 1,
            'handler_basis' => 'self_reported', 'source_order_id' => 999999, 'service_mode' => 'full', 'workflow_version' => 1, 'request_id' => 'orphan-1',
            'created_at' => '2026-12-16 12:00:00']);
        foreach (self::DAYS as $i => $d) {
            $this->exception($i % 2 ? 'TXN_EXPECTED_NOT_OBSERVED' : 'WF_ACK_OVERDUE', ['first' => "{$d} 13:00:00", 'subject_at' => "{$d} 12:59:00", 'bill' => 7001 + $i,
                'status' => $i % 3 ? 'resolved' : 'open', 'recurrence' => $i % 2]);
            $this->exception('INCIDENT_PAPER_TICKET_MISSING', ['origin' => 'manual', 'category' => 'paper_ticket_missing', 'reported_at' => "{$d} 14:00:00",
                'first' => "{$d} 14:00:00", 'subject_at' => "{$d} 14:00:00"]);
            $this->coverage('kitchen_orders', "{$d} 09:00:00", "{$d} 23:30:00", 'collector_stopped');
        }
    }

    private function order(int $o, string $sendAt, int $bill): void
    {
        $lines = mt_rand(1, 4);
        for ($j = 0; $j < $lines; $j++) {
            $item = array_rand(self::ITEMS);
            $qty = [0.5, 1, 1, 2, 2, 3][mt_rand(0, 5)];
            $opt = ['item' => $item, 'terminal' => $this->r(80) ? 'POS1' : ($this->r(50) ? 'POS2' : null)];
            if ($this->r(10)) {
                $opt['sold'] = max(0, $qty - 1);                          // partly voided at the sales line
            }
            if ($this->r(5)) {
                $opt['void'] = $qty;                                      // fully voided
            }
            if ($this->r(5)) {
                $opt['bill_now'] = $bill + 5000;                          // transferred (the bill at send keeps the send)
            }
            if ($this->r(3)) {
                $opt['presence'] = 'removed';
            }
            if ($this->r(8)) {
                $opt['confidence'] = $this->r(50) ? 'low' : 'medium';
            }
            if ($this->r(6)) {
                $opt = ['unlinked' => true];
            }
            $line = $this->line($o, self::ITEMS[$item], $qty, $opt);
            if ($this->r(15)) {
                $this->line($o, 'Extra Keju', 1, ['item' => 302, 'parent' => $line]);      // modifier line
            }
            if ($this->r(10) && ! isset($opt['unlinked'])) {
                $this->line($o, 'tidak pedas', 1, ['remark_of' => $line]);                 // instruction line
            }
            if ($this->r(5)) {
                $this->line($o, self::ITEMS[$item], -1, ['unlinked' => true]);             // the void send Quinos adds
            }
            $this->stations($line, $sendAt, $qty);
        }
        if ($this->r(8)) {
            $this->recoveryAttempt($o, 'HOT', $this->at($sendAt, 600), ['handed' => $this->r(60) ? $this->at($sendAt, 660) : null,
                'reported' => $this->r(40) ? $this->at($sendAt, 900) : null, 'unknown' => $this->r(10) ? $this->at($sendAt, 1200) : null]);
        }
    }

    private function stations(int $line, string $sendAt, float $qty): void
    {
        $codes = $this->r(70) ? ['HOT'] : ($this->r(50) ? ['HOT', 'BAR'] : ($this->r(50) ? ['BAR'] : ['PASTRY', 'NONE']));
        $ready = null;
        foreach ($codes as $code) {
            $t0 = mt_rand(5, 90);
            $o = [];
            $o['mode'] = $this->r(85) ? 'preparation' : ($this->r(50) ? 'acknowledgement' : null);
            $o['role'] = $this->r(85) ? 'requirement' : ($this->r(50) ? 'observer' : null);
            $o['service'] = $this->r(70) ? 'full' : ($this->r(40) ? 'direct' : ($this->r(60) ? 'takeaway' : null));
            $o['basis'] = $this->r(85) ? 'observed' : ($this->r(50) ? 'scheduled' : 'replayed');
            if ($this->r(4)) {
                $o['assignment'] = 'ignored';
            }
            if ($this->r(4)) {
                $o['eligible'] = null;
            }
            if ($this->r(90)) {
                $o['ack'] = $this->at($sendAt, $t0 + mt_rand(0, 400));
                if ($o['mode'] !== 'acknowledgement' && $this->r(85)) {
                    $o['prep'] = $this->r(30) ? $o['ack'] : $this->at($o['ack'], mt_rand(0, 300));
                    if ($this->r(85)) {
                        $o['ready'] = $this->at($o['prep'], mt_rand(60, 1500) * ($this->r(2) ? -1 : 1));   // a few negative intervals
                        $o['first'] = $this->r(30) ? $this->at($o['prep'], mt_rand(30, 600)) : $o['ready'];
                        $ready = max($ready ?? $o['ready'], $o['ready']);
                    }
                }
            }
            $wi = $this->work($line, $code, $o);
            if ($this->r(4)) {
                $this->workEvent($wi, $this->r(50) ? 'corrected' : 'reopened', $this->at($sendAt, 2000));
            }
        }
        $this->serve($line, $ready ?? $this->at($sendAt, 900), $qty);
    }

    private function serve(int $line, string $readyAt, float $qty): void
    {
        if ($this->r(15)) {
            return;   // never reached the pass
        }
        $mode = $this->r(65) ? 'full' : ($this->r(40) ? 'direct' : 'takeaway');
        $t = $readyAt;
        $step = fn () => $t = $this->at($t, mt_rand(20, 400));
        $ev = [];
        if ($mode === 'direct') {
            $ev[] = ['served_direct', $qty, $step()];
        } elseif ($mode === 'takeaway') {
            $ev[] = ['collected', $qty, $step(), 'selected_on_shared_screen'];
            $ev[] = ['handed_over', $this->r(80) ? $qty : max(0.5, $qty - 0.5), $step()];
        } else {
            $first = $qty >= 2 && $this->r(40) ? $qty - 1 : $qty;
            $ev[] = ['collected', $first, $step(), 'self_reported'];
            if ($first < $qty) {
                $ev[] = ['collected', $qty - $first, $step(), 'selected_on_shared_screen'];
            }
            if ($this->r(10)) {
                $ev[] = ['returned', 0.5, $step()];
                $ev[] = $this->r(50) ? ['return_released', 0.5, $step()] : ['return_withdrawn', 0.5, $step()];
            }
            if ($this->r(85)) {
                $ev[] = ['served', $this->r(85) ? $qty - ($ev[array_key_last($ev)][0] === 'return_withdrawn' || $ev[array_key_last($ev)][0] === 'return_released' ? 0.5 : 0) : 0.5, $step()];
            }
            if ($this->r(4)) {
                $ev[] = ['corrected', null, $step(), 'self_reported', ['after' => ['served' => 0, 'collected' => $qty]]];
            }
            if ($this->r(5)) {
                // Late-arriving evidence: an event long after the send (after some of the as-of moments below).
                $ev[] = ['served', 0.5, $this->at($t, 86400 * 2)];
            }
        }
        $this->service($line, $mode, $ev);
    }

    public function test_the_optimised_calculation_equals_the_reference_on_a_mixed_history(): void
    {
        $windows = [['2026-12-15', '2026-12-15'], ['2026-12-19', '2026-12-19'], ['2026-12-14', '2026-12-17'], ['2026-12-14', '2026-12-19']];
        $asOfs = ['2026-12-16 21:30:00', '2026-12-20 06:00:00', '2027-01-15 00:00:00'];
        $compared = 0;
        foreach ($windows as [$a, $b]) {
            foreach ($asOfs as $asOf) {
                $w = AnalyticsWindow::days($a, $b, AnalyticsWindow::COHORT, $asOf);
                foreach ([1, 3, 500] as $chunk) {
                    $this->assertSameAsReference($w, [], null, $chunk, "{$a}..{$b} as of {$asOf}, chunk {$chunk}");
                    $compared++;
                }
                foreach ([[$this->stations['HOT']], [$this->stations['BAR'], $this->stations['PASTRY']], [$this->stations['HOT'], $this->stations['BAR'], $this->stations['PASTRY']]] as $scope) {
                    $this->assertSameAsReference($w, ['scope' => $scope], null, 3, "{$a}..{$b} as of {$asOf}, scope " . implode(',', $scope));
                    $compared++;
                }
                $this->assertSameAsReference($w, ['ack_threshold_seconds' => 120, 'clock_tolerance_seconds' => 100], null, 3, 'other parameters');
                $compared++;
                $this->assertWindowFiguresSameAsReference(AnalyticsWindow::days($a, $b, AnalyticsWindow::ACTIVITY, $asOf), "{$a}..{$b} as of {$asOf}");
            }
        }
        $this->assertSame(84, $compared);

        // The history really exercises the scenarios (not an empty comparison).
        $r = (new KitchenMetrics(new AnalyticsDataset()))->cohort(AnalyticsWindow::days('2026-12-14', '2026-12-19', AnalyticsWindow::COHORT, '2027-01-15 00:00:00'));
        $v = $r['volume'];
        $this->assertGreaterThan(100, $v['V2_sends']);
        $this->assertGreaterThan(0, $v['V2a_sends_observed_late']);
        $this->assertGreaterThan(0, $v['V2b_sends_without_send_time']);
        $this->assertGreaterThan(0, $v['V3b_follower_lines']);
        $this->assertGreaterThan(0, $v['V3c_void_send_lines']);
        $this->assertGreaterThan(0, $v['V4_station_work_items']['excluded']['observer']);
        $this->assertGreaterThan(0, $v['V4_station_work_items']['excluded']['ignored']);
        foreach (['full', 'direct', 'takeaway', 'not_recorded'] as $mode) {
            $this->assertGreaterThan(0, $v['V9_service_modes'][$mode], $mode);
        }
        $this->assertGreaterThan(0, $r['quality']['Q5_cancellation']['numerator']);
        $this->assertGreaterThan(0, $r['quality']['Q7_recovery_requests']['numerator']);
        $this->assertGreaterThan(0, $r['time']['T1']['n']);
        $this->assertGreaterThan(0, $r['time']['T10']['n']);
        $this->assertGreaterThan(0, $r['time']['T11']['n']);
        $this->assertArrayHasKey('corrected', $r['time']['T5']['excluded_by_reason']);
        $this->assertArrayHasKey('negative_interval', $r['time']['T5']['excluded_by_reason']);
        $this->assertArrayHasKey('clock_unverified', $r['time']['T1']['excluded_by_reason']);
        $act = (new KitchenMetrics(new AnalyticsDataset()))->activity(AnalyticsWindow::days('2026-12-14', '2026-12-19', AnalyticsWindow::ACTIVITY, '2027-01-15 00:00:00'));
        $this->assertSame(1.5, $act['A6_service_quantity']['unknown']['collected']);
        $this->assertNotEmpty(array_filter(array_keys($act['A6_service_quantity']), fn ($k) => str_starts_with($k, 'text:')), 'unlinked lines are keyed by text');
    }
}
