<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6C.2C: portal routing rules (phase6c2b-station-routing-design.md, section 2;
 * phase6c2c-implementation.md, Part 3). Application database only; nothing is written to Quinos. Additive:
 * no existing row or column changes.
 *
 * kitchen_routing_rules: optional rules on top of the station printer mapping, per kitchen line at the time it was
 * sent. Scope item (a Quinos item id) wins over scope category (a Quinos category id); either may be restricted to one
 * Quinos printer. Action: station (route to a portal station), exclude (no station work), follow_parent (a modifier
 * line joins its parent line's stations) or instruction (shown with its parent, never counted as an item). Rules are
 * drafts until applied; applying sets valid_from, ending sets valid_to, so history is never rewritten. Names are copies
 * for reference (Quinos ids are the keys); nothing is hard-coded.
 *
 * kitchen_routing_rule_events: append-only history (drafted, discarded, end drafted, applied, ended) with the reason.
 *
 * kitchen_work_items.routing_rule_id: the rule that placed the work item, when one did (null: printer mapping).
 *
 * down() refuses while any rule was ever applied or any work item records a rule (it would erase routing history).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! DB::connection($name)->pretending() && ! $schema->hasTable('kitchen_work_items')) {
            throw new RuntimeException('Kitchen migration refused: the monitor tables (2026_12_25_000002) must run first. Nothing was changed.');
        }

        $schema->create('kitchen_routing_rules', function (Blueprint $t) {
            $t->id();
            $t->string('scope', 10);                                       // item | category
            $t->unsignedBigInteger('quinos_item_id')->nullable();
            $t->unsignedBigInteger('quinos_category_id')->nullable();
            $t->unsignedBigInteger('quinos_printer_id')->nullable();       // null: any printer of the line
            $t->string('subject_name')->nullable();                        // item or category name when drafted (reference only)
            $t->string('printer_name')->nullable();                        // exact, trailing spaces kept (reference only)
            $t->string('action', 16);                                      // station | exclude | follow_parent | instruction
            $t->unsignedBigInteger('station_id')->nullable();              // action station
            $t->string('state', 10)->default('draft');                     // draft | applied | ended | discarded
            $t->boolean('end_pending')->default(false);                    // applied, marked to end when the draft is applied
            $t->dateTime('valid_from')->nullable();
            $t->dateTime('valid_to')->nullable();
            $t->string('reason', 500);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('applied_by')->nullable();
            $t->unsignedBigInteger('ended_by')->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->timestamps();
            $t->index(['scope', 'quinos_item_id', 'state'], 'kitchen_routing_rules_item_index');
            $t->index(['scope', 'quinos_category_id', 'state'], 'kitchen_routing_rules_category_index');
        });

        $schema->create('kitchen_routing_rule_events', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('routing_rule_id')->nullable()->index();  // null: an event of the whole draft (applied)
            $t->string('event', 30);
            $t->string('summary', 500);
            $t->json('details')->nullable();
            $t->unsignedBigInteger('actor_id');
            $t->dateTime('created_at');
        });

        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->unsignedBigInteger('routing_rule_id')->nullable();
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if ($schema->hasTable('kitchen_routing_rules') && DB::connection($name)->table('kitchen_routing_rules')->whereNotNull('valid_from')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: routing rules were applied, and kitchen lines were placed by them. '
                . 'Dropping them would erase which rule was in force when. Nothing was changed.');
        }
        if ($schema->hasColumn('kitchen_work_items', 'routing_rule_id') && DB::connection($name)->table('kitchen_work_items')->whereNotNull('routing_rule_id')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: work items record the routing rule that placed them. Nothing was changed.');
        }
        if ($schema->hasColumn('kitchen_work_items', 'routing_rule_id')) {
            $schema->table('kitchen_work_items', function (Blueprint $t) {
                $t->dropColumn('routing_rule_id');
            });
        }
        $schema->dropIfExists('kitchen_routing_rule_events');
        $schema->dropIfExists('kitchen_routing_rules');
    }
};
