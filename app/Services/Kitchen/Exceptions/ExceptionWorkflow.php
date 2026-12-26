<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionNote;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Matching\KitchenLineMatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Staff actions on exceptions and incidents (exception-management.md, 7.2 and 7.4).
 *
 * Every action that changes an exception names the version the person saw. If someone else
 * (or the system) changed the exception in the meantime, the action is refused with
 * StaleExceptionVersion and nothing is written: two supervisors can never overwrite each other.
 * Notes and events are append-only. Each action is also written to staff_audit_logs.
 * A parent's decision never changes its children.
 */
final class ExceptionWorkflow
{
    public const PERM_VIEW = 'kitchen.exceptions.view';
    public const PERM_WORK = 'kitchen.exceptions.work';
    public const PERM_DECIDE = 'kitchen.exceptions.decide';

    public function __construct(private readonly ExceptionRecorder $recorder, private readonly KitchenLineMatcher $matcher)
    {
    }

    /**
     * @param int|null $reportsSeen Phase 6E.4B.1: the newest staff observation id the person saw on the page (0: none). A
     *                              closure (resolve or reject) is refused when a newer one was recorded since, or when it
     *                              is null while observations exist, so a report is never closed over unseen.
     */
    public function transition(int $id, int $version, string $to, StaffUser $actor, ?string $reason = null, ?string $resolutionCode = null, ?int $reportsSeen = null): ExceptionCase
    {
        $rule = ExceptionCatalogue::TRANSITIONS[$to] ?? null;
        if ($rule === null) {
            throw ValidationException::withMessages(['status' => 'This status cannot be set by hand.']);
        }
        [$from, $level, $reasonRequired] = $rule;
        $this->authorise($actor, $level === 'decide' ? self::PERM_DECIDE : self::PERM_WORK);
        $reason = trim((string) $reason) === '' ? null : trim((string) $reason);

        if ($to === 'resolved') {
            if (! isset(ExceptionCatalogue::RESOLUTION_REASONS[$resolutionCode ?? ''])) {
                throw ValidationException::withMessages(['resolution_code' => 'Choose a resolution reason.']);
            }
            if (in_array($resolutionCode, ExceptionCatalogue::RETIRED_RESOLUTIONS, true)) {
                throw ValidationException::withMessages(['resolution_code' => 'Cannot determine is no longer offered. Use Inconclusive: insufficient evidence.']);
            }
            if ($reason === null && in_array($resolutionCode, ExceptionCatalogue::NOTE_REQUIRED_REASONS, true)) {
                throw ValidationException::withMessages(['reason' => 'A note is required for this resolution reason.']);
            }
            // phase5-implementation.md 8: "recovered" needs a linked attempt with a real (never simulated) handoff, a staff
            // receipt statement and a supervisor's recorded confirmation of operational recovery. Never an assumption.
            if ($resolutionCode === 'recovered' && ! (\App\Services\Kitchen\Recovery\RecoveryService::tablesReady()
                && \App\Models\Kitchen\RecoveryAttempt::query()->where('exception_id', $id)->whereNotNull('receipt_reported_at')
                    ->whereIn('handoff_channel', \App\Services\Kitchen\Recovery\RecoveryService::REAL_CHANNELS)
                    ->whereIn('id', \App\Models\Kitchen\RecoveryEvent::query()->where('event', 'operational_recovery_confirmed')->select('attempt_id'))->exists())) {
                throw ValidationException::withMessages(['resolution_code' => 'Resolve as recovered from the Recovery Centre: it needs a real handoff, a staff receipt statement and your confirmation of operational recovery.']);
            }
        } elseif ($reasonRequired && $reason === null) {
            throw ValidationException::withMessages(['reason' => $to === 'open' ? 'Reopening needs a reason.' : 'A reason is required.']);
        }

        return $this->change($id, $version, function (ExceptionCase $ex, string $now) use ($from, $to, $actor, $reason, $resolutionCode, $reportsSeen) {
            if (! in_array($ex->status, $from, true)) {
                throw ValidationException::withMessages(['status' => sprintf('%s cannot move from %s to %s.', $ex->reference,
                    ExceptionCatalogue::STATUSES[$ex->status] ?? $ex->status, ExceptionCatalogue::STATUSES[$to])]);
            }
            $bills = $ex->quinos_sales_id ? [(int) $ex->quinos_sales_id] : [];
            // Phase 6E.4B.1: a closure names the newest staff observation its page showed. A newer one, or a closure from a
            // page that showed none while some exist (a page from before the feature, or one without the marker), is refused.
            $latest = in_array($to, ['resolved', 'rejected'], true) ? StaffObservations::latestId($bills) : 0;
            if ($latest > 0 && $reportsSeen === null) {
                throw ValidationException::withMessages(['status' => 'Staff observations exist for this bill that this page did not show. Reload the page, review them, then close again.']);
            }
            if ($latest > 0 && $latest > $reportsSeen) {
                throw ValidationException::withMessages(['status' => 'A staff observation was recorded after you opened this page. Review it, then close again.']);
            }
            $old = $ex->status;
            $changes = ['status' => $to];
            if ($to === 'investigating' && $ex->assigned_to === null) {
                $changes['assigned_to'] = $actor->id;
            }
            if (in_array($to, ['confirmed', 'rejected', 'resolved'], true)) {
                $changes += ['decided_by' => $actor->id, 'decided_at' => $now];
            }
            if ($to === 'resolved' || $to === 'rejected') {
                $changes += ['resolution_code' => $to === 'resolved' ? $resolutionCode : 'rejected', 'resolution_note' => $reason,
                    'recurrence_reviewed' => true];
            }
            if ($to === 'open') {
                $changes += ['resolution_code' => null, 'resolution_note' => null, 'auto_cleared_at' => null, 'recurrence_reviewed' => true];
            }
            $ex->forceFill($changes);
            $detail = $to === 'resolved' ? (ExceptionCatalogue::RESOLUTION_REASONS[$resolutionCode] . ($reason ? ' — ' . $reason : '')) : $reason;
            if ($to === 'resolved' && ExceptionCatalogue::RESOLUTION_FACETS[$resolutionCode] === 'undetermined') {
                // Phase 6E.4B.1 (Part A): the four facts as they stood when the investigation was closed without a determination.
                $findings = \App\Models\Kitchen\ExceptionFinding::query()->where('exception_id', $ex->id)->where('source_kind', '!=', 'staff_statement')->whereNull('superseded_by_id')->get();
                $obs = app(StaffObservations::class)->forBills($bills, $actor);
                $detail = app(InvestigationOutcome::class)->auditLine($ex, $findings, $obs['outcome'], (string) $resolutionCode, $reason);
            }
            $this->recorder->event($ex, $to === 'open' ? 'reopened' : 'status_changed', $old, $to, $detail, $now, $actor->id);
            if (isset($changes['assigned_to'])) {
                $this->recorder->event($ex, 'assigned', null, $actor->name, 'Taken when investigation started.', $now, $actor->id);
            }

            return sprintf('%s: %s → %s%s', $ex->reference, ExceptionCatalogue::STATUSES[$old], ExceptionCatalogue::STATUSES[$to],
                $detail ? ' (' . mb_strimwidth($detail, 0, 120, '…') . ')' : '');
        }, $actor, $to === 'open' ? 'reopen' : 'status');
    }

    public function assign(int $id, int $version, ?int $assigneeId, StaffUser $actor): ExceptionCase
    {
        $this->authorise($actor, self::PERM_WORK);
        $assignee = $assigneeId === null ? null : StaffUser::query()->where('is_active', true)->find($assigneeId);
        if ($assigneeId !== null && $assignee === null) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose an active staff member.']);
        }

        return $this->change($id, $version, function (ExceptionCase $ex, string $now) use ($assignee, $actor) {
            if (in_array($ex->status, ExceptionCatalogue::CLOSED, true)) {
                throw ValidationException::withMessages(['assigned_to' => 'A closed exception cannot be assigned. Reopen it first.']);
            }
            $old = $ex->assignee?->name;
            $ex->assigned_to = $assignee?->id;
            $this->recorder->event($ex, 'assigned', $old, $assignee?->name, $assignee === null ? 'Unassigned.' : null, $now, $actor->id);

            return sprintf('%s: assigned to %s', $ex->reference, $assignee?->name ?? 'nobody');
        }, $actor, 'assign');
    }

    /** Self-assign; an Open exception moves to Investigating. */
    public function take(int $id, int $version, StaffUser $actor): ExceptionCase
    {
        $this->authorise($actor, self::PERM_WORK);

        return $this->change($id, $version, function (ExceptionCase $ex, string $now) use ($actor) {
            if (in_array($ex->status, ExceptionCatalogue::CLOSED, true)) {
                throw ValidationException::withMessages(['status' => 'A closed exception cannot be taken. Reopen it first.']);
            }
            $old = $ex->assignee?->name;
            $ex->assigned_to = $actor->id;
            $this->recorder->event($ex, 'assigned', $old, $actor->name, 'Taken.', $now, $actor->id);
            if ($ex->status === 'open') {
                $ex->status = 'investigating';
                $this->recorder->event($ex, 'status_changed', 'open', 'investigating', null, $now, $actor->id);
            }

            return sprintf('%s: taken by %s', $ex->reference, $actor->name);
        }, $actor, 'take');
    }

    public function reviewRecurrence(int $id, int $version, StaffUser $actor): ExceptionCase
    {
        $this->authorise($actor, self::PERM_DECIDE);

        return $this->change($id, $version, function (ExceptionCase $ex, string $now) use ($actor) {
            if ($ex->recurred_at === null || $ex->recurrence_reviewed) {
                throw ValidationException::withMessages(['status' => 'There is no recurrence to review.']);
            }
            $ex->recurrence_reviewed = true;
            $this->recorder->event($ex, 'recurrence_reviewed', null, null, 'Kept ' . ExceptionCatalogue::STATUSES[$ex->status] . '.', $now, $actor->id);

            return sprintf('%s: recurrence reviewed, kept %s', $ex->reference, ExceptionCatalogue::STATUSES[$ex->status]);
        }, $actor, 'recurrence');
    }

    /** Append-only note. A correction is a new note that names the note it corrects. */
    public function note(int $id, string $body, StaffUser $actor, ?int $correctsNoteId = null): ExceptionNote
    {
        $this->authorise($actor, self::PERM_WORK);
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Write a note.']);
        }

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($id, $body, $actor, $correctsNoteId) {
            $ex = ExceptionCase::query()->lockForUpdate()->findOrFail($id);
            if ($correctsNoteId !== null && ! ExceptionNote::query()->where('exception_id', $ex->id)->whereKey($correctsNoteId)->exists()) {
                throw ValidationException::withMessages(['corrects_note_id' => 'The corrected note does not belong to this exception.']);
            }
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $note = ExceptionNote::query()->create(['exception_id' => $ex->id, 'author_id' => $actor->id, 'body' => mb_substr($body, 0, 5000),
                'corrects_note_id' => $correctsNoteId, 'created_at' => $now]);
            $this->recorder->event($ex, 'note_added', null, $correctsNoteId ? 'corrects note #' . $correctsNoteId : null, mb_strimwidth($body, 0, 200, '…'), $now, $actor->id);
            $this->audit($actor, $ex, 'note', sprintf('%s: note added%s', $ex->reference, $correctsNoteId ? " (corrects note #{$correctsNoteId})" : ''));

            return $note;
        });
    }

    /**
     * Supervisor decision on a kitchen match: confirm a sales line for a kitchen line (an existing
     * link or one of the ambiguous candidates), or reject an existing link. The matcher keeps the
     * decision; the bill is matched again from the local snapshots straight away.
     */
    public function decideLink(int $id, int $version, int $sourceLineId, int $salesLineSnapshotId, string $decision, StaffUser $actor, ?string $reason): ExceptionCase
    {
        $this->authorise($actor, self::PERM_DECIDE);
        if (! in_array($decision, ['confirmed', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose confirm or reject.']);
        }
        $bills = [];
        $ex = $this->change($id, $version, function (ExceptionCase $ex, string $now) use ($sourceLineId, $salesLineSnapshotId, $decision, $actor, $reason, &$bills) {
            $k = SourceLine::query()->findOrFail($sourceLineId);
            $s = SalesLineSnapshot::query()->findOrFail($salesLineSnapshotId);
            $candidates = array_map('intval', (array) $k->match_candidates);
            $link = LineLink::query()->where('source_line_id', $k->id)->where('sales_line_snapshot_id', $s->id)->where('link_kind', '!=', 'modifier')->first();
            if ($link === null && ! ($decision === 'confirmed' && in_array((int) $s->quinos_sales_line_id, $candidates, true))) {
                throw ValidationException::withMessages(['decision' => 'This sales line is neither linked to nor a candidate for the kitchen line.']);
            }
            if ($decision === 'confirmed') {
                LineLink::query()->where('source_line_id', $k->id)->where('state', 'confirmed')->where('link_kind', '!=', 'modifier')
                    ->where('sales_line_snapshot_id', '!=', $s->id)->update(['state' => 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => $now]);
            }
            $link ??= new LineLink(['source_line_id' => $k->id, 'sales_line_snapshot_id' => $s->id,
                'link_kind' => (float) $s->quantity < 0 ? 'void' : 'item', 'pass' => 1, 'confidence' => 'low', 'interchangeable' => false,
                'quantity_matches' => abs((float) ($k->quantity_sent ?? 0) - (float) $s->quantity) < 1e-9,
                'criteria' => ['held' => ['supervisor_decision'], 'notes' => ['chosen_from_candidates']],
                'rule_version' => (int) config('kitchen.matching.rule_version', 1)]);
            $link->forceFill(['state' => $decision, 'reviewed_by' => $actor->id, 'reviewed_at' => $now])->save();
            $bills = array_values(array_filter([(int) $k->order?->quinos_sales_id_at_send, (int) $s->quinos_sales_id, (int) $s->quinos_sales_id_first_seen]));
            $what = sprintf('kitchen line %d ↔ sales line %d %s', $k->quinos_kitchen_order_line_id, $s->quinos_sales_line_id, $decision);
            $this->recorder->event($ex, 'link_' . $decision, null, $what, $reason, $now, $actor->id);

            return $ex->reference . ': ' . $what . ($reason ? " ({$reason})" : '');
        }, $actor, 'link');
        $this->matcher->matchBills($bills);

        return $ex;
    }

    /** May this person work on ('work') or decide ('decide') exceptions? */
    public static function canAct(StaffUser $user, string $level): bool
    {
        return $user->hasAccess($level === 'decide' ? self::PERM_DECIDE : self::PERM_WORK);
    }

    private function authorise(StaffUser $actor, string $permission): void
    {
        abort_unless($actor->hasAccess($permission), 403);
    }

    /** @param callable(ExceptionCase, string): string $apply returns the audit description */
    private function change(int $id, int $version, callable $apply, StaffUser $actor, string $action): ExceptionCase
    {
        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($id, $version, $apply, $actor, $action) {
            $ex = ExceptionCase::query()->lockForUpdate()->findOrFail($id);
            if ((int) $ex->version !== $version) {
                throw new StaleExceptionVersion($ex);
            }
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $description = $apply($ex, $now);
            $dirty = $ex->getDirty();
            $updated = ExceptionCase::query()->whereKey($ex->id)->where('version', $version)
                ->update($dirty + ['version' => $version + 1, 'updated_at' => $now]);
            if ($updated !== 1) {
                throw new StaleExceptionVersion($ex);   // rolls back the events written above
            }
            $this->audit($actor, $ex, $action, $description);

            return ExceptionCase::query()->findOrFail($ex->id);
        });
    }

    private function audit(StaffUser $actor, ExceptionCase $ex, string $action, string $description): void
    {
        StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id,
            'action' => ($ex->isIncident() ? 'kitchen_incident.' : 'kitchen_exception.') . $action,
            'description' => mb_substr($description, 0, 500)]);
    }
}
