<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * The Kitchen Reports fixture (Phase 6C.3, KitchenReportsTest), shared with the Excel export tests (Phase 6C.4) so the
 * workbooks are checked against exactly the data the reports are reconciled on. Needs KitchenAnalyticsFixture.
 */
trait KitchenReportsFixture
{
    public const REPORTS_DAY = '2026-12-20';

    /** @var array<string, int> */
    protected array $send = [];

    /** @var array<string, int> source line ids */
    protected array $lineOf = [];

    /**
     * The Kitchen Analytics fixture (AnalyticsDashboardTest), plus:
     *  - C's Platter is prepared at HOT and BAR: one multi-station item (X1 = 1), two station work items;
     *  - I  5009 18:00 Teh at PASTRY in Observation Only, historical import (observed late);
     *  - a sales line of bill 5003 with no kitchen record, named by a system-detected finding (Q6) and one of bill 5001
     *    named by an inferred (uncertain) finding.
     */
    protected function kitchen(): void
    {
        $d = self::REPORTS_DAY;
        $this->send['A'] = $a = $this->send(5001, "$d 12:00:00", ['table' => 'T01']);
        $this->lineOf['A'] = $l = $this->line($a, 'Nasi', 1, ['item' => 11]);
        $this->work($l, 'HOT', ['ack' => "$d 12:01:05", 'prep' => "$d 12:02:05", 'ready' => "$d 12:10:05"]);
        $this->service($l, 'full', [['collected', 1, "$d 12:12:05"], ['served', 1, "$d 12:14:05"]]);

        $this->send['B'] = $b = $this->send(5002, "$d 12:30:00", ['type' => 'Take Away', 'table' => 'TA1']);
        $this->lineOf['B'] = $l = $this->line($b, 'Kopi', 1, ['item' => 21, 'terminal' => 'POS2']);
        $this->work($l, 'BAR', ['ack' => "$d 12:31:05", 'prep' => "$d 12:31:35", 'ready' => "$d 12:35:05", 'service' => 'takeaway']);
        $this->service($l, 'takeaway', [['handed_over', 1, "$d 12:40:05"]]);

        $this->send['C'] = $c = $this->send(5003, "$d 13:00:00", ['table' => 'T03']);
        $this->lineOf['C'] = $l = $this->line($c, 'Platter', 1, ['item' => 31]);
        $this->work($l, 'HOT', ['ack' => "$d 13:01:05", 'prep' => "$d 13:02:05", 'ready' => "$d 13:10:05"]);
        $this->work($l, 'BAR');

        $this->send['E'] = $e = $this->send(5005, "$d 14:00:00", ['table' => 'T05']);
        $this->lineOf['E'] = $l = $this->line($e, 'Sup', 1, ['item' => 41, 'void' => 1]);
        $this->work($l, 'HOT');

        $this->send['F'] = $f = $this->send(5006, "$d 15:00:00", ['table' => 'T06']);
        $this->lineOf['F'] = $l = $this->line($f, 'Air', 1, ['item' => 51]);
        $this->work($l, 'BAR', ['mode' => 'acknowledgement', 'ack' => "$d 15:00:35", 'service' => 'direct']);
        $this->service($l, 'direct', [['served_direct', 1, "$d 15:01:05"]]);

        $this->send['G'] = $g = $this->send(5007, "$d 16:00:00", ['table' => 'T07']);
        $this->lineOf['G'] = $l = $this->line($g, 'Steak', 1, ['item' => 61]);
        $this->work($l, 'HOT', ['ack' => "$d 16:01:05", 'prep' => "$d 16:02:05", 'ready' => "$d 16:10:05"]);
        $this->service($l, 'full', [['collected', 1, "$d 16:12:35"]]);

        $this->send['H'] = $h = $this->send(5008, "$d 17:00:00", ['table' => 'T08']);
        $this->lineOf['H'] = $l = $this->line($h, 'Ikan', 1, ['item' => 71]);
        $this->work($l, 'HOT', ['ack' => "$d 17:01:05", 'prep' => "$d 17:02:05", 'ready' => "$d 17:10:05"]);

        $this->send['I'] = $i = $this->send(5009, "$d 18:00:00", ['table' => 'T09', 'late' => true, 'seen' => "$d 20:30:00"]);
        $this->lineOf['I'] = $l = $this->line($i, 'Teh', 1, ['item' => 81, 'late' => true]);
        $this->work($l, 'PASTRY', ['mode' => 'observation']);

        foreach ([5001 => "$d 11:59:00", 5003 => "$d 12:59:00"] as $bill => $opened) {
            $this->bill($bill, $opened, ['table' => 'T0' . ($bill - 5000)]);
        }
        // Sales lines with no kitchen record, and the findings that name them.
        $missing = $this->salesOnly(5003, 'Es Jeruk', "$d 13:00:00", [1]);
        $uncertain = $this->salesOnly(5001, 'Kerupuk', "$d 12:00:00", null);
        $this->exception('TXN_EXPECTED_NOT_OBSERVED', ['bill' => 5003, 'subject_at' => "$d 13:00:00", 'first' => "$d 13:05:00"]);
        $this->subject($missing);
        $this->exception('TXN_POSSIBLE_NOT_OBSERVED', ['bill' => 5001, 'subject_at' => "$d 12:00:00", 'first' => "$d 12:05:00"]);
        $this->subject($uncertain);
        $this->exception('INCIDENT_REPORT', ['origin' => 'manual', 'category' => 'missing_ticket', 'reported_at' => "$d 18:00:00", 'first' => "$d 18:00:00"]);
        $this->recoveryAttempt($c, 'BAR', "$d 13:20:00", ['status' => 'outcome_unknown', 'handed' => "$d 13:21:00", 'unknown' => "$d 13:30:00"]);
        $this->coverage('kitchen_orders', "$d 00:00:00", "$d 10:00:00", 'failure');
        $this->coverage('kitchen_orders', "$d 11:00:00", "$d 20:00:00", 'failure');
        $this->coverage('kitchen_lines', "$d 11:00:00", "$d 20:00:00", 'failure');
        $this->coverage('sales_lines', "$d 11:00:00", "$d 20:00:00", 'failure');
        DB::table('kitchen_activity_events')->insert(['quinos_activity_log_id' => 1, 'event_type' => 'reprint_order', 'quinos_sales_id' => 5003,
            'source_at' => "$d 13:15:00", 'observed_at' => "$d 13:15:05", 'observed_late' => false, 'created_at' => "$d 13:15:05", 'updated_at' => "$d 13:15:05"]);
    }

    protected function salesOnly(int $bill, string $desc, string $at, ?array $kds): int
    {
        return (int) DB::table('kitchen_sales_line_snapshots')->insertGetId(['quinos_sales_line_id' => 900000 + crc32($desc) % 1000, 'quinos_sales_id' => $bill,
            'quinos_sales_id_first_seen' => $bill, 'quinos_item_id' => 99, 'type' => 0, 'description' => $desc, 'quantity' => 1, 'void_quantity' => 0, 'terminal' => 'POS1',
            'source_created_at' => $at, 'kds_printer_ids' => $kds === null ? null : json_encode($kds), 'presence' => 'present', 'first_seen_at' => $at, 'last_seen_at' => $at,
            'row_hash' => sha1($desc), 'created_at' => $at, 'updated_at' => $at]);
    }

    protected function subject(int $salesLine): void
    {
        DB::table('kitchen_exception_subjects')->insert(['exception_id' => (int) DB::table('kitchen_exceptions')->max('id'), 'subject_type' => 'sales_line',
            'subject_id' => $salesLine, 'role' => 'primary', 'linked_by' => 'system', 'created_at' => self::REPORTS_DAY . ' 13:05:00']);
    }
}
