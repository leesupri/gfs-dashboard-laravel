<?php

namespace App\Console\Commands;

use App\Models\StaffAuditLog;
use App\Services\Reports\ReportCacheWarmer;
use Illuminate\Console\Command;

class PauseReportCacheWarming extends Command
{
    protected $signature = 'reports:cache-pause {--resume : Resume scheduled warming}';

    protected $description = 'Pause (or resume) scheduled report cache warming; cached reports keep working';

    public function handle(ReportCacheWarmer $warmer): int
    {
        $pause = !$this->option('resume');
        $warmer->setPaused($pause);

        StaffAuditLog::create([
            'action'      => $pause ? 'report_cache.warming_paused' : 'report_cache.warming_resumed',
            'description' => ($pause ? 'Paused' : 'Resumed') . ' scheduled report cache warming from the console.',
        ]);

        $this->info($pause
            ? 'Scheduled warming paused. Reports are still cached on request.'
            : 'Scheduled warming resumed.');

        return self::SUCCESS;
    }
}
