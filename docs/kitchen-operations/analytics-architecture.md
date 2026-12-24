# Kitchen analytics: architecture (Phase 6C.1, revised in Phases 6C.1A and 6C.2)

Status: **foundation implemented locally (2026-12-23), uncommitted, awaiting review.** Phase 6C.1 builds the calculation layer, the metric definitions, the reconciliation tests and the benchmark. **No page, export, migration, table, cache or scheduled job was added.** Reports are specified (section 10) and built in Phase 6C.2 or later, after review.

**Phase 6C.1A (2026-12-23, local, uncommitted):**

- the calculation was rewritten for speed with identical figures (section 13);
- the Quinos business date was added as a collected field and a cohort basis (section 4);
- analytics permissions were designed but not implemented (section 8.1);
- indexes and daily summaries were evaluated (sections 11 and 14).

Still no page, export, schedule, cache or summary table: [phase6c1a-implementation.md](phase6c1a-implementation.md).

**Phase 6C.2 (2026-12-23, local, uncommitted):** the Kitchen Analytics Dashboard (`/kitchen/analytics`, section 15). It adds three permissions, `kitchen.analytics.view`, `.performance` and `.diagnostics` (section 8.1), filters, and new figures in `KitchenMetrics`: V10, Q10b, Q14, A8 and the live L1–L7. Still no export, schedule, cache or summary table: [phase6c2-implementation.md](phase6c2-implementation.md).

Related: [analytics-metric-dictionary.md](analytics-metric-dictionary.md) (every metric, formula and worked example), [analytics-reconciliation.md](analytics-reconciliation.md) (identities, fixtures, what cannot be calculated), [phase6c1-implementation.md](phase6c1-implementation.md) (what was built and measured).

---

## 1. Principles

1. **Local data only.** Every figure comes from the application database (`kitchen_*` tables on the `mysql` connection). Analytics never queries Quinos, not even a bounded lookup. A test asserts that every query of a full calculation is a `SELECT` on `mysql` (`test_calculations_read_the_application_database_only_and_never_write`).
2. **Read-only.** No write, no lock, no cache, no temporary table. A calculation can run while staff are working without touching their transactions.
3. **Evidence, not inference.** A figure says only what the records show. A paper ticket being printed is never claimed (the portal cannot see a printer). A staff statement is never presented as system detection. A handler selected on a shared screen is never presented as verified performance.
4. **No figure is invented.** A missing or untrustworthy time is excluded and counted under its reason. It is never replaced with zero, a default or an estimate. A rate with a zero denominator is `null`, not 0.
5. **Recorded policy, not current policy.** Workflow mode, coordination role and service mode are read from what each record stored when it was created. If a record stored nothing (work created before Phase 6A), the figure says "not recorded". The current station configuration is never applied to old records.
6. **One definition per figure.** Every output key carries its dictionary id (`V5_customer_quantity`, `T12`, `Q6_missing_kitchen_records`), so a report cell can always be traced to its definition.
7. **Transactions and quantities are separate.** Bills, sends, lines and work items are counts. Quantities are portions (or kilograms, or litres) and are added up **per item only** (section 6).

## 2. Components

```mermaid
flowchart LR
    subgraph Local["Application database (mysql), read only"]
        SO[(kitchen_source_orders<br/>sends)]
        SL[(kitchen_source_lines)]
        LL[(kitchen_line_links)]
        SS[(kitchen_sales_line_snapshots<br/>kitchen_bill_snapshots)]
        WI[(kitchen_work_items<br/>+ events)]
        SV[(kitchen_service_lines<br/>+ events)]
        EX[(kitchen_exceptions<br/>coverage, clocks, recovery)]
    end
    W[AnalyticsWindow<br/>dates, basis, asOf]
    D[AnalyticsDataset<br/>one fact per logical item]
    LI[LogicalItems<br/>shared with Expo]
    M[KitchenMetrics<br/>cohort / oversight / activity]
    C[CohortState<br/>additive, mergeable]
    S[DurationStats<br/>nearest rank, frequency maps]
    SO & SL & LL & SS & WI & SV --> D
    LI --> D
    W --> D --> M
    EX --> M
    M --> C --> S
    M --> OUT[(arrays keyed by metric id)]
```

| Class | Responsibility |
|---|---|
| `App\Services\Kitchen\Analytics\AnalyticsWindow` | A reporting period of whole Asia/Jakarta days, its basis (cohort, business or activity), its `asOf` moment and its day start. Converts to stored (application timezone) bounds; validates input; labels the day (`dayDefinition()`). |
| `App\Services\Kitchen\Analytics\AnalyticsDataset` | Builds read-only facts in chunks of sends (500 by default): one fact per logical item with its send, quantities (integer thousandths), station requirements as of `asOf`, and its service position replayed from events. About 10 queries per chunk, independent of the number of lines. From 6C.1A it reads plain rows (selected columns, no models) and indexes the links once per chunk. It also selects business-date cohorts and their disclosure. |
| `App\Services\Kitchen\Analytics\CohortState` | **6C.1A.** The additive state of a cohort: counts, integer quantity sums, the set of bills, and duration **frequency maps** (seconds → samples). Two states merge exactly. `figures()` gives the dictionary's figures. One state per day is what a daily summary would store (section 14). |
| `App\Services\Kitchen\Support\KitchenSchema` | **6C.1A.** Whether the business-date column exists. The collector and the business basis work either way, before and after the migration. |
| `App\Services\Kitchen\Expo\LogicalItems` | **Extracted in this phase** from `Expo\Coordination`, so analytics and the Expo apply one rule: which kitchen lines are customer-facing items and which follow an item (modifiers with their own kitchen line, preparation instructions). Behaviour unchanged; all 87 Expo, coordination and service tests passed after the extraction. |
| `App\Services\Kitchen\Analytics\KitchenMetrics` | The calculations: `cohort()` (volume, time, quality and checks for the sends of a window), `cohortByDay()` and `fromStates()` (the same figures from per-day states), `oversight()` (exceptions, incidents, coverage), `activity()` (events in the window by their own timestamp; service quantities aggregated in SQL from 6C.1A). Returns plain arrays; renders nothing. **The one calculation service** for every page, report, XLSX export and investigation view. None of them computes a figure of its own. |
| `App\Services\Kitchen\Analytics\DurationStats` | n, average, median, P90, P95, minimum, maximum, excluded (by reason) and outstanding for one duration, with one percentile method (nearest rank). `ofCounts()` (6C.1A) gives the identical summary from a frequency map. |

Phase 6C.2 adds the dashboard classes (section 15): `AnalyticsQuery` (the request), `AnalyticsFilter` (filters applied inside the dataset), `AnalyticsAccess` (permissions and scope) and `AnalyticsDashboard` (the presenter). They also add one route and one navigation entry. Nothing is registered in the scheduler or the cache.

## 3. Sources

| Table | Used for | Columns read |
|---|---|---|
| `kitchen_source_orders` | Sends (kitchen orders) | `id`, `quinos_sales_id_at_send`, `source_created_at` (Quinos send time, terminal clock), `first_seen_at` (portal), `observed_late` |
| `kitchen_source_lines` | Kitchen lines | `id`, `source_order_id`, `quinos_kitchen_order_line_id`, `quinos_parent_line_id`, `description`, `quantity_sent`, `observed_late`, `first_seen_at` |
| `kitchen_line_links` | Kitchen line ↔ bill line, remark ↔ item | `source_line_id`, `sales_line_snapshot_id`, `link_kind` (item, remark), `confidence`, `state` (rejected links ignored) |
| `kitchen_sales_line_snapshots` | Item identity, voids, moves, terminal | `quinos_sales_id`, `quinos_sales_id_first_seen`, `quinos_item_id`, `quantity`, `void_quantity`, `void_reason`, `presence`, `terminal` |
| `kitchen_bill_snapshots` | Voided bills, table, bills opened (Q6 denominator) | `quinos_sales_id`, `table_name`, `void_check`, `void_reason`, `closed`, `source_opened_at`, `first_seen_at` |
| `kitchen_work_items` | Station requirements | `station_key`, `assignment`, `status`, `workflow_mode`, `coord_role`, `service_mode`, `eligible_at`, `timing_basis`, `acknowledged_at`, `prep_started_at`, `first_ready_at`, `ready_at`, `qty_started`, `qty_ready`, `cancel_notice`, `needs_review` |
| `kitchen_work_item_events` | Corrected or reopened work | `work_item_id`, `event` in (corrected, reopened), `created_at` |
| `kitchen_service_lines` | Service mode and stored counters | `service_mode`, `qty_collected`, `qty_served`, `qty_direct`, `qty_returned`, `qty_released`, `qty_withdrawn`, `qty_settled_excess` |
| `kitchen_service_events` | Service history (append only) | `event`, `quantity`, `handler_basis`, `details` (corrections, review settlements), `created_at` |
| `kitchen_exceptions` | Missing records, incidents, recurrence, open investigations | `code`, `status`, `origin`, `incident_category`, `quinos_sales_id`, `subject_at`, `reported_at`, `first_observed_at`, `recurrence_count`, `merged_into_id`, `created_at` |
| `kitchen_coverage_periods`, `kitchen_collector_state` | Monitoring coverage | `stream`, `covered_from`, `covered_to`; `last_success_at` |
| `kitchen_terminal_clocks` | Terminal clock offset (T1) | `terminal`, `sample_date`, `method` (collector_bound only), `offset_min_seconds`, `offset_max_seconds` |
| `kitchen_recovery_cases`, `kitchen_recovery_attempts` | Recovery requests and reported outcomes | `source_order_id`; `requested_at`, `handed_off_at`, `receipt_reported_at`, `outcome_unknown_at` |

Not read: Quinos (any table), `kitchen_*_history` tables, staff identities (a handler is counted by basis only, section 8), and the station configuration tables (section 5.4).

## 4. Dates and windows

### 4.1 Timezone and day

All dates are **Asia/Jakarta** calendar dates. A window covers whole days, from the first date at the day start up to, but not including, the day after the last date at the day start. The day start is **00:00**. A calculation may be given another day start explicitly (`dayStartsAt`, for example `04:00`). That is a **portal operational day**, labelled as such. It is never the default (`kitchen.analytics.operational_day_starts_at` = `00:00`) and never presented as the Quinos business date (section 4.3; dictionary section 1.1). Bounds are converted to the application timezone before they are compared with stored timestamps.

### 4.2 The dates of an order

| Date | Definition | Source | Clock |
|---|---|---|---|
| **Quinos business date** | The trading date Quinos assigns to a bill: `DATE(tbl_sales.date)`, the field the portal's sales reports group by | **Phase 6C.1A:** `kitchen_bill_snapshots.source_business_date`, with `business_date_seen_at` and changes in `kitchen_bill_history`. Collected once migration `2026_12_31_000001` is applied (not yet on the local application database). `NULL` = not recorded, never inferred. | Quinos |
| **Send date** | The operational date of the kitchen send | `kitchen_source_orders.source_created_at` | Terminal (Quinos) |
| **Observation date** | When the portal first saw the send | `kitchen_source_orders.first_seen_at` | Portal |
| **Preparation date** | When preparation started at a station | `kitchen_work_items.prep_started_at` | Portal |
| **Readiness date** | First or full readiness at a station | `first_ready_at`, `ready_at` | Portal |
| **Collection date** | A collection event | `kitchen_service_events.created_at` (event `collected`) | Portal |
| **Serving date** | A served, handed over or direct service event | `kitchen_service_events.created_at` | Portal |
| **Operational completion date** | When the item became fully served or handed over: the first moment the cumulative served quantity reached the active quantity | Replayed service events (section 5.2) | Portal |

`AnalyticsWindow::operationalDate()` gives the operational date of any stored timestamp, using the window's day start.

### 4.3 Overnight orders

An order sent at 23:50 and served at 00:20 the next day:

- **cohort:** it is a send-date-D order. Its whole journey, including the service after midnight, belongs to day D (`T12` = 23:50 → 00:20).
- **activity:** its acknowledgement and readiness count on day D, and its collection and service count on day D+1.

Tested in `test_an_overnight_order_belongs_to_its_send_date_and_activity_to_each_event_date`.

- **Business basis (6C.1A):** the send goes to the business date of its bill at send, so a 00:30 send on a bill dated the 20th is a 20th send. This is the answer for "orders of the business day". Tested in `BusinessDateAnalyticsTest`.
- **Portal operational day:** a business that wants sends on the previous day without relying on the Quinos date can set a day start (for example 04:00) **as a report parameter**. It is labelled as portal-defined, is a business decision, and is recorded with the report, not assumed.

### 4.4 Cohort and activity: never mixed

| Basis | Population | Question it answers | Methods |
|---|---|---|---|
| **Cohort** (`AnalyticsWindow::COHORT`) | Sends whose Quinos send time is in the window, and observed by `asOf`. Everything that happened to them afterwards, even on a later day, up to `asOf`. | "How were the orders of these days handled?" | `cohort()` |
| **Business cohort** (`AnalyticsWindow::BUSINESS`, 6C.1A) | Sends whose bill at send had, as recorded at `asOf`, a Quinos business date in the window, and observed by `asOf`. The same figures as the cohort. Sends without a business date are disclosed (`V2c`), never placed. | "How were the orders of these business days handled?" | `cohort()` |
| **Activity** (`AnalyticsWindow::ACTIVITY`) | Each event in the window by its own timestamp, whichever day the order was sent. | "How much work did the kitchen do on these days?" | `activity()` |
| **Window** (oversight) | Exceptions, incidents and coverage by their own dates (each figure states which). | "What went wrong, and were we watching?" | `oversight()` |

A figure is never computed from a mixture: no durations from activity, no activity counts inside a cohort.

Sends with no Quinos send time cannot be placed in a cohort. They are counted separately (`V2b_sends_without_send_time`, by first observation) and never placed on a date.

### 4.5 As-of replay

`asOf` freezes "now":

- a timestamp after `asOf` is treated as **not yet happened** (a work item ready at 12:10 is "preparing" as of 12:05);
- service counters are **replayed** from the append-only service events up to `asOf`, never read from the current counters. A supervisor `corrected` event sets the counters to the values it recorded (`details.after`); a `review_resolved` event records the settled excess;
- the replay is compared with the stored counters only when no event exists after `asOf`; a difference is reported as `R3_service_counter_replay_mismatches` and never hidden.

So a report for a past moment can be reproduced exactly later. Two known limits are listed in section 9 (exception status and `qty_ready` are current values).

## 5. The fact model

### 5.1 One fact per logical item

A **logical item** is a customer-facing kitchen line (`LogicalItems::partition`, the same rule as the Expo):

- a modifier with its own kitchen line (`quinos_parent_line_id` or a linked child sales line) **follows** its item;
- a preparation instruction (a remark line linked to an item) **follows** its item;
- a negative kitchen line (the void send Quinos adds when an item is cancelled) is evidence, counted as `V3c_void_send_lines` and **never subtracted again**. The cancellation is already in the bill line's void quantity.

Followers are counted (`V3b_follower_lines`) but never become items, quantities or requirements.

Each fact holds:

| Field | Meaning |
|---|---|
| `bill` | The bill at send (`quinos_sales_id_at_send`). A later transfer does not move the order to another bill in analytics. |
| `send_at`, `first_seen_at`, `observed_late` | Quinos send time, first observation, late observation (the send or the line) |
| `item_key` | `item:{quinos_item_id}` when linked, otherwise `text:{description}` |
| `sent`, `active`, `cancelled` | Quantity sent; active = sent less confirmed voids (`SourceEvidence::one`, the rule the station screens use; 0 for a voided bill); cancelled = sent − active |
| `confidence`, `linked`, `moved` | Matching confidence and movement state of the link |
| `requirements` | One per work item (section 5.3) |
| `service_mode` | Recorded mode: the service line's, otherwise the first counted work item's; `null` = not recorded |
| `service` | Replayed counters, handed-over quantity, timeline, handler bases, corrected flag |

### 5.2 Service position

The six counters (`collected`, `served`, `direct`, `returned`, `released`, `withdrawn`) are replayed per item. `handed_over` events add to `served` and are also tracked separately, so takeaway handovers are reported on their own. From the counters:

- **left the pass** = collected − released + direct
- **served total** = served + direct (served already includes handed over)
- **in hand** = collected − served − returned
- **return pending** = returned − released − withdrawn
- **not left** = max(0, active − left); **excess left** = max(0, left − active)
- **outstanding** = max(0, active − served total − withdrawn)

Stage identity R1 (every sent portion is in exactly one place) is checked for every item: [analytics-reconciliation.md](analytics-reconciliation.md), section 2.

### 5.3 Station requirements

Every work item of a logical item is a station requirement, with its timestamps as of `asOf` and its status derived from them (ready, preparing, acknowledged, pending). A requirement is **counted** unless its assignment is `ignored` or it is a coordination **observer** at a real station (`coord_role = observer`, `station_key > 0`). Excluded requirements are counted by reason in `V4_station_work_items.excluded`.

`tracked` means preparation is recorded at that station: the recorded workflow is `preparation`, or a preparation start exists. Acknowledgement-only work has no preparation durations (T3–T5) and is never counted as food readiness.

A requirement is `corrected` if a `corrected` or `reopened` event exists for its work item up to `asOf`. Its preparation durations are excluded (`corrected`), because the recorded timestamps no longer describe one continuous piece of work.

### 5.4 What is deliberately not applied

- **The current station configuration**: printer assignments, workflow modes and service modes as configured today. Old records keep what they recorded.
- **The no-preparation rules** (`kitchen.exceptions.rules`): these are current configuration with no history. A drink that a rule marks "no preparation" today may have been tracked last month. Analytics uses the recorded workflow mode of each work item instead (section 9).

## 6. Units and quantities

Quinos records **no unit** with a kitchen line: "0.5" may be half a kilogram of beef, and "2" may be two bowls of soup. Therefore:

- quantities are added up **per item key only**;
- a total quantity across items is **never produced**, in any output, any report or any export total row;
- a multi-station item has **one** customer quantity (`V5`). Each station's share is a station figure (`V6`) and is never added to the customer quantity;
- quantities are compared in thousandths (`Quantity::milli`), so decimal arithmetic never drifts.

Counts of transactions (bills, sends, lines, work items) may be totalled, because they share a unit.

## 7. Clocks

Two clocks appear in the records:

- **terminal clock** (Quinos `source_created_at`): the POS terminal's own clock, which can be minutes off;
- **portal clock** (every `*_at` the portal writes).

Durations are taken **within one clock**. The only duration that crosses clocks is T1 (send → first observation). T1 is valid only when a `collector_bound` terminal clock record exists for that terminal on that date, with both offset bounds known and the band (max − min) **within the tolerance (60 s by default)**. The midpoint offset is subtracted from the send time. Otherwise the sample is excluded as `clock_unverified` (or `terminal_unknown` when the send's items name no single terminal). The local copy and the simulator have no clock records, so T1 is excluded there. That is the intended behaviour.

## 8. Permission scope

`cohort()` takes an optional station scope (a list of station ids the viewer may see). For each logical item:

| Visibility | Condition | What is shown |
|---|---|---|
| `none` | No counted requirement is in scope | Nothing. The item is not described at all, not even that it exists. Its send is dropped if none of its items is visible. |
| `partial` | Some, not all, counted requirements are in scope | Station figures for the visible stations only (V4, V6, V7, T2–T5). No customer quantity, no service, no item durations (T6–T12 count it as excluded `outside_scope`). |
| `full` | Every counted requirement is in scope | Everything |

Figures that describe the whole kitchen are `null` under a scope (`V2b`, `V2c`, `V3b`, `V3c`), never a partial count. `oversight()` and `activity()` take no scope. **Pages that show them are therefore limited to viewers with whole-kitchen scope.** On the 6C.2 dashboard the oversight figures need whole-kitchen scope **and** `kitchen.exceptions.view` (section 15.3).

Handlers are counted by **basis only** (`self_reported`, `selected_on_shared_screen`, `supervisor_recorded`, `not_recorded`). No metric ranks or names a staff member. A staff report needs its own review (privacy, works council) and is not specified here.

### 8.1 Analytics permissions (Phase 6C.1A design; four implemented in 6C.2)

Five permission keys are **approved for design**. **Phase 6C.2 implemented `kitchen.analytics.view`, `.performance` and `.diagnostics`** (section 15.3), and its acceptance round added a sixth key, **`kitchen.analytics.allStations`** (analytics scope, below). `.export` and `.staff` do not exist in code. Each is added only in the phase that builds the function it protects, as a route permission in `SecuritySettingController::$availableRoutes`. Each is granted manually, per staff user, never automatically, never by a migration or seeder, and never implied by another kitchen permission.

| Permission | Responsibility | Never allows | Added in |
|---|---|---|---|
| `kitchen.analytics.view` | Open the analytics dashboard and reports. Cohort and business-cohort volumes, completion rates and cancellations for the stations in the viewer's **analytics scope** (below). | Durations by station or item (`.performance`); data-quality detail (`.diagnostics`); exports (`.export`); any person's figures (`.staff`); whole-kitchen figures without all-station scope | **6C.2, implemented** |
| `kitchen.analytics.performance` | Duration distributions T2–T12 (median, P90, P95, outstanding, exclusions) by station and by item; Q1–Q4 by station; peak-hour tables. Requires `.view`. | T1 terminal latency and clock evidence (`.diagnostics`); any figure per person | **6C.2, implemented** (dashboard timing section) |
| `kitchen.analytics.diagnostics` | Data-quality figures: R1–R3 checks; Q10 coverage; Q11 matching confidence; T1 with its clock bands; exclusion and "not recorded" counts by reason; `V2b`/`V2c` disclosures; replay mismatches. Requires `.view`. | Opening a send, bill or line: that is Order Investigation (`kitchen.investigation.view`), with its own rules. Raw Quinos evidence | **6C.2, implemented** (coverage, interruptions, data-quality detail) |
| `kitchen.analytics.allStations` | Whole-kitchen analytics scope: every station, and the whole-kitchen figures. Requires `.view`. | Any operational action, Live Monitor, Expo or service page, Order Investigation (raw or not), Recovery Centre, Exception Centre, incidents, System Health, station management, export, staff figures. It widens the analytics **scope** only | **6C.2 acceptance, implemented** |
| `kitchen.analytics.export` | XLSX export (Item Engineering conventions) of a report the viewer can already open, with the same scope, filters and permissions. Requires `.view` and the report's own permissions. | A row, column or station the page would not show; CSV; an unscoped export | With the first export |
| `kitchen.analytics.staff` | **Reserved.** Figures about named staff (handler-basis counts of a person's own recorded actions). Needs a privacy and works-council review before it is specified. | **Rankings, leaderboards, "best/worst" ordering or comparisons between people, in any report and with any permission.** Shared-screen selections presented as verified performance | Not scheduled |

**Analytics scope.** The scope is computed on the server for every request (`AnalyticsAccess`). Since the 6C.2 acceptance round it is **separate from the operational monitor permissions**:

- `kitchen.analytics.allStations` gives every station (whole kitchen);
- otherwise, the viewer's active assignments (`kitchen_station_staff`, active stations only). No `kitchen.monitor.*` permission is needed;
- otherwise, an empty scope (the `no_stations` explanation, no figures).

`kitchen.monitor.all` no longer gives whole-kitchen analytics (a documented change; phase6c2-implementation.md, section 15.1).

A request parameter can narrow the scope, never widen it. A station filter offers only stations in scope. Choosing one outside the scope answers 403, never an empty table.

**No bypass.** Analytics never loosens a restriction that exists elsewhere:

- **Order Investigation and raw evidence.** A drill-down to a send, bill or line goes to Order Investigation and needs `kitchen.investigation.view`. Analytics shows no Quinos raw fields: no employee PIN, card or image data, no item images.
- **Station restrictions.** Items with no requirement in scope are not described at all (`visibility: none`). Partly visible items give station figures only (section 8).
- **Operational restrictions.** The recorded service and workflow policies stand. A feature flag never grants analytics access. The Welcome card follows the navigation entry (exception-management.md, section 2).

**No inference of unauthorised station information:**

1. **Totals are computed over visible items only.** Every whole-kitchen figure is `null` under a scope (`V2b`, `V2c`, `V3b`, `V3c`). So "kitchen total minus my stations" can never be computed.
2. **`activity()` and `oversight()` take no scope.** They are offered only to viewers with all-station scope.
3. **Rates use visible denominators.** A rate (Q2–Q5, Q11) under a scope counts visible items in both numerator and denominator.
4. **Exclusions under a scope never reveal other stations.** Item durations of partly visible items are counted as `outside_scope`, with no further detail.
5. **Never cached across viewers.** Results are not cached. Any future cache or summary read must be keyed by scope as well as by window, `asOf`, parameters and calculation version.
6. **No unscoped variant.** A scoped viewer cannot run the same report without its scope, or export more than it sees, so there is no difference between two runs to subtract.

The tests already enforce rules 1–4 for the calculation (`test_mixed_units_and_restricted_station_visibility`, the scoped comparisons in `AnalyticsEquivalenceTest`, the `V2c` scope test in `BusinessDateAnalyticsTest`). Rules about pages, filters, exports and drill-downs become tests in the phase that builds them. For the 6C.2 dashboard, `AnalyticsDashboardTest` enforces them on the raw HTML and JSON:

- no other station's name, colour or figure for a station viewer, including the filter options;
- 403 outside the scope;
- no oversight or coverage keys without the permission;
- no links without the target permission.

## 9. Known limitations

| Limitation | Effect | Handling |
|---|---|---|
| Quinos business date: collected from 6C.1A, not yet applied locally, unverified on production | Business-date windows are empty until migration `2026_12_31_000001` is applied. Bills collected before it stay `NULL` (no backfill without approval). The production column type, time part and end-of-day behaviour are unverified (P11) | Sends without a date are disclosed (`V2c`), never placed. Send-date and portal-operational-day windows are labelled as such |
| No-preparation rules have no history | Cannot tell whether a line was excluded from preparation by a rule at the time | Recorded `workflow_mode` is used; unrecorded mode → acknowledgement only, never assumed tracked |
| Exception status keeps no history by time | `Q12` and Q6's status filter use today's status | Labelled `status_basis: current status` |
| `qty_ready` and `status` on work items are current values | A partial readiness quantity as of a past moment is not reproducible | Status is derived from timestamps as of `asOf`; `qty_ready` is not used in any metric |
| Terminal clock evidence absent locally | T1 has no valid samples on the local copy and simulator | Excluded by reason, never estimated |
| Work created before Phase 6A records no policy | Readiness, coordination and service mode unknown | "not recorded"; item durations excluded `mode_not_recorded` |
| Recovery outcome is a staff statement | Q8 is not printer confirmation | Labelled `evidence: staff statement` |
| Missing records detected by the integrity engine only | A bill not snapshotted at all (collector outage) cannot be missing in Q6 | Q10 coverage is shown beside Q6 |

## 10. Report specifications (Phase 6C.1; superseded in part by section 16)

The original specification. Phase 6C.3 built twelve detailed reports from it (section 16), with two deliberate
changes: **one** navigation item (the Kitchen Reports hub) instead of one item per report, and **no export yet**
(XLSX exports are Phase 6C.4). Common rules of the specification:

- **Exports:** XLSX only, through `App\Helpers\ExcelExport` (the Item Engineering standard): title row; a period row ("Period: … (n days)") with the generation time; real cell types; frozen header, filters, stripes; landscape A4, one page wide; text never becomes a formula; **a missing value is an empty cell, never 0**. No new CSV export.
- **Every export adds** a "Definitions" sheet (metric id, definition, unit, basis, as-of, timezone, day start, scope) and states excluded and outstanding counts beside every duration.
- **No cross-item quantity total row**, in any sheet.
- **Navigation:** each report is a new item in the `kitchen-ops` navigation group (one definition, NavigationMenu), so it appears in the sidebar and on the Welcome page automatically (Kitchen Analytics in 6C.2).
- **Permissions:** new route permissions, granted manually, none by default. Station scope applies where noted.
- **Performance:** section 11; ranges above 31 days wait for the Phase 6D summaries.

| # | Report | Basis | Contents (metric ids) | Scope / permission (proposed) |
|---|---|---|---|---|
| 1 | **Kitchen Operations Dashboard** | cohort (today, as of now) + oversight | V1, V2, V3, V9; T2, T5, T7, T9, T12 (median, P90, outstanding); Q1, Q2, Q4, Q5, Q6, Q10, Q12; R1–R3 health | Supervisors (`kitchen.analytics.view`, new) |
| 2 | **Order Journey** | one bill, cohort | Every send and item: requirements with times, service timeline, durations T1–T12 with exclusion reasons; links to Order Investigation | `kitchen.investigation.view` (existing) |
| 3 | **Kitchen Preparation Performance** | cohort | T2–T5 by station and by item key; Q1 (threshold as a parameter), Q2; V6, V7 | Station scope; `kitchen.analytics.view` |
| 4 | **Station Performance** | cohort | V4, V6, V7 per station; T2–T5 per station; requirement exclusions | Station scope |
| 5 | **Collection Performance** | cohort | T6, T7; Q3; V8 collected / returned / released per item | Full-visibility items only |
| 6 | **Delivery Performance** | cohort | T8, T9, T10, T11; Q4; V8 served / handed over / direct / outstanding; Q13 handler basis | Full-visibility items only; no staff ranking |
| 7 | **Peak Hour Analysis** | activity | A1–A6 by hour of day (operational date); median T2 and T5 of the cohort by send hour, shown in **separate** tables | Supervisors |
| 8 | **Missing Ticket Analysis** | oversight | Q6 by code and by day; Q6b beside it (never combined); Q10 for the same days | `kitchen.exceptions.view` |
| 9 | **Printer Routing Diagnostics** | oversight + configuration | Routing exceptions by printer and station, with the configuration in force at send time (`ConfigTimeline`), never today's | `kitchen.stations.view` |
| 10 | **Cancellation Analysis** | cohort | Q5 and V5 cancelled per item; V7 `cancelled` per station (status reached before cancellation); V8 excess left (cancelled after collection) | Supervisors |
| 11 | **Recovery History** | cohort + activity | Q7, Q8 (staff statement), A7; attempts per station; outcome unknown | `kitchen.recovery.view` (existing) |
| 12 | **Exception Analysis** | oversight | Exceptions by code, status, origin; Q9 recurrence; Q12 open with age | `kitchen.exceptions.view` |
| 13 | **Monitoring Health** | oversight | Q10 per stream per day; collector runs; terminal clock bands; R1–R3 | `kitchen.health.view` (existing) |

## 11. Performance (benchmark summary)

Measured on a synthetic SQLite file database (no MariaDB reset was allowed): 300 sends a day for 400 days (120,000 sends, 2.33 million rows), PHP 8.5, uncached. **MariaDB not measured; production MySQL unverified.**

- 6C.1 method and figures: [phase6c1-implementation.md](phase6c1-implementation.md), section 9.
- 6C.1A method and figures: [phase6c1a-implementation.md](phase6c1a-implementation.md), sections 5–8.
- Evidence: [evidence/phase6c1-analytics-benchmark/](evidence/phase6c1-analytics-benchmark/) and [evidence/phase6c1a-analytics-benchmark/](evidence/phase6c1a-analytics-benchmark/).

| Window | Cohort, 6C.1 | Cohort, 6C.1A (with the four indexes) | Target | Peak memory 6C.1 → 6C.1A | Activity 6C.1 → 6C.1A + indexes | Oversight |
|---|---|---|---|---|---|---|
| 1 day | 310 ms | 48 ms | < 1 s, met | 16 → 10 MB | 1,215 → 7 ms | 6 ms |
| 7 days | 2.1 s | 0.35 s | < 2 s, met | 33 → 23 MB | 1,496 → 51 ms | 4 ms |
| 30 days | 9.4 s | 1.6 s | < 3 s, met | 40 → 24 MB | 1,446 → 251 ms | 9 ms |
| 90 days | 27.3 s | 5.0 s (P95 5.1 s) | < 5 s, **missed by 0.02 s** | 64 → 26 MB | 2,018 → 699 ms | 17 ms |
| 400 days | 121.8 s | 22.0 s | < 10 s, **missed** | 170 → 57 MB | 4,527 → 2,980 ms | 58 ms |

- Every figure is identical to 6C.1 (section 13, [analytics-reconciliation.md](analytics-reconciliation.md), section 6).
- The cost is still linear, about 0.18 ms per send against 0.95 ms before, and it is spread evenly: SQL, row-to-fact assembly and accumulation each take about a third. No single step remains to remove.
- Queries are unchanged (about 9 per 500-send chunk). Memory is bounded by the chunk.
- 90 and 400 days meet their targets only from per-day states: 0.22 s and 1.3 s, identical figures (section 14).
- R1, R2 and R3 were 0 in every window.

**Phase 6C.2 dashboard** (full HTTP request with every section, same synthetic copy, SQLite): 1 d 130–194 ms, 7 d 0.55–0.60 s, 30 d 2.2–2.3 s, 31 d 2.2–2.5 s. All targets met, with 0 Quinos queries and 0 writes. Details: [phase6c2-implementation.md](phase6c2-implementation.md), section 9.

## 12. Phase 6D recommendations (revised in 6C.1A)

1. **Indexes:** apply migration `2026_12_31_000002` (`kitchen_work_items` `acknowledged_at`, `prep_started_at`, `first_ready_at`, `ready_at`) after review. Activity for 30 days drops from about 340 to 17 ms per count. The cost is +15 µs per work-item insert and 9 MB per index per 326,000 rows. The other three 6C.1 candidates (exceptions ×2, recovery attempts) showed no measurable benefit and are not proposed. Re-measure on MariaDB first.
2. **Business date:** apply migration `2026_12_31_000001` after production check P11. Do not backfill without approval.
3. **Daily summaries** for closed days only, as designed in section 14, if 90-day and longer views are wanted on a page. Ranges up to 30 days stay live.
4. **Done in 6C.1A:** cheaper fact building (rows, not models) and activity service quantities aggregated in SQL (313 MB → 0.5 MB peak at 400 days).
5. **No Smart Report Cache integration.** Kitchen analytics keeps its own correctness rules (as-of replay, recorded policy). The report cache settings were not changed and are not used.

## 13. One calculation service

`KitchenMetrics` is the only place a kitchen figure is computed. It reads through `AnalyticsDataset` and accumulates in `CohortState`.

- **Every consumer calls it:** the Phase 6C.2 dashboard, the reports, the XLSX exports and the investigation views. They read the arrays it returns and add no arithmetic of their own: no re-derived percentile, no total of a total, no local rounding before output.
- **Exports** follow the Item Engineering workbook (`App\Helpers\ExcelExport`; section 10). There is no CSV.

| Entry point | Returns | Used for |
|---|---|---|
| `cohort(AnalyticsWindow, options)` | Volume, durations T1–T12, quality, reconciliation and service figures for the sends of the window (cohort or business basis), as of `asOf` | Dashboard, performance reports, exports |
| `cohortByDay(window, options)` | One `CohortState` per day (send date or business date) | Daily breakdowns; the source a daily summary would store |
| `fromStates(window, options, states)` | The same figures as `cohort()` from merged states | Ranges built from per-day states (prototype) |
| `activity(window)` | A1–A7 by each event's own time | Peak-hour and activity views |
| `oversight(window)` | Exceptions, incidents, coverage | Missing-ticket, exception and health views |
| `cohortByHour(window, options)` | One `CohortState` per send hour (6C.2) | Dashboard: merged into hours, days and the total in one pass |
| `oversightByDay(window)` | Q6 and Q6b per operational day (6C.2) | Missing-ticket trend |
| `exceptionsByCode(window)` | Q14 (6C.2) | Exception breakdown |
| `recoveryByStation(window, scope)` | A8 (6C.2) | Recovery by station |
| `interruptions(window, streams)` | Q10b gaps per stream (6C.2) | Monitoring section |
| `attention(scope, now)` | L1–L7, live (6C.2) | Management attention |

**Rules that keep it one service:**

- Station scope is an option of the call, never a filter applied afterwards (section 8).
- The same `SourceEvidence` and `LogicalItems` rules serve the operational screens and analytics.
- `CohortState::merge()` is exact. The equivalence tests prove that merged days equal the direct window for every scenario.

The frozen 6C.1 classes in `tests/Support/AnalyticsReference/` are the reference for any future rewrite.

## 14. Daily summaries (evaluated in 6C.1A; not built)

Full evaluation and design: [phase6c1a-implementation.md](phase6c1a-implementation.md), section 8. In short:

- **Measured benefit:** 400 days 22 s → 1.3 s, 90 days 5.0 → 0.22 s, figures identical. The prototype table lived only in the benchmark copy.
- **Stored per day:** the `CohortState`, holding exact duration frequency maps. Percentiles are therefore computed over the merged distribution and **never averaged across days**.
- **Cost:** about 80 KB a day (JSON), 61 ms to rebuild one day.
- **Rules:**
  - closed, settled days only; today and provisional days are always live;
  - keyed by basis, day, scope and `calc_version`, with its parameters;
  - idempotent rebuilds;
  - late events and corrections mark days stale, and stale days are computed live until rebuilt;
  - coverage stored, so partial days are flagged;
  - sampled reconciliation;
  - no automatic schedule, no Smart Report Cache.
- **Not built in 6C.1A.** No application table was added. It needs approval and a build job, proposed for Phase 6D.

## 15. Analytics dashboard (Phase 6C.2)

Built: [phase6c2-implementation.md](phase6c2-implementation.md). Route `GET /kitchen/analytics` (`kitchen.analytics`), throttled to 30 a minute per staff user.

### 15.1 Request flow

```mermaid
flowchart LR
    R[Request] --> Q[AnalyticsQuery<br/>preset, range ≤ 31 d, basis, filters]
    R --> A[AnalyticsAccess<br/>permissions, station scope]
    Q & A --> B[AnalyticsDashboard::build]
    B --> M[KitchenMetrics<br/>cohortByHour once, oversight once,<br/>attention, Q14, A8, Q10b]
    B --> V[Blade view + JSON payload<br/>only permitted sections]
```

The controller validates the query first. An invalid selection calculates nothing. The dashboard merges the hour states into days and the total, so the period is read **once**. It then builds each section only when `AnalyticsAccess` allows it. Leaving a section out happens before rendering, so neither the HTML nor the JSON payload ever contains it.

### 15.2 Filters

`AnalyticsFilter` holds order types, service workflows, departments and categories. Each can include "not recorded" (`__not_recorded__`). The order type filters sends. The other three filter logical items, inside `AnalyticsDataset` while facts are built: never by post-filtering figures. The options offered are the values seen in the period **at the viewer's stations**. Station selection narrows the cohort scope (section 8).

Ranges are whole Asia/Jakarta days, at most 31. They cannot end in the future, and the start cannot be after the end. The business basis is offered only when the business-date column exists. Missing business dates are never replaced.

### 15.3 Access

| Section | Needs |
|---|---|
| Page, volume and quality KPIs, hourly and daily charts, workload, live L4–L8, basic data-quality states (coverage state, stale evidence, missing timestamps) | `kitchen.analytics.view` and a non-empty station scope (`kitchen.analytics.allStations` or assigned stations) |
| Earlier unresolved work view (`/kitchen/analytics/earlier`) | `kitchen.analytics.view`; same scope rules |
| Timing KPIs, statistics control, preparation, journey, collection distribution | `kitchen.analytics.performance` |
| Coverage detail (Q10), interruptions (Q10b), last collection time, data-quality detail | `kitchen.analytics.diagnostics` or `kitchen.health.view` |
| Missing tickets (Q6, Q6b), exception breakdown (Q14), L1, L2 | Whole-kitchen scope **and** `kitchen.exceptions.view` |
| Recovery requests KPI (Q7), recovery by station (A8), L3 | `kitchen.recovery.view`. Scoped by the case's station: a visible send's recovery at another station is never counted |
| Links | Target page's own permission (`kitchen.investigation.view`, `kitchen.exceptions.view`, `kitchen.recovery.view`) |

### 15.4 Live attention and the period

Period figures are as of now, for the sends of the period. **Live attention** (`attention()`, L1–L7) is the current position, with a horizon of yesterday and today. It is drawn in its own section labelled "Live now". L4 uses each station's **current** acknowledgement thresholds, and Q1 (a period figure) the thresholds **in force when the work became eligible** (`AckThresholds`, from `kitchen_setting_changes`). Work older than the horizon is never cleared: L8 counts never-acknowledged station work sent before yesterday, and the earlier-work view lists the outstanding sends of the 30 days before the horizon. L1, L2 and Q12 are current status. Q14 adds "active at period end", rebuilt from `kitchen_exception_events` only when `statusHistoryCheck()` proves the history complete for every exception of the period (phase6c2-implementation.md, section 15.6).

### 15.5 Statistics

The four statistics of each duration (average, median, P90 and P95, nearest rank) come from `DurationStats` in the payload. The statistics control only chooses which one to display. A percentile per station or per stage is that group's own. **Percentiles are never averaged or summed.**

### 15.6 Performance rules

- One cohort pass per request.
- No per-order or per-station query loop: the query count grows with 500-send chunks only.
- No polling; manual refresh, with the calculation time and query count shown.
- No cache, no Smart Report Cache, no daily summary.

## 16. Kitchen Reports (Phase 6C.3)

Twelve detailed reports over the same calculation (phase6c3-implementation.md). No second engine: every figure is a
`KitchenMetrics` figure.

| Piece | Role |
|---|---|
| `ReportRequest` | The selection: the Kitchen Analytics query (`AnalyticsQuery`: ≤ 31 days, send or business date, stations, item filters) plus the investigation filters (bill, invoice, order, table: restricted details; item, printer, POS terminal, time of day, exception reference, evidence confidence, monitoring coverage), sort, direction, page, rows per page. Invalid → nothing is calculated |
| `ReportContext` | Labels and filters only: per chunk of 500 sends it batch-loads order numbers, tables, invoices, recorded printers, categories at send and the bill's exceptions (about 7 queries), and `keep()` drops the facts outside the filters **before** they are counted |
| `KitchenMetrics::cohortGroups()` | One cohort pass; the facts of each send grouped by the report (item, category, send hour, day, bill); one `CohortState` per group, the same rules as `cohort()` |
| `KitchenMetrics::coordination()` | X1–X3 (metric dictionary §11) |
| `KitchenReports` | The catalogue (`REPORTS`, with each report's permission) and the twelve builders: cards, the main table (server-side sort and pages), breakdown tables (sorted in the browser) |
| `OrderJourney` | One bill, stage by stage, from the cohort facts of its send days plus bounded queries for its labels and evidence |
| `ReportController` | Hub, report and journey; permissions and scope on every request; calculation time and query count shown |

Rules:

- **Reconciliation.** With no investigation filter a report's figures are the dashboard's (`fromStates()` of one
  group = `cohort()`, tested; Part G checks every report on the 23 December data). With a filter, the figures are the
  KitchenMetrics figures of the kept facts, and the whole-kitchen figures that describe no fact are null.
- **Queries.** One cohort pass per report (oversight reports: their window queries only). The query count does not
  grow with rows, sends or stations (tested: 3 → 63 sends, every report, identical counts).
- **Unavailable is not zero.** Null renders "Not available" and sorts last in both directions.
- **Isolation.** The facts are scoped inside the dataset; sales lines without a kitchen record, exceptions and Quinos
  activity name no station and are shown with every station in scope only.
- **Phase 6C.3 refinement of T2, Q1, L4 and L8:** Observation Only work and unacknowledged work not observed live
  are excluded, never awaiting acknowledgement or overdue (metric dictionary §5, §6, §10). The frozen 6C.1 reference
  comparison applies that difference exactly (`AnalyticsEquivalence::refinedReference()`).
