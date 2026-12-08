<?php

namespace Tests\Support;

use App\Services\Reports\Sources\DailyItemCountSource;

/** Daily Item Count with the real key/filter handling but canned figures (no Quinos). */
class FakeItemCountSource extends DailyItemCountSource
{
    public static array $computed = [];

    public function compute(array $params): mixed
    {
        self::$computed[] = $params;
        $rows = collect([(object) ['category' => 'Dairy', 'item_name' => 'Fresh Milk', 'sales_qty' => 3, 'nosales_qty' => 1, 'total_qty' => 4]]);

        return [
            'rows' => $rows, 'categories' => collect(['Dairy', 'Bakery']),
            'totalSales' => 3, 'totalNoSales' => 1, 'totalAll' => 4, 'itemCount' => 1,
        ];
    }
}
