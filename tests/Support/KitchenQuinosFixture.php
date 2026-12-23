<?php

namespace Tests\Support;

use App\Models\Kitchen\CollectorRun;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Collector\KitchenCollector;
use App\Services\Kitchen\Collector\Sleeper;
use App\Services\Kitchen\Simulation\SyntheticQuinosSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Synthetic Quinos for the kitchen collector tests: the tables and columns the collector reads,
 * modelled on the local copy (docs/kitchen-operations/quinos-integration.md), in an in-memory
 * SQLite "reports_mysql". The application database is another in-memory SQLite with the kitchen
 * migrations applied. Columns that must never be read (tbl_items.image, tbl_employees.pin and
 * cards) exist, so a query naming them would succeed here and the explicit-column guard is what
 * stops it.
 *
 * Time is frozen with Carbon::setTestNow(); tick() moves it forward between cycles.
 */
trait KitchenQuinosFixture
{
    use IsolatedReportDatabases;

    protected function setUpKitchen(string $now = '2026-12-20 12:00:00'): void
    {
        $this->isolateDatabases();
        config(['kitchen.app_connection' => 'mysql', 'kitchen.collector.source_connection' => 'reports_mysql']);
        Artisan::call('migrate', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--force' => true]);
        \App\Services\Kitchen\Support\KitchenSchema::flush();
        $this->createQuinosTables();
        Carbon::setTestNow($now);
        $this->app->instance(Sleeper::class, new class implements Sleeper {
            public array $slept = [];

            public function sleep(int $seconds): void
            {
                $this->slept[] = $seconds;
                Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
            }
        });
    }

    /**
     * Before a rollback test of an OLDER kitchen migration: the Phase 6C.1A migration is the newest and refuses to roll back
     * while business dates are recorded, so they are cleared first; it then rolls back cleanly and the older migration's
     * own guard is what refuses. The schema cache is flushed (the column may be gone afterwards).
     */
    protected function clearBusinessDates(): void
    {
        DB::connection('mysql')->table('kitchen_bill_snapshots')->update(['source_business_date' => null, 'business_date_seen_at' => null]);
        \App\Services\Kitchen\Support\KitchenSchema::flush();
        $this->beforeApplicationDestroyed(fn () => \App\Services\Kitchen\Support\KitchenSchema::flush());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function quinos(): \Illuminate\Database\Connection
    {
        return DB::connection('reports_mysql');
    }

    protected function createQuinosTables(): void
    {
        SyntheticQuinosSchema::create(Schema::connection('reports_mysql'));

        $this->quinos()->table('tbl_employees')->insert(['id' => 7, 'name' => 'Reza', 'pin' => '1234', 'loginCard' => 'CARD']);
    }

    // ── Fixture rows ─────────────────────────────────────────────────────────────────

    protected function printer(int $id, string $name, bool $kds = true, bool $active = true): void
    {
        $this->quinos()->table('tbl_printers')->updateOrInsert(['id' => $id],
            ['name' => $name, 'kitchenDisplay' => (int) $kds, 'active' => (int) $active]);
    }

    /** @param list<int> $printers item Printer 1..n */
    protected function item(int $id, string $name, array $printers = [1], bool $modifier = false): void
    {
        $row = ['name' => $name, 'active' => 1, 'sales' => 1, 'modifier' => (int) $modifier, 'image' => 'IMAGE-BYTES'];
        foreach (range(1, 6) as $i) {
            $row["printer{$i}_id"] = $printers[$i - 1] ?? null;
        }
        $this->quinos()->table('tbl_items')->updateOrInsert(['id' => $id], $row);
    }

    protected function terminal(int $id, string $name): void
    {
        $this->quinos()->table('tbl_stations')->updateOrInsert(['id' => $id], ['name' => $name, 'printer1_id' => 1]);
    }

    protected function bill(int $id, string $table = 'HALL A1', array $extra = []): void
    {
        $this->quinos()->table('tbl_sales')->updateOrInsert(['id' => $id], $extra + [
            'tableName' => $table, 'type' => 'DINE IN', 'pax' => 2, 'created' => Carbon::now()->format('Y-m-d H:i:s'),
            'createdAt' => 'POS-1', 'closed' => 0, 'version' => 1, 'date' => Carbon::now()->format('Y-m-d') . ' 00:00:00',
        ]);
    }

    /** Change a bill row as Quinos does (Hibernate version + 1). */
    protected function updateBill(int $id, array $values): void
    {
        $version = (int) $this->quinos()->table('tbl_sales')->where('id', $id)->value('version');
        $this->quinos()->table('tbl_sales')->where('id', $id)->update($values + ['version' => $version + 1]);
    }

    protected function salesLine(int $id, int $bill, int $item, string $description, float $qty = 1, array $extra = []): void
    {
        $this->quinos()->table('tbl_sales_lines')->insert($extra + [
            'id' => $id, 'sales_id' => $bill, 'item_id' => $item, 'type' => 1, 'quantity' => $qty, 'description' => $description,
            'created' => Carbon::now()->format('Y-m-d H:i:s'), 'createdAt' => 'POS-1', 'employee_id' => 7,
        ]);
    }

    protected function kitchenOrder(int $id, int $bill, string $station = 'KITCHEN', array $extra = []): void
    {
        $this->quinos()->table('tbl_kitchen_orders')->insert($extra + [
            'id' => $id, 'salesId' => $bill, 'station' => $station, 'tableName' => 'HALL A1', 'type' => 'DINE IN', 'pax' => 2,
            'orderNo' => $id, 'created' => Carbon::now()->format('Y-m-d H:i:s'), 'bumped' => 0, 'employee_id' => 7,
        ]);
    }

    protected function kitchenLine(int $id, int $order, string $description, float $qty = 1, string $station = 'KITCHEN', array $extra = []): void
    {
        $this->quinos()->table('tbl_kitchen_order_lines')->insert($extra + [
            'id' => $id, 'kitchen_order_id' => $order, 'description' => $description, 'quantity' => $qty, 'station' => $station,
            'printerName' => $station, 'created' => Carbon::now()->format('Y-m-d H:i:s'), 'sentBy' => 'Reza', 'idx' => $id,
        ]);
    }

    protected function activity(int $id, string $description, int $salesId = 0, string $location = 'POS-1', ?string $at = null): void
    {
        $this->quinos()->table('tbl_activity_logs')->insert([
            'id' => $id, 'description' => $description, 'salesId' => $salesId, 'location' => $location,
            'date' => $at ?? Carbon::now()->format('Y-m-d H:i:s'), 'employee_id' => 7, 'type' => 1,
        ]);
    }

    /** Standard configuration: KITCHEN (KDS), BAR (KDS), CASHIER (paper only). */
    protected function standardConfig(): void
    {
        $this->printer(1, 'KITCHEN');
        $this->printer(2, 'BAR');
        $this->printer(3, 'CASHIER', false);
        $this->item(101, 'Nasi Goreng', [1]);
        $this->item(102, 'Es Teh', [2]);
        $this->item(103, 'Mixed Platter', [1, 2]);
        $this->item(104, 'Air Mineral', [3]);          // paper printer only: not Kitchen Display-eligible
        $this->item(201, 'Extra Telur', [1], true);
        $this->item(202, 'Tanpa Bawang', [1], true);
        $this->terminal(1, 'POS-1');
    }

    // ── Running the collector ────────────────────────────────────────────────────────

    protected function tick(int $seconds = 10): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    protected function collect(int $tick = 10, array $options = []): CollectorRun
    {
        $this->tick($tick);
        $run = app(CollectorRunner::class)->run('manual', false, $options);
        if ($run->status !== 'ok') {
            $this->debugFailedCycle($options);
        }
        $this->assertSame('ok', $run->status, 'cycle failed: ' . $run->error_code . ' ' . $run->error_message);

        return $run;
    }

    /**
     * The run record keeps only a short code (never SQL). With KITCHEN_DEBUG=1 the failed cycle is
     * repeated outside the runner so the exception itself is printed.
     */
    private function debugFailedCycle(array $options): void
    {
        if (! getenv('KITCHEN_DEBUG')) {
            return;
        }
        try {
            app(KitchenCollector::class)->cycle(Carbon::now()->format('Y-m-d H:i:s'), $options);
        } catch (\Throwable $e) {
            fwrite(STDERR, $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
        }
    }
}
