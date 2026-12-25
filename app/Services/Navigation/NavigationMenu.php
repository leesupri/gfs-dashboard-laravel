<?php

namespace App\Services\Navigation;

use App\Models\StaffUser;
use Illuminate\Http\Request;

/**
 * The portal's one navigation definition.
 *
 * Every layout (docked, overlay, rail, floating, mobile drawer, bottom bar,
 * pill bar, "More" sheet) renders from this object, so names, order, icons
 * and permission filtering are defined once. It is built per request for the
 * signed-in staff member only (memoised on the request, never in a shared
 * cache) from the permissions StaffAuth has already eager-loaded, so it adds
 * no database query.
 *
 * Navigation preferences (layout, organisation, mobile bar …) are kept in the
 * browser and change presentation only. Access is still enforced on every
 * request by the route.permission middleware.
 */
final class NavigationMenu
{
    /** Browser-side appearance preferences: allowed values and defaults. The defaults are the production layout. */
    public const PREFERENCES = [
        'version'  => 1,
        'options'  => [
            'desktop' => ['classic', 'overlay', 'push', 'reveal', 'rail', 'expanding', 'floating'],
            'org'     => ['standard', 'accordion', 'two-level'],
            'mobile'  => ['drawer', 'bottom', 'pill'],
            'expand'  => ['hover', 'click'],
        ],
        'defaults' => [
            'desktop'   => 'classic',
            'org'       => 'standard',
            'mobile'    => 'drawer',
            'expand'    => 'hover',
            'collapsed' => false,
            'pinned'    => false,
            'motion'    => true,
            'sections'  => [],
        ],
    ];

    /** Mobile bar: Home plus this many permitted pages, then "More". */
    public const MOBILE_SHORTCUTS = 4;

    /**
     * Groups and pages, in menu order. 'route' is the page's route and, unless
     * 'permission' says otherwise, the permission checked. 'also' lists further
     * routes (detail pages) on which the entry is shown as active. 'short' is
     * the label shown on the phone shortcut bar, chosen to fit five across on a
     * 320 px screen; the bar keeps the full name as the accessible name.
     * 'desc' is the one-line description on the Welcome page cards (the Welcome page
     * renders its Kitchen Operations section from this definition, see group()).
     * 'feature' names a boolean config value that must be true for the entry to be
     * listed at all (a destination behind a feature flag); it never grants access:
     * the permission is still required.
     */
    private const GROUPS = [
        ['key' => 'overview', 'label' => 'Overview', 'icon' => 'home', 'items' => [
            ['label' => 'Dashboard',     'route' => 'dashboard',          'icon' => 'home', 'bar_icon' => 'gauge'],
            ['label' => 'Sales',         'route' => 'sales.index',        'icon' => 'cart', 'also' => ['sales.show', 'sales.receipt']],
            ['label' => 'Item Sales',    'route' => 'itemSales.index',    'icon' => 'chart'],
            ['label' => 'Summary Sales', 'route' => 'summarySales.index', 'icon' => 'trend', 'short' => 'Summary'],
            ['label' => 'Email Reports', 'route' => 'reports.email',      'icon' => 'mail', 'short' => 'Email'],
            ['label' => 'Order Board',   'route' => 'reports.orderBoard', 'icon' => 'clipboard', 'short' => 'Orders'],
        ]],
        ['key' => 'sales-ops', 'label' => 'Sales Operations', 'icon' => 'cart', 'items' => [
            ['label' => 'No Sales',         'route' => 'noSales.index',                'icon' => 'x'],
            ['label' => 'No Sales Receipt', 'route' => 'reports.noSalesReceiptDetail', 'icon' => 'receipt', 'short' => 'Receipts'],
            ['label' => 'Cashier Shift',    'route' => 'reports.cashierShift',         'icon' => 'card', 'short' => 'Shift'],
            ['label' => 'Opening Day',      'route' => 'reports.openingDay',           'icon' => 'activity', 'short' => 'Opening'],
        ]],
        ['key' => 'void', 'label' => 'Void Reports', 'icon' => 'alert', 'items' => [
            ['label' => 'Void Item',         'route' => 'reports.void',            'icon' => 'x'],
            ['label' => 'Void Check',        'route' => 'reports.voidCheck',       'icon' => 'receipt', 'short' => 'Checks'],
            ['label' => 'Void Check Detail', 'route' => 'reports.voidCheckDetail', 'icon' => 'file', 'short' => 'Void Dtl'],
            ['label' => 'Void Payment',      'route' => 'reports.voidPayment',     'icon' => 'card', 'short' => 'Payments'],
            ['label' => 'Pre Order Void',    'route' => 'reports.preOrderVoid',    'icon' => 'clipboard', 'short' => 'Pre Order'],
        ]],
        ['key' => 'daily', 'label' => 'Daily Reports', 'icon' => 'clipboard', 'items' => [
            ['label' => 'Daily Category',   'route' => 'reports.dailyCategory',  'icon' => 'tag', 'short' => 'Category'],
            ['label' => 'Daily Hour Sales', 'route' => 'reports.dailyHour',      'icon' => 'activity', 'short' => 'By Hour'],
            ['label' => 'Daily Item Count', 'route' => 'reports.dailyItemCount', 'icon' => 'grid', 'short' => 'Item Cnt'],
            ['label' => 'Activity Logs',    'route' => 'reports.activityLog',    'icon' => 'activity', 'short' => 'Activity'],
        ]],
        ['key' => 'menu', 'label' => 'Menu & Recipes', 'icon' => 'book', 'items' => [
            ['label' => 'Market List',      'route' => 'reports.marketList',      'icon' => 'list', 'short' => 'Market'],
            ['label' => 'Recipes Report',   'route' => 'reports.recipe',          'icon' => 'book', 'short' => 'Recipes'],
            ['label' => 'Recipes Board',    'route' => 'reports.recipe-board',    'icon' => 'book', 'short' => 'Board'],
            ['label' => 'Item Engineering', 'route' => 'reports.itemEngineering', 'icon' => 'grid', 'short' => 'Menu Eng', 'also' => ['reports.itemEngineering.item']],
            ['label' => 'Menu Cost Alerts', 'route' => 'reports.menuCostAlerts',  'icon' => 'mail', 'short' => 'Alerts', 'also' => ['reports.menuCostAlerts.show']],
        ]],
        ['key' => 'production', 'label' => 'Production', 'icon' => 'layers', 'items' => [
            ['label' => 'Production Summary', 'route' => 'reports.productionSummary',    'icon' => 'layers', 'short' => 'Prod Sum'],
            ['label' => 'Production Card',    'route' => 'reports.productionCard.index', 'icon' => 'grid', 'short' => 'Cards', 'also' => ['reports.productionCard.show']],
            ['label' => 'Production Detail',  'route' => 'reports.productionDetail',     'icon' => 'file', 'short' => 'Prod Dtl'],
        ]],
        ['key' => 'purchasing', 'label' => 'Purchasing', 'icon' => 'bag', 'items' => [
            ['label' => 'Purchase Summary', 'route' => 'reports.purchaseSummary',       'icon' => 'bag', 'short' => 'Purchases'],
            ['label' => 'Purchase Detail',  'route' => 'reports.purchaseDetail',        'icon' => 'file', 'short' => 'Purch Dtl'],
            ['label' => 'By Partner',       'route' => 'reports.purchaseDetailPartner', 'icon' => 'users'],
        ]],
        ['key' => 'inventory', 'label' => 'Inventory', 'icon' => 'database', 'items' => [
            ['label' => 'Consumption DI',  'route' => 'reports.consumptionDetailInvoice', 'icon' => 'file', 'short' => 'Cons DI'],
            ['label' => 'Consumption WH',  'route' => 'reports.consumptionWarehouse',     'icon' => 'database', 'short' => 'Cons WH'],
            ['label' => 'Transfer Detail', 'route' => 'reports.transferDetail',           'icon' => 'repeat', 'short' => 'Transfers'],
            ['label' => 'Physical Stock',  'route' => 'reports.physicalStockCountSummary', 'icon' => 'archive', 'short' => 'Stock'],
            ['label' => 'Waste Summary',   'route' => 'reports.wasteSummary',             'icon' => 'trash', 'short' => 'Waste'],
            ['label' => 'Stock Count',     'route' => 'stock.counts.index',               'icon' => 'clipboard', 'short' => 'Counts', 'also' => ['stock.counts.show']],
        ]],
        ['key' => 'analytics', 'label' => 'Analytics', 'icon' => 'trend', 'items' => [
            ['label' => 'Sales Forecast', 'route' => 'reports.salesForecast', 'icon' => 'trend', 'short' => 'Forecast'],
        ]],
        // Kitchen Operations (Phase 1A): local snapshots only. 'permission' may list several (any one opens the page).
        ['key' => 'kitchen-ops', 'label' => 'Kitchen Operations', 'icon' => 'pot', 'items' => [
            ['label' => 'Operations Overview', 'route' => 'kitchen.overview',      'icon' => 'gauge', 'short' => 'Kitchen', 'permission' => 'kitchen.exceptions.view',
                'desc' => 'Open exceptions, monitoring coverage and collector status'],
            // Phase 6C.2: Kitchen Analytics dashboard (application database only; station scope enforced server-side).
            ['label' => 'Kitchen Analytics',   'route' => 'kitchen.analytics',     'icon' => 'chart', 'short' => 'Analytics', 'permission' => 'kitchen.analytics.view', 'also' => ['kitchen.analytics.earlier'],
                'desc' => 'Preparation, service and operational performance.'],
            // Phase 6C.3: one hub for the twelve detailed Kitchen Reports (no sidebar item per report).
            ['label' => 'Kitchen Reports',     'route' => 'kitchen.reports',       'icon' => 'list', 'short' => 'Reports', 'permission' => 'kitchen.analytics.view',
                'also' => ['kitchen.reports.show', 'kitchen.reports.journey'],
                'desc' => 'Order journeys, missing records, stations, items and service.'],
            // Phase 3: Live Kitchen Monitor (application database only).
            ['label' => 'Live Kitchen Monitor', 'route' => 'kitchen.monitor',      'icon' => 'grid', 'short' => 'Monitor',
                'permission' => ['kitchen.monitor.station', 'kitchen.monitor.all'], 'also' => ['kitchen.monitor.station', 'kitchen.monitor.history'],
                'desc' => 'Station queues: acknowledge, prepare and mark ready'],
            // Phase 6A: Expo Display (derived from station progress; application database only).
            ['label' => 'Expo Display',        'route' => 'kitchen.expo',          'icon' => 'bag', 'short' => 'Expo',
                'permission' => ['kitchen.expo.view', 'kitchen.expo.supervise'], 'also' => ['kitchen.expo.coordination'],
                'desc' => 'Order readiness across stations before release'],
            // Phase 6B: collection at the pass and the runner page (portal records only; nothing inferred).
            ['label' => 'Pass Collection',     'route' => 'kitchen.expo.collection', 'icon' => 'list', 'short' => 'Collect',
                'permission' => ['kitchen.service.view', 'kitchen.service.correct'],
                'desc' => 'Ready food at the pass, recorded as it is collected'],
            ['label' => 'Runner',              'route' => 'kitchen.service',       'icon' => 'repeat', 'short' => 'Runner',
                'permission' => ['kitchen.service.view', 'kitchen.service.correct'],
                'desc' => 'Food in hand: served, handed over or returned'],
            ['label' => 'Exception Centre',    'route' => 'kitchen.exceptions',    'icon' => 'alert', 'short' => 'Exception', 'permission' => 'kitchen.exceptions.view',
                'also' => ['kitchen.exceptions.show', 'kitchen.rules', 'kitchen.rules.preview'],
                'desc' => 'Missing records, routing and workflow exceptions'],
            ['label' => 'Order Investigation', 'route' => 'kitchen.investigation', 'icon' => 'search', 'short' => 'Order Inv', 'permission' => 'kitchen.investigation.view',
                'also' => ['kitchen.investigation.show', 'kitchen.investigation.raw', 'kitchen.investigation.find'],
                'desc' => 'One bill end to end: sends, stations, service, evidence'],
            // Phase 5: Recovery Management Centre (application database only; no printing from the server).
            ['label' => 'Recovery Centre',     'route' => 'kitchen.recovery',      'icon' => 'printer', 'short' => 'Recovery', 'permission' => 'kitchen.recovery.view',
                'also' => ['kitchen.recovery.show', 'kitchen.recovery.attempt', 'kitchen.recovery.preview', 'kitchen.recovery.document'],
                'desc' => 'Recovery requests, authorisation and reported outcomes'],
            ['label' => 'Incident Reports',    'route' => 'kitchen.incidents',     'icon' => 'clipboard', 'short' => 'Incidents',
                'permission' => ['kitchen.incidents.create', 'kitchen.exceptions.view'], 'also' => ['kitchen.incidents.create'],
                'desc' => 'Kitchen incidents reported by staff'],
            ['label' => 'System Health',       'route' => 'kitchen.health',        'icon' => 'activity', 'short' => 'Health', 'permission' => 'kitchen.health.view',
                'desc' => 'Collector runs, coverage periods and terminal clocks'],
            // Phase 2: portal station configuration and routing diagnostics.
            ['label' => 'Stations',            'route' => 'kitchen.stations',      'icon' => 'layers', 'short' => 'Stations',
                'permission' => ['kitchen.stations.view', 'kitchen.stations.manage'], 'also' => ['kitchen.stations.show', 'kitchen.stations.preview'],
                'desc' => 'Portal stations and their printer assignments'],
            ['label' => 'Printers & Routing',  'route' => 'kitchen.routing',       'icon' => 'route', 'short' => 'Routing',
                'permission' => ['kitchen.stations.view', 'kitchen.stations.manage'], 'also' => ['kitchen.printers', 'kitchen.printers.show', 'kitchen.routing-rules', 'kitchen.routing-rules.preview', 'kitchen.routing-matrix'],
                'desc' => 'Kitchen printer inventory and routing diagnostics'],
            ['label' => 'Monitor Settings',    'route' => 'kitchen.monitor.settings', 'icon' => 'sliders', 'short' => 'Mon. set', 'permission' => 'kitchen.monitor.configure',
                'desc' => 'Thresholds, refresh and station staff'],
        ]],
        ['key' => 'support-nav', 'label' => 'Support', 'icon' => 'ticket', 'items' => [
            ['label' => 'Support Tickets', 'route' => 'support.tickets.index', 'icon' => 'ticket', 'short' => 'Tickets', 'also' => ['support.tickets.show']],
        ]],
    ];

    /**
     * Settings, in menu order. 'open' entries need no permission (self-service);
     * 'prefix' marks the entry active on every route that starts with it;
     * 'unless' hides the entry when the staff member can open that route instead.
     */
    private const SETTINGS = [
        ['label' => 'Staff Settings',          'route' => 'settings.staff',                    'icon' => 'users'],
        ['label' => 'Security Settings',       'route' => 'settings.security',                 'icon' => 'shields'],
        ['label' => 'Audit History',           'route' => 'settings.auditHistory',             'icon' => 'archive', 'permission' => 'settings.security'],
        ['label' => 'Change Password',         'route' => 'settings.changePassword',           'icon' => 'key', 'open' => true],
        ['label' => 'Activity Log',            'route' => 'settings.pageLog',                  'icon' => 'activity'],
        ['label' => 'Printer Settings',        'route' => 'settings.printer',                  'icon' => 'printer'],
        ['label' => 'Cost Alert Settings',     'route' => 'settings.costAlert',                'icon' => 'mail'],
        ['label' => 'Scheduled Report Emails', 'route' => 'settings.reportSchedule',           'icon' => 'mail', 'prefix' => 'settings.reportSchedule'],
        ['label' => 'Report Cache',            'route' => 'settings.reportCache',              'icon' => 'database'],
        ['label' => 'Menu Cost Alerts',        'route' => 'settings.menuCostAlert',            'icon' => 'mail', 'prefix' => 'settings.menuCostAlert'],
        ['label' => 'Menu Cost Recipients',    'route' => 'settings.menuCostAlert.recipients', 'icon' => 'mail', 'prefix' => 'settings.menuCostAlert', 'unless' => 'settings.menuCostAlert'],
        ['label' => 'Log Viewer',              'route' => 'log-viewer.index',                  'icon' => 'terminal', 'prefix' => 'log-viewer'],
    ];

    /** Mobile shortcuts are taken first from these pages, then in menu order. Never Settings or Support. */
    private const SHORTCUT_PRIORITY = ['dashboard', 'sales.index', 'summarySales.index', 'itemSales.index', 'reports.orderBoard'];
    private const SHORTCUT_EXCLUDED_GROUPS = ['support-nav'];

    private ?array $groups = null;
    private ?array $settings = null;

    /** @param list<array<string, mixed>>|null $definitions groups in the GROUPS format; null = GROUPS (tests pass their own) */
    public function __construct(
        private readonly ?StaffUser $user,
        private readonly string $routeName,
        private readonly ?array $definitions = null,
    ) {}

    /** The menu for the current request's staff member, built once per request. */
    public static function forRequest(?Request $request = null): self
    {
        $request ??= request();
        $user = app()->bound('currentStaffUser') ? app('currentStaffUser') : null;
        $user = $user instanceof StaffUser ? $user : null;

        $cached = $request->attributes->get(self::class);
        if ($cached instanceof self && $cached->user?->getKey() === $user?->getKey()) {
            return $cached;
        }

        $menu = new self($user, $request->route()?->getName() ?? '');
        $request->attributes->set(self::class, $menu);

        return $menu;
    }

    /** Permitted groups (empty groups removed), each with its permitted pages and active state. */
    public function groups(): array
    {
        if ($this->groups !== null) {
            return $this->groups;
        }

        $groups = [];
        foreach ($this->definitions ?? self::GROUPS as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if (isset($item['feature']) && ! config($item['feature'])) {
                    continue;
                }
                if (! $this->can($item['permission'] ?? $item['route'])) {
                    continue;
                }
                $items[] = [
                    'label'  => $item['label'],
                    'short'  => $item['short'] ?? $item['label'],
                    'route'  => $item['route'],
                    'href'   => route($item['route']),
                    'icon'   => $item['icon'],
                    'desc'   => $item['desc'] ?? null,
                    'bar_icon' => $item['bar_icon'] ?? $item['icon'],   // mobile bar, where Home has the house
                    'active' => $this->routeName === $item['route'] || in_array($this->routeName, $item['also'] ?? [], true),
                ];
            }
            if ($items === []) {
                continue;
            }
            $groups[] = [
                'key'    => $group['key'],
                'label'  => $group['label'],
                'icon'   => $group['icon'],
                'items'  => $items,
                'active' => in_array(true, array_column($items, 'active'), true),
            ];
        }

        return $this->groups = $groups;
    }

    /**
     * One permitted group by key, or null when the staff member may open none of its pages.
     * The Welcome page's Kitchen Operations section renders from it, so its cards are this
     * menu's entries: the same routes, permissions, feature flags, names, icons and order.
     */
    public function group(string $key): ?array
    {
        foreach ($this->groups() as $group) {
            if ($group['key'] === $key) {
                return $group;
            }
        }

        return null;
    }

    /** Settings the staff member can open; Change Password is always there. */
    public function settings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $items = [];
        foreach (self::SETTINGS as $item) {
            // 'permission' (when set) is what route.permission checks for that route, e.g. Audit History opens with
            // settings.security (CheckRoutePermission::MAP).
            if (! ($item['open'] ?? false) && ! $this->can($item['permission'] ?? $item['route'])) {
                continue;
            }
            if (isset($item['unless']) && $this->can($item['unless'])) {
                continue;
            }
            $items[] = [
                'label'  => $item['label'],
                'route'  => $item['route'],
                'href'   => route($item['route']),
                'icon'   => $item['icon'],
                'active' => isset($item['prefix'])
                    ? str_starts_with($this->routeName, $item['prefix'])
                    : $this->routeName === $item['route'],
            ];
        }

        return $this->settings = $items;
    }

    public function settingsActive(): bool
    {
        return in_array(true, array_column($this->settings(), 'active'), true);
    }

    public function activeGroupKey(): ?string
    {
        foreach ($this->groups() as $group) {
            if ($group['active']) {
                return $group['key'];
            }
        }

        return null;
    }

    /** Every permitted page in menu order (Settings excluded). */
    public function items(): array
    {
        return array_merge([], ...array_column($this->groups(), 'items'));
    }

    /**
     * Mobile bar shortcuts: Home, then up to MOBILE_SHORTCUTS - 1 permitted pages
     * (priority list first, then menu order). Settings, administration and
     * support pages are never shortcuts; they stay under "More".
     */
    public function shortcuts(): array
    {
        $pages = [];
        foreach ($this->groups() as $group) {
            if (in_array($group['key'], self::SHORTCUT_EXCLUDED_GROUPS, true)) {
                continue;
            }
            foreach ($group['items'] as $item) {
                $pages[$item['route']] = $item;
            }
        }

        $ordered = [];
        foreach (self::SHORTCUT_PRIORITY as $route) {
            if (isset($pages[$route])) {
                $ordered[$route] = $pages[$route];
            }
        }
        $ordered += $pages;

        $home = [
            'label'  => 'Home',
            'short'  => 'Home',
            'route'  => 'welcome',
            'href'   => route('welcome'),
            'icon'   => 'home',
            'bar_icon' => 'home',
            'active' => $this->routeName === 'welcome',
        ];

        return array_merge([$home], array_slice(array_values($ordered), 0, self::MOBILE_SHORTCUTS - 1));
    }

    /** True when the current page is in the menu but not on the mobile bar, so "More" holds it. */
    public function activeInMore(): bool
    {
        if (in_array(true, array_column($this->shortcuts(), 'active'), true)) {
            return false;
        }

        return $this->activeGroupKey() !== null || $this->settingsActive();
    }

    /**
     * localStorage key for this staff member's preferences on this device. A keyed
     * hash, so the key does not reveal the staff id and differs between installs.
     */
    public function storageKey(): string
    {
        $id = (string) ($this->user?->getKey() ?? 'guest');

        return 'gfs-nav:v' . self::PREFERENCES['version'] . ':' . substr(hash_hmac('sha256', $id, (string) config('app.key')), 0, 16);
    }

    /** @param string|list<string> $route one permission, or several of which any one is enough */
    private function can(string|array $route): bool
    {
        if ($this->user === null) {
            return false;
        }
        foreach ((array) $route as $permission) {
            if ($this->user->hasAccess($permission)) {
                return true;
            }
        }

        return false;
    }
}
