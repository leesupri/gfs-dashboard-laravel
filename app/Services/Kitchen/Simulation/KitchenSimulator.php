<?php

namespace App\Services\Kitchen\Simulation;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Monitor\Acknowledgement;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\StationAccess;
use App\Services\Kitchen\Routing\StationService;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Development simulation of the Live Kitchen Monitor (phase3-implementation.md, 9). Writes synthetic
 * Quinos rows into the simulation's own SQLite "Quinos" and runs the real collector, work-item
 * builder, feed, acknowledgement and checks against the simulation's own application database.
 * Every public entry point calls SimulationMode::assertIsolated() first.
 *
 * verify() replays the scripted scenarios on a frozen clock that starts about half an hour ago and
 * finishes about now, checking each expected outcome; live actions (order, collect) use the real clock.
 */
final class KitchenSimulator
{
    /** id => [name, Kitchen Display] */
    public const PRINTERS = [1 => ['HOT-KDS', true], 2 => ['BAR-KDS', true], 3 => ['PASTRY-KDS', true], 4 => ['CASHIER', false]];

    /** id => [name, item Printer 1..n, modifier, prepTime minutes] */
    public const ITEMS = [
        101 => ['Nasi Goreng Kampung', [1], false, 0],
        102 => ['Es Teh Manis', [2], false, 0],
        103 => ['Mixed Platter', [1, 2], false, 0],     // shared: one kitchen line for HOT and BAR
        104 => ['Butter Croissant', [3], false, 10],    // preparation time: display 10 minutes after sending
        105 => ['Air Mineral', [4], false, 0],          // paper printer only
        106 => ['Sop Buntut', [1], false, 0],
        107 => ['Jus Alpukat', [2], false, 0],
        201 => ['Extra Telur', [1], true, 0],           // paid modifier with its own kitchen line
        202 => ['Tanpa Bawang', [1], true, 0],          // free modifier: modifiers text only
    ];

    /** code => [name, printer] */
    public const STATIONS = ['HOT' => ['Hot kitchen', 1], 'BAR' => ['Bar', 2], 'PASTRY' => ['Pastry', 3]];

    public const MONITOR_ALL = ['kitchen.monitor.station', 'kitchen.monitor.all', 'kitchen.monitor.acknowledge', 'kitchen.monitor.configure'];

    public const KITCHEN_SUPERVISOR = ['kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.exceptions.decide', 'kitchen.exceptions.rules',
        'kitchen.investigation.view', 'kitchen.investigation.raw', 'kitchen.incidents.create', 'kitchen.health.view', 'kitchen.stations.view', 'kitchen.stations.manage'];

    /** username => [name, permissions, stations] */
    public const STAFF = [
        'sim_supervisor' => ['Sim Supervisor', [...self::MONITOR_ALL, ...self::KITCHEN_SUPERVISOR], []],
        'sim_hot' => ['Sim Hot Cook', ['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], ['HOT']],
        'sim_bar' => ['Sim Barista', ['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], ['BAR']],
        'sim_pastry' => ['Sim Pastry Cook', ['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], ['PASTRY']],
        'sim_viewer' => ['Sim Viewer', ['kitchen.monitor.station'], ['HOT']],
    ];

    /** @var list<array{scenario: string, check: string, pass: bool, detail: string}> */
    private array $checks = [];

    /** @var array<string, StaffUser> */
    private array $staff = [];

    /** @var array<string, Station> */
    private array $stations = [];

    private int $requests = 0;

    public function __construct()
    {
        SimulationMode::assertIsolated();
    }

    // ── Setup ────────────────────────────────────────────────────────────────────────

    /** Empty the simulation databases (files inside the simulation directory only). */
    public function wipe(): void
    {
        SimulationMode::assertIsolated();
        foreach (['mysql', 'reports_mysql'] as $c) {
            // DROP TABLE, not dropAllTables(): that truncates the file, which corrupts a WAL database that is open elsewhere.
            $db = DB::connection($c);
            $db->statement('PRAGMA foreign_keys = OFF');
            foreach ($db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $t) {
                $db->statement('DROP TABLE IF EXISTS "' . str_replace('"', '""', $t->name) . '"');
            }
            DB::purge($c);
        }
        // Screen heartbeats and locks live in the cache: the simulation's own directory only.
        $path = str_replace('\\', '/', (string) config('cache.stores.file.path'));
        if (SimulationMode::active() && config('cache.default') === 'file' && str_starts_with($path, str_replace('\\', '/', SimulationMode::directory()) . '/')) {
            \Illuminate\Support\Facades\Cache::store('file')->flush();
        } elseif (config('cache.default') === 'array') {
            \Illuminate\Support\Facades\Cache::flush();   // PHPUnit
        }
    }

    /** Synthetic Quinos tables and configuration, stations, staff. @return array<string, string> username => password */
    public function setup(): array
    {
        SimulationMode::assertIsolated();
        if (! Schema::connection('reports_mysql')->hasTable('tbl_sales')) {
            SyntheticQuinosSchema::create(Schema::connection('reports_mysql'));
        }
        $q = $this->q();
        $q->table('tbl_employees')->updateOrInsert(['id' => 7], ['name' => 'Sim Waiter', 'pin' => 'SIM-NEVER-READ', 'loginCard' => 'SIM-NEVER-READ']);
        foreach (self::PRINTERS as $id => [$name, $kds]) {
            $q->table('tbl_printers')->updateOrInsert(['id' => $id], ['name' => $name, 'kitchenDisplay' => (int) $kds, 'active' => 1]);
        }
        foreach (self::ITEMS as $id => [$name, $printers, $modifier, $prep]) {
            $row = ['name' => $name, 'active' => 1, 'sales' => 1, 'modifier' => (int) $modifier, 'category_id' => $modifier ? 9 : 1, 'prepTime' => $prep, 'image' => 'SIM-NEVER-READ'];
            foreach (range(1, 6) as $i) {
                $row["printer{$i}_id"] = $printers[$i - 1] ?? null;
            }
            $q->table('tbl_items')->updateOrInsert(['id' => $id], $row);
        }
        $q->table('tbl_stations')->updateOrInsert(['id' => 1], ['name' => 'POS-1', 'printer1_id' => 4]);

        $this->collect();   // first cycle: configuration snapshots, coverage starts

        $passwords = [];
        $admin = StaffUser::query()->where('username', 'sim_supervisor')->first();
        if ($admin === null) {
            $admin = StaffUser::query()->create(['username' => 'sim_supervisor', 'name' => self::STAFF['sim_supervisor'][0], 'is_active' => true,
                'password' => Hash::make($passwords['sim_supervisor'] = Str::password(16, symbols: false))]);
        }
        $service = app(StationService::class);
        foreach (self::STATIONS as $code => [$name, $printer]) {
            $s = Station::query()->where('code', $code)->first();
            if ($s === null) {
                $s = $service->create(['code' => $code, 'name' => $name, 'description' => 'Simulation station', 'kind' => 'preparation', 'sort_order' => $printer], $admin);
                $service->addPrinter($s, $printer, 'prepare', 'Simulation', $s->refresh()->version, $admin);
                $s->refresh();
                $service->apply($s, $s->version, $service->preview($s)['hash'], $admin);
            }
            $this->stations[$code] = $s->refresh();
        }
        foreach (self::STAFF as $username => [$name, $permissions, $stations]) {
            $u = StaffUser::query()->where('username', $username)->first();
            if ($u === null) {
                $u = StaffUser::query()->create(['username' => $username, 'name' => $name, 'is_active' => true,
                    'password' => Hash::make($passwords[$username] = Str::password(16, symbols: false))]);
            }
            foreach ($permissions as $p) {
                SecurityPermission::query()->firstOrCreate(['staff_user_id' => $u->id, 'route_name' => $p], ['can_view' => true]);
            }
            foreach ($stations as $code) {
                StationStaff::query()->firstOrCreate(['station_id' => $this->stations[$code]->id, 'staff_user_id' => $u->id, 'active' => true], ['assigned_by' => $admin->id]);
            }
        }
        $this->collect(20);

        return $passwords;
    }

    // ── Live actions (real clock) ────────────────────────────────────────────────────

    /** A new synthetic order at the real time, sent to one station, then one collection. @return array<string, mixed> */
    public function liveOrder(string $stationCode, int $items = 2): array
    {
        SimulationMode::assertIsolated();
        $byStation = ['HOT' => [101, 106], 'BAR' => [102, 107], 'PASTRY' => [104]];
        $pool = $byStation[$stationCode] ?? throw new RuntimeException("Unknown simulation station [$stationCode].");
        $bill = $this->nextId('tbl_sales', 9500);
        $order = $this->nextId('tbl_kitchen_orders', 7500);
        $table = 'T' . str_pad((string) random_int(1, 40), 2, '0', STR_PAD_LEFT);
        $this->bill($bill, $table);
        $this->kitchenOrder($order, $bill, self::PRINTERS[self::STATIONS[$stationCode][1]][0], $table);
        $lines = [];
        for ($i = 0; $i < max(1, $items); $i++) {
            $item = $pool[$i % count($pool)];
            $qty = random_int(1, 3);
            $sl = $this->nextId('tbl_sales_lines', 59000);
            $this->salesLine($sl, $bill, $item, self::ITEMS[$item][0], $qty);
            $kl = $this->nextId('tbl_kitchen_order_lines', 89000);
            $this->kitchenLine($kl, $order, self::ITEMS[$item][0], $qty, self::PRINTERS[self::STATIONS[$stationCode][1]][0], self::ITEMS[$item][3] * 60,
                $i === 0 && $stationCode === 'HOT' ? ['modifiers' => 'Tanpa Bawang'] : []);
            $lines[] = $kl;
        }
        $run = $this->collect(0);

        return ['bill' => $bill, 'kitchen_order' => $order, 'table' => $table, 'lines' => $lines, 'collector' => $run->status];
    }

    /** One collector cycle and the acknowledgement check at the real time. */
    public function liveCollect(): array
    {
        SimulationMode::assertIsolated();
        $run = $this->collect(0);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        return ['collector' => $run->status, 'monitor' => app(AcknowledgementChecker::class)->run($now)];
    }

    // ── Scripted scenarios (frozen clock) ────────────────────────────────────────────

    /** @return list<array{scenario: string, check: string, pass: bool, detail: string}> */
    public function verify(?Carbon $start = null): array
    {
        SimulationMode::assertIsolated();
        // A collector lock left by an interrupted live run would block every cycle (and never expire on the frozen clock).
        \Illuminate\Support\Facades\Cache::store(config('kitchen.collector.lock_store') ?: null)->lock(CollectorRunner::LOCK)->forceRelease();
        // Five past the previous hour: the scripted sends (about 25 minutes) then stay inside one clock hour,
        // which MONITOR_CAUSE groups by, whatever time the check is run.
        $start ??= Carbon::now()->subHour()->startOfHour()->addMinutes(5);
        Carbon::setTestNow($start);
        app()->instance(\App\Services\Kitchen\Collector\Sleeper::class, new class implements \App\Services\Kitchen\Collector\Sleeper {
            public function sleep(int $seconds): void
            {
                Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
            }
        });
        try {
            $this->setup();
            $this->loadActors();
            $this->advance(30);

            $this->newOrderWithModifiers();      // S1
            $this->multipleSends();              // S2
            $this->sharedLine();                 // S3
            $this->duplicateRequests();          // S4
            $this->delayedDisplay();             // S5
            $this->lateRecord();                 // S6
            $this->collectorOutage();            // S7 (and stale screens, S8)
            $this->cancellations();              // S9
            $this->overdueAndInvestigation();    // S10
        } finally {
            Carbon::setTestNow();
        }

        return $this->checks;
    }

    private function newOrderWithModifiers(): void
    {
        $s = 'S1 new order, paid and free modifiers, instruction';
        $this->bill(9001, 'T01');
        $this->salesLine(50001, 9001, 101, 'Nasi Goreng Kampung', 2, ['remark' => 'Pedas sedang']);
        $this->salesLine(50002, 9001, 201, 'Extra Telur', 2, ['parent_id' => 50001]);
        $this->salesLine(50003, 9001, 202, 'Tanpa Bawang', 1, ['parent_id' => 50001]);
        $this->kitchenOrder(7001, 9001, 'HOT-KDS', 'T01', ['orderNo' => 1]);
        $this->kitchenLine(80001, 7001, 'Nasi Goreng Kampung', 2, 'HOT-KDS', 0, ['modifiers' => 'Tanpa Bawang']);
        $this->kitchenLine(80002, 7001, 'Extra Telur', 2, 'HOT-KDS', 0, ['parent_id' => 80001]);
        $this->kitchenLine(80003, 7001, 'Pedas sedang', 1, 'HOT-KDS');
        $this->collect(10);

        $w = $this->work(80001);
        $this->check($s, 'kitchen line placed at HOT, timing observed', $w->count() === 1 && $w->first()->station_key === $this->stations['HOT']->id
            && $w->first()->timing_basis === 'observed', $this->describeWork($w));
        $card = $this->card('HOT', 7001);
        $top = $card['items'] ?? [];
        $this->check($s, 'one card for the send, paid modifier and instruction nested under the item', count($top) === 1
            && count($top[0]['children']) === 1 && count($top[0]['instructions']) === 1,
            sprintf('%d top item(s), %d child, %d instruction', count($top), count($top[0]['children'] ?? []), count($top[0]['instructions'] ?? [])));
        $this->check($s, 'free modifier shown from the modifiers text', in_array('Tanpa Bawang', $top[0]['modifiers'] ?? [], true), json_encode($top[0]['modifiers'] ?? []));
        $this->check($s, 'table, order number, bill reference shown', ($card['order']['table'] ?? null) === 'T01' && (int) ($card['order']['bill'] ?? 0) === 9001
            && (int) ($card['order']['order_no'] ?? 0) === 1, json_encode(array_intersect_key($card['order'] ?? [], array_flip(['table', 'bill', 'order_no']))));
    }

    private function multipleSends(): void
    {
        $s = 'S2 multiple sends to one bill';
        $this->advance(60);
        $this->salesLine(50004, 9001, 102, 'Es Teh Manis', 2);
        $this->kitchenOrder(7002, 9001, 'BAR-KDS', 'T01', ['orderNo' => 2]);
        $this->kitchenLine(80004, 7002, 'Es Teh Manis', 2, 'BAR-KDS');
        $this->collect(10);
        $this->advance(60);
        $this->salesLine(50005, 9001, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7003, 9001, 'HOT-KDS', 'T01', ['orderNo' => 3]);
        $this->kitchenLine(80005, 7003, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);

        $hot = $this->feed('HOT');
        $keys = array_map(fn ($c) => $c['order']['quinos_kitchen_order_id'] ?? null, $hot['cards']);
        $this->check($s, 'sends stay separate cards (not one card per bill)', in_array(7001, $keys, true) && in_array(7003, $keys, true), 'HOT cards: ' . json_encode($keys));
        $c3 = $this->card('HOT', 7003);
        $this->check($s, 'additional send linked to the original bill', ($c3['order']['send_seq'] ?? null) === 3 && ($c3['order']['send_count'] ?? null) === 3
            && count($c3['order']['other_sends'] ?? []) === 2, sprintf('send %s of %s, %d other send(s)', $c3['order']['send_seq'] ?? '?', $c3['order']['send_count'] ?? '?', count($c3['order']['other_sends'] ?? [])));
        $bar = $this->card('BAR', 7002);
        $this->check($s, 'the bar send appears only at BAR', $bar !== null && $this->card('HOT', 7002) === null, $bar ? 'BAR card send ' . $bar['order']['send_seq'] . ' of ' . $bar['order']['send_count'] : 'missing');
    }

    private function sharedLine(): void
    {
        $s = 'S3 shared kitchen line across stations';
        $this->advance(60);
        $this->bill(9002, 'T02');
        $this->salesLine(50010, 9002, 103, 'Mixed Platter', 1);
        $this->kitchenOrder(7004, 9002, 'HOT-KDSBAR-KDS', 'T02');   // Quinos concatenates the printer names
        $this->kitchenLine(80010, 7004, 'Mixed Platter', 1, 'HOT-KDSBAR-KDS');
        $this->collect(10);

        $w = $this->work(80010);
        $this->check($s, 'one kitchen line, one work item per station', $w->pluck('station_key')->sort()->values()->all() === collect([$this->stations['HOT']->id, $this->stations['BAR']->id])->sort()->values()->all(),
            $this->describeWork($w));
        $hotItem = $w->firstWhere('station_key', $this->stations['HOT']->id);
        $barItem = $w->firstWhere('station_key', $this->stations['BAR']->id);
        $r = $this->ack('sim_hot', [$hotItem->id], 'item');
        $this->check($s, 'acknowledged at HOT', ($r['results'][0]['result'] ?? null) === 'acknowledged', json_encode($r['results'][0] ?? null));
        $this->check($s, 'still waiting at BAR', $barItem->refresh()->status === 'pending', 'BAR item ' . $barItem->status);
        $r = $this->ack('sim_hot', [$barItem->id], 'item');
        $this->check($s, 'HOT cook cannot acknowledge the BAR item (server-side)', ($r['results'][0]['result'] ?? null) === 'not_permitted' && $barItem->refresh()->status === 'pending',
            json_encode($r['results'][0] ?? null));
        $r = $this->ack('sim_bar', [$barItem->id], 'item');
        $this->check($s, 'acknowledged separately at BAR', ($r['results'][0]['result'] ?? null) === 'acknowledged', json_encode($r['results'][0] ?? null));
    }

    private function duplicateRequests(): void
    {
        $s = 'S4 duplicate and overlapping acknowledgements';
        $this->advance(30);
        $card = $this->card('HOT', 7003);
        $ids = $card['ackable_ids'];
        $rid = 'sim-dup-' . Str::random(8);
        $first = $this->ack('sim_hot', $ids, 'order', $rid);
        $events = WorkItemEvent::query()->whereIn('work_item_id', $ids)->count();
        $again = $this->ack('sim_hot', $ids, 'order', $rid);
        $this->check($s, 'repeated submission is idempotent', ($first['results'][0]['result'] ?? null) === 'acknowledged' && ($again['results'][0]['result'] ?? null) === 'already_yours'
            && WorkItemEvent::query()->whereIn('work_item_id', $ids)->count() === $events, sprintf('first %s, repeat %s, %d event(s)', $first['results'][0]['result'] ?? '?', $again['results'][0]['result'] ?? '?', $events));
        $other = $this->ack('sim_supervisor', $ids, 'order');
        $by = WorkItem::query()->whereIn('id', $ids)->pluck('acknowledged_by')->unique()->all();
        $this->check($s, 'a second staff member does not overwrite the first', ($other['results'][0]['result'] ?? null) === 'already_acknowledged'
            && $by === [$this->staff['sim_hot']->id], json_encode($other['results'][0] ?? null));
        $before = WorkItem::query()->count();
        $this->collect(10);
        $this->collect(10);
        $this->check($s, 'repeated collection creates no duplicate work items', WorkItem::query()->count() === $before, "{$before} work items");
        $v1 = $this->feed('HOT')['version'];
        $v2 = $this->feed('HOT')['version'];
        $this->check($s, 'an unchanged feed keeps its version (repeat polls get the small reply)', $v1 === $v2, substr($v1, 0, 12));
    }

    private function delayedDisplay(): void
    {
        $s = 'S5 delayed display eligibility (preparation time)';
        $this->advance(30);
        $this->bill(9003, 'T03');
        $this->salesLine(50020, 9003, 104, 'Butter Croissant', 2);
        $this->kitchenOrder(7005, 9003, 'PASTRY-KDS', 'T03');
        $this->kitchenLine(80020, 7005, 'Butter Croissant', 2, 'PASTRY-KDS', 600);
        $this->collect(10);
        $w = $this->work(80020)->first();
        $this->check($s, 'scheduled 10 minutes after first observation', $w?->timing_basis === 'scheduled' && (int) $w->prep_delay_seconds === 600
            && $w->eligible_at->format('Y-m-d H:i:s') === SourceLine::query()->find($w->source_line_id)->first_seen_at->copy()->addSeconds(600)->format('Y-m-d H:i:s'),
            $w ? "timing {$w->timing_basis}, delay {$w->prep_delay_seconds} s, eligible " . $w->eligible_at->format('H:i:s') : 'missing');
        $this->check($s, 'shown as scheduled, not waiting', ($this->card('PASTRY', 7005)['state'] ?? null) === 'scheduled', (string) ($this->card('PASTRY', 7005)['state'] ?? 'missing'));
    }

    private function lateRecord(): void
    {
        $s = 'S6 late-arriving kitchen record';
        $this->advance(30);
        $sent = Carbon::now()->subMinutes(6)->format('Y-m-d H:i:s');
        $this->bill(9004, 'T04', ['created' => $sent]);
        $this->salesLine(50030, 9004, 106, 'Sop Buntut', 1, ['created' => $sent]);
        // An id below the collector's watermark, written six minutes after its creation time: only the recheck finds it.
        $this->kitchenOrder(6990, 9004, 'HOT-KDS', 'T04', ['created' => $sent]);
        $this->kitchenLine(79990, 6990, 'Sop Buntut', 1, 'HOT-KDS', 0, ['created' => $sent, 'display' => $sent]);
        $this->advance(120, 20);
        $line = SourceLine::query()->where('quinos_kitchen_order_line_id', 79990)->first();
        $w = $line ? $this->work(79990)->first() : null;
        $this->check($s, 'the late record is collected and placed', $w !== null, $line ? 'first seen ' . $line->first_seen_at->format('H:i:s') . ($line->observed_late ? ' (observed late)' : '') : 'not collected');
        $this->check($s, 'never eligible before the portal saw it; a late record is not timed from its old creation time',
            $w !== null && $w->eligible_at >= $line->first_seen_at && (! $line->observed_late || $w->timing_basis === 'outside_coverage'),
            $w ? "timing {$w->timing_basis}, eligible " . $w->eligible_at->format('H:i:s') . ', created ' . substr($sent, 11) : '—');
    }

    private function collectorOutage(): void
    {
        $s = 'S7 collector interruption and recovery';
        $this->advance(30);
        $lastOk = Carbon::now()->copy();
        $before = ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->count();
        // Collector stops for 8 minutes. Orders keep arriving in Quinos.
        $this->tick(120);
        $this->bill(9005, 'T05');
        $this->salesLine(50040, 9005, 101, 'Nasi Goreng Kampung', 1);
        $this->kitchenOrder(7007, 9005, 'HOT-KDS', 'T05');
        $this->kitchenLine(80040, 7007, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->tick(360);
        $now = $this->now();

        $feed = $this->feed('HOT');
        $this->check('S8 stale screens', 'feed says the data is not current while collection is stale', $feed['health']['collector']['state'] === 'stale'
            && $feed['cards'] !== [], 'collector ' . $feed['health']['collector']['state'] . ', last success ' . substr((string) $feed['health']['collector']['last_success_at'], 11, 8) . ', ' . count($feed['cards']) . ' card(s) kept');
        $m = app(AcknowledgementChecker::class)->run($now);
        app(IntegrityChecker::class)->run($now);
        $stale = ExceptionCase::query()->where('code', 'COL_COLLECTOR_STALE')->whereIn('status', ['open', 'investigating'])->count();
        $this->check($s, 'outage: one monitoring-health finding, no item alerts', ($m['paused'] ?? null) === 'collector_stale' && $stale === 1
            && ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->count() === $before,
            sprintf('acknowledgement check %s; COL_COLLECTOR_STALE open: %d; WF_ACK_OVERDUE: %d', $m['paused'] ?? 'ran', $stale, ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->count()));

        $this->collect(0);   // recovery
        $periods = CoveragePeriod::query()->where('stream', 'kitchen_lines')->count();
        $w = $this->work(80040)->first();
        $this->check($s, 'record sent during the outage is outside coverage (no overdue timing)', $w?->timing_basis === 'outside_coverage',
            ($w ? "timing {$w->timing_basis}" : 'missing') . ", {$periods} coverage period(s) for kitchen lines");
        $this->advance(40);
        app(IntegrityChecker::class)->run($this->now());
        $this->check($s, 'collector finding clears after recovery', ExceptionCase::query()->where('code', 'COL_COLLECTOR_STALE')->whereIn('status', ['open', 'investigating'])
            ->whereNull('condition_cleared_at')->count() === 0, 'last collection gap ' . $lastOk->diffInSeconds(Carbon::now()) . ' s before recovery');

        // Stale screens: heartbeat recorded by a station screen, then silence.
        MonitorFeed::screenPolled($this->stations['HOT']->id, $this->now());
        $seen = MonitorFeed::screenSeen($this->stations['HOT']->id);
        $this->check('S8 stale screens', 'station screen heartbeat recorded (cache only)', $seen !== null && MonitorFeed::screenSeen($this->stations['BAR']->id) === null, 'HOT seen ' . $seen);
    }

    private function cancellations(): void
    {
        $s = 'S9 cancelled and partially voided items';
        $this->bill(9006, 'T06');
        $this->salesLine(50050, 9006, 101, 'Nasi Goreng Kampung', 3);
        $this->salesLine(50051, 9006, 107, 'Jus Alpukat', 1);
        $this->kitchenOrder(7008, 9006, 'HOT-KDS', 'T06');
        $this->kitchenLine(80050, 7008, 'Nasi Goreng Kampung', 3, 'HOT-KDS');
        $this->kitchenOrder(7009, 9006, 'BAR-KDS', 'T06');
        $this->kitchenLine(80051, 7009, 'Jus Alpukat', 1, 'BAR-KDS');
        $this->collect(10);
        $this->advance(60);
        // Quinos voids after sending: voidQuantity on the original, a negative sales line, a negative kitchen line in a new send.
        $this->q()->table('tbl_sales_lines')->where('id', 50050)->update(['voidQuantity' => 1, 'voidReason' => 'Customer changed order', 'voidTime' => $this->now()]);
        $this->salesLine(50052, 9006, 101, 'Nasi Goreng Kampung', -1, ['voidReason' => 'Customer changed order']);
        $this->q()->table('tbl_sales_lines')->where('id', 50051)->update(['voidQuantity' => 1, 'voidReason' => 'Out of stock', 'voidTime' => $this->now()]);
        $this->salesLine(50053, 9006, 107, 'Jus Alpukat', -1, ['voidReason' => 'Out of stock']);
        $this->updateBill(9006, []);
        $this->kitchenOrder(7010, 9006, 'HOT-KDS', 'T06');
        $this->kitchenLine(80052, 7010, 'Nasi Goreng Kampung', -1, 'HOT-KDS');
        $this->kitchenOrder(7011, 9006, 'BAR-KDS', 'T06');
        $this->kitchenLine(80053, 7011, 'Jus Alpukat', -1, 'BAR-KDS');
        $this->collect(10);
        $this->collect(10);

        $this->check($s, 'void sends are evidence, never work items', $this->work(80052)->isEmpty() && $this->work(80053)->isEmpty(), 'work items for negative lines: ' . ($this->work(80052)->count() + $this->work(80053)->count()));
        $hot = $this->card('HOT', 7008)['items'][0] ?? null;
        $this->check($s, 'partial void shows the quantity change', ($hot['void']['state'] ?? null) === 'partial' && (float) ($hot['quantity_effective'] ?? 0) === 2.0 && ($hot['ackable'] ?? false),
            $hot ? "void {$hot['void']['state']}, {$hot['quantity_sent']} → {$hot['quantity_effective']}" : 'missing');
        $bar = $this->card('BAR', 7009);
        $this->check($s, 'fully voided item is cancelled, not acknowledgeable', ($bar['items'][0]['state'] ?? null) === 'cancelled' && ($bar['ackable_ids'] ?? [1]) === [],
            $bar ? 'state ' . $bar['items'][0]['state'] . ', void sends on bill: ' . count($bar['order']['void_sends']) : 'missing');
    }

    private function overdueAndInvestigation(): void
    {
        $s = 'S10 overdue detection and supervisor investigation';
        $this->advance(330, 30);   // past the 5-minute threshold for the S9 sends
        $now = $this->now();
        $m = app(AcknowledgementChecker::class)->run($now);
        $wf = ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->get();
        $orders = $wf->map(fn ($e) => $e->details['kitchen_order'] . '@' . Station::query()->find($e->details['station_id'])?->code)->sort()->values()->all();
        $this->check($s, 'one exception per send and station, not per item', in_array('7001@HOT', $orders, true) && in_array('7002@BAR', $orders, true) && in_array('7008@HOT', $orders, true)
            && count($orders) === count(array_unique($orders)), 'WF_ACK_OVERDUE: ' . implode(', ', $orders));
        $this->check($s, 'no alert for acknowledged, voided, outside-coverage or still-scheduled items',
            ! array_intersect(['7003@HOT', '7004@HOT', '7004@BAR', '7009@BAR', '7007@HOT'], $orders), 'skipped: ' . json_encode($m['skipped'] ?? []));
        $croissant = $this->work(80020)->first();
        $this->check($s, 'preparation-delayed item counts from its display time', $croissant->eligible_at->copy()->addSeconds(300) <= Carbon::now()
            ? in_array('7005@PASTRY', $orders, true) : ! in_array('7005@PASTRY', $orders, true), 'PASTRY eligible ' . $croissant->eligible_at->format('H:i:s') . ', now ' . Carbon::now()->format('H:i:s'));

        $ex = $wf->first(fn ($e) => (int) $e->details['kitchen_order'] === 7001);
        $codes = ExceptionFinding::query()->where('exception_id', $ex->id)->pluck('finding_code')->all();
        $this->check($s, 'findings distinguish a missing acknowledgement from a missing kitchen record', in_array('KITCHEN_RECORD_OBSERVED', $codes, true) && in_array('ACK_NOT_RECORDED', $codes, true),
            implode(', ', array_unique($codes)));
        $inv = app(OrderInvestigation::class)->build(9001);
        $monitor = collect($inv['kitchen'] ?? [])->flatMap(fn ($k) => $k['lines'])->flatMap(fn ($l) => $l['monitor'] ?? []);
        $this->check($s, 'Order Investigation shows station work items and acknowledgements', $monitor->count() >= 5 && $monitor->contains(fn ($m) => $m['work']->status === 'acknowledged'),
            $monitor->count() . ' work item(s), ' . $monitor->where('work.status', 'acknowledged')->count() . ' acknowledged');

        $workflow = app(ExceptionWorkflow::class);
        $sup = $this->staff['sim_supervisor'];
        $ex = $workflow->transition($ex->id, $ex->version, 'investigating', $sup, 'Checking with the hot kitchen.');
        $workflow->note($ex->id, 'Simulation: the cook prepared from the paper ticket; the station tablet was off.', $sup);
        $ex = $workflow->transition($ex->id, $ex->refresh()->version, 'resolved', $sup, 'Prepared from the paper ticket.', 'prepared_from_paper');
        $obs = (int) $ex->observation_count;
        $this->advance(60);
        app(AcknowledgementChecker::class)->run($this->now());
        $ex->refresh();
        $this->check($s, 'repeated observation keeps the supervisor decision and does not duplicate', $ex->status === 'resolved' && (int) $ex->observation_count >= $obs
            && ExceptionCase::query()->where('fingerprint', $ex->fingerprint)->count() === 1, "status {$ex->status}, observations {$obs} → {$ex->observation_count}");

        $bar = $this->card('BAR', 7002);
        $this->ack('sim_bar', $bar['ackable_ids'], 'order');
        $this->advance(30);
        app(AcknowledgementChecker::class)->run($this->now());
        $e2 = ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->get()->first(fn ($e) => (int) $e->details['kitchen_order'] === 7002);
        $this->check($s, 'acknowledging clears the exception', $e2?->condition_cleared_at !== null, 'status ' . ($e2?->status ?? '—') . ($e2?->condition_cleared_at ? ', condition cleared' : ''));
        $grouped = ExceptionCase::query()->where('code', 'MONITOR_CAUSE')->count();
        $this->check($s, 'overdue orders at one station in one hour are grouped (MONITOR_CAUSE)', $grouped >= 1, "{$grouped} MONITOR_CAUSE group(s)");
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function loadActors(): void
    {
        foreach (array_keys(self::STAFF) as $u) {
            $this->staff[$u] = StaffUser::query()->where('username', $u)->firstOrFail()->load('permissions');
        }
        foreach (array_keys(self::STATIONS) as $code) {
            $this->stations[$code] = Station::query()->where('code', $code)->firstOrFail();
        }
    }

    private function check(string $scenario, string $check, bool $pass, string $detail): void
    {
        $this->checks[] = compact('scenario', 'check', 'pass', 'detail');
    }

    private function q(): Connection
    {
        return DB::connection((string) config('kitchen.collector.source_connection'));
    }

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function tick(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    private function collect(int $tick = 10): \App\Models\Kitchen\CollectorRun
    {
        if ($tick > 0 && Carbon::hasTestNow()) {
            $this->tick($tick);
        }
        $run = app(CollectorRunner::class)->run('manual', false);
        if ($run->status !== 'ok') {
            throw new RuntimeException("Simulated collection failed: {$run->status} {$run->error_code}");
        }

        return $run;
    }

    /** Move the frozen clock forward, collecting every $every seconds (continuous coverage). */
    private function advance(int $seconds, int $every = 15): void
    {
        while ($seconds > 0) {
            $step = min($every, $seconds);
            $this->collect($step);
            $seconds -= $step;
        }
    }

    private function work(int $quinosLineId): \Illuminate\Support\Collection
    {
        $id = SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLineId)->value('id');

        return $id === null ? collect() : WorkItem::query()->where('source_line_id', $id)->orderBy('station_key')->get();
    }

    private function describeWork($w): string
    {
        return $w->map(fn ($x) => ($x->station_key ? Station::query()->find($x->station_key)?->code : 'unassigned') . " ({$x->assignment}, {$x->timing_basis})")->implode(', ') ?: 'none';
    }

    private function feed(string $station): array
    {
        $sup = $this->staff['sim_supervisor'];
        $id = $this->stations[$station]->id;

        return app(MonitorFeed::class)->build([$id], ['viewer_id' => $sup->id, 'ack_station_ids' => [$id], 'links' => ['investigation' => true, 'exceptions' => true]], $this->now());
    }

    private function card(string $station, int $kitchenOrder): ?array
    {
        foreach ($this->feed($station)['cards'] as $c) {
            if ((int) ($c['order']['quinos_kitchen_order_id'] ?? 0) === $kitchenOrder) {
                return $c;
            }
        }

        return null;
    }

    private function ack(string $username, array $ids, string $via, ?string $requestId = null): array
    {
        $u = $this->staff[$username];

        return app(Acknowledgement::class)->acknowledge($u, new StationAccess($u), $ids, $requestId ?? ('sim-' . (++$this->requests) . '-' . Str::random(8)), $via, null, $this->now());
    }

    private function nextId(string $table, int $floor): int
    {
        return max($floor, (int) $this->q()->table($table)->max('id')) + 1;
    }

    private function bill(int $id, string $table, array $extra = []): void
    {
        $this->q()->table('tbl_sales')->updateOrInsert(['id' => $id], $extra + ['tableName' => $table, 'type' => 'DINE IN', 'pax' => 2,
            'created' => $this->now(), 'createdAt' => 'POS-1', 'closed' => 0, 'version' => 1]);
    }

    private function updateBill(int $id, array $values): void
    {
        $version = (int) $this->q()->table('tbl_sales')->where('id', $id)->value('version');
        $this->q()->table('tbl_sales')->where('id', $id)->update($values + ['version' => $version + 1]);
    }

    private function salesLine(int $id, int $bill, int $item, string $description, float $qty, array $extra = []): void
    {
        $this->q()->table('tbl_sales_lines')->insert($extra + ['id' => $id, 'sales_id' => $bill, 'item_id' => $item, 'type' => 1, 'quantity' => $qty,
            'description' => $description, 'created' => $this->now(), 'createdAt' => 'POS-1', 'employee_id' => 7]);
    }

    private function kitchenOrder(int $id, int $bill, string $station, string $table, array $extra = []): void
    {
        $this->q()->table('tbl_kitchen_orders')->insert($extra + ['id' => $id, 'salesId' => $bill, 'station' => $station, 'tableName' => $table,
            'type' => 'DINE IN', 'pax' => 2, 'orderNo' => $id % 1000, 'created' => $this->now(), 'bumped' => 0, 'employee_id' => 7]);
    }

    private function kitchenLine(int $id, int $order, string $description, float $qty, string $station, int $displayDelay = 0, array $extra = []): void
    {
        $created = $extra['created'] ?? $this->now();
        $this->q()->table('tbl_kitchen_order_lines')->insert($extra + ['id' => $id, 'kitchen_order_id' => $order, 'description' => $description, 'quantity' => $qty,
            'station' => $station, 'printerName' => $station, 'created' => $created,
            'display' => Carbon::parse($created)->addSeconds($displayDelay)->format('Y-m-d H:i:s'), 'sentBy' => 'Sim Waiter', 'idx' => $id]);
    }
}
