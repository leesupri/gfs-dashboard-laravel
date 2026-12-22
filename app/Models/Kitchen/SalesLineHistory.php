<?php

namespace App\Models\Kitchen;

class SalesLineHistory extends KitchenModel
{
    protected $table = 'kitchen_sales_line_history';

    protected $casts = [
        'observed_at' => 'datetime',
    ];
}
