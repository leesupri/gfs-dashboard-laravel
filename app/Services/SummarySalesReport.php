<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Summary Sales report — mirrors the sections of the Quinos POS
 * SummarySalesReport so the web page, Excel export and print view
 * all read the same numbers.
 *
 * tbl_sales_lines.type: 1 = item, 2 = discount, 3 = payment.
 * v_sales_index / v_order_index / v_payment_index only contain
 * closed, invoiced, non-void bills.
 */
class SummarySalesReport
{
    private ConnectionInterface $db;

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
        return $this->db->table('tbl_sales')
            ->whereBetween('date', [$this->from, $this->to])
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
        $range = $this->db->table('tbl_sales')
            ->whereBetween('date', [$this->from, $this->to])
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
        $rows = $this->db->table('v_sales_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw("
                COALESCE(NULLIF(type,''),'-')                      type,
                COUNT(*)                                           qty,
                COALESCE(SUM(pax),0)                               pax,
                COALESCE(SUM(subtotal),0)                          subtotal,
                COALESCE(SUM(discountAmount),0)                    discount,
                COALESCE(SUM(serviceChargeAmount),0)               service,
                COALESCE(SUM(tax1Amount+tax2Amount+tax3Amount),0)  tax,
                COALESCE(SUM(total),0)                             total
            ")
            ->groupBy('type')
            ->orderByDesc('total')
            ->get();

        return $this->withPercent($rows, 'total');
    }

    public function shifts(): Collection
    {
        return $this->db->table('v_sales_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('shiftNo, shiftName, COUNT(*) qty, COALESCE(SUM(total),0) total')
            ->groupBy('shiftNo', 'shiftName')
            ->orderBy('shiftNo')
            ->get()
            ->map(function ($r) {
                $r->label = trim((string) $r->shiftName) !== '' ? $r->shiftName : 'Shift ' . $r->shiftNo;
                return $r;
            });
    }

    /* ───────────────────────── Payments ───────────────────────── */

    public function payments(): Collection
    {
        $rows = $this->db->table('v_payment_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('name, COUNT(*) qty, SUM(amount) amount')
            ->groupBy('name')
            ->orderBy('name')
            ->get();

        return $this->withPercent($rows, 'amount');
    }

    /** Payments per cashier and method (generateCashierReport). */
    public function cashiers(): Collection
    {
        return $this->db->table('v_payment_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw("COALESCE(NULLIF(employee,''),'-') employee, name, COUNT(*) qty, SUM(amount) amount")
            ->groupBy('employee', 'name')
            ->orderBy('employee')
            ->orderBy('name')
            ->get();
    }

    /** Payments voided at the POS (cashier report, void-payment detail). */
    public function voidPayments(): Collection
    {
        return $this->db->table('tbl_sales_lines as sl')
            ->join('tbl_sales as s', 's.id', '=', 'sl.sales_id')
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
        return $this->arChargeLines()
            ->whereBetween('s.date', [$this->from, $this->to])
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
            ->where('s.date', '<=', $this->to)
            ->groupBy('s.id', 's.invoice_id', 's.date', 's.tableName', 's.customerName', 's.memberName')
            ->selectRaw("
                s.id sales_id, s.invoice_id, s.date, s.tableName,
                TRIM(COALESCE(NULLIF(s.customerName,''), NULLIF(s.memberName,''), '')) customer,
                GROUP_CONCAT(DISTINCT NULLIF(sl.remark,'') SEPARATOR ', ') remark,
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
        $rows = $this->db->table('v_order_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('department, SUM(quantity) qty, SUM(quantity * unitPrice) price')
            ->groupBy('department')
            ->orderByDesc('price')
            ->get();

        return $this->withPercent($rows, 'price');
    }

    public function categories(): Collection
    {
        $rows = $this->db->table('v_order_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('category, SUM(quantity) qty, SUM(quantity * unitPrice) price')
            ->groupBy('category')
            ->orderByDesc('price')
            ->get();

        return $this->withPercent($rows, 'price');
    }

    /* ───────────────────────── Discounts ───────────────────────── */

    public function discounts(): Collection
    {
        return $this->db->table('v_discount_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('description, COUNT(*) qty, SUM(amount) amount')
            ->groupBy('description')
            ->orderByDesc('amount')
            ->get();
    }

    public function discountDepartments(): Collection
    {
        return $this->db->table('v_order_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->where('discountAmount', '<>', 0)
            ->selectRaw('department, COUNT(*) qty, SUM(discountAmount) amount')
            ->groupBy('department')
            ->orderByDesc('amount')
            ->get();
    }

    /* ───────────────────────── Voids ───────────────────────── */

    public function voids(): Collection
    {
        return $this->db->table('v_void_order_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('description, SUM(quantity) qty, SUM(quantity * unitPrice) price')
            ->groupBy('description')
            ->orderBy('description')
            ->get();
    }

    /** Whole bills voided after being closed (generateVoidCheck). */
    public function voidChecks(): Collection
    {
        return $this->db->table('tbl_sales')
            ->whereBetween('date', [$this->from, $this->to])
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
        return $this->db->table('v_nosales')
            ->whereBetween('date', [$this->from, $this->to])
            ->where('nosales', true)
            ->selectRaw('COUNT(*) qty, name, SUM(amount) amount')
            ->groupBy('name')
            ->havingRaw('SUM(amount) <> 0')
            ->orderBy('name')
            ->get();
    }

    /** Item cost of no-sales bills by payment method (generateNoSalesCostReport). */
    public function noSalesCost(): Collection
    {
        // Item cost per bill first, so a bill's items aren't multiplied by its payment lines.
        $itemCost = $this->db->table('tbl_sales_lines')
            ->where('type', 1)
            ->selectRaw('sales_id, SUM(unitCost * (quantity - COALESCE(voidQuantity,0))) cost')
            ->groupBy('sales_id');

        return $this->db->table('tbl_sales as s')
            ->join('tbl_sales_lines as p', function ($j) {
                $j->on('p.sales_id', '=', 's.id')->where('p.type', 3);
            })
            ->join('tbl_payment_methods as pm', 'pm.id', '=', 'p.paymentMethod_id')
            ->leftJoinSub($itemCost, 'ic', 'ic.sales_id', '=', 's.id')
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
        $row = $this->db->table('v_order_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('
                COALESCE(SUM(quantity * unitPrice),0)                                    subtotal,
                COALESCE(SUM(discountAmount),0)                                          discount,
                COALESCE(SUM((quantity * unitPrice) - discountAmount),0)                 netSales,
                COALESCE(SUM(quantity * unitCost),0)                                     totalCost,
                COALESCE(SUM(((quantity * unitPrice) - discountAmount) - (quantity * unitCost)),0) profit
            ')
            ->first();

        $row->costPercent = $row->netSales > 0 ? ($row->totalCost / $row->netSales) * 100 : 0;

        return $row;
    }

    public function visitorStats(): object
    {
        return $this->db->table('v_sales_index')
            ->whereBetween('date', [$this->from, $this->to])
            ->selectRaw('
                COALESCE(SUM(total),0)            ttl,
                COALESCE(SUM(pax),0)              guest,
                SUM(total) / NULLIF(SUM(pax),0)   avgGuest,
                COUNT(*)                          trans,
                SUM(total) / NULLIF(COUNT(*),0)   avgTrans
            ')
            ->first();
    }

    /* ───────────────────────── Open bills ───────────────────────── */

    /** Bills still open (generateOutstandingInvoice / generateNetSalesSummary). */
    public function outstandingInvoices(): Collection
    {
        return $this->db->table('tbl_sales')
            ->whereBetween('date', [$this->from, $this->to])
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
        $tables = $this->db->table('v_sales_index as s')
            ->leftJoin('tbl_tables as t', 't.name', '=', 's.tableName')
            ->leftJoin('tbl_sections as sec', 'sec.id', '=', 't.section_id')
            ->whereBetween('s.date', [$this->from, $this->to])
            ->selectRaw("
                CASE WHEN COALESCE(s.tableName,'') = '' THEN 'Take Away / No Table'
                     ELSE COALESCE(sec.name, 'Other') END            section,
                COALESCE(sec.position, 999)                         pos,
                COALESCE(NULLIF(s.tableName,''), '-')               tableName,
                COUNT(*)                                            qty,
                COALESCE(SUM(s.pax),0)                              pax,
                COALESCE(SUM(s.total),0)                            total
            ")
            ->groupBy('section', 'pos', 'tableName')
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
        $rows = $this->db->table('v_order_index as o')
            ->leftJoin('tbl_items as i', 'i.id', '=', 'o.item_id')
            ->whereBetween('o.date', [$this->from, $this->to])
            ->selectRaw("
                COALESCE(NULLIF(o.category,''), '-')   category,
                o.item_id,
                COALESCE(i.code, '')                   code,
                MAX(o.description)                     description,
                SUM(o.quantity)                        qty,
                SUM(o.quantity * o.unitPrice)          price
            ")
            ->groupBy('category', 'o.item_id', 'i.code')
            ->get();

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
        return $this->db->table('v_sales_index')
            ->whereBetween('date', [$this->to->copy()->startOfMonth(), $this->to])
            ->selectRaw('DATE(date) day, COUNT(*) qty, COALESCE(SUM(total),0) total')
            ->groupByRaw('DATE(date)')
            ->orderBy('day')
            ->get();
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
