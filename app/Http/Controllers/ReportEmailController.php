<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RestrictTodayReport;
use App\Services\ReportMailer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Manually email report exports: the "Email" button on each report page
 * and the dedicated Email Reports page both post to send().
 */
class ReportEmailController extends Controller
{
    private const MAX_RECIPIENTS = 20;
    private const MAX_DAYS       = 366;

    public function index(Request $request)
    {
        $staffUser = app('currentStaffUser');

        return view('reports.email.index', [
            'reports'    => ReportMailer::REPORTS,
            'allowed'    => ReportMailer::allowedFor($staffUser),
            'recipients' => old('recipients', $staffUser->email ?? ''),
            'start'      => old('start', $request->input('start', now()->subDay()->toDateString())),
            'end'        => old('end',   $request->input('end',   now()->subDay()->toDateString())),
            'selected'   => old('reports', (array) $request->input('reports', [])),
        ]);
    }

    public function send(Request $request, ReportMailer $mailer)
    {
        $staffUser = app('currentStaffUser');
        $allowed   = ReportMailer::allowedFor($staffUser);

        $data = $request->validate([
            'reports'    => ['required', 'array', 'min:1'],
            'reports.*'  => ['string', Rule::in($allowed)],
            'start'      => ['required', 'date'],
            'end'        => ['required', 'date', 'after_or_equal:start'],
            'recipients' => ['required', 'string', 'max:2000'],
            'note'       => ['nullable', 'string', 'max:1000'],
            'params'     => ['nullable', 'array'],
        ], [
            'reports.required' => 'Choose at least one report.',
            'reports.*.in'     => 'You do not have access to one of the selected reports.',
        ]);

        $from = Carbon::parse($data['start'])->startOfDay();
        $to   = Carbon::parse($data['end'])->endOfDay();

        if ($from->diffInDays($to) > self::MAX_DAYS) {
            throw ValidationException::withMessages(['end' => 'The date range can be at most ' . self::MAX_DAYS . ' days.']);
        }

        $anyDated = collect($data['reports'])->contains(fn ($k) => ReportMailer::REPORTS[$k]['dated']);
        if ($anyDated && RestrictTodayReport::isRestricted($staffUser, $from->toDateString(), $to->toDateString())) {
            throw ValidationException::withMessages(['end' => "Today's report is not available until the day is closed. Choose an end date up to yesterday."]);
        }

        [$recipients, $invalid] = ReportMailer::parseRecipients($data['recipients']);
        if ($invalid) {
            throw ValidationException::withMessages(['recipients' => 'Not a valid email: ' . implode(', ', $invalid)]);
        }
        if (!$recipients) {
            throw ValidationException::withMessages(['recipients' => 'Enter at least one email address.']);
        }
        if (count($recipients) > self::MAX_RECIPIENTS) {
            throw ValidationException::withMessages(['recipients' => 'At most ' . self::MAX_RECIPIENTS . ' recipients per send.']);
        }

        // Page filters (search, outlet, warehouse …) — scalar values only. For dated reports the form's
        // start/end win; params[start]/params[end] only matter for optional-date reports (Market List).
        $params = collect($data['params'] ?? [])
            ->except(['page', 'export'])
            ->filter(fn ($v) => is_scalar($v) && $v !== '')
            ->all();

        try {
            $result = $mailer->send(
                array_values(array_unique($data['reports'])),
                $from, $to, $recipients,
                $data['note'] ?? null,
                $params,
                $staffUser->name ?? null,
            );
        } catch (\Throwable $e) {
            report($e);
            return back()->withInput()->with('error', 'Could not create the report file: ' . $e->getMessage());
        }

        $unknown = $result['unknown'] ?? [];
        if (!$result['sent'] && !$unknown) {
            return back()->withInput()->with('error', 'Email could not be sent: ' . collect($result['failed'])->first());
        }

        $msg = $result['sent'] ? 'Report emailed to ' . implode(', ', $result['sent']) . ' (accepted by the mail service).' : '';
        if ($result['failed']) {
            $msg .= ' Failed for: ' . implode(', ', array_keys($result['failed'])) . ' (' . collect($result['failed'])->first() . ').';
        }
        if ($unknown) {
            $msg .= ' Outcome unknown for: ' . implode(', ', array_keys($unknown)) . '. It may have arrived: check with them before sending it again.';
        }

        return back()->with($result['failed'] || $unknown ? 'error' : 'success', trim($msg));
    }
}
