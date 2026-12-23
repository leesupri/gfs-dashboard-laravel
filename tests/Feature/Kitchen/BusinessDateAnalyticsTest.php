<?php

namespace Tests\Feature\Kitchen;

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use InvalidArgumentException;
use Tests\Support\AnalyticsEquivalence;
use Tests\Support\KitchenAnalyticsFixture;
use Tests\TestCase;

/**
 * Phase 6C.1A, Part 4: the date bases (analytics-metric-dictionary.md, section 1.1). The business basis places a send on
 * the Quinos business date of its bill AT SEND as it was recorded at asOf; a send without one is disclosed, never placed;
 * the calendar (send-date) cohort and the activity figures are unchanged and never mixed with it.
 */
class BusinessDateAnalyticsTest extends TestCase
{
    use AnalyticsEquivalence;
    use KitchenAnalyticsFixture;

    private const D = '2026-12-20';

    private const N = '2026-12-21';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAnalytics();
    }

    private function metrics(): KitchenMetrics
    {
        return new KitchenMetrics(new AnalyticsDataset(2));
    }

    private function business(string $first, ?string $last = null, string $asOf = '2026-12-23 06:00:00', array $opt = []): array
    {
        $w = AnalyticsWindow::days($first, $last ?? $first, AnalyticsWindow::BUSINESS, $asOf);
        $r = $this->metrics()->cohort($w, $opt);
        // The per-day states (one per business date) merge exactly into the window.
        $this->assertSame(self::canonical($r, false), self::canonical($this->metrics()->fromStates($w, $opt, $this->metrics()->cohortByDay($w, $opt)), false));

        return $r;
    }

    /** One send with one item (HOT) on a bill. */
    private function order(int $bill, string $at, string $item = 'Nasi Goreng', int $itemId = 101): int
    {
        $o = $this->send($bill, $at);
        $l = $this->line($o, $item, 1, ['item' => $itemId]);
        $this->work($l, 'HOT', ['ack' => date('Y-m-d H:i:s', strtotime($at) + 60)]);

        return $o;
    }

    public function test_an_overnight_send_belongs_to_the_business_date_of_its_bill(): void
    {
        // Bill 1 opened 20th 22:00, business date 20th; its second send at 00:30 on the 21st is still the 20th's business day.
        $this->bill(9001, self::D . ' 22:00:00', ['business' => self::D]);
        $this->order(9001, self::D . ' 22:00:00');
        $this->order(9001, self::N . ' 00:30:00', 'Es Teh', 201);
        // Bill 2, business date 21st.
        $this->bill(9002, self::N . ' 10:00:00', ['business' => self::N]);
        $this->order(9002, self::N . ' 10:00:00');

        $d = $this->business(self::D);
        $this->assertSame([2, 1], [$d['volume']['V2_sends'], $d['volume']['V1_bills']]);
        $this->assertSame(['item:101', 'item:201'], array_keys($d['volume']['V5_customer_quantity']));
        $n = $this->business(self::N);
        $this->assertSame([1, 1], [$n['volume']['V2_sends'], $n['volume']['V1_bills']]);

        // The calendar (send-date) cohort counts the 00:30 send on the 21st: a different basis, a different figure.
        $cal = $this->metrics()->cohort(AnalyticsWindow::days(self::N, self::N, AnalyticsWindow::COHORT, '2026-12-23 06:00:00'));
        $this->assertSame(2, $cal['volume']['V2_sends']);
        $this->assertArrayNotHasKey('V2c_sends_without_business_date', $cal['volume'], 'the send-date cohort does not carry the business disclosure');

        $this->assertSame('Quinos business date (tbl_sales.date of the bill at send, as recorded)', $d['window']['day_definition']);
        $this->assertSame('calendar day (00:00-24:00 WIB)', $cal['window']['day_definition']);
        $this->assertSame(['2026-12-20', '2026-12-21'], array_keys($this->metrics()->cohortByDay(AnalyticsWindow::days(self::D, self::N, AnalyticsWindow::BUSINESS, '2026-12-23 06:00:00'))));
    }

    public function test_a_send_without_a_business_date_is_disclosed_never_placed(): void
    {
        $this->bill(9003, self::N . ' 11:00:00');                                        // no business date recorded
        $this->order(9003, self::N . ' 11:00:00');
        $this->bill(9004, self::N . ' 12:00:00', ['business' => self::N]);
        $this->order(9004, self::N . ' 12:00:00');
        $this->order(9999, self::N . ' 12:30:00');                                       // its bill was never collected

        $r = $this->business(self::N);
        $this->assertSame(1, $r['volume']['V2_sends']);
        $this->assertSame(2, $r['volume']['V2c_sends_without_business_date'], 'sent on the 21st (calendar), not dated by Quinos');
        // A restricted view gets no disclosure count: it would describe sends at stations it cannot see.
        $this->assertNull($this->business(self::N, null, '2026-12-23 06:00:00', ['scope' => [$this->stations['BAR']]])['volume']['V2c_sends_without_business_date']);
    }

    public function test_a_date_learnt_after_asof_was_not_known_then(): void
    {
        $this->bill(9005, self::D . ' 19:00:00', ['business' => self::D, 'business_seen' => '2026-12-22 09:00:00']);
        $this->order(9005, self::D . ' 19:00:00');

        $this->assertSame(0, $this->business(self::D, null, '2026-12-21 06:00:00')['volume']['V2_sends'], 'not known at asOf');
        $this->assertSame(1, $this->business(self::D, null, '2026-12-21 06:00:00')['volume']['V2c_sends_without_business_date'], 'disclosed instead');
        $later = $this->business(self::D, null, '2026-12-23 06:00:00')['volume'];
        $this->assertSame([1, 0], [$later['V2_sends'], $later['V2c_sends_without_business_date']]);
    }

    public function test_a_changed_business_date_replays_as_it_was_recorded(): void
    {
        // Quinos moved the bill from the 20th to the 21st; the collector observed the change on the 22nd at 03:00.
        $this->bill(9006, self::D . ' 23:40:00', ['business' => self::D, 'business_seen' => self::D . ' 23:40:05']);
        $this->order(9006, self::D . ' 23:40:00');
        $this->businessDateChanged(9006, self::N, '2026-12-22 03:00:00');

        $before = '2026-12-22 02:00:00';
        $after = '2026-12-22 04:00:00';
        $this->assertSame([1, 0], [$this->business(self::D, null, $before)['volume']['V2_sends'], $this->business(self::N, null, $before)['volume']['V2_sends']]);
        $this->assertSame([0, 1], [$this->business(self::D, null, $after)['volume']['V2_sends'], $this->business(self::N, null, $after)['volume']['V2_sends']]);
        // The two-day window counts it once either way.
        $this->assertSame(1, $this->business(self::D, self::N, $before)['volume']['V2_sends']);
        $this->assertSame(1, $this->business(self::D, self::N, $after)['volume']['V2_sends']);
    }

    public function test_a_transferred_item_stays_with_the_business_date_of_the_bill_at_send(): void
    {
        $this->bill(9007, self::D . ' 21:00:00', ['business' => self::D]);
        $this->bill(9008, self::N . ' 09:00:00', ['business' => self::N]);
        $o = $this->send(9007, self::D . ' 21:00:00');
        $l = $this->line($o, 'Sate', 2, ['item' => 103, 'bill_now' => 9008]);          // moved to the next day's bill
        $this->work($l, 'HOT', ['ack' => self::D . ' 21:01:00']);

        $this->assertSame(1, $this->business(self::D)['volume']['V2_sends']);
        $this->assertSame(0, $this->business(self::N)['volume']['V2_sends']);
    }

    public function test_the_business_basis_takes_no_day_start_and_an_operational_day_is_labelled_as_portal_defined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $w = AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, null, '04:00');
            $this->assertSame('portal operational day (04:00-04:00 WIB; portal-defined, not the Quinos business date)', $w->dayDefinition());
            $this->assertSame('00:00', config('kitchen.analytics.operational_day_starts_at'), 'the 04:00 proposal is not the default');
            $this->assertSame('00:00', AnalyticsWindow::operationalDays(self::D, self::D)->dayStartsAt);
        } catch (InvalidArgumentException $e) {
            $this->fail('the cohort basis accepts a day start: ' . $e->getMessage());
        }
        AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::BUSINESS, null, '04:00');
    }

    public function test_an_operational_day_cohort_equals_the_reference_with_the_same_day_start(): void
    {
        $this->bill(9009, self::D . ' 02:00:00', ['business' => self::D]);
        $this->order(9009, self::D . ' 02:00:00');                                       // before 04:00: the previous operational day
        $this->order(9009, self::D . ' 05:00:00', 'Es Teh', 201);
        $w = AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, '2026-12-23 06:00:00', '04:00');
        $r = $this->assertSameAsReference($w);
        $this->assertSame(1, $r['volume']['V2_sends']);
        $this->assertSame(['2026-12-19', '2026-12-20'], array_keys($this->metrics()->cohortByDay(AnalyticsWindow::days('2026-12-19', self::D, AnalyticsWindow::COHORT, '2026-12-23 06:00:00', '04:00'))));
    }
}
