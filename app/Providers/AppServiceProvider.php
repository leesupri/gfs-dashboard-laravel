<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use App\Models\StaffUser;
use App\Services\Reports\ReportCacheHealth;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheOverrides;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\ReportQueryProbe;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Smart Report Cache (config/report_cache.php).
        // Per-report settings changed on the management page are merged over the config.
        $this->app->singleton(ReportCacheRegistry::class, fn () => new ReportCacheRegistry(
            ReportCacheOverrides::apply((array) config('report_cache.reports', []), ReportCacheOverrides::load()),
        ));
        $this->app->singleton(ReportQueryProbe::class);
        $this->app->singleton(ReportCacheKey::class, fn () => new ReportCacheKey(
            (string) config('report_cache.key_prefix', 'gfs:report'),
            (int) config('report_cache.schema_version', 1),
            (string) config('report_cache.timezone', config('app.timezone')),
        ));
        $this->app->singleton(ReportCacheManager::class, fn ($app) => new ReportCacheManager(
            $app->make(ReportCacheRegistry::class),
            $app->make(ReportCacheKey::class),
            (array) config('report_cache', []),
        ));
        $this->app->singleton(ReportCacheWarmer::class, fn ($app) => new ReportCacheWarmer(
            $app->make(ReportCacheManager::class),
            (array) config('report_cache', []),
        ));
    }

    public function boot(): void
    {
        // Report cache management actions: limited per staff account (not per IP, so staff
        // behind one restaurant network do not share a limit), separately per action group.
        RateLimiter::for('report-cache', fn (Request $r) => Limit::perMinute(10)->by('rc:' . ($r->session()->get('staff_user_id') ?? $r->ip())));
        RateLimiter::for('report-cache-prune', fn (Request $r) => Limit::perMinute(3)->by('rcp:' . ($r->session()->get('staff_user_id') ?? $r->ip())));

        // Report cache health: remember when the scheduler last ran a task (Settings → Report Cache).
        Event::listen(ScheduledTaskFinished::class, function (ScheduledTaskFinished $e) {
            try {
                app(ReportCacheHealth::class)->recordSchedulerRun((string) ($e->task->command ?? $e->task->description), (int) ($e->task->exitCode ?? 0));
            } catch (\Throwable) {
                // Monitoring only; never affects the scheduled task.
            }
        });

        // Report cache: when the Quinos connection is re-established while this process owns an
        // in-flight marker or background slot (Laravel retries a query after a lost connection),
        // record the new connection id so the retried query is not mistaken for a finished one.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $e) {
            if ($e->connectionName !== 'reports_mysql' || !$this->app->resolved(ReportCacheManager::class)) {
                return;
            }
            try {
                $this->app->make(ReportCacheManager::class)->gate()->onReconnect();
            } catch (\Throwable) {
                // Best effort; background work also checks the process list itself (backgroundAdmission).
            }
        });

        // Gate for opcodesio/log-viewer — checks the app's own session-based auth
        // and the staff user's route permission for 'log-viewer.index'.
        LogViewer::auth(function ($request) {
            $staffUserId = $request->session()->get('staff_user_id');

            if (!$staffUserId) {
                return false;
            }

            $staff = StaffUser::find($staffUserId);

            return $staff && $staff->hasAccess('log-viewer.index');
        });
    }
}
