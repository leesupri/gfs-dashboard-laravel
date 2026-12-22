<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A staff member assigned to a station's view. Removal sets active = false; rows are kept. */
class StationStaff extends KitchenModel
{
    protected $table = 'kitchen_station_staff';

    protected $casts = ['active' => 'boolean', 'removed_at' => 'datetime'];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'staff_user_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'station_id');
    }
}
