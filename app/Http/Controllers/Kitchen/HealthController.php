<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Clock\TerminalOffsets;
use App\Services\Kitchen\Coverage\CoverageHistory;
use App\Services\Kitchen\Health\CollectorHealth;
use App\Services\Kitchen\Health\KitchenOverview;
use App\Services\Kitchen\Health\KitchenStorage;

/** System Health: collector state, coverage and storage, from the application database (no probe). */
class HealthController extends KitchenController
{
    public function index(CollectorHealth $health, KitchenStorage $storage, \Illuminate\Http\Request $request)
    {
        $this->need(self::PERM_HEALTH);
        if ($view = $this->notReady('System Health')) {
            return $view;
        }
        $report = $health->report(false);
        // Phase 6D reliability (Part E): terminal clocks relative to one another, from stored activity rows (read-only)
        $clockDate = (string) $request->query('clock_date', '');
        $clockDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $clockDate) === 1 && strtotime($clockDate) !== false ? $clockDate : TerminalOffsets::latestDate();
        $clocks = $clockDate === null ? null : (new TerminalOffsets())->forDate($clockDate);
        $bounds = $clockDate === null ? [] : TerminalClock::query()->where('sample_date', $clockDate)->get()->keyBy('terminal')
            ->map(fn (TerminalClock $t) => ['min' => $t->offset_min_seconds, 'max' => $t->offset_max_seconds, 'samples' => $t->sample_count])->all();

        return view('kitchen.health', [
            'r' => $report,
            'gaps' => $this->interruptions($request),
            'connection' => KitchenOverview::connection($report),
            'runs' => CollectorRun::query()->orderByDesc('id')->paginate(15, ['*'], 'runs')->withQueryString(),
            'periods' => CoveragePeriod::query()->orderByDesc('id')->limit(20)->get(),
            'storage' => $storage->measure(),
            'clocks' => $clocks,
            'clockBounds' => $bounds,
            'flags' => [
                'Collector schedule' => (bool) config('kitchen.collector.enabled'),
                'Production Quinos source allowed' => (bool) config('kitchen.collector.allow_production_source'),
                'Exception detection schedule' => (bool) config('kitchen.exceptions.detection_enabled'),
                'Live Quinos lookup' => (bool) config('kitchen.investigation.live_lookup_enabled'),
                'Email notifications' => (bool) config('kitchen.exceptions.notifications_enabled'),
            ],
        ]);
    }

    /**
     * Phase 6E.4B (Part B): monitoring interruptions, searchable by date, state and minimum length. Each keeps its original
     * start and end however old it is. Read-only: the coverage periods are never changed here.
     *
     * @return array<string, mixed>
     */
    private function interruptions(\Illuminate\Http\Request $request): array
    {
        $now = \Illuminate\Support\Carbon::now();
        $date = fn (string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($k, '')) === 1 && strtotime((string) $request->query($k)) !== false
            ? (string) $request->query($k) : null;
        $from = $date('gap_from') ?? $now->copy()->subDays(30)->toDateString();
        $to = $date('gap_to') ?? $now->toDateString();
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $state = in_array($request->query('gap_state'), ['current', 'recovered', 'paused'], true) ? (string) $request->query('gap_state') : '';
        $min = in_array((string) $request->query('gap_min'), self::GAP_MINUTES, true) ? (int) $request->query('gap_min') : 0;
        $history = CoverageHistory::make();
        $all = $history->interruptions("$from 00:00:00", "$to 23:59:59", $now->format('Y-m-d H:i:s'), ['state' => $state, 'min_seconds' => $min * 60]);
        $page = new \Illuminate\Pagination\LengthAwarePaginator([], count($all), 10, max(1, (int) $request->query('gaps', 1)), ['path' => $request->url(), 'pageName' => 'gaps']);
        $rows = array_map(fn ($i) => $i + $history->detail($i), array_slice($all, ($page->currentPage() - 1) * 10, 10));

        return ['rows' => $rows, 'page' => $page->withQueryString(), 'from' => $from, 'to' => $to, 'state' => $state, 'min' => $min,
            'minutes' => self::GAP_MINUTES, 'total_seconds' => array_sum(array_column($all, 'seconds'))];
    }

    /** Minimum interruption lengths offered by the search, in minutes */
    private const GAP_MINUTES = ['0', '5', '30', '120', '1440'];
}
