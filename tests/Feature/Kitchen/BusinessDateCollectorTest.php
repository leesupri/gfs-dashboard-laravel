<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\BillHistory;
use App\Models\Kitchen\BillSnapshot;
use App\Services\Kitchen\Support\KitchenSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\KitchenQuinosFixture;
use Tests\TestCase;

/**
 * Phase 6C.1A, Part 3: the collector records the Quinos business date of each bill (DATE(tbl_sales.date), the field the
 * portal's sales reports group by) separately from every other time, never infers one, and keeps every later change in
 * the bill history with when it was observed (phase6c1a-implementation.md, section 3).
 */
class BusinessDateCollectorTest extends TestCase
{
    use KitchenQuinosFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen('2026-12-20 23:50:00');
        $this->standardConfig();
        $this->collect();
    }

    private function snapshot(int $bill): BillSnapshot
    {
        return BillSnapshot::query()->where('quinos_sales_id', $bill)->firstOrFail();
    }

    private function history(int $bill): array
    {
        return BillHistory::query()->where('bill_snapshot_id', $this->snapshot($bill)->id)->where('field', 'source_business_date')->orderBy('id')
            ->get(['old_value', 'new_value'])->map(fn ($h) => [$h->old_value, $h->new_value])->all();
    }

    public function test_the_business_date_is_stored_apart_from_the_bill_times(): void
    {
        // Opened 23:50 on the 20th; Quinos's business date is the 20th. The time part of tbl_sales.date is not kept.
        $this->bill(6001, 'HALL A1', ['date' => '2026-12-20 00:00:00']);
        $this->collect();
        $b = $this->snapshot(6001);
        $this->assertSame('2026-12-20', substr((string) $b->source_business_date, 0, 10));
        $this->assertSame(Carbon::now()->format('Y-m-d H:i:s'), substr((string) $b->business_date_seen_at, 0, 19), 'recorded with when it was learnt');
        $this->assertNotNull($b->source_opened_at, 'the creation time stays its own field');
        $this->assertSame([], $this->history(6001), 'first evidence is not a change');
    }

    public function test_a_bill_after_midnight_keeps_the_business_date_quinos_gives_it(): void
    {
        // Created at 00:20 on the 21st, still on the 20th's business day in Quinos: the portal never derives the date from a time.
        $this->tick(30 * 60);
        $this->bill(6002, 'HALL A2', ['created' => '2026-12-21 00:20:00', 'date' => '2026-12-20 00:00:00']);
        $this->collect();
        $this->assertSame('2026-12-20', substr((string) $this->snapshot(6002)->source_business_date, 0, 10));
    }

    public function test_a_missing_or_invalid_date_stays_unknown_and_is_never_inferred(): void
    {
        $this->bill(6003, 'HALL A3', ['date' => null]);
        $this->bill(6004, 'HALL A4', ['date' => '0000-00-00 00:00:00']);
        $this->collect();
        foreach ([6003, 6004] as $id) {
            $this->assertNull($this->snapshot($id)->source_business_date, "bill {$id}");
            $this->assertNull($this->snapshot($id)->business_date_seen_at, "bill {$id}");
        }

        // Quinos fills it in later: first evidence (no history), with when it was learnt.
        $this->updateBill(6003, ['date' => '2026-12-20 00:00:00']);
        $this->collect();
        $this->assertSame('2026-12-20', substr((string) $this->snapshot(6003)->source_business_date, 0, 10));
        $this->assertNotNull($this->snapshot(6003)->business_date_seen_at);
        $this->assertSame([], $this->history(6003));
    }

    public function test_every_later_change_is_kept_in_the_bill_history(): void
    {
        $this->bill(6005, 'HALL B1', ['date' => '2026-12-20 00:00:00']);
        $this->collect();
        $seen = (string) $this->snapshot(6005)->business_date_seen_at;

        $this->updateBill(6005, ['date' => '2026-12-21 00:00:00']);      // moved to the next business day (end-of-day processing)
        $this->collect();
        $this->updateBill(6005, ['date' => null]);                       // cleared
        $this->collect();
        $this->updateBill(6005, ['date' => '2026-12-21 00:00:00']);      // and set again: a change, not first evidence
        $this->collect();

        $this->assertSame([['2026-12-20', '2026-12-21'], ['2026-12-21', null], [null, '2026-12-21']], $this->history(6005));
        $this->assertSame('2026-12-21', substr((string) $this->snapshot(6005)->source_business_date, 0, 10));
        $this->assertSame($seen, (string) $this->snapshot(6005)->business_date_seen_at, 'the first evidence time is kept');
    }

    public function test_an_unchanged_date_is_not_a_change(): void
    {
        $this->bill(6006, 'HALL B2', ['date' => '2026-12-20 00:00:00']);
        $this->collect();
        $this->updateBill(6006, ['pax' => 4]);
        $this->collect();
        $this->assertSame([], $this->history(6006));
        $this->assertSame('2026-12-20', substr((string) $this->snapshot(6006)->source_business_date, 0, 10));
    }

    public function test_the_migrations_roll_back_safely_and_the_collector_works_without_the_column(): void
    {
        $this->bill(6007, 'HALL C1', ['date' => '2026-12-20 00:00:00']);
        $this->collect();
        try {
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 5, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6C.2F routing-responsibility migration is newer still (no rules use it here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while business dates are recorded');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused: bills record their Quinos business date', $e->getMessage());
        }
        $this->assertTrue(Schema::connection('mysql')->hasColumn('kitchen_bill_snapshots', 'source_business_date'));
        $this->assertLessThanOrEqual(64, strlen('kitchen_bill_snapshots_business_date_index'));

        // Emptied, it rolls back; until it is applied again the collector simply does not record the date (as before 6C.1A).
        DB::connection('mysql')->table('kitchen_bill_snapshots')->update(['source_business_date' => null, 'business_date_seen_at' => null]);
        // The refused rollback above already rolled back the newer index migration (indexes only, no data), so one step remains.
        $this->assertFalse(Schema::connection('mysql')->hasIndex('kitchen_work_items', 'kitchen_work_items_ready_at_index'));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 1, '--force' => true]));
        KitchenSchema::flush();
        $this->assertFalse(Schema::connection('mysql')->hasColumn('kitchen_bill_snapshots', 'source_business_date'));
        $this->assertFalse(KitchenSchema::hasBusinessDate());
        $this->updateBill(6007, ['date' => '2026-12-21 00:00:00', 'pax' => 3]);
        $this->bill(6008, 'HALL C2');
        $this->collect();
        $this->assertSame(3, (int) $this->snapshot(6007)->pax);
        $this->snapshot(6008);

        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]));
        KitchenSchema::flush();
        $this->assertTrue(KitchenSchema::hasBusinessDate());
        foreach (['acknowledged_at', 'prep_started_at', 'first_ready_at', 'ready_at'] as $column) {
            $name = "kitchen_work_items_{$column}_index";
            $this->assertTrue(Schema::connection('mysql')->hasIndex('kitchen_work_items', $name), $name);
            $this->assertLessThanOrEqual(64, strlen($name));
        }
    }
}
