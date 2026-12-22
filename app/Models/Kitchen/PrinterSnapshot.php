<?php

namespace App\Models\Kitchen;

class PrinterSnapshot extends KitchenModel
{
    protected $table = 'kitchen_printer_snapshots';

    protected $casts = [
        'active' => 'boolean',
        'kitchen_display' => 'boolean',
        'expo' => 'boolean',
        'order_no' => 'boolean',
        'label_printer' => 'boolean',
        'observed_from' => 'datetime',
        'observed_to' => 'datetime',
    ];
}
