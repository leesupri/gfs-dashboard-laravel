<?php

namespace App\Repositories\Kitchen;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Services\Kitchen\Support\BulkInsert;
use App\Services\Kitchen\Support\SourceValue;

/**
 * Snapshots of tbl_kitchen_orders / tbl_kitchen_order_lines. A record removed in Quinos is
 * marked presence = removed and kept, with removal_expected when it fits the Quinos cleanup
 * rule (bumped and older than 7 days).
 */
class KitchenRecordRepository
{
    /** Phase 6C.2C (P4): unchanged records whose seen times are written in one statement per class, by flushSeen(). */
    private ?array $seen = null;

    /**
     * Start collecting the seen times of unchanged records instead of saving each one (a re-check of 500 orders and
     * their lines was two queries per record). flushSeen() writes them; nothing else is deferred.
     */
    public function deferSeen(): void
    {
        $this->seen = [];
    }

    /**
     * Phase 6C.2D: while deferring, new records are queued per class and inserted in chunks by flushInserts() (also
     * called by flushSeen()); a queued model has no id until then.
     *
     * @var array<class-string, list<SourceOrder|SourceLine>>
     */
    private array $pending = [];

    private const SOURCE_KEYS = [SourceOrder::class => 'quinos_kitchen_order_id', SourceLine::class => 'quinos_kitchen_order_line_id'];

    public function flushInserts(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $class => $models) {
            BulkInsert::insert($models, self::SOURCE_KEYS[$class]);
        }
    }

    public function flushSeen(string $now): void
    {
        $this->flushInserts();
        $seen = $this->seen ?? [];
        $this->seen = null;
        foreach ($seen as $class => $ids) {
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $class::query()->whereIn('id', $chunk)->update(['last_seen_at' => $now, 'last_rechecked_at' => $now]);
            }
        }
    }

    /** @return array{model: SourceOrder, new: bool, changes: array<string, array{0: mixed, 1: mixed}>} */
    /**
     * @param  SourceOrder|null  $existing  with $preloaded: the stored record (null: none), read by the caller in bulk
     */
    public function upsertOrder(array $r, string $now, bool $late, bool $preloaded = false, ?SourceOrder $existing = null): array
    {
        $attrs = [
            'quinos_sales_id_at_send' => (int) ($r['salesId'] ?? 0),
            'quinos_invoice_id' => SourceValue::id($r['invoice_id'] ?? null),
            'order_no' => SourceValue::id($r['orderNo'] ?? null),
            'table_name_at_send' => SourceValue::str($r['tableName'] ?? null),
            'type' => SourceValue::str($r['type'] ?? null),
            'customer_name' => SourceValue::str($r['customerName'] ?? null),
            'pax' => SourceValue::int($r['pax'] ?? null),
            'quinos_employee_id' => SourceValue::id($r['employee_id'] ?? null),
            'station_raw' => SourceValue::str($r['station'] ?? null),
            'source_created_at' => SourceValue::dt($r['created'] ?? null),
            'source_bumped' => SourceValue::bool($r['bumped'] ?? 0),
            'source_bumped_at' => SourceValue::dt($r['bumpedTime'] ?? null),
        ];

        $model = $preloaded ? $existing : SourceOrder::query()->where('quinos_kitchen_order_id', (int) $r['id'])->first();

        return $this->upsert($model, $attrs,
            ['quinos_kitchen_order_id' => (int) $r['id']], ['source_bumped', 'source_bumped_at', 'quinos_invoice_id'], $now, $late, SourceOrder::class);
    }

    /**
     * @param array<string, mixed>|\Closure(): array<string, mixed> $routing decomposition, used on creation only
     *        (a closure is called only when the record is new)
     * @param SourceLine|null $existing with $preloaded: the stored record (null: none), read by the caller in bulk
     * @return array{model: SourceLine, new: bool, changes: array<string, array{0: mixed, 1: mixed}>}
     */
    public function upsertLine(array $r, string $now, bool $late, array|\Closure $routing, ?int $sourceOrderId, bool $preloaded = false, ?SourceLine $existing = null): array
    {
        $attrs = [
            'quinos_kitchen_order_id' => SourceValue::id($r['kitchen_order_id'] ?? null),
            'quinos_parent_line_id' => SourceValue::id($r['parent_id'] ?? null),
            'description' => SourceValue::str($r['description'] ?? null),
            'modifiers_raw' => SourceValue::str($r['modifiers'] ?? null),
            'quantity_sent' => SourceValue::float($r['quantity'] ?? null),
            'station_raw' => SourceValue::str($r['station'] ?? null),
            'printer_name_raw' => SourceValue::str($r['printerName'] ?? null),
            'sent_by' => SourceValue::str($r['sentBy'] ?? null),
            'combo_title' => ($r['comboTitle'] ?? null) === null ? null : SourceValue::bool($r['comboTitle']),
            'idx' => SourceValue::int($r['idx'] ?? null),
            'source_created_at' => SourceValue::dt($r['created'] ?? null),
            'source_display_at' => SourceValue::dt($r['display'] ?? null),
            'source_completed_at' => SourceValue::dt($r['completed'] ?? null),
            'quinos_completed_by_employee_id' => SourceValue::id($r['employee_id'] ?? null),
        ];
        $model = $preloaded ? $existing : SourceLine::query()->where('quinos_kitchen_order_line_id', (int) $r['id'])->first();
        $create = ['quinos_kitchen_order_line_id' => (int) $r['id'], 'source_order_id' => $sourceOrderId]
            + ($model === null ? ($routing instanceof \Closure ? $routing() : $routing) : []);

        $result = $this->upsert($model, $attrs, $create, ['source_completed_at', 'quinos_completed_by_employee_id', 'quantity_sent',
            'description', 'modifiers_raw'], $now, $late, SourceLine::class);
        if (! $result['new'] && $result['model']->source_order_id === null && $sourceOrderId !== null) {
            $result['model']->forceFill(['source_order_id' => $sourceOrderId])->save();
        }

        return $result;
    }

    public function markOrderRemoved(SourceOrder $order, string $now, int $cleanupDays = 7): bool
    {
        if ($order->presence === 'removed') {
            return false;
        }
        $expected = $order->source_bumped && $order->source_created_at !== null
            && $order->source_created_at->lt(\Illuminate\Support\Carbon::parse($now)->subDays($cleanupDays));
        $order->forceFill(['presence' => 'removed', 'removed_detected_at' => $now, 'removal_expected' => $expected])->save();

        return true;
    }

    public function markLineRemoved(SourceLine $line, string $now, ?bool $expected): bool
    {
        if ($line->presence === 'removed') {
            return false;
        }
        $line->forceFill(['presence' => 'removed', 'removed_detected_at' => $now, 'removal_expected' => $expected])->save();

        return true;
    }

    /**
     * @template T of SourceOrder|SourceLine
     * @param T|null $model
     * @param class-string<T> $class
     */
    private function upsert(?object $model, array $attrs, array $create, array $tracked, string $now, bool $late, string $class): array
    {
        $hash = SourceValue::hash($attrs);
        if ($model === null) {
            $values = $attrs + $create + [
                'presence' => 'present', 'observed_late' => $late,
                'first_seen_at' => $now, 'last_seen_at' => $now, 'last_rechecked_at' => $now, 'row_hash' => $hash,
            ];
            if ($this->seen !== null) {
                $model = BulkInsert::prepare($class, $values);   // inserted by flushInserts() (Phase 6C.2D)
                $this->pending[$class][] = $model;
            } else {
                $model = $class::query()->create($values);
            }

            return ['model' => $model, 'new' => true, 'changes' => []];
        }

        $changes = [];
        $unchanged = $model->row_hash === $hash && $model->presence === 'present' && ! $model->isDirty();
        if (! $unchanged) {
            foreach ($tracked as $field) {
                $old = $model->getAttribute($field);
                $old = $old instanceof \DateTimeInterface ? $old->format('Y-m-d H:i:s') : $old;
                if ((string) $old !== (string) $attrs[$field]) {
                    $changes[$field] = [$old, $attrs[$field]];
                }
            }
            if ($model->presence !== 'present') {
                $changes['presence'] = [$model->presence, 'present'];
            }
            $model->fill($attrs + ['row_hash' => $hash, 'presence' => 'present', 'removed_detected_at' => null, 'removal_expected' => null]);
        }
        $model->last_seen_at = $now;
        $model->last_rechecked_at = $now;
        if ($this->seen !== null && $unchanged) {
            // Unchanged: only the seen times move. Written in bulk by flushSeen(); the model already holds them.
            $this->seen[$class][(int) $model->getKey()] = true;
            $model->syncOriginalAttributes(['last_seen_at', 'last_rechecked_at']);
        } else {
            $model->save();
        }

        return ['model' => $model, 'new' => false, 'changes' => $changes];
    }
}
