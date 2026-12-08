<?php

namespace App\Http\Controllers;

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

        return view('dashboard.index', $report->data + [
            'start'     => $start,
            'end'       => $end,
            'cacheMeta' => $report->meta(),
        ]);
    }
}
