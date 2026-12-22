<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Investigation\OrderSearch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Order Investigation: search over local snapshots only, and the bill report built from them —
 * original/current identity, multiple sends, voids, reprints, removed records and evidence classes.
 */
class OrderInvestigationTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private StaffUser $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->tech = $this->kitchenStaff(['kitchen.investigation.view'], 'Tech');
    }

    private function search(array $f): array
    {
        return app(OrderSearch::class)->search($f + ['from' => '2026-12-20', 'to' => '2026-12-20']);
    }

    private function ids(array $f): array
    {
        return collect($this->search($f)['results']->items())->pluck('sales_id')->sort()->values()->all();
    }

    private function report(int $salesId): array
    {
        return app(OrderInvestigation::class)->build($salesId);
    }

    private function sent(int $bill, string $table, int $line, int $order, int $kLine, string $item = 'Nasi Goreng', int $itemId = 101): void
    {
        $this->bill($bill, $table, ['invoice_id' => $bill + 100000]);
        $this->salesLine($line, $bill, $itemId, $item);
        $this->kitchenOrder($order, $bill, 'KITCHEN', ['tableName' => $table]);
        $this->kitchenLine($kLine, $order, $item, 1, 'KITCHEN', ['sentBy' => 'Reza']);
    }

    public function test_search_by_every_reference_type(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->sent(5002, 'HALL A2', 9002, 302, 402, 'Es Teh', 102);
        $this->collect();
        $ex = ExceptionCase::query()->create(['reference' => 'pending', 'origin' => 'manual', 'check_type' => 'incident', 'code' => 'INCIDENT',
            'severity' => 'medium', 'fingerprint' => 'INCIDENT|x', 'title' => 'Missing ticket', 'status' => 'open', 'quinos_sales_id' => 5002,
            'first_observed_at' => now(), 'last_observed_at' => now()]);
        $ex->forceFill(['reference' => \App\Services\Kitchen\Exceptions\ExceptionRecorder::reference($ex)])->save();

        foreach ([['sales_id', '5001', 5001], ['invoice', '105002', 5002], ['order_no', '302', 5002], ['kitchen_order', '301', 5001],
            ['kitchen_line', '402', 5002], ['sales_line', '9001', 5001], ['exception', $ex->reference, 5002], ['exception', strtolower('KIN-' . $ex->id), 5002]] as [$type, $ref, $bill]) {
            $this->assertSame([$bill], $this->ids(['ref_type' => $type, 'ref' => $ref, 'from' => null, 'to' => null]), "$type $ref");
        }
        $unknown = $this->search(['ref_type' => 'sales_id', 'ref' => '7777'])['results']->items();
        $this->assertSame([7777, null], [$unknown[0]['sales_id'], $unknown[0]['bill']], 'a bill never observed is still offered, as outside coverage');
        $this->assertSame([], $this->ids(['ref_type' => 'kitchen_order', 'ref' => '7777']));
        $this->expectException(ValidationException::class);
        $this->search(['ref_type' => 'kitchen_line', 'ref' => 'abc']);
    }

    public function test_search_by_table_item_terminal_and_employee_within_a_date_range(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->sent(5002, 'Balkon B05', 9002, 302, 402, 'Es Teh', 102);
        $this->collect();

        $this->assertSame([5002], $this->ids(['table' => 'balkon b05']));
        $this->assertSame([5001], $this->ids(['item' => 'goreng']));
        $this->assertSame([5001, 5002], $this->ids(['terminal' => 'POS-1']));
        $this->assertSame([5001, 5002], $this->ids(['employee' => 'rez']));
        $this->assertSame([5001, 5002], $this->ids(['employee' => '7']));
        $this->assertSame([5002], $this->ids(['employee' => 'Reza', 'item' => 'teh']), 'filters intersect');
        $this->assertSame([], $this->ids(['item' => 'goreng', 'from' => '2026-12-21', 'to' => '2026-12-21']));
        $this->assertSame([], $this->ids(['item' => '%']), 'wildcards are literal');
    }

    public function test_search_range_is_bounded(): void
    {
        $this->expectException(ValidationException::class);
        $this->search(['item' => 'x', 'from' => '2026-10-01', 'to' => '2026-12-20']);
    }

    public function test_search_page_rejects_an_unbounded_range_and_never_queries_quinos(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->collect();
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = true;
        });
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation', ['item' => 'Nasi', 'from' => '2025-01-01', 'to' => '2026-12-20']))
            ->assertSessionHasErrors('from');
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation', ['item' => 'Nasi', 'from' => '2026-12-20', 'to' => '2026-12-20']))
            ->assertOk()->assertSee('5001');
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee('Bill identity');
        $this->assertSame(['mysql'], array_keys($connections));
    }

    public function test_original_and_current_bill_after_a_transfer(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->bill(5002, 'HALL B1');
        $this->collect();
        $this->tick(60);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['sales_id' => 5002, 'arRemark' => 'TRNS FROM HALL A1']);
        $this->activity(7001, 'Transfer 1  Nasi Goreng to  SalesID 5002 from  SalesID 5001', 5001);
        $this->updateBill(5001, ['closed' => 1]);
        $this->updateBill(5002, []);
        $this->collect();

        $this->assertSame([5001, 5002], $this->ids(['ref_type' => 'sales_line', 'ref' => '9001', 'from' => null, 'to' => null]), 'original and current bill');
        $r = $this->report(5002);
        $this->assertEqualsCanonicalizing([5001, 5002], $r['bill_ids']);
        $current = collect($r['identity'])->firstWhere('sales_id', 5002);
        $original = collect($r['identity'])->firstWhere('sales_id', 5001);
        $this->assertSame(['requested', 'related'], [$current['role'], $original['role']]);
        $this->assertStringContainsString('first observed on another bill', $current['current']);
        $this->assertStringContainsString('now on another bill', $original['original']);
        $this->assertNotEmpty(collect($r['movements'])->where('kind', 'Transfer (activity log)')->all());
        $this->assertSame([], collect($r['movements'])->where('kind', 'Uncertain movement (possible merge)')->all(), 'a recorded transfer explains the line move');
        $item = collect($r['items'])->first(fn ($i) => $i['line']->quinos_sales_line_id === 9001);
        $this->assertNotNull($item, 'the moved line is listed once');
        $this->assertSame([], collect($r['findings'])->filter(fn ($f) => str_contains($f['summary'], 'not observed'))->all(), 'the kitchen link survives the move');
    }

    public function test_multiple_sends_are_listed_as_separate_kitchen_orders(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->collect();
        $this->tick(120);
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        $this->kitchenOrder(302, 5001, 'BAR');
        $this->kitchenLine(402, 302, 'Es Teh', 1, 'BAR');
        $this->updateBill(5001, []);
        $this->collect();

        $r = $this->report(5001);
        $this->assertCount(2, $r['kitchen']);
        $this->assertSame(2, $r['line_count']);
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee('Kitchen records')->assertSee('302');
    }

    public function test_partial_and_full_voids_appear_in_cancellation_history(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 3);
        $this->salesLine(9003, 5001, 102, 'Es Teh');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 3);
        $this->collect();
        $this->tick(30);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['voidQuantity' => 1, 'voidReason' => 'Tamu batal']);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9003)->update(['voidQuantity' => 1, 'voidReason' => 'Salah input']);
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng', -1, ['voidReason' => 'Tamu batal']);
        $this->updateBill(5001, []);
        $this->collect();

        $kinds = collect($this->report(5001)['cancellations'])->pluck('kind')->all();
        $this->assertContains('Partial void', $kinds);
        $this->assertContains('Full void', $kinds);
        $this->assertContains('Void line (negative quantity)', $kinds);
        $findings = collect($this->report(5001)['findings'])->pluck('summary')->implode("\n");
        $this->assertStringContainsString('fully voided; no kitchen record expected', $findings);
    }

    public function test_reprint_is_a_request_whose_result_is_not_observable(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->activity(7001, 'Reprint order 1 Nasi Goreng', 5001);
        $this->collect();

        $prints = $this->report(5001)['prints'];
        $this->assertCount(1, $prints);
        $this->assertSame('confirmed', $prints[0]['evidence']['class'], 'the request is confirmed');
        $this->assertStringContainsString('Result: Not observable', $prints[0]['evidence']['note']);
        $paper = collect($this->report(5001)['findings'])->firstWhere('rule', 'PAPER_NOT_OBSERVABLE@1');
        $this->assertSame('unavailable', $paper['class']);
        $this->assertStringContainsString('never proof that paper printed', $paper['summary']);
    }

    public function test_every_finding_has_a_source_and_an_observation_time(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->salesLine(9002, 5001, 101, 'Nasi Goreng');
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        foreach ($this->report(5001)['findings'] as $f) {
            $this->assertNotEmpty($f['source'], $f['summary']);
            $this->assertNotEmpty($f['observed_at'], $f['summary']);
            $this->assertContains($f['class'], ['confirmed', 'inferred', 'uncertain', 'outside_coverage', 'unavailable']);
        }
    }

    public function test_records_removed_from_quinos_are_shown_from_the_local_copy(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        $this->collect();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9002)->delete();
        $this->updateBill(5001, []);
        $this->collect();

        $item = collect($this->report(5001)['items'])->first(fn ($i) => $i['line']->quinos_sales_line_id === 9002);
        $this->assertSame('removed', $item['line']->presence);
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee('local copy kept');
    }

    public function test_a_line_from_before_coverage_is_outside_coverage_not_missing(): void
    {
        // The line existed before the collector's first kitchen-line read after a long outage.
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $this->tick(1200);   // longer than the coverage lag: coverage breaks
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        $r = $this->report(5001);
        $classes = collect($r['findings'])->pluck('class')->all();
        $this->assertContains('outside_coverage', $classes);
        $this->assertNotSame('covered', $r['coverage']['state']);

        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame(0, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count());
    }

    public function test_a_backfilled_line_without_a_kitchen_record_is_outside_coverage_not_missing(): void
    {
        // A line saved two days before monitoring began (a development backfill): first seen now, but the
        // routing in force when it was saved is unknown. The page must agree with the integrity check.
        $old = Carbon::now()->subDays(2)->format('Y-m-d H:i:s');
        $this->bill(5001, 'HALL A1', ['created' => $old]);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 1, ['created' => $old]);
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }

        $finding = collect($this->report(5001)['findings'])->first(fn ($f) => str_contains($f['summary'], 'Sales line 9001'));
        $this->assertSame('outside_coverage', $finding['class']);
        $this->assertStringContainsString('cannot be assessed', $finding['summary']);
        $this->assertStringNotContainsString('expected kitchen record not observed', $finding['summary']);

        $run = app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame(0, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count());
        $this->assertSame(1, $run['skipped']['routing_basis_unavailable']);
    }

    public function test_a_kitchen_record_matched_to_a_line_now_on_another_bill_shows_both_bills(): void
    {
        // Sent on bill 5001; the only matching line is on bill 5002 at the same table, and Quinos recorded
        // no movement between them (as when an item moved before monitoring saw it).
        $this->bill(5001, 'HALL A1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'HALL A1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->bill(5002, 'HALL A1');
        $this->salesLine(9001, 5002, 101, 'Nasi Goreng');
        $this->collect();

        $r = $this->report(5001);
        $this->assertEqualsCanonicalizing([5001, 5002], $r['bill_ids'], 'the current bill of the matched line is included');
        $move = collect($r['movements'])->firstWhere('kind', 'Item now on another bill');
        $this->assertNotNull($move);
        $this->assertSame([5001, 5002, 9001], [$move['from'], $move['to'], $move['line']->quinos_sales_line_id]);
        $this->assertNotSame('confirmed', $move['evidence']['class'], 'inferred from the match, not recorded by Quinos');
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee('now on bill 5002');
    }

    public function test_modifiers_sent_on_the_parent_kitchen_line_are_observed(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 201, 'Extra Telur', 1, ['parent_id' => 9001]);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['modifiers' => 'Extra Telur']);
        $this->collect();

        $row = collect($this->report(5001)['routing'])->first(fn ($r) => $r['line']->quinos_sales_line_id === 9002);
        $this->assertCount(1, $row['observed']);
        $this->assertStringContainsString('Sent as a modifier', $row['observed'][0]['evidence']['note']);
    }

    public function test_a_kitchen_record_for_an_item_not_routed_to_a_kitchen_display_is_still_reported(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 104, 'Air Mineral');   // paper printer only
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Air Mineral');
        $this->collect();

        $finding = collect($this->report(5001)['findings'])->first(fn ($f) => str_contains($f['summary'], 'Sales line 9001'));
        $this->assertNotNull($finding, 'an observed kitchen record is never silently dropped');
        $this->assertStringContainsString('kitchen display record written', $finding['summary']);
        $this->assertStringContainsString('did not include a Kitchen Display', $finding['summary']);
    }

    public function test_an_unknown_bill_is_reported_as_outside_coverage(): void
    {
        $this->assertNull(app(OrderInvestigation::class)->build(424242));
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.show', 424242))->assertOk()->assertSee('Outside coverage')
            ->assertSee('not observed by the collector');
    }

    public function test_raw_evidence_needs_its_own_permission_and_is_audited(): void
    {
        $this->sent(5001, 'HALL A1', 9001, 301, 401);
        $this->collect();
        $billSnapshot = \App\Models\Kitchen\BillSnapshot::query()->where('quinos_sales_id', 5001)->value('id');

        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertDontSee('/kitchen/investigation/raw/', false);
        $this->actingAsStaff($this->tech)->get(route('kitchen.investigation.raw', ['type' => 'bill', 'id' => $billSnapshot]))->assertForbidden();

        $raw = $this->kitchenStaff(['kitchen.investigation.view', 'kitchen.investigation.raw'], 'Lead');
        $this->actingAsStaff($raw)->get(route('kitchen.investigation.show', 5001))->assertSee('/kitchen/investigation/raw/', false);
        $this->actingAsStaff($raw)->get(route('kitchen.investigation.raw', ['type' => 'bill', 'id' => $billSnapshot]))->assertOk()->assertSee('HALL A1');
        $this->actingAsStaff($raw)->get(route('kitchen.investigation.raw', ['type' => 'passwords', 'id' => 1]))->assertNotFound();
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'kitchen_investigation.raw')->where('actor_staff_user_id', $raw->id)->count());
    }
}
