<?php

namespace Tests\Feature\Kitchen;

use App\Models\Kitchen\ExceptionCase;
use App\Models\Kitchen\Station;
use App\Models\Kitchen\StationEvent;
use App\Models\Kitchen\StationPrinter;
use App\Models\StaffAuditLog;
use App\Models\StaffUser;
use App\Services\Kitchen\Exceptions\ConfigIntegrityChecker;
use App\Services\Kitchen\Routing\StationMap;
use App\Services\Kitchen\Routing\StationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 2 Station Management: drafts that never change Quinos, apply with preview and history,
 * audit, explicit permissions on every route (direct requests included) and pages that read the
 * application database only.
 */
class StationManagementTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private StaffUser $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
        $this->collect();
        $this->manager = $this->kitchenStaff(['kitchen.stations.view', 'kitchen.stations.manage'], 'Maya');
    }

    private function service(): StationService
    {
        return app(StationService::class);
    }

    private function newStation(string $code = 'HOT-1'): Station
    {
        return $this->service()->create(['code' => $code, 'name' => 'Hot line', 'description' => null, 'kind' => 'preparation', 'sort_order' => 0], $this->manager);
    }

    public function test_drafts_have_no_effect_until_applied_and_applying_keeps_history(): void
    {
        $s = $this->newStation();
        $this->service()->addPrinter($s, 1, 'prepare', null, $s->refresh()->version, $this->manager);
        $this->assertSame([], (new StationMap())->mapping(), 'a draft is not in force');
        $this->assertArrayHasKey(1, (new StationMap())->mapping(null, 'proposed', $s->id));

        $p = $this->service()->preview($s->refresh());
        $this->assertTrue($p['publishes']);
        $this->assertSame(['ROUTING_UNMAPPED_PRINTER'], array_column($p['resolved'], 'code'), 'the preview shows the expected effect');
        $applyAt = Carbon::now()->format('Y-m-d H:i:s');
        $this->service()->apply($s, $s->version, $p['hash'], $this->manager);
        $s->refresh();
        $this->assertSame('active', $s->status);
        $row = StationPrinter::query()->where('station_id', $s->id)->sole();
        $this->assertSame(['applied', $applyAt], [$row->state, $row->valid_from->format('Y-m-d H:i:s')]);
        $this->assertSame('HOT-1', (new StationMap())->forPrinter(1, $applyAt)['entries'][0]['station']->code);
        $this->assertSame('current_mapping', (new StationMap())->forPrinter(1, '2026-12-20 08:00:00')['basis'], 'not in force before it was applied');

        // Removal is a draft too; applying ends the row without deleting it.
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $this->service()->removePrinter($s, $row, $s->version, $this->manager);
        $this->assertTrue($row->refresh()->end_pending);
        $s->refresh();
        $this->service()->apply($s, $s->version, $this->service()->preview($s)['hash'], $this->manager);
        $row->refresh();
        $this->assertSame('ended', $row->state);
        $this->assertTrue((new StationMap())->forPrinter(1, $applyAt)['basis'] === 'in_force', 'records sent while it applied keep the station');
        $this->assertSame('unmapped', (new StationMap())->forPrinter(1, null)['basis']);

        $events = StationEvent::query()->where('station_id', $s->id)->orderBy('id')->pluck('event')->all();
        $this->assertSame(['created', 'printer_drafted', 'applied', 'removal_drafted', 'applied'], $events);
        $this->assertSame(5, StaffAuditLog::query()->where('action', 'like', 'kitchen_station.%')->count());
    }

    public function test_multiple_printers_per_station_and_stale_previews_and_versions_are_refused(): void
    {
        $s = $this->newStation();
        $this->service()->addPrinter($s, 1, 'prepare', null, 1, $this->manager);
        $this->service()->addPrinter($s, 2, 'prepare', null, 2, $this->manager);
        $this->service()->addPrinter($s, 3, 'paper_expectation', 'cashier tickets', 3, $this->manager);
        $s->refresh();
        $p = $this->service()->preview($s);
        $this->assertCount(3, $p['adds']);

        try {
            $this->service()->addPrinter($s, 1, 'prepare', null, $s->version, $this->manager);
            $this->fail('a duplicate draft is refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('printer', $e->errors());
        }
        try {
            $this->service()->apply($s, $s->version, str_repeat('0', 40), $this->manager);
            $this->fail('an outdated preview is refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('apply', $e->errors());
        }
        try {
            $this->service()->apply($s, $s->version - 1, $p['hash'], $this->manager);
            $this->fail('a stale version is refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('version', $e->errors());
        }
        $this->service()->apply($s, $s->version, $p['hash'], $this->manager);
        $this->assertSame(3, StationPrinter::query()->where('station_id', $s->id)->where('state', 'applied')->count());
    }

    public function test_deactivating_ends_assignments_and_unpublished_code_rules(): void
    {
        $s = $this->newStation();
        $this->service()->addPrinter($s, 1, 'prepare', null, 1, $this->manager);
        $s->refresh();
        $this->service()->apply($s, $s->version, $this->service()->preview($s)['hash'], $this->manager);
        $s->refresh();
        try {
            $this->service()->update($s, ['code' => 'OTHER'], $s->version, $this->manager);
            $this->fail('the code of a published station is fixed');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }
        $this->service()->setStatus($s, 'inactive', $s->version, 'Station closed for renovation', $this->manager);
        $this->assertSame(['ended'], StationPrinter::query()->where('station_id', $s->id)->pluck('state')->all());
        $this->assertSame('inactive', $s->refresh()->status);
    }

    public function test_applying_station_configuration_changes_no_exception(): void
    {
        app(ConfigIntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $before = ExceptionCase::query()->orderBy('id')->get(['id', 'status', 'condition_cleared_at', 'version'])->toJson();
        $s = $this->newStation();
        $this->service()->addPrinter($s, 1, 'prepare', null, 1, $this->manager);
        $s->refresh();
        $this->service()->apply($s, $s->version, $this->service()->preview($s)['hash'], $this->manager);
        $this->assertSame($before, ExceptionCase::query()->orderBy('id')->get(['id', 'status', 'condition_cleared_at', 'version'])->toJson(),
            'exceptions change only through the next check run, on their own conditions');
    }

    // ── Permissions ──────────────────────────────────────────────────────────────────

    public function test_permissions_are_explicit_and_enforced_on_direct_routes(): void
    {
        $s = $this->newStation();
        $none = $this->kitchenStaff(['dashboard', 'kitchen.exceptions.view', 'kitchen.exceptions.decide'], 'Nobody');
        $viewer = $this->kitchenStaff(['kitchen.stations.view'], 'Viewer');
        $gets = [route('kitchen.stations'), route('kitchen.stations.show', $s->id), route('kitchen.routing'), route('kitchen.routing', ['tab' => 'stations']),
            route('kitchen.routing', ['tab' => 'terminals']), route('kitchen.printers'), route('kitchen.printers.show', 1)];
        $posts = [route('kitchen.stations.store'), route('kitchen.stations.update', $s->id), route('kitchen.stations.status', $s->id),
            route('kitchen.stations.printers.store', $s->id), route('kitchen.stations.discard', $s->id), route('kitchen.stations.apply', $s->id)];

        foreach ($gets as $url) {
            $this->actingAsStaff($none)->get($url)->assertForbidden();
            $this->actingAsStaff($viewer)->get($url)->assertOk();
        }
        $this->actingAsStaff($viewer)->get(route('kitchen.stations.preview', $s->id))->assertForbidden();
        foreach ($posts as $url) {
            $this->actingAsStaff($none)->post($url, ['version' => 1])->assertForbidden();
            $this->actingAsStaff($viewer)->post($url, ['version' => 1])->assertForbidden();
        }
        $this->flushSession();
        $this->get(route('kitchen.stations'))->assertRedirect();   // not signed in
        $this->actingAsStaff($viewer)->get(route('kitchen.stations.show', $s->id))->assertDontSee('Add to draft');

        // Nothing grants the new permissions automatically.
        $this->assertFalse($none->fresh()->hasAccess('kitchen.stations.view'));
        $listed = (new \ReflectionProperty(\App\Http\Controllers\SecuritySettingController::class, 'availableRoutes'))->getDefaultValue();
        $this->assertArrayHasKey('kitchen.stations.view', $listed);
        $this->assertArrayHasKey('kitchen.stations.manage', $listed);
    }

    public function test_manager_flow_through_the_pages(): void
    {
        $this->actingAsStaff($this->manager)->post(route('kitchen.stations.store'), ['code' => 'GRILL', 'name' => 'Grill', 'kind' => 'preparation'])
            ->assertRedirect();
        $s = Station::query()->where('code', 'GRILL')->sole();
        $this->actingAsStaff($this->manager)->post(route('kitchen.stations.printers.store', $s->id), ['printer' => 1, 'role' => 'prepare', 'version' => $s->version])
            ->assertRedirect()->assertSessionHasNoErrors();
        $s->refresh();
        $html = $this->actingAsStaff($this->manager)->get(route('kitchen.stations.preview', $s->id))->assertOk()->assertSee('In force from now')->getContent();
        preg_match('/name="hash" value="([0-9a-f]{40})"/', $html, $m);
        $this->actingAsStaff($this->manager)->post(route('kitchen.stations.apply', $s->id), ['version' => $s->version, 'hash' => $m[1]])
            ->assertSessionHasErrors('confirm');
        $this->actingAsStaff($this->manager)->post(route('kitchen.stations.apply', $s->id), ['version' => $s->version, 'hash' => $m[1], 'confirm' => 1])
            ->assertRedirect(route('kitchen.stations.show', $s->id))->assertSessionHasNoErrors();
        $this->assertSame('active', $s->refresh()->status);
        $this->actingAsStaff($this->manager)->post(route('kitchen.stations.store'), ['code' => 'bad code', 'name' => 'X', 'kind' => 'preparation'])
            ->assertSessionHasErrors(['code', 'name']);
    }

    // ── Pages read the application database only ─────────────────────────────────────

    public function test_every_station_and_routing_page_runs_zero_quinos_queries(): void
    {
        $s = $this->newStation();
        $this->service()->addPrinter($s, 1, 'prepare', null, 1, $this->manager);
        $this->bill(5001);
        $this->salesLine(9001, 5001, 101, 'Nasi Goreng');
        $this->kitchenOrder(301, 5001);
        $this->kitchenLine(401, 301, 'Nasi Goreng');
        $this->collect();
        app(ConfigIntegrityChecker::class)->run(Carbon::now()->format('Y-m-d H:i:s'));
        $ex = ExceptionCase::query()->where('code', 'ROUTING_UNMAPPED_PRINTER')->firstOrFail();

        $connections = [];
        DB::listen(function ($q) use (&$connections) {
            $connections[$q->connectionName] = ($connections[$q->connectionName] ?? 0) + 1;
        });
        $all = $this->kitchenStaff(self::KITCHEN_ALL, 'All');
        $pages = [
            route('kitchen.stations') => 'Hot line',
            route('kitchen.stations.show', $s->id) => 'Draft changes',
            route('kitchen.stations.preview', $s->id) => 'In force from now',
            route('kitchen.routing') => 'Nasi Goreng',
            route('kitchen.routing', ['issue' => 'no_kds']) => 'Air Mineral',
            route('kitchen.routing', ['printer' => 1, 'q' => 'nasi']) => 'Nasi Goreng',
            route('kitchen.routing', ['tab' => 'stations']) => 'KITCHEN',
            route('kitchen.routing', ['tab' => 'terminals']) => 'POS-1',
            route('kitchen.printers') => 'CASHIER',
            route('kitchen.printers.show', 1) => 'Configuration history',
            route('kitchen.exceptions.show', $ex->id) => 'Suggested investigation steps',
            route('kitchen.investigation.show', 5001) => 'Current configuration (not historical)',
            route('kitchen.overview') => 'Operations Overview',
        ];
        foreach ($pages as $url => $text) {
            $html = $this->actingAsStaff($all)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(e($text), $html, "$url should show $text");
        }
        $this->assertSame(['mysql'], array_keys($connections), 'no Phase 2 page queries Quinos');
    }

    public function test_every_routing_diagnostics_page_has_its_own_title(): void
    {
        $this->collect();   // configuration snapshots, so the printer pages exist
        $all = $this->kitchenStaff(self::KITCHEN_ALL, 'All');
        $pages = [
            route('kitchen.routing') => 'Routing diagnostics',
            route('kitchen.routing', ['tab' => 'stations']) => 'Routing diagnostics: Station text',
            route('kitchen.routing', ['tab' => 'terminals']) => 'Routing diagnostics: Terminals',
            route('kitchen.printers') => 'Printer inventory',
            route('kitchen.printers.show', 1) => 'Printer #1 · KITCHEN',
        ];
        $brand = e((string) config('brand.name'));
        foreach ($pages as $url => $title) {
            $html = $this->actingAsStaff($all)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('<title>' . e($title) . ' — ' . $brand . '</title>', $html, "$url should be titled $title");
        }
    }

    // ── Migrations ───────────────────────────────────────────────────────────────────

    public function test_station_migration_refuses_to_roll_back_over_configuration(): void
    {
        $this->newStation();
        try {
            // Steps 1-2 are Phase 6C.1A, steps 3-4 are Phase 6B and 6A; then the (empty) Phase 4 migrations, Phase 3, and the Phase 2 station migrations.
            $this->clearBusinessDates();   // Phase 6C.1A's two migrations are the newest: emptied, they roll back first, so this migration's own guard is tested
            Artisan::call('migrate:rollback', ['--database' => 'mysql', '--path' => 'database/migrations/kitchen', '--step' => 14, '--force' => true]);   // +1: the Phase 6C.2C routing-rule migration is the newest (empty here, it rolls back first); +1: the Phase 6C.2F routing-responsibility migration is newer still (no rules use it here, it rolls back first); +1: the Phase 6E.4B.1 staff-observation migration is newer still (empty here, it rolls back first)
            $this->fail('rollback must be refused while station configuration exists');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('rollback refused', $e->getMessage());
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::connection('mysql')->hasTable('kitchen_stations'));
        $this->assertSame(1, Station::query()->count(), 'configuration kept');
        $this->assertTrue(\Illuminate\Support\Facades\Schema::connection('mysql')->hasColumn('kitchen_exception_findings', 'suggested_steps'), 'never half rolled back');
        $this->assertTrue(\Illuminate\Support\Facades\Schema::connection('mysql')->hasTable('kitchen_sales_line_snapshots'), 'collected evidence untouched');
    }
}
