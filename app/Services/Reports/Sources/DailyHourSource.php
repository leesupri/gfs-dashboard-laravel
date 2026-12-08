<?php

namespace App\Services\Reports\Sources;

use App\Services\DailyHourReport;

/** Daily Hour Sales — wraps App\Services\DailyHourReport::page(). */
class DailyHourSource extends DateRangeSource
{
    public function compute(array $params): mixed
    {
        [$from, $to] = $this->bounds($params);

        return DailyHourReport::page($from, $to);
    }
}
