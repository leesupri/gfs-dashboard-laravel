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
use App\Services\Kitchen\Routing\RoutingResolver;
use App\Services\Kitchen\Source\SourceConnectionFactory;
use App\Services\Kitchen\Source\SourceGuard;
use App\Services\Kitchen\Sync\ActivitySync;
use App\Services\Kitchen\Sync\ConfigSync;
use App\Services\Kitchen\Sync\KitchenSync;
use App\Services\Kitchen\Sync\SalesSync;
use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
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
        $this->app->bind(Sleeper::class, RealSleeper::class);
        $this->app->singleton(SourceGuard::class);
        $this->app->singleton(SourceConnectionFactory::class);

        $collector = fn () => (array) config('kitchen.collector');

        $this->app->bind(PollingPolicy::class, fn () => new PollingPolicy($collector()));
        $this->app->bind(KitchenLineMatcher::class, fn (Application $app) => new KitchenLineMatcher(
            $app->make(SalesSnapshotRepository::class), (array) config('kitchen.matching')));

        // Phase 1A: Exception Management Centre and Order Investigation (application database only).
        $this->app->bind(ExceptionRecorder::class, fn () => new ExceptionRecorder((array) config('kitchen.exceptions')));
        $this->app->bind(IntegrityChecker::class, fn (Application $app) => new IntegrityChecker($app->make(ExceptionRecorder::class), (array) config('kitchen')));
        // Phase 2: station configuration and routing diagnostics (application database only).
        $this->app->bind(ConfigIntegrityChecker::class, fn (Application $app) => new ConfigIntegrityChecker($app->make(ExceptionRecorder::class), (array) config('kitchen')));
        $this->app->bind(RoutingDiagnostics::class, fn () => new RoutingDiagnostics((array) config('kitchen')));
        $this->app->bind(OrderSearch::class, fn () => new OrderSearch((array) config('kitchen.investigation')));
        $this->app->bind(OrderInvestigation::class, fn () => new OrderInvestigation((array) config('kitchen')));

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

    public function boot(): void
    {
        // Never let a migrate command touch Quinos (it would create Laravel's migrations table there).
        Event::listen(CommandStarting::class, function (CommandStarting $e) {
            $database = $e->input->getParameterOption('--database', null, true);
            KitchenMigrationGuard::refuseMigrateCommandOnQuinos($e->command, is_string($database) ? $database : null);
        });
    }
}
