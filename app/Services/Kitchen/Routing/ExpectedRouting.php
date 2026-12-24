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
 *  - Phase 6D reliability (P7): a read is not proof that terminals routed with it across an outage. Five things are
 *    kept apart: the last confirmed configuration (the read before the outage), a Back Office save (dated, but not
 *    proof that a terminal loaded it), the first observed new configuration (the read after the outage), kitchen
 *    records showing which routing a terminal used, and an unknown effective configuration. Three bounded cases add a
 *    candidate to a send whose basis is otherwise confirmed:
 *      a) the item or a printer was saved inside an outage before the send, and the only later change of it was first
 *         observed at the end of an outage, with no save in between: the first observed new configuration may already
 *         have applied (reads between them that still show the earlier state contradict the save, so the send is
 *         kept uncertain rather than confirmed);
 *      b) a change first observed at the end of an outage: its time is unknown, so the routing of the last confirmed
 *         read stays a cached candidate (dated by the last save in the outage, else by the first observation);
 *      c) the reads around an outage are identical, but the item or printer was saved more than once inside it
 *         before the send: an intermediate state cannot be excluded (unknown effective configuration).
 *    A kitchen record from the sending terminal routed the earlier way, after the save and before the send, shows
 *    the routing it used: the send stays routed, as an inference (probable).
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

        $outage = [];
        if ($itemId !== null && $at !== null && ConfigObservation::confirmed($basis)) {
            $previous = $this->previousRouting($itemId, $at, $s->terminal);
            if ($previous !== null) {
                $reasons[] = 'terminal_may_use_previous_routing';
                $candidates[] = ['printers' => $previous['printers'], 'label' => $previous['label']
                    ?? 'previous routing (terminal not yet shown to use the change at ' . $previous['changed_at'] . ')'];
                if (isset($previous['outage'])) {
                    $outage[] = $previous['outage'];
                }
            }
            foreach ([$this->savedBeforeLaterChange($itemId, $at, $s->terminal, $stored), $this->resavedInsideGap($itemId, $at, $s->terminal, $basis, $stored)] as $u) {
                if ($u === null) {
                    continue;
                }
                $outage[] = $u;
                if ($u['used_earlier']) {
                    $inferred = true;
                    $evidence[] = $u['routing_evidence'];

                    continue;
                }
                $reasons[] = $u['reason'];
                $candidates[] = ['printers' => $u['printers'], 'label' => $u['label']];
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
            'reasons' => $reasons, 'evidence' => $evidence, 'basis' => $basis] + ($outage === [] ? [] : ['outage' => $outage]);
    }

    /**
     * P7 case a: a save logged inside an outage before this send, then a change first observed only at the end of a
     * later outage, with no save in between. Null when not applicable or when the routing would not differ.
     *
     * @return array<string, mixed>|null
     */
    private function savedBeforeLaterChange(int $itemId, string $at, ?string $terminal, array $stored): ?array
    {
        $obs = $this->timeline->observation();
        $next = Carbon::parse($at)->addSecond()->format('Y-m-d H:i:s');
        $changes = array_values(array_filter($this->timeline->changesBetween($itemId, $next, '9999-12-31 23:59:59'),
            static fn ($c) => $obs->gapAt(Carbon::parse($c['at'])->subSecond()->format('Y-m-d H:i:s')) !== null));
        if ($changes === []) {
            return null;
        }
        usort($changes, static fn ($a, $b) => strcmp($a['at'], $b['at']));
        $tolerant = Carbon::parse($at)->addSeconds($this->toleranceSeconds)->format('Y-m-d H:i:s');
        foreach ($changes as $c) {
            $type = $c['entity'] === 'item' ? ConfigChangeLog::ITEM : ConfigChangeLog::PRINTER;
            $inForce = $type === ConfigChangeLog::ITEM ? $this->timeline->itemAt($itemId, $at)[0] : $this->timeline->printerAt((int) $c['id'], $at)[0];
            if ($inForce === null) {
                continue;
            }
            $saves = array_values(array_filter($this->log->savesOf($type, (int) $c['id'], $inForce->observed_from->format('Y-m-d H:i:s'), $tolerant),
                static fn ($v) => $obs->gapAt($v['at']) !== null));
            if ($saves === [] || $this->log->savesOf($type, (int) $c['id'], Carbon::parse($tolerant)->addSecond()->format('Y-m-d H:i:s'), $c['at']) !== []) {
                continue;
            }
            $new = $this->kdsAt($itemId, $c['at']);
            if ($new === null || $new === $stored) {
                continue;
            }
            $save = end($saves);
            $gap = $obs->gapAt(Carbon::parse($c['at'])->subSecond()->format('Y-m-d H:i:s'));
            $used = $terminal !== null && $this->terminalAdopted($terminal, $save['at'], $at, $itemId, $stored, $new);
            $entity = "{$type} #{$c['id']} (\"{$save['label']}\")";

            return [
                'case' => 'saved_before_later_change', 'reason' => 'backoffice_save_before_send_unconfirmed', 'used_earlier' => $used,
                'printers' => $new,
                'label' => 'first observed new configuration (read ' . $c['at'] . ', after a Back Office save of ' . $entity . ' at ' . $save['at'] . ')',
                'last_confirmed' => 'Routing read for this send: ' . self::printerText($stored) . '.',
                'saved' => "Back Office log: {$entity} saved at {$save['at']}" . ($save['terminal'] ? " on {$save['terminal']}" : '')
                    . ', inside an outage and before this send. A save is not proof that a terminal loaded it.',
                'first_observed' => 'First observed new configuration: ' . self::printerText($new) . " at {$c['at']}, at the end of an outage from {$gap['from']}; no save is logged in between.",
                'routing_evidence' => $used
                    ? "Kitchen records from {$terminal} after the save and before this send were routed the earlier way, so it was still using the earlier configuration."
                    : ($terminal ?? 'The terminal') . ' has no kitchen record after the save showing which configuration it used.',
                'effective' => $used ? 'Earlier configuration, inferred from kitchen records.' : 'Unknown: either configuration may have applied.',
            ];
        }

        return null;
    }

    /**
     * P7 case c: identical reads around the outage, but the item or one of its printers was saved more than once inside
     * it before this send, so an intermediate state cannot be excluded. Null otherwise.
     *
     * @return array<string, mixed>|null
     */
    private function resavedInsideGap(int $itemId, string $at, ?string $terminal, string $basis, array $stored): ?array
    {
        if ($basis !== ConfigObservation::BRACKETED || ($gap = $this->timeline->observation()->gapAt($at)) === null) {
            return null;
        }
        $tolerant = Carbon::parse($at)->addSeconds($this->toleranceSeconds)->format('Y-m-d H:i:s');
        [$item] = $this->timeline->itemAt($itemId, $at);
        $entities = [[ConfigChangeLog::ITEM, $itemId]];
        foreach ([1, 2, 3, 4] as $slot) {
            if ($item !== null && $item->{"printer{$slot}_id"} !== null) {
                $entities[] = [ConfigChangeLog::PRINTER, (int) $item->{"printer{$slot}_id"}];
            }
        }
        foreach ($entities as [$type, $id]) {
            $saves = $this->log->savesOf($type, $id, $gap['from'], $gap['to']);
            if (count($saves) < 2 || $saves[0]['at'] > $tolerant) {
                continue;
            }
            $used = $terminal !== null && $this->terminalAdopted($terminal, $saves[0]['at'], $at, $itemId, $stored, ['unknown']);
            $entity = "{$type} #{$id} (\"{$saves[0]['label']}\")";

            return [
                'case' => 'resaved_inside_gap', 'reason' => 'saved_repeatedly_inside_outage', 'used_earlier' => $used, 'printers' => [],
                'label' => 'unknown effective configuration (' . $entity . ' saved ' . count($saves) . ' times inside the outage)',
                'last_confirmed' => "Last confirmed configuration: the reads at {$gap['from']} and {$gap['to']} are identical (" . self::printerText($stored) . ').',
                'saved' => "Back Office log: {$entity} saved " . count($saves) . " times inside the outage, first at {$saves[0]['at']}. A save is not proof that a terminal loaded it.",
                'first_observed' => 'No different configuration was observed: an intermediate state between the saves cannot be excluded.',
                'routing_evidence' => $used
                    ? "Kitchen records from {$terminal} after the first save and before this send were routed as read, so it was using that configuration."
                    : ($terminal ?? 'The terminal') . ' has no kitchen record after the first save showing which configuration it used.',
                'effective' => $used ? 'As read, inferred from kitchen records.' : 'Unknown.',
            ];
        }

        return null;
    }

    private static function printerText(array $printers): string
    {
        return $printers === [] ? 'no Kitchen Display printer' : 'Kitchen Display printer(s) #' . implode(', #', $printers);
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
        $obs = $this->timeline->observation();
        $changes = [];
        foreach ($this->timeline->changesBetween($itemId, $from, $to) as $c) {
            $gap = $obs->gapAt(Carbon::parse($c['at'])->subSecond()->format('Y-m-d H:i:s'));
            if ($gap !== null) {
                // P7 case b: first observed at the end of an outage, so the change time is unknown. It is dated by the last
                // save of the entity inside the outage, else by its first observation (the latest it can have happened).
                $saves = $this->log->savesOf($c['entity'] === 'item' ? ConfigChangeLog::ITEM : ConfigChangeLog::PRINTER, (int) $c['id'], $gap['from'], $c['at']);
                $save = $saves === [] ? null : end($saves);
                if ($save !== null && $save['at'] < $from) {
                    continue;
                }
                $c += ['gap' => $gap, 'save' => $save, 'dated' => $save['at'] ?? $c['at']];
            }
            $changes[] = $c;
        }
        if ($changes === []) {
            return null;
        }
        usort($changes, static fn ($a, $b) => strcmp($b['at'], $a['at']));
        $change = $changes[0];
        $changedAt = $change['at'];
        $old = $this->kdsAt($itemId, isset($change['gap']) ? $change['gap']['from'] : Carbon::parse($changedAt)->subSecond()->format('Y-m-d H:i:s'));
        $new = $this->kdsAt($itemId, $at);
        if ($old === null || $new === null || $old === $new) {
            return null;
        }
        if ($terminal !== null && $this->terminalAdopted($terminal, $change['dated'] ?? $changedAt, $at, $itemId, $new, $old)) {
            return null;
        }
        if (! isset($change['gap'])) {
            return ['printers' => $old, 'changed_at' => $changedAt];
        }
        $save = $change['save'];
        $gap = $change['gap'];

        return ['printers' => $old, 'changed_at' => $changedAt,
            'label' => "last confirmed routing (read {$gap['from']}), before a change first observed at {$changedAt}"
                . ($save !== null ? " and saved in Back Office at {$save['at']}" : ', with no Back Office save logged') . '; terminal not yet shown to use the change',
            'outage' => [
                'case' => 'change_after_outage', 'reason' => 'terminal_may_use_previous_routing', 'used_earlier' => false, 'printers' => $old,
                'last_confirmed' => "Last confirmed configuration: read at {$gap['from']}, " . self::printerText($old) . '.',
                'saved' => $save !== null ? "Back Office log: {$change['entity']} #{$change['id']} saved at {$save['at']}" . ($save['terminal'] ? " on {$save['terminal']}" : '')
                    . ' inside the outage. A save is not proof that a terminal loaded it.' : 'No Back Office save of the changed entity is logged inside the outage.',
                'first_observed' => "First observed new configuration: read at {$changedAt}, " . self::printerText($new) . '.',
                'routing_evidence' => ($terminal ?? 'The terminal') . ' has no kitchen record since the change showing it routed the new way.',
                'effective' => 'Unknown: the terminal may still use the configuration it loaded before the change.',
            ]];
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
        $key = $terminal . '|' . $itemId . '|' . $changedAt . '|' . $at . '|' . implode(',', $new) . '|' . implode(',', $old);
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
