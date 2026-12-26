<?php

namespace App\Services\Kitchen\Analytics;

use App\Models\Kitchen\Station;
use App\Services\Kitchen\Collector\KitchenCollector;
use App\Services\Kitchen\Health\CollectorHealth;
use App\Services\Kitchen\Health\KitchenOverview;

/**
 * The Kitchen Analytics dashboard's view model (Phase 6C.2). It CALCULATES NOTHING of its own: every number is a figure
 * of KitchenMetrics (analytics-metric-dictionary.md), read from ONE pass over the cohort facts (cohortByHour()), whose
 * states merge exactly into each day and into the period (CohortState::merge()). Percentiles are always computed from
 * the merged frequency maps of the population they describe, never averaged across days or stations.
 *
 * Sections are added only when the viewer may see them (AnalyticsAccess): a section the viewer may not see is absent
 * from the HTML and from the chart data, not hidden by the browser.
 */
final class AnalyticsDashboard
{
    /** T7 distribution buckets, seconds (bucket starts). */
    public const COLLECTION_EDGES = [0, 60, 120, 180, 300, 600, 900, 1800];

    public const COLLECTION_LABELS = ['< 1 min', '1-2 min', '2-3 min', '3-5 min', '5-10 min', '10-15 min', '15-30 min', '30 min +'];

    /** Station colours, fixed by station id (never by rank, so a filter never repaints a station). Status red is not used. */
    public const STATION_COLOURS = ['#527C42', '#427B91', '#B88632', '#7D6A9A', '#4E8A7C', '#C07A3C', '#B0647A', '#8FA65A'];

    public const UNASSIGNED_COLOUR = '#7F8A7A';

    /** The journey stages, in order (each its own population: stages are never added up). */
    public const JOURNEY = [
        'T2' => 'Eligible → acknowledged',
        'T3' => 'Acknowledged → preparation started',
        'T5' => 'Preparation (start → fully ready)',
        'T7' => 'Ready → fully collected',
        'T9' => 'Collected → fully served',
    ];

    public function __construct(private readonly KitchenMetrics $metrics, private readonly AnalyticsDataset $data)
    {
    }

    public static function stationColour(int $id): string
    {
        return $id <= 0 ? self::UNASSIGNED_COLOUR : self::STATION_COLOURS[($id - 1) % count(self::STATION_COLOURS)];
    }

    /**
     * The filter choices for the selected period: what was recorded in it, in the viewer's scope, plus whatever is
     * already selected (so a selection can always be seen and removed).
     *
     * @param list<int>|null $scope
     */
    public function options(AnalyticsQuery $q, ?array $scope): array
    {
        $w = $q->window();
        $types = $this->data->orderTypesSeen($w, $scope);
        $groups = $this->data->itemGroupsSeen($w, $scope);
        foreach ($q->filter->orderTypes ?? [] as $t) {
            $types[] = $t;
        }
        $types = array_values(array_unique($types));
        sort($types);
        $departments = array_values(array_unique(array_merge($groups['departments'], $q->filter->departments ?? [])));
        sort($departments);
        $categories = $groups['categories'];
        foreach ($q->filter->categories ?? [] as $id) {
            $categories[$id] ??= 'Category ' . $id;
        }

        return ['order_types' => $types, 'departments' => $departments, 'categories' => $categories];
    }

    /**
     * @param list<int>|null $scope from AnalyticsAccess::scope()
     * @return array<string, mixed>
     */
    public function build(AnalyticsQuery $q, AnalyticsAccess $a, ?array $scope, ?string $now = null): array
    {
        $w = $q->window($now);
        // Acknowledgement is judged against the thresholds in force at each station at the time (setting history).
        $thresholds = new AckThresholds($this->data->db());
        $opt = ['scope' => $scope, 'filter' => $q->filter, 'ack_thresholds' => $thresholds];
        $restricted = $scope !== null || $q->filter->restrictsItems();
        $ack = (int) config('kitchen.monitor.ack.overdue_seconds', 300);

        // ONE pass over the facts: a state per day and hour, merged into days, hours of the day and the period.
        $total = new CohortState();
        $days = [];
        $hours = [];
        foreach ($this->metrics->cohortByHour($w, $opt) as $key => $s) {
            [$d, $h] = explode('|', $key);
            ($days[$d] ??= new CohortState())->merge($s);
            ($hours[$h] ??= new CohortState())->merge($s);
            $total->merge($s);
        }
        $fig = $this->metrics->fromStates($w, $opt, [$total]);
        $figScope = $restricted ? ($scope ?? []) : null;

        $perf = $a->performance();
        $diag = $a->diagnostics();
        $vm = [
            'window' => $fig['window'] + ['days' => $q->dayCount(), 'provisional' => $w->asOfTimestamp() < $w->to->getTimestamp()],
            'scope' => $scope,
            'restricted' => $restricted,
            'figures' => $fig,
            'kpis' => $this->kpis($fig, $perf, $a->recovery()),
            'thresholds' => $perf ? $fig['quality']['Q1_ack_compliance']['thresholds'] : null,
            'hourly' => $this->hourly($hours),
            'daily' => $q->dayCount() > 1 ? $this->daily($w, $days, $figScope, $ack) : null,
            'stations' => $this->stations($fig, $perf),
            'journey' => $perf ? $this->journey($fig, $diag) : null,
            'end_to_end' => $perf ? self::stats($fig['time']['T12'], $diag) : null,
            'collection_distribution' => $perf ? ['labels' => self::COLLECTION_LABELS, 'counts' => $total->distribution('T7', self::COLLECTION_EDGES),
                'n' => $fig['time']['T7']['n'], 'excluded' => $fig['time']['T7']['excluded'], 'outstanding' => $fig['time']['T7']['outstanding']] : null,
        ];

        // Whole-kitchen evidence, by permission (AnalyticsAccess).
        $oversight = $a->exceptions($scope) ? $this->metrics->oversight($w) : null;
        if ($a->exceptions($scope)) {
            $vm['oversight'] = ['Q6' => $oversight['Q6_missing_kitchen_records'], 'Q6b' => $oversight['Q6b_staff_reported_incidents'],
                'Q12' => $oversight['Q12_unresolved_investigations'], 'by_day' => $this->metrics->oversightByDay($w), 'Q14' => $this->metrics->exceptionsByCode($w)];
        }
        if ($a->recovery()) {
            $vm['recovery'] = ['A8' => $this->metrics->recoveryByStation($w, $scope), 'Q7' => $fig['quality']['Q7_recovery_requests']];
        }
        // Monitoring coverage is read for every viewer, for the basic warnings (no / incomplete coverage); the streams,
        // shares and interruption times are shown only with diagnostics or System Health (acceptance refinement 5).
        $q10 = $oversight['Q10_monitoring_coverage'] ?? $this->metrics->monitoringCoverage($w);
        $q10b = $this->metrics->interruptions($w, KitchenCollector::COVERAGE_STREAMS);
        $tolerance = (int) config('kitchen.collector.coverage_max_lag_seconds', 300);
        $gaps = array_filter(array_merge(...array_values($q10b)), static fn ($g) => $g['seconds'] > $tolerance);
        $vm['coverage_state'] = $q10['elapsed_seconds'] <= 0 ? 'not_started' : ($q10['by_stream'] === [] ? 'none' : ($gaps === [] ? 'complete' : 'incomplete'));
        if ($a->coverage()) {
            $vm['coverage'] = ['Q10' => $q10, 'Q10b' => $q10b, 'tolerance_seconds' => $tolerance];
        }

        $live = $this->metrics->attention($scope, $now, 10, $thresholds);
        if (! $a->exceptions($scope)) {
            $live['L1_open_exceptions'] = $live['L2_unresolved_incidents'] = null;
        }
        if (! $a->recovery()) {
            $live['L3_recovery_outcome_unknown'] = null;
        }
        $vm['attention'] = $live;

        $report = app(CollectorHealth::class)->brief();   // status and last success only; never a Quinos probe
        $vm['collector'] = KitchenOverview::connection($report) + ['last_success_at' => $report['collector']['last_success_at'] ?? null, 'status' => $report['status'] ?? 'not_migrated'];
        $vm['station_names'] = $this->stationNames(array_merge(array_keys($vm['stations']), array_keys($vm['recovery']['A8'] ?? []),
            array_map(static fn ($r) => $r['station_key'], $live['L3_recovery_outcome_unknown']['oldest'] ?? [])));
        $vm['quality'] = $this->quality($vm, $fig, $perf, $diag);

        return $vm;
    }

    /** @return array<string, array<string, mixed>> */
    private function kpis(array $fig, bool $perf, bool $recovery): array
    {
        $v = $fig['volume'];
        $q = $fig['quality'];
        $o = $v['V10_order_completion'];
        $k = [
            'orders' => ['group' => 'volume', 'metric' => 'V1', 'label' => 'Orders', 'value' => $v['V1_bills'], 'format' => 'count',
                'definition' => 'Distinct Quinos bills with at least one kitchen send in the period (the bill at send).'],
            'sends' => ['group' => 'volume', 'metric' => 'V2', 'label' => 'Kitchen sends', 'value' => $v['V2_sends'], 'format' => 'count',
                'definition' => 'Send events: each time a bill was sent to the kitchen. One order can be sent more than once.'],
            'items' => ['group' => 'volume', 'metric' => 'V3', 'label' => 'Customer items', 'value' => $v['V3_order_lines'], 'format' => 'count',
                'definition' => 'Customer-facing order lines sent (a multi-station item is one line; follower and instruction lines are not counted).'],
            'completed' => ['group' => 'volume', 'metric' => 'V10', 'label' => 'Completed sends', 'value' => $o['completed'], 'format' => 'count',
                'definition' => 'Sends whose every live item is recorded as fully served, served directly or withdrawn, as of now.'],
            'outstanding' => ['group' => 'volume', 'metric' => 'V10', 'label' => 'Still outstanding', 'value' => $o['outstanding'], 'format' => 'count',
                'definition' => 'Sends of the selected period with at least one live item not yet recorded as served. Not the current live queue: see Management attention.'],
        ];
        if ($perf) {
            foreach (['ack' => ['T2', 'Acknowledgement', 'From eligibility at the station to acknowledgement, per station requirement.'],
                'prep' => ['T5', 'Preparation', 'From preparation start to fully ready, per station requirement that tracks preparation.'],
                'collect' => ['T7', 'Collection waiting', 'From the item fully ready at the pass to fully collected (full service and takeaway).'],
                'deliver' => ['T9', 'Delivery', 'From first collection to fully served at the table (full service).']] as $id => [$t, $label, $def]) {
                $k[$id] = ['group' => 'timing', 'metric' => $t, 'label' => $label, 'format' => 'duration', 'definition' => $def] + self::stats($fig['time'][$t], false);
            }
        }
        if ($perf) {
            $q1 = $q['Q1_ack_compliance'];
            $k['ack_on_time'] = ['group' => 'timing', 'metric' => 'Q1', 'label' => 'Acknowledged on time', 'value' => $q1['rate'], 'format' => 'rate',
                'numerator' => $q1['numerator'], 'denominator' => $q1['denominator'], 'within_warning' => $q1['within_warning'] ?? null,
                'late' => $q1['late'], 'overdue_open' => $q1['overdue_open'], 'basis' => $q1['threshold_basis'],
                'definition' => 'Station work acknowledged within the overdue threshold in force at that station when the work became eligible (the Live Monitor thresholds, from the setting history; defaults 120 s warning, 300 s overdue). Work still unacknowledged past the threshold counts as late.'];
        }
        $k['completion_rate'] = ['group' => 'quality', 'metric' => 'V10', 'label' => 'Completion rate', 'value' => $o['rate'], 'format' => 'rate',
            'numerator' => $o['completed'], 'denominator' => $o['completed'] + $o['outstanding'], 'undetermined' => $o['not_determinable'],
            'definition' => 'Completed sends out of completed plus outstanding. Sends that cannot be determined (no recorded workflow, or items outside your stations) are left out and counted separately.'];
        // Recovery figures follow the Recovery Centre's permission (as A8 and L3); under a scope only cases at stations in scope count.
        $k['recovery'] = ['group' => 'quality', 'metric' => 'Q7', 'label' => 'Recovery requests', 'value' => $recovery ? $q['Q7_recovery_requests']['numerator'] : null, 'format' => 'count',
            'definition' => 'Recovery attempts requested for the sends of the period, as of now. Not a printer failure: a request records that a copy was asked for.'];
        $k['cancellations'] = ['group' => 'quality', 'metric' => 'Q5', 'label' => 'Cancelled items', 'value' => $q['Q5_cancellation']['numerator'], 'format' => 'count',
            'rate' => $q['Q5_cancellation']['rate'], 'partly' => $q['Q5_cancellation']['partly_cancelled_lines'],
            'definition' => 'Customer items fully cancelled after sending (void quantity recorded by Quinos); partly cancelled items are counted separately.'];

        return $k;
    }

    /** A duration figure for display: the four statistics, the valid sample count and what is missing. */
    public static function stats(array $t, bool $reasons): array
    {
        $out = ['n' => $t['n'], 'avg' => $t['avg'], 'median' => $t['median'], 'p90' => $t['p90'], 'p95' => $t['p95'], 'excluded' => $t['excluded'], 'outstanding' => $t['outstanding']];
        if ($reasons) {
            $out['excluded_by_reason'] = $t['excluded_by_reason'];
        }

        return $out;
    }

    /**
     * Distinct bills, sends and items by Asia/Jakarta clock hour (all days of the period added), from the first to the
     * last active hour. The hours are rotated to start after the longest run of hours without sends, so a service that
     * runs past midnight reads as one block (22:00 ... 01:00), and empty hours inside it are kept.
     *
     * @param array<string, CohortState> $hours
     */
    private function hourly(array $hours): array
    {
        $sends = [];
        $bills = [];
        $items = [];
        for ($h = 0; $h < 24; $h++) {
            $s = $hours[sprintf('%02d', $h)] ?? null;
            $sends[$h] = $s?->n['sends'] ?? 0;
            $bills[$h] = $s === null ? 0 : count($s->bills);
            $items[$h] = $s?->n['items'] ?? 0;
        }
        $order = self::hourOrder($sends);
        $na = $hours['na'] ?? null;

        return ['labels' => array_map(static fn ($h) => sprintf('%02d:00', $h), $order), 'hours' => $order,
            'bills' => array_map(static fn ($h) => $bills[$h], $order), 'sends' => array_map(static fn ($h) => $sends[$h], $order),
            'items' => array_map(static fn ($h) => $items[$h], $order), 'without_send_time' => $na?->n['sends'] ?? 0];
    }

    /**
     * The hours to show, in order: start after the longest circular run of empty hours, then trim to the first and
     * last active hour. No activity: no hours.
     *
     * @param array<int, int> $counts hour 0-23 => count
     * @return list<int>
     */
    public static function hourOrder(array $counts): array
    {
        if (array_sum($counts) === 0) {
            return [];
        }
        $start = 0;
        $best = 0;
        for ($h = 0; $h < 24; $h++) {
            if (($counts[$h] ?? 0) > 0 || ($counts[($h + 23) % 24] ?? 0) === 0) {
                continue;   // not the first hour of an empty run
            }
            $len = 0;
            while ($len < 24 && ($counts[($h + $len) % 24] ?? 0) === 0) {
                $len++;
            }
            if ($len > $best) {
                $best = $len;
                $start = ($h + $len) % 24;
            }
        }
        $seq = array_map(static fn ($i) => ($start + $i) % 24, range(0, 23));
        while ($seq !== [] && ($counts[$seq[0]] ?? 0) === 0) {
            array_shift($seq);
        }
        while ($seq !== [] && ($counts[$seq[count($seq) - 1]] ?? 0) === 0) {
            array_pop($seq);
        }

        return $seq;
    }

    /** Every day of the period (days without sends included), from the day states. */
    private function daily(AnalyticsWindow $w, array $days, ?array $figScope, int $ack): array
    {
        $out = ['labels' => [], 'bills' => [], 'sends' => [], 'items' => [], 'completion_rate' => [], 'completed' => [], 'outstanding' => [], 'undetermined' => []];
        for ($d = $w->firstDate; $d <= $w->lastDate; $d = date('Y-m-d', strtotime($d . ' 12:00:00 +1 day'))) {
            $s = $days[$d] ?? null;
            $f = $s?->figures($figScope, $ack);
            $o = $f['volume']['V10_order_completion'] ?? null;
            $out['labels'][] = $d;
            $out['bills'][] = $f['volume']['V1_bills'] ?? 0;
            $out['sends'][] = $f['volume']['V2_sends'] ?? 0;
            $out['items'][] = $f['volume']['V3_order_lines'] ?? 0;
            $out['completion_rate'][] = $o['rate'] ?? null;   // a day without sends has no rate (never 0)
            $out['completed'][] = $o['completed'] ?? 0;
            $out['outstanding'][] = $o['outstanding'] ?? 0;
            $out['undetermined'][] = $o['not_determinable'] ?? 0;
        }

        return $out;
    }

    /** Per station: requirements (V4) and, with the timing permission, acknowledgement (T2) and preparation (T5). */
    private function stations(array $fig, bool $perf): array
    {
        $out = [];
        foreach ($fig['volume']['V4_station_work_items']['by_station'] as $sk => $n) {
            $out[(int) $sk] = ['work_items' => (int) $n];
        }
        if ($perf) {
            foreach (['T2' => 'ack', 'T5' => 'prep'] as $t => $key) {
                foreach ($fig['time'][$t]['by_station'] ?? [] as $sk => $st) {
                    $out[(int) $sk] ??= ['work_items' => 0];
                    $out[(int) $sk][$key] = self::stats($st, false);
                }
            }
        }
        ksort($out);

        return $out;
    }

    private function journey(array $fig, bool $diag): array
    {
        $out = [];
        foreach (self::JOURNEY as $t => $label) {
            $out[$t] = ['label' => $label] + self::stats($fig['time'][$t], $diag);
        }

        return $out;
    }

    /** @param list<int> $ids @return array<int, array{name: string, colour: string}> */
    private function stationNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $names = $ids === [] ? [] : Station::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['name' => $id === 0 ? 'Unassigned' : (string) ($names[$id] ?? "Station {$id}"), 'colour' => self::stationColour($id)];
        }
        ksort($out);

        return $out;
    }

    /** The data-quality section and the empty states (what the evidence can and cannot support). */
    private function quality(array $vm, array $fig, bool $perf, bool $diag): array
    {
        $v = $fig['volume'];
        $o = $v['V10_order_completion'];
        $timing = [];
        if ($perf) {
            foreach (['T2', 'T5', 'T7', 'T9', 'T12'] as $t) {
                $timing[$t] = ['n' => $fig['time'][$t]['n'], 'excluded' => $fig['time'][$t]['excluded'], 'outstanding' => $fig['time'][$t]['outstanding']]
                    + ($diag ? ['excluded_by_reason' => $fig['time'][$t]['excluded_by_reason']] : []);
            }
        }
        $interruptions = null;
        if (isset($vm['coverage'])) {
            $all = array_merge(...array_values($vm['coverage']['Q10b']));
            $interruptions = ['count' => count($all), 'seconds' => array_sum(array_column($all, 'seconds'))];
        }
        $sends = $v['V2_sends'];
        // Missing timestamps among the viewer's own records: sends without a send time (whole kitchen only) and station or
        // item steps excluded for a missing timestamp (scoped like every duration).
        $missingTimes = (int) ($v['V2b_sends_without_send_time'] ?? 0);
        foreach ($fig['time'] as $id => $t) {
            $missingTimes += $id === 'T1' ? 0 : (int) ($t['excluded_by_reason']['missing_timestamp'] ?? 0);
        }
        // Distinct states, each with its own explanation (acceptance refinement 5). Basic: shown to every viewer, with
        // no stream, time or infrastructure detail and nothing about other stations.
        $states = [];
        if (in_array($vm['collector']['status'], ['never_run', 'not_migrated'], true)) {
            $states[] = 'collector_unavailable';
        } elseif (in_array($vm['collector']['status'], ['stale', 'paused', 'failing', 'circuit_open'], true)) {
            $states[] = 'stale_evidence';
        }
        if ($vm['coverage_state'] === 'none') {
            $states[] = 'no_coverage';
        } elseif ($vm['coverage_state'] === 'incomplete') {
            $states[] = 'incomplete_coverage';
        }
        if ($vm['scope'] === []) {
            $states[] = 'no_stations';
        } elseif ($sends === 0) {
            $states[] = 'no_orders';
        }
        if ($perf && $sends > 0 && $fig['time']['T2']['n'] + $fig['time']['T5']['n'] + $fig['time']['T7']['n'] + $fig['time']['T9']['n'] === 0) {
            $states[] = 'insufficient_timing';
        }
        if ($sends > 0 && $missingTimes > 0) {
            $states[] = 'missing_timestamps';
        }
        if (($v['V2c_sends_without_business_date'] ?? 0) > 0) {
            $states[] = 'missing_business_dates';
        }

        return [
            'empty_states' => $states,
            'provisional' => $vm['window']['provisional'],
            'undetermined_sends' => $o['not_determinable'],
            'sends_without_items' => $o['without_items'],
            'partly_visible_items' => $v['V3a_order_lines_partly_visible'],
            'unassigned_work_items' => $vm['scope'] === null ? ($v['V4_station_work_items']['by_station'][0] ?? 0) : null,
            'excluded_requirements' => $v['V4_station_work_items']['excluded'],
            'sends_without_send_time' => $v['V2b_sends_without_send_time'],
            'sends_without_business_date' => $v['V2c_sends_without_business_date'] ?? null,
            'sends_observed_late' => $v['V2a_sends_observed_late'],
            'missing_timestamps' => $missingTimes,
            'coverage_state' => $vm['coverage_state'],
            'excluded_historical' => $vm['attention']['excluded_historical']['pending_requirements'],
            'interruptions' => $interruptions,
            'timing' => $timing,
            'checks' => $diag ? $fig['checks'] : null,
            'matching' => $diag ? $fig['quality']['Q11_high_confidence_matching'] : null,
        ];
    }
}
