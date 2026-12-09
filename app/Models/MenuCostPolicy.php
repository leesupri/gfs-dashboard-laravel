<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cost thresholds for one department, category or item (null = inherit). App DB only. */
class MenuCostPolicy extends Model
{
    protected $connection = 'mysql';

    public const SCOPES = ['department' => 'Department', 'category' => 'Category', 'item' => 'Item'];

    protected $fillable = ['scope', 'scope_id', 'scope_name', 'warning_pct', 'high_pct', 'increase_pct', 'updated_by'];

    protected $casts = [
        'scope_id'     => 'integer',
        'warning_pct'  => 'float',
        'high_pct'     => 'float',
        'increase_pct' => 'float',
    ];
}
