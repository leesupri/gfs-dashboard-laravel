<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    protected $fillable = [
        'ticket_number',
        'staff_user_id',
        'submitter_name',
        'submitter_email',
        'subject',
        'description',
        'category',
        'priority',
        'status',
        'assigned_to',
        'resolved_at',
        // Phase 6E.3C Part C (set by the submission path only; see SubmissionGuard)
        'submission_key',
        'notified_at',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
        'notified_at' => 'datetime',
    ];

    const CATEGORY_LABELS = [
        'general'   => 'General Inquiry',
        'technical' => 'Technical Issue',
        'access'    => 'Access Request',
        'report'    => 'Report Issue',
        'feature'   => 'Feature Request',
        'other'     => 'Other',
    ];

    const PRIORITY_LABELS = [
        'low'    => 'Low',
        'medium' => 'Medium',
        'high'   => 'High',
        'urgent' => 'Urgent',
    ];

    const STATUS_LABELS = [
        'open'        => 'Open',
        'in_progress' => 'In Progress',
        'resolved'    => 'Resolved',
        'closed'      => 'Closed',
    ];

    // ── Relations ──────────────────────────────────────────────────────────────

    public function staffUser(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'staff_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_to');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(TicketReply::class)->orderBy('created_at');
    }

    // ── Ticket number generator ────────────────────────────────────────────────

    /**
     * Phase 6E.3 K-1: how many times createWithNumber() tries a number before it gives up. Each try that loses a
     * race to another submission reads the highest number again, so N simultaneous submissions need at most N tries.
     */
    public const NUMBER_ATTEMPTS = 40;

    /** "TKT-YYYYMM-" for the month of $at (default now, in the application timezone). */
    public static function numberPrefix(?\DateTimeInterface $at = null): string
    {
        return 'TKT-' . ($at ? \Illuminate\Support\Carbon::instance($at) : now())->format('Ym') . '-';
    }

    /**
     * The next free-looking number for this month: TKT-YYYYMM-NNNN (four digits, then five or more after 9999).
     *
     * A proposal only. Two submissions can read the same highest number; the unique index on ticket_number decides
     * which one keeps it, and createWithNumber() retries the other. The highest number is found by length first,
     * then text, so TKT-202612-10000 sorts after TKT-202612-9999 (text order alone puts it first). Only numbers
     * with a purely numeric sequence count.
     */
    public static function generateNumber(?\DateTimeInterface $at = null): string
    {
        $prefix = static::numberPrefix($at);

        $candidates = static::query()
            ->where('ticket_number', 'like', $prefix . '%')
            ->orderByRaw('LENGTH(ticket_number) DESC')
            ->orderByDesc('ticket_number')
            ->limit(20)
            ->pluck('ticket_number');

        $seq = 0;
        foreach ($candidates as $number) {
            $tail = substr((string) $number, strlen($prefix));
            if ($tail !== '' && ctype_digit($tail)) {
                $seq = max($seq, (int) $tail);
            }
        }

        return $prefix . str_pad((string) ($seq + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Insert a ticket under the next number. The database's unique index on ticket_number is the guarantee: a
     * number already taken (by a simultaneous submission) raises a unique violation, the short transaction rolls
     * back, and the next try reads the highest number again after a short random pause. A lock conflict (a
     * deadlock, a lock wait timeout, SQLite's "database is locked") is retried the same way. Nothing else is
     * written in the transaction, so a retry repeats nothing. $within runs inside the same transaction after the
     * insert (a failure there removes the ticket too). Any other failure is not retried.
     *
     * Must not be called inside an open transaction: a repeatable-read snapshot would keep showing the old
     * highest number to every retry.
     *
     * @throws \App\Exceptions\TicketNumberUnavailable after $attempts lost races or lock conflicts
     */
    public static function createWithNumber(array $attributes, ?callable $within = null, int $attempts = self::NUMBER_ATTEMPTS): static
    {
        $connection = (new static())->getConnection();
        $conflicts = app()->bound(\Illuminate\Contracts\Database\ConcurrencyErrorDetector::class)
            ? app(\Illuminate\Contracts\Database\ConcurrencyErrorDetector::class)
            : new \Illuminate\Database\ConcurrencyErrorDetector();

        for ($try = 1; ; $try++) {
            try {
                return $connection->transaction(function () use ($attributes, $within) {
                    $ticket = static::query()->create(['ticket_number' => static::generateNumber()] + $attributes);
                    if ($within !== null) {
                        $within($ticket);
                    }

                    return $ticket;
                });
            } catch (\Illuminate\Database\QueryException $e) {
                // Phase 6E.3C: the form's key is already on a committed ticket. Not a number conflict: never retried.
                if (isset($attributes['submission_key']) && $e instanceof \Illuminate\Database\UniqueConstraintViolationException
                    && ($existing = static::query()->where('submission_key', $attributes['submission_key'])->first()) !== null) {
                    throw new \App\Exceptions\TicketAlreadySubmitted($existing);
                }
                $retry = $e instanceof \Illuminate\Database\UniqueConstraintViolationException || $conflicts->causedByConcurrencyError($e);
                if (! $retry) {
                    throw $e;
                }
                if ($try >= $attempts) {
                    throw new \App\Exceptions\TicketNumberUnavailable($try, $e);
                }
                usleep(random_int(2_000, 10_000) * min($try, 5));
            }
        }
    }

    // ── Badge helpers ─────────────────────────────────────────────────────────

    public function statusBadge(): string
    {
        return match ($this->status) {
            'open'        => 'bg-blue-100 text-blue-700',
            'in_progress' => 'bg-amber-100 text-amber-800',
            'resolved'    => 'bg-green-100 text-green-700',
            'closed'      => 'bg-gray-100 text-gray-600',
            default       => 'bg-gray-100 text-gray-600',
        };
    }

    public function priorityBadge(): string
    {
        return match ($this->priority) {
            'low'    => 'bg-gray-100 text-gray-600',
            'medium' => 'bg-blue-100 text-blue-700',
            'high'   => 'bg-amber-100 text-amber-800',
            'urgent' => 'bg-red-100 text-red-700',
            default  => 'bg-gray-100 text-gray-600',
        };
    }
}
