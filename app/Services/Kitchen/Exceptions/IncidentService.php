<?php

namespace App\Services\Kitchen\Exceptions;

use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\IncidentSuggestion;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Staff-reported incidents (exception-management.md, 8). The report is stored as the person's
 * statement. The system then SUGGESTS related records from the local snapshots; nothing is
 * attached until a person accepts a suggestion, and an accepted link is recorded as that
 * person's decision, separate from independently verified evidence.
 */
final class IncidentService
{
    // A subject or suggestion of type "bill" always carries the Quinos sales id (as the integrity checks do).
    public const PERM_REPORT = 'kitchen.incidents.create';
    private const MAX_SUGGESTIONS = 25;

    public function __construct(private readonly ExceptionRecorder $recorder)
    {
    }

    /** @param array{category: string, incident_from: string, incident_to: string, bill_ref?: ?string, table_ref?: ?string, item_ref?: ?string, station?: ?string, description: string} $data */
    public function report(array $data, StaffUser $actor): ExceptionCase
    {
        abort_unless($actor->hasAccess(self::PERM_REPORT), 403);
        $refs = array_map(fn ($v) => trim((string) $v) === '' ? null : trim((string) $v),
            ['bill' => $data['bill_ref'] ?? null, 'table' => $data['table_ref'] ?? null, 'item' => $data['item_ref'] ?? null, 'station' => $data['station'] ?? null]);
        if (array_filter($refs) === []) {
            throw ValidationException::withMessages(['bill_ref' => 'Give at least one of: bill or table, item, station.']);
        }

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($data, $refs, $actor) {
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $category = $data['category'];
            $label = ExceptionCatalogue::INCIDENT_CATEGORIES[$category];
            $where = implode(' · ', array_filter([$refs['table'] ? 'table ' . $refs['table'] : null, $refs['bill'] ? 'bill ' . $refs['bill'] : null,
                $refs['item'], $refs['station']]));
            $ex = ExceptionCase::query()->create([
                'origin' => 'manual', 'check_type' => 'incident', 'code' => 'INCIDENT_' . strtoupper($category), 'severity' => 'warning',
                'fingerprint' => 'INCIDENT|' . Str::uuid(), 'title' => mb_strimwidth($label . ($where ? ' — ' . $where : ''), 0, 250, '…'),
                'status' => 'open', 'observation_count' => 1, 'first_observed_at' => $now, 'last_observed_at' => $now,
                'station' => $refs['station'], 'subject_at' => $data['incident_from'],
                'incident_category' => $category, 'incident_from' => $data['incident_from'], 'incident_to' => $data['incident_to'],
                'incident_bill_ref' => $refs['bill'], 'incident_table_ref' => $refs['table'], 'incident_item_ref' => $refs['item'],
                'reported_by' => $actor->id, 'reported_at' => $now, 'details' => [],
            ]);
            $ex->forceFill(['reference' => ExceptionRecorder::reference($ex)])->save();
            ExceptionFinding::query()->create(ExceptionFinding::withSteps(['exception_id' => $ex->id, 'finding_code' => 'STAFF_STATEMENT',
                'summary' => mb_substr(trim($data['description']), 0, 500), 'evidence_class' => 'confirmed', 'source_kind' => 'staff_statement',
                'source_table' => 'kitchen_exceptions', 'source_id' => $ex->id, 'source_at' => $data['incident_from'], 'observed_at' => $now,
                'statement_by' => $actor->id, 'created_at' => $now], ExceptionCatalogue::steps('INCIDENT')));
            $this->recorder->event($ex, 'created', null, 'open', 'Reported by ' . $actor->name . '.', $now, $actor->id);
            StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_incident.report',
                'description' => mb_substr($ex->reference . ': ' . $ex->title, 0, 500)]);
            $this->suggest($ex, $now);

            return $ex;
        });
    }

    /** Suggest related records from local snapshots only. Suggestions are never attached by themselves. */
    public function suggest(ExceptionCase $ex, string $now): int
    {
        $from = Carbon::parse($ex->incident_from)->subHour()->format('Y-m-d H:i:s');
        $to = Carbon::parse($ex->incident_to)->addMinutes(15)->format('Y-m-d H:i:s');
        $rows = [];
        $bills = collect();

        if ($ex->incident_bill_ref !== null && ctype_digit($ex->incident_bill_ref)) {
            $bill = BillSnapshot::query()->where('quinos_sales_id', (int) $ex->incident_bill_ref)->first();
            if ($bill !== null) {
                $bills->push($bill);
                $rows[] = $this->billRow($bill, 'The bill number given in the report.', 'confirmed');
            }
        }
        if ($ex->incident_table_ref !== null) {
            $table = mb_strtolower($ex->incident_table_ref);
            $openedFrom = Carbon::parse($ex->incident_from)->subHours(8)->format('Y-m-d H:i:s');
            $byTable = BillSnapshot::query()->whereBetween('source_opened_at', [$openedFrom, $to])
                ->where(fn ($q) => $q->whereRaw('LOWER(table_name) = ?', [$table])->orWhereRaw('LOWER(table_name_first_seen) = ?', [$table]))
                ->orderByDesc('source_opened_at')->limit(10)->get();
            $moved = BillHistory::query()->where('field', 'table_name')->whereBetween('observed_at', [$openedFrom, $to])
                ->where(fn ($q) => $q->whereRaw('LOWER(new_value) = ?', [$table])->orWhereRaw('LOWER(old_value) = ?', [$table]))
                ->limit(10)->pluck('bill_snapshot_id');
            $byTable = $byTable->merge(BillSnapshot::query()->whereIn('id', $moved)->get())->unique('id');
            foreach ($byTable as $bill) {
                if ($bills->contains('id', $bill->id)) {
                    continue;
                }
                $bills->push($bill);
                $rows[] = $this->billRow($bill, 'On the reported table around the incident time. Several bills can use one table in a shift.', 'uncertain');
            }
        }

        $lines = collect();
        if ($ex->incident_item_ref !== null) {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $ex->incident_item_ref) . '%';
            $q = SalesLineSnapshot::query()->where('description', 'like', $like)->where('type', 1);
            $bills->isNotEmpty()
                ? $q->where(fn ($w) => $w->whereIn('quinos_sales_id', $bills->pluck('quinos_sales_id'))->orWhereIn('quinos_sales_id_first_seen', $bills->pluck('quinos_sales_id')))
                : $q->whereBetween('source_created_at', [$from, $to]);
            $lines = $q->orderByDesc('source_created_at')->limit(10)->get();
            foreach ($lines as $s) {
                $rows[] = ['subject_type' => 'sales_line', 'subject_id' => $s->id, 'evidence_class' => 'uncertain',
                    'label' => sprintf('Sales line %d: %s × %s on bill %d (%s)', $s->quinos_sales_line_id, self::qty($s->quantity), $s->description,
                        $s->quinos_sales_id, $s->source_created_at?->format('d M H:i') ?? 'time unknown'),
                    'reason' => $bills->isNotEmpty() ? 'The reported item on a suggested bill.' : 'The reported item in the incident time window.'];
            }
        }

        $billIds = $bills->pluck('quinos_sales_id')->merge($lines->pluck('quinos_sales_id'))->unique()->filter()->values();
        if ($billIds->isNotEmpty()) {
            $related = ExceptionCase::query()->where('id', '!=', $ex->id)->whereNull('merged_into_id')
                ->where(fn ($q) => $q->whereIn('quinos_sales_id', $billIds)->orWhereIn('id', ExceptionSubject::query()->select('exception_id')
                    ->where('subject_type', 'bill')->whereIn('subject_id', $billIds)))->orderByDesc('id')->limit(10)->get();
            foreach ($related as $r) {
                $rows[] = ['subject_type' => 'exception', 'subject_id' => $r->id, 'evidence_class' => 'inferred',
                    'label' => $r->reference . ': ' . $r->title . ' (' . ExceptionCatalogue::STATUSES[$r->status] . ')',
                    'reason' => 'An exception already recorded on a suggested bill.'];
            }
        }

        // Monitoring gaps overlapping the incident window: absence of records there proves nothing.
        $periods = CoveragePeriod::query()->where('stream', KitchenSync::LINES)->whereNotNull('covered_to')
            ->where('covered_to', '<=', $to)->orderByDesc('covered_to')->limit(20)->get();
        foreach ($periods as $p) {
            $next = CoveragePeriod::query()->where('stream', KitchenSync::LINES)->where('covered_from', '>', $p->covered_to)->min('covered_from');
            if ($next !== null && $next < $from) {
                continue;
            }
            $rows[] = ['subject_type' => 'coverage', 'subject_id' => $p->id, 'evidence_class' => 'outside_coverage',
                'label' => 'Monitoring gap from ' . $p->covered_to->format('d M H:i') . ' to ' . ($next ? Carbon::parse($next)->format(Carbon::parse($next)->isSameDay($p->covered_to) ? 'H:i' : 'd M H:i') : 'now'),
                'reason' => 'The collector was not monitoring part of the incident window: missing records there cannot be assessed.'];
        }

        $added = 0;
        foreach (array_slice($rows, 0, self::MAX_SUGGESTIONS) as $r) {
            $exists = IncidentSuggestion::query()->where('exception_id', $ex->id)->where('subject_type', $r['subject_type'])->where('subject_id', $r['subject_id'])->exists();
            if (! $exists) {
                IncidentSuggestion::query()->create(['exception_id' => $ex->id, 'state' => 'suggested',
                    'label' => mb_substr($r['label'], 0, 255), 'reason' => mb_substr($r['reason'], 0, 255)] + $r);
                $added++;
            }
        }

        return $added;
    }

    /** Accept (attach) or reject one suggestion. Accepting records the person's decision, not verified evidence. */
    public function decide(int $exceptionId, int $suggestionId, bool $accept, StaffUser $actor): IncidentSuggestion
    {
        abort_unless($actor->hasAccess(ExceptionWorkflow::PERM_WORK), 403);

        return DB::connection((string) config('kitchen.app_connection'))->transaction(function () use ($exceptionId, $suggestionId, $accept, $actor) {
            $ex = ExceptionCase::query()->lockForUpdate()->findOrFail($exceptionId);
            $s = IncidentSuggestion::query()->where('exception_id', $ex->id)->lockForUpdate()->findOrFail($suggestionId);
            if ($s->state !== 'suggested') {
                throw ValidationException::withMessages(['suggestion' => 'This suggestion was already ' . $s->state . ' by someone else.']);
            }
            $now = Carbon::now()->format('Y-m-d H:i:s');
            $s->forceFill(['state' => $accept ? 'accepted' : 'rejected', 'decided_by' => $actor->id, 'decided_at' => $now])->save();
            if ($accept) {
                ExceptionSubject::query()->firstOrCreate(['exception_id' => $ex->id, 'subject_type' => $s->subject_type, 'subject_id' => $s->subject_id],
                    ['role' => 'related', 'linked_by' => 'staff', 'linked_by_staff_id' => $actor->id, 'created_at' => $now]);
                ExceptionFinding::query()->create(ExceptionFinding::withSteps(['exception_id' => $ex->id, 'finding_code' => 'STAFF_LINK',
                    'summary' => mb_substr($actor->name . ' linked: ' . $s->label, 0, 500), 'evidence_class' => 'confirmed',
                    'source_kind' => 'staff_statement', 'source_table' => 'kitchen_incident_suggestions', 'source_id' => $s->id,
                    'observed_at' => $now, 'statement_by' => $actor->id, 'created_at' => $now],
                    ['Open the linked record in Order Investigation and compare it with the staff statement.']));
                if ($s->subject_type === 'bill' && $ex->quinos_sales_id === null) {
                    $ex->forceFill(['quinos_sales_id' => (int) $s->subject_id, 'version' => (int) $ex->version + 1])->save();
                }
            }
            $this->recorder->event($ex, $accept ? 'subject_linked' : 'suggestion_rejected', null, mb_substr($s->label, 0, 120), $s->reason, $now, $actor->id);
            StaffAuditLog::query()->create(['actor_staff_user_id' => $actor->id, 'action' => 'kitchen_incident.' . ($accept ? 'link' : 'reject_suggestion'),
                'description' => mb_substr($ex->reference . ': ' . ($accept ? 'linked ' : 'rejected suggestion ') . $s->label, 0, 500)]);

            return $s;
        });
    }

    /** @return array<string, mixed> */
    private function billRow(BillSnapshot $bill, string $reason, string $class): array
    {
        return ['subject_type' => 'bill', 'subject_id' => (int) $bill->quinos_sales_id, 'evidence_class' => $class, 'reason' => $reason,
            'label' => sprintf('Bill %d, table %s, opened %s%s', $bill->quinos_sales_id, $bill->table_name ?? '—',
                $bill->source_opened_at?->format('d M H:i') ?? 'time unknown', $bill->closed ? ' (closed)' : '')];
    }

    private static function qty(mixed $q): string
    {
        $f = (float) $q;

        return abs($f - round($f)) < 1e-9 ? (string) (int) round($f) : (string) $f;
    }
}
