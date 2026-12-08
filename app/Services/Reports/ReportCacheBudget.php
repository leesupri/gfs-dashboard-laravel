<?php

namespace App\Services\Reports;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Throwable;

/**
 * Size limits enforced when an entry is written:
 *   - max_entries per report (oldest entries of that report are evicted first);
 *   - budget_mb for all reports together (oldest entries overall are evicted first).
 *
 * Accounting uses the small "{key}:meta" record written beside each entry (report, params,
 * size, times), never the large cached values. The check and the write happen under one
 * short lock (budget_lock_wait), so two processes writing at once cannot both pass the check
 * and overshoot. Entries written before Phase 2 have no meta record: they are not counted
 * and expire on their own (at most fresh + max_stale).
 *
 * With a store other than the database driver the limits cannot be measured; entries are
 * then written without them (per-entry max_payload_kb still applies).
 */
class ReportCacheBudget
{
    public function __construct(
        private Repository $store,
        private ReportCacheKey $keys,
        private ReportCacheTable $table,
        private array $limits,
        private Closure $now,
    ) {
    }

    /**
     * Write an entry within the limits.
     *
     * @return array{status: string, evicted: int} status: stored | over-budget | busy
     */
    public function put(string $reportKey, string $key, array $entry, int $ttl, array $meta): array
    {
        if (!$this->table->available()) {
            $this->write($key, $entry, $ttl, $meta);
            return ['status' => 'stored', 'evicted' => 0];
        }

        $lock = $this->store->lock($this->keys->budgetLock(), 30);
        try {
            $lock->block($this->limits['budget_lock_wait']);
        } catch (LockTimeoutException) {
            return ['status' => 'busy', 'evicted' => 0];
        }

        try {
            $bytes   = (int) $meta['bytes'];
            $budget  = $this->limits['budget_mb'] * 1048576;
            $others  = array_filter($this->metas(), fn ($m, $k) => $k !== $key, ARRAY_FILTER_USE_BOTH);
            $evicted = 0;

            // 1. Per-report entry limit.
            $mine = array_filter($others, fn ($m) => ($m['report'] ?? null) === $reportKey);
            uasort($mine, fn ($a, $b) => ($a['computed_at'] ?? 0) <=> ($b['computed_at'] ?? 0));
            while (count($mine) >= $this->limits['max_entries']) {
                $old = array_key_first($mine);
                $this->evict($old);
                unset($mine[$old], $others[$old]);
                $evicted++;
            }

            // 2. Global budget.
            if ($bytes > $budget) {
                return ['status' => 'over-budget', 'evicted' => $evicted];
            }
            $used = array_sum(array_map(fn ($m) => (int) ($m['bytes'] ?? 0), $others));
            uasort($others, fn ($a, $b) => ($a['computed_at'] ?? 0) <=> ($b['computed_at'] ?? 0));
            while ($used + $bytes > $budget && $others) {
                $old   = array_key_first($others);
                $used -= (int) ($others[$old]['bytes'] ?? 0);
                $this->evict($old);
                unset($others[$old]);
                $evicted++;
            }
            if ($used + $bytes > $budget) {
                return ['status' => 'over-budget', 'evicted' => $evicted];
            }

            $this->write($key, $entry, $ttl, $meta);

            return ['status' => 'stored', 'evicted' => $evicted];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
            }
        }
    }

    /**
     * Live meta records of current-schema entries.
     *
     * @return array<string, array> data key => meta
     */
    public function metas(?string $reportPrefix = null): array
    {
        if (!$this->table->available()) {
            return [];
        }
        $within = $this->table->raw($reportPrefix ?? $this->keys->schemaPrefix());
        $out    = [];
        foreach ($this->table->liveRows(':meta', ($this->now)()->getTimestamp(), $within) as $metaKey => $meta) {
            $out[substr($metaKey, 0, -strlen(':meta'))] = $meta;
        }

        return $out;
    }

    /** @return array{bytes: int, entries: int, budget: int, by_report: array<string, array{entries: int, bytes: int}>} */
    public function usage(): array
    {
        $by = [];
        foreach ($this->metas() as $m) {
            $r = (string) ($m['report'] ?? '?');
            $by[$r]['entries'] = ($by[$r]['entries'] ?? 0) + 1;
            $by[$r]['bytes']   = ($by[$r]['bytes'] ?? 0) + (int) ($m['bytes'] ?? 0);
        }

        return [
            'bytes'     => array_sum(array_column($by, 'bytes')),
            'entries'   => array_sum(array_column($by, 'entries')),
            'budget'    => $this->limits['budget_mb'] * 1048576,
            'by_report' => $by,
        ];
    }

    /** Remove one entry with all its companion records (not the lock or a running marker). */
    public function evict(string $key): void
    {
        foreach (['', ':meta', ':fail', ':cooldown'] as $suffix) {
            try {
                $this->store->forget($key . $suffix);
            } catch (Throwable) {
            }
        }
    }

    private function write(string $key, array $entry, int $ttl, array $meta): void
    {
        $this->store->put($key, $entry, $ttl);
        $this->store->put($key . ':meta', $meta + ['expires' => ($this->now)()->getTimestamp() + $ttl], $ttl);
    }
}
