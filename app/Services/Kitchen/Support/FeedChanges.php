<?php

namespace App\Services\Kitchen\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Phase 6D: the change generation of the kitchen screens' data, a random value in the shared cache (the database cache
 * store in production, so the collector in the scheduler container and every PHP-FPM worker see one value).
 *
 * Every statement on the application connection is looked at (a regular expression, microseconds): an INSERT, UPDATE,
 * DELETE or REPLACE on a kitchen_ table or staff_users gives the generation a NEW random value once it is committed
 * (immediately outside a transaction, after the outermost COMMIT inside one). Nothing has to remember to call it: a write
 * path added later is covered the same way. Not counted, because no screen shows them:
 *  - collector bookkeeping: kitchen_collector_runs, kitchen_collector_state, kitchen_terminal_clocks (the health block of
 *    every reply is computed fresh on every poll, never reused);
 *  - an UPDATE that sets only "seen" columns (last_seen_at, last_rechecked_at, observed_to, updated_at): the collector
 *    refreshes these for unchanged records every cycle; a real change also writes its content columns.
 *
 * A reader takes the generation BEFORE it builds a board (FeedGate). A writer renews it AFTER its commit. So a board built
 * from data older than a commit always carries an older generation, and the next poll rebuilds. A new random value (not a
 * counter) cannot be lost to a concurrent increment. A missing value (cache cleared or expired) is created anew, so no
 * earlier token matches it. If the cache cannot be written, the failure is logged, and the reuse limit of each screen
 * (FeedGate, at most 30 s) still bounds the delay.
 */
final class FeedChanges
{
    public const KEY = 'kitchen.feeds.generation';

    private const TTL_SECONDS = 86400;

    private const IGNORED_TABLES = ['kitchen_collector_runs' => true, 'kitchen_collector_state' => true, 'kitchen_terminal_clocks' => true];

    private const SEEN_COLUMNS = ['last_seen_at' => true, 'last_rechecked_at' => true, 'observed_to' => true, 'updated_at' => true];

    /** A write observed and not renewed yet (inside a transaction). */
    private bool $pending = false;

    /** Renewals written by this process (tests, diagnostics). */
    public int $renewals = 0;

    public function observe(QueryExecuted $e): void
    {
        if ($e->connectionName !== (string) config('kitchen.app_connection') || ! self::changes($e->sql)) {
            return;
        }
        if ($e->connection->transactionLevel() > 0) {
            $this->pending = true;

            return;
        }
        $this->renew();
    }

    public function committed(TransactionCommitted $e): void
    {
        if ($this->pending && $e->connectionName === (string) config('kitchen.app_connection') && $e->connection->transactionLevel() === 0) {
            $this->renew();
        }
    }

    /** A rolled-back write changed nothing; renewing anyway is harmless (one extra rebuild) and clears the flag. */
    public function rolledBack(TransactionRolledBack $e): void
    {
        $this->committed(new TransactionCommitted($e->connection));
    }

    /** The current generation; created when missing (a value no earlier token holds). */
    public function current(): string
    {
        $v = Cache::get(self::KEY);
        if (is_string($v) && $v !== '') {
            return $v;
        }
        Cache::add(self::KEY, self::fresh(), self::TTL_SECONDS);

        return (string) Cache::get(self::KEY);
    }

    public function renew(): void
    {
        $this->pending = false;
        try {
            Cache::put(self::KEY, self::fresh(), self::TTL_SECONDS);
            $this->renewals++;
        } catch (\Throwable $ex) {
            Log::warning('Kitchen screens: the change generation could not be renewed; screens refresh within their reuse limit.', ['error' => $ex->getMessage()]);
        }
    }

    /** Whether a statement changes data a kitchen screen shows (see the class comment). */
    public static function changes(string $sql): bool
    {
        if (! preg_match('/^\s*(insert|update|delete|replace)\b/i', $sql, $m)) {
            return false;
        }
        $verb = strtolower($m[1]);
        $pattern = match ($verb) {
            'update' => '/^\s*update\s+(?:or\s+\w+\s+)?[`"\[]?(\w+)/i',
            'delete' => '/^\s*delete\s+from\s+[`"\[]?(\w+)/i',
            default => '/^\s*(?:insert|replace)\s+(?:or\s+\w+\s+|ignore\s+)?into\s+[`"\[]?(\w+)/i',
        };
        if (! preg_match($pattern, $sql, $t)) {
            return true;   // an unrecognised write: counted (never a missed change)
        }
        $table = strtolower($t[1]);
        if ((! str_starts_with($table, 'kitchen_') && $table !== 'staff_users') || isset(self::IGNORED_TABLES[$table])) {
            return false;
        }
        if ($verb !== 'update') {
            return true;
        }
        // UPDATE t SET a = ?, b = ? WHERE ...: only seen columns set -> not a change.
        if (! preg_match('/\sset\s(.*?)(?:\swhere\s|$)/is', $sql, $set) || ! preg_match_all('/[`"\[]?(\w+)[`"\]]?\s*=/', $set[1], $cols)) {
            return true;
        }
        foreach ($cols[1] as $c) {
            if (! isset(self::SEEN_COLUMNS[strtolower($c)])) {
                return true;
            }
        }

        return false;
    }

    private static function fresh(): string
    {
        return bin2hex(random_bytes(8));
    }
}
