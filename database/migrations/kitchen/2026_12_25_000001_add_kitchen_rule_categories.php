<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 3 (refinement of Phase 2): category-level no-preparation rules with
 * individual item overrides (order-integrity.md, 2.2; phase3-implementation.md, 1).
 *
 * kitchen_no_preparation_rules gains `effect`: `exclude` (every existing rule) or `include`, an
 * item override that keeps one item expected although its category is excluded. A category rule
 * is a row with match_type `category_id`. Application database only.
 *
 * down() refuses while a category rule or an item override exists: they are supervisor decisions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(KitchenMigrationGuard::assertSafe())->table('kitchen_no_preparation_rules', function (Blueprint $t) {
            $t->string('effect', 10)->default('exclude')->after('match_value');   // exclude, include (item override)
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasColumn('kitchen_no_preparation_rules', 'effect')) {
            return;
        }
        if (DB::connection($name)->table('kitchen_no_preparation_rules')
            ->where(fn ($q) => $q->where('match_type', 'category_id')->orWhere('effect', 'include'))->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: category rules or item overrides exist. '
                . 'They are supervisor decisions; deactivate and delete them on purpose first. Collected evidence is not affected.');
        }
        $schema->table('kitchen_no_preparation_rules', function (Blueprint $t) {
            $t->dropColumn('effect');
        });
    }
};
