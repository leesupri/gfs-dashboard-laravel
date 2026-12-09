<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cheap, read-only questions to the Quinos server, used for concurrency safety and health.
 *
 * A report query that has started runs to completion on the server even if the PHP side gives
 * up or a lock lease expires; nothing here cancels it (no KILL is ever issued). To avoid
 * starting a duplicate of a query that is still running, every calculation records the
 * connection id it uses and the server's start time; a later process asks the server whether
 * that connection still exists.
 *
 * Statements used, all available on MySQL 5.0 and later and on MariaDB, and all allowed for a
 * SELECT-only account:
 *   SELECT CONNECTION_ID(), SELECT VERSION(), SELECT 1, SHOW PROCESSLIST (own user's threads),
 *   SHOW STATUS LIKE 'Uptime'; and, only from `reports:cache-preflight`, SHOW VARIABLES LIKE
 *   'character_set_%' / 'collation_%' plus the database default from information_schema.SCHEMATA,
 *   and (with --check-grants) SHOW GRANTS FOR CURRENT_USER().
 * No report table is read, nothing is written, no session setting is changed.
 */
class ReportQueryProbe
{
    private const CONNECTION = 'reports_mysql';

    /** The process list is read at most once per this many seconds per process. */
    private const PROCESSLIST_TTL = 5;

    /** @var array<int, array{user: string, command: string, time: int}>|null */
    private ?array $threads = null;
    private float $threadsAt = 0;
    private ?int $serverStart = null;

    /** Thread id of this process's Quinos connection, or null when unknown. */
    public function connectionId(): ?int
    {
        try {
            $db = DB::connection(self::CONNECTION);
            if ($db->getDriverName() !== 'mysql') {
                return null;
            }
            $id = $db->selectOne('SELECT CONNECTION_ID() AS id')?->id;
            return $id !== null ? (int) $id : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether a Quinos connection is still open (its process may still be calculating).
     * true / false when the server answered; null when it could not be checked.
     * Answers come from one SHOW PROCESSLIST per PROCESSLIST_TTL seconds, not one per call.
     */
    public function isAlive(int $connectionId): ?bool
    {
        $ids = $this->openConnectionIds();

        return $ids === null ? null : isset($ids[$connectionId]);
    }

    /** @return array<int, true>|null open thread ids of this database user, or null if unknown */
    public function openConnectionIds(): ?array
    {
        $threads = $this->threads();

        return $threads === null ? null : array_fill_keys(array_keys($threads), true);
    }

    /**
     * Threads visible to this account (SHOW PROCESSLIST; without the PROCESS privilege only the
     * account's own), read at most once per PROCESSLIST_TTL seconds. Only id, user, command and
     * time are kept: never the query text (Info) or the client host.
     *
     * @return array<int, array{user: string, command: string, time: int}>|null null = not verifiable
     */
    public function threads(): ?array
    {
        if ($this->threads !== null && microtime(true) - $this->threadsAt < self::PROCESSLIST_TTL) {
            return $this->threads;
        }
        try {
            $db = DB::connection(self::CONNECTION);
            if ($db->getDriverName() !== 'mysql') {
                return null;
            }
            $out = [];
            foreach ($db->select('SHOW PROCESSLIST') as $row) {
                $row = array_change_key_case((array) $row, CASE_LOWER);
                $out[(int) ($row['id'] ?? 0)] = [
                    'user'    => (string) ($row['user'] ?? ''),
                    'command' => (string) ($row['command'] ?? ''),
                    'time'    => (int) ($row['time'] ?? 0),
                ];
            }
            $this->threads   = $out;
            $this->threadsAt = microtime(true);

            return $out;
        } catch (Throwable) {
            return null; // not verifiable: callers fail closed
        }
    }

    /**
     * Queries of this account (other than this process's own connection) that have been
     * executing for at least $minSeconds, or null when the process list cannot be read.
     * Used before starting background work, so that a long query whose bookkeeping record has
     * gone (expired, lost) still keeps background work from adding load.
     */
    public function busyQueries(int $minSeconds): ?int
    {
        $threads = $this->threads();
        if ($threads === null) {
            return null;
        }
        $own  = $this->connectionId();
        $user = $own !== null && isset($threads[$own]) ? $threads[$own]['user'] : null;
        $busy = 0;
        foreach ($threads as $id => $t) {
            if ($id === $own || ($user !== null && $t['user'] !== $user)) {
                continue; // only this account's other connections
            }
            if (!in_array(strtolower($t['command']), ['sleep', 'daemon', 'binlog dump', 'connect'], true) && $t['time'] >= $minSeconds) {
                $busy++;
            }
        }

        return $busy;
    }

    /** Forget the cached process list (after this process's connection changed). */
    public function forgetProcessList(): void
    {
        $this->threads = null;
    }

    /**
     * Unix time the Quinos server started (now − Uptime), or null when unknown. A connection
     * id recorded before a server restart may be reused afterwards; comparing start times
     * tells a reused id from the original connection.
     */
    public function serverStartedAt(): ?int
    {
        if ($this->serverStart !== null) {
            return $this->serverStart;
        }
        try {
            $db = DB::connection(self::CONNECTION);
            if ($db->getDriverName() !== 'mysql') {
                return null;
            }
            $row    = $db->selectOne("SHOW STATUS LIKE 'Uptime'");
            $uptime = (int) ($row->Value ?? $row->value ?? 0);

            return $uptime > 0 ? $this->serverStart = time() - $uptime : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Privileges of the connected account (SHOW GRANTS FOR CURRENT_USER(), MySQL 5.0+), reduced
     * to privilege names per GRANT line; null when unavailable. Only used by the preflight check
     * when explicitly asked for (--check-grants).
     *
     * @return list<string>|null e.g. ["SELECT", "USAGE"]
     */
    public function grants(): ?array
    {
        try {
            $db = DB::connection(self::CONNECTION);
            if ($db->getDriverName() !== 'mysql') {
                return null;
            }
            $privs = [];
            foreach ($db->select('SHOW GRANTS FOR CURRENT_USER()') as $row) {
                $line = (string) array_values((array) $row)[0];
                if (preg_match('/^GRANT (.+?) ON /i', $line, $m)) {
                    foreach (explode(',', $m[1]) as $p) {
                        $privs[] = strtoupper(trim(preg_replace('/\(.*\)/', '', $p)));
                    }
                }
            }

            return array_values(array_unique($privs));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Character sets of the connection as the SERVER sees it (SHOW VARIABLES, MySQL 5.0+) and the
     * default character set of the connected database (information_schema.SCHEMATA). Read-only;
     * used by the preflight so the charset decision is based on the real server. Null when
     * unavailable (e.g. not a MySQL connection).
     *
     * @return array<string, string>|null e.g. ['character_set_connection' => 'utf8mb4', 'database_default' => 'latin1']
     */
    public function charsets(): ?array
    {
        try {
            $db = DB::connection(self::CONNECTION);
            if ($db->getDriverName() !== 'mysql') {
                return null;
            }
            $out = [];
            foreach (["SHOW VARIABLES LIKE 'character_set_%'", "SHOW VARIABLES LIKE 'collation_%'"] as $sql) {
                foreach ($db->select($sql) as $row) {
                    $row = array_values((array) $row);
                    if (!str_contains((string) $row[0], 'dir')) { // character_sets_dir is a server path
                        $out[(string) $row[0]] = (string) $row[1];
                    }
                }
            }
            $schema = $db->selectOne('SELECT DEFAULT_CHARACTER_SET_NAME AS c, DEFAULT_COLLATION_NAME AS l FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()');
            if ($schema) {
                $out['database_default'] = (string) $schema->c;
                $out['database_collation'] = (string) $schema->l;
            }

            return $out;
        } catch (Throwable) {
            return null;
        }
    }

    /** Server version string (e.g. "5.0.x" or "10.5.6-MariaDB") or null when unavailable. */
    public function version(string $connection = self::CONNECTION): ?string
    {
        try {
            $db = DB::connection($connection);
            if ($db->getDriverName() === 'sqlite') {
                return 'SQLite ' . $db->selectOne('SELECT sqlite_version() AS v')->v;
            }
            return (string) $db->selectOne('SELECT VERSION() AS v')->v;
        } catch (Throwable) {
            return null;
        }
    }

    /** Connection check for a health page: SELECT 1 with its round-trip time. */
    public function ping(string $connection = self::CONNECTION): array
    {
        $t0 = hrtime(true);
        try {
            DB::connection($connection)->select('SELECT 1');
            return ['ok' => true, 'ms' => (int) round((hrtime(true) - $t0) / 1e6), 'error' => null];
        } catch (Throwable $e) {
            return [
                'ok'    => false,
                'ms'    => (int) round((hrtime(true) - $t0) / 1e6),
                // Error class and codes only: never the DSN, host or credentials in the message.
                // The MySQL error number tells e.g. 1115 "unknown character set" apart.
                'error' => class_basename($e) . ($e->getCode() ? ' ' . $e->getCode() : '')
                    . (is_int($e->errorInfo[1] ?? null) && (string) $e->errorInfo[1] !== (string) $e->getCode()
                        ? ' (MySQL ' . $e->errorInfo[1] . ')' : ''),
            ];
        }
    }
}
