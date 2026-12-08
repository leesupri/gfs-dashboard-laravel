<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use Throwable;

/**
 * Adaptive protection for BACKGROUND work, from the cache's own execution history
 * (report_cache_runs) and cheap SELECT 1 timings. It never changes a calculation, never makes
 * a report lighter than configured, and never blocks a visitor's page.
 *
 * Classification (classify): the typical time is the median of the report's most recent
 * calculations (samples, within window_hours; at least min_samples, so one isolated slow run
 * changes nothing). light < moderate_ms ≤ moderate < heavy_ms ≤ heavy < critical_ms ≤ critical.
 * effective = the more restrictive of configured and measured. Moderate and slower use the
 * heavy background slot and heavy processing windows; critical reports get no background
 * calculation at all while heavy reports may not run (operating hours), except an explicit
 * console warm with --allow-peak.
 *
 * Cooldown (cooldown): after failure_threshold consecutive failed calculations of a report,
 * automatic background work (scheduled warming, stale refresh) for it waits failure_cooldown
 * after the last failure. A manual refresh may still try.
 *
 * Source state (sourceState): a "slow sign" is either three warming pings in a row of
 * ≥ slow_ping_ms (judged once, when the third is recorded) or 3 of the last 5 calculations
 * (past 30 min) taking ≥ slow_factor × their report's typical time (dated by the latest of
 * them). For slow_hold after the last sign the source is "slow": scheduled warming is skipped
 * and stale refreshes of non-light reports are skipped. For recovery_seconds after that it is
 * "recovering": warming resumes gradually, light reports only, one per run. Old signs are never
 * re-dated, so the state always returns to normal without needing a new measurement.
 *
 * All results are memoised per process; queries are small and indexed (report_key, status,
 * finished_at) and run only on background paths, the warmer and the management page.
 */
class ReportCacheAdaptive
{
    public const ORDER = ['light' => 0, 'moderate' => 1, 'heavy' => 2, 'critical' => 3];

    private const MEASURED = ['success', 'too-large', 'over-budget'];

    private array $classes = [];
    private array $cooldowns = [];
    private ?array $source = null;

    public function __construct(private ReportCacheManager $cache, private array $config)
    {
    }

    public function config(): array
    {
        return $this->config;
    }

    /**
     * @return array{configured: string, measured: ?string, effective: string, typical_ms: ?int, samples: int, elevated: bool, background_weight: string}
     */
    public function classify(ReportCachePolicy $policy): array
    {
        if (isset($this->classes[$policy->key])) {
            return $this->classes[$policy->key];
        }
        $configured = $policy->weight === 'heavy' ? 'heavy' : 'light';
        $durations  = $this->enabled() ? $this->recentDurations($policy->key) : [];
        $typical    = count($durations) >= $this->config['min_samples'] ? $this->median($durations) : null;
        $measured   = $typical === null ? null : $this->classOf($typical);
        $effective  = $measured !== null && self::ORDER[$measured] > self::ORDER[$configured] ? $measured : $configured;

        return $this->classes[$policy->key] = [
            'configured'        => $configured,
            'measured'          => $measured,
            'effective'         => $effective,
            'typical_ms'        => $typical,
            'samples'           => count($durations),
            'elevated'          => $effective !== $configured,
            'background_weight' => $effective === 'light' ? 'light' : 'heavy',
        ];
    }

    public function classOf(int $ms): string
    {
        return match (true) {
            $ms >= $this->config['critical_ms'] => 'critical',
            $ms >= $this->config['heavy_ms']    => 'heavy',
            $ms >= $this->config['moderate_ms'] => 'moderate',
            default                             => 'light',
        };
    }

    /** @return array{failures: int, until: int}|null active cooldown after repeated failures */
    public function cooldown(ReportCachePolicy $policy): ?array
    {
        if (array_key_exists($policy->key, $this->cooldowns)) {
            return $this->cooldowns[$policy->key];
        }
        $result = null;
        if ($this->enabled()) {
            try {
                $last = ReportCacheRun::where('report_key', $policy->key)
                    ->whereIn('status', ['success', 'failed', 'too-large', 'over-budget'])
                    ->latest('id')->limit($this->config['failure_threshold'])
                    ->get(['status', 'finished_at']);
                if ($last->count() === $this->config['failure_threshold'] && $last->every(fn ($r) => $r->status === 'failed')) {
                    $until = $last->first()->finished_at?->getTimestamp() + $this->config['failure_cooldown'];
                    if ($until > $this->now()) {
                        $result = ['failures' => $last->count(), 'until' => $until];
                    }
                }
            } catch (Throwable) {
            }
        }

        return $this->cooldowns[$policy->key] = $result;
    }

    /**
     * @return array{state: string, reason: ?string, last_slow: ?int, pings: list<int>}
     *   state: normal | slow | recovering
     */
    public function sourceState(): array
    {
        if ($this->source !== null) {
            return $this->source;
        }
        $pings    = $this->pings();
        $stored   = $this->get('slow_at');
        $lastSlow = is_array($stored) ? (int) $stored['at'] : null;
        $reason   = is_array($stored) ? ($stored['reason'] ?? null) : null;

        if ($this->enabled() && ($calc = $this->slowCalculations()) && $calc['at'] > (int) $lastSlow) {
            $lastSlow = $calc['at'];
            $reason   = "{$calc['count']} of the last 5 calculations took ≥ {$this->config['slow_factor']}× their typical time";
        }

        $age   = $lastSlow ? $this->now() - $lastSlow : null;
        $state = match (true) {
            !$this->enabled() || $age === null                                     => 'normal',
            $age < $this->config['slow_hold']                                      => 'slow',
            $age < $this->config['slow_hold'] + $this->config['recovery_seconds'] => 'recovering',
            default                                                                => 'normal',
        };

        return $this->source = ['state' => $state, 'reason' => $state === 'normal' ? null : $reason, 'last_slow' => $lastSlow, 'pings' => $pings];
    }

    /**
     * Remember a SELECT 1 time measured before a warming run (last 6 kept). Three slow ones in
     * a row are a slow sign, dated now.
     */
    public function recordPing(int $ms): void
    {
        $pings   = $this->pings();
        $pings[] = $ms;
        $pings   = array_slice($pings, -6);
        $this->put('pings', $pings, 6 * 3600);

        $recent = array_slice($pings, -3);
        if ($this->enabled() && count($recent) === 3 && min($recent) >= $this->config['slow_ping_ms']) {
            $this->put('slow_at', [
                'at'     => $this->now(),
                'reason' => 'Quinos answered SELECT 1 in ≥ ' . $this->config['slow_ping_ms'] . ' ms three times in a row',
            ], $this->config['slow_hold'] + $this->config['recovery_seconds']);
        }
        $this->source = null;
    }

    /**
     * Reason to skip a background calculation of this report now, or null to go ahead.
     * Console warming is judged by the warmer (processing windows, --allow-peak) instead.
     */
    public function backgroundDecision(ReportCachePolicy $policy, string $trigger): ?string
    {
        if (!$this->enabled() || $trigger === 'console') {
            return null;
        }
        $class = $this->classify($policy);

        if (in_array($trigger, ['schedule', 'stale-refresh'], true) && ($cool = $this->cooldown($policy))) {
            return "Cooling down after {$cool['failures']} failed refreshes (until " . date('H:i', $cool['until']) . ')';
        }

        $source = $this->sourceState()['state'];
        if ($trigger === 'schedule' && $source === 'slow') {
            return 'Quinos is responding slowly: warming paused automatically';
        }
        if ($trigger === 'schedule' && $source === 'recovering' && $class['effective'] !== 'light') {
            return 'Quinos is recovering: only light reports are warmed';
        }
        if ($trigger === 'stale-refresh' && $source === 'slow' && $class['effective'] !== 'light') {
            return 'Quinos is responding slowly: background refresh of slower reports paused';
        }

        if ($class['effective'] === 'critical'
            && !in_array('heavy', app(ReportCacheWarmer::class)->allowedWeights($this->cache->now()), true)) {
            return 'Critical slow report: background calculation only outside operating hours';
        }

        return null;
    }

    /** All registered reports with their classification (management page). */
    public function all(): array
    {
        $out = [];
        foreach ($this->cache->registry()->all() as $policy) {
            $out[$policy->key] = $this->classify($policy) + ['cooldown' => $this->cooldown($policy)];
        }

        return $out;
    }

    /* ───────────────────────────── internals ───────────────────────────── */

    private function enabled(): bool
    {
        return (bool) $this->config['enabled'];
    }

    private function recentDurations(string $reportKey): array
    {
        try {
            return ReportCacheRun::where('report_key', $reportKey)
                ->whereIn('status', self::MEASURED)
                ->whereNotNull('duration_ms')
                ->where('finished_at', '>=', $this->cache->now()->subHours($this->config['window_hours']))
                ->latest('id')->limit($this->config['samples'])
                ->pluck('duration_ms')->map(fn ($v) => (int) $v)->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{count: int, at: int}|null ≥ 3 slow calculations among the last 5 (past 30 min) */
    private function slowCalculations(): ?array
    {
        try {
            $runs = ReportCacheRun::where('status', 'success')->whereNotNull('duration_ms')
                ->where('finished_at', '>=', $this->cache->now()->subMinutes(30))
                ->latest('id')->limit(5)->get(['report_key', 'duration_ms', 'finished_at']);
        } catch (Throwable) {
            return null;
        }
        $registry = $this->cache->registry();
        $slow     = 0;
        $at       = 0;
        foreach ($runs as $run) {
            if (!$registry->has($run->report_key)) {
                continue;
            }
            $typical = $this->classify($registry->get($run->report_key))['typical_ms'];
            if ($typical && $run->duration_ms >= $this->config['moderate_ms'] && $run->duration_ms >= $this->config['slow_factor'] * $typical) {
                $slow++;
                $at = max($at, (int) $run->finished_at?->getTimestamp());
            }
        }

        return $slow >= 3 ? ['count' => $slow, 'at' => $at] : null;
    }

    private function median(array $values): int
    {
        sort($values);
        $n = count($values);

        return (int) ($n % 2 ? $values[intdiv($n, 2)] : round(($values[$n / 2 - 1] + $values[$n / 2]) / 2));
    }

    private function pings(): array
    {
        $p = $this->get('pings');

        return is_array($p) ? array_map('intval', $p) : [];
    }

    private function now(): int
    {
        return $this->cache->now()->getTimestamp();
    }

    private function get(string $name): mixed
    {
        try {
            return $this->cache->store()->get($this->cache->keys()->healthKey('adaptive:' . $name));
        } catch (Throwable) {
            return null;
        }
    }

    private function put(string $name, mixed $value, int $ttl): void
    {
        try {
            $this->cache->store()->put($this->cache->keys()->healthKey('adaptive:' . $name), $value, $ttl);
        } catch (Throwable) {
        }
    }
}
