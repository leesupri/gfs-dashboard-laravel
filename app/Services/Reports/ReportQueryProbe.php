<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Cheap, read-only questions to the Quinos server, used for concurrency safety and health.
 *
 * Quinos runs MySQL 5.0, which has no per-query timeout: once a report query has started it
 * runs to completion even if the PHP side gives up or a lock lease expires. To avoid starting
 * a duplicate of a query that is still running, every calculation records the MySQL
 * connection id it uses; a later process asks the server whether that connection still exists.
 *
 * Never reads report tables. SHOW PROCESSLIST lists only this database user's own connections.
 */
class ReportQueryProbe
{
    private const CONNECTION = 'reports_mysql';

    /** MySQL thread id of this process's Quinos connection, or null when unknown. */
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
     */
    public function isAlive(int $connectionId): ?bool
    {
        try {
            $db = DB::connection(self::CONNECTION);
            if ($db->getDriverName() !== 'mysql') {
                return null;
            }
            foreach ($db->select('SHOW PROCESSLIST') as $row) {
                if ((int) ($row->Id ?? $row->id ?? 0) === $connectionId) {
                    return true;
                }
            }
            return false;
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
                // Error class and code only: never the DSN, host or credentials in the message.
                'error' => class_basename($e) . ($e->getCode() ? ' ' . $e->getCode() : ''),
            ];
        }
    }
}
