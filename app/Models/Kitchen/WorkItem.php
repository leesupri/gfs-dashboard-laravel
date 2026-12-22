<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One kitchen line at one station (workflow-and-statuses.md; phase3-implementation.md, 3).
 * station_key 0 holds lines that could not be placed at a station with certainty. Local status
 * only: pending or acknowledged. Nothing here is written to Quinos.
 */
class WorkItem extends KitchenModel
{
    public const UNASSIGNED = 0;

    protected $table = 'kitchen_work_items';

    protected $casts = [
        'printer_ids' => 'array',
        'eligible_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'prep_delay_seconds' => 'integer',
        'version' => 'integer',
    ];

    public function line(): BelongsTo
    {
        return $this->belongsTo(SourceLine::class, 'source_line_id');
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'station_id');
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'acknowledged_by');
    }
}
