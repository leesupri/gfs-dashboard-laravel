<?php

namespace App\Services\Kitchen\Recovery;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryAttemptLine;
use App\Models\Kitchen\RecoveryCase;
use App\Models\Kitchen\RecoveryEvent;
use App\Models\Kitchen\SourceOrder;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Monitor\StationAccess;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Recovery Management Centre lifecycle (phase5-implementation.md, 3-9). Application database only:
 * nothing here opens a Quinos connection, invokes a Quinos command, creates a Quinos order, changes a
 * kitchen work item or sends anything to a printer.
 *
 *   requested → under_review → authorised → document_generated → handed_off → outcome_unknown
 *        ↘ rejected   ↘ rejected     ↘ superseded (source changed)        ↘ receipt_reported → closed
 *
 * Every state change names the version the person saw (optimistic lock), carries a request id
 * (a repeated submission returns the stored result) and appends one RecoveryEvent with its evidence
 * class. Evidence is revalidated on authorisation, on document generation and on handoff; an
 * authorised document is frozen and never modified: if the evidence changed, the attempt is
 * superseded and a new request is needed. A handoff is never retried automatically.
 */
final class RecoveryService
{
    public const PERM_VIEW = 'kitchen.recovery.view';
    public const PERM_REQUEST = 'kitchen.recovery.request';
    public const PERM_REVIEW = 'kitchen.recovery.review';
    public const PERM_AUTHORISE = 'kitchen.recovery.authorise';
    public const PERM_HANDOFF = 'kitchen.recovery.handoff';
    public const PERM_CONFIRM = 'kitchen.recovery.confirm';
    /** Phase 5A: override the two-minute cooldown for overlapping lines (reason required, audited). Granted by hand only. */
    public const PERM_OVERRIDE = 'kitchen.recovery.override';

    public const STATUSES = [
        'requested' => 'Requested',
        'under_review' => 'Under review',
        'rejected' => 'Rejected',
        'authorised' => 'Authorised',
        'document_generated' => 'Document generated',
        'handed_off' => 'Handed off',
        'outcome_unknown' => 'Outcome unknown',
        'receipt_reported' => 'Physical receipt reported',
        'superseded' => 'Superseded (source changed)',
        'closed' => 'Closed',
    ];

    /** Attempts that are still on their way: a new overlapping request is refused. */
    public const ACTIVE = ['requested', 'under_review', 'authorised', 'document_generated'];

    /** The Quinos native reprint is the preferred method (first, and the default on the send page). */
    public const METHODS = [
        'quinos_reprint' => 'Quinos native reprint at the POS (preferred)',
        'portal_ticket' => 'GFS Portal recovery ticket',
    ];

    public const PREFERRED_METHOD = 'quinos_reprint';

    /** Handoff channels that can support an operational recovery. A simulated handoff never does. */
    public const REAL_CHANNELS = ['browser_dialog', 'quinos_pos'];

    public const REASONS = [
        'lost' => 'Ticket lost',
        'not_received' => 'Station reports the ticket never arrived',
        'illegible' => 'Ticket unreadable',
        'wrong_station' => 'Ticket printed at the wrong station',
        'printer_fault' => 'Printer jam or fault',
        'other' => 'Other',
    ];

    public function __construct(private readonly RecoveryEvidence $evidence, private readonly ExceptionWorkflow $exceptions)
    {
    }

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_recovery_attempts');
    }

    /** A supervisor (review or authorise) may act on any station; others only on stations they can view. */
    public static function inScope(StaffUser $actor, int $stationKey): bool
    {
        if ($actor->hasAccess(self::PERM_REVIEW) || $actor->hasAccess(self::PERM_AUTHORISE)) {
            return true;
        }

        return $stationKey > 0 && StationAccess::tablesReady() && (new StationAccess($actor))->canView($stationKey);
    }

    // ── Request ──────────────────────────────────────────────────────────────────────

    /**
     * @param list<int> $workItemIds top-level work items of this send at this station
     * @param array{method: string, reason_code: string, reason_text: string, preview_hash: string, repeat?: bool, exception_id?: int|null} $in
     */
    public function request(StaffUser $actor, SourceOrder $order, int $stationKey, array $workItemIds, array $in, string $requestId, string $now): RecoveryAttempt
    {
        $this->permit($actor, self::PERM_REQUEST);
        if (! self::inScope($actor, $stationKey)) {
            throw new RecoveryRefused('out_of_scope', 'You can request recovery only for stations you work at.', 403);
        }
        if (! isset(self::METHODS[$in['method'] ?? ''], self::REASONS[$in['reason_code'] ?? ''])) {
            throw new RecoveryRefused('invalid', 'Choose a recovery method and a reason.', 422);
        }
        $reason = trim((string) ($in['reason_text'] ?? ''));
        if (mb_strlen($reason) < 5) {
            throw new RecoveryRefused('invalid', 'Describe what happened (at least 5 characters).', 422);
        }
        $db = DB::connection((string) config('kitchen.app_connection'));

        return $db->transaction(function () use ($actor, $order, $stationKey, $workItemIds, $in, $reason, $requestId, $now) {
            // Requests for one send take turns on the send's own row (an existing row: a record lock, never a gap lock).
            // This must be the first statement: InnoDB fixes the transaction's snapshot at its first plain read, so
            // everything read below includes what an earlier request for this send committed while this one waited.
            SourceOrder::query()->whereKey($order->id)->lockForUpdate()->value('id');
            if ($dup = RecoveryAttempt::query()->where('request_id', $requestId)->first()) {
                return $dup;   // a repeated submission: the attempt already exists
            }
            $a = $this->evidence->assess($order, $stationKey, $workItemIds, $now);
            if (! $a['can_request']) {
                throw new RecoveryRefused('blocked', 'This recovery cannot be requested: ' . implode(' ', $this->blockTexts($a)), 409, ['blocks' => $this->blockTexts($a)]);
            }
            if (! hash_equals($a['hash'], (string) ($in['preview_hash'] ?? ''))) {
                throw new RecoveryRefused('stale_preview', 'The kitchen send, its source evidence or its preparation progress changed since your preview. Check the refreshed preview and submit again.', 409);
            }
            $case = $this->caseFor($order, $stationKey, $actor, $now);
            $selected = $a['selected'];

            // Overlapping requests still on their way are refused; earlier handed-off copies need an explicit repeat.
            $overlap = RecoveryAttempt::query()->where('case_id', $case->id)
                ->whereIn('id', RecoveryAttemptLine::query()->whereIn('work_item_id', $selected)->select('attempt_id'))->orderBy('id')->get();
            $active = $overlap->whereIn('status', self::ACTIVE);
            if ($active->isNotEmpty()) {
                throw new RecoveryRefused('overlapping', 'A recovery for these lines is already in progress: ' . $active->pluck('reference')->implode(', ')
                    . '. Continue that request instead of starting another.', 409, ['attempts' => $active->pluck('reference')->all()]);
            }
            $delivered = $overlap->filter(fn ($x) => $x->authorised_at !== null && $x->status !== 'superseded');
            $repeat = $delivered->isNotEmpty();
            $override = $repeat ? $this->cooldown($actor, $delivered, $in, $now) : null;
            if ($repeat && ! ($in['repeat'] ?? false)) {
                throw new RecoveryRefused('repeat_requires_confirmation', 'A recovery copy for these lines was already authorised or handed off: '
                    . $delivered->map(fn ($x) => $x->reference . ' (' . (self::STATUSES[$x->status] ?? $x->status) . ')')->implode(', ')
                    . '. A repeat needs a new reason and explicit authorisation.', 409, ['attempts' => $delivered->pluck('reference')->all()]);
            }
            if ($repeat && $delivered->contains(fn ($x) => mb_strtolower(trim($x->reason_text)) === mb_strtolower($reason))) {
                throw new RecoveryRefused('repeat_reason', 'A repeat needs a new reason: describe why the earlier copy did not resolve it.', 422);
            }
            if (($in['exception_id'] ?? null) !== null && ! ExceptionCase::query()->whereKey($in['exception_id'])->exists()) {
                throw new RecoveryRefused('invalid', 'The linked exception or incident does not exist.', 422);
            }
            $reviews = $a['review_reasons'] + ($repeat ? ['repeat' => RecoveryEvidence::REVIEWS['repeat']] : [])
                + ($override !== null ? ['cooldown_override' => sprintf('Requested %s after the last copy (cooldown %s): override by %s. Reason: %s',
                    ExceptionRecorder::duration($override['elapsed']), ExceptionRecorder::duration($override['cooldown']), $actor->name, $override['reason'])] : []);

            $seq = (int) $case->attempt_count + 1;
            RecoveryCase::query()->whereKey($case->id)->update(['attempt_count' => $seq, 'updated_at' => $now]);
            $attempt = RecoveryAttempt::query()->create([
                'case_id' => $case->id, 'reference' => $case->reference . '-' . str_pad((string) $seq, 2, '0', STR_PAD_LEFT), 'sequence' => $seq,
                'request_id' => $requestId, 'method' => $in['method'], 'status' => 'requested', 'reason_code' => $in['reason_code'], 'reason_text' => mb_substr($reason, 0, 500),
                'is_repeat' => $repeat, 'repeat_of_id' => $repeat ? $delivered->last()->id : null,
                'requires_review' => $reviews !== [], 'review_reasons' => $reviews !== [] ? $reviews : null,
                'evidence_hash' => $a['hash'], 'evidence' => $this->summary($a), 'exception_id' => $in['exception_id'] ?? null,
                // Each attempt event is one version step: an override records its own event, so it starts one step later.
                'requested_by' => $actor->id, 'requested_at' => $now, 'version' => $override !== null ? 2 : 1,
            ]);
            $this->snapshotLines($attempt, $a, $now);
            $this->event($attempt, 'requested', null, 'requested', $actor, 'decision', $reason, [
                'method' => $attempt->method, 'reason_code' => $attempt->reason_code, 'lines' => $selected, 'repeat' => $repeat,
                'requires_review' => array_keys($reviews), 'evidence_hash' => $a['hash']], $requestId, $now);
            if ($override !== null) {
                $this->event($attempt, 'cooldown_overridden', 'requested', 'requested', $actor, 'decision', $override['reason'], [
                    'cooldown_seconds' => $override['cooldown'], 'elapsed_seconds' => $override['elapsed'], 'last_copy' => $override['last']], null, $now);
                $this->audit($actor, 'cooldown_override', sprintf('%s: recovery cooldown overridden %s after %s. Reason: %s', $attempt->reference,
                    ExceptionRecorder::duration($override['elapsed']), $override['last'], mb_substr($override['reason'], 0, 200)));
            }
            $this->audit($actor, 'request', sprintf('%s requested (%s, %s) for kitchen order %d at %s%s', $attempt->reference, $attempt->method, $attempt->reason_code,
                (int) $order->quinos_kitchen_order_id, $a['station']?->code ?? 'station ' . $stationKey, $repeat ? ', repeat' : ''));

            return $attempt->fresh();
        });
    }

    // ── Review and decision ──────────────────────────────────────────────────────────

    public function review(StaffUser $actor, int $id, int $version, string $note, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_REVIEW);
        $note = $this->statement($note, 'Record what you checked with the station (at least 5 characters).');

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $note, $now) {
            $this->from($x, ['requested']);

            return [['status' => 'under_review', 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'review_note' => $note],
                'reviewed', 'decision', $note, ['review_reasons' => array_keys($x->review_reasons ?? [])]];
        });
    }

    public function reject(StaffUser $actor, int $id, int $version, string $reason, string $requestId, string $now): array
    {
        abort_unless($actor->hasAccess(self::PERM_REVIEW) || $actor->hasAccess(self::PERM_AUTHORISE), 403);
        $reason = $this->statement($reason, 'A rejection needs a reason (at least 5 characters).');

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($reason) {
            $this->from($x, ['requested', 'under_review']);

            return [['status' => 'rejected'], 'rejected', 'decision', $reason, []];
        });
    }

    /** Re-capture the evidence of a request after the source or workflow changed (the requester saw the refreshed preview). */
    public function refresh(StaffUser $actor, int $id, int $version, string $previewHash, string $requestId, string $now): array
    {
        abort_unless($actor->hasAccess(self::PERM_REQUEST) || $actor->hasAccess(self::PERM_REVIEW), 403);

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($previewHash, $now) {
            $this->from($x, ['requested', 'under_review']);
            $a = $this->reassess($x, $now);
            if (! $a['can_request']) {
                throw new RecoveryRefused('blocked', 'This recovery can no longer go ahead: ' . implode(' ', $this->blockTexts($a)), 409, ['blocks' => $this->blockTexts($a)]);
            }
            if (! hash_equals($a['hash'], $previewHash)) {
                throw new RecoveryRefused('stale_preview', 'The evidence changed again since the preview you saw. Check the refreshed preview.', 409);
            }
            $reviews = $a['review_reasons'] + ($x->is_repeat ? ['repeat' => RecoveryEvidence::REVIEWS['repeat']] : []);
            $changes = ['evidence_hash' => $a['hash'], 'evidence' => $this->summary($a), 'requires_review' => $reviews !== [], 'review_reasons' => $reviews ?: null];
            if ($reviews !== []) {   // the earlier review was about different evidence: review again
                $changes += ['status' => 'requested', 'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null];
            }

            return [$changes, 'preview_refreshed', 'system_observed', 'Evidence re-captured after the source or workflow changed.',
                ['old_hash' => $x->evidence_hash, 'new_hash' => $a['hash'], 'requires_review' => array_keys($reviews)]];
        });
    }

    public function authorise(StaffUser $actor, int $id, int $version, bool $confirmRepeat, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_AUTHORISE);

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $confirmRepeat, $now) {
            $this->from($x, ['requested', 'under_review']);
            if ($x->requires_review && $x->status !== 'under_review') {
                throw new RecoveryRefused('review_required', 'This request needs a supervisor review first: ' . implode(' ', $x->review_reasons ?? []), 409);
            }
            if (! config('kitchen.recovery.allow_self_authorise') && (int) $x->requested_by === (int) $actor->id) {
                throw new RecoveryRefused('self_authorise', 'The person who requested a recovery cannot authorise it. Ask another supervisor.', 403);
            }
            if ($x->is_repeat && ! $confirmRepeat) {
                throw new RecoveryRefused('repeat_requires_confirmation', 'This is a repeat recovery: confirm explicitly that another copy is intended.', 422);
            }
            $a = $this->reassess($x, $now);
            if (! $a['can_request']) {
                throw new RecoveryRefused('blocked', 'Revalidation failed: ' . implode(' ', $this->blockTexts($a)), 409, ['blocks' => $this->blockTexts($a)]);
            }
            if (! hash_equals($a['hash'], $x->evidence_hash)) {
                throw new RecoveryRefused('source_changed', 'The source evidence or the preparation progress changed since this request was made. The requester must refresh the preview before it can be authorised.', 409);
            }
            $case = RecoveryCase::query()->findOrFail($x->case_id);
            $doc = RecoveryDocument::build($a, $case, $x, [
                'copy_number' => RecoveryDocument::nextCopyNumber($case), 'method' => $x->method, 'reason_code' => $x->reason_code, 'reason_text' => $x->reason_text,
                'requested_by' => RecoveryDocument::name($x->requested_by), 'requested_at' => $x->requested_at?->format('Y-m-d H:i:s'),
                'authorised_by' => $actor->name, 'authorised_at' => $now, 'is_repeat' => $x->is_repeat], $now);

            return [['status' => 'authorised', 'authorised_by' => $actor->id, 'authorised_at' => $now, 'authorised_hash' => $a['hash'], 'document' => $doc,
                'destination_station_id' => $case->station_key],
                'authorised', 'decision', $x->is_repeat ? 'Repeat recovery explicitly authorised.' : null, ['evidence_hash' => $a['hash'], 'repeat' => $x->is_repeat]];
        });
    }

    // ── Document and handoff ─────────────────────────────────────────────────────────

    public function generate(StaffUser $actor, int $id, int $version, int $width, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_HANDOFF);
        if (! isset(RecoveryDocument::WIDTHS[$width])) {
            throw new RecoveryRefused('invalid', 'Choose 58 mm or 80 mm paper.', 422);
        }

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $width, $now) {
            $this->scope($actor, $x);
            if ($x->method !== 'portal_ticket') {
                throw new RecoveryRefused('invalid_status', 'A Quinos reprint has no portal document.', 409);
            }
            $this->from($x, ['authorised', 'document_generated']);
            if ($superseded = $this->stillValid($x, $now)) {
                return $superseded;
            }

            return [['status' => 'document_generated', 'paper_width' => $width, 'document_generated_by' => $actor->id, 'document_generated_at' => $now],
                'document_generated', 'system_observed', "Recovery document rendered for {$width} mm paper from the frozen authorised copy.", ['paper_width' => $width]];
        });
    }

    /**
     * Portal ticket: hand the rendered document to the print step. With physical printing off (the
     * default, and always in development) the handoff is simulated: recorded, sent nowhere.
     * Quinos reprint: release the authorised reprint to the POS operator.
     */
    public function handoff(StaffUser $actor, int $id, int $version, ?string $statement, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_HANDOFF);

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $statement, $now) {
            $this->scope($actor, $x);
            if ($x->handed_off_at !== null) {
                throw new RecoveryRefused('already_handed_off', 'This attempt was already handed off. A handoff is never retried automatically: report the outcome, or request a repeat with a new reason.', 409);
            }
            $this->from($x, $x->method === 'portal_ticket' ? ['document_generated'] : ['authorised']);
            if ($superseded = $this->stillValid($x, $now)) {
                return $superseded;
            }
            if ($x->method === 'quinos_reprint') {
                $text = $this->statement((string) $statement, 'Say who will press Reprint at which POS terminal (at least 5 characters).');

                return [['status' => 'handed_off', 'handed_off_by' => $actor->id, 'handed_off_at' => $now, 'handoff_channel' => 'quinos_pos'],
                    'released_for_quinos_reprint', 'human_reported', $text,
                    ['note' => 'The portal does not invoke Quinos. A Quinos reprint request, when collected, can be linked as system evidence; neither proves paper came out.']];
            }
            $physical = (bool) config('kitchen.recovery.physical_printing');

            return [['status' => 'handed_off', 'handed_off_by' => $actor->id, 'handed_off_at' => $now, 'handoff_channel' => $physical ? 'browser_dialog' : 'simulated'],
                'handed_off', 'system_observed', $physical
                    ? 'Handed to the browser print dialog on this device. Completing the dialog is not evidence that paper came out.'
                    : 'Simulated handoff: physical printing is disabled. Nothing was sent to any printer.',
                ['channel' => $physical ? 'browser_dialog' : 'simulated', 'paper_width' => $x->paper_width]];
        });
    }

    /** Link a collected Quinos "Reprint order" activity entry (system evidence that a reprint was requested in Quinos). */
    public function linkActivity(StaffUser $actor, int $id, int $version, int $activityEventId, string $requestId, string $now): array
    {
        abort_unless($actor->hasAccess(self::PERM_HANDOFF) || $actor->hasAccess(self::PERM_REVIEW), 403);

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($activityEventId) {
            if ($x->method !== 'quinos_reprint') {
                throw new RecoveryRefused('invalid', 'Only a Quinos reprint can be linked to Quinos activity.', 422);
            }
            $this->from($x, ['handed_off', 'outcome_unknown', 'receipt_reported']);
            $case = RecoveryCase::query()->findOrFail($x->case_id);
            $ev = ActivityEvent::query()->whereKey($activityEventId)->where('event_type', 'reprint_order')->first();
            if ($ev === null || ! in_array((int) $ev->quinos_sales_id, $this->billsOf($case), true)) {
                throw new RecoveryRefused('invalid', 'That activity entry is not a Quinos reprint request for this bill.', 422);
            }

            return [['quinos_activity_event_id' => $ev->id], 'quinos_activity_linked', 'system_observed',
                sprintf('Quinos recorded "Reprint order %s %s" at %s from %s. This shows a reprint was requested in Quinos, not that paper came out.',
                    rtrim(rtrim(number_format((float) $ev->quantity, 3, '.', ''), '0'), '.'), $ev->item_description, $ev->source_at?->format('Y-m-d H:i:s'), $ev->terminal ?? 'an unknown terminal'),
                ['activity_event_id' => $ev->id, 'quinos_activity_log_id' => $ev->quinos_activity_log_id]];
        });
    }

    // ── Outcome ──────────────────────────────────────────────────────────────────────

    public function outcomeUnknown(StaffUser $actor, int $id, int $version, ?string $statement, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_CONFIRM);

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $statement, $now) {
            $this->scope($actor, $x);
            $this->from($x, ['handed_off']);

            return [['status' => 'outcome_unknown', 'outcome_unknown_at' => $now], 'outcome_unknown', 'human_reported',
                trim((string) $statement) !== '' ? mb_substr(trim((string) $statement), 0, 500) : 'Reported as unknown: nobody has confirmed a paper copy.', []];
        });
    }

    public function reportReceipt(StaffUser $actor, int $id, int $version, string $statement, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_CONFIRM);
        $statement = $this->statement($statement, 'Write what you saw: who received which copy where (at least 10 characters).', 10);

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $statement, $now) {
            $this->scope($actor, $x);
            $this->from($x, ['handed_off', 'outcome_unknown']);

            return [['status' => 'receipt_reported', 'receipt_reported_by' => $actor->id, 'receipt_reported_at' => $now, 'receipt_statement' => $statement],
                'receipt_reported', 'human_reported', $statement, ['reported_by' => $actor->name, 'reported_at' => $now]];
        });
    }

    public function close(StaffUser $actor, int $id, int $version, string $reason, string $requestId, string $now): array
    {
        $this->permit($actor, self::PERM_REVIEW);
        $reason = $this->statement($reason, 'Closing needs a reason (at least 5 characters).');

        return $this->change($actor, $id, $version, $requestId, $now, function (RecoveryAttempt $x) use ($actor, $reason, $now) {
            $this->from($x, ['handed_off', 'outcome_unknown', 'receipt_reported', 'superseded']);

            return [['status' => 'closed', 'closed_by' => $actor->id, 'closed_at' => $now], 'closed', 'decision', $reason, []];
        });
    }

    /** Handed-off attempts with no outcome after the configured time become "outcome unknown" (inferred). */
    public function expireHandoffs(string $now): int
    {
        if (! self::tablesReady()) {
            return 0;
        }
        $limit = Carbon::parse($now)->subMinutes((int) config('kitchen.recovery.outcome_unknown_after_minutes', 10))->format('Y-m-d H:i:s');
        $n = 0;
        foreach (RecoveryAttempt::query()->where('status', 'handed_off')->where('handed_off_at', '<=', $limit)->get() as $x) {
            DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($x, $now, &$n) {
                $updated = RecoveryAttempt::query()->whereKey($x->id)->where('version', $x->version)->where('status', 'handed_off')
                    ->update(['status' => 'outcome_unknown', 'outcome_unknown_at' => $now, 'version' => $x->version + 1, 'updated_at' => $now]);
                if ($updated === 1) {
                    $this->event($x, 'outcome_unknown', 'handed_off', 'outcome_unknown', null, 'inferred',
                        sprintf('No physical receipt was reported within %d minutes of the handoff. Whether paper came out is unknown.', (int) config('kitchen.recovery.outcome_unknown_after_minutes', 10)),
                        [], null, $now);
                    $n++;
                }
            });
        }

        return $n;
    }

    // ── Exceptions ───────────────────────────────────────────────────────────────────

    /**
     * Why this attempt cannot (yet) support resolving an exception as "recovered", or null when it can:
     * a real handoff (never a simulated one) and a physical receipt reported by a named staff member.
     */
    public static function recoveredBlocker(RecoveryAttempt $x): ?string
    {
        return match (true) {
            $x->exception_id === null => 'This recovery attempt is not linked to an exception or incident.',
            $x->handed_off_at === null => 'Only a recovery that was handed off can be cited as resolution evidence.',
            ! in_array($x->handoff_channel, self::REAL_CHANNELS, true) => 'A simulated handoff never counts as a recovery: nothing was sent to a printer.',
            $x->receipt_reported_at === null => 'No physical receipt has been reported by staff for this attempt.',
            default => null,
        };
    }

    /**
     * A supervisor resolves the linked exception as "recovered", confirming in person that the kitchen
     * recovered operationally (the dish was made and handed over). Needs a real handoff and a staff receipt
     * statement; the confirmation is recorded first as human-reported evidence. Never automatic.
     */
    public function resolveException(StaffUser $actor, int $id, int $exceptionVersion, string $reason, string $requestId, string $now, bool $confirmed = false, ?int $reportsSeen = null): ExceptionCase
    {
        abort_unless($actor->hasAccess(ExceptionWorkflow::PERM_DECIDE) && $actor->hasAccess(self::PERM_VIEW), 403);
        $reason = $this->statement($reason, 'Describe how the kitchen recovered (at least 5 characters).');
        $x = RecoveryAttempt::query()->findOrFail($id);
        if ($blocker = self::recoveredBlocker($x)) {
            throw new RecoveryRefused($x->exception_id === null ? 'invalid' : 'not_recovered', $blocker, $x->exception_id === null ? 422 : 409);
        }
        if (! $confirmed) {
            throw new RecoveryRefused('confirmation_required', 'Confirm that you checked with the station that the order was recovered (made and handed over).', 422);
        }

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($actor, $x, $exceptionVersion, $reason, $requestId, $now, $reportsSeen) {
            if (RecoveryEvent::query()->where('attempt_id', $x->id)->where('request_id', $requestId)->exists()) {
                return ExceptionCase::query()->findOrFail($x->exception_id);   // a repeated submission
            }
            $this->event($x, 'operational_recovery_confirmed', $x->status, $x->status, $actor, 'human_reported', $reason,
                ['receipt_reported_by' => RecoveryDocument::name($x->receipt_reported_by), 'receipt_reported_at' => $x->receipt_reported_at?->format('Y-m-d H:i:s'),
                    'handoff_channel' => $x->handoff_channel], $requestId, $now);
            $ex = $this->exceptions->transition((int) $x->exception_id, $exceptionVersion, 'resolved', $actor,
                sprintf('Recovery %s (%s): %s', $x->reference, self::STATUSES[$x->status] ?? $x->status, $reason), 'recovered', $reportsSeen);   // 6E.4B.1: the newest staff observation the page showed
            $this->event($x, 'exception_resolved', $x->status, $x->status, $actor, 'decision', $reason, ['exception' => $ex->reference], null, $now);

            return $ex;
        });
    }

    // ── Internals ────────────────────────────────────────────────────────────────────

    /**
     * @param callable(RecoveryAttempt): array{0: array<string, mixed>, 1: string, 2: string, 3: ?string, 4: array<string, mixed>} $apply
     * @return array{result: string, attempt: RecoveryAttempt}
     */
    private function change(StaffUser $actor, int $id, int $version, string $requestId, string $now, callable $apply): array
    {
        $refusal = null;
        $out = DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($actor, $id, $version, $requestId, $now, $apply, &$refusal) {
            if (RecoveryEvent::query()->where('attempt_id', $id)->where('request_id', $requestId)->exists()) {
                return ['result' => 'duplicate', 'attempt' => RecoveryAttempt::query()->findOrFail($id)];
            }
            $x = RecoveryAttempt::query()->lockForUpdate()->findOrFail($id);
            if ((int) $x->version !== $version) {
                $last = RecoveryEvent::query()->where('attempt_id', $x->id)->orderByDesc('id')->first();
                throw new RecoveryRefused('stale', sprintf('%s changed since you opened it (now %s%s). Reload and check before acting.', $x->reference,
                    self::STATUSES[$x->status] ?? $x->status, $last?->actor_id ? ', by ' . (RecoveryDocument::name($last->actor_id) ?? 'staff') : ''), 409,
                    ['status' => $x->status, 'version' => (int) $x->version]);
            }
            [$changes, $event, $class, $statement, $details] = $apply($x);
            $refusal = $details['__refuse'] ?? null;
            unset($details['__refuse']);
            $from = $x->status;
            $updated = RecoveryAttempt::query()->whereKey($x->id)->where('version', $version)
                ->update($this->encode($changes) + ['version' => $version + 1, 'updated_at' => $now]);
            if ($updated !== 1) {
                throw new RecoveryRefused('stale', "{$x->reference} changed while you were acting. Reload and check before acting.", 409);
            }
            $fresh = RecoveryAttempt::query()->findOrFail($x->id);
            $this->event($fresh, $event, $from, $fresh->status, $class === 'inferred' ? null : $actor, $class, $statement, $details, $requestId, $now);
            $this->audit($actor, $event, sprintf('%s: %s → %s (%s)', $fresh->reference, $from, $fresh->status, $event));

            return ['result' => $event, 'attempt' => $fresh];
        });
        if ($refusal instanceof RecoveryRefused) {
            throw $refusal;   // the superseded state was committed first; the person is told why
        }

        return $out;
    }

    /** null when the authorised evidence still holds; otherwise the change that supersedes the attempt (and a refusal). */
    private function stillValid(RecoveryAttempt $x, string $now): ?array
    {
        $a = $this->reassess($x, $now);
        if ($a['can_request'] && hash_equals($a['hash'], (string) $x->authorised_hash)) {
            return null;
        }
        $why = ! $a['can_request'] ? implode(' ', $this->blockTexts($a)) : 'The source evidence or the preparation progress changed after authorisation.';

        return [['status' => 'superseded'], 'superseded', 'inferred', 'Revalidation before handoff failed: ' . $why . ' The authorised ticket is not changed and cannot be handed off; request a new recovery.',
            ['old_hash' => $x->authorised_hash, 'new_hash' => $a['hash'], 'blocks' => $this->blockTexts($a),
                '__refuse' => new RecoveryRefused('superseded', 'Not handed off: ' . $why . ' The authorised ticket was not changed; this attempt is now superseded. Request a new recovery from the current evidence.', 409)]];
    }

    private function reassess(RecoveryAttempt $x, string $now): array
    {
        $case = RecoveryCase::query()->findOrFail($x->case_id);
        $order = SourceOrder::query()->findOrFail($case->source_order_id);
        $ids = RecoveryAttemptLine::query()->where('attempt_id', $x->id)->where('role', 'item')->pluck('work_item_id')->map(fn ($i) => (int) $i)->all();

        return $this->evidence->assess($order, (int) $case->station_key, $ids, $now);
    }

    private function caseFor(SourceOrder $order, int $stationKey, StaffUser $actor, string $now): RecoveryCase
    {
        // A plain read, then a lock by id only when the row exists. A locking read that finds no row would take a gap
        // lock, and two first requests (even for different sends) would then deadlock on each other's insert (MariaDB
        // test 2026-12-22). Requests for this send are already serialised by the send's row lock (request()).
        $existing = RecoveryCase::query()->where('source_order_id', $order->id)->where('station_key', $stationKey)->value('id');
        if ($existing !== null) {
            return RecoveryCase::query()->lockForUpdate()->findOrFail($existing);
        }
        try {
            $case = RecoveryCase::query()->create(['reference' => 'TMP-' . Str::random(10), 'source_order_id' => $order->id, 'station_key' => $stationKey,
                'quinos_kitchen_order_id' => (int) $order->quinos_kitchen_order_id, 'quinos_sales_id_at_send' => $order->quinos_sales_id_at_send,
                'status' => 'open', 'attempt_count' => 0, 'version' => 1, 'created_by' => $actor->id]);
        } catch (UniqueConstraintViolationException) {
            // Another person opened the case at the same moment: refuse rather than guess (their request holds the lines now).
            throw new RecoveryRefused('stale', 'Someone else started a recovery for this send at the same moment. Reload and check before requesting.', 409);
        }
        $case->forceFill(['reference' => 'RCV-' . str_pad((string) $case->id, 6, '0', STR_PAD_LEFT)])->save();
        RecoveryEvent::query()->create(['case_id' => $case->id, 'event' => 'case_opened', 'actor_type' => 'staff', 'actor_id' => $actor->id,
            'evidence_class' => 'decision', 'details' => ['source_order_id' => $order->id, 'station_key' => $stationKey], 'created_at' => $now]);

        return RecoveryCase::query()->lockForUpdate()->findOrFail($case->id);
    }

    private function snapshotLines(RecoveryAttempt $x, array $a, string $now): void
    {
        foreach ($a['items'] as $id => $i) {
            if (! $i['selected']) {
                continue;
            }
            RecoveryAttemptLine::query()->create(['attempt_id' => $x->id, 'work_item_id' => $id, 'source_line_id' => $i['work_item']->source_line_id, 'role' => 'item',
                'description' => mb_substr($i['description'], 0, 255), 'modifiers_text' => $i['modifiers'] ? mb_substr(implode(', ', $i['modifiers']), 0, 255) : null,
                'quantity_sent' => $i['quantity_sent'], 'quantity_active' => $i['quantity_active'], 'qty_started' => $i['qty_started'], 'qty_ready' => $i['qty_ready'],
                'status_at_request' => $i['status'], 'created_at' => $now]);
            foreach ($i['followers'] as $f) {
                RecoveryAttemptLine::query()->create(['attempt_id' => $x->id, 'work_item_id' => $f['work_item']->id, 'source_line_id' => $f['work_item']->source_line_id,
                    'parent_work_item_id' => $id, 'role' => $f['role'], 'description' => mb_substr($f['description'], 0, 255),
                    'modifiers_text' => $f['modifiers'] ? mb_substr(implode(', ', $f['modifiers']), 0, 255) : null,
                    'quantity_sent' => $f['quantity_sent'], 'quantity_active' => $f['quantity_active'], 'status_at_request' => (string) $f['work_item']->status, 'created_at' => $now]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function summary(array $a): array
    {
        return ['station' => $a['station']?->code, 'source_stale' => $a['source']['stale'], 'review_reasons' => array_keys($a['review_reasons']),
            'items' => array_values(array_map(static fn ($i) => ['work_item_id' => $i['work_item']->id, 'description' => $i['description'], 'sent' => $i['quantity_sent'],
                'active' => $i['quantity_active'], 'started' => $i['qty_started'], 'ready' => $i['qty_ready'], 'status' => $i['status'],
                'moved' => $i['moved']['state'] ?? null], array_filter($a['items'], static fn ($i) => $i['selected'])))];
    }

    /** @return list<string> */
    public function blockTexts(array $a): array
    {
        $out = array_values($a['send_blocks']);
        foreach ($a['items'] as $i) {
            if ($i['selected']) {
                foreach ($i['blocks'] as $text) {
                    $out[] = $i['description'] . ': ' . $text;
                }
            }
        }
        if ($a['selected'] === [] && $out === []) {
            $out[] = 'Select at least one line.';
        }
        foreach ($a['unknown_selected'] as $id) {
            $out[] = "Work item {$id}: " . RecoveryEvidence::BLOCKS['not_on_send'];
        }

        return array_values(array_unique($out));
    }

    /** @return list<int> bill at send and the bills its lines now belong to */
    private function billsOf(RecoveryCase $case): array
    {
        $bills = [(int) $case->quinos_sales_id_at_send];
        $order = SourceOrder::query()->find($case->source_order_id);
        if ($order !== null) {
            foreach (RecoveryAttempt::query()->where('case_id', $case->id)->pluck('document') as $doc) {
                $doc = is_array($doc) ? $doc : json_decode((string) $doc, true);
                if (! empty($doc['send']['bill_now'])) {
                    $bills[] = (int) $doc['send']['bill_now'];
                }
            }
        }

        return array_values(array_unique(array_filter($bills)));
    }

    private function from(RecoveryAttempt $x, array $allowed): void
    {
        if (! in_array($x->status, $allowed, true)) {
            throw new RecoveryRefused('invalid_status', sprintf('%s is %s: this action is not possible now.', $x->reference, mb_strtolower(self::STATUSES[$x->status] ?? $x->status)), 409);
        }
    }

    /**
     * The two-minute cooldown (reprint-and-recovery.md, 3; restored in Phase 5A). A new request for lines whose last copy
     * was authorised or handed off less than `recovery.cooldown_seconds` ago is refused. Only a holder of
     * kitchen.recovery.override may request it anyway, explicitly, with a reason; that is recorded as an event and in the
     * audit log, and the attempt still needs review, explicit repeat confirmation and another supervisor's authorisation.
     *
     * @param Collection<int, RecoveryAttempt> $delivered earlier copies of overlapping lines
     * @return array{cooldown: int, elapsed: int, last: string, reason: string}|null the override, or null when outside the cooldown
     */
    private function cooldown(StaffUser $actor, Collection $delivered, array $in, string $now): ?array
    {
        $cooldown = (int) config('kitchen.recovery.cooldown_seconds', 120);
        $last = $delivered->map(fn ($x) => ($x->handed_off_at ?? $x->authorised_at)?->format('Y-m-d H:i:s'))->filter()->max();
        if ($cooldown <= 0 || $last === null) {
            return null;
        }
        $elapsed = (int) Carbon::parse($last)->diffInSeconds(Carbon::parse($now), false);
        if ($elapsed >= $cooldown) {
            return null;
        }
        $wait = $cooldown - max(0, $elapsed);
        if (! ($in['override_cooldown'] ?? false)) {
            throw new RecoveryRefused('cooldown', sprintf('The last copy of these lines was %s at %s. Another copy is possible after %s more (two-minute cooldown). '
                . 'Only a supervisor with the cooldown override permission can request one sooner, with a reason.',
                $delivered->contains(fn ($x) => $x->handed_off_at !== null) ? 'handed off' : 'authorised', Carbon::parse($last)->format('H:i:s'), ExceptionRecorder::duration($wait)),
                409, ['retry_after_seconds' => $wait]);
        }
        if (! $actor->hasAccess(self::PERM_OVERRIDE)) {
            throw new RecoveryRefused('not_permitted', 'Overriding the recovery cooldown needs the kitchen.recovery.override permission.', 403);
        }
        $reason = trim((string) ($in['override_reason'] ?? ''));
        if (mb_strlen($reason) < 10) {
            throw new RecoveryRefused('override_reason', 'An override of the cooldown needs its own reason (at least 10 characters).', 422);
        }

        return ['cooldown' => $cooldown, 'elapsed' => max(0, $elapsed), 'last' => $last, 'reason' => mb_substr($reason, 0, 255)];
    }

    private function scope(StaffUser $actor, RecoveryAttempt $x): void
    {
        $stationKey = (int) RecoveryCase::query()->whereKey($x->case_id)->value('station_key');
        if (! self::inScope($actor, $stationKey)) {
            throw new RecoveryRefused('out_of_scope', 'You can act only on recoveries for stations you work at.', 403);
        }
    }

    private function permit(StaffUser $actor, string $permission): void
    {
        if (! $actor->hasAccess($permission)) {
            throw new RecoveryRefused('not_permitted', 'You do not have permission for this recovery action.', 403);
        }
    }

    private function statement(string $text, string $message, int $min = 5): string
    {
        $text = trim($text);
        if (mb_strlen($text) < $min) {
            throw new RecoveryRefused('invalid', $message, 422);
        }

        return mb_substr($text, 0, 500);
    }

    /** @param array<string, mixed> $changes */
    private function encode(array $changes): array
    {
        foreach (['document', 'evidence', 'review_reasons'] as $k) {
            if (array_key_exists($k, $changes) && is_array($changes[$k])) {
                $changes[$k] = json_encode($changes[$k]);
            }
        }

        return $changes;
    }

    private function event(RecoveryAttempt $x, string $event, ?string $from, ?string $to, ?StaffUser $actor, string $class, ?string $statement, array $details, ?string $requestId, string $now): void
    {
        RecoveryEvent::query()->create(['case_id' => $x->case_id, 'attempt_id' => $x->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
            'actor_type' => $actor ? 'staff' : 'system', 'actor_id' => $actor?->id, 'evidence_class' => $class,
            'statement' => $statement !== null ? mb_substr($statement, 0, 500) : null, 'details' => $details ?: null, 'request_id' => $requestId, 'created_at' => $now]);
    }

    private function audit(StaffUser $actor, string $action, string $description): void
    {
        StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_recovery.' . $action, 'description' => mb_substr($description, 0, 500)]);
    }
}
