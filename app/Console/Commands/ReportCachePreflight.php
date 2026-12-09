<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportCacheHealth;
use App\Services\Reports\ReportCacheLimits;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRuntime;
use App\Services\Reports\ReportQueryProbe;
use App\Services\Reports\SecretRedactor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Read-only deployment check of the report cache and its environment (Phase 2.2).
 *
 * What it does: reads configuration, asks the app DB "SELECT 1" and whether the cache tables
 * exist, compares migration files with the migrations table, asks Quinos "SELECT 1",
 * "SELECT VERSION()" and SHOW PROCESSLIST (and SHOW GRANTS with --check-grants), and reads the
 * cache's own records (heartbeat, storage use).
 *
 * What it never does: generate keys, run or roll back migrations, clear any cache, calculate a
 * report, send email, or write any record. Secrets are removed from every line it prints.
 *
 * Each check is PASS, WARN, FAIL or NOT VERIFIED. Exit code 1 when any check FAILs (a
 * deployment should stop), 0 otherwise. It can only see the container it runs in: run it in
 * gfs_app AND gfs_scheduler; agreement between containers is never claimed.
 */
class ReportCachePreflight extends Command
{
    protected $signature = 'reports:cache-preflight
        {--json : Machine-readable result}
        {--check-grants : Also read SHOW GRANTS of the Quinos account (expects SELECT only)}';

    protected $description = 'Read-only deployment check of the report cache (PASS / WARN / FAIL / NOT VERIFIED)';

    public const PASS = 'PASS';
    public const WARN = 'WARN';
    public const FAIL = 'FAIL';
    public const NOT_VERIFIED = 'NOT VERIFIED';

    /** Privileges a read-only reporting account may have. */
    private const READ_ONLY_PRIVILEGES = ['SELECT', 'USAGE', 'SHOW VIEW', 'PROCESS', 'SHOW DATABASES'];

    private const CACHE_TABLES = ['report_cache', 'report_cache_locks', 'report_cache_runs'];

    /** @var list<array{check: string, status: string, detail: string}> */
    private array $checks = [];

    public function handle(ReportCacheManager $cache, ReportQueryProbe $probe, ReportCacheHealth $health): int
    {
        $redactor     = new SecretRedactor();
        $this->checks = []; // the command object is reused when called more than once in a process

        $this->safely('Configuration', fn () => $this->checkConfiguration());
        $appConn = $this->safely('Cache store', fn () => $this->checkStore());
        $appUp   = $this->safely('Application database', fn () => $this->checkAppDatabase((string) $appConn, $probe));
        $this->safely('Cache tables', fn () => $this->checkTables((string) $appConn, (bool) $appUp));
        $this->safely('Pending migrations', fn () => $this->checkMigrations((string) $appConn, (bool) $appUp));
        $quinosUp = $this->safely('Quinos connection', fn () => $this->checkQuinos($probe));
        $this->safely('Quinos process list', fn () => $this->checkProcessList($probe, (bool) $quinosUp));
        $this->safely('Quinos character sets', fn () => $this->checkCharsets($probe, (bool) $quinosUp));
        if ($this->option('check-grants')) {
            $this->safely('Quinos account privileges', fn () => $this->checkGrants($probe, (bool) $quinosUp));
        }
        $this->safely('Shared locks', fn () => $this->checkLocks((string) $appConn));
        $this->safely('Scheduler heartbeat', fn () => $this->checkHeartbeat($health, (bool) $appUp));
        $this->safely('Cache storage budget', fn () => $this->checkBudget($cache, (bool) $appUp));
        $this->safely('Scheduled warming', fn () => $this->checkWarming());
        $this->safely('Default admin password', fn () => $this->checkDefaultAdmin((bool) $appUp));
        $this->safely('Limits and thresholds', fn () => $this->checkLimits());
        $this->safely('Environment file', fn () => $this->checkEnvFile());
        $this->safely('PHP runtime', fn () => $this->checkRuntime());
        $this->safely('Laravel caches', fn () => $this->checkLaravelCaches());
        $this->add('Other containers', self::NOT_VERIFIED,
            'This command sees only the container it runs in. Run it in gfs_app and in gfs_scheduler and compare.');

        $checks = array_map(fn ($c) => $redactor->redactArray($c), $this->checks);
        $counts = array_count_values(array_column($checks, 'status'));
        $failed = ($counts[self::FAIL] ?? 0) > 0;

        if ($this->option('json')) {
            $this->line(json_encode([
                'time'    => $cache->now()->format(DATE_ATOM),
                'result'  => $failed ? 'fail' : 'ok',
                'summary' => [
                    'pass'         => $counts[self::PASS] ?? 0,
                    'warn'         => $counts[self::WARN] ?? 0,
                    'fail'         => $counts[self::FAIL] ?? 0,
                    'not_verified' => $counts[self::NOT_VERIFIED] ?? 0,
                ],
                // Effective switches of THIS process, so the host script can compare containers.
                'settings' => [
                    'enabled'  => (bool) config('report_cache.enabled'),
                    'warming'  => (bool) config('report_cache.warming'),
                    'adaptive' => (bool) config('report_cache.adaptive.enabled'),
                ],
                'checks'  => $checks,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->line('<comment>Read-only check: nothing is migrated, cleared, calculated, sent or written.</comment>');
            $this->table(['Check', 'Result', 'Detail'], array_map(fn ($c) => [
                $c['check'],
                match ($c['status']) {
                    self::PASS => '<info>PASS</info>',
                    self::WARN => '<comment>WARN</comment>',
                    self::FAIL => '<error>FAIL</error>',
                    default    => 'NOT VERIFIED',
                },
                wordwrap($c['detail'], 90, "\n", true),
            ], $checks));
            $this->line(sprintf('%d pass, %d warn, %d fail, %d not verified → %s',
                $counts[self::PASS] ?? 0, $counts[self::WARN] ?? 0, $counts[self::FAIL] ?? 0, $counts[self::NOT_VERIFIED] ?? 0,
                $failed ? '<error>deployment should not continue</error>' : '<info>no blocking failure</info>'));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    // ----------------------------------------------------------------- checks

    private function checkConfiguration(): void
    {
        $env   = (string) config('app.env');
        $key   = (string) config('app.key');
        $debug = (bool) config('app.debug');
        $tz    = (string) config('app.timezone');

        $this->add('APP_KEY', $key !== '' ? self::PASS : self::FAIL,
            $key !== '' ? 'Set (value not shown).' : 'Missing. Restore the existing key from the backup of .env; do NOT generate a new one on a live install (sessions and encrypted values depend on it).');

        $this->add('Debug mode', $debug && $env === 'production' ? self::FAIL : ($debug ? self::WARN : self::PASS),
            "APP_ENV={$env}, APP_DEBUG=" . ($debug ? 'true' : 'false')
            . ($debug ? ' — debug pages can show configuration; set APP_DEBUG=false outside development.' : '.'));

        $this->add('Timezone', $tz === 'Asia/Jakarta' ? self::PASS : self::WARN, "app.timezone={$tz}"
            . ', report cache timezone=' . config('report_cache.timezone') . ($tz === 'Asia/Jakarta' ? '' : ' (operating hours assume Asia/Jakarta)'));

        $this->add('Report cache switch', self::PASS, 'REPORT_CACHE_ENABLED=' . (config('report_cache.enabled') ? 'true' : 'false (reports compute live, as before the cache)')
            . ', REPORT_CACHE_ADAPTIVE=' . (config('report_cache.adaptive.enabled') ? 'true' : 'false'));
    }

    /** @return string the app connection the cache store uses */
    private function checkStore(): string
    {
        $name   = (string) config('report_cache.store', 'reports');
        $store  = (array) config("cache.stores.{$name}", []);
        $conn   = (string) ($store['connection'] ?? config('database.default'));
        $driver = (string) ($store['driver'] ?? '?');

        if ($conn === 'reports_mysql') {
            $this->add('Cache store', self::FAIL, "Store [{$name}] points at the Quinos connection. The cache must live in the app DB; never write to Quinos.");
        } elseif ($driver !== 'database') {
            $this->add('Cache store', self::WARN, "Store [{$name}] uses the {$driver} driver; locks are only shared between containers with the database driver.");
        } else {
            $this->add('Cache store', self::PASS, "Store [{$name}]: database driver on connection [{$conn}] (not Quinos).");
        }

        return $conn;
    }

    private function checkAppDatabase(string $conn, ReportQueryProbe $probe): bool
    {
        $ping = $probe->ping($conn);
        $host = (string) config("database.connections.{$conn}.host", '');
        $inDocker = is_file('/.dockerenv');

        $this->add('Application database', $ping['ok'] ? self::PASS : self::FAIL,
            $ping['ok'] ? "SELECT 1 on [{$conn}] answered in {$ping['ms']} ms." : "SELECT 1 on [{$conn}] failed ({$ping['error']}).");

        if ($inDocker && in_array($host, ['127.0.0.1', 'localhost'], true)) {
            $this->add('App DB host', self::WARN, 'Running in a container but DB_HOST points at the container itself; inside Docker it should be the service name gfs_mysql.');
        } elseif ($inDocker) {
            $this->add('App DB host', self::PASS, $host === 'gfs_mysql' ? 'DB_HOST is the Compose service gfs_mysql (internal network).' : 'DB_HOST is not loopback.');
        }

        return $ping['ok'];
    }

    private function checkTables(string $conn, bool $up): void
    {
        if (!$up) {
            $this->add('Cache tables', self::NOT_VERIFIED, 'App DB unreachable.');
            return;
        }
        $missing = array_values(array_filter(self::CACHE_TABLES, fn ($t) => !Schema::connection($conn)->hasTable($t)));
        $this->add('Cache tables', $missing ? self::FAIL : self::PASS,
            $missing ? 'Missing: ' . implode(', ', $missing) . ' — run the pending migration after approval and a backup.' : implode(', ', self::CACHE_TABLES) . ' present.');
    }

    private function checkMigrations(string $conn, bool $up): void
    {
        if (!$up) {
            $this->add('Pending migrations', self::NOT_VERIFIED, 'App DB unreachable.');
            return;
        }
        $migrator = app('migrator');
        $pending  = $migrator->usingConnection($conn, function () use ($migrator) {
            $repo = $migrator->getRepository();
            if (!$repo->repositoryExists()) {
                return null;
            }
            $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));

            return array_values(array_diff(array_keys($files), $repo->getRan()));
        });

        if ($pending === null) {
            $this->add('Pending migrations', self::FAIL, 'The migrations table does not exist on this connection.');
        } elseif ($pending) {
            $this->add('Pending migrations', self::WARN, count($pending) . ' pending: ' . implode(', ', array_slice($pending, 0, 5))
                . (count($pending) > 5 ? ', …' : '') . '. Back up the app DB, then run only after explicit approval.');
        } else {
            $this->add('Pending migrations', self::PASS, 'None pending (app DB only; Quinos is never migrated).');
        }
    }

    private function checkQuinos(ReportQueryProbe $probe): bool
    {
        $ping = $probe->ping('reports_mysql');
        if (!$ping['ok']) {
            $hint = preg_match('/\(MySQL (1115|1253|1273)\)/', (string) $ping['error'])
                ? ' The server rejected the connection settings (' . $this->quinosSettings() . '): production Quinos (MySQL 5.0) needs the DB_REPORTS_* compatibility values in .env, see docs/quinos-connection.md.'
                : '';
            $this->add('Quinos connection', self::FAIL, "SELECT 1 on reports_mysql failed ({$ping['error']}). Reports cannot load; background work stays paused." . $hint);
            $this->add('Quinos version', self::NOT_VERIFIED, 'Quinos unreachable.');
            return false;
        }
        $this->add('Quinos connection', self::PASS, "SELECT 1 answered in {$ping['ms']} ms.");

        $version = $probe->version('reports_mysql');
        $this->add('Quinos version', $version === null ? self::NOT_VERIFIED : self::PASS,
            $version === null ? 'SELECT VERSION() gave no answer.'
                : "Server reports {$version}; connected with " . $this->quinosSettings() . '.');

        return true;
    }

    /** The effective DB_REPORTS_CHARSET / _COLLATION / _STRICT / _EMULATE_PREPARES values (no secrets). */
    private function quinosSettings(): string
    {
        $c = (array) config('database.connections.reports_mysql', []);
        $strict = $c['strict'] ?? null;

        return 'charset ' . ($c['charset'] ?? '?')
            . ', collation ' . ($c['collation'] ?? 'server default')
            . ', strict sql_mode ' . ($strict === null ? 'server default' : ($strict ? 'on' : 'off'))
            . ', emulated prepares ' . (empty($c['options'][\PDO::ATTR_EMULATE_PREPARES]) ? 'off' : 'on');
    }

    private function checkProcessList(ReportQueryProbe $probe, bool $up): void
    {
        if (!$up) {
            $this->add('Quinos process list', self::NOT_VERIFIED, 'Quinos unreachable — background work stays paused until it can be verified.');
            return;
        }
        $threads = $probe->threads();
        if ($threads === null) {
            $this->add('Quinos process list', self::WARN, 'SHOW PROCESSLIST unavailable: page visits still work, but ALL background calculations stay paused (fail-safe).');
            return;
        }
        $busy = $probe->busyQueries((int) app(ReportCacheManager::class)->limits()['busy_query_seconds']);
        $this->add('Quinos process list', self::PASS, 'Readable (' . count($threads) . ' own connection(s) visible'
            . ($busy ? "; {$busy} long-running — background starts paused right now" : '') . ').');
    }

    /**
     * Charsets as the Quinos server reports them. Informational: the connection settings are never
     * changed automatically; a mismatch only says "check accented names before deciding".
     */
    private function checkCharsets(ReportQueryProbe $probe, bool $up): void
    {
        $cs = $up ? $probe->charsets() : null;
        if ($cs === null) {
            $this->add('Quinos character sets', self::NOT_VERIFIED, $up ? 'SHOW VARIABLES gave no answer.' : 'Quinos unreachable.');
            return;
        }
        $configured = (string) config('database.connections.reports_mysql.charset', '?');
        $conn       = $cs['character_set_connection'] ?? '?';
        $dbDefault  = $cs['database_default'] ?? '?';
        $detail     = "configured {$configured}; server says connection {$conn}, results " . ($cs['character_set_results'] ?? '?')
            . ", server default " . ($cs['character_set_server'] ?? '?') . ", database default {$dbDefault} (" . ($cs['database_collation'] ?? '?') . ').';
        $this->add('Quinos character sets', $conn === $dbDefault ? self::PASS : self::WARN, $conn === $dbDefault ? $detail
            : $detail . ' Connection and data differ: confirm names with accents or symbols look right in reports before changing anything. Nothing is changed automatically.');
    }

    private function checkGrants(ReportQueryProbe $probe, bool $up): void
    {
        $grants = $up ? $probe->grants() : null;
        if ($grants === null) {
            $this->add('Quinos account privileges', self::NOT_VERIFIED, 'SHOW GRANTS unavailable.');
            return;
        }
        $extra = array_values(array_diff($grants, self::READ_ONLY_PRIVILEGES));
        $this->add('Quinos account privileges', $extra ? self::WARN : self::PASS, $extra
            ? 'Account can do more than read: ' . implode(', ', $extra) . '. The dashboard only reads; ask the Quinos administrator to restrict it (no change made here).'
            : 'Read-only: ' . implode(', ', $grants) . '.');
    }

    private function checkLocks(string $conn): void
    {
        $name   = (string) config('report_cache.store', 'reports');
        $lockOn = (string) (config("cache.stores.{$name}.lock_connection") ?: $conn);
        $this->add('Shared locks', $lockOn === $conn && $lockOn !== 'reports_mysql' ? self::PASS : self::WARN,
            "Locks and slots in table report_cache_locks on [{$lockOn}]. Shared by every container that uses the same app DB (cross-container: NOT VERIFIED here).");
    }

    private function checkHeartbeat(ReportCacheHealth $health, bool $up): void
    {
        if (!$up) {
            $this->add('Scheduler heartbeat', self::NOT_VERIFIED, 'App DB unreachable.');
            return;
        }
        $s = $health->scheduler();
        match ($s['state']) {
            'ok'      => $this->add('Scheduler heartbeat', self::PASS, "Last successful scheduled task {$s['last_success_age']} s ago ({$s['last_success']['command']})."),
            'expired' => $this->add('Scheduler heartbeat', self::WARN, "Last successful scheduled task {$s['last_success_age']} s ago (limit {$s['max_age']} s). Check: docker compose ps gfs_scheduler / docker compose logs --tail=50 gfs_scheduler."),
            default   => $this->add('Scheduler heartbeat', self::WARN, 'No scheduled task has been recorded yet (normal for a few minutes after a first deploy).'),
        };
    }

    private function checkBudget(ReportCacheManager $cache, bool $up): void
    {
        if (!$up) {
            $this->add('Cache storage budget', self::NOT_VERIFIED, 'App DB unreachable.');
            return;
        }
        $u   = $cache->budget()->usage();
        $pct = $u['budget'] > 0 ? round($u['bytes'] / $u['budget'] * 100, 1) : 0;
        $this->add('Cache storage budget', $pct > 80 ? self::WARN : self::PASS, sprintf(
            '%s KB in %d entries of %d MB (%s%%) — this is cached data in the app DB, not process memory.',
            number_format($u['bytes'] / 1024, 1), $u['entries'], $cache->limits()['budget_mb'], $pct));
    }

    /** The README's documented first-login password must not still work (bcrypt check, read-only). */
    private function checkDefaultAdmin(bool $up): void
    {
        if (!$up) {
            $this->add('Default admin password', self::NOT_VERIFIED, 'App DB unreachable.');
            return;
        }
        $admin = \App\Models\StaffUser::query()->whereRaw('LOWER(username) = ?', ['admin'])->first();
        if (!$admin) {
            $this->add('Default admin password', self::PASS, 'No account named "admin".');
            return;
        }
        if (!\Illuminate\Support\Facades\Hash::check('admin123', (string) $admin->password)) {
            $this->add('Default admin password', self::PASS, 'The "admin" account does not use the documented default password.');
            return;
        }
        // Blocking only where it can be used: an active account in production.
        $prod = config('app.env') === 'production' && $admin->is_active;
        $this->add('Default admin password', $prod ? self::FAIL : self::WARN, 'The "admin" account still accepts the documented default password'
            . ($admin->is_active ? '' : ' (account inactive)') . '. Change it at /settings/change-password.');
    }

    private function checkWarming(): void
    {
        $on = (bool) config('report_cache.warming');
        $this->add('Scheduled warming', $on ? self::WARN : self::PASS, $on
            ? 'REPORT_CACHE_WARMING=true. During the pilot it should stay off unless the pilot review approved it.'
            : 'Off (pilot default): reports are cached only when visited.');
    }

    private function checkLimits(): void
    {
        $clamped = [];
        foreach ([[ReportCacheLimits::BOUNDS, (array) config('report_cache.limits', [])], [ReportCacheLimits::ADAPTIVE, (array) config('report_cache.adaptive', [])]] as [$bounds, $configured]) {
            foreach ($bounds as $name => [$default, $min, $max, $unit]) {
                if (!array_key_exists($name, $configured)) {
                    continue;
                }
                $v = $configured[$name];
                if (!is_numeric($v) || $v < $min || $v > $max) {
                    $clamped[] = "{$name}=" . (is_scalar($v) ? (string) $v : gettype($v)) . " (allowed {$min}–{$max} {$unit})";
                }
            }
        }
        $global = (int) ReportCacheLimits::from((array) config('report_cache.limits', []))['background_global_slots'];

        if ($clamped) {
            $this->add('Limits and thresholds', self::WARN, 'Out-of-range values are clamped: ' . implode('; ', $clamped) . '.');
        } else {
            $this->add('Limits and thresholds', $global > 1 ? self::WARN : self::PASS, 'All configured values within bounds; background calculations at once: '
                . $global . ($global > 1 ? ' (pilot recommendation: 1).' : '.'));
        }
    }

    /** Duplicate keys in .env (names only, values are never read out). */
    private function checkEnvFile(): void
    {
        $path = app()->environmentFilePath();
        if (!is_file($path)) {
            $this->add('Environment file', self::WARN, 'No .env file in the application folder (configuration may come from the container environment).');
            return;
        }
        $seen = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=/', $line, $m)) {
                $seen[$m[1]] = ($seen[$m[1]] ?? 0) + 1;
            }
        }
        $dupes = array_keys(array_filter($seen, fn ($n) => $n > 1));
        $this->add('Environment file', $dupes ? self::WARN : self::PASS, $dupes
            ? 'Keys defined more than once (the LAST one wins): ' . implode(', ', $dupes) . '.'
            : count($seen) . ' keys, no duplicates (values not shown).');
    }

    private function checkRuntime(): void
    {
        $rt   = new ReportCacheRuntime();
        $mem  = $rt->memory();
        $opc  = $rt->opcache();
        $pool = $rt->fpmPool();

        $this->add('PHP runtime', self::PASS, sprintf('PHP %s (%s). memory_limit %s for this command; peak so far %s MB.',
            PHP_VERSION, PHP_SAPI, $mem['limit_text'], number_format($mem['peak'] / 1048576, 1)));

        $this->add('OPcache (this process)', $opc === null ? self::NOT_VERIFIED : self::PASS, $opc === null
            ? 'Not enabled for the command line here; the web workers\' OPcache is shown on the System Health tab.'
            : sprintf('%d scripts, %s MB used of %s MB.', $opc['scripts'], number_format($opc['used'] / 1048576, 1), number_format($opc['configured'] / 1048576)));

        $this->checkOpcacheSettings($rt->opcacheSettings());

        if ($pool === null) {
            $this->add('PHP-FPM pool', self::NOT_VERIFIED, 'Pool configuration not readable from this process (normal outside the gfs_app container).');
        } else {
            $worst = $rt->poolWorstCase($pool);
            $this->add('PHP-FPM pool', self::PASS, sprintf('pm=%s, max_children=%s, max_requests=%s. Limit-based ceiling (not a measurement; per-worker limit from the pool file, else this process memory_limit): %s MB normal, %s MB if every worker ran an Excel export.',
                $pool['pm'] ?? '?', $pool['max_children'] ?? '?', $pool['max_requests'] ?? '0',
                $worst ? number_format($worst['normal_worst_case'] / 1048576) : '?', $worst ? number_format($worst['exports_worst_case'] / 1048576) : '?'));
        }
    }

    private function checkOpcacheSettings(?array $s): void
    {
        [$status, $detail] = self::opcacheVerdict($s, app()->environment('production'));
        // Command-line PHP only (same ini files as the image); the running PHP-FPM workers are
        // checked by docker/php/fpm-probe.php (deploy-preflight.ps1, deploy-update.ps1).
        $this->add('OPcache file checks (CLI)', $status, $detail);
    }

    private function checkLaravelCaches(): void
    {
        [$status, $detail] = self::laravelCacheVerdict((new ReportCacheRuntime())->laravelCaches(), app()->environment('production'));
        $this->add('Laravel caches', $status, $detail);
    }

    /**
     * OPcache file checks (docker/php/opcache.ini, ReportCacheRuntime::opcacheSettings()).
     * Production: timestamp validation OFF, because re-checking every PHP file on the Windows bind
     * mount caused periodic ~4 s responses; changed PHP files then need a PHP-FPM restart, which
     * the deploy scripts do. Elsewhere: ON, so code edits apply at once.
     *
     * @return array{0: string, 1: string} status and detail
     */
    public static function opcacheVerdict(?array $s, bool $production): array
    {
        if ($s === null) {
            return [self::NOT_VERIFIED, 'OPcache is not loaded in this PHP installation.'];
        }
        $mem = $s['memory_mb'] . ' MB';
        if (!$production) {
            return $s['validate_timestamps']
                ? [self::PASS, "Timestamp validation on (every {$s['revalidate_freq']} s): code changes apply automatically. OPcache {$mem}."]
                : [self::WARN, 'Timestamp validation OFF outside production: changed PHP files are ignored until PHP-FPM restarts. For a development stack set PHP_OPCACHE_VALIDATE_TIMESTAMPS=1.'];
        }
        if (!$s['enable']) {
            return [self::WARN, 'OPcache is switched off for PHP-FPM (opcache.enable=0): every request compiles every PHP file.'];
        }
        if ($s['validate_timestamps']) {
            return [self::WARN, 'Timestamp validation is ON in production: PHP re-checks every file on the bind mount (measured: periodic ~4 s responses). '
                . 'Leave PHP_OPCACHE_VALIDATE_TIMESTAMPS unset (or 0) in .env, then run scripts\deploy-update.ps1 -Apply -ConfigOnly (it also rebuilds an image without the current opcache.ini).'];
        }
        if ($s['memory_mb'] < 256) {
            return [self::WARN, "Timestamp validation off, but OPcache has only {$mem} (expected 256 MB, docker/php/opcache.ini)."];
        }

        return [self::PASS, "Timestamp validation off (opcache.validate_timestamps=0), OPcache {$mem}. Changed PHP files take effect only after gfs_app is recreated or restarted (the deploy scripts do this)."];
    }

    /**
     * Config and route caches in bootstrap/cache (ReportCacheRuntime::laravelCaches()). In Docker
     * one set is shared by gfs_app and gfs_scheduler through the bind mount.
     *
     * @return array{0: string, 1: string} status and detail
     */
    public static function laravelCacheVerdict(array $c, bool $production): array
    {
        $state = sprintf('config %s, routes %s', $c['config'] ? 'cached' : 'not cached', $c['routes'] ? 'cached' : 'not cached');
        $rebuild = 'Rebuild with the safety steps: scripts\deploy-update.ps1 -Apply -ConfigOnly (caches built as www-data, PHP-FPM restarted in maintenance mode). Do not run config:cache or config:clear by hand: OPcache keeps the old files until PHP-FPM restarts.';

        if ($c['config_matches_install'] === false) {
            return [self::FAIL, 'The configuration cache was built for another folder (for example by php artisan on the Windows host), so its paths are wrong here. ' . $rebuild];
        }
        if (!$production) {
            return $c['config'] || $c['routes']
                ? [self::WARN, "{$state} outside production: edits to .env, config/ or routes/ are ignored until config:clear / route:clear."]
                : [self::PASS, "{$state} (development: changes apply at once)."];
        }
        if ($c['config'] && $c['env_newer']) {
            return [self::WARN, '.env was saved after the configuration was cached, so that change is NOT active. ' . $rebuild];
        }
        if ($c['config'] && $c['routes']) {
            return [self::PASS, "{$state} (bootstrap/cache, one set shared by gfs_app and gfs_scheduler)."];
        }

        return [self::WARN, "{$state}: slower, every request reads .env and the configuration from the bind mount. The next deploy rebuilds them. " . $rebuild];
    }

    // ----------------------------------------------------------------- helpers

    private function add(string $check, string $status, string $detail): void
    {
        $this->checks[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
    }

    /** A check that throws is reported as FAIL with the exception class only (no message: it may hold a DSN). */
    private function safely(string $check, callable $fn): mixed
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            $this->add($check, self::FAIL, 'Check could not run (' . class_basename($e) . ($e->getCode() ? ' ' . $e->getCode() : '') . ').');
            return null;
        }
    }
}
