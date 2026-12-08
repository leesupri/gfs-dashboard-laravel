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
            $entries[$label]   = ['params' => $params] + $this->cache->inspect($policy->key, $params);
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
        $h = $this->safe(fn () => app(ReportCacheHealth::class)->snapshot(), []);
        $out += [
            'scheduler_last_success_age' => $h['scheduler']['last_success_age'] ?? null,
            'quinos_ok'                  => isset($h['quinos']) ? (int) $h['quinos']['ok'] : null,
            'quinos_ping_ms'             => $h['quinos']['ms'] ?? null,
            'app_db_ok'                  => isset($h['app_db']) ? (int) $h['app_db']['ok'] : null,
            'active_refreshes'           => isset($h['active']) ? count(array_filter($h['active'], fn ($a) => $a['alive'])) : null,
            'failed_24h'                 => $h['failed_24h'] ?? null,
            'hit_ratio_today'            => $h['hits_today']['ratio'] ?? null,
        ];

        foreach ($this->reports(1) as $r) {
            $today = $r['entries']['today'];
            $runs  = $r['runs_24h'];
            $out['reports'][$r['policy']->key] = [
                'state'              => $today['state'],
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
     * Stored entries and their size per report, from the budget accounting (meta records).
     * "unaccounted" counts live entries without a meta record (written before Phase 2); they
     * expire on their own and are not part of the budget figures.
     */
    private function storage(): ?array
    {
        return $this->safe(function () {
            $usage = $this->cache->budget()->usage();
            $table = $this->cache->table();
            $now   = $this->cache->now()->getTimestamp();
            $data  = $table->db()->table($table->table())
                ->where('key', 'like', $table->like($table->raw($this->cache->keys()->schemaPrefix())) . '%')
                ->where('expiration', '>', $now)
                ->pluck('key')
                ->filter(fn ($raw) => $this->cache->keys()->isDataKey($table->storeKey((string) $raw)))
                ->count();

            return $usage + ['unaccounted' => max(0, $data - $usage['entries'])];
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
