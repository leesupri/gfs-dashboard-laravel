<?php

namespace App\Console\Commands;

use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Health\CollectorHealth;
use Illuminate\Console\Command;

/**
 * Kitchen Operations, Phase 1: read-only shadow collector (docs/kitchen-operations/architecture.md).
 * Reads Quinos with SELECT only and writes the kitchen_* tables of the application database.
 */
class KitchenCollect extends Command
{
    protected $signature = 'kitchen:collect
        {--scheduled : Scheduler mode: does nothing unless KITCHEN_COLLECTOR_ENABLED=true; cycles for loop_seconds}
        {--loop : Manual run that keeps cycling for loop_seconds instead of running one cycle}
        {--init-lookback-ids= : Development only: on a stream\'s first cycle, start this many ids below the current end}
        {--json : Print the cycle reports as JSON}';

    protected $description = 'Collect kitchen records from Quinos (read-only shadow collector)';

    public function handle(CollectorRunner $runner, CollectorHealth $health): int
    {
        $scheduled = (bool) $this->option('scheduled');
        if ($scheduled && ! config('kitchen.collector.enabled')) {
            return self::SUCCESS;   // off by default: the scheduler entry is not even registered
        }

        $lookback = $this->option('init-lookback-ids');
        if ($lookback !== null && (! ctype_digit((string) $lookback) || $scheduled)) {
            $this->error('--init-lookback-ids must be a whole number and cannot be used with --scheduled.');

            return self::INVALID;
        }
        if ($lookback !== null && app()->environment('production')) {
            $this->error('--init-lookback-ids is for development only.');

            return self::INVALID;
        }
        if (! $health->tablesReady()) {
            $this->error('The kitchen tables do not exist. Development: php artisan migrate --path=database/migrations/kitchen');

            return self::FAILURE;
        }

        $json = (bool) $this->option('json');
        $run = $runner->run($scheduled ? 'scheduled' : 'manual', $scheduled || $this->option('loop'),
            ['init_lookback_ids' => $lookback === null ? null : (int) $lookback],
            function (array $r) use ($json, $scheduled) {
                if ($json) {
                    $this->line(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                } elseif (! $scheduled) {
                    $this->line($r['ok']
                        ? sprintf('cycle ok: %d queries, %d ms, rows %s', $r['queries'], $r['duration_ms'], json_encode($r['rows']))
                        : 'cycle failed: ' . $r['code']);
                }
            });

        if (! $scheduled && ! $json) {
            $this->info("Run {$run->id}: {$run->status}, {$run->cycles} cycle(s)" . ($run->error_code ? ", {$run->error_code}" : ''));
            if ($run->status === 'refused' || $run->status === 'failed') {
                $this->error((string) $run->error_message);
            }
        }

        return in_array($run->status, ['refused', 'failed'], true) ? self::FAILURE : self::SUCCESS;
    }
}
