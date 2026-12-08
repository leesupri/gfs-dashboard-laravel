<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily Hour Sales — moved unchanged from DailyHourController.
 * Used by the page (through the report cache) and by the Excel export (always live).
 */
class DailyHourReport
{
    // Hours to show in the pivot (09:00 – 24:00 / midnight)
    public const HOURS = [9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,0];

    public static function rows(Carbon $from, Carbon $to): Collection
    {
        // Build pivot SELECT: one CASE per hour
        $hourCases = implode(",\n", array_map(fn($h) =>
            "SUM(CASE WHEN DATE_FORMAT(created,'%k') = {$h} THEN quantity ELSE 0 END) AS h{$h}",
            self::HOURS
        ));

        return DB::connection('reports_mysql')
            ->table('v_order')
            ->whereBetween('date', [$from, $to])
            ->selectRaw("
                DATE(date)                                                         AS salesDate,
                CASE WHEN salesType = 'DELIVERY' THEN 'Delivery' ELSE 'Dine & Tk.Away' END AS salesType,
                {$hourCases},
                SUM(quantity)              AS qty,
                SUM(quantity * unitPrice)  AS ttlPrice
            ")
            ->groupByRaw("
                DATE(date),
                CASE WHEN salesType = 'DELIVERY' THEN 'Delivery' ELSE 'Dine & Tk.Away' END
            ")
            ->havingRaw('SUM(quantity) <> 0')
            ->orderBy('salesDate')
            ->orderBy('salesType')
            ->get();
    }

    /** Everything the page shows. */
    public static function page(Carbon $from, Carbon $to): array
    {
        $rows = self::rows($from, $to);

        // Totals row
        $totals = ['qty' => 0, 'ttlPrice' => 0];
        foreach (self::HOURS as $h) {
            $totals["h{$h}"] = 0;
        }
        foreach ($rows as $r) {
            $totals['qty']      += $r->qty;
            $totals['ttlPrice'] += $r->ttlPrice;
            foreach (self::HOURS as $h) {
                $totals["h{$h}"] += $r->{"h{$h}"};
            }
        }

        return ['rows' => $rows, 'totals' => $totals];
    }
}
