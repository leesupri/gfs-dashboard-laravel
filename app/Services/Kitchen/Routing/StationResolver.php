<?php

namespace App\Services\Kitchen\Routing;

/**
 * Resolves a kitchen line's station text to Quinos printers and portal stations, deterministically
 * (station-routing.md, 3 and 4).
 *
 *  1. The text is `station`, or `printerName` when the station is empty. It is kept unchanged.
 *  2. It is tiled byte for byte by the printer names known AT SEND TIME (configuration snapshots).
 *     Before the first snapshot the earliest observed names are used, and the result is Uncertain:
 *     today's configuration is never presented as confirmed historical routing.
 *  3. Several tilings stay ambiguous. The only evidence allowed to settle them is the linked sales
 *     line's item routing IN FORCE at send time: when exactly one candidate equals its Kitchen Display
 *     printers, that candidate is taken (Inferred, rule STATION_RESOLVE@2). Current routing is shown
 *     as a hint but never settles it.
 *  4. Printers are mapped to portal stations with the assignments in force at send time; an
 *     assignment made later is shown separately as "current mapping".
 */
final class StationResolver
{
    public const RULE = 'STATION_RESOLVE@2';

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    public function __construct(
        private readonly ConfigTimeline $timeline,
        private readonly StationMap $map,
        private readonly StationStringDecomposer $decomposer = new StationStringDecomposer(),
    ) {
    }

    public function timeline(): ConfigTimeline
    {
        return $this->timeline;
    }

    public function map(): StationMap
    {
        return $this->map;
    }

    /**
     * @param array{ids: list<int>, basis: string}|null $expectedKds the linked sales line's Kitchen Display printers at send time
     * @return array<string, mixed>
     */
    public function resolve(?string $stationRaw, ?string $printerNameRaw, ?string $at, ?array $expectedKds = null): array
    {
        $field = (string) $stationRaw !== '' ? 'station' : ((string) $printerNameRaw !== '' ? 'printerName' : 'station');
        $raw = $field === 'station' ? (string) $stationRaw : (string) $printerNameRaw;
        $known = $this->timeline->printersAt($at);
        $key = sha1($raw . "\0" . json_encode($known));
        $d = $this->cache[$key] ??= $this->decomposer->decompose($raw, $known['printers']);
        $byId = [];
        foreach ($known['printers'] as $p) {
            $byId[$p['id']] = $p;
        }

        $status = $d['status'];
        $ids = $d['printer_ids'];
        $hint = null;
        if (in_array($status, ['ambiguous', 'truncated'], true) && count($d['candidates']) > 1 && $expectedKds !== null) {
            $match = array_values(array_filter($d['candidates'], static fn ($c) => self::sameSet($c, $expectedKds['ids'])));
            if (count($match) === 1 && ConfigObservation::confirmed($expectedKds['basis'])) {
                $status = 'resolved_by_item_routing';
                $ids = $match[0];
            } elseif (count($match) === 1) {
                $hint = 'The item\'s current routing matches candidate ' . $this->names($match[0], $byId)
                    . ', but that routing was observed after the send, so it does not settle the ambiguity.';
            }
        }

        $basis = $known['basis'];
        $class = match (true) {
            $status === 'empty' || $basis === 'none' => 'unavailable',
            $status === 'exact' && ConfigObservation::confirmed($basis), $status === 'resolved_by_item_routing' => 'inferred',
            default => 'uncertain',
        };

        $stations = [];
        $unmapped = [];
        $mappingBases = [];
        foreach ($ids as $pid) {
            $m = $this->map->forPrinter($pid, $at);
            $mappingBases[$m['basis']] = true;
            if ($m['entries'] === []) {
                $unmapped[] = $pid;
            }
            foreach ($m['entries'] as $e) {
                $stations[] = ['station_id' => $e['station']->id, 'code' => $e['station']->code, 'name' => $e['station']->name,
                    'role' => $e['role'], 'printer_id' => $pid, 'basis' => $m['basis']];
            }
        }

        return [
            'field' => $field, 'raw' => $raw, 'status' => $status, 'basis' => $basis, 'class' => $class,
            'printer_ids' => $ids, 'printers' => array_map(fn ($id) => $byId[$id] ?? ['id' => $id, 'name' => null, 'kds' => false, 'active' => false], $ids),
            'candidates' => array_map(fn ($c) => ['ids' => $c, 'label' => $this->names($c, $byId)], $d['candidates']),
            'segments' => $d['segments'], 'stations' => $stations, 'unmapped_printer_ids' => $unmapped,
            'summary' => $this->summary($status, $raw, $ids, $d, $byId, $basis) . ($hint ? ' ' . $hint : ''),
            'rule' => self::RULE,
        ];
    }

    private function summary(string $status, string $raw, array $ids, array $d, array $byId, string $basis): string
    {
        $names = $this->names($ids, $byId);
        $text = match ($status) {
            'exact' => "Station text names {$names}.",
            'resolved_by_item_routing' => "Station text has several readings; the item's routing in force at send time matches only {$names}.",
            'ambiguous' => 'Station text has ' . count($d['candidates']) . ' readings (' . implode(' / ', array_map(fn ($c) => $this->names($c, $byId), $d['candidates']))
                . '). No printer is chosen.',
            'truncated' => 'Station text is cut at Quinos\' ' . StationStringDecomposer::TRUNCATION_LENGTH . '-character limit; the last printer name is incomplete.',
            'config_mismatch' => "Station text names {$names}, which was not flagged Kitchen Display at that time.",
            'unknown' => 'Station text matches no printer name known at that time (renamed or removed printer?). The text is kept as recorded.',
            default => 'No station text recorded.',
        };
        if ($basis === 'current_config' && $status !== 'empty') {
            $text .= ' Printer names come from configuration observed after the send, so this is not confirmed for that time.';
        }

        return $text;
    }

    private function names(array $ids, array $byId): string
    {
        return $ids === [] ? '—' : implode(' + ', array_map(static fn ($id) => '"' . ($byId[$id]['name'] ?? ('printer ' . $id)) . '"', $ids));
    }

    private static function sameSet(array $a, array $b): bool
    {
        $a = array_map('intval', $a);
        $b = array_map('intval', $b);
        sort($a);
        sort($b);

        return $a === $b && $a !== [];
    }
}
