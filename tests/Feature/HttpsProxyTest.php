<?php

namespace Tests\Feature;

use App\Helpers\PublicUrl;
use App\Mail\MenuCostAlertMail;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertItem;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Providers\AppServiceProvider;
use Carbon\Carbon;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsMenuEngineering;
use Tests\TestCase;

/**
 * HTTPS behind the Cloudflare Tunnel and plain HTTP on the LAN, from one installation:
 *  - LAN browsers → Nginx :8090 (GFS_ENTRY=lan, forwarding headers removed) → PHP-FPM;
 *  - cloudflared → Nginx 127.0.0.1:8091 (GFS_ENTRY=cloudflare-tunnel, X-Forwarded-Proto https,
 *    X-Forwarded-For = CF-Connecting-IP) → PHP-FPM;
 *  - PHP sees the gfs_network gateway (172.19.0.1) as the connecting address for both;
 *  - forwarded headers count only on tunnel-marked requests from TRUSTED_PROXIES;
 *  - cookies are Secure on HTTPS only; e-mail links always use the public APP_URL.
 * The helpers below reproduce what each Nginx listener hands to PHP.
 * No network, no real mail (faked); Quinos is in-memory SQLite.
 */
class HttpsProxyTest extends TestCase
{
    use IsolatedReportDatabases, SeedsMenuEngineering;

    private const GATEWAY = '172.19.0.1';
    private const PUBLIC = 'http://portal.example.com';   // what Nginx receives from cloudflared (plain HTTP)
    private const LAN = 'http://192.168.1.20:8090';
    private const HTTPS = ['X-Forwarded-Proto' => 'https'];
    private const VISITOR = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-10-31 10:00:00', 'Asia/Jakarta'));
        config([
            'trustedproxy.proxies' => self::GATEWAY,
            'session.secure_auto'  => true,
            'session.secure'       => null,
            'app.url'              => 'https://portal.example.com',
            'mail.allow_private_links' => false,
        ]);
        Route::middleware('web')->get('/__https-probe', fn (Request $r) => response()->json([
            'secure' => $r->isSecure(), 'scheme' => $r->getScheme(), 'host' => $r->getHost(), 'port' => $r->getPort(), 'ip' => $r->ip(),
            'url' => url('/reports/x'), 'route' => route('login'), 'asset' => asset('images/brand/login-bg.jpeg'), 'full' => $r->fullUrl(),
        ]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    private function client(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    /** What Nginx's tunnel listener passes for a Cloudflare visitor. */
    private function tunnel(string $visitor = self::VISITOR, string $from = self::GATEWAY): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $from, 'GFS_ENTRY' => 'cloudflare-tunnel'])
            ->withHeaders(self::HTTPS + ['X-Forwarded-For' => $visitor]);
    }

    /** What Nginx's LAN listener passes (every browser appears as the Docker gateway). */
    private function lan(): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'lan']);
    }

    private function cookie($response, string $name): ?\Symfony\Component\HttpFoundation\Cookie
    {
        foreach ($response->headers->getCookies() as $c) {
            if ($c->getName() === $name) {
                return $c;
            }
        }

        return null;
    }

    private function staff(array $routes = []): StaffUser
    {
        $user = StaffUser::create(['name' => 'Https Test', 'username' => 'https' . uniqid(), 'password' => bcrypt('secret-pass'), 'is_active' => true]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function alert(): MenuCostAlert
    {
        $alert = MenuCostAlert::create([
            'reference' => 'MCA-261031-00001', 'type' => 'single', 'source' => 'manual', 'severity' => 'high', 'sender_name' => 'Synthetic',
            'subject' => '[GFS] Test', 'period_from' => '2026-10-01', 'period_to' => '2026-10-30', 'calculated_at' => now(), 'price_level' => 2,
            'cost_basis' => 'average', 'item_count' => 1, 'summary' => ['items' => 1, 'high' => 1], 'recipients' => [],
            'delivery_status' => 'draft', 'workflow_status' => 'open',
        ]);
        MenuCostAlertItem::create([
            'alert_id' => $alert->id, 'item_id' => 1, 'item_code' => 'T-1', 'item_name' => 'Test item', 'category' => 'Mains', 'price' => 58461,
            'price_source' => 'price2', 'cost_source' => 'recipe', 'cost' => 39130, 'cost_pct' => 66.9, 'margin' => 19331, 'severity' => 'high',
            'complete' => true, 'reasons' => ['high_cost'], 'thresholds' => ['warning' => 45, 'high' => 60], 'ingredients' => [],
        ]);

        return $alert->fresh();
    }

    /* ─────────────── scheme detection ─────────────── */

    public function test_https_through_the_trusted_proxy(): void
    {
        $r = $this->tunnel()->getJson(self::PUBLIC . '/__https-probe')->assertOk();

        $this->assertTrue($r->json('secure'));
        $this->assertSame('portal.example.com', $r->json('host'));
        $this->assertSame(443, $r->json('port'));
        $this->assertSame(self::VISITOR, $r->json('ip'), 'Cloudflare visitor address');
        $this->assertSame('https://portal.example.com/reports/x', $r->json('url'));
        $this->assertSame('https://portal.example.com/login', $r->json('route'));
        $this->assertSame('https://portal.example.com/images/brand/login-bg.jpeg', $r->json('asset'), 'HTTPS asset URL');
        $this->assertTrue($this->cookie($r, config('session.cookie'))->isSecure(), 'session cookie Secure on HTTPS');
        $this->assertTrue($this->cookie($r, 'XSRF-TOKEN')->isSecure());
    }

    public function test_direct_lan_http_keeps_working(): void
    {
        $r = $this->client('192.168.1.50')->getJson(self::LAN . '/__https-probe')->assertOk();

        $this->assertFalse($r->json('secure'));
        $this->assertSame('http://192.168.1.20:8090/reports/x', $r->json('url'));
        $this->assertSame('http://192.168.1.20:8090/images/brand/login-bg.jpeg', $r->json('asset'), 'HTTP LAN asset URL');
        $this->assertFalse($this->cookie($r, config('session.cookie'))->isSecure(), 'LAN HTTP login needs a non-Secure cookie');
        $this->assertFalse($this->cookie($r, 'XSRF-TOKEN')->isSecure());
    }

    public function test_localhost_development(): void
    {
        $r = $this->client('127.0.0.1')->getJson('http://localhost:8000/__https-probe')->assertOk();
        $this->assertFalse($r->json('secure'));
        $this->assertSame('http://localhost:8000/reports/x', $r->json('url'));

        $spoof = $this->client('127.0.0.1')->withHeaders(self::HTTPS)->getJson('http://localhost:8000/__https-probe');
        $this->assertFalse($spoof->json('secure'), 'localhost is not a trusted proxy by default');
    }

    public function test_forwarded_headers_from_untrusted_clients_are_ignored(): void
    {
        $headers = self::HTTPS + ['X-Forwarded-Host' => 'evil.example.net', 'X-Forwarded-Port' => '444', 'X-Forwarded-For' => '203.0.113.9',
            'Forwarded' => 'for=203.0.113.9;proto=https;host=evil.example.net'];
        $r = $this->client('192.168.1.50')->withHeaders($headers)->getJson(self::LAN . '/__https-probe')->assertOk();

        $this->assertFalse($r->json('secure'));
        $this->assertSame('192.168.1.20', $r->json('host'));
        $this->assertSame('192.168.1.50', $r->json('ip'));
        $this->assertSame('http://192.168.1.20:8090/reports/x', $r->json('url'));
        $this->assertFalse($this->cookie($r, config('session.cookie'))->isSecure());

        // Through the LAN listener (gateway address), even if Nginx had let the headers through.
        $visitorHeaders = ['CF-Connecting-IP' => '203.0.113.9', 'X-Real-IP' => '203.0.113.9', 'True-Client-IP' => '203.0.113.9'];
        $r = $this->lan()->withHeaders($headers + $visitorHeaders)->getJson(self::LAN . '/__https-probe')->assertOk();
        $this->assertFalse($r->json('secure'));
        $this->assertSame('192.168.1.20', $r->json('host'));
        $this->assertSame(self::GATEWAY, $r->json('ip'), 'no visitor address from LAN headers');
        $this->assertSame('http://192.168.1.20:8090/reports/x', $r->json('url'));
    }

    public function test_a_client_cannot_forge_the_tunnel_marker(): void
    {
        // A header named like the marker arrives as HTTP_GFS_ENTRY, never as the FastCGI variable.
        $r = $this->lan()->withHeaders(self::HTTPS + ['GFS-Entry' => 'cloudflare-tunnel', 'X-Forwarded-For' => '203.0.113.9'])
            ->getJson(self::LAN . '/__https-probe')->assertOk();
        $this->assertFalse($r->json('secure'));
        $this->assertSame(self::GATEWAY, $r->json('ip'));

        // A tunnel-marked request from an address outside TRUSTED_PROXIES is not trusted either.
        $r = $this->tunnel(self::VISITOR, '10.9.9.9')->getJson(self::PUBLIC . '/__https-probe')->assertOk();
        $this->assertFalse($r->json('secure'));
        $this->assertSame('10.9.9.9', $r->json('ip'));
    }

    public function test_lan_and_tunnel_requests_are_handled_independently(): void
    {
        $tunnel = $this->tunnel()->getJson(self::PUBLIC . '/__https-probe')->assertOk();
        $lan = $this->lan()->getJson(self::LAN . '/__https-probe')->assertOk();

        $this->assertTrue($tunnel->json('secure'));
        $this->assertSame('https://portal.example.com/reports/x', $tunnel->json('url'));
        $this->assertSame(self::VISITOR, $tunnel->json('ip'));
        $this->assertTrue($this->cookie($tunnel, config('session.cookie'))->isSecure());

        $this->assertFalse($lan->json('secure'));
        $this->assertSame('http://192.168.1.20:8090/reports/x', $lan->json('url'));
        $this->assertSame(self::GATEWAY, $lan->json('ip'));
        $this->assertFalse($this->cookie($lan, config('session.cookie'))->isSecure());
    }

    public function test_tunnel_listener_https_flag_works_without_proxy_trust(): void
    {
        // Nginx also sets HTTPS=on on the tunnel listener: HTTPS stays correct if TRUSTED_PROXIES is wrong.
        config(['trustedproxy.proxies' => null]);
        $r = $this->withServerVariables(['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'])
            ->getJson('https://portal.example.com/__https-probe')->assertOk();
        $this->assertTrue($r->json('secure'));
        $this->assertSame('https://portal.example.com/reports/x', $r->json('url'));
        $this->assertSame(self::GATEWAY, $r->json('ip'), 'visitor address not trusted without TRUSTED_PROXIES');
    }

    public function test_tunnel_may_report_the_scheme_and_visitor_only(): void
    {
        $r = $this->tunnel()->withHeaders(['X-Forwarded-Host' => 'evil.example.net', 'X-Forwarded-Port' => '444', 'X-Forwarded-Prefix' => '/evil',
            'CF-Connecting-IP' => '203.0.113.66', 'True-Client-IP' => '203.0.113.67'])->getJson(self::PUBLIC . '/__https-probe')->assertOk();

        $this->assertTrue($r->json('secure'));
        $this->assertSame('portal.example.com', $r->json('host'), 'X-Forwarded-Host is not trusted');
        $this->assertSame(443, $r->json('port'), 'X-Forwarded-Port is not trusted');
        $this->assertSame(self::VISITOR, $r->json('ip'), 'only the X-Forwarded-For Nginx set from CF-Connecting-IP');
        $this->assertSame('https://portal.example.com/reports/x', $r->json('url'), 'no forwarded prefix');
    }

    public function test_trust_is_configurable_and_can_be_switched_off(): void
    {
        config(['trustedproxy.proxies' => null]);
        $r = $this->tunnel()->getJson(self::PUBLIC . '/__https-probe');
        $this->assertFalse($r->json('secure'), 'TRUSTED_PROXIES=none: nothing trusted');

        config(['trustedproxy.proxies' => '10.0.0.0/8, 172.19.0.0/16']);
        $r = $this->tunnel()->getJson(self::PUBLIC . '/__https-probe');
        $this->assertTrue($r->json('secure'), 'CIDR list');
    }

    public function test_trusted_proxies_setting_defaults_to_the_gateway(): void
    {
        $load = function (?string $value) {
            $saved = [$_ENV['TRUSTED_PROXIES'] ?? null, $_SERVER['TRUSTED_PROXIES'] ?? null];
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
            if ($value !== null) {
                $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;
            }
            try {
                return (require base_path('config/trustedproxy.php'))['proxies'];
            } finally {
                unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
                if ($saved[0] !== null) { $_ENV['TRUSTED_PROXIES'] = $saved[0]; }
                if ($saved[1] !== null) { $_SERVER['TRUSTED_PROXIES'] = $saved[1]; }
            }
        };
        $this->assertSame(self::GATEWAY, $load(null));
        $this->assertNull($load('none'));
        $this->assertNull($load(''));
        $this->assertSame('172.20.0.1, 10.0.0.0/8', $load('172.20.0.1, 10.0.0.0/8'));
    }

    public function test_explicit_secure_cookie_setting_wins(): void
    {
        config(['session.secure_auto' => false, 'session.secure' => true]);
        $r = $this->client('192.168.1.50')->getJson(self::LAN . '/__https-probe');
        $this->assertTrue($this->cookie($r, config('session.cookie'))->isSecure(), 'SESSION_SECURE_COOKIE=true: Secure everywhere (LAN HTTP login then fails)');
    }

    public function test_trusted_hosts_are_exact_and_anchored(): void
    {
        config(['app.trusted_hosts' => ['portal.example.com', '192.168.1.20']]);
        $patterns = array_filter((new TrustHosts($this->app))->hosts());
        Request::setTrustedHosts($patterns);

        $this->assertSame('portal.example.com', Request::create('http://portal.example.com/')->getHost());
        $this->assertSame('192.168.1.20', Request::create('http://192.168.1.20:8090/')->getHost());
        foreach (['http://portal.example.com.evil.net/', 'http://quinosxexample.com/', 'http://evil.net/'] as $bad) {
            try {
                Request::create($bad)->getHost();
                $this->fail("$bad accepted");
            } catch (SuspiciousOperationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /* ─────────────── login, logout, session, CSRF ─────────────── */

    public function test_login_and_logout_through_the_tunnel_stay_on_https(): void
    {
        $user = $this->staff();
        $page = $this->tunnel()->get(self::PUBLIC . '/login')->assertOk();
        $page->assertSee('action="https://portal.example.com/login"', false);
        $this->assertStringNotContainsString('http://portal.example.com', $page->getContent());

        $login = $this->tunnel()->post(self::PUBLIC . '/login', ['username' => $user->username, 'password' => 'secret-pass']);
        $login->assertRedirect();
        $this->assertStringStartsWith('https://portal.example.com/', $login->headers->get('Location'));
        $this->assertTrue($this->cookie($login, config('session.cookie'))->isSecure());
        $this->assertSame($user->id, session('staff_user_id'));

        $logout = $this->tunnel()->post(self::PUBLIC . '/logout');
        $this->assertSame('https://portal.example.com/login', $logout->headers->get('Location'));
    }

    public function test_login_on_the_lan_stays_on_http(): void
    {
        $user = $this->staff();
        $this->client('192.168.1.50')->get(self::LAN . '/login')->assertOk()->assertSee('action="http://192.168.1.20:8090/login"', false);
        $login = $this->client('192.168.1.50')->post(self::LAN . '/login', ['username' => $user->username, 'password' => 'secret-pass']);
        $this->assertStringStartsWith('http://192.168.1.20:8090/', $login->headers->get('Location'));
        $this->assertFalse($this->cookie($login, config('session.cookie'))->isSecure());
    }

    /* ─────────────── report pages, downloads, pagination ─────────────── */

    public function test_report_links_downloads_and_pagination_use_https_through_the_tunnel(): void
    {
        $this->seedQuinos();
        $user = $this->staff(['reports.itemEngineering', 'reports.itemEngineering.export']);
        $page = $this->withSession(['staff_user_id' => $user->id])->tunnel()
            ->get(self::PUBLIC . '/reports/item-engineering?start=2026-10-01&end=2026-10-30&per_page=2')->assertOk();
        $html = $page->getContent();

        $this->assertStringNotContainsString('http://portal.example.com', $html, 'no http:// URL of the public host');
        $this->assertStringContainsString('https://portal.example.com/reports/item-engineering/export', $html, 'Excel download link');
        $this->assertMatchesRegularExpression('#https://portal.example.com/reports/item-engineering\?[^"]*page=2#', $html, 'pagination');

        $lan = $this->withSession(['staff_user_id' => $user->id])->client('192.168.1.50')
            ->get(self::LAN . '/reports/item-engineering?start=2026-10-01&end=2026-10-30')->assertOk()->getContent();
        $this->assertStringContainsString('http://192.168.1.20:8090/reports/item-engineering/export', $lan);
        $this->assertStringNotContainsString('https://192.168.1.20', $lan, 'LAN pages are not forced to HTTPS');
    }

    /* ─────────────── front-end assets ─────────────── */

    public function test_vite_assets_are_same_origin_and_production_ignores_a_stray_hot_file(): void
    {
        if (!is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('public/build/manifest.json missing: run npm run build');
        }
        $hot = tempnam(sys_get_temp_dir(), 'vite-hot');
        file_put_contents($hot, 'http://[::1]:5173');
        try {
            $vite = $this->app->make(Vite::class);
            $vite->useHotFile($hot);
            $this->assertStringContainsString('5173', $vite(['resources/js/app.js'])->toHtml(), 'development: the dev server');

            AppServiceProvider::configureVite(true);
            $tags = $vite(['resources/css/app.css', 'resources/js/app.js'])->toHtml();
            $this->assertStringNotContainsString('5173', $tags, 'production never loads the Vite dev server');
            $this->assertStringNotContainsString('http', $tags, 'no absolute (mixed-content-prone) asset URL');
            $this->assertMatchesRegularExpression('#src="/build/assets/app-[^"]+\.js"#', $tags);
            $this->assertMatchesRegularExpression('#href="/build/assets/app-[^"]+\.css"#', $tags);
        } finally {
            @unlink($hot);
        }
    }

    /* ─────────────── e-mail links ─────────────── */

    public function test_alert_email_links_use_the_public_https_url_even_when_rendered_in_a_lan_request(): void
    {
        $user = $this->staff(['reports.menuCostAlerts']);
        $alert = $this->alert();
        $html = $this->withSession(['staff_user_id' => $user->id])->client('192.168.1.50')
            ->get(self::LAN . '/reports/menu-cost-alerts/' . $alert->id . '/email')->assertOk()->getContent();

        $this->assertStringContainsString('href="https://portal.example.com/reports/menu-cost-alerts/' . $alert->id . '"', $html);
        $this->assertStringContainsString('href="https://portal.example.com/reports/item-engineering"', $html);
        $this->assertStringNotContainsString('192.168.', $html);
        $this->assertStringContainsString('Gundaling Farmstead · GFS Portal', $html);
        $this->assertStringNotContainsString('GFS Dashboard', $html);
    }

    public function test_email_links_ignore_a_forged_host_through_the_tunnel(): void
    {
        $user = $this->staff(['reports.menuCostAlerts']);
        $alert = $this->alert();
        $html = $this->withSession(['staff_user_id' => $user->id])->tunnel()->withHeaders(['X-Forwarded-Host' => 'evil.example.net'])
            ->get('http://other-name.example.org/reports/menu-cost-alerts/' . $alert->id . '/email')->assertOk()->getContent();

        preg_match_all('/href="([^"]+)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $href) {
            $this->assertStringStartsWith('https://portal.example.com/', $href);
        }
        $this->assertStringNotContainsString('evil.example.net', $html);
        $this->assertStringNotContainsString('other-name.example.org', $html);
    }

    public function test_cli_generated_email_uses_app_url(): void
    {
        // As in the scheduler (menu-cost:run): no browser request, only APP_URL.
        $this->app->instance('request', Request::create('http://localhost/'));
        $html = (new MenuCostAlertMail($this->alert()))->render();

        preg_match_all('/href="([^"]+)"/', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $href) {
            $this->assertStringStartsWith('https://portal.example.com/', $href);
        }
    }

    public function test_private_or_local_app_url_never_reaches_an_email(): void
    {
        $alert = $this->alert();
        foreach (['http://192.168.1.20:8090', 'http://localhost', 'http://127.0.0.1:8000', 'http://172.19.0.1', 'http://100.101.102.103',
                  'http://gfs-server', 'https://gfs.local', 'http://[::1]:8000'] as $url) {
            config(['app.url' => $url]);
            $html = (new MenuCostAlertMail($alert))->render();
            $this->assertStringNotContainsString('href=', $html, $url);
            $this->assertStringNotContainsString(parse_url($url, PHP_URL_HOST), $html, $url);
            $this->assertStringContainsString('Reports → Menu Cost Alerts', $html, 'the page is named instead');
        }

        config(['app.url' => 'http://192.168.1.20:8090', 'mail.allow_private_links' => true]);
        $this->assertStringContainsString('href="http://192.168.1.20:8090/reports/menu-cost-alerts/', (new MenuCostAlertMail($alert))->render(), 'explicit local-testing switch');
    }

    public function test_public_url_classification(): void
    {
        foreach (['https://portal.example.com', 'https://portal.pimsgundaling.com', 'http://8.8.8.8'] as $u) {
            $this->assertTrue(PublicUrl::isPublic($u), $u);
        }
        foreach (['http://localhost', 'http://app.localhost', 'http://10.0.0.5', 'http://172.19.0.1', 'http://192.168.2.78', 'http://127.0.0.1',
                  'http://169.254.1.1', 'http://100.64.0.1', 'http://[fd00::1]', 'http://[::1]', 'http://gfs', 'http://x.lan', 'http://x.internal',
                  'http://x.home.arpa', '', 'not a url'] as $u) {
            $this->assertFalse(PublicUrl::isPublic($u), $u);
        }
        config(['app.url' => 'https://portal.example.com/']);
        $this->assertSame('https://portal.example.com/item-sales', PublicUrl::to('/item-sales'));
        $this->assertSame('https://portal.example.com/login', PublicUrl::route('login'));
        config(['app.url' => 'ftp://portal.example.com']);
        $this->assertNull(PublicUrl::to('/x'));
    }
}
