<?php

namespace App\Console\Commands;

use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Health\KitchenOverview;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Runs the integrity checks over the local snapshots and updates the Exception Management Centre.
 * Reads and writes the application database only; it never connects to Quinos and sends nothing.
 */
class KitchenCheck extends Command
{
    protected $signature = 'kitchen:check
        {--scheduled : Run only when KITCHEN_EXCEPTION_DETECTION_ENABLED=true (the schedule uses this)}
        {--json : Print the result as JSON}';

    protected $description = 'Kitchen integrity checks over local snapshots: create, group, recur and auto-clear exceptions';

    public function handle(IntegrityChecker $checker): int
    {
        if ($this->option('scheduled') && ! config('kitchen.exceptions.detection_enabled')) {
            $this->line('Exception detection is disabled (KITCHEN_EXCEPTION_DETECTION_ENABLED=false).');

            return self::SUCCESS;
        }
        if (! KitchenOverview::tablesReady()) {
            $this->error('The kitchen exception tables do not exist. Development: php artisan migrate --path=database/migrations/kitchen');

            return self::FAILURE;
        }

        $r = $checker->run(Carbon::now()->format('Y-m-d H:i:s'));
        if ($this->option('json')) {
            $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->table(['Result', 'Count'], collect($r)->except(['run', 'skipped'])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->table(['Not raised', 'Lines'], collect($r['skipped'])->map(fn ($v, $k) => [$k, $v])->values()->all());

        return self::SUCCESS;
    }
}
