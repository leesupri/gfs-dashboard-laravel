<?php

namespace App\Services\Kitchen\Reports;

use App\Models\Kitchen\CategorySnapshot;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Routing\ConfigTimeline;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The descriptive context of the facts of one report request (Phase 6C.3). It adds NO figure: it labels the facts
 * KitchenMetrics produces (order number, table, invoice, printers, category, exceptions) and applies the report filters
 * to them. Everything is read in batches once per chunk of 500 sends (about 7 queries), never once per row, from the
 * application database only.
 *
 *  - prepare($chunk) loads the chunk's labels; keep($send, $facts) applies the investigation filters (ReportRequest);
 *  - the send and item rows the reports list are assembled from the facts and these labels, never recomputed.
 *
 * Station isolation: the facts are already scoped by KitchenMetrics (items with no requirement in scope are absent;
 * partly visible items carry only their visible requirements' details). Exceptions and recovery cases are attached only
 * where the viewer may see them (whole-kitchen exceptions; recovery at stations in scope).
 */
final class ReportContext
{
    /** @var array<int, object> send id => kitchen_source_orders labels */
    public array $orders = [];

    /** @var array<int, object> source line id => kitchen_source_lines routing evidence */
    public array $lines = [];

    /** @var array<int, ?int> source line id => Quinos category id at send */
    public array $categoryOf = [];

    /** @var array<int, ?string> source line id => department */
    public array $departmentOf = [];

    /** @var array<int, object> bill => kitchen_bill_snapshots labels */
    public array $bills = [];

    /** @var array<int, list<array{id: int, reference: string, code: string, status: string, kind: string}>> bill => exceptions */
    public array $exceptions = [];

    /** @var array<int, true> bills with the requested exception reference */
    private ?array $exceptionBills = null;

    /** @var array<int, string> */
    public array $stationNames = [];

    /** @var array<int, string> */
    public array $printerNames = [];

    /** @var array<int, string> */
    public array $categoryNames = [];

    private Connection $db;

    public function __construct(
        private readonly ReportRequest $request,
        private readonly AnalyticsWindow $window,
        private readonly bool $exceptionsVisible,
    ) {
        $this->db = DB::connection((string) config('kitchen.app_connection'));
        $this->stationNames = $this->db->table('kitchen_stations')->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
        $this->printerNames = array_map(static fn ($p) => (string) ($p->name ?? ''), (new ConfigTimeline())->currentPrinters());
        $this->categoryNames = CategorySnapshot::currentNames();
        if ($request->has('exception')) {
            $this->exceptionBills = array_fill_keys(array_map('intval', $this->db->table('kitchen_exceptions')->where('reference', $request->filters['exception'])
                ->whereNotNull('quinos_sales_id')->pluck('quinos_sales_id')->all()), true);
        }
    }

    public function station(int $key): string
    {
        return $key === 0 ? 'Unassigned' : ($this->stationNames[$key] ?? "Station {$key}");
    }

    public function printer(int $id): string
    {
        $n = trim($this->printerNames[$id] ?? '');

        return $n === '' ? "Printer #{$id}" : "{$n} #{$id}";
    }

    /** Batch the labels of one chunk of facts (KitchenMetrics::cohortGroups $prepare). */
    public function prepare(array $chunk): void
    {
        $this->orders = [];
        $this->lines = [];
        $this->categoryOf = [];
        $this->departmentOf = [];
        $this->bills = [];
        $this->exceptions = [];
        $sendIds = array_column($chunk['sends'], 'id');
        if ($sendIds === []) {
            return;
        }
        foreach ($this->db->table('kitchen_source_orders')->whereIn('id', $sendIds)
            ->get(['id', 'quinos_kitchen_order_id', 'quinos_invoice_id', 'order_no', 'table_name_at_send', 'type', 'station_raw']) as $o) {
            $this->orders[(int) $o->id] = $o;
        }
        $lineIds = array_column($chunk['items'], 'line_id');
        foreach (array_chunk($lineIds, 1000) as $ids) {
            foreach ($this->db->table('kitchen_source_lines')->whereIn('id', $ids)
                ->get(['id', 'quinos_kitchen_order_line_id', 'printer_name_raw', 'station_raw', 'routing_printer_ids', 'routing_status']) as $l) {
                $this->lines[(int) $l->id] = $l;
            }
            // The item's category at send: first item link (by id) → sales line → routing snapshot in force at send.
            $first = [];
            foreach ($this->db->table('kitchen_line_links')->whereIn('source_line_id', $ids)->where('link_kind', 'item')->where('state', '!=', 'rejected')
                ->orderBy('id')->get(['source_line_id', 'sales_line_snapshot_id']) as $k) {
                $first[(int) $k->source_line_id] ??= (int) $k->sales_line_snapshot_id;
            }
            $sales = [];
            foreach (array_chunk(array_values(array_unique($first)), 1000) as $sids) {
                foreach ($this->db->table('kitchen_sales_line_snapshots')->whereIn('id', $sids)->get(['id', 'routing_snapshot_id', 'department']) as $s) {
                    $sales[(int) $s->id] = $s;
                }
            }
            $routing = array_values(array_unique(array_filter(array_map(static fn ($s) => (int) $s->routing_snapshot_id, $sales))));
            $cat = [];
            foreach (array_chunk($routing, 1000) as $rids) {
                foreach ($this->db->table('kitchen_item_routing_snapshots')->whereIn('id', $rids)->get(['id', 'category_id']) as $r) {
                    $cat[(int) $r->id] = $r->category_id === null ? null : (int) $r->category_id;
                }
            }
            foreach ($first as $lid => $sid) {
                $s = $sales[$sid] ?? null;
                $this->categoryOf[$lid] = $s !== null && $s->routing_snapshot_id ? ($cat[(int) $s->routing_snapshot_id] ?? null) : null;
                $this->departmentOf[$lid] = \App\Services\Kitchen\Privacy\QuinosText::genuineDepartment($s?->department);   // P8: genuine departments only
            }
        }
        $bills = array_values(array_unique(array_column($chunk['sends'], 'bill')));
        foreach ($this->db->table('kitchen_bill_snapshots')->whereIn('quinos_sales_id', $bills)
            ->get(['quinos_sales_id', 'table_name', 'quinos_invoice_id', 'source_business_date', 'closed', 'void_check']) as $b) {
            $this->bills[(int) $b->quinos_sales_id] = $b;
        }
        if ($this->exceptionsVisible) {
            foreach ($this->db->table('kitchen_exceptions')->whereIn('quinos_sales_id', $bills)->whereNull('merged_into_id')
                ->where('created_at', '<=', $this->window->asOfString())->whereNotIn('code', ExceptionCatalogue::GROUP_CODES)->orderBy('id')
                ->get(['id', 'reference', 'code', 'status', 'quinos_sales_id']) as $e) {
                $this->exceptions[(int) $e->quinos_sales_id][] = ['id' => (int) $e->id, 'reference' => (string) $e->reference, 'code' => (string) $e->code,
                    'status' => (string) $e->status, 'kind' => self::exceptionKind((string) $e->code)];
            }
        }
    }

    /** Missing (system-detected, Q6), uncertain (inferred, never counted as a failure), or another finding. */
    public static function exceptionKind(string $code): string
    {
        return match (true) {
            in_array($code, Coordination::MISSING_RECORD_CODES, true) => 'missing',
            in_array($code, ExceptionCatalogue::UNCERTAIN_CODES, true) => 'uncertain',
            str_starts_with($code, 'INCIDENT_') => 'incident',
            default => 'other',
        };
    }

    /**
     * The facts of a send that pass the report filters; null drops the send. Without filters every send is kept as
     * cohort() counts it (also a send with no fact in scope), so an unfiltered report reconciles with the dashboard.
     */
    public function keep(array $send, array $facts): ?array
    {
        $f = $this->request->filters;
        if ($f === []) {
            return $facts;
        }
        $o = $this->orders[$send['id']] ?? null;
        $bill = $this->bills[$send['bill']] ?? null;
        if (isset($f['bill']) && $send['bill'] !== $f['bill']) {
            return null;
        }
        if (isset($f['invoice']) && (int) ($o?->quinos_invoice_id ?? 0) !== $f['invoice'] && (int) ($bill?->quinos_invoice_id ?? 0) !== $f['invoice']) {
            return null;
        }
        if (isset($f['order']) && trim((string) ($o?->order_no ?? '')) !== $f['order']) {
            return null;
        }
        if (isset($f['table']) && ! self::contains((string) ($o?->table_name_at_send ?? ''), $f['table']) && ! self::contains((string) ($bill?->table_name ?? ''), $f['table'])) {
            return null;
        }
        if (isset($f['coverage']) && ($send['observed_late'] ? 'historical' : 'live') !== $f['coverage']) {
            return null;
        }
        if (isset($f['time_from']) || isset($f['time_to'])) {
            $hm = $send['send_at'] === null ? null : substr(\Illuminate\Support\Carbon::parse($send['send_at'], config('app.timezone'))->setTimezone(AnalyticsWindow::TIMEZONE)->format('H:i'), 0, 5);
            if ($hm === null || (isset($f['time_from']) && $hm < $f['time_from']) || (isset($f['time_to']) && $hm > $f['time_to'])) {
                return null;
            }
        }
        if ($this->exceptionBills !== null && ! isset($this->exceptionBills[$send['bill']])) {
            return null;
        }

        $kept = array_values(array_filter($facts, function (array $x) use ($f) {
            if (isset($f['item']) && ! self::contains($x['description'], $f['item'])) {
                return false;
            }
            if (isset($f['terminal']) && ! self::contains((string) ($x['terminal'] ?? ''), $f['terminal'])) {
                return false;
            }
            if (isset($f['confidence']) && ($x['linked'] ? (string) ($x['confidence'] ?? 'low') : 'unlinked') !== $f['confidence']) {
                return false;
            }
            if (isset($f['printer']) && ! in_array($f['printer'], $this->printersOf($x['line_id']), true)) {
                return false;
            }

            return true;
        }));

        // Every fact of the send filtered out: the send is not in the selection.
        return $kept === [] && $facts !== [] ? null : $kept;
    }

    /** @return list<int> the printers Quinos routed a kitchen line to, as recorded */
    public function printersOf(int $lineId): array
    {
        $raw = $this->lines[$lineId]->routing_printer_ids ?? null;
        $ids = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /** A send row's labels (restricted details: shown only with kitchen.analytics.details). */
    public function sendLabels(array $send): array
    {
        $o = $this->orders[$send['id']] ?? null;
        $b = $this->bills[$send['bill']] ?? null;

        return ['order_no' => $o?->order_no === null ? null : trim((string) $o->order_no), 'table' => trim((string) ($o?->table_name_at_send ?? '')) ?: null,
            'table_now' => trim((string) ($b?->table_name ?? '')) ?: null, 'invoice' => $o?->quinos_invoice_id ?? $b?->quinos_invoice_id,
            'type' => trim((string) ($o?->type ?? '')) ?: null, 'business_date' => $b?->source_business_date === null ? null : substr((string) $b->source_business_date, 0, 10),
            'bill_void' => (bool) ($b?->void_check ?? false), 'coverage' => $send['observed_late'] ? 'historical' : 'live'];
    }

    private static function contains(string $haystack, string $needle): bool
    {
        return $needle === '' || mb_stripos($haystack, $needle) !== false;
    }
}
