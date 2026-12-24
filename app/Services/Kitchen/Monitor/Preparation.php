<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Station preparation progress (phase4-implementation.md, 2-3, 6). Application database only: nothing
 * is written to Quinos (no `completed`, no bump, no employee field) and readiness is a portal record,
 * not proof of anything Quinos or a printer did.
 *
 * Per work item (one kitchen line at one station), so a shared line progresses independently at each
 * station. Statuses: pending (awaiting acknowledgement) → acknowledged → preparing → ready.
 *  - Ordinary preparation needs an acknowledgement first. "Acknowledge and start" is a separate,
 *    explicit action (both permissions) and is audited as one combined step.
 *  - Quantities are portions (decimal-safe): an order of five may be 2 ready and 3 preparing. Started
 *    and ready never exceed the active quantity (sent, less confirmed voids).
 *  - Children (modifiers with their own kitchen line) and instruction lines follow their parent's
 *    status; they are never counted as portions of their own.
 *  - Every change is one transaction: an idempotency check on (work item, request id), an optimistic
 *    version check, a conditional update, then one append-only event. A repeated request changes
 *    nothing; a request based on an older screen is refused as stale and shows the current state.
 *  - Corrections (supervisor) need a reason, never delete or rewrite an event, and name the event
 *    they correct.
 */
final class Preparation
{
    public const ACTIONS = ['start', 'ack_start', 'ready', 'cancel_ack'];

    private const EVENT = ['start' => 'preparation_started', 'ack_start' => 'acknowledged_and_started', 'cancel_ack' => 'cancel_acknowledged'];

    public function __construct(private readonly KitchenSettings $settings)
    {
    }

    /**
     * @param list<array{id: int, version?: ?int}> $items the items the screen showed, with the versions it showed
     * @return array{results: list<array<string, mixed>>, applied: int}
     */
    public function act(StaffUser $staff, StationAccess $access, string $action, array $items, ?float $quantity, string $requestId, string $via, string $now): array
    {
        $versions = [];
        foreach ($items as $i) {
            $versions[(int) $i['id']] = isset($i['version']) ? (int) $i['version'] : null;
        }
        $requested = WorkItem::query()->whereIn('id', array_keys($versions))->get()->keyBy('id');
        $groups = WorkItemGroups::expand($requested);
        $members = collect($groups)->flatten(1);
        $lines = SourceLine::query()->whereIn('id', $members->pluck('source_line_id')->merge($requested->pluck('source_line_id'))->unique())->get()->keyBy('id');
        $evidence = SourceEvidence::forLines($lines);
        $single = count($versions) === 1;

        $results = [];
        $applied = 0;
        foreach ($versions as $id => $version) {
            $w = $requested->get($id);
            if ($w === null) {
                $results[] = ['work_item_id' => $id, 'result' => 'not_found'];
                continue;
            }
            $sid = (int) $w->station_key;
            $allowed = match ($action) {
                'ack_start' => $access->canAt('acknowledge', $sid) && $access->canAt('start', $sid),
                default => $access->canAt($action, $sid),
            };
            if (! $allowed) {
                $results[] = ['work_item_id' => $id, 'result' => 'not_permitted'];
                continue;
            }
            // The item's own workflow mode (Phase 5A): a station switched to acknowledgement only keeps its started work finishable.
            if ($w->observationOnly(fn (int $station): string => $this->settings->workflowMode($station))) {
                $results[] = ['work_item_id' => $id, 'result' => 'observation_only', 'message' => 'This station is in observation only: no workflow is recorded here.'];
                continue;
            }
            if ($action !== 'cancel_ack' && $w->resolveMode(fn (int $station): string => $this->settings->workflowMode($station))['mode'] !== WorkItem::MODE_PREPARATION) {
                $results[] = ['work_item_id' => $id, 'result' => 'not_tracking', 'message' => 'This item records acknowledgement only (the workflow of its station when it was created).'];
                continue;
            }
            $r = $this->one($staff, $access, $action, $w, $version, $single ? $quantity : null, $groups[$id] ?? [$w], $evidence, $lines, $requestId, $via, $now);
            $applied += (int) ($r['applied'] ?? false);
            unset($r['applied']);
            $results[] = $r;
        }
        if ($applied > 0) {
            StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_monitor.' . $action,
                'description' => mb_substr(sprintf('%s: %d kitchen item(s) on the Live Kitchen Monitor (%s, request %s)%s. Portal record only: Quinos unchanged.',
                    ['start' => 'Preparation started', 'ack_start' => 'Acknowledged and started in one step', 'ready' => 'Marked ready',
                        'cancel_ack' => 'Cancellation confirmed'][$action], $applied, $via, $requestId,
                    $quantity !== null && $single ? ', quantity ' . Quantity::show($quantity) : ''), 0, 500)]);
        }

        return ['results' => $results, 'applied' => $applied];
    }

    /** @param list<WorkItem> $group the item first, then the lines that follow it */
    private function one(StaffUser $staff, StationAccess $access, string $action, WorkItem $w, ?int $expected, ?float $quantity, array $group,
        array $evidence, Collection $lines, string $requestId, string $via, string $now): array
    {
        $db = DB::connection((string) config('kitchen.app_connection'));
        try {
            return $db->transaction(function () use ($staff, $access, $action, $w, $expected, $quantity, $group, $evidence, $lines, $requestId, $via, $now) {
                if ($dup = $this->duplicate($w->id, $requestId)) {
                    return $dup;
                }
                $cur = WorkItem::query()->whereKey($w->id)->lockForUpdate()->first();
                if ($expected !== null && (int) $cur->version !== $expected) {
                    return $this->stale($cur);
                }
                $e = $evidence[$cur->source_line_id] ?? null;
                $active = $e['active'] ?? Quantity::of((float) $lines->get($cur->source_line_id)?->quantity_sent);
                if ($action !== 'cancel_ack' && Quantity::milli($active) <= 0) {
                    return ['work_item_id' => $cur->id, 'result' => 'cancelled', 'message' => 'Voided in Quinos: nothing to prepare.'];
                }
                if ($action !== 'cancel_ack' && $cur->cancel_notice === 'required') {
                    return ['work_item_id' => $cur->id, 'result' => 'cancel_notice_pending', 'message' => 'Confirm the cancellation notice first.'];
                }

                $sent = $e['sent'] ?? Quantity::of((float) $lines->get($cur->source_line_id)?->quantity_sent);
                $plan = $this->plan($action, $cur, $active, $sent, $quantity, $access);
                if (isset($plan['result'])) {
                    return ['work_item_id' => $cur->id] + $plan;
                }
                $n = WorkItem::query()->whereKey($cur->id)->where('version', $cur->version)
                    ->update($this->stamp($plan['set'], $staff, $now) + ['version' => DB::raw('version + 1'), 'updated_at' => $now]);
                if ($n !== 1) {
                    return $this->duplicate($cur->id, $requestId) ?? $this->stale(WorkItem::query()->find($cur->id));
                }
                $line = $lines->get($cur->source_line_id);
                $event = $this->event($cur, $plan, $staff, $line, $e, $requestId, $via, $now);
                foreach (array_slice($group, 1) as $f) {
                    $this->follow($f, $cur, $plan, $staff, $lines->get($f->source_line_id), $evidence[$f->source_line_id] ?? null, $requestId, $now);
                }

                return ['work_item_id' => $cur->id, 'result' => $plan['result_ok'], 'status' => $plan['set']['status'] ?? $cur->status,
                    'qty_started' => $plan['set']['qty_started'] ?? (float) $cur->qty_started, 'qty_ready' => $plan['set']['qty_ready'] ?? (float) $cur->qty_ready,
                    'event_id' => $event->id, 'applied' => true];
            });
        } catch (QueryException $ex) {
            // The unique (work item, request id) key caught a concurrent repeat of the same request.
            if ($dup = $this->duplicate($w->id, $requestId)) {
                return $dup;
            }
            throw $ex;
        }
    }

    /** What the action changes, or a refusal. @return array<string, mixed> */
    private function plan(string $action, WorkItem $cur, float $active, float $sent, ?float $quantity, StationAccess $access): array
    {
        $started = (float) $cur->qty_started;
        $ready = (float) $cur->qty_ready;
        $sid = (int) $cur->station_key;

        switch ($action) {
            case 'start':
                if ($cur->status === 'pending') {
                    return ['result' => 'not_acknowledged', 'message' => 'Acknowledge the item first (or use "Acknowledge and start").'];
                }
                $remaining = Quantity::sub($active, $started);
                if (Quantity::milli($remaining) <= 0) {
                    return ['result' => $cur->status === 'ready' ? 'already_ready' : 'nothing_to_start', 'message' => 'Every portion is already started.'];
                }
                $q = $quantity ?? $remaining;
                if (Quantity::cmp($q, $remaining) > 0) {
                    return ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($remaining) . ' portion(s) remain to start.', 'remaining' => $remaining];
                }

                return ['kind' => 'start', 'quantity' => $q, 'result_ok' => 'started', 'from' => $cur->status,
                    'set' => ['status' => 'preparing', 'qty_started' => Quantity::add($started, $q)] + $this->startStamp($cur)];

            case 'ack_start':
                if ($cur->status !== 'pending') {
                    return ['result' => 'not_pending', 'message' => 'Already acknowledged: use Start.'];
                }
                $q = $quantity ?? $active;
                if (Quantity::cmp($q, $active) > 0) {
                    return ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($active) . ' portion(s) are active.', 'remaining' => $active];
                }

                return ['kind' => 'ack_start', 'quantity' => $q, 'result_ok' => 'acknowledged_started', 'from' => 'pending',
                    'set' => ['status' => 'preparing', 'qty_started' => Quantity::add($started, $q), 'acknowledged_at' => '__NOW__', 'acknowledged_by' => '__STAFF__']
                        + $this->startStamp($cur)];

            case 'ready':
                if ($cur->status === 'pending') {
                    return ['result' => 'not_acknowledged', 'message' => 'Acknowledge the item first.'];
                }
                $remaining = Quantity::sub($active, $ready);
                if (Quantity::milli($remaining) <= 0) {
                    // Phase 6A refinement: a reduction left only ready portions on an open item. The station
                    // confirms it ready itself (a staff action, recorded); quantities and evidence are unchanged.
                    if (Readiness::of($cur, $active, $sent, true)['confirmation_outstanding']) {
                        if ($quantity !== null && Quantity::milli($quantity) > 0) {
                            return ['result' => 'quantity_exceeds', 'message' => 'Every required portion is already recorded ready: confirm without a quantity.', 'remaining' => 0.0];
                        }

                        return ['kind' => 'ready', 'quantity' => 0.0, 'result_ok' => 'ready', 'from' => $cur->status, 'full' => true, 'confirm' => true,
                            'set' => ['status' => 'ready', 'ready_at' => '__NOW__', 'ready_by' => '__STAFF__']];
                    }

                    return ['result' => 'already_ready', 'message' => 'Every portion is already ready.'];
                }
                $q = $quantity ?? $remaining;
                if (Quantity::cmp($q, $remaining) > 0) {
                    return ['result' => 'quantity_exceeds', 'message' => 'Only ' . Quantity::show($remaining) . ' portion(s) remain to complete.', 'remaining' => $remaining];
                }
                $newReady = Quantity::add($ready, $q);
                $implicit = Quantity::sub($newReady, $started);
                if (Quantity::milli($implicit) > 0 && ! $access->canAt('start', $sid)) {
                    return ['result' => 'not_started', 'message' => 'Start these portions first.'];
                }
                $full = Quantity::cmp($newReady, $active) >= 0;
                $set = ['status' => $full ? 'ready' : 'preparing', 'qty_ready' => $newReady, 'qty_started' => Quantity::milli($implicit) > 0 ? $newReady : $started]
                    + ($cur->first_ready_at === null ? ['first_ready_at' => '__NOW__'] : [])
                    + ($full ? ['ready_at' => '__NOW__', 'ready_by' => '__STAFF__'] : [])
                    + (Quantity::milli($implicit) > 0 ? $this->startStamp($cur) : []);

                return ['kind' => 'ready', 'quantity' => $q, 'result_ok' => $full ? 'ready' : 'partially_ready', 'from' => $cur->status,
                    'implicit_start' => Quantity::milli($implicit) > 0 ? $implicit : null, 'full' => $full, 'set' => $set];

            case 'cancel_ack':
                if ($cur->cancel_notice !== 'required') {
                    return ['result' => $cur->cancel_notice === 'acknowledged' ? 'already_confirmed' : 'nothing_to_confirm'];
                }

                return ['kind' => 'cancel_ack', 'quantity' => $cur->cancel_notice_qty, 'result_ok' => 'cancel_confirmed', 'from' => $cur->status,
                    'set' => ['cancel_notice' => 'acknowledged', 'cancel_ack_at' => '__NOW__', 'cancel_ack_by' => '__STAFF__']];
        }

        return ['result' => 'unknown_action'];
    }

    /** @return array<string, string> */
    private function startStamp(WorkItem $cur): array
    {
        return $cur->prep_started_at === null ? ['prep_started_at' => '__NOW__', 'prep_started_by' => '__STAFF__'] : [];
    }

    private function event(WorkItem $cur, array $plan, StaffUser $staff, ?SourceLine $line, ?array $e, string $requestId, string $via, string $now, array $extra = []): WorkItemEvent
    {
        $name = $plan['kind'] === 'ready' ? ($plan['full'] ? 'ready' : 'partially_ready') : self::EVENT[$plan['kind']];

        return WorkItemEvent::query()->create([
            'work_item_id' => $cur->id, 'event' => $name, 'station_id' => $cur->station_id, 'actor_id' => $staff->id, 'actor_type' => 'staff',
            'from_status' => $plan['from'], 'to_status' => $plan['set']['status'] ?? $cur->status, 'quantity' => $plan['quantity'],
            'source_version' => $line?->row_hash, 'request_id' => mb_substr($requestId, 0, 64), 'created_at' => $now,
            'source_snapshot' => self::snapshot($line, $e),
            'details' => $extra + array_filter([
                'via' => $via, 'version_before' => (int) $cur->version,
                'qty_started_before' => (float) $cur->qty_started, 'qty_ready_before' => (float) $cur->qty_ready,
                'qty_started_after' => $plan['set']['qty_started'] ?? null, 'qty_ready_after' => $plan['set']['qty_ready'] ?? null,
                'active_quantity' => $e['active'] ?? null, 'implicit_start' => $plan['implicit_start'] ?? null,
                'confirmed_after_reduction' => ($plan['confirm'] ?? false) ? true : null,
                'seconds_since_eligible' => $cur->eligible_at && $cur->eligible_at->format('Y-m-d H:i:s') <= $now ? (int) $cur->eligible_at->diffInSeconds($now, true) : null,
                'seconds_since_prep_start' => $cur->prep_started_at ? (int) $cur->prep_started_at->diffInSeconds($now, true) : null,
            ], static fn ($v) => $v !== null),
        ]);
    }

    /** A child or instruction line follows its parent's status; it is not a portion of its own. */
    private function follow(WorkItem $f, WorkItem $parent, array $plan, StaffUser $staff, ?SourceLine $line, ?array $e, string $requestId, string $now): void
    {
        if ($this->duplicate($f->id, $requestId) !== null) {
            return;
        }
        $f = WorkItem::query()->find($f->id);
        $active = $e['active'] ?? Quantity::of((float) $line?->quantity_sent);
        if ($plan['kind'] === 'cancel_ack') {
            if ($f->cancel_notice !== 'required') {
                return;
            }
            $set = $plan['set'];
        } else {
            if (Quantity::milli($active) <= 0 || $f->cancel_notice === 'required') {
                return;
            }
            if ($f->status === 'pending' && $plan['kind'] !== 'ack_start') {
                // A follower is acknowledged with its parent (Phase 3); if not, it is not moved past acknowledgement here.
                return;
            }
            $status = $plan['set']['status'];
            $set = ['status' => $status,
                'qty_started' => $status === 'acknowledged' ? 0 : $active,
                'qty_ready' => $status === 'ready' ? $active : 0.0]
                + array_intersect_key($plan['set'], array_flip(['acknowledged_at', 'acknowledged_by', 'ready_at', 'ready_by', 'first_ready_at']))
                + ($f->prep_started_at === null ? ['prep_started_at' => '__NOW__', 'prep_started_by' => '__STAFF__'] : []);
            if ($f->first_ready_at !== null) {
                unset($set['first_ready_at']);
            }
        }
        $n = WorkItem::query()->whereKey($f->id)->where('version', $f->version)
            ->update($this->stamp($set, $staff, $now) + ['version' => DB::raw('version + 1'), 'updated_at' => $now]);
        if ($n === 1) {
            $fp = ['kind' => $plan['kind'], 'full' => $plan['full'] ?? false, 'from' => $f->status, 'quantity' => null, 'set' => $set];
            $this->event($f, $fp, $staff, $line, $e, $requestId, 'with_item', $now, ['follows_work_item_id' => $parent->id]);
        }
    }

    /** Replace the __NOW__ / __STAFF__ placeholders. */
    private function stamp(array $set, StaffUser $staff, string $now): array
    {
        return array_map(static fn ($v) => $v === '__NOW__' ? $now : ($v === '__STAFF__' ? $staff->id : $v), $set);
    }

    // ── Supervisor corrections ───────────────────────────────────────────────────────

    /**
     * Reopen or correct one item's progress (kitchen.monitor.correct). The previous state stays in the
     * event history; nothing is deleted or rewritten. Acknowledgement itself is never undone.
     *
     * @param array{status: string, qty_started: float, qty_ready: float, resolve_review?: bool} $target
     */
    public function correct(StaffUser $staff, StationAccess $access, int $id, int $expected, array $target, string $reason, string $requestId, string $now): array
    {
        $w = WorkItem::query()->find($id);
        if ($w === null) {
            return ['work_item_id' => $id, 'result' => 'not_found'];
        }
        if (! $access->canAt('correct', (int) $w->station_key)) {
            return ['work_item_id' => $id, 'result' => 'not_permitted'];
        }
        if (mb_strlen(trim($reason)) < 5) {
            return ['work_item_id' => $id, 'result' => 'reason_required', 'message' => 'A reason of at least 5 characters is required.'];
        }
        $line = SourceLine::query()->find($w->source_line_id);
        $e = $line ? (SourceEvidence::forLines(collect([$line->id => $line]))[$line->id] ?? null) : null;
        $sent = Quantity::of((float) $line?->quantity_sent);
        $active = $e['active'] ?? $sent;
        $status = $target['status'];
        $started = Quantity::of($target['qty_started']);
        $ready = Quantity::of($target['qty_ready']);
        $problem = match (true) {
            ! in_array($status, ['acknowledged', 'preparing', 'ready'], true) => 'A correction sets Acknowledged, Preparing or Ready; acknowledgement is never undone.',
            Quantity::milli($ready) < 0 || Quantity::cmp($ready, $started) > 0 => 'Ready cannot exceed started.',
            Quantity::cmp($started, $sent) > 0 => 'Started cannot exceed the quantity sent (' . Quantity::show($sent) . ').',
            $status === 'acknowledged' && (Quantity::milli($started) > 0 || Quantity::milli($ready) > 0) => 'Acknowledged means nothing started: set the quantities to 0.',
            $status === 'preparing' && Quantity::milli($started) <= 0 => 'Preparing needs at least one started portion.',
            $status === 'preparing' && Quantity::milli($active) > 0 && Quantity::cmp($ready, $active) >= 0 => 'Every active portion is ready: choose Ready.',
            $status === 'ready' && Quantity::milli($ready) <= 0 => 'Ready needs at least one ready portion.',
            $status === 'ready' && Quantity::cmp($ready, $active) < 0 => 'Ready means every active portion (' . Quantity::show($active) . ') is ready.',
            default => null,
        };
        if ($problem !== null) {
            return ['work_item_id' => $id, 'result' => 'invalid', 'message' => $problem];
        }

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($staff, $w, $expected, $status, $started, $ready, $target, $reason, $requestId, $now, $line, $e) {
            if ($dup = $this->duplicate($w->id, $requestId)) {
                return $dup;
            }
            $cur = WorkItem::query()->whereKey($w->id)->lockForUpdate()->first();
            if ((int) $cur->version !== $expected) {
                return $this->stale($cur);
            }
            if ($cur->status === 'pending') {
                return ['work_item_id' => $cur->id, 'result' => 'not_acknowledged', 'message' => 'Nothing to correct: the item was never acknowledged.'];
            }
            $resolve = (bool) ($target['resolve_review'] ?? false);
            $set = ['status' => $status, 'qty_started' => $started, 'qty_ready' => $ready,
                'ready_at' => $status === 'ready' ? ($cur->ready_at?->format('Y-m-d H:i:s') ?? $now) : null,
                'ready_by' => $status === 'ready' ? ($cur->ready_by ?? $staff->id) : null]
                + (Quantity::milli($started) > 0 && $cur->prep_started_at === null ? ['prep_started_at' => $now, 'prep_started_by' => $staff->id] : [])
                + (Quantity::milli($ready) > 0 && $cur->first_ready_at === null ? ['first_ready_at' => $now] : [])
                + ($resolve ? ['needs_review' => false, 'review_reason' => null] : []);
            $n = WorkItem::query()->whereKey($cur->id)->where('version', $cur->version)->update($set + ['version' => DB::raw('version + 1'), 'updated_at' => $now]);
            if ($n !== 1) {
                return $this->stale(WorkItem::query()->find($cur->id));
            }
            $last = WorkItemEvent::query()->where('work_item_id', $cur->id)->where('actor_type', 'staff')->orderByDesc('id')->value('id');
            $reopen = $cur->status === 'ready' && $status !== 'ready';
            $event = WorkItemEvent::query()->create([
                'work_item_id' => $cur->id, 'event' => $reopen ? 'reopened' : 'corrected', 'station_id' => $cur->station_id, 'actor_id' => $staff->id,
                'actor_type' => 'staff', 'from_status' => $cur->status, 'to_status' => $status, 'quantity' => null, 'source_version' => $line?->row_hash,
                'reason' => mb_substr(trim($reason), 0, 255), 'corrects_event_id' => $last, 'request_id' => mb_substr($requestId, 0, 64), 'created_at' => $now,
                'source_snapshot' => self::snapshot($line, $e),
                'details' => ['before' => ['status' => $cur->status, 'qty_started' => (float) $cur->qty_started, 'qty_ready' => (float) $cur->qty_ready,
                    'ready_at' => $cur->ready_at?->format('Y-m-d H:i:s'), 'needs_review' => (bool) $cur->needs_review, 'review_reason' => $cur->review_reason],
                    'after' => ['status' => $status, 'qty_started' => $started, 'qty_ready' => $ready], 'review_resolved' => $resolve, 'version_before' => (int) $cur->version],
            ]);
            StaffAuditLog::query()->create(['actor_staff_user_id' => $staff->id, 'action' => 'kitchen_monitor.correct',
                'description' => mb_substr(sprintf('Kitchen work item #%d %s: %s %s/%s → %s %s/%s (%s)%s. Portal record only.', $cur->id, $reopen ? 'reopened' : 'corrected',
                    $cur->status, Quantity::show($cur->qty_ready), Quantity::show($cur->qty_started), $status, Quantity::show($ready), Quantity::show($started),
                    trim($reason), $resolve ? '; review resolved' : ''), 0, 500)]);

            return ['work_item_id' => $cur->id, 'result' => $reopen ? 'reopened' : 'corrected', 'status' => $status, 'event_id' => $event->id];
        });
    }

    // ── Screen receipts ──────────────────────────────────────────────────────────────

    /**
     * A station screen received these items (first time only). One stored timestamp per item, never
     * a row per poll; it does not change the version (it is not a staff action) and proves neither
     * acknowledgement nor printing.
     *
     * @param list<int> $ids
     */
    public function receipts(StaffUser $staff, StationAccess $access, array $ids, string $now): int
    {
        if ($ids === [] || $this->settings->get('monitor.screen_receipts') !== 1 || ! Acknowledgement::phase4()) {
            return 0;
        }

        return WorkItem::query()->whereIn('id', array_slice(array_values(array_unique(array_map('intval', $ids))), 0, 300))
            ->whereIn('station_key', $access->stationIds() ?: [-1])->whereNull('screen_seen_at')
            ->update(['screen_seen_at' => $now, 'screen_seen_by' => $staff->id]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function duplicate(int $workItemId, string $requestId): ?array
    {
        $ev = WorkItemEvent::query()->where('work_item_id', $workItemId)->where('request_id', mb_substr($requestId, 0, 64))->first();
        if ($ev === null) {
            return null;
        }
        $cur = WorkItem::query()->find($workItemId);

        return ['work_item_id' => $workItemId, 'result' => 'duplicate', 'event' => $ev->event, 'status' => $cur?->status, 'version' => (int) $cur?->version,
            'message' => 'Already saved (repeated request).'];
    }

    private function stale(?WorkItem $cur): array
    {
        if ($cur === null) {
            return ['result' => 'not_found'];
        }
        $last = WorkItemEvent::query()->where('work_item_id', $cur->id)->orderByDesc('id')->first();
        $by = $last?->actor_id ? StaffUser::query()->whereKey($last->actor_id)->value('name') : ($last?->actor_type === 'system' ? 'a Quinos change' : null);

        return ['work_item_id' => $cur->id, 'result' => 'stale', 'status' => $cur->status, 'version' => (int) $cur->version,
            'qty_started' => (float) $cur->qty_started, 'qty_ready' => (float) $cur->qty_ready, 'by' => $by,
            'at' => $last?->created_at ? Carbon::parse($last->created_at)->toIso8601String() : null,
            'message' => 'Changed since your screen refreshed' . ($by ? " (by {$by})" : '') . '. Nothing was saved; check the item again.'];
    }

    /** The kitchen line and its source evidence at the time of the action. */
    public static function snapshot(?SourceLine $line, ?array $e): ?array
    {
        if ($line === null) {
            return null;
        }

        return ['source_line_id' => $line->id, 'quinos_kitchen_order_line_id' => (int) $line->quinos_kitchen_order_line_id, 'description' => $line->description,
            'quantity_sent' => (float) $line->quantity_sent, 'active' => $e['active'] ?? null, 'void_state' => $e['void']['state'] ?? null,
            'quinos_quantity' => $e['quantity'] ?? null, 'void_quantity' => $e['void_quantity'] ?? null, 'moved' => $e['moved']['state'] ?? null,
            'source_created_at' => $line->source_created_at?->format('Y-m-d H:i:s'), 'source_completed_at' => $line->source_completed_at?->format('Y-m-d H:i:s'),
            'row_hash' => $line->row_hash, 'last_seen_at' => $line->last_seen_at?->format('Y-m-d H:i:s')];
    }
}
