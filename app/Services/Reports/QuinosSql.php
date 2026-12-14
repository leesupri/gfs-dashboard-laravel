<?php

namespace App\Services\Reports;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * Small SQL helpers for read-only queries on the Quinos database (production:
 * MySQL 5.0.21, latin1; tests: SQLite). Everything here is plain SELECT syntax
 * that MySQL 5.0 accepts; no CTEs, window functions or JSON.
 *
 * Why these exist (measured on the local copy, v1.1.2):
 * - Read with a date filter, the Quinos views v_order_index and v_void_order_index
 *   take about 4.7 s whatever the range; the same joins written out against the
 *   base tables take 0.08 s for a day and 0.8 s for a year. The reports therefore
 *   spell the views out.
 * - tbl_sales.date has no index. tbl_sales.dateIndex (yyyymm of `date`) has one, and
 *   adding it next to the exact `date` range lets the server skip other months.
 */
final class QuinosSql
{
    /** "STRAIGHT_JOIN " on MySQL/MariaDB (keeps the Quinos views' join order), "" elsewhere. */
    public static function straight(ConnectionInterface $db): string
    {
        return in_array($db->getDriverName(), ['mysql', 'mariadb'], true) ? 'STRAIGHT_JOIN ' : '';
    }

    /**
     * Restrict bills to [from, to] on tbl_sales.date, with the indexed
     * dateIndex (yyyymm) as an extra, redundant bound.
     * Relies on dateIndex = yyyymm(date) for every bill; see docs/report-performance.md.
     */
    public static function billDateBetween(Builder $q, string $alias, Carbon $from, Carbon $to): Builder
    {
        return $q->whereBetween("$alias.dateIndex", [(int) $from->format('Ym'), (int) $to->format('Ym')])
                 ->whereBetween("$alias.date", [$from, $to]);
    }

    /**
     * The joins of v_order_index / v_void_order_index for the bills of [from, to]: lines
     * (sl) of closed, invoiced, non-void bills (s) with their item, category, department
     * and employee (inner joins, which can drop lines, as in the views). The caller adds
     * the line conditions (orderIndexLines for v_order_index). The views' LEFT JOINs read
     * nothing used here and cannot change the rows, so they are left out.
     */
    public static function orderLineJoins(ConnectionInterface $db, Carbon $from, Carbon $to): Builder
    {
        return self::billDateBetween($db->table('tbl_sales as s'), 's', $from, $to)
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->join('tbl_items as item', 'item.id', '=', 'sl.item_id')
            ->join('tbl_categories as cat', 'cat.id', '=', 'item.category_id')
            ->join('tbl_departments as dept', 'dept.id', '=', 'cat.department_id')
            ->join('tbl_employees as emp', 'emp.id', '=', 'sl.employee_id')
            ->where('s.closed', 1)
            ->where('s.voidCheck', 0);
    }

    /**
     * The rows of v_order_index for [from, to]: sold item lines, quantity > 0 and
     * (unitPrice > 0 or the item is reported). The view's quantity is
     * sl.quantity - sl.voidQuantity (see ORDER_QTY).
     */
    public static function orderIndexLines(ConnectionInterface $db, Carbon $from, Carbon $to): Builder
    {
        return self::orderLineJoins($db, $from, $to)
            ->where('sl.quantity', '>', 0)
            ->where(fn ($w) => $w->where('sl.unitPrice', '>', 0)->orWhere('item.noReport', 0));
    }

    /** v_order_index.quantity: what was ordered minus what was voided on the line. */
    public const ORDER_QTY = '(sl.quantity - sl.voidQuantity)';

    /**
     * Grouping key of a name under the Quinos collations (case-insensitive, trailing
     * spaces ignored), so PHP groups names as MySQL's GROUP BY did. NULL sorts first.
     */
    public static function nameKey(?string $name): string
    {
        return $name === null ? '' : "\1" . mb_strtoupper(rtrim($name, ' '));
    }

    /**
     * GROUP_CONCAT(DISTINCT expr ORDER BY expr SEPARATOR ', ') on MySQL. SQLite (tests)
     * has no ORDER BY / SEPARATOR there, so it falls back to its own ", " join of
     * DISTINCT values in arrival order.
     */
    public static function groupConcatDistinct(ConnectionInterface $db, string $expr, bool $ordered = true): string
    {
        if (in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            return 'GROUP_CONCAT(DISTINCT ' . $expr . ($ordered ? ' ORDER BY ' . $expr : '') . " SEPARATOR ', ')";
        }

        return "REPLACE(GROUP_CONCAT(DISTINCT $expr), ',', ', ')";
    }
}
