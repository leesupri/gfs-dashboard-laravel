<?php

namespace App\Services\Kitchen\Reports;

use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\CohortState;
use App\Services\Kitchen\Exports\KitchenWorkbook;
use App\Services\Kitchen\Exports\RowSpool;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Expo\Coordination;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kitchen Reports (Phase 6C.3, phase6c3-implementation.md): twelve detailed reports over the Kitchen Analytics
 * foundation. Every figure is a KitchenMetrics figure (cohort(), cohortGroups() + groupFigures(), coordination(),
 * oversight(), oversightByDay(), exceptionsByCode(), recoveryByStation(), activity(), interruptions()); this class only
 * selects, labels, sorts and pages them. It adds no duration, rate, percentile or quantity of its own: the counts it
 * makes are counts of records by a recorded attribute (for example requirements by recorded workflow mode).
 *
 * Application database only, read only: no Quinos connection, no write, no cache. One cohort pass per request.
 * Each report states the permission it needs (REPORTS) and every section its own (AnalyticsAccess plus
 * kitchen.analytics.details for row-level bill, table and order detail). Station scope comes from AnalyticsAccess and is
 * applied inside the calculation. Unavailable timings are null ("Not available", with the reason), never zero.
 */
final class KitchenReports
{
    public const PERM_DETAILS = 'kitchen.analytics.details';

    /**
     * Phase 6C.4: Excel exports of the reports and the per-bill investigation workbook. It never grants a report, a
     * station or a detail by itself: every export also needs kitchen.analytics.view and the report's own permissions.
     */
    public const PERM_EXPORT = 'kitchen.analytics.export';

    /**
     * key => [title, summary, needs]. needs: view (kitchen.analytics.view, always), performance, details, exceptions
     * (whole-kitchen scope + kitchen.exceptions.view), recovery (kitchen.recovery.view), coverage (diagnostics or System Health).
     */
    public const REPORTS = [
        'order-journey' => ['Order Journey', 'Each send from sale to service: kitchen record, stations, acknowledgement, preparation, readiness, collection and service, with a detailed journey per bill.', ['details']],
        'missing-records' => ['Missing Kitchen Records', 'Sales lines with no kitchen record: system-detected, uncertain (inferred) and staff-reported, with monitoring coverage at the time.', ['exceptions']],
        'station-activity' => ['Station Activity', 'Station work, its status and recorded workflow mode, and the activity at each station.', []],
        'item-preparation' => ['Item Preparation', 'Quantities and preparation by item and category: sent, active, cancelled, preparation completion and times.', []],
        'acknowledgement' => ['Acknowledgement Performance', 'Eligibility to acknowledgement (T2) by station, hour and day, and acknowledgement compliance (Q1).', ['performance']],
        'preparation-time' => ['Preparation Time', 'Acknowledgement to start (T3), start to first and full readiness (T4, T5) by station, item and category.', ['performance']],
        'coordination' => ['Expo and Multi-Station Coordination', 'Items prepared at several stations: counted once, their station combinations and the readiness spread.', []],
        'collection-serving' => ['Collection and Serving', 'From readiness to collection and service (T6–T11), service quantities and the recorded handler basis.', []],
        'cancellations' => ['Cancellations and Voids', 'Cancelled quantities by item, status reached before cancellation, void sends and voided bills.', []],
        'recovery' => ['Recovery and Reprints', 'Portal recovery requests and their reported outcome, and reprints requested in Quinos.', ['recovery']],
        'exceptions' => ['Exceptions and Incidents', 'Exceptions by code and status, recurrence, open investigations and staff-reported incidents.', ['exceptions']],
        'coverage' => ['Monitoring Coverage and Data Quality', 'Whether the portal was watching, what was imported afterwards, and the evidence behind every figure.', ['coverage']],
    ];

    public const PRIORITY = ['order-journey', 'missing-records'];

    private const STAGES = ['pending' => 'Awaiting acknowledgement', 'acknowledged' => 'Acknowledged', 'preparing' => 'Preparing', 'ready' => 'Ready', 'cancelled' => 'Cancelled'];

    public function __construct(private readonly KitchenMetrics $metrics)
    {
    }

    /** Can this viewer open the report? null = yes, otherwise why not (shown on the hub). */
    public static function blocked(string $report, AnalyticsAccess $access, \App\Models\StaffUser $staff): ?string
    {
        foreach (self::REPORTS[$report][2] ?? [] as $need) {
            $why = match ($need) {
                'details' => $staff->hasAccess(self::PERM_DETAILS) ? null : 'Needs restricted report details (' . self::PERM_DETAILS . ').',
                'performance' => $access->performance() ? null : 'Needs timing figures (kitchen.analytics.performance).',
                'exceptions' => $access->wholeKitchen() && $staff->hasAccess('kitchen.exceptions.view') ? null : 'Needs every station in scope and the Exception Centre (kitchen.exceptions.view).',
                'recovery' => $access->recovery() ? null : 'Needs the Recovery Centre (kitchen.recovery.view).',
                'coverage' => $access->coverage() ? null : 'Needs data-quality detail (kitchen.analytics.diagnostics) or System Health.',
                default => null,
            };
            if ($why !== null) {
                return $why;
            }
        }

        return null;
    }

    /**
     * @param list<int>|null $scope
     * @return array<string, mixed> the report's view model
     */
    public function build(string $report, ReportRequest $req, AnalyticsAccess $access, \App\Models\StaffUser $staff, ?array $scope): array
    {
        $w = $req->query->window();
        $can = ['performance' => $access->performance(), 'diagnostics' => $access->diagnostics(), 'details' => $staff->hasAccess(self::PERM_DETAILS),
            'exceptions' => $access->exceptions($scope), 'recovery' => $access->recovery(), 'coverage' => $access->coverage(), 'links' => $access->links(),
            'whole' => $scope === null];
        $ctx = new ReportContext($req, $w, $can['exceptions']);
        $opt = ['scope' => $scope, 'filter' => $req->query->filter, 'ack_thresholds' => new AckThresholds(), 'restricted' => $req->restrictsFacts()];
        $vm = ['report' => $report, 'title' => self::REPORTS[$report][0], 'summary' => self::REPORTS[$report][1], 'window' => $w->describe() + ['provisional' => $w->to->getTimestamp() > $w->asOfTimestamp()],
            'cards' => [], 'tables' => [], 'notes' => [], 'hidden' => [], 'can' => $can, 'ignored' => $req->ignored];

        $vm = match ($report) {
            'order-journey' => $this->orderJourney($vm, $req, $w, $opt, $ctx, $can),
            'missing-records' => $this->missingRecords($vm, $req, $w, $ctx, $can),
            'station-activity' => $this->stationActivity($vm, $req, $w, $opt, $ctx, $can, $scope),
            'item-preparation' => $this->itemPreparation($vm, $req, $w, $opt, $ctx, $can),
            'acknowledgement' => $this->acknowledgement($vm, $req, $w, $opt, $ctx, $can),
            'preparation-time' => $this->preparationTime($vm, $req, $w, $opt, $ctx, $can),
            'coordination' => $this->coordination($vm, $req, $w, $opt, $ctx, $can),
            'collection-serving' => $this->collectionServing($vm, $req, $w, $opt, $ctx, $can),
            'cancellations' => $this->cancellations($vm, $req, $w, $opt, $ctx, $can),
            'recovery' => $this->recovery($vm, $req, $w, $opt, $ctx, $can, $scope),
            'exceptions' => $this->exceptions($vm, $req, $w, $ctx, $can),
            'coverage' => $this->coverage($vm, $req, $w, $opt, $ctx, $can),
        };
        $vm['notes'][] = 'Physical paper printing is not observable: a kitchen record shows Quinos sent the line, never that paper was printed.';

        return $vm;
    }

    // ── Shared pieces ───────────────────────────────────────────────────────────────────────

    /**
     * One pass: the window's facts filtered by the report filters, grouped. $groups returns group key => facts for a
     * send's kept facts; 'all' is added (every kept fact) for the report's totals and reconciliation.
     *
     * @return array{all: ?CohortState, groups: array<string, CohortState>, figures: ?array}
     */
    private function pass(AnalyticsWindow $w, array $opt, ReportContext $ctx, ?callable $groups = null, ?callable $row = null, ?array $timed = null): array
    {
        // Phase 6D: $timed lists the only durations the breakdown rows show; their group states keep those samples only
        // (CohortState::timing). 'all' (the totals and reconciliation) is always a complete state.
        $make = $timed === null ? null : static fn (string $key): CohortState => $key === 'all' ? new CohortState() : CohortState::timing($timed);
        $states = $this->metrics->cohortGroups($w, $opt, function (array $s, array $facts) use ($ctx, $groups, $row) {
            $facts = $ctx->keep($s, $facts);
            if ($facts === null) {
                return [];
            }
            if ($row !== null) {
                $row($s, $facts);
            }
            // A group given null facts holds every kept fact of the send (a send-level breakdown: hour, day).
            $out = ['all' => $facts];
            foreach ($groups === null ? [] : $groups($s, $facts) as $k => $g) {
                $out[$k] = $g ?? $facts;
            }

            return $out;
        }, fn (array $chunk) => $ctx->prepare($chunk), $make);
        $all = $states['all'] ?? null;
        unset($states['all']);

        return ['all' => $all, 'groups' => $states, 'figures' => $this->metrics->fromStates($w, $opt, $all === null ? [] : [$all])];
    }

    /** The cards every cohort report opens with: what was counted, and what kind of evidence it is. */
    private function cohortCards(array $vm, array $fig, ReportRequest $req): array
    {
        $v = $fig['volume'];
        $vm['cards'][] = ['id' => 'V2', 'label' => 'Kitchen sends', 'value' => $v['V2_sends'], 'format' => 'int', 'sub' => $v['V1_bills'] . ' bill(s)'];
        $vm['cards'][] = ['id' => 'V3', 'label' => 'Order items', 'value' => $v['V3_order_lines'], 'format' => 'int',
            'sub' => $v['V3a_order_lines_partly_visible'] > 0 ? $v['V3a_order_lines_partly_visible'] . ' partly at your stations' : 'customer-facing lines'];
        $vm['cards'][] = ['id' => 'V2a', 'label' => 'Historical import', 'value' => $v['V2a_sends_observed_late'], 'format' => 'int',
            'sub' => 'sends recorded after the fact, not live', 'tone' => $v['V2a_sends_observed_late'] > 0 ? 'warn' : null];
        if ($req->query->basis === AnalyticsWindow::BUSINESS) {
            $vm['cards'][] = ['id' => 'V2c', 'label' => 'Without business date', 'value' => $v['V2c_sends_without_business_date'] ?? null, 'format' => 'int',
                'sub' => ($v['V2c_sends_without_business_date'] ?? null) === null ? 'not shown for a restricted view' : 'sends never placed on a date',
                'tone' => ($v['V2c_sends_without_business_date'] ?? 0) > 0 ? 'warn' : null];
        }
        if ($v['V2a_sends_observed_late'] > 0) {
            $vm['notes'][] = 'Historical imports are records the portal collected after the fact (catch-up). They show what Quinos recorded, not live kitchen work: '
                . 'no acknowledgement or preparation time is taken from them, and they never describe staff performance.';
        }

        return $vm;
    }

    /** A duration summary row (DurationStats from KitchenMetrics). Durations with no valid sample are null: "Not available". */
    private static function statRow(string $label, ?array $s, array $extra = []): array
    {
        $s ??= ['n' => 0, 'median' => null, 'p90' => null, 'p95' => null, 'avg' => null, 'outstanding' => 0, 'excluded' => 0, 'excluded_by_reason' => []];

        return ['label' => $label, 'n' => $s['n'], 'avg' => $s['avg'] ?? null, 'median' => $s['median'], 'p90' => $s['p90'], 'p95' => $s['p95'],
            'outstanding' => $s['outstanding'] ?? 0, 'excluded' => (int) ($s['excluded'] ?? 0), 'reasons' => $s['excluded_by_reason'] ?? []] + $extra;
    }

    private static function statColumns(string $first, bool $reasons): array
    {
        $c = [['key' => 'label', 'label' => $first, 'format' => 'text'], ['key' => 'n', 'label' => 'Samples', 'format' => 'int'],
            ['key' => 'median', 'label' => 'Median', 'format' => 'dur'], ['key' => 'p90', 'label' => 'P90', 'format' => 'dur'], ['key' => 'p95', 'label' => 'P95', 'format' => 'dur'],
            ['key' => 'outstanding', 'label' => 'Still open', 'format' => 'int'], ['key' => 'excluded', 'label' => 'Excluded', 'format' => 'int']];
        if ($reasons) {
            $c[] = ['key' => 'reasons', 'label' => 'Excluded because', 'format' => 'reasons'];
        }

        return $c;
    }

    /** Sort and page the main table on the server. Nulls (unavailable) sort last whatever the direction. */
    private static function page(array $table, ReportRequest $req, string $defaultSort, string $defaultDir = 'desc'): array
    {
        $keys = array_column(array_filter($table['columns'], static fn ($c) => ($c['sort'] ?? true) && ($c['format'] ?? '') !== 'links'), 'key');
        $sort = in_array($req->sort, $keys, true) ? $req->sort : $defaultSort;
        $dir = $req->dir !== '' ? $req->dir : $defaultDir;
        // A cell's own sort value, even when it is null (unavailable): never its label.
        $key = static function (array $r) use ($sort) {
            $x = $r[$sort] ?? null;

            return is_array($x) ? (array_key_exists('sort', $x) ? $x['sort'] : ($x['text'] ?? null)) : $x;
        };
        $compare = static function ($x, $y) use ($dir) {
            if ($x === null || $y === null) {
                return ($x === null) <=> ($y === null);
            }
            $c = is_string($x) || is_string($y) ? strnatcasecmp((string) $x, (string) $y) : $x <=> $y;

            return $dir === 'asc' ? $c : -$c;
        };
        $rows = $table['rows'];
        if ($rows instanceof RowSpool) {
            // Phase 6D: an export's rows on disk, sorted by the same rule; every row, never a page of them.
            $rows->sortBy($key, $compare);

            return array_replace($table, ['rows' => $rows, 'main' => true, 'total' => count($rows), 'page' => 1, 'pages' => 1, 'per_page' => $req->perPage,
                'sort' => $sort, 'dir' => $dir]);
        }
        usort($rows, static fn ($a, $b) => $compare($key($a), $key($b)));
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $req->perPage));
        $page = min($req->page, $pages);

        return array_replace($table, ['rows' => array_slice($rows, ($page - 1) * $req->perPage, $req->perPage), 'main' => true, 'total' => $total,
            'page' => $page, 'pages' => $pages, 'per_page' => $req->perPage, 'sort' => $sort, 'dir' => $dir]);
    }

    private static function label(array $send): string
    {
        return $send['send_at'] === null ? '' : Carbon::parse($send['send_at'], config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('Y-m-d H:i');
    }

    /**
     * Phase 6D: the main rows of a report whose table grows with the trade (one row per send or per item). For an export
     * they are kept on disk (RowSpool, refused past kitchen.exports.max_rows rows), for the page in memory as before.
     */
    private static function rowStore(ReportRequest $req): array|RowSpool
    {
        return $req->export ? new RowSpool(KitchenWorkbook::maxRows()) : [];
    }

    private function journeyLinks(int $bill, array $can, ReportRequest $req): array
    {
        $out = [];
        if ($can['details']) {
            $out[] = ['text' => 'Journey', 'url' => route('kitchen.reports.journey', ['bill' => $bill] + array_intersect_key($req->toQuery(false), array_flip(['stations'])))];
        }
        if ($can['links']['investigation']) {
            $out[] = ['text' => 'Investigation', 'url' => route('kitchen.investigation.show', $bill)];
        }

        return $out;
    }

    private static function itemName(string $key, string $label, array $ctx = []): string
    {
        return $label !== '' ? $label : $key;
    }

    // ── 1. Order Journey ────────────────────────────────────────────────────────────────────

    private function orderJourney(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $rows = self::rowStore($req);
        $r = $this->pass($w, $opt, $ctx, null, function (array $s, array $facts) use (&$rows, $ctx, $can, $req) {
            $l = $ctx->sendLabels($s);
            $req_ = ['all' => 0, 'acknowledged' => 0, 'ready' => 0, 'observation' => 0, 'not_live' => 0, 'untracked' => 0];
            $stations = [];
            foreach ($facts as $f) {
                foreach ($f['requirements'] as $q) {
                    if (! $q['counted'] || ! $q['visible']) {
                        continue;
                    }
                    $stations[$q['station_key']] = $ctx->station($q['station_key']);
                    $req_['all']++;
                    $req_['ready'] += $q['ready_at'] !== null ? 1 : 0;
                    // Acknowledgement is judged only on work a screen showed live (the T2 rule): observation-only work
                    // and work not observed live (historical import, outside coverage) leave the denominator.
                    if ($q['mode'] === 'observation') {
                        $req_['observation']++;
                    } elseif ($q['timing_basis'] !== 'observed' && $q['timing_basis'] !== 'scheduled') {
                        $req_['not_live']++;
                    } else {
                        $req_['acknowledged'] += $q['acknowledged_at'] !== null ? 1 : 0;
                    }
                    $req_['untracked'] += $q['tracked'] ? 0 : 1;
                }
            }
            $ex = $ctx->exceptions[$s['bill']] ?? [];
            $outcome = CohortState::orderOutcome($facts);
            $rows[] = ['send_at' => ['text' => self::label($s), 'sort' => $s['send_at']], 'bill' => $s['bill'], 'order_no' => $l['order_no'], 'table' => $l['table'],
                'type' => $l['type'], 'items' => count($facts), 'stations' => implode(', ', $stations) ?: 'Unassigned',
                // Observation-only and historical work record no staff action: never 0 of n.
                'acknowledged' => $req_['all'] === 0 ? ['text' => 'No station work', 'sort' => null]
                    : ($req_['observation'] === $req_['all'] ? ['text' => 'Observation only', 'sort' => null, 'tone' => 'idle']
                    : ($req_['observation'] + $req_['not_live'] === $req_['all'] ? ['text' => 'Not observed live', 'sort' => null, 'tone' => 'idle']
                    : ['text' => "{$req_['acknowledged']} / " . ($live = $req_['all'] - $req_['observation'] - $req_['not_live']), 'sort' => $req_['acknowledged'] / $live])),
                'ready' => $req_['all'] === 0 ? ['text' => 'No station work', 'sort' => null]
                    : ($req_['untracked'] === $req_['all'] ? ['text' => 'Not recorded', 'sort' => null, 'tone' => 'idle']
                    : ['text' => "{$req_['ready']} / " . ($req_['all'] - $req_['untracked']), 'sort' => $req_['ready'] / max(1, $req_['all'] - $req_['untracked'])]),
                'outcome' => ['text' => self::OUTCOMES[$outcome], 'sort' => $outcome, 'tone' => self::OUTCOME_TONE[$outcome]],
                'coverage' => ['text' => ReportRequest::COVERAGE[$l['coverage']], 'tone' => $l['coverage'] === 'live' ? 'ok' : 'warn', 'sort' => $l['coverage']],
                'findings' => $can['exceptions'] ? self::findings($ex) : null,
                'links' => $req->export ? [] : $this->journeyLinks($s['bill'], $can, $req)];
        });
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $v10 = $r['figures']['volume']['V10_order_completion'];
        $vm['cards'][] = ['id' => 'V10', 'label' => 'Orders completed', 'value' => $v10['rate'], 'format' => 'pct',
            'sub' => $v10['completed'] . ' of ' . ($v10['completed'] + $v10['outstanding']) . ' judged; ' . $v10['not_determinable'] . ' not determinable'];
        $cols = [['key' => 'send_at', 'label' => 'Sent (WIB)', 'format' => 'text'], ['key' => 'bill', 'label' => 'Bill', 'format' => 'id'],
            ['key' => 'order_no', 'label' => 'Order', 'format' => 'text'], ['key' => 'table', 'label' => 'Table at send', 'format' => 'text'],
            ['key' => 'type', 'label' => 'Type', 'format' => 'text'], ['key' => 'items', 'label' => 'Items', 'format' => 'int'],
            ['key' => 'stations', 'label' => 'Stations', 'format' => 'text'], ['key' => 'acknowledged', 'label' => 'Acknowledged', 'format' => 'cell'],
            ['key' => 'ready', 'label' => 'Ready', 'format' => 'cell'], ['key' => 'outcome', 'label' => 'Service', 'format' => 'badge'],
            ['key' => 'coverage', 'label' => 'Evidence', 'format' => 'badge']];
        if ($can['exceptions']) {
            $cols[] = ['key' => 'findings', 'label' => 'Findings', 'format' => 'cell'];
        }
        $cols[] = ['key' => 'links', 'label' => '', 'format' => 'links', 'sort' => false];
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Sends', 'hint' => 'One row per kitchen send. Acknowledged and ready count the station work at your stations.',
            'columns' => $cols, 'rows' => $rows, 'empty' => 'No kitchen send matches this selection.'], $req, 'send_at');
        $vm['notes'][] = '“Service” is the order outcome recorded at the pass (V10): completed only when every live item was recorded as served. '
            . 'Observation-only stations record no acknowledgement or readiness, so their work shows as awaiting: that is not a delay.';
        $vm['reconcile'] = ['V2_sends' => $r['figures']['volume']['V2_sends'], 'V3_order_lines' => $r['figures']['volume']['V3_order_lines'], 'V10' => $v10];

        return $vm;
    }

    private const OUTCOMES = ['completed' => 'Served', 'outstanding' => 'Outstanding', 'cancelled' => 'Cancelled', 'undetermined' => 'Not determinable', 'empty' => 'No items'];

    private const OUTCOME_TONE = ['completed' => 'ok', 'outstanding' => 'warn', 'cancelled' => 'idle', 'undetermined' => 'idle', 'empty' => 'idle'];

    /** @param list<array{kind: string}> $ex */
    private static function findings(array $ex): array
    {
        $by = ['missing' => 0, 'uncertain' => 0, 'incident' => 0, 'other' => 0];
        foreach ($ex as $e) {
            $by[$e['kind']]++;
        }
        $parts = array_filter(['missing' => $by['missing'] ? $by['missing'] . ' missing' : null, 'uncertain' => $by['uncertain'] ? $by['uncertain'] . ' uncertain' : null,
            'incident' => $by['incident'] ? $by['incident'] . ' reported' : null, 'other' => $by['other'] ? $by['other'] . ' other' : null]);

        return ['text' => $parts === [] ? 'None' : implode(', ', $parts), 'sort' => count($ex), 'tone' => $by['missing'] ? 'bad' : ($by['uncertain'] ? 'warn' : null)];
    }

    // ── 2. Missing Kitchen Records ──────────────────────────────────────────────────────────

    private function missingRecords(array $vm, ReportRequest $req, AnalyticsWindow $w, ReportContext $ctx, array $can): array
    {
        $db = DB::connection((string) config('kitchen.app_connection'));
        $o = $this->metrics->oversight($w);
        $codes = [...Coordination::MISSING_RECORD_CODES, ...ExceptionCatalogue::UNCERTAIN_CODES];
        $rows = $db->table('kitchen_exceptions')->whereNull('merged_into_id')->where('created_at', '<=', $w->asOfString())->whereIn('code', $codes)
            ->where('subject_at', '>=', $w->fromString())->where('subject_at', '<', $w->toString())->orderBy('subject_at')
            ->get(['id', 'reference', 'code', 'status', 'quinos_sales_id', 'station', 'terminal', 'subject_at', 'first_observed_at', 'details'])->all();
        $ids = array_map(static fn ($e) => (int) $e->id, $rows);
        // Phase 6D reliability: findings consistent with the accepted direct-payment practice (annotation only, never a resolution)
        $direct = app(\App\Services\Kitchen\Exceptions\DirectPaymentPattern::class)->assess($rows);
        $directBills = $otherMissingBills = [];
        // The sales lines each finding names (primary subject first), in one query; their descriptions in one more.
        $subjects = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($db->table('kitchen_exception_subjects')->whereIn('exception_id', $chunk)->where('subject_type', 'sales_line')->orderByRaw("CASE WHEN role = 'primary' THEN 0 ELSE 1 END")
                ->orderBy('id')->get(['exception_id', 'subject_id']) as $s) {
                $subjects[(int) $s->exception_id][] = (int) $s->subject_id;
            }
        }
        $lineIds = array_values(array_unique(array_merge([], ...array_values($subjects))));
        $desc = [];
        foreach (array_chunk($lineIds, 1000) as $chunk) {
            foreach ($db->table('kitchen_sales_line_snapshots')->whereIn('id', $chunk)->get(['id', 'description', 'kds_printer_ids', 'terminal']) as $s) {
                $desc[(int) $s->id] = $s;
            }
        }
        $bills = array_values(array_unique(array_filter(array_map(static fn ($e) => (int) $e->quinos_sales_id, $rows))));
        $billRows = [];
        foreach (array_chunk($bills, 1000) as $chunk) {
            foreach ($db->table('kitchen_bill_snapshots')->whereIn('quinos_sales_id', $chunk)->get(['quinos_sales_id', 'table_name', 'quinos_invoice_id']) as $b) {
                $billRows[(int) $b->quinos_sales_id] = $b;
            }
        }
        $periods = $db->table('kitchen_coverage_periods')->whereIn('stream', ['kitchen_lines', 'sales_lines'])->where('covered_from', '<', $w->toString())
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>', $w->fromString()))->get(['stream', 'covered_from', 'covered_to'])->all();
        $covered = static function (?string $at) use ($periods): ?bool {
            if ($at === null) {
                return null;
            }
            $hit = ['kitchen_lines' => false, 'sales_lines' => false];
            foreach ($periods as $p) {
                if ((string) $p->covered_from <= $at && ($p->covered_to === null || (string) $p->covered_to > $at)) {
                    $hit[$p->stream] = true;
                }
            }

            return $hit['kitchen_lines'] && $hit['sales_lines'];
        };
        $f = $req->filters;
        $table = [];
        $missingBills = $uncertainBills = [];
        foreach ($rows as $e) {
            $kind = ReportContext::exceptionKind((string) $e->code);
            $lines = array_map(static fn ($id) => $desc[$id] ?? null, $subjects[(int) $e->id] ?? []);
            $items = implode(', ', array_unique(array_filter(array_map(static fn ($s) => $s === null ? null : trim((string) $s->description), $lines))));
            $b = $billRows[(int) $e->quinos_sales_id] ?? null;
            $at = substr((string) $e->subject_at, 0, 19);
            $hm = Carbon::parse($at, config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('H:i');
            $cov = $covered($at);
            if ($kind === 'missing' && ! in_array((string) $e->status, ['rejected', 'auto_cleared'], true) && (int) $e->quinos_sales_id > 0) {
                if (isset($direct[(int) $e->id])) {
                    $directBills[(int) $e->quinos_sales_id] = true;
                } else {
                    $otherMissingBills[(int) $e->quinos_sales_id] = true;
                }
            }
            if ((isset($f['bill']) && (int) $e->quinos_sales_id !== $f['bill']) || (isset($f['invoice']) && (int) ($b?->quinos_invoice_id ?? 0) !== $f['invoice'])
                || (isset($f['table']) && mb_stripos((string) ($b?->table_name ?? ''), $f['table']) === false) || (isset($f['item']) && mb_stripos($items, $f['item']) === false)
                || (isset($f['exception']) && (string) $e->reference !== $f['exception']) || (isset($f['terminal']) && mb_stripos((string) $e->terminal, $f['terminal']) === false)
                || (isset($f['time_from']) && $hm < $f['time_from']) || (isset($f['time_to']) && $hm > $f['time_to'])
                || (isset($f['coverage']) && ($cov ? 'live' : 'historical') !== $f['coverage'])) {
                continue;
            }
            if (! in_array((string) $e->status, ['rejected', 'auto_cleared'], true) && (int) $e->quinos_sales_id > 0) {
                if ($kind === 'missing') {
                    $missingBills[(int) $e->quinos_sales_id] = true;
                } else {
                    $uncertainBills[(int) $e->quinos_sales_id] = true;
                }
            }
            $table[] = ['subject_at' => ['text' => Carbon::parse($at, config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('Y-m-d H:i'), 'sort' => $at],
                'reference' => $can['links']['exceptions'] ? ['text' => (string) $e->reference, 'url' => route('kitchen.exceptions.show', (int) $e->id), 'sort' => (string) $e->reference] : (string) $e->reference,
                'kind' => ['text' => $kind === 'missing' ? 'Missing (system-detected)' : 'Uncertain (inferred)', 'tone' => $kind === 'missing' ? 'bad' : 'warn', 'sort' => $kind],
                'finding' => ExceptionCatalogue::CODES[(string) $e->code][0] ?? (string) $e->code,
                'status' => ExceptionCatalogue::STATUSES[(string) $e->status] ?? (string) $e->status,
                'bill' => $can['details'] ? ((int) $e->quinos_sales_id ?: null) : null, 'table' => $can['details'] ? (trim((string) ($b?->table_name ?? '')) ?: null) : null,
                'items' => $items ?: null, 'terminal' => trim((string) $e->terminal) ?: null,
                'coverage' => ['text' => $cov === null ? 'Unknown' : ($cov ? 'Monitored' : 'Not monitored'), 'tone' => $cov ? 'ok' : 'warn', 'sort' => (int) $cov],
                'context' => isset($direct[(int) $e->id]) ? \App\Services\Kitchen\Exceptions\DirectPaymentPattern::LABEL : null,
                'links' => (int) $e->quinos_sales_id > 0 ? $this->journeyLinks((int) $e->quinos_sales_id, $can, $req) : []];
        }
        $q6 = $o['Q6_missing_kitchen_records'];
        $vm['cards'][] = ['id' => 'Q6', 'label' => 'Bills with missing records', 'value' => $q6['numerator'], 'format' => 'int',
            'sub' => 'system-detected, of ' . number_format($q6['denominator']) . ' bills opened' . ($q6['rate'] === null ? '' : ' (' . round($q6['rate'] * 100, 1) . '%)'), 'tone' => $q6['numerator'] > 0 ? 'bad' : 'ok'];
        // of the bills with missing records, those whose every missing finding matches the accepted direct-payment practice
        // (part of Q6, never subtracted from it: the records are missing; the cause is not established)
        $dpOnly = count(array_diff_key($directBills, $otherMissingBills));
        $vm['cards'][] = ['id' => 'Q6d', 'label' => 'Of which: accepted direct payment pattern', 'value' => $dpOnly, 'format' => 'int',
            'sub' => 'included in the figure above; not a confirmed printer failure, still open for investigation', 'tone' => null];
        $vm['cards'][] = ['id' => 'U', 'label' => 'Bills with uncertain records', 'value' => count($uncertainBills), 'format' => 'int', 'sub' => 'inferred, never counted as a failure',
            'tone' => $uncertainBills ? 'warn' : null];
        $vm['cards'][] = ['id' => 'Q6b', 'label' => 'Staff-reported incidents', 'value' => array_sum($o['Q6b_staff_reported_incidents']['by_category']), 'format' => 'int',
            'sub' => 'staff statements, never added to Q6'];
        $kc = $o['Q10_monitoring_coverage']['by_stream']['kitchen_lines']['rate'] ?? null;
        $vm['cards'][] = ['id' => 'Q10', 'label' => 'Kitchen lines monitored', 'value' => $kc, 'format' => 'pct', 'sub' => $kc === null ? 'not monitored in this period' : 'of the elapsed period',
            'tone' => $kc !== null && $kc < 0.95 ? 'warn' : null];
        if ($req->filters !== []) {
            $vm['notes'][] = 'The cards are for the whole period. With filters, the table shows ' . count($missingBills) . ' bill(s) with missing and ' . count($uncertainBills) . ' with uncertain records.';
        }
        $byDay = [];
        foreach ($this->metrics->oversightByDay($w) as $d => $x) {
            $byDay[] = ['day' => $d, 'missing' => $x['Q6_bills_with_missing_records'], 'incidents' => $x['Q6b_staff_reported_incidents']];
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Findings', 'hint' => 'Each finding names the sales lines with no kitchen record. Missing: system-detected inside monitoring coverage. Uncertain: inferred (configuration or coverage at the time not observed).',
            'columns' => [['key' => 'subject_at', 'label' => 'Sold (WIB)', 'format' => 'text'], ['key' => 'reference', 'label' => 'Reference', 'format' => 'cell'],
                ['key' => 'kind', 'label' => 'Evidence', 'format' => 'badge'], ['key' => 'finding', 'label' => 'Finding', 'format' => 'text'], ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
                ...($can['details'] ? [['key' => 'bill', 'label' => 'Bill', 'format' => 'id'], ['key' => 'table', 'label' => 'Table', 'format' => 'text']] : []),
                ['key' => 'items', 'label' => 'Items', 'format' => 'text'], ['key' => 'terminal', 'label' => 'POS terminal', 'format' => 'text'],
                ['key' => 'coverage', 'label' => 'At the time', 'format' => 'badge'], ['key' => 'context', 'label' => 'Context', 'format' => 'text'],
                ['key' => 'links', 'label' => '', 'format' => 'links', 'sort' => false]],
            'rows' => $table, 'empty' => 'No missing or uncertain kitchen record was found in this period.'], $req, 'subject_at', 'asc');
        $vm['tables'][] = ['id' => 'by-day', 'title' => 'By day', 'hint' => 'Q6 by the sale time; staff-reported incidents by the report time. Two series, never added together.',
            'columns' => [['key' => 'day', 'label' => 'Day', 'format' => 'text'], ['key' => 'missing', 'label' => 'Bills with missing records', 'format' => 'int'],
                ['key' => 'incidents', 'label' => 'Staff-reported incidents', 'format' => 'int']], 'rows' => $byDay];
        if (! $can['details']) {
            $vm['hidden'][] = 'Bill and table columns need restricted report details (' . self::PERM_DETAILS . ').';
        }
        $vm['notes'][] = '“' . \App\Services\Kitchen\Exceptions\DirectPaymentPattern::LABEL . '”: ' . \App\Services\Kitchen\Exceptions\DirectPaymentPattern::HINT
            . ' Such bills stay in “Bills with missing records”; physical printing is not observable.';
        $vm['notes'][] = 'A sale with no kitchen record is “missing” only when the portal was monitoring both sales and kitchen records at the time and the item was routed to a Kitchen Display printer. Otherwise it is “uncertain” and kept for investigation.';
        $vm['reconcile'] = ['Q6' => $q6];

        return $vm;
    }

    // ── 3. Station Activity ─────────────────────────────────────────────────────────────────

    private function stationActivity(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can, ?array $scope): array
    {
        $modes = [];
        $notLive = 0;
        $r = $this->pass($w, $opt, $ctx, null, function (array $s, array $facts) use (&$modes, &$notLive) {
            foreach ($facts as $f) {
                foreach ($f['requirements'] as $q) {
                    if ($q['counted'] && $q['visible']) {
                        $m = $q['mode'] ?? 'not_recorded';
                        $modes[$q['station_key']][$m] = ($modes[$q['station_key']][$m] ?? 0) + 1;
                        $notLive += $m !== 'observation' && $q['timing_basis'] !== 'observed' && $q['timing_basis'] !== 'scheduled' ? 1 : 0;
                    }
                }
            }
        });
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $v = $r['figures']['volume'];
        $t = $r['figures']['time'];
        $act = $req->filters === [] && $req->query->filter->isEmpty() ? $this->metrics->activity(AnalyticsWindow::days($w->firstDate, $w->lastDate, AnalyticsWindow::ACTIVITY, $w->asOfString())) : null;
        $rows = [];
        foreach ($v['V4_station_work_items']['by_station'] as $sk => $n) {
            $st = $v['V7_station_status'][$sk] ?? [];
            $m = $modes[$sk] ?? [];
            $row = ['station' => $ctx->station((int) $sk), 'work' => $n];
            foreach (array_keys(self::STAGES) as $k) {
                $row[$k] = $st[$k] ?? 0;
            }
            $row['mode'] = ['text' => implode(', ', array_map(static fn ($k, $c) => (self::MODE_LABELS[$k] ?? $k) . ' ' . $c, array_keys($m), $m)) ?: '—', 'sort' => $m['preparation'] ?? 0];
            if ($act !== null) {
                foreach (['A1_acknowledgements' => 'a1', 'A2_preparation_starts' => 'a2', 'A4_full_readiness' => 'a4'] as $k => $col) {
                    $row[$col] = $act[$k][$sk] ?? 0;
                }
            }
            if ($can['performance']) {
                $row['t2'] = $t['T2']['by_station'][$sk]['median'] ?? null;
                $row['t5'] = $t['T5']['by_station'][$sk]['median'] ?? null;
            }
            $rows[] = $row;
        }
        $cols = [['key' => 'station', 'label' => 'Station', 'format' => 'text'], ['key' => 'work', 'label' => 'Station work', 'format' => 'int']];
        foreach (self::STAGES as $k => $l) {
            $cols[] = ['key' => $k, 'label' => $l, 'format' => 'int'];
        }
        $cols[] = ['key' => 'mode', 'label' => 'Recorded workflow', 'format' => 'cell'];
        if ($act !== null) {
            array_push($cols, ['key' => 'a1', 'label' => 'Acknowledgements (event day)', 'format' => 'int'], ['key' => 'a2', 'label' => 'Starts (event day)', 'format' => 'int'],
                ['key' => 'a4', 'label' => 'Ready (event day)', 'format' => 'int']);
        } else {
            $vm['notes'][] = 'Activity by event time is not filtered by items or the investigation filters, so it is left out while they are active.';
        }
        if ($can['performance']) {
            array_push($cols, ['key' => 't2', 'label' => 'Median T2', 'format' => 'dur'], ['key' => 't5', 'label' => 'Median T5', 'format' => 'dur']);
        } else {
            $vm['hidden'][] = 'Timings need kitchen.analytics.performance.';
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Stations', 'hint' => 'Station work of the period\'s sends (V4, V7). An item prepared at two stations is station work at each, and one order item.',
            'columns' => $cols, 'rows' => $rows, 'empty' => 'No station work in this selection.'], $req, 'work');
        $ex = $v['V4_station_work_items']['excluded'];
        if (array_sum($ex) > 0) {
            $vm['notes'][] = "Not counted as station work: {$ex['ignored']} ignored (legacy printer or excluded) and {$ex['observer']} observer placement(s) (information only, never preparation).";
        }
        $vm['notes'][] = 'Observation-only stations display work without recording staff actions: their work stays “awaiting acknowledgement” and gives no timing. This is not staff performance.';
        if ($notLive > 0) {
            $vm['notes'][] = number_format($notLive) . ' station work item(s) were not observed live (historical import or outside monitoring coverage): their status is the one recorded at import, usually “awaiting acknowledgement”. No screen showed them, so that status is not a delay.';
        }
        $vm['reconcile'] = ['V4' => $v['V4_station_work_items'], 'V7' => $v['V7_station_status']];

        return $vm;
    }

    private const MODE_LABELS = ['preparation' => 'Preparation', 'acknowledgement' => 'Acknowledgement', 'observation' => 'Observation', 'not_recorded' => 'Not recorded'];

    // ── 4. Item Preparation ─────────────────────────────────────────────────────────────────

    private function itemPreparation(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $r = $this->pass($w, $opt, $ctx, function (array $s, array $facts) use ($ctx) {
            $g = [];
            foreach ($facts as $f) {
                $g['item|' . $f['item_key']][] = $f;
                $c = $ctx->categoryOf[$f['line_id']] ?? null;
                $g['cat|' . ($c ?? 'none')][] = $f;
            }

            return $g;
        }, null, ['T3', 'T5']);
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $q2 = $r['figures']['quality']['Q2_preparation_completion'];
        $vm['cards'][] = ['id' => 'Q2', 'label' => 'Preparation completed', 'value' => $q2['rate'], 'format' => 'pct', 'sub' => $q2['numerator'] . ' of ' . $q2['denominator'] . ' tracked station work'];
        $items = [];
        $cats = [];
        foreach ($r['groups'] as $key => $state) {
            [$kind, $id] = explode('|', $key, 2);
            $fig = $this->metrics->groupFigures($state, $opt);
            $vol = $fig['volume'];
            $row = ['lines' => $vol['V3_order_lines'], 'q2' => $fig['quality']['Q2_preparation_completion']['rate']];
            if ($kind === 'item') {
                $c = $vol['V5_customer_quantity'][$id] ?? null;
                $row += ['item' => self::itemName($id, (string) ($c['label'] ?? '')), 'sent' => $c['sent'] ?? null, 'active' => $c['active'] ?? null, 'cancelled' => $c['cancelled'] ?? null,
                    'stations' => implode(', ', array_map(fn ($sk) => $ctx->station((int) $sk), array_keys($vol['V4_station_work_items']['by_station'])))];
            } else {
                $row += ['category' => $id === 'none' ? 'Not recorded (unlinked item)' : ($ctx->categoryNames[(int) $id] ?? "Category {$id}"), 'items' => count($vol['V5_customer_quantity'])];
            }
            if ($can['performance']) {
                $row += ['t3' => $fig['time']['T3']['median'], 't5' => $fig['time']['T5']['median'], 't5p90' => $fig['time']['T5']['p90'], 't5n' => $fig['time']['T5']['n']];
            }
            $kind === 'item' ? $items[] = $row : $cats[] = $row;
        }
        $perf = $can['performance'] ? [['key' => 't3', 'label' => 'Median T3', 'format' => 'dur'], ['key' => 't5', 'label' => 'Median T5', 'format' => 'dur'],
            ['key' => 't5p90', 'label' => 'P90 T5', 'format' => 'dur'], ['key' => 't5n', 'label' => 'T5 samples', 'format' => 'int']] : [];
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Items', 'hint' => 'Quantities per item only (Quinos records no unit): never added across items. Partly visible items count lines only.',
            'columns' => [['key' => 'item', 'label' => 'Item', 'format' => 'text'], ['key' => 'lines', 'label' => 'Lines', 'format' => 'int'],
                ['key' => 'sent', 'label' => 'Sent', 'format' => 'qty'], ['key' => 'active', 'label' => 'Active', 'format' => 'qty'], ['key' => 'cancelled', 'label' => 'Cancelled', 'format' => 'qty'],
                ['key' => 'stations', 'label' => 'Stations', 'format' => 'text'], ['key' => 'q2', 'label' => 'Prepared', 'format' => 'pct'], ...$perf],
            'rows' => $items, 'empty' => 'No item matches this selection.'], $req, 'lines');
        $vm['tables'][] = ['id' => 'categories', 'title' => 'Categories', 'hint' => 'The Quinos category of each item in force when it was sent.',
            'columns' => [['key' => 'category', 'label' => 'Category', 'format' => 'text'], ['key' => 'items', 'label' => 'Items', 'format' => 'int'], ['key' => 'lines', 'label' => 'Lines', 'format' => 'int'],
                ['key' => 'q2', 'label' => 'Prepared', 'format' => 'pct'], ...array_slice($perf, 0, 3)], 'rows' => $cats];
        if (! $can['performance']) {
            $vm['hidden'][] = 'Preparation times need kitchen.analytics.performance.';
        }
        $vm['reconcile'] = ['V5' => $r['figures']['volume']['V5_customer_quantity'], 'Q2' => $q2];

        return $vm;
    }

    // ── 5. Acknowledgement Performance ──────────────────────────────────────────────────────

    private function acknowledgement(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $r = $this->pass($w, $opt, $ctx, function (array $s, array $facts) use ($w) {
            if ($s['send_at'] === null) {
                return [];
            }
            $local = Carbon::parse($s['send_at'], config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE);

            return ['hour|' . $local->format('H') => null, 'day|' . ($w->basis === AnalyticsWindow::BUSINESS ? (string) $s['business_date'] : $w->operationalDate($s['send_at'])) => null];
        }, null, ['T2']);
        return $this->ackFromPass($vm, $req, $w, $opt, $ctx, $can, $r);
    }

    private function ackFromPass(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can, array $r): array
    {
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $t2 = $r['figures']['time']['T2'];
        $q1 = $r['figures']['quality']['Q1_ack_compliance'];
        $vm['cards'][] = ['id' => 'T2', 'label' => 'Median acknowledgement', 'value' => $t2['median'], 'format' => 'dur', 'sub' => 'P90 ' . self::d($t2['p90']) . ' · P95 ' . self::d($t2['p95']) . ' · n ' . $t2['n']];
        $vm['cards'][] = ['id' => 'Q1', 'label' => 'Acknowledged in time', 'value' => $q1['rate'], 'format' => 'pct',
            'sub' => $q1['numerator'] . ' of ' . $q1['denominator'] . ' (late ' . $q1['late'] . ', overdue open ' . $q1['overdue_open'] . ')'];
        $vm['cards'][] = ['id' => 'T2o', 'label' => 'Still unacknowledged', 'value' => $t2['outstanding'], 'format' => 'int', 'sub' => 'live work awaiting acknowledgement'];
        $rows = [];
        foreach ($t2['by_station'] ?? [] as $sk => $s) {
            $rows[] = self::statRow($ctx->station((int) $sk), $s);
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'By station', 'hint' => 'T2: work eligible at the station → acknowledged (portal clock at both ends). Only work observed live counts.',
            'columns' => self::statColumns('Station', $can['diagnostics']), 'rows' => $rows, 'empty' => 'No acknowledgement evidence in this selection.'], $req, 'n');
        $hours = $days = [];
        foreach ($r['groups'] as $key => $state) {
            [$kind, $id] = explode('|', $key, 2);
            $f = $this->metrics->groupFigures($state, $opt);
            $row = self::statRow($kind === 'hour' ? $id . ':00' : $id, $f['time']['T2'], ['q1' => $f['quality']['Q1_ack_compliance']['rate']]);
            $kind === 'hour' ? $hours[$id] = $row : $days[$id] = $row;
        }
        ksort($hours);
        ksort($days);
        $cols = [...self::statColumns('Send hour (WIB)', false), ['key' => 'q1', 'label' => 'In time', 'format' => 'pct']];
        $vm['tables'][] = ['id' => 'hours', 'title' => 'By send hour', 'columns' => $cols, 'rows' => array_values($hours)];
        if (count($days) > 1) {
            $cols[0]['label'] = $w->basis === AnalyticsWindow::BUSINESS ? 'Business date' : 'Send date';
            $vm['tables'][] = ['id' => 'days', 'title' => 'By day', 'columns' => $cols, 'rows' => array_values($days)];
        }
        $excl = $t2['excluded_by_reason'] ?? [];
        if (($excl['not_observed_live'] ?? 0) > 0) {
            $vm['notes'][] = $excl['not_observed_live'] . ' acknowledgement(s) of historical imports are excluded (not observed live): their timing cannot describe the kitchen.';
        }
        $vm['notes'][] = 'Q1 judges each acknowledgement against the station\'s threshold in force when the work became eligible (' . $q1['threshold_basis'] . ').';
        $vm['notes'][] = 'Observation-only and acknowledgement-free work has no acknowledgement: it is outside T2, never a zero time.';
        $vm['reconcile'] = ['T2' => $t2, 'Q1' => $q1];

        return $vm;
    }

    /** A short duration for card subtitles. */
    private static function d(?float $s): string
    {
        if ($s === null) {
            return 'n/a';
        }
        $s = (int) round($s);

        return $s < 60 ? "{$s} s" : ($s < 3600 ? intdiv($s, 60) . ' min ' . ($s % 60) . ' s' : intdiv($s, 3600) . ' h ' . intdiv($s % 3600, 60) . ' min');
    }

    // ── 6. Preparation Time ─────────────────────────────────────────────────────────────────

    private function preparationTime(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $r = $this->pass($w, $opt, $ctx, function (array $s, array $facts) use ($ctx) {
            $g = [];
            foreach ($facts as $f) {
                $g['item|' . $f['item_key']][] = $f;
                $g['cat|' . ($ctx->categoryOf[$f['line_id']] ?? 'none')][] = $f;
            }

            return $g;
        }, null, ['T3', 'T5']);
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $t = $r['figures']['time'];
        foreach (['T3' => 'Acknowledgement → start', 'T4' => 'Start → first ready', 'T5' => 'Start → fully ready'] as $k => $l) {
            $vm['cards'][] = ['id' => $k, 'label' => $l . " ({$k})", 'value' => $t[$k]['median'], 'format' => 'dur', 'sub' => 'P90 ' . self::d($t[$k]['p90']) . ' · P95 ' . self::d($t[$k]['p95']) . ' · n ' . $t[$k]['n']];
        }
        $rows = [];
        foreach (['T3', 'T4', 'T5'] as $k) {
            foreach ($t[$k]['by_station'] ?? [] as $sk => $s) {
                $rows[] = self::statRow($ctx->station((int) $sk), $s, ['stage' => $k]);
            }
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'By station', 'hint' => 'Stations that record preparation only (Full preparation workflow). Corrected work is excluded.',
            'columns' => [['key' => 'stage', 'label' => 'Stage', 'format' => 'text'], ...self::statColumns('Station', $can['diagnostics'])], 'rows' => $rows,
            'empty' => 'No preparation timing in this selection: no station recorded preparation.'], $req, 'n');
        $items = $cats = [];
        foreach ($r['groups'] as $key => $state) {
            [$kind, $id] = explode('|', $key, 2);
            $f = $this->metrics->groupFigures($state, $opt);
            if ($f['time']['T5']['n'] === 0 && $f['time']['T5']['outstanding'] === 0 && $f['time']['T3']['n'] === 0) {
                continue;
            }
            $name = $kind === 'item' ? self::itemName($id, (string) ($f['volume']['V5_customer_quantity'][$id]['label'] ?? ''))
                : ($id === 'none' ? 'Not recorded (unlinked item)' : ($ctx->categoryNames[(int) $id] ?? "Category {$id}"));
            $row = self::statRow($name, $f['time']['T5'], ['t3' => $f['time']['T3']['median']]);
            $kind === 'item' ? $items[] = $row : $cats[] = $row;
        }
        $cols = [...self::statColumns('Item', false), ['key' => 't3', 'label' => 'Median T3', 'format' => 'dur']];
        $vm['tables'][] = ['id' => 'items', 'title' => 'Items (T5)', 'columns' => $cols, 'rows' => $items, 'empty' => 'No item with preparation timing.'];
        $cols[0]['label'] = 'Category';
        $vm['tables'][] = ['id' => 'categories', 'title' => 'Categories (T5)', 'columns' => $cols, 'rows' => $cats];
        if ($r['all'] !== null) {
            $edges = [0, 120, 300, 600, 900, 1200, 1800];
            $counts = $r['all']->distribution('T5', $edges);
            $labels = ['< 2 min', '2–5 min', '5–10 min', '10–15 min', '15–20 min', '20–30 min', '30 min or more'];
            $vm['tables'][] = ['id' => 'distribution', 'title' => 'T5 distribution', 'columns' => [['key' => 'band', 'label' => 'Start → fully ready', 'format' => 'text'],
                ['key' => 'n', 'label' => 'Station work', 'format' => 'int']], 'rows' => array_map(static fn ($l, $n) => ['band' => $l, 'n' => $n], $labels, $counts)];
        }
        $vm['notes'][] = 'Stations in Observation Only or Acknowledgement Only record no preparation: their work is outside T3–T5, never a zero time.';
        $vm['reconcile'] = ['T3' => $t['T3'], 'T4' => $t['T4'], 'T5' => $t['T5']];

        return $vm;
    }

    // ── 7. Expo and Multi-Station Coordination ──────────────────────────────────────────────

    private function coordination(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $rows = self::rowStore($req);
        $c = $this->metrics->coordination($w, $opt, function (array $s, array $facts) use ($ctx, &$rows, $can, $req) {
            $facts = $ctx->keep($s, $facts) ?? [];
            foreach ($facts as $f) {
                if ($f['active_m'] <= 0) {
                    continue;
                }
                $st = [];
                foreach ($f['requirements'] as $q) {
                    if ($q['counted'] && $q['station_key'] > 0) {
                        $st[$q['station_key']] = $q;
                    }
                }
                if (count($st) < 2) {
                    continue;
                }
                $l = $ctx->sendLabels($s);
                $rows[] = ['send_at' => ['text' => self::label($s), 'sort' => $s['send_at']], 'bill' => $can['details'] ? $s['bill'] : null, 'table' => $can['details'] ? $l['table'] : null,
                    'item' => $f['description'], 'stations' => implode(' · ', array_map(fn ($sk, $q) => $ctx->station((int) $sk) . ': ' . ($q['visible'] ? (self::STAGES[$f['active_m'] > 0 ? $q['status'] : 'cancelled'] ?? $q['status']) : 'not in your scope'), array_keys($st), $st)),
                    'visibility' => ['text' => $f['visibility'] === 'full' ? 'Every station' : 'Partly visible', 'tone' => $f['visibility'] === 'full' ? null : 'warn', 'sort' => $f['visibility']],
                    'links' => $can['details'] && ! $req->export ? $this->journeyLinks($s['bill'], $can, $req) : []];
            }

            return $facts;
        }, fn (array $chunk) => $ctx->prepare($chunk));
        $vm['cards'][] = ['id' => 'X1', 'label' => 'Multi-station items', 'value' => $c['X1_multi_station_items'], 'format' => 'int', 'sub' => 'each counted once'];
        if ($c['X1a_partly_visible_items'] > 0) {
            $vm['cards'][] = ['id' => 'X1a', 'label' => 'Partly visible', 'value' => $c['X1a_partly_visible_items'], 'format' => 'int', 'sub' => 'other stations outside your scope'];
        }
        if ($can['performance']) {
            $x2 = $c['X2_readiness_spread'];
            $vm['cards'][] = ['id' => 'X2', 'label' => 'Readiness spread', 'value' => $x2['median'], 'format' => 'dur', 'sub' => 'first → last station ready · P90 ' . self::d($x2['p90']) . ' · n ' . $x2['n']];
            $vm['cards'][] = ['id' => 'X2x', 'label' => 'Spread not available', 'value' => $x2['excluded'], 'format' => 'int',
                'sub' => ($x2['excluded_by_reason']['readiness_not_tracked'] ?? 0) . ' with a station not recording readiness; ' . $x2['outstanding'] . ' not ready everywhere yet'];
        } else {
            $vm['hidden'][] = 'Readiness spread and journey times need kitchen.analytics.performance.';
        }
        $combos = [];
        foreach ($c['X3_station_combinations'] as $k => $n) {
            $combos[] = ['stations' => implode(' + ', array_map(fn ($sk) => $ctx->station((int) $sk), explode('+', $k))), 'items' => $n];
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Multi-station items', 'hint' => 'Items whose station work is at two or more stations. Status per station as of now.',
            'columns' => [['key' => 'send_at', 'label' => 'Sent (WIB)', 'format' => 'text'], ...($can['details'] ? [['key' => 'bill', 'label' => 'Bill', 'format' => 'id'], ['key' => 'table', 'label' => 'Table', 'format' => 'text']] : []),
                ['key' => 'item', 'label' => 'Item', 'format' => 'text'], ['key' => 'stations', 'label' => 'Stations', 'format' => 'text'], ['key' => 'visibility', 'label' => 'Visible', 'format' => 'badge'],
                ['key' => 'links', 'label' => '', 'format' => 'links', 'sort' => false]],
            'rows' => $rows, 'empty' => 'No item was prepared at more than one station in this selection.'], $req, 'send_at');
        $vm['tables'][] = ['id' => 'combinations', 'title' => 'Station combinations', 'columns' => [['key' => 'stations', 'label' => 'Stations', 'format' => 'text'], ['key' => 'items', 'label' => 'Items', 'format' => 'int']], 'rows' => $combos];
        if ($can['performance']) {
            $cmp = [];
            foreach (['single' => 'One station', 'multi' => 'Several stations'] as $k => $l) {
                $f = isset($c['states'][$k]) ? $this->metrics->groupFigures($c['states'][$k], $opt) : null;
                $cmp[] = ['group' => $l, 'items' => $f['volume']['V3_order_lines'] ?? 0, 't7' => $f['time']['T7']['median'] ?? null, 't12' => $f['time']['T12']['median'] ?? null,
                    't12p90' => $f['time']['T12']['p90'] ?? null, 'v10' => $f['volume']['V10_order_completion']['rate'] ?? null];
            }
            $vm['tables'][] = ['id' => 'compare', 'title' => 'One station or several', 'hint' => 'T7 fully ready → fully collected; T12 first observation → fully served.',
                'columns' => [['key' => 'group', 'label' => 'Items prepared at', 'format' => 'text'], ['key' => 'items', 'label' => 'Items', 'format' => 'int'],
                    ['key' => 't7', 'label' => 'Median T7', 'format' => 'dur'], ['key' => 't12', 'label' => 'Median T12', 'format' => 'dur'], ['key' => 't12p90', 'label' => 'P90 T12', 'format' => 'dur'],
                    ['key' => 'v10', 'label' => 'Orders served', 'format' => 'pct']], 'rows' => $cmp];
        }
        $vm['notes'][] = 'A multi-station item is one order item. Its station work is counted at each station in Station Activity, never added to the item count.';
        $vm['reconcile'] = ['X1' => $c['X1_multi_station_items'], 'X2' => $c['X2_readiness_spread']];

        return $vm;
    }

    // ── 8. Collection and Serving ───────────────────────────────────────────────────────────

    private function collectionServing(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $r = $this->pass($w, $opt, $ctx);
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $q = $r['figures']['quality'];
        $vm['cards'][] = ['id' => 'Q3', 'label' => 'Fully collected', 'value' => $q['Q3_collection_completion']['rate'], 'format' => 'pct', 'sub' => $q['Q3_collection_completion']['numerator'] . ' of ' . $q['Q3_collection_completion']['denominator'] . ' items'];
        $vm['cards'][] = ['id' => 'Q4', 'label' => 'Fully served', 'value' => $q['Q4_serving_completion']['rate'], 'format' => 'pct', 'sub' => $q['Q4_serving_completion']['numerator'] . ' of ' . $q['Q4_serving_completion']['denominator'] . ' items'];
        $t = $r['figures']['time'];
        if ($can['performance']) {
            $rows = [];
            foreach (['T6' => 'Ready → first collected', 'T7' => 'Ready → fully collected', 'T8' => 'Collected → first served', 'T9' => 'Collected → fully served',
                'T10' => 'In hand → served (per event)', 'T11' => 'Ready → handed over (takeaway)', 'T12' => 'First seen → fully served'] as $k => $l) {
                $rows[] = self::statRow("{$k} {$l}", $t[$k]);
            }
            $vm['tables'][] = ['id' => 'times', 'title' => 'Journey times', 'hint' => 'Fully visible items only. Items from stations that record no readiness are excluded, never zero.',
                'columns' => self::statColumns('Stage', $can['diagnostics']), 'rows' => $rows];
        } else {
            $vm['hidden'][] = 'Journey times need kitchen.analytics.performance.';
        }
        $items = [];
        foreach ($r['figures']['volume']['V8_service_quantity'] as $key => $s) {
            $items[] = ['item' => self::itemName($key, (string) ($r['figures']['volume']['V5_customer_quantity'][$key]['label'] ?? '')), 'active' => $r['figures']['volume']['V5_customer_quantity'][$key]['active'] ?? null] + $s;
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Service by item', 'hint' => 'Quantities per item (no unit is recorded): never added across items.',
            'columns' => [['key' => 'item', 'label' => 'Item', 'format' => 'text'], ['key' => 'active', 'label' => 'Active', 'format' => 'qty'], ['key' => 'collected', 'label' => 'Collected', 'format' => 'qty'],
                ['key' => 'served', 'label' => 'Served at table', 'format' => 'qty'], ['key' => 'handed_over', 'label' => 'Handed over', 'format' => 'qty'], ['key' => 'direct', 'label' => 'Served direct', 'format' => 'qty'],
                ['key' => 'returned', 'label' => 'Returned', 'format' => 'qty'], ['key' => 'outstanding', 'label' => 'Still to serve', 'format' => 'qty']],
            'rows' => $items, 'empty' => 'No service record in this selection.'], $req, 'active');
        $modes = $r['figures']['volume']['V9_service_modes'];
        $vm['tables'][] = ['id' => 'modes', 'title' => 'Service workflow recorded', 'columns' => [['key' => 'mode', 'label' => 'Workflow', 'format' => 'text'], ['key' => 'n', 'label' => 'Items', 'format' => 'int']],
            'rows' => array_map(static fn ($k, $n) => ['mode' => ['full' => 'Full service', 'direct' => 'Direct', 'takeaway' => 'Takeaway', 'not_recorded' => 'Not recorded'][$k] ?? $k, 'n' => $n], array_keys($modes), $modes)];
        $bases = $q['Q13_handler_attribution_basis'];
        $vm['tables'][] = ['id' => 'handlers', 'title' => 'Who recorded the service (basis)', 'hint' => 'How the handler was recorded, never who: no person is named or ranked.',
            'columns' => [['key' => 'basis', 'label' => 'Basis', 'format' => 'text'], ['key' => 'n', 'label' => 'Service events', 'format' => 'int']],
            'rows' => array_map(static fn ($k, $n) => ['basis' => ['self_reported' => 'Self-reported', 'selected_on_shared_screen' => 'Selected on a shared screen', 'supervisor_recorded' => 'Supervisor recorded', 'not_recorded' => 'Not recorded'][$k] ?? $k, 'n' => $n], array_keys($bases), $bases)];
        $vm['notes'][] = 'A handler selected on a shared screen is not verified performance.';
        $vm['reconcile'] = ['Q3' => $q['Q3_collection_completion'], 'Q4' => $q['Q4_serving_completion'], 'V8' => $r['figures']['volume']['V8_service_quantity']];

        return $vm;
    }

    // ── 9. Cancellations and Voids ──────────────────────────────────────────────────────────

    private function cancellations(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $voidBills = [];
        $notices = [];
        $r = $this->pass($w, $opt, $ctx, null, function (array $s, array $facts) use ($ctx, &$voidBills, &$notices) {
            if ($ctx->sendLabels($s)['bill_void']) {
                $voidBills[$s['bill']] = true;
            }
            foreach ($facts as $f) {
                foreach ($f['requirements'] as $q) {
                    if ($q['counted'] && $q['visible'] && $q['cancel_notice'] !== null) {
                        $notices[$q['station_key']] = ($notices[$q['station_key']] ?? 0) + 1;
                    }
                }
            }
        });
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $q5 = $r['figures']['quality']['Q5_cancellation'];
        $v = $r['figures']['volume'];
        $vm['cards'][] = ['id' => 'Q5', 'label' => 'Lines cancelled', 'value' => $q5['rate'], 'format' => 'pct', 'sub' => $q5['numerator'] . ' fully, ' . $q5['partly_cancelled_lines'] . ' partly, of ' . $q5['denominator']];
        $vm['cards'][] = ['id' => 'VB', 'label' => 'Voided bills', 'value' => count($voidBills), 'format' => 'int', 'sub' => 'bills of these sends voided in Quinos'];
        $vm['cards'][] = ['id' => 'V3c', 'label' => 'Void sends', 'value' => $v['V3c_void_send_lines'], 'format' => 'int',
            'sub' => $v['V3c_void_send_lines'] === null ? 'not shown for a restricted view' : 'negative kitchen lines Quinos sent (evidence, never subtracted again)'];
        $items = [];
        foreach ($v['V5_customer_quantity'] as $key => $c) {
            if ($c['cancelled'] > 0) {
                $items[] = ['item' => self::itemName($key, $c['label']), 'lines' => $c['lines'], 'sent' => $c['sent'], 'cancelled' => $c['cancelled'], 'active' => $c['active']];
            }
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Cancelled by item', 'hint' => 'Quantity cancelled after sending (confirmed voids), per item.',
            'columns' => [['key' => 'item', 'label' => 'Item', 'format' => 'text'], ['key' => 'lines', 'label' => 'Lines', 'format' => 'int'], ['key' => 'sent', 'label' => 'Sent', 'format' => 'qty'],
                ['key' => 'cancelled', 'label' => 'Cancelled', 'format' => 'qty'], ['key' => 'active', 'label' => 'Still active', 'format' => 'qty']],
            'rows' => $items, 'empty' => 'Nothing was cancelled in this selection.'], $req, 'cancelled');
        $st = [];
        foreach ($v['V7_station_status'] as $sk => $s) {
            $st[] = ['station' => $ctx->station((int) $sk), 'cancelled' => $s['cancelled'] ?? 0, 'notices' => $notices[$sk] ?? 0];
        }
        $vm['tables'][] = ['id' => 'stations', 'title' => 'At the stations', 'hint' => 'Station work of cancelled items, and the cancellation notices shown to the station.',
            'columns' => [['key' => 'station', 'label' => 'Station', 'format' => 'text'], ['key' => 'cancelled', 'label' => 'Work cancelled', 'format' => 'int'], ['key' => 'notices', 'label' => 'Cancellation notices', 'format' => 'int']], 'rows' => $st];
        $vm['reconcile'] = ['Q5' => $q5];

        return $vm;
    }

    // ── 10. Recovery and Reprints ───────────────────────────────────────────────────────────

    private function recovery(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can, ?array $scope): array
    {
        $r = $this->pass($w, $opt, $ctx);
        $q7 = $r['figures']['quality']['Q7_recovery_requests'];
        $q8 = $r['figures']['quality']['Q8_recovery_receipt_reported'];
        $vm['cards'][] = ['id' => 'Q7', 'label' => 'Recovery requests', 'value' => $q7['numerator'], 'format' => 'int', 'sub' => 'for ' . $q7['denominator'] . ' sends in scope; ' . $q7['outcome_unknown'] . ' outcome unknown'];
        $vm['cards'][] = ['id' => 'Q8', 'label' => 'Receipt reported', 'value' => $q8['rate'], 'format' => 'pct', 'sub' => $q8['numerator'] . ' of ' . $q8['denominator'] . ' handed off · staff statement'];
        $db = DB::connection((string) config('kitchen.app_connection'));
        $q = $db->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
            ->where('a.requested_at', '>=', $w->fromString())->where('a.requested_at', '<', $w->toString())->where('a.requested_at', '<=', $w->asOfString());
        if ($scope !== null) {
            $q->whereIn('c.station_key', $scope === [] ? [-1] : $scope);
        }
        $rows = [];
        foreach ($q->orderBy('a.requested_at')->get(['a.reference', 'a.status', 'a.method', 'a.reason_code', 'a.requested_at', 'a.handed_off_at', 'a.receipt_reported_at', 'a.outcome_unknown_at',
            'c.station_key', 'c.source_order_id', 'c.quinos_sales_id_at_send']) as $a) {
            if ((isset($req->filters['bill']) && (int) $a->quinos_sales_id_at_send !== $req->filters['bill'])) {
                continue;
            }
            $rows[] = ['requested_at' => ['text' => self::local((string) $a->requested_at), 'sort' => (string) $a->requested_at], 'reference' => (string) $a->reference,
                'station' => $ctx->station((int) $a->station_key), 'bill' => $can['details'] ? (int) $a->quinos_sales_id_at_send : null,
                'reason' => str_replace('_', ' ', (string) $a->reason_code), 'status' => str_replace('_', ' ', (string) $a->status),
                'handed' => $a->handed_off_at === null ? null : self::local((string) $a->handed_off_at),
                'reported' => $a->receipt_reported_at === null ? null : self::local((string) $a->receipt_reported_at), 'paper' => 'Not observable',
                'links' => $can['links']['recovery'] && $a->source_order_id ? [['text' => 'Recovery', 'url' => route('kitchen.recovery.show', ['order' => (int) $a->source_order_id, 'station' => (int) $a->station_key])]] : []];
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Recovery requests', 'hint' => 'Portal recovery requests by request time. “Receipt reported” is what staff said, not printer confirmation.',
            'columns' => [['key' => 'requested_at', 'label' => 'Requested (WIB)', 'format' => 'text'], ['key' => 'reference', 'label' => 'Reference', 'format' => 'text'], ['key' => 'station', 'label' => 'Station', 'format' => 'text'],
                ...($can['details'] ? [['key' => 'bill', 'label' => 'Bill', 'format' => 'id']] : []), ['key' => 'reason', 'label' => 'Reason', 'format' => 'text'], ['key' => 'status', 'label' => 'Status', 'format' => 'text'],
                ['key' => 'handed', 'label' => 'Handed off', 'format' => 'text'], ['key' => 'reported', 'label' => 'Receipt reported', 'format' => 'text'], ['key' => 'paper', 'label' => 'Paper printed', 'format' => 'text'],
                ['key' => 'links', 'label' => '', 'format' => 'links', 'sort' => false]],
            'rows' => $rows, 'empty' => 'No recovery was requested in this period.'], $req, 'requested_at');
        $by = [];
        foreach ($this->metrics->recoveryByStation($w, $scope) as $sk => $x) {
            $by[] = ['station' => $ctx->station((int) $sk), 'requested' => $x['requested'], 'unknown' => $x['outcome_unknown']];
        }
        $vm['tables'][] = ['id' => 'stations', 'title' => 'By station (A8)', 'columns' => [['key' => 'station', 'label' => 'Station', 'format' => 'text'], ['key' => 'requested', 'label' => 'Requested', 'format' => 'int'],
            ['key' => 'unknown', 'label' => 'Outcome unknown', 'format' => 'int']], 'rows' => $by];
        if ($can['whole']) {
            $reprints = $db->table('kitchen_activity_events')->whereIn('event_type', ['reprint_order', 'reprint_receipt'])->where('source_at', '>=', $w->fromString())->where('source_at', '<', $w->toString())
                ->selectRaw('event_type, COUNT(*) AS n, COUNT(DISTINCT quinos_sales_id) AS bills')->groupBy('event_type')->get()->keyBy('event_type');
            $vm['tables'][] = ['id' => 'quinos', 'title' => 'Reprints requested in Quinos', 'hint' => 'Staff actions Quinos recorded in its activity log (whole kitchen: Quinos names no station).',
                'columns' => [['key' => 'what', 'label' => 'Action', 'format' => 'text'], ['key' => 'n', 'label' => 'Times', 'format' => 'int'], ['key' => 'bills', 'label' => 'Bills', 'format' => 'int']],
                'rows' => [['what' => 'Reprint kitchen order', 'n' => (int) ($reprints['reprint_order']->n ?? 0), 'bills' => (int) ($reprints['reprint_order']->bills ?? 0)],
                    ['what' => 'Reprint receipt', 'n' => (int) ($reprints['reprint_receipt']->n ?? 0), 'bills' => (int) ($reprints['reprint_receipt']->bills ?? 0)]]];
        } else {
            $vm['hidden'][] = 'Quinos reprint activity has no station, so it is shown only with every station in scope.';
        }
        $vm['reconcile'] = ['Q7' => $q7, 'Q8' => $q8];

        return $vm;
    }

    private static function local(string $at): string
    {
        return Carbon::parse(substr($at, 0, 19), config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('Y-m-d H:i');
    }

    // ── 11. Exceptions and Incidents ────────────────────────────────────────────────────────

    private function exceptions(array $vm, ReportRequest $req, AnalyticsWindow $w, ReportContext $ctx, array $can): array
    {
        $o = $this->metrics->oversight($w);
        $q14 = $this->metrics->exceptionsByCode($w);
        $vm['cards'][] = ['id' => 'Q14', 'label' => 'Exceptions first observed', 'value' => $q14['total'], 'format' => 'int', 'sub' => 'in the period'];
        $vm['cards'][] = ['id' => 'Q9', 'label' => 'Recurred', 'value' => $o['Q9_exception_recurrence']['rate'], 'format' => 'pct', 'sub' => $o['Q9_exception_recurrence']['numerator'] . ' of ' . $o['Q9_exception_recurrence']['denominator']];
        $vm['cards'][] = ['id' => 'Q12', 'label' => 'Open investigations', 'value' => $o['Q12_unresolved_investigations']['open'], 'format' => 'int', 'sub' => 'current status'];
        $vm['cards'][] = ['id' => 'Q6b', 'label' => 'Staff-reported incidents', 'value' => array_sum($o['Q6b_staff_reported_incidents']['by_category']), 'format' => 'int', 'sub' => 'staff statements'];
        $codes = [];
        foreach ($q14['by_code'] as $code => $x) {
            $codes[] = ['code' => $code, 'title' => $x['title'], 'total' => $x['total'], 'active_now' => $x['active_now'], 'active_at_end' => $x['active_at_end']];
        }
        $db = DB::connection((string) config('kitchen.app_connection'));
        $q = $db->table('kitchen_exceptions')->whereNull('merged_into_id')->where('created_at', '<=', $w->asOfString())->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)
            ->where('first_observed_at', '>=', $w->fromString())->where('first_observed_at', '<', $w->toString());
        foreach (['bill' => 'quinos_sales_id', 'exception' => 'reference'] as $k => $col) {
            if ($req->has($k)) {
                $q->where($col, $req->filters[$k]);
            }
        }
        $rows = [];
        foreach ($q->get(['id', 'reference', 'code', 'severity', 'status', 'origin', 'quinos_sales_id', 'station', 'first_observed_at', 'recurrence_count']) as $e) {
            $rows[] = ['first' => ['text' => self::local((string) $e->first_observed_at), 'sort' => (string) $e->first_observed_at],
                'reference' => $can['links']['exceptions'] ? ['text' => (string) $e->reference, 'url' => route('kitchen.exceptions.show', (int) $e->id), 'sort' => (string) $e->reference] : (string) $e->reference,
                'title' => ExceptionCatalogue::CODES[(string) $e->code][0] ?? (string) $e->code, 'severity' => ExceptionCatalogue::SEVERITIES[(string) $e->severity] ?? (string) $e->severity,
                'status' => ExceptionCatalogue::STATUSES[(string) $e->status] ?? (string) $e->status, 'origin' => $e->origin === 'manual' ? 'Staff report' : 'System check',
                'bill' => $can['details'] ? ((int) $e->quinos_sales_id ?: null) : null, 'station' => trim((string) $e->station) ?: null, 'recurrence' => (int) $e->recurrence_count];
        }
        $vm['tables'][] = self::page(['id' => 'main', 'title' => 'Exceptions', 'hint' => 'First observed in the period. Status is the current status.',
            'columns' => [['key' => 'first', 'label' => 'First observed (WIB)', 'format' => 'text'], ['key' => 'reference', 'label' => 'Reference', 'format' => 'cell'], ['key' => 'title', 'label' => 'Finding', 'format' => 'text'],
                ['key' => 'severity', 'label' => 'Severity', 'format' => 'text'], ['key' => 'status', 'label' => 'Status', 'format' => 'text'], ['key' => 'origin', 'label' => 'Origin', 'format' => 'text'],
                ...($can['details'] ? [['key' => 'bill', 'label' => 'Bill', 'format' => 'id']] : []), ['key' => 'station', 'label' => 'Station or printer', 'format' => 'text'], ['key' => 'recurrence', 'label' => 'Recurred', 'format' => 'int']],
            'rows' => $rows, 'empty' => 'No exception was first observed in this period.'], $req, 'first');
        $vm['tables'][] = ['id' => 'codes', 'title' => 'By finding (Q14)', 'hint' => $q14['status_basis'],
            'columns' => [['key' => 'title', 'label' => 'Finding', 'format' => 'text'], ['key' => 'total', 'label' => 'First observed', 'format' => 'int'], ['key' => 'active_now', 'label' => 'Active now', 'format' => 'int'],
                ['key' => 'active_at_end', 'label' => 'Active at period end', 'format' => 'int']], 'rows' => $codes];
        $inc = $o['Q6b_staff_reported_incidents']['by_category'];
        $vm['tables'][] = ['id' => 'incidents', 'title' => 'Staff-reported incidents by category', 'columns' => [['key' => 'category', 'label' => 'Category', 'format' => 'text'], ['key' => 'n', 'label' => 'Reports', 'format' => 'int']],
            'rows' => array_map(static fn ($k, $n) => ['category' => $k === '' ? 'Not recorded' : str_replace('_', ' ', (string) $k), 'n' => $n], array_keys($inc), $inc)];
        $vm['reconcile'] = ['Q14' => $q14['total'], 'Q9' => $o['Q9_exception_recurrence']];

        return $vm;
    }

    // ── 12. Monitoring Coverage and Data Quality ────────────────────────────────────────────

    private function coverage(array $vm, ReportRequest $req, AnalyticsWindow $w, array $opt, ReportContext $ctx, array $can): array
    {
        $r = $this->pass($w, $opt, $ctx);
        $vm = $this->cohortCards($vm, $r['figures'], $req);
        $fig = $r['figures'];
        $cov = $this->metrics->monitoringCoverage($w);
        $streams = ['kitchen_orders' => 'Kitchen orders', 'kitchen_lines' => 'Kitchen lines', 'sales_lines' => 'Sales lines', 'bills' => 'Bills', 'activity_logs' => 'Quinos activity', 'config' => 'Configuration'];
        $gaps = $this->metrics->interruptions($w, array_keys($streams));
        $rows = [];
        foreach ($streams as $k => $l) {
            $x = $cov['by_stream'][$k] ?? null;
            $rows[] = ['stream' => $l, 'rate' => $x['rate'] ?? null, 'covered' => $x === null ? null : $x['covered_seconds'], 'gaps' => count($gaps[$k] ?? []),
                'state' => ['text' => $x === null ? 'Not monitored' : (($x['rate'] ?? 0) >= 0.95 ? 'Monitored' : 'Partly monitored'), 'tone' => $x === null ? 'bad' : (($x['rate'] ?? 0) >= 0.95 ? 'ok' : 'warn')]];
        }
        $vm['tables'][] = ['id' => 'main', 'title' => 'Monitoring coverage (Q10)', 'hint' => 'Share of the elapsed period the portal was collecting each stream. A stream not monitored has no figure, not 0%.',
            'columns' => [['key' => 'stream', 'label' => 'Stream', 'format' => 'text'], ['key' => 'state', 'label' => 'State', 'format' => 'badge'], ['key' => 'rate', 'label' => 'Covered', 'format' => 'pct'],
                ['key' => 'covered', 'label' => 'Covered time', 'format' => 'dur'], ['key' => 'gaps', 'label' => 'Interruptions', 'format' => 'int']], 'rows' => $rows];
        $db = DB::connection((string) config('kitchen.app_connection'));
        $runs = $db->table('kitchen_collector_runs')->where('started_at', '>=', $w->fromString())->where('started_at', '<', $w->toString())
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $vm['tables'][] = ['id' => 'runs', 'title' => 'Collector runs', 'columns' => [['key' => 'status', 'label' => 'Result', 'format' => 'text'], ['key' => 'n', 'label' => 'Runs', 'format' => 'int']],
            'rows' => array_map(static fn ($k, $n) => ['status' => str_replace('_', ' ', (string) $k), 'n' => $n], array_keys($runs), $runs), 'empty' => 'The collector did not run in this period.'];
        $v = $fig['volume'];
        $evidence = [['what' => 'Sends observed live', 'n' => $v['V2_sends'] - $v['V2a_sends_observed_late']], ['what' => 'Sends imported afterwards (historical)', 'n' => $v['V2a_sends_observed_late']],
            ['what' => 'Sends without a Quinos send time (not dated)', 'n' => $v['V2b_sends_without_send_time']]];
        if ($req->query->basis === AnalyticsWindow::BUSINESS) {
            $evidence[] = ['what' => 'Sends without a Quinos business date (not placed)', 'n' => $v['V2c_sends_without_business_date'] ?? null];
        }
        $vm['tables'][] = ['id' => 'evidence', 'title' => 'What the figures are based on', 'columns' => [['key' => 'what', 'label' => 'Evidence', 'format' => 'text'], ['key' => 'n', 'label' => 'Sends', 'format' => 'int']], 'rows' => $evidence];
        if ($can['diagnostics']) {
            $q11 = $fig['quality']['Q11_high_confidence_matching'];
            $vm['cards'][] = ['id' => 'Q11', 'label' => 'High-confidence matching', 'value' => $q11['rate'], 'format' => 'pct', 'sub' => $q11['numerator'] . ' of ' . $q11['denominator'] . ' items; ' . $q11['linked'] . ' linked to a sale'];
            $checks = [];
            foreach ($fig['checks'] as $k => $n) {
                $checks[] = ['check' => ['R1_stage_identity_breaks' => 'R1 every portion in one place', 'R2_inconsistent_service_counters' => 'R2 service counters consistent', 'R3_service_counter_replay_mismatches' => 'R3 replay equals stored counters'][$k] ?? $k,
                    'n' => $n, 'state' => ['text' => $n === 0 ? 'Passed' : 'Needs review', 'tone' => $n === 0 ? 'ok' : 'bad']];
            }
            $vm['tables'][] = ['id' => 'checks', 'title' => 'Reconciliation checks', 'columns' => [['key' => 'check', 'label' => 'Check', 'format' => 'text'], ['key' => 'n', 'label' => 'Items failing', 'format' => 'int'],
                ['key' => 'state', 'label' => 'Result', 'format' => 'badge']], 'rows' => $checks];
            $ex = [];
            foreach (CohortState::T_KEYS as $k) {
                foreach ($fig['time'][$k]['excluded_by_reason'] ?? [] as $why => $n) {
                    $ex[] = ['metric' => $k, 'reason' => str_replace('_', ' ', $why), 'n' => $n];
                }
            }
            $vm['tables'][] = ['id' => 'exclusions', 'title' => 'Timings excluded, by reason', 'hint' => 'A timing without trustworthy evidence is excluded and counted here, never replaced by zero or an estimate.',
                'columns' => [['key' => 'metric', 'label' => 'Timing', 'format' => 'text'], ['key' => 'reason', 'label' => 'Reason', 'format' => 'text'], ['key' => 'n', 'label' => 'Samples', 'format' => 'int']], 'rows' => $ex,
                'empty' => 'No timing was excluded.'];
        } else {
            $vm['hidden'][] = 'Matching confidence, reconciliation checks and exclusions by reason need kitchen.analytics.diagnostics.';
        }
        if (! \App\Services\Kitchen\Support\KitchenSchema::hasBusinessDate()) {
            $vm['notes'][] = 'The Quinos business date is not recorded in this database yet: only the send date can be used.';
        }
        $vm['reconcile'] = ['Q10' => $cov, 'checks' => $fig['checks']];

        return $vm;
    }
}
