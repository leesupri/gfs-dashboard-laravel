<?php

namespace Tests\Support;

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use Tests\Support\AnalyticsReference\AnalyticsDataset as ReferenceDataset;
use Tests\Support\AnalyticsReference\KitchenMetrics as ReferenceMetrics;

/**
 * Phase 6C.1A: the optimised calculation compared with the frozen Phase 6C.1 calculation (tests/Support/AnalyticsReference),
 * figure by figure, with strict types (a 2.0 is not a 2). The intentional output differences are the window's
 * day_definition label (phase6c1a-implementation.md, reconciliation), the Phase 6C.2 V10 block (not in the reference)
 * and, under a station scope only, Q7/Q8 (6C.2 counts only recovery cases at stations in scope); and the Phase 6C.3
 * refinement of T2/Q1 (refinedReference()): work whose timing was not observed live, or Observation Only work, is never
 * counted as awaiting acknowledgement or overdue. That difference is applied to the reference exactly, requirement by
 * requirement, from the facts; everything else must be identical.
 * The per-day states of the same window, merged, must give exactly the same figures as the window computed directly.
 */
trait AnalyticsEquivalence
{
    /** @param array<string, mixed>|null $actual the optimised result already computed (null: computed here) */
    protected function assertSameAsReference(AnalyticsWindow $w, array $opt = [], ?array $actual = null, int $chunk = 2, string $label = ''): array
    {
        $metrics = new KitchenMetrics(new AnalyticsDataset($chunk));
        $actual ??= $metrics->cohort($w, $opt);
        $reference = $this->refinedReference((new ReferenceMetrics(new ReferenceDataset($chunk)))->cohort($w, $opt), $w, $opt);
        $ref = self::canonical($reference);
        $opt2 = self::canonical($actual);
        if (($opt['scope'] ?? null) !== null) {
            // Phase 6C.2: under a scope Q7/Q8 count only recovery cases at stations in scope; the 6C.1 reference counted
            // every case of a visible send (another station's information). Unscoped, they must still be identical.
            unset($ref['quality']['Q7_recovery_requests'], $ref['quality']['Q8_recovery_receipt_reported'],
                $opt2['quality']['Q7_recovery_requests'], $opt2['quality']['Q8_recovery_receipt_reported']);
        }
        $this->assertSame($ref, $opt2, "optimised = Phase 6C.1 reference {$label}");

        $merged = $metrics->fromStates($w, $opt, $metrics->cohortByDay($w, $opt));
        $this->assertSame(self::canonical($actual, false), self::canonical($merged, false), "per-day states merged = direct {$label}");

        return $actual;
    }

    /**
     * The frozen reference with the Phase 6C.3 T2/Q1 refinement and the Phase 6C.4 eligible-work rule for Q2-Q4 applied
     * (phase6c4-implementation.md, Part B: a historical import with no staff action leaves Q2, Q3 and Q4, disclosed as
     * excluded; the reference itself is never edited). The 6C.3 rule (phase6c3-implementation.md, 6.3): an
     * unacknowledged live requirement whose timing basis is not observed/scheduled (historical import, outside coverage,
     * replayed, unavailable) was counted by the reference as T2 outstanding (and Q1 overdue when past the threshold); it
     * is now excluded `not_observed_live`, never awaiting acknowledgement. Observation Only work is excluded
     * `observation_only` (the reference predates the mode; the mixed history has none, asserted here).
     */
    private function refinedReference(array $ref, AnalyticsWindow $w, array $opt): array
    {
        $scope = $opt['scope'] ?? null;
        $threshold = (int) ($opt['ack_threshold_seconds'] ?? config('kitchen.monitor.ack.overdue_seconds', 300));
        $asOf = $w->asOfTimestamp();
        $moved = [];
        $overdue = 0;
        // Phase 6C.4 (eligible work only): the rule restated here from its definition, independently of CohortState.
        $acted = static fn (array $r): bool => $r['acknowledged_at'] !== null || $r['prep_started_at'] !== null || $r['first_ready_at'] !== null || $r['ready_at'] !== null;
        $live = static fn (array $r): bool => in_array($r['timing_basis'], ['observed', 'scheduled'], true);
        $prep = ['n' => 0, 'ready' => 0];
        $coll = ['n' => 0, 'done' => 0];
        $serve = ['n' => 0, 'done' => 0];
        foreach ((new AnalyticsDataset())->cohort($w, $scope, null) as $chunk) {
            foreach ($chunk['items'] as $f) {
                if ($f['active_m'] <= 0) {
                    continue;
                }
                $anyAction = ($f['service']['timeline'] ?? []) !== [];
                foreach ($f['requirements'] as $r) {
                    if (! $r['counted']) {
                        continue;
                    }
                    $anyAction = $anyAction || $acted($r);
                    if (! $r['visible']) {
                        continue;
                    }
                    $this->assertNotSame('observation', $r['mode'], 'the frozen reference predates Observation Only');
                    if ($r['tracked'] && ! $live($r) && ! $acted($r)) {
                        $prep['n']++;
                        $prep['ready'] += $r['status'] === 'ready' ? 1 : 0;
                    }
                    if ($r['acknowledged_at'] !== null || $r['eligible_at'] === null || $live($r)) {
                        continue;
                    }
                    $eligible = strtotime($r['eligible_at']);
                    if ($eligible > $asOf) {
                        continue;
                    }
                    $moved[$r['station_key']] = ($moved[$r['station_key']] ?? 0) + 1;
                    $overdue += $asOf - $eligible > $threshold ? 1 : 0;
                }
                // Item level: a historical import (observed late, no staff action, no service event) has no service to judge.
                if ($f['visibility'] !== 'full' || ! $f['observed_late'] || $anyAction) {
                    continue;
                }
                $mode = $f['service_mode'] ?? 'not_recorded';
                $c = $f['service']['counters_m'] ?? \App\Services\Kitchen\Analytics\CohortState::ZERO_COUNTERS;
                if ($mode === 'full' || $mode === 'takeaway') {
                    $coll['n']++;
                    $coll['done'] += $c['collected'] - $c['released'] + $c['direct'] >= $f['active_m'] ? 1 : 0;
                }
                if ($mode !== 'not_recorded') {
                    $serve['n']++;
                    $serve['done'] += $c['served'] + $c['direct'] >= $f['active_m'] ? 1 : 0;
                }
            }
        }
        $less = static function (array $q, int $n, int $num): array {
            $q['numerator'] -= $num;
            $q['denominator'] -= $n;
            $q['rate'] = $q['denominator'] > 0 ? round($q['numerator'] / $q['denominator'], 4) : null;

            return $q;
        };
        $ref['quality']['Q2_preparation_completion'] = $less($ref['quality']['Q2_preparation_completion'], $prep['n'], $prep['ready'])
            + ['excluded' => ['not_observed_live' => $prep['n']]];
        $ref['quality']['Q3_collection_completion'] = $less($ref['quality']['Q3_collection_completion'], $coll['n'], $coll['done'])
            + ['excluded' => ['not_observed_live' => $coll['n'], 'observation_only' => 0]];
        $ref['quality']['Q4_serving_completion'] = $less($ref['quality']['Q4_serving_completion'], $serve['n'], $serve['done'])
            + ['excluded' => ['not_observed_live' => $serve['n'], 'observation_only' => 0]];
        if ($moved === []) {
            return $ref;
        }
        $shift = static function (array $s, int $n): array {
            $s['outstanding'] -= $n;
            $s['excluded'] += $n;
            $s['excluded_by_reason']['not_observed_live'] = ($s['excluded_by_reason']['not_observed_live'] ?? 0) + $n;
            ksort($s['excluded_by_reason']);

            return $s;
        };
        $ref['time']['T2'] = $shift($ref['time']['T2'], array_sum($moved));
        foreach ($moved as $sk => $n) {
            $ref['time']['T2']['by_station'][$sk] = $shift($ref['time']['T2']['by_station'][$sk], $n);
        }
        $q1 = &$ref['quality']['Q1_ack_compliance'];
        $q1['overdue_open'] -= $overdue;
        $q1['denominator'] -= $overdue;
        $q1['rate'] = $q1['denominator'] > 0 ? round($q1['numerator'] / $q1['denominator'], 4) : null;
        unset($q1);

        return $ref;
    }

    /** Activity and oversight: optimised = reference (activity is aggregated in SQL since Phase 6C.1A). */
    protected function assertWindowFiguresSameAsReference(AnalyticsWindow $w, string $label = ''): void
    {
        $metrics = new KitchenMetrics(new AnalyticsDataset());
        $reference = new ReferenceMetrics(new ReferenceDataset());
        $this->assertSame(self::canonical($reference->activity($w)), self::canonical($metrics->activity($w)), "activity = reference {$label}");
        $this->assertSame(self::canonical($reference->oversight($w)), self::canonical($metrics->oversight($w)), "oversight = reference {$label}");
    }

    /**
     * Keys sorted at every level (an associative array's order carries no meaning); the intentional label difference
     * removed, and the figures added after the frozen reference (Phase 6C.2: V10 order completion, which the reference
     * never calculated) left out of the comparison with it.
     */
    protected static function canonical(array $r, bool $dropLabel = true): array
    {
        if ($dropLabel) {
            unset($r['window']['day_definition'], $r['volume']['V10_order_completion']);
        }

        return self::sortDeep($r);
    }

    private static function sortDeep(array $a): array
    {
        if (! array_is_list($a)) {
            ksort($a);
        }
        foreach ($a as $k => $v) {
            if (is_array($v)) {
                $a[$k] = self::sortDeep($v);
            }
        }

        return $a;
    }
}
