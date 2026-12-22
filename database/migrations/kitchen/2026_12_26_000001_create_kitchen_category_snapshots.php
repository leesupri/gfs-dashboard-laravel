<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 4 (refinement of Phase 3): Quinos category names, so no-preparation rules
 * read "category 5 · Minuman" instead of an id alone (phase4-implementation.md, 1.1).
 *
 * kitchen_category_snapshots is configuration history like the printer and item snapshots: the
 * collector reads tbl_categories (id, code, name; SELECT only) on its slow cycle and writes a new row
 * only when a category changes; the previous row gets observed_to. Nothing is ever deleted.
 *
 * down() refuses while snapshots exist: they are collected evidence and are never discarded by a rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(KitchenMigrationGuard::assertSafe())->create('kitchen_category_snapshots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('quinos_category_id');
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->string('config_hash', 40);
            $t->dateTime('observed_from');
            $t->dateTime('observed_to')->nullable();
            $t->timestamps();
            $t->index(['quinos_category_id', 'observed_to'], 'kitchen_category_snapshots_category_index');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if ($schema->hasTable('kitchen_category_snapshots') && DB::connection($name)->table('kitchen_category_snapshots')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: kitchen_category_snapshots holds collected configuration history. '
                . 'Collected evidence is never discarded by a rollback.');
        }
        $schema->dropIfExists('kitchen_category_snapshots');
    }
};
