<?php

namespace App\Services\Kitchen\Analytics;

use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Expo\Coordination;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The kitchen analytics calculations (analytics-metric-dictionary.md). Read-only, application database only, never
 * Quinos; no cache, no write, no lock. Every figure carries the metric id of the dictionary (V = volume, T = time,
 * Q = quality, A = activity) so a report cell can always be traced to its definition. ONE calculation service for the
 * dashboard, the reports, the XLSX exports and the investigation views (analytics-architecture.md, section 13).
 *
 * cohort()   the sends of the window (by Quinos send time, or by the Quinos business date of the bill at send) and
 *            everything that happened to them up to asOf;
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
 *
 * Phase 6C.1A: the cohort figures are built from an additive state (CohortState: counts, integer quantity sums, sets
 * and duration frequency maps), filled from plain rows in chunks. A state per day merges exactly into the state of a
 * period (cohortByDay(), fromStates()), which is what a daily summary would store. The figures are identical to the
 * Phase 6C.1 calculation (phase6c1a-implementation.md, reconciliation; intentional differences listed there).
 */
final class KitchenMetrics
{
    /** The exception events that set a status (ExceptionRecorder, ExceptionWorkflow): the status history. */
    public const STATUS_EVENTS = ['created', 'status_changed', 'reopened', 'auto_cleared'];

    public function __construct(private readonly AnalyticsDataset $data)
    {
    }

    /**
     * @param array{scope?: list<int>|null, filter?: AnalyticsFilter|null, ack_threshold_seconds?: int, ack_thresholds?: AckThresholds|null, clock_tolerance_seconds?: int} $opt
     * @return array<string, mixed>
     */
    public function cohort(AnalyticsWindow $w, array $opt = []): array
    {
        return $this->fromStates($w, $opt, $this->states($w, $opt, false));
    }

    /**
     * The cohort state of each HOUR of each day of the window, from ONE pass over the facts (Phase 6C.2, the dashboard):
     * key "Y-m-d|HH", the day as in cohortByDay() and HH the Asia/Jakarta clock hour of the Quinos send time ("na" when a
     * business-basis send has no send time). Merging the states of a day gives that day's state, and merging all of them
     * gives the window's (exact: CohortState::merge()).
     *
     * @return array<string, CohortState> ascending
     */
    public function cohortByHour(AnalyticsWindow $w, array $opt = []): array
    {
        $states = $this->states($w, $opt, true, true);
        ksort($states);

        return $states;
    }

    /**
     * The cohort state of each day of the window: the send date (cohort basis, by the window's day start) or the Quinos
     * business date (business basis). Days without sends are absent.
     *
     * @return array<string, CohortState> Y-m-d => state, ascending
     */
    public function cohortByDay(AnalyticsWindow $w, array $opt = []): array
    {
        $states = $this->states($w, $opt, true);
        ksort($states);

        return $states;
    }

    /**
     * The cohort figures of the window from states (one, or one per day: they merge exactly). The window-level figures
     * (sends without a send time or without a business date) are read for the window itself.
     *
     * @param iterable<CohortState> $states built with the same asOf, scope and parameters as $opt
     */
    public function fromStates(AnalyticsWindow $w, array $opt, iterable $states): array
    {
        $scope = $opt['scope'] ?? null;
        $filter = $opt['filter'] ?? null;
        // A station scope, an item-level filter or a report filter (option 'restricted', Phase 6C.3) restricts the items:
        // the whole-kitchen figures are then null.
        $restricted = $scope !== null || ($filter?->restrictsItems() ?? false) || (bool) ($opt['restricted'] ?? false);
        $total = new CohortState();
        foreach ($states as $s) {
            $total->merge($s);
        }
        $window = $w->describe() + ['scope' => $scope];
        if ($filter !== null && ! $filter->isEmpty()) {
            $window['filter'] = $filter->describe();
        }
        $out = ['window' => $window] + $total->figures($restricted ? ($scope ?? []) : null, $this->ackThreshold($opt), $this->recordedThresholds($opt));
        $out['volume']['V2b_sends_without_send_time'] = $restricted ? null : $this->data->undatedSends($w, $filter);
        if ($w->basis === AnalyticsWindow::BUSINESS) {
            // Never placed on a business date: disclosed with the figures (null for a restricted view: it would describe
            // sends at stations the viewer cannot see).
            $out['volume']['V2c_sends_without_business_date'] = $restricted ? null : $this->data->sendsWithoutBusinessDate($w, $filter);
        }

        return ['window' => $out['window'], 'volume' => $out['volume'], 'time' => $out['time'], 'quality' => $out['quality'], 'checks' => $out['checks']];
    }

    /** @return array<string, CohortState> */
    private function states(AnalyticsWindow $w, array $opt, bool $byDay, bool $byHour = false): array
    {
        $scope = $opt['scope'] ?? null;
        $filter = $opt['filter'] ?? null;
        $ctx = ['asOf' => $w->asOfTimestamp(), 'ack' => $this->ackThreshold($opt), 'thresholds' => $opt['ack_thresholds'] ?? null, 'tolerance' => (int) ($opt['clock_tolerance_seconds'] ?? 60),
            'clocks' => $this->clocks($w), 'scoped' => $scope !== null || ($filter?->restrictsItems() ?? false)];
        $states = [];
        $dayOf = [];
        $hourOf = [];
        // Stored times are in the application timezone: when that is Asia/Jakarta, the WIB clock hour is the stored hour.
        $wibStored = config('app.timezone') === AnalyticsWindow::TIMEZONE;
        foreach ($this->data->cohort($w, $scope, $filter) as $chunk) {
            $bySend = [];
            foreach ($chunk['items'] as $f) {
                $bySend[$f['order_id']][] = $f;
            }
            $recovery = $this->recovery(array_column($chunk['sends'], 'id'), $w, $scope);
            foreach ($chunk['sends'] as $s) {
                $day = '';
                if ($byDay) {
                    // The day of a send: its business date, or its send date counted from the window's day start
                    // (the same for every second of a minute, so computed once per minute).
                    $day = $w->basis === AnalyticsWindow::BUSINESS ? (string) $s['business_date']
                        : ($dayOf[substr($s['send_at'], 0, 16)] ??= $w->operationalDate(substr($s['send_at'], 0, 16) . ':00'));
                    if ($byHour) {
                        $day .= '|' . match (true) {
                            $s['send_at'] === null => 'na',
                            $wibStored => substr($s['send_at'], 11, 2),
                            default => $hourOf[substr($s['send_at'], 0, 16)] ??= Carbon::parse(substr($s['send_at'], 0, 16) . ':00',
                                config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('H'),
                        };
                    }
                }
                ($states[$day] ??= new CohortState())->addSend($s, $bySend[$s['id']] ?? [], $ctx, $recovery[$s['id']] ?? null);
            }
            if (count($dayOf) > 20000) {
                $dayOf = [];
                $hourOf = [];
            }
        }

        return $states;
    }

    /**
     * Phase 6C.3 (Kitchen Reports, phase6c3-implementation.md): the cohort state of each GROUP of the window's facts,
     * from ONE pass, with the same facts, rules and context as cohort(). The reports use it for their breakdowns (by
     * item, category, terminal, a bill...) so every report figure is a KitchenMetrics figure: nothing is re-derived.
     *
     *  - $prepare (optional) is called once per chunk of facts before grouping, so a caller can batch its own lookups
     *    (labels, report filters): never one query per row;
     *  - $groups receives each send with its facts and returns group key => the send's facts in that group. A fact may be
     *    in several groups (a report choosing so states it); a fact left out of every group is not counted; a send with no
     *    group is not counted. One group holding every fact gives exactly the figures of cohort() (tested).
     *
     * Option 'restricted' (bool): the caller keeps only some facts (a report filter), so the whole-kitchen figures that
     * cannot be attributed to facts (V3b, V3c) are null, as under a station scope or an item-level filter.
     *
     * @param callable(array $send, list<array<string, mixed>> $facts): array<string, list<array<string, mixed>>> $groups
     * @param callable(array $chunk): void|null $prepare
     * @param \Closure(string $key): CohortState|null $make the state of a new group (Phase 6D: a timing projection for
     *     breakdown rows that show only some durations, CohortState::timing()); default a complete state
     * @return array<string, CohortState> in the order the groups were first seen
     */
    public function cohortGroups(AnalyticsWindow $w, array $opt, callable $groups, ?callable $prepare = null, ?\Closure $make = null): array
    {
        $make ??= static fn (string $key): CohortState => new CohortState();
        $scope = $opt['scope'] ?? null;
        $filter = $opt['filter'] ?? null;
        $ctx = ['asOf' => $w->asOfTimestamp(), 'ack' => $this->ackThreshold($opt), 'thresholds' => $opt['ack_thresholds'] ?? null, 'tolerance' => (int) ($opt['clock_tolerance_seconds'] ?? 60),
            'clocks' => $this->clocks($w), 'scoped' => $scope !== null || ($filter?->restrictsItems() ?? false) || (bool) ($opt['restricted'] ?? false)];
        $states = [];
        foreach ($this->data->cohort($w, $scope, $filter) as $chunk) {
            if ($prepare !== null) {
                $prepare($chunk);
            }
            $bySend = [];
            foreach ($chunk['items'] as $f) {
                $bySend[$f['order_id']][] = $f;
            }
            $recovery = $this->recovery(array_column($chunk['sends'], 'id'), $w, $scope);
            foreach ($chunk['sends'] as $s) {
                foreach ($groups($s, $bySend[$s['id']] ?? []) as $key => $facts) {
                    ($states[(string) $key] ??= $make((string) $key))->addSend($s, $facts, $ctx, $recovery[$s['id']] ?? null);
                }
            }
        }

        return $states;
    }

    /**
     * Phase 6C.3: multi-station coordination of a window (analytics-metric-dictionary.md, X1-X3). One logical item is
     * counted ONCE however many stations prepare it; its station work is counted per station in V4, never added to it.
     *
     *  - X1 multi-station items: live, fully visible items with counted requirements at two or more real stations;
     *    items only partly visible under a scope are counted apart (their other stations are not described);
     *  - X2 readiness spread: first station ready → last station ready of an X1 item, when every station records
     *    preparation and is fully ready as of asOf. A station that records acknowledgement only (or observation) has no
     *    readiness: excluded `readiness_not_tracked`, never treated as zero. Not yet ready everywhere: outstanding.
     *    A corrected requirement: excluded `corrected`;
     *  - X3 station combinations: X1 items by their set of stations (station keys, ascending).
     *
     * @param callable(array $send, list<array<string, mixed>> $facts): list<array<string, mixed>>|null $keep report filter (facts kept)
     * @param callable(array $chunk): void|null $prepare
     * @return array{X1_multi_station_items: int, X1a_partly_visible_items: int, X2_readiness_spread: array<string, mixed>, X3_station_combinations: array<string, int>,
     *     states: array{multi?: CohortState, single?: CohortState}}
     */
    public function coordination(AnalyticsWindow $w, array $opt, ?callable $keep = null, ?callable $prepare = null): array
    {
        $asOf = $w->asOfTimestamp();
        $counts = [];
        $excluded = [];
        $outstanding = 0;
        $multi = 0;
        $partly = 0;
        $combos = [];
        $states = $this->cohortGroups($w, $opt, function (array $s, array $facts) use ($keep, $asOf, &$counts, &$excluded, &$outstanding, &$multi, &$partly, &$combos) {
            $facts = $keep === null ? $facts : $keep($s, $facts);
            $out = [];
            foreach ($facts as $f) {
                $stations = [];
                foreach ($f['requirements'] as $r) {
                    if ($r['counted'] && $r['station_key'] > 0) {
                        $stations[$r['station_key']][] = $r;
                    }
                }
                $isMulti = count($stations) >= 2;
                $out[$isMulti ? 'multi' : 'single'][] = $f;
                if (! $isMulti || $f['active_m'] <= 0) {
                    continue;
                }
                if ($f['visibility'] !== 'full') {
                    $partly++;
                    continue;
                }
                $multi++;
                $keys = array_keys($stations);
                sort($keys);
                $combos[implode('+', $keys)] = ($combos[implode('+', $keys)] ?? 0) + 1;
                $ready = [];
                $reason = null;
                foreach ($stations as $reqs) {
                    foreach ($reqs as $r) {
                        if (! $r['tracked']) {
                            $reason ??= 'readiness_not_tracked';
                        } elseif ($r['corrected']) {
                            $reason ??= 'corrected';
                        } elseif ($r['ready_at'] === null || strtotime($r['ready_at']) > $asOf) {
                            $reason ??= 'outstanding';
                        } else {
                            $ready[] = strtotime($r['ready_at']);
                        }
                    }
                }
                if ($reason === 'outstanding') {
                    $outstanding++;
                } elseif ($reason !== null) {
                    $excluded[$reason] = ($excluded[$reason] ?? 0) + 1;
                } else {
                    $d = max($ready) - min($ready);
                    $counts[$d] = ($counts[$d] ?? 0) + 1;
                }
            }

            return $out;
        }, $prepare);
        ksort($combos);

        return ['X1_multi_station_items' => $multi, 'X1a_partly_visible_items' => $partly,
            'X2_readiness_spread' => DurationStats::ofCounts($counts, $excluded, $outstanding), 'X3_station_combinations' => $combos, 'states' => $states];
    }

    /**
     * The dictionary figures of one state built by cohortGroups() (or merged from several), with the same thresholds and
     * scope rules as cohort(); without the window-level figures (V2b, V2c), which describe no group.
     *
     * @return array{volume: array<string, mixed>, time: array<string, mixed>, quality: array<string, mixed>, checks: array<string, int>}
     */
    public function groupFigures(CohortState $state, array $opt): array
    {
        $scope = $opt['scope'] ?? null;
        $filter = $opt['filter'] ?? null;
        $restricted = $scope !== null || ($filter?->restrictsItems() ?? false) || (bool) ($opt['restricted'] ?? false);
        $f = $state->figures($restricted ? ($scope ?? []) : null, $this->ackThreshold($opt), $this->recordedThresholds($opt));
        $f['volume']['V2b_sends_without_send_time'] = null;

        return $f;
    }

    private function ackThreshold(array $opt): int
    {
        return (int) ($opt['ack_threshold_seconds'] ?? config('kitchen.monitor.ack.overdue_seconds', 300));
    }

    /**
     * Option ack_thresholds (an AckThresholds): Q1 is judged per requirement against the thresholds in force at its
     * station when it became eligible, and reports the warning band. Without it, Q1 uses one report parameter.
     */
    private function recordedThresholds(array $opt): ?array
    {
        $t = $opt['ack_thresholds'] ?? null;

        return $t instanceof AckThresholds ? $t->describe(($opt['scope'] ?? null)) : null;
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
        // Aggregated in the database by event and item (Phase 6C.1A): one row per event and item, not per service line, so
        // memory stays flat on long ranges. The item of a service line is its line's FIRST item link by id (the rule of
        // the cohort facts), as integer thousandths so the sum is exact on every driver.
        $first = 'SELECT MIN(k2.id) FROM kitchen_line_links k2 WHERE k2.source_line_id = l.id AND k2.link_kind = ? AND k2.state <> ?';
        $events = $db->table('kitchen_service_events as e')->leftJoin('kitchen_service_lines as sl', 'sl.id', '=', 'e.service_line_id')
            ->leftJoin('kitchen_source_lines as l', 'l.id', '=', 'sl.source_line_id')
            ->leftJoin('kitchen_line_links as k', fn ($j) => $j->whereRaw("k.id = ({$first})", ['item', 'rejected']))
            ->leftJoin('kitchen_sales_line_snapshots as s', 's.id', '=', 'k.sales_line_snapshot_id')
            ->where('e.created_at', '>=', $from)->where('e.created_at', '<', $to)
            ->whereIn('e.event', ['collected', 'served', 'handed_over', 'served_direct', 'returned', 'return_released', 'return_withdrawn'])
            ->groupBy('e.event', 's.quinos_item_id', 'l.description', DB::raw('CASE WHEN l.id IS NULL THEN 1 ELSE 0 END'))
            ->selectRaw('e.event AS event, s.quinos_item_id AS item, l.description AS description, CASE WHEN l.id IS NULL THEN 1 ELSE 0 END AS orphan,'
                . ' SUM(ROUND(e.quantity * 1000)) AS qm, COUNT(*) AS n')->get();
        $milli = [];
        $byEvent = [];
        foreach ($events as $e) {
            $k = (int) $e->orphan === 1 ? 'unknown' : ($e->item ? 'item:' . (int) $e->item : 'text:' . trim((string) $e->description));
            $milli[$k][$e->event] = ($milli[$k][$e->event] ?? 0) + (int) round((float) $e->qm);
            $byEvent[$e->event] = ($byEvent[$e->event] ?? 0) + (int) $e->n;
        }
        $byItem = array_map(static fn ($ev) => array_map(static fn (int $m): float => $m / 1000, $ev), $milli);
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

    // ── Phase 6C.2 window figures (whole kitchen; offered only with every station in scope) ───────

    /**
     * Q6 and Q6b by operational day of the window (Q6 by subject_at, Q6b by reported_at, the dates of their window
     * definitions). Two separate series, never added together: Q6 is system-detected, Q6b a staff statement. A bill counts
     * once per day; a bill with records missing on two days counts on both (the window figure Q6 counts it once).
     *
     * @return array<string, array{Q6_bills_with_missing_records: int, Q6b_staff_reported_incidents: int}> every day of the window, ascending
     */
    public function oversightByDay(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->fromString();
        $to = $w->toString();
        $asOf = $w->asOfString();
        $out = [];
        for ($d = $w->firstDate; $d <= $w->lastDate; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $out[$d] = ['Q6_bills_with_missing_records' => 0, 'Q6b_staff_reported_incidents' => 0];
        }
        $live = fn () => $db->table('kitchen_exceptions')->whereNull('merged_into_id')->where('created_at', '<=', $asOf);
        $bills = [];
        foreach ((clone $live())->whereIn('code', Coordination::MISSING_RECORD_CODES)->whereNotIn('status', ['rejected', 'auto_cleared'])
            ->where('subject_at', '>=', $from)->where('subject_at', '<', $to)->whereNotNull('quinos_sales_id')->get(['subject_at', 'quinos_sales_id']) as $e) {
            $bills[$w->operationalDate(substr((string) $e->subject_at, 0, 19))][(int) $e->quinos_sales_id] = true;
        }
        foreach ($bills as $d => $set) {
            if (isset($out[$d])) {
                $out[$d]['Q6_bills_with_missing_records'] = count($set);
            }
        }
        foreach ((clone $live())->where('origin', 'manual')->where('reported_at', '>=', $from)->where('reported_at', '<', $to)->pluck('reported_at') as $at) {
            $d = $w->operationalDate(substr((string) $at, 0, 19));
            if (isset($out[$d])) {
                $out[$d]['Q6b_staff_reported_incidents']++;
            }
        }

        return $out;
    }

    /**
     * Q14: exceptions first observed in the window, by code, with how many are still active NOW and how many were
     * active at the END of the period (min(window end, asOf)). Grouping records (bursts, probable causes) are not
     * exceptions of their own and are left out, as on the Operations Overview.
     *
     * The status at the period end is rebuilt from the append-only status events (kitchen_exception_events: created,
     * status_changed, reopened, auto_cleared; acceptance refinement 6). It is shown only when the events are proven
     * complete for every exception counted: replaying them to now must give the stored status of each one
     * (statusHistoryCheck()). Otherwise active_at_end is null and only the current status is shown, labelled.
     *
     * @return array{by_code: array<string, array{title: string, total: int, active_now: int, active_at_end: ?int}>, total: int, status_basis: string, history: array}
     */
    public function exceptionsByCode(AnalyticsWindow $w): array
    {
        $rows = $this->data->db()->table('kitchen_exceptions')->whereNull('merged_into_id')->where('created_at', '<=', $w->asOfString())
            ->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)->where('first_observed_at', '>=', $w->fromString())->where('first_observed_at', '<', $w->toString())
            ->orderBy('id')->get(['id', 'code', 'status']);
        $ids = array_map(static fn ($r) => (int) $r->id, $rows->all());
        $check = $this->statusHistoryCheck($ids);
        $end = min($w->toString(), date('Y-m-d H:i:s', $w->asOfTimestamp() + 1));
        $atEnd = $check['proven'] ? $this->exceptionStatusesAt($ids, $end) : null;
        $by = [];
        foreach ($rows as $r) {
            $c = &$by[$r->code];
            $c ??= ['title' => ExceptionCatalogue::title((string) $r->code), 'total' => 0, 'active_now' => 0, 'active_at_end' => $atEnd === null ? null : 0];
            $c['total']++;
            $c['active_now'] += in_array($r->status, ExceptionCatalogue::ACTIVE, true) ? 1 : 0;
            if ($atEnd !== null) {
                $c['active_at_end'] += in_array($atEnd[(int) $r->id] ?? null, ExceptionCatalogue::ACTIVE, true) ? 1 : 0;
            }
            unset($c);
        }
        uasort($by, static fn ($a, $b) => [$b['total'], $a['title']] <=> [$a['total'], $b['title']]);

        return ['by_code' => $by, 'total' => array_sum(array_column($by, 'total')), 'history' => $check + ['period_end' => $end],
            'status_basis' => $atEnd !== null ? 'active at period end: rebuilt from the status events (replay verified); active now: current status'
                : 'active now: current status only (the status events could not be verified for every exception)'];
    }

    /**
     * The status of each exception at a moment (strictly before $before), from its last status event. An exception with
     * no status event before then did not exist yet (absent from the result).
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function exceptionStatusesAt(array $ids, string $before): array
    {
        $out = [];
        $db = $this->data->db();
        foreach (array_chunk($ids, 500) as $chunk) {
            $last = $db->table('kitchen_exception_events')->whereIn('exception_id', $chunk)->whereIn('event', self::STATUS_EVENTS)
                ->where('created_at', '<', $before)->groupBy('exception_id')->selectRaw('MAX(id)');
            foreach ($db->table('kitchen_exception_events')->whereIn('id', $last)->get(['exception_id', 'to_value']) as $e) {
                $out[(int) $e->exception_id] = (string) $e->to_value;
            }
        }

        return $out;
    }

    /**
     * Whether the status events are complete for these exceptions: each has a 'created' event, every status event
     * starts from the previous one's status, and the replay ends at the stored status. Read-only, two queries a chunk.
     *
     * @param list<int> $ids
     * @return array{checked: int, consistent: int, mismatched: int, proven: bool}
     */
    public function statusHistoryCheck(array $ids): array
    {
        $db = $this->data->db();
        $ok = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $stored = $db->table('kitchen_exceptions')->whereIn('id', $chunk)->pluck('status', 'id')->all();
            $state = [];
            $broken = [];
            foreach ($db->table('kitchen_exception_events')->whereIn('exception_id', $chunk)->whereIn('event', self::STATUS_EVENTS)
                ->orderBy('exception_id')->orderBy('id')->get(['exception_id', 'event', 'from_value', 'to_value']) as $e) {
                $x = (int) $e->exception_id;
                if ($e->event === 'created' ? array_key_exists($x, $state) : ($state[$x] ?? null) !== $e->from_value) {
                    $broken[$x] = true;
                }
                $state[$x] = $e->to_value;
            }
            foreach ($stored as $id => $status) {
                $ok += ! isset($broken[$id]) && ($state[$id] ?? null) === $status ? 1 : 0;
            }
        }

        return ['checked' => count($ids), 'consistent' => $ok, 'mismatched' => count($ids) - $ok, 'proven' => $ok === count($ids)];
    }

    /**
     * A8: recovery attempts requested in the window (activity basis, by requested_at), by the station of their case
     * (the station at send time), with how many are recorded as outcome unknown as of asOf. A station scope keeps only
     * its stations: each attempt belongs to exactly one station, so no other station is described.
     *
     * @param list<int>|null $scope
     * @return array<int, array{requested: int, outcome_unknown: int}> station key => counts
     */
    public function recoveryByStation(AnalyticsWindow $w, ?array $scope = null): array
    {
        $asOf = $w->asOfString();
        $to = min($w->toString(), date('Y-m-d H:i:s', $w->asOfTimestamp() + 1));
        $q = $this->data->db()->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
            ->where('a.requested_at', '>=', $w->fromString())->where('a.requested_at', '<', $to);
        if ($scope !== null) {
            $q->whereIn('c.station_key', $scope === [] ? [-1] : $scope);
        }
        $out = [];
        foreach ($q->groupBy('c.station_key')->selectRaw('c.station_key AS s, COUNT(*) AS n,'
            . ' SUM(CASE WHEN a.outcome_unknown_at IS NOT NULL AND a.outcome_unknown_at <= ? THEN 1 ELSE 0 END) AS unknown', [$asOf])->get() as $r) {
            $out[(int) $r->s] = ['requested' => (int) $r->n, 'outcome_unknown' => (int) $r->unknown];
        }
        ksort($out);

        return $out;
    }

    /**
     * Q10b: the monitoring interruptions inside the elapsed window, per stream: the stretches not covered by any coverage
     * period (an open period runs to the stream's last success, as in Q10). A stream with no period at all is one
     * interruption over the whole elapsed window. Their total equals the elapsed window less Q10's covered seconds.
     *
     * @return array<string, list<array{from: string, to: string, seconds: int}>> stream => interruptions (application timezone)
     */
    public function interruptions(AnalyticsWindow $w, array $streams): array
    {
        $from = $w->from->getTimestamp();
        $end = min($w->to->getTimestamp(), $w->asOfTimestamp());
        $spans = array_fill_keys($streams, []);
        foreach ($this->coverageSpans($w) as $stream => $list) {
            $spans[$stream] = $list;
        }
        $fmt = static fn (int $t) => date('Y-m-d H:i:s', $t);
        $out = [];
        foreach ($spans as $stream => $list) {
            usort($list, static fn ($x, $y) => $x[0] <=> $y[0]);
            $gaps = [];
            $cursor = $from;
            foreach ($list as [$a, $b]) {
                if ($a > $cursor && $b > $a) {
                    $gaps[] = ['from' => $fmt($cursor), 'to' => $fmt($a), 'seconds' => $a - $cursor];
                }
                $cursor = max($cursor, $b);
            }
            if ($end > $cursor) {
                $gaps[] = ['from' => $fmt($cursor), 'to' => $fmt($end), 'seconds' => $end - $cursor];
            }
            $out[$stream] = $gaps;
        }
        ksort($out);

        return $out;
    }

    /**
     * L1-L7: the CURRENT position, for management attention (Phase 6C.2). Never a figure of the selected period: it is
     * read as of $now over the sends of yesterday and today (Asia/Jakarta), the live working horizon, from the same
     * cohort facts as every cohort figure. Station-level figures follow the scope (a requirement outside it is not
     * described; an item-level stage needs every station of the item visible, as in the cohort figures). The exception
     * figures (L1, L2) have no station and are null under a scope. A pending requirement whose timing could not be
     * observed (outside monitoring coverage, or unavailable) is never presented as awaiting acknowledgement: it is
     * counted as an excluded historical record.
     *
     * Work older than the horizon is not cleared by it: 'earlier' counts the station work sent before yesterday that was
     * never acknowledged (L8, current status), and the earlier-work view lists the outstanding sends before the horizon.
     *
     * @param list<int>|null $scope
     * @return array<string, mixed>
     */
    public function attention(?array $scope = null, ?string $now = null, int $limit = 10, ?AckThresholds $thresholds = null): array
    {
        $nowC = $now !== null ? Carbon::parse($now, AnalyticsWindow::TIMEZONE) : Carbon::now(AnalyticsWindow::TIMEZONE);
        $today = $nowC->copy()->setTimezone(AnalyticsWindow::TIMEZONE)->format('Y-m-d');
        $w = AnalyticsWindow::days(Carbon::parse($today, AnalyticsWindow::TIMEZONE)->subDay()->format('Y-m-d'), $today, AnalyticsWindow::COHORT, $nowC->toIso8601String());
        $at = $w->asOfString();
        $work = $this->outstandingWork($w, $scope, $limit, $thresholds);
        $db = $this->data->db();
        $whole = $scope === null;
        $active = fn () => $db->table('kitchen_exceptions')->whereNull('merged_into_id')->whereIn('status', ExceptionCatalogue::ACTIVE)
            ->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)->where('created_at', '<=', $at);
        $incidents = $whole ? (clone $active())->where('origin', 'manual')->orderBy('reported_at')->orderBy('id')->limit($limit)
            ->get(['id', 'reference', 'incident_category', 'status', 'reported_at', 'quinos_sales_id'])
            ->map(fn ($e) => ['id' => (int) $e->id, 'reference' => $e->reference, 'category' => $e->incident_category, 'status' => $e->status,
                'reported_at' => $e->reported_at === null ? null : substr((string) $e->reported_at, 0, 19), 'quinos_sales_id' => $e->quinos_sales_id === null ? null : (int) $e->quinos_sales_id])->all() : null;
        $unknown = $db->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
            ->where('a.status', 'outcome_unknown')->where('a.requested_at', '<=', $at);
        if (! $whole) {
            $unknown->whereIn('c.station_key', $scope === [] ? [-1] : $scope);
        }

        return [
            'as_of' => $at,
            'horizon' => ['from' => $w->fromString(), 'definition' => 'sends of yesterday and today (Asia/Jakarta), as of now'],
            'L1_open_exceptions' => $whole ? (clone $active())->count() : null,
            'L2_unresolved_incidents' => $whole ? ['count' => (clone $active())->where('origin', 'manual')->count(), 'oldest' => $incidents] : null,
            'L3_recovery_outcome_unknown' => ['count' => (clone $unknown)->count(), 'oldest' => (clone $unknown)->orderBy('a.requested_at')->orderBy('a.id')->limit($limit)
                ->get(['a.id', 'a.reference', 'a.requested_at', 'c.station_key', 'c.quinos_sales_id_at_send'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'reference' => $r->reference, 'requested_at' => substr((string) $r->requested_at, 0, 19),
                    'station_key' => (int) $r->station_key, 'quinos_sales_id' => $r->quinos_sales_id_at_send === null ? null : (int) $r->quinos_sales_id_at_send])->all()],
        ] + $work + ['earlier' => $this->earlierUnacknowledged($w->fromString(), $scope)];
    }

    /**
     * L4-L7 for the sends of a window, as of its asOf (the current position when asOf is now): awaiting acknowledgement
     * (against the CURRENT thresholds of each station, as the Live Monitor applies them), ready awaiting collection,
     * collected awaiting service, and the oldest outstanding sends. Used for the live horizon (attention()) and for the
     * earlier-work view (sends before it), so both apply one rule.
     *
     * @param list<int>|null $scope
     * @return array<string, mixed>
     */
    public function outstandingWork(AnalyticsWindow $w, ?array $scope, int $limit = 10, ?AckThresholds $thresholds = null): array
    {
        $at = $w->asOfString();
        // The CURRENT thresholds of each station, as the Live Monitor applies them now (KitchenSettings via AckThresholds).
        $thresholds ??= new AckThresholds($this->data->db());
        $nowTs = strtotime($w->asOfString());
        $ack = ['requirements' => 0, 'orders' => 0, 'warning' => 0, 'overdue' => 0, 'oldest_eligible_at' => null];
        $inForce = [];
        $ready = ['items' => 0, 'orders' => 0, 'oldest_ready_at' => null];
        $inHand = ['items' => 0, 'orders' => 0, 'oldest_collected_at' => null];
        $excluded = 0;
        $outstanding = [];
        $min = static fn (?string $a, ?string $b) => $a === null || ($b !== null && $b < $a) ? $b : $a;
        foreach ($this->data->cohort($w, $scope) as $chunk) {
            $bySend = [];
            foreach ($chunk['items'] as $f) {
                $bySend[$f['order_id']][] = $f;
            }
            foreach ($chunk['sends'] as $s) {
                $facts = $bySend[$s['id']] ?? [];
                $flags = ['ack' => false, 'ready' => false, 'hand' => false];
                foreach ($facts as $f) {
                    $c = $f['service']['counters_m'] ?? CohortState::ZERO_COUNTERS;
                    $owed = $f['active_m'] - $c['served'] - $c['direct'] - $c['withdrawn'];
                    $counted = array_values(array_filter($f['requirements'], static fn ($r) => $r['counted'] && $r['visible']));
                    foreach ($counted as $r) {
                        // Observation Only work owes no acknowledgement (Phase 6C.3 refinement): never awaiting one.
                        if ($r['status'] !== 'pending' || $f['active_m'] <= 0 || $owed <= 0 || $r['mode'] === 'observation') {
                            continue;
                        }
                        if (! in_array($r['timing_basis'], ['observed', 'scheduled'], true)) {
                            $excluded++;
                        } elseif ($r['eligible_at'] !== null && $r['eligible_at'] <= $at) {
                            $ack['requirements']++;
                            $t = $inForce[$r['station_key']] ??= $thresholds->at((int) $r['station_key'], $nowTs);
                            $waited = $nowTs - strtotime($r['eligible_at']);
                            $ack['overdue'] += $waited > $t['overdue'] ? 1 : 0;
                            $ack['warning'] += $waited > $t['warning'] && $waited <= $t['overdue'] ? 1 : 0;
                            $ack['oldest_eligible_at'] = $min($ack['oldest_eligible_at'], $r['eligible_at']);
                            $flags['ack'] = true;
                        }
                    }
                    if ($f['visibility'] !== 'full' || $f['active_m'] <= 0) {
                        continue;
                    }
                    $tracked = array_filter($counted, static fn ($r) => $r['tracked']);
                    $left = $c['collected'] - $c['released'] + $c['direct'];
                    if (in_array($f['service_mode'], ['full', 'takeaway'], true) && $tracked !== [] && $left < $f['active_m'] && $owed > 0
                        && array_filter($tracked, static fn ($r) => $r['status'] !== 'ready') === []) {
                        $ready['items']++;
                        $ready['oldest_ready_at'] = $min($ready['oldest_ready_at'], max(array_column($tracked, 'ready_at')));
                        $flags['ready'] = true;
                    }
                    if ($c['collected'] - $c['served'] - $c['returned'] > 0) {
                        $inHand['items']++;
                        $collectedAt = null;
                        foreach ($f['service']['timeline'] ?? [] as $e) {
                            $collectedAt = $e['event'] === 'collected' ? $e['at'] : $collectedAt;
                        }
                        $inHand['oldest_collected_at'] = $min($inHand['oldest_collected_at'], $collectedAt);
                        $flags['hand'] = true;
                    }
                }
                $ack['orders'] += $flags['ack'] ? 1 : 0;
                $ready['orders'] += $flags['ready'] ? 1 : 0;
                $inHand['orders'] += $flags['hand'] ? 1 : 0;
                if (CohortState::orderOutcome($facts) === 'outstanding') {
                    $stage = match (true) {
                        $flags['hand'] => 'collected, awaiting service',
                        $flags['ready'] => 'ready, awaiting collection',
                        $flags['ack'] => 'awaiting acknowledgement',
                        default => 'in preparation or awaiting service',
                    };
                    $outstanding[] = ['source_order_id' => $s['id'], 'quinos_sales_id' => $s['bill'], 'send_at' => $s['send_at'], 'first_seen_at' => $s['first_seen_at'],
                        'age_seconds' => $s['first_seen_at'] === null ? null : max(0, strtotime($at) - strtotime($s['first_seen_at'])), 'stage' => $stage];
                }
            }
        }
        usort($outstanding, static fn ($a, $b) => [$a['first_seen_at'] ?? '9', $a['source_order_id']] <=> [$b['first_seen_at'] ?? '9', $b['source_order_id']]);
        $outstandingCount = count($outstanding);
        $outstanding = array_slice($outstanding, 0, $limit);
        if ($outstanding !== []) {
            $orders = $this->data->db()->table('kitchen_source_orders')->whereIn('id', array_column($outstanding, 'source_order_id'))
                ->get(['id', 'order_no', 'table_name_at_send', 'type'])->keyBy('id');
            foreach ($outstanding as &$o) {
                $row = $orders[$o['source_order_id']] ?? null;
                $o += ['order_no' => $row?->order_no, 'table' => $row?->table_name_at_send, 'order_type' => $row?->type];
            }
            unset($o);
        }

        return [
            'L4_awaiting_acknowledgement' => $ack + ['thresholds' => $inForce, 'threshold_basis' => $thresholds->fromHistory()
                ? 'current thresholds of each station, as the Live Monitor applies them' : 'reference target: the configured defaults'],
            'L5_ready_awaiting_collection' => $ready,
            'L6_collected_awaiting_service' => $inHand,
            'L7_longest_outstanding' => ['count' => $outstandingCount, 'oldest' => $outstanding],
            'excluded_historical' => ['pending_requirements' => $excluded, 'reason' => 'timing outside monitoring coverage or unavailable: never alerted as awaiting acknowledgement'],
        ];
    }

    /**
     * L8: counted station work sent BEFORE the live horizon and still never acknowledged now (current status of the work
     * item: no replay needed), not cancelled (an active quantity, or not yet reconciled), in scope. Observed timing only;
     * pending work whose timing was outside monitoring coverage is counted apart (never alerted). One query each, no
     * fact building: an indicator that older unresolved work exists, with the earlier-work view for the detail.
     *
     * @param list<int>|null $scope
     * @return array{requirements: int, sends: int, oldest_eligible_at: ?string, not_observed: int, before: string}
     */
    public function earlierUnacknowledged(string $before, ?array $scope): array
    {
        $q = $this->data->db()->table('kitchen_work_items as wi')->join('kitchen_source_orders as o', 'o.id', '=', 'wi.source_order_id')
            ->where('wi.status', 'pending')->where(fn ($r) => $r->whereNull('wi.qty_active_seen')->orWhere('wi.qty_active_seen', '>', 0))
            ->where('wi.assignment', '!=', 'ignored')->where(fn ($r) => $r->whereNull('wi.coord_role')->orWhere('wi.coord_role', '!=', 'observer'))
            // Observation Only work owes no acknowledgement (Phase 6C.3 refinement).
            ->where(fn ($r) => $r->whereNull('wi.workflow_mode')->orWhere('wi.workflow_mode', '!=', 'observation'))
            ->where(fn ($r) => $r->where('o.source_created_at', '<', $before)->orWhere(fn ($n) => $n->whereNull('o.source_created_at')->where('o.first_seen_at', '<', $before)));
        if ($scope !== null) {
            $q->whereIn('wi.station_key', $scope === [] ? [-1] : $scope);
        }
        $row = (clone $q)->whereIn('wi.timing_basis', ['observed', 'scheduled'])
            ->selectRaw('COUNT(*) AS n, COUNT(DISTINCT wi.source_order_id) AS s, MIN(wi.eligible_at) AS oldest')->first();

        return ['requirements' => (int) ($row->n ?? 0), 'sends' => (int) ($row->s ?? 0), 'oldest_eligible_at' => ($row->oldest ?? null) === null ? null : substr((string) $row->oldest, 0, 19),
            'not_observed' => (clone $q)->whereNotIn('wi.timing_basis', ['observed', 'scheduled'])->count(), 'before' => $before];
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

    /**
     * Recovery attempts per send, up to asOf (Q7, Q8): one aggregate query per chunk. Under a station scope only the
     * attempts of cases at stations in scope count (Phase 6C.2): a visible send's recovery at another station is that
     * station's information (analytics-architecture.md, section 8, rule 1).
     *
     * @param list<int> $orderIds
     * @param list<int>|null $scope
     * @return array<int, array{n: int, handed: int, reported: int, unknown: int}>
     */
    private function recovery(array $orderIds, AnalyticsWindow $w, ?array $scope = null): array
    {
        if ($orderIds === [] || $scope === []) {
            return [];
        }
        $asOf = $w->asOfString();
        $out = [];
        $q = $this->data->db()->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
            ->whereIn('c.source_order_id', $orderIds)->where('a.requested_at', '<=', $asOf);
        if ($scope !== null) {
            $q->whereIn('c.station_key', $scope);
        }
        foreach ($q->groupBy('c.source_order_id')
            ->selectRaw('c.source_order_id AS o, COUNT(*) AS n, SUM(CASE WHEN a.handed_off_at IS NOT NULL AND a.handed_off_at <= ? THEN 1 ELSE 0 END) AS handed,'
                . ' SUM(CASE WHEN a.receipt_reported_at IS NOT NULL AND a.receipt_reported_at <= ? THEN 1 ELSE 0 END) AS reported,'
                . ' SUM(CASE WHEN a.outcome_unknown_at IS NOT NULL AND a.outcome_unknown_at <= ? THEN 1 ELSE 0 END) AS unknown', [$asOf, $asOf, $asOf])->get() as $r) {
            $out[(int) $r->o] = ['n' => (int) $r->n, 'handed' => (int) $r->handed, 'reported' => (int) $r->reported, 'unknown' => (int) $r->unknown];
        }

        return $out;
    }

    /** Q10 on its own (the dashboard's basic coverage warning for every viewer reads this, not the whole oversight). */
    public function monitoringCoverage(AnalyticsWindow $w): array
    {
        return $this->coverage($w);
    }

    /** Q10: share of the elapsed window each stream was monitored (coverage periods; an open period runs to the stream's last success). */
    private function coverage(AnalyticsWindow $w): array
    {
        $elapsed = max(0, min($w->to->getTimestamp(), $w->asOfTimestamp()) - $w->from->getTimestamp());
        $out = [];
        foreach ($this->coverageSpans($w) as $stream => $list) {
            $out[$stream] = array_sum(array_map(static fn ($x) => $x[1] - $x[0], $list));
        }

        return ['elapsed_seconds' => $elapsed, 'by_stream' => array_map(fn ($s) => ['covered_seconds' => $s, 'rate' => $elapsed > 0 ? round($s / $elapsed, 4) : null], $out),
            'note' => 'A stream with no period in the window is absent: it was not monitored at all.'];
    }

    /**
     * The coverage periods overlapping the elapsed window, clipped to it (Q10 and Q10b): stream => list of [from, to]
     * timestamps, to >= from (a period with no overlap is kept at zero length: the stream had a period). An open period
     * runs to the stream's last success.
     *
     * @return array<string, list<array{0: int, 1: int}>> ascending by stream
     */
    private function coverageSpans(AnalyticsWindow $w): array
    {
        $db = $this->data->db();
        $from = $w->from->getTimestamp();
        $end = min($w->to->getTimestamp(), $w->asOfTimestamp());
        $last = $db->table('kitchen_collector_state')->pluck('last_success_at', 'stream')->all();
        $out = [];
        foreach ($db->table('kitchen_coverage_periods')->where('covered_from', '<', $w->toString())
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>', $w->fromString()))->orderBy('covered_from')->get() as $p) {
            $a = max($from, strtotime((string) $p->covered_from));
            if ($p->covered_to !== null) {
                $stop = strtotime((string) $p->covered_to);
            } else {
                $stop = isset($last[$p->stream]) ? strtotime((string) $last[$p->stream]) : $a;
            }
            $out[$p->stream][] = [$a, max($a, min($end, $stop))];
        }
        ksort($out);

        return $out;
    }
}
