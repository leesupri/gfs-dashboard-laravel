<?php

namespace Tests\Feature\ReportCache;

use App\Models\AppSetting;
use App\Models\ReportCacheRun;
use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheOverrides;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\ReportQueryProbe;
use Carbon\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeDashboardSource;
use Tests\Support\FakeQueryProbe;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 2 management page: tabs, per-report policies, single-entry invalidation, safe prune,
 * health, permissions — through the real routes and middleware. The Dashboard calculation is
 * FakeDashboardSource and the Quinos probe is FakeQueryProbe; nothing reaches Quinos.
 */
class ReportCacheAdminTest extends TestCase
{
    use IsolatedReportDatabases;

    private const TODAY = '2026-10-31';

    private FakeQueryProbe $probe;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        FakeDashboardSource::$calls = 0;

        $this->probe = new FakeQueryProbe();
        $this->app->instance(ReportQueryProbe::class, $this->probe);

        $config = require base_path('config/report_cache.php');
        $config['enabled'] = true;
        $config['reports'] = ['dashboard' => ['source' => FakeDashboardSource::class] + $config['reports']['dashboard']];
        config(['report_cache' => $config]);
        $this->fresh();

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

    private function fresh(): void
    {
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    private function staff(array $routes): StaffUser
    {
        $user = StaffUser::create([
            'name' => 'Test ' . count($routes), 'username' => 'u' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true,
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

    private function policyForm(array $over = []): array
    {
        return $over + [
            'report' => 'dashboard', 'action' => 'save', 'enabled' => '1',
            'current_fresh' => 300, 'current_max_stale' => 900, 'history_fresh' => 3600, 'history_max_stale' => 21600,
            'warm_interval' => 900,
        ];
    }

    public function test_every_tab_renders_and_none_calculates_a_report(): void
    {
        $this->as($this->staff(['dashboard']))->get('/dashboard');
        $calls = FakeDashboardSource::$calls;
        $admin = $this->staff(['settings.reportCache']);

        $expect = [
            'overview' => ['Scheduled warming', 'Cache budget', 'Dashboard'],
            'policies' => ['Current (includes today)', 'History (past dates)', 'Scheduled warming', 'Save policy'],
            'entries'  => ['Stored entries', self::TODAY, 'Fresh', 'Remove'],
            'history'  => ['Execution history', 'Page visit'],
            'config'   => ['Resource limits', 'budget_mb', '128 MB', 'Safe prune', 'Processing windows'],
            'health'   => ['Scheduler', 'Quinos database', 'Connected', 'Payload usage', 'Zabbix integration'],
        ];
        foreach ($expect as $tab => $texts) {
            $this->as($admin)->get('/settings/report-cache?tab=' . $tab)->assertOk()->assertSeeInOrder($texts);
        }
        $this->assertSame($calls, FakeDashboardSource::$calls, 'the management page never calculates a report');
    }

    public function test_every_management_action_requires_the_cache_permission(): void
    {
        $viewer = $this->staff(['dashboard', 'summarySales.index']);

        $this->as($viewer)->get('/settings/report-cache?tab=health')->assertForbidden();
        $this->as($viewer)->post('/settings/report-cache/policy', $this->policyForm())->assertForbidden();
        $this->as($viewer)->post('/settings/report-cache/prune')->assertForbidden();
        $this->as($viewer)->post('/settings/report-cache/clear', ['report' => 'dashboard', 'scope' => 'key', 'key' => 'x'])->assertForbidden();
        $this->flushSession();
        $this->post('/settings/report-cache/prune')->assertRedirect(); // guest → login

        $this->assertNull(AppSetting::get(ReportCacheOverrides::SETTING));
        $this->assertSame(0, StaffAuditLog::count());
    }

    public function test_disabling_a_report_serves_it_live_and_is_audited(): void
    {
        $admin  = $this->staff(['settings.reportCache']);
        $viewer = $this->staff(['dashboard']);

        $this->as($admin)->post('/settings/report-cache/policy', $this->policyForm(['enabled' => '0']))
            ->assertRedirect(route('settings.reportCache', ['tab' => 'policies']))->assertSessionHas('success');
        $this->fresh();
        $this->assertFalse(app(ReportCacheRegistry::class)->get('dashboard')->enabled);

        $this->as($viewer)->get('/dashboard')->assertOk();
        $this->as($viewer)->get('/dashboard')->assertOk();
        $this->assertSame(2, FakeDashboardSource::$calls, 'disabled: every visit calculates live');
        $this->assertSame(0, app(ReportCacheManager::class)->budget()->usage()['entries']);

        $log = StaffAuditLog::where('action', 'report_cache.policy')->sole();
        $this->assertSame($admin->id, $log->actor_staff_user_id);
        $this->assertStringContainsString('caching on → off', $log->description);

        // Reset returns to the reviewed config.
        $this->as($admin)->post('/settings/report-cache/policy', ['report' => 'dashboard', 'action' => 'reset'])->assertSessionHas('success');
        $this->fresh();
        $this->assertTrue(app(ReportCacheRegistry::class)->get('dashboard')->enabled);
        $this->assertSame(2, StaffAuditLog::where('action', 'report_cache.policy')->count());
    }

    public function test_policy_changes_are_validated_and_only_differences_are_stored(): void
    {
        $admin = $this->staff(['settings.reportCache']);
        $base  = app(ReportCacheRegistry::class)->get('dashboard');

        foreach ([['current_fresh' => 10], ['history_max_stale' => 999999], ['warm_interval' => 60], ['report' => 'order-board'], ['report' => 'App\\Models\\StaffUser']] as $bad) {
            $this->as($admin)->post('/settings/report-cache/policy', $this->policyForm($bad))->assertSessionHasErrors();
        }
        $this->assertNull(AppSetting::get(ReportCacheOverrides::SETTING), 'nothing saved from invalid input');

        $this->as($admin)->post('/settings/report-cache/policy', $this->policyForm([
            'enabled' => $base->enabled ? '1' : '0',
            'current_fresh' => 120, 'current_max_stale' => $base->current['max_stale'],
            'history_fresh' => $base->history['fresh'], 'history_max_stale' => $base->history['max_stale'],
            'warm_interval' => $base->warm['interval'], 'warm_enabled' => $base->warm['enabled'] ? '1' : null,
        ]))->assertSessionHas('success');

        $this->assertSame(['dashboard' => ['current' => ['fresh' => 120]]], json_decode(AppSetting::get(ReportCacheOverrides::SETTING), true));
        $this->fresh();
        $p = app(ReportCacheRegistry::class)->get('dashboard');
        $this->assertSame(120, $p->current['fresh']);
        $this->assertSame($base->source, $p->source, 'source, permission and weight are never overridable');
        $this->assertSame($base->permission, $p->permission);
    }

    public function test_tampered_overrides_are_still_clamped(): void
    {
        AppSetting::set(ReportCacheOverrides::SETTING, json_encode(['dashboard' => [
            'current' => ['fresh' => 5, 'max_stale' => 99999999], 'source' => 'App\\Evil', 'permission' => 'nothing', 'weight' => 'light',
        ]]));
        $this->fresh();
        $p = app(ReportCacheRegistry::class)->get('dashboard');

        $this->assertSame(60, $p->current['fresh']);
        $this->assertSame(172800, $p->current['max_stale']);
        $this->assertSame(FakeDashboardSource::class, $p->source);
        $this->assertSame('dashboard', $p->permission);
    }

    public function test_single_entry_can_be_invalidated_by_key_only_within_its_report(): void
    {
        $this->as($this->staff(['dashboard']))->get('/dashboard');
        $cache = app(ReportCacheManager::class);
        $key   = array_key_first($cache->budget()->metas());
        $admin = $this->staff(['settings.reportCache']);

        foreach ([$key . ':meta', 'gfs:report:slot:heavy', 'cost_alert_sent_2026-10-31', str_replace(':dashboard:', ':summary-sales:', $key)] as $other) {
            $this->as($admin)->post('/settings/report-cache/clear', ['report' => 'dashboard', 'scope' => 'key', 'key' => $other, 'tab' => 'entries'])
                ->assertSessionHas('success', 'There was no such cached entry.');
        }
        $this->assertSame(1, $cache->budget()->usage()['entries']);

        $this->as($admin)->post('/settings/report-cache/clear', ['report' => 'dashboard', 'scope' => 'key', 'key' => $key, 'tab' => 'entries'])
            ->assertRedirect(route('settings.reportCache', ['tab' => 'entries']))
            ->assertSessionHas('success', 'Removed one cached entry of Dashboard.');
        $this->assertSame(0, $cache->budget()->usage()['entries']);
        $this->assertSame('not-cached', $cache->inspect('dashboard', ['from' => self::TODAY, 'to' => self::TODAY])['state']);
        $this->assertSame(5, StaffAuditLog::where('action', 'report_cache.clear')->count());
        $this->assertStringNotContainsString($key, StaffAuditLog::latest('id')->first()->description, 'audit log names the entry by a short hash');
    }

    public function test_safe_prune_from_the_page_is_audited_and_rate_limited(): void
    {
        ReportCacheRun::create(['report_key' => 'dashboard', 'trigger' => 'request', 'status' => 'success', 'finished_at' => now()->subDays(40)]);
        $admin = $this->staff(['settings.reportCache']);

        $this->as($admin)->get('/settings/report-cache?tab=config')->assertSeeInOrder(['History older than 30 days', '1']);
        $this->as($admin)->post('/settings/report-cache/prune')
            ->assertRedirect(route('settings.reportCache', ['tab' => 'config']))
            ->assertSessionHas('success', fn ($m) => str_contains($m, '1 old history row'));
        $this->assertSame(0, ReportCacheRun::count());
        $this->assertSame(1, StaffAuditLog::where('action', 'report_cache.prune')->where('actor_staff_user_id', $admin->id)->count());

        $this->as($admin)->post('/settings/report-cache/prune');
        $this->as($admin)->post('/settings/report-cache/prune');
        $this->as($admin)->post('/settings/report-cache/prune')->assertStatus(429);
    }

    public function test_there_is_no_global_clear(): void
    {
        $names = collect(Route::getRoutes()->getRoutes())->map->getName()->filter(fn ($n) => str_starts_with((string) $n, 'settings.reportCache'))->values()->all();
        $this->assertEqualsCanonicalizing([
            'settings.reportCache', 'settings.reportCache.clear', 'settings.reportCache.warming',
            'settings.reportCache.policy', 'settings.reportCache.prune',
        ], $names);

        $admin = $this->staff(['settings.reportCache']);
        $this->as($admin)->post('/settings/report-cache/clear', ['scope' => 'all'])->assertSessionHasErrors('report');
        $this->as($admin)->post('/settings/report-cache/clear', ['report' => '*', 'scope' => 'all'])->assertSessionHasErrors('report');
    }

    public function test_manual_refresh_explains_why_it_was_skipped(): void
    {
        $admin = $this->staff(['dashboard', 'settings.reportCache']);
        $this->assertSame('light', app(ReportCacheRegistry::class)->get('dashboard')->weight);

        // Other processes hold both light background slots; their queries are still running.
        $gate     = app(ReportCacheManager::class)->gate();
        $releases = [];
        $this->probe->open = [8 => true, 9 => true];
        foreach ([8, 9] as $conn) {
            $this->probe->conn = $conn;
            $releases[] = $gate->acquireSlot('light', ['report' => 'daily-hour', 'trigger' => 'schedule']);
        }
        $this->probe->conn = 100;
        $this->assertNotNull($releases[1]);

        $this->as($admin)->from('/dashboard')->post('/reports/cache/refresh', ['report' => 'dashboard', 'from' => self::TODAY, 'to' => self::TODAY])
            ->assertSessionHas('report_cache_notice', 'Not recalculated now: all light background slots are busy. Try again in a moment.');
        $this->assertSame(0, FakeDashboardSource::$calls);
        $this->assertSame(1, StaffAuditLog::where('action', 'report_cache.refresh')->count(), 'the attempt is audited');
        array_map(fn ($r) => $r(), $releases);
    }

    public function test_health_reports_failures_and_monitoring_json_has_no_confidential_data(): void
    {
        $this->probe->quinosUp = false;
        $admin = $this->staff(['settings.reportCache']);
        ReportCacheRun::create(['report_key' => 'dashboard', 'trigger' => 'schedule', 'status' => 'failed', 'message' => 'QueryException 2006', 'finished_at' => now()]);
        app(\App\Services\Reports\ReportCacheHealth::class)->recordSchedulerRun("'/usr/local/bin/php' 'artisan' reports:warm-cache --scheduled", 0);

        $this->as($admin)->get('/settings/report-cache?tab=health')->assertOk()
            ->assertSeeInOrder(['Running', 'Quinos database', 'Unreachable', 'QueryException 2002'])
            ->assertSee('QueryException 2006')
            ->assertSee('reports:warm-cache --scheduled')
            ->assertDontSee('/usr/local/bin/php');

        \Illuminate\Support\Facades\Artisan::call('reports:cache-status', ['--json' => true]);
        $json = json_decode(trim(\Illuminate\Support\Facades\Artisan::output()), true);
        $this->assertSame(0, $json['quinos_ok']);
        $this->assertSame(1, $json['app_db_ok']);
        $this->assertSame(1, $json['failed_24h']);
        $this->assertSame(0, $json['scheduler_last_success_age']);
        $this->assertEquals(0, $json['budget_used_pct']);

        $flat = json_encode($json);
        foreach ([config('database.connections.reports_mysql.host'), 'password', 'username', 'Test '] as $secret) {
            if ($secret) {
                $this->assertStringNotContainsString((string) $secret, $flat);
            }
        }
    }

    public function test_freshness_indicator_on_report_pages(): void
    {
        $viewer = $this->staff(['dashboard']);
        $this->as($viewer)->get('/dashboard')->assertOk()->assertSee('Calculated');
        $this->as($viewer)->get('/dashboard')->assertOk()->assertSee('Cached');

        $this->travel(app(ReportCacheRegistry::class)->get('dashboard')->current['fresh'] + 1)->seconds();
        $this->as($viewer)->get('/dashboard')->assertOk()->assertSee('Stale data from')->assertSee('refreshing in the background');
    }

    public function test_report_and_export_routes_are_preserved(): void
    {
        // Every report page and export that existed before the cache, with the same URL.
        $expected = [
            'dashboard' => 'dashboard', 'summarySales.index' => 'summary-sales', 'summarySales.export' => 'summary-sales/export',
            'sales.index' => 'sales', 'sales.export' => 'sales/export', 'sales.show' => 'sales/{invoiceId}',
            'itemSales.index' => 'item-sales', 'itemSales.export' => 'item-sales/export',
            'noSales.index' => 'no-sales', 'noSales.export' => 'no-sales/export',
            'reports.activityLog' => 'reports/activity-log', 'reports.dailyCategory' => 'reports/daily-category',
            'reports.dailyHour' => 'reports/daily-hour', 'reports.dailyItemCount' => 'reports/daily-item-count',
            'reports.void' => 'reports/void', 'reports.voidPayment' => 'reports/void/payment',
            'reports.voidCheck' => 'reports/void/check', 'reports.preOrderVoid' => 'reports/void/pre-order',
            'reports.orderBoard' => 'reports/order-board', 'reports.recipe.export' => 'reports/recipe/export',
            'reports.consumptionWarehouse.export' => 'reports/consumption-warehouse/export',
            'reports.consumptionDetailInvoice.export' => 'reports/consumption-detail-invoice/export',
        ];
        foreach ($expected as $name => $uri) {
            $this->assertTrue(Route::has($name), "route {$name} exists");
            $this->assertSame($uri, Route::getRoutes()->getByName($name)->uri(), "route {$name} keeps its URL");
        }

        // CSV exports of cached reports are always calculated live: their code paths never use the cache.
        foreach ([
            [\App\Http\Controllers\SummarySalesController::class, 'exportCsv'],
        ] as [$class, $method]) {
            $m   = new \ReflectionMethod($class, $method);
            $src = implode('', array_slice(file($m->getFileName()), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
            $this->assertStringNotContainsString('->fetch(', $src, "{$class}::{$method} does not read the cache");
        }
        foreach ([\App\Http\Controllers\DailyCategoryController::class, \App\Http\Controllers\DailyHourController::class, \App\Http\Controllers\DailyItemCountController::class] as $class) {
            $src = file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertLessThan(strpos($src, '->fetch('), strpos($src, "=== 'csv'"), "{$class}: the CSV branch returns before the cache is read");
        }
    }
}
