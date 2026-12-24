<?php

namespace Tests\Unit\Kitchen;

use App\Services\Kitchen\Clock\TerminalOffsets;
use PHPUnit\Framework\TestCase;

/**
 * Phase 6D reliability (Part E): relative terminal clock offsets from the order in which Quinos wrote its activity log.
 * The 24 Dec 2026 pattern: order2, order3 and order4 about 3, 9.5 and 12 minutes behind the cashier terminal.
 */
class TerminalOffsetsTest extends TestCase
{
    /**
     * Rows in write order: events at true times, stamped with each terminal's clock.
     *
     * @param array<string, int> $offsets terminal => clock minus true time, in seconds
     * @return list<array{0: string, 1: int}>
     */
    private function day(array $offsets, int $events, int $spacing = 7): array
    {
        $rows = [];
        $names = array_keys($offsets);
        $t = strtotime('2026-12-24 11:00:00');
        for ($i = 0; $i < $events; $i++) {
            $name = $names[$i % count($names)];
            $rows[] = [$name, $t + $offsets[$name]];
            $t += $spacing;
        }

        return $rows;
    }

    public function test_offsets_behind_the_busiest_terminal_are_measured_within_the_spacing_of_its_rows(): void
    {
        $offsets = ['CASHIER-1' => 0, 'order2' => -180, 'order3' => -567, 'order4' => -737];
        $rows = $this->day($offsets, 400);
        $rows[] = ['CASHIER-1', strtotime('2026-12-24 11:00:00') + 400 * 7];   // one more row, later: the cashier writes most
        $m = TerminalOffsets::measure('2026-12-24', $rows);

        $this->assertSame('CASHIER-1', $m['reference']);
        $this->assertSame('reference', $m['terminals']['CASHIER-1']['confidence']);
        foreach (['order2', 'order3', 'order4'] as $t) {
            $r = $m['terminals'][$t];
            $this->assertSame('measured', $r['confidence'], $t);
            $this->assertLessThanOrEqual($offsets[$t], $r['lo'], $t . ' lower bound');
            $this->assertGreaterThanOrEqual($offsets[$t], $r['hi'], $t . ' upper bound');
            $this->assertLessThanOrEqual(2 * 7 * 4, $r['width'], $t . ' range narrow on a busy day');
            $this->assertLessThanOrEqual(30, abs($r['offset'] - $offsets[$t]), $t . ' centre');
        }
    }

    public function test_few_rows_give_a_wide_range_that_is_never_used_to_correct(): void
    {
        // B is 500 s behind A; true times 1000, 1100, 1200 (B), 1300, 3400 (B), 3500
        $m = TerminalOffsets::measure('2026-12-24', [['A', 1000], ['A', 1100], ['B', 700], ['A', 1300], ['B', 2900], ['A', 3500]]);
        $this->assertSame([-600, -400], [$m['terminals']['B']['lo'], $m['terminals']['B']['hi']]);
        $this->assertSame('A', $m['reference']);
        $this->assertNotSame('measured', $m['terminals']['B']['confidence']);
        $this->assertContains($m['terminals']['B']['confidence'], ['bounded', 'one_sided']);
    }

    public function test_bounds_that_contradict_each_other_are_inconsistent_and_give_no_offset(): void
    {
        // B's row written after A's carries a time 600 s earlier, and A's row after B's one 600 s earlier: impossible together
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = ['A', 10000 + $i * 100];
            $rows[] = ['B', 10000 + $i * 100 - 600];
            $rows[] = ['A', 10000 + $i * 100 - 1200];
        }
        $m = TerminalOffsets::measure('2026-12-24', $rows, 'A');
        $this->assertSame('inconsistent', $m['terminals']['B']['confidence']);
        $this->assertNull($m['terminals']['B']['offset']);
    }

    public function test_a_terminal_never_writing_next_to_the_reference_is_unknown(): void
    {
        $m = TerminalOffsets::measure('2026-12-24', [['B', 100], ['B', 200], ['A', 300], ['A', 400], ['A', 500]], 'A');
        $this->assertSame('one_sided', $m['terminals']['B']['confidence'], 'only rows of A after B: one bound');
        $m = TerminalOffsets::measure('2026-12-24', [['A', 300], ['A', 400]], 'A');
        $this->assertSame(['A'], array_keys($m['terminals']));
    }
}
