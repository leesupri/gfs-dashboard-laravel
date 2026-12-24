<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Phase 6C.2C: append-only history of the portal routing rules. */
class RoutingRuleEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_routing_rule_events';

    protected $casts = ['details' => 'array', 'created_at' => 'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
