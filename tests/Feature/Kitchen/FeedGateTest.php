<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Support\FeedChanges;
use App\Services\Kitchen\Support\FeedGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6D: the version check before a kitchen screen's board is rebuilt (FeedGate, FeedChanges) and pagination instead
 * of a silent display limit. An unchanged poll is answered without building; any committed kitchen write, a time
 * moment (warning, overdue, visibility), a change of the collection health, the reuse limit, or another viewer, scope
 * or page always rebuilds.
 */
class FeedGateTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private Station $bar;

    private StaffUser $cook;

    private StaffUser $cook2;

    private StaffUser $admin;

    private StaffUser $runner;

    private StaffUser $expo;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete', 'kitchen.monitor.cancel_ack'];

    private const RUNNER = ['kitchen.service.view', 'kitchen.service.collect', 'kitchen.service.serve', 'kitchen.service.handover', 'kitchen.service.return'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        $this->admin = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.configure', 'kitchen.monitor.correct'], 'Admin');
        $this->cook = $this->staffAt([$this->hot], self::COOK, 'Budi');
        $this->cook2 = $this->staffAt([$this->hot], self::COOK, 'Joko');
        $this->runner = $this->staffAt([$this->hot, $this->bar], self::RUNNER, 'Rina Runner');
        $this->expo = $this->kitchenStaff(['kitchen.expo.supervise'], 'Expo Sari');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function station(string $code, int $printer): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);

        return $s;
    }

    /** @param list<Station> $stations */
    private function staffAt(array $stations, array $permissions, string $name): StaffUser
    {
        $u = $this->kitchenStaff($permissions, $name);
        foreach ($stations as $s) {
            StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1]);
        }

        return $u;
    }

    private function single(int $bill, int $salesLine, int $order, int $line, float $qty = 1, string $name = 'Nasi Goreng', int $tick = 10): void
    {
        $this->bill($bill, 'T' . $bill);
        $this->salesLine($salesLine, $bill, 101, $name, $qty);
        $this->kitchenOrder($order, $bill, 'KITCHEN', ['tableName' => 'T' . $bill, 'orderNo' => $order]);
        $this->kitchenLine($line, $order, $name, $qty, 'KITCHEN');
        $this->collect($tick);
    }

    private function at(int $quinosLine): WorkItem
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id'))
            ->where('station_key', $this->hot->id)->firstOrFail();
    }

    /**
     * One request, with the number of board reads it made (0: the board was not built). A board read is a read of the
     * kitchen lines or bill snapshots, which every board loads and the version check never does (the Monitor's cheap
     * "lines not placed yet" check reads only the highest placed line id).
     */
    private function poll(StaffUser $u, string $route, array $params): array
    {
        $reads = 0;
        DB::listen(function ($q) use (&$reads) {
            $reads += preg_match('/^\s*select\b.*\bfrom\s+["`]?kitchen_(bill_snapshots|line_links)\b/is', $q->sql) ? 1 : 0;
        });
        $json = $this->actingAsStaff($u)->getJson(route($route, $params))->assertOk()->json();

        return [$json, $reads];
    }

    private function monitor(StaffUser $u, array $extra = []): array
    {
        return $this->poll($u, 'kitchen.monitor.feed', ['station' => (string) $this->hot->id, 'screen' => 1] + $extra);
    }

    private function advance(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    private function states(array $feed): array
    {
        $out = [];
        foreach ($feed['cards'] as $c) {
            foreach ($c['items'] as $i) {
                $out[$i['description']] = $i['state'];
            }
        }

        return $out;
    }

    // ── The gate ─────────────────────────────────────────────────────────────────────

    public function test_an_unchanged_poll_is_answered_without_building_the_board(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$first, $reads] = $this->monitor($this->cook);
        $this->assertGreaterThan(0, $reads);
        $this->assertCount(1, $first['cards']);
        $this->assertStringStartsWith('k6d.', $first['version']);

        [$again, $reads] = $this->monitor($this->cook, ['since' => $first['version']]);
        $this->assertTrue($again['unchanged']);
        $this->assertSame(0, $reads, 'no board was built');
        $this->assertSame($first['version'], $again['version']);
        $this->assertArrayNotHasKey('cards', $again);
        $this->assertArrayHasKey('health', $again, 'health is always computed fresh');
        $this->assertArrayHasKey((string) $this->hot->id, $again['screen_seen'], 'the screen-seen time still reaches the screen');
        $this->assertSame(0, \App\Models\UserPageLog::query()->where('route_name', 'kitchen.monitor.feed')->count(), 'polls are not page-logged');
    }

    public function test_any_staff_action_new_order_or_void_rebuilds_at_once(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$first] = $this->monitor($this->cook);

        // A staff action (another screen acknowledges): the next poll rebuilds and shows it.
        $this->actingAsStaff($this->cook2)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$this->at(401)->id], 'via' => 'item', 'request_id' => 'gate-ack-1'])->assertOk();
        [$after, $reads] = $this->monitor($this->cook, ['since' => $first['version']]);
        $this->assertGreaterThan(0, $reads);
        $this->assertArrayNotHasKey('unchanged', $after);
        $this->assertSame('acknowledged', $this->states($after)['Nasi Goreng']);

        // A new order from the collector.
        $this->single(5002, 9002, 302, 402, 1, 'Mie Goreng', 1);
        [$more, $reads] = $this->monitor($this->cook, ['since' => $after['version']]);
        $this->assertGreaterThan(0, $reads);
        $this->assertArrayHasKey('Mie Goreng', $this->states($more));

        // A cancellation in Quinos, observed by the collector.
        $this->quinos()->table('tbl_sales_lines')->where('id', 9002)->update(['voidQuantity' => 1, 'voidReason' => 'Guest left', 'voidTime' => $this->now()]);
        $this->updateBill(5002, []);
        $this->collect(1);
        [$void, $reads] = $this->monitor($this->cook, ['since' => $more['version']]);
        $this->assertGreaterThan(0, $reads, 'a cancellation is never hidden behind an unchanged reply');
        $this->assertArrayNotHasKey('unchanged', $void);
        $this->assertSame('cancelled', $this->states($void)['Mie Goreng']);
    }

    public function test_a_settings_change_rebuilds(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$first] = $this->monitor($this->cook);
        app(KitchenSettings::class)->set($this->admin, 'monitor.ack_warning_seconds', 45, $this->hot->id, 'Phase 6D gate test', null);
        [$after, $reads] = $this->monitor($this->cook, ['since' => $first['version']]);
        $this->assertGreaterThan(0, $reads);
        $this->assertSame(45, $after['stations'][0]['thresholds']['warning']);
    }

    public function test_a_collector_cycle_that_finds_nothing_new_does_not_rebuild(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$first] = $this->monitor($this->cook);
        $changes = app(FeedChanges::class);
        $before = $changes->renewals;
        $this->collect(1);   // unchanged records: only seen times and collector bookkeeping are written
        $this->assertSame($before, $changes->renewals, 'seen times and bookkeeping are not changes');
        [$again, $reads] = $this->monitor($this->cook, ['since' => $first['version']]);
        $this->assertTrue($again['unchanged']);
        $this->assertSame(0, $reads);
    }

    public function test_time_alone_moves_work_to_warning_and_overdue_exactly_on_time(): void
    {
        config(['kitchen.monitor.feed_reuse_seconds' => 3600]);   // only the deadline decides here
        $this->single(5001, 9001, 301, 401);
        $eligible = $this->at(401)->eligible_at->getTimestamp();
        [$first] = $this->monitor($this->cook);
        $this->assertSame('normal', $this->states($first)['Nasi Goreng']);

        Carbon::setTestNow(Carbon::createFromTimestamp($eligible + 119, config('app.timezone')));
        [$quiet, $reads] = $this->monitor($this->cook, ['since' => $first['version']]);
        $this->assertTrue($quiet['unchanged']);
        $this->assertSame(0, $reads, 'one second before the warning: nothing to rebuild');

        Carbon::setTestNow(Carbon::createFromTimestamp($eligible + 120, config('app.timezone')));
        [$warn, $reads] = $this->monitor($this->cook, ['since' => $quiet['version']]);
        $this->assertGreaterThan(0, $reads, 'no record changed, yet the warning moment rebuilds');
        $this->assertSame('warning', $this->states($warn)['Nasi Goreng']);
        $this->assertSame(1, $warn['stations'][0]['counts']['warning']);

        Carbon::setTestNow(Carbon::createFromTimestamp($eligible + 299, config('app.timezone')));
        [$quiet2, $reads] = $this->monitor($this->cook, ['since' => $warn['version']]);
        $this->assertTrue($quiet2['unchanged']);
        $this->assertSame(0, $reads);

        Carbon::setTestNow(Carbon::createFromTimestamp($eligible + 300, config('app.timezone')));
        [$late] = $this->monitor($this->cook, ['since' => $quiet2['version']]);
        $this->assertSame('overdue', $this->states($late)['Nasi Goreng']);
        $this->assertSame(1, $late['stations'][0]['counts']['overdue']);
    }

    public function test_acknowledged_work_leaves_the_board_when_its_visible_period_ends(): void
    {
        config(['kitchen.monitor.feed_reuse_seconds' => 3600]);
        app(KitchenSettings::class)->set($this->admin, 'monitor.operating_mode', 2, $this->hot->id, 'acknowledgement only', null);
        $this->single(5001, 9001, 301, 401);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$this->at(401)->id], 'via' => 'item', 'request_id' => 'gate-ack-2'])->assertOk();
        $acked = $this->at(401)->acknowledged_at->getTimestamp();
        $visible = 60 * (int) app(KitchenSettings::class)->get('monitor.acknowledged_visible_minutes');
        // A supervisor display (no screen-seen time of its own moves between these polls).
        $sup = $this->kitchenStaff(['kitchen.monitor.all'], 'Sari');
        $feed = fn (array $p = []) => $this->poll($sup, 'kitchen.monitor.feed', ['station' => (string) $this->hot->id] + $p);
        [$first] = $feed();
        $this->assertCount(1, $first['cards']);

        Carbon::setTestNow(Carbon::createFromTimestamp($acked + $visible, config('app.timezone')));
        [$still, $reads] = $feed(['since' => $first['version']]);
        $this->assertTrue($still['unchanged'] ?? false, 'still inside its visible period');
        $this->assertSame(0, $reads);

        Carbon::setTestNow(Carbon::createFromTimestamp($acked + $visible + 1, config('app.timezone')));
        [$gone, $reads] = $feed(['since' => $still['version']]);
        $this->assertGreaterThan(0, $reads);
        $this->assertCount(0, $gone['cards'], 'it leaves on time with no record changing');
    }

    public function test_the_reuse_limit_bounds_a_missed_signal(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$first] = $this->monitor($this->cook);
        $limit = (int) config('kitchen.monitor.feed_reuse_seconds');
        $this->advance($limit - 1);
        [$quiet, $reads] = $this->monitor($this->cook, ['since' => $first['version']]);
        $this->assertSame(0, $reads);
        // A change the generation cannot see (written past the application connection's listener) is shown within the limit.
        DB::connection((string) config('kitchen.app_connection'))->getPdo()->exec("UPDATE kitchen_source_lines SET description = 'Nasi Goreng Spesial' WHERE quinos_kitchen_order_line_id = 401");
        $this->advance(1);
        [$after, $reads] = $this->monitor($this->cook, ['since' => $quiet['version']]);
        $this->assertGreaterThan(0, $reads);
        $this->assertArrayHasKey('Nasi Goreng Spesial', $this->states($after));
    }

    public function test_a_token_never_crosses_viewers_scopes_or_pages_and_cannot_be_forged(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$mine] = $this->monitor($this->cook);

        // Another cook at the same station: the token is not theirs, so their board is built for them.
        [, $reads] = $this->monitor($this->cook2, ['since' => $mine['version']]);
        $this->assertGreaterThan(0, $reads);

        // The supervisor's all-stations token is not valid for one station, nor for another page.
        $sup = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.acknowledge'], 'Sari');
        [$all] = $this->poll($sup, 'kitchen.monitor.feed', ['station' => 'all']);
        [, $reads] = $this->poll($sup, 'kitchen.monitor.feed', ['station' => (string) $this->hot->id, 'since' => $all['version']]);
        $this->assertGreaterThan(0, $reads);
        [, $reads] = $this->poll($sup, 'kitchen.monitor.feed', ['station' => 'all', 'page' => 2, 'since' => $all['version']]);
        $this->assertGreaterThan(0, $reads);

        // A token with a changed generation, deadline or signature is not accepted.
        $p = explode('.', $mine['version']);
        foreach ([1 => 'ffffffffffffffff', 2 => (string) ((int) $p[2] + 3600), 5 => str_repeat('0', 32)] as $i => $v) {
            $forged = $p;
            $forged[$i] = $v;
            [, $reads] = $this->monitor($this->cook, ['since' => implode('.', $forged)]);
            $this->assertGreaterThan(0, $reads, "forged part {$i}");
        }

        // Permission removed: refused before any token is considered.
        DB::table('security_permissions')->where('staff_user_id', $this->cook->id)->where('route_name', 'kitchen.monitor.station')->delete();
        $this->actingAsStaff($this->cook->refresh())->getJson(route('kitchen.monitor.feed', ['station' => (string) $this->hot->id, 'since' => $mine['version']]))->assertForbidden();
    }

    public function test_the_acknowledgement_records_the_content_hash_of_the_board_shown(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$feed] = $this->monitor($this->cook);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$this->at(401)->id], 'via' => 'item', 'request_id' => 'gate-ack-3',
            'version' => $feed['version']])->assertOk();
        $details = WorkItemEvent::query()->where('event', 'acknowledged')->latest('id')->firstOrFail()->details;
        $this->assertSame(FeedGate::contentHash($feed['version']), $details['feed_version']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $details['feed_version']);
    }

    // ── Pagination ───────────────────────────────────────────────────────────────────

    public function test_every_card_is_reachable_page_by_page(): void
    {
        config(['kitchen.monitor.max_cards' => 2]);
        foreach ([1, 2, 3, 4, 5] as $n) {
            $this->single(5000 + $n, 9000 + $n, 300 + $n, 400 + $n, 1, 'Dish ' . $n, 1);
        }
        $seen = [];
        $pages = null;
        for ($page = 1; $page <= 3; $page++) {
            [$f] = $this->monitor($this->cook, ['page' => $page]);
            $this->assertSame($page, $f['page']);
            $this->assertSame(5, $f['card_total']);
            $pages = $f['pages'];
            foreach ($f['cards'] as $c) {
                $seen[] = $c['key'];
            }
        }
        $this->assertSame(3, $pages);
        $this->assertCount(5, array_unique($seen), 'every card once, none hidden');
        [$beyond] = $this->monitor($this->cook, ['page' => 9]);
        $this->assertSame(3, $beyond['page'], 'a page past the end shows the last page');
    }

    // ── Expo, collection and runner ──────────────────────────────────────────────────

    public function test_expo_and_service_screens_reuse_unchanged_boards_and_rebuild_on_change(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$expo] = $this->poll($this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor']);
        [$again, $reads] = $this->poll($this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor', 'since' => $expo['version']]);
        $this->assertTrue($again['unchanged']);
        $this->assertSame(0, $reads);
        [$col] = $this->poll($this->runner, 'kitchen.expo.collection.feed', []);
        [$colAgain, $reads] = $this->poll($this->runner, 'kitchen.expo.collection.feed', ['since' => $col['version']]);
        $this->assertTrue($colAgain['unchanged']);
        $this->assertSame(0, $reads);
        [$run] = $this->poll($this->runner, 'kitchen.service.feed', []);
        [$runAgain, $reads] = $this->poll($this->runner, 'kitchen.service.feed', ['since' => $run['version']]);
        $this->assertTrue($runAgain['unchanged']);
        $this->assertSame(0, $reads);

        // The item becomes ready at the station: every screen rebuilds on its next poll.
        $w = $this->at(401);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.progress'), ['action' => 'ack_start', 'via' => 'item', 'request_id' => 'gate-prep-1',
            'items' => [['id' => $w->id, 'version' => (int) $w->version]]])->assertOk();
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.progress'), ['action' => 'ready', 'via' => 'item', 'request_id' => 'gate-prep-2',
            'items' => [['id' => $w->id, 'version' => (int) $w->refresh()->version]]])->assertOk();
        foreach ([[$this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor', 'since' => $expo['version']]],
            [$this->runner, 'kitchen.expo.collection.feed', ['since' => $col['version']]],
            [$this->runner, 'kitchen.service.feed', ['since' => $run['version']]]] as [$u, $route, $params]) {
            [$f, $reads] = $this->poll($u, $route, $params);
            $this->assertGreaterThan(0, $reads, $route);
            $this->assertArrayNotHasKey('unchanged', $f, $route);
        }

        // The reuse limit of these boards (no computed deadline) is short.
        [$base] = $this->poll($this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor']);
        $this->advance((int) config('kitchen.expo.feed_reuse_seconds'));
        [, $reads] = $this->poll($this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor', 'since' => $base['version']]);
        $this->assertGreaterThan(0, $reads);
    }

    public function test_a_stopped_collector_makes_the_expo_provisional_at_once(): void
    {
        $this->single(5001, 9001, 301, 401);
        [$expo] = $this->poll($this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor']);
        $this->assertFalse($expo['provisional']);
        // No kitchen record changes when collection stops: only time passes (the health shows it as stale).
        $old = Carbon::now()->subSeconds(10 + (int) config('kitchen.collector.coverage_max_lag_seconds', 300))->format('Y-m-d H:i:s');
        DB::table('kitchen_collector_state')->update(['last_success_at' => $old]);
        [$stale, $reads] = $this->poll($this->expo, 'kitchen.expo.feed', ['mode' => 'supervisor', 'since' => $expo['version']]);
        $this->assertGreaterThan(0, $reads, 'the board is rebuilt as provisional');
        $this->assertTrue($stale['provisional']);
    }

    // ── What counts as a change ──────────────────────────────────────────────────────

    public function test_only_writes_to_shown_kitchen_data_are_changes(): void
    {
        $yes = [
            'insert into "kitchen_work_items" ("a") values (?)',
            'insert into `kitchen_sales_line_history` (`a`) values (?)',
            'update `kitchen_work_items` set `status` = ?, `version` = version + 1, `updated_at` = ? where `id` = ?',
            'update "kitchen_bill_snapshots" set "presence" = ?, "updated_at" = ? where "quinos_sales_id" = ?',
            'delete from `kitchen_station_staff` where `id` = ?',
            'insert or ignore into "kitchen_line_links" ("a") values (?)',
            'update `staff_users` set `name` = ? where `id` = ?',
            'UPDATE kitchen_source_lines SET description = ? WHERE id = 1',
        ];
        $no = [
            'select * from `kitchen_work_items`',
            'update `kitchen_sales_line_snapshots` set `last_seen_at` = ?, `updated_at` = ? where `id` in (?, ?)',
            'update "kitchen_source_lines" set "last_seen_at" = ?, "last_rechecked_at" = ?, "updated_at" = ? where "id" in (?)',
            'update `kitchen_printer_snapshots` set `observed_to` = ?, `updated_at` = ? where `id` in (?)',
            'update `kitchen_collector_state` set `last_success_at` = ? where `stream` = ?',
            'insert into `kitchen_collector_runs` (`a`) values (?)',
            'update `kitchen_terminal_clocks` set `offset_seconds` = ? where `id` = ?',
            'insert into `cache` (`key`, `value`) values (?, ?)',
            'insert into `user_page_logs` (`a`) values (?)',
        ];
        foreach ($yes as $sql) {
            $this->assertTrue(FeedChanges::changes($sql), $sql);
        }
        foreach ($no as $sql) {
            $this->assertFalse(FeedChanges::changes($sql), $sql);
        }
    }

    public function test_a_write_inside_a_transaction_renews_only_after_its_commit_and_a_rollback_never_hides_one(): void
    {
        $changes = app(FeedChanges::class);
        $gen = $changes->current();
        $db = DB::connection((string) config('kitchen.app_connection'));
        $db->beginTransaction();
        $db->table('kitchen_settings')->insert(['scope' => 'system', 'scope_id' => 0, 'key' => 'test.gate', 'value' => '1', 'updated_by' => 1, 'created_at' => $this->now(), 'updated_at' => $this->now()]);
        $this->assertSame($gen, $changes->current(), 'not before the commit: a reader still sees the old data');
        $db->commit();
        $this->assertNotSame($gen, $after = $changes->current());

        $db->beginTransaction();
        $db->table('kitchen_settings')->where('key', 'test.gate')->update(['value' => '2']);
        $db->rollBack();
        $this->assertNotSame($after, $changes->current(), 'a rollback renews too (harmless), never leaves a pending change behind');

        // A cleared cache: a new value no earlier token holds.
        \Illuminate\Support\Facades\Cache::forget(FeedChanges::KEY);
        $fresh = $changes->current();
        $this->assertNotSame($after, $fresh);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $fresh);
    }
}
