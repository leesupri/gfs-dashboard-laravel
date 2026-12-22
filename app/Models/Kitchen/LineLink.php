<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineLink extends KitchenModel
{
    protected $table = 'kitchen_line_links';

    protected $casts = [
        'interchangeable' => 'boolean',
        'quantity_matches' => 'boolean',
        'criteria' => 'array',
        'reviewed_at' => 'datetime',
    ];

    public function sourceLine(): BelongsTo
    {
        return $this->belongsTo(SourceLine::class, 'source_line_id');
    }

    public function salesLine(): BelongsTo
    {
        return $this->belongsTo(SalesLineSnapshot::class, 'sales_line_snapshot_id');
    }
}
