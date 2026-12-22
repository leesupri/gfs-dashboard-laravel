<?php

namespace App\Services\Kitchen\Routing;

/**
 * Splits a Quinos kitchen-line station string into printers (docs/kitchen-operations/station-routing.md, 3).
 *
 * Quinos writes the Kitchen Display printer names concatenated with NO separator
 * ("asian printerKITCHEN PRINTER") and its own station screen matches by substring. Here names
 * are compared byte for byte (case-sensitive, spaces kept) and the whole string must be tiled
 * by names. Quinos' substring behaviour is never reproduced, and nothing is guessed:
 *
 *   exact            one name equals the string, or exactly one tiling by KDS printers
 *   ambiguous        more than one tiling (candidates listed, no printer chosen)
 *   config_mismatch  only a tiling that uses printers not flagged Kitchen Display at that time
 *   unknown          no tiling (renamed or deleted printer, or truncation)
 *   empty            no station text
 */
final class StationStringDecomposer
{
    private const MAX_TILINGS = 10;

    /**
     * @param list<array{id: int, name: ?string, kds: bool}> $printers printers valid at send time
     * @return array{status: string, printer_ids: list<int>, candidates: list<list<int>>}
     */
    public function decompose(?string $raw, array $printers): array
    {
        $raw = (string) $raw;
        if ($raw === '') {
            return ['status' => 'empty', 'printer_ids' => [], 'candidates' => []];
        }

        $named = array_values(array_filter($printers, static fn ($p) => (string) ($p['name'] ?? '') !== ''));
        $kds = array_values(array_filter($named, static fn ($p) => (bool) $p['kds']));

        $exact = array_values(array_filter($kds, static fn ($p) => $p['name'] === $raw));
        $kdsTilings = $this->tilings($raw, $kds);
        if (count($exact) === 1) {
            return ['status' => 'exact', 'printer_ids' => [(int) $exact[0]['id']],
                'candidates' => array_values(array_filter($kdsTilings, static fn ($t) => $t !== [(int) $exact[0]['id']]))];
        }
        if (count($kdsTilings) === 1) {
            return ['status' => 'exact', 'printer_ids' => $kdsTilings[0], 'candidates' => []];
        }
        if (count($kdsTilings) > 1) {
            return ['status' => 'ambiguous', 'printer_ids' => [], 'candidates' => $kdsTilings];
        }

        $allTilings = $this->tilings($raw, $named);
        if (count($allTilings) === 1) {
            return ['status' => 'config_mismatch', 'printer_ids' => $allTilings[0], 'candidates' => []];
        }
        if (count($allTilings) > 1) {
            return ['status' => 'ambiguous', 'printer_ids' => [], 'candidates' => $allTilings];
        }

        return ['status' => 'unknown', 'printer_ids' => [], 'candidates' => []];
    }

    /**
     * Every way to write $raw as a concatenation of printer names (capped).
     *
     * @return list<list<int>>
     */
    private function tilings(string $raw, array $printers): array
    {
        $len = strlen($raw);
        $memo = [];
        $walk = function (int $pos) use (&$walk, &$memo, $raw, $len, $printers): array {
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
                }
            }

            return $memo[$pos] = $out;
        };

        return $walk(0);
    }
}
