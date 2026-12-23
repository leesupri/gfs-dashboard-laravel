<?php
// Insert and update cost on kitchen_work_items with and without the four activity indexes (bench COPY only; rolled back).
$f = $argv[1];
if (!str_contains($f, 'copy') || !str_contains(str_replace('\\','/',$f), 'kitchen-acceptance')) exit("copy only\n");
$p = new PDO("sqlite:$f"); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$cols = ['acknowledged_at','prep_started_at','first_ready_at','ready_at'];
$rows = $p->query('SELECT * FROM kitchen_work_items ORDER BY id LIMIT 20000')->fetchAll(PDO::FETCH_ASSOC);
$c = array_values(array_diff(array_keys($rows[0]), ['id']));
$run = function () use ($p, $rows, $c) {
    $st = $p->prepare('INSERT INTO kitchen_work_items (' . implode(',', $c) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')');
    $p->beginTransaction(); $t = hrtime(true);
    foreach ($rows as $i => $r) { $r['source_line_id'] += 900000000; $st->execute(array_map(fn ($k) => $r[$k], $c)); }
    $ins = (hrtime(true) - $t) / 1e3 / count($rows);
    $u = $p->prepare('UPDATE kitchen_work_items SET acknowledged_at = ?, prep_started_at = ?, first_ready_at = ?, ready_at = ? WHERE id = ?');
    $t = hrtime(true);
    foreach (array_slice($rows, 0, 20000) as $r) { $u->execute(['2026-12-22 10:00:00', '2026-12-22 10:01:00', '2026-12-22 10:05:00', '2026-12-22 10:06:00', $r['id']]); }
    $upd = (hrtime(true) - $t) / 1e3 / 20000;
    $p->rollBack();
    return [$ins, $upd];
};
$med = function ($xs) { sort($xs); return round($xs[intdiv(count($xs), 2)], 1); };
$res = [];
foreach (['without' => false, 'with four indexes' => true] as $label => $with) {
    if ($with) foreach ($cols as $col) $p->exec("CREATE INDEX kitchen_bench_w_$col ON kitchen_work_items ($col)");
    $i = []; $u = [];
    for ($k = 0; $k < 5; $k++) { [$a, $b] = $run(); $i[] = $a; $u[] = $b; }
    $res[$label] = ['insert_us_per_row' => $med($i), 'update_us_per_row' => $med($u), 'insert_runs' => array_map(fn($x)=>round($x,1),$i), 'update_runs' => array_map(fn($x)=>round($x,1),$u)];
    if ($with) foreach ($cols as $col) $p->exec("DROP INDEX kitchen_bench_w_$col");
}
echo json_encode($res, JSON_PRETTY_PRINT), "\n";
