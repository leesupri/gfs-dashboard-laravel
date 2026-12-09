<?php

namespace App\Jobs;

use App\Models\MenuCostAlert;
use App\Services\MenuCost\MenuCostAlertDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Optional queued delivery (MENU_COST_ALERT_QUEUE=true with a running queue worker). Without a
 * worker, delivery happens in the request or in the scheduled menu-cost:run, as before.
 * Retries are the dispatcher's (bounded, per recipient), so the job itself does not retry.
 */
class DeliverMenuCostAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $alertId)
    {
    }

    public function handle(MenuCostAlertDispatcher $dispatcher): void
    {
        if ($alert = MenuCostAlert::find($this->alertId)) {
            $dispatcher->deliverPending($alert);
        }
    }
}
