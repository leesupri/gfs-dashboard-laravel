<?php

namespace App\Models\Kitchen;

class BillRelation extends KitchenModel
{
    protected $table = 'kitchen_bill_relations';

    protected $casts = [
        'observed_at' => 'datetime',
    ];
}
