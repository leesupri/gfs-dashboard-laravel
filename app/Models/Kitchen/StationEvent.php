<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit history of a station's configuration. */
class StationEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_station_events';

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
