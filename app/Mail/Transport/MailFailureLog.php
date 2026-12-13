<?php

namespace App\Mail\Transport;

use App\Services\Reports\SecretRedactor;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One log line for an e-mail the mail service did not accept, for features that keep no delivery
 * record of their own (Daily Cost Alert, menu cost reminders, helpdesk ticket e-mails). The text says
 * which of the three cases it was, so the log (and Log Viewer) shows it plainly:
 *  - "outcome unknown": the service may have accepted it; it is not resent automatically;
 *  - "not accepted (permanent)": it would fail the same way again until something is changed;
 *  - "not accepted": a temporary or other failure.
 * Only the exception message is logged (redacted), never the exception with its trace or arguments.
 */
final class MailFailureLog
{
    public static function outcome(Throwable $e): string
    {
        return match (true) {
            $e instanceof DeliveryOutcomeUnknown   => 'outcome unknown',
            $e instanceof PermanentDeliveryFailure => 'not accepted (permanent)',
            default                                => 'not accepted',
        };
    }

    public static function record(string $what, Throwable $e, array $context = []): void
    {
        $message = $what . ': ' . self::outcome($e);
        $context += ['error' => app(SecretRedactor::class)->redact(mb_substr($e->getMessage(), 0, 500))];

        $e instanceof DeliveryOutcomeUnknown ? Log::warning($message, $context) : Log::error($message, $context);
    }
}
