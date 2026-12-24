<?php

namespace App\Services\Kitchen\Monitor;

use RuntimeException;

/**
 * Phase 6C.2F: a work item the builder planned is invalid or conflicts with another planned item. Thrown before
 * anything is written, so the builder's transaction (and the collector cycle around it) rolls back; never skipped.
 */
final class WorkItemIntegrityException extends RuntimeException
{
}
