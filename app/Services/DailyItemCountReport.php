<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily Item Count — moved unchanged from DailyItemCountController.
 * Used by the page (through the report cache) and by the Excel export (always live).
 */
class DailyItemCountReport
{
    public static function rows(Carbon $from, Carbon $to, string $category, string $search): Collection
    {
        $query = DB::connection('reports_mysql')
            ->table('tbl_sales_lines as sl')
            ->join('tbl_sales as s',        'sl.sales_id',   '=', 's.id')
            ->join('tbl_items as i',        'sl.item_id',    '=', 'i.id')
            ->join('tbl_categories as c',   'i.category_id', '=', 'c.id')
            ->whereBetween('s.date', [$from, $to])
            ->where('s.voidCheck', 0)
            ->selectRaw('
                c.name  AS category,
                i.name  AS item_name,
                SUM(CASE WHEN s.invoice_id IS NOT NULL THEN sl.quantity ELSE 0 END) AS sales_qty,
                SUM(CASE WHEN s.invoice_id IS NULL     THEN sl.quantity ELSE 0 END) AS nosales_qty,
                SUM(sl.quantity)                                                     AS total_qty
            ')
            ->groupBy('c.name', 'i.id', 'i.name')
            ->havingRaw('SUM(sl.quantity) > 0')
            ->orderBy('c.name')
            ->orderBy('i.name');

        if ($category !== '') {
            $query->where('c.name', $category);
        }

        if ($search !== '') {
            $query->where('i.name', 'like', "%{$search}%");
        }

        return $query->get();
    }

    public static function categories(): Collection
    {
        return DB::connection('reports_mysql')
            ->table('tbl_categories')
            ->orderBy('name')
            ->pluck('name');
    }

    /** Everything the page shows. */
    public static function page(Carbon $from, Carbon $to, string $category, string $search): array
    {
        $rows = self::rows($from, $to, $category, $search);

        return [
            'rows'         => $rows,
            'categories'   => self::categories(),
            'totalSales'   => $rows->sum('sales_qty'),
            'totalNoSales' => $rows->sum('nosales_qty'),
            'totalAll'     => $rows->sum('total_qty'),
            'itemCount'    => $rows->count(),
        ];
    }
}
