<?php

namespace App\Services\Reports\Sources;

use App\Services\SummarySalesReport;

/** Summary Sales — wraps App\Services\SummarySalesReport::all() (page sections). */
class SummarySalesSource extends DateRangeSource
{
    public function compute(array $params): mixed
    {
        [$from, $to] = $this->bounds($params);

        return SummarySalesReport::forRange($from, $to)->all();
    }
}
