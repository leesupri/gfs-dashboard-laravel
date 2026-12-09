<?php

namespace App\Services\MenuCost;

use App\Models\AppSetting;
use Throwable;

/**
 * Menu cost alert settings, stored in the existing app_settings table (prefix "menu_cost.").
 * Every automatic feature is OFF by default and stays off until an administrator enables it.
 * Values are validated on save and clamped on read, so a bad stored value cannot disable a limit.
 */
class MenuCostSettings
{
    public const PREFIX = 'menu_cost.';

    /** key => [default, type, min, max] */
    public const DEFINITIONS = [
        // Global default thresholds (Item > Category > Department > these)
        'warning_pct'            => [45.0, 'float', 1, 500],
        'high_pct'               => [60.0, 'float', 1, 1000],
        'increase_pct'           => [10.0, 'float', 0.5, 1000],

        // Master e-mail switch: when off, NO menu cost e-mail of any kind is handed to the mail
        // server (manual sends, scheduled alerts, retries, reminders, queued deliveries).
        'email_enabled'          => [false, 'bool'],
        // Automatic re-sending of failed deliveries (bounded by max_delivery_attempts).
        'auto_retry_enabled'     => [false, 'bool'],

        // Automatic work (all off by default). auto_enabled = automatic detection (the notify_*
        // options); digests, snapshots and reminders have their own switches.
        'auto_enabled'           => [false, 'bool'],
        'snapshots_enabled'      => [false, 'bool'],
        'daily_digest'           => [false, 'bool'],
        'daily_time'             => ['21:00', 'time'],
        'require_eod'            => [true, 'bool'],
        'weekly_digest'          => [false, 'bool'],
        'weekly_day'             => [1, 'int', 1, 7],        // ISO day, 1 = Monday
        'weekly_time'            => ['07:00', 'time'],
        'notify_new_flagged'     => [false, 'bool'],
        'notify_new_critical'    => [false, 'bool'],
        'notify_cost_increase'   => [false, 'bool'],
        'reminders_enabled'      => [false, 'bool'],
        'reminder_days'          => [3, 'int', 1, 60],
        'digest_period_days'     => [7, 'int', 1, 31],
        'digest_max_items'       => [100, 'int', 10, 300],

        // Duplicate prevention, retries and retention
        'cooldown_hours'         => [24, 'int', 1, 720],
        'significant_change_pct' => [5.0, 'float', 0.5, 1000],
        'max_delivery_attempts'  => [3, 'int', 1, 10],
        'snapshot_retention_days' => [180, 'int', 14, 1095],
        'snapshot_max_per_item'  => [60, 'int', 5, 1000],
    ];

    private ?array $cache = null;

    public function all(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }
        $stored = [];
        try {
            $stored = AppSetting::where('key', 'like', self::PREFIX . '%')->pluck('value', 'key')->all();
        } catch (Throwable) {
            // App DB unavailable: defaults (everything automatic stays off).
        }
        $out = [];
        foreach (self::DEFINITIONS as $key => $def) {
            $raw = $stored[self::PREFIX . $key] ?? null;
            $out[$key] = $raw === null ? $def[0] : self::cast($raw, $def);
        }
        // High must stay above warning; otherwise fall back to the defaults.
        if ($out['high_pct'] <= $out['warning_pct']) {
            $out['warning_pct'] = self::DEFINITIONS['warning_pct'][0];
            $out['high_pct'] = max(self::DEFINITIONS['high_pct'][0], $out['warning_pct'] + 1);
        }

        return $this->cache = $out;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key];
    }

    /** Current stored value, ignoring this instance's cache (switches checked right before sending). */
    public function live(string $key): mixed
    {
        $this->cache = null;

        return $this->get($key);
    }

    /** Is e-mail delivery switched on right now? */
    public function emailEnabled(): bool
    {
        return (bool) $this->live('email_enabled');
    }

    /** Save validated values; returns the keys whose value changed as [key => [old, new]]. */
    public function save(array $values): array
    {
        $before = $this->all();
        $changed = [];
        foreach ($values as $key => $value) {
            if (!isset(self::DEFINITIONS[$key])) {
                continue;
            }
            $new = self::cast($value, self::DEFINITIONS[$key]);
            if ($new !== $before[$key]) {
                $changed[$key] = [$before[$key], $new];
            }
            AppSetting::set(self::PREFIX . $key, is_bool($new) ? ($new ? '1' : '0') : (string) $new);
        }
        $this->cache = null;

        return $changed;
    }

    /** Laravel validation rules for the settings form. */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::DEFINITIONS as $key => $def) {
            $rules[$key] = match ($def[1]) {
                'bool'  => ['sometimes', 'boolean'],
                'time'  => ['required', 'date_format:H:i'],
                'int'   => ['required', 'integer', 'min:' . $def[2], 'max:' . $def[3]],
                'float' => ['required', 'numeric', 'min:' . $def[2], 'max:' . $def[3]],
            };
        }
        $rules['high_pct'][] = 'gt:warning_pct';
        // Thresholds are compared with cost % at its display precision (one decimal).
        foreach (['warning_pct', 'high_pct', 'increase_pct'] as $k) {
            $rules[$k][] = 'decimal:0,1';
        }

        return $rules;
    }

    /** Small key/value record outside the definitions (last run, markers). */
    public function state(string $key, mixed $default = null): mixed
    {
        try {
            $v = AppSetting::get(self::PREFIX . 'state.' . $key);
        } catch (Throwable) {
            return $default;
        }
        if ($v === null) {
            return $default;
        }
        $decoded = json_decode((string) $v, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $v;
    }

    public function setState(string $key, mixed $value): void
    {
        AppSetting::set(self::PREFIX . 'state.' . $key, json_encode($value));
    }

    private static function cast(mixed $raw, array $def): mixed
    {
        return match ($def[1]) {
            'bool'  => filter_var($raw, FILTER_VALIDATE_BOOLEAN),
            'time'  => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $raw) ? (string) $raw : $def[0],
            'int'   => max($def[2], min($def[3], (int) $raw)),
            'float' => is_numeric($raw) ? max((float) $def[2], min((float) $def[3], round((float) $raw, 1))) : $def[0],
        };
    }
}
