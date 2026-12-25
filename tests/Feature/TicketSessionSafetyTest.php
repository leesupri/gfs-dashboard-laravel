<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Models\Ticket;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3 K-2: at a shared computer, a public ticket is shown only to the session that submitted it or looked it
 * up with the matching email, for tickets.view_minutes; a sign-in, a sign-out, an account change or a deactivated
 * account starts an empty session; the ticket pages are never stored by the browser. Synthetic accounts only.
 */
class TicketSessionSafetyTest extends TestCase
{
    use IsolatedReportDatabases;

    private const VISITOR = '203.0.113.10';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        Queue::fake();
        config(['tickets.view_minutes' => 15, 'mail.support_notify_email' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $username, array $routes = []): StaffUser
    {
        $user = StaffUser::query()->create(['name' => 'Synthetic ' . $username, 'username' => $username, 'password' => Hash::make('right-pass-1'), 'is_active' => true]);
        foreach ($routes as $route) {
            SecurityPermission::query()->create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user;
    }

    private function submitTicket(string $email = 'visitor@example.test'): string
    {
        $r = $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->post(route('tickets.store'), [
            'submitter_name' => 'Visitor', 'submitter_email' => $email, 'subject' => 'Printer offline',
            'category' => array_key_first(Ticket::CATEGORY_LABELS), 'priority' => array_key_first(Ticket::PRIORITY_LABELS),
            'description' => 'Synthetic ticket body',
        ]);
        $r->assertRedirect();

        return (string) Ticket::query()->latest('id')->value('ticket_number');
    }

    private function statusPage(string $number): TestResponse
    {
        return $this->get(route('tickets.status', ['number' => $number]));
    }

    private function assertShown(string $number): void
    {
        $this->statusPage($number)->assertOk()->assertSee('Printer offline')->assertSee('Forget this ticket on this computer');
    }

    private function assertHidden(string $number): void
    {
        $this->statusPage($number)->assertOk()->assertDontSee('Printer offline')->assertSee('enter the email address used for the ticket', false);
    }

    private function signIn(string $username): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->post(route('login.post'), ['username' => $username, 'password' => 'right-pass-1']);
    }

    // ── Short-lived ticket permission ────────────────────────────────────────────

    public function test_the_submitter_sees_the_ticket_only_for_the_configured_minutes(): void
    {
        $number = $this->submitTicket();
        $this->assertShown($number);

        $this->travel(14)->minutes();
        $this->assertShown($number);

        $this->travel(2)->minutes();
        $this->assertHidden($number);
    }

    public function test_a_lookup_with_the_matching_email_grants_the_same_short_permission(): void
    {
        $number = $this->submitTicket();
        $this->travel(20)->minutes();
        $this->assertHidden($number);

        $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])
            ->post(route('tickets.statusCheck'), ['ticket_number' => $number, 'email' => 'visitor@example.test'])->assertRedirect();
        $this->assertShown($number);
        $this->travel(16)->minutes();
        $this->assertHidden($number);
    }

    public function test_forget_removes_the_ticket_and_back_does_not_bring_it_back(): void
    {
        $number = $this->submitTicket();
        $other = $this->submitTicket('second@example.test');

        $r = $this->post(route('tickets.forget'), ['number' => $number]);
        $r->assertRedirect(route('tickets.status'))->assertSessionHas('success');
        $this->assertStringNotContainsString('@', (string) $r->headers->get('Location'));

        $this->assertHidden($number);
        $this->assertShown($other);
    }

    public function test_entries_from_before_this_change_are_dropped(): void
    {
        $number = $this->submitTicket();
        $this->withSession(['tickets.viewable' => [$number]]);   // format used before Phase 6E.3

        $this->assertHidden($number);
    }

    public function test_forget_needs_the_csrf_token(): void
    {
        $this->app->bind(ValidateCsrfToken::class, fn ($app) => new class($app, $app['encrypter']) extends ValidateCsrfToken {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->withSession(['_token' => 'token-123'])->post(route('tickets.forget'), ['number' => 'TKT-202612-0001'])->assertStatus(419);
        $this->withSession(['_token' => 'token-123'])->post(route('tickets.forget'), ['_token' => 'token-123', 'number' => 'TKT-202612-0001'])->assertRedirect();
    }

    // ── Authentication boundaries ────────────────────────────────────────────────

    public function test_signing_in_starts_an_empty_session_with_a_new_id_and_token(): void
    {
        $this->staff('anna');
        $number = $this->submitTicket();
        $this->withSession(['kitchen.analytics.query' => 'station=1', '_token' => 'before-token']);
        $before = session()->getId();

        $this->signIn('anna')->assertRedirect(route('welcome'));

        $this->assertNotSame($before, session()->getId(), 'new session id (fixation)');
        $this->assertNotSame('before-token', session()->token(), 'new CSRF token');
        $this->assertNull(session('tickets.viewable'), 'public ticket permission cleared');
        $this->assertNull(session('kitchen.analytics.query'));
        $this->assertSame(StaffUser::query()->where('username', 'anna')->value('id'), session('staff_user_id'));
        $this->assertHidden($number);
    }

    public function test_changing_account_without_signing_out_carries_nothing_over(): void
    {
        $this->staff('anna');
        $ben = $this->staff('ben');
        $this->signIn('anna');
        session()->put('kitchen.analytics.query', 'anna-filters');
        $number = $this->submitTicket();
        $this->assertShown($number);

        $this->signIn('ben')->assertRedirect(route('welcome'));

        $this->assertSame($ben->id, session('staff_user_id'));
        $this->assertNull(session('kitchen.analytics.query'), "the previous account's filters are gone");
        $this->assertHidden($number);
    }

    public function test_signing_out_clears_the_session_and_ticket_permissions(): void
    {
        $this->staff('anna');
        $this->signIn('anna');
        $number = $this->submitTicket();
        $id = session()->getId();

        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->assertNotSame($id, session()->getId());
        $this->assertNull(session('staff_user_id'));
        $this->assertNull(session('tickets.viewable'));
        $this->assertHidden($number);
    }

    public function test_a_deactivated_account_loses_the_whole_session_on_its_next_request(): void
    {
        $anna = $this->staff('anna');
        $this->signIn('anna');
        $number = $this->submitTicket();
        $anna->forceFill(['is_active' => false])->save();

        $this->get(route('welcome'))->assertRedirect(route('login'));

        $this->assertNull(session('staff_user_id'));
        $this->assertNull(session('tickets.viewable'));
        $this->assertHidden($number);
    }

    public function test_an_expired_session_shows_no_ticket(): void
    {
        $number = $this->submitTicket();
        $this->flushSession();   // what the browser presents after the session lifetime: no stored session

        $this->assertHidden($number);
    }

    public function test_the_login_page_and_remember_me(): void
    {
        $html = $this->get(route('login'))->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('remember', $html, 'no remember-me option: a session ends with the browser or its lifetime');
    }

    // ── Browser caching ──────────────────────────────────────────────────────────

    public function test_ticket_pages_are_never_stored_by_the_browser(): void
    {
        $number = $this->submitTicket();
        foreach ([$this->get(route('tickets.create')), $this->statusPage($number), $this->get(route('tickets.status'))] as $r) {
            $this->assertNoStore($r);
        }
        $this->assertNoStore($this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])
            ->post(route('tickets.statusCheck'), ['ticket_number' => $number, 'email' => 'visitor@example.test']));
    }

    public function test_staff_helpdesk_pages_are_never_stored_and_still_need_their_permission(): void
    {
        $number = $this->submitTicket();
        $ticket = Ticket::query()->where('ticket_number', $number)->firstOrFail();
        $agent = $this->staff('agent', ['support.tickets.index', 'support.tickets.show']);
        $none = $this->staff('none');

        $this->assertNoStore($this->withSession(['staff_user_id' => $agent->id])->get(route('support.tickets.index'))->assertOk());
        $this->assertNoStore($this->withSession(['staff_user_id' => $agent->id])->get(route('support.tickets.show', $ticket))->assertOk());
        $this->withSession(['staff_user_id' => $none->id])->get(route('support.tickets.show', $ticket))->assertForbidden();
        $this->flushSession();
        $this->get(route('support.tickets.show', $ticket))->assertRedirect(route('login'));
    }

    public function test_no_email_address_appears_in_any_redirect(): void
    {
        $number = $this->submitTicket();
        $responses = [
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->post(route('tickets.statusCheck'), ['ticket_number' => $number, 'email' => 'visitor@example.test']),
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->post(route('tickets.statusCheck'), ['ticket_number' => $number, 'email' => 'wrong@example.test']),
            $this->post(route('tickets.forget'), ['number' => $number]),
        ];
        foreach ($responses as $r) {
            $this->assertStringNotContainsString('@', urldecode((string) $r->headers->get('Location')));
        }
    }

    private function assertNoStore(TestResponse $r): void
    {
        $cc = (string) $r->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cc);
        $this->assertStringContainsString('private', $cc);
    }
}
