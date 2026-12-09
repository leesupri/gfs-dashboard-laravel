<?php

namespace App\Services\MenuCost\Channels;

use App\Mail\MenuCostAlertMail;
use App\Models\MenuCostAlert;
use App\Models\MenuCostAlertDelivery;
use Illuminate\Support\Facades\Mail;

/**
 * E-mail through the application's existing mail configuration. Success means the mail
 * server accepted the message, not that it reached the inbox. The message is rendered from the
 * stored alert snapshot only: no Quinos query.
 */
class MailAlertChannel implements AlertChannel
{
    public function key(): string
    {
        return 'mail';
    }

    public function deliver(MenuCostAlert $alert, MenuCostAlertDelivery $delivery): void
    {
        Mail::to($delivery->recipient)->send(new MenuCostAlertMail($alert));
    }
}
