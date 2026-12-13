<?php

namespace Tests\Feature;

use App\Mail\Graph\GraphMailException;
use App\Mail\Graph\GraphMailOutcomeUnknownException;
use App\Mail\Transport\MailFailureLog;
use App\Models\Ticket;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Features without a delivery record of their own (helpdesk tickets, Daily Cost Alert, reminders) log a
 * mail failure in one line that says which case it was, without secrets or the trace. Faked HTTP only.
 */
class MailFailureVisibilityTest extends TestCase
{
    use IsolatedReportDatabases;

    private const SECRET = 'TestOnly~Secret_0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Http::preventStrayRequests();
        config([
            'mail.default'              => 'graph',
            'mail.from.address'         => 'noreply@example.test',
            'mail.support_notify_email' => 'support@example.test',
            'mail.mailers.graph'        => ['transport' => 'graph', 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => self::SECRET,
                'sender' => 'noreply@example.test', 'cache_store' => 'array'],
        ]);
        Mail::purge('graph');
    }

    public function test_outcome_wording(): void
    {
        $this->assertSame('outcome unknown', MailFailureLog::outcome(new GraphMailOutcomeUnknownException('x')));
        $this->assertSame('not accepted (permanent)', MailFailureLog::outcome(GraphMailException::make('x', 'too_large')));
        $this->assertSame('not accepted', MailFailureLog::outcome(GraphMailException::make('x', 'throttled')));
        $this->assertSame('not accepted', MailFailureLog::outcome(new RuntimeException('smtp down')));
    }

    public function test_log_line_is_redacted_and_has_no_trace(): void
    {
        Log::spy();

        MailFailureLog::record('Daily cost alert e-mail', new RuntimeException('auth failed for ' . self::SECRET), ['to' => 'a@example.test']);

        Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context) {
            return $message === 'Daily cost alert e-mail: not accepted'
                && !str_contains(json_encode($context), self::SECRET)
                && !array_key_exists('exception', $context);
        });
    }

    public function test_ticket_support_copy_is_sent_even_when_the_confirmation_fails(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3599]),
            'graph.microsoft.com/*'       => fn (Request $r) => str_contains($r->body(), 'visitor@example.test')
                ? Http::response(null, 429) : Http::response(null, 202),
        ]);
        Log::spy();

        $this->post(route('tickets.store'), [
            'submitter_name' => 'Visitor', 'submitter_email' => 'visitor@example.test', 'subject' => 'Printer',
            'category' => array_key_first(Ticket::CATEGORY_LABELS), 'priority' => array_key_first(Ticket::PRIORITY_LABELS),
            'description' => 'It does not print.',
        ])->assertRedirect();

        $this->assertSame(1, Ticket::count(), 'the ticket is saved anyway');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'sendMail') && str_contains($r->body(), 'support@example.test'));
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $message === 'Ticket confirmation e-mail: not accepted'
            && !str_contains(json_encode($context), 'visitor@example.test'));
    }
}
