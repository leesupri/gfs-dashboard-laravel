<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\DailyHourReport;
use App\Services\Reports\ReportCacheManager;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DailyHourController extends Controller
{
    // Hours to show in the pivot (09:00 – 24:00 / midnight)
    private const HOURS = DailyHourReport::HOURS;

    public function index(Request $request, ReportCacheManager $cache)
    {
        $start  = $request->get('start', now()->toDateString());
        $end    = $request->get('end',   now()->toDateString());
        $export = $request->get('export', '');

        $from = Carbon::parse($start)->startOfDay();
        $to   = Carbon::parse($end)->endOfDay();

        // Excel export always calculates live.
        if ($export === 'csv') {
            return $this->export(DailyHourReport::rows($from, $to), $start, $end);
        }

        // Same DailyHourReport data, through the Smart Report Cache (config/report_cache.php).
        $report = $cache->fetch('daily-hour', ['from' => $from, 'to' => $to], app('currentStaffUser')?->id);

        return view('reports.daily-hour', $report->data + [
            'hours'     => self::HOURS,
            'start'     => $start,
            'end'       => $end,
            'cacheMeta' => $report->meta(),
        ]);
    }

    private function export($rows, string $start, string $end)
    {
        $hourLabels = array_map(fn($h) => str_pad($h, 2, '0', STR_PAD_LEFT) . ':00', self::HOURS);
        $headers    = array_merge(['Date', 'Sales Type'], $hourLabels, ['Total Qty', 'Total Amount']);

        $dataRows = $rows->map(function ($r) {
            $row = [
                $r->salesDate ? Carbon::parse($r->salesDate)->format('d M Y') : '',
                $r->salesType,
            ];
            foreach (self::HOURS as $h) {
                $row[] = (float) $r->{"h{$h}"};
            }
            $row[] = (float) $r->qty;
            $row[] = (float) $r->ttlPrice;
            return $row;
        })->toArray();

        return ExcelExport::download(
            "daily-hour_{$start}_to_{$end}.xlsx",
            'Daily Hour Date Sales',
            $headers,
            $dataRows,
            period: [$start, $end]
        );
    }
}
