<?php

namespace Tests\Feature;

use App\Services\DashboardReport;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\SummarySalesReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\QuinosSalesFixture;
use Tests\TestCase;

/**
 * Dashboard (v1.1.3) against the SQLite stand-in of the Quinos tables in QuinosSalesFixture.
 * Figures are worked out by hand from the fixture's bills, then reconciled with Summary
 * Sales and Sales on the same data.
 *
 * 2026-12-09, invoiced closed non-void bills: #3001 (127 000), #3002 (110 000),
 * #3003 (176 000), #3004 (40 000), #3006 (Rp 0 compliment). Not counted: the duty meal
 * (no invoice), the void check #3005, the open bill #3007.
 */
class DashboardReportTest extends TestCase
{
    use IsolatedReportDatabases;
    use QuinosSalesFixture;

    /** @var list<string> */
    private array $quinosSql = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Jakarta'));
        $this->seedQuinos();

        // MySQL's HOUR() for the SQLite stand-in (hourly chart).
        $pdo = DB::connection('reports_mysql')->getPdo();
        $hour = fn ($v) => $v === null ? null : (int) substr((string) $v, 11, 2);
        method_exists($pdo, 'createFunction') ? $pdo->createFunction('HOUR', $hour, 1) : $pdo->sqliteCreateFunction('HOUR', $hour, 1);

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

    public function test_cards_are_the_recorded_bill_values(): void
    {
        $k = $this->report('2026-12-09')['kpi'];

        // Gross = subtotals; Net = subtotal - discount; Total Sales = bill totals (service, tax, rounding in).
        $this->assertEquals([5, 440000, 30000, 410000, 453000, 90600, 10, 45300],
            [$k->trx, $k->grossSales, $k->discount, $k->netSales, $k->total, $k->avgTicket, $k->totalPax, $k->avgPerPax]);
    }

    public function test_item_charts_are_sold_lines_before_discount(): void
    {
        $r = $this->report('2026-12-09');

        // Partial void counted once (2 - 1), the void line, the free modifier and the duty meal left out,
        // the paid modifier kept (department OTHER).
        $this->assertSame([['FOOD', 360000.0, 5.0], ['BEVERAGE', 75000.0, 4.0], ['OTHER', 5000.0, 1.0]], $this->rows($r['byDept'], 'name', 'total', 'qty'));
        $this->assertSame([['Main', 360000.0, 5.0], ['Drinks', 75000.0, 4.0], ['Modifier', 5000.0, 1.0]], $this->rows($r['byCategory'], 'name', 'total', 'qty'));
        // By quantity; equal quantities in name order. Iced Tea: #3004 (2) and the compliment #3006 (1).
        $this->assertSame([['Iced Tea', 3.0, 60000.0], ['Aglio E Olio', 2.0, 160000.0], ['Nasi Goreng', 2.0, 100000.0],
            ['Chicken Pizza', 1.0, 100000.0], ['Extra Cheese', 1.0, 5000.0], ['Hot Tea', 1.0, 15000.0]],
            $this->rows($r['topProducts'], 'name', 'qty', 'total'));
        $this->assertSame(['name', 'total', 'qty'], array_keys((array) $r['byDept'][0]), 'same fields as before');
        $this->assertSame(['name', 'qty', 'total'], array_keys((array) $r['topProducts'][0]));

        // Revenue view: its own top 10 by revenue (equal revenue in name order), same rows and figures.
        $this->assertSame([['Aglio E Olio', 2.0, 160000.0], ['Chicken Pizza', 1.0, 100000.0], ['Nasi Goreng', 2.0, 100000.0],
            ['Iced Tea', 3.0, 60000.0], ['Hot Tea', 1.0, 15000.0], ['Extra Cheese', 1.0, 5000.0]],
            $this->rows($r['topRevenue'], 'name', 'qty', 'total'));
        $this->assertSame(['name', 'qty', 'total'], array_keys((array) $r['topRevenue'][0]));
    }

    public function test_each_top_ten_is_ranked_by_its_own_metric(): void
    {
        // 12 named items: the two rankings must differ, and each keeps only its own 10 largest.
        $db = DB::connection('reports_mysql');
        foreach (range(1, 12) as $i) {
            // Item i: quantity i, revenue (13 - i) x 1 000: the most sold earns the least.
            $db->table('tbl_sales_lines')->insert($this->line(100 + $i, 1, 1, 6, "Bulk $i", $i, (13 - $i) * 1000 / $i));
        }
        $r = $this->report('2026-12-09');

        $qty = collect($r['topProducts'])->pluck('qty')->all();
        $rev = collect($r['topRevenue'])->pluck('total')->all();
        $this->assertCount(10, $qty);
        $this->assertCount(10, $rev);
        $this->assertSame($qty, collect($qty)->sortDesc()->values()->all(), 'quantity view descending');
        $this->assertSame($rev, collect($rev)->sortDesc()->values()->all(), 'revenue view descending');
        $this->assertSame('Bulk 12', $r['topProducts'][0]->name);
        $this->assertSame('Aglio E Olio', $r['topRevenue'][0]->name);
        $this->assertNotContains('Bulk 12', collect($r['topRevenue'])->pluck('name')->all(), 'qty 12 but revenue 1 000: not a top-10 revenue item');
    }

    public function test_payments_outlets_and_time_charts(): void
    {
        $r = $this->report('2026-12-09');

        // Received - change per payment line; the voided cash payment and the void check's payment left out.
        $this->assertSame([['CASH', 2, 177000.0], ['EDC', 1, 176000.0], ['QRIS', 2, 100000.0], ['OTHER', 1, 0.0]],
            $this->rows($r['paymentRows'], 'bucket', 'trx', 'total'));
        $this->assertSame([['VIP', 1, 176000.0], ['HALL', 2, 167000.0], ['BALKON', 1, 110000.0], ['OTHER', 1, 0.0]],
            $this->rows($r['outletRows'], 'outlet', 'trx', 'total'));

        $hours = collect($r['hourlySales'])->filter(fn ($h) => $h['trx'] > 0)->mapWithKeys(fn ($h) => [$h['label'] => [$h['trx'], $h['total']]])->all();
        $this->assertSame(['12:00' => [1, 127000.0], '13:00' => [1, 110000.0], '14:00' => [1, 176000.0], '15:00' => [1, 40000.0], '17:00' => [1, 0.0]], $hours);
        $this->assertCount(24, $r['hourlySales']);

        // Two days: one bar per day, the empty hours and days still present.
        $two = $this->report('2026-12-09', '2026-12-10');
        $this->assertSame(2, $two['days']);
        $this->assertSame([['09 Dec', 5, 453000.0], ['10 Dec', 3, 984000.0]],
            collect($two['dateRange'])->map(fn ($d) => [$d['label'], $d['trx'], $d['total']])->all());
        // #3008 split cash 250 000 (300 000 - 50 000 change) + debit 250 000, its voided debit left out.
        $this->assertSame([['CASH', 4, 827000.0], ['EDC', 3, 518997.0], ['QRIS', 2, 100000.0], ['OTHER', 1, 0.0]],
            $this->rows($two['paymentRows'], 'bucket', 'trx', 'total'));
    }

    public function test_reconciles_with_summary_sales_and_sales(): void
    {
        $r = $this->report('2026-12-09');
        $summary = SummarySalesReport::forRange(Carbon::parse('2026-12-09')->startOfDay(), Carbon::parse('2026-12-09')->endOfDay())->all();
        $s = $summary['summary'];

        $this->assertEquals([(int) $s->trxCount, (float) $s->subtotal, (float) $s->discount, (float) $s->total, (int) $s->pax],
            [$r['kpi']->trx, $r['kpi']->grossSales, $r['kpi']->discount, $r['kpi']->total, $r['kpi']->totalPax]);
        // Department and Category: the Summary Sales sections, and they add up to the bills' subtotal.
        $this->assertEquals($summary['department']->mapWithKeys(fn ($d) => [$d->department => (float) $d->price])->sortKeys()->all(),
            collect($r['byDept'])->mapWithKeys(fn ($d) => [$d->name => $d->total])->sortKeys()->all());
        $this->assertEquals($r['kpi']->grossSales, collect($r['byDept'])->sum('total'));
        $this->assertEquals($r['kpi']->grossSales, collect($r['byCategory'])->sum('total'));
        // Payments: the Summary Sales Payment section, and here equal to Total Sales (no over- or underpayment).
        $this->assertEquals($summary['payments']->sum('amount'), collect($r['paymentRows'])->sum('total'));
        $this->assertEquals($r['kpi']->total, collect($r['paymentRows'])->sum('total'));
        $this->assertEquals($r['kpi']->total, collect($r['outletRows'])->sum('total'));
        $this->assertEquals($r['kpi']->total, collect($r['hourlySales'])->sum('total'));

        // The Sales page also counts the duty meal (no invoice): its Gross is the Dashboard total + 50 000.
        $sales = $this->as($this->staff(['sales.index']))->get('/sales?start=2026-12-09&end=2026-12-09')->assertOk()->viewData('kpi');
        $this->assertEquals([6, 503000.0], [(int) $sales->trxCount, (float) $sales->grossSales]);
        $this->assertEquals($r['kpi']->total + 50000, (float) $sales->grossSales);
    }

    public function test_reads_base_tables_once_per_source(): void
    {
        $this->quinosSql = [];
        $this->report('2025-12-06', '2026-12-05');

        $this->assertCount(6, $this->quinosSql, 'cards, daily, hourly, items, payments, outlets');
        foreach ($this->quinosSql as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\bv_(sales|order|payment|discount|void_order)_index\b|\bv_nosales\b/', $sql);
            // Every period query bounds the indexed month column next to the bill date.
            $this->assertMatchesRegularExpression('/"dateIndex" between/', $sql);
        }
        $this->assertCount(1, array_filter($this->quinosSql, fn ($sql) => str_contains($sql, '"tbl_departments"')), 'item lines read once');
    }

    public function test_empty_period_and_the_page(): void
    {
        $e = $this->report('2026-12-20');
        $this->assertEquals([0, 0, 0, 0], [$e['kpi']->trx, $e['kpi']->total, $e['kpi']->avgTicket, $e['kpi']->avgPerPax]);
        foreach (['byDept', 'byCategory', 'topProducts', 'paymentRows', 'outletRows'] as $k) {
            $this->assertCount(0, $e[$k], $k);
        }

        $user = $this->staff(['dashboard']);
        $this->as($user)->get('/dashboard?start=2026-12-09&end=2026-12-09')->assertOk()
            ->assertSeeInOrder(['453.000', 'Gross: 440.000'], false)
            ->assertSee('"name":"Iced Tea","qty":3', false)
            // Quantity / Revenue toggle, both rankings embedded, outlet colours keyed by outlet.
            ->assertSee('data-top-metric="qty" aria-pressed="true"', false)
            ->assertSee('data-top-metric="total" aria-pressed="false"', false)
            ->assertSee('const topRevData  = [{"name":"Aglio E Olio","qty":2', false)
            ->assertSee("HALL: '#416B25', BALKON: '#CC7200', VIP: '#06658E', OTHER: '#80857E'", false)
            ->assertDontSee('[P.green, P.teal, P.blue, P.slate]', false);
        $this->as($this->staff(['sales.index']))->get('/dashboard')->assertForbidden();
    }

    public function test_cached_dashboards_from_v1_1_2_are_not_served(): void
    {
        // v1.1.2 entries (calc 1) have no topRevenue; version 2 gives every Dashboard entry a new key.
        $policy = app(ReportCacheRegistry::class)->get('dashboard');
        $this->assertSame(2, $policy->calcVersion);
        $key = app(ReportCacheKey::class)->make($policy, ['from' => '2026-12-09', 'to' => '2026-12-09']);
        $this->assertStringContainsString(':dashboard:c2:', $key);
        $this->assertSame(1, app(ReportCacheRegistry::class)->get('summary-sales')->calcVersion, 'other reports keep their entries');
    }

    private function report(string $start, ?string $end = null): array
    {
        return DashboardReport::forRange(Carbon::parse($start)->startOfDay(), Carbon::parse($end ?? $start)->endOfDay())->all();
    }

    /** @return list<list<mixed>> the given fields of each row; counts as int, amounts as float */
    private function rows($rows, string ...$fields): array
    {
        return collect($rows)->map(fn ($r) => array_map(fn ($f) => match (true) {
            $f === 'trx' => (int) $r->$f,
            in_array($f, ['total', 'qty'], true) => (float) $r->$f,
            default => $r->$f,
        }, $fields))->values()->all();
    }
}
