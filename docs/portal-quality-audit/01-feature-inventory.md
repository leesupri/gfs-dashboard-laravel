# 01. Feature inventory

Phase 6E audit, 2026-12-25. Branch `feature/kitchen-operations`. The working tree is the committed `08e5509` plus the uncommitted P8 privacy work, plus the untracked static error pages in `resources/views/errors/*.html` (see section 4).

I built this inventory from the code, not from documentation:

- `php artisan route:list --json`: 234 routes;
- `routes/web.php`, `routes/api.php` and `routes/console.php`;
- every controller (69 files), the middleware (8);
- `SecuritySettingController::$availableRoutes`, the grantable permission catalogue (102 entries);
- `CheckRoutePermission::$permissionMap`;
- `NavigationMenu` (80 menu labels);
- 171 Blade views, 178 service classes, 17 console commands, the scheduler and 17 config files.

Feature IDs (`F-###`) are used again in `02-functional-acceptance.md`.

## 1. Summary

| Item | Count |
|---|---|
| Routes | 234 (GET 141, POST 73, DELETE 9, PUT 8, PATCH 3) |
| Routes with no login | 12 (`/`, login, logout, `/up`, `/sanctum/csrf-cookie`, signed `/storage/{path}`, API login, and the 4 public support-ticket routes) |
| Routes referenced by at least one automated test | 155 of 204 application routes (log-viewer, sanctum and API excluded) |
| Grantable permissions | 102. Every route-level permission is grantable (checked by script). 28 catalogue entries are checked inside controllers only, or not at all (section 5). |
| Navigation entries | 13 sections, 66 page links, 11 settings links |
| Features in this inventory | 101 (section 3) |
| Disabled, experimental or unfinished | 14 (section 4) |

### Permission model (as built)

- **Roles:** there are none. A staff account has a list of permissions (`security_permissions.route_name`), and an administrator grants them one by one in Security Settings.
- **Portal pages:** `CheckRoutePermission` checks the route name, after mapping sub-actions to their parent permission (for example `sales.export` maps to `sales.index`).
- **Kitchen Operations pages:** `KitchenPermission:a,b` requires any one of the listed permissions. Each controller action checks its own permission again.
- **Today's sales:** `RestrictTodayReport` redirects to yesterday for accounts with `restrict_today_report` until Quinos end-of-day closing is recorded.
- **Default grants:** none. The administrator persona used in this audit was given the whole catalogue on an isolated copy.

## 2. Areas at a glance

| Area | Features | Main routes | Views | Services | Tests |
|---|---|---|---|---|---|
| Authentication and session | F-001 to F-006 | `/login`, `/logout`, `settings/change-password`, `api/auth/*` | `auth/login`, `settings/change-password` | `Auth/LoginThrottle` | LoginSecurityTest (15), HttpsProxyTest (21) |
| Welcome and navigation | F-007 to F-012 | `/welcome` | `welcome/index`, `partials/sidebar`, `partials/header`, `partials/navigation/*` | `Navigation/NavigationMenu`, `resources/js/navigation.js`, `theme.js` | NavigationTest (13), WelcomeKitchenSectionTest (8), BrandingTest (6) |
| Dashboard | F-013 to F-015 | `/dashboard` | `dashboard/index` | `DashboardReport` | DashboardReportTest (13) |
| Sales reports | F-016 to F-033 | `/sales`, `/summary-sales`, `/item-sales`, `/no-sales`, `reports/void*`, `reports/daily-*`, `reports/cashier-shift`, `reports/opening-day`, `reports/no-sales-receipt-detail`, `reports/activity-log`, `reports/order-board`, `reports/sales-forecast` | `sales/*`, `summary_sales`, `item_sales`, `no_sales`, `reports/*` | `SummarySalesReport`, `Daily*Report`, `ActivityLogReport`, `Reports/*` | SalesReportsTest (14), OrderBoardTest (14), ReportCacheDailyReportsTest |
| Menu, recipes and cost | F-034 to F-041 | `reports/market-list`, `reports/recipe*`, `reports/item-engineering*`, `reports/menu-cost-alerts*`, `settings/menu-cost-alert*`, `settings/cost-alert*` | `reports/recipe*`, `reports/item-engineering`, `reports/menu-cost-alerts`, `settings/*cost*` | `MenuCost/*`, `UomConversionService` | ItemEngineeringTest (13), MenuCostAlert* (84), CostAlertConfigTest (8) |
| Production | F-042 to F-045 | `reports/production-*` | `reports/production-*` | `Reports/Production*` | ProductionReportsTest (31) |
| Purchasing and inventory | F-046 to F-054 | `reports/purchase-*`, `reports/consumption-*`, `reports/transfer-detail`, `reports/physical-stock-count-summary`, `reports/waste-summary`, `stock/counts*`, `api/stock-counts*` | `reports/*`, `stock/*` | `UomConversionService` | none for the six inventory/purchasing reports; stock counts untested |
| Excel exports and printing | F-055 to F-059 | `*/export`, `print/*` | `print/*`, `layouts/thermal` | PhpSpreadsheet writers | ExcelExportTest (8), KitchenReportExportTest (17) |
| Email and scheduled reporting | F-060 to F-063 | `reports/email`, `settings/report-schedule*` | `reports/email`, `settings/report-schedule/*`, `emails/*` | `ReportMailer`, Graph transport | GraphReportEmailTest (19), GraphMailTransportTest (51), MailFailureVisibilityTest |
| Report cache | F-064 to F-066 | `settings/report-cache*`, `reports/cache/refresh` | `settings/report-cache/*` | `Reports/ReportCache*` | ReportCache* (126) |
| Staff, security, audit, settings | F-067 to F-075 | `settings/staff*`, `settings/security*`, `settings/page-logs`, `settings/printer*`, `log-viewer` | `settings/*` | `LogPageVisit` middleware | NavigationTest, SensitivePathsTest (11); staff and permission writes untested |
| Support tickets | F-076 to F-078 | `tickets*` (public), `support/tickets*` | `tickets/*` | `Mail/Ticket*` | partial (store only) |
| Kitchen Operations | F-079 to F-098 | 77 routes under `/kitchen` | `kitchen/**` (52 views), `components/kitchen/*` | `Services/Kitchen/*` (21 folders) | 44 Kitchen test classes (about 600 tests), both simulators |
| Error and maintenance pages | F-099 to F-101 | Exception handler, `errors::*` | `errors/*.blade.php`, `layouts/error`, untracked `errors/*.html` | none | MaintenancePageTest (9), BrandingTest |

## 3. Feature list

Legend for **State**: Active · Gated (active only when a switch is on) · Hidden (no menu entry) · Dead (code present, unreachable).

| ID | Feature | Route(s) | Permission | State |
|---|---|---|---|---|
| F-001 | Login form with layered throttle and HTTPS cookie matching | `GET/POST /login` | public | Active |
| F-002 | Logout | `POST /logout` | public (session) | Active |
| F-003 | Change own password | `settings/change-password` | login only | Active |
| F-004 | Session guard: inactive or deleted account signed out on next request | all `StaffAuth` routes | – | Active |
| F-005 | Mobile stock-count API login (bearer token) | `POST api/auth/login`, `logout`, `me` | public / token | Active |
| F-006 | Cloudflare proxy trust and LAN/tunnel listeners | middleware `TrustTunnelProxies`, `MatchCookieSecurityToScheme` | – | Active (server checks NOT VERIFIED, see memory) |
| F-007 | Welcome page: greeting, module grid by section, Kitchen Operations section | `/welcome` | login only (the catalogue's `welcome` grant is not checked) | Active |
| F-008 | Sidebar: 7 desktop layouts (Docked, Overlay, Push, Reveal, Icon rail, Expanding, Floating) | shell | – | Active |
| F-009 | Menu organisation: Grouped, Accordion, Two-level | shell | – | Active |
| F-010 | Phone navigation: Drawer, Bottom bar, Floating pill | shell | – | Active |
| F-011 | Light/dark theme toggle (stored in `localStorage`) | shell | – | Active |
| F-012 | Navigation appearance panel (stored per browser and account) | shell | – | Active |
| F-013 | Dashboard KPIs, hourly chart, payment mix | `/dashboard` | `dashboard` | Active |
| F-014 | Today restriction until end-of-day closing | `RestrictTodayReport` on 30 routes | account flag | Active |
| F-015 | Loading overlay on filter submit, toast system | shell | – | Active |
| F-016 | Sales list, filters, search, pagination | `/sales` | `sales.index` | Active |
| F-017 | Sale detail and receipt JSON | `/sales/{id}`, `/sales/{id}/receipt` | `sales.index` | Active |
| F-018 | Summary Sales | `/summary-sales` | `summarySales.index` | Active |
| F-019 | Item Sales | `/item-sales` | `itemSales.index` | Active |
| F-020 | No Sales | `/no-sales` | `noSales.index` | Active (see FUNC-06: controller class-name case) |
| F-021 | No Sales Receipt Detail | `reports/no-sales-receipt-detail` | `reports.noSalesReceiptDetail` | Active |
| F-022 | Void Item | `reports/void` | `reports.void` | Active |
| F-023 | Void Check, Void Check Detail | `reports/void/check`, `check-detail` | `reports.voidCheck`, `reports.voidCheckDetail` | Active |
| F-024 | Void Payment | `reports/void/payment` | `reports.voidPayment` | Active |
| F-025 | Pre Order Void | `reports/void/pre-order` | `reports.preOrderVoid` | Active |
| F-026 | Daily Category Sales | `reports/daily-category` | `reports.dailyCategory` | Active (cached) |
| F-027 | Daily Hour Sales | `reports/daily-hour` | `reports.dailyHour` | Active (cached) |
| F-028 | Daily Item Count | `reports/daily-item-count` | `reports.dailyItemCount` | Active (cached) |
| F-029 | Activity Logs (Quinos activity) | `reports/activity-log` | `reports.activityLog` | Active |
| F-030 | Cashier Shift | `reports/cashier-shift` | `reports.cashierShift` | Active |
| F-031 | Opening Day | `reports/opening-day` | `reports.openingDay` | Active |
| F-032 | Order Board | `reports/order-board` | `reports.orderBoard` | Active |
| F-033 | Sales Forecast | `reports/sales-forecast` | `reports.salesForecast` | Active |
| F-034 | Market List | `reports/market-list` | `reports.marketList` | Active |
| F-035 | Recipes Report and export | `reports/recipe`, `/export` | `reports.recipe` | Active |
| F-036 | Recipes Board and export | `reports/recipe-board`, `/export` | `reports.recipe-board` | Active |
| F-037 | Item Engineering (cost, margin, menu engineering), item drill-down, export | `reports/item-engineering*` | `reports.itemEngineering` | Active |
| F-038 | Menu Cost Alerts: history, create/preview, send/retry/resend, status/assign | `reports/menu-cost-alerts*` | four separate permissions | Active |
| F-039 | Menu Cost Alert settings and policies | `settings/menu-cost-alert*` | `settings.menuCostAlert` | Active |
| F-040 | Menu Cost recipients | `settings/menu-cost-alert/recipients*` | `settings.menuCostAlert.recipients` | Active |
| F-041 | Daily cost alert settings, test send, manual run | `settings/cost-alert*` | `settings.costAlert` | Active |
| F-042 | Production Summary | `reports/production-summary` | `reports.productionSummary` (+ `productionDetail` for costs) | Active |
| F-043 | Production Card list and card | `reports/production-card*` | `reports.productionCard.index` / `.show` | Active |
| F-044 | Production Detail and export | `reports/production-detail*` | `reports.productionDetail` | Active |
| F-045 | Production card Excel | `reports/production-card/{id}/export` | `reports.productionCard.show` | Active |
| F-046 | Purchase Summary | `reports/purchase-summary` | `reports.purchaseSummary` | Active |
| F-047 | Purchase Detail | `reports/purchase-detail` | `reports.purchaseDetail` | Active |
| F-048 | Purchase Detail by Partner | `reports/purchase-detail-partner` | `reports.purchaseDetailPartner` | Active |
| F-049 | Consumption DI and export | `reports/consumption-detail-invoice*` | `reports.consumptionDetailInvoice` | Active |
| F-050 | Consumption WH and export | `reports/consumption-warehouse*` | `reports.consumptionWarehouse` | Active |
| F-051 | Transfer Detail | `reports/transfer-detail` | `reports.transferDetail` | Active |
| F-052 | Physical Stock Count Summary | `reports/physical-stock-count-summary` | `reports.physicalStockCountSummary` | Active |
| F-053 | Waste Summary | `reports/waste-summary` | `reports.wasteSummary` | Active |
| F-054 | Stock Counts: web review, approve, reject; mobile API create, lines, submit, delete | `stock/counts*`, `api/stock-counts*` | web `stock.counts.index` / `stock.approve`; API **none** (SEC-04) | Active |
| F-055 | Excel exports (XLSX) for sales and report pages | `*/export` (14 routes) | the report's permission | Active |
| F-056 | Thermal print views (receipt, item sales, summary sales, test page) | `print/*` (GET) | the report's permission / `settings.printer` | Active (browser printing only) |
| F-057 | Auto-cut command to a network printer | `POST print/cut/{station}` | `settings.printer` | Active, **not exercised** (physical printer) |
| F-058 | Kitchen report and bill workbooks | `kitchen/reports/*/export` | `kitchen.analytics.view` + `kitchen.analytics.export` | Active |
| F-059 | Email-a-report button on report pages | `x-email-report-button` → `POST reports/email` | `reports.email` + report permission | Active |
| F-060 | Email Reports page (send Excel by email) | `reports/email` | `reports.email` | Active |
| F-061 | Scheduled report emails: list, create, edit, toggle, delete, history, run now | `settings/report-schedule*` | `settings.reportSchedule` | Active |
| F-062 | Scheduler: `reports:email-scheduled` every 5 min, `cost:check-daily` every 30 min, `menu-cost:run` every 10 min | `routes/console.php` | – | Active (not run in this audit) |
| F-063 | Microsoft Graph mail transport, mail-failure log | – | – | Active (no real mail sent in this audit) |
| F-064 | Smart report cache: monitor, entries, health, history, policies, config tabs | `settings/report-cache` | `settings.reportCache` | Active |
| F-065 | Cache actions: refresh, clear, prune, warming, policy | `POST settings/report-cache/*`, `reports/cache/refresh` | `settings.reportCache` | Active |
| F-066 | Cache warming and pruning schedule | `reports:warm-cache`, `reports:prune-cache` | – | Active |
| F-067 | Staff settings: list, create, update, delete | `settings/staff*` | `settings.staff` | Active |
| F-068 | Security settings: grant and revoke permissions | `settings/security*` | `settings.security` | Active |
| F-069 | Page activity log (portal visits, errors) | `settings/page-logs` | `settings.pageLog` | Active |
| F-070 | Printer stations and receipt logo | `settings/printer*` | `settings.printer` | Active |
| F-071 | Log Viewer (opcodes/log-viewer) | `log-viewer*` | `log-viewer.index` via gate | Active |
| F-072 | Staff audit log (`staff_audit_logs`) | written by stock counts, kitchen actions, raw evidence | – | Partial: staff and permission changes are not written (SEC-02) |
| F-073 | Branding (name, favicon, logos) | `config/brand.php`, `partials/favicon` | – | Active |
| F-074 | App version display (v1.1.4) | footer | – | Active |
| F-075 | Health check `/up` | `/up` | public | Active |
| F-076 | Public ticket form | `tickets/create`, `POST tickets` | **public** | Active (SEC-01) |
| F-077 | Public ticket status lookup | `tickets/status` | **public** | Active (SEC-05) |
| F-078 | Ticket management: list, show, reply, status, assign | `support/tickets*` | `support.tickets.index` | Active |
| F-079 | Kitchen Operations Overview | `/kitchen` | `kitchen.exceptions.view` | Active |
| F-080 | Kitchen Analytics and earlier unresolved work | `kitchen/analytics*` | `kitchen.analytics.view` (+ 5 detail permissions) | Active |
| F-081 | Kitchen Reports hub, 13 reports, Order Journey per bill | `kitchen/reports*` | `kitchen.analytics.view` | Active |
| F-082 | Exception Centre: list, detail, take, assign, notes, status, link, recurrence, suggestions | `kitchen/exceptions*` | `kitchen.exceptions.view/work/decide` | Active |
| F-083 | Exception rules (no-preparation categories) | `kitchen/rules*` | `kitchen.exceptions.rules` | Active |
| F-084 | Incident reports (staff statements) | `kitchen/incidents*` | `kitchen.incidents.create` | Active |
| F-085 | Order Investigation: search, bill investigation | `kitchen/investigation*` | `kitchen.investigation.view` | Active |
| F-086 | Raw snapshot evidence (audited) | `kitchen/investigation/raw/*` | `kitchen.investigation.raw` | Active |
| F-087 | Live Kitchen Monitor: supervisor, station, history, screen mode, feed | `kitchen/monitor*` | `kitchen.monitor.station` / `.all` | Active |
| F-088 | Station actions: acknowledge, progress, receipts, correct | `POST kitchen/monitor/*` | `kitchen.monitor.acknowledge/prepare/complete/correct` | Active |
| F-089 | Monitor settings and station staff | `kitchen/monitor/settings`, `stations/{s}/staff*` | `kitchen.monitor.configure` | Active |
| F-090 | Expo Display, Expo coordination, feed | `kitchen/expo*` | `kitchen.expo.view` / `.supervise` | Active |
| F-091 | Pass collection and Runner, actions, outcome, feeds | `kitchen/expo/collection*`, `kitchen/service*` | `kitchen.service.*` | Active |
| F-092 | Recovery Centre: request, review, authorise, preview, document, outcome | `kitchen/recovery*` | `kitchen.recovery.*` | Active (paper printing disabled, D-4) |
| F-093 | Stations: create, edit, publish, discard, status, printers | `kitchen/stations*` | `kitchen.stations.view/manage` | Active |
| F-094 | Printer inventory and printer classification | `kitchen/printers*` | `kitchen.stations.view/manage` | Active |
| F-095 | Routing diagnostics, routing matrix, routing rules (draft, apply, remove) | `kitchen/routing*` | `kitchen.stations.view/manage` | Active |
| F-096 | System Health (collector) | `kitchen/health` | `kitchen.health.view` | Active |
| F-097 | Collector and integrity check (`kitchen:collect`, `kitchen:check` every minute) | scheduler | – | Gated: `KITCHEN_COLLECTOR_ENABLED`, `KITCHEN_EXCEPTION_DETECTION_ENABLED` (both default off) |
| F-098 | Kitchen simulator (verify, analytics) | `kitchen:simulate` | – | Development only (`KITCHEN_SIMULATION=1`) |
| F-099 | Error pages 403, 404, 419, 500, 504 (Blade, mascot) | exception handler | – | Active |
| F-100 | Maintenance page 503 (self-contained) and "report preparing" page | `errors/503`, `errors/report-preparing` | – | Active |
| F-101 | Static error pages 400–530 (untracked, Indonesian, "Gundaling Farmstead") | exception handler picks `errors::4xx.html` | – | **Untracked, but already active for 400, 401, 405, 429, 502 and others** (ERR-01) |

## 4. Disabled, experimental and unfinished features

Nothing here was activated during the audit.

| # | Item | Where | State found |
|---|---|---|---|
| D-1 | Kitchen collector | `KITCHEN_COLLECTOR_ENABLED` (default false) | Off unless enabled in `.env` (not inspected) |
| D-2 | Exception detection | `KITCHEN_EXCEPTION_DETECTION_ENABLED` (default false) | Off by default |
| D-3 | Live Quinos lookup in Order Investigation | `kitchen.investigation.live_lookup_enabled => false` (hard-coded) | Disabled; the page says so |
| D-4 | Recovery physical printing | `KITCHEN_RECOVERY_PHYSICAL_PRINTING` (default false) | Disabled; recovery produces a document only |
| D-5 | Time-based service exceptions | `config/kitchen.php` (decision 2026-12-23) | Disabled (0) |
| D-6 | Preparation thresholds | `KITCHEN_MONITOR_PREP_WARNING/OVERDUE_SECONDS` = 0 | No thresholds until an approved standard exists |
| D-7 | Station operating mode default | `KITCHEN_MONITOR_OPERATING_MODE` = 1 (Observation Only) | All five stations are Observation Only on the copy |
| D-8 | Pending migration `2026_12_31_000002` (four analytics indexes) | `database/migrations/kitchen` | Pending; not applied (as instructed) |
| D-9 | Phase 7 (shadow monitoring) | roadmap | Not started |
| D-10 | Untracked static error pages and assets (`resources/views/errors/*.html`, `errors/assets/`) | working tree, dated 2026-12-25 03:50 | Not committed, but picked up by Laravel at runtime (ERR-01) |
| D-11 | Stock Laravel `welcome.blade.php`, old `dashboard.blade.php`, `components/kpi.blade.php` | `resources/views` | Dead views (never rendered) |
| D-12 | `Reports/ReconciliationController` | `app/Http/Controllers/Reports` | No route: dead code |
| D-13 | `inspire` console command | `routes/console.php` | Framework sample |
| D-14 | Catalogue entries with no effect: `welcome`, `sales.receipt`, `print.receipt`, `print.itemSales`, `print.summarySales`, `print.test` | Security Settings | Shown as grantable, but no check uses them (SEC-06) |

## 5. Permission catalogue entries not checked by route middleware

Checked by script. These are checked inside controllers, except where noted:

- `kitchen.analytics.allStations`, `.details`, `.diagnostics`, `.export`, `.performance`
- `kitchen.monitor.cancel_ack`, `.complete`, `.prepare`
- `kitchen.recovery.authorise`, `.confirm`, `.handoff`, `.override`, `.review`
- `kitchen.service.collect`, `.direct_override`, `.handover`, `.history`, `.return`, `.serve`, `.shared_screen`, `.view_all`
- `log-viewer.index` (checked by the Log Viewer gate)

These have **no check anywhere** (D-14): `welcome`, `sales.receipt`, `print.receipt`, `print.itemSales`, `print.summarySales`, `print.test`.

## 6. Every route with its permission

This table was generated from `route:list --json`. **Permission (effective)** is the permission actually checked after `CheckRoutePermission` maps sub-actions to their parent. "Referenced by a test" means the route name or path appears in `tests/`. It does not mean every branch is tested.

#### Shell, authentication, framework (8 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| ANY | `/` | **public** | – | – | Y |
| GET | `/login` | **public** | – | – | Y |
| POST | `/login` | **public** | – | throttle login | Y |
| POST | `/logout` | **public** | – | – | Y |
| GET | `/sanctum/csrf-cookie` | **public** | – | – | n/a |
| GET | `/storage/{path}` | **public** | – | – | Y |
| GET | `/up` | **public** | – | – | **no** |
| GET | `/welcome` | login | – | – | Y |

#### Public support tickets (no login) (4 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| POST | `/tickets` | **public** | – | – | Y |
| GET | `/tickets/create` | **public** | – | – | **no** |
| GET | `/tickets/status` | **public** | – | – | **no** |
| POST | `/tickets/status` | **public** | – | – | **no** |

#### Sales and daily reports (30 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| GET | `/dashboard` | login | `dashboard` | today lock | Y |
| GET | `/item-sales` | login | `itemSales.index` | today lock | Y |
| GET | `/item-sales/export` | login | `itemSales.index` | today lock | Y |
| GET | `/no-sales` | login | `noSales.index` | today lock | Y |
| GET | `/no-sales/export` | login | `noSales.index` | today lock | Y |
| POST | `/print/cut/{station}` | login | `settings.printer` | – | **no** |
| GET | `/print/item-sales` | login | `itemSales.index` | – | **no** |
| GET | `/print/receipt/{invoiceId}` | login | `sales.index` | – | Y |
| GET | `/print/summary-sales` | login | `summarySales.index` | – | Y |
| GET | `/print/test/{station}` | login | `settings.printer` | – | **no** |
| GET | `/reports/activity-log` | login | `reports.activityLog` | today lock | Y |
| GET | `/reports/cashier-shift` | login | `reports.cashierShift` | today lock | **no** |
| GET | `/reports/daily-category` | login | `reports.dailyCategory` | today lock | Y |
| GET | `/reports/daily-hour` | login | `reports.dailyHour` | today lock | Y |
| GET | `/reports/daily-item-count` | login | `reports.dailyItemCount` | today lock | Y |
| GET | `/reports/no-sales-receipt-detail` | login | `reports.noSalesReceiptDetail` | today lock | **no** |
| GET | `/reports/opening-day` | login | `reports.openingDay` | today lock | **no** |
| GET | `/reports/order-board` | login | `reports.orderBoard` | today lock | Y |
| GET | `/reports/sales-forecast` | login | `reports.salesForecast` | today lock | **no** |
| GET | `/reports/void` | login | `reports.void` | today lock | Y |
| GET | `/reports/void/check` | login | `reports.voidCheck` | today lock | Y |
| GET | `/reports/void/check-detail` | login | `reports.voidCheckDetail` | today lock | **no** |
| GET | `/reports/void/payment` | login | `reports.voidPayment` | today lock | Y |
| GET | `/reports/void/pre-order` | login | `reports.preOrderVoid` | today lock | Y |
| GET | `/sales` | login | `sales.index` | today lock | Y |
| GET | `/sales/export` | login | `sales.index` | today lock | Y |
| GET | `/sales/{invoiceId}` | login | `sales.index` | today lock | Y |
| GET | `/sales/{invoice_id}/receipt` | login | `sales.index` | today lock | Y |
| GET | `/summary-sales` | login | `summarySales.index` | today lock | Y |
| GET | `/summary-sales/export` | login | `summarySales.index` | today lock | Y |

#### Email and report cache (3 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| POST | `/reports/cache/refresh` | login | `settings.reportCache` | throttle report-cache | Y |
| GET | `/reports/email` | login | `reports.email` | – | Y |
| POST | `/reports/email` | login | `reports.email` | throttle 10,1 | Y |

#### Menu, recipes and cost (18 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| GET | `/reports/item-engineering` | login | `reports.itemEngineering` | – | Y |
| GET | `/reports/item-engineering/export` | login | `reports.itemEngineering` | – | Y |
| GET | `/reports/item-engineering/item/{id}` | login | `reports.itemEngineering` | – | Y |
| GET | `/reports/market-list` | login | `reports.marketList` | today lock | Y |
| POST | `/reports/menu-cost-alerts` | login | `reports.menuCostAlerts.create` | throttle 20,1 | Y |
| GET | `/reports/menu-cost-alerts` | login | `reports.menuCostAlerts` | – | Y |
| POST | `/reports/menu-cost-alerts/preview` | login | `reports.menuCostAlerts.create` | throttle 20,1 | Y |
| GET | `/reports/menu-cost-alerts/{alert}` | login | `reports.menuCostAlerts` | – | Y |
| POST | `/reports/menu-cost-alerts/{alert}/assign` | login | `reports.menuCostAlerts.manage` | – | Y |
| GET | `/reports/menu-cost-alerts/{alert}/email` | login | `reports.menuCostAlerts` | – | Y |
| POST | `/reports/menu-cost-alerts/{alert}/resend` | login | `reports.menuCostAlerts.send` | throttle 20,1 | Y |
| POST | `/reports/menu-cost-alerts/{alert}/retry` | login | `reports.menuCostAlerts.send` | throttle 20,1 | Y |
| POST | `/reports/menu-cost-alerts/{alert}/send` | login | `reports.menuCostAlerts.send` | throttle 20,1 | Y |
| POST | `/reports/menu-cost-alerts/{alert}/status` | login | `reports.menuCostAlerts.manage` | – | Y |
| GET | `/reports/recipe` | login | `reports.recipe` | today lock | **no** |
| GET | `/reports/recipe-board` | login | `reports.recipe-board` | today lock | **no** |
| GET | `/reports/recipe-board/export` | login | `reports.recipe-board` | today lock | **no** |
| GET | `/reports/recipe/export` | login | `reports.recipe` | today lock | Y |

#### Production (6 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| GET | `/reports/production-card` | login | `reports.productionCard.index` | today lock | Y |
| GET | `/reports/production-card/{id}` | login | `reports.productionCard.show` | today lock | Y |
| GET | `/reports/production-card/{id}/export` | login | `reports.productionCard.show` | today lock | **no** |
| GET | `/reports/production-detail` | login | `reports.productionDetail` | today lock | Y |
| GET | `/reports/production-detail/export` | login | `reports.productionDetail` | today lock | Y |
| GET | `/reports/production-summary` | login | `reports.productionSummary` | today lock | Y |

#### Purchasing and inventory (14 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| GET | `/reports/consumption-detail-invoice` | login | `reports.consumptionDetailInvoice` | today lock | **no** |
| GET | `/reports/consumption-detail-invoice/export` | login | `reports.consumptionDetailInvoice` | today lock | Y |
| GET | `/reports/consumption-warehouse` | login | `reports.consumptionWarehouse` | today lock | **no** |
| GET | `/reports/consumption-warehouse/export` | login | `reports.consumptionWarehouse` | today lock | Y |
| GET | `/reports/physical-stock-count-summary` | login | `reports.physicalStockCountSummary` | today lock | **no** |
| GET | `/reports/purchase-detail` | login | `reports.purchaseDetail` | today lock | **no** |
| GET | `/reports/purchase-detail-partner` | login | `reports.purchaseDetailPartner` | today lock | **no** |
| GET | `/reports/purchase-summary` | login | `reports.purchaseSummary` | today lock | **no** |
| GET | `/reports/transfer-detail` | login | `reports.transferDetail` | today lock | **no** |
| GET | `/reports/waste-summary` | login | `reports.wasteSummary` | today lock | Y |
| GET | `/stock/counts` | login | `stock.counts.index` | – | Y |
| GET | `/stock/counts/{id}` | login | `stock.counts.index` | – | Y |
| POST | `/stock/counts/{id}/approve` | login | `stock.approve` | – | **no** |
| POST | `/stock/counts/{id}/reject` | login | `stock.approve` | – | **no** |

#### Settings, staff, security, support (45 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| GET | `/settings/change-password` | login | – | – | Y |
| POST | `/settings/change-password` | login | – | throttle 10,1 | Y |
| GET | `/settings/cost-alert` | login | `settings.costAlert` | – | **no** |
| PUT | `/settings/cost-alert` | login | `settings.costAlert` | – | **no** |
| POST | `/settings/cost-alert/run` | login | `settings.costAlert` | – | **no** |
| POST | `/settings/cost-alert/test` | login | `settings.costAlert` | – | Y |
| GET | `/settings/menu-cost-alert` | login | `settings.menuCostAlert` | – | Y |
| PUT | `/settings/menu-cost-alert` | login | `settings.menuCostAlert` | – | Y |
| POST | `/settings/menu-cost-alert/policies` | login | `settings.menuCostAlert` | – | Y |
| DELETE | `/settings/menu-cost-alert/policies/{policy}` | login | `settings.menuCostAlert` | – | **no** |
| GET | `/settings/menu-cost-alert/recipients` | login | `settings.menuCostAlert.recipients` | – | **no** |
| POST | `/settings/menu-cost-alert/recipients` | login | `settings.menuCostAlert.recipients` | – | **no** |
| PUT | `/settings/menu-cost-alert/recipients/{group}` | login | `settings.menuCostAlert.recipients` | – | Y |
| DELETE | `/settings/menu-cost-alert/recipients/{group}` | login | `settings.menuCostAlert.recipients` | – | Y |
| GET | `/settings/page-logs` | login | `settings.pageLog` | – | **no** |
| GET | `/settings/printer` | login | `settings.printer` | – | Y |
| POST | `/settings/printer/logo` | login | `settings.printer` | – | **no** |
| POST | `/settings/printer/stations` | login | `settings.printer` | – | **no** |
| PUT | `/settings/printer/stations/{station}` | login | `settings.printer` | – | **no** |
| DELETE | `/settings/printer/stations/{station}` | login | `settings.printer` | – | **no** |
| GET | `/settings/report-cache` | login | `settings.reportCache` | – | Y |
| POST | `/settings/report-cache/clear` | login | `settings.reportCache` | throttle report-cache | Y |
| POST | `/settings/report-cache/policy` | login | `settings.reportCache` | throttle report-cache | Y |
| POST | `/settings/report-cache/prune` | login | `settings.reportCache` | throttle report-cache-prune | Y |
| POST | `/settings/report-cache/warming` | login | `settings.reportCache` | throttle report-cache | Y |
| GET | `/settings/report-schedule` | login | `settings.reportSchedule` | – | **no** |
| POST | `/settings/report-schedule` | login | `settings.reportSchedule` | – | **no** |
| GET | `/settings/report-schedule/create` | login | `settings.reportSchedule` | – | **no** |
| GET | `/settings/report-schedule/history` | login | `settings.reportSchedule` | – | Y |
| PUT | `/settings/report-schedule/{schedule}` | login | `settings.reportSchedule` | – | **no** |
| DELETE | `/settings/report-schedule/{schedule}` | login | `settings.reportSchedule` | – | **no** |
| GET | `/settings/report-schedule/{schedule}/edit` | login | `settings.reportSchedule` | – | Y |
| POST | `/settings/report-schedule/{schedule}/run` | login | `settings.reportSchedule` | throttle 5,1 | **no** |
| PATCH | `/settings/report-schedule/{schedule}/toggle` | login | `settings.reportSchedule` | – | **no** |
| GET | `/settings/security` | login | `settings.security` | – | Y |
| PUT | `/settings/security/{staffUser}` | login | `settings.security` | – | **no** |
| GET | `/settings/staff` | login | `settings.staff` | – | **no** |
| POST | `/settings/staff` | login | `settings.staff` | – | **no** |
| PUT | `/settings/staff/{staffUser}` | login | `settings.staff` | – | **no** |
| DELETE | `/settings/staff/{staffUser}` | login | `settings.staff` | – | **no** |
| GET | `/support/tickets` | login | `support.tickets.index` | – | Y |
| GET | `/support/tickets/{ticket}` | login | `support.tickets.index` | – | Y |
| PATCH | `/support/tickets/{ticket}/assign` | login | `support.tickets.index` | – | **no** |
| POST | `/support/tickets/{ticket}/reply` | login | `support.tickets.index` | – | **no** |
| PATCH | `/support/tickets/{ticket}/status` | login | `support.tickets.index` | – | **no** |

#### Kitchen Operations (77 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| GET | `/kitchen` | login | `kitchen.exceptions.view` | – | Y |
| GET | `/kitchen/analytics` | login | `kitchen.analytics.view` | throttle kitchen-analytics | Y |
| GET | `/kitchen/analytics/earlier` | login | `kitchen.analytics.view` | throttle kitchen-analytics | Y |
| GET | `/kitchen/exceptions` | login | `kitchen.exceptions.view` | – | Y |
| GET | `/kitchen/exceptions/{exception}` | login | `kitchen.exceptions.view` or `kitchen.incidents.create` | – | Y |
| POST | `/kitchen/exceptions/{exception}/assign` | login | `kitchen.exceptions.work` or `kitchen.exceptions.decide` | – | Y |
| POST | `/kitchen/exceptions/{exception}/link` | login | `kitchen.exceptions.decide` | – | Y |
| POST | `/kitchen/exceptions/{exception}/notes` | login | `kitchen.exceptions.work` or `kitchen.exceptions.decide` | – | Y |
| POST | `/kitchen/exceptions/{exception}/recurrence` | login | `kitchen.exceptions.decide` | – | Y |
| POST | `/kitchen/exceptions/{exception}/status` | login | `kitchen.exceptions.work` or `kitchen.exceptions.decide` | – | Y |
| POST | `/kitchen/exceptions/{exception}/suggestions/{suggestion}` | login | `kitchen.exceptions.work` or `kitchen.exceptions.decide` | – | Y |
| POST | `/kitchen/exceptions/{exception}/take` | login | `kitchen.exceptions.work` or `kitchen.exceptions.decide` | – | Y |
| GET | `/kitchen/expo` | login | `kitchen.expo.view` or `kitchen.expo.supervise` | – | Y |
| GET | `/kitchen/expo/collection` | login | `kitchen.service.view` or `kitchen.service.correct` | – | Y |
| GET | `/kitchen/expo/collection/feed` | login | `kitchen.service.view` or `kitchen.service.correct` | throttle kitchen-service-feed | Y |
| GET | `/kitchen/expo/coordination` | login | `kitchen.expo.supervise` | – | Y |
| GET | `/kitchen/expo/feed` | login | `kitchen.expo.view` or `kitchen.expo.supervise` | throttle kitchen-expo-feed | Y |
| GET | `/kitchen/health` | login | `kitchen.health.view` | – | Y |
| GET | `/kitchen/incidents` | login | `kitchen.incidents.create` or `kitchen.exceptions.view` | – | Y |
| POST | `/kitchen/incidents` | login | `kitchen.incidents.create` | throttle 20,1 | Y |
| GET | `/kitchen/incidents/new` | login | `kitchen.incidents.create` | – | Y |
| GET | `/kitchen/investigation` | login | `kitchen.investigation.view` | – | Y |
| GET | `/kitchen/investigation/bills/{salesId}` | login | `kitchen.investigation.view` | – | Y |
| GET | `/kitchen/investigation/raw/{type}/{id}` | login | `kitchen.investigation.raw` | – | Y |
| GET | `/kitchen/monitor` | login | `kitchen.monitor.station` or `kitchen.monitor.all` | – | Y |
| POST | `/kitchen/monitor/acknowledge` | login | `kitchen.monitor.acknowledge` | throttle kitchen-monitor-ack | Y |
| POST | `/kitchen/monitor/correct` | login | `kitchen.monitor.correct` | throttle kitchen-monitor-action | Y |
| GET | `/kitchen/monitor/feed` | login | `kitchen.monitor.station` or `kitchen.monitor.all` | throttle kitchen-monitor-feed | Y |
| GET | `/kitchen/monitor/history` | login | `kitchen.monitor.station` or `kitchen.monitor.all` | – | Y |
| POST | `/kitchen/monitor/progress` | login | `kitchen.monitor.station` or `kitchen.monitor.all` | throttle kitchen-monitor-action | Y |
| POST | `/kitchen/monitor/receipts` | login | `kitchen.monitor.station` or `kitchen.monitor.all` | throttle kitchen-monitor-receipts | Y |
| GET | `/kitchen/monitor/settings` | login | `kitchen.monitor.configure` | – | Y |
| POST | `/kitchen/monitor/settings` | login | `kitchen.monitor.configure` | – | Y |
| GET | `/kitchen/monitor/stations/{station}` | login | `kitchen.monitor.station` or `kitchen.monitor.all` | – | Y |
| POST | `/kitchen/monitor/stations/{station}/staff` | login | `kitchen.monitor.configure` | – | Y |
| POST | `/kitchen/monitor/stations/{station}/staff/{assignment}/remove` | login | `kitchen.monitor.configure` | – | **no** |
| GET | `/kitchen/printers` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| GET | `/kitchen/printers/{printerId}` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/printers/{printerId}/classification` | login | `kitchen.stations.manage` | throttle 30,1 | Y |
| GET | `/kitchen/recovery` | login | `kitchen.recovery.view` | – | Y |
| GET | `/kitchen/recovery/attempts/{attempt}` | login | `kitchen.recovery.view` | – | Y |
| GET | `/kitchen/recovery/attempts/{attempt}/document` | login | `kitchen.recovery.view` | – | Y |
| POST | `/kitchen/recovery/attempts/{attempt}/{action}` | login | `kitchen.recovery.view` | throttle kitchen-recovery | Y |
| GET | `/kitchen/recovery/orders/{order}/stations/{station}` | login | `kitchen.recovery.view` | – | Y |
| POST | `/kitchen/recovery/orders/{order}/stations/{station}` | login | `kitchen.recovery.request` | throttle kitchen-recovery | Y |
| GET | `/kitchen/recovery/orders/{order}/stations/{station}/preview` | login | `kitchen.recovery.view` | – | Y |
| GET | `/kitchen/reports` | login | `kitchen.analytics.view` | throttle kitchen-analytics | Y |
| GET | `/kitchen/reports/journey/{bill}` | login | `kitchen.analytics.view` | throttle kitchen-analytics | Y |
| GET | `/kitchen/reports/journey/{bill}/export` | login | `kitchen.analytics.view` and `kitchen.analytics.export` (controller); bill workbook also `kitchen.analytics.details` | throttle kitchen-export | Y |
| GET | `/kitchen/reports/{report}` | login | `kitchen.analytics.view` | throttle kitchen-analytics | Y |
| GET | `/kitchen/reports/{report}/export` | login | `kitchen.analytics.view` and `kitchen.analytics.export` (controller); bill workbook also `kitchen.analytics.details` | throttle kitchen-export | Y |
| GET | `/kitchen/routing` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| GET | `/kitchen/routing-matrix` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/routing-matrix/draft` | login | `kitchen.stations.manage` | throttle 30,1 | Y |
| GET | `/kitchen/routing-rules` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/routing-rules` | login | `kitchen.stations.manage` | throttle 30,1 | Y |
| GET | `/kitchen/routing-rules/apply` | login | `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/routing-rules/apply` | login | `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/routing-rules/{rule}/remove` | login | `kitchen.stations.manage` | – | Y |
| GET | `/kitchen/rules` | login | `kitchen.exceptions.rules` | – | Y |
| POST | `/kitchen/rules` | login | `kitchen.exceptions.rules` | – | Y |
| GET | `/kitchen/rules/category-preview` | login | `kitchen.exceptions.rules` | – | Y |
| POST | `/kitchen/rules/{rule}/deactivate` | login | `kitchen.exceptions.rules` | – | Y |
| GET | `/kitchen/service` | login | `kitchen.service.view` or `kitchen.service.correct` | – | Y |
| POST | `/kitchen/service/actions` | login | `kitchen.service.view` or `kitchen.service.correct` | throttle kitchen-service-action | Y |
| POST | `/kitchen/service/actions/outcome` | login | `kitchen.service.view` or `kitchen.service.correct` | throttle kitchen-service-feed | Y |
| GET | `/kitchen/service/feed` | login | `kitchen.service.view` or `kitchen.service.correct` | throttle kitchen-service-feed | Y |
| GET | `/kitchen/stations` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/stations` | login | `kitchen.stations.manage` | throttle 30,1 | Y |
| GET | `/kitchen/stations/{station}` | login | `kitchen.stations.view` or `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/stations/{station}` | login | `kitchen.stations.manage` | – | Y |
| GET | `/kitchen/stations/{station}/apply` | login | `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/stations/{station}/apply` | login | `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/stations/{station}/discard` | login | `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/stations/{station}/printers` | login | `kitchen.stations.manage` | – | Y |
| POST | `/kitchen/stations/{station}/printers/{assignment}/remove` | login | `kitchen.stations.manage` | – | **no** |
| POST | `/kitchen/stations/{station}/status` | login | `kitchen.stations.manage` | – | Y |

#### Mobile/API (Sanctum-free staff token) (14 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| POST | `/api/auth/login` | **public** | – | throttle login | n/a |
| POST | `/api/auth/logout` | staff API token | – | – | n/a |
| GET | `/api/auth/me` | staff API token | – | – | n/a |
| GET | `/api/items` | staff API token | – | – | n/a |
| GET | `/api/items/{id}` | staff API token | – | – | n/a |
| GET | `/api/stock-counts` | staff API token | – | – | n/a |
| POST | `/api/stock-counts` | staff API token | – | – | n/a |
| GET | `/api/stock-counts/{id}` | staff API token | – | – | n/a |
| DELETE | `/api/stock-counts/{id}` | staff API token | – | – | n/a |
| POST | `/api/stock-counts/{id}/lines` | staff API token | – | – | n/a |
| PUT | `/api/stock-counts/{id}/lines/{lineId}` | staff API token | – | – | n/a |
| DELETE | `/api/stock-counts/{id}/lines/{lineId}` | staff API token | – | – | n/a |
| POST | `/api/stock-counts/{id}/submit` | staff API token | – | – | n/a |
| GET | `/api/warehouses` | staff API token | – | – | n/a |

#### Log Viewer (package) (15 routes)

| Method | URI | Auth | Permission (effective) | Guards | Referenced by a test |
|---|---|---|---|---|---|
| POST | `/log-viewer/api/clear-cache-all` | log-viewer gate | – | – | n/a |
| POST | `/log-viewer/api/delete-multiple-files` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/api/files` | log-viewer gate | – | – | n/a |
| DELETE | `/log-viewer/api/files/{fileIdentifier}` | log-viewer gate | – | – | n/a |
| POST | `/log-viewer/api/files/{fileIdentifier}/clear-cache` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/api/files/{fileIdentifier}/download` | log-viewer gate | – | signed URL | n/a |
| GET | `/log-viewer/api/files/{fileIdentifier}/download/request` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/api/folders` | log-viewer gate | – | – | n/a |
| DELETE | `/log-viewer/api/folders/{folderIdentifier}` | log-viewer gate | – | – | n/a |
| POST | `/log-viewer/api/folders/{folderIdentifier}/clear-cache` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/api/folders/{folderIdentifier}/download` | log-viewer gate | – | signed URL | n/a |
| GET | `/log-viewer/api/folders/{folderIdentifier}/download/request` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/api/hosts` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/api/logs` | log-viewer gate | – | – | n/a |
| GET | `/log-viewer/{view?}` | login | – | – | n/a |
