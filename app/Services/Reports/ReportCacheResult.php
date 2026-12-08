<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;

/**
 * Report data plus where it came from, for the page's cache-status line.
 *
 * state:
 *   live      calculated now, caching off for this report (original behaviour)
 *   computed  calculated now and stored (cache was empty or past its stale limit)
 *   fresh     served from cache, within the refresh interval
 *   stale     served from cache past the refresh interval (within the stale limit);
 *             a background refresh has been started
 *   failed    served from cache after the last refresh failed (within the stale limit)
 */
final class ReportCacheResult
{
    public function __construct(
        public readonly mixed $data,
        public readonly string $state,
        public readonly ?ReportCachePolicy $policy = null,
        public readonly array $params = [],
        public readonly ?CarbonImmutable $computedAt = null,
        public readonly ?int $freshSeconds = null,
        public readonly ?int $maxStaleSeconds = null,
        public readonly ?array $failure = null,
        public readonly bool $refreshing = false,
    ) {
    }

    public function fromCache(): bool
    {
        return in_array($this->state, ['fresh', 'stale', 'failed'], true);
    }

    public function isCached(): bool
    {
        return $this->state !== 'live';
    }

    public function freshUntil(): ?CarbonImmutable
    {
        return $this->computedAt?->addSeconds((int) $this->freshSeconds);
    }

    /** View data for <x-report-cache-status>. Null when caching is off (nothing shown). */
    public function meta(): ?array
    {
        if (!$this->isCached() || !$this->policy) {
            return null;
        }

        return [
            'report'     => $this->policy->key,
            'state'      => $this->state,
            'computedAt' => $this->computedAt,
            'interval'   => $this->freshSeconds,
            'refreshing' => $this->refreshing,
            'failure'    => $this->failure,
            'params'     => $this->params,
        ];
    }
}
