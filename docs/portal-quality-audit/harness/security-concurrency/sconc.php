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

const SCONC_DB = 'gfs_portal_security_disposable';
const SCONC_FORBIDDEN = ['db_gfs_dashboard', 'db_gundaling', 'gfs_kitchen_conc_disposable', 'mysql', 'performance_schema', 'sys'];
const SCONC_MIGRATIONS = [
    '0001_01_01_000000_create_users_table.php', '0001_01_01_000001_create_cache_table.php', '0001_01_01_000003_staff_audit_logs.php',
    '2026_05_30_000001_create_tickets_table.php', '2026_05_30_000002_create_ticket_replies_table.php',
    '2026_05_30_000003_add_email_to_staff_users_table.php', '2026_07_09_000001_add_api_token_to_staff_users.php',
    '2026_07_09_000002_add_restrict_today_report_to_staff_users.php',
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
    echo json_encode($row, JSON_UNESCAPED_SLASHES), "\n";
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
    $limiter = new Illuminate\Cache\RateLimiter(app('cache')->store('database'));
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
    if (! $store instanceof Illuminate\Cache\DatabaseStore || RateLimiter::getFacadeRoot() !== $limiter) {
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
    $base = ['round' => $round, 'index' => $index, 'action' => $action];

    if ($action === 'ticket') {
        // ticket <key|-> <mail: ok|fail> [at: Y-m-d H:i:s|-] [delay_ms]
        [$key, $mail, $at, $delay] = [$argv[6] ?? '-', $argv[7] ?? 'ok', $argv[8] ?? '-', (int) ($argv[9] ?? 0)];
        if ($at !== '-') {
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

    // Staff and permission actions: <actor> <target> as account suffixes of this round
    [$actorU, $targetU] = [$argv[6] ?? '', $argv[7] ?? ''];
    $svc = app(StaffAdministration::class);
    $actor = staff($p . $actorU);
    $target = staff($p . $targetU);
    // Phase 6E.3B: the session fingerprint each worker's "browser" holds, read before the start (all the same).
    $credential = StaffSession::fingerprint($target);
    $lag = waitUntil($start);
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
            default          => refuse('unknown action'),
        };
        $result = 'done';
    } catch (Throwable $e) {
        $result = classify($e);
    }
    out($base + ['result' => $result, 'actor' => $actorU, 'target' => $targetU, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $lag]);
    exit(0);
}

if ($cmd === 'state') {
    // state <round>: the after-state read from the database, independently of what the workers reported.
    $round = $argv[2] ?? '';
    $p = 'sconc_' . str_replace('-', '', $round) . '_';
    $ids = DB::table('staff_users')->whereRaw("username LIKE ? ESCAPE '!'", [str_replace('_', '!_', $p) . '%'])->pluck('id', 'username');
    $holders = app(StaffAdministration::class)->holders();
    $tickets = DB::table('tickets')->whereRaw("subject LIKE ? ESCAPE '!'", [str_replace('_', '!_', $p) . 'ticket %'])->pluck('ticket_number')->all();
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
        'numbers' => $tickets, 'password' => $password, 'limiter_attempts' => RateLimiter::attempts('sconc:' . $round)]);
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

refuse('unknown command (check, prepare, seed, hold, worker, state, fingerprint)');
