<?php

namespace Tests\Feature;

use App\Http\Controllers\SessionStatusController;
use App\Http\Middleware\PreventSensitiveCaching;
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
 * Phase 6E.3A Part A: a shared workstation. Signed-in pages are never stored by the browser (Cache-Control: no-store
 * on every staff.auth response, so Back after sign-out asks the server again), and a page kept open in a tab or in the
 * back-forward cache is checked against the read-only session status endpoint, which never extends the session and
 * writes no page-visit row. Browser behaviour itself (bfcache, two tabs) is checked in a real browser:
 * docs/portal-quality-audit/25-shared-workstation-acceptance.md. Synthetic accounts in an in-memory database only.
 */
class SharedWorkstationPrivacyTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const PASSWORD = 'synthetic-pass-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
    }

    private function account(string $username, array $routes = []): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . $username, 'username' => $username,
            'password' => Hash::make(self::PASSWORD), 'is_active' => true]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    /** Signs in through the login form like a browser; returns the session cookie's value (the session id). */
    private function signIn(StaffUser $user, ?string $existingSession = null): string
    {
        $this->app['session']->driver()->flush();   // Phase 6E.3B: each request starts empty, like a new PHP process
        $this->defaultCookies = $existingSession ? [config('session.cookie') => $existingSession] : [];
        $response = $this->post(route('login.post'), ['username' => $user->username, 'password' => self::PASSWORD]);
        $response->assertRedirect(route('welcome'));
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);
        $this->defaultCookies = [];

        return $cookie->getValue();
    }

    private function sessionStatus(?string $sessionId, string $route = ''): TestResponse
    {
        $this->app['session']->driver()->flush();   // Phase 6E.3B: each request starts empty, like a new PHP process
        $this->defaultCookies = $sessionId ? [config('session.cookie') => $sessionId] : [];
        $response = $this->withCredentials()->getJson(route('session.status', ['route' => $route]));   // JSON requests send cookies only with credentials
        $this->defaultCookies = [];

        return $response;
    }

    private function page(string $sessionId, string $url): TestResponse
    {
        $this->app['session']->driver()->flush();   // Phase 6E.3B: each request starts empty, like a new PHP process
        $this->defaultCookies = [config('session.cookie') => $sessionId];
        $response = $this->get($url);
        $this->defaultCookies = [];

        return $response;
    }

    private function assertNotStored(TestResponse $response, string $what): void
    {
        $cc = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cc, "$what must not be stored by the browser");
        $this->assertStringContainsString('private', $cc, "$what is private");
        $this->assertSame('no-cache', $response->headers->get('Pragma'), $what);
    }

    // ── Browser storage ──────────────────────────────────────────────────────────

    public function test_signed_in_pages_403s_and_kitchen_feeds_are_never_stored(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'settings.pageLog',
            'kitchen.monitor.all', 'kitchen.investigation.view', 'kitchen.exceptions.view']);
        $plain = $this->account('plain');
        $a = $this->signIn($admin);

        // Pages read from the application database only (Stock Counts also reads Quinos warehouses: covered by the
        // structural test below and by StaffAuth applying the header to every response).
        foreach (['welcome', 'settings.staff', 'settings.security', 'settings.auditHistory', 'settings.pageLog',
            'settings.changePassword', 'kitchen.monitor', 'kitchen.investigation', 'kitchen.overview'] as $name) {
            $response = $this->page($a, route($name));
            $this->assertContains($response->status(), [200], $name);
            $this->assertNotStored($response, $name);
        }
        $feed = $this->page($a, route('kitchen.monitor.feed', ['station' => 'all']));
        $this->assertContains($feed->status(), [200, 503], 'the feed answers (503 until work items exist is fine)');
        $this->assertNotStored($feed, 'kitchen.monitor.feed');

        $p = $this->signIn($plain);
        $refused = $this->page($p, route('settings.security'));
        $refused->assertForbidden();
        $this->assertNotStored($refused, 'a 403 for a signed-in account');
    }

    public function test_downloads_and_streamed_exports_from_staff_pages_are_not_stored_either(): void
    {
        $admin = $this->account('admin');
        Route::middleware(['web', 'staff.auth'])->get('/_6e3a/download', fn () => response()->streamDownload(fn () => print ("a,b\n"), 'x.csv', ['Cache-Control' => 'max-age=3600']));
        Route::middleware(['web', 'staff.auth'])->get('/_6e3a/json', fn () => response()->json(['ok' => true]));

        $a = $this->signIn($admin);
        $this->assertNotStored($this->page($a, '/_6e3a/download'), 'a streamed export');
        $this->assertNotStored($this->page($a, '/_6e3a/json'), 'a JSON feed');
    }

    public function test_every_sensitive_route_requires_a_signed_in_staff_account(): void
    {
        $open = [];
        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! preg_match('/^(settings|reports|sales|kitchen|stock|dashboard|itemSales|summarySales|noSales|print|tickets\.manage|helpdesk)/', $name)) {
                continue;
            }
            if (! in_array('staff.auth', $route->gatherMiddleware(), true)) {
                $open[] = $name;
            }
        }
        $this->assertSame([], $open, 'these routes would be stored by the browser and open without signing in');
    }

    public function test_public_pages_keep_their_normal_caching(): void
    {
        $login = $this->get(route('login'));
        $login->assertOk();
        $this->assertStringNotContainsString('no-store', (string) $login->headers->get('Cache-Control'), 'the sign-in page is unchanged');
        $this->assertFileDoesNotExist(public_path('build/.no-store'), 'static assets are served by the web server, untouched by this phase');
    }

    public function test_sign_in_sets_no_remember_me_cookie(): void
    {
        $user = $this->account('cook');
        $response = $this->post(route('login.post'), ['username' => $user->username, 'password' => self::PASSWORD, 'remember' => '1']);
        $names = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());
        sort($names);
        $this->assertSame(array_values(array_unique(['XSRF-TOKEN', config('session.cookie')])), array_values(array_intersect(['XSRF-TOKEN', config('session.cookie')], $names)));
        $this->assertSame([], array_values(array_diff($names, ['XSRF-TOKEN', config('session.cookie')])), 'no remember-me or other long-lived cookie');
        $this->assertStringNotContainsString('name="remember"', $this->get(route('login'))->getContent());
    }

    // ── Session status (read-only) ───────────────────────────────────────────────

    public function test_status_answers_for_a_signed_in_account_and_reveals_nothing_else(): void
    {
        $cook = $this->account('cook', ['stock.counts.index']);
        $id = $this->signIn($cook);

        $r = $this->sessionStatus($id, 'stock.counts.index')->assertOk();
        $this->assertSame(['signed_in', 'session', 'allowed'], array_keys($r->json()));
        $this->assertTrue($r->json('signed_in'));
        $this->assertTrue($r->json('allowed'));
        $this->assertIsString($r->json('session'));
        $this->assertSame(40, strlen($r->json('session')));
        $this->assertNotSame($id, $r->json('session'), 'the tag is not the session id');
        $this->assertStringNotContainsString('cook', $r->getContent());
        $this->assertNotStored($r, 'the status answer');
        $this->assertSame([], $r->headers->getCookies(), 'asking sets no cookie and starts no session');
    }

    public function test_status_without_a_session_or_with_an_invalid_one_is_signed_out(): void
    {
        $this->assertSame(['signed_in' => false, 'session' => null, 'allowed' => false], $this->sessionStatus(null)->json());
        $this->assertSame(['signed_in' => false, 'session' => null, 'allowed' => false], $this->sessionStatus('not-a-session-id')->json());
        $this->assertSame(['signed_in' => false, 'session' => null, 'allowed' => false], $this->sessionStatus(str_repeat('a', 40))->json());
    }

    public function test_status_after_sign_out_is_signed_out(): void
    {
        $cook = $this->account('cook');
        $id = $this->signIn($cook);
        $this->assertTrue($this->sessionStatus($id)->json('signed_in'));

        $this->defaultCookies = [config('session.cookie') => $id];
        $this->post(route('logout'))->assertRedirect();
        $this->defaultCookies = [];

        $this->assertFalse($this->sessionStatus($id)->json('signed_in'), 'the old session id no longer opens anything');
    }

    public function test_asking_never_extends_the_session_and_writes_no_page_visit(): void
    {
        $cook = $this->account('cook');
        $id = $this->signIn($cook);
        $logs = UserPageLog::query()->count();

        $this->travel(100)->minutes();
        $this->assertTrue($this->sessionStatus($id)->json('signed_in'), 'still inside the 120-minute lifetime');
        $this->travel(30)->minutes();
        $this->assertFalse($this->sessionStatus($id)->json('signed_in'), 'expired at 130 minutes: the check at 100 did not extend it');
        $this->assertSame($logs, UserPageLog::query()->count(), 'the check writes no page-visit row');
    }

    public function test_a_page_visit_does_extend_the_session_as_before(): void
    {
        $cook = $this->account('cook');
        $id = $this->signIn($cook);

        $this->travel(100)->minutes();
        $this->page($id, route('welcome'))->assertOk();
        $this->travel(30)->minutes();
        $this->assertTrue($this->sessionStatus($id)->json('signed_in'), 'real use keeps the session alive');
    }

    public function test_an_account_switch_changes_the_tag_so_open_tabs_reload(): void
    {
        $a = $this->account('alpha');
        $b = $this->account('bravo');
        $idA = $this->signIn($a);
        $tagA = $this->sessionStatus($idA)->json('session');

        $idB = $this->signIn($b, $idA);   // the next person signs in on the same browser without signing out

        $this->assertNotSame($idA, $idB);
        $this->assertFalse($this->sessionStatus($idA)->json('signed_in'), 'the first session is gone');
        $tagB = $this->sessionStatus($idB)->json('session');
        $this->assertIsString($tagB);
        $this->assertNotSame($tagA, $tagB, "alpha's open tabs see a different tag and reload");
    }

    public function test_two_tabs_of_the_same_sign_in_keep_one_tag(): void
    {
        $cook = $this->account('cook', ['settings.security']);
        $id = $this->signIn($cook);
        $tag = $this->sessionStatus($id)->json('session');

        $this->page($id, route('welcome'))->assertOk();
        $this->page($id, route('settings.auditHistory'))->assertOk();

        $this->assertSame($tag, $this->sessionStatus($id)->json('session'), 'using the portal in another tab does not reload this one');
    }

    public function test_a_deactivated_account_is_signed_out_at_the_next_check(): void
    {
        $cook = $this->account('cook');
        $id = $this->signIn($cook);
        $cook->forceFill(['is_active' => false])->save();

        $this->assertSame(['signed_in' => false, 'session' => null, 'allowed' => false], $this->sessionStatus($id)->json());
    }

    public function test_a_revoked_permission_makes_the_open_page_not_allowed(): void
    {
        $cook = $this->account('cook', ['stock.counts.index', 'settings.security']);
        $id = $this->signIn($cook);
        $this->assertTrue($this->sessionStatus($id, 'stock.counts.index')->json('allowed'));
        $this->assertTrue($this->sessionStatus($id, 'settings.auditHistory')->json('allowed'), 'mapped permission: settings.security');

        SecurityPermission::query()->where('staff_user_id', $cook->id)->delete();

        $this->assertTrue($this->sessionStatus($id, 'stock.counts.index')->json('signed_in'));
        $this->assertFalse($this->sessionStatus($id, 'stock.counts.index')->json('allowed'));
        $this->assertFalse($this->sessionStatus($id, 'settings.auditHistory')->json('allowed'));
        $this->assertTrue($this->sessionStatus($id, 'welcome')->json('allowed'), 'a page with no permission of its own stays allowed');
    }

    public function test_kitchen_pages_use_their_own_any_of_permissions(): void
    {
        $chef = $this->account('chef', ['kitchen.monitor.station']);
        $id = $this->signIn($chef);
        $this->assertTrue($this->sessionStatus($id, 'kitchen.monitor')->json('allowed'), 'station OR all');
        $this->assertFalse($this->sessionStatus($id, 'kitchen.investigation')->json('allowed'));

        SecurityPermission::query()->where('staff_user_id', $chef->id)->delete();
        $this->assertFalse($this->sessionStatus($id, 'kitchen.monitor')->json('allowed'));
    }

    public function test_an_unknown_or_missing_route_name_gives_no_answer_about_access(): void
    {
        $cook = $this->account('cook');
        $id = $this->signIn($cook);

        $this->assertNull($this->sessionStatus($id, 'no.such.route')->json('allowed'));
        $this->assertNull($this->sessionStatus($id)->json('allowed'));
        $this->assertTrue($this->sessionStatus($id, 'no.such.route')->json('signed_in'));
    }

    public function test_a_session_from_before_this_change_gets_a_tag_on_its_next_page(): void
    {
        $cook = $this->account('cook');
        $id = $this->signIn($cook);
        // As if signed in before Phase 6E.3A: remove the tag from the stored session.
        $handler = app('session')->driver()->getHandler();
        $data = unserialize($handler->read($id));
        unset($data[SessionStatusController::TAG]);
        $handler->write($id, serialize($data));
        $this->assertNull($this->sessionStatus($id)->json('session'));

        $this->page($id, route('welcome'))->assertOk();

        $this->assertIsString($this->sessionStatus($id)->json('session'));
    }

    // ── The guard on the page ────────────────────────────────────────────────────

    public function test_every_signed_in_layout_carries_the_guard(): void
    {
        $cook = $this->account('cook', ['settings.security']);
        $id = $this->signIn($cook);
        $html = $this->page($id, route('settings.auditHistory'))->getContent();
        $tag = $this->sessionStatus($id)->json('session');

        $this->assertStringContainsString("'gfs:session'", $html);
        $this->assertStringContainsString(json_encode(route('session.status')), $html);
        $this->assertStringContainsString(json_encode($tag), $html, 'the page knows its own sign-in tag');
        $this->assertStringContainsString('"settings.auditHistory"', $html, 'and its route name');
        $this->assertStringContainsString('location.replace(location.href)', $html, 'a reload with GET, never a form resubmission');
        $this->assertStringNotContainsString('.submit()', $html);
        $this->assertStringNotContainsString($id, $html, 'the session id never appears in the page');

        $this->assertStringContainsString("@include('partials.session-guard')", file_get_contents(resource_path('views/layouts/thermal.blade.php')));
        $this->assertStringContainsString("@include('partials.session-guard')", file_get_contents(resource_path('views/layouts/app.blade.php')));    }

    public function test_the_sign_in_page_tells_other_tabs_that_this_browser_signed_out(): void
    {
        $login = $this->get(route('login'))->assertOk()->getContent();
        $this->assertStringContainsString("localStorage.setItem('gfs:session', 'signed-out')", $login);
        $this->assertStringContainsString("new BroadcastChannel('gfs-session').postMessage('signed-out')", $login);
    }

    public function test_the_no_store_helper_leaves_other_headers_alone(): void
    {
        $response = PreventSensitiveCaching::apply(response('x', 200, ['Content-Type' => 'text/plain', 'X-Test' => '1']));
        $this->assertSame('1', $response->headers->get('X-Test'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }
}
