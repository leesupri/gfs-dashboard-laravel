<?php

namespace App\Models\Kitchen;

use App\Models\StaffUser;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only history of setting changes. */
class KitchenSettingChange extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_setting_changes';

    protected $casts = ['created_at' => 'datetime'];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'actor_id');
    }
}
