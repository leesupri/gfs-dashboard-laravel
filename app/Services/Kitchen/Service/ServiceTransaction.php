<?php

namespace App\Services\Kitchen\Service;

use Illuminate\Database\Connection;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;

/**
 * Lock waiting and retry policy for interactive service actions (collect, serve, return, decisions):
 * phase6b-implementation.md, section 21.1.
 *
 * - Each attempt runs with a SHORT session lock wait (`kitchen.service.lock_wait_seconds`, 2 s), set on the
 *   session only (never a global variable) and restored to the session's original value afterwards, on every
 *   path: success, refusal, exception, and a reconnect in between (the value is set again before each attempt).
 * - At most `kitchen.service.max_attempts` (2) attempts and an overall budget of `kitchen.service.contention_budget_seconds`
 *   (5 s): a retry starts only if it can still finish inside the budget.
 * - What failed decides what happens (classify()):
 *     deadlock         InnoDB rolled the whole transaction back: retried once if the rollback is confirmed
 *     lock_timeout     the statement timed out; Laravel rolled the whole transaction back: retried once likewise
 *     conflict         a unique key refused a row a concurrent request created first: a repeat of the same request
 *                      is a duplicate; otherwise retried once (recomputed from scratch)
 *     connection_lost  before the commit was sent: nothing can have been saved; never retried
 *     other            not a contention error: rethrown
 *   A failure DURING OR AFTER the commit is an uncertain outcome: never retried, reconciled by looking the request
 *   id up (ServiceActions::reconcile).
 * Lock waits under normal contention are milliseconds; this only bounds how long a blocked request waits.
 */
final class ServiceTransaction
{
    use DetectsLostConnections;

    public const DEADLOCK = 'deadlock';
    public const LOCK_TIMEOUT = 'lock_timeout';
    public const CONFLICT = 'conflict';
    public const CONNECTION_LOST = 'connection_lost';
    public const OTHER = 'other';

    public static function lockWaitSeconds(): int
    {
        return max(1, min(10, (int) config('kitchen.service.lock_wait_seconds', 2)));
    }

    public static function maxAttempts(): int
    {
        return max(1, min(3, (int) config('kitchen.service.max_attempts', 2)));
    }

    public static function budgetSeconds(): float
    {
        return max(1.0, min(30.0, (float) config('kitchen.service.contention_budget_seconds', 5)));
    }

    /** Whether the connection has a session lock wait to manage (MySQL / MariaDB). */
    public static function managesLockWait(Connection $c): bool
    {
        return in_array($c->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Run $fn with the session's original lock wait remembered and restored afterwards, whatever happens.
     * $fn receives a callable that (re)applies the short lock wait: call it before every attempt.
     */
    public static function withLockWait(Connection $c, callable $fn): mixed
    {
        if (! self::managesLockWait($c)) {
            return $fn(static fn () => null);
        }
        $original = null;
        try {
            $original = (int) $c->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS w')->w;
        } catch (Throwable) {
            // unreadable: the attempts run with the server's settings and nothing is restored
        }
        $apply = static function () use ($c, $original): void {
            if ($original !== null) {
                $c->statement('SET SESSION innodb_lock_wait_timeout = ' . self::lockWaitSeconds());
            }
        };
        try {
            return $fn($apply);
        } finally {
            if ($original !== null) {
                try {
                    $c->statement('SET SESSION innodb_lock_wait_timeout = ' . $original);
                } catch (Throwable) {
                    // the connection was lost: a new session starts with the server default, nothing to restore
                }
            }
        }
    }

    public static function classify(Throwable $e): string
    {
        $code = $e instanceof QueryException ? (string) ($e->errorInfo[1] ?? '') : '';
        $state = $e instanceof PDOException || $e instanceof QueryException ? (string) $e->getCode() : '';
        $msg = $e->getMessage();
        if ($code === '1213' || $state === '40001' || str_contains($msg, 'Deadlock found') || str_contains($msg, 'deadlock detected')) {
            return self::DEADLOCK;
        }
        if ($code === '1205' || str_contains($msg, 'Lock wait timeout exceeded') || str_contains($msg, 'database is locked') || str_contains($msg, 'database table is locked')) {
            return self::LOCK_TIMEOUT;
        }
        if ($code === '1062' || $code === '19' || $state === '23000' || $state === '23505') {
            return self::CONFLICT;
        }
        if ((new self())->causedByLostConnection($e)) {
            return self::CONNECTION_LOST;
        }

        return self::OTHER;
    }

    /**
     * True when nothing of the failed attempt can still be open: the connection is back at the level it had before
     * the attempt and, at level 0, no PDO transaction is active. Inside someone else's transaction ($outer > 0) a
     * failed attempt is never considered rolled back, so it is never retried.
     */
    public static function rolledBack(Connection $c, int $outer): bool
    {
        if ($outer > 0 || $c->transactionLevel() !== $outer) {
            return false;
        }
        try {
            return ! $c->getPdo()->inTransaction();
        } catch (Throwable) {
            return false;
        }
    }

    /** After a failure at commit: make sure no transaction is left open on the session before anything else runs. */
    public static function closeOpenTransaction(Connection $c, int $outer): void
    {
        if ($outer > 0) {
            return;
        }
        try {
            if ($c->getPdo()->inTransaction()) {
                $c->getPdo()->rollBack();
            }
        } catch (Throwable) {
            // the connection is gone: the server rolled back whatever was not committed
        }
    }
}
