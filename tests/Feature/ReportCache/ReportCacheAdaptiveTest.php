<?php

namespace Tests\Feature\ReportCache;

use App\Models\ReportCacheRun;
use App\Services\Reports\ReportBeingPreparedException;
use App\Services\Reports\ReportCacheHealth;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheMonitor;
use App\Services\Reports\ReportCachePruner;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\ReportQueryProbe;
use Carbon\Carbon;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Sleep;
use Tests\Support\FakeQueryProbe;
use Tests\Support\FakeReportSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 2.1: global background limit, adaptive classification, failure cooldown, slow-source
 * protection, in-flight handling (preparation state, max_stale, reconnects, restarts,
 * unavailable process list), legacy budget reconciliation and monitoring states.
 * In-memory SQLite and a fake Quinos probe only; nothing reaches a real database.
 */
class ReportCacheAdaptiveTest extends TestCase
{
    use IsolatedReportDatabases;

    private const TODAY = ['from' => '2026-10-31', 'to' => '2026-10-31'];
    private const PAST  = ['from' => '2026-10-01', 'to' => '2026-10-01'];

    private FakeQueryProbe $probe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        FakeReportSource::reset();
        $this->at('10:00');

        $this->probe = new FakeQueryProbe();
        $this->app->instance(ReportQueryProbe::class, $this->probe);

        $fake = [
            'name' => 'Fake Light', 'route' => 'dashboard', 'permission' => 'dashboard',
            'source' => FakeReportSource::class, 'strategy' => 'on-demand', 'enabled' => true,
            'calc_version' => 1, 'scope' => 'global', 'weight' => 'light', 'priority' => 1,
            'current' => ['fresh' => 600, 'max_stale' => 1800], 'history' => ['fresh' => 3600, 'max_stale' => 7200],
            'warm' => ['enabled' => true, 'interval' => 600, 'targets' => ['today']],
        ];
        $base = require base_path('config/report_cache.php');
        config(['report_cache' => array_merge($base, [
            'enabled' => true,
            'warming' => true,
            'store'   => 'reports',
            'limits'  => ['lock_wait_seconds' => 1] + $base['limits'],
            'reports' => [
                'fake-light' => $fake,
                'fake-heavy' => ['name' => 'Fake Heavy', 'weight' => 'heavy', 'priority' => 2] + $fake,
            ],
        ])]);
        $this->fresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse("2026-10-31 {$time}:00", 'Asia/Jakarta'));
    }

    /** New service instances (memoised classification etc.); stored records stay. */
    private function fresh(): void
    {
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    private function limits(array $limits): void
    {
        config(['report_cache.limits' => $limits + config('report_cache.limits')]);
        $this->fresh();
    }

    private function cache(): ReportCacheManager
    {
        return app(ReportCacheManager::class);
    }

    private function key(string $report, array $params): string
    {
        return app(ReportCacheKey::class)->make(app(ReportCacheRegistry::class)->get($report), $params);
    }

    /** Measured calculations in the execution history, oldest first. */
    private function runs(string $report, array $durations, string $status = 'success', ?Carbon $at = null): void
    {
        foreach ($durations as $ms) {
            ReportCacheRun::create([
                'report_key' => $report, 'trigger' => 'schedule', 'status' => $status, 'scope_hash' => 'test',
                'date_from' => '2026-10-31', 'date_to' => '2026-10-31', 'duration_ms' => $ms,
                'started_at' => $at ?? now(), 'finished_at' => $at ?? now(),
            ]);
        }
        $this->fresh();
    }

    /** Another process (connection $conn, still open on Quinos) is calculating this entry. */
    private function inFlight(string $report, array $params, int $conn = 777): string
    {
        $key = $this->key($report, $params);
        $this->probe->conn = $conn;
        $this->cache()->gate()->markRunning($key, ['report' => $report, 'trigger' => 'schedule', 'weight' => 'light']);
        $this->probe->conn = 100;
        $this->probe->open[$conn] = true;

        return $key;
    }

    private function storeEntry(string $report, array $params, array $data): void
    {
        $at = now()->getTimestamp();
        $this->cache()->budget()->put($report, $this->key($report, $params),
            ['schema' => 1, 'report' => $report, 'calc' => 1, 'computed_at' => $at, 'duration_ms' => 5, 'data' => $data, 'bytes' => 100],
            7200,
            ['report' => $report, 'params' => $params, 'computed_at' => $at, 'bytes' => 100, 'duration_ms' => 5, 'window' => 'current', 'staff' => null],
        );
    }

    /* ─────────────────────────── global background limit ─────────────────────────── */

    public function test_global_limit_bounds_every_kind_of_background_work(): void
    {
        $this->assertSame(1, $this->cache()->limits()['background_global_slots'], 'default: one at a time');

        $seen  = [];
        $visit = null;
        FakeReportSource::$during = function (array $p) use (&$seen, &$visit) {
            if ($p['from'] !== self::TODAY['from']) {
                return;
            }
            foreach (['schedule', 'stale-refresh', 'manual', 'console'] as $trigger) {
                $r = $this->cache()->refresh('fake-light', self::PAST, $trigger);
                $seen[$trigger] = $r ? 'calculated' : $this->cache()->lastSkipReason();
            }
            $visit = $this->cache()->fetch('fake-light', self::PAST)->state;
        };

        $this->assertNotNull($this->cache()->refresh('fake-heavy', self::TODAY, 'console'));

        $this->assertSame(array_fill_keys(['schedule', 'stale-refresh', 'manual', 'console'], 'Global background limit reached'), $seen,
            'a light report is refused while a heavy one holds the only global slot');
        $this->assertSame('computed', $visit, 'visitors are never limited by background slots');
        $this->assertNotNull($this->cache()->refresh('fake-light', self::PAST, 'schedule', wait: false), 'slot released afterwards');
    }

    public function test_global_limit_reports_usage(): void
    {
        $gate = $this->cache()->gate();
        $this->assertSame(['used' => 0, 'limit' => 1], $gate->globalUsage());

        $this->probe->conn = 8;
        $this->probe->open = [8 => true];
        $release = $gate->acquireSlot('light', ['report' => 'x', 'trigger' => 'schedule']);
        $this->probe->conn = 100;
        $this->assertSame(['used' => 1, 'limit' => 1], $gate->globalUsage());

        $metrics = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(1, $metrics['background_limit_reached']);
        $this->assertSame(1, $metrics['background_active']);

        $release();
        $this->assertSame(['used' => 0, 'limit' => 1], $gate->globalUsage());
    }

    /* ─────────────────────────── adaptive classification ─────────────────────────── */

    public function test_one_isolated_slow_run_does_not_change_the_class(): void
    {
        $this->runs('fake-light', [100, 120, 90, 110, 100, 95, 105, 100, 45000]);
        $c = $this->cache()->adaptive()->classify(app(ReportCacheRegistry::class)->get('fake-light'));

        $this->assertSame('light', $c['effective']);
        $this->assertFalse($c['elevated']);
        $this->assertLessThan(1000, $c['typical_ms']);
    }

    public function test_too_few_samples_keep_the_configured_class(): void
    {
        $this->runs('fake-light', [40000, 40000]); // min_samples = 3
        $c = $this->cache()->adaptive()->classify(app(ReportCacheRegistry::class)->get('fake-light'));

        $this->assertSame('light', $c['effective']);
        $this->assertNull($c['measured']);
        $this->assertSame(2, $c['samples']);
    }

    public function test_old_runs_outside_the_window_are_ignored(): void
    {
        $this->runs('fake-light', [9000, 9000, 9000], at: now()->subHours(80)); // window_hours = 72
        $c = $this->cache()->adaptive()->classify(app(ReportCacheRegistry::class)->get('fake-light'));

        $this->assertSame('light', $c['effective']);
    }

    public function test_consistently_slow_report_is_elevated_and_uses_the_heavy_slot(): void
    {
        $this->limits(['background_global_slots' => 4]); // isolate the weight slot
        $this->runs('fake-light', [6000, 6500, 7000]);
        $c = $this->cache()->adaptive()->classify(app(ReportCacheRegistry::class)->get('fake-light'));

        $this->assertSame(['light', 'heavy', 'heavy', true, 'heavy'], [$c['configured'], $c['measured'], $c['effective'], $c['elevated'], $c['background_weight']]);

        // Another process runs a heavy report: the elevated light report now waits its turn.
        $this->probe->conn = 555;
        $this->probe->open = [555 => true];
        $release = $this->cache()->gate()->acquireSlot('heavy', ['report' => 'other', 'trigger' => 'schedule']);
        $this->probe->conn = 100;

        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
        $this->assertSame('Another heavy report is being calculated', $this->cache()->lastSkipReason());
        $this->assertSame('computed', $this->cache()->fetch('fake-light', self::TODAY)->state, 'pages unaffected');
        $release();
    }

    public function test_moderate_report_warms_only_in_heavy_windows(): void
    {
        $this->runs('fake-light', [1500, 1600, 1700]); // moderate
        $plan = app(ReportCacheWarmer::class)->plan('fake-light', scheduled: true);

        $this->assertSame('skip', $plan[0]['action']);
        $this->assertSame('heavy', $plan[0]['weight']);
        $this->assertSame('moderate', $plan[0]['class']);
        $this->assertStringStartsWith('Outside the processing window for heavy reports (measured as moderate', $plan[0]['reason']);
    }

    public function test_a_report_is_never_made_lighter_than_configured(): void
    {
        $this->runs('fake-heavy', [50, 60, 70, 80]);
        $c = $this->cache()->adaptive()->classify(app(ReportCacheRegistry::class)->get('fake-heavy'));

        $this->assertSame('light', $c['measured']);
        $this->assertSame('heavy', $c['effective']);
        $this->assertSame('heavy', $c['background_weight']);
    }

    public function test_critical_report_gets_no_background_calculation_in_operating_hours(): void
    {
        $this->runs('fake-light', [40000, 41000, 42000]);

        foreach (['schedule', 'stale-refresh', 'manual'] as $trigger) {
            $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, $trigger), $trigger);
            $this->assertSame('Critical slow report: background calculation only outside operating hours', $this->cache()->lastSkipReason());
        }
        $this->assertSame(0, FakeReportSource::$calls);
        $this->assertSame('computed', $this->cache()->fetch('fake-light', self::TODAY)->state, 'a visitor still gets the report');

        $this->at('06:30'); // pre_open window allows heavy work
        $this->fresh();
        $this->assertNotNull($this->cache()->refresh('fake-light', self::PAST, 'schedule'));
    }

    /* ─────────────────────────────── cooldown ─────────────────────────────── */

    public function test_repeated_failures_start_a_cooldown_for_automatic_work(): void
    {
        $this->runs('fake-light', [100, 100, 100], 'failed');

        foreach (['schedule', 'stale-refresh'] as $trigger) {
            $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, $trigger));
            $this->assertStringStartsWith('Cooling down after 3 failed refreshes', $this->cache()->lastSkipReason());
        }
        $this->assertSame(0, FakeReportSource::$calls);

        $this->travel(1801)->seconds(); // failure_cooldown = 1800
        $this->fresh();
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
    }

    public function test_manual_refresh_may_still_try_during_a_cooldown(): void
    {
        $this->runs('fake-light', [100, 100, 100], 'failed');
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'manual'));
    }

    public function test_a_success_ends_the_failure_streak(): void
    {
        $this->runs('fake-light', [100, 100], 'failed');
        $this->runs('fake-light', [100], 'success');
        $this->runs('fake-light', [100, 100], 'failed');

        $this->assertNull($this->cache()->adaptive()->cooldown(app(ReportCacheRegistry::class)->get('fake-light')));
    }

    /* ─────────────────────────── slow source protection ─────────────────────────── */

    public function test_slow_quinos_pauses_warming_then_resumes_gradually(): void
    {
        config(['report_cache.reports.fake-light.warm.targets' => ['today', 'yesterday']]);
        $this->fresh();

        $adaptive = $this->cache()->adaptive();
        $adaptive->recordPing(1500);
        $adaptive->recordPing(1500);
        $this->probe->pingMs = 1500; // third slow SELECT 1 in a row, measured by the run itself

        $this->artisan('reports:warm-cache', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame(0, FakeReportSource::$calls, 'warming paused');
        $this->assertSame(1, $this->probe->pings, 'one liveness check per run');
        $this->assertSame(2, app(ReportCacheWarmer::class)->skippedToday());

        $this->fresh();
        $this->assertSame('slow', $this->cache()->adaptive()->sourceState()['state']);
        $this->assertNull($this->cache()->refresh('fake-heavy', self::PAST, 'stale-refresh'));
        $this->assertSame('Quinos is responding slowly: background refresh of slower reports paused', $this->cache()->lastSkipReason());
        $this->assertSame('computed', $this->cache()->fetch('fake-light', self::TODAY)->state, 'pages are not blocked');
        $calls = FakeReportSource::$calls;

        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(1, $m['source_slow']);
        $this->assertSame(1, $m['warming_paused']);
        $this->assertSame('slow_source', $m['warming_paused_reason']);

        // After slow_hold without new signs: recovering, light reports only, one per run.
        $this->travel(901)->seconds();
        $this->probe->pingMs = 5;
        $this->fresh();
        $calls = FakeReportSource::$calls;
        $this->cache()->forget('fake-light', self::TODAY); // both items due again
        $this->artisan('reports:warm-cache', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame($calls + 1, FakeReportSource::$calls, 'one report this run');
        $this->assertSame(1, ReportCacheRun::where('trigger', 'schedule')->where('status', 'success')->count());

        // After recovery_seconds: normal again.
        $this->travel(1801)->seconds();
        $this->fresh();
        $this->assertSame('normal', $this->cache()->adaptive()->sourceState()['state']);
    }

    public function test_repeatedly_slow_calculations_mark_the_source_slow(): void
    {
        $this->runs('fake-light', [500, 500, 500, 500, 500, 500, 500]); // typical 0.5 s
        $this->runs('fake-light', [2000, 2500, 3000]);                  // ≥ 3× typical and ≥ moderate_ms
        $state = $this->cache()->adaptive()->sourceState();

        $this->assertSame('slow', $state['state']);
        $this->assertStringContainsString('of the last 5 calculations', $state['reason']);

        // The sign is dated by the slow runs themselves: it ages out without new measurements.
        $this->travel(900 + 1800 + 1)->seconds();
        $this->fresh();
        $this->assertSame('normal', $this->cache()->adaptive()->sourceState()['state']);
    }

    /* ───────────────────────────── in-flight protection ───────────────────────────── */

    public function test_no_duplicate_cold_calculation_while_another_runs(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->inFlight('fake-light', self::TODAY);

        for ($i = 0; $i < 2; $i++) {
            try {
                $this->cache()->fetch('fake-light', self::TODAY);
                $this->fail('expected the preparation state');
            } catch (ReportBeingPreparedException $e) {
                $this->assertSame('Fake Light', $e->reportName);
                $this->assertGreaterThanOrEqual(5, $e->retryAfter);
            }
        }

        $this->assertSame(0, FakeReportSource::$calls, 'the expensive query was not started twice');
        $this->assertSame(1, ReportCacheRun::where('trigger', 'request')->where('status', 'skipped')->count(), 'logged once a minute');
        Sleep::assertSlept(fn ($d) => (int) $d->totalMilliseconds === 500, 4); // bounded: lock_wait_seconds (1 s) per visit
    }

    public function test_waiting_visitor_gets_the_result_as_soon_as_it_is_stored(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $key = $this->inFlight('fake-light', self::TODAY);
        Sleep::whenFakingSleep(function () use ($key) {
            if (!$this->cache()->store()->has($key)) {
                $this->storeEntry('fake-light', self::TODAY, ['range' => 'from the other process']);
            }
        });

        $r = $this->cache()->fetch('fake-light', self::TODAY);

        $this->assertSame('fresh', $r->state);
        $this->assertSame('from the other process', $r->data['range']);
        $this->assertSame(0, FakeReportSource::$calls);
    }

    public function test_stale_data_is_never_served_beyond_max_stale(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->cache()->fetch('fake-light', self::TODAY);
        $this->travel(600 + 1800 + 1)->seconds(); // fresh + max_stale exceeded
        $this->inFlight('fake-light', self::TODAY);

        $this->expectException(ReportBeingPreparedException::class);
        $this->cache()->fetch('fake-light', self::TODAY);
    }

    public function test_held_lock_with_running_marker_gives_preparation_state_not_a_duplicate(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $key  = $this->inFlight('fake-light', self::TODAY);
        $lock = $this->cache()->store()->lock($key . ':lock', 300);
        $this->assertTrue($lock->get());

        try {
            $this->cache()->fetch('fake-light', self::TODAY);
            $this->fail('expected the preparation state');
        } catch (ReportBeingPreparedException) {
        }
        $this->assertSame(0, FakeReportSource::$calls);
        $lock->release();
    }

    public function test_held_lock_without_marker_still_answers_the_visitor(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $lock = $this->cache()->store()->lock($this->key('fake-light', self::TODAY) . ':lock', 300);
        $this->assertTrue($lock->get());

        $this->assertSame('live', $this->cache()->fetch('fake-light', self::TODAY)->state);
        $lock->release();
    }

    public function test_ended_marker_lets_the_visitor_calculate_normally(): void
    {
        $key = $this->inFlight('fake-light', self::TODAY);
        $this->probe->open = []; // the other connection is gone

        $this->assertSame('computed', $this->cache()->fetch('fake-light', self::TODAY)->state);
        $this->assertNull($this->cache()->gate()->running($key));
    }

    public function test_reconnect_moves_this_process_records_to_the_new_connection(): void
    {
        $key = $this->key('fake-light', self::TODAY);
        $gate = $this->cache()->gate();
        $gate->markRunning($key, ['report' => 'fake-light', 'trigger' => 'schedule', 'weight' => 'light']);
        $release = $gate->acquireSlot('light', ['report' => 'fake-light', 'trigger' => 'schedule']);

        // The Quinos connection dropped and Laravel reconnected (new id); the query is retried.
        $this->probe->conn = 200;
        event(new ConnectionEstablished(DB::connection('reports_mysql')));

        $marker = $this->cache()->store()->get($key . ':running');
        $this->assertSame(200, $marker['conn']);
        $this->assertSame(1, $marker['reconnected']);
        $this->assertSame('running', $gate->running($key)['state'], 'not mistaken for a finished query');
        $this->assertSame(['used' => 1, 'limit' => 1], $gate->globalUsage(), 'slot still held');
        $release();
        $gate->clearRunning($key);
    }

    public function test_server_restart_ends_old_records_even_if_the_connection_id_is_reused(): void
    {
        $this->probe->srv = 1_000_000;
        $key = $this->inFlight('fake-light', self::TODAY, 777);

        $this->probe->srv = 1_000_060; // uptime jitter: same server
        $this->assertSame('running', $this->cache()->gate()->running($key)['state']);

        $this->probe->srv = 1_007_200; // Quinos restarted; id 777 now belongs to someone else
        $this->assertNull($this->cache()->gate()->running($key));
    }

    public function test_unavailable_process_list_keeps_background_work_paused_even_after_records_expire(): void
    {
        $gate = $this->cache()->gate();
        $this->probe->conn = 41;
        $this->assertNotNull($gate->acquireSlot('heavy', ['report' => 'a', 'trigger' => 'schedule'])); // never released
        $this->probe->conn = 42;
        $this->probe->unverifiable = true;

        $this->travel(1900)->seconds(); // lease expired
        $this->assertNull($gate->acquireSlot('heavy', ['report' => 'b', 'trigger' => 'schedule']), 'fail closed');

        $this->travel(86400)->seconds(); // holder record expired as well
        $this->assertNull($this->cache()->refresh('fake-heavy', self::PAST, 'schedule'), 'still paused');
        $this->assertStringStartsWith('Quinos status cannot be verified', $this->cache()->lastSkipReason());
        $this->assertSame(0, FakeReportSource::$calls);
    }

    public function test_slot_reclaim_is_conditional_on_the_owner(): void
    {
        $gate = $this->cache()->gate();
        $this->probe->conn = 41;
        $this->assertNotNull($gate->acquireSlot('heavy', ['report' => 'a', 'trigger' => 'schedule']));
        $name   = app(ReportCacheKey::class)->slot('heavy');
        $holder = $this->cache()->store()->get($name . ':holder');

        $this->assertFalse($gate->reclaimIfOwner($name, 'someone-else'));
        $this->assertTrue($gate->reclaimIfOwner($name, $holder['owner']));
        $this->assertFalse($gate->reclaimIfOwner($name, $holder['owner']), 'only one process can reclaim it');
    }

    public function test_preparation_state_renders_503_with_retry_after_and_no_details(): void
    {
        $e = new ReportBeingPreparedException('Dashboard', 12);

        $html = $e->render(Request::create('/dashboard'));
        $this->assertSame(503, $html->getStatusCode());
        $this->assertSame('12', $html->headers->get('Retry-After'));
        $this->assertStringContainsString('Dashboard is being prepared', $html->getContent());

        $json = $e->render(Request::create('/dashboard', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(['status' => 'preparing', 'message' => 'This report is being prepared. Please try again shortly.', 'retry_after' => 12], json_decode($json->getContent(), true));
    }

    /* ─────────────────────────────── budget ─────────────────────────────── */

    public function test_legacy_entries_are_reported_and_adopted_into_the_budget(): void
    {
        $key = $this->key('fake-light', self::PAST);
        $this->cache()->store()->put($key, ['schema' => 1, 'report' => 'fake-light', 'calc' => 1, 'computed_at' => now()->getTimestamp(), 'data' => str_repeat('x', 20000)], 3600);
        $budget = $this->cache()->budget();

        $before = $budget->storage();
        $this->assertSame(1, $before['untracked_entries']);
        $this->assertGreaterThan(20000, $before['untracked_bytes']);
        $this->assertSame(0, $budget->usage()['entries'], 'not counted yet');
        $this->assertSame(1, app(ReportCachePruner::class)->plan()['untracked']);

        $done = app(ReportCachePruner::class)->run();
        $this->assertSame(1, $done['untracked']);

        $after = $budget->storage();
        $this->assertSame(0, $after['untracked_entries']);
        $this->assertSame(1, $after['legacy_entries']);
        $this->assertSame($before['untracked_bytes'], $budget->usage()['bytes'], 'now part of the budget');
        $this->assertTrue($this->cache()->store()->has($key), 'adopting removes nothing');
        $this->assertNull($after['table_bytes'], 'not measurable on SQLite (reported as such, not as 0)');
    }

    public function test_legacy_entries_cannot_bypass_the_budget(): void
    {
        $this->limits(['budget_mb' => 16]);
        $this->cache()->fetch('fake-light', self::TODAY); // a normal, tracked entry
        $legacy = $this->key('fake-light', self::PAST);
        $this->cache()->store()->put($legacy, ['schema' => 1, 'report' => 'fake-light', 'calc' => 1, 'computed_at' => now()->getTimestamp(), 'data' => str_repeat('x', 17 * 1048576)], 3600);

        $r = $this->cache()->budget()->reconcile();

        $this->assertSame(['adopted' => 1, 'evicted' => 1], ['adopted' => $r['adopted'], 'evicted' => $r['evicted']]);
        $this->assertFalse($this->cache()->store()->has($legacy), 'the oversized legacy entry is evicted first');
        $this->assertSame('fresh', $this->cache()->inspect('fake-light', self::TODAY)['state'], 'the tracked entry stays');
    }

    /* ─────────────────────────────── monitoring ─────────────────────────────── */

    public function test_heartbeat_states_distinguish_never_seen_from_age_zero(): void
    {
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(['not_seen', 0, 0, null], [$m['scheduler_state'], $m['scheduler_seen'], $m['scheduler_expired'], $m['scheduler_last_success_age']]);

        app(ReportCacheHealth::class)->recordSchedulerRun("'/usr/local/bin/php' 'artisan' reports:warm-cache --scheduled", 0);
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(['ok', 1, 0, 0], [$m['scheduler_state'], $m['scheduler_seen'], $m['scheduler_expired'], $m['scheduler_last_success_age']]);

        $this->travel(1801)->seconds(); // heartbeat_max_age = 1800
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(['expired', 1, 1, 1801], [$m['scheduler_state'], $m['scheduler_seen'], $m['scheduler_expired'], $m['scheduler_last_success_age']]);
    }

    public function test_monitoring_json_flags_and_version_without_confidential_data(): void
    {
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame('10.5.6-MariaDB', $m['quinos_version']);
        $this->assertSame(0, $m['db_unavailable']);
        $this->assertSame('normal', $m['source_state']);
        $this->assertSame(0, $m['warming_paused']);
        $this->assertSame(0, $m['background_limit_reached']);
        $this->assertArrayHasKey('class_effective', $m['reports']['fake-light']);

        $this->probe->quinosUp = false;
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(1, $m['db_unavailable']);

        $json = json_encode($m);
        foreach ([gethostname(), 'password', 'gfs_read', '"conn"', '"pid"'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, $json);
        }
    }

    public function test_json_status_reads_no_payloads(): void
    {
        $this->cache()->fetch('fake-light', self::TODAY);
        $key = $this->key('fake-light', self::TODAY);

        DB::connection('mysql')->enableQueryLog();
        app(ReportCacheMonitor::class)->metrics();
        $reads = collect(DB::connection('mysql')->getQueryLog())
            ->filter(fn ($q) => str_starts_with($q['query'], 'select * from "report_cache"') && in_array($this->cache()->table()->raw($key), $q['bindings'], true));
        DB::connection('mysql')->disableQueryLog();

        $this->assertCount(0, $reads, 'per-report status comes from the meta record and an existence check');
    }

    /* ───────────────────────── routes and exports unchanged ───────────────────────── */

    public function test_report_and_export_routes_are_unchanged(): void
    {
        $expected = [
            'dashboard'            => 'dashboard',
            'summarySales.export'  => 'summary-sales/export',
            'itemSales.export'     => 'item-sales/export',
            'noSales.export'       => 'no-sales/export',
            'sales.export'         => 'sales/export',
            'welcome'              => 'welcome',
        ];
        foreach ($expected as $name => $uri) {
            $this->assertTrue(Route::has($name), $name);
            $this->assertSame($uri, Route::getRoutes()->getByName($name)->uri(), $name);
        }
        foreach (app(ReportCacheRegistry::class)->all() as $policy) {
            $this->assertTrue(Route::has($policy->route), "cached report route {$policy->route}");
        }
    }
}
