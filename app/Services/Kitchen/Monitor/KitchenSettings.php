<?php

namespace App\Services\Kitchen\Monitor;

use App\Models\Kitchen\KitchenSetting;
use App\Models\Kitchen\KitchenSettingChange;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Monitoring and routing settings that a supervisor may change in the portal
 * (phase3-implementation.md, 1 and 4). The default is the config value (config/kitchen.php,
 * env overridable); a system row overrides it, and for the per-station keys a station row
 * overrides the system value. Every change is appended to kitchen_setting_changes and
 * staff_audit_logs. Application database only.
 */
final class KitchenSettings
{
    /**
     * key => [label, config path, min, max, station-overridable, unit, help]
     *
     * @var array<string, array{0: string, 1: string, 2: int, 3: int, 4: bool, 5: string, 6: string}>
     */
    public const DEFINITIONS = [
        'monitor.ack_warning_seconds' => ['Acknowledgement warning after', 'kitchen.monitor.ack.warning_seconds', 30, 3600, true, 's',
            'Time since display eligibility after which a waiting item is shown as Warning.'],
        'monitor.ack_overdue_seconds' => ['Acknowledgement overdue after', 'kitchen.monitor.ack.overdue_seconds', 60, 7200, true, 's',
            'Time since display eligibility after which a waiting item is Overdue and can raise an exception.'],
        'monitor.refresh_seconds' => ['Screen refresh interval', 'kitchen.monitor.refresh_seconds', 3, 60, false, 's',
            'How often monitor screens poll the portal. Polls read the application database only, never Quinos.'],
        'monitor.hidden_refresh_seconds' => ['Refresh while the tab is hidden', 'kitchen.monitor.hidden_refresh_seconds', 15, 600, false, 's',
            'Slower polling while a monitor tab is in the background. A visible tab refreshes at once.'],
        'monitor.acknowledged_visible_minutes' => ['Keep acknowledged items visible for', 'kitchen.monitor.acknowledged_visible_minutes', 1, 240, false, 'min',
            'Acknowledged items stay on the station view this long, then leave the monitor (the record stays in Order Investigation).'],
        'monitor.window_hours' => ['Monitor window', 'kitchen.monitor.window_hours', 1, 48, false, 'h',
            'Kitchen lines first observed within this many hours are shown on the monitor.'],
        'routing.stale_after_seconds' => ['Configuration evidence stale after', 'kitchen.routing.stale_after_seconds', 300, 86400, false, 's',
            'Printer, item and terminal snapshots older than this are reported as stale (CFG_SNAPSHOT_STALE).'],
        'routing.change_window_seconds' => ['Configuration change window', 'kitchen.routing.change_window_seconds', 0, 1800, false, 's',
            'A configuration change this close to a send makes the routing at send time uncertain (TXN_ROUTING_UNCERTAIN).'],
    ];

    /** @var array<string, int>|null scope|id|key => value */
    private ?array $rows = null;

    public static function tablesReady(): bool
    {
        return Schema::connection((string) config('kitchen.app_connection'))->hasTable('kitchen_settings');
    }

    private ?bool $ready = null;

    /** tablesReady(), once per instance (the instance is request-scoped). */
    public function ready(): bool
    {
        return $this->ready ??= self::tablesReady();
    }

    public function get(string $key, ?int $stationId = null): int
    {
        $def = self::DEFINITIONS[$key] ?? throw new InvalidArgumentException("Unknown kitchen setting [$key].");
        $rows = $this->rows();
        if ($stationId !== null && $def[4] && isset($rows["station|{$stationId}|{$key}"])) {
            return $rows["station|{$stationId}|{$key}"];
        }

        return $rows["system|0|{$key}"] ?? (int) config($def[1]);
    }

    /** @return array{value: int, source: string} source: station, system or default */
    public function describe(string $key, ?int $stationId = null): array
    {
        $rows = $this->rows();
        if ($stationId !== null && isset($rows["station|{$stationId}|{$key}"])) {
            return ['value' => $rows["station|{$stationId}|{$key}"], 'source' => 'station'];
        }
        if (isset($rows["system|0|{$key}"])) {
            return ['value' => $rows["system|0|{$key}"], 'source' => 'system'];
        }

        return ['value' => (int) config(self::DEFINITIONS[$key][1]), 'source' => 'default'];
    }

    /** @return array{warning: int, overdue: int} */
    public function thresholds(?int $stationId): array
    {
        return ['warning' => $this->get('monitor.ack_warning_seconds', $stationId), 'overdue' => $this->get('monitor.ack_overdue_seconds', $stationId)];
    }

    /** config('kitchen') with the system settings applied, for the services that take the whole array. */
    public function effectiveConfig(): array
    {
        $cfg = (array) config('kitchen');
        foreach (self::DEFINITIONS as $key => $def) {
            $path = substr($def[1], strlen('kitchen.'));
            data_set($cfg, $path, $this->get($key));
        }

        return $cfg;
    }

    /**
     * Set (or, with $value null, reset to the default) one setting. Refused when the stored
     * row changed since the form was shown ($expectedValue is the value the form displayed).
     */
    public function set(StaffUser $actor, string $key, ?int $value, ?int $stationId, string $reason, ?int $expectedValue): void
    {
        $def = self::DEFINITIONS[$key] ?? throw new InvalidArgumentException("Unknown kitchen setting [$key].");
        if ($stationId !== null && ! $def[4]) {
            throw new InvalidArgumentException("{$def[0]} cannot be set per station.");
        }
        if ($value !== null && ($value < $def[2] || $value > $def[3])) {
            throw new InvalidArgumentException("{$def[0]} must be between {$def[2]} and {$def[3]} {$def[5]}.");
        }
        $scope = $stationId === null ? 'system' : 'station';
        $scopeId = $stationId ?? 0;
        $now = Carbon::now()->format('Y-m-d H:i:s');

        try {
            $this->write($actor, $key, $value, $scope, $scopeId, $reason, $expectedValue, $now, $def, $stationId);
        } finally {
            $this->rows = null;   // a refused change must not leave its value in memory
        }
    }

    private function write(StaffUser $actor, string $key, ?int $value, string $scope, int $scopeId, string $reason, ?int $expectedValue, string $now, array $def, ?int $stationId): void
    {
        DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($actor, $key, $value, $scope, $scopeId, $reason, $expectedValue, $now, $def, $stationId) {
            $row = KitchenSetting::query()->where(['scope' => $scope, 'scope_id' => $scopeId, 'key' => $key])->lockForUpdate()->first();
            $current = $this->describe($key, $stationId)['value'];
            if ($expectedValue !== null && $current !== $expectedValue) {
                throw new StaleSetting("{$def[0]} was changed by someone else (now {$current} {$def[5]}). Review it and try again.");
            }
            $old = $row?->value;
            if ($value === null) {
                if ($row === null) {
                    return;
                }
                $row->delete();
            } elseif ($row === null) {
                KitchenSetting::query()->create(['scope' => $scope, 'scope_id' => $scopeId, 'key' => $key, 'value' => (string) $value, 'updated_by' => $actor->id]);
            } elseif ((string) $row->value === (string) $value) {
                return;
            } else {
                $row->forceFill(['value' => (string) $value, 'version' => $row->version + 1, 'updated_by' => $actor->id])->save();
            }
            $this->validatePair($stationId);
            KitchenSettingChange::query()->create(['scope' => $scope, 'scope_id' => $scopeId, 'key' => $key, 'old_value' => $old,
                'new_value' => $value === null ? null : (string) $value, 'reason' => mb_substr($reason, 0, 255), 'actor_id' => $actor->id, 'created_at' => $now]);
            StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_setting.change',
                'description' => mb_substr(sprintf('%s%s: %s → %s (%s)', $key, $stationId ? " (station #{$stationId})" : '',
                    $old ?? 'default', $value ?? 'default', $reason), 0, 500)]);
        });
    }

    /** Warning must stay below overdue after a change. */
    private function validatePair(?int $stationId): void
    {
        $this->rows = null;
        $stations = $stationId !== null ? [$stationId] : array_values(array_unique(array_map(
            static fn (string $k) => (int) explode('|', $k)[1], array_filter(array_keys($this->rows()), static fn (string $k) => str_starts_with($k, 'station|')))));
        foreach ([null, ...$stations] as $sid) {
            $t = $this->thresholds($sid);
            if ($t['warning'] >= $t['overdue']) {
                throw new InvalidArgumentException("The warning threshold ({$t['warning']} s) must be below the overdue threshold ({$t['overdue']} s)"
                    . ($sid === null ? '.' : " for station #{$sid}."));
            }
        }
    }

    /** @return array<string, int> */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        if (! $this->ready()) {
            return $this->rows = [];
        }
        $this->rows = [];
        foreach (KitchenSetting::query()->get(['scope', 'scope_id', 'key', 'value']) as $r) {
            $this->rows["{$r->scope}|{$r->scope_id}|{$r->key}"] = (int) $r->value;
        }

        return $this->rows;
    }
}
