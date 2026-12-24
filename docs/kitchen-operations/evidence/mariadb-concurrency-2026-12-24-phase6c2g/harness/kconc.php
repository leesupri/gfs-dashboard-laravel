<?php
// GFS Kitchen Operations: isolated MariaDB concurrency test, Phase 4 preparation and Phase 5 recovery.
// Development MariaDB on this PC only, database gfs_kitchen_conc_disposable only, synthetic simulation data only.
// Driven by run.sh. Never creates or drops a database; never writes outside the disposable database.
//
// Credentials of the restricted test account, at run time only:
//   KCONC_DB_USERNAME + KCONC_DB_PASSWORD in the process environment, or
//   KCONC_CREDENTIALS_FILE = a file outside the repository with two lines: username, password.
// Never on the command line (visible in process lists), never in .env, never printed.
//
// Isolation, per process:
//  - five application migrations call Schema::connection('mysql'), so this process (only) points its own
//    in-memory "mysql" connection definition at the disposable database with the restricted account; the
//    config files, .env and the running application are untouched;
//  - every other connection is refused when it is opened (ConnectionEstablished guard); the fingerprint
//    command opens the application and Quinos connections read-only (SELECT / CHECKSUM / SHOW only);
//  - any statement naming another database is refused before it runs;
//  - cache, mail and queue are in-memory/sync.
//
// Server identity: KCONC_EXPECTED_HOST = the development server's hostname (@@hostname), supplied by the operator
// at run time. Mandatory for every MariaDB command: there is no default and no fallback, the comparison is exact,
// and the value is never printed.
//
// KCONC_SELFTEST=1 runs the same rounds on a scratch SQLite copy of the simulation, only to check this harness.

const KCONC_DB = 'gfs_kitchen_conc_disposable';
const KCONC_FORBIDDEN = ['db_gfs_dashboard', 'db_gundaling', 'reports_mysql'];
// Synthetic duty leads (disposable or self-test database only): see addLeads().
const KCONC_LEAD_PERMISSIONS = ['kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.review', 'kitchen.recovery.authorise',
    'kitchen.recovery.override', 'kitchen.monitor.station', 'kitchen.monitor.all', 'kitchen.monitor.configure'];
define('KCONC_DIR', str_replace('\\', '/', __DIR__));

if (getenv('KITCHEN_SIMULATION') !== false && getenv('KITCHEN_SIMULATION') !== '') {
    fwrite(STDERR, "refused: unset KITCHEN_SIMULATION (this harness is not the simulation)\n");
    exit(2);
}
chdir(dirname(__DIR__, 4));   // this file lives in storage/app/kitchen-acceptance/mariadb-concurrency
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

$SELFTEST = getenv('KCONC_SELFTEST') === '1';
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
function nowStr(): string
{
    return now()->format('Y-m-d H:i:s');
}

if (app()->environment() !== 'local') {
    refuse('APP_ENV is not local');
}
if (App\Services\Kitchen\Simulation\SimulationMode::active()) {
    refuse('the simulation is active in this process');
}
config(['cache.default' => 'array', 'mail.default' => 'array', 'queue.default' => 'sync', 'session.driver' => 'array']);

// ── Connection guard ─────────────────────────────────────────────────────────────────
$GLOBALS['kconc_allowed'] = [];      // name => 'rw' | 'ro'
foreach (array_keys(DB::getConnections()) as $n) {
    DB::purge($n);                   // nothing opened during boot stays open
}
Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $e) {
    $n = $e->connectionName;
    $mode = $GLOBALS['kconc_allowed'][$n] ?? null;
    if ($mode === null) {
        throw new RuntimeException("refused: connection [{$n}] is not allowed in this harness");
    }
    $e->connection->beforeExecuting(function (string $sql) use ($n, $mode) {
        if ($mode === 'ro' && ! preg_match('/^\s*(select|checksum|show)\b|^\s*pragma\s+(table_info|foreign_keys)\b/i', $sql)) {
            throw new RuntimeException("refused: [{$n}] is read-only here");
        }
        if ($mode === 'rw' && (preg_match('/\b(' . implode('|', KCONC_FORBIDDEN) . ')\b/i', $sql) || preg_match('/(`test`|\btest)\s*\.|\buse\s+`?test\b/i', $sql))) {
            throw new RuntimeException('refused: a statement named another database');
        }
    });
});

/** The operator-supplied hostname of the development server. Refuses when it is missing: no fallback. */
function expectedHost(): string
{
    $h = getenv('KCONC_EXPECTED_HOST');
    if ($h === false || trim($h) === '' || trim($h) !== $h) {
        refuse('server identity: KCONC_EXPECTED_HOST (the development server hostname) is required, with no surrounding spaces');
    }

    return $h;
}
function credentials(): array
{
    $u = getenv('KCONC_DB_USERNAME');
    $p = getenv('KCONC_DB_PASSWORD');
    if (($u === false || $u === '') && ($f = getenv('KCONC_CREDENTIALS_FILE'))) {
        $real = realpath($f);
        if ($real === false || str_starts_with(strtolower(str_replace('\\', '/', $real)), strtolower(str_replace('\\', '/', base_path())))) {
            refuse('KCONC_CREDENTIALS_FILE must exist outside the repository');
        }
        $lines = preg_split('/\r?\n/', (string) file_get_contents($real));
        [$u, $p] = [trim($lines[0] ?? ''), rtrim($lines[1] ?? '', "\r\n")];
    }
    if ($u === false || $u === '' || $p === false) {
        refuse('no restricted-account credentials (KCONC_DB_USERNAME/KCONC_DB_PASSWORD or KCONC_CREDENTIALS_FILE)');
    }

    return [(string) $u, (string) $p];
}

/** Points this process's own "mysql" connection at the disposable database with the restricted account. */
function rewire(bool $selftest): void
{
    $base = config('database.connections.mysql');
    if ($selftest) {
        $file = KCONC_DIR . '/selftest.sqlite';
        // As the simulation does: WAL, and the write lock taken at BEGIN, so a second writer waits instead of failing.
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false,
            'busy_timeout' => 10000, 'journal_mode' => 'wal', 'synchronous' => 'normal', 'transaction_mode' => 'IMMEDIATE']]);
        $GLOBALS['kconc_allowed']['mysql'] = 'rw';

        return;
    }
    [$user, $pass] = credentials();
    if (($base['driver'] ?? '') !== 'mysql' || ! in_array(strtolower(trim((string) $base['host'])), ['127.0.0.1', 'localhost', '::1'], true)) {
        refuse('the application connection is not a MySQL/MariaDB server on this PC');
    }
    if ($user === ($base['username'] ?? null) || $user === config('database.connections.reports_mysql.username')) {
        refuse('the test account must be separate from the application and Quinos accounts');
    }
    config(['database.connections.kconc_ref' => $base]);   // the application account: identity comparison only, read-only
    config(['database.connections.mysql' => array_merge($base, ['url' => null, 'database' => KCONC_DB, 'username' => $user, 'password' => $pass])]);
    $GLOBALS['kconc_allowed']['mysql'] = 'rw';
}

/** Server identity, database, account privileges and contents. Refuses on any mismatch; returns a summary (no grant lines). */
function verify(bool $selftest, bool $withRef = false): array
{
    if ($selftest) {
        return ['selftest' => true, 'objects' => count(DB::connection('mysql')->select("SELECT name FROM sqlite_master WHERE type = 'table'"))];
    }
    $db = DB::connection('mysql');
    try {
        $id = $db->selectOne('SELECT @@hostname AS h, @@port AS p, @@version AS v, @@datadir AS d, DATABASE() AS db, CURRENT_USER() AS cu, @@tx_isolation AS iso, @@innodb_lock_wait_timeout AS lw');
    } catch (QueryException $e) {
        refuse('cannot connect to ' . KCONC_DB . ' with the test account (error ' . ($e->errorInfo[1] ?? '?') . ': it may not exist yet, or the account has no access)');
    }
    [$user] = credentials();
    if ((string) $id->h !== expectedHost()) {
        refuse('server identity: hostname is not the development server');
    }
    if ($id->db !== KCONC_DB) {
        refuse('database name mismatch');
    }
    if (strtolower(explode('@', (string) $id->cu)[0]) !== strtolower($user)) {
        refuse('the server authenticated a different account (anonymous or proxy match)');
    }
    $summary = ['server' => ['hostname_is_dev' => true, 'port' => (int) $id->p, 'version' => $id->v, 'isolation' => $id->iso, 'lock_wait_timeout' => (int) $id->lw],
        'database' => KCONC_DB];
    if ($withRef) {
        $GLOBALS['kconc_allowed']['kconc_ref'] = 'ro';
        $ref = DB::connection('kconc_ref')->selectOne('SELECT @@hostname AS h, @@port AS p, @@version AS v, @@datadir AS d');
        $same = $ref->h === $id->h && (int) $ref->p === (int) $id->p && $ref->v === $id->v && $ref->d === $id->d;
        if (! $same) {
            refuse('server identity: not the same server as the development application database');
        }
        $summary['server']['same_as_dev_app_server'] = true;
        DB::purge('kconc_ref');
        unset($GLOBALS['kconc_allowed']['kconc_ref']);
    }
    // Privileges, parsed here and never printed (a grant line can carry a password hash).
    $grants = array_map(fn ($r) => (string) array_values((array) $r)[0], $db->select('SHOW GRANTS'));
    $p = ['grant_lines' => count($grants), 'global_usage_only' => true, 'database_grant' => false, 'other_grants' => 0, 'grant_option' => false, 'pattern_grant' => false, 'privileges' => []];
    foreach ($grants as $g) {
        if (! preg_match('/^GRANT (.+?) ON (\S+) TO /i', $g, $m)) {
            $p['other_grants']++;   // role or proxy grants
            continue;
        }
        if (preg_match('/WITH GRANT OPTION/i', $g)) {
            $p['grant_option'] = true;
        }
        $privs = array_map(fn ($x) => strtoupper(trim($x)), explode(',', $m[1]));
        if ($m[2] === '*.*') {
            if ($privs !== ['USAGE']) {
                $p['global_usage_only'] = false;
            }
            continue;
        }
        if (preg_match('/^`?([^`.]+)`?\.\*$/', $m[2], $t)) {
            $name = str_replace(['\\_', '\\%'], ['_', '%'], $t[1]);
            if ($name === KCONC_DB) {
                $p['database_grant'] = true;
                $p['pattern_grant'] = $p['pattern_grant'] || $t[1] === KCONC_DB;   // unescaped "_" also matches look-alike names
                $p['privileges'] = array_values(array_unique(array_merge($p['privileges'], $privs)));
                continue;
            }
        }
        $p['other_grants']++;
    }
    $need = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES'];
    $missing = in_array('ALL PRIVILEGES', $p['privileges'], true) ? [] : array_values(array_diff($need, $p['privileges']));
    $schemas = array_map(fn ($r) => strtolower($r->s), $db->select('SELECT schema_name AS s FROM information_schema.schemata'));
    // MariaDB's default install lets every account use `test` (an anonymous grant in mysql.db, not this account's).
    // Accepted on 2026-12-22 as the only exception: never used here, refused in SQL, and fingerprinted before and after.
    $visible = array_values(array_diff($schemas, ['information_schema', strtolower(KCONC_DB), 'test']));
    $summary['account'] = ['separate_from_app_and_quinos' => true, 'grant_lines' => $p['grant_lines'], 'global_usage_only' => $p['global_usage_only'],
        'grant_on_disposable_db' => $p['database_grant'], 'grants_elsewhere' => $p['other_grants'], 'grant_option' => $p['grant_option'],
        'missing_privileges' => $missing, 'other_databases_visible' => count($visible), 'default_test_schema_visible' => in_array('test', $schemas, true),
        'unescaped_pattern_grant' => $p['pattern_grant']];
    if (! $p['global_usage_only'] || $p['other_grants'] > 0 || $p['grant_option'] || $visible !== []) {
        refuse('account privileges: the test account must hold privileges on ' . KCONC_DB . ' only (USAGE globally, no grant option, no other databases). Flags: '
            . json_encode(['global_usage_only' => $p['global_usage_only'], 'grants_elsewhere' => $p['other_grants'], 'grant_option' => $p['grant_option'],
                'other_databases_visible' => $visible, 'grant_lines' => $p['grant_lines']]));
    }
    if (! $p['database_grant'] || $missing !== []) {
        refuse('account privileges: missing on ' . KCONC_DB . ': ' . implode(', ', $missing ?: ['database grant']));
    }
    $o = $db->selectOne('SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?) AS t,
        (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = ?) AS r,
        (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = ?) AS g,
        (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = ?) AS e', [KCONC_DB, KCONC_DB, KCONC_DB, KCONC_DB]);
    $summary['objects'] = ['tables_and_views' => (int) $o->t, 'routines' => (int) $o->r, 'triggers' => (int) $o->g, 'events' => (int) $o->e];

    return $summary;
}

function prepared(): bool
{
    return DB::connection('mysql')->getSchemaBuilder()->hasTable('zz_kconc_prepared');
}

function sessionSetup(bool $selftest): void
{
    $db = DB::connection('mysql');
    if ($selftest) {
        return;
    }
    if (($w = getenv('KCONC_LOCK_WAIT')) !== false && $w !== '') {
        $db->statement('SET SESSION innodb_lock_wait_timeout = ' . max(1, (int) $w));
    }
    if ($t = getenv('KCONC_FAIL_ON')) {   // injected failure: the first INSERT into this table inside the action throws
        if (! preg_match('/^kitchen_[a-z_]+$|^staff_audit_logs$/', $t)) {
            refuse('KCONC_FAIL_ON must name a kitchen table');
        }
    }
}
/** A database error as the driver reports it (MariaDB error number in errorInfo[1]). */
function dbError(int $code, string $message, string $sql = 'COMMIT'): QueryException
{
    $p = new PDOException('SQLSTATE[HY000]: General error: ' . $code . ' ' . $message);
    $p->errorInfo = ['HY000', $code, $message];

    return new QueryException('mysql', $sql, [], $p);
}
function injectFailure(): void
{
    // KCONC_FAIL_COMMIT=committing: the connection "drops" just before the COMMIT is sent (nothing saved, outcome unknown to the
    // application); =committed: it drops right after the COMMIT succeeded (saved, the reply lost). Once per worker.
    if ($c = getenv('KCONC_FAIL_COMMIT')) {
        if (! in_array($c, ['committing', 'committed'], true)) {
            refuse('KCONC_FAIL_COMMIT must be committing or committed');
        }
        $once = true;
        Event::listen($c === 'committing' ? Illuminate\Database\Events\TransactionCommitting::class : Illuminate\Database\Events\TransactionCommitted::class,
            function () use (&$once, $c) {
                if ($once) {
                    $once = false;
                    throw dbError(2006, "MySQL server has gone away (injected: {$c})");
                }
            });
    }
    // Self-test only: contention the SQLite copy cannot produce, so the fail-closed checks can prove the harness sees it.
    $s = getenv('KCONC_SELFTEST') === '1' ? (getenv('KCONC_SABOTAGE') ?: '') : '';
    if (in_array($s, ['deadlock-once', 'busy', 'dberror'], true)) {
        $left = $s === 'busy' ? 2 : 1;
        DB::connection('mysql')->beforeExecuting(function (string $sql, $b, $c) use (&$left, $s) {
            if ($left > 0 && $c->transactionLevel() > 0 && preg_match('/^\s*select\b.*kitchen_work_items/i', $sql)) {
                $left--;
                throw match ($s) {
                    'deadlock-once' => dbError(1213, 'Deadlock found when trying to get lock; try restarting transaction', $sql),
                    'busy' => dbError(1205, 'Lock wait timeout exceeded; try restarting transaction', $sql),
                    default => dbError(1146, "Table 'kconc.sabotage' doesn't exist", $sql),
                };
            }
        });
    }
    if (! ($t = getenv('KCONC_FAIL_ON'))) {
        return;
    }
    // KCONC_FAIL_AFTER=N: let N-1 such INSERTs through and fail the Nth (a failure halfway through a bulk action).
    $nth = max(1, (int) (getenv('KCONC_FAIL_AFTER') ?: 1));
    $seen = 0;
    DB::connection('mysql')->beforeExecuting(function (string $sql) use ($t, $nth, &$seen) {
        if (preg_match('/^\s*insert\s+into\s+[`"]?' . preg_quote($t, '/') . '[`"]?\s/i', $sql) && ++$seen >= $nth) {
            throw new RuntimeException("injected failure before INSERT into {$t}");
        }
    });
}

/** Self-test only: a worker that stops silently, crashes, returns part of its results or hangs (run.py failclosed). */
function sabotage(): ?string
{
    $s = getenv('KCONC_SELFTEST') === '1' ? (getenv('KCONC_SABOTAGE') ?: null) : null;
    if ($s === 'silent') {
        exit(0);
    }
    if ($s === 'crash') {
        fwrite(STDERR, "simulated worker crash\n");
        exit(3);
    }
    if ($s === 'hang') {
        sleep(60);
    }

    return $s;
}

/** One timed action; database errors are classified, never shown as stack traces. */
function timed(array $base, callable $fn): void
{
    $t = microtime(true);
    try {
        $r = $fn();
        foreach ((array) $r as $row) {
            out($base + $row + ['ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $GLOBALS['kconc_lag'] ?? null]);
        }

        return;
    } catch (App\Services\Kitchen\Recovery\RecoveryRefused $e) {
        $base['result'] = 'refused:' . $e->reason;
    } catch (QueryException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $base['result'] = match ($code) {1213 => 'error:deadlock', 1205 => 'error:lock_timeout', 1062 => 'error:duplicate_key', default => 'error:db_' . $code};
        if (str_contains($e->getMessage(), 'database is locked')) {
            $base['result'] = 'error:sqlite_busy';
        }
    } catch (RuntimeException $e) {
        $base['result'] = str_starts_with($e->getMessage(), 'injected failure') ? 'error:injected' : 'error:' . class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 80);
    } catch (Throwable $e) {
        $base['result'] = 'error:' . class_basename($e);
    }
    $base['ms'] = round((microtime(true) - $t) * 1000, 1);
    $base['lag_ms'] = $GLOBALS['kconc_lag'] ?? null;
    out($base);
}
function waitUntil($start): void
{
    // Phase 6C.2G: KCONC_DELAY_MS starts this one worker that much after the shared instant (unset in every earlier round).
    $start = (float) $start + 1000 * (int) (getenv('KCONC_DELAY_MS') ?: 0);
    while (microtime(true) * 1e6 < (float) $start) {
        usleep(200);
    }
    $GLOBALS['kconc_lag'] = round(microtime(true) * 1000 - (float) $start / 1000, 1);   // > 0: this process was still booting at the start time
}
function staff(string $u): App\Models\StaffUser
{
    return App\Models\StaffUser::query()->where('username', $u)->firstOrFail()->load('permissions');
}
function hot(): int
{
    return (int) App\Models\Kitchen\Station::query()->where('code', 'HOT')->value('id');
}

// ── fingerprint: read-only, application and Quinos accounts, no rewiring ─────────────────
if ($cmd === 'fingerprint') {
    // Separate from the restricted workers: this process must not even hold the test account's credentials.
    foreach (['KCONC_DB_USERNAME', 'KCONC_DB_PASSWORD', 'KCONC_CREDENTIALS_FILE'] as $v) {
        if (getenv($v) !== false && getenv($v) !== '') {
            refuse('the fingerprint runs without the test account credentials');
        }
    }
    $GLOBALS['kconc_allowed'] = ['mysql' => 'ro', 'reports_mysql' => 'ro'];
    $fp = ['taken_at' => nowStr(), 'env_sha256' => hash_file('sha256', base_path('.env')), 'schemas' => []];
    foreach (['mysql', 'reports_mysql', 'test'] as $c) {
        $db = DB::connection($c === 'test' ? 'mysql' : $c);
        $schema = $c === 'test' ? 'test' : (string) $db->selectOne('SELECT DATABASE() AS d')->d;
        if ($schema === KCONC_DB) {
            refuse('fingerprint connection points at the disposable database');
        }
        $tables = [];
        foreach ($db->select('SELECT table_name AS n, table_type AS t, engine AS e, data_length AS dl, update_time AS u FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name', [$schema]) as $t) {
            if ($t->t === 'VIEW') {
                $v = $db->selectOne('SELECT view_definition AS d FROM information_schema.views WHERE table_schema = ? AND table_name = ?', [$schema, $t->n]);
                $tables[$t->n] = ['view' => hash('sha256', (string) $v?->d)];
                continue;
            }
            $q = '`' . $schema . '`.`' . str_replace('`', '``', $t->n) . '`';
            $row = ['rows' => (int) $db->selectOne("SELECT COUNT(*) AS n FROM {$q}")->n, 'update_time' => $t->u];
            if ((int) $t->dl <= 64 * 1048576) {   // large Quinos tables: exact count and InnoDB update time instead of a full checksum
                $row['checksum'] = (string) array_values((array) $db->selectOne("CHECKSUM TABLE {$q}"))[1];
            }
            $tables[$t->n] = $row;
        }
        $fp['schemas'][$schema] = $tables;
    }
    file_put_contents($argv[2], json_encode($fp, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    out(['fingerprint' => $argv[2], 'schemas' => array_map('count', $fp['schemas'])]);
    exit;
}
if ($cmd === 'compare') {
    [$a, $b] = [json_decode(file_get_contents($argv[2]), true), json_decode(file_get_contents($argv[3]), true)];
    $diff = [];
    foreach (array_unique(array_merge(array_keys($a['schemas']), array_keys($b['schemas']))) as $s) {
        foreach (array_unique(array_merge(array_keys($a['schemas'][$s] ?? []), array_keys($b['schemas'][$s] ?? []))) as $t) {
            if (($a['schemas'][$s][$t] ?? null) !== ($b['schemas'][$s][$t] ?? null)) {
                $diff[] = "{$s}.{$t}";
            }
        }
    }
    out(['env_unchanged' => $a['env_sha256'] === $b['env_sha256'], 'schemas' => array_map('count', $b['schemas']), 'tables_changed' => $diff]);
    exit;
}

// ── Everything else: the disposable database only ─────────────────────────────────────
rewire($SELFTEST);

if ($cmd === 'check') {
    if ($SELFTEST) {
        out(['selftest' => true, 'note' => 'no server, account or privilege checks in a self-test']);
        exit;
    }
    $s = verify($SELFTEST, ! $SELFTEST);
    $s['prepared'] = ! $SELFTEST && $s['objects']['tables_and_views'] > 0 ? prepared() : null;
    $s['ready'] = $SELFTEST || $s['objects']['tables_and_views'] === 0 || $s['prepared'];
    out($s);
    exit($s['ready'] ? 0 : 3);
}

if ($cmd === 'diag') {   // what a prepare left behind: migrations recorded, table count (disposable database only)
    verify(false);
    $db = DB::connection('mysql');
    $m = $db->getSchemaBuilder()->hasTable('migrations') ? $db->table('migrations')->orderBy('id')->pluck('migration')->all() : [];
    out(['migrations' => count($m), 'last' => array_slice($m, -3), 'tables' => count($db->getSchemaBuilder()->getTableListing())]);
    exit;
}
/**
 * Read-only inventory of the disposable database before any reset: every object must be one the harness made from the
 * simulation's synthetic schema, and every staff reference must be a synthetic (sim_) account. Never prints row data.
 */
function inventory(): array
{
    $s = verify(false, true);   // server identity (same server as the development application), database name, restricted account
    $db = DB::connection('mysql');
    $ro = new PDO('sqlite:' . base_path('storage/app/kitchen-simulation/app.sqlite'), null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    $simTables = $ro->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    $ro = null;
    $expected = array_merge($simTables, ['migrations', 'zz_kconc_prepared', 'zz_kconc_picks', 'zz_kconc_wb_batches']);
    $tables = $db->select('SELECT table_name AS n, table_type AS t FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name', [KCONC_DB]);
    $names = array_map(fn ($t) => $t->n, $tables);
    $views = array_values(array_map(fn ($t) => $t->n, array_filter($tables, fn ($t) => $t->t !== 'BASE TABLE')));
    $unexpected = array_values(array_diff($names, $expected));
    $rows = [];
    foreach ($names as $n) {
        $rows[$n] = (int) $db->selectOne('SELECT COUNT(*) AS c FROM `' . str_replace('`', '``', $n) . '`')->c;
    }
    $meta = in_array('zz_kconc_prepared', $names, true) ? json_decode((string) $db->table('zz_kconc_prepared')->where('id', 1)->value('meta'), true) : null;
    $schema = $db->getSchemaBuilder();
    $staff = in_array('staff_users', $names, true) ? $db->table('staff_users')->pluck('username', 'id')->all() : [];
    $nonSynthetic = count(array_filter($staff, fn ($u) => ! preg_match('/^sim_[a-z0-9_]+$/', (string) $u)));
    $ids = array_map('intval', array_keys($staff));
    $refs = 0;
    foreach (['security_permissions' => 'staff_user_id', 'staff_audit_logs' => 'actor_staff_user_id', 'user_page_logs' => 'staff_user_id'] as $t => $c) {
        if (in_array($t, $names, true) && $schema->hasColumn($t, $c)) {
            $refs += $db->table($t)->whereNotNull($c)->when($ids !== [], fn ($q) => $q->whereNotIn($c, $ids))->count();
        }
    }
    $users = in_array('users', $names, true) ? $rows['users'] : 0;
    $problems = [];
    if ($unexpected !== []) {
        $problems[] = 'tables not made by the harness: ' . implode(', ', $unexpected);
    }
    if ($views !== [] || $s['objects']['routines'] + $s['objects']['triggers'] + $s['objects']['events'] > 0) {
        $problems[] = 'views, routines, triggers or events present';
    }
    if ($names !== [] && ! is_array($meta)) {
        $problems[] = 'no harness preparation record (zz_kconc_prepared)';
    }
    if ($nonSynthetic > 0) {
        $problems[] = "{$nonSynthetic} staff account(s) that are not synthetic (sim_)";
    }
    if ($refs > 0) {
        $problems[] = "{$refs} staff reference(s) to accounts outside the synthetic set";
    }
    if ($users > 0) {
        $problems[] = "{$users} row(s) in users (the simulation has none)";
    }

    return ['server' => $s['server'], 'database' => $s['database'], 'account' => $s['account'], 'objects' => $s['objects'],
        'tables' => count($names), 'expected_tables' => count($expected), 'unexpected_tables' => $unexpected, 'views' => $views,
        'prepared' => is_array($meta) ? ['prepared_at' => $meta['prepared_at'] ?? null, 'snapshot_sha256' => $meta['snapshot_sha256'] ?? null] : null,
        'staff_accounts' => count($staff), 'non_synthetic_staff' => $nonSynthetic, 'foreign_staff_references' => $refs,
        'rows_total' => array_sum($rows), 'rows_by_table' => array_filter($rows), 'harness_owned' => $problems === [], 'problems' => $problems];
}
if ($cmd === 'inventory') {
    $i = inventory();
    out($i);
    exit($i['harness_owned'] ? 0 : 3);
}
if ($cmd === 'reset') {
    // Empties the disposable database ONLY (drops its tables one by one; the database itself, its account and grants are kept).
    // Needs KCONC_RESET_CONFIRM = the exact database name, and a clean inventory immediately before.
    if (getenv('KCONC_RESET_CONFIRM') !== KCONC_DB) {
        refuse('reset needs KCONC_RESET_CONFIRM=' . KCONC_DB);
    }
    $i = inventory();
    if (! $i['harness_owned']) {
        refuse('reset stopped: ' . implode('; ', $i['problems']));
    }
    $db = DB::connection('mysql');
    if ((string) $db->selectOne('SELECT DATABASE() AS d')->d !== KCONC_DB) {
        refuse('reset stopped: the connection is not on ' . KCONC_DB);
    }
    $db->statement('SET FOREIGN_KEY_CHECKS = 0');
    $dropped = 0;
    foreach ($db->select('SELECT table_name AS n FROM information_schema.tables WHERE table_schema = ? AND table_type = ?', [KCONC_DB, 'BASE TABLE']) as $t) {
        $db->statement('DROP TABLE `' . KCONC_DB . '`.`' . str_replace('`', '``', $t->n) . '`');
        $dropped++;
    }
    $db->statement('SET FOREIGN_KEY_CHECKS = 1');
    $after = verify(false, true);
    out(['reset' => KCONC_DB, 'tables_dropped' => $dropped, 'objects_after' => $after['objects'], 'previous_preparation' => $i['prepared']]);
    exit($after['objects'] === ['tables_and_views' => 0, 'routines' => 0, 'triggers' => 0, 'events' => 0] ? 0 : 3);
}
if ($cmd === 'prepare') {
    // A frozen, consistent copy (VACUUM INTO includes the WAL) of the simulation's synthetic application database is the only data source.
    $snap = KCONC_DIR . '/sim-snapshot.sqlite';
    foreach ([$snap, KCONC_DIR . '/selftest.sqlite'] as $f) {
        foreach (['', '-wal', '-shm'] as $x) {
            if (is_file($f . $x)) {
                unlink($f . $x);
            }
        }
    }
    $simPdo = new PDO('sqlite:' . base_path('storage/app/kitchen-simulation/app.sqlite'));
    $simPdo->exec('PRAGMA busy_timeout = 10000');
    $simPdo->exec('VACUUM INTO ' . $simPdo->quote($snap));
    $simPdo = null;
    if ($SELFTEST) {
        copy($snap, KCONC_DIR . '/selftest.sqlite');
        DB::connection('mysql')->statement('CREATE TABLE zz_kconc_prepared (id INTEGER PRIMARY KEY, meta TEXT)');
        DB::connection('mysql')->statement('CREATE TABLE zz_kconc_picks (work_item_id INTEGER PRIMARY KEY, version INTEGER, qty_started REAL, qty_ready REAL, picked_at TEXT, workflow_mode TEXT, workflow_mode_basis TEXT)');
        addLeads();
        DB::connection('mysql')->table('kitchen_collector_state')->update(['last_success_at' => nowStr()]);
        out(['prepared' => 'selftest', 'snapshot_sha256' => hash_file('sha256', $snap)]);
        exit;
    }
    $s = verify(false, true);
    if ($s['objects'] !== ['tables_and_views' => 0, 'routines' => 0, 'triggers' => 0, 'events' => 0]) {
        refuse(KCONC_DB . ' is not empty');
    }
    if (Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]) !== 0
        || Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]) !== 0) {
        refuse('migration into the disposable database failed');
    }
    copySnapshot($snap);
    exit;
}
if ($cmd === 'prepare-copy') {   // resume after the migrations: only when they all ran and nothing was copied yet
    verify(false, true);
    if (prepared()) {
        refuse('already prepared');
    }
    $snap = KCONC_DIR . '/sim-snapshot.sqlite';
    if (! is_file($snap)) {
        refuse('no snapshot');
    }
    try {
        copySnapshot($snap);
    } catch (Throwable $e) {
        refuse('copy failed: ' . class_basename($e) . ($e instanceof QueryException ? ' ' . ($e->errorInfo[1] ?? '') . ' ' . mb_substr((string) ($e->errorInfo[2] ?? ''), 0, 160) : ': ' . mb_substr($e->getMessage(), 0, 160)));
    }
    exit;
}
/**
 * Two synthetic duty leads, in the disposable (or self-test) database only, for the cooldown-override and
 * self-authorisation rounds. kitchen.recovery.override is never granted to a real account by this harness or by the
 * application; these rows are copies of the synthetic sim_manager account with an unusable random password.
 */
function addLeads(): array
{
    $db = DB::connection('mysql');
    $base = (array) $db->table('staff_users')->where('username', 'sim_manager')->first();
    if ($base === []) {
        refuse('the synthetic sim_manager account is missing from the snapshot');
    }
    $made = [];
    foreach (['sim_lead1' => 'Sim Duty Lead 1', 'sim_lead2' => 'Sim Duty Lead 2'] as $u => $name) {
        if ($db->table('staff_users')->where('username', $u)->exists()) {
            continue;
        }
        $row = $base;
        unset($row['id']);
        $row['username'] = $u;
        $row['name'] = $name;
        $row['password'] = Illuminate\Support\Facades\Hash::make(Illuminate\Support\Str::random(48));   // unusable: never written anywhere
        foreach (['remember_token', 'last_login_at', 'last_login_ip'] as $c) {
            if (array_key_exists($c, $row)) {
                $row[$c] = null;
            }
        }
        $id = $db->table('staff_users')->insertGetId($row);
        foreach (KCONC_LEAD_PERMISSIONS as $perm) {
            App\Models\SecurityPermission::query()->firstOrCreate(['staff_user_id' => $id, 'route_name' => $perm], ['can_view' => true]);
        }
        $made[] = $u;
    }

    return $made;
}
function copySnapshot(string $snap): void
{
    $GLOBALS['kconc_allowed']['kconc_snapshot'] = 'ro';
    config(['database.connections.kconc_snapshot' => ['driver' => 'sqlite', 'database' => $snap, 'prefix' => '', 'foreign_key_constraints' => false]]);
    $dst = DB::connection('mysql');
    $src = DB::connection('kconc_snapshot');
    $dst->statement('SET FOREIGN_KEY_CHECKS = 0');
    $copied = [];
    foreach ($src->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name != 'migrations' ORDER BY name") as $t) {
        if (! $dst->getSchemaBuilder()->hasTable($t->name)) {
            continue;
        }
        $cols = array_values(array_intersect(array_column($src->select("PRAGMA table_info(\"{$t->name}\")"), 'name'), $dst->getSchemaBuilder()->getColumnListing($t->name)));
        $n = 0;
        $seeded = $dst->table($t->name)->count();
        if ($seeded > 0) {   // rows the migrations seeded; the snapshot (migrated by the same files) holds them too
            $dst->table($t->name)->delete();
            $GLOBALS['kconc_seed_replaced'][$t->name] = $seeded;
        }
        foreach ($src->table($t->name)->select($cols)->orderBy($cols[0])->cursor()->chunk(200) as $chunk) {
            $dst->table($t->name)->insert($chunk->map(fn ($r) => (array) $r)->all());
            $n += $chunk->count();
        }
        $copied[$t->name] = $n;
    }
    $dst->statement('SET FOREIGN_KEY_CHECKS = 1');
    $dst->statement('CREATE TABLE zz_kconc_prepared (id INT PRIMARY KEY, meta TEXT)');
    $dst->statement('CREATE TABLE zz_kconc_picks (work_item_id BIGINT PRIMARY KEY, version INT, qty_started DECIMAL(10,3), qty_ready DECIMAL(10,3), picked_at DATETIME, workflow_mode VARCHAR(16) NULL, workflow_mode_basis VARCHAR(24) NULL)');
    $leads = addLeads();
    $dst->table('zz_kconc_prepared')->insert(['id' => 1, 'meta' => json_encode(['prepared_at' => nowStr(), 'snapshot_sha256' => hash_file('sha256', $snap), 'copied' => $copied])]);
    $dst->table('kitchen_collector_state')->update(['last_success_at' => nowStr()]);
    out(['prepared' => KCONC_DB, 'tables_copied' => count($copied), 'rows_copied' => array_sum($copied), 'seed_rows_replaced' => $GLOBALS['kconc_seed_replaced'] ?? [], 'snapshot_sha256' => hash_file('sha256', $snap),
        'synthetic_leads' => $leads]);
}

// Rounds and audit need a prepared disposable database.
$v = verify($SELFTEST);
if (! prepared()) {
    refuse(KCONC_DB . ' is not prepared (run prepare first)');
}
sessionSetup($SELFTEST);
if ($SELFTEST) {
    DB::connection('mysql')->statement('PRAGMA busy_timeout = 10000');
}

if ($cmd === 'freshen') {   // keep the copied collector state current (disposable copy only)
    DB::connection('mysql')->table('kitchen_collector_state')->update(['last_success_at' => nowStr()]);
    out(['freshened' => true]);
    exit;
}

if ($cmd === 'status') {
    if ($SELFTEST) {
        out(['Innodb_deadlocks' => null]);
        exit;
    }
    $r = [];
    foreach (DB::connection('mysql')->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_deadlocks','Innodb_row_lock_waits','Innodb_row_lock_time','Innodb_row_lock_current_waits')") as $x) {
        $r[$x->Variable_name] = (int) $x->Value;
    }
    out($r);
    exit;
}

// ── Phase 4: preparation ──────────────────────────────────────────────────────────────
if ($cmd === 'p4pick') {   // N pending top-level HOT items with at least MINQTY portions; initial state recorded for the lost-update audit
    [$n, $min] = [(int) $argv[2], (float) ($argv[3] ?? 1)];
    $lines = App\Models\Kitchen\SourceLine::query()->whereNull('quinos_parent_line_id')->where('quantity_sent', '>=', $min)->pluck('id');
    $taken = DB::connection('mysql')->table('zz_kconc_picks')->pluck('work_item_id');
    $items = App\Models\Kitchen\WorkItem::query()->where('station_key', hot())->where('status', 'pending')->whereNull('cancel_notice')
        ->whereIn('source_line_id', $lines)->whereNotIn('id', $taken)
        // lines also prepared at another station are kept for the Phase 6B shared-station round (R16)
        ->whereNotIn('source_line_id', App\Models\Kitchen\WorkItem::query()->where('station_key', '<>', hot())->select('source_line_id'))
        ->orderByDesc('id')->limit($n)->get();
    $rows = [];
    foreach ($items as $w) {
        DB::connection('mysql')->table('zz_kconc_picks')->insert(['work_item_id' => $w->id, 'version' => (int) $w->version,
            'qty_started' => (float) $w->qty_started, 'qty_ready' => (float) $w->qty_ready, 'picked_at' => nowStr(),
            'workflow_mode' => $w->workflow_mode, 'workflow_mode_basis' => $w->workflow_mode_basis]);
        $rows[] = [$w->id, (int) $w->version, (float) App\Models\Kitchen\SourceLine::query()->whereKey($w->source_line_id)->value('quantity_sent')];
    }
    out(['picked' => $rows]);
    exit;
}
if ($cmd === 'p4available') {   // read-only: pending top-level HOT items not yet picked
    $lines = App\Models\Kitchen\SourceLine::query()->whereNull('quinos_parent_line_id')->pluck('id');
    $taken = DB::connection('mysql')->table('zz_kconc_picks')->pluck('work_item_id');
    out(['available' => App\Models\Kitchen\WorkItem::query()->where('station_key', hot())->where('status', 'pending')->whereNull('cancel_notice')
        ->whereIn('source_line_id', $lines)->whereNotIn('id', $taken)->count()]);
    exit;
}
if ($cmd === 'p4act') {   // USER ACTION IDS VERSIONS|- QTY|- RID START
    [, , $u, $action, $ids, $versions, $qty, $rid, $start] = $argv;
    $staff = staff($u);
    $access = new App\Services\Kitchen\Monitor\StationAccess($staff);
    $prep = app(App\Services\Kitchen\Monitor\Preparation::class);
    $vs = $versions === '-' ? [] : explode(',', $versions);
    $items = array_map(fn ($id, $i) => ['id' => (int) $id] + (isset($vs[$i]) ? ['version' => (int) $vs[$i]] : []), explode(',', $ids), array_keys(explode(',', $ids)));
    injectFailure();
    $sab = sabotage();
    waitUntil($start);
    timed(['user' => $u, 'action' => $action, 'rid' => $rid], fn () => array_slice(array_map(fn ($r) => ['id' => $r['work_item_id'], 'result' => $r['result']],
        $prep->act($staff, $access, $action, $items, $qty === '-' ? null : (float) $qty, $rid, 'item', nowStr())['results']), 0, $sab === 'partial' ? 1 : null));
    exit;
}
if ($cmd === 'p4state') {
    $ids = array_map('intval', explode(',', $argv[2]));
    foreach (App\Models\Kitchen\WorkItem::query()->whereIn('id', $ids)->orderBy('id')->get() as $w) {
        out(['id' => $w->id, 'status' => $w->status, 'version' => (int) $w->version, 'started' => (float) $w->qty_started, 'ready' => (float) $w->qty_ready,
            'mode' => $w->workflow_mode, 'basis' => $w->workflow_mode_basis,
            'events' => App\Models\Kitchen\WorkItemEvent::query()->where('work_item_id', $w->id)->where('actor_type', 'staff')->count()]);
    }
    exit;
}

if ($cmd === 'p4setting') {   // USER VALUE EXPECTED RID START: switch HOT's preparation tracking, as Monitor Settings does (configure permission, expected value)
    [, , $u, $value, $expected, $rid, $start] = $argv;
    $staff = staff($u);
    $settings = app(App\Services\Kitchen\Monitor\KitchenSettings::class);
    $can = (new App\Services\Kitchen\Monitor\StationAccess($staff))->canConfigure();
    sabotage();
    waitUntil($start);
    // VALUE '-' resets HOT to the system default (removes the station row), as Monitor Settings' reset does.
    timed(['user' => $u, 'action' => 'track_preparation', 'rid' => $rid, 'value' => $value === '-' ? null : (int) $value], function () use ($can, $settings, $staff, $value, $expected, $rid) {
        if (! $can) {
            return [['result' => 'refused:not_permitted']];
        }
        try {
            $settings->set($staff, 'monitor.track_preparation', $value === '-' ? null : (int) $value, hot(), 'Concurrency test ' . $rid . ': switch during active preparation.', (int) $expected);
        } catch (App\Services\Kitchen\Monitor\StaleSetting) {
            return [['result' => 'refused:stale']];
        }

        return [['result' => 'changed']];
    });
    exit;
}
if ($cmd === 'p4settingstate') {
    $sett = app(App\Services\Kitchen\Monitor\KitchenSettings::class);
    out(['value' => $sett->get('monitor.track_preparation', hot()), 'changes' => App\Models\Kitchen\KitchenSettingChange::query()
        ->where('key', 'monitor.track_preparation')->where('scope', 'station')->where('scope_id', hot())->count(),
        'station_row' => App\Models\Kitchen\KitchenSetting::query()->where(['scope' => 'station', 'scope_id' => hot(), 'key' => 'monitor.track_preparation'])->exists()]);
    exit;
}
if ($cmd === 'p4settinghistory') {   // read-only: HOT preparation-tracking changes, oldest first (no names, no reasons beyond the test id)
    foreach (App\Models\Kitchen\KitchenSettingChange::query()->where('key', 'monitor.track_preparation')->where('scope', 'station')->where('scope_id', hot())->orderBy('id')->get() as $c) {
        out(['id' => $c->id, 'old' => $c->old_value, 'new' => $c->new_value, 'test' => preg_match('/kc4-[A-Za-z0-9-]+/', (string) $c->reason, $m) ? $m[0] : null, 'at' => (string) $c->created_at]);
    }
    exit;
}
if ($cmd === 'cfg') {
    out(['cooldown_seconds' => (int) config('kitchen.recovery.cooldown_seconds'), 'allow_self_authorise' => (bool) config('kitchen.recovery.allow_self_authorise')]);
    exit;
}

// ── Phase 5: recovery ─────────────────────────────────────────────────────────────────
$evidence = fn () => app(App\Services\Kitchen\Recovery\RecoveryEvidence::class);
if ($cmd === 'p5setup') {   // N sends with two pending HOT items and no recovery: hashes for [a], [b] and [a,b]
    $rows = [];
    $picked = DB::connection('mysql')->table('zz_kconc_picks')->pluck('work_item_id');
    foreach (App\Models\Kitchen\SourceOrder::query()->whereNotIn('id', App\Models\Kitchen\RecoveryCase::query()->select('source_order_id'))->orderByDesc('id')->get() as $order) {
        $items = App\Models\Kitchen\WorkItem::query()->where('source_order_id', $order->id)->where('station_key', hot())->where('status', 'pending')
            ->whereNotIn('id', $picked)->orderBy('id')->pluck('id')->all();
        if (count($items) < 2) {
            continue;
        }
        [$a, $b] = [$items[0], $items[1]];
        $h = [];
        foreach (['a' => [$a], 'b' => [$b], 'ab' => [$a, $b]] as $k => $sel) {
            $x = $evidence()->assess($order, hot(), $sel, nowStr());
            $h[$k] = $x['can_request'] && ! $x['requires_review'] ? $x['hash'] : null;
        }
        if (! in_array(null, $h, true)) {
            $rows[] = [$order->id, hot(), $a, $b, $h['a'], $h['b'], $h['ab']];
        }
        if (count($rows) >= (int) $argv[2]) {
            break;
        }
    }
    out(['sends' => $rows]);
    exit;
}
$svc = fn () => app(App\Services\Kitchen\Recovery\RecoveryService::class);
if ($cmd === 'p5request') {   // USER RID ORDER STATION ITEMS HASH START
    [, , $u, $rid, $order, $station, $items, $hash, $start] = $argv;
    $staff = staff($u);
    $o = App\Models\Kitchen\SourceOrder::query()->findOrFail((int) $order);
    // Phase 5A refinements: repeat, reason, cooldown override (KCONC_REQ_OPTS, JSON); HASH "-" = the current preview hash.
    $opts = json_decode((string) (getenv('KCONC_REQ_OPTS') ?: '{}'), true) ?: [];
    if ($hash === '-') {
        $hash = $evidence()->assess($o, (int) $station, array_map('intval', explode(',', $items)), nowStr())['hash'];
    }
    injectFailure();
    sabotage();
    waitUntil($start);
    timed(['user' => $u, 'rid' => $rid, 'order' => (int) $order, 'items' => $items], fn () => [['result' => 'requested', 'attempt' => $svc()->request($staff, $o, (int) $station,
        array_map('intval', explode(',', $items)), array_merge(['method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'Concurrency test: the ticket did not arrive.',
            'preview_hash' => $hash], $opts), $rid, nowStr())->id]]);
    exit;
}
if ($cmd === 'p5act') {   // USER ACTION ATTEMPT VERSION RID START
    [, , $u, $action, $attempt, $version, $rid, $start] = $argv;
    $staff = staff($u);
    $s = $svc();
    injectFailure();
    sabotage();
    waitUntil($start);
    timed(['user' => $u, 'action' => $action, 'attempt' => (int) $attempt, 'rid' => $rid], fn () => [['result' => (match ($action) {
        'review' => $s->review($staff, (int) $attempt, (int) $version, 'Concurrency test: checked with the station.', $rid, nowStr()),
        'authorise' => $s->authorise($staff, (int) $attempt, (int) $version, false, $rid, nowStr()),
        'authorise_confirm' => $s->authorise($staff, (int) $attempt, (int) $version, true, $rid, nowStr()),
        'reject' => $s->reject($staff, (int) $attempt, (int) $version, 'Concurrency test: not needed.', $rid, nowStr()),
        'generate' => $s->generate($staff, (int) $attempt, (int) $version, 80, $rid, nowStr()),
        'handoff' => $s->handoff($staff, (int) $attempt, (int) $version, null, $rid, nowStr()),
        'receipt' => $s->reportReceipt($staff, (int) $attempt, (int) $version, 'Concurrency test: the cook received the copy at the pass.', $rid, nowStr()),
    })['result']]]);
    exit;
}
if ($cmd === 'p5delivered') {   // N first copies handed off (or receipt reported), not repeated yet: [attempt, order, station, items, cooldown seconds left]
    $cooldown = (int) config('kitchen.recovery.cooldown_seconds');
    $rows = [];
    $xs = App\Models\Kitchen\RecoveryAttempt::query()->whereIn('status', ['handed_off', 'receipt_reported'])->where('is_repeat', false)
        ->whereNotIn('id', App\Models\Kitchen\RecoveryAttempt::query()->whereNotNull('repeat_of_id')->select('repeat_of_id'))->orderBy('id')->get();
    foreach ($xs as $x) {
        $case = App\Models\Kitchen\RecoveryCase::query()->findOrFail($x->case_id);
        $items = App\Models\Kitchen\RecoveryAttemptLine::query()->where('attempt_id', $x->id)->orderBy('work_item_id')->pluck('work_item_id')->all();
        $last = $x->handed_off_at ?? $x->authorised_at;
        $left = $cooldown - (int) $last->diffInSeconds(now(), true);
        if ($left <= 0 && ($argv[3] ?? '') !== 'any') {
            continue;   // copies from earlier synthetic data, outside any cooldown: not this run's
        }
        $rows[] = [$x->id, (int) $case->source_order_id, (int) $case->station_key, implode(',', $items), $left];
        if (count($rows) >= (int) $argv[2]) {
            break;
        }
    }
    out(['delivered' => $rows]);
    exit;
}
if ($cmd === 'p5who') {   // ATTEMPT -> requester and authoriser usernames
    $x = App\Models\Kitchen\RecoveryAttempt::query()->findOrFail((int) $argv[2]);
    $name = fn ($id) => $id ? App\Models\StaffUser::query()->whereKey($id)->value('username') : null;
    out(['attempt' => $x->id, 'status' => $x->status, 'is_repeat' => (bool) $x->is_repeat, 'requested_by' => $name($x->requested_by), 'authorised_by' => $name($x->authorised_by),
        'override_events' => App\Models\Kitchen\RecoveryEvent::query()->where('attempt_id', $x->id)->where('event', 'cooldown_overridden')->count()]);
    exit;
}
if ($cmd === 'p5attempts') {   // ORDERS -> [[attempt, version, status], ...]
    $orders = array_map('intval', explode(',', $argv[2]));
    $xs = App\Models\Kitchen\RecoveryAttempt::query()->whereIn('case_id', App\Models\Kitchen\RecoveryCase::query()->whereIn('source_order_id', $orders)->select('id'))->orderBy('id')->get();
    out(['attempts' => $xs->map(fn ($x) => [$x->id, (int) $x->version, $x->status])->values()->all()]);
    exit;
}

// ── Faults ────────────────────────────────────────────────────────────────────────────
// ── Phase 6B: collection and service (definitions; run only with the user's approval) ──
function p6bLine(int $line): ?array
{
    $sup = staff('sim_supervisor');
    foreach (app(App\Services\Kitchen\Service\ServiceFeed::class)->collection(new App\Services\Kitchen\Service\ServiceAccess($sup), [], nowStr())['groups'] as $g) {
        foreach ($g['items'] as $i) {
            if ($i['line'] === $line) {
                return $i;
            }
        }
    }

    return null;
}
if ($cmd === 'p6bsetup') {   // N MINQTY [MODE]: N pending top-level items with at least MINQTY portions, made ready (whole order): [[line, version, fingerprint, qty], ...]
    // MODE full (default) | direct | takeaway: HOT items; the workflow is written on their work items before any service record, as the
    // station setting would have recorded it at creation (disposable synthetic data only). shared: lines prepared at HOT and BAR.
    [$n, $min, $mode] = [(int) $argv[2], (float) ($argv[3] ?? 1), (string) ($argv[4] ?? 'full')];
    if (! in_array($mode, ['full', 'direct', 'takeaway', 'shared'], true)) {
        refuse('p6bsetup: unknown mode');
    }
    $lines = App\Models\Kitchen\SourceLine::query()->whereNull('quinos_parent_line_id')->where('quantity_sent', '>=', $min)->pluck('id');
    $taken = DB::connection('mysql')->table('zz_kconc_picks')->pluck('work_item_id');
    $hasService = DB::connection('mysql')->table('kitchen_service_lines')->pluck('source_line_id');
    $bar = (int) App\Models\Kitchen\Station::query()->where('code', 'BAR')->value('id');
    $q = App\Models\Kitchen\WorkItem::query()->where('station_key', hot())->where('status', 'pending')->whereNull('cancel_notice')
        ->whereIn('source_line_id', $lines)->whereNotIn('id', $taken)->whereNotIn('source_line_id', $hasService);
    $mode === 'shared'
        ? $q->whereIn('source_line_id', App\Models\Kitchen\WorkItem::query()->where('station_key', $bar)->select('source_line_id'))
        : $q->whereNotIn('source_line_id', App\Models\Kitchen\WorkItem::query()->where('station_key', '<>', hot())->select('source_line_id'));
    $items = $q->orderByDesc('id')->limit($n * 6)->get();
    $usedOrders = [];   // one item per send: every round's items are on different orders and bills
    $cooks = [hot() => staff('sim_hot'), $bar => staff('sim_bar')];
    $prep = app(App\Services\Kitchen\Monitor\Preparation::class);
    $rows = [];
    foreach ($items as $w) {
        if (count($rows) >= $n) {
            break;
        }
        if (isset($usedOrders[$w->source_order_id])) {
            continue;
        }
        $usedOrders[$w->source_order_id] = true;
        $order = App\Models\Kitchen\WorkItem::query()->where('source_order_id', $w->source_order_id)->where('status', '<>', 'cancelled')->get();
        if ($order->contains(fn ($o) => ! isset($cooks[(int) $o->station_key]))) {
            continue;   // a station without a synthetic cook here
        }
        if (in_array($mode, ['direct', 'takeaway'], true)) {
            DB::connection('mysql')->table('kitchen_work_items')->where('source_line_id', $w->source_line_id)->update(['service_mode' => $mode, 'service_basis' => 'kconc_setup']);
        }
        foreach ($order as $o) {   // every item of the send ready, so the whole order is released
            DB::connection('mysql')->table('zz_kconc_picks')->insertOrIgnore(['work_item_id' => $o->id, 'version' => (int) $o->version, 'qty_started' => (float) $o->qty_started,
                'qty_ready' => (float) $o->qty_ready, 'picked_at' => nowStr(), 'workflow_mode' => $o->workflow_mode, 'workflow_mode_basis' => $o->workflow_mode_basis]);
            $cook = $cooks[(int) $o->station_key];
            foreach (['ack_start', 'ready'] as $a) {
                $prep->act($cook, new App\Services\Kitchen\Monitor\StationAccess($cook), $a, [['id' => $o->id, 'version' => (int) $o->refresh()->version]], null, 'kc6-prep-' . $a . '-' . $o->id, 'item', nowStr());
            }
        }
        $v = p6bLine((int) $w->source_line_id);
        if ($v !== null && (float) $v['service']['waiting'] >= $min && ($mode === 'shared' || $v['service']['mode'] === $mode)) {
            $rows[] = [(int) $w->source_line_id, (int) $v['service']['version'], (string) $v['service']['fingerprint'], (float) $v['service']['waiting']];
        }
    }
    out(['picked' => $rows]);
    exit;
}
if ($cmd === 'p6bview') {   // LINE -> the version and fingerprint the collection view shows now
    $v = p6bLine((int) $argv[2]);
    out(['line' => (int) $argv[2], 'version' => (int) ($v['service']['version'] ?? 0), 'fingerprint' => $v['service']['fingerprint'] ?? null, 'state' => $v['service']['state'] ?? null]);
    exit;
}
if ($cmd === 'p6bact') {   // USER ACTION LINE[,LINE..] VERSION|-[,..] FINGERPRINT|-[,..] QTY|-[,..] RID OPTIONS(json|-) START  (several lines = one bulk request)
    [, , $u, $action, $line, $version, $fp, $qty, $rid, $optJson, $start] = $argv;
    $staff = staff($u);
    $access = new App\Services\Kitchen\Service\ServiceAccess($staff);
    $svc = app(App\Services\Kitchen\Service\ServiceActions::class);
    $opt = $optJson === '-' ? [] : (array) json_decode($optJson, true);
    $ls = explode(',', $line);
    $pick = static fn (string $list, int $k) => explode(',', $list)[$k] ?? explode(',', $list)[0];
    $items = [];
    foreach ($ls as $k => $l) {
        [$v, $f, $x] = [$pick($version, $k), $pick($fp, $k), $pick($qty, $k)];
        $items[] = ['line' => (int) $l, 'version' => $v === '-' ? null : (int) $v, 'fingerprint' => $f === '-' ? null : $f, 'quantity' => $x === '-' ? null : (float) $x]
            + (isset($opt['dest'][$l]) ? ['destination_table' => (string) $opt['dest'][$l]] : []);
    }
    unset($opt['dest']);
    if (isset($opt['from_holder_user'])) {
        $opt['from_holder'] = staff((string) $opt['from_holder_user'])->id;
        unset($opt['from_holder_user']);
    }
    injectFailure();
    $sab = sabotage();
    waitUntil($start);
    timed(['user' => $u, 'action' => $action, 'rid' => $rid], function () use ($svc, $staff, $access, $action, $items, $opt, $rid) {
        $res = $svc->act($staff, $access, $action, $items, $opt, $rid, 'runner', nowStr());
        // Contention is never invisible: what earlier attempts failed on, and for busy why and after how long.
        $extra = array_filter(['retried' => $res['retried'] ?? null, 'busy_reason' => $res['result'] === 'busy' ? ($res['reason'] ?? null) : null,
            'attempts' => $res['attempts'] ?? null, 'waited_ms' => $res['waited_ms'] ?? null, 'reconciled' => $res['reconciled'] ?? null], fn ($v) => $v !== null);

        return array_map(fn ($r) => ['id' => $r['line'], 'result' => $r['result']] + array_intersect_key($r, array_flip(['cause', 'provisional', 'table_now'])) + $extra, $res['results']);
    });
    exit;
}
if ($cmd === 'p6boutcome') {   // LINES RID: read-only reconciliation of a request (was it saved?)
    $r = app(App\Services\Kitchen\Service\ServiceActions::class)->outcome(array_map('intval', explode(',', $argv[2])), (string) $argv[3]);
    out(['rid' => $argv[3], 'result' => $r['result'], 'lines' => array_column($r['results'], 'line')]);
    exit;
}
if ($cmd === 'p6bsession') {   // LINE_OK LINE_BUSY START: every path of a service action on ONE connection; the session lock wait before, during, after
    // The worker session starts with lock wait 7 s (as an operator's session might); every action must apply its own 2 s and
    // put the 7 back, on success, refusal, exception, busy and unknown outcome, and the next action on the same connection
    // must start from 7 again. The global value is only read, before and after.
    [, , $ok, $busyLine, $start] = $argv;
    $db = DB::connection((string) config('kitchen.app_connection'));
    $svc = app(App\Services\Kitchen\Service\ServiceActions::class);
    $staff = staff('sim_runner');
    $access = new App\Services\Kitchen\Service\ServiceAccess($staff);
    $mysql = ! $SELFTEST;
    $sess = fn () => $mysql ? (int) $db->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS w')->w : null;
    $glob = fn () => $mysql ? (int) $db->selectOne('SELECT @@GLOBAL.innodb_lock_wait_timeout AS w')->w : null;
    $cid = fn () => $mysql ? (int) $db->selectOne('SELECT CONNECTION_ID() AS c')->c : null;
    if ($mysql) {
        $db->statement('SET SESSION innodb_lock_wait_timeout = 7');
    }
    $sets = [];
    $inject = ['insert' => false, 'commit' => false];
    $db->beforeExecuting(function (string $sql) use (&$sets, &$inject) {
        if (preg_match('/^SET SESSION innodb_lock_wait_timeout = (\d+)$/', $sql, $m)) {
            $sets[] = (int) $m[1];
        }
        if ($inject['insert'] && preg_match('/^\s*insert\s+into\s+[`"]?kitchen_service_events/i', $sql)) {
            $inject['insert'] = false;
            throw new RuntimeException('injected failure before INSERT into kitchen_service_events');
        }
    });
    Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$inject) {
        if ($inject['commit']) {
            $inject['commit'] = false;
            throw dbError(2006, 'MySQL server has gone away (injected: committing)');
        }
    });
    $g0 = $glob();
    $c0 = $cid();
    waitUntil($start);
    $item = fn (int $line, ?string $fp = null) => [['line' => $line, 'version' => null, 'fingerprint' => $fp, 'quantity' => 1.0]];
    $paths = [
        'success' => fn () => $svc->act($staff, $access, 'collect', $item((int) $ok), [], 'kc6-S1-ok-' . $ok, 'runner', nowStr()),
        'refusal' => fn () => $svc->act($staff, $access, 'collect', $item((int) $ok, 'not-the-current-fp'), [], 'kc6-S1-stale-' . $ok, 'runner', nowStr()),
        'exception' => function () use ($svc, $staff, $access, $item, $ok, &$inject) {
            $inject['insert'] = true;

            return $svc->act($staff, $access, 'collect', $item((int) $ok), [], 'kc-fail-inj6s-' . $ok, 'runner', nowStr());
        },
        'busy' => fn () => $svc->act($staff, $access, 'collect', $item((int) $busyLine), [], 'kc6-S1-busy-' . $busyLine, 'runner', nowStr()),
        'unknown_outcome' => function () use ($svc, $staff, $access, $item, $ok, &$inject) {
            $inject['commit'] = true;

            return $svc->act($staff, $access, 'collect', $item((int) $ok), [], 'kc6-S1-unknown-' . $ok, 'runner', nowStr());
        },
        'reuse_after_all' => fn () => $svc->act($staff, $access, 'collect', $item((int) $ok), [], 'kc6-S1-reuse-' . $ok, 'runner', nowStr()),
    ];
    foreach ($paths as $path => $fn) {
        $sets = [];
        $before = $sess();
        $t = microtime(true);
        try {
            $r = $fn();
            $result = $r['result'] . (($r['reason'] ?? null) && $r['result'] === 'busy' ? ':' . $r['reason'] : '');
        } catch (Throwable $e) {
            $result = str_starts_with($e->getMessage(), 'injected failure') ? 'error:injected' : 'error:' . class_basename($e);
        }
        out(['path' => $path, 'result' => $result, 'ms' => round((microtime(true) - $t) * 1000, 1), 'session_before' => $before, 'session_after' => $sess(),
            'set_during' => $sets, 'same_connection' => $mysql ? $cid() === $c0 : null, 'open_transactions' => $db->transactionLevel(),
            'lag_ms' => $GLOBALS['kconc_lag'] ?? null]);
    }
    out(['path' => 'global', 'result' => 'checked', 'global_before' => $g0, 'global_after' => $glob(), 'same_connection' => $mysql ? $cid() === $c0 : null]);
    exit;
}
if ($cmd === 'p6bcapacity') {   // read-only: synthetic sends still usable by p6bsetup (every item pending, untouched, at HOT/BAR, no service record)
    $db = DB::connection('mysql');
    $hot = hot();
    $bar = (int) App\Models\Kitchen\Station::query()->where('code', 'BAR')->value('id');
    $picked = $db->table('zz_kconc_picks')->pluck('work_item_id')->flip();
    $served = $db->table('kitchen_service_lines')->pluck('source_line_id')->flip();
    $sent = App\Models\Kitchen\SourceLine::query()->whereNull('quinos_parent_line_id')->pluck('quantity_sent', 'id');
    $out = ['hot_min3' => 0, 'hot_min2' => 0, 'hot_min1' => 0, 'shared' => 0];
    foreach (App\Models\Kitchen\WorkItem::query()->get(['id', 'source_order_id', 'source_line_id', 'station_key', 'status', 'cancel_notice'])->groupBy('source_order_id') as $ws) {
        $live = $ws->where('status', '<>', 'cancelled');
        if ($live->contains(fn ($w) => $w->status !== 'pending' || $w->cancel_notice !== null || $picked->has($w->id) || $served->has($w->source_line_id)
            || ! in_array((int) $w->station_key, [$hot, $bar], true))) {
            continue;
        }
        $byLine = $live->groupBy('source_line_id');
        $shared = $byLine->filter(fn ($g, $l) => $sent->has($l) && $g->pluck('station_key')->map('intval')->sort()->values()->all() === collect([$hot, $bar])->sort()->values()->all());
        if ($shared->isNotEmpty()) {
            $out['shared']++;
            continue;
        }
        $max = $byLine->filter(fn ($g, $l) => $sent->has($l) && $g->count() === 1 && (int) $g->first()->station_key === $hot)->keys()->map(fn ($l) => (float) $sent[$l])->max();
        if ($max === null) {
            continue;
        }
        foreach ([3, 2, 1] as $m) {
            if ($max >= $m) {
                $out['hot_min' . $m]++;
            }
        }
    }
    out($out);
    exit;
}
if ($cmd === 'p6bvoid') {   // LINES QTY START: a Quinos cancellation of QTY portions of each line arrives (sales snapshot voids + one reconciler run), as one collector cycle records it
    [, , $lineList, $qty, $start] = $argv;
    $ids = array_map('intval', explode(',', $lineList));
    $links = App\Models\Kitchen\LineLink::query()->whereIn('source_line_id', $ids)->where('state', '!=', 'rejected')->where('link_kind', 'item')->pluck('sales_line_snapshot_id', 'source_line_id');
    if (count($links) !== count($ids)) {
        refuse('p6bvoid: a line has no sales-line link');
    }
    waitUntil($start);
    timed(['action' => 'source_void', 'id' => $lineList], function () use ($links, $qty) {
        DB::connection('mysql')->table('kitchen_sales_line_snapshots')->whereIn('id', $links->values())
            ->update(['void_quantity' => (float) $qty, 'void_reason' => 'Concurrency test: guest cancelled', 'source_void_at' => nowStr()]);
        $r = app(App\Services\Kitchen\Monitor\WorkItemReconciler::class)->run(nowStr());

        return [['result' => 'voided', 'reconciled' => $r['cancelled'] ?? null]];
    });
    exit;
}
if ($cmd === 'p6btransfer') {   // LINE TABLE START: the bill of the line moves to another table (a Quinos table transfer, as the collector records it)
    [, , $line, $table, $start] = $argv;
    $bill = (int) App\Models\Kitchen\SourceOrder::query()->whereKey(App\Models\Kitchen\SourceLine::query()->whereKey((int) $line)->value('source_order_id'))->value('quinos_sales_id_at_send');
    waitUntil($start);
    timed(['action' => 'table_transfer', 'id' => (int) $line], function () use ($bill, $table) {
        $n = DB::connection('mysql')->table('kitchen_bill_snapshots')->where('quinos_sales_id', $bill)->update(['table_name' => $table]);

        return [['result' => $n === 1 ? 'transferred' : 'no_bill']];
    });
    exit;
}
if ($cmd === 'p6bcollector') {   // fresh|stale START: the collector's last success now, or an hour ago (an outage), at the start instant
    [, , $state, $start] = $argv;
    waitUntil($start);
    timed(['action' => 'collector_' . $state], function () use ($state) {
        DB::connection('mysql')->table('kitchen_collector_state')->update(['last_success_at' => $state === 'stale' ? now()->subHour()->format('Y-m-d H:i:s') : nowStr()]);

        return [['result' => 'collector_' . $state]];
    });
    exit;
}
if ($cmd === 'p6bworkflow') {   // USER VALUE RID START: change HOT's service workflow (Monitor settings) while collection runs
    [, , $u, $value, $rid, $start] = $argv;
    $staff = staff($u);
    $settings = app(App\Services\Kitchen\Monitor\KitchenSettings::class);
    waitUntil($start);
    timed(['user' => $u, 'action' => 'service_workflow', 'rid' => $rid], function () use ($settings, $staff, $value, $rid) {
        $settings->set($staff, 'service.workflow', $value === '-' ? null : (int) $value, hot(), 'Concurrency test ' . $rid . ': workflow change during collection.', null);

        return [['result' => 'changed']];
    });
    exit;
}
if ($cmd === 'p6bmodes') {   // LINES -> the workflow fixed on each service line and the modes recorded on its work items
    foreach (array_map('intval', explode(',', $argv[2])) as $id) {
        out(['id' => $id, 'service_mode' => App\Models\Kitchen\ServiceLine::query()->where('source_line_id', $id)->value('service_mode'),
            'work_item_modes' => App\Models\Kitchen\WorkItem::query()->where('source_line_id', $id)->pluck('service_mode')->unique()->values()->all()]);
    }
    exit;
}
if ($cmd === 'p6bevents') {   // LINE -> events (event, quantity, evidence, table) in order
    $l = App\Models\Kitchen\ServiceLine::query()->where('source_line_id', (int) $argv[2])->first();
    out(['id' => (int) $argv[2], 'events' => $l ? App\Models\Kitchen\ServiceEvent::query()->where('service_line_id', $l->id)->orderBy('id')->get()
        ->map(fn ($e) => [$e->event, $e->quantity === null ? null : (float) $e->quantity, $e->details['evidence'] ?? null, $e->table_at_action])->all() : []]);
    exit;
}
if ($cmd === 'fcauditdrop') {   // SELF-TEST ONLY: delete the audit entry of one request, so the fail-closed check proves the audit counter sees it
    if (! $SELFTEST) {
        refuse('fcauditdrop runs only on the self-test copy');
    }
    $n = DB::connection('mysql')->table('staff_audit_logs')->where('action', 'like', 'kitchen_service.%')->where('description', 'like', '%request ' . $argv[2] . ')%')->delete();
    out(['deleted' => $n]);
    exit;
}
if ($cmd === 'p6bwi') {   // LINE -> its HOT work item id (for the lock holder)
    out(['line' => (int) $argv[2], 'id' => (int) App\Models\Kitchen\WorkItem::query()->where('source_line_id', (int) $argv[2])->where('station_key', hot())->value('id')]);
    exit;
}
if ($cmd === 'p6bsl') {   // LINE -> its service line id (for the lock holder)
    out(['id' => (int) App\Models\Kitchen\ServiceLine::query()->where('source_line_id', (int) $argv[2])->value('id')]);
    exit;
}
if ($cmd === 'p6bstate') {   // LINES -> counters, version, events and holdings
    foreach (array_map('intval', explode(',', $argv[2])) as $id) {
        $l = App\Models\Kitchen\ServiceLine::query()->where('source_line_id', $id)->first();
        $h = $l ? (App\Services\Kitchen\Service\ServiceLedger::holdings([$l->id])[$l->id] ?? []) : [];
        out(['id' => $id, 'exists' => $l !== null, 'version' => (int) ($l?->version ?? 0), 'collected' => (float) ($l?->qty_collected ?? 0), 'served' => (float) ($l?->qty_served ?? 0),
            'returned' => (float) ($l?->qty_returned ?? 0), 'events' => $l ? App\Models\Kitchen\ServiceEvent::query()->where('service_line_id', $l->id)->count() : 0,
            'holdings' => array_combine(array_map(fn ($sid) => (string) App\Models\StaffUser::query()->whereKey($sid)->value('username'), array_keys($h)), array_values($h)) ?: []]);
    }
    exit;
}

if ($cmd === 'hold') {   // TABLE ID SECONDS: hold a row lock, then roll back (nothing changes)
    [, , $table, $id, $secs] = $argv;
    if (! in_array($table, ['kitchen_work_items', 'kitchen_recovery_attempts', 'kitchen_service_lines'], true)) {
        refuse('hold: unknown table');
    }
    $db = DB::connection('mysql');
    if ($SELFTEST) {   // SQLite has no row locks: nothing to hold
        out(['held' => $table, 'id' => (int) $id, 'seconds' => 0, 'selftest' => true]);
        out(['released' => $table, 'id' => (int) $id]);
        exit;
    }
    $db->beginTransaction();
    $db->table($table)->where('id', (int) $id)->lockForUpdate()->first();
    out(['held' => $table, 'id' => (int) $id, 'seconds' => (int) $secs]);
    usleep((int) ((float) $secs * 1e6));
    $db->rollBack();
    out(['released' => $table, 'id' => (int) $id]);
    exit;
}

// ── Named settings lock (final Phase 5A verification) ────────────────────────────────
function stationIdFor(string $code): ?int
{
    if ($code === '-') {
        return null;
    }
    $id = App\Models\Kitchen\Station::query()->where('code', $code)->value('id');

    return $id === null ? refuse('unknown station') : (int) $id;
}
function settingsLockName(): string
{
    return App\Services\Kitchen\Monitor\SettingsWriteLock::name((string) DB::connection('mysql')->getDatabaseName());
}
/** MariaDB only: does this session still hold the settings lock after the change, and is it still the same session? */
function lockState($db, ?int $conn0): array
{
    if ($GLOBALS['SELFTEST']) {
        return [];
    }
    $r = $db->selectOne('SELECT COALESCE(IS_USED_LOCK(?) = CONNECTION_ID(), 0) AS mine, CONNECTION_ID() AS c', [settingsLockName()]);

    return ['holds_lock_after' => (string) $r->mine === '1', 'same_connection' => (int) $r->c === $conn0];
}
function settingValue(string $key, ?int $sid): array
{
    $q = App\Models\Kitchen\KitchenSetting::query()->where(['scope' => $sid === null ? 'system' : 'station', 'scope_id' => $sid ?? 0, 'key' => $key]);

    return ['value' => app(App\Services\Kitchen\Monitor\KitchenSettings::class)->describe($key, $sid)['value'], 'row' => $q->exists(),
        'changes' => App\Models\Kitchen\KitchenSettingChange::query()->where(['scope' => $sid === null ? 'system' : 'station', 'scope_id' => $sid ?? 0, 'key' => $key])->count()];
}
if (($w = getenv('KCONC_SETTINGS_LOCK_SECONDS')) !== false && $w !== '') {   // harness only: a shorter bounded wait for the contention rounds
    config(['kitchen.monitor.settings_lock_seconds' => (int) $w]);
}
if ($cmd === 'nlsetting') {   // USER STATION|- KEY VALUE|- EXPECTED|- RID START: one settings change, as Monitor Settings makes it
    [, , $u, $code, $key, $value, $expected, $rid, $start] = $argv;
    $staff = staff($u);
    $sid = stationIdFor($code);
    $settings = app(App\Services\Kitchen\Monitor\KitchenSettings::class);
    $can = (new App\Services\Kitchen\Monitor\StationAccess($staff))->canConfigure();
    $db = DB::connection('mysql');
    $conn0 = $SELFTEST ? null : (int) $db->selectOne('SELECT CONNECTION_ID() AS c')->c;
    sabotage();
    waitUntil($start);
    timed(['user' => $u, 'action' => 'setting', 'rid' => $rid, 'station' => $code, 'key' => $key], function () use ($can, $settings, $staff, $sid, $key, $value, $expected, $rid, $db, $conn0) {
        if (! $can) {
            return [['result' => 'refused:not_permitted']];
        }
        try {
            $settings->set($staff, $key, $value === '-' ? null : (int) $value, $sid, 'Concurrency test ' . $rid . ': named settings lock.', $expected === '-' ? null : (int) $expected);
            $res = 'changed';
        } catch (App\Services\Kitchen\Monitor\SettingBusy) {
            $res = 'refused:busy';
        } catch (App\Services\Kitchen\Monitor\StaleSetting) {
            $res = 'refused:stale';
        } catch (InvalidArgumentException) {
            $res = 'refused:invalid';
        }

        return [['result' => $res] + lockState($db, $conn0)];
    });
    exit;
}
if ($cmd === 'nlsettingstate') {   // KEY STATION|-
    out(settingValue($argv[2], stationIdFor($argv[3])));
    exit;
}
if ($cmd === 'nlhold') {   // SECONDS [NAMESPACE_DB]: hold the settings lock of this database (or of another database name), then release it
    $ns = $argv[3] ?? KCONC_DB;
    if ($SELFTEST) {
        out(['held' => 'settings_lock', 'seconds' => 0, 'selftest' => true]);
        exit;
    }
    $db = DB::connection('mysql');
    $name = App\Services\Kitchen\Monitor\SettingsWriteLock::name($ns);
    if ((string) $db->selectOne('SELECT GET_LOCK(?, 0) AS g', [$name])->g !== '1') {
        refuse('nlhold: the lock is not free');
    }
    out(['held' => 'settings_lock', 'namespace' => $ns === KCONC_DB ? 'disposable' : 'other', 'same_name_as_application' => $name === settingsLockName(), 'seconds' => (int) $argv[2]]);
    usleep((int) ((float) $argv[2] * 1e6));
    $db->selectOne('SELECT RELEASE_LOCK(?) AS r', [$name]);
    out(['released' => 'settings_lock']);
    exit;
}
if ($cmd === 'nlsequence') {   // one process, one connection: every path of a settings change, and the lock state after each
    if ($SELFTEST) {
        refuse('nlsequence needs MariaDB (named locks)');
    }
    config(['database.connections.kconc_b' => config('database.connections.mysql')]);
    $GLOBALS['kconc_allowed']['kconc_b'] = 'rw';
    $db = DB::connection('mysql');
    $other = DB::connection('kconc_b');
    $name = settingsLockName();
    $conn0 = (int) $db->selectOne('SELECT CONNECTION_ID() AS c')->c;
    $settings = app(App\Services\Kitchen\Monitor\KitchenSettings::class);
    $boss = staff('sim_supervisor');
    $bar = stationIdFor('BAR');
    $sys = 'monitor.cause_window_minutes';
    $obs = [];
    // Observe the real statements: GET_LOCK and RELEASE_LOCK outside any transaction, the lock held by this session while writing.
    $db->beforeExecuting(function (string $sql) use (&$obs, $db, $other, $name, $conn0) {
        if (str_contains($sql, 'GET_LOCK(')) {
            $obs['get_lock_level'][] = $db->transactionLevel();
        } elseif (str_contains($sql, 'RELEASE_LOCK(')) {
            $obs['release_level'][] = $db->transactionLevel();
        } elseif (preg_match('/^\s*insert\s+into\s+[`"]?kitchen_setting_changes/i', $sql)) {
            $obs['holder_during_write'][] = (int) $other->selectOne('SELECT IS_USED_LOCK(?) AS h', [$name])->h === $conn0;
        }
    });
    $step = function (string $label, callable $fn, string $key, ?int $sid) use ($db, $other, $name, $conn0, &$obs) {
        $before = settingValue($key, $sid);
        $obs = [];
        $t = microtime(true);
        try {
            $fn();
            $res = 'changed';
        } catch (App\Services\Kitchen\Monitor\SettingBusy) {
            $res = 'refused:busy';
        } catch (App\Services\Kitchen\Monitor\StaleSetting) {
            $res = 'refused:stale';
        } catch (InvalidArgumentException) {
            $res = 'refused:invalid';
        } catch (LogicException) {
            $res = 'refused:inside_transaction';
        } catch (RuntimeException $e) {
            $res = str_starts_with($e->getMessage(), 'injected failure') ? 'error:injected' : 'error:' . class_basename($e);
        } catch (Throwable $e) {
            $res = 'error:' . class_basename($e);
        }
        $ms = round((microtime(true) - $t) * 1000, 1);
        $after = settingValue($key, $sid);
        out(['step' => $label, 'result' => $res, 'ms' => $ms, 'value_before' => $before['value'], 'value_after' => $after['value'], 'row_after' => $after['row'],
            'changes_added' => $after['changes'] - $before['changes'], 'transaction_level_after' => $db->transactionLevel(),
            'lock_free_main' => (string) $db->selectOne('SELECT IS_USED_LOCK(?) IS NULL AS f', [$name])->f === '1',
            'lock_free_other' => (string) $other->selectOne('SELECT IS_FREE_LOCK(?) AS f', [$name])->f === '1',
            'same_connection' => (int) $db->selectOne('SELECT CONNECTION_ID() AS c')->c === $conn0,
            'get_lock_levels' => $obs['get_lock_level'] ?? [], 'release_levels' => $obs['release_level'] ?? [], 'held_by_this_session_while_writing' => $obs['holder_during_write'] ?? []]);
    };
    $set = fn (string $key, ?int $v, ?int $sid, ?int $exp) => $settings->set($boss, $key, $v, $sid, 'Concurrency test nl-s1: named settings lock.', $exp);
    $cur = settingValue($sys, null)['value'];
    $step('success', fn () => $set($sys, $cur + 1, null, $cur), $sys, null);
    $step('early return: same value', fn () => $set($sys, $cur + 1, null, $cur + 1), $sys, null);
    $step('early return: reset without a row', fn () => $set('monitor.prep_warning_seconds', null, $bar, null), 'monitor.prep_warning_seconds', $bar);
    $step('stale refusal', fn () => $set($sys, $cur + 2, null, 999), $sys, null);
    $step('validation rollback', fn () => $set('monitor.ack_warning_seconds', 3000, $bar, null), 'monitor.ack_warning_seconds', $bar);
    App\Models\Kitchen\KitchenSettingChange::creating(static fn () => throw new RuntimeException('injected failure before the change record'));
    $step('exception rollback', fn () => $set($sys, $cur + 3, null, $cur + 1), $sys, null);
    App\Models\Kitchen\KitchenSettingChange::flushEventListeners();
    $step('called inside a transaction', function () use ($db, $set, $sys, $cur) {
        $db->beginTransaction();
        try {
            $set($sys, $cur + 4, null, $cur + 1);
        } finally {
            $db->rollBack();
        }
    }, $sys, null);
    config(['kitchen.monitor.settings_lock_seconds' => 1]);
    $step('lock held by another session', function () use ($other, $name, $set, $sys, $cur) {
        if ((string) $other->selectOne('SELECT GET_LOCK(?, 0) AS g', [$name])->g !== '1') {
            throw new Exception('the other session could not take the lock');
        }
        try {
            $set($sys, $cur + 5, null, $cur + 1);
        } finally {
            $other->selectOne('SELECT RELEASE_LOCK(?) AS r', [$name]);
        }
    }, $sys, null);
    config(['kitchen.monitor.settings_lock_seconds' => 10]);
    $step('connection reused after contention', fn () => $set($sys, $cur + 6, null, $cur + 1), $sys, null);
    $step('restore the default', fn () => $set($sys, null, null, $cur + 6), $sys, null);
    $g = (string) $other->selectOne('SELECT GET_LOCK(?, 0) AS g', [$name])->g === '1';
    $other->selectOne('SELECT RELEASE_LOCK(?) AS r', [$name]);
    out(['step' => 'free for another session at the end', 'result' => $g ? 'acquired' : 'not_free', 'lock_name_scoped' => str_ends_with($name, ':' . KCONC_DB)
        && $name !== App\Services\Kitchen\Monitor\SettingsWriteLock::name('db_gfs_dashboard')]);
    exit;
}

// ── Audit: invariants over the whole disposable database ─────────────────────────────
if ($cmd === 'p6bauditdiag') {   // read-only: request ids whose applications (actor, time) and audit entries differ
    $db = DB::connection('mysql');
    $apps = $db->table('kitchen_service_events')->distinct()->get(['request_id', 'actor_staff_id', 'created_at'])->countBy('request_id');
    $out = [];
    foreach ($apps as $rid => $n) {
        $m = $db->table('staff_audit_logs')->where('action', 'like', 'kitchen_service.%')->where('action', '!=', 'kitchen_service.direct_override')
            ->where('description', 'like', '%request ' . $rid . ')%')->count();
        if ($m !== (int) $n) {
            $out[] = ['rid' => $rid, 'applications' => (int) $n, 'audits' => $m];
        }
    }
    out(['mismatched' => $out]);
    exit;
}
// Phase 6C.2G: work-item builder lock rounds (same guards; defines wbAudit() for the audit below).
require __DIR__ . '/kconc-wb.php';

if ($cmd === 'audit') {
    $db = DB::connection('mysql');
    $active = "('requested','under_review','authorised','document_generated')";
    $a = [];
    $a['recovery_cases_duplicated'] = count($db->select('SELECT source_order_id, station_key FROM kitchen_recovery_cases GROUP BY source_order_id, station_key HAVING COUNT(*) > 1'));
    $a['attempt_request_ids_duplicated'] = count($db->select('SELECT request_id FROM kitchen_recovery_attempts GROUP BY request_id HAVING COUNT(*) > 1'));
    $a['work_items_in_two_active_attempts'] = count($db->select("SELECT l.work_item_id FROM kitchen_recovery_attempt_lines l JOIN kitchen_recovery_attempts x ON x.id = l.attempt_id
        WHERE x.status IN {$active} GROUP BY l.work_item_id HAVING COUNT(*) > 1"));
    $a['work_items_in_two_delivered_attempts_without_repeat'] = count($db->select("SELECT l.work_item_id FROM kitchen_recovery_attempt_lines l JOIN kitchen_recovery_attempts x ON x.id = l.attempt_id
        WHERE x.authorised_at IS NOT NULL AND x.status <> 'superseded' AND x.is_repeat = 0 GROUP BY l.work_item_id HAVING COUNT(*) > 1"));
    $a['recovery_events_duplicated'] = count($db->select('SELECT attempt_id, request_id FROM kitchen_recovery_events WHERE request_id IS NOT NULL AND attempt_id IS NOT NULL GROUP BY attempt_id, request_id HAVING COUNT(*) > 1'));
    // Every committed change writes exactly one attempt event and moves the version by one.
    $a['attempt_version_mismatch'] = count($db->select('SELECT x.id FROM kitchen_recovery_attempts x LEFT JOIN kitchen_recovery_events e ON e.attempt_id = x.id
        GROUP BY x.id, x.version HAVING x.version <> COUNT(e.id)'));
    $a['case_attempt_count_mismatch'] = count($db->select('SELECT c.id FROM kitchen_recovery_cases c LEFT JOIN kitchen_recovery_attempts x ON x.case_id = c.id
        GROUP BY c.id, c.attempt_count HAVING c.attempt_count <> COUNT(x.id)'));
    $a['attempts_without_lines'] = count($db->select('SELECT x.id FROM kitchen_recovery_attempts x WHERE NOT EXISTS (SELECT 1 FROM kitchen_recovery_attempt_lines l WHERE l.attempt_id = x.id)'));
    $a['cases_without_attempts'] = count($db->select('SELECT c.id FROM kitchen_recovery_cases c WHERE NOT EXISTS (SELECT 1 FROM kitchen_recovery_attempts x WHERE x.case_id = c.id)'));
    $a['work_item_events_duplicated'] = count($db->select('SELECT work_item_id, request_id FROM kitchen_work_item_events WHERE request_id IS NOT NULL GROUP BY work_item_id, request_id HAVING COUNT(*) > 1'));
    // Phase 6B: service ledger. One event per (line, request id); counters equal the events' sums; never more collected than sent, served than collected.
    $svcReady = $db->getSchemaBuilder()->hasTable('kitchen_service_events');
    $a['service_events_duplicated'] = $svcReady ? count($db->select('SELECT service_line_id, request_id FROM kitchen_service_events GROUP BY service_line_id, request_id HAVING COUNT(*) > 1')) : 0;
    $a['service_version_mismatch'] = $svcReady ? count($db->select('SELECT l.id FROM kitchen_service_lines l LEFT JOIN kitchen_service_events e ON e.service_line_id = l.id
        GROUP BY l.id, l.version HAVING l.version <> COUNT(e.id)')) : 0;
    $mismatch = 0;
    $over = 0;
    if ($svcReady) {
        foreach ($db->table('kitchen_service_lines')->get() as $l) {
            $ev = $db->table('kitchen_service_events')->where('service_line_id', $l->id)->get();
            $sum = fn (string $e) => $ev->where('event', $e)->sum(fn ($x) => (float) $x->quantity);
            $corrected = $ev->where('event', 'corrected')->isNotEmpty();
            if (! $corrected && (abs((float) $l->qty_collected - $sum('collected')) > 0.0005 || abs((float) $l->qty_served - $sum('served') - $sum('handed_over')) > 0.0005
                || abs((float) $l->qty_returned - $sum('returned')) > 0.0005 || abs((float) $l->qty_direct - $sum('served_direct')) > 0.0005)) {
                $mismatch++;
            }
            $sent = (float) $db->table('kitchen_source_lines')->where('id', $l->source_line_id)->value('quantity_sent');
            if ((float) $l->qty_collected - (float) $l->qty_released > $sent + 0.0005 || (float) $l->qty_served + (float) $l->qty_returned > (float) $l->qty_collected + 0.0005
                || min((float) $l->qty_collected, (float) $l->qty_served, (float) $l->qty_returned, (float) $l->qty_direct) < 0) {
                $over++;
            }
        }
    }
    $a['service_counter_mismatch'] = $mismatch;
    $a['service_over_collected_or_served'] = $over;
    // Phase 6B acceptance: no partial state, no negative remaining quantity, one audit entry per applied request, workflows fixed as recorded.
    $a['service_lines_without_events'] = $svcReady ? count($db->select('SELECT l.id FROM kitchen_service_lines l WHERE NOT EXISTS (SELECT 1 FROM kitchen_service_events e WHERE e.service_line_id = l.id)')) : 0;
    $a['service_negative_remaining'] = $svcReady ? (int) $db->table('kitchen_service_lines')->where(fn ($q) => $q->whereRaw('qty_collected - qty_served - qty_returned < -0.0005')
        ->orWhereRaw('qty_returned - qty_released - qty_withdrawn < -0.0005'))->count() : 0;
    // One audit entry per applied request. A request is identified by its id, actor and time (the harness reuses a few ids,
    // such as kc6-F1-retry, across runs on the same database), and its audit entry names the request id.
    $auditMismatch = 0;
    if ($svcReady) {
        $apps = $db->table('kitchen_service_events')->distinct()->get(['request_id', 'actor_staff_id', 'created_at'])->countBy('request_id');
        foreach ($apps as $rid => $n) {
            $m = $db->table('staff_audit_logs')->where('action', 'like', 'kitchen_service.%')->where('action', '!=', 'kitchen_service.direct_override')
                ->where('description', 'like', '%request ' . $rid . ')%')->count();
            $auditMismatch += abs($m - (int) $n);
        }
        $auditMismatch += max(0, $db->table('staff_audit_logs')->where('action', 'like', 'kitchen_service.%')->where('action', '!=', 'kitchen_service.direct_override')->count()
            - (int) $apps->sum());   // an audit entry without any event
    }
    $a['service_audit_mismatch'] = $auditMismatch;
    // The workflow is fixed when the service line is created: every event must carry the line's mode and workflow version.
    $conflicts = $svcReady ? count($db->select('SELECT DISTINCT l.id FROM kitchen_service_lines l JOIN kitchen_service_events e ON e.service_line_id = l.id
        WHERE (e.service_mode IS NOT NULL AND e.service_mode <> l.service_mode) OR (e.workflow_version IS NOT NULL AND e.workflow_version <> l.workflow_version)')) : 0;
    $a['service_mode_conflicts'] = $conflicts;
    // Lost updates: for each picked item, the version moved once per event and the quantities equal the events' sums.
    $lost = [];
    foreach ($db->table('zz_kconc_picks')->get() as $p) {
        $w = $db->table('kitchen_work_items')->where('id', $p->work_item_id)->first();
        $ev = $db->table('kitchen_work_item_events')->where('work_item_id', $p->work_item_id)->where('actor_type', 'staff')->where('created_at', '>=', $p->picked_at)->get();
        // The source reconciler (a Quinos cancellation in P6B R8) also moves the version: once per reconcile transaction, whose events share one timestamp.
        $system = $db->table('kitchen_work_item_events')->where('work_item_id', $p->work_item_id)->where('actor_type', 'system')->where('created_at', '>=', $p->picked_at)->distinct()->count('created_at');
        $started = (float) $p->qty_started + $ev->whereIn('event', ['preparation_started', 'acknowledged_and_started'])->sum(fn ($e) => (float) $e->quantity);
        $ready = (float) $p->qty_ready + $ev->whereIn('event', ['ready', 'partially_ready'])->sum(fn ($e) => (float) $e->quantity);
        if ((int) $w->version !== (int) $p->version + $ev->count() + $system || abs((float) $w->qty_started - $started) > 0.0001 || abs((float) $w->qty_ready - $ready) > 0.0001) {
            $lost[] = ['id' => $w->id, 'version' => (int) $w->version, 'expected_version' => (int) $p->version + $ev->count() + $system, 'system_changes' => $system,
                'started' => (float) $w->qty_started, 'events_started' => $started, 'ready' => (float) $w->qty_ready, 'events_ready' => $ready];
        }
    }
    $a['work_items_checked'] = $db->table('zz_kconc_picks')->count();
    $a['work_item_lost_updates'] = $lost;
    // kc-fail-lt6-1: the first P6B rerun's lock-timeout call, held too briefly, which then applied once, legitimately (run-retest-p6b.txt,
    // phase6b-implementation.md section 20). It is not a failed transaction, so it is not counted here.
    $applied = 'kc-fail-lt6-1';
    foreach (['injected' => 'kc-fail-inj', 'lock_timeout' => 'kc-fail-lt'] as $k => $prefix) {   // failed transactions leave nothing behind
        $a["rows_left_by_{$k}_failures"] = $db->table('staff_audit_logs')->where('description', 'like', "%{$prefix}%")->where('description', 'not like', "%request {$applied})%")->count()
            + $db->table('kitchen_recovery_events')->where('request_id', 'like', "{$prefix}%")->count()
            + $db->table('kitchen_recovery_attempts')->where('request_id', 'like', "{$prefix}%")->count()
            + $db->table('kitchen_work_item_events')->where('request_id', 'like', "{$prefix}%")->count()
            + ($db->getSchemaBuilder()->hasTable('kitchen_service_events') ? $db->table('kitchen_service_events')->where('request_id', 'like', "{$prefix}%")->where('request_id', '!=', $applied)->count() : 0);
    }
    // Phase 5A refinements.
    $a['self_authorised_attempts'] = (int) $db->table('kitchen_recovery_attempts')->whereNotNull('authorised_by')->whereColumn('authorised_by', 'requested_by')->count();
    $a['override_events_duplicated'] = count($db->select("SELECT attempt_id FROM kitchen_recovery_events WHERE event = 'cooldown_overridden' GROUP BY attempt_id HAVING COUNT(*) > 1"));
    $a['override_events_without_audit'] = max(0, $db->table('kitchen_recovery_events')->where('event', 'cooldown_overridden')->count()
        - $db->table('staff_audit_logs')->where('action', 'kitchen_recovery.cooldown_override')->count());
    $a['override_audit_without_event'] = max(0, $db->table('staff_audit_logs')->where('action', 'kitchen_recovery.cooldown_override')->count()
        - $db->table('kitchen_recovery_events')->where('event', 'cooldown_overridden')->count());
    // Every copy requested within the cooldown of an earlier copy of one of its lines carries an override event.
    $cooldown = (int) config('kitchen.recovery.cooldown_seconds');
    $inside = 0;
    $xs = $db->table('kitchen_recovery_attempts')->orderBy('id')->get(['id', 'case_id', 'requested_at', 'authorised_at', 'handed_off_at', 'status']);
    $lines = $db->table('kitchen_recovery_attempt_lines')->get(['attempt_id', 'work_item_id'])->groupBy('attempt_id');
    $overridden = $db->table('kitchen_recovery_events')->where('event', 'cooldown_overridden')->pluck('attempt_id')->flip();
    foreach ($xs as $x) {
        $mine = collect($lines->get($x->id))->pluck('work_item_id');
        $last = $xs->filter(fn ($y) => (int) $y->id < (int) $x->id && (int) $y->case_id === (int) $x->case_id && $y->authorised_at !== null && $y->status !== 'superseded'
            && collect($lines->get($y->id))->pluck('work_item_id')->intersect($mine)->isNotEmpty())
            ->map(fn ($y) => $y->handed_off_at ?? $y->authorised_at)->filter(fn ($t) => $t <= $x->requested_at)->max();
        if ($last !== null && strtotime($x->requested_at) - strtotime($last) < $cooldown && ! $overridden->has($x->id)) {
            $inside++;
        }
    }
    $a['copies_inside_cooldown_without_override'] = $inside;
    $a['picked_items_mode_changed'] = $db->table('zz_kconc_picks as p')->join('kitchen_work_items as w', 'w.id', '=', 'p.work_item_id')
        ->where(fn ($q) => $q->whereColumn('w.workflow_mode', '!=', 'p.workflow_mode')->orWhereColumn('w.workflow_mode_basis', '!=', 'p.workflow_mode_basis')
            ->orWhere(fn ($q) => $q->whereNull('w.workflow_mode')->whereNotNull('p.workflow_mode')))->count();
    $a += wbAudit($db);   // Phase 6C.2G: builder counters
    out($a);
    exit;
}

if ($cmd === 'drop-check') {   // what the owner would drop by hand afterwards; this harness never drops anything
    $n = $SELFTEST ? null : (int) DB::connection('mysql')->selectOne('SELECT COUNT(*) AS n FROM information_schema.tables WHERE table_schema = ?', [KCONC_DB])->n;
    out(['database' => KCONC_DB, 'tables' => $n, 'note' => 'kept: drop it by hand after review']);
    exit;
}
refuse("unknown command [{$cmd}]");
