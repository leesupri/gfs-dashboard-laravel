<?php
// Scratch (Phase 6C.2): full HTTP requests to /kitchen/analytics against the SYNTHETIC 400-day benchmark copy (kitchen
// tables, read-only use) with an in-memory application database for the staff account. No Quinos, no MariaDB.
//   php bench6c2.php <bench-copy.sqlite> <days> [scope:HOT] [repeat]
chdir('F:/aab/app/gfs-dashboard-laravel');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

[$file, $days] = [$argv[1], (int) $argv[2]];
$scoped = ($argv[3] ?? '') === 'HOT';
$repeat = (int) ($argv[4] ?? 3);
$mem = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
config(['database.connections.kbench' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false],
    'database.connections.mysql' => $mem, 'database.connections.reports_mysql' => $mem, 'database.default' => 'mysql',
    'kitchen.app_connection' => 'kbench', 'session.driver' => 'array', 'cache.default' => 'array', 'logging.default' => 'null']);
foreach (['mysql', 'reports_mysql', 'kbench'] as $c) {
    DB::purge($c);
}
Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);   // application tables (in memory) for the staff account only
$perms = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.monitor.all', 'kitchen.exceptions.view',
        'kitchen.recovery.view', 'kitchen.health.view', 'kitchen.investigation.view'];
$u = StaffUser::create(['name' => 'Bench', 'username' => 'bench', 'password' => 'x', 'is_active' => true]);
foreach ($perms as $p) {
    SecurityPermission::create(['staff_user_id' => $u->id, 'route_name' => $p, 'can_view' => true]);
}
// The scoped run narrows to HOT with the station filter (the same scoped calculation as an assigned viewer, without writing an assignment to the copy).
Carbon::setTestNow(Carbon::parse('2026-12-23 06:00:00', 'Asia/Jakarta'));
$last = '2026-12-22';
$first = date('Y-m-d', strtotime($last) - ($days - 1) * 86400);
$foreign = 0;
$kq = 0;
$writes = 0;
DB::listen(function ($q) use (&$foreign, &$kq, &$writes) {
    if ($q->connectionName === 'kbench') {
        $kq++;
        $writes += preg_match('/^\s*(insert|update|delete|replace|create|alter|drop)/i', $q->sql) ? 1 : 0;
    } elseif ($q->connectionName === 'reports_mysql') {
        $foreign++;
    }
});
$runs = [];
for ($i = 0; $i < $repeat; $i++) {
    app('session')->driver()->put('staff_user_id', $u->id);
    $req = Illuminate\Http\Request::create('/kitchen/analytics', 'GET', ['preset' => 'custom', 'from' => $first, 'to' => $last] + ($scoped ? ['stations' => [1]] : []));
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $kq = 0;
    $t0 = hrtime(true);
    $res = $kernel->handle($req);
    $ms = (hrtime(true) - $t0) / 1e6;
    $html = $res->getContent();
    preg_match('#in ([\d,]+) ms · (\d+) queries#', $html, $m);
    preg_match('#<script type="application/json" id="kitchen-analytics-data">(.*?)</script>#s', $html, $pm);
    $runs[] = ['status' => $res->getStatusCode(), 'response_ms' => round($ms), 'calculation_ms' => (int) str_replace(',', '', $m[1] ?? '0'), 'calc_queries' => (int) ($m[2] ?? 0),
        'kitchen_queries' => $kq, 'peak_mb' => round((memory_get_peak_usage() - $base) / 1048576, 1), 'html_kb' => round(strlen($html) / 1024, 1),
        'payload_kb' => round(strlen($pm[1] ?? '') / 1024, 1)];
    $kernel->terminate($req, $res);
}
$sends = DB::connection('kbench')->table('kitchen_source_orders')->where('source_created_at', '>=', "$first 00:00:00")->where('source_created_at', '<', date('Y-m-d', strtotime($last) + 86400) . ' 00:00:00')->count();
echo json_encode(['days' => $days, 'scope' => $scoped ? 'HOT (station filter)' : 'whole kitchen', 'sends' => $sends, 'runs' => $runs, 'quinos_queries' => $foreign, 'writes' => $writes]), "\n";
