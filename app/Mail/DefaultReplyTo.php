<?php

namespace App\Mail;

use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Replies go to the support mailbox: every outgoing message that has no Reply-To of its own gets
 * mail.default_reply_to (MAIL_REPLY_TO_ADDRESS, default support@pimsgundaling.com). A Reply-To set by
 * the Mailable itself always wins and is never combined with the default.
 *
 * Applied for every mailer (Microsoft Graph and SMTP alike). Reply-To is only a header in the message:
 * the sending app needs no access to the support mailbox, and From stays the authorised sender.
 *
 * Not set through Laravel's global mail.reply_to on purpose: that one is added IN ADDITION to a
 * Mailable's own Reply-To, so the explicit address would not take precedence.
 */
final class DefaultReplyTo
{
    public function handle(MessageSending $event): void
    {
        $message = $event->message;
        if (!$message instanceof Email || $message->getReplyTo() !== []) {
            return;
        }
        $address = trim((string) config('mail.default_reply_to.address'));
        if ($address === '' || !filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $message->replyTo(new Address($address, (string) config('mail.default_reply_to.name')));
    }
}
