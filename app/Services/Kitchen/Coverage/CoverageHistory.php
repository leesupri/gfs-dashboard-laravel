<?php

namespace App\Services\Kitchen\Coverage;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Collector\KitchenCollector;
use Illuminate\Support\Carbon;

/**
 * Phase 6E.4B (Part B): the history of monitoring interruptions, for System Health and its search.
 *
 * An interruption is a gap between coverage periods on one or more collector streams (streams that stopped together are
 * one interruption). Every interruption keeps its original start and end, however old: the coverage periods are never
 * changed. One that has not ended is "current"; one the collector came back from is "recovered"; one recorded while the
 * scheduled collector was switched off by configuration is a "pause", not an unexpected outage.
 *
 * Records whose Quinos time falls in a recovered interruption were read after it ended, by catch-up: they are counted as
 * collected afterwards and are never live monitoring. Quinos times are terminal clocks, so these counts are approximate at
 * the edges of the interruption.
 */
final class CoverageHistory
{
    private const TS = 'Y-m-d H:i:s';

    public function __construct(private readonly CoverageTracker $coverage)
    {
    }

    public static function make(): self
    {
        return new self(new CoverageTracker((int) config('kitchen.collector.coverage_max_lag_seconds')));
    }

    /**
     * Interruptions overlapping [$from, $to], newest first.
     *
     * @param array{state?: string, min_seconds?: int} $filter state: current, recovered, paused (or empty for all)
     * @return list<array<string, mixed>>
     */
    public function interruptions(string $from, string $to, string $now, array $filter = []): array
    {
        $raw = [];
        foreach (KitchenCollector::COVERAGE_STREAMS as $stream) {
            foreach ($this->coverage->gaps($stream, $from, $to) as $g) {
                $raw[] = $g + ['stream' => $stream];
            }
            $last = CollectorState::query()->find($stream)?->last_success_at?->format(self::TS);
            $cur = $this->coverage->current($stream, $last, $now);
            if ($cur !== null && $cur['from'] <= $to) {
                $raw[] = $cur + ['stream' => $stream];
            }
        }
        $out = [];
        foreach (array_reverse(self::merge($raw)) as $m) {
            $reasons = array_keys($m['reasons']);
            $state = self::state($m['to'] === null, $reasons === [CoverageTracker::REASON_DISABLED]);
            $end = $m['to'] ?? $now;
            $seconds = (int) Carbon::parse($end)->diffInSeconds(Carbon::parse($m['from']), true);
            if (isset($filter['min_seconds']) && $seconds < $filter['min_seconds']) {
                continue;
            }
            if (($filter['state'] ?? '') !== '' && ! in_array($filter['state'], self::statesFor($state), true)) {
                continue;
            }
            $out[] = ['from' => $m['from'], 'to' => $m['to'], 'seconds' => $seconds, 'state' => $state, 'reasons' => $reasons,
                'streams' => array_keys($m['streams']), 'spans_midnight' => substr($m['from'], 0, 10) !== substr($end, 0, 10)];
        }

        return $out;
    }

    /**
     * What was read afterwards for one interruption (catch-up), and the exception that records it. Two indexed counts and
     * one lookup per interruption: call it only for the interruptions shown.
     *
     * @param array<string, mixed> $i one row of interruptions()
     * @return array{kitchen_lines: int, sales_lines: int, exception: ?ExceptionCase}
     */
    public function detail(array $i): array
    {
        $to = $i['to'];
        $kitchen = $to === null ? 0 : SourceLine::query()->whereBetween('source_created_at', [$i['from'], $to])->where('first_seen_at', '>=', $to)->count();
        $sales = $to === null ? 0 : SalesLineSnapshot::query()->whereBetween('source_created_at', [$i['from'], $to])->where('first_seen_at', '>=', $to)->count();

        return ['kitchen_lines' => $kitchen, 'sales_lines' => $sales,
            'exception' => ExceptionCase::query()->where('fingerprint', 'COL_COVERAGE_GAP|' . $i['from'])->first(['id', 'reference', 'status', 'severity'])];
    }

    /**
     * Streams whose gaps overlap form one interruption.
     *
     * @param list<array{from: string, to: ?string, reason: ?string, stream: string}> $raw
     * @return list<array{from: string, to: ?string, streams: array<string, true>, reasons: array<string, true>}>
     */
    private static function merge(array $raw): array
    {
        usort($raw, fn ($a, $b) => $a['from'] <=> $b['from']);
        $merged = [];
        foreach ($raw as $g) {
            $i = count($merged) - 1;
            $reason = (string) ($g['reason'] ?? 'unknown');
            if ($i >= 0 && $g['from'] <= ($merged[$i]['to'] ?? '9999')) {
                $merged[$i]['to'] = $merged[$i]['to'] === null || $g['to'] === null ? null : max($merged[$i]['to'], $g['to']);
                $merged[$i]['streams'][$g['stream']] = true;
                $merged[$i]['reasons'][$reason] = true;
                continue;
            }
            $merged[] = ['from' => $g['from'], 'to' => $g['to'], 'streams' => [$g['stream'] => true], 'reasons' => [$reason => true]];
        }

        return $merged;
    }

    private static function state(bool $ongoing, bool $paused): string
    {
        if ($ongoing) {
            return $paused ? 'paused' : 'current';
        }

        return $paused ? 'paused_ended' : 'recovered';
    }

    /** @return list<string> the filter values a state answers to */
    private static function statesFor(string $state): array
    {
        return match ($state) {
            'current' => ['current'],
            'paused' => ['paused', 'current'],
            'paused_ended' => ['paused', 'recovered'],
            default => ['recovered'],
        };
    }

    /** Plain wording for a stored reason. */
    public static function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'collector_stopped' => 'Collector stopped',
            'quinos_unreachable' => 'Quinos unreachable',
            'app_db_error' => 'Portal database error',
            'not_running' => 'Collector not running',
            CoverageTracker::REASON_DISABLED => 'Paused by configuration',
            default => 'Cause not recorded',
        };
    }
}
