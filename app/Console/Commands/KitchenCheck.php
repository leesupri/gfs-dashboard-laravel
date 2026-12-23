<?php

namespace App\Console\Commands;

use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use App\Services\Kitchen\Recovery\RecoveryService;
use App\Services\Kitchen\Routing\StationMap;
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

    public function handle(IntegrityChecker $checker, ConfigIntegrityChecker $config, AcknowledgementChecker $ack, WorkflowChecker $workflow, RecoveryService $recovery,
        \App\Services\Kitchen\Expo\CoordinationChecker $expo, \App\Services\Kitchen\Service\ServiceChecker $service): int
    {
        if ($this->option('scheduled') && ! config('kitchen.exceptions.detection_enabled')) {
            $this->line('Exception detection is disabled (KITCHEN_EXCEPTION_DETECTION_ENABLED=false).');

            return self::SUCCESS;
        }
        if (! KitchenOverview::tablesReady()) {
            $this->error('The kitchen exception tables do not exist. Development: php artisan migrate --path=database/migrations/kitchen');

            return self::FAILURE;
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $r = $checker->run($now);
        // Configuration checks (Phase 2) need the station tables; until they are migrated they are skipped, not failed.
        $c = StationMap::tablesReady() ? $config->run($now) : ['skipped' => 'Station tables not migrated (2026_12_24_*).'];
        // Station acknowledgement (Phase 3): work items are brought up to date first; paused while the collector is stale.
        $m = $ack->run($now);
        // Preparation workflow (Phase 4): after the work items were reconciled with the source above.
        $w = $workflow->run($now);
        // Recovery (Phase 5): handed-off attempts with no reported outcome become "outcome unknown" (inferred).
        $w['recovery_outcome_unknown'] = $recovery->expireHandoffs($now);
        // Expo coordination (Phase 6A): after the workflow check, on the same reconciled work items.
        $x = $expo->run($now);
        // Collection and service (Phase 6B): recorded staff actions compared with the same reconciled work items.
        $s = $service->run($now);
        if ($this->option('json')) {
            $this->line(json_encode(['transactions' => $r, 'configuration' => $c, 'monitor' => $m, 'workflow' => $w, 'expo' => $x, 'service' => $s], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->table(['Result', 'Count'], collect($r)->except(['run', 'skipped'])->map(fn ($v, $k) => [$k, is_array($v) ? json_encode($v) : $v])->values()->all());
        $this->table(['Not raised', 'Lines'], collect($r['skipped'])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->table(['Configuration', 'Value'], collect($c)->except(['run'])->map(fn ($v, $k) => [$k, is_array($v) ? json_encode($v) : $v])->values()->all());
        $this->table(['Acknowledgement', 'Value'], collect($m)->map(fn ($v, $k) => [$k, is_array($v) ? json_encode($v) : $v])->values()->all());
        $this->table(['Preparation workflow', 'Value'], collect($w)->map(fn ($v, $k) => [$k, is_array($v) ? json_encode($v) : $v])->values()->all());
        $this->table(['Expo coordination', 'Value'], collect($x)->map(fn ($v, $k) => [$k, is_array($v) ? json_encode($v) : $v])->values()->all());
        $this->table(['Collection and service', 'Value'], collect($s)->map(fn ($v, $k) => [$k, is_array($v) ? json_encode($v) : $v])->values()->all());

        return self::SUCCESS;
    }
}
