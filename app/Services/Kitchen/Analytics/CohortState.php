<?php

namespace App\Services\Kitchen\Analytics;

/**
 * The additive state of a cohort calculation (analytics-architecture.md, section 13; phase6c1a-implementation.md).
 *
 * Everything a cohort figure needs is kept as an exactly mergeable component: counts, sums of quantities in
 * thousandths (integers), sets (the distinct bills of V1) and duration FREQUENCY MAPS (seconds => number of samples).
 * Two states merge by adding their components, so the state of a period is the sum of the states of its parts and a
 * median or percentile of the period is computed from the merged distribution: it is exact, never an average of
 * daily figures. finalize() turns a state into the metric dictionary's figures (KitchenMetrics::cohort()).
 *
 * The state holds no window, scope or parameter: the caller merges only states built with the same ones (the same
 * as-of moment, scope, acknowledgement threshold and clock tolerance), which a stored summary records with it.
 */
final class CohortState
{
    public const T_KEYS = ['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'];

    private const ITEM_T = ['T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'];

    private const SERVICE_FIELDS = ['collected', 'returned', 'released', 'withdrawn', 'served', 'handed_over', 'direct',
        'served_total', 'in_hand', 'return_pending', 'not_left', 'excess_left', 'outstanding'];

    public const ZERO_COUNTERS = ['collected' => 0, 'served' => 0, 'direct' => 0, 'returned' => 0, 'released' => 0, 'withdrawn' => 0];

    /** @var array<int, true> distinct bills at send (V1) */
    public array $bills = [];

    /** @var array<string, int> */
    public array $n = ['sends' => 0, 'sends_late' => 0, 'items' => 0, 'followers' => 0, 'void_lines' => 0, 'mismatch' => 0, 'partial' => 0,
        'breaks' => 0, 'negative' => 0,
        // V10 (Phase 6C.2): each send's completion as of asOf, from its visible items (orderOutcome()).
        'o_completed' => 0, 'o_outstanding' => 0, 'o_cancelled' => 0, 'o_undetermined' => 0, 'o_empty' => 0];

    /** @var array<string, array{first: int, label: string, linked: bool, lines: int, sent: int, active: int, cancelled: int}> */
    public array $customer = [];

    /** @var array<int, array<string, int>> station => item => thousandths */
    public array $stationPrep = [];

    /** @var array<int, int> */
    public array $stationCounts = [];

    /** @var array<int, array<string, int>> */
    public array $status = [];

    /** @var array<string, int> */
    public array $excludedReqs = ['ignored' => 0, 'observer' => 0];

    /** @var array<string, array<string, int>> item => service field => thousandths */
    public array $service = [];

    /** @var array<string, int> */
    public array $modes = ['full' => 0, 'direct' => 0, 'takeaway' => 0, 'not_recorded' => 0];

    /** @var array<string, int> */
    public array $bases = [];

    /** @var array<string, array{c: array<int, int>, x: array<string, int>, o: int, s: array<int, array{c: array<int, int>, x: array<string, int>, o: int}>}> */
    public array $t = [];

    /** @var array<string, int> */
    public array $q = ['ack_ok' => 0, 'ack_late' => 0, 'ack_overdue_open' => 0, 'ack_in_warning' => 0, 'prep_ready' => 0, 'prep_all' => 0, 'coll_done' => 0, 'coll_all' => 0,
        'serve_done' => 0, 'serve_all' => 0, 'lines_cancelled' => 0, 'lines_partly' => 0, 'lines_all' => 0, 'high' => 0, 'linked' => 0,
        'rec_attempts' => 0, 'rec_handed' => 0, 'rec_reported' => 0, 'rec_unknown' => 0,
        // Phase 6C.4: work outside the compliance denominators, by reason (disclosed with Q2-Q4).
        'prep_not_live' => 0, 'coll_x_not_observed_live' => 0, 'coll_x_observation_only' => 0, 'serve_x_not_observed_live' => 0, 'serve_x_observation_only' => 0];

    /** @var array<string, ?int> date => Unix time of its midnight (null: a day with a clock change, parsed in full) */
    private array $ts = [];

    /**
     * Phase 6D: a timing projection (timing()): only these duration keys keep their samples, without the per-station
     * breakdown. Every other key is null in figures(), never a zero. Null: a complete state (the default).
     *
     * @var array<string, true>|null
     */
    private ?array $timed = null;

    /**
     * A state for a breakdown row that shows only some durations (an item or category row of a report): every count,
     * quantity, exclusion and outstanding figure is kept as in a complete state; the duration samples (the only large
     * part, one histogram per key and station) are kept for $keys only. Exact for the kept keys. Never stored.
     *
     * @param list<string> $keys
     */
    public static function timing(array $keys): self
    {
        $s = new self();
        $s->timed = array_fill_keys(array_values(array_intersect($keys, self::T_KEYS)), true);

        return $s;
    }

    public function __construct()
    {
        foreach (self::T_KEYS as $k) {
            $this->t[$k] = ['c' => [], 'x' => [], 'o' => 0, 's' => []];
        }
    }

    // ── Adding evidence ──────────────────────────────────────────────────────────────────────────

    /**
     * Add one send with its logical items (facts of AnalyticsDataset).
     *
     * @param array<string, mixed> $s the send
     * @param list<array<string, mixed>> $facts its items
     * @param array{asOf: int, ack: int, tolerance: int, clocks: array, scoped: bool} $ctx
     * @param array{n: int, handed: int, reported: int, unknown: int}|null $recovery its recovery attempts up to asOf
     */
    public function addSend(array $s, array $facts, array $ctx, ?array $recovery = null): void
    {
        $this->n['sends']++;
        $this->bills[$s['bill']] = true;
        $this->n['sends_late'] += $s['observed_late'] ? 1 : 0;
        if (! $ctx['scoped']) {
            $this->n['followers'] += (int) ($s['followers'] ?? 0);
            $this->n['void_lines'] += (int) ($s['void_lines'] ?? 0);
        }
        $this->sendLatency($s, $facts, $ctx['clocks'], $ctx['tolerance']);
        if ($recovery !== null) {
            $this->q['rec_attempts'] += $recovery['n'];
            $this->q['rec_handed'] += $recovery['handed'];
            $this->q['rec_reported'] += $recovery['reported'];
            $this->q['rec_unknown'] += $recovery['unknown'];
        }
        foreach ($facts as $f) {
            $this->addFact($f, $ctx['asOf'], $ctx['ack'], $ctx['thresholds'] ?? null);
        }
        $this->n['o_' . self::orderOutcome($facts)]++;
    }

    /**
     * V10: the completion of one send as of asOf, judged from its items (analytics-metric-dictionary.md, V10).
     *  - outstanding:   a fully visible, live item with a recorded service mode still has a quantity to serve
     *                   (active - served - direct - withdrawn > 0), the rule of V8 "outstanding";
     *  - undetermined:  otherwise, if any item cannot be judged: only partly visible under the scope, or live with no
     *                   recorded service mode (work created before Phase 6B);
     *  - cancelled:     every item is cancelled (no active quantity left);
     *  - completed:     every live item is fully served (or withdrawn for good);
     *  - empty:         the send has no customer-facing item (only void-send or follower lines).
     * A send is never called completed on missing evidence.
     */
    public static function orderOutcome(array $facts): string
    {
        if ($facts === []) {
            return 'empty';
        }
        $unknown = false;
        $live = 0;
        foreach ($facts as $f) {
            if ($f['visibility'] !== 'full') {
                $unknown = true;
                continue;
            }
            if ($f['active_m'] <= 0) {
                continue;
            }
            $live++;
            if (($f['service_mode'] ?? null) === null || self::serviceIneligible($f) !== null) {
                // No recorded service mode, or no operational service to judge (Phase 6C.4): a historical import or
                // Observation Only work is never "outstanding" nor "completed".
                $unknown = true;
                continue;
            }
            $c = $f['service']['counters_m'] ?? self::ZERO_COUNTERS;
            if ($f['active_m'] - $c['served'] - $c['direct'] - $c['withdrawn'] > 0) {
                return 'outstanding';
            }
        }

        return match (true) {
            $unknown => 'undetermined',
            $live === 0 => 'cancelled',
            default => 'completed',
        };
    }

    /**
     * The valid samples of one duration counted into buckets (exact: read from the frequency map). $edges are the
     * bucket starts in seconds, ascending, the first one 0: bucket i is [edges[i], edges[i+1]), the last one open-ended.
     * One count per edge, so the buckets match the labels one to one.
     *
     * @param list<int> $edges
     * @return list<int>
     */
    public function distribution(string $k, array $edges): array
    {
        if ($edges === [] || $edges[0] !== 0) {
            throw new \InvalidArgumentException('The first bucket starts at 0 seconds.');
        }
        $out = array_fill(0, count($edges), 0);
        foreach ($this->t[$k]['c'] ?? [] as $seconds => $n) {
            $i = count($edges) - 1;
            while ($i > 0 && $seconds < $edges[$i]) {
                $i--;
            }
            $out[$i] += $n;
        }

        return $out;
    }

    private function addFact(array $f, int $asOf, int $ackThreshold, ?AckThresholds $thresholds = null): void
    {
        $this->n['items']++;
        $this->n['mismatch'] += ($f['replay_mismatch'] ?? false) ? 1 : 0;
        $this->n['partial'] += $f['visibility'] === 'partial' ? 1 : 0;
        $active = $f['active_m'];
        $sent = $f['sent_m'];
        $cancelled = $f['cancelled_m'];
        $live = $active > 0;
        $key = $f['item_key'];
        if ($f['visibility'] === 'full') {
            $c = &$this->customer[$key];
            if ($c === null) {
                $c = ['first' => $f['line_id'], 'label' => $f['description'], 'linked' => $f['linked'], 'lines' => 0, 'sent' => 0, 'active' => 0, 'cancelled' => 0];
            } elseif ($f['line_id'] < $c['first']) {
                // The label is the description of the earliest recorded line of the item (lowest line id), on any merge order.
                $c['first'] = $f['line_id'];
                $c['label'] = $f['description'];
                $c['linked'] = $f['linked'];
            }
            $c['lines']++;
            $c['sent'] += $sent;
            $c['active'] += $active;
            $c['cancelled'] += $cancelled;
            unset($c);
            $this->q['lines_all'] += $sent > 0 ? 1 : 0;
            $this->q['lines_cancelled'] += $sent > 0 && ! $live ? 1 : 0;
            $this->q['lines_partly'] += $live && $cancelled > 0 ? 1 : 0;
            $this->q['linked'] += $f['linked'] ? 1 : 0;
            $this->q['high'] += $f['confidence'] === 'high' ? 1 : 0;
        }

        // ── Station requirements ──
        $counted = [];
        foreach ($f['requirements'] as $r) {
            if (! $r['counted']) {
                $this->excludedReqs[$r['excluded']] += $r['visible'] ? 1 : 0;
                continue;
            }
            $counted[] = $r;
            if (! $r['visible']) {
                continue;
            }
            $sk = $r['station_key'];
            $this->stationCounts[$sk] = ($this->stationCounts[$sk] ?? 0) + 1;
            $st = $live ? $r['status'] : 'cancelled';
            $this->status[$sk][$st] = ($this->status[$sk][$st] ?? 0) + 1;
            if ($live && $sk > 0) {
                $this->stationPrep[$sk][$key] = ($this->stationPrep[$sk][$key] ?? 0) + $active;
            }
            if ($live) {
                $this->requirementTimes($r, $sk, $asOf, $ackThreshold, $thresholds);
            }
        }

        // ── Item level (only when every station of the item is visible) ──
        if ($f['visibility'] !== 'full') {
            foreach (self::ITEM_T as $k) {
                $this->t[$k]['x']['outside_scope'] = ($this->t[$k]['x']['outside_scope'] ?? 0) + 1;
            }

            return;
        }
        $mode = $f['service_mode'] ?? 'not_recorded';
        $this->modes[$mode] = ($this->modes[$mode] ?? 0) + 1;
        $svc = $f['service'];
        $cnt = $svc['counters_m'] ?? self::ZERO_COUNTERS;
        $left = $cnt['collected'] - $cnt['released'] + $cnt['direct'];
        $servedTotal = $cnt['served'] + $cnt['direct'];
        $inHand = $cnt['collected'] - $cnt['served'] - $cnt['returned'];
        $pending = $cnt['returned'] - $cnt['released'] - $cnt['withdrawn'];
        $notLeft = $active > $left ? $active - $left : 0;
        $excess = $left > $active ? $left - $active : 0;
        $this->n['negative'] += $inHand < 0 || $pending < 0 ? 1 : 0;
        // Stage identity (analytics-reconciliation.md, R1): every sent portion is in exactly one place.
        $rhs = $cancelled + $notLeft + $servedTotal + $inHand + $pending + $cnt['withdrawn'] - $excess;
        $this->n['breaks'] += $rhs === $sent ? 0 : 1;

        $sv = &$this->service[$key];
        $sv ??= array_fill_keys(self::SERVICE_FIELDS, 0);
        foreach (['collected', 'returned', 'released', 'withdrawn', 'direct'] as $k) {
            $sv[$k] += $cnt[$k];
        }
        $handed = (int) ($svc['handed_over_m'] ?? 0);
        $sv['handed_over'] += $handed;
        $sv['served'] += $cnt['served'] - $handed;
        $sv['served_total'] += $servedTotal;
        $sv['in_hand'] += $inHand;
        $sv['return_pending'] += $pending;
        $sv['not_left'] += $notLeft;
        $sv['excess_left'] += $excess;
        // Still to be served from this line: the active quantity less what was served and what was withdrawn for good.
        $owed = $active - $servedTotal - $cnt['withdrawn'];
        $sv['outstanding'] += $owed > 0 ? $owed : 0;
        unset($sv);
        foreach ($svc['handler_basis'] ?? [] as $b => $n) {
            $this->bases[$b] = ($this->bases[$b] ?? 0) + $n;
        }

        // Phase 6C.4: collection and serving compliance (Q3, Q4) judge eligible work only: never a historical import
        // (recorded after the fact, never on a screen) nor Observation Only work (no readiness, no pass workflow).
        $ineligible = self::serviceIneligible($f);
        if ($live && ($mode === 'full' || $mode === 'takeaway')) {
            if ($ineligible !== null) {
                $this->q['coll_x_' . $ineligible]++;
            } else {
                $this->q['coll_all']++;
                $this->q['coll_done'] += $left >= $active ? 1 : 0;
            }
        }
        if ($live && $mode !== 'not_recorded') {
            if ($ineligible !== null) {
                $this->q['serve_x_' . $ineligible]++;
            } else {
                $this->q['serve_all']++;
                $this->q['serve_done'] += $servedTotal >= $active ? 1 : 0;
            }
        }
        if ($live) {
            $this->itemTimes($f, $counted, $mode, $ineligible);
        }
    }

    /**
     * Phase 6C.4: why an item has no operational service to judge (Q3, Q4, T6-T11, V10), or null when it has one:
     *  - not_observed_live: the send was recorded after the fact (V2a) and no staff action or service event is recorded
     *                       on the item: a historical import, never on a screen;
     *  - observation_only:  a counted station of the item records work in Observation Only (the mode recorded on the
     *                       work when it was created): no readiness, so no collection or service is owed.
     */
    public static function serviceIneligible(array $f): ?string
    {
        $acted = ($f['service']['timeline'] ?? []) !== [];
        foreach ($f['requirements'] as $r) {
            if ($r['counted'] && $r['mode'] === 'observation') {
                return 'observation_only';
            }
            $acted = $acted || ($r['counted'] && self::actedOn($r));
        }

        return ($f['observed_late'] ?? false) && ! $acted ? 'not_observed_live' : null;
    }

    /** A staff action is recorded on the work (acknowledgement, preparation start or readiness). */
    public static function actedOn(array $r): bool
    {
        return $r['acknowledged_at'] !== null || $r['prep_started_at'] !== null || $r['first_ready_at'] !== null || $r['ready_at'] !== null;
    }

    /** Work whose timing a screen observed live (the T2 rule): timing basis observed or scheduled. */
    public static function observedLive(array $r): bool
    {
        return $r['timing_basis'] === 'observed' || $r['timing_basis'] === 'scheduled';
    }

    // ── Durations (rules: KitchenMetrics, analytics-metric-dictionary.md section 3) ──────────────

    /** T1: send → first observation. Terminal (Quinos) time against portal time: valid only with a known clock offset. */
    private function sendLatency(array $s, array $facts, array $clocks, int $tolerance): void
    {
        $m = &$this->t['T1'];
        if ($s['send_at'] === null || $s['first_seen_at'] === null) {
            $m['x']['missing_timestamp'] = ($m['x']['missing_timestamp'] ?? 0) + 1;

            return;
        }
        if ($s['observed_late']) {
            $m['x']['observed_late'] = ($m['x']['observed_late'] ?? 0) + 1;

            return;
        }
        $terminals = [];
        foreach ($facts as $f) {
            if ($f['terminal'] !== null && $f['terminal'] !== '' && $f['terminal'] !== '0') {
                $terminals[$f['terminal']] = true;
            }
        }
        if (count($terminals) !== 1) {
            $m['x']['terminal_unknown'] = ($m['x']['terminal_unknown'] ?? 0) + 1;

            return;
        }
        $c = $clocks[array_key_first($terminals)][substr($s['send_at'], 0, 10)] ?? null;
        if ($c === null || $c['min'] === null || $c['max'] === null || $c['max'] < $c['min'] || $c['max'] - $c['min'] > $tolerance) {
            $m['x']['clock_unverified'] = ($m['x']['clock_unverified'] ?? 0) + 1;

            return;
        }
        // offset = terminal clock - true time, known within [min, max]: the true send time is send_at - offset.
        $offset = intdiv($c['min'] + $c['max'], 2);
        unset($m);
        $this->sample('T1', $this->time($s['send_at']) - $offset, $this->time($s['first_seen_at']));
    }

    /** T2-T5 and Q1-Q2 for one live, counted, visible requirement. */
    private function requirementTimes(array $r, int $sk, int $asOf, int $threshold, ?AckThresholds $thresholds = null): void
    {
        $eligible = $this->time($r['eligible_at']);
        $ack = $this->time($r['acknowledged_at']);
        // Q1 against the thresholds in force at the station when the work became eligible (setting history), or, without
        // a resolver, against one report parameter (the Phase 6C.1 behaviour). Warning counted only with the resolver.
        $warning = null;
        if ($thresholds !== null && $eligible !== null) {
            ['warning' => $warning, 'overdue' => $threshold] = $thresholds->at($sk, $eligible);
        }
        $prep = $this->time($r['prep_started_at']);
        $first = $this->time($r['first_ready_at']);
        $ready = $this->time($r['ready_at']);
        $corrected = $r['corrected'];

        // Observation Only (Phase 6C.3 refinement): the station displays the work and records no staff action, so it owes no
        // acknowledgement. Never a sample, never outstanding, never overdue: excluded `observation_only`, with no
        // preparation figures (the work's recorded mode, kept as it was when the work was created).
        if ($r['mode'] === 'observation') {
            $this->exclude('T2', $sk, 'observation_only');

            return;
        }
        // T2 eligibility → acknowledgement (portal clock both ends)
        if ($ack === null) {
            if ($eligible !== null && $eligible <= $asOf && $r['timing_basis'] !== 'observed' && $r['timing_basis'] !== 'scheduled') {
                // Phase 6C.3 refinement: work whose timing was not observed live (historical import, outside coverage,
                // unavailable) is never counted as awaiting acknowledgement or overdue: the rule of live attention (L4).
                $this->exclude('T2', $sk, 'not_observed_live');
            } elseif ($eligible !== null && $eligible <= $asOf) {
                $this->outstanding('T2', $sk);
                $this->q['ack_overdue_open'] += $asOf - $eligible > $threshold ? 1 : 0;
            }
        } elseif ($r['timing_basis'] !== 'observed' && $r['timing_basis'] !== 'scheduled') {
            $this->exclude('T2', $sk, 'not_observed_live');
        } elseif ($eligible === null) {
            $this->exclude('T2', $sk, 'missing_timestamp');
        } elseif ($this->sample('T2', $eligible, $ack, $sk)) {
            $this->q[$ack - $eligible <= $threshold ? 'ack_ok' : 'ack_late']++;
            $this->q['ack_in_warning'] += $warning !== null && $ack - $eligible <= $warning ? 1 : 0;
        }

        if (! $r['tracked']) {
            return;   // acknowledgement only: preparation is not recorded, so T3-T5 do not apply
        }
        if (! self::observedLive($r) && ! self::actedOn($r)) {
            // Phase 6C.4: preparation completion (Q2) judges eligible work only. Work not observed live with no staff
            // action recorded (a historical import: never on a screen) is outside Q2, never "not ready". Work that
            // appeared late (outside coverage) and was then worked on is judged as usual; its durations are portal
            // actions observed live (T3-T5 unchanged: without timestamps there is no sample anyway).
            $this->q['prep_not_live']++;

            return;
        }
        $this->q['prep_all']++;
        $this->q['prep_ready'] += $r['status'] === 'ready' ? 1 : 0;
        foreach ([['T3', $ack, $prep], ['T4', $prep, $first], ['T5', $prep, $ready]] as [$k, $a, $b]) {
            if ($b === null) {
                if ($a !== null) {
                    $this->outstanding($k, $sk);
                }
            } elseif ($corrected) {
                $this->exclude($k, $sk, 'corrected');
            } elseif ($a === null) {
                $this->exclude($k, $sk, 'missing_timestamp');
            } else {
                $this->sample($k, $a, $b, $sk);
            }
        }
    }

    /** T6-T12 for one live, fully visible logical item. $ineligible: why the item has no service to judge (or null). */
    private function itemTimes(array $f, array $counted, string $mode, ?string $ineligible = null): void
    {
        $svc = $f['service'];
        $timeline = $svc['timeline'] ?? [];
        $corrected = (bool) ($svc['corrected'] ?? false);
        $readiness = $counted === [] ? 'not_tracked' : 'ok';
        $readyAt = null;
        $notReady = false;
        foreach ($counted as $r) {
            $corrected = $corrected || $r['corrected'];
            if ($r['station_key'] === 0 || ! $r['tracked']) {
                $readiness = 'not_tracked';
            } elseif ($r['ready_at'] === null) {
                $notReady = true;
            }
        }
        if ($readiness === 'ok' && $notReady) {
            $readiness = 'not_ready';
        } elseif ($readiness === 'ok') {
            foreach ($counted as $r) {
                $readyAt = max($readyAt ?? PHP_INT_MIN, $this->time($r['ready_at']));
            }
        }
        $active = $f['active_m'];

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
            $at = $this->time($e['at']);
            $qm = $e['qty_m'];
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

        $noReady = match ($readiness) {
            'not_tracked' => 'readiness_not_tracked',          // a station records acknowledgement only, or no station
            'not_ready' => 'before_full_readiness',            // released partly ready (configured partial release)
            default => 'missing_timestamp',
        };
        if ($mode === 'not_recorded') {
            if ($timeline !== []) {
                foreach (self::ITEM_T as $k) {
                    $this->t[$k]['x']['mode_not_recorded'] = ($this->t[$k]['x']['mode_not_recorded'] ?? 0) + 1;
                }
            }

            return;
        }
        if ($ineligible !== null) {
            // Phase 6C.4: no operational service to time. A recorded event is excluded with the reason, never a sample;
            // T12 keeps its own rule for late observation (observed_late), as before.
            if ($timeline !== []) {
                foreach (array_diff(self::ITEM_T, ['T12']) as $k) {
                    $this->t[$k]['x'][$ineligible] = ($this->t[$k]['x'][$ineligible] ?? 0) + 1;
                }
                if ($fullServed !== null) {
                    $reason = $f['observed_late'] || $f['first_seen_at'] === null ? 'observed_late' : $ineligible;
                    $this->t['T12']['x'][$reason] = ($this->t['T12']['x'][$reason] ?? 0) + 1;
                }
            }

            return;
        }
        if ($mode === 'full' || $mode === 'takeaway') {
            $this->pair('T6', $readyAt, $firstCollected, $noReady, $corrected);
            $this->pair('T7', $readyAt, $fullCollected, $noReady, $corrected);
        }
        if ($mode === 'full') {
            $this->pair('T8', $firstCollected, $firstServed, 'served_without_collection', $corrected);
            $this->pair('T9', $firstCollected, $fullServed, 'served_without_collection', $corrected);
            foreach ($perEvent as [$a, $b]) {
                $this->pair('T10', $a, $b, 'missing_timestamp', $corrected);
            }
        }
        if ($mode === 'takeaway') {
            $this->pair('T11', $readyAt, $firstHanded, $noReady, $corrected);
        }
        // T12 end to end: first observation of the send (portal) → item fully served or handed over (portal).
        if ($f['observed_late'] || $f['first_seen_at'] === null) {
            if ($fullServed !== null) {
                $this->t['T12']['x']['observed_late'] = ($this->t['T12']['x']['observed_late'] ?? 0) + 1;
            }
        } else {
            $this->pair('T12', $this->time($f['first_seen_at']), $fullServed, 'missing_timestamp', $corrected);
        }
    }

    /**
     * One rule for every item duration: a step not started is outside the population; started but not finished is
     * outstanding; finished with no usable start is excluded under $noStart; a corrected item is excluded.
     */
    private function pair(string $k, ?int $a, ?int $b, string $noStart, bool $corrected): void
    {
        if ($a === null && $b === null) {
            return;
        }
        if ($b === null) {
            $this->t[$k]['o']++;

            return;
        }
        if ($corrected) {
            $this->t[$k]['x']['corrected'] = ($this->t[$k]['x']['corrected'] ?? 0) + 1;

            return;
        }
        if ($a === null) {
            $this->t[$k]['x'][$noStart] = ($this->t[$k]['x'][$noStart] ?? 0) + 1;

            return;
        }
        $this->sample($k, $a, $b);
    }

    /** Add a valid sample (seconds, b - a). A negative interval is excluded, never clamped to zero. */
    private function sample(string $k, int $a, int $b, ?int $station = null): bool
    {
        if ($b < $a) {
            $this->exclude($k, $station, 'negative_interval');

            return false;
        }
        $d = $b - $a;
        if ($this->timed !== null) {
            if (isset($this->timed[$k])) {
                $this->t[$k]['c'][$d] = ($this->t[$k]['c'][$d] ?? 0) + 1;
            }

            return true;   // a projected state keeps no per-station samples
        }
        $this->t[$k]['c'][$d] = ($this->t[$k]['c'][$d] ?? 0) + 1;
        if ($station !== null) {
            $this->t[$k]['s'][$station] ??= ['c' => [], 'x' => [], 'o' => 0];
            $this->t[$k]['s'][$station]['c'][$d] = ($this->t[$k]['s'][$station]['c'][$d] ?? 0) + 1;
        }

        return true;
    }

    private function exclude(string $k, ?int $station, string $reason): void
    {
        $this->t[$k]['x'][$reason] = ($this->t[$k]['x'][$reason] ?? 0) + 1;
        if ($station !== null && $this->timed === null) {
            $this->t[$k]['s'][$station] ??= ['c' => [], 'x' => [], 'o' => 0];
            $this->t[$k]['s'][$station]['x'][$reason] = ($this->t[$k]['s'][$station]['x'][$reason] ?? 0) + 1;
        }
    }

    private function outstanding(string $k, int $station): void
    {
        $this->t[$k]['o']++;
        if ($this->timed !== null) {
            return;
        }
        $this->t[$k]['s'][$station] ??= ['c' => [], 'x' => [], 'o' => 0];
        $this->t[$k]['s'][$station]['o']++;
    }

    /**
     * A stored timestamp (application timezone, Y-m-d H:i:s) as a Unix time, identical to strtotime(). The midnight of each
     * date is parsed once, and the time of day is added to it. This is used only for a day of exactly 86,400 seconds in
     * the timezone (no clock change; Asia/Jakarta has none). Any other day or format goes through strtotime().
     */
    private function time(?string $v): ?int
    {
        if ($v === null) {
            return null;
        }
        if (strlen($v) !== 19) {
            return strtotime($v);
        }
        $d = substr($v, 0, 10);
        if (! array_key_exists($d, $this->ts)) {
            $a = strtotime($d . ' 00:00:00');
            $this->ts[$d] = $a !== false && strtotime($d . ' 23:59:59') - $a === 86399 ? $a : null;
        }
        $base = $this->ts[$d];

        return $base === null ? strtotime($v) : $base + 3600 * (int) substr($v, 11, 2) + 60 * (int) substr($v, 14, 2) + (int) substr($v, 17, 2);
    }

    // ── Merging and figures ──────────────────────────────────────────────────────────────────────

    /** Add another state's components to this one (exact: every component is a count, a sum, a set or a frequency map). */
    public function merge(self $o): self
    {
        if ($this->timed !== $o->timed) {
            throw new \LogicException('States with different timing projections cannot be merged.');
        }
        $this->bills += $o->bills;
        foreach ($o->n as $k => $v) {
            $this->n[$k] += $v;
        }
        foreach ($o->customer as $key => $c) {
            $m = &$this->customer[$key];
            if ($m === null) {
                $m = $c;
            } else {
                if ($c['first'] < $m['first']) {
                    $m['first'] = $c['first'];
                    $m['label'] = $c['label'];
                    $m['linked'] = $c['linked'];
                }
                foreach (['lines', 'sent', 'active', 'cancelled'] as $k) {
                    $m[$k] += $c[$k];
                }
            }
            unset($m);
        }
        foreach ($o->stationPrep as $sk => $items) {
            foreach ($items as $key => $v) {
                $this->stationPrep[$sk][$key] = ($this->stationPrep[$sk][$key] ?? 0) + $v;
            }
        }
        self::addMap($this->stationCounts, $o->stationCounts);
        foreach ($o->status as $sk => $st) {
            $this->status[$sk] ??= [];
            self::addMap($this->status[$sk], $st);
        }
        self::addMap($this->excludedReqs, $o->excludedReqs);
        foreach ($o->service as $key => $sv) {
            $this->service[$key] ??= array_fill_keys(self::SERVICE_FIELDS, 0);
            self::addMap($this->service[$key], $sv);
        }
        self::addMap($this->modes, $o->modes);
        self::addMap($this->bases, $o->bases);
        foreach ($o->t as $k => $m) {
            self::addMap($this->t[$k]['c'], $m['c']);
            self::addMap($this->t[$k]['x'], $m['x']);
            $this->t[$k]['o'] += $m['o'];
            foreach ($m['s'] as $sk => $s) {
                $this->t[$k]['s'][$sk] ??= ['c' => [], 'x' => [], 'o' => 0];
                self::addMap($this->t[$k]['s'][$sk]['c'], $s['c']);
                self::addMap($this->t[$k]['s'][$sk]['x'], $s['x']);
                $this->t[$k]['s'][$sk]['o'] += $s['o'];
            }
        }
        self::addMap($this->q, $o->q);

        return $this;
    }

    /**
     * The volume, time, quality and check figures of the dictionary (the shape KitchenMetrics::cohort() returns, without
     * its window and the window-level figures it adds).
     *
     * @return array{volume: array<string, mixed>, time: array<string, mixed>, quality: array<string, mixed>, checks: array<string, int>}
     */
    public function figures(?array $scope, int $ackThreshold, ?array $recordedThresholds = null): array
    {
        $qty = static fn (int $m): float => $m / 1000;   // as Quantity returns it (a float, also when whole)
        $stats = [];
        foreach ($this->t as $k => $m) {
            if ($this->timed !== null) {
                $stats[$k] = isset($this->timed[$k]) ? DurationStats::ofCounts($m['c'], $m['x'], $m['o']) : null;

                continue;
            }
            $stats[$k] = DurationStats::ofCounts($m['c'], $m['x'], $m['o']);
            if ($m['s'] !== []) {
                $byStation = $m['s'];
                ksort($byStation);
                $stats[$k]['by_station'] = array_map(static fn ($s) => DurationStats::ofCounts($s['c'], $s['x'], $s['o']), $byStation);
            }
        }
        $customer = [];
        foreach ($this->customer as $key => $c) {
            $customer[$key] = ['label' => $c['label'], 'linked' => $c['linked'], 'lines' => $c['lines'], 'sent' => $qty($c['sent']),
                'active' => $qty($c['active']), 'cancelled' => $qty($c['cancelled'])];
        }
        ksort($customer);
        $service = array_map(static fn ($sv) => array_map($qty, $sv), $this->service);
        ksort($service);
        $prep = array_map(static fn ($items) => array_map($qty, $items), $this->stationPrep);
        ksort($prep);
        foreach ($prep as &$v) {
            ksort($v);
        }
        unset($v);
        $bases = $this->bases;
        ksort($bases);
        $stationCounts = $this->stationCounts;
        ksort($stationCounts);
        $status = $this->status;
        ksort($status);
        $q = $this->q;
        $n = $this->n;
        $rate = static fn (int $num, int $den) => ['numerator' => $num, 'denominator' => $den, 'rate' => $den > 0 ? round($num / $den, 4) : null];

        return [
            'volume' => [
                'V1_bills' => count($this->bills),
                'V2_sends' => $n['sends'],
                'V2a_sends_observed_late' => $n['sends_late'],
                'V2b_sends_without_send_time' => null,   // window-level: set by KitchenMetrics
                'V3_order_lines' => $n['items'],
                'V3a_order_lines_partly_visible' => $n['partial'],
                'V3b_follower_lines' => $scope === null ? $n['followers'] : null,
                'V3c_void_send_lines' => $scope === null ? $n['void_lines'] : null,
                'V4_station_work_items' => ['by_station' => $stationCounts, 'excluded' => $this->excludedReqs],
                'V5_customer_quantity' => $customer,
                'V6_station_preparation_quantity' => $prep,
                'V7_station_status' => $status,
                'V8_service_quantity' => $service,
                'V9_service_modes' => $this->modes,
                'V10_order_completion' => ['completed' => $n['o_completed'], 'outstanding' => $n['o_outstanding'], 'cancelled' => $n['o_cancelled'],
                    'not_determinable' => $n['o_undetermined'], 'without_items' => $n['o_empty']]
                    + $rate($n['o_completed'], $n['o_completed'] + $n['o_outstanding'])
                    + ['basis' => 'sends; an order is completed when every live item is fully served as recorded'],
            ],
            'time' => $stats,
            'quality' => [
                'Q1_ack_compliance' => $rate($q['ack_ok'], $q['ack_ok'] + $q['ack_late'] + $q['ack_overdue_open']) + ($recordedThresholds === null
                    ? ['threshold_seconds' => $ackThreshold, 'threshold_basis' => 'report parameter (not the threshold in force when the work was done)',
                        'late' => $q['ack_late'], 'overdue_open' => $q['ack_overdue_open']]
                    : ['threshold_seconds' => null, 'threshold_basis' => $recordedThresholds['history']
                        ? 'thresholds in force at the station when the work became eligible (setting history; defaults from the current configuration)'
                        : 'reference target: the configured defaults (no setting history available)',
                        'late' => $q['ack_late'], 'overdue_open' => $q['ack_overdue_open'], 'within_warning' => $q['ack_in_warning'],
                        'acknowledged' => $q['ack_ok'] + $q['ack_late'], 'thresholds' => $recordedThresholds]),
                'Q2_preparation_completion' => $rate($q['prep_ready'], $q['prep_all']) + ['excluded' => ['not_observed_live' => $q['prep_not_live']]],
                'Q3_collection_completion' => $rate($q['coll_done'], $q['coll_all'])
                    + ['excluded' => ['not_observed_live' => $q['coll_x_not_observed_live'], 'observation_only' => $q['coll_x_observation_only']]],
                'Q4_serving_completion' => $rate($q['serve_done'], $q['serve_all'])
                    + ['excluded' => ['not_observed_live' => $q['serve_x_not_observed_live'], 'observation_only' => $q['serve_x_observation_only']]],
                'Q5_cancellation' => $rate($q['lines_cancelled'], $q['lines_all']) + ['partly_cancelled_lines' => $q['lines_partly']],
                'Q7_recovery_requests' => $rate($q['rec_attempts'], $n['sends']) + ['handed_off' => $q['rec_handed'], 'outcome_unknown' => $q['rec_unknown']],
                'Q8_recovery_receipt_reported' => $rate($q['rec_reported'], $q['rec_handed']) + ['evidence' => 'staff statement (not printer confirmation)'],
                'Q11_high_confidence_matching' => $rate($q['high'], $n['items'] - $n['partial']) + ['linked' => $q['linked']],
                'Q13_handler_attribution_basis' => $bases,
            ],
            'checks' => [
                'R1_stage_identity_breaks' => $n['breaks'],
                'R2_inconsistent_service_counters' => $n['negative'],
                'R3_service_counter_replay_mismatches' => $n['mismatch'],
            ],
        ];
    }

    /** A plain array of the components (no memo), to store or compare a state. */
    public function toArray(): array
    {
        if ($this->timed !== null) {
            throw new \LogicException('A timing projection is never stored: it holds only some durations.');
        }

        return ['bills' => array_keys($this->bills), 'n' => $this->n, 'customer' => $this->customer, 'station_prep' => $this->stationPrep,
            'station_counts' => $this->stationCounts, 'status' => $this->status, 'excluded_reqs' => $this->excludedReqs, 'service' => $this->service,
            'modes' => $this->modes, 'bases' => $this->bases, 't' => $this->t, 'q' => $this->q];
    }

    public static function fromArray(array $a): self
    {
        $s = new self();
        $s->bills = array_fill_keys(array_map('intval', $a['bills']), true);
        $s->n = array_map('intval', $a['n']) + $s->n;
        $s->customer = $a['customer'];
        $s->stationPrep = self::intKeys($a['station_prep']);
        $s->stationCounts = self::intKeys($a['station_counts']);
        $s->status = self::intKeys($a['status']);
        $s->excludedReqs = $a['excluded_reqs'];
        $s->service = $a['service'];
        $s->modes = $a['modes'];
        $s->bases = $a['bases'];
        foreach ($a['t'] as $k => $m) {
            $s->t[$k] = ['c' => self::intKeys($m['c']), 'x' => $m['x'], 'o' => (int) $m['o'], 's' => []];
            foreach ($m['s'] as $sk => $st) {
                $s->t[$k]['s'][(int) $sk] = ['c' => self::intKeys($st['c']), 'x' => $st['x'], 'o' => (int) $st['o']];
            }
        }
        $s->q = $a['q'] + $s->q;

        return $s;
    }

    private static function intKeys(array $a): array
    {
        $out = [];
        foreach ($a as $k => $v) {
            $out[(int) $k] = $v;
        }

        return $out;
    }

    /** @param array<array-key, int> $into */
    private static function addMap(array &$into, array $from): void
    {
        foreach ($from as $k => $v) {
            $into[$k] = ($into[$k] ?? 0) + $v;
        }
    }
}
