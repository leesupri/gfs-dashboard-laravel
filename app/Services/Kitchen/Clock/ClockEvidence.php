<?php

namespace App\Services\Kitchen\Clock;

use App\Models\Kitchen\TerminalClock;
use Illuminate\Support\Carbon;

/**
 * Terminal clock evidence from collector observations (exception-management.md, 5.3).
 *
 * A row stamped by a terminal with source time s and first seen by the collector at o was
 * stamped no later than o, so the terminal's offset (terminal clock minus true time) is at
 * least s - o: a CERTAIN lower bound, even for rows that became visible late. The bound s - p
 * (p = previous successful cycle) holds only for rows stamped when written and visible at once,
 * so it is kept as an ESTIMATE, from activity-log rows only (sales lines are stamped when added
 * on the POS, before they are saved).
 *
 * Samples are taken only from rows newly read in a continuous, non-backlog incremental read.
 */
final class ClockEvidence
{
    /** @var array<string, array{min: ?int, max: ?int, n: int, nu: int}> */
    private array $pending = [];

    public function sample(?string $terminal, ?string $sourceAt, string $observedAt, ?string $previousCycleAt, bool $upperValid): void
    {
        if ($terminal === null || $terminal === '' || $sourceAt === null || $previousCycleAt === null) {
            return;
        }
        $s = Carbon::parse($sourceAt)->getTimestamp();
        $lower = $s - Carbon::parse($observedAt)->getTimestamp();
        $upper = $s - Carbon::parse($previousCycleAt)->getTimestamp();

        $p = $this->pending[$terminal] ?? ['min' => null, 'max' => null, 'n' => 0, 'nu' => 0];
        $p['min'] = $p['min'] === null ? $lower : max($p['min'], $lower);
        $p['n']++;
        if ($upperValid) {
            $p['max'] = $p['max'] === null ? $upper : min($p['max'], $upper);
            $p['nu']++;
        }
        $this->pending[$terminal] = $p;
    }

    /** Merge this cycle's samples into the per-terminal, per-day records. */
    public function flush(string $now): int
    {
        $date = substr($now, 0, 10);
        foreach ($this->pending as $terminal => $p) {
            $row = TerminalClock::query()->firstOrNew(['terminal' => mb_substr($terminal, 0, 120), 'method' => 'collector_bound', 'sample_date' => $date]);
            if (! $row->exists) {
                $row->fill(['valid_from' => $now, 'sample_count' => 0, 'upper_sample_count' => 0]);
            }
            $row->offset_min_seconds = $row->offset_min_seconds === null ? $p['min'] : max((int) $row->offset_min_seconds, (int) $p['min']);
            if ($p['max'] !== null) {
                $row->offset_max_seconds = $row->offset_max_seconds === null ? $p['max'] : min((int) $row->offset_max_seconds, (int) $p['max']);
            }
            $row->sample_count = (int) $row->sample_count + $p['n'];
            $row->upper_sample_count = (int) $row->upper_sample_count + $p['nu'];
            $row->measured_at = $now;
            $row->save();
        }
        $n = count($this->pending);
        $this->pending = [];

        return $n;
    }

    public function discard(): void
    {
        $this->pending = [];
    }

    /** Record the database server's clock against the portal clock. */
    public function serverOffset(?string $serverNow, string $now): ?int
    {
        return $serverNow === null ? null : Carbon::parse($serverNow)->getTimestamp() - Carbon::parse($now)->getTimestamp();
    }

    /**
     * Known offset for a terminal on a date: a certain lower bound above the threshold means the
     * terminal clock is fast by at least that much.
     *
     * @return array{known: bool, min: ?int, max: ?int, samples: int}
     */
    public static function known(string $terminal, string $date, int $threshold): array
    {
        $row = TerminalClock::query()->where('terminal', $terminal)->where('method', 'collector_bound')->where('sample_date', $date)->first();
        if ($row === null) {
            return ['known' => false, 'min' => null, 'max' => null, 'samples' => 0];
        }
        $min = $row->offset_min_seconds;

        return ['known' => $min !== null && $min > $threshold, 'min' => $min, 'max' => $row->offset_max_seconds, 'samples' => (int) $row->sample_count];
    }
}
