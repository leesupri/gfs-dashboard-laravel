<?php

namespace App\Http\Controllers;

use App\Helpers\ExcelExport;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Void reports, following the Quinos Back Office reports
 * (com/quinos/view/report/sales/*.jrxml):
 *
 *  Void Item         – negative-quantity lines on bills that were NOT voided whole
 *  Void Check        – whole bills voided (voidCheck = 1)
 *  Void Check Detail – the same bills, one row per item line
 *  Void Payment      – payment lines voided at the POS (by void time)
 *  Pre Order Void    – items removed before being sent, from tbl_void_orders
 *
 * Every report shares one page (reports/void/index) and one Excel layout:
 * rows are grouped, each group has a subtotal, then a grand total.
 * ?export=csv on any of the routes downloads the Excel file.
 */
class VoidReportController extends Controller
{
    /** route name => [tab label, email-report key] — drives the tabs on the page. */
    public const TABS = [
        'reports.void'            => ['Void Item',         'voidItem'],
        'reports.voidCheck'       => ['Void Check',        'voidCheck'],
        'reports.voidCheckDetail' => ['Void Check Detail', 'voidCheckDetail'],
        'reports.voidPayment'     => ['Void Payment',      'voidPayment'],
        'reports.preOrderVoid'    => ['Pre Order Void',    'preOrderVoid'],
    ];

    /* ─────────────────────────── Void Item ─────────────────────────── */

    public function index(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = $this->sales($from, $to)
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->leftJoin('tbl_employees as e', 'e.id', '=', 'sl.employee_id')
            ->where('sl.quantity', '<', 0)
            ->where('s.voidCheck', 0)
            ->selectRaw("
                sl.description item, s.invoice_id, s.id sales_id, s.tableName,
                sl.quantity qty, sl.quantity * sl.unitPrice amount,
                COALESCE(e.name, NULLIF(sl.employeeName,''), '-') employee,
                COALESCE(sl.voidReason,'') reason, sl.created time
            ")
            ->orderBy('sl.description')
            ->orderBy('employee')
            ->get()
            ->map(fn ($r) => $this->withBill($r));

        return $this->respond($request, 'reports.void', $from, $to, $rows, [
            'description' => 'Items voided from a bill that was still paid — negative-quantity lines on bills that were not voided whole.',
            'columns'     => [
                ['time', 'Time', 'datetime'], ['bill', 'Bill'], ['tableName', 'Table'], ['item', 'Item'],
                ['qty', 'Qty', 'qty'], ['amount', 'Amount', 'money'], ['employee', 'Voided By'], ['reason', 'Reason'],
            ],
            'groupBy'     => ['item' => 'Item', 'employee' => 'Voided By', 'reason' => 'Reason', 'day' => 'Day'],
            'totals'      => ['qty', 'amount'],
            'kpis'        => fn ($rows) => [
                ['Void lines', $rows->count(), 'qty'],
                ['Qty voided', $rows->sum('qty'), 'qty'],
                ['Value voided', $rows->sum('amount'), 'money'],
            ],
        ]);
    }

    /* ─────────────────────────── Void Check ─────────────────────────── */

    public function voidCheck(Request $request)
    {
        [$from, $to] = $this->range($request);

        $rows = $this->sales($from, $to)
            ->leftJoin('tbl_employees as e', 'e.id', '=', 's.closedBy_id')
            ->where('s.voidCheck', 1)
            ->selectRaw("
                s.invoice_id, s.id sales_id, s.type, s.tableName, s.pax,
                s.created, s.closedTime, COALESCE(s.voidReason,'') reason, s.total,
                COALESCE(e.name, NULLIF(s.cashierName,''), '-') employee
            ")
            ->orderBy('s.date')
            ->get()
            ->map(fn ($r) => $this->withBill($r));

        return $this->respond($request, 'reports.voidCheck', $from, $to, $rows, [
            'description' => 'Whole bills that were voided. "Closed by" is the staff member who closed the bill.',
            'columns'     => [
                ['bill', 'Bill'], ['type', 'Type'], ['tableName', 'Table'], ['created', 'Opened', 'datetime'],
                ['closedTime', 'Closed', 'datetime'], ['employee', 'Closed By'], ['reason', 'Reason'], ['total', 'Total', 'money'],
            ],
            'groupBy'     => ['employee' => 'Closed By', 'reason' => 'Reason', 'day' => 'Day', 'none' => 'No grouping'],
            'dayField'    => 'created',
            'totals'      => ['total'],
            'kpis'        => fn ($rows) => [
                ['Voided bills', $rows->count(), 'qty'],
                ['Value voided', $rows->sum('total'), 'money'],
                ['Staff involved', $rows->pluck('employee')->unique()->count(), 'qty'],
            ],
        ]);
    }

    /* ──────────────────────── Void Check Detail ──────────────────────── */

    public function voidCheckDetail(Request $request)
    {
        [$from, $to] = $this->range($request);

        // tbl_items is joined, as in Quinos, so only item lines are listed (no payment/discount lines).
        $rows = $this->sales($from, $to)
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->join('tbl_items as i', 'i.id', '=', 'sl.item_id')
            ->leftJoin('tbl_employees as e', 'e.id', '=', 's.closedBy_id')
            ->where('s.voidCheck', 1)
            ->selectRaw("
                s.id sales_id, s.invoice_id, s.date, s.tableName, s.total billTotal,
                COALESCE(s.voidReason,'') reason, s.closedTime,
                sl.quantity qty, sl.description item, sl.unitPrice price, sl.quantity * sl.unitPrice amount,
                COALESCE(e.name, NULLIF(s.cashierName,''), '-') employee
            ")
            ->orderBy('s.date')
            ->orderBy('sl.id')
            ->get()
            ->map(fn ($r) => $this->withBill($r));

        return $this->respond($request, 'reports.voidCheckDetail', $from, $to, $rows, [
            'description' => 'Every item on the voided bills.',
            'columns'     => [
                ['bill', 'Bill'], ['item', 'Item'], ['qty', 'Qty', 'qty'], ['price', 'Unit Price', 'money'], ['amount', 'Amount', 'money'],
            ],
            'groupBy'     => ['bill' => 'Bill', 'employee' => 'Closed By', 'item' => 'Item'],
            'groupMeta'   => [
                'bill' => fn ($first) => collect([
                    Carbon::parse($first->date)->format('d M Y H:i'), $first->tableName,
                    'closed by ' . $first->employee, $first->reason ?: null,
                    'bill total ' . number_format((float) $first->billTotal, 0, ',', '.'),
                ])->filter()->implode(' · '),
            ],
            'totals'      => ['qty', 'amount'],
            'kpis'        => fn ($rows) => [
                ['Voided bills', $rows->pluck('sales_id')->unique()->count(), 'qty'],
                ['Item lines', $rows->count(), 'qty'],
                ['Value of items', $rows->sum('amount'), 'money'],
            ],
        ]);
    }

    /* ─────────────────────────── Void Payment ─────────────────────────── */

    public function voidPayment(Request $request)
    {
        [$from, $to] = $this->range($request);

        // Filtered by when the payment was voided, not by bill date (as in Quinos).
        // voidTime has no index, so the bill date (indexed via dateIndex) narrows the scan
        // first: a payment can only be voided after its bill was opened, and in practice
        // the same day. A 31-day margin keeps the result identical to the Quinos query.
        $rows = $this->sales($from->copy()->subDays(31), $to)
            ->join('tbl_sales_lines as sl', 'sl.sales_id', '=', 's.id')
            ->where('sl.voidPayment', 1)
            ->whereBetween('sl.voidTime', [$from, $to])
            ->selectRaw("
                s.invoice_id, s.id sales_id, s.tableName, sl.description method, sl.amount,
                COALESCE(NULLIF(sl.voidEmployee,''),'-') employee, sl.voidTime time, sl.created paidAt
            ")
            ->orderBy('employee')
            ->orderBy('sl.voidTime')
            ->get()
            ->map(fn ($r) => $this->withBill($r));

        return $this->respond($request, 'reports.voidPayment', $from, $to, $rows, [
            'description' => 'Payments taken and then voided at the POS, by the time they were voided.',
            'columns'     => [
                ['time', 'Voided At', 'datetime'], ['bill', 'Bill'], ['tableName', 'Table'], ['method', 'Payment'],
                ['paidAt', 'Paid At', 'datetime'], ['employee', 'Voided By'], ['amount', 'Amount', 'money'],
            ],
            'groupBy'     => ['employee' => 'Voided By', 'method' => 'Payment', 'day' => 'Day', 'none' => 'No grouping'],
            'totals'      => ['amount'],
            'kpis'        => fn ($rows) => [
                ['Voided payments', $rows->count(), 'qty'],
                ['Amount voided', $rows->sum('amount'), 'money'],
                ['Bills affected', $rows->pluck('sales_id')->unique()->count(), 'qty'],
            ],
        ]);
    }

    /* ─────────────────────────── Pre Order Void ─────────────────────────── */

    public function preOrderVoid(Request $request)
    {
        [$from, $to] = $this->range($request);

        // A separate log: items removed before the order was sent, never a sales line.
        $rows = $this->db()->table('tbl_void_orders')
            ->whereBetween('date', [$from, $to])
            ->selectRaw("
                date time, quantity qty, description item,
                COALESCE(NULLIF(employee,''),'-') employee, COALESCE(station,'') station,
                invoice_id, (modifier + 0) modifier
            ")
            ->orderBy('description')
            ->orderBy('date')
            ->get()
            ->map(function ($r) {
                $r->bill = $r->invoice_id ? '#' . $r->invoice_id : '';
                $r->item = trim((string) $r->item) !== '' ? $r->item : '(no name)';
                $r->item = $r->modifier ? '+ ' . $r->item : $r->item;
                return $r;
            });

        return $this->respond($request, 'reports.preOrderVoid', $from, $to, $rows, [
            'description' => 'Items removed before the order was sent to the kitchen. "+" marks a modifier.',
            'columns'     => [
                ['time', 'Time', 'datetime'], ['item', 'Item'], ['qty', 'Qty', 'qty'],
                ['employee', 'Employee'], ['station', 'Station'], ['bill', 'Bill'],
            ],
            'groupBy'     => ['item' => 'Item', 'employee' => 'Employee', 'station' => 'Station', 'day' => 'Day'],
            'totals'      => ['qty'],
            'kpis'        => fn ($rows) => [
                ['Void entries', $rows->count(), 'qty'],
                ['Qty voided', $rows->sum('qty'), 'qty'],
                ['Staff involved', $rows->pluck('employee')->unique()->count(), 'qty'],
            ],
        ]);
    }

    /* ─────────────────────────── Shared ─────────────────────────── */

    private function db(): ConnectionInterface
    {
        return DB::connection('reports_mysql');
    }

    /** tbl_sales in the date range. dateIndex (YYYYMM, indexed) narrows the scan, as in Quinos. */
    private function sales(Carbon $from, Carbon $to): Builder
    {
        return $this->db()->table('tbl_sales as s')
            ->whereBetween('s.dateIndex', [(int) $from->format('Ym'), (int) $to->format('Ym')])
            ->whereBetween('s.date', [$from, $to]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request): array
    {
        $start = $request->query('start') ?: now()->toDateString();
        $end   = $request->query('end')   ?: now()->toDateString();
        if ($start > $end) {
            [$start, $end] = [$end, $start];
        }

        return [Carbon::parse($start)->startOfDay(), Carbon::parse($end)->endOfDay()];
    }

    private function withBill(object $r): object
    {
        $r->bill = $r->invoice_id ? '#' . $r->invoice_id : 'Bill ' . $r->sales_id;
        return $r;
    }

    /**
     * Group, total and either render the page or download the Excel.
     *
     * $spec: description, columns [[key, label, fmt?]], groupBy [key => label],
     *        totals [keys], kpis fn(rows), optional dayField and groupMeta [groupKey => fn(firstRow)].
     */
    private function respond(Request $request, string $route, Carbon $from, Carbon $to, Collection $rows, array $spec)
    {
        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $keys = array_column($spec['columns'], 0);
            $rows = $rows->filter(fn ($r) => collect($keys)->contains(
                fn ($k) => isset($r->$k) && is_string($r->$k) && mb_stripos($r->$k, $q) !== false
            ))->values();
        }

        $groupBy = $request->query('group');
        if (!isset($spec['groupBy'][$groupBy])) {
            $groupBy = array_key_first($spec['groupBy']);
        }

        $dayField = $spec['dayField'] ?? 'time';
        $groups = $rows
            ->groupBy(fn ($r) => match ($groupBy) {
                'none'  => '',
                'day'   => Carbon::parse($r->$dayField)->format('Y-m-d'),
                default => (string) ($r->$groupBy ?? '') !== '' ? (string) $r->$groupBy : '—',
            })
            ->when($groupBy !== 'bill', fn ($g) => $g->sortKeys(SORT_NATURAL | SORT_FLAG_CASE))
            ->map(function (Collection $items, $key) use ($spec, $groupBy) {
                $meta = isset($spec['groupMeta'][$groupBy]) ? ($spec['groupMeta'][$groupBy])($items->first()) : null;
                return [
                    'title'  => $groupBy === 'day' ? Carbon::parse($key)->format('D, d M Y') : (string) $key,
                    'meta'   => $meta,
                    'rows'   => $items,
                    'totals' => collect($spec['totals'])->mapWithKeys(fn ($k) => [$k => $items->sum($k)])->all(),
                ];
            })
            ->values();

        // Columns that only repeat the group title are hidden inside the group.
        $columns = array_values(array_filter(
            $spec['columns'],
            fn ($c) => $groupBy === 'none' || $c[0] !== $groupBy
        ));

        $report = [
            'route'       => $route,
            'title'       => self::TABS[$route][0],
            'emailKey'    => self::TABS[$route][1],
            'description' => $spec['description'],
            'columns'     => $columns,
            'groupBy'     => $spec['groupBy'],
            'group'       => $groupBy,
            'groups'      => $groups,
            'totals'      => collect($spec['totals'])->mapWithKeys(fn ($k) => [$k => $rows->sum($k)])->all(),
            'kpis'        => ($spec['kpis'])($rows),
            'count'       => $rows->count(),
        ];

        if ($request->query('export') === 'csv') {
            return $this->excel($report, $from, $to);
        }

        return view('reports.void.index', [
            'report'  => $report,
            'tabs'    => self::TABS,
            'filters' => ['start' => $from->toDateString(), 'end' => $to->toDateString(), 'q' => $q],
        ]);
    }

    private function excel(array $report, Carbon $from, Carbon $to)
    {
        $grouped = $report['group'] !== 'none';
        $groupLabel = $report['groupBy'][$report['group']];
        $columns = $report['columns'];

        $cell = function ($v, ?string $fmt) {
            return match ($fmt) {
                'money'    => (int) round((float) $v),
                'qty'      => round((float) $v, 2) + 0,
                'datetime' => $v ? Carbon::parse($v)->format('d/m/Y H:i') : '',
                default    => (string) ($v ?? ''),
            };
        };
        $totalRow = function (string $label, array $totals) use ($columns, $grouped, $cell) {
            $row = $grouped ? [$label] : [];
            foreach ($columns as $i => $c) {
                $row[] = array_key_exists($c[0], $totals) ? $cell($totals[$c[0]], $c[2] ?? null) : ($i === 0 && !$grouped ? $label : '');
            }
            return $row;
        };

        $out = [];
        foreach ($report['groups'] as $g) {
            foreach ($g['rows'] as $i => $r) {
                $line = $grouped ? [$i === 0 ? $g['title'] : ''] : [];
                foreach ($columns as $c) {
                    $line[] = $cell($r->{$c[0]} ?? null, $c[2] ?? null);
                }
                $out[] = $line;
            }
            if ($grouped && $report['totals']) {
                $out[] = $totalRow('Subtotal ' . $g['title'], $g['totals']);
            }
        }
        if ($out && $report['totals']) {
            $out[] = $totalRow('GRAND TOTAL', $report['totals']);
        }

        $headers = array_merge($grouped ? [$groupLabel] : [], array_map(fn ($c) => $c[1], $columns));
        $slug = strtolower(preg_replace('/\W+/', '_', $report['title']));

        return ExcelExport::download(
            $slug . '_' . $from->format('Ymd') . '_' . $to->format('Ymd') . '.xlsx',
            $report['title'] . ' ' . $from->format('d M Y') . ($from->isSameDay($to) ? '' : ' - ' . $to->format('d M Y')),
            $headers,
            $out,
            period: [$from, $to]
        );
    }
}
