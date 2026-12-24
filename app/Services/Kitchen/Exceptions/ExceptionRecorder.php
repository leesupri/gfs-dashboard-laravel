<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ExceptionObservation;
use App\Models\Kitchen\ExceptionSubject;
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
     * Fold new exceptions of each code under a BURST parent when there are at least `threshold`
     * within `window_minutes`. Returns the number of children attached.
     *
     * @param list<string> $codes
     */
    public function groupBursts(array $codes, string $now, string $runId): int
    {
        $threshold = max(2, (int) $this->cfg['burst']['threshold']);
        $windowStart = Carbon::parse($now)->subMinutes((int) $this->cfg['burst']['window_minutes'])->format('Y-m-d H:i:s');
        $attached = 0;
        foreach ($codes as $code) {
            $recent = ExceptionCase::query()->where('code', $code)->where('origin', 'integrity_check')
                ->where('first_observed_at', '>=', $windowStart)->orderBy('first_observed_at')->get(['id', 'parent_exception_id', 'first_observed_at']);
            if ($recent->count() < $threshold) {
                continue;
            }
            $parent = ExceptionCase::query()->where('code', 'BURST')->where('fingerprint', 'like', 'BURST|' . $code . '|%')
                ->where('last_observed_at', '>=', $windowStart)->orderByDesc('id')->first();
            $fingerprint = $parent?->fingerprint ?? 'BURST|' . $code . '|' . Carbon::parse($recent->first()->first_observed_at)->format('YmdHis');
            $children = ExceptionCase::query()->where(fn ($q) => $q->whereIn('id', $recent->pluck('id'))
                ->orWhere(fn ($q) => $parent ? $q->where('parent_exception_id', $parent->id) : $q->whereRaw('1 = 0')));
            $count = (clone $children)->count();
            $from = (clone $children)->min('first_observed_at');
            $to = (clone $children)->max('first_observed_at');
            $title = sprintf('%d × %s between %s and %s', $count, ExceptionCatalogue::title($code),
                Carbon::parse($from)->format('H:i'), Carbon::parse($to)->format('H:i'));
            // Phase 6C.2B: rows caught up after an outage are detected together long after they were sent, so the
            // send-time range (what staff need) is named next to the detection range.
            $sentFrom = (clone $children)->min('subject_at');
            $sentTo = (clone $children)->max('subject_at');
            if ($sentFrom !== null) {
                $title .= sprintf(' (sent %s–%s)', Carbon::parse($sentFrom)->format('j M H:i'), Carbon::parse($sentTo)->format('j M H:i'));
            }
            $uncertain = in_array($code, ExceptionCatalogue::UNCERTAIN_CODES, true);
            $this->observe(['code' => 'BURST', 'origin' => 'system', 'fingerprint' => $fingerprint, 'title' => mb_substr($title, 0, 255),
                'severity' => $uncertain ? (ExceptionCatalogue::CODES[$code][2] ?? 'review') : null,
                'details' => ['of_code' => $code, 'children' => $count, 'from' => $from, 'to' => $to, 'sent_from' => $sentFrom, 'sent_to' => $sentTo, 'uncertain' => $uncertain],
                'subject_at' => $from,
                'findings' => [['finding_code' => 'BURST_DETECTED', 'summary' => $title . ($uncertain
                    ? '. These are uncertain findings (the routing or the bill at send time was not observed), not confirmed failures: review them together.'
                    : '. This usually means a collector, Quinos or configuration problem, not separate failures.'),
                    'evidence_class' => 'inferred', 'source_kind' => 'rule', 'rule_code' => 'BURST', 'rule_version' => 1, 'observed_at' => $now]]], $now, $runId);
            $parent = ExceptionCase::query()->where('fingerprint', $fingerprint)->first();
            foreach ($recent as $child) {
                if ($child->parent_exception_id !== null) {
                    continue;
                }
                ExceptionCase::query()->whereKey($child->id)->update(['parent_exception_id' => $parent->id]);
                $this->event(ExceptionCase::query()->find($child->id), 'grouped', null, $parent->reference,
                    'Grouped under a burst. Its own status is kept.', $now);
                $attached++;
            }
        }
        $this->clearSpentBursts($codes, $now);

        return $attached;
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
