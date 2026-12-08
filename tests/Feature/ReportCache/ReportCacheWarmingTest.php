<?php

namespace Tests\Feature\ReportCache;

use App\Models\AppSetting;
use App\Models\ReportCacheRun;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeReportSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

class ReportCacheWarmingTest extends TestCase
{
    use IsolatedReportDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        FakeReportSource::reset();
        $this->at('10:00');

        $fake = [
            'name' => 'Fake Light', 'route' => 'dashboard', 'permission' => 'dashboard',
            'source' => FakeReportSource::class, 'strategy' => 'scheduled', 'enabled' => true,
            'calc_version' => 1, 'scope' => 'global', 'weight' => 'light', 'priority' => 1,
            'current' => ['fresh' => 600, 'max_stale' => 1800], 'history' => ['fresh' => 3600, 'max_stale' => 7200],
            'warm' => ['enabled' => true, 'interval' => 600, 'targets' => ['today']],
        ];
        $base = require base_path('config/report_cache.php');
        config(['report_cache' => array_merge($base, [
            'enabled' => true,
            'warming' => true,
            'store'   => 'reports',
            'reports' => [
                'fake-light' => $fake,
                'fake-heavy' => ['name' => 'Fake Heavy', 'weight' => 'heavy', 'priority' => 2] + $fake,
                'fake-off'   => ['name' => 'Fake Not Warmed', 'priority' => 3, 'warm' => ['enabled' => false, 'interval' => 600, 'targets' => ['today']]] + $fake,
            ],
        ])]);
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }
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

    private function warmer(): ReportCacheWarmer
    {
        return app(ReportCacheWarmer::class);
    }

    public function test_processing_windows_decide_what_may_warm(): void
    {
        $w = $this->warmer();
        $d = fn ($t) => CarbonImmutable::parse("2026-10-31 {$t}:00", 'Asia/Jakarta');

        $this->assertSame([], $w->allowedWeights($d('02:00')), 'overnight: nothing');
        $this->assertEqualsCanonicalizing(['light', 'heavy'], $w->allowedWeights($d('07:00')), 'before opening');
        $this->assertSame(['light'], $w->allowedWeights($d('12:00')), 'operating hours: light only');
        $this->assertSame(['light'], $w->allowedWeights($d('19:00')), 'evening, EOD not confirmed: no heavy reports');
    }

    public function test_scheduled_run_skips_heavy_reports_during_operating_hours(): void
    {
        $plan = collect($this->warmer()->plan(scheduled: true))->keyBy('report');

        $this->assertSame('warm', $plan['fake-light']['action']);
        $this->assertSame('skip', $plan['fake-heavy']['action']);
        $this->assertStringContainsString('processing window', $plan['fake-heavy']['reason']);
        $this->assertFalse($plan->has('fake-off'), 'reports without warming are never pre-loaded');
    }

    public function test_warming_runs_one_report_at_a_time_and_then_reports_fresh(): void
    {
        $this->at('07:00');
        $done = $this->warmer()->run($this->warmer()->plan(scheduled: true));

        $this->assertSame(['done', 'done'], array_column($done, 'action'));
        $this->assertSame(2, FakeReportSource::$calls);
        $this->assertSame(2, ReportCacheRun::where('trigger', 'schedule')->where('status', 'success')->count());

        $again = $this->warmer()->plan(scheduled: true);
        $this->assertSame(['skip', 'skip'], array_column($again, 'action'));
        $this->assertStringContainsString('Still fresh', $again[0]['reason']);
    }

    public function test_a_second_warming_run_waits_for_the_global_lock(): void
    {
        $lock = app(ReportCacheManager::class)->store()->lock(app(ReportCacheKey::class)->globalWarmLock(), 900);
        $this->assertTrue($lock->get());

        $result = $this->warmer()->run($this->warmer()->plan(scheduled: true));
        $this->assertSame('skipped', $result[0]['action']);
        $this->assertSame('Another warming run is in progress', $result[0]['reason']);
        $this->assertSame(0, FakeReportSource::$calls);
        $lock->release();
    }

    public function test_pause_stops_scheduled_warming_but_not_caching(): void
    {
        $this->warmer()->setPaused(true);

        $plan = $this->warmer()->plan(scheduled: true);
        $this->assertSame('Scheduled warming is paused', $plan[0]['reason']);
        $this->assertSame('skip', $plan[0]['action']);

        $r = app(ReportCacheManager::class)->fetch('fake-light', ['from' => '2026-10-31', 'to' => '2026-10-31']);
        $this->assertSame('computed', $r->state, 'pages still use the cache while warming is paused');

        $this->warmer()->setPaused(false);
        $this->assertNotSame('Scheduled warming is paused', $this->warmer()->plan(scheduled: true)[0]['reason']);
    }

    public function test_master_warming_switch_off_means_no_scheduled_work(): void
    {
        config(['report_cache.warming' => false]);
        $this->app->forgetInstance(ReportCacheWarmer::class);

        $this->artisan('reports:warm-cache', ['--scheduled' => true])->assertSuccessful();
        $this->assertSame(0, FakeReportSource::$calls);
    }

    public function test_dry_run_executes_nothing_and_changes_nothing(): void
    {
        $before = DB::connection('mysql')->table('report_cache')->count();

        $this->artisan('reports:warm-cache', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertSame(0, FakeReportSource::$calls);
        $this->assertSame($before, DB::connection('mysql')->table('report_cache')->count());
        $this->assertSame(0, ReportCacheRun::count());
    }

    public function test_command_arguments_are_validated(): void
    {
        $this->artisan('reports:warm-cache', ['--report' => 'App\\Models\\StaffUser'])->assertExitCode(2);
        $this->artisan('reports:warm-cache', ['--report' => 'fake-light', '--date' => '31-10-2026'])->assertExitCode(2);
        $this->artisan('reports:warm-cache', ['--report' => 'fake-light', '--date' => '2026-02-30'])->assertExitCode(2);
        $this->artisan('reports:warm-cache', ['--report' => 'fake-light', '--date' => '2026-11-15'])->assertExitCode(2);
        $this->assertSame(0, FakeReportSource::$calls);

        $this->artisan('reports:warm-cache', ['--report' => 'fake-off', '--date' => '2026-10-30'])->assertSuccessful();
        $this->assertSame(1, FakeReportSource::$calls, 'an explicit --report may warm a report whose schedule is off');
    }

    public function test_prune_removes_only_report_cache_records(): void
    {
        $cache = app(ReportCacheManager::class);
        $cache->fetch('fake-light', ['from' => '2026-10-31', 'to' => '2026-10-31']);       // stays
        $cache->fetch('fake-light', ['from' => '2026-01-01', 'to' => '2026-01-01']);       // will expire

        // Things that must survive: cost-alert duplicate guard, app settings, other cache tables.
        Cache::put('cost_alert_sent_2026-10-31', true, now()->endOfDay());
        AppSetting::set('cost_alert_threshold', '35');
        DB::connection('mysql')->table('cache')->insert(['key' => 'laravel-cache-other', 'value' => 's:1:"x";', 'expiration' => 1]);
        ReportCacheRun::create(['report_key' => 'fake-light', 'trigger' => 'request', 'status' => 'success', 'finished_at' => now()->subDays(40)]);

        $this->travel(4)->hours(); // history entry TTL (fresh 1 h + stale 2 h + 60 s grace) has expired
        $cache->fetch('fake-light', ['from' => '2026-10-31', 'to' => '2026-10-31']);       // recompute today's

        // Each entry is two rows: the result and its ":meta" size record.
        $rows = fn () => DB::connection('mysql')->table('report_cache')->where('key', 'like', '%:fake-light:c1:%')->count();

        $this->artisan('reports:prune-cache', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, $rows());

        $this->artisan('reports:prune-cache')->assertSuccessful();

        $this->assertSame(2, $rows());
        $this->assertSame('fresh', $cache->inspect('fake-light', ['from' => '2026-10-31', 'to' => '2026-10-31'])['state']);
        $this->assertTrue(Cache::has('cost_alert_sent_2026-10-31'));
        $this->assertSame('35', AppSetting::get('cost_alert_threshold'));
        $this->assertSame(1, DB::connection('mysql')->table('cache')->count(), 'Laravel\'s own cache table untouched');
        $this->assertSame(0, ReportCacheRun::where('finished_at', '<', now()->subDays(30))->count());
    }

    public function test_status_command_runs_without_calculating(): void
    {
        $this->artisan('reports:cache-status')->expectsOutputToContain('Fake Light')->assertSuccessful();
        $this->assertSame(0, FakeReportSource::$calls);
    }
}
