# Phase 6C.1A: kitchen analytics performance, business date and Welcome page refinements

Status: **implemented locally (2026-12-23), uncommitted, awaiting review.** Development only: no production access, no Quinos connection in this phase, synthetic data only. No application or disposable database reset, no `.env`, Docker, Cloudflare, Microsoft Graph or Report Cache change, and no release version change. **Phase 6C.2 has not started.**

Related: [analytics-architecture.md](analytics-architecture.md), [analytics-metric-dictionary.md](analytics-metric-dictionary.md), [analytics-reconciliation.md](analytics-reconciliation.md), [phase6c1-implementation.md](phase6c1-implementation.md). Evidence: [evidence/phase6c1a-analytics-benchmark/](evidence/phase6c1a-analytics-benchmark/) (scripts) and `storage/app/kitchen-acceptance/phase6c1a/` (local measurements and screenshots, git-ignored).

---

## Contents

1. Summary
2. Welcome page card titles
3. Quinos business date
4. Date bases
5. Performance root cause
6. Indexes
7. Optimisation
8. Daily summaries
9. Reconciliation
10. One calculation service
11. Verification
12. Files changed
13. Open points for review

---

## 1. Summary

| Part | Outcome |
|---|---|
| Welcome titles | Every module card's title wraps to two lines instead of being cut to one. The full text is kept in the DOM and the link's accessible name. Cards in a row are equal height. No font-size change, no query added. Checked at 11 widths and two Windows scalings (section 2) |
| Analytics permissions | Five keys designed: `kitchen.analytics.view`, `.performance`, `.diagnostics`, `.export`, `.staff`. Each has its responsibility, its boundaries and the no-inference rules. **None implemented, none granted** ([analytics-architecture.md](analytics-architecture.md), section 8.1) |
| Business date | `DATE(tbl_sales.date)` is the authoritative field (section 3). The collector records it with when it was learnt and keeps every change in the bill history. It is nullable and never inferred. Migration `2026_12_31_000001`, **not applied to the local application database** |
| Date bases | Business cohort built; calendar, send and activity dates as before. A 04:00 portal operational day is available as a labelled parameter, not the default. Operational completion date defined, not built. Sends without a business date are disclosed (`V2c`) |
| Root cause | The 6C.1 cost was **PHP object work, not SQL**: Eloquent hydration, per-line evidence objects, Collection lookups and repeated aggregation. At 30 days SQL execution and fetching took 0.51 s of 9.1 s (section 5). Indexes could not have fixed it |
| Optimisation | Plain rows, links indexed once per chunk, integer quantities, frequency-map durations, one mergeable state. Activity service quantities aggregated in SQL. **Figures identical to 6C.1** in every window and scenario |
| Speed (SQLite, uncached) | 1 d 310 → 48 ms; 7 d 2.1 → 0.35 s; 30 d 9.4 → 1.6 s; 90 d 27.3 → 5.0 s; 400 d 121.8 → 22.0 s (5.4 to 6.5 times faster). **Targets met for 1, 7 and 30 days. 90 days misses by 0.02 s at the median (P95 5.1 s); 400 days misses (22 s vs 10 s).** From per-day states (prototype), 90 d 0.22 s and 400 d 1.3 s |
| Indexes | Seven candidates measured one by one. **Four proposed** (`kitchen_work_items` acknowledged, preparation start, first and full readiness): activity counts for 30 days ~340 → ~17 ms each. Three rejected (no measurable benefit). Guarded migration `2026_12_31_000002`, **not applied locally** |
| Daily summaries | Prototype on the benchmark copy only. Benefit demonstrated: 90 d 0.22 s, 400 d 1.3 s, identical figures. 30 days and less do not need it. **No application table added.** The design and the decision are in section 8 |
| Reconciliation | 6C.1 frozen as a reference. Every scenario, 84 random comparisons and every benchmark window are identical. Six intentional differences, all documented. **Unexpected differences: 0** |
| Verification | 886 tests (885 passed, 1 optional skip, 10,704 assertions); simulator 159 checks, 0 failed; build OK; Welcome regression at 11 widths and two scalings; reconciliation 0 unexpected differences; benchmarks before and after |

## 2. Welcome page card titles

**Change** (`resources/views/welcome/_module-card.blade.php`, used by every module card on the Welcome page, kitchen and other groups):

| Before | After |
|---|---|
| `text-sm font-semibold truncate`: one line with an ellipsis ("Consumption by W…" at four columns) | `text-sm font-semibold leading-snug line-clamp-2 wrap-break-word`: wraps naturally to at most two lines. A word longer than the card breaks instead of overflowing |
| Title row `items-center`, arrow centred on one line | `items-start`, arrow aligned to the first line (`mt-0.5`) |
| Description `mt-0.5` | `mt-1`: visibly separate from a two-line title |

Unchanged:

- font size, colours and brand styling;
- dark mode: `var(--text-primary)` and `--text-muted`, no `dark:` variant;
- hover lift, shadow, arrow and green title;
- keyboard focus: the card is still one `<a>`;
- the responsive grid (`.gfs-module-grid`, container queries, 1–6 columns), which already stretches every card in a row to the row's height;
- the adaptive navigation.

`line-clamp` only hides overflow visually. The full title stays in the DOM, so the link's accessible name is the complete title, and `WelcomeKitchenSectionTest` reads every label from the HTML. No query, script or polling was added. The card's markup gained one class, `gfs-module-title`, used as the test hook.

**Verification.** Headless Edge on the simulation server (synthetic data only), reduced motion, after `npm run build`. 18 screenshots and `report.json` are in `storage/app/kitchen-acceptance/phase6c1a/screenshots/` (git-ignored). Accounts:

- the scratch administrator `sim_admin_6c1`, with every permission, so all 58 module cards show; created in the simulation database for the run and removed afterwards;
- `sim_supervisor` (13 Kitchen Operations cards).

The script measured every card title on every page: its line count from the rendered height, whether it is clipped (`scrollHeight > clientHeight`), its computed font size, and the height of every card in each grid row.

| Screenshot | Width / scaling | Theme, navigation | Two-line titles | Max lines | Clipped | Font | Uneven rows |
|---|---|---|---|---|---|---|---|
| admin 320 | 320 | dark, drawer | 0 (one column) | 1 | 0 | 14 px | 0 |
| admin 360 | 360 | light, bottom bar | 0 | 1 | 0 | 14 px | 0 |
| admin 390 | 390 | light | 0 | 1 | 0 | 14 px | 0 |
| admin 430 | 430 | dark, pill | 0 | 1 | 0 | 14 px | 0 |
| admin 768 | 768 | light | 24 | 2 | 0 | 14 px | 0 |
| admin 1024 | 1024 | dark | 24 | 2 | 0 | 14 px | 0 |
| admin 1280 | 1280 | light | 17 | 2 | 0 | 14 px | 0 |
| admin 1280 hover | 1280 | light, hover on "Consumption by Invoice" | 17 | 2 | 0 | 14 px | 0 |
| admin 1440 | 1440 | dark | 2 | 2 | 0 | 14 px | 0 |
| admin 1920 | 1920 | light | 0 | 1 | 0 | 14 px | 0 |
| admin 2560×1440 | 2560 | dark | 0 | 1 | 0 | 14 px | 0 |
| admin 3440 | 3440 ultrawide | light | 0 | 1 | 0 | 14 px | 0 |
| Windows 125 % | 1536 CSS px at 1.25 | light | 0 | 1 | 0 | 14 px | 0 |
| Windows 150 % | 1280 CSS px at 1.5 | dark | 17 | 2 | 0 | 14 px | 0 |
| rail 1280 | 1280 | light, rail | 2 | 2 | 0 | 14 px | 0 |
| floating 1440 | 1440 | dark, floating | 2 | 2 | 0 | 14 px | 0 |
| supervisor 1024 | 1024 | light | 8 of 13 | 2 | 0 | 14 px | 0 |
| supervisor 390 | 390 | dark | 0 | 1 | 0 | 14 px | 0 |

The names to check:

| Name | Result |
|---|---|
| Operations Overview | 2 lines at 768–1280 and at 150 %; 1 line elsewhere; never cut |
| Exception Centre | same |
| Order Investigation | same |
| Production Summary | same |
| Production Detail | same |
| Consumption by Invoice | 2 lines at 768–1440, rail, floating and 150 %; before, cut with an ellipsis |
| Consumption by WH | 2 lines at 768–1280 and at 150 % |
| Settings cards (Security Settings, Change Password, Cost Alert Settings, Scheduled Report Emails) | 2 lines at the narrower multi-column widths, never cut. "Scheduled Report Emails" keeps 2 lines up to 1440 |

At every width: no horizontal scroll, no script error, 13 Kitchen Operations cards, and the description separate below the title.

**Observation, not changed:** at 768 px with the sidebar open, the Welcome banner's "Logged in as" panel is cut at the banner's right edge. The scratch account's name is unusually long ("Sim Administrator (6C.1 screenshots)"). The banner is not part of this change and has `overflow: hidden`, so the page does not scroll (section 13).

## 3. Quinos business date

### 3.1 The authoritative field

No Quinos query was run. The evidence is the portal's existing code and documentation:

| Evidence | What it shows |
|---|---|
| `app/Services/DashboardReport.php:157` | Dashboard daily trend: `DATE(date) AS day` on `tbl_sales` |
| `app/Services/SummarySalesReport.php:654-655` | Summary Sales by day: `DATE(s.date)`, grouped by it |
| `app/Services/DailyHourReport.php:30,37` | Daily Hour report: `DATE(date) AS salesDate` |
| `app/Http/Controllers/SalesForecastController.php:120` | Forecast: `COUNT(DISTINCT DATE(date))` trading days |
| `docs/report-performance.md:818-819` | "the daily trend uses the business date. A bill closed after midnight counts in hour 00–03 of its business day" |
| [database-design.md](database-design.md), 1.3 | `tbl_sales` columns: `created` (opening), `date`, `dateIndex` (yyyymm of `date`) |

So the business date is **`DATE(tbl_sales.date)`**. It is not the opening time (`created`), the kitchen send time (`tbl_kitchen_orders.created`), the portal's observation time, or the closing time. `tbl_daily_procedures.date` is the opening day of the end-of-day procedure and is not used. On production (MySQL 5.0.21) the column's type, time part, NULLs on open bills and behaviour at end-of-day are **unverified**. Check P11 was added to G1 ([production-verification.md](production-verification.md)).

### 3.2 Collection (local development collector)

| Piece | Change |
|---|---|
| `QuinosKitchenSource::BILL_COLUMNS` | Adds `date` (read with the bill, as before; no new query) |
| Migration `2026_12_31_000001` | `kitchen_bill_snapshots.source_business_date` (date, nullable), `business_date_seen_at` (datetime, nullable), index `kitchen_bill_snapshots_business_date_index` (42 characters). Guarded by `KitchenMigrationGuard`. `down()` refuses while any date is recorded. **No backfill** |
| `SourceValue::date()` | Keeps the date part of a valid value. `NULL`, `0000-00-00` and anything that is not a real date become `NULL` |
| `SalesSnapshotRepository::upsertBill()` | Stores the date. The **first evidence** (none recorded before) sets `business_date_seen_at` and is not a change. Every later change, including clearing and setting again, goes to `kitchen_bill_history` (field `source_business_date`, old, new, `observed_at`) and is counted as a bill change (lines re-read) |
| `KitchenSchema::hasBusinessDate()` | Until the migration is applied, the collector does not record the date and behaves exactly as before |
| Synthetic Quinos (`SyntheticQuinosSchema`, simulator, `KitchenQuinosFixture`) | `tbl_sales.date` and `dateIndex`. The simulator adds them to an existing synthetic database without a reset |

Times kept separately, each in its own field:

- business date: `source_business_date`;
- original creation (bill opening): `source_opened_at`;
- kitchen send: `kitchen_source_orders.source_created_at`;
- portal observation: `first_seen_at`;
- preparation: `prep_started_at`, `first_ready_at`, `ready_at`;
- collection and service: `kitchen_service_events.created_at`.

None is derived from another.

**Bill movements.**

- A send keeps the bill it was sent on (`quinos_sales_id_at_send`), so transfers, splits and merges move sales lines and never change a send's business date.
- A bill whose own date changes is replayed as of each moment (section 4).
- An order sent before midnight and completed after it stays on its send's business date, because completion is not a basis for it.

Tests: `BusinessDateCollectorTest` (6), using the real collector against synthetic Quinos:

- the date is stored apart from the bill times;
- a bill created at 00:20 keeps the date Quinos gives it;
- a missing or invalid date stays `NULL`; filled in later, it is first evidence;
- changed, cleared and set again: three history rows;
- an unchanged date is no change;
- rollback refusal, the collector without the column, migrate again.

## 4. Date bases

Definitions: [analytics-metric-dictionary.md](analytics-metric-dictionary.md), section 1.1. All Asia/Jakarta.

| Basis | Implementation | Label (`window.day_definition`) |
|---|---|---|
| Quinos business date | `AnalyticsWindow::BUSINESS`, `cohort()` | `Quinos business date (tbl_sales.date of the bill at send, as recorded)` |
| Calendar date | Day start 00:00 (default) | `calendar day (00:00-24:00 WIB)` |
| Kitchen send date | `AnalyticsWindow::COHORT` | as calendar day |
| Activity date | `AnalyticsWindow::ACTIVITY`, `activity()` | as calendar day |
| Portal operational day | `dayStartsAt` parameter, e.g. `04:00`; `AnalyticsWindow::operationalDays()` reads `kitchen.analytics.operational_day_starts_at`, which stays `00:00` | `portal operational day (04:00-04:00 WIB; portal-defined, not the Quinos business date)` |
| Operational completion date | Defined, not built (its own population; never mixed with a send cohort) | n/a |

**Business cohort as of `asOf`.** A send belongs to the business date of its bill at send:

- if the date was first recorded after `asOf`, it was not known then: the send is unplaced;
- if a change was recorded after `asOf`, the value before the earliest such change applies.

**Disclosure.** `V2c_sends_without_business_date` counts the sends in the window's calendar days that have no business date as of `asOf`. It is `null` under a station scope or before the migration.

**Cohort and activity stay separate.** The business basis is a cohort basis only. Activity remains "by each event's own timestamp".

Tests: `BusinessDateAnalyticsTest` (7):

- an overnight send goes to its bill's business date, while the calendar cohort counts it on the next day;
- disclosure of sends without a date, and `null` under a scope;
- a date learnt after `asOf`;
- a changed date replayed before and after the change, counted once in a two-day window;
- a transferred item;
- labels, and the refusal of a day start on a business window;
- a 04:00 operational-day cohort equal to the reference.

## 5. Performance root cause

**Baseline preserved.** The 6C.1 benchmark outputs and script are copied unchanged to `storage/app/kitchen-acceptance/phase6c1a/baseline/`. The seven experimental `bench_*` indexes of 6C.1 were dropped from `phase6c1/bench/bench-400d.sqlite`, so the file is back in its original 6C.1 state, and it was only read afterwards. Index and summary experiments ran on a **copy** (`phase6c1a/bench/bench-400d-copy.sqlite`). The frozen 6C.1 classes (`tests/Support/AnalyticsReference`) are the "before" in every comparison.

**Profile of the 6C.1 calculation, 30 days** (9,000 sends, 22,525 items, 201 queries, 185,599 rows; instrumented copy, so 9.1 s instead of 8.7 s; `profile-30d-reference.json`):

| Stage | ms | Share |
|---|---|---|
| SQL execution + row fetch (PDO) | 148 + 365 | 6 % |
| Eloquent query stages including model hydration (lines, links, sales, bills, orders, work, events, service) | about 2,800, of which about 2,100 is hydration | 31 % |
| `SourceEvidence::one()` per item (22,525 calls: void state, movement notes, models) | 1,457 | 16 % |
| `LogicalItems::partition()` per send (9,000 calls: model attribute access, Collection lookups) | 1,184 | 13 % |
| Other fact assembly (Collection `get`, `groupBy`, `firstWhere`, `pluck`, `flatten`) | about 1,900 | 21 % |
| Metrics: requirement times 199, item times 263, service aggregation 132, reconciliation 97, statistics 86, T1 29, recovery 21, clocks 19 | 846 | 9 % |
| Peak memory | 46.6 MB | |

**What dominated.** The cost was linear in sends, about 0.95 ms each, so 8.7 s for 30 days and 118 s for 400 days. **94 % of it was PHP object work:**

- turning rows into Eloquent models;
- building a full evidence array, with void-state text, per item;
- Collection lookups inside loops;
- adding quantities through float↔milli conversions.

There was no per-order query (about 10 queries per 500 sends) and no repeated event reconstruction. Indexes help only the activity scans, not the cohort.

## 6. Indexes

The seven candidates proposed in 6C.1 ([analytics-architecture.md](analytics-architecture.md), 6C.1 section 12) were measured **one at a time** on the vacuumed benchmark copy. Each was created, its plan and timings taken, and then dropped. Driver: SQLite (file), 120,000 sends. **MariaDB not measured** (it needs a database this phase may not create or reset); production MySQL 8 unverified. Timings are medians of 7. Write cost is the median of 5 runs of 20,000 inserts and updates, rolled back.

| Candidate | Query served | Existing overlapping indexes | Plan before | Plan after | 30 d before → after | 400 d before → after | Storage | Build | Decision |
|---|---|---|---|---|---|---|---|---|---|
| `kitchen_work_items (acknowledged_at)` | A1 acknowledgements by station | `(station_key, ready_at)` can only be scanned | SCAN (via `station_ready`) | SEARCH range | 334 → 17 ms | 366 → 263 ms | 9.1 MB | 0.5–0.7 s | **Propose** |
| `kitchen_work_items (prep_started_at)` | A2 preparation starts | same | SCAN | SEARCH range | 353 → 17 ms | 377 → 256 ms | 9.1 MB | 0.8 s | **Propose** |
| `kitchen_work_items (first_ready_at)` | A3 first readiness | same | SCAN | SEARCH range | 341 → 17 ms | 376 → 247 ms | 9.1 MB | 0.6–0.7 s | **Propose** |
| `kitchen_work_items (ready_at)` | A4 full readiness | `(station_key, ready_at)` covers it, but only as a full index scan | SCAN covering | SEARCH range | 60 → 17 ms | 356 → 266 ms | 9.1 MB | 0.7–0.9 s | **Propose** |
| `kitchen_exceptions (first_observed_at)` | Q9 recurrence | `(code, first_observed_at)` needs `code` | SCAN | SEARCH range | 0.53 → 0.10 ms | 0.65 → 0.64 ms | 64 KB | 0.1 s | Reject (2,134 rows; no measurable benefit) |
| `kitchen_exceptions (origin, reported_at)` | Q6b incidents | `(origin, status)` | SEARCH `origin=` | SEARCH `origin=` + range | 0.14 → 0.08 ms | 0.16 → 0.14 ms | 56 KB | 0.1 s | Reject |
| `kitchen_recovery_attempts (requested_at)` | A7 | `(status, requested_at)` scanned as covering | SCAN covering | SEARCH covering | 0.09 → 0.07 ms | 0.12 → 0.08 ms | 20 KB | 0.1 s | Reject (467 rows) |

**Write cost of the four proposed indexes** (`writecost.json`): an insert into `kitchen_work_items` goes from 27.0 to 41.5 µs per row, about +15 µs. Updates of the four timestamps show no measurable change (32.0 → 32.5 µs). At about 800 work items a day, that is roughly 12 ms a day. Storage: 4 × 9.1 MB for 325,871 work items, about 28 bytes per row per index.

**Effect on `activity()`** with the four indexes (benchmark copy, median of 5; the figures are unchanged):

| Window | Without (6C.1A code) | With the four indexes |
|---|---|---|
| 1 day | 1,250 ms | 7 ms |
| 7 days | 1,287 ms | 51 ms |
| 30 days | 1,390 ms | 251 ms |
| 90 days | 1,779 ms | 699 ms |
| 400 days | 3,674 ms | 2,980 ms |

**Migration** `2026_12_31_000002_add_kitchen_analytics_activity_indexes`:

- the four indexes only, with explicit names of at most 40 characters (`kitchen_work_items_acknowledged_at_index` and so on; MariaDB's limit is 64);
- guarded by `KitchenMigrationGuard`;
- `down()` drops the indexes (no data);
- applied by the tests and the simulator to their own databases only. **Not applied to the local application database.** Quinos is never indexed.

The cohort needs no new index. Its queries already use `source_created_at`, `source_order_id`, `source_line_id` and `service_line_id` indexes (`explain-before.txt`).

## 7. Optimisation

What changed, and why the figures stay identical:

| Change | Where | Why identical |
|---|---|---|
| Plain rows (query builder, selected columns) instead of Eloquent models; no relationship loaded | `AnalyticsDataset::build()` | Same columns, same rows; dates read as stored strings, as 6C.1 already did |
| Links indexed once per chunk: the first item and remark link of each line, by link id | `build()`, `LogicalItems::partitionIndexed()` (the Expo's `partition()` now calls it) | The same partition rule, one implementation; links ordered by id (intentional difference 4) |
| Scalar `SourceEvidence::activeQuantity()` and `movedState()` | `SourceEvidence`; `one()` uses them too | One implementation of each rule for the screens and analytics |
| Quantities as integer thousandths in facts and state | `AnalyticsDataset`, `CohortState` | `Quantity` already computes in thousandths; outputs are converted back as `Quantity` returns them (floats) |
| Durations as frequency maps (seconds → count); `DurationStats::ofCounts()` | `CohortState`, `DurationStats` | Same nearest-rank rule on cumulative counts; tested against `of()` |
| One additive, mergeable state (`CohortState`): counts, sums, bill set, maps; `merge()` and `figures()` | new | Per-day states merged = the window computed directly (tested everywhere) |
| Recovery attempts per send, one grouped query per chunk | `KitchenMetrics::recovery()` | Same totals |
| Timestamps parsed once per date plus the time of day, only on days of exactly 86,400 s; otherwise `strtotime()` | `CohortState::time()` | Equal to `strtotime()` by construction (tested on 200,000 timestamps) |
| Activity service quantities aggregated in SQL by event and item, as integer thousandths | `KitchenMetrics::activity()` | Intentional difference 5 (identical for stored thousandths); peak memory 313 MB → 0.5 MB at 400 days |

Avoided as the request asks: no per-order query, no relationship loaded, no repeated event reconstruction (events are replayed once per service line), no unbounded memory (chunks of 500 sends; activity aggregated in SQL), no per-card recalculation. **The metric dictionary is unchanged:** no definition was changed for speed.

**Benchmark after each major optimisation** (SQLite, uncached, median; "after" columns are the 6C.1A code):

| Window | 6C.1 reference | Rows + state (first measurement) | + timestamp parse | + four indexes (copy) | P95 (final) | Target | Met |
|---|---|---|---|---|---|---|---|
| 1 day (300 sends) | 310 ms | 50 ms | n/m | 48 ms | 67 ms | < 1 s | yes |
| 7 days | 2,135 ms | 371 ms | n/m | 351 ms | 391 ms | < 2 s | yes |
| 30 days | 9,393 ms | 1,716 ms | 1,483 ms | 1,611 ms | 1,627 ms | < 3 s | yes |
| 90 days | 27,255 ms | 5,219 ms | 5,120 ms | 5,018 ms | 5,122 ms | < 5 s | **no (by 0.02 s)** |
| 400 days (120,000 sends) | 121,763 ms | 23,318 ms | n/m | 22,031 ms | 22,787 ms | < 10 s | **no (live)** |

**Business-date basis** (`compare-business.json`). The benchmark copy was migrated with the real migrations: `000001`, then `000002`, which built the four indexes in 2 s. Synthetic rule for the benchmark only: a bill's business date is the day it opened, or the previous day if it opened before 04:00. 1 bill in 200 has no date. Median of 3; the 90- and 400-day runs overlapped a test-suite run, so they are pessimistic.

| Window | Median / P95 | Queries | Rows | Peak | Sends placed | Disclosed without business date (V2c) | Per-day states merged = direct |
|---|---|---|---|---|---|---|---|
| 1 day | 55 / 82 ms | 24 | 7,365 | 10.6 MB | 299 | 1 | yes |
| 7 days | 376 / 382 ms | 72 | 51,999 | 23.1 MB | 2,088 | 12 | yes |
| 30 days | 1,797 / 1,865 ms | 251 | 222,630 | 24.6 MB | 8,956 | 44 | yes |
| 90 days | 6,109 / 6,301 ms (min 5,377) | 731 | 667,002 | 27.5 MB | 26,868 | 132 | yes |
| 400 days | 24,563 / 25,154 ms | 3,176 | 2.90 M | 84.8 MB | 119,415 | 585 | yes |

- Placing sends by business date costs about 10–20 % more than the send-date cohort: one extra query per chunk and the bill-history replay.
- Before the dates were filled in, the same run placed 0 sends and disclosed all of them as undated (300 for 1 day, 2,100 for 7 days). A missing date is never guessed.

n/m = not measured in that run. Queries are unchanged (14, 58, 201, 597 and 2,607), because the chunking is the same. Peak memory fell: 30 days 39.6 → 28.6 MB, 90 days 63.7 → 31.2 MB, 400 days 169.6 → 56.2 MB.

**Profile after optimisation, 30 days** (`profile-30d-after.json`): SQL 465 ms, fact PHP 479 ms, accumulation 511 ms. That is about 52 + 53 + 57 µs per send, against 950 µs in 6C.1. What remains is spread evenly: reading 185,000 rows, building one fact array per item, and adding it to the state. There is no single dominant step left to remove.

## 8. Daily summaries

### 8.1 Is a summary needed? Measured, not assumed

After the optimisation and the indexes, live cohort figures meet the targets up to 30 days. They narrowly miss at 90 days (5.0 s median) and clearly miss at 400 days (22 s). The remaining cost is linear in sends, with no dominant step left (section 7), so no further code change can bring 400 days under 10 s.

To measure what a summary would give, the benchmark wrote **one `CohortState` per send date** into a table that exists **only in the benchmark copy**. It then read periods back from it:

1. merge the stored states;
2. call `figures()`;
3. add the window-level queries, which are the same as live.

It compared every result with the direct calculation (`summaries.json`; SQLite; cohort basis, full scope; as of 2026-12-23 06:00):

| Period | From stored day states (median / P95) | Live, same run | Identical to live | Queries | Peak memory |
|---|---|---|---|---|---|
| 1 day | 4.8 / 5.4 ms | 56 ms | yes | 2 | 1.2 MB |
| 7 days | 19.7 / 20.1 ms | 388 ms | yes | 2 | 2.2 MB |
| 30 days | 72 / 79 ms | 1,669 ms | yes | 2 | 2.5 MB |
| 90 days | 222 / 239 ms | 5,527 ms | yes | 2 | 3.9 MB |
| 400 days | 1,270 / 1,609 ms | 24,570 ms | yes | 2 | 15.4 MB |

Costs:

| Item | Measured |
|---|---|
| Building 400 day states in one pass | 23.7 s, 221 MB peak (all states held; a real build would write day by day) |
| Storing them | 0.87 s |
| State size | 80 KB a day as JSON (frequency maps of 12 durations, by station); 32.2 MB for 400 days; table 32.6 MB |
| Rebuilding one day (a correction or a late event) | 61 ms, 13 queries |

**Conclusion.**

- The benefit is demonstrated: 90 days drops from 5.0 s to 0.22 s and 400 days from 22 s to 1.3 s, with figures identical to the live calculation.
- Summaries are **not needed up to 30 days**, so today and recent periods stay live.
- **No application table was added in this phase.** A table is only useful together with its build, invalidation and recovery rules (section 8.2), and those need a scheduled or on-demand job. Jobs are not allowed in this phase, and the design needs review. It is proposed for Phase 6D.

### 8.2 Design (proposed for Phase 6D; not built)

| Concern | Rule |
|---|---|
| What is stored | One row per (date basis, day, scope key, calculation version): the serialised `CohortState`, the `asOf` it was computed for, its parameters (ack threshold, clock tolerance, day start), the send count, and the coverage of that day. **Exact distributions:** the frequency maps (seconds → samples) are kept, so any percentile over any range is exact. **Daily percentiles are never stored or averaged** |
| Scope | Full scope only, at first. A station-scoped figure cannot be summed from per-station states (bills and sends shared by stations would be counted twice), so scoped ranges stay live, or get states keyed by the exact station set if needed |
| Versioning | `calc_version` is part of the key. A new version is never mixed with old rows: periods with no row at the current version are computed live, or rebuilt. Equivalence tests against the previous version guard every change |
| Idempotency | A build deletes and inserts the (basis, day, scope, version) row in one transaction. Running it twice gives the same row |
| Provisional and final days | A day is **provisional** until its settling point: the next day start + 24 h, with no open work for that day and collector coverage complete. Provisional days are always computed live and never stored. A stored day is final as of its `asOf` |
| Incremental recalculation | Only the days touched since the last build: sends, work items, service events, exceptions, recovery attempts or bill history with an id or timestamp after the build's high-water mark. The days they touch are rebuilt (61 ms each) |
| Corrections and late events | A late service event, a correction or a bill business-date change marks its cohort day stale (`stale_since`). Reads of a stale day compute it live until rebuilt. The disclosure (V2c) is part of the state, so it stays correct |
| Invalidation | Changing a parameter (ack threshold, tolerance, day start, stations' visibility rules) does not rewrite rows. Rows are keyed by parameters, and a request with other parameters is computed live |
| Coverage and partial days | The day's coverage periods (Q10) are stored beside the state. A day with a coverage gap is marked partial, and a report states it. It is never silently complete |
| Reconciliation | Every build compares its sends and items with a direct count. `merge(day states) == cohort(window)` is a test (already proven in this phase, section 9). A weekly or on-demand check recomputes a random sample of days and reports any difference |
| Recovery | The table holds no data that cannot be derived. Deleting rows only makes reads slower. A full rebuild of 400 days takes about 24 s (SQLite, one pass) |
| Schedules and caches | **No automatic schedule.** The first version is built on demand by an authorised user. A schedule is a separate decision. **No Smart Report Cache use or change** |
| Activity and oversight | Not summarised: with the four indexes, activity takes 7 ms to 3.0 s and oversight 6–58 ms live, up to 400 days |

## 9. Reconciliation

Method, scenarios and intentional differences: [analytics-reconciliation.md](analytics-reconciliation.md), section 6. In short:

- every scenario of `AnalyticsReconciliationTest` (16), the seeded mixed history (84 cohort, 12 activity and 12 oversight comparisons across windows, as-of moments, scopes, chunk sizes and parameters), and the benchmark windows 1, 7, 30, 90 and 400 days are **identical** to the frozen 6C.1 calculation, compared strictly, figure by figure;
- merged per-day states equal the direct window everywhere;
- six intentional differences are listed there. **Unexpected differences: 0.**

## 10. One calculation service

`KitchenMetrics` (with `AnalyticsDataset` and `CohortState`) is the only place a kitchen figure is computed. The dashboard, the reports, the XLSX exports and the investigation views of Phase 6C.2 and later call it, read the arrays it returns, and add no arithmetic of their own. Exports follow the Item Engineering workbook conventions (`App\Helpers\ExcelExport`: title and period rows, real cell types, frozen header, filters, landscape A4, an empty cell, never 0, for a missing value, a Definitions sheet with `day_definition`). There are no CSV exports. **No page or export was built in this phase.**

## 11. Verification

| Check | Result |
|---|---|
| Full test suite (`php artisan test`, SQLite in memory) | **886 tests: 885 passed, 1 optional skip (local Quinos), 10,704 assertions**, 302 s. Baseline 872 (+14: 6 collector, 7 business-date analytics, 1 equivalence; reconciliation tests now compare with the reference) |
| Kitchen simulator (`kitchen:simulate verify`, its own SQLite files; migrations `000001` and `000002` applied there) | **159 checks, 0 failed**, 58.9 s |
| Production build (`npm run build`) | OK; `public/hot` unchanged; the new utilities (`line-clamp-2`, `wrap-break-word`, `leading-snug`) compiled |
| Welcome browser regression | 18 screenshots, section 2: titles at most 2 lines, 0 clipped, font unchanged (14 px), 0 uneven rows, no horizontal scroll, no script error |
| Reconciliation | Every scenario, the seeded mixed history and the benchmark windows are identical to the 6C.1 reference; per-day merge equal everywhere; **unexpected differences 0** (section 9) |
| Mutation check | Changing one comparison in the optimised calculation (Q3 `>=` to `>`) is caught by the equivalence test (then restored) |
| Migrations | Both guarded. Identifier lengths ≤ 42 characters (limit 64), checked by a test. Rollback refusal, rollback and re-apply tested. **Not applied to the local application database** (verified: no `2026_12_31_*` row, no business-date column) |
| Benchmarks | Before (frozen 6C.1) and after, at 1/7/30/90/400 days: median, P95, queries, rows, SQL time, peak memory (sections 5–8). Index storage, build time, plans and write cost (section 6) |

**Drivers, stated plainly:**

| Driver | What was run |
|---|---|
| SQLite | Tests, simulator, and every benchmark and index measurement in this document |
| Local MariaDB 10.5 | Not used for measurement. The application database was only read, to confirm the migrations are not applied. No reset; the disposable concurrency database was not touched |
| Production MySQL (5.0.21 Quinos; the portal's production MySQL 8) | **Unverified.** Nothing was run there. Check P11 covers the Quinos field, and index plans must be re-measured before approval |

The benchmark baseline is preserved: `phase6c1/bench/bench-400d.sqlite` hashes to the same value as at the start of the phase (`d6254259a082…`).

## 12. Files changed

**Already committed in `d791359` (by the user, 2026-12-23 16:26, together with Phase 6C.1).** This 6C.1A work was in the working tree when that commit was made:

| File | 6C.1A change |
|---|---|
| `database/migrations/kitchen/2026_12_31_000001_add_kitchen_bill_business_date.php` | New: business-date columns and index (guarded; rollback refused while dates exist) |
| `app/Services/Kitchen/Support/KitchenSchema.php` | New: `hasBusinessDate()`, cached |
| `app/Services/Kitchen/Support/SourceValue.php` | `date()` |
| `app/Services/Kitchen/Source/QuinosKitchenSource.php` | Bill columns include `date` |
| `app/Services/Kitchen/Simulation/SyntheticQuinosSchema.php`, `KitchenSimulator.php` | Synthetic `tbl_sales.date` and `dateIndex` |
| `app/Services/Kitchen/Monitor/SourceEvidence.php`, `Expo/LogicalItems.php` | Scalar `activeQuantity()` and `movedState()`; `partitionIndexed()` |
| `app/Services/Kitchen/Analytics/DurationStats.php`, `AnalyticsWindow.php`, `config/kitchen.php` | `ofCounts()`; business basis and operational-day labels |
| `tests/Support/AnalyticsReference/*` | The frozen 6C.1 calculation |
| `tests/Support/KitchenAnalyticsFixture.php` | Business-date options |

**Uncommitted (this review):**

| File | Change |
|---|---|
| `app/Services/Kitchen/Analytics/CohortState.php` | New: the additive, mergeable state |
| `app/Services/Kitchen/Analytics/AnalyticsDataset.php`, `KitchenMetrics.php` | Rewritten on rows and `CohortState`; business cohort and V2c; activity aggregated in SQL |
| `app/Repositories/Kitchen/SalesSnapshotRepository.php` | Business date: first evidence vs change, history |
| `database/migrations/kitchen/2026_12_31_000002_add_kitchen_analytics_activity_indexes.php` | New: four guarded indexes |
| `resources/views/welcome/_module-card.blade.php` | Two-line titles |
| `tests/Feature/Kitchen/AnalyticsEquivalenceTest.php`, `BusinessDateAnalyticsTest.php`, `BusinessDateCollectorTest.php`, `tests/Support/AnalyticsEquivalence.php` | New tests |
| `tests/Feature/Kitchen/AnalyticsReconciliationTest.php`, `WelcomeKitchenSectionTest.php`, `KitchenSafetyTest.php`, `tests/Support/KitchenQuinosFixture.php` | Equivalence against the reference; title hook; table count; `clearBusinessDates()` |
| `tests/TestCase.php` | Resets PHP's time limit after each test (open point 7) |
| Rollback tests (Expo, KitchenMonitor, NoPreparationCategory, PreparationWorkflow, RecoveryCentre, ServiceWorkflow, StationManagement) | Clear recorded business dates first; rollback steps +2 for the two new migrations |
| Docs | This file; analytics architecture, metric dictionary, reconciliation; database design; exception management; Phase 5A permission matrix; performance and safety; production verification (P11); roadmap; testing |
| `docs/kitchen-operations/evidence/phase6c1a-analytics-benchmark/` | Benchmark, profile and write-cost scripts; result JSON; plans; Welcome title report |

## 13. Open points for review

1. **Commit split.** `d791359` contains the business-date migration (`000001`) but not the test changes that go with it: rollback tests clearing dates, step counts, the safety-test table count. Checked out alone, that commit is **expected** to fail the rollback tests that ran into the refusal (three did in this session before the fix). This was not verified, since checking out an older commit was not part of this phase. Committing the uncommitted files restores a consistent state.
2. **Production field check P11** ([production-verification.md](production-verification.md)) before the business date is trusted: type of `tbl_sales.date` on MySQL 5.0.21, time part, value on open bills, behaviour at end-of-day.
3. **Approvals needed:**
   - apply migrations `000001` and `000002` to the local application database;
   - backfill business dates for existing bills, or not (the recommendation is not to: dates come from collection only);
   - a daily-summary table (Phase 6D design, section 8.2);
   - the five analytics permissions when their pages exist (6C.2).
4. **Targets.** Live, 90 days misses by 0.02 s and 400 days misses (22 s). Both would be met from daily summaries (0.22 s and 1.3 s). The alternative is to limit live ranges to 31 days and run longer ones as an export.
5. **MariaDB.** All timings are SQLite. Index plans and timings must be re-measured on MariaDB (and on production MySQL 8 if it differs) before the index migration is approved. The local MariaDB application database was not used for benchmarks, and the disposable concurrency database was not touched.
6. **Welcome banner** (not changed): at 768 px with the sidebar open, a very long user name is cut in the banner's "Logged in as" panel. A one-line `truncate` or `min-w-0` fix would be a separate, small change if wanted.
7. **Test-suite time limit, fixed in tests only.** `ReportMailer` calls `set_time_limit(300)` for one long report run, and on Windows that limit is wall-clock time. In the single test process it kept counting through every later test. The first mail test runs about 5 s into a 301 s suite, so the budget was nearly used up, and one run in this session, slowed by the benchmarks running alongside, was stopped in an unrelated export test. `tests/TestCase.php` now resets the limit to the CLI default (none) after each test. Application behaviour is unchanged.
8. **Benchmark files kept until review:** `storage/app/kitchen-acceptance/phase6c1/bench/bench-400d.sqlite` (original, 6C.1 state) and `phase6c1a/bench/bench-400d-copy.sqlite` (has both migrations, synthetic business dates and the four indexes; about 700 MB). Delete both after review.
