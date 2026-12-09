<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A small SQLite stand-in for the Quinos tables Item Engineering reads (shared by the Item
 * Engineering and Menu Cost Alert tests). See ItemEngineeringTest for the figures it produces.
 */
trait SeedsMenuEngineering
{
    protected function seedQuinos(): void
    {
        $s = Schema::connection('reports_mysql');
        $s->create('tbl_departments', function ($t) { $t->integer('id'); $t->string('code')->nullable(); $t->string('name'); });
        $s->create('tbl_categories', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('department_id')->nullable(); });
        $s->create('tbl_items', function ($t) {
            $t->integer('id');
            $t->string('code');
            $t->string('name');
            $t->integer('category_id')->nullable();
            foreach (['active', 'sales', 'purchased', 'stocked', 'inclusive'] as $b) {
                $t->boolean($b)->default(0);
            }
            $t->decimal('production', 12, 4)->default(1);
            $t->string('uom')->nullable();
            $t->string('recipeUom')->nullable();
            $t->decimal('inventoryToRecipeConversion', 12, 4)->default(0);
            $t->decimal('purchasePrice', 14, 2)->default(0);
            $t->string('purchaseUom')->nullable();
            $t->decimal('purchaseToInventoryConversion', 12, 4)->default(0);
            $t->decimal('averageCost', 14, 4)->default(0);
            foreach (range(1, 6) as $n) {
                $t->decimal('price' . $n, 14, 2)->default(0);
            }
            $t->decimal('warningLevel', 12, 2)->default(0);
            $t->decimal('parLevel', 12, 2)->default(0);
            $t->integer('partner_id')->nullable();
            $t->integer('page_id')->nullable();
            $t->integer('position')->nullable();
            foreach (range(1, 4) as $n) {
                $t->integer('modifier' . $n . '_id')->nullable();
            }
            $t->binary('image')->nullable();
        });
        $s->create('tbl_pages', function ($t) { $t->integer('id'); $t->string('name'); $t->boolean('forcedModifier')->default(0); $t->boolean('active')->default(1); });
        $s->create('tbl_recipes', function ($t) { $t->increments('id'); $t->integer('recipe_item_id'); $t->integer('item_id'); $t->decimal('quantity', 12, 4); $t->integer('idx')->default(0); });
        $s->create('tbl_partners', function ($t) { $t->integer('id'); $t->string('name'); $t->boolean('supplier')->default(0); });
        $s->create('tbl_invoices', function ($t) { $t->integer('id'); });
        $s->create('tbl_sales', function ($t) { $t->integer('id'); $t->integer('invoice_id'); $t->dateTime('date'); $t->integer('dateIndex'); $t->boolean('voidCheck')->default(0); });
        $s->create('tbl_sales_lines', function ($t) {
            $t->increments('id'); $t->integer('sales_id'); $t->integer('item_id');
            $t->decimal('quantity', 12, 4); $t->decimal('voidQuantity', 12, 4)->default(0);
            $t->decimal('unitPrice', 14, 2); $t->decimal('unitCost', 14, 4)->default(0); $t->decimal('discountAmount', 14, 2)->default(0);
            $t->integer('parent_id')->nullable();
        });
        $s->create('tbl_purchase_invoices', function ($t) { $t->integer('id'); $t->dateTime('date'); $t->integer('partner_id')->nullable(); });
        $s->create('tbl_purchase_invoice_lines', function ($t) {
            $t->increments('id'); $t->integer('purchase_invoice_id'); $t->integer('item_id')->nullable();
            $t->decimal('quantity', 12, 4); $t->decimal('unitPrice', 14, 2); $t->decimal('purchaseConversion', 12, 4)->default(0); $t->string('purchaseUom')->nullable();
        });
        $s->create('tbl_daily_procedures', function ($t) { $t->date('date'); $t->integer('closedBy_id')->nullable(); });

        $db = DB::connection('reports_mysql');
        $db->table('tbl_departments')->insert([['id' => 1, 'code' => 'K', 'name' => 'Kitchen'], ['id' => 2, 'code' => 'S', 'name' => 'Store']]);
        $db->table('tbl_categories')->insert([
            ['id' => 10, 'name' => 'Mains', 'department_id' => 1],
            ['id' => 11, 'name' => 'Drinks', 'department_id' => 1],
            ['id' => 20, 'name' => 'Raw', 'department_id' => 2],
        ]);

        $item = fn (array $a) => $a + ['active' => 1, 'uom' => 'pcs', 'recipeUom' => 'pcs', 'inventoryToRecipeConversion' => 1, 'production' => 1, 'image' => 'BLOB'];
        array_map(fn ($row) => $db->table('tbl_items')->insert($row), array_map($item, [
            ['id' => 101, 'code' => 'R-FLOUR', 'name' => 'Flour', 'category_id' => 20, 'purchased' => 1, 'stocked' => 1, 'uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 1000, 'averageCost' => 12000, 'purchasePrice' => 60000, 'purchaseUom' => 'sack', 'purchaseToInventoryConversion' => 5],
            ['id' => 102, 'code' => 'R-BUTTER', 'name' => 'Butter', 'category_id' => 20, 'purchased' => 1, 'uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 1000, 'purchasePrice' => 100000, 'purchaseUom' => 'block', 'purchaseToInventoryConversion' => 2],
            ['id' => 103, 'code' => 'P-DOUGH', 'name' => 'Dough', 'category_id' => 20, 'uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 1000, 'production' => 2],
            ['id' => 104, 'code' => 'R-SALT', 'name' => 'Salt', 'category_id' => 20, 'uom' => 'kg', 'recipeUom' => 'gr', 'inventoryToRecipeConversion' => 0, 'averageCost' => 5000],
            ['id' => 201, 'code' => 'M-BREAD', 'name' => 'Bread', 'category_id' => 10, 'sales' => 1, 'price1' => 45000, 'price2' => 50000, 'production' => 4, 'modifier1_id' => 50],
            ['id' => 202, 'code' => 'M-PIE', 'name' => 'Pie', 'category_id' => 10, 'sales' => 1, 'price1' => 18000, 'price2' => 20000],
            ['id' => 203, 'code' => 'D-SODA', 'name' => 'Soda', 'category_id' => 11, 'sales' => 1, 'purchased' => 1, 'price1' => 10000, 'averageCost' => 3000, 'purchasePrice' => 24000, 'purchaseUom' => 'crate', 'purchaseToInventoryConversion' => 12],
            ['id' => 204, 'code' => 'M-LOOP', 'name' => 'Loop', 'category_id' => 10, 'sales' => 1, 'active' => 0, 'price1' => 10000, 'price2' => 10000],
            ['id' => 205, 'code' => 'P-LOOP', 'name' => 'Loop base', 'category_id' => 20],
            ['id' => 301, 'code' => 'X-BUTTER', 'name' => 'Butter pat', 'category_id' => 20, 'page_id' => 50, 'position' => 1],
            ['id' => 302, 'code' => 'X-JAM', 'name' => 'Jam', 'category_id' => 20, 'page_id' => 50, 'position' => 2, 'averageCost' => 800],
            ['id' => 303, 'code' => 'X-HONEY', 'name' => 'Honey', 'category_id' => 20, 'page_id' => 50, 'position' => 3, 'averageCost' => 1000, 'active' => 0],
        ]));
        $db->table('tbl_pages')->insert([['id' => 50, 'name' => 'Bread spread', 'forcedModifier' => 1, 'active' => 1]]);
        $db->table('tbl_recipes')->insert([
            ['recipe_item_id' => 103, 'item_id' => 101, 'quantity' => 1000, 'idx' => 0],
            ['recipe_item_id' => 103, 'item_id' => 102, 'quantity' => 200, 'idx' => 1],
            ['recipe_item_id' => 201, 'item_id' => 103, 'quantity' => 500, 'idx' => 0],
            ['recipe_item_id' => 201, 'item_id' => 101, 'quantity' => 100, 'idx' => 1],
            ['recipe_item_id' => 202, 'item_id' => 103, 'quantity' => 1000, 'idx' => 0],
            ['recipe_item_id' => 202, 'item_id' => 104, 'quantity' => 1, 'idx' => 1],
            ['recipe_item_id' => 204, 'item_id' => 205, 'quantity' => 1, 'idx' => 0],
            ['recipe_item_id' => 205, 'item_id' => 204, 'quantity' => 1, 'idx' => 0],
            ['recipe_item_id' => 301, 'item_id' => 102, 'quantity' => 10, 'idx' => 0],
        ]);

        $db->table('tbl_partners')->insert([['id' => 1, 'name' => 'Supplier A', 'supplier' => 1], ['id' => 2, 'name' => 'Supplier B', 'supplier' => 1], ['id' => 3, 'name' => 'Guest', 'supplier' => 0]]);
        $db->table('tbl_purchase_invoices')->insert([
            ['id' => 1, 'date' => '2026-09-01 09:00:00', 'partner_id' => 1],
            ['id' => 2, 'date' => '2026-10-15 09:00:00', 'partner_id' => 2],
        ]);
        $db->table('tbl_purchase_invoice_lines')->insert([
            ['purchase_invoice_id' => 1, 'item_id' => 101, 'quantity' => 2, 'unitPrice' => 60000, 'purchaseConversion' => 5, 'purchaseUom' => 'sack'],
            ['purchase_invoice_id' => 2, 'item_id' => 101, 'quantity' => 1, 'unitPrice' => 66000, 'purchaseConversion' => 5, 'purchaseUom' => 'sack'],
        ]);

        // Sales on 20 Oct: 30 bread, 10 pie (10 000 discount), 5 soda; a voided check of 100 pies is ignored.
        $db->table('tbl_invoices')->insert([['id' => 1], ['id' => 2]]);
        $db->table('tbl_sales')->insert([
            ['id' => 1, 'invoice_id' => 1, 'date' => '2026-10-20 12:00:00', 'dateIndex' => 202610, 'voidCheck' => 0],
            ['id' => 2, 'invoice_id' => 2, 'date' => '2026-10-20 13:00:00', 'dateIndex' => 202610, 'voidCheck' => 1],
        ]);
        $db->table('tbl_sales_lines')->insert([
            ['sales_id' => 1, 'item_id' => 201, 'quantity' => 32, 'voidQuantity' => 2, 'unitPrice' => 50000, 'unitCost' => 1600, 'discountAmount' => 0],
            ['sales_id' => 1, 'item_id' => 202, 'quantity' => 10, 'voidQuantity' => 0, 'unitPrice' => 20000, 'unitCost' => 11000, 'discountAmount' => 10000],
            ['sales_id' => 1, 'item_id' => 203, 'quantity' => 5, 'voidQuantity' => 0, 'unitPrice' => 10000, 'unitCost' => 3000, 'discountAmount' => 0],
            ['sales_id' => 2, 'item_id' => 202, 'quantity' => 100, 'voidQuantity' => 0, 'unitPrice' => 20000, 'unitCost' => 11000, 'discountAmount' => 0],
        ]);
        // Modifiers are lines whose parent_id is the bread line (id 1); a voided check's modifiers are ignored.
        $db->table('tbl_sales_lines')->insert([
            ['sales_id' => 1, 'item_id' => 301, 'quantity' => 20, 'voidQuantity' => 0, 'unitPrice' => 0, 'parent_id' => 1],
            ['sales_id' => 1, 'item_id' => 302, 'quantity' => 10, 'voidQuantity' => 0, 'unitPrice' => 0, 'parent_id' => 1],
            ['sales_id' => 1, 'item_id' => 203, 'quantity' => 1, 'voidQuantity' => 0, 'unitPrice' => 0, 'parent_id' => 1],
            ['sales_id' => 2, 'item_id' => 302, 'quantity' => 99, 'voidQuantity' => 0, 'unitPrice' => 0, 'parent_id' => 1],
        ]);
    }
}
