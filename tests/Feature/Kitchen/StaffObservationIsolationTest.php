<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\IncidentSuggestion;
use App\Models\Kitchen\SalesLineSnapshot;
use App\Models\Kitchen\SourceOrder;
use App\Models\Kitchen\StaffObservation;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationPrinter;
use App\Models\Kitchen\StationStaff;
use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Kitchen\Analytics\AnalyticsDataset;
use App\Services\Kitchen\Analytics\AnalyticsWindow;
use App\Services\Kitchen\Analytics\KitchenMetrics;
use App\Support\Http\ForbiddenReason;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6E.4B.1 final acceptance (Part A): permissions, rate limits and station isolation of staff observations.
 * A station-restricted reporter must not learn anything about another station's observations: not the text, the
 * station, the number, the ids, the exceptions they belong to, or that two of them disagree.
 */
class StaffObservationIsolationTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const SENTENCE = 'You can record observations only for the stations you work at.';

    private Station $hot;

    private Station $bar;

    private StaffUser $supervisor;

    private StaffUser $worker;

    private StaffUser $reporter;

    private StaffUser $stranger;

    private ExceptionCase $incident;

    private ExceptionCase $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->hot = $this->station('HOT', 1);
        $this->bar = $this->station('BAR', 2);
        $this->collect();
        // Bill 5001: Nasi Goreng (KITCHEN printer, HOT) on kitchen order 301, Es Teh (BAR printer) on kitchen order 302.
        $this->bill(5001, 'Balkon B05');
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        $this->kitchenOrder(301, 5001, 'KITCHEN', ['tableName' => 'Balkon B05']);
        $this->kitchenLine(401, 301, 'Nasi Goreng', 1, 'KITCHEN');
        $this->kitchenOrder(302, 5001, 'BAR', ['tableName' => 'Balkon B05']);
        $this->kitchenLine(402, 302, 'Es Teh', 1, 'BAR');
        $this->collect();

        $this->supervisor = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
        $this->worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work'], 'Budi');
        $this->reporter = $this->kitchenStaff(['kitchen.incidents.create', 'kitchen.monitor.station'], 'Waiter');
        StationStaff::query()->create(['station_id' => $this->hot->id, 'staff_user_id' => $this->reporter->id, 'active' => true, 'assigned_by' => 1]);
        $this->stranger = $this->kitchenStaff(['kitchen.incidents.create'], 'Other');
        $this->incident = $this->incident($this->reporter, 'Guest at B05 says the Nasi Goreng never came.');
        $this->other = $this->incident($this->stranger, 'Guest at B05 asked twice for the drinks.');
    }

    private function station(string $code, int $printer): Station
    {
        $s = Station::query()->create(['code' => $code, 'name' => 'Station ' . $code, 'kind' => 'preparation', 'status' => 'active', 'version' => 1,
            'created_by' => 1, 'published_at' => Carbon::now()->format('Y-m-d H:i:s')]);
        StationPrinter::query()->create(['station_id' => $s->id, 'quinos_printer_id' => $printer, 'quinos_printer_name' => 'x', 'role' => 'prepare',
            'state' => 'applied', 'valid_from' => Carbon::now()->format('Y-m-d H:i:s'), 'created_by' => 1]);

        return $s;
    }

    /** An incident about bill 5001, its bill suggestion accepted by an investigator. */
    private function incident(StaffUser $by, string $text): ExceptionCase
    {
        $this->actingAsStaff($by)->post(route('kitchen.incidents.store'), ['category' => 'missing_item', 'incident_from' => Carbon::now()->subMinutes(20)->format('Y-m-d H:i'),
            'incident_to' => Carbon::now()->format('Y-m-d H:i'), 'bill_ref' => '5001', 'description' => $text])->assertSessionHasNoErrors();
        $this->flushSession();
        $ex = ExceptionCase::query()->where('origin', 'manual')->latest('id')->firstOrFail();
        $s = IncidentSuggestion::query()->where('exception_id', $ex->id)->where('subject_type', 'bill')->where('subject_id', 5001)->sole();
        $this->actingAsStaff($this->worker)->post(route('kitchen.exceptions.suggestion', [$ex->id, $s->id]), ['decision' => 'accept']);
        $this->flushSession();

        return $ex->refresh();
    }

    private function observe(StaffUser $u, ExceptionCase $ex, array $data = [])
    {
        return $this->actingAsStaff($u)->post(route('kitchen.exceptions.observe', $ex->id), $data + ['kind' => 'ticket_not_received', 'request_id' => 'so-' . Str::uuid()]);
    }

    private function line(int $quinos): int
    {
        return (int) SalesLineSnapshot::query()->where('quinos_sales_line_id', $quinos)->value('id');
    }

    private function send(int $quinos): int
    {
        return (int) SourceOrder::query()->where('quinos_kitchen_order_id', $quinos)->value('id');
    }

    /** The Staff observations section of a page. */
    private function section(string $html): string
    {
        $from = strpos($html, 'id="staff-observations"');
        $this->assertNotFalse($from, 'the page has the Staff observations section');

        return substr($html, $from, strpos($html, '</section>', $from) - $from);
    }

    /** The observations a restricted reporter must not learn about, and the ones they may read. */
    private function populate(): void
    {
        $this->observe($this->worker, $this->incident, ['station_id' => $this->bar->id, 'kind' => 'ticket_received', 'note' => 'BAR-SECRET pass says the drinks ticket came out.'])->assertSessionHasNoErrors();
        $this->observe($this->worker, $this->incident, ['station_id' => $this->bar->id, 'kind' => 'ticket_not_received', 'note' => 'BAR-SECRET barista saw no ticket.'])->assertSessionHasNoErrors();
        $this->observe($this->worker, $this->incident, ['kind' => 'already_served', 'note' => 'WHOLE-BILL-SECRET floor team says it was served.'])->assertSessionHasNoErrors();
        $this->observe($this->worker, $this->other, ['station_id' => $this->hot->id, 'kind' => 'already_preparing', 'note' => 'HOT-VISIBLE cook is plating it now.'])->assertSessionHasNoErrors();
        $this->observe($this->reporter, $this->incident, ['station_id' => $this->hot->id, 'kind' => 'ticket_not_received', 'note' => 'OWN-VISIBLE I asked HOT, no ticket.'])->assertSessionHasNoErrors();
    }

    public function test_the_new_access_denied_sentence_is_approved_and_is_what_people_see(): void
    {
        $this->assertSame(self::SENTENCE, ForbiddenReason::approved(self::SENTENCE));
        $this->assertSame(self::SENTENCE, ForbiddenReason::APPROVED['observation_station_scope']);

        $this->observe($this->reporter, $this->incident, ['station_id' => $this->bar->id])->assertForbidden()->assertSee(self::SENTENCE);
        $this->actingAsStaff($this->reporter)->postJson(route('kitchen.exceptions.observe', $this->incident->id),
            ['kind' => 'ticket_received', 'station_id' => $this->bar->id, 'request_id' => 'so-' . Str::uuid()])->assertForbidden()->assertJsonPath('message', self::SENTENCE);
        $this->assertSame(0, StaffObservation::query()->count());
    }

    public function test_both_observation_routes_are_rate_limited_per_person_and_per_route(): void
    {
        $ex = $this->incident;
        for ($i = 1; $i <= 30; $i++) {
            $this->assertNotSame(429, $this->observe($this->worker, $ex, ['kind' => 'unable_to_verify', 'note' => "check {$i}"])->status(), "attempt {$i} within the limit");
        }
        $this->observe($this->worker, $ex, ['kind' => 'unable_to_verify', 'note' => 'check 31'])->assertStatus(429);
        $this->assertSame(30, StaffObservation::query()->count(), 'the refused request stored nothing');

        $investigator = $this->kitchenStaff(['kitchen.investigation.view', 'kitchen.exceptions.work'], 'Dewi');
        $post = fn (StaffUser $u, int $i) => $this->actingAsStaff($u)->post(route('kitchen.investigation.observe', 5001),
            ['kind' => 'unable_to_verify', 'note' => "bill check {$i}", 'request_id' => 'so-' . Str::uuid()]);
        for ($i = 1; $i <= 30; $i++) {
            $this->assertNotSame(429, $post($investigator, $i)->status(), "bill page attempt {$i} within the limit");
        }
        $post($investigator, 31)->assertStatus(429);

        // Per person and per route: a colleague and another route are not refused.
        $this->assertNotSame(429, $this->observe($investigator, $ex, ['kind' => 'unable_to_verify', 'note' => 'from the incident page'])->status());
        $this->assertNotSame(429, $post($this->kitchenStaff(['kitchen.investigation.view', 'kitchen.exceptions.work'], 'Sari'), 1)->status());
        $this->assertNotSame(429, $this->actingAsStaff($this->worker)->get(route('kitchen.exceptions.show', $ex->id))->status());
        foreach (['kitchen.exceptions.observe', 'kitchen.investigation.observe'] as $name) {
            $this->assertContains('staff.throttle:30,1', Route::getRoutes()->getByName($name)->gatherMiddleware());
        }
    }

    public function test_a_restricted_reporter_learns_nothing_about_other_stations(): void
    {
        $this->populate();
        $html = $this->actingAsStaff($this->reporter)->get(route('kitchen.exceptions.show', $this->incident->id))->assertOk()->getContent();
        $list = $this->section($html);

        // Form: only their station, the kitchen order with work there and the item routed there.
        $this->assertStringContainsString('Station HOT', $list);
        $this->assertStringNotContainsString('Station BAR', $html);
        $this->assertStringContainsString('Nasi Goreng (line 9001)', $list);
        $this->assertStringNotContainsString('Es Teh (line 9002)', $html);
        $this->assertStringContainsString('Kitchen order 301', $list);
        $this->assertStringNotContainsString('Kitchen order 302', $html);

        // List, history, conflicts, counts, references and embedded data.
        foreach (['BAR-SECRET', 'WHOLE-BILL-SECRET', 'Disagrees with another report', 'Conflicting staff reports', 'staff-observation-', 'Staff observation #',
            'name="reports_seen"', 'outside your access', $this->other->reference, 'observation(s)'] as $secret) {
            $this->assertStringNotContainsString($secret, $html, "reporter page must not contain: {$secret}");
        }
        $this->assertStringContainsString('OWN-VISIBLE', $list);
        $this->assertStringContainsString('HOT-VISIBLE', $list);
        $this->assertStringContainsString('Only observations you recorded or that name one of your stations are shown.', $list);
        $this->assertMatchesRegularExpression('#Staff observations\s*<span[^>]*>\s*2\s*</span>#', $list, 'the count is the visible rows only');
        $this->assertStringContainsString($this->incident->reference, $list, 'their own incident is referenced');
        $this->assertStringContainsString('Only the observations you can see are counted.', $html);

        // A whole-kitchen reader sees everything, conflicts included.
        $all = $this->actingAsStaff($this->supervisor)->get(route('kitchen.exceptions.show', $this->incident->id))->getContent();
        foreach (['BAR-SECRET', 'WHOLE-BILL-SECRET', 'HOT-VISIBLE', 'OWN-VISIBLE', 'Disagrees with another report', 'Staff observation #'] as $text) {
            $this->assertStringContainsString($text, $all);
        }
    }

    public function test_a_restricted_reporter_cannot_record_for_another_stations_items_or_kitchen_orders(): void
    {
        $this->observe($this->reporter, $this->incident, ['sales_line_snapshot_id' => $this->line(9002)])->assertForbidden()->assertSee(self::SENTENCE);
        $this->observe($this->reporter, $this->incident, ['source_order_id' => $this->send(302)])->assertForbidden();
        $this->observe($this->reporter, $this->incident, ['station_id' => $this->hot->id, 'sales_line_snapshot_id' => $this->line(9002)])->assertForbidden();
        $this->assertSame(0, StaffObservation::query()->count());
        $this->observe($this->reporter, $this->incident, ['station_id' => $this->hot->id, 'sales_line_snapshot_id' => $this->line(9001), 'source_order_id' => $this->send(301)])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, StaffObservation::query()->count());
    }

    public function test_direct_urls_are_refused_to_a_restricted_reporter(): void
    {
        $this->populate();
        $r = $this->actingAsStaff($this->reporter);
        $r->get(route('kitchen.exceptions.show', $this->other->id))->assertForbidden();
        $this->observe($this->reporter, $this->other)->assertForbidden();
        $r->get(route('kitchen.exceptions'))->assertForbidden();
        $r->get(route('kitchen.investigation.show', 5001))->assertForbidden();
        $r->post(route('kitchen.investigation.observe', 5001), ['kind' => 'ticket_received', 'request_id' => 'so-' . Str::uuid()])->assertForbidden();
        $r->get(route('kitchen.analytics'))->assertForbidden();
        $list = $r->get(route('kitchen.incidents'))->assertOk()->getContent();
        foreach (['BAR-SECRET', 'WHOLE-BILL-SECRET', 'HOT-VISIBLE', $this->other->reference] as $secret) {
            $this->assertStringNotContainsString($secret, $list);
        }
    }

    public function test_permission_and_station_changes_apply_to_a_page_already_open(): void
    {
        $this->populate();
        // The worker opened the incident with the form, then lost kitchen.exceptions.work.
        $this->actingAsStaff($this->worker)->get(route('kitchen.exceptions.show', $this->incident->id))->assertSee('Record observation');
        SecurityPermission::query()->where('staff_user_id', $this->worker->id)->where('route_name', 'kitchen.exceptions.work')->delete();
        $before = StaffObservation::query()->count();
        $this->observe($this->worker, $this->incident, ['kind' => 'already_served'])->assertForbidden();
        $this->assertSame($before, StaffObservation::query()->count());

        // The reporter opened the page, then was taken off the HOT station.
        $this->actingAsStaff($this->reporter)->get(route('kitchen.exceptions.show', $this->incident->id))->assertSee('HOT-VISIBLE');
        StationStaff::query()->where('staff_user_id', $this->reporter->id)->update(['active' => false]);
        $this->observe($this->reporter, $this->incident, ['station_id' => $this->hot->id])->assertForbidden();
        $html = $this->actingAsStaff($this->reporter)->get(route('kitchen.exceptions.show', $this->incident->id))->assertOk()->getContent();
        $this->assertStringNotContainsString('HOT-VISIBLE', $html, 'another person\'s HOT report is hidden once HOT is no longer theirs');
        $this->assertStringContainsString('OWN-VISIBLE', $html, 'their own report stays readable');

        // The supervisor opened the close form, then lost kitchen.exceptions.decide.
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $this->incident->id), ['version' => $this->incident->refresh()->version]);
        SecurityPermission::query()->where('staff_user_id', $this->supervisor->id)->where('route_name', 'kitchen.exceptions.decide')->delete();
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.status', $this->incident->id), ['version' => $this->incident->refresh()->version,
            'status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'Nobody recalls.', 'reports_seen' => StaffObservation::query()->max('id')])->assertForbidden();
        $this->assertSame('investigating', $this->incident->refresh()->status);
    }

    public function test_an_outdated_page_never_overwrites_an_observation_or_closes_over_one(): void
    {
        $rid = 'so-' . Str::uuid();
        $this->observe($this->worker, $this->incident, ['kind' => 'ticket_received', 'note' => 'First report.', 'request_id' => $rid])->assertSessionHasNoErrors();
        $first = StaffObservation::query()->sole()->toArray();

        // Someone else's form id (a copied or replayed form) is refused and changes nothing.
        $investigator = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work'], 'Dewi');
        $this->observe($investigator, $this->incident, ['kind' => 'ticket_not_received', 'note' => 'Overwrite attempt.', 'request_id' => $rid])->assertSessionHasErrors('request_id');
        $this->assertSame([$first], StaffObservation::query()->get()->toArray());

        // There is no way to change or remove an observation.
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'observations')) {
                $this->assertSame(['POST'], $route->methods(), $route->uri());
            }
        }

        // A closure from a page that showed no observation marker, or an older one, is refused.
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.take', $this->incident->id), ['version' => $this->incident->refresh()->version]);
        $close = fn (array $extra) => $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.status', $this->incident->id),
            $extra + ['version' => $this->incident->refresh()->version, 'status' => 'resolved', 'resolution_code' => 'inconclusive', 'reason' => 'Nobody recalls.']);
        $close([])->assertSessionHasErrors('status');
        $close(['reports_seen' => 0])->assertSessionHasErrors('status');
        $this->actingAsStaff($this->supervisor)->post(route('kitchen.exceptions.status', $this->incident->id),
            ['version' => $this->incident->refresh()->version, 'status' => 'rejected', 'reason' => 'Not a problem.'])->assertSessionHasErrors('status');
        $this->assertSame('investigating', $this->incident->refresh()->status);
        $close(['reports_seen' => (int) $first['id']])->assertSessionHasNoErrors();
        $this->assertSame('resolved', $this->incident->refresh()->status);
    }

    public function test_observations_never_count_as_confirmation_recovery_preparation_or_service(): void
    {
        $w = AnalyticsWindow::days('2026-12-20', '2026-12-20', AnalyticsWindow::COHORT, '2026-12-20 21:00:00');
        $metrics = fn () => json_encode([
            'cohort' => (new KitchenMetrics(new AnalyticsDataset()))->cohort($w),
            'oversight' => (new KitchenMetrics(new AnalyticsDataset()))->oversight($w),
            'activity' => (new KitchenMetrics(new AnalyticsDataset()))->activity($w),
            'exceptions' => (new KitchenMetrics(new AnalyticsDataset()))->exceptionsByCode($w),
            'recovery' => (new KitchenMetrics(new AnalyticsDataset()))->recoveryByStation($w),
        ]);
        $tables = fn () => collect(['kitchen_work_items', 'kitchen_work_events', 'kitchen_service_lines', 'kitchen_service_events', 'kitchen_line_links',
            'kitchen_recovery_cases', 'kitchen_recovery_attempts', 'kitchen_exception_findings', 'kitchen_exceptions'])
            ->filter(fn ($t) => DB::connection('mysql')->getSchemaBuilder()->hasTable($t))
            ->mapWithKeys(fn ($t) => [$t => DB::connection('mysql')->table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->toJson()])->all();
        $beforeMetrics = $metrics();
        $beforeTables = $tables();

        foreach (array_keys(\App\Services\Kitchen\Exceptions\StaffObservations::KINDS) as $kind) {
            $this->observe($this->worker, $this->incident, ['kind' => $kind, 'station_id' => $this->hot->id, 'sales_line_snapshot_id' => $this->line(9001),
                'source_order_id' => $this->send(301), 'note' => "Statement: {$kind}"])->assertSessionHasNoErrors();
        }

        $this->assertSame($beforeMetrics, $metrics(), 'no analytics figure moves: not confirmation, recovery, preparation or service');
        $this->assertSame($beforeTables, $tables(), 'no work, service, link, recovery, finding or exception row changes');
        $this->assertSame(7, StaffObservation::query()->where('evidence_class', 'human_reported')->count());
    }

    public function test_analytics_reports_and_exports_never_read_staff_observations(): void
    {
        $dirs = [app_path('Services/Kitchen/Analytics'), app_path('Services/Kitchen/Reports'), app_path('Exports')];
        $files = [app_path('Http/Controllers/Kitchen/AnalyticsController.php'), app_path('Http/Controllers/Kitchen/ReportController.php'),
            app_path('Http/Controllers/Kitchen/ReportExportController.php')];
        foreach ($dirs as $d) {
            if (is_dir($d)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS)) as $f) {
                    $files[] = $f->getPathname();
                }
            }
        }
        foreach ($files as $f) {
            if (is_file($f)) {
                $src = (string) file_get_contents($f);
                $this->assertStringNotContainsString('staff_observation', strtolower($src), $f);
                $this->assertStringNotContainsString('StaffObservation', $src, $f);
            }
        }
    }
}
