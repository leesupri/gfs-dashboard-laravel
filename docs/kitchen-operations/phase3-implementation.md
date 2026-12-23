# Phase 3 implementation: Live Kitchen Monitor and station acknowledgement

Status: **implemented for local development (2026-12-22), awaiting review.** Not committed, pushed, merged or deployed. Nothing after Phase 3 starts until this phase is reviewed.

| | |
|---|---|
| Branch | `feature/kitchen-operations` (Phase 2 at `63ca19a`) |
| Environment | Development only: local `db_gfs_dashboard`, the local Quinos copy, and an isolated SQLite simulation (section 9). |
| Production gates | G1–G3 remain **open**. Nothing here connects to production Quinos. |
| Feature flags | All automatic flags stay **off**: collector schedule, exception detection, live lookup, notifications. Phase 3 adds no new automatic flag. |
| Quinos | Read-only, unchanged. The monitor, the feed and acknowledgement never open a Quinos connection (tests and measurement, section 10). |
| Release version | Unchanged |
| Tests | **669 tests: 668 passed, 1 skipped** (the opt-in local-copy test), 6565 assertions. That is the 647 Phase 2 baseline plus 22 new tests (section 12). |

Design documents updated by this phase: [architecture.md](architecture.md), [database-design.md](database-design.md), [workflow-and-statuses.md](workflow-and-statuses.md), [station-routing.md](station-routing.md), [order-integrity.md](order-integrity.md), [exception-management.md](exception-management.md), [performance-and-safety.md](performance-and-safety.md), [roadmap.md](roadmap.md). Section 13 lists every place where the implementation differs from the Phase 0 design.

> **What acknowledgement means.** An acknowledgement records that a staff member at a station accepted an item on the portal monitor. It does not change Quinos, does not bump or complete anything, and **is not proof that a paper ticket printed** or that the food was prepared. Paper tickets remain the production system. Every screen, the investigation page and the Exception Centre use this wording.

---

## 1. Phase 2 refinements

### 1.1 Category no-preparation rules with item overrides

- **Rules page** (`/kitchen/rules`, permission `kitchen.exceptions.rules`) gains **Exclude a whole category** and **Keep one item expected (override)**.
- **Precedence** (`NoPreparationPolicy`, most specific first):
  1. an item override (`item_id`, effect `include`) keeps the item expected whatever a category or description rule says;
  2. an item rule (`item_id`, `exclude`);
  3. a category rule (`category_id`, `exclude`), using the item's category **in force when the line was created** (configuration timeline), not today's;
  4. a description-prefix rule.
- **Preview before applying.** A category rule can only be applied from `/kitchen/rules/category-preview`. The preview lists every item now in the category, with:
  - its Kitchen Display and paper routing;
  - its outcome: excluded, kept by an override, or already excluded.
  Items Quinos does route to a kitchen are flagged, because excluding them silences missing-record checks. The page states that items joining the category later are excluded too.
- **Hash-bound.** The form carries a hash of the reviewed list. If the category changed since the preview, the rule is refused and the preview is shown again.
- **Reason, permission and audit.** A reason (5–255 characters) is required. Each create and deactivate writes `staff_audit_logs` (`kitchen_rule.create` / `kitchen_rule.deactivate`); a category rule's entry records the preview counts.
- **Nothing automatic.** No rule is ever created for unrouted items. Rules apply from the next `kitchen:check`; existing exceptions are not changed until then.
- All three checkers use the one policy: `IntegrityChecker` (transactions), `ConfigIntegrityChecker` and `RoutingDiagnostics`.

### 1.2 Configurable freshness and change window

| Setting | Default | Range | Env (fallback) |
|---|---|---|---|
| Configuration evidence stale after (`CFG_SNAPSHOT_STALE`) | 3600 s | 300–86400 s | `KITCHEN_CONFIG_STALE_AFTER_SECONDS` |
| Configuration change window (`TXN_ROUTING_UNCERTAIN`) | 120 s | 0–1800 s | `KITCHEN_CONFIG_CHANGE_WINDOW_SECONDS` |

Both are also editable on **Monitor Settings** (section 4.2), with a reason and history.

### 1.3 Retention and evidence preservation

- **Retention.** It stays provisional at **400 days**. Nothing is pruned, and no pruning code exists.
- **System Health** (`kitchen:storage`) now measures the Phase 3 tables too, and states what any future pruning must keep regardless of age:
  - the evidence of unresolved exceptions and open incidents;
  - configuration history;
  - supervisor decisions, notes and acknowledgements.
- **Rollback protection.** Both Phase 3 migrations refuse to roll back over supervisor data (section 3).

### 1.4 Unverified configuration findings

- **Evidence class.** `CFG_ONLY_INACTIVE_PRINTERS` and `CFG_PRINTER_UNKNOWN_REF` are now **uncertain**, not inferred, because what Quinos does with an inactive or unknown printer was never verified.
- **Extra finding.** `CFG_PRINTER_UNKNOWN_REF` also carries the finding `UNKNOWN_PRINTER_UNVERIFIED` (unavailable): "reported as unverified configuration, not as a missing route".
- **Unchanged.** Unknown routes stay `ROUTING_STATION_UNRESOLVED` / `TXN_ROUTING_UNCERTAIN`, as in Phase 2.

---

## 2. Live Kitchen Monitor

### 2.1 Work items

- **What a work item is.** `WorkItemBuilder` places each collected kitchen line at its portal station(s): one row in `kitchen_work_items` per **kitchen line per station**.
- **Which stations.** A line shared by two stations has two work items. The station comes from the station text resolved with the configuration **in force at send time** (`StationResolver`, Phase 2): every station whose `prepare` or `expo` assignment was in force.
- **Unassigned queue.** Anything uncertain goes to the unassigned queue (`station_key` 0) for a supervisor; nothing is guessed:
  - ambiguous or unknown text;
  - printers with no station in force;
  - a mapping applied only later.
- **Stations never move.** A work item keeps its station when the mapping changes later.
- **Void sends.** Negative kitchen lines (Quinos' void send) are evidence on the card, never work.
- **Where it runs.** The builder runs after each collector cycle (`KitchenCollector`) and before each check. Polling does not run it: the feed reads the stored work items only.

### 2.2 Display eligibility and timing basis

- Quinos `display` = `created` + the item's preparation time, on the **sending terminal's** clock (Phase 1 clock evidence).
- The delay (`display − created`) does not depend on the clock. So:

  **eligible_at = first time the portal observed the line + max(0, display − created)**, on the portal clock.

  It is never earlier than the truth by more than one collector interval, so "overdue" is never claimed early.

| `timing_basis` | Meaning | Threshold applied |
|---|---|---|
| `observed` | First seen while kitchen lines were monitored continuously | Yes |
| `scheduled` | As observed, with a preparation delay (eligible later than sent) | Yes, from the display time |
| `outside_coverage` | First seen in the first cycle of a coverage period (collector start or after a gap), or late, with a send time more than 120 s (`timing_tolerance_seconds`) before that: it may have waited unseen | **No** |
| `unavailable` | No send time recorded | **No** |

### 2.3 Pages

| Page | Route | Permission |
|---|---|---|
| Supervisor view | `/kitchen/monitor` | `kitchen.monitor.all` (a station-only user is redirected to their station) |
| Station view | `/kitchen/monitor/stations/{id}` | `kitchen.monitor.station` for an assigned station, or `kitchen.monitor.all` |
| Full-screen display | `/kitchen/monitor/stations/{id}?display=1` | as the station view; no portal shell |
| Monitor Settings | `/kitchen/monitor/settings` | `kitchen.monitor.configure` |
| Feed (JSON) | `GET /kitchen/monitor/feed?station=<id\|all\|unassigned>` | as the page, checked again per request |
| Acknowledge (JSON) | `POST /kitchen/monitor/acknowledge` | `kitchen.monitor.acknowledge` plus access to the item's station |

### 2.4 Cards: one send at one station

- **Grouping.** A card is **one Quinos kitchen order (one send) at one station**. It is not the whole bill: a bill sent three times gives three cards. Each card says "send N of M" and links back to the bill, so additional orders stay tied to their original bill.
- **Card header:**
  - table, order number, current table (if the bill moved) and bill reference;
  - station;
  - send time (terminal clock, labelled) and display-eligibility time;
  - time elapsed since display eligibility;
  - state chip.
- **Each item shows:**
  - quantity and name;
  - modifiers, with child lines that have their own kitchen line marked as such;
  - preparation instructions (remark lines);
  - acknowledgement status (who and when);
  - chips for each of these:
    - routing uncertain;
    - sent while monitoring was interrupted (outside coverage);
    - shows in X (Quinos preparation time);
    - voids not visible;
    - bumped on a Quinos screen (Quinos `completed`, shown as source evidence only).
- **Cancellation evidence.** Quinos `voidQuantity` shows as "VOID" (fully voided: struck through, not acknowledgeable) or "QTY CHANGED 3 → 2" (partial). A voided bill cancels everything. Void sends on the bill are listed on the card.
- **Item states:** `cancelled`, `acknowledged`, `scheduled`, `untimed`, `normal`, `warning`, `overdue`.
  - `cancelled` is derived from evidence; it is not stored.
  - `untimed` covers outside-coverage and unavailable timing: no threshold, no alert.
- **Count tiles:** waiting (all), waiting long, overdue, time unknown, scheduled, acknowledged.
- **Supervisor view** adds:
  - station tabs with waiting and overdue counts and a "screen connected" dot;
  - the unassigned queue;
  - search by bill, table, order number, item and station;
  - a show-acknowledged toggle;
  - links to Order Investigation (per bill) and the Exception Centre (`WF_ACK_OVERDUE`).

---

## 3. Station acknowledgement

`Acknowledgement` writes **only the application database**. It never writes Quinos and never sets a Quinos `completed` or employee field. A test asserts that `completed` stays `null`.

| Rule | How |
|---|---|
| Per kitchen line per station | The acknowledged row is the work item. A line shared with another station leaves that station's work item pending. |
| Parent with its modifiers | Child lines (modifiers with their own kitchen line) and remark lines at the same station are acknowledged with their item. |
| Who, where, when, what | `acknowledged_by`, `acknowledged_at` on the work item. A `kitchen_work_item_events` row per item with the actor, station, `request_id`, via (`item` / `order`) and `source_snapshot` (the kitchen line as it was when acknowledged). |
| Item or whole card | Per-item "Ack" buttons, and "Acknowledge order (N)" for every pending item on the visible card. |
| Idempotent | Repeating a request (same `request_id`, double tap, retry after a timeout) changes nothing and replies `already_yours`. |
| No overwriting | Each item is a conditional update of the **pending** row. Of two overlapping requests exactly one wins; the other is told who acknowledged it and when (`already_acknowledged`). |
| Nothing to prepare | Fully voided items and items of a voided bill are refused (`cancelled`). |
| Station access | Every id in the request is checked against the staff member's stations on the server; one foreign id refuses the request (403). |

A viewer without `kitchen.monitor.acknowledge` sees the same cards with no buttons, plus a notice.

---

## 4. Timing, thresholds and configuration

### 4.1 Thresholds

| Band | Default | Meaning |
|---|---|---|
| Normal | under 120 s | |
| Warning | 120 s to under 300 s | Amber on the card |
| Overdue | 300 s or more | Red; can raise `WF_ACK_OVERDUE` |

- **Counting basis.** Thresholds count from **display eligibility**, not order creation. A croissant with a 10-minute preparation time is `scheduled` until it becomes eligible, then counts from there.
- **Not applied** to:
  - `outside_coverage` / `unavailable` timing;
  - cancelled quantities;
  - acknowledged items.
- **Station overrides.** Each station can override warning and overdue; the system value applies otherwise. Env fallbacks: `KITCHEN_MONITOR_ACK_WARNING_SECONDS`, `KITCHEN_MONITOR_ACK_OVERDUE_SECONDS`.

### 4.2 Monitor Settings (`kitchen.monitor.configure`)

`KitchenSettings` stores values in `kitchen_settings` (scope `system` or `station`) over the `config/kitchen.php` defaults.

| Key | Default | Range | Per station |
|---|---|---|---|
| Acknowledgement warning after | 120 s | 30–3600 | yes |
| Acknowledgement overdue after | 300 s | 60–7200 | yes |
| Screen refresh interval | 5 s | 3–60 | |
| Refresh while the tab is hidden | 60 s | 15–600 | |
| Keep acknowledged items visible for | 15 min | 1–240 | |
| Monitor window | 12 h | 1–48 | |
| Configuration evidence stale after | 3600 s | 300–86400 | |
| Configuration change window | 120 s | 0–1800 | |

- **Validation.** Every change needs a reason and is range-checked. Warning must stay below overdue, checked against the effective pair.
- **Stale pages.** A change is refused if another supervisor changed the value since the page loaded (the form carries the expected value).
- **History.** Every change is written to `kitchen_setting_changes` (old value, new value, reason, actor) and shown as history.
- **Reset.** "Reset to default" removes the stored value.
- **Station staff.** The same page assigns staff to stations (`kitchen_station_staff`). Only staff who already hold `kitchen.monitor.station` can be assigned, and assigning and removing are audited.

---

## 5. Exception Centre integration

`AcknowledgementChecker` runs inside `kitchen:check` (manual; scheduled only when `KITCHEN_EXCEPTION_DETECTION_ENABLED=true`, default off). It uses the existing `ExceptionRecorder`.

- **`WF_ACK_OVERDUE`: one exception per kitchen order (send) per station**, never per item.
- **Raised only when all of these hold:**
  - the kitchen record exists and is placed at an active station with certainty;
  - its timing is observed or scheduled and past the station's overdue threshold;
  - it is not voided;
  - collection is current.
- **Distinguished from a missing kitchen record.** It never stands in for a missing record (`TXN_EXPECTED_NOT_OBSERVED`). Findings say so explicitly: `KITCHEN_RECORD_OBSERVED` (confirmed: the record exists) and `ACK_NOT_RECORDED`.
- **Deduplication.** A repeated observation updates the same exception (fingerprint `kitchen order|station`).
- **Supervisor decisions are kept.** A resolved or dismissed exception stays closed when observed again; this is not a recurrence.
- **Clearing.** The condition clears (AutoCleared while Open) when every item is acknowledged or voided. Recurrence and incidents work as for every other code.
- **Grouping.** Two or more overdue orders at one station in the same clock hour fold under a **`MONITOR_CAUSE`** parent ("Several orders waiting at one station: check the station screen and its connection first"). Each child keeps its own status.
- **Collector outage.**
  - While the collector is stale, nothing is raised or cleared: `COL_COLLECTOR_STALE` is the one monitoring-health finding, not hundreds of item alerts.
  - Lines first seen after a gap are `outside_coverage` and never raise an alert.
- **Monitor health shown.** Every monitor page shows the last successful collection, current coverage, and the configuration freshness state.
- **Order Investigation.** Each kitchen line shows a "Monitor:" box: station or unassigned, eligibility and basis, routing note, acknowledged by whom and when (or "not acknowledged"), and events. The timeline gains "Kitchen line X acknowledged at HOT by …" entries. Acknowledgement evidence is labelled "not proof of printing".

---

## 6. Responsive and full-screen operation

- **Station view.** Large cards (`text-lg` items), touch-friendly buttons (48 px high), and a station select for staff with more than one station.
- **Full-screen display.** No portal shell. It has a clock, "acknowledging as …", an acknowledged toggle, a light/dark switch, browser full screen and Exit.
- **Columns.** 1 column on mobile, 2 at `md`, 3 at `xl`, 4 at 2200 px (station) / 5 (supervisor).
- **Theme.** The existing GFS Portal theme (Sora, CSS variables), light and dark.
- **Times.** Shown in the app timezone (WIB), whatever the browser's timezone.
- **Checked (section 12):** 390, 768, 1024, 1280, 1920 and 2560 px, light and dark. There is no page-level horizontal scroll.

---

## 7. Refresh and connectivity

`resources/js/pages/kitchen-monitor.js` (Alpine component `kitchenMonitor`):

| Requirement | Implementation |
|---|---|
| Local database only | The feed reads `kitchen_*` tables. Collection is the collector's job alone; polls never trigger it. |
| Configurable interval | `refresh_seconds` (5 s), sent with every feed so screens pick up changes. |
| No overlap | One request in flight per screen; a due poll is skipped while one is pending. |
| Hidden tab | Slows to `hidden_refresh_seconds` (60 s). Becoming visible, or the browser going online, refreshes at once. |
| Unchanged | `since=<version>` returns a short `unchanged` reply (about 0.8 KB) instead of the cards. |
| Connection loss | A red banner ("Connection problem … showing the last successful refresh at HH:MM:SS") with Retry. The cards stay visible. |
| Never stale as current | After 3 refresh intervals (at least 20 s) without fresh data, the board is marked **Not current** and dimmed, and the live dot turns grey. Server-side collector staleness shows its own banner. |
| Last refresh | Status strip: live dot, last refresh, last collection, coverage, configuration state. |
| Multiple screens | Each poll costs application-database reads only: 0 Quinos queries per screen (section 10). A screen heartbeat (cache only) drives the "connected" dot. |

**Rate limits.** Feed: 240 requests a minute; acknowledge: 120 a minute. Both count **per staff member and endpoint**, so polling never uses up the acknowledgement allowance. A plain `throttle:N,1` is keyed by client IP in this portal, which would make every screen behind one address share a counter.

**Page log.** Successful feed polls are **not** written to `user_page_logs`. One screen at 5 s would add about 17,000 identical rows a day. Refused or failed polls and every page view are still logged.

---

## 8. Security and permissions

None is granted automatically. Grant them by hand in **Settings → Security**:

| Permission | Grants |
|---|---|
| `kitchen.monitor.station` | View the stations the staff member is assigned to (Monitor Settings → station staff) |
| `kitchen.monitor.all` | View every active station, the supervisor view and the unassigned queue |
| `kitchen.monitor.acknowledge` | Acknowledge, only at stations the member may view |
| `kitchen.monitor.configure` | Monitor Settings: thresholds, refresh, configuration windows, station staff |

- **Server-side enforcement.** `StationAccess` enforces access on every page, feed poll and acknowledgement. A station user asking for another station or `all` gets 403. A station user with no active assignment sees "You are not assigned to any active kitchen station."
- **Menu.** It follows the permissions: "Live Kitchen Monitor" and "Monitor Settings".
- **Throttling.** Both JSON endpoints are rate-limited (section 7).
- **CSRF and idempotency.** Acknowledge requires the CSRF token and a client `request_id`.

---

## 9. Development simulation

The local Quinos copy cannot produce new orders, so Phase 3 adds an isolated simulation.

### 9.1 Isolation

`SimulationMode` is honoured only when the process environment has **`KITCHEN_SIMULATION=1`** (read with `getenv`, not `.env`) **and** `APP_ENV` is `local` or `testing`. In production it refuses. When active it rewires, before anything connects:

- **Databases.**
  - The application connection points at `storage/app/kitchen-simulation/app.sqlite`.
  - The Quinos connection points at `quinos.sqlite`, built by `SyntheticQuinosSchema`, which refuses any non-SQLite connection.
  - Every other connection points at a non-existent `blocked-*.sqlite` file.
- **Everything else.** Its own session cookie and session files, file cache, compiled views and mail `array`. The Vite dev server is ignored (built assets are used).
- **Banner.** Every page shows an amber banner: "SIMULATION — synthetic data only. Not Quinos, not the portal database."
- **Assertion.** `assertIsolated()` runs before every simulation command and refuses unless every connection used is SQLite inside the simulation directory.

No simulated transaction is ever inserted into Quinos or the portal database. After `setup`, `order` and `collect`, the local `db_gfs_dashboard` counts were compared before and after: unchanged.

### 9.2 Commands

```bash
KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify      # rebuild the simulation and run every scenario
KITCHEN_SIMULATION=1 php artisan kitchen:simulate setup       # rebuild with stations and staff only
KITCHEN_SIMULATION=1 php artisan kitchen:simulate order HOT --items=3
KITCHEN_SIMULATION=1 php artisan kitchen:simulate collect
KITCHEN_SIMULATION=1 php artisan kitchen:simulate live --minutes=20   # a new order about once a minute, collected continuously
KITCHEN_SIMULATION=1 php artisan kitchen:simulate status

# Browse it (the built-in server must run from public/):
cd public && KITCHEN_SIMULATION=1 php -S 127.0.0.1:8095 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
```

- **Synthetic data.** Stations HOT, BAR and PASTRY, plus a cashier paper printer.
- **Accounts.** `sim_supervisor` (all), `sim_hot`, `sim_bar`, `sim_pastry` (station + acknowledge), `sim_viewer` (HOT, view only).
- **Passwords.** Random, regenerated by `verify`/`setup`, and written to `storage/app/kitchen-simulation/accounts.txt`. They are never printed. The simulation directory is under `storage/app`, which git ignores.

### 9.3 Scenarios (all pass: 36 checks, about 4 s)

`verify` runs on a frozen clock starting at five past the previous hour. Scenario S8 runs inside S7.

| # | Scenario | Checks include |
|---|---|---|
| S1 | New incoming orders | Work items per station; normal → warning → overdue from eligibility |
| S2 | Multiple sends to one bill | Separate cards, "send 2 of 2", same bill |
| S3 | Free and paid modifiers, instructions | Modifier and remark shown; acknowledged with the parent |
| S4 | Shared line across stations | Mixed Platter at HOT and BAR; acknowledging at HOT leaves BAR pending |
| S5 | Delayed display eligibility | Croissant (10 min) is scheduled, then counts from its display time |
| S6 | Duplicate and overlapping requests | Same `request_id` idempotent; second staff member told who won; nothing overwritten |
| S7 | Late records, collector interruption and recovery | Late line is `outside_coverage`; stale collector: no item alerts, `COL_COLLECTOR_STALE`, cards kept; recovery resumes |
| S8 | Stale screens | Heartbeat ages; feed flags not current |
| S9 | Cancelled and partially voided items | Void sends never work items; partial void shows 3 → 2 and stays acknowledgeable; full void cancelled |
| S10 | Supervisor investigation | One `WF_ACK_OVERDUE` per send and station; findings distinguish missing acknowledgement from missing record; investigation shows work items; resolved decision kept on re-observation; acknowledging clears; `MONITOR_CAUSE` group |

**Later scenarios** are described in their own phase documents. They all run with the same `verify` command, which now has **154 checks**:

| Scenarios | Phase | Document |
|---|---|---|
| S11–S22 | Preparation workflow | [phase4-implementation.md](phase4-implementation.md), section 11 |
| S23–S30 | Recovery | [phase5-implementation.md](phase5-implementation.md), section 10 |
| S31–S44 | Expo coordination and refinements | [phase6a-implementation.md](phase6a-implementation.md), sections 10 and 16.7 |
| S45–S56 | Collection, runner and serving | [phase6b-implementation.md](phase6b-implementation.md), section 14 |

Phase 6B added the synthetic service accounts `sim_runner`, `sim_runner2`, `sim_waiter` (sees others), `sim_pass_screen` (shared screen), `sim_service_viewer` (display only) and `sim_runner_bar` (BAR only).

`KitchenSimulationTest` runs the same scenarios in PHPUnit (in-memory SQLite) and checks the refusals:
- MySQL as the synthetic Quinos;
- production;
- a missing flag.

---

## 10. Performance

Measured locally (2026-12-22) on the simulation: SQLite, PHP 8.5 CLI, no OPcache, Windows dev PC. About 50 work items, 40 pending, 26 cards on the supervisor view.

### 10.1 Per request (in process, 30 repeats)

| Endpoint | Median | p95 | Queries (app DB) | Quinos queries | Payload |
|---|---|---|---|---|---|
| Station feed (HOT, 12 cards) | 22 ms | 32 ms | 26 | 0 | 20.9 KB |
| Station feed, unchanged (`since`) | 21.5 ms | 23.6 ms | 26 | 0 | 0.8 KB |
| Supervisor feed (all, 26 cards) | 36.9 ms | 44.7 ms | 24 | 0 | 45.7 KB |
| Supervisor search (`q=T0`, 13 cards) | 37.4 ms | 41.7 ms | 24 | 0 | 24.2 KB |
| Supervisor unassigned | 36.5 ms | 39 ms | 24 | 0 | 1.4 KB |
| Acknowledge (order card) | 56.5 ms | | 24 | 0 | 0.1 KB |
| Acknowledge repeated (idempotent) | 8.4 ms | | 21 | 0 | 0.1 KB |

- **Query counts.** About 10 of the queries are framework and session work: staff user, permissions, table-existence checks, settings.
- **Unchanged replies.** The unchanged reply saves payload, not queries: the version is computed from the same rows.
- **Page log.** Before the change in section 7, every poll also wrote a `user_page_logs` row.

### 10.2 Several screens (one refresh round, in process)

| Screens | Round time | App-DB queries | Quinos queries |
|---|---|---|---|
| 1 station + 1 supervisor | 60 ms | 50 | 0 |
| 4 + 1 | 128 ms | 128 | 0 |
| 8 + 1 | 245 ms | 232 | 0 |
| 16 + 1 | 411 ms | 440 | 0 |

Cost grows linearly with screens. **The Quinos query count stays 0**: `DB::getConnections()` never contains the Quinos connection after polling and acknowledging. A test asserts the same against the application connection list.

### 10.3 HTTP, concurrent screens (60 s, all screens polling every 5 s)

Server: `php -S`, which is **single-threaded**, so concurrent requests queue. Production runs php-fpm with several workers.

| Screens | Requests | Median | p95 | Max | Errors | Mean payload |
|---|---|---|---|---|---|---|
| 4 | 48 | 114 ms | 170 ms | 289 ms | 0 | 8.1 KB |
| 8 | 96 | 191 ms | 333 ms | 348 ms | 0 | 9.0 KB |
| 16 | 192 | 379 ms | 1088 ms | 1533 ms | 0 | 12.9 KB |

- **Results.** Every request returned 200; there were no 429s. The load added no page-log rows.
- **Browser behaviour.** Checked in headless Edge on the HOT display:
  - acknowledging sends one POST and then one feed refresh;
  - offline shows the connection banner at once and "Not current" after 3 intervals, with the cards kept;
  - recovery is immediate when the browser goes online;
  - a hidden tab made 0 polls in 20 s; once visible, 4 polls in 20 s.

### 10.4 Migration identifiers

All identifiers are at most 64 characters, checked with `--pretend` on MariaDB. The longest is `kitchen_work_items_line_station_unique` (38).

---

## 11. Migrations

| Migration | Adds | `down()` |
|---|---|---|
| `2026_12_25_000001_add_kitchen_rule_categories` | `kitchen_no_preparation_rules.effect` (`exclude` / `include`) | Refuses while a category rule or an item override exists |
| `2026_12_25_000002_create_kitchen_monitor_tables` | `kitchen_work_items`, `kitchen_work_item_events`, `kitchen_settings`, `kitchen_setting_changes`, `kitchen_station_staff` | Refuses while any acknowledgement event, acknowledged item, stored setting or station staff assignment exists |

- **How to run.** As every kitchen migration, by hand, never by a default `migrate`:
  ```bash
  php artisan migrate --database=mysql --path=database/migrations/kitchen --pretend   # check first
  php artisan migrate --database=mysql --path=database/migrations/kitchen
  ```
  The existing guards still apply: never Quinos, never production without `KITCHEN_ALLOW_PRODUCTION_MIGRATIONS`, never a forbidden host.
- **Applied locally.** Batch 21. Only the new, empty tables were added; existing evidence counts were unchanged.
- **First local check.** `kitchen:check` then built 348 work items from the existing local history. All are unassigned with `outside_coverage` timing: no station mapping is applied locally, and they predate monitoring. The acknowledgement check paused (`collector_stale`) with 0 detections.
- **Existing tests updated.** `KitchenSafetyTest` now expects 9 kitchen migration files, and the Phase 2 rollback test uses `--step=4`.

---

## 12. Tests and screenshots

### 12.1 Tests

Full suite: **669 tests, 668 passed, 1 skipped** (opt-in local copy), 6565 assertions, 134 s.

| File | Tests | Covers |
|---|---|---|
| `KitchenMonitorTest` | 15 | Work items per station and unassigned; feed grouping and bill relationship; per-station idempotent no-overwrite acknowledgement (Quinos `completed` stays null); parent with modifier and remark; voided refused; access matrix (403s, redirect, none page, viewer, settings, staff audit); polling and acknowledgement on the application connection only; polling does not use up the acknowledgement limit; successful polls not page-logged; overdue detection, dedupe and auto-clear; stale collector pause; thresholds from eligibility with station overrides; settings validation, stale pages, audit, reset; pages and menu; rollback refused |
| `NoPreparationCategoryTest` | 3 | Precedence; preview, hash, reason, audit, override and include-only-for-item; category migration rollback refused |
| `KitchenSimulationTest` | 4 | All scenarios; refusals |
| Existing kitchen tests | | Unchanged apart from the migration count and rollback step; `KitchenQuinosFixture` now builds its tables with `SyntheticQuinosSchema` |

Other checks:
- `npm run build`: OK; the Vite dev server's `public/hot` was left in place.
- `php artisan view:cache`: OK.
- `php -l` on every new file.

### 12.2 Screenshots

Thirty-two screenshots from the simulation, in `storage/app/kitchen-acceptance/phase3/` (git-ignored):

- **Supervisor view:** 390, 768, 1024, 1280, 1920 and 2560 px, light and dark.
- **Station view (HOT):** 390 light and dark, 768 dark, 1280 light.
- **Full-screen display:**
  - HOT at 1024, 1280, 1920 and 2560, light and dark;
  - BAR at 390 dark and 768 light.
- **Access and settings:** the view-only station user, the 403 for another station, and Monitor Settings at 390 and 1280.
- **Other pages:** the Exception Centre filtered to `WF_ACK_OVERDUE`, Order Investigation for bill 9001, and System Health retention.
- **Behaviour:** after acknowledgement, connection lost, and connection lost and no longer current.

---

## 13. Known limitations and deviations from the Phase 0 design

1. **New code `WF_ACK_OVERDUE`.** The Phase 0 workflow named `WF_*` codes generally; this is the first. `MONITOR_CAUSE` is a new group code alongside `ROUTING_CAUSE`.
2. **Only two stored statuses.** Work items are `pending` or `acknowledged`.
   - Cancelled is derived from Quinos void evidence at read time, so a later un-void is reflected.
   - There is no stored "Awaiting display": scheduled is derived from `eligible_at`.
   - The Phase 0 states Preparing, Ready, Served and Bumped are out of scope.
3. **Delivered to screen is not recorded.** The screen heartbeat is cache-only ("screen connected" dot). No per-item "delivered" status is stored.
4. **The unchanged reply is not HTTP 304.** It is a short JSON `unchanged` body with the same query cost as a full reply. The Phase 0 design suggested an ETag/304.
5. **The refresh interval is 5 s, not 3 s**, as requested; it can be configured from 3 to 60 s.
6. **Category rules show category ids, not names.** Category names are not collected yet. The preview lists the items in the category to make the choice concrete.
7. **Paid modifiers are modelled without prices.** Prices are not collected; the card shows the modifier, not its price.
8. **Grouping is by clock hour.** `MONITOR_CAUSE` groups per station per clock hour of eligibility, so a burst across the hour (11:58–12:03) gives two groups.
9. **Local history is all unassigned and untimed.** The 348 local work items have no station mapping applied and predate monitoring, so they show as unassigned / outside coverage and never alert.
10. **Simulation limits.** SQLite allows one writer at a time (busy timeout 10 s, immediate transactions), and `php -S` is single-threaded. Concurrent HTTP numbers measure queueing on that server, not php-fpm and MariaDB. Production-like numbers need the server stack (gate G1).
11. **Queries per poll.** There are about 24–26 per poll, of which about 10 are framework and session work. They are bounded (indexed by station, status and eligibility, capped at `max_cards` 200), but have not been tuned further.
12. **Rate limits elsewhere.** Numeric `throttle:N,1` limits elsewhere in the portal are keyed by client IP and shared across routes. Only the kitchen monitor routes were changed; the others are pre-existing and out of scope.

### Out of scope (not built)

Preparation completion or bumping, expo and collection, reprinting or printer commands, automatic email or sound alerts, Quinos writes, production activation.
