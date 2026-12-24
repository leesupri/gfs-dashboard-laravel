<?php

namespace App\Services\Kitchen\Simulation;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Development-only Kitchen Monitor simulation (phase3-implementation.md, 9).
 *
 * KITCHEN_SIMULATION=1 in the process environment (never read from .env, so it cannot be left
 * switched on by a deployed file) rewires the whole application, before any connection opens:
 *  - "mysql" (the application database) -> storage/app/kitchen-simulation/app.sqlite;
 *  - "reports_mysql" (Quinos) -> storage/app/kitchen-simulation/quinos.sqlite, synthetic tables;
 *  - every other database connection -> a file that does not exist, so a stray query fails;
 *  - its own session cookie and session files, cache directory, mail to the array transport,
 *    synchronous queue, and built assets instead of the Vite dev server.
 * Nothing in db_gfs_dashboard, the local Quinos copy or any real server is touched.
 *
 * Refused when APP_ENV is production: apply() then throws before the application boots.
 *
 * KITCHEN_SIMULATION_PROFILE=analytics (process environment only, with KITCHEN_SIMULATION=1) selects the separate
 * analytics profile (Phase 6C.2 acceptance): storage/app/kitchen-simulation-analytics, its own session cookie, cache
 * and compiled views. The deterministic analytics scenario is written there only, so the operational simulator's
 * evidence (storage/app/kitchen-simulation) is never touched by it, and the operational scenarios never write there.
 */
final class SimulationMode
{
    public const ENV = 'KITCHEN_SIMULATION';

    public const PROFILE_ENV = 'KITCHEN_SIMULATION_PROFILE';

    public const ANALYTICS = 'analytics';

    private static bool $active = false;

    private static ?string $dir = null;

    public static function requested(): bool
    {
        $v = getenv(self::ENV);

        return $v !== false && in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function active(): bool
    {
        return self::$active;
    }

    /** The requested profile: 'analytics' or '' (the operational simulation). Anything else is refused by apply(). */
    public static function profile(): string
    {
        $v = getenv(self::PROFILE_ENV);

        return $v === false ? '' : strtolower(trim($v));
    }

    public static function analytics(): bool
    {
        return self::$active && self::profile() === self::ANALYTICS;
    }

    public static function directory(): string
    {
        return self::$dir ?? storage_path('app/kitchen-simulation');
    }

    /** Called first in KitchenServiceProvider::register(). */
    public static function apply(Application $app): void
    {
        if (! self::requested()) {
            return;
        }
        $env = (string) $app['config']->get('app.env');
        if (! in_array($env, ['local', 'testing'], true)) {
            throw new RuntimeException('Refused: the kitchen simulation runs only with APP_ENV local or testing.');
        }
        $profile = self::profile();
        if (! in_array($profile, ['', self::ANALYTICS], true)) {
            throw new RuntimeException('Refused: unknown ' . self::PROFILE_ENV . ' (use analytics, or leave it unset).');
        }
        self::$dir = storage_path($profile === self::ANALYTICS ? 'app/kitchen-simulation-analytics' : 'app/kitchen-simulation');
        foreach (['', '/sessions', '/cache', '/views'] as $sub) {
            if (! is_dir(self::$dir . $sub)) {
                mkdir(self::$dir . $sub, 0775, true);
            }
        }
        $sqlite = fn (string $file) => ['driver' => 'sqlite', 'database' => self::$dir . '/' . $file, 'prefix' => '', 'foreign_key_constraints' => false,
            // WAL: readers (the web server) never block the writer; synchronous=normal: no fsync per commit.
            'busy_timeout' => 10000, 'journal_mode' => 'wal', 'synchronous' => 'normal',
            // One writer at a time (the live loop, the web server, kitchen:simulate): take the write lock at BEGIN so a
            // second writer waits for busy_timeout instead of failing with "database is locked" on a read-to-write upgrade.
            'transaction_mode' => 'IMMEDIATE'];
        self::touch(['app.sqlite', 'quinos.sqlite']);

        $config = $app['config'];
        foreach (array_keys((array) $config->get('database.connections')) as $name) {
            $config->set("database.connections.$name", $sqlite('blocked-' . $name . '.sqlite'));   // never created: queries fail
        }
        $config->set([
            'database.connections.mysql' => $sqlite('app.sqlite'),
            'database.connections.reports_mysql' => $sqlite('quinos.sqlite'),
            'database.default' => 'mysql',
            'kitchen.app_connection' => 'mysql',
            'kitchen.collector.source_connection' => 'reports_mysql',
            'kitchen.collector.enabled' => false,
            'session.driver' => 'file',
            'session.files' => self::$dir . '/sessions',
            'session.cookie' => $profile === self::ANALYTICS ? 'gfs_kitchen_sim_analytics_session' : 'gfs_kitchen_sim_session',
            'cache.default' => 'file',
            'cache.stores.file.path' => self::$dir . '/cache',
            'cache.stores.file.lock_path' => self::$dir . '/cache',
            'view.compiled' => self::$dir . '/views',
            'mail.default' => 'array',
            'queue.default' => 'sync',
            'app.name' => (string) $config->get('app.name') . ($profile === self::ANALYTICS ? ' (analytics simulation)' : ' (simulation)'),
        ]);
        self::$active = true;
    }

    /**
     * Refuses unless both connections are SQLite files inside the simulation directory (or, under
     * PHPUnit, in-memory SQLite). Every simulation write goes through this check first.
     */
    public static function assertIsolated(): void
    {
        $testing = app()->environment('testing');
        if (! self::$active && ! $testing) {
            throw new RuntimeException('Refused: run with ' . self::ENV . '=1 (APP_ENV local). Nothing was written.');
        }
        if (app()->environment('production')) {
            throw new RuntimeException('Refused: never in production.');
        }
        foreach (['mysql', (string) config('kitchen.collector.source_connection'), (string) config('kitchen.app_connection')] as $c) {
            $db = DB::connection($c);
            if ($db->getDriverName() !== 'sqlite') {
                throw new RuntimeException("Refused: connection [$c] is not SQLite.");
            }
            $file = (string) $db->getConfig('database');
            $inDir = self::$active && str_starts_with(str_replace('\\', '/', $file), str_replace('\\', '/', self::directory()) . '/');
            if (! $inDir && ! ($testing && $file === ':memory:')) {
                throw new RuntimeException("Refused: connection [$c] is outside the simulation directory.");
            }
        }
    }

    private static function touch(array $files): void
    {
        foreach ($files as $f) {
            if (! is_file(self::$dir . '/' . $f)) {
                touch(self::$dir . '/' . $f);
            }
        }
    }
}
