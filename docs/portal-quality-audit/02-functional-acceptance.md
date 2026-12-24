# 02. Functional acceptance

## How features were tested

All testing was isolated and used synthetic data:

- no production;
- no Quinos (neither the local copy `db_gundaling` nor the server);
- no writes to the populated application database;
- no real mail (array mailer and fake Graph transport only);
- no physical printing.

| Code | Evidence source |
|---|---|
| **S** | Full test suite: **1,109 tests, 28,247 assertions, OK, 1 skipped, 6 min 11 s**, in-memory SQLite with synthetic Quinos fixtures. The test class is named. |
| **R** | Phase 6E render. Every portal GET route was requested as administrator, a no-permission account, a today-restricted account and anonymous, on the synthetic Quinos fixture. Kitchen pages were rendered on the masked kitchen copy as ten personas (`08`). |
| **W** | Phase 6E write workflows (`WorkflowAuditTest`): staff CRUD, grants, self-lockout, printer stations, schedules, tickets, stock state machine. |
| **K** | Kitchen simulators: `kitchen:simulate verify` (169 checks, 0 failed) and analytics (57 checks, 0 failed), with `KITCHEN_SIMULATION=1` on disposable databases. |
| **B** | Browser: headless Edge screenshots and probe (`05`). |
| **C** | Code reading only. Never counted as a pass. |

**Result definitions**

| Result | Meaning |
|---|---|
| **PASS** | The main function was exercised by S, R, W, K or B, and no defect was found. |
| **PARTIAL** | Some parts pass, but at least one part fails (the finding is named) or could not be tested (the note says which). |
| **FAIL** | The feature does not do its job as delivered. |
| **NOT TESTED** | Not exercised in this audit, and there is no dedicated automated test. A route that only appears in a "route exists" list in a test counts as not tested. |
| **NOT APPLICABLE** | Disabled by design, not built, or development-only infrastructure (section 3). |

**Why 21 report pages are NOT TESTED**

- The synthetic Quinos fixture holds the sales tables only.
- Rendering those pages fails with "no such table / column" (for example `tbl_recipes`, `v_purchase_card`, `sl.serviceCharge`). The fixture lacks the table; the application did not fail.
- They need the real Quinos schema, which this audit was not allowed to touch.
- They are listed as **NOT TESTED (fixture)**. Run them against a Quinos copy in a later, approved session.

## Results

| F-ID | Feature | Result | Evidence | Notes / findings |
|---|---|---|---|---|
| F-001 | Login, layered throttle, HTTPS cookies | PASS | S `LoginSecurityTest` (15), `HttpsProxyTest` (21); R login 200 with CSRF token; B | A11Y-02: labels not tied to inputs |
| F-002 | Logout | PASS | S `LoginSecurityTest` | – |
| F-003 | Change own password | PARTIAL | R 200; S `NavigationTest` (page only) | The submit was **not tested**: no 6E workflow, no suite test |
| F-004 | Session guard (inactive or deleted account) | PASS | W: deactivated and deleted mid-session both redirect to login | – |
| F-005 | Mobile stock-count API login | PARTIAL | S `LoginSecurityTest` (API throttle) | SEC-04: plaintext token, no expiry; `me`/`logout` not exercised |
| F-006 | Cloudflare proxy trust, two listeners | PARTIAL | S `HttpsProxyTest` | Server listeners **NOT VERIFIED** (no Docker on this PC) |
| F-007 | Welcome page | PASS | R 200; S `WelcomeKitchenSectionTest` (8); B 17 widths | AS-05, AS-17 copy |
| F-008 | Seven desktop sidebar layouts | PASS | B: 14 shots, closed and open | – |
| F-009 | Menu organisation (3) | PASS | B | – |
| F-010 | Phone navigation (3) | PASS | B: drawer, bottom bar and pill, closed and open, light and dark | RESP-05 labels |
| F-011 | Light/dark toggle | PASS | B: every page in both themes | AS-11: a few unmapped shades in dark |
| F-012 | Navigation appearance panel | PARTIAL | B: every stored mode renders; S `NavigationTest` | The modes were set through `localStorage` by the harness. The panel's own controls were **not clicked**. |
| F-013 | Dashboard | PASS | R 200 (27 + 6 queries); S `DashboardReportTest` (13); B | AS-01, AS-02 contrast |
| F-014 | Today restriction | PASS | R: the restricted account is redirected to 2026-12-09 on 4 routes; S | AS-04: dialog button contrast |
| F-015 | Loading overlay and toasts | PARTIAL | B: toast and dialog rendered | The overlay on filter submit was **not triggered** in the browser |
| F-016 | Sales list, filters, search | PARTIAL | R 200, the no-match search handled; S `SalesReportsTest` (14) | **FUNC-07**: a reversed date range (end before start) silently shows Rp 0 and an empty list, with no message. An invalid date silently falls back. |
| F-017 | Sale detail and receipt JSON | PASS | R `sales/3001` and receipt 200; unknown id 404; S `SalesReportsTest` | AS-03 contrast |
| F-018 | Summary Sales | PASS | R 200 (33 + 24 queries); S `DashboardReportTest` | – |
| F-019 | Item Sales | NOT TESTED (fixture) | R 500 (`sl.serviceCharge` missing in the fixture) | Route existence only in S |
| F-020 | No Sales | NOT TESTED (fixture) | R 500 (fixture) | FUNC-06 class-name case risk (unverified) |
| F-021 | No Sales Receipt Detail | NOT TESTED (fixture) | R 500 (fixture) | – |
| F-022 | Void Item | NOT TESTED (fixture) | R 500 (fixture) | – |
| F-023 | Void Check and Void Check Detail | PARTIAL | R 200 for both | Rendered only; the numbers were not checked against a reference, and there is no suite test |
| F-024 | Void Payment | NOT TESTED (fixture) | R 500 (fixture) | – |
| F-025 | Pre Order Void | NOT TESTED (fixture) | R 500 (fixture) | – |
| F-026 | Daily Category Sales | PARTIAL | S `ReportCacheAdminTest` (CSV branch, route kept) | The page was not rendered: R 500 (fixture lacks `v_order`) |
| F-027 | Daily Hour Sales | PARTIAL | S `ExcelExportTest`, `ReportCacheAdminTest` | as F-026 |
| F-028 | Daily Item Count | PASS | S `ReportCacheDailyReportsTest` (requests the page) | – |
| F-029 | Activity Logs (Quinos) | NOT TESTED (fixture) | R 500 (fixture) | Name clash with the portal's "Activity Log" (`04`) |
| F-030 | Cashier Shift | NOT TESTED (fixture) | R 500 | – |
| F-031 | Opening Day | NOT TESTED (fixture) | R 500 | – |
| F-032 | Order Board | PASS | S `OrderBoardTest` (14) | R 500 only because the fixture lacks `closedAt` |
| F-033 | Sales Forecast | NOT TESTED (fixture) | R 500 | – |
| F-034 | Market List | NOT TESTED (fixture) | R 500 | – |
| F-035 | Recipes Report and export | NOT TESTED (fixture) | R 500 | – |
| F-036 | Recipes Board and export | NOT TESTED (fixture) | R 500 | – |
| F-037 | Item Engineering | PASS | S `ItemEngineeringTest` (13) | – |
| F-038 | Menu Cost Alerts | PASS | S `MenuCostAlertTest` (40), `MenuCostAlertValidationTest` (21), `MenuCostIntegrityTest` (14); R 200 | Array mailer only |
| F-039 | Menu Cost Alert settings | PASS | S; R 200 | – |
| F-040 | Menu Cost recipients | PASS | S; R 200 | – |
| F-041 | Daily cost alert settings | PASS | S `CostAlertConfigTest` (8); R 200 | The manual run was not triggered |
| F-042 | Production Summary | PASS | S `ProductionReportsTest` (31) | – |
| F-043 | Production Card | PASS | S `ProductionReportsTest` | – |
| F-044 | Production Detail and export | PASS | S `ProductionReportsTest` | – |
| F-045 | Production card Excel | PASS | S `ProductionReportsTest` | – |
| F-046 | Purchase Summary | NOT TESTED (fixture) | R 500 | – |
| F-047 | Purchase Detail | NOT TESTED (fixture) | R 500 | – |
| F-048 | Purchase Detail by Partner | NOT TESTED (fixture) | R 500 | – |
| F-049 | Consumption DI and export | NOT TESTED (fixture) | R 500 | – |
| F-050 | Consumption WH and export | NOT TESTED (fixture) | R 500 | – |
| F-051 | Transfer Detail | NOT TESTED (fixture) | R 500 | – |
| F-052 | Physical Stock Count Summary | NOT TESTED (fixture) | R 500 | – |
| F-053 | Waste Summary | NOT TESTED (fixture) | R 500 | – |
| F-054 | Stock Counts (web and API) | PARTIAL | W: approve and reject state machine correct (a draft is refused, double approve is refused, an approved count cannot be rejected) | The web list could not render (fixture lacks `tbl_warehouses`); API create, lines and submit were not exercised; SEC-04 |
| F-055 | Excel exports | PARTIAL | R: sales and summary exports 200; S `ExcelExportTest` (8), production exports | Exports of the NOT TESTED reports are themselves not tested |
| F-056 | Thermal print views | PARTIAL | R: receipt and summary print 200; S `SalesReportsTest` | Item-sales print not testable (fixture); test page not opened; **no physical printing** |
| F-057 | Auto-cut to a network printer | NOT TESTED | – | Needs a physical printer (forbidden); SEC-08 |
| F-058 | Kitchen report and bill workbooks | PASS | R: Administrator and Manager 200 XLSX, others 403; S `KitchenReportExportTest` (17) | – |
| F-059 | Email-a-report button | PASS | S `GraphReportEmailTest` (19) | Fake transport only |
| F-060 | Email Reports page | PASS | R 200; S | A11Y-02 |
| F-061 | Scheduled report emails | PARTIAL | R: list, create and history 200; W: validation rejects an empty form and an invalid recipient | Store, toggle, run-now and delete were not exercised |
| F-062 | Scheduler | NOT TESTED | – | `schedule:run` deliberately not run |
| F-063 | Microsoft Graph mail transport | PASS | S `GraphMailTransportTest` (51), `MailFailureVisibilityTest` | No real mail |
| F-064 | Report cache monitor | PASS | R 200; S `ReportCache*` (about 120 tests) | PERF-01: 204 queries |
| F-065 | Cache actions | PASS | S `ReportCacheHttpTest`, `ReportCacheAdminTest` | – |
| F-066 | Cache warming and pruning | PASS | S `ReportCacheWarmingTest` | – |
| F-067 | Staff settings | PARTIAL | W: validation, create, duplicate username refused, delete-self refused, delete other | SEC-03: self-deactivation allowed; SEC-02: no audit |
| F-068 | Security settings | PARTIAL | W: a grant takes effect; unknown names dropped; self-escalation 403 | SEC-03 self-lockout; SEC-07 not atomic; SEC-02 no audit |
| F-069 | Page activity log | PASS | R 200 (427 KB) | – |
| F-070 | Printer stations and logo | PARTIAL | W: validation, store | SEC-08: any text accepted as IP; logo upload not exercised |
| F-071 | Log Viewer | NOT TESTED | – | Not opened on purpose: it reads real log files |
| F-072 | Staff audit log | PARTIAL | S: kitchen and stock actions are audited (`KitchenSafetyTest`, `EmployeePrivacyTest`) | **SEC-02**: staff and permission changes write 0 rows (W) |
| F-073 | Branding | PASS | S `BrandingTest` (6), `FaviconTest` (3) | – |
| F-074 | App version display | PASS | S `AppVersionTest` (4) | v1.1.4, unchanged |
| F-075 | Health check `/up` | NOT TESTED | – | Framework route |
| F-076 | Public ticket form | PARTIAL | R 200; W: store and mail (array) | **SEC-01**: 25 submissions in a minute accepted, 50 mails queued |
| F-077 | Public ticket status | PARTIAL | R 200 | SEC-05: sequential numbers expose subjects |
| F-078 | Ticket management | PASS | R list 200; W: reply and status validation, reply sent, status closed, 2 mails (array) | – |
| F-079 | Kitchen Overview | PASS | R 200 (153 ms); S `KitchenPagesTest` | PERF-03 |
| F-080 | Kitchen Analytics | PASS | R 200; S `Analytics*` (about 80 tests); K analytics 57 of 57 | – |
| F-081 | Kitchen Reports and Order Journey | PASS | R: all reports and six journeys 200; S `KitchenReportsTest` (16) | AS-12: the header says "Dashboard" |
| F-082 | Exception Centre | PASS | R 200; S `ExceptionWorkflowTest`, `ExceptionDetectionTest`; K | KUX-03: no direct-payment flag on the list |
| F-083 | Exception rules | PASS | R 200; S `NoPreparationCategoryTest` | – |
| F-084 | Incident reports | PASS | R 200; S `IncidentGroupingTest` | – |
| F-085 | Order Investigation | PARTIAL | R: six bills 200, reference search found 186154 without dates; S `OrderInvestigationTest` (17), `InvestigationAccuracyTest` (11) | KUX-02 verdict buried and verbose; KUX-03 direct-payment context missing; KUX-04 extra click |
| F-086 | Raw snapshot evidence | PASS | S `EmployeePrivacyTest`, `OrderInvestigationTest` | – |
| F-087 | Live Kitchen Monitor | PARTIAL | R: all stations 200, scoping correct; B: wall displays; S `KitchenMonitorTest` (17) | KUX-05: contradictory mode badges |
| F-088 | Station actions | PASS | S `PreparationWorkflowTest` (30), `WorkflowCodesTest`; K | Not clicked on screen (no live PIZZA cards on the copy) |
| F-089 | Monitor settings and station staff | PASS | R 200; S | PERF-03 |
| F-090 | Expo display and coordination | PARTIAL | R 200; B; S `ExpoCoordinationTest` (36) | **KUX-01 (P1)**: observation-only items shown as "Cancelled" |
| F-091 | Pass collection and Runner | PASS | R 200; S `ServiceWorkflowTest` (47), `ServiceTransactionTest`; K | – |
| F-092 | Recovery Centre | PASS | R 200; S `RecoveryCentreTest` (29) | Physical printing disabled and labelled (D-4) |
| F-093 | Stations | PASS | R 200; S `StationManagementTest` (9) | – |
| F-094 | Printer inventory | PASS | R 200; S `StationRoutingTest` | – |
| F-095 | Routing diagnostics, matrix and rules | PASS | R 200 (1.75–1.78 s); S `RoutingRulesTest`, `RoutingResponsibilityTest` | – |
| F-096 | System Health | PASS | R 200; S `CollectorReliabilityTest` | PERF-03 |
| F-097 | Collector and integrity check | PASS | S `Collector*` (about 60 tests, synthetic); K | Not run on the populated database, as instructed |
| F-098 | Kitchen simulator | PASS | K: 169 of 169 and 57 of 57 | – |
| F-099 | Blade error pages (403, 404, 419, 500, 504) | PARTIAL | R: all render with debug off; no leak; 500 renders without a database; B | ERR-02 false "notified" claim; ERR-03 language; ERR-04/05 style |
| F-100 | 503 maintenance page and "report preparing" | PASS | S `MaintenancePageTest` (9); R 503 | – |
| F-101 | Static error pages (untracked) | **FAIL** | R: 400, 401, 405, 429 and 502 render them; B | **ERR-01**: broken CSS and logo (assets not served), Indonesian visitor-site copy, external contact link |

## Totals

| Result | Count |
|---|---|
| Features discovered | **101** (plus 14 disabled or experimental items, section 3) |
| PASS | **52** |
| PARTIAL | **23** |
| FAIL | **1** |
| NOT TESTED | **25** (of which **21** are blocked by the Quinos-schema fixture) |
| NOT APPLICABLE | 0 among the 101 (the 14 disabled items are listed separately) |
| **Tested (PASS + PARTIAL + FAIL)** | **76** |

## Other functional findings

| ID | Route | Evidence | Current | Expected | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|
| FUNC-06 | `routes/web.php` imports `App\Http\Controllers\noSalesController`; the class and file are `NoSalesController` | C | On a case-sensitive Linux filesystem with an optimised class map, the route could fail to resolve **(NOT VERIFIED)**. It works on Windows. | The import matches the class | Verify first on the server: `docker compose exec gfs_app php -r "var_dump(class_exists('App\\Http\\Controllers\\noSalesController'));"`. If false, fix the import's case. | P2 (verify) | XS | None |
| FUNC-07 | `sales`, and probably every date-range report | R: `start=2026-12-10&end=2026-12-01` shows Rp 0 and an empty list; `start=not-a-date` silently uses a default | No message for a reversed or invalid range | Validation message ("End date is before start date"), or swap the dates and say so | Shared date-range validation in the filter component or a form request | P3 | S | Low |
| FUNC-08 | Dead code: stock `welcome.blade.php` (with `dark:` variants), old `dashboard.blade.php`, `components/kpi`, `Reports/ReconciliationController`, `inspire` | C | Unused files; the stock welcome view is the only place with `dark:` classes | Removed | Delete in a cleanup commit after confirming no reference | P4 | XS | None |

## Section 3: disabled and experimental items (NOT APPLICABLE)

D-1 to D-14 from `01` (collector, detection, live lookup, recovery printing, time-based service exceptions, preparation thresholds, observation default, pending migration, Phase 7, untracked error pages, dead views, dead controller, `inspire`, no-effect catalogue entries).

- None of these was enabled or applied.
- D-10 is active at runtime despite being untracked, so it is graded above as F-101.

## Blocked checks

| Check | Why blocked | What would unblock it |
|---|---|---|
| 21 Quinos-dependent report pages | Quinos access forbidden; the fixture lacks those tables | An approved run against the read-only local Quinos copy, or a richer fixture |
| Docker, nginx and Cloudflare behaviour, case-sensitivity (FUNC-06) | No Docker on this PC | The host checklist on the server |
| Physical printing, auto-cut | Forbidden | Supervised printer test |
| Real email | Forbidden | Approved test recipient |
| Real 419 (CSRF) | CSRF is disabled in PHPUnit | Browser test against a running dev server |
| Scheduler, live collector | Forbidden on the populated database | Disposable environment run |
| Log Viewer | Reads real logs | Owner approval |
