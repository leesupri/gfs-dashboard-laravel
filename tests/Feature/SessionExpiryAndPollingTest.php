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
 * Phase 6E.3B Part C: what each automatic background request does to a session. Synthetic accounts in an in-memory
 * database; the session lifetime is the configured one (120 minutes), moved through with the test clock. Findings and
 * proposed policies: docs/portal-quality-audit/30-session-expiry-and-polling.md.
 *
 *  - The session status check (every 60 s while a tab is visible) never extends a session: it runs without
 *    StartSession.
 *  - Every Kitchen feed and screen receipt runs through StartSession, so each poll renews the session: a screen left
 *    polling stays signed in for as long as it polls. Recorded here as the current behaviour; changing it is a policy
 *    decision for the owner (doc 30), not made in this phase.
 *  - None of them writes a page-visit row when it succeeds, uses the sign-in limits, or answers after the account is
 *    deactivated; a feed refuses once the permission is removed.
 *  - Every staff route refuses an expired session on its own, whatever the browser check did or did not do.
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

    private function send(string $sessionId, string $method, string $url, array $data = []): TestResponse
    {
        $this->app['session']->driver()->flush();   // each request starts empty, like a new PHP process
        $this->defaultCookies = [config('session.cookie') => $sessionId];
        try {
            return $method === 'GET'
                ? $this->withCredentials()->getJson($url . ($data ? '?' . http_build_query($data) : ''))
                : $this->withCredentials()->json($method, $url, $data);
        } finally {
            $this->defaultCookies = [];
        }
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

    /** The finding of Part C: each Kitchen poll renews the session it runs in. */
    public function test_each_kitchen_poll_renews_the_session_and_the_status_check_does_not(): void
    {
        $user = $this->wallAccount();
        $renews = [];
        foreach (array_keys(self::POLLED) as $route) {
            $session = $this->signIn($user);
            $this->travel(self::LIFETIME - 20)->minutes();
            $this->poll($session, $route);
            $this->travel(30)->minutes();   // 30 minutes after that one request, 130 after the sign-in
            $renews[$route] = $this->signedIn($session);
        }

        $this->assertSame([
            'session.status'               => false,
            'kitchen.monitor.feed'         => true,
            'kitchen.monitor.receipts'     => true,
            'kitchen.expo.feed'            => true,
            'kitchen.expo.collection.feed' => true,
            'kitchen.service.feed'         => true,
        ], $renews);
    }

    public function test_a_screen_polling_every_five_seconds_is_still_signed_in_after_a_full_shift(): void
    {
        $session = $this->signIn($this->wallAccount());
        // 10 hours at one poll every 5 seconds is 7,200 polls; one per 10 minutes of test clock shows the same effect.
        for ($i = 0; $i < 60; $i++) {
            $this->travel(10)->minutes();
            $this->assertNotSame(302, $this->poll($session, 'kitchen.monitor.feed')->status(), "poll $i");
        }
        $this->assertTrue($this->signedIn($session), 'a polling screen never reaches the idle lifetime');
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
        $this->poll($session, 'kitchen.monitor.feed')->assertRedirect(route('login'));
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
                : $response->assertRedirect(route('login'));   // the screens treat a redirect as "session ended"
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
            $response = $this->send($session, $method, $uri);
            $status = $response->status();

            // Before any limiter (no 429, nothing counted) and before model binding (no 404 for a missing record).
            $this->assertSame(302, $status, "$method $uri answered $status to an expired session");
            $this->assertSame(route('login'), $response->headers->get('Location'), "$method $uri");
            $checked++;
        }
        $this->assertGreaterThan(150, $checked, 'every staff route was tried');
    }
}
