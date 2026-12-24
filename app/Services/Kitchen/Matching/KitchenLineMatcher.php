<?php

namespace App\Services\Kitchen\Matching;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\MatchGroup;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Repositories\Kitchen\SalesSnapshotRepository;
use App\Services\Kitchen\Support\BulkInsert;
use Illuminate\Support\Collection;

/**
 * Links kitchen lines (which carry no sales-line id) to sales lines, with a confidence level and
 * the criteria that held (docs/kitchen-operations/order-integrity.md, 4; exception-management.md, 3.3).
 *
 *  Pass 1    same bill (the kitchen salesId is the line's first-seen or current bill), same description
 *            and sign, nearest in time: within pass1_window = high, within the extended window = medium.
 *            Lines with one description on one bill form a group. When the group's counts differ
 *            (short / surplus) nobody can tell which line is which: its links are low and interchangeable.
 *  Remark    a kitchen line whose text is a sales line's remark (instruction).
 *  Pass 2    a bill linked by recorded evidence (transfer, line moved, arRemark), same quantity, within
 *            pass2_window, one candidate only: medium.
 *  Split     Phase 6D reliability (P3): a kitchen line whose quantity was split across bills. Quinos keeps the original
 *            line's creation time and terminal on every part of a split, so the parts are the sales lines of the item with
 *            that same creation second and terminal. Linked (medium) only when exactly one such family exists, its
 *            quantities add up to the kitchen quantity exactly, and a transfer is recorded for it (arRemark, a bill
 *            relation, or an activity-log transfer of the item off the kitchen line's bill).
 *  Pass 3    same table, within pass3_window, one candidate only: low.
 *  Children  Phase 6D reliability (P5): a kitchen line that is a modifier of another kitchen line (quinos_parent_line_id)
 *            follows its parent outside its own bill: it is linked to the same-named child of the parent's sales line,
 *            never to an unrelated line of the same name.
 *  Modifier  child sales lines named in the parent kitchen line's pipe-separated modifiers text.
 *
 * Pass 2 measures the time from the last entry of the line (the line or its last modifier: a send follows the whole
 * entry) and, among several candidates, keeps the one whose modifiers are exactly the kitchen line's modifiers text.
 *
 * Several equally good candidates: no link (match_status = ambiguous, candidates recorded).
 * Supervisor decisions (state confirmed / rejected) are never changed; auto links are recomputed.
 */
final class KitchenLineMatcher
{
    /** Quinos cuts tbl_kitchen_order_lines.modifiers at 255 characters. */
    private const TRUNCATION_LENGTH = 250;

    /** @var Collection<int, SourceOrder> */
    private Collection $orders;

    /** @var Collection<int, SourceLine> kitchen lines without a confirmed item link */
    private Collection $open;

    /** @var Collection<int, SalesLineSnapshot> candidates, by snapshot id */
    private Collection $sales;

    /**
     * Phase 6C.2D: the candidates by bill (current or first seen) and by description, each in snapshot id order like
     * $sales. The passes filtered every candidate for every group and kitchen line (about 2 s of a catch-up cycle);
     * an index gives each the same lines, in the same order.
     *
     * @var array<int, array<int, SalesLineSnapshot>>
     */
    private array $salesByBill = [];

    /** @var array<string, array<int, SalesLineSnapshot>> */
    private array $salesByDesc = [];

    /** @var array<int, true> sales-line snapshots already linked */
    private array $used = [];

    /** @var array<string, true> "kitchenLine:salesLine" pairs a supervisor rejected */
    private array $rejected = [];

    /** @var array<int, true> kitchen lines linked in this run */
    private array $linked = [];

    /** @var array<int, list<int>> kitchen line => ambiguous candidate snapshot ids */
    private array $ambiguous = [];

    /** @var list<array<string, mixed>> */
    private array $desired = [];

    /** @var array<string, array<string, mixed>> */
    private array $groups = [];

    /** @var array<int, int> sales-line snapshot => kitchen line, links a supervisor confirmed */
    private array $confirmedSales = [];

    /** @var array<int, true> kitchen lines with a confirmed item link */
    private array $confirmedKitchen = [];

    /** @var array<int, list<SalesLineSnapshot>> Quinos parent line id => child sales lines (modifiers), in id order */
    private array $childrenOf = [];

    /** @var array<int, SourceLine> Quinos kitchen order line id => kitchen line of this run */
    private array $kitchenByQuinosId = [];

    /** @var array<int, int> sales-line snapshot => kitchen line outside this run it is linked to (auto, pass 1 or 2) */
    private array $external = [];

    /** @var list<int> bills of the current run; bills it linked into, matched once more afterwards */
    private array $runBills = [];

    /** @var list<int> */
    private array $followUp = [];

    /** @var array<int, array<string, true>> bill => item descriptions an activity-log transfer moved off it */
    private array $transferredOff = [];

    public function __construct(
        private readonly SalesSnapshotRepository $salesRepo,
        private readonly array $cfg,
    ) {
    }

    /**
     * Phase 6C.2C: the matcher is a singleton of the long-running collector process. Its working set (the candidate
     * sales lines of every bill in the cycle, thousands of models after an outage) is released when the run ends, so
     * nothing is held from one cycle to the next (phase6c2c-implementation.md, Part 4).
     *
     * @return array{lines: int, linked: int, ambiguous: int, unlinked: int, groups: int}
     */
    public function matchBills(array $billIds): array
    {
        try {
            $stats = $this->match($billIds);
            // Phase 6D reliability (P3): bills this run linked into (a split part, a moved line) are matched once more in the
            // same cycle, so their own groups count the line as accounted for elsewhere (external links). Once only.
            $more = array_values(array_diff($this->followUp, $this->runBills));
            if ($more !== []) {
                $this->match($more);
            }

            return $stats;
        } finally {
            $this->release();
        }
    }

    /** @return array{lines: int, linked: int, ambiguous: int, unlinked: int, groups: int} */
    private function match(array $billIds): array
    {
        $stats = ['lines' => 0, 'linked' => 0, 'ambiguous' => 0, 'unlinked' => 0, 'groups' => 0];
        $bills = $this->salesRepo->relatedBillIds($billIds);
        $this->followUp = [];
        $this->runBills = $bills;
        $this->orders = $bills === [] ? new Collection() : SourceOrder::query()->whereIn('quinos_sales_id_at_send', $bills)->get()->keyBy('id');
        $lines = $this->orders->isEmpty() ? new Collection()
            : SourceLine::query()->whereIn('source_order_id', $this->orders->keys())->orderBy('id')->get();
        if ($lines->isEmpty()) {
            return $stats;
        }

        $this->reset();
        $existing = LineLink::query()->whereIn('source_line_id', $lines->pluck('id'))->get();
        $this->loadCandidates($bills, $lines, $existing);
        $this->indexSales();
        $this->loadExternalLinks($lines);
        $confirmed = $this->applyDecisions($existing);
        $this->confirmedKitchen = $confirmed;
        $this->open = $lines->filter(fn (SourceLine $k) => ! isset($confirmed[$k->id]));

        $this->kitchenByQuinosId = [];
        foreach ($lines as $k) {
            $this->kitchenByQuinosId[(int) $k->quinos_kitchen_order_line_id] = $k;
        }
        $this->loadTransfersOff($bills);

        $this->passSameBill();
        $this->passRemarks();
        $this->passMovedBill();
        $this->passSplit();
        $this->passKitchenChildren();
        $this->passSameTable();
        $this->passKitchenChildren();
        $this->finaliseGroups();
        $this->passModifiers($lines, $existing);

        foreach ($this->desired as $d) {
            if ($d['pass'] >= 2) {
                $this->followUp[] = (int) $this->sales[$d['sales_line_snapshot_id']]->quinos_sales_id;
            }
        }
        $this->followUp = array_values(array_unique(array_filter($this->followUp)));
        $groupIds = $this->saveGroups($bills);
        $stats['groups'] = count($this->groups);
        $this->saveLinks($existing, $groupIds);

        // Phase 6C.2D: a changed status without candidates is written in one statement per status (it was one per line).
        $byStatus = [];
        foreach ($lines as $k) {
            $new = match (true) {
                isset($confirmed[$k->id]), isset($this->linked[$k->id]) => ['match_status' => 'linked', 'match_candidates' => null],
                isset($this->ambiguous[$k->id]) => ['match_status' => 'ambiguous', 'match_candidates' => array_map(
                    fn ($id) => (int) $this->sales[$id]->quinos_sales_line_id, $this->ambiguous[$k->id])],
                default => ['match_status' => 'unlinked', 'match_candidates' => null],
            };
            $stats[$new['match_status']]++;
            $stats['lines']++;
            if ($k->match_status !== $new['match_status'] || $k->match_candidates !== $new['match_candidates']) {
                if ($new['match_candidates'] === null) {
                    $byStatus[$new['match_status']][] = $k->id;
                } else {
                    $k->forceFill($new)->save();
                }
            }
        }
        foreach ($byStatus as $status => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                SourceLine::query()->whereIn('id', $chunk)->update(['match_status' => $status, 'match_candidates' => null]);
            }
        }

        return $stats;
    }

    private function reset(): void
    {
        $this->used = $this->rejected = $this->linked = $this->ambiguous = $this->desired = $this->groups = $this->confirmedSales = [];
        $this->kitchenByQuinosId = $this->transferredOff = $this->confirmedKitchen = $this->external = [];
    }

    private function release(): void
    {
        $this->reset();
        $this->runBills = $this->followUp = [];
        $this->orders = new Collection();
        $this->open = new Collection();
        $this->sales = new Collection();
        $this->salesByBill = $this->salesByDesc = $this->childrenOf = [];
    }

    private function indexSales(): void
    {
        $this->salesByBill = $this->salesByDesc = $this->childrenOf = [];
        foreach ($this->sales as $id => $s) {
            if ($s->quinos_parent_id !== null) {
                $this->childrenOf[(int) $s->quinos_parent_id][] = $s;
            }
            $bill = (int) $s->quinos_sales_id;
            $first = (int) $s->quinos_sales_id_first_seen;
            $this->salesByBill[$bill][$id] = $s;
            if ($first !== $bill) {
                $this->salesByBill[$first][$id] = $s;
            }
            $this->salesByDesc[(string) $s->description][$id] = $s;
        }
    }

    /** The candidates on this bill (onBill()), in id order. */
    private function onBillCandidates(int $bill): Collection
    {
        return new Collection($this->salesByBill[$bill] ?? []);
    }

    /** The candidates with this kitchen line's description (the first condition of sameLine()), in id order. */
    private function sameDescriptionCandidates(SourceLine $k): Collection
    {
        return new Collection($this->salesByDesc[(string) $k->description] ?? []);
    }

    /** Largest number of separate time windows in one same-table candidate query; more are merged into one. */
    private const MAX_TABLE_WINDOWS = 100;

    /**
     * The sales lines the passes may link these kitchen lines to: every line of their own bills and the bills related to
     * them (fully, whatever their times), transferred lines near their times, the lines already linked to them, and for
     * pass 3 the lines of other bills on the same tables near their times.
     *
     * Phase 6C.2C (P4): the same-table candidates used to be every line of every bill ever seen on those tables, so the
     * candidate set grew with the history of a busy table (8,192 models in one catch-up cycle on the local copy). A line
     * of another bill can only be linked by pass 3 (within pass3_window_seconds) or pass 2 (within pass2_window_seconds),
     * so loading only those inside the widest matching window of a kitchen line gives the passes the same candidates.
     * Their modifier children are added explicitly, as are lines already linked, so the modifier pass sees them too.
     */
    private function loadCandidates(array $bills, Collection $lines, Collection $existing): void
    {
        $bills = array_values(array_unique(array_merge($bills, $this->orders->pluck('quinos_sales_id_at_send')->map(fn ($v) => (int) $v)->all())));

        $this->sales = SalesLineSnapshot::query()
            ->where(fn ($q) => $q->whereIn('quinos_sales_id', $bills)->orWhereIn('quinos_sales_id_first_seen', $bills))
            ->get()->keyBy('id');
        $this->sales = $this->sales
            ->union($this->sameTableCandidates($lines, array_flip($bills)))
            ->union($this->withChildren($this->transferredCandidates($lines)));
        $linked = array_values(array_diff($existing->pluck('sales_line_snapshot_id')->map(fn ($v) => (int) $v)->unique()->all(), $this->sales->keys()->all()));
        if ($linked !== []) {
            $this->sales = $this->sales->union($this->withChildren(SalesLineSnapshot::query()->whereIn('id', $linked)->get()->keyBy('id')));
        }
        $this->sales = $this->sales->sortKeys();
    }

    /**
     * Lines of other bills that were ever on one of these kitchen orders' tables, created within the widest matching
     * window of one of the kitchen lines, with their modifier children.
     *
     * @param  array<int, int>  $own  bills already loaded in full (as keys)
     */
    private function sameTableCandidates(Collection $lines, array $own): Collection
    {
        $tables = $this->orders->pluck('table_name_at_send')->filter(fn ($t) => $t !== null && $t !== '')->unique()->values()->all();
        $windows = $this->windows($lines);
        if ($tables === [] || $windows === []) {
            return new Collection();
        }
        $rows = SalesLineSnapshot::query()->toBase()
            ->where(function ($q) use ($windows) {
                foreach ($windows as [$from, $to]) {
                    $q->orWhereBetween('source_created_at', [date('Y-m-d H:i:s', $from), date('Y-m-d H:i:s', $to)]);
                }
            })
            ->get(['id', 'quinos_sales_id', 'quinos_sales_id_first_seen']);
        $billsOf = [];
        foreach ($rows as $r) {
            foreach ([(int) $r->quinos_sales_id, (int) $r->quinos_sales_id_first_seen] as $b) {
                if ($b && ! isset($own[$b])) {
                    $billsOf[$b][] = (int) $r->id;
                }
            }
        }
        if ($billsOf === []) {
            return new Collection();
        }
        $wanted = array_flip($tables);
        $ids = [];
        foreach ($this->tablesByBill(array_keys($billsOf)) as $bill => $seenOn) {
            foreach ($seenOn as $t) {
                if (isset($wanted[$t])) {
                    array_push($ids, ...$billsOf[$bill]);
                    break;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return new Collection();
        }
        $found = new Collection();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $found = $found->union(SalesLineSnapshot::query()->whereIn('id', $chunk)->get()->keyBy('id'));
        }

        return $this->withChildren($found);
    }

    /** These sales lines with their modifier children (child lines on the same bill whose parent is one of them). */
    private function withChildren(Collection $found): Collection
    {
        $parents = $found->pluck('quinos_sales_line_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        $parentBills = $found->pluck('quinos_sales_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        foreach (array_chunk($parents, 1000) as $chunk) {
            $found = $found->union(SalesLineSnapshot::query()->whereIn('quinos_parent_id', $chunk)
                ->whereIn('quinos_sales_id', $parentBills)->get()->keyBy('id'));
        }

        return $found;
    }

    /**
     * Each kitchen line's time plus or minus the widest matching window, overlapping windows merged; more than
     * MAX_TABLE_WINDOWS become one window from the first to the last (a superset, never fewer candidates).
     *
     * @return list<array{0: int, 1: int}>
     */
    private function windows(Collection $lines): array
    {
        $w = max((int) $this->cfg['pass1_extended_window_seconds'], (int) $this->cfg['pass2_window_seconds'], (int) $this->cfg['pass3_window_seconds']);
        $times = $lines->map(fn ($k) => $this->kTime($k))->filter()->sort()->values()->all();
        $out = [];
        foreach ($times as $t) {
            $last = count($out) - 1;
            if ($last >= 0 && $t - $w <= $out[$last][1]) {
                $out[$last][1] = $t + $w;
            } else {
                $out[] = [$t - $w, $t + $w];
            }
        }
        if (count($out) > self::MAX_TABLE_WINDOWS) {
            $out = [[$out[0][0], $out[count($out) - 1][1]]];
        }

        return $out;
    }

    /** @return array<int, true> kitchen lines with a confirmed item link */
    private function applyDecisions(Collection $existing): array
    {
        $confirmed = [];
        foreach ($existing as $l) {
            if ($l->state === 'rejected') {
                $this->rejected[$l->source_line_id . ':' . $l->sales_line_snapshot_id] = true;
            } elseif ($l->state === 'confirmed' && $l->link_kind !== 'modifier') {
                $confirmed[$l->source_line_id] = true;
                $this->used[$l->sales_line_snapshot_id] = true;
                $this->confirmedSales[(int) $l->sales_line_snapshot_id] = (int) $l->source_line_id;
            }
        }

        return $confirmed;
    }

    // ── Pass 1: same bill, grouped by description and sign ──────────────────────────

    private function passSameBill(): void
    {
        $byGroup = [];
        foreach ($this->open as $k) {
            $byGroup[$this->billOf($k)][self::sign($k->quantity_sent ?? 1)][(string) $k->description][] = $k;
        }
        foreach ($byGroup as $bill => $bySign) {
            foreach ($bySign as $sign => $byDesc) {
                foreach ($byDesc as $desc => $kitchen) {
                    $this->matchGroup((int) $bill, (int) $sign, (string) $desc, $kitchen);
                }
            }
        }
    }

    /** @param list<SourceLine> $kitchen */
    private function matchGroup(int $bill, int $sign, string $desc, array $kitchen): void
    {
        $candidates = $this->onBillCandidates($bill)->filter(fn (SalesLineSnapshot $s) => $this->onBill($s, $bill) && (string) $s->description === $desc
            && self::sign($s->quantity) === $sign && abs((float) $s->quantity) > 0)->values();
        $pairs = $this->closestPairs($kitchen, $candidates);

        $groupRef = null;
        if (count($kitchen) > 1 || $candidates->count() > 1) {
            $groupRef = $bill . '|' . $sign . '|' . $desc;
            $this->groups[$groupRef] = ['quinos_sales_id' => $bill, 'group_key' => mb_substr($sign . '|' . $desc, 0, 255),
                'kitchen' => $kitchen, 'sales' => $candidates, 'paired' => count($pairs)];
        }
        foreach ($pairs as [$k, $s, $confidence, $interchangeable, $notes]) {
            $this->add($this->link($k, $s, $sign < 0 ? 'void' : 'item', 1, $confidence, $interchangeable,
                ['same_bill', 'same_description'], $notes, $groupRef));
        }
    }

    /**
     * Decide each group's outcome after passes 2 and 3: a kitchen line of the group that was linked
     * to a line on another bill (moved) is not part of this bill's count. When the counts still
     * differ (short / surplus) nobody can tell which line is which: the group's links become low
     * and interchangeable.
     *
     * Phase 6C.2C (P2-5, bill 186101): the same holds the other way round. A sales line of the group that
     * is linked, by pass 1 on the bill it was first seen on, by pass 2 (recorded bill evidence) or by a
     * supervisor, to a kitchen line outside the group was sent under that other bill and moved here
     * later: it is accounted for there, not missing here. Pass 3 (same table only) never removes a line
     * from a count, and nothing is removed by description, quantity or time alone.
     */
    private function finaliseGroups(): void
    {
        $elsewhere = [];
        $sameBill = [];
        $salesLinkedTo = $this->confirmedSales + $this->external;
        $linkedSales = $this->confirmedSales + $this->external;
        foreach ($this->desired as $d) {
            if ($d['pass'] >= 2) {
                $elsewhere[$d['source_line_id']] = true;
            } elseif ($d['pass'] === 1) {
                $sameBill[$d['source_line_id']] = true;
            }
            if ($d['pass'] <= 2 && in_array($d['link_kind'], ['item', 'void'], true)) {
                $salesLinkedTo[(int) $d['sales_line_snapshot_id']] ??= (int) $d['source_line_id'];
            }
            if (in_array($d['link_kind'], ['item', 'void'], true)) {
                $linkedSales[(int) $d['sales_line_snapshot_id']] = (int) $d['source_line_id'];
            }
        }
        // Phase 6D reliability (P3): a kitchen line linked on its own bill and, for the rest of its quantity, to the parts
        // of a split on other bills stays in its own bill's count; the split parts' quantity counts towards it.
        $splitQty = [];
        foreach ($this->desired as $d) {
            if (in_array('split', $d['criteria']['held'], true) && isset($sameBill[$d['source_line_id']])) {
                $splitQty[$d['source_line_id']] = ($splitQty[$d['source_line_id']] ?? 0) + (float) $this->sales[$d['sales_line_snapshot_id']]->quantity;
            }
        }
        $byQuinosLine = [];
        foreach ($this->sales as $id => $s) {
            $byQuinosLine[(int) $s->quinos_sales_line_id] = $id;
        }
        foreach ($this->groups as $ref => $g) {
            $kitchen = array_values(array_filter($g['kitchen'], fn ($k) => ! isset($elsewhere[$k->id]) || isset($sameBill[$k->id])));
            $ids = array_flip(array_map(fn ($k) => $k->id, $g['kitchen']));
            $sales = $g['sales']->filter(fn ($s) => ! isset($salesLinkedTo[$s->id]) || isset($ids[$salesLinkedTo[$s->id]]));
            $nK = count($kitchen);
            $nS = $sales->count();
            $kQty = array_sum(array_map(fn ($k) => (float) ($k->quantity_sent ?? 0), $kitchen));
            $sQty = (float) $sales->sum(fn ($s) => (float) $s->quantity)
                + array_sum(array_map(fn ($k) => $splitQty[$k->id] ?? 0, $kitchen));
            $outcome = self::outcome($nK, $nS, $g['paired'], $kQty, $sQty);
            if (in_array($outcome, ['short', 'surplus'], true)) {
                // Phase 6D reliability (P5): modifier lines whose parent has no kitchen record (sales side) or whose parent
                // kitchen line was linked nowhere (kitchen side) belong to the parent's finding. Only when leaving them
                // out accounts for the whole difference is the group's outcome follows_parent; otherwise the modifier
                // difference is genuine and reported as before.
                $k2 = array_values(array_filter($kitchen, fn ($k) => ! $this->followsUnlinkedKitchenParent($k)));
                $s2 = $sales->filter(fn ($s) => ! self::followsUnlinkedSalesParent($s, $byQuinosLine, $linkedSales));
                $folded = ($outcome === 'short' && $s2->count() < $nS) || ($outcome === 'surplus' && count($k2) < $nK);
                if ($folded && count($k2) === $s2->count()) {
                    $outcome = 'follows_parent';
                }
            }
            $this->groups[$ref] = ['quinos_sales_id' => $g['quinos_sales_id'], 'group_key' => $g['group_key'],
                'sales_line_count' => $nS, 'kitchen_line_count' => $nK, 'sales_quantity_total' => $sQty,
                'kitchen_quantity_total' => $kQty, 'outcome' => $outcome];
            if (! in_array($outcome, ['short', 'surplus'], true)) {
                continue;
            }
            foreach ($this->desired as $i => $d) {
                if ($d['group_ref'] === $ref) {
                    $this->desired[$i]['confidence'] = 'low';
                    $this->desired[$i]['interchangeable'] = true;
                    $this->desired[$i]['criteria']['notes'] = array_values(array_unique([...$d['criteria']['notes'], 'group_' . $outcome]));
                }
            }
        }
    }

    /**
     * Phase 6D reliability (P5): a kitchen modifier line whose parent kitchen line was linked nowhere follows its parent
     * (reported with it), so it is not counted on its own in a group of the modifier's name.
     */
    private function followsUnlinkedKitchenParent(SourceLine $k): bool
    {
        $parent = $k->quinos_parent_line_id !== null ? ($this->kitchenByQuinosId[(int) $k->quinos_parent_line_id] ?? null) : null;

        return $parent !== null && ! isset($this->linked[$parent->id]) && ! isset($this->confirmedKitchen[$parent->id]);
    }

    /**
     * Phase 6D reliability (P5): a modifier sales line whose parent sales line has no kitchen record is part of the
     * parent's missing record, not a missing (or short) modifier of its own.
     *
     * @param array<int, int> $byQuinosLine Quinos sales line id => snapshot id
     * @param array<int, int> $linkedSales  snapshot id => kitchen line, every item link of this run and the confirmed ones
     */
    private static function followsUnlinkedSalesParent(SalesLineSnapshot $s, array $byQuinosLine, array $linkedSales): bool
    {
        if ($s->quinos_parent_id === null) {
            return false;
        }
        $parent = $byQuinosLine[(int) $s->quinos_parent_id] ?? null;

        return $parent !== null && ! isset($linkedSales[$parent]);
    }

    /**
     * Pairs kitchen and sales lines of one group closest first: every pair within the extended
     * window, sorted by time difference, taken while both lines are free. (Taking kitchen lines in
     * time order instead lets an early kitchen line claim a sales line that a later kitchen line
     * matches to the second.) A link is high within pass1_window and medium beyond it; it is
     * interchangeable when another sales line of the group was within the same window of its
     * kitchen line (which of the two it is cannot be told from the records).
     *
     * @param list<SourceLine> $kitchen
     * @return list<array{0: SourceLine, 1: SalesLineSnapshot, 2: string, 3: bool, 4: list<string>}>
     */
    private function closestPairs(array $kitchen, Collection $candidates): array
    {
        $high = (int) $this->cfg['pass1_window_seconds'];
        $extended = (int) $this->cfg['pass1_extended_window_seconds'];
        $options = [];
        foreach ($kitchen as $k) {
            foreach ($candidates as $s) {
                $d = abs($this->delta($k, $s));
                if ($d <= $extended && $this->free($k, $s)) {
                    $options[] = [$d, $k, $s];
                }
            }
        }
        usort($options, fn ($a, $b) => [$a[0], $a[1]->id, $a[2]->id] <=> [$b[0], $b[1]->id, $b[2]->id]);

        $pairs = [];
        $taken = [];
        foreach ($options as [$d, $k, $s]) {
            if (isset($taken[$k->id]) || isset($this->used[$s->id])) {
                continue;
            }
            $taken[$k->id] = true;
            $this->used[$s->id] = true;
            $window = $d <= $high ? $high : $extended;
            $rivals = count(array_filter($options, fn ($o) => $o[1]->id === $k->id && $o[2]->id !== $s->id && $o[0] <= $window));
            $pairs[] = [$k, $s, $d <= $high ? 'high' : 'medium', $rivals > 0, $d <= $high ? [] : ['outside_pass1_window']];
        }

        return $pairs;
    }

    private static function outcome(int $nK, int $nS, int $paired, float $kQty, float $sQty): string
    {
        if ($nK < $nS) {
            return 'short';
        }
        if ($nK > $nS) {
            return 'surplus';
        }

        return $paired === $nK && abs($kQty - $sQty) < 1e-6 ? 'matched' : 'quantity_differs';
    }

    // ── Remark lines ──────────────────────────────────────────────────────────────────

    private function passRemarks(): void
    {
        foreach ($this->unresolved() as $k) {
            if ((string) $k->description === '') {
                continue;
            }
            $bill = $this->billOf($k);
            $this->single($k, $this->onBillCandidates($bill)->filter(fn ($s) => $this->onBill($s, $bill) && (string) $s->remark === (string) $k->description
                && abs($this->delta($k, $s)) <= $this->cfg['pass1_extended_window_seconds'] && ! isset($this->rejected[$k->id . ':' . $s->id])),
                function (SalesLineSnapshot $s) use ($k) {
                    $close = abs($this->delta($k, $s)) <= $this->cfg['pass1_window_seconds'];
                    $this->add($this->link($k, $s, 'remark', 1, $close ? 'high' : 'medium', false, ['same_bill', 'remark_text'], [], null));
                }, false);
        }
    }

    // ── Pass 2: moved to another bill, with recorded evidence ───────────────────────

    private function passMovedBill(): void
    {
        $relations = $this->relationsByBill(array_values(array_unique($this->orders->pluck('quinos_sales_id_at_send')->map(fn ($v) => (int) $v)->all())));
        $w = (int) $this->cfg['pass2_window_seconds'];
        foreach ($this->unresolved() as $k) {
            if ($this->hasKitchenParent($k)) {
                continue;   // Phase 6D reliability (P5): follows its parent (passKitchenChildren)
            }
            $bill = $this->billOf($k);
            $related = $relations[$bill] ?? [];
            $candidates = $this->sameDescriptionCandidates($k)->filter(function (SalesLineSnapshot $s) use ($k, $bill, $related, $w) {
                $evidence = in_array((int) $s->quinos_sales_id, $related, true) || in_array((int) $s->quinos_sales_id_first_seen, $related, true)
                    || self::transferRemark($s);

                return $evidence && (int) $s->quinos_sales_id !== $bill && $this->sameLine($k, $s)
                    && $this->withinEntryWindow($k, $s, $w) && self::quantityMatches($k, $s) && $this->free($k, $s);
            });
            $signature = false;
            if ($candidates->count() > 1) {
                // Phase 6D reliability (P3): identical items moved together (bill 186190: seven gelato portions) are told apart
                // by their modifiers when exactly one candidate's modifiers are the kitchen line's modifiers text.
                $same = $candidates->filter(fn (SalesLineSnapshot $s) => $this->sameModifiers($k, $s));
                if ($same->count() === 1) {
                    $candidates = $same;
                    $signature = true;
                }
            }
            $this->single($k, $candidates, function (SalesLineSnapshot $s) use ($k, $signature, $w) {
                $notes = abs($this->delta($k, $s)) <= $w ? [] : ['timed_from_last_modifier'];
                $this->add($this->link($k, $s, self::sign($k->quantity_sent) < 0 ? 'void' : 'item', 2, 'medium', false,
                    ['moved_bill', self::transferRemark($s) ? 'ar_remark' : 'bill_relation', 'same_description', 'same_quantity',
                        ...($signature ? ['modifier_signature'] : [])], $notes, null));
            }, false);
        }
    }

    // ── Split: one kitchen line, its quantity on several bills ─────────────────────

    /**
     * Phase 6D reliability (P3). Two cases:
     *  - anchored: the kitchen line was linked on its own bill to a line of smaller quantity; the rest of the quantity is
     *    on lines of the same origin (creation second and terminal) on other bills (bill 186166: Tasak Telu 2 = 1 + 1);
     *  - unanchored: nothing is left on the kitchen line's bill; two or more lines of one origin elsewhere add up to the
     *    kitchen quantity (bill 186148: Hot Tea Markisa 2 = 1 + 1; bill 186192: Singkong Goreng 3 = 2 + 1).
     * The total must equal the kitchen quantity exactly, exactly one family may fit, and a transfer must be recorded.
     * Nothing is linked when two families fit (left for a supervisor), or when the quantities do not add up.
     */
    private function passSplit(): void
    {
        $w = (int) $this->cfg['pass1_extended_window_seconds'];
        $relations = $this->relationsByBill(array_values(array_unique($this->orders->pluck('quinos_sales_id_at_send')->map(fn ($v) => (int) $v)->all())));
        $anchors = [];
        foreach ($this->desired as $i => $d) {
            if ($d['link_kind'] === 'item' && $d['pass'] === 1 && ! $d['quantity_matches']) {
                $anchors[$d['source_line_id']] = $i;
            }
        }
        foreach ($this->open as $k) {
            $q = (float) ($k->quantity_sent ?? 0);
            if ($q <= 0 || $this->hasKitchenParent($k) || isset($this->ambiguous[$k->id])) {
                continue;
            }
            $anchorAt = $anchors[$k->id] ?? null;
            if (isset($this->linked[$k->id]) && $anchorAt === null) {
                continue;
            }
            $anchor = $anchorAt !== null ? $this->sales[$this->desired[$anchorAt]['sales_line_snapshot_id']] : null;
            if ($anchor !== null && ((float) $anchor->quantity >= $q || $anchor->source_created_at === null)) {
                continue;
            }
            $bill = $this->billOf($k);
            $this->loadSplitParts($k, $anchor, $w);
            $families = [];
            foreach ($this->sameDescriptionCandidates($k) as $s) {
                if ($s->source_created_at === null || (float) $s->quantity <= 0 || ! $this->sameLine($k, $s) || ! $this->free($k, $s) || isset($this->external[$s->id])
                    || abs($this->delta($k, $s)) > $w || ($anchor !== null && ($s->id === $anchor->id || ! self::sameOrigin($s, $anchor)))) {
                    continue;
                }
                $families[self::originKey($s)][] = $s;
            }
            $fits = [];
            foreach ($families as $members) {
                $total = array_sum(array_map(fn ($s) => (float) $s->quantity, $members)) + ($anchor !== null ? (float) $anchor->quantity : 0);
                $parts = count($members) + ($anchor !== null ? 1 : 0);
                if ($parts < 2 || abs($total - $q) >= 1e-6) {
                    continue;
                }
                $evidence = $this->splitEvidence($k, $bill, $relations[$bill] ?? [], $anchor !== null ? [$anchor, ...$members] : $members);
                if ($evidence !== []) {
                    $fits[] = [$members, $evidence];
                }
            }
            if (count($fits) !== 1) {
                continue;
            }
            [$members, $evidence] = $fits[0];
            foreach ($members as $s) {
                $link = $this->link($k, $s, 'item', 2, 'medium', false, ['split', 'same_origin_time', 'same_terminal', 'same_description', ...$evidence], [], null);
                $link['criteria']['notes'] = array_values(array_unique([...array_diff($link['criteria']['notes'], ['quantity_differs']), 'split_quantity_conserved']));
                $this->add($link);
            }
            if ($anchorAt !== null) {
                $notes = $this->desired[$anchorAt]['criteria']['notes'];
                $this->desired[$anchorAt]['criteria']['notes'] = array_values(array_unique([...array_diff($notes, ['quantity_differs']), 'split_quantity_conserved']));
            }
        }
    }

    /**
     * The lines a split of this kitchen line may have left on bills outside the run: the same description, created at
     * the anchor's second (anchored) or within the window before the send (unanchored), with their modifier children.
     */
    private function loadSplitParts(SourceLine $k, ?SalesLineSnapshot $anchor, int $w): void
    {
        $q = SalesLineSnapshot::query()->where('description', (string) $k->description)->where('quantity', '>', 0);
        if ($anchor !== null) {
            $q->where('source_created_at', $anchor->source_created_at->format('Y-m-d H:i:s'));
        } else {
            $t = $this->kTime($k);
            $q->whereBetween('source_created_at', [date('Y-m-d H:i:s', $t - $w), date('Y-m-d H:i:s', $t + (int) $this->cfg['pass2_window_seconds'])]);
        }
        $known = $this->sales->keys()->all();
        $found = $q->limit(200)->get()->keyBy('id')->diffKeys(array_flip($known));
        if ($found->isEmpty()) {
            return;
        }
        $found = $this->withChildren($found)->diffKeys(array_flip($known));
        foreach ($found as $id => $s) {
            $this->sales[$id] = $s;
            $bill = (int) $s->quinos_sales_id;
            $this->salesByBill[$bill][$id] = $s;
            if ((int) $s->quinos_sales_id_first_seen !== $bill) {
                $this->salesByBill[(int) $s->quinos_sales_id_first_seen][$id] = $s;
            }
            $this->salesByDesc[(string) $s->description][$id] = $s;
            if ($s->quinos_parent_id !== null) {
                $this->childrenOf[(int) $s->quinos_parent_id][] = $s;
            }
        }
        $this->loadExternalLinks(null, $found->keys()->all());
    }

    /**
     * Phase 6D reliability (P3): candidates already linked (auto, pass 1 or 2, item or void) to a kitchen line that is not part
     * of this run. Such a line is accounted for by that kitchen line: it does not count as missing in its group here, and it
     * is never taken as a split part.
     *
     * @param list<int>|null $salesIds default: every candidate
     */
    private function loadExternalLinks(?Collection $lines, ?array $salesIds = null): void
    {
        $own = $lines !== null ? $lines->pluck('id')->all() : array_map(fn (SourceLine $k) => $k->id, array_values($this->kitchenByQuinosId));
        foreach (array_chunk($salesIds ?? $this->sales->keys()->all(), 1000) as $chunk) {
            foreach (LineLink::query()->whereIn('sales_line_snapshot_id', $chunk)->whereNotIn('source_line_id', $own ?: [0])
                ->where('state', 'auto')->where('pass', '<=', 2)->whereIn('link_kind', ['item', 'void'])
                ->get(['sales_line_snapshot_id', 'source_line_id']) as $l) {
                $this->external[(int) $l->sales_line_snapshot_id] ??= (int) $l->source_line_id;
            }
        }
    }

    /**
     * The recorded transfer evidence for a split family (empty: none, not linked): a transfer mark on one of its lines,
     * a recorded relation between the kitchen line's bill and a part's bill, or an activity-log transfer of the item off
     * the kitchen line's bill (or a bill related to it).
     *
     * @param list<int> $related
     * @param list<SalesLineSnapshot> $parts
     * @return list<string>
     */
    private function splitEvidence(SourceLine $k, int $bill, array $related, array $parts): array
    {
        $out = [];
        foreach ($parts as $s) {
            if (self::transferRemark($s)) {
                $out[] = 'ar_remark';
            }
            if ((int) $s->quinos_sales_id !== $bill && (in_array((int) $s->quinos_sales_id, $related, true) || in_array((int) $s->quinos_sales_id_first_seen, $related, true))) {
                $out[] = 'bill_relation';
            }
        }
        $name = trim((string) $k->description);
        foreach ([$bill, ...$related] as $b) {
            if (isset($this->transferredOff[$b][$name])) {
                $out[] = 'activity_transfer';
                break;
            }
        }

        return array_values(array_unique($out));
    }

    // ── Kitchen modifier lines follow their parent ──────────────────────────────────

    /**
     * Phase 6D reliability (P5): a kitchen line that is a modifier of another kitchen line, still unresolved, is linked to
     * the same-named child of the sales line its parent was linked to, with the parent's confidence. Several same-named
     * children of that parent are interchangeable (one is taken, marked so). A parent linked nowhere leaves its modifier
     * lines unlinked: they are reported with the parent, not on their own.
     */
    private function passKitchenChildren(): void
    {
        $parentLink = [];
        foreach ($this->desired as $d) {
            if (in_array($d['link_kind'], ['item', 'void'], true)) {
                $parentLink[$d['source_line_id']] ??= $d;
            }
        }
        $confirmedBy = array_flip($this->confirmedSales);
        foreach ($this->unresolved() as $k) {
            if (! $this->hasKitchenParent($k)) {
                continue;
            }
            $parent = $this->kitchenByQuinosId[(int) $k->quinos_parent_line_id];
            $pl = $parentLink[$parent->id] ?? (isset($confirmedBy[$parent->id])
                ? ['sales_line_snapshot_id' => $confirmedBy[$parent->id], 'pass' => 1, 'confidence' => 'high'] : null);
            $ps = $pl !== null ? ($this->sales[$pl['sales_line_snapshot_id']] ?? null) : null;
            if ($ps === null) {
                continue;
            }
            $children = array_values(array_filter($this->childrenOf[(int) $ps->quinos_sales_line_id] ?? [],
                fn (SalesLineSnapshot $c) => $this->sameLine($k, $c) && $this->free($k, $c)));
            if ($children === []) {
                continue;
            }
            $sameBill = (int) $ps->quinos_sales_id === $this->billOf($k) || (int) $ps->quinos_sales_id_first_seen === $this->billOf($k);
            $this->add($this->link($k, $children[0], self::sign($k->quantity_sent) < 0 ? 'void' : 'item', $sameBill ? 1 : max(2, (int) $pl['pass']), $pl['confidence'],
                count($children) > 1, ['parent_link', 'same_description'], [], null));
        }
    }

    // ── Pass 3: same table ──────────────────────────────────────────────────────────

    // ── Pass 3: same table ──────────────────────────────────────────────────────────

    private function passSameTable(): void
    {
        $tableOf = $this->tablesByBill(array_values(array_unique($this->sales->pluck('quinos_sales_id')->filter()->map(fn ($v) => (int) $v)->all())));
        foreach ($this->unresolved() as $k) {
            if ($this->hasKitchenParent($k)) {
                continue;   // Phase 6D reliability (P5): follows its parent
            }
            $table = $this->orders[$k->source_order_id]->table_name_at_send;
            if ($table === null || $table === '') {
                continue;
            }
            $this->single($k, $this->sameDescriptionCandidates($k)->filter(fn (SalesLineSnapshot $s) => in_array($table, $tableOf[(int) $s->quinos_sales_id] ?? [], true)
                && $this->sameLine($k, $s) && abs($this->delta($k, $s)) <= $this->cfg['pass3_window_seconds']),
                fn (SalesLineSnapshot $s) => $this->add($this->link($k, $s, self::sign($k->quantity_sent) < 0 ? 'void' : 'item', 3, 'low',
                    false, ['same_table', 'same_description'], [], null)));
        }
    }

    // ── Modifier coverage ───────────────────────────────────────────────────────────

    private function passModifiers(Collection $lines, Collection $existing): void
    {
        $children = $this->sales->groupBy(fn ($s) => (int) $s->quinos_parent_id);
        $own = [];
        $items = [];
        foreach ($this->desired as $d) {
            $own[$d['sales_line_snapshot_id']] = true;
            if ($d['link_kind'] === 'item') {
                $items[] = [$d['source_line_id'], $d['sales_line_snapshot_id'], $d['confidence']];
            }
        }
        foreach ($existing->where('state', 'confirmed') as $l) {
            $own[$l->sales_line_snapshot_id] = true;
            if ($l->link_kind === 'item' && isset($this->sales[$l->sales_line_snapshot_id])) {
                $items[] = [$l->source_line_id, $l->sales_line_snapshot_id, 'high'];
            }
        }
        $byId = $lines->keyBy('id');

        foreach ($items as [$kId, $sId, $confidence]) {
            $k = $byId[$kId];
            $raw = (string) $k->modifiers_raw;
            if ($raw === '') {
                continue;
            }
            $mods = array_map('trim', explode('|', $raw));
            $last = (string) end($mods);
            $truncated = mb_strlen($raw) >= self::TRUNCATION_LENGTH;
            foreach ($children[(int) $this->sales[$sId]->quinos_sales_line_id] ?? [] as $child) {
                if (isset($own[$child->id]) || isset($this->rejected[$k->id . ':' . $child->id])) {
                    continue;
                }
                $name = trim((string) $child->description);
                if (in_array($name, $mods, true)) {
                    $this->desired[] = $this->link($k, $child, 'modifier', 0, $confidence, false, ['in_modifiers_text'], [], null);
                } elseif ($truncated && $last !== '' && str_starts_with($name, $last)) {
                    $this->desired[] = $this->link($k, $child, 'modifier', 0, 'low', false, ['in_modifiers_text'], ['modifiers_truncated'], null);
                }
            }
        }
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────

    /** Link when there is exactly one candidate; several: ambiguous. */
    private function single(SourceLine $k, Collection $candidates, callable $link, bool $requireFree = true): void
    {
        if ($requireFree) {
            $candidates = $candidates->filter(fn ($s) => $this->free($k, $s));
        }
        if ($candidates->count() === 1) {
            $link($candidates->first());
        } elseif ($candidates->count() > 1) {
            $this->ambiguous[$k->id] = $candidates->keys()->values()->all();
        }
    }

    private function add(array $link): void
    {
        $this->desired[] = $link;
        $this->linked[$link['source_line_id']] = true;
        $this->used[$link['sales_line_snapshot_id']] = true;
        unset($this->ambiguous[$link['source_line_id']]);
    }

    /** @return Collection<int, SourceLine> */
    private function unresolved(): Collection
    {
        return $this->open->filter(fn (SourceLine $k) => ! isset($this->linked[$k->id]) && ! isset($this->ambiguous[$k->id]));
    }

    private function link(SourceLine $k, SalesLineSnapshot $s, string $kind, int $pass, string $confidence, bool $interchangeable,
        array $criteria, array $notes, ?string $groupRef): array
    {
        $qtyOk = $kind === 'modifier' || self::quantityMatches($k, $s);
        if (! $qtyOk) {
            $notes[] = 'quantity_differs';
        }

        return [
            'source_line_id' => $k->id, 'sales_line_snapshot_id' => $s->id, 'link_kind' => $kind, 'pass' => $pass,
            'confidence' => $confidence, 'interchangeable' => $interchangeable, 'quantity_matches' => $qtyOk,
            'criteria' => ['held' => $criteria, 'notes' => array_values(array_unique($notes))],
            'rule_version' => (int) $this->cfg['rule_version'],
            'time_delta_seconds' => $kind === 'modifier' ? null : $this->delta($k, $s),
            'group_ref' => $groupRef,
        ];
    }

    /** Phase 6D reliability (P5): a kitchen modifier line whose parent kitchen line is part of this run. */
    private function hasKitchenParent(SourceLine $k): bool
    {
        return $k->quinos_parent_line_id !== null && isset($this->kitchenByQuinosId[(int) $k->quinos_parent_line_id]);
    }

    /**
     * Phase 6D reliability: within $w seconds of the line's creation, or of its last modifier's creation. A send follows the
     * whole entry, so a line whose modifiers took over a minute to enter (bill 186168: 76 s) is timed from its last modifier.
     */
    private function withinEntryWindow(SourceLine $k, SalesLineSnapshot $s, int $w): bool
    {
        if (abs($this->delta($k, $s)) <= $w) {
            return true;
        }
        $last = 0;
        foreach ($this->childrenOf[(int) $s->quinos_sales_line_id] ?? [] as $c) {
            $last = max($last, self::ts($c->source_created_at));
        }

        return $last > 0 && abs($this->kTime($k) - $last) <= $w;
    }

    /**
     * The kitchen line's modifiers text names exactly the sales line's child lines (as multisets). Unknown, never equal,
     * when the text was cut at 255 characters.
     */
    private function sameModifiers(SourceLine $k, SalesLineSnapshot $s): bool
    {
        $raw = (string) $k->modifiers_raw;
        if (mb_strlen($raw) >= self::TRUNCATION_LENGTH) {
            return false;
        }
        $kitchen = array_values(array_filter(array_map('trim', explode('|', $raw)), fn ($v) => $v !== ''));
        $sales = array_map(fn ($c) => trim((string) $c->description), $this->childrenOf[(int) $s->quinos_sales_line_id] ?? []);
        sort($kitchen);
        sort($sales);

        return $kitchen === $sales;
    }

    /** Phase 6D reliability (P3): the parts of a split keep the original line's creation second and terminal. */
    private static function sameOrigin(SalesLineSnapshot $a, SalesLineSnapshot $b): bool
    {
        return self::originKey($a) === self::originKey($b);
    }

    private static function originKey(SalesLineSnapshot $s): string
    {
        return self::ts($s->source_created_at) . '|' . (string) $s->terminal;
    }

    private function free(SourceLine $k, SalesLineSnapshot $s): bool
    {
        return ! isset($this->used[$s->id]) && ! isset($this->rejected[$k->id . ':' . $s->id]);
    }

    private function sameLine(SourceLine $k, SalesLineSnapshot $s): bool
    {
        return (string) $s->description === (string) $k->description && self::sign($s->quantity) === self::sign($k->quantity_sent);
    }

    private function onBill(SalesLineSnapshot $s, int $bill): bool
    {
        return (int) $s->quinos_sales_id === $bill || (int) $s->quinos_sales_id_first_seen === $bill;
    }

    private function billOf(SourceLine $k): int
    {
        return (int) $this->orders[$k->source_order_id]->quinos_sales_id_at_send;
    }

    private function kTime(SourceLine $k): int
    {
        return self::ts($k->source_created_at ?? $this->orders[$k->source_order_id]->source_created_at);
    }

    /** Kitchen time minus sales-line time, in seconds (both terminal clocks). */
    private function delta(SourceLine $k, SalesLineSnapshot $s): int
    {
        return $this->kTime($k) - self::ts($s->source_created_at);
    }

    private static function quantityMatches(SourceLine $k, SalesLineSnapshot $s): bool
    {
        $q = (float) ($k->quantity_sent ?? 0);

        return abs((float) $s->quantity - $q) < 1e-6 || abs((float) $s->quantity - (float) $s->void_quantity - $q) < 1e-6;
    }

    private static function transferRemark(SalesLineSnapshot $s): bool
    {
        return preg_match('/^(TRNS FROM|Trans from)/i', (string) $s->ar_remark) === 1;
    }

    private static function sign(mixed $q): int
    {
        return (float) $q < 0 ? -1 : 1;
    }

    private static function ts(mixed $v): int
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->getTimestamp();
        }

        return $v === null ? 0 : (int) strtotime((string) $v);
    }

    // ── Persistence ─────────────────────────────────────────────────────────────────

    /**
     * Phase 6C.2D: the stored groups of these bills are read in one query (it was one lookup per group, and one more
     * per group for its id in saveLinks()).
     *
     * @return array<int|string, int> group id by group reference
     */
    private function saveGroups(array $bills): array
    {
        $stored = [];
        $groupBills = array_values(array_unique(array_map(fn ($g) => (int) $g['quinos_sales_id'], $this->groups)));
        foreach (array_chunk($groupBills, 1000) as $chunk) {
            foreach (MatchGroup::query()->whereIn('quinos_sales_id', $chunk)->orderBy('id')->get() as $row) {
                $stored[$row->quinos_sales_id . '|' . $row->group_key] ??= $row;   // the first, as firstOrNew() found it
            }
        }
        $keep = [];
        $ids = [];
        foreach ($this->groups as $ref => $g) {
            $key = $g['quinos_sales_id'] . '|' . $g['group_key'];
            $row = $stored[$key] ?? new MatchGroup(['quinos_sales_id' => $g['quinos_sales_id'], 'group_key' => $g['group_key']]);
            if (! $row->exists || $row->state === 'auto') {
                $row->fill($g + ['state' => 'auto'])->save();
            }
            $stored[$key] = $row;
            $keep[] = $row->id;
            $ids[$ref] = $row->id;
        }
        MatchGroup::query()->whereIn('quinos_sales_id', $bills)->where('state', 'auto')->whereNotIn('id', $keep ?: [0])->delete();

        return $ids;
    }

    /**
     * Phase 6C.2D: new links are inserted in chunks, in the order they were decided.
     *
     * @param array<int|string, int> $groupIds from saveGroups()
     */
    private function saveLinks(Collection $existing, array $groupIds): void
    {
        $new = [];
        $auto = $existing->where('state', 'auto')->keyBy(fn ($l) => $l->source_line_id . ':' . $l->sales_line_snapshot_id . ':' . $l->link_kind);
        $seen = [];
        foreach ($this->desired as $d) {
            $key = $d['source_line_id'] . ':' . $d['sales_line_snapshot_id'] . ':' . $d['link_kind'];
            $seen[$key] = true;
            $attrs = $d;
            $attrs['match_group_id'] = $d['group_ref'] !== null ? $groupIds[$d['group_ref']] : null;
            unset($attrs['group_ref']);
            $row = $auto->get($key);
            if ($row === null) {
                $new[] = BulkInsert::prepare(LineLink::class, $attrs + ['state' => 'auto']);
            } else {
                $row->fill($attrs);
                if ($row->isDirty()) {
                    $row->save();
                }
            }
        }
        BulkInsert::insert($new);
        $stale = $auto->filter(fn ($l, $key) => ! isset($seen[$key]))->pluck('id')->all();
        if ($stale !== []) {
            LineLink::query()->whereIn('id', $stale)->delete();
        }
    }

    // ── Candidate lookups ───────────────────────────────────────────────────────────

    /** Sales lines marked as transferred (arRemark), with a description of these kitchen lines, near their times. */
    private function transferredCandidates(Collection $lines): Collection
    {
        $descs = $lines->pluck('description')->filter()->unique()->values()->all();
        $times = $lines->map(fn ($k) => $this->kTime($k))->filter();
        if ($descs === [] || $times->isEmpty()) {
            return new Collection();
        }
        $w = (int) $this->cfg['pass2_window_seconds'];

        return SalesLineSnapshot::query()->whereIn('description', $descs)
            ->where(fn ($q) => $q->where('ar_remark', 'like', 'TRNS FROM%')->orWhere('ar_remark', 'like', 'Trans from%'))
            ->whereBetween('source_created_at', [date('Y-m-d H:i:s', $times->min() - $w), date('Y-m-d H:i:s', $times->max() + $w)])
            ->get()->keyBy('id');
    }

    /**
     * Phase 6D reliability (P3): the item descriptions an activity-log transfer (either form) moved off each of these bills.
     *
     * @param list<int> $bills
     */
    private function loadTransfersOff(array $bills): void
    {
        $this->transferredOff = [];
        foreach (array_chunk($bills, 1000) as $chunk) {
            foreach (ActivityEvent::query()->whereIn('quinos_sales_id', $chunk)->whereIn('event_type', ['transfer', 'transfer_item'])
                ->get(['quinos_sales_id', 'item_description']) as $e) {
                $this->transferredOff[(int) $e->quinos_sales_id][trim((string) $e->item_description)] = true;
            }
        }
    }

    /** @return array<int, list<int>> bill => related bills (either direction) */
    private function relationsByBill(array $bills): array
    {
        $out = [];
        if ($bills === []) {
            return $out;
        }
        foreach (BillRelation::query()->whereIn('from_quinos_sales_id', $bills)->orWhereIn('to_quinos_sales_id', $bills)->get() as $r) {
            $from = (int) $r->from_quinos_sales_id;
            $to = (int) $r->to_quinos_sales_id;
            if ($from && $to) {
                $out[$from][] = $to;
                $out[$to][] = $from;
            }
        }

        return $out;
    }

    /** @return array<int, list<string>> bill => every table it was seen on */
    private function tablesByBill(array $bills): array
    {
        $out = [];
        if ($bills === []) {
            return $out;
        }
        $byId = [];
        foreach (BillSnapshot::query()->whereIn('quinos_sales_id', $bills)->get(['id', 'quinos_sales_id', 'table_name', 'table_name_first_seen']) as $b) {
            $byId[$b->id] = (int) $b->quinos_sales_id;
            $out[(int) $b->quinos_sales_id] = array_values(array_filter([$b->table_name, $b->table_name_first_seen], fn ($t) => $t !== null && $t !== ''));
        }
        if ($byId !== []) {
            foreach (BillHistory::query()->whereIn('bill_snapshot_id', array_keys($byId))->where('field', 'table_name')->get() as $h) {
                foreach ([$h->old_value, $h->new_value] as $t) {
                    if ($t !== null && $t !== '') {
                        $out[$byId[$h->bill_snapshot_id]][] = $t;
                    }
                }
            }
        }

        return $out;
    }
}
