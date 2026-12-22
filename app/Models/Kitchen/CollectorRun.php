<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

class CollectorRun extends KitchenModel
{
    use MassPrunable;

    /** Run records kept (one per scheduled minute while the collector is enabled). */
    public const KEEP_DAYS = 30;

    protected $table = 'kitchen_collector_runs';

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'rows_read' => 'array',
    ];

    public function prunable(): Builder
    {
        return static::query()->where('started_at', '<', now()->subDays(self::KEEP_DAYS));
    }
}
