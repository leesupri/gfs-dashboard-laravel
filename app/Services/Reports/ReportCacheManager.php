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
 */
class ReportCacheManager
{
    private ?Repository $store = null;

    public function __construct(
        private ReportCacheRegistry $registry,
        private ReportCacheKey $keys,
        private array $config,
    ) {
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
            return null;
        }

        $key    = $this->keys->make($policy, $params, $staffId);
        $window = $policy->windowFor($source->dateRange($params), $this->now());

        return $this->computeLocked($policy, $source, $params, $key, $window, $trigger, $staffId, wait: $wait, force: true);
    }

    /** Remove one cached entry (and its failure note). */
    public function forget(string $reportKey, array $params, ?int $staffId = null): bool
    {
        $policy = $this->registry->get($reportKey);
        $params = $this->registry->source($reportKey)->normalize($params);
        $key    = $this->keys->make($policy, $params, $staffId);

        try {
            $this->store()->forget($key . ':fail');
            return $this->store()->forget($key);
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
            $store = $this->store()->getStore();
            if (!$store instanceof \Illuminate\Cache\DatabaseStore) {
                return null;
            }
            $storeName = $this->config['store'] ?? 'reports';
            $db        = \Illuminate\Support\Facades\DB::connection(config("cache.stores.{$storeName}.connection") ?: config('database.default'));
            $table     = config("cache.stores.{$storeName}.table", 'report_cache');

            return $db->table($table)
                ->where('key', 'like', $store->getPrefix() . $this->keys->reportPrefix($policy) . '%')
                ->where('key', 'not like', '%:lock')
                ->delete();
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
        $limits = $this->config['limits'] ?? [];

        try {
            $lock     = $this->store()->lock($key . ':lock', (int) ($limits['lock_seconds'] ?? 300));
            $acquired = $wait ? $lock->block((int) ($limits['lock_wait_seconds'] ?? 30)) : $lock->get();
        } catch (LockTimeoutException) {
            $lock = null;
            $acquired = false;
        } catch (Throwable $e) {
            // Cache store unavailable: behave exactly like the uncached report.
            $this->warn('lock', $e);
            return new ReportCacheResult($source->compute($params), 'live', $policy, $params);
        }

        if (!$acquired) {
            if (!$wait) {
                $this->logRun($policy, $source, $params, $key, $trigger, 'skipped', null, null, 'Already being calculated', $staffId);
                return null;
            }
            // Waited too long for another calculation: calculate for this request without
            // storing, so the user is not left waiting indefinitely.
            $this->logRun($policy, $source, $params, $key, $trigger, 'skipped', null, null, 'Lock wait timed out; calculated without caching', $staffId);
            return new ReportCacheResult($source->compute($params), 'live', $policy, $params);
        }

        try {
            if (!$force) {
                // Another request may have filled the entry while this one waited.
                $entry = $this->read($key, $policy);
                if ($entry && $this->now()->getTimestamp() - $entry['computed_at'] < $window['fresh']) {
                    return $this->resultFromEntry($entry, 'fresh', $policy, $params, $window, null);
                }
            }

            return $this->computeAndStore($policy, $source, $params, $key, $window, $trigger, $staffId);
        } finally {
            // Released only after the calculation has finished (or failed).
            try {
                $lock?->release();
            } catch (Throwable $e) {
                $this->warn('unlock', $e);
            }
        }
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

        $maxBytes = (int) ($this->config['limits']['max_payload_kb'] ?? 1024) * 1024;
        if ($bytes > $maxBytes) {
            $this->logRun($policy, $source, $params, $key, $trigger, 'too-large', $ms, $bytes, 'Result larger than max_payload_kb; not cached', $staffId, $started);
            return new ReportCacheResult($data, 'live', $policy, $params);
        }

        try {
            $this->store()->put($key, $entry, $window['fresh'] + $window['max_stale'] + 60);
            $this->store()->forget($key . ':fail');
        } catch (Throwable $e) {
            $this->warn('put', $e);
            $this->logRun($policy, $source, $params, $key, $trigger, 'failed', $ms, $bytes, 'Calculated but could not be stored: ' . $this->shortError($e), $staffId, $started);
            return new ReportCacheResult($data, 'live', $policy, $params);
        }

        $this->logRun($policy, $source, $params, $key, $trigger, 'success', $ms, $bytes, null, $staffId, $started);

        return $this->resultFromEntry($entry, 'computed', $policy, $params, $window, null);
    }

    /** Refresh a stale entry after the response has been sent (no queue worker needed). */
    private function refreshAfterResponse(ReportCachePolicy $policy, CacheableReport $source, array $params, string $key, array $window, ?int $staffId): void
    {
        defer(function () use ($policy, $source, $params, $key, $window, $staffId) {
            try {
                $lock = $this->store()->lock($key . ':lock', (int) ($this->config['limits']['lock_seconds'] ?? 300));
                if (!$lock->get()) {
                    return; // someone else is already refreshing this entry
                }
            } catch (Throwable $e) {
                $this->warn('lock', $e);
                return;
            }

            try {
                $this->computeAndStore($policy, $source, $params, $key, $window, 'stale-refresh', $staffId);
            } catch (Throwable) {
                // Recorded by computeAndStore; the previous result stays in place.
            } finally {
                try {
                    $lock->release();
                } catch (Throwable) {
                }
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
            $store->add($statsKey, 0, now()->addDays((int) ($this->config['limits']['stats_retention_days'] ?? 14)));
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
