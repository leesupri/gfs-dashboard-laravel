<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use Tests\Support\KitchenRealFixture;
use Tests\TestCase;

/**
 * Phase 6C.2C: anonymised real-data regression fixtures (tests/Fixtures/kitchen-real), replayed in time order
 * through the real collector, matcher and integrity check. Each fixture is a case found on the local Quinos copy
 * in Phase 6C.2A–6C.2C; the expected results are the ones the evidence supports, documented in
 * docs/kitchen-operations/phase6c2c-implementation.md.
 */
class RealFixtureRegressionTest extends TestCase
{
    use KitchenRealFixture;

    private const MISSING = ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_GROUP_SHORT'];

    /** @return array<string, list<string>> code => titles of exceptions still open */
    private function open(): array
    {
        $out = [];
        foreach (ExceptionCase::query()->where('status', 'open')->orderBy('code')->orderBy('title')->get() as $c) {
            $out[$c->code][] = $c->title;
        }

        return $out;
    }

    private function assertAllKitchenLinesLinked(int $expected): void
    {
        $this->assertSame($expected, SourceLine::query()->count());
        $this->assertSame($expected, SourceLine::query()->where('match_status', 'linked')->count());
    }

    private function assertNoPaperClaim(): void
    {
        foreach (ExceptionFinding::query()->pluck('summary') as $summary) {
            $this->assertDoesNotMatchRegularExpression('/\b(was|were) printed\b/i', (string) $summary);
        }
    }

    public function test_bill_186108_saved_lines_without_kitchen_records_are_missing_and_later_sends_are_linked(): void
    {
        $this->replayRealFixture($this->loadRealFixture('bill-186108'));

        $open = $this->open();
        $this->assertSame(['Expected kitchen record not observed: BBQ Chicken Wings', 'Expected kitchen record not observed: Chicken and Mushroom Pizza',
            'Expected kitchen record not observed: Pepperoni Pizza', 'Expected kitchen record not observed: Sliced Klepon Cake'], $open['TXN_EXPECTED_NOT_OBSERVED']);
        // The steak and one soup were sent again later: "1 of 2" groups, not single missing records. Phase 6D reliability (P5):
        // the Steak Condiment is the unsent steak's modifier, so it follows the steak instead of raising a group of its own.
        $this->assertSame(['1 of 2 not observed: Gundaling Farm Steak', '1 of 2 not observed: Mushroom Cream Soup '], $open['TXN_GROUP_SHORT']);
        $steak = ExceptionCase::query()->where('code', 'TXN_GROUP_SHORT')->where('title', 'like', '%Steak')->sole();
        $mods = collect($steak->details['modifiers']);
        $this->assertSame(['Steak Condiment', '~ Medium Rare', '- Mushroom', '~ Potato Wedges'], $mods->pluck('description')->all());
        $this->assertSame(['Steak Condiment'], $mods->where('routed_to_kds', true)->pluck('description')->values()->all(), 'only the condiment goes to Kitchen Display');
        $this->assertSame([1408825], $mods->pluck('parent_sales_line')->unique()->values()->all());
        // P6: one bill-level incident: 6 items and the condiment that follows the steak (7 missing kitchen lines in all).
        $this->assertSame(['BILL_INCIDENT', 'TXN_EXPECTED_NOT_OBSERVED', 'TXN_GROUP_SHORT'], array_keys($open));
        $incident = ExceptionCase::query()->where('code', 'BILL_INCIDENT')->sole();
        $this->assertSame(6, $incident->details['items']);
        $this->assertSame(1, $incident->details['modifiers_following']);
        $children = ExceptionCase::query()->where('parent_exception_id', $incident->id);
        $this->assertSame(6, (clone $children)->whereNull('condition_cleared_at')->count(), 'every line keeps its own finding');
        // the soup's first finding (raised before its second send arrived) stays in the incident's history, cleared
        $this->assertSame(['Expected kitchen record not observed: Mushroom Cream Soup '], (clone $children)->whereNotNull('condition_cleared_at')->pluck('title')->all());
        $this->assertStringStartsWith('Bill 186108: 6 items without a kitchen record (+1 modifier)', $incident->title);
        // Modifiers without a Kitchen Display printer (~ Medium Rare, - Mushroom, ...) raise nothing.
        $this->assertSame(0, ExceptionCase::query()->where('title', 'like', '%~ %')->orWhere('title', 'like', '%: - %')->count());
        $this->assertAllKitchenLinesLinked(16);
        $this->assertNoPaperClaim();
        // The two "Reprint order" rows are requests only.
        $this->assertSame(2, \App\Models\Kitchen\ActivityEvent::query()->where('event_type', 'reprint_order')->where('quinos_sales_id', 186108)->count());
    }

    public function test_bill_186094_two_saved_lines_without_kitchen_records_and_a_table_change(): void
    {
        $this->replayRealFixture($this->loadRealFixture('bill-186094'));

        $open = $this->open();
        $this->assertSame(['Expected kitchen record not observed: Avocado Mouse', 'Expected kitchen record not observed: Sliced Pineapple Cake'],
            $open['TXN_EXPECTED_NOT_OBSERVED']);
        // Phase 6D reliability (P6): both lines were saved together, so they form one bill-level incident.
        $this->assertSame(['BILL_INCIDENT', 'TXN_EXPECTED_NOT_OBSERVED'], array_keys($open));
        $incident = ExceptionCase::query()->where('code', 'BILL_INCIDENT')->sole();
        $this->assertSame(2, $incident->details['items']);
        $this->assertSame(1, $incident->details['save_batches']);
        // The first send went out on HALL C03; the bill then moved to Balkon B02. Nothing else is raised.
        $this->assertSame('HALL C03', \App\Models\Kitchen\SourceOrder::query()->where('quinos_kitchen_order_id', 573)->value('table_name_at_send'));
        $this->assertAllKitchenLinesLinked(11);
        $this->assertNoPaperClaim();
    }

    public function test_bill_186101_take_away_food_moved_by_a_logged_transfer_is_linked_and_nothing_is_missing(): void
    {
        $this->replayRealFixture($this->loadRealFixture('bill-186101'));

        $open = $this->open();
        foreach (self::MISSING as $code) {
            $this->assertArrayNotHasKey($code, $open, "$code raised");
        }
        $this->assertArrayNotHasKey('TXN_KITCHEN_LINE_UNLINKED', $open);
        $this->assertArrayNotHasKey('TXN_ROUTING_UNCERTAIN', $open);
        $this->assertAllKitchenLinesLinked(11);
        // Kitchen line 817 was sent on bill 186102 and belongs to sales line 1408892, now on bill 186101.
        $k817 = SourceLine::query()->where('quinos_kitchen_order_line_id', 817)->sole();
        $link = LineLink::query()->where('source_line_id', $k817->id)->where('link_kind', 'item')->sole();
        $sales = SalesLineSnapshot::query()->find($link->sales_line_snapshot_id);
        $this->assertSame(1408892, (int) $sales->quinos_sales_line_id);
        $this->assertSame(186101, (int) $sales->quinos_sales_id);
        $this->assertSame(186102, (int) $sales->quinos_sales_id_first_seen);
        $this->assertSame(1, $link->pass);
    }

    public function test_terminals_still_using_the_previous_routing_are_reported_once_not_as_routing_errors(): void
    {
        $this->replayRealFixture($this->loadRealFixture('terminal-cache'));

        $open = $this->open();
        $this->assertSame(['ROUTING_PREVIOUS_IN_USE'], array_keys($open));
        $case = ExceptionCase::query()->where('code', 'ROUTING_PREVIOUS_IN_USE')->sole();
        $this->assertSame(101, $case->details['item']);
        $this->assertSame('KITCHEN PRINTER, asian printer', $case->details['previous_kds']);
        $this->assertSame('KITCHEN PRINTER', $case->details['current_kds']);
        $this->assertSame(3, $case->details['records']);   // kitchen lines 771, 774 and 793 (792 is another item)
        $this->assertAllKitchenLinesLinked(4);
    }

    public function test_an_outage_spanning_the_kitchen_display_switch_on_raises_no_missing_record_before_the_logged_change(): void
    {
        $this->replayRealFixture($this->loadRealFixture('outage-config-change'));

        $open = $this->open();
        $this->assertSame(['COL_COVERAGE_GAP'], array_keys($open));
        $this->assertSame(['Monitoring gap 22 Dec 17:49 – 23 Dec 10:46 (17 h)'], $open['COL_COVERAGE_GAP']);
        $skipped = end($this->realChecks)['skipped'];
        $this->assertGreaterThan(0, $skipped['not_routed_before_logged_change']);
        // Bill 186062 (22 Dec 17:51, inside the outage, before the 23:03 switch-on): the investigation names the save.
        $inv = json_encode(app(OrderInvestigation::class)->build(186062));
        $this->assertStringContainsString('no kitchen record expected', $inv);
        $this->assertStringContainsString('first saved inside the outage', $inv);
        $this->assertStringContainsString('A save does not show when terminals loaded the change', $inv);
        // The only kitchen record before the switch-on (asian printer, 186067) and the 23 Dec ones are linked.
        $this->assertAllKitchenLinesLinked(9);
        $this->assertNoPaperClaim();
    }
}
