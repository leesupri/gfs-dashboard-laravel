<?php

namespace App\Services\Kitchen\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Optional kitchen columns that a later migration adds, checked once per process and database. Until the migration has
 * run (it is applied by hand, with approval), the code that would use them behaves as before: nothing fails, nothing is
 * written, and the analytics report the feature as unavailable.
 */
final class KitchenSchema
{
    /** @var array<string, bool> */
    private static array $cache = [];

    /** Phase 6C.1A: kitchen_bill_snapshots.source_business_date (2026_12_31_000001). */
    public static function hasBusinessDate(): bool
    {
        $connection = (string) config('kitchen.app_connection', 'mysql');
        $key = $connection . ':' . (string) config("database.connections.{$connection}.database") . ':business_date';

        return self::$cache[$key] ??= Schema::connection($connection)->hasColumn('kitchen_bill_snapshots', 'source_business_date');
    }

    /**
     * Any other optional schema, checked once per process and database: $check receives the schema builder.
     * Phase 6C.2C: routing_rules (2027_01_01_000001).
     *
     * @param callable(\Illuminate\Database\Schema\Builder): bool $check
     */
    public static function has(string $feature, callable $check): bool
    {
        $connection = (string) config('kitchen.app_connection', 'mysql');
        $key = $connection . ':' . (string) config("database.connections.{$connection}.database") . ':' . $feature;

        return self::$cache[$key] ??= (bool) $check(Schema::connection($connection));
    }

    /** Forget what was checked (tests that migrate a fresh database). */
    public static function flush(): void
    {
        self::$cache = [];
    }
}
