<?php

namespace App\Http\Controllers;

use App\Exceptions\TicketAlreadySubmitted;
use App\Exceptions\TicketNumberUnavailable;
use App\Helpers\ClientIp;
use App\Mail\Transport\MailFailureLog;
use App\Mail\TicketCreatedMail;
use App\Models\Ticket;
use App\Services\Tickets\SubmissionGuard;
use App\Services\Tickets\TicketThrottle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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

    public function store(Request $request, TicketThrottle $throttle, SubmissionGuard $guard)
    {
        // K-1: a form that was already sent (double click, browser retry) answers with its ticket. Checked first, so a
        // repeat is never counted against the limits and never creates or mails anything.
        $key = $guard->key($request);
        // Phase 6E.3C: a form already saved is found on its ticket, however late the resend (durable record).
        if ($key !== null && ($saved = $guard->saved($key)) !== null) {
            return $this->alreadySaved($request, $guard, $key, $saved);
        }
        if ($key !== null && $guard->known($key)) {
            return $this->repeated($request, $guard, $key);
        }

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

        // K-1: claim the form's key. Losing the claim means the same form arrived twice at once: answer with the
        // first one's ticket.
        if ($key !== null && ! $guard->claim($key)) {
            return $this->repeated($request, $guard, $key);
        }

        // Counted before the ticket is created or any mail is sent.
        if (($wait = $throttle->attemptSubmission($request, $validated['submitter_email'])) !== null) {
            $key !== null && $guard->release($key);

            return $this->throttled($request, $wait, 'create');
        }

        $validated['status'] = 'open';
        if ($key !== null && $guard->durable()) {
            $validated['submission_key'] = $guard->fingerprint($key);
        }

        // K-1: the number is taken under the unique index, with bounded retries (Ticket::createWithNumber). Nothing
        // is mailed and no success is shown until the ticket is committed. A failure saves nothing and releases the
        // key, so the same form can be sent again.
        try {
            $ticket = Ticket::createWithNumber($validated);
        } catch (TicketAlreadySubmitted $e) {
            // Another request with the same form committed first (a cache that cannot claim atomically): its ticket.
            return $this->alreadySaved($request, $guard, (string) $key, $e->ticket);
        } catch (\Throwable $e) {
            $key !== null && $guard->release($key);
            Log::error('Support ticket not saved', ['reason' => $e instanceof TicketNumberUnavailable ? 'number_unavailable' : class_basename($e), 'entry' => ClientIp::entry($request)]);

            return $this->notSaved($request);
        }

        // The ticket is saved from here on: a cache failure while recording the form's key must not hide that.
        if ($key !== null) {
            try {
                $guard->complete($key, $ticket->ticket_number, $request->session()->getId());
            } catch (\Throwable $e) {
                Log::warning('Support ticket saved; duplicate guard not updated', ['ticket' => $ticket->ticket_number, 'reason' => class_basename($e)]);
            }
        }

        $this->notifyOnce($guard, $ticket);

        $this->allowView($request, $ticket->ticket_number);

        return redirect()
            ->route('tickets.status', ['number' => $ticket->ticket_number])
            ->with('success', 'Your ticket has been submitted! Reference number: ' . $ticket->ticket_number);
    }

    // ── Public: ticket status lookup form / display ────────────────────────────

    public function status(Request $request)
    {
        // RM-03: a number alone (an old e-mail link, a typed URL) only fills the form. The ticket is shown to the
        // session that submitted it or looked it up with the matching email address, for a short time only (K-2).
        $number = strtoupper(trim((string) $request->query('number', '')));
        $ticket = null;
        if ($number !== '' && array_key_exists($number, $this->viewable($request))) {
            $ticket = Ticket::where('ticket_number', $number)->first();
        }

        return view('tickets.status', $this->statusData($ticket, $number));
    }

    // ── Public: stop showing a ticket on this computer (K-2) ──────────────────

    public function forget(Request $request)
    {
        $number = strtoupper(trim((string) $request->input('number', '')));
        $list = $this->viewable($request);
        unset($list[$number]);
        $request->session()->put(self::VIEWABLE, $list);

        return redirect()->route('tickets.status')
            ->with('success', 'The ticket is no longer shown on this computer. Enter its number and email address to see it again.');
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
            'viewMinutes'    => max(1, (int) config('tickets.view_minutes', 15)),
        ];
    }

    /**
     * K-2: tickets this session may see, number => expiry (Unix time), expired entries dropped. Each permission lasts
     * tickets.view_minutes from the submission or the lookup, so the next person at a shared computer does not see
     * the previous visitor's ticket. Entries in the old format (a bare number, before Phase 6E.3) carry no expiry
     * and are dropped: that visitor looks the ticket up again with its email address.
     *
     * @return array<string, int>
     */
    private function viewable(Request $request): array
    {
        $now = now()->getTimestamp();
        $list = [];
        foreach ((array) $request->session()->get(self::VIEWABLE, []) as $number => $expires) {
            if (is_string($number) && is_int($expires) && $expires > $now) {
                $list[$number] = $expires;
            }
        }

        return $list;
    }

    private function allowView(Request $request, string $number): void
    {
        $list = $this->viewable($request);
        unset($list[$number]);
        $list[$number] = now()->getTimestamp() + 60 * max(1, (int) config('tickets.view_minutes', 15));
        $request->session()->put(self::VIEWABLE, array_slice($list, -10, null, true));
    }

    /**
     * K-1: the same form arrived again. Wait for the first request; then show its ticket (to the session that sent
     * it) or the lookup form with the number. Nothing is created, counted or mailed here.
     */
    private function repeated(Request $request, SubmissionGuard $guard, string $key)
    {
        $done = $guard->wait($key);
        // Phase 6E.3C: the first request may have saved the ticket and died before recording the key in the cache.
        if ($done === null && ($saved = $guard->saved($key)) !== null) {
            return $this->alreadySaved($request, $guard, $key, $saved);
        }
        if ($done === null) {
            $message = 'This form is still being sent. Wait a moment, then check your email for the reference number before sending it again.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 409);
            }
            $request->flashExcept(['_token', self::HONEYPOT]);

            return response(view('tickets.create', ['throttled' => $message] + $this->createData()), 409);
        }

        if ($guard->ownedBy($done, $request->session()->getId())) {
            $this->allowView($request, $done['number']);
        }

        return redirect()
            ->route('tickets.status', ['number' => $done['number']])
            ->with('success', 'This ticket was already submitted. Reference number: ' . $done['number']);
    }

    /**
     * Phase 6E.3C: the form is already a saved ticket. The answer names its number; the ticket itself is shown only to
     * the browser session that saved it (K-2), which only the cache can tell (otherwise the visitor looks it up with
     * the email address). If the request that saved it died before mailing, the mails are sent now, once.
     */
    private function alreadySaved(Request $request, SubmissionGuard $guard, string $key, Ticket $ticket)
    {
        $this->notifyOnce($guard, $ticket);
        $done = $guard->completed($key);
        if ($done !== null && $guard->ownedBy($done, $request->session()->getId())) {
            $this->allowView($request, $ticket->ticket_number);
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'This ticket was already submitted.', 'ticket_number' => $ticket->ticket_number], 200);
        }

        return redirect()
            ->route('tickets.status', ['number' => $ticket->ticket_number])
            ->with('success', 'This ticket was already submitted. Reference number: ' . $ticket->ticket_number);
    }

    /** The "ticket created" mails, at most once per ticket (claimed first; a failed claim sends nothing). */
    private function notifyOnce(SubmissionGuard $guard, Ticket $ticket): void
    {
        try {
            $claimed = $guard->claimNotification($ticket);
        } catch (\Throwable $e) {
            Log::warning('Support ticket saved; mail not sent (could not record it)', ['ticket' => $ticket->ticket_number, 'reason' => class_basename($e)]);

            return;
        }
        if ($claimed) {
            $this->sendCreatedMail($ticket);
        }
    }

    /** K-1: the ticket was not saved (no free number, or a database failure). Nothing was mailed. */
    private function notSaved(Request $request)
    {
        $message = 'Your ticket could not be saved. Nothing was sent. Please try again in a moment.';
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 503);
        }

        return redirect()->route('tickets.create')->withErrors(['ticket' => $message])->withInput($request->except(['_token', self::HONEYPOT]));
    }

    /**
     * 1. Confirmation to the person who submitted the ticket. 2. Alert copy to the support inbox. Sent once each,
     * only after the ticket is committed. Mail failure is non-fatal: the ticket stays saved and the failure is
     * logged without the address.
     */
    private function sendCreatedMail(Ticket $ticket): void
    {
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
