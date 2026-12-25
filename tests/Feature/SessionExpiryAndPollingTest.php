<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Models\UserPageLog;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.3B Part C, changed in Phase 6E.3C (session policy, docs/portal-quality-audit/33-session-policy.md): what
 * each automatic background request does to a session. Synthetic accounts in an in-memory database; the lifetime is
 * the configured one (120 minutes), moved through with the test clock.
 *
 *  - A session ends after the lifetime without genuine activity. The Kitchen feeds, screen receipts, the Runner's
 *    outcome lookup, the session status check and any request marked X-GFS-Background are passive: they never
 *    count, however often they run and however many tabs send them.
 *  - Page loads, forms, Kitchen actions and the session guard's activity report count, as before.
 *  - None of the background requests writes a page-visit row when it succeeds, uses the sign-in limits, or answers
 *    after the account is deactivated; a feed refuses once the permission is removed.
 *  - Every staff route refuses an ended session on its own: a page goes to the sign-in page, a script gets 401 with
 *    no data.
 */
class SessionExpiryAndPollingTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const PASSWORD = 'synthetic-pass-1';

    private const LIFETIME = 120;

    /** Background requests the portal's pages make on their own: [route, method, query or body, permission]. */
    private const POLLED = [
        'session.status'               => ['GET', [], null],
        'kitchen.monitor.feed'         => ['GET', ['station' => 'all'], 'kitchen.monitor.all'],
        'kitchen.monitor.receipts'     => ['POST', ['ids' => [1]], 'kitchen.monitor.all'],
        'kitchen.expo.feed'            => ['GET', [], 'kitchen.expo.view'],
        'kitchen.expo.collection.feed' => ['GET', [], 'kitchen.service.view'],
        'kitchen.service.feed'         => ['GET', [], 'kitchen.service.view'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->assertSame(self::LIFETIME, (int) config('session.lifetime'), 'the configured lifetime is unchanged');
    }

    private function account(string $username, array $routes): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . $username, 'username' => $username,
            'password' => Hash::make(self::PASSWORD), 'is_active' => true]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    private function wallAccount(): StaffUser
    {
        return $this->account('wall', ['dashboard', 'kitchen.monitor.all', 'kitchen.expo.view', 'kitchen.service.view']);
    }

    private function signIn(StaffUser $user): string
    {
        $this->app['session']->driver()->flush();
        $this->defaultCookies = [];
        $response = $this->post(route('login.post'), ['username' => $user->username, 'password' => self::PASSWORD]);
        $response->assertRedirect(route('welcome'));

        return $response->getCookie(config('session.cookie'))->getValue();
    }

    /** One request in its own "process": as a script (JSON, the default) or as a page load ($page). */
    private function send(string $sessionId, string $method, string $url, array $data = [], bool $page = false, array $headers = []): TestResponse
    {
        $this->app['session']->driver()->flush();   // each request starts empty, like a new PHP process
        $this->defaultCookies = [config('session.cookie') => $sessionId];
        try {
            if ($page) {
                $verb = strtolower($method);   // get(), post() ... send the session cookie; call() would not

                return $method === 'GET'
                    ? $this->withCredentials()->withHeaders($headers)->get($url . ($data ? '?' . http_build_query($data) : ''))
                    : $this->withCredentials()->withHeaders($headers)->{$verb}($url, $data);
            }

            return $method === 'GET'
                ? $this->withCredentials()->withHeaders($headers)->getJson($url . ($data ? '?' . http_build_query($data) : ''))
                : $this->withCredentials()->withHeaders($headers)->json($method, $url, $data);
        } finally {
            $this->defaultCookies = [];
            $this->defaultHeaders = [];   // withHeaders() would otherwise mark every later request too
        }
    }

    /** The answer a script gets once the session has ended: 401 and no data. */
    private function assertEnded(TestResponse $response, string $what): void
    {
        $this->assertSame(401, $response->status(), $what);
        $this->assertSame(['message', 'signed_in'], array_keys($response->json()), "$what: nothing but the refusal");
        $this->assertFalse($response->json('signed_in'));
    }

    private function poll(string $sessionId, string $route): TestResponse
    {
        [$method, $data] = self::POLLED[$route];

        return $this->send($sessionId, $method, route($route), $data);
    }

    private function signedIn(string $sessionId): bool
    {
        return $this->send($sessionId, 'GET', route('welcome'))->status() === 200;
    }

    // ── Session lifetime ─────────────────────────────────────────────────────────

    public function test_an_untouched_session_expires_after_the_configured_lifetime(): void
    {
        $user = $this->wallAccount();
        $kept = $this->signIn($user);
        $lost = $this->signIn($user);

        $this->travel(self::LIFETIME - 1)->minutes();
        $this->assertTrue($this->signedIn($kept), 'used once before the lifetime ran out');
        $this->travel(2)->minutes();
        $this->assertFalse($this->signedIn($lost), 'untouched for longer than the lifetime: expired');
        $this->assertFalse($this->poll($lost, 'session.status')->json('signed_in'));
    }

    public function test_status_checks_every_minute_never_keep_a_session_alive(): void
    {
        $session = $this->signIn($this->wallAccount());
        for ($minute = 1; $minute <= self::LIFETIME + 5; $minute++) {
            $this->travel(1)->minutes();
            $signedIn = $this->poll($session, 'session.status')->json('signed_in');
            if ($minute < self::LIFETIME) {
                $this->assertTrue($signedIn, "minute $minute");
            }
        }
        $this->assertFalse($signedIn, 'expired at the lifetime although the tab checked every minute');
        $this->assertFalse($this->signedIn($session));
    }

    /** Phase 6E.3C: no background request moves the activity time; genuine requests do. */
    public function test_background_requests_never_keep_a_session_and_genuine_requests_do(): void
    {
        $user = $this->wallAccount();
        $kept = [];
        $background = array_keys(self::POLLED) + [];
        foreach (array_keys(self::POLLED) as $route) {
            $session = $this->signIn($user);
            $this->travel(self::LIFETIME - 20)->minutes();
            $this->poll($session, $route);
            $this->travel(30)->minutes();   // 30 minutes after that request, 130 after the last genuine one
            $kept[$route] = $this->signedIn($session);
        }
        // A page script marking its own request as background makes any route passive.
        $session = $this->signIn($user);
        $this->travel(self::LIFETIME - 20)->minutes();
        $this->send($session, 'GET', route('welcome'), [], false, ['X-GFS-Background' => '1'])->assertOk();
        $this->travel(30)->minutes();
        $kept['marked X-GFS-Background'] = $this->signedIn($session);

        $genuine = [
            'page load'       => fn ($s) => $this->send($s, 'GET', route('welcome'), [], true)->assertOk(),
            'activity report' => fn ($s) => $this->send($s, 'POST', route('session.activity'))->assertNoContent(),
            'Kitchen action'  => fn ($s) => $this->send($s, 'POST', route('kitchen.monitor.progress'), [])->assertStatus(422),
        ];
        foreach ($genuine as $what => $request) {
            $session = $this->signIn($user);
            $this->travel(self::LIFETIME - 20)->minutes();
            $request($session);
            $this->travel(30)->minutes();
            $kept[$what] = $this->signedIn($session);
        }

        $this->assertSame(array_fill_keys(array_keys(self::POLLED), false) + [
            'marked X-GFS-Background' => false,
            'page load'               => true,
            'activity report'         => true,
            'Kitchen action'          => true,
        ], $kept);
    }

    public function test_a_monitor_left_open_on_a_managers_pc_expires_although_it_polls(): void
    {
        $session = $this->signIn($this->account('manager', ['dashboard', 'settings.staff', 'kitchen.monitor.all']));
        // One poll every 5 minutes of test clock stands for one every 5 seconds: the effect is the same.
        for ($minute = 5; $minute <= self::LIFETIME + 10; $minute += 5) {
            $this->travel(5)->minutes();
            $response = $this->poll($session, 'kitchen.monitor.feed');
            if ($minute < self::LIFETIME) {
                $response->assertOk();
            } else {
                $this->assertEnded($response, "poll at minute $minute");
            }
        }
        $this->assertFalse($this->poll($session, 'session.status')->json('signed_in'));
        $this->send($session, 'GET', route('settings.staff'), [], true)->assertRedirect(route('login'));
    }

    public function test_several_tabs_polling_together_cannot_prevent_the_idle_expiry(): void
    {
        $session = $this->signIn($this->wallAccount());
        $tabs = array_keys(self::POLLED);
        for ($minute = 1; $minute <= self::LIFETIME + 2; $minute++) {
            $this->travel(1)->minutes();
            foreach ($tabs as $route) {
                $answers[$route] = $this->poll($session, $route);
            }
            if ($minute === self::LIFETIME - 1) {
                foreach ($answers as $route => $response) {
                    $this->assertLessThan(400, $response->status(), "$route still answers before the lifetime");
                }
            }
        }
        foreach ($answers as $route => $response) {
            $route === 'session.status'
                ? $this->assertFalse($response->json('signed_in'))
                : $this->assertEnded($response, $route);
        }
    }

    // ── Side effects of polling ──────────────────────────────────────────────────

    public function test_successful_polls_write_no_page_visit_rows(): void
    {
        $session = $this->signIn($this->wallAccount());
        $before = UserPageLog::query()->count();
        $answers = [];
        foreach (array_keys(self::POLLED) as $route) {
            for ($i = 0; $i < 3; $i++) {
                $answers[$route] = $this->poll($session, $route)->status();
            }
        }
        foreach ($answers as $route => $status) {
            $this->assertLessThan(400, $status, "$route answers (success is what is skipped)");
        }
        $logged = UserPageLog::query()->pluck('route_name')->countBy()->all();
        $this->assertSame([], $logged, 'polling adds no page-visit rows');
        $this->assertSame($before, UserPageLog::query()->count());
    }

    public function test_polling_uses_no_sign_in_allowance_and_a_signed_out_poll_uses_no_feed_allowance(): void
    {
        $user = $this->wallAccount();
        $session = $this->signIn($user);
        $cache = app('cache')->store()->getStore();
        $keys = fn () => array_keys((new \ReflectionProperty($cache, 'storage'))->getValue($cache));
        $loginKeys = fn () => array_values(array_filter($keys(), fn ($k) => str_contains($k, 'login')));
        $before = $loginKeys();

        foreach (array_keys(self::POLLED) as $route) {
            for ($i = 0; $i < 5; $i++) {
                $this->poll($session, $route);
            }
        }
        $this->assertSame($before, $loginKeys(), 'no sign-in counter was touched by polling');

        // Signed out: StaffAuth answers before the feed's throttle, so nothing is counted against the account.
        $this->travel(self::LIFETIME + 1)->minutes();
        $feedKeys = fn () => array_values(array_filter($keys(), fn ($k) => str_contains($k, 'kmf:') || str_contains($k, 'krf:') || str_contains($k, 'kxf:')));
        $counted = $feedKeys();
        $this->assertEnded($this->poll($session, 'kitchen.monitor.feed'), 'signed-out poll');
        $this->assertSame($counted, $feedKeys());
    }

    public function test_polls_stop_answering_after_deactivation_and_feeds_refuse_after_permission_removal(): void
    {
        $user = $this->wallAccount();
        $session = $this->signIn($user);

        SecurityPermission::query()->where('staff_user_id', $user->id)->whereIn('route_name', ['kitchen.monitor.all', 'kitchen.expo.view', 'kitchen.service.view'])->delete();
        foreach (array_keys(self::POLLED) as $route) {
            $response = $this->poll($session, $route);
            if ($route === 'session.status') {
                $this->assertTrue($response->json('signed_in'));
                $this->assertFalse($this->send($session, 'GET', route('session.status', ['route' => 'kitchen.monitor']))->json('allowed'));

                continue;
            }
            $this->assertSame(403, $response->status(), "$route refuses once the permission is removed");
        }

        $user->forceFill(['is_active' => false])->save();
        foreach (array_keys(self::POLLED) as $route) {
            $response = $this->poll($session, $route);
            $route === 'session.status'
                ? $this->assertSame(['signed_in' => false, 'session' => null, 'allowed' => false], $response->json())
                : $this->assertEnded($response, $route);   // the screens treat 401 as "session ended"
        }
    }

    // ── Server-side authorisation is independent of the browser check ────────────

    public function test_every_staff_route_refuses_an_expired_session_by_itself(): void
    {
        $session = $this->signIn($this->account('admin', ['dashboard', 'settings.staff', 'settings.security']));
        $this->travel(self::LIFETIME + 1)->minutes();

        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();
            if (! in_array('staff.auth', $middleware, true) || str_starts_with($route->uri(), 'api/')) {
                continue;
            }
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            // A value each parameter's constraint accepts, so the route itself matches.
            $uri = '/' . ltrim(preg_replace_callback('/\{([^}?]+)\??\}/', function ($m) use ($route) {
                $pattern = $route->wheres[$m[1]] ?? null;
                foreach (['1', 'a', 'sales', '2026-01-01'] as $value) {
                    if ($pattern === null || preg_match('#^(' . $pattern . ')$#', $value)) {
                        return $value;
                    }
                }

                return '1';
            }, $route->uri()), '/');

            // Before any limiter (no 429, nothing counted) and before model binding (no 404 for a missing record).
            $page = $this->send($session, $method, $uri, [], true);
            $this->assertSame(302, $page->status(), "$method $uri answered {$page->status()} to an expired session (page)");
            $this->assertSame(route('login'), $page->headers->get('Location'), "$method $uri");
            $this->assertEnded($this->send($session, $method, $uri), "$method $uri (script)");
            $checked++;
        }
        $this->assertGreaterThan(150, $checked, 'every staff route was tried');
    }
}
