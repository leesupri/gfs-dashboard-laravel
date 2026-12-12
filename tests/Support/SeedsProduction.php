<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A small SQLite stand-in for the Quinos production tables, with figures that can be checked by hand.
 * Quantities are in each item's RECIPE unit; ingredient unitCost is per INVENTORY unit, output unitCost per
 * RECIPE unit (as Quinos 7 stores them).
 *
 *  Doc 100  2026-10-30 09:15  Kitchen  "Chef A"
 *    1001 output  Tomato Sauce   2000 gr  @ 15 / gr           = 30 000 (recorded)
 *    1002   ing   Tomato        -2000 gr  @ 12 000 / kg       = 24 000 (2 kg; averageCost 99 999 must never be used)
 *    1003   ing   Oil            -200 ml  @ 30 000 / ltr      =  6 000            → reconciles with 30 000
 *    1004 output  Lone product      5 pcs @ 1 000             =  5 000, no ingredient lines
 *  Doc 101  2026-10-31 08:00  Bakery   "Baker B"
 *    1011 output  Syrup          1000 ml  @ 10 / ml           = 10 000
 *    1012   ing   Sugar          -500 gr  @ 16 000 / kg       =  8 000
 *    1013   ing   Salt            -10 gr  conversion 0        → cannot be costed (null, not 0)
 *    1014   ing   Sugar          +100 gr  (added back)        = −1 600
 *  Doc 102  2026-09-15 10:00  Kitchen  "Chef A"  (outside the default ranges)
 *    1021 output  Tomato Sauce   1000 gr  @ 14                = 14 000
 *    1022   ing   Tomato        -1000 gr  @ 11 000            = 11 000
 *    1023   ing   Oil            -100 ml  @ 30 000            =  3 000
 *  Line 9999 belongs to no production document (Quinos has such orphans) and must never appear.
 *  tbl_daily_procedures is empty: the test "today" (2026-10-31) is not closed yet.
 */
trait SeedsProduction
{
    protected function seedProduction(): void
    {
        $s = Schema::connection('reports_mysql');
        $s->create('tbl_warehouses', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_departments', function ($t) { $t->integer('id'); $t->string('code')->nullable(); $t->string('name'); });
        $s->create('tbl_categories', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('department_id')->nullable(); });
        $s->create('tbl_items', function ($t) {
            $t->integer('id');
            $t->string('code');
            $t->string('name');
            $t->integer('category_id')->nullable();
            $t->string('uom')->nullable();
            $t->string('recipeUom')->nullable();
            $t->double('inventoryToRecipeConversion')->nullable();
            $t->double('averageCost')->default(0);
            $t->binary('image')->nullable();
        });
        $s->create('tbl_productions', function ($t) {
            $t->integer('id');
            $t->dateTime('date');
            $t->string('notes')->nullable();
            $t->double('total')->default(0);
            $t->integer('createdBy_id')->nullable();
            $t->integer('warehouse_id')->nullable();
            $t->string('savedBy')->nullable();
        });
        // Day close: no row for 2026-10-31, so today is still open (RestrictTodayReport).
        $s->create('tbl_daily_procedures', function ($t) { $t->date('date'); $t->integer('closedBy_id')->nullable(); });
        $s->create('tbl_production_lines', function ($t) {
            $t->integer('id');
            $t->string('description')->nullable();
            $t->double('quantity');
            $t->double('unitCost');
            $t->integer('parent_id')->nullable();
            $t->integer('item_id')->nullable();
            $t->integer('production_id')->nullable();
            $t->integer('idx')->default(0);
        });

        $db = DB::connection('reports_mysql');
        $db->table('tbl_warehouses')->insert([['id' => 1, 'name' => 'Kitchen'], ['id' => 2, 'name' => 'Bakery']]);
        $db->table('tbl_departments')->insert([['id' => 1, 'code' => 'FD', 'name' => 'Food'], ['id' => 2, 'code' => 'BV', 'name' => 'Beverage']]);
        $db->table('tbl_categories')->insert([
            ['id' => 10, 'name' => 'Sauces', 'department_id' => 1],
            ['id' => 11, 'name' => 'Dry goods', 'department_id' => 1],
            ['id' => 20, 'name' => 'Syrups', 'department_id' => 2],
        ]);
        $item = fn ($id, $code, $name, $cat, $uom, $ruom, $c, $avg = 0) => [
            'id' => $id, 'code' => $code, 'name' => $name, 'category_id' => $cat, 'uom' => $uom, 'recipeUom' => $ruom,
            'inventoryToRecipeConversion' => $c, 'averageCost' => $avg, 'image' => null,
        ];
        $db->table('tbl_items')->insert([
            $item(1, 'P-SAUCE', 'Tomato Sauce', 10, 'kg', 'gr', 1000),
            $item(2, 'R-TOM', 'Tomato', 11, 'kg', 'gr', 1000, 99999),
            $item(3, 'R-OIL', 'Oil', 11, 'ltr', 'ml', 1000),
            $item(4, 'R-SALT', 'Salt', 11, 'pack', 'gr', 0),
            $item(5, 'P-SYRUP', 'Syrup', 20, 'btl', 'ml', 500),
            $item(6, 'R-SUGAR', 'Sugar', 11, 'kg', 'gr', 1000),
            $item(7, 'P-LONE', 'Lone product', 10, 'pcs', 'pcs', 1),
            $item(8, '00123', 'Leading zero code', 11, 'kg', 'gr', 1000),
        ]);
        $db->table('tbl_productions')->insert([
            ['id' => 100, 'date' => '2026-10-30 09:15:00', 'notes' => 'Morning batch', 'warehouse_id' => 1, 'savedBy' => 'Chef A'],
            ['id' => 101, 'date' => '2026-10-31 08:00:00', 'notes' => null, 'warehouse_id' => 2, 'savedBy' => 'Baker B'],
            ['id' => 102, 'date' => '2026-09-15 10:00:00', 'notes' => null, 'warehouse_id' => 1, 'savedBy' => 'Chef A'],
        ]);
        $line = fn ($id, $doc, $parent, $itemId, $qty, $cost, $idx = 0) => [
            'id' => $id, 'production_id' => $doc, 'parent_id' => $parent, 'item_id' => $itemId,
            'quantity' => $qty, 'unitCost' => $cost, 'idx' => $idx, 'description' => '',
        ];
        $db->table('tbl_production_lines')->insert([
            $line(1001, 100, null, 1, 2000, 15, 0),
            $line(1002, 100, 1001, 2, -2000, 12000, 1),
            $line(1003, 100, 1001, 3, -200, 30000, 2),
            $line(1004, 100, null, 7, 5, 1000, 3),
            $line(1011, 101, null, 5, 1000, 10, 0),
            $line(1012, 101, 1011, 6, -500, 16000, 1),
            $line(1013, 101, 1011, 4, -10, 5000, 2),
            $line(1014, 101, 1011, 6, 100, 16000, 3),
            $line(1021, 102, null, 1, 1000, 14, 0),
            $line(1022, 102, 1021, 2, -1000, 11000, 1),
            $line(1023, 102, 1021, 3, -100, 30000, 2),
            $line(9999, 999, null, 2, -5, 12000, 0),
        ]);
    }

    /** A document with one product and $ingredients ingredient lines (pagination and export limits). */
    protected function seedLargeDocument(int $doc, string $date, int $ingredients, int $firstLineId = 100000): void
    {
        $db = DB::connection('reports_mysql');
        $db->table('tbl_productions')->insert(['id' => $doc, 'date' => $date, 'warehouse_id' => 1, 'savedBy' => 'Bulk']);
        $db->table('tbl_production_lines')->insert(['id' => $firstLineId, 'production_id' => $doc, 'parent_id' => null,
            'item_id' => 1, 'quantity' => $ingredients * 10, 'unitCost' => 12, 'idx' => 0, 'description' => '']);
        $rows = [];
        for ($n = 1; $n <= $ingredients; $n++) {
            $rows[] = ['id' => $firstLineId + $n, 'production_id' => $doc, 'parent_id' => $firstLineId, 'item_id' => 2,
                'quantity' => -10, 'unitCost' => 12000, 'idx' => $n, 'description' => ''];
            if (count($rows) === 100) {
                $db->table('tbl_production_lines')->insert($rows);
                $rows = [];
            }
        }
        if ($rows) {
            $db->table('tbl_production_lines')->insert($rows);
        }
    }
}
