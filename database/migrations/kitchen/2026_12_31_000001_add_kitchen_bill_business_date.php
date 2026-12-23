<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 6C.1A: the Quinos business date of each bill (phase6c1a-implementation.md, section 3).
 * Application database only; Quinos is never changed.
 *
 * kitchen_bill_snapshots gains:
 *  - source_business_date   DATE(tbl_sales.date), the business date the portal's sales reports already use (the
 *                           dashboard's daily trend, Summary Sales, Daily Hour). NULL = not recorded: never inferred
 *                           from the send, opening or closing time;
 *  - business_date_seen_at  when the collector first recorded it (so a report "as of" an earlier moment does not use a
 *                           date the portal did not know yet).
 * A later change of the value is recorded in kitchen_bill_history (field source_business_date), like table changes.
 *
 * Existing rows are NOT backfilled: their dates stay NULL until the collector reads the bill again (open bills on every
 * cycle). Closed historical bills keep NULL unless a separately approved backfill is run.
 *
 * down() refuses while any business date is recorded (reports by business date would lose their basis).
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! DB::connection($name)->pretending() && ! $schema->hasTable('kitchen_bill_snapshots')) {
            throw new RuntimeException('Kitchen migration refused: the kitchen snapshot tables (2026_12_22_000002) must exist first. Nothing was changed.');
        }
        $schema->table('kitchen_bill_snapshots', function (Blueprint $t) {
            $t->date('source_business_date')->nullable()->after('source_opened_at');
            $t->dateTime('business_date_seen_at')->nullable()->after('source_business_date');
            $t->index('source_business_date', 'kitchen_bill_snapshots_business_date_index');
        });
    }

    public function down(): void
    {
        $name = KitchenMigrationGuard::assertSafe();
        $schema = Schema::connection($name);
        if (! $schema->hasColumn('kitchen_bill_snapshots', 'source_business_date')) {
            return;
        }
        if (DB::connection($name)->table('kitchen_bill_snapshots')->whereNotNull('source_business_date')->exists()) {
            throw new RuntimeException('Kitchen migration rollback refused: bills record their Quinos business date. Nothing was changed.');
        }
        $schema->table('kitchen_bill_snapshots', function (Blueprint $t) {
            $t->dropIndex('kitchen_bill_snapshots_business_date_index');
            $t->dropColumn(['source_business_date', 'business_date_seen_at']);
        });
    }
};
