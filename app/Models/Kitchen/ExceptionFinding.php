<?php

namespace App\Models\Kitchen;

/** Append-only: one finding with its evidence class and source (exception-management.md, 4). */
class ExceptionFinding extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_exception_findings';

    protected $casts = ['source_at' => 'datetime', 'observed_at' => 'datetime', 'created_at' => 'datetime'];
}
