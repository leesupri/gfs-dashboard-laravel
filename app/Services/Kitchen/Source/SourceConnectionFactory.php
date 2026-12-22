<?php

namespace App\Services\Kitchen\Source;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Opens the Quinos connection for the collector. On MySQL / MariaDB it is a clone of the
 * configured read-only connection (reports_mysql) with a short connect timeout, so the
 * existing reports' connection settings stay untouched. Elsewhere (SQLite in tests) the
 * configured connection is used as it is.
 */
class SourceConnectionFactory
{
    public const CLONE = 'kitchen_quinos';

    public function connect(): ConnectionInterface
    {
        return DB::connection($this->name());
    }

    public function name(): string
    {
        $base = (string) config('kitchen.collector.source_connection', 'reports_mysql');
        $cfg = config("database.connections.$base");
        if (! is_array($cfg)) {
            throw new SourceRefusedException('source_not_configured', "The Quinos connection [$base] is not configured.");
        }

        if (! in_array($cfg['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            return $base;
        }

        $cfg['options'] = (array) ($cfg['options'] ?? []);
        $cfg['options'][PDO::ATTR_TIMEOUT] = max(1, (int) config('kitchen.collector.connect_timeout_seconds', 3));
        config(['database.connections.' . self::CLONE => $cfg]);

        return self::CLONE;
    }

    /**
     * Drop the collector's own connection so the next cycle reconnects (after a failure). Only the
     * clone is purged: the configured connection belongs to the reports and is never touched.
     */
    public function reset(): void
    {
        if ($this->name() === self::CLONE) {
            DB::purge(self::CLONE);
        }
    }
}
