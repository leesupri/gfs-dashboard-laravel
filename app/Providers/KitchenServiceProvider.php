<?php

namespace App\Providers;

use App\Repositories\Kitchen\ActivityEventRepository;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Repositories\Kitchen\ConfigSnapshotRepository;
use App\Repositories\Kitchen\KitchenRecordRepository;
use App\Repositories\Kitchen\SalesSnapshotRepository;
use App\Services\Kitchen\Activity\ActivityLogParser;
use App\Services\Kitchen\Clock\ClockEvidence;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Collector\FailureClassifier;
use App\Services\Kitchen\Collector\KitchenCollector;
use App\Services\Kitchen\Collector\PollingPolicy;
use App\Services\Kitchen\Collector\RealSleeper;
use App\Services\Kitchen\Collector\Sleeper;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Routing\RoutingDiagnostics;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Investigation\OrderSearch;
use App\Services\Kitchen\Matching\KitchenLineMatcher;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Routing\RoutingResolver;
use App\Services\Kitchen\Simulation\SimulationMode;
use App\Services\Kitchen\Source\SourceConnectionFactory;
use App\Services\Kitchen\Source\SourceGuard;
use App\Services\Kitchen\Sync\ActivitySync;
use App\Services\Kitchen\Sync\ConfigSync;
use App\Services\Kitchen\Sync\KitchenSync;
use App\Services\Kitchen\Sync\SalesSync;
use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

/**
 * Wiring for the Kitchen Operations collector (Phase 1) and the Exception Management Centre (Phase 1A). Registers services and one guard (no
 * migrate command may target Quinos). Nothing runs unless a kitchen:* command is invoked, and
 * the schedule entry exists only when KITCHEN_COLLECTOR_ENABLED=true (routes/console.php).
 */
class KitchenServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Development simulation (KITCHEN_SIMULATION=1, APP_ENV local only): every connection, the session and
        // the cache move to storage/app/kitchen-simulation before anything connects. No-op otherwise.
        SimulationMode::apply($this->app);

        $this->app->bind(Sleeper::class, RealSleeper::class);
        $this->app->singleton(SourceGuard::class);
        $this->app->singleton(SourceConnectionFactory::class);

        $collector = fn () => (array) config('kitchen.collector');

        $this->app->bind(PollingPolicy::class, fn () => new PollingPolicy($collector()));
        $this->app->bind(KitchenLineMatcher::class, fn (Application $app) => new KitchenLineMatcher(
            $app->make(SalesSnapshotRepository::class), (array) config('kitchen.matching')));

        // Phase 1A: Exception Management Centre and Order Investigation (application database only).
        $this->app->bind(ExceptionRecorder::class, fn () => new ExceptionRecorder((array) config('kitchen.exceptions')));
        $this->app->bind(IntegrityChecker::class, fn (Application $app) => new IntegrityChecker($app->make(ExceptionRecorder::class), self::kitchenConfig($app)));
        // Phase 2: station configuration and routing diagnostics (application database only).
        $this->app->bind(ConfigIntegrityChecker::class, fn (Application $app) => new ConfigIntegrityChecker($app->make(ExceptionRecorder::class), self::kitchenConfig($app)));
        $this->app->bind(RoutingDiagnostics::class, fn (Application $app) => new RoutingDiagnostics(self::kitchenConfig($app)));
        // Phase 3: Live Kitchen Monitor and station acknowledgement (application database only).
        // Settings changed in the portal (kitchen_settings) overlay the config for every checker.
        $this->app->scoped(KitchenSettings::class);
        $this->app->bind(AcknowledgementChecker::class, fn (Application $app) => new AcknowledgementChecker(
            $app->make(ExceptionRecorder::class), $app->make(KitchenSettings::class), self::kitchenConfig($app)));
        $this->app->bind(MonitorFeed::class, fn (Application $app) => new MonitorFeed($app->make(KitchenSettings::class)));
        $this->app->bind(OrderSearch::class, fn () => new OrderSearch((array) config('kitchen.investigation')));
        $this->app->bind(OrderInvestigation::class, fn (Application $app) => new OrderInvestigation(self::kitchenConfig($app)));

        $this->app->bind(KitchenCollector::class, function (Application $app) use ($collector) {
            $cfg = $collector();
            $routing = new RoutingResolver();
            $sales = $app->make(SalesSnapshotRepository::class);
            $state = $app->make(CollectorStateRepository::class);
            $lookback = (int) $cfg['reconcile']['lookback_ids'];

            return new KitchenCollector(
                $app->make(SourceConnectionFactory::class),
                $app->make(SourceGuard::class),
                $state,
                new ConfigSync($app->make(ConfigSnapshotRepository::class), $state, $routing, (int) $cfg['slow_cycle_seconds']),
                new ActivitySync(new ActivityLogParser(), $app->make(ActivityEventRepository::class), $sales,
                    (int) $cfg['batch']['activity_logs'], $lookback),
                new KitchenSync($app->make(KitchenRecordRepository::class), $routing, (array) $cfg['batch'], $lookback, (array) $cfg['recheck']),
                new SalesSync($sales, $app->make(ActivityEventRepository::class), $routing, (int) $cfg['batch']['sales_lines'], $lookback),
                $app->make(KitchenLineMatcher::class),
                new CoverageTracker((int) $cfg['coverage_max_lag_seconds']),
                new ClockEvidence(),
                $cfg,
                WorkItemBuilder::tablesReady() ? new WorkItemBuilder((int) config('kitchen.monitor.timing_tolerance_seconds', 120)) : null,
            );
        });

        $this->app->bind(CollectorRunner::class, fn (Application $app) => new CollectorRunner(
            $app->make(KitchenCollector::class),
            $app->make(CollectorStateRepository::class),
            $app->make(SourceConnectionFactory::class),
            new FailureClassifier(),
            $app->make(PollingPolicy::class),
            $app->make(Sleeper::class),
            $collector(),
        ));
    }

    /** config('kitchen') with the portal settings (kitchen_settings) applied, once they are migrated. */
    private static function kitchenConfig(Application $app): array
    {
        $settings = $app->make(KitchenSettings::class);

        return $settings->ready() ? $settings->effectiveConfig() : (array) config('kitchen');
    }

    public function boot(): void
    {
        if (SimulationMode::active()) {
            View::share('kitchenSimulation', true);
            Vite::useHotFile(SimulationMode::directory() . '/vite.hot');   // never created: built assets, not the dev server
        }

        // Kitchen Monitor limits, one counter per staff member and endpoint. A plain throttle:N,1 is keyed
        // by client IP here (the portal session is not Laravel auth), so every screen behind one address
        // would share it, and polling would use up the acknowledgement allowance.
        $staffKey = fn (string $prefix) => fn (Request $r) => $prefix . ':' . ($r->session()->get('staff_user_id') ?? 'ip:' . $r->ip());
        RateLimiter::for('kitchen-monitor-feed', fn (Request $r) => Limit::perMinute(240)->by($staffKey('kmf')($r)));      // ~20 screens on one login at 5 s
        RateLimiter::for('kitchen-monitor-ack', fn (Request $r) => Limit::perMinute(120)->by($staffKey('kma')($r)));

        // Never let a migrate command touch Quinos (it would create Laravel's migrations table there).
        Event::listen(CommandStarting::class, function (CommandStarting $e) {
            $database = $e->input->getParameterOption('--database', null, true);
            KitchenMigrationGuard::refuseMigrateCommandOnQuinos($e->command, is_string($database) ? $database : null);
        });
    }
}
