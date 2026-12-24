<?php

namespace App\Services\Kitchen\Activity;

use App\Services\Kitchen\Support\SourceValue;

/**
 * Classifies tbl_activity_logs descriptions (formats verified on the local copy, see
 * docs/kitchen-operations/quinos-integration.md, sections 5 and 8). Rows that are not of
 * interest (LOGIN, Change PAX, ...) return null and are not stored.
 *
 * Print events are REQUESTS only: Quinos records no print result.
 */
final class ActivityLogParser
{
    /** @return array<string, mixed>|null */
    public function parse(?string $description): ?array
    {
        $d = (string) $description;

        // "Transfer 1  Carnivore Pizza to  SalesID 185028 from  SalesID 185006"
        // "Transfer 1.0 ~ Spaghetti to  #000000 from  #184902"
        // "Transfer 2.0 Air Hangat to TBL Balkon B07 from TBL Balkon B07"
        // Phase 6D reliability: "... to  SalesID 000000 from  Invoice 145540" (the row's own bill, named by its invoice),
        // "... to  Invoice 145540 from  SalesID 161277" (the target bill named by its invoice) and "... from  INV 1234".
        // (the "~" of the second form is not part of the item name; description_raw keeps it)
        if (preg_match('/^Transfer\s+(\d+(?:\.\d+)?)\s+(?:~\s*)?(.*?)\s+to\s+(SalesID\s+|#|TBL\s+|Invoice\s+|INV\s+)(.*?)\s+from\s+(SalesID\s+|#|TBL\s+|Invoice\s+|INV\s+)(.*?)\s*$/s', $d, $m)) {
            $to = self::side($m[3], $m[4]);
            $from = self::side($m[5], $m[6]);

            return [
                'event_type' => 'transfer',
                'quantity' => (float) $m[1],
                'item_description' => SourceValue::str(trim($m[2])),
                'target_sales_id' => $to['sales_id'],
                'from_sales_id' => $from['sales_id'],
                'from_table' => $from['table'],
                'to_table' => $to['table'],
                // not stored (no column): the invoice that names a bill, resolved to the bill when its snapshot is known
                'target_invoice_id' => $to['invoice_id'],
            ];
        }

        // Phase 6D reliability (P1), type-0 rows written by the "move item" screen (5,770 on the local copy, never paired
        // with a type-2 row). The row's salesId is the SOURCE bill; no quantity is recorded:
        //   "Transfer item Tasak Telu to  SalesID 186176"     target bill named
        //   "Transfer item Hot Tea Markisa to TBL Balkon A15"  target table only: the bill is not named
        //   "Transfer item ~ Spaghetti to  Invoice 167590"     target bill named by its invoice
        if (preg_match('/^Transfer item\s+(?:~\s*)?(.*?)\s+to\s+(SalesID\s+|#|TBL\s+|Invoice\s+|INV\s+)(.*?)\s*$/s', $d, $m)) {
            $to = self::side($m[2], $m[3]);

            return [
                'event_type' => 'transfer_item',
                'quantity' => null,
                'item_description' => SourceValue::str(trim($m[1])),
                'target_sales_id' => $to['sales_id'],
                'to_table' => $to['table'],
                'target_invoice_id' => $to['invoice_id'],
            ];
        }

        // "Join table Balkon B05 with Balkon B04" (5 on the local copy): Quinos does not record which bills were combined,
        // or in which direction, so it is kept as evidence only and never relates two bills by itself.
        if (preg_match('/^Join table\s+(.*?)\s+with\s+(.*?)\s*$/s', $d, $m)) {
            return ['event_type' => 'join_table', 'from_table' => SourceValue::str(trim($m[1])), 'to_table' => SourceValue::str(trim($m[2]))];
        }

        // "Change table from Balkon B07 to Balkon B05" (the old table may be empty)
        if (preg_match('/^Change table from\s?(.*?)\s+to\s+(.*?)\s*$/s', $d, $m)) {
            return ['event_type' => 'change_table', 'from_table' => SourceValue::str($m[1] === '' ? null : $m[1]),
                'to_table' => SourceValue::str($m[2])];
        }

        // "Reprint order 1 Iced Tea Cikala"
        if (preg_match('/^Reprint order\s+([0-9]+(?:\.[0-9]+)?)\s+(.*?)\s*$/s', $d, $m)) {
            return ['event_type' => 'reprint_order', 'quantity' => (float) $m[1], 'item_description' => SourceValue::str($m[2])];
        }

        // "Void before done 1 Mineral Water Medium": a line removed before it was saved (POS only).
        if (preg_match('/^Void before done\s+([0-9]+(?:\.[0-9]+)?)\s+(.*?)\s*$/s', $d, $m)) {
            return ['event_type' => 'void_before_done', 'quantity' => (float) $m[1], 'item_description' => SourceValue::str($m[2])];
        }

        $prefixes = [
            'REPRINT RECEIPT' => 'reprint_receipt',
            'Print checker' => 'print_checker',
            'Print guest check' => 'print_guest_check',
            'OPEN : printerMaintenance' => 'printer_maintenance',
            // Phase 6C.2C: the Back Office item screen and the Back Office login, context for configuration saves.
            'OPEN : itemMaintenance' => 'item_maintenance',
            'LOGIN to Back Office' => 'backoffice_login',
            // "SAVE / UPDATE: <printer or item>": printers "name" or "name-code", items "name-code" (ConfigChangeLog).
            'SAVE / UPDATE:' => 'backoffice_save',
        ];
        foreach ($prefixes as $prefix => $type) {
            if (str_starts_with($d, $prefix)) {
                return ['event_type' => $type];
            }
        }

        return null;
    }

    /**
     * One side of a transfer description: a bill id (0 or "#000000" = a new bill, not yet numbered: null), a table, or an
     * invoice id (another id space than bills: never taken for a bill id).
     *
     * @return array{sales_id: ?int, table: ?string, invoice_id: ?int}
     */
    private static function side(string $kind, string $value): array
    {
        $kind = strtoupper(trim($kind));
        $value = trim($value);

        return match (true) {
            $kind === 'TBL' => ['sales_id' => null, 'table' => SourceValue::str($value), 'invoice_id' => null],
            $kind === 'INVOICE', $kind === 'INV' => ['sales_id' => null, 'table' => null,
                'invoice_id' => ctype_digit($value) && (int) $value > 0 ? (int) $value : null],
            default => ['sales_id' => ctype_digit($value) ? SourceValue::id((int) $value) : null, 'table' => null, 'invoice_id' => null],
        };
    }

    /** The parsed values stored as columns (the rest, such as target_invoice_id, is used when the row is handled). */
    public const STORED = ['event_type', 'quantity', 'item_description', 'target_sales_id', 'from_sales_id', 'from_table', 'to_table'];

    /**
     * Transfer marks Quinos writes into tbl_sales_lines.arRemark (formats seen on the local copy):
     *   "TRNS FROM Balkon B05 by Reza" / "TRNS FROM Balkon B05by Reza"  whole bill moved, same line id
     *   "Trans from TBL Balkon B05-DINE IN by Reza"                    partial transfer, new line
     *   "Transfer from TBL Balkon B05-DINE IN"                         modifier of a partial transfer
     *
     * @return array{kind: string, from_table: ?string}|null kind: transfer_full or transfer_partial
     */
    public static function arRemarkTransfer(?string $arRemark): ?array
    {
        $r = (string) $arRemark;
        if (preg_match('/^TRNS FROM\s+(.*?)\s?by\s+\S.*$/s', $r, $m)) {
            return ['kind' => 'transfer_full', 'from_table' => SourceValue::str(trim($m[1])) ?: null];
        }
        if (preg_match('/^Trans(?:fer)? from TBL\s+(.*?)(?:-[^-]*?)?(?:\s+by\s+\S.*)?$/s', $r, $m)) {
            return ['kind' => 'transfer_partial', 'from_table' => SourceValue::str(trim($m[1])) ?: null];
        }

        return null;
    }
}
