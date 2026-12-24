<?php

namespace Tests\Unit\Kitchen;

use App\Services\Kitchen\Privacy\QuinosText;
use PHPUnit\Framework\TestCase;

/**
 * Phase 6D reliability (P8): the presentation sanitiser for Quinos text that can carry an employee name.
 * Every name here is synthetic. Tables are given explicitly (no database).
 */
class QuinosTextTest extends TestCase
{
    private const TABLES = ['Balkon A15', 'Balkon B05', 'VIP A', 'HALL G3', 'Lobby 2'];

    /** Synthetic employee names: several words, capitals, punctuation, Indonesian names, names containing "by". */
    private const NAMES = ['Bobby Sitompul', 'RUBY', 'Debby', 'Siti Nurhaliza', 'andi', 'Putri Ayu S.', 'Br. Ginting', "O'Neil", 'Rahmat Hidayat-Nasution', 'RAHMAT'];

    private function q(): QuinosText
    {
        return new QuinosText(self::TABLES);
    }

    private function assertNoName(?string $text, string $case): void
    {
        foreach (self::NAMES as $n) {
            $this->assertStringNotContainsStringIgnoringCase($n, (string) $text, "{$case}: a name reached the text");
        }
    }

    public function test_recognised_transfer_remarks_keep_the_table_and_type_without_the_name(): void
    {
        $cases = [
            ['TRNS FROM Balkon B05 by Bobby Sitompul', 'transfer_full', 'Balkon B05', null, 'Whole bill moved here from table Balkon B05'],
            ['TRNS FROM Balkon A15by RUBY', 'transfer_full', 'Balkon A15', null, 'Whole bill moved here from table Balkon A15'],
            ['TRNS FROM VIP Aby Debby', 'transfer_full', 'VIP A', null, 'Whole bill moved here from table VIP A'],
            ['TRNS FROM Lobby 2 by Debby', 'transfer_full', 'Lobby 2', null, 'Whole bill moved here from table Lobby 2'],
            ['TRNS FROM lobby 2by andi', 'transfer_full', 'lobby 2', null, 'Whole bill moved here from table lobby 2'],
            ['TRNS FROM  by Siti Nurhaliza', 'transfer_full', null, null, 'Whole bill moved here from another table (table not recorded)'],
            ['TRNS FROM by andi', 'transfer_full', null, null, 'Whole bill moved here from another table (table not recorded)'],
            ['TRNS FROM Garden 9by Bobby Sitompul', 'transfer_full', null, null, 'Whole bill moved here from another table (table not identified)'],
            ['TRNS FROM Balkon B05', 'transfer_full', 'Balkon B05', null, 'Whole bill moved here from table Balkon B05'],
            ['Trans from TBL Balkon A15-DINE IN by Putri Ayu S.', 'transfer_partial', 'Balkon A15', 'Dine in', 'Moved here from table Balkon A15 (Dine in)'],
            ['Trans from TBL -TAKE AWAY by Br. Ginting', 'transfer_partial', null, 'Take away', 'Moved here from another table (table not recorded) (Take away)'],
            ["Trans from TBL HALL G3-DINE INby O'Neil", 'transfer_partial', 'HALL G3', 'Dine in', 'Moved here from table HALL G3 (Dine in)'],
            ['Trans from TBL HALL G3-DINE IN BY RAHMAT', 'transfer_partial', 'HALL G3', 'Dine in', 'Moved here from table HALL G3 (Dine in)'],
            ['Trans from TBL VIP-1-DINE IN by Rahmat Hidayat-Nasution', 'transfer_partial', 'VIP-1', 'Dine in', 'Moved here from table VIP-1 (Dine in)'],
            ['Transfer from TBL Balkon B05-DINE IN', 'transfer_modifier', 'Balkon B05', 'Dine in', 'Moved here with its item from table Balkon B05 (Dine in)'],
            ['Transfer from TBL -TAKE AWAY', 'transfer_modifier', null, 'Take away', 'Moved here with its item from another table (table not recorded) (Take away)'],
        ];
        foreach ($cases as [$raw, $kind, $table, $type, $text]) {
            $r = $this->q()->remark($raw);
            $this->assertSame([$kind, $table, $type, $text, false], [$r['kind'], $r['from_table'], $r['order_type'], $r['text'], $r['withheld']], $raw);
            $this->assertNoName($r['text'], $raw);
        }
    }

    public function test_missing_malformed_and_unknown_remarks_are_withheld_or_empty(): void
    {
        foreach ([null, '', '   '] as $raw) {
            $this->assertSame(['empty', null, false], [$this->q()->remark($raw)['kind'], $this->q()->remark($raw)['text'], $this->q()->remark($raw)['withheld']]);
        }
        foreach (['Trans from TBL HALL G3-DINE IN by', 'Trans from TBL HALL G3 by Bobby Sitompul', 'Moved by Bobby Sitompul', 'Dipindah oleh Siti Nurhaliza',
            'Transfer from TBL Balkon B05-DINE IN by RUBY', 'trns from Balkon B05 by andi', 'TRNS FROM Garden 9'] as $raw) {
            $r = $this->q()->remark($raw);
            $this->assertSame(['withheld', true, QuinosText::REMARK_WITHHELD], [$r['kind'], $r['withheld'], $r['text']], $raw);
            $this->assertNoName($r['text'], $raw);
        }
    }

    public function test_department_keeps_genuine_names_and_rejects_transfer_remarks(): void
    {
        $this->assertSame(['department' => 'Kitchen', 'status' => 'recorded'], QuinosText::department(' Kitchen '));
        $this->assertSame('Drinks by the Glass', QuinosText::genuineDepartment('Drinks by the Glass'), 'a legitimate department containing "by" is kept');
        $this->assertSame('Baby Food', QuinosText::departmentLabel('Baby Food'));
        foreach (['Trans from TBL Balkon A15-DINE IN by Bobby Sitompul', 'Transfer from TBL -TAKE AWAY', 'TRNS FROM Balkon B05 by RUBY', 'trans from TBL x by andi'] as $raw) {
            $this->assertSame(['department' => null, 'status' => 'unavailable'], QuinosText::department($raw), $raw);
            $this->assertSame(QuinosText::DEPARTMENT_UNAVAILABLE, QuinosText::departmentLabel($raw));
        }
        $this->assertSame(['department' => null, 'status' => 'none'], QuinosText::department(null));
        $this->assertNull(QuinosText::departmentLabel('  '));
    }

    public function test_verified_activity_formats_are_shown_as_recorded_and_others_withheld(): void
    {
        $shown = [
            ['Transfer 1  Baby Spinach Salad to TBL Balkon B05 from TBL Balkon B05', 'transfer'],
            ['Transfer 2.0 ~ Spaghetti to  SalesID 185028 from  SalesID 185006', 'transfer'],
            ['Transfer 1 Hot Tea to  SalesID 000000 from  Invoice 145540', 'transfer'],
            ['Transfer item Hot Tea Markisa to TBL Balkon A15', 'transfer_item'],
            ['Transfer item Tasak Telu to  SalesID 186176', 'transfer_item'],
            ['Join table Lobby 2 with VIP A', 'join_table'],
            ['Change table from  to Balkon B05', 'change_table'],
            ['Reprint order 1 Iced Tea Cikala', 'reprint_order'],
            ['Void before done 1 Mineral Water Medium', 'void_before_done'],
            ['Print guest check with total of 978,000', 'print_guest_check'],
            ['Print checker', 'print_checker'], ['REPRINT RECEIPT', 'reprint_receipt'], ['LOGIN to Back Office', 'backoffice_login'],
            ['OPEN : printerMaintenance', 'printer_maintenance'], ['OPEN : itemMaintenance', 'item_maintenance'],
        ];
        foreach ($shown as [$raw, $type]) {
            $this->assertSame(['text' => $raw, 'withheld' => false], $this->q()->activity($raw, $type), $raw);
        }
        $withheld = [
            ['Void before done 1 Iced Tea by Bobby Sitompul', 'void_before_done'],
            ['Reprint order 1 Nasi Goreng oleh Siti Nurhaliza', 'reprint_order'],
            ['Transfer 1 Es Teh to TBL Balkon B05 by RUBY from TBL VIP A', 'transfer'],
            ['Change table from Balkon B05 to VIP A by Debby', 'change_table'],
            ['Print guest check by andi', 'print_guest_check'],
            ['LOGIN to Back Office by Putri Ayu S.', 'backoffice_login'],
            ['Something new by Br. Ginting', 'unknown_type'],
            ['Change table from Balkon B05 to VIP A', null],
            // a Back Office save is shown only for a printer or item Kitchen Operations knows; none is known here
            ['SAVE / UPDATE: Rahmat Hidayat-Nasution', 'backoffice_save'],
        ];
        foreach ($withheld as [$raw, $type]) {
            $r = $this->q()->activity($raw, $type);
            $this->assertTrue($r['withheld'], $raw);
            $this->assertStringContainsString('withheld', $r['text']);
            $this->assertNoName($r['text'], $raw);
        }
        $this->assertSame(['text' => 'Quinos transfer record (no description recorded)', 'withheld' => false], $this->q()->activity('', 'transfer'));
    }
}
