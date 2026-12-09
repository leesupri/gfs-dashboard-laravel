<?php

/*
|--------------------------------------------------------------------------
| Menu Engineering Cost Alerts
|--------------------------------------------------------------------------
|
| Thresholds and the automatic schedule are managed in Settings → Menu Cost Alerts and stored
| in app_settings (all automatic alerts are OFF by default). This file only holds deployment
| switches. See docs/menu-cost-alerts.md.
|
*/

return [

    // Deliver through the queue instead of in the request. Only useful when a queue worker
    // runs (none does in the standard Docker stack). Without one, leave this false.
    'queue' => env('MENU_COST_ALERT_QUEUE', false),

    // Notification channels. Only e-mail exists today; a future channel implements
    // App\Services\MenuCost\Channels\AlertChannel and is added here.
    'channels' => [
        'mail' => App\Services\MenuCost\Channels\MailAlertChannel::class,
    ],

    // A manual retry may not take one recipient's attempts past this.
    'max_manual_attempts' => 10,

    // A delivery left "sending" longer than this (process stopped mid-send) is marked failed
    // with an unknown outcome; it is NOT resent automatically.
    'stale_sending_minutes' => 15,

    // Recipe costing safeguards (Item Engineering and these alerts). A sub-recipe nested deeper
    // than recipe_max_depth levels, or a calculation that would cost more than recipe_max_lines
    // recipe lines in one run, is reported as incomplete ("calculation limit"), never guessed.
    // Local Quinos data (Dec 2026): deepest menu item 6 levels, about 6 100 recipe lines in all.
    'recipe_max_depth' => (int) env('MENU_COST_RECIPE_MAX_DEPTH', 12),
    'recipe_max_lines' => (int) env('MENU_COST_RECIPE_MAX_LINES', 250000),
];
