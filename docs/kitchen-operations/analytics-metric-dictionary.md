# Kitchen analytics: metric dictionary (Phase 6C.1, date bases Phase 6C.1A, dashboard metrics Phase 6C.2)

Every figure produced by `App\Services\Kitchen\Analytics\KitchenMetrics`, with its definition and its rules. The output key of each figure starts with its id (V = volume, T = time, Q = quality, A = activity, R = reconciliation check, L = live attention), so a report cell can always be traced here.

Architecture, sources, windows and scope: [analytics-architecture.md](analytics-architecture.md). Identities and fixtures: [analytics-reconciliation.md](analytics-reconciliation.md).

**Reliability grades** used below:

- **A**: exact from system records.
- **B**: exact, but depends on staff recording the step (the portal sees only what staff record).
- **C**: a staff statement or a current value; labelled in the output.
- **N**: cannot be calculated reliably from local data (section 7).

---

## 1. Rules common to every metric

| Topic | Rule |
|---|---|
| **Timezone** | Asia/Jakarta. Windows are whole days from the day start (00:00 unless given as a report parameter). |
| **Basis** | V, T, Q1–Q5, Q7, Q8, Q11, Q13: **cohort**, either by Quinos send time (calendar day) or by the Quinos business date of the bill at send (section 1.1). In both cases everything after the send counts, up to `asOf`. A: **activity** (each event's own timestamp). Q6, Q6b, Q9, Q10, Q12: **window** by the date named in their definition. Never mixed. |
| **Day label** | Every result carries `window.day_definition`, the plain-language meaning of "a day" in it (section 1.1). Reports print it in their heading and in the export's Definitions sheet. |
| **As of** | A timestamp after `asOf` has not happened. Service is replayed from events up to `asOf`. |
| **Logical item** | A customer-facing kitchen line (`LogicalItems`, the Expo rule). Modifiers with their own line and preparation instructions follow their item and are never counted as items or quantities. |
| **Quantities** | Per item key only (`item:{quinos_item_id}` or `text:{description}`). **Never a total across items** (no unit is recorded: portions, kg and litres would be added). Compared in thousandths. |
| **Cancellations** | Active quantity = sent − confirmed voids (`SourceEvidence`; 0 for a voided bill). The void send line Quinos adds is evidence only, never subtracted again. |
| **Partial quantities** | Service counters and quantities are decimals. "First" figures use the first portion; "full" figures use the moment the cumulative quantity reached the active quantity. |
| **Corrections** | A work item with a `corrected` or `reopened` event, or a service line with a `corrected` event, is excluded from durations (`corrected`). Its counts and quantities follow the correction (the correction is the record). |
| **Recorded policy** | Workflow mode, coordination role and service mode as recorded on the work item or service line; `null` = not recorded, never filled in from current configuration. |
| **Missing evidence** | Never zero, never estimated. Durations: excluded by reason. Rates: `null` when the denominator is 0. |
| **Scope** | Station scope (list of station ids) applies to the cohort. Items are `full`, `partial` (station figures only) or `none` (not described). Whole-kitchen figures are `null` under a scope. |
| **Clocks** | Portal with portal. A terminal (Quinos) time is compared with a portal time only in T1, with a verified clock offset. |
| **Staff** | Handlers are counted by basis only. No metric names or ranks staff. |

## 1.1 Date bases (Phase 6C.1A)

Five dates answer different questions. A figure uses exactly one, and its `window.day_definition` names it.

| Date basis | Definition | How a window selects | Status |
|---|---|---|---|
| **Quinos business date** | `DATE(tbl_sales.date)` of the bill **at send**, as the collector recorded it at `asOf` (`kitchen_bill_snapshots.source_business_date`). This is the trading date Quinos gives the bill, the one the portal's sales reports use. | `AnalyticsWindow::BUSINESS`: sends whose bill at send had a business date in the window. No day start applies (the date is Quinos's own). | **Built** (cohort). Needs migration `2026_12_31_000001` and production check P11. |
| **Calendar date** | The Asia/Jakarta date of a timestamp, 00:00–24:00 WIB. Label: `calendar day (00:00-24:00 WIB)`. | The day start of every send-date or activity window. Default. | Built |
| **Kitchen send date** | The calendar date of the Quinos send time (`kitchen_source_orders.source_created_at`). | `AnalyticsWindow::COHORT`. | Built (the 6C.1 cohort) |
| **Activity date** | The calendar date of each event's own timestamp (acknowledgement, readiness, collection, service, recovery request). | `AnalyticsWindow::ACTIVITY`, `activity()`. | Built (6C.1) |
| **Operational completion date** | The calendar date on which an item became fully served or handed over: the first moment the replayed served quantity reached the active quantity (the end point of T12). | A completion cohort: items completed in the window, whichever day they were sent. | **Defined, not built.** It needs its own population (items not completed are outside it, not outstanding) and is never added to a send-date figure. |

**Portal operational day (not the default).** A send-date or activity window can be given a day start, for example 04:00. Its label is then `portal operational day (04:00-04:00 WIB; portal-defined, not the Quinos business date)`, and it is never presented as the business date. The configured default (`kitchen.analytics.operational_day_starts_at`) stays `00:00`. The 04:00 proposal becomes a default only after the business confirms it and production check P11 shows how Quinos dates overnight bills. A business window refuses a day start.

**Business-date rules.**

- **Bill at send.** The send keeps the business date of the bill it was sent on. A later transfer, split or merge moves sales lines, not sends, so the send's day does not change.
- **Overnight.** A second send at 00:30 on a bill whose business date is the 20th belongs to the 20th. The calendar cohort puts it on the 21st, and both answers are correct for their basis.
- **As recorded at `asOf`.** A date the collector first recorded after `asOf` was not known then: the send is unplaced at that moment. A change recorded after `asOf` replays to the value before it (`kitchen_bill_history`, field `source_business_date`, `observed_at`).
- **Never inferred.** No business date is derived from the opening, send or closing time.
- **Missing.** A send without a recorded business date is never placed. `V2c_sends_without_business_date` counts the sends whose send time is in the window's calendar days and whose bill at send has no business date as of `asOf`. It is `null` under a station scope, because it would describe sends the viewer cannot see. Before migration `2026_12_31_000001` is applied, a business window is empty and `V2c` is `null`.
- **Historical data.** Bills collected before the column existed have `NULL` until they are read again. Open bills are read again on every cycle; closed ones are not. No backfill runs without approval.

## 2. Duration output (every T metric)

```
{ n, avg, median, p90, p95, min, max, excluded, excluded_by_reason: {reason: count}, outstanding, by_station?: {station_id: {...same...}} }
```

| Field | Meaning |
|---|---|
| `n` | Valid samples (seconds) |
| `avg` | Arithmetic mean, 1 decimal |
| `median`, `p90`, `p95` | Nearest rank (section 3) |
| `min`, `max` | Smallest and largest valid sample |
| `excluded` | Samples whose end was recorded but which are not valid, counted under `excluded_by_reason` |
| `outstanding` | Started, not finished as of `asOf` |

All of `avg`…`max` are `null` when `n` = 0. A genuine zero (for example "acknowledge and start" in one action) is a valid sample.

**Exclusion reasons:**

| Reason | Meaning |
|---|---|
| `missing_timestamp` | The start was not recorded |
| `negative_interval` | The end is before the start (clock or data error); never clamped to 0 |
| `corrected` | The work or service was corrected or reopened |
| `not_observed_live` | T2: the work item's timing basis is not `observed` or `scheduled` (imported outside coverage, for example) |
| `observed_late` | The send was first observed late, so its observation time is not its arrival time |
| `terminal_unknown` | T1: the send's items do not name exactly one terminal |
| `clock_unverified` | T1: no `collector_bound` clock record for the terminal and date, or the offset band is wider than the tolerance |
| `readiness_not_tracked` | T6, T7, T11: a counted station records acknowledgement only (or there is no station), so the item has no readiness time |
| `before_full_readiness` | T6, T7, T11: food left before every station was ready (configured partial release) |
| `served_without_collection` | T8, T9: served with no collection recorded |
| `mode_not_recorded` | T6–T12: service happened, but the service mode is not recorded |
| `outside_scope` | T6–T12: the item is only partly visible under the station scope |

## 3. Percentile method

**One method everywhere: nearest rank.** For n valid samples sorted ascending, the p-th percentile is the sample at rank ⌈p × n / 100⌉ (1-based), computed in integer arithmetic (`intdiv(p*n + 99, 100)`).

- The median is P50 by the same rule. For an even n it is the **lower** of the two middle samples, so the median never disagrees with the percentile column.
- The result is always an observed duration, never interpolated.
- Spreadsheet check: `=SMALL(range, ROUNDUP(p/100*COUNT(range), 0))`. Excel's `MEDIAN` and `PERCENTILE.INC` interpolate and will differ; exports must state "nearest rank".

Worked example (tested in `test_one_percentile_method_nearest_rank`): samples 10, 20, …, 100 (n = 10): median = rank 5 = 50; P90 = rank 9 = 90; P95 = rank ⌈9.5⌉ = 10 = 100; average 55.0.

---

## 4. Volume metrics (cohort)

Unit for counts: transactions. Unit for quantities: the item's own unit (not recorded). Source timestamp for the population: `kitchen_source_orders.source_created_at` in the window, `first_seen_at ≤ asOf`.

### V1 Bills: `V1_bills` (grade A)

| | |
|---|---|
| Definition | Distinct bills, at send, of the cohort's sends |
| Formula | count distinct `quinos_sales_id_at_send` |
| Grain | Bill |
| Inclusions / exclusions | A bill with several sends counts once. A transfer after send does not move the send to the new bill. Under a scope, bills with no visible item are not counted. |
| Cancellations | A voided bill is still a bill that was sent |
| Example | Bill 5007 with two sends, bill 5008 with one send: V1 = 2 |
| Reconciles | V1 ≤ V2 |

### V2 Sends: `V2_sends`, `V2a_sends_observed_late`, `V2b_sends_without_send_time` (grade A)

| | |
|---|---|
| Definition | Kitchen sends (Quinos kitchen orders) in the cohort. V2a: of these, first observed late (`observed_late`, imported after the fact). V2b: sends with no Quinos send time, first observed in the window (not part of V2; cannot be dated by send). |
| Source | `kitchen_source_orders` |
| Grain | Send |
| Additional sends | Each additional send on a bill is its own send (new work) |
| Scope | V2 counts sends with a visible item; V2b is `null` under a scope |
| Example | Same bill sent at 17:00 and again at 17:20: V2 = 2 for that bill |
| Reconciles | V2 = Σ sends; V2a ⊆ V2; V2b disjoint from V2 |
| Business basis (6C.1A) | `V2c_sends_without_business_date` (business windows only): sends sent in the window's calendar days whose bill at send has no business date as of `asOf`. Disjoint from V2 of every business window. `null` under a scope or before the migration (section 1.1) |

### V3 Order lines: `V3_order_lines`, `V3a_order_lines_partly_visible`, `V3b_follower_lines`, `V3c_void_send_lines` (grade A)

| | |
|---|---|
| Definition | V3: logical items (customer-facing kitchen lines) of the cohort. V3a: of these, partly visible under the scope. V3b: lines that follow an item (modifiers with their own kitchen line, preparation instructions). V3c: negative kitchen lines (void sends). |
| Source | `kitchen_source_lines` (`first_seen_at ≤ asOf`), `kitchen_line_links` |
| Grain | Kitchen line |
| Multi-station | A line routed to two stations is **one** V3 line |
| Cancellations | A fully cancelled line is still a V3 line (it was sent); its void send line is V3c |
| Scope | V3 excludes items with visibility `none`; V3b and V3c are `null` under a scope |
| Example | Platter (HOT + BAR) with "extra cheese" (own line) and "no onion" (remark), plus a −1 void send: V3 = 1, V3b = 2, V3c = 1 |
| Reconciles | All kitchen lines of the cohort = V3 + V3b + V3c (unscoped) |

### V4 Station work items: `V4_station_work_items` (grade A)

| | |
|---|---|
| Definition | Counted station requirements per station (`by_station`); requirements not counted, by reason (`excluded`: `ignored`, `observer`) |
| Source | `kitchen_work_items` of the cohort's logical items |
| Formula | One per work item where `assignment ≠ ignored` and not (`coord_role = observer` and `station_key > 0`) |
| Grain | Station requirement |
| Followers | Work items of follower lines (a modifier routed to a station) are **not** requirements |
| Unassigned | `station_key = 0` (unassigned queue) is a requirement under key 0 |
| Scope | Only visible stations |
| Example | Platter at HOT and BAR, its cheese modifier also at HOT: HOT = 1, BAR = 1 |
| Reconciles | Σ V7 statuses of a station = V4 of that station |

### V5 Customer quantity: `V5_customer_quantity` (grade A)

| | |
|---|---|
| Definition | Per item key: label, linked, lines, sent, active, cancelled |
| Formula | sent = Σ `quantity_sent`; active = Σ `SourceEvidence` active; cancelled = sent − active |
| Unit | The item's unit (not recorded); **no total across keys** |
| Grain | Item key |
| Multi-station | Counted **once**, never per station |
| Partial cancellation | Sent 3, voided 2: active 1, cancelled 2 |
| Scope | Fully visible items only |
| Label | The description of the item's earliest recorded line, meaning the lowest kitchen line id (Phase 6C.1A; the same in every merge order and chunk size). `linked` is taken from the same line |
| Example | Nasi Goreng × 2: `{lines: 1, sent: 2.0, active: 2.0, cancelled: 0.0}` |
| Reconciles | sent = active + cancelled per key; R1 |

### V6 Station preparation quantity: `V6_station_preparation_quantity` (grade A)

| | |
|---|---|
| Definition | Per station, per item key: the active quantity each station must prepare |
| Formula | Σ active over the item's counted, visible requirements at real stations (`station_key > 0`), live items only (active > 0) |
| Grain | Station × item key |
| Multi-station | Platter × 2 at HOT and BAR: HOT 2, BAR 2. **A station figure, never added to V5.** |
| Scope | Visible stations; partly visible items are included here |
| Reconciles | For a single-station item, V6 = V5 active |

### V7 Station status: `V7_station_status` (grade A for timestamps; see limitation)

| | |
|---|---|
| Definition | Per station, counted requirements by status as of `asOf`: `pending`, `acknowledged`, `preparing`, `ready`, or `cancelled` (item active = 0) |
| Formula | Status from timestamps: ready_at → ready; else prep_started_at → preparing; else acknowledged_at → acknowledged; else pending. Cancelled overrides. |
| Example | Three lines at HOT, cancelled before acknowledgement, after start and after collection, plus a voided bill, one line partly cancelled and still preparing: `{cancelled: 3, preparing: 1}` |
| Reconciles | Σ statuses per station = V4 per station |

### V8 Service quantity: `V8_service_quantity` (grade B: recorded by staff)

Per item key, from the replayed service events. Fully visible items only.

| Field | Definition |
|---|---|
| `collected` | Σ collected events |
| `returned`, `released`, `withdrawn` | Returned to the pass; released for redelivery; withdrawn for good (supervisor) |
| `served` | Σ `served` events, **excluding** takeaway handovers |
| `handed_over` | Σ `handed_over` events (takeaway) |
| `direct` | Σ `served_direct` (no collection step) |
| `served_total` | served + handed_over + direct |
| `in_hand` | collected − served − handed_over − returned |
| `return_pending` | returned − released − withdrawn |
| `not_left` | max(0, active − (collected − released + direct)) |
| `excess_left` | max(0, (collected − released + direct) − active): food out beyond the active quantity, normally cancelled after collection |
| `outstanding` | max(0, active − served_total − withdrawn): still owed to the customer |

Corrections: a `corrected` event sets the counters to the recorded `after` values. Example (returns): Ayam × 2, collected 2, 1 returned and released, collected 1 more, served 2 → collected 3, returned 1, released 1, served_total 2, in hand 0, outstanding 0. Reconciles: R1, R2, R3.

### V9 Service modes: `V9_service_modes` (grade A)

| | |
|---|---|
| Definition | Fully visible logical items by recorded service mode: `full`, `direct`, `takeaway`, `not_recorded` |
| Formula | The service line's mode; otherwise the first counted work item's `service_mode`; otherwise `not_recorded` |
| Example | Old work with no recorded policy and no service line: `not_recorded` |
| Reconciles | Σ modes = V3 − V3a |

### V10 Send completion: `V10_order_completion` (grade B: depends on service being recorded; Phase 6C.2)

| | |
|---|---|
| Definition | Each send of the cohort judged from its items as of `asOf`: `completed`, `outstanding`, `cancelled`, `not_determinable`, `without_items`; with the rate completed ÷ (completed + outstanding) |
| Formula | `CohortState::orderOutcome()`. No visible item: `without_items`. Any live item (active > 0) with active − served_total − withdrawn > 0: **outstanding** (decided at once). Otherwise, if any item is partly visible, has no recorded service mode, or is service-ineligible (Observation Only work, or a historical item never acted on: Phase 6C.4, never counted as outstanding): `not_determinable`. Otherwise, no live item: `cancelled`; else `completed` |
| Scope | A partly visible item makes the send `not_determinable` (unless another item already makes it outstanding), so a station viewer never learns the outcome of another station's work |
| Example | Send with Nasi (served) and Es teh (cancelled): completed. Send with one item collected but not served: outstanding. Old send with no recorded workflow: not determinable |
| Reconciles | completed + outstanding + cancelled + not_determinable + without_items = V2 (visible sends). Outstanding sends of yesterday and today = L7 count (simulator S58) |

Not the live queue: the period's sends as of now. The live position is L4–L7 (section 10).

---

## 5. Time metrics (cohort)

All T metrics: unit seconds, output in section 2, live items only (active > 0). "Station" metrics (T2–T5) take one sample per counted, visible requirement and also report `by_station`. "Item" metrics (T6–T12) take one sample per fully visible logical item (T10: per service event).

| Id | From → to | Grain | Clock | Includes | Specific exclusions | Grade |
|---|---|---|---|---|---|---|
| **T1** | Quinos send time → first observation | Send | **Terminal → portal** | Sends with a known single terminal and a verified clock offset (band ≤ 60 s; midpoint subtracted) | `missing_timestamp`, `observed_late`, `terminal_unknown`, `clock_unverified` | A when verified, else N |
| **T2** | Eligibility → acknowledgement | Requirement | Portal | Timing basis `observed` or `scheduled`; work mode not Observation Only | `not_observed_live` (acknowledged or not: Phase 6C.3), `observation_only` (Phase 6C.3), `missing_timestamp`, `negative_interval`. Outstanding: eligible, not acknowledged, timing observed live | B |
| **T3** | Acknowledgement → preparation start | Requirement | Portal | Preparation tracked | `corrected`, `missing_timestamp` | B |
| **T4** | Preparation start → **first** readiness | Requirement | Portal | Preparation tracked | as T3 | B |
| **T5** | Preparation start → **full** readiness | Requirement | Portal | Preparation tracked | as T3 | B |
| **T6** | Item fully ready → **first** collection | Item | Portal | Modes `full`, `takeaway` | `readiness_not_tracked`, `before_full_readiness`, `corrected` | B |
| **T7** | Item fully ready → **full** collection (left the pass ≥ active) | Item | Portal | Modes `full`, `takeaway` | as T6 | B |
| **T8** | First collection → **first** service | Item | Portal | Mode `full` | `served_without_collection`, `corrected` | B |
| **T9** | First collection → **full** service | Item | Portal | Mode `full` | as T8 | B |
| **T10** | Per service event: oldest portion in hand → served or handed over (FIFO) | Service event | Portal | Mode `full` | `corrected` | B |
| **T11** | Item fully ready → first takeaway **handover** | Item | Portal | Mode `takeaway` | as T6 | B |
| **T12** | **End to end**: first observation of the send → item fully served or handed over | Item | Portal | Any recorded mode | `observed_late`, `corrected` | B |

**Item fully ready** = the latest `ready_at` across the item's counted requirements, only when every counted requirement is at a real station, tracks preparation and is ready.

**Service eligibility (T6–T12, Phase 6C.4):** an item whose counted work includes an Observation Only requirement (recorded mode, not the current setting) is excluded from T6–T11 as `observation_only`; an item imported after the fact (historical) on which no staff action and no service event was ever recorded is excluded as `not_observed_live`. T12 excludes them as `observed_late` (no live first observation) or by the same reason. Late-observed work that staff did act on live stays in every T metric: its own portal times are live evidence.

**Missing evidence, partial and cancellations (all T):** a step not started is outside the population; started and not finished is outstanding; finished with no usable start is excluded by reason. A fully cancelled item (active 0) is outside every T metric, so a cancelled pending item is not "waiting for acknowledgement". A partly cancelled item uses its active quantity for "full" thresholds.

**Overnight:** durations cross midnight naturally (T12 23:50:05 → 00:10:05 = 1,200 s).

**T10 FIFO rule:** each `collected` event adds a portion batch with its time; a `returned` event removes the oldest portions; each `served` or `handed_over` event takes the oldest portions in hand, and its sample is (event time − time of the oldest portion taken).

**Worked example** (`test_a_normal_order_reconciles_volume_stages_and_durations`): send 12:00:00, observed 12:00:05 (eligibility). HOT acknowledges 12:01:05 (60 s) and BAR 12:00:35 (30 s): T2 n = 2, average 45.0, median (rank 1 of 2) 30, P90 60. Nasi ready 12:10:05, collected 12:12:05 (T6 120 s), served 12:14:05; end to end 12:00:05 → 12:14:05 = 840 s. T1 is excluded `clock_unverified` (no clock record).

**Partial example** (`test_partial_preparation_collection_and_service_by_different_people`): Sate × 3, first ready 14:05:05, ready 14:09:05; collected 2 at 14:10:05 and 1 at 14:12:05; served 1 at 14:11:05 and 2 at 14:15:05. T4 240, T5 480, T6 60 (first), T7 180 (full), T8 60, T9 300, T10 samples 60 and 300.

**Reconciliation:** T4 ≤ T5 per requirement; T6 ≤ T7 and T8 ≤ T9 per item; n + excluded + outstanding ≤ live population.

---

## 6. Quality metrics

All rates: `{numerator, denominator, rate}`, rate rounded to 4 decimals, `null` when the denominator is 0.

### Q1 Acknowledgement compliance: `Q1_ack_compliance` (cohort, grade B)

| | |
|---|---|
| Definition | Share of live, counted, visible requirements acknowledged within the threshold |
| Numerator | T2 samples ≤ threshold |
| Denominator | T2 samples (on time + late) + still unacknowledged and older than the threshold at `asOf` (`overdue_open`) |
| Threshold | **Without the `ack_thresholds` option** (6C.1 behaviour, kept for the reference comparison): a report parameter, default `kitchen.monitor.ack.overdue_seconds`, labelled as not the threshold in force. **With it (the 6C.2 dashboard):** the overdue threshold **in force at the requirement's station when the work became eligible** (`AckThresholds`: station value, else system value, else the configured default; from `kitchen_setting_changes` and `kitchen_settings`). `threshold_seconds` is then null and `threshold_basis` says "setting history"; without history tables, "reference target: the configured defaults". A change of the configured defaults themselves is not recorded and is assumed to have always applied (disclosed). |
| Extra output (recorded mode) | `acknowledged` (on time + late), `within_warning` (acknowledged within the warning threshold in force), `thresholds` (defaults, whether history exists, the changes for the stations in scope) |
| Exclusions | T2 exclusions are outside both numerator and denominator. **Phase 6C.3:** unacknowledged work whose timing was not observed live (historical import, outside coverage, replayed, unavailable) and every Observation Only requirement are T2 exclusions, so they are never `overdue_open` |
| Example | 60 s and 30 s with a 300 s threshold: 2 / 2. Recorded mode: BAR changes to 60 s overdue at 14:00; 120 s at 12:00 is on time, 120 s at 15:00 is late (AnalyticsAcceptanceTest: 2 / 5) |

### Q2 Preparation completion: `Q2_preparation_completion` (cohort, grade B)

Ready requirements ÷ live, counted, visible requirements that track preparation, as of `asOf`. Acknowledgement-only work is outside. **Phase 6C.4:** a tracked requirement whose timing was not observed live (historical import, outside coverage) and on which no staff action was ever recorded (no acknowledgement, start or readiness) is outside the denominator, counted in `excluded.not_observed_live`; it still counts in the volumes (V3–V6). Example: a partly cancelled item still preparing → 0 / 1. Unrecorded workflow and no preparation start → not tracked → 0 / 0, rate `null`.

### Q3 Collection completion: `Q3_collection_completion` (cohort, grade B)

Items whose left-the-pass quantity ≥ active ÷ live, fully visible items with mode `full` or `takeaway`. **Phase 6C.4:** items with Observation Only work (`excluded.observation_only`) and historical items with no recorded staff action or service event (`excluded.not_observed_live`) are outside numerator and denominator.

### Q4 Serving completion: `Q4_serving_completion` (cohort, grade B)

Items with served_total ≥ active ÷ live, fully visible items with a recorded mode. **Phase 6C.4:** the same two exclusions as Q3 (`excluded` map), outside numerator and denominator. Example: Ayam fully served, Ikan returned and withdrawn → 1 / 2 = 0.5 (a withdrawn item was not served).

### Q5 Cancellation: `Q5_cancellation` (cohort, grade A)

Lines with sent > 0 and active = 0 ÷ lines with sent > 0 (fully visible). `partly_cancelled_lines`: active > 0 and cancelled > 0, reported beside it, never in the rate. Example: cancelled before acknowledgement, cancelled 2 of 3 after start, cancelled after collection, voided bill → 3 / 4 = 0.75, partly 1. The stage at cancellation is in V7 (`cancelled` per station) and V8 `excess_left`.

### Q6 Missing kitchen records: `Q6_missing_kitchen_records` (window by bill, grade A)

| | |
|---|---|
| Definition | Share of bills opened in the window with a system-detected missing kitchen record |
| Numerator | Distinct `quinos_sales_id` of exceptions with codes `Coordination::MISSING_RECORD_CODES`, status not `rejected` or `auto_cleared`, `subject_at` in the window, not merged, created ≤ `asOf` |
| Denominator | `kitchen_bill_snapshots` with `source_opened_at` in the window, first seen ≤ `asOf` |
| Evidence | System detection only. **Never combined with Q6b.** A missing record is never a claim about paper printing. |
| Example | Bills 5020 (two findings), 5021 (confirmed), 5022 (auto-cleared: the record appeared) of 3 bills → 2 / 3 |
| Limitation | Status is the current status (grade C for the status filter) |

### Q6b Staff-reported incidents: `Q6b_staff_reported_incidents` (window by `reported_at`, grade C)

Manual incidents (`origin = manual`) by category. A staff statement, shown beside Q6, never added to it.

### Q7 Recovery requests: `Q7_recovery_requests` (cohort, grade A)

Recovery attempts on the cohort's sends requested ≤ `asOf` ÷ V2. Also `handed_off` and `outcome_unknown`. The rate can exceed 1 (several attempts per send). Example: two attempts on one send → 2 / 1 = 2.0. **Scope (Phase 6C.2):** under a station scope only attempts of recovery cases at stations in scope count (a case belongs to one station, at send time). Q8 follows the same rule. Example: a HOT + BAR send with one BAR recovery: whole kitchen 1, HOT viewer 0.

### Q8 Recovery receipt reported: `Q8_recovery_receipt_reported` (cohort, grade C)

Attempts with `receipt_reported_at ≤ asOf` ÷ attempts handed off. **Staff statement, not printer confirmation** (labelled). Example: 1 / 2.

### Q9 Exception recurrence: `Q9_exception_recurrence` (window by `first_observed_at`, grade A)

Exceptions first observed in the window with `recurrence_count > 0` ÷ exceptions first observed in the window (not merged). Example: 1 / 6.

### Q10 Monitoring coverage: `Q10_monitoring_coverage` (window, grade A)

Per collector stream: covered seconds ÷ elapsed seconds of the window (up to `asOf`). An open period runs to the stream's `last_success_at`. A stream with no period in the window is absent (not monitored at all). Example: covered 00:00–12:00 and 13:00 → last success at midnight = 23 h of 24 → 82,800 s, 0.9583.

### Q11 High-confidence matching: `Q11_high_confidence_matching` (cohort, grade A)

Fully visible items with link confidence `high` ÷ fully visible items (V3 − V3a). `linked` beside it. A low-confidence match (table only, after a move) is uncertain identity. Example: two reliable lines and one table-only match after a move → 2 / 3.

### Q12 Unresolved investigations: `Q12_unresolved_investigations` (window by `subject_at`, grade C)

Count of exceptions in status `open` or `investigating`, with the oldest `first_observed_at`. **Current status** (labelled): exceptions keep no status history by time.

### Q13 Handler attribution basis: `Q13_handler_attribution_basis` (cohort, grade A as a count of bases)

Service events by `handler_basis`: `self_reported`, `selected_on_shared_screen`, `supervisor_recorded`, `not_recorded`. Shows how much of the service record is self-reported or selected. **A selection on a shared screen is not verified performance**; no metric uses a handler's identity.

### Q10b Monitoring interruptions: `interruptions()` (window, grade A; Phase 6C.2)

Per collector stream: the stretches of the elapsed window (up to `asOf`) not covered by any coverage period, each with from, to and seconds. An open period runs to the stream's `last_success_at`, as in Q10. A stream with no period at all is one interruption over the whole elapsed window. **Identity:** Q10 covered seconds + Σ Q10b seconds = elapsed seconds, per stream. Example: covered 00:00–12:00 and 13:00 → last success at 24:00 → one interruption 12:00–13:00, 3,600 s.

### Q14 Exceptions by type: `exceptionsByCode()` (window by `first_observed_at`, grade A for counts, C for "open now"; Phase 6C.2)

Exceptions first observed in the window, not merged, created by `asOf`, by code, with the catalogue title, the total, how many are **active now** (current status) and, when proven, how many were **active at the end of the period** (`active_at_end`, status at min(window end, `asOf`), from the last status event — `created`, `status_changed`, `reopened`, `auto_cleared` — before that moment). `history` reports `statusHistoryCheck()`: every exception has a `created` event, each status event starts from the previous status, and the replay ends at the stored status. If any exception of the period fails, `active_at_end` is null for every code and `status_basis` says "current status only". Grouping records (`ExceptionCatalogue::GROUP_CODES`, bursts and probable causes) are not exceptions of their own and are left out. Whole kitchen only (no station scope). Example: two missing-ticket exceptions (one resolved) and one stale-station exception → missing 2 (active now 1), stale 1; total 3.

### Q6 and Q6b by day: `oversightByDay()` (Phase 6C.2)

Q6 (distinct bills with missing kitchen records, by `subject_at`) and Q6b (staff-reported incidents, by `reported_at`) per operational day, every day of the window listed. Two series, never added together: Q6 is system-detected, Q6b a staff statement. A bill with records missing on two days counts on both days; the window figure Q6 counts it once. **Never described as a printer failure.**

---

## 7. Activity metrics (activity basis, grade B)

Window: events with timestamp ≥ window start and < min(window end, `asOf` + 1 s). No scope (supervisor reports only).

| Id | Definition | Source | Grain |
|---|---|---|---|
| `A1_acknowledgements` | Work items acknowledged in the window, per station | `kitchen_work_items.acknowledged_at`, `assignment ≠ ignored` | Station |
| `A2_preparation_starts` | Preparation starts | `prep_started_at` | Station |
| `A3_first_readiness` | First readiness | `first_ready_at` | Station |
| `A4_full_readiness` | Full readiness | `ready_at` | Station |
| `A5_service_events` | Service events per type (count) | `kitchen_service_events.created_at` | Event type |
| `A6_service_quantity` | Quantity per item key per event type | same | Item key × event |
| `A7_recovery_attempts` | Recovery attempts requested | `kitchen_recovery_attempts.requested_at` | Attempt |
| A8 (`recoveryByStation()`, 6C.2) | Recovery attempts requested in the window (up to `asOf`), by the station of their case (station at send time), with how many were recorded as outcome unknown by `asOf`. Scoped: each attempt belongs to one station, so a scope keeps only its own | `kitchen_recovery_attempts` ⋈ `kitchen_recovery_cases.station_key` | Station |

Activity counts include follower work items (a modifier routed to a station is work at that station) and are therefore **not** comparable with V4. Corrections are not replayed in activity (an event is activity when it happened). Example (overnight): acknowledgement and readiness on day D, collection and service on day D+1.

## 8. Reconciliation checks (cohort)

| Id | Meaning | Expected |
|---|---|---|
| `R1_stage_identity_breaks` | Items where sent ≠ cancelled + not_left + served_total + in_hand + return_pending + withdrawn − excess_left | 0 |
| `R2_inconsistent_service_counters` | Items with a negative in-hand or return-pending quantity | 0 |
| `R3_service_counter_replay_mismatches` | Service lines whose stored counters differ from the event replay (checked when no event is after `asOf`) | 0 |

A non-zero value is reported, never hidden. See [analytics-reconciliation.md](analytics-reconciliation.md).

## 9. Metrics that cannot be calculated reliably (grade N)

| Requested figure | Why not | What is offered instead |
|---|---|---|
| Physical printing success of kitchen tickets | The portal cannot see a printer | Missing kitchen records (Q6), staff incidents (Q6b), recovery receipts reported (Q8, staff statement) |
| Send → first observation without clock evidence | Terminal clocks can be minutes off | T1 only with a verified offset; otherwise excluded `clock_unverified` |
| Results by Quinos business date | Not stored locally | Send date (with a day start parameter) |
| Preparation and readiness for acknowledgement-only work | Not recorded | Acknowledgement only (T2, Q1) |
| Staff performance | Handler identity is self-reported or selected, not verified | Handler basis (Q13); no staff ranking |
| Historic status of an exception at a past date | No status history | Current status, labelled |
| Readiness quantity as of a past moment | `qty_ready` is a current value | Status from timestamps |
| Whether a no-preparation rule excluded a line at the time | Rules have no history | Recorded workflow mode |
| Food quality, waste, customer satisfaction | Not recorded | Returns and complaints (Phase 6B records), counted as events |

---

## 10. Live attention (L1–L8, Phase 6C.2)

`KitchenMetrics::attention(scope, now)`. **The current position, never a figure of a selected period.** Horizon: the sends of yesterday and today (Asia/Jakarta operational days), read as of `now`, from the same cohort facts as every cohort figure. Station figures follow the scope. An item-level stage (L5, L6) needs every station of the item visible, as in the cohort figures.

| Id | Definition | Scope | Grade |
|---|---|---|---|
| `L1_open_exceptions` | Exceptions in an active status, not merged, group codes excluded | Whole kitchen only (null under a scope) | C (current status) |
| `L2_unresolved_incidents` | Staff-reported (`origin = manual`) incidents in an active status: count and the oldest 10 | Whole kitchen only (null under a scope) | C |
| `L3_recovery_outcome_unknown` | Recovery attempts in status `outcome_unknown`: count and oldest | By case `station_key` | C (staff statement) |
| `L4_awaiting_acknowledgement` | Pending counted, visible requirements with timing basis `observed` or `scheduled`, eligible by `now`, whose item is active and still owed. Counts requirements, distinct sends (`orders`), `warning` (waiting longer than the station's warning threshold, up to its overdue threshold), `overdue` (longer than the overdue threshold) and `oldest_eligible_at`. The thresholds are each station's **current** ones (as the Live Monitor applies them now), listed in `thresholds` with `threshold_basis`. A pending requirement whose timing could not be observed (outside monitoring coverage, or unavailable) is **not** waiting: it is counted as `excluded_historical` | Requirements in scope | B |
| `L5_ready_awaiting_collection` | Fully visible items in mode `full` or `takeaway` whose tracked counted requirements are all ready, whose quantity that left the pass is less than the active quantity, and that are still owed | Full visibility | B |
| `L6_collected_awaiting_service` | Items with food in hand (collected − served − returned > 0), with the oldest last collection time | Full visibility | B |
| `L7_longest_outstanding` | Sends whose V10 outcome is `outstanding`: count, and the oldest 10 by first observation with order number, table, order type and current stage | Visible sends | B |
| `earlier` (L8) | Station requirements sent **before the horizon** (send time before yesterday, or no send time and first observed before yesterday) that are still `pending`: not ignored, not an observer, not Observation Only (Phase 6C.3), active quantity not seen as 0. Counts requirements, sends, the oldest eligibility (observed or scheduled timing) and `not_observed` (timing outside coverage). Never cleared by the date boundary | Requirements in scope | C (current status) |

Rules:

- A fully cancelled item (active 0) is in none of L4–L7.
- Observation Only work (recorded work mode `observation`) owes no acknowledgement: it is never in L4 or L8 (Phase 6C.3).
- L4–L7 never claim a cause. A send outstanding for a long time may be unrecorded service, not late food.
- L7 count = V10 `outstanding` for a window of yesterday and today as of the same moment (checked by simulator S58).
- **Earlier-work view** (`/kitchen/analytics/earlier`): `outstandingWork()` (the same L4–L7 rules) over the sends of the 30 days before the horizon, up to 50 orders, and L8 for any age.

## 11. Coordination metrics (X1–X3, Phase 6C.3)

`KitchenMetrics::coordination()`, used by the Expo and Multi-Station Coordination report. One pass over the cohort facts,
the same facts and scope rules as every cohort figure.

| Metric | Definition | Unit | Grade |
|---|---|---|---|
| `X1_multi_station_items` | Live (active quantity > 0), fully visible items whose counted requirements are at **two or more real stations** (station key > 0). One logical item, counted once; its station work stays per station in V4, never added to it | Items | A |
| `X1a_partly_visible_items` | The same, but only partly visible under a station scope: counted apart, their other stations not described | Items | A |
| `X2_readiness_spread` | For an X1 item: first station ready → last station ready (`ready_at`, portal clock). Duration output (§2). Excluded `readiness_not_tracked` (a station that records no preparation: Acknowledgement or Observation Only) and `corrected`. Outstanding: not ready at every station as of `asOf` | Seconds | B |
| `X3_station_combinations` | X1 items by their set of stations (station keys ascending, joined by `+`) | Items | A |

The `states` output (`multi`, `single`) are the cohort states of the items prepared at several stations and at one, for
the "one station or several" comparison (T7, T12, V10 through `groupFigures()`).

## 12. Report groupings (Phase 6C.3)

`KitchenMetrics::cohortGroups()` returns the cohort state of each group of facts from one pass (same facts, rules and
context as `cohort()`); `groupFigures()` gives a group's dictionary figures (without the window-level V2b and V2c). The
Kitchen Reports group by item, category, send hour, send or business day and bill. A group holding every fact gives
exactly the `cohort()` figures (tested). With a report filter (option `restricted`), the whole-kitchen figures that no
fact describes (V3b, V3c, V2b, V2c) are null, as under a station scope.
