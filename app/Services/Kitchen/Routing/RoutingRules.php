<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\RoutingRule;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Phase 6C.2C: portal routing rules, resolved per kitchen line and printer at the time the line was sent
 * (phase6c2b-station-routing-design.md, section 2; phase6c2c-implementation.md, Part 3).
 *
 * Precedence, most specific first:
 *   1. item rule for this printer, 2. item rule for any printer,
 *   3. category rule for this printer, 4. category rule for any printer,
 *   5. no rule: the station printer mapping (StationMap), as before.
 *
 * The item and its category come from EVIDENCE only: the kitchen line's item link to a sales line (pass 1 or 2, or
 * confirmed by a supervisor), that line's Quinos item, and the item's category in the configuration snapshot at send
 * time. A kitchen line without such a link (unlinked, ambiguous, or linked only by pass 3) gets no rule: it is never
 * classified by its description. Rules never change Quinos and never move existing work (work keeps its station).
 *
 * Modes: applied (rules in force at the send time, by valid_from / valid_to) and proposed (for the preview: applied
 * rules not marked to end, plus every draft, as if in force at any time).
 *
 * Phase 6C.2F (phase6c2f-implementation.md, Part B): several rules may decide together. Every rule at the best rank
 * applies (matchAll), so one item can be given several stations at the same priority. Rank, most specific first:
 * item before category, then one printer before any printer, then one order type before any order type. Within the
 * best rank: "station" rules replace the printer mapping with their stations, "add" rules keep the mapping and add
 * theirs, "exclude" rules remove the printer's work; an exclude together with a station or add rule is a CONFLICT and
 * the printer is left unresolved for a supervisor (never guessed, never ready). An order-type rule needs the order type
 * recorded on the kitchen order; without it only rules for any order type can match.
 */
final class RoutingRules
{
    /** @param list<RoutingRule> $rules */
    private function __construct(private readonly array $rules, private readonly string $mode)
    {
    }

    /** The routing-rule tables and the work item column exist (2027_01_01_000001). Checked once per process and database. */
    public static function tablesReady(): bool
    {
        return KitchenSchema::has('routing_rules', fn ($s) => $s->hasTable('kitchen_routing_rules') && $s->hasColumn('kitchen_work_items', 'routing_rule_id'));
    }

    /** Phase 6C.2F: the responsibility and order-type columns exist (2027_01_02_000001). */
    public static function responsibilityReady(): bool
    {
        return self::tablesReady() && KitchenSchema::has('routing_responsibility', fn ($s) => $s->hasColumn('kitchen_routing_rules', 'responsibility')
            && $s->hasColumn('kitchen_routing_rules', 'order_type'));
    }

    /** Does any loaded rule depend on the order type? (the builder then reads the kitchen orders' types) */
    public function usesOrderType(): bool
    {
        foreach ($this->rules as $r) {
            if ($r->orderType() !== null) {
                return true;
            }
        }

        return false;
    }

    public static function none(): self
    {
        return new self([], 'applied');
    }

    public static function load(string $mode = 'applied'): self
    {
        if (! self::tablesReady()) {
            return self::none();
        }
        $q = RoutingRule::query()->with('station:id,code,name,status');
        $q = $mode === 'proposed'
            ? $q->where(fn ($q) => $q->where('state', 'draft')->orWhere(fn ($q) => $q->where('state', 'applied')->where('end_pending', false)))
            : $q->whereIn('state', ['applied', 'ended'])->whereNotNull('valid_from');

        return new self($q->orderBy('id')->get()->all(), $mode);
    }

    public function isEmpty(): bool
    {
        return $this->rules === [];
    }

    public function mode(): string
    {
        return $this->mode;
    }

    /** The first rule (lowest id) at the best rank for one printer of a kitchen line, or null (printer mapping applies). */
    public function match(?int $itemId, ?int $categoryId, int $printerId, ?string $at, ?string $orderType = null): ?RoutingRule
    {
        return $this->matchAll($itemId, $categoryId, $printerId, $at, $orderType)[0] ?? null;
    }

    /**
     * Phase 6C.2F: every rule at the best rank for one printer of a kitchen line, in id order (empty: the printer mapping
     * applies). Deterministic: the same rules and line give the same answer whatever order the rules were written in.
     *
     * @return list<RoutingRule>
     */
    public function matchAll(?int $itemId, ?int $categoryId, int $printerId, ?string $at, ?string $orderType = null): array
    {
        if ($this->rules === [] || ($itemId === null && $categoryId === null)) {
            return [];
        }
        $type = self::normaliseType($orderType);
        $best = [];
        $bestRank = 99;
        foreach ($this->rules as $r) {
            if (! $this->inForce($r, $at)) {
                continue;
            }
            $subject = $r->scope === 'item' ? ($itemId !== null && (int) $r->quinos_item_id === $itemId)
                : ($categoryId !== null && (int) $r->quinos_category_id === $categoryId);
            if (! $subject || ($r->quinos_printer_id !== null && (int) $r->quinos_printer_id !== $printerId)) {
                continue;
            }
            $ruleType = self::normaliseType($r->orderType());
            if ($ruleType !== null && $ruleType !== $type) {
                continue;   // an order-type rule never matches a line of another, or an unrecorded, order type
            }
            $rank = ($r->scope === 'item' ? 0 : 4) + ($r->quinos_printer_id !== null ? 0 : 2) + ($ruleType !== null ? 0 : 1);
            if ($rank < $bestRank) {
                [$best, $bestRank] = [[$r], $rank];
            } elseif ($rank === $bestRank) {
                $best[] = $r;
            }
        }

        return $best;   // $this->rules is loaded in id order
    }

    /**
     * Phase 6C.2F: why rules at one rank cannot decide together, or null. An exclusion with a station (or add) rule for
     * the same printer contradicts itself; two different parent-following rules cannot be both.
     *
     * @param list<RoutingRule> $rules
     */
    public static function conflict(array $rules): ?string
    {
        $actions = array_unique(array_map(static fn (RoutingRule $r) => $r->action, $rules));
        $ids = implode(', #', array_map(static fn (RoutingRule $r) => $r->id, $rules));
        if (in_array('exclude', $actions, true) && count($actions) > 1) {
            return "Routing rules #{$ids} conflict: one excludes this printer's work and another routes it to a station.";
        }
        $parentish = array_intersect($actions, ['follow_parent', 'instruction']);
        if ($parentish !== [] && count($actions) > count($parentish)) {
            return "Routing rules #{$ids} conflict: a line cannot both follow its parent and be routed to a station by rule.";
        }

        return null;
    }

    public static function normaliseType(?string $type): ?string
    {
        $t = mb_strtolower(trim((string) $type));

        return $t === '' ? null : $t;
    }

    private function inForce(RoutingRule $r, ?string $at): bool
    {
        if ($this->mode === 'proposed') {
            return true;
        }
        if ($at === null || $r->valid_from === null) {
            return false;
        }
        $t = Carbon::parse($at);

        return $r->valid_from->lte($t) && ($r->valid_to === null || $t->lt($r->valid_to));
    }

    /**
     * The evidence-based subject of each kitchen line: its linked sales line's item, and the item's category at send time.
     *
     * @param Collection<int, SourceLine> $lines
     * @return array<int, array{item: ?int, category: ?int, basis: string}> keyed by source line id; basis linked | not_linked | low_confidence
     */
    public static function subjects(Collection $lines, ConfigTimeline $timeline): array
    {
        $out = [];
        if ($lines->isEmpty()) {
            return $out;
        }
        $links = LineLink::query()->whereIn('source_line_id', $lines->pluck('id'))->where('link_kind', 'item')->where('state', '!=', 'rejected')
            ->orderByRaw("CASE state WHEN 'confirmed' THEN 0 ELSE 1 END")->orderBy('pass')->get(['source_line_id', 'sales_line_snapshot_id', 'pass', 'state'])
            ->groupBy('source_line_id');
        $sales = SalesLineSnapshot::query()->whereIn('id', $links->flatten()->pluck('sales_line_snapshot_id')->unique())
            ->get(['id', 'quinos_item_id', 'routing_snapshot_id'])->keyBy('id');
        $snaps = ItemRoutingSnapshot::query()->whereIn('id', $sales->pluck('routing_snapshot_id')->filter()->unique())->get(['id', 'category_id'])->keyBy('id');
        foreach ($lines as $l) {
            $link = $links->get($l->id)?->first();
            if ($link === null) {
                $out[$l->id] = ['item' => null, 'category' => null, 'basis' => 'not_linked'];
                continue;
            }
            if ($link->state !== 'confirmed' && (int) $link->pass > 2) {
                $out[$l->id] = ['item' => null, 'category' => null, 'basis' => 'low_confidence'];
                continue;
            }
            $s = $sales->get($link->sales_line_snapshot_id);
            $item = $s?->quinos_item_id !== null ? (int) $s->quinos_item_id : null;
            $category = $s?->routing_snapshot_id !== null ? $snaps->get($s->routing_snapshot_id)?->category_id : null;
            if ($category === null && $item !== null) {
                $category = $timeline->itemAt($item, $l->source_created_at?->format('Y-m-d H:i:s'))[0]?->category_id;
            }
            $out[$l->id] = ['item' => $item, 'category' => $category !== null ? (int) $category : null, 'basis' => 'linked'];
        }

        return $out;
    }
}
