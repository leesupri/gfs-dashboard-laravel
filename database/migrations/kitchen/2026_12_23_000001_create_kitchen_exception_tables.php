<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 1A: Exception Management Centre and manual incidents.
 * Application database only. Notes, events, observations and findings are append-only:
 * the code never updates or deletes them (a superseded finding points to its successor).
 * See docs/kitchen-operations/database-design.md, section 2.4.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        $schema->create('kitchen_exceptions', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 20)->nullable()->unique();   // KEX-000123 / KIN-000045, set after insert
            $t->string('origin', 20);                  // integrity_check, collector, manual, system
            $t->string('check_type', 20);              // transaction, routing, coverage, incident, burst
            $t->string('code', 40);
            $t->string('severity', 10);                // error, warning, review, info
            $t->string('fingerprint', 191)->unique();
            $t->string('title');
            $t->string('status', 20)->default('open'); // open, investigating, confirmed, rejected, resolved, auto_cleared
            $t->unsignedBigInteger('parent_exception_id')->nullable()->index();
            $t->unsignedBigInteger('merged_into_id')->nullable();
            $t->unsignedBigInteger('assigned_to')->nullable();
            $t->unsignedInteger('observation_count')->default(1);
            $t->dateTime('first_observed_at');
            $t->dateTime('last_observed_at');
            $t->dateTime('condition_cleared_at')->nullable();   // the condition stopped holding while being worked
            $t->dateTime('recurred_at')->nullable();
            $t->unsignedInteger('recurrence_count')->default(0);
            $t->boolean('recurrence_reviewed')->default(true);
            $t->dateTime('auto_cleared_at')->nullable();
            $t->string('resolution_code', 30)->nullable();
            $t->text('resolution_note')->nullable();
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            // Denormalised filter keys (the subjects table holds the full list)
            $t->unsignedBigInteger('quinos_sales_id')->nullable()->index();
            $t->string('station', 120)->nullable();
            $t->string('terminal', 120)->nullable();
            $t->dateTime('subject_at')->nullable();     // when the subject happened (source time), for date filters
            // Manual incidents (origin = manual)
            $t->string('incident_category', 30)->nullable();
            $t->dateTime('incident_from')->nullable();
            $t->dateTime('incident_to')->nullable();
            $t->string('incident_bill_ref', 60)->nullable();
            $t->string('incident_table_ref', 60)->nullable();
            $t->string('incident_item_ref', 120)->nullable();
            $t->unsignedBigInteger('reported_by')->nullable();
            $t->dateTime('reported_at')->nullable();
            $t->json('details')->nullable();           // the latest detection details (counts, candidates)
            $t->unsignedInteger('version')->default(1); // optimistic lock for staff actions
            $t->timestamps();
            $t->index(['status', 'last_observed_at']);
            $t->index(['assigned_to', 'status']);
            $t->index(['code', 'status']);
            $t->index(['origin', 'status']);
            $t->index(['station', 'subject_at']);
            $t->index(['terminal', 'subject_at']);
            $t->index('subject_at');
            $t->index(['code', 'first_observed_at']);
        });

        $schema->create('kitchen_exception_subjects', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exception_id')->index();
            $t->string('subject_type', 20);            // bill, sales_line, source_line, source_order, item, printer, terminal, match_group, coverage
            $t->unsignedBigInteger('subject_id');      // local snapshot id, or the Quinos id for bills, items, printers
            $t->string('role', 10)->default('primary'); // primary, related
            $t->string('linked_by', 20)->default('system'); // system, staff
            $t->unsignedBigInteger('linked_by_staff_id')->nullable();
            $t->dateTime('created_at');
            $t->unique(['exception_id', 'subject_type', 'subject_id'], 'kitchen_exception_subjects_subject_unique');   // default name > 64 chars
            $t->index(['subject_type', 'subject_id']);
        });

        $schema->create('kitchen_exception_observations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exception_id');
            $t->string('check_run', 40)->nullable();
            $t->dateTime('observed_at');
            $t->string('details_hash', 40);
            $t->json('details')->nullable();            // only when the hash changed
            $t->index(['exception_id', 'observed_at']);
        });

        $schema->create('kitchen_exception_findings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exception_id')->nullable()->index();
            $t->unsignedBigInteger('quinos_sales_id')->nullable()->index();
            $t->string('finding_code', 40);
            $t->string('summary', 500);
            $t->string('evidence_class', 20);           // confirmed, inferred, uncertain, outside_coverage, unavailable
            $t->string('source_kind', 20);              // quinos_snapshot, portal_record, rule, staff_statement
            $t->string('source_table', 60)->nullable();
            $t->unsignedBigInteger('source_id')->nullable();
            $t->dateTime('source_at')->nullable();
            $t->string('source_terminal', 120)->nullable();
            $t->dateTime('observed_at')->nullable();
            $t->string('rule_code', 40)->nullable();
            $t->unsignedInteger('rule_version')->nullable();
            $t->unsignedBigInteger('statement_by')->nullable();
            $t->unsignedBigInteger('superseded_by_id')->nullable();
            $t->dateTime('created_at');
        });

        $schema->create('kitchen_exception_notes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exception_id')->index();
            $t->unsignedBigInteger('author_id');
            $t->text('body');
            $t->unsignedBigInteger('corrects_note_id')->nullable();
            $t->dateTime('created_at');
        });

        $schema->create('kitchen_exception_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exception_id');
            $t->string('event', 30);                    // created, observed_again, status_changed, assigned, note_added, ...
            $t->string('from_value', 120)->nullable();
            $t->string('to_value', 120)->nullable();
            $t->string('reason', 1000)->nullable();
            $t->string('actor_type', 10);               // staff, system
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->dateTime('created_at');
            $t->index(['exception_id', 'id']);
        });

        // Records the system suggests for a manual incident. Nothing is attached until a person accepts it.
        $schema->create('kitchen_incident_suggestions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('exception_id')->index();
            $t->string('subject_type', 20);             // bill, sales_line, source_line, exception, coverage
            $t->unsignedBigInteger('subject_id');
            $t->string('label', 255);
            $t->string('reason', 255);                  // why it was suggested
            $t->string('evidence_class', 20);           // how sure the suggestion is (usually uncertain)
            $t->string('state', 10)->default('suggested'); // suggested, accepted, rejected
            $t->unsignedBigInteger('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['exception_id', 'subject_type', 'subject_id'], 'kitchen_incident_suggestions_subject_unique');   // default name > 64 chars
        });

        // Supervisor exclusions: items that are intentionally never prepared (order-integrity.md, 2.2).
        $schema->create('kitchen_no_preparation_rules', function (Blueprint $t) {
            $t->id();
            $t->string('match_type', 20);               // item_id, description_prefix
            $t->string('match_value', 120);
            $t->string('reason', 255);
            $t->boolean('active')->default(true);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('deactivated_by')->nullable();
            $t->dateTime('deactivated_at')->nullable();
            $t->timestamps();
            $t->index(['active', 'match_type']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        foreach (['kitchen_no_preparation_rules', 'kitchen_incident_suggestions', 'kitchen_exception_events', 'kitchen_exception_notes',
            'kitchen_exception_findings', 'kitchen_exception_observations', 'kitchen_exception_subjects', 'kitchen_exceptions'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
