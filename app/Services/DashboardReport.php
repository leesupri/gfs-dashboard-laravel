<?php

namespace App\Services;

use App\Services\Reports\QuinosSql;
use App\Services\Reports\SalesPayments;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard overview figures, shared by the page and the report cache warmer.
 *
 * v1.1.3 (docs/report-performance.md, "Dashboard"): same figures, read faster.
 *  - Department, Category and Top Products read v_order_index three times, about
 *    4.6 s each whatever the period. They now come from one read of the same rows,
 *    written out on the base tables and totalled per department, category and item
 *    name in SQL; the three lists are sums of those rows, grouped by name the way
 *    MySQL's GROUP BY did (letter case and trailing spaces ignored).
 *  - Payments read v_payment_index by date; now the same rows written out, with the
 *    verified payment rules (SalesPayments::invoicedLines).
 *  - The bill queries (cards, daily, hourly, outlets) were already quick and indexed
 *    by dateIndex; they are unchanged.
 */
class DashboardReport
{
    /**
     * Items sold by weight (unit "Gram": cheese, cold cuts) are rung up in grams, in packs of
     * 250 g. Top Products counts them in packs, so 1 000 g is 4, not 1 000 (v1.1.4).
     */
    public const GRAMS_PER_PACK = 250;

    private ConnectionInterface $db;

    public function __construct(private Carbon $from, private Carbon $to)
    {
        $this->db = DB::connection('reports_mysql');
    }

    public static function forRange(Carbon $from, Carbon $to): self
    {
        return new self($from, $to);
    }

    /** Every dataset the dashboard view needs (except the raw start/end strings). */
    public function all(): array
    {
        $from   = $this->from;
        $to     = $this->to;
        $diFrom = (int) $from->format('Ym');
        $diTo   = (int) $to->format('Ym');

        $salesBase = $this->db->table('tbl_sales')
            ->where('closed', 1)->where('voidCheck', 0)->whereNotNull('invoice_id')
            ->whereBetween('dateIndex', [$diFrom, $diTo])
            ->whereBetween('date', [$from, $to]);

        $kpi         = $this->kpi($salesBase);
        // Whole calendar days. Carbon 3's diffInDays() is fractional, and $to is end-of-day,
        // so the raw diff was 1.9999… for two days ("2.9999999999884 days").
        $days        = max(1, (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1);
        $dateRange   = $this->dailyTrend($salesBase, $from, $days);
        $hourlySales = $this->hourlySales($salesBase);
        $items       = $this->itemTotals();
        $byDept      = $this->byDept($items);
        $byCategory  = $this->byCategory($items);
        $topProducts = $this->topProducts($items);
        $topRevenue  = $this->topProducts($items, 'total');
        $paymentRows = $this->payments();
        $outletRows  = $this->outlets($salesBase);

        return compact(
            'kpi', 'dateRange', 'days',
            'byDept', 'byCategory', 'topProducts', 'topRevenue',
            'hourlySales', 'paymentRows', 'outletRows'
        );
    }

    /**
     * Sales / Day card (v1.1.4): Total Sales over the calendar days of the period, both ends
     * included, counted up to today. A one-day period divides by 1 (it showed "—" before). Today
     * counts as a day although it is still trading (`partial`). Days after today have no sales
     * yet and are left out, so a period that has not started has 0 days and no average.
     *
     * @return array{value: float|null, days: int, partial: bool}
     */
    public static function salesPerDay(float $total, Carbon $from, Carbon $to, Carbon $today): array
    {
        $first = $from->copy()->startOfDay();
        $last  = $to->copy()->startOfDay()->min($today->copy()->startOfDay());
        $days  = $last->lt($first) ? 0 : (int) $first->diffInDays($last) + 1;

        return [
            'value'   => $days > 0 ? $total / $days : null,
            'days'    => $days,
            'partial' => $days > 0 && $to->copy()->startOfDay()->gte($today->copy()->startOfDay()),
        ];
    }

    /**
     * Hourly Sales chart (v1.1.4): the hours from the first to the last hour with sales, empty
     * hours in between kept. Hours are a 24-hour circle: the window starts after the longest run
     * of hours without sales, so trading past midnight (a late close) is shown after 23:00 instead
     * of stretching the chart over the whole day. Uses the hourlySales rows as they are (cached
     * data of v1.1.3 included); no hour with sales is ever left out. No sales at all: all 24 hours.
     *
     * @param  iterable<array{label: string, trx: int, total: float}>  $hours  the 24 hourlySales rows, 00:00 first
     */
    public static function activeHours(iterable $hours): Collection
    {
        $hours  = collect($hours)->values();
        $active = $hours->map(fn ($h) => (int) $h['trx'] > 0 || (float) $h['total'] != 0.0)->all();
        $n      = count($active);
        if ($n === 0 || ! in_array(true, $active, true)) {
            return $hours;
        }

        // The longest run of empty hours, going round the clock; the first such run on a tie.
        [$bestStart, $bestLen] = [0, 0];
        for ($i = 0; $i < $n; $i++) {
            if ($active[$i] || ! $active[($i - 1 + $n) % $n]) {
                continue;                            // not the first empty hour of a run
            }
            $len = 0;
            while ($len < $n && ! $active[($i + $len) % $n]) {
                $len++;
            }
            if ($len > $bestLen) {
                [$bestStart, $bestLen] = [$i, $len];
            }
        }

        $first = ($bestStart + $bestLen) % $n;      // first hour with sales after the gap

        return collect(range(0, $n - $bestLen - 1))->map(fn ($k) => $hours[($first + $k) % $n]);
    }

    private function kpi($base)
    {
        return (clone $base)->selectRaw("
            COUNT(*)                                       AS trx,
            COALESCE(SUM(subtotal), 0)                     AS grossSales,
            COALESCE(SUM(discountAmount), 0)               AS discount,
            COALESCE(SUM(subtotal - discountAmount), 0)    AS netSales,
            COALESCE(SUM(total), 0)                        AS total,
            COALESCE(AVG(total), 0)                        AS avgTicket,
            COALESCE(SUM(pax), 0)                          AS totalPax,
            COALESCE(SUM(total) / NULLIF(SUM(pax), 0), 0) AS avgPerPax
        ")->first();
    }

    private function dailyTrend($base, Carbon $from, int $days)
    {
        $raw = (clone $base)
            ->selectRaw("DATE(date) AS day, COUNT(*) AS trx, COALESCE(SUM(total),0) AS total")
            ->groupBy('day')->orderBy('day')->get()->keyBy('day');

        $range = collect();
        for ($i = 0; $i < $days; $i++) {
            $d = $from->copy()->addDays($i)->toDateString();
            $range->push([
                'label' => Carbon::parse($d)->format('d M'),
                'trx'   => (int)   ($raw[$d]->trx   ?? 0),
                'total' => (float) ($raw[$d]->total  ?? 0),
            ]);
        }
        return $range;
    }

    private function hourlySales($base)
    {
        $raw = (clone $base)
            ->selectRaw("HOUR(closedTime) AS hr, COUNT(*) AS trx, COALESCE(SUM(total),0) AS total")
            ->groupBy('hr')->orderBy('hr')->get()->keyBy('hr');

        return collect(range(0, 23))->map(fn($h) => [
            'label' => str_pad($h, 2, '0', STR_PAD_LEFT) . ':00',
            'trx'   => (int)   ($raw[$h]->trx   ?? 0),
            'total' => (float) ($raw[$h]->total  ?? 0),
        ]);
    }

    /**
     * The period's v_order_index rows, totalled per department, category and item name
     * (one read for the three item charts). qty = quantity - voidQuantity,
     * total = qty x unitPrice (before discount), as the view's columns gave them.
     * `modifier` (v1.1.4): 1 for items Quinos flags as a modifier (tbl_items.modifier), kept
     * apart so Top Products can leave them out while departments and categories keep them.
     * `weighed` (v1.1.4): 1 for items whose unit is grams (tbl_items.uom "Gram" or "gr"), whose
     * quantity Top Products counts in packs (GRAMS_PER_PACK).
     */
    private function itemTotals(): Collection
    {
        $qty = QuinosSql::ORDER_QTY;

        return QuinosSql::orderIndexLines($this->db, $this->from, $this->to)
            ->selectRaw(QuinosSql::straight($this->db) . "
                dept.name                       AS department,
                cat.name                        AS category,
                sl.description                  AS description,
                SUM($qty)                       AS qty,
                SUM($qty * sl.unitPrice)        AS total,
                CASE WHEN item.modifier = 1 THEN 1 ELSE 0 END AS modifier,
                CASE WHEN LOWER(TRIM(item.uom)) IN ('gram', 'gr') THEN 1 ELSE 0 END AS weighed
            ")
            ->groupBy('dept.name', 'cat.name', 'sl.description', 'modifier', 'weighed')
            ->get();
    }

    /** Revenue per department, largest first: COALESCE(NULLIF(department,''),'OTHER'). */
    private function byDept(Collection $items): Collection
    {
        return $this->sumBy($items, fn ($r) => self::orOther($r->department), 'total');
    }

    /** The 10 largest categories by revenue: COALESCE(NULLIF(category,''),'OTHER'). */
    private function byCategory(Collection $items): Collection
    {
        return $this->sumBy($items, fn ($r) => self::orOther($r->category), 'total')->take(10)->values();
    }

    /**
     * The 10 items sold most by item name, ranked by quantity ('qty', the Top Products chart)
     * or by revenue ('total', its Revenue view, v1.1.3). Left out: empty names and, since
     * v1.1.4, modifiers (toppings, "no sugar", cooking notes: tbl_items.modifier), which are
     * sold with an item rather than on their own. Set-menu components are not modifiers and
     * stay. Items sold by weight count in packs of GRAMS_PER_PACK grams (v1.1.4), not grams.
     * Both rankings are sums of the same item rows, so an item's quantity and revenue are the
     * same in either list.
     */
    private function topProducts(Collection $items, string $by = 'qty'): Collection
    {
        $named = $items->filter(fn ($r) => (int) $r->modifier === 0
            && $r->description !== null && rtrim($r->description, ' ') !== '')
            ->map(fn ($r) => (int) $r->weighed === 1
                ? (object) ['description' => $r->description, 'qty' => (float) $r->qty / self::GRAMS_PER_PACK, 'total' => $r->total]
                : $r);

        return $this->sumBy($named, fn ($r) => $r->description, $by, qtyFirst: true)->take(10)->values();
    }

    /**
     * Sum item rows per name, grouped as MySQL's GROUP BY on that name did (letter case
     * and trailing spaces ignored; the label is the first spelling met), sorted by
     * $order descending and then by name, so equal values keep one order.
     */
    private function sumBy(Collection $items, callable $name, string $order, bool $qtyFirst = false): Collection
    {
        $groups = [];
        foreach ($items as $r) {
            $label = $name($r);
            $key = QuinosSql::nameKey($label);
            $g = $groups[$key] ??= ['name' => $label, 'total' => 0.0, 'qty' => 0.0];
            $g['total'] += (float) $r->total;
            $g['qty']   += (float) $r->qty;
            $groups[$key] = $g;
        }
        uksort($groups, fn ($a, $b) => ($groups[$b][$order] <=> $groups[$a][$order]) ?: strcmp($a, $b));

        // Same fields, in the same order, as the v1.1.2 rows.
        return collect($groups)->values()->map(fn ($g) => (object) ($qtyFirst
            ? ['name' => $g['name'], 'qty' => $g['qty'], 'total' => $g['total']]
            : ['name' => $g['name'], 'total' => $g['total'], 'qty' => $g['qty']]));
    }

    private static function orOther(?string $name): string
    {
        return $name === null || rtrim($name, ' ') === '' ? 'OTHER' : $name;
    }

    /** Payment lines and amount (received - change) per bucket, largest first. */
    private function payments(): Collection
    {
        $bucket = SalesPayments::BUCKET;

        return SalesPayments::invoicedLines($this->db, $this->from, $this->to)
            ->selectRaw(QuinosSql::straight($this->db) . "{$bucket} AS bucket, COUNT(*) AS trx, COALESCE(SUM" . SalesPayments::AMOUNT . ',0) AS total')
            ->groupBy('bucket')
            ->orderByDesc('total')
            ->get();
    }

    private function outlets($base)
    {
        $case = "CASE
            WHEN tableName LIKE 'HALL%'   THEN 'HALL'
            WHEN tableName LIKE 'Balkon%' THEN 'BALKON'
            WHEN tableName LIKE 'VIP%'    THEN 'VIP'
            ELSE 'OTHER' END";

        $sub = (clone $base)->selectRaw("{$case} AS outlet, total");

        return $this->db->query()
            ->fromSub($sub, 'x')
            ->selectRaw("outlet, COUNT(*) AS trx, COALESCE(SUM(total),0) AS total")
            ->groupBy('outlet')->orderByDesc('total')->get();
    }
}
