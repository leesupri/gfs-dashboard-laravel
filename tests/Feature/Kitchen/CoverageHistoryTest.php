<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Coverage\CoverageHistory;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Health\CollectorHealth;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.4B (Part B): monitoring interruptions stay visible with their original start and end, however long they lasted
 * and however long ago they began. The Christmas 2026 validation found a 32-hour stop that disappeared from System Health
 * and was never raised, because only coverage periods ending inside the 24-hour window were read.
 */
class CoverageHistoryTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->collect();
    }

    private function check(): array
    {
        return app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    private function gapExceptions()
    {
        return ExceptionCase::query()->where('code', 'COL_COVERAGE_GAP')->orderBy('id')->get();
    }

    /** Stop for $seconds, resume, run the check and return the recorded gap. */
    private function interrupt(int $seconds): array
    {
        $stoppedAt = Carbon::now()->format('Y-m-d H:i:s');
        $this->collect($seconds);
        $this->collect();
        $this->check();

        return ['from' => $stoppedAt, 'to' => Carbon::now()->subSeconds(10)->format('Y-m-d H:i:s')];
    }

    public static function durations(): array
    {
        return ['5 minutes' => [300 + 60], '30 minutes' => [1800], '2 hours' => [7200], '24 hours' => [86400], '32 hours' => [32 * 3600],
            '48 hours' => [48 * 3600], '7 days' => [7 * 86400]];
    }

    #[DataProvider('durations')]
    public function test_an_interruption_keeps_its_original_start_end_and_length_after_collection_resumes(int $seconds): void
    {
        $g = $this->interrupt($seconds);

        $ex = $this->gapExceptions()->sole();
        $this->assertSame('COL_COVERAGE_GAP|' . $g['from'], $ex->fingerprint, 'the original start, not the start of the 24-hour window');
        $this->assertSame([$g['from'], $g['to'], $seconds], [$ex->details['from'], $ex->details['to'], $ex->details['seconds']]);
        $this->assertSame('warning', $ex->severity);

        $health = app(CollectorHealth::class)->report(false);
        $lines = array_values(array_filter($health['coverage_gaps_24h'], fn ($x) => $x['stream'] === KitchenSync::LINES));
        $this->assertSame([[$g['from'], $g['to']]], array_map(fn ($x) => [$x['from'], $x['to']], $lines), 'System Health still shows it');

        $i = CoverageHistory::make()->interruptions(Carbon::now()->subDays(30)->toDateString() . ' 00:00:00', Carbon::now()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertCount(1, $i);
        $this->assertSame(['recovered', $g['from'], $g['to'], $seconds], [$i[0]['state'], $i[0]['from'], $i[0]['to'], $i[0]['seconds']]);
        $this->assertSame(['collector_stopped'], $i[0]['reasons']);
    }

    public function test_the_gap_is_one_exception_however_often_it_is_checked(): void
    {
        $this->interrupt(32 * 3600);
        foreach (range(1, 5) as $n) {
            $this->collect(120);
            $this->check();
        }
        $this->assertCount(1, $this->gapExceptions(), 'no repeated exception for the same interruption');
    }

    public function test_a_gap_older_than_the_check_window_is_not_raised_again_but_stays_searchable(): void
    {
        $g = $this->interrupt(7200);
        $ex = $this->gapExceptions()->sole();
        $ex->forceFill(['status' => 'resolved'])->save();
        foreach (range(1, 30) as $n) {
            $this->collect(240);   // collect on for two hours past the 24-hour window
        }
        $this->tick(24 * 3600);
        $this->collect();
        $this->check();

        $this->assertSame('resolved', $ex->refresh()->status, 'the supervisor decision is kept');
        $this->assertCount(2, $this->gapExceptions(), 'only the new 24-hour stop is a new exception');
        $found = CoverageHistory::make()->interruptions(substr($g['from'], 0, 10) . ' 00:00:00', substr($g['to'], 0, 10) . ' 23:59:59', Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertContains($g['from'], array_column($found, 'from'), 'the old gap is found by searching its dates');
    }

    public function test_an_interruption_spanning_midnight_keeps_both_dates(): void
    {
        Carbon::setTestNow('2026-12-20 23:40:00');
        $this->collect();
        $g = $this->interrupt(3600);   // 23:40 to 00:40

        $i = CoverageHistory::make()->interruptions('2026-12-21 00:00:00', '2026-12-21 23:59:59', Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertCount(1, $i, 'found from the day it ended');
        $this->assertTrue($i[0]['spans_midnight']);
        $this->assertSame($g['from'], $i[0]['from']);
        $this->assertSame('Monitoring gap 20 Dec 23:40 – 21 Dec 00:40 (60 min)', $this->gapExceptions()->firstWhere('fingerprint', 'COL_COVERAGE_GAP|' . $g['from'])->title);
    }

    public function test_repeated_stops_and_restarts_are_separate_interruptions_with_their_own_times(): void
    {
        $gaps = [];
        foreach ([600, 1800, 400, 7200] as $s) {
            $gaps[] = $this->interrupt($s);
            $this->collect(60);
        }
        $this->assertSame(array_map(fn ($g) => 'COL_COVERAGE_GAP|' . $g['from'], $gaps), $this->gapExceptions()->pluck('fingerprint')->all());
        $i = CoverageHistory::make()->interruptions(Carbon::now()->subDay()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame([7200, 400, 1800, 600], array_column($i, 'seconds'), 'newest first, each with its own length');
        $short = CoverageHistory::make()->interruptions(Carbon::now()->subDay()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'), ['min_seconds' => 1800]);
        $this->assertSame([7200, 1800], array_column($short, 'seconds'), 'searchable by minimum length');
    }

    public function test_a_current_outage_is_shown_as_current_and_records_read_later_as_catch_up(): void
    {
        $this->bill(5001);
        $stoppedAt = Carbon::now()->format('Y-m-d H:i:s');
        $this->tick(3600);
        $this->salesLine(9001, 5001, 104, 'Air Mineral', 1, ['created' => Carbon::now()->subMinutes(30)->format('Y-m-d H:i:s')]);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $cur = CoverageHistory::make()->interruptions(Carbon::now()->subDay()->format('Y-m-d H:i:s'), $now, $now);
        $this->assertSame(['current', $stoppedAt, null], [$cur[0]['state'], $cur[0]['from'], $cur[0]['to']]);
        $this->assertSame('stale', app(CollectorHealth::class)->report(false)['status']);

        $this->collect();
        $this->check();
        $done = CoverageHistory::make()->interruptions(Carbon::now()->subDay()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'), Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame('recovered', $done[0]['state']);
        $detail = CoverageHistory::make()->detail($done[0]);
        $this->assertSame(1, $detail['sales_lines'], 'the line saved during the outage was collected afterwards, not monitored live');
        $this->assertNotNull($detail['exception']);
    }

    public function test_an_intentionally_disabled_scheduled_collector_is_a_pause_not_an_outage(): void
    {
        config(['kitchen.collector.enabled' => true]);
        $this->tick(10);
        $this->assertSame('ok', app(CollectorRunner::class)->run('scheduled', false)->status);
        config(['kitchen.collector.enabled' => false]);   // switched off on purpose
        $this->tick(1800);
        $this->check();
        $this->tick(600);
        $this->check();

        $this->assertCount(0, ExceptionCase::query()->where('code', 'COL_COLLECTOR_STALE')->get(), 'no "collector not running" error for a planned pause');
        $this->assertSame('paused', app(CollectorHealth::class)->report(false)['status']);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $this->assertSame('paused', CoverageHistory::make()->interruptions(Carbon::now()->subDay()->format('Y-m-d H:i:s'), $now, $now)[0]['state']);

        config(['kitchen.collector.enabled' => true]);
        $this->tick(10);
        $this->assertSame('ok', app(CollectorRunner::class)->run('scheduled', false)->status);
        $this->check();
        $gap = $this->gapExceptions()->sole();
        $this->assertSame(CoverageTracker::REASON_DISABLED, $gap->details['reason']);
        $this->assertSame('info', $gap->severity);
        $this->assertStringStartsWith('Monitoring paused by configuration', $gap->title);
        $this->assertSame(CoverageTracker::REASON_DISABLED, CoveragePeriod::query()->where('stream', KitchenSync::LINES)->whereNotNull('covered_to')->value('ended_reason'));
    }

    public function test_a_stopped_manual_run_is_still_a_stopped_collector(): void
    {
        config(['kitchen.collector.enabled' => false]);   // development: runs are manual, the schedule was never on
        $this->tick(1200);
        $this->check();
        $this->assertCount(1, ExceptionCase::query()->where('code', 'COL_COLLECTOR_STALE')->get());
    }

    public function test_system_health_lists_and_searches_interruptions(): void
    {
        $g = $this->interrupt(32 * 3600);
        $user = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
        $html = $this->actingAsStaff($user)->get(route('kitchen.health'))->assertOk()->getContent();
        $this->assertStringContainsString('Monitoring interruptions', $html);
        $this->assertStringContainsString('Recovered', $html);
        $this->assertStringContainsString(Carbon::parse($g['from'])->format('d M H:i:s'), $html);
        $this->assertStringContainsString('32 h', $html);
        $this->assertStringContainsString('not by live monitoring', $html);

        $none = $this->actingAsStaff($user)->get(route('kitchen.health', ['gap_state' => 'current']))->assertOk()->getContent();
        $this->assertStringContainsString('matches. Widen the dates', $none);
        $this->actingAsStaff($user)->get(route('kitchen.health', ['gap_from' => 'not-a-date', 'gap_min' => '99']))->assertOk();
    }

    public function test_the_interruption_search_is_usable_by_touch_and_keyboard(): void
    {
        // browser check at 390 px: the Search button was 36 px tall and the exception links 16 px; a date field showed no
        // focus outline, because Chromium focuses a part of the field and neither :focus-visible nor :focus matches it
        $this->interrupt(3600);
        $user = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
        $html = $this->actingAsStaff($user)->get(route('kitchen.health'))->assertOk()->getContent();
        $form = substr($html, strpos($html, 'aria-label="Search monitoring interruptions"'));
        $form = substr($form, 0, strpos($form, '</form>'));
        preg_match_all('/<(input|select|button)\b[^>]*class="([^"]*)"/', $form, $m);
        $this->assertCount(5, $m[2], 'two dates, two choices and the button');
        foreach ($m[2] as $class) {
            $this->assertStringContainsString('min-h-11', $class, 'at least 44 px on a phone');
        }
        $this->assertMatchesRegularExpression('/<a href="[^"]*\/kitchen\/exceptions\/\d+" class="[^"]*min-h-11[^"]*"/', $html, 'the exception link of an interruption');

        $light = file_get_contents(resource_path('css/theme.css'));
        $dark = file_get_contents(resource_path('css/theme-dark.css'));
        $this->assertMatchesRegularExpression('/:is\(input\[type="date"\][^)]*\):focus-within\s*\{\s*outline: 2px solid/', $light);
        $this->assertMatchesRegularExpression('/html\.dark :is\(input\[type="date"\][^)]*\):focus-within \{ outline-color/', $dark);
    }

    public function test_investigation_reports_an_old_gap_that_overlaps_a_bill(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 104, 'Air Mineral');
        $this->collect();
        $this->interrupt(30 * 3600);
        $user = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
        $html = $this->actingAsStaff($user)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('Monitoring gap until', $html);
    }
}
