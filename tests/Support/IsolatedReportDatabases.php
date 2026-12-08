<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Points BOTH database connections at throw-away in-memory SQLite before anything runs:
 *  - "mysql" (the app DB) — several migrations hard-code this connection name, so the
 *    connection itself is replaced rather than relying on DB_CONNECTION;
 *  - "reports_mysql" (Quinos) — an empty SQLite DB, so any stray report query fails
 *    instead of reaching the real Quinos server.
 */
trait IsolatedReportDatabases
{
    protected function isolateDatabases(): void
    {
        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];

        config([
            'database.connections.mysql'         => $sqlite,
            'database.connections.reports_mysql' => $sqlite,
            'database.default'                   => 'mysql',
            'cache.default'                      => 'array',
            'session.driver'                     => 'array',
            'mail.default'                       => 'array',
            'queue.default'                      => 'sync',
            'logging.default'                    => 'null',
        ]);
        DB::purge('mysql');
        DB::purge('reports_mysql');

        foreach (['mysql', 'reports_mysql'] as $c) {
            if (DB::connection($c)->getDriverName() !== 'sqlite') {
                throw new RuntimeException("SAFETY: connection [$c] is not in-memory SQLite; refusing to run tests.");
            }
        }

        Artisan::call('migrate', ['--database' => 'mysql', '--force' => true]);

        // The real probe cannot verify a SQLite "Quinos" (no process list), which correctly pauses
        // all background work; tests get a fake one that answers. Tests replace it as needed.
        $this->app->instance(\App\Services\Reports\ReportQueryProbe::class, new FakeQueryProbe());
    }
}
