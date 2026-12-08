<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\DailyCategoryReport;
use App\Services\Reports\ReportCacheManager;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DailyCategoryController extends Controller
{
    public function index(Request $request, ReportCacheManager $cache)
    {
        $start  = $request->get('start', now()->toDateString());
        $end    = $request->get('end',   now()->toDateString());
        $export = $request->get('export', '');

        $from = Carbon::parse($start)->startOfDay();
        $to   = Carbon::parse($end)->endOfDay();

        // Excel export always calculates live.
        if ($export === 'csv') {
            $rows = DailyCategoryReport::rows($from, $to);

            return ExcelExport::download(
                "daily-category_{$start}_to_{$end}.xlsx",
                'Daily Category Sales',
                ['Category', 'Qty', 'Amount'],
                $rows->map(fn($r) => [$r->category, (float)$r->qty, (float)$r->amount])->toArray(),
                period: [$from, $to]
            );
        }

        // Same DailyCategoryReport data, through the Smart Report Cache (config/report_cache.php).
        $report = $cache->fetch('daily-category', ['from' => $from, 'to' => $to], app('currentStaffUser')?->id);

        return view('reports.daily-category', $report->data + [
            'start'     => $start,
            'end'       => $end,
            'cacheMeta' => $report->meta(),
        ]);
    }
}
