<?php

namespace App\Models\Kitchen;

class TerminalSnapshot extends KitchenModel
{
    protected $table = 'kitchen_terminal_snapshots';

    protected $casts = [
        'connect_all_printer' => 'boolean',
        'observed_from' => 'datetime',
        'observed_to' => 'datetime',
    ];
}
