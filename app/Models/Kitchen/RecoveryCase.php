<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recovery case: one kitchen send (source order) at one station, as routed at send time
 * (phase5-implementation.md, 3). Each request is an attempt with its own reference.
 */
class RecoveryCase extends KitchenModel
{
    protected $table = 'kitchen_recovery_cases';

    protected $casts = ['closed_at' => 'datetime'];

    public function attempts(): HasMany
    {
        return $this->hasMany(RecoveryAttempt::class, 'case_id')->orderBy('sequence');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SourceOrder::class, 'source_order_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'station_key');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }
}
