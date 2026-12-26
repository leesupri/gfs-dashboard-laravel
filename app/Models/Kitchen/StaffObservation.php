<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only: what a member of staff reported about a bill (Phase 6E.4B.1). A statement, never technical evidence.
 * A later report that disagrees is a new row; nothing is updated or deleted.
 */
class StaffObservation extends KitchenModel
{
    public $timestamps = false;

    protected $table = 'kitchen_staff_observations';

    protected $casts = ['recorded_at' => 'datetime'];

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'recorded_by');
    }
}
