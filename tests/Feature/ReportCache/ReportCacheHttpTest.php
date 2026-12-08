<?php

namespace Tests\Feature\ReportCache;

use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeDashboardSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * End-to-end through the real routes and middleware, with the Dashboard's calculation swapped
 * for FakeDashboardSource so nothing reaches Quinos.
 */
class ReportCacheHttpTest extends TestCase
{
    use IsolatedReportDatabases;

    private const TODAY = '2026-10-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        FakeDashboardSource::$calls = 0;

        $config = require base_path('config/report_cache.php');
        $config['enabled'] = true;
        $config['reports'] = ['dashboard' => ['source' => FakeDashboardSource::class] + $config['reports']['dashboard']];
        config(['report_cache' => $config]);
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }

        // EOD table used by the "restrict today" rule, on the throw-away SQLite stand-in for Quinos.
        Schema::connection('reports_mysql')->create('tbl_daily_procedures', function ($t) {
            $t->date('date');
            $t->integer('closedBy_id')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(array $routes, bool $restricted = false): StaffUser
    {
        $user = StaffUser::create([
            'name' => 'Test ' . count($routes), 'username' => 'u' . uniqid(), 'password' => bcrypt('x'),
            'is_active' => true, 'restrict_today_report' => $restricted,
        ]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    public function test_cached_dashboard_is_still_permission_checked(): void
    {
        $allowed = $this->staff(['dashboard']);
        $denied  = $this->staff(['summarySales.index']);

        $this->as($allowed)->get('/dashboard')->assertOk()->assertSee('Calculated');
        $this->assertSame(1, FakeDashboardSource::$calls);

        $this->as($allowed)->get('/dashboard')->assertOk()->assertSee('Cached');
        $this->assertSame(1, FakeDashboardSource::$calls, 'second visit served from cache');

        $this->as($denied)->get('/dashboard')->assertForbidden();
        $this->flushSession()->get('/dashboard')->assertRedirect(route('login'));
    }

    public function test_today_restriction_applies_even_when_cache_is_warm(): void
    {
        $this->as($this->staff(['dashboard']))->get('/dashboard')->assertOk();       // fills today's entry

        $restricted = $this->staff(['dashboard', 'settings.reportCache'], restricted: true);
        $this->as($restricted)->get('/dashboard')->assertRedirect();               // clamped to yesterday by middleware
        $this->as($restricted)->post('/reports/cache/refresh', ['report' => 'dashboard', 'from' => self::TODAY, 'to' => self::TODAY])
            ->assertForbidden();
        $this->assertSame(1, FakeDashboardSource::$calls);
    }

    public function test_refresh_button_only_shown_with_cache_permission(): void
    {
        $this->as($this->staff(['dashboard']))->get('/dashboard')->assertOk()->assertDontSee(route('reportCache.refresh'));
        $this->as($this->staff(['dashboard', 'settings.reportCache']))->get('/dashboard')->assertOk()->assertSee(route('reportCache.refresh'));
    }

    public function test_refresh_route_requires_both_permissions_and_is_audited(): void
    {
        $payload = ['report' => 'dashboard', 'from' => self::TODAY, 'to' => self::TODAY];

        $this->as($this->staff(['dashboard']))->post('/reports/cache/refresh', $payload)->assertForbidden();
        $this->as($this->staff(['settings.reportCache']))->post('/reports/cache/refresh', $payload)->assertForbidden();
        $this->assertSame(0, FakeDashboardSource::$calls);

        $admin = $this->staff(['dashboard', 'settings.reportCache']);
        $this->as($admin)->from('/dashboard')->post('/reports/cache/refresh', ['report' => 'order-board'] + $payload)
            ->assertSessionHasErrors('report');
        $this->as($admin)->from('/dashboard')->post('/reports/cache/refresh', ['to' => '2026-10-01'] + $payload)
            ->assertSessionHasErrors('to');

        $this->as($admin)->from('/dashboard')->post('/reports/cache/refresh', $payload)
            ->assertRedirect('/dashboard')->assertSessionHas('report_cache_notice', 'Figures recalculated.');
        $this->assertSame(1, FakeDashboardSource::$calls);
        $this->assertSame(1, StaffAuditLog::where('action', 'report_cache.refresh')->where('actor_staff_user_id', $admin->id)->count());

        // Cooldown: a second refresh within 60 s does not recalculate.
        $this->as($admin)->from('/dashboard')->post('/reports/cache/refresh', $payload)
            ->assertSessionHas('report_cache_notice', fn ($n) => str_contains($n, 'less than 60 seconds'));
        $this->assertSame(1, FakeDashboardSource::$calls);

        $this->travel(61)->seconds();
        $this->as($admin)->from('/dashboard')->post('/reports/cache/refresh', $payload)
            ->assertSessionHas('report_cache_notice', 'Figures recalculated.');
        $this->assertSame(2, FakeDashboardSource::$calls);
    }

    public function test_management_page_requires_its_own_permission(): void
    {
        $this->as($this->staff(['dashboard', 'summarySales.index']))->get('/settings/report-cache')->assertForbidden();
        $this->as($this->staff(['dashboard']))->get('/dashboard')->assertOk()->assertDontSee(route('settings.reportCache'));

        $calls = FakeDashboardSource::$calls;
        $admin = $this->staff(['settings.reportCache']);
        $this->as($admin)->get('/settings/report-cache')->assertOk()
            ->assertSee('Report Cache Management')
            ->assertSeeInOrder(['Overview', 'Report Policies', 'Cache Entries', 'Execution History', 'Configuration', 'System Health'])
            ->assertSee(route('settings.reportCache'))                       // sidebar entry
            ->assertDontSee('Open report');                                  // no dashboard permission
        $this->assertSame($calls, FakeDashboardSource::$calls, 'monitoring never calculates a report');
    }

    public function test_management_page_shows_entries_usage_and_history(): void
    {
        $viewer = $this->staff(['dashboard']);
        $this->as($viewer)->get('/dashboard');
        $this->as($viewer)->get('/dashboard');

        $this->as($this->staff(['dashboard', 'settings.reportCache']))->get('/settings/report-cache')->assertOk()
            ->assertSeeInOrder(['Dashboard', 'Today', 'Fresh', 'Yesterday', 'Not cached'])
            ->assertSee('50%')                                               // 1 fresh hit, 1 calculated
            ->assertSee('Open report');
        $this->assertSame(1, FakeDashboardSource::$calls);

        $this->as($this->staff(['settings.reportCache']))->get('/settings/report-cache?tab=history')->assertOk()
            ->assertSee('Page visit');
        $this->as($this->staff(['settings.reportCache']))->get('/settings/report-cache?tab=history&status=failed')->assertOk()
            ->assertSee('No calculations recorded for these filters');
        $this->as($this->staff(['settings.reportCache']))->get('/settings/report-cache?tab=bogus')->assertRedirect();
        $this->as($this->staff(['settings.reportCache']))->get('/settings/report-cache?status=bogus')->assertRedirect();
    }

    public function test_management_page_works_before_migration(): void
    {
        Schema::connection('mysql')->drop('report_cache');
        Schema::connection('mysql')->drop('report_cache_runs');

        $admin = $this->staff(['settings.reportCache']);
        $this->as($admin)->get('/settings/report-cache')->assertOk()->assertSee('Cache store unreachable');
        $this->as($admin)->get('/settings/report-cache?tab=history')->assertOk()->assertSee('Run history is unavailable');
        foreach (['policies', 'entries', 'config', 'health'] as $tab) {
            $this->as($admin)->get('/settings/report-cache?tab=' . $tab)->assertOk();
        }
    }

    public function test_clear_one_entry_or_all_entries_is_audited(): void
    {
        $cache  = app(ReportCacheManager::class);
        $viewer = $this->staff(['dashboard']);
        $this->as($viewer)->get('/dashboard');
        $this->as($viewer)->get('/dashboard?start=2026-10-01&end=2026-10-30');
        $this->assertSame('fresh', $cache->inspect('dashboard', ['from' => self::TODAY, 'to' => self::TODAY])['state']);

        $entry = ['report' => 'dashboard', 'scope' => 'entry', 'from' => self::TODAY, 'to' => self::TODAY];
        $this->as($viewer)->post('/settings/report-cache/clear', $entry)->assertForbidden();

        $admin = $this->staff(['settings.reportCache']);
        $this->as($admin)->post('/settings/report-cache/clear', $entry)
            ->assertRedirect(route('settings.reportCache', ['tab' => 'overview']))->assertSessionHas('success');
        $this->assertSame('not-cached', $cache->inspect('dashboard', ['from' => self::TODAY, 'to' => self::TODAY])['state']);
        $this->assertSame('fresh', $cache->inspect('dashboard', ['from' => '2026-10-01', 'to' => '2026-10-30'])['state']);

        $this->as($admin)->post('/settings/report-cache/clear', ['report' => 'dashboard', 'scope' => 'all'])
            ->assertSessionHas('success', 'Cleared 1 cached record(s) of Dashboard.');
        $this->assertSame('not-cached', $cache->inspect('dashboard', ['from' => '2026-10-01', 'to' => '2026-10-30'])['state']);
        $this->assertSame(2, $cache->stats('dashboard', self::TODAY)['miss'], 'usage counters are kept');

        $this->assertSame(2, StaffAuditLog::where('action', 'report_cache.clear')->where('actor_staff_user_id', $admin->id)->count());
        $this->assertSame(2, FakeDashboardSource::$calls);
    }

    public function test_pause_and_resume_scheduled_warming_from_the_page(): void
    {
        $admin  = $this->staff(['settings.reportCache']);
        $warmer = app(ReportCacheWarmer::class);

        $this->as($this->staff(['dashboard']))->post('/settings/report-cache/warming', ['action' => 'pause'])->assertForbidden();
        $this->assertFalse($warmer->paused());

        $this->as($admin)->post('/settings/report-cache/warming', ['action' => 'pause'])->assertSessionHas('success');
        $this->assertTrue($warmer->paused());
        $this->as($admin)->get('/settings/report-cache')->assertSee('Resume');

        $this->as($admin)->post('/settings/report-cache/warming', ['action' => 'resume']);
        $this->assertFalse($warmer->paused());

        $this->assertSame(['report_cache.pause', 'report_cache.resume'],
            StaffAuditLog::where('actor_staff_user_id', $admin->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_status_json_for_monitoring(): void
    {
        $this->as($this->staff(['dashboard']))->get('/dashboard');

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('reports:cache-status', ['--json' => true]));
        $json = json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true);

        $this->assertSame(1, $json['enabled']);
        $this->assertSame(1, $json['store_reachable']);
        $this->assertSame(1, $json['entries']);
        $this->assertSame('fresh', $json['reports']['dashboard']['state']);
        $this->assertSame(1, $json['reports']['dashboard']['miss']);
        $this->assertSame(1, $json['reports']['dashboard']['runs_24h_success']);
        $this->assertStringNotContainsString('1650000', json_encode($json), 'no report figures in monitoring output');
    }

    public function test_cache_disabled_serves_live_figures_without_status_line(): void
    {
        config(['report_cache.enabled' => false]);
        $this->app->forgetInstance(ReportCacheManager::class);
        $user = $this->staff(['dashboard', 'settings.reportCache']);

        $this->as($user)->get('/dashboard')->assertOk()->assertDontSee(route('reportCache.refresh'));
        $this->as($user)->get('/dashboard')->assertOk();
        $this->assertSame(2, FakeDashboardSource::$calls);
        $this->assertSame(0, DB::connection('mysql')->table('report_cache')->count());
    }
}
