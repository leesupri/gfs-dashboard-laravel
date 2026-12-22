<?php

namespace App\Console\Commands;

use App\Services\Kitchen\Health\KitchenStorage;
use Illuminate\Console\Command;

/** Measures kitchen snapshot storage and projects it to the proposed retention target. Deletes nothing. */
class KitchenStorageReport extends Command
{
    protected $signature = 'kitchen:storage {--json : Print the measurement as JSON}';

    protected $description = 'Kitchen snapshot storage growth and projection to the proposed retention (no pruning)';

    public function handle(KitchenStorage $storage): int
    {
        $m = $storage->measure();
        if ($this->option('json')) {
            $this->line(json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->table(['Table', 'Rows', 'Size', 'Oldest', 'Rows/day', "Rows at {$m['retention_days']} d", "Size at {$m['retention_days']} d"],
            array_map(fn ($t) => [$t['table'], $t['rows'], KitchenStorage::bytes($t['bytes']), $t['oldest'] ?? '-', $t['rows_per_day'] ?? '-',
                $t['projected_rows'] ?? '-', KitchenStorage::bytes($t['projected_bytes'])], $m['tables']));
        $this->line(sprintf('Total: %d rows, %s now; %d rows, %s projected at %d days%s.', $m['totals']['rows'], KitchenStorage::bytes($m['totals']['bytes']),
            $m['totals']['projected_rows'], KitchenStorage::bytes($m['totals']['projected_bytes']), $m['retention_days'], $m['estimated'] ? ' (information_schema estimates)' : ''));
        $this->line('Pruning: ' . $m['pruning']);

        return self::SUCCESS;
    }
}
