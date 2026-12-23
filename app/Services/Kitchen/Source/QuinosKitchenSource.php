<?php

namespace App\Services\Kitchen\Source;

/**
 * Read-only queries for the kitchen collector (docs/kitchen-operations/performance-and-safety.md, 2.2).
 *
 * MySQL 5.0.21 compatible: single SELECTs, explicit columns, primary-key ranges or PK lists
 * (or the existing tbl_sales `closed` and tbl_sales_lines `sales_id` indexes), LIMIT as a literal
 * integer, bit columns read as col+0. No CTEs, window or JSON functions, no subquery with LIMIT.
 */
class QuinosKitchenSource
{
    private const KITCHEN_ORDER_COLUMNS = 'id, bumped+0 AS bumped, bumpedTime, created, customerName, orderNo, pax, salesId, '
        . 'station, tableName, type, employee_id, invoice_id';

    private const KITCHEN_LINE_COLUMNS = 'id, kitchen_order_id, parent_id, comboTitle+0 AS comboTitle, completed, created, '
        . 'description, display, modifiers, quantity, printerName, station, sentBy, employee_id, idx';

    private const SALES_LINE_COLUMNS = 'id, sales_id, item_id, parent_id, type, quantity, voidQuantity, voidReason, voidTime, '
        . 'remark, arRemark, department, description, created, createdAt, employee_id';

    // `date` is the bill's business date as the portal's sales reports read it (DATE(tbl_sales.date)); G1 check P11.
    private const BILL_COLUMNS = 'id, closed+0 AS closed, voidCheck+0 AS voidCheck, voidReason, version, tableName, type, pax, '
        . 'created, createdAt, invoice_id, date';

    private const ACTIVITY_COLUMNS = 'id, date, description, salesId, employee_id, location, type';

    private const PRINTER_COLUMNS = 'id, name, active+0 AS active, kitchenDisplay+0 AS kitchenDisplay, expo+0 AS expo, '
        . 'orderNo+0 AS orderNo, labelPrinter+0 AS labelPrinter, kitchenStation, path, socket, bumperPrinter_id, backup_id';

    private const ITEM_COLUMNS = 'id, name, active+0 AS active, sales+0 AS sales, modifier+0 AS modifier, combo+0 AS combo, '
        . 'category_id, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id, prepTime';

    /** Phase 4: category names for readable no-preparation rules (tbl_categories, about 60 rows). */
    private const CATEGORY_COLUMNS = 'id, code, name';

    private const STATION_COLUMNS = 'id, name, printer1_id, printer2_id, printer3_id, printer4_id, printer5_id, printer6_id, '
        . 'printer7_id, printer8_id, printer9_id, printer10_id, checkerPrinter_id, connectAllPrinter+0 AS connectAllPrinter';

    /** Sales-line types the collector keeps: 1 order (and negative void lines), 4 instruction. */
    public const SALES_LINE_TYPES = '1, 4';

    public function __construct(private readonly ReadOnlyQuery $q, private readonly int $pkListSize = 500)
    {
    }

    public function query(): ReadOnlyQuery
    {
        return $this->q;
    }

    // ── Watermarks ─────────────────────────────────────────────────────────────────

    public function maxId(string $table): int
    {
        $table = $this->table($table);
        $row = $this->q->select("SELECT MAX(id) AS m FROM $table")[0] ?? [];

        return (int) ($row['m'] ?? 0);
    }

    // ── Kitchen records ────────────────────────────────────────────────────────────

    public function kitchenOrdersAfter(int $id, int $limit): array
    {
        return $this->after('tbl_kitchen_orders', self::KITCHEN_ORDER_COLUMNS, $id, $limit);
    }

    public function kitchenOrdersBetween(int $fromExclusive, int $toInclusive): array
    {
        return $this->between('tbl_kitchen_orders', self::KITCHEN_ORDER_COLUMNS, $fromExclusive, $toInclusive);
    }

    public function kitchenOrdersByIds(array $ids): array
    {
        return $this->byIds('tbl_kitchen_orders', self::KITCHEN_ORDER_COLUMNS, 'id', $ids);
    }

    public function kitchenLinesAfter(int $id, int $limit): array
    {
        return $this->after('tbl_kitchen_order_lines', self::KITCHEN_LINE_COLUMNS, $id, $limit);
    }

    public function kitchenLinesBetween(int $fromExclusive, int $toInclusive): array
    {
        return $this->between('tbl_kitchen_order_lines', self::KITCHEN_LINE_COLUMNS, $fromExclusive, $toInclusive);
    }

    public function kitchenLinesByIds(array $ids): array
    {
        return $this->byIds('tbl_kitchen_order_lines', self::KITCHEN_LINE_COLUMNS, 'id', $ids);
    }

    // ── Sales ──────────────────────────────────────────────────────────────────────

    public function salesLinesAfter(int $id, int $limit): array
    {
        return $this->q->select('SELECT ' . self::SALES_LINE_COLUMNS . ' FROM tbl_sales_lines WHERE id > ? AND type IN ('
            . self::SALES_LINE_TYPES . ') ORDER BY id LIMIT ' . max(1, $limit), [$id]);
    }

    public function salesLinesBetween(int $fromExclusive, int $toInclusive): array
    {
        return $this->q->select('SELECT ' . self::SALES_LINE_COLUMNS . ' FROM tbl_sales_lines WHERE id > ? AND id <= ? AND type IN ('
            . self::SALES_LINE_TYPES . ') ORDER BY id', [$fromExclusive, $toInclusive]);
    }

    public function salesLinesByIds(array $ids): array
    {
        return $this->byIds('tbl_sales_lines', self::SALES_LINE_COLUMNS, 'id', $ids);
    }

    /** Order and instruction lines of the given bills (tbl_sales_lines.sales_id index). */
    public function salesLinesForBills(array $billIds): array
    {
        $rows = [];
        foreach ($this->chunks($billIds) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = array_merge($rows, $this->q->select('SELECT ' . self::SALES_LINE_COLUMNS
                . " FROM tbl_sales_lines WHERE sales_id IN ($marks) AND type IN (" . self::SALES_LINE_TYPES . ') ORDER BY id', $chunk));
        }

        return $rows;
    }

    /** Open bills (tbl_sales `closed` index). */
    public function openBills(): array
    {
        return $this->q->select('SELECT ' . self::BILL_COLUMNS . ' FROM tbl_sales WHERE closed = 0');
    }

    public function billsByIds(array $ids): array
    {
        return $this->byIds('tbl_sales', self::BILL_COLUMNS, 'id', $ids);
    }

    // ── Activity log ───────────────────────────────────────────────────────────────

    public function activityLogsAfter(int $id, int $limit): array
    {
        return $this->after('tbl_activity_logs', self::ACTIVITY_COLUMNS, $id, $limit);
    }

    public function activityLogsBetween(int $fromExclusive, int $toInclusive): array
    {
        return $this->between('tbl_activity_logs', self::ACTIVITY_COLUMNS, $fromExclusive, $toInclusive);
    }

    // ── Configuration (small tables, full read) ────────────────────────────────────

    public function printers(): array
    {
        return $this->q->select('SELECT ' . self::PRINTER_COLUMNS . ' FROM tbl_printers ORDER BY id');
    }

    public function items(): array
    {
        return $this->q->select('SELECT ' . self::ITEM_COLUMNS . ' FROM tbl_items ORDER BY id');
    }

    /** Category names (slow cycle). tbl_categories is [Prod?]: a missing table is reported, not fatal (ConfigSync). */
    public function categories(): array
    {
        return $this->q->select('SELECT ' . self::CATEGORY_COLUMNS . ' FROM tbl_categories ORDER BY id');
    }

    public function terminals(): array
    {
        return $this->q->select('SELECT ' . self::STATION_COLUMNS . ' FROM tbl_stations ORDER BY id');
    }

    // ── Health ─────────────────────────────────────────────────────────────────────

    /** The database server's clock (only server-side times depend on it). */
    public function serverNow(): ?string
    {
        $sql = $this->q->connection()->getDriverName() === 'sqlite'
            ? "SELECT datetime('now', 'localtime') AS now"
            : 'SELECT NOW() AS now';

        return ($this->q->select($sql)[0]['now'] ?? null) ?: null;
    }

    public function probe(): void
    {
        $this->q->select('SELECT 1 AS ok');
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────

    private function after(string $table, string $columns, int $id, int $limit): array
    {
        return $this->q->select("SELECT $columns FROM $table WHERE id > ? ORDER BY id LIMIT " . max(1, $limit), [$id]);
    }

    private function between(string $table, string $columns, int $fromExclusive, int $toInclusive): array
    {
        if ($toInclusive <= $fromExclusive) {
            return [];
        }

        return $this->q->select("SELECT $columns FROM $table WHERE id > ? AND id <= ? ORDER BY id", [$fromExclusive, $toInclusive]);
    }

    private function byIds(string $table, string $columns, string $key, array $ids): array
    {
        $rows = [];
        foreach ($this->chunks($ids) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $rows = array_merge($rows, $this->q->select("SELECT $columns FROM $table WHERE $key IN ($marks) ORDER BY id", $chunk));
        }

        return $rows;
    }

    /** @return list<list<int>> */
    private function chunks(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, static fn ($v) => $v !== null && (int) $v > 0))));

        return $ids === [] ? [] : array_chunk($ids, max(1, $this->pkListSize));
    }

    private function table(string $table): string
    {
        if (! in_array($table, ['tbl_kitchen_orders', 'tbl_kitchen_order_lines', 'tbl_sales_lines', 'tbl_activity_logs', 'tbl_sales'], true)) {
            throw new \InvalidArgumentException("Unknown Quinos table [$table].");
        }

        return $table;
    }
}
