<?php
// Phase 6C.1A analytics benchmark (phase6c1a-implementation.md, sections 5-9). SYNTHETIC data in throw-away SQLite FILES
// under storage/app/kitchen-acceptance only: every connection (application, Quinos) is pointed at SQLite before anything
// runs, so neither the local MariaDB nor Quinos can be reached. Nothing here reads or writes .env.
//
//   php analytics-bench-v2.php compare   <db.sqlite> <out.json> [windows=1,7,30,90,400] [repeats=5] [reference=1] [basis=cohort]
//   php analytics-bench-v2.php explain   <db.sqlite> <out.txt>
//   php analytics-bench-v2.php indexes   <copy.sqlite> <out.json>      (creates and drops each candidate index on the COPY)
//   php analytics-bench-v2.php summaries <copy.sqlite> <out.json>      (bench-only per-day state table on the COPY)
//   php analytics-bench-v2.php business-setup <copy.sqlite>            (adds the 6C.1A columns to the COPY, synthetic dates)
//
// compare opens the file read-only in practice (SELECT only). indexes, summaries and business-setup WRITE: they refuse a
// file whose name does not contain "copy".
$root = __DIR__;
while (! is_file($root . '/artisan')) {
    $root = dirname($root);
}
chdir($root);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\CohortState;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\AnalyticsReference\AnalyticsDataset as RefDataset;
use Tests\Support\AnalyticsReference\KitchenMetrics as RefMetrics;

[$mode, $file] = [$argv[1] ?? '', $argv[2] ?? ''];
$real = realpath($file) ?: '';
if (! in_array($mode, ['compare', 'explain', 'indexes', 'summaries', 'business-setup'], true) || ! str_ends_with($file, '.sqlite') || ! str_contains(str_replace('\\', '/', $real), 'storage/app/kitchen-acceptance/')) {
    fwrite(STDERR, "usage: compare|explain|indexes|summaries|business-setup <storage/app/kitchen-acceptance/...sqlite> ...\n");
    exit(1);
}
if (in_array($mode, ['indexes', 'summaries', 'business-setup'], true) && ! str_contains(basename($file), 'copy')) {
    fwrite(STDERR, "{$mode} writes: give a COPY of the benchmark database (file name containing 'copy').\n");
    exit(1);
}

/** Counts the rows every SELECT returns (the listener only sees the statement). */
final class CountingSQLiteConnection extends SQLiteConnection
{
    public static int $rows = 0;

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        $r = parent::select($query, $bindings, $useReadPdo);
        self::$rows += count($r);

        return $r;
    }
}
Connection::resolverFor('sqlite', fn ($pdo, $database, $prefix, $config) => new CountingSQLiteConnection($pdo, $database, $prefix, $config));
config(['database.connections.kbench' => ['driver' => 'sqlite', 'database' => $real, 'prefix' => '', 'foreign_key_constraints' => false],
    'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.connections.reports_mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.default' => 'kbench', 'kitchen.app_connection' => 'kbench']);
foreach (['mysql', 'reports_mysql', 'kbench'] as $c) {
    DB::purge($c);
}
$db = DB::connection('kbench');
$queries = 0;
$sqlMs = 0.0;
DB::listen(function ($q) use (&$queries, &$sqlMs) {
    if ($q->connectionName !== 'kbench') {
        fwrite(STDERR, "unexpected connection {$q->connectionName}\n");
        exit(2);
    }
    $queries++;
    $sqlMs += $q->time;
});
$last = '2026-12-22';
$asOf = '2026-12-23 06:00:00';
$firstOf = fn (int $days) => date('Y-m-d', strtotime($last) - ($days - 1) * 86400);
$canon = function (array $r) use (&$canon): array {
    unset($r['window']['day_definition']);
    $sort = function (array $a) use (&$sort): array {
        if (! array_is_list($a)) {
            ksort($a);
        }
        foreach ($a as $k => $v) {
            if (is_array($v)) {
                $a[$k] = $sort($v);
            }
        }

        return $a;
    };

    return $sort($r);
};
/** Paths where two results differ (first 20). */
$diff = function ($a, $b, string $path = '') use (&$diff): array {
    if (is_array($a) && is_array($b)) {
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            if (! array_key_exists($k, $a) || ! array_key_exists($k, $b)) {
                $out[] = "{$path}/{$k} (missing on one side)";
            } else {
                $out = array_merge($out, $diff($a[$k], $b[$k], "{$path}/{$k}"));
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return $out;
    }

    return $a === $b ? [] : ["{$path}: " . json_encode($a) . ' vs ' . json_encode($b)];
};
/** Run $fn once, measured: ms, queries, rows, SQL ms, peak memory above the start. */
$measure = function (callable $fn) use (&$queries, &$sqlMs): array {
    gc_collect_cycles();
    $base = memory_get_usage();
    memory_reset_peak_usage();
    [$q0, $r0, $s0] = [$queries, CountingSQLiteConnection::$rows, $sqlMs];
    $t = hrtime(true);
    $result = $fn();
    $ms = (hrtime(true) - $t) / 1e6;

    return [$result, ['ms' => round($ms, 1), 'queries' => $queries - $q0, 'rows' => CountingSQLiteConnection::$rows - $r0, 'sql_ms' => round($sqlMs - $s0, 1),
        'peak_mb' => round((memory_get_peak_usage() - $base) / 1048576, 1)]];
};
$stats = function (array $runs): array {
    $ms = array_column($runs, 'ms');
    sort($ms);
    $n = count($ms);

    return ['runs' => $n, 'median_ms' => $ms[intdiv($n + 1, 2) - 1], 'p95_ms' => $ms[max(1, intdiv(95 * $n + 99, 100)) - 1], 'min_ms' => $ms[0], 'max_ms' => $ms[$n - 1],
        'queries' => $runs[0]['queries'], 'rows' => $runs[0]['rows'], 'sql_ms' => $runs[0]['sql_ms'], 'peak_mb' => max(array_column($runs, 'peak_mb'))];
};

// ── compare ─────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'compare') {
    $out = $argv[3];
    $windows = array_map('intval', explode(',', $argv[4] ?? '1,7,30,90,400'));
    $repeats = (int) ($argv[5] ?? 5);
    $withRef = (int) ($argv[6] ?? 1) === 1;
    $basis = $argv[7] ?? AnalyticsWindow::COHORT;
    $result = ['as_of' => $asOf, 'php' => PHP_VERSION, 'driver' => 'sqlite (file)', 'basis' => $basis, 'repeats' => $repeats, 'windows' => []];
    foreach ($windows as $days) {
        $first = $firstOf($days);
        $w = AnalyticsWindow::days($first, $last, $basis, $asOf);
        $row = ['days' => $days, 'first' => $first, 'last' => $last];
        $runs = [];
        $new = null;
        for ($i = 0; $i < $repeats; $i++) {
            [$new, $m] = $measure(fn () => (new KitchenMetrics(new AnalyticsDataset(500)))->cohort($w));
            $runs[] = $m;
        }
        $row['cohort_new'] = $stats($runs) + ['sends' => $new['volume']['V2_sends'], 'order_lines' => $new['volume']['V3_order_lines'], 'checks' => $new['checks'],
            'T2_n' => $new['time']['T2']['n'], 'T12_n' => $new['time']['T12']['n'], 'T12_median' => $new['time']['T12']['median']]
            + ($basis === AnalyticsWindow::BUSINESS ? ['sends_without_business_date' => $new['volume']['V2c_sends_without_business_date']] : []);
        [$merged, $m] = $measure(function () use ($w) {
            $k = new KitchenMetrics(new AnalyticsDataset(500));

            return $k->fromStates($w, [], $k->cohortByDay($w));
        });
        $row['per_day_states'] = $m + ['merged_equals_direct' => $canon($merged) === $canon($new)];
        if ($withRef && $basis === AnalyticsWindow::COHORT) {
            [$ref, $m] = $measure(fn () => (new RefMetrics(new RefDataset(500)))->cohort($w));
            $d = $diff($canon($ref), $canon($new));
            $row['cohort_reference'] = $m;
            $row['equal_to_reference'] = $d === [];
            $row['differences'] = $d;
        }
        $wa = AnalyticsWindow::days($first, $last, AnalyticsWindow::ACTIVITY, $asOf);
        $runs = [];
        $act = null;
        for ($i = 0; $i < $repeats; $i++) {
            [$act, $m] = $measure(fn () => (new KitchenMetrics(new AnalyticsDataset(500)))->activity($wa));
            $runs[] = $m;
        }
        $row['activity_new'] = $stats($runs);
        if ($withRef) {
            [$refAct, $m] = $measure(fn () => (new RefMetrics(new RefDataset(500)))->activity($wa));
            $row['activity_reference'] = $m;
            $row['activity_equal_to_reference'] = $diff($canon($refAct), $canon($act)) === [];
        }
        [, $m] = $measure(fn () => (new KitchenMetrics(new AnalyticsDataset(500)))->oversight($wa));
        $row['oversight_new'] = $m;
        $result['windows'][] = $row;
        fwrite(STDERR, json_encode($row) . "\n");
        file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    exit(0);
}

// ── explain ─────────────────────────────────────────────────────────────────────────────────────
$from30 = '2026-11-23 00:00:00';
$to = '2026-12-23 00:00:00';
$candidates = [
    'kitchen_work_items (acknowledged_at)' => ['kitchen_work_items', ['acknowledged_at'], 'A1 acknowledgements by station',
        'SELECT station_key, COUNT(*) AS n FROM kitchen_work_items WHERE acknowledged_at >= ? AND acknowledged_at < ? AND assignment <> ? GROUP BY station_key'],
    'kitchen_work_items (prep_started_at)' => ['kitchen_work_items', ['prep_started_at'], 'A2 preparation starts by station',
        'SELECT station_key, COUNT(*) AS n FROM kitchen_work_items WHERE prep_started_at >= ? AND prep_started_at < ? AND assignment <> ? GROUP BY station_key'],
    'kitchen_work_items (first_ready_at)' => ['kitchen_work_items', ['first_ready_at'], 'A3 first readiness by station',
        'SELECT station_key, COUNT(*) AS n FROM kitchen_work_items WHERE first_ready_at >= ? AND first_ready_at < ? AND assignment <> ? GROUP BY station_key'],
    'kitchen_work_items (ready_at)' => ['kitchen_work_items', ['ready_at'], 'A4 full readiness by station',
        'SELECT station_key, COUNT(*) AS n FROM kitchen_work_items WHERE ready_at >= ? AND ready_at < ? AND assignment <> ? GROUP BY station_key'],
    'kitchen_exceptions (first_observed_at)' => ['kitchen_exceptions', ['first_observed_at'], 'Q9 exceptions first observed in the window',
        'SELECT COUNT(*) AS n FROM kitchen_exceptions WHERE merged_into_id IS NULL AND created_at <= ? AND first_observed_at >= ? AND first_observed_at < ?'],
    'kitchen_exceptions (origin, reported_at)' => ['kitchen_exceptions', ['origin', 'reported_at'], 'Q6b staff-reported incidents by category',
        "SELECT incident_category, COUNT(*) AS n FROM kitchen_exceptions WHERE merged_into_id IS NULL AND created_at <= ? AND origin = 'manual' AND reported_at >= ? AND reported_at < ? GROUP BY incident_category"],
    'kitchen_recovery_attempts (requested_at)' => ['kitchen_recovery_attempts', ['requested_at'], 'A7 recovery attempts requested in the window',
        'SELECT COUNT(*) AS n FROM kitchen_recovery_attempts WHERE requested_at >= ? AND requested_at < ?'],
];
$bindingsFor = function (string $sql, string $from, string $to) use ($asOf): array {
    return match (true) {
        str_contains($sql, 'assignment <> ?') => [$from, $to, 'ignored'],
        str_contains($sql, 'created_at <= ?') => [$asOf, $from, $to],
        default => [$from, $to],
    };
};
$plan = fn (string $sql, array $b) => implode(' | ', array_map(fn ($r) => $r->detail, $db->select('EXPLAIN QUERY PLAN ' . $sql, $b)));

if ($mode === 'explain') {
    $lines = [];
    foreach ($candidates as $name => [, , $use, $sql]) {
        $lines[] = str_pad($use, 46) . $plan($sql, $bindingsFor($sql, $from30, $to));
    }
    $actSql = "SELECT e.event, s.quinos_item_id, l.description, SUM(ROUND(e.quantity * 1000)), COUNT(*) FROM kitchen_service_events e LEFT JOIN kitchen_service_lines sl ON sl.id = e.service_line_id"
        . ' LEFT JOIN kitchen_source_lines l ON l.id = sl.source_line_id LEFT JOIN kitchen_line_links k ON k.id = (SELECT MIN(k2.id) FROM kitchen_line_links k2 WHERE k2.source_line_id = l.id AND k2.link_kind = ? AND k2.state <> ?)'
        . " LEFT JOIN kitchen_sales_line_snapshots s ON s.id = k.sales_line_snapshot_id WHERE e.created_at >= ? AND e.created_at < ? AND e.event IN ('collected','served') GROUP BY e.event, s.quinos_item_id, l.description";
    $lines[] = str_pad('A5/A6 service events by item (6C.1A, SQL)', 46) . $plan($actSql, ['item', 'rejected', $from30, $to]);
    $lines[] = str_pad('cohort sends (send date)', 46) . $plan('SELECT id FROM kitchen_source_orders WHERE source_created_at >= ? AND source_created_at < ? AND first_seen_at <= ? ORDER BY id', [$from30, $to, $asOf]);
    $lines[] = str_pad('lines of sends', 46) . $plan('SELECT id FROM kitchen_source_lines WHERE source_order_id IN (1,2,3) AND first_seen_at <= ? ORDER BY id', [$asOf]);
    $lines[] = str_pad('links of lines', 46) . $plan("SELECT * FROM kitchen_line_links WHERE source_line_id IN (1,2,3) AND state <> 'rejected' AND link_kind IN ('item','remark') ORDER BY id", []);
    $lines[] = str_pad('work items of sends', 46) . $plan('SELECT * FROM kitchen_work_items WHERE source_order_id IN (1,2,3) ORDER BY id', []);
    $lines[] = str_pad('service lines of lines', 46) . $plan('SELECT * FROM kitchen_service_lines WHERE source_line_id IN (1,2,3)', []);
    $lines[] = str_pad('service events of service lines', 46) . $plan('SELECT * FROM kitchen_service_events WHERE service_line_id IN (1,2,3) AND created_at <= ? ORDER BY id', [$asOf]);
    file_put_contents($argv[3], implode("\n", $lines) . "\n");
    echo implode("\n", $lines), "\n";
    exit(0);
}

// Pages in use (free pages left by dropped objects are reused first, so the raw page count would hide an index's size).
$pages = fn () => (int) $db->selectOne('PRAGMA page_count')->page_count - (int) $db->selectOne('PRAGMA freelist_count')->freelist_count;
$pageSize = (int) $db->selectOne('PRAGMA page_size')->page_size;

// ── indexes ─────────────────────────────────────────────────────────────────────────────────────
if ($mode === 'indexes') {
    $out = $argv[3];
    $timeQuery = function (string $sql, array $b, int $n = 7) use ($db): float {
        $ms = [];
        for ($i = 0; $i < $n; $i++) {
            $t = hrtime(true);
            $db->select($sql, $b);
            $ms[] = (hrtime(true) - $t) / 1e6;
        }
        sort($ms);

        return round($ms[intdiv($n, 2)], 2);
    };
    /** Time inserting $n rows like existing ones (unique columns made unique), inside a transaction that is rolled back. */
    $insertCost = function (string $table, int $n = 5000) use ($db): float {
        $unique = [];
        foreach ($db->select("PRAGMA index_list({$table})") as $ix) {
            if ((int) $ix->unique === 1) {
                foreach ($db->select("PRAGMA index_info({$ix->name})") as $c) {
                    $unique[$c->name] = true;
                }
            }
        }
        $rows = array_map(fn ($r) => (array) $r, $db->table($table)->orderBy('id')->limit($n)->get()->all());
        $pdo = $db->getPdo();
        $cols = array_values(array_diff(array_keys($rows[0]), ['id']));
        $st = $pdo->prepare("INSERT INTO {$table} (" . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $pdo->beginTransaction();
        $t = hrtime(true);
        foreach ($rows as $i => $r) {
            $vals = [];
            foreach ($cols as $c) {
                $v = $r[$c];
                if (isset($unique[$c]) && $v !== null) {
                    $v = is_int($v) || ctype_digit((string) $v) ? (int) $v + 900000000 : $v . '-x' . $i;
                }
                $vals[] = $v;
            }
            $st->execute($vals);
        }
        $ms = (hrtime(true) - $t) / 1e6;
        $pdo->rollBack();

        return round($ms * 1000 / $n, 2);   // microseconds per row
    };
    $existing = fn (string $table) => array_map(fn ($ix) => $ix->name . ' (' . implode(', ', array_map(fn ($c) => $c->name, $db->select("PRAGMA index_info({$ix->name})"))) . ')',
        $db->select("PRAGMA index_list({$table})"));
    $result = ['driver' => 'sqlite (file)', 'page_size' => $pageSize, 'candidates' => []];
    $i = 0;
    foreach ($candidates as $name => [$table, $cols, $use, $sql]) {
        $ix = 'kitchen_bench_candidate_' . (++$i);
        $r = ['index' => $name, 'serves' => $use, 'table_rows' => $db->table($table)->count(), 'existing_indexes' => $existing($table), 'sql' => $sql];
        foreach (['30d' => $from30, '400d' => '2025-11-18 00:00:00'] as $label => $from) {
            $b = $bindingsFor($sql, $from, $to);
            $r["plan_before_{$label}"] = $plan($sql, $b);
            $r["ms_before_{$label}"] = $timeQuery($sql, $b);
        }
        $r['insert_us_per_row_without'] = $insertCost($table);
        $p0 = $pages();
        $t = hrtime(true);
        $db->statement("CREATE INDEX {$ix} ON {$table} (" . implode(', ', $cols) . ')');
        $r['build_ms'] = round((hrtime(true) - $t) / 1e6, 1);
        $r['storage_bytes'] = ($pages() - $p0) * $pageSize;
        foreach (['30d' => $from30, '400d' => '2025-11-18 00:00:00'] as $label => $from) {
            $b = $bindingsFor($sql, $from, $to);
            $r["plan_after_{$label}"] = $plan($sql, $b);
            $r["ms_after_{$label}"] = $timeQuery($sql, $b);
        }
        $r['insert_us_per_row_with'] = $insertCost($table);
        $db->statement("DROP INDEX {$ix}");
        $result['candidates'][] = $r;
        fwrite(STDERR, json_encode($r) . "\n");
        file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    $db->statement('VACUUM');
    exit(0);
}

// ── business-setup: the 6C.1A columns on the COPY, filled with synthetic business dates ─────────
if ($mode === 'business-setup') {
    Artisan::call('migrate', ['--database' => 'kbench', '--path' => 'database/migrations/kitchen', '--force' => true]);
    echo Artisan::output();
    KitchenSchema::flush();
    // Synthetic rule for the benchmark only: the business date of a bill is the calendar date it was opened, except bills
    // opened before 04:00, which belong to the previous day (an overnight service). 1 bill in 200 has none recorded.
    $n = $db->update("UPDATE kitchen_bill_snapshots SET source_business_date = CASE WHEN id % 200 = 0 THEN NULL WHEN time(source_opened_at) < '04:00:00'"
        . " THEN date(source_opened_at, '-1 day') ELSE date(source_opened_at) END, business_date_seen_at = CASE WHEN id % 200 = 0 THEN NULL ELSE first_seen_at END");
    echo "bills dated: {$n}\n";
    exit(0);
}

// ── summaries: the daily-summary prototype on the COPY ──────────────────────────────────────────
if ($mode === 'summaries') {
    $out = $argv[3];
    $db->statement('DROP TABLE IF EXISTS bench_cohort_day_states');
    $db->statement('CREATE TABLE bench_cohort_day_states (day TEXT PRIMARY KEY, calc_version INTEGER NOT NULL, as_of TEXT NOT NULL, params TEXT NOT NULL, sends INTEGER NOT NULL, state TEXT NOT NULL)');
    $params = json_encode(['scope' => null, 'ack_threshold_seconds' => (int) config('kitchen.monitor.ack.overdue_seconds', 300), 'clock_tolerance_seconds' => 60, 'day_starts_at' => '00:00']);
    $result = ['driver' => 'sqlite (file)', 'as_of' => $asOf, 'note' => 'bench-only table; not an application table'];
    $p0 = $pages();
    // Build: one pass over the whole period, one state per send date.
    [$states, $m] = $measure(fn () => (new KitchenMetrics(new AnalyticsDataset(500)))->cohortByDay(AnalyticsWindow::days($firstOf(400), $last, AnalyticsWindow::COHORT, $asOf)));
    $result['build_400_days'] = $m + ['days' => count($states)];
    $bytes = 0;
    $t = hrtime(true);
    $db->transaction(function () use ($db, $states, $asOf, $params, &$bytes) {
        foreach ($states as $day => $s) {
            $json = json_encode($s->toArray());
            $bytes += strlen($json);
            $db->table('bench_cohort_day_states')->insert(['day' => $day, 'calc_version' => 1, 'as_of' => $asOf, 'params' => $params, 'sends' => $s->n['sends'], 'state' => $json]);
        }
    });
    $result['store_ms'] = round((hrtime(true) - $t) / 1e6, 1);
    $result['state_json_bytes'] = ['total' => $bytes, 'per_day_avg' => (int) round($bytes / max(1, count($states)))];
    $result['table_bytes'] = ($pages() - $p0) * $pageSize;
    unset($states);
    // Rebuilding one day (a correction or a late event on that day).
    [, $m] = $measure(fn () => (new KitchenMetrics(new AnalyticsDataset(500)))->cohortByDay(AnalyticsWindow::days('2026-06-15', '2026-06-15', AnalyticsWindow::COHORT, $asOf)));
    $result['rebuild_one_day'] = $m;
    // Reading a period from the stored states (merge + figures + the window-level query), against the direct calculation.
    foreach ([1, 7, 30, 90, 400] as $days) {
        $w = AnalyticsWindow::days($firstOf($days), $last, AnalyticsWindow::COHORT, $asOf);
        $runs = [];
        $fromSummary = null;
        for ($i = 0; $i < 5; $i++) {
            [$fromSummary, $m] = $measure(function () use ($db, $w) {
                $k = new KitchenMetrics(new AnalyticsDataset(500));
                $states = (function () use ($db, $w) {
                    foreach ($db->table('bench_cohort_day_states')->whereBetween('day', [$w->firstDate, $w->lastDate])->orderBy('day')->cursor() as $r) {
                        yield CohortState::fromArray(json_decode($r->state, true));
                    }
                })();

                return $k->fromStates($w, [], $states);
            });
            $runs[] = $m;
        }
        $row = $stats($runs);
        if ($days <= 400) {
            [$direct, $dm] = $measure(fn () => (new KitchenMetrics(new AnalyticsDataset(500)))->cohort($w));
            $row['direct_ms'] = $dm['ms'];
            $row['equal_to_direct'] = $canon($direct) === $canon($fromSummary);
            $row['differences'] = $diff($canon($direct), $canon($fromSummary));
        }
        $result["read_{$days}_days"] = $row;
        fwrite(STDERR, "{$days} days: " . json_encode($row) . "\n");
    }
    file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    $db->statement('DROP TABLE bench_cohort_day_states');
    $db->statement('VACUUM');
    exit(0);
}
