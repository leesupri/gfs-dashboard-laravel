<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ActivityEvent;
use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryEvent;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Monitor\AcknowledgementChecker;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Monitor\WorkflowChecker;
use App\Services\Kitchen\Recovery\RecoveryEvidence;
use App\Services\Kitchen\Recovery\RecoveryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 5 Recovery Management Centre (phase5-implementation.md): a recovery request covers one send,
 * one station and chosen lines; it is revalidated before authorisation and before handoff, never
 * redirected, never changes preparation or Quinos, and every step is append-only evidence with its
 * class. Physical printing stays off: the handoff is simulated and no test touches a printer.
 */
class RecoveryCentreTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private Station $bar;

    private StaffUser $supervisor;

    private StaffUser $supervisor2;

    private StaffUser $cook;

    private StaffUser $barista;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete', 'kitchen.monitor.cancel_ack'];

    private const SUPERVISOR = ['kitchen.recovery.view', 'kitchen.recovery.review', 'kitchen.recovery.authorise', 'kitchen.recovery.handoff', 'kitchen.recovery.confirm'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        $this->supervisor = $this->kitchenStaff([...self::SUPERVISOR, 'kitchen.monitor.all', 'kitchen.monitor.correct', 'kitchen.investigation.view',
            'kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.exceptions.decide'], 'Sari');
        $this->supervisor2 = $this->kitchenStaff(self::SUPERVISOR, 'Rina');
        $this->cook = $this->staffAt($this->hot, [...self::COOK, 'kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.confirm'], 'Budi');
        $this->barista = $this->staffAt($this->bar, [...self::COOK, 'kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.confirm'], 'Dewi');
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

    private function send(int $quinosKitchenOrder): SourceOrder
    {
        return SourceOrder::query()->where('quinos_kitchen_order_id', $quinosKitchenOrder)->sole();
    }

    private function work(int $quinosLine): \Illuminate\Support\Collection
    {
        return WorkItem::query()->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosLine)->value('id'))->orderBy('station_key')->get();
    }

    private function stationItem(int $quinosLine, ?Station $s = null): WorkItem
    {
        return $this->work($quinosLine)->firstWhere('station_key', ($s ?? $this->hot)->id);
    }

    private function assess(SourceOrder $o, Station $s, array $items): array
    {
        return app(RecoveryEvidence::class)->assess($o, $s->id, array_map(fn (WorkItem $w) => $w->id, $items), $this->now());
    }

    /** @param list<WorkItem> $items */
    private function request(StaffUser $u, SourceOrder $o, Station $s, array $items, array $extra = [])
    {
        $body = $extra + [
            'lines' => array_map(fn (WorkItem $w) => $w->id, $items), 'method' => 'portal_ticket', 'reason_code' => 'lost',
            'reason_text' => 'The ticket for this send never reached the pass.', 'request_id' => 'rq-' . Str::uuid(),
        ];
        $body['preview_hash'] ??= $this->assess($o, $s, $items)['hash'];

        return $this->actingAsStaff($u)->postJson(route('kitchen.recovery.store', [$o->id, $s->id]), $body);
    }

    private function act(StaffUser $u, int $attempt, string $action, array $data = [])
    {
        $data += ['version' => (int) RecoveryAttempt::query()->whereKey($attempt)->value('version'), 'request_id' => 'ac-' . Str::uuid()];

        return $this->actingAsStaff($u)->postJson(route('kitchen.recovery.act', [$attempt, $action]), $data);
    }

    private function ack(StaffUser $u, array $ids)
    {
        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => $ids, 'via' => 'item', 'request_id' => 'test-' . Str::uuid()]);
    }

    private function progress(StaffUser $u, string $action, WorkItem $w, ?float $qty = null)
    {
        $body = ['action' => $action, 'via' => 'item', 'request_id' => 'test-' . Str::uuid(), 'items' => [['id' => $w->id, 'version' => (int) $w->refresh()->version]]];
        if ($qty !== null) {
            $body['quantity'] = $qty;
        }

        return $this->actingAsStaff($u)->postJson(route('kitchen.monitor.progress'), $body);
    }

    private function void(int $salesLine, float $qty, int $bill = 5001): void
    {
        $this->quinos()->table('tbl_sales_lines')->where('id', $salesLine)->update(['voidQuantity' => $qty, 'voidReason' => 'Customer changed order', 'voidTime' => $this->now()]);
        $this->updateBill($bill, []);
        $this->collect();
    }

    /** An authorised portal ticket for 2 × Nasi Goreng (requested by the cook, authorised by the supervisor). */
    private function authorised(): RecoveryAttempt
    {
        $this->orders();
        $id = $this->request($this->cook, $this->send(301), $this->hot, [$this->stationItem(401)])->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk()->assertJsonPath('attempt.status', 'authorised');

        return RecoveryAttempt::query()->findOrFail($id);
    }

    private function handedOff(): RecoveryAttempt
    {
        $x = $this->authorised();
        $this->act($this->supervisor, $x->id, 'generate', ['width' => 80])->assertOk();
        $this->act($this->supervisor, $x->id, 'handoff')->assertOk()->assertJsonPath('attempt.status', 'handed_off');

        return $x->refresh();
    }

    private function progressSnapshot(): array
    {
        return WorkItem::query()->orderBy('id')->get(['id', 'status', 'version', 'qty_started', 'qty_ready', 'cancel_notice', 'needs_review', 'station_key'])->toArray();
    }

    // ── Lifecycle ────────────────────────────────────────────────────────────────────

    public function test_a_missing_ticket_is_recovered_through_authorisation_a_frozen_document_and_a_simulated_handoff(): void
    {
        $this->orders();
        $before = $this->progressSnapshot();
        $o = $this->send(301);
        $r = $this->request($this->cook, $o, $this->hot, [$this->stationItem(401)])->assertOk()
            ->assertJsonPath('result', 'requested')->assertJsonPath('attempt.status', 'requested')->assertJsonPath('attempt.requires_review', false);
        $id = (int) $r->json('attempt.id');
        $x = RecoveryAttempt::query()->with('lines')->findOrFail($id);
        $this->assertMatchesRegularExpression('/^RCV-\d{6}-01$/', $x->reference);
        $this->assertSame(['item', 'modifier', 'instruction'], $x->lines->pluck('role')->all(), 'the modifier line and the instruction travel with their item');
        $this->assertSame(2.0, (float) $x->lines->firstWhere('role', 'item')->quantity_sent);

        // The requester cannot authorise or hand off; a supervisor authorises.
        $this->act($this->cook, $id, 'authorise')->assertForbidden()->assertJsonPath('result', 'not_permitted');
        $this->act($this->supervisor, $id, 'generate', ['width' => 80])->assertStatus(409)->assertJsonPath('result', 'invalid_status');
        $this->act($this->supervisor, $id, 'authorise')->assertOk()->assertJsonPath('attempt.status', 'authorised');
        $x->refresh();
        $this->assertSame($x->evidence_hash, $x->authorised_hash);
        $this->assertSame($this->hot->id, (int) $x->destination_station_id, 'the copy goes to the station the send went to');
        $this->assertSame('Sari', $x->document['authorised_by']);
        $this->assertSame('Budi', $x->document['requested_by']);
        $this->assertSame(1, $x->document['copy_number']);

        $this->act($this->supervisor, $id, 'generate', ['width' => 58])->assertOk()->assertJsonPath('attempt.status', 'document_generated');
        $frozen = $x->refresh()->document;
        $this->act($this->supervisor, $id, 'handoff')->assertOk()->assertJsonPath('attempt.status', 'handed_off')->assertJsonPath('attempt.handoff_channel', 'simulated');
        $this->act($this->supervisor, $id, 'handoff')->assertStatus(409)->assertJsonPath('result', 'already_handed_off');
        $this->act($this->cook, $id, 'receipt', ['note' => 'short'])->assertStatus(422);
        $this->act($this->cook, $id, 'receipt', ['note' => 'Budi took the copy from the pass printer at HOT.'])->assertOk()->assertJsonPath('attempt.status', 'receipt_reported');
        $this->act($this->supervisor, $id, 'close', ['note' => 'Dish served, guest confirmed.'])->assertOk()->assertJsonPath('attempt.status', 'closed');

        $x->refresh();
        $this->assertSame($frozen, $x->document, 'the authorised ticket is never modified');
        $this->assertSame($this->cook->id, (int) $x->receipt_reported_by);
        $this->assertNotNull($x->receipt_reported_at);
        $this->assertSame('Budi took the copy from the pass printer at HOT.', $x->receipt_statement);

        $events = RecoveryEvent::query()->where('case_id', $x->case_id)->orderBy('id')->get();
        $this->assertSame(['case_opened', 'requested', 'authorised', 'document_generated', 'handed_off', 'receipt_reported', 'closed'], $events->pluck('event')->all());
        $this->assertSame(['decision', 'decision', 'decision', 'system_observed', 'system_observed', 'human_reported', 'decision'], $events->pluck('evidence_class')->all());
        $this->assertStringContainsString('Nothing was sent to any printer', $events->firstWhere('event', 'handed_off')->statement);
        $receipt = $events->firstWhere('event', 'receipt_reported');
        $this->assertSame([$this->cook->id, 'Budi took the copy from the pass printer at HOT.'], [(int) $receipt->actor_id, $receipt->statement]);
        $this->assertNotNull($receipt->created_at);
        $this->assertSame(6, StaffAuditLog::query()->where('action', 'like', 'kitchen_recovery.%')->count());

        $this->assertSame($before, $this->progressSnapshot(), 'recovery never changes preparation, acknowledgement or quantities');
    }

    public function test_recovery_needs_no_incident_and_a_requester_may_not_authorise_their_own_request(): void
    {
        $this->orders();
        $both = $this->kitchenStaff([...self::SUPERVISOR, 'kitchen.recovery.request'], 'Agus');
        $id = $this->request($both, $this->send(301), $this->hot, [$this->stationItem(401)])->assertOk()->json('attempt.id');
        $this->assertNull(RecoveryAttempt::query()->findOrFail($id)->exception_id, 'no exception or incident is needed to request recovery');
        $this->assertSame(0, ExceptionCase::query()->count(), 'and none is created');
        $this->act($both, $id, 'authorise')->assertForbidden()->assertJsonPath('result', 'self_authorise');
        config(['kitchen.recovery.allow_self_authorise' => true]);
        $this->act($both, $id, 'authorise')->assertOk()->assertJsonPath('attempt.status', 'authorised');
    }

    public function test_a_send_with_several_items_and_stations_is_recovered_per_station(): void
    {
        $this->orders();
        $platterHot = $this->stationItem(404, $this->hot);
        $platterBar = $this->stationItem(404, $this->bar);
        $a = $this->assess($this->send(302), $this->bar, [$platterBar]);
        $this->assertTrue($a['can_request']);
        $this->assertSame([$platterBar->id], $a['selected']);

        // A HOT work item cannot be recovered under BAR: not a line of this send at this station.
        $this->request($this->barista, $this->send(302), $this->bar, [$platterHot])->assertStatus(409)->assertJsonPath('result', 'blocked');
        $hot = $this->request($this->cook, $this->send(302), $this->hot, [$platterHot])->assertOk()->json('attempt.id');
        $bar = $this->request($this->barista, $this->send(302), $this->bar, [$platterBar])->assertOk()->json('attempt.id');
        $this->assertNotSame(RecoveryAttempt::query()->find($hot)->case_id, RecoveryAttempt::query()->find($bar)->case_id, 'one case per send and station');
        $this->act($this->supervisor, $bar, 'authorise')->assertOk();
        $this->assertSame($this->bar->id, (int) RecoveryAttempt::query()->find($bar)->destination_station_id);
        $this->assertSame('BAR', RecoveryAttempt::query()->find($bar)->document['station']['code'] ?? null);
    }

    // ── Blocks ───────────────────────────────────────────────────────────────────────

    public function test_cancelled_lines_and_unconfirmed_cancellation_notices_are_blocked(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->void(9001, 1);   // half cancelled after acknowledgement: the station must confirm
        $a = $this->assess($o, $this->hot, [$nasi->refresh()]);
        $this->assertSame('required', $nasi->cancel_notice);
        $this->assertArrayHasKey('cancel_notice_unconfirmed', $a['items'][$nasi->id]['blocks']);
        $this->assertFalse($a['can_request']);
        $this->request($this->cook, $o, $this->hot, [$nasi])->assertStatus(409)->assertJsonPath('result', 'blocked');

        $this->progress($this->cook, 'cancel_ack', $nasi)->assertOk();
        $a = $this->assess($o, $this->hot, [$nasi->refresh()]);
        $this->assertTrue($a['can_request'], 'confirmed: the remaining portion can be recovered');
        $this->assertSame([2.0, 1.0], [$a['items'][$nasi->id]['quantity_sent'], $a['items'][$nasi->id]['quantity_active']], 'original and current quantities are kept apart');

        $this->void(9001, 2);   // now fully cancelled
        $a = $this->assess($o, $this->hot, [$nasi->refresh()]);
        $this->assertArrayHasKey('cancelled', $a['items'][$nasi->id]['blocks']);
        $this->assertSame(0, RecoveryAttempt::query()->count());
    }

    public function test_uncertain_identity_and_source_conflicts_are_blocked(): void
    {
        $this->orders();
        $platter = $this->stationItem(404);
        $this->ack($this->cook, [$platter->id])->assertOk();
        $this->progress($this->cook, 'ready', $platter)->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9003)->update(['quantity' => 0.5]);   // quantity drop without a void
        $this->updateBill(5001, []);
        $this->collect();
        $this->assertTrue((bool) $platter->refresh()->needs_review);
        $a = $this->assess($this->send(302), $this->hot, [$platter]);
        $this->assertArrayHasKey('source_conflict', $a['items'][$platter->id]['blocks']);
        $this->assertFalse($a['can_request']);
    }

    public function test_stale_collection_and_inactive_stations_block_every_line_and_nothing_is_redirected(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $hash = $this->assess($o, $this->hot, [$nasi])['hash'];
        $this->tick(400);   // the collector has not succeeded for longer than the coverage limit
        $a = $this->assess($o, $this->hot, [$nasi]);
        $this->assertArrayHasKey('stale_source', $a['send_blocks']);
        $this->request($this->cook, $o, $this->hot, [$nasi], ['preview_hash' => $hash])->assertStatus(409)->assertJsonPath('result', 'blocked');

        $this->collect();
        Station::query()->whereKey($this->hot->id)->update(['status' => 'inactive']);
        $a = $this->assess($o, $this->hot, [$nasi]);
        $this->assertArrayHasKey('station_inactive', $a['send_blocks']);
        $this->assertFalse($a['can_request']);
        $this->request($this->supervisor2, $o, $this->hot, [$nasi])->assertForbidden();   // supervisors cannot request
        $lead = $this->kitchenStaff(['kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.review'], 'Lead');
        $this->request($lead, $o, $this->hot, [$nasi])->assertStatus(409)->assertJsonPath('result', 'blocked');
        $this->request($this->cook, $o, $this->hot, [$nasi])->assertForbidden();   // an inactive station has no station staff scope
        $this->assertSame(0, RecoveryAttempt::query()->count(), 'no attempt, and no copy sent to another station');
    }

    public function test_unassigned_lines_with_ambiguous_routing_cannot_be_recovered(): void
    {
        $this->printer(4, 'GRILL');
        $this->item(105, 'Sate Ayam', [4]);
        $this->collect(3600);
        $this->bill(5200, 'T20');
        $this->salesLine(9200, 5200, 105, 'Sate Ayam', 1);
        $this->kitchenOrder(320, 5200, 'GRILL');
        $this->kitchenLine(420, 320, 'Sate Ayam', 1, 'GRILL');
        $this->collect();
        $w = $this->work(420)->sole();
        $this->assertSame(WorkItem::UNASSIGNED, (int) $w->station_key);
        $a = app(RecoveryEvidence::class)->assess($this->send(320), WorkItem::UNASSIGNED, [$w->id], $this->now());
        $this->assertArrayHasKey('no_station', $a['send_blocks']);
        $this->assertArrayHasKey('ambiguous_routing', $a['items'][$w->id]['blocks']);
        $this->assertFalse($a['can_request']);
        $this->actingAsStaff($this->supervisor)->postJson(route('kitchen.recovery.store', [$this->send(320)->id, 0]), [
            'lines' => [$w->id], 'method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'Never printed anywhere.',
            'preview_hash' => $a['hash'], 'request_id' => 'rq-' . Str::uuid()])->assertForbidden();   // supervisors cannot request either
        $req = $this->kitchenStaff(['kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.review'], 'Lead');
        $this->actingAsStaff($req)->postJson(route('kitchen.recovery.store', [$this->send(320)->id, 0]), [
            'lines' => [$w->id], 'method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'Never printed anywhere.',
            'preview_hash' => $a['hash'], 'request_id' => 'rq-' . Str::uuid()])->assertStatus(409)->assertJsonPath('result', 'blocked');
    }

    // ── Review and revalidation ──────────────────────────────────────────────────────

    public function test_partial_preparation_needs_a_supervisor_review_and_the_copy_never_says_how_much_to_cook(): void
    {
        $this->orders();
        $nasi = $this->stationItem(401);
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->progress($this->cook, 'ready', $nasi, 1)->assertOk();
        $id = $this->request($this->cook, $this->send(301), $this->hot, [$nasi->refresh()])->assertOk()->assertJsonPath('attempt.requires_review', true)->json('attempt.id');
        $this->assertArrayHasKey('preparation_recorded', RecoveryAttempt::query()->find($id)->review_reasons);

        $this->act($this->supervisor, $id, 'authorise')->assertStatus(409)->assertJsonPath('result', 'review_required');
        $this->act($this->cook, $id, 'review', ['note' => 'checked'])->assertForbidden();
        $this->act($this->supervisor, $id, 'review', ['note' => 'Asked HOT: one plate is out, one still cooking.'])->assertOk()->assertJsonPath('attempt.status', 'under_review');
        $this->act($this->supervisor2, $id, 'authorise')->assertOk()->assertJsonPath('attempt.status', 'authorised');
        $doc = RecoveryAttempt::query()->find($id)->document;
        $this->assertSame([2.0, 2.0, 1.0, 1.0], [(float) $doc['items'][0]['quantity_sent'], (float) $doc['items'][0]['quantity_active'],
            (float) $doc['items'][0]['qty_started'], (float) $doc['items'][0]['qty_ready']]);
        $this->act($this->supervisor, $id, 'generate', ['width' => 80])->assertOk();
        $html = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.document', $id))->assertOk()->getContent();
        $this->assertStringContainsString('recorded: 1 started, 1 ready', $html);
        $this->assertStringContainsString('This copy does not say how many portions to cook', $html);
    }

    public function test_a_preview_is_refused_once_the_source_or_the_workflow_changed(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $hash = $this->assess($o, $this->hot, [$nasi])['hash'];
        $this->ack($this->cook, [$nasi->id])->assertOk();   // the workflow changed after the preview
        $this->request($this->cook, $o, $this->hot, [$nasi], ['preview_hash' => $hash])->assertStatus(409)->assertJsonPath('result', 'stale_preview');
        $this->request($this->cook, $o, $this->hot, [$nasi->refresh()])->assertOk();
    }

    public function test_a_source_change_before_authorisation_needs_a_refreshed_preview(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $id = $this->request($this->cook, $o, $this->hot, [$nasi])->assertOk()->json('attempt.id');
        $this->void(9001, 1);   // pending: an automatic notice, 1 of 2 still active
        $this->act($this->supervisor, $id, 'authorise')->assertStatus(409)->assertJsonPath('result', 'source_changed');
        $this->assertSame('requested', RecoveryAttempt::query()->find($id)->status);

        $this->act($this->cook, $id, 'refresh', ['preview_hash' => str_repeat('a', 64)])->assertStatus(409)->assertJsonPath('result', 'stale_preview');
        $this->act($this->cook, $id, 'refresh', ['preview_hash' => $this->assess($o, $this->hot, [$nasi->refresh()])['hash']])->assertOk()->assertJsonPath('result', 'preview_refreshed');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $doc = RecoveryAttempt::query()->find($id)->document;
        $this->assertSame([2.0, 1.0, true], [(float) $doc['items'][0]['quantity_sent'], (float) $doc['items'][0]['quantity_active'], (bool) $doc['items'][0]['partially_cancelled']]);
        $this->assertTrue(RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'preview_refreshed')->where('evidence_class', 'system_observed')->exists());
    }

    public function test_a_source_change_before_handoff_supersedes_the_attempt_without_changing_its_ticket(): void
    {
        $x = $this->authorised();
        $this->act($this->supervisor, $x->id, 'generate', ['width' => 80])->assertOk();
        $frozen = $x->refresh()->document;
        $hash = $x->authorised_hash;
        $nasi = $this->stationItem(401);
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->progress($this->cook, 'start', $nasi)->assertOk();   // preparation recorded after authorisation

        $this->act($this->supervisor, $x->id, 'handoff')->assertStatus(409)->assertJsonPath('result', 'superseded');
        $x->refresh();
        $this->assertSame(['superseded', $frozen, $hash, null], [$x->status, $x->document, $x->authorised_hash, $x->handed_off_at]);
        $ev = RecoveryEvent::query()->where('attempt_id', $x->id)->where('event', 'superseded')->sole();
        $this->assertSame('inferred', $ev->evidence_class);

        // A new request from the current evidence is not a repeat (nothing was handed off) and needs review (preparation recorded).
        $new = $this->request($this->cook, $this->send(301), $this->hot, [$nasi->refresh()])->assertOk();
        $this->assertFalse((bool) $new->json('attempt.is_repeat'));
        $this->assertTrue((bool) $new->json('attempt.requires_review'));
        $this->act($this->supervisor, $x->id, 'close', ['note' => 'Superseded by a new request.'])->assertOk();
    }

    public function test_a_source_change_between_authorisation_and_document_supersedes_too(): void
    {
        $x = $this->authorised();
        $this->void(9001, 2);
        $this->act($this->supervisor, $x->id, 'generate', ['width' => 58])->assertStatus(409)->assertJsonPath('result', 'superseded');
        $this->assertSame('superseded', $x->refresh()->status);
        $this->assertNull($x->paper_width);
    }

    // ── Duplicates, repeats and concurrency ──────────────────────────────────────────

    public function test_overlapping_requests_are_refused_and_other_lines_are_independent(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $first = $this->request($this->cook, $o, $this->hot, [$nasi])->assertOk()->json('attempt.reference');
        $this->request($this->cook, $o, $this->hot, [$nasi])->assertStatus(409)->assertJsonPath('result', 'overlapping')->assertJsonPath('details.attempts.0', $first);
        $colleague = $this->staffAt($this->hot, ['kitchen.monitor.station', 'kitchen.recovery.view', 'kitchen.recovery.request'], 'Agus');
        $this->request($colleague, $o, $this->hot, [$nasi])->assertStatus(409)->assertJsonPath('result', 'overlapping');
        $this->request($this->cook, $this->send(302), $this->hot, [$this->stationItem(404)])->assertOk();   // another send
        $this->assertSame(2, RecoveryAttempt::query()->count());

        // A rejected request frees the lines.
        $id = RecoveryAttempt::query()->where('reference', $first)->value('id');
        $this->act($this->supervisor, $id, 'reject', ['note' => 'Ticket found on the floor.'])->assertOk()->assertJsonPath('attempt.status', 'rejected');
        $this->request($colleague, $o, $this->hot, [$nasi])->assertOk()->assertJsonPath('attempt.is_repeat', false);
    }

    public function test_a_repeated_submission_creates_one_attempt(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $rid = 'rq-' . Str::uuid();
        $a = $this->request($this->cook, $o, $this->hot, [$nasi], ['request_id' => $rid])->assertOk()->json('attempt.id');
        $b = $this->request($this->cook, $o, $this->hot, [$nasi], ['request_id' => $rid])->assertOk()->json('attempt.id');
        $this->assertSame($a, $b);
        $this->assertSame(1, RecoveryAttempt::query()->count());

        $act = 'ac-' . Str::uuid();
        $v = (int) RecoveryAttempt::query()->find($a)->version;
        $this->act($this->supervisor, $a, 'authorise', ['version' => $v, 'request_id' => $act])->assertOk()->assertJsonPath('result', 'authorised');
        $this->act($this->supervisor, $a, 'authorise', ['version' => $v, 'request_id' => $act])->assertOk()->assertJsonPath('result', 'duplicate');
        $this->assertSame(1, RecoveryEvent::query()->where('attempt_id', $a)->where('event', 'authorised')->count());
    }

    public function test_concurrent_supervisor_actions_apply_once_and_the_second_is_told_who_acted(): void
    {
        $this->orders();
        $id = $this->request($this->cook, $this->send(301), $this->hot, [$this->stationItem(401)])->assertOk()->json('attempt.id');
        $seen = (int) RecoveryAttempt::query()->find($id)->version;
        $this->act($this->supervisor, $id, 'authorise', ['version' => $seen])->assertOk();
        $this->act($this->supervisor2, $id, 'reject', ['version' => $seen, 'note' => 'Ticket found.'])->assertStatus(409)
            ->assertJsonPath('result', 'stale')->assertJsonPath('details.status', 'authorised');
        $this->assertStringContainsString('by Sari', $this->act($this->supervisor2, $id, 'authorise', ['version' => $seen])->json('message'));
        $this->assertSame(1, RecoveryEvent::query()->where('attempt_id', $id)->whereIn('event', ['authorised', 'rejected'])->count());
    }

    public function test_a_repeat_needs_a_new_reason_review_and_explicit_authorisation(): void
    {
        $x = $this->handedOff();
        $this->collect(121);   // past the two-minute cooldown (Phase 5A; IntegrationAcceptanceTest covers the cooldown itself)
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $this->request($this->cook, $o, $this->hot, [$nasi])->assertStatus(409)->assertJsonPath('result', 'repeat_requires_confirmation')
            ->assertJsonPath('details.attempts.0', $x->reference);
        $this->request($this->cook, $o, $this->hot, [$nasi], ['repeat' => 1])->assertStatus(422)->assertJsonPath('result', 'repeat_reason');
        $r = $this->request($this->cook, $o, $this->hot, [$nasi], ['repeat' => 1, 'reason_text' => 'The first copy jammed in the printer and tore.', 'reason_code' => 'printer_fault'])
            ->assertOk()->assertJsonPath('attempt.is_repeat', true)->assertJsonPath('attempt.requires_review', true);
        $id = (int) $r->json('attempt.id');
        $this->assertMatchesRegularExpression('/-02$/', $r->json('attempt.reference'));
        $this->assertSame($x->id, (int) RecoveryAttempt::query()->find($id)->repeat_of_id);

        $this->act($this->supervisor, $id, 'review', ['note' => 'HOT confirms the first copy is unreadable.'])->assertOk();
        $this->act($this->supervisor2, $id, 'authorise')->assertStatus(422)->assertJsonPath('result', 'repeat_requires_confirmation');
        $this->act($this->supervisor2, $id, 'authorise', ['confirm_repeat' => 1])->assertOk();
        $doc = RecoveryAttempt::query()->find($id)->document;
        $this->assertSame([2, true], [$doc['copy_number'], (bool) $doc['is_repeat']]);
        $this->assertSame('handed_off', $x->refresh()->status, 'the earlier attempt keeps its own record');
    }

    // ── Quinos reprint, outcome and exceptions ───────────────────────────────────────

    public function test_a_quinos_reprint_is_released_to_staff_and_linked_to_observed_quinos_activity(): void
    {
        $this->orders();
        $id = $this->request($this->cook, $this->send(301), $this->hot, [$this->stationItem(401)], ['method' => 'quinos_reprint'])->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'generate', ['width' => 80])->assertStatus(409)->assertJsonPath('result', 'invalid_status');
        $this->act($this->supervisor, $id, 'handoff')->assertStatus(422);
        $this->act($this->supervisor, $id, 'handoff', ['note' => 'Rina presses Reprint at POS-1.'])->assertOk()
            ->assertJsonPath('attempt.status', 'handed_off')->assertJsonPath('attempt.handoff_channel', 'quinos_pos');
        $ev = RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'released_for_quinos_reprint')->sole();
        $this->assertSame('human_reported', $ev->evidence_class);

        $this->bill(5009, 'Other');
        $this->activity(70001, 'Reprint order 1 Nasi Goreng', 5009, 'POS-2');
        $this->activity(70002, 'Reprint order 2 Nasi Goreng', 5001, 'POS-1');
        $this->collect();
        $other = ActivityEvent::query()->where('quinos_activity_log_id', 70001)->sole();
        $mine = ActivityEvent::query()->where('quinos_activity_log_id', 70002)->sole();
        $this->assertSame('reprint_order', $mine->event_type);
        $this->act($this->supervisor, $id, 'link_activity', ['activity_event_id' => $other->id])->assertStatus(422);
        $this->act($this->supervisor, $id, 'link_activity', ['activity_event_id' => $mine->id])->assertOk()->assertJsonPath('result', 'quinos_activity_linked');
        $linked = RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'quinos_activity_linked')->sole();
        $this->assertSame('system_observed', $linked->evidence_class);
        $this->assertStringContainsString('not that paper came out', $linked->statement);
        $this->assertSame('handed_off', RecoveryAttempt::query()->find($id)->status, 'Quinos activity is not a receipt confirmation');
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.document', $id))->assertNotFound();
    }

    public function test_an_unconfirmed_handoff_becomes_outcome_unknown_and_can_still_be_confirmed(): void
    {
        $x = $this->handedOff();
        $this->tick(300);
        $this->assertSame(0, app(RecoveryService::class)->expireHandoffs($this->now()));
        $this->tick(301);
        $this->assertSame(1, app(RecoveryService::class)->expireHandoffs($this->now()));
        $this->assertSame(0, app(RecoveryService::class)->expireHandoffs($this->now()), 'once');
        $x->refresh();
        $this->assertSame('outcome_unknown', $x->status);
        $ev = RecoveryEvent::query()->where('attempt_id', $x->id)->where('event', 'outcome_unknown')->sole();
        $this->assertSame(['inferred', 'system', null], [$ev->evidence_class, $ev->actor_type, $ev->actor_id]);
        $this->collect();
        $this->act($this->cook, $x->id, 'receipt', ['note' => 'Found the copy on the HOT rail at 12:20.'])->assertOk()->assertJsonPath('attempt.status', 'receipt_reported');

        // kitchen:check runs the same expiry.
        $y = $this->request($this->cook, $this->send(302), $this->hot, [$this->stationItem(404)])->json('attempt.id');
        $this->act($this->supervisor, $y, 'authorise')->assertOk();
        $this->act($this->supervisor, $y, 'generate', ['width' => 80])->assertOk();
        $this->act($this->supervisor, $y, 'handoff')->assertOk();
        $this->tick(700);
        Artisan::call('kitchen:check');
        $this->assertSame('outcome_unknown', RecoveryAttempt::query()->find($y)->status);
    }

    public function test_an_exception_is_resolved_as_recovered_only_after_a_real_handoff_a_receipt_and_a_supervisor_confirmation(): void
    {
        $this->bill(6001);
        $this->salesLine(9601, 6001, 101, 'Nasi Goreng');
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run($this->now());
        $ex = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('quinos_sales_id', 6001)->sole();
        $ex = app(ExceptionWorkflow::class)->transition($ex->id, (int) $ex->version, 'investigating', $this->supervisor);

        try {
            app(ExceptionWorkflow::class)->transition($ex->id, (int) $ex->version, 'resolved', $this->supervisor, 'Reprinted', 'recovered');
            $this->fail('"recovered" needs a handed-off recovery attempt');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('resolution_code', $e->errors());
        }

        $this->orders();
        $this->updateBill(5001, []);   // the collector reads the bill's sales lines again (Mixed Platter linked)
        $this->collect();
        // A portal ticket with a simulated handoff never counts, even with a receipt statement.
        $sim = $this->request($this->cook, $this->send(301), $this->hot, [$this->stationItem(401)], ['exception_id' => $ex->id])->assertOk()->json('attempt.id');
        $this->request($this->cook, $this->send(302), $this->hot, [$this->stationItem(404)], ['exception_id' => 999999])->assertStatus(422);
        $this->act($this->supervisor, $sim, 'resolve_exception', ['note' => 'Recovered.', 'exception_version' => $ex->version, 'confirm_recovered' => 1])
            ->assertStatus(409)->assertJsonPath('result', 'not_recovered');
        $this->act($this->supervisor, $sim, 'authorise')->assertOk();
        $this->act($this->supervisor, $sim, 'generate', ['width' => 80])->assertOk();
        $this->act($this->supervisor, $sim, 'handoff')->assertOk()->assertJsonPath('attempt.handoff_channel', 'simulated');
        $this->act($this->cook, $sim, 'receipt', ['note' => 'Budi says a copy is at the pass.'])->assertOk();
        $this->assertSame('investigating', $ex->refresh()->status, 'authorising, generating, handing off or a receipt never resolves an exception');
        $this->act($this->supervisor, $sim, 'resolve_exception', ['note' => 'Recovered.', 'exception_version' => $ex->version, 'confirm_recovered' => 1])
            ->assertStatus(409)->assertJsonPath('result', 'not_recovered')->assertJsonFragment(['message' => 'A simulated handoff never counts as a recovery: nothing was sent to a printer.']);

        // The preferred method: a Quinos reprint released at the POS, a staff receipt, then the supervisor's confirmation.
        $id = $this->request($this->cook, $this->send(302), $this->hot, [$this->stationItem(404)], ['exception_id' => $ex->id, 'method' => 'quinos_reprint'])->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'handoff', ['note' => 'Sari presses Reprint at POS-1.'])->assertOk()->assertJsonPath('attempt.handoff_channel', 'quinos_pos');
        $this->act($this->supervisor, $id, 'resolve_exception', ['note' => 'Recovered.', 'exception_version' => $ex->version, 'confirm_recovered' => 1])
            ->assertStatus(409)->assertJsonPath('result', 'not_recovered');   // no receipt reported yet
        $this->act($this->cook, $id, 'receipt', ['note' => 'Budi took the Quinos reprint at the HOT printer.'])->assertOk();
        try {
            app(ExceptionWorkflow::class)->transition($ex->id, (int) $ex->refresh()->version, 'resolved', $this->supervisor, 'Reprinted', 'recovered');
            $this->fail('"recovered" needs the supervisor confirmation recorded from the Recovery Centre');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('resolution_code', $e->errors());
        }
        $this->act($this->supervisor, $id, 'resolve_exception', ['note' => 'Recovered.', 'exception_version' => $ex->version])->assertStatus(422)->assertJsonPath('result', 'confirmation_required');
        $this->act($this->supervisor2, $id, 'resolve_exception', ['note' => 'Recovered.', 'exception_version' => $ex->version, 'confirm_recovered' => 1])->assertForbidden();   // no exceptions.decide
        $this->act($this->supervisor, $id, 'resolve_exception', ['note' => 'Recovered.', 'exception_version' => $ex->version + 5, 'confirm_recovered' => 1])->assertStatus(409)->assertJsonPath('result', 'stale');
        $this->assertFalse(RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'operational_recovery_confirmed')->exists(), 'a failed resolution leaves no confirmation behind');
        // Phase 6E.4B.1: a staff observation recorded while the attempt page was open stops the closure until it is reviewed,
        // and a request without the marker (a page from before the feature) is refused too. Nothing is left behind.
        $observer = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work'], 'Observer');
        $obs = app(\App\Services\Kitchen\Exceptions\StaffObservations::class)->record($observer, 6001, ['kind' => 'already_served'], 'so-rc-6001', 'exception', $ex, $this->now())['observation'];
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery.attempt', $id))->assertOk()
            ->assertSee('name="reports_seen" value="' . $obs->id . '"', false)->assertSee('Review them on ' . $ex->reference);
        foreach ([['reports_seen' => $obs->id - 1], []] as $marker) {
            $this->act($this->supervisor, $id, 'resolve_exception', $marker + ['note' => 'Recovered.', 'exception_version' => $ex->version, 'confirm_recovered' => 1])
                ->assertStatus(422)->assertJsonPath('result', 'invalid')->assertSee('observation', false);
        }
        $this->assertSame('investigating', $ex->refresh()->status);
        $this->assertFalse(RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'operational_recovery_confirmed')->exists(), 'a refused resolution leaves no confirmation behind');
        $this->act($this->supervisor, $id, 'resolve_exception', ['note' => 'Reprint taken to HOT; platter served at 12:20.', 'exception_version' => $ex->version, 'confirm_recovered' => 1,
            'reports_seen' => $obs->id])
            ->assertOk()->assertJsonPath('result', 'exception_resolved');
        $ex->refresh();
        $this->assertSame(['resolved', 'recovered'], [$ex->status, $ex->resolution_code]);
        $this->assertStringContainsString(RecoveryAttempt::query()->find($id)->reference, (string) $ex->resolution_note);
        $events = RecoveryEvent::query()->where('attempt_id', $id)->whereIn('event', ['operational_recovery_confirmed', 'exception_resolved'])->orderBy('id')->get();
        $this->assertSame([['operational_recovery_confirmed', 'human_reported'], ['exception_resolved', 'decision']], $events->map(fn ($e) => [$e->event, $e->evidence_class])->all());
        $this->assertSame($this->supervisor->id, (int) $events[0]->actor_id);
        $this->assertSame('receipt_reported', RecoveryAttempt::query()->find($id)->status, 'the recovery status stays separate from the exception');
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->assertSee(RecoveryAttempt::query()->find($id)->reference);

        // A browser print dialog handoff (physical printing on) can qualify too, once staff report the receipt.
        $dialog = new RecoveryAttempt(['exception_id' => $ex->id, 'handoff_channel' => 'browser_dialog']);
        $dialog->handed_off_at = $this->now();
        $this->assertNotNull(RecoveryService::recoveredBlocker($dialog));
        $dialog->receipt_reported_at = $this->now();
        $this->assertNull(RecoveryService::recoveredBlocker($dialog));
    }

    public function test_recovery_defaults_prefer_the_quinos_reprint_and_keep_safeguards(): void
    {
        $this->orders();
        $this->assertSame('quinos_reprint', array_key_first(RecoveryService::METHODS));
        $page = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.show', [$this->send(301)->id, $this->hot->id, 'lines' => [$this->stationItem(401)->id]]))->assertOk();
        $page->assertSee('<option value="quinos_reprint" selected>', false)->assertSee('Quinos native reprint at the POS (preferred)');
        $this->assertFalse(config('kitchen.recovery.allow_self_authorise'));
        $this->assertFalse(config('kitchen.recovery.physical_printing'));
        $this->assertSame(10, config('kitchen.recovery.outcome_unknown_after_minutes'), 'default; KITCHEN_RECOVERY_OUTCOME_UNKNOWN_MINUTES overrides it');

        // The threshold is read at run time.
        config(['kitchen.recovery.outcome_unknown_after_minutes' => 3]);
        $id = $this->request($this->cook, $this->send(301), $this->hot, [$this->stationItem(401)])->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'generate', ['width' => 58])->assertOk();
        $this->act($this->supervisor, $id, 'handoff')->assertOk();
        $this->tick(170);
        $this->assertSame(0, app(RecoveryService::class)->expireHandoffs($this->now()));
        $this->tick(20);
        $this->assertSame(1, app(RecoveryService::class)->expireHandoffs($this->now()));
        $this->assertStringContainsString('within 3 minutes', RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'outcome_unknown')->value('statement'));
    }

    // ── Permissions and scope ────────────────────────────────────────────────────────

    public function test_every_recovery_page_and_action_enforces_permissions_and_station_scope(): void
    {
        $x = $this->authorised();
        $o = $this->send(301);
        $nobody = $this->kitchenStaff(['kitchen.monitor.station'], 'Nobody');
        $viewer = $this->kitchenStaff(['kitchen.recovery.view'], 'Viewer');
        $pages = [route('kitchen.recovery'), route('kitchen.recovery.show', [$o->id, $this->hot->id]),
            route('kitchen.recovery.preview', [$o->id, $this->hot->id, 'lines' => [$this->stationItem(401)->id]]),
            route('kitchen.recovery.attempt', $x->id), route('kitchen.recovery.document', $x->id)];
        foreach ($pages as $url) {
            $this->actingAsStaff($nobody)->get($url)->assertForbidden();
            $this->actingAsStaff($viewer)->get($url)->assertOk();
        }
        $this->request($nobody, $o, $this->hot, [$this->stationItem(404)])->assertForbidden();
        $this->request($viewer, $o, $this->hot, [$this->stationItem(404)])->assertForbidden();
        foreach (['review', 'reject', 'refresh', 'authorise', 'generate', 'handoff', 'outcome_unknown', 'receipt', 'close', 'link_activity', 'resolve_exception'] as $action) {
            $this->act($nobody, $x->id, $action, ['note' => 'Trying it anyway.', 'width' => 80])->assertForbidden();
            $this->act($viewer, $x->id, $action, ['note' => 'Trying it anyway.', 'width' => 80, 'preview_hash' => str_repeat('a', 64)])->assertForbidden();
        }
        $this->act($this->supervisor, $x->id, 'delete')->assertNotFound();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery.show', [$o->id, $this->bar->id]))->assertNotFound();   // no BAR line on this send

        // Station scope: BAR staff cannot request or confirm at HOT, even by direct request.
        $this->request($this->barista, $this->send(302), $this->hot, [$this->stationItem(404)])->assertForbidden()->assertJsonPath('result', 'out_of_scope');
        $this->act($this->supervisor, $x->id, 'generate', ['width' => 80])->assertOk();
        $this->act($this->supervisor, $x->id, 'handoff')->assertOk();
        $this->act($this->barista, $x->id, 'receipt', ['note' => 'I saw it come out somewhere.'])->assertForbidden()->assertJsonPath('result', 'out_of_scope');
        $this->assertSame('handed_off', $x->refresh()->status);
        $this->assertGreaterThan(0, $x->version);
    }

    public function test_search_finds_sends_by_bill_table_order_station_invoice_and_reference(): void
    {
        $x = $this->authorised();
        SourceOrder::query()->whereKey($this->send(301)->id)->update(['quinos_invoice_id' => 777]);   // as collected once the bill is invoiced
        $u = $this->supervisor;
        foreach ([['bill' => 5001], ['table' => 'B05'], ['order_no' => 11], ['station' => $this->hot->id], ['reference' => $x->reference], ['invoice' => 777]] as $q) {
            $this->actingAsStaff($u)->get(route('kitchen.recovery', $q))->assertOk()->assertSee('Balkon B05')->assertSee('HOT');
        }
        $this->actingAsStaff($u)->get(route('kitchen.recovery', ['bill' => 4242]))->assertOk()->assertSee('No collected kitchen send matches');
        $this->actingAsStaff($u)->get(route('kitchen.recovery'))->assertOk()->assertSee($x->reference)->assertSee('Physical printing is disabled');
    }

    // ── Pages, documents and safety ──────────────────────────────────────────────────

    public function test_the_pages_show_original_and_current_evidence_and_the_attempt_history(): void
    {
        $x = $this->handedOff();
        $o = $this->send(301);
        $show = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.show', [$o->id, $this->hot->id, 'lines' => [$this->stationItem(401)->id]]))->assertOk();
        $show->assertSee('Nasi Goreng')->assertSee('Tanpa Bawang')->assertSee('Extra Telur')->assertSee('Tidak pedas')->assertSee($x->reference)
            ->assertSee('Balkon B05')->assertSee('None — not needed to request a recovery');
        $attempt = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.attempt', $x->id))->assertOk();
        $attempt->assertSee($x->reference)->assertSee('Simulated handoff')->assertSee('Observed by the system')->assertSee('Staff decision');
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee($x->reference);
    }

    public function test_thermal_documents_repeat_the_duplicate_warning_on_every_page_at_both_widths(): void
    {
        config(['kitchen.recovery.items_per_page' => 4]);
        $this->bill(5300, 'Teras Belakang T12');
        $this->kitchenOrder(330, 5300, 'KITCHEN', ['tableName' => 'Teras Belakang T12', 'orderNo' => 31]);
        $long = 'Nasi Goreng Kampung Spesial dengan Telur Mata Sapi, Sate Ayam dan Kerupuk Udang Ekstra Pedas';
        foreach (range(1, 9) as $i) {
            $this->salesLine(9300 + $i, 5300, 101, $i === 1 ? $long : "Mie Goreng Jawa {$i}", $i === 2 ? 120 : 1, $i === 9 ? ['remark' => 'Jangan terlalu asin, tolong dipisah piringnya'] : []);
            $this->kitchenLine(430 + $i, 330, $i === 1 ? $long : "Mie Goreng Jawa {$i}", $i === 2 ? 120 : 1, 'KITCHEN',
                $i === 1 ? ['modifiers' => 'Tanpa Bawang, Tanpa MSG, Kecap Dipisah, Sambal Terasi'] : []);
        }
        $this->kitchenLine(440, 330, 'Jangan terlalu asin, tolong dipisah piringnya', 1);
        $this->collect();
        $o = $this->send(330);
        $items = WorkItem::query()->where('source_order_id', $o->id)->get();
        $top = $items->filter(fn ($w) => $this->assess($o, $this->hot, [])['items'][$w->id] ?? null)->values();
        $this->assertCount(9, $top, 'the instruction follows the last item');
        $id = $this->request($this->cook, $o, $this->hot, $top->all())->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $ref = RecoveryAttempt::query()->find($id)->reference;

        foreach ([58, 80] as $mm) {
            $html = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.document', [$id, 'width' => $mm]))->assertOk()->getContent();
            $this->assertStringContainsString("size: {$mm}mm auto", $html);
            $this->assertSame(3, substr_count($html, '<section class="page"'), 'nine items at four per page');
            $this->assertSame(3, substr_count($html, '<div class="big">REPRINT / DUPLICATE</div><div>NOT A NEW ORDER</div>'), 'the warning on every page');
            $this->assertSame([3, 3], [substr_count($html, '<div class="ref">' . $ref . '</div>'), substr_count($html, '<br>' . $ref . ' · ')], 'the reference at the top and foot of every page');
            $this->assertStringContainsString('Tanpa MSG', $html);
            $this->assertStringContainsString('120 x Mie Goreng Jawa 2', $html);
            $this->assertStringContainsString(e($long), $html);
            $this->assertStringContainsString('Jangan terlalu asin', $html);
            $this->assertStringNotContainsString('window.print', $html, 'physical printing is off: no print button');
            $this->assertStringNotContainsString('PREVIEW · NOT AUTHORISED', $html);
        }
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.document', [$id, 'width' => 76]))->assertNotFound();
        $preview = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.preview', [$o->id, $this->hot->id, 'lines' => [$top[0]->id], 'width' => 58]))->assertOk()->getContent();
        $this->assertStringContainsString('PREVIEW · NOT AUTHORISED', $preview);
        $this->assertStringContainsString('REPRINT / DUPLICATE', $preview);
        $this->assertStringNotContainsString('window.print', $preview);
    }

    public function test_physical_printing_is_a_separate_flag_and_the_dialog_is_not_proof_of_paper(): void
    {
        config(['kitchen.recovery.physical_printing' => true]);
        $x = $this->authorised();
        $this->act($this->supervisor, $x->id, 'generate', ['width' => 80])->assertOk();
        $this->assertStringNotContainsString('window.print', $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery.document', $x->id))->getContent(),
            'nothing can be printed before the recorded handoff');
        $this->act($this->supervisor, $x->id, 'handoff')->assertOk()->assertJsonPath('attempt.handoff_channel', 'browser_dialog');
        $this->assertStringContainsString('window.print', $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery.document', $x->id))->getContent());
        $this->assertSame('handed_off', $x->refresh()->status, 'not "receipt reported": a completed dialog is not evidence that paper came out');
        $this->assertStringContainsString('not evidence that paper came out', RecoveryEvent::query()->where('attempt_id', $x->id)->where('event', 'handed_off')->value('statement'));
    }

    public function test_recovery_pages_and_actions_never_query_quinos(): void
    {
        $this->orders();
        $o = $this->send(301);
        $nasi = $this->stationItem(401);
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery', ['bill' => 5001]))->assertOk();
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.show', [$o->id, $this->hot->id, 'lines' => [$nasi->id]]))->assertOk();
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.preview', [$o->id, $this->hot->id, 'lines' => [$nasi->id]]))->assertOk();
        $id = $this->request($this->cook, $o, $this->hot, [$nasi])->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'review', ['note' => 'Checked with HOT.'])->assertOk();
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'generate', ['width' => 58])->assertOk();
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.document', $id))->assertOk();
        $this->act($this->supervisor, $id, 'handoff')->assertOk();
        $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.attempt', $id))->assertOk();
        $this->act($this->cook, $id, 'outcome_unknown')->assertOk();
        $this->act($this->cook, $id, 'receipt', ['note' => 'Budi has the copy at HOT.'])->assertOk();
        $this->act($this->supervisor, $id, 'close', ['note' => 'Done and served.'])->assertOk();
        app(RecoveryService::class)->expireHandoffs($this->now());
        $this->assertSame(['mysql'], array_keys($connections), 'every recovery page and action uses the application database only');
    }

    public function test_the_recovery_migration_refuses_to_roll_back_over_recovery_records(): void
    {
        $x = $this->authorised();
        try {
            $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 7, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while recovery records exist');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertSame('authorised', $x->refresh()->status);
        foreach (['kitchen_recovery_cases', 'kitchen_recovery_attempts', 'kitchen_recovery_attempt_lines', 'kitchen_recovery_events'] as $t) {
            $this->assertLessThanOrEqual(64, strlen($t));
        }
    }

    // ── Phase 4 refinements ──────────────────────────────────────────────────────────

    public function test_workflow_findings_that_need_current_quinos_evidence_are_suspended_during_an_outage(): void
    {
        $this->orders();
        $nasi = $this->stationItem(401);
        $this->ack($this->cook, [$nasi->id])->assertOk();
        $this->progress($this->cook, 'start', $nasi)->assertOk();
        $this->void(9001, 1);
        $this->assertSame('required', $nasi->refresh()->cancel_notice);
        $first = $this->check();
        $this->assertSame('current', $first['source_evidence']);
        $void = ExceptionCase::query()->where('code', 'TXN_VOID_AFTER_SEND')->sole();
        $this->assertTrue(ExceptionFinding::query()->where('exception_id', $void->id)->where('finding_code', 'EVIDENCE_BASIS')->where('source_kind', 'quinos_snapshot')->exists());

        // Collector outage: Quinos restores the line, but the portal cannot know that yet.
        $this->quinos()->table('tbl_sales_lines')->where('id', 9001)->update(['voidQuantity' => 0]);
        $this->tick(1200);
        $out = $this->check();
        $this->assertSame('stale', $out['source_evidence']);
        $this->assertContains('TXN_VOID_AFTER_SEND', $out['suspended']);
        $this->assertNull($void->refresh()->condition_cleared_at, 'not cleared without current evidence');
        $notice = ExceptionCase::query()->where('code', 'WF_CANCEL_NOTICE_UNACKNOWLEDGED')->sole();   // local evidence: still evaluated
        $this->assertTrue(ExceptionFinding::query()->where('exception_id', $notice->id)->where('finding_code', 'EVIDENCE_BASIS')->where('source_kind', 'portal_record')->exists());
        $nasi->refresh();
        $this->assertSame(['required', 2.0], [$nasi->cancel_notice, (float) $nasi->qty_started], 'the observed notice and the recorded progress are kept');
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $void->id))->assertOk()->assertSee('Provisional');
    }

    public function test_preparation_tracking_is_set_per_station_from_the_settings_page(): void
    {
        $settings = $this->kitchenStaff(['kitchen.monitor.configure', 'kitchen.monitor.all'], 'Config');
        $this->actingAsStaff($settings)->get(route('kitchen.monitor.settings'))->assertOk()->assertSee('Acknowledgement only')->assertSee('Full preparation workflow')->assertSee('Observation only');
        app(KitchenSettings::class)->set($settings, 'monitor.track_preparation', 0, $this->bar->id, 'Bar works from tickets', null);
        $this->orders();   // work created after the change follows it (Phase 5A: the mode is stored per item)
        $feed = fn (Station $s, StaffUser $u) => collect($this->actingAsStaff($u)->getJson(route('kitchen.monitor.feed', ['station' => $s->id]))->assertOk()->json('cards'))
            ->flatMap(fn ($c) => $c['items'])->first();
        $this->assertFalse($feed($this->bar, $this->barista)['progress']['tracking']);
        $this->assertTrue($feed($this->hot, $this->cook)['progress']['tracking']);
        $this->assertSame(0, (int) app(KitchenSettings::class)->get('monitor.prep_overdue_seconds', $this->hot->id), 'preparation standards stay unset');
    }

    private function check(): array
    {
        $now = $this->now();
        app(AcknowledgementChecker::class)->run($now);

        return app(WorkflowChecker::class)->run($now);
    }
}
