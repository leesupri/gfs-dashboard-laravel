<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Engineering Cost Alerts: where each stored cost came from (MenuCostEvaluator::COST_SOURCES:
 * recipe, recipe_incomplete, inventory_average, purchase_price, last_purchase, unknown; only
 * "recipe" is a verified cost). Application database (db_gfs_dashboard) only; additive and nullable,
 * so existing rows stay valid (null = recorded before the column existed). Nothing is written to Quinos.
 */
return new class extends Migration
{
    private const CONNECTION = 'mysql';

    private const TABLES = [
        'menu_cost_alert_items' => 'price_source',
        'menu_cost_snapshots'   => 'price_source',
    ];

    public function up(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);

        foreach (self::TABLES as $table => $after) {
            if ($schema->hasColumn($table, 'cost_source')) {
                continue;
            }
            $schema->table($table, function (Blueprint $t) use ($after) {
                $t->string('cost_source', 30)->nullable()->after($after);
            });
        }
    }

    public function down(): void
    {
        $this->guardAppDatabase();
        $schema = Schema::connection(self::CONNECTION);

        foreach (array_keys(self::TABLES) as $table) {
            if ($schema->hasTable($table) && $schema->hasColumn($table, 'cost_source')) {
                $schema->table($table, fn (Blueprint $t) => $t->dropColumn('cost_source'));
            }
        }
    }

    /** Same refusal rules as 2026_12_09_000001: never anything that could be Quinos. */
    private function guardAppDatabase(): void
    {
        $app    = (array) config('database.connections.' . self::CONNECTION, []);
        $quinos = (array) config('database.connections.reports_mysql', []);
        $appDb  = strtolower(trim((string) ($app['database'] ?? '')));
        $qDb    = strtolower(trim((string) ($quinos['database'] ?? '')));

        $refuse = match (true) {
            DB::getDefaultConnection() === 'reports_mysql' => 'the migration was started on the Quinos connection (reports_mysql)',
            $appDb === 'db_gundaling'                       => 'the app connection points at db_gundaling',
            $appDb !== '' && $appDb !== ':memory:' && $appDb === $qDb => 'the app connection uses the same database as reports_mysql',
            default                                         => null,
        };
        if ($refuse !== null) {
            throw new RuntimeException("Menu cost alert migration refused: {$refuse}. Nothing was changed.");
        }
    }
};
