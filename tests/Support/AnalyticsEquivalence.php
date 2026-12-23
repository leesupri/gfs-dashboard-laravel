<?php

namespace Tests\Support;

use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use Tests\Support\AnalyticsReference\AnalyticsDataset as ReferenceDataset;
use Tests\Support\AnalyticsReference\KitchenMetrics as ReferenceMetrics;

/**
 * Phase 6C.1A: the optimised calculation compared with the frozen Phase 6C.1 calculation (tests/Support/AnalyticsReference),
 * figure by figure, with strict types (a 2.0 is not a 2). The only intentional output difference is the window's
 * day_definition label (phase6c1a-implementation.md, reconciliation); everything else must be identical.
 * The per-day states of the same window, merged, must give exactly the same figures as the window computed directly.
 */
trait AnalyticsEquivalence
{
    /** @param array<string, mixed>|null $actual the optimised result already computed (null: computed here) */
    protected function assertSameAsReference(AnalyticsWindow $w, array $opt = [], ?array $actual = null, int $chunk = 2, string $label = ''): array
    {
        $metrics = new KitchenMetrics(new AnalyticsDataset($chunk));
        $actual ??= $metrics->cohort($w, $opt);
        $reference = (new ReferenceMetrics(new ReferenceDataset($chunk)))->cohort($w, $opt);
        $this->assertSame(self::canonical($reference), self::canonical($actual), "optimised = Phase 6C.1 reference {$label}");

        $merged = $metrics->fromStates($w, $opt, $metrics->cohortByDay($w, $opt));
        $this->assertSame(self::canonical($actual, false), self::canonical($merged, false), "per-day states merged = direct {$label}");

        return $actual;
    }

    /** Activity and oversight: optimised = reference (activity is aggregated in SQL since Phase 6C.1A). */
    protected function assertWindowFiguresSameAsReference(AnalyticsWindow $w, string $label = ''): void
    {
        $metrics = new KitchenMetrics(new AnalyticsDataset());
        $reference = new ReferenceMetrics(new ReferenceDataset());
        $this->assertSame(self::canonical($reference->activity($w)), self::canonical($metrics->activity($w)), "activity = reference {$label}");
        $this->assertSame(self::canonical($reference->oversight($w)), self::canonical($metrics->oversight($w)), "oversight = reference {$label}");
    }

    /** Keys sorted at every level (an associative array's order carries no meaning); the intentional label difference removed. */
    protected static function canonical(array $r, bool $dropLabel = true): array
    {
        if ($dropLabel) {
            unset($r['window']['day_definition']);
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
