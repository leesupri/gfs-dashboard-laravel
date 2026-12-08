<?php

namespace Tests\Feature\ReportCache;

use App\Models\ReportCacheRun;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use Carbon\Carbon;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Tests\Support\FakeReportSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

class ReportCacheManagerTest extends TestCase
{
    use IsolatedReportDatabases;

    private const TODAY = ['from' => '2026-10-31', 'to' => '2026-10-31'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse('2026-10-31 10:00:00', 'Asia/Jakarta'));
        FakeReportSource::reset();
        $this->configureCache();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function configureCache(array $overrides = []): void
    {
        $fake = [
            'name' => 'Fake Report', 'route' => 'dashboard', 'permission' => 'dashboard',
            'source' => FakeReportSource::class, 'strategy' => 'on-demand', 'enabled' => true,
            'calc_version' => 1, 'scope' => 'global', 'weight' => 'light', 'priority' => 1,
            'current' => ['fresh' => 600, 'max_stale' => 1800],
            'history' => ['fresh' => 3600, 'max_stale' => 7200],
            'warm' => ['enabled' => true, 'interval' => 600, 'targets' => ['today']],
        ];
        config(['report_cache' => array_replace_recursive(require base_path('config/report_cache.php'), [
            'enabled' => true,
            'store'   => 'reports',
            'limits'  => ['lock_wait_seconds' => 1, 'max_payload_kb' => 1024],
            'reports' => [
                'fake'       => $fake,
                'fake-staff' => ['scope' => 'staff', 'priority' => 2] + $fake,
            ],
        ], $overrides)]);
        // Only the fake reports (the real ones would need Quinos).
        config(['report_cache.reports' => array_intersect_key(config('report_cache.reports'), ['fake' => 1, 'fake-staff' => 1])]);

        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    private function cache(): ReportCacheManager
    {
        return app(ReportCacheManager::class);
    }

    private function runDeferred(): void
    {
        app(DeferredCallbackCollection::class)->invoke();
    }

    public function test_cached_result_is_identical_to_the_uncached_calculation(): void
    {
        config(['report_cache.enabled' => false]);
        $this->app->forgetInstance(ReportCacheManager::class);
        $live = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('live', $live->state);
        $this->assertNull($live->meta(), 'caching off shows no cache status at all');

        $this->configureCache();
        $first  = $this->cache()->fetch('fake', self::TODAY);
        $second = $this->cache()->fetch('fake', self::TODAY);

        $this->assertSame($live->data, $first->data);
        $this->assertSame($live->data, $second->data);
        $this->assertSame('computed', $first->state);
        $this->assertSame('fresh', $second->state);
        $this->assertSame(2, FakeReportSource::$calls, 'one live call + one cached calculation');
    }

    public function test_different_date_ranges_get_different_keys_and_results(): void
    {
        $keys     = app(ReportCacheKey::class);
        $policy   = app(ReportCacheRegistry::class)->get('fake');
        $oct31    = $keys->make($policy, self::TODAY);
        $oct30    = $keys->make($policy, ['from' => '2026-10-30', 'to' => '2026-10-30']);
        $oct      = $keys->make($policy, ['from' => '2026-10-01', 'to' => '2026-10-31']);

        $this->assertCount(3, array_unique([$oct31, $oct30, $oct]));
        $this->assertSame($oct31, $keys->make($policy, ['to' => '2026-10-31', 'from' => '2026-10-31']), 'parameter order does not matter');
        $this->assertStringNotContainsString('2026', $oct31, 'raw filter values never appear in keys');
        $this->assertStringStartsWith('gfs:report:v1:fake:c1:', $oct31);

        $a = $this->cache()->fetch('fake', self::TODAY);
        $b = $this->cache()->fetch('fake', ['from' => '2026-10-01', 'to' => '2026-10-31']);
        $this->assertSame('2026-10-31..2026-10-31', $a->data['range']);
        $this->assertSame('2026-10-01..2026-10-31', $b->data['range']);
    }

    public function test_input_is_normalised_like_the_controllers_parse_it(): void
    {
        $a = $this->cache()->fetch('fake', ['from' => Carbon::parse('2026-10-31')->startOfDay(), 'to' => Carbon::parse('2026-10-31')->endOfDay()]);
        $b = $this->cache()->fetch('fake', ['from' => '2026-10-31 15:20', 'to' => '2026-10-31']);
        $this->assertSame('fresh', $b->state, 'same business dates share one entry');
        $this->assertSame($a->data, $b->data);
        $this->assertSame(1, FakeReportSource::$calls);
    }

    public function test_calculation_version_change_invalidates_old_entries(): void
    {
        $this->cache()->fetch('fake', self::TODAY);
        $cfg = config('report_cache.reports.fake');
        $cfg['calc_version'] = 2;
        config(['report_cache.reports.fake' => $cfg]);
        foreach ([ReportCacheRegistry::class, ReportCacheManager::class] as $c) {
            $this->app->forgetInstance($c);
        }

        $this->assertSame('computed', $this->cache()->fetch('fake', self::TODAY)->state);
        $this->assertSame(2, FakeReportSource::$calls);
    }

    public function test_staff_scoped_results_are_never_shared(): void
    {
        $a = $this->cache()->fetch('fake-staff', self::TODAY, staffId: 1);
        $b = $this->cache()->fetch('fake-staff', self::TODAY, staffId: 2);
        $a2 = $this->cache()->fetch('fake-staff', self::TODAY, staffId: 1);

        $this->assertSame('computed', $a->state);
        $this->assertSame('computed', $b->state, 'another staff member does not get staff 1\'s entry');
        $this->assertSame('fresh', $a2->state);
        $this->assertSame(2, FakeReportSource::$calls);

        $none = $this->cache()->fetch('fake-staff', self::TODAY, staffId: null);
        $this->assertSame('live', $none->state, 'staff scope without a staff id is never cached');
    }

    public function test_stale_result_is_marked_and_refreshed_after_the_response(): void
    {
        $this->cache()->fetch('fake', self::TODAY);
        FakeReportSource::$version = 2;
        $this->travel(11)->minutes();

        $stale = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('stale', $stale->state);
        $this->assertTrue($stale->refreshing);
        $this->assertSame(1000, $stale->data['total'], 'previous figures shown, clearly marked stale');
        $this->assertSame(1, FakeReportSource::$calls, 'refresh does not block the request');

        $this->runDeferred(); // what happens after the response is sent
        $this->assertSame(2, FakeReportSource::$calls);

        $fresh = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('fresh', $fresh->state);
        $this->assertSame(2000, $fresh->data['total']);
        $this->assertSame(1, ReportCacheRun::where('trigger', 'stale-refresh')->where('status', 'success')->count());
    }

    public function test_failed_refresh_keeps_the_previous_result_and_says_so(): void
    {
        $this->cache()->fetch('fake', self::TODAY);
        $this->travel(11)->minutes();

        FakeReportSource::$fail = true;
        $this->cache()->fetch('fake', self::TODAY);
        $this->runDeferred();

        $after = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('failed', $after->state);
        $this->assertSame(1000, $after->data['total'], 'never replaced by an empty result');
        $this->assertNotNull($after->failure);
        $this->assertStringContainsString('Quinos unavailable', $after->failure['message']);
        $this->assertSame(1, ReportCacheRun::where('status', 'failed')->count());
    }

    public function test_result_past_the_stale_limit_is_never_shown(): void
    {
        $this->cache()->fetch('fake', self::TODAY);
        FakeReportSource::$version = 3;
        $this->travel(600 + 1800 + 5)->seconds(); // past fresh + max_stale

        $r = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('computed', $r->state);
        $this->assertSame(3000, $r->data['total']);

        // And with Quinos down there is nothing old to fall back to: the error surfaces.
        $this->travel(600 + 1800 + 5)->seconds();
        FakeReportSource::$fail = true;
        $this->expectException(\RuntimeException::class);
        $this->cache()->fetch('fake', self::TODAY);
    }

    public function test_history_ranges_use_the_history_window(): void
    {
        $r = $this->cache()->fetch('fake', ['from' => '2026-10-01', 'to' => '2026-10-30']);
        $this->assertSame(3600, $r->freshSeconds);
        $t = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame(600, $t->freshSeconds);
    }

    public function test_request_waits_for_a_running_calculation_then_does_not_store_a_duplicate(): void
    {
        // Lock waiting measures elapsed time with now(); this test runs on the real clock.
        Carbon::setTestNow();
        $policy = app(ReportCacheRegistry::class)->get('fake');
        $key    = app(ReportCacheKey::class)->make($policy, self::TODAY);
        $other  = $this->cache()->store()->lock($key . ':lock', 300);
        $this->assertTrue($other->get(), 'simulate another process calculating this entry');

        $t0 = microtime(true);
        $r  = $this->cache()->fetch('fake', self::TODAY);
        $this->assertGreaterThanOrEqual(0.5, microtime(true) - $t0, 'waited for the lock (polled in 250 ms steps)');
        $this->assertSame('live', $r->state, 'after the wait limit it answers without caching');
        $this->assertNull($this->cache()->store()->get($key));

        // Manual/scheduled refresh never waits: it skips while another process works.
        $this->assertNull($this->cache()->refresh('fake', self::TODAY, 'manual'));
        $other->release();
        $this->assertNotNull($this->cache()->refresh('fake', self::TODAY, 'manual'));
    }

    public function test_oversized_results_are_returned_but_not_stored(): void
    {
        config(['report_cache.limits.max_payload_kb' => 0]); // clamped to the 64 KB minimum
        $this->app->forgetInstance(ReportCacheManager::class);
        $this->assertSame(64, $this->cache()->limits()['max_payload_kb']);
        FakeReportSource::$padKb = 70;

        $r = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('live', $r->state);
        $this->assertSame('2026-10-31..2026-10-31', $r->data['range']);
        $this->assertSame(1, ReportCacheRun::where('status', 'too-large')->count());
        $this->assertSame('not-cached', $this->cache()->inspect('fake', self::TODAY)['state']);
    }

    public function test_incompatible_entries_are_dropped_and_rebuilt(): void
    {
        $policy = app(ReportCacheRegistry::class)->get('fake');
        $key    = app(ReportCacheKey::class)->make($policy, self::TODAY);
        $this->cache()->store()->put($key, ['schema' => 99, 'data' => 'garbage'], 600);

        $r = $this->cache()->fetch('fake', self::TODAY);
        $this->assertSame('computed', $r->state);
        $this->assertSame(1000, $r->data['total']);
    }

    public function test_run_history_holds_timings_only(): void
    {
        $this->cache()->fetch('fake', self::TODAY);
        $run = ReportCacheRun::firstOrFail();

        $this->assertSame('fake', $run->report_key);
        $this->assertSame('request', $run->trigger);
        $this->assertSame('success', $run->status);
        $this->assertSame('2026-10-31', $run->date_from->toDateString());
        $this->assertGreaterThan(0, $run->payload_bytes);
        $this->assertSame(16, strlen($run->scope_hash));
        $this->assertStringNotContainsString('1000', json_encode($run->toArray()), 'no report contents');
    }

    public function test_hit_and_miss_counters(): void
    {
        $this->cache()->fetch('fake', self::TODAY);
        $this->cache()->fetch('fake', self::TODAY);
        $this->cache()->fetch('fake', self::TODAY);

        $this->assertSame(['hit' => 2, 'stale' => 0, 'miss' => 1], $this->cache()->stats('fake', '2026-10-31'));
    }

    public function test_unavailable_cache_store_falls_back_to_live_figures(): void
    {
        // Simulates the store being unreachable (or the migration not yet run).
        \Illuminate\Support\Facades\Schema::connection('mysql')->drop('report_cache');
        \Illuminate\Support\Facades\Schema::connection('mysql')->drop('report_cache_locks');

        $a = $this->cache()->fetch('fake', self::TODAY);
        $b = $this->cache()->fetch('fake', self::TODAY);

        $this->assertSame(1000, $a->data['total']);
        $this->assertSame($a->data, $b->data);
        $this->assertSame(2, FakeReportSource::$calls, 'each request calculates live');
    }

    public function test_unknown_reports_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cache()->fetch('order-board', self::TODAY);
    }
}
