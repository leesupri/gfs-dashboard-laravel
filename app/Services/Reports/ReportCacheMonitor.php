<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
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
            'last_failure' => $this->safe(fn () => ReportCacheRun::where('report_key', $policy->key)->where('status', 'failed')->latest('id')->first()),
            'runs_24h'     => $this->safe(fn () => ReportCacheRun::where('report_key', $policy->key)
                ->where('finished_at', '>=', $now->subDay())
                ->selectRaw('status, count(*) as n, avg(duration_ms) as avg_ms, max(duration_ms) as max_ms')
                ->groupBy('status')->get()->keyBy('status')->all(), []),
        ];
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
            'reports'         => [],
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

    /** Stored data entries and their size per report (dedicated report_cache table only). */
    private function storage(): ?array
    {
        return $this->safe(function () {
            $store  = $this->cache->store()->getStore();
            $prefix = method_exists($store, 'getPrefix') ? $store->getPrefix() : '';
            $now    = $this->cache->now()->getTimestamp();
            $total  = ['entries' => 0, 'bytes' => 0, 'by_report' => []];

            foreach ($this->cache->registry()->all() as $policy) {
                $row = $this->db()->table('report_cache')
                    ->where('key', 'like', $prefix . $this->cache->keys()->reportPrefix($policy) . '%')
                    ->where('key', 'not like', '%:fail')
                    ->where('key', 'not like', '%:cooldown')
                    ->where('key', 'not like', '%:lock')
                    ->where('expiration', '>', $now)
                    ->selectRaw('count(*) as n, coalesce(sum(length(value)), 0) as b')
                    ->first();
                $total['by_report'][$policy->key] = ['entries' => (int) $row->n, 'bytes' => (int) $row->b];
                $total['entries'] += (int) $row->n;
                $total['bytes']   += (int) $row->b;
            }

            return $total;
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

    private function db(): ConnectionInterface
    {
        return DB::connection(config('cache.stores.' . config('report_cache.store') . '.connection') ?: config('database.default'));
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
