<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit history of an exception. */
class ExceptionEvent extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_exception_events';

    protected $casts = ['created_at' => 'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
