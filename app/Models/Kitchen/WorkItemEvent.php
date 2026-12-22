<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only history of a work item: staff actions (with the kitchen line as it was when acted on),
 * system observations of source changes, and supervisor corrections. Rows are never updated or deleted;
 * a correction is a new row that names the event it corrects.
 */
class WorkItemEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_work_item_events';

    protected $casts = ['source_snapshot' => 'array', 'details' => 'array', 'created_at' => 'datetime', 'quantity' => 'float'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
