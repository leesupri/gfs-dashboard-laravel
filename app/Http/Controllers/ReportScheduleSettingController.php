<?php

namespace App\Http\Controllers;

use App\Models\ReportEmailLog;
use App\Models\ReportSchedule;
use Carbon\Carbon;
use App\Services\ReportMailer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Scheduled report emails: several schedules, each with its own
 * recipients, reports, frequency, time and period.
 */
class ReportScheduleSettingController extends Controller
{
    public function index()
    {
        return view('settings.report-schedule.index', [
            'schedules' => ReportSchedule::orderBy('name')
                ->withCount(['logs as sent_30d' => fn ($q) => $q->where('status', 'sent')->where('created_at', '>=', now()->subDays(30))])
                ->withCount(['logs as failed_30d' => fn ($q) => $q->where('status', 'failed')->where('created_at', '>=', now()->subDays(30))])
                ->withCount(['logs as unknown_30d' => fn ($q) => $q->where('status', 'unknown')->where('created_at', '>=', now()->subDays(30))])
                ->get(),
            'reports'   => ReportMailer::REPORTS,
            'periods'   => ReportMailer::PERIODS,
        ]);
    }

    /** Every report email sent (scheduled and manual), newest first. */
    public function history(Request $request)
    {
        $filters = [
            'schedule' => (string) $request->query('schedule', ''),   // id | manual | ''
            'status'   => (string) $request->query('status', ''),     // sent | failed | unknown | ''
            'start'    => (string) $request->query('start', now()->subDays(30)->toDateString()),
            'end'      => (string) $request->query('end', now()->toDateString()),
            'q'        => trim((string) $request->query('q', '')),
        ];

        $logs = ReportEmailLog::query()
            ->when($filters['schedule'] === 'manual', fn ($q) => $q->where('source', 'manual'))
            ->when(ctype_digit($filters['schedule']), fn ($q) => $q->where('report_schedule_id', (int) $filters['schedule']))
            ->when(in_array($filters['status'], ['sent', 'failed', 'unknown'], true), fn ($q) => $q->where('status', $filters['status']))
            ->when($filters['start'] !== '', fn ($q) => $q->where('created_at', '>=', Carbon::parse($filters['start'])->startOfDay()))
            ->when($filters['end'] !== '', fn ($q) => $q->where('created_at', '<=', Carbon::parse($filters['end'])->endOfDay()))
            ->when($filters['q'] !== '', fn ($q) => $q->where('recipient', 'like', '%' . $filters['q'] . '%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('settings.report-schedule.history', [
            'logs'      => $logs,
            'filters'   => $filters,
            'schedules' => ReportSchedule::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function create()
    {
        return $this->form(new ReportSchedule([
            'enabled'   => true,
            'reports'   => [],
            'frequency' => 'daily',
            'send_time' => '07:00',
            'period'    => 'yesterday',
        ]));
    }

    public function store(Request $request)
    {
        $schedule = ReportSchedule::create($this->validated($request));

        return redirect()->route('settings.reportSchedule')->with('success', "Schedule \"{$schedule->name}\" created.");
    }

    public function edit(ReportSchedule $schedule)
    {
        return $this->form($schedule);
    }

    public function update(Request $request, ReportSchedule $schedule)
    {
        $schedule->update($this->validated($request));

        return redirect()->route('settings.reportSchedule')->with('success', "Schedule \"{$schedule->name}\" saved.");
    }

    public function destroy(ReportSchedule $schedule)
    {
        $schedule->delete();

        return redirect()->route('settings.reportSchedule')->with('success', "Schedule \"{$schedule->name}\" deleted.");
    }

    public function toggle(ReportSchedule $schedule)
    {
        $schedule->update(['enabled' => !$schedule->enabled]);

        return back()->with('success', "\"{$schedule->name}\" turned " . ($schedule->enabled ? 'on' : 'off') . '.');
    }

    /** Send this schedule right now (ignores on/off, day, time and "already sent today"). */
    public function run(ReportSchedule $schedule)
    {
        $exit   = Artisan::call('reports:email-scheduled', [
            '--id'    => $schedule->id,
            '--force' => true,
            '--by'    => app('currentStaffUser')->name ?? 'Staff',
        ]);
        $output = trim(Artisan::output());

        return back()->with($exit === 0 ? 'success' : 'error', $output ?: 'Done.');
    }

    /* ───────────────────────── helpers ───────────────────────── */

    private function form(ReportSchedule $schedule)
    {
        return view('settings.report-schedule.form', [
            'schedule'    => $schedule,
            'reports'     => ReportMailer::REPORTS,
            'periods'     => ReportMailer::PERIODS,
            'frequencies' => ReportSchedule::FREQUENCIES,
            'weekdays'    => ReportSchedule::WEEKDAYS,
        ]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name'       => ['required', 'string', 'max:100'],
            'enabled'    => ['nullable', 'boolean'],
            'reports'    => ['required', 'array', 'min:1'],
            'reports.*'  => ['string', Rule::in(array_keys(ReportMailer::REPORTS))],
            'recipients' => ['required', 'string', 'max:2000'],
            'frequency'  => ['required', Rule::in(array_keys(ReportSchedule::FREQUENCIES))],
            'weekday'    => ['nullable', 'required_if:frequency,weekly', 'integer', 'between:1,7'],
            'monthday'   => ['nullable', 'required_if:frequency,monthly', 'integer', 'between:1,28'],
            'send_time'  => ['required', 'date_format:H:i'],
            'period'     => ['required', Rule::in(array_keys(ReportMailer::PERIODS))],
            'note'       => ['nullable', 'string', 'max:1000'],
        ], [
            'reports.required'     => 'Choose at least one report.',
            'monthday.between'     => 'Day of month must be 1–28 (so it exists in every month).',
        ]);

        [$recipients, $invalid] = ReportMailer::parseRecipients($data['recipients']);
        if ($invalid) {
            throw ValidationException::withMessages(['recipients' => 'Not a valid email: ' . implode(', ', $invalid)]);
        }
        if (!$recipients) {
            throw ValidationException::withMessages(['recipients' => 'Enter at least one email address.']);
        }

        return [
            'name'       => trim($data['name']),
            'enabled'    => $request->boolean('enabled'),
            'reports'    => array_values(array_unique($data['reports'])),
            'recipients' => implode(', ', $recipients),
            'frequency'  => $data['frequency'],
            'day'        => match ($data['frequency']) {
                'weekly'  => (int) $data['weekday'],
                'monthly' => (int) $data['monthday'],
                default   => null,
            },
            'send_time'  => $data['send_time'],
            'period'     => $data['period'],
            'note'       => trim((string) ($data['note'] ?? '')) ?: null,
        ];
    }
}
