<?php

namespace App\Services\Kitchen\Investigation;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\TerminalClock;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Privacy\QuinosText;
use App\Services\Kitchen\Sync\KitchenSync;
use App\Services\Kitchen\Routing\ConfigTimeline;
use App\Services\Kitchen\Routing\ItemRouting;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationResolver;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Everything the portal holds about one bill and the bills its lines moved between
 * (exception-management.md, 3.2, 4 and 5). Application database only: where Quinos has
 * removed a record, the locally collected copy is shown and marked.
 *
 * Every finding carries an evidence class and its source with the observation time. A kitchen
 * record is shown as "kitchen display record written", never as a printed paper ticket.
 */
final class OrderInvestigation
{
    public const PRINT_EVENTS = ['reprint_order' => 'Kitchen order reprint requested', 'reprint_receipt' => 'Receipt reprint requested',
        'print_checker' => 'Checker print requested', 'print_guest_check' => 'Guest check print requested'];

    private const MAX_BILLS = 20;

    private string $now;
    private CoverageTracker $coverage;
    private ?string $lastSuccess;
    /** The open stream-delay finding; false until read (Phase 6E.4B.1). */
    private ExceptionCase|false|null $delay = false;
    /** @var array<int, PrinterSnapshot> latest snapshot per printer id */
    private array $printers = [];

    public function __construct(private readonly array $cfg)
    {
    }

    /**
     * @param bool $fullTimeline also return every timeline event ('timeline_all'): the per-bill export (Phase 6C.4)
     * @return array<string, mixed>|null null when the portal holds nothing about the bill
     */
    public function build(int $salesId, int $timelinePage = 1, bool $fullTimeline = false): ?array
    {
        $this->now = Carbon::now()->format('Y-m-d H:i:s');
        $this->delay = false;
        $this->coverage = new CoverageTracker((int) $this->cfg['collector']['coverage_max_lag_seconds']);
        $this->lastSuccess = CollectorState::query()->find(KitchenSync::LINES)?->last_success_at?->format('Y-m-d H:i:s');
        $this->printers = PrinterSnapshot::query()->orderBy('observed_from')->get()->keyBy('quinos_printer_id')->all();

        $billIds = $this->relatedBills($salesId);
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $billIds)->get()->keyBy('quinos_sales_id');
        $lineQuery = SalesLineSnapshot::query()->where(fn ($q) => $q->whereIn('quinos_sales_id', $billIds)->orWhereIn('quinos_sales_id_first_seen', $billIds));
        $lineCount = (clone $lineQuery)->count();
        $max = (int) $this->cfg['investigation']['max_lines'];
        $lines = $lineQuery->orderBy('source_created_at')->orderBy('quinos_sales_line_id')->limit($max)->get();
        $orders = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $billIds)->orderBy('source_created_at')->orderBy('id')->get();
        $kitchenLines = SourceLine::query()->whereIn('source_order_id', $orders->pluck('id'))->orderBy('source_created_at')->orderBy('id')->get();
        if ($bills->isEmpty() && $lines->isEmpty() && $orders->isEmpty()) {
            return null;
        }
        $links = LineLink::query()->where(fn ($q) => $q->whereIn('source_line_id', $kitchenLines->pluck('id'))->orWhereIn('sales_line_snapshot_id', $lines->pluck('id')))->get();
        $activity = ActivityEvent::query()->where(fn ($q) => $q->whereIn('quinos_sales_id', $billIds)->orWhereIn('target_sales_id', $billIds))
            ->orderBy('source_at')->orderBy('id')->limit(500)->get();
        $relations = self::withoutExplainedLineMoves(BillRelation::query()
            ->where(fn ($q) => $q->whereIn('from_quinos_sales_id', $billIds)->orWhereIn('to_quinos_sales_id', $billIds))->orderBy('observed_at')->get());
        $billHistory = BillHistory::query()->whereIn('bill_snapshot_id', $bills->pluck('id'))->orderBy('observed_at')->orderBy('id')->get();
        $lineHistory = SalesLineHistory::query()->whereIn('sales_line_snapshot_id', $lines->pluck('id'))->orderBy('observed_at')->orderBy('id')->get();
        $exceptions = $this->exceptions($billIds, $lines, $kitchenLines);
        // Live Kitchen Monitor (Phase 3): station work items and portal acknowledgements, application database only.
        $work = WorkItemBuilder::tablesReady()
            ? WorkItem::query()->with(['station:id,code,name', 'acknowledger:id,name'])->whereIn('source_line_id', $kitchenLines->pluck('id'))->orderBy('id')->get()
            : collect();
        $workEvents = $work->isEmpty() ? collect() : WorkItemEvent::query()->with('actor:id,name')->whereIn('work_item_id', $work->pluck('id'))->orderBy('id')->get()->groupBy('work_item_id');
        $span = $this->span($bills, $lines, $orders);
        // Collection and service (Phase 6B): portal service records of these kitchen lines.
        $service = $this->service($kitchenLines, $work);

        $items = $this->items($lines, $links, $kitchenLines);
        $timelineAll = $this->timeline($bills, $billHistory, $lines, $lineHistory, $orders, $kitchenLines, $activity, $relations, $exceptions, $span, $work, $workEvents, $service);
        $perPage = (int) $this->cfg['investigation']['timeline_per_page'];

        return [
            'sales_id' => $salesId, 'bill_ids' => $billIds, 'generated_at' => $this->now, 'span' => $span,
            'coverage' => $this->coverageFor($span),
            // Phase 6E.4B (Part E): the monitoring gaps that overlap the bill, for the summary's interruption line
            'gaps' => $this->gaps($span),
            'pending_verification' => $this->pendingVerification(array_map('intval', $billIds)),
            // Phase 6E.2: when the kitchen-record collector last completed a cycle (null: never), for the summary's freshness line
            'freshness' => $this->lastSuccess,
            'lines_truncated' => $lineCount > $lines->count(), 'line_count' => $lineCount,
            'identity' => $this->identity($salesId, $billIds, $bills, $billHistory, $lines, $relations),
            'items' => $items,
            'routing' => $this->routing($lines, $links, $kitchenLines),
            'kitchen' => $this->kitchen($orders, $kitchenLines, $links, $lines, $work, $workEvents, $service),
            'prints' => $this->prints($activity),
            'movements' => $this->movements($relations, $activity, $billHistory, $bills, $lines, $links, $kitchenLines, $orders),
            'cancellations' => $this->cancellations($lines, $lineHistory, $activity, $bills, $billHistory),
            'timeline' => new LengthAwarePaginator(array_slice($timelineAll, ($timelinePage - 1) * $perPage, $perPage), count($timelineAll), $perPage, $timelinePage,
                ['path' => request()->url(), 'query' => request()->query(), 'pageName' => 'tl']),
            'timeline_all' => $fullTimeline ? $timelineAll : null,
            'findings' => $this->findings($salesId, $bills, $lines, $links, $kitchenLines, $orders, $span),
            'exceptions' => $exceptions,
        ];
    }

    /**
     * Bills linked by recorded movements, or by a kitchen record sent on one bill and matched to a line now on
     * another (an item transferred before monitoring saw it move). Two steps out, at most MAX_BILLS.
     */
    private function relatedBills(int $salesId): array
    {
        $ids = [$salesId];
        for ($depth = 0; $depth < 2; $depth++) {
            $sentHere = SourceLine::query()->select('id')->whereIn('source_order_id', SourceOrder::query()->select('id')->whereIn('quinos_sales_id_at_send', $ids));
            $linesHere = SalesLineSnapshot::query()->select('id')->whereIn('quinos_sales_id', $ids);
            $more = BillRelation::query()->where(fn ($q) => $q->whereIn('from_quinos_sales_id', $ids)->orWhereIn('to_quinos_sales_id', $ids))
                ->get(['from_quinos_sales_id', 'to_quinos_sales_id'])->flatMap(fn ($r) => [$r->from_quinos_sales_id, $r->to_quinos_sales_id])
                ->merge(SalesLineSnapshot::query()->whereIn('quinos_sales_id', $ids)->whereNotNull('quinos_sales_id_first_seen')->distinct()->limit(self::MAX_BILLS)->pluck('quinos_sales_id_first_seen'))
                ->merge(SalesLineSnapshot::query()->whereIn('quinos_sales_id_first_seen', $ids)->whereNotNull('quinos_sales_id')->distinct()->limit(self::MAX_BILLS)->pluck('quinos_sales_id'))
                ->merge(SalesLineSnapshot::query()->whereIn('id', LineLink::query()->select('sales_line_snapshot_id')->where('state', '!=', 'rejected')->whereIn('source_line_id', $sentHere))
                    ->distinct()->limit(self::MAX_BILLS)->pluck('quinos_sales_id'))
                ->merge(SourceOrder::query()->whereIn('id', SourceLine::query()->select('source_order_id')->whereIn('id',
                    LineLink::query()->select('source_line_id')->where('state', '!=', 'rejected')->whereIn('sales_line_snapshot_id', $linesHere)))
                    ->distinct()->limit(self::MAX_BILLS)->pluck('quinos_sales_id_at_send'))
                ->filter()->map(fn ($v) => (int) $v)->all();
            $next = array_values(array_unique([...$ids, ...$more]));
            if (count($next) === count($ids)) {
                break;
            }
            $ids = array_slice($next, 0, self::MAX_BILLS);
        }

        return $ids;
    }

    // ── A. Bill identity ─────────────────────────────────────────────────────────────

    private function identity(int $salesId, array $billIds, Collection $bills, Collection $history, Collection $lines, Collection $relations): array
    {
        $out = [];
        foreach ($billIds as $id) {
            $b = $bills->get($id);
            $role = $id === $salesId ? 'requested' : 'related';
            $movedIn = $lines->where('quinos_sales_id', $id)->filter(fn ($s) => $s->quinos_sales_id_first_seen !== null && (int) $s->quinos_sales_id_first_seen !== $id)->count();
            $movedOut = $lines->where('quinos_sales_id_first_seen', $id)->filter(fn ($s) => (int) $s->quinos_sales_id !== $id)->count();
            $tables = $b === null ? [] : array_values(array_unique(array_filter(array_merge([$b->table_name_first_seen],
                $history->where('bill_snapshot_id', $b->id)->where('field', 'table_name')->flatMap(fn ($h) => [$h->old_value, $h->new_value])->all(), [$b->table_name]))));
            $out[] = ['sales_id' => $id, 'role' => $role, 'bill' => $b, 'tables' => $tables,
                'original' => $movedOut > 0 ? "{$movedOut} line(s) started on this bill and are now on another bill" : null,
                'current' => $movedIn > 0 ? "{$movedIn} line(s) on this bill were first observed on another bill" : null,
                'invoice' => $b?->quinos_invoice_id,
                'evidence' => $b === null
                    ? self::ev('outside_coverage', 'No local bill snapshot', null, null, 'The bill was never observed by the collector.')
                    : self::ev('confirmed', 'tbl_sales #' . $id, $b->source_opened_at, $b->first_seen_at, $b->presence === 'removed' ? 'Removed from Quinos; local copy kept.' : null, ['bill', $b->id]),
            ];
        }

        return $out;
    }

    // ── B. Sales items ───────────────────────────────────────────────────────────────

    private function items(Collection $lines, Collection $links, Collection $kitchenLines): array
    {
        $byQuinosId = $lines->keyBy('quinos_sales_line_id');
        $children = $lines->filter(fn ($s) => $s->quinos_parent_id !== null && isset($byQuinosId[$s->quinos_parent_id]))->groupBy('quinos_parent_id');
        $kById = $kitchenLines->keyBy('id');
        $rows = [];
        foreach ($lines as $s) {
            if ($s->quinos_parent_id !== null && isset($byQuinosId[$s->quinos_parent_id])) {
                continue;   // shown under its parent
            }
            $rows[] = $this->itemRow($s, $links, $kById) + ['children' => ($children[$s->quinos_sales_line_id] ?? collect())
                ->map(fn ($c) => $this->itemRow($c, $links, $kById))->values()->all()];
        }

        return $rows;
    }

    private function itemRow(SalesLineSnapshot $s, Collection $links, Collection $kById): array
    {
        $own = $links->where('sales_line_snapshot_id', $s->id)->where('state', '!=', 'rejected');
        $type = match (true) {
            (int) $s->type === 4 => 'Instruction',
            (float) $s->quantity < 0 => 'Void line',
            $s->quinos_parent_id !== null => 'Modifier',
            default => 'Item',
        };

        return ['line' => $s, 'type' => $type, 'effective' => $s->effectiveQuantity(),
            'void' => (float) $s->void_quantity > 0 ? ((float) $s->void_quantity >= abs((float) $s->quantity) ? 'full' : 'partial') : null,
            'moved' => $s->quinos_sales_id_first_seen !== null && (int) $s->quinos_sales_id_first_seen !== (int) $s->quinos_sales_id,
            'links' => $own->map(fn ($l) => ['link' => $l, 'kitchen' => $kById->get($l->source_line_id)])->values()->all(),
            'evidence' => self::ev('confirmed', 'tbl_sales_lines #' . $s->quinos_sales_line_id, $s->source_created_at, $s->first_seen_at,
                $s->presence === 'removed' ? 'Removed from Quinos ' . $s->removed_detected_at?->format('d M H:i') . '; local copy kept.' : ($s->observed_late ? 'Observed late (reconciliation, collector catch-up after an outage, or history): no live timing is derived from it.' : null),
                ['sales_line', $s->id])];
    }

    // ── C. Station routing ───────────────────────────────────────────────────────────

    /**
     * Per item line (Phase 2): expected Kitchen Display and paper routing AT SEND TIME (configuration
     * snapshots in force then), the current configuration separately, the observed kitchen records with
     * their resolved stations, and the discrepancies. Physical paper printing is never observable.
     */
    private function routing(Collection $lines, Collection $links, Collection $kitchenLines): array
    {
        $timeline = new ConfigTimeline();
        $routing = new ItemRouting($timeline);
        $map = StationMap::tablesReady() ? new StationMap() : null;
        $resolver = $map ? new StationResolver($timeline, $map) : null;
        $timeline->loadItems($lines->pluck('quinos_item_id')->filter()->all());
        $window = (int) ($this->cfg['routing']['change_window_seconds'] ?? 120);
        $kById = $kitchenLines->keyBy('id');
        $rows = [];
        foreach ($lines->where('type', 1)->filter(fn ($s) => (float) $s->quantity > 0) as $s) {
            $at = $s->source_created_at?->format('Y-m-d H:i:s');
            $itemId = $s->quinos_item_id !== null ? (int) $s->quinos_item_id : null;
            [$sendItem, $sendBasis] = $itemId !== null && $at !== null ? $timeline->itemAt($itemId, $at) : [null, 'none'];
            if (\App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis) && ! \App\Services\Kitchen\Routing\ConfigObservation::confirmed($sendBasis)) {
                $sendBasis = 'snapshot_at_send';   // the collector's routing at send is authoritative for the line
            }
            $send = $sendItem ? $routing->analyse($sendItem, $sendBasis !== 'current_config' && $sendBasis !== 'none' ? $at : null) : null;
            $kds = array_map('intval', (array) $s->kds_printer_ids);
            [$term, $termBasis] = $timeline->terminalAt($s->terminal, $at);
            $paper = $send ? ItemRouting::paperFor($send['slot_printer_ids'], $term) : ['state' => 'undetermined', 'printer_ids' => [], 'checker_printer_id' => null,
                'note' => 'The item routing at send time is not available.'];
            [$curItem] = $itemId !== null ? $timeline->itemAt($itemId, null) : [null];
            $cur = $curItem ? $routing->analyse($curItem, null) : null;
            [$curTerm] = $timeline->terminalAt($s->terminal, null);
            $curPaper = $cur ? ItemRouting::paperFor($cur['slot_printer_ids'], $curTerm) : null;

            // A modifier is sent as part of its parent's kitchen line, so its 'modifier' link counts as observed.
            $observed = $links->where('sales_line_snapshot_id', $s->id)->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'void', 'remark', 'modifier'])
                ->map(fn ($l) => ($k = $kById->get($l->source_line_id)) ? ['kitchen' => $k, 'kind' => $l->link_kind] : null)->filter()->values();
            $expected = \App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis) ? ['ids' => $kds, 'basis' => (string) $s->routing_basis] : null;
            $observedRows = $observed->map(function ($o) use ($resolver, $expected) {
                $k = $o['kitchen'];
                $res = $resolver?->resolve($k->station_raw, $k->printer_name_raw, $k->source_created_at?->format('Y-m-d H:i:s'), $o['kind'] === 'item' ? $expected : null);

                return ['kitchen' => $k, 'kind' => $o['kind'], 'resolution' => $res,
                    'evidence' => self::ev('confirmed', 'tbl_kitchen_order_lines #' . $k->quinos_kitchen_order_line_id, $k->source_created_at, $k->first_seen_at,
                        ($o['kind'] === 'modifier' ? 'Sent as a modifier on its parent\'s kitchen display record' : 'Kitchen display record written')
                        . ' (station "' . $k->station_raw . '", routing ' . ($res['status'] ?? $k->routing_status) . ').', ['source_line', $k->id]),
                    'resolution_evidence' => $res ? self::ev($res['class'], 'Station text resolved against printer names known at send time', $k->source_created_at, null,
                        $res['summary'], null, $res['rule']) : null];
            })->all();

            $stations = [];
            if ($map !== null && $at !== null) {
                foreach ($kds as $pid) {
                    $m = $map->forPrinter($pid, $at);
                    foreach ($m['entries'] as $e) {
                        $stations[] = ['code' => $e['station']->code, 'name' => $e['station']->name, 'id' => $e['station']->id, 'role' => $e['role'], 'printer_id' => $pid, 'basis' => $m['basis']];
                    }
                }
            }

            $rows[] = ['line' => $s,
                'expected_kds' => $this->names($kds), 'expected_kds_ids' => $kds,
                'expected_paper' => $paper['state'] === 'routed' ? $this->names($paper['printer_ids']) : ($paper['state'] === 'none' ? 'None' : 'Undetermined'),
                'paper_route' => $paper + ['terminal_basis' => $termBasis],
                'send_basis' => $s->routing_basis ?? 'none', 'send_slots' => $send['slots'] ?? [],
                'expected_evidence' => match ($s->routing_basis) {
                    'snapshot_at_send' => self::ev('inferred', 'kitchen_item_routing_snapshots #' . $s->routing_snapshot_id, $s->source_created_at, $sendItem?->observed_from,
                        'Item routing in force at the creation time.', $s->routing_snapshot_id ? ['routing', $s->routing_snapshot_id] : null, 'ROUTING_AT_SEND@1'),
                    // Phase 6C.2B: the configuration was not observed at the creation time (a collector outage).
                    'snapshot_bracketed' => self::ev('inferred', 'kitchen_item_routing_snapshots #' . $s->routing_snapshot_id, $s->source_created_at, $sendItem?->observed_from,
                        'Configuration not observed at the creation time (collector outage), but the same before and after the gap: treated as known.', $s->routing_snapshot_id ? ['routing', $s->routing_snapshot_id] : null, 'ROUTING_AT_SEND@2'),
                    'unobserved_agreed' => self::ev('inferred', 'kitchen_item_routing_snapshots #' . $s->routing_snapshot_id, $s->source_created_at, $sendItem?->observed_from,
                        'Configuration changed while it was not observed, but every candidate gives the same Kitchen Display routing: treated as known.', $s->routing_snapshot_id ? ['routing', $s->routing_snapshot_id] : null, 'ROUTING_AT_SEND@2'),
                    'config_unobserved' => self::ev('uncertain', 'kitchen_item_routing_snapshots (before and after a gap)', $s->source_created_at, $sendItem?->observed_from,
                        'The configuration changed while the collector was not observing it: the routing in force at the creation time is uncertain. Shown: the configuration after the gap.', null, 'ROUTING_AT_SEND@2'),
                    'current_config' => self::ev('uncertain', 'kitchen_item_routing_snapshots (first snapshot)', $s->source_created_at, $sendItem?->observed_from,
                        'The line is older than the first configuration snapshot: routing at send time is unknown. The earliest observed routing is not treated as confirmed.', null, 'ROUTING_AT_SEND@1'),
                    default => self::ev('unavailable', 'No routing snapshot', $s->source_created_at, null, 'Routing at send time is not available.'),
                },
                'paper_evidence' => self::ev($paper['state'] === 'routed' && \App\Services\Kitchen\Routing\ConfigObservation::confirmed($termBasis) && \App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis) ? 'inferred' : ($paper['state'] === 'undetermined' ? 'unavailable' : 'uncertain'),
                    'Item Printer 1-6 × terminal "' . ($s->terminal ?? '?') . '" Printer 1-10', $s->source_created_at, $term?->observed_from, $paper['note']
                    . ($termBasis === 'current_config' ? ' The terminal configuration was observed after the send.' : ''), null, 'PAPER_ROUTE@1'),
                'current' => $cur === null ? null : ['kds' => $this->names($cur['kds_printer_ids']), 'kds_ids' => $cur['kds_printer_ids'], 'slots' => $cur['slots'],
                    'paper' => $curPaper && $curPaper['state'] === 'routed' ? $this->names($curPaper['printer_ids']) : ($curPaper['state'] ?? 'undetermined'),
                    'observed_from' => $curItem?->observed_from?->format('Y-m-d H:i:s')],
                'stations' => $stations,
                'observed' => $observedRows,
                'discrepancies' => $this->discrepancies($s, $kds, $paper, $cur, $observedRows, $itemId !== null && $at !== null ? $timeline->changesNear($itemId, $at, $window) : [], $window),
                'paper' => self::ev('unavailable', 'Quinos does not record paper printing', null, null, 'Paper ticket: Not observable.'),
            ];
        }

        return $rows;
    }

    /** @return list<array{class: string, text: string}> */
    private function discrepancies(SalesLineSnapshot $s, array $kds, array $paper, ?array $cur, array $observed, array $changes, int $window): array
    {
        $out = [];
        $known = \App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis);
        if ($s->routing_basis === \App\Services\Kitchen\Routing\ConfigObservation::UNOBSERVED) {
            $out[] = ['class' => 'uncertain', 'text' => 'The configuration changed while the collector was not observing it: the routing at send time is uncertain (configuration uncertainty, not a confirmed discrepancy).'];
        } elseif (! $known) {
            $out[] = ['class' => $s->routing_basis === 'current_config' ? 'uncertain' : 'unavailable',
                'text' => 'Routing at send time is unknown; the current configuration is shown separately and is not used as historical routing.'];
        }
        if ($changes !== []) {
            $out[] = ['class' => 'uncertain', 'text' => "The configuration changed within {$window} s of the send (" . implode(', ', array_map(fn ($c) => $c['entity'] . ' at ' . $c['at'], $changes)) . '): which routing Quinos used is not certain.'];
        }
        $items = array_filter($observed, fn ($o) => $o['kind'] === 'item');
        if ($known && $kds !== [] && $observed === []) {
            $out[] = ['class' => 'inferred', 'text' => 'Routed to a Kitchen Display at send time, but no kitchen record is linked.'];
        }
        if ($known && $kds === [] && $items !== []) {
            $out[] = ['class' => 'uncertain', 'text' => 'A kitchen record was observed although the routing at send time had no Kitchen Display printer.'];
        }
        foreach ($items as $o) {
            $r = $o['resolution'];
            if ($r === null) {
                continue;
            }
            if (in_array($r['status'], ['ambiguous', 'unknown', 'config_mismatch', 'truncated'], true)) {
                $out[] = ['class' => $r['class'], 'text' => 'Kitchen line ' . $o['kitchen']->quinos_kitchen_order_line_id . ': ' . $r['summary']];
            } elseif ($known && $kds !== [] && $r['printer_ids'] !== [] && ! self::sameSet($r['printer_ids'], $kds)) {
                $out[] = ['class' => 'uncertain', 'text' => 'Kitchen line ' . $o['kitchen']->quinos_kitchen_order_line_id . ' names ' . $this->names($r['printer_ids'])
                    . '; the routing at send time expects ' . $this->names($kds) . '.'];
            }
            if ($r['printer_ids'] !== [] && $r['stations'] === []) {
                $out[] = ['class' => 'inferred', 'text' => 'Kitchen line ' . $o['kitchen']->quinos_kitchen_order_line_id . ': its printer(s) have no portal station.'];
            }
        }
        if ($known && $cur !== null && ! self::sameSet($cur['kds_printer_ids'], $kds, true)) {
            $out[] = ['class' => 'confirmed', 'text' => 'The item\'s Kitchen Display routing has changed since the send (now ' . $this->names($cur['kds_printer_ids']) . ').'];
        }
        if ($paper['state'] === 'none' && $kds === [] && $known) {
            $out[] = ['class' => 'inferred', 'text' => 'Neither a Kitchen Display nor a paper route from this terminal at send time: no kitchen ticket was expected.'];
        }

        return $out;
    }

    private static function sameSet(array $a, array $b, bool $allowEmpty = false): bool
    {
        $a = array_map('intval', $a);
        $b = array_map('intval', $b);
        sort($a);
        sort($b);

        return $a === $b && ($allowEmpty || $a !== []);
    }

    // ── D. Kitchen records ───────────────────────────────────────────────────────────

    private function kitchen(Collection $orders, Collection $kitchenLines, Collection $links, Collection $lines, Collection $work, Collection $workEvents, array $service = []): array
    {
        $salesById = $lines->keyBy('id');
        $byOrder = $kitchenLines->groupBy('source_order_id');
        $workByLine = $work->groupBy('source_line_id');

        return $orders->map(fn (SourceOrder $o) => ['order' => $o,
            'evidence' => self::ev('confirmed', 'tbl_kitchen_orders #' . $o->quinos_kitchen_order_id, $o->source_created_at, $o->first_seen_at,
                $o->presence === 'removed' ? 'Removed from Quinos ' . $o->removed_detected_at?->format('d M H:i') . ($o->removal_expected ? ' (expected cleanup)' : ' (unexpected)') . '; local copy kept.' : null,
                ['source_order', $o->id]),
            'lines' => ($byOrder[$o->id] ?? collect())->map(fn (SourceLine $k) => ['kitchen' => $k,
                'links' => $links->where('source_line_id', $k->id)->map(fn ($l) => ['link' => $l, 'sales' => $salesById->get($l->sales_line_snapshot_id)])->values()->all(),
                'evidence' => self::ev('confirmed', 'tbl_kitchen_order_lines #' . $k->quinos_kitchen_order_line_id, $k->source_created_at, $k->first_seen_at,
                    $k->presence === 'removed' ? 'Removed from Quinos; local copy kept.' : null, ['source_line', $k->id]),
                'service' => $service[$k->id] ?? null,
                'monitor' => ($workByLine[$k->id] ?? collect())->map(fn (WorkItem $w) => ['work' => $w,
                    'events' => ($workEvents[$w->id] ?? collect())->values()->all(),
                    'evidence' => $w->status !== 'pending'
                        ? self::ev('confirmed', 'kitchen_work_items #' . $w->id, null, $w->acknowledged_at,
                            'Acknowledged in the portal by ' . ($w->acknowledger?->name ?? 'staff #' . $w->acknowledged_by) . '. A portal record: Quinos is unchanged and it does not prove a paper ticket printed.')
                        : self::ev('unavailable', 'kitchen_work_items #' . $w->id, null, null, 'No acknowledgement recorded in the portal.'),
                ])->values()->all(),
            ])->values()->all(),
        ])->values()->all();
    }

    // ── E. Print activity ────────────────────────────────────────────────────────────

    private function prints(Collection $activity): array
    {
        return $activity->filter(fn ($a) => isset(self::PRINT_EVENTS[$a->event_type]))->map(fn (ActivityEvent $a) => ['event' => $a,
            'label' => self::PRINT_EVENTS[$a->event_type],
            'evidence' => self::ev('confirmed', 'tbl_activity_logs #' . $a->quinos_activity_log_id, $a->source_at, $a->observed_at,
                'Print requested from ' . ($a->terminal ?? 'an unknown terminal') . '. Result: Not observable.', ['activity', $a->id]),
        ])->values()->all();
    }

    /**
     * A line seen on another bill (evidence line_moved) is only an uncertain "possible merge" when Quinos
     * recorded no transfer, merge or split between the same two bills. When it did, the line move is the
     * same movement seen a second way: it is left out of the report (the stored relation is unchanged).
     */
    private static function withoutExplainedLineMoves(Collection $relations): Collection
    {
        $recorded = $relations->filter(fn ($r) => $r->evidence !== 'line_moved')
            ->map(fn ($r) => $r->from_quinos_sales_id . '>' . $r->to_quinos_sales_id)->flip();

        return $relations->reject(fn ($r) => $r->evidence === 'line_moved'
            && isset($recorded[$r->from_quinos_sales_id . '>' . $r->to_quinos_sales_id]))->values();
    }

    // ── F. Bill movements ────────────────────────────────────────────────────────────

    private function movements(Collection $relations, Collection $activity, Collection $history, Collection $bills, Collection $lines,
        Collection $links, Collection $kitchenLines, Collection $orders): array
    {
        $rows = [];
        $lineById = $lines->keyBy('id');
        $orderById = $orders->keyBy('id');
        $kById = $kitchenLines->keyBy('id');
        foreach ($links->where('state', '!=', 'rejected') as $l) {
            $k = $kById->get($l->source_line_id);
            $o = $k ? $orderById->get($k->source_order_id) : null;
            $s = $lineById->get($l->sales_line_snapshot_id);
            if ($o === null || $s === null || (int) $o->quinos_sales_id_at_send === (int) $s->quinos_sales_id) {
                continue;
            }
            $rows[] = ['kind' => 'Item now on another bill', 'from' => (int) $o->quinos_sales_id_at_send, 'to' => (int) $s->quinos_sales_id,
                'from_table' => $o->table_name_at_send ?: null, 'to_table' => $bills->get((int) $s->quinos_sales_id)?->table_name, 'line' => $s, 'at' => $k->source_created_at,
                'description' => "Kitchen line {$k->quinos_kitchen_order_line_id} was sent on bill {$o->quinos_sales_id_at_send}; the matched sales line is now on bill {$s->quinos_sales_id}.",
                'evidence' => self::ev($l->confidence === 'high' ? 'inferred' : 'uncertain', 'kitchen_line_links #' . $l->id . ' (' . $l->confidence . ' confidence, pass ' . $l->pass . ')',
                    $k->source_created_at, $l->created_at, 'Original bill from the kitchen record, current bill from the sales line. Inferred from the match, not recorded by Quinos as a move.')];
        }
        foreach ($relations as $r) {
            $line = $r->sales_line_snapshot_id ? $lineById->get($r->sales_line_snapshot_id) : null;
            [$label, $class, $why] = match (true) {
                // Phase 6D reliability (P1): relations taken from the activity log are labelled by that evidence
                $r->relation === 'join_table' => ['Table join (activity log)', 'uncertain', 'Quinos logged "Join table"; which bills and lines were joined is not recorded, so nothing is inferred from it.'],
                $r->relation === 'transfer_item' && $r->to_quinos_sales_id === null => ['Item transfer, target bill not identified (activity log)', 'uncertain',
                    'Quinos logged "Transfer item … to TBL …": the table is named, not the bill.'],
                $r->relation === 'transfer_item' => ['Item transfer (activity log)', 'confirmed', 'Quinos logged "Transfer item … to SalesID …" with no quantity: the whole line is taken to have moved.'],
                $r->evidence === 'activity_log' && $r->to_quinos_sales_id === null => ['Item transfer, target bill not identified (activity log)', 'uncertain',
                    'Quinos logged the transfer to a table or a new bill; the target bill could not be identified.'],
                $r->evidence === 'activity_log' => ['Item transfer (activity log)', 'confirmed', 'Quinos logged "Transfer N item to … from …" in the activity log.'],
                $r->relation === 'transfer_full' => ['Whole-bill transfer', 'confirmed', 'Recorded by Quinos in the line remark (TRNS FROM).'],
                $r->relation === 'transfer_partial' => ['Partial transfer', 'confirmed', 'Recorded by Quinos in the line remark (Trans from TBL).'],
                $r->relation === 'merge' && $r->evidence !== 'line_moved' => ['Merge', 'confirmed', 'Recorded by Quinos.'],
                $r->relation === 'split' => ['Split', $r->evidence === 'line_moved' ? 'uncertain' : 'confirmed', 'Split of the bill.'],
                default => ['Uncertain movement (possible merge)', 'uncertain', 'The line was observed on another bill; Quinos recorded no transfer or merge for it.'],
            };
            $rows[] = ['kind' => $label, 'from' => $r->from_quinos_sales_id, 'to' => $r->to_quinos_sales_id, 'from_table' => $r->from_table, 'to_table' => $r->to_table,
                'line' => $line, 'at' => $r->observed_at,
                'evidence' => self::ev($class, 'kitchen_bill_relations #' . $r->id . ' (' . $r->evidence . ')', null, $r->observed_at, $why, ['relation', $r->id])];
        }
        foreach ($activity->whereIn('event_type', ['transfer', 'transfer_item', 'join_table', 'change_table']) as $a) {
            $rows[] = ['kind' => match ($a->event_type) {
                'transfer', 'transfer_item' => 'Transfer (activity log)', 'join_table' => 'Table join (activity log, ambiguous)', default => 'Table change (activity log)'},
                'from' => $a->quinos_sales_id, 'to' => $a->target_sales_id, 'from_table' => $a->from_table, 'to_table' => $a->to_table, 'line' => null,
                'at' => $a->source_at, 'description' => QuinosText::instance()->activityText($a->description_raw, $a->event_type),
                // a logged table join is a recorded row, but it does not say which bills or lines were joined: it is never shown as a confirmed movement
                'evidence' => $a->event_type === 'join_table'
                    ? self::ev('uncertain', 'tbl_activity_logs #' . $a->quinos_activity_log_id, $a->source_at, $a->observed_at, 'Quinos logged a table join; which bills and lines were joined is not recorded, so nothing is inferred from it.', ['activity', $a->id])
                    : self::ev('confirmed', 'tbl_activity_logs #' . $a->quinos_activity_log_id, $a->source_at, $a->observed_at, null, ['activity', $a->id])];
        }
        $billBySnapshot = $bills->keyBy('id');
        foreach ($history->where('field', 'table_name') as $h) {
            $rows[] = ['kind' => 'Table changed (between observations)', 'from' => $billBySnapshot->get($h->bill_snapshot_id)?->quinos_sales_id, 'to' => null,
                'from_table' => $h->old_value, 'to_table' => $h->new_value, 'line' => null, 'at' => $h->observed_at,
                'evidence' => self::ev('confirmed', 'kitchen_bill_history #' . $h->id, null, $h->observed_at, 'Seen as a difference between two snapshots: it happened before the observation time.')];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $rows;
    }

    // ── G. Cancellation history ──────────────────────────────────────────────────────

    private function cancellations(Collection $lines, Collection $lineHistory, Collection $activity, Collection $bills, Collection $billHistory): array
    {
        $rows = [];
        $byId = $lines->keyBy('id');
        foreach ($lines->filter(fn ($s) => (float) $s->void_quantity > 0) as $s) {
            $full = (float) $s->void_quantity >= abs((float) $s->quantity);
            $rows[] = ['kind' => $full ? 'Full void' : 'Partial void', 'line' => $s, 'quantity' => (float) $s->void_quantity, 'reason' => $s->void_reason,
                'at' => $s->source_void_at, 'evidence' => self::ev('confirmed', 'tbl_sales_lines #' . $s->quinos_sales_line_id . ' (voidQuantity)', $s->source_void_at,
                    $lineHistory->where('sales_line_snapshot_id', $s->id)->where('field', 'void_quantity')->first()?->observed_at ?? $s->first_seen_at,
                    $s->source_void_at === null ? 'Quinos recorded no void time; the observation time is shown.' : null, ['sales_line', $s->id])];
        }
        foreach ($lines->filter(fn ($s) => (int) $s->type === 1 && (float) $s->quantity < 0) as $s) {
            $rows[] = ['kind' => 'Void line (negative quantity)', 'line' => $s, 'quantity' => (float) $s->quantity, 'reason' => $s->void_reason, 'at' => $s->source_created_at,
                'evidence' => self::ev('confirmed', 'tbl_sales_lines #' . $s->quinos_sales_line_id, $s->source_created_at, $s->first_seen_at, null, ['sales_line', $s->id])];
        }
        foreach ($lineHistory->where('field', 'void_quantity') as $h) {
            $rows[] = ['kind' => 'voidQuantity changed ' . ($h->old_value ?? '0') . ' → ' . $h->new_value, 'line' => $byId->get($h->sales_line_snapshot_id),
                'quantity' => null, 'reason' => null, 'at' => $h->observed_at,
                'evidence' => self::ev('confirmed', 'kitchen_sales_line_history #' . $h->id, null, $h->observed_at, 'Seen between two snapshots.')];
        }
        foreach ($activity->where('event_type', 'void_before_done') as $a) {
            $rows[] = ['kind' => 'Void before done (context only)', 'line' => null, 'quantity' => $a->quantity, 'reason' => QuinosText::instance()->activityItem($a->description_raw, $a->event_type, $a->item_description), 'at' => $a->source_at,
                'evidence' => self::ev('confirmed', 'tbl_activity_logs #' . $a->quinos_activity_log_id, $a->source_at, $a->observed_at,
                    'A line removed on the POS before it was saved. It never reached the database and is not a kitchen issue.', ['activity', $a->id])];
        }
        $billBySnapshot = $bills->keyBy('id');
        foreach ($billHistory->where('field', 'void_check') as $h) {
            $rows[] = ['kind' => 'Bill void-checked', 'line' => null, 'quantity' => null, 'reason' => $billBySnapshot->get($h->bill_snapshot_id)?->void_reason, 'at' => $h->observed_at,
                'evidence' => self::ev('confirmed', 'kitchen_bill_history #' . $h->id, null, $h->observed_at, 'Bill ' . $billBySnapshot->get($h->bill_snapshot_id)?->quinos_sales_id)];
        }
        usort($rows, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $rows;
    }

    // ── H. Evidence timeline ─────────────────────────────────────────────────────────

    private function timeline(Collection $bills, Collection $billHistory, Collection $lines, Collection $lineHistory, Collection $orders,
        Collection $kitchenLines, Collection $activity, Collection $relations, array $exceptions, array $span, ?Collection $work = null, ?Collection $workEvents = null,
        array $service = []): array
    {
        $offsets = $this->offsets();
        $ev = [];
        // 'plain' (Phase 6C.4): the label without staff names or free text copied from Quinos, for the per-bill export;
        // 'private_note': the evidence note is staff-written (an exception reason), left out of the export.
        $add = function (?Carbon $at, string $kind, string $label, array $evidence, ?string $terminal = null, bool $sourceTime = true, ?string $plain = null, bool $privateNote = false) use (&$ev, $offsets) {
            if ($at === null) {
                return;
            }
            $est = $at->copy();
            $corrected = false;
            if ($sourceTime && $terminal !== null && isset($offsets[$terminal])) {
                $est = $at->copy()->subSeconds($offsets[$terminal]);
                $corrected = true;
            }
            $ev[] = ['at' => $at, 'est' => $est, 'corrected' => $corrected, 'time_kind' => $sourceTime ? 'source' : 'observed', 'terminal' => $terminal,
                'kind' => $kind, 'label' => $label, 'plain' => $plain ?? $label, 'private_note' => $privateNote, 'evidence' => $evidence, 'order_uncertain' => false];
        };
        $sBill = $bills->keyBy('id');
        foreach ($bills as $b) {
            $add($b->source_opened_at, 'bill', "Bill {$b->quinos_sales_id} opened (table " . ($b->table_name_first_seen ?? '—') . ')', $this->identityEv($b), $b->opening_terminal);
            if ($b->closed_seen_at) {
                $add($b->closed_seen_at, 'bill', "Bill {$b->quinos_sales_id} observed closed", self::ev('confirmed', 'tbl_sales #' . $b->quinos_sales_id, null, $b->closed_seen_at), null, false);
            }
        }
        foreach ($billHistory->whereNotIn('field', ['closed']) as $h) {
            $add($h->observed_at, 'bill', 'Bill ' . $sBill->get($h->bill_snapshot_id)?->quinos_sales_id . ": {$h->field} " . ($h->old_value ?? '—') . ' → ' . ($h->new_value ?? '—'),
                self::ev('confirmed', 'kitchen_bill_history #' . $h->id, null, $h->observed_at, 'Changed before this observation.'), null, false);
        }
        foreach ($lines as $s) {
            $add($s->source_created_at, 'sales', sprintf('Sales line %d: %s × %s (bill %d)', $s->quinos_sales_line_id, self::qty($s->quantity), $s->description, $s->quinos_sales_id_first_seen ?? $s->quinos_sales_id),
                self::ev('confirmed', 'tbl_sales_lines #' . $s->quinos_sales_line_id, $s->source_created_at, $s->first_seen_at, null, ['sales_line', $s->id]), $s->terminal);
            if ($s->source_void_at) {
                $add($s->source_void_at, 'void', sprintf('Sales line %d voided (%s)', $s->quinos_sales_line_id, self::qty($s->void_quantity)),
                    self::ev('confirmed', 'tbl_sales_lines #' . $s->quinos_sales_line_id, $s->source_void_at, null, $s->void_reason), $s->terminal);
            }
            if ($s->removed_detected_at) {
                $add($s->removed_detected_at, 'removed', "Sales line {$s->quinos_sales_line_id} no longer in Quinos (local copy kept)",
                    self::ev('confirmed', 'kitchen_sales_line_snapshots #' . $s->id, null, $s->removed_detected_at), null, false);
            }
        }
        $lById = $lines->keyBy('id');
        foreach ($lineHistory as $h) {
            $s = $lById->get($h->sales_line_snapshot_id);
            $add($h->observed_at, $h->field === 'void_quantity' ? 'void' : 'sales', "Sales line {$s?->quinos_sales_line_id}: {$h->field} " . ($h->old_value ?? '—') . ' → ' . ($h->new_value ?? '—'),
                self::ev('confirmed', 'kitchen_sales_line_history #' . $h->id, null, $h->observed_at, 'Changed before this observation.'), null, false);
        }
        foreach ($orders as $o) {
            $add($o->source_created_at, 'kitchen', "Kitchen order {$o->quinos_kitchen_order_id} written" . self::details(['order no. ' => $o->order_no, 'station ' => $o->station_raw ? '"' . $o->station_raw . '"' : null]),
                self::ev('confirmed', 'tbl_kitchen_orders #' . $o->quinos_kitchen_order_id, $o->source_created_at, $o->first_seen_at, 'Kitchen display record. Not proof of a paper ticket.', ['source_order', $o->id]));
            if ($o->source_bumped_at) {
                $add($o->source_bumped_at, 'kitchen', "Kitchen order {$o->quinos_kitchen_order_id} bumped in Quinos",
                    self::ev('confirmed', 'tbl_kitchen_orders #' . $o->quinos_kitchen_order_id, $o->source_bumped_at, null));
            }
            if ($o->removed_detected_at) {
                $add($o->removed_detected_at, 'removed', "Kitchen order {$o->quinos_kitchen_order_id} no longer in Quinos (local copy kept)",
                    self::ev('confirmed', 'kitchen_source_orders #' . $o->id, null, $o->removed_detected_at, $o->removal_expected ? 'Expected 7-day cleanup.' : 'Not explained by the 7-day cleanup.'), null, false);
            }
        }
        foreach ($kitchenLines as $k) {
            $add($k->source_created_at, 'kitchen', sprintf('Kitchen line %d: %s × %s → "%s"', $k->quinos_kitchen_order_line_id, self::qty($k->quantity_sent), $k->description, $k->station_raw),
                self::ev('confirmed', 'tbl_kitchen_order_lines #' . $k->quinos_kitchen_order_line_id, $k->source_created_at, $k->first_seen_at, null, ['source_line', $k->id]));
            if ($k->source_completed_at) {
                $add($k->source_completed_at, 'kitchen', "Kitchen line {$k->quinos_kitchen_order_line_id} completed in Quinos",
                    self::ev('confirmed', 'tbl_kitchen_order_lines #' . $k->quinos_kitchen_order_line_id, $k->source_completed_at, null));
            }
        }
        $kLines = $kitchenLines->keyBy('id');
        // Portal workflow (Phases 3-4): every staff action, correction and observed source change, in the portal clock.
        $workById = ($work ?? collect())->keyBy('id');
        foreach (($workEvents ?? collect())->flatten(1) as $we) {
            $w = $workById->get($we->work_item_id);
            $k = $w ? $kLines->get($w->source_line_id) : null;
            $system = ($we->actor_type ?? 'staff') === 'system';
            $label = sprintf('Kitchen line %d at %s: %s%s%s%s', $k?->quinos_kitchen_order_line_id, $w?->station?->code ?? 'station #' . $w?->station_id,
                str_replace('_', ' ', $we->event), $we->quantity !== null ? ' (' . self::qty($we->quantity) . ')' : '',
                $system ? ' — observed from Quinos' : ' by ' . ($we->actor?->name ?? 'staff #' . $we->actor_id), $we->reason ? ' — reason: ' . $we->reason : '');
            $plain = sprintf('Kitchen line %d at %s: %s%s%s', $k?->quinos_kitchen_order_line_id, $w?->station?->code ?? 'station #' . $w?->station_id,
                str_replace('_', ' ', $we->event), $we->quantity !== null ? ' (' . self::qty($we->quantity) . ')' : '', $system ? ' — observed from Quinos' : ' by staff #' . $we->actor_id);
            $add(Carbon::parse($we->created_at), 'portal', $label,
                self::ev($system ? 'inferred' : 'confirmed', 'kitchen_work_item_events #' . $we->id, null, Carbon::parse($we->created_at),
                    $system ? 'Portal observation of a source change. The work item was not changed by staff.' : 'Portal record (portal clock). Quinos unchanged; not proof of printing.'), null, false, $plain);
        }
        // Collection and service (Phase 6B): who collected, served, handed over or returned, and on what basis.
        foreach ($service as $lineId => $sv) {
            $k = $kLines->get($lineId);
            foreach ($sv['events'] as $se) {
                $label = sprintf('Kitchen line %d: %s%s%s%s%s', $k?->quinos_kitchen_order_line_id, \App\Models\Kitchen\ServiceEvent::LABELS[$se->event] ?? $se->event,
                    $se->quantity !== null ? ' (' . self::qty($se->quantity) . ')' : '', $se->table_at_action ? ' — table ' . $se->table_at_action : '',
                    ' — ' . ($se->handler?->name ?? 'staff #' . $se->handler_staff_id) . ($se->handler_basis !== 'self_reported' ? ' (' . (\App\Models\Kitchen\ServiceEvent::BASIS_LABELS[$se->handler_basis] ?? $se->handler_basis) . ($se->actor && (int) $se->actor_staff_id !== (int) $se->handler_staff_id ? ', recorded by ' . $se->actor->name : '') . ')' : ''),
                    $se->reason ? ' — reason: ' . $se->reason : '');
                $plain = sprintf('Kitchen line %d: %s%s%s — staff #%s%s', $k?->quinos_kitchen_order_line_id, \App\Models\Kitchen\ServiceEvent::LABELS[$se->event] ?? $se->event,
                    $se->quantity !== null ? ' (' . self::qty($se->quantity) . ')' : '', $se->table_at_action ? ' — table ' . $se->table_at_action : '', $se->handler_staff_id,
                    $se->handler_basis !== 'self_reported' ? ' (' . (\App\Models\Kitchen\ServiceEvent::BASIS_LABELS[$se->handler_basis] ?? $se->handler_basis) . ')' : '');
                $provisional = ($se->details['evidence'] ?? null) === 'provisional';
                if ($provisional) {
                    $suffix = ' — PROVISIONAL' . (! empty($se->details['already_taken']) ? ' (recorded as already taken; supervisor review)' : '');
                    $label .= $suffix;
                    $plain .= $suffix;
                }
                $add(Carbon::parse($se->created_at), 'portal', $label, self::ev($provisional ? 'uncertain' : 'confirmed', 'kitchen_service_events #' . $se->id, null, Carbon::parse($se->created_at),
                    $provisional ? 'Portal record of a staff action made while collection from Quinos was stale: cancellations and bill movements at that time were not known. Provisional, not verified.'
                        : 'Portal record of a staff action (portal clock). Not inferred from payment, bill closure, time or Quinos.'), null, false, $plain);
            }
        }
        foreach ($activity as $a) {
            $label = self::PRINT_EVENTS[$a->event_type] ?? ucfirst(str_replace('_', ' ', $a->event_type));
            $add($a->source_at, isset(self::PRINT_EVENTS[$a->event_type]) ? 'print' : 'activity', $label . ': ' . mb_strimwidth(QuinosText::instance()->activityText($a->description_raw, $a->event_type), 0, 120, '…'),
                self::ev('confirmed', 'tbl_activity_logs #' . $a->quinos_activity_log_id, $a->source_at, $a->observed_at,
                    isset(self::PRINT_EVENTS[$a->event_type]) ? 'Requested. The physical result is not observable.' : null, ['activity', $a->id]), $a->terminal, true,
                $label . ($a->terminal ? ' (POS ' . $a->terminal . ')' : ''));
        }
        foreach ($relations as $r) {
            $add($r->observed_at, 'movement', sprintf('Bill relation %s: %s → %s', $r->relation, $r->from_quinos_sales_id ?? $r->from_table ?? '?', $r->to_quinos_sales_id ?? '?'),
                self::ev($r->evidence === 'line_moved' ? 'uncertain' : 'confirmed', 'kitchen_bill_relations #' . $r->id, null, $r->observed_at, null, ['relation', $r->id]), null, false);
        }
        $exIds = collect($exceptions)->pluck('exception.id');
        foreach (ExceptionEvent::query()->whereIn('exception_id', $exIds)->with('actor:id,name')->orderBy('id')->limit(300)->get() as $e) {
            $ref = collect($exceptions)->firstWhere('exception.id', $e->exception_id)['exception']->reference ?? '';
            $add($e->created_at, 'portal', "{$ref}: " . str_replace('_', ' ', $e->event) . ($e->to_value ? ' → ' . $e->to_value : '') . ($e->actor && $e->actor->name !== $e->to_value ? ' (' . $e->actor->name . ')' : ''),
                self::ev('confirmed', 'kitchen_exception_events #' . $e->id, null, $e->created_at, $e->reason), null, false,
                "{$ref}: " . str_replace('_', ' ', $e->event) . (in_array($e->event, ['assigned', 'reassigned'], true) || $e->to_value === null ? '' : ' → ' . $e->to_value), true);
        }
        foreach ($this->gaps($span) as $g) {
            $add(Carbon::parse($g['from']), 'coverage', 'Monitoring gap until ' . $g['to'] . ' (' . ($g['reason'] ?? 'unknown') . ')',
                self::ev('outside_coverage', 'kitchen_coverage_periods', null, Carbon::parse($g['to']), 'Absence of records in this period proves nothing.'), null, false);
        }

        usort($ev, fn ($a, $b) => [$a['est']->getTimestamp(), $a['kind'] === 'portal'] <=> [$b['est']->getTimestamp(), $b['kind'] === 'portal']);
        $tolerance = (int) $this->cfg['clocks']['known_threshold_seconds'];
        for ($i = 1; $i < count($ev); $i++) {
            $a = $ev[$i - 1];
            $b = $ev[$i];
            if ($a['time_kind'] === 'source' && $b['time_kind'] === 'source' && $a['terminal'] && $b['terminal'] && $a['terminal'] !== $b['terminal']
                && abs($b['est']->getTimestamp() - $a['est']->getTimestamp()) <= $tolerance) {
                $ev[$i]['order_uncertain'] = $ev[$i - 1]['order_uncertain'] = true;
            }
        }

        return $ev;
    }

    /**
     * Collection and service of each top-level kitchen line (Phase 6B), with the observed durations between steps.
     * A step that was not observed has no duration: nothing is estimated. "Send → acknowledgement" and "Overall" start at
     * the display time Quinos recorded (terminal clock) and end on the portal clock: indicative, never exact.
     *
     * @return array<int, array<string, mixed>> source_line_id => service record
     */
    private function service(Collection $kitchenLines, Collection $work): array
    {
        if ($work->isEmpty() || ! \App\Models\Kitchen\ServiceLine::tablesReady()) {
            return [];
        }
        $lines = \App\Models\Kitchen\ServiceLine::query()->whereIn('source_line_id', $kitchenLines->pluck('id'))->get()->keyBy('source_line_id');
        $events = $lines->isEmpty() ? collect() : \App\Models\Kitchen\ServiceEvent::query()->with(['handler:id,name', 'actor:id,name'])
            ->whereIn('service_line_id', $lines->pluck('id'))->orderBy('id')->get()->groupBy('service_line_id');
        $out = [];
        foreach ($work->groupBy('source_line_id') as $lineId => $items) {
            $k = $kitchenLines->firstWhere('id', $lineId);
            if ($k === null || $k->quinos_parent_line_id !== null) {
                continue;
            }
            $sl = $lines->get($lineId);
            $ev = $sl ? ($events[$sl->id] ?? collect()) : collect();
            $counted = $items->filter(fn ($w) => (int) $w->station_key > 0 && $w->assignment !== 'ignored' && $w->coord_role !== 'observer');
            $min = static fn ($c) => $c->filter()->sort()->first();
            $eligible = $min($counted->pluck('eligible_at'));
            $ack = $min($counted->pluck('acknowledged_at'));
            $prep = $min($counted->pluck('prep_started_at'));
            $ready = $counted->isNotEmpty() && $counted->every(fn ($w) => $w->status === 'ready') ? $counted->pluck('ready_at')->filter()->sort()->last() : null;
            $collected = $ev->firstWhere('event', 'collected')?->created_at;
            $served = $ev->first(fn ($e) => in_array($e->event, ['served', 'handed_over'], true))?->created_at;
            $direct = $ev->firstWhere('event', 'served_direct')?->created_at;
            $fully = $sl && \App\Services\Kitchen\Monitor\Quantity::cmp($sl->qty_served + $sl->qty_direct, (float) ($k->quantity_sent ?? 0)) >= 0
                ? $ev->filter(fn ($e) => in_array($e->event, ['served', 'handed_over', 'served_direct'], true))->last()?->created_at : null;
            $span = static function ($from, $to, bool $crossClock = false) {
                if ($from === null || $to === null) {
                    return ['seconds' => null, 'note' => 'Not observed'];
                }
                $secs = (int) Carbon::parse($from)->diffInSeconds(Carbon::parse($to), false);
                if ($secs < 0) {
                    return ['seconds' => null, 'note' => 'Clock order uncertain'];
                }

                return ['seconds' => $secs, 'note' => $crossClock ? 'Quinos display time to portal clock: indicative' : null];
            };
            $out[(int) $lineId] = [
                'line' => $sl, 'events' => $ev->values()->all(),
                'durations' => [
                    'Send → acknowledgement' => $span($eligible, $ack, true),
                    'Acknowledgement → preparation' => $span($ack, $prep),
                    'Preparation → ready' => $span($prep, $ready),
                    'Ready → collection' => $span($ready, $collected),
                    'Collection → service' => $span($collected, $served),
                    'Ready → direct service' => $direct !== null ? $span($ready, $direct) : ['seconds' => null, 'note' => 'Not observed'],
                    'Overall (send → fully served)' => $span($eligible, $fully, true),
                ],
            ];
        }

        return $out;
    }

    /** @return array<string, int> terminal => seconds its clock runs ahead (known offsets only) */
    private function offsets(): array
    {
        $out = [];
        $threshold = (int) $this->cfg['clocks']['known_threshold_seconds'];
        foreach (TerminalClock::query()->where('method', 'collector_bound')->orderBy('sample_date')->get() as $t) {
            // Known when the band excludes zero by more than the threshold (the rule of ClockEvidence::known).
            $ahead = $t->offset_min_seconds !== null && $t->offset_min_seconds > $threshold;
            $behind = $t->offset_max_seconds !== null && $t->offset_max_seconds < -$threshold;
            if ($ahead || $behind) {
                $out[$t->terminal] = $t->offset_min_seconds !== null && $t->offset_max_seconds !== null
                    ? (int) round(($t->offset_min_seconds + $t->offset_max_seconds) / 2)
                    : (int) ($ahead ? $t->offset_min_seconds : $t->offset_max_seconds);
            }
        }

        return $out;
    }

    // ── I. Findings ──────────────────────────────────────────────────────────────────

    private function findings(int $salesId, Collection $bills, Collection $lines, Collection $links, Collection $kitchenLines, Collection $orders, array $span): array
    {
        $f = [];
        $grace = (int) $this->cfg['integrity']['grace_seconds'];
        $cutoff = Carbon::parse($this->now)->subSeconds($grace);
        $kById = $kitchenLines->keyBy('id');
        $rule = (int) $this->cfg['matching']['rule_version'];
        // Phase 6C.2F: active possible-move findings of the integrity check, by sales-line snapshot.
        $moves = [];
        $moveSubjects = ExceptionSubject::query()->where('subject_type', 'sales_line')->whereIn('subject_id', $lines->pluck('id'))->pluck('subject_id', 'exception_id');
        if ($moveSubjects->isNotEmpty()) {
            foreach (ExceptionCase::query()->whereIn('id', $moveSubjects->keys())->where('code', 'TXN_UNLOGGED_MOVE_CANDIDATE')
                ->whereIn('status', \App\Services\Kitchen\Exceptions\ExceptionCatalogue::ACTIVE)->orderBy('id')->get() as $m) {
                $moves[(int) $moveSubjects[$m->id]] ??= $m;
            }
        }

        if (! $bills->has($salesId)) {
            $f[] = self::finding('outside_coverage', "Bill {$salesId} was never observed by the collector. Its records cannot be assessed (live Quinos lookup is disabled).",
                'No local snapshot', null, $this->now, null, 'bill_not_observed');
        }
        // Phase 6C.2B: the same expected-routing rule as the integrity check (configuration gaps, kitchen-record evidence, terminal caching).
        $expectedRouting = new \App\Services\Kitchen\Routing\ExpectedRouting(new \App\Services\Kitchen\Routing\ConfigTimeline(),
            (int) ($this->cfg['routing']['terminal_cache_seconds'] ?? 0), (int) ($this->cfg['routing']['change_window_seconds'] ?? 120),
            (int) ($this->cfg['routing']['evidence_tolerance_seconds'] ?? 900));
        foreach ($lines->where('type', 1)->filter(fn ($s) => (float) $s->quantity > 0 && $s->quinos_parent_id === null) as $s) {
            $label = "Sales line {$s->quinos_sales_line_id} ({$s->description})";
            $own = $links->where('sales_line_snapshot_id', $s->id)->where('state', '!=', 'rejected')->whereIn('link_kind', ['item', 'void']);
            $eval = $own->isEmpty() && $s->effectiveQuantity() > 0 && $s->quinos_item_id !== null ? $expectedRouting->evaluate($s) : null;
            // Not expected: the routing at send time (as the integrity check evaluates it) has no Kitchen Display. Phase 6C.2C:
            // that evaluation decides even when today's snapshot routes the item to one (a change inside an outage).
            // A line whose routing at send time is unknown (a backfill) is not "not expected": it is outside coverage, below.
            $evaluated = $eval !== null && ! in_array('routing_basis_unavailable', $eval['reasons'] ?? [], true);
            $notExpected = $own->isEmpty() && ($evaluated ? $eval['level'] === \App\Services\Kitchen\Routing\ExpectedRouting::NONE : empty($s->kds_printer_ids));
            if ($notExpected) {
                if ($s->routing_basis === null || $s->routing_basis === 'none') {
                    $f[] = self::finding('unavailable', "{$label}: routing at send time is unavailable.", 'kitchen_item_routing_snapshots', $s->source_created_at, $s->first_seen_at, 'ROUTING_AT_SEND@1', 'routing_unavailable', $s->id);
                } elseif (in_array('backoffice_save_after_send', $eval['reasons'] ?? [], true)) {
                    // Phase 6C.2C: inside an outage, the configuration change was saved only after this send.
                    $f[] = self::finding('inferred', "{$label}: no kitchen record expected. " . implode(' ', $eval['evidence'])
                        . ' A save does not show when terminals loaded the change; only kitchen records show that.',
                        'kitchen_activity_events (Back Office saves) and configuration gaps', $s->source_created_at, $this->now, 'ROUTING_AT_SEND@3', 'not_expected', $s->id);
                } elseif (! empty($s->kds_printer_ids)) {
                    $f[] = self::finding('inferred', "{$label}: no kitchen record expected: the routing in force when it was sent had no Kitchen Display. "
                        . implode(' ', $eval['evidence'] ?? []), 'kitchen_item_routing_snapshots and configuration gaps', $s->source_created_at, $this->now, 'ROUTING_AT_SEND@3', 'not_expected', $s->id);
                }
                continue;   // not routed to a Kitchen Display: no kitchen record is expected
            }
            if ($own->isNotEmpty()) {
                $l = $own->sortBy(fn ($x) => ['confirmed' => 0, 'auto' => 1][$x->state] ?? 2)->first();
                $k = $kById->get($l->source_line_id);
                $class = $l->state === 'confirmed' ? 'inferred' : ($l->confidence === 'low' || $l->interchangeable ? 'uncertain' : 'inferred');
                $f[] = self::finding($class, sprintf('%s: kitchen display record written — kitchen line %s, pass %d, %s confidence%s%s, Δ %s s.', $label,
                    $k?->quinos_kitchen_order_line_id ?? '?', $l->pass, $l->confidence, $l->interchangeable ? ', interchangeable within its group' : '',
                    $l->state === 'confirmed' ? ', confirmed by a supervisor' : '', $l->time_delta_seconds ?? '?')
                    . (empty($s->kds_printer_ids) ? (\App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis)
                        ? ' The routing in force at the time did not include a Kitchen Display for this item.'
                        : ' Today\'s configuration does not route the item to a Kitchen Display; the routing when it was sent is unknown.') : ''),
                    'kitchen_line_links #' . $l->id, $k?->source_created_at, $k?->first_seen_at, 'MATCH_PASS' . $l->pass . '@' . $l->rule_version, 'linked', $s->id);
                continue;
            }
            if ($s->effectiveQuantity() <= 0) {
                $f[] = self::finding('confirmed', "{$label}: fully voided; no kitchen record expected after the void.", 'tbl_sales_lines #' . $s->quinos_sales_line_id, $s->source_void_at, $s->first_seen_at, null, 'voided', $s->id);
                continue;
            }
            if (! \App\Services\Kitchen\Routing\ConfigObservation::confirmed($s->routing_basis) && $s->routing_basis !== \App\Services\Kitchen\Routing\ConfigObservation::UNOBSERVED) {
                // Same rule as the integrity check: without the routing in force when the line was saved
                // (a line from before monitoring began, e.g. a backfill), a missing record cannot be assessed.
                $f[] = self::finding('outside_coverage', "{$label}: no kitchen record observed, but the line was saved "
                    . ($s->source_created_at ? 'on ' . $s->source_created_at->format('d M Y H:i') . ', ' : '')
                    . 'before monitoring recorded the routing in force at the time. Whether a kitchen record was expected cannot be assessed.',
                    'kitchen_sales_line_snapshots #' . $s->id . ' (routing basis ' . ($s->routing_basis ?? 'none') . ')', $s->source_created_at, $s->first_seen_at, 'INTEGRITY_NOT_OBSERVED@' . $rule, 'before_monitoring', $s->id);
                continue;
            }
            if ($s->first_seen_at->gt($cutoff)) {
                // Phase 6E.4B.1 (Part C): informational only. The integrity rules, their grace period and the stream-delay
                // detector are unchanged; this splits the time inside the grace period into two plain states.
                $age = (int) $s->first_seen_at->diffInSeconds(Carbon::parse($this->now), true);
                $after = min((int) ($this->cfg['integrity']['awaiting_after_seconds'] ?? 120), $grace);
                if ($age < $after) {
                    $f[] = self::finding('uncertain', "{$label}: normal processing. No kitchen record yet, " . ExceptionRecorder::duration($age)
                        . " after the portal first saw the sale; nothing is assessed during the {$grace} s grace period.", 'rule', $s->source_created_at, $this->now, 'INTEGRITY_NOT_OBSERVED@' . $rule, 'grace', $s->id);
                } else {
                    $delay = $this->activeDelay();
                    $f[] = self::finding('uncertain', "{$label}: awaiting kitchen record. None yet, " . ExceptionRecorder::duration($age)
                        . ' after the portal first saw the sale. Informational: if it is still missing at ' . $s->first_seen_at->copy()->addSeconds($grace)->format('H:i:s')
                        . ', the integrity check assesses it.' . ($delay !== null ? ' Kitchen records are arriving late for every bill right now ('
                        . ExceptionRecorder::reference($delay) . '), so it may simply be delayed.' : ''),
                        'rule', $s->source_created_at, $this->now, 'INTEGRITY_NOT_OBSERVED@' . $rule, 'awaiting', $s->id);
                }
                continue;
            }
            if (isset($moves[$s->id])) {
                // Phase 6C.2F: the integrity check found a kitchen record on another bill that may be this line, moved without a
                // transfer record. Shown as that open question (as the check reports it), never as a missing record.
                $m = $moves[$s->id];
                $d = (array) $m->details;
                $f[] = self::finding('uncertain', "{$label}: no kitchen record is linked. Kitchen line " . implode(', ', (array) ($d['kitchen_lines'] ?? []))
                    . ' on bill ' . ($d['other_bill'] ?? '?') . ' may be this line, moved without a transfer record ('
                    . \App\Services\Kitchen\Exceptions\ExceptionRecorder::reference($m) . ', ' . (\App\Services\Kitchen\Exceptions\ExceptionCatalogue::STATUSES[$m->status] ?? $m->status)
                    . ', for a supervisor to decide). If it was moved, the kitchen record exists and nothing is missing; if not, its kitchen record is missing.',
                    'kitchen_exceptions #' . $m->id, $s->source_created_at, $this->now, 'UNLOGGED_MOVE@1', 'possible_move', $s->id);
                continue;
            }
            $covered = $this->coverage->covered(KitchenSync::LINES, $s->first_seen_at->format('Y-m-d H:i:s'), $this->lastSuccess);
            $level = $eval['level'] ?? \App\Services\Kitchen\Routing\ExpectedRouting::CONFIRMED;
            $candidates = implode('; ', array_map(fn ($c) => $c['label'] . ': ' . ($c['printers'] === [] ? 'no Kitchen Display' : $this->names($c['printers'])), $eval['candidates'] ?? []));
            $f[] = $covered
                ? match ($level) {
                    \App\Services\Kitchen\Routing\ExpectedRouting::POSSIBLE => self::finding('uncertain', "{$label}: possible missing kitchen record. The routing at send time is uncertain ({$candidates}); under some of it a kitchen record was expected. Not a confirmed failure.",
                        'rule over kitchen_source_lines and configuration gaps', $s->source_created_at, $this->now, 'INTEGRITY_NOT_OBSERVED@' . $rule, 'possible_missing', $s->id),
                    \App\Services\Kitchen\Routing\ExpectedRouting::PROBABLE => self::finding('inferred', "{$label}: probable missing kitchen record (routed to " . $this->names($eval['printers']) . ' by inference: '
                        . implode(' ', $eval['evidence']) . ").", 'rule over kitchen_source_lines and kitchen-record evidence', $s->source_created_at, $this->now, 'INTEGRITY_NOT_OBSERVED@' . $rule, 'probable_missing', $s->id),
                    default => self::finding('inferred', "{$label}: expected kitchen record not observed (routed to " . $this->names($eval['printers'] ?? (array) $s->kds_printer_ids) . ", {$grace} s grace period passed inside coverage)."
                        . (count($eval['candidates'] ?? []) > 1 ? " Every candidate routing sends it to a Kitchen Display ({$candidates})." : ''),
                        'rule over kitchen_source_lines', $s->source_created_at, $this->now, 'INTEGRITY_NOT_OBSERVED@' . $rule, 'expected_missing', $s->id),
                }
                : self::finding('outside_coverage', "{$label}: no kitchen record, but kitchen records were not monitored at the time. Cannot be assessed.",
                    'kitchen_coverage_periods', $s->source_created_at, $this->now, null, 'unmonitored', $s->id);
        }
        foreach ($kitchenLines as $k) {
            if ($k->match_status === 'ambiguous') {
                $f[] = self::finding('uncertain', "Kitchen line {$k->quinos_kitchen_order_line_id} ({$k->description}): " . count((array) $k->match_candidates)
                    . ' equally good sales-line candidates (' . implode(', ', (array) $k->match_candidates) . '); not linked.', 'kitchen_source_lines #' . $k->id,
                    $k->source_created_at, $k->first_seen_at, 'MATCH_AMBIGUOUS@' . $rule, 'kitchen_ambiguous');
            } elseif ($k->match_status === 'unlinked') {
                $f[] = self::finding('uncertain', "Kitchen line {$k->quinos_kitchen_order_line_id} ({$k->description}): no matching sales line.", 'kitchen_source_lines #' . $k->id,
                    $k->source_created_at, $k->first_seen_at, 'MATCH_NONE@' . $rule, 'kitchen_unlinked');
            }
            if (in_array($k->routing_status, ['ambiguous', 'unknown', 'config_mismatch'], true)) {
                $f[] = self::finding($k->routing_status === 'ambiguous' ? 'uncertain' : 'inferred', "Kitchen line {$k->quinos_kitchen_order_line_id}: station \"{$k->station_raw}\" is {$k->routing_status}.",
                    'kitchen_source_lines #' . $k->id, $k->source_created_at, $k->first_seen_at, 'STATION_DECOMPOSE@1', 'station_text');
            }
            if ($k->presence === 'removed') {
                $f[] = self::finding('confirmed', "Kitchen line {$k->quinos_kitchen_order_line_id} was removed from Quinos " . ($k->removal_expected ? '(expected 7-day cleanup)' : '(not explained by cleanup)')
                    . '. The locally collected copy is shown.', 'kitchen_source_lines #' . $k->id, null, $k->removed_detected_at, null, 'kitchen_removed');
            }
        }
        foreach ($orders->filter(fn ($o) => $o->observed_late) as $o) {
            $f[] = self::finding('confirmed', "Kitchen order {$o->quinos_kitchen_order_id} was first observed late (by reconciliation, catch-up after a collector outage, or a history import), not in its own cycle: no live timing or workflow alert is derived from it.", 'kitchen_source_orders #' . $o->id, $o->source_created_at, $o->first_seen_at, null, 'observed_late');
        }
        $gaps = $this->gaps($span);
        if ($gaps !== []) {
            $f[] = self::finding('outside_coverage', count($gaps) . ' monitoring gap(s) overlap this bill. Records missing in those periods cannot be assessed.', 'kitchen_coverage_periods', null, $this->now, null, 'gaps');
        }
        $f[] = self::finding('unavailable', 'Paper ticket printing: Not observable. Quinos does not record kitchen ticket printing results, and a kitchen record is never proof that paper printed.',
            'not recorded by Quinos', null, $this->now, 'PAPER_NOT_OBSERVABLE@1', 'paper');
        $f[] = self::finding('unavailable', 'Lines removed on a POS terminal before saving are not in the database and cannot be seen ("Void before done" entries are shown as context).',
            'not recorded by Quinos', null, $this->now);

        return $f;
    }

    // ── J. Exceptions and incidents ──────────────────────────────────────────────────

    private function exceptions(array $billIds, Collection $lines, Collection $kitchenLines): array
    {
        $subjectIds = ExceptionSubject::query()->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('subject_type', 'bill')->whereIn('subject_id', $billIds))
            ->orWhere(fn ($w) => $w->where('subject_type', 'sales_line')->whereIn('subject_id', $lines->pluck('id')))
            ->orWhere(fn ($w) => $w->where('subject_type', 'source_line')->whereIn('subject_id', $kitchenLines->pluck('id'))))
            ->select('exception_id');
        $list = ExceptionCase::query()->where(fn ($q) => $q->whereIn('quinos_sales_id', $billIds)->orWhereIn('id', $subjectIds))
            ->with(['assignee:id,name', 'decider:id,name', 'reporter:id,name'])->withCount('notes')->orderByDesc('id')->limit(50)->get();

        return $list->map(fn (ExceptionCase $e) => ['exception' => $e, 'incident' => $e->isIncident()])->all();
    }

    // ── Coverage helpers ─────────────────────────────────────────────────────────────

    private function span(Collection $bills, Collection $lines, Collection $orders): array
    {
        $times = collect()->merge($bills->pluck('source_opened_at'))->merge($bills->pluck('first_seen_at'))->merge($lines->pluck('source_created_at'))
            ->merge($lines->pluck('first_seen_at'))->merge($orders->pluck('source_created_at'))->merge($bills->pluck('closed_seen_at'))->filter()
            ->map(fn ($t) => $t->format('Y-m-d H:i:s'));

        return ['from' => $times->min(), 'to' => $times->max()];
    }

    private function coverageFor(array $span): array
    {
        if ($span['from'] === null) {
            return ['state' => 'outside', 'label' => 'Outside coverage'];
        }
        $start = $this->coverage->covered(KitchenSync::LINES, $span['from'], $this->lastSuccess);
        $end = $this->coverage->covered(KitchenSync::LINES, $span['to'], $this->lastSuccess);
        $gaps = $this->gaps($span);

        return match (true) {
            $start && $end && $gaps === [] => ['state' => 'covered', 'label' => 'Inside monitoring coverage'],
            ! $start && ! $end && $gaps === [] => ['state' => 'outside', 'label' => 'Outside coverage'],
            default => ['state' => 'partial', 'label' => 'Partly outside coverage'],
        };
    }

    /**
     * Phase 6E.4B (Part D/E): the item lines of these bills that the integrity check holds while kitchen records arrive
     * late, read from the open system finding (it names each waiting line).
     *
     * @param list<int> $bills
     * @return array{items: list<array<string, mixed>>, delay: int, exception: ?int}
     */
    private function pendingVerification(array $bills): array
    {
        $none = ['items' => [], 'delay' => 0, 'exception' => null];
        $e = $this->activeDelay();
        if ($e === null) {
            return $none;
        }
        $x = (array) $e->details;
        $items = array_values(array_filter((array) ($x['waiting'] ?? []), fn ($w) => in_array((int) ($w['bill'] ?? 0), $bills, true)));

        return $items === [] ? $none : ['items' => $items, 'delay' => (int) ($x['delay']['seconds'] ?? 0), 'exception' => (int) $e->id];
    }

    /** The open shared-delay finding (kitchen records arriving late for every bill), read once per page. */
    private function activeDelay(): ?ExceptionCase
    {
        if ($this->delay === false) {
            $this->delay = ExceptionCase::query()->where('code', 'COL_KITCHEN_STREAM_DELAYED')->whereIn('status', ExceptionCatalogue::ACTIVE)
                ->whereNull('condition_cleared_at')->orderByDesc('id')->first();
        }

        return $this->delay;
    }

    private function gaps(array $span): array
    {
        if ($span['from'] === null) {
            return [];
        }

        return array_values(array_filter($this->coverage->gaps(KitchenSync::LINES, $span['from']),
            fn ($g) => $g['from'] <= $span['to'] && $g['to'] >= $span['from']));
    }

    // ── Formatting helpers ───────────────────────────────────────────────────────────

    private function names(array $ids): string
    {
        if ($ids === []) {
            return '—';
        }

        return implode(', ', array_map(fn ($id) => trim((string) ($this->printers[(int) $id]->name ?? ('printer ' . $id))), $ids));
    }

    private function identityEv(BillSnapshot $b): array
    {
        return self::ev('confirmed', 'tbl_sales #' . $b->quinos_sales_id, $b->source_opened_at, $b->first_seen_at, null, ['bill', $b->id]);
    }

    /** @param array{0: string, 1: int}|null $raw */
    public static function ev(string $class, string $source, mixed $sourceAt, mixed $observedAt, ?string $note = null, ?array $raw = null, ?string $rule = null): array
    {
        return ['class' => $class, 'source' => $source, 'source_at' => self::time($sourceAt), 'observed_at' => self::time($observedAt),
            'note' => $note, 'raw' => $raw, 'rule' => $rule];
    }

    /**
     * Phase 6E.2: 'kind' names the branch that produced the finding and 'line_id' the sales-line snapshot it is about,
     * so the summary can count findings without parsing their text. Neither changes what a finding says.
     */
    private static function finding(string $class, string $summary, string $source, mixed $sourceAt, mixed $observedAt, ?string $rule = null,
        string $kind = 'context', ?int $line = null): array
    {
        return ['summary' => $summary, 'kind' => $kind, 'line_id' => $line] + self::ev($class, $source, $sourceAt, $observedAt, null, null, $rule);
    }

    private static function time(mixed $t): ?string
    {
        if ($t === null) {
            return null;
        }

        return $t instanceof \DateTimeInterface ? $t->format('Y-m-d H:i:s') : (string) $t;
    }

    /** " (order no. 12, station "Grill")" from the non-empty parts, or "" when there are none. */
    private static function details(array $parts): string
    {
        $parts = array_filter($parts, fn ($v) => $v !== null && $v !== '');

        return $parts === [] ? '' : ' (' . implode(', ', array_map(fn ($k, $v) => $k . $v, array_keys($parts), $parts)) . ')';
    }

    public static function qty(mixed $q): string
    {
        $f = (float) $q;

        return abs($f - round($f)) < 1e-9 ? (string) (int) round($f) : rtrim(rtrim(number_format($f, 3, '.', ''), '0'), '.');
    }

    public static function statusLabel(string $status): string
    {
        return ExceptionCatalogue::STATUSES[$status] ?? $status;
    }
}
