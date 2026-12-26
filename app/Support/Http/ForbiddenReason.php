<?php

namespace App\Support\Http;

use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Phase 6E.3 K-3: the only reasons a 403 may show to the person refused, on the branded page and in JSON.
 *
 * A 403 message is written by the application, but nothing stopped a future abort(403, $something) from carrying a
 * query, a path, a name or an exception text to the screen; a length limit is no protection. Now a message is shown
 * only when it is one of the approved reasons below, word for word. Anything else (an unknown, empty or long text)
 * shows the generic 403 text of the page, and in JSON the generic sentence below. The status, the headers and the
 * logged exception are unchanged: page logs still record the original message for staff.
 *
 * To add a reason: add a code and a sentence here (plain words, no names, no internal detail), and use the sentence
 * in abort(403, ...). ForbiddenReasonTest fails when an abort(403, '...') literal in app/ is not on this list.
 */
final class ForbiddenReason
{
    public const GENERIC = 'You do not have permission to access this page.';

    /** @var array<string, string> code => sentence shown to the person */
    public const APPROVED = [
        'no_permission'          => self::GENERIC,
        'stock_approve'          => 'You do not have permission to approve stock counts.',
        'stock_reject'           => 'You do not have permission to reject stock counts.',
        'report_refresh'         => 'You do not have permission to refresh this report.',
        'today_sales_locked'     => "Today's sales are not available until the day is closed.",
        'today_production_locked' => "Today's production is not available until the day is closed.",
        'cost_alert_drafts_only' => 'You may save drafts but not send alerts.',
        'analytics_station_scope' => 'That station is outside your analytics scope.',
        // Phase 6E.4B.1: a station-restricted reporter recording a staff observation about another station.
        'observation_station_scope' => 'You can record observations only for the stations you work at.',
    ];

    /** The approved sentence for this exactly matching text, else null. Surrounding spaces are ignored. */
    public static function approved(?string $message): ?string
    {
        $message = trim((string) $message);

        return $message !== '' && in_array($message, self::APPROVED, true) ? $message : null;
    }

    /** The code of an approved sentence, else null. */
    public static function code(?string $message): ?string
    {
        $found = array_search(trim((string) $message), self::APPROVED, true);

        return is_string($found) ? $found : null;
    }

    /** The sentence the branded 403 page may show for this exception, else null (the page keeps its own text). */
    public static function forPage(?Throwable $exception): ?string
    {
        return $exception instanceof HttpExceptionInterface && $exception->getStatusCode() === 403
            ? self::approved($exception->getMessage())
            : null;
    }

    /** The JSON message for a 403: the approved sentence, or the generic one. */
    public static function forJson(?string $message): string
    {
        return self::approved($message) ?? self::GENERIC;
    }
}
