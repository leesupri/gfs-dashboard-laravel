<?php

namespace Tests\Feature\ReportCache;

use App\Models\ReportCacheRun;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Reports\ReportBeingPreparedException;
use App\Services\Reports\ReportCacheHealth;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheMonitor;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\Reports\ReportCacheWarmer;
use App\Services\Reports\ReportQueryProbe;
use App\Services\Reports\SecretRedactor;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Tests\Support\FakeQueryProbe;
use Tests\Support\FakeReportSource;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 2.2: fail-safe background admission and recovery, foreground admission for heavy
 * reports, bounded retries, the read-only preflight command, secret redaction, scheduler
 * heartbeat checks and permissions. Fakes only: nothing reaches Quinos or Docker.
 */
class ReportCacheSafetyTest extends TestCase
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
        Carbon::setTestNow(Carbon::parse('2026-10-31 10:00:00', 'Asia/Jakarta'));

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
            'warming' => false,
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

    private function fresh(): void
    {
        foreach ([ReportCacheRegistry::class, ReportCacheKey::class, ReportCacheManager::class, ReportCacheWarmer::class, ReportCacheHealth::class, ReportCacheMonitor::class] as $c) {
            $this->app->forgetInstance($c);
        }
    }

    private function cache(): ReportCacheManager
    {
        return app(ReportCacheManager::class);
    }

    private function limits(array $limits): void
    {
        config(['report_cache.limits' => $limits + config('report_cache.limits')]);
        $this->fresh();
    }

    /** Holds a foreground slot as another process (its Quinos connection 555 is still open). */
    private function holdForeground(): \Closure
    {
        $this->probe->conn = 555;
        $this->probe->open[555] = true;
        $release = $this->cache()->gate()->acquireForeground(['report' => 'other', 'trigger' => 'request', 'weight' => 'heavy']);
        $this->probe->conn = 100;
        $this->assertNotNull($release);

        return $release;
    }

    /** @return array{0: int, 1: array} exit code and decoded --json output */
    private function preflight(array $options = []): array
    {
        $code = Artisan::call('reports:cache-preflight', ['--json' => true] + $options);

        return [$code, json_decode(trim(Artisan::output()), true)];
    }

    private function check(array $result, string $name): array
    {
        foreach ($result['checks'] as $c) {
            if ($c['check'] === $name) {
                return $c;
            }
        }
        $this->fail("check [{$name}] missing");
    }

    /* ───────────────────────── fail-safe background admission ───────────────────────── */

    public function test_long_running_quinos_query_pauses_background_work_and_it_resumes_afterwards(): void
    {
        $this->probe->busy = 1;

        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
        $this->assertStringContainsString('still running', (string) $this->cache()->lastSkipReason());
        $this->assertSame(0, FakeReportSource::$calls);

        // A visitor is still answered: the pause applies to background work only.
        $this->assertSame('computed', $this->cache()->fetch('fake-light', self::PAST)->state);

        $this->probe->busy = 0;
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
    }

    public function test_quinos_outage_keeps_background_paused_and_recovery_resumes_it(): void
    {
        $this->probe->quinosUp = false;

        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
        $this->assertStringContainsString('cannot be verified', (string) $this->cache()->lastSkipReason());
        $this->assertSame('paused', app(ReportCacheHealth::class)->protection(false)['mode']);

        // Even a full day later, with every record expired, nothing restarts by itself.
        $this->travel(86400 + 60)->seconds();
        $this->assertNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
        $this->assertSame(0, FakeReportSource::$calls);

        $this->probe->quinosUp = true;
        $this->assertNotNull($this->cache()->refresh('fake-light', self::TODAY, 'schedule'));
        $this->assertSame(1, FakeReportSource::$calls);
    }

    public function test_monitoring_json_exposes_the_protection_state(): void
    {
        $this->probe->unverifiable = true;
        $this->fresh();
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(1, $m['background_paused']);
        $this->assertSame(0, $m['verification_ok']);
        $this->assertSame('paused', $m['protection_mode']);
        $this->assertSame(2, $m['foreground_limit']);
    }

    /* ───────────────────────── foreground admission (heavy) ───────────────────────── */

    public function test_cold_heavy_page_visits_are_limited_to_the_foreground_slots(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $a = $this->holdForeground();
        $b = $this->holdForeground();

        try {
            $this->cache()->fetch('fake-heavy', self::TODAY);
            $this->fail('expected the busy state');
        } catch (ReportBeingPreparedException $e) {
            $this->assertSame(ReportBeingPreparedException::BUSY, $e->reason);
            $this->assertLessThanOrEqual(ReportBeingPreparedException::MAX_RETRY_SECONDS, $e->retryAfter);
        }
        $this->assertSame(0, FakeReportSource::$calls, 'no third heavy query was started');
        $this->assertSame(1, ReportCacheRun::where('status', 'skipped')->where('message', 'like', '%foreground heavy slots busy%')->count());

        // Light reports are not limited by the heavy slots.
        $this->assertSame('computed', $this->cache()->fetch('fake-light', self::TODAY)->state);

        $a();
        $this->assertSame('computed', $this->cache()->fetch('fake-heavy', self::TODAY)->state);
        $b();
        $this->assertSame(0, $this->cache()->gate()->foregroundUsage()['used']);
    }

    public function test_visitor_waits_briefly_for_a_foreground_slot(): void
    {
        Sleep::fake(syncWithCarbon: true);
        $this->limits(['foreground_heavy_slots' => 1, 'foreground_wait_seconds' => 3]);
        $release = $this->holdForeground();
        Sleep::whenFakingSleep(function () use (&$release) {
            if ($release) {
                $release();
                $release = null;
            }
        });

        $this->assertSame('computed', $this->cache()->fetch('fake-heavy', self::TODAY)->state);
        $this->assertSame(1, FakeReportSource::$calls);
    }

    public function test_foreground_slot_is_released_when_the_calculation_fails(): void
    {
        FakeReportSource::$fail = true;
        try {
            $this->cache()->fetch('fake-heavy', self::TODAY);
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, $this->cache()->gate()->foregroundUsage()['used']);
    }

    /* ───────────────────────────── bounded retries ───────────────────────────── */

    public function test_retry_page_is_bounded_and_offers_a_manual_check(): void
    {
        $this->assertSame(60, (new ReportBeingPreparedException('X', 500))->retryAfter);
        $this->assertSame(1, (new ReportBeingPreparedException('X', 0))->retryAfter);

        $e        = new ReportBeingPreparedException('Summary Sales', 10, ReportBeingPreparedException::BUSY);
        $schedule = $e->retrySchedule();
        $this->assertCount(ReportBeingPreparedException::MAX_AUTO_RETRIES, $schedule);
        $this->assertSame($schedule, array_values(array_map('intval', $schedule)));
        $this->assertLessThanOrEqual(60, max($schedule));

        $json = $e->render(Request::create('/x', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(503, $json->getStatusCode());
        $this->assertSame('10', $json->headers->get('Retry-After'));
        $this->assertSame('busy', json_decode($json->getContent(), true)['status']);

        $html = $e->render(Request::create('/x'));
        $this->assertSame(503, $html->getStatusCode());
        $this->assertStringContainsString('gfs-check-now', $html->getContent());
        $this->assertStringContainsString('gfs-retry-manual', $html->getContent());
        $this->assertStringContainsString('no-store', (string) $html->headers->get('Cache-Control'));
    }

    /* ───────────────────────────── preflight command ───────────────────────────── */

    public function test_preflight_passes_on_a_healthy_setup_and_changes_nothing(): void
    {
        $tables = fn () => [
            DB::connection('mysql')->table('report_cache')->count(),
            DB::connection('mysql')->table('report_cache_locks')->count(),
            ReportCacheRun::count(),
        ];
        $before = $tables();

        [$code, $r] = $this->preflight();

        $this->assertSame(0, $code);
        $this->assertSame('ok', $r['result']);
        $this->assertSame(0, $r['summary']['fail']);
        $this->assertSame('PASS', $this->check($r, 'Quinos connection')['status']);
        $this->assertSame('PASS', $this->check($r, 'Cache tables')['status']);
        $this->assertSame('PASS', $this->check($r, 'Pending migrations')['status']);
        $this->assertSame('PASS', $this->check($r, 'Scheduled warming')['status']);
        $this->assertSame('NOT VERIFIED', $this->check($r, 'Other containers')['status']);
        $this->assertSame($before, $tables(), 'the preflight writes nothing');
        $this->assertSame(0, FakeReportSource::$calls, 'and calculates nothing');
    }

    public function test_preflight_fails_when_quinos_is_unreachable(): void
    {
        $this->probe->quinosUp = false;
        [$code, $r] = $this->preflight();

        $this->assertSame(1, $code);
        $this->assertSame('fail', $r['result']);
        $this->assertSame('FAIL', $this->check($r, 'Quinos connection')['status']);
        $this->assertSame('NOT VERIFIED', $this->check($r, 'Quinos version')['status']);
        $this->assertSame('NOT VERIFIED', $this->check($r, 'Quinos process list')['status']);
    }

    public function test_preflight_names_the_quinos_compatibility_settings(): void
    {
        $quinos = fn (array $c) => config(['database.connections.reports_mysql' => $c + config('database.connections.reports_mysql')]);
        $detail = function (string $name): string {
            [, $r] = $this->preflight();

            return $this->check($r, $name)['detail'];
        };

        // Production values (MySQL 5.0.21, latin1).
        $quinos(['charset' => 'latin1', 'collation' => null, 'strict' => false, 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        $this->probe->serverVersion = '5.0.21-community-nt';
        $this->assertStringContainsString('Server reports 5.0.21-community-nt; connected with charset latin1, collation server default, '
            . 'strict sql_mode off, emulated prepares on.', $detail('Quinos version'));

        // Development defaults.
        $quinos(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'strict' => true, 'options' => [\PDO::ATTR_EMULATE_PREPARES => false]]);
        $this->assertStringContainsString('charset utf8mb4, collation utf8mb4_unicode_ci, strict sql_mode on, emulated prepares off',
            $detail('Quinos version'));

        // MySQL 5.0 refusing the utf8mb4 defaults (error 1115): the failure says what to set.
        $this->probe->quinosUp = false;
        $this->probe->pingError = 'QueryException 42000 (MySQL 1115)';
        $failed = $detail('Quinos connection');
        $this->assertStringContainsString('QueryException 42000 (MySQL 1115)', $failed);
        $this->assertStringContainsString('(charset utf8mb4, collation utf8mb4_unicode_ci, strict sql_mode on, emulated prepares off)', $failed);
        $this->assertStringContainsString('DB_REPORTS_* compatibility values in .env, see docs/quinos-connection.md', $failed);

        // Any other connection error gets no such hint.
        $this->probe->pingError = 'QueryException 2002';
        $this->assertStringNotContainsString('quinos-connection', $detail('Quinos connection'));
    }

    public function test_preflight_fails_on_critical_configuration(): void
    {
        config(['app.key' => '']);
        [$code, $r] = $this->preflight();
        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $this->check($r, 'APP_KEY')['status']);

        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'app.env' => 'production', 'app.debug' => true]);
        [$code, $r] = $this->preflight();
        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $this->check($r, 'Debug mode')['status']);

        config(['app.env' => 'testing', 'app.debug' => false, 'cache.stores.reports.connection' => 'reports_mysql']);
        [$code, $r] = $this->preflight();
        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $this->check($r, 'Cache store')['status']);
    }

    public function test_preflight_warns_without_failing(): void
    {
        $this->probe->unverifiable = true;
        $this->probe->grantList = ['SELECT', 'INSERT', 'USAGE'];
        config(['report_cache.warming' => true, 'report_cache.limits.budget_mb' => 99999]);

        [$code, $r] = $this->preflight(['--check-grants' => true]);

        $this->assertSame(0, $code);
        $this->assertSame('WARN', $this->check($r, 'Quinos process list')['status']);
        $this->assertStringContainsString('INSERT', $this->check($r, 'Quinos account privileges')['detail']);
        $this->assertSame('WARN', $this->check($r, 'Scheduled warming')['status']);
        $this->assertStringContainsString('budget_mb=99999', $this->check($r, 'Limits and thresholds')['detail']);
    }

    public function test_preflight_reports_the_scheduler_heartbeat(): void
    {
        [, $r] = $this->preflight();
        $this->assertSame('WARN', $this->check($r, 'Scheduler heartbeat')['status'], 'never seen');

        app(ReportCacheHealth::class)->recordSchedulerRun("'/usr/local/bin/php' 'artisan' reports:email-scheduled", 0);
        [, $r] = $this->preflight();
        $this->assertSame('PASS', $this->check($r, 'Scheduler heartbeat')['status']);

        $this->travel(1801)->seconds();
        [, $r] = $this->preflight();
        $hb = $this->check($r, 'Scheduler heartbeat');
        $this->assertSame('WARN', $hb['status']);
        $this->assertStringContainsString('limit 1800 s', $hb['detail']);

        $this->fresh();
        $m = app(ReportCacheMonitor::class)->metrics();
        $this->assertSame(1, $m['scheduler_expired']);
        $this->assertSame('expired', $m['scheduler_state']);
    }

    public function test_preflight_reports_quinos_charsets_without_changing_them(): void
    {
        // The local Quinos copy: latin1 database default, utf8mb4 connection -> informational WARN.
        $connection = config('database.connections.reports_mysql');
        [$code, $r] = $this->preflight();
        $this->assertSame(0, $code);
        $cs = $this->check($r, 'Quinos character sets');
        $this->assertSame('WARN', $cs['status']);
        $this->assertStringContainsString('latin1', $cs['detail']);
        $this->assertSame($connection, config('database.connections.reports_mysql'), 'nothing is changed automatically');

        $this->probe->charsetList = ['character_set_connection' => 'utf8mb4', 'character_set_server' => 'utf8mb4', 'database_default' => 'utf8mb4'];
        [, $r] = $this->preflight();
        $this->assertSame('PASS', $this->check($r, 'Quinos character sets')['status']);

        $this->probe->charsetList = null;
        [, $r] = $this->preflight();
        $this->assertSame('NOT VERIFIED', $this->check($r, 'Quinos character sets')['status']);
    }

    public function test_preflight_detects_the_documented_default_admin_password(): void
    {
        [, $r] = $this->preflight();
        $this->assertSame('PASS', $this->check($r, 'Default admin password')['status'], 'no admin account');

        $admin = StaffUser::create(['name' => 'Admin', 'username' => 'Admin', 'password' => bcrypt('admin123'), 'is_active' => true]);
        [$code, $r] = $this->preflight();
        $this->assertSame(0, $code);
        $this->assertSame('WARN', $this->check($r, 'Default admin password')['status'], 'outside production');

        config(['app.env' => 'production', 'app.debug' => false, 'app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        [$code, $r] = $this->preflight();
        $this->assertSame(1, $code);
        $check = $this->check($r, 'Default admin password');
        $this->assertSame('FAIL', $check['status'], 'active default admin in production blocks');
        $this->assertStringNotContainsString('admin123', $check['detail'], 'the password is never printed');

        $admin->forceFill(['is_active' => false])->save();
        [, $r] = $this->preflight();
        $this->assertSame('WARN', $this->check($r, 'Default admin password')['status'], 'inactive: cannot log in, still reported');

        $admin->forceFill(['is_active' => true, 'password' => bcrypt('a-changed-password')])->save();
        [, $r] = $this->preflight();
        $this->assertSame('PASS', $this->check($r, 'Default admin password')['status']);
    }

    public function test_preflight_json_reports_the_effective_cache_switches(): void
    {
        config(['report_cache.adaptive.enabled' => true]);
        [, $r] = $this->preflight();
        $this->assertSame(['enabled' => true, 'warming' => false, 'adaptive' => true], $r['settings'], 'pilot settings');

        config(['report_cache.enabled' => false, 'report_cache.warming' => true, 'report_cache.adaptive.enabled' => false]);
        [, $r] = $this->preflight();
        $this->assertSame(['enabled' => false, 'warming' => true, 'adaptive' => false], $r['settings']);
        $this->assertStringContainsString('REPORT_CACHE_ADAPTIVE=false', $this->check($r, 'Report cache switch')['detail']);
    }

    /* ───────────────────────────── secret redaction ───────────────────────────── */

    public function test_preflight_and_monitoring_output_never_contain_secrets(): void
    {
        $secrets = [
            'app'    => 'base64:' . base64_encode('0123456789abcdef0123456789abcdef'),
            'appdb'  => 'AppDb-S3cret-value',
            'quinos' => 'Quinos-S3cret-value',
            'smtp'   => 'Smtp-S3cret-value',
        ];
        config([
            'app.key' => $secrets['app'],
            'database.connections.mysql.password' => $secrets['appdb'],
            'database.connections.reports_mysql.password' => $secrets['quinos'],
            'mail.mailers.smtp.password' => $secrets['smtp'],
            // A misconfigured value that ends up in a check's detail text:
            'report_cache.limits.budget_mb' => $secrets['appdb'],
        ]);

        Artisan::call('reports:cache-preflight', ['--json' => true]);
        $json = Artisan::output();
        Artisan::call('reports:cache-preflight');
        $table = Artisan::output();
        Artisan::call('reports:cache-status', ['--json' => true]);
        $status = Artisan::output();

        foreach ([$json, $table, $status] as $out) {
            foreach ($secrets as $s) {
                $this->assertStringNotContainsString($s, $out);
            }
        }
        $this->assertStringContainsString(SecretRedactor::MASK, $json);
    }

    public function test_redactor_masks_known_values_pairs_and_urls(): void
    {
        $r = new SecretRedactor(['hunter2-long', 'base64:QUJDREVGR0g=']);

        $this->assertSame('pw [redacted] and [redacted]', $r->redact('pw hunter2-long and base64:QUJDREVGR0g='));
        $this->assertSame('DB_PASSWORD=[redacted] MAIL_PASSWORD: [redacted]', $r->redact('DB_PASSWORD=abc MAIL_PASSWORD: "x y"'));
        $this->assertSame('mysql://gfs:[redacted]@db/x', $r->redact('mysql://gfs:pa55@db/x'));
        $this->assertSame(['a' => ['b' => '[redacted]']], $r->redactArray(['a' => ['b' => 'hunter2-long']]));
        $this->assertSame('ordinary text', $r->redact('ordinary text'));
    }

    /* ───────────────────────────── permissions ───────────────────────────── */

    public function test_health_tab_shows_phase_22_status_only_with_the_cache_permission(): void
    {
        config(['database.connections.reports_mysql.password' => 'Quinos-S3cret-value']);
        $make = function (array $routes) {
            $u = StaffUser::create(['name' => 'T', 'username' => 'u' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
            foreach ($routes as $route) {
                SecurityPermission::create(['staff_user_id' => $u->id, 'route_name' => $route, 'can_view' => true]);
            }

            return $u;
        };

        $viewer = $make(['dashboard']);
        $this->withSession(['staff_user_id' => $viewer->id])->get('/settings/report-cache?tab=health')->assertForbidden();

        $admin = $make(['settings.reportCache']);
        $this->withSession(['staff_user_id' => $admin->id])->get('/settings/report-cache?tab=health')->assertOk()
            ->assertSee('Protection mode')
            ->assertSee('Application and PHP')
            ->assertSee('Foreground heavy slots')
            ->assertDontSee('Quinos-S3cret-value');
    }
}
