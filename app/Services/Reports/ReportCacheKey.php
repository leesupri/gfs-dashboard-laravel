<?php

namespace App\Services\Reports;

/**
 * Deterministic cache keys: report, calculation version, schema version, data-access
 * scope, timezone and every normalised parameter. Parameter values are hashed, so
 * no raw filter value appears in a key.
 *
 *   gfs:report:v1:summary-sales:c1:3f2a…(40 hex)
 */
class ReportCacheKey
{
    public function __construct(
        private string $prefix,
        private int $schemaVersion,
        private string $timezone,
    ) {
    }

    public function make(ReportCachePolicy $policy, array $params, ?int $staffId = null): string
    {
        return $this->reportPrefix($policy) . substr($this->hash($policy, $params, $staffId), 0, 40);
    }

    /** Prefix shared by every entry of one report (used for counting and pruning). */
    public function reportPrefix(ReportCachePolicy $policy): string
    {
        return "{$this->prefix}:v{$this->schemaVersion}:{$policy->key}:c{$policy->calcVersion}:";
    }

    /** Short identifier of a filter scope, safe to store in run history. */
    public function scopeId(ReportCachePolicy $policy, array $params, ?int $staffId = null): string
    {
        return substr($this->hash($policy, $params, $staffId), 0, 16);
    }

    public function statsKey(string $reportKey, string $day, string $counter): string
    {
        return "{$this->prefix}:v{$this->schemaVersion}:stats:{$day}:{$reportKey}:{$counter}";
    }

    public function globalWarmLock(): string
    {
        return "{$this->prefix}:warm:global";
    }

    /**
     * Companion records stored next to a data entry (same key + suffix). Anything that counts,
     * lists or limits data entries must exclude these.
     *   :fail      last refresh failure        :meta     size/params index (budget, entry list)
     *   :running   calculation in progress     :lock     per-key calculation lock
     *   :cooldown  manual refresh cooldown     :skiplog  throttles "skipped" history rows
     */
    public const AUX_SUFFIXES = [':fail', ':meta', ':running', ':lock', ':cooldown', ':skiplog'];

    public function isDataKey(string $key): bool
    {
        foreach (self::AUX_SUFFIXES as $s) {
            if (str_ends_with($key, $s)) {
                return false;
            }
        }
        return str_starts_with($key, "{$this->prefix}:v{$this->schemaVersion}:") && !str_contains($key, ':stats:');
    }

    /** "gfs:report:" — every record of the report cache starts with this. */
    public function rootPrefix(): string
    {
        return "{$this->prefix}:";
    }

    /** "gfs:report:v1:" — every entry of the current schema starts with this. */
    public function schemaPrefix(): string
    {
        return "{$this->prefix}:v{$this->schemaVersion}:";
    }

    /** Background calculation slots, shared by every container. Heavy: one slot. */
    public function slot(string $weight, int $n = 1): string
    {
        return match ($weight) {
            'heavy'  => "{$this->prefix}:slot:heavy",
            'global' => "{$this->prefix}:slot:global:{$n}",
            'fg'     => "{$this->prefix}:slot:fg:{$n}",
            default  => "{$this->prefix}:slot:light:{$n}",
        };
    }

    /** Serialises budget checks with their writes, so concurrent writers cannot overshoot. */
    public function budgetLock(): string
    {
        return "{$this->prefix}:budget";
    }

    public function healthKey(string $name): string
    {
        return "{$this->prefix}:health:{$name}";
    }

    private function hash(ReportCachePolicy $policy, array $params, ?int $staffId): string
    {
        ksort($params);
        array_walk_recursive($params, function (&$v) {
            $v = is_bool($v) ? (int) $v : (is_scalar($v) || $v === null ? $v : (string) $v);
        });

        return hash('sha256', json_encode([
            'report' => $policy->key,
            'calc'   => $policy->calcVersion,
            'schema' => $this->schemaVersion,
            // "global" reports return the same data to everyone allowed to open them
            // (route permission is checked before the cache). "staff" scopes per user.
            'scope'  => $policy->scope === 'staff' ? 'staff:' . (int) $staffId : 'global',
            'tz'     => $this->timezone,
            'params' => $params,
        ], JSON_UNESCAPED_SLASHES));
    }
}
