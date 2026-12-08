<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily Category Sales — moved unchanged from DailyCategoryController.
 * Used by the page (through the report cache) and by the Excel export (always live).
 */
class DailyCategoryReport
{
    public static function rows(Carbon $from, Carbon $to): Collection
    {
        return DB::connection('reports_mysql')
            ->table('v_order')
            ->whereBetween('date', [$from, $to])
            ->selectRaw("
                category,
                SUM(quantity)             AS qty,
                SUM(quantity * unitPrice) AS amount
            ")
            ->groupBy('category')
            ->havingRaw('SUM(quantity) <> 0')
            ->orderByDesc('amount')
            ->get();
    }

    /** Everything the page shows. */
    public static function page(Carbon $from, Carbon $to): array
    {
        $rows = self::rows($from, $to);

        return [
            'rows'        => $rows,
            'totalQty'    => $rows->sum('qty'),
            'totalAmount' => $rows->sum('amount'),
        ];
    }
}
