<?php

namespace App\Console\Commands;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\TerminalClock;
use App\Services\Kitchen\Collector\CollectorRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Manual dry run: the same collector cycles, written into a throw-away in-memory SQLite database
 * instead of the application database. Quinos is read exactly as kitchen:collect reads it (same
 * guards, SELECT only); nothing is written anywhere.
 */
class KitchenDryRun extends Command
{
    public const CONNECTION = 'kitchen_dry';

    protected $signature = 'kitchen:dry-run
        {--cycles=1 : Number of cycles}
        {--init-lookback-ids=0 : Development only: start this many ids below the current end of each stream}
        {--json : Print the summary as JSON}';

    protected $description = 'Run the kitchen collector against an in-memory database and print what it would record';

    public function handle(): int
    {
        $cycles = (string) $this->option('cycles');
        $lookback = (string) $this->option('init-lookback-ids');
        if (! ctype_digit($cycles) || (int) $cycles < 1 || (int) $cycles > 20 || ! ctype_digit($lookback)) {
            $this->error('--cycles must be 1-20 and --init-lookback-ids a whole number.');

            return self::INVALID;
        }
        if ((int) $lookback > 0 && app()->environment('production')) {
            $this->error('--init-lookback-ids is for development only.');

            return self::INVALID;
        }

        $previous = config('kitchen.app_connection');
        config([
            'database.connections.' . self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'kitchen.app_connection' => self::CONNECTION,
        ]);
        DB::purge(self::CONNECTION);

        try {
            Artisan::call('migrate', ['--database' => self::CONNECTION, '--path' => 'database/migrations/kitchen', '--force' => true]);
            $runner = app(CollectorRunner::class);
            $reports = [];
            for ($i = 0; $i < (int) $cycles; $i++) {
                $run = $runner->run('dry_run', false, ['init_lookback_ids' => (int) $lookback ?: null],
                    function (array $r) use (&$reports) {
                        $reports[] = $r;
                    }, false);
                if (in_array($run->status, ['refused', 'failed', 'backoff'], true)) {
                    $this->error("Dry run stopped: {$run->status}" . ($run->error_code ? " ({$run->error_code})" : '') . '. ' . $run->error_message);

                    return self::FAILURE;
                }
            }
            $summary = $this->summary($reports);
        } finally {
            config(['kitchen.app_connection' => $previous]);
            DB::purge(self::CONNECTION);
        }

        if ($this->option('json')) {
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line('<comment>Dry run: nothing was written to the application database.</comment>');
        foreach ($summary['cycles'] as $i => $c) {
            $this->line(sprintf('Cycle %d: %d queries, %d ms, rows %s', $i + 1, $c['queries'], $c['duration_ms'], json_encode($c['rows'])));
        }
        $this->table(['Recorded', 'Count'], collect($summary['recorded'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        foreach (['routing', 'matching', 'link_confidence'] as $k) {
            $this->line("$k: " . json_encode($summary[$k]));
        }

        return self::SUCCESS;
    }

    private function summary(array $reports): array
    {
        $lines = SourceLine::query()->get(['routing_status', 'match_status', 'presence', 'observed_late']);

        return [
            'cycles' => array_map(fn ($r) => ['queries' => $r['queries'], 'duration_ms' => $r['duration_ms'], 'rows' => $r['rows'],
                'counts' => $r['counts'], 'backlog' => $r['backlog']], $reports),
            'recorded' => [
                'kitchen_orders' => SourceOrder::query()->count(),
                'kitchen_lines' => $lines->count(),
                'kitchen_lines_observed_late' => $lines->where('observed_late', true)->count(),
                'sales_lines' => SalesLineSnapshot::query()->count(),
                'bills' => BillSnapshot::query()->count(),
                'activity_events' => ActivityEvent::query()->count(),
                'bill_relations' => BillRelation::query()->count(),
                'line_links' => LineLink::query()->count(),
                'terminal_clock_days' => TerminalClock::query()->count(),
            ],
            'routing' => $lines->countBy(fn ($l) => $l->routing_status ?? 'none')->all(),
            'matching' => $lines->countBy(fn ($l) => $l->match_status ?? 'pending')->all(),
            'link_confidence' => LineLink::query()->get(['confidence'])->countBy('confidence')->all(),
        ];
    }
}
