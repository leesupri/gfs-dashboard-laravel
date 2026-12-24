<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A Quinos printer assigned to a portal station, with validity dates (station-routing.md, 4).
 *
 * state draft: proposed, no effect until applied (valid_from null)
 *       applied: in force from valid_from (until valid_to when set)
 *       ended: was in force from valid_from to valid_to
 *       discarded: a draft that was never applied
 * end_pending: a draft removal of an applied row.
 */
class StationPrinter extends KitchenModel
{
    public const ROLES = [
        'prepare' => ['Prepare (Kitchen Display)', 'Kitchen Display records naming this printer belong to this station.'],
        'paper_expectation' => ['Paper expectation', 'Items printing to this paper printer are expected to be prepared at this station.'],
        'expo' => ['Expo', 'Order-level expo view, not a preparation station.'],
        'information' => ['Information only', 'Kitchen Display records naming this printer are shown at this station for reference only: no preparation, never blocks Expo, no overdue alert (Phase 6C.2F).'],
        'ignore' => ['Ignore', 'Records naming this printer create no station work.'],
    ];

    protected $table = 'kitchen_station_printers';

    protected $casts = ['valid_from' => 'datetime', 'valid_to' => 'datetime', 'end_pending' => 'boolean'];

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class, 'station_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }

    /** In force at the given time (applied, or ended after it). */
    public function inForceAt(string $at): bool
    {
        return in_array($this->state, ['applied', 'ended'], true) && $this->valid_from !== null
            && $this->valid_from->format('Y-m-d H:i:s') <= $at
            && ($this->valid_to === null || $at < $this->valid_to->format('Y-m-d H:i:s'));
    }
}
