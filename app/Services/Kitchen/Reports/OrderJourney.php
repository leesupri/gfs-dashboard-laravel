<?php

namespace App\Services\Kitchen\Reports;

use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsQuery;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\CohortState;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Monitor\Quantity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The journey of one bill (Phase 6C.3, Order Journey report detail): every send and item from the sale to service, as
 * recorded, stage by stage. The facts are KitchenMetrics' own (cohortGroups() over the days of the bill's sends, kept to
 * the bill), so each item reads exactly as the reports and the dashboard count it; this class only adds the bill's
 * labels and evidence in a few bounded queries (no query per item).
 *
 * The stages are kept apart on purpose (Part D): a sale recorded is not a kitchen record observed; a kitchen record is
 * not paper printed (never observable); a screen observation is not an acknowledgement; an acknowledgement is not
 * preparation; a reprint requested in Quinos is not a portal recovery. A stage with no evidence says so: never a time.
 *
 * Station isolation: the facts are scoped (items with no work in scope are absent; partly visible items show only the
 * stations in scope). Sales lines with no kitchen record, exceptions and Quinos activity name no station: they are shown
 * with every station in scope only.
 */
final class OrderJourney
{
    public const STAGES = [
        'sale' => 'Sale recorded',
        'kitchen_record' => 'Kitchen record observed',
        'paper' => 'Paper printed',
        'expected' => 'Expected station',
        'routing' => 'Observed routing',
        'screen' => 'Screen observation',
        'acknowledged' => 'Staff acknowledgement',
        'started' => 'Preparation started',
        'ready' => 'Ready',
        'collected' => 'Collected',
        'served' => 'Served',
    ];

    public function __construct(private readonly KitchenMetrics $metrics)
    {
    }

    /**
     * @param list<int>|null $scope
     * @param array<string, mixed> $can the viewer's report permissions (KitchenReports::build)
     * @return array<string, mixed>|null null: nothing of this bill is visible to the viewer
     */
    public function build(int $bill, ?array $scope, array $can): ?array
    {
        $db = DB::connection((string) config('kitchen.app_connection'));
        $sends = $db->table('kitchen_source_orders')->where('quinos_sales_id_at_send', $bill)->orderBy('source_created_at')->orderBy('id')
            ->get(['id', 'quinos_kitchen_order_id', 'quinos_invoice_id', 'order_no', 'table_name_at_send', 'type', 'station_raw', 'source_created_at', 'first_seen_at', 'observed_late'])->all();
        $billRow = $db->table('kitchen_bill_snapshots')->where('quinos_sales_id', $bill)->first();
        $whole = $scope === null;
        if ($sends === [] && ! ($whole && $billRow !== null)) {
            return null;
        }

        // The facts: the analytics cohort of the days of the bill's sends (at most 31 days, the interactive limit).
        $facts = [];
        $sendFacts = [];
        $state = null;
        $truncated = false;
        $dated = array_values(array_filter(array_map(static fn ($s) => $s->source_created_at === null ? null : substr((string) $s->source_created_at, 0, 19), $sends)));
        if ($dated !== []) {
            $probe = AnalyticsWindow::days('2000-01-01', '2000-01-01');
            $first = $probe->operationalDate(min($dated));
            $last = $probe->operationalDate(max($dated));
            $cap = date('Y-m-d', strtotime($first . ' +' . (AnalyticsQuery::MAX_DAYS - 1) . ' days'));
            if ($last > $cap) {
                $last = $cap;
                $truncated = true;
            }
            $w = AnalyticsWindow::operationalDays($first, $last);
            $opt = ['scope' => $scope, 'ack_thresholds' => new AckThresholds(), 'restricted' => true];
            $states = $this->metrics->cohortGroups($w, $opt, function (array $s, array $f) use ($bill, &$facts, &$sendFacts) {
                if ($s['bill'] !== $bill) {
                    return [];
                }
                $sendFacts[$s['id']] = $s;
                foreach ($f as $x) {
                    $facts[$s['id']][] = $x;
                }

                return ['bill' => $f];
            });
            $state = $states['bill'] ?? null;
        }
        if ($facts === [] && ! $whole) {
            return null;   // nothing of this bill at the viewer's stations: not even that it exists
        }
        $figures = $state === null ? null : $this->metrics->groupFigures($state, ['scope' => $scope, 'restricted' => true, 'ack_thresholds' => new AckThresholds()]);

        // Labels and evidence, in bounded queries over the bill's lines and work.
        $lineIds = [];
        $workIds = [];
        foreach ($facts as $list) {
            foreach ($list as $f) {
                $lineIds[] = $f['line_id'];
                foreach ($f['requirements'] as $q) {
                    $workIds[] = $q['work_item_id'];
                }
            }
        }
        $lines = $lineIds === [] ? [] : $db->table('kitchen_source_lines')->whereIn('id', $lineIds)
            ->get(['id', 'printer_name_raw', 'station_raw', 'routing_printer_ids', 'routing_status', 'routing_basis', 'modifiers_raw', 'source_completed_at'])->keyBy('id')->all();
        $screen = $workIds === [] ? [] : $db->table('kitchen_work_items')->whereIn('id', $workIds)->pluck('screen_seen_at', 'id')->all();
        $links = [];
        if ($lineIds !== []) {
            foreach ($db->table('kitchen_line_links as k')->join('kitchen_sales_line_snapshots as s', 's.id', '=', 'k.sales_line_snapshot_id')
                ->whereIn('k.source_line_id', $lineIds)->where('k.link_kind', 'item')->where('k.state', '!=', 'rejected')->orderBy('k.id')
                ->get(['k.source_line_id', 'k.confidence', 's.id as sid', 's.quinos_sales_line_id', 's.source_created_at', 's.kds_printer_ids', 's.terminal', 's.quantity', 's.void_quantity']) as $k) {
                $links[(int) $k->source_line_id] ??= $k;
            }
        }
        $ctxPrinters = new ReportContext(ReportRequest::fromInput([], false, false), AnalyticsWindow::days('2000-01-01', '2000-01-01'), false);

        $sendRows = [];
        foreach ($sends as $o) {
            $items = [];
            foreach ($facts[(int) $o->id] ?? [] as $f) {
                $items[] = $this->item($f, $lines[$f['line_id']] ?? null, $links[$f['line_id']] ?? null, $screen, $ctxPrinters, $can);
            }
            if ($items === [] && ! $whole) {
                continue;
            }
            $s = $sendFacts[(int) $o->id] ?? null;
            $sendRows[] = ['id' => (int) $o->id, 'order_no' => trim((string) $o->order_no) ?: null, 'table' => trim((string) $o->table_name_at_send) ?: null,
                'type' => trim((string) $o->type) ?: null, 'sent_at' => self::local($o->source_created_at), 'first_seen_at' => self::local($o->first_seen_at),
                'observed_late' => (bool) $o->observed_late, 'quinos_order' => (int) $o->quinos_kitchen_order_id,
                'outcome' => $s === null ? null : CohortState::orderOutcome($facts[(int) $o->id] ?? []), 'items' => $items,
                'outside_window' => $s === null];
        }

        // Sales lines with no kitchen record (no station: whole kitchen only), with the finding that names each.
        $unrecorded = [];
        $exceptions = [];
        if ($whole) {
            // Any kept link is a kitchen record: an item link, or a modifier or instruction carried on its parent's kitchen line.
            $linked = $db->table('kitchen_line_links')->where('state', '!=', 'rejected')->select('sales_line_snapshot_id');
            $rows = $db->table('kitchen_sales_line_snapshots')->where('quinos_sales_id', $bill)->whereNotIn('id', $linked)->orderBy('source_created_at')->orderBy('id')
                ->get(['id', 'description', 'quantity', 'void_quantity', 'type', 'kds_printer_ids', 'routing_basis', 'terminal', 'source_created_at', 'presence'])->all();
            $named = [];
            if ($rows !== [] && $can['exceptions']) {
                foreach ($db->table('kitchen_exception_subjects as x')->join('kitchen_exceptions as e', 'e.id', '=', 'x.exception_id')
                    ->where('x.subject_type', 'sales_line')->whereIn('x.subject_id', array_map(static fn ($r) => (int) $r->id, $rows))->whereNull('e.merged_into_id')
                    ->orderBy('e.id')->get(['x.subject_id', 'e.id', 'e.reference', 'e.code', 'e.status']) as $x) {
                    $named[(int) $x->subject_id][] = ['id' => (int) $x->id, 'reference' => (string) $x->reference, 'kind' => ReportContext::exceptionKind((string) $x->code),
                        'title' => ExceptionCatalogue::title((string) $x->code), 'status' => ExceptionCatalogue::STATUSES[(string) $x->status] ?? (string) $x->status];
                }
            }
            foreach ($rows as $r) {
                $kds = json_decode((string) $r->kds_printer_ids, true);
                $kds = is_array($kds) ? array_map('intval', $kds) : null;
                $found = $named[(int) $r->id] ?? [];
                $kinds = array_column($found, 'kind');
                $unrecorded[] = ['description' => trim((string) $r->description), 'quantity' => (float) $r->quantity, 'void_quantity' => (float) $r->void_quantity,
                    'sold_at' => self::local($r->source_created_at), 'terminal' => trim((string) $r->terminal) ?: null,
                    'expected' => $kds === null ? 'Routing at sale not observed' : ($kds === [] ? 'No Kitchen Display printer (not expected in the kitchen)'
                        : implode(', ', array_map(fn ($p) => $ctxPrinters->printer($p), $kds))),
                    'state' => match (true) {
                        in_array('missing', $kinds, true) => ['text' => 'Missing kitchen record (system-detected)', 'tone' => 'bad'],
                        in_array('uncertain', $kinds, true) => ['text' => 'Uncertain kitchen record (inferred)', 'tone' => 'warn'],
                        $kds === [] => ['text' => 'Not sent to the kitchen display', 'tone' => 'idle'],
                        (float) $r->quantity - (float) $r->void_quantity <= 0 => ['text' => 'Voided before sending', 'tone' => 'idle'],
                        default => ['text' => 'No kitchen record; no finding recorded', 'tone' => 'warn'],
                    },
                    'findings' => $found];
            }
            if ($can['exceptions']) {
                foreach ($db->table('kitchen_exceptions')->where('quinos_sales_id', $bill)->whereNull('merged_into_id')->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)
                    ->orderBy('first_observed_at')->get(['id', 'reference', 'code', 'severity', 'status', 'origin', 'first_observed_at']) as $e) {
                    $exceptions[] = ['id' => (int) $e->id, 'reference' => (string) $e->reference, 'title' => ExceptionCatalogue::title((string) $e->code),
                        'kind' => ReportContext::exceptionKind((string) $e->code), 'severity' => ExceptionCatalogue::SEVERITIES[(string) $e->severity] ?? (string) $e->severity,
                        'status' => ExceptionCatalogue::STATUSES[(string) $e->status] ?? (string) $e->status, 'origin' => (string) $e->origin === 'manual' ? 'Staff report' : 'System check',
                        'first_observed_at' => self::local($e->first_observed_at)];
                }
            }
        }

        // Reprints: requested in Quinos (activity log; no station: whole kitchen) and portal recovery (stations in scope).
        $quinosReprints = $whole ? $db->table('kitchen_activity_events')->where('quinos_sales_id', $bill)->whereIn('event_type', ['reprint_order', 'reprint_receipt'])
            ->orderBy('source_at')->get(['event_type', 'source_at', 'terminal', 'observed_late'])->map(fn ($a) => ['what' => $a->event_type === 'reprint_order' ? 'Reprint kitchen order' : 'Reprint receipt',
                'at' => self::local($a->source_at), 'terminal' => trim((string) $a->terminal) ?: null, 'observed_late' => (bool) $a->observed_late])->all() : [];
        $recovery = [];
        if ($can['recovery'] && $sends !== []) {
            $q = $db->table('kitchen_recovery_attempts as a')->join('kitchen_recovery_cases as c', 'c.id', '=', 'a.case_id')
                ->whereIn('c.source_order_id', array_map(static fn ($o) => (int) $o->id, $sends));
            if ($scope !== null) {
                $q->whereIn('c.station_key', $scope === [] ? [-1] : $scope);
            }
            foreach ($q->orderBy('a.requested_at')->get(['a.reference', 'a.status', 'a.reason_code', 'a.requested_at', 'a.handed_off_at', 'a.receipt_reported_at', 'c.station_key', 'c.source_order_id']) as $a) {
                $recovery[] = ['reference' => (string) $a->reference, 'station' => $ctxPrinters->station((int) $a->station_key), 'status' => str_replace('_', ' ', (string) $a->status),
                    'reason' => str_replace('_', ' ', (string) $a->reason_code), 'requested_at' => self::local($a->requested_at), 'handed_off_at' => self::local($a->handed_off_at),
                    'receipt_reported_at' => self::local($a->receipt_reported_at), 'order' => (int) $a->source_order_id, 'station_key' => (int) $a->station_key];
            }
        }

        return [
            'bill' => $bill,
            'table' => trim((string) ($billRow->table_name ?? '')) ?: null,
            'invoice' => $billRow?->quinos_invoice_id ? (int) $billRow->quinos_invoice_id : null,
            'business_date' => $billRow?->source_business_date ? substr((string) $billRow->source_business_date, 0, 10) : null,
            'opened_at' => self::local($billRow->source_opened_at ?? null),
            'closed' => (bool) ($billRow->closed ?? false), 'void' => (bool) ($billRow->void_check ?? false),
            'sends' => $sendRows, 'unrecorded' => $unrecorded, 'exceptions' => $exceptions, 'quinos_reprints' => $quinosReprints, 'recovery' => $recovery,
            'figures' => $figures, 'truncated' => $truncated, 'whole' => $whole,
            'historical' => array_filter($sendRows, static fn ($s) => $s['observed_late']) !== [],
        ];
    }

    /** One item's stages, as recorded. Each stage: state (recorded / not_recorded / not_applicable / not_observable), at, note. */
    private function item(array $f, ?object $line, ?object $link, array $screen, ReportContext $ctx, array $can): array
    {
        $st = [];
        $st['sale'] = $link === null
            ? ['state' => 'not_recorded', 'note' => 'No sales line linked to this kitchen record']
            : ['state' => 'recorded', 'at' => self::local($link->source_created_at), 'note' => 'Matched with ' . (string) ($link->confidence ?? 'unknown') . ' confidence'
                . ($link->terminal ? ' · POS ' . trim((string) $link->terminal) : '')];
        $st['kitchen_record'] = ['state' => 'recorded', 'at' => self::local($f['send_at']),
            'note' => $f['observed_late'] ? 'Imported after the fact (historical): first seen ' . self::local($f['first_seen_at']) : 'Observed by live monitoring at ' . self::local($f['first_seen_at'])];
        $st['paper'] = ['state' => 'not_observable', 'note' => 'Quinos records no printing: a kitchen record never proves paper was printed'];
        $raw = $line === null ? null : (is_string($line->routing_printer_ids) ? json_decode($line->routing_printer_ids, true) : $line->routing_printer_ids);
        $printers = is_array($raw) ? array_map('intval', $raw) : [];
        $st['routing'] = $line === null ? ['state' => 'not_recorded']
            : ['state' => 'recorded', 'note' => ($printers === [] ? 'Printer not resolved' : implode(', ', array_map(fn ($p) => $ctx->printer($p), $printers)))
                . ($line->printer_name_raw ? ' · Quinos: ' . trim((string) $line->printer_name_raw) : '') . ' · ' . str_replace('_', ' ', (string) $line->routing_status)];
        $stations = [];
        foreach ($f['requirements'] as $q) {
            if (! $q['visible']) {
                continue;
            }
            $mode = $q['mode'];
            $observation = $mode === 'observation';
            $na = static fn (string $why) => ['state' => 'not_applicable', 'note' => $why];
            $at = static fn (?string $t, string $none = 'Not recorded') => $t === null ? ['state' => 'not_recorded', 'note' => $none] : ['state' => 'recorded', 'at' => self::local($t)];
            $optional = static fn (?string $t, string $none) => $t === null ? $na($none)
                : ['state' => 'recorded', 'at' => self::local($t), 'note' => 'Optional (Observation Only): recorded for information, not measured'];
            $live = ! $f['observed_late'];
            $stations[] = [
                'station' => $ctx->station((int) $q['station_key']), 'assignment' => str_replace('_', ' ', (string) $q['assignment']), 'counted' => $q['counted'],
                'role' => $q['role'], 'mode' => $mode === null ? 'Not recorded' : ['preparation' => 'Full preparation', 'acknowledgement' => 'Acknowledgement only', 'observation' => 'Observation only'][$mode] ?? $mode,
                'status' => $q['status'],
                'screen' => isset($screen[$q['work_item_id']]) && $screen[$q['work_item_id']] !== null ? ['state' => 'recorded', 'at' => self::local((string) $screen[$q['work_item_id']]), 'note' => 'A screen showed it (not a staff action)']
                    : ['state' => 'not_recorded', 'note' => $live ? 'No screen observation recorded' : 'Historical import: never on a screen'],
                // Phase 6D: Observation Only owes no action. A time recorded anyway (a supervisor correction, work recorded
                // in another way) is shown as optional information, never measured, and never hidden.
                'acknowledged' => $observation ? $optional($q['acknowledged_at'], 'Observation-only station: no staff action is owed') : $at($q['acknowledged_at']),
                'started' => $observation ? $optional($q['prep_started_at'], 'The station does not record preparation')
                    : ($mode === 'acknowledgement' ? $na('The station does not record preparation') : $at($q['prep_started_at'])),
                'ready' => $observation ? $optional($q['ready_at'], 'The station does not record readiness')
                    : (! $q['tracked'] ? $na('The station does not record readiness') : $at($q['ready_at'])),
                'cancel_notice' => $q['cancel_notice'],
                'timing_note' => $live ? null : 'Historical import: times are not used for any timing figure',
            ];
        }
        $svc = $f['service'];
        $first = static function (array $tl, array $events) {
            foreach ($tl as $e) {
                if (in_array($e['event'], $events, true)) {
                    return $e['at'];
                }
            }

            return null;
        };
        $full = $f['visibility'] === 'full';
        // Phase 6D: service recorded on Observation Only work (for example direct service at an observation station) is
        // optional: shown, never measured for collection or serving (CohortState::serviceIneligible).
        $unmeasured = CohortState::serviceIneligible($f) === 'observation_only' ? ' · Observation Only: not measured' : '';
        $c = $svc['counters_m'] ?? CohortState::ZERO_COUNTERS;
        $st['collected'] = ! $full ? ['state' => 'not_applicable', 'note' => 'Other stations of this item are outside your scope']
            : ($svc === null ? ['state' => 'not_recorded', 'note' => 'No pass service recorded'] : ['state' => $c['collected'] > 0 ? 'recorded' : 'not_recorded',
                'at' => self::local($first($svc['timeline'], ['collected'])), 'note' => Quantity::show($c['collected'] / 1000) . ' collected' . $unmeasured]);
        $served = $c['served'] + $c['direct'];
        $st['served'] = ! $full ? ['state' => 'not_applicable', 'note' => 'Other stations of this item are outside your scope']
            : ($svc === null ? ['state' => 'not_recorded', 'note' => 'No service recorded'] : ['state' => $served > 0 || ($svc['handed_over_m'] ?? 0) > 0 ? 'recorded' : 'not_recorded',
                'at' => self::local($first($svc['timeline'], ['served', 'served_direct', 'handed_over'])), 'note' => Quantity::show($served / 1000) . ' served' . $unmeasured
                    . (($svc['handed_over_m'] ?? 0) > 0 ? ' · ' . Quantity::show($svc['handed_over_m'] / 1000) . ' handed over' : '')]);

        return ['line_id' => $f['line_id'], 'description' => $f['description'], 'sent' => $f['sent_m'] / 1000, 'active' => $f['active_m'] / 1000, 'cancelled' => $f['cancelled_m'] / 1000,
            'confidence' => $f['linked'] ? (string) ($f['confidence'] ?? 'unknown') : 'unlinked', 'moved' => $f['moved'], 'visibility' => $f['visibility'],
            'modifiers' => $line?->modifiers_raw ? trim((string) $line->modifiers_raw) : null, 'stages' => $st, 'stations' => $stations,
            'service_mode' => $f['service_mode']];
    }

    private static function local(mixed $at): ?string
    {
        if ($at === null || $at === '') {
            return null;
        }

        return Carbon::parse(substr((string) $at, 0, 19), config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('Y-m-d H:i:s');
    }
}
