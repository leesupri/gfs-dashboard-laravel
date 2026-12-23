<?php
// Phase 6C.1A: where the optimised cohort calculation spends its time (phase6c1a-implementation.md, section 5).
// SYNTHETIC SQLite benchmark file only; every other connection is pointed at an in-memory SQLite database.
//   php profile-after.php <storage/app/kitchen-acceptance/...sqlite> <days> <out.json>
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
use Illuminate\Support\Facades\DB;

[$file, $days, $out] = [$argv[1] ?? '', (int) ($argv[2] ?? 30), $argv[3] ?? ''];
$real = realpath($file) ?: '';
if (! str_ends_with($file, '.sqlite') || ! str_contains(str_replace('\\', '/', $real), 'storage/app/kitchen-acceptance/') || $out === '') {
    fwrite(STDERR, "usage: profile-after.php <storage/app/kitchen-acceptance/...sqlite> <days> <out.json>\n");
    exit(1);
}
config(['database.connections.kbench' => ['driver' => 'sqlite', 'database' => $real, 'prefix' => '', 'foreign_key_constraints' => false],
    'database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.connections.reports_mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'database.default' => 'kbench', 'kitchen.app_connection' => 'kbench']);
foreach (['mysql', 'reports_mysql', 'kbench'] as $c) {
    DB::purge($c);
}
$sql = 0.0;
$queries = 0;
DB::listen(function ($q) use (&$sql, &$queries) {
    $sql += $q->time;
    $queries++;
});
$last = '2026-12-22';
$w = AnalyticsWindow::days(date('Y-m-d', strtotime($last) - ($days - 1) * 86400), $last, AnalyticsWindow::COHORT, '2026-12-23 06:00:00');
$ds = new AnalyticsDataset(500);

gc_collect_cycles();
memory_reset_peak_usage();
$t0 = hrtime(true);
$chunks = iterator_to_array($ds->cohort($w), false);   // fact building (SQL + row work), kept to time the accumulation apart
$tFacts = (hrtime(true) - $t0) / 1e6;
$sqlFacts = $sql;
$facts = array_sum(array_map(fn ($c) => count($c['items']), $chunks));
$sends = array_sum(array_map(fn ($c) => count($c['sends']), $chunks));

$ctx = ['asOf' => $w->asOfTimestamp(), 'ack' => 300, 'tolerance' => 60, 'clocks' => [], 'scoped' => false];
$t1 = hrtime(true);
$state = new CohortState();
foreach ($chunks as $c) {
    $by = [];
    foreach ($c['items'] as $f) {
        $by[$f['order_id']][] = $f;
    }
    foreach ($c['sends'] as $s) {
        $state->addSend($s, $by[$s['id']] ?? [], $ctx);
    }
}
$tState = (hrtime(true) - $t1) / 1e6;
$t2 = hrtime(true);
$state->figures(null, 300);
$tFigures = (hrtime(true) - $t2) / 1e6;

$r = ['days' => $days, 'sends' => $sends, 'facts' => $facts, 'queries' => $queries,
    'facts_ms' => round($tFacts, 1), 'of_which_sql_ms' => round($sqlFacts, 1), 'facts_php_ms' => round($tFacts - $sqlFacts, 1),
    'accumulate_ms' => round($tState, 1), 'figures_ms' => round($tFigures, 1),
    'us_per_send' => ['sql' => round($sqlFacts * 1000 / max(1, $sends), 1), 'fact_php' => round(($tFacts - $sqlFacts) * 1000 / max(1, $sends), 1),
        'accumulate' => round($tState * 1000 / max(1, $sends), 1)],
    'peak_mb_with_all_chunks_held' => round(memory_get_peak_usage() / 1048576, 1),
    'note' => 'chunks held in memory only for this profile (the calculation streams them); clock evidence left out of the accumulation timing'];
file_put_contents($out, json_encode($r, JSON_PRETTY_PRINT));
echo json_encode($r, JSON_PRETTY_PRINT), "\n";
