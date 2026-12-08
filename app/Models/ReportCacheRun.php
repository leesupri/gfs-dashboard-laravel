<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One report-cache calculation (or skipped/failed attempt). Holds timings and sizes
 * only — never report contents, SQL or bindings. Pruned by reports:prune-cache.
 */
class ReportCacheRun extends Model
{
    protected $connection = 'mysql';

    protected $fillable = [
        'report_key', 'trigger', 'status', 'scope_hash', 'date_from', 'date_to',
        'duration_ms', 'payload_bytes', 'message', 'staff_user_id', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'date_from'   => 'date',
        'date_to'     => 'date',
        'started_at'  => 'datetime',
        'finished_at' => 'datetime',
    ];
}
