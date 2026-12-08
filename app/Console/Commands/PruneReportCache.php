<?php

namespace App\Console\Commands;

use App\Models\ReportCacheRun;
use App\Services\Reports\ReportCacheManager;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Removes report-cache records only: rows of the dedicated report_cache /
 * report_cache_locks tables and old report_cache_runs. Never touches sessions,
 * the default cache (cost-alert duplicate guard, scheduler mutexes) or settings.
 */
class PruneReportCache extends Command
{
    protected $signature = 'reports:prune-cache {--dry-run : Only show what would be removed}';

    protected $description = 'Remove expired report cache entries, excess entries and old run history';

    public function handle(ReportCacheManager $cache): int
    {
        $dry    = (bool) $this->option('dry-run');
        $store  = $cache->store()->getStore();
        $db     = $this->connection();
        $prefix = method_exists($store, 'getPrefix') ? $store->getPrefix() : '';
        $now    = $cache->now()->getTimestamp();
        $max    = max(10, (int) config('report_cache.limits.max_entries', 200));
        $keep   = max(1, (int) config('report_cache.limits.run_retention_days', 30));

        // 1. Expired entries and stale locks (dedicated tables only).
        $expired = $db->table('report_cache')->where('expiration', '<=', $now);
        $locks   = $db->table('report_cache_locks')->where('expiration', '<=', $now);
        $counts  = ['expired entries' => (clone $expired)->count(), 'expired locks' => (clone $locks)->count()];

        // 2. Per-report entry limit: keep the newest $max data entries of each report.
        $excess = [];
        foreach ($cache->registry()->all() as $policy) {
            $like = $prefix . $cache->keys()->reportPrefix($policy) . '%';
            $keys = $db->table('report_cache')
                ->where('key', 'like', $like)
                ->where('key', 'not like', '%:fail')
                ->where('key', 'not like', '%:cooldown')
                ->where('key', 'not like', '%:lock')
                ->orderByDesc('expiration')
                ->pluck('key')
                ->slice($max)
                ->values();
            foreach ($keys as $k) {
                $excess[] = $k;
                $excess[] = $k . ':fail';
            }
        }
        $counts["entries over the {$max}-per-report limit"] = (int) (count($excess) / 2);

        // 3. Run history beyond retention.
        $runs = ReportCacheRun::where('finished_at', '<', $cache->now()->subDays($keep));
        $counts["run history older than {$keep} days"] = (clone $runs)->count();

        $this->table(['Item', $dry ? 'Would remove' : 'Removed'], collect($counts)->map(fn ($n, $k) => [$k, $n])->values()->all());

        if ($dry) {
            $this->line('<comment>Dry run — nothing removed.</comment>');
            return self::SUCCESS;
        }

        $expired->delete();
        $locks->delete();
        foreach (array_chunk($excess, 200) as $chunk) {
            $db->table('report_cache')->whereIn('key', $chunk)->delete();
        }
        $runs->delete();

        return self::SUCCESS;
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection(config('cache.stores.' . config('report_cache.store') . '.connection') ?: config('database.default'));
    }
}
