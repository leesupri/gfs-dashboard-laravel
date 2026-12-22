<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 5: Recovery Management Centre (phase5-implementation.md, section 11).
 * Application database only: nothing here writes to Quinos, and no table drives a printer.
 *
 *  - kitchen_recovery_cases          one per kitchen send (source order) and station: the recovery case
 *  - kitchen_recovery_attempts       each request, with its own reference, lifecycle, frozen document
 *                                    and the evidence hash it was requested and authorised against
 *  - kitchen_recovery_attempt_lines  the selected lines as they were when requested (original sent,
 *                                    effective active and recorded preparation quantities kept apart)
 *  - kitchen_recovery_events         append-only history: who, when, what, and the evidence class
 *                                    (system observed, inferred, human reported, decision)
 *
 * Identifiers stay below MariaDB's 64-character limit (longest 46). down() refuses while any recovery
 * record exists: recovery evidence is never discarded by a rollback.
 */
return new class extends Migration
{
    private const TABLES = ['kitchen_recovery_events', 'kitchen_recovery_attempt_lines', 'kitchen_recovery_attempts', 'kitchen_recovery_cases'];

    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        $schema->create('kitchen_recovery_cases', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 16)->unique();
            $t->unsignedBigInteger('source_order_id');                 // the kitchen send (kitchen_source_orders)
            $t->unsignedBigInteger('station_key');                     // the station at send time (historical routing)
            $t->unsignedBigInteger('quinos_kitchen_order_id');
            $t->unsignedBigInteger('quinos_sales_id_at_send')->nullable();
            $t->string('status', 12)->default('open');                 // open, closed
            $t->unsignedInteger('attempt_count')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->string('close_reason', 255)->nullable();
            $t->timestamps();
            $t->unique(['source_order_id', 'station_key'], 'kitchen_recovery_cases_order_station_unique');
            $t->index('quinos_sales_id_at_send', 'kitchen_recovery_cases_bill_index');
        });

        $schema->create('kitchen_recovery_attempts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('case_id');
            $t->string('reference', 24)->unique();                     // RCV-000001-01
            $t->unsignedInteger('sequence');
            $t->string('request_id', 64)->unique('kitchen_recovery_attempts_request_unique');
            $t->string('method', 16);                                  // quinos_reprint, portal_ticket
            $t->string('status', 20);
            $t->string('reason_code', 24);
            $t->string('reason_text', 500);
            $t->boolean('is_repeat')->default(false);
            $t->unsignedBigInteger('repeat_of_id')->nullable();
            $t->boolean('requires_review')->default(false);
            $t->json('review_reasons')->nullable();
            $t->string('evidence_hash', 64);                           // the evidence the request (or its refresh) was made against
            $t->json('evidence')->nullable();
            $t->string('authorised_hash', 64)->nullable();
            $t->json('document')->nullable();                          // frozen at authorisation, never changed afterwards
            $t->unsignedSmallInteger('paper_width')->nullable();       // 58 or 80 (mm)
            $t->unsignedBigInteger('destination_station_id')->nullable(); // authorised destination (never redirected automatically)
            $t->unsignedBigInteger('exception_id')->nullable();        // optional link to an exception or incident
            $t->unsignedBigInteger('quinos_activity_event_id')->nullable(); // observed Quinos reprint request, when linked
            $t->unsignedBigInteger('requested_by');
            $t->dateTime('requested_at');
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->string('review_note', 500)->nullable();
            $t->unsignedBigInteger('authorised_by')->nullable();
            $t->dateTime('authorised_at')->nullable();
            $t->unsignedBigInteger('document_generated_by')->nullable();
            $t->dateTime('document_generated_at')->nullable();
            $t->unsignedBigInteger('handed_off_by')->nullable();
            $t->dateTime('handed_off_at')->nullable();
            $t->string('handoff_channel', 16)->nullable();             // simulated, browser_dialog, quinos_pos
            $t->dateTime('outcome_unknown_at')->nullable();
            $t->unsignedBigInteger('receipt_reported_by')->nullable();
            $t->dateTime('receipt_reported_at')->nullable();
            $t->string('receipt_statement', 500)->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['case_id', 'status'], 'kitchen_recovery_attempts_case_status_index');
            $t->index(['status', 'requested_at'], 'kitchen_recovery_attempts_status_index');
            $t->index('exception_id', 'kitchen_recovery_attempts_exception_index');
        });

        $schema->create('kitchen_recovery_attempt_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('attempt_id');
            $t->unsignedBigInteger('work_item_id');
            $t->unsignedBigInteger('source_line_id');
            $t->unsignedBigInteger('parent_work_item_id')->nullable();  // modifiers and instructions follow their item
            $t->string('role', 12);                                      // item, modifier, instruction
            $t->string('description', 255);
            $t->string('modifiers_text', 255)->nullable();
            $t->decimal('quantity_sent', 12, 3);
            $t->decimal('quantity_active', 12, 3);
            $t->decimal('qty_started', 12, 3)->default(0);
            $t->decimal('qty_ready', 12, 3)->default(0);
            $t->string('status_at_request', 16);
            $t->dateTime('created_at')->nullable();
            $t->index('attempt_id', 'kitchen_recovery_lines_attempt_index');
            $t->index('work_item_id', 'kitchen_recovery_lines_work_item_index');
        });

        $schema->create('kitchen_recovery_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('case_id');
            $t->unsignedBigInteger('attempt_id')->nullable();
            $t->string('event', 32);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->string('actor_type', 10);                                // staff, system
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('evidence_class', 16);                            // system_observed, inferred, human_reported, decision
            $t->string('statement', 500)->nullable();
            $t->json('details')->nullable();
            $t->string('request_id', 64)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->unique(['attempt_id', 'request_id'], 'kitchen_recovery_events_attempt_request_unique');
            $t->index('case_id', 'kitchen_recovery_events_case_index');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        foreach (self::TABLES as $table) {
            if ($schema->hasTable($table) && DB::connection($name)->table($table)->exists()) {
                throw new RuntimeException("Kitchen migration rollback refused: {$table} holds recovery records. "
                    . 'Recovery requests, authorisations and outcome statements are audit evidence and are never discarded by a rollback.');
            }
        }
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
    }
};
