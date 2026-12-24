<?php

namespace App\Services\Kitchen\Simulation;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AckThresholds;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Collector\KitchenCollector;
use App\Services\Kitchen\Sync\KitchenSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Phase 6C.2 acceptance: a deterministic, realistic synthetic analytics scenario (phase6c2-implementation.md §15.7).
 *
 * Fifteen service days (fourteen complete days ending yesterday, and today up to the build time) of kitchen evidence,
 * written straight into the kitchen tables of the ANALYTICS simulation profile (KITCHEN_SIMULATION_PROFILE=analytics:
 * storage/app/kitchen-simulation-analytics), exactly as the collector, the stations and the service pages leave them.
 * Every time is simulated (no waiting); every value comes from a seeded generator, so a rebuild on the same anchor date
 * gives the same rows and figures. Never the operational simulation directory, the application database or Quinos.
 *
 * Realistic, non-zero durations: per-station preparation, normal and delayed acknowledgement, partial preparation
 * (two-portion lines ready one portion first), collection and delivery delays, direct service (bar drinks), takeaway,
 * multi-station items (HOT + COLD platter), cancellations (full and partial), missing tickets (exceptions and recovery
 * attempts), monitoring interruptions (sends observed late, timing outside coverage), missing timestamps (a skipped
 * preparation start, sends without a Quinos send time, bills without a business date) and uncertain timestamps
 * (terminal clock offsets unknown or too wide). A setting change (BAR thresholds) six days ago.
 *
 * The generator also keeps its own PLAN: each duration it intended, derived from its own variables with the definitions
 * of analytics-metric-dictionary.md written out again here (not by calling the analytics code). verify() compares the
 * plan's count, average, median, P90 and P95 (nearest rank, computed here) with KitchenMetrics for several windows.
 */
final class AnalyticsScenario
{
    public const SEED = 6302;

    public const DAYS = 14;

    /** code => [name, sort] */
    public const STATIONS = ['HOT' => ['Hot kitchen', 1], 'COLD' => ['Cold kitchen', 2], 'BAR' => ['Bar', 3], 'PASTRY' => ['Pastry', 4]];

    /**
     * Menu: name => [quinos item id, category id, department, weight, stations => mode, service (full|direct), price band].
     * Preparation and acknowledgement durations by station are in self::PREP and self::ACK.
     */
    private const MENU = [
        'Nasi Goreng Kampung' => [1101, 1, 'FOOD', 14, ['HOT' => 'preparation'], 'full'],
        'Mie Goreng Jawa' => [1102, 1, 'FOOD', 10, ['HOT' => 'preparation'], 'full'],
        'Sate Ayam Madura' => [1103, 1, 'FOOD', 9, ['HOT' => 'preparation'], 'full'],
        'Iga Bakar' => [1104, 1, 'FOOD', 5, ['HOT' => 'preparation'], 'full'],
        'Gado-gado' => [1201, 1, 'FOOD', 6, ['COLD' => 'preparation'], 'full'],
        'Asinan Bogor' => [1202, 1, 'FOOD', 3, ['COLD' => 'preparation'], 'full'],
        'Nasi Campur Platter' => [1301, 1, 'FOOD', 4, ['HOT' => 'preparation', 'COLD' => 'preparation'], 'full'],
        'Es Teh Manis' => [2101, 2, 'BEVERAGE', 16, ['BAR' => 'acknowledgement'], 'direct'],
        'Kopi Susu Gula Aren' => [2102, 2, 'BEVERAGE', 11, ['BAR' => 'preparation'], 'full'],
        'Jus Alpukat' => [2103, 2, 'BEVERAGE', 6, ['BAR' => 'preparation'], 'full'],
        'Pisang Goreng Keju' => [3101, 3, 'DESSERT', 6, ['PASTRY' => 'preparation'], 'full'],
        'Klepon Cake' => [3102, 3, 'DESSERT', 3, ['PASTRY' => 'preparation'], 'full'],
    ];

    private const CATEGORIES = [1 => 'Makanan', 2 => 'Minuman', 3 => 'Dessert'];

    /** Acknowledgement seconds by station: [normal min, normal max, delayed min, delayed max, delayed per mille]. */
    private const ACK = ['HOT' => [25, 115, 160, 540, 70], 'COLD' => [20, 90, 150, 420, 50], 'BAR' => [10, 70, 130, 360, 90], 'PASTRY' => [35, 140, 200, 600, 60]];

    /** Preparation seconds (start to fully ready) by station: [min, max, slow per mille, slow extra max]. */
    private const PREP = ['HOT' => [420, 960, 80, 900], 'COLD' => [210, 480, 50, 300], 'BAR' => [75, 260, 60, 240], 'PASTRY' => [300, 690, 70, 420]];

    /** Bills by Asia/Jakarta clock hour (relative weights). */
    private const HOURS = [10 => 2, 11 => 5, 12 => 10, 13 => 9, 14 => 4, 15 => 3, 16 => 3, 17 => 5, 18 => 9, 19 => 11, 20 => 8, 21 => 4];

    /** BAR thresholds changed six days before the anchor at 14:00 (KitchenSettings history). */
    public const BAR_THRESHOLDS = ['monitor.ack_warning_seconds' => '60', 'monitor.ack_overdue_seconds' => '180'];

    /** username => [name, permissions, stations] */
    public const ACCOUNTS = [
        'ana_manager' => ['Analytics Manager', ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations',
            'kitchen.exceptions.view', 'kitchen.recovery.view', 'kitchen.health.view', 'kitchen.investigation.view'], []],
        'ana_analytics_only' => ['Analytics Only Manager', ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.analytics.diagnostics', 'kitchen.analytics.allStations'], []],
        'ana_hot' => ['Hot Kitchen Lead', ['kitchen.analytics.view', 'kitchen.analytics.performance', 'kitchen.recovery.view'], ['HOT']],
        'ana_hot_bar' => ['Hot and Bar Lead', ['kitchen.analytics.view', 'kitchen.analytics.performance'], ['HOT', 'BAR']],
        'ana_unassigned' => ['Unassigned Analyst', ['kitchen.analytics.view'], []],
    ];

    private int $rng = self::SEED;

    private string $anchor;   // today, Y-m-d (Asia/Jakarta)

    private int $cutoff;      // build time: nothing happens after it

    /** @var array<string, int> */
    private array $station = [];

    /** @var array<string, int> */
    private array $seq = [];

    /** @var array<string, list<array>> table => rows */
    private array $rows = [];

    /** @var list<array{0: string, 1: ?string, 2: string, 3: int}> plan samples: [metric, station code|null, send date, seconds] */
    private array $plan = [];

    /** @var array<string, array<string, int>> send date => counters */
    private array $counts = [];

    /** @var list<array{int, int}> coverage gaps [from, to] (all streams) */
    private array $gaps = [];

    /** @var list<array{int, int}> gap of the kitchen orders stream only */
    private array $orderGaps = [];

    private int $barChange;

    public function __construct(?Carbon $now = null)
    {
        $now ??= Carbon::now(AnalyticsWindow::TIMEZONE);
        $this->anchor = $now->copy()->setTimezone(AnalyticsWindow::TIMEZONE)->format('Y-m-d');
        $this->cutoff = $now->getTimestamp();
        $this->barChange = strtotime($this->day(-6) . ' 14:00:00');
        $this->gaps = [[strtotime($this->day(-4) . ' 18:20:00'), strtotime($this->day(-4) . ' 18:55:00')]];
        $this->orderGaps = [[strtotime($this->day(-9) . ' 12:26:00'), strtotime($this->day(-9) . ' 12:36:00')]];
    }

    public static function assertProfile(): void
    {
        SimulationMode::assertIsolated();
        if (! app()->environment('testing') && ! SimulationMode::analytics()) {
            throw new RuntimeException('Refused: the analytics scenario runs only with ' . SimulationMode::ENV . '=1 and ' . SimulationMode::PROFILE_ENV . '=analytics.');
        }
    }

    public function anchor(): string
    {
        return $this->anchor;
    }

    // ── Deterministic generator ──────────────────────────────────────────────────────────────

    private function next(): int
    {
        // xorshift32: the same sequence on every PHP build (no global mt_rand state).
        $x = $this->rng;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->rng = $x & 0xFFFFFFFF;

        return $this->rng;
    }

    private function int(int $a, int $b): int
    {
        return $a + $this->next() % ($b - $a + 1);
    }

    private function chance(int $perMille): bool
    {
        return $this->next() % 1000 < $perMille;
    }

    /** @param array<string|int, int> $weights */
    private function pick(array $weights): string|int
    {
        $r = $this->next() % array_sum($weights);
        foreach ($weights as $k => $w) {
            if ($r < $w) {
                return $k;
            }
            $r -= $w;
        }

        return array_key_last($weights);
    }

    private function day(int $offset): string
    {
        return date('Y-m-d', strtotime($this->anchor . ' 12:00:00') + $offset * 86400);
    }

    private static function at(?int $t): ?string
    {
        return $t === null ? null : date('Y-m-d H:i:s', $t);
    }

    private function id(string $kind): int
    {
        return $this->seq[$kind] = ($this->seq[$kind] ?? ['bill' => 880000, 'korder' => 500000, 'kline' => 600000, 'sline' => 700000][$kind] ?? 0) + 1;
    }

    private function add(string $table, array $row): int
    {
        $id = $row['id'] ?? $this->id('row:' . $table);
        $this->rows[$table][] = ['id' => $id] + $row;

        return $id;
    }

    private function count(string $date, string $key, int $by = 1): void
    {
        $this->counts[$date][$key] = ($this->counts[$date][$key] ?? 0) + $by;
    }

    /** Monitoring resumes at the end of a gap: a send in a gap is first observed then. */
    private function observed(int $sendAt): array
    {
        foreach ([...$this->gaps, ...$this->orderGaps] as [$a, $b]) {
            if ($sendAt >= $a && $sendAt < $b) {
                return [$b + $this->int(2, 20), true];
            }
        }

        return [$sendAt + $this->int(3, 9), false];
    }

    // ── Build ────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, string> username => password (written to the profile's accounts file, never printed) */
    public function build(): array
    {
        self::assertProfile();
        $db = DB::connection((string) config('kitchen.app_connection', 'mysql'));
        if ($db->table('kitchen_source_orders')->exists()) {
            throw new RuntimeException('Refused: the analytics simulation database is not empty (kitchen:simulate analytics wipes it first).');
        }
        $created = $this->day(-30) . ' 08:00:00';
        $admin = StaffUser::query()->create(['username' => 'ana_admin', 'name' => 'Analytics Scenario', 'is_active' => false, 'password' => Hash::make(Str::password(24))]);
        foreach (self::STATIONS as $code => [$name, $sort]) {
            $this->station[$code] = (int) $db->table('kitchen_stations')->insertGetId(['code' => $code, 'name' => $name, 'kind' => 'preparation', 'status' => 'active',
                'sort_order' => $sort, 'created_by' => $admin->id, 'created_at' => $created, 'updated_at' => $created]);
        }
        $passwords = [];
        foreach (self::ACCOUNTS as $username => [$name, $permissions, $stations]) {
            $u = StaffUser::query()->create(['username' => $username, 'name' => $name, 'is_active' => true,
                'password' => Hash::make($passwords[$username] = Str::password(16, symbols: false))]);
            foreach ($permissions as $p) {
                SecurityPermission::query()->create(['staff_user_id' => $u->id, 'route_name' => $p, 'can_view' => true]);
            }
            foreach ($stations as $code) {
                $db->table('kitchen_station_staff')->insert(['station_id' => $this->station[$code], 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => $admin->id,
                    'created_at' => $created, 'updated_at' => $created]);
            }
        }
        foreach (self::CATEGORIES as $id => $name) {
            $db->table('kitchen_category_snapshots')->insert(['quinos_category_id' => $id, 'name' => $name, 'config_hash' => 'ana-c' . $id, 'observed_from' => $created,
                'created_at' => $created, 'updated_at' => $created]);
        }
        $routing = [];
        foreach (self::MENU as $name => [$item, $category]) {
            $routing[$name] = (int) $db->table('kitchen_item_routing_snapshots')->insertGetId(['quinos_item_id' => $item, 'name' => $name, 'category_id' => $category,
                'routing_hash' => 'ana-r' . $item, 'observed_from' => $created, 'created_at' => $created, 'updated_at' => $created]);
        }
        foreach (self::BAR_THRESHOLDS as $key => $value) {
            $at = self::at($this->barChange);
            $db->table('kitchen_setting_changes')->insert(['scope' => 'station', 'scope_id' => $this->station['BAR'], 'key' => $key, 'old_value' => null,
                'new_value' => $value, 'reason' => 'Bar is quicker to acknowledge: tighter targets', 'actor_id' => $admin->id, 'created_at' => $at]);
            $db->table('kitchen_settings')->insert(['scope' => 'station', 'scope_id' => $this->station['BAR'], 'key' => $key, 'value' => $value, 'version' => 1,
                'updated_by' => $admin->id, 'created_at' => $at, 'updated_at' => $at]);
        }

        for ($k = self::DAYS; $k >= 0; $k--) {
            $this->serviceDay($this->day(-$k), $k === 0, $routing);
        }
        $this->earlierUnresolved($routing);
        $this->monitoring();

        foreach (array_keys($this->rows) as $table) {
            $rows = $this->rows[$table];
            unset($this->rows[$table]);
            // One column list per table (a multi-row insert needs it): a column a row leaves out is a nullable time.
            $columns = array_fill_keys(array_keys(array_merge(...$rows)), null);
            $rows = array_map(static fn ($r) => array_merge($columns, $r), $rows);
            foreach (array_chunk($rows, 200) as $chunk) {
                $db->table($table)->insert($chunk);
            }
        }
        $this->rows = [];   // written: release the buffers before verify() reads the figures back
        $this->writeExpectations();

        return $passwords;
    }

    /** @param array<string, int> $routing */
    private function serviceDay(string $date, bool $today, array $routing): void
    {
        $weekday = (int) date('N', strtotime($date));
        $bills = 46 + ($weekday >= 5 ? 16 : 0) + $this->int(0, 10);
        if (! $today) {
            $this->count($date, 'planned_bills', $bills);
        }
        for ($b = 0; $b < $bills; $b++) {
            $hour = (int) $this->pick(self::HOURS);
            $open = strtotime(sprintf('%s %02d:%02d:%02d', $date, $hour, $this->int(0, 59), $this->int(0, 59)));
            $this->bill($date, $open, $today, $routing);
        }
        // One bill certainly sent during each monitoring interruption (observed late, timing outside coverage).
        foreach ([...$this->gaps, ...$this->orderGaps] as [$a]) {
            if (date('Y-m-d', $a) === $date) {
                $this->bill($date, $a - 25, $today, $routing);
            }
        }
        if (! $today) {
            // A late bill whose dessert is sent after midnight: business date the service day, send date the next day.
            $this->bill($date, strtotime("$date 23:41:00"), false, $routing, strtotime("$date 23:41:00") + 31 * 60);
        }
        // Terminal clocks: POS1 measured within a few seconds, except two days of uncertain offsets; POS2 never measured.
        $wide = in_array($date, [$this->day(-5), $this->day(-11)], true);
        $this->add('kitchen_terminal_clocks', ['terminal' => 'POS1', 'method' => 'collector_bound', 'sample_date' => $date, 'offset_min_seconds' => $wide ? -40 : 2,
            'offset_max_seconds' => $wide ? 260 : 6, 'sample_count' => 40, 'upper_sample_count' => 40, 'measured_at' => "$date 23:00:00", 'valid_from' => "$date 00:00:00",
            'created_at' => "$date 23:00:00", 'updated_at' => "$date 23:00:00"]);
    }

    /** @param array<string, int> $routing */
    private function bill(string $date, int $open, bool $today, array $routing, ?int $secondAt = null): void
    {
        if ($open > $this->cutoff - 60) {
            return;
        }
        $bill = $this->id('bill');
        $takeaway = $secondAt === null && $this->chance(220);
        $table = $takeaway ? 'TA' . $this->int(1, 30) : 'T' . str_pad((string) $this->int(1, 32), 2, '0', STR_PAD_LEFT);
        $noBusinessDate = ! $today && $this->chance(4);
        $this->add('kitchen_bill_snapshots', ['quinos_sales_id' => $bill, 'table_name' => $table, 'source_opened_at' => self::at($open), 'void_check' => false,
            'closed' => ! $today, 'first_seen_at' => self::at($open + 5), 'last_seen_at' => self::at($open + 5), 'source_business_date' => $noBusinessDate ? null : $date,
            'business_date_seen_at' => $noBusinessDate ? null : self::at($open + 5), 'row_hash' => sha1('ana-b' . $bill), 'created_at' => self::at($open), 'updated_at' => self::at($open)]);
        $terminal = $this->chance(800) ? 'POS1' : 'POS2';
        $sends = [[$open + $this->int(30, 240), 'first']];
        if ($secondAt !== null) {
            $sends[] = [$secondAt, 'second'];
        } elseif (! $takeaway && $this->chance(300)) {
            $sends[] = [$sends[0][0] + $this->int(15, 45) * 60, 'second'];
        }
        foreach ($sends as [$at, $kind]) {
            if ($at > $this->cutoff - 30) {
                continue;
            }
            $this->send($bill, $table, $takeaway ? 'Take Away' : 'Dine In', $at, $kind, $terminal, $routing);
        }
    }

    /** @param array<string, int> $routing */
    private function send(int $bill, string $table, string $type, int $at, string $kind, string $terminal, array $routing): void
    {
        [$seen, $late] = $this->observed($at);
        $date = date('Y-m-d', $at);
        $noSendTime = $this->chance(4);
        $order = $this->add('kitchen_source_orders', ['quinos_kitchen_order_id' => $this->id('korder'), 'quinos_sales_id_at_send' => $bill, 'table_name_at_send' => $table,
            'type' => $type, 'source_created_at' => $noSendTime ? null : self::at($at), 'observed_late' => $late, 'first_seen_at' => self::at($seen),
            'last_seen_at' => self::at($seen), 'row_hash' => sha1('ana-o' . $bill . $at), 'created_at' => self::at($seen), 'updated_at' => self::at($seen)]);
        $planned = ! $noSendTime && date('Y-m-d', $at) < $this->anchor;   // the plan covers complete days with a send time
        if ($planned) {
            $this->count($date, 'sends');
        } elseif ($noSendTime) {
            $this->count(date('Y-m-d', $seen), 'sends_without_send_time');
        }
        $weights = [];
        foreach (self::MENU as $name => $m) {
            $dessertOrDrink = in_array($m[2], ['DESSERT', 'BEVERAGE'], true);
            $weights[$name] = $kind === 'second' ? ($dessertOrDrink ? $m[3] : 0) : ($m[2] === 'DESSERT' ? 1 : $m[3]);
        }
        $lines = $this->int(1, $kind === 'second' ? 2 : 4);
        for ($i = 0; $i < $lines; $i++) {
            $name = (string) $this->pick($weights);
            $this->line($order, $bill, $name, $routing[$name], $type, $at, $seen, $late, $terminal, $planned ? $date : null);
        }
        // Missing paper ticket: a recovery attempt at one station of the send (statuses as staff record them).
        if ($this->chance(22)) {
            $station = array_key_first(self::MENU[$name][4]);
            $this->recovery($order, $bill, $station, $seen + $this->int(240, 900), $planned ? $date : null);
        }
    }

    private function line(int $order, int $bill, string $name, int $routing, string $type, int $sendAt, int $seen, bool $late, string $terminal, ?string $planDate): void
    {
        [$item, , $dept, , $stations, $service] = self::MENU[$name];
        $qty = $this->chance(160) ? 2 : 1;
        $cancel = $this->chance(30);                       // fully cancelled after sending
        $partly = ! $cancel && $qty === 2 && $this->chance(60);   // one of two cancelled
        $void = $cancel ? $qty : ($partly ? 1 : 0);
        $active = $qty - $void;
        $kline = $this->id('kline');
        $line = $this->add('kitchen_source_lines', ['quinos_kitchen_order_line_id' => $kline, 'quinos_kitchen_order_id' => $this->seq['korder'], 'source_order_id' => $order,
            'quinos_parent_line_id' => null, 'description' => $name, 'quantity_sent' => $qty, 'source_created_at' => self::at($sendAt), 'observed_late' => $late,
            'first_seen_at' => self::at($seen), 'last_seen_at' => self::at($seen), 'row_hash' => sha1('ana-l' . $kline), 'created_at' => self::at($seen), 'updated_at' => self::at($seen)]);
        $sales = $this->add('kitchen_sales_line_snapshots', ['quinos_sales_line_id' => $this->id('sline'), 'quinos_sales_id' => $bill,
            'quinos_sales_id_first_seen' => $bill, 'quinos_item_id' => $item, 'type' => 0, 'description' => $name, 'quantity' => $qty,
            'void_quantity' => $void, 'terminal' => $terminal, 'source_created_at' => self::at($sendAt), 'presence' => 'present', 'department' => $dept,
            'routing_snapshot_id' => $routing, 'first_seen_at' => self::at($seen), 'last_seen_at' => self::at($seen), 'row_hash' => sha1('ana-s' . $kline),
            'created_at' => self::at($seen), 'updated_at' => self::at($seen)]);
        $this->add('kitchen_line_links', ['source_line_id' => $line, 'sales_line_snapshot_id' => $sales, 'link_kind' => 'item', 'pass' => 1,
            'confidence' => $this->chance(25) ? 'medium' : 'high', 'rule_version' => 1, 'state' => 'auto', 'created_at' => self::at($seen), 'updated_at' => self::at($seen)]);
        if ($planDate !== null) {
            $this->count($planDate, 'items');
            $this->count($planDate, $active === 0 ? 'cancelled_items' : 'live_items');
        }

        $mode = $type === 'Take Away' && $service === 'full' ? 'takeaway' : $service;
        $outsideCoverage = $late;
        $readyAll = null;
        $allTracked = true;
        $req = [];
        foreach ($stations as $code => $workflow) {
            $r = $this->requirement($line, $order, $code, $workflow, $mode, $seen, $outsideCoverage, $active, $qty, $planDate);
            $req[] = $r;
            $allTracked = $allTracked && $workflow === 'preparation';
            $readyAll = $r['ready'] === null || ($readyAll === false) ? false : max($readyAll ?? 0, $r['ready']);
        }
        if ($active === 0) {
            return;   // cancelled: no service record
        }
        $this->service($line, $order, $mode, $active, $req, $allTracked && $readyAll !== false ? $readyAll : null, $seen, $late, $planDate);
    }

    /** One station requirement; times cut at the build time. @return array{ack: ?int, ready: ?int, first: ?int} */
    private function requirement(int $line, int $order, string $code, string $workflow, string $mode, int $eligible, bool $outside, int $active, int $qty, ?string $planDate): array
    {
        [$aMin, $aMax, $dMin, $dMax, $dPm] = self::ACK[$code];
        $ack = $eligible + ($this->chance($dPm) ? $this->int($dMin, $dMax) : $this->int($aMin, $aMax));
        $prep = $ready = $first = null;
        $skippedStart = false;
        if ($workflow === 'preparation') {
            [$pMin, $pMax, $slowPm, $slowMax] = self::PREP[$code];
            $prep = $ack + $this->int(5, 50);
            $ready = $prep + $this->int($pMin, $pMax) + ($this->chance($slowPm) ? $this->int(120, $slowMax) : 0);
            // Partial preparation: a two-portion line has its first portion ready earlier.
            $first = $qty === 2 ? $prep + intdiv(($ready - $prep) * 3, 5) : $ready;
            $skippedStart = $this->chance(8);   // a cook marked ready without starting: no preparation start recorded
        }
        if ($active === 0) {
            // Cancelled: most before anyone started, some after acknowledgement.
            $ack = $this->chance(300) ? $ack : null;
            $prep = $ready = $first = null;
        }
        // Nothing after the build time.
        $cut = fn (?int $t) => $t !== null && $t <= $this->cutoff ? $t : null;
        $ack = $cut($ack);
        $prep = $ack === null ? null : $cut($prep);
        $first = $prep === null ? null : $cut($first);
        $ready = $first === null ? null : $cut($ready);
        $storedPrep = $skippedStart ? null : $prep;
        $status = match (true) {
            $ready !== null => 'ready',
            $prep !== null => 'preparing',
            $ack !== null => 'acknowledged',
            default => 'pending',
        };
        $sk = $this->station[$code];
        $this->add('kitchen_work_items', ['source_line_id' => $line, 'source_order_id' => $order, 'station_key' => $sk, 'station_id' => $sk, 'assignment' => 'mapped',
            'eligible_at' => self::at($eligible), 'timing_basis' => $outside ? 'outside_coverage' : 'observed', 'status' => $status, 'workflow_mode' => $workflow,
            'workflow_mode_basis' => 'configured_at_creation', 'coord_role' => 'requirement', 'release_mode' => 'together', 'coordination_basis' => 'configured_at_creation',
            'service_mode' => $mode, 'service_basis' => 'configured_at_creation', 'acknowledged_at' => self::at($ack), 'prep_started_at' => self::at($storedPrep),
            'first_ready_at' => self::at($first), 'ready_at' => self::at($ready), 'qty_started' => $prep !== null ? $qty : 0,
            'qty_ready' => $ready !== null ? $qty : ($first !== null ? 1 : 0),
            // The reconciler's baseline (WorkItemReconciler): a voided line has nothing active left at the station.
            'qty_active_seen' => $active, 'src_quantity_seen' => $qty, 'src_void_seen' => $qty - $active,
            'created_at' => self::at($eligible), 'updated_at' => self::at($eligible)]);

        // Plan (live requirements of complete days): T2 eligibility -> acknowledgement when observed; T5 start -> ready.
        if ($planDate !== null && $active > 0) {
            if ($ack !== null && ! $outside) {
                $this->plan[] = ['T2', $code, $planDate, $ack - $eligible];
                $t = $this->thresholdAt($code, $eligible);
                $this->count($planDate, "q1_all:$code");
                $this->count($planDate, ($ack - $eligible <= $t ? 'q1_ok:' : 'q1_late:') . $code);
            }
            if ($storedPrep !== null && $ready !== null) {
                $this->plan[] = ['T5', $code, $planDate, $ready - $storedPrep];
            }
        }

        return ['ack' => $ack, 'ready' => $workflow === 'preparation' ? $ready : null, 'first' => $first];
    }

    /** The overdue threshold in force at a station at a moment (the scenario's own record of its setting change). */
    private function thresholdAt(string $code, int $t): int
    {
        return $code === 'BAR' && $t >= $this->barChange ? (int) self::BAR_THRESHOLDS['monitor.ack_overdue_seconds'] : 300;
    }

    /** The service record of a live line, with its events; times cut at the build time. */
    private function service(int $line, int $order, string $mode, int $active, array $req, ?int $readyAt, int $seen, bool $late, ?string $planDate): void
    {
        $events = [];
        if ($mode === 'direct') {
            $ack = $req[0]['ack'];
            if ($ack !== null) {
                $events[] = ['served_direct', $active, $ack + $this->int(20, 95)];
            }
        } elseif ($readyAt !== null) {
            if ($mode === 'takeaway') {
                $events[] = ['handed_over', $active, $readyAt + $this->int(45, 420) + ($this->chance(80) ? $this->int(300, 900) : 0)];
            } else {
                $wait = fn () => $this->int(25, 210) + ($this->chance(100) ? $this->int(240, 840) : 0);         // collection waiting, some delayed
                $walk = fn () => $this->int(15, 110) + ($this->chance(50) ? $this->int(150, 420) : 0);          // delivery, some delayed
                if ($active === 2 && $this->chance(400)) {
                    // Two portions taken separately.
                    $c1 = $readyAt + $wait();
                    $s1 = $c1 + $walk();
                    $c2 = $c1 + $this->int(40, 220);
                    $s2 = max($s1, $c2) + $walk();
                    array_push($events, ['collected', 1, $c1], ['served', 1, $s1], ['collected', 1, $c2], ['served', 1, $s2]);
                } else {
                    $c = $readyAt + $wait();
                    array_push($events, ['collected', $active, $c], ['served', $active, $c + $walk()]);
                }
                // Left at the pass or in hand (rare, recent days): the last event never happened.
                if ($planDate !== null && $planDate >= $this->day(-2) && $this->chance(6)) {
                    array_pop($events);
                }
            }
        }
        $events = array_values(array_filter($events, fn ($e) => $e[2] <= $this->cutoff));
        usort($events, static fn ($a, $b) => $a[2] <=> $b[2]);
        $id = $this->add('kitchen_service_lines', ['source_line_id' => $line, 'source_order_id' => $order, 'service_mode' => $mode, 'service_basis' => 'configured_at_creation',
            'qty_collected' => 0, 'qty_served' => 0, 'qty_direct' => 0, 'qty_returned' => 0, 'qty_released' => 0, 'qty_withdrawn' => 0, 'qty_settled_excess' => 0,
            'created_at' => self::at($events[0][2] ?? $seen), 'updated_at' => self::at($events[0][2] ?? $seen)]);
        $c = ['collected' => 0, 'served' => 0, 'direct' => 0];
        $firstCollected = $fullCollected = $fullServed = null;
        $left = $served = 0;
        foreach ($events as $i => [$event, $q, $at]) {
            $field = ['collected' => 'collected', 'served' => 'served', 'handed_over' => 'served', 'served_direct' => 'direct'][$event];
            $c[$field] += $q;
            if ($event === 'collected' || $event === 'served_direct') {
                $left += $q;
                $firstCollected = $event === 'collected' ? ($firstCollected ?? $at) : $firstCollected;
            }
            if ($event !== 'collected') {
                $served += $q;
            }
            if ($fullCollected === null && $left >= $active) {
                $fullCollected = $at;
            }
            if ($fullServed === null && $served >= $active) {
                $fullServed = $at;
            }
            $this->add('kitchen_service_events', ['service_line_id' => $id, 'event' => $event, 'quantity' => $q, 'actor_staff_id' => 1, 'handler_staff_id' => 1,
                'handler_basis' => 'self_reported', 'source_order_id' => $order, 'service_mode' => $mode, 'workflow_version' => 1, 'request_id' => "ana-$id-$i",
                'details' => null, 'created_at' => self::at($at)]);
        }
        $last = array_key_last($this->rows['kitchen_service_lines']);
        $this->rows['kitchen_service_lines'][$last] = array_merge($this->rows['kitchen_service_lines'][$last], ['qty_collected' => $c['collected'],
            'qty_served' => $c['served'], 'qty_direct' => $c['direct']]);

        // Plan: T7 fully ready (every station tracked and ready) -> fully collected; T9 first collected -> fully served.
        if ($planDate !== null) {
            // (Takeaway is handed over, never collected: its T7 stays outstanding, as in the metric dictionary.)
            if ($mode === 'full' && $readyAt !== null && $fullCollected !== null) {
                $this->plan[] = ['T7', null, $planDate, $fullCollected - $readyAt];
            }
            if ($mode === 'full' && $firstCollected !== null && $fullServed !== null) {
                $this->plan[] = ['T9', null, $planDate, $fullServed - $firstCollected];
            }
            if (! $late && $fullServed !== null) {   // T12 for every service mode, direct included
                $this->plan[] = ['T12', null, $planDate, $fullServed - $seen];
            }
        }
    }

    private function recovery(int $order, int $bill, string $station, int $at, ?string $planDate): void
    {
        if ($at > $this->cutoff) {
            return;
        }
        $case = $this->add('kitchen_recovery_cases', ['reference' => 'RCV-A' . $order, 'source_order_id' => $order, 'station_key' => $this->station[$station],
            'quinos_kitchen_order_id' => $this->seq['korder'], 'quinos_sales_id_at_send' => $bill, 'created_by' => 1, 'created_at' => self::at($at), 'updated_at' => self::at($at)]);
        $status = (string) $this->pick(['requested' => 2, 'handed_off' => 3, 'receipt_reported' => 4, 'outcome_unknown' => 1]);
        $handed = $status === 'requested' ? null : $at + $this->int(30, 120);
        $this->add('kitchen_recovery_attempts', ['case_id' => $case, 'reference' => 'RCV-A' . $order . '-1', 'sequence' => 1, 'request_id' => 'ana-rq-' . $order,
            'method' => 'portal_ticket', 'status' => $status, 'reason_code' => 'missing_ticket', 'reason_text' => 'Paper ticket not received at the station',
            'evidence_hash' => sha1('ana-ev' . $order), 'requested_by' => 1, 'requested_at' => self::at($at), 'handed_off_at' => self::at($handed),
            'receipt_reported_at' => $status === 'receipt_reported' ? self::at($handed + $this->int(60, 300)) : null,
            'outcome_unknown_at' => $status === 'outcome_unknown' ? self::at($handed + 1800) : null, 'created_at' => self::at($at), 'updated_at' => self::at($at)]);
        if ($planDate !== null) {
            $this->count($planDate, 'recovery');
        }
        // Every third missing ticket also raised an exception, with its full status history.
        if ($this->chance(330)) {
            $this->exceptionCase('TXN_EXPECTED_NOT_OBSERVED', $bill, $at - $this->int(60, 200));
        }
    }

    /** An exception with every status event, as ExceptionRecorder / ExceptionWorkflow write them (some reopened, some rejected). */
    private function exceptionCase(string $code, ?int $bill, int $at, array $o = []): void
    {
        $path = $o['path'] ?? (string) $this->pick(['resolved' => 5, 'auto_cleared' => 3, 'reopened' => 1, 'rejected' => 1, 'open' => 1]);
        $events = [['created', null, 'open', $at]];
        $t = $at;
        $step = function (int $a, int $b) use (&$t): int {
            return $t = min($this->cutoff, $t + $this->int($a, $b));
        };
        match ($path) {
            'resolved' => array_push($events, ['status_changed', 'open', 'investigating', $step(300, 1800)], ['status_changed', 'investigating', 'resolved', $step(600, 7200)]),
            'auto_cleared' => array_push($events, ['auto_cleared', 'open', 'auto_cleared', $step(120, 900)]),
            'reopened' => array_push($events, ['auto_cleared', 'open', 'auto_cleared', $step(120, 900)], ['reopened', 'auto_cleared', 'open', $step(3600, 20000)],
                ['status_changed', 'open', 'resolved', $step(600, 3600)]),
            'rejected' => array_push($events, ['status_changed', 'open', 'rejected', $step(600, 3600)]),
            default => null,
        };
        if ($path === 'open' && $this->chance(500)) {
            $events[] = ['recurred', 'open', null, $step(600, 3600)];
        }
        $status = 'open';
        foreach ($events as [$e, , $to]) {
            $status = $to ?? $status;
        }
        $ref = 'KEX-A' . $this->id('exception');
        $id = $this->add('kitchen_exceptions', ['reference' => $ref, 'origin' => $o['origin'] ?? 'integrity_check', 'check_type' => $o['check'] ?? 'transaction',
            'code' => $code, 'severity' => 'warning', 'fingerprint' => 'ana-' . $ref, 'title' => $code, 'status' => $status, 'first_observed_at' => self::at($at),
            'last_observed_at' => self::at($t), 'recurrence_count' => 0, 'quinos_sales_id' => $bill, 'subject_at' => self::at($at),
            'incident_category' => $o['category'] ?? null, 'reported_at' => isset($o['category']) ? self::at($at) : null, 'created_at' => self::at($at), 'updated_at' => self::at($t)]);
        foreach ($events as [$e, $from, $to, $when]) {
            $this->add('kitchen_exception_events', ['exception_id' => $id, 'event' => $e, 'from_value' => $from, 'to_value' => $to, 'actor_type' => $e === 'auto_cleared' || $e === 'created' ? 'system' : 'staff',
                'actor_id' => $e === 'auto_cleared' || $e === 'created' ? null : 1, 'created_at' => self::at($when)]);
        }
    }

    /** Older unresolved work (before yesterday, never acknowledged): stays discoverable (L8, earlier-work view). */
    private function earlierUnresolved(array $routing): void
    {
        foreach ([[-3, '20:12:00', 'Sate Ayam Madura'], [-5, '13:47:00', 'Klepon Cake']] as [$k, $time, $name]) {
            $at = strtotime($this->day($k) . " $time");
            $bill = $this->id('bill');
            $this->add('kitchen_bill_snapshots', ['quinos_sales_id' => $bill, 'table_name' => 'T40', 'source_opened_at' => self::at($at - 300), 'void_check' => false,
                'closed' => false, 'first_seen_at' => self::at($at - 295), 'last_seen_at' => self::at($at - 295), 'source_business_date' => $this->day($k),
                'business_date_seen_at' => self::at($at - 295), 'row_hash' => sha1('ana-b' . $bill), 'created_at' => self::at($at), 'updated_at' => self::at($at)]);
            $order = $this->add('kitchen_source_orders', ['quinos_kitchen_order_id' => $this->id('korder'), 'quinos_sales_id_at_send' => $bill, 'table_name_at_send' => 'T40',
                'type' => 'Dine In', 'source_created_at' => self::at($at), 'observed_late' => false, 'first_seen_at' => self::at($at + 6), 'last_seen_at' => self::at($at + 6),
                'row_hash' => sha1('ana-o' . $bill), 'created_at' => self::at($at + 6), 'updated_at' => self::at($at + 6)]);
            $kline = $this->id('kline');
            $line = $this->add('kitchen_source_lines', ['quinos_kitchen_order_line_id' => $kline, 'quinos_kitchen_order_id' => $this->seq['korder'], 'source_order_id' => $order,
                'quinos_parent_line_id' => null, 'description' => $name, 'quantity_sent' => 1, 'source_created_at' => self::at($at), 'observed_late' => false,
                'first_seen_at' => self::at($at + 6), 'last_seen_at' => self::at($at + 6), 'row_hash' => sha1('ana-l' . $kline), 'created_at' => self::at($at + 6), 'updated_at' => self::at($at + 6)]);
            $code = array_key_first(self::MENU[$name][4]);
            $this->add('kitchen_work_items', ['source_line_id' => $line, 'source_order_id' => $order, 'station_key' => $this->station[$code], 'station_id' => $this->station[$code],
                'assignment' => 'mapped', 'eligible_at' => self::at($at + 6), 'timing_basis' => 'observed', 'status' => 'pending', 'workflow_mode' => 'preparation',
                'workflow_mode_basis' => 'configured_at_creation', 'coord_role' => 'requirement', 'release_mode' => 'together', 'coordination_basis' => 'configured_at_creation',
                'service_mode' => 'full', 'service_basis' => 'configured_at_creation', 'qty_started' => 0, 'qty_ready' => 0, 'qty_active_seen' => 1,
                'src_quantity_seen' => 1, 'src_void_seen' => 0, 'created_at' => self::at($at + 6), 'updated_at' => self::at($at + 6)]);
            $this->count($this->day($k), 'sends');
            $this->count($this->day($k), 'items');
            $this->count($this->day($k), 'live_items');
            $this->count($this->day($k), 'earlier_pending');
        }
    }

    /** Coverage of every collector stream with its interruptions, staff incidents, the collector state. */
    private function monitoring(): void
    {
        $start = strtotime($this->day(-self::DAYS - 1) . ' 06:00:00');
        foreach (KitchenCollector::COVERAGE_STREAMS as $stream) {
            $gaps = $stream === KitchenSync::ORDERS ? [...$this->gaps, ...$this->orderGaps] : $this->gaps;
            usort($gaps, static fn ($a, $b) => $a[0] <=> $b[0]);
            $from = $start;
            foreach ($gaps as [$a, $b]) {
                $this->add('kitchen_coverage_periods', ['stream' => $stream, 'covered_from' => self::at($from), 'covered_to' => self::at($a), 'ended_reason' => 'failure',
                    'created_at' => self::at($from), 'updated_at' => self::at($a)]);
                $from = $b;
            }
            $this->add('kitchen_coverage_periods', ['stream' => $stream, 'covered_from' => self::at($from), 'covered_to' => null, 'ended_reason' => null,
                'created_at' => self::at($from), 'updated_at' => self::at($from)]);
        }
        foreach ([-8, -4, -1] as $k) {
            $this->exceptionCase('INCIDENT_REPORT', null, strtotime($this->day($k) . ' 19:20:00'), ['origin' => 'manual', 'check' => 'incident', 'category' => 'missing_ticket',
                'path' => $k === -1 ? 'open' : 'resolved']);
        }
        $this->exceptionCase('TXN_EXPECTED_NOT_OBSERVED', null, strtotime($this->day(-1) . ' 12:40:00'), ['path' => 'open']);
        self::heartbeat($this->cutoff);
    }

    /** The collector's state: every stream current at $at (kitchen:simulate analytics-heartbeat keeps the evidence current for screenshots). */
    public static function heartbeat(?int $at = null): void
    {
        self::assertProfile();
        $t = self::at($at ?? time());
        foreach (['collector', ...KitchenCollector::COVERAGE_STREAMS] as $stream) {
            DB::table('kitchen_collector_state')->updateOrInsert(['stream' => $stream], ['initialised_at' => $t, 'last_success_at' => $t, 'last_attempt_at' => $t,
                'last_activity_at' => $t, 'consecutive_failures' => 0, 'circuit_open_since' => null, 'created_at' => $t, 'updated_at' => $t]);
        }
    }

    // ── Verification ─────────────────────────────────────────────────────────────────────────

    /** Nearest rank, as the metric dictionary defines it: the sample at rank ceil(p * n / 100). Written here again on purpose. */
    private static function expected(array $samples): array
    {
        $n = count($samples);
        if ($n === 0) {
            return ['n' => 0, 'avg' => null, 'median' => null, 'p90' => null, 'p95' => null];
        }
        sort($samples);
        $rank = static fn (int $p) => $samples[max(1, (int) ceil($p * $n / 100)) - 1];

        return ['n' => $n, 'avg' => round(array_sum($samples) / $n, 1), 'median' => $rank(50), 'p90' => $rank(90), 'p95' => $rank(95)];
    }

    private function samples(string $metric, ?string $station, string $first, string $last): array
    {
        $out = [];
        foreach ($this->plan as [$m, $s, $d, $sec]) {
            if ($m === $metric && $d >= $first && $d <= $last && ($station === null || $s === $station)) {
                $out[] = $sec;
            }
        }

        return $out;
    }

    private function counted(string $key, string $first, string $last): int
    {
        $n = 0;
        foreach ($this->counts as $d => $c) {
            $n += $d >= $first && $d <= $last ? ($c[$key] ?? 0) : 0;
        }

        return $n;
    }

    /** Expected figures, kept with the profile's files for the evidence. */
    private function writeExpectations(): void
    {
        if (! SimulationMode::analytics()) {
            return;
        }
        file_put_contents(SimulationMode::directory() . '/scenario-plan.json', json_encode(['seed' => self::SEED, 'anchor' => $this->anchor,
            'built_at' => self::at($this->cutoff), 'plan_samples' => count($this->plan), 'counts' => $this->counts], JSON_PRETTY_PRINT));
    }

    /**
     * The plan against KitchenMetrics: for each window, each duration's count, average, median, P90 and P95 (whole kitchen
     * and per station for T2 and T5), sends, items, cancellations and recovery requests, and Q1 at the BAR against the
     * thresholds in force when the work became eligible.
     *
     * @return list<array{scenario: string, check: string, pass: bool, detail: string}>
     */
    public function verify(): array
    {
        self::assertProfile();
        $m = new KitchenMetrics(new AnalyticsDataset());
        $asOf = self::at($this->cutoff);
        $checks = [];
        $windows = [
            'yesterday' => [$this->day(-1), $this->day(-1)],
            'last 7 days' => [$this->day(-7), $this->day(-1)],
            'last 14 days' => [$this->day(-14), $this->day(-1)],
        ];
        foreach ($windows as $label => [$first, $last]) {
            $w = AnalyticsWindow::days($first, $last, AnalyticsWindow::COHORT, $asOf);
            $fig = $m->cohort($w, ['ack_thresholds' => new AckThresholds()]);
            foreach (['T2', 'T5', 'T7', 'T9', 'T12'] as $t) {
                $exp = self::expected($this->samples($t, null, $first, $last));
                $got = array_intersect_key($fig['time'][$t], $exp);
                $checks[] = ['scenario' => "A1 $label", 'check' => "$t whole kitchen n/avg/median/p90/p95", 'pass' => $got == $exp && $exp['n'] > 0,
                    'detail' => json_encode($got) . ($got == $exp ? '' : ' expected ' . json_encode($exp))];
            }
            foreach (['T2', 'T5'] as $t) {
                foreach (self::STATIONS as $code => $_) {
                    if ($t === 'T5' && $code === 'BAR' && $this->samples($t, $code, $first, $last) === []) {
                        continue;
                    }
                    $exp = self::expected($this->samples($t, $code, $first, $last));
                    $got = array_intersect_key($fig['time'][$t]['by_station'][$this->station[$code]] ?? ['n' => 0], $exp + ['n' => 0]);
                    $got += array_fill_keys(array_keys($exp), null);
                    $checks[] = ['scenario' => "A2 $label", 'check' => "$t $code n/avg/median/p90/p95", 'pass' => $got == $exp,
                        'detail' => json_encode($got) . ($got == $exp ? '' : ' expected ' . json_encode($exp))];
                }
            }
            $v = $fig['volume'];
            $q = $fig['quality'];
            foreach ([['V2 sends', $v['V2_sends'], $this->counted('sends', $first, $last)], ['V3 customer items', $v['V3_order_lines'], $this->counted('items', $first, $last)],
                ['Q5 cancelled items', $q['Q5_cancellation']['numerator'], $this->counted('cancelled_items', $first, $last)],
                ['Q7 recovery requests', $q['Q7_recovery_requests']['numerator'], $this->counted('recovery', $first, $last)]] as [$name, $got, $exp]) {
                $checks[] = ['scenario' => "A3 $label", 'check' => $name, 'pass' => $got === $exp, 'detail' => "$got (expected $exp)"];
            }
            // Q1 at the BAR: the threshold in force when the work became eligible (180 s after the change, 300 s before).
            $bar = $m->cohort($w, ['scope' => [$this->station['BAR']], 'ack_thresholds' => new AckThresholds()])['quality']['Q1_ack_compliance'];
            $ok = $this->counted('q1_ok:BAR', $first, $last);
            $acknowledged = $this->counted('q1_all:BAR', $first, $last);
            $checks[] = ['scenario' => "A4 $label", 'check' => 'Q1 BAR on time / acknowledged (recorded thresholds)', 'pass' => $bar['numerator'] === $ok && $bar['acknowledged'] === $acknowledged,
                'detail' => "{$bar['numerator']} / {$bar['acknowledged']} (expected $ok / $acknowledged; late {$bar['late']})"];
        }
        // Durations are realistic: none zero, station preparation medians ordered as configured (HOT slowest, BAR fastest).
        $all = array_column($this->plan, 3);
        $checks[] = ['scenario' => 'A5', 'check' => 'no zero or negative planned durations', 'pass' => $all !== [] && min($all) > 0, 'detail' => count($all) . ' samples, min ' . min($all) . ' s'];
        $med = fn (string $code) => self::expected($this->samples('T5', $code, $this->day(-14), $this->day(-1)))['median'];
        $checks[] = ['scenario' => 'A5', 'check' => 'preparation differs by station', 'pass' => $med('HOT') > $med('PASTRY') && $med('PASTRY') > $med('COLD') && $med('COLD') > $med('BAR'),
            'detail' => sprintf('median T5: HOT %d s, PASTRY %d s, COLD %d s, BAR %d s', $med('HOT'), $med('PASTRY'), $med('COLD'), $med('BAR'))];
        // Earlier unresolved work stays visible.
        $earlier = $m->earlierUnacknowledged($this->day(-1) . ' 00:00:00', null);
        $checks[] = ['scenario' => 'A6', 'check' => 'earlier unresolved requirements (L8)', 'pass' => $earlier['requirements'] === 2, 'detail' => json_encode($earlier)];

        return $checks;
    }
}
