<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.4B (Part D): kitchen records arriving late for everyone. The Christmas Day replay with a 7-minute writer stall
 * raised 77 temporary missing-record alerts. A shared delay now holds missing records for verification (one system
 * finding instead of one alert per item), for the measured delay and never longer than grace + escalation, so a genuine
 * send failure is still raised within a bounded time.
 *
 * Timeline (one minute per collector cycle, a check every 5 minutes as scheduled): 5 bills sent normally, 20 bills whose
 * kitchen records are written $delay seconds late (later records queue behind them, as a stalled writer that then
 * flushes), then 15 bills sent normally while traffic continues. In the "some never arrive" variant every fifth delayed
 * bill gets no kitchen record at all.
 */
class KitchenStreamDelayTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const GRACE = 300;
    private const ESCALATION = 900;
    private const CHECK_EVERY = 300;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
    }

    public static function delays(): array
    {
        $out = [];
        foreach ([0, 30, 120, 300, 420, 600, 900, 1800, 3600] as $d) {
            $out["$d s, all arrive"] = [$d, false];
            $out["$d s, some never arrive"] = [$d, true];
        }

        return $out;
    }

    #[DataProvider('delays')]
    public function test_shared_kitchen_delay_waits_for_verification_and_never_hides_a_missing_record(int $delay, bool $someNever): void
    {
        $m = $this->timeline($delay, $someNever);
        if (($out = getenv('KITCHEN_DELAY_MATRIX_OUT')) !== false && $out !== '') {
            file_put_contents($out, json_encode(['delay' => $delay, 'some_never' => $someNever] + array_diff_key($m, ['status' => 1, 'never' => 1])) . "\n", FILE_APPEND);
        }

        // A genuine missing record is raised, within grace + the capped delay (+ one check interval and one cycle).
        foreach ($m['never'] as $line => $created) {
            $raised = $m['raised'][$line] ?? null;
            $this->assertNotNull($raised, "missing record of line $line is raised");
            $bound = self::GRACE + min($delay >= 60 ? $delay : 0, self::ESCALATION) + self::CHECK_EVERY + 2 * 60;
            $this->assertLessThanOrEqual($bound, $raised - $created, "line $line raised within the bounded verification time");
        }
        // Records that do arrive within the escalation limit never produce an individual alert.
        if ($delay <= self::ESCALATION) {
            $this->assertSame([], $m['false_alert_lines'], 'no confirmed-looking alert while the evidence is incomplete');
        }
        // Everything that arrived is cleared; supervisor-free alerts of arrived records end auto-cleared.
        foreach ($m['false_alert_lines'] as $line) {
            $this->assertSame('auto_cleared', $m['status'][$line], "the transient alert of line $line cleared when its record arrived");
        }
        // One system finding for the shared delay, never one per item, and it ends when the delay ends.
        if ($delay > self::GRACE) {
            $this->assertGreaterThanOrEqual(1, $m['system_findings']);
            $this->assertLessThanOrEqual(2, $m['system_findings'], 'one finding per delay episode');
            $this->assertGreaterThan(0, $m['max_waiting']);
        }
        $this->assertSame(0, ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->whereNull('condition_cleared_at')->count(), 'the system finding cleared');
        $this->assertSame(count($m['never']), $m['open_missing'], 'at the end only the genuinely missing records are open');

    }

    public function test_normal_traffic_does_not_hold_an_individual_missing_record(): void
    {
        $m = $this->timeline(0, true, true);
        $this->assertSame(0, $m['max_waiting'], 'kitchen records keep arriving for other orders: nothing is held');
        foreach ($m['never'] as $line => $created) {
            $this->assertLessThanOrEqual(self::GRACE + self::CHECK_EVERY + 2 * 60, $m['raised'][$line] - $created);
        }
    }

    public function test_a_finding_being_worked_is_not_changed_by_a_later_delay(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        foreach (range(1, 7) as $i) {
            $this->collect(60);
        }
        $this->check();
        $ex = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole();
        $ex->forceFill(['status' => 'investigating'])->save();
        // a shared delay starts: orders on two more bills, no kitchen record at all
        $this->bill(5002);
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->bill(5003);
        $this->salesLine(9003, 5003, 102, 'Es Teh');
        foreach (range(1, 4) as $i) {
            $this->collect(60);
        }
        $this->check();
        $this->assertSame('investigating', $ex->refresh()->status, 'the supervisor-managed finding keeps its status');
        $this->assertNull($ex->condition_cleared_at);
    }

    public function test_the_manager_sees_one_warning_and_each_bill_shows_its_lines_awaiting_verification(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect(60);
        // kitchen records stop arriving for everyone; orders keep coming on two bills
        $this->tick(70);
        $this->bill(5002);
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->bill(5003);
        $this->salesLine(9003, 5003, 102, 'Es Teh');
        foreach (range(1, 6) as $i) {
            $this->collect(60);
        }
        $this->check();

        $this->assertSame(0, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count(), 'held, not raised');
        $sys = ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->sole();
        $user = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');

        $html = $this->actingAsStaff($user)->get(route('kitchen.exceptions.show', $sys))->assertOk()->getContent();
        $this->assertStringContainsString('Awaiting verification', $html);
        $this->assertStringContainsString('Raised if still missing at', $html);
        $this->assertStringContainsString(route('kitchen.investigation.show', 5002), $html);
        $this->assertStringContainsString('A late kitchen record is not a missing one', $html);

        $html = $this->actingAsStaff($user)->get(route('kitchen.investigation.show', 5002))->assertOk()->getContent();
        $this->assertStringContainsString('data-fact="pending"', $html);
        $this->assertStringContainsString('1 item line awaiting a kitchen record', $html);
        $this->assertStringContainsString('data-summary-state="not_assessable"', $html);
        $this->assertStringNotContainsString('data-fact="missing_expected"', $html);
    }

    public function test_one_delay_with_a_pause_between_two_waves_of_orders_is_one_warning(): void
    {
        // Regression (Phase 6E.4B Part F): in the 25 Dec replay one 7-minute stall gave two warnings, 12:10 to 12:50 and
        // 12:55 to 13:10, because nothing was held for one check between two waves of orders while records were still late.
        $m = $this->timeline(420, true, false, 12, 600);

        $this->assertSame(1, $m['system_findings'], 'one warning for one delay, held through the pause');
        $this->assertSame([], $m['false_alert_lines'], 'no per-item alert');
        $this->assertSame($m['genuine_total'], $m['genuine_detected'], 'every genuinely missing record is raised');
        $this->assertSame(0, ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->whereNull('condition_cleared_at')->count(), 'it ends when the delay ends');
    }

    public function test_lines_read_by_catch_up_after_an_outage_are_never_held_as_a_stream_delay(): void
    {
        // Regression (Phase 6E.4B Part F): the 23-25 Dec catch-up read the sales backlog after the kitchen backlog, which
        // looked like kitchen silence, and the genuine missing records of 186154, 186259 and 186326 were held.
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect(60);
        $this->tick(3600);   // the collector is stopped for an hour; Quinos keeps working
        $this->bill(5002);
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->bill(5003);
        $this->salesLine(9003, 5003, 102, 'Es Teh');
        $this->tick(1200);   // older than the catch-up tolerance (900 s) when the collector resumes
        foreach (range(1, 7) as $i) {
            $this->collect(60);
        }
        $this->assertTrue((bool) SalesLineSnapshot::query()->where('quinos_sales_line_id', 9002)->value('observed_late'), 'read by catch-up');
        $this->check();

        $this->assertSame(0, ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->count(), 'catch-up is not a live delay');
        $this->assertSame([5002, 5003], ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->orderBy('quinos_sales_id')->pluck('quinos_sales_id')->map(fn ($v) => (int) $v)->all());
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    /** @return array<string, mixed> measurements of one timeline */
    private function timeline(int $delay, bool $someNever, bool $noDelayedPhase = false, int $pauseAfter = 0, int $pauseSeconds = 0): array
    {
        $t0 = Carbon::now()->getTimestamp();
        $plan = [];
        $queue = 0;
        for ($i = 1; $i <= 40; $i++) {
            $created = $t0 + 60 * $i + ($pauseAfter > 0 && $i > $pauseAfter ? $pauseSeconds : 0);
            $delayed = ! $noDelayedPhase && $i > 5 && $i <= 25;
            $never = $someNever && $i > 5 && $i <= 25 && $i % 5 === 0;
            $vis = null;
            if (! $never) {
                $vis = max($queue, $created + 2 + ($delayed ? $delay : 0));
                $queue = $vis;
            }
            $plan[$i] = ['bill' => 6000 + $i, 'line' => 90000 + $i, 'created' => $created, 'vis' => $vis, 'never' => $never, 'sold' => false, 'sent' => false];
        }
        $end = $t0 + 60 * 40 + $pauseSeconds + max($delay, 0) + 2400;
        $raisedAt = [];
        $maxWaiting = 0;
        $nextCheck = $t0 + self::CHECK_EVERY;
        for ($now = $t0 + 60; $now <= $end; $now += 60) {
            $this->tick(60);
            foreach ($plan as $i => &$p) {
                if (! $p['sold'] && $p['created'] <= $now) {
                    $at = date('Y-m-d H:i:s', $p['created']);
                    $this->bill($p['bill'], 'HALL ' . $i, ['created' => $at]);
                    $this->salesLine($p['line'], $p['bill'], $i % 2 ? 101 : 102, $i % 2 ? 'Nasi Goreng' : 'Es Teh', 1, ['created' => $at]);
                    $p['sold'] = true;
                }
                if (! $p['sent'] && $p['vis'] !== null && $p['vis'] <= $now) {
                    $at = date('Y-m-d H:i:s', $p['created'] + 2);
                    $st = $i % 2 ? 'KITCHEN' : 'BAR';
                    $this->kitchenOrder(3000 + $i, $p['bill'], $st, ['created' => $at, 'tableName' => 'HALL ' . $i]);
                    $this->kitchenLine(4000 + $i, 3000 + $i, $i % 2 ? 'Nasi Goreng' : 'Es Teh', 1, $st, ['created' => $at]);
                    $p['sent'] = true;
                }
            }
            unset($p);
            $this->collect(0);
            if ($now >= $nextCheck) {
                $r = $this->check();
                $maxWaiting = max($maxWaiting, (int) ($r['skipped']['kitchen_stream_delayed'] ?? 0));
                $nextCheck += self::CHECK_EVERY;
            }
            $this->recordRaised($raisedAt, $now);
        }

        $byLine = SalesLineSnapshot::query()->pluck('id', 'quinos_sales_line_id');
        $missing = ExceptionCase::query()->whereIn('code', ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED'])
            ->with('subjects')->get();
        $status = [];
        foreach ($missing as $ex) {
            $snap = $ex->subjects->firstWhere('subject_type', 'sales_line')?->subject_id;
            $line = $byLine->search($snap);
            if ($line !== false) {
                $status[(int) $line] = $ex->status;
            }
        }
        $never = [];
        foreach ($plan as $p) {
            if ($p['never']) {
                $never[$p['line']] = $p['created'];
            }
        }
        $false = array_values(array_diff(array_keys($status), array_keys($never)));
        sort($false);
        $latency = [];
        foreach ($never as $line => $created) {
            if (isset($raisedAt[$line])) {
                $latency[] = $raisedAt[$line] - $created;
            }
        }

        return ['raised' => $raisedAt, 'never' => $never, 'status' => $status, 'false_alert_lines' => $false,
            'false_alerts' => count($false), 'max_waiting' => $maxWaiting,
            'system_findings' => ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->count(),
            'cleared' => ExceptionCase::query()->where('status', 'auto_cleared')->whereIn('code', ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_GROUP_SHORT'])->count(),
            'genuine_detected' => count(array_intersect_key($raisedAt, $never)), 'genuine_total' => count($never),
            'detection_latency_max_s' => $latency === [] ? null : max($latency), 'detection_latency_min_s' => $latency === [] ? null : min($latency),
            'open_missing' => ExceptionCase::query()->whereIn('code', ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED'])->where('status', 'open')->count()];
    }

    /** @param array<int, int> $raisedAt Quinos line id => first time a missing-record exception existed for it */
    private function recordRaised(array &$raisedAt, int $now): void
    {
        $ids = ExceptionCase::query()->whereIn('code', ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED'])
            ->with('subjects')->get()->map(fn ($ex) => $ex->subjects->firstWhere('subject_type', 'sales_line')?->subject_id)->filter();
        foreach (SalesLineSnapshot::query()->whereIn('id', $ids)->pluck('quinos_sales_line_id') as $line) {
            $raisedAt[(int) $line] ??= $now;
        }
    }
}
