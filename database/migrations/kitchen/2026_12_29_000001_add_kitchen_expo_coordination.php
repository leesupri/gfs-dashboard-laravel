<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6A: Expo coordination policy recorded on each station work item
 * (phase6a-implementation.md, sections 3-4). Application database only. No new workflow: Expo
 * readiness is derived at read time from the station work items; these columns only keep the
 * coordination settings that were in force when the work was created, so a later settings change
 * never rewrites the history of work already on the pass.
 *
 * kitchen_work_items gains:
 *  - coord_role          requirement (a preparation station: its progress is needed for the order)
 *                        or observer (an expo or pass station: it sees the line, it does not prepare it);
 *  - release_mode        together (released with the rest of the send) or independent (released on its
 *                        own, for example beverages);
 *  - ack_completes       acknowledgement-only stations: 1 = acknowledgement completes the station's
 *                        responsibility (never described as food readiness), 0 = check at the pass;
 *  - coordination_basis  configured_at_creation, or null (not recorded).
 *
 * Existing rows are NOT backfilled: nothing proves which policy applied to them. They follow the
 * current settings and the Expo screen says "policy not recorded". No status, quantity, timing or
 * event is changed.
 *
 * down() refuses while any policy recorded at creation exists (open work would lose its policy).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        // --pretend runs no query (hasColumn would read false), so the precondition is checked on real runs only.
        if (! DB::connection($name)->pretending() && ! $schema->hasColumn('kitchen_work_items', 'workflow_mode')) {
            throw new RuntimeException('Kitchen migration refused: the Phase 5A workflow mode (2026_12_28_000001) must run first. Nothing was changed.');
        }
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->string('coord_role', 12)->nullable()->after('workflow_mode_basis');
            $t->string('release_mode', 12)->nullable()->after('coord_role');
            $t->boolean('ack_completes')->nullable()->after('release_mode');
            $t->string('coordination_basis', 24)->nullable()->after('ack_completes');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasColumn('kitchen_work_items', 'coord_role')) {
            return;
        }
        if (DB::connection($name)->table('kitchen_work_items')->where('coordination_basis', 'configured_at_creation')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: work items record the Expo coordination policy they were created with. '
                . 'Dropping it would make open work follow the current settings. Nothing was changed.');
        }
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            $t->dropColumn(['coord_role', 'release_mode', 'ack_completes', 'coordination_basis']);
        });
    }
};
