<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\TerminalSnapshot;

/**
 * Expected routing of one item from its slots (quinos-integration.md, 2.2 and 9):
 *
 *   Kitchen Display  item Printer 1-4 whose printer has kitchenDisplay = 1. The printer's active
 *                    flag is NOT checked by Quinos, so an inactive KDS printer still receives records.
 *   Paper            item Printer 1-6 equal to one of the sending terminal's Printer 1-10. The paper
 *                    path never reads kitchenDisplay. Whether paper skips an inactive printer is not
 *                    verified, and the connect-all-printers variant is not verified either: both are
 *                    reported as undetermined, never as routed.
 *
 * A missing Kitchen Display route is never reported as a missing paper route, and the reverse.
 */
final class ItemRouting
{
    public function __construct(private readonly ConfigTimeline $timeline)
    {
    }

    /**
     * @return array{slots: list<array<string, mixed>>, kds_printer_ids: list<int>, kds_slot56_ids: list<int>,
     *   unknown_printer_ids: list<int>, inactive_printer_ids: list<int>, slot_printer_ids: list<int>, slots_1_4_full: bool, printer_basis: string}
     */
    public function analyse(ItemRoutingSnapshot $item, ?string $at): array
    {
        $slots = [];
        $kds = $kds56 = $unknown = $inactive = $ids = [];
        $bases = [];
        foreach (range(1, 6) as $slot) {
            $pid = $item->{"printer{$slot}_id"};
            if ($pid === null) {
                continue;
            }
            $pid = (int) $pid;
            if ($at === null) {
                $p = $this->timeline->currentPrinters()[$pid] ?? null;
                $p = $p !== null && $p->observed_to === null ? $p : null;   // a printer removed from Quinos is unknown now
                $basis = 'current_config';
            } else {
                [$p, $basis] = $this->timeline->printerAt($pid, $at);
            }
            $bases[$basis] = true;
            $known = $p !== null;
            $isKds = $known && (bool) $p->kitchen_display;
            $slots[] = ['slot' => $slot, 'printer_id' => $pid, 'name' => $p?->name, 'known' => $known, 'active' => $known ? (bool) $p->active : null,
                'kds' => $isKds, 'kds_route' => $isKds && $slot <= 4, 'kds_ignored' => $isKds && $slot >= 5];
            $ids[] = $pid;
            if (! $known) {
                $unknown[] = $pid;
            } elseif (! $p->active) {
                $inactive[] = $pid;
            }
            if ($isKds && $slot <= 4) {
                $kds[] = $pid;
            } elseif ($isKds) {
                $kds56[] = $pid;
            }
        }
        $full = count(array_filter($slots, static fn ($s) => $s['slot'] <= 4)) === 4;

        return ['slots' => $slots, 'kds_printer_ids' => array_values(array_unique($kds)), 'kds_slot56_ids' => array_values(array_unique(array_diff($kds56, $kds))),
            'unknown_printer_ids' => array_values(array_unique($unknown)), 'inactive_printer_ids' => array_values(array_unique($inactive)),
            'slot_printer_ids' => array_values(array_unique($ids)), 'slots_1_4_full' => $full,
            'printer_basis' => isset($bases['current_config']) ? 'current_config' : (isset($bases[ConfigObservation::UNOBSERVED]) ? ConfigObservation::UNOBSERVED
                : (isset($bases['none']) || isset($bases['gone']) ? 'none' : (isset($bases[ConfigObservation::BRACKETED]) ? ConfigObservation::BRACKETED : 'snapshot_at_send')))];
    }

    /**
     * Expected paper printers for an item sent from one terminal.
     *
     * @param list<int> $slotPrinterIds item Printer 1-6
     * @return array{state: string, printer_ids: list<int>, checker_printer_id: ?int, note: string}
     */
    public static function paperFor(array $slotPrinterIds, ?TerminalSnapshot $terminal): array
    {
        if ($terminal === null) {
            return ['state' => 'undetermined', 'printer_ids' => [], 'checker_printer_id' => null,
                'note' => 'The sending terminal is not in the configuration snapshots, so its paper printers are unknown.'];
        }
        $checker = $terminal->checker_printer_id !== null ? (int) $terminal->checker_printer_id : null;
        if ($terminal->connect_all_printer) {
            return ['state' => 'undetermined', 'printer_ids' => [], 'checker_printer_id' => $checker,
                'note' => 'The terminal uses Quinos\' connect-all-printers variant, whose paper routing was not verified.'];
        }
        $termPrinters = self::terminalPrinterIds($terminal);
        $paper = array_values(array_intersect($slotPrinterIds, $termPrinters));
        if ($slotPrinterIds === []) {
            return ['state' => 'none', 'printer_ids' => [], 'checker_printer_id' => $checker,
                'note' => 'The item has no printer in Printer 1-6 (a modifier without printers follows its parent).'];
        }

        return $paper === []
            ? ['state' => 'none', 'printer_ids' => [], 'checker_printer_id' => $checker,
                'note' => 'None of the item\'s Printer 1-6 is among this terminal\'s Printer 1-10, so Quinos prints no item ticket for it from this terminal.']
            : ['state' => 'routed', 'printer_ids' => $paper, 'checker_printer_id' => $checker,
                'note' => 'Item Printer 1-6 matched to the terminal\'s Printer 1-10. Whether a ticket actually printed is not observable.'];
    }

    /** @return list<int> */
    public static function terminalPrinterIds(TerminalSnapshot $t): array
    {
        $out = [];
        foreach (range(1, 10) as $i) {
            if ($t->{"printer{$i}_id"} !== null) {
                $out[] = (int) $t->{"printer{$i}_id"};
            }
        }

        return array_values(array_unique($out));
    }
}
