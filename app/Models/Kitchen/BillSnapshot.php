<?php

namespace App\Models\Kitchen;

use Illuminate\Database\Eloquent\Relations\HasMany;

class BillSnapshot extends KitchenModel
{
    protected $table = 'kitchen_bill_snapshots';

    protected $casts = [
        'closed' => 'boolean',
        'void_check' => 'boolean',
        'source_opened_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'closed_seen_at' => 'datetime',
    ];

    public function history(): HasMany
    {
        return $this->hasMany(BillHistory::class, 'bill_snapshot_id');
    }
}
