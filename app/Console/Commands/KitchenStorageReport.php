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
        $this->table(['Table', 'Rows', 'Size', 'Bytes/row', 'Oldest', 'Rows/day', "Rows at {$m['retention_days']} d", "Size at {$m['retention_days']} d"],
            array_map(fn ($t) => [$t['table'], $t['rows'], KitchenStorage::bytes($t['bytes']), $t['bytes_per_row'] ?? '-', $t['oldest'] ?? '-', $t['rows_per_day'] ?? '-',
                $t['projected_rows'] ?? '-', $t['projected_bytes'] === null ? '-' : KitchenStorage::bytes($t['projected_bytes'])], $m['tables']));
        $this->line(sprintf('Total: %d rows, %s now%s.', $m['totals']['rows'], KitchenStorage::bytes($m['totals']['bytes']), $m['estimated'] ? ' (information_schema estimates)' : ''));
        $this->line($m['projection_ready']
            ? sprintf('Projection: %d rows, %s at %d days.', $m['totals']['projected_rows'], KitchenStorage::bytes($m['totals']['projected_bytes']), $m['retention_days'])
            : 'Projection: ' . $m['projection_note']);
        $this->line('Pruning: ' . $m['pruning']);

        return self::SUCCESS;
    }
}
