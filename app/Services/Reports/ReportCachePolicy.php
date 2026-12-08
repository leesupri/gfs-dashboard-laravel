<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Cache policy of one registered report (read from config/report_cache.php). */
final class ReportCachePolicy
{
    public const STRATEGIES = ['live', 'scheduled', 'on-demand', 'snapshot', 'disabled'];
    public const WEIGHTS    = ['light', 'heavy'];

    // Safe bounds for any configured duration (seconds).
    private const MIN_FRESH     = 60;
    private const MAX_FRESH     = 86400;
    private const MAX_MAX_STALE = 172800;

    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $route,
        public readonly string $permission,
        public readonly string $source,
        public readonly string $strategy,
        public readonly bool $enabled,
        public readonly int $calcVersion,
        public readonly string $scope,
        public readonly string $weight,
        public readonly int $priority,
        public readonly array $current,
        public readonly array $history,
        public readonly array $warm,
    ) {
    }

    public static function fromConfig(string $key, array $c): self
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,58}$/', $key)) {
            throw new InvalidArgumentException("Invalid report cache key [$key].");
        }
        foreach (['name', 'route', 'permission', 'source'] as $field) {
            if (empty($c[$field]) || !is_string($c[$field])) {
                throw new InvalidArgumentException("Report cache [$key] is missing [$field].");
            }
        }
        $strategy = $c['strategy'] ?? 'on-demand';
        $weight   = $c['weight'] ?? 'heavy';
        if (!in_array($strategy, self::STRATEGIES, true) || !in_array($weight, self::WEIGHTS, true)) {
            throw new InvalidArgumentException("Report cache [$key] has an invalid strategy or weight.");
        }
        $scope = $c['scope'] ?? 'global';
        if (!in_array($scope, ['global', 'staff'], true)) {
            throw new InvalidArgumentException("Report cache [$key] has an invalid scope.");
        }

        return new self(
            key: $key,
            name: $c['name'],
            route: $c['route'],
            permission: $c['permission'],
            source: $c['source'],
            strategy: $strategy,
            // live / snapshot / disabled reports are never served from this cache
            enabled: (bool) ($c['enabled'] ?? false) && in_array($strategy, ['scheduled', 'on-demand'], true),
            calcVersion: max(1, (int) ($c['calc_version'] ?? 1)),
            scope: $scope,
            weight: $weight,
            priority: (int) ($c['priority'] ?? 100),
            current: self::window($c['current'] ?? [], 600, 1800),
            history: self::window($c['history'] ?? [], 21600, 86400),
            warm: [
                'enabled'  => (bool) ($c['warm']['enabled'] ?? false),
                'interval' => max(300, min(86400, (int) ($c['warm']['interval'] ?? 900))),
                'targets'  => array_values(array_intersect($c['warm']['targets'] ?? ['today'], ['today', 'yesterday'])),
            ],
        );
    }

    private static function window(array $w, int $fresh, int $stale): array
    {
        return [
            'fresh'     => max(self::MIN_FRESH, min(self::MAX_FRESH, (int) ($w['fresh'] ?? $fresh))),
            'max_stale' => max(0, min(self::MAX_MAX_STALE, (int) ($w['max_stale'] ?? $stale))),
        ];
    }

    /**
     * Freshness window for these parameters: "current" when the range reaches the
     * current business date (figures still changing), otherwise "history".
     *
     * @return array{class: string, fresh: int, max_stale: int}
     */
    public function windowFor(array $dateRange, CarbonImmutable $today): array
    {
        $isCurrent = ($dateRange[1] ?? '') >= $today->toDateString();

        return ['class' => $isCurrent ? 'current' : 'history'] + ($isCurrent ? $this->current : $this->history);
    }
}
