<?php

namespace App\Services\Kitchen\Sync;

use App\Repositories\Kitchen\CollectorStateRepository;
use App\Repositories\Kitchen\ConfigSnapshotRepository;
use App\Services\Kitchen\Collector\CycleContext;
use App\Services\Kitchen\Routing\RoutingResolver;
use Illuminate\Support\Carbon;

/** Printers, item routing and POS terminals: read in full on the slow cycle (small tables). */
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
        $c->count('config_changes', $changes);
        if ($changes > 0) {
            $this->routing->refresh();
        }
    }
}
