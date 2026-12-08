<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Activity Log — moved unchanged from ReportController::activityLog().
 * Returns one page of rows plus the total, so the result can be cached; the controller
 * rebuilds the paginator (links, query string) for the current request.
 */
class ActivityLogReport
{
    public const PER_PAGE = 100;

    public static function page(Carbon $from, Carbon $to, string $q, string $employee, string $invoice, int $page): array
    {
        $rows = DB::connection('reports_mysql')->table('tbl_activity_logs as al')
            ->join('tbl_employees as e', 'al.employee_id', '=', 'e.id')
            ->leftJoin('tbl_sales as s', 'al.salesId', '=', 's.id')
            ->select([
                'al.date',
                'al.description',
                'al.salesId',
                's.invoice_id',
                'e.name as employee_name',
            ])
            ->whereBetween('al.date', [$from, $to])
            ->when($employee !== '', function ($query) use ($employee) {
                $query->where('e.name', 'like', '%' . $employee . '%');
            })
            ->when($invoice !== '', function ($query) use ($invoice) {
                $query->where('s.invoice_id', 'like', '%' . $invoice . '%');
            })
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('al.description', 'like', '%' . $q . '%')
                        ->orWhere('e.name', 'like', '%' . $q . '%')
                        ->orWhere('al.salesId', 'like', '%' . $q . '%')
                        ->orWhere('s.invoice_id', 'like', '%' . $q . '%');
                });
            })
            ->orderBy('al.date')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);

        $summary = DB::connection('reports_mysql')->table('tbl_activity_logs as al')
            ->join('tbl_employees as e', 'al.employee_id', '=', 'e.id')
            ->leftJoin('tbl_sales as s', 'al.salesId', '=', 's.id')
            ->whereBetween('al.date', [$from, $to])
            ->when($employee !== '', function ($query) use ($employee) {
                $query->where('e.name', 'like', '%' . $employee . '%');
            })
            ->when($invoice !== '', function ($query) use ($invoice) {
                $query->where('s.invoice_id', 'like', '%' . $invoice . '%');
            })
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('al.description', 'like', '%' . $q . '%')
                        ->orWhere('e.name', 'like', '%' . $q . '%')
                        ->orWhere('al.salesId', 'like', '%' . $q . '%')
                        ->orWhere('s.invoice_id', 'like', '%' . $q . '%');
                });
            })
            ->selectRaw('COUNT(*) as total_logs')
            ->first();

        return [
            'items'   => $rows->getCollection(),
            'total'   => $rows->total(),
            'summary' => $summary,
        ];
    }
}
