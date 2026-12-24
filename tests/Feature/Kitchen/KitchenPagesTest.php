<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\ExceptionFinding;
use App\Models\Kitchen\ExceptionSubject;
use App\Models\Kitchen\IncidentSuggestion;
use App\Models\Kitchen\NoPreparationRule;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\IntegrityChecker;
use App\Services\Navigation\NavigationMenu;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Kitchen Operations pages: every page renders from local data only, incidents keep staff statements
 * apart from verified evidence, rules are audited, and the menu follows the permissions.
 */
class KitchenPagesTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private StaffUser $all;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->all = $this->kitchenStaff(self::KITCHEN_ALL, 'Rina');
    }

    private function scenario(): ExceptionCase
    {
        $this->bill(5001, 'Balkon B05');
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->salesLine(9002, 5001, 102, 'Es Teh');
        $this->kitchenOrder(302, 5001, 'BAR', ['tableName' => 'Balkon B05']);
        $this->kitchenLine(402, 302, 'Es Teh', 1, 'BAR');
        $this->activity(7001, 'Reprint order 1 Es Teh', 5001);
        $this->collect();
        foreach (range(1, 4) as $i) {
            $this->collect(90);
        }
        app(IntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));

        return ExceptionCase::query()->where('code', 'TXN_EXPECTED_NOT_OBSERVED')->sole();
    }

    private function incident(StaffUser $by, array $data = []): ExceptionCase
    {
        $this->actingAsStaff($by)->post(route('kitchen.incidents.store'), $data + [
            'category' => 'missing_item', 'incident_from' => '2026-12-20 11:40', 'incident_to' => '2026-12-20 12:00',
            'table_ref' => 'Balkon B05', 'item_ref' => 'Nasi Goreng', 'station' => 'KITCHEN',
            'description' => 'Guest at B05 says the Nasi Goreng never came.',
        ])->assertSessionHasNoErrors();
        $this->flushSession();   // drop the flash toast, which names the new reference

        return ExceptionCase::query()->where('origin', 'manual')->latest('id')->firstOrFail();
    }

    public function test_every_page_renders_from_the_app_database_only(): void
    {
        $ex = $this->scenario();
        $incident = $this->incident($this->all);
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = true;
        });

        $pages = [
            route('kitchen.overview') => 'Operations Overview',
            route('kitchen.exceptions') => $ex->reference,
            route('kitchen.exceptions', ['queue' => 'all', 'grouped' => 1, 'station' => 'KITCHEN', 'terminal' => 'POS-1',
                'code' => 'TXN_EXPECTED_NOT_OBSERVED', 'from' => '2026-12-20', 'to' => '2026-12-20']) => $ex->reference,
            route('kitchen.exceptions.show', $ex->id) => 'Expected kitchen record not observed',
            route('kitchen.exceptions.show', $incident->id) => 'Staff statement',
            route('kitchen.investigation') => 'Order Investigation',
            route('kitchen.investigation', ['table' => 'Balkon B05', 'from' => '2026-12-20', 'to' => '2026-12-20']) => '5001',
            route('kitchen.investigation.show', 5001) => 'Evidence timeline',
            route('kitchen.incidents') => $incident->reference,
            route('kitchen.incidents.create') => 'Report an incident',
            route('kitchen.health') => 'System Health',
            route('kitchen.rules') => 'No-preparation rules',
            route('kitchen.stations') => 'No stations yet',
            route('kitchen.routing') => 'Routing diagnostics',
            route('kitchen.routing', ['tab' => 'stations']) => 'Station text on kitchen records',
            route('kitchen.routing', ['tab' => 'terminals']) => 'Terminal printer mappings',
            route('kitchen.printers') => 'Printer inventory',
        ];
        foreach ($pages as $url => $text) {
            $html = $this->actingAsStaff($this->all)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(e($text), $html, "$url should show $text");
        }
        $this->assertSame(['mysql'], array_keys($connections), 'no Kitchen page queries Quinos');
    }

    public function test_overview_counts_local_state(): void
    {
        $ex = $this->scenario();
        $html = $this->actingAsStaff($this->all)->get(route('kitchen.overview'))->assertOk()->getContent();
        $this->assertStringContainsString($ex->reference, $html);
        $this->assertStringContainsString('Last successful collection', $html);
        // Phase 6C.2G: collected data, live coverage, collector freshness and operating mode are separate facts.
        foreach (['data-overview-card="collector"', 'data-overview-card="live-coverage"', 'data-overview-card="collected"', 'data-overview-card="operating-mode"',
            'Live monitoring coverage', 'A share of time, not of orders.', 'Kitchen data collected', 'Operating mode',
            \App\Services\Kitchen\Monitor\KitchenSettings::MODE_LABELS[app(\App\Services\Kitchen\Monitor\KitchenSettings::class)->operatingMode(null)]] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('Kitchen lines monitored', $html);
        $orders = \App\Models\Kitchen\SourceOrder::query()->count();
        $this->assertMatchesRegularExpression('/' . number_format($orders) . ' kitchen orders/', $html);
    }

    public function test_overview_explains_low_live_coverage_without_calling_the_records_missing(): void
    {
        $this->scenario();
        \Illuminate\Support\Facades\DB::table('kitchen_coverage_periods')->delete();   // nothing watched live in the last 24 h
        $html = $this->actingAsStaff($this->all)->get(route('kitchen.overview'))->assertOk()->getContent();
        $this->assertStringContainsString('watched live 0% of the last 24 h', $html);
        $this->assertStringContainsString('data-coverage-explainer', $html);
        $this->assertStringContainsString('It is not the share of orders collected.', $html);
        $this->assertStringNotContainsString('missing', strtolower(substr($html, strpos($html, 'data-coverage-explainer'), 900)));
    }

    public function test_pages_explain_when_the_kitchen_tables_are_not_migrated(): void
    {
        Schema::connection('mysql')->drop('kitchen_exceptions');
        foreach (['kitchen.overview', 'kitchen.exceptions', 'kitchen.investigation', 'kitchen.incidents', 'kitchen.health', 'kitchen.rules'] as $route) {
            $this->actingAsStaff($this->all)->get(route($route))->assertOk()->assertSee('not in this database yet');
        }
    }

    public function test_incident_statement_is_separate_and_suggestions_are_never_attached_automatically(): void
    {
        $this->scenario();
        $reporter = $this->kitchenStaff(['kitchen.incidents.create'], 'Waiter');
        $incident = $this->incident($reporter);

        $this->assertMatchesRegularExpression('/^KIN-\d{6}$/', $incident->reference);
        $this->assertSame(['open', 'missing_item', $reporter->id, 'Balkon B05'], [$incident->status, $incident->incident_category, (int) $incident->reported_by, $incident->incident_table_ref]);
        $statement = ExceptionFinding::query()->where('exception_id', $incident->id)->sole();
        $this->assertSame(['STAFF_STATEMENT', 'staff_statement', $reporter->id], [$statement->finding_code, $statement->source_kind, (int) $statement->statement_by]);
        $this->assertSame(0, ExceptionSubject::query()->where('exception_id', $incident->id)->count(), 'nothing attached');
        $this->assertNull($incident->quinos_sales_id);

        $suggestions = IncidentSuggestion::query()->where('exception_id', $incident->id)->get();
        $this->assertNotEmpty($suggestions);
        $this->assertSame(['suggested'], $suggestions->pluck('state')->unique()->values()->all());
        $bill = $suggestions->firstWhere('subject_type', 'bill');
        $this->assertNotNull($bill);
        $this->assertSame('uncertain', $bill->evidence_class, 'a table match is only a suggestion');
        $this->assertSame(1, StaffAuditLog::query()->where('action', 'kitchen_incident.report')->count());

        // The reporter can follow their own report, read-only.
        $this->actingAsStaff($reporter)->get(route('kitchen.exceptions.show', $incident->id))->assertOk()
            ->assertSee('Guest at B05 says the Nasi Goreng never came.')->assertDontSee('name="decision"', false);
        $this->actingAsStaff($reporter)->post(route('kitchen.exceptions.suggestion', [$incident->id, $bill->id]), ['decision' => 'accept'])->assertForbidden();

        // An investigator accepts the bill and rejects another suggestion.
        $worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work'], 'Budi');
        $this->actingAsStaff($worker)->post(route('kitchen.exceptions.suggestion', [$incident->id, $bill->id]), ['decision' => 'accept'])->assertSessionHas('success');
        $other = $suggestions->firstWhere(fn ($s) => $s->id !== $bill->id);
        if ($other) {
            $this->actingAsStaff($worker)->post(route('kitchen.exceptions.suggestion', [$incident->id, $other->id]), ['decision' => 'reject']);
            $this->assertSame('rejected', $other->refresh()->state);
        }
        $this->assertSame('accepted', $bill->refresh()->state);
        $this->assertSame((int) $worker->id, (int) $bill->decided_by);
        $subject = ExceptionSubject::query()->where('exception_id', $incident->id)->sole();
        $this->assertSame(['bill', 5001, 'related', 'staff'], [$subject->subject_type, (int) $subject->subject_id, $subject->role, $subject->linked_by]);
        $this->assertSame(5001, (int) $incident->refresh()->quinos_sales_id);
        $this->assertSame(1, ExceptionFinding::query()->where('exception_id', $incident->id)->where('finding_code', 'STAFF_STATEMENT')->count(), 'the statement is unchanged');

        // Investigation shows the incident under Related incidents.
        $this->actingAsStaff($this->all)->get(route('kitchen.investigation.show', 5001))->assertSee($incident->reference);
    }

    public function test_a_reporter_sees_only_their_own_incidents(): void
    {
        $a = $this->kitchenStaff(['kitchen.incidents.create'], 'A');
        $b = $this->kitchenStaff(['kitchen.incidents.create'], 'B');
        $mine = $this->incident($a);
        $theirs = $this->incident($b, ['description' => 'Gelato was never served to A3.']);

        $this->actingAsStaff($a)->get(route('kitchen.incidents'))->assertOk()->assertSee($mine->reference)->assertDontSee($theirs->reference);
        $this->actingAsStaff($a)->get(route('kitchen.exceptions.show', $theirs->id))->assertForbidden();
        $this->actingAsStaff($a)->get(route('kitchen.exceptions'))->assertForbidden();
        $this->actingAsStaff($this->all)->get(route('kitchen.incidents'))->assertSee($mine->reference)->assertSee($theirs->reference);
    }

    public function test_incident_validation(): void
    {
        $reporter = $this->kitchenStaff(['kitchen.incidents.create']);
        $this->actingAsStaff($reporter)->post(route('kitchen.incidents.store'), ['category' => 'made_up', 'incident_from' => '2026-12-20 11:00',
            'incident_to' => '2026-12-20 10:00', 'description' => 'x'])->assertSessionHasErrors(['category', 'incident_to', 'description']);
        $this->actingAsStaff($reporter)->post(route('kitchen.incidents.store'), ['category' => 'missing_item', 'incident_from' => '2026-12-18 10:00',
            'incident_to' => '2026-12-20 10:00', 'description' => 'Long window'])->assertSessionHasErrors('incident_to');
        $this->actingAsStaff($reporter)->post(route('kitchen.incidents.store'), ['category' => 'missing_item', 'incident_from' => '2026-12-21 10:00',
            'incident_to' => '2026-12-21 10:30', 'description' => 'In the future'])->assertSessionHasErrors('incident_from');
        $this->assertSame(0, ExceptionCase::query()->count());
    }

    public function test_rules_need_their_permission_and_are_audited(): void
    {
        $worker = $this->kitchenStaff(['kitchen.exceptions.view', 'kitchen.exceptions.work', 'kitchen.exceptions.decide']);
        $this->actingAsStaff($worker)->get(route('kitchen.rules'))->assertForbidden();
        $this->actingAsStaff($worker)->post(route('kitchen.rules.store'), ['match_type' => 'item_id', 'match_value' => '104', 'reason' => 'Bottled water'])->assertForbidden();

        $this->actingAsStaff($this->all)->post(route('kitchen.rules.store'), ['match_type' => 'item_id', 'match_value' => 'abc', 'reason' => 'Bottled water'])
            ->assertSessionHasErrors('match_value');
        $this->actingAsStaff($this->all)->post(route('kitchen.rules.store'), ['match_type' => 'item_id', 'match_value' => '104', 'reason' => 'Bottled water'])
            ->assertSessionHas('success');
        $rule = NoPreparationRule::query()->sole();
        $this->actingAsStaff($this->all)->post(route('kitchen.rules.deactivate', $rule->id))->assertSessionHas('success');
        $this->assertFalse((bool) $rule->refresh()->active);
        $this->assertSame(['kitchen_rule.create', 'kitchen_rule.deactivate'], StaffAuditLog::query()->where('action', 'like', 'kitchen_rule.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_health_shows_collector_coverage_and_storage_without_probing_quinos(): void
    {
        $viewer = $this->kitchenStaff(['kitchen.health.view']);
        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = true;
        });
        $this->actingAsStaff($viewer)->get(route('kitchen.health'))->assertOk()->assertSee('Snapshot storage')->assertSee('400');
        $this->assertSame(['mysql'], array_keys($connections));
        $this->actingAsStaff($viewer)->get(route('kitchen.exceptions'))->assertForbidden();
    }

    public function test_storage_command_reports_without_pruning(): void
    {
        $this->scenario();
        $this->assertSame(0, Artisan::call('kitchen:storage', ['--json' => true]));
        $out = json_decode(Artisan::output(), true);
        $this->assertSame(400, $out['retention_days']);
        $this->assertFalse($out['projection_ready'], 'minutes of collection are not extrapolated');
        $this->assertNull($out['totals']['projected_rows']);
        $this->assertStringContainsString('No projection yet', $out['projection_note']);
        $this->assertGreaterThan(0, collect($out['tables'])->sum('rows'));
        $this->assertSame(1, \App\Models\Kitchen\BillSnapshot::query()->count(), 'nothing pruned');
    }

    public function test_check_command_is_disabled_on_schedule_by_default(): void
    {
        $this->assertFalse((bool) config('kitchen.exceptions.detection_enabled'));
        $this->assertFalse((bool) config('kitchen.exceptions.notifications_enabled'));
        $this->assertFalse((bool) config('kitchen.investigation.live_lookup_enabled'));
        $this->assertSame(0, Artisan::call('kitchen:check', ['--scheduled' => true]));
        $this->assertSame(0, ExceptionCase::query()->count(), 'a scheduled run does nothing while detection is disabled');
    }

    public function test_menu_shows_only_the_kitchen_pages_a_user_may_open(): void
    {
        $menu = fn (StaffUser $u, string $route) => (new NavigationMenu($u, $route))->groups();
        $labels = function (array $groups) {
            $g = collect($groups)->firstWhere('key', 'kitchen-ops');

            return $g === null ? null : collect($g['items'])->pluck('label')->all();
        };

        $this->assertNull($labels($menu($this->kitchenStaff(['dashboard']), 'dashboard')));
        $this->assertSame(['Incident Reports'], $labels($menu($this->kitchenStaff(['kitchen.incidents.create']), 'dashboard')));
        $this->assertSame(['Operations Overview', 'Exception Centre', 'Order Investigation', 'Incident Reports', 'System Health', 'Stations', 'Printers & Routing'],
            $labels($menu($this->all, 'dashboard')));
        $this->assertSame(['Stations', 'Printers & Routing'], $labels($menu($this->kitchenStaff(['kitchen.stations.view']), 'dashboard')));

        $g = collect($menu($this->all, 'kitchen.exceptions.show'))->firstWhere('key', 'kitchen-ops');
        $this->assertSame('Exception Centre', collect($g['items'])->firstWhere('active', true)['label']);
        $this->actingAsStaff($this->all)->get(route('kitchen.overview'))->assertSee('Kitchen Operations')->assertSee('gfs-nav-label', false)->assertSee('gfs-mb-text', false);
    }
}
