<?php

namespace App\Services\Kitchen\Sync;

use App\Repositories\Kitchen\CollectorStateRepository;
use App\Repositories\Kitchen\ConfigSnapshotRepository;
use App\Services\Kitchen\Collector\CycleContext;
use App\Models\Kitchen\CategorySnapshot;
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
    ) {
    }

    public function due(string $now): bool
    {
        $last = $this->state->get(self::STREAM)->last_success_at;

        return $last === null || Carbon::parse($now)->diffInSeconds($last, true) >= $this->everySeconds;
    }

    public function run(CycleContext $c): void
    {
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
        if ($changes > 0) {
            $this->routing->refresh();
        }
    }
}
