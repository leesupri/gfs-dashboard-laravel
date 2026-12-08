<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart Report Cache tables — application database (db_gfs_dashboard) only.
 *
 *  report_cache        cached report results (Laravel database-cache layout)
 *  report_cache_locks  atomic locks shared by the app and scheduler containers
 *  report_cache_runs   lightweight execution history (no report contents)
 */
return new class extends Migration
{
    private const CONNECTION = 'mysql';

    public function up(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);

        $schema->create('report_cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });

        $schema->create('report_cache_locks', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });

        $schema->create('report_cache_runs', function (Blueprint $table) {
            $table->id();
            $table->string('report_key', 60)->index();
            $table->string('trigger', 20);            // request, stale-refresh, schedule, manual, console
            $table->string('status', 20)->index();    // success, failed, skipped, too-large
            $table->string('scope_hash', 16)->nullable();
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('payload_bytes')->nullable();
            $table->string('message', 255)->nullable(); // short failure/skip reason; never SQL bindings
            $table->foreignId('staff_user_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);
        $schema->dropIfExists('report_cache_runs');
        $schema->dropIfExists('report_cache_locks');
        $schema->dropIfExists('report_cache');
    }

    /** Refuse to run if the app connection were ever pointed at the Quinos database. */
    private function guardAppDatabase(): void
    {
        $app    = config('database.connections.' . self::CONNECTION);
        $quinos = config('database.connections.reports_mysql');

        if (($app['driver'] ?? null) === 'mysql'
            && ($app['database'] ?? null) === ($quinos['database'] ?? '__none__')
            && ($app['host'] ?? null) === ($quinos['host'] ?? '__none__')) {
            throw new RuntimeException('Report cache migration refused: the app connection points at the Quinos database.');
        }
    }
};
