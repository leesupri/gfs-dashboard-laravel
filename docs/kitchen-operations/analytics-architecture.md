# Kitchen analytics: architecture (Phase 6C.1)

Status: **foundation implemented locally (2026-12-23), uncommitted, awaiting review.** Phase 6C.1 builds the calculation layer, the metric definitions, the reconciliation tests and the benchmark. **No page, export, migration, table, cache or scheduled job was added.** Reports are specified (section 10) and built in Phase 6C.2 or later, after review.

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
    S[DurationStats<br/>nearest rank]
    SO & SL & LL & SS & WI & SV --> D
    LI --> D
    W --> D --> M
    EX --> M
    M --> S
    M --> OUT[(arrays keyed by metric id)]
```

| Class | Responsibility |
|---|---|
| `App\Services\Kitchen\Analytics\AnalyticsWindow` | A reporting period of whole Asia/Jakarta days, its basis (cohort or activity), its `asOf` moment and its day start. Converts to stored (application timezone) bounds; validates input. |
| `App\Services\Kitchen\Analytics\AnalyticsDataset` | Builds read-only facts in chunks of sends (500 by default): one fact per logical item with its send, quantities, station requirements as of `asOf`, and its service position replayed from events. About 10 queries per chunk, independent of the number of lines. |
| `App\Services\Kitchen\Expo\LogicalItems` | **Extracted in this phase** from `Expo\Coordination`, so analytics and the Expo apply one rule: which kitchen lines are customer-facing items and which follow an item (modifiers with their own kitchen line, preparation instructions). Behaviour unchanged; all 87 Expo, coordination and service tests passed after the extraction. |
| `App\Services\Kitchen\Analytics\KitchenMetrics` | The calculations: `cohort()` (volume, time, quality and checks for the sends of a window), `oversight()` (exceptions, incidents, coverage), `activity()` (events in the window by their own timestamp). Returns plain arrays; renders nothing. |
| `App\Services\Kitchen\Analytics\DurationStats` | n, average, median, P90, P95, minimum, maximum, excluded (by reason) and outstanding for one duration, with one percentile method (nearest rank). |

Nothing is registered in routes, the scheduler, the navigation or the cache. Phase 6C.2 adds pages that call these classes.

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

All dates are **Asia/Jakarta** calendar dates. A window covers whole days, from the first date at the day start up to, but not including, the day after the last date at the day start. The day start is **00:00**. A calculation may be given another day start explicitly (`dayStartsAt`, for example `04:00`), but **no business-day cut-off is assumed**, because none is recorded (section 4.3). Bounds are converted to the application timezone before they are compared with stored timestamps.

### 4.2 The dates of an order

| Date | Definition | Source | Clock |
|---|---|---|---|
| **Quinos business date** | The trading date Quinos assigns to a bill | **Not stored locally.** Quinos keeps it on the bill; the collector does not snapshot it. Any report that needs it must show the send date instead and say so (or the collector must add it in a later phase, after review). | Quinos |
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

Tested in `test_an_overnight_order_belongs_to_its_send_date_and_activity_to_each_event_date`. A business that trades past midnight and wants those sends on the previous day sets a day start (for example 04:00) **as a report parameter**. That is a business decision and is recorded with the report, not assumed.

### 4.4 Cohort and activity: never mixed

| Basis | Population | Question it answers | Methods |
|---|---|---|---|
| **Cohort** (`AnalyticsWindow::COHORT`) | Sends whose Quinos send time is in the window, and observed by `asOf`. Everything that happened to them afterwards, even on a later day, up to `asOf`. | "How were the orders of these days handled?" | `cohort()` |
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

Figures that describe the whole kitchen are `null` under a scope (`V2b`, `V3b`, `V3c`), never a partial count. `oversight()` and `activity()` take no scope. **Phase 6C.2 pages that show them must therefore be limited to supervisors** (`kitchen.monitor.all` or `kitchen.exceptions.view`, decided per report in section 10).

Handlers are counted by **basis only** (`self_reported`, `selected_on_shared_screen`, `supervisor_recorded`, `not_recorded`). No metric ranks or names a staff member. A staff report needs its own review (privacy, works council) and is not specified here.

## 9. Known limitations

| Limitation | Effect | Handling |
|---|---|---|
| Quinos business date not stored | Reports by business date are not possible | Send date is used and labelled; a collector change is a later decision |
| No-preparation rules have no history | Cannot tell whether a line was excluded from preparation by a rule at the time | Recorded `workflow_mode` is used; unrecorded mode → acknowledgement only, never assumed tracked |
| Exception status keeps no history by time | `Q12` and Q6's status filter use today's status | Labelled `status_basis: current status` |
| `qty_ready` and `status` on work items are current values | A partial readiness quantity as of a past moment is not reproducible | Status is derived from timestamps as of `asOf`; `qty_ready` is not used in any metric |
| Terminal clock evidence absent locally | T1 has no valid samples on the local copy and simulator | Excluded by reason, never estimated |
| Work created before Phase 6A records no policy | Readiness, coordination and service mode unknown | "not recorded"; item durations excluded `mode_not_recorded` |
| Recovery outcome is a staff statement | Q8 is not printer confirmation | Labelled `evidence: staff statement` |
| Missing records detected by the integrity engine only | A bill not snapshotted at all (collector outage) cannot be missing in Q6 | Q10 coverage is shown beside Q6 |

## 10. Future report specifications (not built)

Every report below is **specified only**. None is built in Phase 6C.1. Common rules:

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

Measured on a synthetic SQLite file database (no MariaDB reset was allowed in this phase): 300 sends a day for 400 days (120,000 sends, 2.33 million rows). Full method and figures: [phase6c1-implementation.md](phase6c1-implementation.md), section 9; evidence in [evidence/phase6c1-analytics-benchmark/](evidence/phase6c1-analytics-benchmark/).

| Window | Cohort (median) | Queries | Peak memory | Oversight | Activity (no index → candidate indexes) |
|---|---|---|---|---|---|
| 1 day | 276 ms | 14 | 16 MB | 3 ms | 1,202 → 9 ms |
| 7 days | 1.98 s | 58 | 33 MB | 4 ms | 1,274 → 66 ms |
| 30 days | 8.7 s | 201 | 40 MB | 9 ms | 1,446 → 287 ms |
| 90 days | 26.1 s | 597 | 69 MB | 20 ms | 1,972 → 937 ms |
| 400 days | 117.8 s | 2,607 | 170 MB | 70 ms | 4,364 ms (not re-measured) |

- The cohort cost is **linear**, about 0.95 ms per send, and almost all of it is PHP object handling, not SQL (about 19 ms of 263 ms for one day). Queries grow at about 9 per 500-send chunk; memory is bounded by the chunk.
- **A day or a week is fine on demand.** A month takes about 9 s, which is acceptable for an export but not for a page. 90 and 400 days need pre-aggregation.
- Activity is dominated by full scans of `kitchen_work_items` on single timestamp columns. The candidate indexes fix it (section 12).
- R1, R2 and R3 were 0 in every window.

## 12. Phase 6D recommendations

1. **Indexes** (as a reviewed migration in 6D; none added now): `kitchen_work_items (acknowledged_at)`, `(prep_started_at)`, `(first_ready_at)`, `(ready_at)`; `kitchen_exceptions (first_observed_at)`, `(origin, reported_at)`; `kitchen_recovery_attempts (requested_at)`. Measured gain on the benchmark: activity 1.2 s → 9 ms for one day; building them on 2.33 million rows took 3 s (SQLite). Re-measure on MariaDB before deciding.
2. **Daily summaries.** A per-day, per-station, per-item summary table built from these same classes for closed days only (as of the next day start plus a settling period), with the calculation version stored. Reports above 31 days read the summaries; today's figures are always computed live. Percentiles cannot be added up across days, so the summary keeps a duration histogram (fixed buckets) or the raw samples per day; this is a design decision for 6D.
3. **Cheaper fact building.** Hydrate plain rows instead of models and give `SourceEvidence` a row-based entry point (same rule, one implementation), which removes most of the 0.95 ms per send.
4. **Activity service events streamed or aggregated in SQL** to keep memory flat on long ranges (313 MB peak at 400 days).
5. **No Smart Report Cache integration.** Kitchen analytics keeps its own correctness rules (as-of, recorded policy); the report cache settings were not changed and are not used.
6. **Collector:** snapshot the Quinos business date with each bill, if reports by business date are wanted (requires its own review; Quinos remains read-only).
