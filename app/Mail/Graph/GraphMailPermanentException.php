<?php

namespace App\Mail\Graph;

use App\Mail\Transport\PermanentDeliveryFailure;

/** Not accepted by Microsoft Graph, and repeating it unchanged will fail again. */
class GraphMailPermanentException extends GraphMailException implements PermanentDeliveryFailure
{
}
