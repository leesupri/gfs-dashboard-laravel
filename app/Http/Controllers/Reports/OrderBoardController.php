<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Services\Reports\OrderBoard\OrderBoardFilters;
use App\Services\Reports\OrderBoard\OrderBoardReport;
use Illuminate\Http\Request;

class OrderBoardController extends Controller
{
    /** Bills per page: each bill is a card with its own table, so pages stay small. */
    private const PER_PAGE_OPTIONS = [10, 20, 50];
    private const PER_PAGE_DEFAULT = 20;

    public function index(Request $request)
    {
        $filters = OrderBoardFilters::fromRequest($request);
        $perPage = in_array((int) $request->query('per_page'), self::PER_PAGE_OPTIONS, true)
            ? (int) $request->query('per_page')
            : self::PER_PAGE_DEFAULT;

        // Bills (closed, not voided) with recorded totals; item lines with their modifiers.
        ['bills' => $bills, 'cards' => $byBill] = (new OrderBoardReport($filters))->page($perPage);

        return view('reports.order_board.index', [
            'title'      => 'Order Board',
            'active'     => 'reports-order-board',
            'byBill'     => $byBill,
            'bills'      => $bills,
            'perPage'    => $perPage,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'start'      => $filters->start,
            'end'        => $filters->end,
            'invoice'    => $filters->invoice,
            'table'      => $filters->table,
            'station'    => $filters->station,
            'department' => $filters->department,
            'category'   => $filters->category,
            'q'          => $filters->q,
        ]);
    }
}
