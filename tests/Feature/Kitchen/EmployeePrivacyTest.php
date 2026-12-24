<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsAccess;
use App\Services\Kitchen\Exceptions\DirectPaymentPattern;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Reports\KitchenReports;
use App\Services\Kitchen\Reports\ReportRequest;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6D reliability (P8): employee names Quinos embeds in transfer remarks, in the department column and in the
 * sender field never reach an ordinary Kitchen Operations page, feed or export. The raw evidence keeps the stored text
 * for users with kitchen.investigation.raw (audited). Every name is synthetic.
 *
 * Also the accepted direct-payment pattern (business clarification on bill 186154): an annotation, never a resolution.
 */
class EmployeePrivacyTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const NAMES = ['Bobby Sitompul', 'Siti Nurhaliza', 'Putri Ayu'];

    private const REMARK = 'TRNS FROM VIP Aby Bobby Sitompul';

    private const DEPT_REMARK = 'Trans from TBL VIP A-DINE IN by Bobby Sitompul';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->item(302, 'Pizza by the Slice', [1]);
        $this->item(310, 'Gelato Flavours - 45K', [1]);   // a Gelato-like item: category 41 (direct payment accepted)
        $this->quinos()->table('tbl_items')->where('id', 310)->update(['category_id' => 41]);
        $this->collect();
        $this->bill(5000, 'VIP A');   // the table the transfer came from, observed by the portal
        $this->bill(5001, 'HALL A1', ['invoice_id' => 105001]);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 1, ['arRemark' => self::REMARK, 'department' => self::DEPT_REMARK]);
        $this->salesLine(9002, 5001, 302, 'Pizza by the Slice', 1, ['department' => 'Drinks by the Glass']);
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN', ['sentBy' => 'Siti Nurhaliza']);
        $this->kitchenLine(402, 301, 'Pizza by the Slice', 1, 'KITCHEN', ['sentBy' => 'Siti Nurhaliza']);
        $this->activity(1, 'Reprint order 1 Pizza by the Slice', 5001);
        $this->activity(2, 'Void before done 1 Es Teh by Putri Ayu', 5001);
        $this->collect();
    }

    private function assertNoNames(string $content, string $where): void
    {
        foreach (self::NAMES as $n) {
            $this->assertStringNotContainsStringIgnoringCase($n, $content, "{$where}: an employee name reached the browser");
        }
    }

    private function restricted(): StaffUser
    {
        return $this->kitchenStaff(['kitchen.investigation.view'], 'Restricted Viewer');
    }

    private function rawUser(): StaffUser
    {
        return $this->kitchenStaff(['kitchen.investigation.view', 'kitchen.investigation.raw'], 'Raw Reviewer');
    }

    public function test_the_stored_snapshots_keep_the_original_text(): void
    {
        $s = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->sole();
        $this->assertSame([self::REMARK, self::DEPT_REMARK], [$s->ar_remark, $s->department], 'nothing stored is changed');
    }

    public function test_the_investigation_shows_movements_and_items_without_employee_names(): void
    {
        foreach ([$this->restricted(), $this->rawUser()] as $u) {
            $html = $this->actingAsStaff($u)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
            $this->assertNoNames($html, $u->name);
            $this->assertStringContainsString('Whole bill moved here from table VIP A', $html);
            $this->assertStringContainsString('Pizza by the Slice', $html, 'an item name containing "by" is kept');
            $this->assertStringContainsString('Reprint order 1 Pizza by the Slice', $html, 'a verified activity format is shown as recorded');
            $this->assertStringContainsString('description withheld', $html, 'an activity text in an unverified form is withheld');
        }
        // the workbook and every other consumer read the same sanitised report
        $report = app(OrderInvestigation::class)->build(5001);
        $this->assertNoNames(json_encode([$report['movements'] ?? [], $report['timeline'] ?? []], JSON_UNESCAPED_UNICODE), 'investigation report');
    }

    public function test_the_raw_evidence_keeps_the_text_for_authorised_users_only_and_is_audited(): void
    {
        $id = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9001)->value('id');
        $raw = $this->rawUser();
        $before = StaffAuditLog::query()->where('action', 'kitchen_investigation.raw')->count();
        $this->actingAsStaff($raw)->get(route('kitchen.investigation.raw', ['type' => 'sales_line', 'id' => $id]))->assertOk()->assertSee('Bobby Sitompul');
        $this->assertSame($before + 1, StaffAuditLog::query()->where('action', 'kitchen_investigation.raw')->count());

        $this->actingAsStaff($this->restricted())->get(route('kitchen.investigation.raw', ['type' => 'sales_line', 'id' => $id]))->assertForbidden();
        auth()->logout();
        $this->flushSession();
        $this->get(route('kitchen.investigation.raw', ['type' => 'sales_line', 'id' => $id]))->assertRedirect();
        $this->get(route('kitchen.investigation.show', 5001))->assertRedirect();
    }

    public function test_searching_by_sender_name_needs_the_raw_permission(): void
    {
        $range = ['from' => '2026-12-20', 'to' => '2026-12-20'];
        $this->actingAsStaff($this->restricted())->get(route('kitchen.investigation', ['employee' => 'Siti'] + $range))->assertSessionHasErrors('employee');
        $html = $this->actingAsStaff($this->restricted())->get(route('kitchen.investigation', ['employee' => '7'] + $range))->assertOk()->assertSee('5001')->getContent();
        $this->assertNoNames($html, 'search by employee id');
        $this->actingAsStaff($this->rawUser())->get(route('kitchen.investigation', ['employee' => 'Siti'] + $range))->assertOk()->assertSee('5001');
    }

    public function test_department_choices_filters_and_routing_never_carry_a_transfer_remark(): void
    {
        $analyst = $this->kitchenStaff(['kitchen.analytics.view', 'kitchen.analytics.allStations', 'kitchen.analytics.details'], 'Analyst');
        foreach ([['preset' => 'today'], ['preset' => 'today', 'departments' => [self::DEPT_REMARK]]] as $q) {
            $html = $this->actingAsStaff($analyst)->get(route('kitchen.analytics', $q))->assertOk()->getContent();
            $this->assertNoNames($html, 'analytics ' . json_encode(array_keys($q)));
        }
        $html = $this->actingAsStaff($analyst)->get(route('kitchen.analytics', ['preset' => 'today']))->getContent();
        $this->assertStringContainsString('Drinks by the Glass', $html, 'a genuine department containing "by" stays a choice');

        $viewer = $this->kitchenStaff(['kitchen.stations.view'], 'Station Viewer');
        $html = $this->actingAsStaff($viewer)->get(route('kitchen.routing', ['department' => self::DEPT_REMARK]))->assertOk()->getContent();
        $this->assertNoNames($html, 'routing');
        $this->assertStringContainsString('Department unavailable', $html);
        $this->assertStringContainsString('Drinks by the Glass', $html);
    }

    public function test_the_filter_drops_a_department_that_is_not_one(): void
    {
        $q = \App\Services\Kitchen\Analytics\AnalyticsQuery::fromInput(['preset' => 'today', 'departments' => [self::DEPT_REMARK, 'Kitchen']], '2026-12-20');
        $this->assertSame(['Kitchen'], $q->filter->departments);
        $this->assertFalse($q->filter->matchesItem(null, self::DEPT_REMARK, null), 'a remark in the department column matches no department');
        $this->assertTrue((new \App\Services\Kitchen\Analytics\AnalyticsFilter())->matchesItem(null, self::DEPT_REMARK, null), 'unfiltered totals keep it');
    }

    // ── Accepted direct payment (bill 186154 clarification) ──────────────────────────────

    /** A Gelato-like item (category 41) keyed after the bill's last send, the bill paid and closed: no kitchen record. */
    private function directPaymentBill(int $bill, int $line, bool $sendAfter = false, bool $close = true): void
    {
        $this->bill($bill, 'HALL B2');
        $this->salesLine($line - 1, $bill, 101, 'Nasi Goreng');
        $this->kitchenOrder($bill - 4000, $bill);
        $this->kitchenLine($bill - 4000 + 100, $bill - 4000, 'Nasi Goreng');
        $this->collect(60);
        $this->salesLine($line, $bill, 310, 'Gelato Flavours - 45K');
        $this->collect(30);
        if ($sendAfter) {
            $this->kitchenOrder($bill - 3000, $bill);
            $this->kitchenLine($bill - 3000 + 100, $bill - 3000, 'Nasi Goreng');
        }
        if ($close) {
            $this->updateBill($bill, ['closed' => 1]);
        }
        $this->collect(30);
    }

    private function missingFor(int $line): ExceptionCase
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));

        return ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->get()->first(fn ($e) => (int) ($e->details['sales_line'] ?? 0) === $line);
    }

    public function test_a_direct_payment_finding_is_annotated_and_stays_open(): void
    {
        $this->directPaymentBill(5010, 9011);
        $ex = $this->missingFor(9011);
        $this->assertNotNull($ex, 'the record is missing and is reported');
        $hit = app(DirectPaymentPattern::class)->assess([$ex]);
        $this->assertSame(DirectPaymentPattern::LABEL, $hit[$ex->id]['label'] ?? null);
        $this->assertSame('inferred', $hit[$ex->id]['evidence']);
        $this->assertStringContainsString('not a confirmed printer failure', $hit[$ex->id]['summary']);
        $this->assertSame(['open', 'TXN_EXPECTED_NOT_OBSERVED'], [$ex->fresh()->status, $ex->fresh()->code], 'never resolved or re-coded');

        $viewer = $this->kitchenStaff(['kitchen.exceptions.view'], 'Exception Viewer');
        $this->actingAsStaff($viewer)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->assertSee(DirectPaymentPattern::LABEL);

        $sup = $this->kitchenStaff(['kitchen.analytics.view', 'kitchen.analytics.allStations', 'kitchen.analytics.details', 'kitchen.exceptions.view'], 'Supervisor');
        $access = new AnalyticsAccess($sup);
        $req = ReportRequest::fromInput(['preset' => 'today'], true, true, Carbon::now('Asia/Jakarta')->format('Y-m-d'));
        $vm = app(KitchenReports::class)->build('missing-records', $req, $access, $sup, $access->scope($req->query->stations));
        $cards = collect($vm['cards'])->keyBy('id');
        $this->assertSame(1, $cards['Q6d']['value']);
        $this->assertGreaterThanOrEqual(1, $cards['Q6']['value'], 'the bill stays in Bills with missing records');
        $row = collect(collect($vm['tables'])->firstWhere('id', 'main')['rows'])->first(fn ($r) => ($r['bill'] ?? null) === 5010);
        $this->assertSame(DirectPaymentPattern::LABEL, $row['context']);
    }

    public function test_a_send_after_the_item_an_open_bill_or_another_category_is_not_the_pattern(): void
    {
        $this->directPaymentBill(5020, 9021, sendAfter: true);
        $this->directPaymentBill(5030, 9031, close: false);
        $a = $this->missingFor(9021);
        $b = $this->missingFor(9031);
        $this->assertNotNull($a);
        $this->assertNotNull($b);
        $this->assertSame([], app(DirectPaymentPattern::class)->assess([$a, $b]));

        $this->updateBill(5030, ['closed' => 1]);
        $this->collect(30);
        $this->assertArrayHasKey($b->id, app(DirectPaymentPattern::class)->assess([$b->fresh()]));
        config(['kitchen.exceptions.direct_payment_category_ids' => []]);
        $this->assertSame([], app(DirectPaymentPattern::class)->assess([$b->fresh()]), 'no configured category: no annotation');
    }
}
