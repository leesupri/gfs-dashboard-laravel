<?php

namespace App\Services\Reports;

use App\Models\AppSetting;
use Throwable;

/**
 * Per-report settings changed on the Report Cache Management page, stored as one JSON value
 * in app_settings (app DB). They are merged over config/report_cache.php when the registry
 * is built and pass through the same validation and bounds as the config itself
 * (ReportCachePolicy::fromConfig). Only the fields below can be overridden; the report's
 * source, permission, scope and weight always come from the reviewed config.
 */
class ReportCacheOverrides
{
    public const SETTING = 'report_cache.overrides';

    /** Overridable fields, as dotted paths into a report's config. */
    public const FIELDS = ['enabled', 'current.fresh', 'current.max_stale', 'history.fresh', 'history.max_stale', 'warm.enabled', 'warm.interval'];

    /** @return array<string, array> report key => partial config */
    public static function load(): array
    {
        try {
            $raw = AppSetting::get(self::SETTING);
        } catch (Throwable) {
            return []; // app DB unavailable: use the config as is
        }
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($data) ? array_map(fn ($o) => self::only((array) $o), $data) : [];
    }

    public static function save(string $reportKey, array $values): void
    {
        $all             = self::load();
        $all[$reportKey] = self::only($values);
        AppSetting::set(self::SETTING, json_encode($all, JSON_UNESCAPED_SLASHES));
    }

    public static function reset(string $reportKey): void
    {
        $all = self::load();
        unset($all[$reportKey]);
        AppSetting::set(self::SETTING, json_encode($all ?: new \stdClass(), JSON_UNESCAPED_SLASHES));
    }

    /** Apply overrides to the configured reports. */
    public static function apply(array $reports, array $overrides): array
    {
        foreach ($overrides as $key => $o) {
            if (isset($reports[$key]) && is_array($reports[$key])) {
                $reports[$key] = array_replace_recursive($reports[$key], self::only($o));
            }
        }

        return $reports;
    }

    /** Keep only overridable fields, with the right types. */
    private static function only(array $o): array
    {
        $out = [];
        foreach (self::FIELDS as $path) {
            $value = data_get($o, $path);
            if ($value === null) {
                continue;
            }
            data_set($out, $path, str_ends_with($path, 'enabled') ? (bool) $value : (int) $value);
        }

        return $out;
    }
}
