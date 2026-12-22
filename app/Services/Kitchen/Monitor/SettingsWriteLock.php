<?php

namespace App\Services\Kitchen\Monitor;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * The turn every kitchen setting change takes (phase5a-integration-acceptance.md, 14).
 *
 * A locking read that finds no row takes a gap lock on MySQL / MariaDB (REPEATABLE-READ): two first-time
 * changes both held one and then deadlocked on their inserts (MariaDB concurrency test, 2026-12-23). A named
 * lock lets only one change in at a time:
 *  - the name is scoped to the database, so an application database and a disposable test database on the
 *    same server never wait for each other;
 *  - the wait is bounded (kitchen.monitor.settings_lock_seconds, clamped to 1–30 s); a change that does not
 *    get the lock is refused and writes nothing;
 *  - it is taken before the transaction starts and released on the same connection after the transaction
 *    has committed or rolled back, so the transaction reads every change committed before it.
 * Other drivers (SQLite: tests, simulation) admit one writer at a time already, so no lock is taken there.
 */
class SettingsWriteLock
{
    public const MIN_SECONDS = 1;
    public const MAX_SECONDS = 30;
    private const PREFIX = 'gfs_kitchen_settings:';
    private const MAX_NAME = 64;   // MySQL 5.7+ and MariaDB limit for lock names

    public function applies(ConnectionInterface $db): bool
    {
        return in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** The lock name for one database: at most 64 characters, distinct per database name. */
    public static function name(string $database): string
    {
        if (strlen(self::PREFIX . $database) <= self::MAX_NAME) {
            return self::PREFIX . $database;
        }
        $hash = '~' . substr(hash('sha256', $database), 0, 16);

        return self::PREFIX . substr($database, 0, self::MAX_NAME - strlen(self::PREFIX) - strlen($hash)) . $hash;
    }

    /** Bounded wait in seconds. */
    public function seconds(): int
    {
        return max(self::MIN_SECONDS, min(self::MAX_SECONDS, (int) config('kitchen.monitor.settings_lock_seconds', 10)));
    }

    /** True only when GET_LOCK returned 1: 0 means the wait ran out, NULL an error. Either way nothing may be written. */
    public function acquire(ConnectionInterface $db): bool
    {
        if (! $this->applies($db)) {
            return true;
        }
        if ($db->transactionLevel() > 0) {
            throw new LogicException('A setting change must take its turn before any transaction starts.');
        }
        $got = $db->selectOne('SELECT GET_LOCK(?, ?) AS got', [self::name($db->getDatabaseName()), $this->seconds()]);

        return $got !== null && (string) $got->got === '1';
    }

    /** True when this connection's session holds the lock (checked inside the transaction, so a reconnect cannot slip through). */
    public function holds(ConnectionInterface $db): bool
    {
        if (! $this->applies($db)) {
            return true;
        }
        $r = $db->selectOne('SELECT IS_USED_LOCK(?) = CONNECTION_ID() AS mine', [self::name($db->getDatabaseName())]);

        return $r !== null && (string) $r->mine === '1';
    }

    /** Called from a finally block after the transaction; never throws, so it cannot hide the original error. */
    public function release(ConnectionInterface $db): void
    {
        if (! $this->applies($db)) {
            return;
        }
        try {
            $r = $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [self::name($db->getDatabaseName())]);
            if ($r === null || (string) $r->released !== '1') {
                Log::warning('Kitchen settings: the write lock was not held by this connection at release.');
            }
        } catch (Throwable) {
            // A lost connection: the server has released the session's named locks already.
            Log::warning('Kitchen settings: the write lock could not be released explicitly (connection lost).');
        }
    }
}
