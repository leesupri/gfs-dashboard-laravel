<?php
// GFS Portal, Phase 6E.3A (Part G): isolated concurrency test of ticket numbering (K-1) and staff and permission
// safeguards (RM-05, D-RM05-1). Driven by run.py, one PHP process per worker.
//
// Where it runs:
//  - MariaDB mode: the development MariaDB on this PC, database gfs_portal_security_disposable ONLY, through the
//    restricted account gfs_security_test (see 28-mariadb-security-concurrency-plan.md). Never creates, drops or
//    resets a database. NOT RUN YET: it needs the owner's approval and an administrator to create the database and
//    the account first.
//  - Self-test (SCONC_SELFTEST=1): the same rounds on a new SQLite file in the output folder, only to check this
//    harness. It proves nothing about MariaDB locking.
//
// Credentials of the restricted account, at run time only: SCONC_DB_USERNAME + SCONC_DB_PASSWORD in the process
// environment, or SCONC_CREDENTIALS_FILE = a file OUTSIDE the repository with two lines (username, password). Never
// on a command line, never in .env, never printed. Server identity: SCONC_EXPECTED_HOST = the development server's
// @@hostname, supplied by the operator; mandatory, exact, never printed.
//
// Isolation, per process: every connection opened during boot is closed; this process's own "mysql" connection is
// pointed at the disposable database (MariaDB) or the scratch file (self-test); any other connection is refused when
// it is opened; any statement naming another database is refused before it runs; cache = database store on that same
// connection (so the duplicate-form guard and the rate limiter are tested on it), mail = array (or a failing
// transport), queue = sync, session = array, log = null. Only synthetic rows (usernames sconc_*) are ever written.
//
// Phase 6E.3B (Part G) adds: ticket numbers past 9,999 and across a month boundary, a resend after the first request
// died right after its commit, simultaneous password changes of one account (self-service and administrator reset,
// with the session fingerprint), simultaneous rate-limiter hits on the database store, and two more sabotages.
//
// Phase 6E.3C (Part E) adds: the durable submission key (its migration is part of "prepare", in the disposable database
// only) with late resends after the cache claim expired and the once-only mail claim; sessions checked continuously
// while an administrator resets the password or deactivates the account; route limits, staff limits and sign-in
// reservations enforced under simultaneous requests (AtomicThrottle, StaffThrottle, LoginThrottle::reserve); a forced
// deadlock between two administrator changes; audit completeness over the whole run; and the Audit History index
// benchmark (bench-audit: synthetic rows, each candidate index added with ALTER TABLE and removed again).

const SCONC_DB = 'gfs_portal_security_disposable';
const SCONC_FORBIDDEN = ['db_gfs_dashboard', 'db_gundaling', 'gfs_kitchen_conc_disposable', 'mysql', 'performance_schema', 'sys'];
const SCONC_MIGRATIONS = [
    '0001_01_01_000000_create_users_table.php', '0001_01_01_000001_create_cache_table.php', '0001_01_01_000003_staff_audit_logs.php',
    '2026_05_30_000001_create_tickets_table.php', '2026_05_30_000002_create_ticket_replies_table.php',
    '2026_05_30_000003_add_email_to_staff_users_table.php', '2026_07_09_000001_add_api_token_to_staff_users.php',
    '2026_07_09_000002_add_restrict_today_report_to_staff_users.php',
    // Phase 6E.3C: tickets.submission_key (unique) and tickets.notified_at. Disposable database only.
    '2026_12_25_000001_add_submission_key_to_tickets_table.php',
];
const SEC = 'settings.security';
const STAFF = 'settings.staff';

if (getenv('KITCHEN_SIMULATION') !== false && getenv('KITCHEN_SIMULATION') !== '') {
    fwrite(STDERR, "refused: unset KITCHEN_SIMULATION\n");
    exit(2);
}
$ROOT = dirname(__DIR__, 4);
chdir($ROOT);
require $ROOT . '/vendor/autoload.php';
$app = require $ROOT . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// Phase 6E.3C MariaDB acceptance: Laravel's console handler renders an uncaught exception and exits 0, which looked like
// a clean exit with no result row. Any uncaught exception now exits 1, with its class and message on stderr only.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'uncaught: ' . get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(1);
});

use App\Models\StaffUser;
use App\Services\Auth\StaffSession;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffChangeRefused;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Carbon;

$SELFTEST = getenv('SCONC_SELFTEST') === '1';
$cmd = $argv[1] ?? '';

function refuse(string $m): never
{
    fwrite(STDERR, "refused: {$m}\n");
    exit(2);
}
function out(array $row): void
{
    echo json_encode($row, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
}
/** The output folder: git-ignored, under storage/app/portal-quality-audit/phase6e3a/ only. */
function outDir(): string
{
    $d = str_replace('\\', '/', (string) getenv('SCONC_OUT'));
    $base = str_replace('\\', '/', storage_path('app/portal-quality-audit/phase6e3a/'));
    if ($d === '' || ! str_starts_with(strtolower($d . '/'), strtolower($base)) || ! is_dir($d)) {
        refuse('SCONC_OUT must be an existing folder under storage/app/portal-quality-audit/phase6e3a/');
    }

    return rtrim($d, '/');
}

if (app()->environment() !== 'local') {
    refuse('APP_ENV is not local');
}
config(['cache.default' => 'array', 'mail.default' => 'array', 'queue.default' => 'sync', 'session.driver' => 'array', 'logging.default' => 'null']);

// ── Connection guard ────────────────────────────────────────────────────────────────────────────────────────────
$GLOBALS['sconc_allowed'] = [];
foreach (array_keys(DB::getConnections()) as $n) {
    DB::purge($n);
}
Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $e) {
    $n = $e->connectionName;
    if (($GLOBALS['sconc_allowed'][$n] ?? null) !== 'rw') {
        throw new RuntimeException("refused: connection [{$n}] is not allowed in this harness");
    }
    $e->connection->beforeExecuting(function (string $sql) {
        if (preg_match('/[`"\s(]?(' . implode('|', array_map('preg_quote', SCONC_FORBIDDEN)) . ')[`"]?\s*\./i', $sql)
            || preg_match('/\buse\s+`?\w+/i', $sql) || preg_match('/\b(drop|create)\s+(database|schema|user)\b/i', $sql)
            || preg_match('/\b(grant|revoke)\b/i', $sql)) {
            throw new RuntimeException('refused: a statement named another database, or managed databases or accounts');
        }
    });
});

function expectedHost(): string
{
    $h = getenv('SCONC_EXPECTED_HOST');
    if ($h === false || trim($h) === '' || trim($h) !== $h) {
        refuse('server identity: SCONC_EXPECTED_HOST (the development server hostname) is required');
    }

    return $h;
}
function credentials(): array
{
    $u = getenv('SCONC_DB_USERNAME');
    $p = getenv('SCONC_DB_PASSWORD');
    if (($u === false || $u === '') && ($f = getenv('SCONC_CREDENTIALS_FILE'))) {
        $real = realpath($f);
        if ($real === false || str_starts_with(strtolower(str_replace('\\', '/', $real)), strtolower(str_replace('\\', '/', base_path())))) {
            refuse('SCONC_CREDENTIALS_FILE must exist outside the repository');
        }
        $lines = preg_split('/\r?\n/', (string) file_get_contents($real));
        [$u, $p] = [trim($lines[0] ?? ''), rtrim($lines[1] ?? '', "\r\n")];
    }
    if ($u === false || $u === '' || $p === false) {
        refuse('no restricted-account credentials (SCONC_DB_USERNAME/SCONC_DB_PASSWORD or SCONC_CREDENTIALS_FILE)');
    }

    return [(string) $u, (string) $p];
}

/** Points this process's "mysql" connection (and the default, cache and locks) at the disposable database. */
function rewire(bool $selftest): void
{
    $base = config('database.connections.mysql');
    if ($selftest) {
        if (! is_file(outDir() . '/selftest.sqlite')) {
            touch(outDir() . '/selftest.sqlite');   // a new, empty scratch file in the output folder only
        }
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => outDir() . '/selftest.sqlite', 'prefix' => '',
            'foreign_key_constraints' => true, 'busy_timeout' => (int) (getenv('SCONC_BUSY_MS') ?: 15000), 'journal_mode' => 'wal',
            'synchronous' => 'normal', 'transaction_mode' => 'IMMEDIATE']]);
    } else {
        [$user, $pass] = credentials();
        if (($base['driver'] ?? '') !== 'mysql' || ! in_array(strtolower(trim((string) ($base['host'] ?? ''))), ['127.0.0.1', 'localhost', '::1'], true)) {
            refuse('the application connection is not a MySQL/MariaDB server on this PC');
        }
        if ($user === ($base['username'] ?? null) || $user === config('database.connections.reports_mysql.username')) {
            refuse('the test account must be separate from the application and Quinos accounts');
        }
        config(['database.connections.mysql' => array_merge($base, ['url' => null, 'database' => SCONC_DB, 'username' => $user, 'password' => $pass])]);
    }
    config(['database.default' => 'mysql', 'cache.default' => 'database', 'cache.stores.database.connection' => 'mysql',
        'cache.stores.database.lock_connection' => 'mysql', 'mail.support_notify_email' => 'support@example.test',
        'tickets.duplicate_wait_ms' => 20000]);
    foreach (['per_ip_10min', 'per_ip_hour', 'per_email_10min', 'per_shared_source_10min', 'per_shared_source_hour'] as $l) {
        config(["tickets.throttle.$l" => 100000]);   // every request reaches ticket creation, not the limits
    }
    $GLOBALS['sconc_allowed']['mysql'] = 'rw';

    // Phase 6E.3B: the rate limiter was built at boot on the default store (the application's file cache), before the
    // lines above. Rebuilt here on the database store of this connection, with the named limits it already holds, so
    // the limiter's counters are written to the disposable database (or scratch file) like everything else.
    $old = app(Illuminate\Cache\RateLimiter::class);
    // Phase 6E.3C MariaDB acceptance: the application's own limiter class (AppServiceProvider), not Laravel's base one.
    $limiter = App\Support\RateLimiting\ExactRateLimiter::from(new Illuminate\Cache\RateLimiter(app('cache')->store('database')));
    foreach ((new ReflectionProperty($old, 'limiters'))->getValue($old) as $name => $callback) {
        $limiter->for($name, $callback);
    }
    app()->instance(Illuminate\Cache\RateLimiter::class, $limiter);
    RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
    assertLimiterIsolated();
}

/** Refuses unless the rate limiter writes to the database store (never the application's own cache). */
function assertLimiterIsolated(): void
{
    $limiter = app(Illuminate\Cache\RateLimiter::class);
    $store = (new ReflectionProperty($limiter, 'cache'))->getValue($limiter)->getStore();
    if (! $store instanceof Illuminate\Cache\DatabaseStore || RateLimiter::getFacadeRoot() !== $limiter
        || ! $limiter instanceof App\Support\RateLimiting\ExactRateLimiter || get_class($limiter) !== get_class(app()->make(Illuminate\Cache\RateLimiter::class))) {
        refuse('the rate limiter is not on the database store of the test connection');
    }
}

/** Server, database and account checks; returns a summary without hostnames, grants or credentials. */
function verify(bool $selftest): array
{
    $db = DB::connection('mysql');
    if ($selftest) {
        return ['selftest' => true, 'tables' => count($db->select("SELECT name FROM sqlite_master WHERE type = 'table'"))];
    }
    try {
        $id = $db->selectOne('SELECT @@hostname AS h, @@port AS p, @@version AS v, DATABASE() AS db, CURRENT_USER() AS cu, @@tx_isolation AS iso, @@innodb_lock_wait_timeout AS lw');
    } catch (QueryException $e) {
        refuse('cannot connect to ' . SCONC_DB . ' with the test account (error ' . ($e->errorInfo[1] ?? '?') . ')');
    }
    [$user] = credentials();
    if ((string) $id->h !== expectedHost()) {
        refuse('server identity: hostname is not the development server');
    }
    if ($id->db !== SCONC_DB) {
        refuse('database name mismatch');
    }
    if (strtolower(explode('@', (string) $id->cu)[0]) !== strtolower($user)) {
        refuse('the server authenticated a different account');
    }
    // Privileges from information_schema (no grant lines, no password hashes).
    $global = array_map(fn ($r) => strtoupper($r->p), $db->select('SELECT PRIVILEGE_TYPE AS p FROM information_schema.USER_PRIVILEGES'));
    $schema = $db->select('SELECT TABLE_SCHEMA AS s, PRIVILEGE_TYPE AS p, IS_GRANTABLE AS g FROM information_schema.SCHEMA_PRIVILEGES');
    $tables = (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.TABLE_PRIVILEGES')->n;
    $onDb = [];
    $elsewhere = 0;
    $grantable = false;
    foreach ($schema as $r) {
        $name = str_replace(['\\_', '\\%'], ['_', '%'], (string) $r->s);
        if ($name === SCONC_DB) {
            $onDb[] = strtoupper($r->p);
            $grantable = $grantable || strtoupper((string) $r->g) === 'YES';
        } else {
            $elsewhere++;
        }
    }
    // The minimum for this harness: it runs eight migrations forward (CREATE, ALTER, INDEX, REFERENCES for the
    // foreign keys) and reads and writes synthetic rows. It never drops or resets anything, so DROP is not needed.
    $need = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'REFERENCES'];
    $missing = array_values(array_diff($need, $onDb));
    $visible = array_values(array_diff(array_map(fn ($r) => strtolower($r->s), $db->select('SELECT schema_name AS s FROM information_schema.schemata')),
        ['information_schema', strtolower(SCONC_DB), 'test']));
    $flags = ['global_usage_only' => $global === [] || $global === ['USAGE'], 'grants_elsewhere' => $elsewhere + $tables, 'grant_option' => $grantable,
        'other_databases_visible' => count($visible), 'missing_privileges' => $missing];
    if (! $flags['global_usage_only'] || $flags['grants_elsewhere'] > 0 || $grantable || $visible !== []) {
        refuse('account privileges: privileges on ' . SCONC_DB . ' only are allowed. Flags: ' . json_encode($flags));
    }
    if ($missing !== []) {
        refuse('account privileges: missing on ' . SCONC_DB . ': ' . implode(', ', $missing));
    }
    $objects = (int) $db->selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = ?', [SCONC_DB])->n;

    return ['server' => ['hostname_is_dev' => true, 'port' => (int) $id->p, 'version' => $id->v, 'isolation' => $id->iso, 'lock_wait_timeout' => (int) $id->lw],
        'database' => SCONC_DB, 'account' => $flags, 'tables' => $objects];
}

function prepared(): bool
{
    return DB::connection('mysql')->getSchemaBuilder()->hasTable('zz_sconc_prepared');
}

/** Only synthetic accounts may exist: anything else means this is not the disposable database. */
function assertSynthetic(): void
{
    $other = DB::table('staff_users')->whereRaw("username NOT LIKE ? ESCAPE '!'", ['sconc!_%'])->count();
    if ($other > 0) {
        refuse('the database holds accounts that are not synthetic (sconc_*): it is not the disposable database');
    }
}

function injectFailure(): void
{
    $t = getenv('SCONC_FAIL_ON');
    if (! $t) {
        return;
    }
    if (! in_array($t, ['tickets', 'staff_audit_logs', 'security_permissions'], true)) {
        refuse('SCONC_FAIL_ON must be tickets, staff_audit_logs or security_permissions');
    }
    DB::connection('mysql')->beforeExecuting(function (string $sql) use ($t) {
        if (preg_match('/^\s*insert\s+into\s+[`"]?' . preg_quote($t, '/') . '[`"]?\s/i', $sql)) {
            throw new RuntimeException("injected failure before INSERT into {$t}");
        }
    });
}

/**
 * Self-test only: a worker that stops silently, crashes, returns a wrong row, hangs, reports and then fails (partial
 * execution) or returns two rows (run.py failclosed).
 */
function sabotage(int $index): void
{
    $s = getenv('SCONC_SELFTEST') === '1' && $index === 0 ? (getenv('SCONC_SABOTAGE') ?: null) : null;
    match ($s) {
        'silent' => exit(0),
        'crash'  => (function () { fwrite(STDERR, "simulated worker crash\n"); exit(3); })(),
        'wrong'  => (function () { out(['round' => 'other', 'index' => 999, 'result' => 'done']); exit(0); })(),
        'hang'   => sleep(120),
        'partial' => (function () use ($index) { out(['round' => $GLOBALS['argv'][2] ?? '', 'index' => $index, 'result' => 'done']); exit(3); })(),
        'double' => (function () use ($index) { $r = ['round' => $GLOBALS['argv'][2] ?? '', 'index' => $index, 'result' => 'done']; out($r); out($r); exit(0); })(),
        default  => null,
    };
}

function waitUntil(float $startUs): float
{
    while (microtime(true) * 1e6 < $startUs) {
        usleep(200);
    }

    return round(microtime(true) * 1000 - $startUs / 1000, 1);   // > 0: this process was still booting at the start time
}

function classify(Throwable $e): string
{
    if ($e instanceof StaffChangeRefused) {
        return 'refused:' . $e->reason;
    }
    // A QueryException wraps a failed statement; a bare PDOException comes from PDO::beginTransaction(), which is
    // where SQLite's BEGIN IMMEDIATE reports a held lock. Both are classified the same way.
    if ($e instanceof QueryException || $e instanceof PDOException) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        if (str_contains($e->getMessage(), 'database is locked')) {
            return 'error:sqlite_busy';
        }
        // Laravel rethrows a deadlock inside a nested transaction as DeadlockException, without errorInfo.
        if (str_contains($e->getMessage(), 'Deadlock found')) {
            return 'error:deadlock';
        }
        if (str_contains($e->getMessage(), 'Lock wait timeout')) {
            return 'error:lock_timeout';
        }

        return match ($code) {1213 => 'error:deadlock', 1205 => 'error:lock_timeout', 1062 => 'error:duplicate_key', default => 'error:db_' . $code};
    }
    if (str_starts_with($e->getMessage(), 'injected failure')) {
        return 'error:injected';
    }

    return 'error:' . class_basename($e);
}

function staff(string $u): StaffUser
{
    return StaffUser::query()->where('username', $u)->firstOrFail();
}

/**
 * Phase 6E.3C run 2 (limiter suite): the prepared production set-up, in this process only. The "limiter" store
 * (prefix gfs-limiter:) on the disposable connection, cache.limiter = limiter, and the application's limiter class.
 * Nothing in .env or the application's configuration changes. "unavailable" points the same store at a connection
 * that cannot be opened (nothing listens on port 1), to show that the limits fail closed.
 */
function usePreparedLimiter(string $mode, bool $selftest): void
{
    $conn = 'mysql';
    if ($mode === 'unavailable') {
        config(['database.connections.sconc_unavailable' => $selftest
            ? ['driver' => 'sqlite', 'database' => outDir() . '/no-such-folder/limiter.sqlite', 'prefix' => '']
            : array_merge(config('database.connections.mysql'), ['port' => 1, 'options' => [PDO::ATTR_TIMEOUT => 2]])]);
        $conn = 'sconc_unavailable';
        $GLOBALS['sconc_allowed'][$conn] = 'rw';   // same account and database name; nothing listens there
    } elseif ($mode !== 'prepared') {
        refuse('SCONC_LIMITER must be prepared or unavailable');
    }
    config(['cache.stores.limiter' => ['driver' => 'database', 'connection' => $conn, 'table' => 'cache', 'lock_connection' => $conn,
        'lock_table' => 'cache_locks', 'prefix' => 'gfs-limiter:'], 'cache.limiter' => 'limiter']);
    app('cache')->forgetDriver('limiter');
    $old = app(Illuminate\Cache\RateLimiter::class);
    $limiter = App\Support\RateLimiting\ExactRateLimiter::from(new Illuminate\Cache\RateLimiter(app('cache')->store('limiter')));
    foreach ((new ReflectionProperty($old, 'limiters'))->getValue($old) as $name => $callback) {
        $limiter->for($name, $callback);
    }
    app()->instance(Illuminate\Cache\RateLimiter::class, $limiter);
    RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
    app()->forgetInstance(App\Services\Auth\LoginThrottle::class);
}

// ── Commands ────────────────────────────────────────────────────────────────────────────────────────────────────
rewire($SELFTEST);

if ($cmd === 'check') {
    out(['cmd' => 'check'] + verify($SELFTEST) + ['prepared' => prepared(), 'limiter_store' => 'database (checked)']);
    exit(0);
}

if ($cmd === 'prepare') {
    $summary = verify($SELFTEST);
    if (! prepared()) {
        if (($summary['tables'] ?? 0) !== 0) {
            refuse('the database is not empty and not prepared by this harness');
        }
        foreach (SCONC_MIGRATIONS as $file) {
            $path = database_path('migrations/' . $file);
            if (! is_file($path)) {
                refuse("migration missing: {$file}");
            }
            Artisan::call('migrate', ['--database' => 'mysql', '--path' => $path, '--realpath' => true, '--force' => true]);
        }
        DB::connection('mysql')->getSchemaBuilder()->create('zz_sconc_prepared', function ($t) {
            $t->id();
            $t->timestamp('prepared_at');
        });
        DB::table('zz_sconc_prepared')->insert(['prepared_at' => now()]);
    }
    // Phase 6E.3C: a database prepared before a migration was added gets it now (migrate skips the ones already run).
    foreach (SCONC_MIGRATIONS as $file) {
        Artisan::call('migrate', ['--database' => 'mysql', '--path' => database_path('migrations/' . $file), '--realpath' => true, '--force' => true]);
    }
    if (! app(App\Services\Tickets\SubmissionGuard::class)->durable()) {
        refuse('the submission key columns are missing after prepare');
    }
    assertSynthetic();
    out(['cmd' => 'prepare', 'prepared' => true, 'tables' => verify($SELFTEST)['tables'] ?? null]);
    exit(0);
}

if (! prepared()) {
    refuse('not prepared: run "prepare" first');
}
assertSynthetic();

if ($cmd === 'seed') {
    // seed <round> <layout>: makes the round's synthetic accounts; earlier rounds' accounts are deactivated first, so
    // the last-holder rules see only this round's holders. Nothing is deleted.
    [$round, $layout] = [$argv[2] ?? '', $argv[3] ?? ''];
    if (! preg_match('/^[a-z0-9-]{2,40}$/', $round)) {
        refuse('bad round name');
    }
    $p = 'sconc_' . str_replace('-', '', $round) . '_';
    DB::table('staff_users')->whereRaw("username LIKE ? ESCAPE '!'", ['sconc!_%'])->update(['is_active' => false]);
    $mk = function (string $u, array $routes) use ($p) {
        $id = DB::table('staff_users')->insertGetId(['name' => 'Synthetic ' . $u, 'username' => $p . $u, 'password' => '!', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now()]);
        foreach ($routes as $r) {
            DB::table('security_permissions')->insert(['staff_user_id' => $id, 'route_name' => $r, 'can_view' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    };
    $n = max(1, (int) ($argv[4] ?? 5));
    $ids = [];
    match ($layout) {
        // n holders of both permissions (they also act); one more holder of both who stays out of the round
        'holders'  => (function () use (&$ids, $mk, $n) { for ($i = 1; $i <= $n; $i++) { $ids["h$i"] = $mk("h$i", [SEC, STAFF, 'dashboard']); } })(),
        // one actor (both permissions) plus n targets with a small permission set
        'targets'  => (function () use (&$ids, $mk, $n) { $ids['actor'] = $mk('actor', [SEC, STAFF]); for ($i = 1; $i <= $n; $i++) { $ids["t$i"] = $mk("t$i", ['dashboard']); } })(),
        // role separation: one security-only and one staff-only administrator
        'separate' => (function () use (&$ids, $mk) { $ids['sec'] = $mk('sec', [SEC]); $ids['staff'] = $mk('staff', [STAFF]); })(),
        // the ticket rounds need no account
        'none'     => null,
        // Phase 6E.3B: the highest number this month is 9997, so the round's tickets cross 9,999
        'numbering' => DB::table('tickets')->insert(['ticket_number' => App\Models\Ticket::numberPrefix() . '9997', 'submitter_name' => 'Synthetic seed',
            'submitter_email' => 'sconc-seed@example.test', 'subject' => $p . 'seed', 'description' => 'Synthetic numbering seed', 'category' => array_key_first(App\Models\Ticket::CATEGORY_LABELS),
            'priority' => 'low', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]),
        // Phase 6E.3B: an administrator and one account with a real password (sconc-pass-0) for the password rounds
        'password' => (function () use (&$ids, $mk, $p) {
            $ids['actor'] = $mk('actor', [SEC, STAFF]);
            $ids['u1'] = $mk('u1', ['dashboard']);
            DB::table('staff_users')->where('id', $ids['u1'])->update(['password' => Hash::make('sconc-pass-0')]);
        })(),
        default    => refuse('unknown layout'),
    };
    out(['cmd' => 'seed', 'round' => $round, 'accounts' => array_keys($ids)]);
    exit(0);
}

if ($cmd === 'hold') {
    // hold <round> <seconds>: holds the protected permission rows (as a change would) so other changes wait or time out.
    [$round, $secs] = [$argv[2] ?? '', (int) ($argv[3] ?? 5)];
    $db = DB::connection('mysql');
    $db->beginTransaction();
    app(StaffAdministration::class)->holders();   // SELECT ... FOR UPDATE on MariaDB; BEGIN IMMEDIATE holds the file on SQLite
    if ($SELFTEST) {
        $db->table('zz_sconc_prepared')->where('id', 0)->update(['prepared_at' => now()]);   // takes the SQLite write lock
    }
    out(['cmd' => 'hold', 'round' => $round, 'held' => true]);
    fflush(STDOUT);
    sleep(max(1, min(30, $secs)));
    $db->rollBack();
    exit(0);
}

if ($cmd === 'worker') {
    // worker <round> <index> <start-us> <action> [args]
    [$round, $index, $start, $action] = [$argv[2] ?? '', (int) ($argv[3] ?? -1), (float) ($argv[4] ?? 0), $argv[5] ?? ''];
    $p = 'sconc_' . str_replace('-', '', $round) . '_';
    sabotage($index);
    if (($w = getenv('SCONC_LOCK_WAIT')) !== false && $w !== '' && ! $SELFTEST) {
        DB::connection('mysql')->statement('SET SESSION innodb_lock_wait_timeout = ' . max(1, (int) $w));
    }
    injectFailure();
    if (($lm = getenv('SCONC_LIMITER')) !== false && $lm !== '') {
        usePreparedLimiter($lm, $SELFTEST);
    }
    $base = ['round' => $round, 'index' => $index, 'action' => $action];

    if ($action === 'ticket') {
        // ticket <key|-> <mail: ok|fail> [at: Y-m-d H:i:s|-] [delay_ms]
        [$key, $mail, $at, $delay] = [$argv[6] ?? '-', $argv[7] ?? 'ok', $argv[8] ?? '-', (int) ($argv[9] ?? 0)];
        if (preg_match('/^\+(\d+)s$/', $at, $rel)) {
            Carbon::setTestNow(Carbon::now()->addSeconds((int) $rel[1]));   // Phase 6E.3C: a resend this much later
        } elseif ($at !== '-') {
            Carbon::setTestNow(Carbon::parse(str_replace('_', ' ', $at), config('app.timezone')));   // numbering by month: the request's clock
        }
        // Phase 6E.3B: SCONC_EXIT_AFTER_COMMIT=<index>: that worker's process ends right after its ticket is committed
        // (before the duplicate guard is completed and before any mail), as when the connection drops at that moment.
        if (getenv('SCONC_EXIT_AFTER_COMMIT') !== false && (int) getenv('SCONC_EXIT_AFTER_COMMIT') === $index) {
            $ticketInsert = false;
            DB::connection('mysql')->beforeExecuting(function (string $sql) use (&$ticketInsert) {
                if (preg_match('/^\s*insert\s+into\s+[`"]?tickets[`"]?\s/i', $sql)) {
                    $ticketInsert = true;
                }
            });
            Event::listen(Illuminate\Database\Events\TransactionCommitted::class, function () use (&$ticketInsert, $base) {
                if ($ticketInsert) {
                    out($base + ['result' => 'interrupted_after_commit', 'number' => null, 'mails' => 0, 'ms' => 0, 'lag_ms' => 0]);
                    exit(0);
                }
            });
        }
        if ($mail === 'fail') {
            Illuminate\Support\Facades\Mail::extend('sconc_failing', fn () => new class extends Symfony\Component\Mailer\Transport\AbstractTransport {
                protected function doSend(Symfony\Component\Mailer\SentMessage $m): void
                {
                    throw new RuntimeException('synthetic mail failure');
                }

                public function __toString(): string
                {
                    return 'sconc-failing://';
                }
            });
            config(['mail.mailers.sconc_failing' => ['transport' => 'sconc_failing'], 'mail.default' => 'sconc_failing']);
        }
        $sent = 0;
        Event::listen(Illuminate\Mail\Events\MessageSent::class, function () use (&$sent) {
            $sent++;
        });
        $http = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $app->instance(Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, new class {
            public function handle($r, $n)
            {
                return $n($r);
            }
        });
        $data = ['submitter_name' => 'Synthetic visitor ' . $index, 'submitter_email' => "sconc{$index}@example.test", 'subject' => "{$p}ticket {$index}",
            'category' => array_key_first(App\Models\Ticket::CATEGORY_LABELS), 'priority' => array_key_first(App\Models\Ticket::PRIORITY_LABELS),
            'description' => 'Synthetic concurrency check'];
        if ($key !== '-') {
            $data['submission_key'] = $key;
        }
        $req = Illuminate\Http\Request::create('/tickets', 'POST', $data, [], [], ['REMOTE_ADDR' => '203.0.113.' . (10 + $index % 200), 'HTTP_ACCEPT' => 'text/html']);
        $lag = waitUntil($start);
        $delay > 0 && usleep($delay * 1000);
        $t = microtime(true);
        try {
            $res = $http->handle($req);
            $loc = (string) $res->headers->get('Location');
            preg_match('/number=([A-Z0-9-]+)/', $loc, $m);
            $flash = $req->hasSession() ? (string) $req->session()->get('success', '') : '';
            $errors = $req->hasSession() && $req->session()->has('errors') ? $req->session()->get('errors')->keys() : [];
            $result = match (true) {
                $res->getStatusCode() === 409 => 'still_pending',
                str_starts_with($flash, 'This ticket was already submitted') => 'repeated',
                $flash !== '' && isset($m[1]) => 'saved',
                in_array('ticket', $errors, true) => 'not_saved',
                $res->getStatusCode() >= 500 => 'error:http_' . $res->getStatusCode(),
                default => 'other:' . $res->getStatusCode(),
            };
            out($base + ['result' => $result, 'number' => $m[1] ?? null, 'mails' => $sent, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        } catch (Throwable $e) {
            out($base + ['result' => classify($e), 'number' => null, 'mails' => $sent, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        }
        exit(0);
    }

    if ($action === 'limiter') {
        // limiter <hits>: this round's key on the rate limiter (database store, same connection), <hits> times
        $hits = max(1, (int) ($argv[6] ?? 50));
        $lag = waitUntil($start);
        $t = microtime(true);
        $values = [];
        $result = 'done';
        try {
            for ($i = 0; $i < $hits; $i++) {
                $values[] = RateLimiter::hit('sconc:' . $round, 600);
            }
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'values' => $values, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'throttle' || $action === 'staff-throttle') {
        // throttle <attempts> <max>: one route limit, every worker the same client (AtomicThrottle, as throttle:<max>,1)
        // staff-throttle <attempts> <max> <account>: the same through StaffThrottle as that signed-in account
        // Phase 6E.3C run 2: [route name] [client address] for the limiter suite ("-" keeps the default).
        [$attempts, $max, $who] = [max(1, (int) ($argv[6] ?? 10)), max(1, (int) ($argv[7] ?? 50)), $argv[8] ?? ''];
        $who = $who === '-' ? '' : $who;
        $routeName = ($argv[9] ?? '-') !== '-' ? $argv[9] : 'sconc.limited';
        $clientIp = ($argv[10] ?? '-') !== '-' ? $argv[10] : '198.51.100.7';
        $route = (new Illuminate\Routing\Route(['POST'], '/sconc/limited', fn () => null))->name($routeName);
        $mw = $action === 'throttle' ? app(App\Http\Middleware\AtomicThrottle::class) : app(App\Http\Middleware\StaffThrottle::class);
        if ($action === 'staff-throttle') {
            app()->instance('currentStaffUser', staff($p . $who));
        }
        $lag = waitUntil($start);
        $t = microtime(true);
        $allowed = $refused = 0;
        $result = 'done';
        try {
            for ($i = 0; $i < $attempts; $i++) {
                $req = Illuminate\Http\Request::create('/sconc/limited', 'POST', [], [], [], ['REMOTE_ADDR' => $clientIp]);
                $req->setRouteResolver(fn () => $route);
                try {
                    $mw->handle($req, fn () => new Illuminate\Http\Response('ok'), $max, 1, 'sconc-' . $round);
                    $allowed++;
                } catch (Illuminate\Http\Exceptions\ThrottleRequestsException $e) {
                    $refused++;
                }
            }
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'who' => $who, 'allowed' => $allowed, 'refused' => $refused, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'login-reserve') {
        // login-reserve <account>: one sign-in attempt counted before the password check (LoginThrottle::reserve)
        $who = $argv[6] ?? 'u1';
        $req = Illuminate\Http\Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '198.51.100.' . (20 + $index % 200)]);
        $throttle = app(App\Services\Auth\LoginThrottle::class);
        $lag = waitUntil($start);
        $t = microtime(true);
        try {
            $result = $throttle->reserve($req, $p . $who) === 0 ? 'allowed' : 'refused';
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'window') {
        // window <seconds> <limit> <decay>: Phase 6E.3C run 2. Hits one key every 20 ms for <seconds> across several
        // limit windows (ExactRateLimiter::hit), decided as AtomicThrottle decides: allowed while the count is within.
        [$secs, $limit, $decay] = [max(1, (int) ($argv[6] ?? 6)), max(1, (int) ($argv[7] ?? 10)), max(1, (int) ($argv[8] ?? 2))];
        $limiter = app(Illuminate\Cache\RateLimiter::class);
        $lag = waitUntil($start);
        $t = microtime(true);
        $values = [];
        $result = 'done';
        try {
            while (microtime(true) - $t < $secs) {
                $values[] = (int) $limiter->hit('sconc-window:' . $round, $decay);
                usleep(20000);
            }
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'values' => $values, 'allowed' => count(array_filter($values, fn ($v) => $v <= $limit)),
            'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'prune-loop') {
        // prune-loop <seconds>: Phase 6E.3C run 2. portal:limiter-prune, again and again, while other workers count.
        $secs = max(1, (int) ($argv[6] ?? 4));
        $lag = waitUntil($start);
        $t = microtime(true);
        [$runs, $removed, $times, $result] = [0, 0, [], 'done'];
        try {
            while (microtime(true) - $t < $secs) {
                $t1 = hrtime(true);
                $code = Artisan::call('portal:limiter-prune');
                $times[] = (hrtime(true) - $t1) / 1e6;
                if ($code !== 0) {
                    $result = 'error:prune_exit_' . $code;
                    break;
                }
                if (preg_match('/Removed (\d+) /', Artisan::output(), $m)) {
                    $removed += (int) $m[1];
                }
                $runs++;
                usleep(100000);
            }
        } catch (Throwable $e) {
            $result = classify($e);
        }
        sort($times);
        out($base + ['result' => $result, 'runs' => $runs, 'removed' => $removed, 'prune_ms_median' => $times ? round($times[intdiv(count($times), 2)], 2) : null,
            'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'login-cycle') {
        // login-cycle <account> <success|failure> <address>: Phase 6E.3C run 2. A sign-in attempt counted before the
        // password check (LoginThrottle::reserve); a successful one gives it back (release), as AuthController does.
        [$who, $outcome, $ip] = [$argv[6] ?? 'u1', $argv[7] ?? 'failure', $argv[8] ?? '198.51.100.30'];
        $req = Illuminate\Http\Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
        $throttle = app(App\Services\Auth\LoginThrottle::class);
        $lag = waitUntil($start);
        $t = microtime(true);
        try {
            if ($throttle->reserve($req, $p . $who) !== 0) {
                $result = 'refused';
            } elseif ($outcome === 'success') {
                usleep(50000);   // the password check
                $throttle->release($req, $p . $who);
                $result = 'released';
            } else {
                $result = 'allowed';
            }
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'signin') {
        // signin <account> <password>: Phase 6E.3C run 2. A whole web sign-in through the HTTP kernel (throttle:login,
        // LoginThrottle, password check, session start), in this process only without the CSRF check.
        [$who, $pw] = [$argv[6] ?? 'u1', $argv[7] ?? ''];
        Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::except(['login']);
        $kernel = app(Illuminate\Contracts\Http\Kernel::class);
        $req = Illuminate\Http\Request::create('/login', 'POST', ['username' => $p . $who, 'password' => $pw], [], [], ['REMOTE_ADDR' => '198.51.100.90']);
        $lag = waitUntil($start);
        $t = microtime(true);
        [$status, $to] = [null, null];
        try {
            $res = $kernel->handle($req);
            $status = $res->getStatusCode();
            $to = ($loc = $res->headers->get('Location')) ? parse_url($loc, PHP_URL_PATH) : null;
            $result = $req->hasSession() && $req->session()->get(StaffSession::USER) !== null ? 'signed_in' : 'not_signed_in';
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'status' => $status, 'to' => $to, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
        exit(0);
    }

    if ($action === 'session-check') {
        // session-check <target>: a signed-in session of <target> (fingerprint and sign-in time taken before the
        // start), checked again and again for SCONC_CHECK_MS as every request would (StaffSession::valid).
        $target = staff($p . ($argv[6] ?? 'u1'));
        $session = new Illuminate\Session\Store('sconc', new Illuminate\Session\ArraySessionHandler(120));
        $session->put(StaffSession::USER, $target->id);
        $session->put(StaffSession::CREDENTIAL, StaffSession::fingerprint($target));
        $session->put(StaffSession::SIGNED_IN_AT, Carbon::now()->getTimestamp() - 30);
        $lag = waitUntil($start);
        $until = microtime(true) + max(500, (int) (getenv('SCONC_CHECK_MS') ?: 4000)) / 1000;
        $lastOk = null;
        $firstRefused = null;
        $checks = 0;
        $result = 'still_valid';
        try {
            while (microtime(true) < $until) {
                $began = microtime(true);
                $ok = StaffSession::valid($session, StaffUser::query()->find($target->id));
                $checks++;
                if ($ok) {
                    $lastOk = $began;
                    if ($firstRefused !== null) {
                        $result = 'valid_again';   // refused once, then accepted: never expected
                        break;
                    }
                } elseif ($firstRefused === null) {
                    $firstRefused = $began;
                }
                usleep(5000);
            }
            if ($result === 'still_valid' && $firstRefused !== null) {
                $result = 'revoked';
            }
        } catch (Throwable $e) {
            $result = classify($e);
        }
        out($base + ['result' => $result, 'checks' => $checks, 'last_ok_us' => $lastOk === null ? null : (int) ($lastOk * 1e6),
            'first_refused_us' => $firstRefused === null ? null : (int) ($firstRefused * 1e6), 'ms' => 0, 'lag_ms' => $lag]);
        exit(0);
    }

    // Staff and permission actions: <actor> <target> as account suffixes of this round
    [$actorU, $targetU] = [$argv[6] ?? '', $argv[7] ?? ''];
    $svc = app(StaffAdministration::class);
    $actor = staff($p . $actorU);
    $target = staff($p . $targetU);
    // Phase 6E.3B: the session fingerprint each worker's "browser" holds, read before the start (all the same).
    $credential = StaffSession::fingerprint($target);
    $lag = waitUntil($start);
    // Phase 6E.3C: [delay_ms] after the start (not for deadlock, whose third account is argv[8]).
    if ($action !== 'deadlock' && (int) ($argv[8] ?? 0) > 0) {
        usleep((int) $argv[8] * 1000);
    }
    $t = microtime(true);
    try {
        match ($action) {
            'strip-security' => $svc->replacePermissions($actor, $target, array_values(array_diff($target->permissions()->pluck('route_name')->all(), [SEC]))),
            'strip-staff'    => $svc->replacePermissions($actor, $target, array_values(array_diff($target->permissions()->pluck('route_name')->all(), [STAFF]))),
            'deactivate'     => $svc->update($actor, $target, ['name' => $target->name, 'username' => $target->username, 'email' => null, 'title' => null,
                'password' => null, 'is_active' => false, 'restrict_today_report' => false]),
            'replace'        => $svc->replacePermissions($actor, $target, ['dashboard', 'sales.index', 'reports.void']),
            // Phase 6E.3B: Change Password from this worker's session (current sconc-pass-0, new sconc-pass-<index+1>)
            'own-password'   => $svc->changeOwnPassword($target, 'sconc-pass-0', 'sconc-pass-' . ($index + 1), $credential),
            'reset-password' => $svc->update($actor, $target, ['name' => $target->name, 'username' => $target->username, 'email' => null, 'title' => null,
                'password' => 'sconc-pass-reset', 'is_active' => true, 'restrict_today_report' => false]),
            // Phase 6E.3C: hold <target>'s row, then change <second> through the service; two workers in reverse order
            // wait on each other and MariaDB must choose one victim, whose whole change (and audit row) rolls back.
            'deadlock'       => DB::connection('mysql')->transaction(function () use ($svc, $actor, $target, $p) {
                StaffUser::query()->lockForUpdate()->findOrFail($target->id);
                usleep(800000);
                $second = staff($p . ($GLOBALS['argv'][8] ?? ''));
                $svc->replacePermissions($actor, $second, ['dashboard', 'sales.index', 'reports.void']);
            }),
            default          => refuse('unknown action'),
        };
        $result = 'done';
    } catch (Throwable $e) {
        $result = classify($e);
    }
    $doneUs = (int) (microtime(true) * 1e6);
    out($base + ['result' => $result, 'actor' => $actorU, 'target' => $targetU, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag, 'done_us' => $doneUs]);
    exit(0);
}

if ($cmd === 'lim-seed') {
    // lim-seed <n>: Phase 6E.3C run 2. <n> expired limiter counters (with their timers) under the limiter prefix, and
    // general cache rows outside it (live and expired), for the clean-up check. Synthetic keys only.
    usePreparedLimiter('prepared', $SELFTEST);
    $n = max(1, min(5000, (int) ($argv[2] ?? 200)));
    $now = Carbon::now()->getTimestamp();
    $rows = [];
    for ($i = 1; $i <= $n; $i++) {
        $rows[] = ['key' => 'gfs-limiter:sconc-expired:' . $i, 'value' => '3', 'expiration' => $now - 30];
        $rows[] = ['key' => 'gfs-limiter:sconc-expired:' . $i . ':timer', 'value' => (string) ($now - 30), 'expiration' => $now - 30];
    }
    for ($i = 1; $i <= 20; $i++) {
        $rows[] = ['key' => 'sconc-general:live:' . $i, 'value' => serialize('kept'), 'expiration' => $now + 3600];
        $rows[] = ['key' => 'sconc-general:expired:' . $i, 'value' => serialize('kept'), 'expiration' => $now - 3600];
    }
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('cache')->insert($chunk);
    }
    out(['cmd' => 'lim-seed', 'expired_counters' => $n, 'general_rows' => 40]);
    exit(0);
}

if ($cmd === 'lim-state') {
    // lim-state <round> [key:<key> | login:<account>:<address>]...: Phase 6E.3C run 2. Counts on the prepared limiter
    // store, the cache table's rows by kind, and its size on the server.
    usePreparedLimiter('prepared', $SELFTEST);
    $round = $argv[2] ?? '';
    $p = 'sconc_' . str_replace('-', '', $round) . '_';
    $limiter = app(Illuminate\Cache\RateLimiter::class);
    $counts = [];
    foreach (array_slice($argv, 3) as $spec) {
        if (str_starts_with($spec, 'key:')) {
            $counts[$spec] = (int) $limiter->attempts(substr($spec, 4));
        } elseif (preg_match('/^login:([a-z0-9]+):([0-9.]+)$/', $spec, $m)) {
            $req = Illuminate\Http\Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => $m[2]]);
            foreach (app(App\Services\Auth\LoginThrottle::class)->buckets($req, $p . $m[1]) as $b) {
                $counts[$spec . ':' . explode(':', $b['key'])[1] . ($b['account'] ? ':account' : '')] = (int) $limiter->attempts($b['key']);
            }
        }
    }
    $now = Carbon::now()->getTimestamp();
    $q = fn () => DB::table('cache');
    $size = $SELFTEST ? null : DB::selectOne('SELECT DATA_LENGTH AS d, INDEX_LENGTH AS i FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [SCONC_DB, 'cache']);
    out(['cmd' => 'lim-state', 'counts' => $counts,
        'rows' => ['all' => $q()->count(), 'limiter' => $q()->where('key', 'like', 'gfs-limiter:%')->count(),
            'limiter_expired' => $q()->where('key', 'like', 'gfs-limiter:%')->where('expiration', '<=', $now)->count(),
            'seeded_expired_left' => $q()->where('key', 'like', 'gfs-limiter:sconc-expired:%')->count(),
            'general_live' => $q()->where('key', 'like', 'sconc-general:live:%')->count(), 'general_expired' => $q()->where('key', 'like', 'sconc-general:expired:%')->count(),
            'other' => $q()->where('key', 'not like', 'gfs-limiter:%')->where('key', 'not like', 'sconc-general:%')->count()],
        'bytes' => $size ? ['data' => (int) $size->d, 'index' => (int) $size->i] : null]);
    exit(0);
}

if ($cmd === 'state') {
    // state <round>: the after-state read from the database, independently of what the workers reported.
    $round = $argv[2] ?? '';
    $p = 'sconc_' . str_replace('-', '', $round) . '_';
    $ids = DB::table('staff_users')->whereRaw("username LIKE ? ESCAPE '!'", [str_replace('_', '!_', $p) . '%'])->pluck('id', 'username');
    $holders = app(StaffAdministration::class)->holders();
    $tickets = DB::table('tickets')->whereRaw("subject LIKE ? ESCAPE '!'", [str_replace('_', '!_', $p) . 'ticket %'])->pluck('ticket_number')->all();
    $notified = DB::table('tickets')->whereRaw("subject LIKE ? ESCAPE '!'", [str_replace('_', '!_', $p) . 'ticket %'])->whereNotNull('notified_at')->count();
    $audit = DB::table('staff_audit_logs')->whereIn('target_staff_user_id', $ids->values()->all())->select('action', DB::raw('COUNT(*) AS n'))
        ->groupBy('action')->pluck('n', 'action')->map(fn ($n) => (int) $n)->all();
    $perms = [];
    foreach ($ids as $u => $id) {
        $perms[substr($u, strlen($p))] = DB::table('security_permissions')->where('staff_user_id', $id)->orderBy('route_name')->pluck('route_name')->all();
    }
    $active = DB::table('staff_users')->whereIn('id', $ids->values()->all())->where('is_active', true)->pluck('username')
        ->map(fn ($u) => substr($u, strlen($p)))->values()->all();
    $allNumbers = DB::table('tickets')->pluck('ticket_number')->all();
    // Phase 6E.3B: which candidate password the password-round account ends with (none: -1), and the limiter count.
    $password = null;
    if (isset($ids[$p . 'u1'])) {
        $hash = (string) DB::table('staff_users')->where('id', $ids[$p . 'u1'])->value('password');
        $password = 'none';
        foreach (array_merge(['reset'], range(0, 12)) as $c) {
            if (Hash::check('sconc-pass-' . $c, $hash)) {
                $password = (string) $c;
                break;
            }
        }
    }
    out(['cmd' => 'state', 'round' => $round,
        'tickets' => count($tickets), 'distinct_numbers' => count(array_unique($tickets)),
        'duplicate_numbers_in_table' => count($allNumbers) - count(array_unique($allNumbers)),
        'security_holders' => count($holders[SEC]), 'staff_holders' => count($holders[STAFF]),
        'round_security_holders' => count(array_intersect($holders[SEC], $ids->values()->map(fn ($i) => (int) $i)->all())),
        'round_staff_holders' => count(array_intersect($holders[STAFF], $ids->values()->map(fn ($i) => (int) $i)->all())),
        'active' => $active, 'permissions' => (object) $perms, 'audit' => (object) $audit,   // objects even when empty
        'numbers' => $tickets, 'notified' => $notified, 'password' => $password, 'limiter_attempts' => RateLimiter::attempts('sconc:' . $round)]);
    exit(0);
}

if ($cmd === 'audit') {
    // Phase 6E.3C: audit completeness over the whole run, read from the table (not from what the workers reported).
    $all = DB::table('staff_audit_logs');
    $synthetic = DB::table('staff_users')->whereRaw("username LIKE ? ESCAPE '!'", ['sconc!_%'])->pluck('id')->map(fn ($i) => (int) $i)->all();
    $rows = DB::table('staff_audit_logs')->get(['actor_staff_user_id', 'target_staff_user_id', 'action', 'description', 'created_at']);
    $incomplete = $rows->filter(fn ($r) => $r->actor_staff_user_id === null || $r->action === null || $r->action === '' || $r->created_at === null)->count();
    $outside = $rows->filter(fn ($r) => ! in_array((int) $r->actor_staff_user_id, $synthetic, true)
        || ($r->target_staff_user_id !== null && ! in_array((int) $r->target_staff_user_id, $synthetic, true)))->count();
    $secrets = $rows->filter(fn ($r) => preg_match('/sconc-pass-|\$2y\$|password"\s*:\s*"[^"]/i', (string) $r->description))->count();
    out(['cmd' => 'audit', 'rows' => $all->count(), 'incomplete' => $incomplete, 'outside_synthetic' => $outside, 'with_password_data' => $secrets,
        'by_action' => (object) $rows->countBy('action')->all()]);
    exit(0);
}

if ($cmd === 'bench-audit') {
    // bench-audit <rows>: Phase 6E.3C, doc 31 on this server. Adds <rows> synthetic audit rows (sconc_bench_* accounts),
    // times the Audit History queries (the real AuditHistory::search) with the current indexes and with each candidate
    // added by ALTER TABLE ... ADD INDEX and removed again by ALTER TABLE ... DROP INDEX (the account has no DROP).
    $n = max(100, min(1000000, (int) ($argv[2] ?? 100000)));
    $db = DB::connection('mysql');
    $schema = $db->getSchemaBuilder();
    $indexesBefore = collect($schema->getIndexes('staff_audit_logs'))->pluck('name')->sort()->values()->all();
    // Phase 6E.3C MariaDB acceptance: InnoDB silently drops the index it created for a foreign key when a new index
    // can enforce that key (actor+created_at, target+created_at); the candidate then cannot be dropped (1553). Each
    // index that disappeared is put back, with its name and columns, before the candidate is removed.
    $definitions = collect($schema->getIndexes('staff_audit_logs'))->reject(fn ($i) => $i['primary'] || $i['unique'])
        ->mapWithKeys(fn ($i) => [$i['name'] => $i['columns']])->all();
    $restored = [];
    // Phase 6E.3C run 2: the whole schema of the table (every index with its columns, every foreign key) is compared
    // before and after, and every foreign key is checked for rows pointing at nothing.
    $schemaOf = fn () => ['indexes' => collect($schema->getIndexes('staff_audit_logs'))->map(fn ($i) => $i['name'] . '(' . implode(',', $i['columns']) . ')' . ($i['unique'] ? ' unique' : ''))->sort()->values()->all(),
        'foreign_keys' => collect($schema->getForeignKeys('staff_audit_logs'))->map(fn ($f) => ($f['name'] ?? '') . ': ' . implode(',', $f['columns']) . ' -> ' . $f['foreign_table'] . '(' . implode(',', $f['foreign_columns']) . ')')->sort()->values()->all()];
    $schemaBefore = $schemaOf();
    $orphans = fn () => collect($schema->getForeignKeys('staff_audit_logs'))->mapWithKeys(fn ($f) => [implode(',', $f['columns']) => DB::table('staff_audit_logs as a')
        ->leftJoin($f['foreign_table'] . ' as r', 'r.' . $f['foreign_columns'][0], '=', 'a.' . $f['columns'][0])
        ->whereNotNull('a.' . $f['columns'][0])->whereNull('r.' . $f['foreign_columns'][0])->count()])->all();
    $ids = [];
    for ($i = 1; $i <= 30; $i++) {
        $u = 'sconc_bench_s' . $i;
        $ids[$i] = DB::table('staff_users')->where('username', $u)->value('id') ?? DB::table('staff_users')->insertGetId(['name' => 'Synthetic Bench ' . $i,
            'username' => $u, 'password' => '!', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
    mt_srand(6303);
    $mix = ['kitchen_report.export' => 22, 'kitchen_investigation.raw' => 14, 'report_cache.refresh' => 14, 'kitchen_station.updated' => 6,
        'permissions.updated' => 14, 'staff.updated' => 9, 'staff.password_changed' => 5, 'staff.password_reset' => 3, 'staff.deactivated' => 2,
        'staff.activated' => 1, 'staff.created' => 2, 'permissions.updated.refused' => 3, 'menu_cost_alert.settings' => 5];
    $targeted = ['permissions.updated', 'staff.updated', 'staff.password_changed', 'staff.password_reset', 'staff.deactivated', 'staff.activated', 'staff.created', 'permissions.updated.refused'];
    $bag = [];
    foreach ($mix as $a => $w) {
        $bag = array_merge($bag, array_fill(0, $w, $a));
    }
    $span = 3 * 365 * 86400;
    $startTs = Carbon::now()->getTimestamp() - $span;
    $t0 = microtime(true);
    $batch = [];
    for ($i = 0; $i < $n; $i++) {
        $a = $bag[mt_rand(0, count($bag) - 1)];
        $at = date('Y-m-d H:i:s', (int) ($startTs + $i * ($span / $n)));
        $batch[] = ['actor_staff_user_id' => $ids[mt_rand(1, 8)], 'target_staff_user_id' => in_array($a, $targeted, true) ? $ids[mt_rand(1, 30)] : null,
            'action' => $a, 'description' => json_encode(['outcome' => str_ends_with($a, '.refused') ? 'refused' : 'done', 'synthetic' => 'sconc bench ' . mt_rand(1, 99999)]),
            'created_at' => $at, 'updated_at' => $at];
        if (count($batch) === 1000) {
            DB::table('staff_audit_logs')->insert($batch);
            $batch = [];
        }
    }
    $batch && DB::table('staff_audit_logs')->insert($batch);
    $loadMs = round((microtime(true) - $t0) * 1000);

    $history = app(App\Services\Staff\AuditHistory::class);
    $tz = config('app.timezone');
    $today = Carbon::now($tz)->toDateString();
    $days = fn (int $d) => Carbon::now($tz)->subDays($d - 1)->toDateString();
    $base = ['from' => $days(7), 'to' => $today, 'actor' => null, 'target' => null, 'event' => '', 'module' => '', 'outcome' => '', 'q' => ''];
    $year = ['from' => $days(366)] + $base;
    $scenarios = ['initial page (7 days)' => [$base, 1], 'page 20 (7 days)' => [$base, 20], 'date range 90 days' => [['from' => $days(90)] + $base, 1],
        'date range 366 days' => [$year, 1], 'date range 366 days, page 50' => [$year, 50], 'actor (366 days)' => [['actor' => $ids[3]] + $year, 1],
        'target (366 days)' => [['target' => $ids[7]] + $year, 1], 'event (366 days)' => [['event' => 'staff.deactivated'] + $year, 1],
        'module staff (366 days)' => [['module' => 'staff'] + $year, 1], 'combined target+outcome (90 days)' => [['target' => $ids[7], 'outcome' => 'refused', 'from' => $days(90)] + $base, 1],
        'search staff name (366 days)' => [['q' => 'Bench 7'] + $year, 1], 'search, no match (366 days)' => [['q' => 'zzzz-none'] + $year, 1]];
    $measure = function (array $f, int $page) use ($history, $db): array {
        Illuminate\Pagination\Paginator::currentPageResolver(fn () => $page);
        $times = [];
        for ($r = 0; $r < 6; $r++) {
            $t = hrtime(true);
            $history->search($f);
            $times[] = (hrtime(true) - $t) / 1e6;
        }
        array_shift($times);
        sort($times);
        $db->flushQueryLog();
        $db->enableQueryLog();
        $history->search($f);
        $q = $db->getQueryLog()[0];
        $db->disableQueryLog();
        $explain = $db->getDriverName() === 'sqlite'
            ? implode(' | ', array_map(fn ($r) => $r->detail, $db->select('EXPLAIN QUERY PLAN ' . $q['query'], $q['bindings'])))
            : implode(' | ', array_map(fn ($r) => ($r->table ?? '') . ':' . ($r->type ?? '') . ':' . ($r->key ?? 'none') . ':' . ($r->rows ?? '') . ':' . ($r->Extra ?? ''), $db->select('EXPLAIN ' . $q['query'], $q['bindings'])));

        return ['median_ms' => round($times[2], 2), 'max_ms' => round(max($times), 2), 'plan' => $explain];
    };
    $lookup = function () use ($db, $ids): float {
        $times = [];
        for ($r = 0; $r < 6; $r++) {
            $t = hrtime(true);
            $db->table('staff_audit_logs')->where('target_staff_user_id', $ids[7])->where('action', 'staff.deactivated')->where('created_at', '>=', Carbon::now()->subHours(2))->exists();
            $times[] = (hrtime(true) - $t) / 1e6;
        }
        array_shift($times);
        sort($times);

        return round($times[2], 3);
    };
    $insertCost = function () use ($db, $ids): float {
        $t = hrtime(true);
        for ($i = 0; $i < 100; $i++) {
            $db->transaction(fn () => $db->table('staff_audit_logs')->insert(['actor_staff_user_id' => $ids[2], 'target_staff_user_id' => $ids[7], 'action' => 'staff.updated',
                'description' => '{"outcome":"done","synthetic":"sconc bench insert"}', 'created_at' => now(), 'updated_at' => now()]));
        }

        return round((hrtime(true) - $t) / 1e6 / 100, 3);
    };
    $variants = ['current' => null, 'created_at' => ['created_at'], 'action+created_at' => ['action', 'created_at'],
        'actor+created_at' => ['actor_staff_user_id', 'created_at'], 'target+created_at' => ['target_staff_user_id', 'created_at']];
    $result = [];
    foreach ($variants as $label => $cols) {
        $name = 'sconc_bench_' . preg_replace('/[^a-z]/', '', $label);
        if ($cols) {
            $schema->table('staff_audit_logs', fn ($t) => $t->index($cols, $name));
        }
        $v = ['session_lookup_ms' => $lookup(), 'insert_ms_per_row' => $insertCost()];
        foreach ($scenarios as $sname => [$f, $page]) {
            $v[$sname] = $measure($f, $page);
        }
        if ($cols) {
            $present = collect($schema->getIndexes('staff_audit_logs'))->pluck('name')->all();
            foreach (array_diff(array_keys($definitions), $present) as $lost) {
                $schema->table('staff_audit_logs', fn ($t) => $t->index($definitions[$lost], $lost));
                $restored[] = $label . ': ' . $lost;
            }
            $schema->table('staff_audit_logs', fn ($t) => $t->dropIndex($name));
        }
        $result[$label] = $v;
    }
    $indexesAfter = collect($schema->getIndexes('staff_audit_logs'))->pluck('name')->sort()->values()->all();
    out(['cmd' => 'bench-audit', 'rows_added' => $n, 'rows_total' => DB::table('staff_audit_logs')->count(), 'load_ms' => $loadMs,
        'indexes_restored' => $indexesBefore === $indexesAfter, 'indexes' => $indexesAfter, 'foreign_key_indexes_put_back' => $restored,
        'schema_before' => $schemaBefore, 'schema_after' => $schemaOf(), 'schema_identical' => $schemaBefore === $schemaOf(), 'orphan_rows_by_foreign_key' => $orphans(), 'driver' => $db->getDriverName(), 'variants' => $result]);
    exit(0);
}

if ($cmd === 'fingerprint') {
    // Row counts of the disposable database's tables (independent before-and-after check of the run).
    $db = DB::connection('mysql');
    $names = $SELFTEST ? array_map(fn ($r) => $r->name, $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"))
        : array_map(fn ($r) => $r->n, $db->select('SELECT table_name AS n FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name', [SCONC_DB]));
    $counts = [];
    foreach ($names as $n) {
        $counts[$n] = (int) $db->table($n)->count();
    }
    out(['cmd' => 'fingerprint', 'tables' => $counts]);
    exit(0);
}

refuse('unknown command (check, prepare, seed, hold, worker, state, audit, bench-audit, fingerprint)');
