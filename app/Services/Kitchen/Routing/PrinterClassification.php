<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\KitchenSetting;
use App\Models\Kitchen\KitchenSettingChange;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\StaleSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Phase 6C.2B: a portal-side classification of a Quinos printer (phase6c2b-implementation.md, B).
 *
 * A printer classified LEGACY is one the kitchen no longer works from (for example a station printer kept in Quinos
 * after the kitchen was reorganised). Quinos still writes kitchen records for it while its Kitchen Display flag is on,
 * so nothing about it is assumed or changed in Quinos; the classification only changes how the portal treats records
 * that name it and no current station:
 *
 *  - they create no station work and do not count as "no station determined" (the Expo is not held back by them);
 *  - configuration integrity reports CFG_LEGACY_PRINTER_ROUTED (information) instead of ROUTING_UNMAPPED_PRINTER;
 *  - missing kitchen records are still investigated (the routing still says a kitchen record should exist).
 *
 * An applied station assignment always wins: a legacy printer mapped to a station is treated by that assignment.
 * Never inferred from a printer's name, its active flag or its use: an inactive printer is not a legacy printer.
 *
 * Stored as kitchen_settings rows (scope 'printer', scope_id = Quinos printer id), audited in kitchen_setting_changes
 * and the staff audit log like any other kitchen setting. No migration.
 */
final class PrinterClassification
{
    public const SCOPE = 'printer';

    public const KEY = 'routing.printer_class';

    public const LEGACY = 1;

    public const LABELS = [self::LEGACY => 'Legacy printer (no current station)'];

    /** Seconds a read is reused inside one long-running process (a scheduler or collector loop). */
    private const CACHE_SECONDS = 30;

    /**
     * printer id => class, reused only by the same application instance (one request, one test, one command) and
     * for at most CACHE_SECONDS, so a classification saved elsewhere is never ignored for long.
     *
     * @var \WeakMap<object, array{at: int, data: array<int, int>}>|null
     */
    private static ?\WeakMap $cache = null;

    /** @return array<int, true> legacy printer ids */
    public static function legacyIds(): array
    {
        return array_map(static fn () => true, array_filter(self::all(), static fn (int $c) => $c === self::LEGACY));
    }

    public static function isLegacy(int $printerId): bool
    {
        return (self::all()[$printerId] ?? null) === self::LEGACY;
    }

    /** @return array<int, int> */
    public static function all(): array
    {
        $app = app();
        self::$cache ??= new \WeakMap();
        $hit = self::$cache[$app] ?? null;
        if ($hit !== null && Carbon::now()->getTimestamp() - $hit['at'] < self::CACHE_SECONDS) {
            return $hit['data'];
        }
        $data = ! KitchenSettings::tablesReady() ? [] : KitchenSetting::query()->where('scope', self::SCOPE)->where('key', self::KEY)
            ->pluck('value', 'scope_id')->mapWithKeys(fn ($v, $id) => [(int) $id => (int) $v])->all();
        self::$cache[$app] = ['at' => Carbon::now()->getTimestamp(), 'data' => $data];

        return $data;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * Classify (LEGACY) or clear (null) one printer. Refused when the stored classification changed since the
     * form was shown ($expected: the class the form displayed, 0 for none).
     */
    public function set(StaffUser $actor, int $printerId, ?int $class, string $reason, ?int $expected): void
    {
        if ($class !== null && ! isset(self::LABELS[$class])) {
            throw new InvalidArgumentException('Unknown printer classification.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new InvalidArgumentException('A reason of at least 5 characters is required.');
        }
        $db = DB::connection((string) config('kitchen.app_connection'));
        $now = Carbon::now()->format('Y-m-d H:i:s');
        try {
            $db->transaction(function () use ($actor, $printerId, $class, $reason, $expected, $now) {
                $row = KitchenSetting::query()->where(['scope' => self::SCOPE, 'scope_id' => $printerId, 'key' => self::KEY])->lockForUpdate()->first();
                $old = $row === null ? null : (int) $row->value;
                if ($expected !== null && ($old ?? 0) !== $expected) {
                    throw new StaleSetting('The printer classification was changed by someone else. Review it and try again.');
                }
                if ($old === $class) {
                    return;
                }
                if ($class === null) {
                    $row->delete();
                } elseif ($row === null) {
                    KitchenSetting::query()->create(['scope' => self::SCOPE, 'scope_id' => $printerId, 'key' => self::KEY, 'value' => (string) $class, 'updated_by' => $actor->id]);
                } else {
                    $row->forceFill(['value' => (string) $class, 'version' => $row->version + 1, 'updated_by' => $actor->id])->save();
                }
                KitchenSettingChange::query()->create(['scope' => self::SCOPE, 'scope_id' => $printerId, 'key' => self::KEY,
                    'old_value' => $old === null ? null : (string) $old, 'new_value' => $class === null ? null : (string) $class,
                    'reason' => mb_substr($reason, 0, 255), 'actor_id' => $actor->id, 'created_at' => $now]);
                StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_printer.classify',
                    'description' => mb_substr(sprintf('Printer #%d: %s → %s (%s). Portal classification only: Quinos and printers unchanged.', $printerId,
                        $old === null ? 'unclassified' : self::LABELS[$old] ?? (string) $old, $class === null ? 'unclassified' : self::LABELS[$class], $reason), 0, 500)]);
            });
        } finally {
            self::flush();
        }
    }
}
