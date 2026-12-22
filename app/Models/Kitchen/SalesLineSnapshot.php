<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesLineSnapshot extends KitchenModel
{
    protected $table = 'kitchen_sales_line_snapshots';

    protected $casts = [
        'quantity' => 'float',
        'void_quantity' => 'float',
        'kds_printer_ids' => 'array',
        'observed_late' => 'boolean',
        'source_created_at' => 'datetime',
        'source_void_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'removed_detected_at' => 'datetime',
    ];

    public function history(): HasMany
    {
        return $this->hasMany(SalesLineHistory::class, 'sales_line_snapshot_id');
    }

    public function links(): HasMany
    {
        return $this->hasMany(LineLink::class, 'sales_line_snapshot_id');
    }

    /** Quantity still ordered: quantity - voidQuantity, as Quinos records it. */
    public function effectiveQuantity(): float
    {
        return (float) $this->quantity - (float) $this->void_quantity;
    }
}
