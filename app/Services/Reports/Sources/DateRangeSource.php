<?php

namespace App\Services\Reports\Sources;

use App\Services\Reports\Contracts\CacheableReport;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/**
 * Base for reports whose only inputs are a start and end business date.
 * Input is parsed the same way the existing controllers parse it (Carbon::parse,
 * whole days), so the cached result is the one the page would have calculated.
 */
abstract class DateRangeSource implements CacheableReport
{
    /** @param array{from: \Carbon\CarbonInterface|string, to: \Carbon\CarbonInterface|string} $input */
    public function normalize(array $input): array
    {
        return [
            'from' => Carbon::parse($input['from'])->toDateString(),
            'to'   => Carbon::parse($input['to'])->toDateString(),
        ];
    }

    public function paramsForDate(CarbonImmutable $date): array
    {
        return ['from' => $date->toDateString(), 'to' => $date->toDateString()];
    }

    public function dateRange(array $params): array
    {
        return [$params['from'], $params['to']];
    }

    /** [from start-of-day, to end-of-day], exactly as the controllers build them. */
    protected function bounds(array $params): array
    {
        return [
            Carbon::parse($params['from'])->startOfDay(),
            Carbon::parse($params['to'])->endOfDay(),
        ];
    }
}
