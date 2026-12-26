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
            } elseif (self::pausedAt($last)) {
                // Phase 6E.4B: the integrity check saw the scheduled collector switched off by configuration during this gap
                $reason = self::REASON_DISABLED;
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

    /**
     * Gaps between periods that END at or after $since, and (with $until) BEGIN at or before $until.
     *
     * Phase 6E.4B: a gap keeps its original start however long ago it began. Before, only periods ending after $since were
     * read, so a gap whose preceding period ended before $since (a 32-hour stop seen in a 24-hour window) was dropped once
     * collection resumed. The period before the window is now read as well. A gap still in progress (the stream has not
     * succeeded since) is not a gap between periods: see current().
     *
     * @return list<array{from: string, to: string, reason: ?string}>
     */
    public function gaps(string $stream, string $since, ?string $until = null): array
    {
        $periods = CoveragePeriod::query()->where('stream', $stream)
            ->where(fn ($q) => $q->whereNull('covered_to')->orWhere('covered_to', '>=', $since))
            ->orderBy('covered_from')->orderBy('id')->get();
        $before = CoveragePeriod::query()->where('stream', $stream)->whereNotNull('covered_to')->where('covered_to', '<', $since)
            ->orderByDesc('covered_to')->orderByDesc('id')->first();
        if ($before !== null) {
            $periods->prepend($before);
        }
        $gaps = [];
        $prev = null;
        foreach ($periods as $p) {
            if ($prev !== null && $prev->covered_to !== null) {
                $g = ['from' => $prev->covered_to->format('Y-m-d H:i:s'), 'to' => $p->covered_from->format('Y-m-d H:i:s'),
                    'reason' => $prev->ended_reason];
                if ($g['to'] >= $since && ($until === null || $g['from'] <= $until)) {
                    $gaps[] = $g;
                }
            }
            $prev = $p;
        }

        return $gaps;
    }

    /**
     * The interruption in progress, if the stream's last success is older than the coverage limit: it has a start (the
     * last success) and no end yet. Null while the stream is monitored.
     *
     * @return array{from: string, to: null, reason: string}|null
     */
    public function current(string $stream, ?string $lastSuccess, string $now): ?array
    {
        if ($lastSuccess === null || Carbon::parse($now)->diffInSeconds(Carbon::parse($lastSuccess), true) <= $this->maxLagSeconds) {
            return null;
        }
        if (! CoveragePeriod::query()->where('stream', $stream)->whereNull('covered_to')->exists()) {
            return null;
        }

        return ['from' => Carbon::parse($lastSuccess)->format('Y-m-d H:i:s'), 'to' => null, 'reason' => self::paused() ? self::REASON_DISABLED : 'not_running'];
    }

    public const REASON_DISABLED = 'collector_disabled';

    /**
     * Phase 6E.4B: the scheduled collector is switched off by configuration (KITCHEN_COLLECTOR_ENABLED=false) after it had
     * been running on the schedule. Manual and development runs never count, so a stopped manual run stays "stopped".
     */
    public static function paused(): bool
    {
        if ((bool) config('kitchen.collector.enabled')) {
            return false;
        }

        return \App\Models\Kitchen\CollectorRun::query()->where('status', '!=', 'skipped_locked')->orderByDesc('id')->value('trigger') === 'scheduled';
    }

    /** Was a pause recorded by the integrity check that covers the gap starting at $lastSuccess? */
    private static function pausedAt(Carbon $lastSuccess): bool
    {
        $since = (CollectorState::query()->find(self::PAUSE_STATE)?->extra ?? [])['collector_paused_since'] ?? null;

        return is_string($since) && Carbon::parse($since)->gte($lastSuccess->copy()->subSeconds(60));
    }

    /** The collector state row the integrity check keeps its own notes in (IntegrityChecker::STATE_STREAM). */
    public const PAUSE_STATE = 'integrity_check';
}
