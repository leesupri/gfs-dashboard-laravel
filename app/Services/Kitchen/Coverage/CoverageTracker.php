<?php

namespace App\Services\Kitchen\Coverage;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\CoveragePeriod;
use Illuminate\Support\Carbon;

/**
 * Monitoring coverage per stream (docs/kitchen-operations/exception-management.md, 10).
 *
 * A period is open while the stream keeps succeeding with gaps no longer than
 * kitchen.collector.coverage_max_lag_seconds. A longer gap closes the period at the last
 * success, with the reason (the last error recorded in the gap, otherwise collector_stopped),
 * and the next success opens a new one. Absence of a record outside coverage proves nothing.
 */
final class CoverageTracker
{
    public function __construct(private readonly int $maxLagSeconds)
    {
    }

    /** Call after a successful stream step, BEFORE the state's last_success_at is updated. */
    public function succeeded(string $stream, string $now, ?CollectorState $before, ?CollectorState $global = null): void
    {
        $open = CoveragePeriod::query()->where('stream', $stream)->whereNull('covered_to')->orderByDesc('id')->first();
        $last = $before?->last_success_at;

        if ($open !== null && $last !== null && Carbon::parse($now)->diffInSeconds($last, true) > $this->maxLagSeconds) {
            $reason = 'collector_stopped';
            if ($global?->last_error_at !== null && $global->last_error_at->gt($last)) {
                $reason = match ($global->last_error_code) {
                    'connection_refused', 'connection_timeout', 'host_unknown', 'connection_lost', 'auth_failed' => 'quinos_unreachable',
                    'app_db_error' => 'app_db_error',
                    default => 'unknown',
                };
            }
            $open->forceFill(['covered_to' => $last->format('Y-m-d H:i:s'), 'ended_reason' => $reason])->save();
            $open = null;
        }

        if ($open === null) {
            CoveragePeriod::query()->create(['stream' => $stream, 'covered_from' => $now]);
        }
    }

    /** Was the stream monitored at this moment? $lastSuccess bounds an ongoing period. */
    public function covered(string $stream, ?string $at, ?string $lastSuccess): bool
    {
        if ($at === null) {
            return false;
        }

        return CoveragePeriod::query()->where('stream', $stream)->where('covered_from', '<=', $at)
            ->where(function ($q) use ($at, $lastSuccess) {
                $q->where('covered_to', '>=', $at);
                if ($lastSuccess !== null && $at <= $lastSuccess) {
                    $q->orWhereNull('covered_to');
                }
            })->exists();
    }

    /** @return list<array{from: string, to: ?string, reason: ?string}> gaps between periods since $since */
    public function gaps(string $stream, string $since): array
    {
        $periods = CoveragePeriod::query()->where('stream', $stream)
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $since))
            ->orderBy('covered_from')->get();
        $gaps = [];
        $prev = null;
        foreach ($periods as $p) {
            if ($prev !== null && $prev->covered_to !== null) {
                $gaps[] = ['from' => $prev->covered_to->format('Y-m-d H:i:s'), 'to' => $p->covered_from->format('Y-m-d H:i:s'),
                    'reason' => $prev->ended_reason];
            }
            $prev = $p;
        }

        return $gaps;
    }
}
