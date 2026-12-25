<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Facades\Mail;
use Illuminate\Http\Client\Factory as HttpFactory;
use App\Mail\DefaultReplyTo;
use App\Mail\Graph\GraphMailTransport;
use App\Mail\Graph\GraphTokenProvider;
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
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Exact rate-limit counters on the database cache store (App\Support\RateLimiting\ExactRateLimiter).
        // extend(), not singleton(): the cache provider is deferred and would register its own limiter over ours.
        $this->app->extend(\Illuminate\Cache\RateLimiter::class, fn ($limiter) => \App\Support\RateLimiting\ExactRateLimiter::from($limiter));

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

    /**
     * Front-end assets (@vite).
     *  - Production never uses the Vite dev server: a stray public/hot (left by `npm run dev`, or
     *    copied with the project folder) would make every page load its scripts from
     *    http://localhost:5173, which HTTPS pages block as mixed content.
     *  - Built assets are same-origin and root-relative (/build/assets/...), so they follow the page's
     *    own scheme and host (HTTPS through the tunnel, HTTP on the LAN). ASSET_URL, when set, wins.
     */
    public static function configureVite(bool $production): void
    {
        if ($production) {
            Vite::useHotFile(storage_path('framework/vite-dev-server-not-used-in-production'));
        }
        Vite::createAssetPathsUsing(fn (string $path, ?bool $secure = null) => config('app.asset_url')
            ? asset($path, $secure)
            : '/' . ltrim($path, '/'));
    }

    public function boot(): void
    {
        self::configureVite($this->app->environment('production'));

        // MAIL_MAILER=graph: Microsoft Graph sendMail (config/mail.php mailers.graph).
        Mail::extend('graph', function (array $config) {
            $http = $this->app->make(HttpFactory::class);
            $cache = $this->app->make('cache')->store($config['cache_store'] ?? null);

            return new GraphMailTransport($config, new GraphTokenProvider($config, $cache, $http), $http);
        });
        // Replies go to the support mailbox unless the Mailable sets its own Reply-To (any mailer).
        Event::listen(MessageSending::class, [DefaultReplyTo::class, 'handle']);

        // Every POST /login, successful or not (backstop under the failed-attempt layers in
        // App\Services\Auth\LoginThrottle): per verified visitor address, or one broader limit per
        // shared source (LAN through the Docker gateway), never on a spoofable header.
        RateLimiter::for('login', function (Request $r) {
            $cfg = (array) config('auth.login_throttle');
            $ip = \App\Helpers\ClientIp::verified($r);

            return $ip !== null
                ? Limit::perMinute(max(1, (int) $cfg['requests_per_ip']))->by('login-req:ip:' . sha1($ip))
                : Limit::perMinute(max(1, (int) $cfg['requests_per_shared_source']))->by('login-req:src:' . sha1((string) $r->server('REMOTE_ADDR')));
        });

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
