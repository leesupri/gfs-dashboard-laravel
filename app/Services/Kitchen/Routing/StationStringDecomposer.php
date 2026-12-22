<?php

namespace App\Services\Kitchen\Routing;

/**
 * Splits a Quinos kitchen-line station string into printers (docs/kitchen-operations/station-routing.md, 3).
 *
 * Quinos writes the Kitchen Display printer names concatenated with NO separator
 * ("asian printerKITCHEN PRINTER") and its own station screen matches by substring. Here names
 * are compared byte for byte (case-sensitive, spaces kept) and the whole string must be tiled
 * by known names. Quinos' substring behaviour is never reproduced, and nothing is guessed:
 *
 *   exact            exactly one tiling by the Kitchen Display printers of that time
 *   ambiguous        more than one tiling, including a printer name that equals a concatenation of
 *                    others ("BarGrill" = "Bar" + "Grill"): candidates listed, no printer chosen
 *   truncated        the string is at Quinos' 255-character limit and ends in part of a printer name
 *   config_mismatch  only a tiling that uses printers not flagged Kitchen Display at that time
 *   unknown          no tiling (renamed or deleted printer); the raw text is kept, and `segments`
 *                    shows which parts match a known name, as a hint only
 *   empty            no station text
 *
 * Phase 2 change: an exact single-name match no longer wins over another tiling. Both readings
 * are equally possible from the string alone; the station resolver may settle it with the item
 * routing in force at send time, never by preference.
 */
final class StationStringDecomposer
{
    private const MAX_TILINGS = 10;

    /** tbl_kitchen_order_lines.station is varchar(255): a longer concatenation is cut. */
    public const TRUNCATION_LENGTH = 255;

    /**
     * @param list<array{id: int, name: ?string, kds: bool}> $printers printers valid at send time
     * @return array{status: string, printer_ids: list<int>, candidates: list<list<int>>, segments: list<array{text: string, printer_id: ?int}>}
     */
    public function decompose(?string $raw, array $printers): array
    {
        $raw = (string) $raw;
        $out = fn (string $status, array $ids = [], array $candidates = [], array $segments = []) => [
            'status' => $status, 'printer_ids' => $ids, 'candidates' => $candidates, 'segments' => $segments];
        if ($raw === '') {
            return $out('empty');
        }

        $named = array_values(array_filter($printers, static fn ($p) => (string) ($p['name'] ?? '') !== ''));
        $kds = array_values(array_filter($named, static fn ($p) => (bool) $p['kds']));

        $kdsTilings = $this->tilings($raw, $kds);
        if (count($kdsTilings) === 1) {
            return $out('exact', $kdsTilings[0]);
        }
        if (count($kdsTilings) > 1) {
            return $out('ambiguous', [], $kdsTilings);
        }
        if (strlen($raw) >= self::TRUNCATION_LENGTH) {
            $cut = $this->truncatedTilings($raw, $kds);
            if ($cut !== []) {
                return $out('truncated', count($cut) === 1 ? $cut[0] : [], $cut);
            }
        }

        $allTilings = $this->tilings($raw, $named);
        if (count($allTilings) === 1) {
            return $out('config_mismatch', $allTilings[0]);
        }
        if (count($allTilings) > 1) {
            return $out('ambiguous', [], $allTilings);
        }

        return $out('unknown', [], [], $this->segments($raw, $named));
    }

    /**
     * Every way to write $raw as a concatenation of printer names (capped).
     *
     * @return list<list<int>>
     */
    private function tilings(string $raw, array $printers, bool $allowPartialEnd = false): array
    {
        $len = strlen($raw);
        $memo = [];
        $walk = function (int $pos) use (&$walk, &$memo, $raw, $len, $printers, $allowPartialEnd): array {
            if ($pos === $len) {
                return [[]];
            }
            if (isset($memo[$pos])) {
                return $memo[$pos];
            }
            $out = [];
            foreach ($printers as $p) {
                $name = (string) $p['name'];
                $n = strlen($name);
                if ($n > 0 && $pos + $n <= $len && substr_compare($raw, $name, $pos, $n) === 0) {
                    foreach ($walk($pos + $n) as $rest) {
                        $out[] = array_merge([(int) $p['id']], $rest);
                        if (count($out) >= self::MAX_TILINGS) {
                            break 2;
                        }
                    }
                } elseif ($allowPartialEnd && $n > $len - $pos && strncmp(substr($raw, $pos), $name, $len - $pos) === 0) {
                    $out[] = [(int) $p['id']];   // the cut-off last name
                    if (count($out) >= self::MAX_TILINGS) {
                        break;
                    }
                }
            }

            return $memo[$pos] = $out;
        };

        return $walk(0);
    }

    /** Tilings whose last name is cut off at the column limit (at least one whole name before it). */
    private function truncatedTilings(string $raw, array $printers): array
    {
        return array_values(array_filter($this->tilings($raw, $printers, true), static fn ($t) => count($t) >= 2));
    }

    /**
     * Hint for an unresolved string: the split that matches the most characters to known names
     * (fewest unmatched bytes, then fewest pieces). Never used as routing.
     *
     * @return list<array{text: string, printer_id: ?int}>
     */
    private function segments(string $raw, array $printers): array
    {
        $len = strlen($raw);
        // best[i] = [unmatched bytes, pieces, previous position, printer id] for the prefix ending at i
        $best = [0 => [0, 0, null, null]];
        for ($i = 0; $i < $len; $i++) {
            if (! isset($best[$i])) {
                continue;
            }
            [$u, $k] = $best[$i];
            self::keepBetter($best, $i + 1, [$u + 1, $k + 1, $i, null]);
            foreach ($printers as $p) {
                $name = (string) $p['name'];
                $n = strlen($name);
                if ($n > 0 && $i + $n <= $len && substr_compare($raw, $name, $i, $n) === 0) {
                    self::keepBetter($best, $i + $n, [$u, $k + 1, $i, (int) $p['id']]);
                }
            }
        }
        $pieces = [];
        for ($at = $len; $at > 0; $at = $best[$at][2]) {
            $pieces[] = ['from' => $best[$at][2], 'to' => $at, 'printer_id' => $best[$at][3]];
        }
        $out = [];
        foreach (array_reverse($pieces) as $p) {
            $text = substr($raw, $p['from'], $p['to'] - $p['from']);
            $last = array_key_last($out);
            if ($p['printer_id'] === null && $last !== null && $out[$last]['printer_id'] === null) {
                $out[$last]['text'] .= $text;   // join consecutive unmatched bytes
            } else {
                $out[] = ['text' => $text, 'printer_id' => $p['printer_id']];
            }
        }

        return $out;
    }

    /** @param array<int, array{0: int, 1: int, 2: ?int, 3: ?int}> $best */
    private static function keepBetter(array &$best, int $at, array $cand): void
    {
        if (! isset($best[$at]) || $cand[0] < $best[$at][0] || ($cand[0] === $best[$at][0] && $cand[1] < $best[$at][1])) {
            $best[$at] = $cand;
        }
    }
}
