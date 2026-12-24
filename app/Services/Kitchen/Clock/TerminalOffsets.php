<?php

namespace App\Services\Kitchen\Clock;

use App\Models\Kitchen\ActivityEvent;
use Illuminate\Support\Carbon;

/**
 * Phase 6D reliability (Part E): terminal clocks relative to one another, measured from evidence already stored. Nothing is
 * changed on any terminal, in Windows or in Quinos.
 *
 * Method. Quinos stamps an activity-log row with the writing terminal's clock when it writes the row, and numbers the rows
 * in the order they were written (auto-increment). So for two rows i < j written by terminals A and B:
 *   true(i) <= true(j)  =>  s_i - off_A <= s_j - off_B  =>  off_B - off_A <= s_j - s_i      (off = terminal clock - true time)
 * Over a day, the smallest s_j - s_i of such pairs bounds off_B - off_A from above, and the pairs the other way round bound
 * it from below. A bound is only as good as its tightest pair: with rows of both terminals close together (a busy day) the
 * range is a few seconds; with few rows it stays wide. Times are whole seconds, so each bound carries up to 1 s of rounding.
 *
 * Classification (per terminal, against the reference terminal):
 *  - measured      both bounds, range at most MEASURED_MAX_WIDTH seconds, at least MIN_PAIRS pairs each way: the centre of the
 *                  range may be used to correct this terminal's times (corrected = source - offset);
 *  - bounded       both bounds, but the range is wider: shown, never used to correct;
 *  - one_sided     only one bound;
 *  - inconsistent  the bounds contradict each other (a row not stamped when written): shown, never used;
 *  - unknown       no pairs with the reference terminal that day.
 * The relative offset says nothing about true time; ClockEvidence (collector bounds) does, for continuous collection only.
 */
final class TerminalOffsets
{
    public const MEASURED_MAX_WIDTH = 120;
    public const MIN_PAIRS = 5;

    /** @var array<string, array<string, mixed>> per date, within one process (a check run) */
    private array $cache = [];

    /**
     * @return array{date: string, reference: ?string, events: int, terminals: array<string, array{lo: ?int, hi: ?int, offset: ?int, width: ?int,
     *     pairs_below: int, pairs_above: int, events: int, confidence: string}>}
     */
    public function forDate(string $date, ?string $reference = null): array
    {
        $key = $date . '|' . ($reference ?? '');
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $from = Carbon::parse($date)->startOfDay()->format('Y-m-d H:i:s');
        $to = Carbon::parse($date)->addDay()->startOfDay()->format('Y-m-d H:i:s');
        $rows = ActivityEvent::query()->whereNotNull('terminal')->whereNotNull('source_at')
            ->where('source_at', '>=', $from)->where('source_at', '<', $to)->orderBy('quinos_activity_log_id')
            ->toBase()->get(['terminal', 'source_at']);

        return $this->cache[$key] = self::measure($date, $rows->map(fn ($r) => [(string) $r->terminal, (int) strtotime((string) $r->source_at)])->all(), $reference);
    }

    /**
     * @param list<array{0: string, 1: int}> $rows terminal and Unix source time, in write (log id) order
     * @return array<string, mixed>
     */
    public static function measure(string $date, array $rows, ?string $reference = null): array
    {
        $count = [];
        foreach ($rows as [$t]) {
            $count[$t] = ($count[$t] ?? 0) + 1;
        }
        if ($reference === null || ! isset($count[$reference])) {
            arsort($count);
            $reference = array_key_first($count);
        }
        $out = ['date' => $date, 'reference' => $reference, 'events' => count($rows), 'terminals' => []];
        if ($reference === null) {
            return $out;
        }
        // hiTR[T]: min over rows j of T of (s_j - latest earlier s of R)  => off_T - off_R <= hiTR
        // hiRT[T]: min over rows j of R of (s_j - latest earlier s of T)  => off_R - off_T <= hiRT, so off_T - off_R >= -hiRT
        $latest = [];
        $hiTR = $hiRT = $nTR = $nRT = [];
        foreach ($rows as [$t, $s]) {
            if ($t === $reference) {
                foreach ($latest as $other => $ls) {
                    if ($other !== $reference) {
                        $hiRT[$other] = min($hiRT[$other] ?? PHP_INT_MAX, $s - $ls);
                        $nRT[$other] = ($nRT[$other] ?? 0) + 1;
                    }
                }
            } elseif (isset($latest[$reference])) {
                $hiTR[$t] = min($hiTR[$t] ?? PHP_INT_MAX, $s - $latest[$reference]);
                $nTR[$t] = ($nTR[$t] ?? 0) + 1;
            }
            $latest[$t] = max($latest[$t] ?? PHP_INT_MIN, $s);
        }
        foreach ($count as $t => $n) {
            if ($t === $reference) {
                $out['terminals'][$t] = ['lo' => 0, 'hi' => 0, 'offset' => 0, 'width' => 0, 'pairs_below' => 0, 'pairs_above' => 0, 'events' => $n, 'confidence' => 'reference'];
                continue;
            }
            $hi = $hiTR[$t] ?? null;
            $lo = isset($hiRT[$t]) ? -$hiRT[$t] : null;
            $confidence = match (true) {
                $hi === null && $lo === null => 'unknown',
                $hi === null || $lo === null => 'one_sided',
                $lo > $hi + 2 => 'inconsistent',
                $hi - $lo <= self::MEASURED_MAX_WIDTH && ($nTR[$t] ?? 0) >= self::MIN_PAIRS && ($nRT[$t] ?? 0) >= self::MIN_PAIRS => 'measured',
                default => 'bounded',
            };
            $out['terminals'][$t] = ['lo' => $lo, 'hi' => $hi,
                'offset' => $lo !== null && $hi !== null && $confidence !== 'inconsistent' ? (int) round(($lo + $hi) / 2) : null,
                'width' => $lo !== null && $hi !== null ? $hi - $lo : null, 'pairs_below' => $nRT[$t] ?? 0, 'pairs_above' => $nTR[$t] ?? 0,
                'events' => $n, 'confidence' => $confidence];
        }
        ksort($out['terminals']);

        return $out;
    }

    /** The latest day with stored activity events (the System Health diagnostic's default), or null. */
    public static function latestDate(): ?string
    {
        $at = ActivityEvent::query()->whereNotNull('terminal')->max('source_at');

        return $at === null ? null : substr((string) $at, 0, 10);
    }

    /**
     * A terminal time placed on the reference terminal's clock, when the offset is measured; otherwise the source time
     * unchanged, with the reason. Never changes the stored source time.
     *
     * @return array{source_at: ?string, terminal: ?string, corrected_at: ?string, offset_seconds: ?int, offset_range: ?array, confidence: string, reference: ?string}
     */
    public function correct(?string $terminal, ?string $sourceAt): array
    {
        $base = ['source_at' => $sourceAt, 'terminal' => $terminal, 'corrected_at' => null, 'offset_seconds' => null, 'offset_range' => null,
            'confidence' => 'unknown', 'reference' => null];
        if ($terminal === null || $terminal === '' || $sourceAt === null) {
            return $base;
        }
        $m = $this->forDate(substr($sourceAt, 0, 10));
        $t = $m['terminals'][$terminal] ?? null;
        $base['reference'] = $m['reference'];
        if ($t === null) {
            return $base;
        }
        $base['confidence'] = $t['confidence'];
        $base['offset_range'] = [$t['lo'], $t['hi']];
        if (in_array($t['confidence'], ['measured', 'reference'], true)) {
            $base['offset_seconds'] = $t['offset'];
            $base['corrected_at'] = date('Y-m-d H:i:s', strtotime($sourceAt) - (int) $t['offset']);
        }

        return $base;
    }
}
