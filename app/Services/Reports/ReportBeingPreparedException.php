<?php

namespace App\Services\Reports;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page asked for figures that cannot be calculated for it right now without adding load to
 * Quinos, and there is no earlier result within its stale limit to show instead:
 *
 *   preparing – the same figures are already being calculated by another request;
 *   busy      – foreground_heavy_slots heavy calculations are already running (Phase 2.2).
 *
 * The visitor gets a short page (503 + Retry-After). It retries by itself at most
 * MAX_AUTO_RETRIES times with growing intervals (capped at MAX_RETRY_SECONDS), then waits for a
 * manual "Check now". Contains no report data, parameters, staff or SQL details.
 */
class ReportBeingPreparedException extends RuntimeException
{
    public const PREPARING = 'preparing';
    public const BUSY      = 'busy';

    public const MAX_AUTO_RETRIES  = 3;
    public const MAX_RETRY_SECONDS = 60;

    public readonly int $retryAfter;

    public function __construct(public readonly string $reportName, int $retryAfter = 10, public readonly string $reason = self::PREPARING)
    {
        $this->retryAfter = max(1, min(self::MAX_RETRY_SECONDS, $retryAfter));
        parent::__construct($reason === self::BUSY ? 'Report calculation capacity busy' : 'Report is being prepared');
    }

    /** Expected, not an error: nothing to log. */
    public function report(): void
    {
    }

    /** Auto-retry delays in seconds (bounded, growing). */
    public function retrySchedule(): array
    {
        $out = [];
        for ($n = 0; $n < self::MAX_AUTO_RETRIES; $n++) {
            $out[] = min(self::MAX_RETRY_SECONDS, $this->retryAfter * (2 ** $n));
        }

        return $out;
    }

    public function render(Request $request): Response
    {
        $headers = ['Retry-After' => (string) $this->retryAfter, 'Cache-Control' => 'no-store'];
        $message = $this->reason === self::BUSY
            ? 'Several large reports are being calculated right now. Please try again shortly.'
            : 'This report is being prepared. Please try again shortly.';

        if ($request->expectsJson()) {
            return response()->json([
                'status'      => $this->reason,
                'message'     => $message,
                'retry_after' => $this->retryAfter,
            ], 503, $headers);
        }

        return response()->view('errors.report-preparing', [
            'reportName' => $this->reportName,
            'reason'     => $this->reason,
            'retryAfter' => $this->retryAfter,
            'schedule'   => $this->retrySchedule(),
        ], 503, $headers);
    }
}
