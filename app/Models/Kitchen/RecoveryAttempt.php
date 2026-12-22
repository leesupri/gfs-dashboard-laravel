<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One recovery attempt (phase5-implementation.md, 4-7): a Quinos native reprint recorded by staff, or a
 * portal recovery ticket. Its document is frozen at authorisation and never changed afterwards. Status
 * changes go through RecoveryService with an optimistic lock (version) and append a RecoveryEvent.
 */
class RecoveryAttempt extends KitchenModel
{
    protected $table = 'kitchen_recovery_attempts';

    protected $casts = ['review_reasons' => 'array', 'evidence' => 'array', 'document' => 'array', 'is_repeat' => 'boolean', 'requires_review' => 'boolean',
        'requested_at' => 'datetime', 'reviewed_at' => 'datetime', 'authorised_at' => 'datetime', 'document_generated_at' => 'datetime',
        'handed_off_at' => 'datetime', 'outcome_unknown_at' => 'datetime', 'receipt_reported_at' => 'datetime', 'closed_at' => 'datetime'];

    public function recoveryCase(): BelongsTo
    {
        return $this->belongsTo(RecoveryCase::class, 'case_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(RecoveryAttemptLine::class, 'attempt_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(RecoveryEvent::class, 'attempt_id')->orderBy('id');
    }

    public function exception(): BelongsTo
    {
        return $this->belongsTo(ExceptionCase::class, 'exception_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'requested_by');
    }

    public function authoriser(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'authorised_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'reviewed_by');
    }
}
