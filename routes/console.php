<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled Tasks
|--------------------------------------------------------------------------
|
| Run  php artisan schedule:run  every minute via cron:
|   * * * * * cd /path-to-project && php artisan schedule:run >> /dev/null 2>&1
|
*/

// Check EOD every 30 minutes and send cost alert if over threshold
Schedule::command('cost:check-daily')
    ->everyThirtyMinutes()
    ->between('18:00', '23:59')   // Only check during realistic EOD hours
    ->withoutOverlapping()
    ->runInBackground();

// Daily scheduled report email (Settings → Scheduled Report Email).
// Runs every 5 minutes; the command itself sends once per day after the configured time.
Schedule::command('reports:email-scheduled')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Keep one year of report email history.
Schedule::command('model:prune', ['--model' => [\App\Models\ReportEmailLog::class]])->daily();

// ── Smart Report Cache (config/report_cache.php, docs/report-cache.md) ────────
// Pre-loads approved reports one at a time. The command itself does nothing unless
// REPORT_CACHE_WARMING=true, warming is not paused, and the time is inside a processing
// window. Runs at :05/:15/:25… so it never starts together with cost:check-daily (:00/:30).
Schedule::command('reports:warm-cache --scheduled')
    ->cron('5-55/10 * * * *')
    ->withoutOverlapping(20);

// Phase 6E.3C Part B: expired rate-limit counters, only when the limiter counts in a database store
// (CACHE_LIMITER_STORE=limiter, not set by default). Its own prefix only; nothing else in the cache table.
if (config('cache.stores.' . (config('cache.limiter') ?: config('cache.default')) . '.driver') === 'database') {
    Schedule::command('portal:limiter-prune')->hourlyAt(17)->withoutOverlapping();
}

// Remove expired report-cache entries and old run history (report-cache tables only).
Schedule::command('reports:prune-cache')
    ->dailyAt('03:40')
    ->withoutOverlapping();

// ── Menu Engineering cost alerts (Settings → Menu Cost Alerts, docs/menu-cost-alerts.md) ──
// Retries due deliveries, then runs the daily/weekly tasks only when an administrator has enabled
// them (everything automatic is OFF by default). The calculation itself only runs inside the
// report-cache processing windows for heavy work and takes the background slot. Runs at
// :03/:13/:23… so it never starts together with cost:check-daily or reports:warm-cache.
Schedule::command('menu-cost:run')
    ->cron('3-53/10 * * * *')
    ->withoutOverlapping(60);

// ── Kitchen Operations collector (Phase 1, docs/kitchen-operations/) ─────────────
// Read-only shadow collector. Registered only when KITCHEN_COLLECTOR_ENABLED=true (OFF by default).
// In production the collector also refuses to read Quinos unless KITCHEN_ALLOW_PRODUCTION_SOURCE=true,
// which needs gates G1-G3 signed off (docs/kitchen-operations/production-verification.md).
if (config('kitchen.collector.enabled')) {
    Schedule::command('kitchen:collect --scheduled')
        ->everyMinute()
        ->withoutOverlapping(3)
        ->runInBackground();

    // Keep 30 days of collector run records.
    Schedule::command('model:prune', ['--model' => [\App\Models\Kitchen\CollectorRun::class]])
        ->dailyAt('03:50')
        ->withoutOverlapping();
}

// ── Kitchen Operations exception detection (Phase 1A) ───────────────────────────
// Integrity checks over the local snapshots (application database only; never Quinos).
// Registered only when KITCHEN_EXCEPTION_DETECTION_ENABLED=true (OFF by default). Sends nothing.
if (config('kitchen.exceptions.detection_enabled')) {
    Schedule::command('kitchen:check --scheduled')
        ->everyMinute()
        ->withoutOverlapping(5)
        ->runInBackground();
}
