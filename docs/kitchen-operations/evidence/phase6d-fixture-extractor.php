<?php
/*
 * Phase 6D reliability acceptance: extract anonymised regression fixtures for the Christmas Eve 2026 failure patterns from
 * the LOCAL Quinos copy (db_gundaling, read-only session). The application database is not opened.
 *
 * Usage (from any folder): php docs/kitchen-operations/evidence/phase6d-fixture-extractor.php <out-dir>
 * then copy the JSON files into tests/Fixtures/kitchen-real/ (the script writes nothing else).
 *
 * Output: the format of phase6c2c-fixture-extractor.php (replayed by tests/Support/KitchenRealFixture.php), in catch-up
 * form, which is how 24 Dec was validated: the collector reads once at the window start (configuration and
 * coverage), is down while the day happens, and catches up afterwards. Rows are inserted in their final Quinos state
 * at their created time (never before their bill), so transfers, splits and merges are met as Quinos left them.
 *
 * Fixtures:
 *  - xmas-eve-transfers  16 bills, closed under "same description, same origin second" (split parts keep the original
 *                        line's created time) and under the kitchen-record links and bill relations of the isolated 24 Dec
 *                        validation copy, including the bills of its unlogged-move candidates (so every kitchen record and its sales line are both inside): the Hot Tea Markisa split (186148 -> 186159 -> 186207 / 186166), the
 *                        Tasak Telu split (186166 -> new bill -> 186173 -> 186176), the Singkong Goreng split
 *                        (186192 -> 186181 / 186198 -> 186201), the gelato moves 186190 / 186168 -> 186181 (same-table
 *                        transfers, modifiers T.Skip and flavours) and a "Join table" row.
 *  - xmas-eve-186154     the genuine incident: two gelato lines and their modifiers saved by the cashier terminal without a
 *                        kitchen send, then paid.
 *  - xmas-eve-orphans    two sales lines Quinos holds without a bill (sales_id NULL, written 0 here: the synthetic schema
 *                        has no NULL, and the collector stores both as 0), re-keyed on bill 186151 and sent 40 s later.
 *
 * Anonymisation (as phase6c2c): staff and customer names never selected (employee ids -> 7, sentBy -> "Staff");
 * " by <name>" endings -> " by Staff"; other free-text remarks -> "remark <n>"; terminal host names -> CASHIER-1 /
 * BACKOFFICE-1 / TERMINAL-n (POS names "orderN" kept); invoice ids and prices not selected.
 */
$out = rtrim(str_replace('\\', '/', $argv[1] ?? ''), '/');
if ($out === '' || ! is_dir($out)) exit("usage: php phase6d-fixture-extractor.php <existing out-dir>\n");
chdir('F:/aab/app/gfs-dashboard-laravel');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
if (app()->environment('production')) exit("refused\n");
$q = DB::connection('reports_mysql');
if ($q->selectOne('SELECT DATABASE() d')->d !== 'db_gundaling' || ! in_array(config('database.connections.reports_mysql.host'), ['127.0.0.1', 'localhost'], true)) exit("refused: reports_mysql\n");
$q->statement('SET SESSION TRANSACTION READ ONLY');
$q->listen(function ($e) { if (! preg_match('/^\s*(SELECT|SHOW|SET\s+SESSION)\b/i', $e->sql)) { fwrite(STDERR, "refused statement\n"); exit(2); } });
$rows = fn ($sql, $b = []) => array_map(fn ($r) => (array) $r, $q->select($sql, $b));
$in = fn (array $ids) => implode(',', array_map('intval', $ids ?: [0]));

$sets = [
    'xmas-eve-transfers' => ['bills' => [186148, 186159, 186166, 186168, 186173, 186176, 186181, 186184, 186190, 186192, 186198, 186199, 186200, 186201, 186203, 186207], 'lines' => [],
        'from' => '2026-12-24 11:25:00',
        'about' => 'Christmas Eve 2026 transfers between bills, mostly at the same table: item transfers by text (to SalesID / TBL), quantity splits whose parts keep the original line\'s time and terminal, a split to a new bill followed by an item transfer, gelato lines with T.Skip and flavour modifiers moved to another bill at the same table, and a "Join table" row. Every kitchen record has its sales lines; none is missing.'],
    'xmas-eve-186154' => ['bills' => [186154], 'lines' => [], 'from' => '2026-12-24 11:40:00',
        'about' => 'Christmas Eve 2026: the cashier terminal saved two gelato lines (each with flavour and T.Skip modifiers) at 12:46 without a kitchen send; earlier lines on the bill were sent from order3. Two missing kitchen records, one bill incident. The operational cause is not established.'],
    'xmas-eve-orphans' => ['bills' => [186151], 'lines' => [1409201, 1409203], 'from' => '2026-12-24 11:30:00',
        'about' => 'Christmas Eve 2026: two lines held by Quinos without a bill (sales_id NULL) on order3; the same items were entered again on bill 186151 and sent 40 s later. The bill-less lines are not missing kitchen sends.'],
];

$printers = $rows('SELECT id, name, code, active+0 active, kitchenDisplay+0 kitchenDisplay, expo+0 expo, orderNo+0 orderNo, labelPrinter+0 labelPrinter FROM tbl_printers ORDER BY id');
$terms = ['DESKTOP-5UKMNV6' => 'CASHIER-1', 'DESKTOP-5II0SE4' => 'BACKOFFICE-1'];
$term = function (?string $t) use (&$terms) {
    if ($t === null || $t === '') return $t;
    if (preg_match('/^order\d+$/i', $t)) return $t;
    return $terms[$t] ??= 'TERMINAL-' . (count($terms) - 1);
};
$remarks = [];
$mask = function (?string $s) use (&$remarks) {
    if ($s === null || trim($s) === '') return $s;
    if (preg_match('/^(TRNS FROM |Trans from |Transfer from )/i', $s)) return preg_replace('/\s*by\s.*$/is', ' by Staff', $s);
    return $remarks[$s] ??= 'remark ' . (count($remarks) + 1);
};
$act = fn (string $d) => preg_replace('/ by .*$/s', ' by Staff', $d);

foreach ($sets as $name => $set) {
    $bills = $rows('SELECT id, closed+0 closed, voidCheck+0 voidCheck, voidReason, version, tableName, type, pax, created, createdAt, date FROM tbl_sales WHERE id IN (' . $in($set['bills']) . ') ORDER BY id');
    $sales = $rows('SELECT id, sales_id, item_id, parent_id, type, quantity, voidQuantity, voidReason, voidTime, remark, arRemark, department, description, created, createdAt FROM tbl_sales_lines WHERE sales_id IN (' . $in($set['bills']) . ') OR id IN (' . $in($set['lines']) . ') ORDER BY id');
    $sales = array_merge($sales, $rows('SELECT id, sales_id, item_id, parent_id, type, quantity, voidQuantity, voidReason, voidTime, remark, arRemark, department, description, created, createdAt FROM tbl_sales_lines WHERE parent_id IN (' . $in($set['lines']) . ') AND id NOT IN (' . $in(array_column($sales, 'id')) . ') ORDER BY id'));
    $korders = $rows('SELECT id, bumped+0 bumped, bumpedTime, created, orderNo, pax, salesId, station, tableName, type FROM tbl_kitchen_orders WHERE salesId IN (' . $in($set['bills']) . ') ORDER BY id');
    $klines = $rows('SELECT id, kitchen_order_id, parent_id, comboTitle+0 comboTitle, completed, created, description, display, modifiers, quantity, printerName, station, idx FROM tbl_kitchen_order_lines WHERE kitchen_order_id IN (' . $in(array_column($korders, 'id')) . ') ORDER BY id');
    $to = '2026-12-24 23:59:59';
    $acts = $rows("SELECT id, date, description, salesId, location, type FROM tbl_activity_logs WHERE date BETWEEN ? AND ? AND (salesId IN (" . $in($set['bills']) . ") OR description LIKE 'SAVE / UPDATE:%') ORDER BY id", [$set['from'], $to]);
    $itemIds = array_values(array_unique(array_filter(array_map(fn ($s) => (int) $s['item_id'], $sales))));
    $items = $rows('SELECT id, name, code, active+0 active, sales+0 sales, modifier+0 modifier, combo+0 combo, category_id, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id FROM tbl_items WHERE id IN (' . $in($itemIds) . ') ORDER BY id');
    $cats = $rows('SELECT id, code, name FROM tbl_categories WHERE id IN (' . $in(array_column($items, 'category_id')) . ')');
    $termNames = array_unique(array_filter(array_merge(array_column($sales, 'createdAt'), array_column($bills, 'createdAt'), array_column($acts, 'location'))));
    $stations = $rows('SELECT id, name, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id, checkerPrinter_id FROM tbl_stations WHERE name IN (' . implode(',', array_map(fn ($t) => $q->getPdo()->quote($t), $termNames ?: [''])) . ')');

    $ev = [];
    $add = function (string $at, int $prio, string $op, string $table, array $data) use (&$ev) { $ev[] = ['at' => $at, 'prio' => $prio, 'op' => $op, 'table' => $table] + $data; };
    $billAt = array_column($bills, 'created', 'id');
    foreach ($bills as $b) {
        $b['createdAt'] = $term($b['createdAt']);
        $add($b['created'], 1, 'insert', 'tbl_sales', ['row' => $b]);
    }
    foreach ($sales as $s) {
        $row = $s; $row['sales_id'] = (int) ($s['sales_id'] ?? 0); $row['createdAt'] = $term($s['createdAt']); $row['employee_id'] = 7;
        $row['remark'] = $mask($s['remark']); $row['arRemark'] = $mask($s['arRemark']);
        $add(max($s['created'], $billAt[$row['sales_id']] ?? $s['created']), 2, 'insert', 'tbl_sales_lines', ['row' => $row]);
    }
    foreach ($korders as $o) { $o['employee_id'] = 7; $o['customerName'] = null; $add($o['created'], 3, 'insert', 'tbl_kitchen_orders', ['row' => $o]); }
    foreach ($klines as $l) { $l['employee_id'] = 7; $l['sentBy'] = 'Staff'; $add($l['created'], 4, 'insert', 'tbl_kitchen_order_lines', ['row' => $l]); }
    foreach ($acts as $x) { $x['salesId'] ??= 0; $x['employee_id'] = 7; $x['location'] = $term($x['location']); $x['description'] = $act($x['description']); $add($x['date'], 5, 'insert', 'tbl_activity_logs', ['row' => $x]); }
    usort($ev, fn ($x, $y) => [$x['at'], $x['prio']] <=> [$y['at'], $y['prio']]);
    $ev = array_map(function ($e) { unset($e['prio']); return $e; }, $ev);
    // catch-up: one read at the start, down until a minute after the last event, then cycles past the 300 s grace
    $last = end($ev)['at'];
    $downTo = date('Y-m-d H:i:s', strtotime($last) + 60);
    $windowTo = date('Y-m-d H:i:s', strtotime($downTo) + 480);

    foreach ($stations as &$st) $st['name'] = $term($st['name']); unset($st);
    $cfgPrinters = array_map(function ($p) { unset($p['code']); return $p; }, $printers);
    $cfgItems = array_map(function ($i) { unset($i['code']); return $i; }, $items);
    $doc = ['fixture' => $name, 'about' => $set['about'],
        'source' => 'Local Quinos copy (db_gundaling, imported 24 Dec 2026), read-only; configuration as Quinos holds it. Extracted by docs/kitchen-operations/evidence/phase6d-fixture-extractor.php.',
        'anonymised' => 'Staff names, customer names and invoice ids not included; employee ids set to 7; "by <name>" -> "by Staff"; other remarks replaced by "remark n"; terminal host names replaced. Prices not included.',
        'window' => ['from' => $set['from'], 'to' => $windowTo], 'replay_step' => 60,
        'collector_down' => [date('Y-m-d H:i:s', strtotime($set['from']) + 30), $downTo],
        'config' => ['printers' => $cfgPrinters, 'items' => $cfgItems, 'categories' => $cats, 'stations' => $stations],
        'events' => $ev];
    file_put_contents("$out/$name.json", json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    printf("%-20s bills %d, sales %d, kitchen %d/%d, activity %d, events %d\n", $name, count($bills), count($sales), count($korders), count($klines), count($acts), count($ev));
}
echo 'remarks replaced: ', count($remarks), '; terminals: ', json_encode(array_values($terms)), "\n";
