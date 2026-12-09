<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Validated recipe-cost state of one sales item at one time. Immutable; pruned by age and count. */
class MenuCostSnapshot extends Model
{
    protected $connection = 'mysql';

    public const UPDATED_AT = null;

    protected $fillable = [
        'item_id', 'item_code', 'item_name', 'price_level', 'cost_basis', 'price', 'price_source', 'cost_source', 'cost',
        'cost_pct', 'margin', 'severity', 'complete', 'ingredients', 'state_hash', 'calculated_at',
    ];

    protected $casts = [
        'item_id'       => 'integer',
        'price_level'   => 'integer',
        'price'         => 'float',
        'cost'          => 'float',
        'cost_pct'      => 'float',
        'margin'        => 'float',
        'complete'      => 'boolean',
        'ingredients'   => 'array',
        'calculated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Cost snapshots are immutable.');
        });
    }
}
