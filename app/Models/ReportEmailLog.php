<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** History of report emails: one row per recipient per send. */
class ReportEmailLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = [
        'report_schedule_id', 'source', 'schedule_name', 'sent_by', 'recipient', 'subject',
        'reports', 'attachments', 'period_from', 'period_to', 'status', 'error',
    ];

    protected $casts = [
        'reports'     => 'array',
        'attachments' => 'array',
        'period_from' => 'date',
        'period_to'   => 'date',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class, 'report_schedule_id');
    }

    /** Keep one year of history (php artisan model:prune, scheduled daily). */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subYear());
    }
}
