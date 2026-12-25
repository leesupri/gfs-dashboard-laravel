<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ExceptionObservation;
use App\Models\Kitchen\ExceptionSubject;
use App\Services\Kitchen\Clock\TerminalOffsets;
use Illuminate\Support\Carbon;

/**
 * Writes system detections into the Exception Management Centre (exception-management.md, 7.3).
 *
 * - One problem, one exception: a detection whose fingerprint exists updates that exception
 *   (last_observed_at; a new observation row at most every observation_interval_seconds, or when
 *   the details change). It never creates a duplicate.
 * - A closed exception is never reopened automatically. If its condition stopped holding and then
 *   holds again, or a new primary subject appears, it is marked as recurred for a supervisor.
 * - A condition that stops holding moves an Open exception to AutoCleared (with the delay). An
 *   exception that is being worked keeps its status; only condition_cleared_at is set.
 * - Bursts fold many new exceptions of one code under a BURST parent. A parent never changes the
 *   status of its children.
 */
final class ExceptionRecorder
{
    public function __construct(private readonly array $cfg)
    {
    }

    /**
     * @param array{code: string, fingerprint: string, origin?: string, title?: string, severity?: string,
     *   subjects?: list<array{type: string, id: int, role?: string}>, findings?: list<array<string, mixed>>,
     *   details?: array<string, mixed>, quinos_sales_id?: ?int, station?: ?string, terminal?: ?string, subject_at?: ?string} $d
     * @return string created | observed | recurred
     */
    public function observe(array $d, string $now, string $runId): string
    {
        $ex = ExceptionCase::query()->where('fingerprint', $d['fingerprint'])->first();
        for ($hops = 0; $ex !== null && $ex->merged_into_id !== null && $hops < 5; $hops++) {
            $ex = ExceptionCase::query()->find($ex->merged_into_id) ?? $ex;
        }
        if ($ex === null) {
            $this->create($d, $now, $runId);

            return 'created';
        }

        $details = $d['details'] ?? [];
        $hash = self::hash($details);
        $changed = $hash !== self::hash($ex->details ?? []);
        $newSubjects = $this->addSubjects($ex, $d['subjects'] ?? [], $now);
        $result = 'observed';

        $closed = in_array($ex->status, ExceptionCatalogue::CLOSED, true);
        $returned = $ex->condition_cleared_at !== null;
        if ($closed && ($returned || $newSubjects > 0)) {
            $silent = in_array($ex->resolution_code, (array) $this->cfg['silent_recurrence_resolutions'], true)
                && $ex->status === 'resolved';
            $ex->recurred_at = $now;
            $ex->recurrence_count = (int) $ex->recurrence_count + 1;
            $ex->recurrence_reviewed = $silent;
            $this->event($ex, 'recurred', $ex->status, null, $silent ? 'Recorded silently: resolved as ' . $ex->resolution_code
                : ($returned ? 'The condition holds again after it had stopped.' : "{$newSubjects} new record(s) with the same condition."), $now);
            $result = 'recurred';
        } elseif (! $closed && $returned) {
            $this->event($ex, 'condition_returned', null, null, 'The condition holds again.', $now);
        }
        $ex->condition_cleared_at = null;

        $lastObservation = ExceptionObservation::query()->where('exception_id', $ex->id)->max('observed_at');
        $due = $changed || $result === 'recurred' || $lastObservation === null
            || Carbon::parse($now)->diffInSeconds(Carbon::parse($lastObservation), true) >= (int) $this->cfg['observation_interval_seconds'];
        if ($due) {
            ExceptionObservation::query()->create(['exception_id' => $ex->id, 'check_run' => $runId, 'observed_at' => $now,
                'details_hash' => $hash, 'details' => $changed ? $details : null]);
            $ex->observation_count = (int) $ex->observation_count + 1;
        }
        if ($changed) {
            $ex->details = $details;
            if (isset($d['title'])) {
                $ex->title = $d['title'];
            }
            $this->replaceFindings($ex, $d['findings'] ?? [], $now);
        }
        $ex->last_observed_at = $now;
        $ex->save();

        return $result;
    }

    /** The condition no longer holds (re-evaluated on the subject itself, never just "not in the window"). */
    public function conditionCleared(ExceptionCase $ex, string $now, string $why): void
    {
        if ($ex->condition_cleared_at !== null) {
            return;
        }
        if ($ex->status === 'open') {
            $delay = (int) Carbon::parse($now)->diffInSeconds($ex->first_observed_at, true);
            $ex->forceFill(['status' => 'auto_cleared', 'auto_cleared_at' => $now, 'condition_cleared_at' => $now,
                'version' => (int) $ex->version + 1])->save();
            $this->event($ex, 'auto_cleared', 'open', 'auto_cleared', $why . ' Cleared ' . self::duration($delay) . ' after it was first observed.', $now);

            return;
        }
        $ex->forceFill(['condition_cleared_at' => $now])->save();
        $this->event($ex, 'condition_cleared', null, null, $why . ' Status kept: ' . (ExceptionCatalogue::STATUSES[$ex->status] ?? $ex->status) . '.', $now);
    }

    /**
     * Fold new exceptions of each code under a BURST parent when at least `threshold` of them HAPPENED within
     * `window_minutes` of each other. Returns the number of children attached.
     *
     * Phase 6D reliability (P6): grouped by the time of the event (the send or record time, `subject_at`), placed on one
     * clock with the measured terminal offset where it is reliable (TerminalOffsets, "measured"), never by the time the
     * collector found them: records caught up together after an outage or an import are grouped only when they also
     * happened close together. The burst keeps, for every child, the source time, the first observation, the corrected
     * time and the offset confidence. Exceptions already in a group (a bill incident, a cause) keep their parent; a
     * BILL_INCIDENT parent can itself be part of a burst.
     *
     * @param list<string> $codes
     */
    public function groupBursts(array $codes, string $now, string $runId): int
    {
        $threshold = max(2, (int) $this->cfg['burst']['threshold']);
        $windowMinutes = (int) $this->cfg['burst']['window_minutes'];
        $window = $windowMinutes * 60;
        $windowStart = Carbon::parse($now)->subMinutes($windowMinutes)->format('Y-m-d H:i:s');
        $clock = new TerminalOffsets();
        $attached = 0;
        foreach ($codes as $code) {
            $recent = ExceptionCase::query()->where('code', $code)->whereIn('origin', ['integrity_check', 'system'])->whereNull('merged_into_id')
                ->where('first_observed_at', '>=', $windowStart)->orderBy('id')
                ->get(['id', 'parent_exception_id', 'first_observed_at', 'subject_at', 'terminal'])
                ->filter(fn ($e) => $e->parent_exception_id === null)->values();
            if ($recent->isEmpty()) {
                continue;
            }
            $times = [];
            foreach ($recent as $e) {
                $times[$e->id] = self::eventTime($clock, $e);
            }
            $bursts = ExceptionCase::query()->where('code', 'BURST')->where('fingerprint', 'like', 'BURST|' . $code . '|%')
                ->where(fn ($q) => $q->whereNull('condition_cleared_at')->orWhere('last_observed_at', '>=', $windowStart))->orderBy('id')->get();
            $join = [];
            $left = [];
            foreach ($recent as $e) {
                $t = strtotime($times[$e->id]['at']);
                $into = $bursts->first(function ($b) use ($t, $window) {
                    [$from, $to] = self::burstRange($b);

                    return $from !== null && $t >= strtotime($from) - $window && $t <= strtotime($to) + $window;
                });
                $into !== null ? $join[$into->id][] = $e : $left[] = $e;
            }
            // New clusters: events linked while the gap to the previous one is at most the window; a cluster is a burst
            // when `threshold` of its events fall within one window.
            usort($left, fn ($a, $b) => [$times[$a->id]['at'], $a->id] <=> [$times[$b->id]['at'], $b->id]);
            $clusters = [];
            foreach ($left as $e) {
                $i = count($clusters) - 1;
                if ($i >= 0 && strtotime($times[$e->id]['at']) - strtotime($times[end($clusters[$i])->id]['at']) <= $window) {
                    $clusters[$i][] = $e;
                } else {
                    $clusters[] = [$e];
                }
            }
            foreach ($clusters as $members) {
                if (self::densest(array_map(fn ($e) => strtotime($times[$e->id]['at']), $members), $window) >= $threshold) {
                    $attached += $this->writeBurst($code, null, $members, $times, $clock, $now, $runId);
                }
            }
            foreach ($join as $burstId => $members) {
                $attached += $this->writeBurst($code, $bursts->firstWhere('id', $burstId), $members, $times, $clock, $now, $runId);
            }
        }
        $this->clearSpentBursts($codes, $now);

        return $attached;
    }

    /**
     * Create or extend one burst with these new members; the title and details cover every child.
     *
     * @param list<ExceptionCase> $members
     */
    private function writeBurst(string $code, ?ExceptionCase $parent, array $members, array &$times, TerminalOffsets $clock, string $now, string $runId): int
    {
        $children = ExceptionCase::query()->where(fn ($q) => $q->whereIn('id', array_map(fn ($e) => $e->id, $members))
            ->orWhere(fn ($q) => $parent ? $q->where('parent_exception_id', $parent->id) : $q->whereRaw('1 = 0')))
            ->orderBy('id')->get(['id', 'first_observed_at', 'subject_at', 'terminal']);
        foreach ($children as $c) {
            $times[$c->id] ??= self::eventTime($clock, $c);
        }
        $at = array_map(fn ($c) => $times[$c->id]['at'], $children->all());
        $count = $children->count();
        $from = $children->min(fn ($c) => $c->first_observed_at->format('Y-m-d H:i:s'));
        $to = $children->max(fn ($c) => $c->first_observed_at->format('Y-m-d H:i:s'));
        $sentFrom = $children->min(fn ($c) => $c->subject_at?->format('Y-m-d H:i:s'));
        $sentTo = $children->max(fn ($c) => $c->subject_at?->format('Y-m-d H:i:s'));
        $fingerprint = $parent?->fingerprint ?? 'BURST|' . $code . '|' . Carbon::parse(min($at))->format('YmdHis');
        $title = sprintf('%d × %s between %s and %s', $count, ExceptionCatalogue::title($code), Carbon::parse($from)->format('H:i'), Carbon::parse($to)->format('H:i'));
        if ($sentFrom !== null) {
            $title .= sprintf(' (sent %s–%s)', Carbon::parse($sentFrom)->format('j M H:i'), Carbon::parse($sentTo)->format('j M H:i'));
        }
        $corrected = array_values(array_filter($children->map(fn ($c) => $times[$c->id]['corrected_at'])->all()));
        $confidence = array_count_values($children->map(fn ($c) => $times[$c->id]['confidence'])->all());
        ksort($confidence);
        $uncertain = in_array($code, ExceptionCatalogue::UNCERTAIN_CODES, true);
        $this->observe(['code' => 'BURST', 'origin' => 'system', 'fingerprint' => $fingerprint, 'title' => mb_substr($title, 0, 255),
            'severity' => $uncertain ? (ExceptionCatalogue::CODES[$code][2] ?? 'review') : null,
            'details' => ['of_code' => $code, 'children' => $count, 'from' => $from, 'to' => $to, 'sent_from' => $sentFrom, 'sent_to' => $sentTo,
                'event_from' => min($at), 'event_to' => max($at), 'grouped_by' => 'event_time', 'clock_confidence' => $confidence, 'uncertain' => $uncertain,
                'event_times' => array_slice($children->map(fn ($c) => ['exception' => $c->id] + $times[$c->id] + ['first_observed_at' => $c->first_observed_at->format('Y-m-d H:i:s')])->all(), 0, 200)],
            'subject_at' => min($at),
            'findings' => [['finding_code' => 'BURST_DETECTED', 'summary' => $title . ($uncertain
                ? '. These are uncertain findings (the routing or the bill at send time was not observed), not confirmed failures: review them together.'
                : '. This usually means a collector, Quinos or configuration problem, not separate failures.')
                . sprintf(' Grouped by when they happened (%s to %s%s), not by when they were found.', Carbon::parse(min($at))->format('j M H:i:s'), Carbon::parse(max($at))->format('H:i:s'),
                    $corrected !== [] ? ', terminal times placed on one clock where the offset was measured' : ''),
                'evidence_class' => 'inferred', 'source_kind' => 'rule', 'rule_code' => 'BURST', 'rule_version' => 2, 'observed_at' => $now]]], $now, $runId);
        $parent = ExceptionCase::query()->where('fingerprint', $fingerprint)->first();
        $attached = 0;
        foreach ($members as $child) {
            ExceptionCase::query()->whereKey($child->id)->whereNull('parent_exception_id')->update(['parent_exception_id' => $parent->id]);
            $this->event(ExceptionCase::query()->find($child->id), 'grouped', null, $parent->reference, 'Grouped under a burst. Its own status is kept.', $now);
            $attached++;
        }

        return $attached;
    }

    /**
     * Phase 6D reliability (P6): missing-record findings of one bill, grouped as one BILL_INCIDENT when at least two of them
     * happened within `related_window_minutes` of each other (by corrected event time). Separate incidents on the same bill
     * (sends far apart) stay separate. The parent lists the items, the modifiers that follow them and the save batches;
     * every line keeps its own exception, evidence and status, and a decision on the parent changes none of them.
     *
     * @param list<string> $codes
     */
    public function groupBillIncidents(array $codes, string $since, string $now, string $runId): int
    {
        $window = max(1, (int) ($this->cfg['related_window_minutes'] ?? 30)) * 60;
        $clock = new TerminalOffsets();
        $rows = ExceptionCase::query()->whereIn('code', $codes)->whereNull('merged_into_id')->whereNotNull('quinos_sales_id')->where('quinos_sales_id', '>', 0)
            ->where(fn ($q) => $q->where('last_observed_at', '>=', $since)->orWhereIn('status', ExceptionCatalogue::ACTIVE))
            ->orderBy('id')->get(['id', 'code', 'parent_exception_id', 'quinos_sales_id', 'details', 'title', 'first_observed_at', 'subject_at', 'terminal', 'condition_cleared_at', 'status']);
        $existing = ExceptionCase::query()->where('code', 'BILL_INCIDENT')->whereIn('quinos_sales_id', $rows->pluck('quinos_sales_id')->unique()->all() ?: [0])->get()->groupBy('quinos_sales_id');
        $attached = 0;
        foreach ($rows->groupBy('quinos_sales_id') as $bill => $list) {
            $parents = $existing->get($bill) ?? collect();
            // members: ungrouped findings that still hold, and those already under this bill's incidents (whatever their state)
            $holds = static fn ($e) => $e->condition_cleared_at === null && ! in_array($e->status, ExceptionCatalogue::CLOSED, true);
            $members = $list->filter(fn ($e) => ($e->parent_exception_id === null && $holds($e)) || $parents->contains('id', $e->parent_exception_id))->values();
            if ($members->count() < 2) {
                continue;
            }
            $times = [];
            foreach ($members as $e) {
                $times[$e->id] = self::eventTime($clock, $e);
            }
            $sorted = $members->sortBy(fn ($e) => [$times[$e->id]['at'], $e->id])->values()->all();
            $clusters = [];
            foreach ($sorted as $e) {
                $i = count($clusters) - 1;
                if ($i >= 0 && strtotime($times[$e->id]['at']) - strtotime($times[end($clusters[$i])->id]['at']) <= $window) {
                    $clusters[$i][] = $e;
                } else {
                    $clusters[] = [$e];
                }
            }
            foreach ($clusters as $cluster) {
                if (count($cluster) < 2) {
                    continue;
                }
                $holding = array_filter($cluster, $holds);
                // the incident a member already belongs to keeps its fingerprint; otherwise the first event's time names it
                $parentId = collect($cluster)->pluck('parent_exception_id')->filter()->first();
                $parent = $parentId !== null ? $parents->firstWhere('id', $parentId) : null;
                if ($parent === null && count($holding) < 2) {
                    continue;   // a new incident needs two findings that hold
                }
                $at = array_map(fn ($e) => $times[$e->id]['at'], $cluster);
                $fingerprint = $parent?->fingerprint ?? 'BILL_INCIDENT|' . $bill . '|' . Carbon::parse(min($at))->format('YmdHis');
                $items = $modifiers = [];
                $byCode = [];
                foreach ($cluster as $e) {
                    $d = (array) $e->details;
                    $holdsNow = $holds($e);
                    if ($holdsNow) {
                        $byCode[$e->code] = ($byCode[$e->code] ?? 0) + 1;
                    }
                    $n = self::missingLines($e->code, $d);
                    $items[] = ['exception' => $e->id, 'code' => $e->code, 'description' => trim((string) ($d['description'] ?? $e->title)), 'lines' => $n,
                        'sales_line' => $d['sales_line'] ?? null, 'terminal' => $e->terminal, 'holds' => $holdsNow] + $times[$e->id];
                    foreach ($holdsNow ? (array) ($d['modifiers'] ?? []) : [] as $m) {
                        $modifiers[] = $m + ['exception' => $e->id];
                    }
                }
                $current = array_values(array_filter($items, static fn ($i) => $i['holds']));
                $batches = self::batches($current ?: $items);
                $nItems = array_sum(array_column($current, 'lines'));
                $nMods = self::routedModifiers($modifiers);
                // the title shows the times as the terminals recorded them (what Quinos and the POS show); the grouping
                // and event_from/event_to use the corrected times where the offset was measured
                $src = array_map(fn ($e) => $times[$e->id]['source_at'] ?? $times[$e->id]['at'], $cluster);
                $corrected = array_filter($cluster, fn ($e) => $times[$e->id]['corrected_at'] !== null && $times[$e->id]['corrected_at'] !== $times[$e->id]['source_at']);
                $title = sprintf('Bill %d: %d item%s without a kitchen record%s · %s–%s', $bill, $nItems, $nItems === 1 ? '' : 's',
                    $nMods === 0 ? '' : sprintf(' (+%d modifier%s)', $nMods, $nMods === 1 ? '' : 's'),
                    Carbon::parse(min($src))->format('H:i'), Carbon::parse(max($src))->format('H:i'));
                $uncertain = array_diff(array_keys($byCode), ['TXN_EXPECTED_NOT_OBSERVED', 'TXN_GROUP_SHORT']) !== [];
                $this->observe(['code' => 'BILL_INCIDENT', 'origin' => 'system', 'fingerprint' => $fingerprint, 'title' => mb_substr($title, 0, 255),
                    'severity' => $uncertain && ! isset($byCode['TXN_EXPECTED_NOT_OBSERVED']) && ! isset($byCode['TXN_GROUP_SHORT']) ? 'review' : null,
                    'quinos_sales_id' => (int) $bill, 'subject_at' => min($at),
                    'subjects' => [['type' => 'bill', 'id' => (int) $bill]],
                    'details' => ['bill' => (int) $bill, 'children' => count($cluster), 'holding' => count($holding), 'codes' => $byCode, 'items' => $nItems,
                        'modifiers_following' => $nMods, 'modifiers_listed' => count($modifiers), 'save_batches' => count($batches), 'event_from' => min($at), 'event_to' => max($at),
                        'source_from' => min($src), 'source_to' => max($src), 'corrected_lines' => count($corrected), 'grouped_by' => 'event_time', 'window_minutes' => intdiv($window, 60), 'lines' => $items, 'modifiers' => $modifiers, 'batches' => $batches],
                    'findings' => [['finding_code' => 'BILL_INCIDENT_GROUPED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                        'summary' => sprintf('%s (terminal times). %d finding(s) on the bill that happened within %d minutes of one another (%s), in %d save batch(es).%s Each line keeps its own finding, evidence and status; a decision here changes none of them.',
                            $title, count($cluster), intdiv($window, 60), implode(', ', array_map(fn ($c, $n) => $n . ' × ' . ExceptionCatalogue::title($c), array_keys($byCode), $byCode)), count($batches),
                            $corrected === [] ? '' : sprintf(' On one clock (measured terminal offset): %s–%s.', Carbon::parse(min($at))->format('H:i:s'), Carbon::parse(max($at))->format('H:i:s'))),
                        'rule_code' => 'BILL_INCIDENT', 'rule_version' => 1, 'observed_at' => $now]]], $now, $runId);
                $parent = ExceptionCase::query()->where('fingerprint', $fingerprint)->first();
                foreach ($cluster as $child) {
                    if ($child->parent_exception_id !== null) {
                        continue;
                    }
                    ExceptionCase::query()->whereKey($child->id)->update(['parent_exception_id' => $parent->id]);
                    $this->event(ExceptionCase::query()->find($child->id), 'grouped', null, $parent->reference,
                        'Grouped under its bill\'s incident. Its own status is kept.', $now);
                    $attached++;
                }
            }
        }
        // an incident whose findings all stopped holding no longer shows a problem
        foreach (ExceptionCase::query()->where('code', 'BILL_INCIDENT')->whereNull('condition_cleared_at')->get() as $p) {
            $children = ExceptionCase::query()->where('parent_exception_id', $p->id);
            if ((clone $children)->exists() && ! (clone $children)->whereNull('condition_cleared_at')->whereNotIn('status', ExceptionCatalogue::CLOSED)->exists()) {
                $this->conditionCleared($p, $now, 'None of the bill\'s grouped findings holds any more.');
            }
        }

        return $attached;
    }

    /**
     * Lines saved together: the same terminal, each within 120 s of the previous one (by source time).
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{terminal: ?string, from: string, to: string, lines: int}>
     */
    private static function batches(array $items): array
    {
        usort($items, fn ($a, $b) => [(string) $a['terminal'], (string) $a['source_at']] <=> [(string) $b['terminal'], (string) $b['source_at']]);
        $out = [];
        foreach ($items as $i) {
            $k = count($out) - 1;
            $s = (string) ($i['source_at'] ?? $i['at']);
            if ($k >= 0 && $out[$k]['terminal'] === $i['terminal'] && strtotime($s) - strtotime($out[$k]['to']) <= 120) {
                $out[$k]['to'] = $s;
                $out[$k]['lines'] += (int) $i['lines'];
            } else {
                $out[] = ['terminal' => $i['terminal'], 'from' => $s, 'to' => $s, 'lines' => (int) $i['lines']];
            }
        }

        return $out;
    }

    /**
     * Sales lines without a kitchen record that one missing-record exception stands for: one for a single line, the
     * shortfall for a repeated item (sales lines minus kitchen lines, at least one). Shared by the bill incident's
     * count and the Order Investigation summary (Phase 6E.2) so both count the same way.
     *
     * @param array<string, mixed> $details
     */
    public static function missingLines(string $code, array $details): int
    {
        return $code === 'TXN_GROUP_SHORT' || isset($details['sales_lines'])
            ? max(1, (int) ($details['sales_lines'] ?? 1) - (int) ($details['kitchen_lines'] ?? 0)) : 1;
    }

    /**
     * Listed modifiers routed to Kitchen Display: they are missing kitchen lines too; the others are listed only.
     *
     * @param iterable<array<string, mixed>> $modifiers
     */
    public static function routedModifiers(iterable $modifiers): int
    {
        $n = 0;
        foreach ($modifiers as $m) {
            $n += empty($m['routed_to_kds']) ? 0 : 1;
        }

        return $n;
    }

    /**
     * When an exception's event happened: its subject time, corrected to the reference terminal's clock where the
     * terminal offset is measured; the source time otherwise; the first observation when it has no subject time.
     *
     * @return array{at: string, source_at: ?string, corrected_at: ?string, offset_seconds: ?int, confidence: string}
     */
    private static function eventTime(TerminalOffsets $clock, ExceptionCase $e): array
    {
        $source = $e->subject_at?->format('Y-m-d H:i:s');
        if ($source === null) {
            return ['at' => $e->first_observed_at->format('Y-m-d H:i:s'), 'source_at' => null, 'corrected_at' => null, 'offset_seconds' => null, 'confidence' => 'no_event_time'];
        }
        $c = $clock->correct($e->terminal, $source);

        return ['at' => $c['corrected_at'] ?? $source, 'source_at' => $source, 'corrected_at' => $c['corrected_at'], 'offset_seconds' => $c['offset_seconds'],
            'confidence' => $e->terminal === null ? 'no_terminal' : $c['confidence']];
    }

    /** @return array{0: ?string, 1: ?string} a burst's event range (older bursts: their send range) */
    private static function burstRange(ExceptionCase $b): array
    {
        $d = (array) $b->details;

        return [$d['event_from'] ?? $d['sent_from'] ?? null, $d['event_to'] ?? $d['sent_to'] ?? null];
    }

    /** The largest number of these times within one window. @param list<int> $t */
    private static function densest(array $t, int $window): int
    {
        sort($t);
        $best = 0;
        for ($i = 0, $j = 0, $n = count($t); $j < $n; $j++) {
            while ($t[$j] - $t[$i] > $window) {
                $i++;
            }
            $best = max($best, $j - $i + 1);
        }

        return $best;
    }

    /**
     * Phase 6C.2C: a burst whose grouped exceptions all stopped holding (for example reassessed with new evidence)
     * no longer shows a problem. Its children keep their own status and history.
     *
     * @param list<string> $codes
     */
    private function clearSpentBursts(array $codes, string $now): void
    {
        foreach ($codes as $code) {
            $parents = ExceptionCase::query()->where('code', 'BURST')->where('fingerprint', 'like', 'BURST|' . $code . '|%')
                ->whereNull('condition_cleared_at')->get();
            foreach ($parents as $p) {
                $children = ExceptionCase::query()->where('parent_exception_id', $p->id);
                $holding = (clone $children)->whereNull('condition_cleared_at')->whereNotIn('status', ExceptionCatalogue::CLOSED)->exists();
                if (! $holding && (clone $children)->exists()) {
                    $this->conditionCleared($p, $now, 'None of the grouped exceptions holds any more.');
                }
            }
        }
    }

    /**
     * Fold exceptions that share a probable configuration cause (details.cause_key) under one
     * ROUTING_CAUSE parent, across the given codes, so a supervisor sees one cause instead of many
     * exceptions. Needs at least two children. A parent never changes the status of its children;
     * a child already grouped (by a burst or another cause) keeps its parent. A parent whose children
     * have all stopped holding is marked as cleared itself.
     *
     * @param list<string> $codes
     */
    public function groupByCause(array $codes, string $since, string $now, string $runId, string $parentCode = 'ROUTING_CAUSE'): int
    {
        $rows = ExceptionCase::query()->whereIn('code', $codes)->whereNull('merged_into_id')
            ->where(fn ($q) => $q->where('last_observed_at', '>=', $since)->orWhereIn('status', ExceptionCatalogue::ACTIVE))
            ->orderBy('id')->get(['id', 'code', 'parent_exception_id', 'details', 'first_observed_at', 'condition_cleared_at', 'status']);
        $attached = 0;
        $seen = [];
        foreach ($rows->groupBy(fn ($r) => (string) ($r->details['cause_key'] ?? '')) as $cause => $members) {
            if ($cause === '') {
                continue;
            }
            $fingerprint = $parentCode . '|' . sha1($cause);
            $parent = ExceptionCase::query()->where('fingerprint', $fingerprint)->first();
            $children = ExceptionCase::query()->whereIn('code', $codes)->where(fn ($q) => $q->whereIn('id', $members->pluck('id'))
                ->orWhere(fn ($q) => $parent ? $q->where('parent_exception_id', $parent->id) : $q->whereRaw('1 = 0')))
                ->get(['id', 'code', 'first_observed_at', 'condition_cleared_at', 'status']);
            $holding = $children->filter(fn ($c) => $c->condition_cleared_at === null && ! in_array($c->status, ExceptionCatalogue::CLOSED, true));
            if ($children->count() < 2 || $holding->isEmpty()) {
                continue;
            }
            $seen[$fingerprint] = true;
            $from = $children->min(fn ($c) => $c->first_observed_at->format('Y-m-d H:i:s'));
            $kinds = $children->pluck('code')->unique()->values();
            $title = sprintf('%d exceptions with one probable cause: %s', $children->count(), self::causeLabel($cause));
            $why = $parentCode === 'ROUTING_CAUSE' ? 'they share this configuration evidence' : 'they are waiting at the same station in the same period';
            $this->observe(['code' => $parentCode, 'origin' => 'system', 'fingerprint' => $fingerprint, 'title' => mb_substr($title, 0, 250),
                'details' => ['cause_key' => $cause, 'children' => $children->count(), 'holding' => $holding->count(), 'codes' => $kinds->all()], 'subject_at' => $from,
                'findings' => [['finding_code' => 'CAUSE_GROUPED', 'evidence_class' => 'inferred', 'source_kind' => 'rule',
                    'summary' => $title . ' (' . $kinds->map(fn ($c) => ExceptionCatalogue::title($c))->implode(', ') . "). Grouped because {$why}; each keeps its own status and decision.",
                    'rule_code' => $parentCode, 'rule_version' => 1, 'observed_at' => $now]]], $now, $runId);
            $parent = ExceptionCase::query()->where('fingerprint', $fingerprint)->first();
            foreach ($members as $child) {
                if ($child->parent_exception_id !== null) {
                    continue;
                }
                ExceptionCase::query()->whereKey($child->id)->update(['parent_exception_id' => $parent->id]);
                $this->event(ExceptionCase::query()->find($child->id), 'grouped', null, $parent->reference,
                    'Grouped under a probable ' . ($parentCode === 'ROUTING_CAUSE' ? 'configuration' : 'station') . ' cause. Its own status is kept.', $now);
                $attached++;
            }
        }
        // A cause parent of these codes whose children all stopped holding: the cause no longer shows.
        $parents = ExceptionCase::query()->where('code', $parentCode)->whereNull('condition_cleared_at')
            ->whereIn('id', ExceptionCase::query()->select('parent_exception_id')->whereIn('code', $codes)->whereNotNull('parent_exception_id'))->get();
        foreach ($parents as $p) {
            if (isset($seen[$p->fingerprint])) {
                continue;
            }
            $active = ExceptionCase::query()->where('parent_exception_id', $p->id)->whereNull('condition_cleared_at')
                ->whereNotIn('status', ExceptionCatalogue::CLOSED)->exists();
            if (! $active) {
                $this->conditionCleared($p, $now, 'None of the grouped exceptions holds any more.');
            }
        }

        return $attached;
    }

    /** A readable label for a cause key (IntegrityChecker and ConfigIntegrityChecker). */
    public static function causeLabel(string $cause): string
    {
        $num = static fn (string $prefix) => (int) substr($cause, strlen($prefix));

        return match (true) {
            str_starts_with($cause, 'config_change:item:') => 'item routing changed near the send (item #' . $num('config_change:item:') . ')',
            str_starts_with($cause, 'config_change:printer:') => 'printer Kitchen Display flag changed near the send (printer #' . $num('config_change:printer:') . ')',
            str_starts_with($cause, 'item_routing:item:') => 'item #' . $num('item_routing:item:') . ' has no Kitchen Display route but produced kitchen records',
            str_starts_with($cause, 'station_differs:item:') => 'item #' . $num('station_differs:item:') . ' reaches another station than its routing',
            str_starts_with($cause, 'station_text:') => 'one station text',
            str_starts_with($cause, 'printer:') => 'configuration of printer #' . $num('printer:'),
            str_starts_with($cause, 'printers:') => 'printers ' . substr($cause, 9),
            str_starts_with($cause, 'station:') => 'portal station #' . $num('station:') . ' mapping',
            str_starts_with($cause, 'ack_station:') => 'orders waiting for acknowledgement at station #' . (int) explode(':', $cause)[1] . ' (is its screen watched?)',
            str_starts_with($cause, 'station_cause:') => 'orders needing attention at station #' . (int) explode(':', $cause)[1] . ' within minutes of each other (is its screen watched?)',
            $cause === 'rule:no_printer' => 'active items with no printer and no no-preparation rule',
            str_starts_with($cause, 'name:') => 'one printer name',
            default => $cause,
        };
    }

    public function event(ExceptionCase $ex, string $event, ?string $from, ?string $to, ?string $reason, string $now, ?int $staffId = null): void
    {
        ExceptionEvent::query()->create(['exception_id' => $ex->id, 'event' => $event, 'from_value' => $from, 'to_value' => $to,
            'reason' => $reason === null ? null : mb_substr($reason, 0, 1000), 'actor_type' => $staffId === null ? 'system' : 'staff',
            'actor_id' => $staffId, 'created_at' => $now]);
    }

    public static function reference(ExceptionCase $ex): string
    {
        return ($ex->origin === 'manual' ? 'KIN-' : 'KEX-') . str_pad((string) $ex->id, 6, '0', STR_PAD_LEFT);
    }

    private function create(array $d, string $now, string $runId): ExceptionCase
    {
        $code = $d['code'];
        $def = ExceptionCatalogue::CODES[$code] ?? [$code, 'transaction', 'review'];
        $ex = ExceptionCase::query()->create([
            'origin' => $d['origin'] ?? 'integrity_check', 'check_type' => $def[1], 'code' => $code,
            'severity' => $d['severity'] ?? $def[2], 'fingerprint' => $d['fingerprint'], 'title' => $d['title'] ?? $def[0],
            'status' => 'open', 'observation_count' => 1, 'first_observed_at' => $now, 'last_observed_at' => $now,
            'quinos_sales_id' => $d['quinos_sales_id'] ?? null, 'station' => $d['station'] ?? null, 'terminal' => $d['terminal'] ?? null,
            'subject_at' => $d['subject_at'] ?? null, 'details' => $d['details'] ?? [],
        ]);
        $ex->forceFill(['reference' => self::reference($ex)])->save();
        $this->addSubjects($ex, $d['subjects'] ?? [], $now);
        ExceptionObservation::query()->create(['exception_id' => $ex->id, 'check_run' => $runId, 'observed_at' => $now,
            'details_hash' => self::hash($d['details'] ?? []), 'details' => $d['details'] ?? []]);
        foreach ($d['findings'] ?? [] as $f) {
            $this->finding($ex, $f, $now);
        }
        $this->event($ex, 'created', null, 'open', ExceptionCatalogue::explanation($code), $now);

        return $ex;
    }

    /** @return int number of new primary subjects */
    private function addSubjects(ExceptionCase $ex, array $subjects, string $now): int
    {
        $new = 0;
        $existing = ExceptionSubject::query()->where('exception_id', $ex->id)->get(['subject_type', 'subject_id'])
            ->map(fn ($s) => $s->subject_type . ':' . $s->subject_id)->flip();
        foreach ($subjects as $s) {
            if (isset($existing[$s['type'] . ':' . $s['id']])) {
                continue;
            }
            ExceptionSubject::query()->create(['exception_id' => $ex->id, 'subject_type' => $s['type'], 'subject_id' => (int) $s['id'],
                'role' => $s['role'] ?? 'primary', 'linked_by' => 'system', 'created_at' => $now]);
            $existing[$s['type'] . ':' . $s['id']] = true;
            if (($s['role'] ?? 'primary') === 'primary') {
                $new++;
            }
        }

        return $new;
    }

    private function replaceFindings(ExceptionCase $ex, array $findings, string $now): void
    {
        if ($findings === []) {
            return;
        }
        $old = ExceptionFinding::query()->where('exception_id', $ex->id)->whereNull('superseded_by_id')
            ->where('source_kind', '!=', 'staff_statement')->pluck('id');
        $first = null;
        foreach ($findings as $f) {
            $row = $this->finding($ex, $f, $now);
            $first ??= $row->id;
        }
        if ($old->isNotEmpty()) {
            ExceptionFinding::query()->whereIn('id', $old)->update(['superseded_by_id' => $first]);
        }
    }

    private function finding(ExceptionCase $ex, array $f, string $now): ExceptionFinding
    {
        return ExceptionFinding::query()->create(ExceptionFinding::withSteps([
            'exception_id' => $ex->id, 'quinos_sales_id' => $f['quinos_sales_id'] ?? $ex->quinos_sales_id,
            'finding_code' => $f['finding_code'], 'summary' => mb_substr((string) $f['summary'], 0, 500),
            'evidence_class' => $f['evidence_class'], 'source_kind' => $f['source_kind'],
            'source_table' => $f['source_table'] ?? null, 'source_id' => $f['source_id'] ?? null,
            'source_at' => $f['source_at'] ?? null, 'source_terminal' => $f['source_terminal'] ?? null,
            'observed_at' => $f['observed_at'] ?? $now, 'rule_code' => $f['rule_code'] ?? null,
            'rule_version' => $f['rule_version'] ?? null, 'statement_by' => $f['statement_by'] ?? null, 'created_at' => $now,
        ], $f['suggested_steps'] ?? ExceptionCatalogue::steps((string) $ex->code)));
    }

    private static function hash(array $details): string
    {
        ksort($details);

        return sha1((string) json_encode($details));
    }

    public static function duration(int $seconds): string
    {
        if ($seconds < 120) {
            return $seconds . ' s';
        }
        if ($seconds < 7200) {
            return round($seconds / 60) . ' min';
        }

        return round($seconds / 3600, 1) . ' h';
    }
}
