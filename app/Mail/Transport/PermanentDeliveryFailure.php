<?php

namespace App\Mail\Transport;

/**
 * A send that was definitely not accepted and will fail the same way if repeated unchanged (message too
 * large, sender not authorised, credentials or permission rejected). Retrying it automatically only adds
 * load; it needs a change by a person first.
 */
interface PermanentDeliveryFailure
{
}
