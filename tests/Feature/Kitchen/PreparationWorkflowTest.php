<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\CategorySnapshot;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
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
use App\Services\Kitchen\Monitor\StationCause;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 4 preparation workflow (phase4-implementation.md): station progress with partial quantities,
 * idempotency and optimistic concurrency, cancellations at every stage counted once, bill movements,
 * supervisor corrections, screen receipts, workflow exceptions, permissions per station, and the rule
 * that every workflow endpoint reads and writes the application database only.
 */
class PreparationWorkflowTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private Station $bar;

    private StaffUser $supervisor;

    private StaffUser $cook;

    private StaffUser $barista;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete', 'kitchen.monitor.cancel_ack'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        $this->supervisor = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.acknowledge', 'kitchen.monitor.configure', 'kitchen.monitor.correct',
            'kitchen.investigation.view', 'kitchen.exceptions.view'], 'Sari');
        $this->cook = $this->staffAt($this->hot, self::COOK, 'Budi');
        $this->barista = $this->staffAt($this->bar, self::COOK, 'Dewi');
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

    private function staffAt(Station $s, array $permissions, string $name): StaffUser
    {
        $u = $this->kitchenStaff($permissions, $name);
        StationStaff::query()->create(['station_id' => $s->id, 'staff_user_id' => $u->id, 'active' => true, 'assigned_by' => 1]);

        return $u;
    }

    /** Bill 5001: 2 × Nasi Goreng with a paid modifier line and an instruction (HOT), then a shared Mixed Platter (HOT and BAR). */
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

    /** A single HOT line of $qty portions on its own bill. */
    private function single(int $bill, int $salesLine, int $order, int $line, float $qty, string $name = 'Nasi Goreng'): WorkItem
    {
        $this->bill($bill, 'T' . $bill);
        $this->salesLine($salesLine, $bill, 101, $name, $qty);
        $this->kitchenOrder($order, $bill, 'KITCHEN');
        $this->kitchenLine($line, $order, $name, $qty, 'KITCHEN');
        $this->collect();

        return $this->work($line)->sole();
    }

    private function work(int $quinosLine): \Illuminate\Support\Collection
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id'))->orderBy('station_key')->get();
    }

    private function hotItem(int $quinosLine): WorkItem
    {
        return $this->work($quinosLine)->firstWhere('station_key', $this->hot->id);
    }

    private function ack(StaffUser $u, array $ids, string $via = 'item')
    {
        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => $ids, 'via' => $via, 'request_id' => 'test-' . uniqid()]);
    }

    /** @param list<WorkItem> $items sent with the version the "screen" showed (current unless $version is given) */
    private function act(StaffUser $u, string $action, array $items, ?float $qty = null, ?string $rid = null, ?int $version = null)
    {
        $body = ['action' => $action, 'via' => 'item', 'request_id' => $rid ?? 'test-' . uniqid(),
            'items' => array_map(fn (WorkItem $w) => ['id' => $w->id, 'version' => $version ?? (int) $w->refresh()->version], $items)];
        if ($qty !== null) {
            $body['quantity'] = $qty;
        }

        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.progress'), $body);
    }

    private function correct(StaffUser $u, WorkItem $w, array $target, string $reason = 'Cook marked the wrong order', ?int $version = null)
    {
        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.correct'), $target + ['id' => $w->id, 'version' => $version ?? (int) $w->refresh()->version,
            'reason' => $reason, 'request_id' => 'corr-' . uniqid()]);
    }

    private function check(): array
    {
        $now = $this->now();
        app(AcknowledgementChecker::class)->run($now);

        return app(WorkflowChecker::class)->run($now);
    }

    private function void(int $salesLine, float $qty, int $bill = 5001, ?int $negativeSalesLine = null): void
    {
        $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->update(['voidQuantity' => $qty, 'voidReason' => 'Customer changed order', 'voidTime' => $this->now()]);
        if ($negativeSalesLine !== null) {
            $item = (int) $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->value('item_id');
            $desc = (string) $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->value('description');
            $this->salesLine($negativeSalesLine, $bill, $item, $desc, -$qty, ['voidReason' => 'Customer changed order']);
        }
        $this->updateBill($bill, []);
    }

    private function exceptions(string $code): \Illuminate\Support\Collection
    {
        return ExceptionCase::query()->where('code', $code)->get();
    }

    // ── Workflow and quantities ─────────────────────────────────────────────────────

    public function test_acknowledged_items_start_then_complete_in_parts_with_a_full_audit_trail(): void
    {
        $this->orders();
        $w = $this->work(401)->sole();
        $this->ack($this->cook, [$w->id], 'order')->assertOk();

        $this->act($this->cook, 'start', [$w])->assertOk()->assertJsonPath('results.0.result', 'started')->assertJsonPath('results.0.status', 'preparing');
        $this->act($this->cook, 'ready', [$w], 1)->assertOk()->assertJsonPath('results.0.result', 'partially_ready');
        $w->refresh();
        $this->assertSame(['preparing', 2.0, 1.0], [$w->status, (float) $w->qty_started, (float) $w->qty_ready], 'two portions: one ready, one preparing');
        $this->assertNotNull($w->first_ready_at);
        $this->assertNull($w->ready_at);

        $this->act($this->cook, 'ready', [$w])->assertOk()->assertJsonPath('results.0.result', 'ready');
        $w->refresh();
        $this->assertSame(['ready', 2.0, 2.0], [$w->status, (float) $w->qty_started, (float) $w->qty_ready]);
        $this->assertSame($this->cook->id, (int) $w->ready_by);

        $events = WorkItemEvent::query()->where('work_item_id', $w->id)->orderBy('id')->get();
        $this->assertSame(['acknowledged', 'preparation_started', 'partially_ready', 'ready'], $events->pluck('event')->all());
        foreach ($events as $e) {
            $this->assertSame($this->cook->id, (int) $e->actor_id);
            $this->assertSame('staff', $e->actor_type);
            $this->assertSame($this->hot->id, (int) $e->station_id);
            $this->assertNotNull($e->source_version, 'the source version acted on is stored');
            $this->assertNotNull($e->request_id);
        }
        $this->assertSame([null, 2.0, 1.0, 1.0], $events->pluck('quantity')->map(fn ($q) => $q === null ? null : (float) $q)->all());
        $this->assertSame('preparing', $events[2]->to_status);

        // The modifier line and the instruction follow their item; they are not portions of their own.
        foreach ([402, 403] as $follower) {
            $this->assertSame('ready', $this->work($follower)->sole()->status, "line {$follower} follows its item");
        }
        $feed = $this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->assertOk()->json();
        $hot = collect($feed['stations'])->firstWhere('id', $this->hot->id);
        $this->assertSame(1, $hot['counts']['ready'], 'one item ready (its modifier and instruction are not counted)');
        $this->assertTrue(StaffAuditLog::query()->where('action', 'kitchen_monitor.ready')->exists());
    }

    public function test_preparation_needs_an_acknowledgement_unless_the_combined_action_is_used(): void
    {
        $this->orders();
        $w = $this->work(401)->sole();
        $this->act($this->cook, 'start', [$w])->assertOk()->assertJsonPath('results.0.result', 'not_acknowledged');
        $this->act($this->cook, 'ready', [$w])->assertOk()->assertJsonPath('results.0.result', 'not_acknowledged');
        $this->assertSame('pending', $w->refresh()->status);

        $noAck = $this->staffAt($this->hot, ['kitchen.monitor.station', 'kitchen.monitor.prepare'], 'NoAck');
        $this->act($noAck, 'ack_start', [$w])->assertForbidden();

        $this->act($this->cook, 'ack_start', [$w])->assertOk()->assertJsonPath('results.0.result', 'acknowledged_started');
        $w->refresh();
        $this->assertSame(['preparing', $this->cook->id], [$w->status, (int) $w->acknowledged_by]);
        $this->assertNotNull($w->acknowledged_at);
        $e = WorkItemEvent::query()->where('work_item_id', $w->id)->sole();
        $this->assertSame(['acknowledged_and_started', 'pending', 'preparing'], [$e->event, $e->from_status, $e->to_status], 'one audited combined step');
        $this->act($this->cook, 'ack_start', [$w])->assertOk()->assertJsonPath('results.0.result', 'not_pending');
    }

    public function test_quantities_are_decimal_safe_and_never_exceed_the_active_quantity(): void
    {
        $w = $this->single(5100, 9100, 310, 410, 2.5, 'Rendang (porsi)');
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->act($this->cook, 'start', [$w], 3)->assertOk()->assertJsonPath('results.0.result', 'quantity_exceeds');
        $this->act($this->cook, 'start', [$w], 0.5)->assertOk()->assertJsonPath('results.0.result', 'started');
        $this->act($this->cook, 'ready', [$w], 1.25)->assertOk()->assertJsonPath('results.0.result', 'partially_ready');   // implicit start of 0.75 (prepare permission)
        $w->refresh();
        $this->assertSame([1.25, 1.25], [(float) $w->qty_started, (float) $w->qty_ready]);
        $this->act($this->cook, 'ready', [$w], 1.5)->assertOk()->assertJsonPath('results.0.result', 'quantity_exceeds')->assertJsonPath('results.0.remaining', 1.25);
        $this->act($this->cook, 'ready', [$w], 0.0001)->assertStatus(422);
        $this->act($this->cook, 'ready', [$w], 1.25)->assertOk()->assertJsonPath('results.0.result', 'ready');
        $this->assertSame(['ready', 2.5], [$w->refresh()->status, (float) $w->qty_ready]);
        $this->act($this->cook, 'ready', [$w])->assertOk()->assertJsonPath('results.0.result', 'already_ready');

        // Completing without starting needs the prepare permission.
        $w2 = $this->single(5101, 9101, 311, 411, 2);
        $completer = $this->staffAt($this->hot, ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.complete'], 'Completer');
        $this->ack($completer, [$w2->id])->assertOk();
        $this->act($completer, 'ready', [$w2], 1)->assertOk()->assertJsonPath('results.0.result', 'not_started');
    }

    public function test_repeated_requests_do_not_duplicate_progress_and_stale_versions_are_refused(): void
    {
        $w = $this->single(5102, 9102, 312, 412, 5);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->act($this->cook, 'start', [$w])->assertOk();
        $v = (int) $w->refresh()->version;

        $this->act($this->cook, 'ready', [$w], 2, 'tap-ready-1', $v)->assertOk()->assertJsonPath('results.0.result', 'partially_ready');
        $this->act($this->cook, 'ready', [$w], 2, 'tap-ready-1', $v)->assertOk()->assertJsonPath('results.0.result', 'duplicate');
        $w->refresh();
        $this->assertSame([2.0, 3.0], [(float) $w->qty_ready, \App\Services\Kitchen\Monitor\Quantity::sub($w->qty_started, $w->qty_ready)], 'five portions: 2 ready, 3 preparing; the repeat changed nothing');
        $this->assertSame(1, WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'partially_ready')->count());

        // Two staff at the same order: the second based its tap on the older screen.
        $colleague = $this->staffAt($this->hot, self::COOK, 'Agus');
        $seen = (int) $w->version;
        $this->act($this->cook, 'ready', [$w], 1, null, $seen)->assertOk()->assertJsonPath('results.0.result', 'partially_ready');
        $this->act($colleague, 'ready', [$w], 1, null, $seen)->assertOk()->assertJsonPath('results.0.result', 'stale')->assertJsonPath('results.0.by', 'Budi');
        $this->assertSame(3.0, (float) $w->refresh()->qty_ready, 'the stale tap added nothing');
    }

    public function test_concurrent_staff_actions_on_one_order_apply_once(): void
    {
        $w = $this->single(5103, 9103, 313, 413, 1);
        $this->ack($this->cook, [$w->id])->assertOk();
        $colleague = $this->staffAt($this->hot, self::COOK, 'Agus');
        $v = (int) $w->refresh()->version;
        // Both screens showed the same version; requests arrive one after the other with it.
        $results = [];
        foreach ([$this->cook, $colleague, $this->cook] as $i => $u) {
            $results[] = $this->act($u, 'ready', [$w], null, 'concurrent-' . $i, $v)->json('results.0.result');
        }
        $this->assertSame(['ready', 'stale', 'stale'], $results);
        $this->assertSame(1, WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'ready')->count());
    }

    public function test_a_shared_line_progresses_independently_at_each_station(): void
    {
        $this->orders();
        $hot = $this->hotItem(404);
        $bar = $this->work(404)->firstWhere('station_key', $this->bar->id);
        $this->ack($this->cook, [$hot->id])->assertOk();
        $this->act($this->cook, 'ready', [$hot])->assertOk()->assertJsonPath('results.0.result', 'ready');
        $this->assertSame('pending', $bar->refresh()->status, 'BAR is unaffected');
        $this->act($this->cook, 'ack_start', [$bar])->assertForbidden();
        $this->act($this->barista, 'ack_start', [$bar])->assertOk()->assertJsonPath('results.0.result', 'acknowledged_started');
        $this->assertSame(['ready', 'preparing'], [$hot->refresh()->status, $bar->refresh()->status]);
    }

    public function test_stations_can_record_acknowledgement_only(): void
    {
        // New work follows the setting in force when it is created (Phase 5A: the mode is stored per item).
        app(KitchenSettings::class)->set($this->supervisor, 'monitor.track_preparation', 0, $this->bar->id, 'Bar uses tickets only', null);
        $this->orders();
        $bar = $this->work(404)->firstWhere('station_key', $this->bar->id);
        $this->assertSame(['acknowledgement', 'configured_at_creation'], [$bar->workflow_mode, $bar->workflow_mode_basis]);
        $this->ack($this->barista, [$bar->id])->assertOk();
        $this->act($this->barista, 'start', [$bar])->assertOk()->assertJsonPath('results.0.result', 'not_tracking');
        $this->assertSame('acknowledged', $bar->refresh()->status);
    }

    // ── Permissions and station scope ────────────────────────────────────────────────

    public function test_display_only_and_restricted_accounts_cannot_change_progress(): void
    {
        $this->orders();
        $w = $this->work(401)->sole();
        $viewer = $this->staffAt($this->hot, ['kitchen.monitor.station'], 'Display');
        $ackOnly = $this->staffAt($this->hot, ['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], 'AckOnly');

        foreach (['ack_start', 'start', 'ready', 'cancel_ack'] as $action) {
            $this->act($viewer, $action, [$w])->assertForbidden();
        }
        $this->correct($viewer, $w, ['status' => 'ready', 'qty_started' => 2, 'qty_ready' => 2])->assertForbidden();
        $this->ack($ackOnly, [$w->id])->assertOk();
        $this->act($ackOnly, 'start', [$w])->assertForbidden();
        $this->act($ackOnly, 'ready', [$w])->assertForbidden();
        $this->assertSame('acknowledged', $w->refresh()->status);

        // The feed tells each screen what it may do; a display-only screen gets no actions.
        $item = fn (StaffUser $u) => collect($this->actingAsStaff($u)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->json('cards'))
            ->flatMap(fn ($c) => $c['items'])->firstWhere('work_item_id', $w->id);
        $this->assertSame(['ack_start' => false, 'start' => false, 'ready' => false, 'confirm_ready' => false, 'cancel_ack' => false, 'correct' => false], $item($viewer)['actions']);
        $this->assertTrue($item($this->cook)['actions']['start']);
        $this->actingAsStaff($viewer)->get(route('kitchen.monitor.station', $this->hot->id))->assertOk()->assertSee('Display only');
    }

    public function test_every_workflow_endpoint_enforces_station_scope(): void
    {
        $this->orders();
        $hot = $this->work(401)->sole();
        $this->ack($this->cook, [$hot->id])->assertOk();
        $this->act($this->barista, 'start', [$hot])->assertForbidden();
        $barSupervisor = $this->staffAt($this->bar, ['kitchen.monitor.station', 'kitchen.monitor.correct'], 'BarLead');
        $this->correct($barSupervisor, $hot, ['status' => 'preparing', 'qty_started' => 1, 'qty_ready' => 0])->assertForbidden();
        $this->actingAsStaff($this->barista)->postJson(route('kitchen.monitor.receipts'), ['ids' => [$hot->id]])->assertOk()->assertJsonPath('recorded', 0);
        $this->actingAsStaff($this->barista)->get(route('kitchen.monitor.history', ['station' => $this->hot->id]))->assertForbidden();
        $this->actingAsStaff($this->kitchenStaff(['kitchen.exceptions.view'], 'None'))->postJson(route('kitchen.monitor.progress'), [])->assertForbidden();
        $this->assertSame('acknowledged', $hot->refresh()->status);
        $this->assertFalse($this->cook->refresh()->hasAccess('kitchen.monitor.correct'), 'no permission is granted automatically');
    }

    // ── Cancellations ────────────────────────────────────────────────────────────────

    public function test_cancellation_before_acknowledgement_needs_no_confirmation(): void
    {
        $w = $this->single(5110, 9110, 320, 420, 1);
        $this->tick(20);
        $this->void(9110, 1, 5110, 9111);
        $this->collect();
        $w->refresh();
        $this->assertSame('automatic', $w->cancel_notice);
        $e = WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_cancelled')->sole();
        $this->assertSame(['system', 'before_ack'], [$e->actor_type, $e->details['stage']]);

        $this->check();
        $this->assertCount(1, $this->exceptions('TXN_VOID_AFTER_SEND'), 'documented TXN_VOID_AFTER_SEND detection');
        $this->assertCount(0, $this->exceptions('WF_VOID_AFTER_PREP_START'));
        $this->assertCount(0, $this->exceptions('WF_CANCEL_NOTICE_UNACKNOWLEDGED'));
        $this->act($this->cook, 'ack_start', [$w])->assertOk()->assertJsonPath('results.0.result', 'cancelled');
    }

    public function test_reconciliation_in_small_chunks_records_the_same_cancellations(): void
    {
        // Phase 6C.2C (P4): the reconciler works through the window in chunks (500 by default) so that a long catch-up
        // cannot exhaust memory. With chunks of one work item, every void is still recorded once, and nothing else.
        config(['kitchen.monitor.reconcile_chunk' => 1]);
        $a = $this->single(5120, 9120, 330, 430, 1);
        $b = $this->single(5121, 9121, 331, 431, 1);
        $c = $this->single(5122, 9122, 332, 432, 1);
        $this->tick(20);
        $this->void(9120, 1, 5120, 9123);
        $this->void(9122, 1, 5122, 9124);
        $this->collect();

        $this->assertSame(['automatic', null, 'automatic'], [$a->refresh()->cancel_notice, $b->refresh()->cancel_notice, $c->refresh()->cancel_notice]);
        $this->assertSame(2, WorkItemEvent::query()->where('event', 'source_cancelled')->count());
        $this->collect();   // idempotent across chunks
        $this->assertSame(2, WorkItemEvent::query()->where('event', 'source_cancelled')->count());
    }

    public function test_cancellation_after_acknowledgement_must_be_confirmed_at_the_station(): void
    {
        $w = $this->single(5111, 9112, 321, 421, 1);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->void(9112, 1, 5111);
        $this->collect();
        $w->refresh();
        $this->assertSame('required', $w->cancel_notice, 'existing in Quinos is not proof the station saw it');
        $item = collect($this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->json('cards'))
            ->flatMap(fn ($c) => $c['items'])->firstWhere('work_item_id', $w->id);
        $this->assertSame('cancel_notice', $item['state']);
        $this->assertTrue($item['actions']['cancel_ack']);
        $this->act($this->cook, 'start', [$w])->assertOk()->assertJsonPath('results.0.result', 'cancelled');

        $this->tick(150);
        $this->collect();
        $this->check();
        $notice = $this->exceptions('WF_CANCEL_NOTICE_UNACKNOWLEDGED')->sole();
        $this->assertContains('NOT_PROOF_OF_RECEIPT', ExceptionFinding::query()->where('exception_id', $notice->id)->pluck('finding_code')->all());

        $this->act($this->cook, 'cancel_ack', [$w])->assertOk()->assertJsonPath('results.0.result', 'cancel_confirmed');
        $this->assertSame(['acknowledged', $this->cook->id], [$w->refresh()->cancel_notice, (int) $w->cancel_ack_by]);
        $this->act($this->cook, 'cancel_ack', [$w])->assertOk()->assertJsonPath('results.0.result', 'already_confirmed');
        $this->collect();
        $this->check();
        $this->assertNotNull($notice->refresh()->condition_cleared_at, 'confirmation clears the notice exception');
    }

    public function test_cancellation_during_preparation_or_after_ready_keeps_the_recorded_work(): void
    {
        $prep = $this->single(5112, 9113, 322, 422, 2);
        $done = $this->single(5113, 9114, 323, 423, 1, 'Sop Buntut');
        $this->ack($this->cook, [$prep->id, $done->id])->assertOk();
        $this->act($this->cook, 'start', [$prep], 1)->assertOk();
        $this->act($this->cook, 'ready', [$done])->assertOk();
        $this->void(9113, 2, 5112);
        $this->void(9114, 1, 5113);
        $this->collect();

        $prep->refresh();
        $done->refresh();
        $this->assertSame(['preparing', 1.0, 'required'], [$prep->status, (float) $prep->qty_started, $prep->cancel_notice], 'preparation history kept');
        $this->assertSame(['ready', 1.0, 'required'], [$done->status, (float) $done->qty_ready, $done->cancel_notice], 'completed work kept');
        $stage = fn (WorkItem $w) => WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_cancelled')->sole()->details['stage'];
        $this->assertSame(['during_prep', 'after_ready'], [$stage($prep), $stage($done)]);

        $this->check();
        $late = $this->exceptions('WF_VOID_AFTER_PREP_START');
        $this->assertCount(2, $late);
        foreach ($late as $ex) {
            $codes = ExceptionFinding::query()->where('exception_id', $ex->id)->pluck('finding_code')->all();
            $this->assertContains('WASTE_NOT_CLASSIFIED', $codes, 'no waste or loss is inferred from progress');
        }
        $this->assertCount(0, $this->exceptions('WF_PROGRESS_QUANTITY_INCONSISTENT'), 'explained by a confirmed cancellation');
    }

    public function test_the_full_check_command_never_advances_or_rewinds_preparation_or_service_progress(): void
    {
        // Phase 6C.2F Part 3: kitchen:check writes work items only through the builder (new placements) and the reconciler
        // (source baseline, cancellation notice, review flag). Every progress and service column is left as staff recorded it.
        $prep = $this->single(5112, 9113, 322, 422, 2);
        $done = $this->single(5113, 9114, 323, 423, 1, 'Sop Buntut');
        $this->ack($this->cook, [$prep->id, $done->id])->assertOk();
        $this->act($this->cook, 'start', [$prep], 1)->assertOk();
        $this->act($this->cook, 'ready', [$done])->assertOk();
        $this->void(9113, 2, 5112);
        $this->void(9114, 1, 5113);
        $this->collect();   // the cancellation is recorded as a notice (the reconciler); progress is what staff recorded
        $this->assertSame(['required', 'required'], [$prep->refresh()->cancel_notice, $done->refresh()->cancel_notice]);
        $columns = array_values(array_filter(\Illuminate\Support\Facades\Schema::connection('mysql')->getColumnListing('kitchen_work_items'),
            fn ($c) => preg_match('/^(status$|qty_(?!active_seen)|acknowledged_|ready_|prep_started_|first_ready_at$|first_collected_at$|last_event_at$)/', $c)));
        $this->assertContains('qty_ready', $columns);
        $service = fn () => DB::connection('mysql')->table('kitchen_service_lines')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $before = WorkItem::query()->orderBy('id')->get($columns)->toArray();
        $serviceBefore = $service();

        $this->assertSame(0, Artisan::call('kitchen:check'));
        $this->tick(400);
        $this->assertSame(0, Artisan::call('kitchen:check'));

        $this->assertSame($before, WorkItem::query()->orderBy('id')->get($columns)->toArray());
        $this->assertSame($serviceBefore, $service(), 'no service line is written by a check');
        foreach (WorkItemEvent::query()->where('actor_type', 'system')->get() as $e) {
            $this->assertSame($e->from_status, $e->to_status, "system event {$e->event} changes no status");
        }
    }

    public function test_a_partial_void_described_twice_is_deducted_once(): void
    {
        $w = $this->single(5114, 9115, 324, 424, 3);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        // One cancellation, three descriptions: voidQuantity on the original line, a negative sales line, a negative kitchen line.
        $this->void(9115, 1, 5114, 9116);
        $this->kitchenOrder(325, 5114, 'KITCHEN');
        $this->kitchenLine(425, 325, 'Nasi Goreng', -1, 'KITCHEN');
        $this->collect();
        $this->collect();
        $item = collect($this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->json('cards'))
            ->flatMap(fn ($c) => $c['items'])->firstWhere('work_item_id', $w->id);
        $this->assertSame(2.0, (float) $item['progress']['active'], '3 sent − 1 voided = 2, not 1');
        $this->assertSame(1.0, (float) WorkItemEvent::query()->where('work_item_id', $w->id)->where('event', 'source_cancelled')->sole()->quantity);
        $this->assertCount(0, $this->work(425), 'the negative kitchen line is evidence, never work');

        $this->act($this->cook, 'cancel_ack', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk()->assertJsonPath('results.0.result', 'ready');
        $this->assertSame(2.0, (float) $w->refresh()->qty_ready);
        $this->tick(400);
        $this->collect();
        $this->check();
        $this->assertCount(0, $this->exceptions('WF_VOID_UNATTRIBUTED'), 'the void send is explained by voidQuantity');
        $this->assertCount(0, $this->exceptions('WF_PROGRESS_QUANTITY_INCONSISTENT'));
    }

    public function test_a_whole_bill_void_cancels_every_station_item(): void
    {
        $this->orders();
        $nasi = $this->work(401)->sole();
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->act($this->cook, 'start', [$nasi])->assertOk();
        $this->updateBill(5001, ['voidCheck' => 1, 'voidReason' => 'Customer left']);
        $this->collect();
        $this->assertSame('required', $nasi->refresh()->cancel_notice);
        $this->assertSame('automatic', $this->work(404)->firstWhere('station_key', $this->bar->id)->cancel_notice, 'not started at BAR');
        $this->check();
        $this->assertGreaterThanOrEqual(1, $this->exceptions('TXN_VOID_AFTER_SEND')->count());
    }

    public function test_a_void_send_that_no_void_quantity_explains_is_surfaced_not_applied(): void
    {
        $w = $this->single(5115, 9117, 326, 426, 2);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->kitchenOrder(327, 5115, 'KITCHEN');
        $this->kitchenLine(427, 327, 'Nasi Goreng', -1, 'KITCHEN');   // no voidQuantity on any sales line
        $this->collect();
        $this->tick(400);
        $this->collect();
        $this->check();
        $ex = $this->exceptions('WF_VOID_UNATTRIBUTED')->sole();
        $this->assertSame('uncertain', ExceptionFinding::query()->where('exception_id', $ex->id)->where('finding_code', 'NO_MATCHING_VOID')->value('evidence_class'));
        $this->assertNull($w->refresh()->cancel_notice, 'an uncertain cancellation changes no work item');
        $this->assertSame('acknowledged', $w->status);
    }

    // ── Bill movements and additional sends ──────────────────────────────────────────

    public function test_a_full_transfer_keeps_progress_and_a_quantity_drop_without_a_void_needs_review(): void
    {
        $this->orders();
        $nasi = $this->work(401)->sole();
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->act($this->cook, 'ready', [$nasi], 1)->assertOk();
        $this->bill(5002, 'Balkon B06');
        $this->quinos()->table('tbl_sales_lines')->whereIn('id', [9001, 9002])->update(['sales_id' => 5002]);   // full transfer: same lines, new bill
        $this->updateBill(5001, []);
        $this->collect();
        $nasi->refresh();
        $this->assertSame([1.0, false], [(float) $nasi->qty_ready, (bool) $nasi->needs_review], 'reliable identity: progress kept, no review');
        $this->assertTrue(WorkItemEvent::query()->where('work_item_id', $nasi->id)->where('event', 'source_moved')->exists());
        $item = collect($this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->json('cards'))
            ->flatMap(fn ($c) => $c['items'])->firstWhere('work_item_id', $nasi->id);
        $this->assertSame(['reliable', 5002], [$item['moved']['state'], (int) $item['moved']['bill']]);

        // Partial transfer or split: the quantity falls with no recorded void.
        $platter = $this->hotItem(404);
        $this->ack($this->cook, [$platter->id])->assertOk();
        $this->act($this->cook, 'ready', [$platter])->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9003)->update(['quantity' => 0.5]);
        $this->updateBill(5001, []);
        $this->collect();
        $platter->refresh();
        $this->assertTrue((bool) $platter->needs_review, 'uncertain: surfaced for a supervisor');
        $this->assertSame(1.0, (float) $platter->qty_ready, 'progress is not moved or reduced on an uncertain match');
        $this->check();
        $this->assertNotEmpty($this->exceptions('WF_SOURCE_IDENTITY_UNCERTAIN'));
        $this->assertNotEmpty($this->exceptions('WF_PROGRESS_QUANTITY_INCONSISTENT'), 'progress exceeds the source without a confirmed cancellation');
    }

    public function test_additional_sends_are_new_work_and_completed_items_stay_completed(): void
    {
        $this->orders();
        $nasi = $this->work(401)->sole();
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->act($this->cook, 'ready', [$nasi])->assertOk();
        $this->salesLine(9005, 5001, 101, 'Nasi Goreng', 1);
        $this->updateBill(5001, []);
        $this->kitchenOrder(303, 5001, 'KITCHEN', ['tableName' => 'Balkon B05', 'orderNo' => 13]);
        $this->kitchenLine(405, 303, 'Nasi Goreng', 1, 'KITCHEN');
        $this->collect();
        $this->collect();
        $this->assertSame('ready', $nasi->refresh()->status, 'a bill change does not reopen completed work');
        $new = $this->work(405)->sole();
        $this->assertSame('pending', $new->status);
        $card = collect($this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->json('cards'))
            ->first(fn ($c) => (int) ($c['order']['quinos_kitchen_order_id'] ?? 0) === 303);
        $this->assertSame([3, 3], [$card['order']['send_seq'], $card['order']['send_count']]);
        $this->assertCount(2, $card['order']['other_sends']);
    }

    public function test_a_weak_match_that_never_moved_is_not_reported_as_a_bill_movement(): void
    {
        $line = new SourceLine(['quantity_sent' => 1, 'description' => 'Nasi Goreng']);
        $sales = new \App\Models\Kitchen\SalesLineSnapshot(['quinos_sales_id' => 5001, 'quinos_sales_id_first_seen' => 5001, 'quantity' => 1, 'void_quantity' => 0, 'presence' => 'present']);
        $e = \App\Services\Kitchen\Monitor\SourceEvidence::one($line, $sales, 'low', collect(), 5001);
        $this->assertSame('weak', $e['moved']['state']);
        $this->assertFalse($e['confirmed'], 'a void on a weak link is not attributable with certainty');
        $moved = new \App\Models\Kitchen\SalesLineSnapshot(['quinos_sales_id' => 5002, 'quinos_sales_id_first_seen' => 5001, 'quantity' => 1, 'void_quantity' => 0, 'presence' => 'present']);
        $this->assertSame('uncertain', \App\Services\Kitchen\Monitor\SourceEvidence::one($line, $moved, 'low', collect(), 5001)['moved']['state']);
        $this->assertSame('reliable', \App\Services\Kitchen\Monitor\SourceEvidence::one($line, $moved, 'high', collect(), 5001)['moved']['state']);
    }

    // ── Supervisor corrections ───────────────────────────────────────────────────────

    public function test_supervisors_reopen_or_correct_with_a_reason_and_the_history_is_kept(): void
    {
        $w = $this->single(5120, 9120, 330, 430, 2);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $before = WorkItemEvent::query()->where('work_item_id', $w->id)->orderBy('id')->get()->map(fn ($e) => [$e->id, $e->event, $e->quantity, (string) $e->created_at, $e->details])->all();
        $last = WorkItemEvent::query()->where('work_item_id', $w->id)->max('id');

        $this->correct($this->cook, $w, ['status' => 'preparing', 'qty_started' => 2, 'qty_ready' => 1])->assertForbidden();
        $this->correct($this->supervisor, $w, ['status' => 'preparing', 'qty_started' => 2, 'qty_ready' => 1], 'no')->assertStatus(422);
        $this->correct($this->supervisor, $w, ['status' => 'ready', 'qty_started' => 2, 'qty_ready' => 3])->assertStatus(422);
        $stale = (int) $w->refresh()->version - 1;
        $this->correct($this->supervisor, $w, ['status' => 'preparing', 'qty_started' => 2, 'qty_ready' => 1], 'Plate went back', $stale)
            ->assertOk()->assertJsonPath('result', 'stale');

        $this->correct($this->supervisor, $w, ['status' => 'preparing', 'qty_started' => 2, 'qty_ready' => 1], 'One plate went back to the pass')
            ->assertOk()->assertJsonPath('result', 'reopened');
        $w->refresh();
        $this->assertSame(['preparing', 1.0, null], [$w->status, (float) $w->qty_ready, $w->ready_at]);
        $e = WorkItemEvent::query()->where('work_item_id', $w->id)->orderByDesc('id')->first();
        $this->assertSame(['reopened', 'ready', 'preparing', (int) $last], [$e->event, $e->from_status, $e->to_status, (int) $e->corrects_event_id]);
        $this->assertSame(2.0, (float) $e->details['before']['qty_ready']);
        $this->assertSame('One plate went back to the pass', $e->reason);
        $this->assertSame($before, WorkItemEvent::query()->where('work_item_id', $w->id)->where('id', '<=', $last)->orderBy('id')->get()->map(fn ($e) => [$e->id, $e->event, $e->quantity, (string) $e->created_at, $e->details])->all(),
            'original events are never changed or deleted');
        $this->assertTrue(StaffAuditLog::query()->where('action', 'kitchen_monitor.correct')->exists());
        $this->correct($this->supervisor, $w, ['status' => 'acknowledged', 'qty_started' => 0, 'qty_ready' => 0])->assertOk()->assertJsonPath('result', 'corrected');
        $this->assertNotNull($w->refresh()->acknowledged_at, 'acknowledgement is never undone by a correction');
    }

    public function test_a_supervisor_resolves_a_source_review(): void
    {
        $this->orders();
        $platter = $this->hotItem(404);
        $this->ack($this->cook, [$platter->id])->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9003)->update(['quantity' => 0.5]);
        $this->updateBill(5001, []);
        $this->collect();
        $this->assertTrue((bool) $platter->refresh()->needs_review);
        $this->check();
        $ex = $this->exceptions('WF_SOURCE_IDENTITY_UNCERTAIN')->firstWhere('details.work_item_id', $platter->id);
        $this->assertNotNull($ex);
        $this->correct($this->supervisor, $platter, ['status' => 'acknowledged', 'qty_started' => 0, 'qty_ready' => 0, 'resolve_review' => true], 'Half moved to table B06')
            ->assertOk();
        $this->assertFalse((bool) $platter->refresh()->needs_review);
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
        $this->assertSame($ex->id, ExceptionCase::query()->where('fingerprint', $ex->fingerprint)->sole()->id, 'the exception and its links are kept');
    }

    // ── Receipts, timing, history ────────────────────────────────────────────────────

    public function test_screen_receipts_are_stored_once_per_item_and_polling_adds_no_rows(): void
    {
        $this->orders();
        $ids = $this->work(401)->pluck('id')->merge($this->work(404)->pluck('id'))->all();
        $rows = fn () => [WorkItemEvent::query()->count(), DB::connection('mysql')->table('kitchen_work_items')->count()];
        $start = $rows();
        $versions = WorkItem::query()->whereIn('id', $ids)->pluck('version', 'id')->all();
        for ($i = 0; $i < 5; $i++) {
            $this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id, 'screen' => 1]))->assertOk();
        }
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => $ids])->assertOk()->assertJsonPath('recorded', 2);   // HOT items only
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => $ids])->assertOk()->assertJsonPath('recorded', 0);
        $this->assertSame($start, $rows(), 'no row per poll or per receipt');
        $this->assertSame($versions, WorkItem::query()->whereIn('id', $ids)->pluck('version', 'id')->all(), 'a receipt is not a staff action: versions unchanged');
        $this->assertNotNull($this->work(401)->sole()->screen_seen_at);
        $this->assertSame('pending', $this->work(401)->sole()->status, 'receiving is not acknowledging');
    }

    public function test_timings_are_recorded_separately_and_shown_in_the_history(): void
    {
        $w = $this->single(5130, 9130, 340, 440, 2);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => [$w->id]])->assertOk();
        $this->tick(40);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->tick(30);
        $this->act($this->cook, 'start', [$w])->assertOk();
        $this->tick(120);
        $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        $this->tick(60);
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $w->refresh();
        $this->assertTrue($w->eligible_at <= $w->screen_seen_at && $w->screen_seen_at < $w->acknowledged_at && $w->acknowledged_at < $w->prep_started_at
            && $w->prep_started_at < $w->first_ready_at && $w->first_ready_at < $w->ready_at, 'eligibility, receipt, acknowledgement, start, first portion, ready');
        $this->assertSame(180, (int) $w->prep_started_at->diffInSeconds($w->ready_at));

        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.history', ['station' => $this->hot->id, 'date' => Carbon::now()->format('Y-m-d')]))
            ->assertOk()->assertSee('Nasi Goreng')->assertSee('3m 00s')->assertSee('Sent (Quinos)');
    }

    public function test_preparation_overdue_needs_an_approved_threshold(): void
    {
        $w = $this->single(5131, 9131, 341, 441, 1);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->act($this->cook, 'start', [$w])->assertOk();
        $this->tick(3600);
        $this->collect();
        $this->check();
        $this->assertCount(0, $this->exceptions('WF_PREP_OVERDUE'), 'no expected preparation time is invented');

        app(KitchenSettings::class)->set($this->supervisor, 'monitor.prep_overdue_seconds', 900, $this->hot->id, 'Approved standard: 15 minutes', null);
        $this->check();
        $ex = $this->exceptions('WF_PREP_OVERDUE')->sole();
        $this->act($this->cook, 'ready', [$w])->assertOk();
        $this->check();
        $this->assertNotNull($ex->refresh()->condition_cleared_at);
    }

    public function test_station_alerts_group_by_a_rolling_window_not_the_clock_hour(): void
    {
        $d = fn (string $at, int $station = 1) => ['code' => 'WF_ACK_OVERDUE', 'details' => ['station_id' => $station, 'cluster_at' => $at]];
        $set = ['a' => $d('2026-12-20 11:58:00'), 'b' => $d('2026-12-20 12:03:00'), 'c' => $d('2026-12-20 12:40:00'), 'd' => $d('2026-12-20 12:01:00', 2)];
        StationCause::assign($set, 15, '2026-12-20 00:00:00');
        $key = fn ($k) => $set[$k]['details']['cause_key'];
        $this->assertSame($key('a'), $key('b'), 'across the hour boundary, within 15 minutes');
        $this->assertNotSame($key('a'), $key('c'));
        $this->assertNotSame($key('a'), $key('d'), 'another station');
        $narrow = ['a' => $d('2026-12-20 11:58:00'), 'b' => $d('2026-12-20 12:03:00')];
        StationCause::assign($narrow, 2, '2026-12-20 00:00:00');
        $this->assertNotSame($narrow['a']['details']['cause_key'], $narrow['b']['details']['cause_key'], 'the window is configurable');
    }

    // ── Safety ───────────────────────────────────────────────────────────────────────

    public function test_workflow_endpoints_never_query_quinos(): void
    {
        $this->orders();
        $w = $this->work(401)->sole();
        $this->ack($this->cook, [$w->id])->assertOk();
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.receipts'), ['ids' => [$w->id]])->assertOk();
        $this->act($this->cook, 'start', [$w])->assertOk();
        $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        $this->correct($this->supervisor, $w, ['status' => 'preparing', 'qty_started' => 2, 'qty_ready' => 0])->assertOk();
        $this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id, 'screen' => 1]))->assertOk();
        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.history', ['station' => $this->hot->id]))->assertOk();
        app(WorkflowChecker::class)->run($this->now());
        $this->assertSame(['mysql'], array_keys($connections), 'display polling, actions, corrections, receipts and checks use the application database only');
    }

    public function test_several_screens_on_one_account_share_the_limits_without_blocking_each_other(): void
    {
        config(['kitchen.monitor.action_per_minute' => 30]);
        RateLimiter::clear('kmp:' . $this->cook->id);
        $w = $this->single(5140, 9140, 350, 450, 100);
        $this->ack($this->cook, [$w->id])->assertOk();
        // Three screens signed in as one cook, each polling every 5 s for a minute: within the feed limit.
        for ($i = 0; $i < 36; $i++) {
            $this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id, 'screen' => 1]))->assertOk();
        }
        for ($i = 0; $i < 30; $i++) {
            $this->act($this->cook, 'ready', [$w], 1)->assertOk();
        }
        $this->act($this->cook, 'ready', [$w], 1)->assertStatus(429);
        $this->assertSame(30.0, (float) $w->refresh()->qty_ready, 'a refused request changes nothing');
        $this->actingAsStaff($this->cook)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->assertOk();   // polling has its own counter
        $this->ack($this->cook, [$this->single(5141, 9141, 351, 451, 1)->id])->assertOk();                                   // so has acknowledgement
        $colleague = $this->staffAt($this->hot, self::COOK, 'Agus');
        $this->act($colleague, 'ready', [$w], 1)->assertOk();                                                                 // and every staff member
    }

    public function test_category_names_are_collected_for_readable_rules(): void
    {
        $this->quinos()->table('tbl_categories')->insert([['id' => 1, 'code' => 'FOOD', 'name' => 'Makanan'], ['id' => 5, 'code' => 'BEV', 'name' => 'Minuman']]);
        $this->collect(3600);   // past the configuration interval: the next cycle reads configuration again
        $names = CategorySnapshot::currentNames();
        $this->assertSame('Minuman', $names[5] ?? null);
        $this->assertSame('5 · Minuman', CategorySnapshot::label(5, $names));
    }

    public function test_the_workflow_migration_refuses_to_roll_back_over_progress(): void
    {
        $w = $this->single(5150, 9150, 360, 460, 1);
        $this->ack($this->cook, [$w->id])->assertOk();
        $this->act($this->cook, 'start', [$w])->assertOk();
        try {
            $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 8, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while preparation progress exists');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertSame('preparing', $w->refresh()->status);
    }
}

