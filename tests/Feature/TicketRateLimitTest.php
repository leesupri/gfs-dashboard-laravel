<?php

namespace Tests\Feature;

use App\Http\Controllers\TicketController;
use App\Mail\TicketCreatedMail;
use App\Models\Ticket;
use Illuminate\Cache\ArrayStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.1 RM-03 (audit SEC-01, SEC-05): the public ticket form and status lookup are rate-limited per visitor
 * address, per normalised email and per ticket number; a refusal (429, Retry-After) creates no ticket and sends no
 * mail; the status lookup needs the ticket number and the matching email. Fake mail and queue only.
 */
class TicketRateLimitTest extends TestCase
{
    use IsolatedReportDatabases;

    private const VISITOR = '203.0.113.10';

    private const OTHER_VISITOR = '198.51.100.20';

    private const LAN_GATEWAY = '172.18.0.1';   // Docker gateway: every LAN browser (shared source)

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        Queue::fake();
        config(['mail.support_notify_email' => 'support@example.test']);
    }

    private function form(string $email = 'visitor@example.test', array $extra = []): array
    {
        return $extra + [
            'submitter_name' => 'Visitor', 'submitter_email' => $email, 'subject' => 'Printer offline',
            'category' => array_key_first(Ticket::CATEGORY_LABELS), 'priority' => array_key_first(Ticket::PRIORITY_LABELS),
            'description' => 'The kitchen printer does not print.',
        ];
    }

    private function submit(string $email = 'visitor@example.test', string $ip = self::VISITOR, array $extra = [], array $headers = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->withHeaders($headers)->post(route('tickets.store'), $this->form($email, $extra));
    }

    private function accepted(TestResponse $r): bool
    {
        return $r->isRedirect() && str_contains((string) $r->headers->get('Location'), '/tickets/status');
    }

    /** accepted (redirect to the status page), refused (429) or other: any other answer fails the count. */
    private function outcome(TestResponse $r): string
    {
        if ($this->accepted($r)) {
            return 'accepted';
        }

        return $r->status() === 429 ? 'refused' : 'other';
    }

    private function mails(): int
    {
        return Mail::sent(TicketCreatedMail::class)->count();
    }

    private function assertThrottled(TestResponse $r): void
    {
        $r->assertStatus(429)->assertHeader('Retry-After');
        $this->assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
        $r->assertSee('Too many requests in a short time', false);
    }

    /** Every key the limiter wrote to the array cache. */
    private function cacheKeys(): array
    {
        $store = Cache::store('array')->getStore();
        $this->assertInstanceOf(ArrayStore::class, $store);
        $storage = (fn () => $this->storage)->call($store);

        return array_keys($storage);
    }

    // ── Submission ───────────────────────────────────────────────────────────────

    public function test_a_normal_submission_creates_one_ticket_and_its_two_mails(): void
    {
        $r = $this->submit();
        $this->assertTrue($this->accepted($r));
        $this->assertSame([1, 2], [Ticket::count(), $this->mails()], 'confirmation and support copy, as before');
        $number = Ticket::value('ticket_number');
        $this->get($r->headers->get('Location'))->assertOk()->assertSee($number)->assertSee('Printer offline');
        Queue::assertNothingPushed();
    }

    public function test_repeated_submissions_for_one_email_stop_at_three_and_the_refusal_keeps_the_form(): void
    {
        foreach (range(1, 3) as $i) {
            $this->assertTrue($this->accepted($this->submit()), "submission $i accepted");
        }
        $r = $this->submit();
        $this->assertThrottled($r);
        $r->assertSee('Ticket not submitted yet')->assertSee('The kitchen printer does not print.', false);
        $this->assertSame([3, 6], [Ticket::count(), $this->mails()], 'the refused submission created no ticket and sent no mail');
    }

    public function test_one_address_with_different_emails_stops_at_five(): void
    {
        foreach (range(1, 5) as $i) {
            $this->assertTrue($this->accepted($this->submit("person{$i}@example.test")));
        }
        $this->assertThrottled($this->submit('person6@example.test'));
        $this->assertSame(5, Ticket::count());
    }

    public function test_one_email_from_different_addresses_stops_at_three(): void
    {
        $this->assertTrue($this->accepted($this->submit('same@example.test', '203.0.113.1')));
        $this->assertTrue($this->accepted($this->submit('same@example.test', '203.0.113.2')));
        $this->assertTrue($this->accepted($this->submit('same@example.test', '203.0.113.3')));
        $this->assertThrottled($this->submit('same@example.test', '203.0.113.4'));
        $this->assertTrue($this->accepted($this->submit('other@example.test', '203.0.113.4')), 'that address is not blocked for another email');
        $this->assertSame(4, Ticket::count());
    }

    public function test_case_and_spaces_do_not_make_a_new_email(): void
    {
        $this->assertTrue($this->accepted($this->submit('visitor@example.test')));
        $this->assertTrue($this->accepted($this->submit('Visitor@Example.TEST', self::OTHER_VISITOR)));
        $this->assertTrue($this->accepted($this->submit('  VISITOR@example.test  ', '203.0.113.99')));
        $this->assertThrottled($this->submit('visitor@EXAMPLE.test', '203.0.113.98'));
        $this->assertSame('Visitor@Example.TEST', Ticket::query()->orderBy('id')->skip(1)->value('submitter_email'), 'the stored email is unchanged');
    }

    public function test_limits_expire_and_the_hourly_limit_holds_across_windows(): void
    {
        foreach (range(1, 3) as $i) {
            $this->submit();
        }
        $this->assertThrottled($this->submit());
        $this->travel(601)->seconds();
        $this->assertTrue($this->accepted($this->submit()), 'a new ten-minute window');
        $this->assertSame(4, Ticket::count());
    }

    public function test_hourly_limit_refuses_the_twenty_first_submission_in_an_hour(): void
    {
        $n = 0;
        foreach (range(1, 4) as $window) {
            foreach (range(1, 5) as $i) {
                $n += (int) $this->accepted($this->submit("h{$window}p{$i}@example.test"));
            }
            $this->travel(601)->seconds();
        }
        $this->assertSame(20, $n);
        $r = $this->submit('h5p1@example.test');
        $this->assertThrottled($r);
        $this->assertGreaterThan(600, (int) $r->headers->get('Retry-After'), 'the hourly window decides the wait');
    }

    public function test_back_to_back_submissions_never_pass_the_limit(): void
    {
        // PHPUnit runs requests one after another; the limiter counts with an atomic cache increment and refuses
        // when the count passes the limit, so the result is the same in any order. Interleaved addresses and emails:
        $results = [];
        foreach (['a', 'b', 'a', 'b', 'a', 'b', 'a', 'b'] as $who) {
            $results[] = $this->accepted($this->submit("{$who}@example.test", self::VISITOR)) ? 'ok' : 'refused';
        }
        $this->assertSame(['ok', 'ok', 'ok', 'ok', 'ok', 'refused', 'refused', 'refused'], $results);
        $this->assertSame(5, Ticket::count());
    }

    public function test_invalid_submissions_are_not_counted_and_a_blocked_source_is_refused_before_validation(): void
    {
        foreach (range(1, 8) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->post(route('tickets.store'), ['submitter_email' => 'not-an-email'])
                ->assertRedirect()->assertSessionHasErrors(['submitter_name', 'submitter_email']);
        }
        $this->assertSame(0, Ticket::count());
        $this->assertTrue($this->accepted($this->submit()), 'invalid attempts did not use the limit');

        foreach (range(2, 5) as $i) {
            $this->submit("v{$i}@example.test");
        }
        $this->assertThrottled($this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->post(route('tickets.store'), ['submitter_email' => 'x']));
        $this->assertSame([5, 10], [Ticket::count(), $this->mails()]);
    }

    public function test_json_clients_get_429_json_and_validation_stays_422(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->postJson(route('tickets.store'), [])->assertStatus(422)->assertJsonValidationErrors(['submitter_email']);
        foreach (range(1, 3) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->postJson(route('tickets.store'), $this->form())->assertRedirect();
        }
        $r = $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->postJson(route('tickets.store'), $this->form());
        $r->assertStatus(429)->assertHeader('Retry-After')->assertJsonStructure(['message', 'retry_after']);
        $this->assertStringNotContainsString('visitor@example.test', $r->getContent());
        $this->assertSame(3, Ticket::count());
    }

    public function test_a_shared_office_source_has_a_broader_limit_and_the_email_limit_still_applies(): void
    {
        $n = 0;
        foreach (range(1, 26) as $i) {
            $n += (int) $this->accepted($this->submit("staff{$i}@example.test", self::LAN_GATEWAY));
        }
        $this->assertSame(25, $n, 'the LAN (one gateway address) is limited together at 25 per 10 minutes, not 5');
        $this->travel(601)->seconds();
        foreach (range(1, 3) as $i) {
            $this->assertTrue($this->accepted($this->submit('one@example.test', self::LAN_GATEWAY)));
        }
        $this->assertThrottled($this->submit('one@example.test', self::LAN_GATEWAY));
    }

    public function test_forwarded_headers_from_an_untrusted_client_never_change_the_address(): void
    {
        foreach (range(1, 6) as $i) {
            $r = $this->submit("x{$i}@example.test", self::VISITOR, [], ['X-Forwarded-For' => "192.0.2.{$i}", 'CF-Connecting-IP' => "192.0.2.{$i}"]);
        }
        $this->assertThrottled($r);
        $this->assertSame(5, Ticket::count(), 'six different forwarded addresses are still one visitor');
    }

    public function test_the_honeypot_creates_nothing_and_answers_generically(): void
    {
        $r = $this->submit('bot@example.test', self::VISITOR, [TicketController::HONEYPOT => 'http://spam.example']);
        $r->assertRedirect(route('tickets.create'))->assertSessionHasErrors(['ticket']);
        $this->assertSame([0, 0], [Ticket::count(), $this->mails()]);
        $this->get(route('tickets.create'))->assertOk()->assertSee('could not be submitted');
        // The field is in the form, out of the tab order, hidden from assistive technology, with no autofill category.
        $html = $this->get(route('tickets.create'))->getContent();
        $this->assertMatchesRegularExpression('/<div aria-hidden="true"[^>]*>\s*<label for="ticket_hp">Leave this field empty<\/label>\s*<input type="text" id="ticket_hp" name="ticket_hp" value="" tabindex="-1" autocomplete="off">/', $html);
    }

    public function test_page_views_are_never_limited(): void
    {
        foreach (range(1, 5) as $i) {
            $this->submit("p{$i}@example.test");
        }
        $this->assertThrottled($this->submit('p6@example.test'));
        foreach (range(1, 30) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->get(route('tickets.create'))->assertOk();
            $this->withServerVariables(['REMOTE_ADDR' => self::VISITOR])->get(route('tickets.status'))->assertOk();
        }
    }

    public function test_the_cache_holds_no_raw_email_or_address(): void
    {
        $this->submit('Private.Person@example.test');
        $this->lookup('TKT-000000-0000', 'Private.Person@example.test');
        $keys = implode("\n", $this->cacheKeys());
        $this->assertStringContainsString('tickets:submit:', $keys);
        foreach (['private.person@example.test', 'Private.Person', self::VISITOR, 'TKT-000000-0000'] as $raw) {
            $this->assertStringNotContainsStringIgnoringCase($raw, $keys);
        }
    }

    public function test_staff_ticket_management_still_needs_sign_in(): void
    {
        $this->get(route('support.tickets.index'))->assertRedirect();
        $this->assertSame(0, Ticket::count());
    }

    /** SEC-01 repeat: the audit accepted 25 submissions in a minute and queued 50 mails. */
    public function test_the_audit_flood_of_25_submissions_is_cut_to_the_limits(): void
    {
        $sameEmail = ['accepted' => 0, 'refused' => 0, 'other' => 0];
        foreach (range(1, 25) as $i) {
            $sameEmail[$this->outcome($this->submit('flood@example.test'))]++;
        }
        $this->assertSame(['accepted' => 3, 'refused' => 22, 'other' => 0], $sameEmail);
        $this->assertSame([3, 6], [Ticket::count(), $this->mails()]);
        Queue::assertNothingPushed();

        $this->travel(3601)->seconds();
        $manyEmails = ['accepted' => 0, 'refused' => 0, 'other' => 0];
        foreach (range(1, 25) as $i) {
            $manyEmails[$this->outcome($this->submit("flood{$i}@example.test", self::OTHER_VISITOR))]++;
        }
        $this->assertSame(['accepted' => 5, 'refused' => 20, 'other' => 0], $manyEmails);
        $this->assertSame([8, 16], [Ticket::count(), $this->mails()]);
        Queue::assertNothingPushed();
    }

    // ── Status lookup ────────────────────────────────────────────────────────────

    private function ticket(string $email = 'owner@example.test'): Ticket
    {
        return Ticket::create(['ticket_number' => Ticket::generateNumber(), 'status' => 'open'] + $this->form($email));
    }

    private function lookup(string $number, string $email, string $ip = self::VISITOR): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('tickets.statusCheck'), ['ticket_number' => $number, 'email' => $email]);
    }

    public function test_a_number_alone_never_shows_a_ticket(): void
    {
        $t = $this->ticket();
        // An old e-mail link (/tickets/status?number=...) fills the form and asks for the email.
        $this->get('/tickets/status?number=' . $t->ticket_number)->assertOk()
            ->assertDontSee('Printer offline')->assertSee('enter the email address used for the ticket', false)
            ->assertSee('value="' . $t->ticket_number . '"', false);
    }

    public function test_the_number_and_matching_email_show_the_ticket_and_a_mismatch_is_generic(): void
    {
        $t = $this->ticket('Owner@Example.test');
        $r = $this->lookup(strtolower($t->ticket_number), '  owner@example.TEST ');
        $r->assertRedirect(route('tickets.status', ['number' => $t->ticket_number]));
        $this->assertStringNotContainsString('owner', strtolower((string) $r->headers->get('Location')), 'no email in the URL');
        $this->get($r->headers->get('Location'))->assertOk()->assertSee('Printer offline');

        $this->flushSession();
        $wrongEmail = $this->lookup($t->ticket_number, 'someone@example.test');
        $wrongEmail->assertSessionHasErrors(['lookup']);
        $unknown = $this->lookup('TKT-209901-0001', 'owner@example.test');
        $unknown->assertSessionHasErrors(['lookup']);
        $this->assertSame(session('errors')->first('lookup'), 'No ticket matches that number and email address. Check both and try again.');
        $this->get(route('tickets.status', ['number' => $t->ticket_number]))->assertDontSee('Printer offline');
    }

    public function test_lookups_are_limited_per_ticket_and_per_address(): void
    {
        $t = $this->ticket();
        foreach (range(1, 5) as $i) {
            $this->lookup($t->ticket_number, "guess{$i}@example.test", "203.0.113.{$i}")->assertSessionHasErrors(['lookup']);
        }
        $r = $this->lookup($t->ticket_number, 'owner@example.test', '203.0.113.50');
        $this->assertThrottled($r);
        $r->assertDontSee('Printer offline');

        foreach (range(1, 10) as $i) {
            $this->lookup("TKT-209901-00{$i}", 'a@example.test', self::OTHER_VISITOR);
        }
        $this->assertThrottled($this->lookup('TKT-209901-0099', 'a@example.test', self::OTHER_VISITOR));
        $this->withServerVariables(['REMOTE_ADDR' => self::OTHER_VISITOR])->get(route('tickets.status'))->assertOk();
    }

    public function test_the_submitting_session_sees_its_ticket_without_typing_the_email(): void
    {
        $r = $this->submit('owner@example.test');
        $this->get($r->headers->get('Location'))->assertOk()->assertSee('Printer offline')->assertSee('Your ticket has been submitted');
    }
}
