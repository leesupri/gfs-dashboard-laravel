<?php

namespace App\Services;

use App\Services\Reports\QuinosSql;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Summary Sales report — mirrors the sections of the Quinos POS
 * SummarySalesReport so the web page, Excel export and print view
 * all read the same numbers.
 *
 * tbl_sales_lines.type: 1 = item, 2 = discount, 3 = payment.
 *
 * Each section reads the same rows as the Quinos view (and Quinos subreport) it
 * mirrors, but from the base tables: v_sales_index, v_order_index, v_payment_index,
 * v_discount_index, v_void_order_index and v_nosales are spelled out below with
 * the same inner joins and WHERE conditions. The views' LEFT JOINs to
 * tbl_customers and tbl_employees (and v_order_index's to its discount line)
 * are left out where no column of theirs is read: a LEFT JOIN on a primary key
 * cannot add or remove rows. Reasons and measurements: docs/report-performance.md.
 */
class SummarySalesReport
{
    private ConnectionInterface $db;

    /** Item totals of the period, read once by orderItems(). */
    private ?Collection $orderItems = null;

    public function __construct(private Carbon $from, private Carbon $to)
    {
        $this->db = DB::connection('reports_mysql');
    }

    public static function forRange(Carbon $from, Carbon $to): self
    {
        return new self($from, $to);
    }

    /** Every section, keyed by name. */
    public function all(): array
    {
        return [
            'summary'             => $this->summaryTotals(),
            'startEnd'            => $this->startEndTransaction(),
            'salesTypes'          => $this->salesTypes(),
            'shifts'              => $this->shifts(),
            'payments'            => $this->payments(),
            'cashiers'            => $this->cashiers(),
            'department'          => $this->departments(),
            'category'            => $this->categories(),
            'discounts'           => $this->discounts(),
            'discountDepartments' => $this->discountDepartments(),
            'voids'               => $this->voids(),
            'voidChecks'          => $this->voidChecks(),
            'voidPayments'        => $this->voidPayments(),
            'noSales'             => $this->noSales(),
            'noSalesCost'         => $this->noSalesCost(),
            'profit'              => $this->profit(),
            'stats'               => $this->visitorStats(),
            'outstanding'         => $this->outstandingInvoices(),
            'downPayments'        => $this->downPayments(),
            'arPayments'          => $this->arPayments(),
            'arPaymentDetails'    => $this->arPaymentDetails(),
            'arCharges'           => $this->arCharges(),
            'outstandingAr'       => $this->outstandingAr(),
            'monthToDate'         => $this->monthToDate(),
            'sectionRevenue'      => $this->sectionRevenue(),
            'itemsPerCategory'    => $this->itemsPerCategory(),
        ];
    }

    /* ───────────────────────── Sales totals ───────────────────────── */

    public function summaryTotals(): object
    {
        return $this->inRange($this->db->table('tbl_sales'), 'tbl_sales')
            ->whereNotNull('invoice_id')
            ->where('closed', 1)
            ->where('voidCheck', 0)
            ->selectRaw('
                COALESCE(SUM(subtotal),0)                           subtotal,
                COALESCE(SUM(discountAmount),0)                     discount,
                COALESCE(SUM(serviceChargeAmount),0)                service,
                COALESCE(SUM(tax1Amount + tax2Amount + tax3Amount),0) tax,
                COALESCE(SUM(roundingAmount),0)                     rounding,
                COALESCE(SUM(deliveryCharge),0)                     delivery,
                COALESCE(SUM(extraCharge),0)                        extra,
                COALESCE(SUM(total),0)                              total,
                COALESCE(SUM(pax),0)                                pax,
                COUNT(*)                                            trxCount
            ')
            ->first();
    }

    /** First and last invoice in the range (generateStartEndTransaction). */
    public function startEndTransaction(): object
    {
        $range = $this->inRange($this->db->table('tbl_sales'), 'tbl_sales')
            ->whereNotNull('invoice_id')
            ->where('closed', 1)
            ->selectRaw('MIN(invoice_id) first_id, MAX(invoice_id) last_id')
            ->first();

        $rows = collect();
        if ($range && $range->first_id !== null) {
            $rows = $this->db->table('tbl_sales')
                ->whereIn('invoice_id', [$range->first_id, $range->last_id])
                ->select('invoice_id', 'closedTime', 'total')
                ->get()
                ->keyBy('invoice_id');
        }

        return (object) [
            'first' => $range?->first_id !== null ? $rows->get($range->first_id) : null,
            'last'  => $range?->last_id  !== null ? $rows->get($range->last_id)  : null,
        ];
    }

    /** Sales grouped by order type: dine in / take away / delivery … (loadSales). */
    public function salesTypes(): Collection
    {
        $rows = $this->salesIndex()
            ->selectRaw($this->straight() . "
                COALESCE(NULLIF(s.type,''),'-')                          type,
                COUNT(*)                                                 qty,
                COALESCE(SUM(s.pax),0)                                   pax,
                COALESCE(SUM(s.subtotal),0)                              subtotal,
                COALESCE(SUM(s.discountAmount),0)                        discount,
                COALESCE(SUM(s.serviceChargeAmount),0)                   service,
                COALESCE(SUM(s.tax1Amount+s.tax2Amount+s.tax3Amount),0)  tax,
                COALESCE(SUM(s.total),0)                                 total
            ")
            ->groupBy('s.type')
            ->orderByDesc('total')
            ->get();

        return $this->withPercent($rows, 'total');
    }

    public function shifts(): Collection
    {
        return $this->salesIndex()
            ->selectRaw($this->straight() . 's.shiftNo, s.shiftName, COUNT(*) qty, COALESCE(SUM(s.total),0) total')
            ->groupBy('s.shiftNo', 's.shiftName')
            ->orderBy('s.shiftNo')
            ->get()
            ->map(function ($r) {
                $r->label = trim((string) $r->shiftName) !== '' ? $r->shiftName : 'Shift ' . $r->shiftNo;
                return $r;
            });
    }

    /* ───────────────────────── Payments ───────────────────────── */

    public function payments(): Collection
    {
        $rows = $this->paymentIndex()
            ->selectRaw($this->straight() . 'sl.description name, COUNT(*) qty, SUM(sl.amount - sl.changeAmount) amount')
            ->groupBy('sl.description')
            ->orderBy('name')
            ->get();

        return $this->withPercent($rows, 'amount');
    }

    /** Payments per cashier and method (generateCashierReport). */
    public function cashiers(): Collection
    {
        return $this->paymentIndex()
            ->selectRaw($this->straight() . "COALESCE(NULLIF(emp.name,''),'-') employee, sl.description name, COUNT(*) qty, SUM(sl.amount - sl.changeAmount) amount")
            ->groupBy('emp.name', 'sl.description')
            ->orderBy('employee')
            ->orderBy('name')
            ->get();
    }

    /**
     * Payments voided at the POS (cashier report, void-payment detail), by when the
     * payment line was created. tbl_sales_lines.created has no index, so the bill date
     * narrows the scan first: a payment is taken after its bill is opened (locally
     * 0–27 hours later for every voided payment). The 31-day margin matches the
     * Void Payment report and keeps the rows identical.
     */
    public function voidPayments(): Collection
    {
        return $this->inRange($this->db->table('tbl_sales as s'), 's', $this->from->copy()->subDays(31), $this->to)
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->where('sl.voidPayment', 1)
            ->whereBetween('sl.created', [$this->from, $this->to])
            ->selectRaw("
                s.id sales_id, s.invoice_id, s.tableName,
                COALESCE(NULLIF(sl.paymentMethodName,''), sl.description) description,
                sl.voidEmployee, sl.amount
            ")
            ->orderBy('sl.created')
            ->get();
    }

    /* ─────────────────────── Account receivable ───────────────────────
     * A bill goes on AR when it is closed with an AR-type payment method:
     * a tbl_sales_lines payment row (type 3) carrying the reason in `remark`.
     * The guest settles it later; each settlement is a row in tbl_ar_payments
     * linked back by sales_id.
     */

    /** @var int[]|null */
    private ?array $arMethodIds = null;

    /** Payment methods that put a bill on account (type or name "AR"). */
    private function arMethodIds(): array
    {
        return $this->arMethodIds ??= $this->db->table('tbl_payment_methods')
            ->where('type', 'AR')
            ->orWhere('name', 'AR')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** AR payment lines on live (non-void, closed) bills, before any date filter. */
    private function arChargeLines()
    {
        return $this->db->table('tbl_sales_lines as sl')
            ->join('tbl_sales as s', 's.id', '=', 'sl.sales_id')
            ->where('sl.type', 3)
            ->where('sl.voidPayment', 0)
            ->whereIn('sl.paymentMethod_id', $this->arMethodIds() ?: [0])
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0);
    }

    /** Bills put on AR within the period (the "AR" payment line, with its remark). */
    public function arCharges(): Collection
    {
        return $this->inRange($this->arChargeLines(), 's')
            ->selectRaw("
                s.id sales_id, s.invoice_id, s.date, s.tableName,
                TRIM(COALESCE(NULLIF(s.customerName,''), NULLIF(s.memberName,''), '')) customer,
                TRIM(COALESCE(sl.remark,'')) remark,
                sl.amount
            ")
            ->orderBy('s.date')
            ->get();
    }

    /** AR settlements received in the period, grouped by how they were paid. */
    public function arPayments(): Collection
    {
        return $this->db->table('tbl_ar_payments')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw("COALESCE(NULLIF(paymentDescription,''),'-') description, COUNT(*) qty, SUM(amount) amount")
            ->groupBy('paymentDescription')
            ->orderBy('paymentDescription')
            ->get();
    }

    /** Each AR settlement received in the period, with the bill it pays. */
    public function arPaymentDetails(): Collection
    {
        return $this->db->table('tbl_ar_payments as ap')
            ->leftJoin('tbl_sales as s', 's.id', '=', 'ap.sales_id')
            ->whereBetween('ap.date', [$this->from, $this->to])
            ->selectRaw("
                ap.date, ap.sales_id,
                COALESCE(ap.invoiceId, s.invoice_id) invoice_id,
                s.date bill_date,
                COALESCE(NULLIF(ap.tableName,''), s.tableName, '') tableName,
                TRIM(COALESCE(NULLIF(ap.customerName,''), NULLIF(s.customerName,''), '')) customer,
                COALESCE(NULLIF(ap.paymentDescription,''),'-') description,
                TRIM(COALESCE(ap.paymentRemark,'')) remark,
                ap.amount
            ")
            ->orderBy('ap.date')
            ->get();
    }

    /**
     * AR bills still unpaid at the end of the period: everything put on AR up to
     * that date, less what was settled up to that date. Not limited to the period
     * start, because an old AR bill stays outstanding until it is paid.
     */
    public function outstandingAr(): Collection
    {
        $charged = $this->arChargeLines()
            ->where('s.dateIndex', '<=', (int) $this->to->format('Ym'))
            ->where('s.date', '<=', $this->to)
            ->groupBy('s.id', 's.invoice_id', 's.date', 's.tableName', 's.customerName', 's.memberName')
            ->selectRaw("
                s.id sales_id, s.invoice_id, s.date, s.tableName,
                TRIM(COALESCE(NULLIF(s.customerName,''), NULLIF(s.memberName,''), '')) customer,
                " . QuinosSql::groupConcatDistinct($this->db, "NULLIF(sl.remark,'')", false) . " remark,
                SUM(sl.amount) charged
            ")
            ->get();

        if ($charged->isEmpty()) {
            return collect();
        }

        $paid = $this->db->table('tbl_ar_payments')
            ->whereIn('sales_id', $charged->pluck('sales_id'))
            ->where('date', '<=', $this->to)
            ->selectRaw('sales_id, SUM(amount) paid, MAX(date) last_paid')
            ->groupBy('sales_id')
            ->get()
            ->keyBy('sales_id');

        $asOf = $this->to->copy()->startOfDay();

        return $charged
            ->map(function ($r) use ($paid, $asOf) {
                $p = $paid->get($r->sales_id);
                $r->remark   = trim((string) $r->remark);
                $r->charged  = (float) $r->charged;
                $r->paid     = (float) ($p->paid ?? 0);
                $r->balance  = $r->charged - $r->paid;
                $r->lastPaid = $p->last_paid ?? null;
                $r->ageDays  = (int) Carbon::parse($r->date)->startOfDay()->diffInDays($asOf);
                return $r;
            })
            ->filter(fn ($r) => $r->balance > 0.5)
            ->sortBy('date')
            ->values();
    }

    /* ─────────────────────── Department / category ─────────────────────── */

    public function departments(): Collection
    {
        $rows = $this->sumByName('department', fn ($name, $items) => (object) [
            'department' => $name,
            'qty'        => $items->sum('qty'),
            'price'      => $items->sum('price'),
        ])->sortByDesc('price')->values();

        return $this->withPercent($rows, 'price');
    }

    public function categories(): Collection
    {
        $rows = $this->sumByName('category', fn ($name, $items) => (object) [
            'category' => $name,
            'qty'      => $items->sum('qty'),
            'price'    => $items->sum('price'),
        ])->sortByDesc('price')->values();

        return $this->withPercent($rows, 'price');
    }

    /**
     * v_order_index rows of the period, totalled per item in one read. Department,
     * Category, Discount per Department, Profit and Item per Category are sums of
     * these rows, so the item lines are read once instead of five times. An item has
     * one category and a category one department, so no line is counted twice.
     */
    private function orderItems(): Collection
    {
        return $this->orderItems ??= $this->orderLines()
            ->where('sl.quantity', '>', 0)
            ->where(fn ($w) => $w->where('sl.unitPrice', '>', 0)->orWhere('item.noReport', 0))
            ->selectRaw($this->straight() . "
                dept.name                                              department,
                cat.name                                               category,
                sl.item_id                                             item_id,
                item.code                                              code,
                MAX(sl.description)                                    description,
                SUM(sl.quantity - sl.voidQuantity)                     qty,
                SUM((sl.quantity - sl.voidQuantity) * sl.unitPrice)    price,
                SUM(sl.discountAmount)                                 discount,
                SUM(CASE WHEN sl.discountAmount <> 0 THEN 1 ELSE 0 END) discountLines,
                SUM((sl.quantity - sl.voidQuantity) * sl.unitCost)     cost
            ")
            ->groupBy('sl.item_id', 'dept.name', 'cat.name', 'item.code')
            ->get();
    }

    /**
     * Item totals grouped by department or category name the way MySQL's GROUP BY
     * did: names that differ only in letter case or trailing spaces are one group
     * (Quinos collations are case-insensitive). Groups come in name order, so a later
     * sort by value lists equal values in name order (v1.1.1 left that order open).
     */
    private function sumByName(string $field, callable $make): Collection
    {
        return $this->orderItems()
            ->groupBy(fn ($r) => self::nameKey($r->{$field}))
            ->sortKeys(SORT_STRING)
            ->map(fn ($items) => $make($items->first()->{$field}, $items))
            ->values();
    }

    /** Grouping and sort key of a name under a case-insensitive, PAD SPACE collation; NULL first. */
    private static function nameKey(?string $name): string
    {
        return $name === null ? '' : "\1" . mb_strtoupper(rtrim($name, ' '));
    }

    /* ───────────────────────── Discounts ───────────────────────── */

    public function discounts(): Collection
    {
        // v_discount_index: lines of closed, invoiced, non-void bills that carry a
        // discount known to tbl_discounts.
        return $this->inRange($this->db->table('tbl_sales as s'), 's')
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_sales_lines as dl', 'dl.sales_id', '=', 's.id')
            ->join('tbl_discounts as disc', 'disc.id', '=', 'dl.discount_id')
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0)
            ->selectRaw($this->straight() . 'dl.description description, COUNT(*) qty, SUM(dl.amount) amount')
            ->groupBy('dl.description')
            ->orderByDesc('amount')
            ->get();
    }

    public function discountDepartments(): Collection
    {
        return $this->sumByName('department', fn ($name, $items) => (object) [
            'department' => $name,
            'qty'        => (int) $items->sum('discountLines'),
            'amount'     => $items->sum('discount'),
        ])->filter(fn ($d) => $d->qty > 0)->sortByDesc('amount')->values();
    }

    /* ───────────────────────── Voids ───────────────────────── */

    public function voids(): Collection
    {
        // v_void_order_index: the v_order_index joins, for negative (void) lines with a price.
        return $this->orderLines()
            ->where('sl.quantity', '<', 0)
            ->where('sl.unitPrice', '>', 0)
            ->selectRaw($this->straight() . '
                sl.description                                       description,
                SUM(sl.quantity - sl.voidQuantity)                   qty,
                SUM((sl.quantity - sl.voidQuantity) * sl.unitPrice)  price
            ')
            ->groupBy('sl.description')
            ->orderBy('description')
            ->get();
    }

    /** Whole bills voided after being closed (generateVoidCheck). */
    public function voidChecks(): Collection
    {
        return $this->inRange($this->db->table('tbl_sales'), 'tbl_sales')
            ->where('closed', 1)
            ->where('voidCheck', 1)
            ->select('id', 'invoice_id', 'type', 'tableName', 'total', 'voidReason', 'closedTime')
            ->orderBy('date')
            ->get();
    }

    /* ───────────────────────── No sales ───────────────────────── */

    /** No-sales payments (compliment, duty meal …) by payment method. */
    public function noSales(): Collection
    {
        // v_nosales: payment lines of closed, non-void bills (invoiced or not) whose
        // payment method is a no-sales one; amount = amount - change.
        return $this->inRange($this->db->table('tbl_sales as s'), 's')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->join('tbl_payment_methods as pm', 'pm.id', '=', 'sl.paymentMethod_id')
            ->where('s.closed', 1)
            ->where(fn ($w) => $w->whereNull('s.voidCheck')->orWhere('s.voidCheck', 0))
            ->where('pm.noSales', true)
            ->selectRaw('COUNT(*) qty, pm.name name, SUM(sl.amount - COALESCE(sl.changeAmount,0)) amount')
            ->groupBy('pm.name')
            ->havingRaw('SUM(sl.amount - COALESCE(sl.changeAmount,0)) <> 0')
            ->orderBy('name')
            ->get();
    }

    /** Item cost of no-sales bills by payment method (generateNoSalesCostReport). */
    public function noSalesCost(): Collection
    {
        // Item cost per bill first, so a bill's items aren't multiplied by its payment lines.
        // Only the period's no-sales bills are totalled: the outer query keeps no others,
        // and MySQL 5.0 would otherwise total every line ever sold into an unindexed table.
        $itemCost = $this->inRange($this->db->table('tbl_sales as cs'), 'cs')
            ->whereNull('cs.invoice_id')
            ->where('cs.closed', 1)
            ->where('cs.voidCheck', 0)
            ->join('tbl_sales_lines as cl', 'cl.sales_id', '=', 'cs.id')
            ->where('cl.type', 1)
            ->selectRaw('cl.sales_id, SUM(cl.unitCost * (cl.quantity - COALESCE(cl.voidQuantity,0))) cost')
            ->groupBy('cl.sales_id');

        return $this->db->table('tbl_sales as s')
            ->join('tbl_sales_lines as p', function ($j) {
                $j->on('p.sales_id', '=', 's.id')->where('p.type', 3);
            })
            ->join('tbl_payment_methods as pm', 'pm.id', '=', 'p.paymentMethod_id')
            ->leftJoinSub($itemCost, 'ic', 'ic.sales_id', '=', 's.id')
            ->whereBetween('s.dateIndex', [(int) $this->from->format('Ym'), (int) $this->to->format('Ym')])
            ->whereBetween('s.date', [$this->from, $this->to])
            ->whereNull('s.invoice_id')
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0)
            ->selectRaw('pm.name, COUNT(DISTINCT s.id) qty, COALESCE(SUM(ic.cost),0) cost')
            ->groupBy('pm.name')
            ->orderBy('pm.name')
            ->get();
    }

    /* ───────────────────────── Profit & stats ───────────────────────── */

    public function profit(): object
    {
        $items = $this->orderItems();
        $row = (object) [
            'subtotal'  => (float) $items->sum('price'),
            'discount'  => (float) $items->sum('discount'),
            'netSales'  => (float) $items->sum('price') - (float) $items->sum('discount'),
            'totalCost' => (float) $items->sum('cost'),
        ];
        $row->profit = $row->netSales - $row->totalCost;

        $row->costPercent = $row->netSales > 0 ? ($row->totalCost / $row->netSales) * 100 : 0;

        return $row;
    }

    public function visitorStats(): object
    {
        return $this->salesIndex()
            ->selectRaw($this->straight() . '
                COALESCE(SUM(s.total),0)              ttl,
                COALESCE(SUM(s.pax),0)                guest,
                SUM(s.total) / NULLIF(SUM(s.pax),0)   avgGuest,
                COUNT(*)                              trans,
                SUM(s.total) / NULLIF(COUNT(*),0)     avgTrans
            ')
            ->first();
    }

    /* ───────────────────────── Open bills ───────────────────────── */

    /** Bills still open (generateOutstandingInvoice / generateNetSalesSummary). */
    public function outstandingInvoices(): Collection
    {
        return $this->inRange($this->db->table('tbl_sales'), 'tbl_sales')
            ->where('closed', 0)
            ->where('voidCheck', 0)
            ->select('id', 'invoice_id', 'type', 'tableName', 'pax', 'subtotal', 'total', 'created')
            ->orderBy('date')
            ->get();
    }

    /** Payments taken on bills that are still open (generateDownPayment). */
    public function downPayments(): Collection
    {
        return $this->db->table('tbl_sales as s')
            ->join('tbl_sales_lines as sl', function ($j) {
                $j->on('sl.sales_id', '=', 's.id')->where('sl.type', 3);
            })
            ->leftJoin('tbl_payment_methods as pm', 'pm.id', '=', 'sl.paymentMethod_id')
            ->where('s.closed', 0)
            ->whereBetween('sl.created', [$this->from, $this->to])
            ->selectRaw("
                s.id sales_id, s.invoice_id, s.tableName,
                COALESCE(pm.name, sl.description) description,
                sl.amount
            ")
            ->orderBy('sl.created')
            ->get();
    }

    /* ───────────────────────── Sections / tables ───────────────────────── */

    /**
     * Revenue per dining section (BALKON, HALL, VIP …) with its tables (generateSectionRevenue).
     * Tables link to sections via tbl_tables.section_id; bills without a table are "Take Away / No Table".
     */
    public function sectionRevenue(): Collection
    {
        $tables = $this->salesIndex()
            ->leftJoin('tbl_tables as t', 't.name', '=', 's.tableName')
            ->leftJoin('tbl_sections as sec', 'sec.id', '=', 't.section_id')
            ->selectRaw($this->straight() . "
                CASE WHEN COALESCE(s.tableName,'') = '' THEN 'Take Away / No Table'
                     ELSE COALESCE(sec.name, 'Other') END            section,
                COALESCE(sec.position, 999)                         pos,
                COALESCE(NULLIF(s.tableName,''), '-')               tableName,
                COUNT(*)                                            qty,
                COALESCE(SUM(s.pax),0)                              pax,
                COALESCE(SUM(s.total),0)                            total
            ")
            // Raw s.tableName, as the view's tableName column was: '' and NULL stay apart.
            ->groupBy('section', 'pos', 's.tableName')
            ->get();

        $grand = (float) $tables->sum('total');

        return $tables->groupBy('section')
            ->map(fn ($rows, $name) => (object) [
                'section' => $name,
                'pos'     => $rows->first()->pos,
                'qty'     => (int) $rows->sum('qty'),
                'pax'     => (int) $rows->sum('pax'),
                'total'   => (float) $rows->sum('total'),
                'percent' => $grand > 0 ? $rows->sum('total') / $grand * 100 : 0,
                'tables'  => $rows->sortByDesc('total')->values(),
            ])
            ->sortBy([['pos', 'asc'], ['total', 'desc']])
            ->values();
    }

    /* ───────────────────────── Items per category ───────────────────────── */

    /**
     * Item sales inside each category (generateItemPerCategory). Same source as the
     * Category section, so each category's items add up to its category total.
     */
    public function itemsPerCategory(): Collection
    {
        // One row per item (an item has one category), labelled as before and taken in
        // category, item order, as the GROUP BY category, item_id rows came.
        $rows = $this->orderItems()
            ->sortBy([fn ($a, $b) => strcmp(self::nameKey($a->category), self::nameKey($b->category)), ['item_id', 'asc']])
            ->map(fn ($r) => (object) [
                // COALESCE(NULLIF(category,''),'-'); MySQL compares '' ignoring trailing spaces.
                'category'    => rtrim((string) $r->category, ' ') === '' ? '-' : $r->category,
                'item_id'     => $r->item_id,
                'code'        => $r->code ?? '',
                'description' => $r->description,
                'qty'         => $r->qty,
                'price'       => $r->price,
            ]);

        return $rows->groupBy('category')
            ->map(fn ($items, $cat) => (object) [
                'category' => $cat,
                'qty'      => (float) $items->sum('qty'),
                'price'    => (float) $items->sum('price'),
                'items'    => $items->sortByDesc('price')->values(),
            ])
            ->sortByDesc('price')
            ->values();
    }

    /* ───────────────────────── Month to date ───────────────────────── */

    /** Daily totals from the 1st of the end date's month up to the end date. */
    public function monthToDate(): Collection
    {
        return $this->salesIndex($this->to->copy()->startOfMonth(), $this->to)
            ->selectRaw($this->straight() . 'DATE(s.date) day, COUNT(*) qty, COALESCE(SUM(s.total),0) total')
            ->groupByRaw('DATE(s.date)')
            ->orderBy('day')
            ->get();
    }

    /* ───────────────────────── Sources ───────────────────────── */

    /** Bills of the period: exact `date` range plus the indexed month (dateIndex). */
    private function inRange(Builder $q, string $alias, ?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return QuinosSql::billDateBetween($q, $alias, $from ?? $this->from, $to ?? $this->to);
    }

    private function straight(): string
    {
        return QuinosSql::straight($this->db);
    }

    /**
     * v_sales_index rows: closed, non-void bills with an invoice and a closing employee.
     * Alias s = tbl_sales.
     */
    private function salesIndex(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return $this->inRange($this->db->table('tbl_sales as s'), 's', $from, $to)
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_employees as emp', 'emp.id', '=', 's.closedBy_id')
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0);
    }

    /**
     * Effective payments: the v_payment_index rows (payment lines of closed, invoiced
     * bills with a payment method and an employee; amount = sl.amount - sl.changeAmount)
     * without cancelled amounts: voided payments (voidPayment = 1) and payments of void
     * checks. Quinos clears the payment method of a voided payment and voids the
     * payments of a void check, so the view drops them through its payment-method join
     * already (locally every one of them); the two conditions make that explicit. The
     * VOID PAYMENT and VOID CHECK sections still list them. See
     * docs/report-performance.md, "Payments".
     */
    private function paymentIndex(): Builder
    {
        return $this->inRange($this->db->table('tbl_sales as s'), 's')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_payment_methods as payment', 'payment.id', '=', 'sl.paymentMethod_id')
            ->join('tbl_employees as emp', 'emp.id', '=', 'sl.employee_id')
            ->where('s.closed', 1)
            ->where(fn ($w) => $w->whereNull('s.voidCheck')->orWhere('s.voidCheck', 0))
            ->where(fn ($w) => $w->whereNull('sl.voidPayment')->orWhere('sl.voidPayment', 0));
    }

    /**
     * The joins of v_order_index / v_void_order_index: lines of closed, invoiced,
     * non-void bills with their item, category, department and employee. The caller
     * adds the view's line conditions. Quantity in the views = quantity - voidQuantity.
     */
    private function orderLines(): Builder
    {
        return $this->inRange($this->db->table('tbl_sales as s'), 's')
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->join('tbl_items as item', 'item.id', '=', 'sl.item_id')
            ->join('tbl_categories as cat', 'cat.id', '=', 'item.category_id')
            ->join('tbl_departments as dept', 'dept.id', '=', 'cat.department_id')
            ->join('tbl_employees as emp', 'emp.id', '=', 'sl.employee_id')
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0);
    }

    /* ───────────────────────── Helpers ───────────────────────── */

    private function withPercent(Collection $rows, string $field): Collection
    {
        $total = (float) $rows->sum($field);

        return $rows->map(function ($r) use ($total, $field) {
            $r->percent = $total > 0 ? ((float) $r->{$field} / $total) * 100 : 0;
            return $r;
        });
    }
}
