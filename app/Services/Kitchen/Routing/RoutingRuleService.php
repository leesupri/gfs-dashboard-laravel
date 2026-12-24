<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\CategorySnapshot;
use App\Models\Kitchen\ItemRoutingSnapshot;
use App\Models\Kitchen\RoutingRule;
use App\Models\Kitchen\RoutingRuleEvent;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\WorkItemBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Phase 6C.2C: portal routing rules (RoutingRules). Application database only: nothing here reads or changes Quinos.
 *
 * Rules are drafts until applied, like station printer assignments: the preview shows what the drafts would change
 * for the kitchen lines of the last days, and applying sets valid_from (valid_to for rules marked to end) to the time
 * of applying, so history is never rewritten and work already created keeps its station. Every change has a reason
 * and writes a rule event and a staff audit log row. Rule subjects are Quinos ids chosen from the configuration
 * snapshots; names are copied for reference only.
 */
final class RoutingRuleService
{
    public const PREVIEW_DAYS = 7;
    public const PREVIEW_LINES = 5000;

    /**
     * Phase 6C.2F: responsibility (preparation | information) and order_type need 2027_01_02_000001; without it a rule is
     * always preparation for any order type, and asking for anything else is refused rather than silently dropped.
     *
     * @param array{scope: string, item?: ?int, category?: ?int, printer?: ?int, action: string, station?: ?int, reason: string, responsibility?: ?string, order_type?: ?string} $data
     */
    public function draft(array $data, StaffUser $actor): RoutingRule
    {
        return $this->tx(function () use ($data, $actor) {
            $scope = $data['scope'];
            $item = $scope === 'item' ? (int) ($data['item'] ?? 0) : null;
            $category = $scope === 'category' ? (int) ($data['category'] ?? 0) : null;
            $printer = ! empty($data['printer']) ? (int) $data['printer'] : null;
            $subject = $scope === 'item'
                ? ItemRoutingSnapshot::query()->where('quinos_item_id', $item)->whereNull('observed_to')->value('name')
                : (CategorySnapshot::currentNames()[$category] ?? null);
            if ($subject === null && ! ($scope === 'category' && $this->categoryKnown((int) $category))) {
                throw ValidationException::withMessages([$scope => ucfirst($scope) . ' #' . ($item ?? $category) . ' is not in the configuration snapshots.']);
            }
            $printerName = null;
            if ($printer !== null) {
                $p = (new ConfigTimeline())->currentPrinters()[$printer] ?? null;
                if ($p === null) {
                    throw ValidationException::withMessages(['printer' => "Printer #{$printer} is not in the configuration snapshots."]);
                }
                $printerName = $p->name;
            }
            $station = null;
            $stationRule = in_array($data['action'], RoutingRule::STATION_ACTIONS, true);
            if ($stationRule) {
                $station = Station::query()->find((int) ($data['station'] ?? 0));
                if ($station === null || $station->status === 'inactive') {
                    throw ValidationException::withMessages(['station' => 'Choose a station that is active or a draft.']);
                }
            }
            $resp = $stationRule && ($data['responsibility'] ?? null) === 'information' ? 'information' : null;
            $type = trim((string) ($data['order_type'] ?? '')) === '' ? null : mb_substr(trim((string) $data['order_type']), 0, 40);
            $extended = RoutingRules::responsibilityReady();
            if (! $extended && ($resp !== null || $type !== null)) {
                throw ValidationException::withMessages(['responsibility' => 'Information-only and order-type rules need the routing responsibility migration (2027_01_02_000001), which has not run here.']);
            }
            if (! $stationRule && ($data['responsibility'] ?? null) === 'information') {
                throw ValidationException::withMessages(['responsibility' => 'Only a rule that names a station has a responsibility.']);
            }
            // Phase 6C.2F: several rules may share a subject and printer (one item, several stations). The same rule twice may not.
            $same = RoutingRule::query()->where('scope', $scope)->where($scope === 'item' ? 'quinos_item_id' : 'quinos_category_id', $item ?? $category)
                ->where(fn ($q) => $printer === null ? $q->whereNull('quinos_printer_id') : $q->where('quinos_printer_id', $printer))
                ->when($extended, fn ($q) => $q->where(fn ($q) => $type === null ? $q->whereNull('order_type') : $q->where('order_type', $type)))
                ->where(fn ($q) => $q->where('state', 'draft')->orWhere(fn ($q) => $q->where('state', 'applied')->where('end_pending', false)))->get();
            $dup = $same->first(fn (RoutingRule $r) => $r->action === $data['action'] && (int) $r->station_id === (int) $station?->id);
            if ($dup !== null || (! $stationRule && $same->isNotEmpty()) || $same->contains(fn (RoutingRule $r) => ! in_array($r->action, RoutingRule::STATION_ACTIONS, true))) {
                throw ValidationException::withMessages([$scope => 'A rule for this ' . $scope . ', printer and order type is already in force or in the draft'
                    . ($dup !== null ? ' with the same action and station' : ' that cannot be combined with this one (only station rules combine)') . '. End or discard it first.']);
            }
            $rule = RoutingRule::query()->create(['scope' => $scope, 'quinos_item_id' => $item, 'quinos_category_id' => $category, 'quinos_printer_id' => $printer,
                'subject_name' => $subject, 'printer_name' => $printerName, 'action' => $data['action'], 'station_id' => $station?->id, 'state' => 'draft',
                'reason' => $data['reason'], 'created_by' => $actor->id, 'version' => 1] + ($extended ? ['responsibility' => $resp, 'order_type' => $type] : []));
            $rule->setRelation('station', $station);
            $this->event($rule, 'drafted', 'Draft: ' . $rule->label() . '. ' . $data['reason'], ['rule' => $this->fields($rule)], $actor);

            return $rule;
        });
    }

    /** A draft is discarded at once; an applied rule is marked to end when the draft is applied. */
    public function remove(RoutingRule $rule, int $version, string $reason, StaffUser $actor): RoutingRule
    {
        return $this->tx(function () use ($rule, $version, $reason, $actor) {
            $r = $this->locked($rule, $version);
            if ($r->state === 'draft') {
                $r->forceFill(['state' => 'discarded', 'version' => $r->version + 1])->save();
                $this->event($r, 'discarded', 'Draft discarded: ' . $r->label() . '. ' . $reason, ['reason' => $reason], $actor);
            } elseif ($r->state === 'applied' && ! $r->end_pending) {
                $r->forceFill(['end_pending' => true, 'version' => $r->version + 1])->save();
                $this->event($r, 'end_drafted', 'Draft: end ' . $r->label() . ' when applied. ' . $reason, ['reason' => $reason], $actor);
            } elseif ($r->state === 'applied' && $r->end_pending) {
                $r->forceFill(['end_pending' => false, 'version' => $r->version + 1])->save();
                $this->event($r, 'end_withdrawn', 'Draft withdrawn: ' . $r->label() . ' stays in force. ' . $reason, ['reason' => $reason], $actor);
            } else {
                throw ValidationException::withMessages(['rule' => 'This rule has ended or was discarded; it cannot change.']);
            }

            return $r;
        });
    }

    /**
     * What applying the draft would change: the rules, warnings, and where the kitchen lines of the last
     * PREVIEW_DAYS days would have been placed with the draft applied, compared with the rules in force.
     */
    public function preview(?string $now = null): array
    {
        $now ??= $this->now();
        $rows = RoutingRule::query()->with('station:id,code,name,status')->where(fn ($q) => $q->where('state', 'draft')
            ->orWhere(fn ($q) => $q->where('state', 'applied')->where('end_pending', true)))->orderBy('id')->get();
        $adds = $rows->where('state', 'draft')->values();
        $ends = $rows->where('state', 'applied')->values();

        $warnings = [];
        $printers = (new ConfigTimeline())->currentPrinters();
        foreach ($adds as $a) {
            $p = $a->quinos_printer_id !== null ? ($printers[(int) $a->quinos_printer_id] ?? null) : null;
            if ($p !== null && ! $p->kitchen_display) {
                $warnings[] = "Rule #{$a->id}: printer #{$a->quinos_printer_id} \"{$p->name}\" is not a Kitchen Display printer in Quinos, so it produces no kitchen records and the rule has no effect until Quinos changes.";
            }
            if (in_array($a->action, RoutingRule::STATION_ACTIONS, true) && $a->station?->status !== 'active') {
                $warnings[] = "Rule #{$a->id}: station \"{$a->station?->name}\" is not active yet; until it is, the printer mapping applies to these lines.";
            }
            if ($a->action === 'exclude') {
                $warnings[] = "Rule #{$a->id}: excluded lines create no station work, but a missing kitchen record is still detected. Add a no-preparation rule if the item should never reach the kitchen.";
            }
            if (in_array($a->action, ['follow_parent', 'instruction'], true) && $a->scope === 'item'
                && ! ItemRoutingSnapshot::query()->where('quinos_item_id', $a->quinos_item_id)->whereNull('observed_to')->value('is_modifier')) {
                $warnings[] = "Rule #{$a->id}: item #{$a->quinos_item_id} is not a modifier in Quinos; its kitchen lines have no parent line to follow, so the printer mapping applies.";
            }
        }

        $from = Carbon::parse($now)->subDays(self::PREVIEW_DAYS)->format('Y-m-d H:i:s');
        $lines = SourceLine::query()->where('source_created_at', '>=', $from)->where(fn ($q) => $q->where('quantity_sent', '>', 0)->orWhereNull('quantity_sent'))
            ->orderBy('id')->limit(self::PREVIEW_LINES)->get();
        $builder = new WorkItemBuilder((int) config('kitchen.monitor.timing_tolerance_seconds', 120));
        $before = $builder->simulate($lines, RoutingRules::load('applied'));
        $after = $builder->simulate($lines, RoutingRules::load('proposed'));
        $names = Station::query()->pluck('name', 'id')->all();
        $label = static function (array $placements) use ($names): string {
            $parts = array_map(static fn ($p) => match (true) {
                $p['assignment'] === 'ignored' => ($p['routing_rule_id'] ?? null) !== null ? 'excluded' : 'no station (ignored)',
                (int) $p['station_key'] === WorkItem::UNASSIGNED => ($p['routing_status'] ?? null) === 'rule_conflict' ? 'unresolved (rule conflict)' : 'unassigned',
                default => ($names[$p['station_id']] ?? ('station #' . $p['station_id'])) . (($p['responsibility'] ?? null) === WorkItemBuilder::RESP_INFORMATION ? ' (information)' : ''),
            }, $placements);
            sort($parts);

            return implode(' + ', array_unique($parts));
        };
        // Phase 6C.2F: the stations Expo would wait for (preparation responsibilities only).
        $required = static fn (array $placements): array => array_values(array_unique(array_map(static fn ($p) => (int) $p['station_id'],
            array_filter($placements, static fn ($p) => (int) $p['station_key'] > 0 && ($p['responsibility'] ?? WorkItemBuilder::RESP_PREPARATION) === WorkItemBuilder::RESP_PREPARATION))));
        $moves = [];
        $impact = ['lines' => 0, 'responsibilities_added' => [], 'responsibilities_removed' => [], 'expo_changed' => 0, 'conflicts' => 0,
            'unassigned_before' => 0, 'unassigned_after' => 0, 'excluded_before' => 0, 'excluded_after' => 0, 'source_lines' => []];
        $count = static function (array $placements, string $what): int {
            foreach ($placements as $p) {
                if ($what === 'unassigned' && $p['assignment'] === 'unassigned') {
                    return 1;
                }
                if ($what === 'excluded' && $p['assignment'] === 'ignored' && ($p['routing_rule_id'] ?? null) !== null) {
                    return 1;
                }
            }

            return 0;
        };
        foreach ($lines as $l) {
            $bp = $before[$l->id] ?? [];
            $ap = $after[$l->id] ?? [];
            foreach (['unassigned', 'excluded'] as $w) {
                $impact["{$w}_before"] += $count($bp, $w);
                $impact["{$w}_after"] += $count($ap, $w);
            }
            $b = $label($bp);
            $a = $label($ap);
            if ($a === $b) {
                continue;
            }
            $impact['lines']++;
            $impact['source_lines'][] = (int) $l->id;
            $impact['expo_changed'] += (int) ($required($bp) !== $required($ap));
            $impact['conflicts'] += (int) collect($ap)->contains(fn ($p) => ($p['routing_status'] ?? null) === 'rule_conflict');
            $resp = static fn (array $ps) => array_map(static fn ($p) => ($names[$p['station_id']] ?? '#' . $p['station_id']) . ' · '
                . (($p['responsibility'] ?? null) === WorkItemBuilder::RESP_INFORMATION ? 'information' : 'preparation'), array_filter($ps, static fn ($p) => (int) $p['station_key'] > 0));
            foreach (array_diff($resp($ap), $resp($bp)) as $x) {
                $impact['responsibilities_added'][$x] = ($impact['responsibilities_added'][$x] ?? 0) + 1;
            }
            foreach (array_diff($resp($bp), $resp($ap)) as $x) {
                $impact['responsibilities_removed'][$x] = ($impact['responsibilities_removed'][$x] ?? 0) + 1;
            }
            $key = $b . ' → ' . $a;
            $moves[$key] ??= ['from' => $b, 'to' => $a, 'lines' => 0, 'examples' => []];
            $moves[$key]['lines']++;
            if (count($moves[$key]['examples']) < 5) {
                $moves[$key]['examples'][] = ['description' => $l->description, 'sent_at' => $l->source_created_at?->format('d M H:i'), 'kitchen_line' => (int) $l->quinos_kitchen_order_line_id];
            }
        }
        usort($moves, static fn ($x, $y) => $y['lines'] <=> $x['lines']);
        // Existing exceptions are never changed by applying (work already created keeps its station); they are counted here.
        $impact['open_exceptions'] = $impact['source_lines'] === [] ? 0 : (int) \App\Models\Kitchen\ExceptionCase::query()->whereIn('status', \App\Services\Kitchen\Exceptions\ExceptionCatalogue::ACTIVE)
                ->whereHas('subjects', fn ($q) => $q->where('subject_type', 'source_line')->whereIn('subject_id', array_slice($impact['source_lines'], 0, 5000)))->count();
        unset($impact['source_lines']);
        $conflicts = $this->draftConflicts($adds, $ends);

        return [
            'adds' => $adds, 'ends' => $ends, 'warnings' => $warnings, 'moves' => array_values($moves), 'impact' => $impact, 'conflicts' => $conflicts,
            'window' => ['days' => self::PREVIEW_DAYS, 'lines' => $lines->count(), 'truncated' => $lines->count() >= self::PREVIEW_LINES],
            'hash' => sha1(json_encode($rows->map(fn ($r) => [$r->id, $r->state, $r->end_pending, $r->version])->all())),
        ];
    }

    /**
     * Apply the draft: in force (or ended) from now, or from a later effective time. $hash must equal the preview the person
     * saw. Phase 6C.2F: refused while the draft has rule conflicts; the reason is recorded; never retroactive (an effective
     * time in the past is refused), so historical evidence and work already created are never remapped.
     */
    public function apply(string $hash, StaffUser $actor, ?string $reason = null, ?string $effective = null): array
    {
        return $this->tx(function () use ($hash, $actor, $reason, $effective) {
            RoutingRule::query()->where('state', 'draft')->orWhere('end_pending', true)->lockForUpdate()->get();
            $p = $this->preview();
            if (! hash_equals($p['hash'], $hash)) {
                throw ValidationException::withMessages(['apply' => 'The draft changed since the preview was shown. Review the preview again.']);
            }
            if ($p['adds']->isEmpty() && $p['ends']->isEmpty()) {
                throw ValidationException::withMessages(['apply' => 'There is nothing to apply.']);
            }
            if ($p['conflicts'] !== []) {
                throw ValidationException::withMessages(['apply' => 'The draft has conflicting rules: ' . implode(' ', $p['conflicts']) . ' Discard one of them first.']);
            }
            $now = $this->now();
            $from = $now;
            if ($effective !== null && trim($effective) !== '') {
                $at = Carbon::parse($effective)->format('Y-m-d H:i:s');
                if ($at < $now) {
                    throw ValidationException::withMessages(['effective_from' => 'Rules apply prospectively: choose now or a later time. Historical kitchen lines are never remapped.']);
                }
                $from = $at;
            }
            foreach ($p['adds'] as $a) {
                $a->forceFill(['state' => 'applied', 'valid_from' => $from, 'applied_by' => $actor->id, 'version' => $a->version + 1])->save();
            }
            foreach ($p['ends'] as $e) {
                $e->forceFill(['state' => 'ended', 'valid_to' => $from, 'end_pending' => false, 'ended_by' => $actor->id, 'version' => $e->version + 1])->save();
            }
            $summary = sprintf('Applied: %d routing rule(s) in force, %d ended%s. Work already created keeps its station.', $p['adds']->count(), $p['ends']->count(),
                $from !== $now ? ' from ' . $from : '') . ($reason !== null && trim($reason) !== '' ? ' Reason: ' . trim($reason) : '');
            $this->event(null, 'applied', $summary, ['in_force' => $p['adds']->pluck('id')->all(), 'ended' => $p['ends']->pluck('id')->all(),
                'valid_from' => $from, 'applied_at' => $now, 'reason' => $reason, 'impact' => $p['impact'],
                'preview_moves' => array_map(static fn ($m) => array_diff_key($m, ['examples' => 1]), $p['moves']), 'warnings' => $p['warnings']], $actor);

            return ['summary' => $summary, 'preview' => $p];
        });
    }

    /**
     * Phase 6C.2F: rules that would decide together (same subject, printer and order type, as they would stand after the
     * draft is applied) and contradict each other (RoutingRules::conflict).
     *
     * @return list<string>
     */
    private function draftConflicts($adds, $ends): array
    {
        $ending = $ends->pluck('id')->flip();
        $all = RoutingRule::query()->where(fn ($q) => $q->where('state', 'draft')->orWhere('state', 'applied'))->orderBy('id')->get()
            ->reject(fn (RoutingRule $r) => $ending->has($r->id));
        $out = [];
        foreach ($all->groupBy(fn (RoutingRule $r) => implode('|', [$r->scope, $r->quinos_item_id, $r->quinos_category_id, $r->quinos_printer_id,
            RoutingRules::normaliseType($r->orderType())])) as $group) {
            if ($group->count() > 1 && ($why = RoutingRules::conflict($group->values()->all())) !== null
                && $group->contains(fn (RoutingRule $r) => $r->state === 'draft')) {
                $out[] = $why;
            }
        }

        return $out;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function categoryKnown(int $id): bool
    {
        return $id > 0 && ItemRoutingSnapshot::query()->where('category_id', $id)->whereNull('observed_to')->exists();
    }

    private function locked(RoutingRule $rule, int $version): RoutingRule
    {
        $r = RoutingRule::query()->with('station:id,code,name,status')->lockForUpdate()->findOrFail($rule->id);
        if ((int) $r->version !== $version) {
            throw ValidationException::withMessages(['version' => 'Someone else changed this rule meanwhile. Reload the page and try again.']);
        }

        return $r;
    }

    private function fields(RoutingRule $r): array
    {
        return ['scope' => $r->scope, 'item' => $r->quinos_item_id, 'category' => $r->quinos_category_id, 'printer' => $r->quinos_printer_id,
            'subject_name' => $r->subject_name, 'printer_name' => $r->printer_name, 'action' => $r->action, 'station' => $r->station_id,
            'responsibility' => $r->givenResponsibility(), 'order_type' => $r->orderType()];
    }

    private function event(?RoutingRule $r, string $event, string $summary, array $details, StaffUser $actor): void
    {
        RoutingRuleEvent::query()->create(['routing_rule_id' => $r?->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 500),
            'details' => $details, 'actor_id' => $actor->id, 'created_at' => $this->now()]);
        StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_routing_rule.' . $event,
            'description' => mb_substr(($r ? "Routing rule #{$r->id}: " : 'Routing rules: ') . $summary, 0, 500)]);
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function tx(callable $fn): mixed
    {
        return DB::connection((string) config('kitchen.app_connection'))->transaction($fn);
    }
}
