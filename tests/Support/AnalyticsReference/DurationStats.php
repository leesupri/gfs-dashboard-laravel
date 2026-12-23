<?php

namespace Tests\Support\AnalyticsReference;

use App\Services\Kitchen\Analytics\AnalyticsWindow;

/**
 * FROZEN REFERENCE: the Phase 6C.1 implementation, kept unchanged so the optimised calculation can be compared with it
 * metric by metric (phase6c1a-implementation.md, reconciliation). Never edit except to keep it running.
 *
 * Summary statistics of one duration metric (analytics-metric-dictionary.md, section 3).
 *
 * ONE percentile method everywhere: nearest rank. For n valid samples sorted ascending, the p-th percentile is the
 * sample at rank ceil(p/100 * n) (1-based). It is always an observed duration (never interpolated), it needs no
 * parameter, and it is reproducible in a spreadsheet with =SMALL(range, ROUNDUP(p/100*COUNT(range), 0)). The median is
 * P50 by the same rule (for an even n, the lower of the two middle samples), so the median never disagrees with
 * the percentile column.
 *
 * Only valid samples are summarised. A missing or untrustworthy timestamp is never replaced with zero: the sample is
 * excluded and counted under its reason, and work not finished yet is counted as outstanding. A genuine zero (two
 * steps recorded by one action, such as "acknowledge and start") is a valid sample.
 */
final class DurationStats
{
    /**
     * @param list<int> $samples valid durations in seconds
     * @param array<string, int> $excluded reason => samples excluded
     * @return array{n: int, avg: ?float, median: ?int, p90: ?int, p95: ?int, min: ?int, max: ?int, excluded: int,
     *     excluded_by_reason: array<string, int>, outstanding: int}
     */
    public static function of(array $samples, array $excluded = [], int $outstanding = 0): array
    {
        $n = count($samples);
        ksort($excluded);
        $base = ['n' => $n, 'avg' => null, 'median' => null, 'p90' => null, 'p95' => null, 'min' => null, 'max' => null,
            'excluded' => array_sum($excluded), 'excluded_by_reason' => array_filter($excluded), 'outstanding' => $outstanding];
        if ($n === 0) {
            return $base;
        }
        sort($samples, SORT_NUMERIC);

        return array_merge($base, [
            'avg' => round(array_sum($samples) / $n, 1),
            'median' => self::rank($samples, 50),
            'p90' => self::rank($samples, 90),
            'p95' => self::rank($samples, 95),
            'min' => $samples[0],
            'max' => $samples[$n - 1],
        ]);
    }

    /** Nearest-rank percentile (whole p, 1-100) of an ascending, non-empty list. Integer arithmetic: no float rounding at the boundary. */
    public static function rank(array $sorted, int $p): int
    {
        $n = count($sorted);
        $r = intdiv($p * $n + 99, 100);   // ceil(p * n / 100)

        return (int) $sorted[max(1, min($n, $r)) - 1];
    }
}
