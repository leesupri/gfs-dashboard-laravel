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
        'monitor.operating_mode' => ['Station operating mode', 'kitchen.monitor.operating_mode', 1, 3, true, '1-3',
            '1 Observation only: records are collected and investigated, no staff interaction and no acknowledgement, preparation, collection or Expo alerts. '
            . '2 Acknowledgement only: staff acknowledge incoming orders. 3 Full workflow: acknowledge, prepare, ready and service tracking. '
            . 'Missing kitchen records and routing findings are investigated in every mode. New work records the mode in force when it is created.'],
        'monitor.track_preparation' => ['Track preparation (Preparing, Ready)', 'kitchen.monitor.track_preparation', 0, 1, true, '0/1',
            '1: staff start preparation and mark items ready. 0: acknowledgement only (Phase 3 behaviour). A change applies to new work only: each item keeps the mode it was created with.'],
        'monitor.prep_warning_seconds' => ['Preparation warning after', 'kitchen.monitor.prep.warning_seconds', 0, 14400, true, 's',
            'Time since preparation start after which an item is shown as taking long. 0 = no threshold (none is assumed without an approved standard).'],
        'monitor.prep_overdue_seconds' => ['Preparation overdue after', 'kitchen.monitor.prep.overdue_seconds', 0, 14400, true, 's',
            'Time since preparation start after which an item is overdue and can raise WF_PREP_OVERDUE. 0 = no threshold.'],
        'monitor.cancel_ack_overdue_seconds' => ['Cancellation notice unconfirmed after', 'kitchen.monitor.cancel_ack_overdue_seconds', 30, 3600, true, 's',
            'A cancellation that reached a station after work began must be confirmed there; unconfirmed after this long raises WF_CANCEL_NOTICE_UNACKNOWLEDGED.'],
        'monitor.ready_visible_minutes' => ['Keep ready orders visible for', 'kitchen.monitor.ready_visible_minutes', 1, 240, false, 'min',
            'Ready orders stay on the station view this long, then move to the station history (nothing is deleted).'],
        'monitor.screen_receipts' => ['Screen receipts', 'kitchen.monitor.screen_receipts', 0, 1, false, '0/1',
            '1: station screens record the first time they received each item (one stored receipt per item). Not staff acknowledgement, not proof of printing.'],
        'monitor.cause_window_minutes' => ['Group station alerts within', 'kitchen.monitor.cause_window_minutes', 1, 240, false, 'min',
            'Overdue orders at one station within this many minutes of each other (rolling) are grouped under MONITOR_CAUSE.'],
        // Phase 6A: Expo coordination. Recorded on each work item at creation: a change applies to new work only.
        'expo.release_independently' => ['Expo: release this station\'s items independently', 'kitchen.expo.release_independently', 0, 1, true, '0/1',
            '1: items prepared only at this station are released on their own (for example beverages). 0: released together with the rest of the send. Applies to new work only.'],
        'expo.ack_completes_station' => ['Expo: acknowledgement completes this station', 'kitchen.expo.ack_completes_station', 0, 1, true, '0/1',
            'Acknowledgement-only stations: 1 = acknowledgement completes the station\'s responsibility (never shown as food readiness). 0 = Expo lists the line as "check at the pass". Applies to new work only.'],
        'expo.display_boundary_minutes' => ['Expo: historical display boundary', 'kitchen.expo.display_boundary_minutes', 15, 1440, false, 'min',
            'Groups last changed (ready, acknowledged) before this boundary leave the main Expo board and are listed under Outstanding, never hidden. Leaving the board is not collection or service.'],
        'expo.cancelled_visible_minutes' => ['Expo: keep fully cancelled groups visible for', 'kitchen.expo.cancelled_visible_minutes', 1, 240, false, 'min',
            'Groups whose every line was cancelled or excluded stay on the board this long after the cancellation was seen (nothing is deleted).'],
        'expo.collection_waiting_minutes' => ['Expo: "Waiting for collection" after (proposed)', 'kitchen.expo.collection_waiting_minutes', 1, 240, false, 'min',
            'Visual only: a ready group is shown as waiting for collection after this long. Proposed value; collection itself is not recorded before Phase 6B and no exception is raised.'],
        'expo.collection_overdue_minutes' => ['Expo: "Collection overdue" after (proposed)', 'kitchen.expo.collection_overdue_minutes', 1, 480, false, 'min',
            'Visual only: a ready group is shown as collection overdue after this long. Proposed value; no exception is raised until collection tracking and thresholds are approved.'],
        'expo.closed_bill_check' => ['Expo: report closed bills with open kitchen work', 'kitchen.expo.closed_bill_check', 0, 1, false, '0/1',
            '1: record an informational EXPO_COORDINATION_INCOMPLETE finding when Quinos shows a bill closed (beyond the grace period) while kitchen work of a send is still open. 0 (default): off, because guests who pay before the food is ready would raise it on every order. Never marks anything ready, collected or served.'],
        'expo.closed_bill_grace_minutes' => ['Expo: closed-bill grace period', 'kitchen.expo.closed_bill_grace_minutes', 0, 240, false, 'min',
            'A closed bill with open kitchen work is only reported after it has been seen closed this long (only used when the closed-bill check is on).'],
        // Phase 6B: collection, runner and serving (phase6b-implementation.md). The workflow is recorded on each work item at creation.
        'service.workflow' => ['Service: workflow for this station\'s items', 'kitchen.service.workflow', 1, 3, true, '1-3',
            '1 = full service (collected at the pass, then served). 2 = direct service (served straight from the station, with explicit direct-service confirmation). 3 = takeaway (collected, then handed over). An item at several stations is direct or takeaway only when every station says so; otherwise full service. Applies to new work only.'],
        'service.release_partial_groups' => ['Service: allow collecting ready items of a partly ready order', 'kitchen.service.release_partial_groups', 0, 1, true, '0/1',
            'Station only (explicit configuration): 1 at a station lets its ready items, and ready portions, be collected before the rest of the order when every station preparing the item is set to 1. 0 (default): released together, collected only when the whole order is ready. Never cancelled, unconfirmed or unresolved work.'],
        'service.collected_visible_minutes' => ['Service: keep fully collected orders on the Expo board for', 'kitchen.service.collected_visible_minutes', 1, 240, false, 'min',
            'A group whose every portion was collected or served stays on the Expo board this long, then leaves it (the record stays in Order Investigation and the runner history).'],
        'service.delivery_waiting_minutes' => ['Service: "Awaiting delivery" after', 'kitchen.service.delivery_waiting_minutes', 1, 240, false, 'min',
            'Visual only: collected portions not yet served are highlighted after this long (5 min, approved 2026-12-23). No exception is raised from it.'],
        'service.delivery_overdue_minutes' => ['Service: "Delivery overdue" after', 'kitchen.service.delivery_overdue_minutes', 1, 480, false, 'min',
            'Visual only: collected portions not yet served are shown as delivery overdue after this long (10 min, approved 2026-12-23). No exception is raised from it.'],
        'service.collection_exception_minutes' => ['Service: raise "ready awaiting collection" after', 'kitchen.service.collection_exception_minutes', 0, 480, false, 'min',
            '0 (default) = off. Raises SERVICE_AWAITING_COLLECTION for portions ready this long and not collected. Off until the business approves a threshold.'],
        'service.delivery_exception_minutes' => ['Service: raise "collected awaiting service" after', 'kitchen.service.delivery_exception_minutes', 0, 480, false, 'min',
            '0 (default) = off. Raises SERVICE_AWAITING_DELIVERY for portions collected this long and not served. Off until the business approves a threshold.'],
        'routing.stale_after_seconds' => ['Configuration evidence stale after', 'kitchen.routing.stale_after_seconds', 300, 86400, false, 's',
            'Printer, item and terminal snapshots older than this are reported as stale (CFG_SNAPSHOT_STALE).'],
        'routing.change_window_seconds' => ['Configuration change window', 'kitchen.routing.change_window_seconds', 0, 1800, false, 's',
            'A configuration change this close to a send makes the routing at send time uncertain (TXN_ROUTING_UNCERTAIN).'],
        'routing.terminal_cache_seconds' => ['Terminal configuration caching window', 'kitchen.routing.terminal_cache_seconds', 0, 172800, false, 's',
            'After an observed routing change, POS terminals may keep the previous routing until restarted. For this long the previous routing is a candidate: kitchen records that follow it are not routing errors, and a line it would not route is a possible (not confirmed) missing record. 0 = off.'],
    ];

    /** Settings that exist only per station (explicit configuration): no system-wide value can be saved. */
    public const STATION_ONLY = ['service.release_partial_groups'];

    /**
     * Phase 6C.2B: settings kept for stored rows and compatibility but no longer offered on the settings page.
     * monitor.track_preparation is superseded by monitor.operating_mode (a stored 0 reads as acknowledgement only,
     * 1 as full workflow, wherever no operating mode is set at the same scope).
     */
    public const LEGACY = ['monitor.track_preparation'];

    /** @var array<string, int>|null scope|id|key => value */
    private ?array $rows = null;

    private ?SettingsWriteLock $lock = null;

    private function lock(): SettingsWriteLock
    {
        return $this->lock ??= app(SettingsWriteLock::class);
    }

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
        if ($key === 'monitor.operating_mode') {
            return $this->describeOperatingMode($stationId);
        }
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

    /** @return array{warning: int, overdue: int} preparation thresholds from preparation start; 0 = none */
    public function prepThresholds(?int $stationId): array
    {
        return ['warning' => $this->get('monitor.prep_warning_seconds', $stationId), 'overdue' => $this->get('monitor.prep_overdue_seconds', $stationId)];
    }

    public const MODE_OBSERVATION = 1;

    public const MODE_ACKNOWLEDGEMENT = 2;

    public const MODE_FULL = 3;

    /** Phase 6C.2G: the operating mode names shown to staff (as on Monitor Settings). */
    public const MODE_LABELS = [self::MODE_OBSERVATION => 'Observation only', self::MODE_ACKNOWLEDGEMENT => 'Acknowledgement only', self::MODE_FULL => 'Full preparation workflow'];

    /**
     * Phase 6C.2B: the station's operating mode (1 observation only, 2 acknowledgement only, 3 full workflow).
     * An explicit operating mode (station, then system) wins. Before this phase the only choice was
     * monitor.track_preparation: a station or system row of it still counts as an explicit activation
     * (0 = acknowledgement only, 1 = full workflow). With neither, the configured default applies, which is
     * observation only: a newly configured station never raises workflow alerts until it is switched on.
     */
    public function operatingMode(?int $stationId): int
    {
        $rows = $this->rows();
        foreach ($stationId !== null ? ["station|{$stationId}|", 'system|0|'] : ['system|0|'] as $scope) {
            if (isset($rows[$scope . 'monitor.operating_mode'])) {
                return max(1, min(3, $rows[$scope . 'monitor.operating_mode']));
            }
            if (isset($rows[$scope . 'monitor.track_preparation'])) {
                return $rows[$scope . 'monitor.track_preparation'] === 1 ? self::MODE_FULL : self::MODE_ACKNOWLEDGEMENT;
            }
        }

        return max(1, min(3, (int) config('kitchen.monitor.operating_mode', self::MODE_OBSERVATION)));
    }

    /** @return array{value: int, source: string} where the operating mode comes from: station, system, legacy (track_preparation) or default */
    public function describeOperatingMode(?int $stationId): array
    {
        $rows = $this->rows();
        foreach ($stationId !== null ? ['station' => "station|{$stationId}|", 'system' => 'system|0|'] : ['system' => 'system|0|'] as $src => $scope) {
            if (isset($rows[$scope . 'monitor.operating_mode'])) {
                return ['value' => $this->operatingMode($stationId), 'source' => $src];
            }
            if (isset($rows[$scope . 'monitor.track_preparation'])) {
                return ['value' => $this->operatingMode($stationId), 'source' => 'legacy_' . $src];
            }
        }

        return ['value' => $this->operatingMode($stationId), 'source' => 'default'];
    }

    /** The work item workflow mode a station gives new work (WorkItem::MODE_*). */
    public function workflowMode(?int $stationId): string
    {
        return match ($this->operatingMode($stationId)) {
            self::MODE_FULL => \App\Models\Kitchen\WorkItem::MODE_PREPARATION,
            self::MODE_ACKNOWLEDGEMENT => \App\Models\Kitchen\WorkItem::MODE_ACKNOWLEDGEMENT,
            default => \App\Models\Kitchen\WorkItem::MODE_OBSERVATION,
        };
    }

    public function tracksPreparation(?int $stationId): bool
    {
        return $this->operatingMode($stationId) === self::MODE_FULL;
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
        if ($stationId === null && $value !== null && in_array($key, self::STATION_ONLY, true)) {
            throw new InvalidArgumentException("{$def[0]} is set per station only (explicit configuration), never system-wide.");
        }
        if ($value !== null && ($value < $def[2] || $value > $def[3])) {
            throw new InvalidArgumentException("{$def[0]} must be between {$def[2]} and {$def[3]} {$def[5]}.");
        }
        $scope = $stationId === null ? 'system' : 'station';
        $scopeId = $stationId ?? 0;
        $now = Carbon::now()->format('Y-m-d H:i:s');

        // One change at a time (SettingsWriteLock): taken before the transaction, released on the same connection after it.
        $db = DB::connection((string) config('kitchen.app_connection'));
        if (! $this->lock()->acquire($db)) {
            throw new SettingBusy("Another change to {$def[0]} is being saved. Review it and try again.");
        }
        try {
            $this->write($actor, $key, $value, $scope, $scopeId, $reason, $expectedValue, $now, $def, $stationId);
        } finally {
            $this->rows = null;   // a refused change must not leave its value in memory
            $this->lock()->release($db);
        }
    }

    private function write(StaffUser $actor, string $key, ?int $value, string $scope, int $scopeId, string $reason, ?int $expectedValue, string $now, array $def, ?int $stationId): void
    {
        $db = DB::connection((string) config('kitchen.app_connection'));
        $db->transaction(function () use ($db, $actor, $key, $value, $scope, $scopeId, $reason, $expectedValue, $now, $def, $stationId) {
            if (! $this->lock()->holds($db)) {   // e.g. the connection was re-opened after the lock was taken
                throw new SettingBusy("Another change to {$def[0]} is being saved. Review it and try again.");
            }
            $row = KitchenSetting::query()->where(['scope' => $scope, 'scope_id' => $scopeId, 'key' => $key])->lockForUpdate()->first();
            $this->rows = null;   // judge the change against the stored values, never a copy read before the lock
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
            $p = $this->prepThresholds($sid);
            if ($p['warning'] > 0 && $p['overdue'] > 0 && $p['warning'] >= $p['overdue']) {
                throw new InvalidArgumentException("The preparation warning ({$p['warning']} s) must be below the preparation overdue threshold ({$p['overdue']} s)"
                    . ($sid === null ? '.' : " for station #{$sid}."));
            }
        }
    }

    /**
     * Phase 6C.2G: forget the rows read so far, so the next read takes the stored values. The collector calls it at the
     * start of every cycle: within a cycle every service shares one snapshot, and a change saved by staff (another
     * process) takes effect by the next cycle instead of when the long-running collector process exits.
     */
    public function refresh(): void
    {
        $this->rows = null;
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
