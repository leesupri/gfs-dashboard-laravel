<?php

namespace App\Mail\Transport;

/**
 * A temporary failure that says when to try again (HTTP Retry-After, in seconds). Code that retries
 * automatically waits at least this long; it never retries earlier.
 */
interface RetryAfterHint
{
    /** Seconds to wait before the next attempt, or null when the service gave no hint. */
    public function retryAfterSeconds(): ?int;
}
