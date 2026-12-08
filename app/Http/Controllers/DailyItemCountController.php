<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\DailyItemCountReport;
use App\Services\Reports\ReportCacheManager;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DailyItemCountController extends Controller
{
    public function index(Request $request, ReportCacheManager $cache)
    {
        $start    = (string) ($request->get('start') ?? now()->toDateString());
        $end      = (string) ($request->get('end')   ?? now()->toDateString());
        $category = trim((string) $request->get('category', ''));
        $search   = trim((string) $request->get('q', ''));
        $export   = (string) $request->get('export', '');

        $from = Carbon::parse($start)->startOfDay();
        $to   = Carbon::parse($end)->endOfDay();

        // Excel export always calculates live.
        if ($export === 'csv') {
            $rows = DailyItemCountReport::rows($from, $to, $category, $search);

            return ExcelExport::download(
                "daily-item-count_{$start}_to_{$end}.xlsx",
                'Daily Item Count',
                ['Category', 'Item Name', 'Sales Qty', 'No-Sales Qty', 'Total'],
                $rows->map(fn($r) => [
                    $r->category,
                    $r->item_name,
                    (int) $r->sales_qty,
                    (int) $r->nosales_qty,
                    (int) $r->total_qty,
                ])->toArray(),
                period: [$from, $to]
            );
        }

        // Same DailyItemCountReport data, through the Smart Report Cache (config/report_cache.php).
        $report = $cache->fetch('daily-item-count', [
            'from' => $from, 'to' => $to, 'category' => $category, 'search' => $search,
        ], app('currentStaffUser')?->id);

        return view('reports.daily-item-count', $report->data + [
            'start'     => $start,
            'end'       => $end,
            'category'  => $category,
            'search'    => $search,
            'cacheMeta' => $report->meta(),
        ]);
    }
}
