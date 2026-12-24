<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\PrinterSnapshot;

/**
 * Phase 6C.2C: Back Office configuration saves, read from the collected Quinos activity log
 * (kitchen_activity_events, event type backoffice_save). Read-only; the application database only.
 *
 * Three stages are kept apart (phase6c2c-implementation.md, Part 1):
 *  1. saved             a "SAVE / UPDATE: <label>" row: the Back Office wrote the change at that time;
 *  2. potentially loaded Quinos terminals keep the printers and items they loaded at start-up, and the log has
 *                       no start-up or reload event, so a terminal may use a saved change at any time after the
 *                       save. This class never says when a terminal loaded it;
 *  3. observed in use   only kitchen records show it (ExpectedRouting::provenOn, terminalAdopted).
 *
 * Format, verified on the local copy (23 Dec 2026) against the portal's snapshots, every printer and item routing
 * change of the period had a save and no unchanged printer was saved:
 *  - printers: "name" when the printer's code equals its name, otherwise "name-code" ("cake printer -Cake Printer");
 *  - items:    "name-code" ("Take Away Food-MF-15").
 * The portal stores neither code, so a save is attributed to an entity only when its label is exactly a known
 * name, or a known name followed by "-", and that name belongs to exactly ONE printer or item (names of every
 * observed state, printers and items together). Anything else is ambiguous and is not used.
 *
 * The only conclusion drawn: a line sent before the FIRST save of an entity inside an observation gap (by more
 * than the clock tolerance) was sent with the entity's earlier configuration. A save is never taken to mean that
 * a terminal used the new configuration.
 */
final class ConfigChangeLog
{
    public const PRINTER = 'printer';

    public const ITEM = 'item';

    /** @var array<string, list<array{at: string, terminal: ?string, label: string, event: int, screen: ?string}>> per gap */
    private array $saves = [];

    /** @var array<string, list<array{type: string, id: int}>>|null name => entities */
    private ?array $names = null;

    /**
     * Saves attributed to this entity inside [from, to], oldest first.
     *
     * @return list<array{at: string, terminal: ?string, label: string, event: int, screen: ?string}>
     */
    public function savesOf(string $type, int $id, string $from, string $to): array
    {
        return array_values(array_filter($this->savesIn($from, $to), function (array $s) use ($type, $id) {
            $hits = $this->entitiesFor($s['label']);

            return count($hits) === 1 && $hits[0] === ['type' => $type, 'id' => $id];
        }));
    }

    /**
     * Every save inside [from, to] with its attribution (for the investigation and the documentation).
     *
     * @return list<array{at: string, terminal: ?string, label: string, event: int, screen: ?string, entity: ?array{type: string, id: int}, ambiguous: bool}>
     */
    public function attributed(string $from, string $to): array
    {
        return array_map(function (array $s) {
            $hits = $this->entitiesFor($s['label']);

            return $s + ['entity' => count($hits) === 1 ? $hits[0] : null, 'ambiguous' => count($hits) > 1];
        }, $this->savesIn($from, $to));
    }

    /** @return list<array{type: string, id: int}> */
    public function entitiesFor(string $label): array
    {
        $names = $this->names();
        $hits = [];
        foreach ([$label, ...$this->prefixes($label)] as $candidate) {
            foreach ($names[$candidate] ?? [] as $e) {
                $hits[$e['type'] . ':' . $e['id']] = $e;
            }
        }

        return array_values($hits);
    }

    /** Every prefix of the label that ends just before a "-" ("a-b-c" → "a", "a-b"). */
    private function prefixes(string $label): array
    {
        $out = [];
        $offset = 0;
        while (($pos = strpos($label, '-', $offset)) !== false) {
            $out[] = substr($label, 0, $pos);
            $offset = $pos + 1;
        }

        return $out;
    }

    /** @return array<string, list<array{type: string, id: int}>> */
    private function names(): array
    {
        if ($this->names !== null) {
            return $this->names;
        }
        $names = [];
        $add = static function (string $type, int $id, ?string $name) use (&$names) {
            if ($name === null || $name === '') {
                return;
            }
            $e = ['type' => $type, 'id' => $id];
            if (! in_array($e, $names[$name] ?? [], true)) {
                $names[$name][] = $e;
            }
        };
        foreach (PrinterSnapshot::query()->distinct()->get(['quinos_printer_id', 'name']) as $p) {
            $add(self::PRINTER, (int) $p->quinos_printer_id, $p->name);
        }
        foreach (ItemRoutingSnapshot::query()->distinct()->get(['quinos_item_id', 'name']) as $i) {
            $add(self::ITEM, (int) $i->quinos_item_id, $i->name);
        }

        return $this->names = $names;
    }

    /** @return list<array{at: string, terminal: ?string, label: string, event: int, screen: ?string}> */
    private function savesIn(string $from, string $to): array
    {
        $key = $from . '|' . $to;
        if (isset($this->saves[$key])) {
            return $this->saves[$key];
        }
        $rows = ActivityEvent::query()->whereIn('event_type', ['backoffice_save', 'printer_maintenance', 'item_maintenance'])
            ->where('source_at', '>=', $from)->where('source_at', '<=', $to)->orderBy('quinos_activity_log_id')
            ->get(['quinos_activity_log_id', 'event_type', 'description_raw', 'terminal', 'source_at']);
        $screen = [];
        $out = [];
        foreach ($rows as $r) {
            $terminal = $r->terminal === null ? null : trim((string) $r->terminal);
            if ($r->event_type !== 'backoffice_save') {
                $screen[(string) $terminal] = $r->event_type === 'printer_maintenance' ? self::PRINTER : self::ITEM;

                continue;
            }
            $raw = (string) $r->description_raw;
            if (! str_starts_with($raw, 'SAVE / UPDATE: ')) {
                continue;   // a format not verified: not used
            }
            $out[] = ['at' => $r->source_at->format('Y-m-d H:i:s'), 'terminal' => $terminal, 'label' => substr($raw, strlen('SAVE / UPDATE: ')),
                'event' => (int) $r->quinos_activity_log_id, 'screen' => $screen[(string) $terminal] ?? null];
        }

        return $this->saves[$key] = $out;
    }
}
