# Phase 6C.1: Welcome page integration, analytics architecture and metric definitions

Status: **implemented locally (2026-12-23), uncommitted, awaiting review.** Phase 6B was accepted for local development before this phase started. Phase 6C.2 (analytics pages and exports) has **not** started.

| | |
|---|---|
| Part A | A **Kitchen Operations** section on the Welcome page, between Overview and Reports, built from the existing navigation definition |
| Part B | A read-only analytics foundation (local data only), a metric dictionary, reconciliation tests on synthetic fixtures, specifications of 13 future reports and a 1–400-day benchmark |
| Not done (by design) | No analytics page, export, route, migration, table, index, cache, scheduled job or permission. No Quinos query. No `.env` change. No release version change (portal stays v1.1.4). No production flag changed. No MariaDB reset. |
| Documents | [analytics-architecture.md](analytics-architecture.md), [analytics-metric-dictionary.md](analytics-metric-dictionary.md), [analytics-reconciliation.md](analytics-reconciliation.md), [testing.md](testing.md); updated [architecture.md](architecture.md), [roadmap.md](roadmap.md), [exception-management.md](exception-management.md) section 2, [performance-and-safety.md](performance-and-safety.md) section 4G |

---

## 1. Files

| File | Change |
|---|---|
| `app/Services/Navigation/NavigationMenu.php` | Kitchen entries gain a short description (`desc`, ≤ 64 characters); optional `feature` key (an entry is hidden while `config(feature)` is falsy; it never grants access); new `group(string $key)`; injectable definitions for tests; Printers & Routing icon `route` |
| `resources/views/components/nav-icon.blade.php` | New `route` icon |
| `resources/views/welcome/index.blade.php` | Kitchen Operations section after Overview; every card through one partial |
| `resources/views/welcome/_module-card.blade.php` | **New.** The existing card markup, unchanged classes, accepting either the existing path icons or a navigation icon |
| `app/Services/Kitchen/Expo/LogicalItems.php` | **New.** The logical-item rule extracted from `Coordination` (shared by the Expo and analytics), with link pre-indexing |
| `app/Services/Kitchen/Expo/Coordination.php` | Uses `LogicalItems::partition`; behaviour unchanged |
| `app/Services/Kitchen/Analytics/AnalyticsWindow.php`, `AnalyticsDataset.php`, `KitchenMetrics.php`, `DurationStats.php` | **New.** The analytics foundation |
| `tests/Feature/Kitchen/WelcomeKitchenSectionTest.php` | **New.** 8 tests |
| `tests/Feature/Kitchen/AnalyticsReconciliationTest.php`, `tests/Support/KitchenAnalyticsFixture.php` | **New.** 16 tests and the fixture builder |
| `docs/kitchen-operations/evidence/phase6c1-analytics-benchmark/` | **New.** Benchmark harness, results and query plans |

---

## 2. Part A: Welcome page

### 2.1 Design decision: one definition

The section renders from `NavigationMenu::forRequest()->group('kitchen-ops')`, the same definition that builds the sidebar, the mobile bar and the pill. Routes, permissions (any one of a list), feature flags, labels, icons and order are therefore defined **once**. There is no second list of routes or permissions to drift, no placeholder, no "Coming Soon" and no dead link. **When Phase 6C.2 adds Kitchen Analytics to the `kitchen-ops` group, it appears in the sidebar and on the Welcome page with no Welcome change.**

Labels stay as the sidebar names them (Pass Collection, Runner, Stations), so a card, the sidebar and the page title agree. Exception Rules has no card: it is a supervisor setting reached from the Exception Centre, as before.

### 2.2 Cards

| Card | Description | Permission (any one) |
|---|---|---|
| Operations Overview | Open exceptions, monitoring coverage and collector status | `kitchen.exceptions.view` |
| Live Kitchen Monitor | Station queues: acknowledge, prepare and mark ready | `kitchen.monitor.station`, `kitchen.monitor.all` |
| Expo Display | Order readiness across stations before release | `kitchen.expo.view`, `kitchen.expo.supervise` |
| Pass Collection | Ready food at the pass, recorded as it is collected | `kitchen.service.view`, `kitchen.service.correct` |
| Runner | Food in hand: served, handed over or returned | `kitchen.service.view`, `kitchen.service.correct` |
| Exception Centre | Missing records, routing and workflow exceptions | `kitchen.exceptions.view` |
| Order Investigation | One bill end to end: sends, stations, service, evidence | `kitchen.investigation.view` |
| Recovery Centre | Recovery requests, authorisation and reported outcomes | `kitchen.recovery.view` |
| Incident Reports | Kitchen incidents reported by staff | `kitchen.incidents.create`, `kitchen.exceptions.view` |
| System Health | Collector runs, coverage periods and terminal clocks | `kitchen.health.view` |
| Stations | Portal stations and their printer assignments | `kitchen.stations.view`, `kitchen.stations.manage` |
| Printers & Routing | Kitchen printer inventory and routing diagnostics | `kitchen.stations.view`, `kitchen.stations.manage` |
| Monitor Settings | Thresholds, refresh and station staff | `kitchen.monitor.configure` |

The heading shows the permitted count ("13 modules", "1 module").

### 2.3 Permissions

- **Filtered on the server.** An entry the staff member may not open is not rendered at all: not in the HTML, not in a script, not hidden by CSS.
- **No section when nothing is permitted.** A staff member with no kitchen permission sees the Welcome page exactly as before. The "No modules available" state is shown only when the staff member has no module at all (kitchen included).
- **Feature flags** (`feature` key) can only hide an entry; they never grant access. No kitchen entry uses one yet; the key exists so 6C.2 can ship Kitchen Analytics behind a flag.
- **Nothing is granted.** No permission was added, granted or migrated.
- **Direct routes stay protected.** The tests request every kitchen URL for every role: permitted ones answer 200, the others 403, whatever the Welcome page shows.
- **Display-only and operational access stay separate.** A display-only service account sees Pass Collection and Runner (its pages are display only); an Expo display account sees only the Expo Display; operational staff never see Monitor Settings, Stations, Printers & Routing or System Health.

Per role (synthetic simulator permission sets, `test_cards_are_exactly_the_permitted_kitchen_pages_for_each_role`):

| Role | Cards |
|---|---|
| Supervisor | all 13 |
| Kitchen staff (cook with recovery) | Live Kitchen Monitor, Recovery Centre |
| Runner | Pass Collection, Runner |
| Restricted (station acknowledgement only) | Live Kitchen Monitor |
| Service display only | Pass Collection, Runner |
| Expo display only | Expo Display |
| Incident reporter | Incident Reports |
| No kitchen permission | no section |

### 2.4 Design

The existing card, heading and badge styles, colour tokens and theme files are reused. The kitchen heading uses the navigation group icon and the orange palette (remapped by `theme-dark.css`; no `dark:` variant, no `bg-white/70`). The other Welcome groups render through the same partial, with identical classes and output. No mascot or illustration. Adaptive navigation (v1.1.0), the mobile footer, the bottom bar and the pill are untouched.

### 2.5 Performance (Welcome page)

In-process through the full HTTP kernel on the simulation databases, 40 runs after 3 warm-ups, median (`storage/app/kitchen-acceptance/phase6c1/welcome-before.json` and `welcome-after.json`):

| Account | Cards | Median before → after | Queries before → after | HTML before → after | Gzip before → after |
|---|---|---|---|---|---|
| sim_supervisor | 13 | 30.0 → 34.4 ms | 4 → 4 | 55,981 → 78,168 B | 11,610 → 13,038 B |
| sim_hot | 2 | 15.6 → 16.5 ms | 4 → 4 | 47,480 → 51,312 B | 10,876 → 11,190 B |
| sim_runner | 2 | 13.3 → 14.7 ms | 4 → 4 | 47,334 → 51,121 B | 10,846 → 11,151 B |
| sim_restricted | 1 | 10.8 → 12.0 ms | 4 → 4 | 45,922 → 48,015 B | 10,755 → 10,982 B |
| sim_service_viewer | 2 | 10.9 → 12.2 ms | 4 → 4 | 47,370 → 51,157 B | 10,852 → 11,157 B |
| sim_viewer | 2 | 11.9 → 12.9 ms | 4 → 4 | 47,472 → 51,304 B | 10,875 → 11,189 B |

- **No added query.** The four queries are the same as before (staff user twice, permissions, page log), all on the application connection. **0 Quinos queries.** The section reuses the permissions loaded once by `StaffAuth` and the navigation menu already built for the request. A test (`test_the_section_costs_no_query_and_never_reaches_quinos`) asserts the same query count for 0, 1 and 13 cards.
- No trigger, report calculation, live count, polling or per-card query.
- The cost is HTML: about 1.7 KB per card, 1.4 KB gzipped for all 13. The extra 1–4 ms is Blade rendering.

### 2.6 Screenshots

Headless Edge on the simulation server (synthetic data only), reduced motion, after a production build. 22 screenshots in `storage/app/kitchen-acceptance/phase6c1/screenshots/` (git-ignored), with the capture logs.

| Role | Account | Widths and modes |
|---|---|---|
| Administrator | scratch `sim_admin_6c1`: every permission in Security Settings except the shared-screen marker (a sign-in type, not access); **created in the simulation database for the screenshots and removed afterwards** | 1280 light, 1440 dark, 1920 light, 2560×1440 dark, 3440 ultrawide light, Windows 125 % (1536 at 1.25) light, Windows 150 % (1280 at 1.5) dark, rail 1280, floating 1440 dark, 390 bottom bar |
| Supervisor | `sim_supervisor` | 1024 light, 768 dark, 430 pill, 320 dark |
| Kitchen staff | `sim_hot` | 1280 light, 360 bottom bar dark |
| Runner | `sim_runner` | 390 light, 1440 dark |
| Restricted staff | `sim_restricted` | 1280 dark, 320 light |
| No kitchen permission | scratch `sim_reports_6c1`: the report permissions only; created and removed like the administrator | 1280 light, 390 dark |

Result: the expected cards and count in every shot (13, 13, 2, 2, 1, none), no horizontal scroll, no script error, correct theme and navigation layout. The only element reported past the viewport edge is the existing decorative circle on the Welcome greeting card (clipped by its container, unchanged).

**For review:** at 1280–1920 px with the docked sidebar (four columns), five kitchen titles are cut with an ellipsis ("Operations Ov…", "Live Kitchen M…", "Exception Cent…", "Order Investig…", "Printers & Rout…"). This is the existing Welcome card style (the Reports and Settings groups are cut the same way: "Production Su…", "Security Settin…"); the full label is in the link text for screen readers, and the description identifies the page. It was not changed, because changing the card would change every Welcome group. Options for review: two lines for titles, or a `title` tooltip on every card.

### 2.7 Tests (Part A)

`tests/Feature/Kitchen/WelcomeKitchenSectionTest.php`, 8 tests:

1. Cards are exactly the permitted kitchen pages for each role, in order, with the right count; permitted URLs answer 200, others are absent from the HTML and answer 403.
2. No kitchen permission: no section and no `/kitchen` link anywhere in the page.
3. Kitchen-only staff get the section instead of the empty state.
4. The section sits after Overview and before Reports (and Settings).
5. Configuration pages are not shown to operational staff.
6. The section costs no query and never reaches Quinos (same count for 0, 1 and 13 cards; `mysql` only).
7. Every entry has a registered route and a description of at most 64 characters.
8. A feature flag hides an entry and never grants access.

The existing navigation, branding, version, favicon, kitchen page and monitor tests (65) pass unchanged.

---

## 3. Part B: analytics foundation

Built from local kitchen data only, read-only, with no new table or migration. Summary below; the full design is in [analytics-architecture.md](analytics-architecture.md).

| Piece | What it does |
|---|---|
| `AnalyticsWindow` | Whole Asia/Jakarta days, cohort or activity basis, `asOf`, optional day start |
| `AnalyticsDataset` | One fact per logical item, about 10 queries per 500 sends; requirements and service as of `asOf`; service replayed from events |
| `KitchenMetrics` | `cohort()` V1–V9, T1–T12, Q1–Q5, Q7, Q8, Q11, Q13, R1–R3; `oversight()` Q6, Q6b, Q9, Q10, Q12; `activity()` A1–A7 |
| `DurationStats` | n, avg, nearest-rank median, P90, P95, min, max, excluded by reason, outstanding |
| `LogicalItems` | The Expo's logical-item rule, now shared |

Key rules: transactions and quantities separate; quantities per item only (no unit recorded, so never a cross-item total); a multi-station item counted once, with station shares as station figures; one clock per duration (terminal against portal only in T1 with a verified clock offset); no zero substitution; recorded policy only; restricted scope (none, partial, full).

**Refactor safety.** After extracting `LogicalItems`, the 87 Expo, coordination and service tests passed unchanged, and the simulator's 159 checks passed.

---

## 4. Metric dictionary

[analytics-metric-dictionary.md](analytics-metric-dictionary.md): 9 volume, 12 time, 13 quality and 7 activity metrics, plus 3 checks. Each has its definition, formula, source, unit, grain, numerator and denominator, inclusions and exclusions, timestamp source, its treatment of missing evidence, cancellations, partial quantities and corrections, coverage, scope, a worked example, reconciliation and a reliability grade. Metrics that cannot be calculated reliably are listed with what is offered instead.

## 5. Reconciliation

[analytics-reconciliation.md](analytics-reconciliation.md): identities R1–R3 and four structural identities, and 16 tests over isolated synthetic fixtures covering every required scenario. Expected values are worked out by hand. R1 = R2 = R3 = 0 in every test, on the simulator data and in every benchmark window.

## 6. Dates

Asia/Jakarta; cohort (send date) and activity (each event's date) are never mixed; overnight orders belong to their send date in the cohort and to each event's date in activity. The Quinos business date is **not stored locally**, so reports by business date are not possible yet ([analytics-architecture.md](analytics-architecture.md), section 4).

## 7. Future reports

Specified, not built ([analytics-architecture.md](analytics-architecture.md), section 10): Kitchen Operations Dashboard, Order Journey, Kitchen Preparation Performance, Station Performance, Collection Performance, Delivery Performance, Peak Hour Analysis, Missing Ticket Analysis, Printer Routing Diagnostics, Cancellation Analysis, Recovery History, Exception Analysis, Monitoring Health. XLSX only, through `ExcelExport` (the Item Engineering standard), with a Definitions sheet; no CSV; no cross-item total row.

---

## 8. Safety

- No Quinos query or write in any part of this phase (tests assert `mysql`-only, `SELECT`-only for analytics, and an unchanged query count for the Welcome page).
- No physical printing, no `.env` change, no MariaDB reset, no deployment, merge, commit or push.
- No permission granted. The two screenshot accounts existed only in the simulation database during the screenshots and were removed.
- Production activation flags untouched. Smart Report Cache settings untouched and not used.
- Unrelated reports and Recipe Studio untouched (full suite passes).

## 9. Analytics benchmark

**Method.** No MariaDB reset was allowed in this phase, and the local application database must not be loaded with synthetic volume. The benchmark therefore runs on a **separate SQLite file** generated for the purpose (`analytics-bench.php generate`), with every connection pointed at SQLite and the MariaDB hosts set to an unroutable address as a guard. Shape: 300 sends a day for 400 days; 120,000 sends, 2.33 million rows (lines, links, sales lines, bills, work items and events, service lines and events, exceptions, coverage, recovery). Generated in 56 s; 674 MB. PHP 8.5.2, `asOf` 2026-12-23 06:00; median of 3 runs (1 run for 90 and 400 days and for the indexed run).

Harness, results and query plans: [evidence/phase6c1-analytics-benchmark/](evidence/phase6c1-analytics-benchmark/) (`analytics-bench.php`, `generate-400d.json`, `bench-small.json`, `bench-large.json`, `bench-indexed.json`, `explain-before.txt`, `explain-after-indexes.txt`). The SQLite file itself is not kept in the repository.

| Window | Cohort median | Queries | Peak memory | Output | Oversight | Activity |
|---|---|---|---|---|---|---|
| 1 day (300 sends) | 275.6 ms | 14 | 16.3 MB | 41 KB | 3.3 ms | 1,202 ms |
| 7 days | 1,979 ms | 58 | 32.7 MB | 42 KB | 3.8 ms | 1,274 ms |
| 30 days | 8,747 ms | 201 | 39.5 MB | 43 KB | 9.1 ms | 1,446 ms |
| 90 days | 26,142 ms | 597 | 68.8 MB | 46 KB | 20 ms | 1,972 ms |
| 400 days | 117,789 ms | 2,607 | 169.6 MB | 46 KB | 69.7 ms | 4,364 ms (313 MB peak) |

**Scaling.**

- The cohort is linear at about 0.95 ms per send, with about 9 queries per 500-send chunk. Memory is bounded by the chunk.
- SQL is about 19 ms of the 263 ms for one day. The rest is model hydration and attribute access.
- Optimisations made in this phase (link pre-indexing, raw send timestamps, column selection) took one day from about 340 ms to about 280 ms. `SourceEvidence::one` was kept as is, so the cancellation rule stays the one the station screens use.

**Query plans.** Before indexes:

- Activity scans `kitchen_work_items` fully for `acknowledged_at`, `prep_started_at`, `first_ready_at` and `ready_at`. Only `(station_key, ready_at)` exists.
- The same applies to exceptions by `first_observed_at`, and to recovery attempts by `requested_at`.
- Incidents use the origin index plus a temporary sort.

**Candidate indexes, tried on the benchmark file only** (none added to the application):

- `kitchen_work_items`: (`acknowledged_at`), (`prep_started_at`), (`first_ready_at`), (`ready_at`)
- `kitchen_exceptions`: (`first_observed_at`), (`reported_at`)
- `kitchen_recovery_attempts`: (`requested_at`)

They were built in 3.0 s.

| Window | Activity before | Activity after | Cohort after |
|---|---|---|---|
| 1 day | 1,202 ms | 8.6 ms | 321 ms (unchanged) |
| 7 days | 1,274 ms | 65.7 ms | 2,099 ms |
| 30 days | 1,446 ms | 286.5 ms | 8,831 ms |
| 90 days | 1,972 ms | 936.9 ms | 27,163 ms |

R1, R2 and R3 were 0 in every window.

**Reading.**

- A day or a week on demand is fine for a page: under 0.3 s for one day and 2 s for a week.
- A month (about 9 s) is acceptable for an export, not for a page.
- 90 and 400 days need the Phase 6D summaries.
- These figures come from SQLite on the development PC. MariaDB on the server will differ, so they must be re-measured there before 6D decisions.

**Phase 6D recommendations** are in [analytics-architecture.md](analytics-architecture.md), section 12: the indexes as a reviewed migration, daily summaries for closed days, row-based fact building, streamed activity, no Smart Report Cache integration, and optionally the Quinos business date in the collector.

## 10. Verification

| Check | Result |
|---|---|
| Full test suite | **872 tests: 871 passed, 1 skipped** (the optional skip carried over from earlier phases), 10,353 assertions; the baseline was 848, plus 8 Welcome tests and 16 reconciliation tests |
| Simulator (`KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`) | **159 checks, 0 failed** |
| Production build (`npm run build`) | Built; `public/hot` unchanged (the developer's Vite session untouched); no `dark:` variant in the changed views |
| Welcome browser regression | 22 screenshots, 6 roles, 320–3440 px, Windows 125 % and 150 %, light and dark, classic, rail, floating, drawer, bottom bar and pill: expected cards, no horizontal scroll, no script error |
| Permission regression | Covered by `WelcomeKitchenSectionTest` (every kitchen URL per role: 200 or 403) and the existing kitchen page tests |
| Reconciliation | 16 tests, 226 assertions; R1–R3 = 0 on fixtures, simulator data and benchmark |
| MariaDB concurrency harness | Not run: no database writes or locking changed in this phase, and no reset was allowed. The 511-call run of Phase 6B remains the latest |

## 11. Open points for review

1. Truncated card titles at four columns (section 2.6): keep, or allow two-line titles (affects every Welcome group).
2. Report permissions for 6C.2 (a new `kitchen.analytics.view`, or existing permissions per report; proposal in [analytics-architecture.md](analytics-architecture.md), section 10).
3. The day start for reports: keep 00:00, or a business cut-off as a report parameter (section 6).
4. The acknowledgement threshold for Q1: the current setting as a report parameter (no history).
5. Whether to snapshot the Quinos business date in the collector (6D or later).
6. Phase 6D scope: indexes, daily summaries, faster fact building.
