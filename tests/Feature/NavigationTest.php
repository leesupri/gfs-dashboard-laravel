<?php

namespace Tests\Feature;

use App\Models\SecurityPermission;
use App\Models\StaffUser;
use App\Services\Navigation\NavigationMenu;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\IsolatedReportDatabases;
use Tests\Support\SeedsProduction;
use Tests\TestCase;

/**
 * Adaptive navigation: one permission-filtered menu definition behind every layout.
 * Pages used here (/welcome, /settings/change-password) never reach Quinos.
 */
class NavigationTest extends TestCase
{
    use IsolatedReportDatabases, SeedsProduction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateDatabases();
    }

    private function staff(array $routes): StaffUser
    {
        $user = StaffUser::create([
            'name' => 'Nav ' . count($routes), 'username' => 'nav' . uniqid(), 'password' => bcrypt('x'), 'is_active' => true,
        ]);
        foreach ($routes as $route) {
            SecurityPermission::create(['staff_user_id' => $user->id, 'route_name' => $route, 'can_view' => true]);
        }

        return $user->load('permissions');
    }

    private function page(StaffUser $user, string $url = '/welcome'): string
    {
        return $this->withSession(['staff_user_id' => $user->id])->get($url)->assertOk()->getContent();
    }

    /** Every page and settings route the menu knows. */
    private function menuRoutes(): array
    {
        $groups = (new \ReflectionClassConstant(NavigationMenu::class, 'GROUPS'))->getValue();
        $settings = (new \ReflectionClassConstant(NavigationMenu::class, 'SETTINGS'))->getValue();

        return array_merge(array_column(array_merge(...array_column($groups, 'items')), 'route'), array_column($settings, 'route'));
    }

    /** The sidebar element only (mobile bar and header excluded). */
    private function sidebar(string $html): string
    {
        $this->assertSame(1, preg_match('#<aside id="gfs-sidebar".*?</aside>#s', $html, $m), 'exactly one sidebar');

        return $m[0];
    }

    public function test_menu_lists_only_permitted_pages_and_drops_empty_groups(): void
    {
        $menu = new NavigationMenu($this->staff(['dashboard', 'reports.wasteSummary']), 'dashboard');

        $this->assertSame(['overview', 'inventory'], array_column($menu->groups(), 'key'));
        $this->assertSame(['dashboard', 'reports.wasteSummary'], array_column($menu->items(), 'route'));
        $this->assertSame('overview', $menu->activeGroupKey());

        $none = new NavigationMenu($this->staff([]), 'welcome');
        $this->assertSame([], $none->groups());
        $this->assertSame(['settings.changePassword'], array_column($none->settings(), 'route'), 'Change Password is self-service');

        $guest = new NavigationMenu(null, 'welcome');
        $this->assertSame([], $guest->groups());
    }

    public function test_menu_keeps_names_and_order_of_the_production_menu(): void
    {
        $all = $this->staff($this->menuRoutes());
        $menu = new NavigationMenu($all, 'welcome');

        $this->assertSame(['Overview', 'Sales Operations', 'Void Reports', 'Daily Reports', 'Menu & Recipes', 'Production', 'Purchasing', 'Inventory', 'Analytics', 'Support'],
            array_column($menu->groups(), 'label'));
        $this->assertSame(['Dashboard', 'Sales', 'Item Sales', 'Summary Sales', 'Email Reports', 'Order Board'],
            array_column($menu->groups()[0]['items'], 'label'));
        // Phase 6E.3A: Audit History follows Security Settings (opened with the same permission).
        $this->assertSame(['Staff Settings', 'Security Settings', 'Audit History', 'Change Password', 'Activity Log', 'Printer Settings', 'Cost Alert Settings',
            'Scheduled Report Emails', 'Report Cache', 'Menu Cost Alerts', 'Log Viewer'], array_column($menu->settings(), 'label'));
    }

    public function test_audit_history_follows_the_permission_that_opens_it(): void
    {
        // Phase 6E.3A: the page opens with settings.security (CheckRoutePermission::MAP), so the menu checks that, not
        // a permission named after the route.
        $security = new NavigationMenu($this->staff(['settings.security']), 'welcome');
        $this->assertContains('Audit History', array_column($security->settings(), 'label'));

        $routeNameOnly = new NavigationMenu($this->staff(['settings.auditHistory']), 'welcome');
        $this->assertNotContains('Audit History', array_column($routeNameOnly->settings(), 'label'));

        $staffOnly = new NavigationMenu($this->staff(['settings.staff']), 'welcome');
        $this->assertNotContains('Audit History', array_column($staffOnly->settings(), 'label'));
    }

    public function test_settings_follow_permissions(): void
    {
        $recipients = new NavigationMenu($this->staff(['settings.menuCostAlert.recipients']), 'welcome');
        $this->assertSame(['Change Password', 'Menu Cost Recipients'], array_column($recipients->settings(), 'label'));

        $both = new NavigationMenu($this->staff(['settings.menuCostAlert', 'settings.menuCostAlert.recipients']), 'welcome');
        $this->assertSame(['Change Password', 'Menu Cost Alerts'], array_column($both->settings(), 'label'), 'one entry when both are allowed');
    }

    public function test_detail_and_nested_routes_mark_their_entry_active(): void
    {
        $user = $this->staff($this->menuRoutes());
        $cases = [
            'sales.show'                       => 'sales.index',
            'reports.productionCard.show'      => 'reports.productionCard.index',
            'reports.itemEngineering.item'     => 'reports.itemEngineering',
            'reports.menuCostAlerts.show'      => 'reports.menuCostAlerts',
            'stock.counts.show'                => 'stock.counts.index',
            'support.tickets.show'             => 'support.tickets.index',
            'reports.productionDetail'         => 'reports.productionDetail',
        ];
        foreach ($cases as $route => $entry) {
            $active = array_values(array_filter((new NavigationMenu($user, $route))->items(), fn ($i) => $i['active']));
            $this->assertSame([$entry], array_column($active, 'route'), $route);
        }

        foreach (['settings.reportSchedule.edit' => 'settings.reportSchedule', 'settings.menuCostAlert.recipients' => 'settings.menuCostAlert'] as $route => $entry) {
            $menu = new NavigationMenu($user, $route);
            $this->assertTrue($menu->settingsActive(), $route);
            $this->assertNull($menu->activeGroupKey());
            $this->assertSame([$entry], array_column(array_filter($menu->settings(), fn ($i) => $i['active']), 'route'), $route);
        }
    }

    public function test_mobile_shortcuts_are_permitted_pages_never_settings_or_support(): void
    {
        $admin = new NavigationMenu($this->staff($this->menuRoutes()), 'reports.wasteSummary');
        $shortcuts = $admin->shortcuts();
        $this->assertSame(['welcome', 'dashboard', 'sales.index', 'summarySales.index'], array_column($shortcuts, 'route'));
        $this->assertCount(NavigationMenu::MOBILE_SHORTCUTS, $shortcuts);
        $this->assertTrue($admin->activeInMore(), 'the open page lives under More');

        $production = new NavigationMenu($this->staff(['reports.productionSummary', 'reports.productionDetail']), 'welcome');
        $this->assertSame(['welcome', 'reports.productionSummary', 'reports.productionDetail'], array_column($production->shortcuts(), 'route'));
        $this->assertFalse($production->activeInMore());

        $adminOnly = new NavigationMenu($this->staff(['settings.staff', 'settings.security', 'support.tickets.index', 'log-viewer.index']), 'welcome');
        $this->assertSame(['welcome'], array_column($adminOnly->shortcuts(), 'route'), 'administration stays under More');
    }

    public function test_phone_bar_short_labels_keep_the_full_menu_name_as_accessible_name(): void
    {
        $groups = (new \ReflectionClassConstant(NavigationMenu::class, 'GROUPS'))->getValue();
        foreach (array_merge(...array_column($groups, 'items')) as $item) {
            // Measured to fit five across a 320 px phone in both bar styles.
            $this->assertLessThanOrEqual(10, mb_strlen($item['short'] ?? $item['label']), $item['label']);
        }

        $html = $this->page($this->staff(['reports.productionSummary', 'reports.productionDetail']));
        $this->assertSame(1, preg_match('#<nav class="gfs-mobile-bar".*?</nav>#s', $html, $m));
        $bar = $m[0];
        $this->assertStringContainsString('aria-label="Production Summary" title="Production Summary"', $bar);
        $this->assertStringContainsString('<span class="gfs-mb-text">Prod Sum</span>', $bar);
        $this->assertStringContainsString('aria-label="Production Detail"', $bar);
        $this->assertStringNotContainsString('aria-label="Home"', $bar, 'a label that is already full needs no override');
        $this->assertStringContainsString('>Production Summary<', $this->sidebar($html), 'the menu itself keeps its names');
    }

    public function test_phone_bar_sits_between_the_page_and_the_footer(): void
    {
        $html = $this->page($this->staff(['dashboard']));

        // Page column order: header, scrolling page, shortcut bar, footer, so the bar never covers content.
        $this->assertSame(1, preg_match('#<div class="gfs-main-col[^"]*">.*?</main>\s*(?:\{\{.*?\}\}\s*)?<nav class="gfs-mobile-bar".*?</nav>\s*<footer class="app-footer[^"]*">.*?</footer>\s*</div>#s', $html), 'bar between page and footer');
        $this->assertSame(1, substr_count($html, '<nav class="gfs-mobile-bar"'));
        foreach (['© ' . date('Y') . ' Gundaling Farmstead. All rights reserved.', 'Designed &amp; Developed In-House by Gundaling Farmstead', 'GFS Portal v' . config('brand.version')] as $text) {
            $this->assertSame(1, substr_count($html, $text), $text);
        }
    }

    public function test_permitted_detail_page_opens_directly_with_its_menu_entry_current(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-31 10:00:00', 'Asia/Jakarta'));
        $this->seedProduction();
        $clerk = $this->staff(['reports.productionCard.index', 'reports.productionCard.show', 'reports.wasteSummary']);

        $sidebar = $this->sidebar($this->page($clerk, '/reports/production-card/100'));
        $this->assertSame(1, preg_match('#<a href="[^"]*/reports/production-card"[^>]*aria-current="page"#', $sidebar), 'Production Card is current');
        $this->assertSame(1, substr_count($sidebar, 'aria-current="page"'));
        $this->assertStringNotContainsString('production-detail', $sidebar, 'no link to a page the clerk may not open');

        $this->withSession(['staff_user_id' => $clerk->id])->get('/reports/production-detail')->assertForbidden();
        Carbon::setTestNow();
    }

    public function test_every_layout_renders_from_one_permission_filtered_menu(): void
    {
        $user = $this->staff(['dashboard', 'reports.voidCheck', 'settings.printer']);
        $html = $this->page($user);
        $sidebar = $this->sidebar($html);

        foreach (['dashboard', 'reports.voidCheck', 'settings.printer', 'settings.changePassword'] as $route) {
            $this->assertSame(1, substr_count($sidebar, 'href="' . route($route) . '"'), $route);
        }
        foreach (array_diff($this->menuRoutes(), ['dashboard', 'reports.voidCheck', 'settings.printer', 'settings.changePassword']) as $route) {
            if (\Route::has($route)) {
                $this->assertStringNotContainsString('href="' . route($route) . '"', $html, "no link to $route anywhere on the page");
            }
        }
        $this->assertStringContainsString('action="' . route('logout') . '"', $sidebar, 'logout in the sidebar');
        $this->assertStringContainsString('class="gfs-mobile-bar"', $html);
        $this->assertStringContainsString('id="gfs-nav-tip"', $html);
    }

    public function test_menu_is_built_for_each_staff_member_separately(): void
    {
        $admin = $this->staff($this->menuRoutes());
        $clerk = $this->staff(['reports.void']);

        $this->assertStringContainsString(route('settings.security'), $this->page($admin));
        $clerkPage = $this->page($clerk);
        $this->assertStringNotContainsString(route('settings.security'), $clerkPage);
        $this->assertStringNotContainsString(route('settings.staff'), $clerkPage);
        $this->assertStringNotContainsString(route('dashboard'), $clerkPage);
        $this->assertStringContainsString(route('reports.void'), $clerkPage);

        // The per-request memo is tied to the staff member it was built for.
        $request = Request::create('/welcome');
        $this->app->instance('currentStaffUser', $admin);
        $first = NavigationMenu::forRequest($request);
        $this->assertSame($first, NavigationMenu::forRequest($request));
        $this->app->instance('currentStaffUser', $clerk);
        $this->assertNotSame($first, NavigationMenu::forRequest($request));
        $this->assertSame(['reports.void'], array_column(NavigationMenu::forRequest($request)->items(), 'route'));
    }

    public function test_preferences_default_to_the_production_layout_and_are_kept_per_staff_member(): void
    {
        $this->assertSame(['desktop' => 'classic', 'org' => 'standard', 'mobile' => 'drawer'],
            array_intersect_key(NavigationMenu::PREFERENCES['defaults'], array_flip(['desktop', 'org', 'mobile'])));
        $this->assertFalse(NavigationMenu::PREFERENCES['defaults']['collapsed']);

        $a = $this->staff(['dashboard']);
        $b = $this->staff(['dashboard']);
        $keyA = (new NavigationMenu($a, 'welcome'))->storageKey();
        $this->assertNotSame($keyA, (new NavigationMenu($b, 'welcome'))->storageKey());
        $this->assertMatchesRegularExpression('/^gfs-nav:v1:[0-9a-f]{16}$/', $keyA);
        $this->assertNotSame('gfs-nav:v1:' . $a->id, $keyA, 'the key does not expose the staff id');

        $html = $this->page($a);
        $this->assertStringContainsString('<html lang="en">', $html, 'no layout is forced by the server');
        $this->assertStringContainsString(json_encode($keyA), $html);
        $this->assertStringContainsString('"defaults":{"desktop":"classic","org":"standard","mobile":"drawer"', $html);
        $this->assertStringContainsString('viewport-fit=cover', $html);
    }

    public function test_appearance_panel_is_in_the_user_menu_and_changes_presentation_only(): void
    {
        $html = $this->page($this->staff(['dashboard']), '/settings/change-password');

        $this->assertStringContainsString('Navigation appearance', $html);
        $this->assertSame(1, preg_match('#<dialog id="gfs-nav-appearance".*?</dialog>#s', $html, $m));
        $this->assertStringContainsString('<form method="dialog"', $m[0], 'nothing is sent to the server');
        $this->assertStringNotContainsString('action=', $m[0]);
        $this->assertStringContainsString('Reset to default', $m[0]);
    }

    public function test_navigation_adds_no_query_per_menu_item(): void
    {
        // Manage Tickets in the header counts open tickets for staff who may open them: leave that permission out.
        $routes = array_values(array_diff($this->menuRoutes(), ['support.tickets.index']));
        $few = $this->staff(['dashboard']);
        $many = $this->staff($routes);

        $queries = 0;
        DB::listen(function () use (&$queries) { $queries++; });   // every connection, Quinos included
        $count = function (StaffUser $user) use (&$queries): int {
            $this->page($user);   // warm up (views compiled, config loaded)
            $queries = 0;
            $this->page($user);

            return $queries;
        };

        $this->assertSame($count($few), $count($many), 'same queries for 1 page or ' . count($routes));
    }
}
