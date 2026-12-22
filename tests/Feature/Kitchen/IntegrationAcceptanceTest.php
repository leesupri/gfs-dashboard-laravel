<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\RecoveryAttempt;
use App\Models\Kitchen\RecoveryCase;
use App\Models\Kitchen\SourceLine;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\Kitchen\WorkItem;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use App\Services\Kitchen\Investigation\OrderSearch;
use App\Services\Kitchen\Monitor\KitchenSettings;
use App\Services\Kitchen\Recovery\RecoveryEvidence;
use App\Services\Kitchen\Recovery\RecoveryService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 5A end-to-end acceptance (phase5a-integration-acceptance.md, sections 3 and 4): the original
 * missing-paper-ticket investigation, scenario by scenario (A-H), and the recovery duplicate rules.
 *
 * Throughout: paper is never "printed" (Not observable); a bill without kitchen records stays searchable
 * and investigable from its sales snapshot; nothing manufactures kitchen work from sales lines; recovery
 * is refused whenever the source evidence is insufficient.
 */
class IntegrationAcceptanceTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private Station $hot;

    private StaffUser $supervisor;

    private StaffUser $supervisor2;

    private StaffUser $cook;

    private const COOK = ['kitchen.monitor.station', 'kitchen.monitor.acknowledge', 'kitchen.monitor.prepare', 'kitchen.monitor.complete',
        'kitchen.monitor.cancel_ack', 'kitchen.recovery.view', 'kitchen.recovery.request', 'kitchen.recovery.confirm'];

    private const SUPERVISOR = ['kitchen.recovery.view', 'kitchen.recovery.review', 'kitchen.recovery.authorise', 'kitchen.recovery.handoff',
        'kitchen.recovery.confirm', 'kitchen.monitor.all', 'kitchen.investigation.view', 'kitchen.exceptions.view', 'kitchen.exceptions.work',
        'kitchen.exceptions.decide', 'kitchen.incidents.create'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        // POS-1 prints paper to KITCHEN (printer slot 1) and to CASHIER (slot 2, a paper-only printer).
        $this->quinos()->table('tbl_stations')->where('id', 1)->update(['printer2_id' => 3]);
        $this->collect();
        $this->hot = Station::query()->create(['code' => 'HOT', 'name' => 'Hot kitchen', 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => $this->now()]);
        StationPrinter::query()->create(['station_id' => $this->hot->id, 'quinos_printer_id' => 1, 'quinos_printer_name' => 'KITCHEN', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => $this->now(), 'created_by' => 1]);
        $this->collect();
        $this->supervisor = $this->kitchenStaff(self::SUPERVISOR, 'Sari');
        $this->supervisor2 = $this->kitchenStaff(self::SUPERVISOR, 'Rina');
        $this->cook = $this->kitchenStaff(self::COOK, 'Budi');
        StationStaff::query()->create(['station_id' => $this->hot->id, 'staff_user_id' => $this->cook->id, 'active' => true, 'assigned_by' => 1]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────

    private function now(): string
    {
        return Carbon::now()->format('Y-m-d H:i:s');
    }

    private function report(int $salesId): array
    {
        return app(OrderInvestigation::class)->build($salesId);
    }

    private function findings(int $salesId): \Illuminate\Support\Collection
    {
        return collect($this->report($salesId)['findings']);
    }

    private function routingRow(int $salesId, int $salesLine): array
    {
        return collect($this->report($salesId)['routing'])->first(fn ($r) => (int) $r['line']->quinos_sales_line_id === $salesLine);
    }

    /** A sent order: bill, one sales line of Nasi Goreng (KDS-routed), its kitchen order and kitchen line. */
    private function sent(int $bill, string $table, int $salesLine, int $order, int $kitchenLine, float $qty = 2): void
    {
        $this->bill($bill, $table, ['invoice_id' => $bill + 100000]);
        $this->salesLine($salesLine, $bill, 101, 'Nasi Goreng', $qty);
        $this->kitchenOrder($order, $bill, 'KITCHEN', ['tableName' => $table]);
        $this->kitchenLine($kitchenLine, $order, 'Nasi Goreng', $qty);
        $this->collect();
    }

    private function send(int $quinosKitchenOrder): SourceOrder
    {
        return SourceOrder::query()->where('quinos_kitchen_order_id', $quinosKitchenOrder)->sole();
    }

    private function workItem(int $quinosKitchenLine): WorkItem
    {
        return WorkItem::query()->where('station_key', $this->hot->id)
            ->where('source_line_id', SourceLine::query()->where('quinos_kitchen_order_line_id', $quinosKitchenLine)->value('id'))->sole();
    }

    private function assess(int $order, int $line): array
    {
        return app(RecoveryEvidence::class)->assess($this->send($order), $this->hot->id, [$this->workItem($line)->id], $this->now());
    }

    private function request(int $order, int $line, array $extra = [])
    {
        $w = $this->workItem($line);
        $body = $extra + ['lines' => [$w->id], 'method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'The ticket never reached the pass.',
            'request_id' => 'rq-' . Str::uuid()];
        $body['preview_hash'] ??= $this->assess($order, $line)['hash'];

        return $this->actingAsStaff($this->cook)->postJson(route('kitchen.recovery.store', [$this->send($order)->id, $this->hot->id]), $body);
    }

    private function act(StaffUser $u, int $attempt, string $action, array $data = [])
    {
        $data += ['version' => (int) RecoveryAttempt::query()->whereKey($attempt)->value('version'), 'request_id' => 'ac-' . Str::uuid()];

        return $this->actingAsStaff($u)->postJson(route('kitchen.recovery.act', [$attempt, $action]), $data);
    }

    private function handedOff(int $order, int $line): RecoveryAttempt
    {
        $id = $this->request($order, $line)->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'generate', ['width' => 80])->assertOk();
        $this->act($this->supervisor, $id, 'handoff')->assertOk()->assertJsonPath('attempt.status', 'handed_off');

        return RecoveryAttempt::query()->findOrFail($id);
    }

    private function pastGrace(): void
    {
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
    }

    private function assertPaperNotObservable(int $salesId): void
    {
        $paper = $this->findings($salesId)->firstWhere('rule', 'PAPER_NOT_OBSERVABLE@1');
        $this->assertNotNull($paper, 'every investigated bill states that paper printing is not observable');
        $this->assertSame('unavailable', $paper['class']);
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', $salesId))->assertOk()->assertSee('Not observable')
            ->assertDontSee('Paper ticket: printed')->assertDontSee('printed successfully');
    }

    // ── Section 3: the missing-paper-ticket investigation ────────────────────────────

    public function test_a_paper_printer_with_a_kitchen_display_record(): void
    {
        $this->sent(5001, 'Balkon B05', 9001, 301, 401);
        $row = $this->routingRow(5001, 9001);
        $this->assertStringContainsString('KITCHEN', $row['expected_kds']);
        $this->assertStringContainsString('KITCHEN', $row['expected_paper']);
        $this->assertSame('unavailable', $row['paper']['class'], 'the paper ticket is never confirmed by the kitchen record');
        $this->assertNotNull($this->findings(5001)->first(fn ($f) => str_contains($f['summary'], 'kitchen display record written')));
        $this->assertPaperNotObservable(5001);

        $this->assertSame('pending', $this->workItem(401)->status);
        $this->assertTrue($this->assess(301, 401)['can_request'], 'a missing paper ticket for a recorded send can be recovered');
    }

    public function test_b_a_paper_only_order_stays_searchable_and_investigable_without_kitchen_records(): void
    {
        $this->bill(5002, 'Teras T07', ['invoice_id' => 105002]);
        $this->salesLine(9002, 5002, 104, 'Air Mineral', 3);   // CASHIER: a paper printer, no Kitchen Display
        $this->collect();
        $this->pastGrace();
        app(IntegrityChecker::class)->run($this->now());

        // Searchable through the sales snapshot alone: by bill, invoice, table and item.
        $search = fn (array $f) => collect(app(OrderSearch::class)->search($f + ['from' => '2026-12-20', 'to' => '2026-12-20'])['results']->items())->pluck('sales_id')->all();
        $this->assertSame([5002], $search(['ref_type' => 'sales_id', 'ref' => '5002']));
        $this->assertSame([5002], $search(['ref_type' => 'invoice', 'ref' => '105002']));
        $this->assertContains(5002, $search(['table' => 'Teras T07']));
        $this->assertContains(5002, $search(['item' => 'Air Mineral']));

        // Investigable: items and expected routing at send time, paper "Not observable", no kitchen record expected.
        $report = $this->report(5002);
        $this->assertSame([], collect($report['kitchen_orders'] ?? [])->all());
        $row = $this->routingRow(5002, 9002);
        $this->assertContains($row['expected_kds'], ['', '—', 'None'], 'no Kitchen Display route');
        $this->assertStringContainsString('CASHIER', $row['expected_paper']);
        $this->assertPaperNotObservable(5002);
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5002))->assertOk()->assertSee('Air Mineral')->assertSee('Teras T07');

        // Nothing is manufactured: no exception, no send, no work item, no recovery.
        $this->assertSame(0, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count());
        $this->assertSame(0, SourceOrder::query()->count());
        $this->assertSame(0, WorkItem::query()->count());
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery', ['bill' => 5002]))->assertOk()->assertSee('No collected kitchen send matches');

        // A paper-only complaint is recorded as an incident against the bill, never as kitchen work.
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.incidents.store'), ['category' => 'paper_ticket_missing',
            'incident_from' => '2026-12-20 11:50', 'incident_to' => '2026-12-20 12:00', 'bill_ref' => '5002', 'item_ref' => 'Air Mineral',
            'description' => 'Cashier says the Air Mineral ticket never printed.'])->assertSessionHasNoErrors();
        $this->assertSame(1, ExceptionCase::query()->where('origin', 'manual')->count());
        $this->assertSame([0, 0], [WorkItem::query()->count(), RecoveryCase::query()->count()]);
    }

    public function test_c_an_expected_kitchen_record_that_is_missing_is_an_exception_not_kitchen_work(): void
    {
        $this->bill(5003, 'Hall A3');
        $this->salesLine(9003, 5003, 101, 'Nasi Goreng', 1);   // routed to the KITCHEN display, but no kitchen record arrives
        $this->collect();
        $this->pastGrace();
        app(IntegrityChecker::class)->run($this->now());

        $ex = ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole();
        $this->assertSame(5003, (int) $ex->quinos_sales_id);
        $this->assertStringNotContainsStringIgnoringCase('unsent', $ex->title);
        $this->assertNotNull($this->findings(5003)->first(fn ($f) => $f['class'] === 'inferred' && str_contains($f['summary'], 'expected kitchen record not observed')));
        $this->assertPaperNotObservable(5003);
        $this->assertSame([0, 0], [WorkItem::query()->count(), SourceOrder::query()->count()], 'no kitchen work is created from a sales line');
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery', ['bill' => 5003]))->assertOk()->assertSee('No collected kitchen send matches');
    }

    public function test_d_a_kitchen_record_with_a_paper_ticket_reported_missing_is_recovered_under_supervision(): void
    {
        $this->sent(5004, 'Balkon B02', 9004, 304, 404);
        $this->actingAsStaff($this->cook)->post(route('kitchen.incidents.store'), ['category' => 'paper_ticket_missing',
            'incident_from' => '2026-12-20 11:50', 'incident_to' => '2026-12-20 12:00', 'bill_ref' => '5004', 'station' => 'KITCHEN',
            'description' => 'HOT never got the paper ticket for B02.'])->assertForbidden();   // reporting needs kitchen.incidents.create
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.incidents.store'), ['category' => 'paper_ticket_missing',
            'incident_from' => '2026-12-20 11:50', 'incident_to' => '2026-12-20 12:00', 'bill_ref' => '5004', 'station' => 'KITCHEN',
            'description' => 'HOT never got the paper ticket for B02.'])->assertSessionHasNoErrors();
        $incident = ExceptionCase::query()->where('origin', 'manual')->sole();
        $this->assertPaperNotObservable(5004);

        // Quinos reprint first (preferred), released by staff, then a staff receipt and a supervisor confirmation.
        $id = $this->request(304, 404, ['method' => 'quinos_reprint', 'exception_id' => $incident->id])->assertOk()->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'handoff', ['note' => 'Rina presses Reprint at POS-1 now.'])->assertOk()->assertJsonPath('attempt.handoff_channel', 'quinos_pos');
        $this->assertSame('open', $incident->refresh()->status, 'a release never resolves the incident');
        $this->act($this->cook, $id, 'receipt', ['note' => 'The reprint arrived on the HOT rail at 12:14.'])->assertOk();
        $resolve = fn () => $this->act($this->supervisor, $id, 'resolve_exception', ['exception_version' => (int) $incident->refresh()->version,
            'note' => 'Reprinted and made.', 'confirm_recovered' => 1]);
        $resolve()->assertStatus(422);   // an open incident is investigated before it is resolved
        $this->assertFalse(\App\Models\Kitchen\RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'operational_recovery_confirmed')->exists(),
            'a refused resolution leaves no confirmation behind');
        app(\App\Services\Kitchen\Exceptions\ExceptionWorkflow::class)->transition($incident->id, (int) $incident->version, 'investigating', $this->supervisor);
        $resolve()->assertOk()->assertJsonPath('result', 'exception_resolved');
        $this->assertSame(['resolved', 'recovered'], [$incident->refresh()->status, $incident->resolution_code]);
        $this->assertSame('pending', $this->workItem(404)->status, 'recovery never changes preparation');
    }

    public function test_e_an_acknowledged_or_preparing_order_is_recoverable_only_with_the_right_review(): void
    {
        $this->sent(5005, 'Hall A5', 9005, 305, 405);
        $w = $this->workItem(405);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$w->id], 'via' => 'item', 'request_id' => 'a-' . Str::uuid()])->assertOk();
        $a = $this->assess(305, 405);
        $this->assertTrue($a['can_request']);
        $this->assertFalse($a['requires_review'], 'acknowledged only: nothing recorded as made yet');
        $this->assertNotNull($a['items'][$w->id]['acknowledged'], 'the preview shows who acknowledged it');

        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.progress'), ['action' => 'start', 'via' => 'item', 'request_id' => 's-' . Str::uuid(),
            'items' => [['id' => $w->id, 'version' => (int) $w->refresh()->version]], 'quantity' => 1])->assertOk();
        $a = $this->assess(305, 405);
        $this->assertArrayHasKey('preparation_recorded', $a['review_reasons'], 'preparing: a supervisor checks with the station first');
        $id = $this->request(305, 405)->assertOk()->assertJsonPath('attempt.requires_review', true)->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertStatus(409)->assertJsonPath('result', 'review_required');
    }

    public function test_f_a_partially_cancelled_order_waits_for_the_station_then_shows_sent_and_active(): void
    {
        $this->sent(5006, 'Hall A6', 9006, 306, 406, 2);
        $w = $this->workItem(406);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$w->id], 'via' => 'item', 'request_id' => 'a-' . Str::uuid()])->assertOk();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9006)->update(['voidQuantity' => 1, 'voidReason' => 'Guest changed order', 'voidTime' => $this->now()]);
        $this->updateBill(5006, []);
        $this->collect();
        $this->assertArrayHasKey('cancel_notice_unconfirmed', $this->assess(306, 406)['items'][$w->id]['blocks']);
        $this->request(306, 406)->assertStatus(409)->assertJsonPath('result', 'blocked');

        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.progress'), ['action' => 'cancel_ack', 'via' => 'item', 'request_id' => 'c-' . Str::uuid(),
            'items' => [['id' => $w->id, 'version' => (int) $w->refresh()->version]]])->assertOk();
        $a = $this->assess(306, 406);
        $this->assertTrue($a['can_request']);
        $this->assertSame([2.0, 1.0], [$a['items'][$w->id]['quantity_sent'], $a['items'][$w->id]['quantity_active']]);
        $this->assertNotNull($this->findings(5006)->first(fn ($f) => str_contains(strtolower($f['summary']), 'void')), 'the cancellation is in the investigation');
    }

    public function test_g_transferred_merged_and_uncertain_bills(): void
    {
        // Full transfer: identity is certain, recovery is allowed and keeps the bill at send and now apart.
        $this->sent(5007, 'Hall A7', 9007, 307, 407);
        $this->bill(5008, 'Hall B8');
        $this->collect();
        $this->quinos()->table('tbl_sales_lines')->where('id', 9007)->update(['sales_id' => 5008, 'arRemark' => 'TRNS FROM Hall A7 by Reza']);
        $this->updateBill(5007, ['closed' => 1]);
        $this->updateBill(5008, []);
        $this->collect();
        $a = $this->assess(307, 407);
        $this->assertTrue($a['can_request'], json_encode($a['items'][$this->workItem(407)->id]['blocks']));
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5007))->assertOk()->assertSee('5008');

        // Merge: lines move to the target bill; the link stays certain.
        $this->sent(5009, 'Hall A9', 9009, 309, 409);
        $this->sent(5010, 'Hall A10', 9010, 310, 410);
        $this->quinos()->table('tbl_sales_lines')->where('id', 9010)->update(['sales_id' => 5009]);
        $this->updateBill(5010, ['closed' => 1]);
        $this->updateBill(5009, []);
        $this->collect();
        $this->assertTrue($this->assess(310, 410)['can_request']);

        // A kitchen record linked only by the same-table fallback (no recorded transfer) is uncertain: refused.
        $this->bill(5011, 'VIP 1');
        $this->bill(5012, 'VIP 1');
        $this->kitchenOrder(311, 5011, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(411, 311, 'Nasi Goreng');
        $this->salesLine(9012, 5012, 101, 'Nasi Goreng');
        $this->collect();
        $a = $this->assess(311, 411);
        $this->assertArrayHasKey('uncertain_link', $a['items'][$this->workItem(411)->id]['blocks']);
        $this->assertFalse($a['can_request']);
    }

    public function test_h_a_collector_outage_blocks_recovery_and_leaves_findings_outside_coverage(): void
    {
        $this->sent(5013, 'Hall A13', 9013, 313, 413);
        $hash = $this->assess(313, 413)['hash'];
        $this->tick(400);   // no successful collection for longer than the coverage limit
        $a = $this->assess(313, 413);
        $this->assertArrayHasKey('stale_source', $a['send_blocks']);
        $this->request(313, 413, ['preview_hash' => $hash])->assertStatus(409)->assertJsonPath('result', 'blocked');
        $this->assertSame(0, RecoveryAttempt::query()->count());

        // A bill the collector never saw is "outside coverage", never "missing".
        $this->assertNull(app(OrderInvestigation::class)->build(7777));
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 7777))->assertOk()->assertSee('Outside coverage');

        // Collection resumes: recovery is possible again with a fresh preview.
        $this->collect();
        $this->assertTrue($this->assess(313, 413)['can_request']);
    }

    // ── Section 4: recovery duplicate protection ─────────────────────────────────────

    public function test_the_two_minute_cooldown_applies_to_overlapping_copies_and_an_override_is_explicit_and_audited(): void
    {
        $this->sent(5020, 'Hall C1', 9020, 320, 420);
        $first = $this->handedOff(320, 420);
        $repeat = ['repeat' => 1, 'reason_text' => 'The first copy never reached the pass either.'];

        // Inside two minutes of the last copy: refused, with the time left, whatever the request says.
        $this->collect(30);
        $r = $this->request(320, 420)->assertStatus(409)->assertJsonPath('result', 'cooldown');
        $this->assertGreaterThan(0, $r->json('details.retry_after_seconds'));
        $this->assertLessThanOrEqual(90, $r->json('details.retry_after_seconds'));
        $this->request(320, 420, $repeat)->assertStatus(409)->assertJsonPath('result', 'cooldown');
        // A cook cannot override it.
        $this->request(320, 420, $repeat + ['override_cooldown' => 1, 'override_reason' => 'Guest waiting at the table'])->assertStatus(403)->assertJsonPath('result', 'not_permitted');
        $this->assertSame(1, RecoveryAttempt::query()->count(), 'no attempt is created inside the cooldown');

        // A supervisor holding the override permission may request it sooner: explicitly, with a reason, audited.
        $lead = $this->kitchenStaff([...self::SUPERVISOR, 'kitchen.recovery.request', 'kitchen.recovery.override'], 'Dewi');
        $body = fn (array $extra) => $extra + $repeat + ['lines' => [$this->workItem(420)->id], 'method' => 'portal_ticket', 'reason_code' => 'lost',
            'request_id' => 'rq-' . Str::uuid(), 'preview_hash' => $this->assess(320, 420)['hash']];
        $store = fn (array $extra) => $this->actingAsStaff($lead)->postJson(route('kitchen.recovery.store', [$this->send(320)->id, $this->hot->id]), $body($extra));
        $store([])->assertStatus(409)->assertJsonPath('result', 'cooldown');
        $store(['override_cooldown' => 1, 'override_reason' => 'short'])->assertStatus(422)->assertJsonPath('result', 'override_reason');
        $id = $store(['override_cooldown' => 1, 'override_reason' => 'Guest leaving in five minutes; the pass confirms no ticket.'])->assertOk()
            ->assertJsonPath('attempt.is_repeat', true)->assertJsonPath('attempt.requires_review', true)->json('attempt.id');
        $x = RecoveryAttempt::query()->findOrFail($id);
        $this->assertArrayHasKey('cooldown_override', $x->review_reasons);
        $this->assertSame(1, \App\Models\Kitchen\RecoveryEvent::query()->where('attempt_id', $id)->where('event', 'cooldown_overridden')->where('actor_id', $lead->id)->count());
        // MariaDB harness invariant (Phase 5A final verification): one attempt event per version step, also for an override.
        $this->assertSame(\App\Models\Kitchen\RecoveryEvent::query()->where('attempt_id', $id)->count(), (int) \App\Models\Kitchen\RecoveryAttempt::query()->whereKey($id)->value('version'));
        $this->assertSame(1, \App\Models\StaffAuditLog::query()->where('action', 'kitchen_recovery.cooldown_override')->where('actor_staff_user_id', $lead->id)->count());
        // Supervisor authorisation is kept: never by the person who overrode, and only after review and repeat confirmation.
        $this->act($this->supervisor2, $id, 'authorise', ['confirm_repeat' => 1])->assertStatus(409)->assertJsonPath('result', 'review_required');
        $this->act($this->supervisor, $id, 'review', ['note' => 'Pass confirms the ticket is missing.'])->assertOk();
        $this->act($lead, $id, 'authorise', ['confirm_repeat' => 1])->assertForbidden()->assertJsonPath('result', 'self_authorise');
        $this->act($this->supervisor2, $id, 'authorise', ['confirm_repeat' => 1])->assertOk()->assertJsonPath('attempt.status', 'authorised');

        // After the cooldown a copy is still a repeat that needs explicit confirmation, however much time has passed.
        $this->sent(5023, 'Hall C4', 9026, 323, 426);
        $other = $this->handedOff(323, 426);
        foreach ([121, 3600] as $wait) {
            $this->collect($wait);
            $this->request(323, 426)->assertStatus(409)->assertJsonPath('result', 'repeat_requires_confirmation')->assertJsonPath('details.attempts.0', $other->reference);
        }
        // No automatic retry: a second handoff of the same attempt is refused.
        $this->act($this->supervisor, $other->id, 'handoff')->assertStatus(409);
        $this->assertSame(3, RecoveryAttempt::query()->count(), 'every attempt was an explicit request');

        // Even the first copy needs a supervisor: the requester cannot authorise it.
        $own = $this->kitchenStaff([...self::COOK, 'kitchen.recovery.authorise'], 'Agus');
        StationStaff::query()->create(['station_id' => $this->hot->id, 'staff_user_id' => $own->id, 'active' => true, 'assigned_by' => 1]);
        $this->sent(5021, 'Hall C2', 9021, 321, 421);
        $w = $this->workItem(421);
        $id = $this->actingAsStaff($own)->postJson(route('kitchen.recovery.store', [$this->send(321)->id, $this->hot->id]), ['lines' => [$w->id],
            'method' => 'portal_ticket', 'reason_code' => 'lost', 'reason_text' => 'The ticket never reached the pass.', 'request_id' => 'rq-' . Str::uuid(),
            'preview_hash' => $this->assess(321, 421)['hash']])->assertOk()->json('attempt.id');
        $this->act($own, $id, 'authorise')->assertForbidden()->assertJsonPath('result', 'self_authorise');
    }

    public function test_overlapping_line_selections_are_refused_while_an_attempt_is_open(): void
    {
        $this->bill(5022, 'Hall C3');
        $this->salesLine(9022, 5022, 101, 'Nasi Goreng', 1);
        $this->salesLine(9023, 5022, 101, 'Nasi Goreng Pedas', 1);
        $this->kitchenOrder(322, 5022);
        $this->kitchenLine(422, 322, 'Nasi Goreng', 1);
        $this->kitchenLine(423, 322, 'Nasi Goreng Pedas', 1);
        $this->collect();
        [$a, $b] = [$this->workItem(422), $this->workItem(423)];
        $o = $this->send(322);
        $both = app(RecoveryEvidence::class)->assess($o, $this->hot->id, [$a->id, $b->id], $this->now());
        $this->request(322, 422)->assertOk();
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.recovery.store', [$o->id, $this->hot->id]), ['lines' => [$a->id, $b->id], 'method' => 'portal_ticket',
            'reason_code' => 'lost', 'reason_text' => 'Both tickets missing.', 'request_id' => 'rq-' . Str::uuid(), 'preview_hash' => $both['hash']])
            ->assertStatus(409)->assertJsonPath('result', 'overlapping');
        $this->request(322, 423)->assertOk();   // a line not in an open attempt is independent
        $this->assertSame(2, RecoveryAttempt::query()->count());
    }

    public function test_a_previous_copy_with_an_unknown_outcome_makes_the_next_one_a_supervised_repeat(): void
    {
        $this->sent(5024, 'Hall C5', 9024, 324, 424);
        $first = $this->handedOff(324, 424);
        $this->tick(601);
        $this->assertSame(1, app(RecoveryService::class)->expireHandoffs($this->now()));
        $this->assertSame('outcome_unknown', $first->refresh()->status);
        $this->collect();

        $this->request(324, 424)->assertStatus(409)->assertJsonPath('result', 'repeat_requires_confirmation');
        $id = $this->request(324, 424, ['repeat' => 1, 'reason_text' => 'Nobody saw the first copy; the station still has no ticket.'])
            ->assertOk()->assertJsonPath('attempt.is_repeat', true)->assertJsonPath('attempt.requires_review', true)->json('attempt.id');
        $this->assertArrayHasKey('repeat', RecoveryAttempt::query()->find($id)->review_reasons);
        $this->act($this->supervisor, $id, 'authorise')->assertStatus(409)->assertJsonPath('result', 'review_required');
        $this->act($this->supervisor, $id, 'review', ['note' => 'HOT confirms no copy arrived.'])->assertOk();
        $this->act($this->supervisor2, $id, 'authorise')->assertStatus(422)->assertJsonPath('result', 'repeat_requires_confirmation');
        $this->act($this->supervisor2, $id, 'authorise', ['confirm_repeat' => 1])->assertOk()->assertJsonPath('attempt.status', 'authorised');
        $this->assertSame(2, (int) RecoveryAttempt::query()->find($id)->document['copy_number']);
    }

    public function test_simulated_handoffs_never_qualify_as_physical_recovery(): void
    {
        $this->assertFalse((bool) config('kitchen.recovery.physical_printing'));
        $this->sent(5025, 'Hall C6', 9025, 325, 425);
        $x = $this->handedOff(325, 425);
        $this->assertSame('simulated', $x->handoff_channel);
        $this->act($this->cook, $x->id, 'receipt', ['note' => 'Someone said a copy arrived at HOT.'])->assertOk();
        $x->refresh()->forceFill(['exception_id' => 1]);   // as if linked to an exception: still not a recovery
        $this->assertStringContainsString('simulated handoff never counts', (string) RecoveryService::recoveredBlocker($x));
        $html = $this->actingAsStaff($this->cook)->get(route('kitchen.recovery.attempt', $x->id))->assertOk()->getContent();
        $this->assertStringNotContainsStringIgnoringCase('printed successfully', $html);
    }

    public function test_a_recovery_request_locks_the_send_row_first_and_never_locks_a_case_row_that_does_not_exist(): void
    {
        // Regression for the MariaDB deadlock of 2026-12-22. SQLite ignores FOR UPDATE, so this grammar writes each lock as a
        // comment: the order of locks becomes visible in the query log. The MariaDB harness remains the behavioural test.
        $conn = DB::connection((string) config('kitchen.app_connection'));
        $conn->setQueryGrammar(new class($conn) extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value)
            {
                return is_string($value) ? $value : ($value ? '/*FOR UPDATE*/' : '/*SHARED*/');
            }
        });
        $this->bill(5031, 'Hall D2');
        $this->salesLine(9031, 5031, 101, 'Nasi Goreng', 1);
        $this->salesLine(9032, 5031, 101, 'Nasi Goreng Pedas', 1);
        $this->kitchenOrder(331, 5031);
        $this->kitchenLine(431, 331, 'Nasi Goreng', 1);
        $this->kitchenLine(432, 331, 'Nasi Goreng Pedas', 1);
        $this->collect();
        $this->assess(331, 431);
        $this->assess(331, 432);

        foreach (['first request: the case does not exist yet' => 431, 'second request: the case exists' => 432] as $label => $line) {
            $log = [];
            $listen = true;
            DB::listen(function ($q) use (&$log, &$listen) {
                if ($listen) {
                    $log[] = $q->sql;
                }
            });
            \Illuminate\Support\Facades\Event::listen(TransactionBeginning::class, function () use (&$log, &$listen) {
                if ($listen) {
                    $log[] = 'BEGIN';
                }
            });
            $this->request(331, $line)->assertOk();
            $listen = false;

            $firstRecovery = collect($log)->search(fn ($q) => str_contains($q, 'kitchen_recovery_'));
            $this->assertNotFalse($firstRecovery, $label);
            $begin = collect($log)->take($firstRecovery)->keys()->filter(fn ($k) => $log[$k] === 'BEGIN')->last();
            $this->assertNotNull($begin, $label . ': the request runs in a transaction');
            $this->assertMatchesRegularExpression('/^select "id" from "kitchen_source_orders" where "kitchen_source_orders"."id" = \? limit 1 ?\/\*FOR UPDATE\*\/$/',
                $log[$begin + 1], $label . ': the first statement locks the send row');

            $caseLocks = collect($log)->keys()->filter(fn ($k) => str_contains($log[$k], 'from "kitchen_recovery_cases"') && str_contains($log[$k], 'FOR UPDATE'));
            $this->assertNotEmpty($caseLocks, $label);
            foreach ($caseLocks as $k) {
                $this->assertMatchesRegularExpression('/where "kitchen_recovery_cases"."id" = \? limit 1/', $log[$k], $label . ': a case row is locked only by its id');
            }
            $insert = collect($log)->search(fn ($q) => str_starts_with($q, 'insert into "kitchen_recovery_cases"'));
            if ($line === 431) {
                $this->assertNotFalse($insert);
                $this->assertGreaterThan($insert, $caseLocks->first(), $label . ': no locking read before the case row exists (a gap lock)');
            } else {
                $this->assertFalse($insert, $label . ': the existing case is reused');
            }
        }
        $this->assertSame(1, RecoveryCase::query()->count());
        $this->assertSame(2, RecoveryAttempt::query()->count());
    }

    public function test_i_a_kitchen_record_that_quinos_removed_unexpectedly_needs_a_supervisor_review_before_a_copy(): void
    {
        $this->sent(5034, 'Hall D5', 9035, 335, 435);
        $before = $this->assess(335, 435);
        $this->assertSame([], $before['review_reasons']);

        // Someone clears the kitchen order in Quinos: it was not bumped and is younger than 7 days, so cleanup does not explain it.
        $this->quinos()->table('tbl_kitchen_order_lines')->where('kitchen_order_id', 335)->delete();
        $this->quinos()->table('tbl_kitchen_orders')->where('id', 335)->delete();
        $this->collect(1000);
        $this->assertSame(['removed', false], [SourceLine::query()->where('quinos_kitchen_order_line_id', 435)->value('presence'),
            (bool) SourceLine::query()->where('quinos_kitchen_order_line_id', 435)->value('removal_expected')]);
        $this->pastGrace();
        app(IntegrityChecker::class)->run($this->now());
        $this->assertSame(1, ExceptionCase::query()->where('code', 'TXN_SOURCE_REMOVED_UNEXPECTEDLY')->count());

        // The local copy stays investigable; paper is still not observable.
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5034))->assertOk()->assertSee('Nasi Goreng');
        $this->assertPaperNotObservable(5034);

        // Recovery is not refused (the sale is still active), but the removal is shown and a supervisor must review it first.
        $after = $this->assess(335, 435);
        $this->assertTrue($after['can_request']);
        $this->assertArrayHasKey('source_removed', $after['review_reasons']);
        $this->assertNotSame($before['hash'], $after['hash'], 'a preview taken before the removal is stale');
        $this->request(335, 435, ['preview_hash' => $before['hash']])->assertStatus(409)->assertJsonPath('result', 'stale_preview');
        $id = $this->request(335, 435)->assertOk()->assertJsonPath('attempt.requires_review', true)->json('attempt.id');
        $this->act($this->supervisor, $id, 'authorise')->assertStatus(409)->assertJsonPath('result', 'review_required');
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery.attempt', $id))->assertOk()->assertSee('no longer holds this kitchen record');
    }

    // ── Section 5: workflow mode per work item (Phase 5A refinement) ─────────────────────

    public function test_each_work_item_keeps_the_workflow_mode_it_was_created_with(): void
    {
        $lead = $this->kitchenStaff(['kitchen.monitor.all', 'kitchen.monitor.correct', 'kitchen.monitor.configure'], 'Lead');
        $progress = fn (StaffUser $u, string $action, WorkItem $w) => $this->actingAsStaff($u)->postJson(route('kitchen.monitor.progress'),
            ['action' => $action, 'via' => 'item', 'request_id' => 'pa-' . Str::uuid(), 'items' => [['id' => $w->id, 'version' => (int) $w->refresh()->version]]]);
        $this->sent(5032, 'Hall D3', 9033, 333, 433, 1);
        $this->sent(5033, 'Hall D4', 9034, 334, 434, 1);
        [$started, $waiting] = [$this->workItem(433), $this->workItem(434)];
        $this->assertSame(['preparation', 'configured_at_creation'], [$started->workflow_mode, $started->workflow_mode_basis]);
        $progress($this->cook, 'ack_start', $started)->assertOk()->assertJsonPath('results.0.result', 'acknowledged_started');

        app(KitchenSettings::class)->set($lead, 'monitor.track_preparation', 0, $this->hot->id, 'HOT works from paper tickets only', null);

        // Existing work keeps its workflow: the started item is still finished by the station, without a supervisor.
        $progress($this->cook, 'ready', $started)->assertOk()->assertJsonPath('results.0.result', 'ready');
        $this->assertSame(['ready', 1.0], [$started->refresh()->status, (float) $started->qty_ready]);
        // ... and so is work created before the switch that had not started yet.
        $progress($this->cook, 'ack_start', $waiting)->assertOk()->assertJsonPath('results.0.result', 'acknowledged_started');

        // New work follows the new setting: acknowledgement is its last step, and it is never Ready.
        $this->sent(5035, 'Hall D6', 9036, 336, 436, 1);
        $new = $this->workItem(436);
        $this->assertSame(['acknowledgement', 'configured_at_creation'], [$new->workflow_mode, $new->workflow_mode_basis]);
        $this->actingAsStaff($this->cook)->postJson(route('kitchen.monitor.acknowledge'), ['ids' => [$new->id], 'via' => 'item', 'request_id' => 'ak-' . Str::uuid()])->assertOk();
        $progress($this->cook, 'ready', $new)->assertOk()->assertJsonPath('results.0.result', 'not_tracking');
        $this->assertSame(['acknowledged', null], [$new->refresh()->status, $new->ready_at]);

        // The board shows each item's own mode, and labels work kept from before the change.
        $items = collect($this->actingAsStaff($lead)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->assertOk()->json('cards'))->flatMap(fn ($c) => $c['items'])->keyBy('work_item_id');
        $this->assertSame(['preparation', true, 'acknowledgement'], [$items[$waiting->id]['progress']['workflow']['mode'], $items[$waiting->id]['progress']['tracking'],
            $items[$waiting->id]['progress']['workflow']['station_now']]);
        $this->assertSame([false, 'acknowledgement'], [$items[$new->id]['progress']['tracking'], $items[$new->id]['progress']['workflow']['mode']]);
    }

    public function test_work_without_a_recorded_mode_is_labelled_and_follows_the_current_setting(): void
    {
        $this->sent(5036, 'Hall D7', 9037, 337, 437, 1);
        $legacy = $this->workItem(437);
        $legacy->forceFill(['workflow_mode' => null, 'workflow_mode_basis' => null])->save();   // as an item created before Phase 5A
        $item = fn () => collect($this->actingAsStaff($this->supervisor)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->assertOk()->json('cards'))
            ->flatMap(fn ($c) => $c['items'])->firstWhere('work_item_id', $legacy->id);
        $this->assertSame(['preparation', false, null], [$item()['progress']['workflow']['mode'], $item()['progress']['workflow']['recorded'], $item()['progress']['workflow']['basis']]);
        app(KitchenSettings::class)->set($this->kitchenStaff(['kitchen.monitor.configure'], 'Cfg'), 'monitor.track_preparation', 0, $this->hot->id, 'Tickets only', null);
        $this->assertSame(['acknowledgement', false], [$item()['progress']['workflow']['mode'], $item()['progress']['workflow']['recorded']]);
        $this->assertNull($legacy->refresh()->workflow_mode, 'a missing mode is never filled in by inference');
    }

    // ── Recovery entry points on the Live Monitor and the station history (Phase 5A refinement) ──

    public function test_monitor_cards_and_station_history_show_recovery_state_and_link_only_to_the_recovery_centre(): void
    {
        $this->sent(5040, 'Hall E1', 9040, 340, 440);
        $w = $this->workItem(440);
        $card = fn (StaffUser $u) => collect($this->actingAsStaff($u)->getJson(route('kitchen.monitor.feed', ['station' => $this->hot->id]))->assertOk()->json('cards'))
            ->first(fn ($c) => collect($c['items'])->contains('work_item_id', $w->id));
        $show = route('kitchen.recovery.show', [$this->send(340)->id, $this->hot->id]);

        // Before any attempt: a link to this send's Recovery Centre page, no state.
        $this->assertSame([$show, null], [$card($this->cook)['links']['recovery'], $card($this->cook)['recovery']]);
        // A display-only account (no recovery permission) gets neither.
        $display = $this->kitchenStaff(['kitchen.monitor.station'], 'Screen HOT');
        StationStaff::query()->create(['station_id' => $this->hot->id, 'staff_user_id' => $display->id, 'active' => true, 'assigned_by' => 1]);
        $this->assertSame([null, null], [$card($display)['links']['recovery'], $card($display)['recovery']]);

        // Pending request, then handed off, then outcome unknown: the card follows the attempt.
        $id = $this->request(340, 440)->assertOk()->json('attempt.id');
        $this->assertSame(['pending' => 1], $card($this->cook)['recovery']['counts']);
        $this->assertTrue($card($this->cook)['recovery']['attention']);
        $this->assertSame(route('kitchen.recovery.attempt', $id), $card($this->cook)['recovery']['latest']['url']);
        $this->act($this->supervisor, $id, 'authorise')->assertOk();
        $this->act($this->supervisor, $id, 'generate', ['width' => 80])->assertOk();
        $this->act($this->supervisor, $id, 'handoff')->assertOk();
        $this->assertSame(['handed_off' => 1], $card($this->cook)['recovery']['counts']);
        $this->tick(601);
        app(RecoveryService::class)->expireHandoffs($this->now());
        $this->collect();
        $this->assertSame(['outcome_unknown' => 1], $card($this->supervisor)['recovery']['counts']);
        // A confirmed recovery is shown as such (the confirmation event is what counts, not the status).
        \App\Models\Kitchen\RecoveryEvent::query()->create(['case_id' => RecoveryAttempt::query()->find($id)->case_id, 'attempt_id' => $id, 'event' => 'operational_recovery_confirmed',
            'actor_type' => 'staff', 'actor_id' => $this->supervisor->id, 'evidence_class' => 'human_report', 'created_at' => $this->now()]);
        $this->assertSame(['confirmed' => 1], $card($this->supervisor)['recovery']['counts']);
        $this->assertFalse($card($this->supervisor)['recovery']['attention']);

        // Station history: the attempt and the link, and a filter for items with a recovery attempt.
        $date = $w->eligible_at->format('Y-m-d');
        $this->actingAsStaff($this->cook)->get(route('kitchen.monitor.history', ['station' => $this->hot->id, 'date' => $date, 'status' => 'recovery']))->assertOk()
            ->assertSee(RecoveryAttempt::query()->find($id)->reference)->assertSee('recovery confirmed')->assertSee($show, false);
        // Without the recovery permission: no column, and the filter is refused.
        $this->actingAsStaff($display)->get(route('kitchen.monitor.history', ['station' => $this->hot->id, 'date' => $date, 'status' => 'all']))->assertOk()
            ->assertDontSee('Recovery Centre')->assertDontSee(RecoveryAttempt::query()->find($id)->reference);
        $this->actingAsStaff($display)->get(route('kitchen.monitor.history', ['station' => $this->hot->id, 'date' => $date, 'status' => 'recovery']))->assertForbidden();

        // No shortcut: the monitor exposes no recovery action; requests still go through RecoveryService (station scope, authorisation).
        $this->assertStringNotContainsString('/recovery/attempts/', (string) json_encode($card($display)));
        $this->assertSame(1, RecoveryAttempt::query()->count());
    }

    public function test_the_acceptance_flows_never_open_a_quinos_connection(): void
    {
        $this->sent(5030, 'Hall D1', 9030, 330, 430);
        $used = [];
        DB::listen(function ($q) use (&$used) {
            $used[$q->connectionName] = true;
        });
        $this->report(5030);
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5030))->assertOk();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.recovery', ['bill' => 5030]))->assertOk();
        $this->handedOff(330, 430);
        $this->assertSame(['mysql'], array_keys($used));
    }
}
