<?php

namespace Tests\Support;

use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 6C.2C: anonymised real-data regression fixtures (tests/Fixtures/kitchen-real/*.json), extracted read-only
 * from the local Quinos copy by docs/kitchen-operations/evidence/phase6c2c-fixture-extractor.php.
 *
 * A fixture holds the Quinos configuration at its start and a time-ordered event script (rows inserted or updated
 * when Quinos wrote them). replayRealFixture() applies the events minute by minute with one collector cycle per
 * step, except while the fixture's collector_down window is open (an outage), and runs the integrity check every
 * $checkEvery steps and once at the end, as the scheduler would.
 */
trait KitchenRealFixture
{
    use KitchenQuinosFixture;

    /** @var array<string, mixed> */
    protected array $realChecks = [];

    /** @return array<string, mixed> */
    protected function loadRealFixture(string $name): array
    {
        $doc = json_decode((string) file_get_contents(base_path("tests/Fixtures/kitchen-real/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
        $this->setUpKitchen($doc['window']['from']);
        foreach (['printers' => 'tbl_printers', 'items' => 'tbl_items', 'categories' => 'tbl_categories', 'stations' => 'tbl_stations'] as $key => $table) {
            foreach (array_chunk($doc['config'][$key], 200) as $rows) {
                $this->quinos()->table($table)->insert($rows);
            }
        }

        return $doc;
    }

    /** @param array<string, mixed> $doc */
    protected function replayRealFixture(array $doc, ?int $step = null, int $checkEvery = 5): void
    {
        $step ??= (int) ($doc['replay_step'] ?? 60);
        $events = $doc['events'];
        $n = count($events);
        $i = 0;
        $down = $doc['collector_down'] ?? null;
        $cycles = 0;
        $end = Carbon::parse($doc['window']['to']);
        for ($now = Carbon::parse($doc['window']['from']); $now->lte($end); $now = $now->copy()->addSeconds($step)) {
            $at = $now->format('Y-m-d H:i:s');
            while ($i < $n && $events[$i]['at'] <= $at) {
                $this->applyRealEvent($events[$i++]);
            }
            Carbon::setTestNow($at);
            if ($down !== null && $at >= $down[0] && $at < $down[1]) {
                continue;
            }
            $this->collect(0);
            if (++$cycles % $checkEvery === 0) {
                $this->realChecks[] = app(IntegrityChecker::class)->run($at);
            }
        }
        $this->assertSame($n, $i, 'every fixture event is inside the replay window');
        $this->realChecks[] = app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
    }

    /** @param array<string, mixed> $e */
    private function applyRealEvent(array $e): void
    {
        $q = $this->quinos();
        if ($e['op'] === 'insert') {
            $q->table($e['table'])->insert($e['row']);
        } else {
            $set = $e['set'];
            if (! empty($e['bump_version'])) {
                $set['version'] = DB::raw('version + 1');
            }
            $q->table($e['table'])->where('id', $e['id'])->update($set);
        }
        foreach ($e['bump_bills'] ?? [] as $bill) {
            $q->table('tbl_sales')->where('id', $bill)->update(['version' => DB::raw('version + 1')]);
        }
    }
}
