<?php

namespace Tests\Unit\Kitchen;

use App\Services\Kitchen\Activity\ActivityLogParser;
use App\Services\Kitchen\Collector\PollingPolicy;
use App\Services\Kitchen\Routing\StationStringDecomposer;
use App\Services\Kitchen\Support\SourceValue;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/** Pure parsing and decision rules of the kitchen collector (no database). */
class KitchenParsingTest extends TestCase
{
    // ── Activity log (formats from the local Quinos copy) ──────────────────────────

    public function test_transfer_formats(): void
    {
        $p = new ActivityLogParser();
        $this->assertSame(['event_type' => 'transfer', 'quantity' => 1.0, 'item_description' => 'Carnivore Pizza',
            'target_sales_id' => 185028, 'from_sales_id' => 185006, 'from_table' => null, 'to_table' => null, 'target_invoice_id' => null],
            $p->parse('Transfer 1  Carnivore Pizza to  SalesID 185028 from  SalesID 185006'));

        $newBill = $p->parse('Transfer 1.0 ~ Spaghetti to  #000000 from  #184902');
        $this->assertSame(['Spaghetti', null, 184902], [$newBill['item_description'], $newBill['target_sales_id'], $newBill['from_sales_id']]);

        $byTable = $p->parse('Transfer 2.0 Air Hangat to TBL Balkon B07 from TBL Balkon B05');
        $this->assertSame([2.0, 'Air Hangat', 'Balkon B05', 'Balkon B07', null], [$byTable['quantity'], $byTable['item_description'],
            $byTable['from_table'], $byTable['to_table'], $byTable['target_sales_id']]);
    }

    /** Phase 6D reliability (P1): the forms first seen on 24 Dec 2026, and the invoice forms the old pattern dropped. */
    public function test_item_transfer_join_table_and_invoice_forms(): void
    {
        $p = new ActivityLogParser();
        // "Transfer item" (activity type 0): the row's bill is the source; no quantity, so the whole line is taken to move
        $this->assertSame(['event_type' => 'transfer_item', 'quantity' => null, 'item_description' => 'Tasak Telu', 'target_sales_id' => 186176,
            'to_table' => null, 'target_invoice_id' => null], $p->parse('Transfer item Tasak Telu to  SalesID 186176'));
        $toTable = $p->parse('Transfer item Hot Tea Markisa to TBL Balkon A15');
        $this->assertSame([null, 'Balkon A15'], [$toTable['target_sales_id'], $toTable['to_table']], 'a table names no bill');
        $this->assertSame(40123, $p->parse('Transfer item ~ Spaghetti to Invoice 40123')['target_invoice_id']);
        $this->assertSame('Spaghetti', $p->parse('Transfer item ~ Spaghetti to Invoice 40123')['item_description']);
        // "Join table": ambiguous (which bills and lines), kept as evidence only
        $this->assertSame(['event_type' => 'join_table', 'from_table' => 'Balkon B05', 'to_table' => 'Balkon B04'], $p->parse('Join table Balkon B05 with Balkon B04'));
        // a split to a new bill (000000) keeps its source
        $split = $p->parse('Transfer 1.0 Tasak Telu to  SalesID 000000 from  SalesID 186166');
        $this->assertSame([1.0, null, 186166], [$split['quantity'], $split['target_sales_id'], $split['from_sales_id']]);
        // invoice numbers are never taken as bill ids
        $inv = $p->parse('Transfer 2 Iced Tea to INV 40125 from SalesID 186100');
        $this->assertSame([null, 186100, 40125], [$inv['target_sales_id'], $inv['from_sales_id'], $inv['target_invoice_id']]);
        $both = $p->parse('Transfer 1  Gelato to Invoice 40125 from Invoice 40120');
        $this->assertSame([null, null, 40125], [$both['target_sales_id'], $both['from_sales_id'], $both['target_invoice_id']]);
        // only the stored keys reach the activity table
        $this->assertSame([], array_diff(array_keys(array_diff_key($inv, ['target_invoice_id' => 1])), ActivityLogParser::STORED));
        $this->assertNull($p->parse('Transfer something unrelated'));
    }

    public function test_table_change_reprint_void_and_print_requests(): void
    {
        $p = new ActivityLogParser();
        $this->assertSame(['event_type' => 'change_table', 'from_table' => 'Balkon B07', 'to_table' => 'Balkon B05'],
            $p->parse('Change table from Balkon B07 to Balkon B05'));
        $this->assertSame(['event_type' => 'change_table', 'from_table' => null, 'to_table' => 'HALL A1'], $p->parse('Change table from  to HALL A1'));
        $this->assertSame(['event_type' => 'reprint_order', 'quantity' => 1.0, 'item_description' => 'Iced Tea Cikala'],
            $p->parse('Reprint order 1 Iced Tea Cikala'));
        $this->assertSame('void_before_done', $p->parse('Void before done 1 Mineral Water Medium')['event_type']);
        $this->assertSame('reprint_receipt', $p->parse('REPRINT RECEIPT #000123')['event_type']);
        $this->assertSame('print_checker', $p->parse('Print checker')['event_type']);
        $this->assertSame('print_guest_check', $p->parse('Print guest check 2')['event_type']);
        $this->assertSame('printer_maintenance', $p->parse('OPEN : printerMaintenance')['event_type']);
        $this->assertSame('backoffice_save', $p->parse('SAVE / UPDATE: Item-NG01')['event_type']);
        $this->assertNull($p->parse('LOGIN'));
        $this->assertNull($p->parse('Change PAX 2 to 3'));
        $this->assertNull($p->parse(null));
    }

    public function test_transfer_marks_in_ar_remark(): void
    {
        $this->assertSame(['kind' => 'transfer_full', 'from_table' => 'Balkon B05'], ActivityLogParser::arRemarkTransfer('TRNS FROM Balkon B05 by Reza'));
        $this->assertSame(['kind' => 'transfer_full', 'from_table' => 'Balkon B05'], ActivityLogParser::arRemarkTransfer('TRNS FROM Balkon B05by Reza'));
        $this->assertSame(['kind' => 'transfer_partial', 'from_table' => 'Balkon B05'],
            ActivityLogParser::arRemarkTransfer('Trans from TBL Balkon B05-DINE IN by Reza'));
        $this->assertSame(['kind' => 'transfer_partial', 'from_table' => 'HALL F01'], ActivityLogParser::arRemarkTransfer('Transfer from TBL HALL F01-DINE IN'));
        $this->assertNull(ActivityLogParser::arRemarkTransfer('Guest request'));
        $this->assertNull(ActivityLogParser::arRemarkTransfer(null));
    }

    // ── Station strings (docs/kitchen-operations/station-routing.md, 3) ─────────────

    private function printers(array $names, array $nonKds = []): array
    {
        $out = [];
        foreach ($names as $id => $name) {
            $out[] = ['id' => $id, 'name' => $name, 'kds' => ! in_array($id, $nonKds, true)];
        }

        return $out;
    }

    public function test_station_strings_are_tiled_byte_for_byte(): void
    {
        $d = new StationStringDecomposer();
        $p = $this->printers([1 => 'asian printer', 2 => 'KITCHEN PRINTER', 3 => 'BAR']);

        $this->assertSame(['status' => 'exact', 'printer_ids' => [1, 2], 'candidates' => [], 'segments' => []], $d->decompose('asian printerKITCHEN PRINTER', $p));
        $this->assertSame('exact', $d->decompose('BAR', $p)['status']);
        $this->assertSame('unknown', $d->decompose('bar', $p)['status']);                 // case-sensitive
        $this->assertSame('unknown', $d->decompose('KITCHEN PRINTER ', $p)['status']);    // trailing space kept
        $this->assertSame('unknown', $d->decompose('KITCHEN PRIN', $p)['status']);        // truncated / renamed
        $this->assertSame('empty', $d->decompose('', $p)['status']);
        $this->assertSame('empty', $d->decompose(null, $p)['status']);
    }

    public function test_printer_routing_ambiguity_is_never_guessed(): void
    {
        $d = new StationStringDecomposer();
        $p = $this->printers([1 => 'Bar', 2 => 'Grill', 3 => 'BarG', 4 => 'rill']);
        $r = $d->decompose('BarGrill', $p);
        $this->assertSame('ambiguous', $r['status']);
        $this->assertSame([], $r['printer_ids']);
        $this->assertEqualsCanonicalizing([[1, 2], [3, 4]], $r['candidates']);

        // Phase 2: an exact single name no longer wins over another tiling. Both readings stay candidates;
        // only the item routing in force at send time may settle it (StationResolver).
        $p = $this->printers([1 => 'Bar', 2 => 'Grill', 5 => 'BarGrill']);
        $r = $d->decompose('BarGrill', $p);
        $this->assertSame(['ambiguous', []], [$r['status'], $r['printer_ids']]);
        $this->assertEqualsCanonicalizing([[1, 2], [5]], $r['candidates']);

        // Only readable with a printer that is not a Kitchen Display printer at that time.
        $p = $this->printers([1 => 'KITCHEN', 3 => 'CASHIER'], [3]);
        $this->assertSame(['config_mismatch', [3]], array_values(array_slice($d->decompose('CASHIER', $p), 0, 2)));
    }

    // ── Values from Quinos ──────────────────────────────────────────────────────────

    public function test_source_values(): void
    {
        $this->assertSame('Crème', SourceValue::str("Cr\xE8me"));
        $this->assertSame('KITCHEN ', SourceValue::str('KITCHEN '));
        $this->assertNull(SourceValue::dt('0000-00-00 00:00:00'));
        $this->assertNull(SourceValue::dt('1970-01-01 07:00:00'));
        $this->assertSame('2026-12-07 10:15:00', SourceValue::dt('2026-12-07 10:15:00.0'));
        $this->assertNull(SourceValue::id(0));
        $this->assertTrue(SourceValue::bool('1'));
        $this->assertFalse(SourceValue::bool(null));
    }

    // ── Polling and backoff ─────────────────────────────────────────────────────────

    public function test_polling_interval_and_backoff(): void
    {
        $policy = new PollingPolicy([
            'intervals' => ['active' => 5, 'idle' => 15, 'off_hours' => 60], 'idle_after_seconds' => 120,
            'trading_hours' => ['start' => '07:00', 'end' => '23:00'],
            'backoff' => ['initial_seconds' => 5, 'max_seconds' => 300, 'circuit_after_failures' => 5, 'probe_seconds' => 60],
        ]);
        $noon = Carbon::parse('2026-12-20 12:00:00');
        $this->assertSame(5, $policy->interval($noon, $noon->copy()->subSeconds(30), false));
        $this->assertSame(15, $policy->interval($noon, $noon->copy()->subMinutes(5), false));
        $this->assertSame(15, $policy->interval($noon, null, false));
        $this->assertSame(60, $policy->interval(Carbon::parse('2026-12-20 23:30:00'), null, false));
        $this->assertSame(1, $policy->interval(Carbon::parse('2026-12-20 23:30:00'), null, true));

        $this->assertSame([5, 10, 20, 40], array_map(fn ($n) => $policy->backoff($n)['seconds'], [1, 2, 3, 4]));
        $this->assertSame(['seconds' => 60, 'circuit_open' => true], $policy->backoff(5));

        $overnight = new PollingPolicy(['trading_hours' => ['start' => '16:00', 'end' => '02:00']] + ['intervals' => [], 'idle_after_seconds' => 0]);
        $this->assertTrue($overnight->tradingHours(Carbon::parse('2026-12-20 01:00:00')));
        $this->assertFalse($overnight->tradingHours(Carbon::parse('2026-12-20 10:00:00')));
    }
}
