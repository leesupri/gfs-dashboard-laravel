# Performance and safety

Status: **Phase 0, design. No collector exists, and continuous production polling must not be activated in Phase 0.** Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

---

## 1. Safety rules (all phases)

| Rule | How it is enforced |
|---|---|
| Quinos is read-only | Only the `reports_mysql` connection (account `gfs_read`, SELECT-only grants) is used. Collector code issues only `SELECT`. A unit test asserts that the collector's query builder never produces `INSERT`, `UPDATE`, `DELETE`, `REPLACE`, DDL, `LOCK` or `SET` (other than the existing session compatibility settings). |
| No Quinos schema change | No index, view, table, temporary table, trigger or procedure. Every query below works with the indexes that exist **today** ([database-design.md](database-design.md), section 1). |
| MySQL 5.0.21 compatibility | No CTEs, window functions, JSON functions, `LATERAL`, `IN (subquery … LIMIT)` or fractional seconds. Bit columns are read as `col+0`. Plain `SELECT … WHERE pk > ? ORDER BY pk LIMIT n` and `WHERE pk IN (…)` lists are used. |
| latin1 | Text is decoded by the existing `DB_REPORTS_*` compatibility settings. Names are compared in PHP, never with a cross-charset SQL join. Unknown bytes are stored as received and shown with the replacement character. |
| Sensitive columns | Never selected: `tbl_employees.pin`, `loginCard`, `attendanceCard`, `image`, `tbl_items.image`. Employee personal fields are not read. Every query lists its columns explicitly; `SELECT *` is never used. |
| Quinos credentials | Live only in `.env` (`DB_REPORTS_*`). They are never logged, shown in errors or copied from Quinos `config/properties.txt`. |
| No writes back | Acknowledgements, completions, cancellations and reprints are local only ([workflow-and-statuses.md](workflow-and-statuses.md)). |
| No effect on paper | The portal changes no printer, item or terminal setting and never prints automatically ([reprint-and-recovery.md](reprint-and-recovery.md)). |
| Untouched areas | The existing reports, the Report Cache, Recipe Studio and the Order Board are unchanged. The kitchen feature has its own tables, routes and permissions. |
| Errors | Users see a short message. Stack traces are never displayed; they go to the log only. |

---

## 2. Collector design [Design]

### 2.1 One shared collector

A single scheduled Artisan command (proposed: `kitchen:collect`) reads Quinos. Station screens, the Exception Management Centre, the Order Investigation page and integrity checks read **only** `db_gfs_dashboard`. The single exception is the optional one-bill live lookup (section 2.7). Twenty screens cost the same Quinos load as one.

The proposed scheduling avoids a new production service:

- The command is scheduled every minute in `routes/console.php`, with `withoutOverlapping(3)` and `runInBackground()`, on the existing `gfs_scheduler` container.
- Inside, it loops for about 50 s with adaptive sleeps (section 2.4), then exits, so a code deploy takes effect within a minute.
- An **atomic lock** in the app database (`Cache::lock('kitchen-collector', 120)` on the database store) guarantees a single runner even if two schedulers start. A run that cannot get the lock records `skipped_locked` and exits.
- The scheduler minute offsets already used by the report jobs are respected.

A dedicated long-running worker container would be a "new production service". It is not proposed unless a later approval asks for lower latency.

### 2.2 Streams and queries (MySQL 5.0 compatible)

Each stream keeps a watermark in `kitchen_collector_state`. The times shown are from the **local** copy **[Local]**; production must be measured (check P7).

| # | Stream | Query (columns abbreviated) | Index used | Local time |
|---|---|---|---|---|
| 1 | New kitchen orders | `SELECT id, bumped+0, bumpedTime, created, customerName, orderNo, pax, salesId, station, tableName, type, employee_id, invoice_id FROM tbl_kitchen_orders WHERE id > ? ORDER BY id LIMIT 500` | PK range | 0.7 ms |
| 2 | New kitchen lines | `SELECT id, kitchen_order_id, parent_id, comboTitle+0, completed, created, description, display, modifiers, quantity, printerName, station, sentBy, employee_id, idx FROM tbl_kitchen_order_lines WHERE id > ? ORDER BY id LIMIT 1000` | PK range | 0.7 ms |
| 3 | Open-record recheck | `SELECT id, completed, employee_id FROM tbl_kitchen_order_lines WHERE id IN (…≤500)` and `SELECT id, bumped+0, bumpedTime FROM tbl_kitchen_orders WHERE id IN (…≤500)`. An id that does not come back is marked `removed`. | PK list | 0.4 ms |
| 4 | New sales lines | `SELECT id, sales_id, item_id, parent_id, type, quantity, voidQuantity, voidReason, remark, arRemark, description, created, createdAt, employee_id FROM tbl_sales_lines WHERE id > ? AND type IN (1,4) ORDER BY id LIMIT 1000` | PK range | 14.5 ms (1,000 rows) |
| 5 | Open bills | `SELECT id, version, tableName, type, closed+0, voidCheck+0 FROM tbl_sales WHERE closed = 0` | `closed` (EXPLAIN: ref, const) | 0.4 ms |
| 6 | Changed bills | `SELECT id, sales_id, quantity, voidQuantity, voidReason, arRemark, … FROM tbl_sales_lines WHERE sales_id IN (…)`, only for bills whose `version` changed, plus bills that just left the open list | `sales_id` | 0.5 ms |
| 7 | Activity log | `SELECT id, date, description, salesId, employee_id, location, type FROM tbl_activity_logs WHERE id > ? ORDER BY id LIMIT 1000` | PK range | 15.7 ms (1,000 rows) |
| 8 | Configuration (slow cycle) | `tbl_printers` (15 rows), `tbl_items` routing columns, never `image` (3,420 rows), and `tbl_stations` printer columns. A snapshot is written only when the hash changes. | full read of small tables | 0.4 ms / 21.9 ms |
| 9 | Recently closed bills (Phase 6E.4B) | The existing by-id bill read (`… FROM tbl_sales WHERE id IN (…)`, the same columns as the other bill reads), joined to the bills already read by id that cycle, for bills closed in the last 24 h and due by a widening schedule (age ÷ 4, 5 to 60 min, due bills within 60 s coalesced), plus stream 6 for their lines in the first hour or when new activity names them | PK list; `sales_id` | Not timed separately; 10 extra queries in the 23 to 25 Dec catch-up |

**The first run** sets each watermark to `MAX(id)` (a PK lookup) and does not backfill. An optional one-time backfill of recent kitchen orders is allowed only after check P3 has counted them, and only **outside 08:30–18:00 WIB**.

**The recheck set is bounded.** Lines first seen in the last 24 h are rechecked every fast cycle. Older open lines are rechecked every 15 minutes, and lines older than 14 days once a day. This matters because Quinos never deletes unbumped orders (346 open locally), so the open set only grows if nobody bumps on the Quinos screens.

### 2.3 Deduplication and history

- Snapshots are upserts keyed on the Quinos id, in the **app** database, with a `row_hash`. An unchanged row only updates `last_seen_at`, and a change writes a history row.
- Work items have the unique key (`source_line_id`, `station_id`), so a repeated read cannot create duplicates.
- Watermarks advance only after the batch has been committed locally. A crash re-reads the batch, which the upserts make harmless.
- Nothing local is deleted when Quinos deletes.

### 2.4 Adaptive polling and backoff

| Condition | Fast-cycle interval |
|---|---|
| Activity in the last cycle, within trading hours | 5 s |
| No activity for 2 minutes, within trading hours | 15 s |
| Outside trading hours (configurable, default 23:00–07:00) | 60 s |
| After a failure | 5 → 10 → 20 → 40 → … up to 300 s. Reset on the first success. |
| 5 consecutive failures | Circuit open: one probe (`SELECT 1`) per 60 s until success |

The slow cycle (configuration, older rechecks) runs every 5 minutes on success. Each fast cycle sends **at most 7 queries** to Quinos, all through the primary key or an existing index.

### 2.5 Connection failure detection

- Errors are classified (`connect_timeout`, `refused`, `auth`, `query_error`, `lock_wait`) and stored in `kitchen_collector_state` / `kitchen_collector_runs` without stack traces.
- Connect timeout: 3 s (`PDO::ATTR_TIMEOUT`). MySQL 5.0 has no `max_execution_time`, so query cost is controlled by the PK-only design and the `LIMIT` sizes.
- **Lag** = now − the last successful cycle. If the lag exceeds 30 s, screens show a banner: "Quinos link delayed. Last update 12:41:05." Screens keep working from local data, and staff actions still save.
- **While the lag exceeds the integrity grace period, the transaction check pauses**, so an outage never produces "not observed" exceptions. It resumes and catches up afterwards.
- A separate kitchen health page follows the pattern of the Report Cache health page; the Report Cache itself is not changed. There is also an optional email alert through the existing mail transport after 10 minutes of failure. The alert is off by default.

### 2.6 Screens

- Each screen polls `GET /kitchen/stations/{code}/feed?since=<version>` every 3 s. It is a small JSON response from local tables, with an `ETag` / version counter, and a `304`-style empty response when nothing changed.
- Each screen sends a heartbeat. "Delivered to screen" (Pending Acknowledgement) is set by the first feed response that contains the item.
- There are no websockets and no Quinos UDP. A push channel can be considered later, but it is not needed for 3 s latency.

**As implemented (Phase 3, [phase3-implementation.md](phase3-implementation.md), sections 7 and 10):** `GET /kitchen/monitor/feed?station=<id|all|unassigned>` every 5 s (configurable 3–60 s; 60 s while the tab is hidden), one request in flight per screen, `since=<version>` answered with a short `unchanged` JSON body (not HTTP 304). Connection loss keeps the cards visible with a banner; after three intervals without fresh data the board is marked Not current. A cache-only heartbeat shows whether a screen is connected; "delivered to screen" is not recorded. Feed and acknowledge are rate-limited per staff member and endpoint (240 and 120 a minute), and successful polls are not written to the page-visit log. The feed reads the application database only; measured Quinos queries per poll: 0.

---

### 2.7 Investigation searches and live lookups

- **Historical searches run on application-database snapshots**, using the local indexes in [database-design.md](database-design.md), section 2.7. Broad searches need a date range and are paginated. No search is translated into a Quinos query.
- The **bounded live lookup** ([exception-management.md](exception-management.md), section 9.2) is for one bill outside coverage only. It reads the bill by PK, its lines by `sales_id` (index), its activity entries by a PK range around the bill's time (found through the snapshots), and kitchen orders only inside a bounded id range. There is never a full scan, because `tbl_kitchen_orders.salesId` and `tbl_activity_logs.salesId` are not indexed.
- Live lookups are rate-limited (10 per user per hour), audited in `kitchen_live_lookups`, labelled in the results, and **do not** extend coverage. They are off by flag (`KITCHEN_LIVE_LOOKUP_ENABLED=false`) until check P7 has measured them on production.
- Each slow collector cycle also records `SELECT NOW()` against the portal clock (`db_clock_offset_seconds`). It costs one trivial query and supports the clock handling in [exception-management.md](exception-management.md), section 5.3.

## 3. Quiet-hours rule

The production rule "no heavy Quinos queries 08:30–18:00 WIB" stands. The collector's per-cycle queries are light by design and are measured in check P7 before the collector is ever connected to production Quinos. Every backfill, historical reconciliation or bulk integrity rerun against Quinos runs **outside 08:30–18:00 WIB**, and those jobs work from local snapshots wherever possible.

---

## 4. Phase 1 status

- The read-only collector is implemented for local development (2026-12-22), awaiting review: [phase1-implementation.md](phase1-implementation.md). It is not committed or deployed.
- The kitchen migrations live in `database/migrations/kitchen/`, which is never loaded by default. They are guarded against Quinos, production and the production app host. Any `migrate` command pointed at the Quinos connection is refused.
- The schedule entry exists only when `KITCHEN_COLLECTOR_ENABLED=true` (default `false`). With `APP_ENV=production` the collector also refuses to read Quinos unless `KITCHEN_ALLOW_PRODUCTION_SOURCE=true`, which requires gates G1–G3.
- No query has been run against production. All timings are from the local copy. The production query budget (P7) is still to be measured during G1, outside the quiet hours.
- When polling starts, it runs in **shadow mode** (collect and compare, no screens) until Phase 1's exit criteria are met ([roadmap.md](roadmap.md)).

---

## 4A. Phase 1A status

- **Local data only.** Exception Centre, Overview, Order Investigation, Incidents, Rules and System Health read only the application database. Tests assert that no query reaches the Quinos connection while these pages are browsed. System Health shows the collector's recorded state and runs no probe.
- **Bounded queries.** Every list is paginated. Investigation text searches are limited to 31 days and 500 candidate bills; a reference search needs no dates. Exception Centre date filters are limited to 366 days. A bill report is limited to 400 lines, 500 activity entries and 20 linked bills.
- **Detection is off by default.** `kitchen:check` reads only local snapshots and is scheduled only when `KITCHEN_EXCEPTION_DETECTION_ENABLED=true` (default `false`).
- **Off by flag.** Email notifications and the live Quinos lookup are off, and neither exists in code yet.
- **Storage.** `kitchen:storage` reports rows, bytes (MySQL estimate) and a 400-day projection. No snapshot pruning exists.

## 4B. Phase 3 status

- **Screens add no Quinos load.** The Live Kitchen Monitor, its feed and acknowledgement read and write the application database only. Tests assert that only the application connection is used; the measurement found the Quinos connection never opened.
- **Measured on the local simulation** (SQLite, `php -S`, no OPcache): station feed median 22 ms, supervisor feed 37 ms, 24–26 application queries per poll, 21–46 KB per full reply and 0.8 KB unchanged. 16 station screens plus a supervisor cost one 411 ms refresh round in process. Over HTTP on the single-threaded development server, 16 concurrent screens gave median 379 ms and p95 1.1 s with no errors. Production numbers need the server stack (gate G1).
- **Collection is unchanged.** Work items are built after each collector cycle from local snapshots. Any number of screens leaves the collector's Quinos query budget as it was.
- **Simulation is isolated.** `KITCHEN_SIMULATION=1` (local or testing only) moves every connection to SQLite files under `storage/app/kitchen-simulation`; nothing is written to Quinos or the portal database.

## 4C. Phase 4 status

- **Workflow actions add no Quinos load.** Feed, receipts, acknowledgement, preparation actions, corrections and the station history read and write the application database only. Tests and the measurement both found the Quinos connection never opened ([phase4-implementation.md](phase4-implementation.md), section 12).
- **Measured on the local simulation** (SQLite, in process, 20 repeats): station feed median 44 ms (26 queries), supervisor feed 88 ms (24 queries), preparation actions 9–10 ms, correction 13 ms, station history 54 ms, workflow check 89 ms per collector cycle. Screen receipts write at most one value per item, once, and never a row per poll.
- **Storage growth:** about 2.6 event rows per completed item (acknowledge, start, ready, plus partial steps). The work-item row is updated in place; no row is created per poll.
- **Rate limits** per staff member and endpoint: feed 240/min, acknowledge 120/min, preparation and correction actions 120/min, receipts 240/min. Several screens on one login share them.

## 4D. Phase 5 status

- **Recovery adds no Quinos load.** Every recovery page and action reads and writes the application database only. Tests (`DB::listen`) and simulation S30 record 0 queries on any other connection. Quinos reprints are recorded, never invoked.
- **No printing path.**
  - The server sends nothing to any printer, spooler or driver.
  - With `KITCHEN_RECOVERY_PHYSICAL_PRINTING` off (default), handoffs are simulated.
  - With it on, a person opens the browser print dialog after the handoff is recorded. A completed dialog is not recorded as printed.
- **Measured on the local simulation** (in process, median of 10):
  - Recovery Centre 38 ms (23 queries); send page with preview 33 ms (40); attempt page 29 ms (18); frozen document 4 ms (6).
  - Actions take 6–28 ms with 11–51 queries ([phase5-implementation.md](phase5-implementation.md), section 10.5).
- **Concurrency.** Optimistic `version` checks, unique request ids and a unique (send, station) case index, plus `lockForUpdate` on MariaDB. On the isolated SQLite simulation, 54 simultaneous calls produced one attempt per send, one decision per attempt and one handoff per authorised attempt. The MariaDB run waits for a disposable database and approval.
- **Outages.** Workflow findings that need current Quinos evidence are neither raised nor cleared while the collector is stale. Recovery requests are blocked while the source evidence is stale.
- **Rate limit.** Recovery requests and actions: 30 a minute per staff member.

## 4E. Phase 6A status

- **The Expo adds no Quinos load.** Pages, feed and the coordination check read the application database only; tests, simulation S40 and every measurement recorded 0 queries on any other connection. Readiness is derived at read time, so nothing is written per poll.
- **Measured on the local simulation** (in process, median of 20, 59 groups): feed 90 ms with 33 queries (117 KB full, 0.5 KB unchanged), pages 8–27 ms with 19 queries, coordination check 102 ms per `kitchen:check`. With 150 extra live orders (200 groups, the `expo.max_groups` limit) the feed took 289 ms, **still 33 queries**, 400 KB. Six concurrent display processes: median 125–129 ms, all 180 polls served ([phase6a-implementation.md](phase6a-implementation.md), section 11).
- **Unchanged polls still compute the board** and then reply with 0.5 KB; a cached version was not built, so a reply can never be stale while a station acts.
- **Rate limit** `kitchen-expo-feed`: 240 a minute per staff member, **unchanged**. Screens on one login share it. Realistic study at the configured limit (Phase 6A refinements, [phase6a-implementation.md](phase6a-implementation.md), section 16.5). Screens polled 5 s after each reply, all on **one** account, 5 minutes per round, with a station screen acting alongside:

  | Screens | Polls a minute | 429 | Median / p95 |
  |---|---|---|---|
  | 1 | 11.7 | 0 | 121 / 309 ms |
  | 6 | 69.3 | 0 | 133 / 246 ms |
  | 10 | 114.4 | 0 | 148 / 296 ms |
  | 16 | 182.9 | 0 | 152 / 248 ms |

  Station acknowledgement and preparation actions were never refused. One account reaches the limit at about 20 screens; dedicated screens should still use their own display accounts. The earlier 429s came from a benchmark that polled back to back on one account. A browser check confirmed one request per refresh, at most one in flight, 60 s polling in a hidden tab and no reconnection burst. Each poll builds the whole board (35 queries, unchanged replies included): CPU grows about 0.03 core per screen on the simulation.
- **Outages.** The feed is marked Provisional while the collector is stale; work stays on screen, no send is shown as fully Ready ("not verified") and nothing is presented as newly ready. `EXPO_COORDINATION_INCOMPLETE` (informational) is suspended (neither raised nor cleared).
- **Outstanding view.** Completed work past the display boundary is counted with one extra query per poll; the groups are built only when the Outstanding view is open.
- **Permissions.** `kitchen.expo.view` (assigned stations, or every station with `kitchen.monitor.all`) and `kitchen.expo.supervise` (every station and the coordination mode). Station scope is applied in the derivation itself, so a restricted viewer never receives another station's details. Nothing is granted automatically.

## 4F. Phase 6B status

- **No Quinos load.** Collection view, runner page, feeds, actions and the service checker read and write the application database only; tests, simulation S56 and every measurement recorded 0 queries on any other connection. Nothing is written to Quinos.
- **Measured on the local simulation** (in process, median of 15, 52 orders on the pass): collection feed 103 ms / 40 queries (141 KB full, 0.6 KB unchanged), runner feed 99 ms / 48 queries (71 KB), pages 7–27 ms; collect 20 ms, serve 96 ms, bulk collect of 5 items 23 ms; service check 63 ms. Eight concurrent screens (6 displays, 2 phones): median 134–145 ms ([phase6b-implementation.md](phase6b-implementation.md), section 15).
- **Storage:** about 0.9 KB per event (one per item per action) and 0.5 KB per service line; one audit row per request.
- **Rate limits** (per staff member): `kitchen-service-feed` 240 a minute and `kitchen-service-action` 120 a minute. The Phase 6A Expo limit is unchanged. No caching was added.
- **Concurrency:** one transaction per request (all or nothing), optimistic version plus fingerprint, unique (line, request id). **Lock order (acceptance fix, 2026-12-23): the items' work items first, then only existing service lines by primary key**; a missing service line is never read with a lock, because on MariaDB that takes a gap lock and two first collections deadlocked (13 deadlocks in the acceptance run). Verified on MariaDB after the one approved reset: the 22 earlier rounds and all 19 Phase 6B rounds, 0 deadlocks after the fix, whole-database audit clean, application and Quinos unchanged ([phase6b-implementation.md](phase6b-implementation.md), sections 20.5–20.6).
- **Lock waiting (final acceptance, 2026-12-23):** each attempt of a collection or serving request waits at most 2 s for a lock (a SESSION setting, restored afterwards on every path; never a global variable), at most 2 attempts inside a 5 s budget, a retry only after a confirmed full rollback. Past that the screen says "busy: nothing was saved" and keeps the request id. A failure at or after the commit is never retried: the request id is looked up ("saved" or "unknown outcome", checked again read-only). On MariaDB 10.5 a 2 s wait ends after 2–3 s, so a lock timeout answers after about 3 s and one attempt. Final complete MariaDB run after the second approved reset: 0 deadlocks, audit clean; the report's 3 failed expectations were a harness timing assumption ([phase6b-implementation.md](phase6b-implementation.md), sections 21.1–21.5). Feed profile at 25–500 active orders: section 21.6.
- **Outages:** while collection is stale, new collection, redelivery and review decisions are refused (`source_stale`); no confirmation passes it. Food already taken can be recorded as PROVISIONAL with a note, which opens a supervisor review (`SERVICE_PROVISIONAL_RECORD`); serving food already collected is recorded as provisional. Source-based service findings are suspended.
- **Realistic workload at the configured limits** (acceptance, 2026-12-23; nothing overridden): 8 screens (normal) and 14 screens (busy), with stations, Expo, supervisor coordination, pass collection and mobile runners collecting and serving. Feeds median 112 / 175 ms, p95 218 / 262 ms; actions median 14 / 11 ms; **0 HTTP 429s, 0 DB errors, 0 non-application queries**; CPU 10 % average and 22 % peak. Deliberate rate-limit test (four clients flooding one account): 267 of 3,831 requests answered, 3,564 refused with 429. With several hundred open items (the heavy-pass stress run), feeds take about 0.7 s and 0.5–0.8 MB: feeds are not paged ([phase6b-implementation.md](phase6b-implementation.md), section 20.7).
- **Permissions:** ten `kitchen.service.*` permissions (the tenth, `direct_override`, added in the acceptance refinements), none granted; station scope enforced in feeds and again inside each action; display-only accounts take no action.

## 4G. Phase 6C.1 status

- **No Quinos load.** The Welcome section and the analytics foundation read the application database only. Tests assert an unchanged Welcome query count (4, all application) for 0, 1 and 13 cards, and `SELECT`-only, application-only queries for every analytics calculation.
- **Welcome page** (in process, simulation databases, median of 40): supervisor 30.0 → 34.4 ms with 13 cards (HTML +22 KB, +1.4 KB gzipped); kitchen staff, runner and restricted accounts +1 ms. No polling, live count or per-card query ([phase6c1-implementation.md](phase6c1-implementation.md), section 2.5).
- **Analytics** (benchmark on a generated SQLite file, 300 sends a day): one day 276 ms, 14 queries, 16 MB; 30 days 8.7 s; 400 days 118 s and 170 MB. Linear at about 0.95 ms per send, memory bounded by the 500-send chunk. Activity figures scan `kitchen_work_items` until the proposed timestamp indexes exist (1.2 s → 9 ms for one day on the benchmark). No index, cache or summary was added: they are Phase 6D proposals ([analytics-architecture.md](analytics-architecture.md), sections 11–12). Smart Report Cache settings untouched and not used.
- **No writes, locks or transactions** in analytics; no MariaDB concurrency run was needed or made, and no reset.

## 4H. Phase 6C.1A status

- **No Quinos connection in this phase.** The collector reads one more column, `tbl_sales.date`, in the bill query it already runs: no new Quinos query, index or write. Production type and behaviour are unverified (check P11).
- **Analytics, rewritten for speed, with identical figures** (SQLite benchmark, 120,000 sends, uncached, median):
  - 1 day 310 → 48 ms; 7 days 2.1 → 0.35 s; 30 days 9.4 → 1.6 s: targets met;
  - 90 days 27.3 → 5.0 s: target missed by 0.02 s; 400 days 121.8 → 22.0 s: target missed;
  - peak memory 170 → 57 MB at 400 days; activity peak 313 → 0.5 MB.
  - Details: [phase6c1a-implementation.md](phase6c1a-implementation.md), sections 5–7.
- **Indexes.** Migration `2026_12_31_000002` (four `kitchen_work_items` timestamp indexes) is guarded and **not applied to the local application database**.
  - Write cost: +15 µs per work-item insert (27 → 41.5 µs); updates unchanged.
  - Storage: about 28 bytes per row per index.
  - Activity, 30 days: 1.4 s → 0.25 s.
- **Business date.** Migration `2026_12_31_000001` (two nullable columns and one index on `kitchen_bill_snapshots`) is guarded, has no backfill, refuses rollback while any date is recorded, and is **not applied locally**. The collector behaves as before until it is.
- **Daily summaries** were prototyped in the benchmark copy only: 400 days in 1.3 s, 90 days in 0.22 s, figures identical. **No application table, schedule or cache was added.** Smart Report Cache untouched.
- **Welcome page:** a class change on the module card title only. No query, script or polling added.
- **No reset** of the application, simulation or disposable concurrency database. The benchmark databases are throw-away SQLite files under `storage/app/kitchen-acceptance/`. The 6C.1 benchmark file is back to its original state, and every experiment ran on a copy.

## 4I. Phase 6C.2 status

- **No Quinos load.** The dashboard reads the application database only: 0 Quinos queries and 0 writes in every test and benchmark run.
- **One calculation per request.** One cohort pass (`cohortByHour`, merged into hours, days and the total), oversight at most once. No per-order or per-station query loop: queries grow only with 500-send chunks (1 d 49, 30 d 236, 31 d 247).
- **No polling.** The page is calculated when opened, applied or refreshed by hand. It shows the calculation time and query count. Rate limit `kitchen-analytics`: 30 requests a minute per staff user.
- **Range limit.** At most 31 days, enforced on the server. An invalid selection calculates nothing.
- **Measured** (SQLite synthetic copy, full HTTP requests, three runs each):
  - 1 day 130–194 ms (11–14 MB);
  - 7 days 0.55–0.60 s;
  - 30 days 2.16–2.28 s (~67 MB);
  - 31 days 2.20–2.51 s.
  - Targets (1 s, 2 s, 3 s) met. HTML about 110 KB, JSON payload 3–7 KB.
  - MariaDB and production MySQL **not measured**: [phase6c2-implementation.md](phase6c2-implementation.md), section 9.
- **Browser.** Chart.js 4.4.4 (as elsewhere), loaded only when a valid selection is shown. Any existing chart is destroyed before drawing. Animation is set by `Object.assign(Chart.defaults.animation, …)`, avoiding the v1.1.3 defaults bug, and is off under reduced motion. Charts were drawn about 250–480 ms after navigation.
- **Not changed:** Smart Report Cache, daily summaries (none), indexes and migrations (none applied), `.env`, Docker, Cloudflare, Microsoft Graph, release version.

**Acceptance refinements (2026-12-23)** ([phase6c2-implementation.md](phase6c2-implementation.md), section 15):

- **Extra work per request is small and query-bounded:** the threshold history (two small reads), the coverage state for every viewer, and L8 (one indexed read). Queries rose by about 6 per request (30 d 242 → 248 on the 40-day self-test copy). Still no per-order or per-station loop.
- **Earlier-work view:** the same L4–L7 rules over the 30 days before the horizon, at most 50 orders listed, same rate limit and scope.
- **Migration:** only `2026_12_31_000001` applied, to the local development database after a reviewed `--pretend`, a backup and before/after fingerprints (section 15.8). `000002` (four work-item indexes) **not applied**.
- **Index finding (SQLite self-test of the MariaDB harness; not MariaDB evidence):** the dashboard does not use the four indexes; only `activity()` does, and no page calls it yet. With all four: `activity()` 30 d 300 → 236 ms, 1 d 129 → 8.5 ms; inserts 222 → 343 ms per 20,000 rows; the `ready_at` index is never chosen.
- **MariaDB benchmark prepared, not run:** it needs an approved database `gfs_kitchen_analytics_bench` and a restricted account (section 15.9). `gfs_kitchen_conc_disposable` was not touched.
- **Simulation isolation:** the analytics profile writes only `storage/app/kitchen-simulation-analytics`; the operational simulation files were not modified by it.

## 4J. Phase 6E.4B status

- **Closed-bill re-read (stream 9).** Bounded by count (25 per query), age (24 h) and interval (at least 5 minutes per bill). Never a scan of `tbl_sales`. Estimated from the real 25 Dec close times at the 5-second cycle: 1,251 bill queries and 370 line queries a day, at most 41 bill queries in the busiest hour and about one of each kind per minute ([collector-reconciliation-policy.md](collector-reconciliation-policy.md), section 5). Can be switched off with `KITCHEN_CLOSED_BILL_RECHECK=false`.
- **Measured** (23 to 25 Dec catch-up, local Quinos copy, isolated SQLite): Quinos queries 244 → 246, application queries 3,728 → 3,781, wall time 18.7 → 20.5 s, peak memory 53.2 → 53.3 MB (final code).
- **Measured** (25 Dec live-style replay, isolated copies): collector cycle median 87.9 ms (6E.4A) → 87.2 ms with the re-read on; at lunchtime (11:00 to 12:30) 36.1 ms off, 37.5 ms on, 0.8 extra Quinos queries a minute. A bill first stored already closed by a catch-up is aged from when it opened, so a long catch-up does not make old bills look just closed (before that rule the cycle median was 139 ms).
- **Integrity check.** The stream-delay measurement adds three small reads of the application database per check; no Quinos query. Monitoring interruptions are read from `kitchen_coverage_periods` only.
- **System Health.** The interruption list is paginated (10 per page) with a date range.
- **Workers.** 5 vs 6 vs 8 PHP workers estimated by replaying measured screen requests with the slow report pages ([phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md), section 9.4). No worker count changed.
- **Not measured:** MySQL 5.0.21 query cost and the production schema (G1, M6); the check and cycle on the Docker host (M2).

## 5. Character set notes

- On production, `tbl_*` text is latin1 **[Prod?]** and the local copy is utf8 **[Local]**. Test fixtures must include latin1 bytes (for example `é`, `ñ` and the right single quote 0x92) in item and printer names.
- Printer names are matched as **exact byte strings**, so trailing spaces matter (`cake printer `). The comparison is not case-folded, to stay consistent with Quinos' case-sensitive `contains`.
