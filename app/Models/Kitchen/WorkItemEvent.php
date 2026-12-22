<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only staff actions on a work item, with the kitchen line as it was when acted on. */
class WorkItemEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_work_item_events';

    protected $casts = ['source_snapshot' => 'array', 'details' => 'array', 'created_at' => 'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
