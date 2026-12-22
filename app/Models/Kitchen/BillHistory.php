<?php

namespace App\Models\Kitchen;

class BillHistory extends KitchenModel
{
    protected $table = 'kitchen_bill_history';

    protected $casts = [
        'observed_at' => 'datetime',
    ];
}
