<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\StaffObservation;
use App\Models\Kitchen\Station;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\StationAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Phase 6E.4B.1 (Part B): quick staff observations on exception, incident and Order Investigation pages
 * (phase6e4b1-incident-memory.md, section 4). Application database only: no Quinos query, ever.
 *
 * An observation is a person's statement (evidence class human_reported). It is stored append-only and shown next to the
 * technical evidence, never as part of it. Recording one never resolves or changes an exception (its version is not
 * touched), never confirms printing, never authorises or starts a recovery, never prints anything, never changes kitchen
 * work, preparation quantities or service records, and never marks anything collected or served. A reprint is requested
 * through the Recovery Centre and its safeguards; "Reprint requested" only records that someone asked for one.
 *
 * Who may record: kitchen.exceptions.work (the Exception Centre and Order Investigation are whole-kitchen pages), or the
 * reporter of an incident on that incident only. A reporter without whole-kitchen access is restricted to the stations
 * StationAccess gives them (Phase 6E.4B.1 final acceptance, phase6e4b1-incident-memory.md 4.2):
 *   recording  only their stations, and only kitchen orders with work at those stations and items routed to them;
 *   reading    only observations they recorded themselves or that name one of their stations. Nothing tells them how
 *              many others exist, which exceptions they belong to, or their ids; conflicts and the outcome are worked
 *              out from the visible rows only.
 *
 * Accidental repeats: the form carries a request id (unique), and the same person recording the same observation for the
 * same bill, send, station, item and note within `staff_observation_repeat_seconds` stores nothing new. Requests for one
 * bill take turns on the bill's snapshot row (an existing row, so a record lock, never a gap lock).
 */
final class StaffObservations
{
    /** kind => [label, group] */
    public const KINDS = [
        'ticket_received' => ['Staff reports ticket received', 'reception'],
        'ticket_not_received' => ['Staff reports ticket not received', 'reception'],
        'communicated_verbally' => ['Communicated verbally', 'communication'],
        'reprint_requested' => ['Reprint requested', 'communication'],
        'already_preparing' => ['Already preparing', 'progress'],
        'already_served' => ['Already served', 'progress'],
        'unable_to_verify' => ['Unable to verify', 'unknown'],
    ];

    /** Reports that cannot both be true for the same scope. */
    private const CONFLICTS = [['ticket_received', 'ticket_not_received']];

    public const EVIDENCE_CLASS = 'human_reported';
    public const EVIDENCE_LABEL = 'Staff report: a statement, not verified by the system';
    public const NOTE_MAX = 500;

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_staff_observations');
    }

    public static function label(string $kind): string
    {
        return self::KINDS[$kind][0] ?? $kind;
    }

    /** Whole-kitchen access (the Exception Centre or Order Investigation) sees every station. */
    public static function wholeKitchen(StaffUser $u): bool
    {
        return $u->hasAccess(ExceptionWorkflow::PERM_VIEW) || $u->hasAccess(ExceptionWorkflow::PERM_WORK)
            || $u->hasAccess('kitchen.investigation.view');
    }

    /** May this person record an observation here? $ex null: the Order Investigation page. */
    public static function canRecord(StaffUser $u, ?ExceptionCase $ex): bool
    {
        if ($u->hasAccess(ExceptionWorkflow::PERM_WORK)) {
            return true;
        }

        return $ex !== null && $ex->isIncident() && (int) $ex->reported_by === (int) $u->id && $u->hasAccess('kitchen.incidents.create');
    }

    /** @return list<int>|null the station ids this person is limited to; null = every station */
    public static function stationScope(StaffUser $u): ?array
    {
        if (self::wholeKitchen($u)) {
            return null;
        }

        return StationAccess::tablesReady() ? (new StationAccess($u))->stationIds() : [];
    }

    /**
     * The choices the form offers for one bill: its sends, the stations in scope and its item lines.
     *
     * @param list<int>|null $scope
     * @return array{sends: array<int, string>, stations: array<int, string>, items: array<int, string>}
     */
    public function options(int $bill, ?array $scope): array
    {
        $allowed = $scope === null ? null : $this->scopeRecords($bill, $scope);
        $sends = SourceOrder::query()->where('quinos_sales_id_at_send', $bill)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed['sends'] ?: [0]))
            ->orderBy('source_created_at')->orderBy('id')->limit(50)
            ->get(['id', 'quinos_kitchen_order_id', 'source_created_at'])
            ->mapWithKeys(fn ($o) => [(int) $o->id => sprintf('Kitchen order %d%s', $o->quinos_kitchen_order_id, $o->source_created_at ? ', sent ' . $o->source_created_at->format('H:i') : '')])->all();
        $stations = Station::query()->where('status', 'active')->when($scope !== null, fn ($q) => $q->whereIn('id', $scope === [] ? [0] : $scope))
            ->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name'])->mapWithKeys(fn ($s) => [(int) $s->id => $s->name])->all();
        $items = SalesLineSnapshot::query()->where(fn ($q) => $q->where('quinos_sales_id', $bill)->orWhere('quinos_sales_id_first_seen', $bill))
            ->where('type', 1)->whereNull('quinos_parent_id')->where('quantity', '>', 0)->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed['items'] ?: [0]))
            ->orderBy('source_created_at')->orderBy('quinos_sales_line_id')->limit(100)
            ->get(['id', 'quinos_sales_line_id', 'description', 'quantity'])
            ->mapWithKeys(fn ($l) => [(int) $l->id => sprintf('%s × %s (line %d)', \App\Http\Controllers\Kitchen\ExceptionController::qty($l->quantity), trim((string) $l->description), $l->quinos_sales_line_id)])->all();

        return ['sends' => $sends, 'stations' => $stations, 'items' => $items];
    }

    /**
     * For a station-restricted person: the kitchen orders of this bill with work at their stations, and the bill's item
     * lines routed (by their Kitchen Display printers) to a printer their stations prepare from.
     *
     * @param list<int> $scope
     * @return array{sends: list<int>, items: list<int>}
     */
    private function scopeRecords(int $bill, array $scope): array
    {
        if ($scope === []) {
            return ['sends' => [], 'items' => []];
        }
        $sends = \App\Models\Kitchen\WorkItem::query()->whereIn('station_key', $scope)
            ->whereIn('source_order_id', SourceOrder::query()->select('id')->where('quinos_sales_id_at_send', $bill))
            ->distinct()->pluck('source_order_id')->map(fn ($v) => (int) $v)->values()->all();
        $printers = \App\Services\Kitchen\Routing\StationMap::tablesReady()
            ? \App\Models\Kitchen\StationPrinter::query()->whereIn('station_id', $scope)->where('role', 'prepare')->where('state', 'applied')
                ->pluck('quinos_printer_id')->map(fn ($v) => (int) $v)->unique()->values()->all() : [];
        $items = $printers === [] ? [] : SalesLineSnapshot::query()->where(fn ($q) => $q->where('quinos_sales_id', $bill)->orWhere('quinos_sales_id_first_seen', $bill))
            ->get(['id', 'kds_printer_ids'])
            ->filter(fn ($l) => array_intersect(array_map('intval', (array) $l->kds_printer_ids), $printers) !== [])
            ->pluck('id')->map(fn ($v) => (int) $v)->values()->all();

        return ['sends' => $sends, 'items' => $items];
    }

    /**
     * What the exception itself says about the send, station and item, pre-selected on its form (staff may change them).
     * The item is the exception's primary sales line or kitchen line; the send is that kitchen line's order; the station
     * is chosen only when exactly one active station prepares from the line's Kitchen Display printer(s) today.
     *
     * @param array{sends: array<int, string>, stations: array<int, string>, items: array<int, string>} $options
     * @return array{source_order_id: ?int, station_id: ?int, sales_line_snapshot_id: ?int}
     */
    public function defaults(?ExceptionCase $ex, array $options): array
    {
        $out = ['source_order_id' => null, 'station_id' => null, 'sales_line_snapshot_id' => null];
        if ($ex === null) {
            return $out;
        }
        $subjects = $ex->subjects()->where('role', 'primary')->whereIn('subject_type', ['sales_line', 'source_line'])->get(['subject_type', 'subject_id']);
        $lineId = $subjects->firstWhere('subject_type', 'sales_line')?->subject_id;
        $kitchen = ($k = $subjects->firstWhere('subject_type', 'source_line')) ? \App\Models\Kitchen\SourceLine::query()->find($k->subject_id, ['id', 'source_order_id']) : null;
        if ($kitchen !== null && isset($options['sends'][(int) $kitchen->source_order_id])) {
            $out['source_order_id'] = (int) $kitchen->source_order_id;
            $lineId ??= \App\Models\Kitchen\LineLink::query()->where('source_line_id', $kitchen->id)->where('state', '!=', 'rejected')->where('link_kind', 'item')->value('sales_line_snapshot_id');
        }
        if ($lineId !== null && isset($options['items'][(int) $lineId])) {
            $out['sales_line_snapshot_id'] = (int) $lineId;
            $printers = array_map('intval', (array) SalesLineSnapshot::query()->find($lineId, ['id', 'kds_printer_ids'])?->kds_printer_ids);
            if ($printers !== [] && \App\Services\Kitchen\Routing\StationMap::tablesReady()) {
                $stations = \App\Models\Kitchen\StationPrinter::query()->whereIn('quinos_printer_id', $printers)->where('role', 'prepare')
                    ->where('state', 'applied')->whereIn('station_id', array_keys($options['stations']))->distinct()->pluck('station_id');
                $out['station_id'] = $stations->count() === 1 ? (int) $stations->first() : null;
            }
        }

        return $out;
    }

    /**
     * @param array{kind: string, source_order_id?: ?int, station_id?: ?int, sales_line_snapshot_id?: ?int, note?: ?string} $in
     * @return array{observation: StaffObservation, created: bool}
     */
    public function record(StaffUser $actor, int $bill, array $in, string $requestId, string $context, ?ExceptionCase $ex, string $now): array
    {
        if (! self::tablesReady()) {
            throw ValidationException::withMessages(['kind' => 'Staff observations are not available in this database yet (migration 2027_01_03_000001 is not applied).']);
        }
        abort_unless(self::canRecord($actor, $ex), 403);
        if (! isset(self::KINDS[$in['kind'] ?? ''])) {
            throw ValidationException::withMessages(['kind' => 'Choose what staff reported.']);
        }
        $note = trim((string) ($in['note'] ?? ''));
        $note = $note === '' ? null : mb_substr($note, 0, self::NOTE_MAX);
        $snapshot = BillSnapshot::query()->where('quinos_sales_id', $bill)->first(['id', 'quinos_sales_id']);
        if ($snapshot === null) {
            throw ValidationException::withMessages(['kind' => "Bill {$bill} has not been observed by the portal, so an observation cannot be attached to it."]);
        }
        $scope = self::stationScope($actor);
        $orderId = isset($in['source_order_id']) ? (int) $in['source_order_id'] : null;
        $stationId = isset($in['station_id']) ? (int) $in['station_id'] : null;
        $lineId = isset($in['sales_line_snapshot_id']) ? (int) $in['sales_line_snapshot_id'] : null;
        $order = $orderId === null ? null : SourceOrder::query()->whereKey($orderId)->where('quinos_sales_id_at_send', $bill)->first(['id', 'quinos_kitchen_order_id']);
        if ($orderId !== null && $order === null) {
            throw ValidationException::withMessages(['source_order_id' => 'That kitchen order was not sent for this bill.']);
        }
        $station = $stationId === null ? null : Station::query()->whereKey($stationId)->where('status', 'active')->first(['id', 'name']);
        if ($stationId !== null && $station === null) {
            throw ValidationException::withMessages(['station_id' => 'Choose an active station.']);
        }
        if ($station !== null && $scope !== null && ! in_array((int) $station->id, $scope, true)) {
            abort(403, 'You can record observations only for the stations you work at.');
        }
        $line = $lineId === null ? null : SalesLineSnapshot::query()->whereKey($lineId)
            ->where(fn ($q) => $q->where('quinos_sales_id', $bill)->orWhere('quinos_sales_id_first_seen', $bill))->first(['id', 'description', 'quantity']);
        if ($lineId !== null && $line === null) {
            throw ValidationException::withMessages(['sales_line_snapshot_id' => 'That item is not on this bill.']);
        }
        if ($scope !== null && ($order !== null || $line !== null)) {
            $allowed = $this->scopeRecords($bill, $scope);
            if (($order !== null && ! in_array((int) $order->id, $allowed['sends'], true)) || ($line !== null && ! in_array((int) $line->id, $allowed['items'], true))) {
                abort(403, 'You can record observations only for the stations you work at.');
            }
        }
        $repeat = (int) config('kitchen.exceptions.staff_observation_repeat_seconds', 120);
        $since = Carbon::parse($now)->subSeconds(max(0, $repeat))->format('Y-m-d H:i:s');

        $write = function () use ($actor, $bill, $in, $note, $requestId, $context, $ex, $now, $snapshot, $order, $station, $line, $since): array {
            // Requests for one bill take turns on its snapshot row: everything read below sees what an earlier request committed.
            BillSnapshot::query()->whereKey($snapshot->id)->lockForUpdate()->value('id');
            if ($dup = StaffObservation::query()->where('request_id', $requestId)->first()) {
                return self::repeat($dup, $actor);
            }
            $same = StaffObservation::query()->where('recorded_by', $actor->id)->where('quinos_sales_id', $bill)->where('kind', $in['kind'])
                ->where('recorded_at', '>=', $since)
                ->where(fn ($q) => $order === null ? $q->whereNull('source_order_id') : $q->where('source_order_id', $order->id))
                ->where(fn ($q) => $station === null ? $q->whereNull('station_id') : $q->where('station_id', $station->id))
                ->where(fn ($q) => $line === null ? $q->whereNull('sales_line_snapshot_id') : $q->where('sales_line_snapshot_id', $line->id))
                ->where(fn ($q) => $note === null ? $q->whereNull('note') : $q->where('note', $note))
                ->orderByDesc('id')->first();
            if ($same !== null) {
                return ['observation' => $same, 'created' => false];
            }
            $o = StaffObservation::query()->create([
                'request_id' => $requestId, 'quinos_sales_id' => $bill, 'exception_id' => $ex?->id,
                'source_order_id' => $order?->id, 'quinos_kitchen_order_id' => $order?->quinos_kitchen_order_id,
                'station_id' => $station?->id, 'station_label' => $station?->name,
                'sales_line_snapshot_id' => $line?->id, 'item_label' => $line ? mb_substr(trim((string) $line->description), 0, 191) : null,
                'kind' => $in['kind'], 'note' => $note, 'context' => $context, 'evidence_class' => self::EVIDENCE_CLASS,
                'recorded_by' => $actor->id, 'recorded_at' => $now,
            ]);
            $what = self::describe($o);
            if ($ex !== null) {
                // History only: the exception row, its status and its version are not touched. The history names the kind and
                // the observation number but not the station, item or note: a restricted reporter reads this history, and those
                // details are shown only in the observations list, which keeps to each viewer's stations.
                app(ExceptionRecorder::class)->event($ex, 'staff_observation', null, self::label($o->kind),
                    sprintf('Staff observation #%d recorded (details under Staff observations). %s.', $o->id, self::EVIDENCE_LABEL), $now, $actor->id);
            }
            StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id,
                'action' => match ($context) { 'incident' => 'kitchen_incident.staff_observation', 'exception' => 'kitchen_exception.staff_observation', default => 'kitchen_investigation.staff_observation' },
                'description' => mb_substr(sprintf('Bill %d%s: %s', $bill, $ex ? ' (' . ExceptionRecorder::reference($ex) . ')' : '', $what), 0, 500)]);

            return ['observation' => $o, 'created' => true];
        };

        try {
            return DB::connection((string) config('kitchen.app_connection'))->transaction($write);
        } catch (QueryException $e) {
            // Two submissions of one form that met at the unique request id: the first one is the observation.
            if ($dup = StaffObservation::query()->where('request_id', $requestId)->first()) {
                return self::repeat($dup, $actor);
            }
            throw $e;
        }
    }

    /**
     * A request id already stored: the same person's form sent twice gets its first observation back (nothing new is
     * stored). Someone else's request id is refused, so one person's form can never stand in for, or reveal, another's.
     *
     * @return array{observation: StaffObservation, created: bool}
     */
    private static function repeat(StaffObservation $dup, StaffUser $actor): array
    {
        if ((int) $dup->recorded_by !== (int) $actor->id) {
            throw ValidationException::withMessages(['request_id' => 'This form was already used. Reload the page and record the observation again.']);
        }

        return ['observation' => $dup, 'created' => false];
    }

    /**
     * Observations about these bills, oldest first, with conflicting ones marked. A restricted viewer sees only the
     * observations they recorded and those naming one of their stations; `hidden` is for tests and is never shown.
     *
     * @param list<int> $bills
     * @return array{rows: Collection<int, StaffObservation>, hidden: int, conflicts: array<int, true>, outcome: array{state: string, label: string, detail: string}}
     */
    public function forBills(array $bills, StaffUser $viewer): array
    {
        if (! self::tablesReady() || $bills === []) {
            return ['rows' => collect(), 'hidden' => 0, 'restricted' => self::stationScope($viewer) !== null, 'conflicts' => [], 'outcome' => self::outcome(collect(), [])];
        }
        $all = StaffObservation::query()->whereIn('quinos_sales_id', $bills)->with('recorder:id,name')->orderBy('id')->limit(500)->get();
        $scope = self::stationScope($viewer);
        $rows = $scope === null ? $all : $all->filter(fn ($o) => (int) $o->recorded_by === (int) $viewer->id
            || ($o->station_id !== null && in_array((int) $o->station_id, $scope, true)))->values();
        $conflicts = self::conflicts($rows);
        $outcome = self::outcome($rows, $conflicts);
        if ($scope !== null) {
            $outcome['detail'] .= ' Only the observations you can see are counted.';
        }

        return ['rows' => $rows, 'hidden' => $all->count() - $rows->count(), 'restricted' => $scope !== null, 'conflicts' => $conflicts, 'outcome' => $outcome];
    }

    /**
     * Everything the shared "Staff observations" panel needs on one page.
     *
     * @param list<int> $bills the bills whose observations are listed
     * @param int|null $bill the bill a new observation is attached to (null: none, the form is not offered)
     * @return array<string, mixed>
     */
    public function panel(StaffUser $viewer, array $bills, ?int $bill, ?ExceptionCase $ex, string $context): array
    {
        if (! self::tablesReady()) {
            return ['ready' => false, 'can_record' => self::canRecord($viewer, $ex)];
        }
        $list = $this->forBills($bills, $viewer);
        $canRecord = $bill !== null && self::canRecord($viewer, $ex) && BillSnapshot::query()->where('quinos_sales_id', $bill)->exists();
        $options = $canRecord ? $this->options($bill, self::stationScope($viewer)) : ['sends' => [], 'stations' => [], 'items' => []];

        // A restricted viewer is shown only the reference of an exception they may open: their own incident.
        $refs = ExceptionCase::query()->whereIn('id', $list['rows']->pluck('exception_id')->filter()->unique()->values())->get(['id', 'origin', 'reported_by'])
            ->filter(fn ($e) => ! $list['restricted'] || ($e->isIncident() && (int) $e->reported_by === (int) $viewer->id))
            ->mapWithKeys(fn ($e) => [(int) $e->id => ExceptionRecorder::reference($e)])->all();
        unset($list['hidden']);

        return $list + ['ready' => true, 'bill' => $bill, 'bills' => $bills, 'refs' => $refs, 'context' => $context, 'can_record' => $canRecord, 'options' => $options,
            'defaults' => $canRecord ? $this->defaults($ex, $options) : [], 'latest' => $list['restricted'] ? 0 : self::latestId($bills),
            'recovery' => $viewer->hasAccess(\App\Services\Kitchen\Recovery\RecoveryService::PERM_REQUEST)];
    }

    /** The newest observation id for these bills (the closure form names it, so a later report is not closed over unseen). */
    public static function latestId(array $bills): int
    {
        return self::tablesReady() && $bills !== [] ? (int) StaffObservation::query()->whereIn('quinos_sales_id', $bills)->max('id') : 0;
    }

    /**
     * The staff-reported operational outcome. Never "confirmed": these are statements.
     *
     * @param Collection<int, StaffObservation> $rows
     * @param array<int, true> $conflicts
     * @return array{state: string, label: string, detail: string}
     */
    public static function outcome(Collection $rows, array $conflicts): array
    {
        if ($rows->isEmpty()) {
            return ['state' => 'none', 'label' => 'Unknown: no staff report', 'detail' => 'No staff observation has been recorded.'];
        }
        $kinds = $rows->pluck('kind')->unique()->values();
        if ($conflicts !== []) {
            return ['state' => 'conflict', 'label' => 'Conflicting staff reports',
                'detail' => 'Staff reports disagree: ' . $kinds->map(fn ($k) => self::label($k))->implode('; ') . '. All are kept.'];
        }
        if ($kinds->all() === ['unable_to_verify']) {
            return ['state' => 'unknown', 'label' => 'Unknown: staff unable to verify',
                'detail' => sprintf('%d staff report%s: unable to verify.', $rows->count(), $rows->count() === 1 ? '' : 's')];
        }

        return ['state' => 'reported', 'label' => $kinds->reject(fn ($k) => $k === 'unable_to_verify')->map(fn ($k) => self::label($k))->implode('; '),
            'detail' => sprintf('%d staff report%s, not verified by the system.', $rows->count(), $rows->count() === 1 ? '' : 's')];
    }

    /**
     * @param Collection<int, StaffObservation> $rows
     * @return array<int, true> ids of observations that disagree with another one about an overlapping scope
     */
    public static function conflicts(Collection $rows): array
    {
        $out = [];
        $overlap = fn ($a, $b) => self::meets($a->station_id, $b->station_id) && self::meets($a->sales_line_snapshot_id, $b->sales_line_snapshot_id)
            && self::meets($a->source_order_id, $b->source_order_id) && (int) $a->quinos_sales_id === (int) $b->quinos_sales_id;
        foreach (self::CONFLICTS as [$x, $y]) {
            foreach ($rows->where('kind', $x) as $a) {
                foreach ($rows->where('kind', $y) as $b) {
                    if ($overlap($a, $b)) {
                        $out[(int) $a->id] = $out[(int) $b->id] = true;
                    }
                }
            }
        }

        return $out;
    }

    /** One line: what, where. */
    public static function describe(StaffObservation $o): string
    {
        $where = array_filter([$o->item_label, $o->station_label ? 'at ' . $o->station_label : null,
            $o->quinos_kitchen_order_id ? 'kitchen order ' . $o->quinos_kitchen_order_id : null]);

        return self::label($o->kind) . ($where ? ' (' . implode(', ', $where) . ')' : ' (whole bill)') . '.' . ($o->note ? ' Note: ' . $o->note : '');
    }

    private static function meets(mixed $a, mixed $b): bool
    {
        return $a === null || $b === null || (int) $a === (int) $b;
    }
}
