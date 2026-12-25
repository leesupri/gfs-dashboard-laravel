<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\BillSnapshot;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Investigation\InvestigationSummary;
use Tests\TestCase;

/**
 * Phase 6E.2 (RM-07): the Order Investigation summary over synthetic build() output. Each case mirrors a bill the
 * acceptance reconciled on the masked copy (186108, 186094, 186101, 186078, 185729) or a scenario the brief names.
 * The direct-payment cases need snapshots and run in InvestigationSummaryPageTest.
 */
class InvestigationSummaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Synthetic exceptions have no snapshots behind them: the annotation is tested on real records elsewhere.
        config(['kitchen.exceptions.direct_payment_category_ids' => []]);
    }

    // ── Builders ─────────────────────────────────────────────────────────────────────

    private function d(array $o = []): array
    {
        $bill = (new BillSnapshot())->forceFill(['quinos_sales_id' => 7001, 'quinos_invoice_id' => 17001, 'closed' => 1, 'void_check' => 0,
            'table_name' => 'HALL A1', 'source_business_date' => '2026-12-20']);

        return $o + ['sales_id' => 7001, 'bill_ids' => [7001], 'generated_at' => '2026-12-20 12:00:00', 'freshness' => '2026-12-20 11:59:30',
            'span' => ['from' => '2026-12-20 11:00:00', 'to' => '2026-12-20 11:30:00'], 'coverage' => ['state' => 'covered', 'label' => 'Inside monitoring coverage'],
            'lines_truncated' => false, 'line_count' => 0,
            'identity' => [['sales_id' => 7001, 'role' => 'requested', 'bill' => $bill, 'tables' => ['HALL A1'], 'original' => null, 'current' => null]],
            'items' => [], 'kitchen' => [], 'prints' => [], 'movements' => [], 'cancellations' => [], 'findings' => [], 'exceptions' => []];
    }

    private function row(int $snapshot, string $type = 'Item', float $effective = 1, array $children = []): array
    {
        $line = (new SalesLineSnapshot())->forceFill(['id' => $snapshot, 'quinos_sales_line_id' => 1400000 + $snapshot]);

        return ['line' => $line, 'type' => $type, 'effective' => $effective, 'children' => $children];
    }

    private function f(string $kind, ?int $line = null): array
    {
        return ['kind' => $kind, 'line_id' => $line, 'summary' => $kind, 'class' => 'inferred', 'source' => 'rule', 'source_at' => null, 'observed_at' => null, 'rule' => null];
    }

    private function ex(int $id, string $code, string $status = 'open', array $details = [], ?int $parent = null, string $severity = 'warning'): array
    {
        $e = (new ExceptionCase())->forceFill(['id' => $id, 'code' => $code, 'status' => $status, 'severity' => $severity, 'quinos_sales_id' => 7001,
            'parent_exception_id' => $parent, 'details' => $details, 'title' => $code]);

        return ['exception' => $e, 'incident' => false];
    }

    /** Kitchen orders with $lines kitchen lines each; every line shows on $stations station work items. */
    private function kitchen(array $lines, int $stations = 1): array
    {
        $out = [];
        foreach ($lines as $o => $n) {
            $out[] = ['order' => null, 'lines' => array_map(fn ($i) => ['kitchen' => (new SourceLine())->forceFill(['id' => $o * 100 + $i]),
                'monitor' => array_fill(0, $stations, ['work' => null])], range(1, $n))];
        }

        return $out;
    }

    private function summary(array $d, ?array $recovery = null): array
    {
        return app(InvestigationSummary::class)->build($d, $recovery);
    }

    private static function fact(array $s, string $key): ?array
    {
        return collect($s['facts'])->firstWhere('key', $key);
    }

    // ── Reconciled bills ─────────────────────────────────────────────────────────────

    public function test_186108_seven_probable_missing_records_six_items_and_one_modifier(): void
    {
        $s = $this->summary($this->d([
            'items' => [$this->row(1), $this->row(2), $this->row(3), $this->row(4), $this->row(5, 'Item', 1, [$this->row(6, 'Modifier')]), $this->row(7, 'Item', 3)],
            'kitchen' => $this->kitchen([2, 1]),
            'findings' => [$this->f('linked', 7), $this->f('probable_missing', 1), $this->f('paper')],
            'prints' => [['label' => 'Kitchen order reprint requested'], ['label' => 'Kitchen order reprint requested']],
            'exceptions' => [
                $this->ex(114, 'BILL_INCIDENT', 'open', ['items' => 6, 'modifiers_following' => 1]),
                $this->ex(43, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_line' => 1400001], 114),
                $this->ex(44, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_line' => 1400002], 114),
                $this->ex(45, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_line' => 1400003], 114),
                $this->ex(46, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_line' => 1400004], 114),
                // a repeated item: 2 sales lines, 1 kitchen line; one listed modifier routed to Kitchen Display, one not
                $this->ex(48, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_lines' => 2, 'kitchen_lines' => 1,
                    'modifiers' => [['routed_to_kds' => true], ['routed_to_kds' => false]]], 114),
                $this->ex(50, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_lines' => 2, 'kitchen_lines' => 1], 114),
                $this->ex(49, 'TXN_PROBABLE_NOT_OBSERVED', 'auto_cleared', ['sales_lines' => 2, 'kitchen_lines' => 1], 114),
            ],
        ]));

        $this->assertSame('investigate', $s['state']);
        $this->assertStringContainsString('7 probable missing kitchen records (6 items, 1 modifier)', $s['detail']);
        $this->assertStringContainsString('not a confirmed printer failure', $s['detail']);
        $this->assertSame('7 kitchen records (6 items, 1 modifier)', self::fact($s, 'missing_probable')['value']);
        $this->assertStringContainsString('6 open findings', self::fact($s, 'missing_probable')['note']);
        $this->assertNull(self::fact($s, 'missing_expected'), 'probable is never shown as expected');
        $this->assertSame('Kitchen order reprint requested ×2', self::fact($s, 'prints')['value']);
        $this->assertSame('Requested only. Whether paper printed is not observable', self::fact($s, 'prints')['note']);
        $this->assertStringContainsString('1 earlier finding no longer open (1 AutoCleared)', self::fact($s, 'context')['value']);
        $this->assertSame('Not observable', self::fact($s, 'paper')['value']);
    }

    public function test_the_summary_counts_missing_lines_exactly_as_the_bill_incident_does(): void
    {
        $this->assertSame(1, ExceptionRecorder::missingLines('TXN_EXPECTED_NOT_OBSERVED', ['sales_line' => 1]));
        $this->assertSame(1, ExceptionRecorder::missingLines('TXN_PROBABLE_NOT_OBSERVED', ['sales_lines' => 2, 'kitchen_lines' => 1]));
        $this->assertSame(3, ExceptionRecorder::missingLines('TXN_GROUP_SHORT', ['sales_lines' => 4, 'kitchen_lines' => 1]));
        $this->assertSame(1, ExceptionRecorder::missingLines('TXN_GROUP_SHORT', ['sales_lines' => 2, 'kitchen_lines' => 2]), 'at least one');
        $this->assertSame(1, ExceptionRecorder::routedModifiers([['routed_to_kds' => true], ['routed_to_kds' => false], []]));
    }

    public function test_186094_two_probable_missing_records(): void
    {
        $s = $this->summary($this->d([
            'items' => [$this->row(1), $this->row(2), $this->row(3)],
            'findings' => [$this->f('linked', 3)],
            'exceptions' => [$this->ex(113, 'BILL_INCIDENT', 'open', ['items' => 2]),
                $this->ex(41, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_line' => 1400001], 113),
                $this->ex(42, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_line' => 1400002], 113)],
        ]));

        $this->assertSame('investigate', $s['state']);
        $this->assertSame('2 kitchen records', self::fact($s, 'missing_probable')['value']);
        $this->assertStringContainsString('2 probable missing kitchen records.', $s['detail']);
    }

    public function test_186101_every_line_linked_is_no_issue_even_with_a_monitoring_gap(): void
    {
        $s = $this->summary($this->d([
            'bill_ids' => [7001, 7002],
            'coverage' => ['state' => 'partial', 'label' => 'Partly outside coverage'],
            'items' => [$this->row(1), $this->row(2)],
            'kitchen' => $this->kitchen([1, 1]),
            'findings' => [$this->f('linked', 1), $this->f('linked', 2), $this->f('gaps'), $this->f('observed_late'), $this->f('paper')],
        ]));

        $this->assertSame('clear', $s['state']);
        $this->assertStringContainsString('every line was assessed', $s['detail']);
        $this->assertStringContainsString('Paper printing is not observable', $s['detail']);
        $this->assertNull(self::fact($s, 'missing_probable'));
        $this->assertNull(self::fact($s, 'missing_expected'));
        $this->assertSame('#7002', self::fact($s, 'linked')['value']);
        $this->assertSame('Partly outside coverage, with a gap', self::fact($s, 'coverage')['value']);
    }

    public function test_186078_possible_movements_are_not_missing_records(): void
    {
        $s = $this->summary($this->d([
            'items' => [$this->row(1), $this->row(2), $this->row(3)],
            'findings' => [$this->f('possible_move', 1), $this->f('possible_move', 2), $this->f('linked', 3)],
            'exceptions' => [$this->ex(85, 'TXN_UNLOGGED_MOVE_CANDIDATE', 'open', ['sales_line' => 1400001, 'other_bill' => 7000], null, 'review'),
                $this->ex(86, 'TXN_UNLOGGED_MOVE_CANDIDATE', 'open', ['sales_line' => 1400002, 'other_bill' => 7000], null, 'review')],
        ]));

        $this->assertSame('investigate', $s['state']);
        $this->assertStringContainsString('2 possible bill movements for a supervisor to decide', $s['detail']);
        $this->assertStringContainsString('Not counted as missing kitchen records', $s['detail']);
        $this->assertStringNotContainsString('printer failure', $s['detail']);
        $this->assertSame('2', self::fact($s, 'moves')['value']);
        foreach (['missing_expected', 'missing_probable', 'missing_possible'] as $k) {
            $this->assertNull(self::fact($s, $k), "no missing-record conclusion ({$k})");
        }
    }

    public function test_185729_unlinked_records_stay_open_and_a_cleared_duplicate_is_not_concluded(): void
    {
        $s = $this->summary($this->d([
            'kitchen' => $this->kitchen([1, 1]),
            'findings' => [$this->f('kitchen_unlinked'), $this->f('kitchen_unlinked'), $this->f('observed_late'), $this->f('observed_late')],
            'exceptions' => [$this->ex(47, 'TXN_DUPLICATE_KITCHEN_RECORD', 'auto_cleared', ['sales_lines' => 0, 'kitchen_lines' => 2]),
                $this->ex(58, 'TXN_KITCHEN_LINE_UNLINKED', 'open', ['kitchen_line' => 472]),
                $this->ex(59, 'TXN_KITCHEN_LINE_UNLINKED', 'open', ['kitchen_line' => 477])],
        ]));

        $this->assertSame('investigate', $s['state']);
        $this->assertSame('2', self::fact($s, 'unlinked')['value']);
        $this->assertNull(self::fact($s, 'duplicates'), 'the auto-cleared duplicate is not shown as a duplicate');
        $this->assertStringNotContainsString('duplicate', $s['detail']);
        $this->assertSame('None observed', self::fact($s, 'items')['value']);
        $this->assertNull(self::fact($s, 'kitchen')['note'], 'no "0 item lines linked" for a bill without sales lines');
        $this->assertStringContainsString('1 earlier finding no longer open', self::fact($s, 'context')['value']);
    }

    // ── Named scenarios ──────────────────────────────────────────────────────────────

    public function test_no_kitchen_records_before_the_integrity_check_ran_counts_the_pages_own_findings(): void
    {
        $s = $this->summary($this->d(['items' => [$this->row(1), $this->row(2)], 'findings' => [$this->f('expected_missing', 1), $this->f('expected_missing', 2)]]));

        $this->assertSame('investigate', $s['state']);
        $this->assertSame('None observed', self::fact($s, 'kitchen')['value']);
        $this->assertSame('2 kitchen records', self::fact($s, 'missing_expected')['value']);
        $this->assertStringContainsString('integrity check has not recorded it yet', self::fact($s, 'missing_expected')['note']);
        $this->assertStringContainsString('integrity check has not recorded it yet', $s['detail']);
    }

    public function test_stored_findings_take_precedence_over_the_pages_line_view(): void
    {
        // a repeated item: the page sees one unlinked line, the check stored one group finding: counted once
        $s = $this->summary($this->d([
            'items' => [$this->row(1), $this->row(2)],
            'findings' => [$this->f('linked', 1), $this->f('probable_missing', 2)],
            'exceptions' => [$this->ex(48, 'TXN_PROBABLE_NOT_OBSERVED', 'open', ['sales_lines' => 2, 'kitchen_lines' => 1])],
        ]));

        $this->assertSame('1 kitchen record', self::fact($s, 'missing_probable')['value']);
    }

    public function test_no_eligible_items_is_no_issue(): void
    {
        $s = $this->summary($this->d(['items' => [$this->row(1)], 'findings' => [$this->f('not_expected', 1)]]));

        $this->assertSame('clear', $s['state']);
        $this->assertStringContainsString('No item on this bill was routed to a Kitchen Display', $s['detail']);
        $this->assertSame('1 not routed to a Kitchen Display', self::fact($s, 'kitchen')['note']);
    }

    public function test_a_fully_cancelled_bill_is_no_issue_and_shows_the_cancelled_quantity(): void
    {
        $line = (new SalesLineSnapshot())->forceFill(['id' => 1, 'quinos_sales_line_id' => 1400001]);
        $s = $this->summary($this->d([
            'items' => [$this->row(1, 'Item', 0), $this->row(2, 'Item', 0)],
            'findings' => [$this->f('voided', 1), $this->f('voided', 2)],
            'cancellations' => [['kind' => 'Full void', 'line' => $line, 'quantity' => 2.0], ['kind' => 'Partial void', 'line' => $line, 'quantity' => 1.0],
                ['kind' => 'Void before done (context only)', 'line' => null, 'quantity' => 1]],
        ]));

        $this->assertSame('clear', $s['state']);
        $this->assertStringContainsString('Every item was fully voided', $s['detail']);
        $this->assertSame('3 on 2 lines', self::fact($s, 'cancelled')['value']);
        $this->assertSame('1 full, 1 partial', self::fact($s, 'cancelled')['note']);
    }

    public function test_a_historical_import_is_not_assessable(): void
    {
        $s = $this->summary($this->d([
            'coverage' => ['state' => 'outside', 'label' => 'Outside coverage'],
            'items' => [$this->row(1), $this->row(2)],
            'findings' => [$this->f('before_monitoring', 1), $this->f('before_monitoring', 2), $this->f('observed_late')],
        ]));

        $this->assertSame('not_assessable', $s['state']);
        $this->assertStringContainsString('2 item lines outside monitoring coverage', $s['detail']);
        $this->assertSame('2 item lines', self::fact($s, 'not_assessable')['value']);
        $this->assertStringContainsString('observed late', self::fact($s, 'context')['value']);
    }

    public function test_interrupted_monitoring_is_not_assessable_and_never_no_issue(): void
    {
        $s = $this->summary($this->d([
            'coverage' => ['state' => 'partial', 'label' => 'Partly outside coverage'],
            'items' => [$this->row(1), $this->row(2)],
            'findings' => [$this->f('linked', 1), $this->f('unmonitored', 2), $this->f('gaps')],
        ]));

        $this->assertSame('not_assessable', $s['state']);
        $this->assertSame('muted', self::fact($s, 'coverage')['tone']);
    }

    public function test_a_monitoring_gap_with_nothing_assessed_is_not_assessable(): void
    {
        $s = $this->summary($this->d(['coverage' => ['state' => 'partial', 'label' => 'Partly outside coverage'], 'findings' => [$this->f('gaps')]]));

        $this->assertSame('not_assessable', $s['state']);
        $this->assertStringContainsString('a monitoring gap overlaps the bill', $s['detail']);
    }

    public function test_a_line_inside_the_grace_period_is_not_assessable_yet(): void
    {
        $s = $this->summary($this->d(['items' => [$this->row(1)], 'findings' => [$this->f('grace', 1)]]));

        $this->assertSame('not_assessable', $s['state']);
        $this->assertStringContainsString('still inside the grace period', $s['detail']);
    }

    public function test_multiple_stations_count_each_kitchen_record_once(): void
    {
        // three kitchen lines, each shown on two stations: three records, not six
        $s = $this->summary($this->d(['items' => [$this->row(1), $this->row(2), $this->row(3)], 'kitchen' => $this->kitchen([2, 1], 2),
            'findings' => [$this->f('linked', 1), $this->f('linked', 2), $this->f('linked', 3)]]));

        $this->assertSame('2 sends, 3 kitchen records', self::fact($s, 'kitchen')['value']);
        $this->assertSame('3 item lines linked to a kitchen record', self::fact($s, 'kitchen')['note']);
    }

    public function test_multiple_reprints_are_requests_only(): void
    {
        $s = $this->summary($this->d(['prints' => [['label' => 'Kitchen order reprint requested'], ['label' => 'Kitchen order reprint requested'],
            ['label' => 'Kitchen order reprint requested'], ['label' => 'Receipt reprint requested']]]));

        $this->assertSame('Kitchen order reprint requested ×3, Receipt reprint requested', self::fact($s, 'prints')['value']);
        $this->assertStringContainsString('not observable', self::fact($s, 'prints')['note']);
        $this->assertStringNotContainsString('printed.', implode(' ', array_column($s['facts'], 'value')));
    }

    public function test_an_unknown_recovery_outcome_says_so(): void
    {
        $s = $this->summary($this->d(), ['attempts' => collect([(object) ['status' => 'outcome_unknown'], (object) ['status' => 'closed']]), 'sends' => [], 'cases' => collect()]);

        $this->assertSame('1 outcome unknown, 1 closed', self::fact($s, 'recovery')['value']);
        $this->assertStringContainsString('nothing shows that paper came out', self::fact($s, 'recovery')['note']);
        $this->assertNull(self::fact($this->summary($this->d(), null), 'recovery'), 'no recovery fact when recovery is not installed');
    }

    public function test_a_missing_business_date_is_shown_as_not_recorded(): void
    {
        $d = $this->d();
        $d['identity'][0]['bill']->source_business_date = null;

        $this->assertSame('Business date not recorded', self::fact($this->summary($d), 'bill')['note']);
        $this->assertSame('Business date 20 Dec 2026', self::fact($this->summary($this->d()), 'bill')['note']);
    }

    public function test_a_bill_never_observed_is_not_assessable(): void
    {
        $d = $this->d(['identity' => [['sales_id' => 7001, 'role' => 'requested', 'bill' => null, 'tables' => [], 'original' => null, 'current' => null]],
            'coverage' => ['state' => 'outside', 'label' => 'Outside coverage'], 'findings' => [$this->f('bill_not_observed'), $this->f('paper')]]);
        $s = $this->summary($d);

        $this->assertSame('not_assessable', $s['state']);
        $this->assertSame('Bill never observed', self::fact($s, 'not_assessable')['value']);
        $this->assertNull(self::fact($s, 'bill'));
    }

    public function test_a_stale_collector_is_flagged(): void
    {
        $s = $this->summary($this->d(['freshness' => '2026-12-20 10:00:00']));
        $this->assertStringContainsString('(not current)', self::fact($s, 'coverage')['note']);
        $this->assertStringContainsString('has not completed a cycle', self::fact($this->summary($this->d(['freshness' => null])), 'coverage')['note']);
    }

    public function test_informational_findings_do_not_require_investigation(): void
    {
        $s = $this->summary($this->d(['items' => [$this->row(1)], 'findings' => [$this->f('linked', 1)],
            'exceptions' => [$this->ex(9, 'TXN_KITCHEN_LINE_MOVED_OUT', 'open', [], null, 'info')]]));

        $this->assertSame('clear', $s['state']);
    }

    public function test_only_relevant_facts_are_shown_and_none_uses_an_em_dash(): void
    {
        $s = $this->summary($this->d(['items' => [$this->row(1)], 'findings' => [$this->f('linked', 1)], 'kitchen' => $this->kitchen([1])]));

        $this->assertSame(['bill', 'table', 'items', 'kitchen', 'coverage', 'paper'], array_column($s['facts'], 'key'));
        $text = $s['headline'] . $s['detail'] . json_encode($s['facts'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('—', $text);
    }
}
