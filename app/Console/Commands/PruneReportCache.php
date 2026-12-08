<?php

namespace App\Console\Commands;

use App\Services\Reports\ReportCachePruner;
use Illuminate\Console\Command;

/**
 * Removes report-cache records only (see ReportCachePruner): expired rows of the dedicated
 * report_cache / report_cache_locks tables, entries over the per-report and global limits,
 * orphaned meta records and old report_cache_runs. Never touches sessions, the default cache
 * (cost-alert duplicate guard, scheduler mutexes), settings, live locks or running markers.
 */
class PruneReportCache extends Command
{
    protected $signature = 'reports:prune-cache {--dry-run : Only show what would be removed}';

    protected $description = 'Remove expired report cache entries, entries over the limits and old run history';

    public function handle(ReportCachePruner $pruner): int
    {
        $plan = $pruner->plan();

        if ($this->option('dry-run')) {
            $this->table(['Item', 'Would remove'], $this->rows([
                'expired_entries' => $plan['expired_entries'],
                'expired_locks'   => $plan['expired_locks'],
                'untracked'       => $plan['untracked'],
                'excess'          => count($plan['excess']),
                'over_budget'     => count($plan['over_budget']),
                'orphan_meta'     => count($plan['orphan_meta']),
                'old_runs'        => $plan['old_runs'],
            ], $plan));
            $this->line('<comment>Dry run — nothing removed.</comment>');
            return self::SUCCESS;
        }

        $done = $pruner->run();
        $this->table(['Item', 'Removed'], $this->rows($done, $plan));
        if ($done['busy']) {
            $this->warn('A cache write held the budget lock; limit evictions were skipped this time (they are also applied on every write).');
        }

        return self::SUCCESS;
    }

    private function rows(array $n, array $plan): array
    {
        return [
            ['expired entries and records', $n['expired_entries']],
            ['expired locks', $n['expired_locks']],
            ['legacy entries adopted into the budget (not removed)', $n['untracked']],
            ["entries over the {$plan['max_entries']}-per-report limit", $n['excess']],
            ["entries over the {$plan['budget_mb']} MB budget", $n['over_budget']],
            ['meta records without an entry', $n['orphan_meta']],
            ["run history older than {$plan['retention_days']} days", $n['old_runs']],
        ];
    }
}
