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
 * The workflow comes from settings recorded on each station work item at creation (service.workflow),
 * or from an explicit order-type mapping (config kitchen.service.order_type_modes, empty by default).
 * No station name, kind, category or order type is assumed. When an item is at several stations it is
 * direct (or takeaway) only when every preparing station says so; any disagreement means full service,
 * the workflow with the most recorded steps. Once an item has a service record, its workflow is fixed
 * on that record and never changes, whatever the settings become.
 */
final class ServicePolicy
{
    public const SETTING_MODES = [1 => ServiceLine::MODE_FULL, 2 => ServiceLine::MODE_DIRECT, 3 => ServiceLine::MODE_TAKEAWAY];

    public const LABELS = [ServiceLine::MODE_FULL => 'Full service', ServiceLine::MODE_DIRECT => 'Direct service', ServiceLine::MODE_TAKEAWAY => 'Takeaway'];

    public static function modeOfSetting(int $value): string
    {
        return self::SETTING_MODES[$value] ?? ServiceLine::MODE_FULL;
    }

    /**
     * @param list<array{mode: ?string, station_key: int}> $requirements the item's counted preparing requirements
     * @param callable(int): string $current the station's workflow now (for work created before 6B: "not recorded")
     * @return array{mode: string, basis: string}
     */
    public static function resolve(array $requirements, ?string $orderType, callable $current): array
    {
        $map = (array) config('kitchen.service.order_type_modes', []);
        $type = trim((string) $orderType);
        if ($type !== '') {
            foreach ($map as $name => $mode) {
                if (mb_strtolower(trim((string) $name)) === mb_strtolower($type) && in_array($mode, ServiceLine::MODES, true)) {
                    return ['mode' => $mode, 'basis' => 'order_type'];
                }
            }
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
