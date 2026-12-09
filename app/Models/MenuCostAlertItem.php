<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Calculation snapshot of one item in an alert. Immutable: historical alerts must not change
 * when Quinos costs change later, so updates are refused.
 */
class MenuCostAlertItem extends Model
{
    protected $connection = 'mysql';

    protected $fillable = [
        'alert_id', 'item_id', 'item_code', 'item_name', 'department', 'category', 'price', 'price_source', 'cost_source',
        'cost', 'cost_pct', 'margin', 'cm_unit', 'qty', 'net_sales', 'cm_total', 'cost_at_sale', 'class',
        'severity', 'complete', 'reasons', 'thresholds', 'previous', 'ingredients',
    ];

    protected $casts = [
        'item_id'      => 'integer',
        'price'        => 'float',
        'cost'         => 'float',
        'cost_pct'     => 'float',
        'margin'       => 'float',
        'cm_unit'      => 'float',
        'qty'          => 'float',
        'net_sales'    => 'float',
        'cm_total'     => 'float',
        'cost_at_sale' => 'float',
        'complete'     => 'boolean',
        'reasons'      => 'array',
        'thresholds'   => 'array',
        'previous'     => 'array',
        'ingredients'  => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('Alert item snapshots are immutable.');
        });
    }

    public function alert(): BelongsTo
    {
        return $this->belongsTo(MenuCostAlert::class, 'alert_id');
    }
}
