<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6B: collection, runner and serving records (phase6b-implementation.md,
 * sections 3-5). Application database only; nothing is written to Quinos.
 *
 * kitchen_work_items gains the service workflow in force when the work was created (like the Phase 6A
 * coordination policy), so a later settings change never rewrites the history of work on the pass:
 *  - service_mode   full (Ready → Collected → Served), direct (Ready → Served, with explicit direct-service
 *                   evidence) or takeaway (Ready → Collected → Handed over); null = not recorded;
 *  - service_basis  configured_at_creation, or null.
 * Existing rows are NOT backfilled: nothing proves which workflow applied to them.
 *
 * kitchen_service_lines: one row per logical item (one top-level kitchen line), created at its first
 * service action, holding the service counters (portions, decimal-safe) and an optimistic version.
 * The workflow is fixed on the row when it is created and never changes afterwards.
 *
 * kitchen_service_events: append-only history. Every collection, service, handover, return, problem
 * report and supervisor correction is a new row; nothing is updated or deleted. Each row keeps who
 * acted (the portal account), who physically handled the food and on what basis (self-reported,
 * selected on a shared screen, or recorded by a supervisor), the bill, send and table at the time, the
 * item fingerprint and the workflow version. (service_line_id, request_id) is unique: a repeated
 * request is recognised, never applied twice.
 *
 * down() refuses while any service event exists (it would erase who collected and served what).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        // --pretend runs no query (hasColumn would read false), so the precondition is checked on real runs only.
        if (! DB::connection($name)->pretending() && ! $schema->hasColumn('kitchen_work_items', 'coord_role')) {
            throw new RuntimeException('Kitchen migration refused: the Phase 6A coordination policy (2026_12_29_000001) must run first. Nothing was changed.');
        }

        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->string('service_mode', 12)->nullable()->after('coordination_basis');
            $t->string('service_basis', 24)->nullable()->after('service_mode');
        });

        $schema->create('kitchen_service_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('source_line_id')->unique();          // the logical item (top-level kitchen line)
            $t->unsignedBigInteger('source_order_id')->index();          // the send
            $t->unsignedBigInteger('quinos_sales_id_at_send')->nullable()->index();
            $t->string('service_mode', 12);                              // full | direct | takeaway, fixed at creation
            $t->string('service_basis', 32);                             // how the mode was decided
            $t->unsignedSmallInteger('workflow_version')->default(1);
            $t->decimal('qty_collected', 10, 3)->default(0);             // portions collected from the pass (gross)
            $t->decimal('qty_served', 10, 3)->default(0);                // collected portions served or handed over
            $t->decimal('qty_direct', 10, 3)->default(0);                // portions served directly (no collection step)
            $t->decimal('qty_returned', 10, 3)->default(0);              // collected portions returned to the pass (gross)
            $t->decimal('qty_released', 10, 3)->default(0);              // returned portions confirmed fit to collect again
            $t->decimal('qty_withdrawn', 10, 3)->default(0);             // returned portions confirmed not to be delivered again
            $t->decimal('qty_settled_excess', 10, 3)->default(0);        // portions beyond the active quantity a supervisor reviewed
            $t->boolean('needs_review')->default(false);
            $t->string('review_reason', 255)->nullable();
            $t->timestamp('first_collected_at')->nullable();
            $t->timestamp('last_event_at')->nullable()->index();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
        });

        $schema->create('kitchen_service_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('service_line_id')->index();
            $t->string('event', 24);
            $t->decimal('quantity', 10, 3)->nullable();
            $t->unsignedBigInteger('actor_staff_id')->nullable()->index();      // the portal account that acted
            $t->unsignedBigInteger('handler_staff_id')->nullable()->index();    // the person who physically handled the food
            $t->string('handler_basis', 28)->nullable();                        // self_reported | selected_on_shared_screen | supervisor_recorded
            $t->string('station_keys', 100)->nullable();                        // stations of the item, e.g. "2,5"
            $t->unsignedBigInteger('source_order_id')->nullable();
            $t->unsignedBigInteger('bill_at_send')->nullable()->index();
            $t->unsignedBigInteger('bill_at_action')->nullable();
            $t->string('table_at_send', 40)->nullable();
            $t->string('table_at_action', 40)->nullable();
            $t->string('service_mode', 12)->nullable();
            $t->unsignedSmallInteger('workflow_version')->nullable();
            $t->string('source_version', 64)->nullable();                       // fingerprint of the item as the screen showed it
            $t->string('request_id', 64);
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('corrects_event_id')->nullable();
            $t->json('details')->nullable();
            $t->timestamp('created_at')->nullable()->index();
            $t->unique(['service_line_id', 'request_id'], 'kitchen_service_events_line_request_unique');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if ($schema->hasTable('kitchen_service_events') && DB::connection($name)->table('kitchen_service_events')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: service events record who collected, served and returned food. '
                . 'Dropping them would erase that evidence. Nothing was changed.');
        }
        if ($schema->hasColumn('kitchen_work_items', 'service_basis')
            && DB::connection($name)->table('kitchen_work_items')->where('service_basis', 'configured_at_creation')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: work items record the service workflow they were created with. '
                . 'Dropping it would make open work follow the current settings. Nothing was changed.');
        }
        $schema->dropIfExists('kitchen_service_events');
        $schema->dropIfExists('kitchen_service_lines');
        if ($schema->hasColumn('kitchen_work_items', 'service_mode')) {
            $schema->table('kitchen_work_items', function (Blueprint $t) {
                $t->dropColumn(['service_mode', 'service_basis']);
            });
        }
    }
};
