<?php

namespace App\Console\Commands;

use App\Services\Kitchen\Health\CollectorHealth;
use App\Services\Kitchen\Reports\ShadowComparison;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class KitchenCompare extends Command
{
    protected $signature = 'kitchen:compare
        {--from= : Start (Y-m-d or Y-m-d H:i:s); default today 00:00}
        {--to= : End (Y-m-d or Y-m-d H:i:s); default now}
        {--examples=10 : Unlinked sales lines to list}
        {--json : Print the report as JSON}';

    protected $description = 'Shadow comparison: Kitchen Display-eligible sales lines against the kitchen records collected';

    public function handle(CollectorHealth $health): int
    {
        if (! $health->tablesReady()) {
            $this->error('The kitchen tables do not exist. Development: php artisan migrate --path=database/migrations/kitchen');

            return self::FAILURE;
        }
        try {
            $from = $this->option('from') ? Carbon::parse((string) $this->option('from')) : Carbon::today();
            $to = $this->option('to') ? Carbon::parse((string) $this->option('to')) : Carbon::now();
        } catch (\Throwable) {
            $this->error('--from and --to must be dates (Y-m-d or Y-m-d H:i:s).');

            return self::INVALID;
        }
        if ($this->option('to') && strlen((string) $this->option('to')) === 10) {
            $to = $to->endOfDay();
        }

        $report = (new ShadowComparison((int) config('kitchen.integrity.grace_seconds'), (int) config('kitchen.collector.coverage_max_lag_seconds')))
            ->report($from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s'), max(0, (int) $this->option('examples')));

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->line("Period {$report['period']['from']} → {$report['period']['to']} (observations only; says nothing about paper tickets)");
        $this->table(['Sales lines (Kitchen Display-eligible)', 'Count'], collect($report['sales_lines'])->map(fn ($n, $k) => [$k, $n])->values()->all());
        $this->line('Link confidence: ' . json_encode($report['link_confidence']));
        $this->line('Kitchen lines: ' . json_encode($report['kitchen_lines']));
        if ($report['examples_not_linked'] !== []) {
            $this->table(['Sales line', 'Bill', 'Item', 'Qty', 'At', 'Routing basis'], array_map(fn ($e) => [
                $e['sales_line'], $e['bill'], $e['description'], $e['quantity'], $e['at'], $e['routing_basis']], $report['examples_not_linked']));
        }

        return self::SUCCESS;
    }
}
