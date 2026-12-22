<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 2: portal stations and their Quinos printer assignments
 * (station-routing.md, 4; database-design.md, 2.1). Application database only: nothing here
 * changes a Quinos printer, item or terminal.
 *
 * Assignments are versioned. A draft row (state draft, valid_from null) has no effect until a
 * supervisor applies it; applying sets valid_from, and ending an assignment sets valid_to. Rows
 * that were ever applied are never deleted. kitchen_station_events is append-only.
 *
 * down() refuses to drop tables that hold supervisor configuration: delete the rows on purpose first.
 */
return new class extends Migration
{
    private const TABLES = ['kitchen_station_events', 'kitchen_station_printers', 'kitchen_stations'];

    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        $schema->create('kitchen_stations', function (Blueprint $t) {
            $t->id();
            $t->string('code', 40)->unique();
            $t->string('name', 120);
            $t->string('description', 500)->nullable();
            $t->string('kind', 20)->default('preparation');   // preparation, expo, pass
            $t->string('status', 12)->default('draft');        // draft, active, inactive
            $t->integer('sort_order')->default(0);
            $t->unsignedInteger('version')->default(1);         // optimistic lock
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->dateTime('published_at')->nullable();
            $t->unsignedBigInteger('published_by')->nullable();
            $t->timestamps();
            $t->index(['status', 'sort_order']);
        });

        $schema->create('kitchen_station_printers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('station_id');
            $t->unsignedBigInteger('quinos_printer_id');
            $t->string('quinos_printer_name')->nullable();     // exact name when assigned (trailing spaces kept)
            $t->string('role', 20);                             // prepare, paper_expectation, expo, ignore
            $t->string('state', 10)->default('draft');          // draft, applied, ended, discarded
            $t->boolean('end_pending')->default(false);         // draft removal of an applied row
            $t->dateTime('valid_from')->nullable();
            $t->dateTime('valid_to')->nullable();
            $t->string('note', 255)->nullable();
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('applied_by')->nullable();
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->timestamps();
            $t->foreign('station_id', 'kitchen_station_printers_station_fk')->references('id')->on('kitchen_stations')->restrictOnDelete();
            $t->index(['station_id', 'state'], 'kitchen_station_printers_station_state_index');
            $t->index(['quinos_printer_id', 'valid_from'], 'kitchen_station_printers_printer_from_index');
        });

        $schema->create('kitchen_station_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('station_id')->index();
            $t->string('event', 40);
            $t->string('summary', 500);
            $t->json('details')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->dateTime('created_at');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($name = KitchenMigrationGuard::assertSafe());
        foreach (self::TABLES as $table) {
            if ($schema->hasTable($table) && Illuminate\Support\Facades\DB::connection($name)->table($table)->exists()) {
                throw new RuntimeException("Kitchen migration rollback refused: {$table} holds station configuration. "
                    . 'Export and delete those rows on purpose before rolling back; collected evidence is not affected either way.');
            }
        }
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
    }
};
