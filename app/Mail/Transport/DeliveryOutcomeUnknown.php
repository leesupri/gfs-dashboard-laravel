<?php

namespace App\Mail\Transport;

/**
 * A send failed in a way that leaves its outcome unknown: the mail service may already have accepted
 * the message (for example a time-out after the request was sent). Callers must not resend it
 * automatically; only a person who has checked with the recipient may send it again.
 */
interface DeliveryOutcomeUnknown
{
}
