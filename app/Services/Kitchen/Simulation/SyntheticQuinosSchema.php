<?php

namespace App\Services\Kitchen\Simulation;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use RuntimeException;

/**
 * Synthetic Quinos: the tables and columns the kitchen collector reads, modelled on the local copy
 * (docs/kitchen-operations/quinos-integration.md). Used by the PHPUnit fixture (in-memory SQLite)
 * and by the development simulation (a SQLite file). Never created on a MySQL or MariaDB
 * connection, so it cannot reach a real Quinos. Columns that must never be read (tbl_items.image,
 * tbl_employees.pin and cards) exist, so a query naming them would succeed here and the
 * explicit-column guard is what stops it.
 */
final class SyntheticQuinosSchema
{
    public static function create(Builder $s): void
    {
        if ($s->getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Refused: the synthetic Quinos schema is created on SQLite only.');
        }
        $s->create('tbl_printers', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name')->nullable();
            foreach (['active', 'kitchenDisplay', 'expo', 'orderNo', 'labelPrinter'] as $b) {
                $t->integer($b)->default(0);
            }
            $t->string('kitchenStation')->nullable();
            $t->string('path')->nullable();
            $t->string('socket')->nullable();
            $t->integer('bumperPrinter_id')->nullable();
            $t->integer('backup_id')->nullable();
        });
        $s->create('tbl_items', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name')->nullable();
            foreach (['active', 'sales', 'modifier', 'combo'] as $b) {
                $t->integer($b)->default(0);
            }
            $t->integer('category_id')->nullable();
            foreach (range(1, 6) as $i) {
                $t->integer("printer{$i}_id")->nullable();
            }
            $t->double('prepTime')->nullable();
            $t->binary('image')->nullable();            // never selected
        });
        $s->create('tbl_categories', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->integer('department_id')->nullable();
        });
        $s->create('tbl_stations', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name')->nullable();
            foreach (range(1, 10) as $i) {
                $t->integer("printer{$i}_id")->nullable();
            }
            $t->integer('checkerPrinter_id')->nullable();
            $t->integer('connectAllPrinter')->default(0);
        });
        $s->create('tbl_employees', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name')->nullable();
            $t->string('pin')->nullable();              // never selected
            $t->string('loginCard')->nullable();        // never selected
        });
        $s->create('tbl_sales', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('closed')->default(0);
            $t->integer('voidCheck')->default(0);
            $t->string('voidReason')->nullable();
            $t->integer('version')->default(1);
            $t->string('tableName')->nullable();
            $t->string('type')->nullable();
            $t->integer('pax')->nullable();
            $t->dateTime('created')->nullable();
            $t->string('createdAt')->nullable();
            $t->integer('invoice_id')->nullable();
            $t->dateTime('date')->nullable();          // the business date (as the portal's sales reports read it)
            $t->bigInteger('dateIndex')->nullable();
        });
        $s->create('tbl_sales_lines', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('sales_id')->index();
            $t->integer('item_id')->nullable();
            $t->integer('parent_id')->nullable();
            $t->integer('type')->default(1);
            $t->double('quantity')->default(1);
            $t->double('voidQuantity')->default(0);
            $t->string('voidReason')->nullable();
            $t->dateTime('voidTime')->nullable();
            $t->string('remark')->nullable();
            $t->string('arRemark')->nullable();
            $t->string('department')->nullable();
            $t->string('description')->nullable();
            $t->dateTime('created')->nullable();
            $t->string('createdAt')->nullable();
            $t->integer('employee_id')->nullable();
        });
        $s->create('tbl_kitchen_orders', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('bumped')->default(0);
            $t->dateTime('bumpedTime')->nullable();
            $t->dateTime('created')->nullable();
            $t->string('customerName')->nullable();
            $t->integer('orderNo')->nullable();
            $t->integer('pax')->nullable();
            $t->integer('salesId');
            $t->string('station')->nullable();
            $t->string('tableName')->nullable();
            $t->string('type')->nullable();
            $t->integer('employee_id')->nullable();
            $t->integer('invoice_id')->nullable();
        });
        $s->create('tbl_kitchen_order_lines', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->integer('kitchen_order_id');
            $t->integer('parent_id')->nullable();
            $t->integer('comboTitle')->nullable();
            $t->dateTime('completed')->nullable();
            $t->dateTime('created')->nullable();
            $t->string('description')->nullable();
            $t->dateTime('display')->nullable();
            $t->string('modifiers')->nullable();
            $t->double('quantity')->nullable();
            $t->string('printerName')->nullable();
            $t->string('station')->nullable();
            $t->string('sentBy')->nullable();
            $t->integer('employee_id')->nullable();
            $t->integer('idx')->nullable();
        });
        $s->create('tbl_activity_logs', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->dateTime('date')->nullable();
            $t->string('description')->nullable();
            $t->integer('salesId')->default(0);
            $t->integer('employee_id')->nullable();
            $t->string('location')->nullable();
            $t->integer('type')->nullable();
        });

    }
}
