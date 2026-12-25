<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Phase 6E.3 K-1: Ticket::createWithNumber() lost the race for a free number on every try. Nothing was saved.
 * The message names no submitter: it holds the number of tries only.
 */
final class TicketNumberUnavailable extends RuntimeException
{
    public function __construct(public readonly int $attempts, ?Throwable $previous = null)
    {
        parent::__construct('No free ticket number after ' . $attempts . ' attempts.', 0, $previous);
    }
}
