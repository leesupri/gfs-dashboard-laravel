<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row of kitchen_exceptions: a real problem, detected by an integrity check or reported by
 * staff (origin = manual). Named ExceptionCase so it is never confused with a PHP exception.
 */
class ExceptionCase extends KitchenModel
{
    protected $table = 'kitchen_exceptions';

    protected $casts = [
        'details' => 'array',
        'recurrence_reviewed' => 'boolean',
        'first_observed_at' => 'datetime',
        'last_observed_at' => 'datetime',
        'condition_cleared_at' => 'datetime',
        'recurred_at' => 'datetime',
        'auto_cleared_at' => 'datetime',
        'decided_at' => 'datetime',
        'subject_at' => 'datetime',
        'incident_from' => 'datetime',
        'incident_to' => 'datetime',
        'reported_at' => 'datetime',
    ];

    public function isIncident(): bool
    {
        return $this->origin === 'manual';
    }

    public function subjects(): HasMany
    {
        return $this->hasMany(ExceptionSubject::class, 'exception_id');
    }

    public function observations(): HasMany
    {
        return $this->hasMany(ExceptionObservation::class, 'exception_id');
    }

    public function findings(): HasMany
    {
        return $this->hasMany(ExceptionFinding::class, 'exception_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ExceptionNote::class, 'exception_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ExceptionEvent::class, 'exception_id');
    }

    public function suggestions(): HasMany
    {
        return $this->hasMany(IncidentSuggestion::class, 'exception_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_exception_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_exception_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'assigned_to');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'decided_by');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'reported_by');
    }
}
