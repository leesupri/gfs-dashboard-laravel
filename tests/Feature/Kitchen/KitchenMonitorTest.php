<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\KitchenSettingChange;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\StaleSetting;
use App\Services\Navigation\NavigationMenu;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 3 Live Kitchen Monitor (phase3-implementation.md): work items per line and station, the feed,
 * station acknowledgement, WF_ACK_OVERDUE, settings, permissions enforced server-side, and the rule that
 * polling and acknowledgement read and write the application database only.
 */
class KitchenMonitorTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private Station $bar;

    private StaffUser $supervisor;

    private StaffUser $cook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        $this->supervisor = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.acknowledge', 'kitchen.monitor.configure',
            'kitchen.investigation.view', 'kitchen.exceptions.view'], 'Sari');
        $this->cook = $this->staffAt($this->hot, ['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], 'Budi');
    }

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

    private function staffAt(Station $s, array $permissions, string $name): StaffUser
    {
        $u = $this->kitchenStaff($permissions, $name);
        StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1]);

        return $u;
    }

    /** Bill 5001: Nasi Goreng with a child modifier line and a remark at KITCHEN, then a shared Mixed Platter. */
    private function orders(): void
    {
        $this->bill(5001, 'Balkon B05');
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng', 2, ['remark' => 'Tidak pedas']);
        $this->salesLine(9002, 5001, 201, 'Extra Telur', 2, ['parent_id' => 9001]);
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'Balkon B05', 'orderNo' => 11]);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 2, 'KITCHEN', ['modifiers' => 'Tanpa Bawang']);
        $this->kitchenLine(402, 301, 'Extra Telur', 2, 'KITCHEN', ['parent_id' => 401]);
        $this->kitchenLine(403, 301, 'Tidak pedas', 1);
        $this->collect();
        $this->salesLine(9003, 5001, 103, 'Mixed Platter', 1);
        $this->kitchenOrder(302, 5001, 'KITCHENBAR', ['tableName' => 'Balkon B05', 'orderNo' => 12]);
        $this->kitchenLine(404, 302, 'Mixed Platter', 1, 'KITCHENBAR');
        $this->collect();
    }

    private function work(int $quinosLine): \Illuminate\Support\Collection
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id'))->orderBy('station_key')->get();
    }

    private function feed(StaffUser $u, string $station, array $extra = [])
    {
        return $this->actingAsStaff($u)->getJson(route('kitchen.monitor.feed', ['station' => $station] + $extra));
    }

    private function ack(StaffUser $u, array $ids, string $via = 'item', ?string $rid = null)
    {
        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => $ids, 'via' => $via, 'request_id' => $rid ?? 'test-' . uniqid()]);
    }

    // ── Work items and the feed ──────────────────────────────────────────────────────

    public function test_each_kitchen_line_gets_one_work_item_per_station_and_unknown_routes_stay_unassigned(): void
    {
        $this->orders();
        $this->assertSame([$this->hot->id], $this->work(401)->pluck('station_key')->all());
        $this->assertSame([$this->hot->id, $this->bar->id], $this->work(404)->pluck('station_key')->all(), 'a shared line is work at both stations');

        $this->kitchenOrder(303, 5001, 'GRILL');
        $this->kitchenLine(405, 303, 'Sate', 1, 'GRILL');   // no printer of that name: routing unknown
        $this->collect();
        $w = $this->work(405)->sole();
        $this->assertSame(WorkItem::UNASSIGNED, (int) $w->station_key);
        $this->assertSame('unassigned', $w->assignment);
        $this->assertSame('observed', $w->timing_basis);

        $this->kitchenOrder(304, 5001, 'KITCHEN');
        $this->kitchenLine(406, 304, 'Nasi Goreng', -1);   // a void send
        $this->collect();
        $this->assertCount(0, $this->work(406), 'void sends are evidence, never work');
    }

    public function test_the_feed_groups_by_send_and_station_and_keeps_the_bill_relationship(): void
    {
        $this->orders();
        $hot = $this->feed($this->cook, (string) $this->hot->id)->assertOk()->assertHeader('X-Kitchen-Source', 'application-database')->json();
        $this->assertCount(2, $hot['cards'], 'two sends to one bill are two cards');
        $first = collect($hot['cards'])->firstWhere('order.quinos_kitchen_order_id', 301);
        $this->assertSame('Balkon B05', $first['order']['table']);
        $this->assertSame(1, $first['order']['send_seq']);
        $this->assertSame(2, $first['order']['send_count']);
        $this->assertCount(1, $first['items'], 'the modifier line and the remark nest under their item');
        $this->assertSame(['Tanpa Bawang'], $first['items'][0]['modifiers']);
        $this->assertCount(1, $first['items'][0]['children']);
        $this->assertCount(1, $first['items'][0]['instructions']);
        $this->assertSame('normal', $first['state']);
        $this->assertNull($first['links']['investigation'], 'no investigation link without the permission');

        $again = $this->feed($this->cook, (string) $this->hot->id, ['since' => $hot['version']])->assertOk()->json();
        $this->assertTrue($again['unchanged']);
        $this->assertArrayNotHasKey('cards', $again, 'an unchanged feed sends health only');

        $all = $this->feed($this->supervisor, 'all', ['q' => 'Mixed'])->assertOk()->json();
        $this->assertSame(collect([[$this->hot->id, 302], [$this->bar->id, 302]])->sortBy(0)->values()->all(), collect($all['cards'])->map(fn ($c) => [$c['station']['id'], $c['order']['quinos_kitchen_order_id']])->sortBy(0)->values()->all());
        $this->assertNotNull($all['cards'][0]['links']['investigation']);
    }

    // ── Acknowledgement ──────────────────────────────────────────────────────────────

    public function test_acknowledgement_is_per_station_idempotent_and_never_overwrites(): void
    {
        $this->orders();
        $hotItem = $this->work(404)->firstWhere('station_key', $this->hot->id);
        $barItem = $this->work(404)->firstWhere('station_key', $this->bar->id);

        $this->ack($this->cook, [$hotItem->id], 'item', 'req-shared-1')->assertOk()->assertJsonPath('results.0.result', 'acknowledged');
        $this->assertSame('pending', $barItem->refresh()->status, 'another station is not acknowledged');
        $this->ack($this->cook, [$hotItem->id], 'item', 'req-shared-1')->assertOk()->assertJsonPath('results.0.result', 'already_yours');
        $this->assertSame(1, WorkItemEvent::query()->where('work_item_id', $hotItem->id)->count(), 'a repeated request is one event');
        $this->ack($this->supervisor, [$hotItem->id])->assertOk()->assertJsonPath('results.0.result', 'already_acknowledged')->assertJsonPath('results.0.by', 'Budi');
        $this->assertSame($this->cook->id, (int) $hotItem->refresh()->acknowledged_by);
        $this->ack($this->cook, [$barItem->id])->assertForbidden()->assertJsonPath('results.0.result', 'not_permitted');
        $this->assertSame('pending', $barItem->refresh()->status);

        $event = WorkItemEvent::query()->where('work_item_id', $hotItem->id)->sole();
        $this->assertSame('acknowledged', $event->event);
        $this->assertSame($this->hot->id, (int) $event->station_id);
        $this->assertSame($this->cook->id, (int) $event->actor_id);
        $this->assertSame(404, (int) $event->source_snapshot['quinos_kitchen_order_line_id']);
        $this->assertTrue(StaffAuditLog::query()->where('action', 'kitchen_monitor.acknowledge')->exists());

        // Quinos is never written: completed stays empty.
        $this->assertNull($this->quinos()->table('tbl_kitchen_order_lines')->where('id', 404)->value('completed'));
    }

    public function test_an_item_is_acknowledged_with_its_modifier_and_instruction_lines(): void
    {
        $this->orders();
        $parent = $this->work(401)->sole();
        $r = $this->ack($this->cook, [$parent->id], 'order')->assertOk()->json();
        $this->assertSame(3, $r['acknowledged'], 'item, modifier line and remark');
        foreach ([401, 402, 403] as $line) {
            $this->assertSame('acknowledged', $this->work($line)->sole()->status);
        }
    }

    public function test_a_voided_item_cannot_be_acknowledged(): void
    {
        $this->orders();
        $this->tick(30);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9003)->update(['voidQuantity' => 1, 'voidReason' => 'Habis']);
        $this->salesLine(9004, 5001, 103, 'Mixed Platter', -1);
        $this->updateBill(5001, []);
        $this->collect();
        $w = $this->work(404)->firstWhere('station_key', $this->hot->id);
        $this->ack($this->cook, [$w->id])->assertOk()->assertJsonPath('results.0.result', 'cancelled');
        $this->assertSame('pending', $w->refresh()->status);
    }

    // ── Server-side access ───────────────────────────────────────────────────────────

    public function test_pages_feed_and_acknowledgement_enforce_station_access(): void
    {
        $this->orders();
        $none = $this->kitchenStaff(['kitchen.exceptions.view'], 'NoMonitor');
        $viewer = $this->staffAt($this->bar, ['kitchen.monitor.station'], 'Viewer');
        $unassigned = $this->kitchenStaff(['kitchen.monitor.station'], 'Lonely');

        foreach ([route('kitchen.monitor'), route('kitchen.monitor.station', $this->hot->id), route('kitchen.monitor.feed', ['station' => 'all'])] as $url) {
            $this->actingAsStaff($none)->get($url)->assertForbidden();
        }
        $this->ack($none, [1])->assertForbidden();

        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor'))->assertRedirect(route('kitchen.monitor.station', $this->hot->id));
        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.station', $this->bar->id))->assertForbidden();
        $this->feed($this->cook, (string) $this->bar->id)->assertForbidden();
        $this->feed($this->cook, 'all')->assertForbidden();
        $this->feed($this->cook, 'unassigned')->assertForbidden();
        $this->actingAsStaff($unassigned)->get(route('kitchen.monitor'))->assertOk()->assertSee('not assigned to any active kitchen station');

        $this->feed($viewer, (string) $this->bar->id)->assertOk();
        $barItem = $this->work(404)->firstWhere('station_key', $this->bar->id);
        $this->ack($viewer, [$barItem->id])->assertForbidden();   // no acknowledge permission
        $this->assertSame('pending', $barItem->refresh()->status);

        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.settings'))->assertForbidden();
        $this->actingAsStaff($this->cook)->post(route('kitchen.monitor.settings.update'), ['key' => 'monitor.refresh_seconds', 'value' => 10, 'reason' => 'faster'])->assertForbidden();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.monitor.settings'))->assertOk()->assertSee('Station thresholds');

        // Access granted by assignment only: the assignment is audited and grants no permission.
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.monitor.staff.store', $this->bar->id), ['staff_user_id' => $this->cook->id])->assertRedirect();
        $this->feed($this->cook, (string) $this->bar->id)->assertOk();
        $this->assertFalse($this->cook->refresh()->hasAccess('kitchen.monitor.all'));
        $this->assertTrue(StaffAuditLog::query()->where('action', 'kitchen_station.staff_assigned')->exists());
    }

    public function test_polling_and_acknowledgement_never_query_quinos(): void
    {
        $this->orders();
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $this->feed($this->cook, (string) $this->hot->id, ['screen' => 1])->assertOk();
        $this->feed($this->supervisor, 'all', ['q' => 'Balkon'])->assertOk();
        $this->ack($this->cook, [$this->work(401)->sole()->id], 'order')->assertOk();
        foreach ([route('kitchen.monitor'), route('kitchen.monitor.station', $this->hot->id), route('kitchen.monitor.station', ['station' => $this->hot->id, 'display' => 1])] as $url) {
            $this->actingAsStaff($this->supervisor)->get($url)->assertOk();
        }
        $this->assertSame(['mysql'], array_keys($connections), 'the monitor reads and writes the application database only');
    }

    public function test_polling_does_not_use_up_the_acknowledgement_rate_limit(): void
    {
        $this->orders();
        // More polls than the acknowledgement allowance (120 a minute). With IP-keyed throttles the two
        // endpoints shared one counter, so a busy screen would have blocked acknowledgement.
        for ($i = 0; $i < 121; $i++) {
            $this->feed($this->cook, (string) $this->hot->id, ['screen' => 1])->assertOk();
        }
        $this->ack($this->cook, [$this->work(401)->sole()->id], 'order')->assertOk();
        $this->feed($this->supervisor, 'all')->assertOk();
    }

    public function test_successful_polls_are_not_written_to_the_page_visit_log(): void
    {
        $this->orders();
        $logged = fn (string $route) => \App\Models\UserPageLog::query()->where('route_name', $route)->count();
        $this->feed($this->cook, (string) $this->hot->id, ['screen' => 1])->assertOk();
        $this->feed($this->cook, (string) $this->hot->id, ['screen' => 1])->assertOk();
        $this->assertSame(0, $logged('kitchen.monitor.feed'), 'a screen polling every few seconds must not fill the page log');
        $this->feed($this->cook, 'all')->assertForbidden();
        $this->assertSame(1, $logged('kitchen.monitor.feed'), 'refused polls are still logged');
        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.station', $this->hot->id))->assertOk();
        $this->assertSame(1, $logged('kitchen.monitor.station'), 'opening the monitor page is logged as before');
    }

    public function test_successful_screen_receipts_are_not_page_logged_and_the_receipt_history_stays_exact(): void
    {
        $this->orders();
        $logged = fn () => \App\Models\UserPageLog::query()->where('route_name', 'kitchen.monitor.receipts')->count();
        $w = $this->work(401)->sole();
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-23 12:00:05'));
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => [$w->id]])->assertOk()->assertJsonPath('recorded', 1);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-23 12:00:35'));
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => [$w->id]])->assertOk()->assertJsonPath('recorded', 0);
        $this->assertSame(0, $logged(), 'routine receipts are not page-logged');
        $w->refresh();
        $this->assertSame(['2026-12-23 12:00:05', $this->cook->id], [$w->screen_seen_at?->format('Y-m-d H:i:s'), (int) $w->screen_seen_by],
            'the first receipt stays the record: time and account');
        $this->assertSame(['pending', null], [$w->status, $w->acknowledged_at], 'a receipt is not an acknowledgement');
        $this->assertSame(0, \App\Models\Kitchen\WorkItemEvent::query()->where('work_item_id', $w->id)->count(), 'a receipt adds no workflow event');

        $outsider = $this->kitchenStaff(['kitchen.incidents.create'], 'Outsider');
        $this->actingAsStaff($outsider)->postJson(route('kitchen.monitor.receipts'), ['ids' => [$w->id]])->assertForbidden();
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => []])->assertStatus(422);
        $this->assertSame(2, $logged(), 'refused and invalid receipts are still logged');
    }

    // ── WF_ACK_OVERDUE ───────────────────────────────────────────────────────────────

    public function test_overdue_is_one_exception_per_send_and_station_and_clears_when_acknowledged(): void
    {
        $this->orders();
        for ($i = 0; $i < 22; $i++) {
            $this->collect(15);   // 5.5 minutes of continuous collection
        }
        $checker = app(AcknowledgementChecker::class);
        $r = $checker->run($this->now());
        $this->assertSame(3, $r['detections'], 'order 301 at HOT, order 302 at HOT and at BAR');
        $this->assertSame(3, ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->count());
        $checker->run($this->now());
        $this->assertSame(3, ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->count(), 'repeated observations are deduplicated');

        $ex = ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->get()->first(fn ($e) => (int) $e->details['kitchen_order'] === 301);
        $this->assertCount(3, $ex->details['work_items'], 'three lines, one exception');
        $this->ack($this->cook, [$this->work(401)->sole()->id], 'order')->assertOk();
        $this->collect(15);
        $checker->run($this->now());
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
        $this->assertSame('auto_cleared', $ex->status);
    }

    public function test_no_overdue_alerts_while_the_collector_is_stale(): void
    {
        $this->orders();
        $this->tick(600);   // the collector stops
        $r = app(AcknowledgementChecker::class)->run($this->now());
        $this->assertSame('collector_stale', $r['paused']);
        $this->assertSame(0, ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->count());
        $feed = $this->feed($this->cook, (string) $this->hot->id)->assertOk()->json();
        $this->assertSame('stale', $feed['health']['collector']['state']);
        $this->assertNotEmpty($feed['cards'], 'the last known cards stay visible, marked not current');
    }

    public function test_thresholds_count_from_display_eligibility_and_follow_station_overrides(): void
    {
        $settings = app(KitchenSettings::class);
        $settings->set($this->supervisor, 'monitor.ack_overdue_seconds', 900, $this->hot->id, 'Hot line plates slowly', null);
        $this->bill(5002, 'T2');
        $this->salesLine(9101, 5002, 101, 'Nasi Goreng', 1);
        $this->kitchenOrder(311, 5002, 'KITCHEN');
        $this->kitchenLine(411, 311, 'Nasi Goreng', 1, 'KITCHEN', ['display' => Carbon::now()->addSeconds(120)->format('Y-m-d H:i:s')]);
        $this->collect();
        $w = $this->work(411)->sole();
        $this->assertSame('scheduled', $w->timing_basis);
        $this->assertSame(120, (int) $w->prep_delay_seconds);
        for ($i = 0; $i < 30; $i++) {
            $this->collect(30);   // 15 minutes
        }
        app(AcknowledgementChecker::class)->run($this->now());
        $this->assertSame(0, ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->count(), '15 min after sending is 13 min after display: under the 15-minute override');
        $this->collect(150);
        $this->collect(15);
        app(AcknowledgementChecker::class)->run($this->now());
        $this->assertSame(1, ExceptionCase::query()->where('code', 'WF_ACK_OVERDUE')->count());
    }

    // ── Settings ─────────────────────────────────────────────────────────────────────

    public function test_settings_need_a_reason_stay_in_range_detect_stale_pages_and_are_audited(): void
    {
        $settings = app(KitchenSettings::class);
        $this->assertSame(['warning' => 120, 'overdue' => 300], $settings->thresholds($this->hot->id));
        $settings->set($this->supervisor, 'monitor.ack_warning_seconds', 180, null, 'Busy service', 120);
        $this->assertSame(180, app(KitchenSettings::class)->get('monitor.ack_warning_seconds'));
        $this->assertSame(1, KitchenSettingChange::query()->count());
        $this->assertTrue(StaffAuditLog::query()->where('action', 'kitchen_setting.change')->exists());

        try {
            app(KitchenSettings::class)->set($this->supervisor, 'monitor.ack_warning_seconds', 200, null, 'Another tab', 120);
            $this->fail('a change from a stale page must be refused');
        } catch (StaleSetting) {
        }
        foreach ([['monitor.refresh_seconds', 1, null], ['monitor.ack_warning_seconds', 600, null], ['monitor.refresh_seconds', 10, $this->hot->id]] as [$key, $value, $station]) {
            try {
                app(KitchenSettings::class)->set($this->supervisor, $key, $value, $station, 'Invalid change', null);
                $this->fail("$key = $value must be refused");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(180, app(KitchenSettings::class)->get('monitor.ack_warning_seconds'), 'warning must stay below overdue');

        $this->actingAsStaff($this->supervisor)->post(route('kitchen.monitor.settings.update'), ['key' => 'routing.stale_after_seconds', 'value' => 7200, 'expected' => 3600])
            ->assertSessionHasErrors('reason');
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.monitor.settings.update'), ['key' => 'routing.stale_after_seconds', 'value' => 7200, 'expected' => 3600, 'reason' => 'Config is edited rarely'])
            ->assertSessionHas('success');
        $this->assertSame(7200, (int) app(KitchenSettings::class)->effectiveConfig()['routing']['stale_after_seconds']);
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.monitor.settings.update'), ['key' => 'routing.stale_after_seconds', 'reset' => 1, 'expected' => 7200, 'reason' => 'Back to default'])
            ->assertSessionHas('success');
        $this->assertSame(3600, (int) app(KitchenSettings::class)->effectiveConfig()['routing']['stale_after_seconds']);
        $this->assertSame(3, KitchenSettingChange::query()->count(), 'history is kept');
    }

    public function test_a_setting_change_is_judged_against_the_stored_value_not_one_read_earlier(): void
    {
        // MariaDB concurrency test 2026-12-23: two first-time station changes raced. The loser must be refused as
        // stale, also when this instance read the setting before the other change was saved.
        $settings = app(KitchenSettings::class);
        $this->assertSame(1, $settings->get('monitor.track_preparation', $this->hot->id));
        \App\Models\Kitchen\KitchenSetting::query()->create(['scope' => 'station', 'scope_id' => $this->hot->id, 'key' => 'monitor.track_preparation',
            'value' => '0', 'updated_by' => $this->supervisor->id]);   // saved by someone else meanwhile
        try {
            $settings->set($this->supervisor, 'monitor.track_preparation', 1, $this->hot->id, 'Switch back on', 1);
            $this->fail('a change judged against an earlier read must be refused');
        } catch (StaleSetting) {
        }
        $this->assertSame(0, app(KitchenSettings::class)->get('monitor.track_preparation', $this->hot->id));
        $this->assertSame(0, KitchenSettingChange::query()->count());
    }

    // ── Pages, menu, migration ───────────────────────────────────────────────────────

    public function test_monitor_pages_render_and_the_menu_follows_the_permissions(): void
    {
        $this->orders();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.monitor'))->assertOk()->assertSee('Live Kitchen Monitor')->assertSee('is not proof that a paper ticket printed', false)
            ->assertSee('kitchenMonitor(', false);
        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.station', $this->hot->id))->assertOk()->assertSee('Full-screen display');
        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.station', ['station' => $this->hot->id, 'display' => 1]))->assertOk()
            ->assertSee('Full screen')->assertDontSee('gfs-sidebar', false);
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee('Monitor:')->assertSee('not acknowledged');

        $labels = fn (StaffUser $u) => collect(collect((new NavigationMenu($u->load('permissions'), 'dashboard'))->groups())->firstWhere('key', 'kitchen-ops')['items'] ?? [])->pluck('label')->all();
        $this->assertSame(['Live Kitchen Monitor'], $labels($this->cook));
        $this->assertContains('Monitor Settings', $labels($this->supervisor));
    }

    public function test_the_monitor_migration_refuses_to_roll_back_over_acknowledgements(): void
    {
        $this->orders();
        $this->ack($this->cook, [$this->work(401)->sole()->id], 'order')->assertOk();
        try {
            $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 10, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while acknowledgements exist');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertTrue(Schema::connection('mysql')->hasTable('kitchen_work_item_events'));
        $this->assertSame(3, WorkItemEvent::query()->count());
    }
}
