<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use Tests\Support\KitchenRealFixture;
use Tests\TestCase;

/**
 * Phase 6D reliability acceptance: the Christmas Eve 2026 failure patterns, as anonymised fixtures extracted read-only by
 * docs/kitchen-operations/evidence/phase6d-fixture-extractor.php and replayed as the day was validated (one read at the
 * start, an outage while the day happens, then a catch-up).
 */
class ChristmasEveRegressionTest extends TestCase
{
    use KitchenRealFixture;

    /** @return array<string, list<string>> open codes => titles */
    private function open(): array
    {
        $out = [];
        foreach (ExceptionCase::query()->whereNull('condition_cleared_at')->orderBy('code')->orderBy('title')->get() as $c) {
            $out[$c->code][] = $c->title;
        }

        return $out;
    }

    /** @return list<array{0: int, 1: int, 2: float, 3: string}> sales line, bill, quantity, criteria held: the item links of one kitchen line */
    private function linksOf(int $kitchenLine): array
    {
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', $kitchenLine)->sole();

        return LineLink::query()->where('source_line_id', $k->id)->where('state', '!=', 'rejected')->where('link_kind', 'item')->with('salesLine')->get()
            ->map(fn (LineLink $l) => [(int) $l->salesLine->quinos_sales_line_id, (int) $l->salesLine->quinos_sales_id, (float) $l->salesLine->quantity,
                implode(',', $l->criteria['held'] ?? [])])->sortBy(0)->values()->all();
    }

    private function assertNoPaperClaim(): void
    {
        foreach (ExceptionFinding::query()->pluck('summary') as $summary) {
            $this->assertDoesNotMatchRegularExpression('/\b(was|were) printed\b/i', (string) $summary);
        }
    }

    public function test_transfers_splits_and_same_table_moves_raise_no_missing_record(): void
    {
        $this->replayRealFixture($this->loadRealFixture('xmas-eve-transfers'));
        $open = $this->open();

        // Before (24 Dec validation): 12 missing records, 3 group shortfalls and a duplicate on these bills. After: none.
        foreach (['TXN_EXPECTED_NOT_OBSERVED', 'TXN_PROBABLE_NOT_OBSERVED', 'TXN_POSSIBLE_NOT_OBSERVED', 'TXN_GROUP_SHORT', 'TXN_DUPLICATE_KITCHEN_RECORD', 'BILL_INCIDENT'] as $code) {
            $this->assertArrayNotHasKey($code, $open, $code);
        }
        // The one order sent on 186203 and found on 186207 (no transfer logged) and three gelato lines of 186199: possible
        // moves, never confirmed and never missing. Five of them were group shortfalls or separate lines before.
        $this->assertSame(['Possible move from bill 186199 without a transfer record: Gelato Flavours - 120 Gr',
            'Possible move from bill 186199 without a transfer record: Gelato Flavours - 120 Gr', 'Possible move from bill 186199 without a transfer record: Gelato Single - 120 Gr',
            'Possible move from bill 186203 without a transfer record: Air Hangat', 'Possible move from bill 186203 without a transfer record: Bakaran Karo',
            'Possible move from bill 186203 without a transfer record: Gundaling Farm Steak', 'Possible move from bill 186203 without a transfer record: Hot Kopi Susu Rempah',
            'Possible move from bill 186203 without a transfer record: Warm Honey Ginger Fresh Milk'], $open['TXN_UNLOGGED_MOVE_CANDIDATE']);
        // Same-table matches that rest on the table alone stay low-confidence warnings.
        $this->assertCount(4, $open['TXN_LINK_LOW_CONFIDENCE']);
        $this->assertSame(['COL_COVERAGE_GAP', 'TXN_LINK_LOW_CONFIDENCE', 'TXN_UNLOGGED_MOVE_CANDIDATE'], array_keys($open));

        // P3: quantity-aware splits. The parts keep the original line's time and terminal; quantity is conserved.
        $this->assertSame([[1409279, 186207, 1.0, 'split,same_origin_time,same_terminal,same_description,ar_remark,activity_transfer'],
            [1409368, 186166, 1.0, 'split,same_origin_time,same_terminal,same_description,ar_remark,activity_transfer']], $this->linksOf(1073), 'Hot Tea Markisa × 2');
        $this->assertSame([[1409641, 186181, 2.0, 'split,same_origin_time,same_terminal,same_description,ar_remark,activity_transfer'],
            [1409689, 186201, 1.0, 'split,same_origin_time,same_terminal,same_description,ar_remark,activity_transfer']], $this->linksOf(1293), 'Singkong Goreng × 3');
        // a split to a new bill, then an item transfer ("Transfer item ... to SalesID") to 186176
        $this->assertSame([[1409344, 186166, 1.0, 'same_bill,same_description'],
            [1409430, 186176, 1.0, 'split,same_origin_time,same_terminal,same_description,activity_transfer']], $this->linksOf(1109), 'Tasak Telu × 2');

        // P2: identical gelato lines moved to another bill at the same table, told apart by their modifiers; one timed from
        // its last modifier (the item was sent after the flavours were chosen).
        $this->assertStringContainsString('modifier_signature', $this->linksOf(1262)[0][3]);
        $link1136 = LineLink::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 1136)->value('id'))->where('link_kind', 'item')->sole();
        $this->assertSame(1409389, (int) $link1136->salesLine->quinos_sales_line_id);
        $this->assertSame(['timed_from_last_modifier'], $link1136->criteria['notes']);
        // P5: T.Skip and flavour kitchen lines follow their parent's link.
        $this->assertSame([1409591, 186181, 1.0, 'parent_link,same_description'], $this->linksOf(1263)[0]);

        // P1: the new activity forms are recorded, with their relations (join table: evidence only, no target).
        $this->assertSame(4, ActivityEvent::query()->where('event_type', 'transfer_item')->count());
        $this->assertSame(1, ActivityEvent::query()->where('event_type', 'join_table')->count());
        $this->assertNull(BillRelation::query()->where('relation', 'join_table')->sole()->to_quinos_sales_id);
        $this->assertSame(4, BillRelation::query()->where('relation', 'transfer_item')->count());
        // The join is shown in the investigation as ambiguous evidence: neither its activity row nor its relation is confirmed.
        $joins = array_values(array_filter(app(OrderInvestigation::class)->build(186168)['movements'], fn ($m) => str_starts_with($m['kind'], 'Table join')));
        $this->assertCount(2, $joins);
        $this->assertSame(['uncertain', 'uncertain'], array_map(fn ($m) => $m['evidence']['class'], $joins));

        // Every kitchen record is linked, except those of the possible moves and the modifiers that follow them.
        $this->assertSame(['linked' => 144, 'unlinked' => 13], SourceLine::query()->selectRaw('match_status, COUNT(*) n')->groupBy('match_status')->orderBy('match_status')->pluck('n', 'match_status')->all());
        $skipped = end($this->realChecks)['skipped'];
        $this->assertSame([8, 5, 2], [$skipped['unlinked_in_move_candidate'], $skipped['modifier_follows_parent'], $skipped['short_group_move_candidate']]);
        $this->assertNoPaperClaim();
    }

    public function test_bill_186154_two_gelato_lines_saved_without_a_kitchen_send_are_one_bill_incident(): void
    {
        $this->replayRealFixture($this->loadRealFixture('xmas-eve-186154'));
        $open = $this->open();
        $this->assertSame(['Expected kitchen record not observed: Gelato Flavours - 120 Gr', 'Expected kitchen record not observed: Gelato Flavours - 45K'],
            $open['TXN_EXPECTED_NOT_OBSERVED']);
        $incident = ExceptionCase::query()->where('code', 'BILL_INCIDENT')->sole();
        $this->assertStringStartsWith('Bill 186154: 2 items without a kitchen record (+2 modifiers)', $incident->title);
        $this->assertSame([2, 2, 1], [$incident->details['items'], $incident->details['modifiers_following'], $incident->details['save_batches']]);
        $this->assertSame(['CASHIER-1'], array_values(array_unique(array_column($incident->details['lines'], 'terminal'))));
        // the flavours and T.Skip follow their gelato: listed, not raised on their own
        $this->assertSame(6, $incident->details['modifiers_listed']);
        $this->assertSame(['BILL_INCIDENT', 'COL_COVERAGE_GAP', 'TXN_EXPECTED_NOT_OBSERVED'], array_keys($open));
        // the cause is not inferred: no finding says it was intended or a technical fault
        foreach (ExceptionFinding::query()->pluck('summary') as $s) {
            $this->assertDoesNotMatchRegularExpression('/\b(intentional|deliberate|technical fault|by design)\b/i', (string) $s);
        }
        $this->assertSame(10, SourceLine::query()->where('match_status', 'linked')->count(), 'the earlier order3 sends are linked');
        $this->assertNoPaperClaim();
    }

    public function test_lines_without_a_bill_are_kept_as_orphans_not_missing_kitchen_sends(): void
    {
        $this->replayRealFixture($this->loadRealFixture('xmas-eve-orphans'));
        $open = $this->open();
        $this->assertSame(['Sales line without an identifiable bill: Chocolate Brownie', 'Sales line without an identifiable bill: Take Away Cold Drink'],
            $open['TXN_SALES_LINE_ORPHANED']);
        $this->assertSame(['COL_COVERAGE_GAP', 'TXN_SALES_LINE_ORPHANED'], array_keys($open));
        $orphan = ExceptionCase::query()->where('code', 'TXN_SALES_LINE_ORPHANED')->orderBy('id')->first();
        $this->assertSame(['no_bill_id', null], [$orphan->details['reason'], $orphan->quinos_sales_id]);
        $this->assertSame(['confirmed', 'uncertain'], $orphan->findings()->orderBy('id')->pluck('evidence_class')->all());
        $this->assertContains('TXN_SALES_LINE_ORPHANED', \App\Services\Kitchen\Exceptions\ExceptionCatalogue::UNCERTAIN_CODES);
        $this->assertSame(['linked' => 6], SourceLine::query()->selectRaw('match_status, COUNT(*) n')->groupBy('match_status')->pluck('n', 'match_status')->all(),
            'the items entered again on bill 186151 were sent');
        $this->assertNoPaperClaim();
    }
}
