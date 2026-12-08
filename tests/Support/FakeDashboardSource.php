<?php

namespace Tests\Support;

use App\Services\Reports\Sources\DateRangeSource;

/** Stand-in for the Dashboard figures, so HTTP tests never need the Quinos database. */
class FakeDashboardSource extends DateRangeSource
{
    public static int $calls = 0;

    public function compute(array $params): mixed
    {
        self::$calls++;

        return [
            'kpi' => (object) [
                'trx' => 12, 'grossSales' => 1500000, 'discount' => 0, 'netSales' => 1500000,
                'total' => 1650000, 'avgTicket' => 137500, 'totalPax' => 20, 'avgPerPax' => 82500,
            ],
            'dateRange'   => collect([['label' => '31 Oct', 'trx' => 12, 'total' => 1650000.0]]),
            'days'        => 1,
            'hourlySales' => collect(range(0, 23))->map(fn ($h) => ['label' => sprintf('%02d:00', $h), 'trx' => 0, 'total' => 0.0]),
            'byDept'      => collect(),
            'byCategory'  => collect(),
            'topProducts' => collect(),
            'paymentRows' => collect(),
            'outletRows'  => collect(),
        ];
    }
}
