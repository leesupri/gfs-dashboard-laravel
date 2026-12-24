<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\CollectorState;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\TerminalSnapshot;
use App\Services\Kitchen\Sync\ConfigSync;
use Illuminate\Support\Carbon;

/**
 * Quinos printer, item and terminal configuration over time, from the LOCAL snapshots only
 * (database-design.md, 2.1). Read-only; one instance per request or check run.
 *
 * Every lookup returns its basis:
 *   snapshot_at_send    a snapshot covering that time was observed
 *   snapshot_bracketed  inside a configuration observation gap (collector outage), the same snapshot
 *                       before and after it (ConfigObservation; treated as known)
 *   config_unobserved   inside an observation gap the entity changed: the earlier state is returned,
 *                       the later one is a candidate too (stateAt), and the result is never confirmed
 *   current_config      the time precedes the first snapshot: the earliest observed configuration is
 *                       shown, but it was observed AFTER that time and is never treated as confirmed
 *   none                no snapshot of that entity at all
 *   gone                the entity's last snapshot ended before that time
 */
final class ConfigTimeline
{
    /** @var array<int, list<PrinterSnapshot>>|null */
    private ?array $printers = null;

    /** @var array<int, list<ItemRoutingSnapshot>> */
    private array $items = [];

    /** @var array<string, list<TerminalSnapshot>>|null keyed by exact name */
    private ?array $terminals = null;

    /** @var array<int, PrinterSnapshot>|null */
    private ?array $current = null;

    private ?ConfigObservation $observation = null;

    public function observation(): ConfigObservation
    {
        return $this->observation ??= new ConfigObservation();
    }

    /** @return array<int, list<PrinterSnapshot>> */
    public function printerHistories(): array
    {
        if ($this->printers === null) {
            $this->printers = [];
            foreach (PrinterSnapshot::query()->orderBy('observed_from')->orderBy('id')->get() as $s) {
                $this->printers[(int) $s->quinos_printer_id][] = $s;
            }
        }

        return $this->printers;
    }

    /** @return array<string, list<TerminalSnapshot>> */
    public function terminalHistories(): array
    {
        if ($this->terminals === null) {
            $this->terminals = [];
            foreach (TerminalSnapshot::query()->orderBy('observed_from')->orderBy('id')->get() as $s) {
                $this->terminals[(string) $s->name][] = $s;
            }
        }

        return $this->terminals;
    }

    /** @return array{0: ?PrinterSnapshot, 1: string} */
    public function printerAt(int $id, ?string $at): array
    {
        return $this->pickOne($this->printerHistories()[$id] ?? [], $at);
    }

    /** @return array{0: ?PrinterSnapshot, 1: string, 2: ?PrinterSnapshot} with the later candidate inside a gap */
    public function printerStateAt(int $id, ?string $at): array
    {
        return $this->observation()->pick($this->printerHistories()[$id] ?? [], $at);
    }

    /** @return array{0: ?ItemRoutingSnapshot, 1: string, 2: ?ItemRoutingSnapshot} with the later candidate inside a gap */
    public function itemStateAt(int $itemId, ?string $at): array
    {
        $this->loadItems([$itemId]);

        return $this->observation()->pick($this->items[$itemId] ?? [], $at);
    }

    /** @return array<int, PrinterSnapshot> the current (latest) snapshot of every printer ever observed */
    public function currentPrinters(): array
    {
        return $this->current ??= array_map(static fn (array $h) => end($h), $this->printerHistories());
    }

    /**
     * Printers known at a time, for station decomposition.
     *
     * @return array{printers: list<array{id: int, name: ?string, kds: bool, active: bool}>, basis: string}
     */
    public function printersAt(?string $at): array
    {
        $out = [];
        $bases = [];
        foreach ($this->printerHistories() as $id => $history) {
            [$snap, $basis, $alt] = $this->observation()->pick($history, $at);
            $states = array_values(array_filter([$snap, $alt]));
            if ($basis === 'gone' || $states === []) {
                continue;
            }
            $bases[$basis] = true;
            // Inside an observation gap where the printer changed, both states are candidates.
            $kds = array_reduce($states, static fn (bool $c, $p) => $c || (bool) $p->kitchen_display, false);
            $active = array_reduce($states, static fn (bool $c, $p) => $c || (bool) $p->active, false);
            foreach (array_values(array_unique(array_map(static fn ($p) => $p->name, $states))) as $name) {
                $out[] = ['id' => (int) $id, 'name' => $name, 'kds' => $kds, 'active' => $active];
            }
        }

        return ['printers' => $out, 'basis' => $out === [] ? 'none' : RoutingResolver::combine(array_keys($bases))];
    }

    /** Preload item histories (one query per 500 items). */
    public function loadItems(array $itemIds): void
    {
        $missing = array_values(array_diff(array_unique(array_filter(array_map('intval', $itemIds))), array_keys($this->items)));
        foreach (array_chunk($missing, 500) as $chunk) {
            foreach ($chunk as $id) {
                $this->items[$id] = [];
            }
            foreach (ItemRoutingSnapshot::query()->whereIn('quinos_item_id', $chunk)->orderBy('observed_from')->orderBy('id')->get() as $s) {
                $this->items[(int) $s->quinos_item_id][] = $s;
            }
        }
    }

    /** @return array{0: ?ItemRoutingSnapshot, 1: string} */
    public function itemAt(int $itemId, ?string $at): array
    {
        $this->loadItems([$itemId]);

        return $this->pickOne($this->items[$itemId] ?? [], $at);
    }

    /** @return list<ItemRoutingSnapshot> */
    public function itemHistory(int $itemId): array
    {
        $this->loadItems([$itemId]);

        return $this->items[$itemId] ?? [];
    }

    /** A POS terminal by its exact name (tbl_sales_lines.createdAt; trailing spaces kept). */
    public function terminalAt(?string $name, ?string $at): array
    {
        if ($name === null || $name === '') {
            return [null, 'none'];
        }

        return $this->pickOne($this->terminalHistories()[$name] ?? [], $at);
    }

    /** @return array<string, TerminalSnapshot> current snapshot of every terminal still present */
    public function currentTerminals(): array
    {
        $out = [];
        foreach ($this->terminalHistories() as $name => $h) {
            $last = end($h);
            if ($last->observed_to === null) {
                $out[$name] = $last;
            }
        }

        return $out;
    }

    /**
     * Configuration changes within ±$seconds of a time that affect an item's Kitchen Display
     * routing: its own snapshot boundaries and the Kitchen Display flag of the printers in its slots.
     *
     * @return list<array{entity: string, id: int, at: string}>
     */
    public function changesNear(int $itemId, string $at, int $seconds): array
    {
        return $this->changesBetween($itemId, Carbon::parse($at)->subSeconds($seconds)->format('Y-m-d H:i:s'),
            Carbon::parse($at)->addSeconds($seconds)->format('Y-m-d H:i:s'));
    }

    /**
     * Configuration changes observed between two times (inclusive) that affect an item's Kitchen Display
     * routing: its own snapshot boundaries and the Kitchen Display flag of the printers in its slots.
     *
     * @return list<array{entity: string, id: int, at: string}>
     */
    public function changesBetween(int $itemId, string $from, string $to): array
    {
        $out = [];
        $history = $this->itemHistory($itemId);
        foreach (array_slice($history, 1) as $s) {   // the first snapshot is the start of monitoring, not a change
            $t = $s->observed_from->format('Y-m-d H:i:s');
            if ($t >= $from && $t <= $to) {
                $out[] = ['entity' => 'item', 'id' => $itemId, 'at' => $t];
            }
        }
        $printerIds = [];
        foreach ($history as $s) {
            foreach (range(1, 6) as $slot) {
                if ($s->{"printer{$slot}_id"} !== null) {
                    $printerIds[(int) $s->{"printer{$slot}_id"}] = true;
                }
            }
        }
        foreach (array_keys($printerIds) as $pid) {
            $prev = null;
            foreach ($this->printerHistories()[$pid] ?? [] as $s) {
                $t = $s->observed_from->format('Y-m-d H:i:s');
                if ($prev !== null && $prev->kitchen_display !== $s->kitchen_display && $t >= $from && $t <= $to) {
                    $out[] = ['entity' => 'printer', 'id' => $pid, 'at' => $t];
                }
                $prev = $s;
            }
        }

        return $out;
    }

    /** When the configuration was last read successfully, and whether that is recent enough. */
    public function freshness(int $staleAfterSeconds, string $now): array
    {
        $last = CollectorState::query()->find(ConfigSync::STREAM)?->last_success_at;
        $age = $last === null ? null : (int) Carbon::parse($now)->diffInSeconds($last, true);

        return ['last_success_at' => $last?->format('Y-m-d H:i:s'), 'age_seconds' => $age,
            'state' => $last === null ? 'unavailable' : ($age > $staleAfterSeconds ? 'stale' : 'fresh')];
    }

    /**
     * Gap-aware single snapshot: inside an observation gap where the entity changed, the earlier state (or,
     * before its first snapshot, the first one) with basis config_unobserved.
     *
     * @return array{0: mixed, 1: string}
     */
    private function pickOne(array $history, ?string $at): array
    {
        [$s, $basis, $alt] = $this->observation()->pick($history, $at);

        return [$s ?? ($basis === ConfigObservation::UNOBSERVED ? $alt : null), $basis];
    }

    /**
     * Gap-unaware lookup (the snapshot whose observed interval contains the time), kept for callers that
     * only need the recorded interval.
     *
     * @template T of PrinterSnapshot|ItemRoutingSnapshot|TerminalSnapshot
     * @param list<T> $history ordered by observed_from
     * @return array{0: T|null, 1: string}
     */
    public static function pick(array $history, ?string $at): array
    {
        if ($history === []) {
            return [null, 'none'];
        }
        if ($at === null) {
            return [end($history), 'current_config'];
        }
        foreach ($history as $s) {
            $from = $s->observed_from->format('Y-m-d H:i:s');
            $to = $s->observed_to?->format('Y-m-d H:i:s');
            if ($from <= $at && ($to === null || $at < $to)) {
                return [$s, 'snapshot_at_send'];
            }
        }
        $last = end($history);
        if ($last->observed_to !== null && $at >= $last->observed_to->format('Y-m-d H:i:s')) {
            return [null, 'gone'];
        }

        return [$history[0], 'current_config'];
    }
}
