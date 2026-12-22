<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SourceLine extends KitchenModel
{
    protected $table = 'kitchen_source_lines';

    protected $casts = [
        'quantity_sent' => 'float',
        'combo_title' => 'boolean',
        'routing_printer_ids' => 'array',
        'routing_candidates' => 'array',
        'match_candidates' => 'array',
        'removal_expected' => 'boolean',
        'observed_late' => 'boolean',
        'source_created_at' => 'datetime',
        'source_display_at' => 'datetime',
        'source_completed_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'last_rechecked_at' => 'datetime',
        'removed_detected_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SourceOrder::class, 'source_order_id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(LineLink::class, 'source_line_id');
    }
}
