# Phase 6C.3: configuration refinements, local five-station structure, detailed Kitchen Reports

Development only. Nothing in this phase touches production, writes to Quinos, prints, runs the collector or the
integrity checks against the populated development database, resets a database, applies a migration, changes `.env`
or commits. The analytics index migration (`2026_12_31_000002`) stays pending.

## 1. Summary

| Part | Outcome |
|---|---|
| A. Security and collector | Secret scans limited to approved project directories; external credential files never inspected. Every collection cycle refreshes one settings snapshot, so a configuration change applies from the next cycle, with no per-item queries. All work-item writers checked against the collector lock (7 regression tests). |
| B. Five stations (local only) | Main Kitchen, Pizza, Beverage Bar, Cake & Dessert and Gelato Bar applied through the portal services, all Observation Only. TEST-KDS deactivated with its history kept; #16 and #17 classified legacy; 27 approved Gelato rules applied. Verified backup taken first. Only the eight expected tables changed. **The Gelato portion rule was not applied (awaiting a decision).** |
| C. Kitchen Reports | One hub (one navigation item and a link from the Analytics dashboard) with 12 reports, all calculated by `KitchenMetrics`/`CohortState`. No second engine. |
| D. Investigation | 13 investigation dimensions; restricted details behind the new `kitchen.analytics.details`; every stage kept apart; paper always "Not observable". |
| E/F. Standards and interface | Local records only, 0 Quinos queries, station isolation per request, 31-day limit, both date bases, server-side pages, query count independent of rows. Light/dark, all navigation layouts, 320–3440 px. |
| G. Acceptance | Five bills, 23 December and both simulators verified. Every report reconciles with the calculation service. 1038 tests (1037 passed, 1 optional skip). See section 7. |

One change affects accepted analytics behaviour and needs review: the T2/Q1/L4/L8 refinement (section 6.3).
Historical and Observation Only work is no longer counted as staff lateness.

## 2. Part A: security and collector refinements

### 2.1 Credential handling

- Secret scans in this phase are limited to the approved project directories (`app`, `config`, `database`, `docs`,
  `resources`, `routes`, `tests`, `storage/app/kitchen-acceptance`, and the session scratch directory for files this
  session wrote).
- External credential files are never opened, measured or sampled: no contents, no length, no first line. The
  concurrency credential file used in 6C.2G was not accessed in this phase.
- The rule is kept in the assistant's standing instructions for this project, so it also applies to later phases.

### 2.2 Settings consistency

**Finding.** The scheduled collector (`kitchen:collect --scheduled`, every minute) runs its cycles in one PHP process for
about 50 s (`CollectorRunner`, `loop_seconds`). Two in-process caches can outlive a cycle there:

| Cache | Lifetime before 6C.3 | Used inside a cycle by |
|---|---|---|
| `KitchenSettings` (container *scoped* instance, rows cached for its scope) | the whole process (~50 s) | the work-item builder: operating mode, Expo coordination policy, service policy |
| `PrinterClassification::all()` (per-application WeakMap) | up to 30 s | the work-item builder: legacy printers create no station work |

6C.2G already made the builder stop using the container's settings instance (it read a fresh instance per run). The
remaining gaps were that the printer classification could stay up to 30 s stale across cycles, and that the builder read
the classification once **per line** from the 30 s cache, so one cycle could in principle mix two classifications.

Every other configuration-dependent service was reviewed:

| Service | Runs in | Settings read | Result |
|---|---|---|---|
| `ConfigTimeline`, `StationResolver`, `StationMap`, `RoutingRules::load()` | collector cycle (builder) | created fresh per builder run | coherent per run |
| `AcknowledgementChecker`, `WorkflowChecker`, `CoordinationChecker`, `ServiceChecker`, `ConfigIntegrityChecker`, `IntegrityChecker` | `kitchen:check` (one-shot process every minute) | the scoped `KitchenSettings` of that process | one snapshot per run |
| `MonitorFeed`, `ExpoFeed`, `ServiceFeed`, `ServiceActions`, `Acknowledgement`, `Preparation`, analytics | HTTP requests | a fresh scope per request | per request |
| `config('kitchen.*')` (`$cfg`) | everywhere | file and `.env` configuration | changes only with a deployment (`deploy-update.ps1 -ConfigOnly`), by design |

**Change.**

- `KitchenSettings::refresh()` drops the cached rows.
- `KitchenCollector::cycle()` refreshes the settings instance and flushes `PrinterClassification` at the start of every
  cycle, then passes that one instance to the builder (`WorkItemBuilder::sync(..., settings:)`).
- `kitchen:check` passes the settings instance its checkers use (`AcknowledgementChecker`), so the builder and the
  checkers of one run share one read.
- A standalone caller (the Monitor feed catch-up) gets a fresh read inside the builder's transaction.
- The builder reads the legacy printer ids once per run, not once per line.

**Effect.** A setting or printer classification saved by staff applies from the **next cycle** (at most one cycle,
5 to 60 s), not when the collector process exits. Within a cycle every line uses the same snapshot. Settings are loaded
once per cycle with one query (all rows, lazily, only when a line needs placing); no per-item or per-station settings
query was added. Work items already created keep the mode, responsibility and policy recorded at their creation; nothing
is recalculated or remapped.

### 2.3 Single-writer protection

Every entry point that creates kitchen work items goes through `WorkItemBuilder::sync()`. It takes the builder lock (a
locking read of the `kitchen_collector_state` row `work_items`) before reading the cursor, and inserts with a plain
INSERT after locked existence checks (Phase 6C.2F; verified on MariaDB in 6C.2G).

| Entry point | Outer guarantee | Builder lock | Writes kitchen lines |
|---|---|---|---|
| Collector cycle (`kitchen:collect`, scheduled and manual) | run lock `kitchen-collector` (cache store `lock_store` or default), `withoutOverlapping(3)` | yes, inside the cycle transaction | **yes** (the only writer) |
| Monitor feed catch-up (`/kitchen/monitor/feed` when `WorkItemBuilder::behind()`) | `Cache::lock('kitchen.monitor.sync', 15)` | yes | no |
| `kitchen:check` (`AcknowledgementChecker::run`) | `withoutOverlapping(5)` | yes | no |
| Routing preview (`RoutingRuleService` impact, `WorkItemBuilder::simulate()`) | none needed | not taken | no; writes nothing at all |

Alternative paths that do not use these guarantees, all by design and all outside the application database:

- **`kitchen:dry-run`** runs the collector without the run lock (`useLock: false`), but swaps `kitchen.app_connection` to
  an isolated in-memory SQLite database first. It never writes the application database.
- **`kitchen:simulate`** (operational) runs `CollectorRunner::run('manual', false)` against the simulation SQLite files
  only (`SimulationMode::assertIsolated`; refused unless `KITCHEN_SIMULATION=1` and `APP_ENV` local or testing).
- **`AnalyticsScenario`** (`kitchen:simulate analytics`) inserts kitchen lines and work items directly, bypassing the
  builder, but only in the analytics profile database, refused unless that profile is selected and its database is empty.

Design boundaries, documented rather than changed:

- The builder's cursor (`max(work_items.source_line_id)`) assumes one kitchen-line writer at a time: the collector,
  serialised by its run lock. A second collector writing lines concurrently (for example two hosts with separate file
  cache stores, or a collector run with `useLock: false` against the application database) would break that assumption.
  The run lock needs a store shared by every collector process: `file` on one host (the current setup) or a shared
  `redis` or `database` store across hosts. The `array` store (used by PHPUnit) does not protect across processes.
- The Monitor feed's `kitchen.monitor.sync` lock only avoids redundant work. Correctness comes from the builder lock.

Regression tests (`CollectorSingleWriterTest`, 7):

- a change committed during a cycle waits for the next cycle, and one cycle makes one settings read;
- a printer classified legacy by another process applies from the next cycle. This test was checked to fail with the
  per-cycle flush removed;
- `kitchen:check` places lines with the snapshot its checkers use (one settings read);
- the collector cycle, the Monitor feed catch-up and `kitchen:check` each take the builder lock row before the first
  work-item insert; only the collector cycle writes kitchen lines;
- a collector run refused by the run lock (`skipped_locked`) writes only its own run record.

## 3. Part B: local five-station configuration (applied 2026-12-24 17:38)

Applied to the **local development application database only** (`db_gfs_dashboard`, MariaDB 10.5.6 on this PC), through
the portal's services and their audit trail: `StationService`, `KitchenSettings::set`, `PrinterClassification::set` and
`RoutingRuleService` (draft, preview, apply). No direct SQL updates were made. The harness is scratch `p6c3/five.php`. It
uses one code path for the isolated preview and the apply, so what was applied is what was previewed.

### 3.1 Checks before applying

| Check | Result |
|---|---|
| Database identity | `db_gfs_dashboard` and `db_gundaling`, both 10.5.6-MariaDB on 127.0.0.1, server host = this PC; `APP_ENV` local; collector, exception detection and physical printing off; configuration not cached; collector runs 39 (unchanged throughout) |
| Fresh backup | `storage/app/kitchen-backups/20261224-phase6c3-five-stations/`: 44 tables (42 kitchen tables, `migrations`, `staff_audit_logs`), 27,137 rows, `.sql` + `.json` per table, manifest sha1 `970c377a…dc23`. Verified: 44/44, no problems. The apply re-verified it before writing |
| Printer identities (current configuration snapshot) | #1 `KITCHEN PRINTER`, #2 `BILL PRINTER` (inactive in Quinos, Kitchen Display on), #5 `BAR PRINTER`, #12 `PIZZA PRINTER`, #14 `cake printer ` (trailing space, kept exactly), #16 `Western Printer` (inactive, Kitchen Display off), #17 `asian printer` (inactive, Kitchen Display on). The apply refuses if any name differs |
| TEST-KDS | Station 1, active, version 6. Assignments in force: #17 prepare, #1 paper expectation (and one discarded draft for #12). 17 work items, all `pending` in observation mode, none acknowledged, started or ready (created 24 Dec 08:58–12:15 by the catch-up). 0 routing rules, 0 station staff, 0 recovery cases, 0 work-item events, 6 station events. **Safe to deactivate:** deactivation ends its two assignments from now; its work items, events and history are not touched |
| Gelato rules | The 25 Gelato-category modifiers on BILL PRINTER (excluding T.Skip) in the current snapshots are **exactly** the 25 ids of the reviewed 6C.2G preview (none missing, none extra). T.Skip is item 1989 (Gelato category, modifier, active). Category 19 is `Merchandise` (64 items, 40 on BILL PRINTER); category 41 is `Gelato` |
| Accounts | The audit actor is the existing account #1, which already holds `kitchen.stations.manage`, `kitchen.stations.view` and `kitchen.monitor.configure`. No account was created and no permission granted |
| Preview | On a fresh isolated SQLite copy of the live database (42 tables, 27,052 rows), with every connection SQLite: the same results as the apply below. The history hash covered 35 tables and 27,042 rows (every kitchen table except the 7 configuration tables), identical before and after. 0 Quinos queries |

### 3.2 What was applied

1. **TEST-KDS** set inactive with a reason. Its assignments #17 (prepare) and #1 (paper expectation) ended at 17:38:52.
   `valid_from` is kept, so the history stays readable.
2. **Five stations** were created, given printers, previewed and applied, each set to **Observation Only**:

   | Station | Code | Printer (prepare) | Station preview |
   |---|---|---|---|
   | Main Kitchen | MAIN | KITCHEN PRINTER #1 | resolves `ROUTING_UNMAPPED_PRINTER` #1; no warning |
   | Pizza | PIZZA | PIZZA PRINTER #12 | resolves #12 |
   | Beverage Bar | BAR | BAR PRINTER #5 | resolves #5 |
   | Cake & Dessert | CAKE | cake printer #14 | resolves #14 |
   | Gelato Bar | GELATO | none | nothing raised |

3. **Legacy printers:** asian printer #17 and Western Printer #16 were classified legacy, with a reason.
4. **Gelato rules** on BILL PRINTER #2, 27 in all, previewed with no conflicts and applied prospectively:
   - 25 follow-parent item rules (the confirmed modifiers);
   - T.Skip as an instruction;
   - Merchandise (category 19) excluded. Its kitchen records stay as evidence, and a missing kitchen record is still
     detected (the preview's warning).

   Rule preview, last 7 days (493 lines): 2 lines would move from unassigned to excluded. No responsibility was added
   or removed, Expo is unchanged, and there are 0 open exceptions.

**Not applied:**

- **The Gelato portion rule.** The 6C.2G preview also had a category rule sending Gelato portions (category 41 on BILL
  PRINTER) to the Gelato Bar station. This phase's approval lists only the three rule kinds above, so the portion rule
  was not applied. Gelato Bar therefore has no work yet. Applying that rule is a one-step portal action when approved.
  In the reviewed preview it added 84 preparation responsibilities over 7 days.
- **The 72 pending management decisions** stay unresolved: pastry, buffet packages, takeaway packaging and uncertain
  BILL PRINTER items, among others.
- **Nothing was remapped retrospectively.** No collector or integrity-check run was made, and no workflow was
  activated (every station is Observation Only).

### 3.3 Verification after applying

A hash comparison of all 46 tables before and after (`p6c3/snap.php`): only these changed.

| Table | Before → after | Note |
|---|---|---|
| `kitchen_stations` | 1 → 6 | TEST-KDS status and version; 5 new stations |
| `kitchen_station_printers` | 3 → 7 | 2 TEST-KDS rows ended; 4 new assignments |
| `kitchen_station_events` | 6 → 21 | append-only; the first 6 rows unchanged |
| `kitchen_settings` / `kitchen_setting_changes` | 0 → 7 / 0 → 7 | 5 operating modes, 2 printer classifications, each with its change record |
| `kitchen_routing_rules` / `kitchen_routing_rule_events` | 0 → 27 / 0 → 28 | |
| `staff_audit_logs` | 42 → 92 | append-only; earlier rows unchanged |

Every other kitchen table is unchanged: work items, work-item events, kitchen lines and orders, sales snapshots,
exceptions, findings, observations, coverage, activity, recovery and collector state. `staff_users`,
`security_permissions` and `migrations` are unchanged. The analytics index migration is still the only pending one.
The backup's own verify reports differences only in those eight tables.

Restore, only with approval: for each changed table, `DROP TABLE` and run its `.sql` file from the backup folder.

## 4. Part C: Kitchen Reports

### 4.1 Where to find them

- **One hub**, `/kitchen/reports` (route `kitchen.reports`), with one navigation item, **Kitchen Reports**, in the
  Kitchen Operations group (sidebar, mobile bar and Welcome page, from the one menu definition). There is no sidebar
  item per report.
- A **Detailed reports** button on the Kitchen Analytics dashboard opens the hub.
- Each report is `/kitchen/reports/{report}` (`kitchen.reports.show`). The journey of one bill is
  `/kitchen/reports/journey/{bill}` (`kitchen.reports.journey`).
- The hub lists the two priority reports first (**Start here**). A report the viewer may not open is shown greyed,
  with the permission it needs, and no link.
- Every route requires `kitchen.analytics.view` and uses the `kitchen-analytics` rate limiter. Each report checks its
  own permission again in the controller.

### 4.2 One calculation

No second engine. Every figure on a report is a `KitchenMetrics` figure:

| Report | Figures (metric dictionary) | Calculation |
|---|---|---|
| 1 Order Journey | V1–V3, V2a, V2c, V10; per send: station work acknowledged / ready, V10 outcome, findings | `cohortGroups()` (one group) |
| 2 Missing Kitchen Records | Q6 (system-detected), uncertain findings apart, Q6b, Q10 kitchen lines; Q6 / Q6b by day | `oversight()`, `oversightByDay()`, `monitoringCoverage()` |
| 3 Station Activity | V4, V7 per station, recorded work mode; A1, A2, A4 (event day); median T2, T5 | `cohortGroups()`, `activity()` |
| 4 Item Preparation | V5 per item, Q2; per category; T3, T5 (median, P90, samples) | `cohortGroups()` by item and category, `groupFigures()` |
| 5 Acknowledgement Performance | T2 (n, median, P90, P95, open, excluded), Q1; by station, send hour, day | `cohortGroups()` by hour and day |
| 6 Preparation Time | T3, T4, T5 by station, item and category; T5 distribution | `cohortGroups()`, `CohortState::distribution()` |
| 7 Expo and Multi-Station Coordination | X1, X1a, X2, X3; one station or several: T7, T12, V10 | `coordination()` (new) |
| 8 Collection and Serving | Q3, Q4; T6–T12; V8 per item, V9, Q13 | `cohortGroups()` |
| 9 Cancellations and Voids | Q5, V3c; V5 cancelled per item; V7 cancelled per station | `cohortGroups()` |
| 10 Recovery and Reprints | Q7, Q8, A8; recovery requests; Quinos `reprint_order` / `reprint_receipt` activity | `cohortGroups()`, `recoveryByStation()` |
| 11 Exceptions and Incidents | Q14, Q9, Q12, Q6b; exceptions first observed | `exceptionsByCode()`, `oversight()` |
| 12 Monitoring Coverage and Data Quality | Q10, Q10b, collector runs, evidence (live / historical / undated); Q11, R1–R3, exclusions by reason | `monitoringCoverage()`, `interruptions()`, `cohortGroups()` |

Two additions to `KitchenMetrics` serve the reports:

- **`cohortGroups()`** builds the cohort state of each group of facts (item, category, hour, day, bill) in one pass,
  with the same rules and context as `cohort()`. A group holding every fact gives exactly the `cohort()` figures
  (tested).
- **`coordination()`** adds X1–X3 (dictionary §11).

The descriptive counts the reports add are counts of records by a recorded attribute: station work by recorded work
mode, voided bills, cancellation notices, collector runs by result, findings per send. They are labels, not
calculations. A report never computes a duration, rate or percentile itself.

### 4.3 The Order Journey of a bill

`OrderJourney` takes the cohort facts of the bill's send days (at most 31) from `cohortGroups()`, plus a few bounded
queries for labels and evidence (32–33 queries for any bill on the local data). Each item shows the stages separately:

| Stage | Evidence | Never |
|---|---|---|
| Sale recorded | The linked sales line, with confidence and POS terminal | Assumed from a kitchen record |
| Kitchen record observed | The kitchen line; live or historical import (with when it was first seen) | — |
| **Paper printed** | **Always "Not observable"** | Inferred from a kitchen record |
| Expected station / Observed routing | Station work (assignment, role, recorded work mode) / the recorded printers and routing status | Today's configuration |
| Screen observation | `screen_seen_at` ("a screen showed it, not a staff action") | Treated as acknowledgement |
| Staff acknowledgement, Preparation started, Ready | The work item's own times; **Not applicable** for Observation Only, and for preparation and readiness where the station does not record them | A zero time |
| Collected, Served | The pass service record (quantities and first times); not applicable when other stations of the item are outside scope | — |

The journey also lists:

- Sales lines with no kitchen record, with the expected printer at sale. Each is labelled with its finding: missing
  (system-detected), uncertain (inferred), not sent to the kitchen display, voided before sending, or no finding
  recorded. A modifier or instruction carried on its parent's kitchen line counts as recorded.
- The bill's exceptions.
- **Reprints requested in Quinos** (activity log), kept apart from **portal recovery** requests.

Links lead to Order Investigation, the Exception Centre and the Recovery Centre, where the viewer's permissions
allow.

### 4.4 Files

| File | Role |
|---|---|
| `app/Services/Kitchen/Reports/ReportRequest.php` | Selection and investigation filters (validated server-side) |
| `app/Services/Kitchen/Reports/ReportContext.php` | Labels and filters per chunk of facts (batched) |
| `app/Services/Kitchen/Reports/KitchenReports.php` | Catalogue, permissions per report, the twelve builders |
| `app/Services/Kitchen/Reports/OrderJourney.php` | The journey of one bill |
| `app/Http/Controllers/Kitchen/ReportController.php` | Hub, report, journey |
| `app/Services/Kitchen/Analytics/KitchenMetrics.php` | `cohortGroups()`, `groupFigures()`, `coordination()`; `fromStates()` honours `restricted` |
| `app/Services/Kitchen/Analytics/CohortState.php` | T2/Q1 refinement (section 6.3) |
| `resources/views/kitchen/reports/{index,show,journey,_table,_cell}.blade.php` | Hub, report, journey, table and cell partials |
| `resources/js/pages/kitchen-reports.js` | In-place sorting of breakdown tables |
| `routes/web.php`, `NavigationMenu.php`, `SecuritySettingController.php`, `kitchen/analytics/index.blade.php` | Routes, one navigation item, the `kitchen.analytics.details` label, the dashboard link |
| `tests/Feature/Kitchen/KitchenReportsTest.php` | 16 tests |

## 5. Part D: investigation

### 5.1 Filters

Every filter narrows the facts **inside** the calculation (`ReportContext::keep()`), before anything is counted:

| Filter | Who | Notes |
|---|---|---|
| Period, date basis, stations, order type, service workflow, department, category | Report viewers | The Kitchen Analytics selection itself, shared with the dashboard (≤ 31 days; send date or Quinos business date) |
| Bill ID, invoice number, order number, table | `kitchen.analytics.details` | Without it they are ignored and the page says so (they cannot be used to probe) |
| Item, printer, POS terminal, time from / to (WIB) | Report viewers | Item, terminal: part of the text; printer: as Quinos routed the line |
| Exception reference | `kitchen.exceptions.view` and every station in scope | The bills that exception names |
| Evidence confidence | Report viewers | high, medium, low, not linked to a sale |
| Monitoring coverage | Report viewers | Live monitoring or historical import |

A filtered report's figures are the `KitchenMetrics` figures of the kept facts. Whole-kitchen figures that describe no
fact (V2b, V2c, V3b, V3c) are null, as under a station scope.

### 5.2 Permissions

| Report | Needs (besides `kitchen.analytics.view`) |
|---|---|
| Order Journey (list and per bill) | `kitchen.analytics.details` (new, **never granted**) |
| Missing Kitchen Records, Exceptions and Incidents | Every station in scope (`kitchen.analytics.allStations`) and `kitchen.exceptions.view`; bill and table columns also need details |
| Acknowledgement Performance, Preparation Time | `kitchen.analytics.performance` |
| Recovery and Reprints | `kitchen.recovery.view`; Quinos activity with every station in scope only |
| Monitoring Coverage and Data Quality | `kitchen.analytics.diagnostics` or `kitchen.health.view`; exclusions, checks and matching need diagnostics |
| Station Activity, Item Preparation, Coordination, Collection and Serving, Cancellations | None more; their timing columns need `kitchen.analytics.performance` |

A section the viewer may not see is not built, so its data never reaches the page. The page names what is hidden and
the permission it needs. Station isolation is enforced on every request through `AnalyticsAccess::scope()` (403 for
a station outside the viewer's scope). An item with no work in scope is absent. A partly visible item shows only the
stations in scope. Sales lines without a record, exceptions and Quinos activity name no station, so they are shown
with every station in scope only. The journey of a bill with nothing in scope answers 404.

`kitchen.analytics.details` is added to the Security Settings list. No real user was granted it, or any other
permission.

### 5.3 Observable and not observable

- Physical paper printing: **Not observable**, on every report and every journey item.
- Reprint requested in Quinos (activity log) and portal recovery requests are separate rows and sections. Neither is
  shown as paper printed, and recovery "receipt reported" is labelled a staff statement.
- Historical imports and Observation Only stations never give staff timings (section 6.3).

## 6. Parts E and F: standards and interface

### 6.1 Reporting standards

- **Data source.** Application database only. Zero Quinos queries (tested, and measured in Part G). Read only, no
  cache.
- **Selection.** 31-day maximum, presets in Asia/Jakarta dates, send date or Quinos business date. Sends without a
  business date are disclosed (V2c card), never moved. Historical imports are counted on every report (V2a card,
  with a note) and kept apart by the coverage filter.
- **Routing and work modes.** Historical routing and work modes come from the work items themselves (recorded at
  creation), never from today's configuration.
- **Timings.** Unavailable timings are excluded, with their reason, and never shown as zero. Median, P90 and P95
  appear wherever a duration is shown.
- **Counting.** A multi-station item is one order item (X1, V3). Its station work counts at each station (V4), never
  added up.
- **Tables.** The main table of every report is sorted and paged on the server (25, 50 or 100 rows; an unknown sort
  key falls back to the default; unavailable values sort last in both directions). Breakdown tables are complete on
  the page and sort in the browser.
- **Queries.** About 7 batched queries per chunk of 500 sends. The count does not grow with rows (tested).

### 6.2 Interface

- **Design.** The GFS Portal design language: `gfs-card`, `x-kitchen.page-head`, `x-kitchen.section`, CSS variables
  for text and borders, green actions, amber notices. No `dark:` variants (tested over the report views).
- **Components.** Summary cards with the metric id, the filter panel, sortable tables, empty states with a reason,
  investigation links, a "Not shown with your permissions" box, and "How to read this report" notes.
- **Layout.** One column on phones. Cards in 2 / 3 / 4 / 6 columns (from 1920 px). Breakdown tables in two columns
  from 2400 px. Wide tables scroll inside their card.
- **Unavailable values.** "Not available" (italic, muted) for a null number, and "—" for a text not recorded. A card
  with no value reads "Not available", never 0.
- **Exports.** None. Excel exports are Phase 6C.4.

### 6.3 Refinement of the shared calculation (T2, Q1, L4, L8)

Building the acknowledgement report showed two cases where the shared calculation counted work as late staff:

1. **Observation Only work.** Its owed acknowledgement could appear as T2 "still open" and Q1 "overdue". Observation
   Only records no staff action, so the work owes none.
2. **Unacknowledged historical work.** Work whose timing was not observed live (historical import, outside coverage,
   replayed, unavailable) counted as T2 outstanding and Q1 overdue. Live attention (L4) already excluded it; the
   cohort figures did not.

On the 23 December data, the second case alone was **372 requirements**: Q1 would have read 0% compliance, all from
historical imports. That is exactly the inference Part D forbids.

The fix sits in the one calculation service, so the dashboard and every report agree:

- `CohortState::requirementTimes()` excludes Observation Only work (`observation_only`) and unacknowledged work not
  observed live (`not_observed_live`) from T2. Neither is ever outstanding or overdue in Q1.
- `outstandingWork()` (L4) and `earlierUnacknowledged()` (L8) skip Observation Only work.

The frozen 6C.1 reference comparison applies this difference exactly, requirement by requirement, from the facts
(`AnalyticsEquivalence::refinedReference()`), and every other figure is still compared unchanged: 84 cohort
comparisons pass. The metric dictionary (§5 T2, §6 Q1, §10 L4/L8) records the rule.

### 6.4 Fixes from the browser checks (Part G)

- **Page overflow on phones.** A visually hidden "Links" table header was positioned relative to the page, not its
  scrolling table, and widened the page by up to 979 px. Every table scroller is now its own containing block
  (`relative`), and that header is only rendered when the column has no visible label. A test checks every report
  view.
- **Bill numbers.** Bills were shown as grouped counts ("186,139"). Identifiers now use the `id` cell format (plain
  digits, numeric sort).
- **Historical acknowledgement.** The Order Journey row showed "0 / 8 acknowledged" for historical sends. It now reads
  "Not observed live", and the denominator counts only work a screen showed live (the same rule as T2). Station
  Activity keeps the recorded status distribution (V7, which reconciles with the dashboard), with a note that
  historical work's "awaiting acknowledgement" status is not a delay. Both are tested.

## 7. Part G: acceptance

All read-only on the local application database (`db_gfs_dashboard`, env `local`) using an unsaved reviewer (no
permission grants, no writes). Script: `p6c3/accept.php` in the session scratch area.

### 7.1 Bills

All five bills are historical imports: no sales outcome can be judged, and every station stage reads "Not recorded"
or "Not applicable", never zero.

| Bill | Sends / items | Journey | Findings and evidence |
|---|---|---|---|
| 186108 | 3 / 15 | 53 ms, 33 queries | 7 uncertain kitchen records (probable missing, inferred); 3 lines not sent to the kitchen display; 2 reprints requested in Quinos; paper "Not observable" ×15 |
| 186094 | 4 / 11 | 32 ms, 33 queries | 2 uncertain kitchen records (probable missing) |
| 186101 | 2 / 7 | 31 ms, 32 queries | 1 TEST-KDS Observation Only placement (stages "Not applicable"); no findings |
| 186078 | 12 / 40 | 33 ms, 33 queries | 2 lines without a kitchen record and no finding recorded; 4 not sent to the kitchen display. Modifiers linked to their parent are no longer listed (regression-tested) |
| 185729 | 2 / 2 | 13 ms, 32 queries | Sale not recorded (business date 19 Dec); 1 possible duplicate and 2 kitchen records without a sales line |

### 7.2 The 23 December dataset

- 119 sends, 373 order items, all 119 historical imports (V2a).
- **All 12 reports reconcile** with `KitchenMetrics` for the same selection: cards, totals and per-station figures.
- T2: 0 samples, 372 excluded `not_observed_live`, 0 outstanding; Q1 "Not available" (0 judged). Before the 6.3
  refinement this day read 0% compliance from historical work alone.
- Business-date basis: same totals; V2c (sends without a business date) 0, disclosed on the card.
- Main Kitchen scope: 0 rows. The new stations were not applied retrospectively.
- Missing Kitchen Records: 0 system-detected missing (Q6), 2 bills with uncertain records, 9 findings.
- 0 writes; 1,979 queries, all on `mysql`; 0 on `reports_mysql`.

### 7.3 Performance (local MariaDB, all stations, per report)

| Range | Time | Queries |
|---|---|---|
| 1 day | 5–12 ms | 10–22 |
| 7 days | 13–63 ms | 22–33 |
| 30 days | 12–86 ms | 22–33 |
| 31 days | 12–88 ms | 22–33 |

The query count does not grow with the range or the number of rows. Missing Kitchen Records and Exceptions read
their findings directly and stay near 12–15 ms.

### 7.4 Tests, simulators and build

| Check | Result |
|---|---|
| Full suite | 1038 tests: 1037 passed, 1 optional skip; 21,598 assertions; 331 s |
| `KitchenReportsTest` | 16 tests, 310 assertions |
| `CollectorSingleWriterTest` | 7 tests |
| Analytics equivalence + business date | 8 tests, 8,644 assertions (refined reference, section 6.3) |
| `kitchen:simulate verify` | 169 checks, 0 failed |
| `kitchen:simulate analytics` | 57 checks, 0 failed |
| `npm run build` | OK |

### 7.5 Browser checks and screenshots

168 headless Edge screenshots of pages rendered from an isolated, name-masked SQLite copy of the local data (no
MariaDB or Quinos connection). They cover the hub, all 12 reports, five bill journeys, the filters, an invalid
selection, the business-date basis and a restricted user:

- widths 320, 390, 768, 1280 @150%, 1536 @125%, 1920, 2560 and 3440 px, light and dark;
- desktop layouts classic, overlay, push, reveal, rail, expanding and floating; mobile drawer, bottom bar and pill.

Result: **0 page or content overflow** in all 168 after the 6.4 fixes, and dark mode active on every dark shot. The
403 page for a restricted user uses the portal's always-dark error design. A restricted user sees 7 blocked reports
on the hub and gets 403 on the journey and Order Journey pages.

Screenshots: `storage/app/kitchen-acceptance/phase6c3/` (git-ignored), with `report.json` (overflow measured per shot).

### 7.6 Open items for review

1. **The Gelato portion rule** (category 41 on BILL PRINTER → Gelato Bar): not applied, awaiting a decision (3.2).
2. **The T2/Q1/L4/L8 refinement** (6.3) changes accepted analytics figures for historical and Observation Only work.
3. The 72 pending management decisions stay unresolved.
4. The analytics index migration `2026_12_31_000002` stays pending. Excel exports are Phase 6C.4 (not started).
