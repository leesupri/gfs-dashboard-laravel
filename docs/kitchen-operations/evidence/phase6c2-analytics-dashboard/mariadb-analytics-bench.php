<?php
// Phase 6C.2 acceptance (refinement 9): the analytics benchmark on an ISOLATED MariaDB database with synthetic data,
// with and without each proposed kitchen_work_items index (2026_12_31_000002). Development only. See
// phase6c2-implementation.md §15.9 for the preparation requirements and the approval this needs.
//
//   php mariadb-analytics-bench.php preflight     safety checks only; reads nothing but the target's own catalogue
//   php mariadb-analytics-bench.php load          kitchen migrations (all but 000002) + synthetic rows from the source copy
//   php mariadb-analytics-bench.php measure       every index configuration x 1/7/14/30/31 days; results JSONL
//   php mariadb-analytics-bench.php report        summary table (markdown) from the JSONL
//
// Target, from the PROCESS environment only (never .env, never printed):
//   KBENCH_DRIVER=mariadb  KBENCH_HOST  KBENCH_PORT  KBENCH_DATABASE  KBENCH_USERNAME  KBENCH_PASSWORD
//   KBENCH_DRIVER=sqlite   KBENCH_SQLITE=<new file>      (harness self-test only, not the MariaDB evidence)
// Source (read only, opened with mode=ro): KBENCH_SOURCE=<bench-400d.sqlite>. KBENCH_DAYS=<n> loads only the last n days.
// Output: KBENCH_OUT=<results.jsonl>. KBENCH_REPEAT (default 7).
//
// Refuses: APP_ENV other than local; a MariaDB database not named exactly gfs_kitchen_analytics_bench; the application
// database, gfs_kitchen_conc_disposable or the Quinos database by name; a forbidden host; the application or Quinos account;
// a target holding any table other than kitchen_*, migrations and bench_*. Never opens the Quinos connection (it is
// pointed at a file that does not exist) and never writes to the source.

chdir('F:/aab/app/gfs-dashboard-laravel');
ini_set('memory_limit', '1024M');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

const EXPECTED_DATABASE = 'gfs_kitchen_analytics_bench';
const FORBIDDEN_DATABASES = ['db_gfs_dashboard', 'gfs_kitchen_conc_disposable', 'db_gundaling'];
const INDEXES = ['acknowledged_at' => 'kitchen_work_items_acknowledged_at_index', 'prep_started_at' => 'kitchen_work_items_prep_started_at_index',
    'first_ready_at' => 'kitchen_work_items_first_ready_at_index', 'ready_at' => 'kitchen_work_items_ready_at_index'];
const WINDOWS = [1, 7, 14, 30, 31];

function refuse(string $why): never
{
    fwrite(STDERR, "Refused: $why Nothing was written.\n");
    exit(2);
}

function kenv(string $k, ?string $default = null): ?string
{
    $v = getenv($k);

    return $v === false || $v === '' ? $default : $v;
}

$action = $argv[1] ?? 'preflight';
$driver = kenv('KBENCH_DRIVER', 'mariadb');
if (app()->environment() !== 'local') {
    refuse('APP_ENV is not local.');
}
$appDb = config('database.connections.mysql');
$quinos = config('database.connections.reports_mysql');
$mem = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
if ($driver === 'mariadb') {
    $target = ['driver' => 'mariadb', 'host' => kenv('KBENCH_HOST', '127.0.0.1'), 'port' => kenv('KBENCH_PORT', '3306'), 'database' => kenv('KBENCH_DATABASE'),
        'username' => kenv('KBENCH_USERNAME'), 'password' => kenv('KBENCH_PASSWORD', ''), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '',
        'strict' => true, 'engine' => 'InnoDB'];
    if ($target['database'] !== EXPECTED_DATABASE) {
        refuse('KBENCH_DATABASE must be exactly ' . EXPECTED_DATABASE . '.');
    }
    foreach ([...FORBIDDEN_DATABASES, (string) ($appDb['database'] ?? ''), (string) ($quinos['database'] ?? '')] as $f) {
        if ($f !== '' && strcasecmp($f, $target['database']) === 0) {
            refuse('the target is a protected database.');
        }
    }
    if (in_array(strtolower((string) $target['host']), array_map('strtolower', (array) config('kitchen.migrations.forbidden_hosts', [])), true)) {
        refuse('the host is a forbidden application-database host.');
    }
    if ($target['username'] === null || in_array($target['username'], [$appDb['username'] ?? "\0", $quinos['username'] ?? "\0"], true)) {
        refuse('use the restricted benchmark account (not the application or Quinos account).');
    }
} elseif ($driver === 'sqlite') {
    $file = kenv('KBENCH_SQLITE') ?? refuse('KBENCH_SQLITE is required for the self-test.');
    if (str_contains(str_replace('\\', '/', $file), 'kitchen-simulation') || str_contains($file, 'bench-400d')) {
        refuse('the self-test file must be a new scratch file.');
    }
    if ($action === 'load' && ! is_file($file)) {
        touch($file);
    }
    $target = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false];
} else {
    refuse('KBENCH_DRIVER must be mariadb or sqlite.');
}
// The application connection is in memory (the benchmark's staff account only); Quinos points at a file that does not exist.
config(['database.connections.kbench' => $target, 'database.connections.mysql' => $mem,
    'database.connections.reports_mysql' => ['driver' => 'sqlite', 'database' => storage_path('app/blocked-quinos-never-created.sqlite'), 'prefix' => ''],
    // Migrations run with the benchmark connection as default (KitchenMigrationGuard); the dashboard with the staff account's.
    'database.default' => $action === 'load' ? 'kbench' : 'mysql', 'kitchen.app_connection' => 'kbench', 'session.driver' => 'array', 'cache.default' => 'array', 'logging.default' => 'null']);
foreach (['mysql', 'reports_mysql', 'kbench'] as $c) {
    DB::purge($c);
}
$db = DB::connection('kbench');
$GLOBALS['captured'] = [];
$GLOBALS['capture'] = false;
DB::connection('kbench')->disableQueryLog();
DB::listen(function ($q) {
    if ($q->connectionName === 'reports_mysql') {
        refuse('a query reached the Quinos connection.');
    }
    if ($q->connectionName === 'kbench' && $GLOBALS['capture']) {   // the dashboard runs only, never the load
        $GLOBALS['captured'][] = [$q->sql, $q->bindings, $q->time];
    }
});

// ── Preflight: the target's own catalogue only ───────────────────────────────────────────────
$tables = $driver === 'mariadb'
    ? array_map(fn ($r) => $r->t, $db->select('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()'))
    : array_map(fn ($r) => $r->name, $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"));
if ($driver === 'mariadb' && $db->selectOne('SELECT DATABASE() AS d')->d !== EXPECTED_DATABASE) {
    refuse('connected to an unexpected database.');
}
$foreign = array_values(array_filter($tables, fn ($t) => ! str_starts_with($t, 'kitchen_') && ! str_starts_with($t, 'bench_') && $t !== 'migrations'));
if ($foreign !== []) {
    refuse('the target holds tables that are not the benchmark\'s (' . count($foreign) . ').');
}
$meta = ['driver' => $driver, 'server' => $driver === 'mariadb' ? $db->selectOne('SELECT VERSION() AS v')->v : 'sqlite ' . $db->selectOne('select sqlite_version() as v')->v,
    'tables' => count($tables)];
if ($action === 'preflight') {
    echo json_encode(['preflight' => 'ok'] + $meta, JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$out = kenv('KBENCH_OUT', storage_path('app/kitchen-acceptance/phase6c2/mariadb-bench-results.jsonl'));
@mkdir(dirname($out), 0775, true);
$emit = function (array $row) use ($out) {
    file_put_contents($out, json_encode($row + ['at' => date('c')]) . "\n", FILE_APPEND);
    echo json_encode($row), "\n";
};

// ── Load: kitchen migrations (all but 000002), then the synthetic rows ───────────────────────
if ($action === 'load') {
    if (in_array('kitchen_work_items', $tables, true) && $db->table('kitchen_work_items')->exists()) {
        refuse('the target already holds benchmark rows (load once into an empty database).');
    }
    $source = kenv('KBENCH_SOURCE') ?? refuse('KBENCH_SOURCE is required.');
    $src = new PDO('sqlite:file:' . str_replace('\\', '/', $source) . '?mode=ro', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $sourceHash = sha1_file($source);
    $t0 = microtime(true);
    foreach (glob('database/migrations/kitchen/*.php') as $file) {
        if (str_contains($file, '2026_12_31_000002')) {
            continue;   // the indexes are what is measured: created and dropped by "measure"
        }
        Artisan::call('migrate', ['--database' => 'kbench', '--path' => str_replace('\\', '/', $file), '--force' => true]);
    }
    KitchenSchema::flush();
    $days = (int) kenv('KBENCH_DAYS', '0');
    $last = $src->query('SELECT MAX(source_created_at) FROM kitchen_source_orders')->fetchColumn();
    $from = $days > 0 ? date('Y-m-d 00:00:00', strtotime($last) - ($days - 1) * 86400) : '0000-00-00';
    // Rows of the period: sends from $from, and everything that hangs off them; configuration tables whole.
    $orders = $days > 0 ? "SELECT id FROM kitchen_source_orders WHERE source_created_at >= '$from'" : null;
    $plan = [
        'kitchen_stations' => null, 'kitchen_collector_state' => null, 'kitchen_coverage_periods' => null, 'kitchen_terminal_clocks' => null,
        'kitchen_exceptions' => null, 'kitchen_bill_snapshots' => null,
        'kitchen_source_orders' => $orders ? "id IN ($orders)" : null,
        'kitchen_source_lines' => $orders ? "source_order_id IN ($orders)" : null,
        'kitchen_sales_line_snapshots' => $orders ? "id IN (SELECT k.sales_line_snapshot_id FROM kitchen_line_links k JOIN kitchen_source_lines l ON l.id = k.source_line_id WHERE l.source_order_id IN ($orders))" : null,
        'kitchen_line_links' => $orders ? "source_line_id IN (SELECT id FROM kitchen_source_lines WHERE source_order_id IN ($orders))" : null,
        'kitchen_work_items' => $orders ? "source_order_id IN ($orders)" : null,
        'kitchen_work_item_events' => $orders ? "work_item_id IN (SELECT id FROM kitchen_work_items WHERE source_order_id IN ($orders))" : null,
        'kitchen_service_lines' => $orders ? "source_order_id IN ($orders)" : null,
        'kitchen_service_events' => $orders ? "source_order_id IN ($orders)" : null,
        'kitchen_recovery_cases' => $orders ? "source_order_id IN ($orders)" : null,
        'kitchen_recovery_attempts' => $orders ? "case_id IN (SELECT id FROM kitchen_recovery_cases WHERE source_order_id IN ($orders))" : null,
    ];
    if ($driver === 'mariadb') {
        $db->statement('SET SESSION unique_checks = 0');
        $db->statement('SET SESSION foreign_key_checks = 0');
    }
    $loaded = [];
    foreach ($plan as $table => $where) {
        $targetCols = Schema::connection('kbench')->getColumnListing($table);
        $sourceCols = array_column($src->query("PRAGMA table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
        $cols = array_values(array_intersect($sourceCols, $targetCols));
        $business = $table === 'kitchen_bill_snapshots' && in_array('source_business_date', $targetCols, true) && ! in_array('source_business_date', $sourceCols, true);
        $stmt = $src->query('SELECT "' . implode('","', $cols) . "\" FROM \"$table\"" . ($where ? " WHERE $where" : '') . ' ORDER BY rowid');
        $n = 0;
        $batch = [];
        $flush = function () use (&$batch, $db, $table, &$n) {
            if ($batch !== []) {
                $db->table($table)->insert($batch);
                $n += count($batch);
                $batch = [];
            }
        };
        $db->beginTransaction();
        while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if ($business) {
                // Synthetic rule (as 6C.1A's benchmark): the opening day, the previous day before 04:00; 1 bill in 200 none.
                $opened = strtotime((string) $r['source_opened_at']);
                $r['source_business_date'] = $r['id'] % 200 === 0 ? null : date('Y-m-d', $opened - ((int) date('G', $opened) < 4 ? 86400 : 0));
                $r['business_date_seen_at'] = $r['source_business_date'] === null ? null : $r['first_seen_at'];
            }
            $batch[] = $r;
            if (count($batch) >= 500) {
                $flush();
            }
        }
        $flush();
        $db->commit();
        $loaded[$table] = $n;
    }
    if ($driver === 'mariadb') {
        $db->statement('ANALYZE TABLE kitchen_work_items, kitchen_source_orders, kitchen_source_lines, kitchen_service_events');
    }
    if (sha1_file($source) !== $sourceHash) {
        refuse('the source file changed during the load (it must stay read-only).');
    }
    $emit(['action' => 'load', 'rows' => $loaded, 'days' => $days ?: 'all', 'seconds' => round(microtime(true) - $t0, 1), 'source_sha1' => substr($sourceHash, 0, 12)] + $meta);
    exit(0);
}

// ── Measure ──────────────────────────────────────────────────────────────────────────────────
if ($action === 'measure') {
    Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);   // the staff account, in memory
    // The dashboard's limiter (30 a minute) would stop a benchmark: unlimited, in this process only.
    Illuminate\Support\Facades\RateLimiter::for('kitchen-analytics', fn () => Illuminate\Cache\RateLimiting\Limit::none());
    $perms = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations',
        'kitchen.exceptions.view', 'kitchen.recovery.view', 'kitchen.health.view', 'kitchen.investigation.view'];
    $u = StaffUser::on('mysql')->create(['name' => 'Bench', 'username' => 'bench', 'password' => 'x', 'is_active' => true]);
    foreach ($perms as $p) {
        SecurityPermission::on('mysql')->create(['staff_user_id' => $u->id, 'route_name' => $p, 'can_view' => true]);
    }
    $repeat = (int) kenv('KBENCH_REPEAT', '7');
    $lastSend = (string) $db->table('kitchen_source_orders')->max('source_created_at');
    $lastDay = substr($lastSend, 0, 10);
    Carbon::setTestNow(Carbon::parse($lastDay . ' 06:00:00', 'Asia/Jakarta')->addDay());   // the next morning: every window complete
    $existing = fn () => $driver === 'mariadb'
        ? array_map(fn ($r) => $r->Key_name, $db->select('SHOW INDEX FROM kitchen_work_items'))
        : array_map(fn ($r) => $r->name, $db->select("PRAGMA index_list('kitchen_work_items')"));
    $drop = function () use ($db, $existing) {
        foreach (INDEXES as $name) {
            if (in_array($name, $existing(), true)) {
                $db->statement("DROP INDEX $name" . (DB::connection('kbench')->getDriverName() === 'sqlite' ? '' : ' ON kitchen_work_items'));
            }
        }
    };
    $rank = function (array $v, int $p) {
        sort($v);

        return $v[max(1, (int) ceil($p * count($v) / 100)) - 1];
    };
    // Execution plans of the work-item queries of a run.
    $explainAll = function (array $queries) use ($db, $driver): array {
        $plans = [];
        foreach ($queries as [$sql, $bindings, $time]) {
            if (! str_contains($sql, 'kitchen_work_items') || ! preg_match('/^\s*select/i', $sql)) {
                continue;
            }
            $plan = $db->select(($driver === 'mariadb' ? 'EXPLAIN FORMAT=JSON ' : 'EXPLAIN QUERY PLAN ') . $sql, $bindings);
            $access = [];
            if ($driver === 'mariadb') {
                $walk = function ($node) use (&$walk, &$access) {
                    if (is_array($node)) {
                        if (isset($node['table_name'], $node['access_type'])) {
                            $access[] = ['table' => $node['table_name'], 'type' => $node['access_type'], 'key' => $node['key'] ?? null, 'rows' => $node['rows'] ?? null];
                        }
                        foreach ($node as $child) {
                            $walk($child);
                        }
                    }
                };
                $walk(json_decode((string) array_values((array) $plan[0])[0], true));
                // ALL: table scan; index: full index scan (every entry read). Small tables (stations) are not counted.
                $large = array_filter($access, fn ($a) => in_array($a['type'], ['ALL', 'index'], true) && ($a['rows'] ?? 0) > 5000);
            } else {
                foreach ($plan as $r) {
                    $access[] = ['detail' => $r->detail];
                }
                // SCAN, with or without USING INDEX, reads every row or index entry; SEARCH is a range or point lookup.
                $large = array_filter($access, fn ($a) => str_starts_with($a['detail'], 'SCAN ') && ! str_starts_with($a['detail'], 'SCAN kitchen_stations'));
            }
            $text = json_encode($access);
            $used = array_values(array_filter(INDEXES, fn ($name) => str_contains($text, $name)));
            $plans[] = ['sql' => substr(sha1($sql), 0, 10), 'ms' => $time, 'uses' => $used, 'full_scan' => $large !== [], 'access' => $access];
        }

        return $plans;
    };
    $configs = ['none' => [], ...array_map(fn ($c) => [$c], array_combine(array_keys(INDEXES), array_keys(INDEXES))), 'all4' => array_keys(INDEXES)];
    $reference = [];
    foreach ($configs as $label => $columns) {
        $drop();
        $t0 = microtime(true);
        foreach ($columns as $c) {
            $db->statement('CREATE INDEX ' . INDEXES[$c] . " ON kitchen_work_items ($c)");
        }
        $build = round((microtime(true) - $t0) * 1000);
        $driver === 'mariadb' ? $db->statement('ANALYZE TABLE kitchen_work_items') : $db->statement('ANALYZE');
        $sizes = [];
        if ($driver === 'mariadb') {
            $page = (int) $db->selectOne('SELECT @@innodb_page_size AS p')->p;
            try {
                foreach ($db->select("SELECT index_name AS i, stat_value AS v FROM mysql.innodb_index_stats WHERE database_name = DATABASE() AND table_name = 'kitchen_work_items' AND stat_name = 'size'") as $r) {
                    $sizes[$r->i] = (int) $r->v * $page;
                }
            } catch (Throwable) {
                // Without SELECT on mysql.innodb_index_stats: all secondary indexes together (information_schema estimate).
                $sizes['all_secondary_indexes'] = (int) $db->selectOne("SELECT index_length AS l FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'kitchen_work_items'")->l;
            }
        }
        // Insert overhead: 20,000 work-item rows copied with new line ids, in a transaction rolled back. Median of 5.
        $cols = array_values(array_diff(Schema::connection('kbench')->getColumnListing('kitchen_work_items'), ['id']));
        $select = implode(', ', array_map(fn ($c) => $c === 'source_line_id' ? 'source_line_id + 100000000' : $c, $cols));
        $ins = [];
        for ($i = 0; $i < 5; $i++) {
            $db->beginTransaction();
            $t = hrtime(true);
            $db->statement('INSERT INTO kitchen_work_items (' . implode(', ', $cols) . ") SELECT $select FROM kitchen_work_items ORDER BY id LIMIT 20000");
            $ins[] = (hrtime(true) - $t) / 1e6;
            $db->rollBack();
        }
        $emit(['action' => 'config', 'config' => $label, 'index_build_ms' => $build, 'index_bytes' => $sizes, 'insert_20000_ms_median' => round($rank($ins, 50), 1)] + $meta);

        foreach (WINDOWS as $days) {
            $first = date('Y-m-d', strtotime($lastDay) - ($days - 1) * 86400);
            foreach ([null, 'HOT'] as $scope) {
                if ($scope !== null && $days !== 30) {
                    continue;   // the scoped dashboard once, at 30 days
                }
                $stationId = $scope ? (int) $db->table('kitchen_stations')->where('code', $scope)->value('id') : null;
                $runs = [];
                $queries = [];
                for ($i = 0; $i <= $repeat; $i++) {   // run 0 warms the caches and is not counted
                    $GLOBALS['captured'] = [];
                    $GLOBALS['capture'] = true;
                    app('session')->driver()->put('staff_user_id', $u->id);
                    $req = Illuminate\Http\Request::create('/kitchen/analytics', 'GET', ['preset' => 'custom', 'from' => $first, 'to' => $lastDay] + ($stationId ? ['stations' => [$stationId]] : []));
                    $t = hrtime(true);
                    $res = $kernel->handle($req);
                    $ms = (hrtime(true) - $t) / 1e6;
                    $kernel->terminate($req, $res);
                    $GLOBALS['capture'] = false;
                    if ($res->getStatusCode() !== 200) {
                        refuse("the dashboard answered {$res->getStatusCode()}.");
                    }
                    if ($i > 0) {
                        $runs[] = $ms;
                        $queries = $GLOBALS['captured'];
                    }
                }
                $plans = $explainAll($queries);
                // activity() (A1-A4: acknowledgements, preparation starts, first and full readiness by station), the
                // queries the four indexes were proposed for. Not called by the dashboard (phase6c2-implementation.md §15.9).
                $act = [];
                $actQueries = [];
                $w = AnalyticsWindow::days($first, $lastDay, AnalyticsWindow::COHORT, Carbon::now()->toIso8601String());
                for ($i = 0; $i <= ($scope ? -1 : $repeat); $i++) {
                    $GLOBALS['captured'] = [];
                    $GLOBALS['capture'] = true;
                    $t = hrtime(true);
                    $activity = (new KitchenMetrics(new AnalyticsDataset()))->activity($w);
                    $ms = (hrtime(true) - $t) / 1e6;
                    $GLOBALS['capture'] = false;
                    if ($i > 0) {
                        $act[] = $ms;
                        $actQueries = $GLOBALS['captured'];
                    }
                }
                if ($act !== []) {
                    $aplans = $explainAll($actQueries);
                    $ahash = sha1(json_encode($activity));
                    $reference["activity:$days"] ??= $ahash;
                    file_put_contents(dirname($out) . "/plans-activity-$label-$days.json", json_encode($aplans, JSON_PRETTY_PRINT));
                    $emit(['action' => 'activity', 'config' => $label, 'days' => $days, 'runs' => count($act), 'median_ms' => round($rank($act, 50), 1),
                        'p95_ms' => round($rank($act, 95), 1), 'queries' => count($actQueries), 'work_item_full_scans' => count(array_filter($aplans, fn ($p) => $p['full_scan'])),
                        'index_used_by' => array_count_values(array_merge([], ...array_column($aplans, 'uses'))), 'figures_identical' => $ahash === $reference["activity:$days"]]);
                }
                // Accuracy: the cohort figures of the window, identical in every configuration.
                $w = AnalyticsWindow::days($first, $lastDay, AnalyticsWindow::COHORT, Carbon::now()->toIso8601String());
                $fig = (new KitchenMetrics(new AnalyticsDataset()))->cohort($w, $stationId ? ['scope' => [$stationId]] : []);
                $hash = sha1(json_encode([$fig['volume'], $fig['time'], $fig['quality']]));
                $key = $days . ($scope ? ":$scope" : '');
                $reference[$key] ??= $hash;
                file_put_contents(dirname($out) . "/plans-$label-$days" . ($scope ? "-$scope" : '') . '.json', json_encode($plans, JSON_PRETTY_PRINT));
                $emit(['action' => 'window', 'config' => $label, 'days' => $days, 'scope' => $scope ?? 'all', 'runs' => count($runs),
                    'median_ms' => round($rank($runs, 50), 1), 'p95_ms' => round($rank($runs, 95), 1), 'queries' => count($queries),
                    'work_item_queries' => count($plans), 'work_item_full_scans' => count(array_filter($plans, fn ($p) => $p['full_scan'])),
                    'index_used_by' => array_count_values(array_merge([], ...array_column($plans, 'uses'))), 'figures_sha1' => substr($hash, 0, 12),
                    'figures_identical' => $hash === $reference[$key]]);
            }
        }
    }
    $drop();   // the target is left without the four indexes, as loaded
    exit(0);
}

// ── Report ───────────────────────────────────────────────────────────────────────────────────
if ($action === 'report') {
    $rows = array_map(fn ($l) => json_decode($l, true), array_filter(file($out, FILE_IGNORE_NEW_LINES)));
    echo "| Config | Days | Scope | Median ms | P95 ms | Queries | WI full scans | Figures identical |\n|---|---|---|---|---|---|---|---|\n";
    foreach ($rows as $r) {
        if (($r['action'] ?? '') === 'window') {
            printf("| %s | %d | %s | %.1f | %.1f | %d | %d | %s |\n", $r['config'], $r['days'], $r['scope'], $r['median_ms'], $r['p95_ms'], $r['queries'],
                $r['work_item_full_scans'], $r['figures_identical'] ? 'yes' : 'NO');
        }
    }
    echo "\n| activity() config | Days | Median ms | P95 ms | Queries | WI full scans | Index used | Figures identical |\n|---|---|---|---|---|---|---|---|\n";
    foreach ($rows as $r) {
        if (($r['action'] ?? '') === 'activity') {
            printf("| %s | %d | %.1f | %.1f | %d | %d | %s | %s |\n", $r['config'], $r['days'], $r['median_ms'], $r['p95_ms'], $r['queries'], $r['work_item_full_scans'],
                json_encode($r['index_used_by']), $r['figures_identical'] ? 'yes' : 'NO');
        }
    }
    echo "\n| Config | Index build ms | Index bytes | Insert 20,000 rows ms (median of 5) |\n|---|---|---|---|\n";
    foreach ($rows as $r) {
        if (($r['action'] ?? '') === 'config') {
            printf("| %s | %d | %s | %.1f |\n", $r['config'], $r['index_build_ms'], json_encode($r['index_bytes']), $r['insert_20000_ms_median']);
        }
    }
    exit(0);
}
refuse('unknown action (preflight, load, measure, report).');
