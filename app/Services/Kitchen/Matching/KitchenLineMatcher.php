<?php

namespace App\Services\Kitchen\Matching;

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
 *  Pass 3    same table, within pass3_window, one candidate only: low.
 *  Modifier  child sales lines named in the parent kitchen line's pipe-separated modifiers text.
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
            return $this->match($billIds);
        } finally {
            $this->release();
        }
    }

    /** @return array{lines: int, linked: int, ambiguous: int, unlinked: int, groups: int} */
    private function match(array $billIds): array
    {
        $stats = ['lines' => 0, 'linked' => 0, 'ambiguous' => 0, 'unlinked' => 0, 'groups' => 0];
        $bills = $this->salesRepo->relatedBillIds($billIds);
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
        $confirmed = $this->applyDecisions($existing);
        $this->open = $lines->filter(fn (SourceLine $k) => ! isset($confirmed[$k->id]));

        $this->passSameBill();
        $this->passRemarks();
        $this->passMovedBill();
        $this->passSameTable();
        $this->finaliseGroups();
        $this->passModifiers($lines, $existing);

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
    }

    private function release(): void
    {
        $this->reset();
        $this->orders = new Collection();
        $this->open = new Collection();
        $this->sales = new Collection();
        $this->salesByBill = $this->salesByDesc = [];
    }

    private function indexSales(): void
    {
        $this->salesByBill = $this->salesByDesc = [];
        foreach ($this->sales as $id => $s) {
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
            ->union($this->transferredCandidates($lines));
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
        $salesLinkedTo = $this->confirmedSales;
        foreach ($this->desired as $d) {
            if ($d['pass'] >= 2) {
                $elsewhere[$d['source_line_id']] = true;
            }
            if ($d['pass'] <= 2 && in_array($d['link_kind'], ['item', 'void'], true)) {
                $salesLinkedTo[(int) $d['sales_line_snapshot_id']] ??= (int) $d['source_line_id'];
            }
        }
        foreach ($this->groups as $ref => $g) {
            $kitchen = array_values(array_filter($g['kitchen'], fn ($k) => ! isset($elsewhere[$k->id])));
            $ids = array_flip(array_map(fn ($k) => $k->id, $g['kitchen']));
            $sales = $g['sales']->filter(fn ($s) => ! isset($salesLinkedTo[$s->id]) || isset($ids[$salesLinkedTo[$s->id]]));
            $nK = count($kitchen);
            $nS = $sales->count();
            $kQty = array_sum(array_map(fn ($k) => (float) ($k->quantity_sent ?? 0), $kitchen));
            $sQty = (float) $sales->sum(fn ($s) => (float) $s->quantity);
            $outcome = self::outcome($nK, $nS, $g['paired'], $kQty, $sQty);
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
        foreach ($this->unresolved() as $k) {
            $bill = $this->billOf($k);
            $related = $relations[$bill] ?? [];
            $this->single($k, $this->sameDescriptionCandidates($k)->filter(function (SalesLineSnapshot $s) use ($k, $bill, $related) {
                $evidence = in_array((int) $s->quinos_sales_id, $related, true) || in_array((int) $s->quinos_sales_id_first_seen, $related, true)
                    || self::transferRemark($s);

                return $evidence && (int) $s->quinos_sales_id !== $bill && $this->sameLine($k, $s)
                    && abs($this->delta($k, $s)) <= $this->cfg['pass2_window_seconds'] && self::quantityMatches($k, $s);
            }), function (SalesLineSnapshot $s) use ($k) {
                $this->add($this->link($k, $s, self::sign($k->quantity_sent) < 0 ? 'void' : 'item', 2, 'medium', false,
                    ['moved_bill', self::transferRemark($s) ? 'ar_remark' : 'bill_relation', 'same_description', 'same_quantity'], [], null));
            });
        }
    }

    // ── Pass 3: same table ──────────────────────────────────────────────────────────

    private function passSameTable(): void
    {
        $tableOf = $this->tablesByBill(array_values(array_unique($this->sales->pluck('quinos_sales_id')->filter()->map(fn ($v) => (int) $v)->all())));
        foreach ($this->unresolved() as $k) {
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
