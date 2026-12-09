<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\ReportMailer;
use App\Services\Reports\ItemEngineeringReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsMenuEngineering;
use Tests\TestCase;

/**
 * Item Engineering against a small SQLite stand-in for Quinos:
 *
 *   Flour 101   kg/gr ×1000, average 12 000/kg, purchase 60 000 per sack of 5 kg
 *   Butter 102  kg/gr ×1000, no average, purchase 100 000 per block of 2 kg  → 50 000/kg
 *   Dough 103   sub-recipe, yield 2 kg: 1000 gr flour + 200 gr butter = 22 000 → 11 000/kg
 *   Salt 104    no inventory→recipe conversion
 *   Bread 201   Mains, price 2 = 50 000 (price 1 = 45 000), yield 4: 500 gr dough + 100 gr flour = 6 700 → 1 675 per portion
 *   Pie 202     Mains, price 2 = 20 000: 1000 gr dough + 1 gr salt (no conversion) = 11 000 partial
 *               (incomplete: no verified cost %, margin or class; 55 % is only indicative, a lower bound)
 *   Soda 203    Drinks, price 1 only (falls back from price 2), no recipe, average 3 000, purchase 24 000 per crate of 12 → 2 000
 *   Loop 204    inactive, recipe uses 205 whose recipe uses 204
 *
 *   Modifier page 50 "Bread spread" (forced) on Bread: Butter pat 301 (recipe 10 gr butter = 500),
 *   Jam 302 (average 800), Honey 303 (inactive). Sold with the 30 breads: 20 butter pats, 10 jam,
 *   and 1 soda that is not on the page ("Other add-ons chosen"): 21 000 ÷ 30 = 700 per portion.
 */
class ItemEngineeringTest extends TestCase
{
    use IsolatedReportDatabases, SeedsMenuEngineering;

    private const TODAY = '2026-10-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        $this->seedQuinos();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function report(array $query = []): array
    {
        $report = app(ItemEngineeringReport::class);
        $result = $report->run(ItemEngineeringReport::filters(Request::create('/', 'GET', $query)));
        $result['byCode'] = $result['rows']->keyBy('code');

        return $result;
    }

    private function staff(array $routes, bool $restricted = false): StaffUser
    {
        $user = StaffUser::create([
            'name' => 'IE ' . count($routes), 'username' => 'ie' . uniqid(), 'password' => bcrypt('x'),
            'is_active' => true, 'restrict_today_report' => $restricted,
        ]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    /* ─────────────── costing ─────────────── */

    public function test_recipe_cost_uses_yield_and_costs_sub_recipes(): void
    {
        $bread = $this->report()['byCode']['M-BREAD'];

        $this->assertEqualsWithDelta(6700, $bread['batchCost'], 0.001);
        $this->assertEqualsWithDelta(1675, $bread['cost'], 0.001, 'batch ÷ yield of 4');
        $this->assertEqualsWithDelta(3.35, $bread['costPct'], 0.001);
        $this->assertEqualsWithDelta(48325, $bread['margin'], 0.001);

        $dough = collect($bread['lines'])->firstWhere('code', 'P-DOUGH');
        $this->assertTrue($dough['subRecipe']);
        $this->assertSame('recipe', $dough['source']);
        $this->assertEqualsWithDelta(11000, $dough['unitCost'], 0.001, 'dough batch 22 000 ÷ 2 kg');
        $this->assertEqualsWithDelta(0.5, $dough['invQty'], 0.0001);
        $this->assertEqualsWithDelta(5500 / 6700, $dough['share'], 0.0001);
        $this->assertSame([], array_values(array_intersect($bread['flags'], ['missing_cost', 'no_recipe', 'cycle'])));
    }

    public function test_missing_conversion_target_and_no_recipe_flags(): void
    {
        $rows = $this->report()['byCode'];

        $pie = $rows['M-PIE'];
        // Incomplete recipe: the partial cost is kept, but no verified cost %, margin or target flag.
        $this->assertFalse($pie['verified']);
        $this->assertSame('partial', $pie['costStatus']);
        $this->assertEqualsWithDelta(11000, $pie['cost'], 0.001);
        $this->assertNull($pie['costPct']);
        $this->assertNull($pie['margin']);
        $this->assertEqualsWithDelta(55, $pie['indicativeCostPct'], 0.001, 'lower bound, shown as such');
        $this->assertContains('missing_cost', $pie['flags']);
        $this->assertNotContains('over_target', $pie['flags'], 'a partial cost is never compared with the target');
        $salt = collect($pie['lines'])->firstWhere('code', 'R-SALT');
        $this->assertNull($salt['invQty']);
        $this->assertContains('no_conversion', $salt['flags']);

        $this->assertContains('no_recipe', $rows['D-SODA']['flags']);
        $this->assertContains('price_fallback', $rows['D-SODA']['flags'], 'no price 2: price 1 is used');
        $this->assertEqualsWithDelta(10000, $rows['D-SODA']['price'], 0.001);
        $this->assertNotContains('price_fallback', $rows['M-BREAD']['flags']);
        $this->assertSame('average', $rows['D-SODA']['costSource']);
        $this->assertEqualsWithDelta(3000, $rows['D-SODA']['cost'], 0.001);
        $this->assertSame('reference', $rows['D-SODA']['costStatus'], 'no recipe: own cost shown as a reference');
        $this->assertNull($rows['D-SODA']['costPct']);
        $this->assertEqualsWithDelta(30, $rows['D-SODA']['indicativeCostPct'], 0.001);
        $this->assertNotContains('over_target', $rows['D-SODA']['flags']);
    }

    public function test_recipe_loop_is_flagged_instead_of_recursing(): void
    {
        $loop = $this->report()['byCode']['M-LOOP'];

        $this->assertContains('cycle', $loop['flags']);
        $this->assertContains('missing_cost', $loop['flags']);
        $this->assertSame(0.0, (float) $loop['cost']);
    }

    public function test_cost_basis_changes_the_cost_chain(): void
    {
        $this->assertEqualsWithDelta(2000, $this->report(['basis' => 'purchase'])['byCode']['D-SODA']['cost'], 0.001, '24 000 ÷ 12');

        // Last purchase of flour: 66 000 per 5 kg = 13 200/kg. Dough = (13 200 + 10 000) ÷ 2 = 11 600/kg.
        // Bread = (0.5 × 11 600 + 0.1 × 13 200) ÷ 4 = 1 780.
        $last = $this->report(['basis' => 'last'])['byCode'];
        $this->assertEqualsWithDelta(1780, $last['M-BREAD']['cost'], 0.001);
        $this->assertSame('last', collect($last['M-BREAD']['lines'])->firstWhere('code', 'R-FLOUR')['source']);

        $this->assertEqualsWithDelta(45000, $this->report(['price_level' => 1])['byCode']['M-BREAD']['price'], 0.001);
        $this->assertNotContains('price_fallback', $this->report(['price_level' => 1])['byCode']['D-SODA']['flags']);
    }

    public function test_menu_engineering_classes_from_sales(): void
    {
        $r = $this->report(['start' => '2026-10-01', 'end' => '2026-10-30']);
        $rows = $r['byCode'];

        $this->assertEqualsWithDelta(30, $rows['M-BREAD']['qty'], 0.001, 'void quantity removed');
        $this->assertEqualsWithDelta(10, $rows['M-PIE']['qty'], 0.001, 'voided check ignored');
        $this->assertEqualsWithDelta(19000, $rows['M-PIE']['avgPrice'], 0.001, 'after discount');
        $this->assertNull($rows['M-PIE']['cmUnit'], 'incomplete cost: no contribution');
        $this->assertNull($rows['M-PIE']['cmTotal']);
        $this->assertEqualsWithDelta(0.75, $rows['M-BREAD']['mix'], 0.0001, 'popularity still counts every item on the menu');
        $this->assertEqualsWithDelta(0.25, $rows['M-PIE']['mix'], 0.0001);

        $this->assertSame('star', $rows['M-BREAD']['class']);
        $this->assertNull($rows['M-PIE']['class'], 'incomplete cost: not classified');
        $this->assertNull($rows['D-SODA']['class'], 'no recipe: a reference cost is not used for classification');
        $this->assertNull($rows['M-LOOP']['class'], 'inactive and unsold: not on the menu, not counted in N');
        $this->assertSame(1, $r['summary']['classes']['star']);
        $this->assertSame(3, $r['summary']['unverified']);
        $this->assertEqualsWithDelta(1500000, $r['summary']['verifiedNet'], 0.001, 'only bread is verified');
        $this->assertEqualsWithDelta(30 * (50000 - 1675), $r['summary']['cmTotal'], 0.001);
        $this->assertEqualsWithDelta(1500000 + 190000 + 50000, $r['summary']['net'], 0.001);

        $this->assertNull($this->report()['byCode']['M-BREAD']['class'], 'no period, no class');
    }

    public function test_filters(): void
    {
        $codes = fn (array $q) => $this->report($q)['rows']->pluck('code')->sort()->values()->all();

        $this->assertSame(['D-SODA', 'M-BREAD', 'M-LOOP', 'M-PIE'], $codes([]));
        $this->assertSame(['D-SODA', 'M-BREAD', 'M-PIE'], $codes(['active' => 'yes']));
        $this->assertSame(['D-SODA'], $codes(['category' => '11']));
        $this->assertSame(['M-PIE'], $codes(['q' => 'pie']));
        // Cost % filters and the target flag use verified costs only (pie is incomplete, soda has no recipe).
        $this->assertSame([], $codes(['flag' => 'over_target']));
        $this->assertSame(['M-PIE'], $codes(['flag' => 'missing_cost', 'active' => 'yes']));
        $this->assertSame([], $codes(['cost_min' => '40']));
        $this->assertSame(['M-BREAD'], $codes(['cost_max' => '30', 'active' => 'yes']));
        $this->assertSame(['M-BREAD'], $codes(['class' => 'star', 'start' => '2026-10-01', 'end' => '2026-10-30']));
        $this->assertContains('P-DOUGH', $codes(['type' => 'recipe']));
        $this->assertContains('R-SALT', $codes(['type' => 'all']));
        $this->assertSame([], $codes(['dept' => '2']), 'no sales items in the store department');

        $f = ItemEngineeringReport::filters(Request::create('/', 'GET', ['view' => 'x', 'basis' => 'x', 'price_level' => 9, 'target' => 500, 'start' => 'bad']));
        $this->assertSame(['menu', 'average', 2, 35.0, null], [$f['view'], $f['basis'], $f['price_level'], $f['target'], $f['start']]);
    }

    public function test_purchasing_view(): void
    {
        $r = $this->report(['view' => 'purchasing']);
        $flour = $r['byCode']['R-FLOUR'];

        $this->assertSame(['D-SODA', 'R-BUTTER', 'R-FLOUR'], $r['rows']->pluck('code')->sort()->values()->all());
        $this->assertSame(2, $flour['purchases']);
        $this->assertEqualsWithDelta(186000, $flour['spend'], 0.001);
        $this->assertEqualsWithDelta(15, $flour['invQty'], 0.001);
        $this->assertEqualsWithDelta(10, $flour['change'], 0.001, '12 000 → 13 200 per kg');
        $this->assertSame('2026-10-15', $flour['lastDate']);
        $this->assertSame('Supplier B', $flour['lastSupplier']);
        $this->assertSame(2, $flour['suppliers']);
        $this->assertSame(2, $flour['usedIn'], 'dough and bread');
        $this->assertEqualsWithDelta(12, $flour['recipeUnitCost'], 0.0001, 'per gram');
        $this->assertSame(0, $r['byCode']['R-BUTTER']['purchases']);
        $this->assertSame(1, $r['summary']['increases']);

        $this->assertSame(['R-FLOUR'], $this->report(['view' => 'purchasing', 'supplier' => '1'])['rows']->pluck('code')->all());
        $this->assertSame(1, $this->report(['view' => 'purchasing', 'start' => '2026-10-01', 'end' => '2026-10-30'])['byCode']['R-FLOUR']['purchases']);
    }

    public function test_sub_recipe_lines_list_their_own_ingredients_scaled(): void
    {
        // Sub-recipe trees are built for the item detail only (the list keeps flat lines).
        $this->assertSame([], collect($this->report()['byCode']['M-BREAD']['lines'])->firstWhere('code', 'P-DOUGH')['children']);
        $report = app(ItemEngineeringReport::class);
        $f = ItemEngineeringReport::filters(Request::create('/', 'GET'));
        $dough = collect($report->menuItem($f, 201)['lines'])->firstWhere('code', 'P-DOUGH');
        $kids = collect($dough['children'])->keyBy('code');

        // Bread uses 0.5 kg of a 2 kg dough batch: a quarter of 1000 gr flour and 200 gr butter.
        $this->assertEqualsWithDelta(250, $kids['R-FLOUR']['qty'], 0.0001);
        $this->assertEqualsWithDelta(3000, $kids['R-FLOUR']['cost'], 0.001);
        $this->assertEqualsWithDelta(50, $kids['R-BUTTER']['qty'], 0.0001);
        $this->assertEqualsWithDelta(2500, $kids['R-BUTTER']['cost'], 0.001);
        $this->assertEqualsWithDelta($dough['cost'], $kids->sum('cost'), 0.001, 'children add up to the line');
        $this->assertSame([], collect($report->menuItem($f, 202)['lines'])->firstWhere('code', 'R-SALT')['children']);
    }

    public function test_modifier_pages_options_and_cost_per_portion(): void
    {
        $bread = $this->report()['byCode']['M-BREAD'];
        $this->assertCount(1, $bread['modifiers']);
        $page = $bread['modifiers'][0];
        $this->assertSame(['Bread spread', true], [$page['name'], $page['forced']]);
        $this->assertSame(['X-BUTTER', 'X-JAM', 'X-HONEY'], array_column($page['options'], 'code'));
        $this->assertEqualsWithDelta(500, $page['options'][0]['cost'], 0.001, '10 gr butter');
        $this->assertSame('recipe', $page['options'][0]['source']);
        $this->assertCount(1, $page['options'][0]['lines']);
        $this->assertSame([500.0, 800.0], [(float) $page['minCost'], (float) $page['maxCost']], 'inactive honey left out of the range');
        $this->assertNull($page['options'][0]['sold'], 'no period');
        $this->assertNull($bread['modCost']);
        $this->assertSame([], $this->report()['byCode']['M-PIE']['modifiers']);

        $bread = $this->report(['start' => '2026-10-01', 'end' => '2026-10-30'])['byCode']['M-BREAD'];
        $this->assertSame([20.0, 10.0, 0.0], array_column($bread['modifiers'][0]['options'], 'sold'), 'voided check ignored');
        $this->assertSame('Other add-ons chosen', $bread['modifiers'][1]['name']);
        $this->assertSame(['D-SODA'], array_column($bread['modifiers'][1]['options'], 'code'));
        $this->assertEqualsWithDelta(700, $bread['modCost'], 0.001);
        $this->assertEqualsWithDelta(4.75, $bread['costPctWithMods'], 0.0001);
        $this->assertEqualsWithDelta(3.35, $bread['costPct'], 0.0001, 'cost % itself is without modifiers');
    }

    /* ─────────────── http, export, email ─────────────── */

    public function test_page_requires_permission_and_renders_both_views(): void
    {
        $this->as($this->staff(['dashboard']))->get('/reports/item-engineering')->assertForbidden();
        $this->as($this->staff(['dashboard']))->get('/reports/item-engineering/export')->assertForbidden();
        $this->as($this->staff(['dashboard']))->get('/reports/item-engineering/item/201')->assertForbidden();

        $user = $this->staff(['reports.itemEngineering']);
        $writes = [];
        DB::connection('reports_mysql')->listen(function ($q) use (&$writes) {
            if ($q->connectionName === 'reports_mysql' && !preg_match('/^\s*select\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $this->as($user)->get('/reports/item-engineering')->assertOk()
            ->assertSee('Item Engineering')->assertSee('Bread')->assertSee('1 modifier group')->assertDontSee('Contrib. / unit')
            ->assertSee(route('reports.itemEngineering.item', ['id' => 201]))
            ->assertDontSee('Butter pat', false);                                    // detail loads when the row opens
        $this->as($user)->get('/reports/item-engineering?start=2026-10-01&end=2026-10-30')->assertOk()
            ->assertSee('Contrib. / unit')->assertSee('Popular, low contribution')->assertSee('Net sales');

        // Row detail: recipe with the sub-recipe toggle, and modifier pages.
        $this->as($user)->get('/reports/item-engineering/item/201')->assertOk()
            ->assertSee('Recipe total')->assertSee('Show ingredients of Dough')->assertSee('Flour')
            ->assertSee('Bread spread')->assertSee('Forced')->assertSee('Butter pat')->assertSee('Honey')
            ->assertDontSee('Other add-ons chosen')->assertDontSee('<html', false);
        $this->as($user)->get('/reports/item-engineering/item/201?start=2026-10-01&end=2026-10-30')->assertOk()
            ->assertSee('Other add-ons chosen')->assertSee('cost % incl. modifiers')->assertSee('20×');
        $this->as($user)->get('/reports/item-engineering/item/999')->assertNotFound();
        $this->as($user)->get('/reports/item-engineering?view=purchasing')->assertOk()
            ->assertSee('Flour')->assertSee('Supplier B')->assertDontSee('Guest');

        $this->assertSame([], $writes, 'reports_mysql is read only');
    }

    public function test_restricted_staff_period_is_clamped_to_yesterday(): void
    {
        $user = $this->staff(['reports.itemEngineering'], restricted: true);

        $this->as($user)->get('/reports/item-engineering')->assertOk()->assertDontSee('period ends yesterday');
        $this->as($user)->get('/reports/item-engineering?start=2026-10-25&end=2026-10-31')->assertOk()
            ->assertSee('period ends yesterday')->assertSee('30 Oct 2026');
    }

    public function test_excel_export_has_sheets_headers_and_numbers(): void
    {
        $user = $this->staff(['reports.itemEngineering']);
        $response = $this->as($user)->get('/reports/item-engineering/export?start=2026-10-01&end=2026-10-30&active=yes');
        $response->assertOk();
        $this->assertStringContainsString('.xlsx', (string) $response->headers->get('Content-Disposition'));

        $book = $this->load($response->streamedContent());
        $this->assertSame(['Item Engineering', 'Recipe lines', 'Sub-recipes', 'Modifiers', 'Modifiers chosen', 'Notes'], $book->getSheetNames());

        $sheet = $book->getSheetByName('Item Engineering');
        $headerRow = $this->findRow($sheet, 'Department');
        $headers = $sheet->rangeToArray('A' . $headerRow . ':X' . $headerRow)[0];
        $this->assertSame(['Department', 'Category', 'Code', 'Item'], array_slice($headers, 0, 4));
        $this->assertSame('Class', $headers[22]);

        $breadRow = $this->findRow($sheet, 'Kitchen', fn ($row) => $row[3] === 'Bread');
        $this->assertEqualsWithDelta(1675, $sheet->getCell('G' . $breadRow)->getValue(), 0.001);
        $this->assertEqualsWithDelta(0.0335, $sheet->getCell('H' . $breadRow)->getValue(), 0.00001, 'percent stored as a fraction');
        $this->assertSame('0.0%', $sheet->getStyle('H' . $breadRow)->getNumberFormat()->getFormatCode());
        $this->assertSame('Star', $sheet->getCell('W' . $breadRow)->getValue());

        $lines = $book->getSheetByName('Recipe lines')->toArray();
        $this->assertNotEmpty(array_filter($lines, fn ($l) => $l[1] === 'Bread' && $l[3] === 'Dough' && $l[12] === 'Yes'));
        $this->assertEmpty(array_filter($lines, fn ($l) => $l[1] === 'Bread' && $l[2] === 'R-BUTTER'), 'sub-recipe ingredients are not repeated here');

        $subs = $book->getSheetByName('Sub-recipes')->toArray(null, false, false);
        $flour = collect($subs)->first(fn ($l) => $l[0] === 'P-DOUGH' && $l[6] === 'R-FLOUR');
        $this->assertEqualsWithDelta(2, $flour[2], 0.0001, 'yield');
        $this->assertEqualsWithDelta(22000, $flour[4], 0.001, 'batch cost');
        $this->assertEqualsWithDelta(1000, $flour[8], 0.0001, 'per batch, not scaled');
        $this->assertCount(2, array_filter($subs, fn ($l) => $l[0] === 'P-DOUGH'), 'listed once although bread and pie use it');

        $sheet = $book->getSheetByName('Item Engineering');
        $headers = $sheet->rangeToArray('A' . $headerRow . ':AA' . $headerRow)[0];
        $this->assertSame(['Modifier pages', 'Modifier cost / portion', 'Cost % incl. modifiers'], array_slice($headers, 24, 3));
        $this->assertSame('Bread spread', $sheet->getCell('Y' . $breadRow)->getValue());
        $this->assertEqualsWithDelta(700, $sheet->getCell('Z' . $breadRow)->getValue(), 0.001);

        $mods = $book->getSheetByName('Modifiers')->toArray(null, false, false);
        $butter = collect($mods)->first(fn ($m) => $m[0] === 'Bread spread' && $m[4] === 'X-BUTTER');
        $this->assertSame(['Yes', 1], [$butter[1], (int) $butter[3]]);
        $this->assertEqualsWithDelta(500, $butter[8], 0.001);

        $chosen = $book->getSheetByName('Modifiers chosen')->toArray(null, false, false);
        $butter = collect($chosen)->first(fn ($m) => $m[1] === 'Bread' && $m[4] === 'X-BUTTER');
        $this->assertEqualsWithDelta(20, $butter[6], 0.001);
        $this->assertEqualsWithDelta(10000, $butter[9], 0.001);
        $this->assertNull(collect($chosen)->first(fn ($m) => $m[4] === 'X-HONEY'), 'only options that were chosen');

        $purchasing = $this->load($this->as($user)->get('/reports/item-engineering/export?view=purchasing')->streamedContent());
        $this->assertSame(['Purchasing items', 'Notes'], $purchasing->getSheetNames());
        $this->assertStringContainsString('2026-08-03 to 2026-10-31', (string) $purchasing->getSheet(0)->getCell('A1')->getValue());
    }

    public function test_email_builds_the_same_workbook(): void
    {
        $this->assertArrayHasKey('itemEngineering', ReportMailer::REPORTS);

        $file = app(ReportMailer::class)->build('itemEngineering', Carbon::parse('2026-10-01'), Carbon::parse('2026-10-30'), [
            'view' => 'menu', 'start' => '2026-10-01', 'end' => '2026-10-30', 'page' => 3,
        ]);

        $this->assertStringEndsWith('.xlsx', $file['name']);
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $file['mime']);
        $this->assertSame(['Item Engineering', 'Recipe lines', 'Sub-recipes', 'Modifiers', 'Modifiers chosen', 'Notes'], $this->load($file['data'])->getSheetNames());
    }

    private function load(string $bytes): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'ie') . '.xlsx';
        file_put_contents($path, $bytes);
        try {
            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }

    private function findRow($sheet, string $first, ?callable $where = null): int
    {
        foreach ($sheet->toArray(null, false, false) as $i => $row) {
            if ($row[0] === $first && (!$where || $where($row))) {
                return $i + 1;
            }
        }
        $this->fail("No row starting with [$first].");
    }
}
