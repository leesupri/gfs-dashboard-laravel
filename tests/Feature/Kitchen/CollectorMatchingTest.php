<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\MatchGroup;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Services\Kitchen\Reports\ShadowComparison;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Collector + matching on synthetic Quinos data: normal orders, missing kitchen records,
 * several preparation stations, duplicate items, modifiers and instructions, cancellations.
 */
class CollectorMatchingTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();   // first cycle: watermarks start at the current end (0 here)
    }

    private function link(int $kitchenLineId): ?LineLink
    {
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', $kitchenLineId)->firstOrFail();

        return LineLink::query()->where('source_line_id', $k->id)->whereIn('link_kind', ['item', 'void', 'remark'])->first();
    }

    private function salesSnapshot(int $id): SalesLineSnapshot
    {
        return SalesLineSnapshot::query()->where('quinos_sales_line_id', $id)->firstOrFail();
    }

    public function test_normal_order_is_collected_routed_and_linked_with_high_confidence(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->tick(3);
        $this->kitchenOrder(301, 5001, 'KITCHEN');
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();

        $order = SourceOrder::query()->where('quinos_kitchen_order_id', 301)->firstOrFail();
        $this->assertSame(5001, (int) $order->quinos_sales_id_at_send);
        $line = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail();
        $this->assertSame('exact', $line->routing_status);
        $this->assertSame([1], $line->routing_printer_ids);
        $this->assertSame('linked', $line->match_status);

        $s = $this->salesSnapshot(9001);
        $this->assertSame([1], $s->kds_printer_ids);
        $this->assertSame('snapshot_at_send', $s->routing_basis);

        $link = $this->link(401);
        $this->assertSame($s->id, (int) $link->sales_line_snapshot_id);
        $this->assertSame('high', $link->confidence);
        $this->assertSame(1, (int) $link->pass);
        $this->assertFalse($link->interchangeable);
        $this->assertSame(['same_bill', 'same_description'], $link->criteria['held']);
        $this->assertSame(3, (int) $link->time_delta_seconds);

        $this->assertNotNull(BillSnapshot::query()->where('quinos_sales_id', 5001)->first());
        $this->assertSame(401, (int) CollectorState::query()->find('kitchen_lines')->watermark_id);
        $this->assertSame(1, CoveragePeriod::query()->where('stream', 'kitchen_lines')->whereNull('covered_to')->count());
    }

    public function test_a_second_cycle_changes_nothing_when_quinos_did_not_change(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $counts = fn () => [SourceLine::query()->count(), SalesLineSnapshot::query()->count(), LineLink::query()->count(),
            SalesLineHistory::query()->count()];
        $before = $counts();

        $this->collect();
        $this->collect();

        $this->assertSame($before, $counts());
    }

    public function test_missing_kitchen_record_is_reported_only_after_the_grace_period(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');           // Kitchen Display-eligible, never sent
        $this->salesLine(9002, 5001, 104, 'Air Mineral');           // paper printer only: not eligible
        $this->collect();

        $report = fn () => (new ShadowComparison(300, 300))->report('2026-12-20 00:00:00', '2026-12-20 23:59:59');
        $r = $report();
        $this->assertSame(1, $r['sales_lines']['eligible']);
        $this->assertSame(1, $r['sales_lines']['within_grace']);
        $this->assertSame(0, $r['sales_lines']['not_linked']);

        foreach (range(1, 4) as $i) {
            $this->collect(90);   // stay covered (gaps under 300 s) past the grace period
        }
        $r = $report();
        $this->assertSame(1, $r['sales_lines']['not_linked']);
        $this->assertSame(9001, $r['examples_not_linked'][0]['sales_line']);
        $this->assertSame([], $this->salesSnapshot(9002)->kds_printer_ids);
    }

    public function test_a_missing_line_outside_coverage_is_not_counted_as_missing(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        CoveragePeriod::query()->delete();   // as if the collector had not been watching then

        $this->collect(400);
        $r = (new ShadowComparison(300, 300))->report('2026-12-20 00:00:00', '2026-12-20 23:59:59');
        $this->assertSame(0, $r['sales_lines']['not_linked']);
        $this->assertSame(1, $r['sales_lines']['not_linked_outside_coverage']);
    }

    public function test_item_on_two_preparation_stations(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 103, 'Mixed Platter');
        $this->kitchenOrder(301, 5001, 'KITCHENBAR');
        $this->kitchenLine(401, 301, 'Mixed Platter', 1, 'KITCHENBAR');   // Quinos concatenates the names
        $this->collect();

        $line = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail();
        $this->assertSame('exact', $line->routing_status);
        $this->assertSame([1, 2], $line->routing_printer_ids);
        $this->assertSame([1, 2], $this->salesSnapshot(9001)->kds_printer_ids);
        $this->assertSame('high', $this->link(401)->confidence);
    }

    public function test_duplicate_items_with_equal_counts_are_matched_and_marked_interchangeable(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenLine(402, 301, 'Nasi Goreng');
        $this->collect();

        $group = MatchGroup::query()->where('quinos_sales_id', 5001)->firstOrFail();
        $this->assertSame('matched', $group->outcome);
        $this->assertSame(2, (int) $group->sales_line_count);
        $this->assertSame(2, (int) $group->kitchen_line_count);
        foreach ([401, 402] as $k) {
            $link = $this->link($k);
            $this->assertSame('high', $link->confidence);
            $this->assertTrue($link->interchangeable);
            $this->assertSame((int) $group->id, (int) $link->match_group_id);
        }
        $this->assertNotSame($this->link(401)->sales_line_snapshot_id, $this->link(402)->sales_line_snapshot_id);
    }

    public function test_duplicate_items_with_a_kitchen_record_short_get_low_confidence(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();

        $this->assertSame('short', MatchGroup::query()->where('quinos_sales_id', 5001)->value('outcome'));
        $link = $this->link(401);
        $this->assertSame('low', $link->confidence);
        $this->assertTrue($link->interchangeable);
        $this->assertContains('group_short', $link->criteria['notes']);
    }

    public function test_pairs_are_assigned_closest_first_within_a_group(): void
    {
        // An early kitchen line whose sales line later moved away must not take the sales line
        // that a later kitchen line matches to the second (seen on the local copy, bill 184901).
        $this->bill(5001);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 2);
        $this->tick(760);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->tick(2);
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Nasi Goreng');
        $this->collect();

        $this->assertSame($this->salesSnapshot(9001)->id, (int) $this->link(402)->sales_line_snapshot_id);
        $this->assertNull($this->link(401));
    }

    public function test_supervisor_decisions_are_never_overwritten(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        $link = $this->link(401);
        $link->forceFill(['state' => 'rejected'])->save();
        $rejected = (int) $link->sales_line_snapshot_id;

        $this->updateBill(5001, ['pax' => 3]);   // forces matching for the bill again
        $this->collect();

        $this->assertSame('rejected', LineLink::query()->find($link->id)->state);
        $new = LineLink::query()->where('source_line_id', $link->source_line_id)->where('state', 'auto')->first();
        $this->assertNotNull($new);
        $this->assertNotSame($rejected, (int) $new->sales_line_snapshot_id);
    }

    public function test_modifiers_are_linked_through_the_modifiers_text(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 201, 'Extra Telur', 1, ['parent_id' => 9001]);
        $this->salesLine(9003, 5001, 202, 'Tanpa Bawang', 1, ['parent_id' => 9001]);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => 'Extra Telur|Tanpa Bawang']);
        $this->collect();

        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->firstOrFail();
        $mods = LineLink::query()->where('source_line_id', $k->id)->where('link_kind', 'modifier')->get();
        $this->assertCount(2, $mods);
        $this->assertEqualsCanonicalizing([$this->salesSnapshot(9002)->id, $this->salesSnapshot(9003)->id],
            $mods->pluck('sales_line_snapshot_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['high'], $mods->pluck('confidence')->unique()->values()->all());
    }

    public function test_instruction_lines_and_remarks_are_linked(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 1, ['remark' => 'Tidak pedas']);
        $this->salesLine(9002, 5001, 0, 'Saus dipisah', 1, ['type' => 4, 'item_id' => null]);   // instruction line
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenLine(402, 301, 'Tidak pedas');
        $this->kitchenLine(403, 301, 'Saus dipisah');
        $this->collect();

        $this->assertSame('item', $this->link(401)->link_kind);
        $remark = $this->link(402);
        $this->assertSame('remark', $remark->link_kind);
        $this->assertSame($this->salesSnapshot(9001)->id, (int) $remark->sales_line_snapshot_id);
        $this->assertSame($this->salesSnapshot(9002)->id, (int) $this->link(403)->sales_line_snapshot_id);
    }

    public function test_full_cancellation_after_sending_is_recorded_and_linked_as_a_void(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();

        // Quinos voids a saved line: voidQuantity on the original, a negative line, a negative kitchen line.
        $this->tick(60);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['voidQuantity' => 1, 'voidReason' => 'Salah input']);
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng', -1, ['voidReason' => 'Salah input']);
        $this->updateBill(5001, []);
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Nasi Goreng', -1);
        $this->collect();

        $original = $this->salesSnapshot(9001);
        $this->assertSame(0.0, $original->effectiveQuantity());
        $this->assertSame('1', SalesLineHistory::query()->where('sales_line_snapshot_id', $original->id)->where('field', 'void_quantity')->value('new_value'));
        $void = $this->link(402);
        $this->assertSame('void', $void->link_kind);
        $this->assertSame($this->salesSnapshot(9002)->id, (int) $void->sales_line_snapshot_id);
        $this->assertSame('high', $this->link(401)->confidence);   // the original send stays linked
    }

    public function test_partial_cancellation(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 3);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 3);
        $this->collect();

        $this->tick(30);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['voidQuantity' => 1]);
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng', -1);
        $this->updateBill(5001, []);
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Nasi Goreng', -1);
        $this->collect();

        $this->assertSame(2.0, $this->salesSnapshot(9001)->effectiveQuantity());
        $this->assertTrue($this->link(401)->quantity_matches);
        $this->assertSame('void', $this->link(402)->link_kind);
    }

    public function test_only_select_statements_reach_quinos(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $quinos = DB::connection('reports_mysql');
        $quinos->enableQueryLog();
        $this->collect();
        $this->collect(60);

        $sql = array_column($quinos->getQueryLog(), 'query');
        $this->assertNotEmpty($sql);
        foreach ($sql as $q) {
            $this->assertMatchesRegularExpression('/^\s*SELECT\s/i', $q);
            $this->assertDoesNotMatchRegularExpression('/\b(image|pin|loginCard|attendanceCard)\b|\*/i', $q);
        }
        $this->assertSame(1, $quinos->table('tbl_sales_lines')->count());
        $this->assertSame(1, (int) $quinos->table('tbl_sales')->where('id', 5001)->value('version'));
    }

    public function test_latin1_bytes_from_quinos_are_stored_as_utf8(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, "Cr\xE8me Br\xFBl\xE9e");   // Windows-1252 bytes, as a latin1 table returns them
        $this->collect();

        $this->assertSame('Crème Brûlée', $this->salesSnapshot(9001)->description);
    }
}
