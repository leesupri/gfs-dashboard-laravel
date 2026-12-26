<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\SourceOrder;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Source\ReadOnlyQuery;
use App\Services\Kitchen\Source\SourceGuard;
use App\Services\Kitchen\Source\SourceRefusedException;
use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Safety: migrations never reach Quinos or production, the collector never reads a production
 * or non-local Quinos without the gate flag, only read-only SQL is possible, everything
 * automatic is off by default, and a dry run writes nothing.
 */
class KitchenSafetyTest extends TestCase
{
    use KitchenQuinosFixture;
    use WithConsoleEvents;   // console events are rerouted outside tests; here they must be asked for

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
    }

    private function asProduction(): void
    {
        $this->app['env'] = 'production';
    }

    // ── Migrations ──────────────────────────────────────────────────────────────────

    public function test_kitchen_migrations_are_not_in_the_default_migration_path(): void
    {
        $this->assertFalse(Schema::connection('reports_mysql')->hasTable('kitchen_source_orders'));
        $this->assertSame([], array_filter(glob(database_path('migrations/*kitchen*')), 'is_file'));
        $files = glob(database_path('migrations/kitchen/*.php'));
        $this->assertCount(20, $files);   // Phase 1: 3, Phase 1A: exceptions + investigation indexes, Phase 2: stations + finding steps, Phase 3: rule categories + monitor, Phase 4: category names + preparation workflow, Phase 5: recovery, Phase 5A: work-item workflow mode, Phase 6A: expo coordination, Phase 6B: service, Phase 6C.1A: bill business date + analytics activity indexes, Phase 6C.2C: routing rules, Phase 6C.2F: routing responsibility, Phase 6E.4B.1: staff observations
        foreach ($files as $file) {
            $this->assertStringContainsString('KitchenMigrationGuard::assertSafe', file_get_contents($file), basename($file) . ' must be guarded');
        }
    }

    public function test_kitchen_identifiers_fit_the_mysql_64_character_limit_and_migrations_roll_back(): void
    {
        // SQLite accepts any length; MySQL/MariaDB refuse identifiers over 64 characters (error 1059).
        // A default index name over the limit stopped 2026_12_22_000002 half-way on a local MariaDB.
        $names = collect(DB::connection('mysql')->select("SELECT name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'"))->pluck('name');
        $this->assertGreaterThan(50, $names->count());
        $this->assertSame([], $names->filter(fn ($n) => strlen($n) > 64)->values()->all());

        // Every down() works, including the named indexes, and the chain migrates again.
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]));
        $this->assertFalse(Schema::connection('mysql')->hasTable('kitchen_sales_line_snapshots'));
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]));
        $this->assertTrue(Schema::connection('mysql')->hasIndex('kitchen_sales_line_snapshots', 'kitchen_sales_lines_employee_created_index'));
    }

    public function test_migration_guard_refuses_the_quinos_connection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is the Quinos connection');
        KitchenMigrationGuard::assertSafe('reports_mysql');
    }

    public function test_migration_guard_refuses_a_database_that_holds_quinos_tables(): void
    {
        config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('other')->create('tbl_sales', fn ($t) => $t->integer('id'));
        $this->expectExceptionMessage('contains the Quinos table [tbl_sales]');
        KitchenMigrationGuard::assertSafe('other');
    }

    public function test_migration_guard_refuses_production_and_forbidden_or_quinos_mysql_targets(): void
    {
        $mysql = ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'db_gfs_dashboard', 'username' => 'gfs_app'];
        config([
            'database.connections.reports_mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'db_gundaling', 'username' => 'gfs_read'],
            'database.connections.prod_app' => ['host' => 'gfs_mysql'] + $mysql,
            'database.connections.same_db' => ['database' => 'DB_GUNDALING'] + $mysql,
            'database.connections.same_user' => ['username' => 'gfs_read'] + $mysql,
        ]);
        foreach (['prod_app' => 'forbidden application-database host', 'same_db' => 'same name as the Quinos database',
            'same_user' => 'uses the Quinos account'] as $conn => $why) {
            try {
                KitchenMigrationGuard::assertSafe($conn);
                $this->fail("$conn was not refused");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }

        $this->asProduction();
        config(['database.connections.app_file' => ['driver' => 'sqlite', 'database' => storage_path('none.sqlite'), 'prefix' => '']]);
        $this->expectExceptionMessage('APP_ENV is production');
        KitchenMigrationGuard::assertSafe('app_file');
    }

    public function test_no_migrate_command_may_target_quinos(): void
    {
        foreach ([['--path' => 'database/migrations/kitchen'], []] as $extra) {
            try {
                Artisan::call('migrate', ['--database' => 'reports_mysql', '--force' => true] + $extra);
                $this->fail('migrate --database=reports_mysql was not refused');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('is the Quinos connection', $e->getMessage());
            }
        }
        $this->assertFalse(Schema::connection('reports_mysql')->hasTable('migrations'));
        $this->assertFalse(Schema::connection('reports_mysql')->hasTable('kitchen_collector_state'));
    }

    public function test_kitchen_migrations_must_be_recorded_on_the_kitchen_connection(): void
    {
        config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('other');   // what migrate --database=other does while it runs
        try {
            $this->expectExceptionMessage('run with --database=mysql');
            KitchenMigrationGuard::assertSafe();
        } finally {
            DB::setDefaultConnection('mysql');
        }
    }

    // ── Source guard ────────────────────────────────────────────────────────────────

    public function test_collector_refuses_quinos_in_production_without_the_gate_flag(): void
    {
        $this->asProduction();
        $run = app(CollectorRunner::class)->run('manual', false);

        $this->assertSame(['refused', 'production_source_not_allowed'], [$run->status, $run->error_code]);
        $this->assertNull(CollectorState::query()->find('kitchen_lines'));
    }

    public function test_development_source_must_be_the_local_copy(): void
    {
        config(['database.connections.remote' => ['driver' => 'mysql', 'host' => '192.168.1.20', 'database' => 'db_gundaling',
            'username' => 'gfs_read', 'password' => 'x']]);
        $this->expectException(SourceRefusedException::class);
        $this->expectExceptionMessage('must be the local copy');
        (new SourceGuard())->check(DB::connection('remote'));   // refused before any connection is opened
    }

    public function test_grant_check_flags_every_privilege_that_can_write(): void
    {
        $this->assertSame([], SourceGuard::writePrivileges([
            'GRANT USAGE ON *.* TO `gfs_read`@`%` IDENTIFIED BY PASSWORD \'*HASH\'',
            'GRANT SELECT ON `db_gundaling`.* TO `gfs_read`@`%`',
        ]));
        $this->assertEqualsCanonicalizing(['INSERT', 'UPDATE', 'GRANT OPTION'], SourceGuard::writePrivileges([
            'GRANT SELECT, INSERT, UPDATE ON `db_gundaling`.* TO `x`@`%` WITH GRANT OPTION',
        ]));
        $this->assertSame(['ALL PRIVILEGES'], SourceGuard::writePrivileges(['GRANT ALL PRIVILEGES ON *.* TO `root`@`localhost`']));
        $this->assertSame(['ROLE'], SourceGuard::writePrivileges(['GRANT `app_role` TO `x`@`%`']));
    }

    public function test_initial_look_back_is_refused_in_production(): void
    {
        $this->asProduction();
        $this->artisan('kitchen:collect --init-lookback-ids=100')->assertExitCode(2);
        $this->artisan('kitchen:dry-run --init-lookback-ids=100')->assertExitCode(2);
        $this->assertSame(0, CollectorRun::query()->count());
    }

    /** @return list<array{0: string}> */
    public static function forbiddenStatements(): array
    {
        return [
            ['INSERT INTO tbl_sales (id) VALUES (1)'],
            ['UPDATE tbl_printers SET kitchenDisplay = 0'],
            ['DELETE FROM tbl_kitchen_orders'],
            ['SELECT * FROM tbl_items'],
            ['SELECT id, image FROM tbl_items'],
            ['SELECT id, pin FROM tbl_employees'],
            ['SELECT id FROM tbl_sales; DROP TABLE tbl_sales'],
            ['SELECT id FROM tbl_sales FOR UPDATE'],
            ['SELECT SLEEP(5)'],
            ['CALL something()'],
        ];
    }

    #[DataProvider('forbiddenStatements')]
    public function test_read_only_query_refuses_anything_but_a_plain_select($sql): void
    {
        $this->expectException(LogicException::class);
        (new ReadOnlyQuery(DB::connection('reports_mysql')))->select($sql);
    }

    // ── Off by default ──────────────────────────────────────────────────────────────

    public function test_collector_is_off_by_default_and_not_scheduled(): void
    {
        $this->assertFalse(config('kitchen.collector.enabled'));
        $this->assertFalse(config('kitchen.collector.allow_production_source'));
        $this->assertFalse(config('kitchen.migrations.allow_production'));
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'kitchen:'));
        $this->assertCount(0, $events);

        $this->artisan('kitchen:collect --scheduled')->assertExitCode(0);
        $this->assertSame(0, CollectorRun::query()->count());
        $this->assertNull(CollectorState::query()->find('collector'));
    }

    public function test_enabling_the_collector_schedules_it_every_minute_with_run_pruning(): void
    {
        config(['kitchen.collector.enabled' => true]);
        require base_path('routes/console.php');   // the schedule is defined when routes load

        $kitchen = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'kitchen:collect'));
        $this->assertCount(1, $kitchen);
        $this->assertSame('* * * * *', $kitchen->first()->expression);
        $this->assertStringContainsString('--scheduled', (string) $kitchen->first()->command);
        $prune = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'CollectorRun'));
        $this->assertCount(1, $prune);
    }

    public function test_old_collector_runs_are_pruned(): void
    {
        CollectorRun::query()->create(['trigger' => 'scheduled', 'status' => 'ok', 'started_at' => now()->subDays(31)]);
        CollectorRun::query()->create(['trigger' => 'scheduled', 'status' => 'ok', 'started_at' => now()->subDays(29)]);
        $this->artisan('model:prune', ['--model' => [CollectorRun::class]])->assertExitCode(0);
        $this->assertSame(1, CollectorRun::query()->count());
    }

    public function test_collect_command_runs_one_manual_cycle(): void
    {
        $this->artisan('kitchen:collect')->assertExitCode(0);
        $this->assertSame('ok', CollectorRun::query()->latest('id')->value('status'));
    }

    // ── Dry run and health ──────────────────────────────────────────────────────────

    public function test_dry_run_writes_nothing_to_the_application_database(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');

        $this->artisan('kitchen:dry-run --init-lookback-ids=1000 --json')->assertExitCode(0)
            ->expectsOutputToContain('"kitchen_orders": 1');

        $this->assertSame('mysql', config('kitchen.app_connection'));
        $this->assertSame(0, SourceOrder::query()->count());
        $this->assertSame(0, CollectorRun::query()->count());
        $this->assertNull(CollectorState::query()->find('collector'));
    }

    public function test_health_reports_state_and_probes_through_the_guard(): void
    {
        $this->artisan('kitchen:collect')->assertExitCode(0);
        $this->artisan('kitchen:health --probe')->assertExitCode(0)->expectsOutputToContain('Status: ok')
            ->expectsOutputToContain('Probe: ok');

        $this->asProduction();
        app()->forgetInstance(SourceGuard::class);
        $this->artisan('kitchen:health --probe')->assertExitCode(0)->expectsOutputToContain('production_source_not_allowed');
    }

    public function test_health_without_kitchen_tables(): void
    {
        foreach (array_reverse(glob(database_path('migrations/kitchen/*.php'))) as $f) {
            (require $f)->down();
        }
        $this->artisan('kitchen:health')->assertExitCode(0)->expectsOutputToContain('The kitchen tables do not exist');
        $this->artisan('kitchen:collect')->assertExitCode(1);
    }
}
