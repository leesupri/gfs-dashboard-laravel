<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 2: suggested investigation steps on each exception finding
 * (a JSON list of short instructions). Nullable, so existing findings are untouched; rolling
 * back removes only this column, never a finding, and is refused once steps are recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(KitchenMigrationGuard::assertSafe())->table('kitchen_exception_findings', function (Blueprint $t) {
            $t->json('suggested_steps')->nullable();
        });
    }

    /**
     * Refused while findings hold recorded steps (findings are append-only), or while station
     * configuration exists: rollback runs this before 2026_12_24_000001, which refuses then, and the
     * pair must never end half rolled back.
     */
    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $db = Illuminate\Support\Facades\DB::connection($name);
        $schema = Schema::connection($name);
        if ($schema->hasColumn('kitchen_exception_findings', 'suggested_steps')
            && $db->table('kitchen_exception_findings')->whereNotNull('suggested_steps')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: findings hold recorded investigation steps (findings are append-only).');
        }
        if ($schema->hasTable('kitchen_stations') && $db->table('kitchen_stations')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: station configuration exists (see 2026_12_24_000001).');
        }
        $schema->table('kitchen_exception_findings', function (Blueprint $t) {
            $t->dropColumn('suggested_steps');
        });
    }
};
