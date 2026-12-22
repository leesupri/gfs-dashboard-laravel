<?php

namespace App\Models\Kitchen;

class CoveragePeriod extends KitchenModel
{
    protected $table = 'kitchen_coverage_periods';

    protected $casts = [
        'covered_from' => 'datetime',
        'covered_to' => 'datetime',
    ];
}
