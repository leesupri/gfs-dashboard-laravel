<?php

namespace App\Services\Reports\Contracts;

use Carbon\CarbonImmutable;

/**
 * A report whose calculated data may be cached by the Smart Report Cache.
 *
 * Implementations wrap an existing, read-only report calculation; they never
 * contain their own copy of the report's queries. Register them in
 * config/report_cache.php — unregistered reports are never cached.
 */
interface CacheableReport
{
    /**
     * Turn raw request input into the canonical parameters that fully determine
     * the result. Every value that can change the result must be included.
     */
    public function normalize(array $input): array;

    /** Run the existing report calculation for normalised parameters. Read-only. */
    public function compute(array $params): mixed;

    /** Normalised parameters for one business date (used by scheduled warming). */
    public function paramsForDate(CarbonImmutable $date): array;

    /** First and last business date covered by the parameters, as Y-m-d strings. */
    public function dateRange(array $params): array;
}
