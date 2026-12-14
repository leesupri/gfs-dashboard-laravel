<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Reports\OrderBoard\BillLines;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\IsolatedReportDatabases;
use Tests\TestCase;

/**
 * Order Board against a SQLite stand-in of the Quinos sales tables. The bills mirror what the Quinos data
 * holds (checked on the local copy): prices before service and tax, modifiers as lines with a parent_id,
 * free modifiers flagged noReport, voids as the original line's voidQuantity plus a negative line, and
 * totals recorded on tbl_sales as subtotal - discount + service + tax + rounding.
 *
 * Today is 2026-12-10; the bills are dated 2026-12-09.
 */
class OrderBoardTest extends TestCase
{
    use IsolatedReportDatabases;

    private const DAY = ['start' => '2026-12-09', 'end' => '2026-12-09'];

    /** @var list<string> */
    private array $quinosSql = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'Asia/Jakarta'));
        $this->seedSales();
        DB::listen(function ($q) {
            if ($q->connectionName === 'reports_mysql') {
                $this->quinosSql[] = $q->sql;
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ───────────────────────── Totals ─────────────────────────

    public function test_bill_totals_are_the_recorded_transaction_values(): void
    {
        $html = $this->board(self::DAY + ['invoice' => '2002']);

        // Recorded: 375 000 - 18 750 + 17 812.5 + 35 625 + 12.5 rounding = 409 700 (cash 500 000, change 90 300).
        $html->assertSeeInOrder(['Invoice #2002', 'Bill Total', 'Rp 409.700',
            'Subtotal', 'Rp 375.000', 'Discount', '− Rp 18.750', 'Service', 'Rp 17.813', 'Tax', 'Rp 35.625', 'Rounding', 'Rp 13'], false);
        // Not the old line arithmetic (gross - line discounts), and not the cash handed over.
        $html->assertDontSee('Rp 356.250')->assertDontSee('Net Total')->assertDontSee('Rp 500.000')->assertDontSee('Rp 90.300');
        // Payment and discount rows are not item lines.
        $html->assertDontSee('CASH')->assertDontSee('Disc 5% All item');
    }

    public function test_a_bill_without_service_or_discount_shows_only_what_was_charged(): void
    {
        $html = $this->board(self::DAY + ['invoice' => '2001']);

        $html->assertSeeInOrder(['Bill Total', 'Rp 132.250', 'Subtotal', 'Rp 115.000', 'Service', 'Rp 5.750', 'Tax', 'Rp 11.500'], false);
        $html->assertDontSee('Discount')->assertDontSee('Rounding');
    }

    // ───────────────────────── Items and modifiers ─────────────────────────

    public function test_badge_separates_items_from_modifiers(): void
    {
        $this->board(self::DAY + ['invoice' => '2001'])->assertSee('2 items')->assertDontSee('2 items ·')
            ->assertSee('title="Item quantity 3"', false);
        $this->board(self::DAY + ['invoice' => '2002'])->assertSee('3 items · 4 modifiers')
            ->assertSee('title="Item quantity 5 · modifier quantity 8"', false);
        $this->board(self::DAY + ['invoice' => '2003'])->assertSee('3 items · 3 modifiers');
    }

    public function test_each_modifier_sits_beneath_its_item_in_invoice_order_with_its_recorded_price(): void
    {
        $html = $this->board(self::DAY + ['invoice' => '2002']);

        $html->assertSeeInOrder([
            'Aglio E Olio Salmon', 'Rp 80.000', 'Rp 240.000',
            'Modifier: ', '~ Spaghetti', 'Rp 0', 'Rp 0',            // free, noReport: missing before
            'Modifier: ', '- Pedas', 'Rp 0', 'Rp 0',
            'Chicken Pizza', 'Rp 100.000',
            'Modifier: ', 'Extra Chicken Sausage', 'Rp 15.000', 'Rp 15.000',   // paid modifier
            'Iced Tea', 'Rp 20.000',
            'Modifier: ', '~ Jangan Pake Gula', 'Rp 0',
        ], false);
        $this->assertSame(4, substr_count($html->getContent(), '<tr class="m'), 'four modifier rows, indented');
        // No divider between an item and its modifiers: rows with a modifier below them are joined.
        $this->assertSame(4, substr_count($html->getContent(), ' j">') + substr_count($html->getContent(), '"j">'));
        // A line discount is shown on its line, not deducted from the amount.
        $html->assertSee('− Rp 12.000 disc.', false);
    }

    public function test_orphan_modifiers_missing_items_nested_modifiers_and_voids(): void
    {
        $html = $this->board(self::DAY + ['invoice' => '2003']);

        $html->assertDontSee('Modifier · item voided');
        $html->assertSeeInOrder(['Bolognese', '~ Spaghetti', 'G. Choco', '~ Extra Pedas', 'Modifier · item not on this bill',
            'Old Menu Item', 'Not in item master', 'Hot Tea'], false);
        $this->assertSame(1, substr_count($html->getContent(), '<tr class="m m2'), 'modifier of a modifier one step further in');
        // Hot Tea: 2 ordered, 1 voided -> 1 shown. The fully voided Gelato and its negative line are not shown.
        $html->assertDontSee('Gelato')->assertSee('1 voided line not shown.');
        $html->assertSeeInOrder(['Hot Tea', '<td class="q">1</td>'], false);
        $html->assertDontSee('Item lines differ');
    }

    public function test_partial_voids_voided_parents_delivery_extra_and_non_merchandise_lines(): void
    {
        $html = $this->board(['start' => '2026-12-07', 'end' => '2026-12-07', 'invoice' => '2007']);

        $html->assertSeeInOrder(['Bill Total', 'Rp 133.500', 'Subtotal', 'Rp 115.000', 'Discount', '− Rp 5.000',
            'Tax', 'Rp 11.000', 'Delivery', 'Rp 10.000', 'Extra', 'Rp 2.500'], false);
        // Remaining quantity and amount: 2 - 1 pizza, 2 - 1 paid modifier beneath it.
        $html->assertSeeInOrder(['Chicken Pizza', '<td class="q">1</td>', 'Rp 100.000', 'Rp 100.000',
            'Extra Chicken Sausage', '<td class="q">1</td>', 'Rp 15.000', 'Rp 15.000'], false);
        // The tea was voided, its free modifier was not: the modifier keeps its row, marked.
        $html->assertSeeInOrder(['~ Jangan Pake Gula', 'Modifier · item voided'], false);
        $html->assertSee('1 item · 2 modifiers')->assertSee('1 voided line not shown.')->assertDontSee('Item lines differ');
        // Payment, change and discount lines are never items, even with an item id and a price.
        $html->assertDontSee('CASH')->assertDontSee('Disc Member')->assertDontSee('Iced Tea')
            ->assertDontSee('Rp 200.000')->assertDontSee('Rp 66.500')->assertDontSee('Rp 20.000');
        foreach (['CASH', 'Disc Member'] as $term) {
            $this->board(['start' => '2026-12-07', 'end' => '2026-12-07', 'q' => $term])->assertSee('No orders found');
        }
    }

    public function test_rp_0_invoices_are_kept(): void
    {
        $html = $this->board(['start' => '2026-12-07', 'end' => '2026-12-07']);

        $html->assertSee('Invoice #2008')->assertSeeInOrder(['Invoice #2008', 'TAKE AWAY', '1 item', 'Rp 0', 'Take Away Food'], false);
        $html->assertSee('of <span class="font-semibold" style="color:var(--text-primary)">2</span>', false);
    }

    public function test_bill_header_information_is_unchanged(): void
    {
        $this->board(self::DAY + ['invoice' => '2002'])->assertSeeInOrder([
            'Invoice #2002', 'DINE IN', 'Balkon A06', '3 items · 4 modifiers',
            'Opened', '09/12/2026 12:30', 'Order station', 'order3', 'Ordered by', 'Leo', 'Ordered at', '09/12/2026 12:05',
            'Closed by', 'Reza', 'Closed at', '09/12/2026 13:00', 'Close station', 'cashier1', 'Customer', 'Pak Budi',
        ], false);
    }

    public function test_only_closed_unvoided_bills_are_listed_and_each_bill_has_its_own_card(): void
    {
        $html = $this->board(self::DAY);

        $html->assertSee('Invoice #2001')->assertSee('Invoice #2002')->assertSee('Invoice #2003');
        $html->assertDontSee('Invoice #2005')->assertDontSee('Invoice #2006');   // voided check, open bill
        $this->assertSame(2, substr_count($html->getContent(), 'Invoice #—'), 'bills without an invoice are not merged');
        $html->assertSee('of <span class="font-semibold" style="color:var(--text-primary)">5</span>', false);
    }

    // ───────────────────────── Filters ─────────────────────────

    public function test_category_filter_keeps_the_item_with_its_modifiers_and_the_whole_bill_total(): void
    {
        $html = $this->board(self::DAY + ['category' => 'Pizza']);

        $html->assertSee('Invoice #2002')->assertDontSee('Invoice #2001')->assertDontSee('Invoice #2003');
        $html->assertSeeInOrder(['Chicken Pizza', 'Extra Chicken Sausage'], false);   // modifier in another category
        $html->assertDontSee('Aglio E Olio Salmon')->assertDontSee('Iced Tea');
        $html->assertSee('Rp 409.700')->assertSee('3 items · 4 modifiers');
        $html->assertSee('Showing 1 of 3 items and 1 of 4 modifiers (filtered). Totals are for the whole bill.');
    }

    public function test_department_and_search_filters(): void
    {
        $bev = $this->board(self::DAY + ['department' => 'BEVERAGE']);
        $bev->assertSee('Invoice #2001')->assertSee('Invoice #2002')->assertSee('Invoice #2003');
        $bev->assertSeeInOrder(['Iced Tea', '~ Jangan Pake Gula'], false)->assertDontSee('Chicken Pizza');

        // A free modifier is searchable now: "Pedas" finds the Aglio (with all its modifiers) and the orphan.
        $pedas = $this->board(self::DAY + ['q' => 'pedas']);
        $pedas->assertSee('Invoice #2002')->assertSee('Invoice #2003')->assertDontSee('Invoice #2001');
        $pedas->assertSeeInOrder(['Aglio E Olio Salmon', '~ Spaghetti', '- Pedas'], false)->assertDontSee('Chicken Pizza');

        $this->board(self::DAY + ['table' => 'A06'])->assertSee('Invoice #2002')->assertDontSee('Invoice #2001');
        $this->board(self::DAY + ['station' => 'order3'])->assertSee('Invoice #2002')->assertDontSee('Invoice #2001');
    }

    // ───────────────────────── Paging and queries ─────────────────────────

    public function test_pagination_and_a_fixed_number_of_queries_per_page(): void
    {
        $range = ['start' => '2026-12-08', 'end' => '2026-12-09', 'per_page' => 10];

        $this->quinosSql = [];
        $first = $this->board($range);
        $first->assertSee('Page 1 of 2');
        $firstQueries = count($this->quinosSql);

        $this->quinosSql = [];
        $second = $this->board($range + ['page' => 2]);
        $second->assertSee('Page 2 of 2')->assertSee('Invoice #3001');

        // 10 bills or 7 bills: the same queries (count, page, headers, lines): no query per bill.
        $this->assertSame(4, $firstQueries);
        $this->assertCount(4, $this->quinosSql);
        foreach ($this->quinosSql as $sql) {
            $this->assertStringNotContainsString('v_order_all', $sql);
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql);
        }
    }

    // ───────────────────────── Access ─────────────────────────

    public function test_staff_without_permission_and_restricted_staff_today(): void
    {
        $this->get('/reports/order-board')->assertRedirect();      // not signed in (before any session is set)
        $this->as($this->staff([]))->get('/reports/order-board')->assertForbidden();

        // Today is not closed: restricted staff are sent to yesterday.
        $this->as($this->staff(['reports.orderBoard'], restricted: true))->get('/reports/order-board')
            ->assertRedirect('/reports/order-board?end=2026-12-09&start=2026-12-09');
    }

    // ───────────────────────── Line arrangement (pure) ─────────────────────────

    public function test_bill_lines_rules(): void
    {
        $l = fn (int $id, ?int $parent, ?int $idx, float $q, float $price = 0, float $void = 0, ?string $created = null) => (object) [
            'id' => $id, 'parent_id' => $parent, 'idx' => $idx, 'quantity' => $q, 'voidQuantity' => $void,
            'unitPrice' => $price, 'discountAmount' => 0, 'created' => $created,
        ];

        $bill = BillLines::arrange([
            $l(5, null, 3, 1, 10, 0, '2026-12-09 10:05:00'),
            $l(1, null, 0, 2, 50, 0, '2026-12-09 10:00:00'),
            $l(9, 1, 7, 2),                      // added later, still beneath item 1
            $l(2, 1, 1, 2, 5),                   // paid modifier
            $l(3, 2, 2, 2),                      // modifier of a modifier
            $l(6, 7, 4, 1),                      // cycle 6 <-> 7: kept, as orphans
            $l(7, 6, 5, 1),
            $l(8, null, null, 1, 3),             // no idx: last
            $l(4, null, 6, 1, 99, 1),            // fully voided
            $l(10, null, 8, -1, 99),             // its negative line
        ]);

        $this->assertSame([1, 2, 3, 9, 5, 6, 7, 8], array_map(fn ($r) => $r->id, $bill->rows));
        $this->assertSame([0, 1, 2, 1, 0, 1, 1, 0], array_map(fn ($r) => $r->depth, $bill->rows));
        $this->assertSame('3 items · 5 modifiers', $bill->badge());
        $this->assertSame(4.0, $bill->itemQuantity);
        $this->assertSame(1, $bill->voidedLines);
        $this->assertSame(2 * 50 + 2 * 5 + 10 + 3.0, $bill->linesSubtotal);
        $this->assertSame(1, $bill->firstOrdered->id);
        $this->assertFalse($bill->isFiltered());

        // A match on a modifier shows its whole item; nothing else.
        $filtered = BillLines::arrange([$l(1, null, 0, 1, 50), $l(2, 1, 1, 1), $l(5, null, 2, 1, 10)], [2 => true]);
        $this->assertSame([1, 2], array_map(fn ($r) => $r->id, $filtered->rows));
        $this->assertTrue($filtered->isFiltered());
        $this->assertSame('2 items · 1 modifier', $filtered->badge());

        $this->assertSame('8 items', BillLines::arrange(array_map(fn ($i) => $l($i, null, $i, 1), range(1, 8)))->badge());
    }

    // ───────────────────────── Helpers ─────────────────────────

    private function board(array $query)
    {
        return $this->as($this->staff(['reports.orderBoard']))
            ->get('/reports/order-board?' . http_build_query($query))
            ->assertOk();
    }

    private function staff(array $routes, bool $restricted = false): StaffUser
    {
        $user = StaffUser::create(['name' => 'Board', 'username' => 'b' . uniqid(), 'password' => bcrypt('x'),
            'is_active' => true, 'restrict_today_report' => $restricted]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    private function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    private function seedSales(): void
    {
        $s = Schema::connection('reports_mysql');
        $s->create('tbl_departments', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_categories', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('department_id'); });
        $s->create('tbl_items', function ($t) {
            $t->integer('id'); $t->string('name'); $t->integer('category_id');
            $t->boolean('modifier')->default(0); $t->boolean('noReport')->default(0);
        });
        $s->create('tbl_employees', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_customers', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_daily_procedures', function ($t) { $t->date('date'); $t->integer('closedBy_id')->nullable(); });
        $s->create('tbl_sales', function ($t) {
            $t->integer('id'); $t->integer('invoice_id')->nullable(); $t->dateTime('date'); $t->string('type')->nullable();
            $t->string('tableName')->nullable(); $t->boolean('closed')->default(1); $t->boolean('voidCheck')->default(0);
            foreach (['subtotal', 'discountAmount', 'serviceChargeAmount', 'tax1Amount', 'tax2Amount', 'tax3Amount',
                'roundingAmount', 'deliveryCharge', 'extraCharge', 'total'] as $money) {
                $t->float($money)->default(0);
            }
            $t->integer('closedBy_id')->nullable(); $t->integer('customer_id')->nullable();
            $t->dateTime('closedTime')->nullable(); $t->string('closedAt')->nullable();
        });
        $s->create('tbl_sales_lines', function ($t) {
            $t->integer('id'); $t->integer('sales_id'); $t->integer('type'); $t->integer('parent_id')->nullable();
            $t->integer('idx')->nullable(); $t->integer('item_id')->nullable(); $t->string('description')->nullable();
            $t->float('quantity'); $t->float('voidQuantity')->default(0); $t->float('unitPrice')->default(0);
            $t->float('discountAmount')->default(0); $t->float('amount')->default(0); $t->float('changeAmount')->default(0);
            $t->dateTime('created')->nullable(); $t->string('createdAt')->nullable(); $t->integer('employee_id')->nullable();
            $t->string('voidReason')->nullable();
        });

        $db = DB::connection('reports_mysql');
        $db->table('tbl_departments')->insert([['id' => 1, 'name' => 'FOOD'], ['id' => 2, 'name' => 'BEVERAGE'], ['id' => 3, 'name' => 'OTHER']]);
        $db->table('tbl_categories')->insert([
            ['id' => 10, 'name' => 'Pasta', 'department_id' => 1], ['id' => 11, 'name' => 'Pizza', 'department_id' => 1],
            ['id' => 12, 'name' => 'Rice', 'department_id' => 1], ['id' => 20, 'name' => 'Tea', 'department_id' => 2],
            ['id' => 30, 'name' => 'Modifier', 'department_id' => 3],
        ]);
        $db->table('tbl_items')->insert([
            ['id' => 1, 'name' => 'Aglio E Olio Salmon', 'category_id' => 10, 'modifier' => 0, 'noReport' => 0],
            ['id' => 2, 'name' => 'Chicken Pizza', 'category_id' => 11, 'modifier' => 0, 'noReport' => 0],
            ['id' => 3, 'name' => 'Iced Tea', 'category_id' => 20, 'modifier' => 0, 'noReport' => 0],
            ['id' => 4, 'name' => 'Bolognese', 'category_id' => 10, 'modifier' => 0, 'noReport' => 0],
            ['id' => 5, 'name' => 'Gelato', 'category_id' => 20, 'modifier' => 0, 'noReport' => 0],
            ['id' => 6, 'name' => 'Nasi Goreng', 'category_id' => 12, 'modifier' => 0, 'noReport' => 0],
            ['id' => 7, 'name' => 'Hot Tea', 'category_id' => 20, 'modifier' => 0, 'noReport' => 0],
            ['id' => 50, 'name' => '~ Spaghetti', 'category_id' => 30, 'modifier' => 1, 'noReport' => 1],
            ['id' => 51, 'name' => '- Pedas', 'category_id' => 30, 'modifier' => 1, 'noReport' => 0],
            ['id' => 52, 'name' => 'Extra Chicken Sausage', 'category_id' => 30, 'modifier' => 1, 'noReport' => 0],
            ['id' => 53, 'name' => '~ Jangan Pake Gula', 'category_id' => 30, 'modifier' => 1, 'noReport' => 1],
            ['id' => 54, 'name' => 'G. Choco', 'category_id' => 30, 'modifier' => 1, 'noReport' => 1],
        ]);
        $db->table('tbl_employees')->insert([['id' => 1, 'name' => 'Leo'], ['id' => 2, 'name' => 'Reza']]);
        $db->table('tbl_customers')->insert([['id' => 1, 'name' => 'Pak Budi']]);

        $bill = fn (int $id, ?int $invoice, array $money, array $extra = []) => $extra + $money + [
            'id' => $id, 'invoice_id' => $invoice, 'date' => '2026-12-09 12:00:00', 'type' => 'DINE IN', 'tableName' => 'Hall 3',
            'closed' => 1, 'voidCheck' => 0, 'closedBy_id' => 2, 'closedTime' => '2026-12-09 13:00:00', 'closedAt' => 'cashier1',
        ];
        foreach ([
            $bill(1, 2001, ['subtotal' => 115000, 'serviceChargeAmount' => 5750, 'tax1Amount' => 11500, 'total' => 132250]),
            $bill(2, 2002, ['subtotal' => 375000, 'discountAmount' => 18750, 'serviceChargeAmount' => 17812.5, 'tax1Amount' => 35625,
                'roundingAmount' => 12.5, 'total' => 409700], ['tableName' => 'Balkon A06', 'customer_id' => 1, 'date' => '2026-12-09 12:30:00']),
            $bill(3, 2003, ['subtotal' => 110000, 'tax1Amount' => 11000, 'total' => 121000], ['date' => '2026-12-09 11:00:00']),
            $bill(4, null, ['total' => 0], ['date' => '2026-12-09 10:00:00']),
            $bill(5, null, ['total' => 0], ['date' => '2026-12-09 09:00:00']),
            $bill(6, 2005, ['subtotal' => 50000, 'total' => 50000], ['voidCheck' => 1]),
            $bill(7, 2006, ['subtotal' => 50000, 'total' => 50000], ['closed' => 0]),
        ] as $row) {
            $db->table('tbl_sales')->insert($row);
        }

        $line = fn (int $id, int $sales, int $idx, ?int $item, string $desc, float $q, float $price, array $extra = []) => $extra + [
            'id' => $id, 'sales_id' => $sales, 'type' => 1, 'parent_id' => null, 'idx' => $idx, 'item_id' => $item,
            'description' => $desc, 'quantity' => $q, 'voidQuantity' => 0, 'unitPrice' => $price, 'discountAmount' => 0,
            'amount' => 0, 'changeAmount' => 0, 'created' => '2026-12-09 12:05:00', 'createdAt' => 'order1', 'employee_id' => 1, 'voidReason' => null,
        ];
        foreach ([
            // 2001: two items, no modifiers.
            $line(1, 1, 0, 6, 'Nasi Goreng', 2, 50000),
            $line(2, 1, 1, 7, 'Hot Tea', 1, 15000),
            $line(3, 1, 2, null, 'CASH', 1, 0, ['type' => 3, 'amount' => 132250]),
            // 2002: free (noReport) and paid modifiers, 5 % discount, service, tax, rounding, cash with change.
            $line(10, 2, 0, 1, 'Aglio E Olio Salmon', 3, 80000, ['discountAmount' => 12000, 'createdAt' => 'order3']),
            $line(11, 2, 1, 50, '~ Spaghetti', 3, 0, ['parent_id' => 10]),
            $line(12, 2, 2, 51, '- Pedas', 3, 0, ['parent_id' => 10]),
            $line(13, 2, 3, 2, 'Chicken Pizza', 1, 100000, ['discountAmount' => 5000]),
            $line(14, 2, 4, 52, 'Extra Chicken Sausage', 1, 15000, ['parent_id' => 13, 'discountAmount' => 750]),
            $line(15, 2, 5, 3, 'Iced Tea', 1, 20000, ['discountAmount' => 1000]),
            $line(16, 2, 6, 53, '~ Jangan Pake Gula', 1, 0, ['parent_id' => 15]),
            $line(17, 2, 7, null, 'Disc 5% All item', 1, 0, ['type' => 2, 'amount' => 18750]),
            $line(18, 2, 8, null, 'CASH', 1, 0, ['type' => 3, 'amount' => 500000, 'changeAmount' => 90300]),
            // 2003: nested modifier, orphan modifier, item missing from the master, full and partial voids.
            $line(30, 3, 0, 4, 'Bolognese', 1, 70000),
            $line(31, 3, 1, 50, '~ Spaghetti', 1, 0, ['parent_id' => 30]),
            $line(32, 3, 2, 54, 'G. Choco', 1, 0, ['parent_id' => 31]),
            $line(33, 3, 3, 51, '~ Extra Pedas', 1, 0, ['parent_id' => 999]),
            $line(34, 3, 4, 888, 'Old Menu Item', 1, 25000),
            $line(35, 3, 5, 5, 'Gelato', 1, 30000, ['voidQuantity' => 1]),
            $line(36, 3, 6, 5, 'Gelato', -1, 30000, ['voidReason' => 'SOLD OUT']),
            $line(37, 3, 7, 7, 'Hot Tea', 2, 15000, ['voidQuantity' => 1]),
            // Bills without an invoice number, a voided check and an open bill.
            $line(40, 4, 0, 6, 'Staff Meal', 1, 0),
            $line(41, 5, 0, 7, 'Staff Tea', 1, 0),
            $line(50, 6, 0, 6, 'Nasi Goreng', 1, 50000),
            $line(60, 7, 0, 6, 'Nasi Goreng', 1, 50000),
        ] as $row) {
            $db->table('tbl_sales_lines')->insert($row);
        }

        // Twelve plain bills the day before, for paging (17 bills over the two days).
        foreach (range(1, 12) as $n) {
            $db->table('tbl_sales')->insert($bill(100 + $n, 3000 + $n, ['subtotal' => 15000, 'total' => 15000],
                ['date' => sprintf('2026-12-08 %02d:00:00', 8 + $n)]));
            $db->table('tbl_sales_lines')->insert($line(1000 + $n, 100 + $n, 0, 7, 'Hot Tea', 1, 15000));
        }

        // 2026-12-07. 2007: partial voids of an item and its paid modifier (original lines keep voidQuantity,
        // negative lines carry voidReason), a voided item whose free modifier was not voided, delivery and
        // extra charges, and payment / discount lines that carry an item id and a price.
        // Recorded: 115 000 - 5 000 + 11 000 tax + 10 000 delivery + 2 500 extra = 133 500 (cash 200 000, change 66 500).
        // 2008: a recorded Rp 0 invoice whose only line is a "no report" item.
        $db->table('tbl_items')->insert(['id' => 60, 'name' => 'Take Away Food', 'category_id' => 30, 'modifier' => 0, 'noReport' => 1]);
        $db->table('tbl_sales')->insert($bill(8, 2007, ['subtotal' => 115000, 'discountAmount' => 5000, 'tax1Amount' => 11000,
            'deliveryCharge' => 10000, 'extraCharge' => 2500, 'total' => 133500], ['date' => '2026-12-07 15:00:00', 'type' => 'DELIVERY']));
        $db->table('tbl_sales')->insert($bill(9, 2008, ['total' => 0], ['date' => '2026-12-07 14:00:00', 'type' => 'TAKE AWAY']));
        foreach ([
            $line(70, 8, 0, 2, 'Chicken Pizza', 2, 100000, ['voidQuantity' => 1, 'discountAmount' => 5000]),
            $line(71, 8, 1, 52, 'Extra Chicken Sausage', 2, 15000, ['parent_id' => 70, 'voidQuantity' => 1]),
            $line(72, 8, 2, 2, 'Chicken Pizza', -1, 100000, ['voidReason' => 'GUEST CHANGED']),
            $line(73, 8, 3, 52, 'Extra Chicken Sausage', -1, 15000, ['parent_id' => 72, 'voidReason' => 'GUEST CHANGED']),
            $line(74, 8, 4, 3, 'Iced Tea', 1, 20000, ['voidQuantity' => 1]),
            $line(75, 8, 5, 53, '~ Jangan Pake Gula', 1, 0, ['parent_id' => 74]),
            $line(76, 8, 6, 3, 'CASH', 1, 20000, ['type' => 3, 'amount' => 200000, 'changeAmount' => 66500]),
            $line(77, 8, 7, 2, 'Disc Member', 1, 100000, ['type' => 2, 'amount' => 5000]),
            $line(80, 9, 0, 60, 'Take Away Food', 1, 0),
        ] as $row) {
            $db->table('tbl_sales_lines')->insert($row);
        }
    }
}
