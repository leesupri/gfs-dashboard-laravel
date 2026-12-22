<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\ExceptionCase;
use RuntimeException;

/** Someone else changed the exception after the page was loaded. Nothing was written. */
final class StaleExceptionVersion extends RuntimeException
{
    public function __construct(public readonly ExceptionCase $exception)
    {
        parent::__construct(sprintf('%s was changed by someone else while you were viewing it. Nothing was saved: review the latest state and try again.',
            $exception->reference));
    }
}
