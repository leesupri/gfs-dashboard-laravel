<?php

namespace App\Http\Controllers;

use App\Services\ActivityLogReport;
use App\Services\Reports\ReportCacheManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

class ReportController extends Controller
{
    public function activityLog(Request $request, ReportCacheManager $cache)
    {
        $start    = $request->get('start', now()->toDateString());
        $end      = $request->get('end', now()->toDateString());
        $q        = trim((string) $request->get('q', ''));
        $employee = trim((string) $request->get('employee', ''));
        $invoice  = trim((string) $request->get('invoice', ''));

        $from = Carbon::parse($start)->startOfDay();
        $to   = Carbon::parse($end)->endOfDay();
        $page = Paginator::resolveCurrentPage();

        // Same ActivityLogReport data (one page of 100 rows), through the Smart Report Cache.
        $report = $cache->fetch('activity-log', [
            'from' => $from, 'to' => $to, 'q' => $q, 'employee' => $employee, 'invoice' => $invoice, 'page' => $page,
        ], app('currentStaffUser')?->id);

        // Rebuilt exactly as ->paginate(100)->withQueryString() builds it.
        $rows = (new LengthAwarePaginator(
            $report->data['items'],
            $report->data['total'],
            ActivityLogReport::PER_PAGE,
            $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        ))->withQueryString();

        return view('reports.activity-log', [
            'title'     => 'Activity Log Report',
            'rows'      => $rows,
            'start'     => $start,
            'end'       => $end,
            'q'         => $q,
            'employee'  => $employee,
            'invoice'   => $invoice,
            'summary'   => $report->data['summary'],
            'cacheMeta' => $report->meta(),
        ]);
    }
}
