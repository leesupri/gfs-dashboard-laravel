<?php

/**
 * Report-cache integration worker (Phase 2.3). One invocation = one action in a fresh PHP
 * process; scripts/test-cache-integration.ps1 runs several of them at the same time (two local
 * processes, or one in each of two containers) to verify cross-process behaviour for real:
 * shared entries, locks, global/foreground slots, heartbeat, invalidation, budget, adaptive
 * classes and recovery after a process is killed mid-calculation.
 *
 * SAFETY
 *  - Quinos is never contacted: `reports_mysql` is replaced by an empty in-memory SQLite DB and
 *    the reports are fake (they sleep instead of querying).
 *  - The app database must be DISPOSABLE: a SQLite file under storage/framework/testing, or a
 *    MySQL database whose name starts with "gfs_it_" (the isolated Compose project). Anything
 *    else is refused before Laravel touches it. Mail goes to the array driver.
 *  - "Is the query still running on Quinos?" is answered from marker files in a shared folder:
 *    a process that is killed leaves its file behind, exactly like a Quinos query that keeps
 *    running after PHP died. `end-conn` removes it (the query has finished).
 *
 * Usage: php tests/Integration/cache-worker.php <action> run=<id> [report=..] [date=..]
 *        [trigger=..] [limit.<name>=<value> ...]   (env: GFS_IT_SLEEP seconds, GFS_IT_PAD_KB)
 * Output: one JSON line.
 */

use App\Services\Reports\ReportBeingPreparedException;
use App\Services\Reports\ReportCacheHealth;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportQueryProbe;
use App\Services\Reports\Sources\DateRangeSource;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$base = dirname(__DIR__, 2);
require $base . '/vendor/autoload.php';

$action = $argv[1] ?? 'help';
$opt = [];
foreach (array_slice($argv, 2) as $a) {
    [$k, $v] = array_pad(explode('=', $a, 2), 2, '');
    $opt[$k] = $v;
}
$run = (string) ($opt['run'] ?? '');
if (!preg_match('/^[A-Za-z0-9_-]{4,40}$/', $run)) {
    fwrite(STDERR, "run=<id> is required (letters, digits, - and _)\n");
    exit(2);
}
$dir = $base . '/storage/framework/testing';
@mkdir($dir, 0777, true);
$prefix = "{$dir}/gfs-it-{$run}";
@mkdir("{$prefix}.alive", 0777, true);

function out(array $data): never
{
    echo json_encode($data + ['pid' => getmypid(), 'host' => gethostname()], JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

// ----------------------------------------------------------------------------- fakes

/** Fake report: sleeps instead of querying Quinos, records every calculation. */
class IntegrationSource extends DateRangeSource
{
    public static string $callsFile = '';
    public static string $aliveFile = '';

    public function compute(array $params): mixed
    {
        file_put_contents(self::$callsFile, getmypid() . ' ' . $params['from'] . ' ' . microtime(true) . "\n", FILE_APPEND | LOCK_EX);
        file_put_contents(self::$aliveFile, (string) time()); // "query running since"
        $sleep = (float) (getenv('GFS_IT_SLEEP') ?: 0);
        if ($sleep > 0) {
            usleep((int) ($sleep * 1e6));
        }
        file_put_contents(self::$aliveFile, ''); // query finished, connection open
        $pad = (int) (getenv('GFS_IT_PAD_KB') ?: 0);

        return ['range' => $params['from'] . '..' . $params['to'], 'by' => getmypid()] + ($pad ? ['pad' => str_repeat('x', $pad * 1024)] : []);
    }
}

/** Process-list stand-in shared through files (works across processes and containers). */
class IntegrationProbe extends ReportQueryProbe
{
    public function __construct(private string $aliveDir, private int $id)
    {
    }

    public static function idFor(): int
    {
        return (abs(crc32((string) gethostname())) % 1000) * 1000000 + getmypid();
    }

    public function connectionId(): ?int
    {
        return $this->id;
    }

    public function openConnectionIds(): ?array
    {
        return array_map(fn ($f) => (int) basename($f), glob($this->aliveDir . '/*') ?: []);
    }

    public function threads(): ?array
    {
        $out = [];
        foreach (glob($this->aliveDir . '/*') ?: [] as $f) {
            $since = trim((string) @file_get_contents($f));
            $out[(int) basename($f)] = ['user' => 'gfs_it', 'command' => $since === '' ? 'Sleep' : 'Query', 'time' => $since === '' ? 0 : time() - (int) $since];
        }

        return $out;
    }

    public function busyQueries(int $minSeconds): ?int
    {
        $n = 0;
        foreach ($this->threads() as $id => $t) {
            if ($id !== $this->id && $t['command'] !== 'Sleep' && $t['time'] >= $minSeconds) {
                $n++;
            }
        }

        return $n;
    }

    public function isAlive(int $connectionId): ?bool
    {
        return is_file($this->aliveDir . '/' . $connectionId);
    }

    public function forgetProcessList(): void
    {
    }

    public function serverStartedAt(): ?int
    {
        return 1;
    }

    public function version(string $connection = 'reports_mysql'): ?string
    {
        return $connection === 'reports_mysql' ? 'integration-fake' : parent::version($connection);
    }

    public function ping(string $connection = 'reports_mysql'): array
    {
        return $connection === 'reports_mysql' ? ['ok' => true, 'ms' => 0, 'error' => null] : parent::ping($connection);
    }

    public function grants(): ?array
    {
        return null;
    }

    public function charsets(): ?array
    {
        return null;
    }
}

// ----------------------------------------------------------------------------- app DB (disposable only)

$driver = getenv('GFS_IT_DB_DRIVER') ?: 'sqlite';
if ($driver === 'sqlite') {
    $db = ['driver' => 'sqlite', 'database' => "{$prefix}.sqlite", 'prefix' => '', 'foreign_key_constraints' => false,
        'busy_timeout' => 20000, 'journal_mode' => 'wal', 'synchronous' => 'normal'];
    if (!is_file($db['database'])) {
        touch($db['database']);
    }
} elseif ($driver === 'mysql') {
    $name = (string) getenv('GFS_IT_DB_DATABASE');
    if (!str_starts_with($name, 'gfs_it_')) {
        fwrite(STDERR, "SAFETY: MySQL database name must start with gfs_it_ (got a different name); refusing.\n");
        exit(3);
    }
    $db = ['driver' => 'mysql', 'host' => getenv('GFS_IT_DB_HOST') ?: 'gfs_mysql', 'port' => getenv('GFS_IT_DB_PORT') ?: '3306',
        'database' => $name, 'username' => (string) getenv('GFS_IT_DB_USERNAME'), 'password' => (string) getenv('GFS_IT_DB_PASSWORD'),
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
} else {
    fwrite(STDERR, "Unknown GFS_IT_DB_DRIVER\n");
    exit(2);
}

/** @var Illuminate\Foundation\Application $app */
$app = require $base . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$fake = [
    'name' => 'IT Light', 'route' => 'dashboard', 'permission' => 'dashboard', 'source' => IntegrationSource::class,
    'strategy' => 'on-demand', 'enabled' => true, 'calc_version' => 1, 'scope' => 'global', 'weight' => 'light', 'priority' => 1,
    'current' => ['fresh' => 600, 'max_stale' => 1800], 'history' => ['fresh' => 3600, 'max_stale' => 7200],
    'warm' => ['enabled' => false, 'interval' => 600, 'targets' => ['today']],
];
$base_rc = require $base . '/config/report_cache.php';
$limits  = [];
foreach ($opt as $k => $v) {
    if (str_starts_with($k, 'limit.')) {
        $limits[substr($k, 6)] = (int) $v;
    }
}
config([
    'database.connections.mysql'         => $db,
    'database.connections.reports_mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.default'                   => 'mysql',
    'cache.stores.reports.connection'    => 'mysql',
    'cache.stores.reports.lock_connection' => 'mysql',
    'mail.default'                       => 'array',
    'queue.default'                      => 'sync',
    'report_cache'                       => array_merge($base_rc, [
        'enabled' => true, 'warming' => false, 'store' => 'reports',
        'limits'  => $limits + ['lock_seconds' => 60, 'lock_wait_seconds' => 15] + $base_rc['limits'],
        'reports' => [
            'it-light' => $fake,
            'it-heavy' => ['name' => 'IT Heavy', 'weight' => 'heavy', 'priority' => 2] + $fake,
            'it-adaptive' => ['name' => 'IT Adaptive', 'priority' => 3] + $fake,
        ],
    ]),
]);
DB::purge('mysql');
DB::purge('reports_mysql');
foreach ([ReportCacheManager::class, ReportCacheHealth::class, \App\Services\Reports\ReportCacheRegistry::class, \App\Services\Reports\ReportCacheKey::class] as $c) {
    $app->forgetInstance($c);
}

$connId = IntegrationProbe::idFor();
IntegrationSource::$callsFile = "{$prefix}.calls";
IntegrationSource::$aliveFile = "{$prefix}.alive/{$connId}";
file_put_contents(IntegrationSource::$aliveFile, '');
// A normal exit closes the "Quinos connection"; a killed process leaves it behind.
register_shutdown_function(fn () => @unlink(IntegrationSource::$aliveFile));
$app->instance(ReportQueryProbe::class, new IntegrationProbe("{$prefix}.alive", $connId));

$cache  = fn (): ReportCacheManager => app(ReportCacheManager::class);
$params = ['from' => $opt['date'] ?? '2026-10-01', 'to' => $opt['date'] ?? '2026-10-01'];
$report = $opt['report'] ?? 'it-light';
$calls  = function () use ($prefix, $params): array {
    $lines = is_file("{$prefix}.calls") ? file("{$prefix}.calls", FILE_IGNORE_NEW_LINES) : [];
    $for = array_values(array_filter($lines, fn ($l) => explode(' ', $l)[1] === $params['from']));

    return ['calls_total' => count($lines), 'calls_for_date' => count($for)];
};
$t0 = microtime(true);
$ms = fn () => (int) round((microtime(true) - $t0) * 1000);

// ----------------------------------------------------------------------------- actions

switch ($action) {
    case 'setup':
        Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);
        out(['ok' => true, 'driver' => $driver, 'tables' => DB::connection('mysql')->getSchemaBuilder()->hasTable('report_cache_locks')]);

    case 'fetch':
        try {
            $r = $cache()->fetch($report, $params);
            out(['ok' => true, 'state' => $r->state, 'by' => $r->data['by'] ?? null, 'ms' => $ms()] + $calls());
        } catch (ReportBeingPreparedException $e) {
            out(['ok' => true, 'state' => 'exception:' . $e->reason, 'retry_after' => $e->retryAfter, 'ms' => $ms()] + $calls());
        }

    case 'refresh':
        $r = $cache()->refresh($report, $params, $opt['trigger'] ?? 'schedule');
        out(['ok' => true, 'state' => $r ? 'computed' : 'skipped', 'reason' => $r ? null : $cache()->lastSkipReason(), 'ms' => $ms()] + $calls());

    case 'inspect':
        out(['ok' => true, 'state' => $cache()->inspect($report, $params)['state']] + $calls());

    case 'forget':
        out(['ok' => true, 'removed' => $cache()->forget($report, $params)]);

    case 'heartbeat-write':
        app(ReportCacheHealth::class)->recordSchedulerRun("'/usr/local/bin/php' 'artisan' it:heartbeat", 0);
        out(['ok' => true]);

    case 'heartbeat-read':
        $s = app(ReportCacheHealth::class)->scheduler();
        out(['ok' => true, 'state' => $s['state'], 'age' => $s['last_success_age'], 'command' => $s['last_success']['command'] ?? null]);

    case 'budget':
        $u = $cache()->budget()->usage();
        out(['ok' => true, 'bytes' => $u['bytes'], 'entries' => $u['entries'], 'budget' => $u['budget']]);

    case 'classify':
        $c = $cache()->adaptive()->classify($cache()->registry()->get($report));
        out(['ok' => true, 'configured' => $c['configured'], 'effective' => $c['effective'], 'samples' => $c['samples'], 'typical_ms' => $c['typical_ms']]);

    case 'gate':
        out(['ok' => true, 'global' => $cache()->gate()->globalUsage(), 'foreground' => $cache()->gate()->foregroundUsage(), 'running' => count($cache()->gate()->active())]);

    case 'end-others':
        // "Quinos has finished every other process's query": remove all connection files but ours.
        $n = 0;
        foreach (glob("{$prefix}.alive/*") ?: [] as $f) {
            if ((int) basename($f) !== $connId && @unlink($f)) {
                $n++;
            }
        }
        out(['ok' => true, 'ended' => $n]);

    case 'cleanup':
        // Only this run's own files; the MySQL database belongs to the disposable project.
        foreach (array_merge(glob("{$prefix}.alive/*") ?: [], glob("{$prefix}.*") ?: []) as $f) {
            is_dir($f) ? @rmdir($f) : @unlink($f);
        }
        @rmdir("{$prefix}.alive");
        out(['ok' => true]);

    default:
        fwrite(STDERR, "actions: setup fetch refresh inspect forget heartbeat-write heartbeat-read budget classify gate end-others cleanup\n");
        exit(2);
}
