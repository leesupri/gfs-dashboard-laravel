<?php

namespace App\Services\Reports;

use App\Models\ReportCacheRun;
use App\Services\Reports\Contracts\CacheableReport;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Smart Report Cache lifecycle for registered reports.
 *
 *  fresh    → return cached data
 *  stale    → return cached data marked stale; refresh after the response is sent
 *  missing  → calculate under a per-key lock (concurrent requests wait and reuse it)
 *  failed   → keep the last good result while it is within the stale limit
 *  too old  → never shown; calculated again
 *
 * Caching off (globally or per report) = calculate exactly as before.
 *
 * Every calculation path (page request, stale refresh, manual refresh, scheduled or
 * console warming, forced refresh) goes through computeLocked():
 *   - per-key lock: one calculation per entry at a time;
 *   - in-flight marker: an entry whose earlier calculation is still running on Quinos is
 *     not calculated again, even if that calculation's lock lease has expired;
 *   - background work (BACKGROUND triggers) also needs a ReportCacheGate slot: one heavy
 *     report at a time across all containers; when busy it is skipped, never queued;
 *   - writes go through ReportCacheBudget (entry limit per report, global size budget).
 */
class ReportCacheManager
{
    /** Triggers that are not a page waiting for its figures. */
    public const BACKGROUND = ['schedule', 'console', 'stale-refresh', 'manual'];

    private ?Repository $store = null;
    private ?ReportCacheGate $gate = null;
    private ?ReportCacheBudget $budget = null;
    private ?ReportCacheTable $table = null;
    private array $limits;
    private ?string $lastSkip = null;

    public function __construct(
        private ReportCacheRegistry $registry,
        private ReportCacheKey $keys,
        private array $config,
    ) {
        $this->limits = ReportCacheLimits::from((array) ($config['limits'] ?? []));
    }

    /** Effective resource limits (clamped to safe bounds). */
    public function limits(): array
    {
        return $this->limits;
    }

    /** Why the last refresh() returned null (busy, disabled, …), for messages. */
    public function lastSkipReason(): ?string
    {
        return $this->lastSkip;
    }

    public function gate(): ReportCacheGate
    {
        return $this->gate ??= new ReportCacheGate(
            $this->store(), $this->keys, $this->limits, app(ReportQueryProbe::class), fn () => $this->now(), $this->table(),
        );
    }

    public function budget(): ReportCacheBudget
    {
        return $this->budget ??= new ReportCacheBudget($this->store(), $this->keys, $this->table(), $this->limits, fn () => $this->now());
    }

    public function table(): ReportCacheTable
    {
        return $this->table ??= new ReportCacheTable(
            $this->store(), (string) ($this->config['store'] ?? 'reports'), (string) ($this->config['key_prefix'] ?? 'gfs:report'),
        );
    }

    public function registry(): ReportCacheRegistry
    {
        return $this->registry;
    }

    public function keys(): ReportCacheKey
    {
        return $this->keys;
    }

    public function enabled(): bool
    {
        return (bool) ($this->config['enabled'] ?? false);
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->config['timezone'] ?? config('app.timezone'));
    }

    /**
     * Report data for a page request. Route permission has already been checked by
     * middleware; this never widens access.
     */
    public function fetch(string $reportKey, array $input, ?int $staffId = null): ReportCacheResult
    {
        $policy = $this->registry->get($reportKey);
        $source = $this->registry->source($reportKey);
        $params = $source->normalize($input);

        if (!$this->usable($policy, $staffId)) {
            return new ReportCacheResult($source->compute($params), 'live', $policy, $params);
        }

        $key    = $this->keys->make($policy, $params, $staffId);
        $window = $policy->windowFor($source->dateRange($params), $this->now());
        $entry  = $this->read($key, $policy);

        if ($entry) {
            $age = $this->now()->getTimestamp() - $entry['computed_at'];

            if ($age < $window['fresh']) {
                $this->count($reportKey, 'hit');
                return $this->resultFromEntry($entry, 'fresh', $policy, $params, $window, $this->failureFor($key));
            }

            if ($age < $window['fresh'] + $window['max_stale']) {
                $this->count($reportKey, 'stale');
                $this->refreshAfterResponse($policy, $source, $params, $key, $window, $staffId);
                return $this->resultFromEntry($entry, $this->failureFor($key) ? 'failed' : 'stale', $policy, $params, $window, $this->failureFor($key), true);
            }
        }

        $this->count($reportKey, 'miss');

        return $this->computeLocked($policy, $source, $params, $key, $window, 'request', $staffId, wait: true);
    }

    /**
     * Recalculate now (manual refresh, warming). Respects the per-key lock: when another
     * process is already calculating this entry, waits for it ($wait) or skips.
     */
    public function refresh(string $reportKey, array $params, string $trigger, ?int $staffId = null, bool $wait = false): ?ReportCacheResult
    {
        $policy = $this->registry->get($reportKey);
        $source = $this->registry->source($reportKey);
        $params = $source->normalize($params);

        if (!$this->usable($policy, $staffId)) {
            $this->lastSkip = 'Caching is switched off for this report';
            return null;
        }

        $key    = $this->keys->make($policy, $params, $staffId);
        $window = $policy->windowFor($source->dateRange($params), $this->now());

        return $this->computeLocked($policy, $source, $params, $key, $window, $trigger, $staffId, wait: $wait, force: true);
    }

    /** Remove one cached entry (and its companion records). */
    public function forget(string $reportKey, array $params, ?int $staffId = null): bool
    {
        $policy = $this->registry->get($reportKey);
        $params = $this->registry->source($reportKey)->normalize($params);
        $key    = $this->keys->make($policy, $params, $staffId);

        try {
            $existed = $this->store()->has($key);
            $this->budget()->evict($key);
            return $existed;
        } catch (Throwable $e) {
            $this->warn('forget', $e);
            return false;
        }
    }

    /**
     * Remove one entry by its store key (Cache Entries tab). Only accepts a data key that
     * belongs to the given registered report.
     */
    public function forgetKey(string $reportKey, string $key): bool
    {
        $policy = $this->registry->get($reportKey);
        if (!str_starts_with($key, $this->keys->reportPrefix($policy)) || !$this->keys->isDataKey($key)) {
            return false;
        }

        return $this->forgetStoreKey($key);
    }

    private function forgetStoreKey(string $key): bool
    {
        try {
            $existed = $this->store()->has($key);
            $this->budget()->evict($key);
            return $existed;
        } catch (Throwable $e) {
            $this->warn('forget', $e);
            return false;
        }
    }

    /**
     * Remove every stored entry of one report (all date ranges and scopes) and their failure
     * notes. Touches only the report's own rows in the dedicated report_cache table; hit/miss
     * counters and run history are kept. Returns the number of rows removed, or null when
     * the store is not the database driver or is unreachable.
     */
    public function forgetReport(string $reportKey): ?int
    {
        $policy = $this->registry->get($reportKey);

        try {
            $table = $this->table();
            if (!$table->available()) {
                return null;
            }

            // Data entries and their companions; never a lock or the marker of a running calculation.
            $rows = $table->db()->table($table->table())
                ->where('key', 'like', $table->like($table->raw($this->keys->reportPrefix($policy))) . '%')
                ->where('key', 'not like', '%:lock')
                ->where('key', 'not like', '%:running');
            $entries = (clone $rows)->pluck('key')
                ->filter(fn ($raw) => $this->keys->isDataKey($table->storeKey((string) $raw)))
                ->count();
            $rows->delete();

            return $entries; // number of cached results removed (companion records not counted)
        } catch (Throwable $e) {
            $this->warn('forgetReport', $e);
            return null;
        }
    }

    /**
     * Status of one entry without calculating anything.
     *
     * @return array{state: string, computed_at: ?CarbonImmutable, age: ?int, bytes: ?int, duration_ms: ?int, failure: ?array, window: array}
     */
    public function inspect(string $reportKey, array $params, ?int $staffId = null): array
    {
        $policy = $this->registry->get($reportKey);
        $source = $this->registry->source($reportKey);
        $params = $source->normalize($params);
        $window = $policy->windowFor($source->dateRange($params), $this->now());

        if (!$this->enabled() || !$policy->enabled) {
            return ['state' => 'disabled', 'computed_at' => null, 'age' => null, 'bytes' => null, 'duration_ms' => null, 'failure' => null, 'window' => $window];
        }

        $key   = $this->keys->make($policy, $params, $staffId);
        $entry = $this->read($key, $policy, cleanup: false); // inspection never modifies the cache
        if (!$entry) {
            return ['state' => 'not-cached', 'computed_at' => null, 'age' => null, 'bytes' => null, 'duration_ms' => null, 'failure' => $this->failureFor($key), 'window' => $window];
        }

        $age   = $this->now()->getTimestamp() - $entry['computed_at'];
        $state = $age < $window['fresh'] ? 'fresh' : ($age < $window['fresh'] + $window['max_stale'] ? 'stale' : 'expired');

        return [
            'state'       => $state,
            'computed_at' => CarbonImmutable::createFromTimestamp($entry['computed_at'], $this->now()->getTimezone()),
            'age'         => $age,
            'bytes'       => $entry['bytes'] ?? null,
            'duration_ms' => $entry['duration_ms'] ?? null,
            'failure'     => $this->failureFor($key),
            'window'      => $window,
        ];
    }

    /** Hit / stale / miss counters for one day (Y-m-d). */
    public function stats(string $reportKey, string $day): array
    {
        $out = [];
        foreach (['hit', 'stale', 'miss'] as $c) {
            try {
                $out[$c] = (int) $this->store()->get($this->keys->statsKey($reportKey, str_replace('-', '', $day), $c), 0);
            } catch (Throwable) {
                $out[$c] = null;
            }
        }
        return $out;
    }

    public function store(): Repository
    {
        return $this->store ??= Cache::store($this->config['store'] ?? 'reports');
    }

    /* ───────────────────────────── internals ───────────────────────────── */

    private function usable(ReportCachePolicy $policy, ?int $staffId): bool
    {
        return $this->enabled() && $policy->enabled && ($policy->scope !== 'staff' || $staffId);
    }

    /**
     * Calculate under the per-key lock. A request that finds the lock held waits
     * (up to lock_wait_seconds) and then reuses the result the other process stored.
     * Background triggers never wait: they skip when the entry, or the capacity for
     * their report weight, is busy (lastSkipReason()).
     */
    private function computeLocked(
        ReportCachePolicy $policy,
        CacheableReport $source,
        array $params,
        string $key,
        array $window,
        string $trigger,
        ?int $staffId,
        bool $wait,
        bool $force = false,
    ): ?ReportCacheResult {
        $this->lastSkip = null;
        $background     = in_array($trigger, self::BACKGROUND, true);

        try {
            $lock     = $this->store()->lock($key . ':lock', $this->limits['lock_seconds']);
            $acquired = $wait ? $lock->block($this->limits['lock_wait_seconds']) : $lock->get();
        } catch (LockTimeoutException) {
            $lock = null;
            $acquired = false;
        } catch (Throwable $e) {
            $this->warn('lock', $e);
            if ($background) {
                // Calculating without being able to store the result would only add load.
                return $this->skip($policy, $source, $params, $key, $trigger, $staffId, 'Cache store unavailable');
            }
            // Page request: behave exactly like the uncached report.
            return new ReportCacheResult($source->compute($params), 'live', $policy, $params);
        }

        if (!$acquired) {
            if (!$wait) {
                return $this->skip($policy, $source, $params, $key, $trigger, $staffId, 'Already being calculated');
            }
            // Waited too long for another calculation: calculate for this request without
            // storing, so the user is not left waiting indefinitely.
            $this->logRun($policy, $source, $params, $key, $trigger, 'skipped', null, null, 'Lock wait timed out; calculated without caching', $staffId);
            return new ReportCacheResult($source->compute($params), 'live', $policy, $params);
        }

        $releaseSlot = null;
        try {
            // The lock was free, but an earlier calculation of this entry may still be running
            // on Quinos (its lease expired before the query finished). Never start a duplicate
            // from the background; a page request shows the previous figures if it can.
            if ($this->gate()->running($key)) {
                if ($background) {
                    return $this->skip($policy, $source, $params, $key, $trigger, $staffId, 'An earlier calculation of this entry is still running');
                }
                $entry = $this->read($key, $policy);
                if ($entry && $this->now()->getTimestamp() - $entry['computed_at'] < $window['fresh'] + $window['max_stale']) {
                    return $this->resultFromEntry($entry, 'stale', $policy, $params, $window, $this->failureFor($key), true);
                }
                $this->logRun($policy, $source, $params, $key, $trigger, 'skipped', null, null, 'Earlier calculation still running; calculated without caching', $staffId);
                return new ReportCacheResult($source->compute($params), 'live', $policy, $params);
            }

            if (!$force) {
                // Another request may have filled the entry while this one waited.
                $entry = $this->read($key, $policy);
                if ($entry && $this->now()->getTimestamp() - $entry['computed_at'] < $window['fresh']) {
                    return $this->resultFromEntry($entry, 'fresh', $policy, $params, $window, null);
                }
            }

            if ($background) {
                $releaseSlot = $this->gate()->acquireSlot($policy->weight, ['report' => $policy->key, 'trigger' => $trigger, 'weight' => $policy->weight]);
                if (!$releaseSlot) {
                    return $this->skip($policy, $source, $params, $key, $trigger, $staffId, $policy->weight === 'heavy'
                        ? 'Another heavy report is being calculated'
                        : 'All light background slots are busy');
                }
            }

            $this->gate()->markRunning($key, ['report' => $policy->key, 'trigger' => $trigger, 'weight' => $policy->weight]);
            try {
                return $this->computeAndStore($policy, $source, $params, $key, $window, $trigger, $staffId);
            } finally {
                $this->gate()->clearRunning($key);
            }
        } finally {
            // Released only after the calculation has finished (or failed).
            if ($releaseSlot) {
                $releaseSlot();
            }
            try {
                $lock?->release();
            } catch (Throwable $e) {
                $this->warn('unlock', $e);
            }
        }
    }

    private function skip(ReportCachePolicy $policy, CacheableReport $source, array $params, string $key, string $trigger, ?int $staffId, string $reason): null
    {
        $this->lastSkip = $reason;
        $this->logRun($policy, $source, $params, $key, $trigger, 'skipped', null, null, $reason, $staffId);

        return null;
    }

    private function computeAndStore(
        ReportCachePolicy $policy,
        CacheableReport $source,
        array $params,
        string $key,
        array $window,
        string $trigger,
        ?int $staffId,
    ): ReportCacheResult {
        $started = $this->now();
        $t0      = hrtime(true);

        try {
            $data = $source->compute($params);
        } catch (Throwable $e) {
            $ms = (int) ((hrtime(true) - $t0) / 1e6);
            $this->logRun($policy, $source, $params, $key, $trigger, 'failed', $ms, null, $this->shortError($e), $staffId, $started);
            $this->rememberFailure($key, $e, $window);
            throw $e; // no previous result to fall back on here — original error behaviour
        }

        $ms    = (int) ((hrtime(true) - $t0) / 1e6);
        $entry = [
            'schema'      => (int) ($this->config['schema_version'] ?? 1),
            'report'      => $policy->key,
            'calc'        => $policy->calcVersion,
            'computed_at' => $this->now()->getTimestamp(),
            'duration_ms' => $ms,
            'data'        => $data,
        ];
        $bytes = strlen(serialize($entry));
        $entry['bytes'] = $bytes;

        if ($bytes > $this->limits['max_payload_kb'] * 1024) {
            $this->logRun($policy, $source, $params, $key, $trigger, 'too-large', $ms, $bytes, 'Result larger than max_payload_kb; not cached', $staffId, $started);
            return new ReportCacheResult($data, 'live', $policy, $params);
        }

        $ttl  = $window['fresh'] + $window['max_stale'] + 60;
        $meta = [
            'report'      => $policy->key,
            'params'      => $params,
            'computed_at' => $entry['computed_at'],
            'bytes'       => $bytes,
            'duration_ms' => $ms,
            'window'      => $window['class'],
            'staff'       => $policy->scope === 'staff' ? $staffId : null,
        ];

        try {
            $stored = $this->budget()->put($policy->key, $key, $entry, $ttl, $meta);
            $this->store()->forget($key . ':fail');
        } catch (Throwable $e) {
            $this->warn('put', $e);
            $this->logRun($policy, $source, $params, $key, $trigger, 'failed', $ms, $bytes, 'Calculated but could not be stored: ' . $this->shortError($e), $staffId, $started);
            return new ReportCacheResult($data, 'live', $policy, $params);
        }

        if ($stored['status'] !== 'stored') {
            $this->logRun($policy, $source, $params, $key, $trigger, $stored['status'] === 'over-budget' ? 'over-budget' : 'skipped', $ms, $bytes,
                $stored['status'] === 'over-budget'
                    ? "Cache budget ({$this->limits['budget_mb']} MB) is full; not cached"
                    : 'Budget check busy; not cached', $staffId, $started);
            return new ReportCacheResult($data, 'live', $policy, $params);
        }

        $this->logRun($policy, $source, $params, $key, $trigger, 'success', $ms, $bytes,
            $stored['evicted'] ? "Removed {$stored['evicted']} older entr" . ($stored['evicted'] === 1 ? 'y' : 'ies') . ' to stay within the cache limits' : null,
            $staffId, $started);

        return $this->resultFromEntry($entry, 'computed', $policy, $params, $window, null);
    }

    /**
     * Refresh a stale entry after the response has been sent (no queue worker needed).
     * A background calculation like any other: skipped when the entry or the capacity for
     * its report weight is busy; the stale figures stay in place until a later visit.
     */
    private function refreshAfterResponse(ReportCachePolicy $policy, CacheableReport $source, array $params, string $key, array $window, ?int $staffId): void
    {
        defer(function () use ($policy, $source, $params, $key, $window, $staffId) {
            try {
                $this->computeLocked($policy, $source, $params, $key, $window, 'stale-refresh', $staffId, wait: false, force: true);
            } catch (Throwable) {
                // Recorded by computeAndStore; the previous result stays in place.
            }
        }, 'report-cache:' . $key);
    }

    private function read(string $key, ReportCachePolicy $policy, bool $cleanup = true): ?array
    {
        try {
            $entry = $this->store()->get($key);
        } catch (Throwable $e) {
            $this->warn('get', $e);
            return null;
        }

        $valid = is_array($entry)
            && ($entry['schema'] ?? null) === (int) ($this->config['schema_version'] ?? 1)
            && ($entry['report'] ?? null) === $policy->key
            && ($entry['calc'] ?? null) === $policy->calcVersion
            && is_int($entry['computed_at'] ?? null)
            && array_key_exists('data', $entry);

        if ($entry !== null && !$valid && $cleanup) {
            try {
                $this->store()->forget($key); // incompatible entry: drop it, it will be rebuilt
            } catch (Throwable) {
            }
            return null;
        }

        return $valid ? $entry : null;
    }

    private function resultFromEntry(array $entry, string $state, ReportCachePolicy $policy, array $params, array $window, ?array $failure, bool $refreshing = false): ReportCacheResult
    {
        return new ReportCacheResult(
            data: $entry['data'],
            state: $state,
            policy: $policy,
            params: $params,
            computedAt: CarbonImmutable::createFromTimestamp($entry['computed_at'], $this->now()->getTimezone()),
            freshSeconds: $window['fresh'],
            maxStaleSeconds: $window['max_stale'],
            failure: $failure,
            refreshing: $refreshing,
        );
    }

    private function failureFor(string $key): ?array
    {
        try {
            $f = $this->store()->get($key . ':fail');
            return is_array($f) ? $f : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function rememberFailure(string $key, Throwable $e, array $window): void
    {
        try {
            $this->store()->put($key . ':fail', [
                'at'      => $this->now()->getTimestamp(),
                'message' => $this->shortError($e),
            ], $window['fresh'] + $window['max_stale'] + 60);
        } catch (Throwable) {
        }
    }

    private function count(string $reportKey, string $counter): void
    {
        try {
            $statsKey = $this->keys->statsKey($reportKey, $this->now()->format('Ymd'), $counter);
            $store    = $this->store();
            $store->add($statsKey, 0, now()->addDays($this->limits['stats_retention_days']));
            $store->increment($statsKey);
        } catch (Throwable) {
            // Statistics are best-effort and never affect the report.
        }
    }

    private function logRun(
        ReportCachePolicy $policy,
        CacheableReport $source,
        array $params,
        string $key,
        string $trigger,
        string $status,
        ?int $ms,
        ?int $bytes,
        ?string $message,
        ?int $staffId,
        ?CarbonImmutable $started = null,
    ): void {
        try {
            // A stale entry that cannot be refreshed right now is retried on every visit;
            // record that at most once a minute per entry.
            if ($status === 'skipped' && $trigger === 'stale-refresh' && !$this->store()->add($key . ':skiplog', 1, 60)) {
                return;
            }
            [$from, $to] = $source->dateRange($params);
            ReportCacheRun::create([
                'report_key'    => $policy->key,
                'trigger'       => $trigger,
                'status'        => $status,
                'scope_hash'    => substr(substr($key, strrpos($key, ':') + 1), 0, 16),
                'date_from'     => $from,
                'date_to'       => $to,
                'duration_ms'   => $ms,
                'payload_bytes' => $bytes,
                'message'       => $message ? mb_substr($message, 0, 255) : null,
                'staff_user_id' => $staffId,
                'started_at'    => $started ?? $this->now(),
                'finished_at'   => $this->now(),
            ]);
        } catch (Throwable $e) {
            $this->warn('log', $e);
        }
    }

    /** First line of the error, without SQL text or bindings. */
    private function shortError(Throwable $e): string
    {
        $msg = $e instanceof \Illuminate\Database\QueryException
            ? 'Database error ' . $e->getCode()
            : strtok($e->getMessage(), "\n");

        return class_basename($e) . ': ' . mb_substr((string) $msg, 0, 180);
    }

    private function warn(string $op, Throwable $e): void
    {
        Log::warning("Report cache {$op} failed: " . $this->shortError($e));
    }
}
