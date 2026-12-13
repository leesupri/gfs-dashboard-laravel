<?php

namespace App\Http\Controllers;

use App\Mail\Transport\MailFailureLog;
use App\Mail\DailyCostAlertMail;
use App\Models\AppSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

class CostAlertSettingController extends Controller
{
    /** Item threshold shown and used here when neither the setting nor ITEM_COST_THRESHOLD is set.
     *  Kept at 80 as before; the daily check (cost:check-daily) falls back to 95. */
    private const ITEM_THRESHOLD_FALLBACK = 80;

    public function index()
    {
        return view('settings.cost-alert.index', [
            'email'             => AppSetting::get('cost_alert_email', config('cost_alert.email')),
            'costThreshold'     => AppSetting::get('cost_threshold', config('cost_alert.threshold')),
            'itemCostThreshold' => AppSetting::get('item_cost_threshold', config('cost_alert.item_threshold') ?? self::ITEM_THRESHOLD_FALLBACK),
        ]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'cost_alert_email'    => ['nullable', 'string', 'max:500'],
            'cost_threshold'      => ['required', 'numeric', 'min:0', 'max:1000'],
            'item_cost_threshold' => ['required', 'numeric', 'min:0', 'max:1000'],
        ]);

        AppSetting::set('cost_alert_email', $request->string('cost_alert_email')->trim()->toString());
        AppSetting::set('cost_threshold', $request->cost_threshold);
        AppSetting::set('item_cost_threshold', $request->item_cost_threshold);

        return redirect()->route('settings.costAlert')->with('success', 'Cost alert settings updated.');
    }

    public function sendTest()
    {
        $recipients = array_values(array_filter(
            array_map('trim', explode(',', AppSetting::get('cost_alert_email', config('cost_alert.email'))))
        ));

        if (empty($recipients)) {
            return back()->with('error', 'No recipient email configured. Save an email address first.');
        }

        $threshold     = (float) AppSetting::get('cost_threshold', config('cost_alert.threshold'));
        $itemThreshold = (float) AppSetting::get('item_cost_threshold', config('cost_alert.item_threshold') ?? self::ITEM_THRESHOLD_FALLBACK);

        $summary = (object) ['revenue' => 1000000, 'cost' => 720000];
        $eod     = (object) ['closed' => now()->format('Y-m-d H:i:s')];
        $items   = new Collection([
            (object) [
                'department' => 'Kitchen',
                'category'   => 'Food',
                'description'=> 'Sample High-Cost Item',
                'qty'        => 10,
                'revenue'    => 100000,
                'cost'       => 90000,
                'costPct'    => 90.0,
            ],
        ]);

        $accepted = [];
        $problems = [];
        foreach ($recipients as $email) {
            try {
                Mail::to($email)->send(new DailyCostAlertMail(
                    date:          now(),
                    summary:       $summary,
                    costPct:       72.0,
                    threshold:     $threshold,
                    items:         $items,
                    itemThreshold: $itemThreshold,
                    eod:           $eod,
                ));
                $accepted[] = $email;
            } catch (\Throwable $e) {
                $problems[] = 'Test email ' . MailFailureLog::outcome($e) . " for {$email}: " . $e->getMessage();
            }
        }

        $done = $accepted ? 'Test email accepted by the mail service for ' . implode(', ', $accepted) . '. ' : '';
        if ($problems) {
            return back()->with('error', trim($done . implode(' ', $problems)));
        }

        return back()->with('success', trim($done) . ' Check that it arrived.');
    }

    public function runCheck(Request $request)
    {
        $request->validate([
            'check_date' => ['required', 'date'],
        ]);

        Artisan::call('cost:check-daily', [
            '--date'  => $request->check_date,
            '--force' => true,
        ]);

        $output = trim(Artisan::output());

        return back()->with('checkOutput', $output);
    }
}
