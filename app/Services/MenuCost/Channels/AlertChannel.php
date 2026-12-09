<?php

namespace App\Services\MenuCost\Channels;

use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertDelivery;

/**
 * A notification channel for menu cost alerts. Only "mail" exists today. A future channel
 * (for example an external ticket system) implements this interface and is listed in
 * config/menu_cost.php; alert generation, calculations and controllers stay unchanged.
 */
interface AlertChannel
{
    /** Channel key stored on deliveries, e.g. "mail". */
    public function key(): string;

    /**
     * Hand the alert to the channel for one recipient. Return normally only when the channel
     * accepted it; throw on any failure (the dispatcher records and retries it).
     */
    public function deliver(MenuCostAlert $alert, MenuCostAlertDelivery $delivery): void;
}
