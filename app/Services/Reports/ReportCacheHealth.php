<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use Throwable;

/**
 * Lightweight health checks for the report cache (System Health tab, `--json`).
 * Quinos is only asked "SELECT 1" (and SHOW PROCESSLIST while a calculation is in
 * progress); no report table is read. No credentials, hosts or report contents are returned.
 */
class ReportCacheHealth
{
    public function __construct(
        private ReportCacheManager $cache,
        private ReportQueryProbe $probe,
    ) {
    }

    /** Called after every scheduled task (AppServiceProvider). */
    public function recordSchedulerRun(string $command, int $exitCode): void
    {
        // "'/usr/local/bin/php' 'artisan' reports:warm-cache --scheduled" → "reports:warm-cache --scheduled"
        $name = trim(preg_replace('/^.*?artisan[\'"]?\s+/', '', $command) ?? $command);
        $name = mb_substr($name, 0, 80);
        $now  = $this->cache->now()->getTimestamp();
        $ttl  = 7 * 86400;

        try {
            $store = $this->cache->store();
            $store->put($this->cache->keys()->healthKey('scheduler:last'), ['at' => $now, 'command' => $name, 'exit' => $exitCode], $ttl);
            if ($exitCode === 0) {
                $store->put($this->cache->keys()->healthKey('scheduler:ok'), ['at' => $now, 'command' => $name], $ttl);
            }
        } catch (Throwable) {
        }
    }

    public function scheduler(): array
    {
        $read = function (string $name) {
            try {
                $v = $this->cache->store()->get($this->cache->keys()->healthKey($name));
                return is_array($v) ? $v : null;
            } catch (Throwable) {
                return null;
            }
        };
        $ok  = $read('scheduler:ok');
        $now = $this->cache->now()->getTimestamp();

        return [
            'last_success'     => $ok,
            'last_success_age' => $ok ? $now - (int) $ok['at'] : null,
            'last_run'         => $read('scheduler:last'),
        ];
    }

    /** Everything the System Health tab and the monitoring JSON show. */
    public function snapshot(): array
    {
        $now     = $this->cache->now();
        $usage   = $this->safe(fn () => $this->cache->budget()->usage(), [
            'bytes' => 0, 'entries' => 0, 'budget' => $this->cache->limits()['budget_mb'] * 1048576, 'by_report' => [], 'unavailable' => true,
        ]);
        $failed  = $this->safe(fn () => ReportCacheRun::where('status', 'failed')->where('finished_at', '>=', $now->subDay())->count());
        $recent  = $this->safe(fn () => ReportCacheRun::where('status', 'failed')->latest('id')->limit(5)->get(), collect());
        $timings = $this->safe(fn () => ReportCacheRun::where('status', 'success')->where('finished_at', '>=', $now->subDay())
            ->selectRaw('report_key, count(*) as n, avg(duration_ms) as avg_ms, max(duration_ms) as max_ms')
            ->groupBy('report_key')->get()->keyBy('report_key')->all(), []);

        $hits = ['hit' => 0, 'stale' => 0, 'miss' => 0];
        foreach (array_keys($this->cache->registry()->all()) as $key) {
            foreach ($this->cache->stats($key, $now->toDateString()) as $c => $n) {
                $hits[$c] += (int) $n;
            }
        }
        $served = $hits['hit'] + $hits['stale'] + $hits['miss'];

        return [
            'scheduler'  => $this->scheduler(),
            'quinos'     => $this->probe->ping('reports_mysql'),
            'app_db'     => $this->probe->ping((string) (config('cache.stores.' . config('report_cache.store', 'reports') . '.connection') ?: config('database.default'))),
            'active'     => $this->cache->gate()->active(),
            'failed_24h' => $failed,
            'failures'   => $recent,
            'timings'    => $timings,
            'usage'      => $usage,
            'hits_today' => $hits + ['ratio' => $served ? round(($hits['hit'] + $hits['stale']) / $served, 3) : null],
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
