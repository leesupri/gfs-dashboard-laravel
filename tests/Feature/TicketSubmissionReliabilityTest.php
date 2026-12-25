<?php

namespace Tests\Feature;

use App\Mail\TicketCreatedMail;
use App\Models\Ticket;
use App\Services\Tickets\SubmissionGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.3C Part C (docs/portal-quality-audit/34-ticket-submission-reliability.md): a submitted form is one ticket and
 * one pair of mails, however and whenever it is sent again.
 *
 * The confirmed defect: a request that died after committing its ticket but before recording the form's key left only
 * a 120 s cache claim, so a resend after that saved a second ticket. Reproduced here by committing the ticket and then
 * forgetting the cache entry, which is what the dead request left behind once the claim expired.
 *
 * Synthetic visitors, fake mail, migration 2026_12_25_000001 applied by the test database (isolated copy only).
 */
class TicketSubmissionReliabilityTest extends TestCase
{
    use IsolatedReportDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        SubmissionGuard::forgetSchema();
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
        SubmissionGuard::forgetSchema();
        parent::tearDown();
    }

    private function form(string $key, array $extra = []): array
    {
        return $extra + [
            'submitter_name' => 'Visitor', 'submitter_email' => 'visitor@example.test', 'subject' => 'Printer offline',
            'category' => array_key_first(Ticket::CATEGORY_LABELS), 'priority' => array_key_first(Ticket::PRIORITY_LABELS),
            'description' => 'The kitchen printer does not print.', SubmissionGuard::FIELD => $key,
        ];
    }

    private function submit(string $key, array $extra = []): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->post(route('tickets.store'), $this->form($key, $extra));
    }

    private function mails(): int
    {
        return Mail::sent(TicketCreatedMail::class)->count();
    }

    /** What a request that died right after its commit leaves: the ticket (with its key), no cache record, no mail. */
    private function interruptedAfterCommit(string $key): Ticket
    {
        $guard = app(SubmissionGuard::class);
        $ticket = Ticket::createWithNumber(['status' => 'open', 'submission_key' => $guard->fingerprint($key)] + collect($this->form($key))->except(SubmissionGuard::FIELD)->all());
        Cache::forget('tickets:submission:' . $guard->fingerprint($key));   // the 120 s claim has expired

        return $ticket;
    }

    // ── The defect, reproduced and fixed ─────────────────────────────────────────

    /** @return array<string, array{int}> */
    public static function lateResends(): array
    {
        return ['after 121 s' => [121], 'after 10 minutes' => [600], 'after 1 hour' => [3600], 'after 3 hours (past the cache record)' => [10800]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lateResends')]
    public function test_a_resend_after_an_interrupted_save_makes_no_second_ticket_and_mails_once(int $seconds): void
    {
        $key = (string) Str::uuid();
        $ticket = $this->interruptedAfterCommit($key);
        $this->assertSame(0, $this->mails(), 'the dead request mailed nothing');

        $this->travel($seconds)->seconds();
        $this->submit($key)->assertRedirect(route('tickets.status', ['number' => $ticket->ticket_number]))
            ->assertSessionHas('success', 'This ticket was already submitted. Reference number: ' . $ticket->ticket_number);
        $this->assertSame(1, Ticket::query()->count(), 'no second ticket');
        $this->assertSame(2, $this->mails(), 'the mails the dead request never sent: confirmation and support copy, once');
        $this->assertNotNull($ticket->refresh()->notified_at);

        $this->travel(5)->minutes();
        $this->submit($key)->assertRedirect(route('tickets.status', ['number' => $ticket->ticket_number]));
        $this->assertSame(1, Ticket::query()->count());
        $this->assertSame(2, $this->mails(), 'a further resend mails nothing');
    }

    public function test_a_resend_while_the_claim_is_still_held_finds_the_saved_ticket(): void
    {
        $key = (string) Str::uuid();
        $guard = app(SubmissionGuard::class);
        $this->assertTrue($guard->claim($key), 'the first request holds the claim');
        $ticket = Ticket::createWithNumber(['status' => 'open', 'submission_key' => $guard->fingerprint($key)] + collect($this->form($key))->except(SubmissionGuard::FIELD)->all());
        // ...and dies here: the claim still says pending (it would have said "still being sent" for 120 s before).
        $this->submit($key)->assertRedirect(route('tickets.status', ['number' => $ticket->ticket_number]));
        $this->assertSame(1, Ticket::query()->count());
        $this->assertSame(2, $this->mails());
    }

    // ── Ordinary repeats ─────────────────────────────────────────────────────────

    public function test_double_click_and_refresh_after_submission_make_one_ticket_and_one_pair_of_mails(): void
    {
        $key = (string) Str::uuid();
        $first = $this->submit($key);
        $number = Ticket::query()->sole()->ticket_number;
        $first->assertRedirect(route('tickets.status', ['number' => $number]));

        $this->submit($key)->assertRedirect(route('tickets.status', ['number' => $number]));   // second click
        $this->get(route('tickets.status', ['number' => $number]))->assertOk();                 // refresh of the result page
        $this->submit($key)->assertRedirect(route('tickets.status', ['number' => $number]));   // "resend form data" after Back
        $this->assertSame(1, Ticket::query()->count());
        $this->assertSame(2, $this->mails());
    }

    public function test_separate_forms_with_identical_text_are_separate_tickets(): void
    {
        $this->submit((string) Str::uuid());
        $this->submit((string) Str::uuid());
        $this->assertSame(2, Ticket::query()->count(), 'two forms, the same words: two tickets');
        $this->assertSame(2, Ticket::query()->distinct()->count('submission_key'));
        $this->assertSame(4, $this->mails());
    }

    public function test_a_second_insert_with_the_same_key_cannot_commit(): void
    {
        $key = (string) Str::uuid();
        $guard = app(SubmissionGuard::class);
        $attrs = ['status' => 'open', 'submission_key' => $guard->fingerprint($key)] + collect($this->form($key))->except(SubmissionGuard::FIELD)->all();
        $first = Ticket::createWithNumber($attrs);

        try {
            Ticket::createWithNumber($attrs);
            $this->fail('a second ticket with the same key was saved');
        } catch (\App\Exceptions\TicketAlreadySubmitted $e) {
            $this->assertTrue($e->ticket->is($first));
        }
        $this->assertSame(1, Ticket::query()->count());
    }

    public function test_simultaneous_identical_sends_that_both_win_the_cache_claim_still_make_one_ticket(): void
    {
        // A cache store that cannot claim atomically (the file store under load): both requests believe they own the key.
        $key = (string) Str::uuid();
        $guard = app(SubmissionGuard::class);
        $this->interruptedAfterCommit($key);   // the first request committed...
        Cache::forget('tickets:submission:' . $guard->fingerprint($key));
        // ...the second never looked the ticket up before inserting (simulated by inserting directly).
        $attrs = ['status' => 'open', 'submission_key' => $guard->fingerprint($key)] + collect($this->form($key))->except(SubmissionGuard::FIELD)->all();
        $this->expectException(\App\Exceptions\TicketAlreadySubmitted::class);
        try {
            Ticket::createWithNumber($attrs);
        } finally {
            $this->assertSame(1, Ticket::query()->count());
        }
    }

    // ── Rollback and mail ────────────────────────────────────────────────────────

    public function test_a_rolled_back_save_keeps_nothing_and_the_same_form_can_be_sent_again(): void
    {
        $key = (string) Str::uuid();
        Ticket::creating(function () {
            throw new \RuntimeException('injected insert failure');
        });
        $this->submit($key)->assertRedirect(route('tickets.create'))->assertSessionHasErrors('ticket');
        $this->assertSame(0, Ticket::query()->count());
        $this->assertSame(0, $this->mails());

        Ticket::flushEventListeners();
        $this->submit($key)->assertRedirect();
        $this->assertSame(1, Ticket::query()->count(), 'the same form saved once after the failure');
        $this->assertSame(2, $this->mails());
    }

    public function test_the_mails_are_claimed_once_even_when_two_requests_try(): void
    {
        $key = (string) Str::uuid();
        $ticket = $this->interruptedAfterCommit($key);
        $guard = app(SubmissionGuard::class);
        $this->assertTrue($guard->claimNotification($ticket));
        $this->assertFalse($guard->claimNotification($ticket), 'the second claim loses');
        $this->assertFalse($guard->claimNotification(Ticket::query()->find($ticket->id)));
    }

    public function test_nothing_personal_is_stored_with_the_key(): void
    {
        $key = (string) Str::uuid();
        $this->submit($key);
        $stored = (string) Ticket::query()->sole()->submission_key;
        $this->assertSame(64, strlen($stored));
        $this->assertNotSame($key, $stored, 'an HMAC, never the key');
        $this->assertStringNotContainsString(str_replace('-', '', $key), $stored);
    }

    // ── Before the migration ─────────────────────────────────────────────────────

    public function test_before_the_migration_the_cache_guard_works_as_before(): void
    {
        Schema::table('tickets', function ($t) {
            $t->dropUnique('tickets_submission_key_unique');
        });
        Schema::table('tickets', fn ($t) => $t->dropColumn(['submission_key', 'notified_at']));
        SubmissionGuard::forgetSchema();
        $this->assertFalse(app(SubmissionGuard::class)->durable());

        $key = (string) Str::uuid();
        $this->submit($key);
        $this->submit($key);
        $this->assertSame(1, Ticket::query()->count(), 'the cache still stops an ordinary repeat');
        $this->assertSame(2, $this->mails());
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('tickets', 'submission_key'));
    }

    public function test_the_migration_rolls_back_and_forward_on_an_isolated_copy(): void
    {
        $migration = require database_path('migrations/2026_12_25_000001_add_submission_key_to_tickets_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('tickets', 'submission_key'));
        $this->assertFalse(Schema::hasColumn('tickets', 'notified_at'));
        $migration->up();
        $migration->up();   // idempotent
        $this->assertTrue(Schema::hasColumn('tickets', 'submission_key'));
        $this->assertTrue(Schema::hasColumn('tickets', 'notified_at'));
    }
}
