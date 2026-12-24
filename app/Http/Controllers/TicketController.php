<?php

namespace App\Http\Controllers;

use App\Mail\Transport\MailFailureLog;
use App\Mail\TicketCreatedMail;
use App\Models\Ticket;
use App\Services\Tickets\TicketThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class TicketController extends Controller
{
    /** Hidden field (RM-03): left empty by people, filled by form bots. The name matches no autofill category. */
    public const HONEYPOT = 'ticket_hp';

    /** Tickets this browser session may see (submitted here, or looked up with the matching email). */
    private const VIEWABLE = 'tickets.viewable';

    private const GENERIC_FAILURE = 'Your ticket could not be submitted. Please check the form and try again.';

    private const LOOKUP_FAILURE = 'No ticket matches that number and email address. Check both and try again.';

    // ── Public: show the ticket submission form ────────────────────────────────

    public function create()
    {
        return view('tickets.create', $this->createData());
    }

    // ── Public: handle ticket submission ──────────────────────────────────────

    public function store(Request $request, TicketThrottle $throttle)
    {
        // RM-03: a source that has used its submissions is refused before anything else is done.
        if (($wait = $throttle->submissionBlocked($request)) !== null) {
            return $this->throttled($request, $wait, 'create');
        }

        $validated = $request->validate([
            'submitter_name'  => 'required|string|max:100',
            'submitter_email' => 'required|email|max:150',
            'subject'         => 'required|string|max:255',
            'category'        => 'required|in:' . implode(',', array_keys(Ticket::CATEGORY_LABELS)),
            'priority'        => 'required|in:' . implode(',', array_keys(Ticket::PRIORITY_LABELS)),
            'description'     => 'required|string|max:5000',
        ]);

        if ($request->filled(self::HONEYPOT)) {
            $throttle->countRejectedSubmission($request);

            return $this->refused($request, 'ticket', self::GENERIC_FAILURE, 'tickets.create');
        }

        // Counted before the ticket is created or any mail is sent.
        if (($wait = $throttle->attemptSubmission($request, $validated['submitter_email'])) !== null) {
            return $this->throttled($request, $wait, 'create');
        }

        $validated['ticket_number'] = Ticket::generateNumber();
        $validated['status']        = 'open';

        $ticket = Ticket::create($validated);

        // 1. Confirmation to the person who submitted the ticket
        // 2. Alert copy to the support inbox so staff know a new ticket arrived
        // Each sent once and separately (a failed confirmation does not stop the support copy). Mail
        // failure is non-fatal: the ticket is saved; the failure is logged without the address.
        try {
            Mail::to($ticket->submitter_email)->send(new TicketCreatedMail($ticket));
        } catch (\Throwable $e) {
            MailFailureLog::record('Ticket confirmation e-mail', $e, ['ticket' => $ticket->ticket_number]);
        }

        $supportInbox = config('mail.support_notify_email');
        if ($supportInbox && $supportInbox !== $ticket->submitter_email) {
            try {
                Mail::to($supportInbox)->send(new TicketCreatedMail($ticket));
            } catch (\Throwable $e) {
                MailFailureLog::record('Ticket support copy e-mail', $e, ['ticket' => $ticket->ticket_number]);
            }
        }

        $this->allowView($request, $ticket->ticket_number);

        return redirect()
            ->route('tickets.status', ['number' => $ticket->ticket_number])
            ->with('success', 'Your ticket has been submitted! Reference number: ' . $ticket->ticket_number);
    }

    // ── Public: ticket status lookup form / display ────────────────────────────

    public function status(Request $request)
    {
        // RM-03: a number alone (an old e-mail link, a typed URL) only fills the form. The ticket is shown to the
        // session that submitted it or looked it up with the matching email address.
        $number = strtoupper(trim((string) $request->query('number', '')));
        $ticket = null;
        if ($number !== '' && in_array($number, (array) $request->session()->get(self::VIEWABLE, []), true)) {
            $ticket = Ticket::where('ticket_number', $number)->first();
        }

        return view('tickets.status', $this->statusData($ticket, $number));
    }

    // ── Public: POST handler for the status lookup form ───────────────────────

    public function statusCheck(Request $request, TicketThrottle $throttle)
    {
        if (($wait = $throttle->lookupBlocked($request)) !== null) {
            return $this->throttled($request, $wait, 'status');
        }

        $request->validate([
            'ticket_number' => 'required|string|max:30',
            'email'         => 'required|email|max:150',
        ]);

        $number = strtoupper(trim((string) $request->input('ticket_number')));

        if ($request->filled(self::HONEYPOT)) {
            $throttle->countRejectedLookup($request);

            return $this->refused($request, 'lookup', self::LOOKUP_FAILURE, 'tickets.status', ['number' => $number]);
        }
        if (($wait = $throttle->attemptLookup($request, $number)) !== null) {
            return $this->throttled($request, $wait, 'status');
        }

        $ticket = Ticket::where('ticket_number', $number)->first();
        $matches = $ticket !== null && hash_equals(TicketThrottle::normaliseEmail((string) $ticket->submitter_email),
            TicketThrottle::normaliseEmail((string) $request->input('email')));
        if (! $matches) {
            // One answer whether the number is unknown or the email differs.
            return $this->refused($request, 'lookup', self::LOOKUP_FAILURE, 'tickets.status', ['number' => $number]);
        }

        $this->allowView($request, $number);

        return redirect()->route('tickets.status', ['number' => $number]);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    private function statusData(?Ticket $ticket, string $number, ?string $throttled = null): array
    {
        return [
            'title'          => 'Check Ticket Status',
            'ticket'         => $ticket,
            'number'         => $number,
            'statusLabels'   => Ticket::STATUS_LABELS,
            'categoryLabels' => Ticket::CATEGORY_LABELS,
            'throttled'      => $throttled,
        ];
    }

    private function allowView(Request $request, string $number): void
    {
        $list = array_values(array_diff((array) $request->session()->get(self::VIEWABLE, []), [$number]));
        $list[] = $number;
        $request->session()->put(self::VIEWABLE, array_slice($list, -10));
    }

    /** 429 with Retry-After: the form again with what was typed (never the email in a URL), or JSON for API clients. */
    private function throttled(Request $request, int $wait, string $form)
    {
        $message = TicketThrottle::message($wait);
        $headers = ['Retry-After' => (string) $wait];
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'retry_after' => $wait], 429, $headers);
        }
        $request->flashExcept(['_token', self::HONEYPOT]);

        $view = $form === 'create'
            ? view('tickets.create', ['throttled' => $message] + $this->createData())
            : view('tickets.status', $this->statusData(null, strtoupper(trim((string) $request->input('ticket_number', ''))), $message));

        return response($view, 429, $headers);
    }

    /** A refusal with one generic message (honeypot, or a lookup that does not match). */
    private function refused(Request $request, string $field, string $message, string $route, array $params = [])
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
        }

        return redirect()->route($route, $params)->withErrors([$field => $message])->withInput($request->except(['_token', self::HONEYPOT]));
    }

    private function createData(): array
    {
        return [
            'title'      => 'Submit a Support Ticket',
            'categories' => Ticket::CATEGORY_LABELS,
            'priorities' => Ticket::PRIORITY_LABELS,
            'throttled'  => null,
        ];
    }
}
