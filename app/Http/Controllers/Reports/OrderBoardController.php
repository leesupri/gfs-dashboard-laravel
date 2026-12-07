<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class OrderBoardController extends Controller
{
    /** Bills per page: each bill is a card with its own table, so pages stay small. */
    private const PER_PAGE_OPTIONS = [10, 20, 50];
    private const PER_PAGE_DEFAULT = 20;

    public function index(Request $request)
    {
        $start = $request->query('start', now()->toDateString());
        $end   = $request->query('end', now()->toDateString());

        $invoice    = trim((string) $request->query('invoice', ''));
        $table      = trim((string) $request->query('table', ''));
        $station    = trim((string) $request->query('station', ''));     // createdAtHo / closedAt
        $department = trim((string) $request->query('department', ''));
        $category   = trim((string) $request->query('category', ''));
        $q          = trim((string) $request->query('q', ''));
        $perPage    = in_array((int) $request->query('per_page'), self::PER_PAGE_OPTIONS, true)
            ? (int) $request->query('per_page')
            : self::PER_PAGE_DEFAULT;

        // One filtered line query, used twice: once to page the bills, once to
        // load the lines of the bills on this page only. A bill therefore shows
        // exactly the lines (and totals) it showed before paging existed.
        $filtered = DB::connection('reports_mysql')->table('v_order_all')
            ->whereBetween('date', [
                $start . ' 00:00:00',
                $end . ' 23:59:59',
            ])
            ->when($invoice !== '', function ($query) use ($invoice) {
                $query->where('invoice_id', 'like', "%{$invoice}%");
            })
            ->when($table !== '', function ($query) use ($table) {
                $query->where('tableName', 'like', "%{$table}%");
            })
            ->when($station !== '', function ($query) use ($station) {
                $query->where(function ($w) use ($station) {
                    $w->where('createdAtHo', 'like', "%{$station}%")
                      ->orWhere('closedAt', 'like', "%{$station}%");
                });
            })
            ->when($department !== '', function ($query) use ($department) {
                $query->where('department', 'like', "%{$department}%");
            })
            ->when($category !== '', function ($query) use ($category) {
                $query->where('category', 'like', "%{$category}%");
            })
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($w) use ($q) {
                    $w->where('description', 'like', "%{$q}%")
                      ->orWhere('employee', 'like', "%{$q}%")
                      ->orWhere('closedBy', 'like', "%{$q}%")
                      ->orWhere('customer', 'like', "%{$q}%");
                });
            });

        // Bills, newest first: the same order the full list had (by each
        // bill's latest line, then invoice number).
        $bills = (clone $filtered)
            ->select('invoice_id')
            ->selectRaw('MAX(`date`) AS last_date')
            ->groupBy('invoice_id')
            ->orderByDesc('last_date')
            ->orderByDesc('invoice_id')
            ->paginate($perPage)
            ->withQueryString();

        $pageInvoices = collect($bills->items())->pluck('invoice_id')->all();
        // Lines without an invoice number form one bill (as the full list
        // grouped them); IN (…) never matches NULL, so ask for it separately.
        $invoiceIds  = array_values(array_filter($pageInvoices, fn ($id) => $id !== null));
        $withoutId   = count($invoiceIds) !== count($pageInvoices);

        $rows = empty($pageInvoices) ? collect() : (clone $filtered)
            ->select([
                'id',
                'invoice_id',
                'date',
                'salesType',
                'description',
                'quantity',
                'unitPrice',
                'unitCost',
                'category',
                'department',
                'employee',
                'discountAmount',
                'created',
                'closedBy',
                'closedTime',
                'closedAt',
                'createdAtHo',
                'tableName',
                'customer',
            ])
            ->where(function ($w) use ($invoiceIds, $withoutId) {
                if ($invoiceIds) $w->whereIn('invoice_id', $invoiceIds);
                if ($withoutId)  $w->orWhereNull('invoice_id');
            })
            ->orderByDesc('date')      // same line order as before paging: the first
            ->orderBy('created')       // line (latest) supplies the bill header fields
            ->orderBy('id')
            ->get()
            ->groupBy('invoice_id');

        // Keep the paged bill order (groupBy keys a NULL invoice as '').
        $rows = collect($pageInvoices)
            ->map(fn ($id) => $id ?? '')
            ->filter(fn ($key) => $rows->has($key))
            ->mapWithKeys(fn ($key) => [$key => $rows->get($key)]);

        $byBill = $rows->map(function ($items, $invoiceId) {
            $first = $items->first();

            $gross = $items->sum(function ($r) {
                return ((float) $r->quantity * (float) $r->unitPrice);
            });

            $discount = $items->sum(function ($r) {
                return (float) ($r->discountAmount ?? 0);
            });

            return (object) [
                'invoice_id'      => $invoiceId,
                'date'            => $first->date,
                'salesType'       => $first->salesType,
                'tableName'       => $first->tableName,
                'customer'        => $first->customer,
                'ordered_by'      => $first->employee,
                'ordered_at'      => $items->min('created'),
                'order_station'   => $first->createdAtHo,
                'closed_by'       => $first->closedBy,
                'closed_time'     => $first->closedTime,
                'close_station'   => $first->closedAt,
                'gross'           => $gross,
                'discount'        => $discount,
                'net'             => $gross - $discount,
                'item_count'      => $items->count(),
                'lines'           => $items,
            ];
        });

        return view('reports.order_board.index', [
            'title'      => 'Order Board',
            'active'     => 'reports-order-board',
            'byBill'     => $byBill,
            'bills'      => $bills,
            'perPage'    => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'start'      => $start,
            'end'        => $end,
            'invoice'    => $invoice,
            'table'      => $table,
            'station'    => $station,
            'department' => $department,
            'category'   => $category,
            'q'          => $q,
        ]);
    }
}