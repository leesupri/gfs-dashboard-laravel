<?php

namespace App\Services\Kitchen\Recovery;

use RuntimeException;

/**
 * A recovery action that was refused, with a stable code for the page and the tests:
 * blocked, stale_preview, source_changed, superseded, overlapping, repeat_requires_confirmation,
 * repeat_reason, stale, invalid_status, review_required, self_authorise, already_handed_off,
 * not_permitted, out_of_scope, invalid.
 */
final class RecoveryRefused extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $reason, string $message, public readonly int $status = 409, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
