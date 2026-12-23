<?php
// Phase 6C.1 analytics benchmark (analytics-architecture.md, section 9). SYNTHETIC data in a throw-away SQLite FILE only:
// every connection (application, Quinos) is pointed at SQLite before anything runs, so neither the local MariaDB nor Quinos
// can be reached. Nothing in this script reads or writes .env.
//   php analytics-bench.php generate <db-file> [days=400] [sends-per-day=300]
//   php analytics-bench.php run <db-file> <out.json> [windows=1,7,30,90,400] [repeats=3]
//   php analytics-bench.php explain <db-file>
chdir(dirname(__DIR__, 5));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

[$mode, $file] = [$argv[1] ?? '', $argv[2] ?? ''];
if (! in_array($mode, ['generate', 'run', 'explain'], true) || $file === '' || ! str_ends_with($file, '.sqlite')) {
    fwrite(STDERR, "usage: generate|run|explain <file.sqlite> ...\n");
    exit(1);
}
$sqlite = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false];
config(['database.connections.kbench' => $sqlite, 'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.connections.reports_mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.default' => 'kbench', 'kitchen.app_connection' => 'kbench']);
foreach (['mysql', 'reports_mysql', 'kbench'] as $c) {
    DB::purge($c);
}
$db = DB::connection('kbench');

if ($mode === 'generate') {
    $days = (int) ($argv[3] ?? 400);
    $perDay = (int) ($argv[4] ?? 300);
    @unlink($file);
    touch($file);
    Artisan::call('migrate', ['--database' => 'kbench', '--path' => 'database/migrations/kitchen', '--force' => true]);
    $pdo = $db->getPdo();
    $pdo->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF;');
    mt_srand(20261223);
    $t0 = microtime(true);
    $ins = [];
    $cols = [];
    $prep = function (string $table, array $c) use ($pdo, &$ins, &$cols) {
        $cols[$table] = $c;
        $ins[$table] = $pdo->prepare("INSERT INTO {$table} (" . implode(',', $c) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')');
    };
    $prep('kitchen_stations', ['id', 'code', 'name', 'kind', 'status', 'sort_order', 'version', 'created_by', 'created_at', 'updated_at']);
    $prep('kitchen_bill_snapshots', ['id', 'quinos_sales_id', 'table_name', 'source_opened_at', 'void_check', 'closed', 'presence', 'first_seen_at', 'last_seen_at', 'row_hash', 'created_at', 'updated_at']);
    $prep('kitchen_source_orders', ['id', 'quinos_kitchen_order_id', 'quinos_sales_id_at_send', 'table_name_at_send', 'type', 'source_created_at', 'source_bumped', 'presence', 'observed_late', 'first_seen_at', 'last_seen_at', 'row_hash', 'created_at', 'updated_at']);
    $prep('kitchen_source_lines', ['id', 'quinos_kitchen_order_line_id', 'quinos_kitchen_order_id', 'source_order_id', 'quinos_parent_line_id', 'description', 'quantity_sent', 'source_created_at', 'presence', 'observed_late', 'first_seen_at', 'last_seen_at', 'row_hash', 'created_at', 'updated_at']);
    $prep('kitchen_sales_line_snapshots', ['id', 'quinos_sales_line_id', 'quinos_sales_id', 'quinos_sales_id_first_seen', 'quinos_item_id', 'type', 'description', 'quantity', 'void_quantity', 'terminal', 'source_created_at', 'presence', 'observed_late', 'first_seen_at', 'last_seen_at', 'row_hash', 'created_at', 'updated_at']);
    $prep('kitchen_line_links', ['source_line_id', 'sales_line_snapshot_id', 'link_kind', 'pass', 'confidence', 'interchangeable', 'quantity_matches', 'rule_version', 'state', 'created_at', 'updated_at']);
    $prep('kitchen_work_items', ['id', 'source_line_id', 'source_order_id', 'station_key', 'station_id', 'assignment', 'eligible_at', 'timing_basis', 'status', 'workflow_mode', 'workflow_mode_basis', 'coord_role', 'release_mode', 'coordination_basis', 'service_mode', 'service_basis', 'acknowledged_at', 'prep_started_at', 'first_ready_at', 'ready_at', 'qty_started', 'qty_ready', 'needs_review', 'version', 'created_at', 'updated_at']);
    $prep('kitchen_work_item_events', ['work_item_id', 'event', 'actor_id', 'actor_type', 'created_at']);
    $prep('kitchen_service_lines', ['id', 'source_line_id', 'source_order_id', 'quinos_sales_id_at_send', 'service_mode', 'service_basis', 'workflow_version', 'qty_collected', 'qty_served', 'qty_direct', 'qty_returned', 'qty_released', 'qty_withdrawn', 'qty_settled_excess', 'needs_review', 'first_collected_at', 'last_event_at', 'version', 'created_at', 'updated_at']);
    $prep('kitchen_service_events', ['service_line_id', 'event', 'quantity', 'actor_staff_id', 'handler_staff_id', 'handler_basis', 'source_order_id', 'service_mode', 'workflow_version', 'request_id', 'created_at']);
    $prep('kitchen_terminal_clocks', ['terminal', 'method', 'sample_date', 'offset_min_seconds', 'offset_max_seconds', 'sample_count', 'upper_sample_count', 'measured_at', 'valid_from', 'created_at', 'updated_at']);
    $prep('kitchen_coverage_periods', ['stream', 'covered_from', 'covered_to', 'ended_reason', 'created_at', 'updated_at']);
    $prep('kitchen_exceptions', ['reference', 'origin', 'check_type', 'code', 'severity', 'fingerprint', 'title', 'status', 'observation_count', 'first_observed_at', 'last_observed_at', 'recurrence_count', 'recurrence_reviewed', 'quinos_sales_id', 'subject_at', 'incident_category', 'reported_at', 'version', 'created_at', 'updated_at']);
    $prep('kitchen_recovery_cases', ['id', 'reference', 'source_order_id', 'station_key', 'quinos_kitchen_order_id', 'quinos_sales_id_at_send', 'status', 'attempt_count', 'version', 'created_by', 'created_at', 'updated_at']);
    $prep('kitchen_recovery_attempts', ['case_id', 'reference', 'sequence', 'request_id', 'method', 'status', 'reason_code', 'reason_text', 'is_repeat', 'requires_review', 'evidence_hash', 'requested_by', 'requested_at', 'handed_off_at', 'receipt_reported_at', 'version', 'created_at', 'updated_at']);
    $put = fn (string $t, array $row) => $ins[$t]->execute($row);
    $ts = fn (int $u) => date('Y-m-d H:i:s', $u);

    $pdo->beginTransaction();
    foreach ([1 => 'HOT', 2 => 'BAR', 3 => 'PASTRY'] as $id => $code) {
        $put('kitchen_stations', [$id, $code, $code, 'preparation', 'active', $id, 1, 1, '2025-01-01 00:00:00', '2025-01-01 00:00:00']);
    }
    // 120 items: station(s) per item; 8 % prepared at two stations.
    $items = [];
    for ($i = 1; $i <= 120; $i++) {
        $st = $i % 10 < 5 ? [1] : ($i % 10 < 8 ? [2] : [3]);
        if ($i % 12 === 0) {
            $st = [1, 2];
        }
        $items[$i] = ['desc' => "Item {$i}", 'stations' => $st];
    }
    $id = ['bill' => 0, 'order' => 0, 'line' => 0, 'sales' => 0, 'work' => 0, 'svc' => 0, 'case' => 0, 'q' => 100000];
    $endDay = strtotime('2026-12-22 00:00:00');
    $startDay = $endDay - ($days - 1) * 86400;
    $streams = ['bills', 'sales_lines', 'kitchen_orders', 'kitchen_lines', 'activity_logs'];
    $rows = 0;
    for ($d = 0; $d < $days; $d++) {
        $day = $startDay + $d * 86400;
        $date = date('Y-m-d', $day);
        foreach (['POS1', 'POS2', 'POS3'] as $k => $term) {
            $put('kitchen_terminal_clocks', [$term, 'collector_bound', $date, $k * 2, $k * 2 + ($k === 2 ? 90 : 8), 40, 20, "{$date} 23:00:00", "{$date} 00:00:00", "{$date} 23:00:00", "{$date} 23:00:00"]);
        }
        foreach ($streams as $s) {
            // monitored 09:30-23:45, with a 20-minute gap on every 13th day
            if ($d % 13 === 0) {
                $put('kitchen_coverage_periods', [$s, $ts($day + 34200), $ts($day + 50400), 'quinos_unreachable', $ts($day + 34200), $ts($day + 34200)]);
                $put('kitchen_coverage_periods', [$s, $ts($day + 51600), $ts($day + 85500), 'collector_stopped', $ts($day + 51600), $ts($day + 51600)]);
            } else {
                $put('kitchen_coverage_periods', [$s, $ts($day + 34200), $ts($day + 85500), 'collector_stopped', $ts($day + 34200), $ts($day + 34200)]);
            }
        }
        $bills = [];
        for ($n = 0; $n < $perDay; $n++) {
            // send times: lunch and dinner peaks between 10:00 and 23:30
            $peak = mt_rand(0, 9) < 5 ? 12 * 3600 + mt_rand(0, 7200) : (mt_rand(0, 9) < 7 ? 18 * 3600 + mt_rand(0, 9000) : 10 * 3600 + mt_rand(0, 48600));
            $sendAt = $day + $peak;
            $new = $bills === [] || mt_rand(1, 100) <= 80;
            if ($new) {
                $bill = ++$id['bill'] + 500000;
                $bills[] = $bill;
                $put('kitchen_bill_snapshots', [$id['bill'], $bill, 'T' . mt_rand(1, 60), $ts($sendAt - 60), mt_rand(1, 400) === 1 ? 1 : 0, 1, 'present', $ts($sendAt - 55), $ts($sendAt + 3600), sha1((string) $bill), $ts($sendAt), $ts($sendAt)]);
            } else {
                $bill = $bills[array_rand($bills)];
            }
            $late = mt_rand(1, 200) === 1;
            $seen = $sendAt + ($late ? 1800 : mt_rand(2, 9));
            $order = ++$id['order'];
            $qOrder = ++$id['q'];
            $put('kitchen_source_orders', [$order, $qOrder, $bill, 'T1', mt_rand(1, 20) === 1 ? 'Take Away' : 'Dine In', $ts($sendAt), 0, 'present', $late ? 1 : 0, $ts($seen), $ts($seen), sha1("o{$order}"), $ts($seen), $ts($seen)]);
            $term = ['POS1', 'POS2', 'POS3'][mt_rand(0, 2)];
            $lines = mt_rand(1, 4);
            for ($k = 0; $k < $lines; $k++) {
                $itemId = mt_rand(1, 120);
                $it = $items[$itemId];
                $qty = mt_rand(1, 10) <= 7 ? 1 : mt_rand(2, 3);
                $void = mt_rand(1, 100) <= 4 ? min($qty, mt_rand(1, 2)) : 0;
                $active = $qty - $void;
                $line = ++$id['line'];
                $qLine = ++$id['q'];
                $put('kitchen_source_lines', [$line, $qLine, $qOrder, $order, null, $it['desc'], $qty, $ts($sendAt), 'present', $late ? 1 : 0, $ts($seen), $ts($seen), sha1("l{$line}"), $ts($seen), $ts($seen)]);
                $sales = ++$id['sales'];
                $put('kitchen_sales_line_snapshots', [$sales, ++$id['q'], $bill, $bill, $itemId, 0, $it['desc'], $qty, $void, $term, $ts($sendAt), 'present', 0, $ts($seen), $ts($seen), sha1("s{$sales}"), $ts($seen), $ts($seen)]);
                $put('kitchen_line_links', [$line, $sales, 'item', 1, mt_rand(1, 50) === 1 ? 'low' : 'high', 0, 1, 1, 'auto', $ts($seen), $ts($seen)]);
                $rows += 4;
                if (mt_rand(1, 10) === 1) {   // a modifier with its own kitchen line
                    $put('kitchen_source_lines', [++$id['line'], ++$id['q'], $qOrder, $order, $qLine, 'extra', 1, $ts($sendAt), 'present', 0, $ts($seen), $ts($seen), sha1("m{$id['line']}"), $ts($seen), $ts($seen)]);
                }
                if ($void > 0 && mt_rand(1, 2) === 1) {   // the void send Quinos adds
                    $put('kitchen_source_lines', [++$id['line'], ++$id['q'], $qOrder, $order, null, $it['desc'], -$void, $ts($sendAt + 300), 'present', 0, $ts($seen + 300), $ts($seen + 300), sha1("v{$id['line']}"), $ts($seen), $ts($seen)]);
                }
                $mode = mt_rand(1, 100) <= 92 ? 'full' : (mt_rand(1, 2) === 1 ? 'takeaway' : 'direct');
                $readyMax = null;
                $histDay = $d < intdiv($days, 13);   // the oldest ~month of 400 days: recorded before Phase 6B (no service workflow recorded)
                foreach ($it['stations'] as $sid) {
                    $ack = $seen + mt_rand(5, 240);
                    $prepAt = $ack + mt_rand(0, 60);
                    $first = $prepAt + mt_rand(120, 600);
                    $ready = $first + ($qty > 1 ? mt_rand(30, 240) : 0);
                    $open = $sendAt > $endDay + 86400 - 3600;   // the last hour stays open
                    $readyMax = max($readyMax ?? 0, $ready);
                    $work = ++$id['work'];
                    $put('kitchen_work_items', [$work, $line, $order, $sid, $sid, 'mapped', $ts($seen), mt_rand(1, 100) === 1 ? 'outside_coverage' : 'observed',
                        $open ? 'preparing' : 'ready', 'preparation', 'configured_at_creation', 'requirement', 'together', 'configured_at_creation',
                        $histDay ? null : $mode, $histDay ? null : 'configured_at_creation', $ts($ack), $ts($prepAt), $open ? null : $ts($first), $open ? null : $ts($ready),
                        $qty, $open ? 0 : $qty, 0, 1, $ts($seen), $ts($seen)]);
                    if (mt_rand(1, 200) === 1) {
                        $put('kitchen_work_item_events', [$work, 'reopened', 1, 'staff', $ts($ready + 30)]);
                    }
                    $rows++;
                }
                if ($histDay || $active <= 0 || $readyMax === null || $sendAt > $endDay + 86400 - 3600) {
                    continue;
                }
                $svc = ++$id['svc'];
                $c = ['collected' => 0, 'served' => 0, 'direct' => 0, 'returned' => 0];
                $ev = [];
                $at = $readyMax + mt_rand(20, 400);
                if ($mode === 'direct') {
                    $ev[] = ['served_direct', $active, $at];
                    $c['direct'] = $active;
                } else {
                    $ev[] = ['collected', $active, $at];
                    $c['collected'] = $active;
                    if ($mode === 'full' && mt_rand(1, 50) === 1) {
                        $ev[] = ['returned', 1, $at + 60];
                        $c['returned'] = 1;
                        $ev[] = ['return_withdrawn', 1, $at + 120];
                        if ($active > 1) {
                            $ev[] = ['served', $active - 1, $at + 180];
                            $c['served'] = $active - 1;
                        }
                    } else {
                        $ev[] = [$mode === 'takeaway' ? 'handed_over' : 'served', $active, $at + mt_rand(30, 300)];
                        $c['served'] = $active;
                    }
                }
                $put('kitchen_service_lines', [$svc, $line, $order, $bill, $mode, 'configured_at_creation', 1, $c['collected'], $c['served'], $c['direct'], $c['returned'], 0,
                    $c['returned'], 0, 0, $mode === 'direct' ? null : $ts($at), $ts(end($ev)[2]), count($ev), $ts($at), $ts($at)]);
                foreach ($ev as $j => [$e, $q, $when]) {
                    $put('kitchen_service_events', [$svc, $e, $q, 1, 1, mt_rand(1, 10) === 1 ? 'selected_on_shared_screen' : 'self_reported', $order, $mode, 1, "b{$svc}-{$j}", $ts($when)]);
                }
                $rows += 1 + count($ev);
            }
            if (mt_rand(1, 250) === 1) {
                $case = ++$id['case'];
                $put('kitchen_recovery_cases', [$case, "RCV-{$case}", $order, 1, $qOrder, $bill, 'closed', 1, 1, 1, $ts($seen + 600), $ts($seen + 600)]);
                $put('kitchen_recovery_attempts', [$case, "RCV-{$case}-01", 1, "rq{$case}", 'portal_ticket', 'closed', 'missing_ticket', 'Paper ticket not received', 0, 0, sha1("c{$case}"), 1,
                    $ts($seen + 600), $ts($seen + 700), mt_rand(1, 3) > 1 ? $ts($seen + 900) : null, 1, $ts($seen + 600), $ts($seen + 600)]);
            }
        }
        for ($e = 0; $e < 5; $e++) {
            $bill = $bills[array_rand($bills)];
            $at = $day + 36000 + $e * 3600;
            $put('kitchen_exceptions', ['KEX-' . (++$id['q']), 'integrity_check', 'transaction', ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_QUANTITY_MISMATCH', 'WF_ACK_OVERDUE', 'TXN_LINK_LOW_CONFIDENCE', 'TXN_VOID_AFTER_SEND'][$e],
                'warning', 'fp-' . $id['q'], 'x', $d < $days - 3 ? 'resolved' : 'open', 1, $ts($at), $ts($at), mt_rand(1, 10) === 1 ? 1 : 0, 1, $bill, $ts($at), null, null, 1, $ts($at), $ts($at)]);
        }
        if ($d % 3 === 0) {
            $put('kitchen_exceptions', ['KIN-' . (++$id['q']), 'manual', 'incident', 'INCIDENT_PAPER_TICKET_MISSING', 'review', 'fp-' . $id['q'], 'x', 'resolved', 1, $ts($day + 50000), $ts($day + 50000), 0, 1, null,
                $ts($day + 50000), 'paper_ticket_missing', $ts($day + 50000), 1, $ts($day + 50000), $ts($day + 50000)]);
        }
        if ($d % 20 === 19) {
            $pdo->commit();
            $pdo->beginTransaction();
            fwrite(STDERR, sprintf("day %d/%d, %d rows, %.0f s\n", $d + 1, $days, $rows, microtime(true) - $t0));
        }
    }
    foreach ($streams as $s) {
        $db->table('kitchen_collector_state')->insert(['stream' => $s, 'last_success_at' => $ts($endDay + 85500), 'created_at' => $ts($endDay), 'updated_at' => $ts($endDay)]);
    }
    $pdo->commit();
    $counts = [];
    foreach (['kitchen_source_orders', 'kitchen_source_lines', 'kitchen_sales_line_snapshots', 'kitchen_line_links', 'kitchen_work_items', 'kitchen_service_lines',
        'kitchen_service_events', 'kitchen_exceptions', 'kitchen_coverage_periods', 'kitchen_terminal_clocks', 'kitchen_recovery_attempts'] as $t) {
        $counts[$t] = $db->table($t)->count();
    }
    echo json_encode(['days' => $days, 'sends_per_day' => $perDay, 'first_day' => date('Y-m-d', $startDay), 'last_day' => date('Y-m-d', $endDay),
        'seconds' => round(microtime(true) - $t0, 1), 'file_bytes' => filesize($file), 'rows' => $counts], JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$last = '2026-12-22';
if ($mode === 'explain') {
    $from = '2026-11-23 00:00:00';
    $to = '2026-12-23 00:00:00';
    $plans = [
        'cohort sends' => ["SELECT id FROM kitchen_source_orders WHERE source_created_at >= ? AND source_created_at < ? AND first_seen_at <= ? ORDER BY id", [$from, $to, $to]],
        'work items of sends' => ['SELECT * FROM kitchen_work_items WHERE source_order_id IN (1,2,3)', []],
        'service events of lines' => ['SELECT * FROM kitchen_service_events WHERE service_line_id IN (1,2,3) AND created_at <= ? ORDER BY id', [$to]],
        'activity acknowledgements' => ['SELECT station_key, COUNT(*) FROM kitchen_work_items WHERE acknowledged_at >= ? AND acknowledged_at < ? GROUP BY station_key', [$from, $to]],
        'activity full readiness' => ['SELECT station_key, COUNT(*) FROM kitchen_work_items WHERE ready_at >= ? AND ready_at < ? GROUP BY station_key', [$from, $to]],
        'activity service events' => ['SELECT service_line_id, event, SUM(quantity) FROM kitchen_service_events WHERE created_at >= ? AND created_at < ? GROUP BY service_line_id, event', [$from, $to]],
        'exceptions first observed' => ['SELECT COUNT(*) FROM kitchen_exceptions WHERE first_observed_at >= ? AND first_observed_at < ?', [$from, $to]],
        'incidents reported' => ["SELECT incident_category, COUNT(*) FROM kitchen_exceptions WHERE origin = 'manual' AND reported_at >= ? AND reported_at < ? GROUP BY incident_category", [$from, $to]],
        'recovery requested' => ['SELECT COUNT(*) FROM kitchen_recovery_attempts WHERE requested_at >= ? AND requested_at < ?', [$from, $to]],
    ];
    foreach ($plans as $name => [$sql, $b]) {
        echo str_pad($name, 28), implode(' | ', array_map(fn ($r) => $r->detail, $db->select('EXPLAIN QUERY PLAN ' . $sql, $b))), "\n";
    }
    exit(0);
}

$out = $argv[3] ?? '';
$windows = array_map('intval', explode(',', $argv[4] ?? '1,7,30,90,400'));
$repeats = (int) ($argv[5] ?? 3);
$queries = 0;
DB::listen(function ($q) use (&$queries) {
    if ($q->connectionName !== 'kbench') {
        fwrite(STDERR, "unexpected connection {$q->connectionName}\n");
        exit(2);
    }
    $queries++;
});
$asOf = '2026-12-23 06:00:00';
$result = ['as_of' => $asOf, 'php' => PHP_VERSION, 'driver' => 'sqlite (file)', 'repeats' => $repeats, 'windows' => []];
foreach ($windows as $days) {
    $first = date('Y-m-d', strtotime($last) - ($days - 1) * 86400);
    $row = ['days' => $days, 'first' => $first, 'last' => $last];
    foreach (['cohort', 'oversight', 'activity'] as $calc) {
        $times = [];
        $peak = 0;
        $q = 0;
        $summary = null;
        for ($i = 0; $i < $repeats; $i++) {
            gc_collect_cycles();
            $base = memory_get_usage();
            memory_reset_peak_usage();
            $q0 = $queries;
            $t = hrtime(true);
            $m = new KitchenMetrics(new AnalyticsDataset(500));
            $w = AnalyticsWindow::days($first, $last, $calc === 'activity' ? AnalyticsWindow::ACTIVITY : AnalyticsWindow::COHORT, $asOf);
            $r = $m->{$calc}($w);
            $times[] = (hrtime(true) - $t) / 1e6;
            $peak = max($peak, memory_get_peak_usage() - $base);
            $q = $queries - $q0;
            if ($calc === 'cohort') {
                $summary = ['sends' => $r['volume']['V2_sends'], 'order_lines' => $r['volume']['V3_order_lines'], 'checks' => $r['checks'],
                    'T2_n' => $r['time']['T2']['n'], 'T12_n' => $r['time']['T12']['n'], 'T12_median' => $r['time']['T12']['median'], 'json_bytes' => strlen(json_encode($r))];
            }
            unset($r, $m);
        }
        sort($times);
        $row[$calc] = ['median_ms' => round($times[intdiv(count($times), 2)], 1), 'min_ms' => round($times[0], 1), 'queries' => $q, 'peak_mem_mb' => round($peak / 1048576, 1)] + ($summary ?? []);
    }
    $result['windows'][] = $row;
    fwrite(STDERR, json_encode($row) . "\n");
}
file_put_contents($out, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
