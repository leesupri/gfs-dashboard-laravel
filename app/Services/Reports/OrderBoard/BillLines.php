<?php

namespace App\Services\Reports\OrderBoard;

/**
 * The item lines of one bill, arranged the way the Quinos invoice lists them: each main item in invoice
 * order (idx), with its modifiers directly beneath it. Pure: no database access.
 *
 * Input: the bill's tbl_sales_lines rows of type 1 (merchandise). Payment (3) and discount (2) rows
 * never reach this class. Each row carries id, parent_id, idx, quantity, voidQuantity, unitPrice,
 * discountAmount, created and the display fields (description, category, department, employee, station).
 *
 * Rules, verified against the Quinos data (closed bills of 2020-2026):
 *  - A modifier is a line with a parent_id. That is the only test: never the price (paid modifiers
 *    exist) and never the item's current modifier flag (old bills sold items that are flagged as
 *    modifiers today as ordinary paid lines without a parent).
 *  - A modifier of a modifier is shown beneath it, one step further in.
 *  - A modifier whose parent is not on the bill (or not shown, e.g. voided) keeps its own row in
 *    invoice order, marked as such: it is never dropped.
 *  - Voids: Quinos keeps the original line with voidQuantity and adds a negative line. The original
 *    is shown with quantity - voidQuantity; fully voided lines and the negative lines are not shown
 *    and are counted in $voidedLines. The bill's recorded subtotal equals the sum of the shown lines.
 *  - Lines whose item is missing from the item master are shown with what the line itself recorded.
 */
final class BillLines
{
    private const EPSILON = 0.000001;

    /** @var list<object> rows to display, in order; each has ->depth, ->is_modifier, ->orphan, ->qty, ->amount */
    public array $rows = [];

    /** Counts for the whole bill, whatever the filters. */
    public int $mainItems = 0;
    public float $itemQuantity = 0.0;
    public int $modifiers = 0;
    public float $modifierQuantity = 0.0;
    /** Fully voided lines not shown. */
    public int $voidedLines = 0;
    /** @var array<int, true> ids of the fully voided lines */
    private array $voidedIds = [];
    /** Sum of quantity x recorded unit price of every shown line: the bill's recorded subtotal. */
    public float $linesSubtotal = 0.0;

    /** Shown after a line filter (department, category, search, station); equal to the totals without one. */
    public int $shownMainItems = 0;
    public int $shownModifiers = 0;

    /** Earliest ordered line (time, user, station) for the bill header. */
    public ?object $firstOrdered = null;

    /**
     * @param  iterable<object>  $lines  the bill's type-1 lines
     * @param  array<int|string, true>|null  $matched  ids of lines that match the line filters; null when no line filter is set
     */
    public static function arrange(iterable $lines, ?array $matched = null): self
    {
        $bill = new self();
        $visible = $bill->visibleLines($lines);

        // Children of each shown line; lines whose parent is not shown become top-level entries.
        $children = [];
        $top = [];
        foreach ($visible as $id => $line) {
            $parent = self::parentOf($line);
            $line->is_modifier = $parent !== null;
            $line->orphan = $parent !== null && (! isset($visible[$parent]) || self::loops($visible, $id));
            // Why a modifier stands alone: its item was voided, or the item is not on the bill (or the link loops).
            $line->orphan_reason = null;
            if ($line->orphan) {
                $line->orphan_reason = isset($bill->voidedIds[$parent]) ? 'voided' : 'missing';
            }
            if ($line->is_modifier && ! $line->orphan) {
                $children[$parent][] = $line;
            } else {
                $top[] = $line;
            }
        }

        usort($top, [self::class, 'byInvoiceOrder']);
        foreach ($top as $line) {
            $group = [];
            self::collect($line, $line->orphan ? 1 : 0, $children, $group);
            $bill->addGroup($group, $matched);
        }

        return $bill;
    }

    /** "1 item · 2 modifiers", "8 items". */
    public function badge(): string
    {
        $text = $this->mainItems . ' ' . ($this->mainItems === 1 ? 'item' : 'items');
        if ($this->modifiers > 0) {
            $text .= ' · ' . $this->modifiers . ' ' . ($this->modifiers === 1 ? 'modifier' : 'modifiers');
        }

        return $text;
    }

    public function isFiltered(): bool
    {
        return $this->shownMainItems !== $this->mainItems || $this->shownModifiers !== $this->modifiers;
    }

    /** @param list<object> $group a top-level line followed by its modifiers */
    private function addGroup(array $group, ?array $matched): void
    {
        $show = $matched === null;
        foreach ($group as $line) {
            $show = $show || isset($matched[(int) $line->id]);
            $this->linesSubtotal += $line->amount;
            if ($line->is_modifier) {
                $this->modifiers++;
                $this->modifierQuantity += $line->qty;
            } else {
                $this->mainItems++;
                $this->itemQuantity += $line->qty;
            }
        }
        if (! $show) {
            return;                             // the item and its modifiers stay together, shown or not
        }
        $last = count($group) - 1;
        foreach ($group as $i => $line) {
            $line->is_modifier ? $this->shownModifiers++ : $this->shownMainItems++;
            $line->joined = $i < $last;          // a modifier follows: no divider below this row
            $this->rows[] = $line;
        }
    }

    /** Depth-first: the line, then each of its modifiers (and theirs) in invoice order. */
    private static function collect(object $line, int $depth, array $children, array &$out): void
    {
        $line->depth = $depth;
        $out[] = $line;
        $kids = $children[(int) $line->id] ?? [];
        usort($kids, [self::class, 'byInvoiceOrder']);
        foreach ($kids as $kid) {
            self::collect($kid, $depth + 1, $children, $out);
        }
    }

    /** True when following parent_id from $id comes back to a line already passed (corrupt data). */
    private static function loops(array $visible, int $id): bool
    {
        $seen = [$id => true];
        $line = $visible[$id];
        while (($next = self::parentOf($line)) !== null) {
            if (isset($seen[$next])) {
                return true;
            }
            if (! isset($visible[$next])) {
                return false;
            }
            $seen[$next] = true;
            $line = $visible[$next];
        }

        return false;
    }

    private static function byInvoiceOrder(object $a, object $b): int
    {
        $ai = $a->idx === null ? PHP_INT_MAX : (int) $a->idx;
        $bi = $b->idx === null ? PHP_INT_MAX : (int) $b->idx;

        return [$ai, (int) $a->id] <=> [$bi, (int) $b->id];
    }

    /**
     * The lines to show, keyed by id, each with ->qty (net of voids) and ->amount. Also counts the
     * fully voided lines and notes the earliest ordered line (voided ones included, as before).
     *
     * @return array<int, object>
     */
    private function visibleLines(iterable $lines): array
    {
        $visible = [];
        foreach ($lines as $line) {
            $quantity = (float) $line->quantity;
            if ($quantity <= 0) {
                continue;                       // the negative half of a void
            }
            $this->noteOrdered($line);
            $effective = $quantity - (float) ($line->voidQuantity ?? 0);
            if ($effective <= self::EPSILON) {
                $this->voidedLines++;
                $this->voidedIds[(int) $line->id] = true;
                continue;
            }
            $line->qty = $effective;
            $line->amount = $effective * (float) $line->unitPrice;
            $visible[(int) $line->id] = $line;
        }

        return $visible;
    }

    private static function parentOf(object $line): ?int
    {
        return $line->parent_id === null || $line->parent_id === '' ? null : (int) $line->parent_id;
    }

    /** Earliest by order time, then id; a line without a time comes last. */
    private function noteOrdered(object $line): void
    {
        $key = fn (object $l) => [$l->created === null ? 1 : 0, (string) $l->created, (int) $l->id];
        if ($this->firstOrdered === null || $key($line) < $key($this->firstOrdered)) {
            $this->firstOrdered = $line;
        }
    }
}
