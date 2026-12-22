<?php

use App\Services\Kitchen\Support\KitchenMigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Operations, Phase 1A: application-database indexes for the Order Investigation
 * search keys (exception-management.md, 3.1; database-design.md, 2.7). Quinos is never indexed.
 */
return new class extends Migration
{
    private const INDEXES = [
        'kitchen_sales_line_snapshots' => [['source_created_at'], ['quinos_employee_id', 'source_created_at']],
        'kitchen_source_lines' => [['source_created_at'], ['sent_by', 'source_created_at']],
        'kitchen_source_orders' => [['table_name_at_send'], ['quinos_invoice_id']],
        'kitchen_activity_events' => [['target_sales_id'], ['source_at']],
        'kitchen_bill_snapshots' => [['opening_terminal', 'source_opened_at']],
        'kitchen_coverage_periods' => [['stream', 'covered_to']],
    ];

    /** Explicit names where Laravel's default would exceed the 64-character MySQL identifier limit. */
    private const NAMES = [
        'kitchen_sales_line_snapshots:quinos_employee_id,source_created_at' => 'kitchen_sales_lines_employee_created_index',
    ];

    private static function name(string $table, array $columns): ?string
    {
        return self::NAMES[$table . ':' . implode(',', $columns)] ?? null;
    }

    public function up(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        foreach (self::INDEXES as $table => $indexes) {
            $schema->table($table, function (Blueprint $t) use ($table, $indexes) {
                foreach ($indexes as $columns) {
                    $t->index($columns, self::name($table, $columns));
                }
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection(KitchenMigrationGuard::assertSafe());
        foreach (self::INDEXES as $table => $indexes) {
            $schema->table($table, function (Blueprint $t) use ($table, $indexes) {
                foreach ($indexes as $columns) {
                    $t->dropIndex(self::name($table, $columns) ?? $columns);
                }
            });
        }
    }
};
