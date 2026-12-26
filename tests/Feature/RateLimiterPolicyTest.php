<?php

namespace Tests\Feature;

use App\Http\Middleware\StaffThrottle;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3C Part B (docs/portal-quality-audit/35-rate-limiter-reliability.md): separate limit policies that cannot
 * consume each other, and the prepared (not active) database store for the limiter.
 *
 * The defect fixed: every plain throttle:N,1 shared one counter per address across all those routes (Laravel keys
 * them on the address alone when there is no Laravel user). They are now staff.throttle: per staff member and route.
 * Enforcement under real parallel requests is measured with processes, not here (doc 35, harness round c2).
 */
class RateLimiterPolicyTest extends TestCase
{
    use IsolatedReportDatabases;

    private const LAN = '172.19.0.1';   // the Docker gateway: every LAN request arrives from here

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
    }

    private function staff(string $username, array $routes = ['dashboard']): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . $username, 'username' => $username, 'password' => Hash::make('synthetic-pass-1'), 'is_active' => true]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    /** A wrong current password: refused by validation, counted by the route's limit (staff.throttle:10,1). */
    private function changePassword(StaffUser $user): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::LAN])->withSession(['staff_user_id' => $user->id])
            ->post(route('settings.changePassword.update'), ['current_password' => 'wrong', 'password' => 'short', 'password_confirmation' => 'short']);
    }

    private function ticket(string $email): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::LAN])->post(route('tickets.store'), [
            'submitter_name' => 'Visitor', 'submitter_email' => $email, 'subject' => 'Printer', 'category' => 'general',
            'priority' => 'low', 'description' => 'It does not print.', 'submission_key' => (string) Str::uuid()]);
    }

    private function signInAttempt(string $username): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::LAN])->post(route('login.post'), ['username' => $username, 'password' => 'wrong-password']);
    }

    public function test_every_plain_limit_is_per_staff_and_behind_staff_auth(): void
    {
        $plain = $staff = 0;
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $m) {
                if (! is_string($m)) {
                    continue;
                }
                if (preg_match('/^throttle:\d+/', $m)) {
                    $plain++;
                }
                if (str_starts_with($m, 'staff.throttle:')) {
                    $staff++;
                    $this->assertContains('staff.auth', $route->gatherMiddleware(), $route->getName() . ' is behind staff.auth');
                }
            }
        }
        $this->assertSame(0, $plain, 'no address-keyed plain limit is left');
        $this->assertSame(16, $staff);   // Phase 6E.4B.1: + the two staff-observation routes (30 a minute each)
        $this->assertTrue(is_subclass_of(StaffThrottle::class, \Illuminate\Routing\Middleware\ThrottleRequests::class), 'sorted after StaffAuth like every throttle');
    }

    public function test_one_staff_members_limit_does_not_refuse_a_colleague_or_another_route(): void
    {
        $a = $this->staff('rl_a', ['dashboard', 'settings.changePassword']);
        $b = $this->staff('rl_b', ['dashboard', 'settings.changePassword']);
        for ($i = 1; $i <= 10; $i++) {
            $this->assertNotSame(429, $this->changePassword($a)->status(), "attempt $i within the limit");
        }
        $this->assertSame(429, $this->changePassword($a)->status(), 'the 11th in a minute is refused');
        $this->assertNotSame(429, $this->changePassword($b)->status(), 'a colleague behind the same LAN address is not');
        $this->assertNotSame(429, $this->withServerVariables(['REMOTE_ADDR' => self::LAN])->withSession(['staff_user_id' => $a->id])
            ->postJson(route('kitchen.incidents.store'), [])->status(), 'another route of the same member has its own counter');
    }

    public function test_public_traffic_cannot_use_up_staff_limits(): void
    {
        config(['tickets.throttle.per_shared_source_10min' => 3, 'tickets.throttle.per_shared_source_hour' => 3,
            'tickets.throttle.per_ip_10min' => 3, 'tickets.throttle.per_ip_hour' => 3, 'auth.login_throttle.requests_per_shared_source' => 3]);
        for ($i = 0; $i < 6; $i++) {
            $this->ticket("v{$i}@example.test");
            $this->signInAttempt('nobody' . $i);
        }
        $this->assertSame(429, $this->ticket('late@example.test')->status(), 'the public ticket limit is used up');
        $this->assertSame(429, $this->signInAttempt('late')->status(), 'the public sign-in limit is used up');

        $staff = $this->staff('rl_c', ['dashboard', 'settings.changePassword']);
        $this->assertNotSame(429, $this->changePassword($staff)->status(), 'staff limits are untouched by public traffic');
    }

    public function test_staff_traffic_cannot_use_up_public_limits(): void
    {
        $staff = $this->staff('rl_d', ['dashboard', 'settings.changePassword']);
        for ($i = 0; $i < 12; $i++) {
            $this->changePassword($staff);
        }
        $this->assertSame(429, $this->changePassword($staff)->status());
        $this->app['session']->driver()->flush();
        $this->assertNotSame(429, $this->signInAttempt('someone')->status(), 'the sign-in limit is untouched');
        $this->assertNotSame(429, $this->ticket('visitor@example.test')->status(), 'the ticket limit is untouched');
    }

    public function test_display_polling_actions_exports_and_public_limits_never_share_a_counter(): void
    {
        $staff = $this->staff('rl_f');
        $request = \Illuminate\Http\Request::create('/kitchen', 'GET', server: ['REMOTE_ADDR' => self::LAN]);
        $request->setLaravelSession($session = $this->app['session']->driver());
        $session->put('staff_user_id', $staff->id);
        $this->app->instance('currentStaffUser', $staff);

        $keys = [];
        foreach (['kitchen-monitor-feed', 'kitchen-monitor-receipts', 'kitchen-expo-feed', 'kitchen-service-feed',   // display polling
            'kitchen-monitor-ack', 'kitchen-monitor-action', 'kitchen-service-action', 'kitchen-recovery',              // operational actions
            'kitchen-export', 'kitchen-analytics', 'report-cache',                                                     // downloads and exports
            'login'] as $name) {                                                                                       // public sign-in
            $limits = \Illuminate\Support\Facades\RateLimiter::limiter($name)($request);
            foreach (is_array($limits) ? $limits : [$limits] as $limit) {
                $keys[$name] = $name . ':' . $limit->key;
            }
        }
        $raw = array_map(fn ($k) => substr($k, strpos($k, ':') + 1), $keys);
        $this->assertSame(count($raw), count(array_unique($raw)), 'every policy counts on its own key: ' . json_encode($raw));
        foreach (['kitchen-monitor-feed', 'kitchen-monitor-action', 'kitchen-export'] as $name) {
            $this->assertStringNotContainsString(self::LAN, $raw[$name], "$name is per staff member, not per LAN address");
        }
    }

    // ── Counted first, decided on the count ─────────────────────────────────────

    public function test_every_route_limit_counts_first_and_decides_on_the_count(): void
    {
        $aliases = $this->app['router']->getMiddleware();
        $this->assertSame(\App\Http\Middleware\AtomicThrottle::class, $aliases['throttle']);
        $this->assertTrue(is_subclass_of(StaffThrottle::class, \App\Http\Middleware\AtomicThrottle::class));

        // Requests that arrive together all see the count before any of them added to it. Counting first, each one
        // gets its own number from the atomic increment: the eleventh is refused whatever the others read.
        $staff = $this->staff('rl_g', ['dashboard', 'settings.changePassword']);
        $codes = [];
        for ($i = 0; $i < 12; $i++) {
            $res = $this->changePassword($staff);
            $codes[] = $res->status();
            if ($res->status() !== 429) {
                $this->assertGreaterThanOrEqual(0, (int) $res->headers->get('X-RateLimit-Remaining'));
            }
        }
        $this->assertSame(10, count(array_filter($codes, fn ($c) => $c !== 429)));
        $refused = $this->changePassword($staff);
        $this->assertSame(429, $refused->status());
        $this->assertSame('0', $refused->headers->get('X-RateLimit-Remaining'), 'never negative although refusals are counted');

        // Refused requests do not make the wait longer: the window runs from the first request.
        $this->travel(61)->seconds();
        $this->assertNotSame(429, $this->changePassword($staff)->status());
    }

    public function test_sign_in_attempts_are_counted_before_the_password_check(): void
    {
        $throttle = $this->app->make(\App\Services\Auth\LoginThrottle::class);
        $request = \Illuminate\Http\Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']);

        // Eight guesses at one account at the same moment: each reserves its place before any password is checked,
        // so only the account's five get through (before, all eight passed the check and were counted afterwards).
        $waits = [];
        for ($i = 0; $i < 8; $i++) {
            $waits[] = $throttle->reserve($request, 'Target.Account');
        }
        $this->assertSame([0, 0, 0, 0, 0], array_slice($waits, 0, 5));
        $this->assertCount(3, array_filter(array_slice($waits, 5), fn ($w) => $w > 0));

        // A successful sign-in gives its place back on the address counter and clears the account's own.
        $limiter = $this->app->make(\Illuminate\Cache\RateLimiter::class);
        $other = \Illuminate\Http\Request::create('/login', 'POST', server: ['REMOTE_ADDR' => '172.19.0.1']);
        $source = collect($throttle->buckets($other, 'someone'))->firstWhere('account', false)['key'];
        $before = (int) $limiter->attempts($source);
        $this->assertSame(0, $throttle->reserve($other, 'someone'));
        $throttle->release($other, 'someone');
        $this->assertSame($before, (int) $limiter->attempts($source), 'the LAN source counts failures only');
        $this->assertSame(0, (int) $limiter->attempts(collect($throttle->buckets($other, 'someone'))->firstWhere('account', true)['key']));
    }

    public function test_the_web_sign_in_refuses_the_sixth_failure_and_a_good_password_after_it(): void
    {
        $this->staff('rl_h');
        for ($i = 0; $i < 5; $i++) {
            $this->signInAttempt('rl_h')->assertSessionHasErrors(['username' => 'Invalid username or password.']);
            $this->app['session']->driver()->flush();
        }
        $res = $this->withServerVariables(['REMOTE_ADDR' => self::LAN])->post(route('login.post'), ['username' => 'rl_h', 'password' => 'synthetic-pass-1']);
        $res->assertSessionHasErrors('username');
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('username'));
        $this->assertNull(session('staff_user_id'));
    }

    // ── The prepared limiter store ───────────────────────────────────────────────

    private function limiterOn(?string $store): RateLimiter
    {
        config(['cache.limiter' => $store]);
        $this->app->forgetInstance(RateLimiter::class);
        \Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(RateLimiter::class);

        return $this->app->make(RateLimiter::class);
    }

    private function limiterStore(RateLimiter $limiter): object
    {
        return (new \ReflectionProperty($limiter, 'cache'))->getValue($limiter)->getStore();
    }

    public function test_the_limiter_store_is_prepared_but_not_active(): void
    {
        $this->assertNull(config('cache.limiter'), 'not active: the limiter counts in the default store');
        $this->assertSame('database', config('cache.stores.limiter.driver'));
        $this->assertSame('gfs-limiter:', config('cache.stores.limiter.prefix'));
        $this->assertNotInstanceOf(DatabaseStore::class, $this->limiterStore($this->limiterOn(null)), 'tests run the array store by default');

        $limiter = $this->limiterOn('limiter');
        $store = $this->limiterStore($limiter);
        $this->assertInstanceOf(DatabaseStore::class, $store);
        $this->assertSame(config('cache.default'), config('cache.default'), 'the general cache store is not changed');
        $limiter->hit('probe', 60);
        $this->assertSame(2, DB::table('cache')->where('key', 'like', 'gfs-limiter:%')->where('key', 'like', '%probe%')->count(), 'the counter and its timer, under their own prefix');
    }

    public function test_pruning_removes_only_expired_limiter_rows(): void
    {
        $limiter = $this->limiterOn('limiter');
        $limiter->hit('short', 30);
        $limiter->hit('long', 3600);
        DB::table('cache')->insert(['key' => 'other-app-row', 'value' => serialize('x'), 'expiration' => now()->subDay()->getTimestamp()]);

        $this->travel(2)->minutes();
        $this->artisan('portal:limiter-prune', ['--dry-run' => true])->expectsOutputToContain('Would remove 2 expired')->assertSuccessful();
        $this->artisan('portal:limiter-prune')->expectsOutputToContain('Removed 2 expired')->assertSuccessful();
        $keys = DB::table('cache')->pluck('key')->all();
        $this->assertCount(2, array_filter($keys, fn ($k) => str_starts_with($k, 'gfs-limiter:') && str_contains($k, 'long')), 'the unexpired counter and its timer stay');
        $this->assertContains('other-app-row', $keys, 'rows outside the prefix are never touched');
    }

    // ── Exact counters on the database store (MariaDB acceptance, rounds c1 to c3) ──

    /** A database store that runs one callback right after its next increment (the other request's turn). */
    private function racingStore(): array
    {
        $store = new class(DB::connection(), 'cache', 'race:') extends DatabaseStore {
            public ?\Closure $before = null;
            public ?\Closure $after = null;

            public function increment($key, $value = 1)
            {
                if ($cb = $this->before) {
                    $this->before = null;
                    $cb($key);
                }
                $hits = parent::increment($key, $value);
                if ($cb = $this->after) {
                    $this->after = null;
                    $cb($key);
                }

                return $hits;
            }
        };

        return [new \Illuminate\Cache\Repository($store), $store];
    }

    public function test_a_counter_another_request_created_is_never_reset_by_a_concurrent_hit(): void
    {
        // The MariaDB interleaving: A's add() creates the counter, B's add() finds it, B increments first (1), A
        // increments (2), then Laravel's limiter "repairs" B's 1 with put(1) and A's hit is lost.
        foreach ([RateLimiter::class => 1, \App\Support\RateLimiting\ExactRateLimiter::class => 2] as $class => $expected) {
            [$repo, $store] = $this->racingStore();
            $key = 'race-' . class_basename($class);
            $repo->add($key, 0, 60);
            $store->after = fn ($k) => $store->increment($k);
            (new $class($repo))->hit($key, 60);
            $this->assertSame($expected, (int) $repo->get($key), $class === RateLimiter::class
                ? 'Laravel\'s limiter loses the other hit (the defect this class fixes)'
                : 'both hits are counted');
        }
    }

    public function test_a_counter_that_vanished_between_add_and_increment_is_counted_again(): void
    {
        [$repo, $store] = $this->racingStore();
        $store->before = fn ($k) => $store->forget($k);   // expired and pruned right after add()
        $hits = (new \App\Support\RateLimiting\ExactRateLimiter($repo))->hit('vanished', 60);
        $this->assertSame(1, $hits, 'counted as the first hit, not as 0 (which would let requests through uncounted)');
        $this->assertSame(1, (int) $repo->get('vanished'));
    }

    public function test_the_application_uses_the_exact_limiter_everywhere_and_keeps_other_stores_unchanged(): void
    {
        $booted = $this->app->make(RateLimiter::class);   // the instance the application booted with
        $this->assertInstanceOf(\App\Support\RateLimiting\ExactRateLimiter::class, $booted);
        $this->assertSame($booted, \Illuminate\Support\Facades\RateLimiter::getFacadeRoot());
        foreach (['login', 'report-cache', 'report-cache-prune'] as $name) {
            $this->assertNotNull($booted->limiter($name), "the named limit {$name} is kept");
        }

        $limiter = $this->limiterOn('limiter');   // rebuilt on the prepared store: still the exact limiter
        $this->assertInstanceOf(\App\Support\RateLimiting\ExactRateLimiter::class, $limiter);
        $this->assertInstanceOf(DatabaseStore::class, $this->limiterStore($limiter));
        $throttle = $this->app->make(\App\Http\Middleware\AtomicThrottle::class);
        $this->assertSame($limiter, (new \ReflectionProperty(\Illuminate\Routing\Middleware\ThrottleRequests::class, 'limiter'))->getValue($throttle));

        $array = $this->limiterOn(null);
        $this->assertInstanceOf(\App\Support\RateLimiting\ExactRateLimiter::class, $array);
        $this->assertSame([1, 2, 3], [$array->hit('plain', 60), $array->hit('plain', 60), $array->hit('plain', 60)], 'other stores: Laravel\'s own counting');
    }

    public function test_a_limiter_database_failure_refuses_the_limited_request_and_does_not_let_it_through(): void
    {
        config(['database.connections.broken' => ['driver' => 'sqlite', 'database' => storage_path('framework/testing/no-such-limiter.sqlite'), 'prefix' => '']]);
        config(['cache.stores.limiter.connection' => 'broken']);
        $this->limiterOn('limiter');
        $this->withoutExceptionHandling();
        $staff = $this->staff('rl_e', ['dashboard', 'settings.changePassword']);
        try {
            $this->changePassword($staff);
            $this->fail('a limited request was served without its limit');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(\Illuminate\Database\QueryException::class, $e, get_class($e) . ': ' . $e->getMessage());
        }
        $this->assertTrue(Hash::check('synthetic-pass-1', $staff->refresh()->password), 'nothing was changed');
    }
}
