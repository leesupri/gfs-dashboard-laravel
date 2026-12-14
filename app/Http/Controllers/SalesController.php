<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Http\Middleware\RestrictTodayReport;
use App\Services\Reports\QuinosSql;
use App\Services\Reports\SalesPayments;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sales: one row per closed, non-void bill (tbl_sales, as in the Quinos JRXML), with
 * its payments summarised as a bucket (CASH / QRIS / EDC / OTHER / MIXED), the
 * method names and the paid total.
 *
 * Payments are the bill's own effective payment lines (SalesPayments): received
 * minus change, voided payments left out, one amount per line. Before v1.1.2 the
 * paid total was the bill total repeated once per payment line; see
 * docs/report-performance.md, "Payments".
 */
class SalesController extends Controller
{
    private const PAGE_SIZE = 16;

    /* =========================
     *  INDEX
     * ========================= */
    public function index(Request $request)
    {
        // Default to TODAY
        $start = $request->query('start', now()->toDateString());
        $end   = $request->query('end', now()->toDateString());

        $q = trim((string) $request->query('q', ''));
        $outlet = trim((string) $request->query('outlet', ''));
        $paymentType = strtolower(trim((string) $request->query('payment_type', '')));
        $sort = $request->query('sort', 'datetime_desc');

        $from = $start . ' 00:00:00';
        $to   = $end . ' 23:59:59';

        /* KPI (tbl_sales only): every bill of the period, whatever the other filters. */
        $kpi = $this->bills($from, $to)
            ->selectRaw("
                COUNT(*) trxCount,
                COALESCE(SUM(s.total),0) grossSales,
                COALESCE(SUM(s.subtotal),0) subtotalTotal,
                COALESCE(SUM(s.discountAmount),0) discountTotal,
                COALESCE(SUM(s.serviceChargeAmount),0) serviceTotal,
                COALESCE(SUM(s.tax1Amount + s.tax2Amount + s.tax3Amount),0) taxTotal
            ")
            ->first();

        $paymentBreakdown = $this->paymentBreakdown($from, $to);

        /* LIST */
        if ($q === '' && $paymentType === '') {
            // No filter needs the payments: page the bills first, then read the
            // payments of the bills on this page only.
            $bills = $this->bills($from, $to);
            $this->filterOutlet($bills, $outlet);
            $this->sort($bills, $sort, 's.date', 's.total', 's.invoice_id', 's.id');

            $rows = $bills->select('s.id')
                ->selectRaw($this->listColumns('s', 's.tax1Amount + s.tax2Amount + s.tax3Amount'))
                ->paginate(self::PAGE_SIZE)
                ->withQueryString();

            $ids = $rows->getCollection()->pluck('id')->all();
            $payments = $ids === [] ? collect() : $this->withPayments(
                $this->db()->table('tbl_sales as s')->whereIn('s.id', $ids)
            )->get()->keyBy('sales_id');

            $rows->setCollection($rows->getCollection()->map(function ($r) use ($payments) {
                $p = $payments->get($r->id);
                unset($r->id);
                $r->paymentBucket = $p?->paymentBucket ?? 'OTHER';
                $r->paymentMethod = $p?->paymentMethod ?? '-';
                $r->paid_total    = (float) ($p?->paid_total ?? 0.0);
                return $r;
            }));
        } else {
            $list = $this->db()->query()->fromSub($this->withPayments($this->billsWithOutlet($from, $to, $outlet)), 'b');
            $this->filterPayments($list, $q, $paymentType);
            $this->sort($list, $sort, 'b.date', 'b.total', 'b.invoice_id', 'b.sales_id');

            $rows = $list
                ->selectRaw($this->listColumns('b', 'b.taxAmount'))
                ->selectRaw("
                    COALESCE(b.paymentBucket,'OTHER') AS paymentBucket,
                    COALESCE(b.paymentMethod,'-') AS paymentMethod,
                    COALESCE(b.paid_total,0) AS paid_total
                ")
                ->paginate(self::PAGE_SIZE)
                ->withQueryString();
        }

        /* UI FIELDS */
        $rows->getCollection()->transform(function ($r) {
            $r->cashier = $r->cashierName ?: '-';
            $r->paid_total = (float) $r->paid_total;
            return $r;
        });

        return view('sales.index', compact('rows', 'kpi', 'paymentBreakdown'))->with('filters', [
            'q' => $q,
            'start' => $start,
            'end' => $end,
            'outlet' => $outlet,
            'payment_type' => $paymentType,
            'sort' => $sort,
        ]);
    }

    /* =========================
     *  SHOW: /sales/{invoiceId}
     * ========================= */

    /**
     * The invoice page (resources/views/sales/receipt.blade.php): the receipt popup's
     * data as a printable page. 404 when no bill has this invoice number, 403 when the
     * user may not see that day yet.
     */
    public function show(string $invoiceId)
    {
        $sale = $this->invoiceHeader($invoiceId);
        abort_if(!$sale, 404, 'Invoice not found.');
        abort_if(self::restricted($sale->date), 403, "Today's sales are not available until the day is closed.");

        return view('sales.receipt', $this->receiptData($sale));
    }

    /* =========================
     *  RECEIPT (JRXML-CORRECT)
     * ========================= */
    public function receipt($invoice_id)
    {
        $sale = $this->invoiceHeader((string) $invoice_id);

        if (!$sale) {
            return response()->json([
                'message' => 'Invoice not found'
            ], 404);
        }
        if (self::restricted($sale->date)) {
            return response()->json([
                'message' => "Today's sales are not available until the day is closed."
            ], 403);
        }

        return response()->json($this->receiptData($sale));
    }

    /**
     * Header, item lines and effective payments of one bill (from invoiceHeader), with
     * paid total, bill total, Diff (paid - total) and balanced / outstanding / overpaid.
     */
    private function receiptData(object $sale): array
    {
        $db = $this->db();
        $salesId = (int) $sale->sales_id;
        unset($sale->sales_id);

        $items = self::invoiceItems($db, (int) $sale->invoice_id);
        $payments = SalesPayments::forBill($db, $salesId);

        $paidTotal = round((float) $payments->sum('amount'), 2);
        $billTotal = round((float) $sale->total, 2);
        $balance = SalesPayments::balance($paidTotal, $billTotal);

        return [
            'invoice_id' => (int) $sale->invoice_id,
            'sale' => $sale,
            'items' => $items,
            'payments' => $payments,
            'paid_total' => $paidTotal,
            'bill_total' => $billTotal,
            'diff' => $balance['diff'],
            'balance' => $balance['status'],
        ];
    }

    /**
     * The item lines of one invoice for the receipt popup and the printed receipt: the
     * v_order_index rows of the invoice, spelled out on the base tables like the other
     * sales queries (same rows; the view was quick for one invoice too).
     */
    public static function invoiceItems(ConnectionInterface $db, int $invoiceId): Collection
    {
        $qty = '(sl.quantity - sl.voidQuantity)';
        return $db->table('tbl_sales as s')
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->join('tbl_items as item', 'item.id', '=', 'sl.item_id')
            ->join('tbl_categories as cat', 'cat.id', '=', 'item.category_id')
            ->join('tbl_departments as dept', 'dept.id', '=', 'cat.department_id')
            ->join('tbl_employees as emp', 'emp.id', '=', 'sl.employee_id')
            ->where('s.invoice_id', $invoiceId)
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0)
            ->where('sl.quantity', '>', 0)
            ->where(fn ($w) => $w->where('sl.unitPrice', '>', 0)->orWhere('item.noReport', 0))
            ->selectRaw(QuinosSql::straight($db) . "
                sl.id, s.invoice_id, sl.created, s.type AS salesType,
                sl.description, $qty AS quantity, sl.unitPrice,
                sl.discountAmount, dept.name AS department, cat.name AS category
            ")
            ->whereRaw("COALESCE(NULLIF(TRIM(sl.description),''),'') <> ''") // must have description
            ->where(function ($w) use ($qty) {
                $w->whereRaw("$qty <> 0")
                  ->orWhere('sl.unitPrice', '!=', 0)
                  ->orWhere('sl.discountAmount', '!=', 0)

                  // keep modifiers even if 0 price/qty
                  ->orWhereRaw("UPPER(COALESCE(cat.name,'')) = 'MODIFIER'")
                  ->orWhereRaw("UPPER(COALESCE(dept.name,'')) = 'MODIFIER'")

                  // keep "note-style" rows your UI groups as modifiers
                  ->orWhereRaw("SUBSTR(TRIM(sl.description),1,1) IN ('~','-')");
            })
            ->orderBy('sl.created')
            ->orderBy('sl.id')
            ->get();
    }

    /**
     * Header of the bill with this invoice number (digits only, no leading zeros:
     * "007" or "" never matches invoice 7 or a bill without an invoice number), or
     * null. Same columns and void-check rule as before.
     */
    private function invoiceHeader(string $invoiceId): ?object
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/', $invoiceId) || (string) (int) $invoiceId !== $invoiceId) {
            return null;
        }

        return $this->db()->table('tbl_sales as s')
            ->leftJoin('tbl_employees as e', 's.closedBy_id', '=', 'e.id')
            ->leftJoin('tbl_customers as c', 's.customer_id', '=', 'c.id')
            ->where('s.invoice_id', (int) $invoiceId)
            ->where('s.voidCheck', '!=', 1)
            ->selectRaw("
                s.invoice_id,
                s.date,
                s.closedTime,
                s.tableName,
                s.type,
                s.pax,
                s.subtotal,
                s.discountAmount,
                s.serviceChargeAmount,
                (s.tax1Amount + s.tax2Amount + s.tax3Amount) AS tax1Amount,
                s.total,
                s.printCount,
                e.name AS cashier,
                c.name AS member,
                s.id AS sales_id
            ")
            ->first();
    }

    /**
     * The "today" restriction for one bill: true when the signed-in staff user may not
     * see the bill's business day yet (RestrictTodayReport). Invoice links carry no
     * period, so the middleware alone cannot tell which day they show.
     */
    public static function restricted(?string $billDate): bool
    {
        $day = substr((string) $billDate, 0, 10);
        $staffUser = app()->has('currentStaffUser') ? app('currentStaffUser') : null;

        return $day !== '' && RestrictTodayReport::isRestricted($staffUser, $day, $day);
    }

    /* =========================
     *  EXCEL EXPORT
     * ========================= */
    public function export(Request $request)
    {
        $base = $this->buildSalesQuery($request);

        $headers = [
            'Invoice ID', 'Date', 'Closed Time', 'Table', 'Cashier',
            'Payment Bucket', 'Payment Method',
            'Subtotal', 'Discount', 'Service', 'Tax', 'Total',
            'Paid Total', 'Diff',
        ];

        $dataRows = [];
        foreach ($base->cursor() as $r) {
            $dataRows[] = [
                $r->invoice_id,
                $r->date,
                $r->closedTime,
                $r->tableName,
                $r->cashierName,
                $r->paymentBucket,
                $r->paymentMethod,
                (float) $r->subtotal,
                (float) $r->discountAmount,
                (float) $r->serviceChargeAmount,
                (float) $r->taxAmount,
                (float) $r->total,
                (float) $r->paid_total,
                SalesPayments::balance((float) $r->paid_total, (float) $r->total)['diff'],
            ];
        }

        return ExcelExport::download(
            'sales_transactions_' . date('Ymd_His') . '.xlsx',
            'Sales Transactions',
            $headers,
            $dataRows,
            period: [$request->query('start') ?: now()->toDateString(), $request->query('end') ?: now()->toDateString()]
        );
    }

    /* =========================
     *  QUERIES
     * ========================= */

    /** Export rows: every matching bill with its payment summary, in the page's order. */
    private function buildSalesQuery(Request $request): Builder
    {
        $q = trim((string) $request->query('q', ''));
        $start = (string) $request->query('start', now()->toDateString());
        $end   = (string) $request->query('end', now()->toDateString());
        $outlet = trim((string) $request->query('outlet', ''));
        $paymentType = strtolower(trim((string) $request->query('payment_type', '')));
        $sort = (string) $request->query('sort', 'datetime_desc');

        // Date filter (s.date like JRXML); an empty start or end leaves that side open.
        $bills = $this->bills($start ? $start . ' 00:00:00' : null, $end ? $end . ' 23:59:59' : null);
        $this->filterOutlet($bills, $outlet);

        $base = $this->db()->query()->fromSub($this->withPayments($bills), 'b')
            ->selectRaw("
                b.invoice_id,
                b.date,
                b.closedTime,
                b.tableName,
                b.cashierName,
                b.subtotal,
                b.discountAmount,
                b.serviceChargeAmount,
                b.taxAmount,
                b.total,
                COALESCE(b.paid_total, 0) AS paid_total,
                COALESCE(b.paymentBucket, 'OTHER') AS paymentBucket,
                COALESCE(b.paymentMethod, '-') AS paymentMethod
            ");

        $this->filterPayments($base, $q, $paymentType);
        $this->sort($base, $sort, 'b.date', 'b.total', 'b.invoice_id', 'b.sales_id');

        return $base;
    }

    private function db(): ConnectionInterface
    {
        return DB::connection('reports_mysql');
    }

    /**
     * Closed, non-void bills (tbl_sales s) with `date` between $from and $to
     * ('Y-m-d H:i:s' strings; null = open). The month index (dateIndex, yyyymm of
     * date) is added as an extra bound when the dates are plain calendar dates, so
     * MySQL can skip the other months: tbl_sales.date itself has no index.
     */
    private function bills(?string $from, ?string $to): Builder
    {
        $q = $this->db()->table('tbl_sales as s')
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0);

        $month = fn (?string $v) => $v !== null && preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2}) /', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            ? (int) $m[1] * 100 + (int) $m[2]
            : null;

        if ($from !== null && $to !== null) {
            [$fromMonth, $toMonth] = [$month($from), $month($to)];
            if ($fromMonth !== null && $toMonth !== null) {
                $q->whereBetween('s.dateIndex', [$fromMonth, $toMonth]);
            }
            return $q->whereBetween('s.date', [$from, $to]);
        }

        if ($from !== null) {
            if (($fromMonth = $month($from)) !== null) {
                $q->where('s.dateIndex', '>=', $fromMonth);
            }
            $q->where('s.date', '>=', $from);
        }
        if ($to !== null) {
            if (($toMonth = $month($to)) !== null) {
                $q->where('s.dateIndex', '<=', $toMonth);
            }
            $q->where('s.date', '<=', $to);
        }

        return $q;
    }

    private function billsWithOutlet(string $from, string $to, string $outlet): Builder
    {
        $bills = $this->bills($from, $to);
        $this->filterOutlet($bills, $outlet);

        return $bills;
    }

    /**
     * The payment cards: for each bucket, the amount its payment lines paid and the
     * number of bills that used it. A bill paid with cash and a card adds its cash
     * line to CASH and its card line to EDC (and counts once in each); a bill without
     * payments counts under OTHER with nothing paid, as the list shows it. The four
     * amounts add up to the paid total of the period.
     *
     * @return array<string, array{trxCount: int, amountTotal: float}>
     */
    private function paymentBreakdown(string $from, string $to): array
    {
        $rows = SalesPayments::leftJoinActive($this->bills($from, $to))
            ->selectRaw("
                CASE WHEN pl.id IS NULL THEN 'OTHER' ELSE " . SalesPayments::BUCKET . ' END AS bucket,
                COUNT(DISTINCT s.id) AS trxCount,
                COALESCE(SUM' . SalesPayments::AMOUNT . ', 0) AS amountTotal
            ')
            ->groupBy('bucket')
            ->get()
            ->keyBy('bucket');

        $breakdown = [];
        foreach (['CASH', 'EDC', 'QRIS', 'OTHER'] as $bucket) {
            $r = $rows->get($bucket);
            $breakdown[$bucket] = [
                'trxCount' => (int) ($r->trxCount ?? 0),
                'amountTotal' => round((float) ($r->amountTotal ?? 0), 2),
            ];
        }

        return $breakdown;
    }

    /**
     * The given bills (tbl_sales s), one row each, with their payment summary:
     * paid_total = what the active payment lines paid (0 without payments),
     * paymentBucket = the bucket of those lines, MIXED for several, OTHER for none,
     * paymentMethod = their method names (NULL for none).
     */
    private function withPayments(Builder $bills): Builder
    {
        $db = $this->db();
        $columns = ['s.id', 's.invoice_id', 's.date', 's.closedTime', 's.tableName', 's.cashierName',
                    's.subtotal', 's.discountAmount', 's.serviceChargeAmount',
                    's.tax1Amount', 's.tax2Amount', 's.tax3Amount', 's.total'];

        return SalesPayments::leftJoinActive($bills)
            ->selectRaw(QuinosSql::straight($db) . '
                s.id AS sales_id, s.invoice_id, s.date, s.closedTime, s.tableName, s.cashierName,
                s.subtotal, s.discountAmount, s.serviceChargeAmount,
                (s.tax1Amount + s.tax2Amount + s.tax3Amount) AS taxAmount,
                s.total,
                ROUND(COALESCE(SUM' . SalesPayments::AMOUNT . ', 0), 2) AS paid_total,
                CASE
                  WHEN COUNT(pl.id) = 0 THEN \'OTHER\'
                  WHEN COUNT(DISTINCT ' . SalesPayments::BUCKET . ') = 1 THEN MAX(' . SalesPayments::BUCKET . ")
                  ELSE 'MIXED'
                END AS paymentBucket,
                " . QuinosSql::groupConcatDistinct($db, SalesPayments::METHOD) . ' AS paymentMethod
            ')
            ->groupBy($columns);
    }

    /** Columns of a list row, in the v1.1.1 order. */
    private function listColumns(string $a, string $tax): string
    {
        return "
            $a.invoice_id,
            $a.date AS created,
            $a.closedTime,
            $a.tableName,
            $a.subtotal,
            $a.discountAmount,
            $a.serviceChargeAmount,
            ($tax) AS tax1Amount,
            $a.total,
            $a.cashierName
        ";
    }

    private function filterOutlet(Builder $bills, string $outlet): void
    {
        if (!$outlet) {
            return;
        }

        $o = strtoupper($outlet);
        if ($o === 'HALL') $bills->where('s.tableName', 'like', 'HALL%');
        elseif ($o === 'BALKON') $bills->where('s.tableName', 'like', 'Balkon%');
        elseif ($o === 'VIP') $bills->where('s.tableName', 'like', 'VIP%');
        elseif ($o === 'OTHER') {
            $bills->where(function ($w) {
                $w->whereNull('s.tableName')
                  ->orWhere('s.tableName', '')
                  ->orWhere(function ($w2) {
                      $w2->where('s.tableName', 'not like', 'HALL%')
                         ->where('s.tableName', 'not like', 'Balkon%')
                         ->where('s.tableName', 'not like', 'VIP%');
                  });
            });
        }
    }

    /** Search and payment filters on the bills-with-payments table b. */
    private function filterPayments(Builder $list, string $q, string $paymentType): void
    {
        if ($q) {
            $list->where(function ($w) use ($q) {
                $w->where('b.invoice_id', 'like', "%{$q}%")
                  ->orWhere('b.tableName', 'like', "%{$q}%")
                  ->orWhere('b.cashierName', 'like', "%{$q}%")
                  ->orWhere('b.paymentMethod', 'like', "%{$q}%");
            });
        }

        if ($paymentType) {
            if ($paymentType === 'cash') $list->where('b.paymentBucket', 'CASH');
            elseif ($paymentType === 'qris') $list->where('b.paymentBucket', 'QRIS');
            elseif ($paymentType === 'edc') $list->where('b.paymentBucket', 'EDC');
            elseif ($paymentType === 'other') $list->whereIn('b.paymentBucket', ['OTHER', 'MIXED']);
        }
    }

    /**
     * Sort as in v1.1.1, then by bill id: bills with the same time (or total) and no
     * invoice number keep one fixed order, so no bill shows on two pages.
     */
    private function sort(Builder $q, string $sort, string $date, string $total, string $invoice, string $id): void
    {
        if ($sort === 'datetime_asc') {
            $q->orderBy($date, 'asc')->orderBy($invoice, 'asc')->orderBy($id, 'asc');
        } elseif ($sort === 'total_desc') {
            $q->orderBy($total, 'desc')->orderBy($invoice, 'desc')->orderBy($id, 'desc');
        } elseif ($sort === 'total_asc') {
            $q->orderBy($total, 'asc')->orderBy($invoice, 'asc')->orderBy($id, 'asc');
        } else {
            $q->orderBy($date, 'desc')->orderBy($invoice, 'desc')->orderBy($id, 'desc');
        }
    }
}
