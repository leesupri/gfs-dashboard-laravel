<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceOrder extends KitchenModel
{
    protected $table = 'kitchen_source_orders';

    protected $casts = [
        'source_bumped' => 'boolean',
        'removal_expected' => 'boolean',
        'observed_late' => 'boolean',
        'source_created_at' => 'datetime',
        'source_bumped_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_rechecked_at' => 'datetime',
        'removed_detected_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(SourceLine::class, 'source_order_id');
    }
}
