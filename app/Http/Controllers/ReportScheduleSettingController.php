<?php

namespace App\Http\Controllers;

use App\Services\ReportMailer;
use App\Services\ReportSchedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportScheduleSettingController extends Controller
{
    public function index()
    {
        return view('settings.report-schedule.index', [
            'settings' => ReportSchedule::get(),
            'reports'  => ReportMailer::REPORTS,
            'periods'  => ReportMailer::PERIODS,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'enabled'    => ['nullable', 'boolean'],
            'reports'    => ['nullable', 'array'],
            'reports.*'  => ['string', Rule::in(array_keys(ReportMailer::REPORTS))],
            'recipients' => ['nullable', 'string', 'max:2000'],
            'time'       => ['required', 'date_format:H:i'],
            'period'     => ['required', Rule::in(array_keys(ReportMailer::PERIODS))],
            'note'       => ['nullable', 'string', 'max:1000'],
        ]);

        [$recipients, $invalid] = ReportMailer::parseRecipients($data['recipients'] ?? '');
        if ($invalid) {
            throw ValidationException::withMessages(['recipients' => 'Not a valid email: ' . implode(', ', $invalid)]);
        }

        $enabled = $request->boolean('enabled');
        if ($enabled && (empty($data['reports']) || !$recipients)) {
            throw ValidationException::withMessages([
                'enabled' => 'To turn on the daily email, choose at least one report and one recipient.',
            ]);
        }

        ReportSchedule::save([
            'enabled'    => $enabled,
            'reports'    => $data['reports'] ?? [],
            'recipients' => implode(', ', $recipients),
            'time'       => $data['time'],
            'period'     => $data['period'],
            'note'       => trim((string) ($data['note'] ?? '')),
        ]);

        return redirect()->route('settings.reportSchedule')->with('success', 'Scheduled report email settings saved.');
    }

    /** Send the configured reports right now (ignores on/off, time and "already sent"). */
    public function run()
    {
        $exit   = Artisan::call('reports:email-scheduled', ['--force' => true]);
        $output = trim(Artisan::output());

        return back()->with($exit === 0 ? 'success' : 'error', $output ?: 'Done.');
    }
}
