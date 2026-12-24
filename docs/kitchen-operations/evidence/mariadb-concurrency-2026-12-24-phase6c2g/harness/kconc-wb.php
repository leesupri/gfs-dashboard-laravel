<?php
// GFS Kitchen Operations, Phase 6C.2G: work-item builder lock rounds (MariaDB concurrency verification).
// Included by kconc.php after rewire(), verify(), prepared() and sessionSetup(): the same connection guard applies (the
// disposable database only, restricted account, every statement naming another database refused).
//
// Data: synthetic kitchen lines appended ABOVE the builder's cursor (max work_items.source_line_id), cloned from the
// simulation's own synthetic lines (no customer or staff data: description "WB synthetic <pattern>", the simulation's
// "Sim Waiter"). Quinos ids from 95,000,000 up, so they can never match a real Quinos row. Every batch is registered in
// zz_kconc_wb_batches in the SAME transaction as its lines, so a rolled-back append leaves neither.
//
// Routing patterns, in turn (line ordinal % 5):
//   hot              HOT-KDS                  one required item at HOT
//   bar              BAR-KDS                  one required item at BAR
//   hot_bar          HOT-KDSBAR-KDS           two required items (HOT, BAR): multiple required stations
//   pastry_info_bar  PASTRY-KDS               required at PASTRY + information only at BAR (printer 3 mapped "information" to BAR)
//   hot_grill        HOT-KDSGRILL-KDS         ONE required item at HOT from two printers (printer 5 mapped "prepare" to HOT)

use App\Services\Kitchen\Monitor\WorkItemBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

const WB_PATTERNS = ['hot', 'bar', 'hot_bar', 'pastry_info_bar', 'hot_grill'];
const WB_STATION_RAW = ['hot' => 'HOT-KDS', 'bar' => 'BAR-KDS', 'hot_bar' => 'HOT-KDSBAR-KDS', 'pastry_info_bar' => 'PASTRY-KDS', 'hot_grill' => 'HOT-KDSGRILL-KDS'];
const WB_QBASE = 95000000;
const WB_SIG_COLUMNS = ['station_key', 'station_id', 'printer_ids', 'assignment', 'routing_status', 'routing_class', 'routing_rule_id', 'workflow_mode', 'workflow_mode_basis',
    'coord_role', 'coordination_basis', 'release_mode', 'ack_completes', 'service_mode', 'service_basis', 'timing_basis', 'prep_delay_seconds', 'eligible_at'];

function wbDb()
{
    return DB::connection('mysql');
}
function wbReady(): bool
{
    return wbDb()->getSchemaBuilder()->hasTable('zz_kconc_wb_batches') && wbDb()->table('zz_kconc_prepared')->where('id', 2)->exists();
}
function wbMeta(): array
{
    if (! wbReady()) {
        refuse('wbsetup has not run');
    }
    $m = json_decode((string) wbDb()->table('zz_kconc_prepared')->where('id', 2)->value('meta'), true);

    return is_array($m) ? $m : refuse('wbsetup has not run');
}
function wbClassify(Throwable $e): string
{
    if ($e instanceof Illuminate\Database\QueryException) {
        if (str_contains($e->getMessage(), 'database is locked')) {
            return 'error:sqlite_busy';
        }
        $code = (int) ($e->errorInfo[1] ?? 0);

        return match ($code) {1213 => 'error:deadlock', 1205 => 'error:lock_timeout', 1062 => 'error:duplicate_key', default => 'error:db_' . $code};
    }
    if ($e instanceof RuntimeException && str_starts_with($e->getMessage(), 'injected failure')) {
        return 'error:injected';
    }

    return 'error:' . class_basename($e);
}
function wbBuilder(): WorkItemBuilder
{
    return new WorkItemBuilder((int) config('kitchen.monitor.timing_tolerance_seconds', 120));
}
function wbStart($start): void
{
    waitUntil($start);   // with KCONC_DELAY_MS, if set
}

/** Appends COUNT synthetic lines (orders of SIZE lines) as one registered batch. Call inside a transaction. */
function wbAppend(string $name, int $count, int $size = 3): array
{
    $db = wbDb();
    $m = wbMeta();
    $now = nowStr();
    $bid = (int) $db->table('zz_kconc_wb_batches')->insertGetId(['name' => $name, 'lines' => $count, 'orders' => 0, 'created_at' => $now]);
    $tplLines = [];
    foreach (WB_PATTERNS as $p) {
        $tplLines[$p] = (array) $db->table('kitchen_source_lines')->where('id', $m['templates'][$p])->first();
    }
    $tplOrder = (array) $db->table('kitchen_source_orders')->where('id', $m['template_order'])->first();
    $seen = Carbon::parse($m['send_at'])->addSeconds(10)->format('Y-m-d H:i:s');
    $orders = 0;
    $first = null;
    $last = null;
    for ($i = 0; $i < $count; $i += $size) {
        $qo = WB_QBASE + $bid * 10000 + $orders;
        $o = $tplOrder;
        unset($o['id']);
        $o = array_merge($o, ['quinos_kitchen_order_id' => $qo, 'quinos_sales_id_at_send' => $qo, 'quinos_invoice_id' => null, 'order_no' => $orders + 1,
            'table_name_at_send' => 'WB' . ($orders % 20), 'customer_name' => null, 'station_raw' => WB_STATION_RAW[WB_PATTERNS[$i % 5]], 'source_created_at' => $m['send_at'],
            'source_bumped' => 0, 'source_bumped_at' => null, 'presence' => 'present', 'removal_expected' => null, 'observed_late' => 0, 'first_seen_at' => $seen,
            'last_seen_at' => $seen, 'last_rechecked_at' => $seen, 'removed_detected_at' => null, 'row_hash' => sha1('wb-order-' . $qo), 'created_at' => $now, 'updated_at' => $now]);
        $oid = (int) $db->table('kitchen_source_orders')->insertGetId($o);
        $orders++;
        $rows = [];
        for ($j = $i; $j < min($count, $i + $size); $j++) {
            $p = WB_PATTERNS[$j % 5];
            $q = WB_QBASE + $bid * 10000 + $j;
            $l = $tplLines[$p];
            unset($l['id']);
            $l = array_merge($l, ['quinos_kitchen_order_line_id' => $q, 'idx' => $q, 'quinos_kitchen_order_id' => $qo, 'source_order_id' => $oid, 'quinos_parent_line_id' => null,
                'description' => 'WB synthetic ' . $p, 'modifiers_raw' => null, 'quantity_sent' => 2, 'station_raw' => WB_STATION_RAW[$p], 'printer_name_raw' => WB_STATION_RAW[$p],
                'combo_title' => null, 'source_created_at' => $m['send_at'], 'source_display_at' => $m['send_at'], 'source_completed_at' => null,
                'quinos_completed_by_employee_id' => null, 'routing_printer_ids' => json_encode($m['printer_ids'][$p]), 'routing_candidates' => null,
                'presence' => 'present', 'removal_expected' => null, 'observed_late' => 0, 'first_seen_at' => $seen, 'last_seen_at' => $seen, 'last_rechecked_at' => $seen,
                'removed_detected_at' => null, 'row_hash' => sha1('wb-line-' . $q), 'created_at' => $now, 'updated_at' => $now]);
            $rows[] = $l;
        }
        foreach ($rows as $l) {   // one by one: ids ascend with the ordinal
            $id = (int) $db->table('kitchen_source_lines')->insertGetId($l);
            $first ??= $id;
            $last = $id;
        }
    }
    $db->table('zz_kconc_wb_batches')->where('id', $bid)->update(['first_line' => $first, 'last_line' => $last, 'orders' => $orders]);

    return ['batch' => $name, 'id' => $bid, 'lines' => $count, 'orders' => $orders, 'first_line' => $first, 'last_line' => $last,
        'expected_placements' => wbExpectedPlacements($count)];
}
function wbExpectedPlacements(int $count): int
{
    $per = ['hot' => 1, 'bar' => 1, 'hot_bar' => 2, 'pastry_info_bar' => 2, 'hot_grill' => 1];
    $n = 0;
    for ($j = 0; $j < $count; $j++) {
        $n += $per[WB_PATTERNS[$j % 5]];
    }

    return $n;
}
function wbBatch(string $name): array
{
    $b = (array) wbDb()->table('zz_kconc_wb_batches')->where('name', $name)->first();

    return $b === [] ? refuse("unknown batch {$name}") : $b;
}
/** Per line ordinal: the sorted placements (routing and policy columns; never progress, version or ids). */
function wbSignature(array $b, array $ignore = []): array
{
    $db = wbDb();
    $lines = $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b['first_line'], (int) $b['last_line']])->orderBy('id')->pluck('id')->all();
    $ord = array_flip($lines);
    $sig = array_fill(0, count($lines), []);
    $cols = array_values(array_diff(WB_SIG_COLUMNS, $ignore));
    foreach ($db->table('kitchen_work_items')->whereIn('source_line_id', $lines)->get(array_merge(['source_line_id'], $cols)) as $w) {
        $r = [];
        foreach ($cols as $c) {
            $v = $w->{$c};
            if ($c === 'printer_ids') {
                $v = json_encode(array_map('intval', (array) json_decode((string) $v, true)));
            } elseif ($c === 'eligible_at' && $v !== null) {
                $v = Carbon::parse($v)->format('Y-m-d H:i:s');
            } elseif (is_bool($v)) {
                $v = (int) $v;
            }
            $r[$c] = $v === null ? null : (string) $v;
        }
        $sig[$ord[$w->source_line_id]][] = json_encode($r);
    }
    foreach ($sig as &$s) {
        sort($s);
    }

    return $sig;
}
/** Absolute expectations of each routing pattern (multiple required stations, information only, two printers to one station). */
function wbPatternCheck(array $b): array
{
    $db = wbDb();
    $m = wbMeta();
    $st = $m['stations'];
    $byLine = $db->table('kitchen_work_items')->whereBetween('source_line_id', [(int) $b['first_line'], (int) $b['last_line']])->get()->groupBy('source_line_id');
    $lines = $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b['first_line'], (int) $b['last_line']])->orderBy('id')->pluck('id')->all();
    $bad = array_fill_keys(WB_PATTERNS, 0);
    $seen = array_fill_keys(WB_PATTERNS, 0);
    $info = 0;
    $twoPrinters = 0;
    $multiStation = 0;
    foreach ($lines as $j => $lid) {
        $p = WB_PATTERNS[$j % 5];
        $seen[$p]++;
        $items = collect($byLine->get($lid, []));
        $at = fn (string $code) => $items->where('station_key', $st[$code])->values();
        $req = fn ($w) => $w->coord_role === 'requirement' && $w->workflow_mode_basis === 'configured_at_creation';
        $pids = fn ($w) => array_map('intval', (array) json_decode((string) $w->printer_ids, true));
        $ok = match ($p) {
            'hot' => $items->count() === 1 && $at('HOT')->count() === 1 && $req($at('HOT')[0]),
            'bar' => $items->count() === 1 && $at('BAR')->count() === 1 && $req($at('BAR')[0]),
            'hot_bar' => $items->count() === 2 && $at('HOT')->count() === 1 && $at('BAR')->count() === 1 && $req($at('HOT')[0]) && $req($at('BAR')[0]),
            'pastry_info_bar' => $items->count() === 2 && $at('PASTRY')->count() === 1 && $req($at('PASTRY')[0]) && $at('BAR')->count() === 1
                && $at('BAR')[0]->workflow_mode === 'observation' && $at('BAR')[0]->coord_role === 'observer' && $at('BAR')[0]->workflow_mode_basis === 'information_only'
                && $at('BAR')[0]->coordination_basis === 'information_only',
            'hot_grill' => $items->count() === 1 && $at('HOT')->count() === 1 && $req($at('HOT')[0]) && $pids($at('HOT')[0]) === $m['printer_ids']['hot_grill'],
        };
        if (! $ok) {
            $bad[$p]++;
        }
        $info += (int) ($p === 'pastry_info_bar' && $ok);
        $twoPrinters += (int) ($p === 'hot_grill' && $ok);
        $multiStation += (int) ($p === 'hot_bar' && $ok);
    }

    return ['lines' => count($lines), 'violations' => array_sum($bad), 'violations_by_pattern' => $bad, 'lines_by_pattern' => $seen,
        'information_only_ok' => $info, 'two_printers_one_station_ok' => $twoPrinters, 'multiple_required_stations_ok' => $multiStation];
}

// ── setup ────────────────────────────────────────────────────────────────────────────
if ($cmd === 'wbsetup') {
    // Two extra printer assignments (synthetic stations of the disposable copy only), the send time and the templates.
    $db = wbDb();
    if (wbReady()) {
        out(['wbsetup' => 'already', 'send_at' => wbMeta()['send_at'], 'builder_behind' => WorkItemBuilder::behind()]);
        exit;
    }
    $codes = App\Models\Kitchen\Station::query()->pluck('id', 'code')->all();
    foreach (['HOT', 'BAR', 'PASTRY'] as $c) {
        isset($codes[$c]) || refuse("station {$c} missing");
    }
    $pid = fn (string $n) => (int) ($db->table('kitchen_printer_snapshots')->where('name', $n)->whereNull('observed_to')->value('quinos_printer_id') ?: refuse("printer {$n} missing"));
    $printers = ['HOT-KDS' => $pid('HOT-KDS'), 'BAR-KDS' => $pid('BAR-KDS'), 'PASTRY-KDS' => $pid('PASTRY-KDS'), 'GRILL-KDS' => $pid('GRILL-KDS')];
    $templates = [];
    foreach (['hot' => 'HOT-KDS', 'bar' => 'BAR-KDS', 'hot_bar' => 'HOT-KDSBAR-KDS', 'pastry_info_bar' => 'PASTRY-KDS', 'hot_grill' => 'HOT-KDS'] as $p => $raw) {
        $templates[$p] = (int) ($db->table('kitchen_source_lines')->where('station_raw', $raw)->whereNull('quinos_parent_line_id')->where('quantity_sent', '>', 0)
            ->where('quinos_kitchen_order_line_id', '<', WB_QBASE)->max('id') ?: refuse("no template line for {$p}"));
    }
    // The send time: the newest template's own send time (the configuration resolved its lines exactly then).
    $sendAt = (string) $db->table('kitchen_source_lines')->whereIn('id', array_values($templates))->max('source_created_at');
    $sendAt = Carbon::parse($sendAt)->format('Y-m-d H:i:s');
    $mapFrom = Carbon::parse($sendAt)->subSeconds(30)->format('Y-m-d H:i:s');
    if ($db->table('kitchen_station_printers')->where('state', 'applied')->where('valid_from', '>', $mapFrom)->exists()) {
        refuse('a printer assignment starts after the chosen send time');
    }
    $tplMap = (array) $db->table('kitchen_station_printers')->where('state', 'applied')->orderBy('id')->first();
    // DDL first and on its own (MariaDB commits implicitly at CREATE TABLE); the assignments and the record in one transaction after it.
    if ($db->table('kitchen_station_printers')->where('note', 'like', 'Concurrency test (disposable copy)%')->exists()) {
        refuse('synthetic assignments exist without a setup record');
    }
    if (! $db->getSchemaBuilder()->hasTable('zz_kconc_wb_batches')) {
        $db->statement($GLOBALS['SELFTEST']
            ? 'CREATE TABLE zz_kconc_wb_batches (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(64) UNIQUE, first_line INTEGER NULL, last_line INTEGER NULL, lines INTEGER, orders INTEGER, created_at TEXT)'
            : 'CREATE TABLE zz_kconc_wb_batches (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL UNIQUE, first_line BIGINT NULL, last_line BIGINT NULL, `lines` INT, orders INT, created_at DATETIME)');
    }
    $db->transaction(function () use ($db, $tplMap, $codes, $printers, $mapFrom, $templates, $sendAt) {
        foreach ([[$codes['BAR'], $printers['PASTRY-KDS'], 'PASTRY-KDS', 'information'], [$codes['HOT'], $printers['GRILL-KDS'], 'GRILL-KDS', 'prepare']] as [$sid, $p, $name, $role]) {
            $row = $tplMap;
            unset($row['id']);
            $db->table('kitchen_station_printers')->insert(array_merge($row, ['station_id' => $sid, 'quinos_printer_id' => $p, 'quinos_printer_name' => $name, 'role' => $role,
                'state' => 'applied', 'valid_from' => $mapFrom, 'valid_to' => null, 'note' => 'Concurrency test (disposable copy): synthetic assignment', 'created_at' => $mapFrom, 'updated_at' => $mapFrom]));
        }
        $meta = ['send_at' => $sendAt, 'mapping_from' => $mapFrom, 'templates' => $templates,
            'template_order' => (int) $db->table('kitchen_source_lines')->where('id', $templates['hot'])->value('source_order_id'),
            'stations' => ['HOT' => $codes['HOT'], 'BAR' => $codes['BAR'], 'PASTRY' => $codes['PASTRY']],
            'printer_ids' => ['hot' => [$printers['HOT-KDS']], 'bar' => [$printers['BAR-KDS']], 'hot_bar' => [$printers['HOT-KDS'], $printers['BAR-KDS']],
                'pastry_info_bar' => [$printers['PASTRY-KDS']], 'hot_grill' => [$printers['HOT-KDS'], $printers['GRILL-KDS']]]];
        $db->table('zz_kconc_prepared')->insert(['id' => 2, 'meta' => json_encode($meta)]);
    });
    // CREATE TABLE commits implicitly on MariaDB: check that everything is there.
    if (! wbReady() || $db->table('zz_kconc_prepared')->where('id', 2)->doesntExist()) {
        refuse('wbsetup incomplete');
    }
    out(['wbsetup' => 'done', 'send_at' => $sendAt, 'mapping_from' => $mapFrom, 'assignments_added' => 2, 'builder_behind' => WorkItemBuilder::behind()]);
    exit;
}
if ($cmd === 'wbbatch') {   // NAME COUNT: append one batch (one transaction)
    out(wbDb()->transaction(fn () => wbAppend($argv[2], (int) $argv[3])));
    exit;
}

// ── workers ──────────────────────────────────────────────────────────────────────────
if ($cmd === 'wbsync') {   // LIMIT LOOPS START: the real builder, as the Monitor feed and kitchen:check call it. One result per call.
    [, , $limit, $loops, $start] = $argv;
    if ($h = getenv('KCONC_WB_HOLD_AT_INSERT')) {   // N:SECS: stop inside the transaction at the Nth work-item INSERT (lock held, rows uncommitted)
        [$nth, $secs] = array_map('intval', explode(':', $h));
        $seen = 0;
        wbDb()->beforeExecuting(function (string $sql) use ($nth, $secs, &$seen) {
            if (preg_match('/^\s*insert\s+into\s+[`"]?kitchen_work_items[`"]?\s/i', $sql) && ++$seen === $nth) {
                out(['result' => 'holding', 'pid' => getmypid()]);
                fflush(STDOUT);
                usleep($secs * 1000000);
            }
        });
    }
    injectFailure();
    sabotage();
    wbStart($start);
    $gap = (int) (getenv('KCONC_GAP_MS') ?: 0);
    for ($i = 0; $i < (int) $loops; $i++) {
        timed(['action' => 'wbsync', 'worker' => getmypid(), 'call' => $i, 'limit' => (int) $limit],
            fn () => [['result' => 'synced'] + wbBuilder()->sync(nowStr(), (int) $limit)]);
        usleep($gap * 1000);
    }
    exit;
}
if ($cmd === 'wbcollector') {   // NAME COUNT STALE_SECONDS LOOPS START: collector cycles, one after another: append lines, then the builder, in ONE transaction
    // As KitchenCollector::cycle(): the cycle reads first (its snapshot starts then), collects new lines, and places them last,
    // inside the same transaction (the builder's own transaction becomes a savepoint). STALE_SECONDS: the time between the
    // cycle's first read and its builder step, while other builders and staff work.
    [, , $base, $count, $stale, $loops, $start] = $argv;
    injectFailure();
    wbStart($start);
    for ($k = 1; $k <= (int) $loops; $k++) {
    $name = "{$base}-{$k}";
    timed(['action' => 'wbcollector', 'batch' => $name, 'call' => $k - 1], function () use ($name, $count, $stale) {
        $db = wbDb();

        return [$db->transaction(function () use ($db, $name, $count, $stale) {
            $seenMax = (int) $db->table('kitchen_work_items')->max('source_line_id');   // the cycle's first read (snapshot)
            usleep((int) ((float) $stale * 1e6));
            $b = wbAppend($name, (int) $count);
            $r = wbBuilder()->sync(nowStr());

            return ['result' => 'collected', 'snapshot_max_line' => $seenMax, 'appended' => $b['lines'], 'appended_placements' => $b['expected_placements']] + $r;
        })];
    });
    usleep((int) (getenv('KCONC_GAP_MS') ?: 0) * 1000);
    }
    exit;
}
if ($cmd === 'wbprogress') {   // BATCH USER COUNT MOD REM START: a station works through items of a batch while builders run (real Preparation)
    [, , $name, $u, $count, $mod, $rem, $start] = $argv;
    $staff = staff($u);
    $access = new App\Services\Kitchen\Monitor\StationAccess($staff);
    $prep = app(App\Services\Kitchen\Monitor\Preparation::class);
    injectFailure();
    wbStart($start);
    $b = wbBatch($name);
    $db = wbDb();
    $lines = $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b['first_line'], (int) $b['last_line']])->where('description', 'WB synthetic hot')->pluck('id');
    $items = App\Models\Kitchen\WorkItem::query()->whereIn('source_line_id', $lines)->where('station_key', hot())->where('status', 'pending')
        ->whereRaw('id % ? = ?', [(int) $mod, (int) $rem])->whereNotIn('id', $db->table('zz_kconc_picks')->pluck('work_item_id'))->orderBy('id')->limit((int) $count)->get();
    if ($items->isEmpty()) {
        out(['action' => 'wbprogress', 'result' => 'nothing_to_do', 'batch' => $name, 'ms' => 0]);
        exit;
    }
    foreach ($items as $w) {   // the lost-update audit checks these items at the end
        $db->table('zz_kconc_picks')->insert(['work_item_id' => $w->id, 'version' => (int) $w->version, 'qty_started' => (float) $w->qty_started,
            'qty_ready' => (float) $w->qty_ready, 'picked_at' => nowStr(), 'workflow_mode' => $w->workflow_mode, 'workflow_mode_basis' => $w->workflow_mode_basis]);
    }
    foreach ($items as $w) {
        foreach ([['ack_start', (int) $w->version, null], ['ready', null, 1.0]] as $k => [$action, $version, $qty]) {
            $rid = "kcwb-{$name}-{$w->id}-{$k}";
            timed(['action' => 'wbprogress', 'id' => $w->id, 'rid' => $rid, 'user' => $u], fn () => array_map(fn ($r) => ['result' => $r['result']],
                $prep->act($staff, $access, $action, [['id' => $w->id] + ($version === null ? [] : ['version' => $version])], $qty, $rid, 'item', nowStr())['results']));
        }
    }
    exit;
}
if ($cmd === 'wbhold') {   // SECONDS START: hold the builder lock (a locking read of its row), then roll back
    [, , $secs, $start] = $argv;
    $db = wbDb();
    wbStart($start);
    if ($SELFTEST) {
        out(['result' => 'held', 'seconds' => 0, 'selftest' => true, 'ms' => 0]);
        exit;
    }
    $t = microtime(true);
    $db->beginTransaction();
    $db->table('kitchen_collector_state')->where('stream', WorkItemBuilder::LOCK_STREAM)->lockForUpdate()->first();
    usleep((int) ((float) $secs * 1e6));
    $db->rollBack();
    out(['result' => 'held', 'seconds' => (float) $secs, 'ms' => round((microtime(true) - $t) * 1000, 1)]);
    exit;
}
if ($cmd === 'wbdupinsert') {   // BATCH START: try to create a second work item for an existing (line, station) placement
    [, , $name, $start] = $argv;
    $b = wbBatch($name);
    $db = wbDb();
    $line = (int) $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b['first_line'], (int) $b['last_line']])->where('description', 'WB synthetic hot_grill')->min('id');
    $w = (array) $db->table('kitchen_work_items')->where('source_line_id', $line)->where('station_key', hot())->first();
    if ($w === []) {
        refuse('no placement to duplicate');
    }
    unset($w['id']);
    $w['created_at'] = $w['updated_at'] = nowStr();
    wbStart($start);
    $t = microtime(true);
    try {
        $db->transaction(fn () => $db->table('kitchen_work_items')->insert($w));
        $res = 'inserted';   // must never happen
    } catch (Illuminate\Database\UniqueConstraintViolationException) {
        $res = 'refused_by_unique_key';
    } catch (Throwable $e) {
        $res = wbClassify($e);
    }
    out(['action' => 'wbdupinsert', 'line' => $line, 'result' => $res, 'ms' => round((microtime(true) - $t) * 1000, 1), 'lag_ms' => $GLOBALS['kconc_lag'] ?? null,
        'open_transactions' => $db->transactionLevel()]);
    exit;
}
if ($cmd === 'wbreuse') {   // BATCH START: one process, one connection: lock timeout, failure halfway, then success
    [, , $name, $start] = $argv;
    $db = wbDb();
    $conn = fn () => $SELFTEST ? null : (int) $db->selectOne('SELECT CONNECTION_ID() AS c')->c;
    $wait = fn () => $SELFTEST ? null : (int) $db->selectOne('SELECT @@session.innodb_lock_wait_timeout AS w')->w;
    $c0 = $conn();
    $w0 = $wait();
    $failNext = false;
    $seen = 0;
    $db->beforeExecuting(function (string $sql) use (&$failNext, &$seen) {
        if ($failNext && preg_match('/^\s*insert\s+into\s+[`"]?kitchen_work_items[`"]?\s/i', $sql) && ++$seen === 2) {
            $failNext = false;
            throw new RuntimeException('injected failure before the second work-item INSERT chunk');
        }
    });
    $b = wbBatch($name);
    $unbuilt = fn () => (int) $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b['first_line'], (int) $b['last_line']])
        ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('kitchen_work_items')->whereColumn('kitchen_work_items.source_line_id', 'kitchen_source_lines.id'))->count();
    wbStart($start);
    foreach (['lock_timeout', 'failure_halfway', 'success'] as $path) {
        if ($path === 'failure_halfway') {
            usleep(max(0, (int) ((float) $start + 8.5e6 - microtime(true) * 1e6)));   // the holder (7 s from the shared start) has let go
            $failNext = true;
            $seen = 0;
        }
        $t = microtime(true);
        try {
            $r = wbBuilder()->sync(nowStr());
            $res = 'synced';
        } catch (Throwable $e) {
            $r = [];
            $res = wbClassify($e);
        }
        out(['action' => 'wbreuse', 'path' => $path, 'result' => $res, 'created' => $r['created'] ?? null, 'ms' => round((microtime(true) - $t) * 1000, 1),
            'lag_ms' => $GLOBALS['kconc_lag'] ?? null, 'same_connection' => $conn() === $c0, 'open_transactions' => $db->transactionLevel(),
            'session_lock_wait_before' => $w0, 'session_lock_wait_after' => $wait(), 'batch_lines_unbuilt' => $unbuilt()]);
    }
    exit;
}

if ($cmd === 'wbconfig') {   // USER STATION KEY VALUE EXPECTED RID START: a settings change as Monitor Settings makes it, then a builder fence
    // After the change is saved, take the builder lock (so any builder still running finishes first) and read the newest work item:
    // every work item above that id was created by a builder that started after the change, so it must record the new value.
    [, , $u, $code, $key, $value, $expected, $rid, $start] = $argv;
    $staff = staff($u);
    $sid = stationIdFor($code);
    $db = wbDb();
    wbStart($start);
    $t = microtime(true);
    try {
        app(App\Services\Kitchen\Monitor\KitchenSettings::class)->set($staff, $key, (int) $value, $sid, 'Concurrency test ' . $rid . ': change while work is created.', (int) $expected);
        $res = 'changed';
    } catch (Throwable $e) {
        $res = $e instanceof App\Services\Kitchen\Monitor\SettingBusy ? 'refused:busy' : ($e instanceof App\Services\Kitchen\Monitor\StaleSetting ? 'refused:stale' : wbClassify($e));
    }
    $ms = round((microtime(true) - $t) * 1000, 1);
    $fence = $db->transaction(function () use ($db) {
        $db->table('kitchen_collector_state')->where('stream', WorkItemBuilder::LOCK_STREAM)->lockForUpdate()->first();

        return (int) $db->table('kitchen_work_items')->max('id');
    });
    out(['action' => 'setting', 'rid' => $rid, 'result' => $res, 'ms' => $ms, 'lag_ms' => $GLOBALS['kconc_lag'] ?? null, 'fence_work_item_id' => $fence]);
    exit;
}

// ── read-only state ──────────────────────────────────────────────────────────────────
if ($cmd === 'wbprobe') {   // no leaked locks: the builder lock and every work item of the batches, without waiting
    $db = wbDb();
    $names = $argv[2] === '-' ? [] : explode(',', $argv[2]);
    $t = microtime(true);
    try {
        if ($SELFTEST) {
            $db->statement('PRAGMA busy_timeout = 0');
            $db->beginTransaction();   // IMMEDIATE: the write lock, at once or "database is locked"
            $db->rollBack();
            $db->statement('PRAGMA busy_timeout = 10000');
            $rows = null;
        } else {
            $db->beginTransaction();
            $db->select('SELECT stream FROM kitchen_collector_state WHERE stream = ? FOR UPDATE NOWAIT', [WorkItemBuilder::LOCK_STREAM]);
            $rows = 0;
            foreach ($names as $n) {
                $b = wbBatch($n);
                $rows += count($db->select('SELECT id FROM kitchen_work_items WHERE source_line_id BETWEEN ? AND ? FOR UPDATE NOWAIT', [(int) $b['first_line'], (int) $b['last_line']]));
            }
            $db->rollBack();
        }
        $named = $SELFTEST ? null : (string) $db->selectOne('SELECT IS_FREE_LOCK(?) AS f', [settingsLockName()])->f === '1';
        out(['result' => 'no_leaked_locks', 'work_items_locked_and_released' => $rows, 'settings_lock_free' => $named, 'ms' => round((microtime(true) - $t) * 1000, 1)]);
    } catch (Throwable $e) {
        if ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        out(['result' => 'locked:' . wbClassify($e), 'ms' => round((microtime(true) - $t) * 1000, 1)]);
    }
    exit;
}
if ($cmd === 'wbstate') {   // BATCH REF|- [IGNORE_COLUMNS]: duplicates, unbuilt lines, patterns, and equality with the reference batch
    $db = wbDb();
    $b = wbBatch($argv[2]);
    $ignore = isset($argv[4]) && $argv[4] !== '-' ? explode(',', $argv[4]) : [];
    $range = [(int) $b['first_line'], (int) $b['last_line']];
    $items = $db->table('kitchen_work_items')->whereBetween('source_line_id', $range);
    $s = ['batch' => $b['name'], 'lines' => (int) $b['lines'], 'orders' => (int) $b['orders'], 'expected_placements' => wbExpectedPlacements((int) $b['lines']),
        'work_items' => (clone $items)->count(),
        'duplicates' => count($db->select('SELECT source_line_id, station_key FROM kitchen_work_items WHERE source_line_id BETWEEN ? AND ? GROUP BY source_line_id, station_key HAVING COUNT(*) > 1', $range)),
        'lines_without_work' => (int) $db->table('kitchen_source_lines')->whereBetween('id', $range)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('kitchen_work_items')->whereColumn('kitchen_work_items.source_line_id', 'kitchen_source_lines.id'))->count(),
        'unassigned' => (clone $items)->where('station_key', 0)->count(),
        'status' => (clone $items)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all(),
        'modes' => (clone $items)->selectRaw('station_key, workflow_mode, COUNT(*) AS n')->groupBy('station_key', 'workflow_mode')->get()
            ->map(fn ($r) => $r->station_key . ':' . $r->workflow_mode . '=' . $r->n)->all(),
        'patterns' => wbPatternCheck($b)];
    if ($argv[3] !== '-') {
        // The reference is the first COUNT ordinals of the reference batch (patterns repeat in the same order in every batch).
        [$a, $c] = [wbSignature(wbBatch($argv[3]), $ignore), wbSignature($b, $ignore)];
        $diff = 0;
        foreach ($c as $j => $x) {
            $diff += (int) (($a[$j] ?? null) !== $x);
        }
        $s['equal_to_reference'] = count($c) <= count($a) && array_slice($a, 0, count($c)) === $c && $c !== [];
        $s['ordinals_differing_from_reference'] = $diff;
        $s['ignored_columns'] = $ignore;
    }
    out($s);
    exit;
}
if ($cmd === 'wbmodes') {   // BATCH STATION [FENCE]: the workflow modes recorded at the station, in creation (id) order; and above the fence id
    $b = wbBatch($argv[2]);
    $sid = (int) wbMeta()['stations'][$argv[3]];
    $byId = wbDb()->table('kitchen_work_items')->whereBetween('source_line_id', [(int) $b['first_line'], (int) $b['last_line']])->where('station_key', $sid)
        ->where('workflow_mode_basis', 'configured_at_creation')->orderBy('id')->pluck('workflow_mode', 'id')->all();
    $rows = array_values($byId);
    $fence = isset($argv[4]) ? (int) $argv[4] : null;
    $after = $fence === null ? null : array_count_values(array_values(array_filter($byId, fn ($id) => $id > $fence, ARRAY_FILTER_USE_KEY)));
    $changes = 0;
    for ($i = 1; $i < count($rows); $i++) {
        $changes += (int) ($rows[$i] !== $rows[$i - 1]);
    }
    out(['station' => $argv[3], 'items' => count($rows), 'modes' => array_count_values($rows), 'mode_changes_in_creation_order' => $changes, 'after_fence' => $after,
        'first' => $rows[0] ?? null, 'last' => $rows[count($rows) - 1] ?? null]);
    exit;
}

if ($cmd === 'wbworkitemaudit') {   // the application's own read-only audit (kitchen:work-item-audit) on the disposable database
    $code = Illuminate\Support\Facades\Artisan::call('kitchen:work-item-audit', ['--json' => true, '--limit' => 5]);
    $r = json_decode(Illuminate\Support\Facades\Artisan::output(), true);
    out(['result' => is_array($r) && ($r['clean'] ?? false) ? 'clean' : 'findings', 'exit' => $code, 'summary' => $r['summary'] ?? null]);
    exit;
}

/** Builder counters for the final audit (zero after a run). */
function wbAudit($db): array
{
    $a = ['work_items_duplicated' => count($db->select('SELECT source_line_id, station_key FROM kitchen_work_items GROUP BY source_line_id, station_key HAVING COUNT(*) > 1'))];
    if (! $db->getSchemaBuilder()->hasTable('zz_kconc_wb_batches')) {
        return $a + ['wb_batches' => 0];
    }
    $batches = $db->table('zz_kconc_wb_batches')->orderBy('id')->get();
    $unbuilt = 0;
    $violations = 0;
    $registered = 0;
    $countMismatch = 0;
    foreach ($batches as $b) {
        if ($b->first_line === null) {
            $countMismatch++;
            continue;
        }
        $n = $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b->first_line, (int) $b->last_line])->count();
        $registered += $n;
        $countMismatch += (int) ($n !== (int) $b->lines);
        $unbuilt += (int) $db->table('kitchen_source_lines')->whereBetween('id', [(int) $b->first_line, (int) $b->last_line])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('kitchen_work_items')->whereColumn('kitchen_work_items.source_line_id', 'kitchen_source_lines.id'))->count();
        $violations += wbPatternCheck((array) $b)['violations'];
    }
    $synthetic = $db->table('kitchen_source_lines')->where('quinos_kitchen_order_line_id', '>=', WB_QBASE)->count();

    return $a + ['wb_batches' => $batches->count(), 'wb_lines' => $registered, 'wb_lines_without_work' => $unbuilt, 'wb_pattern_violations' => $violations,
        'wb_lines_outside_registered_batches' => $synthetic - $registered, 'wb_batch_line_count_mismatch' => $countMismatch,
        'wb_orders_without_lines' => (int) $db->table('kitchen_source_orders')->where('quinos_kitchen_order_id', '>=', WB_QBASE)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('kitchen_source_lines')->whereColumn('kitchen_source_lines.source_order_id', 'kitchen_source_orders.id'))->count()];
}
