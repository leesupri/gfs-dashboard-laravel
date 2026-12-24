<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\PrinterSnapshot;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use Illuminate\Support\Carbon;

/**
 * Which Kitchen Display printers a sales line was expected to reach, judged at check time with every
 * plausible configuration (Phase 6C.2B, P1-1 and P2-1). Read-only; the application database only.
 *
 * Candidate configurations of a send:
 *  - the routing stored with the sales line when its routing at send time is known (observed, bracketed
 *    by identical observations around an outage, or agreed by every candidate);
 *  - inside a configuration observation gap where the item or one of its printers changed: every
 *    combination of the earlier and later states (ConfigObservation). A printer's Kitchen Display flag
 *    is narrowed by kitchen records naming that printer inside the gap (a record proves the flag was on
 *    when it was written; with one transition, on stays on after it, or was on before it). Terminal
 *    clocks differ, so a record counts only when it is more than evidence_tolerance_seconds away;
 *  - terminal configuration caching: Quinos terminals keep the printer and item configuration they
 *    loaded at start-up (KitchenOrderService.build). After a change observed at a collector read, the
 *    previous routing remains a candidate for routing.terminal_cache_seconds, unless the sending
 *    terminal has shown the new configuration since (a record from that terminal routed the new way).
 *  - Phase 6C.2C: inside a gap, a Back Office save of the item or printer (ConfigChangeLog) dates the change.
 *    A line sent before the FIRST save of the entity in the gap, by more than evidence_tolerance_seconds, was
 *    sent with the earlier state. A save never shows that a terminal used the new state: after it, both states
 *    stay candidates until kitchen records show which one was in use.
 *
 * A missing kitchen record is then:
 *  - confirmed  every candidate routes the line to at least one Kitchen Display printer, without inference;
 *  - probable   the same, but only after narrowing by kitchen-record evidence (an inference);
 *  - possible   some candidates route it and some do not (routing at send time unknown);
 *  - none       no candidate routes it.
 * The printer's active flag is never used: Quinos does not check it (ItemRouting).
 */
final class ExpectedRouting
{
    public const CONFIRMED = 'confirmed';

    public const PROBABLE = 'probable';

    public const POSSIBLE = 'possible';

    public const NONE = 'none';

    /** @var array<string, list<array{at: string, printers: list<int>}>> kitchen records per gap */
    private array $gapRecords = [];

    /** @var array<string, bool> terminal|change => the terminal has shown the configuration after the change */
    private array $adopted = [];

    public function __construct(
        private readonly ConfigTimeline $timeline,
        private readonly int $cacheSeconds,
        private readonly int $changeWindowSeconds,
        private readonly int $toleranceSeconds = 900,
        private ?ConfigChangeLog $log = null,
    ) {
        $this->log ??= new ConfigChangeLog();
    }

    /**
     * @return array{level: string, candidates: list<array{printers: list<int>, label: string}>, printers: list<int>,
     *   reasons: list<string>, evidence: list<string>, basis: string}
     */
    public function evaluate(SalesLineSnapshot $s): array
    {
        $at = $s->source_created_at?->format('Y-m-d H:i:s');
        $itemId = $s->quinos_item_id === null ? null : (int) $s->quinos_item_id;
        $stored = array_values(array_map('intval', (array) ($s->kds_printer_ids ?? [])));
        sort($stored);
        $basis = (string) $s->routing_basis;
        $candidates = [];
        $reasons = [];
        $evidence = [];
        $inferred = false;

        if (ConfigObservation::confirmed($basis) || $itemId === null || $at === null) {
            $candidates[] = ['printers' => $stored, 'label' => 'routing at send time'];
        } elseif ($basis === ConfigObservation::UNOBSERVED) {
            $reasons[] = 'config_unobserved';
            [$candidates, $inferred, $evidence, $logged] = $this->gapCandidates($itemId, $at);
            if ($logged) {
                $reasons[] = 'backoffice_save_after_send';
            }
        } else {
            return ['level' => self::NONE, 'candidates' => [], 'printers' => $stored, 'reasons' => ['routing_basis_unavailable'], 'evidence' => [], 'basis' => $basis];
        }

        if ($itemId !== null && $at !== null && ConfigObservation::confirmed($basis)) {
            $previous = $this->previousRouting($itemId, $at, $s->terminal);
            if ($previous !== null) {
                $reasons[] = 'terminal_may_use_previous_routing';
                $candidates[] = ['printers' => $previous['printers'], 'label' => 'previous routing (terminal not yet shown to use the change at ' . $previous['changed_at'] . ')'];
            }
        }

        $unique = [];
        foreach ($candidates as $c) {
            $unique[implode(',', $c['printers'])] ??= $c;
        }
        $candidates = array_values($unique);
        $routed = array_filter($candidates, static fn ($c) => $c['printers'] !== []);
        $level = match (true) {
            $routed === [] => self::NONE,
            count($routed) < count($candidates) => self::POSSIBLE,
            $inferred => self::PROBABLE,
            default => self::CONFIRMED,
        };
        $union = [];
        foreach ($candidates as $c) {
            $union = [...$union, ...$c['printers']];
        }
        $union = array_values(array_unique($union));
        sort($union);

        return ['level' => $level, 'candidates' => $candidates, 'printers' => $level === self::CONFIRMED && count($candidates) === 1 ? $stored : $union,
            'reasons' => $reasons, 'evidence' => $evidence, 'basis' => $basis];
    }

    /**
     * Candidate printer sets inside an observation gap, narrowed by kitchen-record evidence.
     *
     * @return array{0: list<array{printers: list<int>, label: string}>, 1: bool, 2: list<string>, 3: bool}
     */
    private function gapCandidates(int $itemId, string $at): array
    {
        [$item, , $itemAlt] = $this->timeline->itemStateAt($itemId, $at);
        $gap = $this->timeline->observation()->gapAt($at);
        $inferred = false;
        $logged = false;
        $evidence = [];
        $out = [];
        if ($item !== null && $itemAlt !== null && $gap !== null && ($save = $this->savedAfter(ConfigChangeLog::ITEM, $itemId, $at, $gap)) !== null) {
            $itemAlt = null;   // the item's routing was changed only after this send: its earlier routing applied
            $inferred = $logged = true;
            $evidence[] = "Back Office log: item #{$itemId} (\"{$save['label']}\") was first saved inside the outage at {$save['at']}"
                . ($save['terminal'] ? " on {$save['terminal']}" : '') . ", more than {$this->toleranceSeconds} s after this send, so its earlier routing applied.";
        }
        foreach (array_values(array_filter([$item, $itemAlt])) as $n => $state) {
            $sets = [[]];
            foreach ([1, 2, 3, 4] as $slot) {
                $pid = $state->{"printer{$slot}_id"};
                if ($pid === null) {
                    continue;
                }
                $pid = (int) $pid;
                [$p, , $pAlt] = $this->timeline->printerStateAt($pid, $at);
                $flags = array_values(array_unique(array_map(static fn (?PrinterSnapshot $x) => $x !== null && (bool) $x->kitchen_display,
                    array_values(array_filter([$p, $pAlt], static fn ($x) => $x !== null)) ?: [null])));
                if (count($flags) > 1 && $gap !== null) {
                    $proof = $this->provenOn($pid, $at, $gap, $p, $pAlt);
                    if ($proof !== null) {
                        $flags = [true];
                        $inferred = true;
                        $evidence[] = $proof;
                    } elseif ($p !== null && ($save = $this->savedAfter(ConfigChangeLog::PRINTER, $pid, $at, $gap)) !== null) {
                        $flags = [(bool) $p->kitchen_display];
                        $inferred = $logged = true;
                        $evidence[] = "Back Office log: printer #{$pid} (\"{$save['label']}\") was first saved inside the outage at {$save['at']}"
                            . ($save['terminal'] ? " on {$save['terminal']}" : '') . ", more than {$this->toleranceSeconds} s after this send, so its earlier Kitchen Display flag ("
                            . ($p->kitchen_display ? 'on' : 'off') . ') applied.';
                    }
                }
                $next = [];
                foreach ($sets as $set) {
                    foreach ($flags as $on) {
                        $next[] = $on ? [...$set, $pid] : $set;
                    }
                }
                $sets = $next;
            }
            foreach ($sets as $set) {
                $set = array_values(array_unique($set));
                sort($set);
                $out[] = ['printers' => $set, 'label' => ($itemAlt !== null && $item !== null ? ($n === 0 ? 'item routing before the gap' : 'item routing after the gap')
                    : 'item routing') . ', printer flags ' . ($set === [] ? 'without Kitchen Display' : 'with Kitchen Display ' . implode(',', $set))];
            }
        }

        return [$out, $inferred, array_values(array_unique($evidence)), $logged];
    }

    /**
     * The first Back Office save of this entity inside the gap, when it is later than this send by more than the
     * clock tolerance (the change cannot have reached any terminal before it was saved). Null otherwise.
     *
     * @return array{at: string, terminal: ?string, label: string, event: int, screen: ?string}|null
     */
    private function savedAfter(string $type, int $id, string $at, array $gap): ?array
    {
        $saves = $this->log->savesOf($type, $id, $gap['from'], $gap['to']);
        if ($saves === []) {
            return null;
        }

        return Carbon::parse($saves[0]['at'])->subSeconds($this->toleranceSeconds)->gt(Carbon::parse($at)) ? $saves[0] : null;
    }

    /**
     * Does a kitchen record inside the gap prove the printer's Kitchen Display flag was on at this time?
     * One transition is assumed: on after the gap → on from the first record; on before it → on until the last.
     */
    private function provenOn(int $pid, string $at, array $gap, ?PrinterSnapshot $before, ?PrinterSnapshot $after): ?string
    {
        $records = array_values(array_filter($this->recordsInGap($gap), static fn ($r) => in_array($pid, $r['printers'], true)));
        if ($records === []) {
            return null;
        }
        $t = Carbon::parse($at);
        if ($after !== null && $after->kitchen_display) {
            $first = $records[0]['at'];
            if (Carbon::parse($first)->addSeconds($this->toleranceSeconds)->lte($t)) {
                return "Kitchen records for printer #{$pid} exist inside the outage from {$first} (more than {$this->toleranceSeconds} s before this send), so its Kitchen Display flag was already on.";
            }
        }
        if ($before !== null && $before->kitchen_display) {
            $last = end($records)['at'];
            if (Carbon::parse($last)->subSeconds($this->toleranceSeconds)->gte($t)) {
                return "Kitchen records for printer #{$pid} exist inside the outage until {$last} (more than {$this->toleranceSeconds} s after this send), so its Kitchen Display flag was still on.";
            }
        }

        return null;
    }

    /** @return list<array{at: string, printers: list<int>}> */
    private function recordsInGap(array $gap): array
    {
        $key = $gap['from'] . '|' . $gap['to'];
        if (! isset($this->gapRecords[$key])) {
            $this->gapRecords[$key] = SourceLine::query()->where('source_created_at', '>', $gap['from'])->where('source_created_at', '<', $gap['to'])
                ->whereNotNull('routing_printer_ids')->orderBy('source_created_at')->get(['source_created_at', 'routing_printer_ids'])
                ->map(fn (SourceLine $l) => ['at' => $l->source_created_at->format('Y-m-d H:i:s'), 'printers' => array_map('intval', (array) $l->routing_printer_ids)])
                ->filter(fn ($r) => $r['printers'] !== [])->values()->all();
        }

        return $this->gapRecords[$key];
    }

    /**
     * The routing in force before the most recent observed change of this item or its printers, when the
     * change is older than the change window (handled by TXN_ROUTING_UNCERTAIN) but within the terminal
     * cache window, the previous routing differs, and the sending terminal has not shown the new routing since.
     *
     * @return array{printers: list<int>, changed_at: string}|null
     */
    public function previousRouting(int $itemId, string $at, ?string $terminal): ?array
    {
        if ($this->cacheSeconds <= 0) {
            return null;
        }
        $t = Carbon::parse($at);
        $from = $t->copy()->subSeconds($this->cacheSeconds)->format('Y-m-d H:i:s');
        $to = $t->copy()->subSeconds($this->changeWindowSeconds)->format('Y-m-d H:i:s');
        $changes = array_values(array_filter($this->timeline->changesBetween($itemId, $from, $to),
            fn ($c) => $this->timeline->observation()->gapAt(Carbon::parse($c['at'])->subSecond()->format('Y-m-d H:i:s')) === null));
        if ($changes === []) {
            return null;
        }
        usort($changes, static fn ($a, $b) => strcmp($b['at'], $a['at']));
        $changedAt = $changes[0]['at'];
        $before = Carbon::parse($changedAt)->subSecond()->format('Y-m-d H:i:s');
        $old = $this->kdsAt($itemId, $before);
        $new = $this->kdsAt($itemId, $at);
        if ($old === null || $new === null || $old === $new) {
            return null;
        }
        if ($terminal !== null && $this->terminalAdopted($terminal, $changedAt, $at, $itemId, $new, $old)) {
            return null;
        }

        return ['printers' => $old, 'changed_at' => $changedAt];
    }

    /** Kitchen Display printers of an item at a time from the observed snapshots (null when unknown). */
    public function kdsAt(int $itemId, string $at): ?array
    {
        [$item, $basis] = $this->timeline->itemAt($itemId, $at);
        if ($item === null || ! ConfigObservation::confirmed($basis)) {
            return null;
        }
        $out = [];
        foreach ([1, 2, 3, 4] as $slot) {
            $pid = $item->{"printer{$slot}_id"};
            if ($pid === null) {
                continue;
            }
            [$p] = $this->timeline->printerAt((int) $pid, $at);
            if ($p !== null && $p->kitchen_display) {
                $out[] = (int) $pid;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * Has this terminal shown the configuration after a change? Quinos reloads printers and items for all
     * items together at start-up, so one record from the terminal after the change that follows the new
     * routing of this item (and not the old one) is taken as the terminal having picked the change up.
     */
    private function terminalAdopted(string $terminal, string $changedAt, string $at, int $itemId, array $new, array $old): bool
    {
        $key = $terminal . '|' . $itemId . '|' . $changedAt . '|' . $at;
        if (isset($this->adopted[$key])) {
            return $this->adopted[$key];
        }
        $sales = SalesLineSnapshot::query()->where('terminal', $terminal)->where('quinos_item_id', $itemId)
            ->where('source_created_at', '>=', $changedAt)->where('source_created_at', '<', $at)->pluck('id');
        $adopted = false;
        if ($sales->isNotEmpty()) {
            $lineIds = LineLink::query()->whereIn('sales_line_snapshot_id', $sales)->where('state', '!=', 'rejected')->where('link_kind', 'item')->pluck('source_line_id');
            foreach (SourceLine::query()->whereIn('id', $lineIds)->get(['routing_printer_ids']) as $l) {
                $ids = array_map('intval', (array) $l->routing_printer_ids);
                sort($ids);
                if ($ids === $new && $ids !== $old) {
                    $adopted = true;
                    break;
                }
            }
        }

        return $this->adopted[$key] = $adopted;
    }

    /** Label for the levels, for titles and findings. */
    public static function levelText(string $level): string
    {
        return match ($level) {
            self::CONFIRMED => 'routing at send time known',
            self::PROBABLE => 'routing at send time inferred from kitchen records',
            self::POSSIBLE => 'routing at send time unknown',
            default => 'not routed',
        };
    }
}
