<?php

namespace App\Services\Kitchen\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Guard for the kitchen migrations (database/migrations/kitchen, never auto-loaded).
 *
 * A kitchen migration refuses to run when:
 *  - APP_ENV is production and KITCHEN_ALLOW_PRODUCTION_MIGRATIONS is not set (gates G1-G3);
 *  - the target connection is the Quinos connection, or names the same MySQL database;
 *  - the target is a forbidden application-database host (the production container);
 *  - the target connection uses the Quinos account;
 *  - the target database already holds Quinos tables.
 */
final class KitchenMigrationGuard
{
    /** Tables that only a Quinos database has. */
    private const QUINOS_TABLES = ['tbl_sales', 'tbl_sales_lines', 'tbl_kitchen_orders', 'tbl_items', 'tbl_printers'];

    public static function connection(): string
    {
        return (string) config('kitchen.app_connection', 'mysql');
    }

    public static function assertSafe(?string $connection = null): string
    {
        $name = $connection ?? self::connection();
        $sourceName = (string) config('kitchen.collector.source_connection', 'reports_mysql');

        $target = config("database.connections.$name");
        $inMemory = is_array($target) && ($target['driver'] ?? null) === 'sqlite' && ($target['database'] ?? null) === ':memory:';

        // An in-memory SQLite database (kitchen:dry-run, tests) disappears with the process: always allowed.
        if (! $inMemory && app()->environment('production') && ! config('kitchen.migrations.allow_production')) {
            self::refuse('APP_ENV is production. Kitchen migrations are development-only until gates G1-G3 are signed off.');
        }

        if (self::isQuinosConnection($name)) {
            self::refuse("connection [$name] is the Quinos connection.");
        }
        // The migrator records migrations on its own connection (--database): it must be the same one,
        // so the bookkeeping table never lands anywhere else.
        $running = DB::getDefaultConnection();
        if ($connection === null && $running !== $name) {
            self::refuse("run with --database=$name (the kitchen application connection), not [$running].");
        }

        if (! is_array($target)) {
            self::refuse("connection [$name] is not configured.");
        }

        if (in_array($target['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $host = strtolower(trim((string) ($target['host'] ?? '')));
            foreach ((array) config('kitchen.migrations.forbidden_hosts', []) as $forbidden) {
                if ($host !== '' && $host === strtolower(trim((string) $forbidden))) {
                    self::refuse("host [$host] is a forbidden application-database host.");
                }
            }

            foreach (array_unique([$sourceName, 'reports_mysql']) as $quinosName) {
                $quinos = config("database.connections.$quinosName");
                if (! is_array($quinos)) {
                    continue;
                }
                if (strcasecmp((string) ($target['database'] ?? ''), (string) ($quinos['database'] ?? "\0")) === 0) {
                    self::refuse('the target database has the same name as the Quinos database.');
                }
                if (($target['username'] ?? null) !== null && ($target['username'] ?? null) === ($quinos['username'] ?? "\0")) {
                    self::refuse('the target connection uses the Quinos account.');
                }
            }
        }

        $schema = Schema::connection($name);
        foreach (self::QUINOS_TABLES as $table) {
            if ($schema->hasTable($table)) {
                self::refuse("the target database contains the Quinos table [$table].");
            }
        }

        return $name;
    }

    /** The Quinos connection, its configured name, or the collector's clone of it. */
    public static function isQuinosConnection(?string $name): bool
    {
        $sourceName = (string) config('kitchen.collector.source_connection', 'reports_mysql');

        return $name !== null && in_array($name, [$sourceName, 'reports_mysql', 'kitchen_quinos'], true);
    }

    /**
     * Any migrate command pointed at Quinos (--database=reports_mysql) is refused before Laravel
     * creates its migrations table there. Registered for every migration, not only the kitchen ones.
     */
    public static function refuseMigrateCommandOnQuinos(?string $command, ?string $database): void
    {
        if ($command !== null && str_starts_with($command, 'migrate') && self::isQuinosConnection($database)) {
            throw new RuntimeException("Migration refused: [$database] is the Quinos connection, which is read-only.");
        }
    }

    private static function refuse(string $why): never
    {
        throw new RuntimeException('Kitchen migration refused: ' . $why);
    }
}
