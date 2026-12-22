<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 3: Live Kitchen Monitor and station acknowledgement
 * (workflow-and-statuses.md; database-design.md, 2.3; phase3-implementation.md).
 * Application database only: nothing here writes to Quinos, and acknowledgement never touches
 * a Quinos `completed` or employee field.
 *
 *  - kitchen_work_items: one row per kitchen line per station (station_key 0 = not assigned to
 *    a station: routing uncertain or unmapped). Acknowledgement is a conditional update of the
 *    pending row, so a second staff member can never overwrite the first.
 *  - kitchen_work_item_events: append-only staff actions (acknowledgement), with the source snapshot.
 *  - kitchen_settings / kitchen_setting_changes: monitoring and routing settings with an audit trail.
 *  - kitchen_station_staff: which staff see which station on the station view.
 *
 * down() refuses while staff actions, settings or station staff exist. Unacknowledged work items are
 * derived from collected kitchen lines and are rebuilt by the next collection, so they do not block it.
 */
return new class extends Migration
{
    private const TABLES = ['kitchen_station_staff', 'kitchen_setting_changes', 'kitchen_settings', 'kitchen_work_item_events', 'kitchen_work_items'];

    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        $schema->create('kitchen_work_items', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('source_line_id');
            $t->unsignedBigInteger('source_order_id')->nullable()->index();
            $t->unsignedBigInteger('station_key')->default(0);      // station id, or 0 = unassigned
            $t->unsignedBigInteger('station_id')->nullable();
            $t->json('printer_ids')->nullable();                    // the printers that put the line at this station
            $t->string('assignment', 12);                           // mapped, unassigned
            $t->string('routing_status', 30)->nullable();           // resolver status at assignment
            $t->string('routing_class', 20)->nullable();            // evidence class of the routing
            $t->string('routing_note', 255)->nullable();
            $t->dateTime('eligible_at')->nullable();                // display eligibility, portal clock
            $t->string('timing_basis', 20);                         // observed, scheduled, outside_coverage, unavailable
            $t->integer('prep_delay_seconds')->nullable();          // display - created, same (terminal) clock
            $t->string('status', 16)->default('pending');           // pending, acknowledged
            $t->dateTime('acknowledged_at')->nullable();
            $t->unsignedBigInteger('acknowledged_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->unique(['source_line_id', 'station_key'], 'kitchen_work_items_line_station_unique');
            $t->index(['station_key', 'status', 'eligible_at'], 'kitchen_work_items_station_status_index');
            $t->index(['status', 'eligible_at'], 'kitchen_work_items_status_eligible_index');
        });

        $schema->create('kitchen_work_item_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('work_item_id')->index();
            $t->string('event', 30);                                // acknowledged
            $t->unsignedBigInteger('station_id')->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('request_id', 64)->nullable()->index();      // idempotency key of the staff action
            $t->json('source_snapshot')->nullable();                // the kitchen line as it was when acted on
            $t->json('details')->nullable();
            $t->dateTime('created_at');
        });

        $schema->create('kitchen_settings', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 12);                                // system, station
            $t->unsignedBigInteger('scope_id')->default(0);
            $t->string('key', 60);
            $t->string('value', 255);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('updated_by');
            $t->timestamps();
            $t->unique(['scope', 'scope_id', 'key'], 'kitchen_settings_scope_key_unique');
        });

        $schema->create('kitchen_setting_changes', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 12);
            $t->unsignedBigInteger('scope_id')->default(0);
            $t->string('key', 60);
            $t->string('old_value', 255)->nullable();               // null: the default applied
            $t->string('new_value', 255)->nullable();               // null: reset to the default
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('actor_id');
            $t->dateTime('created_at');
            $t->index(['scope', 'scope_id', 'key'], 'kitchen_setting_changes_scope_key_index');
        });

        $schema->create('kitchen_station_staff', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('station_id')->index();
            $t->unsignedBigInteger('staff_user_id');
            $t->boolean('active')->default(true);
            $t->unsignedBigInteger('assigned_by');
            $t->unsignedBigInteger('removed_by')->nullable();
            $t->dateTime('removed_at')->nullable();
            $t->timestamps();
            $t->index(['staff_user_id', 'active'], 'kitchen_station_staff_user_index');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        $db = DB::connection($name);
        // Work items are derived from collected kitchen lines and can be rebuilt; staff actions and settings cannot.
        $held = [
            'kitchen_work_item_events' => fn () => $db->table('kitchen_work_item_events')->exists(),
            'kitchen_work_items' => fn () => $db->table('kitchen_work_items')->where('status', '!=', 'pending')->exists(),
            'kitchen_settings' => fn () => $db->table('kitchen_settings')->exists(),
            'kitchen_setting_changes' => fn () => $db->table('kitchen_setting_changes')->exists(),
            'kitchen_station_staff' => fn () => $db->table('kitchen_station_staff')->exists(),
        ];
        foreach ($held as $table => $exists) {
            if ($schema->hasTable($table) && $exists()) {
                throw new RuntimeException("Kitchen migration rollback refused: {$table} holds acknowledgements, settings or station staff. "
                    . 'They are portal records; export and delete them on purpose first. Collected evidence is not affected.');
            }
        }
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
    }
};
