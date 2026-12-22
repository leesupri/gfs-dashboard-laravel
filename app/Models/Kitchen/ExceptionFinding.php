<?php

namespace App\Models\Kitchen;

use Illuminate\Support\Facades\Schema;

/** Append-only: one finding with its evidence class and source (exception-management.md, 4). */
class ExceptionFinding extends KitchenModel
{
    public const UPDATED_AT = null;

    protected $table = 'kitchen_exception_findings';

    protected $casts = ['source_at' => 'datetime', 'observed_at' => 'datetime', 'created_at' => 'datetime', 'suggested_steps' => 'array'];

    private static ?bool $hasSteps = null;

    /** Phase 2 column; absent until 2026_12_24_000002 is run (the Phase 1A pages keep working without it). */
    public static function hasSteps(): bool
    {
        return self::$hasSteps ??= Schema::connection((string) config('kitchen.app_connection'))->hasColumn('kitchen_exception_findings', 'suggested_steps');
    }

    /** A finding row with its suggested steps, when the column exists. */
    public static function withSteps(array $row, ?array $steps): array
    {
        return self::hasSteps() ? $row + ['suggested_steps' => $steps === [] ? null : $steps] : $row;
    }

    public static function forgetSchema(): void
    {
        self::$hasSteps = null;
    }
}
