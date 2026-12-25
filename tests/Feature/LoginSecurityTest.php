<?php

namespace Tests\Feature;

use App\Helpers\ClientIp;
use App\Models\StaffUser;
use App\Services\Auth\LoginThrottle;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Mockery;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Staff login throttling behind the Docker gateway (every LAN browser appears as 172.19.0.1) and
 * the Cloudflare Tunnel (verified visitor address), CSRF and the Host allow-list. Synthetic staff
 * accounts only; nothing leaves the process.
 */
class LoginSecurityTest extends TestCase
{
    use IsolatedReportDatabases;

    private const GATEWAY = '172.19.0.1';
    private const LAN = 'http://192.168.1.20:8090';
    private const PUBLIC = 'http://portal.example.com';
    private const TOO_MANY = 'Too many login attempts';
    private const INVALID = 'Invalid username or password.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        config([
            'trustedproxy.proxies' => self::GATEWAY,
            'session.secure_auto'  => true,
            'session.secure'       => null,
            'auth.login_throttle'  => [
                'decay_seconds' => 60, 'per_username' => 5, 'per_username_ip' => 5, 'per_ip' => 30, 'per_shared_source' => 60,
                'requests_per_ip' => 60, 'requests_per_shared_source' => 300, 'shared_sources' => '172.16.0.0/12',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    private function staff(string $username, bool $active = true): StaffUser
    {
        return StaffUser::create(['name' => 'Staff ' . $username, 'username' => $username, 'password' => bcrypt('right-pass'), 'is_active' => $active]);
    }

    /** POST /login as Nginx would hand it to PHP: 'lan' (gateway) or a Cloudflare visitor address. */
    private function attempt(string $username, string $password, string $via = 'lan', array $headers = [])
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        if ($via === 'lan') {
            $server = ['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'lan'];
            $url = self::LAN;
        } else {
            $server = ['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'];
            $headers += ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => $via];
            $url = self::PUBLIC;
        }

        return $this->withServerVariables($server)->withHeaders($headers)->post($url . '/login', ['username' => $username, 'password' => $password]);
    }

    private function assertThrottled($response, string $message = ''): void
    {
        $response->assertRedirect();
        $this->assertStringStartsWith(self::TOO_MANY, (string) session('errors')?->first('username'), $message);
        $this->assertNull(session('staff_user_id'));
    }

    private function assertInvalid($response): void
    {
        $response->assertRedirect();
        $this->assertSame(self::INVALID, session('errors')?->first('username'));
        $this->assertNull(session('staff_user_id'));
    }

    private function assertLoggedIn($response, StaffUser $user, string $message = ''): void
    {
        $response->assertRedirect();
        $this->assertSame($user->id, session('staff_user_id'), $message);
    }

    /* ─────────────── account and address layers ─────────────── */

    public function test_two_staff_accounts_behind_one_gateway_have_separate_limits(): void
    {
        $a = $this->staff('anna');
        $b = $this->staff('budi');
        for ($i = 0; $i < 5; $i++) {
            $this->assertInvalid($this->attempt('anna', 'wrong'));
        }
        $this->assertThrottled($this->attempt('anna', 'right-pass'));
        $this->assertLoggedIn($this->attempt('budi', 'right-pass'), $b, 'another account on the same gateway is not blocked');
        $this->assertThrottled($this->attempt('ANNA ', 'right-pass'), 'username is normalised');
        $this->assertNull(ClientIp::verified(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => self::GATEWAY])), 'gateway is not a visitor');
        $this->assertSame($a->id, StaffUser::where('username', 'anna')->value('id'));
    }

    public function test_distributed_attempts_against_one_account_are_limited(): void
    {
        $this->staff('anna');
        foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3', '203.0.113.4', '203.0.113.5'] as $ip) {
            $this->assertInvalid($this->attempt('anna', 'wrong', $ip));
        }
        $this->assertThrottled($this->attempt('anna', 'right-pass', '203.0.113.99'));
        $this->assertThrottled($this->attempt('anna', 'right-pass'), 'the account limit also applies on the LAN');
    }

    public function test_one_visitor_trying_many_accounts_hits_the_address_limit(): void
    {
        $b = $this->staff('budi');
        for ($i = 0; $i < 30; $i++) {
            $this->assertInvalid($this->attempt('guess' . $i, 'wrong', '198.51.100.7'));
        }
        $this->assertThrottled($this->attempt('budi', 'right-pass', '198.51.100.7'));
        $this->assertLoggedIn($this->attempt('budi', 'right-pass', '198.51.100.8'), $b);
        $this->assertLoggedIn($this->attempt('budi', 'right-pass'), $b, 'LAN users do not share a Cloudflare visitor\'s limit');
    }

    public function test_shared_lan_source_has_a_broader_limit_that_spoofed_headers_cannot_escape(): void
    {
        $b = $this->staff('budi');
        for ($i = 0; $i < 60; $i++) {
            $spoof = ['X-Forwarded-For' => "203.0.113.$i", 'CF-Connecting-IP' => "198.51.100.$i", 'X-Real-IP' => "192.0.2.$i", 'True-Client-IP' => "192.0.2.$i"];
            $this->assertInvalid($this->attempt('guess' . $i, 'wrong', 'lan', $spoof));
        }
        $this->assertThrottled($this->attempt('budi', 'right-pass', 'lan', ['X-Forwarded-For' => '203.0.113.200', 'CF-Connecting-IP' => '198.51.100.200']));
        $this->assertLoggedIn($this->attempt('budi', 'right-pass', '198.51.100.9'), $b, 'tunnel visitors keep their own limits');
    }

    public function test_spoofed_visitor_headers_never_verify_an_address(): void
    {
        $lan = Request::create('http://192.168.1.20:8090/login', 'POST', [], [], [], [
            'REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'lan', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_GFS_ENTRY' => 'cloudflare-tunnel',
        ]);
        (new \App\Http\Middleware\TrustTunnelProxies())->handle($lan, fn ($r) => null);
        $this->assertSame(self::GATEWAY, $lan->ip());
        $this->assertNull(ClientIp::verified($lan));
        $this->assertSame('lan', ClientIp::entry($lan));

        $tunnel = Request::create('http://portal.example.com/login', 'POST', [], [], [], [
            'REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        (new \App\Http\Middleware\TrustTunnelProxies())->handle($tunnel, fn ($r) => null);
        $this->assertSame('203.0.113.9', ClientIp::verified($tunnel));
        $this->assertSame('tunnel', ClientIp::entry($tunnel));
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    public function test_success_clears_only_the_account_counters(): void
    {
        $a = $this->staff('anna');
        $ip = '198.51.100.7';
        for ($i = 0; $i < 4; $i++) {
            $this->assertInvalid($this->attempt('anna', 'wrong', $ip));
        }
        $this->assertLoggedIn($this->attempt('anna', 'right-pass', $ip), $a);

        $limiter = app(RateLimiter::class);
        $this->assertSame(0, $limiter->attempts('login:user:' . sha1('anna')), 'account counter cleared');
        $this->assertSame(0, $limiter->attempts('login:user-ip:' . sha1('anna|' . $ip)));
        $this->assertSame(4, $limiter->attempts('login:ip:' . sha1($ip)), 'address counter kept');

        for ($i = 0; $i < 5; $i++) {
            $this->assertInvalid($this->attempt('anna', 'wrong', $ip));
        }
        $this->assertThrottled($this->attempt('anna', 'right-pass', $ip));
    }

    public function test_responses_do_not_reveal_whether_an_account_exists(): void
    {
        $this->staff('anna');
        $this->staff('olduser', false);
        $this->assertInvalid($this->attempt('anna', 'wrong'));
        $this->assertInvalid($this->attempt('nobody', 'wrong'));
        $this->assertInvalid($this->attempt('olduser', 'right-pass'));

        for ($i = 0; $i < 4; $i++) {
            $this->attempt('nobody', 'wrong');
            $this->attempt('anna', 'wrong');
        }
        $this->assertThrottled($this->attempt('nobody', 'x'));
        $unknown = session('errors')->first('username');
        $this->assertThrottled($this->attempt('anna', 'x'));
        $this->assertSame($unknown, session('errors')->first('username'), 'same lockout text for real and unknown accounts');
    }

    public function test_every_login_request_is_capped_per_address(): void
    {
        $this->staff('anna');
        for ($i = 0; $i < 60; $i++) {
            $this->attempt('anna', 'right-pass', '198.51.100.7');
        }
        $this->attempt('anna', 'right-pass', '198.51.100.7')->assertStatus(429);
        $this->attempt('anna', 'right-pass', '198.51.100.8')->assertRedirect();
    }

    public function test_throttling_is_logged_without_passwords(): void
    {
        Log::spy();
        $this->staff('anna');
        for ($i = 0; $i < 6; $i++) {
            $this->attempt('anna', 'secret-guess-' . $i, '198.51.100.7');
        }
        Log::shouldHaveReceived('warning')->with('Staff login throttled', Mockery::on(function ($ctx) {
            return $ctx['path'] === 'web' && $ctx['username'] === 'anna' && $ctx['entry'] === 'tunnel' && $ctx['ip'] === '198.51.100.7'
                && in_array('user', $ctx['layers'], true) && !str_contains(json_encode($ctx), 'secret-guess');
        }))->once();
    }

    /* ─────────────── JSON API login (stock-count app) ─────────────── */

    private function apiAttempt(string $username, string $password, string $via = 'lan')
    {
        $server = $via === 'lan'
            ? ['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'lan']
            : ['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_FOR' => $via];

        // Phase 6E.3A: the mobile API is closed by default (config/mobile_api.php); these tests check its login limits
        // as they stand when an operator switches it on.
        config(['mobile_api.enabled' => true]);

        return $this->withServerVariables($server)->postJson(self::LAN . '/api/auth/login', ['username' => $username, 'password' => $password]);
    }

    public function test_api_login_shares_the_account_limits_with_the_web_form(): void
    {
        $this->staff('anna');
        for ($i = 0; $i < 3; $i++) {
            $this->assertInvalid($this->attempt('anna', 'wrong'));
        }
        $this->apiAttempt('anna', 'wrong')->assertStatus(401)->assertExactJson(['message' => 'Invalid credentials.']);
        $this->apiAttempt('anna', 'wrong', '198.51.100.7')->assertStatus(401);

        $locked = $this->apiAttempt('anna', 'right-pass');
        $locked->assertStatus(429)->assertHeader('Retry-After');
        $this->assertStringStartsWith(self::TOO_MANY, $locked->json('message'));
        $this->assertThrottled($this->attempt('anna', 'right-pass'), 'web form refuses too');
    }

    public function test_api_login_does_not_reveal_accounts_and_still_works(): void
    {
        $this->staff('anna');
        $this->staff('olduser', false);
        foreach (['nobody', 'olduser'] as $name) {
            $this->apiAttempt($name, 'right-pass')->assertStatus(401)->assertExactJson(['message' => 'Invalid credentials.']);
        }
        $this->apiAttempt('anna', 'wrong')->assertStatus(401)->assertExactJson(['message' => 'Invalid credentials.']);

        $ok = $this->apiAttempt('anna', 'right-pass', '198.51.100.7')->assertOk();
        $this->assertSame(64, strlen($ok->json('token')));
        $this->assertSame(0, app(RateLimiter::class)->attempts('login:user:' . sha1('anna')), 'success clears the account counter');
    }

    public function test_api_login_has_a_request_cap(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->apiAttempt('guess' . $i, 'wrong', '198.51.100.7');
        }
        $this->apiAttempt('anna', 'right-pass', '198.51.100.7')->assertStatus(429);
    }

    /* ─────────────── sessions, cookies, CSRF ─────────────── */

    public function test_lan_and_tunnel_logins_get_matching_cookies(): void
    {
        $a = $this->staff('anna');
        $lan = $this->attempt('anna', 'right-pass');
        $this->assertLoggedIn($lan, $a);
        $this->assertStringStartsWith('http://192.168.1.20:8090/', $lan->headers->get('Location'));
        $this->assertFalse(collect($lan->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === config('session.cookie'))->isSecure());

        $tunnel = $this->attempt('anna', 'right-pass', '198.51.100.7');
        $this->assertLoggedIn($tunnel, $a);
        $this->assertStringStartsWith('https://portal.example.com/', $tunnel->headers->get('Location'));
        $this->assertTrue(collect($tunnel->headers->getCookies())->firstWhere(fn ($c) => $c->getName() === config('session.cookie'))->isSecure());
    }

    public function test_csrf_is_enforced_on_login(): void
    {
        // The test suite normally skips CSRF; this test switches the real check back on.
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $a = $this->staff('anna');
        $server = ['REMOTE_ADDR' => self::GATEWAY, 'GFS_ENTRY' => 'cloudflare-tunnel'];
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-For' => '198.51.100.7'];

        $this->withServerVariables($server)->withHeaders($headers)
            ->post(self::PUBLIC . '/login', ['username' => 'anna', 'password' => 'right-pass'])->assertStatus(419);
        $this->withServerVariables($server)->withHeaders($headers)->withSession(['_token' => 'token-123'])
            ->post(self::PUBLIC . '/login', ['_token' => 'wrong', 'username' => 'anna', 'password' => 'right-pass'])->assertStatus(419);
        $ok = $this->withServerVariables($server)->withHeaders($headers)->withSession(['_token' => 'token-123'])
            ->post(self::PUBLIC . '/login', ['_token' => 'token-123', 'username' => 'anna', 'password' => 'right-pass']);
        $this->assertLoggedIn($ok, $a);
        $this->assertNotSame('token-123', session()->token(), 'session regenerated after login');
    }

    /* ─────────────── Host allow-list ─────────────── */

    public function test_host_allow_list_rejects_other_hosts_in_production(): void
    {
        config(['app.trusted_hosts' => ['portal.example.com', '192.168.1.20', 'localhost']]);
        // Laravel skips TrustHosts in local and test runs; this instance applies it as production does.
        $mw = new class($this->app) extends TrustHosts {
            protected function shouldSpecifyTrustedHosts()
            {
                return true;
            }
        };
        foreach (['http://portal.example.com/login' => true, 'http://192.168.1.20:8090/login' => true, 'http://localhost:8090/up' => true,
                  'http://evil.example.net/login' => false, 'http://portal.example.com.evil.net/' => false] as $url => $allowed) {
            try {
                $host = $mw->handle(Request::create($url), fn ($r) => $r->getHost());
                $this->assertTrue($allowed, "$url accepted");
                $this->assertSame(parse_url($url, PHP_URL_HOST), $host);
            } catch (SuspiciousOperationException) {
                $this->assertFalse($allowed, "$url rejected");
            }
        }
    }
}
