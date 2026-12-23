<?php

namespace App\Services\Kitchen\Service;

use App\Models\Kitchen\ServiceEvent;
use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Quantity;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Collection, service, handover, returns and supervisor decisions (phase6b-implementation.md,
 * sections 4-8 and 11). Application database only: nothing is written to Quinos, nothing is printed,
 * and nothing here is ever inferred from payment, bill closure, elapsed time, source cleanup or a
 * Quinos bump: every change is a staff action.
 *
 * One request is ONE transaction, all or nothing: if any selected item is refused (stale screen,
 * quantity no longer available, cancellation, review), nothing at all is saved and every item says
 * why. Lock order, always the same: the items' station work items (by id), then their EXISTING service
 * lines (by primary key), so two requests never wait for each other in a cycle. No locking read is ever
 * made for a service line that does not exist yet: on MariaDB/MySQL (REPEATABLE READ) that read takes a
 * gap lock, and two first collections inserting into the same gap deadlock, even for different items
 * (found by the Phase 6B MariaDB run, section 20). Every writer of an item's service record holds its
 * work-item locks, so the work items serialise the item, and a new service line is simply inserted
 * (its unique source line key still refuses a second one). Inside the locks the coordination is computed
 * again from the current records, and each item must still match the fingerprint the screen showed:
 * a stale selection never collects newly cancelled, changed or already collected portions. The
 * (service line, request id) key makes a repeated request (a double tap, a mobile retry after a
 * reconnect) a recognised duplicate, never a second collection. Events are append-only.
 *
 * Contention (section 21.1, ServiceTransaction): each attempt waits at most 2 s for a lock (a SESSION setting, restored
 * afterwards), at most 2 attempts inside a 5 s budget, and only after a confirmed full rollback; then "busy" (nothing saved,
 * the same request id kept, so a retry is safe). A failure at or after the commit is never retried: the request id is
 * looked up instead ("applied, reconciled" or "unknown_outcome", which the screen checks again read-only via outcome()).
 *
 * Refusals say WHY (phase6b-implementation.md, section 20), and no confirmation checkbox ever passes a
 * cancellation, quantity, permission or destination rule:
 *  stale                 the screen was out of date (cause "changed"), or what it asked for was already
 *                        recorded by someone else (cause "already_recorded"): refresh and decide again
 *  source_stale          collection from Quinos is stale: new collection, redelivery and review decisions are
 *                        blocked. Food that already left the pass can be recorded as PROVISIONAL (already_taken
 *                        + a note): it opens a supervisor review and stays labelled provisional
 *  source_uncertain      the item or its order is under review (missing kitchen record, identity, quantities)
 *  cancellation_conflict a cancellation is recorded, not yet confirmed at the station, or arrived after collection
 *  destination_conflict  the bill moved (again) or its movement is uncertain
 * Serving, handing over or returning food already collected is allowed while the source is stale: it is
 * recorded as provisional evidence, never presented as confirmed.
 */
final class ServiceActions
{
    public const ACTIONS = ['collect', 'serve', 'handover', 'serve_direct', 'return', 'release', 'withdraw', 'problem', 'incorrect_delivery', 'complaint', 'correct', 'resolve'];

    /** Actions that may name several items in one request. */
    public const BULK = ['collect', 'serve', 'handover', 'serve_direct'];

    /** Supervisor decisions: never from a shared screen, the decision maker is recorded. */
    public const DECISIONS = ['release', 'withdraw', 'correct', 'resolve'];

    /** Decisions that depend on current Quinos evidence (cancellations, bill movements): blocked while it is stale. */
    public const NEEDS_CURRENT_SOURCE = ['release', 'resolve'];

    /** Reason length for the supervisor direct-service override and an uncertain destination decision. */
    public const OVERRIDE_REASON_MIN = 10;

    public const PROBLEM_KINDS = ['guest_not_at_table' => 'Guest not at the table', 'table_unclear' => 'Table or destination unclear',
        'item_problem' => 'Problem with the item', 'other' => 'Other'];

    public const RETURN_REASONS = ['wrong_table' => 'Wrong table or guest', 'guest_absent' => 'Guest not there', 'item_problem' => 'Problem with the item',
        'not_ordered' => 'Guest says not ordered', 'cancelled' => 'Cancelled', 'other' => 'Other'];

    private const EVENT = ['collect' => 'collected', 'serve' => 'served', 'handover' => 'handed_over', 'serve_direct' => 'served_direct', 'return' => 'returned',
        'release' => 'return_released', 'withdraw' => 'return_withdrawn', 'problem' => 'problem_reported', 'incorrect_delivery' => 'incorrect_delivery',
        'complaint' => 'guest_complaint', 'correct' => 'corrected', 'resolve' => 'review_resolved'];

    public function __construct(private readonly ServiceLedger $ledger, private readonly Coordination $coordination, private readonly MonitorFeed $monitor)
    {
    }

    /**
     * @param list<array{line: int, version?: ?int, fingerprint?: ?string, quantity?: ?float, destination_table?: ?string}> $items
     * @param array<string, mixed> $opt handler_id, reason, kind, from_holder, target, confirmations (checked_at_pass, direct_confirmed,
     *                                  fit_to_deliver, settle_excess), resolve_review, settle_excess, already_taken
     * @return array{result: string, applied: int, results: list<array<string, mixed>>, message?: string}
     */
    public function act(StaffUser $staff, ServiceAccess $access, string $action, array $items, array $opt, string $requestId, string $via, string $now): array
    {
        $requestId = mb_substr($requestId, 0, 64);
        $ids = [];
        foreach ($items as $i) {
            $ids[(int) $i['line']] = $i;
        }
        ksort($ids);
        $refuse = fn (string $result, string $message) => ['result' => 'refused', 'applied' => 0, 'message' => $message,
            'results' => array_map(static fn ($id) => ['line' => $id, 'result' => $result, 'message' => $message], array_keys($ids))];

        if (! in_array($action, self::ACTIONS, true)) {
            return $refuse('unknown_action', 'Unknown action.');
        }
        if ($ids === [] || (count($ids) > 1 && ! in_array($action, self::BULK, true))) {
            return $refuse('invalid', count($ids) > 1 ? 'This action is for one item at a time.' : 'Choose at least one item.');
        }
        if (count($ids) > 60) {
            return $refuse('invalid', 'At most 60 items per request.');
        }
        if (! $access->can($action)) {
            return $refuse('not_permitted', 'You do not have permission for this action.');
        }
        $handler = $this->handler($staff, $access, $action, $opt);
        if (isset($handler['result'])) {
            return $refuse($handler['result'], $handler['message']);
        }
        if ($problem = $this->reasonProblem($action, $opt, $handler)) {
            return $refuse('reason_required', $problem);
        }
        $this->reason = $this->storedReason($action, $opt);

        $lines = SourceLine::query()->whereIn('id', array_keys($ids))->get(['id', 'source_order_id', 'row_hash'])->keyBy('id');
        $orderIds = $lines->pluck('source_order_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $nowC = Carbon::parse($now);
        $provisional = in_array($this->monitor->health($nowC)['collector']['state'], ['stale', 'unavailable'], true);

        $conn = DB::connection((string) config('kitchen.app_connection'));
        $outer = $conn->transactionLevel();
        $started = microtime(true);
        $lineIds = array_keys($ids);

        // Contention policy (ServiceTransaction, phase6b-implementation.md 21.1). The request id never changes between
        // attempts, so whatever happens a repeat is recognised and nothing is saved twice.
        return ServiceTransaction::withLockWait($conn, function (callable $applyLockWait) use ($conn, $outer, $started, $lineIds,
            $staff, $access, $action, $ids, $opt, $handler, $lines, $orderIds, $provisional, $requestId, $via, $now) {
            $wait = ServiceTransaction::lockWaitSeconds();
            $retried = [];   // what each earlier attempt failed on (reported, so contention is never invisible)
            for ($attempt = 1; ; $attempt++) {
                $bodyDone = false;
                try {
                    $applyLockWait();

                    $r = $conn->transaction(function () use (&$bodyDone, $staff, $access, $action, $ids, $opt, $handler, $lines, $orderIds, $provisional, $requestId, $via, $now) {
                        $r = $this->attempt($staff, $access, $action, $ids, $opt, $handler, $lines, $orderIds, $provisional, $requestId, $via, $now);
                        $bodyDone = true;

                        return $r;
                    });

                    return $retried === [] ? $r : $r + ['retried' => $retried];
                } catch (ServiceRefused $r) {
                    return $retried === [] ? $r->response : $r->response + ['retried' => $retried];   // a refusal is a rollback by design: nothing was saved, and it says why
                } catch (\Throwable $ex) {
                    if ($bodyDone) {
                        // The failure came at or after the commit: the outcome is uncertain. Never retried.
                        return $this->reconcile($conn, $outer, $lineIds, $requestId, $ex) + ($retried === [] ? [] : ['retried' => $retried]);
                    }
                    $kind = $ex instanceof QueryException || $ex instanceof \PDOException ? ServiceTransaction::classify($ex) : ServiceTransaction::OTHER;
                    if ($kind === ServiceTransaction::OTHER) {
                        throw $ex;
                    }
                    if ($outer > 0) {
                        throw $ex;   // inside an enclosing transaction: never retried here, the caller owns the rollback
                    }
                    if ($kind === ServiceTransaction::CONNECTION_LOST || ! ServiceTransaction::rolledBack($conn, $outer)) {
                        // Before the commit was sent nothing can be saved; but the session is gone, or the rollback is not
                        // confirmed: closed, never retried. Busy, with the same request id kept for a safe retry.
                        ServiceTransaction::closeOpenTransaction($conn, $outer);

                        return $this->busy($lineIds, $kind, $attempt, $started) + ($retried === [] ? [] : ['retried' => $retried]);
                    }
                    if ($kind === ServiceTransaction::CONFLICT && ($dup = $this->duplicate($lineIds, $requestId))) {
                        return $dup + ['retried' => [...$retried, $kind]];   // the unique (service line, request id) key caught a concurrent repeat of this request
                    }
                    $elapsed = microtime(true) - $started;
                    if ($attempt >= ServiceTransaction::maxAttempts() || $elapsed + $wait + 0.25 > ServiceTransaction::budgetSeconds()) {
                        return $this->busy($lineIds, $kind, $attempt, $started) + ($retried === [] ? [] : ['retried' => $retried]);
                    }
                    $retried[] = $kind;
                    // Deadlock, lock timeout or a first-collection race: the whole attempt was rolled back (confirmed above),
                    // so it is recomputed from scratch with the same request id.
                    usleep(random_int(20000, 60000));
                }
            }
        });
    }

    /**
     * Busy: another request held the items longer than the lock wait (or a deadlock, twice), so NOTHING was saved.
     * The screen keeps the same request id: a retry is safe and can never save twice.
     */
    private function busy(array $lineIds, string $kind, int $attempts, float $started): array
    {
        $message = $kind === ServiceTransaction::CONNECTION_LOST
            ? 'The database connection was interrupted before saving: nothing was saved. Try again.'
            : 'Someone else is updating these items right now: nothing was saved. Try again in a moment.';

        return ['result' => 'busy', 'applied' => 0, 'message' => $message, 'reason' => $kind, 'attempts' => $attempts,
            'waited_ms' => (int) round((microtime(true) - $started) * 1000), 'retry_safe' => true,
            'results' => array_map(static fn ($id) => ['line' => $id, 'result' => 'busy', 'message' => $message], $lineIds)];
    }

    /**
     * The database failed at or after the commit, so whether the request was saved is not known from the error.
     * Never retried: the request id is looked up instead. Found means it was saved (applied, reconciled); not found
     * (or the lookup failed too) is reported as an unknown outcome, and the screen checks again with the same id.
     */
    private function reconcile(\Illuminate\Database\Connection $conn, int $outer, array $lineIds, string $requestId, \Throwable $ex): array
    {
        if ($outer > 0) {
            throw $ex;   // inside an enclosing transaction nothing was committed by us: the caller decides
        }
        ServiceTransaction::closeOpenTransaction($conn, $outer);
        try {
            $found = $this->duplicate($lineIds, $requestId);
        } catch (\Throwable) {
            $found = null;
        }
        if ($found) {
            return ['result' => 'applied', 'reconciled' => true, 'applied' => count($found['results']),
                'message' => 'Saved. (The connection dropped while confirming; the record was found.)',
                'results' => array_map(static fn ($r) => ['result' => 'applied'] + $r, $found['results'])];
        }
        $message = 'The database stopped responding while saving: it could not be confirmed whether this was saved. Checking again is safe.';

        return ['result' => 'unknown_outcome', 'applied' => 0, 'message' => $message, 'retry_safe' => true,
            'results' => array_map(static fn ($id) => ['line' => $id, 'result' => 'unknown_outcome', 'message' => $message], $lineIds)];
    }

    /**
     * Read-only reconciliation of an earlier request: was a request with this id saved for these items?
     * Never writes and never retries anything.
     *
     * @return array{result: string, results: list<array<string, mixed>>}
     */
    public function outcome(array $lineIds, string $requestId): array
    {
        $lineIds = array_values(array_unique(array_map('intval', $lineIds)));
        $found = $this->duplicate($lineIds, mb_substr($requestId, 0, 64));
        if ($found) {
            return ['result' => 'applied', 'message' => 'Saved: the request was found.',
                'results' => array_map(static fn ($r) => ['result' => 'applied'] + $r, $found['results'])];
        }

        return ['result' => 'not_saved', 'message' => 'Not saved: no record of this request. It can be sent again safely.',
            'results' => array_map(static fn ($id) => ['line' => $id, 'result' => 'not_saved'], $lineIds)];
    }

    private function attempt(StaffUser $staff, ServiceAccess $access, string $action, array $ids, array $opt, array $handler, $lines, array $orderIds,
        bool $provisional, string $requestId, string $via, string $now): array
    {
        // Lock order: the station work items by id, then the existing service lines by primary key (class docblock).
        // No consistent read comes before this lock, so the transaction's snapshot is taken after it and sees every
        // service record committed by a request that held these locks before us.
        WorkItem::query()->whereIn('source_line_id', array_keys($ids))->orderBy('id')->lockForUpdate()->get(['id']);
        if ($dup = $this->duplicate(array_keys($ids), $requestId)) {
            return $dup;
        }
        $service = ServiceLedger::lockExisting(array_keys($ids));

        $groups = $this->coordination->groups($orderIds, $now, null);
        $where = [];
        foreach ($groups as $g) {
            foreach ($g['items'] as $i) {
                $where[$i['source_line_id']] = [$g, $i];
            }
        }
        $holdings = ServiceLedger::holdings(array_values(array_map(static fn ($l) => (int) $l->id, $service)));
        $scope = $access->allStations() ? null : $access->stationIds();
        $current = $this->ledger->currentMode();

        $plans = [];
        $results = [];
        $refused = false;
        foreach ($ids as $lineId => $req) {
            if (! isset($where[$lineId]) || ! $lines->has($lineId)) {
                $results[$lineId] = ['line' => $lineId, 'result' => 'not_found', 'message' => 'Not an item of an order on the pass (a modifier follows its item).'];
                $refused = true;
                continue;
            }
            [$g, $item] = $where[$lineId];
            $line = $service[$lineId] ?? null;
            $p = $this->ledger->position($g, $item, $line, $scope, $provisional, $current, $line ? ($holdings[$line->id] ?? []) : []);
            // Scope first: an item outside the viewer's stations is never described (not even who handled it last).
            if (! $p['in_scope']) {
                $results[$lineId] = ['line' => $lineId, 'result' => 'outside_scope', 'message' => ServiceLedger::GATE_LABELS['outside_scope']];
                $refused = true;
                continue;
            }
            $stale = (isset($req['version']) && $req['version'] !== null && (int) $req['version'] !== $p['version'])
                || (($req['fingerprint'] ?? null) !== null && $req['fingerprint'] !== '' && ! hash_equals($p['fingerprint'], (string) $req['fingerprint']));
            if ($stale) {
                $results[$lineId] = $this->stale($lineId, $p, $line, $action, isset($req['version']) && $req['version'] !== null ? (int) $req['version'] : null);
                $refused = true;
                continue;
            }
            // Shared screen: the person named must be assigned to every station that prepares this item.
            if ($handler['basis'] === 'selected_on_shared_screen' && ! ServiceAccess::handlerCovers($handler['id'], $p['station_keys'])) {
                $results[$lineId] = ['line' => $lineId, 'result' => 'handler_not_at_station', 'message' => 'The selected person is not assigned to the station(s) preparing this item.'];
                $refused = true;
                continue;
            }
            $plan = $this->plan($action, $p, $g, $line, $req, $opt, $handler, $access);
            if (isset($plan['result'])) {
                $results[$lineId] = ['line' => $lineId] + $plan + ['state' => $p['state'], 'fingerprint' => $p['fingerprint'], 'version' => $p['version']];
                $refused = true;
                continue;
            }
            if ($p['source_evidence'] === 'stale') {
                $plan['details']['evidence'] = 'provisional';   // recorded while collection from Quinos was stale: never shown as confirmed
            }
            $plans[$lineId] = [$plan, $p, $g, $item, $line];
            $results[$lineId] = ['line' => $lineId, 'result' => 'ok'];
        }
        if ($refused) {
            foreach ($results as $lineId => $r) {
                if ($r['result'] === 'ok') {
                    $results[$lineId] = ['line' => $lineId, 'result' => 'not_applied', 'message' => 'Nothing was saved: another selected item was refused. Check the selection again.'];
                }
            }
            throw new ServiceRefused(['result' => 'refused', 'applied' => 0, 'results' => array_values($results),
                'message' => 'Nothing was saved. ' . (count($ids) > 1 ? 'Every selected item is listed with what changed.' : ($results[array_key_first($results)]['message'] ?? ''))]);
        }

        $applied = 0;
        $total = 0.0;
        foreach ($plans as $lineId => [$plan, $p, $g, $item, $line]) {
            $line = $this->apply($line, $plan, $p, $g, $item, $now);
            $event = $this->event($line, $plan, $p, $g, $item, $staff, $handler, $lines->get($lineId)?->row_hash, $requestId, $via, $now);
            $results[$lineId] = ['line' => $lineId, 'result' => $plan['ok'], 'event_id' => $event->id, 'quantity' => $plan['quantity'], 'version' => (int) $line->version]
                + (($plan['details']['evidence'] ?? null) === 'provisional' ? ['provisional' => true] : [])
                + (! empty($plan['details']['already_taken']) ? ['review_opened' => true] : []);
            $applied++;
            $total = Quantity::add($total, (float) ($plan['quantity'] ?? 0));
        }
        StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_service.' . $action,
            'description' => mb_substr(sprintf('%s: %d item(s)%s (%s, request %s)%s%s. Portal record only: Quinos unchanged.',
                ServiceEvent::LABELS[self::EVENT[$action]], $applied, Quantity::milli($total) > 0 ? ', ' . Quantity::show($total) . ' portion(s)' : '', $via, $requestId,
                $handler['id'] !== $staff->id ? sprintf(', handler staff #%d %s', $handler['id'], ServiceEvent::BASIS_LABELS[$handler['basis']]) : '',
                ($opt['reason'] ?? null) ? ' — reason: ' . trim((string) $opt['reason']) : ''), 0, 500)]);
        $overrides = array_filter($plans, static fn ($x) => ! empty($x[0]['details']['authorised_direct_service']));
        if ($overrides !== []) {   // the supervisor direct-service override has its own audit entry
            StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_service.direct_override',
                'description' => mb_substr(sprintf('Direct service of %d item(s) whose workflow is not direct (lines %s, request %s) — reason: %s. Portal record only.',
                    count($overrides), implode(',', array_keys($overrides)), $requestId, trim((string) ($opt['reason'] ?? ''))), 0, 500)]);
        }
        $provisional = array_filter($plans, static fn ($x) => ($x[0]['details']['evidence'] ?? null) === 'provisional') !== [];

        return ['result' => 'applied', 'applied' => $applied, 'results' => array_values($results)] + ($provisional ? ['provisional' => true,
            'message' => 'Saved as PROVISIONAL: collection from Quinos is stale, so this record is not verified against it.'] : []);
    }

    /** Who physically handled the food, and on what basis. @return array{id: int, basis: string}|array{result: string, message: string} */
    private function handler(StaffUser $staff, ServiceAccess $access, string $action, array $opt): array
    {
        $hid = isset($opt['handler_id']) && $opt['handler_id'] !== null && $opt['handler_id'] !== '' ? (int) $opt['handler_id'] : null;
        if (in_array($action, self::DECISIONS, true)) {
            if ($access->sharedScreen()) {
                return ['result' => 'not_on_shared_screen', 'message' => 'Supervisor decisions are made with a personal sign-in, not on a shared screen.'];
            }

            return ['id' => (int) $staff->id, 'basis' => 'supervisor_recorded'];
        }
        $perm = ServiceAccess::ACTION_PERMISSIONS[$action];
        if ($access->sharedScreen()) {
            // A shared screen is never the handler: the person handling the food is chosen from authorised station personnel
            // (the action's permission and an assignment to the screen's stations; each item's stations are checked again).
            if ($hid === null || $hid === (int) $staff->id) {
                return ['result' => 'handler_required', 'message' => 'Shared screen: choose who is handling the food.'];
            }
            if (! in_array($hid, array_column(ServiceAccess::handlers($action, $access->stationIds()), 'id'), true)) {
                return ['result' => 'handler_not_permitted', 'message' => 'The selected person is not authorised station staff for this action (permission and station assignment).'];
            }

            return ['id' => $hid, 'basis' => 'selected_on_shared_screen'];
        }
        if ($hid !== null && $hid !== (int) $staff->id) {
            if (! $access->supervisor()) {
                return ['result' => 'handler_not_self', 'message' => 'You can record only your own actions. A supervisor may record on behalf of someone (with a reason).'];
            }
            if (! ServiceAccess::holdsPermission($hid, $action)) {
                return ['result' => 'handler_not_permitted', 'message' => 'The selected person does not hold the permission for this action.'];
            }

            return ['id' => $hid, 'basis' => 'supervisor_recorded'];
        }
        if (! $access->has($perm) && ! $access->supervisor()) {
            return ['result' => 'not_permitted', 'message' => 'You do not have permission for this action.'];
        }

        return ['id' => (int) $staff->id, 'basis' => 'self_reported'];
    }

    private function reasonProblem(string $action, array $opt, array $handler): ?string
    {
        $reason = trim((string) ($opt['reason'] ?? ''));
        if ($action === 'return') {
            $kind = (string) ($opt['kind'] ?? '');
            if (! isset(self::RETURN_REASONS[$kind])) {
                return 'Choose why the item is returned.';
            }
            if ($kind === 'other' && mb_strlen($reason) < 3) {
                return 'Describe why the item is returned.';
            }
        }
        if (in_array($action, ['withdraw', 'incorrect_delivery', 'complaint', 'correct', 'resolve'], true) && mb_strlen($reason) < 3) {
            return 'A reason is required.';
        }
        if ($handler['basis'] === 'supervisor_recorded' && ! in_array($action, self::DECISIONS, true) && mb_strlen($reason) < 3) {
            return 'Recording on behalf of someone needs a reason.';
        }
        if ($action === 'problem' && ! isset(self::PROBLEM_KINDS[(string) ($opt['kind'] ?? '')])) {
            return 'Choose the kind of problem.';
        }

        return null;
    }

    /** What the action changes for one item, or why it is refused. @return array<string, mixed> */
    private function plan(string $action, array $p, array $g, ?ServiceLine $line, array $req, array $opt, array $handler, ServiceAccess $access): array
    {
        $q = isset($req['quantity']) && $req['quantity'] !== null ? Quantity::of((float) $req['quantity']) : null;
        if ($q !== null && Quantity::milli($q) <= 0) {
            return ['result' => 'invalid', 'message' => 'The quantity must be more than 0.'];
        }
        $confirmed = (array) ($opt['confirm'] ?? []);
        $mode = $p['mode'];
        $plan = ['action' => $action, 'event' => self::EVENT[$action], 'quantity' => null, 'set' => [], 'holdings' => [], 'confirmations' => [], 'details' => []];
        $reasonText = trim((string) ($opt['reason'] ?? ''));
        $sourceStale = $p['source_evidence'] === 'stale';
        if ($sourceStale && in_array($action, self::NEEDS_CURRENT_SOURCE, true)) {
            return ['result' => 'source_stale', 'message' => 'Collection from Quinos is stale: this decision needs current cancellations and bill movements. Try again when it is current.'];
        }

        switch ($action) {
            case 'collect':
            case 'serve_direct':
                if ($action === 'collect' && $mode === ServiceLine::MODE_DIRECT) {
                    return ['result' => 'wrong_workflow', 'message' => 'Direct service: this item is served straight from the station (use "Served directly").'];
                }
                if ($action === 'serve_direct' && $mode !== ServiceLine::MODE_DIRECT) {
                    // Supervisor direct-service override: OFF by default, its own permission, personal sign-in, reason, own audit entry.
                    if (! $access->canDirectOverride() || $handler['basis'] === 'selected_on_shared_screen') {
                        return ['result' => 'wrong_workflow', 'message' => ServicePolicy::LABELS[$mode] . ': collect it first (direct service of this item is not enabled).'];
                    }
                    if (mb_strlen($reasonText) < self::OVERRIDE_REASON_MIN) {
                        return ['result' => 'reason_required', 'message' => 'Direct service of a ' . mb_strtolower(ServicePolicy::LABELS[$mode]) . ' item needs a reason of at least ' . self::OVERRIDE_REASON_MIN . ' characters.'];
                    }
                }
                // Known conflicts first: never passed by a confirmation.
                if ($p['cancel_after'] !== null) {
                    return ['result' => 'cancellation_conflict', 'message' => 'A cancellation reached this item after portions left the pass: a supervisor reviews it before more leaves.'];
                }
                if ($p['issues'] !== []) {
                    return ['result' => 'supervisor_review', 'message' => 'This item needs a supervisor review before more of it leaves the pass.'];
                }
                $taken = false;
                if ($p['gate'] !== null && isset(ServiceLedger::GATE_RESULTS[$p['gate']])) {
                    $why = ServiceLedger::GATE_RESULTS[$p['gate']];
                    if ($why !== 'source_stale') {
                        return ['result' => $why, 'message' => $p['gate_label']];
                    }
                    // Stale source evidence blocks new collection. Food that already left the pass is recorded as provisional
                    // evidence with a note, and opens a supervisor review: never a normal (verified) collection.
                    if (empty($opt['already_taken'])) {
                        return ['result' => 'source_stale', 'message' => $p['gate_label'], 'record_as_taken' => true];
                    }
                    if (mb_strlen($reasonText) < 3) {
                        return ['result' => 'reason_required', 'message' => 'Describe what happened (who took the food, when): it is recorded as provisional for a supervisor.'];
                    }
                    $taken = true;
                }
                if (Quantity::milli($p['waiting']) <= 0) {
                    return ['result' => 'nothing_to_collect', 'message' => $p['gate_label'] ?? 'Nothing is waiting for collection.'];
                }
                if ($action === 'serve_direct') {
                    if (empty($confirmed['direct_confirmed'])) {
                        return ['result' => 'confirmation_required', 'confirm' => 'direct_confirmed', 'message' => 'Confirm that the food was served directly to the guest.'];
                    }
                    $plan['confirmations']['direct_confirmed'] = true;
                }
                if ($p['gate'] !== null && ! $taken) {
                    $flag = ServiceLedger::CONFIRMABLE[$p['gate']] ?? null;
                    if ($flag === null) {
                        return ['result' => 'not_releasable', 'message' => $p['gate_label']];
                    }
                    if (empty($confirmed[$flag])) {
                        return ['result' => 'confirmation_required', 'confirm' => $flag, 'message' => $p['gate_label']];
                    }
                    $plan['confirmations'][$flag] = true;
                }
                if ($taken) {
                    $plan['details']['already_taken'] = true;
                    $plan['set']['needs_review'] = true;
                    $plan['set']['review_reason'] = mb_substr('Provisional: recorded as already ' . ($action === 'collect' ? 'taken' : 'served') . ' while collection from Quinos was stale — check against Quinos. ' . $reasonText, 0, 255);
                }
                $q ??= $p['waiting'];
                if (Quantity::cmp($q, $p['waiting']) > 0) {
                    return ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($p['waiting']) . ' portion(s) are waiting for collection.', 'available' => $p['waiting']];
                }
                $plan['quantity'] = $q;
                if ($action === 'collect') {
                    $plan['set'] += ['qty_collected' => Quantity::add($p['counters']['collected'], $q)];
                    $plan['holdings'] = [$handler['id'] => $q];
                    $plan['ok'] = Quantity::cmp($q, $p['waiting']) < 0 || Quantity::milli($p['not_ready']) > 0 ? 'partially_collected' : 'collected';
                } else {
                    $plan['set'] += ['qty_direct' => Quantity::add($p['counters']['direct'], $q)];
                    $plan['ok'] = 'served_direct';
                    if ($mode !== ServiceLine::MODE_DIRECT) {
                        $plan['details']['authorised_direct_service'] = true;
                    }
                }

                return $plan;

            case 'serve':
            case 'handover':
            case 'return':
                if ($action === 'serve' && $mode === ServiceLine::MODE_TAKEAWAY) {
                    return ['result' => 'wrong_workflow', 'message' => 'Takeaway: confirm the handover instead.'];
                }
                if ($action === 'handover' && $mode !== ServiceLine::MODE_TAKEAWAY) {
                    return ['result' => 'wrong_workflow', 'message' => ServicePolicy::LABELS[$mode] . ': confirm service instead (handover is for takeaway).'];
                }
                if (Quantity::milli($p['in_hand']) <= 0) {
                    return ['result' => 'nothing_in_hand', 'message' => 'Nothing collected is waiting to be ' . ($action === 'return' ? 'returned.' : 'served.')];
                }
                if ($action !== 'return' && $p['cancel_after'] !== null) {
                    return ['result' => 'cancellation_conflict', 'message' => 'A cancellation reached this item after it was collected: return it to the pass; a supervisor decides.'];
                }
                if ($action !== 'return' && $p['issues'] !== []) {
                    return ['result' => 'supervisor_review', 'message' => 'The recorded quantities need a supervisor review first.'];
                }
                [$take, $problem] = $this->take($p['holdings'], $handler['id'], $q, $opt['from_holder'] ?? null, $access);
                if ($problem !== null) {
                    return $problem;
                }
                $q = array_sum($take);
                $q = Quantity::of($q);
                if ($action !== 'return') {
                    $dest = $this->destination($g, $line, $req, $access, $handler, $reasonText);
                    if (isset($dest['result'])) {
                        return $dest;
                    }
                    $plan['details'] += $dest;
                    $plan['set'] = ['qty_served' => Quantity::add($p['counters']['served'], $q)];
                    $plan['ok'] = $action === 'handover' ? 'handed_over' : (Quantity::cmp(Quantity::add($p['served_total'], $q), $p['effective']) < 0 ? 'partially_served' : 'served');
                } else {
                    $plan['set'] = ['qty_returned' => Quantity::add($p['counters']['returned'], $q)];
                    $plan['ok'] = 'returned';
                    $plan['details']['return_reason'] = (string) ($opt['kind'] ?? 'other');
                }
                $plan['quantity'] = $q;
                $plan['holdings'] = array_map(static fn ($v) => -$v, $take);

                return $plan;

            case 'release':
            case 'withdraw':
                if (Quantity::milli($p['return_pending']) <= 0) {
                    return ['result' => 'nothing_returned', 'message' => 'No returned portions are awaiting a decision.'];
                }
                $q ??= $p['return_pending'];
                if (Quantity::cmp($q, $p['return_pending']) > 0) {
                    return ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($p['return_pending']) . ' returned portion(s) await a decision.', 'available' => $p['return_pending']];
                }
                if ($action === 'release') {
                    if (in_array($p['gate'], ['cancelled', 'cancellation_pending', 'under_review', 'group_review', 'not_counted'], true) || $p['cancel_after'] !== null) {
                        return ['result' => in_array($p['gate'], ['under_review', 'group_review'], true) && $p['cancel_after'] === null ? 'source_uncertain' : 'cancellation_conflict',
                            'message' => 'The item is cancelled or under review: it cannot be delivered again (withdraw the return instead).'];
                    }
                    if (empty($confirmed['fit_to_deliver'])) {
                        return ['result' => 'confirmation_required', 'confirm' => 'fit_to_deliver', 'message' => 'Confirm at the pass that the returned food may be delivered again.'];
                    }
                    $plan['confirmations']['fit_to_deliver'] = true;
                    $plan['set'] = ['qty_released' => Quantity::add($p['counters']['released'], $q)];
                    $plan['ok'] = 'return_released';
                } else {
                    // Withdrawn: leaves the delivery queue for good. Not redelivered, no waste or inventory record, no replacement
                    // kitchen work: the guest's original incident (the return and any problem reported) stays linked and visible.
                    $plan['set'] = ['qty_withdrawn' => Quantity::add($p['counters']['withdrawn'], $q)];
                    $plan['ok'] = 'return_withdrawn';
                    $plan['details']['incident_event_ids'] = $line ? ServiceEvent::query()->where('service_line_id', $line->id)
                        ->whereIn('event', ['returned', 'problem_reported', 'incorrect_delivery', 'guest_complaint'])->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
                    $plan['details']['not_redelivered'] = true;
                }
                $plan['quantity'] = $q;

                return $plan;

            case 'problem':
                if (Quantity::milli($p['in_hand']) <= 0 && Quantity::milli($p['waiting']) <= 0 && Quantity::milli($p['served_total']) <= 0) {
                    return ['result' => 'nothing_to_report', 'message' => 'This item is not ready, collected or served.'];
                }
                $plan['ok'] = 'problem_reported';
                $plan['details']['kind'] = (string) $opt['kind'];

                return $plan;

            case 'incorrect_delivery':
            case 'complaint':
                if (Quantity::milli($p['served_total']) <= 0) {
                    return ['result' => 'not_served', 'message' => 'Nothing was recorded as served: return it to the pass instead.'];
                }
                if ($q !== null && Quantity::cmp($q, $p['served_total']) > 0) {
                    return ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($p['served_total']) . ' portion(s) were recorded as served.'];
                }
                $plan['quantity'] = $q;
                $plan['set'] = ['needs_review' => true, 'review_reason' => mb_substr(($action === 'complaint' ? 'Guest complaint: ' : 'Incorrect delivery reported: ') . trim((string) $opt['reason']), 0, 255)];
                $plan['ok'] = $action === 'complaint' ? 'guest_complaint' : 'incorrect_delivery';

                return $plan;

            case 'resolve':
                $excess = (float) $p['cancel_excess'];
                if (! ($line?->needs_review) && $p['cancel_after'] === null) {
                    return ['result' => 'nothing_to_resolve', 'message' => 'No supervisor review is open on this item.'];
                }
                $plan['set'] = ['needs_review' => false, 'review_reason' => null];
                if ($p['cancel_after'] !== null) {
                    if (empty($opt['settle_excess']) && empty($confirmed['settle_excess'])) {   // given on its own or with the other confirmations
                        return ['result' => 'confirmation_required', 'confirm' => 'settle_excess', 'message' => 'Confirm that the portions beyond the active quantity were reviewed.'];
                    }
                    $plan['set']['qty_settled_excess'] = Quantity::of($excess);
                    $plan['details']['settled'] = ['cancel_after' => $p['cancel_after'], 'excess' => $excess];
                }
                $plan['details']['review_reason_before'] = $line?->review_reason;
                $plan['ok'] = 'review_resolved';

                return $plan;

            case 'correct':
                return $this->correction($p, $line, $opt, $handler);
        }

        return ['result' => 'unknown_action', 'message' => 'Unknown action.'];
    }

    /**
     * Which holders' portions a service or return takes: the chosen holder, else the handler's own first, then (only for someone
     * who may act on other people's deliveries) the others in the order they collected.
     *
     * @return array{0: array<int, float>, 1: ?array<string, mixed>}
     */
    private function take(array $holdings, int $handler, ?float $q, mixed $fromHolder, ServiceAccess $access): array
    {
        $others = $access->seesOthers();
        $order = [];
        if ($fromHolder !== null && $fromHolder !== '') {
            $fh = (int) $fromHolder;
            if (! isset($holdings[$fh])) {
                return [[], ['result' => 'holder_changed', 'message' => 'That person no longer holds any of this item.']];
            }
            if ($fh !== $handler && ! $others) {
                return [[], ['result' => 'not_yours', 'message' => 'These portions were collected by someone else.']];
            }
            $order = [$fh];
        } else {
            if (isset($holdings[$handler])) {
                $order[] = $handler;
            }
            if ($others) {
                foreach (array_keys($holdings) as $h) {
                    if ($h !== $handler) {
                        $order[] = $h;
                    }
                }
            }
        }
        $available = 0.0;
        foreach ($order as $h) {
            $available = Quantity::add($available, $holdings[$h]);
        }
        if (Quantity::milli($available) <= 0) {
            return [[], ['result' => 'not_yours', 'message' => 'Nothing of this item is in your hands (it was collected by someone else).']];
        }
        $q ??= $available;
        if (Quantity::cmp($q, $available) > 0) {
            return [[], ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($available) . ' collected portion(s) are available to you.', 'available' => $available]];
        }
        $take = [];
        $left = $q;
        foreach ($order as $h) {
            if (Quantity::milli($left) <= 0) {
                break;
            }
            $t = min($holdings[$h], $left);
            $take[$h] = Quantity::of($t);
            $left = Quantity::sub($left, $t);
        }

        return [$take, null];
    }

    /**
     * Where the food goes now compared with where it was collected for. Never redirected on an uncertain relationship,
     * never passed with a checkbox: after a reliable table change the person names the table it was served at
     * (destination_table, per item), and it must be the bill's table NOW (a stale screen or a second move refuses).
     * An uncertain movement is decided only by a supervisor with a personal sign-in, naming the table and a reason.
     */
    private function destination(array $g, ?ServiceLine $line, array $req, ServiceAccess $access, array $handler, string $reason): array
    {
        $now = trim((string) ($g['table']['now'] ?? $g['table']['at_send'] ?? ''));
        $chosen = trim((string) ($req['destination_table'] ?? ''));
        $collectedFor = $line ? ServiceEvent::query()->where('service_line_id', $line->id)->where('event', 'collected')->orderByDesc('id')->value('table_at_action') : null;
        $collectedFor = trim((string) $collectedFor);
        if ($g['bill']['moved'] === 'uncertain') {
            if (! $access->supervisor() || $access->sharedScreen() || $handler['basis'] === 'selected_on_shared_screen') {
                return ['result' => 'destination_conflict', 'message' => 'The bill movement is uncertain: return it to the pass, or a supervisor (personal sign-in) records where it was served. Nothing is redirected automatically.'];
            }
            if ($chosen === '' || mb_strlen($reason) < self::OVERRIDE_REASON_MIN) {
                return ['result' => 'destination_required', 'confirm' => 'destination_table', 'table_now' => $now ?: null, 'table_at_collection' => $collectedFor ?: null,
                    'message' => 'The bill movement is uncertain: name the table it was served at and give a reason of at least ' . self::OVERRIDE_REASON_MIN . ' characters.'];
            }

            return array_filter(['table_at_collection' => $collectedFor ?: null, 'served_at_table' => mb_substr($chosen, 0, 40), 'destination_decided_by_supervisor' => true, 'bill_movement' => 'uncertain']);
        }
        $changed = $collectedFor !== '' && $now !== '' && mb_strtolower($collectedFor) !== mb_strtolower($now);
        if (! $changed) {
            if ($chosen !== '' && $now !== '' && mb_strtolower($chosen) !== mb_strtolower($now)) {
                return ['result' => 'destination_conflict', 'table_now' => $now, 'message' => "The bill is at table {$now}, not {$chosen}. Nothing was saved: check where the guest is."];
            }

            return array_filter(['table_at_collection' => $collectedFor ?: null]);
        }
        if ($chosen === '') {
            return ['result' => 'destination_changed', 'confirm' => 'destination_table', 'table_at_collection' => $collectedFor, 'table_now' => $now,
                'message' => "Collected for table {$collectedFor}; the bill is now at table {$now}. Confirm it was served at table {$now}."];
        }
        if (mb_strtolower($chosen) !== mb_strtolower($now)) {
            return ['result' => 'destination_conflict', 'table_at_collection' => $collectedFor, 'table_now' => $now,
                'message' => "The bill is now at table {$now}, not {$chosen} (it moved again, or the food went elsewhere). Nothing was saved: check where the guest is, or return it to the pass."];
        }

        return ['table_at_collection' => $collectedFor, 'destination_changed' => true, 'served_at_table' => $now];
    }

    /** Supervisor correction of the recorded quantities: never deletes or rewrites an event. */
    private function correction(array $p, ?ServiceLine $line, array $opt, array $handler): array
    {
        if ($line === null) {
            return ['result' => 'nothing_to_correct', 'message' => 'Nothing is recorded for this item yet.'];
        }
        $t = (array) ($opt['target'] ?? []);
        $keys = ['collected', 'served', 'direct', 'returned', 'released', 'withdrawn'];
        $new = [];
        foreach ($keys as $k) {
            $v = $t[$k] ?? $p['counters'][$k];
            if (! is_numeric($v) || Quantity::milli((float) $v) < 0) {
                return ['result' => 'invalid', 'message' => 'Quantities must be 0 or more.'];
            }
            $new[$k] = Quantity::of((float) $v);
        }
        $problem = match (true) {
            Quantity::cmp(Quantity::add($new['served'], $new['returned']), $new['collected']) > 0 => 'Served plus returned cannot exceed collected.',
            Quantity::cmp(Quantity::add($new['released'], $new['withdrawn']), $new['returned']) > 0 => 'Released plus withdrawn cannot exceed returned.',
            array_filter($keys, static fn ($k) => Quantity::cmp($new[$k], $p['counters'][$k]) !== 0) === [] => 'Nothing changes.',
            default => null,
        };
        if ($problem !== null) {
            return ['result' => 'invalid', 'message' => $problem];
        }
        $inHandBefore = (float) $p['in_hand'];
        $inHandAfter = Quantity::sub(Quantity::sub($new['collected'], $new['served']), $new['returned']);
        $delta = Quantity::sub($inHandAfter, $inHandBefore);
        $holdings = [];
        if (Quantity::milli($delta) > 0) {
            $holder = isset($opt['holder_id']) && $opt['holder_id'] ? (int) $opt['holder_id'] : $handler['id'];
            $holdings[$holder] = $delta;
        } elseif (Quantity::milli($delta) < 0) {
            $left = -$delta;
            foreach ($p['holdings'] as $h => $q) {
                if (Quantity::milli($left) <= 0) {
                    break;
                }
                $t2 = min($q, $left);
                $holdings[$h] = -Quantity::of($t2);
                $left = Quantity::sub($left, $t2);
            }
        }
        $set = ['qty_collected' => $new['collected'], 'qty_served' => $new['served'], 'qty_direct' => $new['direct'], 'qty_returned' => $new['returned'],
            'qty_released' => $new['released'], 'qty_withdrawn' => $new['withdrawn']];
        if (! empty($opt['resolve_review'])) {
            $set += ['needs_review' => false, 'review_reason' => null];
        }

        return ['action' => 'correct', 'event' => 'corrected', 'quantity' => null, 'set' => $set, 'holdings' => $holdings, 'confirmations' => [],
            'details' => ['before' => $p['counters'], 'after' => $new, 'review_resolved' => ! empty($opt['resolve_review'])], 'ok' => 'corrected'];
    }

    private function apply(?ServiceLine $line, array $plan, array $p, array $g, array $item, string $now): ServiceLine
    {
        $first = $plan['action'] === 'collect' ? ['first_collected_at' => $line?->first_collected_at?->format('Y-m-d H:i:s') ?? $now] : [];
        if ($line === null) {
            // First service action on the item: the row is created with the workflow in force for it now, fixed from here on.
            return ServiceLine::query()->create($plan['set'] + $first + [
                'source_line_id' => $p['source_line_id'], 'source_order_id' => $g['send']['id'], 'quinos_sales_id_at_send' => $g['bill']['original'],
                'service_mode' => $p['mode'], 'service_basis' => $p['mode_basis'], 'workflow_version' => ServiceLine::WORKFLOW_VERSION,
                'last_event_at' => $now, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $n = ServiceLine::query()->whereKey($line->id)->where('version', $line->version)
            ->update($plan['set'] + $first + ['last_event_at' => $now, 'version' => DB::raw('version + 1'), 'updated_at' => $now]);
        if ($n !== 1) {
            throw new ServiceRefused(['result' => 'refused', 'applied' => 0, 'message' => 'Changed by someone else at the same moment. Nothing was saved; check again.',
                'results' => [['line' => $p['source_line_id'], 'result' => 'stale', 'message' => 'Changed at the same moment by someone else.']]]);
        }

        return ServiceLine::query()->findOrFail($line->id);
    }

    private function event(ServiceLine $line, array $plan, array $p, array $g, array $item, StaffUser $staff, array $handler, ?string $rowHash,
        string $requestId, string $via, string $now): ServiceEvent
    {
        $corrects = $plan['event'] === 'corrected' ? ServiceEvent::query()->where('service_line_id', $line->id)->orderByDesc('id')->value('id') : null;

        return ServiceEvent::query()->create([
            'service_line_id' => $line->id, 'event' => $plan['event'], 'quantity' => $plan['quantity'],
            'actor_staff_id' => $staff->id, 'handler_staff_id' => $handler['id'], 'handler_basis' => $handler['basis'],
            'station_keys' => mb_substr(implode(',', $p['station_keys']), 0, 100), 'source_order_id' => $g['send']['id'],
            'bill_at_send' => $g['bill']['original'], 'bill_at_action' => $g['bill']['current'],
            'table_at_send' => $g['table']['at_send'] !== null ? mb_substr((string) $g['table']['at_send'], 0, 40) : null,
            'table_at_action' => ($g['table']['now'] ?? $g['table']['at_send']) !== null ? mb_substr((string) ($g['table']['now'] ?? $g['table']['at_send']), 0, 40) : null,
            'service_mode' => $line->service_mode, 'workflow_version' => $line->workflow_version,
            'source_version' => $rowHash !== null ? mb_substr($rowHash, 0, 64) : null,
            'request_id' => $requestId, 'reason' => $this->reason,
            'corrects_event_id' => $corrects, 'created_at' => $now,
            'details' => array_filter([
                'via' => $via, 'version_before' => $p['version'], 'fingerprint' => $p['fingerprint'], 'state_before' => $p['state'], 'group_state' => $g['state'],
                'group_key' => $g['key'], 'send_seq' => $g['send']['seq'], 'order_no' => $g['send']['order_no'], 'description' => $item['description'],
                'effective' => $p['effective'], 'releasable' => $p['releasable'], 'waiting_before' => $p['waiting'], 'in_hand_before' => $p['in_hand'],
                'holdings' => $plan['holdings'] ?: null, 'confirmations' => $plan['confirmations'] ?: null, 'gate' => $p['gate'],
                'bill_moved' => $g['bill']['moved'], 'ready_at' => $g['done_at'] ?? $g['last_done_at'],
            ] + $plan['details'], static fn ($v) => $v !== null && $v !== []),
        ]);
    }

    /** The reason stored on every event of the current request. */
    private ?string $reason = null;

    private function storedReason(string $action, array $opt): ?string
    {
        $text = trim((string) ($opt['reason'] ?? ''));
        $kind = (string) ($opt['kind'] ?? '');
        $label = match ($action) {
            'return' => self::RETURN_REASONS[$kind] ?? null,
            'problem' => self::PROBLEM_KINDS[$kind] ?? null,
            default => null,
        };
        $r = $label !== null ? $label . ($text !== '' && $text !== $label ? ': ' . $text : '') : $text;

        return $r !== '' ? mb_substr($r, 0, 255) : null;
    }

    /** A request already applied (same request id on any of its items): report it, change nothing. */
    private function duplicate(array $sourceLineIds, string $requestId): ?array
    {
        $ids = ServiceLine::query()->whereIn('source_line_id', $sourceLineIds)->pluck('id', 'source_line_id');
        if ($ids->isEmpty()) {
            return null;
        }
        $events = ServiceEvent::query()->whereIn('service_line_id', $ids->values())->where('request_id', $requestId)->get(['id', 'service_line_id', 'event']);
        if ($events->isEmpty()) {
            return null;
        }
        $bySl = $ids->flip();

        return ['result' => 'duplicate', 'applied' => 0, 'message' => 'Already saved (repeated request): nothing was saved twice.',
            'results' => $events->map(fn ($e) => ['line' => (int) $bySl[$e->service_line_id], 'result' => 'duplicate', 'event' => $e->event, 'event_id' => $e->id])->values()->all()];
    }

    /**
     * The screen was out of date. Cause "already_recorded": what it asked for was recorded since (by someone else, or by
     * another request of the same person), so nothing of it is left to do; otherwise "changed".
     */
    private function stale(int $lineId, array $p, ?ServiceLine $line, string $action, ?int $shownVersion): array
    {
        $last = $line ? ServiceEvent::query()->with('handler:id,name')->where('service_line_id', $line->id)->orderByDesc('id')->first() : null;
        $by = $last?->handler?->name;
        $sameKind = $last !== null && $last->event === (self::EVENT[$action] ?? null);
        $left = match ($action) {
            'collect', 'serve_direct' => $p['waiting'], 'serve', 'handover', 'return' => $p['in_hand'], 'release', 'withdraw' => $p['return_pending'], default => 1.0,
        };
        $cause = $sameKind && ($shownVersion === null || $shownVersion < $p['version']) ? 'already_recorded' : 'changed';
        $what = ServiceEvent::LABELS[$last?->event ?? ''] ?? $last?->event;

        return ['line' => $lineId, 'result' => 'stale', 'cause' => $cause, 'state' => $p['state'], 'waiting' => $p['waiting'], 'in_hand' => $p['in_hand'], 'version' => $p['version'],
            'fingerprint' => $p['fingerprint'], 'by' => $by, 'at' => $last?->created_at?->toIso8601String(), 'nothing_left' => Quantity::milli((float) $left) <= 0,
            'message' => ($cause === 'already_recorded' ? 'Already recorded' : 'Changed since your screen refreshed') . ($by ? " ({$by}: {$what})" : '')
                . '. Now ' . mb_strtolower(ServiceLedger::STATE_LABELS[$p['state']]) . ', ' . Quantity::show($p['waiting']) . ' waiting for collection, '
                . Quantity::show($p['in_hand']) . ' in hand. Check and decide again.'];
    }
}
