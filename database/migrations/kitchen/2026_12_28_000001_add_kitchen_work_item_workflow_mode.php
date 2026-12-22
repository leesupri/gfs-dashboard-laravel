<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 5A refinement: the workflow mode of each station work item
 * (phase5a-integration-acceptance.md, section 5). Application database only.
 *
 * kitchen_work_items gains:
 *  - workflow_mode        preparation (Acknowledged → Preparing → Ready) or acknowledgement (acknowledgement
 *                         is the station's last step); null = not recorded;
 *  - workflow_mode_basis  configured_at_creation (the station's setting when the item was created),
 *                         progress_recorded (backfilled below: recorded preparation proves it), or null.
 *
 * Existing rows: a mode is backfilled ONLY where recorded preparation proves it (a preparation start,
 * started or ready portions, or status preparing/ready): those items were worked in preparation mode.
 * Every other existing row keeps null ("not recorded"): its mode is not inferred. Such items follow the
 * station's current setting and are labelled as such. No status, quantity, timing or event is changed.
 *
 * down() refuses while any mode recorded at creation exists (new work would lose its workflow).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        // --pretend runs no query (hasColumn would read false), so the precondition is checked on real runs only.
        if (! DB::connection($name)->pretending() && ! $schema->hasColumn('kitchen_work_items', 'qty_started')) {
            throw new RuntimeException('Kitchen migration refused: the Phase 4 preparation workflow (2026_12_26_000002) must run first. Nothing was changed.');
        }
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->string('workflow_mode', 16)->nullable()->after('status');
            $t->string('workflow_mode_basis', 24)->nullable()->after('workflow_mode');
        });
        DB::connection($name)->table('kitchen_work_items')->where('station_key', '>', 0)
            ->where(fn ($q) => $q->whereIn('status', ['preparing', 'ready'])->orWhereNotNull('prep_started_at')->orWhere('qty_started', '>', 0)->orWhere('qty_ready', '>', 0))
            ->update(['workflow_mode' => 'preparation', 'workflow_mode_basis' => 'progress_recorded']);
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasColumn('kitchen_work_items', 'workflow_mode')) {
            return;
        }
        if (DB::connection($name)->table('kitchen_work_items')->where('workflow_mode_basis', 'configured_at_creation')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: work items record the workflow mode they were created with. '
                . 'Dropping it would make open work follow the current station setting. Nothing was changed.');
        }
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->dropColumn(['workflow_mode', 'workflow_mode_basis']);
        });
    }
};
