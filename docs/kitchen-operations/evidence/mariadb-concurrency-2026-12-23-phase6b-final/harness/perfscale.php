<?php
// Scratch (Phase 6B final acceptance, section 6): feed cost at 25, 50, 100, 250 and 500 ACTIVE orders. SIMULATION databases only.
//   KITCHEN_SIMULATION=1 php perfscale.php <out-dir> [scales]
// Wipes and sets up the simulation databases (synthetic data only), then grows the number of active orders step by step.
// Each step: a realistic mix (pending, preparing, ready, collected, partly served), then for the station, Expo, collection and runner
// feeds: initial (no version), unchanged (current version) and changed (after one action, previous version) requests, through the
// full HTTP kernel (middleware, permission checks, JSON encoding). Records bytes, queries, median/p95 latency, peak memory, CPU.
chdir('F:/aab/app/gfs-dashboard-laravel');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! App\Services\Kitchen\Simulation\SimulationMode::active()) { fwrite(STDERR, "run with KITCHEN_SIMULATION=1\n"); exit(1); }

use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

$outDir = $argv[1];
$scales = array_map('intval', explode(',', $argv[2] ?? '25,50,100,250,500'));
@mkdir($outDir, 0777, true);

$sim = new App\Services\Kitchen\Simulation\KitchenSimulator();
$sim->wipe();
Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);
Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]);
$sim->setup();   // passwords are not printed (the simulator's verify writes the accounts file again later)
$call = fn (string $method, ...$args) => (fn () => $this->{$method}(...$args))->call($sim);

$queries = 0;
DB::listen(function () use (&$queries) { $queries++; });
$sessions = [];
$send = function (string $username, string $method, string $uri, array $body = []) use ($app, $kernel, &$sessions, &$queries) {
    // ONE session store exists in-process (session()->driver() is shared): the signed-in staff member is set before EVERY request,
    // and the reply must be from that member (checked by the caller via the 200 code; 403/302 are counted and fail the step).
    static $session = null;
    if ($session === null) { $session = $app['session']->driver(); $session->start(); }
    $sessions[$username] ??= StaffUser::query()->where('username', $username)->value('id');
    $session->put('staff_user_id', $sessions[$username]);
    $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '127.0.0.' . (crc32($username) % 200 + 2)];
    if ($method === 'POST') { $server['HTTP_X_CSRF_TOKEN'] = $session->token(); $server['CONTENT_TYPE'] = 'application/json'; }
    $req = Illuminate\Http\Request::create($uri, $method, [], [], [], $server, $method === 'POST' ? json_encode($body) : null);
    $req->setLaravelSession($session);
    gc_collect_cycles();
    $base = memory_get_usage();
    memory_reset_peak_usage();
    $ru0 = getrusage();
    $q0 = $queries; $t = hrtime(true);
    $res = $kernel->handle($req);
    $ms = (hrtime(true) - $t) / 1e6;
    $ru1 = getrusage();
    $peak = memory_get_peak_usage() - $base;
    $kernel->terminate($req, $res);
    $app->forgetScopedInstances();
    $cpu = fn ($r) => ($r['ru_utime.tv_sec'] ?? 0) * 1e3 + ($r['ru_utime.tv_usec'] ?? 0) / 1e3 + ($r['ru_stime.tv_sec'] ?? 0) * 1e3 + ($r['ru_stime.tv_usec'] ?? 0) / 1e3;
    return ['code' => $res->getStatusCode(), 'ms' => round($ms, 1), 'q' => $queries - $q0, 'bytes' => strlen($res->getContent()), 'mem_kb' => round($peak / 1024),
        'cpu_ms' => round($cpu($ru1) - $cpu($ru0), 1), 'body' => $res->getContent()];
};

$stations = Station::query()->pluck('id', 'code');
$cooks = [$stations['HOT'] => 'sim_hot', $stations['BAR'] => 'sim_bar', $stations['PASTRY'] => 'sim_pastry'];
$prep = app(App\Services\Kitchen\Monitor\Preparation::class);
$svc = app(App\Services\Kitchen\Service\ServiceActions::class);
$now = fn () => now()->format('Y-m-d H:i:s');
$staff = fn (string $u) => StaffUser::query()->where('username', $u)->firstOrFail()->load('permissions');

/** New synthetic orders (no collector cycle per order), then ONE collector cycle. Mix: HOT 50%, BAR 25%, PASTRY 10%, SHARED 15%. */
$addOrders = function (int $count) use ($call) {
    $byStation = ['HOT' => [[101, 106], 'HOT-KDS'], 'BAR' => [[102, 107], 'BAR-KDS'], 'PASTRY' => [[104], 'PASTRY-KDS'], 'SHARED' => [[103], 'HOT-KDSBAR-KDS']];
    $items = App\Services\Kitchen\Simulation\KitchenSimulator::ITEMS;
    $printers = App\Services\Kitchen\Simulation\KitchenSimulator::PRINTERS;
    $stationsDef = App\Services\Kitchen\Simulation\KitchenSimulator::STATIONS;
    for ($k = 0; $k < $count; $k++) {
        $r = mt_rand(1, 100);
        $code = $r <= 50 ? 'HOT' : ($r <= 75 ? 'BAR' : ($r <= 85 ? 'PASTRY' : 'SHARED'));
        [$pool] = $byStation[$code];
        $printer = $code === 'SHARED' ? 'HOT-KDSBAR-KDS' : $printers[$stationsDef[$code][1]][0];
        $bill = $call('nextId', 'tbl_sales', 9500);
        $order = $call('nextId', 'tbl_kitchen_orders', 7500);
        $table = 'T' . str_pad((string) mt_rand(1, 60), 2, '0', STR_PAD_LEFT);
        $call('bill', $bill, $table);
        $call('kitchenOrder', $order, $bill, $printer, $table);
        $n = $code === 'SHARED' ? 1 : mt_rand(1, 3);
        for ($i = 0; $i < $n; $i++) {
            $item = $pool[$i % count($pool)];
            $qty = mt_rand(1, 3);
            $sl = $call('nextId', 'tbl_sales_lines', 59000);
            $call('salesLine', $sl, $bill, $item, $items[$item][0], $qty);
            $kl = $call('nextId', 'tbl_kitchen_order_lines', 89000);
            $call('kitchenLine', $kl, $order, $items[$item][0], $qty, $printer, 0, $i === 0 && $code === 'HOT' ? ['modifiers' => 'Tanpa Bawang'] : []);
        }
    }
    $call('collect', 0);
};

/** Progress for the orders added in this step: 35% untouched, 20% preparing, 45% ready; of the ready ones 40% collected, of those half served. */
$progress = function (array $orderIds) use ($cooks, $prep, $svc, $staff, $now) {
    $runner = $staff('sim_runner');
    $access = new App\Services\Kitchen\Service\ServiceAccess($runner);
    foreach ($orderIds as $oid) {
        $r = mt_rand(1, 100);
        if ($r <= 35) { continue; }
        $ws = WorkItem::query()->where('source_order_id', $oid)->where('status', 'pending')->get();
        foreach ($ws as $w) {
            if (! isset($cooks[(int) $w->station_key])) { continue; }
            $cook = $staff($cooks[(int) $w->station_key]);
            $steps = $r <= 55 ? ['ack_start'] : ['ack_start', 'ready'];
            foreach ($steps as $a) {
                $prep->act($cook, new App\Services\Kitchen\Monitor\StationAccess($cook), $a, [['id' => $w->id, 'version' => (int) $w->refresh()->version]], null, 'ps-' . $a . '-' . $w->id, 'item', $now());
            }
        }
        if ($r > 55 && mt_rand(1, 100) <= 40) {
            $lines = $ws->pluck('source_line_id')->unique()->values()->all();
            $items = array_map(fn ($l) => ['line' => (int) $l, 'version' => null, 'fingerprint' => null, 'quantity' => null], $lines);
            $res = $svc->act($runner, $access, 'collect', $items, [], 'ps-c-' . $oid, 'runner', $now());
            if (($res['result'] ?? '') === 'applied' && mt_rand(0, 1)) {
                $svc->act($runner, $access, 'serve', $items, [], 'ps-s-' . $oid, 'runner', $now());
            }
        }
    }
};

$pct = function (array $a, float $p) { sort($a); return $a === [] ? null : $a[max(0, (int) ceil(count($a) * $p) - 1)]; };
$summ = fn (array $rows) => ['n' => count($rows), 'codes' => array_count_values(array_map(fn ($r) => (string) $r['code'], $rows)),
    'bytes_median' => $pct(array_column($rows, 'bytes'), 0.5), 'bytes_max' => max(array_column($rows, 'bytes') ?: [0]),
    'queries_median' => $pct(array_column($rows, 'q'), 0.5), 'queries_max' => max(array_column($rows, 'q') ?: [0]),
    'ms_median' => $pct(array_column($rows, 'ms'), 0.5), 'ms_p95' => $pct(array_column($rows, 'ms'), 0.95),
    'mem_kb_median' => $pct(array_column($rows, 'mem_kb'), 0.5), 'mem_kb_max' => max(array_column($rows, 'mem_kb') ?: [0]),
    'cpu_ms_median' => $pct(array_column($rows, 'cpu_ms'), 0.5), 'cpu_ms_p95' => $pct(array_column($rows, 'cpu_ms'), 0.95)];

/** Where the bytes of a feed go: top-level keys, and per-item keys summed over every item view (any depth). */
$anatomy = function (string $json) {
    $d = json_decode($json, true);
    $top = [];
    foreach ((array) $d as $k => $v) { $top[$k] = strlen(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
    arsort($top);
    $items = []; $count = 0;
    $walk = function ($node) use (&$walk, &$items, &$count) {
        if (! is_array($node)) { return; }
        if (isset($node['line']) && (isset($node['service']) || isset($node['work_item_id']))) {
            $count++;
            foreach ($node as $k => $v) { $items[$k] = ($items[$k] ?? 0) + strlen(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
            return;
        }
        if (isset($node['work_item_id'], $node['version'])) {
            $count++;
            foreach ($node as $k => $v) { $items[$k] = ($items[$k] ?? 0) + strlen(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
            return;
        }
        foreach ($node as $v) { $walk($v); }
    };
    $walk($d);
    arsort($items);
    return ['top_level_bytes' => $top, 'item_views' => $count, 'bytes_per_item_view' => $count ? (int) round(array_sum($items) / $count) : 0,
        'item_key_bytes' => array_slice($items, 0, 12, true)];
};

$feeds = [
    'station_hot' => ['sim_hot', '/kitchen/monitor/feed?station=' . $stations['HOT']],
    'expo_operational' => ['sim_supervisor', '/kitchen/expo/feed?mode=operational'],
    'collection' => ['sim_waiter', '/kitchen/expo/collection/feed'],
    'runner' => ['sim_runner2', '/kitchen/service/feed'],
];
$results = [];
$active = 0;
foreach ($scales as $target) {
    $before = DB::connection('mysql')->table('kitchen_source_orders')->pluck('id')->all();
    $addOrders($target - $active);
    $active = $target;
    $new = DB::connection('mysql')->table('kitchen_source_orders')->whereNotIn('id', $before)->pluck('id')->all();
    $progress($new);
    $state = ['active_orders' => DB::connection('mysql')->table('kitchen_source_orders')->count(),
        'work_items' => WorkItem::query()->count(), 'by_status' => WorkItem::query()->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status')->all(),
        'service_lines' => DB::connection('mysql')->table('kitchen_service_lines')->count()];
    $step = ['active_orders_target' => $target, 'state' => $state, 'feeds' => []];
    foreach ($feeds as $name => [$user, $uri]) {
        $initial = []; $unchanged = []; $changed = [];
        $send($user, 'GET', $uri);   // warm-up (opcode cache, first-use costs): not counted
        for ($i = 0; $i < 12; $i++) { $initial[] = $send($user, 'GET', $uri); }
        $first = json_decode($initial[0]['body'], true);
        $version = $first['version'] ?? null;
        for ($i = 0; $i < 12; $i++) { $unchanged[] = $send($user, 'GET', $uri . (str_contains($uri, '?') ? '&' : '?') . 'since=' . urlencode((string) $version)); }
        for ($i = 0; $i < 4; $i++) {
            // One small real change (a new order arrives), then the screen asks with the version it had.
            $cur = json_decode($send($user, 'GET', $uri)['body'], true)['version'] ?? null;
            $addOrders(1);
            $active++;
            $changed[] = $send($user, 'GET', $uri . (str_contains($uri, '?') ? '&' : '?') . 'since=' . urlencode((string) $cur));
        }
        $flags = array_intersect_key((array) $first, array_flip(['truncated', 'limited', 'more', 'over_limit', 'total_groups', 'shown_groups', 'counts', 'filter_required']));
        $bad = array_filter(array_merge($initial, $unchanged, $changed), fn ($r) => $r['code'] !== 200);
        if ($bad) { fwrite(STDERR, "scale $target $name: non-200 replies " . json_encode(array_count_values(array_map(fn ($r) => (string) $r['code'], $bad))) . "\n"); exit(2); }
        $step['feeds'][$name] = ['initial' => $summ($initial), 'unchanged' => $summ($unchanged), 'changed' => $summ($changed),
            'changed_all_full' => count(array_filter($changed, fn ($r) => ! str_contains($r['body'], '"unchanged":true'))) === count($changed),
            'anatomy' => $anatomy($initial[0]['body']), 'limit_flags' => $flags];
        file_put_contents("$outDir/sample-{$target}-{$name}.json", $initial[0]['body']);
    }
    $results[] = $step;
    echo "scale $target done: " . json_encode(array_map(fn ($f) => [$f['initial']['bytes_median'], $f['initial']['ms_median'], $f['initial']['ms_p95'], $f['initial']['queries_median']], $step['feeds'])) . "\n";
}
file_put_contents("$outDir/summary.json", json_encode(['generated_at' => $now(), 'php' => PHP_VERSION, 'database' => 'simulation SQLite (KITCHEN_SIMULATION=1)',
    'note' => 'In-process HTTP kernel (middleware, permissions, JSON). Latency excludes network and TLS. SQLite, not MariaDB.', 'steps' => $results], JSON_PRETTY_PRINT));
echo "done\n";
