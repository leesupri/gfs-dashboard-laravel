<?php

namespace App\Services;

use App\Models\AppSetting;

/** Daily scheduled report email settings, stored in app_settings. */
class ReportSchedule
{
    public static function get(): object
    {
        $reports = json_decode((string) AppSetting::get('report_schedule_reports', '[]'), true) ?: [];

        return (object) [
            'enabled'    => (bool) AppSetting::get('report_schedule_enabled', false),
            'reports'    => array_values(array_intersect($reports, array_keys(ReportMailer::REPORTS))),
            'recipients' => (string) AppSetting::get('report_schedule_recipients', ''),
            'time'       => (string) AppSetting::get('report_schedule_time', '07:00'),
            'period'     => (string) AppSetting::get('report_schedule_period', 'yesterday'),
            'note'       => (string) AppSetting::get('report_schedule_note', ''),
            'lastSent'   => AppSetting::get('report_schedule_last_sent'),
            'lastResult' => AppSetting::get('report_schedule_last_result'),
        ];
    }

    public static function save(array $data): void
    {
        AppSetting::set('report_schedule_enabled',    $data['enabled'] ? '1' : '0');
        AppSetting::set('report_schedule_reports',    json_encode(array_values($data['reports'])));
        AppSetting::set('report_schedule_recipients', $data['recipients']);
        AppSetting::set('report_schedule_time',       $data['time']);
        AppSetting::set('report_schedule_period',     $data['period']);
        AppSetting::set('report_schedule_note',       $data['note'] ?? '');
    }

    public static function markSent(string $date, string $result): void
    {
        AppSetting::set('report_schedule_last_sent',   $date);
        AppSetting::set('report_schedule_last_result', $result);
    }
}
