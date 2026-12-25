<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Services\Kitchen\Exceptions\DirectPaymentPattern;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.2: the Order Investigation summary on the page (RM-07), the accepted direct-payment annotation where staff
 * read findings (Part D) and the Find bill box (Part E), over the collector and integrity check on a fixture.
 */
class InvestigationSummaryPageTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->item(310, 'Gelato Flavours - 45K', [1]);
        $this->quinos()->table('tbl_items')->where('id', 310)->update(['category_id' => 41]);
        $this->collect();
    }

    private function investigator(array $more = []): \App\Models\StaffUser
    {
        return $this->kitchenStaff(array_merge(['kitchen.investigation.view'], $more), 'Investigator');
    }

    private function settle(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    /** A bill whose one item reached the kitchen. */
    private function servedBill(int $bill, int $line, int $order, array $billExtra = []): void
    {
        $this->bill($bill, 'HALL A1', $billExtra);
        $this->salesLine($line, $bill, 101, 'Nasi Goreng');
        $this->kitchenOrder($order, $bill);
        $this->kitchenLine($order + 100, $order, 'Nasi Goreng');
        $this->collect(30);
    }

    /** The accepted direct-payment shape: a Gelato item keyed after the bill's last send, the bill paid and closed. */
    private function directPaymentBill(int $bill, int $line): void
    {
        $this->bill($bill, 'HALL B2');
        $this->salesLine($line - 1, $bill, 101, 'Nasi Goreng');
        $this->kitchenOrder($bill - 4000, $bill);
        $this->kitchenLine($bill - 4000 + 100, $bill - 4000, 'Nasi Goreng');
        $this->collect(60);
        $this->salesLine($line, $bill, 310, 'Gelato Flavours - 45K');
        $this->collect(30);
        $this->updateBill($bill, ['closed' => 1]);
        $this->collect(30);
    }

    // ── RM-07 on the page ────────────────────────────────────────────────────────────

    public function test_the_summary_is_the_first_section_and_says_no_issue_for_a_served_bill(): void
    {
        $this->servedBill(5001, 9001, 301);
        $this->settle();

        $html = $this->actingAsStaff($this->investigator())->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('data-summary-state="clear"', $html);
        $this->assertStringContainsString('No issue detected', $html);
        $at = strpos($html, 'id="summary"');
        $this->assertNotFalse($at);
        $this->assertLessThan(strpos($html, 'id="identity"'), $at, 'the conclusion comes before the evidence sections');
        $this->assertLessThan(strpos($html, 'id="timeline"'), $at);
        $this->assertStringContainsString('Paper printing', $html);
        $this->assertStringContainsString('href="#summary"', $html, 'the section menu leads to it');
    }

    public function test_a_missing_record_requires_investigation_without_a_printer_failure_claim(): void
    {
        $this->bill(5002, 'HALL A2');
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->collect(30);
        $this->settle();
        $this->assertSame(1, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('quinos_sales_id', 5002)->count());

        $this->actingAsStaff($this->investigator())->get(route('kitchen.investigation.show', 5002))->assertOk()
            ->assertSee('data-summary-state="investigate"', false)
            ->assertSee('Investigation required')
            ->assertSee('1 expected kitchen record not observed')
            ->assertSee('A missing kitchen record is not a confirmed printer failure.')
            ->assertDontSee('printer failed');
    }

    public function test_a_viewer_without_exception_access_sees_the_summary_but_no_exception_links(): void
    {
        $this->bill(5003, 'HALL A3');
        $this->salesLine(9003, 5003, 101, 'Nasi Goreng');
        $this->collect(30);
        $this->settle();
        $ex = ExceptionCase::query()->where('quinos_sales_id', 5003)->firstOrFail();

        $html = $this->actingAsStaff($this->investigator())->get(route('kitchen.investigation.show', 5003))->assertOk()->getContent();
        $this->assertStringContainsString('Investigation required', $html);
        $this->assertStringNotContainsString(route('kitchen.exceptions.show', $ex->id), $html);
        $this->assertStringNotContainsString('Find a bill', $html, 'no Find box on the bill page itself');
    }

    // ── Part D: accepted direct payment ──────────────────────────────────────────────

    public function test_direct_payment_is_shown_in_the_summary_items_findings_and_exception_rows_and_the_finding_stays_open(): void
    {
        $this->directPaymentBill(5010, 9011);
        $this->settle();
        $ex = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->get()->first(fn ($e) => (int) ($e->details['sales_line'] ?? 0) === 9011);
        $this->assertNotNull($ex);

        $staff = $this->investigator(['kitchen.exceptions.view']);
        $html = $this->actingAsStaff($staff)->get(route('kitchen.investigation.show', 5010))->assertOk()->getContent();
        $this->assertStringContainsString('data-summary-state="practice"', $html);
        $this->assertStringContainsString('Consistent with accepted operational practice', $html);
        $this->assertStringContainsString('consistent with accepted direct payment', $html, 'the headline detail');
        $this->assertStringContainsString('Not a confirmed printer or technical failure; the finding stays open and counted.', $html);
        $summary = substr($html, strpos($html, 'id="summary"'), strpos($html, 'id="identity"') - strpos($html, 'id="summary"'));
        $this->assertStringContainsString(DirectPaymentPattern::LABEL, $summary);
        foreach (['items' => 'routing', 'findings' => 'incidents', 'incidents' => null] as $section => $next) {
            $from = strpos($html, 'id="' . $section . '"');
            $part = $next ? substr($html, $from, strpos($html, 'id="' . $next . '"') - $from) : substr($html, $from);
            $this->assertStringContainsString(DirectPaymentPattern::LABEL, $part, "shown in {$section}");
        }

        $this->actingAsStaff($staff)->get(route('kitchen.exceptions'))->assertOk()->assertSee(DirectPaymentPattern::LABEL);
        $this->assertSame(['open', 'TXN_EXPECTED_NOT_OBSERVED'], [$ex->fresh()->status, $ex->fresh()->code], 'an annotation only');
    }

    public function test_a_modifier_named_t_skip_is_never_the_evidence(): void
    {
        // the same item and a T.Skip modifier, but a send after it: not the pattern, whatever the modifier says
        $this->bill(5020, 'HALL B3');
        $this->salesLine(9020, 5020, 310, 'Gelato Flavours - 45K');
        $this->salesLine(9021, 5020, 201, 'T.Skip', 1, ['parent_id' => 9020]);
        $this->collect(30);
        $this->kitchenOrder(1020, 5020);
        $this->kitchenLine(1120, 1020, 'Nasi Goreng');
        $this->updateBill(5020, ['closed' => 1]);
        $this->settle();

        $html = $this->actingAsStaff($this->investigator(['kitchen.exceptions.view']))->get(route('kitchen.investigation.show', 5020))->assertOk()->getContent();
        $this->assertStringNotContainsString(DirectPaymentPattern::LABEL, $html);
        $this->assertStringNotContainsString('data-summary-state="practice"', $html);
    }

    // ── Part E: Find bill ────────────────────────────────────────────────────────────

    public function test_find_bill_opens_one_exact_match_by_bill_invoice_or_order_number(): void
    {
        $this->servedBill(5001, 9001, 301, ['invoice_id' => 105001]);
        $staff = $this->investigator();

        $this->actingAsStaff($staff)->get(route('kitchen.investigation.find', ['bill' => '5001']))->assertRedirect(route('kitchen.investigation.show', 5001));
        $this->actingAsStaff($staff)->get(route('kitchen.investigation.find', ['bill' => ' 105001 ']))->assertRedirect(route('kitchen.investigation.show', 5001));
        $this->actingAsStaff($staff)->get(route('kitchen.investigation.find', ['bill' => '301']))->assertRedirect(route('kitchen.investigation.show', 5001));
    }

    public function test_one_number_read_two_ways_is_a_choice_never_a_guess(): void
    {
        $this->servedBill(5001, 9001, 301);
        $this->servedBill(301, 9301, 401);   // a bill whose number is the other bill's order number

        $this->actingAsStaff($this->investigator())->get(route('kitchen.investigation.find', ['bill' => '301']))->assertOk()
            ->assertSee('matches 2 bills. Choose one.')
            ->assertSee(route('kitchen.investigation.show', 5001), false)->assertSee(route('kitchen.investigation.show', 301), false)
            ->assertSee('matched as bill number')->assertSee('matched as order number');
    }

    public function test_partial_unknown_and_unobserved_references_give_the_same_answer(): void
    {
        $this->servedBill(5001, 9001, 301);
        $staff = $this->investigator();
        foreach (['500', '50011', '999999'] as $ref) {
            $this->actingAsStaff($staff)->get(route('kitchen.investigation.find', ['bill' => $ref]))->assertOk()
                ->assertSee('No bill found for “' . $ref . '”.', false)->assertDontSee('#5001');
        }
    }

    public function test_exception_references_need_exception_access(): void
    {
        $this->bill(5002, 'HALL A2');
        $this->salesLine(9002, 5002, 101, 'Nasi Goreng');
        $this->collect(30);
        $this->settle();
        $ref = ExceptionCase::query()->where('quinos_sales_id', 5002)->firstOrFail()->reference;

        $this->actingAsStaff($this->investigator())->get(route('kitchen.investigation.find', ['bill' => $ref]))->assertOk()->assertSee('No bill found');
        $this->actingAsStaff($this->investigator(['kitchen.exceptions.view']))->get(route('kitchen.investigation.find', ['bill' => strtolower($ref)]))
            ->assertRedirect(route('kitchen.investigation.show', 5002));
    }

    public function test_text_is_refused_with_a_message_and_the_field_keeps_focus(): void
    {
        $staff = $this->investigator(['kitchen.exceptions.view']);
        $this->actingAsStaff($staff)->from(route('kitchen.overview'))->get(route('kitchen.investigation.find', ['bill' => 'HALL A1']))
            ->assertRedirect(route('kitchen.overview'))->assertSessionHasErrors('bill');
        $this->actingAsStaff($staff)->from(route('kitchen.overview'))->get(route('kitchen.investigation.find', ['bill' => '']))
            ->assertSessionHasErrors('bill');

        $this->actingAsStaff($staff)->withSession(['errors' => (new \Illuminate\Support\ViewErrorBag())->put('default', new \Illuminate\Support\MessageBag(['bill' => 'Enter a number.']))])
            ->get(route('kitchen.overview'))->assertOk()->assertSee('aria-invalid="true"', false)->assertSee('id="find-bill-error"', false)->assertSee('role="alert"', false);
    }

    public function test_find_bill_needs_the_investigation_permission_and_its_box_is_shown_only_with_it(): void
    {
        $viewer = $this->kitchenStaff(['kitchen.exceptions.view'], 'Exception Viewer');
        $this->actingAsStaff($viewer)->get(route('kitchen.investigation.find', ['bill' => '5001']))->assertForbidden();
        $this->actingAsStaff($viewer)->get(route('kitchen.overview'))->assertOk()->assertDontSee('Find a bill');
        $this->actingAsStaff($viewer)->get(route('kitchen.exceptions'))->assertOk()->assertDontSee('Find a bill');

        $both = $this->investigator(['kitchen.exceptions.view']);
        $this->actingAsStaff($both)->get(route('kitchen.overview'))->assertOk()->assertSee('Find a bill')->assertSee('for="find-bill"', false);
        $this->actingAsStaff($both)->get(route('kitchen.exceptions'))->assertOk()->assertSee('Find a bill')->assertSee('name="q"', false);
    }

    public function test_a_page_without_a_route_title_takes_its_own_heading_in_the_header_and_the_tab(): void
    {
        $this->servedBill(5001, 9001, 301);
        $this->servedBill(301, 9301, 401);
        $staff = $this->investigator();

        // kitchen.investigation.find has no entry in partials/header and its controller passes no $title.
        $html = $this->actingAsStaff($staff)->get(route('kitchen.investigation.find', ['bill' => '301']))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Find a bill — ', $html);
        $this->assertMatchesRegularExpression('#<p class="text-sm font-bold"[^>]*>Find a bill</p>#', $html);
        $this->assertStringNotContainsString('>Dashboard</p>', $html);
        $this->assertMatchesRegularExpression('#<a[^>]*class="[^"]*is-active[^"]*"[^>]*href="' . preg_quote(route('kitchen.investigation'), '#') . '"|href="' . preg_quote(route('kitchen.investigation'), '#') . '"[^>]*class="[^"]*is-active#', $html, 'Order Investigation stays the active sidebar item');

        // A mapped route keeps its map title; every page starts with the skip link and is English.
        $html = $this->actingAsStaff($this->investigator(['kitchen.exceptions.view']))->get(route('kitchen.overview'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<p class="text-sm font-bold"[^>]*>Operations Overview</p>#', $html);
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('<a href="#main-content" class="gfs-skip-link">Skip to main content</a>', $html);
        $this->assertStringContainsString('<main id="main-content" tabindex="-1"', $html);
    }

    public function test_a_station_restricted_monitor_account_reaches_neither_the_summary_nor_find_bill(): void
    {
        $this->servedBill(5001, 9001, 301);
        $station = $this->kitchenStaff(['kitchen.monitor.station'], 'Station cook');

        $this->actingAsStaff($station)->get(route('kitchen.investigation.show', 5001))->assertForbidden()->assertDontSee('Investigation summary');
        $this->actingAsStaff($station)->get(route('kitchen.investigation.find', ['bill' => '5001']))->assertForbidden();
    }
}
