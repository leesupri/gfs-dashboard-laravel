<?php

namespace App\Models\Kitchen;

class MatchGroup extends KitchenModel
{
    protected $table = 'kitchen_match_groups';

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];
}
