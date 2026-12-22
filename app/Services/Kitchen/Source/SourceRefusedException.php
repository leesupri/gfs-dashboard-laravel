<?php

namespace App\Services\Kitchen\Source;

use RuntimeException;

/** The collector refused to read a Quinos source (safety guard). The reason is a short code. */
final class SourceRefusedException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
