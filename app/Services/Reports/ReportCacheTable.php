<?php

namespace App\Services\Reports;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Direct, read-mostly access to the report cache's own table (report_cache), for listing,
 * budget accounting and pruning. Only usable when the report store is the database driver
 * (the default); with another driver available() is false and callers fall back gracefully.
 *
 * Every query is restricted to keys under the report cache prefix, so nothing outside the
 * report cache (Laravel's own cache table, sessions, scheduler mutexes) is ever touched.
 */
class ReportCacheTable
{
    public function __construct(private Repository $store, private string $storeName, private string $keyPrefix)
    {
    }

    public function available(): bool
    {
        return $this->store->getStore() instanceof DatabaseStore;
    }

    /** Laravel cache prefix + report key prefix: what every row of ours starts with. */
    public function prefix(): string
    {
        return $this->raw($this->keyPrefix);
    }

    /** The table key of a store key (Laravel's cache prefix + key). */
    public function raw(string $storeKey): string
    {
        $store = $this->store->getStore();

        return (method_exists($store, 'getPrefix') ? $store->getPrefix() : '') . $storeKey;
    }

    public function db(): ConnectionInterface
    {
        return DB::connection(config("cache.stores.{$this->storeName}.connection") ?: config('database.default'));
    }

    public function table(): string
    {
        return (string) config("cache.stores.{$this->storeName}.table", 'report_cache');
    }

    public function lockTable(): string
    {
        return (string) config("cache.stores.{$this->storeName}.lock_table", 'report_cache_locks');
    }

    /** Store key (without Laravel's cache prefix) of a raw table key. */
    public function storeKey(string $rawKey): string
    {
        $store  = $this->store->getStore();
        $prefix = method_exists($store, 'getPrefix') ? $store->getPrefix() : '';

        return $prefix !== '' && str_starts_with($rawKey, $prefix) ? substr($rawKey, strlen($prefix)) : $rawKey;
    }

    /**
     * Live (unexpired) rows whose store key ends with $suffix, decoded. Values are small
     * arrays of scalars written by the report cache itself; objects are never instantiated.
     *
     * @return array<string, array> store key => value
     */
    public function liveRows(string $suffix, int $now, ?string $within = null): array
    {
        $rows = $this->db()->table($this->table())
            ->where('key', 'like', $this->like($within ?? $this->prefix()) . '%' . $this->like($suffix))
            ->where('expiration', '>', $now)
            ->get(['key', 'value']);

        $out = [];
        foreach ($rows as $row) {
            $value = @unserialize((string) $row->value, ['allowed_classes' => false]);
            if (is_array($value)) {
                $out[$this->storeKey($row->key)] = $value;
            }
        }

        return $out;
    }

    /**
     * LIKE pattern fragment for a literal. Not escaped on purpose: report keys never contain
     * "%", and an unescaped "_" (from the cache prefix) still matches itself; escaping would
     * need an ESCAPE clause that differs between MySQL and SQLite. Queries stay limited to
     * the report cache's own table either way.
     */
    public function like(string $literal): string
    {
        return $literal;
    }
}
