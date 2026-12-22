<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 1: collector state, runs, coverage and terminal clocks.
 * Application database only (config kitchen.app_connection). Never auto-loaded:
 *   php artisan migrate --path=database/migrations/kitchen
 * See docs/kitchen-operations/database-design.md, sections 2.5-2.6.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        $schema->create('kitchen_collector_state', function (Blueprint $t) {
            $t->string('stream', 40)->primary();
            $t->unsignedBigInteger('watermark_id')->nullable();
            $t->dateTime('initialised_at')->nullable();
            $t->dateTime('last_success_at')->nullable();
            $t->dateTime('previous_success_at')->nullable();
            $t->dateTime('last_attempt_at')->nullable();
            $t->dateTime('last_activity_at')->nullable();
            $t->unsignedInteger('consecutive_failures')->default(0);
            $t->dateTime('backoff_until')->nullable();
            $t->dateTime('circuit_open_since')->nullable();
            $t->string('last_error_code', 40)->nullable();
            $t->dateTime('last_error_at')->nullable();
            $t->json('extra')->nullable();
            $t->timestamps();
        });

        $schema->create('kitchen_collector_runs', function (Blueprint $t) {
            $t->id();
            $t->string('trigger', 20);                 // scheduled, manual, dry_run
            $t->string('status', 20)->index();         // running, ok, partial, failed, skipped_locked, refused
            $t->dateTime('started_at')->index();
            $t->dateTime('finished_at')->nullable();
            $t->unsignedInteger('cycles')->default(0);
            $t->unsignedInteger('failed_cycles')->default(0);
            $t->unsignedInteger('queries')->default(0);
            $t->json('rows_read')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->integer('lag_seconds')->nullable();
            $t->integer('db_clock_offset_seconds')->nullable();
            $t->string('error_code', 40)->nullable();
            $t->string('error_message', 255)->nullable(); // short; never SQL, bindings or a stack trace
            $t->timestamps();
        });

        $schema->create('kitchen_coverage_periods', function (Blueprint $t) {
            $t->id();
            $t->string('stream', 40);
            $t->dateTime('covered_from');
            $t->dateTime('covered_to')->nullable();     // null: ongoing (up to the stream's last success)
            $t->string('ended_reason', 30)->nullable(); // collector_stopped, quinos_unreachable, lag_exceeded, app_db_error, unknown
            $t->timestamps();
            $t->index(['stream', 'covered_from']);
        });

        $schema->create('kitchen_terminal_clocks', function (Blueprint $t) {
            $t->id();
            $t->string('terminal', 120);
            $t->string('method', 20);                   // collector_bound, operator_check, db_server
            $t->date('sample_date');
            $t->integer('offset_min_seconds')->nullable(); // certain lower bound: offset >= this
            $t->integer('offset_max_seconds')->nullable(); // estimated upper bound (activity-log samples)
            $t->unsignedInteger('sample_count')->default(0);
            $t->unsignedInteger('upper_sample_count')->default(0);
            $t->string('measured_by', 120)->nullable();
            $t->dateTime('measured_at');
            $t->dateTime('valid_from');
            $t->dateTime('valid_to')->nullable();
            $t->timestamps();
            $t->unique(['terminal', 'method', 'sample_date']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        foreach (['kitchen_terminal_clocks', 'kitchen_coverage_periods', 'kitchen_collector_runs', 'kitchen_collector_state'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
