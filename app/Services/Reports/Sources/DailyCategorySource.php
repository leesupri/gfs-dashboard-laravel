<?php

namespace App\Services\Reports\Sources;

use App\Services\DailyCategoryReport;

/** Daily Category Sales — wraps App\Services\DailyCategoryReport::page(). */
class DailyCategorySource extends DateRangeSource
{
    public function compute(array $params): mixed
    {
        [$from, $to] = $this->bounds($params);

        return DailyCategoryReport::page($from, $to);
    }
}
