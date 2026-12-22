<?php

namespace App\Services\Kitchen\Recovery;

use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryCase;
use App\Models\Kitchen\SourceOrder;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\Quantity;

/**
 * The recovery document (phase5-implementation.md, 8). Built once, at authorisation, from the
 * revalidated evidence and stored on the attempt; the rendered ticket only ever shows this frozen copy,
 * so an authorised ticket can never change silently. A preview (before authorisation) is built the
 * same way and marked PREVIEW.
 *
 * Every copy says REPRINT / DUPLICATE and NOT A NEW ORDER, carries its own recovery reference and the
 * original send reference, and shows sent, active and recorded quantities separately. It never states
 * how many portions still have to be cooked.
 */
final class RecoveryDocument
{
    public const WIDTHS = [58 => 32, 80 => 42];   // paper width (mm) => characters per line in the layout

    /** @return array<string, mixed> */
    public static function build(array $assessment, RecoveryCase|null $case, ?RecoveryAttempt $attempt, array $meta, string $now): array
    {
        /** @var SourceOrder $order */
        $order = $assessment['order'];
        $station = $assessment['station'];
        $sends = SourceOrder::query()->where('quinos_sales_id_at_send', $order->quinos_sales_id_at_send)->orderBy('source_created_at')->orderBy('id')->pluck('id')->all();
        $seq = array_search($order->id, $sends, true);
        $items = [];
        $billNow = null;
        $tableNow = null;
        foreach ($assessment['items'] as $i) {
            if (! $i['selected']) {
                continue;
            }
            $moved = $i['moved'] ?? null;
            if (($moved['state'] ?? 'none') === 'reliable') {
                $billNow = $moved['bill'];
                $tableNow = $moved['table'];
            }
            $items[] = [
                'description' => $i['description'], 'modifiers' => $i['modifiers'],
                'quantity_sent' => $i['quantity_sent'], 'quantity_active' => $i['quantity_active'],
                'qty_started' => $i['qty_started'], 'qty_ready' => $i['qty_ready'], 'status' => $i['status'],
                'partially_cancelled' => Quantity::cmp($i['quantity_active'], $i['quantity_sent']) < 0,
                'followers' => array_map(static fn ($f) => ['role' => $f['role'], 'description' => $f['description'], 'modifiers' => $f['modifiers'],
                    'quantity_sent' => $f['quantity_sent'], 'quantity_active' => $f['quantity_active']], $i['followers']),
            ];
        }
        $sentBy = collect($assessment['items'])->map(fn ($i) => $i['line']?->sent_by)->filter()->first();

        return [
            'reference' => $attempt?->reference ?? 'PREVIEW',
            'case_reference' => $case?->reference,
            'copy_number' => $meta['copy_number'] ?? null,
            'method' => $meta['method'] ?? 'portal_ticket',
            'station' => ['code' => $station?->code, 'name' => $station?->name],
            'destination' => ['code' => $station?->code, 'name' => $station?->name, 'note' => 'Original station at send time. Never redirected automatically.'],
            'send' => [
                'quinos_kitchen_order_id' => (int) $order->quinos_kitchen_order_id, 'order_no' => $order->order_no,
                'send_seq' => $seq === false ? null : $seq + 1, 'send_count' => count($sends),
                'sent_at' => $order->source_created_at?->format('Y-m-d H:i:s'), 'sent_by' => $sentBy,
                'table_at_send' => $order->table_name_at_send ? trim($order->table_name_at_send) : null, 'table_now' => $tableNow,
                'bill_at_send' => $order->quinos_sales_id_at_send ? (int) $order->quinos_sales_id_at_send : null, 'bill_now' => $billNow,
                'invoice' => $order->quinos_invoice_id, 'pax' => $order->pax, 'type' => $order->type,
            ],
            'items' => $items,
            'reason_code' => $meta['reason_code'] ?? null,
            'reason' => $meta['reason_text'] ?? null,
            'requested_by' => $meta['requested_by'] ?? null, 'requested_at' => $meta['requested_at'] ?? null,
            'authorised_by' => $meta['authorised_by'] ?? null, 'authorised_at' => $meta['authorised_at'] ?? null,
            'is_repeat' => (bool) ($meta['is_repeat'] ?? false),
            'built_at' => $now,
            'evidence_hash' => $assessment['hash'],
        ];
    }

    /** Copies already handed off for this case, plus one. */
    public static function nextCopyNumber(RecoveryCase $case): int
    {
        return RecoveryAttempt::query()->where('case_id', $case->id)->whereNotNull('handed_off_at')->count() + 1;
    }

    /**
     * Item blocks per printed page. Every page repeats the duplicate warning and the reference.
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function pages(array $doc, int $perPage): array
    {
        $items = $doc['items'] ?? [];

        return $items === [] ? [[]] : array_chunk($items, max(1, $perPage));
    }

    public static function name(?int $staffId): ?string
    {
        return $staffId ? (StaffUser::query()->whereKey($staffId)->value('name') ?? ('staff #' . $staffId)) : null;
    }
}
