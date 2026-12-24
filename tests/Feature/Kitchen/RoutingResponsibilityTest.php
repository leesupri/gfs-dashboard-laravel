<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\RoutingRule;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Services\Kitchen\Expo\Coordination;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use App\Services\Kitchen\Routing\RoutingRuleService;
use App\Services\Kitchen\Routing\RoutingRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.2F Parts A-D (phase6c2f-implementation.md): configurable station responsibility.
 *
 *  - one printer at several stations, several printers at one station, one item at several stations;
 *  - preparation required and information only (printer role or rule), excluded, unresolved;
 *  - every rule at the winning priority applies; add keeps the printer mapping, station replaces it; an exclusion
 *    together with a station rule is a conflict (unresolved, never guessed, apply refused);
 *  - order-type rules only where the order type is recorded;
 *  - one work item per line and station whatever the number of routes (preparation wins), no double counting;
 *  - information only never blocks Expo and records nothing staff confirm.
 * Station names and Quinos ids are test data: nothing in the code knows them.
 */
class RoutingResponsibilityTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private StaffUser $manager;
    private Station $hot;
    private Station $bar;
    private Station $cake;
    private Station $pastry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        config(['kitchen.monitor.operating_mode' => 3]);   // full workflow, so preparation and information differ visibly
        $this->quinos()->table('tbl_categories')->insert(['id' => 20, 'code' => 'FOOD', 'name' => 'Food']);
        $this->quinos()->table('tbl_items')->where('id', 101)->update(['category_id' => 20]);
        $this->printer(4, 'GELATO');                 // a Kitchen Display printer with no portal station
        $this->item(105, 'Gelato Cup', [4]);
        $this->collect();
        $this->manager = $this->kitchenStaff(['kitchen.stations.view', 'kitchen.stations.manage'], 'Maya');
        $this->hot = $this->station('HOT', 'Main Kitchen', [1 => 'prepare']);
        $this->bar = $this->station('BAR', 'Beverage Bar', [2 => 'prepare']);
        $this->cake = $this->station('CAKE', 'Cake & Dessert', []);
        $this->pastry = $this->station('PAS', 'Pastry', []);
        $this->collect();
    }

    private function station(string $code, string $name, array $printers): Station
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $s = Station::query()->create(['code' => $code, 'name' => $name, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => $this->manager->id, 'published_at' => $now]);
        foreach ($printers as $pid => $role) {
            $this->map($s, $pid, $role);
        }

        return $s;
    }

    private function map(Station $s, int $printer, string $role): void
    {
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'P' . $printer, 'role' => $role,
            'state' => 'applied', 'valid_from' => Carbon::now()->format('Y-m-d H:i:s'), 'created_by' => $this->manager->id]);
    }

    private function service(): RoutingRuleService
    {
        return app(RoutingRuleService::class);
    }

    private function rule(array $data): RoutingRule
    {
        return $this->service()->draft($data + ['reason' => 'Dessert set-up'], $this->manager);
    }

    private function applyDraft(?string $from = null): array
    {
        return $this->service()->apply($this->service()->preview()['hash'], $this->manager, 'Five-station set-up', $from);
    }

    private function send(int $bill, int $order, int $line, int $item, string $desc, string $station = 'KITCHEN', array $orderExtra = []): void
    {
        $this->bill($bill);
        $this->salesLine($line, $bill, $item, $desc);
        $this->kitchenOrder($order, $bill, $station, $orderExtra);
        $this->kitchenLine($line, $order, $desc, 1, $station);
    }

    /** @return array<string, string> station code => responsibility (preparation | information | unassigned | excluded) */
    private function placed(int $kitchenLine): array
    {
        $line = SourceLine::query()->where('quinos_kitchen_order_line_id', $kitchenLine)->sole();
        $out = [];
        foreach (WorkItem::query()->where('source_line_id', $line->id)->orderBy('station_key')->get() as $w) {
            $key = $w->station_key > 0 ? Station::query()->find($w->station_id)->code : '-';
            $out[$key] = match (true) {
                $w->assignment === 'ignored' => 'excluded',
                $w->station_key === WorkItem::UNASSIGNED => 'unassigned' . ($w->routing_status === 'rule_conflict' ? ' (conflict)' : ''),
                $w->informationOnly() => 'information',
                default => 'preparation',
            };
        }

        return $out;
    }

    // ── Part A: printers, stations, items many-to-many ───────────────────────────────

    public function test_one_printer_can_serve_several_stations_with_different_responsibilities(): void
    {
        $this->map($this->cake, 1, 'information');   // the dessert counter sees every KITCHEN record, prepares none
        $this->collect();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'CAKE' => 'information'], $this->placed(401));
        $info = WorkItem::query()->where('station_key', $this->cake->id)->sole();
        $this->assertSame([WorkItem::MODE_OBSERVATION, WorkItemBuilder::INFORMATION_BASIS, WorkItem::ROLE_OBSERVER, WorkItemBuilder::INFORMATION_BASIS],
            [$info->workflow_mode, $info->workflow_mode_basis, $info->coord_role, $info->coordination_basis]);
        $prep = WorkItem::query()->where('station_key', $this->hot->id)->sole();
        $this->assertSame([WorkItem::MODE_PREPARATION, WorkItem::ROLE_REQUIREMENT], [$prep->workflow_mode, $prep->coord_role]);
    }

    public function test_several_printers_at_one_station_make_one_work_item(): void
    {
        $this->map($this->hot, 2, 'prepare');   // the main kitchen also prepares BAR records
        $this->collect();
        $this->tick(30);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 103, 'Mixed Platter');
        $this->kitchenOrder(301, 5001, 'KITCHENBAR');
        $this->kitchenLine(401, 301, 'Mixed Platter', 1, 'KITCHENBAR');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'BAR' => 'preparation'], $this->placed(401));
        $w = WorkItem::query()->where('station_key', $this->hot->id)->sole();
        $this->assertEqualsCanonicalizing([1, 2], array_map('intval', $w->printer_ids));
    }

    public function test_preparation_wins_when_a_station_gets_a_line_by_two_routes(): void
    {
        $this->map($this->hot, 2, 'information');
        $this->collect();
        $this->tick(30);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 103, 'Mixed Platter');
        $this->kitchenOrder(301, 5001, 'KITCHENBAR');
        $this->kitchenLine(401, 301, 'Mixed Platter', 1, 'KITCHENBAR');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'BAR' => 'preparation'], $this->placed(401), 'prepare (printer 1) and information (printer 2) at HOT: one item, preparation');
    }

    // ── Part B: rules add, replace, exclude; priority and conflicts ──────────────────

    /** Phase 6C.2G: the columns of 2027_01_02_000001 hold every value the code can store (SQLite does not enforce lengths). */
    public function test_every_stored_responsibility_and_order_type_fits_its_column_and_null_keeps_its_meaning(): void
    {
        foreach (array_keys(RoutingRule::RESPONSIBILITIES) as $code) {
            $this->assertLessThanOrEqual(12, strlen($code), "responsibility code {$code} must fit varchar(12)");
        }
        foreach ([WorkItemBuilder::RESP_PREPARATION, WorkItemBuilder::RESP_INFORMATION] as $code) {
            $this->assertArrayHasKey($code, RoutingRule::RESPONSIBILITIES);
        }
        $prep = $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id, 'responsibility' => 'preparation']);
        $info = $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->pastry->id, 'responsibility' => 'information',
            'order_type' => str_repeat('T', 60)]);
        $stored = fn (RoutingRule $r) => \Illuminate\Support\Facades\DB::connection('mysql')->table('kitchen_routing_rules')->where('id', $r->id)->first(['responsibility', 'order_type']);
        $this->assertNull($stored($prep)->responsibility, 'preparation is stored as NULL: the meaning of every rule written before the migration');
        $this->assertNull($stored($prep)->order_type, 'NULL order type: any order type');
        $this->assertSame('information', $stored($info)->responsibility);
        $this->assertSame(40, mb_strlen((string) $stored($info)->order_type), 'order type is cut to varchar(40)');
        $this->assertSame(WorkItemBuilder::RESP_PREPARATION, $prep->fresh()->givenResponsibility() ?? WorkItemBuilder::RESP_PREPARATION);
    }

    public function test_add_rules_keep_the_printer_station_and_give_more_stations_at_the_same_priority(): void
    {
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]);
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->pastry->id, 'responsibility' => 'information']);
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'CAKE' => 'preparation', 'PAS' => 'information'], $this->placed(401));
        $this->assertStringContainsString('Routing rule #', (string) WorkItem::query()->where('station_key', $this->cake->id)->value('routing_note'));
    }

    public function test_a_station_rule_replaces_the_mapping_and_an_add_rule_at_the_same_priority_joins_it(): void
    {
        $this->rule(['scope' => 'item', 'item' => 101, 'printer' => 1, 'action' => 'station', 'station' => $this->cake->id]);
        $this->rule(['scope' => 'item', 'item' => 101, 'printer' => 1, 'action' => 'add', 'station' => $this->pastry->id, 'responsibility' => 'information']);
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $this->assertSame(['CAKE' => 'preparation', 'PAS' => 'information'], $this->placed(401), 'HOT replaced; the add rule still applies');
    }

    public function test_an_item_rule_wins_over_a_category_rule_and_the_category_rule_is_not_added(): void
    {
        $this->rule(['scope' => 'category', 'category' => 20, 'action' => 'add', 'station' => $this->pastry->id]);
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]);
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'CAKE' => 'preparation'], $this->placed(401));
    }

    public function test_an_exclusion_with_a_station_rule_at_the_same_priority_is_unresolved_and_cannot_be_applied(): void
    {
        $ex = $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'exclude']);
        $this->expectValidation(fn () => $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]),
            'cannot be combined', 'the draft refuses a contradicting rule for the same subject');

        // Written through two paths that never met (e.g. an applied exclusion and a later station rule by id): the builder
        // still refuses to guess, and the preview names the conflict.
        $ex->forceFill(['state' => 'applied', 'valid_from' => Carbon::now()->format('Y-m-d H:i:s')])->save();
        RoutingRule::query()->create(['scope' => 'item', 'quinos_item_id' => 101, 'action' => 'add', 'station_id' => $this->cake->id, 'state' => 'draft',
            'reason' => 'second path', 'created_by' => $this->manager->id, 'version' => 1]);
        $p = $this->service()->preview();
        $this->assertNotEmpty($p['conflicts']);
        $this->expectValidation(fn () => $this->service()->apply($p['hash'], $this->manager, 'try'), 'conflicting rules');

        RoutingRule::query()->where('state', 'draft')->update(['state' => 'applied', 'valid_from' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();
        $this->assertSame(['-' => 'unassigned (conflict)'], $this->placed(401), 'never guessed, never ready');
        $this->assertStringContainsString('conflict', (string) WorkItem::query()->where('station_key', 0)->value('routing_note'));
    }

    public function test_an_order_type_rule_applies_only_where_the_order_type_is_recorded(): void
    {
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->pastry->id, 'order_type' => ' take away ']);
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng', 'KITCHEN', ['type' => 'TAKE AWAY']);
        $this->send(5002, 302, 402, 101, 'Nasi Goreng', 'KITCHEN', ['type' => 'DINE IN']);
        $this->send(5003, 303, 403, 101, 'Nasi Goreng', 'KITCHEN', ['type' => null]);
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'PAS' => 'preparation'], $this->placed(401));
        $this->assertSame(['HOT' => 'preparation'], $this->placed(402));
        $this->assertSame(['HOT' => 'preparation'], $this->placed(403), 'no order type recorded: the order-type rule never matches');
    }

    public function test_rules_only_apply_to_printers_the_line_was_actually_sent_to(): void
    {
        // A rule for printer 2 (BAR) does not make a KITCHEN-only record a BAR item.
        $this->rule(['scope' => 'item', 'item' => 101, 'printer' => 2, 'action' => 'add', 'station' => $this->cake->id]);
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation'], $this->placed(401));
    }

    // ── Part C/D: information only in Expo, counts, actions ──────────────────────────

    public function test_information_only_never_blocks_expo_and_counts_once(): void
    {
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id, 'responsibility' => 'information']);
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $order = (int) SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->value('source_order_id');
        $group = app(Coordination::class)->groups([$order], Carbon::now()->format('Y-m-d H:i:s'))[0];
        $this->assertCount(1, $group['items'], 'one logical customer item');
        $this->assertSame(1, $group['counts']['items']);
        $reqs = collect($group['items'][0]['requirements']);
        $info = $reqs->firstWhere('station_key', $this->cake->id);
        $this->assertSame(['excluded', 'information'], [$info['state'], $info['exclusion']]);
        $this->assertSame('waiting', $reqs->firstWhere('station_key', $this->hot->id)['state'], 'Expo waits for the preparing station only');
        $counted = WorkItem::query()->where('source_line_id', $info['source_line_id'])->where('station_key', '>', 0)->where('coord_role', '!=', 'observer')->count();
        $this->assertSame(1, $counted, 'one customer item, one prepared requirement');
        $this->assertSame(2, WorkItem::query()->where('source_line_id', $info['source_line_id'])->count(), 'two station responsibilities');
    }

    // ── Part F: preview, apply, effective dates ──────────────────────────────────────

    public function test_the_preview_shows_new_responsibilities_and_the_expo_impact(): void
    {
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]);
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->pastry->id, 'responsibility' => 'information']);
        $p = $this->service()->preview();

        $this->assertSame(1, $p['impact']['lines']);
        $this->assertSame(1, $p['impact']['expo_changed'], 'Expo would also wait for Cake & Dessert');
        $this->assertSame(['Cake & Dessert · preparation' => 1, 'Pastry · information' => 1], $p['impact']['responsibilities_added']);
        $this->assertSame([], $p['conflicts']);
        $this->assertSame('Main Kitchen → Cake & Dessert + Main Kitchen + Pastry (information)', $p['moves'][0]['from'] . ' → ' . $p['moves'][0]['to']);
        $this->assertSame(['HOT' => 'preparation'], $this->placed(401), 'the preview writes nothing and existing work keeps its station');
    }

    public function test_apply_is_prospective_records_its_reason_and_never_remaps_earlier_lines(): void
    {
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]);
        $this->expectValidation(fn () => $this->applyDraft(Carbon::now()->subHour()->format('Y-m-d H:i:s')), 'prospectively');

        $from = Carbon::now()->addMinutes(10)->format('Y-m-d H:i:s');
        $this->applyDraft($from);
        $this->assertSame($from, RoutingRule::query()->sole()->valid_from->format('Y-m-d H:i:s'));
        $this->tick(60);
        $this->send(5002, 302, 402, 101, 'Nasi Goreng');   // before the effective time
        $this->collect();
        $this->tick(900);
        $this->send(5003, 303, 403, 101, 'Nasi Goreng');   // after it
        $this->collect();

        $this->assertSame(['HOT' => 'preparation'], $this->placed(401));
        $this->assertSame(['HOT' => 'preparation'], $this->placed(402));
        $this->assertSame(['HOT' => 'preparation', 'CAKE' => 'preparation'], $this->placed(403));
        $event = DB::connection('mysql')->table('kitchen_routing_rule_events')->where('event', 'applied')->sole();
        $this->assertStringContainsString('Five-station set-up', $event->summary);
        $this->assertSame($from, json_decode($event->details, true)['valid_from']);
    }

    public function test_the_rule_matrix_is_deterministic_whatever_order_the_rules_were_written(): void
    {
        $a = $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->pastry->id]);
        $b = $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]);
        $rules = RoutingRules::load('proposed');
        $this->assertSame([$a->id, $b->id], array_map(fn ($r) => $r->id, $rules->matchAll(101, null, 1, null)));
        $this->assertSame($a->id, $rules->match(101, null, 1, null)?->id, 'match() keeps its meaning: the first rule at the best rank');
    }

    // ── Part E: routing matrix ───────────────────────────────────────────────────────

    public function test_the_routing_matrix_shows_items_against_stations_with_the_builders_decision(): void
    {
        $this->map($this->cake, 1, 'information');
        $this->rule(['scope' => 'item', 'item' => 102, 'action' => 'add', 'station' => $this->pastry->id]);
        $this->applyDraft();
        $m = app(\App\Services\Kitchen\Routing\RoutingMatrix::class)->build([]);
        $rows = collect($m['rows'])->keyBy('item_id');

        $this->assertSame([$this->hot->id => 'preparation', $this->cake->id => 'information'], array_map(fn ($c) => $c['resp'], $rows[101]['cells']));
        $this->assertSame([$this->bar->id => 'preparation', $this->pastry->id => 'preparation'], array_map(fn ($c) => $c['resp'], $rows[102]['cells']));
        $this->assertContains('multi_printer', $rows[103]['flags'], 'Mixed Platter routes to two Kitchen Display printers');
        $this->assertContains('information', $rows[101]['flags']);
        $this->assertSame(['unassigned'], $rows[105]['flags'], 'an item whose Kitchen Display printer has no station is flagged');
        $this->assertSame([], $rows[105]['cells']);

        // The matrix and the builder agree: a record of item 102 lands exactly where the matrix says.
        $this->tick(30);
        $this->send(5002, 302, 402, 102, 'Es Teh', 'BAR');
        $this->collect();
        $this->assertSame(['BAR' => 'preparation', 'PAS' => 'preparation'], $this->placed(402));

        $only = app(\App\Services\Kitchen\Routing\RoutingMatrix::class)->build(['flag' => 'information']);
        $this->assertSame([103, 101], array_column($only['rows'], 'item_id'), 'every item printing on printer 1 (Mixed Platter, Nasi Goreng; by name)');
        $byStation = app(\App\Services\Kitchen\Routing\RoutingMatrix::class)->build(['station' => $this->pastry->id]);
        $this->assertSame([102], array_column($byStation['rows'], 'item_id'));
    }

    public function test_the_matrix_shows_follow_parent_and_instruction_modifiers_as_placed_with_their_parent_not_unassigned(): void
    {
        // Phase 6C.2G: Gelato flavours and T.Skip on a printer with no station are placed by rule with their portion.
        $this->item(106, 'G.Vanilla', [4], true);
        $this->item(107, 'T.Skip', [4], true);
        $this->item(108, 'S.Caramel', [4], true);   // a modifier with no rule yet: still unassigned (pending review)
        foreach (range(1, 5) as $i) {
            $this->collect(90);   // a configuration read observes the new items
        }
        $this->rule(['scope' => 'item', 'item' => 106, 'printer' => 4, 'action' => 'follow_parent']);
        $this->rule(['scope' => 'item', 'item' => 107, 'printer' => 4, 'action' => 'instruction']);
        $this->rule(['scope' => 'item', 'item' => 105, 'printer' => 4, 'action' => 'follow_parent']);   // not a modifier: no parent to follow
        $this->applyDraft();
        $rows = collect(app(\App\Services\Kitchen\Routing\RoutingMatrix::class)->build(['modifiers' => true])['rows'])->keyBy('item_id');

        $this->assertSame(['with_parent'], $rows[106]['flags']);
        $this->assertSame(['with_parent'], $rows[107]['flags']);
        $this->assertStringContainsString('placed with its parent line', implode(' ', $rows[107]['notes']));
        $this->assertSame(['unassigned'], $rows[108]['flags'], 'a modifier with no rule stays unassigned for review');
        $this->assertSame(['unassigned'], $rows[105]['flags'], 'a non-modifier has no parent line, so the printer mapping decides');
        $only = app(\App\Services\Kitchen\Routing\RoutingMatrix::class)->build(['modifiers' => true, 'flag' => 'unassigned']);
        $this->assertSame([105, 108], array_column($only['rows'], 'item_id'));
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-matrix', ['modifiers' => 1, 'flag' => 'with_parent']))->assertOk()
            ->assertSee('Placed with parent line')->assertSee('G.Vanilla')->assertDontSee('S.Caramel');
    }

    public function test_the_matrix_page_filters_drafts_in_bulk_and_reads_the_application_database_only(): void
    {
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();
        $connections = [];
        DB::listen(function ($q) use (&$connections) { $connections[$q->connectionName] = true; });
        $viewer = $this->kitchenStaff(['kitchen.stations.view'], 'Viewer');
        $this->actingAsStaff($viewer)->get(route('kitchen.routing-matrix'))->assertOk()->assertSee('Routing matrix')->assertSee('Main Kitchen')
            ->assertDontSee('Draft a rule for the selected items');
        $this->actingAsStaff($viewer)->post(route('kitchen.routing-matrix.draft'), ['items' => [101], 'action' => 'add', 'station' => $this->cake->id, 'reason' => 'Dessert set-up'])
            ->assertForbidden();
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-matrix', ['q' => 'Nasi', 'mode' => 'proposed']))->assertOk()
            ->assertSee('Nasi Goreng')->assertDontSee('Es Teh')->assertSee('Draft a rule for the selected items');

        $this->actingAsStaff($this->manager)->post(route('kitchen.routing-matrix.draft'), ['items' => [101, 103], 'action' => 'add', 'station' => $this->cake->id,
            'responsibility' => 'information', 'reason' => 'Dessert counter sees these'])->assertRedirect(route('kitchen.routing-rules.preview'));
        $this->assertSame(2, RoutingRule::query()->where('state', 'draft')->where('responsibility', 'information')->count());
        $this->assertSame(0, WorkItem::query()->where('station_key', $this->cake->id)->count(), 'drafts change nothing');

        // All or nothing: one invalid item rolls the whole selection back.
        $this->actingAsStaff($this->manager)->post(route('kitchen.routing-matrix.draft'), ['items' => [102, 999999], 'action' => 'add', 'station' => $this->cake->id, 'reason' => 'Second try'])
            ->assertSessionHasErrors('item');
        $this->assertSame(2, RoutingRule::query()->where('state', 'draft')->count());
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-rules.preview'))->assertOk()->assertSee('Impact')->assertSee('New responsibilities');
        $this->assertSame(['mysql'], array_keys($connections), 'the matrix reads the application database only');
    }

    // ── Part H: backward compatibility (the populated database has not run 2027_01_02_000001) ──

    public function test_everything_works_without_the_responsibility_migration_and_refuses_what_needs_it(): void
    {
        (require base_path('database/migrations/kitchen/2027_01_02_000001_add_kitchen_routing_responsibility.php'))->down();
        \App\Services\Kitchen\Support\KitchenSchema::flush();
        $this->assertFalse(RoutingRules::responsibilityReady());
        $this->assertTrue(RoutingRules::tablesReady());

        $this->expectValidation(fn () => $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id, 'responsibility' => 'information']),
            'migration', 'information only is refused, never silently stored as preparation');
        $this->expectValidation(fn () => $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id, 'order_type' => 'TAKE AWAY']), 'migration');
        $this->rule(['scope' => 'item', 'item' => 101, 'action' => 'add', 'station' => $this->cake->id]);
        $this->map($this->pastry, 1, 'information');   // the printer role needs no migration
        $this->applyDraft();
        $this->tick(30);
        $this->send(5001, 301, 401, 101, 'Nasi Goreng');
        $this->collect();

        $this->assertSame(['HOT' => 'preparation', 'CAKE' => 'preparation', 'PAS' => 'information'], $this->placed(401));
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-matrix'))->assertOk()->assertSee('Cake &amp; Dessert', false);
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-rules'))->assertOk()->assertSee('needs the routing responsibility migration');
    }

    private function expectValidation(callable $fn, string $needle, string $why = ''): void
    {
        try {
            $fn();
            $this->fail('Expected a validation error. ' . $why);
        } catch (ValidationException $e) {
            $this->assertStringContainsString($needle, implode(' ', \Illuminate\Support\Arr::flatten($e->errors())), $why);
        }
    }
}
