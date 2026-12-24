<?php

namespace App\Services\Kitchen\Analytics;

use App\Services\Kitchen\Monitor\KitchenSettings;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Schema;

/**
 * The acknowledgement thresholds IN FORCE at a moment, per station (Phase 6C.2 acceptance refinement 3): the same
 * operational thresholds as the Live Monitor (KitchenSettings: a station value overrides the system value, which
 * overrides the configured default, 120 s warning and 300 s overdue), rebuilt for a past moment from the append-only
 * setting history (kitchen_setting_changes). A station's CURRENT value is never applied to a period before it was set.
 *
 * Rebuilding one stored value at time t:
 *  - the last change at or before t gives its new value (null = no stored value: the next level applies);
 *  - with no change before t, the value before the first later change is that change's old value;
 *  - with no change at all, the value stored now (none: the next level applies).
 * The configured defaults are read from the CURRENT configuration: a change of the environment default is not
 * recorded anywhere, so the defaults are labelled as such (basis 'default'). Without the settings tables the defaults
 * are a labelled reference target (basis 'reference').
 *
 * Read once per request (two small tables), no query per requirement.
 */
final class AckThresholds
{
    public const KEYS = ['warning' => 'monitor.ack_warning_seconds', 'overdue' => 'monitor.ack_overdue_seconds'];

    /** @var array<string, list<array{0: int, 1: ?int, 2: ?int}>> "scope|id|key" => [time, old, new] ascending */
    private array $changes = [];

    /** @var array<string, int> "scope|id|key" => the value stored now */
    private array $stored = [];

    /** @var array<string, int> warning/overdue => configured default */
    private array $defaults;

    private bool $history;

    /** @var array<string, array{warning: int, overdue: int, basis: string}> "station|segment" => thresholds */
    private array $memo = [];

    /**
     * Phase 6D: station => the ascending times at which any value that station's thresholds rest on changed (its own and
     * the system's, both keys). Between two such times the thresholds cannot differ, so the memo holds one entry per
     * station and interval (a handful) instead of one per distinct moment (was up to 50,000 entries, ~23 MB per request).
     *
     * @var array<int, list<int>>
     */
    private array $bounds = [];

    public function __construct(?Connection $db = null, ?array $defaults = null)
    {
        $this->defaults = $defaults ?? ['warning' => (int) config('kitchen.monitor.ack.warning_seconds', 120), 'overdue' => (int) config('kitchen.monitor.ack.overdue_seconds', 300)];
        $db ??= \Illuminate\Support\Facades\DB::connection((string) config('kitchen.app_connection'));
        $this->history = Schema::connection($db->getName())->hasTable('kitchen_setting_changes') && KitchenSettings::tablesReady();
        if (! $this->history) {
            return;
        }
        foreach ($db->table('kitchen_setting_changes')->whereIn('key', array_values(self::KEYS))->orderBy('created_at')->orderBy('id')
            ->get(['scope', 'scope_id', 'key', 'old_value', 'new_value', 'created_at']) as $c) {
            $this->changes["{$c->scope}|{$c->scope_id}|{$c->key}"][] = [(int) strtotime((string) $c->created_at),
                $c->old_value === null ? null : (int) $c->old_value, $c->new_value === null ? null : (int) $c->new_value];
        }
        foreach ($db->table('kitchen_settings')->whereIn('key', array_values(self::KEYS))->get(['scope', 'scope_id', 'key', 'value']) as $r) {
            $this->stored["{$r->scope}|{$r->scope_id}|{$r->key}"] = (int) $r->value;
        }
    }

    /** Whether the thresholds come from the recorded setting history (false: a labelled reference target). */
    public function fromHistory(): bool
    {
        return $this->history;
    }

    /**
     * The thresholds in force at a station at Unix time $at. basis: station (a station value), system (a system
     * value), default (the configured default), reference (no settings tables: a reference target, not evidence).
     *
     * @return array{warning: int, overdue: int, basis: string}
     */
    public function at(int $station, int $at): array
    {
        $key = $station . '|' . $this->segment($station, $at);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $out = ['basis' => 'default'];
        $rank = ['default' => 0, 'system' => 1, 'station' => 2];
        foreach (self::KEYS as $name => $setting) {
            $value = null;
            $basis = $this->history ? 'default' : 'reference';
            if ($this->history && $station > 0 && ($v = $this->valueAt("station|{$station}|{$setting}", $at)) !== null) {
                [$value, $basis] = [$v, 'station'];
            } elseif ($this->history && ($v = $this->valueAt("system|0|{$setting}", $at)) !== null) {
                [$value, $basis] = [$v, 'system'];
            }
            $out[$name] = $value ?? $this->defaults[$name];
            if ($basis === 'reference' || ($rank[$basis] ?? 0) > ($rank[$out['basis']] ?? 0)) {
                $out['basis'] = $basis;
            }
        }
        return $this->memo[$key] = ['warning' => $out['warning'], 'overdue' => $out['overdue'], 'basis' => $out['basis']];
    }

    /**
     * The interval of $at between the change times of the station's values: the number of those times at or before
     * $at (valueAt() applies a change from its own time on). Equal segments give equal thresholds.
     */
    private function segment(int $station, int $at): int
    {
        if (! $this->history) {
            return 0;
        }
        if (! isset($this->bounds[$station])) {
            $times = [];
            foreach (self::KEYS as $setting) {
                foreach ([...($station > 0 ? ($this->changes["station|{$station}|{$setting}"] ?? []) : []), ...($this->changes["system|0|{$setting}"] ?? [])] as [$t]) {
                    $times[$t] = true;
                }
            }
            $times = array_keys($times);
            sort($times);
            $this->bounds[$station] = $times;
        }
        $b = $this->bounds[$station];
        [$lo, $hi] = [0, count($b)];
        while ($lo < $hi) {   // first index whose time is after $at
            $mid = intdiv($lo + $hi, 2);
            if ($b[$mid] <= $at) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }

    /** The value of one stored setting at $at, or null when none was stored then. */
    private function valueAt(string $k, int $at): ?int
    {
        $list = $this->changes[$k] ?? null;
        if ($list === null) {
            return $this->stored[$k] ?? null;
        }
        $value = $list[0][1];   // before the first change: its old value
        foreach ($list as [$t, , $new]) {
            if ($t > $at) {
                break;
            }
            $value = $new;
        }

        return $value;
    }

    /**
     * What the thresholds rest on, for the page: the defaults, whether history was used, and every recorded change of
     * the two thresholds with its time (station ids; names are added by the page).
     *
     * @param list<int>|null $stations only these stations' changes (null: all)
     * @return array{defaults: array{warning: int, overdue: int}, history: bool, changes: list<array{scope: string, station: int, key: string, at: string, old: ?int, new: ?int}>}
     */
    public function describe(?array $stations = null): array
    {
        $changes = [];
        foreach ($this->changes as $k => $list) {
            [$scope, $id, $setting] = explode('|', $k, 3);
            if ($scope === 'station' && $stations !== null && ! in_array((int) $id, $stations, true)) {
                continue;
            }
            foreach ($list as [$t, $old, $new]) {
                $changes[] = ['scope' => $scope, 'station' => (int) $id, 'key' => array_search($setting, self::KEYS, true), 'at' => date('Y-m-d H:i:s', $t), 'old' => $old, 'new' => $new];
            }
        }
        usort($changes, static fn ($a, $b) => [$a['at'], $a['station']] <=> [$b['at'], $b['station']]);

        return ['defaults' => $this->defaults, 'history' => $this->history, 'changes' => $changes];
    }
}
