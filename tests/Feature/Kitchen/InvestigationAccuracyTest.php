<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.2F Part 2 (phase6c2f-implementation.md): investigation accuracy.
 *
 *  - a duplicate kitchen record needs positive evidence: a twin of the same quantity sent close together, with no logged
 *    transfer, void or reprint explaining it. Zero sales lines of the item, or records hours apart, are not a duplicate;
 *  - a line read outside coverage is reassessed only as a possible unlogged move, and only when the historical evidence
 *    is complete (kitchen stream read past it, records read before Quinos cleanup); never as a missing record;
 *  - nothing is linked or confirmed by guessing.
 */
class InvestigationAccuracyTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run($this->now());
    }

    private function pastGrace(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
    }

    private function open(string $code, ?int $bill = null)
    {
        return ExceptionCase::query()->where('code', $code)->whereNull('condition_cleared_at')
            ->when($bill !== null, fn ($q) => $q->where('quinos_sales_id', $bill))->get();
    }

    private function at(int $seconds): string
    {
        return Carbon::now()->addSeconds($seconds)->format('Y-m-d H:i:s');
    }

    // ── Duplicates need positive evidence ────────────────────────────────────────────

    public function test_records_without_any_sales_line_of_the_item_are_not_a_duplicate(): void
    {
        // Bill 185729 shape: two sends of an item the bill has no sales line of, and a void before saving.
        $this->bill(5001);
        $this->salesLine(9001, 5001, 102, 'Es Teh');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Take Away Food', 2);
        $this->collect();
        $this->tick(800);
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Take Away Food', 2);
        $this->activity(7001, 'Void before done 2 Take Away Food', 5001, 'POS-1', $this->at(-20));
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $this->assertCount(0, $this->open('TXN_DUPLICATE_KITCHEN_RECORD'));
        $this->assertGreaterThanOrEqual(1, $r['skipped']['surplus_without_sales_line'] ?? 0);
        $this->assertSame(['unlinked', 'unlinked'], SourceLine::query()->whereIn('quinos_kitchen_order_line_id', [401, 402])
            ->orderBy('id')->pluck('match_status')->all(), 'the records stay unlinked: they are reported one by one');
        $this->assertSame(0, LineLink::query()->count() - LineLink::query()->whereHas('salesLine', fn ($q) => $q->where('quinos_sales_line_id', 9001))->count(),
            'nothing is linked to a line of another item');
    }

    public function test_records_hours_apart_are_not_a_duplicate(): void
    {
        // Bill 183828 shape: one record in the morning, one in the afternoon, a single sales line.
        $early = Carbon::now()->subHours(4)->format('Y-m-d H:i:s');
        $this->bill(5001, 'HALL A1', ['created' => $early]);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 1, ['created' => $early]);
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['created' => $early]);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['created' => $early]);
        $this->collect();
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $this->assertCount(0, $this->open('TXN_DUPLICATE_KITCHEN_RECORD'));
        $this->assertGreaterThanOrEqual(1, $r['skipped']['surplus_not_duplicate_like'] ?? 0);
    }

    public function test_a_surplus_explained_by_a_void_before_saving_is_not_a_duplicate(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenLine(402, 301, 'Nasi Goreng');
        $this->activity(7001, 'Void before done 1 Nasi Goreng', 5001, 'POS-1', $this->at(20));
        $this->collect();
        $this->pastGrace();
        $r = $this->check();

        $this->assertCount(0, $this->open('TXN_DUPLICATE_KITCHEN_RECORD'));
        $this->assertGreaterThanOrEqual(1, $r['skipped']['surplus_explained'] ?? 0);
    }

    public function test_a_surplus_explained_by_a_transfer_off_the_bill_is_not_a_duplicate(): void
    {
        // Bill 186135 shape: two records in one send, one of the items transferred to another bill later.
        $this->bill(5001);
        $this->bill(5002, 'HALL B2');
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenLine(402, 301, 'Nasi Goreng');
        $this->collect();
        $this->tick(60);
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->activity(7001, 'Transfer 1  Nasi Goreng to  SalesID 5002 from  SalesID 5001', 5001);
        $this->collect();
        $this->pastGrace();
        $this->check();

        $this->assertCount(0, $this->open('TXN_DUPLICATE_KITCHEN_RECORD'));
    }

    public function test_a_twin_sent_within_the_window_is_a_duplicate_with_its_evidence(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->tick(40);
        $this->kitchenOrder(302, 5001);
        $this->kitchenLine(402, 302, 'Nasi Goreng');
        $this->collect();
        $this->pastGrace();
        $this->check();

        $ex = $this->open('TXN_DUPLICATE_KITCHEN_RECORD')->sole();
        $this->assertSame(2, (int) $ex->details['duplicate_rule']);
        $this->assertNotEmpty($ex->details['duplicate_pairs']);
        $finding = $ex->findings()->where('finding_code', 'DUPLICATE_EVIDENCE')->sole();
        $this->assertStringContainsString('No transfer off the bill, void or reprint', $finding->summary);
    }

    public function test_a_duplicate_later_explained_by_the_log_is_cleared_with_its_reason_and_history_kept(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->kitchenLine(402, 301, 'Nasi Goreng');
        $sentAt = $this->now();
        $this->collect();
        $this->pastGrace();
        $this->check();
        $ex = $this->open('TXN_DUPLICATE_KITCHEN_RECORD')->sole();

        // The void was saved at the terminal at the time of the send, but read only now.
        $this->activity(7001, 'Void before done 1 Nasi Goreng', 5001, 'POS-1', Carbon::parse($sentAt)->addSeconds(15)->format('Y-m-d H:i:s'));
        $this->collect();
        $this->collect(30);
        $this->check();

        $ex->refresh();
        $this->assertSame('auto_cleared', $ex->status);
        $event = ExceptionEvent::query()->where('exception_id', $ex->id)->where('event', 'auto_cleared')->sole();
        $this->assertStringContainsString('Reassessed (a duplicate needs positive evidence)', $event->reason);
        $this->assertStringContainsString('original finding and its evidence are kept', $event->reason);
        $this->assertGreaterThan(0, $ex->findings()->count(), 'the original findings are kept');
    }

    // ── Conservative historical reassessment ─────────────────────────────────────────

    /** Bill 186076 → 186078 shape: the line and the record sent under the other bill are read once, then collection stops. */
    private function readOnceThenGap(bool $laterRecord = true): void
    {
        $this->collect();
        $this->collect(60);
        $this->bill(5001, 'HALL A1');
        $this->bill(5002, 'HALL B2', ['closed' => 1]);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->tick(5);
        $this->kitchenOrder(7002, 5002, 'KITCHEN', ['tableName' => 'HALL B2']);
        $this->kitchenLine(8002, 7002, 'Nasi Goreng');   // sent under the other bill, which has no such line
        $this->collect(5);
        $this->tick(3 * 3600);                           // no cycle at all: the grace period is not covered
        if ($laterRecord) {
            $this->bill(5003);
            $this->salesLine(9003, 5003, 102, 'Es Teh');
            $this->kitchenOrder(7003, 5003, 'BAR');
            $this->kitchenLine(8003, 7003, 'Es Teh', 1, 'BAR');
        }
        $this->collect(0);
        $this->pastGrace();
    }

    public function test_a_line_read_once_before_a_gap_is_reassessed_as_a_possible_move_never_a_missing_record(): void
    {
        $this->readOnceThenGap();
        $r = $this->check();

        $this->assertSame(1, $r['skipped']['historical_move_candidate'] ?? 0);
        $ex = $this->open('TXN_UNLOGGED_MOVE_CANDIDATE', 5001)->sole();
        $this->assertSame(5002, (int) $ex->details['other_bill']);
        $this->assertSame([8002], $ex->details['kitchen_lines']);
        $this->assertSame('kitchen_record_terminal_unknown', $ex->details['historical']['clock_basis']);
        $this->assertSame([], $ex->details['historical']['competing_sales_lines']);
        $this->assertSame(1, $ex->findings()->where('finding_code', 'HISTORICAL_ASSESSMENT')->count());
        $this->assertCount(0, $this->open('TXN_EXPECTED_NOT_OBSERVED'));
        $this->assertCount(0, $this->open('TXN_KITCHEN_LINE_UNLINKED'), 'the record is part of the move candidate, not reported twice');
        $this->assertSame('unlinked', SourceLine::query()->where('quinos_kitchen_order_line_id', 8002)->value('match_status'), 'nothing is linked by guessing');

        // The bill page tells the same story as the check: a possible move, with its reference, never a missing record.
        $staff = $this->kitchenStaff(['kitchen.investigation.view']);
        $html = $this->actingAsStaff($staff)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('Sales line 9001 (Nasi Goreng): no kitchen record is linked. Kitchen line 8002 on bill 5002 may be this line, moved without a transfer record (KEX-'
            . str_pad((string) $ex->id, 6, '0', STR_PAD_LEFT) . ', Open, for a supervisor to decide)', $html);
        $this->assertStringNotContainsString('Sales line 9001 (Nasi Goreng): expected kitchen record not observed', $html);
        $this->assertStringNotContainsString('Sales line 9001 (Nasi Goreng): probable missing kitchen record', $html);
    }

    public function test_no_reassessment_until_the_kitchen_records_have_been_read_past_the_line(): void
    {
        $this->readOnceThenGap(false);   // nothing later was sent: the stream may not be complete for it
        $r = $this->check();

        $this->assertSame(0, $r['skipped']['historical_move_candidate'] ?? 0);
        $this->assertCount(0, $this->open('TXN_UNLOGGED_MOVE_CANDIDATE'));
        $this->assertCount(0, $this->open('TXN_EXPECTED_NOT_OBSERVED'), 'never a missing record outside coverage');
    }

    public function test_no_reassessment_when_the_records_were_read_after_the_quinos_cleanup_window(): void
    {
        $this->readOnceThenGap();
        config(['kitchen.integrity.cleanup_days' => 0]);   // every read counts as too late to show what else existed
        $r = $this->check();

        $this->assertSame(0, $r['skipped']['historical_move_candidate'] ?? 0);
        $this->assertCount(0, $this->open('TXN_UNLOGGED_MOVE_CANDIDATE'));
        $this->assertCount(0, $this->open('TXN_EXPECTED_NOT_OBSERVED'));
    }

    public function test_competing_sales_lines_of_the_same_item_and_quantity_are_named(): void
    {
        $this->collect();
        $this->collect(60);
        $this->bill(5001, 'HALL A1');
        $this->bill(5004, 'HALL A4');
        $this->bill(5002, 'HALL B2', ['closed' => 1]);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9004, 5004, 101, 'Nasi Goreng');   // another table ordered the same item at the same time
        $this->tick(5);
        $this->kitchenOrder(7002, 5002, 'KITCHEN', ['tableName' => 'HALL B2']);
        $this->kitchenLine(8002, 7002, 'Nasi Goreng');
        $this->collect(5);
        $this->tick(3 * 3600);
        $this->bill(5003);
        $this->salesLine(9003, 5003, 102, 'Es Teh');
        $this->kitchenOrder(7003, 5003, 'BAR');
        $this->kitchenLine(8003, 7003, 'Es Teh', 1, 'BAR');
        $this->collect(0);
        $this->pastGrace();
        $this->check();

        $ex = $this->open('TXN_UNLOGGED_MOVE_CANDIDATE', 5001)->sole();
        $this->assertSame([9004], $ex->details['historical']['competing_sales_lines'], 'the record could belong to either line');
        $this->assertSame('unlinked', SourceLine::query()->where('quinos_kitchen_order_line_id', 8002)->value('match_status'));
    }

    public function test_repeated_checks_keep_one_historical_finding(): void
    {
        $this->readOnceThenGap();
        $this->check();
        $this->collect(30);
        $this->check();

        $ex = $this->open('TXN_UNLOGGED_MOVE_CANDIDATE', 5001)->sole();
        $this->assertSame(1, $ex->findings()->where('finding_code', 'HISTORICAL_ASSESSMENT')->count());
    }
}
