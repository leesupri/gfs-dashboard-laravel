<?php

namespace Tests\Feature;

use App\Http\Controllers\SessionStatusController;
use App\Models\SecurityPermission;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Auth\StaffSession;
use App\Services\Staff\StaffAdministration;
use App\Services\Staff\StaffChangeRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.3B Part B: a password change ends the account's other sessions; a reset ends all of them; a deactivated
 * account stays signed out after it is activated again (StaffSession). Each "browser" or "device" here is its own
 * session cookie from a real sign-in through the login form; tabs of one browser share its cookie. Synthetic accounts
 * in an in-memory database only. Real browsers: docs/portal-quality-audit/29-phase6e3b-security-acceptance.md.
 */
class PasswordSessionInvalidationTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const PASSWORD = 'synthetic-pass-1';

    private const NEW_PASSWORD = 'synthetic-pass-2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
    }

    private function account(string $username, array $routes = ['dashboard']): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . $username, 'username' => $username,
            'password' => Hash::make(self::PASSWORD), 'is_active' => true]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    /** A sign-in through the login form, as one browser; returns its session id (the cookie value). */
    private function signIn(StaffUser $user, string $password = self::PASSWORD): string
    {
        $this->freshProcess();
        $this->defaultCookies = [];
        $response = $this->post(route('login.post'), ['username' => $user->username, 'password' => $password]);
        $response->assertRedirect(route('welcome'));
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie);

        return $cookie->getValue();
    }

    /**
     * The test application keeps one session object across requests, and a session id with nothing stored would
     * inherit the previous request's data. A real request starts empty (a new PHP process), so each one here does.
     */
    private function freshProcess(): void
    {
        $this->app['session']->driver()->flush();
    }

    private function as(string $sessionId, callable $request): TestResponse
    {
        $this->freshProcess();
        $this->defaultCookies = [config('session.cookie') => $sessionId];
        try {
            return $request();
        } finally {
            $this->defaultCookies = [];
        }
    }

    private function page(string $sessionId, string $url): TestResponse
    {
        return $this->as($sessionId, fn () => $this->get($url));
    }

    private function signedIn(string $sessionId): bool
    {
        return $this->page($sessionId, route('welcome'))->status() === 200;
    }

    private function sessionStatus(string $sessionId): array
    {
        return $this->as($sessionId, fn () => $this->withCredentials()->getJson(route('session.status')))->json();
    }

    /** Change Password from the given browser; returns the response (its cookie is the session's new id). */
    private function changeOwn(string $sessionId, string $current, string $new = self::NEW_PASSWORD): TestResponse
    {
        return $this->as($sessionId, fn () => $this->post(route('settings.changePassword.update'),
            ['current_password' => $current, 'password' => $new, 'password_confirmation' => $new]));
    }

    private function newId(TestResponse $response): string
    {
        $cookie = $response->getCookie(config('session.cookie'));
        $this->assertNotNull($cookie, 'the response sets the session cookie');

        return $cookie->getValue();
    }

    private function adminUpdate(string $sessionId, StaffUser $target, array $overrides): TestResponse
    {
        return $this->as($sessionId, fn () => $this->put(route('settings.staff.update', $target), array_merge([
            'name' => $target->name, 'username' => $target->username, 'email' => $target->email, 'title' => $target->title,
            'is_active' => $target->is_active ? '1' : '0', 'restrict_today_report' => '0',
        ], $overrides)));
    }

    // ── Self-service change ──────────────────────────────────────────────────────

    public function test_a_self_service_change_keeps_the_initiating_browser_and_signs_out_every_other_session(): void
    {
        $cook = $this->account('cook');
        $other = $this->account('other');
        $laptop = $this->signIn($cook);          // browser 1 (two tabs share it)
        $tablet = $this->signIn($cook);          // a second device, same account
        $phone = $this->signIn($cook);           // a third browser
        $sameDesk = $this->signIn($other);       // another account on the same workstation
        $tagBefore = $this->sessionStatus($laptop)['session'];

        $response = $this->changeOwn($laptop, self::PASSWORD);
        $response->assertRedirect(route('settings.changePassword'))
            ->assertSessionHas('success', 'Password changed. Other devices signed in to this account have been signed out.');
        $laptopNow = $this->newId($response);

        $this->assertNotSame($laptop, $laptopNow, 'the initiating session continues under a new id');
        $this->assertTrue($this->signedIn($laptopNow), 'the initiating browser stays signed in');
        $this->assertSame(['signed_in' => true, 'session' => $tagBefore, 'allowed' => null], $this->sessionStatus($laptopNow),
            'same tag: the other tabs of this browser are not reloaded');
        $this->assertFalse($this->signedIn($laptop), 'the old session id is gone');

        foreach (['tablet' => $tablet, 'phone' => $phone] as $device => $id) {
            $this->assertFalse($this->sessionStatus($id)['signed_in'], "$device: the status check reports signed out");
            $this->page($id, route('welcome'))->assertRedirect(route('login'));
            $this->assertFalse($this->signedIn($id), "$device stays signed out");
        }
        $this->assertTrue($this->signedIn($sameDesk), 'another account on the same workstation is not affected');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $cook->fresh()->password));
        $this->signIn($cook->fresh(), self::NEW_PASSWORD);   // the new password signs in
    }

    public function test_previously_opened_pages_and_posts_from_a_signed_out_device_are_refused(): void
    {
        $cook = $this->account('cook', ['dashboard', 'kitchen.monitor.all', 'kitchen.investigation.view']);
        $laptop = $this->signIn($cook);
        $tablet = $this->signIn($cook);
        $this->page($tablet, route('kitchen.investigation'))->assertOk();   // the page the tablet has open

        $this->changeOwn($laptop, self::PASSWORD);

        // Back, Forward or a reload asks the server again (pages are no-store), and the session is refused.
        $this->page($tablet, route('kitchen.investigation'))->assertRedirect(route('login'));
        $feed = $this->page($tablet, route('kitchen.monitor.feed', ['station' => 'all']));
        $feed->assertRedirect(route('login'));
        $post = $this->changeOwn($tablet, self::NEW_PASSWORD, 'synthetic-pass-3');
        $post->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $cook->fresh()->password), 'the refused post changed nothing');
    }

    public function test_a_wrong_current_password_or_invalid_form_changes_nothing_and_signs_nobody_out(): void
    {
        $cook = $this->account('cook');
        $laptop = $this->signIn($cook);
        $tablet = $this->signIn($cook);
        $hash = $cook->password;

        $this->changeOwn($laptop, 'not-the-password')->assertSessionHasErrors(['current_password' => 'Current password is incorrect.']);
        $this->as($laptop, fn () => $this->post(route('settings.changePassword.update'),
            ['current_password' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'password_confirmation' => 'different-pass-9']))
            ->assertSessionHasErrors('password');

        $this->assertSame($hash, $cook->fresh()->password);
        $this->assertTrue($this->signedIn($laptop));
        $this->assertTrue($this->signedIn($tablet));
        $this->assertSame(0, StaffAuditLog::query()->where('action', 'like', 'staff.password%')->count(), 'nothing audited, as before');
    }

    public function test_a_failed_save_rolls_back_and_every_session_keeps_working(): void
    {
        $cook = $this->account('cook');
        $laptop = $this->signIn($cook);
        $tablet = $this->signIn($cook);
        $hash = $cook->password;

        // The audit row cannot be written: the transaction rolls back the new password with it.
        StaffAuditLog::creating(function () {
            throw new RuntimeException('synthetic audit failure');
        });
        $this->withoutExceptionHandling();
        try {
            $this->changeOwn($laptop, self::PASSWORD);
            $this->fail('the failure reaches the caller');
        } catch (RuntimeException $e) {
            $this->assertSame('synthetic audit failure', $e->getMessage());
        }
        StaffAuditLog::flushEventListeners();
        $this->withExceptionHandling();

        $this->assertSame($hash, $cook->fresh()->password, 'password unchanged');
        $this->assertTrue($this->signedIn($laptop), 'the initiating session was not refreshed and still matches');
        $this->assertTrue($this->signedIn($tablet), 'no other session was signed out');
    }

    public function test_of_two_simultaneous_changes_only_the_first_succeeds(): void
    {
        $cook = $this->account('cook');
        $service = app(StaffAdministration::class);
        $laptopCredential = StaffSession::fingerprint($cook);
        $tabletCredential = StaffSession::fingerprint($cook);   // both sessions hold the same fingerprint

        // The laptop's change commits first; the tablet's request had already passed StaffAuth and now takes the lock.
        $service->changeOwnPassword($cook, self::PASSWORD, self::NEW_PASSWORD, $laptopCredential);
        try {
            $service->changeOwnPassword($cook, self::PASSWORD, 'synthetic-pass-3', $tabletCredential);
            $this->fail('the second change must be refused');
        } catch (StaffChangeRefused $e) {
            $this->assertSame(StaffChangeRefused::STALE_SESSION, $e->reason);
        }
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $cook->fresh()->password), 'the first change stands');
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'staff.password_changed')->count());

        // Even knowing the new password, a stale session cannot change it again.
        try {
            $service->changeOwnPassword($cook, self::NEW_PASSWORD, 'synthetic-pass-3', $tabletCredential);
            $this->fail('a stale session is refused whatever password it gives');
        } catch (StaffChangeRefused $e) {
            $this->assertSame(StaffChangeRefused::STALE_SESSION, $e->reason);
        }
    }

    public function test_a_change_that_races_its_own_session_check_signs_that_session_out(): void
    {
        $cook = $this->account('cook');
        $tablet = $this->signIn($cook);

        // The password changes between the tablet's StaffAuth check and its row lock: simulated by changing the
        // stored hash as the change-password request starts its transaction.
        DB::listen(function ($q) use ($cook) {
            static $done = false;
            if (! $done && str_contains($q->sql, 'staff_users') && str_contains(strtolower($q->sql), 'select') && request()->routeIs('settings.changePassword.update')) {
                $done = true;
                DB::table('staff_users')->where('id', $cook->id)->update(['password' => Hash::make('changed-elsewhere-1')]);
            }
        });
        $response = $this->changeOwn($tablet, self::PASSWORD);
        $response->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('changed-elsewhere-1', $cook->fresh()->password), 'the other change stands');
    }

    // ── Administrator reset ──────────────────────────────────────────────────────

    public function test_an_administrator_reset_signs_out_every_session_of_the_account_and_none_of_the_administrator(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $cook = $this->account('cook');
        $console = $this->signIn($admin);
        $adminPhone = $this->signIn($admin);
        $cookTill = $this->signIn($cook);
        $cookTablet = $this->signIn($cook);

        $this->adminUpdate($console, $cook, ['password' => 'reset-pass-7', 'password_confirmation' => 'reset-pass-7'])
            ->assertRedirect(route('settings.staff'))
            ->assertSessionHas('success', 'Staff updated. The password was reset and this account has been signed out on every device.');

        $this->assertFalse($this->signedIn($cookTill));
        $this->assertFalse($this->signedIn($cookTablet));
        $this->assertTrue($this->signedIn($console), 'the administrator is not signed out');
        $this->assertTrue($this->signedIn($adminPhone), "the administrator's other device is not affected");

        $this->defaultCookies = [];
        $this->post(route('login.post'), ['username' => 'cook', 'password' => self::PASSWORD])->assertSessionHasErrors('username');
        $this->signIn($cook->fresh(), 'reset-pass-7');   // signs in again with the new password
    }

    public function test_an_administrator_resetting_their_own_password_keeps_this_session_only(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $console = $this->signIn($admin);
        $adminPhone = $this->signIn($admin);

        $response = $this->adminUpdate($console, $admin, ['password' => 'reset-pass-7', 'password_confirmation' => 'reset-pass-7']);
        $response->assertSessionHas('success', 'Staff updated. Your password was reset and your other devices have been signed out.');

        $this->assertTrue($this->signedIn($this->newId($response)));
        $this->assertFalse($this->signedIn($adminPhone));
    }

    public function test_editing_an_account_without_a_password_keeps_its_sessions(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $cook = $this->account('cook');
        $console = $this->signIn($admin);
        $cookTill = $this->signIn($cook);

        $this->adminUpdate($console, $cook, ['title' => 'Head Cook', 'password' => ''])->assertSessionHas('success', 'Staff updated successfully.');
        $this->assertTrue($this->signedIn($cookTill), 'a title change is not a reason to sign out');
    }

    // ── Deactivation, reactivation, deletion ─────────────────────────────────────

    public function test_a_deactivated_account_is_refused_on_every_kind_of_request(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $cook = $this->account('cook', ['dashboard', 'kitchen.monitor.all']);
        $console = $this->signIn($admin);
        $till = $this->signIn($cook);
        $wall = $this->signIn($cook);

        $this->adminUpdate($console, $cook, ['is_active' => '0', 'password' => ''])->assertSessionHas('success');

        $this->assertFalse($this->sessionStatus($till)['signed_in']);
        $this->page($till, route('welcome'))->assertRedirect(route('login'));
        $this->page($wall, route('kitchen.monitor.feed', ['station' => 'all']))->assertRedirect(route('login'));
        $this->changeOwn($wall, self::PASSWORD)->assertRedirect(route('login'));
        $this->assertTrue(Hash::check(self::PASSWORD, $cook->fresh()->password));
    }

    public function test_a_session_idle_through_a_deactivation_stays_signed_out_after_reactivation(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $cook = $this->account('cook');
        $console = $this->signIn($admin);
        $idle = $this->signIn($cook);           // makes no request while the account is inactive
        $this->travel(5)->seconds();

        $this->adminUpdate($console, $cook, ['is_active' => '0', 'password' => '']);
        $this->travel(5)->seconds();
        $this->adminUpdate($console, $cook->fresh(), ['is_active' => '1', 'password' => '']);

        $this->assertTrue($cook->fresh()->is_active);
        $this->assertFalse($this->sessionStatus($idle)['signed_in'], 'the status check agrees');
        $this->page($idle, route('welcome'))->assertRedirect(route('login'));
        $this->travel(5)->seconds();
        $this->assertTrue($this->signedIn($this->signIn($cook->fresh())), 'a fresh sign-in works');
    }

    public function test_a_deactivation_in_the_same_second_as_the_sign_in_still_counts(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $cook = $this->account('cook');
        $this->freezeSecond();   // every step below happens within one clock second
        $console = $this->signIn($admin);
        $idle = $this->signIn($cook);
        $this->adminUpdate($console, $cook, ['is_active' => '0', 'password' => '']);
        $this->adminUpdate($console, $cook->fresh(), ['is_active' => '1', 'password' => '']);

        $this->assertFalse($this->signedIn($idle), 'fails closed within the second');
    }

    public function test_a_deleted_account_and_a_new_account_with_the_same_id_are_both_refused(): void
    {
        $admin = $this->account('admin', ['settings.staff', 'settings.security', 'dashboard']);
        $cook = $this->account('cook');
        $console = $this->signIn($admin);
        $till = $this->signIn($cook);
        $id = $cook->id;

        $this->as($console, fn () => $this->delete(route('settings.staff.destroy', $cook)))->assertSessionHas('success');
        $this->assertFalse($this->signedIn($till));

        // A database that reuses ids: a new account under the same id is not the session's account.
        $reused = new StaffUser(['name' => 'Synthetic newcomer', 'username' => 'newcomer', 'password' => Hash::make(self::PASSWORD), 'is_active' => true]);
        $reused->id = $id;
        $reused->save();
        $this->assertFalse($this->signedIn($till), 'the old session does not open the new account');
    }

    // ── Session integrity ────────────────────────────────────────────────────────

    public function test_a_session_without_a_valid_fingerprint_is_refused(): void
    {
        $cook = $this->account('cook');
        $other = $this->account('other');
        $since = now()->getTimestamp();

        // From before this release (no fingerprint), forged, another account's, or without a sign-in time.
        $sessions = [
            'no fingerprint'  => [StaffSession::USER => $cook->id, StaffSession::CREDENTIAL => null],
            'forged'          => [StaffSession::USER => $cook->id, StaffSession::CREDENTIAL => str_repeat('a', 64), StaffSession::SIGNED_IN_AT => $since],
            "other's"         => [StaffSession::USER => $cook->id, StaffSession::CREDENTIAL => StaffSession::fingerprint($other), StaffSession::SIGNED_IN_AT => $since],
            'no sign-in time' => [StaffSession::USER => $cook->id, StaffSession::CREDENTIAL => StaffSession::fingerprint($cook), StaffSession::SIGNED_IN_AT => null],
        ];
        foreach ($sessions as $what => $data) {
            $this->flushSession();
            $this->withSession($data)->get(route('welcome'))->assertRedirect(route('login'));
            $this->assertNull(session(StaffSession::USER), "$what: the session is cleared");
        }
        $this->flushSession();
        $this->withSession([StaffSession::USER => $cook->id])->get(route('welcome'))->assertOk();   // a real sign-in's session
    }

    public function test_there_is_no_remember_me_cookie_and_none_is_honoured(): void
    {
        $cook = $this->account('cook');
        $this->defaultCookies = [];
        $response = $this->post(route('login.post'), ['username' => 'cook', 'password' => self::PASSWORD, 'remember' => 'on']);
        $names = array_map(fn ($c) => $c->getName(), $response->headers->getCookies());
        $this->assertSame([], array_values(array_filter($names, fn ($n) => str_starts_with($n, 'remember'))), 'no remember-me cookie is set');
        $this->freshProcess();
        $this->assertStringNotContainsString('remember', $this->get(route('login'))->getContent(), 'the sign-in form offers none');

        // A remember-style cookie alone opens nothing.
        $this->freshProcess();
        $this->defaultCookies = ['remember_web_59ba36addc2b2f9401580f014c7f58ea4e30989d' => $cook->id . '|token|' . $cook->password];
        $this->get(route('welcome'))->assertRedirect(route('login'));
        $this->defaultCookies = [];
    }

    public function test_an_unchanged_account_costs_no_audit_lookup_per_request(): void
    {
        $cook = $this->account('cook');
        $this->travel(2)->seconds();   // an account created in the sign-in's own second is looked up (fails closed)
        $till = $this->signIn($cook);

        $lookups = 0;
        DB::listen(function ($q) use (&$lookups) {
            if (str_contains($q->sql, 'staff_audit_logs')) {
                $lookups++;
            }
        });
        $this->assertTrue($this->signedIn($till));
        $this->assertSame(0, $lookups, 'updated_at older than the sign-in: no lookup');

        $cook->forceFill(['title' => 'Cook'])->save();   // any change after the sign-in
        $this->assertTrue($this->signedIn($till));
        $this->assertSame(1, $lookups, 'one indexed lookup when the account changed since the sign-in');
    }

    public function test_the_session_status_tag_is_a_new_value_at_each_sign_in(): void
    {
        $cook = $this->account('cook');
        $a = $this->sessionStatus($this->signIn($cook))['session'];
        $b = $this->sessionStatus($this->signIn($cook))['session'];
        $this->assertIsString($a);
        $this->assertNotSame($a, $b);
        $this->assertSame(40, strlen($a));
        $this->assertSame(SessionStatusController::TAG, 'staff_session_tag');
    }
}
