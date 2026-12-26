<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ExceptionObservation;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\MatchGroup;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\IncidentService;
use App\Services\Kitchen\Exceptions\StaleExceptionVersion;
use App\Services\Kitchen\Routing\StationMap;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Exception Management Centre (exception-management.md, 7). Application database only.
 * Staff actions go through ExceptionWorkflow (optimistic version, append-only history, audit).
 */
class ExceptionController extends KitchenController
{
    public const QUEUES = ['active' => 'Active', 'open' => 'Open', 'mine' => 'Mine', 'investigating' => 'Investigating', 'confirmed' => 'Confirmed',
        'recurred' => 'Recurred', 'auto_cleared' => 'Auto-cleared', 'closed' => 'Closed', 'all' => 'All'];

    public function index(Request $request)
    {
        $staff = $this->need(self::PERM_VIEW);
        if ($view = $this->notReady('Exception Centre')) {
            return $view;
        }
        $f = $request->validate([
            'queue' => ['nullable', Rule::in(array_keys(self::QUEUES))],
            'severity' => ['nullable', Rule::in(array_keys(ExceptionCatalogue::SEVERITIES))],
            'code' => ['nullable', Rule::in(ExceptionCatalogue::filterCodes())],
            'origin' => ['nullable', Rule::in(array_keys(ExceptionCatalogue::ORIGINS))],
            'station' => ['nullable', 'string', 'max:120'],
            'terminal' => ['nullable', 'string', 'max:120'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'parent' => ['nullable', 'integer'],
            'grouped' => ['nullable', 'in:1'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $f += array_fill_keys(['queue', 'severity', 'code', 'origin', 'station', 'terminal', 'from', 'to', 'parent', 'grouped', 'q'], null);
        $f['queue'] ??= 'active';
        if ($f['from'] && $f['to'] && Carbon::parse($f['from'])->diffInDays(Carbon::parse($f['to']), true) > 366) {
            throw ValidationException::withMessages(['from' => 'The date range is limited to one year.']);
        }

        $base = ExceptionCase::query()->whereNull('merged_into_id');
        $this->filters($base, $f);
        $counts = [];
        foreach (array_keys(self::QUEUES) as $queue) {
            $counts[$queue] = $this->queue((clone $base), $queue, $staff)->when(! $f['grouped'] && ! $f['parent'], fn ($q) => $q->whereNull('parent_exception_id'))->count();
        }
        $list = $this->queue((clone $base), $f['queue'], $staff)
            ->when($f['parent'], fn ($q) => $q->where('parent_exception_id', (int) $f['parent']))
            ->when(! $f['grouped'] && ! $f['parent'], fn ($q) => $q->whereNull('parent_exception_id'))
            ->with(['assignee:id,name', 'parent:id,reference,title'])->withCount('children')
            ->orderByRaw("CASE severity WHEN 'error' THEN 0 WHEN 'warning' THEN 1 WHEN 'review' THEN 2 ELSE 3 END")
            ->orderByDesc('last_observed_at')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        return view('kitchen.exceptions.index', ['list' => $list, 'f' => $f, 'counts' => $counts,
            'parentCase' => $f['parent'] ? ExceptionCase::query()->find((int) $f['parent']) : null,
            'directPayment' => $this->directPaymentRows($list->getCollection())]);
    }

    /**
     * Phase 6E.2 (Part D): the accepted direct-payment annotation for the rows on this page, in one pass. A bill incident
     * is annotated when its grouped findings match. An annotation only: nothing is filtered, counted differently or closed.
     *
     * @param \Illuminate\Support\Collection<int, ExceptionCase> $rows
     * @return array<int, array{findings: int, of: int}> row id => matching findings
     */
    private function directPaymentRows(\Illuminate\Support\Collection $rows): array
    {
        $incidents = $rows->where('code', 'BILL_INCIDENT')->pluck('id');
        $children = $incidents->isEmpty() ? collect() : ExceptionCase::query()->whereIn('parent_exception_id', $incidents)->whereNull('merged_into_id')
            ->whereIn('code', \App\Services\Kitchen\Exceptions\DirectPaymentPattern::CODES)->get(['id', 'code', 'quinos_sales_id', 'details', 'parent_exception_id']);
        $hits = app(\App\Services\Kitchen\Exceptions\DirectPaymentPattern::class)
            ->assess($rows->whereIn('code', \App\Services\Kitchen\Exceptions\DirectPaymentPattern::CODES)->concat($children));
        if ($hits === []) {
            return [];
        }
        $out = [];
        foreach ($rows as $e) {
            if (isset($hits[$e->id])) {
                $out[$e->id] = ['findings' => 1, 'of' => 1];
            }
        }
        foreach ($children->groupBy('parent_exception_id') as $parent => $kids) {
            $n = $kids->filter(fn ($k) => isset($hits[$k->id]))->count();
            if ($n > 0) {
                $out[(int) $parent] = ['findings' => $n, 'of' => (int) ($rows->firstWhere('id', (int) $parent)?->children_count ?? $kids->count())];
            }
        }

        return $out;
    }

    private function filters($q, array $f): void
    {
        $q->when($f['severity'], fn ($w) => $w->where('severity', $f['severity']))
            ->when($f['code'], fn ($w) => $w->where('code', $f['code']))
            ->when($f['origin'], fn ($w) => $w->where('origin', $f['origin']))
            ->when($f['station'], fn ($w) => $w->where('station', 'like', '%' . self::escape($f['station']) . '%'))
            ->when($f['terminal'], fn ($w) => $w->where('terminal', $f['terminal']))
            ->when($f['from'], fn ($w) => $w->where('subject_at', '>=', Carbon::parse($f['from'])->startOfDay()->format('Y-m-d H:i:s')))
            ->when($f['to'], fn ($w) => $w->where('subject_at', '<=', Carbon::parse($f['to'])->endOfDay()->format('Y-m-d H:i:s')))
            ->when($f['q'], function ($w) use ($f) {
                $term = trim($f['q']);
                $id = (int) preg_replace('/^K(EX|IN)-0*/i', '', $term);
                $w->where(fn ($x) => $x->where('title', 'like', '%' . self::escape($term) . '%')
                    ->when(ctype_digit((string) preg_replace('/^K(EX|IN)-0*/i', '', $term)) && $id > 0,
                        fn ($y) => $y->orWhere('id', $id)->orWhere('quinos_sales_id', (int) $term)));
            });
    }

    private function queue($q, string $queue, StaffUser $staff)
    {
        return match ($queue) {
            'active' => $q->whereIn('status', ExceptionCatalogue::ACTIVE),
            'mine' => $q->where('assigned_to', $staff->id)->whereIn('status', ExceptionCatalogue::ACTIVE),
            'recurred' => $q->whereNotNull('recurred_at')->where('recurrence_reviewed', false),
            'closed' => $q->whereIn('status', ['resolved', 'rejected']),
            'all' => $q,
            default => $q->where('status', $queue),
        };
    }

    /**
     * Phase 6D reliability: is this finding (or, for a bill incident, every finding it groups) consistent with the accepted
     * direct-payment practice? An annotation only: the status, code and evidence are unchanged.
     *
     * @return array{label: string, summary: string, findings: int, of: int}|null
     */
    private function directPayment(ExceptionCase $ex): ?array
    {
        $pattern = app(\App\Services\Kitchen\Exceptions\DirectPaymentPattern::class);
        $cases = $ex->code === 'BILL_INCIDENT' ? $ex->children()->whereNull('merged_into_id')->get(['id', 'code', 'quinos_sales_id', 'details']) : collect([$ex]);
        $hits = $pattern->assess($cases);
        if ($hits === []) {
            return null;
        }
        $first = reset($hits);

        return ['label' => \App\Services\Kitchen\Exceptions\DirectPaymentPattern::LABEL, 'summary' => $first['summary'],
            'findings' => count($hits), 'of' => $cases->count()];
    }

    public function show(Request $request, int $exception)
    {
        $staff = $this->need(self::PERM_VIEW, self::PERM_REPORT);
        if ($view = $this->notReady('Exception')) {
            return $view;
        }
        $ex = ExceptionCase::query()->with(['assignee:id,name', 'decider:id,name', 'reporter:id,name', 'parent:id,reference,title,status'])->findOrFail($exception);
        // A reporter without Exception Centre access may open only the incidents they reported.
        abort_unless($staff->hasAccess(self::PERM_VIEW) || ($ex->isIncident() && (int) $ex->reported_by === (int) $staff->id), 403);
        if ($ex->merged_into_id) {
            return redirect()->route('kitchen.exceptions.show', $ex->merged_into_id);
        }

        $findings = ExceptionFinding::query()->where('exception_id', $ex->id)->orderBy('id')->get();
        $subjects = $ex->subjects()->orderBy('id')->limit(200)->get();

        return view('kitchen.exceptions.show', [
            'ex' => $ex,
            'statements' => $findings->where('source_kind', 'staff_statement')->values(),
            'findings' => $findings->where('source_kind', '!=', 'staff_statement')->whereNull('superseded_by_id')->values(),
            'superseded' => $findings->where('source_kind', '!=', 'staff_statement')->whereNotNull('superseded_by_id')->count(),
            'subjects' => $this->describeSubjects($subjects),
            'subjectCount' => $ex->subjects()->count(),
            'notes' => $ex->notes()->with('author:id,name')->orderBy('id')->get(),
            // Phase 6E.4B.1: a station-restricted reader (an incident's reporter) does not see staff-observation history lines;
            // the observations they may read are listed under Staff observations.
            'events' => ExceptionEvent::query()->where('exception_id', $ex->id)
                ->when(\App\Services\Kitchen\Exceptions\StaffObservations::stationScope($staff) !== null, fn ($q) => $q->where('event', '!=', 'staff_observation'))
                ->with('actor:id,name')->orderByDesc('id')->paginate(30, ['*'], 'events')->withQueryString(),
            'observations' => ExceptionObservation::query()->where('exception_id', $ex->id)->orderByDesc('id')->limit(10)->get(),
            'children' => $ex->children()->with('assignee:id,name')->orderByDesc('last_observed_at')->paginate(20, ['*'], 'children')->withQueryString(),
            // Phase 6E.4B.1 final acceptance: an incident's reporter without Exception Centre access sees only their own
            // incidents here, never another person's report or a system finding they cannot open.
            'related' => $staff->hasAccess(self::PERM_VIEW) ? $this->related($ex)
                : $this->related($ex)->filter(fn ($r) => $r->isIncident() && (int) $r->reported_by === (int) $staff->id)->values(),
            'suggestions' => $ex->isIncident() ? $ex->suggestions()->with('decider:id,name')->orderBy('id')->get() : collect(),
            'linkChoices' => $ex->code === 'TXN_LINK_LOW_CONFIDENCE' ? $this->linkChoices($subjects) : [],
            'staffOptions' => StaffUser::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'can' => ['work' => $staff->hasAccess(self::PERM_WORK), 'decide' => $staff->hasAccess(self::PERM_DECIDE),
                'investigate' => $staff->hasAccess(self::PERM_INVESTIGATE), 'raw' => $staff->hasAccess(self::PERM_RAW),
                'stations' => $staff->hasAccess(self::PERM_STATIONS) || $staff->hasAccess(self::PERM_STATIONS_MANAGE)],
            'steps' => ExceptionCatalogue::steps((string) $ex->code),
            'recovery' => $this->recovery($ex, $subjects, $staff),
            'directPayment' => $this->directPayment($ex),
            // Phase 6E.4B.1: staff observations about the bill, and the four facts of the investigation
            'staffObs' => $staffObs = app(\App\Services\Kitchen\Exceptions\StaffObservations::class)->panel($staff,
                $ex->quinos_sales_id ? [(int) $ex->quinos_sales_id] : [], $ex->quinos_sales_id ? (int) $ex->quinos_sales_id : null, $ex,
                $ex->isIncident() ? 'incident' : 'exception'),
            'outcomeFacts' => app(\App\Services\Kitchen\Exceptions\InvestigationOutcome::class)->facts($ex,
                $findings->where('source_kind', '!=', 'staff_statement')->whereNull('superseded_by_id')->values(),
                $staffObs['outcome'] ?? \App\Services\Kitchen\Exceptions\StaffObservations::outcome(collect(), [])),
        ]);
    }

    /** Phase 6E.4B.1 (Part B): record a staff observation about this exception's bill. Never changes the exception. */
    public function observe(Request $request, int $exception, \App\Services\Kitchen\Exceptions\StaffObservations $observations)
    {
        $staff = $this->staff();
        $ex = ExceptionCase::query()->findOrFail($exception);
        abort_unless(\App\Services\Kitchen\Exceptions\StaffObservations::canRecord($staff, $ex), 403);
        $data = self::observationInput($request);
        abort_if($ex->quinos_sales_id === null, 422, 'This exception names no bill.');
        $r = $observations->record($staff, (int) $ex->quinos_sales_id, $data, $data['request_id'], $ex->isIncident() ? 'incident' : 'exception', $ex,
            Carbon::now()->format('Y-m-d H:i:s'));

        return redirect()->to(route('kitchen.exceptions.show', $ex->id) . '#staff-observations')
            ->with('success', $r['created'] ? 'Staff observation recorded. It is a statement and changes nothing else.' : 'This observation was already recorded; nothing new was stored.');
    }

    /** @return array{kind: string, source_order_id: ?int, station_id: ?int, sales_line_snapshot_id: ?int, note: ?string, request_id: string} */
    public static function observationInput(Request $request): array
    {
        return $request->validate([
            'kind' => ['required', Rule::in(array_keys(\App\Services\Kitchen\Exceptions\StaffObservations::KINDS))],
            'source_order_id' => ['nullable', 'integer'], 'station_id' => ['nullable', 'integer'], 'sales_line_snapshot_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:' . \App\Services\Kitchen\Exceptions\StaffObservations::NOTE_MAX],
            'request_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{8,64}$/'],
        ], ['kind.required' => 'Choose what staff reported.']) + ['source_order_id' => null, 'station_id' => null, 'sales_line_snapshot_id' => null, 'note' => null];
    }

    /**
     * Phase 5: recovery attempts linked to this exception or incident, and the sends it concerns (to start a
     * recovery with the exception pre-linked). A recovery never resolves the exception by itself.
     */
    private function recovery(ExceptionCase $ex, $subjects, StaffUser $staff): ?array
    {
        if (! \App\Services\Kitchen\Recovery\RecoveryService::tablesReady() || ! $staff->hasAccess(\App\Services\Kitchen\Recovery\RecoveryService::PERM_VIEW)) {
            return null;
        }
        $lineIds = $subjects->where('subject_type', 'source_line')->pluck('subject_id');
        $orderIds = \App\Models\Kitchen\SourceLine::query()->whereIn('id', $lineIds)->pluck('source_order_id')
            ->merge($ex->quinos_sales_id ? \App\Models\Kitchen\SourceOrder::query()->where('quinos_sales_id_at_send', $ex->quinos_sales_id)->pluck('id') : [])
            ->filter()->unique()->take(20);
        $orders = \App\Models\Kitchen\SourceOrder::query()->whereIn('id', $orderIds)->get()->keyBy('id');
        $stations = \App\Models\Kitchen\Station::query()->pluck('code', 'id');
        $sends = \App\Models\Kitchen\WorkItem::query()->whereIn('source_order_id', $orderIds)->where('station_key', '>', 0)->select('source_order_id', 'station_key')->distinct()->get()
            ->map(fn ($w) => ['order' => $orders->get($w->source_order_id), 'station_key' => (int) $w->station_key, 'station' => $stations[$w->station_key] ?? '#' . $w->station_key])
            ->filter(fn ($s) => $s['order'] !== null)->values();

        return ['attempts' => \App\Models\Kitchen\RecoveryAttempt::query()->where('exception_id', $ex->id)->with('recoveryCase.station')->orderBy('id')->get(), 'sends' => $sends];
    }

    public function status(Request $request, int $exception, ExceptionWorkflow $workflow)
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'status' => ['required', Rule::in(array_keys(ExceptionCatalogue::TRANSITIONS))],
            'reason' => ['nullable', 'string', 'max:2000'], 'resolution_code' => ['nullable', Rule::in(array_keys(ExceptionCatalogue::RESOLUTION_REASONS))],
            'reports_seen' => ['nullable', 'integer', 'min:0']]);

        return $this->act($exception, fn () => $workflow->transition($exception, (int) $data['version'], $data['status'], $this->staff(),
            $data['reason'] ?? null, $data['resolution_code'] ?? null, isset($data['reports_seen']) ? (int) $data['reports_seen'] : null), 'Status updated.');
    }

    public function assign(Request $request, int $exception, ExceptionWorkflow $workflow)
    {
        $data = $request->validate(['version' => ['required', 'integer'],
            'assigned_to' => ['nullable', 'integer', Rule::exists('staff_users', 'id')->where('is_active', true)]]);

        return $this->act($exception, fn () => $workflow->assign($exception, (int) $data['version'], isset($data['assigned_to']) ? (int) $data['assigned_to'] : null, $this->staff()),
            'Assignment updated.');
    }

    public function take(Request $request, int $exception, ExceptionWorkflow $workflow)
    {
        $data = $request->validate(['version' => ['required', 'integer']]);

        return $this->act($exception, fn () => $workflow->take($exception, (int) $data['version'], $this->staff()), 'You are now investigating this exception.');
    }

    public function recurrence(Request $request, int $exception, ExceptionWorkflow $workflow)
    {
        $data = $request->validate(['version' => ['required', 'integer']]);

        return $this->act($exception, fn () => $workflow->reviewRecurrence($exception, (int) $data['version'], $this->staff()), 'Recurrence reviewed.');
    }

    public function note(Request $request, int $exception, ExceptionWorkflow $workflow)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'corrects_note_id' => ['nullable', 'integer']]);

        return $this->act($exception, fn () => $workflow->note($exception, $data['body'], $this->staff(),
            isset($data['corrects_note_id']) ? (int) $data['corrects_note_id'] : null), 'Note added.');
    }

    public function link(Request $request, int $exception, ExceptionWorkflow $workflow)
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'source_line_id' => ['required', 'integer'],
            'sales_line_snapshot_id' => ['required', 'integer'], 'decision' => ['required', Rule::in(['confirmed', 'rejected'])],
            'reason' => ['nullable', 'string', 'max:500']]);

        return $this->act($exception, fn () => $workflow->decideLink($exception, (int) $data['version'], (int) $data['source_line_id'],
            (int) $data['sales_line_snapshot_id'], $data['decision'], $this->staff(), $data['reason'] ?? null), 'Match decision saved. The bill was matched again from the local snapshots.');
    }

    public function suggestion(Request $request, int $exception, int $suggestion, IncidentService $incidents)
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['accept', 'reject'])]]);

        return $this->act($exception, fn () => $incidents->decide($exception, $suggestion, $data['decision'] === 'accept', $this->staff()),
            $data['decision'] === 'accept' ? 'Record linked to this report.' : 'Suggestion rejected.');
    }

    private function act(int $exception, callable $action, string $ok)
    {
        try {
            $action();
        } catch (StaleExceptionVersion $e) {
            return redirect()->route('kitchen.exceptions.show', $exception)->with('kitchen_conflict', $e->getMessage());
        }

        return redirect()->route('kitchen.exceptions.show', $exception)->with('success', $ok);
    }

    // ── Display helpers ──────────────────────────────────────────────────────────────

    /** @return list<array{type: string, id: int, role: string, linked_by: string, label: string, bill: ?int, raw: ?array}> */
    private function describeSubjects($subjects): array
    {
        $sales = SalesLineSnapshot::query()->whereIn('id', $subjects->where('subject_type', 'sales_line')->pluck('subject_id'))->get()->keyBy('id');
        $kitchen = SourceLine::query()->with('order:id,quinos_sales_id_at_send,quinos_kitchen_order_id')
            ->whereIn('id', $subjects->where('subject_type', 'source_line')->pluck('subject_id'))->get()->keyBy('id');
        $groups = MatchGroup::query()->whereIn('id', $subjects->where('subject_type', 'match_group')->pluck('subject_id'))->get()->keyBy('id');
        $bills = BillSnapshot::query()->whereIn('quinos_sales_id', $subjects->where('subject_type', 'bill')->pluck('subject_id'))->get()->keyBy('quinos_sales_id');
        $exceptions = ExceptionCase::query()->whereIn('id', $subjects->where('subject_type', 'exception')->pluck('subject_id'))->get()->keyBy('id');
        $periods = CoveragePeriod::query()->whereIn('id', $subjects->where('subject_type', 'coverage')->pluck('subject_id'))->get()->keyBy('id');
        // Phase 2 subjects: configuration entities from the local snapshots and the portal station table.
        $printers = PrinterSnapshot::query()->whereIn('quinos_printer_id', $subjects->where('subject_type', 'printer')->pluck('subject_id'))
            ->whereNull('observed_to')->get()->keyBy('quinos_printer_id');
        $items = ItemRoutingSnapshot::query()->whereIn('quinos_item_id', $subjects->where('subject_type', 'item')->pluck('subject_id'))
            ->whereNull('observed_to')->get(['quinos_item_id', 'name'])->keyBy('quinos_item_id');
        $stations = StationMap::tablesReady()
            ? Station::query()->whereIn('id', $subjects->where('subject_type', 'station')->pluck('subject_id'))->get()->keyBy('id') : collect();

        return $subjects->map(function ($s) use ($sales, $kitchen, $groups, $bills, $exceptions, $periods, $printers, $items, $stations) {
            $id = (int) $s->subject_id;
            [$label, $bill, $raw] = match ($s->subject_type) {
                'sales_line' => ($l = $sales->get($id)) ? [sprintf('Sales line %d: %s × %s', $l->quinos_sales_line_id, self::qty($l->quantity), $l->description), (int) $l->quinos_sales_id, ['sales_line', $l->id]] : ["Sales line snapshot #{$id}", null, null],
                'source_line' => ($k = $kitchen->get($id)) ? [sprintf('Kitchen line %d: %s × %s ("%s")', $k->quinos_kitchen_order_line_id, self::qty($k->quantity_sent), $k->description, $k->station_raw), $k->order ? (int) $k->order->quinos_sales_id_at_send : null, ['source_line', $k->id]] : ["Kitchen line snapshot #{$id}", null, null],
                'match_group' => ($g = $groups->get($id)) ? [sprintf('Item group "%s" on bill %d: %d sales / %d kitchen lines', substr((string) $g->group_key, (int) strpos((string) $g->group_key, '|') + 1), $g->quinos_sales_id, $g->sales_line_count, $g->kitchen_line_count), (int) $g->quinos_sales_id, null] : ["Match group #{$id}", null, null],
                'bill' => [($b = $bills->get($id)) ? sprintf('Bill %d (table %s)', $id, $b->table_name ?? '—') : "Bill {$id} (not observed)", $id, $b ? ['bill', $b->id] : null],
                'item' => [($it = $items->get($id)) ? "Item {$id}: {$it->name}" : "Quinos item {$id}", null, null],
                'printer' => [($pr = $printers->get($id)) ? sprintf('Printer %d "%s"', $id, $pr->name) : "Quinos printer {$id} (not in the current configuration)", null, null],
                'station' => [($st = $stations->get($id)) ? "Station {$st->code}: {$st->name}" : "Station #{$id}", null, null],
                'category' => [$id ? "Category {$id}" : 'No category', null, null],
                'exception' => [($e = $exceptions->get($id)) ? $e->reference . ': ' . $e->title : "Exception #{$id}", null, null],
                'coverage' => [($p = $periods->get($id)) ? 'Monitoring gap after ' . $p->covered_to?->format('d M H:i') : "Coverage period #{$id}", null, null],
                default => [$s->subject_type . ' #' . $id, null, null],
            };

            return ['type' => $s->subject_type, 'id' => $id, 'role' => $s->role, 'linked_by' => $s->linked_by, 'label' => $label, 'bill' => $bill, 'raw' => $raw,
                'exception_id' => $s->subject_type === 'exception' ? $id : null];
        })->all();
    }

    /** Related exceptions: the same bill, or the same item on the same terminal within the related window. */
    private function related(ExceptionCase $ex)
    {
        $window = (int) config('kitchen.exceptions.related_window_minutes');
        $q = ExceptionCase::query()->where('id', '!=', $ex->id)->whereNull('merged_into_id')->where(function ($w) use ($ex, $window) {
            $w->when($ex->quinos_sales_id, fn ($x) => $x->orWhere('quinos_sales_id', $ex->quinos_sales_id));
            if ($ex->subject_at && $ex->terminal) {
                $item = $ex->subjects()->where('subject_type', 'item')->value('subject_id');
                if ($item !== null) {
                    $w->orWhere(fn ($x) => $x->where('terminal', $ex->terminal)
                        ->whereBetween('subject_at', [$ex->subject_at->copy()->subMinutes($window), $ex->subject_at->copy()->addMinutes($window)])
                        ->whereIn('id', ExceptionSubject::query()->select('exception_id')->where('subject_type', 'item')->where('subject_id', $item)));
                }
            }
        });
        if (! $ex->quinos_sales_id && ! ($ex->subject_at && $ex->terminal)) {
            return collect();
        }

        return $q->orderByDesc('last_observed_at')->limit(15)->get();
    }

    /** For an ambiguous / low-confidence kitchen match: the candidate sales lines a supervisor can choose from. */
    private function linkChoices($subjects): array
    {
        $k = SourceLine::query()->find($subjects->firstWhere('subject_type', 'source_line')?->subject_id);
        if ($k === null) {
            return [];
        }
        $links = LineLink::query()->where('source_line_id', $k->id)->where('link_kind', '!=', 'modifier')->get()->keyBy('sales_line_snapshot_id');
        $candidates = SalesLineSnapshot::query()->whereIn('quinos_sales_line_id', array_map('intval', (array) $k->match_candidates))
            ->orWhereIn('id', $links->keys())->get();

        return ['kitchen' => $k, 'rows' => $candidates->map(fn ($s) => ['sales' => $s, 'link' => $links->get($s->id),
            'delta' => $k->source_created_at && $s->source_created_at ? $s->source_created_at->diffInSeconds($k->source_created_at, false) : null])->all()];
    }

    private static function escape(string $v): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
    }

    public static function qty(mixed $q): string
    {
        $f = (float) $q;

        return abs($f - round($f)) < 1e-9 ? (string) (int) round($f) : (string) $f;
    }
}
