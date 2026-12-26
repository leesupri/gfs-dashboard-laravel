<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\StaffAuditLog;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Investigation\OrderSearch;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Order Investigation (exception-management.md, 3). Every search and every detail page reads the
 * application database only. The live Quinos lookup is disabled in Phase 1A.
 */
class InvestigationController extends KitchenController
{
    /** Raw snapshot types: key => [model, label]. Only local snapshot tables, never Quinos. */
    public const RAW = [
        'bill' => [BillSnapshot::class, 'kitchen_bill_snapshots'],
        'sales_line' => [SalesLineSnapshot::class, 'kitchen_sales_line_snapshots'],
        'source_order' => [SourceOrder::class, 'kitchen_source_orders'],
        'source_line' => [SourceLine::class, 'kitchen_source_lines'],
        'activity' => [ActivityEvent::class, 'kitchen_activity_events'],
        'relation' => [BillRelation::class, 'kitchen_bill_relations'],
        'routing' => [ItemRoutingSnapshot::class, 'kitchen_item_routing_snapshots'],
        'link' => [LineLink::class, 'kitchen_line_links'],
    ];

    public function index(Request $request, OrderSearch $search)
    {
        $staff = $this->need(self::PERM_INVESTIGATE);
        if ($view = $this->notReady('Order Investigation')) {
            return $view;
        }
        $f = $request->validate([
            'ref_type' => ['nullable', Rule::in(array_keys(OrderSearch::REF_TYPES))], 'ref' => ['nullable', 'string', 'max:40'],
            'table' => ['nullable', 'string', 'max:60'], 'item' => ['nullable', 'string', 'max:120'],
            'terminal' => ['nullable', 'string', 'max:120'], 'employee' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $f += array_fill_keys(['ref_type', 'ref', 'table', 'item', 'terminal', 'employee', 'from', 'to'], null);
        // Phase 6D reliability (P8): the sender name Quinos records is employee data. Searching by it needs the raw evidence
        // permission; everyone may search by the Quinos employee id.
        $nameSearch = $staff->hasAccess(self::PERM_RAW);
        if (! $nameSearch && trim((string) $f['employee']) !== '' && ! ctype_digit(trim((string) $f['employee']))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['employee' => 'Search by the Quinos employee id. Searching by sender name needs the raw evidence permission.']);
        }
        $searched = $request->hasAny(['ref', 'table', 'item', 'terminal', 'employee', 'from', 'to']);
        $result = $searched ? $search->search($f, max(1, (int) $request->query('page', 1))) : null;
        $terminals = SalesLineSnapshot::query()->whereNotNull('terminal')->where('source_created_at', '>=', now()->subDays(30)->format('Y-m-d H:i:s'))
            ->distinct()->orderBy('terminal')->limit(40)->pluck('terminal');

        return view('kitchen.investigation.index', ['f' => $f, 'result' => $result, 'terminals' => $terminals, 'nameSearch' => $nameSearch]);
    }

    /**
     * Phase 6E.2 (Part E): Find bill. One exact match opens the bill; several (or one number read several ways) are
     * listed to choose from; none gives the same message whether the record is unknown or not visible to this user.
     */
    public function find(Request $request, OrderSearch $search)
    {
        $staff = $this->need(self::PERM_INVESTIGATE);
        if ($view = $this->notReady('Order Investigation')) {
            return $view;
        }
        $data = $request->validate(['bill' => ['required', 'string', 'max:40']], ['bill.required' => 'Enter a bill, invoice or order number, or an exception reference.']);
        $ref = trim((string) $data['bill']);
        $found = $search->find($ref, $staff->hasAccess(self::PERM_VIEW));
        if ($found === null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['bill' => 'Enter a number (bill, invoice or order) or an exception reference such as KEX-000123.']);
        }
        if (count($found['candidates']) === 1 && ! $found['truncated']) {
            return redirect()->route('kitchen.investigation.show', $found['candidates'][0]['sales_id']);
        }
        $via = array_column($found['candidates'], 'via', 'sales_id');

        return view('kitchen.investigation.find', ['q' => $ref, 'truncated' => $found['truncated'], 'via' => $via,
            'rows' => $search->describe(array_keys($via))]);
    }

    public function show(Request $request, int $salesId, OrderInvestigation $investigation)
    {
        $staff = $this->need(self::PERM_INVESTIGATE);
        if ($view = $this->notReady('Order Investigation')) {
            return $view;
        }
        $data = $investigation->build($salesId, max(1, (int) $request->query('tl', 1)));
        $recovery = $data !== null ? $this->recovery($data['bill_ids'] ?? [$salesId]) : null;
        // Phase 6E.4B.1: staff observations about these bills; a new one is attached to the bill being investigated
        $staffObs = $data !== null ? app(\App\Services\Kitchen\Exceptions\StaffObservations::class)->panel($staff,
            array_map('intval', $data['bill_ids'] ?? [$salesId]), $salesId, null, 'investigation') : null;

        return view('kitchen.investigation.show', ['salesId' => $salesId, 'd' => $data,
            'recovery' => $recovery,
            // Phase 6E.2 (RM-07): the summary above the sections, from the data the sections show
            'summary' => $data !== null ? app(\App\Services\Kitchen\Investigation\InvestigationSummary::class)->build($data, $recovery,
                ($staffObs['ready'] ?? false) ? $staffObs : null) : null,
            'can' => ['raw' => $staff->hasAccess(self::PERM_RAW), 'exceptions' => $staff->hasAccess(self::PERM_VIEW),
                'report' => $staff->hasAccess(self::PERM_REPORT),
                // Phase 6C.4: the per-bill workbook (the Order Journey export) needs Kitchen Analytics, its details and the export permission.
                'export' => $staff->hasAccess(\App\Services\Kitchen\Analytics\AnalyticsAccess::PERM_VIEW) && $staff->hasAccess(\App\Services\Kitchen\Reports\KitchenReports::PERM_EXPORT)
                    && $staff->hasAccess(\App\Services\Kitchen\Reports\KitchenReports::PERM_DETAILS),
                'recovery' => $staff->hasAccess(\App\Services\Kitchen\Recovery\RecoveryService::PERM_VIEW)],
            'liveLookup' => (bool) config('kitchen.investigation.live_lookup_enabled'),
            'staffObs' => $staffObs]);
    }

    /** Phase 6E.4B.1 (Part B): record a staff observation about this bill. Never resolves or changes anything else. */
    public function observe(Request $request, int $salesId, \App\Services\Kitchen\Exceptions\StaffObservations $observations)
    {
        $staff = $this->need(self::PERM_INVESTIGATE);
        abort_unless(\App\Services\Kitchen\Exceptions\StaffObservations::canRecord($staff, null), 403);
        $data = ExceptionController::observationInput($request);
        $r = $observations->record($staff, $salesId, $data, $data['request_id'], 'investigation', null, \Illuminate\Support\Carbon::now()->format('Y-m-d H:i:s'));

        return redirect()->to(route('kitchen.investigation.show', $salesId) . '#staff-observations')
            ->with('success', $r['created'] ? 'Staff observation recorded. It is a statement and changes nothing else.' : 'This observation was already recorded; nothing new was stored.');
    }

    /**
     * Phase 5: recovery for these bills, kept separate from acknowledgement, preparation and printing:
     * every send and station (with a link to start a recovery), and every attempt with its status.
     *
     * @param list<int> $billIds
     * @return array{sends: list<array<string, mixed>>, attempts: \Illuminate\Support\Collection}|null
     */
    private function recovery(array $billIds): ?array
    {
        if (! \App\Services\Kitchen\Recovery\RecoveryService::tablesReady()) {
            return null;
        }
        $orders = SourceOrder::query()->whereIn('quinos_sales_id_at_send', $billIds)->orderBy('source_created_at')->orderBy('id')->get();
        $pairs = \App\Models\Kitchen\WorkItem::query()->whereIn('source_order_id', $orders->pluck('id'))->select('source_order_id', 'station_key')->distinct()->get();
        $stations = \App\Models\Kitchen\Station::query()->pluck('code', 'id');
        $cases = \App\Models\Kitchen\RecoveryCase::query()->whereIn('source_order_id', $orders->pluck('id'))->get();
        $attempts = \App\Models\Kitchen\RecoveryAttempt::query()->whereIn('case_id', $cases->pluck('id'))->with('requester', 'authoriser')->orderBy('id')->get();
        $sends = [];
        foreach ($pairs as $p) {
            $o = $orders->firstWhere('id', $p->source_order_id);
            $sends[] = ['order' => $o, 'station_key' => (int) $p->station_key, 'station' => $p->station_key ? ($stations[$p->station_key] ?? '#' . $p->station_key) : 'Unassigned',
                'case' => $cases->first(fn ($c) => (int) $c->source_order_id === (int) $p->source_order_id && (int) $c->station_key === (int) $p->station_key)];
        }

        return ['sends' => $sends, 'attempts' => $attempts, 'cases' => $cases->keyBy('id')];
    }

    /** Raw snapshot evidence: protected by its own permission and audited. */
    public function raw(string $type, int $id)
    {
        $staff = $this->need(self::PERM_RAW);
        abort_unless(isset(self::RAW[$type]), 404);
        [$model, $table] = self::RAW[$type];
        $row = $model::query()->findOrFail($id);
        $history = match ($type) {
            'bill' => BillHistory::query()->where('bill_snapshot_id', $row->id)->orderBy('id')->limit(200)->get(),
            'sales_line' => SalesLineHistory::query()->where('sales_line_snapshot_id', $row->id)->orderBy('id')->limit(200)->get(),
            default => collect(),
        };
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_investigation.raw',
            'description' => "Viewed raw snapshot {$table} #{$row->id}"]);

        return view('kitchen.investigation.raw', ['type' => $type, 'table' => $table, 'row' => $row->getAttributes(), 'history' => $history]);
    }
}
