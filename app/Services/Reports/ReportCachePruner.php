<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Throwable;

/**
 * Safe pruning of the report cache's own records, used by reports:prune-cache (nightly) and
 * the "Safe prune" button of the management page.
 *
 * Removes only:
 *   - expired rows under the report cache prefix (report_cache / report_cache_locks);
 *   - entries beyond max_entries of a report, and beyond the global budget (oldest first);
 *   - meta records whose entry no longer exists;
 *   - (adopts) legacy entries without a meta record into the budget accounting first, so
 *     they are counted and evicted like any other (ReportCacheBudget::reconcile);
 *   - run history older than run_retention_days.
 *
 * Never removes a live lock, a running-calculation marker, a slot holder, usage counters that
 * have not expired, or anything outside the report cache (Laravel's own cache table, sessions,
 * the cost-alert duplicate guard, scheduler mutexes). There is no "clear everything" here.
 */
class ReportCachePruner
{
    public function __construct(private ReportCacheManager $cache)
    {
    }

    /**
     * What a prune would remove. Read-only.
     *
     * @return array{available: bool, expired_entries: int, expired_locks: int, untracked: int, excess: list<string>, over_budget: list<string>, orphan_meta: list<string>, old_runs: int, max_entries: int, budget_mb: int, retention_days: int}
     */
    public function plan(): array
    {
        $limits = $this->cache->limits();
        $table  = $this->cache->table();
        $now    = $this->cache->now();
        $plan   = [
            'available'       => $table->available(),
            'expired_entries' => 0,
            'expired_locks'   => 0,
            'untracked'       => 0,
            'excess'          => [],
            'over_budget'     => [],
            'orphan_meta'     => [],
            'old_runs'        => $this->oldRuns()->count(),
            'max_entries'     => $limits['max_entries'],
            'budget_mb'       => $limits['budget_mb'],
            'retention_days'  => $limits['run_retention_days'],
        ];
        if (!$plan['available']) {
            return $plan;
        }

        $ts                     = $now->getTimestamp();
        $plan['expired_entries'] = $this->expiredRows($ts)->count();
        $plan['expired_locks']   = $this->expiredLocks($ts)->count();
        $plan['untracked']       = count($this->cache->budget()->untracked());

        // Entries that still exist (data keys only) and their meta records.
        $live  = $this->liveDataKeys($ts);
        $metas = $this->cache->budget()->metas();
        foreach (array_keys($metas) as $key) {
            if (!isset($live[$key])) {
                $plan['orphan_meta'][] = $key;
                unset($metas[$key]);
            }
        }

        // Per-report limit: keep the newest max_entries of each report.
        uasort($metas, fn ($a, $b) => ($b['computed_at'] ?? 0) <=> ($a['computed_at'] ?? 0)); // newest first
        $seen = [];
        foreach ($metas as $key => $m) {
            $r = (string) ($m['report'] ?? '?');
            $seen[$r] = ($seen[$r] ?? 0) + 1;
            if ($seen[$r] > $limits['max_entries']) {
                $plan['excess'][] = $key;
                unset($metas[$key]);
            }
        }

        // Global budget: drop the oldest until the rest fits.
        $budget = $limits['budget_mb'] * 1048576;
        $used   = array_sum(array_map(fn ($m) => (int) ($m['bytes'] ?? 0), $metas));
        foreach (array_reverse($metas, true) as $key => $m) { // oldest first
            if ($used <= $budget) {
                break;
            }
            $plan['over_budget'][] = $key;
            $used -= (int) ($m['bytes'] ?? 0);
        }

        return $plan;
    }

    /**
     * Prune. Evictions run under the budget lock so they cannot race a concurrent write.
     *
     * @return array{expired_entries: int, expired_locks: int, untracked: int, excess: int, over_budget: int, orphan_meta: int, old_runs: int, busy: bool}
     */
    public function run(): array
    {
        $done = ['expired_entries' => 0, 'expired_locks' => 0, 'untracked' => 0, 'excess' => 0, 'over_budget' => 0, 'orphan_meta' => 0, 'old_runs' => 0, 'busy' => false];
        $done['old_runs'] = $this->oldRuns()->delete();

        $table = $this->cache->table();
        if (!$table->available()) {
            return $done;
        }

        $ts = $this->cache->now()->getTimestamp();
        $done['expired_entries'] = $this->expiredRows($ts)->delete();
        $done['expired_locks']   = $this->expiredLocks($ts)->delete();

        // Count legacy entries in the budget (and evict what no longer fits) before the limits.
        $reconciled = $this->cache->budget()->reconcile();
        if ($reconciled === null) {
            $done['busy'] = true;
            return $done;
        }
        $done['untracked']   = $reconciled['adopted'];
        $done['over_budget'] = $reconciled['evicted'];

        $lock = $this->cache->store()->lock($this->cache->keys()->budgetLock(), 60);
        try {
            $lock->block($this->cache->limits()['budget_lock_wait']);
        } catch (LockTimeoutException) {
            $done['busy'] = true; // a write is in progress; limits are also enforced on every write
            return $done;
        }

        try {
            $plan   = $this->plan(); // re-read under the lock
            $budget = $this->cache->budget();
            foreach (['excess', 'over_budget', 'orphan_meta'] as $group) {
                foreach ($plan[$group] as $key) {
                    $budget->evict($key);
                    $done[$group]++;
                }
            }
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
            }
        }

        return $done;
    }

    private function expiredRows(int $ts)
    {
        $table = $this->cache->table();

        return $table->db()->table($table->table())
            ->where('key', 'like', $table->like($table->prefix()) . '%')
            ->where('expiration', '<=', $ts);
    }

    private function expiredLocks(int $ts)
    {
        $table = $this->cache->table();

        return $table->db()->table($table->lockTable())
            ->where('key', 'like', $table->like($table->prefix()) . '%')
            ->where('expiration', '<=', $ts);
    }

    private function oldRuns()
    {
        return ReportCacheRun::where('finished_at', '<', $this->cache->now()->subDays($this->cache->limits()['run_retention_days']));
    }

    /** @return array<string, true> live data keys (store keys) of the current schema */
    private function liveDataKeys(int $ts): array
    {
        $table = $this->cache->table();
        $keys  = $table->db()->table($table->table())
            ->where('key', 'like', $table->like($table->raw($this->cache->keys()->schemaPrefix())) . '%')
            ->where('expiration', '>', $ts)
            ->pluck('key');

        $out = [];
        foreach ($keys as $raw) {
            $key = $table->storeKey((string) $raw);
            if ($this->cache->keys()->isDataKey($key)) {
                $out[$key] = true;
            }
        }

        return $out;
    }
}
