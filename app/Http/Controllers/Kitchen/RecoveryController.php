<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryCase;
use App\Models\Kitchen\RecoveryEvent;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Exceptions\StaleExceptionVersion;
use App\Services\Kitchen\Recovery\RecoveryDocument;
use App\Services\Kitchen\Recovery\RecoveryEvidence;
use App\Services\Kitchen\Recovery\RecoveryRefused;
use App\Services\Kitchen\Recovery\RecoveryService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Recovery Management Centre (phase5-implementation.md). Reads and writes the application database
 * only: no page or action opens a Quinos connection, invokes a Quinos command or sends anything to a
 * printer. Every route names its permission; every action checks its own permission and station scope
 * again in RecoveryService.
 */
class RecoveryController extends KitchenController
{
    public const ACTIONS = ['review', 'reject', 'refresh', 'authorise', 'generate', 'handoff', 'outcome_unknown', 'receipt', 'close', 'link_activity', 'resolve_exception'];

    public function index(Request $request)
    {
        $staff = $this->need(RecoveryService::PERM_VIEW);
        if (! RecoveryService::tablesReady()) {
            return view('kitchen.not-migrated', ['title' => 'Recovery Centre']);
        }
        $f = $request->validate([
            'bill' => ['nullable', 'integer', 'min:1'], 'invoice' => ['nullable', 'integer', 'min:1'], 'table' => ['nullable', 'string', 'max:40'],
            'order_no' => ['nullable', 'integer', 'min:0'], 'station' => ['nullable', 'integer', 'min:1'], 'reference' => ['nullable', 'string', 'max:24'],
        ]);
        $f = array_filter($f, static fn ($v) => $v !== null && $v !== '');
        $results = $f === [] ? null : $this->search($f);
        $queues = [];
        foreach (['review' => ['requested', 'under_review'], 'handoff' => ['authorised', 'document_generated'], 'outcome' => ['handed_off', 'outcome_unknown']] as $q => $statuses) {
            $queues[$q] = RecoveryAttempt::query()->whereIn('status', $statuses)->with('recoveryCase.station', 'requester')->orderBy('requested_at')->limit(50)->get();
        }
        $recent = RecoveryAttempt::query()->with('recoveryCase.station', 'requester')->orderByDesc('id')->paginate((int) config('kitchen.recovery.per_page', 25))->withQueryString();

        return view('kitchen.recovery.index', [
            'filters' => $f, 'results' => $results, 'queues' => $queues, 'recent' => $recent,
            'stations' => Station::query()->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'name', 'status']),
            'can' => $this->can($staff),
        ]);
    }

    /** One send at one station: evidence, existing attempts, related exceptions, and the request form with its preview. */
    public function show(Request $request, int $order, int $station, RecoveryEvidence $evidence)
    {
        $staff = $this->need(RecoveryService::PERM_VIEW);
        abort_unless(RecoveryService::tablesReady(), 404);
        $o = SourceOrder::query()->findOrFail($order);
        abort_unless(WorkItem::query()->where('source_order_id', $o->id)->where('station_key', $station)->exists(), 404);
        $selected = array_map('intval', (array) $request->query('lines', []));
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $a = $evidence->assess($o, $station, $selected === [] ? null : $selected, $now);
        $case = RecoveryCase::query()->where('source_order_id', $o->id)->where('station_key', $station)->first();
        $attempts = $case ? RecoveryAttempt::query()->where('case_id', $case->id)->with('requester', 'authoriser', 'lines')->orderBy('sequence')->get() : collect();
        $preview = $selected !== [] ? RecoveryDocument::build($a, $case, null, ['method' => $request->query('method', RecoveryService::PREFERRED_METHOD)], $now) : null;
        $sends = SourceOrder::query()->where('quinos_sales_id_at_send', $o->quinos_sales_id_at_send)->orderBy('source_created_at')->orderBy('id')
            ->get(['id', 'quinos_kitchen_order_id', 'order_no', 'source_created_at']);

        return view('kitchen.recovery.show', [
            'order' => $o, 'stationKey' => $station, 'a' => $a, 'case' => $case, 'attempts' => $attempts, 'preview' => $preview, 'sends' => $sends,
            'selectedIds' => $selected, 'service' => app(RecoveryService::class),
            'exceptions' => $this->relatedExceptions($o), 'reprints' => $this->reprints($o),
            'otherStations' => WorkItem::query()->where('source_order_id', $o->id)->where('station_key', '!=', $station)->distinct()->pluck('station_key'),
            'stationNames' => Station::query()->pluck('code', 'id'),
            'inScope' => RecoveryService::inScope($staff, $station), 'can' => $this->can($staff),
            'linkException' => $request->query('exception'),
        ]);
    }

    public function store(Request $request, int $order, int $station, RecoveryService $service)
    {
        $staff = $this->need(RecoveryService::PERM_REQUEST);
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:100'], 'lines.*' => ['integer', 'min:1'],
            'method' => ['required', 'string'], 'reason_code' => ['required', 'string'], 'reason_text' => ['required', 'string', 'max:500'],
            'preview_hash' => ['required', 'string', 'size:64'], 'repeat' => ['nullable', 'boolean'], 'exception_id' => ['nullable', 'integer', 'min:1'],
            'override_cooldown' => ['nullable', 'boolean'], 'override_reason' => ['nullable', 'string', 'max:255'],
            'request_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{8,64}$/'],
        ]);
        $o = SourceOrder::query()->findOrFail($order);
        try {
            $x = $service->request($staff, $o, $station, array_map('intval', $data['lines']), [
                'method' => $data['method'], 'reason_code' => $data['reason_code'], 'reason_text' => $data['reason_text'], 'preview_hash' => $data['preview_hash'],
                'repeat' => $request->boolean('repeat'), 'exception_id' => $data['exception_id'] ?? null,
                'override_cooldown' => $request->boolean('override_cooldown'), 'override_reason' => $data['override_reason'] ?? null], $data['request_id'], Carbon::now()->format('Y-m-d H:i:s'));
        } catch (RecoveryRefused $e) {
            return $this->refused($request, $e, route('kitchen.recovery.show', [$o->id, $station, 'lines' => $data['lines'], 'method' => $data['method']]));
        }
        if ($request->expectsJson()) {
            return response()->json(['result' => 'requested', 'attempt' => $this->attemptJson($x)]);
        }

        return redirect()->route('kitchen.recovery.attempt', $x->id)->with('success', "{$x->reference} requested. It needs supervisor authorisation before anything is printed.");
    }

    public function attempt(int $attempt)
    {
        $staff = $this->need(RecoveryService::PERM_VIEW);
        $x = RecoveryAttempt::query()->with(['recoveryCase.station', 'lines', 'requester', 'authoriser', 'reviewer', 'exception'])->findOrFail($attempt);
        $case = $x->recoveryCase;
        $order = SourceOrder::query()->find($case->source_order_id);
        $events = RecoveryEvent::query()->where('case_id', $case->id)->with('actor')->orderBy('id')->get();
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $live = in_array($x->status, ['requested', 'under_review', 'authorised', 'document_generated'], true) && $order
            ? app(RecoveryEvidence::class)->assess($order, (int) $case->station_key,
                $x->lines->where('role', 'item')->pluck('work_item_id')->map(fn ($i) => (int) $i)->all(), $now) : null;
        $expected = $x->status === 'authorised' || $x->status === 'document_generated' ? $x->authorised_hash : $x->evidence_hash;

        return view('kitchen.recovery.attempt', [
            'x' => $x, 'case' => $case, 'order' => $order, 'events' => $events, 'live' => $live,
            'liveMatches' => $live !== null && hash_equals((string) $expected, $live['hash']) && $live['can_request'],
            'siblings' => RecoveryAttempt::query()->where('case_id', $case->id)->where('id', '!=', $x->id)->orderBy('sequence')->get(),
            'reprints' => $order ? $this->reprints($order) : collect(),
            'exceptions' => $order ? $this->relatedExceptions($order) : collect(),
            'inScope' => RecoveryService::inScope($staff, (int) $case->station_key), 'can' => $this->can($staff),
            'physical' => (bool) config('kitchen.recovery.physical_printing'),
            'outcomeAfter' => (int) config('kitchen.recovery.outcome_unknown_after_minutes', 10),
        ]);
    }

    public function act(Request $request, int $attempt, string $action, RecoveryService $service)
    {
        $staff = $this->need(RecoveryService::PERM_VIEW);
        abort_unless(in_array($action, self::ACTIONS, true), 404);
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'], 'request_id' => ['required', 'string', 'regex:/^[A-Za-z0-9._:-]{8,64}$/'],
            'note' => ['nullable', 'string', 'max:500'], 'preview_hash' => ['nullable', 'string', 'size:64'], 'confirm_repeat' => ['nullable', 'boolean'],
            'width' => ['nullable', 'integer'], 'activity_event_id' => ['nullable', 'integer', 'min:1'], 'exception_version' => ['nullable', 'integer', 'min:1'],
            'confirm_recovered' => ['nullable', 'boolean'], 'reports_seen' => ['nullable', 'integer', 'min:0'],
        ]);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $v = (int) $data['version'];
        $rid = $data['request_id'];
        $note = (string) ($data['note'] ?? '');
        try {
            $r = match ($action) {
                'review' => $service->review($staff, $attempt, $v, $note, $rid, $now),
                'reject' => $service->reject($staff, $attempt, $v, $note, $rid, $now),
                'refresh' => $service->refresh($staff, $attempt, $v, (string) ($data['preview_hash'] ?? ''), $rid, $now),
                'authorise' => $service->authorise($staff, $attempt, $v, $request->boolean('confirm_repeat'), $rid, $now),
                'generate' => $service->generate($staff, $attempt, $v, (int) ($data['width'] ?? 0), $rid, $now),
                'handoff' => $service->handoff($staff, $attempt, $v, $note, $rid, $now),
                'outcome_unknown' => $service->outcomeUnknown($staff, $attempt, $v, $note, $rid, $now),
                'receipt' => $service->reportReceipt($staff, $attempt, $v, $note, $rid, $now),
                'close' => $service->close($staff, $attempt, $v, $note, $rid, $now),
                'link_activity' => $service->linkActivity($staff, $attempt, $v, (int) ($data['activity_event_id'] ?? 0), $rid, $now),
                'resolve_exception' => ['result' => 'exception_resolved', 'exception' => $service->resolveException($staff, $attempt, (int) ($data['exception_version'] ?? 0), $note, $rid, $now, $request->boolean('confirm_recovered'),
                    isset($data['reports_seen']) ? (int) $data['reports_seen'] : null)],
            };
        } catch (RecoveryRefused $e) {
            return $this->refused($request, $e, route('kitchen.recovery.attempt', $attempt));
        } catch (StaleExceptionVersion) {
            return $this->refused($request, new RecoveryRefused('stale', 'The exception changed since you opened it. Reload and check before resolving.'), route('kitchen.recovery.attempt', $attempt));
        } catch (ValidationException $e) {
            return $this->refused($request, new RecoveryRefused('invalid', collect($e->errors())->flatten()->first() ?? 'Not possible.', 422), route('kitchen.recovery.attempt', $attempt));
        }
        $x = RecoveryAttempt::query()->findOrFail($attempt);
        if ($request->expectsJson()) {
            return response()->json(['result' => $r['result'], 'attempt' => $this->attemptJson($x)]);
        }
        $msg = match ($r['result']) {
            'duplicate' => 'Already recorded: this submission was received before.',
            'handed_off' => $x->handoff_channel === 'simulated' ? 'Simulated handoff recorded. Nothing was sent to a printer.' : 'Handed off. Completing the print dialog is not evidence that paper came out.',
            default => (RecoveryService::STATUSES[$x->status] ?? $x->status) . ' — recorded.',
        };

        return redirect()->route('kitchen.recovery.attempt', $x->id)->with('success', "{$x->reference}: {$msg}");
    }

    /** The thermal document: the frozen authorised copy, or (before authorisation) a marked preview of the current evidence. */
    public function document(Request $request, int $attempt)
    {
        $this->need(RecoveryService::PERM_VIEW);
        $x = RecoveryAttempt::query()->with('recoveryCase')->findOrFail($attempt);
        abort_unless($x->method === 'portal_ticket' && $x->document !== null, 404);
        $width = (int) $request->query('width', $x->paper_width ?? 80);
        abort_unless(isset(RecoveryDocument::WIDTHS[$width]), 404);

        return view('kitchen.recovery.document', [
            'doc' => $x->document, 'width' => $width, 'preview' => false, 'attempt' => $x,
            'printable' => (bool) config('kitchen.recovery.physical_printing') && $x->status === 'handed_off' && $x->handoff_channel === 'browser_dialog',
            'pages' => RecoveryDocument::pages($x->document, (int) config('kitchen.recovery.items_per_page', 8)),
        ]);
    }

    public function preview(Request $request, int $order, int $station, RecoveryEvidence $evidence)
    {
        $this->need(RecoveryService::PERM_VIEW);
        $o = SourceOrder::query()->findOrFail($order);
        $selected = array_map('intval', (array) $request->query('lines', []));
        abort_if($selected === [], 404);
        $width = (int) $request->query('width', 80);
        abort_unless(isset(RecoveryDocument::WIDTHS[$width]), 404);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $a = $evidence->assess($o, $station, $selected, $now);
        $case = RecoveryCase::query()->where('source_order_id', $o->id)->where('station_key', $station)->first();
        $doc = RecoveryDocument::build($a, $case, null, ['method' => 'portal_ticket', 'reason_text' => (string) $request->query('reason', '')], $now);

        return view('kitchen.recovery.document', ['doc' => $doc, 'width' => $width, 'preview' => true, 'attempt' => null, 'printable' => false,
            'pages' => RecoveryDocument::pages($doc, (int) config('kitchen.recovery.items_per_page', 8))]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> one row per send and station */
    private function search(array $f): array
    {
        if (isset($f['reference'])) {
            $ref = strtoupper(trim($f['reference']));
            $caseIds = RecoveryCase::query()->where('reference', 'like', substr($ref, 0, 10) . '%')->pluck('id')
                ->merge(RecoveryAttempt::query()->where('reference', $ref)->pluck('case_id'))->unique();
            $pairs = RecoveryCase::query()->whereIn('id', $caseIds)->get(['source_order_id', 'station_key'])
                ->map(fn ($c) => [(int) $c->source_order_id, (int) $c->station_key])->all();

            return $this->rows($pairs);
        }
        $since = Carbon::now()->subDays((int) config('kitchen.recovery.search_days', 14))->format('Y-m-d H:i:s');
        $q = SourceOrder::query();
        if (isset($f['bill'])) {
            // The bill at send, or a bill the send's lines were transferred to (collected sales-line evidence).
            $moved = \App\Models\Kitchen\SalesLineSnapshot::query()->where('quinos_sales_id', $f['bill'])->whereColumn('quinos_sales_id', '!=', 'quinos_sales_id_first_seen')
                ->pluck('quinos_sales_id_first_seen');
            $q->where(fn ($w) => $w->where('quinos_sales_id_at_send', $f['bill'])->orWhereIn('quinos_sales_id_at_send', $moved));
        }
        if (isset($f['invoice'])) {
            $q->where('quinos_invoice_id', $f['invoice']);
        }
        if (isset($f['order_no'])) {
            $q->where('order_no', $f['order_no'])->where('source_created_at', '>=', $since);
        }
        if (isset($f['table'])) {
            $q->where('table_name_at_send', 'like', '%' . addcslashes($f['table'], '%_\\') . '%')->where('source_created_at', '>=', $since);
        }
        if (isset($f['station']) && count($f) === 1) {
            $q->where('source_created_at', '>=', $since);
        }
        $orders = $q->orderByDesc('source_created_at')->limit(100)->pluck('id');
        $pairs = WorkItem::query()->whereIn('source_order_id', $orders)->when(isset($f['station']), fn ($w) => $w->where('station_key', $f['station']))
            ->select('source_order_id', 'station_key')->distinct()->get()->map(fn ($w) => [(int) $w->source_order_id, (int) $w->station_key])->all();

        return $this->rows($pairs);
    }

    private function rows(array $pairs): array
    {
        $orders = SourceOrder::query()->whereIn('id', array_column($pairs, 0))->get()->keyBy('id');
        $stations = Station::query()->pluck('code', 'id');
        $cases = RecoveryCase::query()->whereIn('source_order_id', array_column($pairs, 0))->get()->keyBy(fn ($c) => $c->source_order_id . ':' . $c->station_key);
        $latest = RecoveryAttempt::query()->whereIn('case_id', $cases->pluck('id'))->orderByDesc('sequence')->get()->groupBy('case_id');
        $counts = WorkItem::query()->whereIn('source_order_id', array_column($pairs, 0))->selectRaw('source_order_id, station_key, COUNT(*) AS n')
            ->groupBy('source_order_id', 'station_key')->get()->keyBy(fn ($r) => $r->source_order_id . ':' . $r->station_key);
        $out = [];
        foreach ($pairs as [$oid, $sk]) {
            $o = $orders->get($oid);
            if ($o === null) {
                continue;
            }
            $case = $cases->get("{$oid}:{$sk}");
            $out[] = ['order' => $o, 'station_key' => $sk, 'station' => $sk ? ($stations[$sk] ?? "#{$sk}") : 'Unassigned', 'lines' => (int) ($counts->get("{$oid}:{$sk}")?->n ?? 0),
                'case' => $case, 'latest' => $case ? $latest->get($case->id)?->first() : null];
        }
        usort($out, fn ($a, $b) => [$b['order']->source_created_at, $a['station']] <=> [$a['order']->source_created_at, $b['station']]);

        return $out;
    }

    private function relatedExceptions(SourceOrder $o): Collection
    {
        $lineIds = SourceLine::query()->where('source_order_id', $o->id)->pluck('id');
        $ids = ExceptionSubject::query()->where(fn ($q) => $q->where('subject_type', 'source_line')->whereIn('subject_id', $lineIds))
            ->orWhere(fn ($q) => $q->where('subject_type', 'source_order')->where('subject_id', $o->id))->pluck('exception_id');

        return ExceptionCase::query()->where(fn ($q) => $q->whereIn('id', $ids)->orWhere('quinos_sales_id', $o->quinos_sales_id_at_send))
            ->whereNull('merged_into_id')->orderByDesc('id')->limit(30)->get();
    }

    private function reprints(SourceOrder $o): Collection
    {
        return ActivityEvent::query()->where('event_type', 'reprint_order')->where('quinos_sales_id', $o->quinos_sales_id_at_send)->orderByDesc('source_at')->limit(20)->get();
    }

    /** @return array<string, bool> */
    private function can($staff): array
    {
        return ['request' => $staff->hasAccess(RecoveryService::PERM_REQUEST), 'review' => $staff->hasAccess(RecoveryService::PERM_REVIEW),
            'authorise' => $staff->hasAccess(RecoveryService::PERM_AUTHORISE), 'handoff' => $staff->hasAccess(RecoveryService::PERM_HANDOFF),
            'confirm' => $staff->hasAccess(RecoveryService::PERM_CONFIRM), 'decide' => $staff->hasAccess(self::PERM_DECIDE),
            'override' => $staff->hasAccess(RecoveryService::PERM_OVERRIDE),
            'investigate' => $staff->hasAccess(self::PERM_INVESTIGATE), 'exceptions' => $staff->hasAccess(self::PERM_VIEW)];
    }

    private function attemptJson(RecoveryAttempt $x): array
    {
        return ['id' => $x->id, 'reference' => $x->reference, 'status' => $x->status, 'version' => (int) $x->version, 'method' => $x->method,
            'is_repeat' => (bool) $x->is_repeat, 'requires_review' => (bool) $x->requires_review, 'handoff_channel' => $x->handoff_channel];
    }

    private function refused(Request $request, RecoveryRefused $e, string $back)
    {
        if ($request->expectsJson()) {
            return response()->json(['result' => $e->reason, 'message' => $e->getMessage(), 'details' => $e->details], $e->status);
        }

        return redirect()->to($back)->withInput()->with('error', $e->getMessage());
    }
}
