<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\PrinterSnapshot;

/**
 * Configuration "at a point in time" from the local snapshots. Before the first snapshot of an
 * entity the earliest one is used and the basis is "current_config" (observed after the send),
 * which callers must treat as uncertain.
 */
final class RoutingResolver
{
    /** @var array<int, list<PrinterSnapshot>>|null */
    private ?array $printers = null;

    /** @var array<int, list<ItemRoutingSnapshot>> */
    private array $items = [];

    public function __construct(private readonly StationStringDecomposer $decomposer = new StationStringDecomposer())
    {
    }

    /** Drop the per-cycle cache (configuration may have changed). */
    public function refresh(): void
    {
        $this->printers = null;
        $this->items = [];
    }

    /**
     * @return array{printers: list<array{id: int, name: ?string, kds: bool}>, basis: string}
     */
    public function printersAt(?string $at): array
    {
        $out = [];
        $basis = 'snapshot_at_send';
        foreach ($this->printerHistory() as $history) {
            [$snap, $atSend] = self::pick($history, $at);
            if ($snap === null) {
                continue;
            }
            $basis = $atSend ? $basis : 'current_config';
            $out[] = ['id' => (int) $snap->quinos_printer_id, 'name' => $snap->name, 'kds' => (bool) $snap->kitchen_display];
        }

        return ['printers' => $out, 'basis' => $out === [] ? 'none' : $basis];
    }

    /** @return array{status: string, printer_ids: list<int>, candidates: list<list<int>>, basis: string} */
    public function decomposeAt(?string $station, ?string $at): array
    {
        $printers = $this->printersAt($at);

        return $this->decomposer->decompose($station, $printers['printers']) + ['basis' => $printers['basis']];
    }

    /**
     * Kitchen Display printers in item Printer 1-4 at the given time (what Quinos' send() uses;
     * the printer's active flag is not checked, as in Quinos).
     *
     * @return array{routing_snapshot_id: ?int, routing_basis: string, kds_printer_ids: list<int>}
     */
    public function kdsPrintersForItem(?int $itemId, ?string $at): array
    {
        if ($itemId === null) {
            return ['routing_snapshot_id' => null, 'routing_basis' => 'none', 'kds_printer_ids' => []];
        }
        $this->loadItems([$itemId]);
        [$item, $atSend] = self::pick($this->items[$itemId] ?? [], $at);
        if ($item === null) {
            return ['routing_snapshot_id' => null, 'routing_basis' => 'none', 'kds_printer_ids' => []];
        }

        $kds = [];
        foreach ([1, 2, 3, 4] as $slot) {
            $pid = $item->{"printer{$slot}_id"};
            if ($pid === null) {
                continue;
            }
            [$printer, $printerAtSend] = self::pick($this->printerHistory()[(int) $pid] ?? [], $at);
            $atSend = $atSend && $printerAtSend;
            if ($printer !== null && $printer->kitchen_display) {
                $kds[] = (int) $pid;
            }
        }

        return ['routing_snapshot_id' => (int) $item->id, 'routing_basis' => $atSend ? 'snapshot_at_send' : 'current_config',
            'kds_printer_ids' => array_values(array_unique($kds))];
    }

    /** Preload item histories for many items (one query). */
    public function loadItems(array $itemIds): void
    {
        $missing = array_values(array_diff(array_unique(array_filter(array_map('intval', $itemIds))), array_keys($this->items)));
        if ($missing === []) {
            return;
        }
        foreach (array_chunk($missing, 500) as $chunk) {
            foreach ($chunk as $id) {
                $this->items[$id] = [];
            }
            foreach (ItemRoutingSnapshot::query()->whereIn('quinos_item_id', $chunk)->orderBy('observed_from')->orderBy('id')->get() as $s) {
                $this->items[(int) $s->quinos_item_id][] = $s;
            }
        }
    }

    /** @return array<int, list<PrinterSnapshot>> */
    private function printerHistory(): array
    {
        if ($this->printers === null) {
            $this->printers = [];
            foreach (PrinterSnapshot::query()->orderBy('observed_from')->orderBy('id')->get() as $s) {
                $this->printers[(int) $s->quinos_printer_id][] = $s;
            }
        }

        return $this->printers;
    }

    /**
     * The snapshot valid at $at, or the earliest one when $at precedes them all (or is unknown).
     *
     * @template T of PrinterSnapshot|ItemRoutingSnapshot
     * @param list<T> $history ordered by observed_from
     * @return array{0: T|null, 1: bool} [snapshot, valid at send time]
     */
    private static function pick(array $history, ?string $at): array
    {
        if ($history === []) {
            return [null, false];
        }
        if ($at !== null) {
            foreach ($history as $s) {
                $from = $s->observed_from->format('Y-m-d H:i:s');
                $to = $s->observed_to?->format('Y-m-d H:i:s');
                if ($from <= $at && ($to === null || $at < $to)) {
                    return [$s, true];
                }
            }
            $last = end($history);
            if ($last->observed_to !== null && $at >= $last->observed_to->format('Y-m-d H:i:s')) {
                return [null, true];   // the entity no longer existed at that time
            }
        }

        return [$history[0], false];
    }
}
