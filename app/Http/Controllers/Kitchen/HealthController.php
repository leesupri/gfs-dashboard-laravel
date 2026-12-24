<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Clock\TerminalOffsets;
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
}
