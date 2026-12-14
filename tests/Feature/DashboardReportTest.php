<?php

namespace Tests\Feature;

use App\Services\DashboardReport;
use App\Services\Reports\ReportCacheKey;
use App\Services\Reports\ReportCacheRegistry;
use App\Services\SummarySalesReport;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
        // Modifiers are left out (v1.1.4): the paid Extra Cheese counts in department OTHER above, not here.
        $this->assertSame([['Iced Tea', 3.0, 60000.0], ['Aglio E Olio', 2.0, 160000.0], ['Nasi Goreng', 2.0, 100000.0],
            ['Chicken Pizza', 1.0, 100000.0], ['Hot Tea', 1.0, 15000.0]],
            $this->rows($r['topProducts'], 'name', 'qty', 'total'));
        $this->assertSame(['name', 'total', 'qty'], array_keys((array) $r['byDept'][0]), 'same fields as before');
        $this->assertSame(['name', 'qty', 'total'], array_keys((array) $r['topProducts'][0]));

        // Revenue view: its own top 10 by revenue (equal revenue in name order), same rows and figures.
        $this->assertSame([['Aglio E Olio', 2.0, 160000.0], ['Chicken Pizza', 1.0, 100000.0], ['Nasi Goreng', 2.0, 100000.0],
            ['Iced Tea', 3.0, 60000.0], ['Hot Tea', 1.0, 15000.0]],
            $this->rows($r['topRevenue'], 'name', 'qty', 'total'));
        $this->assertNotContains('Extra Cheese', collect($r['topProducts'])->merge($r['topRevenue'])->pluck('name')->all(), 'modifier');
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

    public function test_items_sold_by_weight_count_in_packs_of_250_grams(): void
    {
        // Cheese and cold cuts are rung up in grams at a price per gram (unit "Gram" in Quinos).
        $db = DB::connection('reports_mysql');
        $db->table('tbl_items')->insert([['id' => 8, 'code' => 'CH1', 'category_id' => 10, 'noReport' => 0, 'modifier' => 0, 'uom' => 'Gram'],
            ['id' => 9, 'code' => 'PP1', 'category_id' => 10, 'noReport' => 0, 'modifier' => 0, 'uom' => ' gram ']]);
        $db->table('tbl_sales_lines')->insert([$this->line(201, 1, 1, 8, 'Gundaling Cheese', 1000, 400),
            $this->line(202, 1, 1, 9, 'Pepperoni', 500, 300)]);
        $r = $this->report('2026-12-09');

        // 1 000 g = 4 packs, 500 g = 2; revenue is grams x price per gram, as before.
        $this->assertSame([['Gundaling Cheese', 4.0, 400000.0], ['Iced Tea', 3.0, 60000.0], ['Aglio E Olio', 2.0, 160000.0]],
            array_slice($this->rows($r['topProducts'], 'name', 'qty', 'total'), 0, 3));
        $this->assertContains(['Pepperoni', 2.0, 150000.0], $this->rows($r['topProducts'], 'name', 'qty', 'total'));
        $this->assertSame(['Gundaling Cheese', 4.0, 400000.0], $this->rows($r['topRevenue'], 'name', 'qty', 'total')[0]);
        // Revenue charts are unchanged: FOOD gains the 550 000.
        $this->assertSame(['FOOD', 910000.0], $this->rows($r['byDept'], 'name', 'total')[0]);
        $this->assertSame(250, DashboardReport::GRAMS_PER_PACK);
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

    public function test_sales_per_day_divides_by_the_calendar_days_so_far(): void
    {
        $today = Carbon::parse('2026-12-10 10:00:00');
        $per = fn (string $a, string $b, float $total = 900000) => DashboardReport::salesPerDay($total, Carbon::parse($a)->startOfDay(), Carbon::parse($b)->endOfDay(), $today);

        $this->assertSame(['value' => 900000.0, 'days' => 1, 'partial' => false], $per('2026-12-09', '2026-12-09'), 'one day: no dash');
        $this->assertSame(['value' => 300000.0, 'days' => 3, 'partial' => false], $per('2026-12-01', '2026-12-03'), 'both ends included');
        $this->assertSame(['value' => 450000.0, 'days' => 2, 'partial' => true], $per('2026-12-09', '2026-12-10'), 'today counts, still trading');
        $this->assertSame(['value' => 90000.0, 'days' => 10, 'partial' => true], $per('2026-12-01', '2026-12-31'), 'days after today left out');
        $this->assertSame(['value' => 0.0, 'days' => 1, 'partial' => false], $per('2026-12-07', '2026-12-07', 0), 'no sales: 0, not a dash');
        $this->assertSame(['value' => null, 'days' => 0, 'partial' => false], $per('2026-12-20', '2026-12-21', 0), 'not started');
    }

    public function test_hourly_chart_shows_the_hours_with_sales(): void
    {
        $hours = fn (array $active) => collect(range(0, 23))->map(fn ($h) => ['label' => sprintf('%02d:00', $h),
            'trx' => in_array($h, $active, true) ? 1 : 0, 'total' => in_array($h, $active, true) ? 1000.0 : 0.0])->all();
        $labels = fn (array $active) => DashboardReport::activeHours($hours($active))->pluck('label')->all();

        // First to last hour with sales; the empty 16:00 in between is kept.
        $r = $this->report('2026-12-09');
        $shown = DashboardReport::activeHours($r['hourlySales']);
        $this->assertSame(['12:00', '13:00', '14:00', '15:00', '16:00', '17:00'], $shown->pluck('label')->all());
        $this->assertSame([127000.0, 110000.0, 176000.0, 40000.0, 0.0, 0.0], $shown->pluck('total')->all(), 'same figures');
        $this->assertEquals($r['kpi']->total, $shown->sum('total'), 'no hour with sales left out');

        $this->assertSame(['06:00', '07:00', '08:00'], $labels([6, 8]), 'early opening');
        $this->assertSame(['22:00', '23:00', '00:00', '01:00'], $labels([22, 23, 0, 1]), 'late close past midnight');
        $this->assertSame(['10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00', '20:00',
            '21:00', '22:00', '23:00', '00:00'], $labels([10, 14, 23, 0]));
        $this->assertSame(['09:00'], $labels([9]));
        $this->assertCount(24, $labels([]), 'no sales: the whole day');
        $this->assertSame('00:00', $labels(range(0, 23))[0]);
        // A Rp 0 bill (compliment) is activity.
        $this->assertSame(['17:00'], DashboardReport::activeHours(array_replace($hours([]), [17 => ['label' => '17:00', 'trx' => 1, 'total' => 0.0]]))->pluck('label')->all());
    }

    public function test_page_shows_sales_per_day_and_the_trading_hours(): void
    {
        $user = $this->staff(['dashboard']);

        $this->as($user)->get('/dashboard?start=2026-12-09&end=2026-12-09')->assertOk()
            ->assertSeeInOrder(['Sales / Day', '453.000', 'Daily avg revenue'], false)
            ->assertSee('const hourlyData  = [{"label":"12:00"', false)
            ->assertSee('"label":"17:00","trx":1,"total":0}];', false);

        // Today (2026-12-10) is still trading: 984 000 over 1 day, so far.
        $this->as($user)->get('/dashboard')->assertOk()->assertSeeInOrder(['Sales / Day', '984.000', 'Daily avg · today so far'], false);
        $this->as($user)->get('/dashboard?start=2026-12-20&end=2026-12-21')->assertOk()->assertSeeInOrder(['Sales / Day', '—', 'Period not started'], false);
        $this->as($user)->get('/dashboard?start=2026-12-01&end=2026-12-10')->assertOk()->assertSeeInOrder(['Sales / Day', '153.600', 'today so far'], false);
    }

    public function test_chart_animation_defaults_are_extended_not_replaced(): void
    {
        // Replacing Chart.defaults.animation dropped its `type` option: colour animations threw
        // "this._fn is not a function" and froze every chart (v1.1.3 in production).
        $view = File::get(resource_path('views/dashboard/index.blade.php'));
        $this->assertStringContainsString('Object.assign(Chart.defaults.animation, {', $view);
        $this->assertDoesNotMatchRegularExpression('/Chart\.defaults\.animation\s*=\s*\{/', $view);
    }

    public function test_cached_dashboards_of_earlier_versions_are_not_served(): void
    {
        // v1.1.2 entries (calc 1) have no topRevenue; v1.1.3 entries (calc 2) list modifiers in Top
        // Products. Version 3 (v1.1.4) gives every Dashboard entry a new key.
        $policy = app(ReportCacheRegistry::class)->get('dashboard');
        $this->assertSame(3, $policy->calcVersion);
        $key = app(ReportCacheKey::class)->make($policy, ['from' => '2026-12-09', 'to' => '2026-12-09']);
        $this->assertStringContainsString(':dashboard:c3:', $key);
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
