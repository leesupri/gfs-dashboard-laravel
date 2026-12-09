<?php

namespace Tests\Feature;

use App\Mail\MenuCostAlertMail;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertDelivery;
use App\Models\MenuCostAlertItem;
use App\Models\MenuCostRecipientGroup;
use App\Models\MenuCostSnapshot;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\MenuCost\MenuCostAlertService;
use App\Services\MenuCost\MenuCostEvaluator;
use App\Services\MenuCost\MenuCostSettings;
use App\Services\MenuCost\MenuCostSnapshots;
use App\Services\Reports\ItemEngineeringReport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsMenuEngineering;
use Tests\TestCase;

/**
 * Nested recipe cost integrity, memoisation, calculation limits and recipient handling.
 * The ItemEngineeringTest stand-in for Quinos plus (category 12 "Pizza"):
 *
 *   Olive oil 401  kg/gr ×1000, NO cost
 *   Sauce 402      sub-recipe, yield 1 kg: 100 gr flour (1 200) + 50 gr oil (no cost)    → 1 200/kg partial
 *   Pizza base 403 sub-recipe, yield 1 kg: 500 gr dough (5 500) + 200 gr sauce (240)     → 5 740/kg partial
 *   Yield base 404 sub-recipe with yield −1 (invalid): 1 kg flour                         → 12 000 partial
 *   Pizza 211      price 60 000: 300 gr base          → 1 722 partial, 3 levels down to the oil
 *   Toast 212      price 20 000: 200 gr sauce          → 240 partial (missing cost one level down)
 *   Salad 213      price 30 000: 100 gr oil            → 0 (missing cost in its own recipe)
 *   Qty 214        price 10 000: 0 gr flour + 100 gr butter → 5 000 partial (invalid quantity)
 *   Yield 215      price 10 000: 100 gr yield base     → 1 200 partial (invalid yield)
 *   Garlic 216     price 15 000: 100 gr flour          → 1 200 verified
 *   Sales 21 Oct: 50 pizza, 10 toast, 20 garlic.
 * No real e-mail (Mail::fake); Quinos is only read.
 */
class MenuCostIntegrityTest extends TestCase
{
    use IsolatedReportDatabases, SeedsMenuEngineering;

    private const TODAY = '2026-10-31';
    private const PERIOD = ['start' => '2026-10-01', 'end' => '2026-10-30'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse(self::TODAY . ' 10:00:00', 'Asia/Jakarta'));
        $this->seedQuinos();
        $this->seedNested();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedNested(): void
    {
        $db = DB::connection('reports_mysql');
        $db->table('tbl_categories')->insert(['id' => 12, 'name' => 'Pizza', 'department_id' => 1]);
        $kg = ['uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 1000, 'category_id' => 20];
        $sale = fn (int $id, string $code, string $name, int $price) => ['id' => $id, 'code' => $code, 'name' => $name, 'category_id' => 12, 'sales' => 1, 'price2' => $price];
        foreach ([
            ['id' => 401, 'code' => 'R-OIL', 'name' => 'Olive oil'] + $kg,
            ['id' => 402, 'code' => 'P-SAUCE', 'name' => 'Sauce'] + $kg,
            ['id' => 403, 'code' => 'P-BASE', 'name' => 'Pizza base'] + $kg,
            ['id' => 404, 'code' => 'P-YIELD', 'name' => 'Yield base', 'production' => -1] + $kg,
            $sale(211, 'M-PIZZA', 'Pizza', 60000),
            $sale(212, 'M-TOAST', 'Toast', 20000),
            $sale(213, 'M-SALAD', 'Salad', 30000),
            $sale(214, 'M-QTY', 'Zero quantity dish', 10000),
            $sale(215, 'M-YLD', 'Yield dish', 10000),
            $sale(216, 'M-GARLIC', 'Garlic bread', 15000),
        ] as $row) {
            $db->table('tbl_items')->insert($row + ['active' => 1, 'uom' => 'pcs', 'recipeUom' => 'pcs', 'inventoryToRecipeConversion' => 1, 'production' => 1]);
        }
        $line = fn (int $recipe, int $item, float $qty, int $idx = 0) => ['recipe_item_id' => $recipe, 'item_id' => $item, 'quantity' => $qty, 'idx' => $idx];
        $db->table('tbl_recipes')->insert([
            $line(402, 101, 100), $line(402, 401, 50, 1),
            $line(403, 103, 500), $line(403, 402, 200, 1),
            $line(404, 101, 1000),
            $line(211, 403, 300),
            $line(212, 402, 200),
            $line(213, 401, 100),
            $line(214, 101, 0), $line(214, 102, 100, 1),
            $line(215, 404, 100),
            $line(216, 101, 100),
        ]);
        $db->table('tbl_invoices')->insert(['id' => 3]);
        $db->table('tbl_sales')->insert(['id' => 3, 'invoice_id' => 3, 'date' => '2026-10-21 12:00:00', 'dateIndex' => 202610, 'voidCheck' => 0]);
        foreach ([[211, 50, 60000], [212, 10, 20000], [216, 20, 15000]] as [$item, $qty, $price]) {
            $db->table('tbl_sales_lines')->insert(['sales_id' => 3, 'item_id' => $item, 'quantity' => $qty, 'voidQuantity' => 0, 'unitPrice' => $price, 'unitCost' => 0, 'discountAmount' => 0]);
        }
    }

    private function report(array $query = [], ?ItemEngineeringReport $report = null): array
    {
        $report ??= app(ItemEngineeringReport::class);
        $result = $report->run(ItemEngineeringReport::filters(Request::create('/', 'GET', $query)));
        $result['byCode'] = $result['rows']->keyBy('code');

        return $result;
    }

    private function evaluate(array $row): array
    {
        return app(MenuCostEvaluator::class)->evaluate($row, 2);
    }

    private function staff(array $routes): StaffUser
    {
        $user = StaffUser::create(['name' => 'Staff ' . uniqid(), 'username' => 'u' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function sender(): StaffUser
    {
        return $this->staff(['reports.itemEngineering', 'reports.menuCostAlerts', 'reports.menuCostAlerts.create', 'reports.menuCostAlerts.send', 'reports.menuCostAlerts.manage']);
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    private function group(string $key, array $emails): MenuCostRecipientGroup
    {
        $g = MenuCostRecipientGroup::where('key', $key)->firstOrFail();
        $g->fill(['emails' => $emails])->save();

        return $g;
    }

    private function createAlert(StaffUser $user, array $ids, string $action, array $groups = [])
    {
        $preview = $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => $ids, 'query' => self::PERIOD])->assertOk();

        return $this->as($user)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => $action, 'groups' => $groups, 'confirm' => $action === 'send',
        ]);
    }

    /* ─────────────── completeness through every level ─────────────── */

    public function test_missing_cost_in_a_direct_recipe(): void
    {
        $salad = $this->report()['byCode']['M-SALAD'];

        $this->assertFalse($salad['verified']);
        $this->assertNull($salad['costPct']);
        $this->assertNull($salad['margin']);
        $this->assertSame(0.0, (float) $salad['cost'], 'never replaced by a guessed cost');
        $this->assertSame([['type' => 'no_cost', 'item_id' => 401, 'item_code' => 'R-OIL', 'item_name' => 'Olive oil', 'path' => []]], $salad['issues']);
        $this->assertContains('no_cost', $salad['lines'][0]['flags']);

        $e = $this->evaluate($salad);
        $this->assertSame('data_issue', $e['severity']);
        $this->assertContains('missing_cost', $e['reasons']);
        $this->assertNotContains('incomplete_sub_recipe', $e['reasons']);
    }

    public function test_missing_cost_inside_a_sub_recipe_makes_the_parent_incomplete(): void
    {
        $rows = $this->report()['byCode'];
        $toast = $rows['M-TOAST'];

        $this->assertFalse($toast['verified'], 'before the fix the partial 240 counted as a complete cost');
        $this->assertSame('partial', $toast['costStatus']);
        $this->assertEqualsWithDelta(240, $toast['cost'], 0.001, 'partial cost preserved: 0.2 kg × 1 200');
        $this->assertNull($toast['costPct']);
        $this->assertEqualsWithDelta(1.2, $toast['indicativeCostPct'], 0.0001, 'lower bound only');
        $this->assertContains('missing_cost', $toast['flags']);
        $this->assertSame(['Sauce (P-SAUCE)'], $toast['issues'][0]['path']);
        $this->assertSame('R-OIL', $toast['issues'][0]['item_code']);
        $this->assertContains('incomplete_sub', $toast['lines'][0]['flags']);
        $this->assertFalse($toast['lines'][0]['ok']);

        $e = $this->evaluate($toast);
        $this->assertSame('data_issue', $e['severity']);
        $this->assertContains('incomplete_sub_recipe', $e['reasons']);
        $this->assertSame('recipe_incomplete', $e['cost_source']);
    }

    public function test_missing_cost_across_multiple_recipe_levels(): void
    {
        $rows = $this->report(['type' => 'all'])['byCode'];
        $pizza = $rows['M-PIZZA'];

        $this->assertFalse($pizza['verified']);
        $this->assertEqualsWithDelta(0.3 * (5500 + 240), $pizza['cost'], 0.001, 'partial cost of every costed part');
        $this->assertSame(['Pizza base (P-BASE)', 'Sauce (P-SAUCE)'], $pizza['issues'][0]['path']);
        $this->assertSame('Olive oil', $pizza['issues'][0]['item_name']);
        $this->assertFalse($rows['P-BASE']['verified'], 'every affected parent is incomplete');
        $this->assertFalse($rows['P-SAUCE']['verified']);

        // A shared sub-recipe that is complete stays complete for its other parents.
        $this->assertTrue($rows['P-DOUGH']['verified']);
        $this->assertTrue($rows['M-BREAD']['verified']);
        $this->assertEqualsWithDelta(3.35, $rows['M-BREAD']['costPct'], 0.001, 'verified figures unchanged');
        $this->assertTrue($rows['M-GARLIC']['verified']);
    }

    public function test_shared_sub_recipes_are_costed_once_per_run(): void
    {
        $report = app(ItemEngineeringReport::class);
        $this->report(['type' => 'all'], $report);
        $memo = (fn () => $this->recipeMemo)->call($report);
        $evaluated = (fn () => $this->linesEvaluated)->call($report);
        $recipes = DB::connection('reports_mysql')->table('tbl_recipes')->select('recipe_item_id')->get()->countBy('recipe_item_id');

        // Dough is used by bread, pie and pizza base, sauce by toast and pizza base: each costed once.
        $this->assertSame($recipes->only(array_keys($memo))->sum(), $evaluated, 'each recipe line evaluated exactly once');
        $this->assertArrayHasKey(103, $memo);

        // A second run on the same object starts from scratch (no stale costs from the first).
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 401)->update(['averageCost' => 20000]);
        $rows = $this->report(['type' => 'all'], $report)['byCode'];
        $this->assertTrue($rows['M-PIZZA']['verified'], 'the oil now has a cost');
        $this->assertEqualsWithDelta(0.3 * (5500 + 0.2 * (1200 + 0.05 * 20000)), $rows['M-PIZZA']['cost'], 0.001);
    }

    public function test_circular_recipes_are_detected_wherever_the_calculation_starts(): void
    {
        $rows = $this->report(['type' => 'all'])['byCode'];
        foreach (['M-LOOP', 'P-LOOP'] as $code) {
            $this->assertContains('cycle', $rows[$code]['flags'], $code);
            $this->assertFalse($rows[$code]['verified'], $code);
            $this->assertSame('cycle', $rows[$code]['issues'][0]['type']);
        }
        $this->assertContains('recipe_loop', $this->evaluate($rows['M-LOOP'])['reasons']);

        // A loop below a sub-recipe makes every parent incomplete, and a dense loop finishes quickly
        // (the old walk re-entered loops from every path: a depth-4 synthetic run did not finish in 240 s).
        $db = DB::connection('reports_mysql');
        $ids = range(600, 629);
        foreach ($ids as $id) {
            $db->table('tbl_items')->insert(['id' => $id, 'code' => "C-$id", 'name' => "Ring $id", 'category_id' => 20, 'active' => 1, 'uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 1000, 'production' => 1]);
        }
        foreach ($ids as $n => $id) {
            foreach ([1, 2, 7] as $k => $step) {
                $db->table('tbl_recipes')->insert(['recipe_item_id' => $id, 'item_id' => $ids[($n + $step) % 30], 'quantity' => 10, 'idx' => $k]);
            }
            $db->table('tbl_recipes')->insert(['recipe_item_id' => $id, 'item_id' => 101, 'quantity' => 100, 'idx' => 9]);
        }
        $db->table('tbl_recipes')->insert(['recipe_item_id' => 216, 'item_id' => 600, 'quantity' => 10, 'idx' => 1]);

        $t = microtime(true);
        $garlic = $this->report()['byCode']['M-GARLIC'];
        $this->assertLessThan(5, microtime(true) - $t);
        $this->assertFalse($garlic['verified']);
        $this->assertContains('cycle', $garlic['flags']);
        $this->assertSame('Ring 600 (C-600)', $garlic['issues'][0]['path'][0]);
    }

    public function test_invalid_conversions_quantities_and_yields(): void
    {
        $rows = $this->report()['byCode'];

        $this->assertSame('no_conversion', $rows['M-PIE']['issues'][0]['type']);
        $this->assertSame('R-SALT', $rows['M-PIE']['issues'][0]['item_code']);
        $this->assertContains('missing_cost', $this->evaluate($rows['M-PIE'])['reasons']);

        $qty = $rows['M-QTY'];
        $this->assertFalse($qty['verified']);
        $this->assertEqualsWithDelta(5000, $qty['cost'], 0.001, 'only the valid butter line is costed');
        $this->assertSame('invalid_qty', $qty['issues'][0]['type']);
        $this->assertContains('invalid_quantity', $this->evaluate($qty)['reasons']);

        $yield = $rows['M-YLD'];
        $this->assertFalse($yield['verified']);
        $this->assertSame(['type' => 'invalid_yield', 'item_id' => 404, 'item_code' => 'P-YIELD', 'item_name' => 'Yield base', 'path' => ['Yield base (P-YIELD)']], $yield['issues'][0]);
        $this->assertContains('invalid_yield', $this->evaluate($yield)['reasons']);
    }

    public function test_depth_and_size_limits_report_incomplete_instead_of_guessing(): void
    {
        config(['menu_cost.recipe_max_depth' => 2]);
        $rows = $this->report()['byCode'];
        $this->assertSame('depth_limit', $rows['M-PIZZA']['issues'][0]['type'], 'pizza → base → sauce is deeper than 2');
        $this->assertContains('complexity_limit', $this->evaluate($rows['M-PIZZA'])['reasons']);
        $this->assertTrue($rows['M-BREAD']['verified'], 'bread → dough is within the limit');

        config(['menu_cost.recipe_max_depth' => 12, 'menu_cost.recipe_max_lines' => 3]);
        $rows = $this->report()['byCode'];
        $limited = $rows->filter(fn ($r) => in_array('complexity_limit', $r['issueTypes'], true));
        $this->assertNotEmpty($limited);
        $this->assertTrue($limited->every(fn ($r) => !$r['verified'] && $r['costPct'] === null));
    }

    /* ─────────────── financial results use verified costs only ─────────────── */

    public function test_incomplete_items_do_not_distort_profitability_classification(): void
    {
        $r = $this->report(self::PERIOD + ['category' => '12']);
        $rows = $r['byCode'];

        // Popularity: every item on the menu (6 items, 80 sold). Profitability: verified items only.
        $this->assertEqualsWithDelta(50 / 80, $rows['M-PIZZA']['mix'], 0.0001);
        $this->assertNull($rows['M-PIZZA']['class']);
        $this->assertNull($rows['M-PIZZA']['cmUnit']);
        $this->assertNull($rows['M-TOAST']['class']);
        // With the partial pizza and toast costs counted, the average contribution would be 42 343
        // and garlic (13 800) a plowhorse; against verified items only it is a star.
        $this->assertSame('star', $rows['M-GARLIC']['class']);
        $this->assertEqualsWithDelta(15000 - 1200, $rows['M-GARLIC']['cmUnit'], 0.001);
        $this->assertSame(1, $r['summary']['classes']['star']);
        $this->assertSame(5, $r['summary']['unverified']);
        $this->assertEqualsWithDelta(1200 / 15000 * 100, $r['summary']['avgCostPct'], 0.0001, 'average of verified items only');
        $this->assertEqualsWithDelta(20 * 1200 / (20 * 15000) * 100, $r['summary']['weightedCostPct'], 0.0001);
    }

    public function test_incomplete_items_never_get_a_financial_severity_or_change(): void
    {
        // Partial cost 240 above a price of 200: still a data issue, never "critical".
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 212)->update(['price2' => 200]);
        $rows = $this->report()['byCode'];
        $toast = $rows['M-TOAST'];
        $e = $this->evaluate($toast);

        $this->assertSame('data_issue', $e['severity']);
        $this->assertFalse($e['complete']);
        $this->assertEmpty(array_intersect($e['reasons'], ['cost_above_price', 'negative_margin', 'high_cost', 'above_target']));
        $this->assertNotContains('over_price', $toast['flags']);

        // Stored without cost % or margin, and never used as a comparison base.
        $f = ItemEngineeringReport::filters(Request::create('/', 'GET'));
        $snapshots = app(MenuCostSnapshots::class);
        $snapshots->record([$toast], [212 => $e], 2, 'average', now());
        $snap = MenuCostSnapshot::where('item_id', 212)->firstOrFail();
        $this->assertFalse((bool) $snap->complete);
        $this->assertNull($snap->cost_pct);
        $this->assertNull($snap->margin);
        $this->assertSame([], $snapshots->previousVerified([212], 2, 'average', now()->addDay()));

        $payload = app(MenuCostAlertService::class)->payload(collect([$toast]), [212 => $e], $f, null, now());
        $this->assertNull($payload['items'][0]['cost_pct']);
        $this->assertNull($payload['items'][0]['margin']);
        $this->assertEqualsWithDelta(240, $payload['items'][0]['cost'], 0.001, 'partial cost kept, marked incomplete');
        $this->assertSame(0, $payload['summary']['negative']);
    }

    /* ─────────────── data-quality alerts and their evidence ─────────────── */

    public function test_data_quality_alert_carries_immutable_evidence(): void
    {
        $user = $this->sender();
        $ref = $this->createAlert($user, [211], 'draft')->assertOk()->json('reference');
        $alert = MenuCostAlert::where('reference', $ref)->firstOrFail();
        $item = $alert->items()->firstOrFail();

        $this->assertSame('data_issue', $item->severity);
        $this->assertFalse($item->complete);
        $this->assertNull($item->cost_pct);
        $this->assertSame('price2', $item->price_source);
        $issue = $item->ingredients[0]['issues'][0];
        $this->assertSame(['Pizza base (P-BASE)', 'Sauce (P-SAUCE)'], $issue['path']);
        $this->assertSame('Olive oil', $issue['item_name']);
        $this->assertSame('Purchasing / Inventory (Store)', $issue['department']);
        $this->assertContains('incomplete_sub_recipe', $item->reasons);

        $html = $this->as($user)->get(route('reports.menuCostAlerts.email', $alert))->assertOk()->getContent();
        foreach (['Pizza', 'M-PIZZA', 'Full cost cannot be verified', 'is a lower bound', 'Pizza › Pizza base (P-BASE) › Sauce (P-SAUCE): Olive oil (R-OIL)',
                  'Ingredient has no cost', 'suggested: Purchasing / Inventory (Store)', 'Price 2', 'not the actual historical cost'] as $needle) {
            $this->assertStringContainsString(e($needle), $html, $needle);
        }
        $this->as($user)->get(route('reports.menuCostAlerts.show', $alert))->assertOk()
            ->assertSee('Full cost cannot be verified')->assertSee('Sauce (P-SAUCE): Olive oil (R-OIL)', false);

        // Later Quinos changes do not touch the stored evidence, and the snapshot cannot be edited.
        DB::connection('reports_mysql')->table('tbl_items')->where('id', 401)->update(['averageCost' => 20000]);
        $this->assertSame($issue, MenuCostAlertItem::findOrFail($item->id)->ingredients[0]['issues'][0]);
        $this->expectException(LogicException::class);
        $item->forceFill(['severity' => 'ok'])->save();
    }

    /* ─────────────── recipients ─────────────── */

    public function test_an_address_in_several_chosen_groups_receives_one_email(): void
    {
        app(MenuCostSettings::class)->save(['email_enabled' => true]);
        $user = $this->sender();
        $finance = $this->group('finance', ['acc@example.test', 'fin@example.test']);
        $store = $this->group('store', ['FIN@example.test', 'store@example.test']);
        $all = MenuCostRecipientGroup::create(['key' => 'custom-all', 'name' => 'All Cost Control Team', 'custom' => true, 'active' => true,
            'emails' => ['acc@example.test', 'fin@example.test', 'store@example.test']]);

        $preview = $this->as($user)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [216], 'query' => self::PERIOD])->assertOk();
        $listed = collect($preview->json('groups'))->whereIn('id', [$finance->id, $store->id, $all->id])->flatMap(fn ($g) => $g['emails'])->unique()->sort()->values()->all();
        $this->assertSame(['acc@example.test', 'fin@example.test', 'store@example.test'], $listed, 'addresses are normalised, so the dialog can list each once');

        $this->as($user)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => 'send', 'groups' => [$finance->id, $store->id, $all->id], 'confirm' => true,
        ])->assertOk();

        $this->assertSame(3, MenuCostAlertDelivery::count());
        Mail::assertSent(MenuCostAlertMail::class, 3);
        Mail::assertSent(MenuCostAlertMail::class, fn ($m) => $m->hasTo('fin@example.test'));
        $this->assertSame(1, MenuCostAlertDelivery::where('recipient', 'fin@example.test')->count());
    }

    public function test_recipient_addresses_need_their_permissions(): void
    {
        $g = $this->group('finance', ['fin@example.test']);

        // May create alerts but not send them: the preview never reveals addresses.
        $creator = $this->staff(['reports.itemEngineering', 'reports.menuCostAlerts', 'reports.menuCostAlerts.create']);
        $preview = $this->as($creator)->postJson(route('reports.menuCostAlerts.preview'), ['ids' => [216], 'query' => self::PERIOD])->assertOk();
        $this->assertFalse($preview->json('canSend'));
        $this->assertArrayNotHasKey('emails', $preview->json('groups')[0]);
        $this->as($creator)->postJson(route('reports.menuCostAlerts.store'), [
            'token' => $preview->json('token'), 'action' => 'send', 'groups' => [$g->id], 'confirm' => true,
        ])->assertForbidden();

        // Only the recipients permission may read or change addresses.
        $sender = $this->sender();
        $this->as($sender)->get(route('settings.menuCostAlert.recipients'))->assertForbidden();
        $this->as($sender)->put(route('settings.menuCostAlert.recipients.update', $g), ['name' => 'x', 'emails' => 'evil@example.test', 'active' => 1])->assertForbidden();
        $this->assertSame(['fin@example.test'], $g->fresh()->addresses());

        $admin = $this->staff(['settings.menuCostAlert', 'settings.menuCostAlert.recipients']);
        $this->as($admin)->get(route('settings.menuCostAlert.recipients'))->assertOk();
        $this->as($admin)->put(route('settings.menuCostAlert.recipients.update', $g), ['name' => 'x', 'emails' => 'not-an-address', 'active' => 1])
            ->assertSessionHasErrors('emails');
        $this->as($admin)->put(route('settings.menuCostAlert.recipients.update', $g), ['name' => 'x', 'emails' => " Acc@Example.test, acc@example.test;\nfin@example.test", 'active' => 1])
            ->assertRedirect();
        $this->assertSame(['acc@example.test', 'fin@example.test'], $g->fresh()->addresses(), 'trimmed, lower-cased, each once');
        $this->assertSame('Finance / Accounting', $g->fresh()->name, 'standard groups keep their names');
        Mail::assertNothingSent();
    }

    public function test_no_recipient_address_is_hard_coded(): void
    {
        $this->assertSame([], MenuCostRecipientGroup::all()->flatMap(fn ($g) => $g->addresses())->all(), 'migrations seed groups without addresses');
        // Every file of the menu cost feature (logic, settings, migrations, views, tests).
        $files = array_merge(
            glob(base_path('app/Services/MenuCost/*.php')), glob(base_path('app/Models/MenuCost*.php')),
            glob(base_path('app/Http/Controllers/*MenuCost*.php')), glob(base_path('app/Http/Controllers/Reports/MenuCost*.php')),
            glob(base_path('app/Mail/MenuCost*.php')), glob(base_path('app/Console/Commands/MenuCost*.php')), glob(base_path('app/Jobs/*.php')),
            [base_path('config/menu_cost.php'), base_path('app/Services/Reports/ItemEngineeringReport.php')],
            glob(base_path('database/migrations/2026_12_09_*.php')), glob(base_path('resources/views/emails/menu-cost-*.php')),
            glob(base_path('resources/views/settings/menu-cost-alert/*.php')), glob(base_path('resources/views/reports/menu-cost-alerts/*.php')),
            glob(base_path('resources/views/reports/item-engineering/*.php')), glob(base_path('tests/Feature/MenuCost*.php')),
        );
        $this->assertGreaterThan(30, count($files));
        $found = array_values(array_filter($files, fn ($f) => preg_match('/[a-z0-9._%+-]+@(pimsgundaling\.com|gmail\.com)/i', (string) file_get_contents($f))));
        $this->assertSame([], $found, 'recipient addresses belong in Settings → Menu Cost Alerts → Recipients only');
    }

    /* ─────────────── memory and queries ─────────────── */

    public function test_memory_and_query_count_stay_bounded_on_deep_shared_recipes(): void
    {
        // 6 levels × 20 sub-recipes, each using 3 sub-recipes of the level below; 300 menu items
        // using 3 top-level ones. Copying sub-recipe trees into every line made this explode.
        $db = DB::connection('reports_mysql');
        $items = [];
        $lines = [];
        $levels = [];
        $id = 1000;
        for ($l = 0; $l < 6; $l++) {
            for ($k = 0; $k < 20; $k++) {
                $levels[$l][] = ++$id;
                $items[] = ['id' => $id, 'code' => "S$id", 'name' => "Sub $id", 'category_id' => 20, 'sales' => 0, 'active' => 1, 'price2' => 0, 'uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 1000, 'production' => 2];
                $lines[] = ['recipe_item_id' => $id, 'item_id' => 101, 'quantity' => 100, 'idx' => 0];
                $lines[] = ['recipe_item_id' => $id, 'item_id' => 102, 'quantity' => 50, 'idx' => 1];
                if ($l > 0) {
                    foreach ([0, 7, 13] as $n => $off) {
                        $lines[] = ['recipe_item_id' => $id, 'item_id' => $levels[$l - 1][($k + $off) % 20], 'quantity' => 100, 'idx' => 2 + $n];
                    }
                }
            }
        }
        for ($s = 1; $s <= 300; $s++) {
            $sid = 5000 + $s;
            $items[] = ['id' => $sid, 'code' => "MM$s", 'name' => "Menu $s", 'category_id' => 12, 'sales' => 1, 'active' => 1, 'price2' => 50000, 'uom' => 'pcs', 'recipeUom' => 'pcs', 'inventoryToRecipeConversion' => 1, 'production' => 1];
            foreach ([0, 5, 11] as $n => $off) {
                $lines[] = ['recipe_item_id' => $sid, 'item_id' => $levels[5][($s + $off) % 20], 'quantity' => 100, 'idx' => $n];
            }
        }
        foreach (array_chunk($items, 100) as $c) {
            $db->table('tbl_items')->insert($c);
        }
        foreach (array_chunk($lines, 200) as $c) {
            $db->table('tbl_recipes')->insert($c);
        }

        $queries = 0;
        DB::listen(function ($e) use (&$queries) {
            if ($e->connectionName === 'reports_mysql') {
                $queries++;
            }
        });
        $report = app(ItemEngineeringReport::class);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $rows = $this->report(self::PERIOD, $report)['byCode'];
        $peak = memory_get_peak_usage() - $before;

        $this->assertLessThan(48 * 1048576, $peak, sprintf('peak +%.1f MB', $peak / 1048576));
        $this->assertLessThanOrEqual(5, $queries, 'items, recipes, pages, sales and modifier sales: one query each, whatever the menu size');
        $this->assertSame(306, $rows->filter(fn ($r) => $r['category_id'] == 12)->count());
        $this->assertTrue($rows['MM1']['verified']);
        $evaluated = (fn () => $this->linesEvaluated)->call($report);
        $this->assertLessThanOrEqual(DB::connection('reports_mysql')->table('tbl_recipes')->count(), $evaluated, 'no recipe line costed twice');

        // Accuracy: the memoised result equals a plain recursive calculation of the same tree.
        $flat = $db->table('tbl_recipes')->get()->groupBy('recipe_item_id');
        $cost = function (int $item) use (&$cost, $flat): float {
            $unit = ['101' => 12000.0, '102' => 50000.0][(string) $item] ?? null;
            if ($unit !== null) {
                return $unit;
            }
            $total = 0.0;
            foreach ($flat[$item] as $l) {
                $total += $l->quantity / 1000 * $cost((int) $l->item_id);
            }

            return $total / 2; // yield 2 kg
        };
        $expected = 0.0;
        foreach ($flat[5001] as $l) {
            $expected += $l->quantity / 1000 * $cost((int) $l->item_id);
        }
        $this->assertEqualsWithDelta($expected, $rows['MM1']['cost'], 0.0001);
    }
}
