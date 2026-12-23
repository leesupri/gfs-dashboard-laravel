<?php

namespace App\Services\Kitchen\Service;

use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\WorkItem;

/**
 * Which service workflow a logical item follows (phase6b-implementation.md, section 3).
 *
 *  A. full      Ready → Collected → Served
 *  B. direct    Ready → Served, with explicit direct-service evidence (no collection step)
 *  C. takeaway  Ready → Collected → Handed over
 *
 * Full service is the default. Direct service and takeaway need explicit configuration: the station
 * setting recorded on each work item at creation (service.workflow), or an order-type mapping
 * (config kitchen.service.order_type_modes, EMPTY by default) whose keys are verified Quinos order
 * types: compared EXACTLY with the type Quinos recorded on the order (trimmed, case-sensitive, never
 * a partial or fuzzy match), so "Take Away" does not match "TAKE AWAY". kitchen:check lists mapped
 * types never seen in collected orders as not verified. No station name, kind, category or order
 * type is assumed. When an item is at several stations it is
 * direct (or takeaway) only when every preparing station says so; any disagreement means full service,
 * the workflow with the most recorded steps. Once an item has a service record, its workflow is fixed
 * on that record and never changes, whatever the settings become.
 */
final class ServicePolicy
{
    public const SETTING_MODES = [1 => ServiceLine::MODE_FULL, 2 => ServiceLine::MODE_DIRECT, 3 => ServiceLine::MODE_TAKEAWAY];

    public const LABELS = [ServiceLine::MODE_FULL => 'Full service', ServiceLine::MODE_DIRECT => 'Direct service', ServiceLine::MODE_TAKEAWAY => 'Takeaway'];

    /**
     * The configured order-type mapping, cleaned: exact (trimmed) Quinos order type => a known mode. Invalid entries are
     * dropped (kitchen:check reports them), never guessed.
     *
     * @return array<string, string>
     */
    public static function orderTypeModes(): array
    {
        $out = [];
        foreach ((array) config('kitchen.service.order_type_modes', []) as $name => $mode) {
            $name = trim((string) $name);
            if ($name !== '' && is_string($mode) && in_array($mode, ServiceLine::MODES, true)) {
                $out[$name] = $mode;
            }
        }

        return $out;
    }

    /** Alias kept for the ledger: the verification against Quinos is the exact comparison with the order's own recorded type. */
    public static function verifiedOrderTypeModes(): array
    {
        return self::orderTypeModes();
    }

    public static function modeOfSetting(int $value): string
    {
        return self::SETTING_MODES[$value] ?? ServiceLine::MODE_FULL;
    }

    /**
     * @param list<array{mode: ?string, station_key: int}> $requirements the item's counted preparing requirements
     * @param callable(int): string $current the station's workflow now (for work created before 6B: "not recorded")
     * @return array{mode: string, basis: string}
     */
    public static function resolve(array $requirements, ?string $orderType, callable $current, ?array $orderTypeModes = null): array
    {
        $map = $orderTypeModes ?? self::orderTypeModes();
        $type = trim((string) $orderType);
        if ($type !== '' && isset($map[$type])) {
            return ['mode' => $map[$type], 'basis' => 'order_type'];
        }
        $modes = [];
        $recorded = true;
        foreach ($requirements as $r) {
            if ($r['station_key'] <= WorkItem::UNASSIGNED) {
                continue;
            }
            if (in_array($r['mode'], ServiceLine::MODES, true)) {
                $modes[] = $r['mode'];
            } else {
                $recorded = false;
                $modes[] = $current((int) $r['station_key']);
            }
        }
        $modes = array_values(array_unique($modes));
        if (count($modes) === 1) {
            return ['mode' => $modes[0], 'basis' => $recorded ? 'recorded_at_creation' : 'current_settings_not_recorded'];
        }

        return ['mode' => ServiceLine::MODE_FULL, 'basis' => $modes === [] ? 'default' : 'stations_disagree_full'];
    }
}
