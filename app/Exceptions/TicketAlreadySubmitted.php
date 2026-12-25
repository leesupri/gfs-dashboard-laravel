<?php

namespace App\Exceptions;

use App\Models\Ticket;
use RuntimeException;

/**
 * Phase 6E.3C Part C: the form's submission key is already on a saved ticket (another request with the same form
 * committed first). Nothing was saved by this request; the caller answers with the existing ticket.
 */
final class TicketAlreadySubmitted extends RuntimeException
{
    public function __construct(public readonly Ticket $ticket)
    {
        parent::__construct('This form was already saved as a ticket.');
    }
}
