<?php

namespace App\Services\Reports\OrderBoard;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Order Board: one card per closed, non-void bill, read from the recorded Quinos transaction.
 *
 *  - Bill totals come from tbl_sales as Quinos recorded them (the same fields as the Quinos Invoice
 *    Detail Report): subtotal, discount, service charge, tax 1-3, rounding, delivery, extra, total.
 *    total = subtotal - discount + service + tax + rounding + delivery + extra.
 *  - Item lines come from tbl_sales_lines (type 1 only), with outer joins to the item master, so free
 *    modifiers and lines whose item is missing from the master are kept. v_order_all is not used: it
 *    drops both (inner join on tbl_items, `noReport <> 1 OR unitPrice > 0`) and has no parent_id/idx.
 *  - Filters choose which bills are listed and which lines are shown; they never change a bill's totals.
 *
 * Queries per page, whatever the number of bills: count + page of bills, bill headers, lines, and,
 * only when a line filter is set, the ids of the matching lines. All SELECT, MySQL 5.0 compatible
 * (derived tables, CASE, STRAIGHT_JOIN; no window functions, no CTEs).
 */
final class OrderBoardReport
{
    private ConnectionInterface $db;

    public function __construct(private readonly OrderBoardFilters $filters)
    {
        $this->db = DB::connection('reports_mysql');
    }

    /** @return array{bills: LengthAwarePaginator, cards: Collection} */
    public function page(int $perPage): array
    {
        // The matching bills are grouped in a derived table and paged outside it: with ORDER BY + LIMIT
        // on the grouped join itself the optimiser picks a far slower plan (measured 0.49 s vs 0.08 s).
        $matching = $this->matching()
            ->selectRaw($this->straight() . 's.id, s.date, s.invoice_id')
            ->groupBy('s.id', 's.date', 's.invoice_id');

        $bills = $this->db->query()->fromSub($matching, 'b')
            ->select('b.id', 'b.date', 'b.invoice_id')
            ->orderByDesc('b.date')
            ->orderByDesc('b.invoice_id')
            ->orderByDesc('b.id')
            ->paginate($perPage)
            ->withQueryString();

        $ids = collect($bills->items())->map(fn ($b) => (int) $b->id)->all();

        return ['bills' => $bills, 'cards' => $this->cards($ids)];
    }

    /** @param list<int> $ids */
    private function cards(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $headers = $this->db->table('tbl_sales as s')
            ->leftJoin('tbl_employees as cb', 'cb.id', '=', 's.closedBy_id')
            ->leftJoin('tbl_customers as cu', 'cu.id', '=', 's.customer_id')
            ->whereIn('s.id', $ids)
            ->select([
                's.id', 's.invoice_id', 's.date', 's.type as salesType', 's.tableName',
                'cu.name as customer', 'cb.name as closedBy', 's.closedTime', 's.closedAt',
                's.subtotal', 's.discountAmount', 's.serviceChargeAmount',
                's.tax1Amount', 's.tax2Amount', 's.tax3Amount',
                's.roundingAmount', 's.deliveryCharge', 's.extraCharge', 's.total',
            ])
            ->get()
            ->keyBy(fn ($h) => (int) $h->id);

        $lines = $this->db->table('tbl_sales_lines as sl')
            ->leftJoin('tbl_items as i', 'i.id', '=', 'sl.item_id')
            ->leftJoin('tbl_categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('tbl_departments as d', 'd.id', '=', 'c.department_id')
            ->leftJoin('tbl_employees as e', 'e.id', '=', 'sl.employee_id')
            ->whereIn('sl.sales_id', $ids)
            ->where('sl.type', 1)
            ->select([
                'sl.id', 'sl.sales_id', 'sl.parent_id', 'sl.idx', 'sl.item_id',
                'sl.description', 'sl.quantity', 'sl.voidQuantity', 'sl.unitPrice', 'sl.discountAmount',
                'sl.created', 'sl.createdAt as station',
                'i.name as item_name', 'c.name as category', 'd.name as department', 'e.name as employee',
            ])
            ->selectRaw('CASE WHEN i.id IS NULL THEN 0 ELSE 1 END AS item_exists')
            ->selectRaw('CASE WHEN i.modifier = 1 THEN 1 ELSE 0 END AS item_modifier')
            ->orderBy('sl.sales_id')
            ->orderBy('sl.idx')
            ->orderBy('sl.id')
            ->get()
            ->groupBy(fn ($l) => (int) $l->sales_id);

        $matched = $this->filters->hasLineFilter() ? $this->matchedLineIds($ids) : null;

        // Keep the page order.
        return collect($ids)
            ->filter(fn ($id) => $headers->has($id))
            ->map(fn ($id) => $this->card($headers->get($id), $lines->get($id, collect())->all(), $matched))
            ->values();
    }

    /** @param array<int, true>|null $matched */
    private function card(object $h, array $lines, ?array $matched): object
    {
        foreach ($lines as $l) {
            // What the line itself recorded comes first; the item master only fills a blank.
            $l->description = trim((string) $l->description) !== '' ? $l->description : $l->item_name;
            $l->item_exists = (bool) $l->item_exists;
            $l->item_modifier = (bool) $l->item_modifier;
        }
        $arranged = BillLines::arrange($lines, $matched);
        $first = $arranged->firstOrdered;

        $tax = (float) $h->tax1Amount + (float) $h->tax2Amount + (float) $h->tax3Amount;

        return (object) [
            'id'            => (int) $h->id,
            'invoice_id'    => $h->invoice_id,
            'date'          => $h->date,
            'salesType'     => $h->salesType,
            'tableName'     => $h->tableName,
            'customer'      => $h->customer,
            'ordered_by'    => $first?->employee,
            'ordered_at'    => $first?->created,
            'order_station' => $first?->station,
            'closed_by'     => $h->closedBy,
            'closed_time'   => $h->closedTime,
            'close_station' => $h->closedAt,
            // Recorded by Quinos: never recomputed from the lines shown.
            'subtotal'      => (float) $h->subtotal,
            'discount'      => (float) $h->discountAmount,
            'service'       => (float) $h->serviceChargeAmount,
            'tax'           => $tax,
            'rounding'      => (float) $h->roundingAmount,
            'delivery'      => (float) $h->deliveryCharge,
            'extra'         => (float) $h->extraCharge,
            'total'         => (float) $h->total,
            // Lines that do not add up to the recorded subtotal (should not happen; shown if it does).
            'lines_difference' => round($arranged->linesSubtotal - (float) $h->subtotal, 2),
            'lines'         => $arranged,
        ];
    }

    /**
     * Bills with at least one ordered item line that passes every filter. Like v_order_all: closed,
     * not voided, line quantity above zero. Unlike it, free modifiers and lines without an item in the
     * master count too.
     */
    private function matching(): Builder
    {
        $f = $this->filters;

        $q = $this->db->table('tbl_sales as s')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->whereBetween('s.date', [$f->start . ' 00:00:00', $f->end . ' 23:59:59'])
            ->whereRaw('s.closed = 1')
            ->whereRaw('s.voidCheck = 0')
            ->where('sl.type', 1)
            ->where('sl.quantity', '>', 0)
            ->when($f->invoice !== '', fn ($q) => $q->where('s.invoice_id', 'like', "%{$f->invoice}%"))
            ->when($f->table !== '', fn ($q) => $q->where('s.tableName', 'like', "%{$f->table}%"));

        return $this->lineFilters($q);
    }

    /** Line-level filters, as the board always applied them (department/category through the item master). */
    private function lineFilters(Builder $q): Builder
    {
        $f = $this->filters;

        if ($f->department !== '' || $f->category !== '') {
            $q->leftJoin('tbl_items as i', 'i.id', '=', 'sl.item_id')
                ->leftJoin('tbl_categories as c', 'c.id', '=', 'i.category_id')
                ->leftJoin('tbl_departments as d', 'd.id', '=', 'c.department_id')
                ->when($f->department !== '', fn ($q) => $q->where('d.name', 'like', "%{$f->department}%"))
                ->when($f->category !== '', fn ($q) => $q->where('c.name', 'like', "%{$f->category}%"));
        }
        if ($f->station !== '') {
            $q->where(fn ($w) => $w->where('sl.createdAt', 'like', "%{$f->station}%")
                ->orWhere('s.closedAt', 'like', "%{$f->station}%"));
        }
        if ($f->q !== '') {
            $q->leftJoin('tbl_employees as e', 'e.id', '=', 'sl.employee_id')
                ->leftJoin('tbl_employees as cb', 'cb.id', '=', 's.closedBy_id')
                ->leftJoin('tbl_customers as cu', 'cu.id', '=', 's.customer_id')
                ->where(fn ($w) => $w->where('sl.description', 'like', "%{$f->q}%")
                    ->orWhere('e.name', 'like', "%{$f->q}%")
                    ->orWhere('cb.name', 'like', "%{$f->q}%")
                    ->orWhere('cu.name', 'like', "%{$f->q}%"));
        }

        return $q;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, true>
     */
    private function matchedLineIds(array $ids): array
    {
        $q = $this->db->table('tbl_sales as s')
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->whereIn('s.id', $ids)
            ->where('sl.type', 1)
            ->selectRaw($this->straight() . 'sl.id');

        return $this->lineFilters($q)->get()
            ->mapWithKeys(fn ($r) => [(int) $r->id => true])
            ->all();
    }

    /**
     * MySQL/MariaDB: join in the order written, bills of the date range first. Otherwise a department,
     * category or search filter lets the optimiser start from the item master and walk every sales line
     * ever recorded for those items (measured 2.4-4.9 s vs 0.08-0.12 s on the local Quinos copy).
     * STRAIGHT_JOIN exists in every MySQL version, 5.0 included. Other drivers (the test stand-in): none.
     */
    private function straight(): string
    {
        return in_array($this->db->getDriverName(), ['mysql', 'mariadb'], true) ? 'STRAIGHT_JOIN ' : '';
    }
}
