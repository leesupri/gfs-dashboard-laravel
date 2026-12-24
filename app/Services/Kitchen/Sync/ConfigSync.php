<?php

namespace App\Services\Kitchen\Sync;

use App\Repositories\Kitchen\CollectorStateRepository;
use App\Repositories\Kitchen\ConfigSnapshotRepository;
use App\Services\Kitchen\Collector\CycleContext;
use App\Models\Kitchen\CategorySnapshot;
use App\Models\Kitchen\CoveragePeriod;
use App\Services\Kitchen\Coverage\CoverageTracker;
use App\Services\Kitchen\Routing\RoutingResolver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Printers, item routing, POS terminals and (Phase 4) category names: read in full on the slow cycle
 * (small tables). Category names only make rules readable, so a missing or unreadable tbl_categories
 * is counted (categories_unavailable) and never fails the cycle.
 */
final class ConfigSync
{
    public const STREAM = 'config';

    public function __construct(
        private readonly ConfigSnapshotRepository $config,
        private readonly CollectorStateRepository $state,
        private readonly RoutingResolver $routing,
        private readonly int $everySeconds,
        private readonly int $coverageLagSeconds = 300,
    ) {
    }

    public function due(string $now): bool
    {
        $last = $this->state->get(self::STREAM)->last_success_at;

        return $last === null || Carbon::parse($now)->diffInSeconds($last, true) >= $this->everySeconds;
    }

    public function run(CycleContext $c): void
    {
        $this->observed($c->now);
        $printers = $c->src->printers();
        $items = $c->src->items();
        $terminals = $c->src->terminals();
        $c->read('printers', count($printers));
        $c->read('items', count($items));
        $c->read('terminals', count($terminals));

        $changes = $this->config->syncPrinters($printers, $c->now)
            + $this->config->syncItems($items, $c->now)
            + $this->config->syncTerminals($terminals, $c->now);
        if (CategorySnapshot::tablesReady()) {
            try {
                $categories = $c->src->categories();
                $c->read('categories', count($categories));
                $changes += $this->config->syncCategories($categories, $c->now);
            } catch (QueryException) {
                $c->count('categories_unavailable');
            }
        }
        $c->count('config_changes', $changes);
        // Always: the observation gaps may have changed even when no snapshot did (ConfigObservation).
        $this->routing->refresh();
    }

    /**
     * Phase 6C.2B: record this read as coverage of the configuration (ConfigObservation). Reads normally
     * come every slow cycle, so the coverage lag is that interval plus the collector's coverage lag. The
     * first recorded read after earlier, unrecorded reads (history before this phase) keeps the last of them
     * as a zero-length observation, so an outage before it is a gap and not silently covered.
     */
    private function observed(string $now): void
    {
        $before = $this->state->get(self::STREAM);
        $lag = $this->everySeconds + $this->coverageLagSeconds;
        $last = $before->last_success_at;
        if ($last !== null && ! CoveragePeriod::query()->where('stream', self::STREAM)->exists()) {
            $continuous = Carbon::parse($now)->diffInSeconds($last, true) <= $lag;
            CoveragePeriod::query()->create(['stream' => self::STREAM, 'covered_from' => $last->format('Y-m-d H:i:s')]
                + ($continuous ? [] : ['covered_to' => $last->format('Y-m-d H:i:s'), 'ended_reason' => 'collector_stopped']));
        }
        (new CoverageTracker($lag))->succeeded(self::STREAM, $now, $before);
    }
}
