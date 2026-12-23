<?php

namespace App\Services\Kitchen\Service;

use RuntimeException;

/** Rolls back a whole service request (nothing is saved) and carries the per-item answer. */
final class ServiceRefused extends RuntimeException
{
    /** @param array<string, mixed> $response */
    public function __construct(public readonly array $response)
    {
        parent::__construct((string) ($response['message'] ?? 'Refused.'));
    }
}
