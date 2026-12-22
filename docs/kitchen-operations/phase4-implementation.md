# Phase 4 implementation: preparation workflow, cancellations and corrections

Status: **implemented for local development (2026-12-22), awaiting review.** Not committed, pushed, merged or deployed. Nothing after Phase 4 starts until this phase is reviewed.

| | |
|---|---|
| Branch | `feature/kitchen-operations` (Phase 3 at `fcc336d`) |
| Environment | Development only: the local `db_gfs_dashboard`, the local Quinos copy (read-only), and the isolated SQLite simulation (section 13) |
| Production gates | G1–G3 remain **open**. Nothing here connects to production Quinos. |
| Feature flags | All automatic flags stay **off**: collector schedule, exception detection, live lookup, notifications. Phase 4 adds no automatic flag. |
| Quinos | Read-only and unchanged. No inventory, waste, void or completion record is written to Quinos. Feed, receipts, acknowledgement, preparation actions, corrections and history never open a Quinos connection (section 12). |
| Release version | Unchanged |
| Tests | **697 tests: 696 passed, 1 skipped (the opt-in local-copy test), 7026 assertions. That is the 669 Phase 3 baseline plus 28 new tests.** (section 14). With Phase 5 and its review changes: 726 tests, 725 passed, 1 skipped. |

Design documents updated by this phase: [workflow-and-statuses.md](workflow-and-statuses.md), [database-design.md](database-design.md), [order-integrity.md](order-integrity.md), [exception-management.md](exception-management.md), [performance-and-safety.md](performance-and-safety.md), [architecture.md](architecture.md), [station-routing.md](station-routing.md), [roadmap.md](roadmap.md). Section 16 lists every deviation from the Phase 0 design.

> **What the portal records, and what it does not.** Acknowledgement, preparation start, readiness and cancellation confirmation are records made by staff on the portal. A *screen receipt* records only that a station screen received an item. None of them changes Quinos, and **none of them is proof that a paper ticket printed**. Paper tickets remain the production system.

---

## 1. Phase 3 refinements

| Refinement | Implementation |
|---|---|
| Category names | `ConfigSync` collects `tbl_categories` (id, code, name; MySQL 5.0 compatible SELECT) into the new versioned `kitchen_category_snapshots`. Exclusion rules, the rule preview and the routing pages show "Name (#id)". A category with no snapshot still shows its id. |
| Rolling station-cause window | `MONITOR_CAUSE` now groups overdue findings at one station when each is within `monitor.cause_window_minutes` (default **15**) of the previous one (`StationCause::assign`), instead of the same clock hour. Two orders at 12:58 and 13:03 now group; two 17 minutes apart do not. |
| Screen receipts | Optional (`monitor.screen_receipts`, default on). After a changed feed reply, a station screen posts the ids it rendered to `POST /kitchen/monitor/receipts`. The **first** receipt per work item sets `screen_seen_at` / `screen_seen_by`. Later receipts change nothing: no row per poll, no version bump, no event. Supervisor views do not send receipts. A receipt is shown as "Screen" and never counts as acknowledgement or printing. |
| Rate limits with several screens | Every limiter is keyed per staff member and endpoint and reads its limit when the request arrives: feed 240/min, acknowledge 120/min, actions 120/min, receipts 240/min. A test drives several screens on one login into the action limit (the 31st request at 30/min gets 429) and shows that the feed, acknowledge and a colleague's counter are unaffected. Over HTTP, 16 screens (4 per account) polling for 60 s got no 429. |
| Acknowledgement history | Kept unchanged. The migration adds only nullable or zero-default columns; existing acknowledgement events keep their meaning (`actor_type` defaults to `staff`). |

## 2. Preparation workflow

### 2.1 Statuses

A work item is one kitchen line at one station (Phase 3). Its stored `status`:

| Status | Meaning |
|---|---|
| `pending` | Awaiting acknowledgement (or *scheduled* while display eligibility is in the future; derived) |
| `acknowledged` | Accepted at the station; nothing started |
| `preparing` | At least one portion started, not every portion ready |
| `ready` | Every active portion ready at this station |

**Cancelled** and **partially cancelled** are derived at read time from source evidence (section 5) and are never stored as a status, so a later un-void in Quinos is reflected. **Served** and **Collected** are not staff actions; they are reserved for the Expo phase.

### 2.2 Actions (`POST /kitchen/monitor/progress`)

| Action | Permission | Effect | Event |
|---|---|---|---|
| `start` | `kitchen.monitor.prepare` | Start *n* more portions (default: all remaining). Needs an acknowledgement first. | `preparation_started` |
| `ack_start` | `kitchen.monitor.acknowledge` **and** `kitchen.monitor.prepare` | The audited combination: acknowledge and start in one step, only from `pending` | `acknowledged_and_started` |
| `ready` | `kitchen.monitor.complete` (plus `prepare` if portions were not started) | Mark *n* portions ready (default: all remaining). Partial → `preparing`, all → `ready`. | `partially_ready` / `ready` |
| `cancel_ack` | `kitchen.monitor.cancel_ack` | Confirm a cancellation notice at this station | `cancel_acknowledged` |

Ordinary preparation needs an acknowledgement (`not_acknowledged` otherwise). Every request carries the work item ids, the `version` each was shown at, an optional quantity and a client `request_id`. The server, per item, in one transaction:

1. returns the stored result if this `request_id` was already applied to the item (`duplicate`; also enforced by the unique key `kitchen_work_item_events_item_request_unique`);
2. locks the row and refuses a different `version` (`stale`, with the current status and who changed it last);
3. refuses work on a cancelled item (`cancelled`), or while a required cancellation notice is unconfirmed (`cancel_notice_pending`);
4. checks the quantity against the **effective active quantity** (`quantity_exceeds`);
5. updates the row conditionally with `version + 1` and writes one append-only event: staff, actor type, station, from and to status, quantity, source version (the kitchen line's row hash as acted on), request id, source snapshot and timestamp.

Results per item: `acknowledged_started`, `started`, `partially_ready`, `ready`, `cancel_confirmed`, `duplicate`, `stale`, `not_acknowledged`, `not_pending`, `not_started`, `already_ready`, `nothing_to_start`, `quantity_exceeds`, `cancelled`, `cancel_notice_pending`, `not_tracking`, `not_permitted`, `not_found`, `invalid`. The endpoint returns 403 only when every item is `not_permitted`, and 422 for an invalid quantity.

A station can keep Phase 3 behaviour (acknowledgement only) with `monitor.track_preparation = 0`; preparation actions then return `not_tracking`.

## 3. Item and quantity progress

- `qty_started` and `qty_ready` are decimal (12,3), matching the collected Quinos quantities. Arithmetic uses integer thousandths (`Quantity`), so 2.5 and 1.25 portions are exact. A quantity must be above 0 with at most three decimals (0.0001 is refused with 422).
- Five portions can be two ready and three preparing. Started includes ready; neither can exceed the active quantity.
- A repeated request is applied once. Two cooks on the same order: the first wins, the second (older screen) gets `stale` and the name of who changed it, and can retry after refreshing.
- A shared kitchen line has one work item per station, each with its own progress, timings and cancellation notice. Ready at HOT never makes BAR ready.
- Modifier and instruction lines (paid modifiers are child kitchen lines; free modifiers are text) follow their parent item and are never counted as portions or items. Card counts and "x of y items ready" use top-level items only.
- **Station-order readiness** is derived: a card (one send at one station) is ready when every required top-level item there is ready or cancelled.

## 4. Additional orders and bill movements

- Each send (kitchen order) is its own card with its own work items. A new send to a bill is new work; earlier sends keep their status. The card shows "send 2 of 3" and the other send numbers.
- Completed work never returns to pending because the bill changed. Reconciliation runs after every collection, compares the source with the last reconciled values (`src_quantity_seen`, `src_void_seen`, `qty_active_seen`) and writes **system** events. It never changes `qty_started`, `qty_ready` or the status.
- **Reliable movement** (the linked sales line moved to another bill by an exact link, the whole quantity with it): progress stays with the work item, the card shows "moved to bill N" and a `source_moved` event is written.
- **Uncertain movement** (quantity fell without a void, a partial transfer, a split or a merge with no exact link): `identity_uncertain` or `source_quantity_reduced` event, `needs_review = 1` with the reason, `WF_SOURCE_IDENTITY_UNCERTAIN` in the Exception Centre. Progress is **not** transferred or reduced on a guess.
- A low-confidence link that never moved is shown as a "weak link" chip and is not a movement.

## 5. Cancellation management

### 5.1 Active quantity

`active = min(sent, sales quantity − voidQuantity)`, 0 for a voided bill, or the sent quantity without a reliable link. Only Quinos' own `voidQuantity` on the linked sales line is used. The negative void sales line and the negative kitchen line (Quinos' void send) are evidence only, so **the same cancellation is never deducted twice** (simulation S16: 4 − 2 = 2, not 0).

### 5.2 Stages

| Stage | Notice | Station sees | Exception |
|---|---|---|---|
| Before acknowledgement | `automatic` (no confirmation) | Struck-through item, "VOID" | `TXN_VOID_AFTER_SEND` |
| After acknowledgement | `required` | Red **Cancelled in Quinos — stop** banner and a **Confirm cancellation** button | `TXN_VOID_AFTER_SEND`; `WF_CANCEL_NOTICE_UNACKNOWLEDGED` if unconfirmed |
| During preparation | `required` | Same, with "2 already started, 0 ready (kept on record)" | Also `WF_VOID_AFTER_PREP_START` (stage `during_prep`) |
| After ready | `required` | Same | `WF_VOID_AFTER_PREP_START` (stage `after_ready`) |
| Partial quantity | as above, by stage | "3 → 2" and the new active quantity; progress above it raises a review | `TXN_VOID_AFTER_SEND`; `WF_PROGRESS_QUANTITY_INCONSISTENT` if progress exceeds it |
| Whole-bill void | as above, by stage, for every item on the bill | Same | Same |
| Uncertain association (weak link, or a void send no `voidQuantity` explains) | none: `needs_review` (`cancellation_uncertain`) | Review box for the supervisor | `WF_SOURCE_IDENTITY_UNCERTAIN` / `WF_VOID_UNATTRIBUTED` |

- Each cancellation writes a `source_cancelled` system event with the stage, evidence (`void_quantity` or `bill_void`), Quinos quantity and void quantity, and the started and ready quantities kept. Preparation history and completed work are never removed.
- A cancellation is **never assumed received** because it exists in Quinos. Station staff confirm it (`cancel_acknowledged`, with name and time), and the confirmation is shown on the card, in the history and on the Order Investigation timeline. While a notice is required, other actions on that item are refused.
- Cancellation notices sort first on the station board and have their own filter and count.
- No inventory adjustment, waste record or financial-loss classification is written anywhere. Findings carry `WASTE_NOT_CLASSIFIED`.

## 6. Supervisor corrections (`POST /kitchen/monitor/correct`)

- Permission `kitchen.monitor.correct`, station scope enforced. A reason of at least 5 characters is mandatory.
- The target status can be `acknowledged`, `preparing` or `ready`, with started and ready quantities (0 or a valid quantity, ready ≤ started ≤ active). Acknowledgement is never undone.
- A correction is a new event, `reopened` (moving back) or `corrected`, with the reason, a `corrects_event_id` link to the latest staff event and the before and after state in its details. Original events are never updated or deleted.
- The submission carries the version the supervisor saw; a stale one is refused.
- `resolve_review` clears `needs_review` once the supervisor has checked the source evidence. The linked `WF_SOURCE_IDENTITY_UNCERTAIN` or `WF_PROGRESS_QUANTITY_INCONSISTENT` exception then clears on the next check, and the exception keeps its subjects and history.
- Pending review is shown on the card (amber review box with the reason), in the station history (status "review") and in the Exception Centre.

## 7. Preparation timing

| Moment | Column | Clock |
|---|---|---|
| Quinos send | kitchen line `source_created_at` | Quinos terminal (shown as "terminal clock") |
| Display eligibility | `eligible_at`, `timing_basis` | Portal (Phase 3) |
| First screen observation | `screen_seen_at` | Portal (optional receipts) |
| Human acknowledgement | `acknowledged_at` | Portal |
| Preparation start | `prep_started_at` | Portal |
| Partial completion | `first_ready_at` | Portal |
| Full readiness | `ready_at` | Portal |
| Cancellation observed / confirmed | `cancel_observed_at` / `cancel_ack_at` | Portal |

The station history calculates **acknowledgement wait** (eligibility → acknowledgement), **preparation duration** (start → ready) and **total** (eligibility → ready). Quinos terminal times are shown separately, never mixed into durations.

Preparation thresholds (`monitor.prep_warning_seconds`, `monitor.prep_overdue_seconds`, per station) default to **0 = no threshold**. No expected preparation time is invented: without an approved standard the cards show elapsed time only, and `WF_PREP_OVERDUE` is never raised. A warning must be below the overdue threshold.

## 8. Kitchen Display interface

- **Counts:** Awaiting ack, Waiting long, Overdue, Scheduled, Acknowledged, Preparing, Ready, Cancellations.
- **Filters:** Needs action, Waiting, In preparation, Ready, Cancellations (with a badge), All. Station filter on the supervisor view.
- **Cards:** send sequence and related sends, terminal and portal times, per-item quantity progress text and bar ("2 ready · 3 preparing of 5"), started and ready by whom, preparation elapsed time, moved, weak-link and review chips, cancellation banner. Cancelled items with recorded progress read "Cancelled after 2 preparing (kept on record)".
- **Actions** (touch-sized, the server decides what each account may do): Ack + start, Start 1, Start all, Ready 1, All ready (n), Start order, Order ready, Confirm cancellation, Correct… (supervisor modal with status, quantities and reason).
- **Display-only accounts** see no action buttons and a "Display only" notice. The feed sends their permitted actions as false, and the server refuses any mutation regardless.
- **Ready orders** stay on the station view for `monitor.ready_visible_minutes` (default 15), then move to **Station history** (`GET /kitchen/monitor/history`: station, day, status and item filters, 50 per page). Hiding a card never deletes evidence.
- Polling, connection-loss banners, the stale-data warning and full-screen mode are unchanged from Phase 3. Polling is application-only.

## 9. Exception Centre integration

`WorkflowChecker` runs after the Phase 3 acknowledgement check (in `kitchen:check` and after each collection). It reuses fingerprint deduplication, re-observation that keeps supervisor decisions, burst grouping, station-cause grouping and evidence classification.

| Code | Raised for | Clears when |
|---|---|---|
| `TXN_VOID_AFTER_SEND` | A kitchen line whose active quantity fell below the sent quantity (confirmed `voidQuantity` or bill void) | The source no longer shows the cancellation |
| `WF_VOID_AFTER_PREP_START` | A station work item cancelled after preparation started or after ready | Same |
| `WF_CANCEL_NOTICE_UNACKNOWLEDGED` | A required notice unconfirmed after `monitor.cancel_ack_overdue_seconds` (default 120 s) | The station confirms |
| `WF_PREP_OVERDUE` | A send at a station preparing beyond its approved overdue threshold (only if > 0) | Ready or cancelled |
| `WF_PROGRESS_QUANTITY_INCONSISTENT` | Recorded progress above the active quantity | A supervisor corrects or resolves the review |
| `WF_SOURCE_IDENTITY_UNCERTAIN` | An uncertain bill movement or cancellation association (`needs_review`) | A supervisor resolves the review |
| `WF_VOID_UNATTRIBUTED` | A void send on a bill that no `voidQuantity` explains, after the integrity grace period | The source explains it |

Findings name the evidence class, keep "not proof of receipt" where a notice is involved, and carry `WASTE_NOT_CLASSIFIED`. Station findings skip the unassigned queue (station 0). Overdue station findings group under `MONITOR_CAUSE` with the rolling window.

## 10. Security and permissions

| Permission | Grants |
|---|---|
| `kitchen.monitor.prepare` | Start preparation (and the combined Ack + start, together with acknowledge) |
| `kitchen.monitor.complete` | Mark portions ready |
| `kitchen.monitor.cancel_ack` | Confirm cancellation notices |
| `kitchen.monitor.correct` | Supervisor reopen and correct, resolve reviews |

- Labelled in Security Settings. **Granted to nobody automatically**; no migration or seeder assigns them.
- Station scope (`StationAccess::canView` and `canAt`) is checked on every endpoint and every item: feed, progress, correct, receipts and history. A test calls each endpoint for a station the user cannot see.
- `GET /kitchen/monitor/history` needs `kitchen.monitor.history` or the station view; the navigation lists it under Live Kitchen Monitor.
- All mutations are POST with CSRF, throttled per staff member, and validated (ids, versions, quantities, request id format, reason length).

## 11. Migrations

Applied locally on 2026-12-22 with `php artisan migrate --database=mysql --path=database/migrations/kitchen`, after a `--pretend` check. Batch **22**. Both are guarded by `KitchenMigrationGuard` (application connection only, never Quinos).

| Migration | Change |
|---|---|
| `2026_12_26_000001_create_kitchen_category_snapshots` | New `kitchen_category_snapshots` (section 1) |
| `2026_12_26_000002_add_kitchen_preparation_workflow` | Work-item progress, timing, cancellation and review columns; event transition columns; unique (`work_item_id`, `request_id`); indexes (`station_key`, `ready_at`), (`eligible_at`) |

- Longest new identifier: 44 characters (MariaDB limit 64).
- `up()` refuses if existing events repeat a request id for one work item.
- `down()` refuses while any preparation progress, cancellation notice, review, screen receipt or Phase 4 event exists. The category migration refuses while category snapshots exist. Tests cover both refusals.
- Row counts before and after: only the new empty table was added; no existing row changed. No data was reset or truncated.

## 12. Query performance and storage

Measured in process on the simulation (SQLite, no OPcache, 20 repeats, 30 live orders, 123 work items). Every query ran on the application connection; the Quinos connection was **never opened**.

| Request | Median | Queries | Notes |
|---|---|---|---|
| Station feed | 43.9 ms (p95 104 ms) | 26 | 61 KB, 22 cards |
| Supervisor feed | 88.3 ms | 24 | 150 KB, 50 cards |
| Receipts, first call | 94.6 ms | 14 | 53 items recorded, 0 rows added |
| Receipts, repeat | 8.3 ms | — | 0 recorded |
| Ack + start | 9.3 ms | 28 | |
| Ready (partial) | 9.5 ms | | |
| Duplicate request | 8.5 ms | | stored result returned |
| Stale request | 8.6 ms | | |
| Correction | 12.6 ms | 23 | |
| Station history | 53.5 ms | 23 | |
| Workflow check | 89 ms | 160 | per collection; mostly one `observe()` per detection |

- **HTTP, several screens** (single-threaded `php -S`, so requests queue): 8 screens for 60 s, 96 requests, all 200, median 348 ms, p95 591 ms; 16 screens (4 per account), 192 requests, all 200, median 630 ms, p95 1.17 s, no 429. Production numbers need the server stack (gate G1).
- **Concurrent staff actions**: 8 items × 4 simultaneous processes (32 requests on the simulation SQLite): exactly 8 applied, 5 duplicate, 19 stale, 0 errors; one staff event per item.
- **MariaDB concurrency** (run 2026-12-22 on the development server, in the disposable database `gfs_kitchen_conc_disposable` with a restricted account; [phase5-implementation.md](phase5-implementation.md), section 10.4). **Every Phase 4 round held in both runs, with 0 deadlocks:**
  - Duplicate and stale `ack_start`, 6 items × 4 simultaneous calls: one applied per item; the rest `duplicate` or `stale`.
  - Overlapping multi-item selections, 9 items: each applied once.
  - Partial `ready`, two calls on the same version: one partial update, one `stale`.
  - Partial `ready`, quantity + 1 unversioned calls: every portion counted once, and the extra call refused `already_ready`.
  - Lost-update audit, 34 work items: version and quantities equal the sums of their events.
  - Row held by another transaction: two calls timed out after 2 s and saved nothing; the retry succeeded.
  - Failure injected between the work-item update and its event: the whole transaction rolled back; the next call succeeded.
- **Storage growth:** about 2.6 event rows per completed item (acknowledge, start, ready, plus any partial steps), and one audit row per supervisor-relevant event (46 audit rows for 52 events in the run). Work items are updated in place. Receipts and polls add no rows.

## 13. Simulation

`KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`: **72 checks, 0 failed, 12.6 s** (36 Phase 3 checks updated, plus Phase 4 scenarios S11–S22).

| Scenario | Covers |
|---|---|
| S11 | Normal completion: acknowledged → preparing → ready, derived order readiness, separate timings |
| S12 | Five portions (two ready, three preparing); paid modifier follows its item, free modifier as text; modifiers not counted |
| S13 | Shared item at HOT and BAR: independent workflows, no cross-station action |
| S14 | Additional send to a bill with completed work; send sequence and related bill shown |
| S15 | Cancellation before ack, after ack, during preparation, after ready: stage, notice, history kept, findings, no waste inferred |
| S16 | Partial void with duplicate evidence deducted once; completion above active refused; unattributed void send surfaced |
| S17 | Reliable transfer keeps progress; uncertain movement raises review and exception; supervisor resolves it |
| S18 | Two staff on one order; repeated and stale submissions; stale correction refused |
| S19 | Collector outage during preparation: not-current warning, no invented void, actions still recorded; recovery observes the cancellation |
| S20 | Screen reconnect and browser refresh: one receipt per item; retried tap saved once |
| S21 | Rolling station-cause window |
| S22 | Restricted (acknowledge-only), display-only and supervisor accounts |

New simulation accounts: `sim_hot2` (second HOT cook), `sim_restricted` (acknowledge only), `sim_viewer` (display only). Passwords are in the local `storage/app/kitchen-simulation/accounts.txt`, not in this document.

## 14. Tests and screenshots

### 14.1 Tests

`php artisan test`: **697 tests, 696 passed, 1 skipped** (the opt-in local-copy test), 7026 assertions, 165 s. That is the 669 Phase 3 baseline plus 28.

New `tests/Feature/Kitchen/PreparationWorkflowTest.php` (28 tests) covers: the full audit trail with partial readiness; acknowledgement required and the combined action; decimal quantities; permissions per action, display-only and acknowledge-only accounts; duplicate, stale and concurrent submissions; shared lines; acknowledgement-only stations; station scope on every endpoint; cancellation at every stage, partial voids with triple evidence counted once, whole-bill voids and unattributed void sends; reliable, uncertain and weak bill links; additional sends; supervisor reopen, correct, stale refusal and review resolution; receipts stored once; timing order and history durations; preparation overdue only with a threshold; the rolling window; zero Quinos queries; the shared rate limit; category names; migration rollback refusal. Existing tests were updated for the new migration count and the removed "show done" toggle. `npm run build` passes.

### 14.2 Screenshots

23 screenshots in `storage/app/kitchen-acceptance/phase4/` (not committed), taken with headless Edge against the simulation server with the reduced-motion preference, plus `report.json`. **0 JavaScript errors and no page-level horizontal scroll** in any shot (the wide history and settings tables scroll inside their own containers).

| Shot | Shows |
|---|---|
| `p4-station-hot-390-*`, `-768-dark`, `-1280-light` | Station view: counts, filters, cancellation banner, progress bars, ready card, partial readiness |
| `p4-display-hot-{1024,1280,1920,2560}-{dark,light}` | Full-screen display |
| `p4-display-hot-cancellations-1280-dark`, `p4-display-hot-ready-1280-light` | Cancellations and Ready filters |
| `p4-supervisor-1280-light`, `-1920-dark` | Supervisor view, all stations |
| `p4-supervisor-correction-1280-light` | Correction modal |
| `p4-history-hot-1280-light`, `p4-history-hot-cancelled-390-dark` | Station history with timing columns |
| `p4-viewer-display-only-1280-dark` | Display-only account: no actions |
| `p4-ack-only-390-light` | Acknowledge-only account |
| `p4-investigation-9016-1280-dark` | Bill investigation with the workflow event trail |
| `p4-exceptions-1280-light`, `p4-settings-1280-light`, `p4-rules-categories-1280-dark` | Exception Centre, Monitor Settings, category names |

Two display faults found in the screenshots were fixed before the final run: the cancellation banner squeezed its text beside the button at 390 px, and a cancelled item with progress read "2 preparing of 0" on the card and "Preparing" in the history.

## 15. Local application database

- `kitchen:check` on the local MariaDB copy: the monitor is paused because the collector is stale (expected locally). The reconciler checked 348 items and found 4 bill voids, raising **4 `TXN_VOID_AFTER_SEND`** exceptions.
- The first reconciliation flagged two unassigned work items (ids 148 and 191), which have only a low-confidence link, as `identity_uncertain` with `needs_review = 1`. That was a fault, since fixed: a weak link that never moved is not a movement. Those two append-only events and review flags remain in the local database as development data. A supervisor can resolve them with a correction, or they can be left; nothing was deleted.
- The MariaDB row-lock path (`lockForUpdate` with the conditional version update) was not load-tested here, to avoid polluting the local database. It was verified by design and on SQLite (section 12). It was then load-tested in the isolated disposable database (section 12, MariaDB concurrency): no deadlocks, no lost updates.

## 16. Deviations from the architecture

1. `WF_VOID_AFTER_COMPLETION` is folded into `WF_VOID_AFTER_PREP_START` (stage `after_ready`), and `TXN_BILL_VOIDED_OPEN_WORK` into `TXN_VOID_AFTER_SEND`.
2. Cancelled is derived, not a stored terminal status. There is no supervisor cancel action; source evidence is the only cancellation path.
3. No self-service undo window. All reopening is a supervisor correction with a reason. Acknowledgement is never undone.
4. Per-station skips are replaced by the audited Ack + start action and implicit start on ready (both need the prepare permission). Stations can track acknowledgement only.
5. "Pending Acknowledgement" still starts at display eligibility. Screen receipts are recorded separately and do not gate the workflow.
6. Workflow findings are **not** paused during a collector outage (Phase 3 acknowledgement alerts are), because they rest on evidence already collected.
7. A partial transfer, a split, or a quantity drop without a void is treated as uncertain and sent to review. Only an exact, whole-quantity movement keeps progress automatically.
8. Modifier voids are not detected separately; modifier lines follow their parent.
9. Not built: `WF_MODIFIER_AMBIGUOUS`, `WF_MODIFIER_TRUNCATED`, `WF_QUANTITY_INCREASED` as an exception (an increase is recorded as a `source_quantity_increased` event), `TXN_VOID_NOT_OBSERVED`. *(All four were built in the Phase 5A refinements: [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 13.4.)* (Correction, Phase 5A: `TXN_SOURCE_REMOVED_UNEXPECTEDLY` was built in Phase 1A, `IntegrityChecker`; it is now covered by `IntegrationAcceptanceTest` scenario I.)
10. Out of scope as instructed: printing, reprinting, printer commands, Expo, Collected, Served, customer screens, inventory deductions and production activation.

## 17. Unresolved business decisions

| Decision | Current default | Owner |
|---|---|---|
| Approved preparation standards per station or item | None: thresholds 0, no `WF_PREP_OVERDUE` | Kitchen management |
| How fast a cancellation notice must be confirmed | 120 s | Kitchen management |
| How long ready orders stay on screen | 15 min | Kitchen management |
| Which stations track preparation, and which only acknowledge | All track | Kitchen management |
| How waste and comps from cancellations after preparation are classified | Not classified (`WASTE_NOT_CLASSIFIED`) | Finance / management |
| Whether display-only accounts may send screen receipts | Allowed (receipts are not staff actions) | Security owner |
| Who receives the four new permissions | Nobody | Security owner |
| `tbl_categories` content and permissions on production Quinos | Unverified **[Prod?]**: add to the gate G1 checks | Quinos administrator |
| Grace period and burst thresholds tuned on production timings (roadmap Phase 4 exit) | Not possible until gates G1–G3 | Operations |
