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
        'background_global_slots'=> [1, 1, 4, 'slots'],        // background calculations at once, all weights together
        'background_light_slots' => [2, 1, 4, 'slots'],        // concurrent light background calculations (heavy: always 1)
        'budget_lock_wait'       => [5, 1, 30, 's'],
        'manual_cooldown'        => [60, 10, 3600, 's'],
        'stats_retention_days'   => [14, 1, 90, 'days'],
        'run_retention_days'     => [30, 7, 90, 'days'],
        'heartbeat_max_age'      => [1800, 600, 7200, 's'],    // scheduler heartbeat older than this = expired
        'foreground_heavy_slots' => [2, 1, 4, 'slots'],        // cold page calculations of heavy/critical reports at once (Phase 2.2)
        'foreground_wait_seconds'=> [10, 1, 30, 's'],          // a visit waits this long for a foreground heavy slot
        'busy_query_seconds'     => [10, 2, 600, 's'],         // a Quinos query of this account running this long pauses background starts
    ];

    /**
     * Adaptive protection (ReportCacheAdaptive). name => [default, min, max, unit].
     * Thresholds are kept in order: moderate < heavy < critical.
     */
    public const ADAPTIVE = [
        'samples'           => [10, 3, 50, 'runs'],        // most recent calculations considered per report
        'min_samples'       => [3, 2, 20, 'runs'],         // fewer → the configured class is used
        'window_hours'      => [72, 6, 336, 'h'],          // only calculations this recent count
        'moderate_ms'       => [1000, 200, 10000, 'ms'],   // typical time from here: moderate
        'heavy_ms'          => [5000, 1000, 60000, 'ms'],  // heavy
        'critical_ms'       => [30000, 5000, 600000, 'ms'], // critical slow report
        'failure_threshold' => [3, 2, 20, 'failures'],     // consecutive failures before a cooldown
        'failure_cooldown'  => [1800, 300, 21600, 's'],
        'slow_factor'       => [3, 2, 20, '×'],            // a calculation this many times its typical time is "slow"
        'slow_ping_ms'      => [1000, 100, 30000, 'ms'],   // SELECT 1 slower than this is "slow"
        'slow_hold'         => [900, 300, 7200, 's'],      // warming stays paused this long after the last slow sign
        'recovery_seconds'  => [1800, 300, 7200, 's'],     // then one light report per warming run for this long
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

    public static function adaptive(array $configured): array
    {
        $out = ['enabled' => (bool) ($configured['enabled'] ?? true)];
        foreach (self::ADAPTIVE as $name => [$default, $min, $max]) {
            $value      = $configured[$name] ?? $default;
            $out[$name] = is_numeric($value) ? max($min, min($max, (int) $value)) : $default;
        }
        $out['min_samples'] = min($out['min_samples'], $out['samples']);
        $out['heavy_ms']    = max($out['heavy_ms'], $out['moderate_ms'] + 1);
        $out['critical_ms'] = max($out['critical_ms'], $out['heavy_ms'] + 1);

        return $out;
    }
}
