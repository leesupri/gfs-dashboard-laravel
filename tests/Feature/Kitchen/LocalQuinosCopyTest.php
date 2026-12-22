<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Source\ReadOnlyQuery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * OPT-IN: runs the collector against the LOCAL Quinos copy (MariaDB on 127.0.0.1, database
 * db_gundaling, read-only account gfs_read) and writes to an in-memory SQLite database.
 *
 *   KITCHEN_LOCAL_QUINOS=1 php artisan test tests/Feature/Kitchen/LocalQuinosCopyTest.php
 *
 * Skipped unless KITCHEN_LOCAL_QUINOS=1. Refuses to run unless the Quinos connection is exactly
 * that local copy with that account. Nothing is written to Quinos or to the application database.
 */
class LocalQuinosCopyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('KITCHEN_LOCAL_QUINOS') !== '1') {
            $this->markTestSkipped('Opt-in: set KITCHEN_LOCAL_QUINOS=1 to read the local Quinos copy.');
        }
        $q = config('database.connections.reports_mysql');
        if (! in_array($q['driver'] ?? null, ['mysql', 'mariadb'], true) || ($q['host'] ?? null) !== '127.0.0.1'
            || ($q['database'] ?? null) !== 'db_gundaling' || ($q['username'] ?? null) !== 'gfs_read') {
            $this->markTestSkipped('Refused: reports_mysql is not the local copy (127.0.0.1 / db_gundaling / gfs_read).');
        }
        $user = (string) ((new ReadOnlyQuery(DB::connection('reports_mysql')))->select('SELECT CURRENT_USER() AS u')[0]['u'] ?? '');
        if (! str_starts_with($user, 'gfs_read@')) {
            $this->markTestSkipped('Refused: the Quinos account is not gfs_read.');
        }

        // Application database: throw-away in-memory SQLite, never the local MySQL app database.
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.default' => 'mysql', 'kitchen.app_connection' => 'mysql', 'cache.default' => 'array']);
        DB::purge('mysql');
        Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]);
    }

    public function test_collects_and_matches_the_local_copy_read_only(): void
    {
        $quinos = DB::connection('reports_mysql');
        $max = fn () => $quinos->selectOne('SELECT MAX(id) AS m FROM tbl_kitchen_order_lines')->m;
        $before = $max();
        $quinos->enableQueryLog();

        $runner = app(CollectorRunner::class);
        foreach (range(1, 3) as $i) {
            $run = $runner->run('manual', false, ['init_lookback_ids' => 2000]);
            $this->assertSame('ok', $run->status, (string) $run->error_code);
        }

        foreach (array_column($quinos->getQueryLog(), 'query') as $sql) {
            $this->assertMatchesRegularExpression('/^\s*(SELECT|SHOW GRANTS)\s/i', $sql);
        }
        $this->assertSame($before, $max());

        $lines = SourceLine::query()->get();
        $this->assertGreaterThan(0, SourceOrder::query()->count());
        $this->assertGreaterThan(0, $lines->count());
        $this->assertSame(0, $lines->where('routing_status', 'ambiguous')->count());
        $this->assertGreaterThan(0.9, $lines->where('match_status', 'linked')->count() / $lines->count());
        $this->assertGreaterThan(0, LineLink::query()->where('confidence', 'high')->count());
    }
}
