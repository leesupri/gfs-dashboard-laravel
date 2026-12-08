<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportCacheManager;
use App\Services\Reports\ReportCacheWarmer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class WarmReportCache extends Command
{
    protected $signature = 'reports:warm-cache
        {--report= : Warm one registered report key only (see reports:cache-status)}
        {--date= : Business date to warm (YYYY-MM-DD); default = the report\'s targets (today/yesterday)}
        {--force : Recalculate even if the cached result is still fresh}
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
        $plan      = $warmer->plan($only, $date, (bool) $this->option('force'), $scheduled);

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

        $result = $warmer->run($plan, $scheduled ? 'schedule' : 'console');

        $this->table(['Report', 'Date', 'Result', 'Detail'], array_map(fn ($i) => [
            $i['name'] . " ({$i['report']})", $i['date'], $i['action'], $i['reason'],
        ], $result));

        return collect($result)->contains('action', 'failed') ? self::FAILURE : self::SUCCESS;
    }
}
