<?php

namespace App\Mail\Graph;

use App\Mail\Transport\RetryAfterHint;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Microsoft Graph did not accept the message. The message is safe to show to staff and to store in
 * delivery records: it never contains credentials, tokens or message content.
 *
 * Kinds: config, sender, too_large, invalid, auth, permission, mailbox, throttled, unavailable.
 * Retryable (throttled, unavailable): the message was not accepted and the same request may succeed
 * later. The others are permanent (see PermanentDeliveryFailure).
 */
class GraphMailException extends TransportException implements RetryAfterHint
{
    public const RETRYABLE = ['throttled', 'unavailable'];

    public function __construct(
        string $message,
        public readonly string $kind,
        public readonly ?int $status = null,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** A definite, non-retryable failure as its own class, so callers can test for the interface. */
    public static function make(string $message, string $kind, ?int $status = null, ?int $retryAfter = null): self
    {
        return in_array($kind, self::RETRYABLE, true)
            ? new self($message, $kind, $status, $retryAfter)
            : new GraphMailPermanentException($message, $kind, $status, $retryAfter);
    }

    public function isRetryable(): bool
    {
        return in_array($this->kind, self::RETRYABLE, true);
    }

    /** Retry-After from Graph (429) or Entra ID (429/5xx), for retryable failures only. */
    public function retryAfterSeconds(): ?int
    {
        return $this->isRetryable() ? $this->retryAfter : null;
    }
}

