<?php

namespace App\Console\Commands;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\WorkItem;
use App\Services\Kitchen\Simulation\AnalyticsScenario;
use App\Services\Kitchen\Simulation\KitchenSimulator;
use App\Services\Kitchen\Simulation\SimulationMode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Development-only Live Kitchen Monitor simulation (phase3-implementation.md, 9).
 * Needs KITCHEN_SIMULATION=1 in the process environment and APP_ENV local; every database it
 * touches is a SQLite file in storage/app/kitchen-simulation. Never Quinos, never db_gfs_dashboard.
 *
 *   KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify     fresh databases, scripted scenarios, results
 *   KITCHEN_SIMULATION=1 php artisan kitchen:simulate order HOT  a new synthetic order now
 *   KITCHEN_SIMULATION=1 php artisan kitchen:simulate collect    one collection and check now
 *   KITCHEN_SIMULATION=1 php artisan kitchen:simulate live       orders and collection for --minutes
 *   KITCHEN_SIMULATION=1 php artisan kitchen:simulate status
 *
 * Analytics profile (Phase 6C.2 acceptance), its own directory storage/app/kitchen-simulation-analytics:
 *   KITCHEN_SIMULATION=1 KITCHEN_SIMULATION_PROFILE=analytics php artisan kitchen:simulate analytics
 *       fresh analytics databases, the deterministic analytics scenario (simulated times), its verification
 *   KITCHEN_SIMULATION=1 KITCHEN_SIMULATION_PROFILE=analytics php artisan kitchen:simulate analytics-heartbeat
 *       marks the simulated collector current (screenshots taken minutes after the build)
 * The operational actions are refused in the analytics profile and the analytics actions outside it.
 */
class KitchenSimulate extends Command
{
    protected $signature = 'kitchen:simulate {action=status : verify|setup|order|collect|live|status|analytics|analytics-heartbeat}
        {station=HOT : station code for order (HOT, BAR, PASTRY)}
        {--items=2 : items per synthetic order}
        {--minutes=5 : how long live runs}
        {--json : verify results as JSON}';

    protected $description = 'Development-only Kitchen Monitor simulation on synthetic SQLite databases (KITCHEN_SIMULATION=1)';

    public function handle(): int
    {
        try {
            SimulationMode::assertIsolated();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line('<fg=yellow>SIMULATION</> — synthetic data in ' . SimulationMode::directory() . '. Quinos and the application database are not used.');
        $action = (string) $this->argument('action');
        $analyticsAction = in_array($action, ['analytics', 'analytics-heartbeat'], true);
        if (SimulationMode::analytics() !== $analyticsAction && $action !== 'status') {
            $this->error($analyticsAction
                ? 'Refused: run the analytics scenario with ' . SimulationMode::PROFILE_ENV . '=analytics (its own directory). Nothing was written.'
                : 'Refused: the operational simulation does not run in the analytics profile. Nothing was written.');

            return self::FAILURE;
        }

        return match ($action) {
            'analytics' => $this->analytics(),
            'analytics-heartbeat' => $this->analyticsHeartbeat(),
            'verify' => $this->verify(),
            'setup' => $this->setup(false),
            'order' => $this->order(),
            'collect' => $this->collectNow(),
            'live' => $this->live(),
            'status' => $this->status(),
            default => $this->invalid(),
        };
    }

    private function migrate(): void
    {
        Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);
        Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]);
    }

    private function setup(bool $fresh): int
    {
        $sim = new KitchenSimulator();
        if ($fresh) {
            $sim->wipe();
        }
        $this->migrate();
        $passwords = $sim->setup();
        $this->writeAccounts($passwords);
        $this->info('Simulation databases ready.');

        return self::SUCCESS;
    }

    private function verify(): int
    {
        $sim = new KitchenSimulator();
        $sim->wipe();
        $this->migrate();
        $started = microtime(true);
        $checks = $sim->verify();
        $elapsed = microtime(true) - $started;
        $this->writeAccounts($this->resetPasswords());
        if ($this->option('json')) {
            $this->line(json_encode(['checks' => $checks, 'seconds' => round($elapsed, 2)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->table(['Scenario', 'Check', 'Result', 'Detail'], array_map(fn ($c) => [$c['scenario'], $c['check'], $c['pass'] ? '<fg=green>pass</>' : '<fg=red>FAIL</>',
                mb_strimwidth($c['detail'], 0, 110, '…')], $checks));
        }
        $failed = count(array_filter($checks, fn ($c) => ! $c['pass']));
        $this->line(sprintf('%d check(s), %d failed, %.1f s.', count($checks), $failed, $elapsed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** The deterministic analytics scenario: fresh analytics-profile databases, the scenario, the plan against KitchenMetrics. */
    private function analytics(): int
    {
        AnalyticsScenario::assertProfile();
        $sim = new KitchenSimulator();
        $sim->wipe();   // the analytics profile's own files only (assertIsolated + profile)
        $this->migrate();
        $started = microtime(true);
        $scenario = new AnalyticsScenario();
        $passwords = $scenario->build();
        $built = microtime(true) - $started;
        $checks = $scenario->verify();
        $elapsed = microtime(true) - $started;
        $file = SimulationMode::directory() . '/accounts.txt';
        $lines = ['Kitchen analytics simulation accounts (analytics profile database only; regenerated by kitchen:simulate analytics).', ''];
        foreach ($passwords as $u => $p) {
            $lines[] = sprintf('%-20s %s  (%s)', $u, $p, implode(', ', AnalyticsScenario::ACCOUNTS[$u][2]) ?: 'no station / all-station permission');
        }
        file_put_contents($file, implode("\n", $lines) . "\n");
        $this->line('Analytics simulation account passwords: ' . $file);
        file_put_contents(SimulationMode::directory() . '/verification.json', json_encode(['anchor' => $scenario->anchor(), 'checks' => $checks,
            'build_seconds' => round($built, 2), 'seconds' => round($elapsed, 2)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        if ($this->option('json')) {
            $this->line(json_encode(['anchor' => $scenario->anchor(), 'checks' => $checks, 'seconds' => round($elapsed, 2)], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->table(['Scenario', 'Check', 'Result', 'Detail'], array_map(fn ($c) => [$c['scenario'], $c['check'], $c['pass'] ? '<fg=green>pass</>' : '<fg=red>FAIL</>',
                mb_strimwidth($c['detail'], 0, 120, '…')], $checks));
        }
        $failed = count(array_filter($checks, fn ($c) => ! $c['pass']));
        $this->line(sprintf('Anchor %s: %d check(s), %d failed; built in %.1f s, %.1f s in all.', $scenario->anchor(), count($checks), $failed, $built, $elapsed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function analyticsHeartbeat(): int
    {
        AnalyticsScenario::heartbeat();
        $this->info('Simulated collector marked current at ' . now()->format('Y-m-d H:i:s') . '.');

        return self::SUCCESS;
    }

    private function order(): int
    {
        $this->ensureReady();
        $r = (new KitchenSimulator())->liveOrder(strtoupper((string) $this->argument('station')), (int) $this->option('items'));
        $this->info(sprintf('Order sent: bill %d, kitchen order %d, table %s, %d line(s); collection %s.', $r['bill'], $r['kitchen_order'], $r['table'], count($r['lines']), $r['collector']));

        return self::SUCCESS;
    }

    private function collectNow(): int
    {
        $this->ensureReady();
        $r = (new KitchenSimulator())->liveCollect();
        $this->info('Collection ' . $r['collector'] . '; acknowledgement check: ' . json_encode(array_diff_key($r['monitor'], ['skipped' => 1]))
            . '; workflow check: ' . json_encode($r['workflow']['by_code'] ?? $r['workflow']));

        return self::SUCCESS;
    }

    /** Keeps the simulated collector live and sends an order every ~45 s, for screenshots and manual testing. */
    private function live(): int
    {
        $this->ensureReady();
        $sim = new KitchenSimulator();
        $until = time() + 60 * max(1, (int) $this->option('minutes'));
        $nextOrder = time();
        $codes = array_keys(KitchenSimulator::STATIONS);
        while (time() < $until) {
            try {
                if (time() >= $nextOrder) {
                    $r = $sim->liveOrder($codes[array_rand($codes)], random_int(1, 3));
                    $this->line(date('H:i:s') . " order {$r['kitchen_order']} (table {$r['table']})");
                    $nextOrder = time() + random_int(35, 55);
                } else {
                    $sim->liveCollect();
                }
            } catch (\Illuminate\Database\QueryException $e) {
                $this->warn(date('H:i:s') . ' simulation database busy; retrying next round');   // SQLite: one writer at a time
            }
            sleep(5);
        }

        return self::SUCCESS;
    }

    private function status(): int
    {
        if (! Schema::connection('mysql')->hasTable('kitchen_work_items')) {
            $this->warn('Not set up. Run: KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify');

            return self::SUCCESS;
        }
        $this->table(['What', 'Count'], [
            ['kitchen lines', SourceLine::query()->count()],
            ['work items', WorkItem::query()->count()],
            ['pending', WorkItem::query()->where('status', 'pending')->count()],
            ['acknowledged', WorkItem::query()->where('status', 'acknowledged')->count()],
            ['WF_ACK_OVERDUE', ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->count()],
        ]);

        return self::SUCCESS;
    }

    private function invalid(): int
    {
        $this->error('Unknown action. Use verify, setup, order, collect, live or status.');

        return self::INVALID;
    }

    private function ensureReady(): void
    {
        if (! Schema::connection('mysql')->hasTable('kitchen_work_items')) {
            $this->migrate();
            $this->writeAccounts((new KitchenSimulator())->setup());
        }
    }

    /** New random passwords for the simulation accounts (simulation database only). @return array<string, string> */
    private function resetPasswords(): array
    {
        $out = [];
        foreach (array_keys(KitchenSimulator::STAFF) as $u) {
            $out[$u] = \Illuminate\Support\Str::password(16, symbols: false);
            \App\Models\StaffUser::query()->where('username', $u)->update(['password' => \Illuminate\Support\Facades\Hash::make($out[$u])]);
        }

        return $out;
    }

    /** Simulation accounts exist only in the simulation database; their passwords are written to a file, never printed. */
    private function writeAccounts(array $passwords): void
    {
        if ($passwords === []) {
            return;
        }
        $file = SimulationMode::directory() . '/accounts.txt';
        $lines = ["Kitchen Monitor simulation accounts (simulation database only; regenerated by kitchen:simulate verify).", ''];
        foreach ($passwords as $u => $p) {
            $lines[] = sprintf('%-16s %s  (%s)', $u, $p, implode(', ', KitchenSimulator::STAFF[$u][2]) ?: 'all stations');
        }
        file_put_contents($file, implode("\n", $lines) . "\n");
        $this->line('Simulation account passwords: ' . $file);
    }
}
