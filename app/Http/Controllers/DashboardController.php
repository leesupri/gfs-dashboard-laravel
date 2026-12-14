<?php

namespace App\Http\Controllers;

use App\Services\DashboardReport;
use App\Services\Reports\ReportCacheManager;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function index(Request $request, ReportCacheManager $cache)
    {
        $start  = $request->query('start', now()->toDateString());
        $end    = $request->query('end',   now()->toDateString());
        $from   = Carbon::parse($start)->startOfDay();
        $to     = Carbon::parse($end)->endOfDay();

        // Figures come from App\Services\DashboardReport, through the Smart Report Cache
        // (config/report_cache.php "dashboard"); with caching off they are calculated live.
        $report = $cache->fetch('dashboard', ['from' => $from, 'to' => $to], app('currentStaffUser')?->id);

        // Derived on each request from the (cached) figures, so cached data needs no change.
        $data = $report->data;

        return view('dashboard.index', $data + [
            'start'       => $start,
            'end'         => $end,
            'cacheMeta'   => $report->meta(),
            'salesPerDay' => DashboardReport::salesPerDay((float) ($data['kpi']->total ?? 0), $from, $to, now()),
            'hourlyShown' => DashboardReport::activeHours($data['hourlySales'] ?? []),
        ]);
    }
}
