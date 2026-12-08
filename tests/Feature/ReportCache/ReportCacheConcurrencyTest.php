<?php

namespace Tests\Feature\ReportCache;

use App\Models\ReportCacheRun;
use App\Models\StaffAuditLog;
use App\Services\Reports\ReportCacheBudget;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\ReportQueryProbe;
use Carbon\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\FakeQueryProbe;
use Tests\Support\FakeReportSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 2: background concurrency (slots, in-flight markers), --force restrictions, and the
 * global budget / per-report entry limit. The Quinos connection probe is a fake; nothing
 * reaches a real database.
 */
class ReportCacheConcurrencyTest extends TestCase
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

    private function fresh(): void
    {
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    /** Override resource limits for one test (clamped as in production). */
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

    /* ─────────────────────────── global concurrency ─────────────────────────── */

    public function test_heavy_background_work_runs_one_at_a_time_across_entries(): void
    {
        $this->limits(['background_global_slots' => 4]); // isolate the per-weight limit
        $inner = 'not run';
        FakeReportSource::$during = function (array $p) use (&$inner) {
            if ($p['from'] === self::TODAY['from']) {
                // A second process (another container) tries heavy background work meanwhile.
                $r     = $this->cache()->refresh('fake-heavy', self::PAST, 'console');
                $inner = $r === null ? $this->cache()->lastSkipReason() : 'calculated';
            }
        };

        $this->assertNotNull($this->cache()->refresh('fake-heavy', self::TODAY, 'console'));
        $this->assertSame('Another heavy report is being calculated', $inner);
        $this->assertSame(1, ReportCacheRun::where('status', 'skipped')->where('message', 'Another heavy report is being calculated')->count());

        // The slot is released afterwards.
        FakeReportSource::$during = null;
        $this->assertNotNull($this->cache()->refresh('fake-heavy', self::PAST, 'console'));
    }

    public function test_light_background_work_is_limited_to_its_slots(): void
    {
        $this->limits(['background_global_slots' => 4]); // isolate the per-weight limit
        $dates = ['2026-10-31', '2026-10-30', '2026-10-29'];
        $seen  = [];
        FakeReportSource::$during = function (array $p) use (&$seen, $dates) {
            $i = array_search($p['from'], $dates, true);
            if ($i !== false && isset($dates[$i + 1])) {
                $next   = ['from' => $dates[$i + 1], 'to' => $dates[$i + 1]];
                $r      = $this->cache()->refresh('fake-light', $next, 'schedule');
                $seen[] = $r === null ? $this->cache()->lastSkipReason() : 'calculated';
            }
        };

        $this->cache()->refresh('fake-light', ['from' => $dates[0], 'to' => $dates[0]], 'schedule');

        // Slot 1 → nested slot 2 → the third finds both light slots busy (default 2).
        $this->assertSame(['All light background slots are busy', 'calculated'], $seen);
    }

    public function test_page_requests_never_wait_for_background_slots(): void
    {
        $state = null;
        FakeReportSource::$during = function (array $p) use (&$state) {
            if ($p['from'] === self::TODAY['from']) {
                $state = $this->cache()->fetch('fake-heavy', self::PAST)->state; // a visitor, meanwhile
            }
        };

        $this->cache()->refresh('fake-heavy', self::TODAY, 'schedule');
        $this->assertSame('computed', $state, 'a cold page visit is answered and cached as before');
    }

    public function test_deferred_stale_refresh_skips_while_heavy_work_runs_and_is_logged_once(): void
    {
        $this->cache()->fetch('fake-heavy', self::PAST);
        $this->travel(3601)->seconds(); // history fresh = 1 h → stale
        $calls = FakeReportSource::$calls;

        // Another process holds the heavy slot (its Quinos connection is still open).
        $this->probe->conn = 555;
        $this->probe->open = [555 => true];
        $release = $this->cache()->gate()->acquireSlot('heavy', ['report' => 'other', 'trigger' => 'schedule']);
        $this->assertNotNull($release);
        $this->probe->conn = 100;

        for ($i = 0; $i < 2; $i++) {
            $r = $this->cache()->fetch('fake-heavy', self::PAST);
            $this->assertSame('stale', $r->state, 'the previous result is shown meanwhile');
            app(DeferredCallbackCollection::class)->invoke();
        }

        $this->assertSame($calls, FakeReportSource::$calls, 'no second heavy query was started');
        $this->assertSame(1, ReportCacheRun::where('trigger', 'stale-refresh')->where('status', 'skipped')->count(), 'repeated skips are logged once a minute');

        $release();
        $this->cache()->fetch('fake-heavy', self::PAST);
        app(DeferredCallbackCollection::class)->invoke();
        $this->assertSame($calls + 1, FakeReportSource::$calls, 'refreshed once the slot is free');
        $this->assertSame('fresh', $this->cache()->inspect('fake-heavy', self::PAST)['state']);
    }

    /* ───────────────────── expired locks vs. running queries ───────────────────── */

    public function test_expired_lock_does_not_mean_the_query_stopped(): void
    {
        $this->cache()->fetch('fake-light', self::TODAY);
        $key = $this->key('fake-light', self::TODAY);

        // An earlier calculation started (connection 777) and its 300 s lock lease ran out.
        $this->probe->conn = 777;
        $this->cache()->gate()->markRunning($key, ['report' => 'fake-light', 'trigger' => 'request', 'weight' => 'light']);
        $this->probe->conn = 100;
        $this->probe->open = [777 => true];
        $this->travel(700)->seconds(); // fresh (600 s) is over; lock lease long gone
        $calls = FakeReportSource::$calls;

        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'manual', wait: true));
        $this->assertSame('An earlier calculation of this entry is still running', $this->cache()->lastSkipReason());
        $this->assertSame('stale', $this->cache()->fetch('fake-light', self::TODAY)->state, 'visitors get the previous figures');
        app(DeferredCallbackCollection::class)->invoke();
        $this->assertSame($calls, FakeReportSource::$calls, 'no duplicate query while Quinos still runs the first');

        // Quinos no longer lists the connection: the marker is dead and work resumes.
        $this->probe->open = [];
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'manual', wait: true));
        $this->assertSame($calls + 1, FakeReportSource::$calls);
        $this->assertNull($this->cache()->gate()->running($key));
    }

    public function test_unverifiable_marker_fails_closed_for_background_work(): void
    {
        $key = $this->key('fake-light', self::TODAY);
        $this->probe->conn = 300;
        $this->cache()->gate()->markRunning($key, ['report' => 'fake-light', 'trigger' => 'schedule', 'weight' => 'light']);
        $this->probe->conn = 100;
        $this->probe->unverifiable = true; // SHOW PROCESSLIST unavailable

        $this->travel(1900)->seconds(); // beyond max_query_seconds (1800)
        $marker = $this->cache()->gate()->running($key);
        $this->assertSame('uncertain', $marker['state']);
        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'), 'background work never assumes it ended');
        $this->assertSame(0, FakeReportSource::$calls);

        // A visitor is not kept waiting for an unconfirmed record that old: calculated live, not stored.
        $r = $this->cache()->fetch('fake-light', self::TODAY);
        $this->assertSame('live', $r->state);
        $this->assertSame(1, FakeReportSource::$calls);
        $this->assertSame('not-cached', $this->cache()->inspect('fake-light', self::TODAY)['state']);

        // Even after the record has expired, background work stays paused while Quinos cannot
        // be verified: an expired record is not proof that the query stopped (Phase 2.2).
        $this->travel(86400 + 60)->seconds();
        $this->assertNull($this->cache()->gate()->running($key));
        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
        $this->assertStringStartsWith('Quinos status cannot be verified', $this->cache()->lastSkipReason());

        // Verification works again and nothing of ours is still running: background work resumes.
        $this->probe->unverifiable = false;
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
    }

    public function test_slot_with_expired_lease_stays_busy_while_its_query_runs(): void
    {
        $gate = $this->cache()->gate();
        $this->probe->conn = 41;
        $this->assertNotNull($gate->acquireSlot('heavy', ['report' => 'a', 'trigger' => 'schedule']));

        $this->probe->conn = 42;
        $this->probe->open = [41 => true];
        $this->assertNull($gate->acquireSlot('heavy', ['report' => 'b', 'trigger' => 'schedule']), 'held');

        $this->travel(1900)->seconds(); // lease (max_query_seconds 1800) expired
        $this->assertNull($gate->acquireSlot('heavy', ['report' => 'b', 'trigger' => 'schedule']), 'expired lease, query still running');

        $this->probe->open = [];      // the holder's connection is gone (finished or crashed)
        $this->assertNotNull($gate->acquireSlot('heavy', ['report' => 'b', 'trigger' => 'schedule']));
    }

    public function test_slot_of_a_crashed_process_is_reclaimed_before_its_lease_ends(): void
    {
        $gate = $this->cache()->gate();
        $this->probe->conn = 41;
        $this->assertNotNull($gate->acquireSlot('heavy', ['report' => 'a', 'trigger' => 'schedule'])); // never released
        $this->probe->conn = 42;
        $this->probe->open = [];

        $this->assertNotNull($gate->acquireSlot('heavy', ['report' => 'b', 'trigger' => 'schedule']));
    }

    /* ─────────────────────────────── --force ─────────────────────────────── */

    public function test_force_bypasses_freshness_but_not_windows_or_slots(): void
    {
        $this->artisan('reports:warm-cache', ['--report' => 'fake-light'])->assertSuccessful();
        $this->assertSame(1, FakeReportSource::$calls);

        $this->artisan('reports:warm-cache', ['--report' => 'fake-light'])->assertSuccessful();
        $this->assertSame(1, FakeReportSource::$calls, 'still fresh: not recalculated');

        $this->artisan('reports:warm-cache', ['--report' => 'fake-light', '--force' => true])->assertSuccessful();
        $this->assertSame(2, FakeReportSource::$calls, '--force recalculates a fresh entry');

        // 10:00 is operating hours: heavy reports do not warm, forced or not, scheduled or not.
        $this->artisan('reports:warm-cache', ['--report' => 'fake-heavy', '--force' => true])
            ->expectsOutputToContain('processing window')->assertSuccessful();
        $this->assertSame(2, FakeReportSource::$calls);

        // Slot busy: --force does not jump the queue.
        $this->at('07:00');
        $this->probe->conn = 9;
        $this->probe->open = [9 => true];
        $release = $this->cache()->gate()->acquireSlot('heavy', ['report' => 'other', 'trigger' => 'schedule']);
        $this->artisan('reports:warm-cache', ['--report' => 'fake-heavy', '--force' => true])->assertSuccessful();
        $this->assertSame(2, FakeReportSource::$calls);
        $release();
    }

    public function test_operating_hour_override_is_explicit_and_audited(): void
    {
        $this->artisan('reports:warm-cache', ['--allow-peak' => true])->assertExitCode(2);
        $this->artisan('reports:warm-cache', ['--report' => 'fake-heavy', '--allow-peak' => true, '--scheduled' => true])->assertExitCode(2);
        $this->assertSame(0, FakeReportSource::$calls);
        $this->assertSame(0, StaffAuditLog::where('action', 'report_cache.peak_override')->count());

        $this->artisan('reports:warm-cache', ['--report' => 'fake-heavy', '--allow-peak' => true])->assertSuccessful();
        $this->assertSame(1, FakeReportSource::$calls);
        $log = StaffAuditLog::where('action', 'report_cache.peak_override')->sole();
        $this->assertNull($log->actor_staff_user_id);
        $this->assertStringContainsString('fake-heavy', $log->description);

        // The scheduler can never use it.
        $plan = collect(app(ReportCacheWarmer::class)->plan('fake-heavy', null, true, true, true))->keyBy('report');
        $this->assertSame('skip', $plan['fake-heavy']['action']);
    }

    /* ─────────────────────────────── limits ─────────────────────────────── */

    public function test_per_report_entry_limit_evicts_the_oldest(): void
    {
        config(['report_cache.limits.max_entries' => 10]);
        $this->fresh();

        for ($d = 1; $d <= 11; $d++) {
            $date = sprintf('2026-10-%02d', $d);
            $this->cache()->fetch('fake-light', ['from' => $date, 'to' => $date]);
            $this->travel(1)->seconds();
        }

        $this->assertSame(10, $this->cache()->budget()->usage()['by_report']['fake-light']['entries']);
        $this->assertSame('not-cached', $this->cache()->inspect('fake-light', ['from' => '2026-10-01', 'to' => '2026-10-01'])['state'], 'oldest evicted');
        $this->assertSame('fresh', $this->cache()->inspect('fake-light', ['from' => '2026-10-11', 'to' => '2026-10-11'])['state']);
        $this->assertSame(1, ReportCacheRun::where('message', 'like', 'Removed 1 older entry%')->count());
    }

    public function test_global_budget_is_shared_by_all_reports(): void
    {
        // A small budget for the test (the configured minimum is 16 MB).
        $c      = $this->cache();
        $budget = new ReportCacheBudget($c->store(), $c->keys(), $c->table(),
            ['budget_mb' => 1, 'max_entries' => 200, 'budget_lock_wait' => 1], fn () => $c->now());
        $entry  = fn (int $kb) => ['data' => str_repeat('x', $kb * 1024)];
        $meta   = fn (string $report, int $kb) => ['report' => $report, 'params' => [], 'computed_at' => $c->now()->getTimestamp(), 'bytes' => $kb * 1024, 'duration_ms' => 1, 'window' => 'history', 'staff' => null];
        $k      = fn (string $r, int $n) => "gfs:report:v1:{$r}:c1:{$n}";

        $this->assertSame('stored', $budget->put('fake-light', $k('fake-light', 1), $entry(400), 600, $meta('fake-light', 400))['status']);
        $this->travel(1)->seconds();
        $this->assertSame('stored', $budget->put('fake-heavy', $k('fake-heavy', 1), $entry(400), 600, $meta('fake-heavy', 400))['status']);
        $this->travel(1)->seconds();

        $r = $budget->put('fake-heavy', $k('fake-heavy', 2), $entry(400), 600, $meta('fake-heavy', 400));
        $this->assertSame(['status' => 'stored', 'evicted' => 1], $r, 'oldest entry of any report made room');
        $this->assertFalse($c->store()->has($k('fake-light', 1)));
        $this->assertFalse($c->store()->has($k('fake-light', 1) . ':meta'));
        $this->assertLessThanOrEqual(1048576, $budget->usage()['bytes']);

        $this->assertSame('over-budget', $budget->put('fake-light', $k('fake-light', 9), $entry(1100), 600, $meta('fake-light', 1100))['status']);
        $this->assertFalse($c->store()->has($k('fake-light', 9)));
    }

    public function test_concurrent_writer_holding_the_budget_lock_is_respected(): void
    {
        Sleep::fake(syncWithCarbon: true); // lock waits advance the test clock instead of sleeping
        $lock = $this->cache()->store()->lock(app(ReportCacheKey::class)->budgetLock(), 30);
        $this->assertTrue($lock->get(), 'another process is checking the budget');

        $r = $this->cache()->fetch('fake-light', self::TODAY);
        $this->assertSame('live', $r->state, 'figures are shown, just not cached');
        $this->assertSame(1, ReportCacheRun::where('message', 'Budget check busy; not cached')->count());
        $this->assertNull($this->cache()->store()->get($this->key('fake-light', self::TODAY)));
        $lock->release();
    }

    public function test_prune_enforces_limits_and_keeps_live_locks_and_markers(): void
    {
        for ($d = 1; $d <= 12; $d++) {
            $date = sprintf('2026-10-%02d', $d);
            $this->cache()->fetch('fake-light', ['from' => $date, 'to' => $date]);
            $this->travel(1)->seconds();
        }
        $key     = $this->key('fake-light', self::TODAY);
        $this->probe->open = [100 => true];
        $this->cache()->gate()->markRunning($key, ['report' => 'fake-light', 'trigger' => 'schedule', 'weight' => 'light']);
        $lock = $this->cache()->store()->lock($key . ':lock', 300);
        $lock->get();

        config(['report_cache.limits.max_entries' => 10]); // limit lowered after the entries were stored
        $this->fresh();
        $this->artisan('reports:prune-cache')->assertSuccessful();

        $this->assertSame(10, $this->cache()->budget()->usage()['entries']);
        $this->assertNotNull($this->cache()->gate()->running($key), 'running marker kept');
        $this->assertFalse($this->cache()->store()->lock($key . ':lock', 300)->get(), 'live lock kept');
        $lock->release();
    }

    public function test_failure_recovery_keeps_previous_result_and_next_refresh_heals(): void
    {
        $this->cache()->fetch('fake-light', self::TODAY);
        $this->travel(700)->seconds();
        FakeReportSource::$fail = true;

        $this->assertSame('stale', $this->cache()->fetch('fake-light', self::TODAY)->state);
        app(DeferredCallbackCollection::class)->invoke();
        $this->assertNotNull($this->cache()->inspect('fake-light', self::TODAY)['failure']);
        $this->assertNull($this->cache()->gate()->running($this->key('fake-light', self::TODAY)), 'marker cleared after a failure');

        FakeReportSource::$fail = false;
        $this->travel(61)->seconds();
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'manual', wait: true));
        $status = $this->cache()->inspect('fake-light', self::TODAY);
        $this->assertSame('fresh', $status['state']);
        $this->assertNull($status['failure']);
    }

    public function test_no_query_touches_the_reports_connection_outside_the_source(): void
    {
        DB::connection('reports_mysql')->enableQueryLog();
        $this->cache()->fetch('fake-light', self::TODAY);
        $this->cache()->refresh('fake-heavy', self::PAST, 'console');
        app(\App\Services\Reports\ReportCachePruner::class)->run();

        $this->assertSame([], DB::connection('reports_mysql')->getQueryLog(), 'cache bookkeeping only uses the app database');
    }
}
