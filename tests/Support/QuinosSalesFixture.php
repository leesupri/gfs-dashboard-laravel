<?php

namespace Tests\Support;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A SQLite stand-in of the Quinos tables with hand-checked bills, shared by the Sales,
 * Summary Sales and Dashboard tests.
 *
 * The bills follow the recorded Quinos semantics checked on the local copy:
 * total = subtotal - discount + service + tax + rounding; item prices exclude
 * service and tax; a void is the original line's voidQuantity plus a negative
 * line; a payment is a type-3 line of the bill and pays amount - change; a voided
 * payment (voidPayment = 1) pays nothing. Every figure asserted below is worked out
 * by hand from these rows.
 *
 * 2026-12-09 (today is 2026-12-10):
 *   #3001 HALL A1   cash, change given; discount, service, tax, rounding; partial void;
 *                   paid modifier and a free (noReport) modifier
 *   #3002 Balkon B2 split cash + QRIS
 *   #3003 VIP 1     EDC, plus a cash payment that was voided
 *   #3004 HALL A2   QRIS
 *   no invoice      duty meal (no-sales payment method)
 *   #3005           voided check
 *   #3006           complimentary, Rp 0
 *   #3007           still open
 * #2999 on 2026-12-08 and #2990 on 2026-11-30 are outside the day.
 *
 * The voided payment of #3003 and the payment of the void check #3005 keep their
 * payment method here, which Quinos itself clears (it voids a void check's payments
 * too): the worst case, so the explicit voidPayment / voidCheck conditions are tested.
 *
 * 2026-12-10 (today, not closed): the worked example of the acceptance prompt and the
 * two kinds of difference found in the recorded data.
 *   #3008 VIP 2     bill 500 000: cash received 300 000 with 50 000 change, debit
 *                   250 000; an earlier debit of 500 000 voided (method cleared, as Quinos does)
 *   #3009 HALL A3   bill 391 000, cash 400 000 and no change recorded: overpaid 9 000
 *   #3010 HALL A4   bill 93 000, debit 92 997: outstanding 3
 */
trait QuinosSalesFixture
{
    protected function staff(array $routes, bool $restricted = false): StaffUser
    {
        $user = StaffUser::create(['name' => 'Sales', 'username' => 's' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true,
            'restrict_today_report' => $restricted]);
        foreach ($routes as $r) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $r, 'can_view' => true]);
        }

        return $user;
    }

    protected function as(StaffUser $user): static
    {
        return $this->withSession(['staff_user_id' => $user->id]);
    }

    protected function bill(int $id, ?int $invoice, string $date, array $money, array $extra = []): array
    {
        return $extra + $money + [
            'id' => $id, 'invoice_id' => $invoice, 'date' => $date, 'dateIndex' => (int) substr(str_replace('-', '', $date), 0, 6),
            'type' => 'DINE IN', 'tableName' => 'HALL A1', 'pax' => 1, 'closed' => 1, 'voidCheck' => 0,
            'subtotal' => 0, 'discountAmount' => 0, 'serviceChargeAmount' => 0, 'tax1Amount' => 0, 'tax2Amount' => 0, 'tax3Amount' => 0,
            'roundingAmount' => 0, 'deliveryCharge' => 0, 'extraCharge' => 0, 'total' => 0,
            'closedBy_id' => 2, 'cashierName' => 'Reza', 'shiftNo' => 2, 'shiftName' => 'Sore',
            'closedTime' => $date, 'voidReason' => null, 'printCount' => 1,
        ];
    }

    protected function line(int $id, int $sales, int $type, ?int $item, string $desc, float $q, float $price, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'sales_id' => $sales, 'type' => $type, 'parent_id' => null, 'item_id' => $item, 'description' => $desc,
            'quantity' => $q, 'voidQuantity' => 0, 'unitPrice' => $price, 'unitCost' => 0, 'discountAmount' => 0,
            'amount' => 0, 'changeAmount' => 0, 'created' => '2026-12-09 12:05:00', 'employee_id' => 1,
            'paymentMethod_id' => null, 'discount_id' => null, 'voidPayment' => 0, 'voidEmployee' => null,
            'paymentMethodName' => null, 'remark' => null, 'voidReason' => null,
        ];
    }

    protected function seedQuinos(): void
    {
        $s = Schema::connection('reports_mysql');
        $s->create('tbl_departments', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_categories', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('department_id'); });
        $s->create('tbl_items', function ($t) { $t->integer('id'); $t->string('code')->nullable(); $t->integer('category_id'); $t->boolean('noReport')->default(0); $t->boolean('modifier')->default(0); $t->string('uom')->nullable(); });
        $s->create('tbl_employees', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_customers', function ($t) { $t->integer('id'); $t->string('name'); });
        $s->create('tbl_invoices', function ($t) { $t->integer('id'); });
        $s->create('tbl_discounts', function ($t) { $t->integer('id'); });
        $s->create('tbl_payment_methods', function ($t) { $t->integer('id'); $t->string('name'); $t->string('type'); $t->boolean('noSales')->default(0); });
        $s->create('tbl_tables', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('section_id')->nullable(); });
        $s->create('tbl_sections', function ($t) { $t->integer('id'); $t->string('name'); $t->integer('position'); });
        $s->create('tbl_daily_procedures', function ($t) { $t->date('date'); $t->integer('closedBy_id')->nullable(); });
        $s->create('tbl_ar_payments', function ($t) {
            $t->integer('id'); $t->integer('sales_id')->nullable(); $t->dateTime('date'); $t->double('amount');
            foreach (['paymentDescription', 'paymentRemark', 'tableName', 'customerName'] as $c) { $t->string($c)->nullable(); }
            $t->integer('invoiceId')->nullable();
        });
        $s->create('tbl_sales', function ($t) {
            $t->integer('id'); $t->integer('invoice_id')->nullable(); $t->dateTime('date'); $t->bigInteger('dateIndex')->nullable();
            $t->string('type')->nullable(); $t->string('tableName')->nullable(); $t->integer('pax')->default(0);
            $t->boolean('closed')->default(1); $t->boolean('voidCheck')->default(0);
            foreach (['subtotal', 'discountAmount', 'serviceChargeAmount', 'tax1Amount', 'tax2Amount', 'tax3Amount',
                'roundingAmount', 'deliveryCharge', 'extraCharge', 'total'] as $money) {
                $t->double($money)->default(0);
            }
            $t->integer('closedBy_id')->nullable(); $t->integer('customer_id')->nullable(); $t->string('cashierName')->nullable();
            $t->integer('shiftNo')->nullable(); $t->string('shiftName')->nullable(); $t->string('customerName')->nullable();
            $t->string('memberName')->nullable(); $t->dateTime('closedTime')->nullable(); $t->dateTime('created')->nullable();
            $t->string('voidReason')->nullable(); $t->integer('printCount')->default(0);
        });
        $s->create('tbl_sales_lines', function ($t) {
            $t->integer('id'); $t->integer('sales_id'); $t->integer('type'); $t->integer('parent_id')->nullable();
            $t->integer('item_id')->nullable(); $t->string('description')->nullable();
            $t->double('quantity'); $t->double('voidQuantity')->default(0); $t->double('unitPrice')->default(0); $t->double('unitCost')->default(0);
            $t->double('discountAmount')->default(0); $t->double('amount')->default(0); $t->double('changeAmount')->default(0);
            $t->dateTime('created')->nullable(); $t->integer('employee_id')->nullable(); $t->integer('paymentMethod_id')->nullable();
            $t->integer('discount_id')->nullable(); $t->boolean('voidPayment')->default(0); $t->string('voidEmployee')->nullable();
            $t->string('paymentMethodName')->nullable(); $t->string('remark')->nullable(); $t->string('voidReason')->nullable();
        });

        $db = DB::connection('reports_mysql');
        $db->table('tbl_departments')->insert([['id' => 1, 'name' => 'FOOD'], ['id' => 2, 'name' => 'BEVERAGE'], ['id' => 3, 'name' => 'OTHER']]);
        $db->table('tbl_categories')->insert([['id' => 10, 'name' => 'Main', 'department_id' => 1], ['id' => 20, 'name' => 'Drinks', 'department_id' => 2],
            ['id' => 30, 'name' => 'Modifier', 'department_id' => 3]]);
        // 52 and 53 are modifiers (paid "Extra Cheese", free "~ No Sugar"), as Quinos flags them.
        foreach ([[1, 'AG1', 10, 0, 0], [2, 'PZ1', 10, 0, 0], [3, 'IT1', 20, 0, 0], [6, 'NG1', 10, 0, 0], [7, 'HT1', 20, 0, 0], [52, null, 30, 0, 1], [53, null, 30, 1, 1]] as [$id, $code, $cat, $noReport, $modifier]) {
            $db->table('tbl_items')->insert(['id' => $id, 'code' => $code, 'category_id' => $cat, 'noReport' => $noReport, 'modifier' => $modifier]);
        }
        $db->table('tbl_employees')->insert([['id' => 1, 'name' => 'Leo'], ['id' => 2, 'name' => 'Reza']]);
        foreach ([3001, 3002, 3003, 3004, 3005, 3006, 3007, 3008, 3009, 3010, 2999, 2990] as $inv) {
            $db->table('tbl_invoices')->insert(['id' => $inv]);
        }
        $db->table('tbl_discounts')->insert([['id' => 1], ['id' => 2]]);
        foreach ([[1, 'CASH', 'CASH', 0], [2, 'QRIS', 'CARD', 0], [3, 'DEBIT', 'CARD', 0], [4, 'Duty Meal', 'OTHER', 1], [5, 'Compliment', 'OTHER', 1]] as [$id, $name, $type, $noSales]) {
            $db->table('tbl_payment_methods')->insert(['id' => $id, 'name' => $name, 'type' => $type, 'noSales' => $noSales]);
        }
        $db->table('tbl_sections')->insert([['id' => 1, 'name' => 'HALL', 'position' => 1], ['id' => 2, 'name' => 'BALKON', 'position' => 2]]);
        $db->table('tbl_tables')->insert([['id' => 1, 'name' => 'HALL A1', 'section_id' => 1], ['id' => 2, 'name' => 'HALL A2', 'section_id' => 1],
            ['id' => 3, 'name' => 'Balkon B2', 'section_id' => 2]]);

        $day = '2026-12-09';
        foreach ([
            $this->bill(1, 3001, "$day 12:00:00", ['subtotal' => 120000, 'discountAmount' => 10000, 'serviceChargeAmount' => 5500,
                'tax1Amount' => 11550, 'roundingAmount' => -50, 'total' => 127000], ['pax' => 2, 'shiftNo' => 1, 'shiftName' => 'Pagi']),
            $this->bill(2, 3002, "$day 13:00:00", ['subtotal' => 100000, 'tax1Amount' => 10000, 'total' => 110000],
                ['type' => 'TAKE AWAY', 'tableName' => 'Balkon B2', 'closedBy_id' => 1, 'cashierName' => 'Leo']),
            $this->bill(3, 3003, "$day 14:00:00", ['subtotal' => 160000, 'tax1Amount' => 16000, 'total' => 176000],
                ['tableName' => 'VIP 1', 'pax' => 4, 'closedBy_id' => 1, 'cashierName' => 'Leo']),
            $this->bill(4, 3004, "$day 15:00:00", ['subtotal' => 40000, 'total' => 40000], ['tableName' => 'HALL A2', 'pax' => 2]),
            $this->bill(5, null, "$day 08:00:00", ['subtotal' => 50000, 'total' => 50000], ['tableName' => null]),
            $this->bill(6, 3005, "$day 16:00:00", ['subtotal' => 30000, 'total' => 30000], ['voidCheck' => 1, 'voidReason' => 'Customer cancel']),
            $this->bill(7, 3006, "$day 17:00:00", ['subtotal' => 20000, 'discountAmount' => 20000, 'total' => 0], ['tableName' => '']),
            $this->bill(8, 3007, "$day 18:00:00", ['subtotal' => 25000, 'total' => 25000], ['closed' => 0]),
            $this->bill(9, 2999, '2026-12-08 12:00:00', ['subtotal' => 99000, 'total' => 99000]),
            $this->bill(10, 2990, '2026-11-30 12:00:00', ['subtotal' => 77000, 'total' => 77000]),
            $this->bill(11, 3008, '2026-12-10 09:00:00', ['subtotal' => 500000, 'total' => 500000], ['tableName' => 'VIP 2', 'closedBy_id' => 1, 'cashierName' => 'Leo']),
            $this->bill(12, 3009, '2026-12-10 09:30:00', ['subtotal' => 391000, 'total' => 391000], ['tableName' => 'HALL A3']),
            $this->bill(13, 3010, '2026-12-10 09:45:00', ['subtotal' => 93000, 'total' => 93000], ['tableName' => 'HALL A4']),
        ] as $row) {
            $db->table('tbl_sales')->insert($row);
        }

        $pay = fn (int $id, int $sales, int $method, string $desc, float $amount, array $extra = []) =>
            $this->line($id, $sales, 3, null, $desc, 0, 0, $extra + ['paymentMethod_id' => $method, 'amount' => $amount]);
        foreach ([
            // #3001: 2 x Nasi Goreng (line discount 10 000), Hot Tea 2 ordered 1 voided, paid and free modifiers.
            $this->line(1, 1, 1, 6, 'Nasi Goreng', 2, 50000, ['unitCost' => 20000, 'discountAmount' => 10000]),
            $this->line(2, 1, 1, 7, 'Hot Tea', 2, 15000, ['unitCost' => 3000, 'voidQuantity' => 1]),
            $this->line(3, 1, 1, 7, 'Hot Tea', -1, 15000, ['voidReason' => 'Wrong order']),
            $this->line(4, 1, 1, 52, 'Extra Cheese', 1, 5000, ['unitCost' => 1000, 'parent_id' => 1]),
            $this->line(5, 1, 1, 53, '~ No Sugar', 1, 0, ['parent_id' => 2]),
            $this->line(6, 1, 2, null, 'Disc 10%', 0, 0, ['amount' => 10000, 'discount_id' => 1]),
            $pay(7, 1, 1, 'CASH', 130000, ['changeAmount' => 3000, 'employee_id' => 2]),
            // #3002: split cash + QRIS.
            $this->line(8, 2, 1, 2, 'Chicken Pizza', 1, 100000, ['unitCost' => 30000]),
            $pay(9, 2, 1, 'CASH', 50000),
            $pay(10, 2, 2, 'QRIS BCA', 60000),
            // #3003: EDC, after a cash payment that was voided.
            $this->line(11, 3, 1, 1, 'Aglio E Olio', 2, 80000, ['unitCost' => 25000]),
            $pay(12, 3, 3, 'BCA Debit', 176000),
            $pay(13, 3, 1, 'CASH', 176000, ['voidPayment' => 1, 'voidEmployee' => 'Leo', 'created' => '2026-12-09 14:05:00']),
            // #3004: QRIS.
            $this->line(14, 4, 1, 3, 'Iced Tea', 2, 20000, ['unitCost' => 5000]),
            $pay(15, 4, 2, 'QRIS BCA', 40000),
            // Duty meal: no invoice, paid with a no-sales method.
            $this->line(16, 5, 1, 6, 'Nasi Goreng', 1, 50000, ['unitCost' => 20000]),
            $pay(17, 5, 4, 'Duty Meal', 50000, ['employee_id' => 2]),
            // #3005: voided check.
            $this->line(18, 6, 1, 2, 'Chicken Pizza', 1, 30000),
            $pay(19, 6, 1, 'CASH', 30000, ['employee_id' => 2]),
            // #3006: compliment, Rp 0.
            $this->line(20, 7, 1, 3, 'Iced Tea', 1, 20000, ['unitCost' => 5000, 'discountAmount' => 20000]),
            $this->line(21, 7, 2, null, 'Compliment 100%', 0, 0, ['amount' => 20000, 'discount_id' => 2]),
            $pay(22, 7, 5, 'Compliment', 0, ['employee_id' => 2]),
            // #3007 open; #2999 and #2990 outside the day.
            $this->line(23, 8, 1, 3, 'Iced Tea', 1, 25000),
            $pay(24, 9, 1, 'CASH', 99000, ['created' => '2026-12-08 12:05:00']),
            $pay(25, 10, 1, 'CASH', 77000, ['created' => '2026-11-30 12:05:00']),
            // 2026-12-10. #3008: a 500 000 debit voided (Quinos clears the method), then cash + debit.
            $this->line(26, 11, 1, 1, 'Aglio E Olio', 5, 100000, ['created' => '2026-12-10 08:50:00']),
            $this->line(27, 11, 3, null, 'BCA Debit', 0, 0, ['amount' => 500000, 'voidPayment' => 1, 'voidEmployee' => 'Leo', 'created' => '2026-12-10 08:55:00']),
            $pay(28, 11, 1, 'CASH', 300000, ['changeAmount' => 50000, 'created' => '2026-12-10 08:58:00']),
            $pay(29, 11, 3, 'BCA Debit', 250000, ['created' => '2026-12-10 08:59:00']),
            // #3009 overpaid (change not recorded), #3010 short by 3.
            $pay(30, 12, 1, 'CASH', 400000, ['created' => '2026-12-10 09:30:00']),
            $pay(31, 13, 3, 'BCA Debit', 92997, ['created' => '2026-12-10 09:45:00']),
        ] as $row) {
            $db->table('tbl_sales_lines')->insert($row);
        }
    }
}
