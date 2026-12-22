<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 1: read-only snapshots of Quinos records and configuration.
 * Quinos ids are plain columns with no foreign key to Quinos. Source times are the Quinos
 * (terminal-clock) values as recorded; *_seen_at / observed_* are the portal clock.
 * See docs/kitchen-operations/database-design.md, sections 2.1-2.2 and 2.7.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        // ── Configuration history (a new row only when the hash changes) ──────────────
        $schema->create('kitchen_printer_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_printer_id');
            $t->string('name')->nullable();            // exact, trailing spaces kept
            $t->boolean('active')->default(false);
            $t->boolean('kitchen_display')->default(false);
            $t->boolean('expo')->default(false);
            $t->boolean('order_no')->default(false);
            $t->boolean('label_printer')->default(false);
            $t->string('kitchen_station')->nullable();
            $t->string('path')->nullable();
            $t->string('socket')->nullable();
            $t->unsignedBigInteger('bumper_printer_id')->nullable();
            $t->unsignedBigInteger('backup_id')->nullable();
            $t->string('config_hash', 40);
            $t->dateTime('observed_from');
            $t->dateTime('observed_to')->nullable();
            $t->timestamps();
            $t->index(['quinos_printer_id', 'observed_to']);
            $t->index('observed_from');
        });

        $schema->create('kitchen_item_routing_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_item_id');
            $t->string('name')->nullable();
            $t->boolean('active')->default(false);
            $t->boolean('sales')->default(false);
            $t->boolean('is_modifier')->default(false);
            $t->boolean('is_combo')->default(false);
            $t->unsignedBigInteger('category_id')->nullable();
            foreach (range(1, 6) as $slot) {
                $t->unsignedBigInteger("printer{$slot}_id")->nullable();
            }
            $t->double('prep_time')->nullable();
            $t->string('routing_hash', 40);
            $t->dateTime('observed_from');
            $t->dateTime('observed_to')->nullable();
            $t->timestamps();
            $t->index(['quinos_item_id', 'observed_to']);
        });

        $schema->create('kitchen_terminal_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_station_id');
            $t->string('name')->nullable();
            foreach (range(1, 10) as $slot) {
                $t->unsignedBigInteger("printer{$slot}_id")->nullable();
            }
            $t->unsignedBigInteger('checker_printer_id')->nullable();
            $t->boolean('connect_all_printer')->default(false);
            $t->string('config_hash', 40);
            $t->dateTime('observed_from');
            $t->dateTime('observed_to')->nullable();
            $t->timestamps();
            $t->index(['quinos_station_id', 'observed_to']);
        });

        // ── Bills ─────────────────────────────────────────────────────────────────────
        $schema->create('kitchen_bill_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_sales_id')->unique();
            $t->string('table_name')->nullable();
            $t->string('table_name_first_seen')->nullable();
            $t->string('type')->nullable();
            $t->integer('pax')->nullable();
            $t->string('opening_terminal', 120)->nullable();
            $t->dateTime('source_opened_at')->nullable();
            $t->boolean('closed')->default(false);
            $t->boolean('void_check')->default(false);
            $t->string('void_reason')->nullable();
            $t->integer('version')->nullable();
            $t->unsignedBigInteger('quinos_invoice_id')->nullable();
            $t->string('presence', 10)->default('present');
            $t->dateTime('first_seen_at');
            $t->dateTime('last_seen_at');
            $t->dateTime('closed_seen_at')->nullable();
            $t->string('row_hash', 40);
            $t->timestamps();
            $t->index('source_opened_at');
            $t->index('table_name');
            $t->index('table_name_first_seen');
            $t->index('quinos_invoice_id');
            $t->index(['closed', 'presence']);
        });

        $schema->create('kitchen_bill_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('bill_snapshot_id')->index();
            $t->string('field', 30);
            $t->string('old_value')->nullable();
            $t->string('new_value')->nullable();
            $t->dateTime('observed_at');
            $t->unsignedBigInteger('activity_event_id')->nullable();
            $t->timestamps();
            $t->index(['field', 'new_value']);
            $t->index(['field', 'old_value']);
        });

        $schema->create('kitchen_bill_relations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('from_quinos_sales_id')->nullable();
            $t->unsignedBigInteger('to_quinos_sales_id')->nullable();
            $t->string('from_table')->nullable();
            $t->string('to_table')->nullable();
            $t->string('relation', 20);                // transfer_full, transfer_partial, merge, split, line_moved
            $t->unsignedBigInteger('sales_line_snapshot_id')->nullable();
            $t->string('evidence', 20);                // activity_log, ar_remark, line_moved
            $t->unsignedBigInteger('activity_event_id')->nullable();
            $t->dateTime('observed_at');
            $t->timestamps();
            $t->index('from_quinos_sales_id');
            $t->index('to_quinos_sales_id');
        });

        // ── Sales lines ───────────────────────────────────────────────────────────────
        $schema->create('kitchen_sales_line_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_sales_line_id')->unique();
            $t->unsignedBigInteger('quinos_sales_id')->nullable();
            $t->unsignedBigInteger('quinos_sales_id_first_seen')->nullable();
            $t->unsignedBigInteger('quinos_item_id')->nullable();
            $t->unsignedBigInteger('quinos_parent_id')->nullable();
            $t->integer('type');
            $t->string('description')->nullable();
            $t->double('quantity');
            $t->double('void_quantity')->default(0);
            $t->string('void_reason')->nullable();
            $t->string('remark')->nullable();
            $t->string('ar_remark')->nullable();
            $t->string('department')->nullable();
            $t->string('terminal', 120)->nullable();       // tbl_sales_lines.createdAt
            $t->unsignedBigInteger('quinos_employee_id')->nullable();
            $t->dateTime('source_created_at')->nullable();
            $t->dateTime('source_void_at')->nullable();
            $t->unsignedBigInteger('routing_snapshot_id')->nullable();
            $t->string('routing_basis', 20)->nullable();   // snapshot_at_send, current_config, none
            $t->json('kds_printer_ids')->nullable();
            $t->string('presence', 10)->default('present'); // present, removed
            $t->boolean('observed_late')->default(false);
            $t->dateTime('first_seen_at');
            $t->dateTime('last_seen_at');
            $t->dateTime('removed_detected_at')->nullable();
            $t->string('row_hash', 40);
            $t->timestamps();
            $t->index('quinos_sales_id');
            $t->index('quinos_sales_id_first_seen');
            // Explicit name: the default (67 characters) exceeds the 64-character MySQL identifier limit.
            $t->index(['quinos_item_id', 'source_created_at'], 'kitchen_sales_lines_item_created_index');
            $t->index(['terminal', 'source_created_at']);
            $t->index('description');
            $t->index('quinos_parent_id');
        });

        $schema->create('kitchen_sales_line_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sales_line_snapshot_id')->index();
            $t->string('field', 30);
            $t->string('old_value')->nullable();
            $t->string('new_value')->nullable();
            $t->dateTime('observed_at');
            $t->timestamps();
        });

        // ── Kitchen records ───────────────────────────────────────────────────────────
        $schema->create('kitchen_source_orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_kitchen_order_id')->unique();
            $t->unsignedBigInteger('quinos_sales_id_at_send');
            $t->unsignedBigInteger('quinos_invoice_id')->nullable();
            $t->unsignedBigInteger('order_no')->nullable();
            $t->string('table_name_at_send')->nullable();
            $t->string('type')->nullable();
            $t->string('customer_name')->nullable();
            $t->integer('pax')->nullable();
            $t->unsignedBigInteger('quinos_employee_id')->nullable();
            $t->string('station_raw')->nullable();
            $t->dateTime('source_created_at')->nullable();
            $t->boolean('source_bumped')->default(false);
            $t->dateTime('source_bumped_at')->nullable();
            $t->string('presence', 10)->default('present');
            $t->boolean('removal_expected')->nullable();
            $t->boolean('observed_late')->default(false);
            $t->dateTime('first_seen_at');
            $t->dateTime('last_seen_at');
            $t->dateTime('last_rechecked_at')->nullable();
            $t->dateTime('removed_detected_at')->nullable();
            $t->string('row_hash', 40);
            $t->timestamps();
            $t->index('quinos_sales_id_at_send');
            $t->index('order_no');
            $t->index('source_created_at');
            $t->index(['presence', 'source_bumped']);
        });

        $schema->create('kitchen_source_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_kitchen_order_line_id')->unique();
            $t->unsignedBigInteger('quinos_kitchen_order_id')->nullable()->index();
            $t->unsignedBigInteger('source_order_id')->nullable()->index();
            $t->unsignedBigInteger('quinos_parent_line_id')->nullable();
            $t->string('description')->nullable();
            $t->string('modifiers_raw')->nullable();
            $t->double('quantity_sent')->nullable();
            $t->string('station_raw')->nullable();
            $t->string('printer_name_raw')->nullable();
            $t->string('sent_by')->nullable();
            $t->boolean('combo_title')->nullable();
            $t->integer('idx')->nullable();
            $t->dateTime('source_created_at')->nullable();
            $t->dateTime('source_display_at')->nullable();
            $t->dateTime('source_completed_at')->nullable();
            $t->unsignedBigInteger('quinos_completed_by_employee_id')->nullable();
            $t->string('routing_status', 20)->nullable();   // exact, ambiguous, unknown, config_mismatch, empty
            $t->string('routing_basis', 20)->nullable();    // snapshot_at_send, current_config
            $t->json('routing_printer_ids')->nullable();
            $t->json('routing_candidates')->nullable();
            $t->string('match_status', 20)->nullable();     // linked, ambiguous, unlinked
            $t->json('match_candidates')->nullable();
            $t->string('presence', 10)->default('present');
            $t->boolean('removal_expected')->nullable();
            $t->boolean('observed_late')->default(false);
            $t->dateTime('first_seen_at');
            $t->dateTime('last_seen_at');
            $t->dateTime('last_rechecked_at')->nullable();
            $t->dateTime('removed_detected_at')->nullable();
            $t->string('row_hash', 40);
            $t->timestamps();
            $t->index('description');
            $t->index(['presence', 'source_completed_at']);
        });

        // ── Activity log events of interest ───────────────────────────────────────────
        $schema->create('kitchen_activity_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_activity_log_id')->unique();
            $t->string('event_type', 30);
            $t->unsignedBigInteger('quinos_sales_id')->nullable();
            $t->unsignedBigInteger('target_sales_id')->nullable();
            $t->string('from_table')->nullable();
            $t->string('to_table')->nullable();
            $t->double('quantity')->nullable();
            $t->string('item_description')->nullable();
            $t->string('description_raw')->nullable();
            $t->string('terminal', 120)->nullable();
            $t->unsignedBigInteger('quinos_employee_id')->nullable();
            $t->integer('activity_type')->nullable();
            $t->dateTime('source_at')->nullable();
            $t->dateTime('observed_at');
            $t->boolean('observed_late')->default(false);
            $t->timestamps();
            $t->index(['quinos_sales_id', 'source_at']);
            $t->index(['event_type', 'source_at']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        foreach (['kitchen_activity_events', 'kitchen_source_lines', 'kitchen_source_orders', 'kitchen_sales_line_history',
            'kitchen_sales_line_snapshots', 'kitchen_bill_relations', 'kitchen_bill_history', 'kitchen_bill_snapshots',
            'kitchen_terminal_snapshots', 'kitchen_item_routing_snapshots', 'kitchen_printer_snapshots'] as $table) {
            $schema->dropIfExists($table);
        }
    }
};
