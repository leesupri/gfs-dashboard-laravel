# Phase 6A implementation: Expo Display and multi-station order coordination

Status: **built locally and conditionally accepted for local development; refinements built (section 16), awaiting review. Not committed, not deployed.** This is development only:

- no production Quinos connection, no Quinos write and no Quinos configuration change;
- no printer command;
- no change to `.env`, the release version, Recipe Studio, Microsoft Graph, the Report Cache or the existing reports;
- automatic feature flags stay off and production gates G1–G3 stay open;
- the local disposable database was not reset.

Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

The Expo Display shows, per send, what is ready to collect, what is partly ready and what is still waiting, across stations. It is a **read-only layer derived from station progress**. It adds no second preparation workflow, records no Expo status and never queries Quinos.

| | |
|---|---|
| Baseline before this phase | 761 tests; simulator 98 checks; MariaDB final verification 22 rounds, 253 calls, 406 rules ([phase5a-integration-acceptance.md](phase5a-integration-acceptance.md)) |
| After this phase | **788 passed, 1 skipped (8,656 assertions)**; simulator **115 checks, 0 failed** (S31–S40 add 17) |
| After the refinements (section 16) | **796 passed, 1 skipped (8,902 assertions)**; simulator **123 checks, 0 failed** (S41–S44 add 8); no migration |
| Migration | one new kitchen migration, four nullable columns, applied locally as batch 25 (section 9) |
| Permissions | two new: `kitchen.expo.view`, `kitchen.expo.supervise`. Neither is granted to anyone (section 8) |
| Out of scope | collection or served confirmation, waiter assignment, reports, automatic printing, printers, the Windows Printer Monitor, production activation. Phase 6B has not started. |

Contents:

1. Scope and safety
2. Architecture
3. Readiness rules
4. Coordination policies
5. Additional orders and bill movements
6. Display modes and refresh
7. Exception Centre
8. Security and permission matrix
9. Data model and migration
10. Simulation and tests
11. Performance
12. Screenshots
13. Business decisions
14. Limitations
15. Files
16. Refinements after conditional acceptance

---

## 1. Scope and safety

- **Reads the application database only.** Pages, feed and checker use local snapshots and work items. Tests (`DB::listen`), simulation S40 and the performance runs all record **0 queries on any non-application connection**.
- **Writes nothing to kitchen work.** Opening the Expo changes no work item, event or exception. The only writes are:
  - the coordination policy recorded on new work items when they are created (section 4);
  - the findings that `kitchen:check` records in the Exception Centre (section 7).
- **No timing alert.** There is no approved Expo time standard, so no "overdue at the pass" finding exists. Elapsed time is shown; the collection timing (section 16.2) is visual only, from proposed thresholds.
- **Collection is unchanged.** The Expo reuses what the collector already stores, so its load on Quinos is zero however many screens run.

## 2. Architecture

```mermaid
flowchart LR
    Q[(Quinos<br/>read-only)] -->|collector| S[(Local snapshots)]
    S --> W[Station work items<br/>Phase 3–5A]
    W -->|station actions| W
    W --> C[Coordination<br/>derived, read-only]
    C --> F[ExpoFeed<br/>scope, filters, sort]
    F --> O[Operational Expo]
    F --> D[Full-screen display]
    F --> V[Supervisor coordination]
    C --> K[CoordinationChecker<br/>kitchen:check]
    K --> E[Exception Centre]
```

- **`Coordination`** recomputes every group on each call from the work items, source lines, line links, sales and bill snapshots, stations, the no-preparation policy, open exceptions and recovery cases. The number of queries is fixed per call, whatever the number of sends. Readiness cannot drift from the stations, because nothing is stored.
- **The identities stay separate:**

| Identity | What it is | Where it comes from |
|---|---|---|
| Original bill | The bill the send was made on | `quinos_sales_id_at_send` on the source order |
| Current bill and table | Where the bill is now | Collected bill evidence (`SourceEvidence`) |
| Send | One Quinos kitchen order (one save of new lines) | Source order |
| Source kitchen line | One top-level kitchen line = **one logical item** | Source line |
| Station work item | One station's requirement for that item | Work item |
| Coordination group | One release group of one send | Derived; key `send:<id>:<release key>` |

- **Counting.**
  - Modifier lines follow their item and remark lines are shown as instructions; neither is counted as an item.
  - A shared item (one kitchen line at two stations) is **one** item with two requirements, and its quantity is shown once.
- **Grouping.** Sends are never combined because they share a table; grouping by bill or table only arranges the cards. Each send remains its own card with its own readiness.

## 3. Readiness rules

**Requirement (one station work item).** States are evaluated in this order; the first match wins.

| Order | State | Condition | Counted? |
|---|---|---|---|
| 1 | `hidden` | Station outside the viewer's scope | Holds the group as **Partial view**; nothing about it is shown, not even a cancellation |
| 2 | `excluded` | Every printer Ignore; expo/pass station (observer); no-preparation rule | No |
| 3 | `cancel_pending` | Cancellation notice not yet confirmed at the station | Holds the group |
| 4 | `review` | No station (routing unknown); source review; uncertain bill movement | Holds the group |
| 5 | `excluded` (cancelled) | Effective quantity 0, cancellation resolved | No |
| 6 | `unavailable` | Station inactive or missing | Holds the group |
| 7 | `scheduled` / `waiting` | Pending; before / after its eligibility time | Yes, not ready |
| 8 | `complete_ack` / `not_tracked` | Acknowledgement-only work; configured to complete the station or not | See below |
| 9 | `acknowledged`, `preparing`, `partial`, `ready` | Station progress | Yes |

- **Full-preparation stations.**
  - A requirement is `ready` when the station marked it ready **and** the ready quantity covers the effective quantity (sent minus confirmed cancellations).
  - The ready quantity shown is `min(qty_ready, effective)`, as "ready / effective" (for example 3 / 4, or 1.5 / 1.5 liter).
- **Open item after a reduction** (refined in section 16.1).
  - Case: an item still `preparing` whose remaining portions are all recorded ready, because the quantity was reduced after part of it was ready. Example: 2 sent, 1 ready, 1 cancelled and confirmed.
  - The **required quantity is reached**, but the station has not confirmed Ready. Both the station screen and the Expo read it as `quantity_reached` ("Required quantity ready: station to confirm"); the group is **Station to confirm Ready**, never Ready for release.
  - The station's **Confirm ready** is the staff action that releases it. Quantities and cancellation evidence are unchanged.
  - The same record **without** a reduction contradicts itself and is a `review` ("Every portion is recorded ready but the item is still open with no quantity change: a supervisor checks the record").
- **Acknowledgement-only stations.**
  - These count only when `expo.ack_completes_station = 1` for the station. They are then labelled "station responsibility complete (preparation not tracked)" and are never described as food readiness.
  - Otherwise they are listed as "check at the pass", and the group is **Ready at tracked stations**, never "Ready for collection".
- **Logical item.** The item's ready quantity is the **lowest** over its tracked requirements, never a sum. A platter at HOT 2 and BAR 1 is 1 ready.
  - Counts on cards are items ("1 of 2 item(s) ready"). Quantities in different units are never added together.

**Group state** (priority, most urgent first):

| State | Label | When |
|---|---|---|
| `needs_review` | Needs review | Any item under review or unavailable, or a sales line of the bill has no kitchen record (section 16.4) |
| `cancellation_pending` | Cancellation to confirm | Any cancellation notice unconfirmed |
| `all_excluded` | Nothing to collect | Every item cancelled or excluded: **never Ready** |
| `restricted` | Partial view | Some requirements are at stations outside the viewer's scope |
| `awaiting_confirmation` | Station to confirm Ready | Every counted item ready or at its required quantity, at least one still to be confirmed by its station (section 16.1) |
| `ready_unverified` | Ready at stations: not verified (collection stale) | Would be Ready, but collection is stale, so Quinos changes since then are unknown (section 16.4) |
| `ready` | Ready for collection | Every counted item ready (or complete by configured acknowledgement) |
| `check_at_pass` | Ready at tracked stations | Tracked work ready, acknowledgement-only work to check at the pass |
| `partial` | Partly ready | Some ready, some not |
| `preparing` | In preparation | Work started |
| `scheduled` | Scheduled | Only delayed work, not yet eligible |
| `waiting` | Waiting | Nothing started |

Colour is never the only signal. Each state has an icon (✓ ◕ ◔ ◑ ! ✕ … ○ ◷ ◐ –) and its words.

## 4. Coordination policies

| Policy | Setting (default) | Effect |
|---|---|---|
| Together | the default | All items of the send form one group |
| Independent | `expo.release_independently` per station (0) | Items whose every preparing station releases independently form their own group (for example beverages) |
| Scheduled | none: Quinos item `prepTime` | Items Quinos delays on purpose form their own group per delay. Their elapsed time starts at their own eligibility. |

- **Nothing is hardcoded.** No station names, categories or courses are assumed, and the Expo never invents courses.
- **The historical policy is preserved.**
  - Each new work item records the policy in force at creation: `coord_role`, `release_mode`, `ack_completes`, and `coordination_basis = configured_at_creation`.
  - A later settings change applies to new work only.
  - Work created before this phase has no recorded policy. It follows the current settings, and the card says so ("Policy not recorded").
- **Preparation eligibility is separate from release.**
  - Eligibility is the station's display time; release is how items are grouped for collection.
  - A delayed dessert is its own scheduled group. It never holds the main group, and it never makes another group look overdue.

## 5. Additional orders and bill movements

- **Additional sends are new work.** Each send is its own card, marked "+ Additional order" with "Send n of m" on the bill. An earlier ready send keeps its readiness and its time.
- **Bill movements.**
  - Cards show the original bill and the current bill and table ("Bill 9017 → 9020", "Moved from T05").
  - A **reliable** transfer shows the current table once, with its progress, and nothing is duplicated.
  - An **uncertain** movement keeps the item in review with the reason ("! Bill movement uncertain"). Progress is **never moved on a guess**.

## 6. Display modes and refresh

| Mode | Route | For | Layout |
|---|---|---|---|
| Operational | `/kitchen/expo` | Expo runner, pass | Normal page in the portal shell; cards with items and requirements; group by Send / Bill / Table |
| Full-screen display | `/kitchen/expo?display=1` | Wall or pass screen, touch | Large cards and touch targets (≥ 48 px), clock, light/dark toggle, full-screen button; up to 6 columns on ultrawide |
| Supervisor coordination | `/kitchen/expo/coordination` | Supervisor | Compact cards with station breakdown; attention lists (longest waiting, cancellations to confirm, scheduled, unresolved); counts per state; links to Order Investigation, the Exception Centre and recovery |

- **Sort order.** Ready, station-to-confirm and partly ready first, then by urgency, then by time since sent; imported records last.
- **Active board and Outstanding view** (section 16.2). Completed work past the historical display boundary, and records imported outside coverage, are listed under **Outstanding**; nothing is dropped for its age.
- **Filters** (one row; the server filters, so counts stay for the whole Expo): search by table, bill, order number or item; station; order type; state tabs (All, Ready, Partly ready, Preparing, Waiting, Scheduled, Needs review). "Needs review" also covers cancellations to confirm and partial views.
- **Theme.** The views reuse the portal theme, navigation and light/dark mode. The dark theme re-maps the Tailwind palette, so the Expo uses the same light classes as the rest of the portal and no `dark:` variants (section 12).
- **Refresh.** Polling reuses the monitor design:
  - every `monitor.refresh_seconds` (5 s by default);
  - one request at a time (no overlap), with backoff after errors and a slower rate in a hidden tab;
  - `since=<version>`: an unchanged reply is about 0.5 KB;
  - the poll route is excluded from page-visit logging when it succeeds.
- **During interruptions:**
  - work stays on screen;
  - after a failed refresh the screen keeps its last data and says so;
  - when the collector is stale or unavailable the feed is marked **Provisional** (banner and a chip on every card) and nothing is presented as new.
- **"Just ready"** is shown only when a group became ready between two current polls. Otherwise it reads "Ready since hh:mm", so old data is never shown as newly ready.
- **Rate limit.** `kitchen-expo-feed`: 240 a minute per staff member (`KITCHEN_EXPO_FEED_PER_MINUTE`, minimum 30). **Several screens on one login share this counter**, as with the monitor. Unchanged; the realistic study is in section 16.5.

## 7. Exception Centre

`CoordinationChecker` runs inside `kitchen:check` after the workflow checks. It reuses the recorder (fingerprint per subject, deduplication, grouping in bursts, supervisor decisions kept, audit).

| Code | Subject | Raised when | Evidence | Cleared |
|---|---|---|---|---|
| `EXPO_PROGRESS_UNAVAILABLE` | send | A counted line has no station (routing unknown) or an inactive one | local records | Only when its own cause is gone (a station determined or reactivated, the line cancelled) |
| `EXPO_READINESS_CONFLICT` | kitchen line | Portions recorded ready while the line is under review | local records | Only when the review is resolved; more readiness does not clear it |
| `EXPO_COORDINATION_INCOMPLETE` (severity **info**) | send | Quinos shows the bill closed (not void), seen closed for longer than `expo.closed_bill_grace_minutes`, the closure observed inside bill coverage, while kitchen work is still open | needs current Quinos evidence: suspended while the collector is stale | **Never automatically**; a supervisor decides. **Off by default** (`expo.closed_bill_check = 0`, section 13). Never marks anything ready, collected or served (section 16.3) |

- **Never resolved because an order became ready.** Clearing depends only on the finding's own cause.
- **Cancellations needing attention** are the existing `WF_CANCEL_NOTICE_UNACKNOWLEDGED` and `WF_VOID_AFTER_PREP_START` findings. They are shown in supervisor mode, not duplicated as new codes.
- **No false exceptions during outages.** Source-based findings are neither raised nor cleared while collection is stale (simulation S39).
- `kitchen:check` prints an "Expo coordination" table and adds an `expo` key to its JSON output.

## 8. Security and permission matrix

**Nothing was granted.** Permissions are granted by hand in Security Settings. Code never assigns them; the simulator's synthetic accounts are the only exception (`sim_expo_bar` has `kitchen.expo.view` at BAR, and `sim_supervisor` gains `kitchen.expo.supervise`).

| Permission | Allows | Station scope |
|---|---|---|
| `kitchen.expo.view` | Operational Expo and full-screen display, feed | Stations assigned in `kitchen_station_staff`; **every** station if the person also holds `kitchen.monitor.all` |
| `kitchen.expo.supervise` | Everything in view, plus supervisor coordination mode and its feed | Every active station |
| `kitchen.monitor.configure` (existing) | The `expo.*` settings in Monitor Settings | – |

How access is enforced:

- **Routes.**
  - `kitchen.permission:kitchen.expo.view,kitchen.expo.supervise` protects the page and the feed.
  - Coordination mode needs `kitchen.expo.supervise`; the feed also refuses supervisor mode without it.
  - A station filter outside the viewer's scope returns 403.
- **Station scope is applied in `Coordination` itself**, not only in the view.
  - Requirements at stations outside scope are `hidden`: no item names, quantities, progress or cancellations.
  - Items that are entirely outside scope are removed and counted ("1 more item(s) at stations outside your view").
  - Groups with nothing visible are dropped.
- **Partial visibility never claims a whole-order readiness.** A group with hidden requirements is **Partial view**, with "Includes stations outside your view: whole order not judged".
- Links to Order Investigation, the Exception Centre and recovery appear only for holders of those permissions.
- **Suggested holders** (extends the matrix in [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 6):
  - `expo.view`: pass/expo runner, display-only pass screen (with a station assignment), optionally waiters;
  - `expo.supervise`: supervisor, manager.

  This is a decision for the security owner.

## 9. Data model and migration

`database/migrations/kitchen/2026_12_29_000001_add_kitchen_expo_coordination.php` adds four nullable columns to `kitchen_work_items`, after `workflow_mode_basis`:

| Column | Type | Meaning |
|---|---|---|
| `coord_role` | varchar(12) | `requirement` or `observer` (expo/pass station) |
| `release_mode` | varchar(12) | `together` or `independent` |
| `ack_completes` | tinyint(1) | Acknowledgement completes the station (acknowledgement-only work) |
| `coordination_basis` | varchar(24) | `configured_at_creation`; null on work created before the migration |

- **No backfill.** Older work follows the current settings and says so.
- **No new table and no index.** The longest new identifier is 18 characters.
- **Guard.** `KitchenMigrationGuard` refuses a Quinos connection. The migration requires the Phase 5A `workflow_mode` column (skipped under `--pretend`).
- **Rollback.** `down()` refuses while recorded policies exist: "rollback refused".
- **Local MariaDB.** `--pretend` showed only the four `alter table … add` statements and the guard's read-only existence checks. It was then applied by hand: **batch 25, 25 ms**. The types were confirmed with `SHOW COLUMNS`.
- **Deploy requirement.** Run `php artisan migrate --database=mysql --path=database/migrations/kitchen --pretend` first, then the real run, through `deploy-update.ps1`.
- **Rollback step counts in existing tests** went up by one: KitchenMonitorTest, PreparationWorkflowTest, RecoveryCentreTest, StationManagementTest, NoPreparationCategoryTest. The KitchenSafetyTest migration count is now 14.

## 10. Simulation and tests

**Simulator** (`KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`): **115 checks, 0 failed, 22.3 s** at first acceptance; **123 checks, 0 failed, 31.7 s** after the refinements (S41–S44, section 16.7).

| Scenario | What it shows |
|---|---|
| S31 | Single-station order: Waiting until ready. A shared platter is one item with two requirements; HOT 2 and BAR 1 give 1 ready, never 3. Ready only when both stations are. |
| S32 | Beverages released on their own while the food waits. The recorded policy survives a setting change. |
| S33 | A delayed croissant is its own scheduled group. The soup is Ready and is not held by it, and the delayed item is never shown as overdue. The additional send is new work and the earlier group keeps its readiness. |
| S34 | Ready vs effective per item (3 of 4 portions; 1.5 of 1.5 liter). Counts are items, never summed quantities. |
| S35 | Acknowledgement alone is "check at the pass", never Ready, unless configured to complete the station. |
| S36 | A void after readiness holds the group until confirmed, then 2 of 2 remain ready. Everything cancelled: Nothing to collect, with the evidence kept. |
| S37 | A confirmed transfer shows the current table once. An uncertain one stays for review and its progress is not moved. |
| S38 | A line with no determinable station keeps the order in review and raises `EXPO_PROGRESS_UNAVAILABLE`. |
| S39 | Outage: the feed is provisional, progress stays visible but never as fully Ready (`ready_unverified`), and no coordination exception is raised from stale evidence. After recovery the group keeps the time it became ready. |
| S40 | A bar-only Expo account sees only bar lines (partial view, no hot-kitchen detail). Readiness follows each station update deterministically, a stale tap changes nothing, no line is counted twice, and only the application database is used. |
| S41 | Confirm after a reduction: station and Expo both read "station to confirm", the order is not released, the excess is shown; Confirm ready releases it with every quantity and cancellation field unchanged. |
| S42 | An uncollected order is still on the board after 12 minutes ("Collection overdue", proposed, visual, no exception); past the display boundary it moves to Outstanding, never dropped. A record imported outside coverage is only under Outstanding, with no waiting time. |
| S43 | Closed bill: nothing inside the grace period, then one informational finding; payment marks nothing ready, collected or served. |
| S44 | A sales line with no kitchen record keeps the order in review; with collection stale no group is shown as fully Ready. |

**Tests.** `tests/Feature/Kitchen/ExpoCoordinationTest.php` had 28 tests at first acceptance; it now has **36** (the refinement tests are listed in section 16.7):

1. single-station readiness;
2. one item at two stations counted once;
3. lower progress, never a sum;
4. decimal and whole quantities never summed;
5. independent beverages and the policy kept from creation;
6. a scheduled group that never holds the main group;
7. an additional send as new work;
8. unrelated bills on one table never combined;
9. an ack-only station never ready;
10. ack completing only when configured;
11. a fully cancelled order never ready;
12. a cancellation after readiness holds until confirmed;
13. **reduction leaving only ready portions waits for the station to confirm, then reads Ready** (refined);
14. **every portion ready on an open item without a reduction is a review**;
15. no-preparation and expo-station lines not counted;
16. unknown routing → review and `EXPO_PROGRESS_UNAVAILABLE`;
17. inactive station clears only when the cause is gone;
18. ready-while-under-review conflict not cleared by more readiness;
19. reliable transfer without duplication;
20. uncertain movement stays for review;
21. closed-bill check informational, off by default, after the grace period, never auto-cleared (refined); a closure first seen when collection resumes is not reported;
22. permissions on every page and the feed;
23. station-restricted viewer;
24. application database only, tiny unchanged polls;
25. stale collector → provisional;
26. deterministic readiness;
27. policy not recorded on older work;
28. migration refuses rollback over recorded policies.

**Full suite:** 788 passed, 1 skipped (8,656 assertions), 212 s.

**Build:** `npm run build` passed. `public/hot` (the developer's Vite marker) was unchanged before and after every build (sha1 checked).

## 11. Performance

Measured in process on the simulation databases (SQLite, no OPcache), median of 20 repeats. The data was the S1–S40 scenarios plus 30 extra live orders: 59 groups on the Expo. Queries were **all on the application connection; 0 on Quinos**.

| Request | Median | p95 | Queries | Reply | Peak memory |
|---|---|---|---|---|---|
| Expo page, operational | 26.6 ms | 29.7 ms | 19 | 71.7 KB | 0.3 MB |
| Expo page, full-screen display | 8.0 ms | 10.2 ms | 19 | 21.1 KB | 0.2 MB |
| Expo page, supervisor coordination | 27.0 ms | 31.2 ms | 19 | 82.6 KB | 0.3 MB |
| Expo feed, operational, all stations | 89.9 ms | 104.9 ms | 33 | 117 KB | 3.3 MB |
| Expo feed, supervisor | 89.0 ms | 95.8 ms | 33 | 126 KB | 3.3 MB |
| Expo feed, bar-only account | 73.3 ms | 79.5 ms | 29 | 32 KB | 3.2 MB |
| Expo feed, unchanged (`since=version`) | 91.8 ms | 104.6 ms | 33 | **0.5 KB** | 3.3 MB |
| Expo feed, changed after a station action | 104.5 ms | – | 33 | 126 KB | – |
| CoordinationChecker (per `kitchen:check`) | 102.2 ms | – | 43 | – | – |

**Comparison on the same data and machine:**

| Feed | Phase 3 | Phase 4 | Same data now |
|---|---|---|---|
| Monitor station feed (HOT) | 22 ms / 26 q / 21 KB | 44 ms / 26 q / 61 KB | 51.5 ms / 30 q / 76 KB |
| Monitor supervisor feed | 37 ms / 24 q / 46 KB | 88 ms / 24 q / 150 KB | 100.1 ms / 28 q / 177 KB |
| Expo feed (all stations) | – | – | 89.9 ms / 33 q / 117 KB |

The Phase 3 and 4 figures were measured on smaller data sets. The "same data" column is the fair comparison: one Expo poll costs about the same as one supervisor monitor poll.

**Many active orders.** Adding 150 live orders gave 228 sends, and the Expo feed reached its 200-group limit (`expo.max_groups`):

- feed 289 ms median (p95 310 ms), **still 33 queries** (no per-order queries), 400 KB, 12 MB peak memory;
- the monitor supervisor feed on the same data took 331 ms and returned 529 KB;
- the checker took 264 ms.

**Concurrent displays** (separate PHP processes, 30 polls each, sim_supervisor, all stations; the limiter was raised in the scratch run only):

- 1 screen: median 96.6 ms, p95 122.8 ms;
- 6 screens at once: median 125–129 ms, p95 144–183 ms, 180 of 180 polls OK, wall time 4.5 s, 0 non-application queries.

**Shared limiter.** A first run with the normal limit and all six processes logged in as **one account** returned 429. The cause was the benchmark, not the screens: it polled back to back with no interval, on one account, in the same minute as the in-process runs (section 16.5). The realistic study at the configured limit is in section 16.5.

**What is not optimised:**

- An unchanged poll still computes the whole board and then replies with 0.5 KB.
- A cached version per collector cycle and per station action could make it cheaper. That was not built, so that the reply can never be stale while a station acts.
- Production numbers need the server stack (gate G1).

## 12. Screenshots

The screenshots are in `storage/app/kitchen-acceptance/phase6a/` (13 PNG files plus `report.json`). They were taken with headless Edge against the simulation server (127.0.0.1:8095) as synthetic accounts, with reduced motion, after `kitchen:simulate verify` and with a live simulation running.

All of them passed the automatic checks: no JavaScript errors, no page-level horizontal scroll, and no element overflowing the main area.

| Mode | Files (width, theme) |
|---|---|
| Operational | `p6a-expo-operational-1280-light`, `-1440-dark`, `-768-light`, `-390-dark` (full page), `-390-light` |
| Full-screen display | `p6a-expo-display-1920-dark`, `-2560-light`, `-3440-ultrawide-dark` |
| Supervisor coordination | `p6a-expo-coordination-1440-light`, `-1920-dark`, `-390-light` |
| Bar-only account (partial view) | `p6a-expo-bar-only-1280-light`, `-390-dark` |

**After the refinements** (`storage/app/kitchen-acceptance/phase6a-refinements/`, 23 PNG files, run logs and the rate-limit study summary): the 13 shots above repeated, plus:

| Shot | Files |
|---|---|
| Outstanding view | `p6ar-expo-outstanding-1280-light`, `-1440-dark`, `-390-light`; full-screen `p6ar-expo-display-outstanding-1920-light` |
| Station to confirm and collection timing on the board | `p6ar-expo-awaiting-confirmation-card-1280-light` |
| Station screen with **Confirm ready** after a reduction | `p6ar-monitor-confirm-ready-1280-light`, `-1440-dark`, `-390-light`; card close-ups `p6ar-monitor-confirm-ready-card-1280-light`, `-1440-dark` |

Every shot passed the automatic checks: no JavaScript errors, no page-level horizontal scroll, and no overflowing element. The Outstanding shots used a 15-minute boundary on the simulation data, so that the view had content; the setting was then restored to 120. The "Confirm ready" item was staged on the simulation data: 3 sent, 2 cancelled in the synthetic Quinos and confirmed at the station, 1 ready.

Fixed after the first screenshot review:

- **Dark mode.**
  - The cards used `dark:bg-*-950` variants. The portal's dark theme re-maps that palette to light shades, so the cards became light with light text.
  - All `dark:` variants were removed. The Expo now uses the light classes, which the theme maps as it does on every other page. Requirement chips use `bg-white/60`, which the theme handles.
- **Overflowing chips.** Long chips ("Scheduled: delayed 10 min at send …", "Includes stations outside your view …") ran past the card edge. Chips now wrap inside the card.
- **Card header at 1280 px with the sidebar.** The order, bill and type details were squeezed into a one-word column. The block now keeps a minimum width, the state moves below it when there is no room, and phrases do not break.
- **Search field at 390 px.** It now takes the full row on phones.
- **Page titles.**
  - The coordination page's browser title read "Unresolved", because a loop variable overwrote the layout's `$title`.
  - It now reads "Expo coordination", and the operational page reads "Expo Display".
- **Readiness wording.** "Partly ready (1 of 1)" after a reduction (section 3).

## 13. Business decisions

These need an owner's decision before activation. The current defaults are safe. **No permission is granted by any of them, and none was granted.**

Recorded decisions (conditional acceptance, 2026-12-23):

| Decision | Where | Default |
|---|---|---|
| Acknowledgement-only completion is configurable **per station** | `expo.ack_completes_station` | **Off** for every station |
| Independent release is configurable; **no station is assigned automatically** | `expo.release_independently` | **Off** for every station |
| Dedicated screens should use **display-only accounts** (one per screen, `kitchen.expo.view` with a station assignment, no action permissions) | Security Settings | Not created; nothing granted |
| The Expo view is for **authorised operational staff** | `kitchen.expo.view` | Not granted |
| Expo supervision is for **supervisors and managers** | `kitchen.expo.supervise` | Not granted |

Still open:

1. **Closed bill with open kitchen work** (`expo.closed_bill_check`, default **off**; informational; grace `expo.closed_bill_grace_minutes`, 15). Where guests pay before the food is ready (take-away, counter service), every such order would raise `EXPO_COORDINATION_INCOMPLETE`. Turn it on only where a closed bill should mean the food has gone out.
2. **Collection thresholds** (proposed, not approved): Ready 0–5 min, Waiting for collection 5–10 min, Collection overdue beyond 10 min (`expo.collection_waiting_minutes`, `expo.collection_overdue_minutes`). Visual only; no exception is raised until collection tracking (Phase 6B) and the thresholds are approved.
3. **Historical display boundary** (`expo.display_boundary_minutes`, default 120). Completed work older than this moves from the main board to the Outstanding view (section 16.2).
4. **Rate limit** stays 240 a minute per account. Whether it changes is a separate approval (section 16.5).
5. **Scheduled = Quinos preparation time.** Courses are not modelled. If the kitchen wants explicit courses or "fire" calls, that is a new design (Phase 6B or later).

## 14. Limitations

- **Collection and served are not recorded.** "Ready for collection" means the stations finished, not that anyone took the food. Neither ageing, bill closure nor leaving the board is treated as collection.
- **Current no-preparation rules.** The no-preparation rule is evaluated with the current category snapshot. A rule change re-labels open and recent items on the Expo; station work items are not changed.
- **Unchanged polls compute fully** (section 11).
- **Group per send.** A bill's sends are separate cards. Grouping by bill or table arranges them but never merges their readiness.
- **Unchanged polls still compute the board.** `since=version` saves bandwidth, not server work (section 16.5).
- **Outstanding count.** The Outstanding tab counts sends past the boundary cheaply (one query); a send whose every line was later cancelled is counted there but not listed.
- **No production data.** Production timings and the real distribution of acknowledgement-only stations are unknown until gates G1–G3.

## 15. Files

New:

| File | Purpose |
|---|---|
| `database/migrations/kitchen/2026_12_29_000001_add_kitchen_expo_coordination.php` | Four policy columns (section 9) |
| `app/Services/Kitchen/Expo/ExpoAccess.php` | Permissions and station scope |
| `app/Services/Kitchen/Expo/Coordination.php` | Derived readiness and groups |
| `app/Services/Kitchen/Expo/ExpoFeed.php` | Scope trimming, filters, sort, attention lists, version, provisional state |
| `app/Services/Kitchen/Expo/CoordinationChecker.php` | `EXPO_*` findings |
| `app/Http/Controllers/Kitchen/ExpoController.php` | Pages and feed |
| `resources/views/kitchen/expo/{_board,operational,display,coordination}.blade.php` | Views |
| `resources/js/pages/kitchen-expo.js` | Alpine component: polling, grouping, "just ready" |
| `tests/Feature/Kitchen/ExpoCoordinationTest.php` | 28 tests |

Changed:

- `app/Models/Kitchen/WorkItem.php`: casts, constants, `coordinationReady()`, `resolveCoordination()`.
- `app/Services/Kitchen/Monitor/WorkItemBuilder.php`: records the policy at creation.
- `app/Services/Kitchen/Monitor/KitchenSettings.php`: the `expo.*` settings (seven after the refinements; `expo.ready_visible_minutes` replaced).
- `config/kitchen.php`: the `expo` section.
- `app/Services/Kitchen/Exceptions/ExceptionCatalogue.php`: three codes and their steps.
- `app/Providers/KitchenServiceProvider.php`: bindings and the `kitchen-expo-feed` limiter.
- `app/Console/Commands/KitchenCheck.php`: runs the checker.
- `app/Services/Kitchen/Simulation/KitchenSimulator.php`: S31–S40, the `sim_expo_bar` account.
- `app/Http/Middleware/LogPageVisit.php`: the feed is not logged when successful.
- `app/Http/Controllers/SecuritySettingController.php`: permission labels.
- `app/Services/Navigation/NavigationMenu.php`: "Expo Display".
- `routes/web.php`; `resources/js/app.js`.
- Tests: rollback step counts and the migration count (section 9); `KitchenSimulationTest` checks S31, S35, S39 and S40.
- Docs:
  - [architecture.md](architecture.md), [database-design.md](database-design.md), [workflow-and-statuses.md](workflow-and-statuses.md);
  - [exception-management.md](exception-management.md), [performance-and-safety.md](performance-and-safety.md), [roadmap.md](roadmap.md).

## 16. Refinements after conditional acceptance

Phase 6A was conditionally accepted for local development on 2026-12-23, subject to these refinements. They were built under the same restrictions (local only, no Quinos, no printing, no reset, no `.env` change, no commit). **No migration** was needed. Phase 6B has not started.

### 16.1 One readiness calculation for station and Expo

**The discrepancy.** After a partial cancellation the Expo read an item as Ready (section 3, first acceptance) while the station screen still showed it open. The two screens used different rules.

**The fix.** `app/Services/Kitchen/Monitor/Readiness.php` is now the only readiness calculation. The station feed (`MonitorFeed`), the station actions (`Preparation`) and the Expo (`Coordination`) all call `Readiness::of()`. It is pure: it reads the work item and its source quantities and changes nothing. It keeps apart what used to be one "ready":

| Phase (first match wins) | When | Station screen | Expo requirement |
|---|---|---|---|
| `cancel_ack_outstanding` | A cancellation reached the station after work began, not confirmed | Cancellation to confirm | `cancel_pending` (holds the group) |
| `under_review` | No station (routing unknown), a source review, or an uncertain bill movement | Review | `review` |
| `cancelled` | Nothing left to make | Not counted | `excluded` (cancelled) |
| `pending` | Not acknowledged | Waiting | `waiting` / `scheduled` |
| `acknowledged_only` | Preparation not tracked for this item | Acknowledged | `not_tracked`, or `complete_ack` where configured |
| `acknowledged` | Acknowledged, nothing started | Acknowledged | `acknowledged` |
| `ready` | The station completed the item and every required portion is ready | Ready | `ready` |
| `more_required` | Completed, but Quinos now requires more | More portions required | `partial` |
| `quantity_reached` | Still open, but the recorded ready portions cover a **reduced** quantity | **Required quantity reached: station confirmation outstanding**, with a **Confirm ready** button | `quantity_reached` → group **Station to confirm Ready** |
| `inconsistent` | Still open, every portion ready, **no** reduction | Review note | `review` |
| `partial` / `preparing` | Some / none of the portions ready | Partly ready / Preparing | `partial` / `preparing` |

The result also carries `required`, `ready` (= min(recorded, required)), `recorded_ready`, `excess` (recorded beyond what is now required), `quantity_reached`, `confirmation_outstanding`, `cancel_ack_outstanding`, `under_review` and `ready_for_release`. The station feed sends it as `progress.readiness`; the Expo sends `requirements[].readiness`.

**Nothing is closed for the station, and no staff action is manufactured.**

- The open item stays `preparing` until a cook taps **Confirm ready**. That is a normal `ready` action with no quantity: it sets the status, `ready_at` and `ready_by`, and appends one event with `confirmed_after_reduction = true`.
- `qty_started`, `qty_ready`, the cancellation fields and every earlier event stay as they were. Excess portions recorded before the reduction stay on record (shown as excess, never erased).
- A quantity on that action is refused ("Every required portion is already recorded ready: confirm without a quantity"), so no portion is invented.

**Cases verified** (test `test_station_and_expo_read_the_same_readiness_in_every_case`, the two reduction tests, S41): in each, the station's and the Expo's phase are asserted equal.

| Case | Phase on both screens | Expo group |
|---|---|---|
| Partial cancellation, rest still being prepared | `partial` | Partly ready |
| Partial cancellation leaving only ready portions | `quantity_reached`, then `ready` after Confirm ready | Station to confirm Ready, then Ready |
| Full cancellation after work began | `cancel_ack_outstanding`, then `cancelled` (the item stays `preparing`, no action offered) | Cancellation to confirm, then Nothing to collect |
| Partial completion | `partial` | Partly ready |
| Shared item at two stations | each station its own (`ready` at HOT, `preparing` at BAR) | Partly ready |
| More recorded ready than the reduced quantity | `quantity_reached` with `excess` 1; `qty_ready` stays 2 after Confirm ready | Station to confirm Ready |
| Acknowledgement-only station | `acknowledged_only` | Ready at tracked stations (check at the pass) |
| Work without a recorded workflow mode | follows the station's current setting in both (`acknowledged_only`, then `acknowledged` when tracking is switched on) | – |

### 16.2 Ready order visibility

An uncollected order **no longer disappears because it has been Ready for 10 minutes**. `expo.ready_visible_minutes` is replaced (the local database held no stored value for it; checked read-only):

| Setting | Default | Meaning |
|---|---|---|
| `expo.display_boundary_minutes` | 120 (15–1440) | Completed groups (ready, ready at tracked stations) whose last completion is older than this leave the **main board** and are listed under **Outstanding** until the monitor window (12 h) ends |
| `expo.cancelled_visible_minutes` | 10 | Fully cancelled groups stay this long after the cancellation |
| `expo.collection_waiting_minutes` | 5 (**proposed**) | Visual: "Waiting for collection" |
| `expo.collection_overdue_minutes` | 10 (**proposed**) | Visual: "Collection overdue" |

- **Outstanding view.** A second tab beside the Active board (`scope=outstanding` on the feed, validated). It lists completed work past the boundary and records imported outside coverage. The tab shows a count on the active board without building those groups (one query).
- **Never collection.** Ageing, bill closure and leaving the board are never treated as collection or service. Work items are not changed. The Outstanding view says so on screen.
- **Collection timing is visual only.** Each complete group carries `collection` (`since`, `level` ready / waiting / overdue, `label`, `proposed: true`). The screen recomputes it every second and shows "◷ Waiting for collection · N min" (amber) or "⚠ Collection overdue · N min" (red). **No exception is raised** (tests and S42 assert the exception count is unchanged).
- **Supervisor mode** adds "Ready the longest": time since every station was ready, labelled as not proof of collection.
- **Imported records are not live work.** A group is `historical` when every counted requirement is `outside_coverage` (or has no send time), no staff member has touched it, and the send was already older than the display boundary when the portal first saw it. It is never on the live board, has no waiting time or collection timing, and is excluded from the attention lists; it appears only under Outstanding, marked "Imported outside coverage: not live work". A line seen late, minutes after its send, stays live (timing unknown, no threshold); a staff action makes an imported record live again.

### 16.3 Closed bill with outstanding work

`EXPO_COORDINATION_INCOMPLETE` is now **informational** (severity `info`) and still **off by default** (`expo.closed_bill_check = 0`). When switched on, it is recorded only when:

- the bill has been seen closed for longer than `expo.closed_bill_grace_minutes` (default 15, 0–240), using the portal's `closed_seen_at`;
- the closure was observed **inside** a bills coverage period, after its first cycle. A bill first seen already closed when collection started or resumed is not reported, because when it closed is unknown;
- the collector is not stale (source findings are suspended);
- the open work is not an imported historical record.

Open work includes "Station to confirm Ready". Payment and closure **never** change a work item: nothing is marked ready, collected or served (tests assert status, `ready_at` and `qty_ready` before and after; S43). It is still never cleared automatically. Cards show "Bill closed in Quinos — not a collection confirmation".

### 16.4 Coordination safety

**Minimum-ready-quantity rule.** The lower-progress rule applies only to the requirements of **one** kitchen line (one logical item shared by several stations). Two kitchen lines of the same item are two items and are never combined (`test_independent_portions_of_the_same_item_are_never_combined`; S31, S34).

**No full Ready when:**

| Condition | Result | Verified by |
|---|---|---|
| A required station is missing or inactive | requirement `unavailable` → Needs review; `EXPO_PROGRESS_UNAVAILABLE` | `test_an_inactive_station_…` |
| A required kitchen record is missing | Open `TXN_EXPECTED_NOT_OBSERVED` / `TXN_GROUP_SHORT` on the bill → every send made from two minutes before the sales line (or the bill's latest send) is **Needs review**, with the exception reference; Ready again only when the exception's condition clears | `test_a_missing_kitchen_record_blocks_ready_…`, S44 |
| Routing is ambiguous (no station) | `review` → Needs review | `test_unknown_routing_…`, S38 |
| The viewer sees only part of the order | Partial view | `test_a_station_restricted_viewer_…`, S40 |
| Every item cancelled or excluded | Nothing to collect | `test_a_fully_cancelled_order_…`, S36 |
| Collection is stale | `ready_unverified` "Ready at stations: not verified (collection stale)"; the Ready count stays 0; still listed under the Ready filter | `test_a_stale_collector_never_shows_…`, S39, S44 |

Which send would have carried a missing line cannot be told, so the missing-record rule is deliberately conservative: it may hold a send that was in fact complete until the exception is resolved.

### 16.5 Rate limit investigation

**Why six simulated screens got 429 at first acceptance.** The benchmark, not the screens, caused it:

| Suspected cause | Finding |
|---|---|
| Polling interval in the benchmark | **None.** `perf6a-conc.php` polled back to back: 6 processes × 30 polls in about 4.5 s, an instantaneous rate of about 2,400 a minute. |
| Shared staff account | **Yes.** All six processes used `sim_supervisor`, so they shared one per-staff counter. |
| Allowance already consumed | **Yes.** The in-process performance runs on the same account ran in the same minute. |
| Duplicate JS timers | **No.** One poll chain: `schedule()` clears the previous timer and `poll()` returns while a request is in flight (also checked in the browser, below). |
| Several requests per refresh | **No.** One feed request per refresh; the page makes no other polling request. |
| Hidden-tab behaviour | A hidden tab polls every `monitor.hidden_refresh_seconds` (60 s). |
| Reconnection bursts | **No burst.** The `online` event polls once; a poll in flight blocks another; after failures the retry backs off to at most 60 s. |
| Other monitoring endpoints | **Separate counters.** Each named limiter has its own key prefix (`kxf` Expo feed, `kmf` monitor feed, `kma` acknowledge, `kmp` actions, `kmr` receipts, `krc` recovery), so the Expo never uses the station screens' allowance. |

Six screens refreshing every 5 s need about 72 a minute (60 / (5 s + reply time) ≈ 11.6 each).

**Realistic study at the configured limit (240 a minute, not raised; no environment override).**

- Simulation databases (SQLite, no OPcache), with the live simulator sending orders and collecting every 5 s.
- Each screen is its own PHP process. Like the JavaScript, it waits 5 s **after** each reply before the next poll, sends `since=<version>`, and backs off after a failure.
- **All screens on one account** (`sim_supervisor`), the worst case for the per-staff limiter.
- In every round, a station screen ran alongside (`sim_hot`: monitor feed every 5 s and a preparation action, `ack_start` or `ready`, about every 15 s).
- 5 minutes per round, with 65 s between rounds so that limiter windows expired.

| Screens on one account | Expo polls | Polls a minute (per minute) | 429 | Median | p95 | Max | Queries per poll | Non-app queries | Peak memory per process | CPU (all screen processes) |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | 59 | 11.7 (12, 12, 11, 12, 12) | **0** | 121 ms | 309 ms | 374 ms | 35 | 0 | 36 MB | 0.03 core |
| 6 | 352 | 69.3 (72, 72, 66, 72, 70) | **0** | 133 ms | 246 ms | 915 ms | 35 | 0 | 36 MB | 0.17 core |
| 10 | 581 | 114.4 (120, 120, 110, 120, 111) | **0** | 148 ms | 296 ms | 953 ms | 35 | 0 | 36 MB | 0.31 core |
| 16 | 930 | 182.9 (192, 192, 176, 192, 176) | **0** | 152 ms | 248 ms | 1,415 ms | 35 | 0 | 38 MB | 0.51 core |

The station screen alongside, in every round:

| Screens | Monitor feed polls | 429 | Median / p95 | Preparation actions | Refused | Action median / max |
|---|---|---|---|---|---|---|
| 1 | 60 | 0 | 59 / 88 ms | 20 | 0 | 11 / 21 ms |
| 6 | 59 | 0 | 61 / 106 ms | 19 | 0 | 11 / 280 ms |
| 10 | 59 | 0 | 70 / 225 ms | 19 | 0 | 11 / 450 ms |
| 16 | 59 | 0 | 76 / 288 ms | 19 | 0 | 11 / 355 ms |

**What the figures mean:**

- **Acknowledgement and preparation are not affected.** Every action succeeded in every round. Action times rose under load (SQLite allows one writer at a time), but no action was refused.
- **Headroom.** One screen polls about 11.6 times a minute, so one account reaches 240 at about **20 screens**. Sixteen screens on one login used 192 a minute at the peak, 80 % of the limit. Dedicated screens should still have their own display accounts (section 13): that removes the shared counter, and each person's own phone or tablet keeps its allowance.
- **The limit was not changed.** Raising it needs approval and, on these figures, is not needed.
- **Cost per poll.** The live simulation changed the board between almost every poll, so most replies were full (median 195–252 KB). An unchanged reply is about 0.6 KB, but it still builds the whole board: always 35 queries, and CPU grows linearly, at about 0.03 of a core per screen here. That matters more than the rate limit as screens are added; a cached board version per collector cycle and station action remains a possible optimisation (section 11).
- **CPU and memory** are the PHP processes' own (`getrusage`, peak memory including the framework). The database is SQLite in the same processes. Production figures need the server stack (gate G1).

**Browser check** (headless Edge, one Expo page as `sim_supervisor`, feed requests counted from the network):

| Phase | Duration | Feed requests | Note |
|---|---|---|---|
| Visible | 60 s | 12 | one per 5 s, every one with `since` |
| Hidden (visibility change) | 125 s | 2 | the 60 s hidden interval |
| Visible again | first 10 s | 1 | one immediate poll, then the normal interval |
| Five `online` events within 50 ms | 10 s | 1 | no reconnection burst |

At most **one** feed request was ever in flight, and the page called no other polling endpoint.

### 16.6 Repository hygiene

- **Stray connection marker.** The first line of `phase5-implementation.md` was `-- Active: …@127.0.0.1@3306@gfs_kitchen_conc_disposable`. That is the "active connection" marker the VS Code database-client extension writes into a file opened while connected, not document content; it was removed. No other file has one.
- **Scan** of every tracked and untracked Kitchen Operations file (335 files: app, config, database, docs, evidence, resources, routes, tests) for connection markers, credential assignments, private keys, the local workstation hostname, personal or temporary paths (`AppData`, `C:\Users\…`, scratchpad, the local secrets folder), SQL dumps, screenshots and temporary files: **no finding**.
- **Gitignored local evidence** (`storage/app/kitchen-acceptance/`, 478 files, not part of the repository): three archived copies of an earlier concurrency harness contain the workstation hostname. They are historical evidence and were kept; they cannot be committed while the folder is ignored.
- Screenshots stay in the gitignored acceptance folder. Nothing was deleted.

### 16.7 Tests, simulator and verification

New or changed tests in `ExpoCoordinationTest` (36 tests):

- reduction leaving only ready portions: station to confirm, Confirm ready, evidence unchanged (changed);
- open item without a reduction: review, same reading on the station (changed);
- closed bill: informational, grace period, closure changes nothing (changed); closure first seen when collection resumes is not reported (new);
- station and Expo read the same readiness in every case (new, section 16.1);
- a ready order stays on the board past ten minutes, proposed collection timing only, no exception (new);
- ready work past the display boundary moves to Outstanding and is never dropped; an invalid scope is refused (new);
- an imported record outside coverage is never live, overdue work; a late line stays live; a staff action makes it live (new);
- independent portions of the same item are never combined (new);
- a missing kitchen record blocks Ready until the exception clears (new);
- a stale collector never shows a group as fully Ready (new).

`PreparationWorkflowTest`: the display-only assertion now names every action, including `confirm_ready`. `KitchenSimulationTest` checks S41–S44.

Simulator S41–S44 (section 10). S39 now expects `ready_unverified` during the outage.

**Verification (2026-12-23, final state):**

| Check | Result |
|---|---|
| Full suite | **796 passed, 1 skipped (8,902 assertions)**, 222 s; `ExpoCoordinationTest` 36 tests, 587 assertions |
| Simulator | **123 checks, 0 failed**, 32.2 s |
| Production build | `npm run build` passed; `public/hot` unchanged (sha1 checked before and after) |
| Responsive browser regression | 23 screenshots at 390–3440 px, light and dark: no JavaScript errors, no horizontal scroll, no overflow (section 12) |
| Realistic concurrent polling | 1, 6, 10 and 16 screens, 5 minutes each, configured limit: 0 × 429 (section 16.5) |
| Restrictions | local only; no Quinos or production access; no printing; no database reset; no `.env` change; no migration; no permission granted; no commit, push, merge or deployment; release version unchanged |

### 16.8 Files

New: `app/Services/Kitchen/Monitor/Readiness.php`.

Changed: `Preparation.php` (Confirm ready), `MonitorFeed.php` (`progress.readiness`, `actions.confirm_ready`), `resources/views/kitchen/monitor/_board.blade.php` (Confirm ready button and note), `Coordination.php`, `ExpoFeed.php`, `CoordinationChecker.php`, `ExpoController.php` (`scope`), `ExceptionCatalogue.php` (severity info), `KitchenSettings.php`, `config/kitchen.php`, `resources/js/pages/kitchen-expo.js`, `resources/views/kitchen/expo/{_board,coordination}.blade.php`, `KitchenSimulator.php`, the tests above, and the documents listed in section 15.
