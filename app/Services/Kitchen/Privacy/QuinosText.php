<?php

namespace App\Services\Kitchen\Privacy;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Routing\ConfigChangeLog;

/**
 * Phase 6D reliability (P8): the presentation layer for Quinos free text that can carry an employee name.
 *
 * Quinos writes the name of the employee who moved a line into tbl_sales_lines.arRemark ("TRNS FROM Balkon B05 by <name>",
 * "Trans from TBL Balkon B05-DINE IN by <name>"), and on some partial transfers also into tbl_sales_lines.department.
 * Ordinary Kitchen Operations views show a description rebuilt from the recognised parts of the text (movement type, table,
 * order type), never the name. Text in a format that is not recognised is withheld with a generic description; users with
 * kitchen.investigation.raw open the stored snapshot through the audited raw-evidence page.
 *
 * Nothing here changes stored data: snapshots, activity events, findings and audit evidence keep the original text.
 *
 * Names are never found by looking for the word "by" on its own: item names such as "Baby Spinach Salad" or a department
 * called "Drinks by the Glass" are legitimate. A remark is recognised only as a whole, against the verified Quinos templates
 * (docs/kitchen-operations/quinos-integration.md and phase6d-privacy-p8.md), and the table it names is taken from the table
 * names Kitchen Operations has observed (so "TRNS FROM VIP Aby <name>", with no space before "by", splits correctly even
 * when the name itself contains "by", such as Bobby or Ruby).
 */
final class QuinosText
{
    public const DEPARTMENT_UNAVAILABLE = 'Department unavailable';

    public const REMARK_WITHHELD = 'Quinos remark withheld (format not recognised)';

    /** @var list<string>|null known table names, longest first */
    private ?array $tables;

    /** @param list<string>|null $tables known table names; null loads them from the snapshots on first use */
    public function __construct(?array $tables = null)
    {
        $this->tables = $tables === null ? null : self::sortTables($tables);
    }

    /**
     * A transfer remark (tbl_sales_lines.arRemark) without the employee name.
     *
     * @return array{kind: string, text: ?string, from_table: ?string, order_type: ?string, withheld: bool}
     *   kind: empty, transfer_full, transfer_partial, transfer_modifier or withheld
     */
    public function remark(?string $raw): array
    {
        $r = trim((string) $raw);
        $out = fn (string $kind, ?string $text, ?string $table = null, ?string $type = null, bool $withheld = false) => [
            'kind' => $kind, 'text' => $text, 'from_table' => $table, 'order_type' => $type, 'withheld' => $withheld];
        if ($r === '') {
            return $out('empty', null);
        }

        // whole bill moved: "TRNS FROM <table> by <name>", "TRNS FROM <table>by <name>", "TRNS FROM  by <name>"
        if (preg_match('/^TRNS FROM(?<rest>.*)$/s', $r, $m)) {
            $rest = ltrim($m['rest']);
            if (preg_match('/^by\s+\S/is', $rest)) {
                return $out('transfer_full', 'Whole bill moved here from another table (table not recorded)');
            }
            $table = $this->leadingTable($rest, '/^\s?by\s+\S/is') ?? $this->leadingTable($rest, '/^\s*$/');
            if ($table !== null) {
                return $out('transfer_full', "Whole bill moved here from table {$table}", $table);
            }
            if (preg_match('/by\s+\S/is', $rest)) {
                // a table not observed by Kitchen Operations: the split between table and name is not guessed
                return $out('transfer_full', 'Whole bill moved here from another table (table not identified)');
            }

            return $out('withheld', self::REMARK_WITHHELD, null, null, true);
        }

        // partial transfer, new line: "Trans from TBL <table>-<ORDER TYPE> by <name>" (the table may be empty)
        if (preg_match('/^Trans from TBL\s?(?<rest>.*)$/s', $r, $m)) {
            $p = $this->tableAndType($m['rest'], true);
            if ($p !== null) {
                return $out('transfer_partial', self::moved('Moved here from', $p['table'], $p['type']), $p['table'], $p['type']);
            }

            return $out('withheld', self::REMARK_WITHHELD, null, null, true);
        }

        // modifier of a partial transfer: "Transfer from TBL <table>-<ORDER TYPE>" (no name)
        if (preg_match('/^Transfer from TBL\s?(?<rest>.*)$/s', $r, $m)) {
            $p = $this->tableAndType($m['rest'], false);
            if ($p !== null) {
                return $out('transfer_modifier', self::moved('Moved here with its item from', $p['table'], $p['type']), $p['table'], $p['type']);
            }

            return $out('withheld', self::REMARK_WITHHELD, null, null, true);
        }

        return $out('withheld', self::REMARK_WITHHELD, null, null, true);
    }

    /**
     * The department recorded on a sales line, or null when Quinos recorded none or recorded something that is not a
     * department (a transfer remark written into the department column on partial transfers). The current item's
     * department is never substituted: a historical sale keeps only what was recorded on it.
     *
     * @return array{department: ?string, status: string} status: recorded, none or unavailable
     */
    public static function department(?string $raw): array
    {
        $d = trim((string) $raw);
        if ($d === '') {
            return ['department' => null, 'status' => 'none'];
        }
        if (preg_match('/^(TRNS FROM\b|Trans(?:fer)? from\b)/i', $d)) {
            return ['department' => null, 'status' => 'unavailable'];
        }

        return ['department' => $d, 'status' => 'recorded'];
    }

    /** The genuine recorded department, or null. */
    public static function genuineDepartment(?string $raw): ?string
    {
        return self::department($raw)['department'];
    }

    /** The label of a recorded department for a heading or cell: the department, "Department unavailable", or null. */
    public static function departmentLabel(?string $raw): ?string
    {
        $d = self::department($raw);

        return match ($d['status']) {
            'recorded' => $d['department'],
            'unavailable' => self::DEPARTMENT_UNAVAILABLE,
            default => null,
        };
    }

    /**
     * An activity description (tbl_activity_logs.description) for ordinary views. Only the verified templates of the event
     * type are shown, and only when every free slot (item, table, printer) is free of a trailing "by <name>" that is not part
     * of a known table name; otherwise a generic description is returned.
     *
     * @return array{text: string, withheld: bool}
     */
    public function activity(?string $raw, ?string $eventType): array
    {
        $d = trim((string) $raw);
        $ok = fn () => ['text' => (string) $raw, 'withheld' => false];   // shown exactly as recorded
        $generic = ['text' => 'Quinos ' . self::eventName($eventType) . ' (description withheld: format not recognised)', 'withheld' => true];
        if ($d === '') {
            return ['text' => 'Quinos ' . self::eventName($eventType) . ' (no description recorded)', 'withheld' => false];
        }
        $item = '(?:~\s*)?(?<item>.+?)';
        $side = '(?:SalesID\s+\d+|#\d+|Invoice\s+\d+|INV\s+\d+|TBL\s+(?<tbl%d>.*?))';
        $patterns = match ($eventType) {
            'transfer' => ['/^Transfer\s+\d+(?:\.\d+)?\s+' . $item . '\s+to\s+' . sprintf($side, 1) . '\s+from\s+' . sprintf($side, 2) . '$/s'],
            'transfer_item' => ['/^Transfer item\s+' . $item . '\s+to\s+' . sprintf($side, 1) . '$/s'],
            'join_table' => ['/^Join table\s+(?<tbl1>.+?)\s+with\s+(?<tbl2>.+?)$/s'],
            'change_table' => ['/^Change table from\s?(?<tbl1>.*?)\s+to\s+(?<tbl2>.+?)$/s'],
            'reprint_order' => ['/^Reprint order\s+\d+(?:\.\d+)?\s+' . $item . '$/s'],
            'void_before_done' => ['/^Void before done\s+\d+(?:\.\d+)?\s+' . $item . '$/s'],
            'print_guest_check' => ['/^Print guest check with total of [0-9.,]+$/'],
            'print_checker' => ['/^Print checker$/'],
            'reprint_receipt' => ['/^REPRINT RECEIPT$/'],
            'printer_maintenance' => ['/^OPEN : printerMaintenance$/'],
            'item_maintenance' => ['/^OPEN : itemMaintenance$/'],
            'backoffice_login' => ['/^LOGIN to Back Office$/'],
            // the Back Office also saves employee records under this prefix: only a printer or item label is shown (below)
            'backoffice_save' => ['/^SAVE \/ UPDATE: (?<save>.+)$/s'],
            default => [],
        };
        foreach ($patterns as $p) {
            if (! preg_match($p, $d, $m)) {
                continue;
            }
            if (isset($m['save']) && ! $this->configEntity(trim($m['save']))) {
                return ['text' => 'Quinos Back Office save (not a printer or item: description withheld)', 'withheld' => true];
            }
            foreach (['item', 'tbl1', 'tbl2'] as $slot) {
                $v = trim((string) ($m[$slot] ?? ''));
                if ($v !== '' && ! $this->slotIsSafe($v, $slot === 'item')) {
                    return $generic;
                }
            }

            return $ok();
        }

        return $generic;
    }

    /** The activity description text alone (see activity()). */
    public function activityText(?string $raw, ?string $eventType): string
    {
        return $this->activity($raw, $eventType)['text'];
    }

    /**
     * The item name parsed from an activity row (item_description), for ordinary views: withheld whenever the row's
     * description is (the parsed name comes from the same text).
     */
    public function activityItem(?string $raw, ?string $eventType, ?string $itemDescription): ?string
    {
        return $this->activity($raw, $eventType)['withheld'] ? '(item withheld: Quinos text not recognised)' : $itemDescription;
    }

    /** The remark text alone, or null when there is none (see remark()). */
    public function remarkText(?string $raw): ?string
    {
        return $this->remark($raw)['text'];
    }

    /** The shared instance for this request (the table names are loaded once). */
    public static function instance(): self
    {
        return app(self::class);
    }

    /**
     * Is a free slot of an activity description safe to show? An item or table name is shown as recorded unless it ends
     * in "by <word...>" or "oleh <word...>" (the form Quinos uses for a name) and is not itself a known table name.
     * A word that merely contains "by" (Baby, Lobby, Bobby) never triggers this.
     */
    private function slotIsSafe(string $v, bool $isItem): bool
    {
        if (! preg_match('/(?:^|\s)(?:by|oleh)\s+\S/iu', $v)) {
            return true;
        }
        if (! $isItem && in_array(mb_strtolower($v), array_map('mb_strtolower', $this->tables()), true)) {
            return true;
        }
        // an item description containing " by " is shown when it is a known item name (the menu recorded it so)
        return $isItem && $this->knownItem($v);
    }

    private ?ConfigChangeLog $configLog = null;

    /** Is a Back Office save label a printer or an item Kitchen Operations has observed ("name" or "name-code")? */
    private function configEntity(string $label): bool
    {
        try {
            return ($this->configLog ??= new ConfigChangeLog())->entitiesFor($label) !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /** @var array<string, bool> item name (lower case) => recorded as an item name */
    private array $items = [];

    private function knownItem(string $v): bool
    {
        $key = mb_strtolower(trim($v));
        if (! isset($this->items[$key])) {
            try {
                $this->items[$key] = SalesLineSnapshot::query()->whereRaw('LOWER(TRIM(description)) = ?', [$key])->exists()
                    || SourceLine::query()->whereRaw('LOWER(TRIM(description)) = ?', [$key])->exists();
            } catch (\Throwable) {
                $this->items[$key] = false;
            }
        }

        return $this->items[$key];
    }

    /**
     * "<table>-<ORDER TYPE>[ by <name>]": the table (possibly empty) and the order type.
     *
     * @return array{table: ?string, type: ?string}|null
     */
    private function tableAndType(string $rest, bool $namePart): ?array
    {
        // the order type is upper-case words ("DINE IN", "TAKE AWAY"); the name, when present, follows " by "
        $tail = $namePart ? '\s*(?i:by)\s+\S.*' : '';
        if (! preg_match('/^(?<table>.*?)-(?<type>[A-Z][A-Z &]*[A-Z])' . $tail . '$/s', $rest, $m)) {
            if ($namePart && preg_match('/^(?<table>.*?)-(?<type>[A-Z][A-Z &]*[A-Z])$/s', $rest, $m)) {
                // the same form without a name: shown as recorded
            } else {
                return null;
            }
        }
        $table = trim($m['table']);

        return ['table' => $table === '' ? null : $table, 'type' => self::orderType($m['type'])];
    }

    /** The longest known table at the start of $s whose remainder matches $after. */
    private function leadingTable(string $s, string $after): ?string
    {
        $lower = mb_strtolower($s);
        foreach ($this->tables() as $t) {
            $len = mb_strlen($t);
            if ($len > 0 && mb_substr($lower, 0, $len) === mb_strtolower($t) && preg_match($after, mb_substr($s, $len))) {
                return mb_substr($s, 0, $len);
            }
        }

        return null;
    }

    /** @return list<string> */
    private function tables(): array
    {
        if ($this->tables === null) {
            $names = [];
            try {
                foreach (BillSnapshot::query()->select('table_name')->distinct()->pluck('table_name') as $n) {
                    $names[] = (string) $n;
                }
                foreach (BillSnapshot::query()->select('table_name_first_seen')->distinct()->pluck('table_name_first_seen') as $n) {
                    $names[] = (string) $n;
                }
                foreach (['from_table', 'to_table'] as $col) {
                    foreach (ActivityEvent::query()->whereNotNull($col)->select($col)->distinct()->pluck($col) as $n) {
                        $names[] = (string) $n;
                    }
                }
            } catch (\Throwable) {
                // no kitchen tables (a test database): no known tables
            }
            $this->tables = self::sortTables($names);
        }

        return $this->tables;
    }

    /** @param list<string> $names @return list<string> trimmed, distinct, without names that themselves look like "x by y", longest first */
    private static function sortTables(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $n = trim($n);
            if ($n !== '' && ! preg_match('/(?:^|\s)by\s+\S/i', $n)) {
                $out[mb_strtolower($n)] = $n;
            }
        }
        $out = array_values($out);
        usort($out, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a) ?: strcmp($a, $b));

        return $out;
    }

    private static function orderType(string $t): string
    {
        return ucfirst(mb_strtolower(trim($t)));
    }

    private static function moved(string $prefix, ?string $table, ?string $type): string
    {
        return $prefix . ($table === null ? ' another table (table not recorded)' : " table {$table}") . ($type !== null ? " ({$type})" : '');
    }

    private static function eventName(?string $eventType): string
    {
        return match ($eventType) {
            'transfer', 'transfer_item' => 'transfer record',
            'join_table' => 'table join record',
            'change_table' => 'table change record',
            'reprint_order', 'print_checker', 'print_guest_check', 'reprint_receipt' => 'print request record',
            'void_before_done' => 'void record',
            null, '' => 'activity record',
            default => 'activity record',
        };
    }
}
