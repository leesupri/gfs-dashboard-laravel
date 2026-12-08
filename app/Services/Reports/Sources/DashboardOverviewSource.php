<?php

namespace App\Services\Reports\Sources;

use App\Services\DashboardReport;

/** Dashboard overview — wraps App\Services\DashboardReport. */
class DashboardOverviewSource extends DateRangeSource
{
    public function compute(array $params): mixed
    {
        [$from, $to] = $this->bounds($params);

        return DashboardReport::forRange($from, $to)->all();
    }
}
