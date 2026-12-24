<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6C.2F: routing responsibility (phase6c2f-implementation.md, Part H). Application database
 * only; nothing is written to Quinos. Additive: two nullable columns, no existing row or column changes, no index
 * rebuilt on a large table (kitchen_routing_rules holds a few dozen rows).
 *
 * kitchen_routing_rules.responsibility: what a station rule gives its station: preparation (null: preparation, the
 *   meaning of every rule written before this migration) or information (visible at the station, never blocks Expo,
 *   no overdue alert, no preparation progress).
 * kitchen_routing_rules.order_type: the rule applies only to kitchen lines whose Quinos kitchen order carries this order
 *   type (tbl_kitchen_orders.type, compared trimmed and case-insensitive). Null: any order type. A line whose order type
 *   is not recorded is never matched by an order-type rule.
 *
 * Not needed: kitchen_station_printers already allows one printer at many stations and many printers at one station
 * (no unique key); the new printer role "information" fits its varchar role column. kitchen_work_items records an
 * information-only responsibility with its existing columns (workflow_mode observation, coord_role observer, both
 * bases "information_only"), so the largest table is not altered.
 *
 * down() refuses once a rule using either column was applied (it would erase which responsibility was in force when).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! DB::connection($name)->pretending() && ! $schema->hasTable('kitchen_routing_rules')) {
            throw new RuntimeException('Kitchen migration refused: the routing-rule tables (2027_01_01_000001) must run first. Nothing was changed.');
        }

        $schema->table('kitchen_routing_rules', function (Blueprint $t) {
            $t->string('responsibility', 12)->nullable();   // null | preparation | information
            $t->string('order_type', 40)->nullable();       // null: any order type
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasColumn('kitchen_routing_rules', 'responsibility')) {
            return;
        }
        $used = DB::connection($name)->table('kitchen_routing_rules')->whereNotNull('valid_from')
            ->where(fn ($q) => $q->whereNotNull('order_type')->orWhere('responsibility', 'information'))->exists();
        if ($used) {
            throw new RuntimeException('Kitchen migration rollback refused: routing rules with a responsibility or order type were applied. '
                . 'Dropping the columns would erase what was in force when. Nothing was changed.');
        }
        $schema->table('kitchen_routing_rules', function (Blueprint $t) {
            $t->dropColumn(['responsibility', 'order_type']);
        });
    }
};
