<?php

namespace App\Services\Reports;

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/**
 * The effective payments of a Quinos bill, shared by the Sales list, its payment
 * cards, the XLSX export, the receipt popup and the printed receipt.
 *
 * Verified on the local copy of the Quinos database (185,098 bills, see
 * docs/report-performance.md, "Payments"):
 *  - a payment is a line of the bill (tbl_sales_lines.sales_id = tbl_sales.id) with
 *    type = 3; what it paid is amount - changeAmount (received minus change);
 *  - a voided payment keeps its line with voidPayment = 1 (and Quinos clears its
 *    paymentMethod_id); the cashier usually enters a replacement line, so only the
 *    lines that are not voided count;
 *  - with those rules the payments of 166,342 of the 166,352 invoiced, non-void bills
 *    add up to the bill total; the other 10 really were over- or under-paid.
 *
 * A bill paid with several methods keeps every line, each with its own amount.
 */
final class SalesPayments
{
    /** Bucket of one payment line pl with its method pm (as the Sales page always showed it). */
    public const BUCKET = "CASE WHEN pm.type='CASH' THEN 'CASH'"
        . " WHEN pm.type='CARD' AND pl.description LIKE '%QRIS%' THEN 'QRIS'"
        . " WHEN pm.type='CARD' THEN 'EDC'"
        . " ELSE 'OTHER' END";

    /** What one payment line paid. */
    public const AMOUNT = '(pl.amount - pl.changeAmount)';

    /** Method label of one payment line. */
    public const METHOD = "COALESCE(NULLIF(pl.description,''), pm.type)";

    /** Differences smaller than this (half a cent) count as balanced. */
    private const EPSILON = 0.005;

    /**
     * LEFT JOIN the active payment lines (pl) and their methods (pm) to the bills
     * aliased $bill: a bill without payments keeps one row with pl.id NULL.
     */
    public static function leftJoinActive(Builder $q, string $bill = 's'): Builder
    {
        return $q->leftJoin('tbl_sales_lines as pl', fn (JoinClause $j) => self::activeLine($j->on('pl.sales_id', '=', "$bill.id")))
            ->leftJoin('tbl_payment_methods as pm', 'pm.id', '=', 'pl.paymentMethod_id');
    }

    /**
     * Effective payment lines (pl) of the closed, invoiced bills (s) of [from, to], with
     * their method (pm) and employee (emp): the v_payment_index rows, written out, without
     * cancelled amounts (voided payments and the payments of void checks; Quinos clears
     * their payment method, so the view's join drops them as well). Used by Summary Sales
     * (Payment, Cashier) and the Dashboard payment chart.
     */
    public static function invoicedLines(ConnectionInterface $db, Carbon $from, Carbon $to): Builder
    {
        $q = QuinosSql::billDateBetween($db->table('tbl_sales as s'), 's', $from, $to)
            ->join('tbl_sales_lines as pl', 'pl.sales_id', '=', 's.id')
            ->join('tbl_invoices as inv', 'inv.id', '=', 's.invoice_id')
            ->join('tbl_payment_methods as pm', 'pm.id', '=', 'pl.paymentMethod_id')
            ->join('tbl_employees as emp', 'emp.id', '=', 'pl.employee_id')
            ->where('s.closed', 1)
            ->where(fn ($w) => $w->whereNull('s.voidCheck')->orWhere('s.voidCheck', 0));

        return $q->where(fn ($w) => $w->whereNull('pl.voidPayment')->orWhere('pl.voidPayment', '=', 0));
    }

    /**
     * The payments of one bill (tbl_sales.id), grouped by bucket and method:
     * received (amount), change and amount (= received - change), largest first.
     */
    public static function forBill(ConnectionInterface $db, int $salesId): Collection
    {
        $q = $db->table('tbl_sales_lines as pl')
            ->leftJoin('tbl_payment_methods as pm', 'pm.id', '=', 'pl.paymentMethod_id')
            ->where('pl.sales_id', $salesId);

        return self::activeLine($q)
            ->selectRaw(self::BUCKET . ' AS bucket, ' . self::METHOD . ' AS method,
                ROUND(SUM(pl.amount), 2) AS received,
                ROUND(SUM(pl.changeAmount), 2) AS changeAmount,
                ROUND(SUM' . self::AMOUNT . ', 2) AS amount,
                MIN(pl.id) AS firstLine')
            ->groupBy('bucket', 'method')
            ->orderByDesc('amount')
            ->orderBy('firstLine')
            ->get()
            ->map(function ($p) {
                unset($p->firstLine);
                foreach (['received', 'changeAmount', 'amount'] as $k) {
                    $p->$k = (float) $p->$k;
                }
                return $p;
            });
    }

    /**
     * Paid minus bill total, and what it means: 'balanced', 'outstanding' (paid less
     * than the bill) or 'overpaid' (paid more, e.g. change that was not recorded).
     *
     * @return array{diff: float, status: string}
     */
    public static function balance(float $paid, float $total): array
    {
        $diff = round($paid - $total, 2);

        return [
            'diff' => abs($diff) < self::EPSILON ? 0.0 : $diff,
            'status' => abs($diff) < self::EPSILON ? 'balanced' : ($diff < 0 ? 'outstanding' : 'overpaid'),
        ];
    }

    /** Payment lines (type 3) that were not voided. voidPayment is BIT(1), NULL on old rows. */
    private static function activeLine(Builder $q): Builder
    {
        return $q->where('pl.type', '=', 3)
            ->where(fn ($w) => $w->whereNull('pl.voidPayment')->orWhere('pl.voidPayment', '=', 0));
    }
}
