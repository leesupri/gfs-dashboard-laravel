<?php

namespace App\Models\Kitchen;

class ActivityEvent extends KitchenModel
{
    protected $table = 'kitchen_activity_events';

    protected $casts = [
        'quantity' => 'float',
        'source_at' => 'datetime',
        'observed_at' => 'datetime',
        'observed_late' => 'boolean',
    ];
}
