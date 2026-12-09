<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use Throwable;

/**
 * Lightweight health checks for the report cache (System Health tab, `--json`).
 * Quinos is only asked "SELECT 1", "SELECT VERSION()" (cached for an hour) and, while a
 * calculation is recorded as in progress, SHOW PROCESSLIST / SHOW STATUS LIKE 'Uptime'
 * (memoised); no report table is read. No credentials, hosts or report contents are returned.
 * Every figure is a real measurement or a count from the cache's own records; nothing here
 * claims to know the host's RAM or CPU usage.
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

        $age    = $ok ? max(0, $now - (int) $ok['at']) : null;
        $maxAge = $this->cache->limits()['heartbeat_max_age'];

        return [
            'last_success'     => $ok,
            'last_success_age' => $age, // null = never observed (not 0)
            'last_run'         => $read('scheduler:last'),
            'max_age'          => $maxAge,
            'state'            => $age === null ? 'not_seen' : ($age > $maxAge ? 'expired' : 'ok'),
        ];
    }

    /** Quinos server version (SELECT VERSION()), remembered for an hour; null when unknown. */
    public function quinosVersion(bool $reachable = true): ?string
    {
        $key = $this->cache->keys()->healthKey('quinos:version');
        try {
            $v = $this->cache->store()->get($key);
            if (is_string($v) && $v !== '') {
                return $v;
            }
        } catch (Throwable) {
        }
        if (!$reachable) {
            return null;
        }
        $v = $this->probe->version('reports_mysql');
        if ($v !== null) {
            try {
                $this->cache->store()->put($key, mb_substr($v, 0, 60), 3600);
            } catch (Throwable) {
            }
        }

        return $v;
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

        $adaptive = $this->cache->adaptive();
        $heavyMs  = $adaptive->config()['heavy_ms'];
        $quinos   = $this->probe->ping('reports_mysql');
        $warmer   = app(ReportCacheWarmer::class);
        $runtime  = new ReportCacheRuntime();
        $classes  = $this->safe(fn () => $adaptive->all(), []);
        $runs24   = $this->safe(fn () => ReportCacheRun::where('finished_at', '>=', $now->subDay())
            ->whereIn('status', ['success', 'failed'])->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(), []);
        $ok24     = (int) ($runs24['success'] ?? 0);
        $fail24   = (int) ($runs24['failed'] ?? 0);

        return [
            'scheduler'      => $this->scheduler(),
            'quinos'         => $quinos,
            'quinos_version' => $this->safe(fn () => $this->quinosVersion($quinos['ok'])),
            'app_db'         => $this->probe->ping((string) (config('cache.stores.' . config('report_cache.store', 'reports') . '.connection') ?: config('database.default'))),
            'active'         => $this->cache->gate()->active(),
            'global'         => $this->safe(fn () => $this->cache->gate()->globalUsage(), ['used' => null, 'limit' => $this->cache->limits()['background_global_slots']]),
            'failed_24h'     => $failed,
            'skipped_24h'    => $this->safe(fn () => ReportCacheRun::where('status', 'skipped')->where('finished_at', '>=', $now->subDay())->count()),
            'skipped_warming_today' => $this->safe(fn () => $warmer->skippedToday()),
            'failures'       => $recent,
            'timings'        => $timings,
            'slow_24h'       => $this->safe(fn () => ReportCacheRun::whereIn('status', ['success', 'too-large', 'over-budget', 'failed'])
                ->where('finished_at', '>=', $now->subDay())->where('duration_ms', '>=', $heavyMs)
                ->orderByDesc('duration_ms')->limit(5)->get(['report_key', 'trigger', 'status', 'duration_ms', 'finished_at']), collect()),
            'slow_threshold_ms' => $heavyMs,
            'adaptive'       => $classes,
            'protection'     => $this->protection($quinos['ok']),
            'foreground'     => $this->safe(fn () => $this->cache->gate()->foregroundUsage(), ['used' => null, 'limit' => $this->cache->limits()['foreground_heavy_slots']]),
            'cooldowns'      => count(array_filter($classes, fn ($c) => !empty($c['cooldown']))),
            'runs_24h'       => ['success' => $ok24, 'failed' => $fail24, 'failure_rate' => $ok24 + $fail24 ? round($fail24 / ($ok24 + $fail24), 3) : null],
            'slow_count_24h' => $this->safe(fn () => ReportCacheRun::whereIn('status', ['success', 'too-large', 'over-budget', 'failed'])
                ->where('finished_at', '>=', $now->subDay())->where('duration_ms', '>=', $heavyMs)->count()),
            'last_success'   => $this->safe(fn () => ReportCacheRun::where('status', 'success')->latest('id')->first(['report_key', 'trigger', 'duration_ms', 'finished_at'])),
            'app'            => $runtime->app(),
            'php'            => $runtime->memory(),
            'opcache'        => $runtime->opcache(),
            'opcache_settings' => $runtime->opcacheSettings(),
            'fpm'            => ($pool = $runtime->fpmPool()) ? $pool + ['worst_case' => $runtime->poolWorstCase($pool)] : null,
            'source'         => $this->safe(fn () => $adaptive->sourceState(), ['state' => 'normal', 'reason' => null, 'last_slow' => null, 'pings' => []]),
            'allowed_weights'=> $this->safe(fn () => $warmer->allowedWeights($now), []),
            'usage'          => $usage,
            'storage'        => $this->safe(fn () => $this->cache->budget()->storage()),
            'hits_today'     => $hits + [
                'ratio'      => $served ? round(($hits['hit'] + $hits['stale']) / $served, 3) : null,
                'miss_ratio' => $served ? round($hits['miss'] / $served, 3) : null,
            ],
        ];
    }

    /**
     * Current protection mode for background work:
     *   paused     – Quinos or its process list cannot be verified, or it is busy with a long
     *                query of this account (no background starts);
     *   slow       – adaptive: Quinos responding slowly;
     *   recovering – adaptive: light reports only, one per warming run;
     *   normal.
     */
    public function protection(bool $quinosReachable = true): array
    {
        $why = $quinosReachable
            ? $this->safe(fn () => $this->cache->gate()->backgroundAdmission(), 'Quinos status cannot be verified')
            : 'Quinos unreachable: background work paused';
        if ($why !== null) {
            return ['mode' => 'paused', 'reason' => $why, 'verifiable' => !str_contains($why, 'cannot be verified') && $quinosReachable];
        }
        $source = $this->safe(fn () => $this->cache->adaptive()->sourceState(), ['state' => 'normal', 'reason' => null]);

        return ['mode' => $source['state'], 'reason' => $source['reason'], 'verifiable' => true];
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
