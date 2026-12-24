<?php
/*
 * Phase 6C.2C: extract anonymised regression fixtures from the LOCAL Quinos copy (db_gundaling, read-only session)
 * and the collector's last configuration snapshot in the local application database (read-only session).
 *
 * Usage (from any folder): php docs/kitchen-operations/evidence/phase6c2c-fixture-extractor.php <out-dir>
 * then copy the JSON files into tests/Fixtures/kitchen-real/ (the script writes nothing else).
 *
 * Output: one JSON file per fixture: the configuration at the fixture's start and a time-ordered event script
 * (insert / update of Quinos rows), replayed by tests/Support/KitchenRealFixture.php.
 *
 * Timing rules (the same as the Phase 6C.2A replay):
 *  - a sales line is inserted when it was saved: the kitchen send it belongs to (paired by bill at send, trimmed
 *    description, created at most 5 s after the line), else the next send on the bill within 900 s, else 20 s later;
 *  - a sales line sent on another bill (logged transfer) starts there and moves at the transfer's log time;
 *  - kitchen orders and lines at their created time; activity rows at their date;
 *  - printer and item changes at the first Back Office save that names them (ConfigChangeLog labels);
 *  - a bill is closed (final row values) at its last payment line.
 *
 * Anonymisation: staff names never selected (employee ids -> 7, sentBy -> "Staff"); customerName never selected;
 * " by <name>" endings in remarks and activity text -> " by Staff"; other free-text remarks -> "remark <n>";
 * terminal host names -> CASHIER-1 / BACKOFFICE-1 / TERMINAL-n (POS names "orderN" kept); invoice ids dropped.
 * Prices and amounts are not selected (activity text such as "Print guest check with total of ..." is kept).
 */
$out = rtrim(str_replace('\\', '/', $argv[1] ?? ''), '/');
if ($out === '' || ! is_dir($out)) exit("usage: php phase6c2c-fixture-extractor.php <existing out-dir>\n");
chdir('F:/aab/app/gfs-dashboard-laravel');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
if (app()->environment('production')) exit("refused\n");
$q = DB::connection('reports_mysql'); $a = DB::connection('mysql');
foreach ([[$q, 'reports_mysql', 'db_gundaling'], [$a, 'mysql', 'db_gfs_dashboard']] as [$c, $n, $db]) {
    if ($c->selectOne('SELECT DATABASE() d')->d !== $db || ! in_array(config("database.connections.$n.host"), ['127.0.0.1', 'localhost'], true)) exit("refused: $n\n");
    $c->statement('SET SESSION TRANSACTION READ ONLY');
}
$rows = fn ($c, $sql, $b = []) => array_map(fn ($r) => (array) $r, $c->select($sql, $b));
$in = fn (array $ids) => implode(',', array_map('intval', $ids ?: [0]));

$sets = [
    'bill-186108' => ['bills' => [186108], 'from' => '2026-12-23 13:50:00', 'to' => '2026-12-23 15:05:00',
        'about' => 'Terminal order4 saved 10 lines (7 routed to a Kitchen Display printer) without any kitchen record; later sends on the same bill were written (vendor report 2026-12-23).'],
    'bill-186094' => ['bills' => [186094], 'from' => '2026-12-23 13:02:00', 'to' => '2026-12-23 14:21:00',
        'about' => 'Terminal order3 saved Avocado Mouse and Sliced Pineapple Cake without a kitchen record; four earlier sends and a table change were normal (vendor report 2026-12-23).'],
    'bill-186101' => ['bills' => [186101, 186102], 'from' => '2026-12-23 12:40:00', 'to' => '2026-12-23 16:00:00', 'items_changed' => [101], 'step' => 120,
        'about' => 'Take Away Food sent on bill 186102 (table HALL C04) and moved to bill 186101 by a logged transfer; with another Take Away Food on each bill. All three kitchen records belong to sales lines; nothing is missing. Starts before the 12:44 Back Office change of Take Away Food, so the collector knows its previous routing.'],
    'terminal-cache' => ['bills' => [186105, 186110], 'from' => '2026-12-23 12:40:00', 'to' => '2026-12-23 14:20:00', 'items_changed' => [101],
        'about' => 'Back Office removed the asian and Western printers from Take Away Food at 12:44:24; the terminals kept sending it to KITCHEN PRINTER + asian printer (their cached configuration).'],
    'outage-config-change' => ['bills' => [186062, 186067, 186072, 186073], 'from' => '2026-12-22 17:40:00', 'to' => '2026-12-23 10:50:00', 'down' => ['2026-12-22 17:50:00', '2026-12-23 10:46:00'],
        'printers_changed' => true,
        'about' => 'Collector down from 22 Dec 17:50 to 23 Dec 10:46. Inside the outage the Back Office switched the Kitchen Display flag on for five printers (23:03) and saved some items; only the asian printer produced kitchen records before that.'],
];

// Configuration the collector last observed (22 Dec 15:07): initial values for anything changed since.
$snapItems = []; foreach ($rows($a, 'SELECT quinos_item_id id, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id FROM kitchen_item_routing_snapshots WHERE observed_to IS NULL') as $r) $snapItems[(int) $r['id']] = $r;
$snapPrinters = []; foreach ($rows($a, 'SELECT quinos_printer_id id, kitchen_display, active FROM kitchen_printer_snapshots WHERE observed_to IS NULL') as $r) $snapPrinters[(int) $r['id']] = $r;

$printers = $rows($q, 'SELECT id, name, code, active+0 active, kitchenDisplay+0 kitchenDisplay, expo+0 expo, orderNo+0 orderNo, labelPrinter+0 labelPrinter FROM tbl_printers ORDER BY id');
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
$label = fn (array $r) => ($r['code'] === null || $r['code'] === '' || $r['code'] === $r['name']) ? $r['name'] : $r['name'] . '-' . $r['code'];

foreach ($sets as $name => $set) {
    $bills = $rows($q, 'SELECT id, closed+0 closed, voidCheck+0 voidCheck, voidReason, version, tableName, type, pax, created, createdAt, date FROM tbl_sales WHERE id IN (' . $in($set['bills']) . ') ORDER BY id');
    $sales = $rows($q, 'SELECT id, sales_id, item_id, parent_id, type, quantity, voidQuantity, voidReason, voidTime, remark, arRemark, department, description, created, createdAt FROM tbl_sales_lines WHERE sales_id IN (' . $in($set['bills']) . ') ORDER BY id');
    $korders = $rows($q, 'SELECT id, bumped+0 bumped, bumpedTime, created, orderNo, pax, salesId, station, tableName, type FROM tbl_kitchen_orders WHERE salesId IN (' . $in($set['bills']) . ') ORDER BY id');
    $klines = $rows($q, 'SELECT id, kitchen_order_id, parent_id, comboTitle+0 comboTitle, completed, created, description, display, modifiers, quantity, printerName, station, idx FROM tbl_kitchen_order_lines WHERE kitchen_order_id IN (' . $in(array_column($korders, 'id')) . ') ORDER BY id');
    $acts = $rows($q, "SELECT id, date, description, salesId, location, type FROM tbl_activity_logs WHERE date BETWEEN ? AND ? AND (salesId IN (" . $in($set['bills']) . ") OR description LIKE 'SAVE / UPDATE:%' OR description LIKE 'SAVE com.quinos%' OR description LIKE 'OPEN : %' OR description = 'LOGIN to Back Office') ORDER BY id", [$set['from'], $set['to']]);
    $itemIds = array_values(array_unique(array_filter(array_map(fn ($s) => (int) $s['item_id'], $sales))));
    $items = $rows($q, 'SELECT id, name, code, active+0 active, sales+0 sales, modifier+0 modifier, combo+0 combo, category_id, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id FROM tbl_items WHERE id IN (' . $in($itemIds) . ') ORDER BY id');
    $cats = $rows($q, 'SELECT id, code, name FROM tbl_categories WHERE id IN (' . $in(array_column($items, 'category_id')) . ')');
    $termNames = array_unique(array_filter(array_merge(array_column($sales, 'createdAt'), array_column($bills, 'createdAt'), array_column($acts, 'location'))));
    $stations = $rows($q, 'SELECT id, name, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id, checkerPrinter_id FROM tbl_stations WHERE name IN (' . implode(',', array_map(fn ($t) => $q->getPdo()->quote($t), $termNames ?: [''])) . ')');

    $ev = [];
    $add = function (string $at, int $prio, string $op, string $table, array $data) use (&$ev) { $ev[] = ['at' => $at, 'prio' => $prio, 'op' => $op, 'table' => $table] + $data; };

    // Configuration at the start; Back Office saves change it at their logged time.
    $saves = [];
    foreach ($acts as $x) if (str_starts_with($x['description'], 'SAVE / UPDATE: ')) $saves[] = [$x['date'], substr($x['description'], 15)];
    $firstSave = function (string $l) use ($saves) { foreach ($saves as [$at, $n]) if ($n === $l) return $at; return null; };
    $cfgPrinters = [];
    foreach ($printers as $p) {
        $row = $p; unset($row['code']);
        $s = $snapPrinters[(int) $p['id']] ?? null;
        if (! empty($set['printers_changed']) && $s !== null && ((int) $s['kitchen_display'] !== (int) $p['kitchenDisplay'] || (int) $s['active'] !== (int) $p['active'])) {
            $at = $firstSave($label($p));
            if ($at === null) exit("no save for printer {$p['id']}\n");
            $row['kitchenDisplay'] = (int) $s['kitchen_display']; $row['active'] = (int) $s['active'];
            $add($at, 0, 'update', 'tbl_printers', ['id' => (int) $p['id'], 'set' => ['kitchenDisplay' => (int) $p['kitchenDisplay'], 'active' => (int) $p['active']]]);
        }
        $cfgPrinters[] = $row;
    }
    $pcols = ['printer1_id', 'printer2_id', 'printer3_id', 'printer4_id', 'printer5_id', 'printer6_id'];
    $cfgItems = [];
    foreach ($items as $it) {
        $row = $it; unset($row['code']);
        if (in_array((int) $it['id'], $set['items_changed'] ?? [], true)) {
            $s = $snapItems[(int) $it['id']];
            $at = $firstSave($label($it));
            if ($at === null) exit("no save for item {$it['id']}\n");
            foreach ($pcols as $c) $row[$c] = $s[$c];
            $add($at, 0, 'update', 'tbl_items', ['id' => (int) $it['id'], 'set' => array_intersect_key($it, array_flip($pcols))]);
        }
        $cfgItems[] = $row;
    }

    // Pair kitchen lines to sales lines (bill at send, trimmed description, saved at most 5 s after) for timing only.
    $korder = array_column($korders, null, 'id');
    $pairOf = []; $used = [];
    foreach ($klines as $k) {
        $bill = (int) $korder[(int) $k['kitchen_order_id']]['salesId']; $best = null;
        foreach ($sales as $s) {
            if (isset($used[$s['id']]) || (int) $s['type'] !== 1 || trim((string) $s['description']) !== trim((string) $k['description'])) continue;
            if ($s['created'] > date('Y-m-d H:i:s', strtotime($k['created']) + 5)) continue;
            if (strtotime($k['created']) - strtotime($s['created']) > 900) continue;
            $sameBill = (int) $s['sales_id'] === $bill;
            $moved = false;
            if (! $sameBill) foreach ($acts as $x) if ((int) $x['salesId'] === $bill && str_starts_with($x['description'], 'Transfer') && str_contains($x['description'], ' ' . trim($s['description']) . ' ') && $x['date'] >= $k['created']) $moved = true;
            if (! $sameBill && ! $moved) continue;
            if ($best === null || $s['created'] > $best['created']) $best = $s + ['_bill' => $bill];
        }
        if ($best) { $pairOf[(int) $best['id']] = $k + ['_bill' => $best['_bill']]; $used[$best['id']] = true; }
    }
    $kByBill = []; foreach ($korders as $o) $kByBill[(int) $o['salesId']][] = $o['created']; foreach ($kByBill as &$l) sort($l); unset($l);

    $closeAt = []; foreach ($sales as $s) if ((int) $s['type'] === 3) $closeAt[(int) $s['sales_id']] = max($closeAt[(int) $s['sales_id']] ?? '0', $s['created']);
    $firstTable = [];
    foreach ($acts as $x) if ((int) $x['salesId'] > 0 && preg_match('/^Change table from (.*?) to (.+)$/', $x['description'], $m)) {
        $firstTable[(int) $x['salesId']] ??= $m[1];
        $add($x['date'], 5, 'update', 'tbl_sales', ['id' => (int) $x['salesId'], 'set' => ['tableName' => $m[2]], 'bump_version' => true]);
    }
    foreach ($bills as $b) {
        $id = (int) $b['id'];
        $open = $b; $open['closed'] = 0; $open['voidCheck'] = 0; $open['voidReason'] = null; $open['version'] = 1; $open['createdAt'] = $term($b['createdAt']);
        if (($firstTable[$id] ?? '') !== '') $open['tableName'] = $firstTable[$id];
        $add($b['created'], 1, 'insert', 'tbl_sales', ['row' => $open]);
        $add($closeAt[$id] ?? $set['to'], 6, 'update', 'tbl_sales', ['id' => $id, 'set' => ['closed' => (int) $b['closed'], 'voidCheck' => (int) $b['voidCheck'], 'voidReason' => $b['voidReason'],
            'version' => (int) $b['version'], 'tableName' => $b['tableName']]]);
    }
    foreach ($sales as $s) {
        $sid = (int) $s['id'];
        $row = $s; $row['createdAt'] = $term($s['createdAt']); $row['employee_id'] = 7; $row['remark'] = $mask($s['remark']); $row['arRemark'] = $mask($s['arRemark']);
        if (isset($pairOf[$sid])) { $at = $pairOf[$sid]['created']; $initial = $pairOf[$sid]['_bill']; }
        else {
            $initial = (int) $s['sales_id']; $at = null;
            foreach ($kByBill[$initial] ?? [] as $t) if ($t >= $s['created'] && strtotime($t) - strtotime($s['created']) <= 900) { $at = $t; break; }
            $at ??= date('Y-m-d H:i:s', strtotime($s['created']) + 20);
        }
        if ($initial !== (int) $s['sales_id']) {
            $moveAt = null;
            foreach ($acts as $x) if ((int) $x['salesId'] === $initial && str_starts_with($x['description'], 'Transfer') && str_contains($x['description'], ' ' . trim($s['description']) . ' ') && $x['date'] >= $at) { $moveAt = $x['date']; break; }
            if ($moveAt === null) exit("no transfer for $sid\n");
            $add($moveAt, 5, 'update', 'tbl_sales_lines', ['id' => $sid, 'set' => ['sales_id' => (int) $s['sales_id'], 'arRemark' => $row['arRemark']], 'bump_bills' => [$initial, (int) $s['sales_id']]]);
            $row['sales_id'] = $initial; $row['arRemark'] = null;
        }
        $add($at, 2, 'insert', 'tbl_sales_lines', ['row' => $row, 'bump_bills' => [(int) $row['sales_id']]]);
    }
    foreach ($korders as $o) { $o['employee_id'] = 7; $o['customerName'] = null; $add($o['created'], 3, 'insert', 'tbl_kitchen_orders', ['row' => $o]); }
    foreach ($klines as $l) { $l['employee_id'] = 7; $l['sentBy'] = 'Staff'; $add($l['created'], 4, 'insert', 'tbl_kitchen_order_lines', ['row' => $l]); }
    foreach ($acts as $x) { $x['salesId'] ??= 0; $x['employee_id'] = 7; $x['location'] = $term($x['location']); $x['description'] = $act($x['description']); $add($x['date'], 5, 'insert', 'tbl_activity_logs', ['row' => $x]); }
    usort($ev, fn ($x, $y) => [$x['at'], $x['prio']] <=> [$y['at'], $y['prio']]);
    $ev = array_map(function ($e) { unset($e['prio']); return $e; }, $ev);
    // the replay window runs six minutes past the last event (past the 300 s integrity grace)
    $set['to'] = max($set['to'], date('Y-m-d H:i:s', strtotime(end($ev)['at']) + 360));

    foreach ($stations as &$st) $st['name'] = $term($st['name']); unset($st);
    $doc = ['fixture' => $name, 'about' => $set['about'],
        'source' => 'Local Quinos copy (db_gundaling, imported 23 Dec 2026), read-only; initial configuration from the collector snapshot of 22 Dec 15:07. Extracted by docs/kitchen-operations/evidence/phase6c2c-fixture-extractor.php.',
        'anonymised' => 'Staff names, customer names and invoice ids not included; employee ids set to 7; "by <name>" -> "by Staff"; other remarks replaced by "remark n"; terminal host names replaced. Prices not included.',
        'window' => ['from' => $set['from'], 'to' => $set['to']], 'replay_step' => $set['step'] ?? 60, 'collector_down' => $set['down'] ?? null,
        'config' => ['printers' => $cfgPrinters, 'items' => $cfgItems, 'categories' => $cats, 'stations' => $stations],
        'events' => $ev];
    file_put_contents("$out/$name.json", json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    printf("%-22s bills %d, sales %d, kitchen %d/%d, activity %d, events %d, paired %d\n", $name, count($bills), count($sales), count($korders), count($klines), count($acts), count($ev), count($pairOf));
}
echo 'remarks replaced: ', count($remarks), '; terminals: ', json_encode(array_values($terms)), "\n";
