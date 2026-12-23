<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6C.1A: the indexes that analytics activity counts need (phase6c1a-implementation.md,
 * section 6). Application database only; Quinos is never indexed. NOT applied to the local application database: it is
 * applied by hand, with --path, after review.
 *
 * Of the seven candidates evaluated on the synthetic benchmark, only these four had a measurable benefit:
 * A1-A4 (acknowledgements, preparation starts, first and full readiness by station) were full scans of kitchen_work_items.
 * They took about 340 ms each for a 30-day window and about 17 ms with the index (SQLite, 325,871 work items).
 * The exception and recovery candidates were left out, because those tables are small and the queries took under 1 ms
 * already. Names are explicit and at most 40 characters (MariaDB/MySQL limit 64).
 */
return new class extends Migration
{
    private const INDEXES = [
        'acknowledged_at' => 'kitchen_work_items_acknowledged_at_index',
        'prep_started_at' => 'kitchen_work_items_prep_started_at_index',
        'first_ready_at' => 'kitchen_work_items_first_ready_at_index',
        'ready_at' => 'kitchen_work_items_ready_at_index',
    ];

    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            foreach (self::INDEXES as $column => $name) {
                $t->index($column, $name);
            }
        });
    }

    public function down(): void
    {
        // Indexes only: dropping them loses no data, so the rollback is not guarded by content.
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        $schema->table('kitchen_work_items', function (Blueprint $t) {
            foreach (self::INDEXES as $name) {
                $t->dropIndex($name);
            }
        });
    }
};
