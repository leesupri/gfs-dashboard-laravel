<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Simulation\KitchenSimulator;
use App\Services\Kitchen\Simulation\SimulationMode;
use App\Services\Kitchen\Simulation\SyntheticQuinosSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 3 development simulation (phase3-implementation.md, 9): the scripted scenarios run against
 * in-memory SQLite here, exactly as `kitchen:simulate verify` runs them against the simulation files.
 */
class KitchenSimulationTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
    }

    public function test_every_scripted_scenario_passes(): void
    {
        $checks = (new KitchenSimulator())->verify(Carbon::parse('2026-12-20 11:00:00'));

        $this->assertGreaterThanOrEqual(30, count($checks));
        $failed = array_filter($checks, fn ($c) => ! $c['pass']);
        $this->assertSame([], array_values(array_map(fn ($c) => "{$c['scenario']}: {$c['check']} ({$c['detail']})", $failed)));
        $this->assertContains('S9 cancelled and partially voided items', array_column($checks, 'scenario'));
        $this->assertGreaterThan(5, WorkItem::query()->count());
    }

    public function test_the_simulation_refuses_anything_but_isolated_sqlite(): void
    {
        config(['database.connections.reports_mysql' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'database' => 'db_gundaling', 'username' => 'x', 'password' => '']]);
        DB::purge('reports_mysql');
        try {
            new KitchenSimulator();
            $this->fail('a MySQL "Quinos" must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('is not SQLite', $e->getMessage());
        }
        $this->expectException(RuntimeException::class);
        SyntheticQuinosSchema::create(Schema::connection('reports_mysql'));
    }

    public function test_simulation_mode_is_refused_outside_local_and_testing(): void
    {
        putenv(SimulationMode::ENV . '=1');
        config(['app.env' => 'production']);
        try {
            SimulationMode::apply($this->app);
            $this->fail('simulation must be refused in production');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('only with APP_ENV local or testing', $e->getMessage());
        } finally {
            putenv(SimulationMode::ENV);
            config(['app.env' => 'testing']);
        }
        $this->assertFalse(SimulationMode::active());
    }

    public function test_the_command_refuses_without_the_simulation_flag_outside_tests(): void
    {
        $this->app['env'] = 'local';
        $this->artisan('kitchen:simulate', ['action' => 'status'])->expectsOutputToContain('Refused')->assertFailed();
    }
}
