# Phase 6C.2: Kitchen Operations Analytics Dashboard

Status: **implemented locally (2026-12-23); final acceptance refinements complete (section 15); uncommitted, awaiting review.** Development only. No production connection, and no Quinos connection or write in this phase. Synthetic data only. No physical printing, no application or disposable database reset, and no `.env` change. One approved migration was applied to the local development database only (`2026_12_31_000001`, section 15.8). Docker, Cloudflare, Microsoft Graph, Smart Report Cache and Recipe Studio are unchanged, and so is the release version. No permission is granted automatically. **Phase 6C.3 has not started.**

Related documents:

- [analytics-architecture.md](analytics-architecture.md), section 15 (dashboard), section 8.1 (permissions, now implemented)
- [analytics-metric-dictionary.md](analytics-metric-dictionary.md): V10, Q10b, Q14, A8 and L1–L7 are new
- [analytics-reconciliation.md](analytics-reconciliation.md)
- [phase6c1a-implementation.md](phase6c1a-implementation.md)

Evidence: [evidence/phase6c2-analytics-dashboard/](evidence/phase6c2-analytics-dashboard/) holds the scripts, the benchmark results and the browser report. Screenshots are in `storage/app/kitchen-acceptance/phase6c2/screenshots/` and, for the acceptance round on the realistic scenario, `storage/app/kitchen-acceptance/phase6c2-acceptance/shots/` (local, git-ignored).

---

## Contents

1. Summary
2. Page and navigation
3. Permissions and station scope
4. Filters and periods
5. Figures: KPIs, statistics, charts
6. Management attention (live)
7. Data quality and empty states
8. One calculation service; new metrics
9. Performance
10. Browser regression
11. Verification
12. Files changed
13. Limitations
14. Open business decisions
15. Final acceptance refinements (permissions, isolation, thresholds, earlier work, coverage, exception history, realistic simulation, migration, benchmark, verification)

---

## 1. Summary

| Part | Outcome |
|---|---|
| Page | `GET /kitchen/analytics` (`kitchen.analytics`). One server-rendered page: active selection bar, filters, KPI groups, 11 charts, a Management attention section and a Data quality section. No polling. The Refresh button reloads the same query. The page states its calculation time and query count |
| Navigation | Sidebar Kitchen Operations group (after Operations Overview), Welcome page Kitchen section, mobile navigation and header title, all from the one `NavigationMenu` entry. Each is shown only with `kitchen.analytics.view` |
| Permissions | `kitchen.analytics.view`, `.performance` and `.diagnostics` added as route permissions. **None is granted automatically.** Enforced on the server for the route, every section, the chart payload and the filter options. `.export` and `.staff` are not added: nothing in this phase uses them |
| Scope | Whole kitchen with `kitchen.monitor.all`; otherwise the viewer's assigned stations. A request can narrow the scope, never widen it. A station outside the scope answers 403 |
| Figures | Every figure comes from `KitchenMetrics` (one cohort pass per request). The page computes nothing of its own. Reconciliation tests compare every displayed number with the service output |
| New metrics | V10 send completion, Q10b monitoring interruptions, Q14 exceptions by type, A8 recovery attempts by station, and L1–L7 live attention, all in `KitchenMetrics` and the dictionary |
| Speed (SQLite, full HTTP request) | 1 d 130–194 ms; 7 d 0.55–0.60 s; 30 d 2.2–2.3 s; 31 d 2.2–2.5 s. **Targets (1 s, 2 s, 3 s) met.** 0 Quinos queries and 0 writes in every run |
| Browser | 11 widths, 7 desktop layouts, 3 mobile navigation modes, light and dark. No horizontal scroll, no clipped KPI, no console error. One Chart.js instance per canvas |
| Welcome fix | A long user name no longer pushes the banner out at tablet widths. It is truncated, with the full name in `title`. The two-line card titles are unchanged |
| Verification | See section 11 |

## 2. Page and navigation

**Route.** `Route::get('/analytics', [AnalyticsController::class, 'index'])` in the kitchen group, with `kitchen.permission:kitchen.analytics.view` and `throttle:kitchen-analytics` (30 a minute per staff user). The controller also checks the permission itself (`need()`). It shows the "not ready" page when the kitchen tables are missing.

**Layout, top to bottom:**

1. **Page head.** Title, a Refresh link to the current query, and a Filters toggle.
2. **Active selection.** Period, preset, number of days and date basis. Then the stations, filters and "Provisional: period still open" (when the period includes today). Last, "Calculated at … in X ms · N queries".
3. **Filters** (section 4), with Apply and Reset.
4. **KPIs** in three groups: Volume, Timing (needs `.performance`) and Quality. Each card has a definition toggletip.
5. **Charts** in two columns from `xl`; the hourly chart spans both.
6. **Management attention**, marked "Live now" with a dashed border (section 6).
7. **Data quality** (section 7).

**Navigation entry.** Label "Kitchen Analytics", short label "Analytics", chart icon. Description "Preparation, service and operational performance.", permission `kitchen.analytics.view`. The Welcome card, the sidebar, the mobile drawer, bottom bar and pill all read this entry, so they show and hide together. Header title: "Kitchen Analytics".

**Selection memory.** A valid selection is kept in the session (`kitchen.analytics.query`). Opening the page with no query restores it. `?reset=1` forgets it. A remembered station that is no longer in the viewer's scope resets the selection to the defaults instead of answering 403.

**Charts.** Chart.js 4.4.4 from the CDN, the same version as the existing dashboards. It is loaded only when the selection is valid. `resources/js/pages/kitchen-analytics.js` reads the JSON payload (`#kitchen-analytics-data`). Before drawing it destroys any chart already on the canvas, so there are never two instances. Animation defaults are set with `Object.assign(Chart.defaults.animation, …)`. Assigning `Chart.defaults.animation` directly was the v1.1.3 bug. Under `prefers-reduced-motion` animation is off. Charts redraw on `gfs-theme-change`.

Colours:

- Every colour comes from theme tokens, read at draw time, so light and dark mode both stay readable.
- Stations keep the same colour on every chart. The colour comes from the station id (`AnalyticsDashboard::stationColour()`): 8 fixed hues, with no status red. "Unassigned" is neutral grey.
- Each chart has its own scale. No chart has two y-axes.

## 3. Permissions and station scope

| Permission | Gives | Without it |
|---|---|---|
| `kitchen.analytics.view` | The page: volume and quality figures, charts not based on durations, live attention for the viewer's stations | No route, no navigation entry, no Welcome card |
| `kitchen.analytics.performance` | Timing KPIs, the statistics control, preparation by station, journey stages, collection waiting distribution, T2/T5 per station | Timing section and duration charts absent from the HTML **and** the JSON payload |
| `kitchen.analytics.diagnostics` | Monitoring coverage (Q10), interruptions (Q10b), the data-quality detail | The same sections absent; `kitchen.health.view` also shows coverage, because the Monitoring Health page already shows it to that permission |

Sections that also need an existing permission:

- **Missing tickets, incidents, exception breakdown, L1 and L2:** whole-kitchen scope **and** `kitchen.exceptions.view`. These figures have no station scope (analytics-architecture.md, section 8, rule 2).
- **Recovery requests KPI (Q7), recovery by station (A8) and L3:** `kitchen.recovery.view`. All three are scoped by the case's `station_key` (see the scope fix below).
- **Links:** to Order Investigation only with `kitchen.investigation.view`; to exceptions only with `kitchen.exceptions.view`; to recovery attempts only with `kitchen.recovery.view`. Without the permission the row is plain text.

**No leakage.** `AnalyticsAccess` decides once per request. `AnalyticsDashboard::build()` leaves out each restricted section before the view or the payload see it. The HTML and the JSON therefore never carry what the viewer may not see: no hidden elements and no client-side filtering. The tests check this on the raw response:

- A HOT-only viewer's page contains no BAR or PASTRY name, colour or figure, including the filter options.
- No exception, oversight or coverage key appears in the payload.
- `?stations[]=<BAR>` answers 403.

**Recovery scope fix (found in this phase).** Since 6C.1, Q7 and Q8 counted every recovery attempt of a visible send. On a HOT + BAR send, a HOT-only viewer would therefore have seen BAR's recovery requests in the Recovery requests KPI. `KitchenMetrics::recovery()` now takes the scope and counts only cases at stations in scope. Unscoped figures are unchanged. The Recovery requests KPI now also needs `kitchen.recovery.view` (otherwise "Unavailable", "needs Recovery Centre access"), the same rule as A8 and L3. The 6C.1 reference comparison leaves out scoped Q7 and Q8 as an intentional difference ([analytics-reconciliation.md](analytics-reconciliation.md), difference 8). New assertions: HOT viewer 0, whole kitchen 1, no permission "Unavailable".

**Station options.** Whole-kitchen viewers see every active and inactive station (inactive ones keep their history). Other viewers see only their assigned active stations. A viewer with `kitchen.analytics.view` but no station assignment and no `kitchen.analytics.allStations` gets an empty scope. They see the `no_stations` explanation and no figures. **Changed in the acceptance round (section 15.1):** whole-kitchen analytics now needs `kitchen.analytics.allStations`, not `kitchen.monitor.all`, and assigned stations no longer need a monitor permission.

## 4. Filters and periods

| Filter | Values | Notes |
|---|---|---|
| Preset | Today, Yesterday, Last 7 / 14 / 30 days, This month, Previous month, Custom | Asia/Jakarta days. "This month" ends today |
| Custom range | From, To | Required with Custom. Validated on the server |
| Date basis | Send date (default), Quinos business date | The business basis is disabled, with its reason, when migration `2026_12_31_000001` is not applied (the local state now). Missing business dates are never replaced by send dates: they are counted (V2c) |
| Stations | Within scope | Narrows the cohort scope |
| Order type | Seen in the period, plus "Not recorded" | Send-level filter |
| Service workflow | Full service, Takeaway, Collection only, Not recorded | Item-level filter, on the recorded workflow |
| Department / Category | Seen in the period, plus "Not recorded" | Item-level filter |
| Statistic | Average, Median, P90, P95 | Display only; switches without a new request (section 5) |

The order type, department and category options are only values that occur in the period **at the viewer's stations**. A scoped viewer therefore cannot learn another station's categories from the options list.

**Server-side limits** (`AnalyticsQuery`). Each failure shows "Nothing was calculated: the selection needs a change." with the message, and nothing is calculated or sent:

- Custom range with a missing date.
- From after To: "The start date is after the end date."
- An end in the future: "The range cannot end in the future."
- More than **31 days**: "A range can cover at most 31 days (N selected)."
- Business basis unavailable: the message names the missing migration.
- Unknown workflow value: "Unknown service workflow."

Selections are kept after Apply, and the query string is the selection (bookmarkable). Reset returns to Today, send basis, all stations in scope, and no filters.

## 5. Figures: KPIs, statistics, charts

**KPIs.** Each card has a dictionary id, a definition (toggletip: a button with `aria-expanded` and `aria-controls`, and the text in a `role=status` region) and a single unit. No card mixes counts, quantities or durations.

| Group | KPI | Metric |
|---|---|---|
| Volume | Orders (distinct bills); Kitchen sends; Customer items; Completed sends; Still outstanding | V1, V2, V3, V10 |
| Timing (`.performance`) | Acknowledgement; Preparation; Collection waiting; Delivery | T2, T5, T7, T9 |
| Quality | Completion rate; Recovery requests (`kitchen.recovery.view`; scoped by case station); Cancelled items (with the partly cancelled count); Open exceptions **now** (whole kitchen with `kitchen.exceptions.view`) | V10, Q7, Q5, L1 |

- Orders and sends are separate cards: one bill can be sent several times.
- **Period figures and live figures are kept apart.** "Still outstanding" is the selected period's sends as of now. The live queue is in Management attention. "Open exceptions" is labelled "now".
- A duration with no valid sample shows "Unavailable" with the reason ("no completed samples", "N excluded: reason"), never 0.
- Every duration card shows its sample count and the number missing or excluded.

**Statistics control.** Average, Median, P90 or P95. Percentiles use the nearest-rank method of `DurationStats`.

- Each duration KPI carries all four values from the service (`data-kpi-stats`). Switching statistic only changes which one is displayed, and the duration charts redraw from the same payload.
- A per-station or per-stage percentile is that group's own percentile. **Percentiles are never averaged**, and no total is built from station percentiles.
- The chosen statistic is written to the URL and to the hidden form field, so Apply keeps it.

**Charts** (each from one service figure; empty ones show their empty-state text instead of a canvas):

| Chart | Source | Notes |
|---|---|---|
| Orders by hour | Cohort per send hour (`cohortByHour`) | From the first to the last active hour, empty hours inside kept as 0. An overnight service is rotated to start at its quietest gap (`hourOrder()`), so 22:00–02:00 reads in order |
| Daily activity | Per-day cohort states | Multi-day ranges only. Days with no sends show no rate (null), not 0 % |
| Completion trend | V10 per day | Multi-day; rate per day, null on empty days |
| Workload by station | V4 | Work items per station, station colours |
| Preparation by station | T5 per station (`.performance`) | The selected statistic; sample counts in the tooltip |
| Journey stages | T2, T3, T5, T7, T9 (`.performance`) | The selected statistic per stage; `minBarLength: 2` so a 0 s median is visible |
| Collection waiting distribution | T7 samples in buckets 0–1, 1–2, 2–3, 3–5, 5–10, 10–15, 15–30, 30+ min (`.performance`) | `CohortState::distribution()`: exact counts from the frequency map |
| Missing kitchen tickets | Q6 and Q6b per day (`oversightByDay`) | Whole kitchen + `kitchen.exceptions.view`. Called "missing kitchen records": **never "printer failed"** |
| Exception breakdown | Q14 | Top 9 types plus "Other"; open-now counts in the tooltip |
| Recovery by station | A8 | `kitchen.recovery.view`; outcome-unknown counts shown |
| Monitoring coverage | Q10 per stream | `.diagnostics` or `kitchen.health.view` |

No chart ranks people. Handlers appear only as a count by basis (Q13) in the data-quality section.

## 6. Management attention (live)

A separate section, marked "Live now" with a dashed border, so that it is not read as part of the period. Every figure is `KitchenMetrics::attention()` at the request time. Its horizon is yesterday and today (operational days, Asia/Jakarta): a send older than that is no longer a live concern. The figures are also scoped.

| Id | Card | Rule | Needs |
|---|---|---|---|
| L4 | Awaiting acknowledgement | Pending counted requirements, eligible by now, whose item is still owed. Shows the number of requirements and orders, how many are overdue (> acknowledgement threshold, `kitchen.monitor.ack.overdue_seconds`) and the oldest. A pending requirement whose timing could not be observed (outside monitoring coverage, or unavailable) is counted as `excluded_historical`, never as waiting | view |
| L5 | Ready awaiting collection | Fully visible items (full service or takeaway) whose tracked requirements are all ready, not all collected, still owed | view |
| L6 | Collected awaiting service | Items in hand (collected − served − returned > 0), with the oldest collection | view |
| L7 | Longest outstanding orders | Sends whose V10 outcome is "outstanding", oldest first, top 10, with order number, table, type and stage. Links to Order Investigation only with `kitchen.investigation.view` | view |
| L1 | Open exceptions | Active, not merged; group codes excluded | whole kitchen + `kitchen.exceptions.view` |
| L2 | Unresolved incidents | Staff-reported (manual) active incidents: count and oldest 10 | whole kitchen + `kitchen.exceptions.view` |
| L3 | Recovery outcome unknown | Attempts in status `outcome_unknown`, scoped by station | `kitchen.recovery.view` |
| — | Monitoring | Collector state (from `CollectorHealth::brief()`) and the five longest interruptions of the period (Q10b) | `.diagnostics` or `kitchen.health.view` |

The section never says a printer failed. A missing record or an unknown recovery outcome is stated as exactly that.

## 7. Data quality and empty states

**Data quality** (definition list):

- sends observed late (V2a), without a send time (V2b) and without a business date (V2c, business basis);
- items partly visible (V3a);
- not-determinable sends (V10);
- duration exclusions by reason;
- matching confidence (Q11);
- handler basis (Q13);
- reconciliation checks R1–R3.

Whole-kitchen-only figures are shown only to whole-kitchen viewers. They are null under a scope and are never shown as a partial count.

**Empty states** (`data-empty-state`), each with its own explanation:

| State | When |
|---|---|
| `no_stations` | The viewer has no station in scope (no assignment, no `kitchen.monitor.all`) |
| `no_orders` | No send matches the selection |
| `collector_unavailable` | The collector has never completed a cycle, or its tables are missing (`never_run`, `not_migrated`) |
| `no_coverage` | No collection stream was monitored in the range (shown to viewers who see coverage) |
| `insufficient_timing` | Sends exist, but none of T2, T5, T7 and T9 has a valid sample (`.performance` viewers) |
| `missing_business_dates` | Some sends in the range have no business date (V2c > 0). They are never moved to the send date |

## 8. One calculation service; new metrics

The dashboard is a presenter. `AnalyticsDashboard::build()` makes one `cohortByHour` pass over the range. It merges the hour states into days and into the total, then builds the figures with `fromStates()`. `oversight()` is called at most once. No figure is calculated twice, and there is no per-order or per-station loop of queries: the query count depends on the number of 500-send chunks, not on orders or stations (test `test_query_count_is_independent_of_order_count`).

New in `KitchenMetrics` (defined in the dictionary):

- **V10 send completion:** completed / outstanding / cancelled / not determinable / without items, with the rate.
- **`cohortByHour()`:** the cohort split by send hour. WIB fast path: the hour is read from the stored text when `app.timezone` is Asia/Jakarta.
- **`oversightByDay()`:** Q6 and Q6b per operational day.
- **Q14 `exceptionsByCode()`:** exceptions first observed in the window, by code.
- **A8 `recoveryByStation()`:** recovery attempts by station.
- **Q10b `interruptions()`:** monitoring gaps per stream. Q10 covered + Q10b = elapsed.
- **L1–L7 `attention()`:** section 6.

Supporting changes:

- `CohortState::distribution()` (buckets from the frequency map).
- `AnalyticsFilter` (filters applied inside the dataset query and fact building).
- `CollectorHealth::brief()` (state only, without the full report's 290 ms).

The 6C.1 reference comparison (`AnalyticsEquivalence::canonical()`) ignores the new V10 block, which the frozen reference does not have. Every other figure is still identical.

## 9. Performance

Method: `evidence/phase6c2-analytics-dashboard/dashboard-bench.php`.

- Full HTTP kernel requests to `/kitchen/analytics` as a whole-kitchen user, on the read-only synthetic copy `phase6c1a/bench/bench-400d-copy.sqlite` (300 sends a day, three stations).
- Three runs per range, uncached.
- Results: `benchmark-results.jsonl`.
- **SQLite only; MariaDB and production MySQL not measured.**

| Range | Sends | Response | Calculation | Queries (calculation) | Peak memory | HTML | JSON payload | Target |
|---|---|---|---|---|---|---|---|---|
| 1 day | 300 | 130–194 ms | ~105 ms | 49 | 11–14 MB | 106 KB | 3.3 KB | < 1 s, met |
| 7 days | 2,100 | 545–603 ms | — | 93 | ~30 MB | — | 4.2 KB | < 2 s, met |
| 14 days | 4,200 | 1.03–1.07 s | — | 137 | ~40 MB | — | 5.1 KB | — |
| 30 days | 9,000 | 2.16–2.28 s | — | 236 | ~67 MB | 111 KB | 6.9 KB | < 3 s, met |
| 31 days | 9,300 | 2.20–2.51 s | — | 247 | ~68 MB | — | 7.0 KB | (limit) |
| 7 days, HOT only | — | 435–483 ms | — | — | — | — | — | — |
| 30 days, HOT only | — | 1.73–1.81 s | — | — | — | — | — | — |

- 0 Quinos queries and 0 writes in every run.
- **Compared with 6C.1A:** the 30-day cohort alone took 1.6 s. The dashboard adds the per-hour split, oversight, live attention, the options and rendering, for about 0.6 s at 30 days.
- **Optimisations made in this phase:**
  - Per-hour split: WIB substring fast path instead of Carbon parsing. 30 days, 2.0 → 1.78 s.
  - Item group options: rewritten to start from `kitchen_source_lines` with an indexed subquery. 200–500 → 1–46 ms.
  - Collector state: `brief()` instead of `report()`. 290 ms → ~1 ms.
- **Browser rendering:** the `kitchen-analytics-charts-drawn` mark came at about 250–480 ms after navigation (1.1–1.5 s on the first, cold run).
- **Not changed:** Smart Report Cache, any daily summary table, polling (none). Each Refresh is a new calculation; the page shows how long it took.

## 10. Browser regression

Script: `evidence/phase6c2-analytics-dashboard/browser-regression.mjs`.

- Headless Edge against a simulation server on 127.0.0.1:8095, with two temporary simulation accounts that were removed afterwards.
- Report: `browser-report.json`. Screenshots: `storage/app/kitchen-acceptance/phase6c2/screenshots/`.

**Covered:**

- **Widths:** 320, 360, 390, 430, 768, 1024, 1280, 1440, 1920, 2560 × 1440, 3440 (ultrawide).
- **Desktop layouts:** classic, overlay, push, reveal, rail, expanding, floating.
- **Mobile navigation:** drawer, bottom bar, pill.
- **Themes:** light and dark.
- **Selections:** the P90 statistic, Last 7 days, Last 30 days, This month, the over-31-day error.
- **HOT-only viewer:** at 1280 and 390.
- **Welcome page:** a long display name at 768 and 1024.

**Results:**

- No horizontal scroll and no element overflowing the page.
- No clipped KPI value and no console error.
- Chart instances equal canvases on every page: 8 for Today, 10 for multi-day ranges, 4 for the HOT viewer.
- The P90 switch changed the KPIs (acknowledgement 0 s → 30 s, preparation → 1 min 00 s).
- On the Welcome page the only overflowing element is the existing decorative circle, clipped by its container. There is no horizontal scroll.

The simulator acts instantly, so most simulated medians are a genuine 0 s. That is also why `minBarLength` was added to the journey chart.

The final run was against the final build (with `minBarLength` and the recovery KPI change): 27 pages, all clean, 2 "Unavailable" recovery KPIs for the HOT viewer (no `kitchen.recovery.view`).

## 11. Verification

| Check | Result |
|---|---|
| Full test suite | **908 tests: 907 passed, 1 optional skip, 11,017 assertions** (final run, after the recovery scope fix). Baseline 886 (885 + 1 skip); +22 new dashboard tests |
| New `AnalyticsDashboardTest` | 22 tests: reconciliation of every displayed figure; live attention worked by hand; permission required; station-viewer leakage (HTML, payload, options); analytics-only access; performance and diagnostics gating; narrowing; links; each filter; 31-day, future and reversed limits; presets; multi-day charts; business basis; empty states; insufficient timing; session memory and reset; no Quinos query and no write; query count independent of orders; hour order and overnight; Q10b, Q14 and A8 worked by hand; station colours; navigation and title |
| Analytics dashboard, equivalence, reconciliation, business date | 46 tests, 773 assertions. Identical to the 6C.1 reference except the new V10 block and scoped Q7/Q8 (both intentional, listed in analytics-reconciliation.md) |
| Welcome and navigation | `WelcomeKitchenSectionTest` 8 tests (new "analyst" role); `NavigationTest` passed |
| Simulator | **164 checks, 0 failed** (final run 63 s; 159 before; S58 adds 5: figures equal `KitchenMetrics`, HOT viewer scope, 403 out of scope, L7 equals V10 outstanding, zero foreign queries) |
| Build | `npm run build` OK; `public/hot` unchanged |
| Browser | Section 10 |
| Benchmarks | Section 9 |

Drivers: tests, the simulator and benchmarks ran on SQLite. The local MariaDB application database was not used, and its two pending migrations (`2026_12_31_000001`, `000002`) were **not** applied. Production was not contacted.

## 12. Files changed (all uncommitted)

| File | Change |
|---|---|
| `app/Http/Controllers/Kitchen/AnalyticsController.php` | New: the page, session memory, timing and query count |
| `app/Services/Kitchen/Analytics/AnalyticsAccess.php` | New: permissions, scope, sections and links |
| `app/Services/Kitchen/Analytics/AnalyticsQuery.php` | New: presets, limits, validation |
| `app/Services/Kitchen/Analytics/AnalyticsFilter.php` | New: order type, workflow, department and category filters |
| `app/Services/Kitchen/Analytics/AnalyticsDashboard.php` | New: the presenter (KPIs, charts, attention, quality, colours) |
| `app/Services/Kitchen/Analytics/KitchenMetrics.php` | Filters, `cohortByHour`, `oversightByDay`, Q14, A8, Q10b, `attention()`; Q7/Q8 scoped by case station |
| `app/Services/Kitchen/Analytics/CohortState.php` | V10 counters and `orderOutcome()`, `distribution()`, public `ZERO_COUNTERS` |
| `app/Services/Kitchen/Analytics/AnalyticsDataset.php` | Filters in the query; options scoped to stations; faster item-group options |
| `app/Services/Kitchen/Health/CollectorHealth.php` | `brief()` |
| `app/Services/Kitchen/Simulation/KitchenSimulator.php` | Analytics permissions for simulation roles; S58 |
| `app/Services/Navigation/NavigationMenu.php` | Kitchen Analytics entry |
| `app/Http/Controllers/SecuritySettingController.php` | The three permissions in `$availableRoutes` |
| `app/Providers/KitchenServiceProvider.php` | `kitchen-analytics` rate limiter |
| `routes/web.php` | The route |
| `resources/views/kitchen/analytics/index.blade.php`, `_kpi.blade.php`, `_chart.blade.php` | New: page and components |
| `resources/js/pages/kitchen-analytics.js`, `resources/js/app.js` | New: charts and the statistics control |
| `resources/views/partials/header.blade.php` | Title map |
| `resources/views/welcome/index.blade.php` | Banner long-name fix |
| `tests/Feature/Kitchen/AnalyticsDashboardTest.php` | New |
| `tests/Feature/Kitchen/WelcomeKitchenSectionTest.php`, `tests/Support/AnalyticsEquivalence.php` | Analytics entry and role; V10, and scoped Q7/Q8, excluded from the reference comparison |
| Docs | This file; analytics architecture, metric dictionary, reconciliation (differences 7 and 8); exception management (permission matrix); Phase 5A acceptance (permission matrix); performance and safety; roadmap; testing |
| `docs/kitchen-operations/evidence/phase6c2-analytics-dashboard/` | Benchmark and browser scripts, results, browser report |

## 13. Limitations

1. **SQLite only.** No benchmark on MariaDB or production MySQL. The 30-day figure (2.2 s) leaves under 1 s of margin on SQLite, and production must be measured before rollout. *Acceptance round: the MariaDB harness is prepared and self-tested; the run needs an approved database (section 15.9).*
2. ~~Business basis unavailable locally~~ *Resolved: `2026_12_31_000001` applied locally (section 15.8); dates fill in as the collector re-reads bills.*
3. ~~Exceptions keep no status history~~ *Revised: the status events are complete and verified (section 15.6). Q14 shows "active at period end" when proven; L1 and Q12 remain current status.*
4. ~~Simulator timings are 0 s~~ *Resolved for analytics: the analytics profile's deterministic scenario has realistic durations (section 15.7). The operational simulator still acts instantly.*
5. **Analytics without a station assignment shows nothing**, unless the viewer holds `kitchen.analytics.allStations` (section 15.1).
6. **No export.** `kitchen.analytics.export` and XLSX belong to 6C.3. No export button exists.
7. **31-day limit.** Longer ranges need the daily summaries designed in 6C.1A (Phase 6D).

## 14. Open business decisions

1. ~~Analytics scope~~ *Decided: `kitchen.analytics.allStations`, separate from the monitor permissions (section 15.1).*
2. ~~Acknowledgement threshold~~ *Decided: the operational thresholds, as in force at the time (setting history), defaults 120 s / 300 s (section 15.3).*
3. ~~Live horizon~~ *Decided: yesterday and today, with L8 and the earlier-work view for older work (section 15.4).*
4. ~~Coverage visibility~~ *Decided: detail with `.diagnostics` or `kitchen.health.view`; basic states for every viewer (section 15.5).*
5. **Permission grants.** Who gets `kitchen.analytics.view`, `.performance`, `.diagnostics` and now `.allStations` (granted by hand in Security Settings)? Still open: nobody has been granted any of them.
6. **Migrations.** `000001` applied locally (section 15.8). `000002` (activity indexes): not applied; the MariaDB benchmark needs an approved database (section 15.9).

---

## 15. Final acceptance refinements (2026-12-23)

Phase 6C.2 was conditionally accepted for local development, with twelve refinements to finish before 6C.3. This section records each decision, result and remaining limitation. Development only: no production access, no Quinos access, no physical printing, no disposable database reset, no automatic permission grant, no `.env` change, and no release version change. Nothing was committed, pushed, merged or deployed. **Phase 6C.3 has not started.**

### 15.1 Analytics permission separation

New permission **`kitchen.analytics.allStations`**: whole-kitchen analytics (every station, whole-kitchen figures). It is listed in Security Settings and **granted to nobody**. Only the simulation's own synthetic accounts hold it.

| Viewer | Analytics scope |
|---|---|
| `kitchen.analytics.view` + `kitchen.analytics.allStations` | Whole kitchen (`null` scope); may narrow to any station |
| `kitchen.analytics.view` + active `kitchen_station_staff` rows | Those active stations only (`AnalyticsAccess::assignedStationIds()`); **no** `kitchen.monitor.*` permission needed |
| `kitchen.analytics.view` alone | Empty scope: the `no_stations` explanation, no figures, no station names |
| `kitchen.analytics.allStations` without `.view` | 403 (page and earlier-work view) |

**Behaviour change (documented):**

- `kitchen.monitor.all` **no longer** gives whole-kitchen analytics. A holder without `allStations` now sees only the stations assigned to them, or nothing.
- Analytics stations no longer require `kitchen.monitor.station`.

Operational station visibility (Live Monitor, Expo, service pages) is unchanged and still follows `kitchen.monitor.*`.

`allStations` grants **only** analytics scope. It gives no operational action, Live Monitor, Expo, runner, recovery, investigation (raw or not), exception, incident, health, station-management or export access. The test `test_an_analytics_only_manager_gains_no_operational_access` checks 22 operational GET routes and 10 POST action routes (each 302/403/419, nothing written). It also checks that the pages carry no operational, investigation, recovery or exception link and no staff analysis, and that no export route exists. Recovery and exception figures keep needing their own permissions ("Unavailable" / absent).

### 15.2 Station-isolation regression

`AnalyticsAcceptanceTest` builds a kitchen where every station has **different** values, so a leak cannot hide behind equal totals:

- sends: HOT 4, BAR 6, PASTRY 8, whole kitchen 17;
- recovery requests: HOT 1, BAR 2, PASTRY 5;
- one HOT + PASTRY multi-station item;
- unique tokens per station for names, items, departments, categories, tables and investigation drill-down paths.

The users tested:

- no station;
- one station (HOT);
- two stations (HOT + BAR);
- `kitchen.monitor.all` with one assigned station (PASTRY);
- `allStations`.

For each user the raw HTML and the embedded JSON were checked for KPI values, chart station lists, tooltip data (`data-kpi-stats`), filter choices, recovery by station, investigation links, oversight (exceptions and incidents are whole-kitchen only) and coverage detail.

Also tested:

- live attention per scope: L4 HOT 0, HOT+BAR 3, PASTRY 1, whole kitchen 4; L8 HOT 1, whole kitchen 2;
- the earlier-work view;
- direct URLs: `stations[]` outside the scope, a mix of in and out, and unassigned work (`0`) all give 403, on both routes;
- a whole-kitchen viewer narrowing to BAR.

Review findings:

- Coverage is collector-wide, not station data. It reveals no station activity.
- L5/L6 need full visibility of the item, and L7's stage comes only from visible facts.
- "Items partly outside your stations" reveals only a count about the viewer's own items.
- **No leak found.**

### 15.3 Acknowledgement thresholds

`AckThresholds` resolves the thresholds **in force at a station at a moment** from `kitchen_setting_changes` (append-only, written by `KitchenSettings::set()` under its write lock) and `kitchen_settings`.

The order of resolution is: the station value, then the system value, then the configured default (`kitchen.monitor.ack.warning_seconds` 120, `overdue_seconds` 300). Within a key:

- the last change at or before the moment gives its new value;
- before the first change, that change's old value applies;
- a key with no change at all gives the stored row.

- **Q1 "Acknowledged on time"** (new timing KPI) uses the thresholds in force when each piece of work became eligible. The basis is shown: "setting history; defaults from the current configuration", with the number of recorded changes. Without history tables it falls back to "reference target: the configured defaults".
- **L4 (now)** uses each station's **current** thresholds, as the Live Monitor does. It shows warning and overdue counts separately.
- **Not recorded, disclosed:** a change of the configured *defaults* (config/env) leaves no history row, so a default in force in the past is assumed to equal today's.

Hand-worked test: BAR thresholds change at 14:00 to warning 30 s and overdue 60 s. Three acknowledgements give Q1 = 2 / 5 = 40 %. The current setting applied to the whole day would give 0 %, and the default would give 60 %.

### 15.4 Management attention and older unresolved work

The default period stays **yesterday and today** (Asia/Jakarta). Older work is not cleared by the date boundary:

- **L8** on the dashboard counts station requirements sent before yesterday that are still unacknowledged (current status; cancelled, ignored and observer work excluded). It links to the new view.
- **`/kitchen/analytics/earlier`** (`kitchen.analytics.earlier`, `kitchen.analytics.view`, same rate limit and station scope) shows L4–L7 over the sends of the 30 days before the horizon, up to 50 outstanding orders (investigation links only with that permission), and L8 for any age. It only reads; nothing is closed or hidden.

Current findings stay visually separate: the dashboard's attention block is a dashed panel labelled "Live now", stating that it is not part of the selected period, and it is never a figure of the period.

### 15.5 Monitoring coverage and data quality

Every viewer gets the basic states, without stream names, collection times or other stations' activity. Each state has its own explanation:

- `no_orders`;
- `no_coverage`, `incomplete_coverage` (any interruption longer than the 300 s tolerance in the period);
- `missing_timestamps` (the viewer's own steps excluded for a missing time, plus sends without a send time for the whole kitchen);
- `stale_evidence` (collector `stale`, `failing` or `circuit_open`), `collector_unavailable`;
- `missing_business_dates`.

The Monitoring box shows the coverage state for everyone. It shows the last collection time, the interruption list and the Q10/Q10b detail only with `kitchen.analytics.diagnostics` or `kitchen.health.view`.

### 15.6 Historical exception status

**Finding: fully supported, with caveats.** `kitchen_exception_events` records every status change in the same transaction as the change:

- `created` (to `open`), from ExceptionRecorder and IncidentService;
- `auto_cleared`, from the condition checkers;
- `status_changed` and `reopened`, from ExceptionWorkflow, under the version check; take() and RecoveryService go through it.

Recurrence does not change status (a `recurred` event with `from` = the status). No code deletes events. Reopen is the only correction path.

Read-only replay of every exception, checking that each has a `created` event, that each event starts from the previous status, and that the replay ends at the stored status:

- local `db_gfs_dashboard`: **40 of 40 match** (71 events, no chain break);
- simulation: **45 of 45**.

Decision: Q14 now shows **"active at period end"** next to "active now", but only when `statusHistoryCheck()` proves the events for every exception of the period. Otherwise it shows current status only, labelled as such. Tested: reopened, auto-cleared, rejected, resolved, recurred, a chain break, a stored status the replay misses, and an exception with no events.

Caveats:

- A future *merge* would need its own status event (`merged_into_id` is never written today).
- Test fixtures that insert exceptions without events correctly read as "unproven".
- No duplicate history infrastructure was added.

### 15.7 Realistic analytics simulation

A **separate simulation profile**: `KITCHEN_SIMULATION=1 KITCHEN_SIMULATION_PROFILE=analytics`, set in the process environment only.

- It uses its own directory (`storage/app/kitchen-simulation-analytics`), its own SQLite files, session cookie, cache and compiled views.
- `kitchen:simulate analytics` refuses outside the profile. The operational actions refuse inside it.
- The operational simulator's files were not modified.
- `kitchen:simulate analytics-heartbeat` keeps the simulated collector current for screenshots.

`AnalyticsScenario` (seed 6302, xorshift32: the same rows for the same anchor) writes 15 service days: 14 complete days ending yesterday, and today up to the build time. All times are simulated. Its contents:

- 4 stations with different preparation durations: medians HOT 706 s, PASTRY 503 s, COLD 356 s, BAR 183 s;
- normal and delayed acknowledgement;
- partial preparation (two-portion lines ready one portion first);
- collection and delivery delays;
- direct service (bar drinks), takeaway, a HOT + COLD multi-station platter;
- full and partial cancellations;
- missing tickets (recovery attempts in every status, and exceptions with full status histories, including reopened and rejected);
- two monitoring interruptions (sends observed late, timing outside coverage);
- missing timestamps (skipped preparation start, sends without a send time, bills without a business date);
- uncertain timestamps (terminal clock offsets unknown or wider than the tolerance);
- a BAR threshold change six days ago;
- two never-acknowledged sends before yesterday (L8);
- five accounts: whole-kitchen manager, analytics-only manager, HOT lead, HOT + BAR lead, unassigned analyst. Passwords are in the profile's `accounts.txt` and never printed.

**Verification.** The generator keeps its own plan of every intended duration and count, derived from its own variables with the dictionary's definitions written out again. It computes avg/median/P90/P95 itself (nearest rank). `verify()` compares the plan with `KitchenMetrics` for yesterday, the last 7 days and the last 14 days:

- T2, T5, T7, T9 and T12 for the whole kitchen;
- T2 and T5 per station;
- V2, V3, Q5 and Q7;
- Q1 at the BAR against the recorded thresholds;
- realism (no zero duration, station order) and L8.

**57 checks, 0 failed.** Two builds give identical checks. Example, last 14 days: T2 n 2,339, avg 73.3 s, median 56 s, P90 111 s, P95 216 s; T5 n 1,846, median 477 s. The output is in `evidence/phase6c2-analytics-dashboard/analytics-scenario-verification.json`. `AnalyticsScenarioTest` runs the same scenario in memory (fixed anchor), checks determinism and every required path, and checks that the action needs the profile.

### 15.8 Local business-date migration (approved, applied)

| Step | Result |
|---|---|
| Environment | `APP_ENV=local`. Connection `mysql` → MariaDB 10.5.6 at 127.0.0.1:3306 on this PC, `SELECT DATABASE()` = `db_gfs_dashboard`. Not the forbidden host. No Quinos connection opened |
| Status before | Kitchen migrations through batch 26 ran. `000001` and `000002` pending |
| Review | Two nullable columns and one index on `kitchen_bill_snapshots`. No backfill. `down()` refuses while any business date is recorded. The guard reads only the target's own `information_schema` |
| `--pretend` | The guard's five table-existence checks, then three `ALTER TABLE kitchen_bill_snapshots` (add `source_business_date`, add `business_date_seen_at`, add index `kitchen_bill_snapshots_business_date_index`, 42 characters ≤ 64) |
| Backup | `storage/app/kitchen-backups/20261223-business-date-migration/`: `kitchen_bill_snapshots` (642 rows) and `migrations` (40 rows), as SQL (with `CREATE TABLE`) and JSON, with SHA-1s, plus before/after fingerprints. `kitchen_bill_history` (0 rows) is not altered |
| Rollback protection | `down()` refuses once dates exist; with none it drops only the two columns and the index. Never an unscoped rollback |
| Run | `php artisan migrate --database=mysql --path=database/migrations/kitchen/2026_12_31_000001_add_kitchen_bill_business_date.php`: **27 ms, batch 27**. `000002` **still pending** |
| After | The original columns of all 642 bill snapshots are byte-identical (SHA-1 over the original columns), and every other kitchen table has the same row count and `CHECKSUM TABLE`. 0 business dates written. Migrations 40 → 41 rows |

Business dates will appear only when the collector next reads a bill (open bills on every cycle). There is no backfill, and Quinos was not queried here.

### 15.9 MariaDB analytics benchmark (prepared; needs approval)

**Not run on MariaDB.** It needs a database that this phase may not create, and the local account cannot `CREATE DATABASE`. `gfs_kitchen_conc_disposable` was neither reset nor reused.

**Harness:** [`evidence/phase6c2-analytics-dashboard/mariadb-analytics-bench.php`](evidence/phase6c2-analytics-dashboard/mariadb-analytics-bench.php), with four actions:

- `preflight`;
- `load`: all kitchen migrations except `000002`, then the synthetic 400-day dataset `storage/app/kitchen-acceptance/phase6c1/bench/bench-400d.sqlite`, opened read-only (`mode=ro`), its hash checked before and after. It applies the 6C.1A synthetic business-date rule;
- `measure`;
- `report`.

For each configuration (no index, each of the four indexes alone, all four) and each window (1, 7, 14, 30, 31 days, plus a 30-day HOT scope), `measure` records:

- index build time, index size (`mysql.innodb_index_stats`, with a fallback to `information_schema`), and insert overhead (20,000 rows in a rolled-back transaction, median of 5);
- for the full dashboard response (HTTP kernel) and for `KitchenMetrics::activity()`: median and P95 of 7 runs, the query count, `EXPLAIN FORMAT=JSON` of every work-item query (access type, key and rows), and a hash of the figures that must be identical in every configuration.

**Safety.** It refuses:

- `APP_ENV` other than local;
- any database not named exactly `gfs_kitchen_analytics_bench`;
- `db_gfs_dashboard`, `gfs_kitchen_conc_disposable` or the Quinos database;
- the forbidden host, and the application or Quinos account;
- a target holding any non-benchmark table.

The Quinos connection is pointed at a file that does not exist, and any query reaching it aborts the run.

**Self-test (SQLite, 40 days, 1 run each; NOT MariaDB evidence):** the harness ran end to end, with every figure identical across configurations ([`mariadb-bench-selftest-sqlite.md`](evidence/phase6c2-analytics-dashboard/mariadb-bench-selftest-sqlite.md)). It also produced a finding that changes the index question:

- **The dashboard does not use the four indexes.** Its work-item queries go through `source_order_id`, and its time stayed the same with or without them (30 days ≈ 2.5 s either way on this small copy).
- **`activity()` (A1–A4) is what they serve, and no page calls it yet.** All four together cut it from 300 ms to 236 ms at 30 days and from 129 ms to 8.5 ms at 1 day.
- The `ready_at` index is never chosen: the existing `(station_key, ready_at)` index already serves that query.
- Insert overhead with all four: 222 → 343 ms per 20,000 rows.

Recommendation, pending MariaDB evidence: do not apply `000002` for the dashboard. Reconsider it, probably without `ready_at`, when a page uses `activity()`.

**Preparation requirements (for approval):**

1. A new, empty database `gfs_kitchen_analytics_bench` on the local MariaDB 10.5.6, `utf8mb4`, created by an administrator.
2. A restricted account (for example `kbench`@`localhost`) with `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP` on `gfs_kitchen_analytics_bench.*` **only**. Optionally `SELECT` on `mysql.innodb_index_stats` for per-index sizes. No privilege on any other database.
3. Credentials supplied in the process environment for the run only (`KBENCH_*`). They are never written to `.env` and never printed.
4. About 1.5 GB of disk for the full 400-day load. Load 10–20 min; measure about 40 min.
5. The database dropped by the administrator after review.

The four indexes are **not** applied to `db_gfs_dashboard`. No daily summary tables were added.

### 15.10 Verification

| Check | Result |
|---|---|
| Full suite | **922 passed, 1 skipped** (the optional one), 11,316 assertions, 318 s (baseline 908 / 907 / 1, 11,017) |
| New tests | `AnalyticsAcceptanceTest` 12 (isolation, permissions, thresholds, L8 and earlier view, coverage states, data-quality states, Q14 at period end); `AnalyticsScenarioTest` 3 |
| Analytics reconciliation | Reconciliation, equivalence with the frozen 6C.1 reference, business-date: 24 passed (517 assertions) |
| Isolation group | Acceptance, dashboard, scenario and Welcome tests: 45 passed (911 assertions) |
| Operational simulator | `kitchen:simulate verify`: **164 checks, 0 failed** (58.7 s) |
| Analytics scenario | `kitchen:simulate analytics`: **57 checks, 0 failed** |
| Profile separation | Analytics action without the profile, operational action in the profile, unknown profile, no simulation: all refused, nothing written |
| Production build | `npm run build` passed. `public/hot` unchanged (`c5e5af6f…`) |
| Screenshots | 45 PNGs in `storage/app/kitchen-acceptance/phase6c2-acceptance/shots/` (git-ignored), listed below |
| Responsive regression | Every shot: no horizontal scroll, no overflowing element in `main`, no clipped KPI value, every chart drawn, no browser error. The Welcome hero's decorative blob reports past the edge at 1024 px; it is clipped by its card, as in 6C.2 |

The 45 screenshots, from the analytics profile server (127.0.0.1:8096, stopped afterwards):

- **unrestricted manager and restricted HOT lead** at 390, 768, 1440, 1920 and 2560 px, light and dark, last 7 days (20);
- manager today, yesterday at P90, last 14 days, BAR with recorded thresholds, and the earlier-work view at 1440 and 390 px; HOT lead earlier view at 768 px;
- HOT + BAR lead, analytics-only manager and unassigned analyst;
- 320, 360 (bottom nav), 430 (pill), 1024, 1280 and 3440 px;
- the seven desktop navigation layouts, the over-31-day refusal, and Welcome.

Script: [`acceptance-screenshots.mjs`](evidence/phase6c2-analytics-dashboard/acceptance-screenshots.mjs).

Small fix found by the screenshots: the earlier-work view now keeps "Kitchen Analytics" active in the navigation (`also` route).

### 15.11 Files (acceptance round, all uncommitted)

| File | Change |
|---|---|
| `app/Services/Kitchen/Analytics/AnalyticsAccess.php` | `allStations`; assigned stations without monitor permissions |
| `app/Services/Kitchen/Analytics/AckThresholds.php` | New: thresholds in force at a station and moment |
| `app/Services/Kitchen/Analytics/CohortState.php` | Q1 against recorded thresholds (within warning, acknowledged) |
| `app/Services/Kitchen/Analytics/KitchenMetrics.php` | `outstandingWork()`, `earlierUnacknowledged()` (L8), Q14 status at period end, `statusHistoryCheck()`, `monitoringCoverage()` |
| `app/Services/Kitchen/Analytics/AnalyticsDashboard.php` | Thresholds, coverage state for all, Q1 KPI, new data-quality states |
| `app/Http/Controllers/Kitchen/AnalyticsController.php`, `routes/web.php` | Earlier-work view |
| `resources/views/kitchen/analytics/{index,earlier}.blade.php`, `resources/js/pages/kitchen-analytics.js`, `resources/views/partials/header.blade.php` | States, Q1, L4 warning/overdue, L8, earlier view, Q14 tooltip |
| `app/Services/Navigation/NavigationMenu.php` | Earlier view keeps the Analytics entry active |
| `app/Http/Controllers/SecuritySettingController.php` | `kitchen.analytics.allStations` listed |
| `app/Services/Kitchen/Simulation/{SimulationMode,AnalyticsScenario,KitchenSimulator}.php`, `app/Console/Commands/KitchenSimulate.php` | Analytics profile and scenario; sim supervisor holds `allStations` |
| `tests/Feature/Kitchen/{AnalyticsAcceptanceTest,AnalyticsScenarioTest,AnalyticsDashboardTest}.php` | New and updated tests |
| `docs/kitchen-operations/evidence/phase6c2-analytics-dashboard/` | Benchmark harness, self-test output, scenario verification, screenshot script |

### 15.12 Unresolved limitations

1. **MariaDB benchmark not run** (§15.9): it needs the approved database and account. Production MySQL is also unmeasured.
2. **Index migration `000002` not applied**, and not recommended for the dashboard on present evidence.
3. **Default thresholds are not historised.** A change of the configured defaults is assumed to have always applied (disclosed).
4. **Exception merge** would need its own status event before period-end status could stay proven.
5. **Business dates** fill in only as the collector re-reads bills. Closed historical bills stay without one unless a separately approved backfill is run.
6. **The earlier-work view** looks back 30 days for collection and service. Older never-acknowledged work is counted in L8 at any age.
7. **No export** (6C.3).
