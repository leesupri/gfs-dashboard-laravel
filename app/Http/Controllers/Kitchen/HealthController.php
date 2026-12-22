<?php

namespace App\Http\Controllers\Kitchen;

use App\Models\Kitchen\CollectorRun;
use App\Models\Kitchen\CoveragePeriod;
use App\Services\Kitchen\Health\CollectorHealth;
use App\Services\Kitchen\Health\KitchenOverview;
use App\Services\Kitchen\Health\KitchenStorage;

/** System Health: collector state, coverage and storage, from the application database (no probe). */
class HealthController extends KitchenController
{
    public function index(CollectorHealth $health, KitchenStorage $storage)
    {
        $this->need(self::PERM_HEALTH);
        if ($view = $this->notReady('System Health')) {
            return $view;
        }
        $report = $health->report(false);

        return view('kitchen.health', [
            'r' => $report,
            'connection' => KitchenOverview::connection($report),
            'runs' => CollectorRun::query()->orderByDesc('id')->paginate(15, ['*'], 'runs')->withQueryString(),
            'periods' => CoveragePeriod::query()->orderByDesc('id')->limit(20)->get(),
            'storage' => $storage->measure(),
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
