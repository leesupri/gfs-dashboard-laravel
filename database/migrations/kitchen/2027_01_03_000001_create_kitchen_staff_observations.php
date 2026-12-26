<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6E.4B.1 (Part B): staff observations (phase6e4b1-incident-memory.md, section 4).
 * Application database only; nothing is written to Quinos. Additive: one new table, no existing row or column changes.
 *
 * kitchen_staff_observations: what a member of staff reported about a bill ("ticket received", "already served",
 *   "unable to verify", ...), recorded from an exception, incident or Order Investigation page. Append-only: the code
 *   never updates or deletes a row, and a later report that disagrees is a new row (both stay visible). A row is a
 *   statement (evidence class human_reported), never technical evidence: it resolves nothing, confirms no printing,
 *   authorises no recovery and changes no kitchen work, service record or Quinos data.
 *   request_id is unique: a repeated submission of the same form stores nothing new.
 *   The send (kitchen_source_orders id), station (kitchen_stations id) and item (kitchen_sales_line_snapshots id) are
 *   recorded where known, with display copies taken when the report was made.
 *
 * Not reused: kitchen_exception_findings (its staff_statement rows have no station, item or request id, and the incident
 * statement there is classed "confirmed"); kitchen_exception_observations (repeat detections by the integrity check).
 *
 * down() refuses while any staff observation exists (it would erase what staff reported).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! DB::connection($name)->pretending() && ! $schema->hasTable('kitchen_exceptions')) {
            throw new RuntimeException('Kitchen migration refused: the exception tables (2026_12_23_000001) must run first. Nothing was changed.');
        }

        $schema->create('kitchen_staff_observations', function (Blueprint $t) {
            $t->id();
            $t->string('request_id', 64)->unique();
            $t->unsignedBigInteger('quinos_sales_id');                    // the bill
            $t->unsignedBigInteger('exception_id')->nullable();           // the exception or incident page it was recorded on
            $t->unsignedBigInteger('source_order_id')->nullable();        // the send, where known
            $t->unsignedBigInteger('quinos_kitchen_order_id')->nullable(); // display copy of the send
            $t->unsignedBigInteger('station_id')->nullable();             // the station, where known
            $t->string('station_label', 120)->nullable();                 // display copy
            $t->unsignedBigInteger('sales_line_snapshot_id')->nullable(); // the item, where known
            $t->string('item_label', 191)->nullable();                    // display copy
            $t->string('kind', 30);                                       // ticket_received, ticket_not_received, ...
            $t->string('note', 500)->nullable();
            $t->string('context', 20);                                    // exception | incident | investigation
            $t->string('evidence_class', 20)->default('human_reported');
            $t->unsignedBigInteger('recorded_by');
            $t->dateTime('recorded_at');
            $t->index(['quinos_sales_id', 'id'], 'kitchen_staff_observations_bill_index');
            $t->index(['exception_id', 'id'], 'kitchen_staff_observations_exception_index');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasTable('kitchen_staff_observations')) {
            return;
        }
        if (DB::connection($name)->table('kitchen_staff_observations')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: staff observations exist. Dropping the table would erase what staff reported. Nothing was changed.');
        }
        $schema->drop('kitchen_staff_observations');
    }
};
