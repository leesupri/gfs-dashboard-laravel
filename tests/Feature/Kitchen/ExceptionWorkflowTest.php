<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionNote;
use App\Models\Kitchen\LineLink;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceLine;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use Illuminate\Support\Carbon;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Exception Centre staff actions over HTTP: permissions, lifecycle, assignment, notes, audit,
 * supervisor decisions, concurrent actions and group (burst) independence.
 */
class ExceptionWorkflowTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private StaffUser $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->supervisor = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
    }

    private function missing(int $bill = 5001, int $line = 9001): ExceptionCase
    {
        $this->bill($bill);
        $this->salesLine($line, $bill, 101, 'Nasi Goreng');
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));

        return ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->where('quinos_sales_id', $bill)->sole();
    }

    private function act(StaffUser $u, string $route, ExceptionCase $ex, array $data = [])
    {
        return $this->actingAsStaff($u)->post(route($route, $ex->id), $data);
    }

    public function test_no_permission_means_no_kitchen_page_and_no_menu_group(): void
    {
        $ex = $this->missing();
        $nobody = $this->kitchenStaff(['dashboard'], 'Nobody');
        foreach (['kitchen.overview', 'kitchen.exceptions', 'kitchen.investigation', 'kitchen.incidents', 'kitchen.incidents.create', 'kitchen.health', 'kitchen.rules'] as $route) {
            $this->actingAsStaff($nobody)->get(route($route))->assertForbidden();
        }
        $this->actingAsStaff($nobody)->get(route('kitchen.exceptions.show', $ex->id))->assertForbidden();
        $this->actingAsStaff($nobody)->get(route('kitchen.investigation.show', 5001))->assertForbidden();
        $this->actingAsStaff($nobody)->get(route('kitchen.investigation.raw', ['type' => 'bill', 'id' => 1]))->assertForbidden();
        $this->act($nobody, 'kitchen.exceptions.take', $ex, ['version' => $ex->version])->assertForbidden();
        $this->actingAsStaff($nobody)->post(route('kitchen.incidents.store'), [])->assertForbidden();

        $html = $this->actingAsStaff($nobody)->get('/welcome')->assertOk()->getContent();
        $this->assertStringNotContainsString('Kitchen Operations', $html);
        $this->assertSame('open', $ex->refresh()->status);
    }

    public function test_viewer_can_read_but_cannot_act_or_investigate(): void
    {
        $ex = $this->missing();
        $viewer = $this->kitchenStaff(['kitchen.exceptions.view'], 'Viewer');
        $this->actingAsStaff($viewer)->get(route('kitchen.overview'))->assertOk()->assertSee('Operations Overview');
        $this->actingAsStaff($viewer)->get(route('kitchen.exceptions'))->assertOk()->assertSee($ex->reference);
        $page = $this->actingAsStaff($viewer)->get(route('kitchen.exceptions.show', $ex->id))->assertOk();
        $page->assertDontSee('name="version"', false)->assertDontSee('>raw<', false);

        $this->act($viewer, 'kitchen.exceptions.take', $ex, ['version' => $ex->version])->assertForbidden();
        $this->act($viewer, 'kitchen.exceptions.note', $ex, ['body' => 'x'])->assertForbidden();
        $this->actingAsStaff($viewer)->get(route('kitchen.investigation'))->assertForbidden();
        $this->actingAsStaff($viewer)->get(route('kitchen.health'))->assertForbidden();
    }

    public function test_investigator_can_take_assign_and_note_but_not_decide(): void
    {
        $ex = $this->missing();
        $worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work'], 'Budi');
        $colleague = $this->kitchenStaff([], 'Sari');
        $former = $this->kitchenStaff([], 'Former', false);

        $this->act($worker, 'kitchen.exceptions.take', $ex, ['version' => $ex->version])->assertRedirect(route('kitchen.exceptions.show', $ex->id));
        $ex->refresh();
        $this->assertSame(['investigating', $worker->id], [$ex->status, (int) $ex->assigned_to]);

        $this->act($worker, 'kitchen.exceptions.assign', $ex, ['version' => $ex->version, 'assigned_to' => $former->id])->assertSessionHasErrors('assigned_to');
        $this->act($worker, 'kitchen.exceptions.assign', $ex, ['version' => $ex->version, 'assigned_to' => $colleague->id]);
        $this->assertSame($colleague->id, (int) $ex->refresh()->assigned_to);

        $this->act($worker, 'kitchen.exceptions.note', $ex, ['body' => 'Asked the kitchen: no ticket came out.'])->assertSessionHasNoErrors();
        $this->act($worker, 'kitchen.exceptions.status', $ex, ['version' => $ex->refresh()->version, 'status' => 'resolved',
            'resolution_code' => 'prepared_from_paper'])->assertForbidden();
        $this->assertSame('investigating', $ex->refresh()->status);
    }

    public function test_supervisor_lifecycle_with_reasons_audit_and_append_only_history(): void
    {
        $ex = $this->missing();
        $s = $this->supervisor;
        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'confirmed'])->assertSessionHasErrors('status');
        $this->act($s, 'kitchen.exceptions.take', $ex, ['version' => $ex->version]);
        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->refresh()->version, 'status' => 'confirmed']);
        $this->assertSame('confirmed', $ex->refresh()->status);

        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'resolved'])->assertSessionHasErrors('resolution_code');
        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'resolved', 'resolution_code' => 'other'])->assertSessionHasErrors('reason');
        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'resolved', 'resolution_code' => 'printer_fault',
            'reason' => 'Kitchen printer paper jam at 12:40.']);
        $ex->refresh();
        $this->assertSame(['resolved', 'printer_fault', $s->id], [$ex->status, $ex->resolution_code, (int) $ex->decided_by]);

        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'open'])->assertSessionHasErrors('reason');
        $this->act($s, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'open', 'reason' => 'Guest says it happened again.']);
        $ex->refresh();
        $this->assertSame(['open', null], [$ex->status, $ex->resolution_code]);

        $events = ExceptionEvent::query()->where('exception_id', $ex->id)->orderBy('id')->get();
        $this->assertSame(['created', 'assigned', 'status_changed', 'status_changed', 'status_changed', 'reopened'], $events->pluck('event')->all());
        $this->assertStringContainsString('Printer fault — Kitchen printer paper jam', $events[4]->reason);
        $this->assertSame(['system', 'staff'], [$events[0]->actor_type, $events[5]->actor_type]);
        $this->assertSame(['kitchen_exception.take', 'kitchen_exception.status', 'kitchen_exception.status', 'kitchen_exception.reopen'],
            StaffAuditLog::query()->where('action', 'like', 'kitchen_exception.%')->orderBy('id')->pluck('action')->all());

        $html = $this->actingAsStaff($s)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->getContent();
        $this->assertStringContainsString('Guest says it happened again.', $html);
        $this->assertStringContainsString('Kitchen printer paper jam at 12:40.', $html, 'the earlier decision stays in the history');
    }

    public function test_reject_needs_a_reason(): void
    {
        $ex = $this->missing();
        $this->act($this->supervisor, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'rejected'])->assertSessionHasErrors('reason');
        $this->act($this->supervisor, 'kitchen.exceptions.status', $ex, ['version' => $ex->version, 'status' => 'rejected', 'reason' => 'Test bill from training.']);
        $this->assertSame(['rejected', 'rejected'], [$ex->refresh()->status, $ex->resolution_code]);
    }

    public function test_concurrent_supervisor_actions_never_overwrite_each_other(): void
    {
        $ex = $this->missing();
        $other = $this->kitchenStaff(self::KITCHEN_ALL, 'Andi');
        $this->act($this->supervisor, 'kitchen.exceptions.take', $ex, ['version' => $ex->version]);
        $seen = $ex->refresh()->version;   // both supervisors have this version on screen

        $this->act($this->supervisor, 'kitchen.exceptions.status', $ex, ['version' => $seen, 'status' => 'resolved', 'resolution_code' => 'late_sync'])
            ->assertSessionHas('success');
        $this->act($other, 'kitchen.exceptions.status', $ex, ['version' => $seen, 'status' => 'rejected', 'reason' => 'Not a problem'])
            ->assertRedirect(route('kitchen.exceptions.show', $ex->id))->assertSessionHas('kitchen_conflict');

        $ex->refresh();
        $this->assertSame(['resolved', 'late_sync', $this->supervisor->id], [$ex->status, $ex->resolution_code, (int) $ex->decided_by]);
        $this->assertSame(0, ExceptionEvent::query()->where('exception_id', $ex->id)->where('to_value', 'rejected')->count());
        $this->assertSame(0, StaffAuditLog::query()->where('actor_staff_user_id', $other->id)->count());
        $this->actingAsStaff($other)->get(route('kitchen.exceptions.show', $ex->id))->assertSee('changed by someone else');
    }

    public function test_a_system_change_also_refuses_an_action_from_a_stale_page(): void
    {
        $ex = $this->missing();
        $seen = $ex->version;
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame('auto_cleared', $ex->refresh()->status);

        $this->act($this->supervisor, 'kitchen.exceptions.take', $ex, ['version' => $seen])->assertSessionHas('kitchen_conflict');
        $this->assertNull($ex->refresh()->assigned_to);
    }

    public function test_notes_are_append_only_and_a_correction_refers_to_the_original(): void
    {
        $ex = $this->missing();
        $this->act($this->supervisor, 'kitchen.exceptions.note', $ex, ['body' => 'Table B05 says it never came.']);
        $first = ExceptionNote::query()->sole();
        $this->act($this->supervisor, 'kitchen.exceptions.note', $ex, ['body' => 'Correction: table B06.', 'corrects_note_id' => $first->id]);

        $notes = ExceptionNote::query()->orderBy('id')->get();
        $this->assertSame(['Table B05 says it never came.', 'Correction: table B06.'], $notes->pluck('body')->all());
        $this->assertSame($first->id, (int) $notes[1]->corrects_note_id);
        $this->assertSame(2, ExceptionEvent::query()->where('exception_id', $ex->id)->where('event', 'note_added')->count());
        $this->act($this->supervisor, 'kitchen.exceptions.note', $ex, ['body' => '   '])->assertSessionHasErrors('body');
    }

    public function test_resolving_a_burst_parent_leaves_every_child_open(): void
    {
        foreach (range(1, 10) as $i) {
            $this->bill(5100 + $i);
            $this->salesLine(9100 + $i, 5100 + $i, 101, 'Nasi Goreng');
        }
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $burst = ExceptionCase::query()->where('code', 'BURST')->sole();

        $this->act($this->supervisor, 'kitchen.exceptions.take', $burst, ['version' => $burst->version]);
        $this->act($this->supervisor, 'kitchen.exceptions.status', $burst, ['version' => $burst->refresh()->version, 'status' => 'resolved',
            'resolution_code' => 'printer_fault', 'reason' => 'Kitchen display was offline.']);

        $this->assertSame('resolved', $burst->refresh()->status);
        $this->assertSame(10, ExceptionCase::query()->where('parent_exception_id', $burst->id)->where('status', 'open')->count());
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $burst->id))->assertSee('Resolving this group resolves none of them.');
        $list = $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions'))->assertOk()->getContent();
        $this->assertStringNotContainsString(ExceptionCase::query()->where('parent_exception_id', $burst->id)->value('reference'), $list, 'children are listed under their group');
    }

    public function test_recurrence_is_reviewed_by_a_supervisor_without_reopening(): void
    {
        $rec = app(ExceptionRecorder::class);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $d = ['code' => 'TXN_KITCHEN_LINE_UNLINKED', 'fingerprint' => 'fp-r', 'subjects' => [['type' => 'source_line', 'id' => 1]]];
        $rec->observe($d, $now, 'r1');
        $ex = ExceptionCase::query()->sole();
        $ex->forceFill(['status' => 'resolved', 'resolution_code' => 'test_transaction'])->save();
        $rec->conditionCleared($ex->refresh(), $now, 'Gone.');
        $rec->observe($d, $now, 'r2');

        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions', ['queue' => 'recurred']))->assertSee($ex->reference);
        $worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work']);
        $this->act($worker, 'kitchen.exceptions.recurrence', $ex->refresh(), ['version' => $ex->version])->assertForbidden();
        $this->act($this->supervisor, 'kitchen.exceptions.recurrence', $ex, ['version' => $ex->version])->assertSessionHas('success');
        $ex->refresh();
        $this->assertSame(['resolved', true], [$ex->status, $ex->recurrence_reviewed]);
    }

    public function test_supervisor_confirms_an_ambiguous_kitchen_match(): void
    {
        $this->bill(5001, 'VIP 1');
        $this->bill(5003, 'VIP 1');
        $this->bill(5004, 'VIP 1');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'VIP 1']);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->salesLine(9001, 5003, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5004, 101, 'Nasi Goreng');
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $ex = ExceptionCase::query()->where('code', 'TXN_LINK_LOW_CONFIDENCE')->sole();
        $k = SourceLine::query()->where('quinos_kitchen_order_line_id', 401)->sole();
        $s = SalesLineSnapshot::query()->where('quinos_sales_line_id', 9002)->sole();

        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->assertSee('Kitchen match decision');
        $worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work']);
        $payload = ['version' => $ex->version, 'source_line_id' => $k->id, 'sales_line_snapshot_id' => $s->id, 'decision' => 'confirmed'];
        $this->act($worker, 'kitchen.exceptions.link', $ex, $payload)->assertForbidden();
        $this->act($this->supervisor, 'kitchen.exceptions.link', $ex, $payload)->assertSessionHas('success');

        $link = LineLink::query()->where('source_line_id', $k->id)->sole();
        $this->assertSame([$s->id, 'confirmed', $this->supervisor->id], [(int) $link->sales_line_snapshot_id, $link->state, (int) $link->reviewed_by]);
        $this->assertSame('linked', $k->refresh()->match_status);
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'kitchen_exception.link')->count());

        $this->collect();
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame('auto_cleared', $ex->refresh()->status, 'the decision resolved the ambiguity');
        $this->assertSame('confirmed', LineLink::query()->where('source_line_id', $k->id)->value('state'), 'the matcher keeps the decision');
    }
}
