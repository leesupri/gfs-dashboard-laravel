<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 5A refinements: the four exception codes left open in Phase 4 (phase5a-integration-acceptance.md, section 14).
 * Each is evidence only: no preparation quantity is increased, no card is changed, and a missing void send never proves
 * the station was not told.
 */
class WorkflowCodesTest extends TestCase
{
    use KitchenQuinosFixture;

    private Station $hot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = Station::query()->create(['code' => 'HOT', 'name' => 'Station HOT', 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        StationPrinter::query()->create(['station_id' => $this->hot->id, 'quinos_printer_id' => 1, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => Carbon::now()->format('Y-m-d H:i:s'), 'created_by' => 1]);
        $this->collect();
    }

    private function check(): array
    {
        return app(WorkflowChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    /** Past the grace period with the collector running every 50 seconds (a jump would be a coverage gap, rightly not assessed). */
    private function settle(): void
    {
        $this->advance();
        $this->check();
    }

    private function advance(int $seconds = 400): void
    {
        $this->collect();
        for ($t = 0; $t < $seconds; $t += 50) {
            $this->collect(50);
        }
    }

    private function exceptions(string $code): Collection
    {
        return ExceptionCase::query()->where('code', $code)->get();
    }

    /** @return array<string, string> finding code => evidence class */
    private function findings(ExceptionCase $ex): array
    {
        return ExceptionFinding::query()->where('exception_id', $ex->id)->pluck('evidence_class', 'finding_code')->all();
    }

    private function work(int $quinosLine): WorkItem
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id'))
            ->where('station_key', '>', 0)->sole();
    }

    private function sendItem(int $bill, int $salesLine, int $order, int $line, float $qty, string $modifiers = ''): WorkItem
    {
        $this->bill($bill, 'T' . $bill);
        $this->salesLine($salesLine, $bill, 101, 'Nasi Goreng', $qty);
        $this->kitchenOrder($order, $bill, 'KITCHEN');
        $this->kitchenLine($line, $order, 'Nasi Goreng', $qty, 'KITCHEN', $modifiers !== '' ? ['modifiers' => $modifiers] : []);
        $this->collect();

        return $this->work($line);
    }

    public function test_the_catalogue_describes_the_four_codes_and_the_checker_owns_them(): void
    {
        foreach (['WF_QUANTITY_INCREASED', 'WF_MODIFIER_AMBIGUOUS', 'WF_MODIFIER_TRUNCATED', 'TXN_VOID_NOT_OBSERVED'] as $code) {
            $this->assertArrayHasKey($code, ExceptionCatalogue::CODES, $code);
            $this->assertArrayHasKey($code, ExceptionCatalogue::STEPS, $code);
            $this->assertContains($code, WorkflowChecker::CODES, $code);
            $this->assertContains($code, WorkflowChecker::SOURCE_CODES, $code . ' is Quinos evidence: suspended while collection is stale');
        }
        $this->assertSame('info', ExceptionCatalogue::CODES['TXN_VOID_NOT_OBSERVED'][2], 'a missing void send is information, never a failure');
    }

    // ── WF_QUANTITY_INCREASED ─────────────────────────────────────────────────────────

    public function test_a_quantity_rise_after_sending_is_an_exception_and_never_added_to_the_work(): void
    {
        $w = $this->sendItem(6001, 9601, 701, 801, 1);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9601)->update(['quantity' => 3]);
        $this->updateBill(6001, []);
        $this->settle();

        $ex = $this->exceptions('WF_QUANTITY_INCREASED')->sole();
        $this->assertSame(['QUANTITY_ROSE' => 'confirmed', 'NO_AUTOMATIC_INCREASE' => 'confirmed'], array_intersect_key($this->findings($ex), ['QUANTITY_ROSE' => 1, 'NO_AUTOMATIC_INCREASE' => 1]));
        $this->assertSame([1.0, 1.0], [(float) $ex->details['sent'], (float) $ex->details['sent_all_lines']]);
        $this->assertSame(2.0, (float) $ex->details['extra']);
        $w->refresh();
        $this->assertSame(1.0, (float) $w->qty_active_seen, 'the station quantity stays as sent');
        $this->assertSame(1.0, (float) SourceLine::query()->where('quinos_kitchen_order_line_id', 801)->value('quantity_sent'));
        $event = WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_quantity_exceeds_sent')->sole();
        $this->assertFalse($event->details['progress_changed']);

        // The bill returns to what was sent: the condition clears.
        $this->quinos()->table('tbl_sales_lines')->where('id', 9601)->update(['quantity' => 1]);
        $this->updateBill(6001, []);
        $this->settle();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
    }

    public function test_a_difference_already_present_at_the_first_reconciliation_is_not_a_rise(): void
    {
        $this->bill(6002, 'T6002');
        $this->salesLine(9602, 6002, 101, 'Nasi Goreng', 2);
        $this->kitchenOrder(702, 6002, 'KITCHEN');
        $this->kitchenLine(802, 702, 'Nasi Goreng', 1, 'KITCHEN');
        $this->settle();
        $this->assertCount(0, $this->exceptions('WF_QUANTITY_INCREASED'), 'a mismatch at send time is the matcher\'s concern, not an increase');
    }

    public function test_a_rise_covered_by_a_later_send_of_the_extra_portions_clears_once_both_sends_are_linked(): void
    {
        $this->sendItem(6003, 9603, 703, 803, 1);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9603)->update(['quantity' => 2]);
        $this->updateBill(6003, []);
        $this->settle();
        $ex = $this->exceptions('WF_QUANTITY_INCREASED')->sole();

        // The extra portion is sent. The matcher alone cannot tell which send is which (the link weakens: nothing confirmed, nothing raised anew);
        // once a supervisor confirms both links to the same sales line, the rise is covered: 2 ordered, 2 sent.
        $this->kitchenOrder(704, 6003, 'KITCHEN');
        $this->kitchenLine(804, 704, 'Nasi Goreng', 1, 'KITCHEN');
        $this->collect();
        $sales = \App\Models\Kitchen\SalesLineSnapshot::query()->where('quinos_sales_line_id', 9603)->value('id');
        foreach ([803, 804] as $q) {
            $line = SourceLine::query()->where('quinos_kitchen_order_line_id', $q)->value('id');
            \App\Models\Kitchen\LineLink::query()->where('source_line_id', $line)->delete();
            \App\Models\Kitchen\LineLink::query()->insert(['source_line_id' => $line, 'sales_line_snapshot_id' => $sales, 'link_kind' => 'item', 'state' => 'confirmed',
                'confidence' => 'high', 'pass' => 1, 'interchangeable' => false, 'quantity_matches' => true, 'criteria' => '[]', 'rule_version' => 1, 'reviewed_by' => 1, 'reviewed_at' => Carbon::now(),
                'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at, 'judged against every send linked to the sales line');
        $this->assertSame(2.0, (float) $ex->details['quinos_effective']);
    }

    // ── WF_MODIFIER_AMBIGUOUS / WF_MODIFIER_TRUNCATED ─────────────────────────────────

    public function test_a_voided_modifier_listed_twice_is_ambiguous_and_the_card_is_unchanged(): void
    {
        $this->bill(6010, 'T6010');
        $this->salesLine(9610, 6010, 101, 'Nasi Goreng', 1);
        $this->salesLine(9611, 6010, 201, 'Extra Telur', 1, ['parent_id' => 9610]);
        $this->salesLine(9612, 6010, 201, 'Extra Telur', 1, ['parent_id' => 9610]);
        $this->kitchenOrder(710, 6010, 'KITCHEN');
        $this->kitchenLine(810, 710, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => 'Extra Telur|Extra Telur']);
        $this->collect();
        $w = $this->work(810);

        $this->quinos()->table('tbl_sales_lines')->where('id', 9611)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->updateBill(6010, []);
        $this->settle();

        $ex = $this->exceptions('WF_MODIFIER_AMBIGUOUS')->sole();
        $this->assertSame('review', $ex->severity);
        $this->assertSame(['MODIFIER_VOIDED' => 'confirmed', 'MODIFIER_REPEATED' => 'uncertain'], array_intersect_key($this->findings($ex), ['MODIFIER_VOIDED' => 1, 'MODIFIER_REPEATED' => 1]));
        $this->assertSame(2, $ex->details['listed']);
        $w->refresh();
        $this->assertNull($w->cancel_notice, 'a modifier cancellation that cannot be placed changes no card');
        $this->assertSame(1.0, (float) $w->qty_active_seen);
        $this->assertCount(0, $this->exceptions('WF_MODIFIER_TRUNCATED'));

        // Both voided: no longer ambiguous (each listed modifier is cancelled).
        $this->quinos()->table('tbl_sales_lines')->where('id', 9612)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->updateBill(6010, []);
        $this->settle();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
    }

    public function test_a_voided_modifier_beyond_the_cut_kitchen_text_is_truncated_evidence_unavailable(): void
    {
        $text = implode('|', array_map(fn ($i) => sprintf('Tambahan Bumbu %02d', $i), range(1, 20)));
        $text = mb_substr($text, 0, 255);
        $this->assertSame(255, mb_strlen($text));
        $this->bill(6020, 'T6020');
        $this->salesLine(9620, 6020, 101, 'Nasi Goreng', 1);
        $this->salesLine(9621, 6020, 201, 'Tambahan Bumbu 01', 1, ['parent_id' => 9620]);
        $this->salesLine(9622, 6020, 201, 'Sambal Matah', 1, ['parent_id' => 9620]);
        $this->kitchenOrder(720, 6020, 'KITCHEN');
        $this->kitchenLine(820, 720, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => $text]);
        $this->collect();
        $w = $this->work(820);

        // A voided modifier that IS in the kept text raises nothing here (it follows its parent).
        $this->quinos()->table('tbl_sales_lines')->whereIn('id', [9621, 9622])->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->updateBill(6020, []);
        $this->settle();

        $ex = $this->exceptions('WF_MODIFIER_TRUNCATED')->sole();
        $this->assertSame('Sambal Matah', $ex->details['modifier']);
        $this->assertSame(['MODIFIER_VOIDED' => 'confirmed', 'MODIFIERS_TRUNCATED' => 'unavailable'], array_intersect_key($this->findings($ex), ['MODIFIER_VOIDED' => 1, 'MODIFIERS_TRUNCATED' => 1]));
        $this->assertNull($w->refresh()->cancel_notice);
        $this->assertCount(0, $this->exceptions('WF_MODIFIER_AMBIGUOUS'));
    }

    public function test_a_voided_modifier_missing_from_short_kitchen_text_is_not_called_truncated(): void
    {
        $this->bill(6030, 'T6030');
        $this->salesLine(9630, 6030, 101, 'Nasi Goreng', 1);
        $this->salesLine(9631, 6030, 201, 'Sambal Matah', 1, ['parent_id' => 9630]);
        $this->kitchenOrder(730, 6030, 'KITCHEN');
        $this->kitchenLine(830, 730, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => 'Tanpa Bawang']);
        $this->collect();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9631)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->updateBill(6030, []);
        $this->settle();
        $this->assertCount(0, $this->exceptions('WF_MODIFIER_TRUNCATED'), 'the text was not cut: nothing is inferred');
        $this->assertCount(0, $this->exceptions('WF_MODIFIER_AMBIGUOUS'));
    }

    // ── TXN_VOID_NOT_OBSERVED ─────────────────────────────────────────────────────────

    public function test_a_void_with_no_void_send_is_information_and_never_proves_the_station_was_not_told(): void
    {
        $w = $this->sendItem(6040, 9640, 740, 840, 2);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9640)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->salesLine(9641, 6040, 101, 'Nasi Goreng', -1, ['voidReason' => 'Changed']);
        $this->updateBill(6040, []);
        $this->collect();
        $this->check();
        $this->assertCount(0, $this->exceptions('TXN_VOID_NOT_OBSERVED'), 'not within the grace period');

        $this->advance();
        $this->check();
        $ex = $this->exceptions('TXN_VOID_NOT_OBSERVED')->sole();
        $this->assertSame('info', $ex->severity);
        $f = $this->findings($ex);
        $this->assertSame(['VOID_LINE_RECORDED' => 'confirmed', 'SENT_TO_KITCHEN' => 'confirmed', 'NO_VOID_SEND_COLLECTED' => 'unavailable'],
            array_intersect_key($f, ['VOID_LINE_RECORDED' => 1, 'SENT_TO_KITCHEN' => 1, 'NO_VOID_SEND_COLLECTED' => 1]));
        $summary = (string) ExceptionFinding::query()->where('exception_id', $ex->id)->where('finding_code', 'NO_VOID_SEND_COLLECTED')->value('summary');
        $this->assertStringContainsString('does NOT show that the station was not told', $summary);
        $this->assertStringContainsString('taken from voidQuantity', $summary);
        // The cancellation itself still comes from voidQuantity, exactly once.
        $this->assertSame(1.0, (float) WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_cancelled')->sole()->quantity);
        $this->assertSame(1.0, (float) $w->refresh()->qty_active_seen);

        // The void send arrives late: the condition clears.
        $this->kitchenOrder(741, 6040, 'KITCHEN');
        $this->kitchenLine(841, 741, 'Nasi Goreng', -1, 'KITCHEN');
        $this->collect();
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
        $this->assertSame(1, WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_cancelled')->count(), 'never counted twice');
    }

    public function test_a_void_of_an_item_never_sent_to_the_kitchen_raises_nothing(): void
    {
        $this->bill(6050, 'T6050');
        $this->salesLine(9650, 6050, 101, 'Nasi Goreng', 1, ['voidQuantity' => 1]);
        $this->salesLine(9651, 6050, 101, 'Nasi Goreng', -1);
        $this->updateBill(6050, []);
        $this->settle();
        $this->assertCount(0, $this->exceptions('TXN_VOID_NOT_OBSERVED'), 'no void send is expected for an item never sent');
    }

    public function test_a_void_with_its_void_send_raises_nothing(): void
    {
        $this->sendItem(6060, 9660, 760, 860, 1);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9660)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->salesLine(9661, 6060, 101, 'Nasi Goreng', -1, ['voidReason' => 'Changed']);
        $this->kitchenOrder(761, 6060, 'KITCHEN');
        $this->kitchenLine(861, 761, 'Nasi Goreng', -1, 'KITCHEN');
        $this->updateBill(6060, []);
        $this->settle();
        $this->assertCount(0, $this->exceptions('TXN_VOID_NOT_OBSERVED'));
    }

    public function test_a_void_inside_a_coverage_gap_is_not_assessed(): void
    {
        $this->sendItem(6080, 9680, 780, 880, 1);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9680)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->salesLine(9681, 6080, 101, 'Nasi Goreng', -1, ['voidReason' => 'Changed']);
        $this->updateBill(6080, []);
        $this->collect();
        $this->tick(900);   // the collector stopped: kitchen lines were not monitored through the grace period
        $this->advance();
        $this->check();
        $this->assertCount(0, $this->exceptions('TXN_VOID_NOT_OBSERVED'), 'a void send in the gap could have been missed: cannot be assessed');
    }

    public function test_the_source_codes_are_suspended_while_collection_is_stale(): void
    {
        $this->sendItem(6070, 9670, 770, 870, 1);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9670)->update(['voidQuantity' => 1, 'voidReason' => 'Changed', 'voidTime' => Carbon::now()->format('Y-m-d H:i:s')]);
        $this->salesLine(9671, 6070, 101, 'Nasi Goreng', -1, ['voidReason' => 'Changed']);
        $this->updateBill(6070, []);
        $this->advance();   // the grace period is fully covered
        $this->tick(3600);  // then no collection for an hour: the evidence is stale
        $this->assertTrue(WorkflowChecker::sourceStale(Carbon::now()->format('Y-m-d H:i:s')));
        $this->check();
        $this->assertCount(0, $this->exceptions('TXN_VOID_NOT_OBSERVED'), 'no new source finding on stale evidence');
        $this->collect();
        $this->advance(100);
        $this->check();
        $this->assertCount(1, $this->exceptions('TXN_VOID_NOT_OBSERVED'), 'raised once collection is current again');
    }
}
