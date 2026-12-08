<?php

namespace App\Services\Reports\Sources;

use App\Services\ActivityLogReport;
use Carbon\CarbonImmutable;

/**
 * Activity Log — wraps App\Services\ActivityLogReport::page().
 * Each filter combination and each page (100 rows) is its own entry.
 */
class ActivityLogSource extends DateRangeSource
{
    public function normalize(array $input): array
    {
        // Same rule as Laravel's Paginator::resolveCurrentPage(): a positive integer, else 1.
        $page = filter_var($input['page'] ?? 1, FILTER_VALIDATE_INT);

        return parent::normalize($input) + [
            'q'        => trim((string) ($input['q'] ?? '')),
            'employee' => trim((string) ($input['employee'] ?? '')),
            'invoice'  => trim((string) ($input['invoice'] ?? '')),
            'page'     => $page !== false && $page >= 1 ? $page : 1,
        ];
    }

    public function paramsForDate(CarbonImmutable $date): array
    {
        return parent::paramsForDate($date) + ['q' => '', 'employee' => '', 'invoice' => '', 'page' => 1];
    }

    public function compute(array $params): mixed
    {
        [$from, $to] = $this->bounds($params);

        return ActivityLogReport::page($from, $to, $params['q'], $params['employee'], $params['invoice'], $params['page']);
    }
}
