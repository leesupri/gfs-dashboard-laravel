<?php

namespace App\Services\Kitchen\Collector;

use App\Models\Kitchen\CollectorRun;
use App\Repositories\Kitchen\CollectorStateRepository;
use App\Services\Kitchen\Source\SourceConnectionFactory;
use App\Services\Kitchen\Source\SourceRefusedException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs collector cycles under one lock (one collector at a time), records the run, and handles
 * failures: the failed cycle's writes are rolled back, the connection is dropped, and the next
 * attempt waits with exponential backoff; after circuit_after_failures the circuit opens and
 * only one attempt per probe_seconds is made. The first successful cycle closes the circuit.
 */
final class CollectorRunner
{
    public const LOCK = 'kitchen-collector';

    public function __construct(
        private readonly KitchenCollector $collector,
        private readonly CollectorStateRepository $state,
        private readonly SourceConnectionFactory $factory,
        private readonly FailureClassifier $classifier,
        private readonly PollingPolicy $policy,
        private readonly Sleeper $sleeper,
        private readonly array $cfg,
    ) {
    }

    /**
     * @param string $trigger scheduled, manual or dry_run
     * @param bool $loop keep cycling for loop_seconds (scheduled runs), or run one cycle
     * @param callable(array): void|null $onCycle receives each cycle report (or failure)
     */
    public function run(string $trigger, bool $loop, array $options = [], ?callable $onCycle = null, bool $useLock = true): CollectorRun
    {
        $lock = $useLock ? Cache::store($this->cfg['lock_store'] ?: null)->lock(self::LOCK, (int) $this->cfg['lock_seconds']) : null;
        if ($lock !== null && ! $lock->get()) {
            $now = Carbon::now()->format('Y-m-d H:i:s');

            return CollectorRun::query()->create(['trigger' => $trigger, 'status' => 'skipped_locked', 'started_at' => $now, 'finished_at' => $now]);
        }

        $started = Carbon::now();
        $run = CollectorRun::query()->create(['trigger' => $trigger, 'status' => 'running', 'started_at' => $started->format('Y-m-d H:i:s')]);
        $deadline = $started->copy()->addSeconds((int) $this->cfg['loop_seconds']);
        $totals = ['cycles' => 0, 'failed_cycles' => 0, 'queries' => 0, 'rows' => []];
        $last = null;
        $error = null;

        try {
            do {
                $now = Carbon::now();
                $wait = $this->waitForBackoff($now);
                if ($wait > 0) {
                    if (! $loop || $now->copy()->addSeconds($wait)->gte($deadline)) {
                        $error ??= ['code' => 'backoff', 'message' => 'Waiting after failures (backoff or open circuit).'];
                        break;
                    }
                    $this->sleeper->sleep($wait);
                    continue;
                }

                try {
                    $report = $this->collector->cycle($now->format('Y-m-d H:i:s'), $options);
                    $last = $report;
                    $totals['cycles']++;
                    $totals['queries'] += (int) $report['queries'];
                    foreach ($report['rows'] as $k => $n) {
                        $totals['rows'][$k] = ($totals['rows'][$k] ?? 0) + $n;
                    }
                    $onCycle && $onCycle(['ok' => true] + $report);
                    $interval = $this->policy->interval(Carbon::now(), $this->state->get(CollectorStateRepository::GLOBAL)->last_activity_at,
                        $report['backlog'] !== []);
                } catch (SourceRefusedException $e) {
                    $error = ['code' => $e->reason, 'message' => $e->getMessage(), 'refused' => true];
                    $onCycle && $onCycle(['ok' => false, 'code' => $e->reason]);
                    break;
                } catch (Throwable $e) {
                    $totals['failed_cycles']++;
                    $error = $this->failed($e, Carbon::now());
                    $onCycle && $onCycle(['ok' => false, 'code' => $error['code']]);
                    $interval = $error['retry_seconds'];
                }

                if (! $loop) {
                    break;
                }
                $remaining = (int) Carbon::now()->diffInSeconds($deadline, false);
                if ($interval >= $remaining) {
                    break;   // the next scheduled run continues from here
                }
                $this->sleeper->sleep($interval);
            } while (Carbon::now()->lt($deadline));
        } finally {
            $finished = Carbon::now();
            $status = match (true) {
                ($error['refused'] ?? false) => 'refused',
                $totals['cycles'] === 0 && $error !== null => $error['code'] === 'backoff' ? 'backoff' : 'failed',
                $totals['failed_cycles'] > 0 => 'partial',
                default => 'ok',
            };
            $run->forceFill([
                'status' => $status,
                'finished_at' => $finished->format('Y-m-d H:i:s'),
                'cycles' => $totals['cycles'],
                'failed_cycles' => $totals['failed_cycles'],
                'queries' => $totals['queries'],
                'rows_read' => $totals['rows'],
                'duration_ms' => (int) $started->diffInMilliseconds($finished, true),
                'lag_seconds' => $last['gap_seconds'] ?? null,
                'db_clock_offset_seconds' => $last['db_clock_offset_seconds'] ?? null,
                'error_code' => $status === 'ok' ? null : ($error['code'] ?? null),
                'error_message' => $status === 'ok' ? null : mb_substr((string) ($error['message'] ?? ''), 0, 255),
            ]);
            $this->saveQuietly($run);
            $lock?->release();
        }

        return $run;
    }

    /** Seconds still to wait because of backoff or an open circuit. */
    private function waitForBackoff(Carbon $now): int
    {
        $until = $this->state->get(CollectorStateRepository::GLOBAL)->backoff_until;

        return $until !== null && $until->gt($now) ? (int) ceil($now->diffInSeconds($until, true)) : 0;
    }

    /** @return array{code: string, message: string, retry_seconds: int} */
    private function failed(Throwable $e, Carbon $now): array
    {
        $code = $this->classifier->classify($e);
        if ($code === 'internal_error' || $code === 'app_db_error') {
            Log::warning('Kitchen collector cycle failed', ['code' => $code, 'exception' => $e::class]);
        }
        $this->factory->reset();

        $failures = (int) $this->state->get(CollectorStateRepository::GLOBAL)->consecutive_failures + 1;
        $b = $this->policy->backoff($failures);
        try {
            $this->state->failure($code, $now->format('Y-m-d H:i:s'), $now->copy()->addSeconds($b['seconds'])->format('Y-m-d H:i:s'), $b['circuit_open']);
        } catch (Throwable) {
            // The application database itself is failing: nothing more can be recorded.
        }

        return ['code' => $code, 'message' => $this->classifier->message($code), 'retry_seconds' => $b['seconds']];
    }

    private function saveQuietly(CollectorRun $run): void
    {
        try {
            $run->save();
        } catch (Throwable) {
            // Recorded on the next successful run.
        }
    }
}
