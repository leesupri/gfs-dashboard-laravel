<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Throwable;

/**
 * Read-only snapshot of the report cache for monitoring: the admin page
 * (Settings → Report Cache Management), `reports:cache-status` and its --json output.
 *
 * Nothing here calculates a report or changes the cache. To show something new on the page
 * or in the JSON, add it to overview() or report() and it is available to every consumer.
 */
class ReportCacheMonitor
{
    public function __construct(
        private ReportCacheManager $cache,
        private ReportCacheWarmer $warmer,
    ) {
    }

    /** System-wide switches and the current processing window. */
    public function overview(): array
    {
        $now = $this->cache->now();

        $storeOk = true;
        try {
            $this->cache->store()->get('gfs:report:ping');
        } catch (Throwable) {
            $storeOk = false;
        }

        $windows = [];
        foreach (config('report_cache.windows', []) as $name => $w) {
            $time = $now->format('H:i');
            if ($time >= ($w['from'] ?? '00:00') && $time < ($w['to'] ?? '00:00')) {
                $windows[] = $name;
            }
        }

        return [
            'now'             => $now,
            'enabled'         => $this->cache->enabled(),
            'warming'         => (bool) config('report_cache.warming'),
            'paused'          => $this->warmer->paused(),
            'store'           => (string) config('report_cache.store'),
            'store_reachable' => $storeOk,
            'windows'         => $windows,
            'allowed_weights' => $this->warmer->allowedWeights($now),
            'storage'         => $storeOk ? $this->storage() : null,
        ];
    }

    /** One entry per registered report, in priority order. */
    public function reports(int $days = 7): array
    {
        return array_map(fn (ReportCachePolicy $p) => $this->report($p, $days), array_values($this->cache->registry()->all()));
    }

    public function report(ReportCachePolicy $policy, int $days = 7): array
    {
        $now    = $this->cache->now();
        $source = $this->cache->registry()->source($policy->key);

        $entries = [];
        foreach (['today' => $now, 'yesterday' => $now->subDay()] as $label => $day) {
            $params            = $source->paramsForDate($day->startOfDay());
            $entries[$label]   = ['params' => $params] + $this->cache->peek($policy->key, $params);
        }

        $daily = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d       = $now->subDays($i)->toDateString();
            $daily[] = ['date' => $d] + $this->withRatio($this->cache->stats($policy->key, $d));
        }

        return [
            'policy'       => $policy,
            'entries'      => $entries,
            'today'        => end($daily),
            'daily'        => $daily,
            'last_run'     => $this->safe(fn () => ReportCacheRun::where('report_key', $policy->key)->latest('id')->first()),
            'last_success' => $this->safe(fn () => ReportCacheRun::where('report_key', $policy->key)->where('status', 'success')->latest('id')->first()),
            'last_failure' => $this->safe(fn () => ReportCacheRun::where('report_key', $policy->key)->where('status', 'failed')->latest('id')->first()),
            'runs_24h'     => $this->safe(fn () => ReportCacheRun::where('report_key', $policy->key)
                ->where('finished_at', '>=', $now->subDay())
                ->selectRaw('status, count(*) as n, avg(duration_ms) as avg_ms, max(duration_ms) as max_ms')
                ->groupBy('status')->get()->keyBy('status')->all(), []),
        ];
    }

    /**
     * Stored entries (Cache Entries tab), newest first, from their meta records: what was
     * cached, how big, how long it took and whether it is fresh or stale now. No report data.
     */
    public function entries(?string $reportKey, int $page = 1, int $perPage = 25): LengthAwarePaginator
    {
        $registry = $this->cache->registry();
        $prefix   = $reportKey && $registry->has($reportKey) ? $this->cache->keys()->reportPrefix($registry->get($reportKey)) : null;
        $metas    = $this->safe(fn () => $this->cache->budget()->metas($prefix), []);
        $now      = $this->cache->now()->getTimestamp();

        uasort($metas, fn ($a, $b) => ($b['computed_at'] ?? 0) <=> ($a['computed_at'] ?? 0));

        $items = [];
        foreach (array_slice($metas, ($page - 1) * $perPage, $perPage, true) as $key => $m) {
            $policy = $registry->has((string) ($m['report'] ?? '')) ? $registry->get($m['report']) : null;
            $win    = $policy ? (($m['window'] ?? 'current') === 'history' ? $policy->history : $policy->current) : null;
            $age    = $now - (int) ($m['computed_at'] ?? $now);
            $items[] = [
                'key'         => $key,
                'report'      => $m['report'] ?? null,
                'name'        => $policy?->name ?? ($m['report'] ?? '?'),
                'params'      => (array) ($m['params'] ?? []),
                'computed_at' => isset($m['computed_at']) ? CarbonImmutable::createFromTimestamp((int) $m['computed_at'], $this->cache->now()->getTimezone()) : null,
                'age'         => $age,
                'bytes'       => (int) ($m['bytes'] ?? 0),
                'duration_ms' => (int) ($m['duration_ms'] ?? 0),
                'window'      => $m['window'] ?? null,
                'expires'     => isset($m['expires']) ? (int) $m['expires'] - $now : null,
                'state'       => !$win ? 'unknown' : ($age <= $win['fresh'] ? 'fresh' : ($age <= $win['fresh'] + $win['max_stale'] ? 'stale' : 'expired')),
            ];
        }

        return new LengthAwarePaginator($items, count($metas), $perPage, $page, [
            'path'     => Paginator::resolveCurrentPath(),
            'pageName' => 'epage',
        ]);
    }

    /**
     * Flat numbers for external monitoring (Zabbix etc.): `php artisan reports:cache-status --json`.
     * Counts and timings only — never report contents.
     */
    public function metrics(): array
    {
        $o = $this->overview();

        $out = [
            'time'            => $o['now']->toIso8601String(),
            'time_unix'       => $o['now']->getTimestamp(),
            'enabled'         => (int) $o['enabled'],
            'warming'         => (int) $o['warming'],
            'paused'          => (int) $o['paused'],
            'store_reachable' => (int) $o['store_reachable'],
            'entries'         => $o['storage']['entries'] ?? null,
            'bytes'           => $o['storage']['bytes'] ?? null,
            'budget_bytes'    => $o['storage']['budget'] ?? null,
            'budget_used_pct' => !empty($o['storage']['budget']) ? round(100 * $o['storage']['bytes'] / $o['storage']['budget'], 1) : null,
            'reports'         => [],
        ];

        // Health: scheduler heartbeat, connection checks (SELECT 1 only), activity, hit rate.
        // Flags are 0/1 so a trigger can use them directly; a heartbeat never observed has
        // scheduler_last_success_age = null and scheduler_seen = 0 (never confused with age 0).
        $h      = $this->safe(fn () => app(ReportCacheHealth::class)->snapshot(), []);
        $sched  = $h['scheduler']['state'] ?? null;
        $source = $h['source']['state'] ?? null;
        $global = $h['global'] ?? ['used' => null, 'limit' => null];
        $st     = $o['storage'] ?? null;
        $out += [
            'scheduler_state'            => $sched,                       // not_seen | ok | expired
            'scheduler_seen'             => $sched === null ? null : (int) ($sched !== 'not_seen'),
            'scheduler_expired'          => $sched === null ? null : (int) ($sched === 'expired'),
            'scheduler_last_success_age' => $h['scheduler']['last_success_age'] ?? null,
            'scheduler_max_age'          => $h['scheduler']['max_age'] ?? null,
            'quinos_ok'                  => isset($h['quinos']) ? (int) $h['quinos']['ok'] : null,
            'db_unavailable'             => isset($h['quinos']) ? (int) !$h['quinos']['ok'] : null,
            'quinos_ping_ms'             => $h['quinos']['ms'] ?? null,
            'quinos_version'             => $h['quinos_version'] ?? null,
            'app_db_ok'                  => isset($h['app_db']) ? (int) $h['app_db']['ok'] : null,
            'source_state'               => $source,                      // normal | slow | recovering
            'source_slow'                => $source === null ? null : (int) ($source === 'slow'),
            'warming_paused'             => (int) ($o['paused'] || $source === 'slow' || ($h['protection']['mode'] ?? null) === 'paused'),
            'warming_paused_reason'      => match (true) {
                $o['paused']                                  => 'manual',
                ($h['protection']['mode'] ?? null) === 'paused' => 'protection',
                $source === 'slow'                            => 'slow_source',
                default                                       => null,
            },
            'active_refreshes'           => isset($h['active']) ? count(array_filter($h['active'], fn ($a) => $a['alive'])) : null,
            'background_active'          => $global['used'],
            'background_limit'           => $global['limit'],
            'background_limit_reached'   => $global['used'] === null ? null : (int) ($global['used'] >= $global['limit']),
            'failed_24h'                 => $h['failed_24h'] ?? null,
            'skipped_24h'                => $h['skipped_24h'] ?? null,
            'skipped_warming_today'      => $h['skipped_warming_today'] ?? null,
            'slow_runs_24h'              => $h['slow_count_24h'] ?? null,
            'runs_24h_success'           => $h['runs_24h']['success'] ?? null,
            'runs_24h_failed'            => $h['runs_24h']['failed'] ?? null,
            'failure_rate_24h'           => $h['runs_24h']['failure_rate'] ?? null,
            'cooldown_reports'           => $h['cooldowns'] ?? null,
            'protection_mode'            => $h['protection']['mode'] ?? null,     // normal | slow | recovering | paused
            'background_paused'          => isset($h['protection']) ? (int) ($h['protection']['mode'] === 'paused') : null,
            'verification_ok'            => isset($h['protection']) ? (int) $h['protection']['verifiable'] : null,
            'foreground_active'          => $h['foreground']['used'] ?? null,
            'foreground_limit'           => $h['foreground']['limit'] ?? null,
            'last_success_age'           => isset($h['last_success']) && $h['last_success']?->finished_at
                ? max(0, $o['now']->getTimestamp() - $h['last_success']->finished_at->getTimestamp()) : null,
            'hit_ratio_today'            => $h['hits_today']['ratio'] ?? null,
            'miss_ratio_today'           => $h['hits_today']['miss_ratio'] ?? null,
            'untracked_entries'          => $st['untracked_entries'] ?? null,
            'untracked_bytes'            => $st['untracked_bytes'] ?? null,
            'overhead_bytes'             => $st['overhead_bytes'] ?? null,
            'table_bytes'                => $st['table_bytes'] ?? null,
        ];

        foreach ($this->reports(1) as $r) {
            $today = $r['entries']['today'];
            $runs  = $r['runs_24h'];
            $class = $h['adaptive'][$r['policy']->key] ?? null;
            $out['reports'][$r['policy']->key] = [
                'state'              => $today['state'],
                'class_configured'   => $class['configured'] ?? null,
                'class_effective'    => $class['effective'] ?? null,
                'cooldown'           => isset($class['cooldown']) ? 1 : 0,
                'age_seconds'        => $today['age'],
                'calc_ms'            => $today['duration_ms'],
                'bytes'              => $today['bytes'],
                'refresh_failed'     => (int) (bool) $today['failure'],
                'hit'                => $r['today']['hit'],
                'stale'              => $r['today']['stale'],
                'miss'               => $r['today']['miss'],
                'cache_ratio'        => $r['today']['ratio'],
                'runs_24h_success'   => (int) ($runs['success']->n ?? 0),
                'runs_24h_failed'    => (int) ($runs['failed']->n ?? 0),
                'runs_24h_avg_ms'    => isset($runs['success']) ? (int) round($runs['success']->avg_ms) : null,
                'runs_24h_max_ms'    => isset($runs['success']) ? (int) $runs['success']->max_ms : null,
            ];
        }

        return $out;
    }

    /**
     * Stored entries and their size per report, from the budget accounting (meta records,
     * including adopted legacy entries), plus the breakdown of ReportCacheBudget::storage():
     * "unaccounted" = live entries without a meta record, not yet in the budget (adopted at
     * the next prune). Sizes of the report cache table only; not RAM or disk usage of the host.
     */
    private function storage(): ?array
    {
        return $this->safe(function () {
            $budget = $this->cache->budget();
            $parts  = $budget->storage();

            return $budget->usage() + $parts + ['unaccounted' => $parts['untracked_entries']];
        });
    }

    private function withRatio(array $s): array
    {
        $known = !in_array(null, $s, true);
        $total = $known ? array_sum($s) : 0;

        return $s + [
            'total' => $known ? $total : null,
            'ratio' => $known && $total ? round(($s['hit'] + $s['stale']) / $total, 3) : null,
        ];
    }

    private function safe(callable $fn, mixed $fallback = null): mixed
    {
        try {
            return $fn();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
