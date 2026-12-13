<?php

namespace App\Mail\Graph;

use App\Mail\Transport\DeliveryOutcomeUnknown;

/**
 * The sendMail request reached Microsoft Graph but no clear answer came back (time-out after sending,
 * connection dropped, HTTP 500/502/504). Graph may have accepted the message, so it is never resent
 * automatically.
 */
class GraphMailOutcomeUnknownException extends GraphMailException implements DeliveryOutcomeUnknown
{
    public function __construct(string $message, ?int $status = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 'unknown', $status, null, $previous);
    }

    public function isRetryable(): bool
    {
        return false;
    }
}
