<?php

namespace App\Models\Kitchen;

class TerminalClock extends KitchenModel
{
    protected $table = 'kitchen_terminal_clocks';

    // sample_date stays a plain 'Y-m-d' string: a date cast would store 'Y-m-d 00:00:00' on SQLite
    // and the per-day lookup (terminal, method, sample_date) would miss its own row.
    protected $casts = [
        'measured_at' => 'datetime',
        'valid_from' => 'datetime',
        'valid_to' => 'datetime',
    ];
}
