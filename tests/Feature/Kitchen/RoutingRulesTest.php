<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\RoutingRule;
use App\Models\Kitchen\RoutingRuleEvent;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Routing\RoutingRuleService;
use App\Services\Kitchen\Routing\RoutingRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.2C: portal routing rules (item over category over printer mapping), effective-dated, drafted, previewed
 * and applied with audit; evidence-based subjects only; never Quinos. The station names and Quinos ids below are
 * test data: nothing in the code knows them.
 */
class RoutingRulesTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private StaffUser $manager;
    private Station $bar;
    private Station $gelato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->quinos()->table('tbl_categories')->insert([['id' => 10, 'code' => 'GEL', 'name' => 'Gelato'], ['id' => 11, 'code' => 'MER', 'name' => 'Merchandise']]);
        $this->item(301, 'Gelato Cup', [2]);
        $this->item(302, 'T.Skip', [2], true);
        $this->item(303, 'Tumbler', [2]);
        $this->quinos()->table('tbl_items')->whereIn('id', [301, 302])->update(['category_id' => 10]);
        $this->quinos()->table('tbl_items')->where('id', 303)->update(['category_id' => 11]);
        $this->collect();
        $this->manager = $this->kitchenStaff(['kitchen.stations.view', 'kitchen.stations.manage'], 'Maya');
        $this->bar = $this->station('BAR-1', 'Beverage Bar', [2 => 'prepare']);
        $this->gelato = $this->station('GEL-1', 'Gelato Bar', []);
    }

    private function station(string $code, string $name, array $printers): Station
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $s = Station::query()->create(['code' => $code, 'name' => $name, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => $this->manager->id, 'published_at' => $now]);
        foreach ($printers as $pid => $role) {
            StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $pid, 'quinos_printer_name' => 'BAR', 'role' => $role,
                'state' => 'applied', 'valid_from' => $now, 'created_by' => $this->manager->id]);
        }

        return $s;
    }

    private function service(): RoutingRuleService
    {
        return app(RoutingRuleService::class);
    }

    private function rule(array $data): RoutingRule
    {
        return $this->service()->draft($data + ['reason' => 'Gelato Bar set-up'], $this->manager);
    }

    private function applyDraft(): array
    {
        return $this->service()->apply($this->service()->preview()['hash'], $this->manager);
    }

    /** One gelato send on BAR (printer 2): a cup with a T.Skip modifier line, a tumbler, and an iced tea. */
    private function gelatoSend(int $bill, int $order, int $base): void
    {
        $this->bill($bill, 'HALL G1');
        $this->salesLine($base + 1, $bill, 301, 'Gelato Cup');
        $this->salesLine($base + 2, $bill, 302, 'T.Skip', 1, ['parent_id' => $base + 1]);
        $this->salesLine($base + 3, $bill, 303, 'Tumbler');
        $this->salesLine($base + 4, $bill, 102, 'Es Teh');
        $this->kitchenOrder($order, $bill, 'BAR', ['tableName' => 'HALL G1']);
        $this->kitchenLine($base + 1, $order, 'Gelato Cup', 1, 'BAR', ['modifiers' => 'Strawberry|T.Skip']);
        $this->kitchenLine($base + 2, $order, 'T.Skip', 1, 'BAR', ['parent_id' => $base + 1]);
        $this->kitchenLine($base + 3, $order, 'Tumbler', 1, 'BAR');
        $this->kitchenLine($base + 4, $order, 'Es Teh', 1, 'BAR');
    }

    /** @return array<string, list<string>> kitchen line description => placements ("Gelato Bar", "excluded", "unassigned") */
    private function placements(array $kitchenLineIds): array
    {
        $out = [];
        foreach ($kitchenLineIds as $q) {
            $line = SourceLine::query()->where('quinos_kitchen_order_line_id', $q)->sole();
            foreach (WorkItem::query()->where('source_line_id', $line->id)->orderBy('station_key')->get() as $w) {
                $out[$line->description][] = match (true) {
                    $w->assignment === 'ignored' => 'excluded by #' . $w->routing_rule_id,
                    $w->station_key === WorkItem::UNASSIGNED => 'unassigned',
                    default => Station::query()->find($w->station_id)->name . ($w->routing_rule_id ? ' by #' . $w->routing_rule_id : ''),
                };
            }
        }

        return $out;
    }

    public function test_category_and_item_rules_route_exclude_and_attach_modifier_lines_by_evidence(): void
    {
        $cat = $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $mer = $this->rule(['scope' => 'category', 'category' => 11, 'printer' => 2, 'action' => 'exclude']);
        $skip = $this->rule(['scope' => 'item', 'item' => 302, 'action' => 'instruction']);
        $this->assertSame('Category "Gelato" (#10) on printer #2 "BAR" → Gelato Bar', $cat->label());
        $this->applyDraft();
        $this->tick(30);
        $this->gelatoSend(7001, 801, 9300);
        $this->collect();

        $this->assertSame([
            'Gelato Cup' => ["Gelato Bar by #{$cat->id}"],
            // the modifier line joins its parent's station (item rule beats the category rule)
            'T.Skip' => ["Gelato Bar by #{$skip->id}"],
            'Tumbler' => ["excluded by #{$mer->id}"],
            // no rule: the printer mapping, as before
            'Es Teh' => ['Beverage Bar'],
        ], $this->placements([9301, 9302, 9303, 9304]));
        $this->assertStringContainsString('Placed with its parent line', WorkItem::query()->where('routing_rule_id', $skip->id)->sole()->routing_note);
        $this->assertSame(2, (int) DB::connection('reports_mysql')->table('tbl_items')->where('id', 301)->value('printer1_id'), 'Quinos is never changed');
    }

    public function test_an_item_rule_beats_a_category_rule_and_a_printer_specific_rule_beats_any_printer(): void
    {
        $this->rule(['scope' => 'category', 'category' => 10, 'action' => 'station', 'station' => $this->gelato->id]);
        $item = $this->rule(['scope' => 'item', 'item' => 301, 'action' => 'exclude']);
        $rules = RoutingRules::load('proposed');
        $this->assertSame($item->id, $rules->match(301, 10, 2, null)->id);
        $this->assertSame('category', $rules->match(302, 10, 2, null)->scope);
        $this->assertNull($rules->match(999, 99, 2, null));
        $this->assertNull(RoutingRules::load('applied')->match(301, 10, 2, Carbon::now()->format('Y-m-d H:i:s')), 'drafts are not in force');
    }

    public function test_rules_apply_by_send_time_and_never_move_existing_work(): void
    {
        // Sent before the rule: collected after it is applied, it still follows the printer mapping.
        $this->gelatoSend(7002, 802, 9400);
        $this->tick(5);
        $cat = $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $this->applyDraft();
        $this->collect();
        $this->assertSame(['Beverage Bar'], $this->placements([9401])['Gelato Cup']);
        // Sent after: the rule applies.
        $this->tick(30);
        $this->gelatoSend(7003, 803, 9500);
        $this->collect();
        $this->assertSame(["Gelato Bar by #{$cat->id}"], $this->placements([9501])['Gelato Cup']);
        // Ending the rule changes neither item; a later send follows the mapping again.
        $this->service()->remove($cat->refresh(), $cat->version, 'Gelato Bar paused', $this->manager);
        $this->applyDraft();
        $this->tick(30);
        $this->gelatoSend(7004, 804, 9600);
        $this->collect();
        $this->assertSame(['Beverage Bar'], $this->placements([9401])['Gelato Cup']);
        $this->assertSame(["Gelato Bar by #{$cat->id}"], $this->placements([9501])['Gelato Cup']);
        $this->assertSame(['Beverage Bar'], $this->placements([9601])['Gelato Cup']);
        $this->assertSame('ended', $cat->refresh()->state);
        $this->assertNotNull($cat->valid_to);
    }

    public function test_the_routing_diagnostics_show_the_station_a_rule_gives_and_name_the_rule(): void
    {
        $cat = $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $mer = $this->rule(['scope' => 'category', 'category' => 11, 'action' => 'exclude']);
        $this->applyDraft();
        $this->tick(1);
        $rows = collect(app(\App\Services\Kitchen\Routing\RoutingDiagnostics::class)->items(['all' => true])['rows'])->keyBy('id');

        $this->assertSame(['GEL-1'], array_map(fn ($s) => $s->code, $rows[301]['stations']));
        $this->assertSame([$cat->id], array_map(fn ($r) => $r->id, $rows[301]['rules']));
        $this->assertSame([], $rows[303]['stations'], 'excluded');
        $this->assertSame([$mer->id], array_map(fn ($r) => $r->id, $rows[303]['rules']));
        $this->assertSame(['BAR-1'], array_map(fn ($s) => $s->code, $rows[102]['stations']), 'no rule: the printer mapping');
        $this->assertSame([], $rows[102]['rules']);
    }

    public function test_a_kitchen_line_without_an_item_link_is_never_classified_by_its_description(): void
    {
        $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $this->applyDraft();
        $this->tick(30);
        $this->bill(7005, 'HALL G2');
        $this->kitchenOrder(805, 7005, 'BAR', ['tableName' => 'HALL G2']);
        $this->kitchenLine(9701, 805, 'Gelato Cup', 1, 'BAR');   // no sales line: unlinked
        $this->collect();

        $this->assertSame('unlinked', SourceLine::query()->where('quinos_kitchen_order_line_id', 9701)->value('match_status'));
        $this->assertSame(['Beverage Bar'], $this->placements([9701])['Gelato Cup']);
    }

    public function test_a_rule_naming_an_inactive_station_falls_back_to_the_printer_mapping_and_says_so(): void
    {
        $cat = $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $this->applyDraft();
        $this->gelato->forceFill(['status' => 'inactive'])->save();
        $this->tick(30);
        $this->gelatoSend(7006, 806, 9800);
        $this->collect();

        $this->assertSame(['Beverage Bar'], $this->placements([9801])['Gelato Cup']);
        $this->assertStringContainsString("Routing rule #{$cat->id} names a station that is not active",
            WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 9801)->value('id'))->sole()->routing_note);
    }

    public function test_the_preview_shows_what_moves_and_applying_needs_that_preview_and_is_audited(): void
    {
        $this->gelatoSend(7007, 807, 9900);
        $this->collect();
        $this->tick(30);
        $cat = $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $this->rule(['scope' => 'category', 'category' => 11, 'printer' => 2, 'action' => 'exclude']);

        $p = $this->service()->preview();
        $moves = collect($p['moves'])->keyBy(fn ($m) => $m['from'] . ' → ' . $m['to']);
        $this->assertSame(2, $moves['Beverage Bar → Gelato Bar']['lines'], 'the cup and its modifier line');
        $this->assertSame(1, $moves['Beverage Bar → excluded']['lines']);
        $this->assertStringContainsString('a missing kitchen record is still detected', implode(' ', $p['warnings']));

        try {
            $this->service()->apply(str_repeat('0', 40), $this->manager);
            $this->fail('apply must need the preview that was shown');
        } catch (ValidationException) {
        }
        $this->assertSame(2, RoutingRule::query()->where('state', 'draft')->count());
        $this->service()->apply($p['hash'], $this->manager);
        $this->assertSame(2, RoutingRule::query()->where('state', 'applied')->whereNotNull('valid_from')->count());
        $this->assertSame(['drafted', 'drafted', 'applied'], RoutingRuleEvent::query()->orderBy('id')->pluck('event')->all());
        $this->assertSame(3, StaffAuditLog::query()->where('action', 'like', 'kitchen_routing_rule.%')->count());
        // Existing work keeps its station; the preview never wrote anything.
        $this->assertSame(['Beverage Bar'], $this->placements([9901])['Gelato Cup']);
        $this->assertNull(WorkItem::query()->whereNotNull('routing_rule_id')->first());
        $this->assertSame($cat->id, RoutingRules::load()->match(301, 10, 2, Carbon::now()->addSecond()->format('Y-m-d H:i:s'))->id);
    }

    public function test_drafting_is_validated_against_the_snapshots_and_refuses_duplicates(): void
    {
        foreach ([['scope' => 'item', 'item' => 4242, 'action' => 'exclude'], ['scope' => 'category', 'category' => 4242, 'action' => 'exclude'],
            ['scope' => 'item', 'item' => 301, 'printer' => 4242, 'action' => 'exclude'], ['scope' => 'item', 'item' => 301, 'action' => 'station', 'station' => 4242]] as $bad) {
            try {
                $this->rule($bad);
                $this->fail('refused: ' . json_encode($bad));
            } catch (ValidationException) {
            }
        }
        $this->rule(['scope' => 'item', 'item' => 301, 'action' => 'exclude']);
        $this->expectException(ValidationException::class);
        $this->rule(['scope' => 'item', 'item' => 301, 'action' => 'station', 'station' => $this->gelato->id]);
    }

    public function test_an_observation_only_gelato_station_records_work_without_workflow(): void
    {
        config(['kitchen.monitor.operating_mode' => 1]);   // the default outside the test suite: observation only
        app()->forgetInstance(\App\Services\Kitchen\Monitor\KitchenSettings::class);
        $this->rule(['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station', 'station' => $this->gelato->id]);
        $this->applyDraft();
        $this->tick(30);
        $this->gelatoSend(7008, 808, 10000);
        $this->collect();

        $cup = WorkItem::query()->where('station_id', $this->gelato->id)->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 10001)->value('id'))->sole();
        $this->assertSame(WorkItem::MODE_OBSERVATION, $cup->workflow_mode);
        $this->assertSame(WorkItem::ROLE_OBSERVER, $cup->coord_role, 'observation never holds back an Expo release');
    }

    // ── Pages ────────────────────────────────────────────────────────────────────────

    public function test_every_route_checks_its_permission_and_the_pages_work_end_to_end_without_quinos(): void
    {
        $none = $this->kitchenStaff([], 'Nobody');
        $viewer = $this->kitchenStaff(['kitchen.stations.view'], 'Vera');
        $rule = $this->rule(['scope' => 'item', 'item' => 303, 'action' => 'exclude']);
        $this->get(route('kitchen.routing-rules'))->assertRedirect();   // not signed in
        $this->actingAsStaff($none)->get(route('kitchen.routing-rules'))->assertForbidden();
        $this->actingAsStaff($viewer)->get(route('kitchen.routing-rules'))->assertOk()->assertSee('Item &quot;Tumbler&quot; (#303) on any printer: exclude', false)
            ->assertDontSee('Add a rule to the draft');
        $this->actingAsStaff($viewer)->get(route('kitchen.routing-rules.preview'))->assertForbidden();
        foreach ([route('kitchen.routing-rules.store'), route('kitchen.routing-rules.remove', $rule->id), route('kitchen.routing-rules.apply')] as $url) {
            $this->actingAsStaff($none)->post($url, ['version' => 1])->assertForbidden();
            $this->actingAsStaff($viewer)->post($url, ['version' => 1])->assertForbidden();
        }

        $connections = [];
        DB::listen(function ($q) use (&$connections) { $connections[$q->connectionName] = true; });
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-rules', ['item_q' => 'Gelato']))->assertOk()->assertSee('Gelato Cup')->assertSee('Add a rule to the draft');
        $this->actingAsStaff($this->manager)->post(route('kitchen.routing-rules.store'), ['scope' => 'category', 'category' => 10, 'printer' => 2, 'action' => 'station',
            'station' => $this->gelato->id, 'reason' => 'Gelato Bar set-up'])->assertRedirect(route('kitchen.routing-rules'));
        $this->actingAsStaff($this->manager)->post(route('kitchen.routing-rules.store'), ['scope' => 'category', 'category' => 10, 'action' => 'station', 'reason' => 'x'])
            ->assertSessionHasErrors(['station', 'reason']);
        $html = $this->actingAsStaff($this->manager)->get(route('kitchen.routing-rules.preview'))->assertOk()->assertSee('In force when applied')->getContent();
        preg_match('/name="hash" value="([0-9a-f]{40})"/', $html, $m);
        // Phase 6C.2F: applying needs an explicit confirmation and a reason.
        $this->actingAsStaff($this->manager)->post(route('kitchen.routing-rules.apply'), ['hash' => $m[1]])->assertSessionHasErrors(['confirm', 'reason']);
        $this->actingAsStaff($this->manager)->post(route('kitchen.routing-rules.apply'), ['hash' => $m[1], 'confirm' => 1, 'reason' => 'Gelato Bar opening'])->assertRedirect(route('kitchen.routing-rules'));
        $this->assertSame(2, RoutingRule::query()->where('state', 'applied')->count());
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-rules'))->assertOk()->assertSee('Rules in force')->assertSee('Gelato Bar')
            ->assertSee('<title>Routing rules — ', false);
        $this->assertSame(['mysql'], array_keys($connections), 'the routing-rule pages read the application database only');

        // The routing diagnostics name the rule that gives an item its station, once it is in force.
        $this->tick(1);
        $applied = RoutingRule::query()->where('state', 'applied')->where('action', 'station')->firstOrFail();
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing'))->assertOk()
            ->assertSee("rule #{$applied->id}: Route to station")->assertSee('GEL-1');
    }

    public function test_the_apply_page_has_its_own_title(): void
    {
        $this->rule(['scope' => 'category', 'category' => 11, 'action' => 'exclude']);
        $this->actingAsStaff($this->manager)->get(route('kitchen.routing-rules.preview'))->assertOk()
            ->assertSee('<title>Apply routing rules — ', false);
    }
}
