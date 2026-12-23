<?php

namespace Tests\Support\AnalyticsReference;

use App\Services\Kitchen\Analytics\AnalyticsWindow;

use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Monitor\Quantity;
use Illuminate\Support\Carbon;

/**
 * FROZEN REFERENCE: the Phase 6C.1 implementation, kept unchanged so the optimised calculation can be compared with it
 * metric by metric (phase6c1a-implementation.md, reconciliation). Never edit except to keep it running.
 *
 * The kitchen analytics calculations (analytics-metric-dictionary.md). Read-only, application database only, never
 * Quinos; no cache, no write, no lock. Every figure carries the metric id of the dictionary (V = volume, T = time,
 * Q = quality, A = activity) so a report cell can always be traced to its definition.
 *
 * cohort()   the sends of the window (by Quinos send time) and everything that happened to them up to asOf;
 * activity() what happened inside the window by each event's own timestamp, whichever day the order was sent.
 * The two are never combined in one figure.
 *
 * Rules that hold everywhere:
 *  - transaction counts (bills, sends, lines, work items) and quantities are separate figures;
 *  - quantities are added up per item (item_key) only: Quinos records no unit with a kitchen line, so a total across
 *    items would add portions to kilograms; a cross-item quantity total is never produced;
 *  - a multi-station item is ONE customer-facing line with ONE customer quantity; each station's requirement is a
 *    separate station figure and is never added to the customer quantity;
 *  - durations use one clock: portal timestamps with portal timestamps; a Quinos (terminal) time is compared with a
 *    portal time only when that terminal's clock offset on that day is known within the tolerance (T1);
 *  - no zero is ever substituted for a missing time; exclusions are counted by reason (DurationStats).
 */
final class KitchenMetrics
{
    public function __construct(private readonly AnalyticsDataset $data)
    {
    }

    /**
     * @param array{scope?: list<int>|null, ack_threshold_seconds?: int, clock_tolerance_seconds?: int} $opt
     * @return array<string, mixed>
     */
    public function cohort(AnalyticsWindow $w, array $opt = []): array
    {
        $scope = $opt['scope'] ?? null;
        $ackThreshold = (int) ($opt['ack_threshold_seconds'] ?? config('kitchen.monitor.ack.overdue_seconds', 300));
        $tolerance = (int) ($opt['clock_tolerance_seconds'] ?? 60);
        $asOf = $w->asOfTimestamp();
        $clocks = $this->clocks($w);

        $bills = [];
        $sends = 0;
        $sendsLate = 0;
        $items = 0;
        $followers = 0;
        $voidLines = 0;
        $mismatch = 0;
        $partial = 0;
        $customer = [];
        $stationPrep = [];
        $stationCounts = [];
        $status = [];
        $excludedReqs = ['ignored' => 0, 'observer' => 0];
        $service = [];
        $modes = ['full' => 0, 'direct' => 0, 'takeaway' => 0, 'not_recorded' => 0];
        $breaks = 0;
        $negative = 0;
        $bases = [];
        $t = array_fill_keys(['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'], null);
        foreach ($t as $k => $_) {
            $t[$k] = ['samples' => [], 'excluded' => [], 'outstanding' => 0, 'by_station' => []];
        }
        $q = ['ack_ok' => 0, 'ack_late' => 0, 'ack_overdue_open' => 0, 'prep_ready' => 0, 'prep_all' => 0, 'coll_done' => 0, 'coll_all' => 0,
            'serve_done' => 0, 'serve_all' => 0, 'lines_cancelled' => 0, 'lines_partly' => 0, 'lines_all' => 0, 'high' => 0, 'linked' => 0,
            'rec_attempts' => 0, 'rec_handed' => 0, 'rec_reported' => 0, 'rec_unknown' => 0];

        foreach ($this->data->cohort($w, $scope) as $chunk) {
            $mismatch += $chunk['counter_mismatches'];
            $followers += (int) $chunk['followers'];
            $voidLines += (int) $chunk['void_lines'];
            $bySend = [];
            foreach ($chunk['items'] as $f) {
                $bySend[$f['order_id']][] = $f;
            }
            foreach ($chunk['sends'] as $s) {
                $sends++;
                $bills[$s['bill']] = true;
                $sendsLate += $s['observed_late'] ? 1 : 0;
                $this->sendLatency($t['T1'], $s, $bySend[$s['id']] ?? [], $clocks, $tolerance, $w);
            }
            foreach ($this->recovery(array_column($chunk['sends'], 'id'), $w) as $k => $v) {
                $q[$k] += $v;
            }

            foreach ($chunk['items'] as $f) {
                $items++;
                $partial += $f['visibility'] === 'partial' ? 1 : 0;
                $active = $f['active'];
                $live = Quantity::milli($active) > 0;
                $key = $f['item_key'];
                if ($f['visibility'] === 'full') {
                    $customer[$key] ??= ['label' => $f['description'], 'linked' => $f['linked'], 'lines' => 0, 'sent' => 0.0, 'active' => 0.0, 'cancelled' => 0.0];
                    $c = &$customer[$key];
                    $c['lines']++;
                    $c['sent'] = Quantity::add($c['sent'], $f['sent']);
                    $c['active'] = Quantity::add($c['active'], $active);
                    $c['cancelled'] = Quantity::add($c['cancelled'], $f['cancelled']);
                    unset($c);
                    $q['lines_all'] += Quantity::milli($f['sent']) > 0 ? 1 : 0;
                    $q['lines_cancelled'] += Quantity::milli($f['sent']) > 0 && ! $live ? 1 : 0;
                    $q['lines_partly'] += $live && Quantity::milli($f['cancelled']) > 0 ? 1 : 0;
                    $q['linked'] += $f['linked'] ? 1 : 0;
                    $q['high'] += $f['confidence'] === 'high' ? 1 : 0;
                }

                // ── Station requirements ──
                $counted = [];
                foreach ($f['requirements'] as $r) {
                    if (! $r['counted']) {
                        $excludedReqs[$r['excluded']] += $r['visible'] ? 1 : 0;
                        continue;
                    }
                    $counted[] = $r;
                    if (! $r['visible']) {
                        continue;
                    }
                    $sk = $r['station_key'];
                    $stationCounts[$sk] = ($stationCounts[$sk] ?? 0) + 1;
                    $st = $live ? $r['status'] : 'cancelled';
                    $status[$sk][$st] = ($status[$sk][$st] ?? 0) + 1;
                    if ($live && $sk > 0) {
                        $stationPrep[$sk][$key] = Quantity::add($stationPrep[$sk][$key] ?? 0.0, $active);
                    }
                    if ($live) {
                        $this->requirementTimes($t, $q, $r, $sk, $asOf, $ackThreshold);
                    }
                }

                // ── Item level (only when every station of the item is visible) ──
                if ($f['visibility'] !== 'full') {
                    foreach (['T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'] as $k) {
                        $t[$k]['excluded']['outside_scope'] = ($t[$k]['excluded']['outside_scope'] ?? 0) + 1;
                    }
                    continue;
                }
                $mode = $f['service_mode'] ?? 'not_recorded';
                $modes[$mode] = ($modes[$mode] ?? 0) + 1;
                $svc = $f['service'];
                $cnt = $svc['counters'] ?? ['collected' => 0.0, 'served' => 0.0, 'direct' => 0.0, 'returned' => 0.0, 'released' => 0.0, 'withdrawn' => 0.0];
                $left = Quantity::add(Quantity::sub($cnt['collected'], $cnt['released']), $cnt['direct']);
                $servedTotal = Quantity::add($cnt['served'], $cnt['direct']);
                $inHand = Quantity::sub(Quantity::sub($cnt['collected'], $cnt['served']), $cnt['returned']);
                $pending = Quantity::sub(Quantity::sub($cnt['returned'], $cnt['released']), $cnt['withdrawn']);
                $notLeft = Quantity::milli($active) > Quantity::milli($left) ? Quantity::sub($active, $left) : 0.0;
                $excess = Quantity::milli($left) > Quantity::milli($active) ? Quantity::sub($left, $active) : 0.0;
                $negative += Quantity::milli($inHand) < 0 || Quantity::milli($pending) < 0 ? 1 : 0;
                // Stage identity (analytics-reconciliation.md, R1): every sent portion is in exactly one place.
                $rhs = Quantity::milli($f['cancelled']) + Quantity::milli($notLeft) + Quantity::milli($servedTotal) + Quantity::milli($inHand)
                    + Quantity::milli($pending) + Quantity::milli($cnt['withdrawn']) - Quantity::milli($excess);
                $breaks += $rhs === Quantity::milli($f['sent']) ? 0 : 1;

                $sv = &$service[$key];
                $sv ??= ['collected' => 0.0, 'returned' => 0.0, 'released' => 0.0, 'withdrawn' => 0.0, 'served' => 0.0, 'handed_over' => 0.0, 'direct' => 0.0,
                    'served_total' => 0.0, 'in_hand' => 0.0, 'return_pending' => 0.0, 'not_left' => 0.0, 'excess_left' => 0.0, 'outstanding' => 0.0];
                foreach (['collected', 'returned', 'released', 'withdrawn', 'direct'] as $k) {
                    $sv[$k] = Quantity::add($sv[$k], $cnt[$k]);
                }
                $handed = (float) ($svc['handed_over'] ?? 0.0);
                $sv['handed_over'] = Quantity::add($sv['handed_over'], $handed);
                $sv['served'] = Quantity::add($sv['served'], Quantity::sub($cnt['served'], $handed));
                $sv['served_total'] = Quantity::add($sv['served_total'], $servedTotal);
                $sv['in_hand'] = Quantity::add($sv['in_hand'], $inHand);
                $sv['return_pending'] = Quantity::add($sv['return_pending'], $pending);
                $sv['not_left'] = Quantity::add($sv['not_left'], $notLeft);
                $sv['excess_left'] = Quantity::add($sv['excess_left'], $excess);
                // Still to be served from this line: the active quantity less what was served and what was withdrawn for good.
                $owed = Quantity::sub(Quantity::sub($active, $servedTotal), $cnt['withdrawn']);
                $sv['outstanding'] = Quantity::add($sv['outstanding'], Quantity::milli($owed) > 0 ? $owed : 0.0);
                unset($sv);
                foreach ($svc['handler_basis'] ?? [] as $b => $n) {
                    $bases[$b] = ($bases[$b] ?? 0) + $n;
                }

                if ($live && in_array($mode, ['full', 'takeaway'], true)) {
                    $q['coll_all']++;
                    $q['coll_done'] += Quantity::cmp($left, $active) >= 0 ? 1 : 0;
                }
                if ($live && $mode !== 'not_recorded') {
                    $q['serve_all']++;
                    $q['serve_done'] += Quantity::cmp($servedTotal, $active) >= 0 ? 1 : 0;
                }
                if ($live) {
                    $this->itemTimes($t, $f, $counted, $mode, $asOf);
                }
            }
        }

        $stats = [];
        foreach ($t as $k => $m) {
            $stats[$k] = DurationStats::of($m['samples'], $m['excluded'], $m['outstanding']);
            if ($m['by_station'] !== []) {
                ksort($m['by_station']);
                $stats[$k]['by_station'] = array_map(fn ($s) => DurationStats::of($s['samples'], $s['excluded'] ?? [], $s['outstanding'] ?? 0), $m['by_station']);
            }
        }
        ksort($customer);
        ksort($service);
        ksort($bases);
        ksort($stationCounts);
        ksort($status);
        $rate = static fn (int $num, int $den) => ['numerator' => $num, 'denominator' => $den, 'rate' => $den > 0 ? round($num / $den, 4) : null];

        return [
            'window' => $w->describe() + ['scope' => $scope],
            'volume' => [
                'V1_bills' => count($bills),
                'V2_sends' => $sends,
                'V2a_sends_observed_late' => $sendsLate,
                'V2b_sends_without_send_time' => $scope === null ? $this->data->undatedSends($w) : null,
                'V3_order_lines' => $items,
                'V3a_order_lines_partly_visible' => $partial,
                'V3b_follower_lines' => $scope === null ? $followers : null,
                'V3c_void_send_lines' => $scope === null ? $voidLines : null,
                'V4_station_work_items' => ['by_station' => $stationCounts, 'excluded' => $excludedReqs],
                'V5_customer_quantity' => $customer,
                'V6_station_preparation_quantity' => $this->sortNested($stationPrep),
                'V7_station_status' => $status,
                'V8_service_quantity' => $service,
                'V9_service_modes' => $modes,
            ],
            'time' => $stats,
            'quality' => [
                'Q1_ack_compliance' => $rate($q['ack_ok'], $q['ack_ok'] + $q['ack_late'] + $q['ack_overdue_open']) + ['threshold_seconds' => $ackThreshold,
                    'threshold_basis' => 'report parameter (not the threshold in force when the work was done)', 'late' => $q['ack_late'], 'overdue_open' => $q['ack_overdue_open']],
                'Q2_preparation_completion' => $rate($q['prep_ready'], $q['prep_all']),
                'Q3_collection_completion' => $rate($q['coll_done'], $q['coll_all']),
                'Q4_serving_completion' => $rate($q['serve_done'], $q['serve_all']),
                'Q5_cancellation' => $rate($q['lines_cancelled'], $q['lines_all']) + ['partly_cancelled_lines' => $q['lines_partly']],
                'Q7_recovery_requests' => $rate($q['rec_attempts'], $sends) + ['handed_off' => $q['rec_handed'], 'outcome_unknown' => $q['rec_unknown']],
                'Q8_recovery_receipt_reported' => $rate($q['rec_reported'], $q['rec_handed']) + ['evidence' => 'staff statement (not printer confirmation)'],
                'Q11_high_confidence_matching' => $rate($q['high'], $items - $partial) + ['linked' => $q['linked']],
                'Q13_handler_attribution_basis' => $bases,
            ],
            'checks' => [
                'R1_stage_identity_breaks' => $breaks,
                'R2_inconsistent_service_counters' => $negative,
                'R3_service_counter_replay_mismatches' => $mismatch,
            ],
        ];
    }

    /**
     * Window-based quality figures that are not about a send cohort (exceptions, incidents, coverage).
     *
     * @return array<string, mixed>
     */
    public function oversight(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->fromString();
        $to = $w->toString();
        $asOf = $w->asOfString();
        $live = fn () => $db->table('kitchen_exceptions')->whereNull('merged_into_id')->where('created_at', '<=', $asOf);

        $missingBills = (clone $live())->whereIn('code', Coordination::MISSING_RECORD_CODES)->whereNotIn('status', ['rejected', 'auto_cleared'])
            ->where('subject_at', '>=', $from)->where('subject_at', '<', $to)->whereNotNull('quinos_sales_id')->distinct()->count('quinos_sales_id');
        $billsSeen = $db->table('kitchen_bill_snapshots')->where('source_opened_at', '>=', $from)->where('source_opened_at', '<', $to)
            ->where('first_seen_at', '<=', $asOf)->count();
        $reported = (clone $live())->where('origin', 'manual')->where('reported_at', '>=', $from)->where('reported_at', '<', $to)
            ->selectRaw('incident_category, COUNT(*) AS n')->groupBy('incident_category')->pluck('n', 'incident_category')->map(fn ($n) => (int) $n)->all();
        ksort($reported);
        $first = (clone $live())->where('first_observed_at', '>=', $from)->where('first_observed_at', '<', $to);
        $total = (clone $first)->count();
        $recurred = (clone $first)->where('recurrence_count', '>', 0)->count();
        $open = (clone $live())->whereIn('status', ['open', 'investigating'])->where('subject_at', '>=', $from)->where('subject_at', '<', $to);
        $oldest = (clone $open)->min('first_observed_at');

        return [
            'window' => $w->describe(),
            'Q6_missing_kitchen_records' => ['numerator' => $missingBills, 'denominator' => $billsSeen, 'rate' => $billsSeen > 0 ? round($missingBills / $billsSeen, 4) : null,
                'evidence' => 'system-detected (integrity check), bills opened in the window', 'codes' => Coordination::MISSING_RECORD_CODES],
            'Q6b_staff_reported_incidents' => ['by_category' => $reported, 'evidence' => 'staff statement, never combined with Q6'],
            'Q9_exception_recurrence' => ['numerator' => $recurred, 'denominator' => $total, 'rate' => $total > 0 ? round($recurred / $total, 4) : null],
            'Q10_monitoring_coverage' => $this->coverage($w),
            'Q12_unresolved_investigations' => ['open' => (clone $open)->count(), 'oldest_first_observed_at' => $oldest === null ? null : substr((string) $oldest, 0, 19),
                'status_basis' => 'current status (exceptions keep no status history by time)'],
        ];
    }

    /**
     * Activity in the window by each event's own timestamp.
     *
     * @return array<string, mixed>
     */
    public function activity(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->fromString();
        $to = min($w->toString(), date('Y-m-d H:i:s', $w->asOfTimestamp() + 1));
        $count = function (string $column) use ($db, $from, $to) {
            $rows = $db->table('kitchen_work_items')->where($column, '>=', $from)->where($column, '<', $to)->where('assignment', '!=', 'ignored')
                ->selectRaw('station_key, COUNT(*) AS n')->groupBy('station_key')->pluck('n', 'station_key')->map(fn ($n) => (int) $n)->all();
            ksort($rows);

            return $rows;
        };
        $events = $db->table('kitchen_service_events')->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->whereIn('event', ['collected', 'served', 'handed_over', 'served_direct', 'returned', 'return_released', 'return_withdrawn'])
            ->selectRaw('service_line_id, event, SUM(quantity) AS q, COUNT(*) AS n')->groupBy('service_line_id', 'event')->get();
        $keys = $this->itemKeys($events->pluck('service_line_id')->unique()->values()->all());
        $byItem = [];
        $byEvent = [];
        foreach ($events as $e) {
            $k = $keys[(int) $e->service_line_id] ?? 'unknown';
            $byItem[$k][$e->event] = Quantity::add($byItem[$k][$e->event] ?? 0.0, (float) $e->q);
            $byEvent[$e->event] = ($byEvent[$e->event] ?? 0) + (int) $e->n;
        }
        ksort($byItem);
        ksort($byEvent);
        $attempts = $db->table('kitchen_recovery_attempts')->where('requested_at', '>=', $from)->where('requested_at', '<', $to)->count();

        return [
            'window' => $w->describe(),
            'A1_acknowledgements' => $count('acknowledged_at'),
            'A2_preparation_starts' => $count('prep_started_at'),
            'A3_first_readiness' => $count('first_ready_at'),
            'A4_full_readiness' => $count('ready_at'),
            'A5_service_events' => $byEvent,
            'A6_service_quantity' => $byItem,
            'A7_recovery_attempts' => $attempts,
        ];
    }

    // ── Durations ────────────────────────────────────────────────────────────────────────────────

    /** T1: send → first observation. Terminal (Quinos) time against portal time: valid only with a known clock offset. */
    private function sendLatency(array &$m, array $s, array $facts, array $clocks, int $tolerance, AnalyticsWindow $w): void
    {
        if ($s['send_at'] === null || $s['first_seen_at'] === null) {
            $m['excluded']['missing_timestamp'] = ($m['excluded']['missing_timestamp'] ?? 0) + 1;

            return;
        }
        if ($s['observed_late']) {
            $m['excluded']['observed_late'] = ($m['excluded']['observed_late'] ?? 0) + 1;

            return;
        }
        $terminals = array_values(array_unique(array_filter(array_column($facts, 'terminal'))));
        if (count($terminals) !== 1) {
            $m['excluded']['terminal_unknown'] = ($m['excluded']['terminal_unknown'] ?? 0) + 1;

            return;
        }
        $c = $clocks[$terminals[0]][substr($s['send_at'], 0, 10)] ?? null;
        if ($c === null || $c['min'] === null || $c['max'] === null || $c['max'] < $c['min'] || $c['max'] - $c['min'] > $tolerance) {
            $m['excluded']['clock_unverified'] = ($m['excluded']['clock_unverified'] ?? 0) + 1;

            return;
        }
        // offset = terminal clock - true time, known within [min, max]: the true send time is send_at - offset.
        $offset = intdiv($c['min'] + $c['max'], 2);
        $this->sample($m, strtotime($s['send_at']) - $offset, strtotime($s['first_seen_at']));
    }

    /** T2-T5 and Q1-Q2 for one live, counted, visible requirement. */
    private function requirementTimes(array &$t, array &$q, array $r, int $sk, int $asOf, int $threshold): void
    {
        $ts = static fn (?string $v) => $v === null ? null : strtotime($v);
        $eligible = $ts($r['eligible_at']);
        $ack = $ts($r['acknowledged_at']);
        $prep = $ts($r['prep_started_at']);
        $first = $ts($r['first_ready_at']);
        $ready = $ts($r['ready_at']);
        $corrected = $r['corrected'];

        // T2 eligibility → acknowledgement (portal clock both ends)
        if ($ack === null) {
            if ($eligible !== null && $eligible <= $asOf) {
                $this->outstanding($t['T2'], $sk);
                $q['ack_overdue_open'] += $asOf - $eligible > $threshold ? 1 : 0;
            }
        } elseif (! in_array($r['timing_basis'], ['observed', 'scheduled'], true)) {
            $this->exclude($t['T2'], $sk, 'not_observed_live');
        } elseif ($eligible === null) {
            $this->exclude($t['T2'], $sk, 'missing_timestamp');
        } elseif ($this->sample($t['T2'], $eligible, $ack, $sk)) {
            $q[$ack - $eligible <= $threshold ? 'ack_ok' : 'ack_late']++;
        }

        if (! $r['tracked']) {
            return;   // acknowledgement only: preparation is not recorded, so T3-T5 do not apply
        }
        $q['prep_all']++;
        $q['prep_ready'] += $r['status'] === 'ready' ? 1 : 0;
        $pairs = [['T3', $ack, $prep], ['T4', $prep, $first], ['T5', $prep, $ready]];
        foreach ($pairs as [$k, $a, $b]) {
            if ($b === null) {
                if ($a !== null) {
                    $this->outstanding($t[$k], $sk);
                }
            } elseif ($corrected) {
                $this->exclude($t[$k], $sk, 'corrected');
            } elseif ($a === null) {
                $this->exclude($t[$k], $sk, 'missing_timestamp');
            } else {
                $this->sample($t[$k], $a, $b, $sk);
            }
        }
    }

    /** T6-T12 for one live, fully visible logical item. */
    private function itemTimes(array &$t, array $f, array $counted, string $mode, int $asOf): void
    {
        $svc = $f['service'];
        $timeline = $svc['timeline'] ?? [];
        $corrected = (bool) ($svc['corrected'] ?? false) || array_filter($counted, static fn ($r) => $r['corrected']) !== [];
        $active = Quantity::milli($f['active']);

        // When the item was fully ready: every counted station requirement ready (preparation tracked at each).
        $readyAt = null;
        $readiness = 'ok';
        if ($counted === [] || array_filter($counted, static fn ($r) => $r['station_key'] === 0) !== []) {
            $readiness = 'not_tracked';
        } elseif (array_filter($counted, static fn ($r) => ! $r['tracked']) !== []) {
            $readiness = 'not_tracked';
        } elseif (array_filter($counted, static fn ($r) => $r['ready_at'] === null) !== []) {
            $readiness = 'not_ready';
        } else {
            $readyAt = max(array_map(static fn ($r) => strtotime($r['ready_at']), $counted));
        }

        // Timeline of portions: left the pass (collected - released + direct), served (served + handed over + direct).
        $leftM = 0;
        $servedM = 0;
        $firstCollected = null;
        $fullCollected = null;
        $firstServed = null;
        $fullServed = null;
        $firstHanded = null;
        $fifo = [];
        $perEvent = [];
        foreach ($timeline as $e) {
            $at = strtotime($e['at']);
            $qm = Quantity::milli($e['qty']);
            switch ($e['event']) {
                case 'collected':
                    $leftM += $qm;
                    $firstCollected ??= $at;
                    $fifo[] = [$at, $qm];
                    break;
                case 'return_released':
                    $leftM -= $qm;
                    break;
                case 'served_direct':
                    $leftM += $qm;
                    $servedM += $qm;
                    $firstServed ??= $at;
                    break;
                case 'served':
                case 'handed_over':
                    $servedM += $qm;
                    $firstServed ??= $at;
                    if ($e['event'] === 'handed_over') {
                        $firstHanded ??= $at;
                    }
                    // T10: each service event against the oldest portion still in hand (first in, first out).
                    $need = $qm;
                    $oldest = null;
                    while ($need > 0 && $fifo !== []) {
                        $oldest ??= $fifo[0][0];
                        $use = min($need, $fifo[0][1]);
                        $fifo[0][1] -= $use;
                        $need -= $use;
                        if ($fifo[0][1] <= 0) {
                            array_shift($fifo);
                        }
                    }
                    if ($oldest !== null) {
                        $perEvent[] = [$oldest, $at];
                    }
                    break;
                case 'returned':
                    // A return takes the oldest portions in hand back to the pass.
                    $need = $qm;
                    while ($need > 0 && $fifo !== []) {
                        $use = min($need, $fifo[0][1]);
                        $fifo[0][1] -= $use;
                        $need -= $use;
                        if ($fifo[0][1] <= 0) {
                            array_shift($fifo);
                        }
                    }
                    break;
            }
            if ($fullCollected === null && $active > 0 && $leftM >= $active) {
                $fullCollected = $at;
            }
            if ($fullServed === null && $active > 0 && $servedM >= $active) {
                $fullServed = $at;
            }
        }

        $collects = in_array($mode, ['full', 'takeaway'], true);
        // One rule for every item duration: a step not started is outside the population; started but not finished is
        // outstanding; finished with no usable start is excluded under $noStart; a corrected item is excluded.
        $pair = function (string $k, ?int $a, ?int $b, string $noStart) use (&$t, $corrected): void {
            if ($a === null && $b === null) {
                return;
            }
            if ($b === null) {
                $t[$k]['outstanding']++;

                return;
            }
            if ($corrected) {
                $t[$k]['excluded']['corrected'] = ($t[$k]['excluded']['corrected'] ?? 0) + 1;

                return;
            }
            if ($a === null) {
                $t[$k]['excluded'][$noStart] = ($t[$k]['excluded'][$noStart] ?? 0) + 1;

                return;
            }
            $this->sample($t[$k], $a, $b);
        };
        $noReady = match ($readiness) {
            'not_tracked' => 'readiness_not_tracked',          // a station records acknowledgement only, or no station
            'not_ready' => 'before_full_readiness',            // released partly ready (configured partial release)
            default => 'missing_timestamp',
        };
        if ($mode === 'not_recorded') {
            if ($timeline !== []) {
                foreach (['T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'] as $k) {
                    $t[$k]['excluded']['mode_not_recorded'] = ($t[$k]['excluded']['mode_not_recorded'] ?? 0) + 1;
                }
            }

            return;
        }
        if ($collects) {
            $pair('T6', $readyAt, $firstCollected, $noReady);
            $pair('T7', $readyAt, $fullCollected, $noReady);
        }
        if ($mode === 'full') {
            $pair('T8', $firstCollected, $firstServed, 'served_without_collection');
            $pair('T9', $firstCollected, $fullServed, 'served_without_collection');
            foreach ($perEvent as [$a, $b]) {
                $pair('T10', $a, $b, 'missing_timestamp');
            }
        }
        if ($mode === 'takeaway') {
            $pair('T11', $readyAt, $firstHanded, $noReady);
        }
        // T12 end to end: first observation of the send (portal) → item fully served or handed over (portal).
        if ($f['observed_late'] || $f['first_seen_at'] === null) {
            if ($fullServed !== null) {
                $t['T12']['excluded']['observed_late'] = ($t['T12']['excluded']['observed_late'] ?? 0) + 1;
            }
        } else {
            $pair('T12', strtotime($f['first_seen_at']), $fullServed, 'missing_timestamp');
        }
    }

    /** Add a valid sample (seconds, b - a). A negative interval is excluded, never clamped to zero. */
    private function sample(array &$m, int $a, int $b, ?int $station = null): bool
    {
        if ($b < $a) {
            $this->exclude($m, $station, 'negative_interval');

            return false;
        }
        $m['samples'][] = $b - $a;
        if ($station !== null) {
            $m['by_station'][$station]['samples'][] = $b - $a;
        }

        return true;
    }

    private function exclude(array &$m, ?int $station, string $reason): void
    {
        $m['excluded'][$reason] = ($m['excluded'][$reason] ?? 0) + 1;
        if ($station !== null) {
            $m['by_station'][$station]['samples'] ??= [];
            $m['by_station'][$station]['excluded'][$reason] = ($m['by_station'][$station]['excluded'][$reason] ?? 0) + 1;
        }
    }

    private function outstanding(array &$m, int $station): void
    {
        $m['outstanding']++;
        $m['by_station'][$station]['samples'] ??= [];
        $m['by_station'][$station]['outstanding'] = ($m['by_station'][$station]['outstanding'] ?? 0) + 1;
    }

    // ── Supporting reads ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, array<string, array{min: ?int, max: ?int}>> terminal => date => offset bounds (collector evidence) */
    private function clocks(AnalyticsWindow $w): array
    {
        $out = [];
        foreach (TerminalClock::query()->where('method', 'collector_bound')->where('sample_date', '>=', Carbon::parse($w->fromString())->subDay()->format('Y-m-d'))
            ->where('sample_date', '<=', substr($w->toString(), 0, 10))->get(['terminal', 'sample_date', 'offset_min_seconds', 'offset_max_seconds']) as $c) {
            $out[$c->terminal][$c->sample_date instanceof \DateTimeInterface ? $c->sample_date->format('Y-m-d') : substr((string) $c->sample_date, 0, 10)] =
                ['min' => $c->offset_min_seconds === null ? null : (int) $c->offset_min_seconds, 'max' => $c->offset_max_seconds === null ? null : (int) $c->offset_max_seconds];
        }

        return $out;
    }

    /** Recovery attempts of the cohort's sends, up to asOf (Q7, Q8). @param list<int> $orderIds */
    private function recovery(array $orderIds, AnalyticsWindow $w): array
    {
        if ($orderIds === []) {
            return [];
        }
        $asOf = $w->asOfString();
        $r = $this->data->db()->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
            ->whereIn('c.source_order_id', $orderIds)->where('a.requested_at', '<=', $asOf)
            ->selectRaw('COUNT(*) AS n, SUM(CASE WHEN a.handed_off_at IS NOT NULL AND a.handed_off_at <= ? THEN 1 ELSE 0 END) AS handed,'
                . ' SUM(CASE WHEN a.receipt_reported_at IS NOT NULL AND a.receipt_reported_at <= ? THEN 1 ELSE 0 END) AS reported,'
                . ' SUM(CASE WHEN a.outcome_unknown_at IS NOT NULL AND a.outcome_unknown_at <= ? THEN 1 ELSE 0 END) AS unknown', [$asOf, $asOf, $asOf])->first();

        return ['rec_attempts' => (int) $r->n, 'rec_handed' => (int) $r->handed, 'rec_reported' => (int) $r->reported, 'rec_unknown' => (int) $r->unknown];
    }

    /** Q10: share of the elapsed window each stream was monitored (coverage periods; an open period runs to the stream's last success). */
    private function coverage(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->from->getTimestamp();
        $end = min($w->to->getTimestamp(), $w->asOfTimestamp());
        $elapsed = max(0, $end - $from);
        $last = $db->table('kitchen_collector_state')->pluck('last_success_at', 'stream')->all();
        $out = [];
        foreach ($db->table('kitchen_coverage_periods')->where('covered_from', '<', $w->toString())
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>', $w->fromString()))->orderBy('covered_from')->get() as $p) {
            $a = max($from, strtotime((string) $p->covered_from));
            $stop = $p->covered_to !== null ? strtotime((string) $p->covered_to) : (isset($last[$p->stream]) && $last[$p->stream] !== null ? strtotime((string) $last[$p->stream]) : $a);
            $b = min($end, $stop);
            $out[$p->stream] = ($out[$p->stream] ?? 0) + max(0, $b - $a);
        }
        ksort($out);

        return ['elapsed_seconds' => $elapsed, 'by_stream' => array_map(fn ($s) => ['covered_seconds' => $s, 'rate' => $elapsed > 0 ? round($s / $elapsed, 4) : null], $out),
            'note' => 'A stream with no period in the window is absent: it was not monitored at all.'];
    }

    /** @param list<int> $serviceLineIds @return array<int, string> service line id => item key */
    private function itemKeys(array $serviceLineIds): array
    {
        $out = [];
        $db = $this->data->db();
        foreach (array_chunk($serviceLineIds, 1000) as $ids) {
            $rows = $db->table('kitchen_service_lines as sl')->join('kitchen_source_lines as l', 'l.id', '=', 'sl.source_line_id')
                ->leftJoin('kitchen_line_links as k', fn ($j) => $j->on('k.source_line_id', '=', 'l.id')->where('k.link_kind', '=', 'item')->where('k.state', '!=', 'rejected'))
                ->leftJoin('kitchen_sales_line_snapshots as s', 's.id', '=', 'k.sales_line_snapshot_id')
                ->whereIn('sl.id', $ids)->orderBy('k.id')->get(['sl.id', 'l.description', 's.quinos_item_id']);
            foreach ($rows as $r) {
                $out[(int) $r->id] ??= $r->quinos_item_id ? 'item:' . (int) $r->quinos_item_id : 'text:' . trim((string) $r->description);
            }
        }

        return $out;
    }

    private function sortNested(array $a): array
    {
        ksort($a);
        foreach ($a as &$v) {
            ksort($v);
        }

        return $a;
    }
}
