<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\TerminalSnapshot;
use App\Services\Kitchen\Sync\ConfigSync;

/**
 * When the Quinos configuration was actually observed (Phase 6C.2B, P1-1).
 *
 * The collector reads printers, items and terminals on its slow cycle and records each read as coverage
 * of the `config` stream (kitchen_coverage_periods). A period stays open while consecutive reads are
 * no further apart than the slow cycle plus the coverage lag; a longer interval (a collector outage)
 * closes it. Between two periods the configuration was NOT observed: a snapshot that is the same before
 * and after such a gap is "bracketed" (unchanged as far as can be seen; a change and revert inside the
 * gap cannot be excluded), and a snapshot that changed across it leaves the configuration of the gap
 * unknown: both the earlier and the later state are candidates. The last configuration seen before an
 * outage is never assumed to have stayed valid throughout it.
 *
 * Times before the first recorded config period (history collected before this phase) have no gap
 * information and keep the earlier interpretation (snapshot in force at that time).
 *
 * Read-only; the application database only. One instance per request, check run or collector cycle.
 */
final class ConfigObservation
{
    /** Interpretation of the configuration at a time. */
    public const OBSERVED = 'snapshot_at_send';   // a snapshot covering that time was observed

    public const BRACKETED = 'snapshot_bracketed';  // inside an observation gap, unchanged across it

    public const UNOBSERVED = 'config_unobserved';  // inside an observation gap, changed across it

    /** Every candidate configuration of the gap gives the same result. */
    public const AGREED = 'unobserved_agreed';

    /** Bases under which an expected route is known (confirmed) for detection. */
    public const CONFIRMED = [self::OBSERVED, self::BRACKETED, self::AGREED];

    /** @var list<array{from: string, to: string, reason: ?string}>|null */
    private ?array $gaps = null;

    public static function confirmed(?string $basis): bool
    {
        return in_array($basis, self::CONFIRMED, true);
    }

    /** @return list<array{from: string, to: string, reason: ?string}> ordered config observation gaps */
    public function gaps(): array
    {
        if ($this->gaps !== null) {
            return $this->gaps;
        }
        $this->gaps = [];
        $prev = null;
        foreach (CoveragePeriod::query()->where('stream', ConfigSync::STREAM)->orderBy('covered_from')->orderBy('id')->get() as $p) {
            if ($prev !== null && $prev->covered_to !== null) {
                $this->gaps[] = ['from' => $prev->covered_to->format('Y-m-d H:i:s'), 'to' => $p->covered_from->format('Y-m-d H:i:s'),
                    'reason' => $prev->ended_reason];
            }
            $prev = $p;
        }

        return $this->gaps;
    }

    /** The observation gap containing a time (strictly after the last read, before the next), or null. */
    public function gapAt(?string $at): ?array
    {
        if ($at === null) {
            return null;
        }
        foreach ($this->gaps() as $g) {
            if ($at > $g['from'] && $at < $g['to']) {
                return $g;
            }
        }

        return null;
    }

    /** Drop the cached gaps (the collector closed or opened a period). */
    public function refresh(): void
    {
        $this->gaps = null;
    }

    /**
     * The snapshot in force at a time, with its basis and, inside a gap where it changed, the later
     * candidate (`alt`, null when the entity disappeared).
     *
     * Bases: snapshot_at_send, snapshot_bracketed, config_unobserved, current_config (before the first
     * snapshot: observed after the time, never confirmed), none (never observed), gone (removed before).
     *
     * @template T of PrinterSnapshot|ItemRoutingSnapshot|TerminalSnapshot
     * @param list<T> $history ordered by observed_from
     * @return array{0: T|null, 1: string, 2: T|null}
     */
    public function pick(array $history, ?string $at): array
    {
        if ($history === []) {
            return [null, 'none', null];
        }
        if ($at === null) {
            return [end($history), 'current_config', null];
        }
        $gap = $this->gapAt($at);
        foreach ($history as $i => $s) {
            $from = $s->observed_from->format('Y-m-d H:i:s');
            $to = $s->observed_to?->format('Y-m-d H:i:s');
            if ($from <= $at && ($to === null || $at < $to)) {
                if ($gap === null) {
                    return [$s, self::OBSERVED, null];
                }
                // Inside an observation gap: unchanged when the snapshot still holds after the gap's closing read.
                if ($to === null || $to > $gap['to']) {
                    return [$s, self::BRACKETED, null];
                }

                return [$s, self::UNOBSERVED, $history[$i + 1] ?? null];
            }
        }
        $last = end($history);
        if ($last->observed_to !== null && $at >= $last->observed_to->format('Y-m-d H:i:s')) {
            return [null, 'gone', null];
        }
        // Before the first snapshot. Inside a gap that ends at the first read, the entity existed at that time
        // (it was sold or sent), but whether it looked like its first snapshot is not known.
        if ($gap !== null && $history[0]->observed_from->format('Y-m-d H:i:s') <= $gap['to']) {
            return [null, self::UNOBSERVED, $history[0]];
        }

        return [$history[0], 'current_config', null];
    }
}
