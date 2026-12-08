<?php

namespace App\Services\Reports;

use App\Models\AppSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pre-loads approved reports, one at a time, under a global lock shared by every
 * container (app, scheduler). Every calculation also needs a background slot
 * (ReportCacheGate), so warming never runs a heavy report alongside a background
 * refresh of another heavy report.
 *
 * Scheduled runs respect the master warming switch and the pause flag. Every run —
 * scheduled, console and --force — respects the processing windows; only an explicit
 * operating-hour override (allowPeak, `--allow-peak`, audited) lifts them, and only for
 * a single named report. --force bypasses the freshness / due-time check and nothing else.
 */
class ReportCacheWarmer
{
    public const PAUSE_SETTING = 'report_cache.warming_paused';

    private ?bool $eodClosed = null;

    public function __construct(private ReportCacheManager $cache, private array $config)
    {
    }

    public function paused(): bool
    {
        try {
            return AppSetting::get(self::PAUSE_SETTING) === '1';
        } catch (Throwable) {
            return true; // cannot read the flag: stay on the safe side
        }
    }

    public function setPaused(bool $paused): void
    {
        AppSetting::set(self::PAUSE_SETTING, $paused ? '1' : '0');
    }

    /**
     * What a run would do, without calculating anything.
     *
     * @return list<array{report: string, name: string, weight: string, date: string, params: array, action: string, reason: string}>
     */
    public function plan(?string $only = null, ?CarbonImmutable $date = null, bool $force = false, bool $scheduled = false, bool $allowPeak = false): array
    {
        $allowPeak = $allowPeak && $only !== null && !$scheduled; // never for whole or scheduled runs
        $registry = $this->cache->registry();
        $now      = $this->cache->now();
        $policies = $only ? [$registry->get($only)] : array_filter($registry->all(), fn ($p) => $p->warm['enabled']);

        $globalSkip = match (true) {
            !$this->cache->enabled()                                  => 'Report cache is switched off (REPORT_CACHE_ENABLED)',
            $scheduled && !($this->config['warming'] ?? false)        => 'Scheduled warming is off (REPORT_CACHE_WARMING)',
            $scheduled && $this->paused()                             => 'Scheduled warming is paused',
            default                                                   => null,
        };

        $plan = [];
        foreach ($policies as $policy) {
            $source = $registry->source($policy->key);
            $dates  = $date
                ? [$date]
                : array_map(fn ($t) => $t === 'yesterday' ? $now->subDay() : $now, $policy->warm['targets']);

            foreach ($dates as $d) {
                $params = $source->paramsForDate($d->startOfDay());
                $item   = [
                    'report' => $policy->key,
                    'name'   => $policy->name,
                    'weight' => $policy->weight,
                    'date'   => $d->toDateString(),
                    'params' => $params,
                    'action' => 'skip',
                    'reason' => '',
                ];

                if ($globalSkip) {
                    $item['reason'] = $globalSkip;
                } elseif (!$policy->enabled) {
                    $item['reason'] = 'Caching is disabled for this report';
                } elseif ($d->toDateString() > $now->toDateString()) {
                    $item['reason'] = 'Date is in the future';
                } elseif (!$allowPeak && !in_array($policy->weight, $this->allowedWeights($now), true)) {
                    $item['reason'] = "Outside the processing window for {$policy->weight} reports";
                } else {
                    $state = $this->cache->inspect($policy->key, $params);
                    $due   = $force || $state['state'] !== 'fresh'
                        || ($state['window']['class'] === 'current'
                            && $state['age'] >= 0.9 * min($policy->warm['interval'], $state['window']['fresh']));

                    $item['action'] = $due ? 'warm' : 'skip';
                    $item['reason'] = $due
                        ? ($force ? 'Forced' : ucfirst(str_replace('-', ' ', $state['state'])))
                            . ($allowPeak && !in_array($policy->weight, $this->allowedWeights($now), true) ? ' (operating-hour override)' : '')
                        : 'Still fresh (' . (int) round($state['age'] / 60) . ' min old)';
                }

                $plan[] = $item;
            }
        }

        return $plan;
    }

    /**
     * Execute the "warm" items of a plan sequentially.
     *
     * @return list<array> the plan items with action results (done, busy, failed, skipped)
     */
    public function run(array $plan, string $trigger = 'schedule', ?callable $progress = null): array
    {
        $todo = array_filter($plan, fn ($i) => $i['action'] === 'warm');
        if (!$todo) {
            return $plan;
        }

        // One warming run at a time across all containers.
        try {
            $lock = $this->cache->store()->lock(
                $this->cache->keys()->globalWarmLock(),
                $this->cache->limits()['warm_lock_seconds'],
            );
            $got = $lock->get();
        } catch (Throwable $e) {
            return $this->markAll($plan, 'skipped', 'Cache store unavailable: ' . class_basename($e));
        }
        if (!$got) {
            return $this->markAll($plan, 'skipped', 'Another warming run is in progress');
        }

        try {
            // Lightweight connectivity check; never warm (or overwrite) when Quinos is unreachable.
            try {
                DB::connection('reports_mysql')->select('SELECT 1');
            } catch (Throwable) {
                return $this->markAll($plan, 'skipped', 'Quinos database unreachable; cached results kept');
            }

            foreach ($plan as $i => $item) {
                if ($item['action'] !== 'warm') {
                    continue;
                }
                $t0 = hrtime(true);
                try {
                    $result = $this->cache->refresh($item['report'], $item['params'], $trigger);
                    $plan[$i]['action'] = $result ? 'done' : 'busy';
                    $plan[$i]['reason'] = $result
                        ? sprintf('Calculated in %.1f s', (hrtime(true) - $t0) / 1e9)
                        : ($this->cache->lastSkipReason() ?? 'Being calculated by another process');
                } catch (Throwable $e) {
                    $plan[$i]['action'] = 'failed';
                    $plan[$i]['reason'] = class_basename($e) . ' (previous result kept)';
                }
                if ($progress) {
                    $progress($plan[$i]);
                }
            }
        } finally {
            $lock->release();
        }

        return $plan;
    }

    /** Report weights allowed to warm right now, from the configured windows. */
    public function allowedWeights(CarbonImmutable $now): array
    {
        $time    = $now->format('H:i');
        $allowed = [];

        foreach ($this->config['windows'] ?? [] as $w) {
            if ($time < ($w['from'] ?? '00:00') || $time >= ($w['to'] ?? '00:00')) {
                continue;
            }
            if (!empty($w['requires_eod_closed']) && !$this->eodClosed($now)) {
                continue;
            }
            $allowed = array_merge($allowed, (array) ($w['allow'] ?? []));
        }

        return array_values(array_unique($allowed));
    }

    /** Today's End-of-Day closed in Quinos (read-only check; false when unknown). */
    public function eodClosed(CarbonImmutable $now): bool
    {
        if ($this->eodClosed !== null) {
            return $this->eodClosed;
        }
        try {
            return $this->eodClosed = DB::connection('reports_mysql')
                ->table('tbl_daily_procedures')
                ->whereDate('date', $now->toDateString())
                ->whereNotNull('closedBy_id')
                ->exists();
        } catch (Throwable) {
            return $this->eodClosed = false;
        }
    }

    private function markAll(array $plan, string $action, string $reason): array
    {
        foreach ($plan as $i => $item) {
            if ($item['action'] === 'warm') {
                $plan[$i]['action'] = $action;
                $plan[$i]['reason'] = $reason;
            }
        }
        return $plan;
    }
}
