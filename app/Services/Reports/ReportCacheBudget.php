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
 * and overshoot.
 *
 * Legacy entries (written before Phase 2, or whose meta record was lost) have no meta record.
 * reconcile() (nightly prune and "Safe prune") adopts them: it writes a meta record marked
 * "legacy" with the stored size (LENGTH of the row, the payload itself is never read) and the
 * row's own expiry, then applies the budget. Their calculation time is unknown, so they are the
 * first to be evicted. Between reconciliations storage() reports them separately as untracked.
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

    /**
     * Rows of the report cache under the current schema, without reading any value:
     * key, expiry and stored length.
     *
     * @return list<array{key: string, expiration: int, length: int}>
     */
    public function scan(?string $within = null): array
    {
        if (!$this->table->available()) {
            return [];
        }
        $db   = $this->table->db();
        $wrap = fn (string $c) => $db->getQueryGrammar()->wrap($c);
        $rows = $db->table($this->table->table())
            ->where('key', 'like', $this->table->like($this->table->raw($within ?? $this->keys->schemaPrefix())) . '%')
            ->where('expiration', '>', ($this->now)()->getTimestamp())
            ->selectRaw("{$wrap('key')} as k, {$wrap('expiration')} as e, LENGTH({$wrap('value')}) as l")
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['key' => $this->table->storeKey((string) $r->k), 'expiration' => (int) $r->e, 'length' => (int) $r->l];
        }

        return $out;
    }

    /**
     * Live data entries without a meta record, i.e. not counted by the budget yet.
     *
     * @return array<string, array{report: ?string, bytes: int, expiration: int}>
     */
    public function untracked(): array
    {
        $rows  = $this->scan();
        $metas = [];
        foreach ($rows as $r) {
            if (str_ends_with($r['key'], ':meta')) {
                $metas[substr($r['key'], 0, -5)] = true;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            if ($this->keys->isDataKey($r['key']) && !isset($metas[$r['key']])) {
                $out[$r['key']] = ['report' => $this->reportOf($r['key']), 'bytes' => $r['length'], 'expiration' => $r['expiration']];
            }
        }

        return $out;
    }

    /**
     * Adopt untracked entries into the budget accounting, then enforce the budget (legacy
     * entries first). Runs under the budget lock; returns null when the lock is busy.
     *
     * @return array{adopted: int, adopted_bytes: int, evicted: int}|null
     */
    public function reconcile(): ?array
    {
        if (!$this->table->available()) {
            return ['adopted' => 0, 'adopted_bytes' => 0, 'evicted' => 0];
        }
        $lock = $this->store->lock($this->keys->budgetLock(), 60);
        try {
            if (!$lock->block($this->limits['budget_lock_wait'])) {
                return null;
            }
        } catch (LockTimeoutException) {
            return null;
        }

        try {
            $now     = ($this->now)()->getTimestamp();
            $adopted = 0;
            $bytes   = 0;
            foreach ($this->untracked() as $key => $u) {
                $ttl = $u['expiration'] - $now;
                if ($ttl < 1) {
                    continue;
                }
                $this->store->put($key . ':meta', [
                    'report'      => $u['report'],
                    'params'      => null,
                    'computed_at' => null, // unknown: evicted first
                    'bytes'       => $u['bytes'],
                    'duration_ms' => null,
                    'window'      => null,
                    'staff'       => null,
                    'legacy'      => true,
                    'expires'     => $u['expiration'],
                ], $ttl);
                $adopted++;
                $bytes += $u['bytes'];
            }

            // Budget: oldest (legacy first) out until everything fits.
            $budget  = $this->limits['budget_mb'] * 1048576;
            $metas   = $this->metas();
            $used    = array_sum(array_map(fn ($m) => (int) ($m['bytes'] ?? 0), $metas));
            $evicted = 0;
            uasort($metas, fn ($a, $b) => ($a['computed_at'] ?? 0) <=> ($b['computed_at'] ?? 0));
            foreach ($metas as $key => $m) {
                if ($used <= $budget) {
                    break;
                }
                $this->evict($key);
                $used -= (int) ($m['bytes'] ?? 0);
                $evicted++;
            }

            return ['adopted' => $adopted, 'adopted_bytes' => $bytes, 'evicted' => $evicted];
        } finally {
            try {
                $lock->release();
            } catch (Throwable) {
            }
        }
    }

    /**
     * What the report cache occupies, as far as it can be measured. These are figures of the
     * report cache table only, not host RAM or disk usage.
     *
     * @return array{tracked_bytes: int, tracked_entries: int, legacy_bytes: int, legacy_entries: int, untracked_bytes: int, untracked_entries: int, overhead_bytes: int, overhead_rows: int, budget: int, table_bytes: ?int}
     */
    public function storage(): array
    {
        $out = [
            'tracked_bytes' => 0, 'tracked_entries' => 0, 'legacy_bytes' => 0, 'legacy_entries' => 0,
            'untracked_bytes' => 0, 'untracked_entries' => 0, 'overhead_bytes' => 0, 'overhead_rows' => 0,
            'budget' => $this->limits['budget_mb'] * 1048576, 'table_bytes' => null,
        ];
        if (!$this->table->available()) {
            return $out;
        }

        foreach ($this->metas() as $m) {
            $legacy = !empty($m['legacy']);
            $out[$legacy ? 'legacy_bytes' : 'tracked_bytes']     += (int) ($m['bytes'] ?? 0);
            $out[$legacy ? 'legacy_entries' : 'tracked_entries'] += 1;
        }
        foreach ($this->untracked() as $u) {
            $out['untracked_bytes'] += $u['bytes'];
            $out['untracked_entries']++;
        }
        // Everything else of ours in the table: meta, failure notes, markers, counters, health.
        $data = [];
        foreach ($this->scan($this->keys->schemaPrefix()) as $r) {
            if ($this->keys->isDataKey($r['key'])) {
                $data[$r['key']] = true;
            }
        }
        foreach ($this->scan($this->keys->rootPrefix()) as $r) {
            if (!isset($data[$r['key']])) {
                $out['overhead_bytes'] += $r['length'];
                $out['overhead_rows']++;
            }
        }
        $out['table_bytes'] = $this->tableBytes();

        return $out;
    }

    /** Data + index size of the report cache table as the app database reports it (MySQL/MariaDB). */
    private function tableBytes(): ?int
    {
        try {
            $db = $this->table->db();
            if (!in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
                return null;
            }
            $row = $db->selectOne(
                'SELECT DATA_LENGTH + INDEX_LENGTH AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$db->getTablePrefix() . $this->table->table()],
            );

            return $row ? (int) $row->b : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function reportOf(string $key): ?string
    {
        $rest = substr($key, strlen($this->keys->schemaPrefix()));

        return explode(':', $rest)[0] ?: null;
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
