<?php

namespace App\Services\Kitchen\Routing;

use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationEvent;
use App\Models\Kitchen\StationPrinter;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Portal station configuration (station-routing.md, 4). Application database only: nothing here
 * reads or changes Quinos, and no exception is changed by a configuration change. The next check
 * run re-evaluates the configuration exceptions on their own conditions.
 *
 * Printer assignments are drafts until applied. Applying sets valid_from (and valid_to for removals)
 * to the time of applying, so history is never rewritten: earlier kitchen records keep the
 * assignment that was in force when they were sent. Every change writes a station event and a
 * staff audit log row.
 */
final class StationService
{
    public function __construct(private readonly ConfigIntegrityChecker $checker)
    {
    }

    public function create(array $data, StaffUser $actor): Station
    {
        return $this->tx(function () use ($data, $actor) {
            $s = Station::query()->create(['code' => $data['code'], 'name' => $data['name'], 'description' => $data['description'] ?? null,
                'kind' => $data['kind'], 'sort_order' => (int) ($data['sort_order'] ?? 0), 'status' => 'draft', 'version' => 1, 'created_by' => $actor->id]);
            $this->event($s, 'created', "Station {$s->code} \"{$s->name}\" created as a draft.", ['after' => $this->fields($s)], $actor);

            return $s;
        });
    }

    public function update(Station $station, array $data, int $version, StaffUser $actor): Station
    {
        return $this->tx(function () use ($station, $data, $version, $actor) {
            $s = $this->locked($station, $version);
            $before = $this->fields($s);
            if ($s->published_at !== null && isset($data['code']) && $data['code'] !== $s->code) {
                throw ValidationException::withMessages(['code' => 'The code of a published station cannot change: it identifies the station in history.']);
            }
            $s->fill(array_intersect_key($data, array_flip(['code', 'name', 'description', 'kind', 'sort_order'])));
            $after = $this->fields($s);
            $changed = array_keys(array_diff_assoc(array_map('strval', $after), array_map('strval', $before)));
            if ($changed === []) {
                return $s;
            }
            $s->forceFill(['updated_by' => $actor->id, 'version' => $s->version + 1])->save();
            $this->event($s, 'updated', 'Changed: ' . implode(', ', $changed) . '.',
                ['before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($after, array_flip($changed))], $actor);

            return $s;
        });
    }

    /** Deactivating ends every assignment in force and discards drafts; reactivating restores none of them. */
    public function setStatus(Station $station, string $status, int $version, string $reason, StaffUser $actor): Station
    {
        return $this->tx(function () use ($station, $status, $version, $reason, $actor) {
            $s = $this->locked($station, $version);
            if ($status === $s->status || ! in_array($status, ['active', 'inactive'], true)) {
                throw ValidationException::withMessages(['status' => 'The station is already ' . (Station::STATUSES[$s->status] ?? $s->status) . '.']);
            }
            $now = $this->now();
            $ended = $discarded = 0;
            if ($status === 'inactive') {
                $ended = StationPrinter::query()->where('station_id', $s->id)->where('state', 'applied')
                    ->update(['state' => 'ended', 'valid_to' => $now, 'ended_by' => $actor->id, 'end_pending' => false, 'updated_at' => $now]);
                $discarded = StationPrinter::query()->where('station_id', $s->id)->where('state', 'draft')->update(['state' => 'discarded', 'updated_at' => $now]);
            }
            $from = $s->status;
            $s->forceFill(['status' => $status, 'updated_by' => $actor->id, 'version' => $s->version + 1]
                + ($status === 'active' && $s->published_at === null ? ['published_at' => $now, 'published_by' => $actor->id] : []))->save();
            $this->event($s, $status === 'active' ? 'activated' : 'deactivated', (Station::STATUSES[$from] ?? $from) . ' → ' . Station::STATUSES[$status] . '. ' . $reason
                . ($ended ? " {$ended} assignment(s) ended." : '') . ($discarded ? " {$discarded} draft(s) discarded." : ''),
                ['from' => $from, 'to' => $status, 'reason' => $reason, 'ended' => $ended, 'discarded' => $discarded], $actor);

            return $s;
        });
    }

    public function addPrinter(Station $station, int $printerId, string $role, ?string $note, int $version, StaffUser $actor): StationPrinter
    {
        return $this->tx(function () use ($station, $printerId, $role, $note, $version, $actor) {
            $s = $this->locked($station, $version);
            if ($s->status === 'inactive') {
                throw ValidationException::withMessages(['printer' => 'Reactivate the station before assigning printers.']);
            }
            $current = (new ConfigTimeline())->currentPrinters()[$printerId] ?? null;
            if ($current === null) {
                throw ValidationException::withMessages(['printer' => "Printer #{$printerId} is not in the configuration snapshots."]);
            }
            $dup = StationPrinter::query()->where('station_id', $s->id)->where('quinos_printer_id', $printerId)->where('role', $role)
                ->where(fn ($q) => $q->where('state', 'draft')->orWhere(fn ($q) => $q->where('state', 'applied')->where('end_pending', false)))->exists();
            if ($dup) {
                throw ValidationException::withMessages(['printer' => 'This printer already has this role at this station (applied or in the draft).']);
            }
            $row = StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printerId, 'quinos_printer_name' => $current->name,
                'role' => $role, 'state' => 'draft', 'note' => $note, 'created_by' => $actor->id]);
            $s->forceFill(['version' => $s->version + 1, 'updated_by' => $actor->id])->save();
            $this->event($s, 'printer_drafted', sprintf('Draft: printer #%d "%s" as %s.', $printerId, $current->name, StationPrinter::ROLES[$role][0]),
                ['assignment' => $row->id, 'printer_id' => $printerId, 'printer_name' => $current->name, 'role' => $role, 'note' => $note], $actor);

            return $row;
        });
    }

    /** An applied assignment is marked for removal (ends when applied); a draft is discarded at once. */
    public function removePrinter(Station $station, StationPrinter $row, int $version, StaffUser $actor): void
    {
        $this->tx(function () use ($station, $row, $version, $actor) {
            $s = $this->locked($station, $version);
            $row = StationPrinter::query()->where('station_id', $s->id)->lockForUpdate()->findOrFail($row->id);
            $label = sprintf('printer #%d "%s" (%s)', $row->quinos_printer_id, $row->quinos_printer_name, StationPrinter::ROLES[$row->role][0] ?? $row->role);
            if ($row->state === 'draft') {
                $row->forceFill(['state' => 'discarded'])->save();
                $this->event($s, 'draft_discarded', "Draft discarded: {$label}.", ['assignment' => $row->id], $actor);
            } elseif ($row->state === 'applied' && ! $row->end_pending) {
                $row->forceFill(['end_pending' => true])->save();
                $this->event($s, 'removal_drafted', "Draft: end {$label} when applied.", ['assignment' => $row->id], $actor);
            } else {
                throw ValidationException::withMessages(['assignment' => 'This assignment cannot be removed (already ended, discarded or marked).']);
            }
            $s->forceFill(['version' => $s->version + 1, 'updated_by' => $actor->id])->save();
        });
    }

    public function discardDrafts(Station $station, int $version, StaffUser $actor): int
    {
        return $this->tx(function () use ($station, $version, $actor) {
            $s = $this->locked($station, $version);
            $now = $this->now();
            $drafts = StationPrinter::query()->where('station_id', $s->id)->where('state', 'draft')->update(['state' => 'discarded', 'updated_at' => $now]);
            $marks = StationPrinter::query()->where('station_id', $s->id)->where('state', 'applied')->where('end_pending', true)
                ->update(['end_pending' => false, 'updated_at' => $now]);
            if ($drafts + $marks === 0) {
                return 0;
            }
            $s->forceFill(['version' => $s->version + 1, 'updated_by' => $actor->id])->save();
            $this->event($s, 'drafts_discarded', "Draft discarded: {$drafts} new assignment(s), {$marks} removal(s).", ['drafts' => $drafts, 'removals' => $marks], $actor);

            return $drafts + $marks;
        });
    }

    /**
     * What applying the drafts would change: the assignments, and the configuration findings that
     * depend on the station mapping (this station's drafts applied, other stations as they are).
     */
    public function preview(Station $station, ?string $now = null): array
    {
        $now ??= $this->now();
        $rows = StationPrinter::query()->where('station_id', $station->id)->where(fn ($q) => $q->where('state', 'draft')
            ->orWhere(fn ($q) => $q->where('state', 'applied')->where('end_pending', true)))->orderBy('id')->get();
        $adds = $rows->where('state', 'draft')->values();
        $ends = $rows->where('state', 'applied')->values();

        $mappingCodes = ['ROUTING_UNMAPPED_PRINTER', 'CFG_NO_KDS_PRINTER', 'CFG_KDS_WRONG_STATION'];
        $pick = fn (array $eval) => array_filter($eval['detections'], static fn ($d) => in_array($d['code'], $mappingCodes, true));
        $before = $pick($this->checker->evaluate($now, 'applied'));
        $after = $pick($this->checker->evaluate($now, 'proposed', (int) $station->id));
        $label = static fn (array $d) => ['code' => $d['code'], 'title' => $d['title'], 'items' => (int) ($d['details']['item_count'] ?? 0)];

        $warnings = [];
        $proposed = (new StationMap())->mapping($now, 'proposed', (int) $station->id);
        foreach ($proposed as $pid => $entries) {
            $prep = array_values(array_unique(array_map(static fn ($e) => $e['station']->code, array_filter($entries, static fn ($e) => $e['role'] === 'prepare'))));
            if (count($prep) > 1) {
                $warnings[] = "Printer #{$pid} would prepare at " . count($prep) . ' stations (' . implode(', ', $prep) . '): its Kitchen Display records would belong to all of them.';
            }
        }
        $printers = (new ConfigTimeline())->currentPrinters();
        foreach ($adds as $a) {
            $p = $printers[(int) $a->quinos_printer_id] ?? null;
            if (in_array($a->role, ['prepare', 'information'], true) && $p !== null && ! $p->kitchen_display) {
                $warnings[] = "Printer #{$a->quinos_printer_id} \"{$p->name}\" is not a Kitchen Display printer in Quinos: it never produces kitchen records, so \""
                    . (\App\Models\Kitchen\StationPrinter::ROLES[$a->role][0] ?? $a->role) . "\" has no effect until Quinos changes. Paper expectation may be meant.";
            }
            if ($p !== null && $p->name !== $a->quinos_printer_name) {
                $warnings[] = "Printer #{$a->quinos_printer_id} was renamed in Quinos since it was drafted (now \"{$p->name}\").";
            }
        }

        return [
            'adds' => $adds, 'ends' => $ends, 'publishes' => $station->status === 'draft', 'warnings' => $warnings,
            'resolved' => array_values(array_map($label, array_diff_key($before, $after))),
            'raised' => array_values(array_map($label, array_diff_key($after, $before))),
            'hash' => sha1(json_encode([$station->version, $rows->map(fn ($r) => [$r->id, $r->state, $r->end_pending])->all()])),
        ];
    }

    /** Apply the drafts: in force from now. $hash must equal the preview the person saw. */
    public function apply(Station $station, int $version, string $hash, StaffUser $actor): array
    {
        return $this->tx(function () use ($station, $version, $hash, $actor) {
            $s = $this->locked($station, $version);
            if ($s->status === 'inactive') {
                throw ValidationException::withMessages(['apply' => 'Reactivate the station before applying its draft.']);
            }
            $p = $this->preview($s);
            if (! hash_equals($p['hash'], $hash)) {
                throw ValidationException::withMessages(['apply' => 'The draft changed since the preview was shown. Review the preview again.']);
            }
            if ($p['adds']->isEmpty() && $p['ends']->isEmpty() && ! $p['publishes']) {
                throw ValidationException::withMessages(['apply' => 'There is nothing to apply.']);
            }
            $now = $this->now();
            foreach ($p['adds'] as $a) {
                $a->forceFill(['state' => 'applied', 'valid_from' => $now, 'applied_by' => $actor->id])->save();
            }
            foreach ($p['ends'] as $e) {
                $e->forceFill(['state' => 'ended', 'valid_to' => $now, 'end_pending' => false, 'ended_by' => $actor->id])->save();
            }
            $publish = $p['publishes'] ? ['status' => 'active', 'published_at' => $now, 'published_by' => $actor->id] : [];
            $s->forceFill($publish + ['version' => $s->version + 1, 'updated_by' => $actor->id])->save();
            $summary = sprintf('Applied: %d assignment(s) in force, %d ended%s.', $p['adds']->count(), $p['ends']->count(), $publish ? '; station published' : '');
            $this->event($s, 'applied', $summary, ['in_force' => $p['adds']->pluck('id')->all(), 'ended' => $p['ends']->pluck('id')->all(),
                'published' => (bool) $publish, 'expected_resolved' => $p['resolved'], 'expected_raised' => $p['raised'], 'warnings' => $p['warnings'], 'valid_from' => $now], $actor);

            return ['summary' => $summary, 'preview' => $p];
        });
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function locked(Station $station, int $version): Station
    {
        $s = Station::query()->lockForUpdate()->findOrFail($station->id);
        if ((int) $s->version !== $version) {
            throw ValidationException::withMessages(['version' => 'Someone else changed this station meanwhile. Reload the page and try again.']);
        }

        return $s;
    }

    private function fields(Station $s): array
    {
        return ['code' => $s->code, 'name' => $s->name, 'description' => $s->description, 'kind' => $s->kind, 'sort_order' => (int) $s->sort_order];
    }

    private function event(Station $s, string $event, string $summary, array $details, StaffUser $actor): void
    {
        StationEvent::query()->create(['station_id' => $s->id, 'event' => $event, 'summary' => mb_substr($summary, 0, 500),
            'details' => $details, 'actor_id' => $actor->id, 'created_at' => $this->now()]);
        StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_station.' . $event,
            'description' => mb_substr("Station {$s->code}: {$summary}", 0, 500)]);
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
