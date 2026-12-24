<?php

namespace App\Repositories\Kitchen;

use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillRelation;
use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\SalesLineHistory;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Services\Kitchen\Support\BulkInsert;
use App\Services\Kitchen\Support\KitchenSchema;
use App\Services\Kitchen\Support\SourceValue;

/**
 * Bills, sales lines, their append-only history, and the relations between bills.
 */
class SalesSnapshotRepository
{
    /** Phase 6C.2C (P4): unchanged bills whose last_seen_at is written in one statement by flushSeenBills(). */
    private ?array $seenBills = null;

    public function deferSeenBills(): void
    {
        $this->seenBills = [];
    }

    public function flushSeenBills(string $now): void
    {
        $this->flushNewBills();
        $ids = array_keys($this->seenBills ?? []);
        $this->seenBills = null;
        foreach (array_chunk($ids, 500) as $chunk) {
            BillSnapshot::query()->whereIn('id', $chunk)->update(['last_seen_at' => $now]);
        }
    }

    /**
     * Phase 6C.2D: while deferring (deferSeenBills ... flushSeenBills), new bills are prepared and inserted in
     * chunks by flushNewBills() instead of one INSERT each. A new bill's model has no id until then.
     *
     * @var list<BillSnapshot>
     */
    private array $newBills = [];

    public function flushNewBills(): void
    {
        $models = $this->newBills;
        $this->newBills = [];
        BulkInsert::insert($models, 'quinos_sales_id');
    }

    /**
     * Phase 6C.2D: sales lines. Between deferLines() and flushSeenLines(), a new line is queued (flushNewLines()
     * inserts the queue in chunks and gives the models their ids) and an unchanged line's last_seen_at is written
     * in one statement per 500. A changed line is saved at once with its history, as before.
     *
     * @var array<int, true>|null
     */
    private ?array $seenLines = null;

    /** @var list<SalesLineSnapshot> */
    private array $newLines = [];

    public function deferLines(): void
    {
        $this->seenLines = [];
        $this->newLines = [];
    }

    /** @return list<SalesLineSnapshot> the queued lines, now saved, in the order they were queued */
    public function flushNewLines(): array
    {
        $models = $this->newLines;
        $this->newLines = [];
        BulkInsert::insert($models, 'quinos_sales_line_id');

        return $models;
    }

    public function flushSeenLines(string $now): void
    {
        $this->flushNewLines();
        $ids = array_keys($this->seenLines ?? []);
        $this->seenLines = null;
        foreach (array_chunk($ids, 500) as $chunk) {
            SalesLineSnapshot::query()->whereIn('id', $chunk)->update(['last_seen_at' => $now]);
        }
    }

    public function queuedLines(): int
    {
        return count($this->newLines);
    }

    /**
     * Phase 6C.2D: the stored snapshots of these Quinos sales lines, in chunks of 1,000 (one query each).
     *
     * @param list<int> $quinosIds
     * @return array<int, SalesLineSnapshot> by Quinos sales line id
     */
    public function storedLines(array $quinosIds): array
    {
        $out = [];
        foreach (array_chunk($quinosIds, 1000) as $chunk) {
            foreach (SalesLineSnapshot::query()->whereIn('quinos_sales_line_id', $chunk)->get() as $line) {
                $out[(int) $line->quinos_sales_line_id] = $line;
            }
        }

        return $out;
    }

    /** Would upsertLine() change this stored line (history, presence)? An unchanged line only moves its seen time. */
    public function lineChanged(SalesLineSnapshot $model, array $row): bool
    {
        return $model->row_hash !== SourceValue::hash(self::mapLine($row)) || $model->presence !== 'present';
    }

    private const LINE_HISTORY_FIELDS = ['quinos_sales_id', 'quantity', 'void_quantity', 'void_reason', 'description', 'ar_remark', 'quinos_parent_id'];

    private const BILL_HISTORY_FIELDS = ['table_name', 'type', 'pax', 'closed', 'void_check', 'quinos_invoice_id', 'source_business_date'];

    /** @return array<string, mixed> */
    public static function mapLine(array $r): array
    {
        return [
            'quinos_sales_id' => SourceValue::id($r['sales_id'] ?? null),
            'quinos_item_id' => SourceValue::id($r['item_id'] ?? null),
            'quinos_parent_id' => SourceValue::id($r['parent_id'] ?? null),
            'type' => (int) ($r['type'] ?? 0),
            'description' => SourceValue::str($r['description'] ?? null),
            'quantity' => (float) ($r['quantity'] ?? 0),
            'void_quantity' => (float) ($r['voidQuantity'] ?? 0),
            'void_reason' => SourceValue::str($r['voidReason'] ?? null),
            'remark' => SourceValue::str($r['remark'] ?? null),
            'ar_remark' => SourceValue::str($r['arRemark'] ?? null),
            'department' => SourceValue::str($r['department'] ?? null),
            'terminal' => SourceValue::str($r['createdAt'] ?? null, 120),
            'quinos_employee_id' => SourceValue::id($r['employee_id'] ?? null),
            'source_created_at' => SourceValue::dt($r['created'] ?? null),
            'source_void_at' => SourceValue::dt($r['voidTime'] ?? null),
        ];
    }

    /**
     * @param array{routing_snapshot_id: ?int, routing_basis: string, kds_printer_ids: list<int>} $routing used only on creation
     * @param SalesLineSnapshot|null $existing with $preloaded: the stored line (null: none), read by the caller in bulk
     * @return array{model: SalesLineSnapshot, new: bool, changes: array<string, array{0: mixed, 1: mixed}>}
     */
    public function upsertLine(array $row, string $now, bool $late, array $routing, bool $preloaded = false, ?SalesLineSnapshot $existing = null): array
    {
        $attrs = self::mapLine($row);
        $hash = SourceValue::hash($attrs);
        $model = $preloaded ? $existing : SalesLineSnapshot::query()->where('quinos_sales_line_id', (int) $row['id'])->first();

        if ($model === null) {
            $create = $attrs + $routing + [
                'quinos_sales_line_id' => (int) $row['id'],
                'quinos_sales_id_first_seen' => $attrs['quinos_sales_id'],
                'presence' => 'present', 'observed_late' => $late,
                'first_seen_at' => $now, 'last_seen_at' => $now, 'row_hash' => $hash,
            ];
            if ($this->seenLines !== null) {
                $model = BulkInsert::prepare(SalesLineSnapshot::class, $create);   // inserted by flushNewLines()
                $this->newLines[] = $model;
            } else {
                $model = SalesLineSnapshot::query()->create($create);
            }

            return ['model' => $model, 'new' => true, 'changes' => []];
        }

        $changes = [];
        if ($model->row_hash !== $hash || $model->presence !== 'present') {
            foreach (self::LINE_HISTORY_FIELDS as $field) {
                $old = $model->getAttribute($field);
                if (! self::same($old, $attrs[$field])) {
                    $changes[$field] = [$old, $attrs[$field]];
                }
            }
            if ($model->presence !== 'present') {
                $changes['presence'] = [$model->presence, 'present'];
            }
            foreach ($changes as $field => [$old, $new]) {
                $this->lineHistory($model->id, $field, $old, $new, $now);
            }
            $model->fill($attrs + ['row_hash' => $hash, 'presence' => 'present', 'removed_detected_at' => null]);
        }
        $model->last_seen_at = $now;
        if ($this->seenLines !== null && $changes === [] && ! $model->isDirty(array_keys($attrs + ['row_hash' => 1, 'presence' => 1, 'removed_detected_at' => 1]))) {
            $this->seenLines[(int) $model->id] = true;   // only last_seen_at moves: written in bulk by flushSeenLines()
            $model->syncOriginalAttributes(['last_seen_at']);
        } else {
            $model->save();
        }

        return ['model' => $model, 'new' => false, 'changes' => $changes];
    }

    public function markLineRemoved(SalesLineSnapshot $line, string $now): void
    {
        if ($line->presence === 'removed') {
            return;
        }
        $this->lineHistory($line->id, 'presence', 'present', 'removed', $now);
        $line->fill(['presence' => 'removed', 'removed_detected_at' => $now])->save();
    }

    /**
     * @param  BillSnapshot|null  $existing  with $preloaded: the stored snapshot (null: none), read by the caller in bulk
     * @return array{model: BillSnapshot, new: bool, changes: array<string, array{0: mixed, 1: mixed}>}
     */
    public function upsertBill(array $r, string $now, bool $preloaded = false, ?BillSnapshot $existing = null): array
    {
        $attrs = [
            'table_name' => SourceValue::str($r['tableName'] ?? null),
            'type' => SourceValue::str($r['type'] ?? null),
            'pax' => SourceValue::int($r['pax'] ?? null),
            'opening_terminal' => SourceValue::str($r['createdAt'] ?? null, 120),
            'source_opened_at' => SourceValue::dt($r['created'] ?? null),
            'closed' => SourceValue::bool($r['closed'] ?? 0),
            'void_check' => SourceValue::bool($r['voidCheck'] ?? 0),
            'void_reason' => SourceValue::str($r['voidReason'] ?? null),
            'version' => SourceValue::int($r['version'] ?? null),
            'quinos_invoice_id' => SourceValue::id($r['invoice_id'] ?? null),
        ];
        // Phase 6C.1A: the Quinos business date (DATE(tbl_sales.date)), only once its column exists (migration applied by hand).
        $business = KitchenSchema::hasBusinessDate() && array_key_exists('date', $r);
        if ($business) {
            $attrs['source_business_date'] = SourceValue::date($r['date'] ?? null);
        }
        $hash = SourceValue::hash($attrs);
        $model = $preloaded ? $existing : BillSnapshot::query()->where('quinos_sales_id', (int) $r['id'])->first();

        if ($model === null) {
            $create = $attrs + [
                'quinos_sales_id' => (int) $r['id'], 'table_name_first_seen' => $attrs['table_name'], 'presence' => 'present',
                'first_seen_at' => $now, 'last_seen_at' => $now, 'closed_seen_at' => $attrs['closed'] ? $now : null, 'row_hash' => $hash,
            ] + ($business && $attrs['source_business_date'] !== null ? ['business_date_seen_at' => $now] : []);
            if ($this->seenBills !== null) {
                $model = BulkInsert::prepare(BillSnapshot::class, $create);   // inserted by flushNewBills() (Phase 6C.2D)
                $this->newBills[] = $model;
            } else {
                $model = BillSnapshot::query()->create($create);
            }

            return ['model' => $model, 'new' => true, 'changes' => []];
        }

        $changes = [];
        $unchanged = $model->row_hash === $hash && ! $model->isDirty();
        if (! $unchanged) {
            foreach (self::BILL_HISTORY_FIELDS as $field) {
                if (! array_key_exists($field, $attrs)) {
                    continue;
                }
                $old = $model->getAttribute($field);
                if ($field === 'source_business_date') {
                    $old = $old === null ? null : substr((string) $old, 0, 10);
                    if ($old === null && $attrs[$field] !== null && $model->business_date_seen_at === null) {
                        // First evidence (a bill stored before the column existed, or a date Quinos filled in later):
                        // recorded with when it was learnt, not reported as a change. A date that was known, cleared
                        // and filled in again is a change like any other (history), so a past moment replays exactly.
                        $model->business_date_seen_at = $now;
                        continue;
                    }
                }
                if (! self::same($old, $attrs[$field])) {
                    $changes[$field] = [$old, $attrs[$field]];
                }
            }
            foreach ($changes as $field => [$old, $new]) {
                BillHistory::query()->create(['bill_snapshot_id' => $model->id, 'field' => $field,
                    'old_value' => self::text($old), 'new_value' => self::text($new), 'observed_at' => $now]);
            }
            if ($attrs['closed'] && ! $model->closed) {
                $model->closed_seen_at = $now;
            }
            $model->fill($attrs + ['row_hash' => $hash]);
        }
        $model->last_seen_at = $now;
        if ($this->seenBills !== null && $unchanged) {
            $this->seenBills[(int) $model->id] = true;   // only last_seen_at moves: written in bulk by flushSeenBills()
            $model->syncOriginalAttributes(['last_seen_at']);
        } else {
            $model->save();
        }

        return ['model' => $model, 'new' => false, 'changes' => $changes];
    }

    /** Record a relation between bills once (same ends, kind, line and evidence). */
    public function relate(array $attrs, string $now): BillRelation
    {
        $key = array_intersect_key($attrs, array_flip(['from_quinos_sales_id', 'to_quinos_sales_id', 'from_table', 'to_table',
            'relation', 'sales_line_snapshot_id', 'evidence', 'activity_event_id']));
        $q = BillRelation::query();
        foreach (['from_quinos_sales_id', 'to_quinos_sales_id', 'from_table', 'to_table', 'relation', 'sales_line_snapshot_id', 'evidence'] as $c) {
            $v = $key[$c] ?? null;
            $v === null ? $q->whereNull($c) : $q->where($c, $v);
        }

        return $q->first() ?? BillRelation::query()->create($key + ['observed_at' => $now]);
    }

    /**
     * Phase 6D reliability: the bill an invoice belongs to, when exactly one observed bill carries it (a transfer
     * "to Invoice n" names its target this way). Rare (a few rows a year), so no index is needed.
     */
    public function billIdForInvoice(int $invoiceId): ?int
    {
        $ids = BillSnapshot::query()->where('quinos_invoice_id', $invoiceId)->limit(2)->pluck('quinos_sales_id')->all();

        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /** Bills related to these bills (either direction), plus the bills themselves. */
    public function relatedBillIds(array $billIds): array
    {
        $billIds = array_values(array_unique(array_filter(array_map('intval', $billIds))));
        if ($billIds === []) {
            return [];
        }
        $rows = BillRelation::query()->whereIn('from_quinos_sales_id', $billIds)->orWhereIn('to_quinos_sales_id', $billIds)
            ->get(['from_quinos_sales_id', 'to_quinos_sales_id']);
        foreach ($rows as $r) {
            $billIds[] = (int) $r->from_quinos_sales_id;
            $billIds[] = (int) $r->to_quinos_sales_id;
        }

        return array_values(array_unique(array_filter($billIds)));
    }

    private function lineHistory(int $id, string $field, mixed $old, mixed $new, string $now): void
    {
        SalesLineHistory::query()->create(['sales_line_snapshot_id' => $id, 'field' => $field,
            'old_value' => self::text($old), 'new_value' => self::text($new), 'observed_at' => $now]);
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 1e-9;
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }

        return (string) $a === (string) $b && ($a === null) === ($b === null);
    }

    private static function text(mixed $v): ?string
    {
        return match (true) {
            $v === null => null,
            is_bool($v) => $v ? '1' : '0',
            is_float($v) => rtrim(rtrim(sprintf('%.6F', $v), '0'), '.'),
            default => mb_substr((string) $v, 0, 255),
        };
    }
}
