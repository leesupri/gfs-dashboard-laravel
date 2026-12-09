<?php

/*
|--------------------------------------------------------------------------
| Daily Cost Alert (cost:check-daily, Settings → Cost Alert)
|--------------------------------------------------------------------------
|
| Fallbacks for the Daily Cost Alert. The values saved in Settings → Cost Alert (app_settings:
| cost_alert_email, cost_threshold, item_cost_threshold) always win; these are used only when a
| setting has never been saved. Read them with config('cost_alert.*'), never env(): after
| `php artisan config:cache` the .env file is not loaded and env() outside config/ returns null.
|
| Values are kept exactly as env() returns them (a string from .env, otherwise the default), as
| the code that used env() directly before did.
|
*/

return [

    // Comma-separated recipients. Empty: the alert is not sent.
    'email' => env('COST_ALERT_EMAIL', ''),

    // Day cost % above which the alert is sent.
    'threshold' => env('COST_THRESHOLD', 45),

    // Item cost % above which an item is listed in the alert. Null when not set in .env: the
    // daily check then falls back to 95 and the settings page to 80, as before this file existed.
    'item_threshold' => env('ITEM_COST_THRESHOLD'),

];
