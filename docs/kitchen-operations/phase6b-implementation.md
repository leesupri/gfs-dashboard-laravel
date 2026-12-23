# Phase 6B implementation: collection, runner and serving management

Status: **committed as `7991c19` (not deployed). The acceptance refinements and the MariaDB concurrency verification of 2026-12-23 (section 20) are local, uncommitted, awaiting review.** This is development only:

- no production connection, no Quinos write and no Quinos configuration change;
- no printer command;
- no change to `.env`, the release version, Recipe Studio, Microsoft Graph, the Report Cache or the existing reports;
- no permission was granted to any real account;
- production activation flags stay off;
- the disposable MariaDB database `gfs_kitchen_conc_disposable` was reset once, with approval, for the acceptance verification (section 20.4); no other database was reset.

Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

Phase 6B records what happens to ready food after the station is done: **who collected it from the pass, who served or handed it over, what came back and why**. Every one of these is a staff action recorded in the portal. Nothing is inferred from payment, bill closure, elapsed time, source cleanup or a Quinos bump, and nothing is written to Quinos.

| | |
|---|---|
| Baseline before this phase | 797 tests (796 passed, 1 skipped), 8,902 assertions; simulator 123 checks; build OK |
| After this phase | **828 tests: 827 passed, 1 skipped (9,495 assertions)**; simulator **154 checks, 0 failed** (S45–S56 add 31); build OK |
| After the acceptance refinements (2026-12-23) | **836 tests: 835 passed, 1 skipped (9,672 assertions)**; simulator **159 checks, 0 failed**; build OK; MariaDB verification after one approved reset, one defect fixed (section 20) |
| Migration | one new kitchen migration: two nullable columns on `kitchen_work_items` and two new tables. Applied locally by hand as **batch 26** (section 10) |
| Permissions | nine new `kitchen.service.*` permissions, plus `kitchen.service.direct_override` from the acceptance refinements. **None is granted to anyone** (sections 8 and 20.1) |
| Out of scope | management dashboards, XLSX reports, staff rankings, inventory, waste classification, replacement orders, printing, production activation. Phase 6C has not started. |

Contents:

1. Scope and safety
2. Phase 6A refinements
3. Architecture
4. Workflows and states
5. Quantities
6. Staff identity
7. Screens
8. Security and permission matrix
9. Returns, corrections, cancellations and bill movements
10. Data model and migration
11. Concurrency
12. Exception Centre
13. Order Investigation
14. Simulation and tests
15. Performance
16. Screenshots
17. Business decisions
18. Limitations
19. Files
20. Acceptance refinements and MariaDB verification (2026-12-23)

---

## 1. Scope and safety

- **Application database only.** Pages, feeds, actions and the checker read local snapshots, work items and the new service tables. Tests (`DB::listen`), simulator S56 and the performance runs record **0 queries on any non-application connection**.
- **Writes only the service ledger.** An action writes one service line row (created at the first action, then updated with an optimistic version), one append-only service event per item and one Security Audit row per request. It never changes a work item, a station event or a Quinos row.
- **Nothing is inferred.**
  - Collection and service are never derived from payment, bill closure, elapsed time, cleanup or Quinos bumps.
  - A closed bill with food still in hand stays "collected, not served" (simulator S45 checks the bill is still open when food is served, and vice versa).
- **No time alert without approval.** The two time-based findings (ready awaiting collection, collected awaiting service) are off until a threshold is approved (section 12). The colours on the screens use proposed thresholds and are visual only.
- **Collection load is unchanged.** Feeds reuse what the collector already stores.

## 2. Phase 6A refinements

These were requested before the 6B work proper.

| Refinement | What changed |
|---|---|
| Exact Outstanding count | `ExpoFeed` computes one set of groups for the main board and the Outstanding view (`outstanding.total`). A send whose items are all cancelled, or that was fully collected and served, is not outstanding. The old `beyond_boundary_sends` count, which counted fully cancelled sends, is gone. Test: `the_expo_outstanding_count_is_exact_and_dispatched_or_cancelled_groups_leave`. |
| Missing-record hold explained and linked | The conservative hold stays. The group now says why ("Held: a sales line of this bill has no kitchen record …") and lists the blocking exception references. Each reference links to the Exception Centre case when the viewer holds `kitchen.exceptions.view`; otherwise it says "ask a supervisor". |
| Polling limits | Unchanged. No caching was added. |

## 3. Architecture

```mermaid
flowchart LR
    Q[(Quinos<br/>read-only)] -->|collector| S[(Local snapshots)]
    S --> W[Station work items<br/>Phases 3–5A]
    W --> C[Coordination<br/>Phase 6A: what is releasable]
    C --> L[ServiceLedger<br/>position per item]
    E[(kitchen_service_events<br/>append-only)] --> L
    SL[(kitchen_service_lines<br/>counters + version)] --> L
    L --> F[ServiceFeed<br/>collection view, runner page]
    L --> A[ServiceActions<br/>one transaction per request]
    A --> E
    A --> SL
    L --> K[ServiceChecker<br/>kitchen:check]
    K --> X[Exception Centre]
    E --> I[Order Investigation]
```

| Class | Role |
|---|---|
| `ServicePolicy` | The workflow of an item (full, direct, takeaway) and on what basis it was chosen |
| `ServiceAccess` | Permissions, station scope, the staff who may be named as handler |
| `ServiceLedger` | Position of one logical item: releasable, waiting, in hand, returned, served, state, gate, fingerprint; holdings per person replayed from the events |
| `ServiceActions` | The twelve actions: validation, handler, reason, one transaction, append-only events |
| `ServiceFeed` | Collection view and runner page feeds, history |
| `ServiceChecker` | The eight service findings for the Exception Centre |
| `ServiceController` | Pages, feeds and the action endpoint |

**One unit: the logical item.** A service line is keyed by the kitchen line (`source_line_id`), never by the station work item. An item prepared at two stations is therefore collected once and counted once (the "Mixed Platter" in simulator S50: 2 collected, not 4). Modifiers follow their item.

**Releasable comes from Phase 6A.** `ServiceLedger::releasable()` reads the coordination group and never re-derives readiness:

- items released together wait until the whole group is ready (`group_not_ready`), unless `service.release_partial_groups` is on;
- a cancellation not yet confirmed at the station (`cancellation_pending`), a station review (`under_review`) or a group review such as a missing kitchen record (`group_review`) release nothing;
- a station that records acknowledgement only gives `check_at_pass`: collecting needs an explicit "checked at the pass" confirmation;
- while collection from Quinos is stale, new collection is refused (`source_stale`); food already taken can only be recorded as provisional, with a note and a supervisor review. The former "accept unverified" confirmation was removed in the acceptance refinements (section 20.2).

## 4. Workflows and states

### 4.1 Workflows

| Setting value | Workflow | Steps |
|---|---|---|
| 1 (default) | **Full service** | Ready → Collected → Served |
| 2 | **Direct service** | Ready → Served directly, with an explicit "served directly" confirmation |
| 3 | **Takeaway** | Ready → Collected → Handed over |

- **No station is hardcoded.** `service.workflow` is a per-station setting in Monitor Settings (system default 1).
- **Order types** can be mapped to a workflow in `config/kitchen.php` (`service.order_type_modes`, empty by default). An order type mapping wins over the station setting. Whether "TAKE AWAY" should map to takeaway is an open decision (section 17).
- **Historical policies are kept.** The workflow is recorded on each new work item when it is created (`service_mode`, basis `configured_at_creation`). Changing the setting later does not change items already created (simulator S49).
  - Work created before the migration has no recorded workflow. It follows the current setting and is labelled "current settings (not recorded)".
  - When the stations of one item disagree, the item uses full service ("stations disagree: full service").
- **Direct service of a full-service item** is possible only for a supervisor, with a reason ("authorised direct service"). Runners are refused (`wrong_workflow`).

### 4.2 States

Per item (and per order, from its items):

| State | Meaning |
|---|---|
| Ready for collection | Portions are releasable and nobody has collected them |
| Partially collected | Some portions are in someone's hands, more are waiting or not ready yet |
| Collected | Everything releasable is in someone's hands |
| Partially served | Some portions were served or handed over, the rest is in hand or waiting |
| Served | Every active portion was served (full or direct workflow) |
| Handed over | Every active portion was handed over (takeaway) |
| Returned to pass | Returned portions await a supervisor decision |
| Supervisor review | A cancellation after collection or service, an incorrect delivery or complaint, or quantities that do not add up |
| Not ready | Nothing is releasable yet |
| Cancelled | Nothing active and nothing handled |

The full set of statuses across phases is in [workflow-and-statuses.md](workflow-and-statuses.md).

## 5. Quantities

All quantities are decimals with three places (`Quantity::milli`), so 0.5 or 1.5 portions are exact. The figures of one item are never added to another item's.

| Figure | Formula |
|---|---|
| left the pass | collected − released + served directly |
| waiting | max(0, releasable − left the pass) |
| in hand | collected − served − returned |
| return pending | returned − released − withdrawn |

The brief's example, checked by test and by simulator S46: **5 required, 5 ready, 3 collected, 2 served → 2 waiting for collection, 1 collected and not served, 2 served.**

Refused, with nothing saved:

| Attempt | Result |
|---|---|
| Collecting more than is waiting | `quantity_exceeds` (says how many are available) |
| Serving more than the person holds | `quantity_exceeds` or `not_yours` |
| Zero or negative quantity | `invalid` |
| A second request with the same request id | `duplicate` (one event only) |
| Collecting cancelled, unconfirmed or held work | `nothing_to_collect` with the gate's reason |
| Collecting in a direct workflow | `wrong_workflow` |
| An item outside the person's stations | `outside_scope` (nothing about the item is described) |
| A screen that changed since it was shown | `stale` (names who handled it last, when in scope) |

## 6. Staff identity

Every event records:

- the **actor** (the signed-in account) and the **handler** (who physically handled the food);
- the **basis** of the handler: `self_reported`, `selected_on_shared_screen` or `supervisor_recorded`;
- the stations, the original bill and send, the table at send and at the action, the quantity, the time, the workflow version and the source version (the kitchen line's row hash);
- reasons, confirmations and a before/after snapshot in `details`.

Collector and server can be different people. Holdings are tracked per person: a runner serves from their own portions first; serving someone else's portions needs `kitchen.service.view_all` (or a supervisor) and names the holder (`from_holder`).

| Who signs in | Handler | Basis |
|---|---|---|
| A runner on a personal sign-in | Themselves only. Naming someone else is refused (`handler_not_self`) | `self_reported` |
| A supervisor recording for someone | Any active staff member who holds the action's permission, with a reason | `supervisor_recorded` |
| A shared pass screen (`kitchen.service.shared_screen`) | Must be chosen from active staff who hold the action's permission. The screen itself is never the handler (`handler_required`) | `selected_on_shared_screen`, shown as "selected, not verified" |

- **No Quinos PIN or card** is read or used. Employee PINs, login cards and attendance cards are never selected.
- **Supervisor decisions** (release a return, withdraw, correct, resolve) are refused on a shared screen (`not_on_shared_screen`).

## 7. Screens

All screens use the adaptive navigation, the bottom bar and pill on phones, safe-area insets, and both light and dark themes. They use no `dark:` variants. Buttons are at least 44 px high.

### 7.1 Pass collection (Expo)

`/kitchen/expo/collection` (menu "Pass Collection"), and `?display=1` for the full-screen pass display.

Each order card shows:

- table (current, and "Moved from" when the bill moved) and order, send, bill and order type;
- service state and coordination state;
- ready time and waiting minutes;
- per item: quantity (as "1 of 2×" when part was cancelled), modifiers, paid children, instructions, station states, workflow, a progress bar (served, in hand, waiting), the holders, gates, confirmations, cancellation-after-collection warnings, problem reports and table changes;
- blocking exception references (linked for viewers who may open the Exception Centre).

Actions:

- tap to select, then "Collect selected";
- per item: Collect (partial quantities with − and + in the sheet), Served directly, Fit to deliver, Withdraw, Resolve;
- "Collect all releasable (n)" per order.

Every bulk action opens a **confirmation summary**: each item, its quantity and the total, with "All are saved together, or none".

**Stale selections.** Each selected item carries the version and fingerprint shown on screen. The server recomputes both inside the transaction. If a portion was cancelled, changed or collected meanwhile, nothing is saved, every item says why, and the screen refreshes and rebuilds the selection with a new request id.

Filters: all, waiting for collection, collected not served, returned, review; plus search and station.

### 7.2 Runner page

`/kitchen/service` (menu "Runner"), built for phones at 320, 360, 390 and 430 px. Sections:

1. **My collected items**: table, order, collection time and minutes, workflow; "Served · n" (or "Handed over · n"), "Return to pass", "Report a problem".
2. **Awaiting delivery**: portions held by other people. Shown with "view others"; otherwise a count and why.
3. **Ready for collection**, per station in scope, with Collect or Served directly.
4. **Returned to the pass**: Fit to deliver, Withdraw (supervisors).
5. **Service reviews** (supervisors): Resolve.
6. **Recent history**: own events, or everyone's at the stations in scope with `kitchen.service.history`.

### 7.3 Expo board

The Phase 6A board adds a service label per group (for example "Partially served"). A group that was fully collected stays on the board for `service.collected_visible_minutes` (default 5) and then leaves it.

### 7.4 Settings

These are in Monitor Settings, rendered from `KitchenSettings::DEFINITIONS`:

| Key | Default | Meaning |
|---|---|---|
| `service.workflow` (per station) | 1 | 1 full, 2 direct, 3 takeaway |
| `service.release_partial_groups` | 0 | Allow collecting ready items of a partly ready order released together |
| `service.collected_visible_minutes` | 5 | How long a fully collected order stays on the Expo board |
| `service.delivery_waiting_minutes` | 5 | "Awaiting delivery" colour (proposed, visual only) |
| `service.delivery_overdue_minutes` | 10 | "Delivery overdue" colour (proposed, visual only) |
| `service.collection_exception_minutes` | 0 (off) | Raise "ready awaiting collection" after this many minutes |
| `service.delivery_exception_minutes` | 0 (off) | Raise "collected awaiting service" after this many minutes |

Configuration in `config/kitchen.php` (`service` block):

- `order_type_modes` = [] (no order type mapped);
- `recent_hours` = 4;
- `max_items` = 200;
- `feed_per_minute` = 240 (`KITCHEN_SERVICE_FEED_PER_MINUTE`);
- `action_per_minute` = 120 (`KITCHEN_SERVICE_ACTION_PER_MINUTE`).

## 8. Security and permission matrix

**Nothing was granted.** Permissions are granted by hand in Security Settings and code never assigns them. The only exceptions are the simulator's synthetic `sim_*` accounts, in the simulation database: `sim_runner`, `sim_runner2`, `sim_waiter`, `sim_pass_screen`, `sim_service_viewer`, `sim_runner_bar`, and `sim_supervisor`, which gains `kitchen.service.view`, `kitchen.service.correct` and `kitchen.service.history`.

| Permission | Allows |
|---|---|
| `kitchen.service.view` | Collection view, runner page and feeds for the stations in scope. On its own: display only |
| `kitchen.service.collect` | Collect |
| `kitchen.service.serve` | Served; direct service where the item's workflow is direct |
| `kitchen.service.handover` | Takeaway handover |
| `kitchen.service.return` | Return to pass, report a problem, incorrect delivery, guest complaint |
| `kitchen.service.history` | Everyone's service history at the stations in scope |
| `kitchen.service.view_all` | See and serve portions collected by other people |
| `kitchen.service.correct` | Supervisor: release or withdraw returns, correct records, resolve reviews, record on behalf of someone (reason required), authorised direct service. Every station |
| `kitchen.service.shared_screen` | Marks a shared pass sign-in: every action must name the handler, from active staff assigned to the item's station with the action's permission; no decisions |
| `kitchen.service.direct_override` | (Acceptance refinement) Supervisor direct service of a non-direct item: only while `service.direct_override_enabled` is on (off), never on a shared screen, reason of at least 10 characters, own audit entry (section 20.1) |

**Station scope.**

- Every station for `kitchen.service.correct`, `kitchen.expo.supervise` or `kitchen.monitor.all`.
- Otherwise only the stations assigned in `kitchen_station_staff`.

Items outside scope are not described: they are counted only ("1 item(s) at stations outside your view"), and actions on them return `outside_scope` before any staleness check, so the last handler is never revealed.

How access is enforced:

- **Routes.** `kitchen.permission:kitchen.service.view,kitchen.service.correct` protects pages, feeds and the action endpoint, and each has its own per-staff rate limiter.
- **The action service** checks the permission for the action, the handler, the reason rules and the station scope again inside the transaction.
- **Display-only accounts** see the screens with no action buttons, and every action is refused `not_permitted` (tests and simulator S56).

Suggested holders, for the security owner to decide (extends the matrix in [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 6):

| Role | Suggested permissions |
|---|---|
| Runner, waiter | view, collect, serve, handover, return |
| Head waiter | the same, plus view_all and history |
| Pass screen | view, collect, serve, shared_screen |
| Supervisor, manager | correct, history |

## 9. Returns, corrections, cancellations and bill movements

| Case | Handling |
|---|---|
| Return before service | "Return to pass" with a reason (wrong table, guest absent, item problem, not ordered, cancelled, other with text). A new `returned` event. The portions are not collectable again until a supervisor confirms "fit to deliver" (`return_released`) or withdraws them (`return_withdrawn`, reason required) |
| Incorrect delivery | After service, with a reason: a new event, the item goes to supervisor review and an exception is raised that is **never cleared automatically** |
| Guest complaint | The same as an incorrect delivery, recorded as a complaint |
| Cancelled after collection | The item goes to supervisor review and further service is refused. Return the portions; a supervisor withdraws them. The finding clears when the excess is no longer in hand |
| Cancelled after service | Supervisor review. The supervisor resolves it with "settle excess"; the served record is never rewritten (`qty_settled_excess` records how much was reviewed) |
| Supervisor correction | Target counters with a reason: one `corrected` event with before and after and `corrects_event_id`. Nothing is deleted or edited |

Not in this phase: waste classification, replacement orders and inventory deduction. Withdrawn portions are only recorded as withdrawn.

**Bill movements.** Cards and events show both the original and the current table.

- A **table change after collection** asks where the food was served ("Collected for table T83; the bill is now at table T84") and records both tables (simulator S53).
- An **uncertain movement** (a split, a partial transfer or a quantity drop that cannot be proved) refuses service with `destination_uncertain`. Nothing is redirected automatically, and the Exception Centre gets a destination conflict.
- A **reliable transfer** shows the new table, with "Moved from".

## 10. Data model and migration

`database/migrations/kitchen/2026_12_30_000001_create_kitchen_service_tables.php`:

| Change | Columns |
|---|---|
| `kitchen_work_items` + 2 nullable columns | `service_mode` varchar(12), `service_basis` varchar(24) (`configured_at_creation`; null on older work) |
| `kitchen_service_lines` (new) | `source_line_id` (unique), `source_order_id`, `quinos_sales_id_at_send`, `service_mode`, `service_basis`, `workflow_version`; decimal(10,3) `qty_collected`, `qty_served`, `qty_direct`, `qty_returned`, `qty_released`, `qty_withdrawn`, `qty_settled_excess`; `needs_review`, `review_reason`, `first_collected_at`, `last_event_at`, `version`, timestamps |
| `kitchen_service_events` (new, append-only) | `service_line_id`, `event`, `quantity`, `actor_staff_id`, `handler_staff_id`, `handler_basis`, `station_keys`, `source_order_id`, `bill_at_send`, `bill_at_action`, `table_at_send`, `table_at_action`, `service_mode`, `workflow_version`, `source_version`, `request_id`, `reason`, `corrects_event_id`, `details` (json), `created_at`; unique `kitchen_service_events_line_request_unique` (service line, request id) |

- **Identifiers.** The longest is `kitchen_service_lines_quinos_sales_id_at_send_index` (51 characters), under the MariaDB limit of 64.
- **Guard.** `KitchenMigrationGuard` refuses a Quinos connection. The migration requires the Phase 6A columns (skipped under `--pretend`).
- **Rollback.** `down()` refuses while any service event exists, or while work items carry a recorded service workflow: "rollback refused". Test: `the_service_migration_refuses_to_roll_back_over_service_events`.
- **Local MariaDB.** `--pretend` showed only the guard's read-only existence checks, the two `alter table kitchen_work_items add` statements and the creation of the two new tables and their indexes. It was then applied by hand: **batch 26, 129 ms**. Its sha1 is `9deb92dd7a91835df573777eb9aee7494ac81917`, and it must not be edited from now on.
- **Deploy requirement.** Run `php artisan migrate --database=mysql --path=database/migrations/kitchen --pretend` first, then the real run, through `deploy-update.ps1`.
- **Existing tests.** Rollback step counts went up by one in KitchenMonitorTest, PreparationWorkflowTest, RecoveryCentreTest, StationManagementTest, NoPreparationCategoryTest and ExpoCoordinationTest. The KitchenSafetyTest migration count is now 15.

**Storage per action** (simulation, 200 recent events):

- an event row is about **0.9 KB**, of which `details` is about 350 bytes;
- a service line is about 0.5 KB, once per item;
- each request writes one audit row.

A day of 1,000 items with collect, serve and the odd return is roughly 2,500 events, or about 2.3 MB.

## 11. Concurrency

### 11.1 Design

- **One request, one transaction, all or nothing.** If any selected item is refused, nothing is saved. Every item says why, and the others say `not_applied`.
- **Consistent lock order** (changed by the acceptance verification, section 20.6). The items' station work items are locked by id first, then only their existing service lines, by primary key. A service line that does not exist yet is never read with a lock: on MariaDB that takes a gap lock, and two first collections deadlocked.
- **Recomputed inside the locks.** Coordination, holdings and positions are computed again from the current records. The screen's version and fingerprint must still match, otherwise the result is `stale`.
- **Idempotency.**
  - The unique key (service line, request id) makes a repeated request a recognised duplicate.
  - A race on the first action, where both requests create the service line, hits the unique `source_line_id` and is retried from scratch.
  - Deadlocks and lock waits are retried up to 3 times.
- **Mobile retries** reuse the same request id. A stale reply makes the page refresh and build a new request with a new id.

### 11.2 Covered by tests and the simulator

| Case | Where |
|---|---|
| Two waiters on the same portions | `two_runners_on_the_same_item…`, S47, S55 |
| Overlapping quantities | `partial_collection…`, S46, S55 |
| Simultaneous serve | harness round P6B R3 (defined) |
| Collection during cancellation | `a_bulk_request_is_all_or_nothing…`, S52, S55 |
| Serve during return; correction during delivery | `serving_during_a_return_and_a_correction_during_delivery_are_refused_as_stale` |
| Repeated mobile requests | `a_repeated_request_is_a_duplicate…`, S55 |
| Stale screens after reconnect | stale fingerprint tests, S52 |
| No partial progress | bulk test, S55 (the event count is unchanged) |

### 11.3 MariaDB harness (run in the acceptance verification, section 20.5)

The isolated MariaDB harness (working copy in the git-ignored `storage/app/kitchen-acceptance/mariadb-concurrency/`) gained a Phase 6B phase. The diff is kept in the repository at [evidence/phase6b-harness-definitions/harness-phase6b.diff](evidence/phase6b-harness-definitions/harness-phase6b.diff).

Rounds:

| Round | What it checks |
|---|---|
| P6B R1 | Two runners and a repeated tap on the same portions, same instant: one collection per item |
| P6B R2 | Overlapping partial collections without a version: exactly the ready quantity, the extra calls refused; holdings add up |
| P6B R3 | The holder and a head waiter serve the same portions with the same version: served once |
| P6B R4 | Serve and return the same portions at once: served + returned = collected |
| P6B R5 | The same request id five times at once: one application, four duplicates |
| P6B R6 | A supervisor correction during a serve: exactly one applies |
| P6B F1 | Lock timeout on a held service line: nothing saved; a retry succeeds |
| P6B F2 | Injected failure before the event insert: no service line or event left |

New audit rules (each must be 0):

- `service_events_duplicated`;
- `service_version_mismatch` (version = number of events);
- `service_counter_mismatch` (counters = sums of the events);
- `service_over_collected_or_served`.

The rounds are added to `REQUIRED_ROUNDS`, so the run fails closed without them. Only `php -l` and `py_compile` were run on the harness.

It was run after one approved reset on 2026-12-23, with eleven more rounds (R7–R16, F3) and four more audit rules: section 20.5.

## 12. Exception Centre

Eight new codes (catalogue, check type `workflow`), recorded by `kitchen:check` through the existing recorder, so deduplication, grouping, assignment, evidence and resolution are reused.

| Code | Severity | Raised when | Cleared when |
|---|---|---|---|
| `SERVICE_AWAITING_COLLECTION` | warning | ready food waiting beyond `service.collection_exception_minutes` | collected, or the threshold is set back to 0. **Off (0) until approved** |
| `SERVICE_AWAITING_DELIVERY` | warning | collected food not served beyond `service.delivery_exception_minutes` | served or returned. **Off (0) until approved** |
| `SERVICE_CANCELLED_AFTER_COLLECTION` | warning | a Quinos cancellation reached portions already collected | the excess was returned and withdrawn, or a supervisor settled it |
| `SERVICE_CANCELLED_AFTER_SERVICE` | review | a Quinos cancellation of portions already served | a supervisor settled the excess |
| `SERVICE_DESTINATION_CONFLICT` | review | food in hand while the bill moved after collection, or the movement is uncertain | the food was served (destination confirmed) or returned, or the movement settled |
| `SERVICE_INCORRECT_DELIVERY` | review | an incorrect delivery or guest complaint was reported | **never automatically**; closed in the Exception Centre |
| `SERVICE_RETURN_REVIEW` | review | returned food awaits a decision | released or withdrawn |
| `SERVICE_QUANTITY_INCONSISTENT` | review | recorded counters do not add up | corrected |

- The cancellation and destination findings need current Quinos evidence. They are suspended, neither raised nor cleared, while collection is stale.
- **A missing-kitchen-record exception (`TXN_*`) is never touched by service.** Serving food does not prove that the kitchen record existed (test `serving_food_never_resolves_a_missing_kitchen_record_exception`, simulator S56).

The full catalogue is in [exception-management.md](exception-management.md).

## 13. Order Investigation

Each kitchen line now shows a **Collection and service** block:

- the workflow and its basis;
- the counters;
- every event, with actor, handler and basis, table, request id, reason and corrections.

The evidence timeline gains the service events: collected, partially collected, served, handed over, served directly, returned, released, withdrawn, problem, incorrect delivery, complaint, corrected, review resolved.

Durations per line:

| Span | Note |
|---|---|
| Send → acknowledgement | Quinos display time to portal clock: indicative |
| Acknowledgement → preparation | |
| Preparation → ready | only when every counted station is ready |
| Ready → collection | first collection |
| Collection → service | first service or handover |
| Ready → direct service | |
| Overall (send → fully served) | only when everything sent was served |

- A span with a missing end is **"Not observed"**; a negative span is **"Clock order uncertain"**.
- No duration is estimated or filled in (simulator S56 checks a partly served order shows "Not observed" overall).

## 14. Simulation and tests

**Simulator** (`KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`): **154 checks, 0 failed, 50.5 s**. S45–S56 add 31 checks; synthetic data only.

| Scenario | Covers |
|---|---|
| S45 | Full service; never inferred from the bill |
| S46 | Partial collection and service; over-collection, over-serve and negative refused; 0.5 portions |
| S47 | Several runners, different collector and server, head waiter serving a runner's portion, runner page, shared pass screen naming the handler, no decisions on a shared screen |
| S48 | Direct workflow with evidence; authorised direct service by a supervisor only |
| S49 | Takeaway collected then handed over; workflows kept per item and per station |
| S50 | Shared item collected once (2, not 4); additional send; scheduled dessert not on the pass |
| S51 | Return with a reason, not redeliverable until fit to deliver; return finding raised and cleared; incorrect delivery never auto-cleared; review resolved |
| S52 | Cancellation before collection (stale and fresh refused), after collection (review, return, withdraw, cleared), after service (settled, served record kept) |
| S53 | Table change after collection confirmed; uncertain movement refused |
| S54 | Collector interruption: "not verified" needs an explicit acknowledgement, recorded |
| S55 | Duplicate, overlapping and concurrent submissions; bulk all or nothing; refresh, then collect |
| S56 | Display-only, BAR-only, no-access and self-only accounts; missing kitchen record holds the order and is never resolved by service; investigation timeline; time-based findings off; 0 Quinos queries |

**Tests.** `tests/Feature/Kitchen/ServiceWorkflowTest.php` has 31 tests, covering every section of the brief: quantities, workflows, identity, returns, cancellations, movements, exceptions, the Expo count, investigation, safety, the runner page and the migration guard. KitchenSimulationTest now requires at least 140 checks and the scenario names S45–S56.

**Full suite:** 828 tests: 827 passed, 1 skipped (9,495 assertions). **Build:** `npm run build` OK; `public/hot` unchanged.

Fixed while testing:

- Actions outside the viewer's stations now return `outside_scope` before the staleness check. Before, a stale reply could name the last handler to someone outside scope.
- "Settle excess" is accepted both as an option and among the confirmations.
- Orders that are partly ready now appear on the collection view, so the pass sees what is still to come. So do orders held by a cancellation after a station produced something.

## 15. Performance

Measured in process on the simulation databases: 112 work items, 82 sends, 52 orders on the pass; 15 requests each; median and p95.

| Request | Median | p95 | Queries | Payload |
|---|---|---|---|---|
| Expo feed (Phase 6A baseline, 77 groups) | 98 ms | 162 ms | 39 | 176 KB |
| Collection page (HTML) | 27 ms | 43 ms | 21 | 83 KB |
| Collection full-screen display (HTML) | 7 ms | 9 ms | 21 | 31 KB |
| Runner page (HTML) | 16 ms | 16 ms | 23 | 71 KB |
| Collection feed, supervisor (52 orders) | 103 ms | 127 ms | 40 | 141 KB |
| Collection feed, runner | 100 ms | 248 ms | 43 | 136 KB |
| Collection feed, BAR-only runner (8 orders) | 91 ms | 100 ms | 43 | 20 KB |
| Collection feed, filter "waiting" | 101 ms | 135 ms | 40 | 58 KB |
| Collection feed, unchanged (`since`) | 102 ms | 113 ms | 40 | **0.6 KB** |
| Runner feed, runner | 99 ms | 233 ms | 48 | 71 KB |
| Runner feed, head waiter / supervisor | 102 / 111 ms | 193 / 132 ms | 48 / 45 | 75 / 79 KB |
| Runner feed, unchanged (`since`) | 101 ms | 118 ms | 48 | **0.6 KB** |

Action latency through HTTP (middleware, throttle, validation, transaction):

| Action | Time | Queries |
|---|---|---|
| Collect 1 item | 20 ms | 45 |
| Refused as stale | 13 ms | 42 |
| Serve 1 item | 96 ms | 45 |
| Bulk collect 5 items | 23 ms | 49 |

**Service checker** (`kitchen:check`): 63 ms, 85 queries.

**Concurrent displays.** 6 collection displays and 2 runner phones polled in parallel, 30 requests each, as fast as possible:

- median 134–145 ms per request, p95 at most 217 ms;
- 0 non-application queries;
- the 6 displays shared one supervisor account (180 requests in about 5 seconds), and the per-staff feed limiter of 240 a minute returned 429 twice.

Real screens poll every 5–10 seconds (12–24 requests a minute each), far below the limit. The limits were not changed.

**Version and minutes.** The feed version includes the waiting minutes. While anything is waiting, a screen receives one full payload per minute and "unchanged" replies in between, as on the Expo. No caching was added.

**Responsive.** 24 screenshots at 320–3440 px, light and dark: no JavaScript error, no horizontal scroll, no overflow (section 16).

## 16. Screenshots

The screenshots are in the git-ignored `storage/app/kitchen-acceptance/phase6b/` (24 PNG files plus `report.json`). They were taken with headless Edge against the simulation server (127.0.0.1:8095), as synthetic accounts, with reduced motion. Live orders were staged at the real time: waiting, partially collected, partially served, returned, cancelled after collection and a table moved after collection.

| File | Shows |
|---|---|
| `p6b-collection-1280-light`, `-1440-dark`, `-768-light`, `-320-light`, `-390-dark` | Collection view |
| `p6b-collection-display-1920-dark`, `-2560-light`, `-3440-ultrawide-dark` | Full-screen pass display |
| `p6b-collection-bulk-confirmation-1280-light` | Confirmation summary before "Collect all releasable" |
| `p6b-collection-runner-collect-sheet-390-light` | Collect sheet with partial quantity |
| `p6b-shared-screen-handler-1920-light` | Shared pass screen: "Who is handling the food?" (submit disabled until chosen) |
| `p6b-collection-display-only-1280-dark` | Display-only account: no actions |
| `p6b-expo-board-service-labels-1280-light` | Expo board with service labels |
| `p6b-runner-320-light`, `-360-dark`, `-390-light`, `-430-dark`, `-1280-light` | Runner page |
| `p6b-runner-serve-sheet-390-light`, `p6b-runner-return-sheet-390-dark` | Serve and return sheets |
| `p6b-runner-display-only-390-light`, `p6b-runner-supervisor-390-light` | Display-only and supervisor runner page |
| `p6b-investigation-service-1280-light`, `-390-dark` | Order Investigation: collection and service block, durations, timeline |

Fixed after the first screenshot review:

- the item actions moved under the item, so descriptions keep the card's full width;
- an item with cancelled portions shows "1 of 2×" instead of "0×";
- the coordination label is hidden when it repeats the service label;
- the stale-collection note is short on each item; the full text stays in the page banner and the tooltip;
- the runner page no longer shows a permission key.

## 17. Business decisions

Decided on 2026-12-23 where stated in section 20.1; the remaining open points are in section 20.11. As written for the review:

1. **Who holds which `kitchen.service.*` permission** (section 8). Nothing is granted.
2. **Order type mapping.** Should "TAKE AWAY" (or other Quinos order types) map to the takeaway workflow? `service.order_type_modes` is empty, so the station setting decides.
3. **Station workflows.** Which stations, if any, use direct service or takeaway (`service.workflow`, default full service everywhere).
4. **Time thresholds.**
   - The two time-based findings are off (0).
   - The visual thresholds (collection 5/10, delivery 5/10 minutes) are proposals.
5. **Partial release.** Collecting ready items of a partly ready order is off (`service.release_partial_groups` = 0). The default keeps "released together" orders together.
6. **Decisions restricted to supervisors.** Releasing a return, withdrawing, correcting and resolving need `kitchen.service.correct`.
7. **Shared screens.** Handler selection on a shared screen is recorded as "selected, not verified".
   - Should shared screens be allowed at all?
   - Should the selection list be limited to staff assigned to the station?
8. **Direct service of full-service items**: allowed to supervisors with a reason. Keep or forbid?
9. **Collected visibility.** How long a fully collected order stays on the Expo board (5 minutes).
10. **Returned food.** What "withdrawn" means operationally (waste, staff meal, remade): waste classification is out of scope.

## 18. Limitations

- Superseded on 2026-12-23: the MariaDB run was made (section 20.5), and handler eligibility is limited to station staff (section 20.2). Current limitations: section 20.10.
- **Identity on a shared screen is a selection, not a verification.** No secure identification beyond the sign-in exists. PINs and cards from Quinos are deliberately not used.
- **Handler eligibility is not limited to the item's stations.** Anyone active with the action's permission can be named (decision 7).
- **Lock waits are retried.** A lock-wait timeout is retried up to 3 times, so under a held lock a request can take up to three lock-wait periods before failing.
- **Minute-level payloads.** While anything is waiting, each screen receives one full payload a minute.
- **Large passes.** With about 50 orders on the pass, the collection feed is about 140 KB uncompressed (`max_items` 200, no paging).
- **Modifiers** follow their item; they are not collected separately.
- **Quinos never learns about service.** By design, nothing is written back, so Quinos reports cannot show it.

## 19. Files

New:

- `app/Http/Controllers/Kitchen/ServiceController.php`
- `app/Models/Kitchen/ServiceLine.php`, `app/Models/Kitchen/ServiceEvent.php`
- `app/Services/Kitchen/Service/` (`ServicePolicy`, `ServiceAccess`, `ServiceLedger`, `ServiceActions`, `ServiceRefused`, `ServiceFeed`, `ServiceChecker`)
- `database/migrations/kitchen/2026_12_30_000001_create_kitchen_service_tables.php`
- `resources/js/pages/kitchen-service.js`
- `resources/views/kitchen/service/` (`collection`, `collection-display`, `runner`, `_collection`, `_sheet`, `_status`)
- `tests/Feature/Kitchen/ServiceWorkflowTest.php`
- `docs/kitchen-operations/phase6b-implementation.md`, `docs/kitchen-operations/evidence/phase6b-harness-definitions/harness-phase6b.diff`

Changed:

- `app/Console/Commands/KitchenCheck.php` (runs the service checker)
- `app/Http/Controllers/SecuritySettingController.php` (labels of the nine permissions)
- `app/Models/Kitchen/WorkItem.php`, `app/Services/Kitchen/Monitor/WorkItemBuilder.php` (service workflow recorded at creation)
- `app/Providers/KitchenServiceProvider.php` (bindings, two rate limiters)
- `app/Services/Kitchen/Exceptions/ExceptionCatalogue.php` (eight codes)
- `app/Services/Kitchen/Expo/Coordination.php`, `ExpoFeed.php` (requirement service fields, missing-record references, exact Outstanding count, service summary)
- `app/Services/Kitchen/Investigation/OrderInvestigation.php`, `resources/views/kitchen/investigation/show.blade.php`
- `app/Services/Kitchen/Monitor/KitchenSettings.php`, `config/kitchen.php`
- `app/Services/Kitchen/Simulation/KitchenSimulator.php` (S45–S56, synthetic service accounts)
- `app/Services/Navigation/NavigationMenu.php` (Pass Collection, Runner)
- `resources/js/app.js`, `resources/js/pages/kitchen-expo.js`, `resources/views/kitchen/expo/_board.blade.php`
- `routes/web.php`
- tests: ExpoCoordinationTest, KitchenMonitorTest, KitchenSafetyTest, KitchenSimulationTest, NoPreparationCategoryTest, PreparationWorkflowTest, RecoveryCentreTest, StationManagementTest
- docs: architecture, database-design, workflow-and-statuses, exception-management, performance-and-safety, roadmap

## 20. Acceptance refinements and MariaDB verification (2026-12-23)

Phase 6B was conditionally accepted for local development. This section records the acceptance refinements, the one approved reset of the disposable database, the MariaDB concurrency verification, a defect it found and its fix, and the realistic performance run. Local development only: nothing was committed, pushed or deployed; no production access; no Quinos write; no printing; no permission granted to a real account; no release version change.

### 20.1 Business decisions recorded

Recorded in `config/kitchen.php` (comment dated 2026-12-23) and enforced as described:

| Decision | How it is enforced |
|---|---|
| Full service remains the default | `service.workflow` default `full` at every station |
| Takeaway and direct-service mappings need explicit configuration with verified Quinos order types | `service.order_type_modes` stays empty. A key matches only an exact (trimmed, case-sensitive) Quinos order type; invalid modes and empty keys are dropped. `kitchen:check` reports each mapped type as verified (seen on a collected order) or not seen (`order_type_mapping`) |
| Independent release only for explicitly configured items, stations or coordination groups | `service.release_partial_groups` is now **station-only**: a system-wide value is refused, and an order releases partially only if **every** station of the item has the station setting explicitly on |
| Collection and delivery visual thresholds 5 and 10 minutes, configurable | unchanged values; labels no longer say "proposed" |
| Time-based operational exceptions stay disabled | both thresholds 0 (off) |
| Fully collected orders stay on the Expo for five minutes | unchanged (`service.collected_visible_minutes` 5) |
| Outstanding unserved deliveries stay accessible until completed or resolved | the runner and collection feeds no longer use a time window for open service records (section 20.3) |
| Return approval, withdrawal, corrections and resolution stay supervisor-controlled | `kitchen.service.correct`; never from a shared screen |
| Waiters may report problems and request returns | `kitchen.service.return` (runner role) |
| Shared screens list only authorised station personnel | section 20.2 |
| Selected identities stay explicitly unverified | recorded as `selected_on_shared_screen`, shown as "selected, not verified" |
| Supervisor direct-service override disabled by default; if used: separate permission, reason, audit | `service.direct_override_enabled` = false; new permission `kitchen.service.direct_override` (granted to nobody), reason of at least 10 characters, its own audit entry `kitchen_service.direct_override` |

No permission was granted automatically. The only holder of `kitchen.service.direct_override` is the synthetic simulator account `sim_service_lead`, in the simulation database.

### 20.2 Stale data and operational safety

Every collection, serving, takeaway, return and correction request is checked again inside its transaction. A refusal now says which of five different situations applies, because each needs a different response:

| Result | Situation | What the screen does |
|---|---|---|
| `stale` + cause `changed` | the browser showed an older state of the item | refreshes, rebuilds the selection from what is current, marks what changed; the user decides again |
| `stale` + cause `already_recorded` (+ `nothing_left`, `by`) | someone else already recorded the progress | says who; removes the item if nothing is left |
| `source_stale` | collection from Quinos is stale (collector evidence out of date) | new collection, redelivery (release) and review decisions are blocked. Food that physically left the pass can be recorded with **"Already taken…"** and a note: saved as **PROVISIONAL**, opens a supervisor review |
| `source_uncertain` | the item or its order is under review (missing kitchen record, identity, quantities) | refused; supervisor review |
| `cancellation_conflict` | a cancellation is recorded, not yet confirmed at the station, or arrived after collection | refused |
| `destination_conflict` / `destination_changed` / `destination_required` | the bill moved: the runner confirms the table now shown; an uncertain move is refused to everyone except a supervisor, who must name the table and give a reason | refused or asks for the table |

Rules:

- **No confirmation checkbox passes a safety rule.** The only remaining confirmation is "checked at the pass" for items set to need it. `accept_unverified` and `destination_confirmed` were removed. Cancellation, quantity, permission and destination rules are never bypassed by a flag (tests and harness P6B R12).
- **Provisional evidence is never shown as confirmed.** A record made while the source is stale carries `details.evidence = provisional`. It appears as "PROVISIONAL" on the screens, in the toast, and in Order Investigation (evidence class "uncertain"), and it raises the new exception **`SERVICE_PROVISIONAL_RECORD`**, which only a supervisor resolves.
- **Serving, handing over or returning food already collected** stays possible while the source is stale. It is recorded as provisional.
- **Shared screens.** The handler list contains only active staff who hold the action's permission, are not shared-screen accounts and are assigned to the item's station; every item of a request must be covered (`handler_not_at_station` otherwise). The selection stays recorded as unverified.

### 20.3 Return and withdrawal

Withdrawn food:

- leaves the active delivery queue (it is no longer in hand, waiting or awaiting a decision);
- keeps every preparation and service event;
- requires an explicit reason;
- is not eligible for redelivery: `not_redelivered` is recorded, and only "fit to deliver again" (release) makes portions collectable;
- creates **no** waste record, inventory record or replacement kitchen work;
- keeps the original customer-service incident: the withdrawal event lists the ids of the return, problem, incorrect-delivery and complaint events it settles, and those events stay unchanged.

Open service records (in hand, returned and undecided, or under review) now stay on the runner and collection pages until they are served, decided or resolved, with no time window. Up to 300 open sends are loaded, oldest first; beyond that the page says it is truncated (test `an_outstanding_delivery_stays_on_the_runner_page_until_it_is_served`, which failed with the former 12-hour window).

### 20.4 Database reset safeguards

Done in this order, before the one approved reset:

1. **Evidence archived and verified.** Everything in the harness folder (rounds, reports, logs, harness versions, the pre-edit harness copies) and the repository evidence folder was copied to `archive-2026-12-23-before-phase6b-acceptance/` (git-ignored) with `SHA256SUMS.txt`: 183 files, 0 checksum differences against the sources.
2. **Server identity.** Every MariaDB command requires `KCONC_EXPECTED_HOST`, with no fallback, supplied on the command line only (never stored in the repository). The check confirmed the development server: MariaDB 10.5.6, REPEATABLE READ, the same server as the development application.
3. **Database name.** Exactly `gfs_kitchen_conc_disposable`; the reset additionally requires `KCONC_RESET_CONFIRM=gfs_kitchen_conc_disposable`.
4. **Account privileges** (parsed, never printed): a separate account from the application and Quinos; usage only globally; privileges on the disposable database only; no grants elsewhere; no GRANT OPTION; no other database visible.
5. **Inventory** (read-only): 69 tables, all expected; no views, routines, triggers or events; 10 staff accounts, all synthetic; no foreign staff references; prepared by the harness (snapshot hash recorded); no problems.
6. **Reset:** 69 tables dropped, nothing else; 0 objects left.

No account privilege, `.env`, application data, Quinos data or other database was changed. The application and Quinos databases were fingerprinted read-only (without the test account) before the preparation and after every run.

### 20.5 MariaDB concurrency verification

Four runs on the same prepared database (only one reset):

| Run | Rounds | Calls | Result |
|---|---|---|---|
| **Acceptance run** (after the reset) | the 22 previous rounds, then P6B R1 and R2 | 322 | **The 22 previous rounds passed**: 274 calls, 0 deadlocks, the 3 deliberate lock timeouts only, every expectation met. **P6B R1/R2 found a defect**: 13 deadlocks (section 20.6). The harness then stopped on its own fault (an empty holdings map), before R3 |
| Rerun 1 (after the fix, no reset) | all 19 Phase 6B rounds | 196 | 0 deadlocks. F1 failed as a test: the lock was held too briefly, so the request's third attempt outlasted the hold and applied once, legitimately |
| Rerun 2 (no reset) | all 19 Phase 6B rounds | 192 | every round passed; 0 deadlocks; one deliberate lock timeout. One audit counter (`service_audit_mismatch`) counted reused harness request ids wrongly; with the counter corrected the whole database audits clean |
| Rerun 3 (no reset) | R1–R6, F1, F2 again | 108 | all passed, 0 deadlocks. Stopped at R7: the synthetic orders that fit the rounds were used up (more would need another reset, not requested). Whole-database audit afterwards: every counter 0 (648 picked work items checked); compare from the acceptance baseline: unchanged |

The Phase 6B rounds:

| Round | Case | Outcome in rerun 2 (R1–R6, F1 and F2 confirmed again in rerun 3) |
|---|---|---|
| R1 | two runners and a repeated tap on the same item | collected once per item; the others duplicate or stale |
| R2 | concurrent partial collections, no version | exactly the ready quantity; the extra calls `nothing_to_collect` |
| R3 | simultaneous serving confirmations | served once; the other stale |
| R4 | serving during a return | served + returned = collected for every item |
| R5 | repeated mobile submissions (same request id five times) | one application, four duplicates |
| R6 | correction during delivery | exactly one of serve and correction applies |
| F1 | deliberate lock timeout | the call fails after its retries; nothing saved; a later retry succeeds |
| F2 | injected failure before the event insert | no service line or event left |
| R7 | overlapping bulk collections ([x,y], [y,z], [x,z]) | one request per set applies to both items; the others save nothing (`not_applied`) |
| R8 | collection during a Quinos cancellation | applied or refused (stale, cancellation); never more than sent |
| R9 | collection during a table transfer | collected once; served at the table the runner confirmed; both tables kept on the events |
| R10 | retry after a response timeout (same id while the first waits on a lock, and again after) | applied once; both retries duplicates |
| R11 | a stale browser selection against a fresh one | stale refused, fresh applied; nothing collected from the old screen |
| R12 | collector outage during collection | applied (decided while current) or `source_stale`; a confirmation flag does not pass; "already taken" recorded as provisional only |
| R13 | workflow setting changed during collection | every collection uses the workflow fixed on the record; the change applies to new work only |
| R14 | two supervisors: release and withdraw the same returned portion | exactly one decision |
| R15 | direct service and takeaway | direct service once, no collection step; takeaway handed over once, never "served"; the wrong action refused `wrong_workflow` |
| R16 | an item prepared at two stations (logical quantity) | collected once at its logical quantity |
| F3 | failure halfway through a bulk action | nothing of the request left; the retry applies to every item |

Audit of the **whole database** after the runs (every counter 0): no duplicate service events, versions equal to event counts, counters equal to event sums, no over-collection or over-serving, no service line without events, no negative remaining quantity, one audit entry per applied request, workflows fixed as recorded; no lost work-item updates (648 picked work items checked after rerun 3), no rows left by deliberate failures, and the Phase 4/5 recovery counters. The read-only compare from the acceptance baseline (before preparation) to the end: `.env` unchanged, application database (72 tables) and Quinos (133 tables) unchanged.

Acceptance criteria:

| Criterion | Result |
|---|---|
| Unexpected deadlocks | **0 after the fix** (13 before it, the defect below) |
| Unexpected database errors | 0 (the deliberate lock timeouts only) |
| Duplicate collections / serving events | 0 |
| Lost updates | 0 |
| Missing worker results | 0 (every call returned a result row) |
| Negative remaining quantities; over-collection or over-serving | 0 |
| Partial transaction state; misleading audit events | 0 |
| Deliberate failures handled | F1, F2, F3 and the Phase 4/5 failure rounds |
| Offline validation rules | `harness/revalidate.py` re-derives every rule from the stored per-call rows, without database access (section 20.8) |
| Application and Quinos databases unchanged | yes |

### 20.6 Defect found and fixed: gap-lock deadlock on the first collection

**Symptom.** P6B R1 and R2 on MariaDB: 13 calls failed with error 1213 after three attempts when several runners made the first collection of items at the same time.

**Cause.** `ServiceActions` locked the items' service lines first (`SELECT … FOR UPDATE` by `source_line_id`). For an item collected for the first time the row does not exist yet, so under REPEATABLE READ InnoDB takes a gap lock instead. Gap locks are compatible with each other, so two first collections both got one, and each then waited for the other's gap when inserting its new service line: a deadlock, even for different items in the same gap. SQLite has no row locks, so the tests and the simulator could not show it.

**Fix.** The lock order is now: the items' station work items first (they always exist, and every writer of an item's service record already holds them), then only the **existing** service lines, by primary key (`ServiceLedger::lockExisting`). No consistent read comes before the work-item lock, so the transaction's snapshot sees everything committed by the request that held the locks before it. A new service line is simply inserted; its unique key still refuses a second one. The duplicate check moved inside the locks.

**Verification.** Reruns 1, 2 and 3: 0 deadlocks in 496 calls. Regression test `the_action_locks_the_work_items_first_and_never_reads_a_missing_service_line_with_a_lock` checks the statement order; it fails against the old order and passes with the fix.

Harness corrections, none of which changed the application:

- P6B R6 accepts `partially_served`;
- items are picked one per order, so table-transfer rounds move different bills;
- the lost-update audit counts the source reconciler's version changes;
- F1 holds its lock for 20 s instead of 12;
- `service_audit_mismatch` identifies an application by request id, actor and time (a few ids are reused across runs);
- the run no longer stops on an empty holdings map;
- the Phase 4 picker leaves lines prepared at two stations for R16 (found by the final SQLite self-test).

### 20.7 Realistic performance

A mixed restaurant workload ran at the **configured** rate limits (feeds 240 a minute and actions 120 a minute per staff member; Expo 240). No limit was overridden or raised.

Setup:
- Simulation databases, in process, through the full HTTP kernel (sessions, permission middleware, throttle, validation, transactions).
- Every screen waits for the reply, then the configured refresh (5 s), with the JS back-off after a failure.
- While the workload ran, the collector ran every 5 s, and the order generator sent a HOT or BAR order every 9 s.
- Five minutes per tier. CPU and memory were sampled every 5 s with `typeperf` (16 logical processors).

**Normal operating conditions**, two tiers:

- **Normal (8 screens):** HOT, BAR and PASTRY station screens with preparation actions; one Expo; one supervisor coordination screen; one shared pass collection screen naming its handler; two mobile runners collecting and serving.
- **Busy (14 screens):** twice the station and Expo screens, two pass screens and four runners.

| Tier | Feed requests | Feed median / p95 | Actions | Action median / p95 | HTTP 429 | DB errors |
|---|---|---|---|---|---|---|
| Normal (8 screens) | 471 | **112 / 218 ms** | 86 | 14 / 116 ms | **0** | 0 |
| Busy (14 screens) | 816 | **175 / 262 ms** | 67 | 11 / 42 ms | **0** | 0 |

Per screen (normal tier, median / p95, queries per request, typical payload):

| Screen | Requests a minute | Median / p95 | Queries | Payload |
|---|---|---|---|---|
| HOT station | 11.7 | 97 / 181 ms | 30 | 197 KB |
| BAR station | 11.8 | 44 / 76 ms | 30 | 68 KB |
| Expo, operational | 11.7 | 132 / 218 ms | 39 | 220 KB |
| Supervisor coordination | 11.6 | 126 / 228 ms | 39 | 238 KB |
| Pass collection (shared screen) | 11.5 | 121 / 367 ms | 44 | 133 KB (0.6 KB unchanged) |
| Mobile runner | 11.6 | 123–129 / 255–274 ms | 49 | 38–43 KB |

Other measurements:

- **CPU:** 10.4 % average and 21.9 % peak of the machine across both tiers and the flood (PHP, SQLite and the generators together). At least 37.9 GB of memory stayed available. PHP peak memory was 30–42 MB per screen process.
- **Queries:** 26–49 per feed request and 0 on any non-application connection (Quinos is never read by screens).
- **Action refusals:** the 409 replies are `confirmation_required`. They come from "check at the pass" items (stations that do not track preparation), which the workload clients deliberately never confirmed.

**Deliberate rate-limit test (not normal operation).** Four clients on one account polled the service feed with no wait for 60 s:

- 3,831 requests: 267 answered (the configured 240 a minute, plus the window boundary) and **3,564 refused with 429**;
- 0 errors; the other screens were not running.

Normal screens poll about 12 times a minute each, so even six screens on one shared account (72 a minute) stay far below 240.

**Heavy-pass stress (recorded, not a target).** The first workload run used simulation data that had accumulated several hundred open HOT items from the harness and self-test order generation:

- HOT station feed 830 KB, Expo feed 530 KB;
- feeds median 642 ms (normal) and 704 ms (busy), p95 under 0.9 s;
- still 0 HTTP 429s and 0 DB errors.

The feeds are not paged (section 20.10).

**MariaDB latency** (concurrency harness, every request contended on purpose): the slowest call per Phase 6B round was 52–220 ms, except the deliberate lock-wait cases (R10 about 1 s; F1 about 9 s, the retry budget).

Evidence: `storage/app/kitchen-acceptance/phase6b-performance/` (git-ignored): per-request samples, `summary.json`, the workload script and the CPU samples. The summary is also kept in the repository evidence folder (section 20.8).

### 20.8 Evidence

Sanitised evidence (no hostname, credentials or grants) is in [evidence/mariadb-concurrency-2026-12-23-phase6b/](evidence/mariadb-concurrency-2026-12-23-phase6b/README.md): reports, per-call rows, run logs, the whole-database audit, the harness and the offline revalidation output of every run.

### 20.9 Regression

| Check | Result |
|---|---|
| Full test suite | **836 tests: 835 passed, 1 skipped** (the optional one), 9,672 assertions. The baseline was 828; `ServiceWorkflowTest` has 8 new tests (stale source and provisional records, no confirmation bypass, shared-screen handlers, withdrawal, outstanding deliveries, exact order types, already-recorded progress, lock order) and 4 updated |
| Simulator | **159 checks, 0 failed** (S57 new; S47, S48 and S52–S55 updated), with the lock-order fix |
| Asset build | OK; `public/hot` unchanged; no `dark:` variants |
| Harness self-tests (SQLite scratch copy, final harness) | all rounds PASS (199 expectations); fail-closed: all 7 sabotage cases detected |
| Responsive checks | 24 regression shots (320–3440 px, light and dark) and 9 acceptance shots: source stale, the "Already taken" sheet, the provisional runner, a shared screen, the provisional record in Order Investigation. No JavaScript error, no horizontal page scroll. The only overflow flag is the Order Investigation section links, a deliberately horizontally scrolling row, flagged the same way before |

Screenshots: `storage/app/kitchen-acceptance/phase6b-acceptance/` (git-ignored), `regression/` and `acceptance/`, each with `report.json`.

### 20.10 Remaining limitations

- **No single fully green report.** The acceptance run found the defect. Rerun 1 and rerun 2 each caught one harness fault (F1 timing, an audit counter). Rerun 3 ran out of synthetic orders at R7. The evidence that the fix holds is reruns 2 and 3 with the whole-database re-audits (section 20.8). A complete run from one fresh preparation would need another reset (section 20.11).
- **Identity on a shared screen is a selection, not a verification.** No independent verification exists; PINs and cards from Quinos are deliberately not used.
- **Lock waits are retried** (superseded by section 21.1: 2 s per attempt, at most 2 attempts, 5 s budget). A service request retried up to 3 times on a deadlock or lock wait. With the server's `innodb_lock_wait_timeout` (50 s on the development server), a request blocked by a long-held lock could wait up to about 2.5 minutes before failing. Under normal contention the waits are milliseconds (busy tier action p95 42 ms).
- **Feeds are not paged.** With several hundred open items, the station and Expo feeds reach 0.5–0.8 MB and about 0.7 s (the heavy-pass stress run). Unchanged replies stay at 0.6 KB.
- **Per-account rate limits.** Screens signed in with one account share its limit (240 a minute). Six screens on one account use about 72 a minute.
- **Performance was measured on the SQLite simulation databases**, in process. MariaDB timings come from the concurrency harness, where every call is contended on purpose.
- **A provisional record is not reconciled automatically.** A supervisor checks it against Quinos once collection is current; nothing is inferred.
- **A supervisor's destination decision is free text.** For an uncertain bill movement, the supervisor names the table with a reason; the table name is not checked against Quinos tables.
- **Simulator only:** `kitchen:simulate live` stops when another collection holds the collector lock (`skipped_locked`); it tolerates database errors only. It does not affect the application.
- **Modifiers** follow their item; **Quinos never learns about service** (by design).

### 20.11 Decisions needing further approval

None of these blocks local development. Nothing was granted or enabled:

1. **Permission holders** for the ten `kitchen.service.*` permissions (suggested roles in section 8), including whether anyone should hold `kitchen.service.direct_override`.
2. **Whether to enable the direct-service override** at all (`service.direct_override_enabled`, off).
3. **Order-type mapping.** Which verified Quinos order types (for example `TAKE AWAY`, exactly as recorded) should map to takeaway or direct service. The mapping is empty.
4. **Stations allowed to release partly ready orders** (`service.release_partial_groups`, per station; none).
5. **Time-based exceptions.** Collection and delivery findings stay off until thresholds are approved.
6. **Shared pass screens.** Whether to use them, and at which stations: the selected handler stays unverified.
7. **Lock-wait budget.** Done in section 21.1 (2 s, 2 attempts, 5 s).
8. **What withdrawn food means operationally** (waste, staff meal, remake). Waste, inventory and replacement work are out of scope (Phase 6C or later).
9. **Another reset of the disposable database.** Approved once and used in section 21.4.

### 20.12 Files changed by the acceptance refinements

- `app/Services/Kitchen/Service/` — `ServiceActions` (refusal categories, provisional records, destination checks, direct-service override, withdrawal incident references, **lock order**), `ServiceLedger` (`source_stale` gate, provisional records, station-only partial release, `lockExisting`), `ServicePolicy` (exact order-type match), `ServiceAccess` (station-scoped handlers, `direct_override`), `ServiceFeed` (open records without a time window, provisional-only items), `ServiceChecker` (`SERVICE_PROVISIONAL_RECORD`, order-type mapping report)
- `app/Http/Controllers/Kitchen/ServiceController.php`, `app/Http/Controllers/SecuritySettingController.php`
- `app/Services/Kitchen/Exceptions/ExceptionCatalogue.php`, `app/Services/Kitchen/Investigation/OrderInvestigation.php`
- `app/Services/Kitchen/Monitor/KitchenSettings.php`, `resources/views/kitchen/monitor/settings.blade.php` (station-only setting), `config/kitchen.php` (decisions, `direct_override_enabled`)
- `resources/js/pages/kitchen-service.js`, `resources/views/kitchen/service/` (`_collection`, `_sheet`, `_status`, `runner`)
- `app/Services/Kitchen/Simulation/KitchenSimulator.php` (S47, S48, S52–S55 updated, S57 new, `sim_service_lead`)
- tests: `ServiceWorkflowTest` (8 new, 4 updated), `KitchenSimulationTest`
- docs: this section, workflow-and-statuses, exception-management, performance-and-safety, roadmap; `evidence/mariadb-concurrency-2026-12-23-phase6b/`

No migration was added. The applied Phase 6B migration (batch 26) is unchanged.

## 21. Final acceptance (2026-12-23)

Phase 6B was conditionally accepted, with approval for ONE additional reset of `gfs_kitchen_conc_disposable`. This section records the final acceptance work: the bounded lock wait for service actions, the locking review, harness readiness, the reset and the complete MariaDB run, the performance profile at 25–500 active orders, and the business decisions. Local development only: nothing committed, pushed or deployed; no production access; no Quinos write; no printing; no permission granted; `.env` unchanged; no release version change.

### 21.1 Lock waiting for collection and serving actions

Before: a service request retried up to three times, with the server's lock wait (50 s on the development server), so a request blocked by a long-held lock could wait about 2.5 minutes. Now (`app/Services/Kitchen/Service/ServiceTransaction.php`, `ServiceActions::act()`):

| Rule | How |
|---|---|
| Lock wait per attempt: 2 s | `SET SESSION innodb_lock_wait_timeout = 2` before **each** attempt (so it also holds after a reconnect), MySQL/MariaDB only. **Never a global variable** |
| At most 2 attempts in total | `kitchen.service.max_attempts` = 2 |
| Contention answer within 5 s | `kitchen.service.contention_budget_seconds` = 5: a retry starts only if it can still finish inside the budget (elapsed + one lock wait + 0.25 s) |
| Session restored | the session's original value is read first and put back in `finally`: after success, refusal, exception, busy and unknown outcome; a failed restore (lost connection) never hides the original error |
| Full rollback before a retry | a retry only at transaction level 0 with no PDO transaction open (`ServiceTransaction::rolledBack`). Inside a caller's transaction nothing is retried: the error goes to the caller |
| Retry only what is idempotent | a deadlock, a lock timeout, or a unique-key conflict that is not a repeat of this request. The attempt is recomputed from scratch with the **same request id** |
| Never retry an uncertain outcome | a failure at or after the commit is reconciled by looking up the request id, never retried |

The settings are clamped (lock wait 1–10 s, attempts 1–3, budget 1–30 s).

What each failure becomes (`ServiceTransaction::classify`):

| Situation | Result | HTTP | Saved? | Screen |
|---|---|---|---|---|
| Deadlock | retried once if it fits the budget; otherwise `busy` (reason `deadlock`) | 200 / 409 | once, or nothing | "Someone else is updating these items right now: nothing was saved. Try again in a moment." |
| Lock timeout | likewise; `busy` (reason `lock_timeout`), `Retry-After: 2` | 409 | nothing | same, keeps the request id |
| Stale version | `refused`, `stale` per item (section 20.2) | 409 | nothing | refreshes, new request id (a new decision) |
| Duplicate request | `duplicate` | 200 | nothing twice | "Already saved (nothing saved twice)." |
| Connection lost before the commit | `busy` (reason `connection_lost`), never retried | 409 | nothing | "interrupted before saving: nothing was saved" |
| Failure at the commit (unknown outcome) | the request id is looked up: found → `applied` + `reconciled`; not found → `unknown_outcome` | 200 / 409 | once, or nothing | "Checking whether it was saved…": up to three **read-only** lookups (`POST /kitchen/service/actions/outcome`), then "Saved" or "Not saved (checked). Send it again: it cannot be saved twice." |
| Failure after the commit | `applied` + `reconciled` | 200 | once | "Saved (confirmed after the connection dropped)." |
| Server error or unreadable reply | (client side) | 5xx | unknown | "Could not confirm whether this was saved. Try again: the same request can never be saved twice." It no longer says "Nothing was saved." |

The request id is kept on every outcome except a stale refusal, so a retry never creates a second collection, service or audit record (the `(service line, request id)` key). A response reports `retried` (what earlier attempts failed on), so contention the application absorbs is still visible (the harness counts a retried deadlock as a deadlock).

**MariaDB 10.5 timing.** InnoDB in MariaDB 10.5 checks lock waits once a second, so a 2 s wait ends after 2–3 s; every lock timeout of the final run took 3.03–3.04 s. A second attempt then cannot fit inside 5 s, so for a lock **timeout** the application answers `busy` after one attempt and about 3 s. That is the budget rule working, and nothing is saved. A deadlock fails at once and is still retried. To get two lock-wait attempts inside 5 s on this server version, the lock wait would have to be 1 s (decision 21.9).

Tests: `ServiceTransactionTest` (4: session set before each attempt and restored after success and after an exception, never a global variable, a failed restore never masks the error, clamping, classification) and 7 in `ServiceWorkflowTest`: a lock timeout retried once then busy (nothing saved, no audit, the same id then saved once, then duplicate); a deadlock retried and saved once; no retry outside the budget; an unrelated error never retried; a connection lost before the commit; unknown outcome at the commit (rolled back, read-only check, then saved once); and a failure after the commit (reconciled, one event, one audit entry).

### 21.2 Locking review

Every Kitchen Operations writer was checked for a locking read of a row that may not exist (a gap lock under REPEATABLE READ, the cause of the section 20.6 deadlock):

| Writer | First-time case | Locking | Risk |
|---|---|---|---|
| Settings (`KitchenSettings::write`) | first station or system value | `lockForUpdate()->first()` on a key that may not exist, **inside the named settings lock** (`SettingsWriteLock`, GET_LOCK), held by every settings writer | gap lock possible, but no second settings writer can run at the same time: no deadlock (MariaDB NL R1 first changes at different stations: passed). Kept |
| First acknowledgement (`Acknowledgement`) | the work item exists (created by the collector) | conditional `UPDATE … WHERE status = 'pending'` by primary key | none |
| First preparation progress (`Preparation`) | the work item exists | `lockForUpdate()` by primary key, one work item per transaction | none; bulk preparation is one transaction per item, so no lock-order cycle |
| First collection, first service record (`ServiceActions`) | the service line may not exist | work items locked by id first; existing service lines by primary key (`ServiceLedger::lockExisting`); a new line is inserted (unique key) | fixed in section 20.6; MariaDB R17 (first collections of different items) and R18 (the same item four times at once): 0 deadlocks |
| First recovery request (`RecoveryService`) | the case may not exist | the send's row is locked first (exists); the case is read plainly, locked by id only when it exists | fixed on 2026-12-22; none |
| Exception, finding, coordination records (`ExceptionRecorder`, checkers) | the exception may not exist | plain reads, then insert; the checkers run inside the collector cycle under the collector lock | none (no locking read); a race would only be a unique-key refusal |
| Source reconciler (`WorkItemReconciler`) | — | version-guarded `UPDATE` by primary key, one work item per transaction | none; a concurrent staff change makes it skip and compare again next cycle |

Lock order for overlapping selections and bulk actions: service actions lock all their work items in one statement in index order, then the existing service lines by primary key, always in that order. MariaDB R7 and R19 (partial overlapping bulk selections listed in different orders) had 0 deadlocks. Changed: the unused `ServiceLedger::lines(..., lock: true)` option was removed, so the gap-lock pattern cannot come back by that route. No global serialisation was added, and no unrelated service was rewritten.

### 21.3 Harness readiness (before the reset)

- **Reused-request-id audit counter.** Corrected in the earlier pass: a request is identified by its request id, actor and time. Verified three ways: the stored rerun 2 report shows the old counter at 5 and the stored re-audit of the same database at 0; on the database before the reset `p6bauditdiag` found no mismatched request and the whole audit was 0 (648 work items); and the fail-closed check counted 0 for one id reused on two items (positive control) and caught a deleted audit entry.
- **Fixtures.** Pre-calculated per round (`p6b_needs`): one send per item, by minimum quantity. Checked with a 1.25 margin before the first Phase 6B round (`p6bcapacity`, read-only), so no round can start and run short. Every pick is strict (`strict_pick`): a short pick stops the run, and every missing round fails the report. Generation was raised to 32n+32 HOT and 3n shared sends.
- **New rounds:** S1 (every path on one connection whose session starts at 7 s: success, refusal, injected exception, busy, unknown outcome, reuse; before, during and after; the global value read only), S2 (connection reuse), R17, R18, R19, R20 (busy, then the same id saved once, then two duplicates), F4 (connection dropped just before the COMMIT), F5 (dropped right after it). F1 now expects `busy` inside the budget.
- **Fail-closed** (`failclosed-final.txt`): 12/12 sabotaged cases detected, including three new ones that go through real application paths with the error injected where MariaDB would raise it: a deadlock the application retried and saved, an unexpected busy, an unrelated database error; plus short fixtures and a deleted audit entry.
- **Self-test** on a SQLite scratch copy: PASS, 300 checks.

### 21.4 Reset

The same safeguards as section 20.4, in order:

1. The previous evidence archived (`archive-2026-12-23-before-phase6b-final/`, 191 files, SHA-256 verified, copies identical).
2. `KCONC_EXPECTED_HOST` given on the command line only.
3. Server and database identity checked: the development server, MariaDB 10.5.6, REPEATABLE READ.
4. The restricted privileges checked: usage only globally, the disposable database only, no grant option, no other database visible.
5. The inventory: 71 tables, no view, routine, trigger or event, no unexpected table; 18 staff accounts, all synthetic; no foreign references.
6. The read-only audit taken: all 0.
7. The reset: 71 tables dropped, 0 objects left.

The fingerprints are taken by separate read-only processes without the test account's credentials. No privilege, application data, Quinos data or `.env` was changed.

### 21.5 Complete MariaDB run

One fresh preparation (68 tables, 11,506 synthetic rows), then `run.py all 6`. It ran every earlier round (22), every Phase 6B round (19) and the 8 final rounds: 50 round records, 511 calls, 17 minutes. Evidence: `evidence/mariadb-concurrency-2026-12-23-phase6b-final/`.

| Criterion | Result |
|---|---|
| Unexpected deadlocks | **0**, including deadlocks the application retried (none) |
| Unexpected database errors, worker failures, missing worker results | **0** (the 3 lock timeouts are the deliberate P4 F1 and P5 F3) |
| Duplicate records, lost updates, negative or excessive quantities | **0** (whole-database audit: every counter 0, 348 picked work items, no lost update) |
| Misleading audit records | **0** (one audit entry per applied request; none for a refused, busy, failed or unknown-outcome request) |
| Intentional failures | F1 busy in 3.04 s, nothing saved; F2/F3 injected failures left nothing; F4 unknown outcome, nothing saved, read-only check "not saved", then saved once, then duplicate; F5 reconciled as saved, then duplicate; R20 busy, then saved once, then two duplicates |
| Session restoration and connection reuse | the session value was 7 before and after every path; 2 s was set for each attempt; the global value (50) was only read; all six actions on one connection; no transaction left open |
| First collections | R17: 12 different items at once, all collected once. R18: the same new item four times at once, exactly its quantity collected |
| Partial overlapping bulk | R19: every request all or nothing, no item over its quantity |
| Application and Quinos data, `.env` | unchanged (72 and 133 tables) |
| Offline revalidation | **930 rules, 0 failed** (`revalidation-final.txt`) |

**The report's own verdict is FAIL, on 3 of 370 expectations**: P6B F1 and two of the P6B S1 expectations. They required exactly two attempts when busy, which assumed a lock wait of exactly 2 s (21.1, MariaDB 10.5 timing). The application did what its rule says (one attempt, 3.04 s, inside the budget, nothing saved). This is a harness expectation defect, not an application defect. The rule was corrected to "one or two attempts, a single one only when a second could not fit the budget, under 5 s" and re-derived from the stored rows (passed). A run whose own report says PASS would need another reset: per the instructions, none was done (decision 21.9).

### 21.6 Performance at 25–500 active orders

Measured on the simulation databases (SQLite), in process, through the full HTTP kernel (middleware, permission checks, JSON). Latency therefore excludes the network and TLS. Each step adds new synthetic orders (HOT 50 %, BAR 25 %, PASTRY 10 %, shared 15 %; 1–3 items) and progresses them: 35 % untouched, 20 % preparing, 45 % ready; 40 % of the ready orders collected, half of those served. Per feed: 12 initial requests (no version), 12 unchanged (current version), 4 changed (a new order arrives, then the request with the previous version). Script `evidence/mariadb-concurrency-2026-12-23-phase6b-final/harness/perfscale.php`; results `performance-scale-summary.json` there.

Initial reply: size, queries, median / p95 latency, peak memory per request:

| Active orders (work items) | Station HOT | Expo | Pass collection | Runner |
|---|---|---|---|---|
| 25 (54) | 56 KB · 28 q · 34 / 39 ms · 1.0 MB | 77 KB · 37 q · 56 / 57 ms · 1.8 MB | 47 KB · 44 q · 65 / 412 ms · 2.1 MB | 22 KB · 46 q · 66 / 74 ms · 2.3 MB |
| 50 (106) | 123 KB · 28 q · 66 / 70 ms · 2.2 MB | 140 KB · 37 q · 89 / 114 ms · 3.2 MB | 76 KB · 44 q · 95 / 110 ms · 3.4 MB | 38 KB · 46 q · 98 / 118 ms · 3.6 MB |
| 100 (195) | 202 KB · 28 q · 100 / 129 ms · 3.6 MB | 265 KB · 37 q · 155 / 185 ms · 6.0 MB | 148 KB · 44 q · 169 / 551 ms · 6.2 MB | 84 KB · 46 q · 170 / 187 ms · 6.5 MB |
| 250 (500) | 517 KB · 28 q · 245 / 701 ms · 9.1 MB | 516 KB (capped) · 37 q · 380 / 1083 ms · 14.7 MB | 408 KB · 44 q · 402 / 447 ms · 15.0 MB | 188 KB · 46 q · 389 / 493 ms · 15.1 MB |
| 500 (1012) | 650 KB (capped) · 28 q · 478 / 512 ms · 17.8 MB | 537 KB (capped) · 37 q · 735 / 770 ms · 29.2 MB | 732 KB (capped) · 44 q · 767 / 893 ms · 29.4 MB | 278 KB · 46 q · 738 / 763 ms · 29.6 MB |

CPU per request is about the same as the latency (single-threaded PHP; for example 735 ms at 500 orders for the Expo). Single p95 spikes (412, 551, 1083 ms) are one slow request in 12.

- **Unchanged replies** are 0.6–1.0 KB at every size, but they cost the **same time and the same queries** as an initial one: the server builds the whole board to compute its version, then sends only "unchanged".
- **Changed replies** are full payloads (no delta format). A new order that is not ready does not change the collection or runner feeds, and those correctly stay "unchanged".
- At 250 and 500 orders some "unchanged" requests returned a full reply. The cause: the profile runs no collector cycles, and the collector's freshness changed during the series, which changes what the screens must show. With the collector quiet and fresh, two consecutive replies had the same version (checked at 500 orders: only the collector's age in seconds differed, and it is outside the version).
- **Queries are constant** (28–46 per reply); the cost grows with the PHP work of building and encoding the board: about 1–1.5 ms per active order.

Main causes of large payloads (at 500 orders):

| Feed | Where the bytes go |
|---|---|
| Station | 200 cards of about 3.2 KB. Per item (about 980 B): `progress` 31 % of the feed, then `actions`, `void`, `routing` |
| Expo | 200 groups of about 2.7 KB. Per item `requirements` (per-station detail) 23 %; per group `counts`, `stations`, `service`, `links` |
| Pass collection | 200 groups of about 3.7 KB. Per item `service` (about 560 B) and `actions` (about 230 B of repeated true/false flags) 42 % together |
| Runner | each ready item embeds its whole `group` (about 370 B, repeated per item) and its `service` |

**Bounded lists are never silent.** Station cards, Expo groups and collection items stop at 200 per reply (oldest, under review and returned first, so overdue work is never the part left out). The station and Expo boards already said so. **The Pass collection and Runner pages did not**, although their feeds flagged it. Found by this profile and fixed: an amber notice now says how many of how many orders are shown, and that the totals count every order (test `test_a_bounded_collection_list_never_hides_orders_silently`). No pagination was added.

Optimisation options (proposed, not implemented; none hides an order):

1. **Cheap version check before building the board** (largest gain, since most polls are unchanged). Compute the version from change markers (latest event id and `updated_at` per table, collector state, the clock minute for time-based colours), and build the board only when it differs. Unchanged polls would cost a few milliseconds instead of 0.1–0.7 s.
2. **Compression at the web server** (gzip or brotli for JSON, about 8–10× smaller). This is infrastructure, so nginx was not touched.
3. **Smaller item views:** send only the `actions` that are allowed (or a compact list); let runner items reference their group by id instead of embedding it; send the Expo `requirements` detail only when a requirement is not met; send station `progress` detail only for items in progress.
4. **A short shared cache** (1–2 s) of the built board per scope, so several screens with the same scope share one build.
5. **A station filter by default for large kitchens.** Every screen keeps its totals and the bounded-list notice.

### 21.7 Business decisions recorded

In `config/kitchen.php` (comments dated 2026-12-23) and enforced as described in section 20.1:

| Decision | Where |
|---|---|
| Full service remains the default | `service.workflow` = 1 (full) |
| The direct-service override is disabled, and no one holds its permission | `service.direct_override_enabled` = false; `kitchen.service.direct_override` granted to nobody (only the synthetic `sim_service_lead`) |
| Independent release only with explicit configuration | `service.release_partial_groups` = 0, station setting only |
| Time-based exceptions disabled | `service.collection_exception_minutes` = `delivery_exception_minutes` = 0 |
| Visual thresholds 5 and 10 minutes | `service.delivery_waiting_minutes` / `delivery_overdue_minutes`, `expo.collection_waiting_minutes` / `collection_overdue_minutes`. The collection view no longer calls them "proposed" |
| Shared staff selection is restricted to the station and explicitly unverified | section 20.2; recorded as `selected_on_shared_screen`, shown as "selected, not verified" |
| Withdrawn food never returns to service by itself | section 20.3; only a supervisor's release before withdrawal, never after |
| No automatic inventory or waste adjustment | nothing in Phase 6B writes inventory or waste (Phase 6C or later) |

### 21.8 Verification

| Check | Result |
|---|---|
| Test suite | 848 tests: 847 passed, 1 optional skipped, 9,820 assertions (baseline 836; 12 new: `ServiceTransactionTest` 4, `ServiceWorkflowTest` 8) |
| Simulator | `kitchen:simulate verify`: 159 checks, 0 failed |
| Production asset build | `npm run build`: built; `public/hot` unchanged; no `dark:` variant |
| Harness | self-test PASS (300 checks), again PASS with the corrected F1/S1 rule after the run; fail-closed 12/12 |
| MariaDB | section 21.5 |

### 21.9 Decisions needing approval

1. **Accept the final run as it stands, or approve one more reset.** The complete run has every data criterion at zero and the offline revalidation passes (930 rules). The harness's own report says FAIL, on 3 expectations whose assumption about the lock-wait timing was wrong (21.5). A report that itself says PASS needs one more reset and run.
2. **Lock-wait tuning on MariaDB 10.5.** With 2 s, a lock timeout answers after about 3 s and one attempt. For two attempts inside 5 s, `service.lock_wait_seconds` would have to be 1 (each wait 1–2 s). Kept at the requested 2 s.
3. **Feed optimisations** (21.6, options 1–5). None is implemented.
4. The open decisions of section 20.11 (permission holders, order-type mapping, partial-release stations, time-based exceptions, shared pass screens, what withdrawn food means operationally) are unchanged.

### 21.10 Files changed by the final acceptance work

- `app/Services/Kitchen/Service/ServiceTransaction.php` (new), `ServiceActions` (contention policy, `busy`, `reconcile`, `outcome`, `retried`), `ServiceLedger` (the locking `lines()` option removed)
- `app/Http/Controllers/Kitchen/ServiceController.php` (busy and unknown-outcome replies, `Retry-After`, the read-only `outcome` action), `routes/web.php` (`kitchen.service.outcome`)
- `resources/js/pages/kitchen-service.js` (busy, unknown outcome with read-only checks, 5xx no longer "nothing was saved"); `resources/views/kitchen/service/_collection.blade.php` and `runner.blade.php` (bounded-list notice)
- `config/kitchen.php` (`service.lock_wait_seconds`, `max_attempts`, `contention_budget_seconds`; decision comments)
- tests: `ServiceTransactionTest` (new), `ServiceWorkflowTest`
- docs: this section, workflow-and-statuses, performance-and-safety, roadmap; `evidence/mariadb-concurrency-2026-12-23-phase6b-final/`
- harness (git-ignored, copy in the evidence folder): `kconc.php` (`p6bsession`, `p6boutcome`, `p6bcapacity`, `p6bwi`, commit-failure injection, self-test sabotage, `fcauditdrop`), `run.py` (final rounds, fixture capacity, retried-deadlock and busy counting, `busy_ok`), `revalidate.py`

No migration was added; the applied Phase 6B migration (batch 26) is unchanged.
