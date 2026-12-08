<?php

namespace App\Services\Reports;

/**
 * Resource limits of the report cache, clamped to safe bounds. Every component reads its
 * limits through here, so a typo or extreme value in config/.env can never disable a guard.
 */
final class ReportCacheLimits
{
    /** name => [default, min, max, unit] */
    public const BOUNDS = [
        'max_payload_kb'         => [1024, 64, 4096, 'KB'],    // one cache entry
        'max_entries'            => [200, 10, 1000, 'entries'], // per report
        'budget_mb'              => [128, 16, 1024, 'MB'],     // all reports together
        'lock_seconds'           => [300, 60, 1800, 's'],      // per-key calculation lock lease
        'lock_wait_seconds'      => [30, 1, 60, 's'],          // a page request waiting for another calculation
        'warm_lock_seconds'      => [3600, 300, 7200, 's'],    // lease of one warming run
        'max_query_seconds'      => [1800, 300, 7200, 's'],    // how long an unverifiable calculation is assumed to still run
        'background_light_slots' => [2, 1, 4, 'slots'],        // concurrent light background calculations (heavy: always 1)
        'budget_lock_wait'       => [5, 1, 30, 's'],
        'manual_cooldown'        => [60, 10, 3600, 's'],
        'stats_retention_days'   => [14, 1, 90, 'days'],
        'run_retention_days'     => [30, 7, 90, 'days'],
    ];

    public static function from(array $configured): array
    {
        $out = [];
        foreach (self::BOUNDS as $name => [$default, $min, $max]) {
            $value      = $configured[$name] ?? $default;
            $out[$name] = is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
        }

        return $out;
    }
}
