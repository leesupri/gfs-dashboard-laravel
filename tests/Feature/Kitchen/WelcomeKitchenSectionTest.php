<?php

namespace Tests\Feature\Kitchen;

use App\Models\StaffUser;
use App\Services\Kitchen\Simulation\KitchenSimulator as Sim;
use App\Services\Navigation\NavigationMenu;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\KitchenQuinosFixture;
use Tests\Support\KitchenStaff;
use Tests\TestCase;

/**
 * Phase 6C.1, Part A: the Kitchen Operations section of the Welcome page (phase6c1-implementation.md, section 2).
 * The section renders the navigation menu's own kitchen group, filtered on the server from the permissions already
 * loaded for the request: no second route or permission list, no query per card, nothing from Quinos.
 */
class WelcomeKitchenSectionTest extends TestCase
{
    use KitchenQuinosFixture, KitchenStaff;

    private const ALL = ['Operations Overview', 'Kitchen Analytics', 'Kitchen Reports', 'Live Kitchen Monitor', 'Expo Display', 'Pass Collection', 'Runner', 'Exception Centre',
        'Order Investigation', 'Recovery Centre', 'Incident Reports', 'System Health', 'Stations', 'Printers & Routing', 'Monitor Settings'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKitchen();
        $this->standardConfig();
    }

    /** Role => [permissions, expected cards in order]. The permission sets are the simulator's synthetic roles. */
    private function roles(): array
    {
        return [
            'supervisor' => [[...Sim::MONITOR_ALL, ...Sim::KITCHEN_SUPERVISOR, ...Sim::RECOVERY_SUPERVISOR, 'kitchen.expo.supervise',
                'kitchen.service.view', 'kitchen.service.correct', 'kitchen.service.history', ...Sim::ANALYTICS], self::ALL],
            'kitchen staff' => [[...Sim::COOK, ...Sim::RECOVERY_COOK], ['Live Kitchen Monitor', 'Recovery Centre']],
            'runner' => [Sim::SERVICE_RUNNER, ['Pass Collection', 'Runner']],
            'restricted' => [['kitchen.monitor.station', 'kitchen.monitor.acknowledge'], ['Live Kitchen Monitor']],
            'service display only' => [['kitchen.service.view'], ['Pass Collection', 'Runner']],
            'expo display only' => [['kitchen.expo.view'], ['Expo Display']],
            'incident reporter' => [['kitchen.incidents.create'], ['Incident Reports']],
            // Phase 6C.2: analytics alone opens the dashboard (with no station in scope) and nothing else; Phase 6C.3: and
            // the Kitchen Reports hub (each report then asks for its own permission).
            'analyst' => [['kitchen.analytics.view'], ['Kitchen Analytics', 'Kitchen Reports']],
        ];
    }

    private function welcome(StaffUser $user): string
    {
        return $this->actingAsStaff($user)->get('/welcome')->assertOk()->getContent();
    }

    /** The kitchen section's HTML, or null when it is not rendered. */
    private function section(string $html): ?string
    {
        return preg_match('#<section class="space-y-3" id="welcome-kitchen-operations".*?</section>#s', $html, $m) ? $m[0] : null;
    }

    /** @return list<string> card labels in page order */
    private function cards(string $section): array
    {
        preg_match_all('#<p class="gfs-module-title[^"]*"\s+style="[^"]*">\s*(.*?)\s*</p>#s', $section, $m);

        return array_map(fn ($l) => html_entity_decode($l), $m[1]);
    }

    /** @return array<string, string> label => route name of every kitchen entry in the menu definition */
    private function kitchenEntries(): array
    {
        $groups = (new \ReflectionClassConstant(NavigationMenu::class, 'GROUPS'))->getValue();
        $kitchen = collect($groups)->firstWhere('key', 'kitchen-ops');

        return collect($kitchen['items'])->pluck('route', 'label')->all();
    }

    public function test_cards_are_exactly_the_permitted_kitchen_pages_for_each_role(): void
    {
        $entries = $this->kitchenEntries();
        $this->assertSame(self::ALL, array_keys($entries), 'the Welcome section lists the menu definition, in its order');

        foreach ($this->roles() as $role => [$permissions, $expected]) {
            $user = $this->kitchenStaff($permissions, ucfirst($role));
            $html = $this->welcome($user);
            $section = $this->section($html);
            $this->assertNotNull($section, $role);
            $this->assertSame($expected, $this->cards($section), $role);
            $n = count($expected);
            $this->assertStringContainsString($n . ' module' . ($n === 1 ? '' : 's'), $section, $role);

            foreach ($entries as $label => $route) {
                $href = 'href="' . route($route) . '"';
                if (in_array($label, $expected, true)) {
                    $this->assertSame(1, substr_count($section, $href), "$role: $label card");
                    $this->actingAsStaff($user)->get(route($route))->assertOk();   // no dead link
                } else {
                    // Never in the HTML at all (section, sidebar, mobile bar, scripts), and refused when opened directly.
                    $this->assertStringNotContainsString(route($route) . '"', $html, "$role: $label must not be exposed");
                    $this->actingAsStaff($user)->get(route($route))->assertForbidden();
                }
            }
        }
    }

    public function test_no_kitchen_permission_renders_no_section_and_no_kitchen_link(): void
    {
        $user = $this->kitchenStaff(['dashboard', 'sales.index', 'reports.marketList'], 'Reports only');
        $html = $this->welcome($user);
        $this->assertNull($this->section($html));
        $this->assertStringNotContainsString('Kitchen Operations', $html);
        $this->assertStringNotContainsString(url('/kitchen'), $html, 'no kitchen URL anywhere on the page');
        $this->assertStringContainsString('Market List', $html, 'the other sections are unchanged');
        foreach ($this->kitchenEntries() as $route) {
            $this->actingAsStaff($user)->get(route($route))->assertForbidden();
        }

        $nobody = $this->kitchenStaff([], 'Nobody');
        $this->assertStringContainsString('No modules available', $this->welcome($nobody));
    }

    public function test_kitchen_only_staff_get_the_section_instead_of_the_empty_state(): void
    {
        $html = $this->welcome($this->kitchenStaff(['kitchen.monitor.station'], 'Cook'));
        $this->assertNotNull($this->section($html));
        $this->assertStringNotContainsString('No modules available', $html);
    }

    public function test_section_sits_after_overview_and_before_reports(): void
    {
        $user = $this->kitchenStaff(['dashboard', 'reports.marketList', 'settings.staff', 'kitchen.exceptions.view'], 'Mixed');
        $html = $this->welcome($user);
        $overview = strpos($html, '>Overview</h2>');
        $kitchen = strpos($html, 'id="welcome-kitchen-operations"');
        $reports = strpos($html, '>Reports</h2>');
        $settings = strpos($html, '>Settings</h2>');
        $this->assertTrue($overview !== false && $kitchen !== false && $reports !== false && $settings !== false);
        $this->assertTrue($overview < $kitchen && $kitchen < $reports && $reports < $settings);
    }

    public function test_configuration_pages_are_not_shown_to_operational_staff(): void
    {
        $section = $this->section($this->welcome($this->kitchenStaff([...Sim::COOK, ...Sim::SERVICE_RUNNER, 'kitchen.expo.view'], 'Operational')));
        foreach (['Monitor Settings', 'Stations', 'Printers & Routing', 'System Health', 'Exception Centre', 'Order Investigation'] as $admin) {
            $this->assertNotContains($admin, $this->cards($section));
        }
        $this->assertSame(['Live Kitchen Monitor', 'Expo Display', 'Pass Collection', 'Runner'], $this->cards($section));
    }

    public function test_the_section_costs_no_query_and_never_reaches_quinos(): void
    {
        $few = $this->kitchenStaff(['kitchen.monitor.station'], 'Few');
        $many = $this->kitchenStaff([...Sim::MONITOR_ALL, ...Sim::KITCHEN_SUPERVISOR, ...Sim::RECOVERY_SUPERVISOR, 'kitchen.expo.supervise', 'kitchen.service.view',
            'kitchen.service.correct', 'dashboard', 'reports.marketList'], 'Many');
        $none = $this->kitchenStaff(['dashboard'], 'None');
        $count = function (StaffUser $u) {
            $log = [];
            DB::listen(function ($q) use (&$log) {
                $log[] = $q->connectionName;
            });
            $this->welcome($u);

            return $log;
        };
        $a = $count($none);
        $b = $count($few);
        $c = $count($many);
        $this->assertSame(count($a), count($b), 'one kitchen card costs no query');
        $this->assertSame(count($a), count($c), 'thirteen kitchen cards cost no query');
        $this->assertSame(['mysql'], array_values(array_unique([...$a, ...$b, ...$c])), 'application database only: nothing from Quinos');
    }

    public function test_every_entry_has_a_registered_route_and_a_description(): void
    {
        $groups = (new \ReflectionClassConstant(NavigationMenu::class, 'GROUPS'))->getValue();
        foreach (collect($groups)->firstWhere('key', 'kitchen-ops')['items'] as $item) {
            $this->assertTrue(Route::has($item['route']), $item['route']);
            $this->assertNotSame('', trim((string) ($item['desc'] ?? '')), $item['label']);
            $this->assertLessThanOrEqual(64, mb_strlen($item['desc']), $item['label'] . ': keep card descriptions short');
        }
    }

    public function test_feature_flags_hide_an_entry_and_never_grant_access(): void
    {
        $defs = [['key' => 'kitchen-ops', 'label' => 'Kitchen Operations', 'icon' => 'pot', 'items' => [
            ['label' => 'Flagged', 'route' => 'kitchen.health', 'icon' => 'activity', 'permission' => 'kitchen.health.view', 'feature' => 'kitchen.test_flag', 'desc' => 'x'],
            ['label' => 'Plain', 'route' => 'kitchen.overview', 'icon' => 'gauge', 'permission' => 'kitchen.exceptions.view', 'desc' => 'y'],
        ]]];
        $user = $this->kitchenStaff(['kitchen.health.view', 'kitchen.exceptions.view']);
        config(['kitchen.test_flag' => false]);
        $this->assertSame(['Plain'], array_column((new NavigationMenu($user, 'welcome', $defs))->group('kitchen-ops')['items'], 'label'));
        config(['kitchen.test_flag' => true]);
        $this->assertSame(['Flagged', 'Plain'], array_column((new NavigationMenu($user, 'welcome', $defs))->group('kitchen-ops')['items'], 'label'));
        $this->assertNull((new NavigationMenu($this->kitchenStaff(['dashboard']), 'welcome', $defs))->group('kitchen-ops'), 'the flag never grants access');
    }
}
