<?php

namespace App\Models\Kitchen;

class ItemRoutingSnapshot extends KitchenModel
{
    protected $table = 'kitchen_item_routing_snapshots';

    protected $casts = [
        'active' => 'boolean',
        'sales' => 'boolean',
        'is_modifier' => 'boolean',
        'is_combo' => 'boolean',
        'observed_from' => 'datetime',
        'observed_to' => 'datetime',
    ];
}
