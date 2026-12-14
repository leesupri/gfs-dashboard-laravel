<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\SummarySalesReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Sales and Summary Sales (v1.1.2) against a SQLite stand-in of the Quinos tables.
 *
 * The bills follow the recorded Quinos semantics checked on the local copy:
 * total = subtotal - discount + service + tax + rounding; item prices exclude
 * service and tax; a void is the original line's voidQuantity plus a negative
 * line; a payment is a type-3 line of the bill and pays amount - change; a voided
 * payment (voidPayment = 1) pays nothing. Every figure asserted below is worked out
 * by hand from these rows.
 *
 * 2026-12-09 (today is 2026-12-10):
 *   #3001 HALL A1   cash, change given; discount, service, tax, rounding; partial void;
 *                   paid modifier and a free (noReport) modifier
 *   #3002 Balkon B2 split cash + QRIS
 *   #3003 VIP 1     EDC, plus a cash payment that was voided
 *   #3004 HALL A2   QRIS
 *   no invoice      duty meal (no-sales payment method)
 *   #3005           voided check
 *   #3006           complimentary, Rp 0
 *   #3007           still open
 * #2999 on 2026-12-08 and #2990 on 2026-11-30 are outside the day.
 *
 * The voided payment of #3003 and the payment of the void check #3005 keep their
 * payment method here, which Quinos itself clears (it voids a void check's payments
 * too): the worst case, so the explicit voidPayment / voidCheck conditions are tested.
 *
 * 2026-12-10 (today, not closed): the worked example of the acceptance prompt and the
 * two kinds of difference found in the recorded data.
 *   #3008 VIP 2     bill 500 000: cash received 300 000 with 50 000 change, debit
 *                   250 000; an earlier debit of 500 000 voided (method cleared, as Quinos does)
 *   #3009 HALL A3   bill 391 000, cash 400 000 and no change recorded: overpaid 9 000
 *   #3010 HALL A4   bill 93 000, debit 92 997: outstanding 3
 */
class SalesReportsTest extends TestCase
{
    use IsolatedReportDatabases;

    private const DAY = ['start' => '2026-12-09', 'end' => '2026-12-09'];

    private const TODAY = ['start' => '2026-12-10', 'end' => '2026-12-10'];

    /** @var list<string> */
    private array $quinosSql = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Jakarta'));
        $this->seedQuinos();
        DB::listen(function ($q) {
            if ($q->connectionName === 'reports_mysql') {
                $this->quinosSql[] = $q->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ───────────────────────── Summary Sales: financial reconciliation ─────────────────────────

    public function test_summary_totals_are_the_recorded_bill_values(): void
    {
        $r = $this->summary()->all();
        $s = $r['summary'];

        // #3001 + #3002 + #3003 + #3004 + #3006; not the voided check, the open bill or the no-sales bill.
        $this->assertSame([440000.0, 30000.0, 5500.0, 37550.0, -50.0, 453000.0, 5, 10],
            [(float) $s->subtotal, (float) $s->discount, (float) $s->service, (float) $s->tax,
             (float) $s->rounding, (float) $s->total, (int) $s->trxCount, (int) $s->pax]);
        $this->assertEquals($s->subtotal - $s->discount + $s->service + $s->tax + $s->rounding, $s->total);

        $this->assertSame([3001, 3006], [(int) $r['startEnd']->first->invoice_id, (int) $r['startEnd']->last->invoice_id]);

        $st = $r['stats'];
        $this->assertEquals([453000, 10, 45300, 5, 90600], [$st->ttl, $st->guest, $st->avgGuest, $st->trans, $st->avgTrans]);
    }

    public function test_item_sections_reconcile_with_the_bill_subtotals(): void
    {
        $r = $this->summary()->all();

        // Partial void counted once (2 - 1), the void line itself and the free modifier left out, paid modifier kept.
        $this->assertSame(['FOOD' => [5.0, 360000.0], 'BEVERAGE' => [4.0, 75000.0], 'OTHER' => [1.0, 5000.0]],
            $r['department']->mapWithKeys(fn ($d) => [$d->department => [(float) $d->qty, (float) $d->price]])->all());
        $this->assertEquals($r['summary']->subtotal, $r['department']->sum('price'));
        $this->assertEquals($r['summary']->subtotal, $r['category']->sum('price'));
        $this->assertEqualsWithDelta(100.0, $r['department']->sum('percent'), 1e-9);

        // Item per Category adds up to each category.
        foreach ($r['itemsPerCategory'] as $cat) {
            $this->assertEquals($r['category']->firstWhere('category', $cat->category)->price, $cat->items->sum('price'));
        }
        $this->assertSame(['Main' => ['Aglio E Olio', 'Chicken Pizza', 'Nasi Goreng'], 'Drinks' => ['Iced Tea', 'Hot Tea'], 'Modifier' => ['Extra Cheese']],
            $r['itemsPerCategory']->mapWithKeys(fn ($c) => [$c->category => $c->items->pluck('description')->all()])->all());

        // Discounted lines per department, larger first.
        $this->assertSame([['BEVERAGE', 1, 20000.0], ['FOOD', 1, 10000.0]],
            $r['discountDepartments']->map(fn ($d) => [$d->department, (int) $d->qty, (float) $d->amount])->all());

        // Profit: 440 000 - 30 000 discount - 139 000 cost.
        $p = $r['profit'];
        $this->assertEquals([440000, 30000, 410000, 139000, 271000], [$p->subtotal, $p->discount, $p->netSales, $p->totalCost, $p->profit]);
        $this->assertEqualsWithDelta(139000 / 410000 * 100, $p->costPercent, 1e-9);
    }

    public function test_payments_discounts_voids_and_no_sales(): void
    {
        $r = $this->summary()->all();

        // Effective payments, amount - change: the voided cash payment of #3003 and the payment of the void
        // check #3005 are cancelled amounts and left out; they stay in VOID PAYMENT and VOID CHECK below.
        $this->assertSame(['BCA Debit' => [1, 176000.0], 'CASH' => [2, 177000.0], 'Compliment' => [1, 0.0], 'QRIS BCA' => [2, 100000.0]],
            $r['payments']->mapWithKeys(fn ($p) => [$p->name => [(int) $p->qty, (float) $p->amount]])->all());
        $this->assertEquals($r['summary']->total, $r['payments']->sum('amount'), 'payments reconcile with the bill totals');
        $this->assertSame([['Leo', 'BCA Debit', 176000.0], ['Leo', 'CASH', 50000.0], ['Leo', 'QRIS BCA', 100000.0], ['Reza', 'CASH', 127000.0], ['Reza', 'Compliment', 0.0]],
            $r['cashiers']->map(fn ($c) => [$c->employee, $c->name, (float) $c->amount])->all());

        $this->assertSame([['Compliment 100%', 1, 20000.0], ['Disc 10%', 1, 10000.0]],
            $r['discounts']->map(fn ($d) => [$d->description, (int) $d->qty, (float) $d->amount])->all());

        $this->assertSame([['Hot Tea', -1.0, -15000.0]], $r['voids']->map(fn ($v) => [$v->description, (float) $v->qty, (float) $v->price])->all());
        $this->assertSame([3005], $r['voidChecks']->pluck('invoice_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame([[3003, 'CASH', 'Leo', 176000.0]],
            $r['voidPayments']->map(fn ($v) => [(int) $v->invoice_id, $v->description, $v->voidEmployee, (float) $v->amount])->all());

        // Duty meal counted; the Rp 0 compliment is left out (HAVING SUM(amount) <> 0).
        $this->assertSame([['Duty Meal', 1, 50000.0]], $r['noSales']->map(fn ($n) => [$n->name, (int) $n->qty, (float) $n->amount])->all());
        $this->assertSame([['Duty Meal', 1, 20000.0]], $r['noSalesCost']->map(fn ($n) => [$n->name, (int) $n->qty, (float) $n->cost])->all());

        $this->assertSame([3007], $r['outstanding']->pluck('invoice_id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_types_shifts_sections_and_month_to_date(): void
    {
        $r = $this->summary()->all();

        $this->assertSame([['DINE IN', 4, 343000.0], ['TAKE AWAY', 1, 110000.0]],
            $r['salesTypes']->map(fn ($t) => [$t->type, (int) $t->qty, (float) $t->total])->all());
        $this->assertSame([['Pagi', 1, 127000.0], ['Sore', 4, 326000.0]],
            $r['shifts']->map(fn ($s) => [$s->label, (int) $s->qty, (float) $s->total])->all());

        $this->assertSame(['HALL' => 167000.0, 'BALKON' => 110000.0, 'Other' => 176000.0, 'Take Away / No Table' => 0.0],
            $r['sectionRevenue']->mapWithKeys(fn ($s) => [$s->section => $s->total])->all());

        // From the 1st of the month: #2999 on the 8th, not #2990 in November.
        $this->assertSame([['2026-12-08', 1, 99000.0], ['2026-12-09', 5, 453000.0]],
            $r['monthToDate']->map(fn ($m) => [$m->day, (int) $m->qty, (float) $m->total])->all());
    }

    public function test_summary_reads_base_tables_once_per_source(): void
    {
        $this->summary()->all();

        $this->assertNotEmpty($this->quinosSql);
        foreach ($this->quinosSql as $sql) {
            // Read by date, the Quinos views take seconds whatever the range: spelled out on the base tables instead.
            $this->assertDoesNotMatchRegularExpression('/\bv_(sales|order|payment|discount|void_order)_index\b|\bv_nosales\b/', $sql);
        }
        // Department, Category, Discount per Department, Profit and Item per Category share one read of the item lines.
        $itemReads = array_filter($this->quinosSql, fn ($sql) => str_contains($sql, '"tbl_departments"'));
        $this->assertCount(2, $itemReads, 'item lines once, void lines once');
        // Every period query on tbl_sales also bounds the indexed month column.
        $dated = array_filter($this->quinosSql, fn ($sql) => preg_match('/"(s|cs|tbl_sales)"\."date" between/', $sql));
        foreach ($dated as $sql) {
            $this->assertStringContainsString('"dateIndex" between', $sql);
        }
        $this->assertLessThanOrEqual(26, count($this->quinosSql));
    }

    public function test_summary_sales_page_export_and_print_render(): void
    {
        $user = $this->staff(['summarySales.index', 'summarySales.export', 'print.summarySales']);
        $q = http_build_query(self::DAY);

        $this->as($user)->get("/summary-sales?$q")->assertOk()
            ->assertSeeInOrder(['453.000', 'Duty Meal', '50.000'], false);
        $this->as($user)->get("/print/summary-sales?$q&items=1")->assertOk()->assertSee('Aglio E Olio');

        $cells = $this->xlsx($this->as($user)->get("/summary-sales/export?$q"));
        $total = array_values(array_filter($cells, fn ($r) => $r[0] === 'TOTAL'));
        $this->assertEquals(453000, $total[0][1]);
    }

    // ───────────────────────── Sales ─────────────────────────

    public function test_sales_kpis_and_payment_breakdown_cover_every_bill_of_the_period(): void
    {
        $v = $this->salesPage(self::DAY + ['q' => 'Balkon']);   // a filter does not change the cards

        // Closed, non-void bills of the day, invoiced or not: #3001-#3004, #3006 and the duty meal.
        $this->assertSame([6, 503000.0, 490000.0, 30000.0, 5500.0, 37550.0],
            [(int) $v['kpi']->trxCount, (float) $v['kpi']->grossSales, (float) $v['kpi']->subtotalTotal,
             (float) $v['kpi']->discountTotal, (float) $v['kpi']->serviceTotal, (float) $v['kpi']->taxTotal]);

        // Each payment line in its own bucket: #3002's cash in CASH and its QRIS in QRIS; #3003's voided cash
        // nowhere; the duty meal and the Rp 0 compliment in OTHER. Count = bills that used the bucket.
        $this->assertSame([
            'CASH'  => ['trxCount' => 2, 'amountTotal' => 177000.0],
            'EDC'   => ['trxCount' => 1, 'amountTotal' => 176000.0],
            'QRIS'  => ['trxCount' => 2, 'amountTotal' => 100000.0],
            'OTHER' => ['trxCount' => 2, 'amountTotal' => 50000.0],
        ], $v['paymentBreakdown']);
        $this->assertEquals($v['kpi']->grossSales, array_sum(array_column($v['paymentBreakdown'], 'amountTotal')), 'cards = paid = gross here');
    }

    public function test_worked_example_mixed_payment_with_change_and_a_voided_payment(): void
    {
        $v = $this->salesPage(self::TODAY);
        $rows = collect($v['rows']->items())->keyBy('invoice_id');

        // 300 000 received - 50 000 change + 250 000 debit = 500 000: balanced, not 2 x 500 000.
        // (MySQL lists the methods sorted; SQLite's GROUP_CONCAT(DISTINCT) cannot, so compare them sorted.)
        $methods = explode(', ', $rows[3008]->paymentMethod);
        sort($methods);
        $this->assertSame(['MIXED', ['BCA Debit', 'CASH'], 500000.0], [$rows[3008]->paymentBucket, $methods, $rows[3008]->paid_total]);
        $this->assertSame(['CASH', 'CASH', 400000.0], [$rows[3009]->paymentBucket, $rows[3009]->paymentMethod, $rows[3009]->paid_total]);
        $this->assertSame(['EDC', 'BCA Debit', 92997.0], [$rows[3010]->paymentBucket, $rows[3010]->paymentMethod, $rows[3010]->paid_total]);

        // Cash 250 000 + 400 000; debit 250 000 + 92 997; the voided 500 000 debit nowhere.
        $this->assertSame([
            'CASH'  => ['trxCount' => 2, 'amountTotal' => 650000.0],
            'EDC'   => ['trxCount' => 2, 'amountTotal' => 342997.0],
            'QRIS'  => ['trxCount' => 0, 'amountTotal' => 0.0],
            'OTHER' => ['trxCount' => 0, 'amountTotal' => 0.0],
        ], $v['paymentBreakdown']);
        $paid = $rows->sum('paid_total');
        $this->assertEquals($paid, array_sum(array_column($v['paymentBreakdown'], 'amountTotal')), 'cards = paid total');
        $this->assertEquals(984000 + 9000 - 3, $paid, 'gross + overpaid - outstanding');

        $user = $this->staff(['sales.index']);
        $json = $this->as($user)->getJson('/sales/3008/receipt')->assertOk()->json();
        $this->assertEquals([
            ['bucket' => 'CASH', 'method' => 'CASH', 'received' => 300000, 'changeAmount' => 50000, 'amount' => 250000],
            ['bucket' => 'EDC', 'method' => 'BCA Debit', 'received' => 250000, 'changeAmount' => 0, 'amount' => 250000],
        ], $json['payments']);
        $this->assertEquals([500000, 500000, 0, 'balanced'], [$json['paid_total'], $json['bill_total'], $json['diff'], $json['balance']]);
        $this->assertEquals([9000, 'overpaid'], array_values(array_intersect_key($this->as($user)->getJson('/sales/3009/receipt')->json(), ['diff' => 1, 'balance' => 1])));
        $this->assertEquals([-3, 'outstanding'], array_values(array_intersect_key($this->as($user)->getJson('/sales/3010/receipt')->json(), ['diff' => 1, 'balance' => 1])));

        $cells = $this->xlsx($this->as($user)->get('/sales/export?' . http_build_query(self::TODAY + ['sort' => 'datetime_asc'])));
        $data = array_slice($cells, array_search('Invoice ID', array_column($cells, 0), true) + 1, 3);
        // Total, Paid Total, Diff (paid - total: negative = outstanding, positive = overpaid).
        $this->assertEquals([[3008, 500000, 500000, 0], [3009, 391000, 400000, 9000], [3010, 93000, 92997, -3]],
            array_map(fn ($r) => [$r[0], $r[11], $r[12], $r[13]], $data));

        // The printed receipt shows what was handed over and the change recorded.
        $this->as($user)->get('/print/receipt/3008')->assertOk()
            ->assertSeeInOrder(['CASH', '300.000', 'BCA Debit', '250.000', 'Change', '50.000'], false);

        // Summary Sales of the day: effective payments only, the voided debit in VOID PAYMENT.
        $r = SummarySalesReport::forRange(Carbon::parse('2026-12-10')->startOfDay(), Carbon::parse('2026-12-10')->endOfDay())->all();
        $this->assertSame(['BCA Debit' => [2, 342997.0], 'CASH' => [2, 650000.0]],
            $r['payments']->mapWithKeys(fn ($p) => [$p->name => [(int) $p->qty, (float) $p->amount]])->all());
        $this->assertSame([[3008, 'BCA Debit', 500000.0]],
            $r['voidPayments']->map(fn ($p) => [(int) $p->invoice_id, $p->description, (float) $p->amount])->all());
    }

    public function test_sales_rows_payment_summary_filters_and_search(): void
    {
        $rows = collect($this->salesPage(self::DAY)['rows']->items())->keyBy(fn ($r) => $r->invoice_id ?? 'none');

        $this->assertSame([3006, 3004, 3003, 3002, 3001, 'none'], $rows->keys()->all(), 'newest first');
        $this->assertSame(['CASH', 'CASH', 127000.0], [$rows[3001]->paymentBucket, $rows[3001]->paymentMethod, $rows[3001]->paid_total]);
        $this->assertSame(['MIXED', 'CASH, QRIS BCA', 110000.0], [$rows[3002]->paymentBucket, $rows[3002]->paymentMethod, $rows[3002]->paid_total]);
        // The voided cash payment pays nothing and no longer makes the bill MIXED.
        $this->assertSame(['EDC', 'BCA Debit', 176000.0], [$rows[3003]->paymentBucket, $rows[3003]->paymentMethod, $rows[3003]->paid_total]);
        // A bill without an invoice number shows its own recorded payment (it had none before v1.1.2).
        $this->assertSame(['OTHER', 'Duty Meal', 50000.0, 'Reza'], [$rows['none']->paymentBucket, $rows['none']->paymentMethod, $rows['none']->paid_total, $rows['none']->cashier]);
        $this->assertSame(['invoice_id', 'created', 'closedTime', 'tableName', 'subtotal', 'discountAmount', 'serviceChargeAmount',
            'tax1Amount', 'total', 'cashierName', 'paymentBucket', 'paymentMethod', 'paid_total', 'cashier'], array_keys((array) $rows[3001]));
        $this->assertEquals(11550, $rows[3001]->tax1Amount);

        $ids = fn (array $q) => collect($this->salesPage(self::DAY + $q)['rows']->items())->pluck('invoice_id')->all();
        $this->assertSame([3001], $ids(['payment_type' => 'cash']));
        $this->assertSame([3004], $ids(['payment_type' => 'qris']));
        $this->assertSame([3003], $ids(['payment_type' => 'edc']));
        $this->assertSame([3006, 3002, null], $ids(['payment_type' => 'other']), 'MIXED and OTHER, as the rows show them');
        $this->assertSame([], $ids(['q' => 'debit', 'payment_type' => 'cash']), 'a voided method is not searched');
        $this->assertSame([3004, 3002], $ids(['q' => 'qris']));
        $this->assertSame([3002], $ids(['q' => 'balkon']));
        $this->assertSame([3004, 3001], $ids(['outlet' => 'HALL']));
        $this->assertSame([null, 3006], $ids(['outlet' => 'OTHER', 'sort' => 'total_desc']), 'no table or not HALL/Balkon/VIP');
        $this->assertSame([3002], $ids(['q' => 'cash', 'outlet' => 'balkon', 'sort' => 'datetime_asc']));
    }

    public function test_sales_pages_bills_first_and_reads_payments_only_for_the_page(): void
    {
        $this->addCashBills(20, '2026-12-09 09:00:00');   // 26 bills, all at the same time: ties
        $this->quinosSql = [];

        $page1 = $this->salesPage(self::DAY)['rows'];
        $this->assertSame([26, 16], [$page1->total(), $page1->count()]);
        $this->assertLessThanOrEqual(5, count($this->quinosSql));
        $byIds = array_values(array_filter($this->quinosSql, fn ($sql) => str_contains($sql, '"s"."id" in (')));
        $this->assertCount(1, $byIds, 'payments read for the bills on the page only');
        $this->assertMatchesRegularExpression('/"s"\."id" in \(\?(, \?){15}\)/', $byIds[0], 'the 16 bills of the page');

        // Equal times: the bill id keeps one fixed order, so no bill is on both pages.
        foreach (['datetime_desc', 'datetime_asc', 'total_asc', 'total_desc'] as $sort) {
            $seen = [];
            foreach ([1, 2] as $page) {
                foreach ($this->salesPage(self::DAY + ['sort' => $sort, 'page' => $page])['rows']->items() as $r) {
                    $seen[] = ($r->invoice_id ?? 'none') . '|' . $r->closedTime;
                }
            }
            $this->assertCount(26, array_unique($seen), $sort);
        }
    }

    public function test_sales_export_keeps_its_columns_and_matches_the_list(): void
    {
        $user = $this->staff(['sales.index']); // export and receipt use the page's permission
        $cells = $this->xlsx($this->as($user)->get('/sales/export?' . http_build_query(self::DAY + ['sort' => 'datetime_asc'])));

        $header = array_search('Invoice ID', array_column($cells, 0), true);
        $this->assertSame(['Invoice ID', 'Date', 'Closed Time', 'Table', 'Cashier', 'Payment Bucket', 'Payment Method',
            'Subtotal', 'Discount', 'Service', 'Tax', 'Total', 'Paid Total', 'Diff'], $cells[$header]);
        $data = array_slice($cells, $header + 1, 6);
        $this->assertEquals([null, 3001, 3002, 3003, 3004, 3006], array_column($data, 0));
        // Paid Total = what the payment lines paid, Diff = paid - total.
        $this->assertEquals(['OTHER', 'Duty Meal', 50000, 0, 0, 0, 50000, 50000, 0], array_slice($data[0], 5));
        $this->assertEquals(['CASH', 'CASH', 120000, 10000, 5500, 11550, 127000, 127000, 0], array_slice($data[1], 5));
        $this->assertEquals([110000, 110000, 0], array_slice($data[2], 11), 'split payment: not 2 x the bill');
        $this->assertEquals(['EDC', 'BCA Debit', 160000, 0, 0, 16000, 176000, 176000, 0], array_slice($data[3], 5));

        $filtered = $this->xlsx($this->as($user)->get('/sales/export?' . http_build_query(self::DAY + ['payment_type' => 'other'])));
        $this->assertEquals([3006, 3002], array_values(array_filter(array_column($filtered, 0), 'is_numeric')));
    }

    public function test_receipt_reads_the_invoice_lines_and_payments(): void
    {
        $user = $this->staff(['sales.index']);
        $json = $this->as($user)->getJson('/sales/3001/receipt')->assertOk()->json();

        $this->assertSame(['Nasi Goreng', 'Hot Tea', 'Extra Cheese'], array_column($json['items'], 'description'));
        $this->assertEquals([2, 1, 1], array_column($json['items'], 'quantity'));
        $this->assertEquals([['bucket' => 'CASH', 'method' => 'CASH', 'received' => 130000, 'changeAmount' => 3000, 'amount' => 127000]], $json['payments']);
        $this->assertEquals([127000, 127000, 0, 'balanced'], [$json['paid_total'], $json['bill_total'], $json['diff'], $json['balance']]);
        $this->assertArrayNotHasKey('sales_id', $json['sale']);
        $this->assertSame(['BCA Debit'], array_column($this->as($user)->getJson('/sales/3003/receipt')->json('payments'), 'method'), 'voided cash left out');

        $this->as($user)->getJson('/sales/424242/receipt')->assertNotFound();
        $this->as($user)->getJson('/sales/0/receipt')->assertNotFound();
        $this->as($user)->getJson('/sales/03001/receipt')->assertNotFound();
        foreach ($this->quinosSql as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\bv_(order|payment)_index\b/', $sql);
        }
    }

    // ───────────────────────── /sales/{invoiceId} and the today restriction ─────────────────────────

    public function test_invoice_page_shows_the_receipt_of_that_invoice_only(): void
    {
        $user = $this->staff(['sales.index']);

        $this->as($user)->get('/sales/3008')->assertOk()->assertViewIs('sales.receipt')
            ->assertViewHas('paid_total', 500000.0)->assertViewHas('diff', 0.0)
            ->assertSeeInOrder(['Invoice #3008', 'CASH', '250.000', 'Received 300.000', 'change 50.000', 'BCA Debit', '250.000',
                'Bill Total', '500.000', 'Paid Total', '500.000', 'Balanced'], false);
        $this->as($user)->get('/sales/3009')->assertOk()->assertSeeInOrder(['Overpaid', '9.000'], false);
        $this->as($user)->get('/sales/3010')->assertOk()->assertSeeInOrder(['Outstanding', '-3'], false);
        $this->assertSame('/sales/3001', parse_url(route('sales.show', 3001), PHP_URL_PATH), 'route name kept');

        // Unknown, zero, zero-padded or non-numeric numbers never reach another bill (the duty meal has none).
        foreach (['/sales/424242', '/sales/0', '/sales/03001', '/sales/abc', '/sales/3001x'] as $url) {
            $this->as($user)->get($url)->assertNotFound();
        }
        $this->as($user)->get('/sales/3005')->assertNotFound(); // void check, as the receipt
        $this->as($this->staff(['summarySales.index']))->get('/sales/3001')->assertForbidden();
    }

    public function test_restricted_users_cannot_open_todays_invoices_by_url(): void
    {
        $restricted = $this->staff(['sales.index'], restricted: true);
        $yesterday = '?end=2026-12-09&start=2026-12-09'; // where the today restriction sends an invoice link

        // The middleware moves the (absent) period to yesterday; the bill's own day still decides.
        $this->as($restricted)->get('/sales/3008')->assertRedirect('/sales/3008' . $yesterday);
        $this->as($restricted)->get('/sales/3008' . $yesterday)->assertForbidden();
        $this->as($restricted)->getJson('/sales/3008/receipt' . $yesterday)->assertForbidden();
        $this->as($restricted)->get('/print/receipt/3008')->assertForbidden();

        // Yesterday's invoices stay open to them.
        $this->as($restricted)->get('/sales/3001' . $yesterday)->assertOk();
        $this->as($restricted)->getJson('/sales/3001/receipt' . $yesterday)->assertOk();
        $this->as($restricted)->get('/print/receipt/3001')->assertOk();

        // Unrestricted users see today's invoices; restricted ones once the day is closed.
        $this->as($this->staff(['sales.index']))->getJson('/sales/3008/receipt')->assertOk();
        DB::connection('reports_mysql')->table('tbl_daily_procedures')->insert(['date' => '2026-12-10', 'closedBy_id' => 1]);
        $this->as($restricted)->getJson('/sales/3008/receipt')->assertOk();
        $this->as($restricted)->get('/sales/3008')->assertOk()->assertSee('Invoice #3008');
        $this->as($restricted)->get('/print/receipt/3008')->assertOk();
    }

    // ───────────────────────── Helpers ─────────────────────────

    private function summary(): SummarySalesReport
    {
        return SummarySalesReport::forRange(Carbon::parse('2026-12-09')->startOfDay(), Carbon::parse('2026-12-09')->endOfDay());
    }

    private function salesPage(array $query): array
    {
        $response = $this->as($this->staff(['sales.index']))->get('/sales?' . http_build_query($query))->assertOk();

        return ['rows' => $response->viewData('rows'), 'kpi' => $response->viewData('kpi'),
                'paymentBreakdown' => $response->viewData('paymentBreakdown')];
    }

    private function staff(array $routes, bool $restricted = false): StaffUser
    {
        $user = StaffUser::create(['name' => 'Sales', 'username' => 's' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true,
            'restrict_today_report' => $restricted]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    /** @return list<list<mixed>> non-empty rows of every sheet */
    private function xlsx($response): array
    {
        $response->assertOk();
        $file = tempnam(sys_get_temp_dir(), 'x') . '.xlsx';
        file_put_contents($file, $response->streamedContent());
        $rows = [];
        foreach (IOFactory::load($file)->getAllSheets() as $sheet) {
            foreach ($sheet->toArray(null, true, false, false) as $row) {
                if (array_filter($row, fn ($c) => $c !== null && $c !== '') !== []) {
                    $rows[] = $row;
                }
            }
        }
        unlink($file);

        return $rows;
    }

    private function addCashBills(int $n, string $date): void
    {
        $db = DB::connection('reports_mysql');
        for ($i = 0; $i < $n; $i++) {
            $id = 100 + $i;
            $db->table('tbl_invoices')->insert(['id' => 4000 + $i]);
            $db->table('tbl_sales')->insert($this->bill($id, 4000 + $i, $date, ['subtotal' => 10000, 'total' => 10000],
                ['closedTime' => sprintf('2026-12-09 09:%02d:00', $i)]));
            $db->table('tbl_sales_lines')->insert($this->line(1000 + $i, $id, 3, null, 'CASH', 0, 0,
                ['paymentMethod_id' => 1, 'amount' => 10000]));
        }
    }

    private function bill(int $id, ?int $invoice, string $date, array $money, array $extra = []): array
    {
        return $extra + $money + [
            'id' => $id, 'invoice_id' => $invoice, 'date' => $date, 'dateIndex' => (int) substr(str_replace('-', '', $date), 0, 6),
            'type' => 'DINE IN', 'tableName' => 'HALL A1', 'pax' => 1, 'closed' => 1, 'voidCheck' => 0,
            'subtotal' => 0, 'discountAmount' => 0, 'serviceChargeAmount' => 0, 'tax1Amount' => 0, 'tax2Amount' => 0, 'tax3Amount' => 0,
            'roundingAmount' => 0, 'deliveryCharge' => 0, 'extraCharge' => 0, 'total' => 0,
            'closedBy_id' => 2, 'cashierName' => 'Reza', 'shiftNo' => 2, 'shiftName' => 'Sore',
            'closedTime' => $date, 'voidReason' => null, 'printCount' => 1,
        ];
    }

    private function line(int $id, int $sales, int $type, ?int $item, string $desc, float $q, float $price, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'sales_id' => $sales, 'type' => $type, 'parent_id' => null, 'item_id' => $item, 'description' => $desc,
            'quantity' => $q, 'voidQuantity' => 0, 'unitPrice' => $price, 'unitCost' => 0, 'discountAmount' => 0,
            'amount' => 0, 'changeAmount' => 0, 'created' => '2026-12-09 12:05:00', 'employee_id' => 1,
            'paymentMethod_id' => null, 'discount_id' => null, 'voidPayment' => 0, 'voidEmployee' => null,
            'paymentMethodName' => null, 'remark' => null, 'voidReason' => null,
        ];
    }

    private function seedQuinos(): void
    {
        $s = Schema::connection('reports_mysql');
        $s->create('tbl_departments', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_categories', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('department_id'); });
        $s->create('tbl_items', function ($t) { $t->integer('id'); $t->string('code')->nullable(); $t->integer('category_id'); $t->boolean('noReport')->default(0); });
        $s->create('tbl_employees', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_customers', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_invoices', function ($t) { $t->integer('id'); });
        $s->create('tbl_discounts', function ($t) { $t->integer('id'); });
        $s->create('tbl_payment_methods', function ($t) { $t->integer('id'); $t->string('name'); $t->string('type'); $t->boolean('noSales')->default(0); });
        $s->create('tbl_tables', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('section_id')->nullable(); });
        $s->create('tbl_sections', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('position'); });
        $s->create('tbl_daily_procedures', function ($t) { $t->date('date'); $t->integer('closedBy_id')->nullable(); });
        $s->create('tbl_ar_payments', function ($t) {
            $t->integer('id'); $t->integer('sales_id')->nullable(); $t->dateTime('date'); $t->double('amount');
            foreach (['paymentDescription', 'paymentRemark', 'tableName', 'customerName'] as $c) { $t->string($c)->nullable(); }
            $t->integer('invoiceId')->nullable();
        });
        $s->create('tbl_sales', function ($t) {
            $t->integer('id'); $t->integer('invoice_id')->nullable(); $t->dateTime('date'); $t->bigInteger('dateIndex')->nullable();
            $t->string('type')->nullable(); $t->string('tableName')->nullable(); $t->integer('pax')->default(0);
            $t->boolean('closed')->default(1); $t->boolean('voidCheck')->default(0);
            foreach (['subtotal', 'discountAmount', 'serviceChargeAmount', 'tax1Amount', 'tax2Amount', 'tax3Amount',
                'roundingAmount', 'deliveryCharge', 'extraCharge', 'total'] as $money) {
                $t->double($money)->default(0);
            }
            $t->integer('closedBy_id')->nullable(); $t->integer('customer_id')->nullable(); $t->string('cashierName')->nullable();
            $t->integer('shiftNo')->nullable(); $t->string('shiftName')->nullable(); $t->string('customerName')->nullable();
            $t->string('memberName')->nullable(); $t->dateTime('closedTime')->nullable(); $t->dateTime('created')->nullable();
            $t->string('voidReason')->nullable(); $t->integer('printCount')->default(0);
        });
        $s->create('tbl_sales_lines', function ($t) {
            $t->integer('id'); $t->integer('sales_id'); $t->integer('type'); $t->integer('parent_id')->nullable();
            $t->integer('item_id')->nullable(); $t->string('description')->nullable();
            $t->double('quantity'); $t->double('voidQuantity')->default(0); $t->double('unitPrice')->default(0); $t->double('unitCost')->default(0);
            $t->double('discountAmount')->default(0); $t->double('amount')->default(0); $t->double('changeAmount')->default(0);
            $t->dateTime('created')->nullable(); $t->integer('employee_id')->nullable(); $t->integer('paymentMethod_id')->nullable();
            $t->integer('discount_id')->nullable(); $t->boolean('voidPayment')->default(0); $t->string('voidEmployee')->nullable();
            $t->string('paymentMethodName')->nullable(); $t->string('remark')->nullable(); $t->string('voidReason')->nullable();
        });

        $db = DB::connection('reports_mysql');
        $db->table('tbl_departments')->insert([['id' => 1, 'name' => 'FOOD'], ['id' => 2, 'name' => 'BEVERAGE'], ['id' => 3, 'name' => 'OTHER']]);
        $db->table('tbl_categories')->insert([['id' => 10, 'name' => 'Main', 'department_id' => 1], ['id' => 20, 'name' => 'Drinks', 'department_id' => 2],
            ['id' => 30, 'name' => 'Modifier', 'department_id' => 3]]);
        foreach ([[1, 'AG1', 10, 0], [2, 'PZ1', 10, 0], [3, 'IT1', 20, 0], [6, 'NG1', 10, 0], [7, 'HT1', 20, 0], [52, null, 30, 0], [53, null, 30, 1]] as [$id, $code, $cat, $noReport]) {
            $db->table('tbl_items')->insert(['id' => $id, 'code' => $code, 'category_id' => $cat, 'noReport' => $noReport]);
        }
        $db->table('tbl_employees')->insert([['id' => 1, 'name' => 'Leo'], ['id' => 2, 'name' => 'Reza']]);
        foreach ([3001, 3002, 3003, 3004, 3005, 3006, 3007, 3008, 3009, 3010, 2999, 2990] as $inv) {
            $db->table('tbl_invoices')->insert(['id' => $inv]);
        }
        $db->table('tbl_discounts')->insert([['id' => 1], ['id' => 2]]);
        foreach ([[1, 'CASH', 'CASH', 0], [2, 'QRIS', 'CARD', 0], [3, 'DEBIT', 'CARD', 0], [4, 'Duty Meal', 'OTHER', 1], [5, 'Compliment', 'OTHER', 1]] as [$id, $name, $type, $noSales]) {
            $db->table('tbl_payment_methods')->insert(['id' => $id, 'name' => $name, 'type' => $type, 'noSales' => $noSales]);
        }
        $db->table('tbl_sections')->insert([['id' => 1, 'name' => 'HALL', 'position' => 1], ['id' => 2, 'name' => 'BALKON', 'position' => 2]]);
        $db->table('tbl_tables')->insert([['id' => 1, 'name' => 'HALL A1', 'section_id' => 1], ['id' => 2, 'name' => 'HALL A2', 'section_id' => 1],
            ['id' => 3, 'name' => 'Balkon B2', 'section_id' => 2]]);

        $day = '2026-12-09';
        foreach ([
            $this->bill(1, 3001, "$day 12:00:00", ['subtotal' => 120000, 'discountAmount' => 10000, 'serviceChargeAmount' => 5500,
                'tax1Amount' => 11550, 'roundingAmount' => -50, 'total' => 127000], ['pax' => 2, 'shiftNo' => 1, 'shiftName' => 'Pagi']),
            $this->bill(2, 3002, "$day 13:00:00", ['subtotal' => 100000, 'tax1Amount' => 10000, 'total' => 110000],
                ['type' => 'TAKE AWAY', 'tableName' => 'Balkon B2', 'closedBy_id' => 1, 'cashierName' => 'Leo']),
            $this->bill(3, 3003, "$day 14:00:00", ['subtotal' => 160000, 'tax1Amount' => 16000, 'total' => 176000],
                ['tableName' => 'VIP 1', 'pax' => 4, 'closedBy_id' => 1, 'cashierName' => 'Leo']),
            $this->bill(4, 3004, "$day 15:00:00", ['subtotal' => 40000, 'total' => 40000], ['tableName' => 'HALL A2', 'pax' => 2]),
            $this->bill(5, null, "$day 08:00:00", ['subtotal' => 50000, 'total' => 50000], ['tableName' => null]),
            $this->bill(6, 3005, "$day 16:00:00", ['subtotal' => 30000, 'total' => 30000], ['voidCheck' => 1, 'voidReason' => 'Customer cancel']),
            $this->bill(7, 3006, "$day 17:00:00", ['subtotal' => 20000, 'discountAmount' => 20000, 'total' => 0], ['tableName' => '']),
            $this->bill(8, 3007, "$day 18:00:00", ['subtotal' => 25000, 'total' => 25000], ['closed' => 0]),
            $this->bill(9, 2999, '2026-12-08 12:00:00', ['subtotal' => 99000, 'total' => 99000]),
            $this->bill(10, 2990, '2026-11-30 12:00:00', ['subtotal' => 77000, 'total' => 77000]),
            $this->bill(11, 3008, '2026-12-10 09:00:00', ['subtotal' => 500000, 'total' => 500000], ['tableName' => 'VIP 2', 'closedBy_id' => 1, 'cashierName' => 'Leo']),
            $this->bill(12, 3009, '2026-12-10 09:30:00', ['subtotal' => 391000, 'total' => 391000], ['tableName' => 'HALL A3']),
            $this->bill(13, 3010, '2026-12-10 09:45:00', ['subtotal' => 93000, 'total' => 93000], ['tableName' => 'HALL A4']),
        ] as $row) {
            $db->table('tbl_sales')->insert($row);
        }

        $pay = fn (int $id, int $sales, int $method, string $desc, float $amount, array $extra = []) =>
            $this->line($id, $sales, 3, null, $desc, 0, 0, $extra + ['paymentMethod_id' => $method, 'amount' => $amount]);
        foreach ([
            // #3001: 2 x Nasi Goreng (line discount 10 000), Hot Tea 2 ordered 1 voided, paid and free modifiers.
            $this->line(1, 1, 1, 6, 'Nasi Goreng', 2, 50000, ['unitCost' => 20000, 'discountAmount' => 10000]),
            $this->line(2, 1, 1, 7, 'Hot Tea', 2, 15000, ['unitCost' => 3000, 'voidQuantity' => 1]),
            $this->line(3, 1, 1, 7, 'Hot Tea', -1, 15000, ['voidReason' => 'Wrong order']),
            $this->line(4, 1, 1, 52, 'Extra Cheese', 1, 5000, ['unitCost' => 1000, 'parent_id' => 1]),
            $this->line(5, 1, 1, 53, '~ No Sugar', 1, 0, ['parent_id' => 2]),
            $this->line(6, 1, 2, null, 'Disc 10%', 0, 0, ['amount' => 10000, 'discount_id' => 1]),
            $pay(7, 1, 1, 'CASH', 130000, ['changeAmount' => 3000, 'employee_id' => 2]),
            // #3002: split cash + QRIS.
            $this->line(8, 2, 1, 2, 'Chicken Pizza', 1, 100000, ['unitCost' => 30000]),
            $pay(9, 2, 1, 'CASH', 50000),
            $pay(10, 2, 2, 'QRIS BCA', 60000),
            // #3003: EDC, after a cash payment that was voided.
            $this->line(11, 3, 1, 1, 'Aglio E Olio', 2, 80000, ['unitCost' => 25000]),
            $pay(12, 3, 3, 'BCA Debit', 176000),
            $pay(13, 3, 1, 'CASH', 176000, ['voidPayment' => 1, 'voidEmployee' => 'Leo', 'created' => '2026-12-09 14:05:00']),
            // #3004: QRIS.
            $this->line(14, 4, 1, 3, 'Iced Tea', 2, 20000, ['unitCost' => 5000]),
            $pay(15, 4, 2, 'QRIS BCA', 40000),
            // Duty meal: no invoice, paid with a no-sales method.
            $this->line(16, 5, 1, 6, 'Nasi Goreng', 1, 50000, ['unitCost' => 20000]),
            $pay(17, 5, 4, 'Duty Meal', 50000, ['employee_id' => 2]),
            // #3005: voided check.
            $this->line(18, 6, 1, 2, 'Chicken Pizza', 1, 30000),
            $pay(19, 6, 1, 'CASH', 30000, ['employee_id' => 2]),
            // #3006: compliment, Rp 0.
            $this->line(20, 7, 1, 3, 'Iced Tea', 1, 20000, ['unitCost' => 5000, 'discountAmount' => 20000]),
            $this->line(21, 7, 2, null, 'Compliment 100%', 0, 0, ['amount' => 20000, 'discount_id' => 2]),
            $pay(22, 7, 5, 'Compliment', 0, ['employee_id' => 2]),
            // #3007 open; #2999 and #2990 outside the day.
            $this->line(23, 8, 1, 3, 'Iced Tea', 1, 25000),
            $pay(24, 9, 1, 'CASH', 99000, ['created' => '2026-12-08 12:05:00']),
            $pay(25, 10, 1, 'CASH', 77000, ['created' => '2026-11-30 12:05:00']),
            // 2026-12-10. #3008: a 500 000 debit voided (Quinos clears the method), then cash + debit.
            $this->line(26, 11, 1, 1, 'Aglio E Olio', 5, 100000, ['created' => '2026-12-10 08:50:00']),
            $this->line(27, 11, 3, null, 'BCA Debit', 0, 0, ['amount' => 500000, 'voidPayment' => 1, 'voidEmployee' => 'Leo', 'created' => '2026-12-10 08:55:00']),
            $pay(28, 11, 1, 'CASH', 300000, ['changeAmount' => 50000, 'created' => '2026-12-10 08:58:00']),
            $pay(29, 11, 3, 'BCA Debit', 250000, ['created' => '2026-12-10 08:59:00']),
            // #3009 overpaid (change not recorded), #3010 short by 3.
            $pay(30, 12, 1, 'CASH', 400000, ['created' => '2026-12-10 09:30:00']),
            $pay(31, 13, 3, 'BCA Debit', 92997, ['created' => '2026-12-10 09:45:00']),
        ] as $row) {
            $db->table('tbl_sales_lines')->insert($row);
        }
    }
}
