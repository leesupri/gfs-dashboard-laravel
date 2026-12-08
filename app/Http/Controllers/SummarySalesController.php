<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use App\Services\Reports\ReportCacheManager;
use App\Services\SummarySalesReport;
use Carbon\Carbon;
use Illuminate\Http\Request;

class SummarySalesController extends Controller
{
    public function index(Request $request, ReportCacheManager $cache)
    {
        [$from, $to] = $this->dateRange($request);

        // Same SummarySalesReport::all() data, through the Smart Report Cache
        // (config/report_cache.php "summary-sales"). Export and print still calculate live.
        $report = $cache->fetch('summary-sales', ['from' => $from, 'to' => $to], app('currentStaffUser')?->id);

        return view('summary_sales.index', $report->data + [
            'filters'   => compact('from', 'to'),
            'cacheMeta' => $report->meta(),
        ]);
    }

    /* ===================== EXCEL EXPORT ===================== */
    public function exportCsv(Request $request)
    {
        [$from, $to] = $this->dateRange($request);
        $r = SummarySalesReport::forRange($from, $to)->all();

        $pct   = fn ($v) => round((float) $v, 2) . '%';
        $num   = fn ($v) => (int) round((float) $v);           // money: whole rupiah
        $qty   = fn ($v) => round((float) $v, 2) + 0;          // quantities may be fractional (weights)
        $bill  = fn ($row) => $row->invoice_id ? '#' . $row->invoice_id : 'Bill ' . ($row->sales_id ?? $row->id);

        $s = $r['summary'];
        $summaryRows = [
            ['Subtotal',  $num($s->subtotal)],
            ['Discount',  $num($s->discount)],
            ['Net Sales', $num($s->subtotal - $s->discount)],
        ];
        if ($s->service  > 0)  { $summaryRows[] = ['Service Charge',  $num($s->service)]; }
        if ($s->tax      > 0)  { $summaryRows[] = ['Tax',             $num($s->tax)]; }
        if ($s->delivery > 0)  { $summaryRows[] = ['Delivery Charge', $num($s->delivery)]; }
        if ($s->extra    > 0)  { $summaryRows[] = ['Extra Charge',    $num($s->extra)]; }
        if ($s->rounding != 0) { $summaryRows[] = ['Rounding',        $num($s->rounding)]; }
        $summaryRows[] = ['TOTAL',        $num($s->total)];
        $summaryRows[] = ['Transactions', (int) $s->trxCount];
        $summaryRows[] = ['Guests (Pax)', (int) $s->pax];

        $se = $r['startEnd'];
        $startEndRows = [
            ['First', $se->first ? '#' . $se->first->invoice_id : '-', $se->first->closedTime ?? '-', $se->first ? $num($se->first->total) : ''],
            ['Last',  $se->last  ? '#' . $se->last->invoice_id  : '-', $se->last->closedTime  ?? '-', $se->last  ? $num($se->last->total)  : ''],
        ];

        $salesTypeRows = $r['salesTypes']->map(fn ($t) => [
            $t->type, (int) $t->qty, (int) $t->pax, $num($t->subtotal), $num($t->discount),
            $num($t->service), $num($t->tax), $num($t->total), $pct($t->percent),
        ])->values()->all();

        $shiftRows = $r['shifts']->map(fn ($x) => [$x->label, (int) $x->qty, $num($x->total)])->values()->all();

        $paymentRows = $this->withTotal(
            $r['payments']->map(fn ($p) => [$p->name, (int) $p->qty, $num($p->amount), $pct($p->percent)])->values()->all(),
            ['Total', (int) $r['payments']->sum('qty'), $num($r['payments']->sum('amount')), '']
        );

        $cashierRows = $r['cashiers']->map(fn ($c) => [$c->employee, $c->name, (int) $c->qty, $num($c->amount)])->values()->all();

        $voidPaymentRows = $r['voidPayments']->map(fn ($v) => [
            $bill($v), $v->tableName, $v->description, $v->voidEmployee, $num($v->amount),
        ])->values()->all();

        $deptRows = $this->withTotal(
            $r['department']->map(fn ($d) => [$d->department, $qty($d->qty), $num($d->price), $pct($d->percent)])->values()->all(),
            ['Total', $num($r['department']->sum('qty')), $num($r['department']->sum('price')), '']
        );

        $catRows = $this->withTotal(
            $r['category']->map(fn ($c) => [$c->category, $qty($c->qty), $num($c->price), $pct($c->percent)])->values()->all(),
            ['Total', $num($r['category']->sum('qty')), $num($r['category']->sum('price')), '']
        );

        $discountRows = $this->withTotal(
            $r['discounts']->map(fn ($d) => [$d->description, (int) $d->qty, $num($d->amount)])->values()->all(),
            ['Total', (int) $r['discounts']->sum('qty'), $num($r['discounts']->sum('amount'))]
        );

        $discDeptRows = $r['discountDepartments']->map(fn ($d) => [$d->department, (int) $d->qty, $num($d->amount)])->values()->all();

        $voidRows = $this->withTotal(
            $r['voids']->map(fn ($v) => [$v->description, $qty($v->qty), $num($v->price)])->values()->all(),
            ['Total', $num($r['voids']->sum('qty')), $num($r['voids']->sum('price'))]
        );

        $voidCheckRows = $r['voidChecks']->map(fn ($v) => [
            $bill($v), $v->type, $v->tableName, $v->voidReason, $num($v->total),
        ])->values()->all();

        $noSalesRows = $this->withTotal(
            $r['noSales']->map(fn ($n) => [$n->name, (int) $n->qty, $num($n->amount)])->values()->all(),
            ['Total', (int) $r['noSales']->sum('qty'), $num($r['noSales']->sum('amount'))]
        );

        $noSalesCostRows = $r['noSalesCost']->map(fn ($n) => [$n->name, (int) $n->qty, $num($n->cost)])->values()->all();

        $p = $r['profit'];
        $profitRows = [
            ['Subtotal',   $num($p->subtotal)],
            ['Discount',   $num($p->discount)],
            ['Net Sales',  $num($p->netSales)],
            ['Total Cost', $num($p->totalCost)],
            ['Cost %',     $pct($p->costPercent)],
            ['Profit',     $num($p->profit)],
        ];

        $st = $r['stats'];
        $statsRows = [
            ['Total Sales',       $num($st->ttl)],
            ['Total Guest',       (int) $st->guest],
            ['Avg / Guest',       $num($st->avgGuest)],
            ['Transactions',      (int) $st->trans],
            ['Avg / Transaction', $num($st->avgTrans)],
        ];

        $outstandingRows = $r['outstanding']->map(fn ($o) => [
            $bill($o), $o->type, $o->tableName, (int) $o->pax, $num($o->total),
        ])->values()->all();

        $downPaymentRows = $r['downPayments']->map(fn ($d) => [
            $bill($d), $d->tableName, $d->description, $num($d->amount),
        ])->values()->all();

        $mtdRows = $this->withTotal(
            $r['monthToDate']->map(fn ($m) => [Carbon::parse($m->day)->format('d M Y'), (int) $m->qty, $num($m->total)])->values()->all(),
            ['Total', (int) $r['monthToDate']->sum('qty'), $num($r['monthToDate']->sum('total'))]
        );

        $sectionRows = $this->withTotal(
            $r['sectionRevenue']->map(fn ($s) => [$s->section, $s->qty, $s->pax, $num($s->total), $pct($s->percent)])->values()->all(),
            ['Total', (int) $r['sectionRevenue']->sum('qty'), (int) $r['sectionRevenue']->sum('pax'), $num($r['sectionRevenue']->sum('total')), '']
        );

        $tableRows = $r['sectionRevenue']
            ->flatMap(fn ($s) => $s->tables->map(fn ($t) => [$s->section, $t->tableName, (int) $t->qty, (int) $t->pax, $num($t->total)]))
            ->values()->all();

        $itemRows = $this->itemPerCategoryRows($r['itemsPerCategory'], $qty, $num);

        $sections = [
            ['heading' => 'SUMMARY SALES',            'headers' => ['Item', 'Value'], 'rows' => $summaryRows],
            ['heading' => 'START / END TRANSACTION',  'headers' => ['', 'Invoice', 'Closed', 'Total'], 'rows' => $startEndRows],
            ['heading' => 'SALES TYPE',               'headers' => ['Type', 'Trx', 'Pax', 'Subtotal', 'Discount', 'Service', 'Tax', 'Total', 'Percent'], 'rows' => $salesTypeRows],
            ['heading' => 'SHIFT',                    'headers' => ['Shift', 'Trx', 'Total'], 'rows' => $shiftRows],
            ['heading' => 'PAYMENT',                  'headers' => ['Method', 'Qty', 'Amount', 'Percent'], 'rows' => $paymentRows],
            ['heading' => 'CASHIER',                  'headers' => ['Cashier', 'Method', 'Qty', 'Amount'], 'rows' => $cashierRows],
            ['heading' => 'VOID PAYMENT',             'headers' => ['Bill', 'Table', 'Method', 'Voided By', 'Amount'], 'rows' => $voidPaymentRows],
            ...$this->arSections($r, $to, $bill, $num),
            ['heading' => 'DEPARTMENT',               'headers' => ['Department', 'Qty', 'Sales', 'Percent'], 'rows' => $deptRows],
            ['heading' => 'CATEGORY',                 'headers' => ['Category', 'Qty', 'Sales', 'Percent'], 'rows' => $catRows],
            ['heading' => 'SECTION REVENUE',          'headers' => ['Section', 'Bills', 'Pax', 'Total', 'Percent'], 'rows' => $sectionRows],
            ['heading' => 'TABLE REVENUE',            'headers' => ['Section', 'Table', 'Bills', 'Pax', 'Total'], 'rows' => $tableRows],
            ['heading' => 'DISCOUNT',                 'headers' => ['Discount', 'Qty', 'Amount'], 'rows' => $discountRows],
            ['heading' => 'DISCOUNT PER DEPARTMENT',  'headers' => ['Department', 'Lines', 'Amount'], 'rows' => $discDeptRows],
            ['heading' => 'VOID ITEMS',               'headers' => ['Reason', 'Qty', 'Amount'], 'rows' => $voidRows],
            ['heading' => 'VOID CHECK',               'headers' => ['Bill', 'Type', 'Table', 'Reason', 'Total'], 'rows' => $voidCheckRows],
            ['heading' => 'NO SALES',                 'headers' => ['Method', 'Count', 'Amount'], 'rows' => $noSalesRows],
            ['heading' => 'NO SALES COST',            'headers' => ['Method', 'Bills', 'Cost'], 'rows' => $noSalesCostRows],
            ['heading' => 'PROFIT & LOSS',            'headers' => ['Item', 'Value'], 'rows' => $profitRows],
            ['heading' => 'VISITOR STATISTIC',        'headers' => ['Item', 'Value'], 'rows' => $statsRows],
            ['heading' => 'OUTSTANDING (OPEN BILLS)', 'headers' => ['Bill', 'Type', 'Table', 'Pax', 'Total'], 'rows' => $outstandingRows],
            ['heading' => 'DOWN PAYMENT',             'headers' => ['Bill', 'Table', 'Method', 'Amount'], 'rows' => $downPaymentRows],
            ['heading' => 'MONTH TO DATE',            'headers' => ['Date', 'Trx', 'Total'], 'rows' => $mtdRows],
            ['heading' => 'ITEM PER CATEGORY',        'headers' => ['Category', 'Code', 'Item', 'Qty', 'Sales'], 'rows' => $itemRows],
        ];

        // Optional sections are left out when empty, like the POS printout.
        $optional = ['VOID PAYMENT', 'AR CHARGES', 'AR PAYMENT', 'AR PAYMENT BY METHOD', 'DISCOUNT', 'DISCOUNT PER DEPARTMENT', 'VOID ITEMS', 'VOID CHECK',
                     'NO SALES', 'NO SALES COST', 'OUTSTANDING (OPEN BILLS)', 'DOWN PAYMENT'];
        $sections = array_values(array_filter(
            $sections,
            fn ($sec) => !empty($sec['rows']) || !in_array($sec['heading'], $optional, true)
        ));

        return ExcelExport::downloadMultiSection(
            'summary_sales_' . $from->format('Ymd') . '_' . $to->format('Ymd') . '.xlsx',
            'Summary Sales ' . $from->format('d M Y') . ($from->isSameDay($to) ? '' : ' - ' . $to->format('d M Y')),
            $sections,
            period: [$from, $to]
        );
    }

    /* ===================== HELPERS ===================== */

    private function dateRange(Request $request): array
    {
        $from = $request->filled('start')
            ? Carbon::parse($request->start)->startOfDay()
            : now()->startOfDay();

        $to = $request->filled('end')
            ? Carbon::parse($request->end)->endOfDay()
            : now()->endOfDay();

        return [$from, $to];
    }

    /** Category line, then its items, so it reads like the POS printout. */
    private function itemPerCategoryRows($categories, callable $qty, callable $num): array
    {
        $rows = [];
        foreach ($categories as $cat) {
            $rows[] = [$cat->category, '', '(' . $cat->items->count() . ' items)', $qty($cat->qty), $num($cat->price)];
            foreach ($cat->items as $it) {
                $rows[] = ['', $it->code, $it->description, $qty($it->qty), $num($it->price)];
            }
        }
        return $rows;
    }

    /**
     * AR sections: bills put on AR in the period, settlements received in the
     * period, and the AR balance still owed at the end date (always shown).
     */
    private function arSections(array $r, Carbon $to, callable $bill, callable $num): array
    {
        $date = fn ($v) => $v ? Carbon::parse($v)->format('d M Y') : '';

        $charges = $this->withTotal(
            $r['arCharges']->map(fn ($c) => [
                $bill($c), $date($c->date), $c->tableName, $c->customer, $c->remark, $num($c->amount),
            ])->values()->all(),
            ['Total', '', '', '', '', $num($r['arCharges']->sum('amount'))]
        );

        $payments = $this->withTotal(
            $r['arPaymentDetails']->map(fn ($p) => [
                $date($p->date), $bill($p), $date($p->bill_date), $p->tableName, $p->customer,
                $p->description, $p->remark, $num($p->amount),
            ])->values()->all(),
            ['Total', '', '', '', '', '', '', $num($r['arPaymentDetails']->sum('amount'))]
        );

        $byMethod = $r['arPayments']->map(fn ($a) => [$a->description, (int) $a->qty, $num($a->amount)])->values()->all();

        $outstanding = $r['outstandingAr'];
        $outRows = $outstanding->isEmpty()
            ? [['All AR settled', '', '', '', '', '', 0, 0, 0]]
            : $this->withTotal(
                $outstanding->map(fn ($o) => [
                    $bill($o), $date($o->date), $o->ageDays, $o->tableName, $o->customer, $o->remark,
                    $num($o->charged), $num($o->paid), $num($o->balance),
                ])->values()->all(),
                ['Total', '', '', '', '', '', $num($outstanding->sum('charged')), $num($outstanding->sum('paid')), $num($outstanding->sum('balance'))]
            );

        return [
            ['heading' => 'AR CHARGES',           'headers' => ['Bill', 'Date', 'Table', 'Customer', 'Remark', 'Amount'], 'rows' => $charges],
            ['heading' => 'AR PAYMENT',           'headers' => ['Paid On', 'Bill', 'Bill Date', 'Table', 'Customer', 'Method', 'Remark', 'Amount'], 'rows' => $payments],
            ['heading' => 'AR PAYMENT BY METHOD', 'headers' => ['Method', 'Qty', 'Amount'], 'rows' => $byMethod],
            ['heading' => 'OUTSTANDING AR (AS OF ' . strtoupper($to->format('d M Y')) . ')',
             'headers' => ['Bill', 'Date', 'Age (days)', 'Table', 'Customer', 'Remark', 'Charged', 'Paid', 'Balance'], 'rows' => $outRows],
        ];
    }

    private function withTotal(array $rows, array $total): array
    {
        if (!empty($rows)) {
            $rows[] = $total;
        }
        return $rows;
    }
}
