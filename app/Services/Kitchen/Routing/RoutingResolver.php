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

    private ConfigObservation $observation;

    /** Drop the per-cycle cache (configuration or its observation gaps may have changed). */
    public function refresh(): void
    {
        $this->printers = null;
        $this->items = [];
        $this->observation = new ConfigObservation();
    }

    private function observation(): ConfigObservation
    {
        return $this->observation ??= new ConfigObservation();
    }

    /**
     * Printers known at a time, for station decomposition. Inside a configuration observation gap where a
     * printer changed, both its earlier and later state are offered (a printer counts as Kitchen Display if
     * either state was; both names are listed when it was renamed), and the basis is config_unobserved.
     *
     * @return array{printers: list<array{id: int, name: ?string, kds: bool}>, basis: string}
     */
    public function printersAt(?string $at): array
    {
        $out = [];
        $bases = [];
        foreach ($this->printerHistory() as $history) {
            [$snap, $basis, $alt] = $this->observation()->pick($history, $at);
            if ($basis === 'gone' || ($snap === null && $alt === null)) {
                continue;
            }
            $bases[$basis] = true;
            $states = array_values(array_filter([$snap, $alt]));
            $kds = array_reduce($states, static fn (bool $c, $p) => $c || (bool) $p->kitchen_display, false);
            $names = array_values(array_unique(array_map(static fn ($p) => $p->name, $states)));
            foreach ($names as $name) {
                $out[] = ['id' => (int) $states[0]->quinos_printer_id, 'name' => $name, 'kds' => $kds];
            }
        }

        return ['printers' => $out, 'basis' => $out === [] ? 'none' : self::combine(array_keys($bases))];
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
     * Inside a configuration observation gap where the item or one of its printers changed, every
     * combination of earlier and later states is evaluated: when all give the same printers the basis is
     * unobserved_agreed (and the routing is treated as known), otherwise config_unobserved with the
     * printers of the LATER configuration stored and the candidates listed (never treated as known).
     *
     * @return array{routing_snapshot_id: ?int, routing_basis: string, kds_printer_ids: list<int>, candidates?: list<list<int>>}
     */
    public function kdsPrintersForItem(?int $itemId, ?string $at): array
    {
        if ($itemId === null) {
            return ['routing_snapshot_id' => null, 'routing_basis' => 'none', 'kds_printer_ids' => []];
        }
        $this->loadItems([$itemId]);
        [$item, $basis, $alt] = $this->observation()->pick($this->items[$itemId] ?? [], $at);
        if ($basis === 'none' || $basis === 'gone' || ($item === null && $alt === null)) {
            return ['routing_snapshot_id' => null, 'routing_basis' => 'none', 'kds_printer_ids' => []];
        }
        $bases = [$basis => true];
        $sets = [];
        foreach (array_values(array_filter([$item, $alt])) as $state) {
            foreach ($this->printerSets($state, $at, $bases) as $set) {
                $sets[implode(',', $set)] = $set;
            }
        }
        $latest = $alt ?? $item;
        $combined = self::combine(array_keys($bases));
        if ($combined === ConfigObservation::UNOBSERVED && count($sets) === 1) {
            $combined = ConfigObservation::AGREED;
        }
        $out = ['routing_snapshot_id' => (int) $latest->id, 'routing_basis' => $combined,
            'kds_printer_ids' => $combined === ConfigObservation::UNOBSERVED ? $this->printerSets($latest, $at, $bases, true)[0] : array_values(reset($sets))];
        if ($combined === ConfigObservation::UNOBSERVED) {
            $out['candidates'] = array_values($sets);
        }

        return $out;
    }

    /**
     * Kitchen Display printer sets of one item state, one per combination of its printers' candidate states.
     *
     * @param array<string, true> $bases collects the bases met
     * @return list<list<int>>
     */
    private function printerSets(ItemRoutingSnapshot $item, ?string $at, array &$bases, bool $latestOnly = false): array
    {
        $sets = [[]];
        foreach ([1, 2, 3, 4] as $slot) {
            $pid = $item->{"printer{$slot}_id"};
            if ($pid === null) {
                continue;
            }
            [$printer, $basis, $alt] = $this->observation()->pick($this->printerHistory()[(int) $pid] ?? [], $at);
            $bases[$basis] = true;
            $states = $latestOnly ? [$alt ?? $printer] : array_values(array_filter([$printer, $alt], static fn ($p) => $p !== null));
            $flags = array_values(array_unique(array_map(static fn ($p) => $p !== null && (bool) $p->kitchen_display, $states ?: [null])));
            $next = [];
            foreach ($sets as $set) {
                foreach ($flags as $on) {
                    $next[] = $on ? array_values(array_unique([...$set, (int) $pid])) : $set;
                }
            }
            $sets = $next;
        }
        $out = [];
        foreach ($sets as $set) {
            sort($set);
            $out[implode(',', $set)] = $set;
        }

        return array_values($out);
    }

    /** One basis for several entities: the least certain wins. */
    public static function combine(array $bases): string
    {
        foreach (['none', 'current_config', ConfigObservation::UNOBSERVED, ConfigObservation::BRACKETED] as $b) {
            if (in_array($b, $bases, true)) {
                return $b;
            }
        }

        return in_array('gone', $bases, true) && count($bases) === 1 ? 'none' : ConfigObservation::OBSERVED;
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
}
