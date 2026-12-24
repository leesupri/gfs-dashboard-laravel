<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6D reliability (P6): bursts grouped by when the lines were saved, not by when the collector found them, and
 * missing kitchen records presented per bill incident. Every line keeps its own finding and status.
 */
class IncidentGroupingTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    private function pastGrace(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
    }

    /** Keep the collector running (no coverage gap) for a while, with nothing new in Quinos. */
    private function keepCollecting(int $minutes): void
    {
        foreach (range(1, (int) ceil($minutes * 60 / 90)) as $i) {
            $this->collect(90);
        }
    }

    private function at(int $minutesAgo): string
    {
        return Carbon::now()->subMinutes($minutesAgo)->format('Y-m-d H:i:s');
    }

    public function test_lines_saved_hours_apart_but_found_in_one_cycle_are_not_a_burst(): void
    {
        $this->keepCollecting(200);
        // ten lines saved over three hours (written late into Quinos, as after an import), all found by one cycle
        foreach (range(1, 10) as $i) {
            $this->bill(5000 + $i, 'HALL A' . $i, ['created' => $this->at(190 - $i * 18)]);
            $this->salesLine(9000 + $i, 5000 + $i, 101, 'Nasi Goreng', 1, ['created' => $this->at(190 - $i * 18)]);
        }
        $this->collect(0);
        $this->pastGrace();
        $r = $this->check();

        $this->assertSame(10, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count());
        $this->assertSame(0, ExceptionCase::query()->where('code', 'BURST')->count(), 'found together, saved hours apart: separate incidents');
        $this->assertSame(0, $r['grouped_in_bursts']);
    }

    public function test_lines_saved_within_minutes_and_found_later_are_a_burst_named_by_their_save_time(): void
    {
        $this->keepCollecting(130);
        foreach (range(1, 10) as $i) {
            $this->bill(5000 + $i, 'HALL A' . $i, ['created' => $this->at(120 - $i)]);
            $this->salesLine(9000 + $i, 5000 + $i, 101, 'Nasi Goreng', 1, ['created' => $this->at(120 - $i)]);
        }
        $this->collect(0);
        $this->pastGrace();
        $this->check();

        $burst = ExceptionCase::query()->where('code', 'BURST')->sole();
        $this->assertSame(10, ExceptionCase::query()->where('parent_exception_id', $burst->id)->count());
        $this->assertSame('event_time', $burst->details['grouped_by']);
        $saved = \App\Models\Kitchen\SalesLineSnapshot::query()->whereBetween('quinos_sales_line_id', [9001, 9010]);
        $this->assertSame([(clone $saved)->min('source_created_at'), (clone $saved)->max('source_created_at')],
            [$burst->details['event_from'], $burst->details['event_to']], 'named by the save times (no measured offset: uncorrected)');
        $this->assertLessThan((clone $saved)->min('first_seen_at'), $burst->details['event_to'], 'saved before they were found');
        $this->assertStringContainsString('(sent ', $burst->title);
        $this->assertSame(10, count($burst->details['event_times']));
        $first = $burst->details['event_times'][0];
        $this->assertSame(['source_at', 'corrected_at', 'offset_seconds', 'confidence', 'first_observed_at'],
            array_values(array_intersect(['source_at', 'corrected_at', 'offset_seconds', 'confidence', 'first_observed_at'], array_keys($first))));
        $this->assertNotSame(substr($first['source_at'], 0, 16), substr((string) $first['first_observed_at'], 0, 16), 'saved and found at different times');
    }

    public function test_one_bill_with_two_separate_incidents_shows_two_bill_incidents_and_resolving_one_changes_nothing_else(): void
    {
        $this->bill(5001, 'HALL B1');
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 103, 'Mixed Platter');
        $this->collect(0);
        $this->keepCollecting(45);
        $this->salesLine(9003, 5001, 101, 'Nasi Goreng Special');
        $this->salesLine(9004, 5001, 102, 'Es Teh');
        $this->collect(0);
        $this->pastGrace();
        $this->check();

        $incidents = ExceptionCase::query()->where('code', 'BILL_INCIDENT')->orderBy('id')->get();
        $this->assertCount(2, $incidents, 'two incidents 45 minutes apart on one bill');
        foreach ($incidents as $inc) {
            $this->assertSame(2, ExceptionCase::query()->where('parent_exception_id', $inc->id)->count());
            $this->assertSame(2, $inc->details['items']);
            $this->assertStringStartsWith('Bill 5001: 2 items without a kitchen record', $inc->title);
        }
        $this->assertNotSame($incidents[0]->fingerprint, $incidents[1]->fingerprint);

        DB::connection('mysql')->table('kitchen_exceptions')->where('id', $incidents[0]->id)->update(['status' => 'resolved']);
        $this->collect(60);
        $this->check();
        $this->assertSame(4, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('status', 'open')->count(), 'children keep their status');
        $this->assertSame('open', $incidents[1]->refresh()->status);
        $this->assertSame(2, ExceptionCase::query()->where('code', 'BILL_INCIDENT')->count(), 'no new incident for the resolved one');
    }

    public function test_a_single_missing_line_is_not_a_bill_incident(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect(0);
        $this->pastGrace();
        $this->check();
        $this->assertSame(0, ExceptionCase::query()->where('code', 'BILL_INCIDENT')->count());
        $this->assertNull(ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole()->parent_exception_id);
    }
}
