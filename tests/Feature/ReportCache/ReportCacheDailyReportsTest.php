<?php

namespace Tests\Feature\ReportCache;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Reports\Contracts\CacheableReport;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\Sources\ActivityLogSource;
use App\Services\Reports\Sources\DailyItemCountSource;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeItemCountSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/** The Daily Reports group registrations (Daily Category, Daily Hour, Daily Item Count, Activity Logs). */
class ReportCacheDailyReportsTest extends TestCase
{
    use IsolatedReportDatabases;

    private const DAY = '2026-10-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 10:00:00', 'Asia/Jakarta'));
        FakeItemCountSource::$computed = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function useConfig(array $reports): void
    {
        $config = require base_path('config/report_cache.php');
        $config['enabled'] = true;
        $config['reports'] = $reports;
        config(['report_cache' => $config]);
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    public function test_daily_reports_are_registered_with_valid_policies(): void
    {
        $registry = app(ReportCacheRegistry::class);   // the real config/report_cache.php

        foreach (['daily-category' => 'reports.dailyCategory', 'daily-hour' => 'reports.dailyHour',
                  'daily-item-count' => 'reports.dailyItemCount', 'activity-log' => 'reports.activityLog'] as $key => $route) {
            $p = $registry->get($key);
            $this->assertTrue($p->enabled, $key);
            $this->assertSame('on-demand', $p->strategy);
            $this->assertSame('global', $p->scope);
            $this->assertSame($route, $p->permission, 'cached data still needs the page permission');
            $this->assertFalse($p->warm['enabled'], 'not pre-loaded');
            $this->assertInstanceOf(CacheableReport::class, $registry->source($key));
        }
    }

    public function test_filters_are_part_of_the_key_and_normalised_like_the_controllers(): void
    {
        $item = new DailyItemCountSource();
        $this->assertSame(
            ['from' => self::DAY, 'to' => self::DAY, 'category' => 'Dairy', 'search' => 'milk'],
            $item->normalize(['from' => self::DAY . ' 00:00:00', 'to' => self::DAY, 'category' => ' Dairy ', 'search' => ' milk ', 'junk' => 'x']),
        );

        $log = new ActivityLogSource();
        $this->assertSame(1, $log->normalize(['from' => self::DAY, 'to' => self::DAY, 'page' => 'x'])['page']);
        $this->assertSame(1, $log->normalize(['from' => self::DAY, 'to' => self::DAY, 'page' => '-2'])['page']);
        $this->assertSame(3, $log->normalize(['from' => self::DAY, 'to' => self::DAY, 'page' => '3'])['page']);
        $this->assertArrayNotHasKey('junk', $log->normalize(['from' => self::DAY, 'to' => self::DAY, 'junk' => 'x']));

        $keys   = app(ReportCacheKey::class);
        $policy = app(ReportCacheRegistry::class)->get('daily-item-count');
        $base   = ['from' => self::DAY, 'to' => self::DAY, 'category' => '', 'search' => ''];
        $this->assertCount(3, array_unique([
            $keys->make($policy, $base),
            $keys->make($policy, ['category' => 'Dairy'] + $base),
            $keys->make($policy, ['search' => 'milk'] + $base),
        ]));
    }

    public function test_page_is_cached_per_filter_and_refresh_keeps_the_filters(): void
    {
        $this->useConfig(['daily-item-count' => ['source' => FakeItemCountSource::class]
            + (require base_path('config/report_cache.php'))['reports']['daily-item-count']]);
        Schema::connection('reports_mysql')->create('tbl_daily_procedures', function ($t) {
            $t->date('date');
            $t->integer('closedBy_id')->nullable();
        });

        $staff = StaffUser::create(['name' => 'T', 'username' => 'u1', 'password' => 'x', 'is_active' => true]);
        foreach (['reports.dailyItemCount', 'settings.reportCache'] as $r) {
            SecurityPermission::create(['staff_user_id' => $staff->id, 'route_name' => $r, 'can_view' => true]);
        }
        $as = fn () => $this->withSession(['staff_user_id' => $staff->id]);

        $as()->get('/reports/daily-item-count?category=Dairy&q=milk')->assertOk()
            ->assertSee('Fresh Milk')->assertSee('Calculated just now')
            ->assertSee('name="filters[category]" value="Dairy"', false)
            ->assertSee('name="filters[search]" value="milk"', false);
        $as()->get('/reports/daily-item-count?category=Dairy&q=milk')->assertOk()->assertSee('Cached data');
        $as()->get('/reports/daily-item-count')->assertOk();
        $this->assertCount(2, FakeItemCountSource::$computed, 'one calculation per filter combination');

        $this->assertSame(['from' => self::DAY, 'to' => self::DAY, 'category' => 'Dairy', 'search' => 'milk'], FakeItemCountSource::$computed[0]);

        $as()->post('/reports/cache/refresh', [
            'report' => 'daily-item-count', 'from' => self::DAY, 'to' => self::DAY,
            'filters' => ['category' => 'Dairy', 'search' => 'milk', 'junk' => 'ignored'],
        ])->assertSessionHas('report_cache_notice', 'Figures recalculated.');

        $this->assertSame(['from' => self::DAY, 'to' => self::DAY, 'category' => 'Dairy', 'search' => 'milk'], end(FakeItemCountSource::$computed));
    }
}
