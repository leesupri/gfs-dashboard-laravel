<?php

namespace Tests\Feature;

use App\Exceptions\TicketNumberUnavailable;
use App\Mail\TicketCreatedMail;
use App\Models\Ticket;
use App\Services\Tickets\SubmissionGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3 K-1: ticket numbers stay unique under simultaneous submissions, a resent form makes no second ticket
 * and no second mail, nothing is mailed or reported as submitted before the ticket is saved, and a mail failure
 * never removes a saved ticket. Synthetic visitors, fake mail; the limits are raised so the tests exercise ticket
 * creation, not rate limiting (TicketRateLimitTest covers the limits).
 *
 * True parallel requests (2, 5 and 25 processes) run in the separate harness described in
 * docs/portal-quality-audit/20-ticket-concurrency-and-session-safety.md; here a lost race is reproduced exactly
 * by giving the insert a number that another ticket already holds.
 */
class TicketNumberingTest extends TestCase
{
    use IsolatedReportDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        Queue::fake();
        config([
            'mail.support_notify_email' => 'support@example.test',
            'tickets.duplicate_wait_ms' => 300,
            'tickets.throttle.per_ip_10min' => 1000, 'tickets.throttle.per_ip_hour' => 1000,
            'tickets.throttle.per_email_10min' => 1000,
            'tickets.throttle.per_shared_source_10min' => 1000, 'tickets.throttle.per_shared_source_hour' => 1000,
        ]);
        Carbon::setTestNow('2026-12-15 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function form(array $extra = []): array
    {
        return $extra + [
            'submitter_name' => 'Visitor', 'submitter_email' => 'visitor@example.test', 'subject' => 'Printer offline',
            'category' => array_key_first(Ticket::CATEGORY_LABELS), 'priority' => array_key_first(Ticket::PRIORITY_LABELS),
            'description' => 'The kitchen printer does not print.',
        ];
    }

    private function submit(array $extra = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->post(route('tickets.store'), $this->form($extra));
    }

    private function ticket(string $number): Ticket
    {
        return Ticket::query()->create(['ticket_number' => $number, 'status' => 'open'] + $this->form());
    }

    private function location(TestResponse $r): string
    {
        return (string) $r->headers->get('Location');
    }

    /** The next N inserts are given a number another ticket already holds: the race a simultaneous submission loses. */
    private function loseRaces(int $times, string $takenNumber): void
    {
        $left = $times;
        Ticket::creating(function (Ticket $t) use (&$left, $takenNumber) {
            if ($left > 0) {
                $left--;
                $t->ticket_number = $takenNumber;
            }
        });
    }

    // ── Numbering ────────────────────────────────────────────────────────────────

    public function test_a_normal_submission_takes_the_first_number_of_the_month_and_sends_two_mails(): void
    {
        $r = $this->submit();

        $r->assertRedirect()->assertSessionHas('success', 'Your ticket has been submitted! Reference number: TKT-202612-0001');
        $this->assertSame(['TKT-202612-0001'], Ticket::query()->pluck('ticket_number')->all());
        Mail::assertSent(TicketCreatedMail::class, 2);
    }

    public function test_numbers_continue_numerically_past_9999(): void
    {
        $this->ticket('TKT-202612-9998');
        $this->ticket('TKT-202612-9999');
        $this->assertSame('TKT-202612-10000', Ticket::generateNumber());

        $this->ticket('TKT-202612-10000');
        // Text order alone puts -10000 before -9999 and would offer -10000 again for ever (the defect fixed in K-1).
        $this->assertSame('TKT-202612-10001', Ticket::generateNumber());
        $this->assertLessThanOrEqual(20, strlen(Ticket::generateNumber()), 'fits the ticket_number column');
    }

    public function test_only_numeric_sequences_of_the_current_month_count(): void
    {
        $this->ticket('TKT-202612-0004');
        $this->ticket('TKT-202612-12AB');
        $this->ticket('TKT-202611-0099');
        $this->ticket('TKT-2026120-9999');

        $this->assertSame('TKT-202612-0005', Ticket::generateNumber());
    }

    public function test_the_month_changes_the_prefix_and_restarts_the_sequence(): void
    {
        Carbon::setTestNow('2026-12-31 23:59:59');
        $this->submit();
        $this->submit(['subject' => 'Second']);
        Carbon::setTestNow('2027-01-01 00:00:00');
        $this->submit(['subject' => 'Third']);

        $this->assertSame(['TKT-202612-0001', 'TKT-202612-0002', 'TKT-202701-0001'], Ticket::query()->orderBy('id')->pluck('ticket_number')->all());
    }

    // ── Races ────────────────────────────────────────────────────────────────────

    public function test_a_lost_race_is_retried_with_the_next_number_and_never_overwrites_the_other_ticket(): void
    {
        $other = $this->ticket('TKT-202612-0001');
        $this->loseRaces(3, 'TKT-202612-0001');

        $r = $this->submit(['subject' => 'Mine']);

        $r->assertRedirect()->assertSessionHas('success', 'Your ticket has been submitted! Reference number: TKT-202612-0002');
        $this->assertSame(2, Ticket::query()->count());
        $this->assertSame('visitor@example.test', $other->fresh()->submitter_email);
        $this->assertSame('Printer offline', $other->fresh()->subject, 'the first ticket is untouched');
        $this->assertSame('Mine', Ticket::query()->where('ticket_number', 'TKT-202612-0002')->value('subject'));
        Mail::assertSent(TicketCreatedMail::class, 2);
    }

    public function test_every_try_lost_saves_nothing_mails_nothing_and_says_so(): void
    {
        $this->ticket('TKT-202612-0001');
        $this->loseRaces(Ticket::NUMBER_ATTEMPTS, 'TKT-202612-0001');
        $key = (string) Str::uuid();

        $r = $this->submit(['subject' => 'Mine', SubmissionGuard::FIELD => $key]);

        $r->assertRedirect(route('tickets.create'))->assertSessionHasErrors('ticket');
        $this->assertStringContainsString('could not be saved', session('errors')->first('ticket'));
        $this->assertNull(session('success'));
        $this->assertSame(1, Ticket::query()->count());
        Mail::assertNothingSent();

        // The form's key was released: the same form succeeds when sent again.
        $this->submit(['subject' => 'Mine', SubmissionGuard::FIELD => $key])->assertSessionHas('success');
        $this->assertSame(2, Ticket::query()->count());
    }

    public function test_the_model_gives_up_after_the_bounded_number_of_tries(): void
    {
        $this->ticket('TKT-202612-0001');
        $this->loseRaces(5, 'TKT-202612-0001');

        try {
            Ticket::createWithNumber($this->form(['status' => 'open']), null, 5);
            $this->fail('expected TicketNumberUnavailable');
        } catch (TicketNumberUnavailable $e) {
            $this->assertSame(5, $e->attempts);
            $this->assertStringNotContainsString('visitor@example.test', $e->getMessage());
        }
        $this->assertSame(1, Ticket::query()->count());
    }

    // ── Transactions and mail ────────────────────────────────────────────────────

    public function test_a_failure_after_the_insert_rolls_the_ticket_back(): void
    {
        try {
            Ticket::createWithNumber($this->form(['status' => 'open']), fn () => throw new \RuntimeException('later step failed'));
            $this->fail('expected the failure to surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('later step failed', $e->getMessage());
        }
        $this->assertSame(0, Ticket::query()->count());
    }

    public function test_a_database_failure_during_submission_saves_nothing_and_sends_nothing(): void
    {
        Ticket::created(fn () => throw new \RuntimeException('disk full'));
        $key = (string) Str::uuid();

        $r = $this->submit([SubmissionGuard::FIELD => $key]);

        $r->assertRedirect(route('tickets.create'))->assertSessionHasErrors('ticket');
        $this->assertSame(0, DB::table('tickets')->count());
        Mail::assertNothingSent();
        $this->assertFalse(app(SubmissionGuard::class)->known($key), 'key released for a retry');
    }

    public function test_json_clients_get_503_when_the_ticket_is_not_saved(): void
    {
        Ticket::created(fn () => throw new \RuntimeException('disk full'));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->postJson(route('tickets.store'), $this->form())
            ->assertStatus(503)->assertJson(['message' => 'Your ticket could not be saved. Nothing was sent. Please try again in a moment.'])
            ->assertJsonMissingPath('exception');
    }

    public function test_a_mail_failure_keeps_the_saved_ticket_and_still_tries_the_support_copy(): void
    {
        $tried = [];
        Mail::shouldReceive('to')->twice()->andReturnUsing(function ($to) use (&$tried) {
            $tried[] = $to;
            throw new \RuntimeException('mail server unavailable');
        });

        $r = $this->submit();

        $r->assertRedirect()->assertSessionHas('success', 'Your ticket has been submitted! Reference number: TKT-202612-0001');
        $this->assertSame(1, Ticket::query()->count());
        $this->assertSame(['visitor@example.test', 'support@example.test'], $tried);
    }

    // ── Repeated forms ───────────────────────────────────────────────────────────

    public function test_the_same_form_sent_twice_makes_one_ticket_and_one_pair_of_mails(): void
    {
        $key = (string) Str::uuid();

        $first = $this->submit([SubmissionGuard::FIELD => $key]);
        $second = $this->submit([SubmissionGuard::FIELD => $key]);

        $this->assertSame($this->location($first), $this->location($second));
        $second->assertSessionHas('success', 'This ticket was already submitted. Reference number: TKT-202612-0001');
        $this->assertSame(1, Ticket::query()->count());
        Mail::assertSent(TicketCreatedMail::class, 2);
        // The submitting session still sees its ticket.
        $this->get($this->location($second))->assertOk()->assertSee('TKT-202612-0001')->assertSee('Printer offline');
    }

    public function test_a_resent_form_is_not_counted_against_the_limits(): void
    {
        config(['tickets.throttle.per_email_10min' => 2]);
        $key = (string) Str::uuid();
        for ($i = 0; $i < 6; $i++) {
            $this->submit([SubmissionGuard::FIELD => $key])->assertRedirect();
        }
        $this->assertSame(1, Ticket::query()->count());

        // One of the two places for this email is still free.
        $this->submit([SubmissionGuard::FIELD => (string) Str::uuid(), 'subject' => 'Another'])->assertSessionHas('success');
        $this->assertSame(2, Ticket::query()->count());
    }

    public function test_a_replayed_form_from_another_browser_shows_the_number_but_not_the_ticket(): void
    {
        $key = (string) Str::uuid();
        $this->submit([SubmissionGuard::FIELD => $key]);
        $this->flushSession();
        $this->app['session']->driver()->setId(Str::random(40));

        $r = $this->submit([SubmissionGuard::FIELD => $key]);

        $this->assertSame(1, Ticket::query()->count());
        $this->get($this->location($r))->assertOk()->assertDontSee('Printer offline')->assertSee('enter the email address used for the ticket', false);
    }

    public function test_a_form_still_being_sent_answers_409_and_creates_nothing(): void
    {
        $key = (string) Str::uuid();
        $this->assertTrue(app(SubmissionGuard::class)->claim($key));   // the first request is still running

        $r = $this->submit([SubmissionGuard::FIELD => $key]);

        $r->assertStatus(409)->assertSee('This form is still being sent.');
        $this->assertSame(0, Ticket::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_throttled_form_can_be_sent_again_once_the_limit_has_passed(): void
    {
        config(['tickets.throttle.per_email_10min' => 1]);
        $this->submit([SubmissionGuard::FIELD => (string) Str::uuid()])->assertSessionHas('success');
        $key = (string) Str::uuid();
        $this->submit([SubmissionGuard::FIELD => $key, 'subject' => 'Second'])->assertStatus(429);
        $this->assertFalse(app(SubmissionGuard::class)->known($key), 'a refused form does not hold its key');

        $this->travel(11)->minutes();
        $this->submit([SubmissionGuard::FIELD => $key, 'subject' => 'Second'])->assertSessionHas('success');
        $this->assertSame(2, Ticket::query()->count());
    }

    public function test_without_a_valid_key_each_submission_still_creates_its_own_ticket(): void
    {
        $this->submit();
        $this->submit([SubmissionGuard::FIELD => 'not-a-uuid']);

        $this->assertSame(['TKT-202612-0001', 'TKT-202612-0002'], Ticket::query()->orderBy('id')->pluck('ticket_number')->all());
        Mail::assertSent(TicketCreatedMail::class, 4);
    }

    public function test_the_form_carries_a_fresh_key_and_keeps_it_after_a_validation_error(): void
    {
        $html = $this->get(route('tickets.create'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="submission_key" value="[0-9a-f-]{36}"/', $html);

        $key = (string) Str::uuid();
        $this->submit([SubmissionGuard::FIELD => $key, 'subject' => ''])->assertSessionHasErrors('subject');
        $this->assertStringContainsString('value="' . $key . '"', $this->get(route('tickets.create'))->getContent());
    }

    public function test_the_cache_holds_no_key_email_or_text(): void
    {
        $key = (string) Str::uuid();
        $this->submit([SubmissionGuard::FIELD => $key]);

        $store = Cache::store('array')->getStore();
        $dump = serialize((fn () => $this->storage)->call($store));
        foreach ([$key, 'visitor@example.test', 'Printer offline', 'Visitor'] as $never) {
            $this->assertStringNotContainsString($never, $dump);
        }
    }

    // ── Existing tickets ─────────────────────────────────────────────────────────

    public function test_existing_numbers_and_old_links_keep_working(): void
    {
        $old = $this->ticket('TKT-202605-0007');

        $this->get(route('tickets.status', ['number' => 'TKT-202605-0007']))->assertOk()->assertDontSee('Printer offline');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->post(route('tickets.statusCheck'), ['ticket_number' => 'tkt-202605-0007', 'email' => 'VISITOR@example.test'])
            ->assertRedirect(route('tickets.status', ['number' => 'TKT-202605-0007']));
        $this->get(route('tickets.status', ['number' => 'TKT-202605-0007']))->assertOk()->assertSee('Printer offline');

        $this->submit();
        $this->assertSame('TKT-202605-0007', $old->fresh()->ticket_number);
        $this->assertSame('TKT-202612-0001', Ticket::query()->latest('id')->value('ticket_number'));
    }
}
