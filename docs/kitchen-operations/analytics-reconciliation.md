# Kitchen analytics: reconciliation (Phase 6C.1, extended in Phase 6C.1A)

How the analytics figures are proven to add up, which synthetic scenarios prove it, and which figures cannot be calculated reliably. Definitions: [analytics-metric-dictionary.md](analytics-metric-dictionary.md). Architecture: [analytics-architecture.md](analytics-architecture.md).

---

## 1. Method

- **Isolated synthetic fixtures.** `tests/Support/KitchenAnalyticsFixture.php` builds each scenario in the isolated test databases (SQLite, the kitchen migrations, three stations HOT, BAR and PASTRY). No simulator data, no local Quinos copy, no MariaDB.
- **Expected values are computed by hand**, next to the fixture in the same test, with the arithmetic written in a comment. They are never read back from the implementation.
- **Every cohort result is also checked against the identities** (section 2) by one helper, `assertReconciles`, for every item key.
- **The dataset runs in chunks of two sends**, so the chunk boundary is crossed in every multi-send scenario.
- **Service records are written like the real actions write them:** an append-only event per action, and the stored counters moved by the same rule as `ServiceActions` (a correction sets them to its `after` values). The replay check (R3) therefore compares two independent paths.

`tests/Feature/Kitchen/AnalyticsReconciliationTest.php`: **16 tests, all passing**. From Phase 6C.1A every scenario in it is also compared with the frozen Phase 6C.1 calculation (section 6), which brings it to 260 assertions.

## 2. Identities

| Id | Identity | Grain | Where checked |
|---|---|---|---|
| **R1 stage identity** | sent = cancelled + not_left + served_total + in_hand + return_pending + withdrawn − excess_left | Item (logical item) and item key | `KitchenMetrics::cohort()` per item (output `R1_stage_identity_breaks`); test helper per key |
| **Quantity split** | sent = active + cancelled | Item key | Test helper |
| **Served total** | served_total = served + handed_over + direct | Item key | Test helper |
| **R2 consistent counters** | in_hand ≥ 0 and return_pending ≥ 0 | Item | Output `R2_inconsistent_service_counters` |
| **R3 replay** | stored service counters = replay of the service events (when no event is after `asOf`) | Service line | Output `R3_service_counter_replay_mismatches`; tamper test |
| Lines | all kitchen lines = V3 + V3b + V3c (unscoped) | Send | Multi-station test |
| Stations | Σ V7 statuses of a station = V4 of that station | Station | By construction (one loop) |
| Modes | Σ V9 = V3 − V3a | Cohort | By construction |
| Bills and sends | V1 ≤ V2 | Cohort | Additional-send test |

**Why R1 holds.** With left = collected − released + direct and in_hand = collected − served − returned (served including handovers), every portion of an item is in exactly one of: cancelled (never active), not yet left the pass, served (at the table, handed over or direct), in a runner's hand, returned and awaiting a decision, or withdrawn. Food that left beyond the active quantity (cancelled after collection) appears in in_hand and is offset by excess_left, so it is visible but never counted twice.

**Observed values.** R1 = R2 = R3 = 0 in all 16 tests, over the simulator database (records written by the real workflow code: 60 bills, 75 sends, 85 lines) and in every benchmark window up to 400 days (120,000 sends). The only non-zero values were deliberate: the tamper test sets a stored counter that no event explains and expects R3 = 1.

## 3. Scenarios

| Required scenario | Test | Key expectations (hand-computed) |
|---|---|---|
| Normal order | `test_a_normal_order_reconciles_volume_stages_and_durations` | V1 1, V2 1, V3 2; T2 {60, 30}: n 2, avg 45.0, median 30, P90 60; T12 300 and 840; T1 excluded `clock_unverified`; Q1 2/2 |
| Multi-station and shared items | `test_a_multi_station_item_is_one_customer_line_and_followers_are_never_counted` | Platter at HOT and BAR is 1 line, V5 sent 2 (once), V6 HOT 2 and BAR 2; modifier and instruction are followers (V3b 2); void send V3c 1; modifier work item not a requirement; T6 from the later station's readiness |
| Independent release, partial preparation and service, different collectors and servers | `test_partial_preparation_collection_and_service_by_different_people` | T4 240 (first ready) vs T5 480 (full); T6 60 (first) vs T7 180 (full); T8 60, T9 300; T10 FIFO samples 60 and 300; Q13 2 self-reported, 2 selected on a shared screen |
| Direct service, takeaway | `test_direct_service_and_takeaway_handover_are_separate_quantities` | Kopi: direct 2, collected 0; Mie: handed over 1, served 0; V9 direct 1, takeaway 1; T11 300; T6 only for the takeaway item; T8 none |
| Returns and withdrawals | `test_returns_and_withdrawals_keep_every_portion_accounted_for` | Ayam: collected 3, returned 1, released 1, served 2, in hand 0, owed 0; Ikan: returned and withdrawn, owed 0; Q4 1/2; T10 240 (the return took the oldest portion) |
| Additional sends, confirmed and ambiguous transfers | `test_additional_sends_and_transfers_stay_with_the_bill_at_send` | V1 2, V2 3, V3 3 (bills at send, not where they moved); Q11 2/3 (table-only match after a move is not high confidence) |
| Cancellation at every stage | `test_cancellations_at_every_stage` | Cancelled 1, 2, 1, 2 (voided bill) per item; V7 HOT {cancelled 3, preparing 1}; Q5 3/4, partly 1; cancelled after collection: in hand 1, excess 1, owed 0; no T2 outstanding for a cancelled pending item |
| Missing KDS records, paper-only orders, recovery, staff reports, coverage, open investigations | `test_missing_records_staff_reports_recovery_coverage_and_open_investigations` | Q6 2/3 (same bill counted once; auto-cleared excluded; next day's bill outside); Q6b by category, never added to Q6; Q9 1/6; Q12 3; Q10 82,800 s, 0.9583; Q7 2/1, Q8 1/2, outcome unknown 1 |
| Missing timestamps, terminal clock, historical imports, interrupted observation | `test_untrustworthy_times_are_excluded_by_reason_never_replaced` | T1 only for POS1 with band 4 s: 15 s; POS2 no clock and POS3 band 120 s → `clock_unverified` 2; late observation 1. T2 exclusions: missing eligibility 1, imported outside coverage (`not_observed_live`) 1, negative interval 1; T12 excluded `observed_late` |
| Overnight orders, cohort vs activity, as-of | `test_an_overnight_order_belongs_to_its_send_date_and_activity_to_each_event_date` | Send 23:50 → cohort day D (T12 1,200 s); the next day's cohort is empty; activity: acknowledgement and readiness on D, collection and service on D+1; as of 23:59:59 the replay shows nothing collected (T6 outstanding 1) |
| Supervisor corrections | `test_supervisor_corrections_are_excluded_from_durations_and_counters_replay_exactly` | Reopened work: T5 excluded `corrected`; corrected service: T6 excluded `corrected`, served_total 2 (the correction is the record); a stored counter changed by hand → R3 = 1 |
| Mixed units, restricted visibility | `test_mixed_units_and_restricted_station_visibility` | Beef 0.5 (kg) and soup 2 stay separate keys, no total; HOT scope: soup not described, platter partly visible (no customer quantity, V6 HOT only), V3 2, V3a 1; V3b `null` under a scope |
| Unrecorded policies (old records) | `test_unrecorded_policies_are_not_filled_in_from_the_current_configuration` | V9 `not_recorded` 1 (the other item's service line records its mode); no preparation duration; Q2 0/0 → `null` |
| Percentile method | `test_one_percentile_method_nearest_rank` | 10..100: median 50, P90 90, P95 100; 1..20: 10, 18, 19; n 0 → all `null`, never 0 |
| Windows | `test_windows_are_asia_jakarta_days_and_reject_bad_input` | Two days = 172,800 s; day start 04:00 puts 03:59:59 on the previous date; a reversed window is refused |
| Safety | `test_calculations_read_the_application_database_only_and_never_write` | Every query of cohort, oversight and activity is a `SELECT` on `mysql` |

**Paper-only orders and missing KDS records.** An order that reached the kitchen only on paper (no kitchen record in Quinos) has no send in the local store, so it cannot be part of a cohort. It appears only as a system-detected missing record (Q6) or a staff incident (Q6b). The scenario above covers both and shows they are never combined.

**Interrupted collection.** A collection interrupted by a collector outage shows as a coverage gap (Q10) and late observations (V2a, T1 and T12 exclusions `observed_late`); both are covered above.

**Historical imports.** Work items imported outside coverage have a timing basis other than observed, so T2 excludes them (`not_observed_live`); sends observed late are excluded from T1 and T12.

## 4. Figures that cannot be calculated reliably

| Figure | Reason | Instead |
|---|---|---|
| Kitchen ticket physically printed | The portal cannot see printers | Q6 (system-detected missing records), Q6b (staff reports), Q8 (staff statement) |
| Send → observation without terminal clock evidence | Terminal clocks drift | T1 excluded `clock_unverified` |
| Results by Quinos business date, for bills collected before migration `2026_12_31_000001` | Not recorded for them (no backfill without approval) | Disclosed as `V2c`; send date, labelled |
| Preparation durations for acknowledgement-only work | Not recorded | T2 and Q1 only |
| Readiness quantity at a past moment | `qty_ready` is a current value | Status from timestamps as of `asOf` |
| Exception status at a past moment | No status history | Current status, labelled (Q6 filter, Q12) |
| Whether a no-preparation rule applied at the time | Rules have no history | Recorded workflow mode |
| Verified staff performance | Handlers are self-reported or selected | Handler basis counts (Q13) |
| Cross-item quantity totals | No unit recorded | Per item key only |
| Acknowledgement threshold in force at the time | No threshold history | Threshold as a report parameter, labelled |

## 5. Running the reconciliation

```
php artisan test --filter=AnalyticsReconciliationTest
```

On the simulator database (records written by the real workflow code), the scratch script used in this phase printed R1 = R2 = R3 = 0 with V1 60, V2 75, V3 85, V3b 6, V3c 4, modes full 81, direct 1, takeaway 1, not recorded 2, and Q6 1/62. The simulator acts instantly, so its durations are 0 s and are not meaningful.

## 6. Phase 6C.1A: the optimised calculation against the Phase 6C.1 calculation

**Method.**

- **The reference.** The Phase 6C.1 `AnalyticsDataset` and `KitchenMetrics` are kept unchanged in `tests/Support/AnalyticsReference` (namespace `Tests\Support\AnalyticsReference`, marked FROZEN).
- **The comparison.** `Tests\Support\AnalyticsEquivalence` runs both on the same data and compares the complete results with `assertSame` after sorting keys: strict types, so `2.0` is not `2`, and every figure, exclusion reason and per-station breakdown is included. It also merges the per-day states of the same window and requires exactly the direct figures.

| Where | What is compared | Result |
|---|---|---|
| `AnalyticsReconciliationTest` (all 16 scenarios) | Every `cohort()` result the tests compute, and its per-day merge | identical |
| `AnalyticsEquivalenceTest` (seeded random history, 6 days, 132 sends) | 84 cohort comparisons: four windows (one day, another day, four days, six days); three as-of moments (mid-period, the next morning, weeks later); chunk sizes 1, 3 and 500; three station scopes; other parameters (acknowledgement threshold 120 s, clock tolerance 100 s). Also 12 activity and 12 oversight comparisons | identical |
| `BusinessDateAnalyticsTest` | A 04:00 portal-operational-day cohort against the reference with the same day start | identical |
| Benchmark (synthetic SQLite, 120,000 sends) | 1, 7, 30, 90 and 400 days: cohort, activity, per-day merge | identical in every window (`equal_to_reference: true`, `differences: []`) |

A deliberate one-character defect, `>=` changed to `>` in Q3, failed the random comparison at once, so the comparison does detect differences. The file was restored.

**Scenarios in the random history.** Each scenario is generated together with the others, so they also meet inside one chunk:

- mixed station responsibilities: observers, ignored, unassigned, acknowledgement-only and unrecorded roles and modes;
- partial quantities: half portions, partial sales voids, partial collection;
- shared bills and lines: additional sends, modifiers, instructions, void-send lines;
- direct service and takeaway handovers;
- returns with release or withdrawal;
- supervisor corrections and reopened work;
- cancellations: line voids and voided bills;
- missing data: unlinked lines, no eligibility time, no send time, no terminal, removed sales lines, weak links;
- late-arriving evidence: sends first observed after every as-of moment, service events two days later;
- negative intervals;
- cross-midnight sends: 23:40–23:59, with work after midnight;
- transfers;
- coverage periods; exceptions and incidents;
- clock evidence, one terminal within tolerance and one too wide;
- recovery attempts;
- a service record whose kitchen line is gone.

The business-date scenarios are new behaviour with no 6C.1 counterpart. Their expected values are worked out by hand in `BusinessDateAnalyticsTest` (overnight sends, a missing date, a date learnt after `asOf`, a date changed after the send, a transferred item) and `BusinessDateCollectorTest`.

**Intentional differences.** Each is listed; any other difference is a defect.

| # | Difference | Effect on figures |
|---|---|---|
| 1 | `window.day_definition` added (the day label) | New key only; removed before comparing |
| 2 | `V2c_sends_without_business_date` | Present only in business-basis results, which 6C.1 did not have |
| 3 | V5 label and `linked` come from the item's lowest kitchen line id. 6C.1 used the first fact processed, which can depend on the chunk size when one item has lines with different descriptions | 0 differences observed in every comparison; now deterministic |
| 4 | Item links are read ordered by link id. 6C.1 did not order them, so the database decided which of two active item links of one line came first | 0 differences (one active item link per line in all data); now deterministic |
| 5 | Activity service quantities are summed in SQL as integer thousandths per event and item, instead of per service line in PHP | Identical for quantities stored in thousandths (the column is `decimal(12,3)`); 0 differences |
| 6 | Recovery attempts are counted per send, in one grouped query per chunk | Same totals; makes per-day states possible |
| 7 | **Phase 6C.2:** `V10_order_completion` added | New key only; removed before comparing |
| 8 | **Phase 6C.2:** under a station scope, Q7 and Q8 count only recovery cases at stations in scope. 6C.1 counted every case of a visible send, including another station's: a leak of that station's information | Unscoped results identical; scoped Q7/Q8 removed before comparing, and checked by hand in `AnalyticsDashboardTest` (a HOT viewer of a HOT + BAR send with a BAR recovery: 0, whole kitchen: 1) |
| 9 | **Phase 6C.2 acceptance:** Q1 against the thresholds in force at the time (`ack_thresholds` option, used by the dashboard) adds `within_warning`, `acknowledged` and `thresholds`, and sets `threshold_seconds` to null | Opt-in: without the option Q1 is unchanged and equals the reference. Recorded mode checked by hand (`AnalyticsAcceptanceTest`) and against the analytics scenario's own plan (57 checks) |

**Unexpected differences: 0.**
