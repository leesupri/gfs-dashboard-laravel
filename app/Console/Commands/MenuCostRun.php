<?php

namespace App\Console\Commands;

use App\Services\MenuCost\MenuCostAutomation;
use Illuminate\Console\Command;

/**
 * Automatic menu cost work: due delivery retries, then (only when enabled in Settings → Menu Cost
 * Alerts) daily snapshots, detections, daily/weekly digests and reminders. Does nothing on Quinos
 * when everything automatic is off (the default). Independent of cost:check-daily.
 */
class MenuCostRun extends Command
{
    protected $signature = 'menu-cost:run
                            {--force : Run the daily/weekly tasks now even before their time of day (all protections still apply)}
                            {--dry-run : Calculate and evaluate only; store nothing and send nothing}';

    protected $description = 'Menu Engineering cost alerts: retries, snapshots, detections and digests (off by default).';

    public function handle(MenuCostAutomation $automation): int
    {
        $result = $automation->run(force: (bool) $this->option('force'), dryRun: (bool) $this->option('dry-run'));
        $this->line(strtoupper($result['status']) . ': ' . $result['message']);
        foreach ($result['alerts'] as $ref) {
            $this->line('  alert ' . $ref);
        }

        return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
