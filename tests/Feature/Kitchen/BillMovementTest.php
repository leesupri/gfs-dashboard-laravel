<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Bill transfers, merges and table changes, and print / reprint activity. Formats follow the
 * local Quinos copy (docs/kitchen-operations/quinos-integration.md, 5 and 8).
 */
class BillMovementTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
    }

    private function link(int $kitchenLineId): ?LineLink
    {
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', $kitchenLineId)->firstOrFail();

        return LineLink::query()->where('source_line_id', $k->id)->whereIn('link_kind', ['item', 'void'])->first();
    }

    private function sentOrder(int $bill, string $table, int $salesLine, int $order, int $kitchenLine, string $item = 'Nasi Goreng'): void
    {
        $this->bill($bill, $table);
        $this->salesLine($salesLine, $bill, 101, $item);
        $this->kitchenOrder($order, $bill, 'KITCHEN', ['tableName' => $table]);
        $this->kitchenLine($kitchenLine, $order, $item);
    }

    public function test_full_transfer_keeps_the_line_and_its_kitchen_link(): void
    {
        $this->sentOrder(5001, 'HALL A1', 9001, 301, 401);
        $this->bill(5002, 'HALL B1');
        $this->collect();

        // Whole bill moved: same sales-line id, new sales_id, arRemark "TRNS FROM <table> by <employee>".
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['sales_id' => 5002, 'arRemark' => 'TRNS FROM HALL A1 by Reza']);
        $this->updateBill(5001, ['closed' => 1]);
        $this->updateBill(5002, []);
        $this->collect();

        $line = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->firstOrFail();
        $this->assertSame(5002, (int) $line->quinos_sales_id);
        $this->assertSame(5001, (int) $line->quinos_sales_id_first_seen);
        $this->assertSame(['5001', '5002'], SalesLineHistory::query()->where('sales_line_snapshot_id', $line->id)
            ->where('field', 'quinos_sales_id')->get(['old_value', 'new_value'])->flatMap(fn ($h) => [$h->old_value, $h->new_value])->all());

        $rel = BillRelation::query()->where('relation', 'transfer_full')->firstOrFail();
        $this->assertSame([5001, 5002, 'ar_remark', 'HALL A1'], [(int) $rel->from_quinos_sales_id, (int) $rel->to_quinos_sales_id, $rel->evidence, $rel->from_table]);
        $this->assertSame($line->id, (int) $this->link(401)->sales_line_snapshot_id);
        $this->assertSame('high', $this->link(401)->confidence);
    }

    public function test_partial_transfer_new_line_is_linked_through_the_transfer_evidence(): void
    {
        $this->bill(5001, 'HALL A1');
        $this->bill(5002, 'HALL B1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'HALL A1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->tick(2);
        // Partial transfer before the first read: the line now exists only as a new line on bill 5002.
        $this->salesLine(9005, 5002, 101, 'Nasi Goreng', 1, ['arRemark' => 'Trans from TBL HALL A1-DINE IN by Reza']);
        $this->activity(7001, 'Transfer 1  Nasi Goreng to  SalesID 5002 from  SalesID 5001', 5001);
        $this->collect();

        $event = ActivityEvent::query()->where('quinos_activity_log_id', 7001)->firstOrFail();
        $this->assertSame(['transfer', 5001, 5002], [$event->event_type, (int) $event->quinos_sales_id, (int) $event->target_sales_id]);
        $this->assertTrue(BillRelation::query()->where('relation', 'transfer_partial')->where('evidence', 'activity_log')
            ->where('from_quinos_sales_id', 5001)->where('to_quinos_sales_id', 5002)->exists());
        $this->assertTrue(BillRelation::query()->where('relation', 'transfer_partial')->where('evidence', 'ar_remark')
            ->where('from_table', 'HALL A1')->where('to_quinos_sales_id', 5002)->exists());

        $link = $this->link(401);
        $this->assertSame(2, (int) $link->pass);
        $this->assertSame('medium', $link->confidence);
        $this->assertContains('moved_bill', $link->criteria['held']);
    }

    public function test_transfer_to_a_new_bill_is_recorded_without_a_target(): void
    {
        $this->bill(5001, 'HALL A1');
        $this->activity(7001, 'Transfer 1.0 ~ Spaghetti to  #000000 from  #5001', 0);   // salesId 0: the text names the bill
        $this->collect();

        $event = ActivityEvent::query()->where('quinos_activity_log_id', 7001)->firstOrFail();
        $this->assertSame(5001, (int) $event->quinos_sales_id);
        $this->assertNull($event->target_sales_id);
        $this->assertSame('Spaghetti', $event->item_description);
    }

    public function test_merge_moves_lines_and_records_a_merge_relation(): void
    {
        $this->sentOrder(5001, 'HALL A1', 9001, 301, 401);
        $this->sentOrder(5002, 'HALL A2', 9002, 302, 402, 'Es Teh');
        $this->collect();

        // Merge check: the source bill's lines move to the target, the source bill is closed.
        $this->quinos()->table('tbl_sales_lines')->where('id', 9002)->update(['sales_id' => 5001]);
        $this->updateBill(5002, ['closed' => 1]);
        $this->updateBill(5001, []);
        $this->collect();

        $rel = BillRelation::query()->where('relation', 'merge')->firstOrFail();
        $this->assertSame([5002, 5001, 'line_moved'], [(int) $rel->from_quinos_sales_id, (int) $rel->to_quinos_sales_id, $rel->evidence]);
        $this->assertTrue((bool) BillSnapshot::query()->where('quinos_sales_id', 5002)->value('closed'));
        $this->assertSame('high', $this->link(402)->confidence);   // linked through the first-seen bill
    }

    public function test_table_change_is_kept_in_bill_history_with_its_activity_event(): void
    {
        $this->sentOrder(5001, 'Balkon B07', 9001, 301, 401);
        $this->collect();

        $this->updateBill(5001, ['tableName' => 'Balkon B05']);
        $this->activity(7001, 'Change table from Balkon B07 to Balkon B05', 5001);
        $this->collect();

        $bill = BillSnapshot::query()->where('quinos_sales_id', 5001)->firstOrFail();
        $this->assertSame(['Balkon B05', 'Balkon B07'], [$bill->table_name, $bill->table_name_first_seen]);
        $h = BillHistory::query()->where('bill_snapshot_id', $bill->id)->where('field', 'table_name')->firstOrFail();
        $this->assertSame(['Balkon B07', 'Balkon B05'], [$h->old_value, $h->new_value]);
        $event = ActivityEvent::query()->where('quinos_activity_log_id', 7001)->firstOrFail();
        $this->assertSame((int) $event->id, (int) $h->activity_event_id);
        $this->assertSame('Balkon B07', SourceOrder::query()->where('quinos_kitchen_order_id', 301)->value('table_name_at_send'));
    }

    public function test_same_table_fallback_gives_a_low_confidence_link(): void
    {
        // Kitchen record on bill 5001; the only matching line is on bill 5003 at the same table,
        // with no recorded transfer: pass 3 (same table, one candidate).
        $this->bill(5001, 'VIP 1');
        $this->bill(5003, 'VIP 1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->salesLine(9001, 5003, 101, 'Nasi Goreng');
        $this->collect();

        $link = $this->link(401);
        $this->assertSame([3, 'low'], [(int) $link->pass, $link->confidence]);
        $this->assertSame(['same_table', 'same_description'], $link->criteria['held']);
    }

    public function test_same_table_candidates_include_a_bill_seen_on_the_table_only_in_its_history(): void
    {
        // Bill 5003 opened on VIP 2, moved to VIP 1, then to VIP 5: it was on VIP 1 only in its table history.
        $this->bill(5003, 'VIP 2');
        $this->salesLine(9001, 5003, 101, 'Nasi Goreng');
        $this->collect();
        $this->updateBill(5003, ['tableName' => 'VIP 1']);
        $this->collect();
        $this->updateBill(5003, ['tableName' => 'VIP 5']);
        $this->collect();
        $this->bill(5001, 'VIP 1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();

        $link = $this->link(401);
        $this->assertSame([3, 9001], [(int) $link->pass, (int) SalesLineSnapshot::query()->whereKey($link->sales_line_snapshot_id)->value('quinos_sales_line_id')]);
    }

    public function test_same_table_matching_never_loads_the_old_history_of_a_busy_table(): void
    {
        // Phase 6C.2C (P4): forty earlier bills on VIP 1, two days before, each with the same item. They are outside
        // every matching window, so the matcher must not load them (the candidate set used to grow with a table's
        // history), and the result is the same: one pass-3 link with its modifier child.
        $old = Carbon::parse('2026-12-18 12:00:00')->format('Y-m-d H:i:s');
        for ($i = 0; $i < 40; $i++) {
            $this->bill(6000 + $i, 'VIP 1', ['created' => $old]);
            $this->salesLine(19000 + $i, 6000 + $i, 101, 'Nasi Goreng', 1, ['created' => $old]);
        }
        $this->collect();
        $this->bill(5001, 'VIP 1');
        $this->bill(5003, 'VIP 1');
        $this->salesLine(9001, 5003, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5003, 201, 'Extra Telur', 1, ['parent_id' => 9001]);
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => 'Extra Telur']);

        $retrieved = [];
        Event::listen('eloquent.retrieved: ' . SalesLineSnapshot::class, function (SalesLineSnapshot $s) use (&$retrieved) {
            $retrieved[(int) $s->quinos_sales_line_id] = true;
        });
        $this->collect();

        $link = $this->link(401);
        $this->assertSame([3, 'low'], [(int) $link->pass, $link->confidence]);
        $this->assertSame(9001, (int) SalesLineSnapshot::query()->whereKey($link->sales_line_snapshot_id)->value('quinos_sales_line_id'));
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail();
        $mod = LineLink::query()->where('source_line_id', $k->id)->where('link_kind', 'modifier')->firstOrFail();
        $this->assertSame(9002, (int) SalesLineSnapshot::query()->whereKey($mod->sales_line_snapshot_id)->value('quinos_sales_line_id'));
        $this->assertSame([], array_values(array_filter(array_keys($retrieved), fn ($id) => $id >= 19000)),
            'old lines of the table were loaded');
    }

    public function test_two_equal_candidates_leave_the_kitchen_line_ambiguous(): void
    {
        $this->bill(5001, 'VIP 1');
        $this->bill(5003, 'VIP 1');
        $this->bill(5004, 'VIP 1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->salesLine(9001, 5003, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5004, 101, 'Nasi Goreng');
        $this->collect();

        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail();
        $this->assertSame('ambiguous', $k->match_status);
        $this->assertEqualsCanonicalizing([9001, 9002], $k->match_candidates);
        $this->assertNull($this->link(401));
    }

    public function test_reprint_and_print_requests_are_recorded_as_requests_only(): void
    {
        $this->sentOrder(5001, 'HALL A1', 9001, 301, 401);
        $this->activity(7001, 'Reprint order 1 Nasi Goreng', 5001);
        $this->activity(7002, 'REPRINT RECEIPT #000123', 5001);
        $this->activity(7003, 'Print checker', 5001);
        $this->activity(7004, 'Print guest check 1', 5001);
        $this->activity(7005, 'LOGIN', 0);   // not of interest: not stored
        $this->collect();

        $types = ActivityEvent::query()->orderBy('quinos_activity_log_id')->pluck('event_type')->all();
        $this->assertSame(['reprint_order', 'reprint_receipt', 'print_checker', 'print_guest_check'], $types);
        $reprint = ActivityEvent::query()->where('quinos_activity_log_id', 7001)->firstOrFail();
        $this->assertSame([1.0, 'Nasi Goreng'], [(float) $reprint->quantity, $reprint->item_description]);
        // A reprint request creates no kitchen record and no link.
        $this->assertSame(1, SourceLine::query()->count());
        $this->assertSame(1, LineLink::query()->count());
    }
}
