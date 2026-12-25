<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\Kitchen\WorkItemEvent;
use App\Models\StaffUser;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.3C (session policy, docs/portal-quality-audit/33-session-policy.md): when a station screen's session ends
 * because nobody used it for the lifetime, nothing recorded is lost and nothing is recorded by the ended session.
 *
 *  - Progress recorded before the end stays as it was.
 *  - An action sent after the end is refused with 401 before the controller runs: no change, no event, no
 *    "applied" answer the screen could mistake for success, and nothing for the screen to resend.
 *  - After a new sign-in the same action is accepted and continues from the recorded progress.
 */
class SessionPolicyProgressTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete'];

    private Station $hot;

    private StaffUser $cook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $this->hot = Station::query()->create(['code' => 'HOT', 'name' => 'Station HOT', 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $now]);
        StationPrinter::query()->create(['station_id' => $this->hot->id, 'quinos_printer_id' => 1, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $now, 'created_by' => 1]);
        $this->collect();
        $this->cook = $this->kitchenStaff(self::COOK, 'Cook');
        StationStaff::query()->create(['station_id' => $this->hot->id, 'staff_user_id' => $this->cook->id, 'active' => true, 'assigned_by' => 1]);
    }

    private function workItem(): WorkItem
    {
        $this->bill(5100, 'T5100');
        $this->salesLine(9100, 5100, 101, 'Nasi Goreng', 2);
        $this->kitchenOrder(310, 5100, 'KITCHEN');
        $this->kitchenLine(410, 310, 'Nasi Goreng', 2, 'KITCHEN');
        $this->collect();

        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', 410)->value('id'))->sole();
    }

    private function progress(WorkItem $w, string $action, ?float $qty = null)
    {
        $body = ['action' => $action, 'via' => 'item', 'request_id' => 'sp-' . uniqid(), 'items' => [['id' => $w->id, 'version' => (int) $w->refresh()->version]]];
        if ($qty !== null) {
            $body['quantity'] = $qty;
        }

        return $this->postJson(route('kitchen.monitor.progress'), $body);
    }

    public function test_an_idle_station_session_ends_without_losing_or_recording_progress(): void
    {
        $w = $this->workItem();
        $this->actingAsStaff($this->cook);
        $this->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$w->id], 'via' => 'item', 'request_id' => 'sp-ack-request-1'])->assertOk();
        $this->progress($w, 'start')->assertOk()->assertJsonPath('results.0.result', 'started');
        $this->progress($w, 'ready', 1)->assertOk()->assertJsonPath('results.0.result', 'partially_ready');
        $before = [$w->refresh()->status, (float) $w->qty_started, (float) $w->qty_ready, (int) $w->version];
        $events = WorkItemEvent::query()->where('work_item_id', $w->id)->count();

        // The screen keeps polling for the whole lifetime; nobody touches it.
        for ($i = 0; $i < 25; $i++) {
            $this->travel(5)->minutes();
            $this->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id, 'screen' => 1]));
        }

        $refused = $this->progress($w, 'ready');
        $refused->assertStatus(401)->assertExactJson(['message' => 'Your session has ended. Sign in again. Nothing was saved.', 'signed_in' => false]);
        $this->assertSame($before, [$w->refresh()->status, (float) $w->qty_started, (float) $w->qty_ready, (int) $w->version], 'recorded progress unchanged');
        $this->assertSame($events, WorkItemEvent::query()->where('work_item_id', $w->id)->count(), 'nothing recorded by the ended session');
        $this->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id, 'screen' => 1]))->assertStatus(401)->assertJsonMissingPath('cards');

        // A new sign-in continues from what was recorded.
        $this->actingAsStaff($this->cook);
        $this->progress($w, 'ready')->assertOk()->assertJsonPath('results.0.result', 'ready');
        $this->assertSame(['ready', 2.0, 2.0], [$w->refresh()->status, (float) $w->qty_started, (float) $w->qty_ready]);
    }

    public function test_using_the_screen_keeps_the_session_while_polling_alone_does_not(): void
    {
        $w = $this->workItem();
        $this->actingAsStaff($this->cook);
        $this->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$w->id], 'via' => 'item', 'request_id' => 'sp-ack-request-2'])->assertOk();

        // Three hours: a poll every 5 minutes and a tap (the session guard's activity report) every 30.
        for ($minute = 5; $minute <= 180; $minute += 5) {
            $this->travel(5)->minutes();
            $this->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id, 'screen' => 1]))->assertOk();
            if ($minute % 30 === 0) {
                $this->postJson(route('session.activity'))->assertNoContent();
            }
        }
        $this->progress($w, 'start')->assertOk()->assertJsonPath('results.0.result', 'started');
    }
}
