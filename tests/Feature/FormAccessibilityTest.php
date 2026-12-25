<?php

namespace Tests\Feature;

use App\Models\Ticket;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Phase 6E.2 RM-10 / RM-11: visible labels are tied to their fields, and after a refused submission the message is
 * announced, tied to the fields that need a change, and focus starts on the first of them. Markup checks only: this
 * is not a screen-reader test.
 */
class FormAccessibilityTest extends TestCase
{
    use IsolatedReportDatabases;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Mail::fake();
        Queue::fake();
    }

    public function test_login_labels_are_tied_to_their_fields_and_an_error_is_announced_and_focused(): void
    {
        $this->get(route('login'))->assertOk()
            ->assertSee('<main', false)
            ->assertSee('for="login-username"', false)->assertSee('id="login-username"', false)
            ->assertSee('for="login-password"', false)->assertSee('id="login-password"', false)
            ->assertDontSee('aria-invalid', false);

        $this->from(route('login'))->post(route('login.post'), ['username' => 'nobody', 'password' => 'wrong'])->assertRedirect(route('login'));
        $html = $this->get(route('login'))->assertOk()->getContent();
        $this->assertStringContainsString('id="login-error" role="alert"', $html);
        $this->assertMatchesRegularExpression('/id="login-username"[^>]*aria-invalid="true" aria-describedby="login-error" autofocus/s', $html);
    }

    public function test_ticket_form_labels_are_tied_and_focus_starts_on_the_first_field_to_change(): void
    {
        $html = $this->get(route('tickets.create'))->assertOk()->getContent();
        foreach (['submitter_name', 'submitter_email', 'subject', 'category', 'priority', 'description'] as $f) {
            $this->assertStringContainsString('for="ticket-' . $f . '"', $html);
            $this->assertStringContainsString('id="ticket-' . $f . '"', $html);
        }
        $this->assertStringNotContainsString('focus:outline-none', $html, 'fields keep a visible focus indicator');

        $this->from(route('tickets.create'))->post(route('tickets.store'), [
            'submitter_name' => 'Visitor', 'submitter_email' => 'not-an-email', 'subject' => '',
            'category' => array_key_first(Ticket::CATEGORY_LABELS), 'priority' => array_key_first(Ticket::PRIORITY_LABELS),
            'description' => 'The kitchen printer does not print.',
        ])->assertRedirect(route('tickets.create'));

        $html = $this->get(route('tickets.create'))->assertOk()->getContent();
        $this->assertStringContainsString('id="ticket-errors" role="alert"', $html);
        $this->assertMatchesRegularExpression('/id="ticket-submitter_email"[^>]*aria-invalid="true" aria-describedby="ticket-errors" autofocus/s', $html);
        $this->assertMatchesRegularExpression('/id="ticket-subject"[^>]*aria-invalid="true" aria-describedby="ticket-errors"(?! autofocus)/s', $html);
        $this->assertDoesNotMatchRegularExpression('/id="ticket-submitter_name"[^>]*aria-invalid/', $html);
        $this->assertSame(1, substr_count($html, ' autofocus'), 'only one field takes focus');
    }
}
