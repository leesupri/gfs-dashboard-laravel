<?php

namespace App\Services\Reports;

use App\Services\Reports\Contracts\CacheableReport;
use InvalidArgumentException;

/**
 * Explicit list of reports approved for caching (config/report_cache.php "reports").
 * Only these keys are accepted anywhere — commands, routes and the scheduler never
 * run arbitrary classes, routes or SQL.
 */
class ReportCacheRegistry
{
    /** @var array<string, ReportCachePolicy> */
    private array $policies = [];

    public function __construct(array $reports)
    {
        foreach ($reports as $key => $config) {
            $policy = ReportCachePolicy::fromConfig((string) $key, (array) $config);
            if (!is_subclass_of($policy->source, CacheableReport::class)) {
                throw new InvalidArgumentException("Report cache [$key] source must implement CacheableReport.");
            }
            $this->policies[$policy->key] = $policy;
        }
        uasort($this->policies, fn ($a, $b) => $a->priority <=> $b->priority);
    }

    /** @return array<string, ReportCachePolicy> in priority order */
    public function all(): array
    {
        return $this->policies;
    }

    public function has(string $key): bool
    {
        return isset($this->policies[$key]);
    }

    public function get(string $key): ReportCachePolicy
    {
        return $this->policies[$key] ?? throw new InvalidArgumentException("Report [$key] is not registered for caching.");
    }

    public function source(string $key): CacheableReport
    {
        return app($this->get($key)->source);
    }
}
