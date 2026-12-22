<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 1: links between kitchen lines and sales lines, and
 * duplicate-item match groups. See docs/kitchen-operations/exception-management.md, 3.3.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());

        $schema->create('kitchen_match_groups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_sales_id');
            $t->string('group_key');
            $t->unsignedInteger('sales_line_count');
            $t->unsignedInteger('kitchen_line_count');
            $t->double('sales_quantity_total');
            $t->double('kitchen_quantity_total');
            $t->string('outcome', 20);                 // matched, short, surplus, quantity_differs
            $t->string('state', 20)->default('auto');  // auto, confirmed, split_by_supervisor
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->timestamps();
            $t->unique(['quinos_sales_id', 'group_key']);
        });

        $schema->create('kitchen_line_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('source_line_id')->index();
            $t->unsignedBigInteger('sales_line_snapshot_id')->index();
            $t->string('link_kind', 10);               // item, remark, void, modifier
            $t->unsignedTinyInteger('pass');           // 1-3 (0: modifier coverage)
            $t->string('confidence', 10);              // high, medium, low
            $t->unsignedBigInteger('match_group_id')->nullable()->index();
            $t->boolean('interchangeable')->default(false);
            $t->boolean('quantity_matches')->default(true);
            $t->json('criteria')->nullable();
            $t->unsignedInteger('rule_version');
            $t->integer('time_delta_seconds')->nullable();
            $t->string('state', 10)->default('auto');  // auto, confirmed, rejected
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->dateTime('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['source_line_id', 'link_kind', 'state']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        $schema->dropIfExists('kitchen_line_links');
        $schema->dropIfExists('kitchen_match_groups');
    }
};
