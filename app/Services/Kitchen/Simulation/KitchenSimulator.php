<?php

namespace App\Services\Kitchen\Simulation;

use App\Models\Kitchen\CoveragePeriod;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryEvent;
use App\Models\Kitchen\ServiceEvent;
use App\Models\Kitchen\ServiceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Kitchen\Collector\CollectorRunner;
use App\Services\Kitchen\Expo\CoordinationChecker;
use App\Services\Kitchen\Expo\ExpoAccess;
use App\Services\Kitchen\Expo\ExpoFeed;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Monitor\Acknowledgement;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\MonitorFeed;
use App\Services\Kitchen\Monitor\Preparation;
use App\Services\Kitchen\Monitor\StationAccess;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use App\Services\Kitchen\Recovery\RecoveryEvidence;
use App\Services\Kitchen\Recovery\RecoveryRefused;
use App\Services\Kitchen\Recovery\RecoveryService;
use App\Services\Kitchen\Routing\StationService;
use App\Services\Kitchen\Service\ServiceAccess;
use App\Services\Kitchen\Service\ServiceActions;
use App\Services\Kitchen\Service\ServiceChecker;
use App\Services\Kitchen\Service\ServiceFeed;
use App\Services\Kitchen\Service\ServiceLedger;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Development simulation of the Live Kitchen Monitor (phase3-implementation.md, 9; Phase 4 preparation
 * workflow scenarios S11-S22, phase4-implementation.md, 11; Phase 5 recovery scenarios S23-S30,
 * phase5-implementation.md, 10; Phase 6A Expo coordination S31-S44, phase6a-implementation.md, 10; Phase 6B collection and service S45-S56,
 * phase6b-implementation.md, 10). Writes synthetic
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
    public const PRINTERS = [1 => ['HOT-KDS', true], 2 => ['BAR-KDS', true], 3 => ['PASTRY-KDS', true], 4 => ['CASHIER', false],
        5 => ['GRILL-KDS', true]];   // a Kitchen Display printer no station is mapped to: unassigned, ambiguous routing

    /** id => [name, item Printer 1..n, modifier, prepTime minutes] */
    public const ITEMS = [
        101 => ['Nasi Goreng Kampung', [1], false, 0],
        102 => ['Es Teh Manis', [2], false, 0],
        103 => ['Mixed Platter', [1, 2], false, 0],     // shared: one kitchen line for HOT and BAR
        104 => ['Butter Croissant', [3], false, 10],    // preparation time: display 10 minutes after sending
        105 => ['Air Mineral', [4], false, 0],          // paper printer only
        106 => ['Sop Buntut', [1], false, 0],
        107 => ['Jus Alpukat', [2], false, 0],
        108 => ['Sate Ayam', [5], false, 0],            // unmapped printer: never recoverable to a guessed station
        201 => ['Extra Telur', [1], true, 0],           // paid modifier with its own kitchen line
        202 => ['Tanpa Bawang', [1], true, 0],          // free modifier: modifiers text only
    ];

    /** code => [name, printer] */
    public const STATIONS = ['HOT' => ['Hot kitchen', 1], 'BAR' => ['Bar', 2], 'PASTRY' => ['Pastry', 3]];

    public const MONITOR_ALL = ['kitchen.monitor.station', 'kitchen.monitor.all', 'kitchen.monitor.acknowledge', 'kitchen.monitor.configure', 'kitchen.monitor.correct'];

    /** A station cook in Phase 4: acknowledge, prepare, complete, confirm cancellations. */
    public const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete', 'kitchen.monitor.cancel_ack'];

    public const KITCHEN_SUPERVISOR = ['kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.exceptions.decide', 'kitchen.exceptions.rules',
        'kitchen.investigation.view', 'kitchen.investigation.raw', 'kitchen.incidents.create', 'kitchen.health.view', 'kitchen.stations.view', 'kitchen.stations.manage'];

    /** Phase 5: a station cook may view and request recovery for their station and report a received copy. */
    public const RECOVERY_COOK = ['kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.confirm'];

    /** Phase 5: a supervisor reviews, authorises, hands off and confirms (requests come from the station). */
    public const RECOVERY_SUPERVISOR = ['kitchen.recovery.view', 'kitchen.recovery.review', 'kitchen.recovery.authorise', 'kitchen.recovery.handoff', 'kitchen.recovery.confirm'];

    /** Phase 6C.2: the Kitchen Analytics dashboard, every section. */
    public const ANALYTICS = ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations'];

    /** username => [name, permissions, stations] (simulation accounts only: real permissions are assigned by hand) */
    public const STAFF = [
        'sim_supervisor' => ['Sim Supervisor', [...self::MONITOR_ALL, ...self::KITCHEN_SUPERVISOR, ...self::RECOVERY_SUPERVISOR, 'kitchen.expo.supervise',
            'kitchen.service.view', 'kitchen.service.correct', 'kitchen.service.history', ...self::ANALYTICS], []],
        'sim_manager' => ['Sim Duty Manager', [...self::RECOVERY_SUPERVISOR, 'kitchen.exceptions.view', 'kitchen.investigation.view'], []],   // a second supervisor
        'sim_hot' => ['Sim Hot Cook', [...self::COOK, ...self::RECOVERY_COOK], ['HOT']],
        'sim_hot2' => ['Sim Hot Cook 2', [...self::COOK, ...self::RECOVERY_COOK], ['HOT']],               // a second cook on the same orders
        'sim_bar' => ['Sim Barista', [...self::COOK, ...self::RECOVERY_COOK], ['BAR']],
        'sim_pastry' => ['Sim Pastry Cook', self::COOK, ['PASTRY']],
        'sim_restricted' => ['Sim Ack Only', ['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], ['HOT']],
        'sim_viewer' => ['Sim Viewer', ['kitchen.monitor.station', 'kitchen.recovery.view', 'kitchen.analytics.view'], ['HOT']],   // display only; may read recovery pages and HOT analytics
        'sim_expo_bar' => ['Sim Bar Runner', ['kitchen.expo.view'], ['BAR']],   // Phase 6A: Expo limited to the bar (partial view)
        // Phase 6B: collection, runner and serving.
        'sim_runner' => ['Sim Runner', self::SERVICE_RUNNER, ['HOT', 'BAR', 'PASTRY']],
        'sim_runner2' => ['Sim Runner 2', self::SERVICE_RUNNER, ['HOT', 'BAR', 'PASTRY']],
        'sim_waiter' => ['Sim Head Waiter', [...self::SERVICE_RUNNER, 'kitchen.service.view_all', 'kitchen.service.history'], ['HOT', 'BAR', 'PASTRY']],
        'sim_pass_screen' => ['Sim Pass Screen', ['kitchen.service.view', 'kitchen.service.collect', 'kitchen.service.serve', 'kitchen.service.shared_screen'], ['HOT', 'BAR', 'PASTRY']],
        'sim_service_viewer' => ['Sim Service Display', ['kitchen.service.view'], ['HOT', 'BAR']],   // display only
        'sim_runner_bar' => ['Sim Bar Server', self::SERVICE_RUNNER, ['BAR']],
        // Phase 6B acceptance: the only holder of the (separate) direct-service override, which is off by default.
        'sim_service_lead' => ['Sim Service Lead', ['kitchen.service.view', 'kitchen.service.correct', 'kitchen.service.history', 'kitchen.service.direct_override'], []],
    ];

    /** Phase 6B: a runner or waiter collects, serves, hands over and returns (decisions stay with supervisors). */
    public const SERVICE_RUNNER = ['kitchen.service.view', 'kitchen.service.collect', 'kitchen.service.serve', 'kitchen.service.handover', 'kitchen.service.return'];

    /** @var list<array{scenario: string, check: string, pass: bool, detail: string}> */
    private array $checks = [];

    /** @var array<string, StaffUser> */
    private array $staff = [];

    /** @var array<string, Station> */
    private array $stations = [];

    private int $requests = 0;

    /** Queries on any connection other than the application database while a recovery call runs (must stay 0). */
    private int $recoveryForeign = 0;

    private bool $inRecovery = false;

    /** Queries on any connection other than the application database while a service feed or action runs (must stay 0). */
    private int $serviceForeign = 0;

    private bool $inService = false;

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
        } elseif (! Schema::connection('reports_mysql')->hasColumn('tbl_sales', 'date')) {
            // Phase 6C.1A: a synthetic Quinos database created before the business date existed gains the column
            // (additive; synthetic simulation database only, never a reset).
            Schema::connection('reports_mysql')->table('tbl_sales', function (\Illuminate\Database\Schema\Blueprint $t) {
                $t->dateTime('date')->nullable();
                $t->bigInteger('dateIndex')->nullable();
            });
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
        if (Schema::connection('reports_mysql')->hasTable('tbl_categories')) {
            $q->table('tbl_categories')->updateOrInsert(['id' => 1], ['code' => 'FOOD', 'name' => 'Makanan & Minuman']);
            $q->table('tbl_categories')->updateOrInsert(['id' => 9], ['code' => 'MOD', 'name' => 'Modifier']);
        }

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
        // Phase 6C.2B: stations default to observation only; the simulated kitchen runs the full workflow (a system
        // setting in the simulation database, recorded like any other), and individual scenarios set other modes.
        $settings = app(KitchenSettings::class);
        if ($settings->describeOperatingMode(null)['source'] === 'default') {
            $settings->set($admin, 'monitor.operating_mode', KitchenSettings::MODE_FULL, null, 'Simulation: full workflow for the simulated kitchen', null);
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
        // SHARED: one kitchen line prepared at HOT and BAR (Mixed Platter), for the shared-station concurrency rounds.
        $byStation = ['HOT' => [101, 106], 'BAR' => [102, 107], 'PASTRY' => [104], 'SHARED' => [103]];
        $pool = $byStation[$stationCode] ?? throw new RuntimeException("Unknown simulation station [$stationCode].");
        $printer = $stationCode === 'SHARED' ? 'HOT-KDSBAR-KDS' : self::PRINTERS[self::STATIONS[$stationCode][1]][0];
        $bill = $this->nextId('tbl_sales', 9500);
        $order = $this->nextId('tbl_kitchen_orders', 7500);
        $table = 'T' . str_pad((string) random_int(1, 40), 2, '0', STR_PAD_LEFT);
        $this->bill($bill, $table);
        $this->kitchenOrder($order, $bill, $printer, $table);
        $lines = [];
        for ($i = 0; $i < max(1, $items); $i++) {
            $item = $pool[$i % count($pool)];
            $qty = random_int(1, 3);
            $sl = $this->nextId('tbl_sales_lines', 59000);
            $this->salesLine($sl, $bill, $item, self::ITEMS[$item][0], $qty);
            $kl = $this->nextId('tbl_kitchen_order_lines', 89000);
            $this->kitchenLine($kl, $order, self::ITEMS[$item][0], $qty, $printer, self::ITEMS[$item][3] * 60,
                $i === 0 && $stationCode === 'HOT' ? ['modifiers' => 'Tanpa Bawang'] : []);
            $lines[] = $kl;
        }
        $run = $this->collect(0);

        return ['bill' => $bill, 'kitchen_order' => $order, 'table' => $table, 'lines' => $lines, 'collector' => $run->status];
    }

    /** One collector cycle, the acknowledgement check and the workflow check at the real time. */
    public function liveCollect(): array
    {
        SimulationMode::assertIsolated();
        $run = $this->collect(0);
        $now = Carbon::now()->format('Y-m-d H:i:s');

        return ['collector' => $run->status, 'monitor' => app(AcknowledgementChecker::class)->run($now), 'workflow' => app(WorkflowChecker::class)->run($now),
            'expo' => app(\App\Services\Kitchen\Expo\CoordinationChecker::class)->run($now)];
    }

    // ── Scripted scenarios (frozen clock) ────────────────────────────────────────────

    /** @return list<array{scenario: string, check: string, pass: bool, detail: string}> */
    public function verify(?Carbon $start = null): array
    {
        SimulationMode::assertIsolated();
        // A collector lock left by an interrupted live run would block every cycle (and never expire on the frozen clock).
        \Illuminate\Support\Facades\Cache::store(config('kitchen.collector.lock_store') ?: null)->lock(CollectorRunner::LOCK)->forceRelease();
        // Five past the previous hour: the scripted run (about 55 minutes of frozen time) then ends before the real time.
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
            // Phase 4: preparation workflow.
            $this->preparationCompletion();      // S11
            $this->partialPortions();            // S12
            $this->sharedPreparation();          // S13
            $this->additionalSendAfterReady();   // S14
            $this->cancellationStages();         // S15
            $this->partialVoidEvidence();        // S16
            $this->billMovements();              // S17
            $this->concurrentStaff();            // S18
            $this->outageDuringPreparation();    // S19
            $this->screenReconnect();            // S20
            $this->rollingCause();               // S21
            $this->accountMatrix();              // S22
            // Phase 5: recovery.
            $this->recoveryWatch();
            $this->recoverMissingTicket();       // S23
            $this->recoverPerStation();          // S24
            $this->recoverPartialAndCancelled(); // S25
            $this->recoverStaleAndUncertain();   // S26
            $this->recoverSourceChanges();       // S27
            $this->recoverDuplicates();          // S28 (and S29)
            $this->recoverRestricted();          // S30
            // Phase 6A: Expo coordination.
            $this->expoSingleAndShared();        // S31
            $this->expoIndependentAndScheduled(); // S32, S33
            $this->expoQuantitiesAndModes();     // S34, S35
            $this->expoCancellations();          // S36
            $this->expoMovementsAndMissing();    // S37, S38
            $this->expoOutage();                 // S39
            $this->expoRestrictedAndConcurrent(); // S40
            $this->expoRefinements();            // S41-S44 (Phase 6A refinements)
            // Phase 6B: collection, runner and serving.
            $this->serviceWatch();
            $this->serviceBasicAndPartial();     // S45, S46
            $this->serviceRunnersAndWorkflows(); // S47-S49
            $this->serviceSharedAndAdditional(); // S50
            $this->serviceReturns();             // S51
            $this->serviceCancellationsAndMovements(); // S52, S53
            $this->serviceOutageAndConcurrency(); // S54, S55
            $this->serviceAccountsAndEvidence(); // S56
            $this->serviceAcceptance();          // S57 (Phase 6B acceptance decisions)
            // Phase 6C.2: analytics dashboard over everything above.
            $this->analyticsDashboard();         // S58
            // Phase 6C.2B: station operating modes (after the analytics checks, which cover everything above).
            $this->observationOnlyStation();     // S59
            // Phase 6C.2C: a station configured through portal routing rules only.
            $this->gelatoBarByRules();           // S60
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
        // Phase 4: grouped by a rolling window (default 15 minutes), not by the clock hour.
        $window = app(KitchenSettings::class)->get('monitor.cause_window_minutes') * 60;
        $hot = ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->get()->filter(fn ($e) => (int) $e->details['station_id'] === $this->stations['HOT']->id);
        $times = $hot->map(fn ($e) => Carbon::parse($e->details['cluster_at'])->getTimestamp());
        $gap = $hot->count() >= 2 ? $times->max() - $times->min() : null;
        $sameKey = $hot->pluck('details.cause_key')->unique()->count() === 1;
        $this->check($s, 'HOT overdue orders share a station cause only when within the rolling window', $gap === null || ($sameKey === ($gap <= $window)),
            $gap === null ? 'fewer than two' : sprintf('%d s apart, window %d s, %s', $gap, $window, $sameKey ? 'same cause' : 'separate causes'));
    }

    // ── Phase 4: preparation workflow ────────────────────────────────────────────────

    private function preparationCompletion(): void
    {
        $s = 'S11 normal preparation completion';
        $this->advance(30);
        $this->bill(9010, 'T10');
        $this->salesLine(50100, 9010, 106, 'Sop Buntut', 2);
        $this->kitchenOrder(7100, 9010, 'HOT-KDS', 'T10');
        $this->kitchenLine(80100, 7100, 'Sop Buntut', 2, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80100)->sole();
        $this->ack('sim_hot', [$w->id], 'order');
        $this->advance(20);
        $r1 = $this->act('sim_hot', 'start', [$w]);
        $this->advance(90);
        $r2 = $this->act('sim_hot', 'ready', [$w]);
        $w->refresh();
        $events = WorkItemEvent::query()->where('work_item_id', $w->id)->orderBy('id')->pluck('event')->all();
        $this->check($s, 'acknowledged → preparing → ready, each step its own event', $this->res($r1) === 'started' && $this->res($r2) === 'ready' && $w->status === 'ready'
            && $events === ['acknowledged', 'preparation_started', 'ready'], implode(' → ', $events));
        $card = $this->card('HOT', 7100);
        $this->check($s, 'station-order readiness derived from its items; the ready card stays visible', ($card['readiness']['all_ready'] ?? false) && ($card['state'] ?? null) === 'ready',
            json_encode($card['readiness'] ?? null) . ', card ' . ($card['state'] ?? 'missing'));
        $this->check($s, 'preparation timing recorded separately', $w->prep_started_at !== null && (int) $w->prep_started_at->diffInSeconds($w->ready_at) >= 90
            && $w->acknowledged_at < $w->prep_started_at, 'ack ' . $w->acknowledged_at?->format('H:i:s') . ', start ' . $w->prep_started_at?->format('H:i:s') . ', ready ' . $w->ready_at?->format('H:i:s'));
    }

    private function partialPortions(): void
    {
        $s = 'S12 partial completion, free and paid modifiers';
        $this->advance(20);
        $this->bill(9011, 'T11');
        $this->salesLine(50110, 9011, 101, 'Nasi Goreng Kampung', 5);
        $this->salesLine(50111, 9011, 201, 'Extra Telur', 5, ['parent_id' => 50110]);
        $this->salesLine(50112, 9011, 202, 'Tanpa Bawang', 1, ['parent_id' => 50110]);
        $this->kitchenOrder(7110, 9011, 'HOT-KDS', 'T11');
        $this->kitchenLine(80110, 7110, 'Nasi Goreng Kampung', 5, 'HOT-KDS', 0, ['modifiers' => 'Tanpa Bawang']);
        $this->kitchenLine(80111, 7110, 'Extra Telur', 5, 'HOT-KDS', 0, ['parent_id' => 80110]);
        $this->collect(10);
        $w = $this->work(80110)->sole();
        $child = $this->work(80111)->sole();
        $r = $this->act('sim_hot', 'ack_start', [$w]);
        $this->advance(60);
        $this->act('sim_hot', 'ready', [$w], 2);
        $w->refresh();
        $item = $this->card('HOT', 7110)['items'][0] ?? null;
        $this->check($s, 'five portions: two ready, three preparing', $this->res($r) === 'acknowledged_started' && (float) $w->qty_ready === 2.0 && (float) $w->qty_started === 5.0
            && $w->status === 'preparing' && (float) ($item['progress']['preparing'] ?? 0) === 3.0, sprintf('%s: %s ready of %s started', $w->status, $w->qty_ready, $w->qty_started));
        $this->check($s, 'paid modifier line follows its item, free modifier shown as text', $child->refresh()->status === 'preparing' && count($item['children'] ?? []) === 1
            && in_array('Tanpa Bawang', $item['modifiers'] ?? [], true) && ! ($item['children'][0]['actions']['ready'] ?? true), 'child ' . $child->status);
        $feed = $this->feed('HOT');
        $counts = collect($feed['stations'])->firstWhere('id', $this->stations['HOT']->id)['counts'] ?? [];
        $this->check($s, 'modifiers are not counted as portions or items', ($counts['preparing'] ?? 0) >= 1
            && ! collect($feed['cards'])->flatMap(fn ($c) => $c['items'])->contains('work_item_id', $child->id), json_encode(array_intersect_key($counts, array_flip(['preparing', 'ready']))));
        $this->act('sim_hot', 'ready', [$w]);
        $this->check($s, 'the remaining three complete the item and its modifier line', $w->refresh()->status === 'ready' && $child->refresh()->status === 'ready',
            "{$w->status} / child {$child->status}");
    }

    private function sharedPreparation(): void
    {
        $s = 'S13 shared item at two stations';
        $this->advance(20);
        $this->bill(9012, 'T12');
        $this->salesLine(50120, 9012, 103, 'Mixed Platter', 1);
        $this->kitchenOrder(7120, 9012, 'HOT-KDSBAR-KDS', 'T12');
        $this->kitchenLine(80120, 7120, 'Mixed Platter', 1, 'HOT-KDSBAR-KDS');
        $this->collect(10);
        $hot = $this->work(80120)->firstWhere('station_key', $this->stations['HOT']->id);
        $bar = $this->work(80120)->firstWhere('station_key', $this->stations['BAR']->id);
        $this->act('sim_hot', 'ack_start', [$hot]);
        $this->act('sim_hot', 'ready', [$hot]);
        $this->check($s, 'ready at HOT, still waiting at BAR', $hot->refresh()->status === 'ready' && $bar->refresh()->status === 'pending', "HOT {$hot->status}, BAR {$bar->status}");
        $cross = $this->act('sim_hot', 'ack_start', [$bar]);
        $this->check($s, 'HOT cook cannot progress the BAR item', $this->res($cross) === 'not_permitted', $this->res($cross));
        $this->act('sim_bar', 'ack_start', [$bar]);
        $this->act('sim_bar', 'ready', [$bar]);
        $this->check($s, 'each station completes its own work', $bar->refresh()->status === 'ready' && (int) $bar->ready_by === $this->staff['sim_bar']->id
            && (int) $hot->ready_by === $this->staff['sim_hot']->id, "BAR ready by #{$bar->ready_by}, HOT by #{$hot->ready_by}");
    }

    private function additionalSendAfterReady(): void
    {
        $s = 'S14 additional send to a bill with completed work';
        $this->advance(20);
        $this->salesLine(50130, 9010, 102, 'Es Teh Manis', 2);
        $this->salesLine(50131, 9010, 106, 'Sop Buntut', 1);
        $this->updateBill(9010, []);
        $this->kitchenOrder(7130, 9010, 'HOT-KDS', 'T10');
        $this->kitchenLine(80131, 7130, 'Sop Buntut', 1, 'HOT-KDS');
        $this->kitchenOrder(7131, 9010, 'BAR-KDS', 'T10');
        $this->kitchenLine(80130, 7131, 'Es Teh Manis', 2, 'BAR-KDS');
        $this->collect(10);
        $this->collect(10);
        $old = $this->work(80100)->sole();
        $new = $this->work(80131)->sole();
        $card = $this->card('HOT', 7130);
        $this->check($s, 'new items are new work; completed items stay completed', $old->status === 'ready' && $new->status === 'pending', "first send {$old->status}, new send {$new->status}");
        $this->check($s, 'send sequence and related bill shown', ($card['order']['send_seq'] ?? null) === 2 && ($card['order']['send_count'] ?? null) === 3 && (int) ($card['order']['bill'] ?? 0) === 9010,
            sprintf('send %s of %s on bill %s', $card['order']['send_seq'] ?? '?', $card['order']['send_count'] ?? '?', $card['order']['bill'] ?? '?'));
    }

    private function cancellationStages(): void
    {
        $s = 'S15 cancellation at every workflow stage';
        $this->advance(20);
        $this->bill(9015, 'T15');
        $lines = ['pending' => [50150, 80150, 'Sop Buntut'], 'acknowledged' => [50151, 80151, 'Nasi Goreng Kampung'], 'preparing' => [50152, 80152, 'Sop Buntut'], 'ready' => [50153, 80153, 'Nasi Goreng Kampung']];
        $this->kitchenOrder(7150, 9015, 'HOT-KDS', 'T15');
        foreach ($lines as [$sl, $kl, $name]) {
            $this->salesLine($sl, 9015, $name === 'Sop Buntut' ? 106 : 101, $name, 1);
            $this->kitchenLine($kl, 7150, $name, 1, 'HOT-KDS');
        }
        $this->collect(10);
        $w = array_map(fn ($l) => $this->work($l[1])->sole(), $lines);
        $this->ack('sim_hot', [$w['acknowledged']->id, $w['preparing']->id, $w['ready']->id], 'item');
        $this->act('sim_hot', 'start', [$w['preparing']]);
        $this->act('sim_hot', 'ready', [$w['ready']]);
        $this->advance(20);
        foreach ($lines as [$sl]) {
            $this->q()->table('tbl_sales_lines')->where('id', $sl)->update(['voidQuantity' => 1, 'voidReason' => 'Customer left', 'voidTime' => $this->now()]);
        }
        $this->updateBill(9015, []);
        $this->collect(10);
        $stages = [];
        $notices = [];
        foreach ($w as $k => $item) {
            $item->refresh();
            $stages[$k] = WorkItemEvent::query()->where('work_item_id', $item->id)->where('event', 'source_cancelled')->first()?->details['stage'] ?? null;
            $notices[$k] = $item->cancel_notice;
        }
        $this->check($s, 'stage recorded for each cancellation', $stages === ['pending' => 'before_ack', 'acknowledged' => 'after_ack', 'preparing' => 'during_prep', 'ready' => 'after_ready'], json_encode($stages));
        $this->check($s, 'confirmation required once work began, never assumed from Quinos', $notices === ['pending' => 'automatic', 'acknowledged' => 'required', 'preparing' => 'required', 'ready' => 'required'],
            json_encode($notices));
        $this->check($s, 'preparation history and completed work kept', $w['preparing']->status === 'preparing' && (float) $w['preparing']->qty_started === 1.0
            && $w['ready']->status === 'ready' && (float) $w['ready']->qty_ready === 1.0, "preparing {$w['preparing']->qty_started} started, ready {$w['ready']->qty_ready} ready");
        $card = $this->card('HOT', 7150);
        $this->check($s, 'cancellation notices shown first on the station card', ($card['state'] ?? null) === 'cancel_notice' && count($card['action_ids']['cancel_ack'] ?? []) === 3,
            'card ' . ($card['state'] ?? 'missing') . ', confirmable ' . count($card['action_ids']['cancel_ack'] ?? []));
        $this->act('sim_hot', 'cancel_ack', [$w['acknowledged'], $w['preparing']]);
        $this->advance(150, 30);
        $wf = app(WorkflowChecker::class)->run($this->now());
        $late = ExceptionCase::query()->where('code', 'WF_VOID_AFTER_PREP_START')->get()->pluck('details.work_item_id')->sort()->values()->all();
        $unack = ExceptionCase::query()->where('code', 'WF_CANCEL_NOTICE_UNACKNOWLEDGED')->whereNull('condition_cleared_at')->get()->pluck('details.work_item_id')->all();
        $this->check($s, 'workflow findings: cancelled after preparation started, notice not confirmed', $late === collect([$w['preparing']->id, $w['ready']->id])->sort()->values()->all()
            && $unack === [$w['ready']->id] && ExceptionCase::query()->where('code', 'TXN_VOID_AFTER_SEND')->count() >= 4,
            'WF_VOID_AFTER_PREP_START ' . json_encode($late) . ', unconfirmed ' . json_encode($unack) . ', ' . json_encode($wf['by_code'] ?? []));
        $waste = ExceptionFinding::query()->whereIn('exception_id', ExceptionCase::query()->where('code', 'WF_VOID_AFTER_PREP_START')->pluck('id'))->where('finding_code', 'WASTE_NOT_CLASSIFIED')->count();
        $this->check($s, 'no waste or financial loss inferred from progress', $waste === 2, "{$waste} WASTE_NOT_CLASSIFIED finding(s)");
        $this->act('sim_hot', 'cancel_ack', [$w['ready']]);
    }

    private function partialVoidEvidence(): void
    {
        $s = 'S16 partial void and duplicate cancellation evidence';
        $this->bill(9016, 'T16');
        $this->salesLine(50160, 9016, 101, 'Nasi Goreng Kampung', 4);
        $this->salesLine(50161, 9016, 107, 'Jus Alpukat', 1);
        $this->kitchenOrder(7160, 9016, 'HOT-KDS', 'T16');
        $this->kitchenLine(80160, 7160, 'Nasi Goreng Kampung', 4, 'HOT-KDS');
        $this->kitchenOrder(7161, 9016, 'BAR-KDS', 'T16');
        $this->kitchenLine(80161, 7161, 'Jus Alpukat', 1, 'BAR-KDS');
        $this->collect(10);
        $w = $this->work(80160)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        $this->act('sim_hot', 'ready', [$w], 1);
        $this->advance(20);
        // One void of 2, described three times by Quinos.
        $this->q()->table('tbl_sales_lines')->where('id', 50160)->update(['voidQuantity' => 2, 'voidReason' => 'Changed order', 'voidTime' => $this->now()]);
        $this->salesLine(50162, 9016, 101, 'Nasi Goreng Kampung', -2, ['voidReason' => 'Changed order']);
        $this->updateBill(9016, []);
        $this->kitchenOrder(7162, 9016, 'HOT-KDS', 'T16');
        $this->kitchenLine(80162, 7162, 'Nasi Goreng Kampung', -2, 'HOT-KDS');
        // A void send with no voidQuantity anywhere: cannot be attributed.
        $this->kitchenOrder(7163, 9016, 'BAR-KDS', 'T16');
        $this->kitchenLine(80163, 7163, 'Jus Alpukat', -1, 'BAR-KDS');
        $this->collect(10);
        $this->collect(10);
        $item = $this->card('HOT', 7160)['items'][0] ?? null;
        $cancelled = WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_cancelled')->get();
        $this->check($s, 'the cancelled quantity is deducted once (4 − 2 = 2, not 0)', (float) ($item['progress']['active'] ?? -1) === 2.0 && $cancelled->count() === 1
            && (float) $cancelled->first()->quantity === 2.0, 'active ' . ($item['progress']['active'] ?? '?') . ', cancelled events ' . $cancelled->count());
        $this->act('sim_hot', 'cancel_ack', [$w]);
        $exceeds = $this->act('sim_hot', 'ready', [$w], 2);
        $this->act('sim_hot', 'ready', [$w]);
        $this->check($s, 'completion cannot exceed the effective active quantity', $this->res($exceeds) === 'quantity_exceeds' && $w->refresh()->status === 'ready' && (float) $w->qty_ready === 2.0,
            $this->res($exceeds) . ", then {$w->status} {$w->qty_ready}");
        $this->advance(330, 30);
        app(WorkflowChecker::class)->run($this->now());
        $un = ExceptionCase::query()->where('code', 'WF_VOID_UNATTRIBUTED')->get();
        $this->check($s, 'a void send no voidQuantity explains is surfaced, not applied', $un->count() === 1 && str_contains((string) $un->first()->details['description'], 'Jus')
            && $this->work(80161)->sole()->cancel_notice === null, $un->pluck('title')->implode('; ') ?: 'none');
    }

    private function billMovements(): void
    {
        $s = 'S17 bill transfers and uncertain bill movements';
        $this->bill(9017, 'T17');
        $this->salesLine(50170, 9017, 101, 'Nasi Goreng Kampung', 1);
        $this->salesLine(50171, 9017, 106, 'Sop Buntut', 2);
        $this->kitchenOrder(7170, 9017, 'HOT-KDS', 'T17');
        $this->kitchenLine(80170, 7170, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenLine(80171, 7170, 'Sop Buntut', 2, 'HOT-KDS');
        $this->collect(10);
        $full = $this->work(80170)->sole();
        $part = $this->work(80171)->sole();
        $this->act('sim_hot', 'ack_start', [$full, $part]);
        $this->act('sim_hot', 'ready', [$part]);
        $this->advance(20);
        $this->bill(9018, 'T18');
        $this->q()->table('tbl_sales_lines')->where('id', 50170)->update(['sales_id' => 9018]);                // full transfer: same line, new bill
        $this->q()->table('tbl_sales_lines')->where('id', 50171)->update(['quantity' => 1]);                   // partial transfer: quantity falls...
        $this->salesLine(50172, 9018, 106, 'Sop Buntut', 1);                                                    // ...and a new line appears elsewhere
        $this->updateBill(9017, []);
        $this->collect(10);
        $this->collect(10);
        $full->refresh();
        $part->refresh();
        $moved = collect($this->card('HOT', 7170)['items'] ?? [])->firstWhere('work_item_id', $full->id)['moved'] ?? null;
        $this->check($s, 'reliable transfer keeps progress, shown as moved', $full->status === 'preparing' && ! $full->needs_review && ($moved['state'] ?? null) === 'reliable'
            && (int) ($moved['bill'] ?? 0) === 9018, 'moved ' . json_encode($moved));
        $this->check($s, 'uncertain movement: progress not moved, supervisor review raised', $part->needs_review && $part->status === 'ready' && (float) $part->qty_ready === 2.0,
            'needs_review ' . json_encode($part->needs_review) . ", {$part->status} {$part->qty_ready}");
        app(WorkflowChecker::class)->run($this->now());
        $ex = ExceptionCase::query()->where('code', 'WF_SOURCE_IDENTITY_UNCERTAIN')->get()->first(fn ($e) => (int) ($e->details['work_item_id'] ?? 0) === $part->id);
        $this->check($s, 'uncertain identity surfaced in the Exception Centre', $ex !== null, $ex?->title ?? 'none');
        $r = $this->correct('sim_supervisor', $part, ['status' => 'ready', 'qty_started' => 1, 'qty_ready' => 1, 'resolve_review' => true], 'One soup moved to T18 with the guest');
        app(WorkflowChecker::class)->run($this->now());
        $this->check($s, 'a supervisor resolves the review with a reason; the exception clears and stays linked', ($r['result'] ?? null) === 'corrected' && ! $part->refresh()->needs_review
            && $ex?->refresh()->condition_cleared_at !== null, ($r['result'] ?? '?') . ' ' . ($r['message'] ?? '') . ', exception ' . ($ex?->status ?? '—'));
    }

    private function concurrentStaff(): void
    {
        $s = 'S18 two staff on one order, repeated and stale submissions';
        $this->advance(20);
        $this->bill(9019, 'T19');
        $this->salesLine(50190, 9019, 101, 'Nasi Goreng Kampung', 3);
        $this->kitchenOrder(7190, 9019, 'HOT-KDS', 'T19');
        $this->kitchenLine(80190, 7190, 'Nasi Goreng Kampung', 3, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80190)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        $v = (int) $w->refresh()->version;
        $a = $this->act('sim_hot', 'ready', [$w], 1, 'sim-tap-a', $v);
        $b = $this->act('sim_hot2', 'ready', [$w], 1, 'sim-tap-b', $v);
        $again = $this->act('sim_hot', 'ready', [$w], 1, 'sim-tap-a', $v);
        $w->refresh();
        $this->check($s, 'second staff member on an older screen is refused as stale and told who changed it', $this->res($a) === 'partially_ready' && $this->res($b) === 'stale'
            && ($b['results'][0]['by'] ?? null) === 'Sim Hot Cook', $this->res($a) . ' / ' . $this->res($b) . ' by ' . ($b['results'][0]['by'] ?? '—'));
        $this->check($s, 'a repeated submission is saved once', $this->res($again) === 'duplicate' && (float) $w->qty_ready === 1.0
            && WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'partially_ready')->count() === 1, $this->res($again) . ", ready {$w->qty_ready}");
        $b2 = $this->act('sim_hot2', 'ready', [$w], 2, 'sim-tap-b2', (int) $w->version);
        $stale = $this->correct('sim_supervisor', $w, ['status' => 'preparing', 'qty_started' => 3, 'qty_ready' => 1], 'Recount at the pass', $v);
        $this->check($s, 'after refreshing the second cook completes; a stale correction is refused', $this->res($b2) === 'ready' && ($stale['result'] ?? null) === 'stale',
            $this->res($b2) . ', correction ' . ($stale['result'] ?? '?'));
    }

    private function outageDuringPreparation(): void
    {
        $s = 'S19 collector outage during preparation';
        $this->advance(20);
        $this->bill(9020, 'T20');
        $this->salesLine(50200, 9020, 106, 'Sop Buntut', 2);
        $this->kitchenOrder(7200, 9020, 'HOT-KDS', 'T20');
        $this->kitchenLine(80200, 7200, 'Sop Buntut', 2, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80200)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        // The collector stops; Quinos voids one portion meanwhile.
        $this->tick(60);
        $this->q()->table('tbl_sales_lines')->where('id', 50200)->update(['voidQuantity' => 1, 'voidReason' => 'Changed order', 'voidTime' => $this->now()]);
        $this->updateBill(9020, []);
        $this->tick(360);
        $feed = $this->feed('HOT');
        $during = $this->act('sim_hot', 'ready', [$w], 1);
        $this->check($s, 'during the outage the screen says data is not current; the void is not invented; portal actions still record',
            $feed['health']['collector']['state'] === 'stale' && $w->refresh()->cancel_notice === null && $this->res($during) === 'partially_ready',
            'collector ' . $feed['health']['collector']['state'] . ', notice ' . json_encode($w->cancel_notice) . ', ready ' . $this->res($during));
        $this->collect(0);   // recovery
        $this->collect(10);
        $w->refresh();
        $this->check($s, 'after recovery the cancellation is observed and needs confirmation; progress kept', $w->cancel_notice === 'required' && (float) $w->qty_ready === 1.0,
            'notice ' . json_encode($w->cancel_notice) . ', ready ' . $w->qty_ready);
        $this->act('sim_hot', 'cancel_ack', [$w]);
    }

    private function screenReconnect(): void
    {
        $s = 'S20 screen reconnect and browser refresh';
        $this->advance(20);
        $this->bill(9021, 'T21');
        $this->salesLine(50210, 9021, 101, 'Nasi Goreng Kampung', 1);
        $this->kitchenOrder(7210, 9021, 'HOT-KDS', 'T21');
        $this->kitchenLine(80210, 7210, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80210)->sole();
        $u = $this->staff['sim_hot'];
        $prep = app(Preparation::class);
        $events = WorkItemEvent::query()->count();
        $first = $prep->receipts($u, new StationAccess($u), [$w->id], $this->now());
        $v = (int) $w->refresh()->version;
        $this->advance(30);
        $reload = $prep->receipts($u, new StationAccess($u), [$w->id], $this->now());   // the page was reloaded: its receipts are sent again
        $this->check($s, 'a receipt is stored once per item, not per poll or reload, and is not an acknowledgement', $first === 1 && $reload === 0 && $w->refresh()->status === 'pending'
            && WorkItemEvent::query()->count() === $events && (int) $w->version === $v, "first {$first}, after reload {$reload}, status {$w->status}");
        // A tap sent just before the connection dropped is retried after reconnecting with the same request id.
        $r1 = $this->act('sim_hot', 'ack_start', [$w], null, 'sim-reconnect-1', $v);
        $r2 = $this->act('sim_hot', 'ack_start', [$w], null, 'sim-reconnect-1', $v);
        $this->check($s, 'a retried tap after reconnecting is saved once', $this->res($r1) === 'acknowledged_started' && $this->res($r2) === 'duplicate', $this->res($r1) . ' / ' . $this->res($r2));
    }

    private function rollingCause(): void
    {
        $s = 'S21 rolling station-cause window';
        $this->advance(20);
        $this->bill(9022, 'T22');
        $this->salesLine(50220, 9022, 102, 'Es Teh Manis', 1);
        $this->kitchenOrder(7220, 9022, 'BAR-KDS', 'T22');
        $this->kitchenLine(80220, 7220, 'Es Teh Manis', 1, 'BAR-KDS');
        $this->collect(10);
        $this->advance(180, 30);
        $this->salesLine(50221, 9022, 107, 'Jus Alpukat', 1);
        $this->kitchenOrder(7221, 9022, 'BAR-KDS', 'T22');
        $this->kitchenLine(80221, 7221, 'Jus Alpukat', 1, 'BAR-KDS');
        $this->collect(10);
        $this->advance(330, 30);
        app(AcknowledgementChecker::class)->run($this->now());
        $ex = ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->get()->filter(fn ($e) => in_array((int) $e->details['kitchen_order'], [7220, 7221], true));
        $parent = $ex->pluck('parent_exception_id')->filter()->unique();
        $this->check($s, 'two unacknowledged sends three minutes apart are one station cause', $ex->count() === 2 && $parent->count() === 1
            && ExceptionCase::query()->find($parent->first())?->code === 'MONITOR_CAUSE', $ex->count() . ' exception(s), ' . $parent->count() . ' parent(s)');
        $this->act('sim_bar', 'ack_start', $this->work(80220)->merge($this->work(80221))->all());
    }

    private function accountMatrix(): void
    {
        $s = 'S22 restricted, display-only and supervisor accounts';
        $this->bill(9023, 'T23');
        $this->salesLine(50230, 9023, 101, 'Nasi Goreng Kampung', 1);
        $this->kitchenOrder(7230, 9023, 'HOT-KDS', 'T23');
        $this->kitchenLine(80230, 7230, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80230)->sole();
        $actions = fn (string $u) => (new StationAccess($this->staff[$u]))->actionsAt($this->stations['HOT']->id);
        $viewer = $this->act('sim_viewer', 'ack_start', [$w]);
        $restricted = $this->act('sim_restricted', 'ack_start', [$w]);
        $this->check($s, 'display-only account cannot change anything', ! in_array(true, $actions('sim_viewer'), true) && $this->res($viewer) === 'not_permitted', json_encode($actions('sim_viewer')));
        $this->check($s, 'acknowledge-only account may acknowledge but not prepare', $actions('sim_restricted')['acknowledge'] && ! $actions('sim_restricted')['start']
            && $this->res($restricted) === 'not_permitted' && $w->refresh()->status === 'pending', json_encode($actions('sim_restricted')));
        $this->ack('sim_restricted', [$w->id], 'item');
        $this->act('sim_hot', 'ready', [$w]);
        $cookCorrect = $this->correct('sim_hot', $w, ['status' => 'preparing', 'qty_started' => 1, 'qty_ready' => 0], 'Not ready yet after all');
        $supCorrect = $this->correct('sim_supervisor', $w, ['status' => 'preparing', 'qty_started' => 1, 'qty_ready' => 0], 'Plate returned to the pass');
        $this->check($s, 'only a supervisor may reopen, with a reason, and the earlier record stays', ($cookCorrect['result'] ?? null) === 'not_permitted' && ($supCorrect['result'] ?? null) === 'reopened'
            && WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'ready')->exists(), ($cookCorrect['result'] ?? '?') . ' / ' . ($supCorrect['result'] ?? '?'));
    }

    // ── Phase 5: recovery (S23-S30) ──────────────────────────────────────────────────

    private function recoveryWatch(): void
    {
        $app = (string) config('kitchen.app_connection');
        DB::listen(function ($q) use ($app) {
            if ($this->inRecovery && $q->connectionName !== $app) {
                $this->recoveryForeign++;
            }
        });
    }

    private function recoverMissingTicket(): void
    {
        $s = 'S23 missing ticket with valid evidence, several items and modifiers';
        $this->advance(20);
        $this->bill(9030, 'T30');
        $this->salesLine(50300, 9030, 101, 'Nasi Goreng Kampung', 2, ['remark' => 'Tidak pedas']);
        $this->salesLine(50301, 9030, 201, 'Extra Telur', 2, ['parent_id' => 50300]);
        $this->salesLine(50302, 9030, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7300, 9030, 'HOT-KDS', 'T30');
        $this->kitchenLine(80300, 7300, 'Nasi Goreng Kampung', 2, 'HOT-KDS', 0, ['modifiers' => 'Tanpa Bawang']);
        $this->kitchenLine(80301, 7300, 'Extra Telur', 2, 'HOT-KDS', 0, ['parent_id' => 80300]);
        $this->kitchenLine(80302, 7300, 'Tidak pedas', 1, 'HOT-KDS');
        $this->kitchenLine(80303, 7300, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $nasi = $this->work(80300)->sole();
        $sop = $this->work(80303)->sole();
        $before = $this->workState();

        [$r, $x] = $this->ask('sim_hot', 7300, 'HOT', [$nasi, $sop]);
        $roles = $x?->lines()->orderBy('id')->pluck('role')->all();
        $this->check($s, 'the station requests one send, chosen lines; modifiers and the instruction travel with their item', $r === 'ok' && $x->status === 'requested'
            && ! $x->requires_review && $roles === ['item', 'modifier', 'instruction', 'item'], "{$r}, " . json_encode($roles));
        $cook = $this->step('sim_hot', $x, 'authorise');
        $auth = $this->step('sim_supervisor', $x, 'authorise');
        $this->check($s, 'a cook cannot authorise; a supervisor does', $cook === 'not_permitted' && $auth === 'authorised', "{$cook} / {$auth}");
        $gen = $this->step('sim_supervisor', $x, 'generate', ['width' => 58]);
        $hand = $this->step('sim_supervisor', $x, 'handoff');
        $x->refresh();
        $doc = $x->document;
        $this->check($s, 'the frozen 58 mm copy carries both items, the modifiers and the instruction; the handoff is simulated', $gen === 'document_generated' && $hand === 'handed_off'
            && $x->handoff_channel === 'simulated' && count($doc['items']) === 2 && count($doc['items'][0]['followers']) === 2 && in_array('Tanpa Bawang', $doc['items'][0]['modifiers'], true)
            && (int) $x->paper_width === 58, "{$gen}/{$hand}, channel {$x->handoff_channel}, " . count($doc['items'] ?? []) . ' item(s)');
        $rec = $this->step('sim_hot', $x, 'receipt', ['note' => 'Sim Hot Cook took the copy from the HOT pass.']);
        $ev = RecoveryEvent::query()->where('attempt_id', $x->id)->where('event', 'receipt_reported')->first();
        $this->check($s, 'the receipt names who, when and what they said (human reported)', $rec === 'receipt_reported' && $ev?->evidence_class === 'human_reported'
            && (int) $ev->actor_id === $this->staff['sim_hot']->id && $ev->created_at !== null && str_contains((string) $ev->statement, 'HOT pass'), $rec);
        $this->check($s, 'recovery changed no preparation, acknowledgement or quantity', $this->workState() === $before, 'work items compared before and after');
    }

    private function recoverPerStation(): void
    {
        $s = 'S24 one send at two stations';
        $this->advance(20);
        $this->bill(9031, 'T31');
        $this->salesLine(50310, 9031, 103, 'Mixed Platter', 1);
        $this->kitchenOrder(7310, 9031, 'HOT-KDSBAR-KDS', 'T31');
        $this->kitchenLine(80310, 7310, 'Mixed Platter', 1, 'HOT-KDSBAR-KDS');
        $this->collect(10);
        $w = $this->work(80310);
        $hot = $w->firstWhere('station_key', $this->stations['HOT']->id);
        $bar = $w->firstWhere('station_key', $this->stations['BAR']->id);
        [$cross] = $this->ask('sim_bar', 7310, 'HOT', [$hot]);
        [$wrong] = $this->ask('sim_bar', 7310, 'BAR', [$hot]);
        [$rb, $xb] = $this->ask('sim_bar', 7310, 'BAR', [$bar]);
        [$rh, $xh] = $this->ask('sim_hot', 7310, 'HOT', [$hot]);
        $this->check($s, 'each station recovers its own copy; another station\'s line or station is refused', $cross === 'out_of_scope' && $wrong === 'blocked' && $rb === 'ok' && $rh === 'ok'
            && $xb->case_id !== $xh->case_id, "BAR at HOT {$cross}, HOT line under BAR {$wrong}, BAR {$rb}, HOT {$rh}");
        $this->step('sim_supervisor', $xb, 'authorise');
        $this->check($s, 'the authorised destination is the original station, never redirected', (int) $xb?->refresh()->destination_station_id === $this->stations['BAR']->id
            && ($xb->document['station']['code'] ?? null) === 'BAR', 'destination ' . $xb?->destination_station_id);
    }

    private function recoverPartialAndCancelled(): void
    {
        $s = 'S25 partial preparation, cancelled and partially cancelled lines';
        $this->advance(20);
        $this->bill(9032, 'T32');
        $this->salesLine(50320, 9032, 101, 'Nasi Goreng Kampung', 3);
        $this->salesLine(50321, 9032, 106, 'Sop Buntut', 2);
        $this->kitchenOrder(7320, 9032, 'HOT-KDS', 'T32');
        $this->kitchenLine(80320, 7320, 'Nasi Goreng Kampung', 3, 'HOT-KDS');
        $this->kitchenLine(80321, 7320, 'Sop Buntut', 2, 'HOT-KDS');
        $this->collect(10);
        $nasi = $this->work(80320)->sole();
        $sop = $this->work(80321)->sole();
        $this->act('sim_hot', 'ack_start', [$nasi]);
        $this->act('sim_hot', 'ready', [$nasi], 1);
        $this->q()->table('tbl_sales_lines')->where('id', 50321)->update(['voidQuantity' => 2, 'voidReason' => 'Out of stock', 'voidTime' => $this->now()]);
        $this->updateBill(9032, []);
        $this->collect(10);
        [$both] = $this->ask('sim_hot', 7320, 'HOT', [$nasi, $sop->refresh()]);
        [$r, $x] = $this->ask('sim_hot', 7320, 'HOT', [$nasi->refresh()]);
        $this->check($s, 'a cancelled line is blocked; recorded preparation needs a supervisor review', $both === 'blocked' && $r === 'ok' && $x->requires_review
            && isset($x->review_reasons['preparation_recorded']), "with Sop Buntut {$both}; Nasi Goreng {$r}, review " . json_encode(array_keys($x?->review_reasons ?? [])));
        $early = $this->step('sim_manager', $x, 'authorise');
        $this->step('sim_supervisor', $x, 'review', ['note' => 'HOT: one plate out, two still cooking.']);
        $auth = $this->step('sim_manager', $x, 'authorise');
        $it = $x?->refresh()->document['items'][0] ?? [];
        $this->check($s, 'authorised only after the review; the copy keeps sent, active and recorded progress apart', $early === 'review_required' && $auth === 'authorised'
            && [(float) ($it['quantity_sent'] ?? 0), (float) ($it['quantity_active'] ?? 0), (float) ($it['qty_started'] ?? 0), (float) ($it['qty_ready'] ?? 0)] === [3.0, 3.0, 3.0, 1.0],
            "{$early} / {$auth}");

        $this->bill(9033, 'T33');
        $this->salesLine(50330, 9033, 101, 'Nasi Goreng Kampung', 2);
        $this->kitchenOrder(7330, 9033, 'HOT-KDS', 'T33');
        $this->kitchenLine(80330, 7330, 'Nasi Goreng Kampung', 2, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80330)->sole();
        $this->ack('sim_hot', [$w->id], 'item');
        $this->q()->table('tbl_sales_lines')->where('id', 50330)->update(['voidQuantity' => 1, 'voidReason' => 'Guest changed order', 'voidTime' => $this->now()]);
        $this->updateBill(9033, []);
        $this->collect(10);
        [$unconfirmed] = $this->ask('sim_hot', 7330, 'HOT', [$w->refresh()]);
        $this->act('sim_hot', 'cancel_ack', [$w]);
        [$r2, $x2] = $this->ask('sim_hot', 7330, 'HOT', [$w->refresh()]);
        $this->step('sim_supervisor', $x2, 'authorise');
        $it2 = $x2?->refresh()->document['items'][0] ?? [];
        $this->check($s, 'a partial cancellation waits for the station\'s confirmation; the copy shows 1 active of 2 sent', $unconfirmed === 'blocked' && $r2 === 'ok'
            && (float) ($it2['quantity_active'] ?? 0) === 1.0 && (float) ($it2['quantity_sent'] ?? 0) === 2.0 && ! empty($it2['partially_cancelled']), "{$unconfirmed} then {$r2}");
    }

    private function recoverStaleAndUncertain(): void
    {
        $s = 'S26 stale collector data and uncertain routing';
        $this->advance(20);
        $this->bill(9034, 'T34');
        $this->salesLine(50340, 9034, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7340, 9034, 'HOT-KDS', 'T34');
        $this->kitchenLine(80340, 7340, 'Sop Buntut', 1, 'HOT-KDS');
        $this->bill(9035, 'T35');
        $this->salesLine(50350, 9035, 108, 'Sate Ayam', 2);
        $this->kitchenOrder(7350, 9035, 'GRILL-KDS', 'T35');
        $this->kitchenLine(80350, 7350, 'Sate Ayam', 2, 'GRILL-KDS');
        $this->collect(10);
        $sop = $this->work(80340)->sole();
        $later = Carbon::now()->addSeconds(400)->format('Y-m-d H:i:s');   // as if the collector had stopped 400 s ago
        $o = SourceOrder::query()->where('quinos_kitchen_order_id', 7340)->firstOrFail();
        $a = app(RecoveryEvidence::class)->assess($o, $this->stations['HOT']->id, [$sop->id], $later);
        [$stale] = $this->ask('sim_hot', 7340, 'HOT', [$sop], [], null, $later);
        $this->check($s, 'stale source evidence blocks the request', isset($a['send_blocks']['stale_source']) && $stale === 'blocked', $stale);
        $sate = $this->work(80350)->first();
        $g = SourceOrder::query()->where('quinos_kitchen_order_id', 7350)->firstOrFail();
        $ga = app(RecoveryEvidence::class)->assess($g, WorkItem::UNASSIGNED, $sate ? [$sate->id] : [], $this->now());
        $direct = $sate === null ? 'no work item' : $this->rec(fn () => $this->recovery()->request($this->staff['sim_hot'], $g, WorkItem::UNASSIGNED, [$sate->id],
            ['method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'Never printed anywhere.', 'preview_hash' => $ga['hash']], $this->rid(), $this->now()));
        $this->check($s, 'an unassigned line (ambiguous routing) is never recovered to a guessed station', $sate !== null && (int) $sate->station_key === WorkItem::UNASSIGNED
            && isset($ga['send_blocks']['no_station'], $ga['items'][$sate->id]['blocks']['ambiguous_routing']) && ! $ga['can_request'] && $direct === 'out_of_scope',
            'station ' . ($sate?->station_key ?? '—') . ', direct request ' . $direct);
    }

    private function recoverSourceChanges(): void
    {
        $s = 'S27 source change between preview, authorisation and handoff';
        $this->advance(20);
        $this->bill(9036, 'T36');
        $this->salesLine(50360, 9036, 101, 'Nasi Goreng Kampung', 2);
        $this->kitchenOrder(7360, 9036, 'HOT-KDS', 'T36');
        $this->kitchenLine(80360, 7360, 'Nasi Goreng Kampung', 2, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80360)->sole();
        $o = SourceOrder::query()->where('quinos_kitchen_order_id', 7360)->firstOrFail();
        $preview = app(RecoveryEvidence::class)->assess($o, $this->stations['HOT']->id, [$w->id], $this->now())['hash'];
        $this->ack('sim_hot', [$w->id], 'item');
        [$old] = $this->ask('sim_hot', 7360, 'HOT', [$w->refresh()], ['preview_hash' => $preview]);
        [$r, $x] = $this->ask('sim_hot', 7360, 'HOT', [$w]);
        $this->check($s, 'a preview from before the acknowledgement is refused; a fresh one is accepted', $old === 'stale_preview' && $r === 'ok', "{$old} / {$r}");

        $this->q()->table('tbl_sales_lines')->where('id', 50360)->update(['voidQuantity' => 1, 'voidReason' => 'Guest changed order', 'voidTime' => $this->now()]);
        $this->updateBill(9036, []);
        $this->collect(10);
        $blocked = $this->step('sim_supervisor', $x, 'authorise');
        $this->act('sim_hot', 'cancel_ack', [$w->refresh()]);
        $changed = $this->step('sim_supervisor', $x, 'authorise');
        $fresh = app(RecoveryEvidence::class)->assess($o, $this->stations['HOT']->id, [$w->id], $this->now())['hash'];
        $refresh = $this->step('sim_hot', $x, 'refresh', ['hash' => $fresh]);
        $auth = $this->step('sim_supervisor', $x, 'authorise');
        $this->check($s, 'revalidated at authorisation: blocked while the notice waits, then "source changed" until the preview is refreshed',
            $blocked === 'blocked' && $changed === 'source_changed' && $refresh === 'preview_refreshed' && $auth === 'authorised', "{$blocked} / {$changed} / {$refresh} / {$auth}");

        $this->step('sim_supervisor', $x, 'generate', ['width' => 80]);
        $frozen = $x?->refresh()->document;
        $this->act('sim_hot', 'start', [$w->refresh()]);
        $hand = $this->step('sim_supervisor', $x, 'handoff');
        $x?->refresh();
        $this->check($s, 'revalidated before handoff: superseded, nothing handed off, the authorised ticket unchanged', $hand === 'superseded' && $x?->status === 'superseded'
            && $x->handed_off_at === null && $x->document === $frozen, "{$hand}, status " . $x?->status);
    }

    private function recoverDuplicates(): void
    {
        $s = 'S28 duplicate and overlapping requests, concurrent supervisors';
        $this->advance(20);
        $this->bill(9037, 'T37');
        $this->salesLine(50370, 9037, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7370, 9037, 'HOT-KDS', 'T37');
        $this->kitchenLine(80370, 7370, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80370)->sole();
        [, $a] = $this->ask('sim_hot', 7370, 'HOT', [$w], [], 'sim-recovery-same');
        [, $b] = $this->ask('sim_hot', 7370, 'HOT', [$w], [], 'sim-recovery-same');
        [$overlap] = $this->ask('sim_hot2', 7370, 'HOT', [$w]);
        $this->check($s, 'a repeated submission is one attempt; an overlapping request is refused', $a !== null && $b !== null && $a->id === $b->id && $overlap === 'overlapping'
            && RecoveryAttempt::query()->where('case_id', $a->case_id)->count() === 1, $overlap);
        $seen = (int) $a?->refresh()->version;
        $first = $this->step('sim_supervisor', $a, 'authorise', [], $seen);
        $second = $this->step('sim_manager', $a, 'reject', ['note' => 'Ticket found after all.'], $seen);
        $this->check($s, 'two supervisors on one request: one decision applies, the other is refused as stale', $first === 'authorised' && $second === 'stale'
            && RecoveryEvent::query()->where('attempt_id', $a?->id)->whereIn('event', ['authorised', 'rejected'])->count() === 1, "{$first} / {$second}");
        $g1 = $this->step('sim_supervisor', $a, 'generate', ['width' => 80], null, 'sim-recovery-gen');
        $g2 = $this->step('sim_supervisor', $a, 'generate', ['width' => 80], $seen + 1, 'sim-recovery-gen');
        $h = $this->step('sim_supervisor', $a, 'handoff');
        $h2 = $this->step('sim_supervisor', $a, 'handoff');
        $this->check($s, 'a repeated action is saved once; a handoff is never retried', $g1 === 'document_generated' && $g2 === 'duplicate' && $h === 'handed_off' && $h2 === 'already_handed_off',
            "{$g1} / {$g2} / {$h} / {$h2}");

        $s = 'S29 unknown print outcome and a repeat with explicit approval';
        $expired = $this->recovery()->expireHandoffs(Carbon::now()->addMinutes((int) config('kitchen.recovery.outcome_unknown_after_minutes', 10) + 1)->format('Y-m-d H:i:s'));
        $ev = RecoveryEvent::query()->where('attempt_id', $a?->id)->where('event', 'outcome_unknown')->first();
        $this->check($s, 'no receipt reported in time: outcome unknown, inferred by the system', $expired >= 1 && $a?->refresh()->status === 'outcome_unknown'
            && $ev?->evidence_class === 'inferred' && $ev->actor_id === null, "expired {$expired}, status " . $a?->status);
        // Phase 5A: an overlapping copy within the cooldown is refused outright, even with a confirmed reason (no override account here).
        [$cool] = $this->ask('sim_hot', 7370, 'HOT', [$w], ['repeat' => true, 'reason_code' => 'not_received', 'reason_text' => 'Nobody at HOT found the first copy.']);
        $this->check($s, 'an overlapping copy within the two-minute cooldown is refused', $cool === 'cooldown', $cool);
        $this->advance((int) config('kitchen.recovery.cooldown_seconds', 120) + 1);
        [$plain] = $this->ask('sim_hot', 7370, 'HOT', [$w]);
        [$same] = $this->ask('sim_hot', 7370, 'HOT', [$w], ['repeat' => true]);
        [$r, $x] = $this->ask('sim_hot', 7370, 'HOT', [$w], ['repeat' => true, 'reason_code' => 'not_received', 'reason_text' => 'Nobody at HOT found the first copy.']);
        $this->check($s, 'a repeat needs explicit confirmation and a new reason, and is reviewed', $plain === 'repeat_requires_confirmation' && $same === 'repeat_reason' && $r === 'ok'
            && $x->is_repeat && $x->requires_review && (int) $x->repeat_of_id === $a?->id, "{$plain} / {$same} / {$r}");
        $this->step('sim_supervisor', $x, 'review', ['note' => 'HOT confirms no copy arrived.']);
        $unconfirmed = $this->step('sim_manager', $x, 'authorise');
        $confirmed = $this->step('sim_manager', $x, 'authorise', ['confirm' => true]);
        $this->check($s, 'the repeat is authorised only explicitly and is marked copy 2 · REPEAT', $unconfirmed === 'repeat_requires_confirmation' && $confirmed === 'authorised'
            && (int) ($x?->refresh()->document['copy_number'] ?? 0) === 2 && ! empty($x->document['is_repeat']), "{$unconfirmed} / {$confirmed}");
    }

    private function recoverRestricted(): void
    {
        $s = 'S30 restricted accounts, Quinos reprint record and no Quinos access';
        $this->advance(20);
        $this->bill(9038, 'T38');
        $this->salesLine(50380, 9038, 101, 'Nasi Goreng Kampung', 1);
        $this->kitchenOrder(7380, 9038, 'HOT-KDS', 'T38');
        $this->kitchenLine(80380, 7380, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80380)->sole();
        [$viewer] = $this->ask('sim_viewer', 7380, 'HOT', [$w]);
        [$restricted] = $this->ask('sim_restricted', 7380, 'HOT', [$w]);
        [$r, $x] = $this->ask('sim_hot', 7380, 'HOT', [$w], ['method' => 'quinos_reprint']);
        $viewerAuth = $this->step('sim_viewer', $x, 'authorise');
        $cookHand = $this->step('sim_hot', $x, 'handoff', ['note' => 'I will press it.']);
        $this->check($s, 'view-only and acknowledge-only accounts cannot request; a cook cannot authorise or hand off', $viewer === 'not_permitted' && $restricted === 'not_permitted'
            && $r === 'ok' && $viewerAuth === 'not_permitted' && $cookHand === 'not_permitted', "{$viewer} / {$restricted} / {$viewerAuth} / {$cookHand}");
        $this->step('sim_supervisor', $x, 'authorise');
        $noDoc = $this->step('sim_supervisor', $x, 'generate', ['width' => 80]);
        $release = $this->step('sim_supervisor', $x, 'handoff', ['note' => 'Sim Supervisor presses Reprint at POS-1.']);
        $barConfirm = $this->step('sim_bar', $x, 'receipt', ['note' => 'Seen a copy somewhere at the bar.']);
        $this->check($s, 'a Quinos reprint is released to staff (reported, not invoked); BAR cannot confirm a HOT copy', $noDoc === 'invalid_status' && $release === 'released_for_quinos_reprint'
            && $x?->refresh()->handoff_channel === 'quinos_pos' && $barConfirm === 'out_of_scope', "{$noDoc} / {$release} / {$barConfirm}");
        $this->q()->table('tbl_activity_logs')->insert(['id' => $this->nextId('tbl_activity_logs', 60000), 'description' => 'Reprint order 1 Nasi Goreng Kampung', 'salesId' => 9038,
            'location' => 'POS-1', 'date' => $this->now(), 'employee_id' => 7, 'type' => 1]);
        $this->collect(10);
        $ev = ActivityEvent::query()->where('event_type', 'reprint_order')->where('quinos_sales_id', 9038)->first();
        $link = $ev ? $this->step('sim_supervisor', $x, 'link', ['activity' => $ev->id]) : 'no activity collected';
        $this->check($s, 'the collected Quinos "Reprint order" entry is linked as system evidence, not as a receipt', $link === 'quinos_activity_linked'
            && $x?->refresh()->status === 'handed_off' && (int) $x->quinos_activity_event_id === (int) $ev?->id, $link);
        $this->check($s, 'no recovery call queried any connection other than the application database', $this->recoveryForeign === 0, $this->recoveryForeign . ' foreign quer(ies)');
    }

    // ── Phase 6A: Expo coordination (S31-S40) ────────────────────────────────────────

    private function expo(string $username = 'sim_supervisor', array $opt = []): array
    {
        $a = new ExpoAccess($this->staff[$username]);

        return app(ExpoFeed::class)->build($a->allStations() ? null : $a->stationIds(), $opt + ['links' => $a->links(), 'supervisor' => $a->canSupervise()], $this->now());
    }

    /** @return list<array<string, mixed>> Expo groups of one send */
    private function expoGroups(int $kitchenOrder, string $username = 'sim_supervisor'): array
    {
        return array_values(array_filter($this->expo($username)['groups'], fn ($g) => $g['send']['quinos_kitchen_order_id'] === $kitchenOrder));
    }

    private function expoState(int $kitchenOrder, string $mode = 'together'): ?string
    {
        foreach ($this->expoGroups($kitchenOrder) as $g) {
            if ($g['release']['mode'] === $mode) {
                return $g['state'];
            }
        }

        return null;
    }

    private function setting(string $key, ?int $value, ?string $station = null): void
    {
        app(KitchenSettings::class)->set($this->staff['sim_supervisor'], $key, $value, $station ? $this->stations[$station]->id : null, 'Simulation scenario setting', null);
    }

    private function expoSingleAndShared(): void
    {
        $s = 'S31 single-station and multi-station orders, one item at two stations';
        $this->advance(20);
        $this->bill(9040, 'T40');
        $this->salesLine(50400, 9040, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7400, 9040, 'HOT-KDS', 'T40');
        $this->kitchenLine(80400, 7400, 'Sop Buntut', 1, 'HOT-KDS');
        $this->bill(9041, 'T41');
        $this->salesLine(50410, 9041, 103, 'Mixed Platter', 2);
        $this->salesLine(50411, 9041, 101, 'Nasi Goreng Kampung', 1, ['remark' => 'Tanpa sambal']);
        $this->kitchenOrder(7410, 9041, 'HOT-KDSBAR-KDS', 'T41');
        $this->kitchenLine(80410, 7410, 'Mixed Platter', 2, 'HOT-KDSBAR-KDS');
        $this->kitchenLine(80411, 7410, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenLine(80412, 7410, 'Tanpa sambal', 1, 'HOT-KDS');
        $this->collect(10);
        $soup = $this->work(80400)->sole();
        $before = $this->expoState(7400);
        $this->act('sim_hot', 'ack_start', [$soup]);
        $this->act('sim_hot', 'ready', [$soup]);
        $this->check($s, 'single station: Waiting until its portion is ready, then Ready for collection', $before === 'waiting' && $this->expoState(7400) === 'ready', "{$before} → " . $this->expoState(7400));

        $g = $this->expoGroups(7410)[0] ?? null;
        $platter = collect($g['items'] ?? [])->firstWhere('description', 'Mixed Platter');
        $this->check($s, 'one logical item per kitchen line: the shared platter is one item with two station requirements, quantity once',
            ($g['counts']['items'] ?? 0) === 2 && count($platter['requirements'] ?? []) === 2 && (float) ($platter['effective'] ?? 0) === 2.0,
            sprintf('%d item(s); platter %d requirement(s), %s effective', $g['counts']['items'] ?? 0, count($platter['requirements'] ?? []), $platter['effective'] ?? '?'));
        $hot = $this->work(80410)->firstWhere('station_key', $this->stations['HOT']->id);
        $bar = $this->work(80410)->firstWhere('station_key', $this->stations['BAR']->id);
        $nasi = $this->work(80411)->sole();
        $this->act('sim_hot', 'ack_start', [$hot, $nasi]);
        $this->act('sim_hot', 'ready', [$hot, $nasi]);
        $this->act('sim_bar', 'ack_start', [$bar]);
        $this->act('sim_bar', 'ready', [$bar], 1);
        $platter = collect($this->expoGroups(7410)[0]['items'] ?? [])->firstWhere('description', 'Mixed Platter');
        $mid = $this->expoState(7410);
        $this->act('sim_bar', 'ready', [$bar]);
        $this->check($s, 'the platter is 1 of 2 ready (HOT 2, BAR 1: the lower, never 3); Ready only when both stations are',
            (float) ($platter['ready_qty'] ?? -1) === 1.0 && $mid === 'partial' && $this->expoState(7410) === 'ready', 'ready_qty ' . ($platter['ready_qty'] ?? '?') . ", {$mid} → " . $this->expoState(7410));
    }

    private function expoIndependentAndScheduled(): void
    {
        $s = 'S32 independent beverages and food';
        $this->setting('expo.release_independently', 1, 'BAR');
        $this->advance(20);
        $this->bill(9042, 'T42');
        $this->salesLine(50420, 9042, 101, 'Nasi Goreng Kampung', 1);
        $this->salesLine(50421, 9042, 107, 'Jus Alpukat', 2);
        $this->kitchenOrder(7420, 9042, 'HOT-KDSBAR-KDS', 'T42');
        $this->kitchenLine(80420, 7420, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenLine(80421, 7420, 'Jus Alpukat', 2, 'BAR-KDS');
        $this->collect(10);
        $this->setting('expo.release_independently', null, 'BAR');   // back to the default: applies to new work only
        $juice = $this->work(80421)->sole();
        $this->act('sim_bar', 'ack_start', [$juice]);
        $this->act('sim_bar', 'ready', [$juice]);
        $this->check($s, 'drinks released on their own while the food waits; the recorded policy survives the setting change',
            $this->expoState(7420, 'independent') === 'ready' && $this->expoState(7420) === 'waiting' && $juice->refresh()->release_mode === 'independent',
            'drinks ' . $this->expoState(7420, 'independent') . ', food ' . $this->expoState(7420) . ", policy {$juice->release_mode} ({$juice->coordination_basis})");

        $s = 'S33 scheduled dessert and an additional send';
        $this->advance(20);
        $this->bill(9043, 'T43');
        $this->salesLine(50430, 9043, 106, 'Sop Buntut', 1);
        $this->salesLine(50431, 9043, 104, 'Butter Croissant', 1);
        $this->kitchenOrder(7430, 9043, 'HOT-KDSPASTRY-KDS', 'T43');
        $this->kitchenLine(80430, 7430, 'Sop Buntut', 1, 'HOT-KDS');
        $this->kitchenLine(80431, 7430, 'Butter Croissant', 1, 'PASTRY-KDS', self::ITEMS[104][3] * 60);
        $this->collect(10);
        $soup = $this->work(80430)->sole();
        $this->act('sim_hot', 'ack_start', [$soup]);
        $this->act('sim_hot', 'ready', [$soup]);
        $sched = collect($this->expoGroups(7430))->firstWhere('release.mode', 'scheduled');
        $this->check($s, 'the delayed croissant is its own scheduled group; the soup is Ready and not held by it',
            $this->expoState(7430) === 'ready' && ($sched['state'] ?? null) === 'scheduled' && str_contains((string) ($sched['release']['label'] ?? ''), '10 min'),
            'main ' . $this->expoState(7430) . ', dessert ' . ($sched['state'] ?? 'missing') . ' (' . ($sched['release']['label'] ?? '') . ')');
        $attention = $this->expo('sim_supervisor', ['supervisor' => true])['attention'];
        $waiting = collect($attention['longest_waiting'])->pluck('key')->all();
        $this->check($s, 'the scheduled group is listed as delayed, never as waiting or overdue', ! in_array($sched['key'] ?? '', $waiting, true)
            && collect($attention['delayed'])->contains('key', $sched['key'] ?? ''), count($waiting) . ' waiting group(s), ' . count($attention['delayed']) . ' delayed');
        $this->salesLine(50432, 9043, 102, 'Es Teh Manis', 1);
        $this->updateBill(9043, []);
        $this->kitchenOrder(7431, 9043, 'BAR-KDS', 'T43');
        $this->kitchenLine(80432, 7431, 'Es Teh Manis', 1, 'BAR-KDS');
        $this->collect(10);
        $add = $this->expoGroups(7431)[0] ?? null;
        $this->check($s, 'the additional send is new work tied to the bill; the earlier ready group keeps its readiness',
            ($add['send']['additional'] ?? false) && ($add['send']['seq'] ?? 0) === 2 && ($add['state'] ?? null) === 'waiting' && $this->expoState(7430) === 'ready',
            'send ' . ($add['send']['seq'] ?? '?') . ' of ' . ($add['send']['count'] ?? '?') . ' ' . ($add['state'] ?? 'missing') . '; first send ' . $this->expoState(7430));
    }

    private function expoQuantitiesAndModes(): void
    {
        $s = 'S34 partial quantities and incompatible units';
        $this->advance(20);
        $this->bill(9044, 'T44');
        $this->salesLine(50440, 9044, 101, 'Nasi Goreng Kampung', 4);
        $this->salesLine(50441, 9044, 106, 'Sop Buntut (liter)', 1.5);
        $this->kitchenOrder(7440, 9044, 'HOT-KDS', 'T44');
        $this->kitchenLine(80440, 7440, 'Nasi Goreng Kampung', 4, 'HOT-KDS');
        $this->kitchenLine(80441, 7440, 'Sop Buntut (liter)', 1.5, 'HOT-KDS');
        $this->collect(10);
        $nasi = $this->work(80440)->sole();
        $soup = $this->work(80441)->sole();
        $this->act('sim_hot', 'ack_start', [$nasi, $soup]);
        $this->act('sim_hot', 'ready', [$nasi], 3);
        $this->act('sim_hot', 'ready', [$soup]);
        $g = $this->expoGroups(7440)[0] ?? [];
        $n = collect($g['items'] ?? [])->firstWhere('description', 'Nasi Goreng Kampung');
        $this->check($s, 'ready vs effective per item (3 of 4 portions, 1.5 of 1.5 liter), counts are items, never a summed quantity',
            (float) ($n['ready_qty'] ?? 0) === 3.0 && ($g['counts']['items'] ?? 0) === 2 && ($g['counts']['ready'] ?? 0) === 1 && ($g['state'] ?? null) === 'partial'
            && ! array_key_exists('quantity', $g['counts'] ?? []), sprintf('%s; %d/%d items ready', $g['state'] ?? '?', $g['counts']['ready'] ?? 0, $g['counts']['items'] ?? 0));

        $s = 'S35 acknowledgement-only station and mixed tracking modes';
        $this->setting('monitor.track_preparation', 0, 'BAR');
        $this->advance(20);
        $this->bill(9045, 'T45');
        $this->salesLine(50450, 9045, 101, 'Nasi Goreng Kampung', 1);
        $this->salesLine(50451, 9045, 102, 'Es Teh Manis', 1);
        $this->kitchenOrder(7450, 9045, 'HOT-KDSBAR-KDS', 'T45');
        $this->kitchenLine(80450, 7450, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenLine(80451, 7450, 'Es Teh Manis', 1, 'BAR-KDS');
        $this->collect(10);
        $this->setting('expo.ack_completes_station', 1, 'BAR');
        $this->bill(9046, 'T46');
        $this->salesLine(50460, 9046, 102, 'Es Teh Manis', 1);
        $this->kitchenOrder(7460, 9046, 'BAR-KDS', 'T46');
        $this->kitchenLine(80460, 7460, 'Es Teh Manis', 1, 'BAR-KDS');
        $this->collect(10);
        $this->setting('expo.ack_completes_station', null, 'BAR');
        $this->setting('monitor.track_preparation', null, 'BAR');
        $food = $this->work(80450)->sole();
        $this->act('sim_hot', 'ack_start', [$food]);
        $this->act('sim_hot', 'ready', [$food]);
        $this->ack('sim_bar', [$this->work(80451)->sole()->id, $this->work(80460)->sole()->id], 'item');
        $mixed = $this->expoGroups(7450)[0] ?? [];
        $done = $this->expoGroups(7460)[0] ?? [];
        $tea = collect($mixed['items'] ?? [])->firstWhere('description', 'Es Teh Manis')['requirements'][0] ?? [];
        $this->check($s, 'acknowledgement alone is "check at the pass", never Ready, unless configured to complete the station',
            ($mixed['state'] ?? null) === 'check_at_pass' && ($tea['state'] ?? null) === 'not_tracked' && ! str_contains((string) ($tea['label'] ?? ''), 'Ready')
            && ($done['state'] ?? null) === 'ready' && (($done['items'][0]['requirements'][0]['state'] ?? null) === 'complete_ack'),
            'mixed ' . ($mixed['state'] ?? '?') . ' (' . ($tea['label'] ?? '') . '); configured ' . ($done['state'] ?? '?'));
    }

    private function expoCancellations(): void
    {
        $s = 'S36 partial and complete cancellations, voids after readiness';
        $this->advance(20);
        $this->bill(9047, 'T47');
        $this->salesLine(50470, 9047, 106, 'Sop Buntut', 3);
        $this->kitchenOrder(7470, 9047, 'HOT-KDS', 'T47');
        $this->kitchenLine(80470, 7470, 'Sop Buntut', 3, 'HOT-KDS');
        $this->bill(9048, 'T48');
        $this->salesLine(50480, 9048, 101, 'Nasi Goreng Kampung', 1);
        $this->salesLine(50481, 9048, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7480, 9048, 'HOT-KDS', 'T48');
        $this->kitchenLine(80480, 7480, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenLine(80481, 7480, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $soup = $this->work(80470)->sole();
        $this->act('sim_hot', 'ack_start', [$soup]);
        $this->act('sim_hot', 'ready', [$soup]);
        $this->advance(20);
        $this->q()->table('tbl_sales_lines')->where('id', 50470)->update(['voidQuantity' => 1, 'voidReason' => 'Guest left one', 'voidTime' => $this->now()]);
        $this->updateBill(9047, []);
        $this->q()->table('tbl_sales_lines')->whereIn('id', [50480, 50481])->update(['voidQuantity' => 1, 'voidReason' => 'Order cancelled', 'voidTime' => $this->now()]);
        $this->updateBill(9048, []);
        $this->collect(10);
        $pending = $this->expoState(7470);
        $this->act('sim_hot', 'cancel_ack', [$soup]);
        $g = $this->expoGroups(7470)[0] ?? [];
        $all = $this->expoGroups(7480)[0] ?? [];
        $this->check($s, 'a void after readiness holds the group until the station confirms it; then 2 of 2 remain ready',
            $pending === 'cancellation_pending' && ($g['state'] ?? null) === 'ready' && (float) ($g['items'][0]['ready_qty'] ?? 0) === 2.0 && (float) ($g['items'][0]['effective'] ?? 0) === 2.0,
            "{$pending} → " . ($g['state'] ?? '?') . ', ' . ($g['items'][0]['ready_qty'] ?? '?') . ' of ' . ($g['items'][0]['effective'] ?? '?'));
        $this->check($s, 'everything cancelled: Nothing to collect, never Ready; the evidence stays on the items',
            ($all['state'] ?? null) === 'all_excluded' && ($all['counts']['excluded'] ?? 0) === 2
            && collect($all['items'] ?? [])->every(fn ($i) => ($i['requirements'][0]['cancel']['notice'] ?? null) === 'automatic'),
            ($all['state'] ?? '?') . ', ' . ($all['counts']['excluded'] ?? 0) . ' excluded');
    }

    private function expoMovementsAndMissing(): void
    {
        $s = 'S37 transferred bills and ambiguous movements';
        $this->advance(20);
        $this->bill(9049, 'T49');
        $this->salesLine(50490, 9049, 101, 'Nasi Goreng Kampung', 1);
        $this->salesLine(50491, 9049, 106, 'Sop Buntut', 2);
        $this->kitchenOrder(7490, 9049, 'HOT-KDS', 'T49');
        $this->kitchenLine(80490, 7490, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenOrder(7500, 9049, 'HOT-KDS', 'T49');
        $this->kitchenLine(80500, 7500, 'Sop Buntut', 2, 'HOT-KDS');
        $this->collect(10);
        $nasi = $this->work(80490)->sole();
        $soup = $this->work(80500)->sole();
        $this->act('sim_hot', 'ack_start', [$nasi, $soup]);
        $this->act('sim_hot', 'ready', [$nasi, $soup]);
        $this->bill(9051, 'Garden G1');
        $this->q()->table('tbl_sales_lines')->where('id', 50490)->update(['sales_id' => 9051]);   // full transfer of the first send's line
        $this->q()->table('tbl_sales_lines')->where('id', 50491)->update(['quantity' => 1]);      // the soup's quantity falls without a void: uncertain
        $this->updateBill(9049, []);
        $this->collect(10);
        $this->collect(10);
        $moved = $this->expoGroups(7490)[0] ?? [];
        $unsure = $this->expoGroups(7500)[0] ?? [];
        $this->check($s, 'a confirmed transfer shows the current table once, with its progress; an uncertain one stays for review, progress not moved',
            ($moved['bill']['moved'] ?? null) === 'reliable' && ($moved['table']['now'] ?? null) === 'Garden G1' && ($moved['state'] ?? null) === 'ready'
            && ($unsure['state'] ?? null) === 'needs_review' && (float) $soup->refresh()->qty_ready === 2.0
            && count(array_filter($this->expo()['groups'], fn ($g) => in_array($g['send']['quinos_kitchen_order_id'], [7490, 7500], true))) === 2,
            sprintf('transfer %s → %s (%s); uncertain %s, soup %s ready', $moved['table']['at_send'] ?? '?', $moved['table']['now'] ?? '?', $moved['state'] ?? '?', $unsure['state'] ?? '?', $soup->qty_ready));

        $s = 'S38 missing kitchen records and unknown routing';
        $this->bill(9052, 'T52');
        $this->salesLine(50520, 9052, 101, 'Nasi Goreng Kampung', 1);
        $this->salesLine(50521, 9052, 108, 'Sate Ayam', 1);
        $this->kitchenOrder(7520, 9052, 'HOT-KDSGRILL-KDS', 'T52');
        $this->kitchenLine(80520, 7520, 'Nasi Goreng Kampung', 1, 'HOT-KDS');
        $this->kitchenLine(80521, 7520, 'Sate Ayam', 1, 'GRILL-KDS');
        $this->collect(10);
        $n = $this->work(80520)->sole();
        $this->act('sim_hot', 'ack_start', [$n]);
        $this->act('sim_hot', 'ready', [$n]);
        $x = app(CoordinationChecker::class)->run($this->now());
        $ex = ExceptionCase::query()->where('code', 'EXPO_PROGRESS_UNAVAILABLE')->where('quinos_sales_id', 9052)->first();
        $this->check($s, 'a line with no determinable station keeps the order in review (never Ready) and raises EXPO_PROGRESS_UNAVAILABLE',
            $this->expoState(7520) === 'needs_review' && $ex !== null && ($x['source_evidence'] ?? null) === 'current', $this->expoState(7520) . ', ' . ($ex?->title ?? 'no exception'));
    }

    private function expoOutage(): void
    {
        $s = 'S39 collector outage and recovery on the Expo';
        $this->advance(20);
        $this->bill(9053, 'T53');
        $this->salesLine(50530, 9053, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7530, 9053, 'HOT-KDS', 'T53');
        $this->kitchenLine(80530, 7530, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80530)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        $before = ExceptionCase::query()->whereIn('code', CoordinationChecker::CODES)->count();
        $this->tick(420);   // no collection for 7 minutes
        $this->act('sim_hot', 'ready', [$w]);
        $feed = $this->expo();
        $g = collect($feed['groups'])->firstWhere('send.quinos_kitchen_order_id', 7530);
        $x = app(CoordinationChecker::class)->run($this->now());
        $this->check($s, 'outage: the feed is provisional, station progress stays visible but never as fully Ready (not verified), no coordination exception is raised from stale evidence',
            $feed['provisional'] && ($g['state'] ?? null) === 'ready_unverified' && ($x['source_evidence'] ?? null) === 'stale'
            && ExceptionCase::query()->whereIn('code', CoordinationChecker::CODES)->count() === $before,
            'provisional ' . json_encode($feed['provisional']) . ', group ' . ($g['state'] ?? '?') . ', check ' . ($x['source_evidence'] ?? '?'));
        $this->collect(0);
        $this->advance(30);
        $after = $this->expo();
        $this->check($s, 'after recovery the feed is current again and the group keeps the time it became ready (not presented as new)',
            ! $after['provisional'] && (collect($after['groups'])->firstWhere('send.quinos_kitchen_order_id', 7530)['done_at'] ?? null) === $w->refresh()->ready_at?->toIso8601String(),
            'ready at ' . $w->ready_at?->format('H:i:s'));
    }

    private function expoRestrictedAndConcurrent(): void
    {
        $s = 'S40 restricted staff, concurrent station updates while Expo refreshes, no Quinos queries';
        $this->advance(20);
        $this->bill(9054, 'T54');
        $this->salesLine(50540, 9054, 101, 'Nasi Goreng Kampung', 2);
        $this->salesLine(50541, 9054, 107, 'Jus Alpukat', 1);
        $this->kitchenOrder(7540, 9054, 'HOT-KDSBAR-KDS', 'T54');
        $this->kitchenLine(80540, 7540, 'Nasi Goreng Kampung', 2, 'HOT-KDS');
        $this->kitchenLine(80541, 7540, 'Jus Alpukat', 1, 'BAR-KDS');
        $this->collect(10);
        $juice = $this->work(80541)->sole();
        $this->act('sim_bar', 'ack_start', [$juice]);
        $this->act('sim_bar', 'ready', [$juice]);
        $runner = $this->expo('sim_expo_bar');
        $json = json_encode($runner);
        $g = collect($runner['groups'])->firstWhere('send.quinos_kitchen_order_id', 7540);
        $this->check($s, 'a bar-only Expo account sees only bar lines: partial view, never a whole-order Ready, no hot-kitchen detail',
            ($g['state'] ?? null) === 'restricted' && ! str_contains($json, 'Nasi Goreng Kampung') && ! str_contains($json, 'Hot kitchen') && ($g['counts']['hidden'] ?? 0) === 1,
            ($g['state'] ?? 'missing') . ', ' . ($g['counts']['hidden'] ?? 0) . ' item(s) hidden');

        $nasi = $this->work(80540)->sole();
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $states = [];
        $item = fn () => collect($this->expoGroups(7540)[0]['items'] ?? [])->firstWhere('description', 'Nasi Goreng Kampung')['state'] ?? null;
        $v1 = $this->expo()['version'];
        $this->act('sim_hot', 'ack_start', [$nasi]);
        $states[] = $item();
        $seen = (int) $nasi->refresh()->version;
        $this->act('sim_hot', 'ready', [$nasi], 1);
        $stale = $this->act('sim_hot2', 'ready', [$nasi], 1, null, $seen);   // a second cook on an older screen: refused as stale
        $states[] = $item();
        $this->act('sim_hot2', 'ready', [$nasi], 1);
        $states[] = $item();
        $a = $this->expo();
        $b = $this->expo();
        $quinos = array_sum(array_diff_key($connections, ['mysql' => 0]));
        $dupes = collect($a['groups'])->flatMap(fn ($g) => array_map(fn ($i) => $i['source_line_id'], $g['items']))->duplicates()->count();
        $this->check($s, 'readiness follows each station update deterministically; a stale tap changes nothing; no line counted twice; only the application database',
            $states === ['preparing', 'partial', 'ready'] && $this->expoState(7540) === 'ready' && $this->res($stale) === 'stale' && $a['version'] === $b['version'] && $a['version'] !== $v1 && $dupes === 0 && $quinos === 0,
            implode(' → ', $states) . ', second cook ' . $this->res($stale) . ", {$dupes} duplicate line(s), {$quinos} non-application quer(ies)");
    }

    /** Phase 6A refinements (phase6a-implementation.md, section 16): S41-S44. */
    private function expoRefinements(): void
    {
        $s = 'S41 confirm after a reduction: station and Expo read the same readiness';
        $this->advance(20);
        $this->bill(9060, 'T60');
        $this->salesLine(50600, 9060, 106, 'Sop Buntut', 3);
        $this->kitchenOrder(7600, 9060, 'HOT-KDS', 'T60');
        $this->kitchenLine(80600, 7600, 'Sop Buntut', 3, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80600)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        $this->act('sim_hot', 'ready', [$w], 2);
        $this->q()->table('tbl_sales_lines')->where('id', 50600)->update(['voidQuantity' => 2, 'voidReason' => 'Guest changed order', 'voidTime' => $this->now()]);
        $this->updateBill(9060, []);
        $this->collect(10);
        if ($w->refresh()->cancel_notice === 'required') {
            $this->act('sim_hot', 'cancel_ack', [$w]);
        }
        $item = collect($this->card('HOT', 7600)['items'] ?? [])->firstWhere('work_item_id', $w->id);
        $g = $this->expoGroups(7600)[0] ?? [];
        $req = $g['items'][0]['requirements'][0] ?? [];
        $this->check($s, 'required quantity reached after a reduction: both screens say "station to confirm", the order is not released, the excess is shown',
            ($item['progress']['readiness']['phase'] ?? null) === 'quantity_reached' && ($req['readiness']['phase'] ?? null) === 'quantity_reached'
            && ($g['state'] ?? null) === 'awaiting_confirmation' && (float) ($req['readiness']['excess'] ?? 0) === 1.0 && ($item['actions']['confirm_ready'] ?? false) && $w->refresh()->status === 'preparing',
            ($item['progress']['readiness']['phase'] ?? '?') . ' / ' . ($req['readiness']['phase'] ?? '?') . ', group ' . ($g['state'] ?? '?') . ', excess ' . ($req['readiness']['excess'] ?? '?'));
        $evidence = [(float) $w->qty_started, (float) $w->qty_ready, $w->cancel_notice, (string) $w->cancel_observed_at];
        $confirm = $this->act('sim_hot', 'ready', [$w]);
        $w->refresh();
        $this->check($s, 'Confirm ready is a recorded staff action: Ready for release afterwards; started, ready and cancellation evidence unchanged',
            $this->res($confirm) === 'ready' && $w->status === 'ready' && $this->expoState(7600) === 'ready'
            && $evidence === [(float) $w->qty_started, (float) $w->qty_ready, $w->cancel_notice, (string) $w->cancel_observed_at]
            && (bool) (WorkItemEvent::query()->where('work_item_id', $w->id)->orderByDesc('id')->value('details')['confirmed_after_reduction'] ?? false),
            $this->res($confirm) . ', ' . $this->expoState(7600) . ', ready qty ' . $w->qty_ready);

        $s = 'S42 ready orders past ten minutes and past the display boundary; imported records';
        $this->setting('expo.display_boundary_minutes', 15);
        $this->bill(9061, 'T61');
        $this->salesLine(50610, 9061, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7610, 9061, 'HOT-KDS', 'T61');
        $this->kitchenLine(80610, 7610, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $r = $this->work(80610)->sole();
        $this->act('sim_hot', 'ack_start', [$r]);
        $this->act('sim_hot', 'ready', [$r]);
        $this->advance(720, 120);
        $at12 = $this->expoGroups(7610)[0] ?? [];
        $exBefore = ExceptionCase::query()->count();
        app(CoordinationChecker::class)->run($this->now());
        $this->check($s, 'after 12 minutes the uncollected order is still on the board, shown "Collection overdue" (proposed, visual only), no exception',
            ($at12['state'] ?? null) === 'ready' && ($at12['collection']['level'] ?? null) === 'overdue' && ($at12['collection']['proposed'] ?? false) && ExceptionCase::query()->count() === $exBefore,
            ($at12['state'] ?? 'gone') . ', ' . ($at12['collection']['label'] ?? '?'));
        $this->advance(480, 120);
        $board = $this->expoGroups(7610);
        $out = array_values(array_filter($this->expo('sim_supervisor', ['scope' => 'outstanding'])['groups'], fn ($g) => $g['send']['quinos_kitchen_order_id'] === 7610));
        $this->check($s, 'past the display boundary it leaves the main board for the Outstanding view; it is never dropped and never counted as collected',
            $board === [] && count($out) === 1 && ($out[0]['state'] ?? null) === 'ready' && $r->refresh()->status === 'ready',
            count($board) . ' on the board, ' . count($out) . ' outstanding');
        $this->bill(9062, 'T62');
        $this->salesLine(50620, 9062, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7620, 9062, 'HOT-KDS', 'T62');
        $this->kitchenLine(80620, 7620, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $h = $this->work(80620)->sole();
        $h->forceFill(['timing_basis' => 'outside_coverage'])->save();   // as imported when collection started, three hours after the send
        $order = SourceOrder::query()->find($h->source_order_id);
        $order->forceFill(['source_created_at' => $order->first_seen_at->copy()->subHours(3)])->save();
        $sup = $this->expo();
        $hist = array_values(array_filter($this->expo('sim_supervisor', ['scope' => 'outstanding'])['groups'], fn ($g) => $g['send']['quinos_kitchen_order_id'] === 7620));
        $this->check($s, 'a record imported outside coverage is not live, overdue work: only under Outstanding, marked imported, no waiting time',
            $this->expoGroups(7620) === [] && count($hist) === 1 && $hist[0]['historical'] && $hist[0]['collection'] === null
            && collect($sup['attention']['longest_waiting'] ?? [])->where('key', $hist[0]['key'])->isEmpty(),
            count($hist) . ' imported group(s) outstanding');
        $this->setting('expo.display_boundary_minutes', null);

        $s = 'S43 closed bill with open kitchen work: informational, after the grace period';
        $this->setting('expo.closed_bill_check', 1);
        $this->bill(9063, 'T63');
        $this->salesLine(50630, 9063, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7630, 9063, 'HOT-KDS', 'T63');
        $this->kitchenLine(80630, 7630, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $c = $this->work(80630)->sole();
        $this->updateBill(9063, ['closed' => 1]);
        $this->collect(10);
        app(CoordinationChecker::class)->run($this->now());
        $early = ExceptionCase::query()->where('code', 'EXPO_COORDINATION_INCOMPLETE')->where('quinos_sales_id', 9063)->count();
        $this->advance(960, 120);
        app(CoordinationChecker::class)->run($this->now());
        $ex = ExceptionCase::query()->where('code', 'EXPO_COORDINATION_INCOMPLETE')->where('quinos_sales_id', 9063)->first();
        $c->refresh();
        $this->check($s, 'nothing inside the grace period; afterwards one informational finding; payment marks nothing ready, collected or served',
            $early === 0 && $ex !== null && $ex->severity === 'info' && $c->status === 'pending' && $c->ready_at === null && $this->expoState(7630) === 'waiting',
            "{$early} early, " . ($ex?->severity ?? 'none') . ' after grace, item ' . $c->status . ', group ' . $this->expoState(7630));
        $this->setting('expo.closed_bill_check', null);

        $s = 'S44 no full Ready while a kitchen record is missing or collection is stale';
        $this->bill(9064, 'T64');
        $this->salesLine(50640, 9064, 106, 'Sop Buntut', 1);
        $this->salesLine(50641, 9064, 101, 'Nasi Goreng Kampung', 1);   // never sent to the kitchen
        $this->kitchenOrder(7640, 9064, 'HOT-KDS', 'T64');
        $this->kitchenLine(80640, 7640, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $m = $this->work(80640)->sole();
        $this->act('sim_hot', 'ack_start', [$m]);
        $this->act('sim_hot', 'ready', [$m]);
        $this->advance(400, 60);   // past the missing-record grace period
        app(IntegrityChecker::class)->run($this->now());
        $missing = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('quinos_sales_id', 9064)->whereNull('condition_cleared_at')->exists();
        $g = $this->expoGroups(7640)[0] ?? [];
        $this->check($s, 'a sales line with no kitchen record keeps the order in review, never Ready',
            $missing && ($g['state'] ?? null) === 'needs_review' && ($g['flags']['missing_record'] ?? 0) > 0,
            ($missing ? 'missing-record exception open' : 'no exception') . ', group ' . ($g['state'] ?? '?'));
        $this->tick(420);
        $stale = $this->expo();
        $readyNow = collect($stale['groups'])->where('state', 'ready')->count();
        $this->check($s, 'collection stale: no group is shown as fully Ready (Ready at stations, not verified)',
            $stale['provisional'] && $readyNow === 0 && collect($stale['groups'])->where('state', 'ready_unverified')->isNotEmpty(),
            "{$readyNow} fully ready, " . collect($stale['groups'])->where('state', 'ready_unverified')->count() . ' not verified');
        $this->collect(0);
        $this->advance(30);
    }

    // ── Phase 6B: collection, runner and serving (S45-S56) ───────────────────────────

    private function serviceWatch(): void
    {
        $app = (string) config('kitchen.app_connection');
        DB::listen(function ($q) use ($app) {
            if ($this->inService && $q->connectionName !== $app) {
                $this->serviceForeign++;
            }
        });
    }

    private function lineOf(int $kitchenLine): int
    {
        return (int) SourceLine::query()->where('quinos_kitchen_order_line_id', $kitchenLine)->value('id');
    }

    /** The collection view as one account sees it. */
    private function passView(string $username = 'sim_supervisor', array $opt = []): array
    {
        $this->inService = true;
        try {
            return app(ServiceFeed::class)->collection(new ServiceAccess($this->staff[$username]), $opt, $this->now());
        } finally {
            $this->inService = false;
        }
    }

    /** One item of the collection view (with its group under _group), or null when the account is not shown it. */
    private function passItem(int $kitchenLine, string $username = 'sim_supervisor'): ?array
    {
        $id = $this->lineOf($kitchenLine);
        foreach ($this->passView($username)['groups'] as $g) {
            foreach ($g['items'] as $i) {
                if ($i['line'] === $id) {
                    return $i + ['_group' => $g];
                }
            }
        }

        return null;
    }

    private function runnerView(string $username): array
    {
        $this->inService = true;
        try {
            return app(ServiceFeed::class)->runner(new ServiceAccess($this->staff[$username]), $this->now());
        } finally {
            $this->inService = false;
        }
    }

    /**
     * A service action on kitchen lines (kitchen line => quantity, null = all available), with the version and
     * fingerprint the collection view shows now unless $views gives the (possibly stale) ones a screen holds.
     */
    private function svc(string $username, string $action, array $lines, array $opt = [], ?string $requestId = null, array $views = []): array
    {
        $items = [];
        foreach ($lines as $kl => $qty) {
            $v = $views[$kl] ?? $this->passItem($kl);
            $items[] = ['line' => $this->lineOf($kl), 'version' => $v['service']['version'] ?? 0, 'fingerprint' => $v['service']['fingerprint'] ?? null, 'quantity' => $qty]
                + (isset($opt['_dest'][$kl]) ? ['destination_table' => $opt['_dest'][$kl]] : []);
        }
        unset($opt['_dest']);
        $u = $this->staff[$username];
        $this->inService = true;
        try {
            return app(ServiceActions::class)->act($u, new ServiceAccess($u), $action, $items, $opt, $requestId ?? $this->rid(), 'runner', $this->now());
        } finally {
            $this->inService = false;
        }
    }

    private function svcLine(int $kitchenLine): ?ServiceLine
    {
        return ServiceLine::query()->where('source_line_id', $this->lineOf($kitchenLine))->first();
    }

    /** @return array{0: float, 1: float, 2: float} waiting, in hand, served (as the collection view shows them) */
    private function wis(int $kitchenLine): array
    {
        $s = $this->passItem($kitchenLine)['service'] ?? [];

        return [(float) ($s['waiting'] ?? -1), (float) ($s['in_hand'] ?? -1), (float) ($s['served_total'] ?? -1)];
    }

    private function serviceCheck(): array
    {
        $this->inService = true;
        try {
            return app(ServiceChecker::class)->run($this->now());
        } finally {
            $this->inService = false;
        }
    }

    /** A one-line order at one station, made ready there. */
    private function readyOrder(int $bill, int $salesLine, int $order, int $line, int $item, float $qty, string $cook = 'sim_hot', string $printer = 'HOT-KDS'): WorkItem
    {
        $this->bill($bill, 'T' . ($bill % 100));
        $this->salesLine($salesLine, $bill, $item, self::ITEMS[$item][0], $qty);
        $this->kitchenOrder($order, $bill, $printer, 'T' . ($bill % 100));
        $this->kitchenLine($line, $order, self::ITEMS[$item][0], $qty, $printer);
        $this->collect(10);
        $w = $this->work($line)->sole();
        $this->act($cook, 'ack_start', [$w]);
        $this->act($cook, 'ready', [$w]);

        return $w->refresh();
    }

    private function serviceBasicAndPartial(): void
    {
        $s = 'S45 full service: ready, collected, served by the same runner';
        $this->advance(20);
        $eventsBefore = ServiceEvent::query()->count();
        $notReady = null;
        $this->bill(9070, 'T70');
        $this->salesLine(50700, 9070, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7700, 9070, 'HOT-KDS', 'T70');
        $this->kitchenLine(80700, 7700, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $notReady = $this->passItem(80700);
        $w = $this->work(80700)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        $this->act('sim_hot', 'ready', [$w]);
        $i = $this->passItem(80700, 'sim_runner');
        $this->check($s, 'not on the pass before the station says ready; then Ready for collection, full workflow recorded at creation',
            $notReady === null && ($i['service']['state'] ?? null) === 'ready_for_collection' && ($i['service']['mode'] ?? null) === 'full'
            && ($i['service']['mode_basis'] ?? null) === 'recorded_at_creation' && ($i['actions']['collect'] ?? false) && $w->service_mode === 'full',
            ($notReady === null ? 'hidden' : 'shown') . ' before ready; ' . ($i['service']['state'] ?? '?') . ', ' . ($i['service']['mode'] ?? '?') . ' (' . ($i['service']['mode_basis'] ?? '?') . ')');
        $c = $this->svc('sim_runner', 'collect', [80700 => null]);
        $sv = $this->svc('sim_runner', 'serve', [80700 => null]);
        $l = $this->svcLine(80700);
        $events = ServiceEvent::query()->where('service_line_id', $l?->id)->orderBy('id')->get();
        $this->check($s, 'collect then serve: two append-only events, the runner as actor and handler (self reported), bill, send and table kept',
            $this->res($c) === 'collected' && $this->res($sv) === 'served' && $events->pluck('event')->all() === ['collected', 'served']
            && $events->every(fn ($e) => (int) $e->actor_staff_id === $this->staff['sim_runner']->id && (int) $e->handler_staff_id === $this->staff['sim_runner']->id
                && $e->handler_basis === 'self_reported' && (int) $e->bill_at_send === 9070 && $e->table_at_action === 'T70' && $e->service_mode === 'full')
            && ServiceEvent::query()->count() === $eventsBefore + 2,
            $this->res($c) . ' / ' . $this->res($sv) . ', events ' . $events->pluck('event')->implode(', '));
        $board = $this->expoGroups(7700)[0] ?? [];
        $this->check($s, 'the Expo shows the order as served (Served label), never inferred from the bill: the bill is still open and unpaid',
            ($board['service']['dispatched'] ?? false) && str_contains((string) ($board['service']['label'] ?? ''), 'erved')
            && (int) $this->q()->table('tbl_sales')->where('id', 9070)->value('closed') === 0,
            ($board['service']['label'] ?? 'no service summary') . ', bill closed ' . $this->q()->table('tbl_sales')->where('id', 9070)->value('closed'));

        $s = 'S46 partial collection and partial service keep every quantity apart';
        $this->readyOrder(9071, 50710, 7710, 80710, 101, 5);
        $c3 = $this->svc('sim_runner', 'collect', [80710 => 3]);
        $s2 = $this->svc('sim_runner', 'serve', [80710 => 2]);
        [$wait, $hand, $served] = $this->wis(80710);
        $this->check($s, '5 ready, 3 collected, 2 served: 2 waiting for collection, 1 collected not served, 2 served',
            $this->res($c3) === 'partially_collected' && $this->res($s2) === 'partially_served' && [$wait, $hand, $served] === [2.0, 1.0, 2.0]
            && ($this->passItem(80710)['service']['state'] ?? null) === 'partially_served',
            "waiting {$wait}, in hand {$hand}, served {$served}");
        $over = $this->svc('sim_runner', 'collect', [80710 => 3]);
        $overServe = $this->svc('sim_runner', 'serve', [80710 => 2]);
        $neg = $this->svc('sim_runner', 'collect', [80710 => -1]);
        $l = $this->svcLine(80710);
        $this->check($s, 'never more than the releasable quantity collected, never more served than collected, never a negative quantity; nothing changed',
            $this->res($over) === 'quantity_exceeds' && $this->res($overServe) === 'quantity_exceeds' && $this->res($neg) === 'invalid'
            && (float) $l->qty_collected === 3.0 && (float) $l->qty_served === 2.0,
            $this->res($over) . ' / ' . $this->res($overServe) . ' / ' . $this->res($neg) . ", collected {$l->qty_collected}, served {$l->qty_served}");
        $half = $this->svc('sim_runner', 'collect', [80710 => 0.5]);
        $this->check($s, 'logical portions: decimal quantities are accepted to the gram of a portion (0.5 collected), exactly',
            $this->res($half) === 'partially_collected' && (float) $this->svcLine(80710)->qty_collected === 3.5, $this->res($half) . ', collected ' . $this->svcLine(80710)->qty_collected);
    }

    private function serviceRunnersAndWorkflows(): void
    {
        $s = 'S47 several runners, different collector and server, shared pass screen';
        $this->readyOrder(9072, 50720, 7720, 80720, 106, 3);
        $a = $this->svc('sim_runner', 'collect', [80720 => 2]);
        $b = $this->svc('sim_runner2', 'collect', [80720 => 1]);
        $notMine = $this->svc('sim_runner2', 'serve', [80720 => 2]);
        $own = $this->svc('sim_runner2', 'serve', [80720 => 1]);
        $other = $this->svc('sim_waiter', 'serve', [80720 => 1], ['from_holder' => $this->staff['sim_runner']->id]);
        $h = ServiceLedger::holdings([$this->svcLine(80720)->id])[$this->svcLine(80720)->id] ?? [];
        $served = ServiceEvent::query()->where('service_line_id', $this->svcLine(80720)->id)->where('event', 'served')->orderBy('id')->get();
        $this->check($s, 'two runners hold their own portions; one cannot serve the other\'s; a head waiter may serve a runner\'s portion, recorded as theirs',
            $this->res($a) === 'partially_collected' && $this->res($b) === 'collected' && in_array($this->res($notMine), ['quantity_exceeds', 'not_yours'], true)
            && $this->res($own) === 'partially_served' && $this->res($other) === 'partially_served'
            && (float) ($h[$this->staff['sim_runner']->id] ?? 0) === 1.0 && ! isset($h[$this->staff['sim_runner2']->id])
            && (int) $served->last()->handler_staff_id === $this->staff['sim_waiter']->id,
            $this->res($notMine) . '; holdings ' . json_encode($h));
        $runnerPage = $this->runnerView('sim_runner');
        $runner2Page = $this->runnerView('sim_runner2');
        $mine = collect($runnerPage['mine'] ?? [])->firstWhere('line', $this->lineOf(80720));
        $this->check($s, 'the runner page lists my collected portions; a runner without "view others" sees only a count of others\' deliveries',
            $mine !== null && (float) ($mine['my_quantity'] ?? 0) === 1.0 && ($runner2Page['others'] ?? []) === [],
            ($mine === null ? 'not listed' : 'listed') . ', runner 2 sees ' . count($runner2Page['others'] ?? []) . ' other deliveries');

        $this->readyOrder(9073, 50730, 7730, 80730, 106, 1);
        $noHandler = $this->svc('sim_pass_screen', 'collect', [80730 => null]);
        $self = $this->svc('sim_pass_screen', 'collect', [80730 => null], ['handler_id' => $this->staff['sim_pass_screen']->id]);
        $notHere = $this->svc('sim_pass_screen', 'collect', [80730 => null], ['handler_id' => $this->staff['sim_runner_bar']->id]);
        $picked = $this->svc('sim_pass_screen', 'collect', [80730 => null], ['handler_id' => $this->staff['sim_runner2']->id]);
        $e = ServiceEvent::query()->where('service_line_id', $this->svcLine(80730)?->id)->first();
        $decide = $this->svc('sim_pass_screen', 'release', [80730 => 1], ['confirm' => ['fit_to_deliver' => true]]);
        $this->check($s, 'a shared pass screen is never the handler: the person is chosen from authorised staff of the item\'s station (a bar-only server is refused for a hot item), recorded as "selected on shared screen"; no decisions there',
            $this->res($noHandler) === 'handler_required' && $this->res($self) === 'handler_required' && $this->res($notHere) === 'handler_not_at_station' && $this->res($picked) === 'collected'
            && $e !== null && (int) $e->handler_staff_id === $this->staff['sim_runner2']->id && (int) $e->actor_staff_id === $this->staff['sim_pass_screen']->id
            && $e->handler_basis === 'selected_on_shared_screen' && in_array($this->res($decide), ['not_on_shared_screen', 'not_permitted'], true),
            $this->res($noHandler) . ' / ' . $this->res($notHere) . ' / ' . $this->res($picked) . ' (' . ($e?->handler_basis ?? '?') . ') / decision ' . $this->res($decide));

        $s = 'S48 direct service needs explicit evidence';
        $this->setting('service.workflow', 2, 'BAR');
        $this->readyOrder(9074, 50740, 7740, 80740, 102, 2, 'sim_bar', 'BAR-KDS');
        $this->setting('service.workflow', null, 'BAR');
        $i = $this->passItem(80740, 'sim_runner');
        $col = $this->svc('sim_runner', 'collect', [80740 => null]);
        $unconfirmed = $this->svc('sim_runner', 'serve_direct', [80740 => null]);
        $direct = $this->svc('sim_runner', 'serve_direct', [80740 => null], ['confirm' => ['direct_confirmed' => true]]);
        $l = $this->svcLine(80740);
        $this->check($s, 'the station\'s workflow (direct) is fixed on the item at creation; collection is refused; direct service needs its confirmation, then counts as served',
            ($i['service']['mode'] ?? null) === 'direct' && $this->res($col) === 'wrong_workflow' && $this->res($unconfirmed) === 'confirmation_required'
            && $this->res($direct) === 'served_direct' && (float) $l->qty_direct === 2.0 && (float) $l->qty_collected === 0.0
            && ($this->passItem(80740)['service']['mode'] ?? null) === 'direct',
            ($i['service']['mode'] ?? '?') . ': ' . $this->res($col) . ' / ' . $this->res($unconfirmed) . ' / ' . $this->res($direct) . ', setting changed back afterwards');
        $this->readyOrder(9075, 50750, 7750, 80750, 106, 1);
        $runnerDirect = $this->svc('sim_runner', 'serve_direct', [80750 => null], ['confirm' => ['direct_confirmed' => true]]);
        $supDirect = $this->svc('sim_supervisor', 'serve_direct', [80750 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table']);
        $leadOff = $this->svc('sim_service_lead', 'serve_direct', [80750 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table']);
        $was = config('kitchen.service.direct_override_enabled');
        config(['kitchen.service.direct_override_enabled' => true]);   // this process only: shows the override as it would work if enabled
        try {
            $supOn = $this->svc('sim_supervisor', 'serve_direct', [80750 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table']);
            $short = $this->svc('sim_service_lead', 'serve_direct', [80750 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef']);
            $leadOn = $this->svc('sim_service_lead', 'serve_direct', [80750 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Chef took it to the table']);
        } finally {
            config(['kitchen.service.direct_override_enabled' => $was]);
        }
        $audit = \App\Models\StaffAuditLog::query()->where('action', 'kitchen_service.direct_override')->where('actor_staff_user_id', $this->staff['sim_service_lead']->id)->count();
        $this->check($s, 'direct service of a full-service item is off by default (refused even for a supervisor); enabled, it needs the separate override permission, a reason of 10+ characters and gets its own audit entry',
            $this->res($runnerDirect) === 'wrong_workflow' && $this->res($supDirect) === 'wrong_workflow' && $this->res($leadOff) === 'wrong_workflow'
            && $this->res($supOn) === 'wrong_workflow' && $this->res($short) === 'reason_required' && $this->res($leadOn) === 'served_direct' && $audit === 1
            && ServiceEvent::query()->where('service_line_id', $this->svcLine(80750)?->id)->value('reason') !== null,
            implode(' / ', [$this->res($runnerDirect), $this->res($supDirect), $this->res($leadOff), $this->res($supOn), $this->res($short), $this->res($leadOn)]) . ", audit {$audit}");

        $s = 'S49 takeaway: collected, then handed over';
        $this->setting('service.workflow', 3, 'BAR');
        $this->readyOrder(9076, 50760, 7760, 80760, 107, 1, 'sim_bar', 'BAR-KDS');
        $this->setting('service.workflow', null, 'BAR');
        $c = $this->svc('sim_runner', 'collect', [80760 => null]);
        $wrong = $this->svc('sim_runner', 'serve', [80760 => null]);
        $hand = $this->svc('sim_runner', 'handover', [80760 => null]);
        $this->check($s, 'takeaway items are collected and handed over (never "served"); state Handed over',
            $this->res($c) === 'collected' && $this->res($wrong) === 'wrong_workflow' && $this->res($hand) === 'handed_over'
            && ($this->passItem(80760)['service']['state'] ?? null) === 'handed_over',
            $this->res($c) . ' / ' . $this->res($wrong) . ' / ' . $this->res($hand) . ', ' . ($this->passItem(80760)['service']['state'] ?? 'not shown'));
        $this->readyOrder(9077, 50770, 7770, 80770, 106, 1);
        $this->check($s, 'a later order at another station keeps its own workflow (full): no station is hardcoded, historical items keep theirs',
            ($this->passItem(80770)['service']['mode'] ?? null) === 'full' && $this->work(80760)->sole()->service_mode === 'takeaway',
            ($this->passItem(80770)['service']['mode'] ?? '?') . ' / ' . $this->work(80760)->sole()->service_mode);
        $this->svc('sim_runner', 'collect', [80770 => null]);
        $this->svc('sim_runner', 'serve', [80770 => null]);
    }

    private function serviceSharedAndAdditional(): void
    {
        $s = 'S50 shared item, additional order and scheduled dessert';
        $this->bill(9078, 'T78');
        $this->salesLine(50780, 9078, 103, 'Mixed Platter', 2);
        $this->kitchenOrder(7780, 9078, 'HOT-KDSBAR-KDS', 'T78');
        $this->kitchenLine(80780, 7780, 'Mixed Platter', 2, 'HOT-KDSBAR-KDS');
        $this->collect(10);
        [$hot, $bar] = [$this->work(80780)->firstWhere('station_key', $this->stations['HOT']->id), $this->work(80780)->firstWhere('station_key', $this->stations['BAR']->id)];
        $this->act('sim_hot', 'ack_start', [$hot]);
        $this->act('sim_hot', 'ready', [$hot]);
        $partly = $this->passItem(80780);
        $early = $this->svc('sim_runner', 'collect', [80780 => null]);
        $this->act('sim_bar', 'ack_start', [$bar]);
        $this->act('sim_bar', 'ready', [$bar]);
        $both = $this->passItem(80780);
        $c = $this->svc('sim_runner', 'collect', [80780 => null]);
        $this->check($s, 'one item at two stations is collected once, only when both are ready, and counts its quantity once (2, not 4)',
            (float) ($partly['service']['waiting'] ?? -1) === 0.0 && $this->res($early) === 'nothing_to_collect' && (float) ($both['service']['waiting'] ?? -1) === 2.0
            && $this->res($c) === 'collected' && (float) $this->svcLine(80780)->qty_collected === 2.0 && ServiceLine::query()->where('source_line_id', $this->lineOf(80780))->count() === 1,
            'waiting ' . ($partly['service']['waiting'] ?? '?') . ' → ' . ($both['service']['waiting'] ?? '?') . ', ' . $this->res($early) . ' / ' . $this->res($c) . ', collected ' . $this->svcLine(80780)->qty_collected);
        // An additional send on the same bill: its own group, its own collection.
        $this->salesLine(50781, 9078, 106, 'Sop Buntut', 1);
        $this->kitchenOrder(7781, 9078, 'HOT-KDS', 'T78');
        $this->kitchenLine(80781, 7781, 'Sop Buntut', 1, 'HOT-KDS');
        // A dessert sent now with a preparation time: shown to the station later.
        $this->salesLine(50782, 9078, 104, 'Butter Croissant', 1);
        $this->kitchenOrder(7782, 9078, 'PASTRY-KDS', 'T78');
        $this->kitchenLine(80782, 7782, 'Butter Croissant', 1, 'PASTRY-KDS', 600);
        $this->collect(10);
        $add = $this->work(80781)->sole();
        $this->act('sim_hot', 'ack_start', [$add]);
        $this->act('sim_hot', 'ready', [$add]);
        $extra = $this->passItem(80781);
        $this->check($s, 'the additional send is its own order on the pass (ready, waiting 1); the earlier collection is not touched; the scheduled dessert is not on the pass',
            ($extra['service']['state'] ?? null) === 'ready_for_collection' && ($extra['_group']['key'] ?? null) !== ($both['_group']['key'] ?? null)
            && (float) $this->svcLine(80780)->qty_collected === 2.0 && $this->passItem(80782) === null,
            ($extra['service']['state'] ?? 'not shown') . ', dessert ' . ($this->passItem(80782) === null ? 'not on the pass' : 'on the pass'));
        $this->svc('sim_runner', 'serve', [80780 => null]);
        $this->svc('sim_runner', 'collect', [80781 => null]);
        $this->svc('sim_runner', 'serve', [80781 => null]);
    }

    private function serviceReturns(): void
    {
        $s = 'S51 returns, redelivery and incorrect delivery';
        $this->readyOrder(9079, 50790, 7790, 80790, 106, 2);
        $this->svc('sim_runner', 'collect', [80790 => null]);
        $noKind = $this->svc('sim_runner', 'return', [80790 => 1]);
        $ret = $this->svc('sim_runner', 'return', [80790 => 1], ['kind' => 'guest_absent']);
        $i = $this->passItem(80790);
        $this->serviceCheck();
        $raised = ExceptionCase::query()->where('code', 'SERVICE_RETURN_REVIEW')->where('quinos_sales_id', 9079)->whereNull('condition_cleared_at')->exists();
        $recollect = $this->svc('sim_runner2', 'collect', [80790 => 1]);
        $unconfirmed = $this->svc('sim_supervisor', 'release', [80790 => 1]);
        $release = $this->svc('sim_supervisor', 'release', [80790 => 1], ['confirm' => ['fit_to_deliver' => true]]);
        $again = $this->svc('sim_runner2', 'collect', [80790 => 1]);
        $this->check($s, 'a return needs a reason and is its own event; returned food is not collected again until a supervisor confirms it fit to deliver',
            $this->res($noKind) === 'reason_required' && $this->res($ret) === 'returned' && ($i['service']['state'] ?? null) === 'returned_to_pass' && $raised
            && $this->res($recollect) === 'nothing_to_collect' && $this->res($unconfirmed) === 'confirmation_required' && $this->res($release) === 'return_released'
            && in_array($this->res($again), ['collected', 'partially_collected'], true),
            implode(' / ', [$this->res($noKind), $this->res($ret), $i['service']['state'] ?? '?', $this->res($recollect), $this->res($release), $this->res($again)]) . ($raised ? ', return finding open' : ', no finding'));
        $this->svc('sim_runner', 'serve', [80790 => 1]);
        $this->svc('sim_runner2', 'serve', [80790 => 1]);
        $this->serviceCheck();
        $cleared = ExceptionCase::query()->where('code', 'SERVICE_RETURN_REVIEW')->where('quinos_sales_id', 9079)->whereNotNull('condition_cleared_at')->exists();
        $wrong = $this->svc('sim_runner', 'incorrect_delivery', [80790 => 1], ['reason' => 'Went to T80 instead of T79']);
        $this->serviceCheck();
        $this->serviceCheck();
        $inc = ExceptionCase::query()->where('code', 'SERVICE_INCORRECT_DELIVERY')->where('quinos_sales_id', 9079)->first();
        $l = $this->svcLine(80790);
        $this->check($s, 'an incorrect delivery is reported as a new event, puts the item under supervisor review and raises an exception that is never cleared automatically',
            $cleared && $this->res($wrong) === 'incorrect_delivery' && (bool) $l->needs_review && $inc !== null && $inc->condition_cleared_at === null
            && (float) $l->qty_served === 2.0,
            ($cleared ? 'return finding cleared' : 'return finding open') . ', ' . $this->res($wrong) . ', ' . ($inc ? 'incorrect-delivery exception ' . $inc->status : 'no exception'));
        $resolve = $this->svc('sim_supervisor', 'resolve', [80790 => null], ['reason' => 'Replaced at T79 by the kitchen']);
        $this->serviceCheck();
        $this->check($s, 'the supervisor resolves the review (a new event); the incorrect-delivery exception still stays for the Exception Centre to close',
            $this->res($resolve) === 'review_resolved' && ! (bool) $this->svcLine(80790)->needs_review && $inc->refresh()->condition_cleared_at === null,
            $this->res($resolve) . ', exception ' . ($inc->condition_cleared_at === null ? 'still open' : 'cleared'));
    }

    private function serviceCancellationsAndMovements(): void
    {
        $s = 'S52 cancellation at every stage';
        // Before collection: ready, then cancelled.
        $this->readyOrder(9080, 50800, 7800, 80800, 106, 1);
        $view = $this->passItem(80800);
        $this->q()->table('tbl_sales_lines')->where('id', 50800)->update(['voidQuantity' => 1, 'voidReason' => 'Guest changed order', 'voidTime' => $this->now()]);
        $this->updateBill(9080, []);
        $this->collect(10);
        $stale = $this->svc('sim_runner', 'collect', [80800 => null], [], null, [80800 => $view]);
        $fresh = $this->svc('sim_runner', 'collect', [80800 => null]);
        $this->check($s, 'cancelled after ready: a stale screen never collects it, nor a fresh one; nothing is recorded',
            $this->res($stale) === 'stale' && in_array($this->res($fresh), ['cancellation_conflict', 'not_releasable', 'nothing_to_collect'], true) && $this->svcLine(80800) === null,
            $this->res($stale) . ' / ' . $this->res($fresh));
        // After collection.
        $this->readyOrder(9081, 50810, 7810, 80810, 106, 2);
        $this->svc('sim_runner', 'collect', [80810 => null]);
        $this->q()->table('tbl_sales_lines')->where('id', 50810)->update(['voidQuantity' => 1, 'voidReason' => 'Guest changed order', 'voidTime' => $this->now()]);
        $this->updateBill(9081, []);
        $this->collect(10);
        $i = $this->passItem(80810);
        $blocked = $this->svc('sim_runner', 'serve', [80810 => 2]);
        $this->serviceCheck();
        $ex = ExceptionCase::query()->where('code', 'SERVICE_CANCELLED_AFTER_COLLECTION')->where('quinos_sales_id', 9081)->first();
        $this->svc('sim_runner', 'return', [80810 => 1], ['kind' => 'cancelled']);
        $this->svc('sim_supervisor', 'withdraw', [80810 => 1], ['reason' => 'Cancelled by the guest']);
        $rest = $this->svc('sim_runner', 'serve', [80810 => 1]);
        $this->serviceCheck();
        $this->check($s, 'cancelled after collection: supervisor review, service blocked, an exception; once returned and withdrawn the rest is served and the finding clears',
            ($i['service']['cancel_after'] ?? null) === 'collection' && $this->res($blocked) === 'cancellation_conflict' && $ex !== null
            && $this->res($rest) === 'served' && $ex->refresh()->condition_cleared_at !== null,
            ($i['service']['cancel_after'] ?? '?') . ', ' . $this->res($blocked) . ', ' . $this->res($rest) . ', exception ' . ($ex?->condition_cleared_at ? 'cleared' : 'open'));
        // After service.
        $this->readyOrder(9082, 50820, 7820, 80820, 106, 1);
        $this->svc('sim_runner', 'collect', [80820 => null]);
        $this->svc('sim_runner', 'serve', [80820 => null]);
        $this->q()->table('tbl_sales_lines')->where('id', 50820)->update(['voidQuantity' => 1, 'voidReason' => 'Complaint', 'voidTime' => $this->now()]);
        $this->updateBill(9082, []);
        $this->collect(10);
        $i = $this->passItem(80820);
        $this->serviceCheck();
        $ex = ExceptionCase::query()->where('code', 'SERVICE_CANCELLED_AFTER_SERVICE')->where('quinos_sales_id', 9082)->first();
        $noSettle = $this->svc('sim_supervisor', 'resolve', [80820 => null], ['reason' => 'Comped after a complaint']);
        $settle = $this->svc('sim_supervisor', 'resolve', [80820 => null], ['reason' => 'Comped after a complaint', 'confirm' => ['settle_excess' => true]]);
        $this->serviceCheck();
        $l = $this->svcLine(80820);
        $this->check($s, 'cancelled after service: reviewed and settled by a supervisor; the served record is never rewritten (served stays 1), no waste or stock entry',
            ($i['service']['cancel_after'] ?? null) === 'service' && $ex !== null && $this->res($noSettle) === 'confirmation_required' && $this->res($settle) === 'review_resolved'
            && (float) $l->qty_served === 1.0 && (float) $l->qty_settled_excess === 1.0 && $ex->refresh()->condition_cleared_at !== null,
            ($i['service']['cancel_after'] ?? '?') . ', ' . $this->res($noSettle) . ' → ' . $this->res($settle) . ", served {$l->qty_served}, settled {$l->qty_settled_excess}");

        $s = 'S53 table changes and transfers after collection';
        $this->readyOrder(9083, 50830, 7830, 80830, 106, 1);
        $this->svc('sim_runner', 'collect', [80830 => null]);
        $this->updateBill(9083, ['tableName' => 'T84']);
        $this->collect(10);
        $i = $this->passItem(80830);
        $ask = $this->svc('sim_runner', 'serve', [80830 => null]);
        $tick = $this->svc('sim_runner', 'serve', [80830 => null], ['confirm' => ['destination_confirmed' => true]]);
        $old = $this->svc('sim_runner', 'serve', [80830 => null], ['_dest' => [80830 => 'T83']]);
        $ok = $this->svc('sim_runner', 'serve', [80830 => null], ['_dest' => [80830 => 'T84']]);
        $e = ServiceEvent::query()->where('service_line_id', $this->svcLine(80830)->id)->where('event', 'served')->first();
        $this->check($s, 'a table change after collection shows both tables; a checkbox is not enough: the runner names the table served at, which must be the bill\'s table now (never redirected automatically); both tables are recorded',
            ($i['destination_changed'] ?? false) && ($i['table_at_collection'] ?? null) === 'T83' && $this->res($ask) === 'destination_changed' && $this->res($tick) === 'destination_changed'
            && $this->res($old) === 'destination_conflict' && $this->res($ok) === 'served'
            && $e?->table_at_action === 'T84' && ($e?->details['table_at_collection'] ?? null) === 'T83' && ($e?->details['served_at_table'] ?? null) === 'T84',
            ($i['table_at_collection'] ?? '?') . ' → ' . ($i['_group']['table']['now'] ?? '?') . ': ' . implode(' / ', [$this->res($ask), $this->res($tick), $this->res($old), $this->res($ok)]));
        $this->readyOrder(9085, 50850, 7850, 80850, 106, 2);
        $this->svc('sim_runner', 'collect', [80850 => null]);
        $this->q()->table('tbl_sales_lines')->where('id', 50850)->update(['quantity' => 1]);   // the quantity falls without a void: an uncertain movement
        $this->updateBill(9085, []);
        $this->collect(10);
        $this->collect(10);
        $unsure = $this->svc('sim_runner', 'serve', [80850 => 1]);
        $this->check($s, 'an uncertain bill movement (split or partial transfer not provable) blocks service for review instead of guessing the destination',
            in_array($this->res($unsure), ['destination_conflict', 'cancellation_conflict', 'supervisor_review', 'source_uncertain'], true) && (float) $this->svcLine(80850)->qty_served === 0.0,
            $this->res($unsure));
    }

    private function serviceOutageAndConcurrency(): void
    {
        $s = 'S54 collector interruption: new collection blocked, provisional records only';
        $this->readyOrder(9086, 50860, 7860, 80860, 106, 1);
        $this->tick(420);   // no collection for seven minutes: the collector is stale
        $i = $this->passItem(80860);
        $plain = $this->svc('sim_runner', 'collect', [80860 => null]);
        $accept = $this->svc('sim_runner', 'collect', [80860 => null], ['confirm' => ['accept_unverified' => true, 'checked_at_pass' => true]]);
        $noNote = $this->svc('sim_runner', 'collect', [80860 => null], ['already_taken' => true]);
        $taken = $this->svc('sim_runner', 'collect', [80860 => null], ['already_taken' => true, 'reason' => 'Taken to table 86 before the screen updated']);
        $served = $this->svc('sim_runner', 'serve', [80860 => null]);
        $resolveStale = $this->svc('sim_supervisor', 'resolve', [80860 => null], ['reason' => 'Checked']);
        $ev = ServiceEvent::query()->where('service_line_id', $this->svcLine(80860)?->id)->orderBy('id')->get();
        $this->check($s, 'while collection is stale new collection is blocked and no checkbox passes it; food already taken is recorded as PROVISIONAL with a note and opens a supervisor review; serving food in hand is provisional; review decisions wait for current evidence',
            ($i['service']['gate'] ?? null) === 'source_stale' && $this->res($plain) === 'source_stale' && $this->res($accept) === 'source_stale' && $this->res($noNote) === 'reason_required'
            && $this->res($taken) === 'collected' && ($taken['provisional'] ?? false) && $this->res($served) === 'served' && $this->res($resolveStale) === 'source_stale'
            && $ev->count() === 2 && $ev->every(fn ($e) => ($e->details['evidence'] ?? null) === 'provisional') && (bool) $this->svcLine(80860)->needs_review,
            ($i['service']['gate'] ?? '?') . ': ' . implode(' / ', [$this->res($plain), $this->res($accept), $this->res($noNote), $this->res($taken), $this->res($served), $this->res($resolveStale)]));
        $this->collect(0);
        $this->serviceCheck();
        $flag = ExceptionCase::query()->where('code', 'SERVICE_PROVISIONAL_RECORD')->where('quinos_sales_id', 9086)->whereNull('condition_cleared_at')->exists();
        $resolved = $this->svc('sim_supervisor', 'resolve', [80860 => null], ['reason' => 'Checked against Quinos: nothing cancelled']);
        $this->serviceCheck();
        $p = $this->passItem(80860, 'sim_supervisor');
        $this->check($s, 'once collection is current the provisional record raises SERVICE_PROVISIONAL_RECORD; a supervisor resolves it; the events stay labelled provisional (never upgraded)',
            $flag && $this->res($resolved) === 'review_resolved' && ExceptionCase::query()->where('code', 'SERVICE_PROVISIONAL_RECORD')->where('quinos_sales_id', 9086)->whereNotNull('condition_cleared_at')->exists()
            && ServiceEvent::query()->where('service_line_id', $this->svcLine(80860)?->id)->where('details->evidence', 'provisional')->count() === 2
            && (int) ($p['service']['provisional_records'] ?? -1) === 2,
            ($flag ? 'raised' : 'not raised') . ', ' . $this->res($resolved) . ', provisional records ' . ($p['service']['provisional_records'] ?? '?'));

        $s = 'S55 duplicate, overlapping and concurrent submissions';
        $this->readyOrder(9087, 50870, 7870, 80870, 106, 3);
        $view = $this->passItem(80870);
        $rid = 'sim-svc-tap-' . Str::random(6);
        $first = $this->svc('sim_runner', 'collect', [80870 => 2], [], $rid, [80870 => $view]);
        $repeat = $this->svc('sim_runner', 'collect', [80870 => 2], [], $rid, [80870 => $view]);
        $overlap = $this->svc('sim_runner2', 'collect', [80870 => 2], [], null, [80870 => $view]);
        $l = $this->svcLine(80870);
        $this->check($s, 'a repeated request (double tap, mobile retry) is a duplicate, never a second collection; a second runner on the same old screen is stale and names who collected',
            $this->res($first) === 'partially_collected' && $this->res($repeat) === 'duplicate' && $this->res($overlap) === 'stale'
            && str_contains((string) ($overlap['results'][0]['message'] ?? ''), 'Sim Runner') && (float) $l->qty_collected === 2.0
            && ServiceEvent::query()->where('service_line_id', $l->id)->count() === 1,
            $this->res($first) . ' / ' . $this->res($repeat) . ' / ' . $this->res($overlap) . ', collected ' . $l->qty_collected);
        $this->readyOrder(9088, 50880, 7880, 80880, 106, 1);
        $v1 = $this->passItem(80870);
        $v2 = $this->passItem(80880);
        $this->q()->table('tbl_sales_lines')->where('id', 50880)->update(['voidQuantity' => 1, 'voidReason' => 'x', 'voidTime' => $this->now()]);
        $this->updateBill(9088, []);
        $this->collect(10);
        $eventsBefore = ServiceEvent::query()->count();
        $bulk = $this->svc('sim_runner2', 'collect', [80870 => null, 80880 => null], [], null, [80870 => $v1, 80880 => $v2]);
        $res = collect($bulk['results'])->sortBy('line')->pluck('result')->all();
        $this->check($s, 'a bulk collection with one item cancelled meanwhile saves nothing at all (all or nothing) and says why per item',
            $bulk['applied'] === 0 && $res === ['not_applied', 'stale'] && ServiceEvent::query()->count() === $eventsBefore,
            implode(', ', $res));
        $retry = $this->svc('sim_runner2', 'collect', [80870 => null]);
        $serveA = $this->svc('sim_runner', 'serve', [80870 => 2], [], null, [80870 => $this->passItem(80870)]);
        $this->check($s, 'after a refresh the remaining portion is collected; serving and collecting in parallel never double count',
            $this->res($retry) === 'collected' && $this->res($serveA) === 'partially_served' && (float) $this->svcLine(80870)->qty_collected === 3.0,
            $this->res($retry) . ' / ' . $this->res($serveA));
        $this->svc('sim_runner2', 'serve', [80870 => null]);
    }

    /** Phase 6B acceptance (phase6b-implementation.md, section 20): the business decisions of 2026-12-23. */
    private function serviceAcceptance(): void
    {
        $s = 'S57 acceptance decisions: withdrawal, waiter returns, verified order types, explicit partial release, outstanding deliveries';
        // Withdrawal: waiters report and return; a supervisor withdraws with a reason; the food leaves the queue for good.
        $this->readyOrder(9092, 50920, 7920, 80920, 106, 2);
        $this->svc('sim_runner', 'collect', [80920 => null]);
        $problem = $this->svc('sim_waiter', 'problem', [80920 => null], ['kind' => 'item_problem', 'reason' => 'Guest says it is cold']);
        $ret = $this->svc('sim_waiter', 'return', [80920 => 1], ['kind' => 'item_problem']);
        $waiterDecides = $this->svc('sim_waiter', 'withdraw', [80920 => null], ['reason' => 'Not fit']);
        $before = [WorkItem::query()->count(), \App\Models\Kitchen\WorkItemEvent::query()->count()];
        $noReason = $this->svc('sim_supervisor', 'withdraw', [80920 => null]);
        $wd = $this->svc('sim_supervisor', 'withdraw', [80920 => null], ['reason' => 'Not fit to serve: cold']);
        $i = $this->passItem(80920);
        $e = ServiceEvent::query()->where('service_line_id', $this->svcLine(80920)?->id)->where('event', 'return_withdrawn')->first();
        $redeliver = $this->svc('sim_supervisor', 'release', [80920 => null], ['confirm' => ['fit_to_deliver' => true]]);
        $this->check($s, 'a waiter reports a problem and requests a return; only a supervisor withdraws, with a reason; withdrawn food leaves the delivery queue, is not redelivered, creates no kitchen work, and the incident stays linked',
            $this->res($problem) === 'problem_reported' && $this->res($ret) === 'returned' && $this->res($waiterDecides) === 'not_permitted' && $this->res($noReason) === 'reason_required'
            && $this->res($wd) === 'return_withdrawn' && (float) ($i['service']['return_pending'] ?? -1) === 0.0 && (float) ($i['service']['waiting'] ?? -1) === 0.0
            && $before === [WorkItem::query()->count(), \App\Models\Kitchen\WorkItemEvent::query()->count()]
            && count($e?->details['incident_event_ids'] ?? []) === 2 && ($e?->details['not_redelivered'] ?? false) && $this->res($redeliver) === 'nothing_returned',
            implode(' / ', [$this->res($problem), $this->res($ret), $this->res($waiterDecides), $this->res($noReason), $this->res($wd), $this->res($redeliver)]));
        $this->svc('sim_runner', 'serve', [80920 => null]);

        // Order types: only an exact, verified Quinos type maps to a workflow.
        $was = config('kitchen.service.order_type_modes');
        config(['kitchen.service.order_type_modes' => ['TAKE AWAY' => 'takeaway']]);
        try {
            foreach ([[9094, 50940, 7940, 80940, 'Take Away'], [9095, 50950, 7950, 80950, 'TAKE AWAY']] as [$b, $sl, $o, $kl, $type]) {
                $this->bill($b, 'T' . ($b % 100), ['type' => $type]);
                $this->salesLine($sl, $b, 106, self::ITEMS[106][0], 1);
                $this->kitchenOrder($o, $b, 'HOT-KDS', 'T' . ($b % 100), ['type' => $type]);
                $this->kitchenLine($kl, $o, self::ITEMS[106][0], 1, 'HOT-KDS');
            }
            $this->collect(10);
            foreach ([80940, 80950] as $kl) {
                $w = $this->work($kl)->sole();
                $this->act('sim_hot', 'ack_start', [$w]);
                $this->act('sim_hot', 'ready', [$w]);
            }
            $spelt = $this->passItem(80940)['service']['mode'] ?? null;
            $exact = $this->passItem(80950)['service'] ?? [];
            $report = \App\Services\Kitchen\Service\ServiceChecker::orderTypeMappingReport();
        } finally {
            config(['kitchen.service.order_type_modes' => $was]);
        }
        $this->check($s, 'full service is the default; an order-type mapping applies only to the exact Quinos type recorded on the order ("Take Away" is not "TAKE AWAY"); kitchen:check reports the mapped types seen in collected orders',
            $spelt === 'full' && ($exact['mode'] ?? null) === 'takeaway' && ($exact['mode_basis'] ?? null) === 'order_type' && $report['verified'] === ['TAKE AWAY'],
            "Take Away → {$spelt}, TAKE AWAY → " . ($exact['mode'] ?? '?') . ' (' . ($exact['mode_basis'] ?? '?') . '), verified ' . json_encode($report['verified']));

        // Independent release only where explicitly configured at the station.
        $this->bill(9096, 'T96');
        $this->salesLine(50960, 9096, 106, self::ITEMS[106][0], 1);
        $this->salesLine(50961, 9096, 101, self::ITEMS[101][0], 1);
        $this->kitchenOrder(7960, 9096, 'HOT-KDS', 'T96');
        $this->kitchenLine(80960, 7960, self::ITEMS[106][0], 1, 'HOT-KDS');
        $this->kitchenLine(80961, 7960, self::ITEMS[101][0], 1, 'HOT-KDS');
        $this->collect(10);
        $w = $this->work(80960)->sole();
        $this->act('sim_hot', 'ack_start', [$w]);
        $this->act('sim_hot', 'ready', [$w]);
        $together = $this->passItem(80960)['service']['gate'] ?? null;
        try {
            $this->setting('service.release_partial_groups', 1);
            $system = 'accepted';
        } catch (\InvalidArgumentException) {
            $system = 'refused';
        }
        $this->setting('service.release_partial_groups', 1, 'HOT');
        $alone = (float) ($this->passItem(80960)['service']['waiting'] ?? 0);
        $this->setting('service.release_partial_groups', null, 'HOT');
        $back = $this->passItem(80960)['service']['gate'] ?? null;
        $this->check($s, 'items released together wait for the order; independent release is never system-wide, only an explicit station setting',
            $together === 'group_not_ready' && $system === 'refused' && $alone === 1.0 && $back === 'group_not_ready',
            "{$together}; system-wide {$system}; station setting → {$alone} waiting; reset → {$back}");

        // Outstanding deliveries stay accessible until completed, however old.
        $this->readyOrder(9097, 50970, 7970, 80970, 106, 1);
        $this->svc('sim_runner2', 'collect', [80970 => null]);
        $this->tick(14 * 3600);
        $this->collect(0);
        $mine = collect($this->runnerView('sim_runner2')['mine'] ?? [])->firstWhere('line', $this->lineOf(80970));
        $served = $this->svc('sim_runner2', 'serve', [80970 => null]);
        $after = collect($this->runnerView('sim_runner2')['mine'] ?? [])->firstWhere('line', $this->lineOf(80970));
        $this->check($s, 'a delivery collected 14 hours ago (beyond the monitor window) is still on the runner page until it is served',
            $mine !== null && $this->res($served) === 'served' && $after === null, ($mine ? 'listed' : 'missing') . ', ' . $this->res($served) . ', then ' . ($after ? 'still listed' : 'gone'));
    }

    private function serviceAccountsAndEvidence(): void
    {
        $s = 'S56 restricted and display-only accounts; missing or uncertain evidence; investigation timeline';
        $this->readyOrder(9089, 50890, 7890, 80890, 106, 1);
        $display = $this->passItem(80890, 'sim_service_viewer');
        $dTry = $this->svc('sim_service_viewer', 'collect', [80890 => null]);
        $barOnly = $this->passItem(80890, 'sim_runner_bar');
        $bTry = $this->svc('sim_runner_bar', 'collect', [80890 => null]);
        $noService = (new ServiceAccess($this->staff['sim_viewer']))->canView();
        $other = $this->svc('sim_runner', 'collect', [80890 => null], ['handler_id' => $this->staff['sim_runner2']->id]);
        $this->check($s, 'display-only: shown, no action, refused; a BAR-only runner is not shown a HOT item and is refused; a station viewer has no service access; nobody records for someone else but a supervisor',
            $display !== null && collect($display['actions'])->every(fn ($a) => $a === false) && $this->res($dTry) === 'not_permitted'
            && $barOnly === null && $this->res($bTry) === 'outside_scope' && ! $noService && $this->res($other) === 'handler_not_self' && $this->svcLine(80890) === null,
            implode(' / ', [$this->res($dTry), $barOnly === null ? 'hidden' : 'shown', $this->res($bTry), $noService ? 'viewer has access' : 'viewer: no access', $this->res($other)]));
        $this->svc('sim_runner', 'collect', [80890 => null]);
        $this->svc('sim_runner', 'serve', [80890 => null]);

        // A sales line with no kitchen record: the order stays in review, nothing is collected, serving never resolves the exception.
        $this->bill(9090, 'T90');
        $this->salesLine(50900, 9090, 106, 'Sop Buntut', 1);
        $this->salesLine(50901, 9090, 101, 'Nasi Goreng Kampung', 1);   // never sent to the kitchen
        $this->kitchenOrder(7900, 9090, 'HOT-KDS', 'T90');
        $this->kitchenLine(80900, 7900, 'Sop Buntut', 1, 'HOT-KDS');
        $this->collect(10);
        $m = $this->work(80900)->sole();
        $this->act('sim_hot', 'ack_start', [$m]);
        $this->act('sim_hot', 'ready', [$m]);
        $this->advance(400, 60);
        app(IntegrityChecker::class)->run($this->now());
        $i = $this->passItem(80900);
        $try = $this->svc('sim_runner', 'collect', [80900 => null]);
        $missing = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('quinos_sales_id', 9090)->whereNull('condition_cleared_at')->first();
        $sup = $this->svc('sim_supervisor', 'serve_direct', [80900 => null], ['confirm' => ['direct_confirmed' => true], 'reason' => 'Served from the pass']);
        app(IntegrityChecker::class)->run($this->now());
        $this->serviceCheck();
        $this->check($s, 'a missing kitchen record holds the order (blocking exception linked); nothing is collected; the missing-record exception is never resolved by service',
            ($i['service']['gate'] ?? null) === 'group_review' && ($i['_group']['coordination']['missing'][0]['url'] ?? null) !== null
            && $this->res($try) === 'source_uncertain' && $missing !== null && $missing->refresh()->condition_cleared_at === null && $missing->status !== 'resolved'
            && in_array($this->res($sup), ['wrong_workflow', 'source_uncertain'], true),
            ($i['service']['gate'] ?? '?') . ', ' . $this->res($try) . ', supervisor ' . $this->res($sup) . ', exception ' . ($missing ? $missing->status : 'none'));

        $inv = app(OrderInvestigation::class)->build(9071);
        $svc = collect($inv['kitchen'] ?? [])->flatMap(fn ($k) => $k['lines'])->map(fn ($l) => $l['service'] ?? null)->filter()->first();
        $d = $svc['durations'] ?? [];
        $this->check($s, 'Order Investigation lists the collection and service events with their handlers and durations; unobserved spans say so, never invented',
            $svc !== null && collect($svc['events'])->pluck('event')->contains('collected') && collect($svc['events'])->pluck('event')->contains('served')
            && ($d['Ready → collection']['seconds'] ?? null) !== null && ($d['Overall (send → fully served)']['note'] ?? null) === 'Not observed'
            && ($d['Ready → direct service']['note'] ?? null) === 'Not observed',
            count($svc['events'] ?? []) . ' event(s); overall ' . ($d['Overall (send → fully served)']['note'] ?? json_encode($d['Overall (send → fully served)'] ?? null)));

        $sum = $this->serviceCheck();
        $this->check($s, 'time-based service findings stay off until thresholds are approved; no service call queried Quinos; nothing written to Quinos',
            ($sum['time_based']['collection_minutes'] ?? null) === 'off' && ($sum['time_based']['delivery_minutes'] ?? null) === 'off'
            && ExceptionCase::query()->whereIn('code', ['SERVICE_AWAITING_COLLECTION', 'SERVICE_AWAITING_DELIVERY'])->count() === 0 && $this->serviceForeign === 0,
            json_encode($sum['time_based'] ?? null) . ', ' . $this->serviceForeign . ' foreign quer(ies)');
        $this->advance(30);
    }

    private function recovery(): RecoveryService
    {
        return app(RecoveryService::class);
    }

    private function rid(): string
    {
        return 'sim-r' . (++$this->requests) . '-' . Str::random(8);
    }

    /** Run a recovery call: 'ok' or the refusal reason. */
    private function rec(callable $fn, mixed &$out = null): string
    {
        $this->inRecovery = true;
        try {
            $out = $fn();

            return 'ok';
        } catch (RecoveryRefused $e) {
            return $e->reason;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return $e->getStatusCode() === 403 ? 'not_permitted' : 'http_' . $e->getStatusCode();
        } finally {
            $this->inRecovery = false;
        }
    }

    /** @param list<WorkItem> $items @return array{0: string, 1: ?RecoveryAttempt} */
    private function ask(string $username, int $kitchenOrder, string $station, array $items, array $in = [], ?string $requestId = null, ?string $now = null): array
    {
        $o = SourceOrder::query()->where('quinos_kitchen_order_id', $kitchenOrder)->firstOrFail();
        $key = $this->stations[$station]->id;
        $now ??= $this->now();
        $ids = array_map(fn (WorkItem $w) => $w->id, $items);
        $in += ['method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'The ticket did not reach the pass.'];
        $in['preview_hash'] ??= app(RecoveryEvidence::class)->assess($o, $key, $ids, $now)['hash'];
        $x = null;
        $r = $this->rec(fn () => $this->recovery()->request($this->staff[$username], $o, $key, $ids, $in, $requestId ?? $this->rid(), $now), $x);

        return [$r, $x];
    }

    /** One recovery action: its event name ('duplicate' when repeated) or the refusal reason. */
    private function step(string $username, ?RecoveryAttempt $x, string $action, array $args = [], ?int $version = null, ?string $requestId = null): string
    {
        if ($x === null) {
            return 'no attempt';
        }
        $u = $this->staff[$username];
        $v = $version ?? (int) RecoveryAttempt::query()->whereKey($x->id)->value('version');
        $rid = $requestId ?? $this->rid();
        $now = $this->now();
        $svc = $this->recovery();
        $res = null;
        $r = $this->rec(fn () => match ($action) {
            'review' => $svc->review($u, $x->id, $v, $args['note'] ?? 'Checked with the station.', $rid, $now),
            'reject' => $svc->reject($u, $x->id, $v, $args['note'] ?? 'Not needed.', $rid, $now),
            'refresh' => $svc->refresh($u, $x->id, $v, $args['hash'] ?? '', $rid, $now),
            'authorise' => $svc->authorise($u, $x->id, $v, (bool) ($args['confirm'] ?? false), $rid, $now),
            'generate' => $svc->generate($u, $x->id, $v, (int) ($args['width'] ?? 80), $rid, $now),
            'handoff' => $svc->handoff($u, $x->id, $v, $args['note'] ?? null, $rid, $now),
            'receipt' => $svc->reportReceipt($u, $x->id, $v, $args['note'] ?? '', $rid, $now),
            'link' => $svc->linkActivity($u, $x->id, $v, (int) ($args['activity'] ?? 0), $rid, $now),
        }, $res);

        return $r === 'ok' ? (string) $res['result'] : $r;
    }

    /** @return list<array<string, mixed>> every work item's workflow state */
    private function workState(): array
    {
        return WorkItem::query()->orderBy('id')->get(['id', 'status', 'version', 'qty_started', 'qty_ready', 'cancel_notice', 'needs_review'])->toArray();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    /** @param list<WorkItem> $items */
    private function act(string $username, string $action, array $items, ?float $qty = null, ?string $requestId = null, ?int $version = null): array
    {
        $u = $this->staff[$username];

        return app(Preparation::class)->act($u, new StationAccess($u), $action,
            array_map(fn (WorkItem $w) => ['id' => $w->id, 'version' => $version ?? (int) WorkItem::query()->whereKey($w->id)->value('version')], $items),
            $qty, $requestId ?? ('sim-' . (++$this->requests) . '-' . Str::random(8)), 'item', $this->now());
    }

    private function correct(string $username, WorkItem $w, array $target, string $reason, ?int $version = null): array
    {
        $u = $this->staff[$username];

        return app(Preparation::class)->correct($u, new StationAccess($u), $w->id, $version ?? (int) WorkItem::query()->whereKey($w->id)->value('version'),
            $target, $reason, 'sim-c' . (++$this->requests) . '-' . Str::random(8), $this->now());
    }

    private function res(array $r): string
    {
        return (string) ($r['results'][0]['result'] ?? 'none');
    }

    private function loadActors(): void
    {
        foreach (array_keys(self::STAFF) as $u) {
            $this->staff[$u] = StaffUser::query()->where('username', $u)->firstOrFail()->load('permissions');
        }
        foreach (array_keys(self::STATIONS) as $code) {
            $this->stations[$code] = Station::query()->where('code', $code)->firstOrFail();
        }
    }

    // ── Phase 6C.2: Kitchen Analytics dashboard (S58) ────────────────────────────────

    /** Phase 6C.2B: a station in observation only records no workflow and raises no workflow alert, while a missing record is still found. */
    private function observationOnlyStation(): void
    {
        $s = 'S59 observation-only station (Phase 6C.2B)';
        $this->setting('monitor.operating_mode', KitchenSettings::MODE_OBSERVATION, 'BAR');
        $this->advance(20);
        $this->bill(9999, 'T99');
        $this->salesLine(50998, 9999, 102, 'Es Teh Manis', 1);
        $this->salesLine(50999, 9999, 107, 'Jus Alpukat', 1);   // never sent to the kitchen
        $this->kitchenOrder(7999, 9999, 'BAR-KDS', 'T99');
        $this->kitchenLine(80999, 7999, 'Es Teh Manis', 1, 'BAR-KDS');
        $this->collect(10);
        $w = $this->work(80999)->sole();
        $r = $this->ack('sim_bar', [$w->id], 'item');
        $w->refresh();
        $this->check($s, 'new work records observation only and is never a requirement for the Expo; acknowledgement is refused',
            $w->workflow_mode === WorkItem::MODE_OBSERVATION && $w->coord_role === WorkItem::ROLE_OBSERVER && $w->status === 'pending'
            && ($r['results'][0]['result'] ?? null) === 'observation_only',
            "mode {$w->workflow_mode}, role {$w->coord_role}, status {$w->status}, ack " . ($r['results'][0]['result'] ?? '?'));
        $this->advance(400, 60);   // past the acknowledgement threshold and the missing-record grace period
        $ack = app(AcknowledgementChecker::class)->run($this->now());
        app(IntegrityChecker::class)->run($this->now());
        $overdue = ExceptionCase::query()->where('code', AcknowledgementChecker::CODE)->get()->filter(fn ($e) => (int) ($e->details['kitchen_order'] ?? 0) === 7999)->count();
        $expo = ExceptionCase::query()->where('code', 'EXPO_PROGRESS_UNAVAILABLE')->where('quinos_sales_id', 9999)->count();
        $missing = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('quinos_sales_id', 9999)->whereNull('condition_cleared_at')->exists();
        $req = (($this->expoGroups(7999)[0] ?? [])['items'][0]['requirements'][0] ?? []);
        $this->check($s, 'no acknowledgement or Expo alert, the Expo shows it excluded as observation only, a missing kitchen record is still found',
            $overdue === 0 && $expo === 0 && $missing && ($req['exclusion'] ?? null) === 'observation',
            "WF_ACK_OVERDUE {$overdue}, EXPO_PROGRESS_UNAVAILABLE {$expo}, missing " . ($missing ? 'found' : 'not found') . ', expo ' . ($req['exclusion'] ?? $req['state'] ?? '?')
            . ', skipped observation ' . (int) ($ack['skipped']['observation_only'] ?? $ack['observation_only'] ?? 0));
        // Phase 6E.1 (RM-01): the item, not only its requirement, reads observation only; it was reported as cancelled.
        $item = (($this->expoGroups(7999)[0] ?? [])['items'][0] ?? []);
        $this->check($s, 'the observation-only item is shown as observation only on the Expo, never as cancelled (RM-01)',
            ($item['state'] ?? null) === 'excluded' && ($item['exclusion'] ?? null) === 'observation',
            'item ' . ($item['state'] ?? '?') . ', exclusion ' . ($item['exclusion'] ?? '?'));
        $this->setting('monitor.operating_mode', null, 'BAR');
    }

    /**
     * Phase 6C.2C: a Gelato Bar set up on the portal only: a new station in observation only, a category rule on the
     * BAR printer, an instruction rule for a modifier and a retail exclusion. Quinos is unchanged; names and ids are
     * simulation data (nothing in the code knows them).
     */
    private function gelatoBarByRules(): void
    {
        $s = 'S60 Gelato Bar by portal routing rules (Phase 6C.2C)';
        if (! \App\Services\Kitchen\Routing\RoutingRules::tablesReady()) {
            $this->check($s, 'routing-rule tables exist in the simulation database', false, 'migration 2027_01_01_000001 not applied');

            return;
        }
        $q = $this->q();
        $q->table('tbl_categories')->updateOrInsert(['id' => 20], ['code' => 'GEL', 'name' => 'Gelato']);
        $q->table('tbl_categories')->updateOrInsert(['id' => 21], ['code' => 'MER', 'name' => 'Merchandise']);
        foreach ([301 => ['Gelato Cup', 20, 0], 302 => ['T.Skip', 20, 1], 303 => ['Tumbler', 21, 0]] as $id => [$name, $cat, $mod]) {
            $q->table('tbl_items')->updateOrInsert(['id' => $id], ['name' => $name, 'active' => 1, 'sales' => 1, 'modifier' => $mod, 'category_id' => $cat,
                'prepTime' => 0, 'image' => 'SIM-NEVER-READ', 'printer1_id' => 2]);
        }
        $quinosBefore = json_encode($q->table('tbl_items')->orderBy('id')->get(['id', 'printer1_id', 'printer2_id', 'printer3_id', 'printer4_id'])->all());
        $this->advance(310, 60);   // past the 300 s configuration cycle: snapshots of the new items and categories
        $admin = $this->staff['sim_supervisor'];
        $stations = app(StationService::class);
        $gel = Station::query()->where('code', 'GELATO')->first() ?? $stations->create(['code' => 'GELATO', 'name' => 'Gelato Bar', 'description' => 'Simulation',
            'kind' => 'preparation', 'sort_order' => 5], $admin);
        if ($gel->status === 'draft') {
            $stations->apply($gel->refresh(), $gel->version, $stations->preview($gel)['hash'], $admin);   // published with no printer of its own
        }
        $this->stations['GELATO'] = $gel->refresh();
        $this->setting('monitor.operating_mode', KitchenSettings::MODE_OBSERVATION, 'GELATO');
        $rules = app(\App\Services\Kitchen\Routing\RoutingRuleService::class);
        if (\App\Models\Kitchen\RoutingRule::query()->where('state', 'applied')->doesntExist()) {
            $rules->draft(['scope' => 'category', 'category' => 20, 'printer' => 2, 'action' => 'station', 'station' => $gel->id, 'reason' => 'Simulation: gelato to the Gelato Bar'], $admin);
            $rules->draft(['scope' => 'item', 'item' => 302, 'action' => 'instruction', 'reason' => 'Simulation: topping instruction'], $admin);
            $rules->draft(['scope' => 'category', 'category' => 21, 'printer' => 2, 'action' => 'exclude', 'reason' => 'Simulation: retail, no preparation'], $admin);
        }
        $preview = $rules->preview();
        if ($preview['adds']->isNotEmpty()) {
            $rules->apply($preview['hash'], $admin);
        }
        $this->advance(20);
        $this->bill(9998, 'G1');
        $this->salesLine(50990, 9998, 301, 'Gelato Cup', 1);
        $this->salesLine(50991, 9998, 302, 'T.Skip', 1, ['parent_id' => 50990]);
        $this->salesLine(50992, 9998, 303, 'Tumbler', 1);
        $this->salesLine(50993, 9998, 102, 'Es Teh Manis', 1);
        $this->kitchenOrder(7998, 9998, 'BAR-KDS', 'G1');
        $this->kitchenLine(80990, 7998, 'Gelato Cup', 1, 'BAR-KDS', 0, ['modifiers' => 'Strawberry|T.Skip']);
        $this->kitchenLine(80991, 7998, 'T.Skip', 1, 'BAR-KDS', 0, ['parent_id' => 80990]);
        $this->kitchenLine(80992, 7998, 'Tumbler', 1, 'BAR-KDS');
        $this->kitchenLine(80993, 7998, 'Es Teh Manis', 1, 'BAR-KDS');
        $this->collect(10);
        $this->collect(10);   // a repeated cycle creates nothing twice
        $at = fn (int $line) => $this->work($line)->map(fn ($w) => $w->assignment === 'ignored' ? 'excluded' : (Station::query()->find($w->station_id)?->code ?? 'unassigned'))->implode('+');
        $cup = $this->work(80990)->first();
        $this->check($s, 'the cup and its topping line go to the Gelato Bar by rule, retail is excluded, other drinks stay at the Bar',
            $at(80990) === 'GELATO' && $at(80991) === 'GELATO' && $at(80992) === 'excluded' && $at(80993) === 'BAR' && $cup?->routing_rule_id !== null,
            "cup {$at(80990)}, T.Skip {$at(80991)}, tumbler {$at(80992)}, tea {$at(80993)}");
        $this->check($s, 'the Gelato Bar records observation only (no workflow, never an Expo requirement); nothing is duplicated',
            $cup?->workflow_mode === WorkItem::MODE_OBSERVATION && $cup?->coord_role === WorkItem::ROLE_OBSERVER
            && $this->work(80990)->count() === 1 && $this->work(80991)->count() === 1,
            "mode {$cup?->workflow_mode}, role {$cup?->coord_role}, cup items " . $this->work(80990)->count());
        $this->check($s, 'Quinos item routing is unchanged by the portal rules',
            $quinosBefore === json_encode($q->table('tbl_items')->orderBy('id')->get(['id', 'printer1_id', 'printer2_id', 'printer3_id', 'printer4_id'])->all()), 'tbl_items printer slots compared');
    }

    private function analyticsDashboard(): void
    {
        $s = 'S58 analytics dashboard: one calculation, station scope, live attention';
        $app = (string) config('kitchen.app_connection');
        $foreign = 0;
        DB::listen(function ($q) use ($app, &$foreign) {
            $foreign += $q->connectionName !== $app ? 1 : 0;
        });
        $metrics = app(\App\Services\Kitchen\Analytics\KitchenMetrics::class);
        $dashboard = app(\App\Services\Kitchen\Analytics\AnalyticsDashboard::class);
        // Yesterday and today: S57 moves the frozen clock past midnight, so the scenarios above span two days.
        $today = Carbon::now('Asia/Jakarta')->format('Y-m-d');
        $query = \App\Services\Kitchen\Analytics\AnalyticsQuery::fromInput(['preset' => 'custom', 'from' => Carbon::now('Asia/Jakarta')->subDay()->format('Y-m-d'), 'to' => $today]);
        $sup = new \App\Services\Kitchen\Analytics\AnalyticsAccess($this->staff['sim_supervisor']);
        $view = new \App\Services\Kitchen\Analytics\AnalyticsAccess($this->staff['sim_viewer']);
        $whole = $dashboard->build($query, $sup, $sup->scope([]));
        $ref = $metrics->cohort($query->window(), []);
        $this->check($s, 'the dashboard shows the KitchenMetrics figures of the same selection', $whole['kpis']['orders']['value'] === $ref['volume']['V1_bills']
            && $whole['kpis']['sends']['value'] === $ref['volume']['V2_sends'] && $whole['kpis']['items']['value'] === $ref['volume']['V3_order_lines']
            && $whole['kpis']['completed']['value'] === $ref['volume']['V10_order_completion']['completed'] && array_sum($whole['hourly']['sends']) + $whole['hourly']['without_send_time'] === $ref['volume']['V2_sends']
            && ($whole['kpis']['prep']['median'] ?? null) === $ref['time']['T5']['median'] && array_sum($whole['daily']['sends']) === $ref['volume']['V2_sends']
            && $ref['volume']['V2_sends'] > 0,
            "V1 {$ref['volume']['V1_bills']}, V2 {$ref['volume']['V2_sends']}, V3 {$ref['volume']['V3_order_lines']} ({$query->from}, as of " . $query->window()->asOfString() . ', now ' . Carbon::now()->format('Y-m-d H:i:s') . ')');
        $hot = $this->stations['HOT']->id;
        $scoped = $dashboard->build($query, $view, $view->scope([]));
        $this->check($s, 'a HOT-only viewer sees HOT only, and no whole-kitchen section', $view->scope([]) === [$hot] && array_keys($scoped['stations']) === [$hot]
            && ! isset($scoped['oversight']) && ! isset($scoped['coverage']) && $scoped['attention']['L1_open_exceptions'] === null && $scoped['journey'] === null
            && $scoped['kpis']['sends']['value'] <= $whole['kpis']['sends']['value'], json_encode(array_keys($scoped['stations'])));
        $refused = false;
        try {
            $view->scope([$this->stations['BAR']->id]);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $refused = $e->getStatusCode() === 403;
        }
        $this->check($s, 'a station outside the viewer\'s scope is refused, never dropped', $refused, $refused ? '403' : 'accepted');
        $two = $ref;   // the selection is the live horizon (yesterday and today)
        $this->check($s, 'live outstanding orders equal the outstanding sends of yesterday and today', $whole['attention']['L7_longest_outstanding']['count'] === $two['volume']['V10_order_completion']['outstanding'],
            $whole['attention']['L7_longest_outstanding']['count'] . ' / ' . $two['volume']['V10_order_completion']['outstanding']);
        $this->check($s, 'the dashboard never queries Quinos', $foreign === 0, "{$foreign} foreign queries");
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

        // Every action shown, so cards expose their action lists; permission is checked when acting.
        return app(MonitorFeed::class)->build([$id], ['viewer_id' => $sup->id, 'ack_station_ids' => [$id], 'links' => ['investigation' => true, 'exceptions' => true],
            'actions' => [$id => array_fill_keys(array_keys(StationAccess::ACTION_PERMISSIONS), true)]], $this->now());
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
        $day = substr($this->now(), 0, 10);
        $this->q()->table('tbl_sales')->updateOrInsert(['id' => $id], $extra + ['tableName' => $table, 'type' => 'DINE IN', 'pax' => 2,
            'created' => $this->now(), 'createdAt' => 'POS-1', 'closed' => 0, 'version' => 1,
            'date' => "{$day} 00:00:00", 'dateIndex' => (int) str_replace('-', '', substr($day, 0, 7))]);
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
