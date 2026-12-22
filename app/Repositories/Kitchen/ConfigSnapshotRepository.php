<?php

namespace App\Repositories\Kitchen;

use App\Models\Kitchen\CategorySnapshot;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\KitchenModel;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\TerminalSnapshot;
use App\Services\Kitchen\Support\SourceValue;

/**
 * Configuration history: printers, item routing and POS terminals. A new row is written only
 * when an entity's hash changes; the previous row gets observed_to. A row that disappears from
 * Quinos is closed, never deleted.
 */
class ConfigSnapshotRepository
{
    public function syncPrinters(array $rows, string $now): int
    {
        $mapped = [];
        foreach ($rows as $r) {
            $mapped[(int) $r['id']] = [
                'quinos_printer_id' => (int) $r['id'],
                'name' => SourceValue::str($r['name'] ?? null),
                'active' => SourceValue::bool($r['active'] ?? 0),
                'kitchen_display' => SourceValue::bool($r['kitchenDisplay'] ?? 0),
                'expo' => SourceValue::bool($r['expo'] ?? 0),
                'order_no' => SourceValue::bool($r['orderNo'] ?? 0),
                'label_printer' => SourceValue::bool($r['labelPrinter'] ?? 0),
                'kitchen_station' => SourceValue::str($r['kitchenStation'] ?? null),
                'path' => SourceValue::str($r['path'] ?? null),
                'socket' => SourceValue::str($r['socket'] ?? null),
                'bumper_printer_id' => SourceValue::id($r['bumperPrinter_id'] ?? null),
                'backup_id' => SourceValue::id($r['backup_id'] ?? null),
            ];
        }

        return $this->sync(PrinterSnapshot::class, 'quinos_printer_id', 'config_hash', $mapped, $now);
    }

    public function syncItems(array $rows, string $now): int
    {
        $mapped = [];
        foreach ($rows as $r) {
            $attrs = [
                'quinos_item_id' => (int) $r['id'],
                'name' => SourceValue::str($r['name'] ?? null),
                'active' => SourceValue::bool($r['active'] ?? 0),
                'sales' => SourceValue::bool($r['sales'] ?? 0),
                'is_modifier' => SourceValue::bool($r['modifier'] ?? 0),
                'is_combo' => SourceValue::bool($r['combo'] ?? 0),
                'category_id' => SourceValue::id($r['category_id'] ?? null),
                'prep_time' => SourceValue::float($r['prepTime'] ?? null),
            ];
            foreach (range(1, 6) as $slot) {
                $attrs["printer{$slot}_id"] = SourceValue::id($r["printer{$slot}_id"] ?? null);
            }
            $mapped[(int) $r['id']] = $attrs;
        }

        return $this->sync(ItemRoutingSnapshot::class, 'quinos_item_id', 'routing_hash', $mapped, $now);
    }

    /** Phase 4: category names (history like the other configuration; closed, never deleted). */
    public function syncCategories(array $rows, string $now): int
    {
        $mapped = [];
        foreach ($rows as $r) {
            $mapped[(int) $r['id']] = [
                'quinos_category_id' => (int) $r['id'],
                'code' => SourceValue::str($r['code'] ?? null),
                'name' => SourceValue::str($r['name'] ?? null),
            ];
        }

        return $this->sync(CategorySnapshot::class, 'quinos_category_id', 'config_hash', $mapped, $now);
    }

    public function syncTerminals(array $rows, string $now): int
    {
        $mapped = [];
        foreach ($rows as $r) {
            $attrs = [
                'quinos_station_id' => (int) $r['id'],
                'name' => SourceValue::str($r['name'] ?? null),
                'checker_printer_id' => SourceValue::id($r['checkerPrinter_id'] ?? null),
                'connect_all_printer' => SourceValue::bool($r['connectAllPrinter'] ?? 0),
            ];
            foreach (range(1, 10) as $slot) {
                $attrs["printer{$slot}_id"] = SourceValue::id($r["printer{$slot}_id"] ?? null);
            }
            $mapped[(int) $r['id']] = $attrs;
        }

        return $this->sync(TerminalSnapshot::class, 'quinos_station_id', 'config_hash', $mapped, $now);
    }

    /**
     * @param class-string<KitchenModel> $model
     * @param array<int, array<string, mixed>> $mapped
     */
    private function sync(string $model, string $idColumn, string $hashColumn, array $mapped, string $now): int
    {
        $current = $model::query()->whereNull('observed_to')->get()->keyBy($idColumn);
        $inserts = [];
        $closeIds = [];

        foreach ($mapped as $id => $attrs) {
            $hash = SourceValue::hash($attrs);
            $cur = $current->get($id);
            if ($cur !== null && $cur->{$hashColumn} === $hash) {
                continue;
            }
            if ($cur !== null) {
                $closeIds[] = $cur->id;
            }
            $inserts[] = $attrs + [$hashColumn => $hash, 'observed_from' => $now, 'observed_to' => null,
                'created_at' => $now, 'updated_at' => $now];
        }
        $removed = 0;
        foreach ($current as $id => $cur) {
            if (! isset($mapped[$id])) {
                $closeIds[] = $cur->id;
                $removed++;
            }
        }

        foreach (array_chunk($closeIds, 500) as $chunk) {
            $model::query()->whereIn('id', $chunk)->update(['observed_to' => $now, 'updated_at' => $now]);
        }
        foreach (array_chunk($inserts, 200) as $chunk) {
            $model::query()->insert($chunk);
        }

        return count($inserts) + $removed;
    }
}
