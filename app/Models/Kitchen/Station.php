<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A portal preparation station (station-routing.md, 4). Portal configuration only: it never
 * changes Quinos. Status draft (not yet published), active or inactive.
 */
class Station extends KitchenModel
{
    public const STATUSES = ['draft' => 'Draft', 'active' => 'Active', 'inactive' => 'Inactive'];
    public const KINDS = ['preparation' => 'Preparation', 'expo' => 'Expo', 'pass' => 'Pass'];

    protected $table = 'kitchen_stations';

    protected $casts = ['published_at' => 'datetime', 'version' => 'integer'];

    public function assignments(): HasMany
    {
        return $this->hasMany(StationPrinter::class, 'station_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(StationEvent::class, 'station_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }
}
