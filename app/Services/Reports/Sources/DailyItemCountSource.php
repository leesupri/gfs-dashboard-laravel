<?php

namespace App\Services\Reports\Sources;

use App\Services\DailyItemCountReport;
use Carbon\CarbonImmutable;

/**
 * Daily Item Count — wraps App\Services\DailyItemCountReport::page().
 * The category and search filters change the result, so they are part of the key
 * (trimmed exactly as the controller trims them).
 */
class DailyItemCountSource extends DateRangeSource
{
    public function normalize(array $input): array
    {
        return parent::normalize($input) + [
            'category' => trim((string) ($input['category'] ?? '')),
            'search'   => trim((string) ($input['search'] ?? '')),
        ];
    }

    public function paramsForDate(CarbonImmutable $date): array
    {
        return parent::paramsForDate($date) + ['category' => '', 'search' => ''];
    }

    public function compute(array $params): mixed
    {
        [$from, $to] = $this->bounds($params);

        return DailyItemCountReport::page($from, $to, $params['category'], $params['search']);
    }
}
