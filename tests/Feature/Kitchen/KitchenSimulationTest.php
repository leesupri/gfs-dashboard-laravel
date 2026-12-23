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
 * Phase 3 and 4 development simulation (phase3-implementation.md, 9; phase4-implementation.md, 11): the scripted scenarios run against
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

        $this->assertGreaterThanOrEqual(150, count($checks));   // Phase 3: S1-S10; Phase 4: S11-S22; Phase 5: S23-S30; Phase 6A: S31-S44; Phase 6B: S45-S57
        $failed = array_filter($checks, fn ($c) => ! $c['pass']);
        $this->assertSame([], array_values(array_map(fn ($c) => "{$c['scenario']}: {$c['check']} ({$c['detail']})", $failed)));
        $this->assertContains('S9 cancelled and partially voided items', array_column($checks, 'scenario'));
        foreach (['S15 cancellation at every workflow stage', 'S18 two staff on one order, repeated and stale submissions', 'S22 restricted, display-only and supervisor accounts',
            'S23 missing ticket with valid evidence, several items and modifiers', 'S27 source change between preview, authorisation and handoff', 'S30 restricted accounts, Quinos reprint record and no Quinos access',
            'S31 single-station and multi-station orders, one item at two stations', 'S35 acknowledgement-only station and mixed tracking modes',
            'S39 collector outage and recovery on the Expo', 'S40 restricted staff, concurrent station updates while Expo refreshes, no Quinos queries',
            'S41 confirm after a reduction: station and Expo read the same readiness', 'S42 ready orders past ten minutes and past the display boundary; imported records',
            'S43 closed bill with open kitchen work: informational, after the grace period', 'S44 no full Ready while a kitchen record is missing or collection is stale',
            'S45 full service: ready, collected, served by the same runner', 'S46 partial collection and partial service keep every quantity apart',
            'S47 several runners, different collector and server, shared pass screen', 'S48 direct service needs explicit evidence', 'S49 takeaway: collected, then handed over',
            'S50 shared item, additional order and scheduled dessert', 'S51 returns, redelivery and incorrect delivery', 'S52 cancellation at every stage',
            'S53 table changes and transfers after collection', 'S54 collector interruption: new collection blocked, provisional records only', 'S55 duplicate, overlapping and concurrent submissions',
            'S56 restricted and display-only accounts; missing or uncertain evidence; investigation timeline',
            'S57 acceptance decisions: withdrawal, waiter returns, verified order types, explicit partial release, outstanding deliveries'] as $scenario) {
            $this->assertContains($scenario, array_column($checks, 'scenario'));
        }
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
