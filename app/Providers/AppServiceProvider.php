<?php

namespace App\Providers;

use App\Models\StaffUser;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use Illuminate\Support\ServiceProvider;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Smart Report Cache (config/report_cache.php).
        $this->app->singleton(ReportCacheRegistry::class, fn () => new ReportCacheRegistry(config('report_cache.reports', [])));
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
