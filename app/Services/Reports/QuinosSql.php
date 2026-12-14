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
