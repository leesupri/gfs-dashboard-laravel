<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionEvent;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\IncidentSuggestion;
use App\Models\Kitchen\StaffObservation;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Services\Kitchen\Exceptions\ExceptionCatalogue;
use App\Services\Kitchen\Exceptions\ExceptionRecorder;
use App\Services\Kitchen\Exceptions\ExceptionWorkflow;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Kitchen\Exceptions\InvestigationOutcome;
use App\Services\Kitchen\Exceptions\StaffObservations;
use App\Services\Kitchen\Investigation\OrderInvestigation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.4B.1: investigation outcomes (Inconclusive: insufficient evidence) and staff observations.
 * A closure without a determination keeps the finding, its evidence and its count; a staff observation is a statement
 * that changes nothing else; the Order Investigation page shows the time inside the grace period in two plain states.
 */
class StaffObservationTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const D = '2026-12-20';

    private StaffUser $supervisor;

    private StaffUser $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->supervisor = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
        $this->worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.investigation.view'], 'Budi');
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

    private function missingCount(): int
    {
        $w = AnalyticsWindow::days(self::D, self::D, AnalyticsWindow::COHORT, self::D . ' 21:00:00');

        return (int) (new KitchenMetrics(new AnalyticsDataset()))->oversight($w)['Q6_missing_kitchen_records']['numerator'];
    }

    private function station(string $code, int $printer): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => Carbon::now()->format('Y-m-d H:i:s'), 'created_by' => 1]);

        return $s;
    }

    private function observe(StaffUser $u, ExceptionCase $ex, array $data = [])
    {
        return $this->actingAsStaff($u)->post(route('kitchen.exceptions.observe', $ex->id), $data + ['kind' => 'ticket_not_received', 'request_id' => 'so-' . Str::uuid()]);
    }

    private function setStatus(StaffUser $u, ExceptionCase $ex, array $data)
    {
        return $this->actingAsStaff($u)->post(route('kitchen.exceptions.status', $ex->id), $data + ['version' => $ex->refresh()->version]);
    }

    /** Row counts of every kitchen table except the three an observation is allowed to write to. */
    private function kitchenCounts(): array
    {
        $out = [];
        foreach (Schema::connection('mysql')->getTableListing() as $t) {
            $t = str_contains($t, '.') ? substr($t, strrpos($t, '.') + 1) : $t;
            if (str_starts_with($t, 'kitchen_') && ! in_array($t, ['kitchen_staff_observations', 'kitchen_exception_events'], true)) {
                $out[$t] = DB::connection('mysql')->table($t)->count();
            }
        }
        ksort($out);

        return $out;
    }

    // ----- Part A: investigation outcomes ---------------------------------------------------------------------------

    public function test_an_inconclusive_closure_keeps_the_finding_its_evidence_and_its_missing_count(): void
    {
        $ex = $this->missing();
        $other = $this->missing(5002, 9002);
        $findings = ExceptionFinding::query()->where('exception_id', $ex->id)->orderBy('id')->get()->toArray();
        $subjects = ExceptionSubject::query()->where('exception_id', $ex->id)->orderBy('id')->get()->toArray();
        $this->assertSame(2, $this->missingCount());

        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $ex->id), ['version' => $ex->version]);
        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive'])->assertSessionHasErrors('reason');
        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive',
            'reason' => 'Staff contacted after service; nobody recalls the bill.'])->assertSessionHasNoErrors();
        $ex->refresh();
        $this->assertSame(['resolved', 'inconclusive'], [$ex->status, $ex->resolution_code]);

        $this->assertSame($findings, ExceptionFinding::query()->where('exception_id', $ex->id)->orderBy('id')->get()->toArray(), 'findings untouched');
        $this->assertSame($subjects, ExceptionSubject::query()->where('exception_id', $ex->id)->orderBy('id')->get()->toArray(), 'evidence untouched');
        $this->assertSame(0, DB::connection('mysql')->table('kitchen_line_links')->count(), 'still not observed');
        $this->assertSame(0, DB::connection('mysql')->table('kitchen_recovery_attempts')->count(), 'not a recovery');
        $this->assertSame(2, $this->missingCount(), 'the missing-record count is unchanged by an inconclusive closure');

        $event = ExceptionEvent::query()->where('exception_id', $ex->id)->where('to_value', 'resolved')->sole();
        foreach (['Inconclusive: insufficient evidence.', 'Technical finding unchanged: Expected kitchen record not observed', 'Operational outcome (staff reported): Unknown: no staff report',
            'Root cause: undetermined', 'Note: Staff contacted after service'] as $part) {
            $this->assertStringContainsString($part, (string) $event->reason);
        }

        $html = $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->getContent();
        $this->assertStringContainsString('Investigation outcome', $html);
        $this->assertStringContainsString('Closed as inconclusive: not a recovery, not a rejection', $html);
        $this->assertStringContainsString('Undetermined', $html);

        // Rejection is the false-positive outcome and is the one that leaves the count: the metric is not blind to closures.
        $this->setStatus($this->supervisor, $other, ['status' => 'rejected', 'reason' => 'Training bill.']);
        $this->assertSame(1, $this->missingCount());
    }

    public function test_cannot_determine_is_no_longer_offered_but_old_closures_keep_their_label(): void
    {
        $ex = $this->missing();
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $ex->id), ['version' => $ex->version]);
        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'cannot_determine', 'reason' => 'x'])
            ->assertSessionHasErrors('resolution_code');
        $this->assertSame('investigating', $ex->refresh()->status);

        $choices = collect(ExceptionCatalogue::resolutionChoices())->flatMap(fn ($g) => array_keys($g))->all();
        $this->assertContains('inconclusive', $choices);
        $this->assertNotContains('cannot_determine', $choices);

        // A closure from before this phase (written directly, as an old row would be) still reads as it did.
        $ex->forceFill(['status' => 'resolved', 'resolution_code' => 'cannot_determine', 'decided_by' => $this->supervisor->id, 'decided_at' => Carbon::now()])->save();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->assertSee('Cannot determine');
    }

    public function test_every_resolution_reason_has_exactly_one_facet(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(ExceptionCatalogue::RESOLUTION_REASONS), array_keys(ExceptionCatalogue::RESOLUTION_FACETS));
        foreach (ExceptionCatalogue::RESOLUTION_FACETS as $facet) {
            $this->assertArrayHasKey($facet, ExceptionCatalogue::RESOLUTION_FACET_LABELS);
        }
        $this->assertSame('undetermined', ExceptionCatalogue::RESOLUTION_FACETS['inconclusive']);
        $this->assertContains('inconclusive', ExceptionCatalogue::NOTE_REQUIRED_REASONS);
        $this->assertNotContains('inconclusive', (array) config('kitchen.exceptions.silent_recurrence_resolutions'), 'its recurrence is never silent');
    }

    public function test_an_inconclusive_closure_still_recurs_for_review(): void
    {
        $recorder = app(ExceptionRecorder::class);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $d = ['code' => 'TXN_EXPECTED_NOT_OBSERVED', 'fingerprint' => 'test-recurrence-6e4b1', 'quinos_sales_id' => null, 'details' => ['n' => 1]];
        $this->assertSame('created', $recorder->observe($d, $now, 'run-1'));
        $ex = ExceptionCase::query()->where('fingerprint', 'test-recurrence-6e4b1')->sole();
        $w = app(ExceptionWorkflow::class);
        $w->transition($ex->id, (int) $ex->version, 'investigating', $this->supervisor);
        $w->transition($ex->id, (int) $ex->refresh()->version, 'resolved', $this->supervisor, 'Nobody can recall it.', 'inconclusive');

        $recorder->conditionCleared($ex->refresh(), $now, 'test');
        $this->assertSame('recurred', $recorder->observe($d, Carbon::now()->addMinutes(5)->format('Y-m-d H:i:s'), 'run-2'));
        $ex->refresh();
        $this->assertSame(['resolved', 1, false], [$ex->status, (int) $ex->recurrence_count, (bool) $ex->recurrence_reviewed]);
    }

    public function test_only_a_supervisor_can_close_an_investigation(): void
    {
        $ex = $this->missing();
        $this->actingAsStaff($this->worker)->post(route('kitchen.exceptions.take', $ex->id), ['version' => $ex->version]);
        $this->setStatus($this->worker, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'x'])->assertForbidden();
        $this->observe($this->worker, $ex, ['kind' => 'unable_to_verify'])->assertSessionHasNoErrors();
        $this->assertSame('investigating', $ex->refresh()->status, 'an observation never closes anything');
    }

    // ----- Part B: staff observations --------------------------------------------------------------------------------

    public function test_an_observation_is_a_statement_that_changes_nothing_else(): void
    {
        $ex = $this->missing();
        $state = fn () => array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v,
            $ex->refresh()->only(['status', 'version', 'resolution_code', 'assigned_to', 'condition_cleared_at', 'last_observed_at', 'updated_at']));
        $before = $state();
        $counts = $this->kitchenCounts();
        $q6 = $this->missingCount();

        foreach (['ticket_received', 'communicated_verbally', 'reprint_requested', 'already_preparing', 'already_served', 'unable_to_verify'] as $kind) {
            $this->observe($this->worker, $ex, ['kind' => $kind, 'note' => "Checked with the pass: {$kind}"])->assertSessionHasNoErrors()
                ->assertRedirect(route('kitchen.exceptions.show', $ex->id) . '#staff-observations')->assertSessionHas('success');
        }

        $this->assertSame($before, $state(), 'status and version untouched');
        $this->assertSame($counts, $this->kitchenCounts(), 'no work item, service line, recovery, link, finding or quantity changed');
        $this->assertSame($q6, $this->missingCount());
        $rows = StaffObservation::query()->orderBy('id')->get();
        $this->assertCount(6, $rows);
        $this->assertSame(['human_reported'], $rows->pluck('evidence_class')->unique()->values()->all());
        $this->assertSame([5001], $rows->pluck('quinos_sales_id')->unique()->values()->all());
        $this->assertSame(['exception'], $rows->pluck('context')->unique()->values()->all());
        $this->assertSame(6, ExceptionEvent::query()->where('exception_id', $ex->id)->where('event', 'staff_observation')->count());
        $this->assertSame(6, StaffAuditLog::query()->where('action', 'kitchen_exception.staff_observation')->count());
        $this->assertSame(0, ExceptionFinding::query()->where('exception_id', $ex->id)->where('source_kind', 'staff_statement')->count(), 'never a technical finding');

        $facts = collect(app(InvestigationOutcome::class)->facts($ex, ExceptionFinding::query()->where('exception_id', $ex->id)->get(),
            app(StaffObservations::class)->forBills([5001], $this->supervisor)['outcome']))->keyBy('key');
        $this->assertSame('Expected kitchen record not observed', $facts['technical']['value'], 'the technical finding is unchanged');
        $this->assertStringContainsString('still held', $facts['technical']['detail']);
        $this->assertStringContainsString('Already served', $facts['operational']['value']);
        $this->assertSame('Not determined yet', $facts['root_cause']['value']);
        $this->assertSame('Open', $facts['closure']['value']);

        $html = $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->getContent();
        $this->assertStringContainsString('Reported by staff', $html);
        $this->assertStringContainsString('Checked with the pass: already_served', $html);
        $this->assertStringContainsString('Budi', $html, 'the portal account that recorded it');
        $this->assertStringNotContainsString('Printed', $html);

        // "Go to Recovery" is offered only when the page has a Recovery section to go to (no kitchen order was sent here).
        $requester = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.recovery.view', 'kitchen.recovery.request'], 'Sari');
        $html = $this->actingAsStaff($requester)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="recovery"', $html);
        $this->assertStringNotContainsString('Go to Recovery on this page', $html);
    }

    public function test_the_form_prefills_the_item_and_rejects_records_from_another_bill(): void
    {
        $ex = $this->missing();
        $this->missing(5002, 9002);
        $line = DB::connection('mysql')->table('kitchen_sales_line_snapshots')->where('quinos_sales_line_id', 9001)->value('id');
        $foreign = DB::connection('mysql')->table('kitchen_sales_line_snapshots')->where('quinos_sales_line_id', 9002)->value('id');
        $panel = app(StaffObservations::class)->panel($this->worker, [5001], 5001, $ex, 'exception');
        $this->assertSame((int) $line, $panel['defaults']['sales_line_snapshot_id']);
        $this->assertArrayNotHasKey((int) $foreign, $panel['options']['items']);

        $this->observe($this->worker, $ex, ['sales_line_snapshot_id' => $foreign])->assertSessionHasErrors('sales_line_snapshot_id');
        $this->observe($this->worker, $ex, ['kind' => 'made_up'])->assertSessionHasErrors('kind');
        $this->observe($this->worker, $ex, ['note' => str_repeat('a', 501)])->assertSessionHasErrors('note');
        $this->observe($this->worker, $ex, ['sales_line_snapshot_id' => $line])->assertSessionHasNoErrors();
        $this->assertSame('Nasi Goreng', StaffObservation::query()->sole()->item_label);
    }

    public function test_conflicting_reports_are_kept_and_marked(): void
    {
        $ex = $this->missing();
        $andi = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work'], 'Andi');
        $this->observe($this->worker, $ex, ['kind' => 'ticket_received', 'note' => 'Pass says a ticket came out.']);
        $this->observe($andi, $ex, ['kind' => 'ticket_not_received', 'note' => 'Cook says no ticket came out.']);

        $list = app(StaffObservations::class)->forBills([5001], $this->supervisor);
        $this->assertCount(2, $list['rows']);
        $this->assertCount(2, $list['conflicts']);
        $this->assertSame(['conflict', 'Conflicting staff reports'], [$list['outcome']['state'], $list['outcome']['label']]);

        $html = $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->getContent();
        $this->assertStringContainsString('Pass says a ticket came out.', $html);
        $this->assertStringContainsString('Cook says no ticket came out.', $html);
        $this->assertSame(2, substr_count($html, 'Disagrees with another report'));
        $this->assertStringContainsString('Conflicting staff reports', $html);
        $this->assertSame('open', $ex->refresh()->status);
    }

    public function test_duplicate_submissions_store_one_observation(): void
    {
        $ex = $this->missing();
        $rid = 'so-' . Str::uuid();
        $this->observe($this->worker, $ex, ['request_id' => $rid])->assertSessionHas('success', 'Staff observation recorded. It is a statement and changes nothing else.');
        $this->observe($this->worker, $ex, ['request_id' => $rid])->assertSessionHas('success', 'This observation was already recorded; nothing new was stored.');
        $this->observe($this->worker, $ex)->assertSessionHas('success', 'This observation was already recorded; nothing new was stored.');   // a second tab, same content
        $this->assertSame(1, StaffObservation::query()->count());
        $this->assertSame(1, ExceptionEvent::query()->where('event', 'staff_observation')->count());

        $this->observe($this->worker, $ex, ['note' => 'Asked again later.'])->assertSessionHasNoErrors();   // different content
        $andi = $this->kitchenStaff(['kitchen.exceptions.work'], 'Andi');
        $this->observe($andi, $ex)->assertSessionHasNoErrors();   // another person saying the same thing
        $this->tick(121);
        $this->observe($this->worker, $ex)->assertSessionHasNoErrors();   // a deliberate repeat after the repeat window
        $this->assertSame(4, StaffObservation::query()->count());

        $this->observe($this->worker, $ex, ['request_id' => 'short'])->assertSessionHasErrors('request_id');
    }

    public function test_concurrent_requests_take_turns_on_the_bill_and_one_request_id_is_one_row(): void
    {
        $ex = $this->missing();
        $svc = app(StaffObservations::class);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $first = $svc->record($this->worker, 5001, ['kind' => 'already_preparing'], 'rq-concurrent-1', 'exception', $ex, $now);
        $second = $svc->record($this->worker, 5001, ['kind' => 'unable_to_verify'], 'rq-concurrent-1', 'exception', $ex, $now);
        $this->assertTrue($first['created']);
        $this->assertFalse($second['created'], 'the request id wins over different content: the first submission stands');
        $this->assertSame($first['observation']->id, $second['observation']->id);
        $this->assertSame('already_preparing', StaffObservation::query()->sole()->kind);
        $this->assertTrue(Schema::connection('mysql')->hasIndex('kitchen_staff_observations', ['request_id'], 'unique'));
    }

    public function test_a_closure_from_a_page_opened_before_a_new_report_is_refused(): void
    {
        $ex = $this->missing();
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $ex->id), ['version' => $ex->version]);
        $seen = StaffObservations::latestId([5001]);
        $this->observe($this->worker, $ex, ['kind' => 'already_served']);
        $version = $ex->refresh()->version;

        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'No one recalls.',
            'reports_seen' => $seen])->assertSessionHasErrors('status');
        $this->assertSame(['investigating', $version], [$ex->refresh()->status, (int) $ex->version]);
        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'No one recalls.',
            'reports_seen' => StaffObservations::latestId([5001])])->assertSessionHasNoErrors();
        $ex->refresh();
        $this->assertSame('resolved', $ex->status);
        $this->assertStringContainsString('Operational outcome (staff reported): Already served',
            (string) ExceptionEvent::query()->where('exception_id', $ex->id)->where('to_value', 'resolved')->value('reason'));

        $html = $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->getContent();
        $this->assertStringContainsString('Already served', $html, 'the report stays visible after the closure');
    }

    public function test_a_reporter_records_only_on_their_own_incident_and_only_for_their_stations(): void
    {
        $this->missing();
        $hot = $this->station('HOT', 11);
        $bar = $this->station('BAR', 12);
        $reporter = $this->kitchenStaff(['kitchen.incidents.create', 'kitchen.monitor.station'], 'Waiter');
        StationStaff::query()->create(['station_id' => $hot->id, 'staff_user_id' => $reporter->id, 'active' => true, 'assigned_by' => 1]);
        $stranger = $this->kitchenStaff(['kitchen.incidents.create'], 'Other');

        $this->actingAsStaff($reporter)->post(route('kitchen.incidents.store'), ['category' => 'missing_item', 'incident_from' => Carbon::now()->subMinutes(20)->format('Y-m-d H:i'),
            'incident_to' => Carbon::now()->format('Y-m-d H:i'), 'bill_ref' => '5001', 'description' => 'Guest says the Nasi Goreng never came.'])->assertSessionHasNoErrors();
        $incident = ExceptionCase::query()->where('origin', 'manual')->sole();
        $bill = IncidentSuggestion::query()->where('exception_id', $incident->id)->where('subject_type', 'bill')->where('subject_id', 5001)->sole();
        $this->actingAsStaff($this->worker)->post(route('kitchen.exceptions.suggestion', [$incident->id, $bill->id]), ['decision' => 'accept']);
        $this->assertSame(5001, (int) $incident->refresh()->quinos_sales_id);

        $this->observe($reporter, $incident, ['station_id' => $bar->id])->assertForbidden();
        $this->observe($stranger, $incident)->assertForbidden();
        $this->observe($reporter, $incident, ['station_id' => $hot->id, 'kind' => 'communicated_verbally'])->assertSessionHasNoErrors();
        $this->observe($reporter, $incident, ['kind' => 'ticket_not_received'])->assertSessionHasNoErrors();   // the whole bill
        $this->actingAsStaff($reporter)->post(route('kitchen.investigation.observe', 5001), ['kind' => 'ticket_received', 'request_id' => 'so-' . Str::uuid()])->assertForbidden();
        $this->observe($this->worker, $incident, ['station_id' => $bar->id, 'kind' => 'ticket_received', 'note' => 'Bar printed nothing for it.']);
        $this->assertSame(['incident'], StaffObservation::query()->pluck('context')->unique()->values()->all());
        $this->assertSame(3, StaffAuditLog::query()->where('action', 'kitchen_incident.staff_observation')->count());

        $html = $this->actingAsStaff($reporter)->get(route('kitchen.exceptions.show', $incident->id))->assertOk()->getContent();
        $this->assertStringContainsString('Only observations you recorded or that name one of your stations are shown.', $html);
        $this->assertStringNotContainsString('outside your access', $html, 'no count of hidden observations');
        $this->assertStringNotContainsString('Bar printed nothing for it.', $html, 'not in the list and not in the history');
        $this->assertStringNotContainsString('Station BAR', $html);
        $this->assertStringContainsString('Station HOT', $html);
        $this->assertStringNotContainsString('value="' . $bar->id . '"', $html, 'the form offers only their stations');
        $this->assertStringContainsString('Bar printed nothing for it.', $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $incident->id))->getContent());
        $facts = collect(app(InvestigationOutcome::class)->facts($incident->refresh(), collect(), ['state' => 'none', 'label' => 'x', 'detail' => '']))->keyBy('key');
        $this->assertSame('None: a staff report is not technical evidence', $facts['technical']['value']);
        $this->assertSame('open', $incident->status);
    }

    public function test_the_investigation_page_lists_observations_and_records_with_the_work_permission(): void
    {
        $ex = $this->missing();
        $tech = $this->kitchenStaff(['kitchen.investigation.view'], 'Tech');
        $investigator = $this->kitchenStaff(['kitchen.investigation.view', 'kitchen.exceptions.work'], 'Dewi');
        $this->observe($this->worker, $ex, ['kind' => 'already_preparing']);

        $html = $this->actingAsStaff($tech)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('id="staff-observations"', $html);
        $this->assertStringContainsString('Already preparing', $html);
        $this->assertStringContainsString($ex->reference, $html);
        $this->assertStringNotContainsString('Record observation', $html, 'viewing does not include recording');
        $this->actingAsStaff($tech)->post(route('kitchen.investigation.observe', 5001), ['kind' => 'ticket_received', 'request_id' => 'so-' . Str::uuid()])->assertForbidden();

        $this->assertStringContainsString('Record observation', $this->actingAsStaff($investigator)->get(route('kitchen.investigation.show', 5001))->getContent());
        $events = ExceptionEvent::query()->count();
        $this->actingAsStaff($investigator)->post(route('kitchen.investigation.observe', 5001), ['kind' => 'unable_to_verify', 'request_id' => 'so-' . Str::uuid()])
            ->assertRedirect(route('kitchen.investigation.show', 5001) . '#staff-observations');
        $o = StaffObservation::query()->latest('id')->first();
        $this->assertSame(['investigation', null], [$o->context, $o->exception_id]);
        $this->assertSame($events, ExceptionEvent::query()->count(), 'no exception history written from the bill page');
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'kitchen_investigation.staff_observation')->count());
        $this->actingAsStaff($investigator)->post(route('kitchen.investigation.observe', 777777), ['kind' => 'unable_to_verify', 'request_id' => 'so-' . Str::uuid()])
            ->assertSessionHasErrors('kind');
        $this->assertStringContainsString('Staff observations', $this->actingAsStaff($tech)->get(route('kitchen.investigation.show', 5001))->getContent());

        $requester = $this->kitchenStaff(['kitchen.investigation.view', 'kitchen.exceptions.work', 'kitchen.recovery.view', 'kitchen.recovery.request'], 'Sari');
        $html = $this->actingAsStaff($requester)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('id="recovery"', $html);
        $this->assertStringContainsString('href="#recovery" class="underline">Go to Recovery on this page', $html);
    }

    public function test_pages_render_and_recording_is_refused_before_the_migration(): void
    {
        $ex = $this->missing();
        Schema::connection('mysql')->drop('kitchen_staff_observations');
        $this->assertFalse(StaffObservations::tablesReady());

        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk()->assertSee('migration 2027_01_03_000001 is not applied');
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5001))->assertOk()->assertSee('migration 2027_01_03_000001 is not applied');
        $this->observe($this->worker, $ex)->assertSessionHasErrors('kind');
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $ex->id), ['version' => $ex->version]);
        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'No one recalls.', 'reports_seen' => 0])
            ->assertSessionHasNoErrors();
        $this->assertSame('resolved', $ex->refresh()->status);
    }

    public function test_recording_closing_and_reading_never_query_quinos(): void
    {
        $ex = $this->missing();
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = true;
        });

        $this->observe($this->worker, $ex, ['kind' => 'reprint_requested'])->assertSessionHasNoErrors();
        $this->actingAsStaff($this->worker)->post(route('kitchen.investigation.observe', 5001), ['kind' => 'already_served', 'request_id' => 'so-' . Str::uuid()]);
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $ex->id), ['version' => $ex->version]);
        $this->setStatus($this->supervisor, $ex, ['status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'No one recalls.',
            'reports_seen' => StaffObservations::latestId([5001])])->assertSessionHasNoErrors();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $ex->id))->assertOk();
        $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5001))->assertOk();

        $this->assertSame(['mysql'], array_keys($connections), 'the app database only');
        // A reprint request is only recorded: no recovery attempt, no portal ticket, nothing sent anywhere.
        $this->assertSame(0, DB::connection('mysql')->table('kitchen_recovery_attempts')->count());
        $this->assertSame(0, DB::connection('mysql')->table('kitchen_recovery_cases')->count());
    }

    // ----- Part C: the time inside the grace period, on the Order Investigation page ------------------------------------

    public function test_the_grace_period_reads_as_normal_processing_then_awaiting_a_kitchen_record(): void
    {
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->collect();
        $first = fn () => collect(app(OrderInvestigation::class)->build(5001)['findings'])->firstWhere('line_id', '!=', null);

        $f = $first();
        $this->assertSame(['grace', 'uncertain'], [$f['kind'], $f['class']]);
        $this->assertStringContainsString('normal processing', $f['summary']);
        $this->assertStringContainsString('nothing is assessed during the 300 s grace period', $f['summary']);

        $this->tick(130);
        $f = $first();
        $this->assertSame(['awaiting', 'uncertain'], [$f['kind'], $f['class']]);
        $this->assertStringContainsString('awaiting kitchen record', $f['summary']);
        $this->assertStringContainsString('Informational', $f['summary']);
        $this->assertStringNotContainsString('arriving late', $f['summary']);

        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $this->assertSame(0, ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->count(), 'no early exception');

        $html = $this->actingAsStaff($this->supervisor)->get(route('kitchen.investigation.show', 5001))->assertOk()->getContent();
        $this->assertStringContainsString('Awaiting kitchen record', $html);
        $this->assertStringContainsString('1 awaiting a kitchen record', $html);

        app(ExceptionRecorder::class)->observe(['code' => 'COL_KITCHEN_STREAM_DELAYED', 'fingerprint' => 'test-delay-6e4b1', 'details' => ['waiting' => []]],
            Carbon::now()->format('Y-m-d H:i:s'), 'run-delay');
        $f = $first();
        $this->assertStringContainsString('Kitchen records are arriving late for every bill right now', $f['summary']);

        config(['kitchen.integrity.awaiting_after_seconds' => 900]);   // never above the grace period
        $this->assertSame('grace', $first()['kind']);
    }
}
