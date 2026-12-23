# Phase 6B implementation: collection, runner and serving management

Status: **built locally, awaiting review. Not committed, not deployed.** This is development only:

- no production connection, no Quinos write and no Quinos configuration change;
- no printer command;
- no change to `.env`, the release version, Recipe Studio, Microsoft Graph, the Report Cache or the existing reports;
- no permission was granted to any real account;
- production activation flags stay off;
- the disposable MariaDB database was not reset, and the concurrency harness was not run (section 11.3).

Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

Phase 6B records what happens to ready food after the station is done: **who collected it from the pass, who served or handed it over, what came back and why**. Every one of these is a staff action recorded in the portal. Nothing is inferred from payment, bill closure, elapsed time, source cleanup or a Quinos bump, and nothing is written to Quinos.

| | |
|---|---|
| Baseline before this phase | 797 tests (796 passed, 1 skipped), 8,902 assertions; simulator 123 checks; build OK |
| After this phase | **828 tests: 827 passed, 1 skipped (9,495 assertions)**; simulator **154 checks, 0 failed** (S45–S56 add 31); build OK |
| Migration | one new kitchen migration: two nullable columns on `kitchen_work_items` and two new tables. Applied locally by hand as **batch 26** (section 10) |
| Permissions | nine new `kitchen.service.*` permissions. **None is granted to anyone** (section 8) |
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
- while collection from Quinos is stale, everything ready is `unverified`: collecting needs an explicit "accept unverified" confirmation, recorded on the event.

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
| `kitchen.service.shared_screen` | Marks a shared pass sign-in: every action must name the handler; no decisions |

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
- **Consistent lock order.** Service lines are locked by id first, then the items' station work items by id. Two requests never wait for each other in a cycle.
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

### 11.3 MariaDB harness (defined, not run)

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

**It was not run.** The disposable database needs this migration and a re-preparation (a reset). That needs your approval.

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

Open, for the owner to decide (none blocks local development):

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

- **The MariaDB concurrency run has not been made for Phase 6B** (section 11.3). Locking was checked on SQLite in tests and the simulator, which is not evidence of MariaDB behaviour.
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
