<?php

namespace App\Console\Commands;

use App\Models\StaffAuditLog;
use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheWarmer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class WarmReportCache extends Command
{
    protected $signature = 'reports:warm-cache
        {--report= : Warm one registered report key only (see reports:cache-status)}
        {--date= : Business date to warm (YYYY-MM-DD); default = the report\'s targets (today/yesterday)}
        {--force : Recalculate even if the cached result is still fresh (processing windows, locks and limits still apply)}
        {--allow-peak : Operating-hour override for ONE report (needs --report); recorded in the staff audit log}
        {--dry-run : Show what would be warmed; runs no report query and changes nothing}
        {--scheduled : Scheduler mode: obey REPORT_CACHE_WARMING, the pause flag and processing windows}';

    protected $description = 'Pre-load approved report caches, one report at a time';

    public function handle(ReportCacheManager $cache, ReportCacheWarmer $warmer): int
    {
        $only = $this->option('report');
        if ($only !== null && !$cache->registry()->has((string) $only)) {
            $this->error("Unknown report key [{$only}]. Registered: " . implode(', ', array_keys($cache->registry()->all())));
            return self::INVALID;
        }

        $date = null;
        if ($this->option('date') !== null) {
            $raw = (string) $this->option('date');
            try {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw, $cache->now()->getTimezone());
            } catch (\Throwable) {
                $date = null;
            }
            if (!$date || $date->format('Y-m-d') !== $raw) {
                $this->error('--date must be a valid date in YYYY-MM-DD format.');
                return self::INVALID;
            }
            if ($date->toDateString() > $cache->now()->toDateString()) {
                $this->error('--date cannot be in the future.');
                return self::INVALID;
            }
        }

        $scheduled = (bool) $this->option('scheduled');
        $allowPeak = (bool) $this->option('allow-peak');
        if ($allowPeak && ($only === null || $scheduled)) {
            $this->error('--allow-peak needs --report=<key> and cannot be used with --scheduled.');
            return self::INVALID;
        }

        $plan = $warmer->plan($only, $date, (bool) $this->option('force'), $scheduled, $allowPeak);

        if (!$plan) {
            $this->info('No report has scheduled warming enabled.');
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->line('<comment>Dry run — no report query executed, no cache changed.</comment>');
            $this->table(['Report', 'Date', 'Weight', 'Would', 'Reason'], array_map(fn ($i) => [
                $i['name'] . " ({$i['report']})", $i['date'], $i['weight'], $i['action'], $i['reason'],
            ], $plan));
            return self::SUCCESS;
        }

        if ($allowPeak && collect($plan)->contains('action', 'warm')) {
            // Explicit operating-hour override: shell access to the app container is required
            // to run this command at all; every use is recorded.
            $what = "{$only} for " . ($date?->toDateString() ?? 'its default dates');
            Log::notice("Report cache operating-hour override used: {$what}");
            StaffAuditLog::create([
                'actor_staff_user_id' => null,
                'action'              => 'report_cache.peak_override',
                'description'         => "Console warm with --allow-peak: {$what}" . ($this->option('force') ? ' (forced)' : ''),
            ]);
        }

        $result = $warmer->run($plan, $scheduled ? 'schedule' : 'console');

        $this->table(['Report', 'Date', 'Result', 'Detail'], array_map(fn ($i) => [
            $i['name'] . " ({$i['report']})", $i['date'], $i['action'], $i['reason'],
        ], $result));

        return collect($result)->contains('action', 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
