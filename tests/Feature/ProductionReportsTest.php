<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductionDetailController;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Reports\Production\ProductionFilters;
use App\Services\Reports\Production\ProductionLine;
use App\Services\Reports\Production\ProductionReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsProduction;
use Tests\TestCase;

/**
 * Production Summary, Production Card and Production Detail against the SQLite stand-in of SeedsProduction.
 * Today is 2026-10-31 (doc 101 is today, doc 100 yesterday, doc 102 in September); today is not closed.
 */
class ProductionReportsTest extends TestCase
{
    use IsolatedReportDatabases, SeedsProduction;

    private const SHOW = 'reports.productionCard.show';
    /** Production Detail, and production costs everywhere. */
    private const DETAIL = 'reports.productionDetail';
    private const ALL = ['reports.productionSummary', 'reports.productionCard.index', self::SHOW, self::DETAIL];

    /** @var list<string> SQL sent to the Quinos connection during a test */
    private array $quinosSql = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse('2026-10-31 10:00:00', 'Asia/Jakarta'));
        $this->seedProduction();
        // The listener is global: keep only what reached the Quinos connection.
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

    private function filters(array $query = [], int $days = 7): ProductionFilters
    {
        return ProductionFilters::fromRequest(Request::create('/', 'GET', $query), $days);
    }

    private function report(): ProductionReport
    {
        return app(ProductionReport::class);
    }

    private function staff(array $routes, bool $restricted = false): StaffUser
    {
        $user = StaffUser::create(['name' => 'Prod', 'username' => 'p' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true,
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

    private function lineIds(array $query, int $days = 7): array
    {
        $r = $this->report();

        return $r->orderLines($r->lineColumns($r->lines($this->filters($query, $days))))->pluck('line_id')->map(fn ($v) => (int) $v)->all();
    }

    private function book(string $bytes): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'pd') . '.xlsx';
        file_put_contents($path, $bytes);
        try {
            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }

    /** An Excel download: the right type and name, and a workbook that opens. */
    private function xlsx($res): Spreadsheet
    {
        $res->assertOk();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $res->headers->get('Content-Type'));
        $this->assertMatchesRegularExpression('/filename="?[\w.-]+\.xlsx"?$/', $res->headers->get('Content-Disposition'));

        return $this->book($res->streamedContent());
    }

    /** Data rows of a sheet: the rows under the header row whose first cell is $first. */
    private function table(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $first): array
    {
        $rows = $sheet->toArray(null, false, false);
        $h = array_search($first, array_column($rows, 0), true);
        $this->assertNotFalse($h, "header $first");

        return ['header' => $rows[$h], 'row' => $h + 1, 'data' => array_slice($rows, $h + 1)];
    }

    /** Key / value sheet as [key => value]. */
    private function pairs(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet): array
    {
        $out = [];
        foreach ($sheet->toArray(null, false, false) as $r) {
            if ($r[0] !== null) {
                $out[$r[0]] = $r[1];
            }
        }

        return $out;
    }

    /* ───────────── line classification and costing ───────────── */

    public function test_lines_are_classified_by_relationship_not_by_sign(): void
    {
        $negativeOutput = ProductionLine::evaluate(['parent_id' => null, 'quantity' => -3, 'unit_cost' => 10, 'conversion' => 1]);
        $this->assertSame(ProductionLine::OUTPUT, $negativeOutput['type']);
        $this->assertContains('negative_output', $negativeOutput['flags']);

        $added = ProductionLine::evaluate(['parent_id' => 5, 'quantity' => 100, 'unit_cost' => 16000, 'conversion' => 1000]);
        $this->assertSame(ProductionLine::INGREDIENT, $added['type']);
        $this->assertSame(-100.0, $added['readable'], 'a positive ingredient line is an addition: negative consumption');
        $this->assertEqualsWithDelta(-1600, $added['extended'], 0.0001);
        $this->assertContains('positive_ingredient', $added['flags']);
    }

    public function test_ingredient_cost_uses_recipe_qty_conversion_and_recorded_unit_cost(): void
    {
        $e = ProductionLine::evaluate(['parent_id' => 1, 'quantity' => -2000, 'unit_cost' => 12000, 'conversion' => 1000]);
        $this->assertEqualsWithDelta(2.0, $e['inventory_quantity'], 0.0001);
        $this->assertEqualsWithDelta(24000, $e['extended'], 0.0001, '2000 gr ÷ 1000 × 12 000 per kg');
        $this->assertTrue($e['estimated'], 'uses the current conversion');
        $this->assertSame('per inventory unit', $e['cost_basis']);

        $out = ProductionLine::evaluate(['parent_id' => null, 'quantity' => 2000, 'unit_cost' => 15, 'conversion' => 1000]);
        $this->assertEqualsWithDelta(30000, $out['extended'], 0.0001);
        $this->assertFalse($out['estimated'], 'output value is recorded: quantity × unitCost per recipe unit');
        $this->assertSame('per recipe unit', $out['cost_basis']);
    }

    public function test_invalid_conversion_is_null_not_zero_and_zero_cost_is_flagged_not_missing(): void
    {
        foreach ([0, -5, null] as $c) {
            $e = ProductionLine::evaluate(['parent_id' => 1, 'quantity' => -10, 'unit_cost' => 5000, 'conversion' => $c]);
            $this->assertNull($e['extended'], 'conversion ' . var_export($c, true));
            $this->assertNull($e['inventory_quantity']);
            $this->assertContains('invalid_conversion', $e['flags']);
        }

        $zero = ProductionLine::evaluate(['parent_id' => 1, 'quantity' => -10, 'unit_cost' => 0, 'conversion' => 1000]);
        $this->assertSame(0.0, $zero['extended'], 'a recorded zero cost is a real 0, not a missing value');
        $this->assertContains('zero_cost', $zero['flags']);

        $missing = ProductionLine::evaluate(['parent_id' => 1, 'quantity' => -10, 'unit_cost' => 50, 'conversion' => null, 'item_exists' => false]);
        $this->assertSame(['missing_item', 'invalid_conversion'], $missing['flags']);
    }

    public function test_reconciliation_tolerance(): void
    {
        $this->assertTrue(ProductionLine::reconciles(30000, 30000.5));
        $this->assertFalse(ProductionLine::reconciles(30000, 29000));
        $this->assertNull(ProductionLine::reconciles(30000, null));
    }

    public function test_reconciliation_status_says_when_totals_are_incomplete(): void
    {
        $agrees = ProductionLine::reconciliation(30000, 29997.75, 0, 0);
        $this->assertSame('agrees', $agrees['status']);
        $this->assertEqualsWithDelta(2.25, $agrees['difference'], 1e-9);
        $this->assertStringContainsString('does not prove', $agrees['message'], 'a small difference is not proof of completeness');

        $incomplete = ProductionLine::reconciliation(30000, 29997.75, 0, 3);
        $this->assertSame('incomplete', $incomplete['status'], 'the same Rp 2.25 is not a check while lines are missing');
        $this->assertTrue($incomplete['outputComplete']);
        $this->assertFalse($incomplete['ingredientComplete']);
        $this->assertStringContainsString('3 ingredient line(s)', $incomplete['message']);

        $childless = ProductionLine::reconciliation(35000, 30000, 0, 0, 1);
        $this->assertSame('incomplete', $childless['status'], 'a product without ingredients is not a conversion difference');
        $this->assertStringContainsString('1 product line(s) with no ingredient lines', $childless['message']);

        $this->assertSame('differs', ProductionLine::reconciliation(30000, 29000, 0, 0)['status']);
        $this->assertSame('none', ProductionLine::reconciliation(null, null, 0, 0)['status']);
        $this->assertFalse(ProductionLine::reconciliation(30000, 30000, 1, 0)['outputComplete']);
    }

    public function test_reconciliation_on_the_pages(): void
    {
        $user = $this->staff(self::ALL);
        // September: one complete document, totals agree.
        $sep = $this->as($user)->get('/reports/production-summary?start=2026-09-01&end=2026-09-30');
        $sep->assertOk()->assertSee('Totals agree within tolerance')->assertSee('does not prove every record is correct');
        $this->assertSame('agrees', $sep->viewData('recStatus')['status']);

        // 30-31 Oct: salt cannot be costed and the lone product has no ingredients: incomplete, no difference shown.
        $oct = $this->as($user)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31');
        $oct->assertSee('Totals incomplete')->assertSee('not comparable')->assertSee('1 product line(s) with no ingredient lines');
        $this->assertSame('incomplete', $oct->viewData('recStatus')['status']);

        $detail = $this->as($user)->get('/reports/production-detail?start=2026-10-30&end=2026-10-31');
        $detail->assertOk()->assertSee('Cost reconciliation')->assertSee('Totals incomplete')->assertSee('estimate · incomplete');

        $card = $this->as($user)->get('/reports/production-card/102');
        $card->assertOk()->assertSee('Within tolerance');
        $this->assertSame('incomplete', $this->as($user)->get('/reports/production-card/100')->viewData('status')['status']);
    }

    /* ───────────── filters ───────────── */

    public function test_date_range_defaults_swaps_and_is_capped(): void
    {
        $f = $this->filters();
        $this->assertSame(['2026-10-25', '2026-10-31'], [$f->start, $f->end]);

        $f = $this->filters(['start' => '2026-10-31', 'end' => '2026-10-01']);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$f->start, $f->end]);

        $f = $this->filters(['start' => '2025-01-01', 'end' => '2026-10-31']);
        $this->assertSame('2026-01-01', $f->end, '366 days at most');
        $this->assertNotNull($f->notice);

        $f = $this->filters(['start' => '2026-02-30', 'end' => "2026-10-31' OR 1=1", 'warehouse_id' => '1 OR 1', 'quality' => 'drop']);
        $this->assertSame(['2026-10-25', '2026-10-31'], [$f->start, $f->end], 'malformed dates fall back to the default');
        $this->assertNull($f->warehouseId);
        $this->assertSame('', $f->quality);
    }

    public function test_detail_filters(): void
    {
        $this->assertSame([1011, 1012, 1013, 1014, 1001, 1002, 1003, 1004], $this->lineIds([]), 'newest first, products before their ingredients; doc 102 and the orphan excluded');
        $this->assertSame([1021, 1022, 1023], $this->lineIds(['doc' => '102']), 'a document opens whatever its date');
        $this->assertSame([1011, 1012, 1013, 1014], $this->lineIds(['warehouse_id' => '2']));
        $this->assertSame([1011, 1012, 1013, 1014], $this->lineIds(['saved_by' => 'Baker']));
        $this->assertSame([1012, 1013, 1014, 1002, 1003], $this->lineIds(['type' => 'ingredient']));
        $this->assertSame([1011, 1001, 1004], $this->lineIds(['type' => 'output']));
        $this->assertSame([1014], $this->lineIds(['quality' => 'positive_ingredient']));
        $this->assertSame([1013], $this->lineIds(['quality' => 'invalid_conversion']));
        $this->assertSame([1013, 1014], $this->lineIds(['quality' => 'any']));
        $this->assertSame([1011, 1012, 1013, 1014], $this->lineIds(['product' => 'Syrup']), 'the product and the ingredients of it');
        $this->assertSame([1012, 1014], $this->lineIds(['q' => 'R-SUGAR']));
        $this->assertSame([1012, 1013, 1014, 1002, 1003], $this->lineIds(['category_id' => '11']));
        $this->assertSame([1011], $this->lineIds(['department_id' => '2']));
        $this->assertSame([1011, 1012, 1013, 1014], $this->lineIds(['start' => '2026-10-31', 'end' => '2026-10-31']));
        $this->assertSame([], $this->lineIds(['start' => '2026-10-01', 'end' => '2026-10-29']));
    }

    /* ───────────── summary ───────────── */

    public function test_summary_keeps_produced_and_consumed_apart_per_uom(): void
    {
        $rows = $this->report()->summaryRows($this->filters(['start' => '2026-10-30', 'end' => '2026-10-31']))->get()
            ->keyBy(fn ($r) => $r->item_code . '@' . $r->warehouse);

        $this->assertCount(7, $rows);
        $sauce = $rows['P-SAUCE@Kitchen'];
        $this->assertEqualsWithDelta(2, $sauce->produced_qty, 1e-9);
        $this->assertNull($sauce->consumed_qty);
        $this->assertEqualsWithDelta(2, $sauce->net_qty, 1e-9);

        $sugar = $rows['R-SUGAR@Bakery'];
        $this->assertEqualsWithDelta(0.4, $sugar->consumed_qty, 1e-9, '500 gr used, 100 gr added back');
        $this->assertEqualsWithDelta(-0.4, $sugar->net_qty, 1e-9, 'net equals the original report\'s Quantity');
        $this->assertSame(2, (int) $sugar->ingredient_lines);
        $this->assertEqualsWithDelta(6400, $sugar->input_cost, 1e-6);

        $salt = $rows['R-SALT@Bakery'];
        $this->assertNull($salt->consumed_qty, 'no valid conversion: no quantity rather than a wrong one');
        $this->assertNull($salt->input_cost);
        $this->assertSame(1, (int) $salt->invalid_conversion_lines);

        $this->assertEqualsWithDelta(-2, $rows['R-TOM@Kitchen']->net_qty, 1e-9);
        $this->assertEqualsWithDelta(24000, $rows['R-TOM@Kitchen']->input_cost, 1e-6, 'recorded unit cost, never averageCost');
    }

    public function test_totals_and_category_subtotals(): void
    {
        $f = $this->filters(['start' => '2026-10-30', 'end' => '2026-10-31']);
        $t = $this->report()->totals($f);
        $this->assertSame([8, 2, 3, 5, 3, 1, 2], [(int) $t->line_count, (int) $t->documents, (int) $t->output_lines,
            (int) $t->ingredient_lines, (int) $t->produced_items, (int) $t->uncosted_lines, (int) $t->warning_lines]);
        $this->assertEqualsWithDelta(45000, $t->output_value, 1e-6);
        $this->assertEqualsWithDelta(36400, $t->input_cost, 1e-6);
        $this->assertSame([0, 4, 0, 1], [(int) $t->missing_cost_lines, (int) $t->estimated_lines, (int) $t->output_incomplete_lines,
            (int) $t->ingredient_incomplete_lines], 'completeness: salt (invalid conversion) leaves the ingredient total incomplete');

        $cats = $this->report()->categoryTotals($f);
        $this->assertSame(['kg', 'pcs'], array_keys($cats['Sauces']['uoms']), 'quantities are never added across UOMs');
        $this->assertEqualsWithDelta(2.4, $cats['Dry goods']['uoms']['kg']['consumed'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $cats['Dry goods']['uoms']['ltr']['consumed'], 1e-9);
        $this->assertEqualsWithDelta(35000, $cats['Sauces']['output_value'], 1e-6);
        $this->assertNull($cats['Sauces']['input_cost'], 'no ingredient lines in the category: empty, not 0');
        $this->assertNull($cats['Syrups']['input_cost']);
        $this->assertNull($cats['Dry goods']['output_value']);

        $rec = $this->report()->reconciliation($this->filters(['start' => '2026-10-30', 'end' => '2026-10-31', 'category_id' => '10']));
        $this->assertEqualsWithDelta(36400, $rec->input_cost, 1e-6, 'reconciliation always covers whole documents');
        $this->assertSame(1, (int) $rec->childless_outputs, 'the lone product has no ingredient lines');
    }

    public function test_summary_tables_contain_their_screen_reader_labels_on_phones(): void
    {
        // The warnings column's sr-only label is absolutely positioned: its table scroller must be the
        // containing block, or the label sits at the table's far right and widens the page on phones.
        $html = $this->as($this->staff(['reports.productionSummary']))
            ->get('/reports/production-summary?start=2026-10-30&end=2026-10-31')->assertOk()->getContent();

        $this->assertStringContainsString('<span class="sr-only">Warnings</span>', $html);
        $this->assertSame(0, preg_match('/class="overflow-x-auto[^"]*"/', $html), 'every table scroller is relative');
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'class="relative overflow-x-auto'));
    }

    public function test_summary_page_export_and_drill_down(): void
    {
        $both = $this->staff(['reports.productionSummary', self::DETAIL]);
        $page = $this->as($both)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31&warehouse_id=2');
        $page->assertOk()->assertSee('Syrup')->assertDontSee('Tomato Sauce');
        $page->assertSee('production-detail?', false);
        $page->assertSee('warehouse_id=2', false);

        $summaryOnly = $this->staff(['reports.productionSummary']);
        $this->as($summaryOnly)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31')
            ->assertOk()->assertDontSee('production-detail?', false);

        $book = $this->xlsx($this->as($both)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31&export=csv'));
        $this->assertSame(['Production Summary', 'By category & UOM', 'By warehouse', 'Reconciliation', 'Notes'], $book->getSheetNames());
        $t = $this->table($book->getSheet(0), 'Category');
        $this->assertSame(['Category', 'Item Name', 'Item Code', 'Quantity', 'UOM', 'Warehouse'], array_slice($t['header'], 0, 6), 'original columns first, unchanged');
        $data = array_values(array_filter($t['data'], fn ($r) => $r[1] !== null));
        $this->assertCount(7, $data);

        // Totals in the workbook match the page.
        $totals = $this->as($both)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31')->viewData('totals');
        $out = array_search('Output Value (recorded)', $t['header'], true);
        $in = array_search('Input Cost (current conversion)', $t['header'], true);
        $this->assertEqualsWithDelta((float) $totals->output_value, array_sum(array_column($data, $out)), 0.001);
        $this->assertEqualsWithDelta((float) $totals->input_cost, array_sum(array_column($data, $in)), 0.001);
        $salt = collect($data)->first(fn ($r) => $r[2] === 'R-SALT');
        $this->assertNull($salt[$in], 'not calculable: empty, never 0');
        $this->assertNull($salt[3], 'no valid conversion: no quantity');

        $wh = $this->table($book->getSheetByName('By warehouse'), 'Warehouse')['data'];
        $all = collect($wh)->first(fn ($r) => $r[0] === 'All warehouses');
        $this->assertEqualsWithDelta(45000, $all[2], 1e-6);
        $cat = $this->table($book->getSheetByName('By category & UOM'), 'Category')['data'];
        $this->assertEqualsWithDelta(36400, collect($cat)->first(fn ($r) => $r[0] === 'All categories')[5], 1e-6);

        $rec = $this->pairs($book->getSheetByName('Reconciliation'));
        $this->assertSame('No', $rec['Ingredient total complete']);
        $this->assertStringStartsWith('not comparable', $rec['Difference (output - ingredients)']);
        $this->assertSame(1, $rec['Invalid conversion lines']);
        $this->assertSame(1, $rec['Product lines without ingredient lines']);
    }

    public function test_summary_search_matches_item_code_category_uom_and_warehouse(): void
    {
        $codes = fn (array $q) => $this->report()->summaryRows(ProductionFilters::fromRequest(
            Request::create('/', 'GET', $q + ['start' => '2026-10-30', 'end' => '2026-10-31']), 1, broadSearch: true))->pluck('item_code')->sort()->values()->all();
        $this->assertSame(['P-SYRUP'], $codes(['q' => 'Syrups']), 'category');
        $this->assertSame(['R-OIL'], $codes(['q' => 'ltr']), 'UOM');
        $this->assertSame(['P-SYRUP', 'R-SALT', 'R-SUGAR'], $codes(['q' => 'Bakery']), 'warehouse');
        $this->assertSame(['R-TOM'], $codes(['q' => 'R-TOM']), 'code');
        $this->assertSame(['P-LONE', 'P-SAUCE'], $codes(['q' => 'sauce', 'warehouse_id' => '1', 'type' => 'output']), 'item or category "Sauces", with the new filters');

        $user = $this->staff(['reports.productionSummary']);
        $this->as($user)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31&q=Syrups')->assertOk()
            ->assertSee('Syrup')->assertDontSee('Tomato Sauce');
        $this->assertSame([], $this->lineIds(['q' => 'Bakery']), 'Production Detail searches items only');
    }

    public function test_scheduled_email_still_builds_the_summary_workbook(): void
    {
        $file = app(\App\Services\ReportMailer::class)->build('productionSummary', Carbon::parse('2026-10-30'), Carbon::parse('2026-10-31'),
            ['warehouse' => 'Bakery', 'q' => 'Sugar', 'export' => 'csv']);
        $this->assertStringEndsWith('.xlsx', $file['name']);
        $rows = $this->book($file['data'])->getSheet(0)->toArray(null, false, false);
        $h = array_search('Category', array_column($rows, 0), true);
        $data = array_values(array_filter(array_slice($rows, $h + 1), fn ($r) => $r[1] !== null));
        $this->assertCount(1, $data, 'legacy text filters (warehouse, q) from the e-mail button still apply');
        $this->assertSame('Sugar', $data[0][1]);
        $this->assertEqualsWithDelta(-0.4, $data[0][3], 1e-9, 'Quantity column = net, as before');
    }

    /* ───────────── card ───────────── */

    public function test_card_keeps_products_without_ingredients_and_costs_lines(): void
    {
        $card = $this->report()->document(100);
        $this->assertCount(2, $card['products'], 'the lone product used to be dropped by an inner join');
        [$sauce, $lone] = $card['products'];
        $this->assertSame('P-SAUCE', $sauce['line']['row']->code);
        $this->assertEqualsWithDelta(30000, $sauce['ingredient_cost'], 1e-6);
        $this->assertTrue($sauce['reconciles']);
        $this->assertSame('P-LONE', $lone['line']['row']->code);
        $this->assertNull($lone['ingredient_cost']);
        $this->assertContains('No ingredient lines recorded for this product', $lone['checks']);
    }

    public function test_card_keeps_positive_and_uncostable_ingredients(): void
    {
        $syrup = $this->report()->document(101)['products'][0];
        $this->assertCount(3, $syrup['ingredients'], 'the positive ingredient line is kept');
        $this->assertSame(1, $syrup['uncosted']);
        $this->assertNull($syrup['reconciles'], 'not compared while a line cannot be costed');
        $this->assertEqualsWithDelta(6400, $syrup['ingredient_cost'], 1e-6);
        $added = collect($syrup['ingredients'])->first(fn ($i) => (int) $i['row']->id === 1014);
        $this->assertContains('positive_ingredient', $added['eval']['flags']);
    }

    public function test_card_unlinked_ingredients_are_shown_not_hidden(): void
    {
        $lines = [
            (object) ['id' => 1, 'parent_id' => null, 'quantity' => 10, 'unit_cost' => 1, 'conversion' => 1, 'item_exists' => 1],
            (object) ['id' => 2, 'parent_id' => 77, 'quantity' => -1, 'unit_cost' => 5, 'conversion' => 1, 'item_exists' => 1],
        ];
        $products = ProductionReport::buildCard($lines);
        $this->assertCount(2, $products);
        $this->assertNull($products[1]['line']);
        $this->assertContains('Ingredient lines without a product line in this document', $products[1]['checks']);
    }

    public function test_card_pages(): void
    {
        $user = $this->staff(['reports.productionCard.index', self::SHOW, self::DETAIL]);

        $list = $this->as($user)->get('/reports/production-card');
        $list->assertOk()->assertSee('/reports/production-card/100', false)->assertSee('/reports/production-card/101', false)
            ->assertDontSee('/reports/production-card/102', false)->assertSee('Lone product, Tomato Sauce')->assertSee('Output value');

        $this->as($user)->get('/reports/production-card?start=2026-09-01&end=2026-10-31')->assertSee('/reports/production-card/102', false);

        $rows = $this->report()->documents($this->filters(['q' => 'Sugar'], 30))->get();
        $this->assertSame([101], $rows->pluck('id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(4, (int) $rows[0]->total_lines, 'searching does not shrink the counts of the documents found');

        $card = $this->as($user)->get('/reports/production-card/100');
        $card->assertOk()->assertSee('Lone product')->assertSee('Morning batch')->assertSee('Chef A')
            ->assertSee('production-detail?doc=100', false)->assertSee('/reports/production-card/100/export', false);
        $this->as($user)->get('/reports/production-card/999')->assertNotFound();
        $this->as($user)->get('/reports/production-card/999/export')->assertNotFound();
    }

    public function test_costs_need_the_production_detail_permission(): void
    {
        $plain = $this->staff(['reports.productionSummary', 'reports.productionCard.index', self::SHOW]);
        $summary = $this->as($plain)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31');
        $summary->assertOk()->assertDontSee('Cost reconciliation')->assertDontSee('Rp ')->assertDontSee('production-detail?', false);
        $this->assertNull($summary->viewData('reconciliation'));

        $this->as($plain)->get('/reports/production-card')->assertOk()->assertDontSee('Output value');
        $card = $this->as($plain)->get('/reports/production-card/100');
        $card->assertOk()->assertSee('Tomato Sauce')->assertDontSee('Rp ')->assertDontSee('Unit cost')->assertDontSee('production-detail?doc=100', false)
            ->assertSee('/reports/production-card/100/export', false);

        $book = $this->xlsx($this->as($plain)->get('/reports/production-summary?start=2026-10-30&end=2026-10-31&export=csv'));
        $this->assertSame(['Production Summary', 'By category & UOM', 'By warehouse', 'Notes'], $book->getSheetNames());
        $header = $this->table($book->getSheet(0), 'Category')['header'];
        $this->assertSame([], preg_grep('/cost|value/i', array_filter($header)), 'no cost columns');

        $cardBook = $this->xlsx($this->as($plain)->get('/reports/production-card/100/export'));
        $this->assertSame(['Production Card', 'Lines'], $cardBook->getSheetNames());
        $this->assertSame([], preg_grep('/cost/i', array_filter($this->table($cardBook->getSheet(1), 'Product Code')['header'])));

        $this->as($plain)->get('/reports/production-detail')->assertForbidden();
        $this->as($plain)->get('/reports/production-detail/export')->assertForbidden();
    }

    public function test_card_workbook(): void
    {
        DB::connection('reports_mysql')->table('tbl_production_lines')->insert(['id' => 1005, 'production_id' => 100,
            'parent_id' => 1001, 'item_id' => 8, 'quantity' => -1000, 'unitCost' => 0, 'idx' => 9, 'description' => '']);
        $user = $this->staff([self::SHOW, self::DETAIL]);
        $res = $this->as($user)->get('/reports/production-card/100/export');
        $this->assertStringContainsString('production-card-100_2026-10-30.xlsx', $res->headers->get('Content-Disposition'));
        $book = $this->xlsx($res);
        $this->assertSame(['Production Card', 'Lines', 'Reconciliation'], $book->getSheetNames());

        $info = $this->pairs($book->getSheet(0));
        $this->assertSame(100, $info['Document ID']);
        $this->assertSame('Kitchen', $info['Warehouse']);
        $this->assertSame(2, $info['Products']);
        $this->assertSame(3, $info['Ingredient lines']);

        $sheet = $book->getSheet(1);
        $t = $this->table($sheet, 'Product Code');
        $col = array_flip($t['header']);
        $lines = array_values(array_filter($t['data'], fn ($r) => in_array($r[$col['Line Type']], ['Output', 'Ingredient'], true)));
        $this->assertCount(5, $lines);
        $zero = collect($t['data'])->search(fn ($r) => $r[$col['Item Code']] === '00123');
        $this->assertSame('s', $sheet->getCell([$col['Item Code'] + 1, $t['row'] + 1 + $zero])->getDataType(), 'leading zeros kept as text');
        $this->assertSame(0.0, (float) $t['data'][$zero][$col['Extended Cost']], 'a recorded zero cost is 0');
        $this->assertStringContainsString('Recorded unit cost is zero', $t['data'][$zero][$col['Warnings']]);
        $this->assertSame('#,##0.000', $sheet->getStyle([$col['Unit Cost (recorded)'] + 1, $t['row'] + 1])->getNumberFormat()->getFormatCode());

        $ingredients = array_filter($lines, fn ($r) => $r[$col['Line Type']] === 'Ingredient');
        $this->assertEqualsWithDelta(30000, array_sum(array_column($ingredients, $col['Extended Cost'])), 1e-6);
        $subtotal = collect($t['data'])->first(fn ($r) => str_starts_with((string) $r[$col['Line Type']], 'Ingredient cost'));
        $this->assertEqualsWithDelta(30000, $subtotal[$col['Extended Cost']], 1e-6);
        $this->assertSame('Ingredient cost (incomplete)', $subtotal[$col['Line Type']], 'a zero-cost ingredient makes the subtotal incomplete');

        $page = $this->as($user)->get('/reports/production-card/100');
        $rec = $this->pairs($book->getSheet(2));
        $this->assertEqualsWithDelta((float) $page->viewData('outputValue'), $rec['Output value (recorded)'], 1e-6, 'workbook = page');
        $this->assertEqualsWithDelta((float) $page->viewData('ingredientCost'), $rec['Ingredient cost (recalculated, current conversions)'], 1e-6);
        $this->assertSame(1, $rec['Lines without a usable recorded cost']);
        $this->assertSame('No', $rec['Ingredient total complete']);
    }

    /* ───────────── detail page, pagination, exports ───────────── */

    public function test_detail_page_grouped_flat_and_empty(): void
    {
        $user = $this->staff([self::DETAIL]);
        $this->as($user)->get('/reports/production-detail')->assertOk()
            ->assertSee('Production History')->assertSee('Tomato Sauce')->assertSee('Syrup')->assertSee('/reports/production-card/101', false);
        $this->as($user)->get('/reports/production-detail?view=flat&quality=positive_ingredient')->assertOk()
            ->assertSee('Sugar')->assertDontSee('Tomato Sauce');
        $this->as($user)->get('/reports/production-detail?start=2026-10-01&end=2026-10-02')->assertOk()
            ->assertSee('No production lines match these filters');
    }

    public function test_detail_pagination_keeps_filters(): void
    {
        $this->seedLargeDocument(103, '2026-10-29 07:00:00', 149);
        $user = $this->staff([self::DETAIL]);
        $page = $this->as($user)->get('/reports/production-detail?warehouse_id=1&saved_by=Bulk');
        $page->assertOk();
        $this->assertSame(150, (int) $page->viewData('totals')->line_count);
        $this->assertCount(100, $page->viewData('lines'));
        $this->assertStringContainsString('warehouse_id=1', $page->viewData('paginator')->nextPageUrl());
        $this->assertStringContainsString('saved_by=Bulk', $page->viewData('paginator')->nextPageUrl());
        $this->assertCount(50, $this->as($user)->get('/reports/production-detail?warehouse_id=1&saved_by=Bulk&page=2')->viewData('lines'));
    }

    public function test_detail_workbook_reconciles_with_page_totals(): void
    {
        DB::connection('reports_mysql')->table('tbl_production_lines')->insert(['id' => 1005, 'production_id' => 100,
            'parent_id' => 1001, 'item_id' => 8, 'quantity' => 0, 'unitCost' => 0, 'idx' => 9, 'description' => '']);
        $user = $this->staff([self::DETAIL]);
        $query = 'start=2026-10-30&end=2026-10-31';
        $page = $this->as($user)->get('/reports/production-detail?' . $query);
        $totals = $page->viewData('totals');

        // ?format=csv (an earlier build's link) gives the same Excel file: nothing is a renamed CSV.
        foreach (['', '&format=csv'] as $alias) {
            $book = $this->xlsx($this->as($user)->get('/reports/production-detail/export?' . $query . $alias));
            $this->assertSame(['Production Detail', 'Totals', 'Reconciliation'], $book->getSheetNames());
        }
        $sheet = $book->getSheet(0);
        $t = $this->table($sheet, 'Production Date');
        $this->assertSame(ProductionDetailController::COLUMNS, $t['header']);
        $data = $t['data'];
        $this->assertCount((int) $totals->line_count, $data);
        $this->assertSame($page->viewData('lines')->map(fn ($l) => (string) $l['row']->production_id . '/' . $l['row']->item_code)->all(),
            array_map(fn ($r) => $r[1] . '/' . $r[3], $data), 'same rows in the same order as the page');

        $col = array_flip(ProductionDetailController::COLUMNS);
        $out = 0.0;
        $in = 0.0;
        foreach ($data as $r) {
            if ($r[$col['Extended Cost']] === null) {
                $this->assertSame('Not calculable', $r[$col['Extended Cost Basis']]);
                continue;
            }
            $r[$col['Line Type']] === 'Output' ? $out += $r[$col['Extended Cost']] : $in += $r[$col['Extended Cost']];
        }
        $this->assertEqualsWithDelta((float) $totals->output_value, $out, 1e-6);
        $this->assertEqualsWithDelta((float) $totals->input_cost, $in, 1e-6);

        $i = collect($data)->search(fn ($r) => $r[$col['Item Code']] === 'R-TOM');
        $tomato = $data[$i];
        $date = $sheet->getCell([1, $t['row'] + 1 + $i]);
        $this->assertSame('2026-10-30 09:15', \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($date->getValue())->format('Y-m-d H:i'));
        $this->assertSame('dd/mm/yyyy hh:mm', $sheet->getStyle($date->getCoordinate())->getNumberFormat()->getFormatCode());
        $this->assertSame(-2000.0, (float) $tomato[$col['Quantity (signed, recipe UOM)']]);
        $this->assertSame(2.0, (float) $tomato[$col['Inventory Qty']]);
        $this->assertSame('Estimate (current conversion)', $tomato[$col['Extended Cost Basis']]);
        $this->assertSame('Tomato Sauce', $tomato[$col['Product Name']]);
        $this->assertSame('#,##0.000', $sheet->getStyle([$col['Unit Cost (recorded)'] + 1, $t['row'] + 1])->getNumberFormat()->getFormatCode());
        $this->assertSame('#,##0.00', $sheet->getStyle([$col['Extended Cost'] + 1, $t['row'] + 1])->getNumberFormat()->getFormatCode());

        $z = collect($data)->search(fn ($r) => $r[$col['Item Name']] === 'Leading zero code');
        $this->assertSame('00123', $data[$z][$col['Item Code']]);
        $this->assertSame('s', $sheet->getCell([$col['Item Code'] + 1, $t['row'] + 1 + $z])->getDataType());
        $salt = collect($data)->first(fn ($r) => $r[$col['Item Code']] === 'R-SALT');
        $this->assertSame(10.0, (float) $salt[$col['Produced / Consumed Qty']], 'consumed 10 gr (recipe UOM)');
        $this->assertNull($salt[$col['Extended Cost']], 'not calculable: empty, never 0');
        $this->assertNull($salt[$col['Inventory Qty']]);

        $sum = $this->pairs($book->getSheetByName('Totals'));
        $this->assertSame((int) $totals->line_count, $sum['Lines']);
        $this->assertEqualsWithDelta((float) $totals->input_cost, $sum['Ingredient cost (current conversion), these lines'], 1e-6);
        $this->assertSame('No', $sum['Ingredient total complete']);
    }

    public function test_detail_workbook_of_one_document(): void
    {
        $user = $this->staff([self::DETAIL]);
        $book = $this->xlsx($this->as($user)->get('/reports/production-detail/export?doc=102'));
        $data = $this->table($book->getSheet(0), 'Production Date')['data'];
        $this->assertSame(['102', '102', '102'], array_column($data, 1), 'a document opens whatever its date');
        $rec = $this->pairs($book->getSheetByName('Reconciliation'));
        $this->assertSame('Yes', $rec['Output total complete']);
        $this->assertSame('Yes', $rec['Ingredient total complete']);
        $this->assertEqualsWithDelta(0.0, $rec['Difference (output - ingredients)'], 1e-6);
    }

    public function test_detail_workbook_is_limited_never_truncated(): void
    {
        $this->seedLargeDocument(103, '2026-10-29 07:00:00', ProductionDetailController::MAX_XLSX);
        $user = $this->staff([self::DETAIL]);
        foreach (['', '&format=csv'] as $alias) {
            $res = $this->as($user)->get('/reports/production-detail/export?saved_by=Bulk' . $alias);
            $res->assertRedirect();
            $this->assertStringContainsString('saved_by=Bulk', $res->headers->get('Location'));
            $res->assertSessionHas('export_error', fn ($m) => str_contains($m, 'Nothing was exported') && str_contains($m, '10.001'));
        }

        // Exactly at the limit: every line, nothing cut off.
        DB::connection('reports_mysql')->table('tbl_production_lines')->where('id', 100000 + ProductionDetailController::MAX_XLSX)->delete();
        $book = $this->xlsx($this->as($user)->get('/reports/production-detail/export?saved_by=Bulk'));
        $data = $this->table($book->getSheet(0), 'Production Date')['data'];
        $this->assertCount(ProductionDetailController::MAX_XLSX, $data);
        $this->assertSame(ProductionDetailController::MAX_XLSX, $this->pairs($book->getSheetByName('Totals'))['Lines']);
    }

    /* ───────────── authorisation ───────────── */

    public function test_pages_and_exports_need_their_permissions(): void
    {
        $none = $this->staff(['reports.productionSummary']);
        foreach (['/reports/production-detail', '/reports/production-detail/export', '/reports/production-detail/export?format=csv',
            '/reports/production-card', '/reports/production-card/100', '/reports/production-card/100/export'] as $url) {
            $this->as($none)->get($url)->assertForbidden();
        }
        $show = $this->staff([self::SHOW]);
        $this->as($show)->get('/reports/production-detail')->assertForbidden();
        $this->as($show)->get('/reports/production-detail/export')->assertForbidden();
        $this->as($show)->get('/reports/production-summary')->assertForbidden();
        $this->as($show)->get('/reports/production-summary?export=csv')->assertForbidden();
        $this->as($this->staff([self::DETAIL]))->get('/reports/production-card/100')->assertForbidden();
        $this->as($this->staff([self::DETAIL]))->get('/reports/production-card/100/export')->assertForbidden();
        $this->flushSession();
        $this->get('/reports/production-detail')->assertRedirect();
        $this->get('/reports/production-detail/export?format=csv')->assertRedirect();
        $this->get('/reports/production-card/100/export')->assertRedirect();
    }

    public function test_restricted_staff_cannot_reach_today_by_any_route(): void
    {
        $restricted = $this->staff(self::ALL, restricted: true);
        $as = fn () => $this->as($restricted);

        // The middleware moves today's dates (also an empty or garbled end date) to yesterday.
        $as()->get('/reports/production-summary')->assertRedirect();
        $as()->get('/reports/production-summary?start=2026-10-30&end=')->assertRedirect();
        $as()->get('/reports/production-detail?start=2026-10-31&end=2026-10-31')->assertRedirect();

        // An end date the middleware does not see as today ("0") falls back to today in the filters: they still
        // end the period yesterday.
        $res = $as()->get('/reports/production-summary?start=2026-10-30&end=0');
        $res->assertOk()->assertSee('P-SAUCE')->assertDontSee('P-SYRUP')->assertSee('not available until the day is closed');
        $this->assertSame('2026-10-30', $res->viewData('f')->end);
        $as()->get('/reports/production-card?start=2026-10-01&end=0')->assertOk()
            ->assertSee('/reports/production-card/100', false)->assertDontSee('/reports/production-card/101', false);
        $as()->get('/reports/production-detail?start=2026-10-30&end=0')->assertOk()->assertSee('P-SAUCE')->assertDontSee('P-SYRUP');

        // By document ID: page, print view (same page), Excel, Detail and its export.
        $as()->followingRedirects()->get('/reports/production-card/101')->assertForbidden()->assertSee('not available until the day is closed');
        $as()->get('/reports/production-card/101?start=2026-10-30&end=2026-10-30')->assertForbidden();
        $as()->followingRedirects()->get('/reports/production-card/101/export')->assertForbidden();
        $as()->get('/reports/production-card/101/export?start=2026-10-30&end=2026-10-30')->assertForbidden();
        $detail = $as()->get('/reports/production-detail?start=2026-10-01&end=2026-10-30&doc=101');
        $detail->assertOk()->assertSee('No production lines match these filters');
        $this->assertSame(0, (int) $detail->viewData('totals')->line_count);
        $this->assertNull($detail->viewData('reconciliation')->output_value, 'the reconciliation does not read it either');
        $book = $this->xlsx($as()->get('/reports/production-detail/export?start=2026-10-01&end=2026-10-30&doc=101'));
        $this->assertSame([], array_filter($this->table($book->getSheet(0), 'Production Date')['data'], fn ($r) => $r[1] !== null));
        $sum = $this->xlsx($as()->get('/reports/production-summary?start=2026-10-30&end=0&export=csv'));
        $this->assertNotContains('P-SYRUP', array_column($this->table($sum->getSheet(0), 'Category')['data'], 2));

        // Older documents stay open to them, by number too.
        $as()->followingRedirects()->get('/reports/production-card/100')->assertOk();
        $as()->get('/reports/production-card/100/export?start=2026-10-30&end=2026-10-30')->assertOk();

        // Staff without the restriction see today; restricted staff too once the day is closed.
        $open = $this->staff(self::ALL);
        $this->as($open)->get('/reports/production-card/101')->assertOk()->assertSee('Syrup');
        $this->as($open)->get('/reports/production-card/101/export')->assertOk();
        $this->as($open)->get('/reports/production-summary')->assertOk()->assertSee('P-SYRUP');
        DB::connection('reports_mysql')->table('tbl_daily_procedures')->insert(['date' => '2026-10-31', 'closedBy_id' => 1]);
        $as()->get('/reports/production-card/101')->assertOk();
        $as()->get('/reports/production-summary')->assertOk()->assertSee('P-SYRUP');
    }

    public function test_detail_is_in_the_sidebar_only_with_the_permission(): void
    {
        $this->as($this->staff([self::DETAIL]))->get('/reports/production-detail')->assertOk()->assertSee('Production Detail');
        foreach ([['reports.productionSummary'], ['reports.productionSummary', self::SHOW]] as $routes) {
            $res = $this->as($this->staff($routes))->get('/reports/production-summary?start=2026-10-30&end=2026-10-31');
            $res->assertOk();
            $this->assertStringNotContainsString(route('reports.productionDetail'), $res->getContent(), implode(',', $routes));
        }
    }

    public function test_sidebar_marks_the_right_production_entry_active(): void
    {
        $user = $this->staff(self::ALL);
        $active = function (string $url) use ($user): array {
            preg_match_all('/<a href="([^"]+)"[^>]*aria-current="page"/s', $this->as($user)->get($url)->assertOk()->getContent(), $m);

            return array_values(array_unique(array_map(fn ($h) => parse_url($h, PHP_URL_PATH), $m[1])));
        };
        $this->assertSame(['/reports/production-detail'], $active('/reports/production-detail'));
        $this->assertSame(['/reports/production-card'], $active('/reports/production-card/100'), 'a card belongs to Production Card, not Detail');
        $this->assertSame(['/reports/production-card'], $active('/reports/production-card'));
    }

    /* ───────────── Quinos read-only, MySQL 5.0 SQL ───────────── */

    public function test_quinos_queries_are_selects_without_image_or_newer_sql(): void
    {
        $user = $this->staff(self::ALL, restricted: true);
        $range = 'start=2026-10-01&end=2026-10-30';
        foreach (["/reports/production-summary?$range", "/reports/production-summary?$range&export=csv",
            "/reports/production-card?$range", "/reports/production-card/100?$range", "/reports/production-card/100/export?$range",
            "/reports/production-detail?$range&quality=any", "/reports/production-detail?$range&view=flat&product=Syrup",
            "/reports/production-detail/export?$range", "/reports/production-detail/export?$range&format=csv"] as $url) {
            $res = $this->as($user)->get($url);
            $this->assertTrue($res->isOk(), $url);
            if ($res->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
                $res->streamedContent();
            }
        }

        $this->assertNotEmpty($this->quinosSql);
        foreach ($this->quinosSql as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, $sql);
            $this->assertDoesNotMatchRegularExpression('/\bimage\b|\bwith\s+\w+\s+as\s*\(|\bover\s*\(|\bjson_|\brow_number\b|\blateral\b|\bgroup_concat\b/i', $sql, $sql);
            $this->assertDoesNotMatchRegularExpression('/"?i"?\."?\*|"tbl_items"\.\*|select \* from "tbl_items"/i', $sql, 'explicit columns only');
        }
    }

    public function test_production_code_has_no_write_or_newer_sql(): void
    {
        $files = [
            app_path('Services/Reports/Production/ProductionReport.php'),
            app_path('Http/Controllers/ProductionSummaryController.php'),
            app_path('Http/Controllers/ProductionCardController.php'),
            app_path('Http/Controllers/ProductionDetailController.php'),
        ];
        foreach ($files as $file) {
            $code = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/->(insert|update|delete|upsert|truncate|statement|unprepared|insertGetId|increment|decrement)\s*\(/i', $code, $file);
            $this->assertDoesNotMatchRegularExpression('/\b(INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|CREATE\s+(TABLE|INDEX|VIEW|PROCEDURE)|DROP\s+|ALTER\s+TABLE|ROW_NUMBER|OVER\s*\(|JSON_\w+\(|WITH\s+RECURSIVE)/i', $code, $file);
            $this->assertStringNotContainsString("DB::connection('mysql')", $code, $file);
        }
    }
}
