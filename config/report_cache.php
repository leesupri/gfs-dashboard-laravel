<?php

/*
|--------------------------------------------------------------------------
| Smart Report Cache
|--------------------------------------------------------------------------
|
| Caches the calculated data of approved, read-only reports. Only reports
| registered under "reports" below are cached; every other report keeps its
| original behaviour. See docs/report-cache.md.
|
| All cache entries, locks and run history live in the application database
| (db_gfs_dashboard). Nothing is ever written to the Quinos database.
|
*/

return [

    // Master switch. false = every report computes live, exactly as before.
    'enabled' => env('REPORT_CACHE_ENABLED', true),

    // Scheduled pre-loading (php artisan reports:warm-cache, run by the scheduler).
    // Off by default: turn on after reviewing the pilot.
    'warming' => env('REPORT_CACHE_WARMING', false),

    // Shared store: database driver on the app connection (see config/cache.php "reports").
    // The app and scheduler containers both reach it, so locks are shared.
    'store' => env('REPORT_CACHE_STORE', 'reports'),

    // Bump to invalidate every entry at once (e.g. after a change to the envelope format).
    'schema_version' => 1,

    'key_prefix' => 'gfs:report',

    'timezone' => env('REPORT_CACHE_TIMEZONE', 'Asia/Jakarta'),

    /*
    | Resource limits. Every value is clamped to safe bounds by
    | App\Services\Reports\ReportCacheLimits (shown on the Configuration tab), so a typo
    | here cannot disable a limit.
    */
    'limits' => [
        'max_payload_kb'         => 1024,  // larger results are returned but not stored (64..4096)
        'max_entries'            => 200,   // per report; oldest evicted on write (10..1000)
        'budget_mb'              => 128,   // all reports together; oldest evicted on write (16..1024)
        'lock_seconds'           => 300,   // lease of a per-key calculation lock (60..1800)
        'lock_wait_seconds'      => 30,    // how long a request waits for another request's calculation
        'warm_lock_seconds'      => 3600,  // lease of the warming-run lock (300..7200)
        'max_query_seconds'      => 1800,  // a calculation is presumed running this long unless Quinos says it ended
        'background_global_slots' => 1,    // background calculations at once in the whole installation (1..4)
        'background_light_slots' => 2,     // light background calculations at once; heavy is always 1
        'budget_lock_wait'       => 5,     // seconds a write waits for the budget check
        'manual_cooldown'        => 60,    // seconds between manual refreshes of the same entry
        'stats_retention_days'   => 14,
        'run_retention_days'     => 30,
        'heartbeat_max_age'      => 1800,  // scheduler heartbeat older than this = "expired" (600..7200)
        'foreground_heavy_slots' => 2,     // cold page calculations of heavy/critical reports at once (1..4)
        'foreground_wait_seconds'=> 10,    // a visit waits this long for such a slot, then gets "busy, retry" (1..30)
        'busy_query_seconds'     => 10,    // any own Quinos query running this long pauses background starts (2..600)
    ],

    /*
    | Adaptive protection for BACKGROUND work (App\Services\Reports\ReportCacheAdaptive).
    | Classes come from the median of each report's recent calculations; a report is only ever
    | made MORE restrictive than its configured weight, never lighter. Visitors' pages are never
    | blocked by this. Values are clamped by ReportCacheLimits::adaptive().
    */
    'adaptive' => [
        'enabled'           => env('REPORT_CACHE_ADAPTIVE', true),
        'samples'           => 10,     // most recent measured calculations considered
        'min_samples'       => 3,      // fewer than this: configured class only
        'window_hours'      => 72,     // only calculations this recent count
        'moderate_ms'       => 1000,   // light < 1 s ≤ moderate
        'heavy_ms'          => 5000,   // moderate < 5 s ≤ heavy
        'critical_ms'       => 30000,  // heavy < 30 s ≤ critical
        'failure_threshold' => 3,      // consecutive failures before a cooldown
        'failure_cooldown'  => 1800,   // seconds without automatic retries after that
        'slow_factor'       => 3,      // a calculation this many × its typical time counts as slow
        'slow_ping_ms'      => 1000,   // SELECT 1 slower than this (3 in a row) = slow source
        'slow_hold'         => 900,    // warming stays paused this long after the last slow sign
        'recovery_seconds'  => 1800,   // then light reports only, one per run, for this long
    ],

    /*
    | Processing windows for scheduled warming (Asia/Jakarta). "light" reports may warm
    | in any window listed; "heavy" ones only where allowed. Outside every window nothing
    | is warmed. "after_eod" windows additionally require today's EOD to be closed in Quinos.
    */
    'windows' => [
        'pre_open'  => ['from' => '06:00', 'to' => '08:30', 'allow' => ['light', 'heavy']],
        'operating' => ['from' => '08:30', 'to' => '18:00', 'allow' => ['light']],
        'evening'   => ['from' => '18:00', 'to' => '23:30', 'allow' => ['light']],
        'after_eod' => ['from' => '18:00', 'to' => '23:30', 'allow' => ['heavy'], 'requires_eod_closed' => true],
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered reports
    |--------------------------------------------------------------------------
    |
    | key => policy. "source" must implement App\Services\Reports\Contracts\CacheableReport.
    | Freshness is in seconds:
    |   current  — the range includes today's business date (data still changing)
    |   history  — the range is entirely in the past
    | fresh      — served straight from cache
    | max_stale — after "fresh", the previous result may be shown (marked stale) while it
    |             refreshes in the background; beyond this it is never shown.
    |
    */
    'reports' => [

        'dashboard' => [
            'name'         => 'Dashboard',
            'route'        => 'dashboard',
            'permission'   => 'dashboard',
            'source'       => App\Services\Reports\Sources\DashboardOverviewSource::class,
            'strategy'     => 'scheduled',
            'enabled'      => true,
            // 2 (v1.1.3): the data gained topRevenue (Top Products, Revenue view). Version-1
            // entries have no such key, so they get new keys rather than being served.
            // 3 (v1.1.4): Top Products leaves modifiers out and counts items sold by weight in
            // 250 g packs; version-2 lists hold modifiers and grams.
            'calc_version' => 3,
            'scope'        => 'global',
            'weight'       => 'light',
            'priority'     => 10,
            'current'      => ['fresh' => 600,   'max_stale' => 1800],
            'history'      => ['fresh' => 21600, 'max_stale' => 86400],
            'warm'         => ['enabled' => true, 'interval' => 600, 'targets' => ['today']],
        ],

        'summary-sales' => [
            'name'         => 'Summary Sales',
            'route'        => 'summarySales.index',
            'permission'   => 'summarySales.index',
            'source'       => App\Services\Reports\Sources\SummarySalesSource::class,
            'strategy'     => 'scheduled',
            'enabled'      => true,
            'calc_version' => 1,
            'scope'        => 'global',
            'weight'       => 'heavy',
            'priority'     => 20,
            'current'      => ['fresh' => 900,   'max_stale' => 2700],
            'history'      => ['fresh' => 21600, 'max_stale' => 86400],
            // Heavy (≈6 s per run): not pre-loaded until reviewed. Requests are still cached.
            'warm'         => ['enabled' => false, 'interval' => 900, 'targets' => ['today', 'yesterday']],
        ],

        /*
        | Daily Reports group. Cached when visited (on-demand); not pre-loaded — they are
        | quick to calculate, so warming would only add load on Quinos. Today's figures are
        | at most 5 min old (then shown as stale up to 15 min while they refresh).
        | Excel exports of these reports always calculate live.
        */
        'daily-category' => [
            'name'         => 'Daily Category Sales',
            'route'        => 'reports.dailyCategory',
            'permission'   => 'reports.dailyCategory',
            'source'       => App\Services\Reports\Sources\DailyCategorySource::class,
            'strategy'     => 'on-demand',
            'enabled'      => true,
            'calc_version' => 1,
            'scope'        => 'global',
            'weight'       => 'light',
            'priority'     => 30,
            'current'      => ['fresh' => 300,   'max_stale' => 900],
            'history'      => ['fresh' => 21600, 'max_stale' => 86400],
            'warm'         => ['enabled' => false, 'interval' => 900, 'targets' => ['today']],
        ],

        'daily-hour' => [
            'name'         => 'Daily Hour Sales',
            'route'        => 'reports.dailyHour',
            'permission'   => 'reports.dailyHour',
            'source'       => App\Services\Reports\Sources\DailyHourSource::class,
            'strategy'     => 'on-demand',
            'enabled'      => true,
            'calc_version' => 1,
            'scope'        => 'global',
            'weight'       => 'light',
            'priority'     => 31,
            'current'      => ['fresh' => 300,   'max_stale' => 900],
            'history'      => ['fresh' => 21600, 'max_stale' => 86400],
            'warm'         => ['enabled' => false, 'interval' => 900, 'targets' => ['today']],
        ],

        // Category and item-search filters are part of the key.
        'daily-item-count' => [
            'name'         => 'Daily Item Count',
            'route'        => 'reports.dailyItemCount',
            'permission'   => 'reports.dailyItemCount',
            'source'       => App\Services\Reports\Sources\DailyItemCountSource::class,
            'strategy'     => 'on-demand',
            'enabled'      => true,
            'calc_version' => 1,
            'scope'        => 'global',
            'weight'       => 'light',
            'priority'     => 32,
            'current'      => ['fresh' => 300,   'max_stale' => 900],
            'history'      => ['fresh' => 21600, 'max_stale' => 86400],
            'warm'         => ['enabled' => false, 'interval' => 900, 'targets' => ['today']],
        ],

        // ≈4.5 s per calculation. Each filter combination and each page of 100 rows is one entry.
        'activity-log' => [
            'name'         => 'Activity Logs',
            'route'        => 'reports.activityLog',
            'permission'   => 'reports.activityLog',
            'source'       => App\Services\Reports\Sources\ActivityLogSource::class,
            'strategy'     => 'on-demand',
            'enabled'      => true,
            'calc_version' => 1,
            'scope'        => 'global',
            'weight'       => 'heavy',
            'priority'     => 33,
            'current'      => ['fresh' => 120,   'max_stale' => 300],   // audit trail: kept close to live
            'history'      => ['fresh' => 21600, 'max_stale' => 86400],
            'warm'         => ['enabled' => false, 'interval' => 900, 'targets' => ['today']],
        ],

    ],

];
