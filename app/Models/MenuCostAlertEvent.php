<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Fingerprint of an automatically alerted issue; claimed atomically to prevent duplicates. */
class MenuCostAlertEvent extends Model
{
    protected $connection = 'mysql';

    protected $fillable = ['fingerprint', 'item_id', 'reason', 'severity', 'cost', 'last_alert_id', 'last_notified_at', 'cleared_at'];

    protected $casts = [
        'item_id'          => 'integer',
        'cost'             => 'float',
        'last_notified_at' => 'datetime',
        'cleared_at'       => 'datetime',
    ];
}
