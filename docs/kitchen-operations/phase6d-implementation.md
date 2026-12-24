# Phase 6D: Kitchen Operations performance, storage and scalability

Status: **implemented locally (2026-12-24), uncommitted, awaiting review.** Development only.

What was and was not done:

- **Database writes.** The only change to the populated local application database is the approved Gelato Bar description (Part A). No export, collector run or integrity check ran against that database, and this phase granted no permission. One grant made through Settings → Security on 24 Dec is reported in section 10.
- **Production and infrastructure.** No production access and no Quinos write. No email, no physical printing and no database reset. No migration was applied, and `2026_12_31_000002` is still pending. No new dependency, no automatic retention or pruning, no `.env`, Docker or infrastructure change, no version change and no commit.
- **Phase 7** has not started.
- **Where the measurements ran.** Every benchmark ran on synthetic SQLite files in the session scratchpad, or in the simulator's own SQLite databases. The only exception is the storage measurement, a read-only pass over the development MariaDB.
- **Production capacity.** No figure in this document is a production measurement.

Contents:

1. Summary
2. Final 6C.4 refinements (Part A)
3. Excel memory (Part B)
4. Background exports: design and estimate (Part C)
5. Live Monitor, Expo, Collection and Runner (Part D)
6. Analytics daily summaries (Part E)
7. Index verification (Part F)
8. Storage and retention (Part G)
9. Peak simulation (Part H)
10. Verification (Part I)
11. Bottlenecks and recommended production limits
12. Files
13. Decisions that need approval
14. Phase 7 production-readiness checklist

---

## 1. Summary

| Part | Result |
|---|---|
| A | Gelato Bar description corrected through `StationService`: it now describes the approved portion routing. The update was versioned and audited, with a verified backup first. Order Journey and bill workbooks now show Observation Only times as recorded but "not measured". Export writes clarified (section 2.3) |
| B | The XLSX writer streams to disk (XMLWriter + ZipArchive, rows spooled to `php://temp`). Two analytics memory fixes: the acknowledgement-threshold memo and timing-only group states. **Every report at 31 days peaks at ≤ 84 MB at stress volume** (1,650 sends a day), and every report stays under the 128 MB limit, which is unchanged. The Order Journey exports 51,150 rows in 68.6 MB; before, 3,720 rows were refused. 56 workbooks reopened and reconciled: 0 mismatches, 0 formulas, 0 hidden sheets. 0 Quinos queries |
| C | Background export architecture designed and estimated. It runs as a scheduled command in the existing scheduler container: no new container and no queue worker. Not built; needs one migration |
| D | `FeedGate`: a signed, scope-bound version token lets an unchanged poll skip the board rebuild. The token ends at the next committed kitchen write, the first time-based change (exact warning, overdue and visibility moments) or a reuse limit of 30 s (stations) or 10 s (Expo, collection, runner). Nothing is cached on the server. Pagination replaces the silent 200-order cut on all five screens |
| E | Daily summaries re-evaluated with the current calculation: **identical to live at 1, 7, 30, 90, 180, 365 and 400 days, on both the cohort and the business basis** (exact distributions, no averaged percentiles). 400 days from states takes 1.2 s (cohort) and 1.9 s (business); live takes 22 s and 24 s. Invalidation measured for a late event, a business-date move inside and out of the window, and a removed date: stale until the touched days are rebuilt (58–130 ms), then identical. Design updated; no table built |
| F | The four pending work-item indexes were measured on SQLite: 1-day activity 180 → 1.9 ms, 31 days 200 → 116 ms. Overhead is +14 µs for each inserted work item and +3 µs for each update, plus 112 bytes per row. MariaDB benchmark preparation requirements are listed. The migration is kept as is and not applied |
| G | Storage measured per table and projected by category: about 10 MB a day at 300 sends, 27 MB at 800 and 55 MB at 1,650. Sales-line snapshots are 58 % of the growth and their indexes are 2.4× their data. Retention, archival and backup recommendations made; nothing deleted |
| H | Peak simulation at 100–1,000 active sends, 1–25 screens and 5 stations. See section 9 |
| I | Full suite **1,078 (1,077 passed, 1 optional skip)**; simulators **169/0** and **57/0**; the 21 real-data workbooks replayed **identical cell by cell** to 6C.4; 40 responsive screenshots of the live screens at peak data, 0 overflow. See section 10 |

---

## 2. Final 6C.4 refinements (Part A)

### 2.1 Gelato Bar description

Applied once with `StationService::update` (the station's version check, a `kitchen_station_events` row and a `staff_audit_logs` row). The script refuses if the station is not `GELATO` #6, if it is not active, or if its description is not exactly the expected old text. The `p6d/DESC_APPLIED` marker prevents a second run.

| | |
|---|---|
| Before | "No printer of its own. Gelato modifier rules on BILL PRINTER #2; the routing of Gelato portions is a pending management decision." |
| After | "No printer of its own. Routed from BILL PRINTER #2: Gelato portions (category Gelato #41) are prepared here (preparation required, from 24 Dec 2026); Gelato modifiers follow their portion. Observation Only; direct service." |
| Backup | `storage/app/kitchen-backups/20261224-phase6d-gelato-description/` (44 tables), verified before the update |
| After the update | Backup check: only `kitchen_stations` (#6: description, version 3, updated_by, updated_at), `kitchen_station_events` (#22 `updated`, before/after) and `staff_audit_logs` (#97 `kitchen_station.updated`) differ from the backup. Every other table and station is identical |

### 2.2 Observation Only in the Order Journey

Times recorded at an Observation Only station (an acknowledgement or a ready tap, if anyone recorded one) are still shown, so no evidence is hidden. They are labelled "recorded (Observation Only, not measured)" and are excluded from every judgement, as in the analytics (6C.4 Part B). This applies to the Order Journey page, the per-bill journey and the bill workbook. Tests: `KitchenReportsTest`, `AnalyticsEligibilityTest` (8).

### 2.3 What an export writes

An export runs **no calculation writes**: no kitchen table changes, nothing is cached, and Quinos is never queried. Each request writes exactly **two audit rows** in the application database: one `staff_audit_logs` row (who exported what, or why it was refused) and the portal's usual `user_page_logs` row. Measured in every benchmark run (`app_w` = `staff_audit_logs:1, user_page_logs:1`). The temporary files (row spool, ZIP parts) are deleted before the response ends, including on refusal.

---

## 3. Excel memory (Part B)

### 3.1 Root causes, profiled

The existing dependency PhpSpreadsheet holds every cell as an object: about 700 bytes held, 1,200–2,700 bytes at the writer's peak. That is why 6C.4 refused the 31-day Order Journey at 120 sends a day (3,720 rows).

The project already has the tools for a streaming writer: `XMLWriter` (enabled by default in PHP) and `ZipArchive` (the `zip` extension, installed by `docker/php/Dockerfile`). **No new dependency.**

Profiling at stress volume showed two more causes outside the writer, in the analytics calculation:

| Cause | Before | After |
|---|---|---|
| `AckThresholds` memo keyed by exact timestamp: up to 50,000 entries a request, almost no hits | ~23 MB at 800 sends a day | Keyed by station and setting segment (binary search over change times): a handful of entries, figures identical (test at every change ±1 s) |
| Breakdown groups (item, category, hour, day) kept duration histograms for **every** time figure and every station, only to report one or two | Preparation Time at 1,650/day: **fatal at 128 MB** | `CohortState::timing([...])` keeps only the figures the report shows (T3/T5 or T2), and no per-station copy. Other figures are `null`; `toArray()` refuses, so a projected state can never be stored or merged by mistake |

### 3.2 Writer

`XlsxStream` writes each sheet's XML to a temporary file row by row, with a disk-based shared-strings table, then zips it.

- `RowSpool` keeps a table's rows in `php://temp/maxmemory:262144`: memory up to 256 KB, then disk.
- The layout, styles, number formats, frozen header, filters, print setup and Definitions sheet are the same as in 6C.4.
- Safety is the **row volume** (`kitchen.exports.max_rows` = 60,000 per table), not the number of days.
- The optional cell ceiling (`max_cells`, `null`) and the request's own `memory_limit` (never raised; 8 MB guard) are checked before and while writing.
- A workbook that does not fit is refused whole: the viewer sees "too large… nothing was exported" and the refusal is audited. No partial file is ever offered.

### 3.3 Benchmark (synthetic SQLite, full HTTP request, one PHP process at 128 MB)

**Order Journey by days and volume.** The first matrix ran before the analytics fixes. Peak is absolute (`memory_get_peak_usage`).

| Sends a day | 1 d | 7 d | 21 d | 30 d | 31 d |
|---|---|---|---|---|---|
| 120 (busiest real day: 119) | 39.6 MB, 0.13 s | 56.4, 0.5 s | 62.6, 1.1 s | 63.8, 1.6 s | 63.4 MB, 1.6 s (3,720 rows) |
| 300 (normal) | 44.8, 0.2 s | 62.2, 0.9 s | 66.1, 2.7 s | 68.6, 4.2 s | 68.5 MB, 4.0 s (9,300 rows) |
| 800 (holiday) | 55.0, 0.4 s | 65.2, 2.4 s | 74.7, 7.3 s | 83.9 | 84.0 MB, 10.6 s (24,800 rows) |

**Order Journey by rows** (the safety measure):

| Rows | Peak | Time |
|---|---|---|
| 960 | 60.1 MB | 0.6 s |
| 4,950 | 63.9 MB | 2.2 s |
| 9,900 | 68.2 MB | 4.6 s |
| 24,750 | 83.5 MB | 10.6 s |
| 51,150 | 88.7 MB, then **68.6 MB** after the analytics fixes | 23.5 s, then 21.8 s |

**All twelve reports at 31 days, after the fixes:**

| Report | 800/day | 1,650/day |
|---|---|---|
| Order Journey | 63.5 MB, 10.0 s (24,800 rows) | 68.6 MB, 21.8 s (51,150 rows) |
| Missing Kitchen Records | 37.3 MB, 0.1 s | 37.3 MB, 0.1 s |
| Station Activity | 62.8 MB, 5.4 s | 67.4 MB, 12.6 s |
| Item Preparation | 71.6 MB, 6.8 s (before: 114.8) | 83.8 MB, 15.3 s |
| Acknowledgement | 73.3 MB, 8.9 s (before: 109.2) | 80.1 MB, 18.8 s (before: 98.0) |
| Preparation Time | 71.6 MB, 7.0 s (before: 114.8) | 83.8 MB, 14.7 s (before: fatal) |
| Coordination | 63.8 MB, 5.6 s (5,116 rows) | 68.9 MB, 12.0 s (10,364 rows) |
| Collection and Serving | 62.8 MB, 4.7 s | 67.4 MB, 10.0 s |
| Cancellations | 62.8 MB, 4.9 s | 67.4 MB, 10.2 s |
| Recovery | 62.8 MB, 4.8 s | 67.4 MB, 10.1 s |
| Exceptions | 37.3 MB, 0.1 s | 37.3 MB, 0.1 s |
| Coverage | 62.8 MB, 4.7 s | 67.4 MB, 10.1 s |

Every request returned 200 with 0 Quinos queries. Queries grow with days, not rows: 1,010 at 31 days and 800/day, 2,066 at 1,650/day.

**Targets.** Order Journey for 31 days at realistic and holiday volume stays under 96 MB: **met** (63.5 MB at 800/day, 68.6 MB at 1,650/day). Every report also stays under 84 MB at stress.

**Time is now the limit, not memory.** At 1,650 a day, five reports take 14–22 s against PHP-FPM's 30 s `max_execution_time` (nginx waits 60 s). That is the reason for Part C.

### 3.4 Reconciliation

Every successful workbook was reopened by `reconcile.php`, a separate reader, and checked with `ZipArchive::CHECKCONS`. The reader follows the workbook relationships and the shared strings, then checks:

- every sheet is visible and holds no formula;
- the Details header, row count and **every cell** (value, type and number format) equal the report's own rows;
- every other table sheet holds the rows of its table;
- the filter, frozen header and repeated print title are set.

- **56 workbooks** (32 in the first matrix, 24 in the second): 0 mismatched cells, 0 formulas, 0 hidden sheets, 0 problems.
- Six representative files were also opened **read-only in Microsoft Excel** on this PC (COM, normal load, no repair, never saved): the 51,150-row Order Journey (twice, from both matrices), Acknowledgement, Coordination (10,364 rows) and Missing Kitchen Records at 1,650 or 800 a day, plus a bill investigation workbook.
  - Every file opened without a repair prompt.
  - Details used rows equal the table plus 7 heading rows, with the auto-filter on, the header frozen at row 7, print title `$7:$7` and landscape orientation.
  - The bill workbook (streamed through the same writer) has its eight sheets, Investigation Summary to Recovery and Reprint History: 258 ms, 52.5 MB peak, 20 KB, 0 Quinos queries.

### 3.5 Before and after

| | 6C.4 | 6D |
|---|---|---|
| Order Journey 31 d at 120/day | refused (3,720 rows over the cell budget) | 63.4 MB, 1.6 s |
| Order Journey 31 d at 800/day | refused | 63.5 MB, 10.0 s |
| Largest workbook exported | ~2,500 rows | 51,150 rows (68.6 MB) |
| Analytics calculation at 1,650/day, Preparation Time | fatal (128 MB) | 79.5 MB |
| Safety rule | estimated cell budget (days in practice) | rows per table (60,000) + live memory guard |

---

## 4. Background exports: design and estimate (Part C)

Not built. It needs one migration and approval.

### 4.1 When

The interactive export stays for workbooks expected to take a few seconds: estimated rows ≤ 10,000 and a window ≤ 7 days at the measured rate (about 2.3 s per 5,000 Order Journey rows).

Anything larger becomes a background request. The estimate is the report page's own row total, which every report page already shows. The runner counts again while spooling and enforces `max_rows` as today.

### 4.2 Lifecycle

```mermaid
stateDiagram-v2
    [*] --> pending: requested (permission + scope checked, audited)
    pending --> processing: claimed by the runner (permission + scope re-checked)
    pending --> failed: permission or scope changed / queue full
    processing --> ready: written, reopened, reconciled, sha256 recorded
    processing --> failed: refused (rows/memory), error, timeout, heartbeat lost
    ready --> expired: expiry time passed (file deleted)
    failed --> [*]
    expired --> [*]
```

### 4.3 Table (proposed, not created): `kitchen_export_requests`

| Column | Purpose |
|---|---|
| `id`, `token` (32 random hex, unique) | The token is the only identifier in URLs; ids are never exposed |
| `requested_by` | `staff_users.id` |
| `report`, `params` (JSON) | The normalised `ReportRequest`: window, basis, filters, as-of |
| `scope_hash` | sha1 of the station ids and permission flags resolved at request time |
| `dedupe_key` | sha1(requested_by, report, params, scope_hash) |
| `status`, `progress_rows`, `estimated_rows` | Lifecycle and progress (rows written / estimated) |
| `attempts`, `runner_token`, `heartbeat_at` | Claiming and liveness |
| `file_path`, `file_bytes`, `sha256`, `reconciliation` (JSON) | Set only when ready |
| `failure_code`, `failure_message` | Fixed codes: `permission_changed`, `scope_changed`, `too_large_rows`, `too_large_memory`, `timeout`, `runner_lost`, `disk_low`, `error` |
| `requested_at`, `started_at`, `finished_at`, `expires_at`, `downloaded_at`, timestamps | |

Indexes: `(status, requested_at)`, `(requested_by, status)`, `dedupe_key`. Size: about 1 KB a request. Rows are kept as audit; only the files expire.

### 4.4 Runner

The runner is a scheduled command, `kitchen:exports --scheduled`, in the **existing** `gfs_scheduler` container.

- **Schedule:** every minute, `withoutOverlapping(15)`, `runInBackground()`. That is the same pattern as `kitchen:collect`, so no queue worker and no new container.
- **Claim:** it takes the oldest `pending` row with an atomic `UPDATE … WHERE id = ? AND status = 'pending'`, setting a new `runner_token`. Only one process can win.
- **Concurrency:** `kitchen.exports.background_slots` = 1, a database cache lock shared by every container, like the Report Cache slots. Exports never touch Quinos, so the Quinos admission gate is not involved.
- **Memory and time:** each export runs in its own artisan process with the normal 128 MB limit and a wall limit of 10 minutes (`kitchen.exports.max_seconds`). The heartbeat is renewed every 1,000 rows. A run ends after 50 s of claiming, so it never overlaps the next minute's run.
- **Quiet hours:** an optional `kitchen.exports.paused_between` (for example 11:30–14:00 and 18:00–21:00) keeps large exports out of service peaks. Requests stay pending until then.

### 4.5 Security

**At request.** The request needs the 6C.4 checks: `kitchen.analytics.export` plus the report's own permission, inside the viewer's station scope. The `scope_hash` is recorded.

**At claim.** The runner checks again before reading any row:

- the requester is still active;
- they still hold both permissions;
- they still see the same stations: the scope hash is recomputed from current grants.

Any difference fails the request with `permission_changed` or `scope_changed`, and nothing is written.

**At download.** `GET /kitchen/reports/exports/{token}` re-authorises every time:

- the same staff user as the requester (no sharing of links);
- the same permissions and scope hash as now;
- status `ready`;
- not expired;
- the file's sha256 equals the recorded one.

Anything else returns 403/404/410. The file is streamed from the private disk (`storage/app/private/kitchen-exports/YYYY-MM-DD/{token}.xlsx`), never from `public/`. Responses carry `Cache-Control: no-store`.

**No partial downloads.** The writer writes `{token}.xlsx.part`. Only after `CHECKCONS` and the reconciliation reader pass is the file renamed (atomic on one filesystem) and the row set to `ready`. A failed or killed run leaves only a `.part` file, and the cleanup deletes it.

### 4.6 Duplicates, limits and disk

- **Duplicates:** a request whose `dedupe_key` matches a `pending`, `processing` or unexpired `ready` row returns that row. Nothing is queued twice.
- **Limits:** at most 3 open requests per user and 20 pending in total (`kitchen.exports.max_pending`). Over a limit, the request is refused with a message; it is never silently dropped.
- **Disk:** before claiming, `disk_free_space(storage)` must be ≥ max(1 GB, 20 × the estimated file size). The measured size is about 46 bytes a row (24,800 rows = 1.1 MB), so a 60,000-row table is about 2.8 MB.
- **Total cap:** the directory is capped at `kitchen.exports.max_storage_mb` (500). Over either limit, the request stays pending with "waiting for disk space", and the condition is logged.

### 4.7 Expiry and cleanup (needs approval: it deletes files)

- Ready files expire after 24 h (`kitchen.exports.ttl_hours`).
- A daily cleanup (03:55, after the collector prune) deletes expired files and `.part` files older than 1 h, and marks the rows `expired`.
- A request stuck in `processing` with a heartbeat older than 5 minutes becomes `failed (runner_lost)`. It is retried once if `attempts` < 2.
- Only export files are deleted: they are copies of data that stays in the database, so they are not evidence. Request rows are kept (audit).

### 4.8 Audit

`staff_audit_logs` gets one row for each request, refusal, failure, download and expiry. The row names the report, the window, the row count and the token prefix, never the content.

### 4.9 Compatibility

| | |
|---|---|
| Scheduler | One `schedule:run` a minute (`docker/php/scheduler.sh`). Background tasks already run in their own processes (`kitchen:collect`, `kitchen:check`). One export process at 128 MB fits the 1 GB scheduler container beside them |
| Docker | No change. `storage/` is already a bind mount shared by `gfs_app` and `gfs_scheduler`, and both use the `database` cache store for locks |
| MySQL | Exports read like the interactive reports: about 2,066 queries for 31 days at 1,650/day, bounded batches, no long transaction. One at a time |
| Backups | `storage/app/private/kitchen-exports/` should be excluded from host backups: the files are temporary copies |

### 4.10 Estimate

| Work | Estimate |
|---|---|
| Migration, model, request and download controllers, policy | 1 day |
| Runner command, claiming, heartbeat, `.part` + reconcile + rename, disk checks | 1.5 days |
| Status page (my exports, progress, download, failure reason), polling, notices | 1 day |
| Cleanup command, config, audit | 0.5 day |
| Tests (~25: permissions at three points, scope change, duplicates, limits, crash recovery, no partial file, expiry, disk low) and documentation | 1.5 days |
| **Total** | **about 5.5 days** |

---

## 5. Live Monitor, Expo, Collection and Runner (Part D)

### 5.1 The version check

Before 6D, every poll rebuilt the board, about 95 % PHP (model hydration and per-item views) and 3–5 % SQL. It then compared the content hash with the screen's version to answer "unchanged".

Each built board now carries a token:

`k6d.<generation>.<deadline>.<issued>.<content hash>.<signature>`

| Part | Meaning |
|---|---|
| generation | `FeedChanges`: a random value in the shared cache (production store `database`, shared by FPM and the scheduler container). It is renewed after every committed INSERT/UPDATE/DELETE/REPLACE on a `kitchen_*` table or `staff_users` through the application connection. Renewal follows the transaction: on commit, or at once outside a transaction; a rollback renews it too, as a safe choice. Collector bookkeeping (`kitchen_collector_runs`, `kitchen_collector_state`, `kitchen_terminal_clocks`) and pure "still seen" updates (only `last_seen_at`, `last_rechecked_at`, `observed_to`, `updated_at`) do not renew it, so an idle collector cycle costs no rebuild |
| deadline | Monitor: the first moment time alone changes the board. For pending work: eligible, eligible + warning, eligible + overdue. For any item: leaving the display window, the acknowledged-visible period or the ready-visible period. Exact to the second |
| issued, reuse limit | A token is never reused longer than 30 s (station and supervisor) or 10 s (Expo, collection, runner; their timers run in the browser from recorded times). This is the safety net for a change the signal cannot see: a write through another connection, or a cleared cache |
| scope + signature | HMAC with the application key over the feed, the viewer, every parameter, the stations and permission flags resolved for **this** request, the page and (Expo/service) whether the collector is currently provisional. A token from another viewer, station scope, permission set, filter or page never matches |

**What a poll does.** It still authenticates and authorises, records screen receipts, runs the work-item "behind" sync and computes collector health fresh. Then:

- **Token reusable:** the answer is `unchanged`, with health and the screen-seen map, and the board is not built.
- **Otherwise:** the board is built. If the content hash is the same, the answer is still `unchanged` with a new token, as before.

**What is never cached.** No board, count or permission result is cached on the server. The screen holds its own token.

**Preserved and tested** (`FeedGateTest`, 14 tests; Monitor, Expo and Service suites 100 tests unchanged):

- permissions: a removed grant gives 403 at once;
- station isolation;
- cancellations, staff actions and new orders: a rebuild on the next poll;
- settings and routing changes;
- prep and service updates, recovery;
- collector freshness: a stale collector flips `provisional`, which changes the scope;
- warning at exactly +120 s and overdue at +300 s with no write, so time alone updates the board;
- acknowledged work leaving after its visible period;
- the historical/outstanding boundaries;
- a raw PDO write caught by the reuse limit;
- forged, cross-viewer and cross-page tokens rejected.

### 5.2 The 200-order limit

Before, `max_cards`/`max_groups` = 200 cut the board, with only a `truncated` flag. Now every screen pages:

| Screen | Page size | What the viewer sees |
|---|---|---|
| Station / Supervisor | `kitchen.monitor.max_cards` (200) cards | "Cards X–Y of Z (page p of n)", Previous / Next (44 px targets). Search and filter return to page 1 |
| Expo | `kitchen.expo.max_groups` (200) groups | "Groups X–Y of Z…" |
| Pass collection | 200 orders | "Orders X–Y of Z…". If the open-service bound (300 outstanding sends) is reached, a notice says so |
| Runner | up to 60 ready items per station (longest waiting first) | "Showing the N longest waiting of M. Pass collection lists every one, page by page." |

Every authorised active order stays reachable, and the totals are always shown. `truncated` now means "more than one page".

### 5.3 Cost

**Build cost.** Measured at 500 active orders (SQLite, this PC, before the gate):

| Screen | Build |
|---|---|
| Station | 420 ms |
| Supervisor | 780 ms |
| Expo | 654 ms |
| Collection | 650 ms |
| Runner | 630 ms |

**Under the gate.** See section 9 for gated vs built replies under load. In short: a gated poll answers in 10–34 ms with a 0.5 KB body, against 84–1,600 ms and up to 790 KB for a built one.

**Honest limit.** At peak, a kitchen write commits every few seconds, so the generation changes before most tokens are reused. The gate mainly saves the quiet periods and the time between bursts, and it never makes a busy board slower. Below 200 cards, pagination does not change the build cost. The main remaining cost is building a large board in PHP (section 11).

---

## 6. Analytics daily summaries (Part E)

### 6.1 What was re-measured

The 6C.1A prototype (one serialised `CohortState` per send date, merged for a period, `fromStates()` for the figures) was run again with **today's calculation**. Since 6C.1A, that calculation gained the business-date basis, the eligibility rules of 6C.3/6C.4 and the routing of 6C.2F.

| | |
|---|---|
| Data | A new synthetic file: 400 days × 300 sends = 120,000 sends, 325,871 work items, with service, recovery, exception and coverage rows (6C.1 generator). Every bill got the date it opened as its business date |
| Where | A copy in the scratchpad (`p6d/summary/sumbench.php`, `sumdate.php`). The state table exists only in the copy and was dropped afterwards |
| Figures compared | Every figure `cohort()` returns: volume (V1–V10: sends, items, quantities, service quantities), times (T1–T12 distributions: acknowledgement, preparation, readiness, collection, service), quality (Q1–Q14: compliance, completion, matching, exceptions, recovery, coverage), checks (R1–R3). The window-level V2b/V2c are read live, as designed |
| How | `canon(live) === canon(from states)`, strictly, every key and value, for 1, 7, 30, 90, 180, 365 and 400 days, on the cohort and the business basis. As of 23 Dec 06:00 |

### 6.2 Results (SQLite, this PC)

| Period | Cohort basis: from states (median of 3) | Cohort live | Business basis: from states | Business live | Identical |
|---|---|---|---|---|---|
| 1 day | 4.5 ms, 1.2 MB | 59 ms | 7.2 ms | 65 ms | yes / yes |
| 7 days | 19 ms | 378 ms | 31 ms | 440 ms | yes / yes |
| 30 days | 68 ms | 1.6 s | 122 ms | 1.9 s | yes / yes |
| 90 days | 199 ms | 5.1 s | 379 ms | 5.7 s | yes / yes |
| 180 days | 469 ms | 10.5 s | 761 ms | 11.2 s | yes / yes |
| 365 days | 1.05 s, 15 MB | 20.5 s, 52 MB | 1.72 s, 74 MB | 22.7 s, 80 MB | yes / yes |
| 400 days | 1.16 s, 15 MB | 22.2 s, 56 MB | 1.91 s, 78 MB | 24.3 s, 84 MB | yes / yes |

**Exactness.** The states keep the full frequency maps (seconds → samples) of every duration, so each percentile of any range is computed from the merged distribution. **No daily percentile is stored or averaged.** All 14 comparisons are identical, including every T percentile.

**The business-basis read costs more.** Its window-level disclosure V2c (sends never placed on a business date) is read live, one row per send in the window: 215,740 rows and 78 MB at 400 days. A summary table should also keep that count per day, with the as-of moment it was computed for. It is derivable the same way.

| Cost | Measured |
|---|---|
| State size | about 82 KB a day as JSON (32.3 MB per 400 days per basis); table 32.6 MB per basis. Not volume-dependent in principle: frequency maps grow with distinct durations, not with sends |
| Build of 400 days in one pass | 22.6 s (cohort) and 23.5 s (business), **221 MB peak**: one pass holds every state. The real build must write **day by day** |
| Build of 30 days | 1.5 s, 41 MB |
| Rebuild of one day | 58–68 ms, 9 MB, 13–18 queries |
| Rebuild of two days | 106–130 ms, 15 MB |

### 6.3 Invalidation, measured

Each case starts from stored states, changes the data, compares with live, rebuilds only the touched days and compares again.

| Change | Stored states before rebuilding | Days rebuilt | After |
|---|---|---|---|
| A late service event (a return recorded now for an order 10 days ago) | **different**: R2, R3, Q13, V8 of that item | the send's cohort day (68 ms) | identical |
| A bill's business date moved by one day, both days inside the window | identical for the 30-day total (the bill stays in the window), but the two day states are wrong for any per-day view | the old and the new business day (106 ms) | identical |
| A bill's business date moved out of the window (first day → the day before) | **different**: Q1, Q2, Q11, Q13 and others still count the bill | the old and the new day (112 ms) | identical |
| A bill's business date removed (unknown) | **different**: still counted on its old day | the old day (58 ms) | identical |

**Corrections and late records.** A late collector record, a supervisor correction, a late service event or a recovery attempt changes the state of the day it belongs to. That is the cohort day of its send and, on the business basis, the business day of its bill.

**Historical routing.** Responsibility is recorded on each work item when it is created (6C.2F), so a routing change never rewrites stored days. Work items created later by a catch-up are late records: their send's day becomes stale.

### 6.4 Design, updated from 6C.1A section 8.2 (not built; needs a migration)

| Concern | Rule |
|---|---|
| Table | `kitchen_analytics_day_states`: basis (cohort or business), day, scope key (full scope only at first), calculation version, parameters hash (ack threshold, tolerance, day start), `as_of`, the state, V2b/V2c counts for the day, coverage of the day, `stale_since`, `built_at`. Unique (basis, day, scope, version, parameters) |
| What is stored | Closed days only. A day is closed at its settling point: the next day's start + 24 h, no open work for that day, collector coverage complete. Today and open days are always live |
| Marking stale | Any committed write that touches a day's facts sets `stale_since` on the cohort day of the send and on the old and new business day of the bill. That covers new or changed work items, service events, recovery attempts, exceptions, bill business-date history and late collector records. The marks are written by the services that write those rows, in the same transaction; the SQL listener alone cannot know a row's day. Reads of a stale day use the live calculation for that day only, then merge |
| Rebuild | On demand, by an authorised user, at first; a schedule is a separate decision. Day by day, ≤ 31 days per run (about 2 s, ≤ 41 MB), stale days first. Idempotent: delete + insert of the (basis, day, …) row in one transaction |
| Version and parameters | A new calculation version or other parameters never mix with stored rows: those periods are computed live, or rebuilt |
| Comparison | Every build compares the day's sends and items with a direct count. A weekly or on-demand check recomputes a random sample of stored days live and reports any difference (the same `canon` comparison as here). `merge(day states) == cohort(window)` stays a test |
| Where it is used | Ranges over 31 days (the dashboard's live limit) and long exports. A range of 90 days drops from 5.1 s to 0.2 s, 400 days from 22 s to 1.2 s, with identical figures |
| Recovery | The table holds only derivable data. Deleting it only makes reads slower; a rebuild of 400 days day by day is about 400 × 60 ms ≈ 25 s per basis |
| Storage | about 0.16 MB a day for both bases, full scope (section 8) |

**Recommendation (D4).** Build it when ranges over 31 days are needed: year-on-year views, 90-day trends or long exports. Until then, the 31-day live limit and the background export (Part C) cover every current screen and report, and no table is needed.

---

## 7. Index verification (Part F)

### 7.1 The pending migration

`2026_12_31_000002_add_kitchen_analytics_activity_indexes` adds four single-column indexes on `kitchen_work_items`: `acknowledged_at`, `prep_started_at`, `first_ready_at` and `ready_at`. They serve `KitchenMetrics::activity()` (A1–A4), which counts work items by each event's own timestamp, grouped by station. It runs on the Kitchen Reports overview when no filter is set.

### 7.2 SQLite (synthetic, 143,591 work items over 31 days, 1,650 sends a day; a copy, deleted afterwards)

| Window | With the indexes (median of 5) | Without |
|---|---|---|
| 1 day | 1.9 ms | 179–192 ms (`ready_at` 23 ms, partly served by `station_ready`) |
| 7 days | 24–28 ms | 184–194 ms (`ready_at` 54 ms) |
| 31 days | 115–119 ms | 186–214 ms |
| 90 days (whole file) | 118–127 ms | 198–224 ms |

**Query plans.** With the indexes: `SEARCH kitchen_work_items USING INDEX kitchen_work_items_acknowledged_at_index (acknowledged_at>? AND acknowledged_at<?)`. Without: `SCAN kitchen_work_items USING INDEX kitchen_work_items_station_ready_index`, a full scan.

| Cost | Measured |
|---|---|
| Insert, 20,000 work items, warm, three alternating runs | 519–588 ms with, 277–291 ms without: **+14 µs a row** |
| Update of `acknowledged_at` + `prep_started_at`, 20,000 rows | 113–136 ms with, 60–62 ms without: **+3 µs a row** |
| Storage | 16.0 MB for 143,591 rows: **112 bytes a row** (SQLite) |
| Collector effect | A cycle inserts at most a few hundred work items. At +14 µs each, that is under 5 ms a cycle |

**Recommendation.** Keep the migration as written. The benefit is large for short windows, which is the common case (today, yesterday, a week), and the write cost is negligible. Apply it only after the MariaDB benchmark below confirms the plans and the overhead.

### 7.3 MariaDB: not run, because it needs a separate database

The local account cannot create databases, and the concurrency database `gfs_kitchen_conc_disposable` must not be reset or reused. **Exact preparation requirements:**

1. **The database.** A database administrator creates `gfs_kitchen_index_bench` on the local MariaDB 10.5.6 server. Character set `utf8mb4`, collation `utf8mb4_unicode_ci` (as the application database).
2. **The account.** A dedicated account, `gfs_idx_bench`@`localhost`, with `ALL PRIVILEGES ON gfs_kitchen_index_bench.*` and nothing else: no global privileges and no access to `db_gfs_dashboard`, Quinos or the concurrency database.
3. **The credentials.** The administrator writes them to `storage/app/kitchen-index-bench/connection.json` (`host`, `port`, `database`, `username`, `password`; the folder is under the git-ignored `storage/app`). The benchmark reads that file and never prints it. No `.env` change.
4. **Disk.** About 3 GB free on the MariaDB data volume: 1,650/day × 31 days, plus 300/day × 400 days of synthetic data, plus the indexes.
5. **What the benchmark does, all inside that database:**
   - run the kitchen migrations except `000002`;
   - generate the synthetic data with the 6C.1 generator, adapted to MariaDB;
   - `ANALYZE TABLE`;
   - `EXPLAIN FORMAT=JSON` and `ANALYZE FORMAT=JSON` of A1–A4 for 1, 7, 31, 90 and 400 days;
   - create the four indexes (`ALTER TABLE … ADD INDEX`, timed);
   - repeat the reads;
   - insert and update 20,000 work items in a rolled-back transaction, with and without the indexes;
   - read `information_schema.TABLES` and `INNODB_SYS_TABLESTATS`;
   - time a simulated collector batch (250-row inserts).
6. **Afterwards.** The administrator drops the database and the account. The benchmark never drops anything outside it.

---

## 8. Storage and retention (Part G)

### 8.1 Measured (development MariaDB, read-only: 0 writes)

The development database holds 641 sends dated 15 Oct – 23 Dec 2026 (median 7 a day, busiest day 119). Collection started on 22 Dec, so these are real Quinos rows from a historical catch-up. Sizes are InnoDB data + index.

| Table | Rows | Size | Bytes a row | Rows a send |
|---|---|---|---|---|
| `kitchen_sales_line_snapshots` | 13,625 | 12.4 MB (**data 3.7 + indexes 8.7**) | 908 | 21.3 |
| `kitchen_activity_events` | 2,842 | 1.1 MB | 398 | 4.4 |
| `kitchen_bill_snapshots` | 1,657 | 0.98 MB | 593 | 2.6 |
| `user_page_logs` (all modules) | 3,088 (1,049 kitchen) | 0.93 MB | 302 | |
| `kitchen_work_items` | 964 | 0.77 MB | 799 | 1.5 (synthetic 2.7) |
| `kitchen_source_lines` | 948 | 0.64 MB | 674 | 1.5 |
| `kitchen_item_routing_snapshots` | 3,442 | 0.62 MB | 181 | configuration |
| `kitchen_line_links` | 1,082 | 0.43 MB | 393 | 1.7 |
| `kitchen_exception_*` (6 tables) | 1,441 | 0.85 MB | | |
| Every other kitchen table | ≤ 131 each | one or two 16 KB pages each | | |

The sales-line snapshot holds **every** line of a bill that has a kitchen send: drinks, modifiers, non-kitchen items. That is why it has 21 rows a send. It has seven secondary indexes, including one on `description` (a 255-character string), which is why its indexes are 2.4 times its data.

### 8.2 Projection

Method:

- Rows per send come from the development database where staff used the table there. Where the development database has too few rows (service, recovery), they come from the synthetic simulator.
- Bytes per row are measured on MariaDB where a table has 200 rows or more. Otherwise they are stated estimates.
- Days are assumed to run at the given volume all year, so these are upper bounds for each scenario.
- Collector runs are already kept for 30 days by the existing `model:prune` (`routes/console.php`), so that category is bounded.
- Full detail: `p6d/storage/projection.json`.

**Growth by category (MB a day):**

| Category | Tables | 300/day | 800/day | 1,650/day |
|---|---|---|---|---|
| Business evidence | source orders and lines, bill and sales-line snapshots and history, relations, line links, match groups | 7.5 | 20.1 | 41.4 |
| Operational progress | work items and events, service lines and events, activity events | 2.0 | 5.3 | 11.0 |
| Exceptions and recovery | `kitchen_exception*`, incident suggestions, `kitchen_recovery_*` | 0.4 | 1.0 | 2.1 |
| Audit | kitchen rows of `staff_audit_logs` and `user_page_logs`, setting, routing-rule and station events | 0.16 | 0.16 | 0.16 |
| Configuration snapshots | item, category, printer and terminal snapshots | 0.02 | 0.02 | 0.02 |
| Collector bookkeeping | runs (bounded at 30 days, about 17 MB), coverage periods, terminal clocks (bounded) | 0.01 | 0.01 | 0.01 |
| Daily summaries (design, section 6) | one state per basis and day, full scope (measured: about 82 KB each) | 0.16 | 0.16 | 0.16 |
| Temporary export files (design, section 4) | at most `max_storage_mb`, expiring after 24 h | bounded ≤ 500 MB | | |
| **Total** | | **10.3** | **26.8** | **54.9** |

**Database size over time (GB, all categories):**

| Volume | 30 d | 90 d | 180 d | 365 d | 400 d | 2 years | 3 years |
|---|---|---|---|---|---|---|---|
| 300 a day | 0.31 | 0.92 | 1.9 | 3.8 | 4.1 | 7.5 | 11.2 |
| 800 a day | 0.80 | 2.4 | 4.8 | 9.8 | 10.7 | 19.6 | 29.3 |
| 1,650 a day | 1.7 | 4.9 | 9.9 | 20.0 | 22.0 | 40.1 | 60.1 |

A realistic year mixes ordinary days with holiday peaks. At the development database's real rate (a median of 7 sends a day, 119 on the busiest), growth is far below the 300-a-day row. Production volume is unknown until gate G1.

### 8.3 Recommendations (nothing implemented; no automatic deletion)

| Category | Retention | Why |
|---|---|---|
| Business evidence | **Keep at least 400 days online**: the analytics range and a year-on-year comparison. After that, archive **by month**, never delete automatically | It is the evidence for investigations and disputes. Archival must keep the snapshots, links and history of a bill together |
| Operational progress | With the evidence (same archive unit) | Timings without their evidence cannot be reconciled |
| Exceptions and recovery | Keep online while open. Closed cases with the evidence of their bill | Supervisor decisions are audit |
| Audit | **Never deleted automatically.** Archive after 2 years only by decision | Audit |
| Configuration snapshots | Keep all (small: ~10 MB a year) | Historical routing depends on them |
| Collector bookkeeping | Existing 30-day prune of `kitchen_collector_runs` (unchanged). Coverage periods kept (they are evidence of what was observed) | |
| Daily summaries | Derivable: may be rebuilt or deleted at any time | Section 6 |
| Temporary export files | 24 h, deleted by the export cleanup (needs approval, section 4.7) | Copies |

**Archival design.** A future `kitchen:archive --month=YYYY-MM` (needs approval):

1. Export the month's evidence, progress and exception rows to a compressed SQL file with a manifest of row counts and sha1 hashes, like the existing kitchen backups.
2. Verify the file by restoring it into a scratch database.
3. Delete online rows only after a supervisor confirms.

Analytics would then report such a month as "archived", never as zero.

**Backups.**

- Add the kitchen tables to the existing nightly database backup. Measured on the 6D backup of the development database: the kitchen tables' SQL dump is 7.9 MB against 19.5 MB in InnoDB (a dump has no indexes), and gzip compresses it 6.4× to 1.2 MB. At 800 sends a day, the compressed nightly dump would grow by roughly 0.6 GB a year. Confirm on the first production backup.
- Exclude `storage/app/private/kitchen-exports`.
- Test a restore every quarter.

**Index review (Phase 7, not done here).** The `description` index on `kitchen_sales_line_snapshots` should be checked against the queries that use it (the investigation search). A prefix index or a removal could save about a third of the table's size. That needs a measured plan and an approved migration.

---

## 9. Peak simulation (Part H)

### 9.1 Setup

**Databases.** The simulator's own isolated SQLite databases (`KITCHEN_SIMULATION=1`: application and Quinos are SQLite files in `storage/app/kitchen-simulation`; the guard refuses anything else). All data is synthetic. Scratch harness: `p6d/peak/` (setup, worker, orchestrator).

**Stations and staff.** Five stations: HOT, BAR, PASTRY, plus GRILL and COLD added on synthetic printers 5 and 6. Synthetic accounts: 25 screen accounts by role, cooks, runners and a manager.

**Load.** Every load process runs the **full HTTP kernel** (sessions, middleware, permissions, rate limits, JSON) in its own PHP process, all on this PC.

| Process | What it does |
|---|---|
| Screens (1, 5, 10, 16, 25) | Each polls every **5 s** with the last token, like the page (`monitor.refresh_seconds` = 5). Mix of station, supervisor, Expo, collection and runner screens; with 25 screens: 15 station, 3 supervisor, 3 Expo, 2 collection, 2 runner |
| Staff | One action a second at random: acknowledge + start, ready, collect, serve. Concurrent with the screens |
| Collector | 6 new Quinos orders a minute and one collection cycle every 5 s |
| Supervisor | Every 20 s: an investigation search, a bill investigation, the Order Journey report and its export |

**Scales.** 100, 250, 500 and 1,000 active sends: 209–2,069 work items, at every status. Each configuration ran for 60 s. Extra runs:

- `quiet16`: 16 screens with no writes (the gate's best case);
- `shared25`: 25 screens on one account;
- `outage`: 150 s with the collector stopped from 30 to 90 s.

**What this is not.** It is not production capacity. The production server, MySQL 8 in Docker and the network were not measured. SQLite has one database-wide write lock, so MariaDB row locks and deadlocks are **not** observed here; they were verified separately in the 6B and 6C.2G MariaDB concurrency runs. All processes shared the 8-core / 16-thread desktop CPU, so latencies include contention between the load processes themselves.

### 9.2 Integrity

| Check, after every scale (`setup.php state`) | Result |
|---|---|
| Duplicate work items | **0** |
| Duplicate service lines | **0** |
| Missing lines (Quinos lines vs stored lines) | **0**: 200/200, 246/246, 480/480, 536/536, 948/948, 1,004/1,004, 1,032/1,032, 1,924/1,924, 1,981/1,981 |
| Unplaced lines | none |
| HTTP 5xx, PHP errors, SQLite busy errors | **0** in 4,277 screen polls, 1,408 staff actions, 270 collector cycles (plus 12 skipped during the outage) and 71 supervisor requests |
| 409 responses | 252 of 1,408 staff actions (10–28 % per run). They are **business refusals** by design: the random actor tried to collect or serve an item that was not releasable yet, or was already collected. Each one was refused with nothing written. None was a lost or duplicated action |
| 429 responses | 0, except `shared25`: 54 of 299 polls (18 %). 25 screens × 12 polls a minute = 300 > the per-account limit of 240 a minute (`kitchen.monitor.feed_per_minute`). This is the rate limit working as designed. **One account per screen, or at most 20 screens per account at 5 s** |

### 9.3 Latency of a screen poll (all screens, ms)

| Active sends | 1 screen p50/p95 | 5 | 10 | 16 | 25 screens p50/p95/p99 |
|---|---|---|---|---|---|
| 100 | 57/114 | 34/88 | 77/205 | 84/215 | 91 / 231 / 253 |
| 250 | 160/257 | 83/168 | 165/437 | 169/478 | 186 / 521 / 789 |
| 500 | 270/317 | 110/286 | 291/771 | 268/844 | 310 / 974 / 1,084 |
| 1,000 | 509/954 | 190/522 | 585/1,635 | 531/1,555 | 542 / 1,679 / 1,733 |

The 1-screen column is a single supervisor or station screen and has the fewest samples (12). It is shown for completeness, not as a trend.

**By role** (25 screens, p50/p95 of a built poll, payload, peak memory of the request):

| Active | Station | Supervisor | Expo | Collection | Runner |
|---|---|---|---|---|---|
| 100 | 43/107 ms, 51 KB, 7 MB | 219/299, 475 KB, 12 MB | 169/231, 299 KB, 12 MB | 188/247, 377 KB, 12 MB | 181/244, 161 KB, 12 MB |
| 250 | 103/229, 106 KB, 11 MB | 488/668, 691 KB, 21 MB | 378/587, 529 KB, 21 MB | 416/695, 748 KB, 21 MB | 385/457, 344 KB, 21 MB |
| 500 | 142/367, 196 KB, 14 MB | 825/1,006, 657 KB, 30 MB | 818/974, 542 KB, 35 MB | 816/1,043, 765 KB, 36 MB | 880/1,070, 446 KB, 35 MB |
| 1,000 | 201/601, 302 KB, 22 MB | 1,397/1,696, 637 KB, 47 MB | 1,541/1,639, 550 KB, 65 MB | 1,608/1,741, 788 KB, 65 MB | 1,610/1,694, 533 KB, 65 MB |

The station screen stays fast because it builds one station's work. The supervisor, Expo, collection and runner boards build every active order, even when only one page of 200 is sent.

### 9.4 The gate (Part D) under load

Busy worker-seconds a second counts **screen polls only**, so the busy and quiet runs compare like with like. CPU time was 97–100 % of it: the work is CPU-bound PHP.

| Active | Share of polls built (16 screens, busy / quiet) | Built poll p50 by role (busy run) | Gated poll p50 (quiet run) | Screen busy worker-seconds a second (busy / quiet) |
|---|---|---|---|---|
| 100 | 100 % / 29 % | 39–202 ms | **10–12 ms**, 0.5 KB | 0.34 / 0.17 |
| 250 | 100 % / 34 % | 96–461 ms | **11–27 ms** | 0.74 / 0.35 |
| 500 | 100 % / 50 % | 116–767 ms | **11–34 ms** | 1.25 / 0.72 |
| 1,000 | 100 % / 62 % | 220–1,549 ms | **11–18 ms** | 2.40 / 1.68 |

What the table shows:

- **Busy kitchen.** With a staff action every second and new orders every 10 s, the generation changes before any token is reused, so every poll is built. The gate adds no measurable cost there.
- **Quiet kitchen.** Polls are answered in 10–34 ms with a 0.5 KB body instead of up to 790 KB. That cuts the screens' server work by 30–53 %.
- **Why some quiet polls are still built.** The time-based deadlines (warning and overdue moments of pending work) and the 10 s reuse limit of Expo, collection and runner, which is every second poll at 5 s. With 439 pending items at 1,000 active, a warning moment passes every few seconds, so the supervisor board was rebuilt on every poll. That is the correct behaviour: time alone must update warnings.
- **Collector state in the quiet runs.** The quiet runs had no collector, so screens showed it as delayed after a minute. That is correct: the health check is computed fresh on every poll, gated or not.

### 9.5 Staff actions, supervisors and collector

| Active | Staff action p50/p95/p99 | Collector cycle p50/p95/max | Supervisor pages |
|---|---|---|---|
| 100 | 10–14 / 22–114 / 115–1,033 ms | 93–113 / 295–1,005 / 1,005 ms | investigation 60–143 ms; Order Journey today 137–159 ms |
| 250 | 14–16 / 34–157 / 602–1,176 ms | 170–214 / 300–1,068 ms | 64–239 ms; 166–323 ms |
| 500 | 18–23 / 36–264 / 478–1,359 ms | 293–400 / 623–1,796 ms | 71–122 ms; 216–249 ms; **export 246 ms** |
| 1,000 | 18–24 / 371–775 / 732–1,047 ms | 588–742 / 882–1,326 ms | 76–141 ms; 322–405 ms |

Staff actions stay fast at the median. Their P99 (about 1 s) is the wait behind SQLite's single writer while a collector cycle commits. On MariaDB, actions on different rows do not wait for each other; the 6B runs measured bounded lock waits of at most 2 s per attempt.

**Collector outage** (500 active, 16 screens, 150 s; collector stopped from 30 to 90 s):

- **Screens.** They kept working through the outage: 479 polls, all 200. The 117 polls taken during the outage showed the collector as delayed, Expo and service records became provisional, and live work was never cleared.
- **Catch-up.** The first two cycles after the outage caught up in **650 ms and 377 ms**.
- **Integrity.** Quinos lines 1,032 = stored lines 1,032, 0 duplicates, 0 missing. Staff actions during the outage: 148 (125 applied, 23 refused), with no errors.

### 9.6 Capacity view (5 PHP-FPM workers in production)

"Busy worker-seconds a second" is the sum of request times divided by the run time: how many PHP workers are busy on average. The first figure is screen polls only; the second, in brackets, adds staff actions, collector cycles and supervisor pages. In production the collector runs in the scheduler container, not in FPM.

| Active sends | 10 screens | 16 screens | 25 screens |
|---|---|---|---|
| 100 | 0.21 (0.28) | 0.34 (0.40) | 0.58 (0.64) |
| 250 | 0.46 (0.55) | 0.74 (0.83) | 1.28 (1.37) |
| 500 | 0.82 (0.95) | 1.25 (1.37) | 2.29 (2.45) |
| 1,000 | 1.66 (1.91) | 2.40 (2.64) | **4.00 (4.24)** |

How to read it:

- At 1,000 active sends and 25 screens, the kitchen screens alone keep **80 % of 5 workers** busy on average. At P95 the board builds of 1.6–1.9 s would queue behind each other, and other portal users would wait.
- At 500 active sends and 16 screens, it is 25 %; with 25 screens, 46 %.

These are this PC's timings. The production CPU is unknown, so the server must be measured (Phase 7).

---

## 10. Verification (Part I)

| Check | Result |
|---|---|
| Full suite (run alone) | **1,078 tests: 1,077 passed, 1 optional skip; 27,091 assertions; 358 s.** Baseline 1,061, plus 14 `FeedGateTest`, 1 threshold-memo exactness test (`AnalyticsAcceptanceTest`), 1 Observation Only test (`AnalyticsEligibilityTest`) and 1 streaming-export test (`KitchenReportExportTest`). The first run had 1 failure: `ServiceWorkflowTest::test_a_bounded_collection_list_never_hides_orders_silently` looked for the old `data.truncated` notice on the collection page, which the pager replaced. The test now asserts the pager, `page`/`pages`/`per_page`/`total`, and that page 2 lists the order page 1 does not. The second run passed |
| Simulator `kitchen:simulate verify` | **169 checks, 0 failed** (37.5 s). It regenerated the simulation databases after the peak runs |
| Analytics simulation profile | **57 checks, 0 failed** |
| Historical replay (real data, masked copy) | The 6C.4 sample script ran again with the 6D code on a copy of its masked database: the 12 reports for 23 Dec, the week, the business-date basis, a bill filter, the five bills and the restricted viewer. **All 21 workbooks are identical to the 6C.4 files cell by cell: 22,363 cells, same values, cell types and number formats, 0 differences.** Sheets, frozen panes, filters, print titles and orientation, refusals, 0 formulas, 0 "paper printed" claims and the Not observable and N/A counts are identical too. The name check compared a different list (7 names left on the already masked copy); the one match is the synthetic reviewer's own name in "Generated by" |
| Export reconciliation | 56 synthetic workbooks cell by cell (section 3.4), 6 in Excel, the 21 real-data replays above. **Every successful workbook reconciled; no partial file was ever offered** (refusal tests in `KitchenReportExportTest`) |
| Permission regression | In the suite: Monitor, Expo, Service, reports, exports and investigation permission tests unchanged and passing. The gate adds: a removed grant gives 403 on the next poll, and a token never crosses viewers, station scopes, permission sets, filters or pages (`FeedGateTest`). Replay refusals identical to 6C.4 |
| Peak integrity | 0 duplicate work items, 0 duplicate service lines, 0 missing lines at every scale and after the outage (section 9.2) |
| `npm run build` | Built: app CSS 157.6 KB, JS 113.7 KB. The developer's Vite server and `public/hot` were not touched; the screenshot server used the built assets through a scratch router |
| Responsive browser regression | Live screens on the simulation server with the 1,000-active peak data: Supervisor, HOT station, Expo, Pass collection and Runner at 390, 768, 1440 and 1920 px, light and dark: **40 screenshots, 0 page-level horizontal overflow, 0 script errors.** Pagers read "Cards 1–200 of 488 (page 1 of 3)", "Groups 1–200 of 843 (page 1 of 5)" and "Orders 1–200 of 544 (page 1 of 3)", with 44 px Previous/Next buttons. The runner shows "Showing the 60 longest waiting of 228…". The HOT station had one page, so no pager. At 390 and 768 px the station filter chips extend into their own horizontal scroller, as before 6D. `storage/app/kitchen-acceptance/phase6d/screenshots/` |
| Line endings | Every new and changed file is LF (byte check) |

**Development database afterwards** (read-only checks):

- the Gelato Bar description is the only 6D change;
- 0 export audit rows; no collection run since run 39; 964 work items;
- `2026_12_31_000002` still pending;
- **1 row for `kitchen.analytics.export`** (6C.4 recorded 0), for staff user #1, created at 20:40:11 on the database clock. Every permission of that account was rewritten in the same second, and the page log shows that account on Settings → Security (`/settings/security`, `127.0.0.1:8000`) at that time. It is a save through the portal's own Security Settings page. No 6D script wrote it: every 6D script runs on SQLite copies or the simulation files. The Security Settings save writes no `staff_audit_logs` row (existing behaviour). **For the reviewer to confirm it was intended.**

---

## 11. Bottlenecks and recommended production limits

### 11.1 Bottlenecks, in order

| # | Bottleneck | Evidence | Mitigation |
|---|---|---|---|
| 1 | **Whole-kitchen boards are built in PHP from every active order**: Supervisor, Expo, collection, runner. Pagination limits what is sent, not what is built | Built poll p50 about 0.2 s at 100 active, 0.4 s at 250, 0.8 s at 500 and 1.5 s at 1,000. Request memory 12 → 65 MB. CPU time is 97–100 % of wall time | Done: the gate removes rebuilds while nothing changes. **Phase 7 candidate:** build only the requested page (needs a design: readiness is derived across stations, and totals must stay exact) |
| 2 | **Payload size** of whole-kitchen boards | 450–790 KB a built poll; `docker/nginx/default.conf` has no `gzip` for JSON | Enable gzip for `application/json` in nginx (an infrastructure change, needs approval); JSON of this kind usually compresses several times (not measured here). A gated poll is 0.5 KB |
| 3 | **PHP-FPM workers** (5) | Screen demand averages 2.3 workers at 500 active and 25 screens, 4.0 at 1,000 | Limits below; more workers only after measuring the server (memory: 128 MB each) |
| 4 | **Export duration** at holiday and stress volume | 31 days: 10 s at 800/day, 12–22 s at 1,650/day, against `max_execution_time` 30 s | Background exports (D2) |
| 5 | Collector cycle grows with active work | p50 0.1 s at 100 active → 0.6–0.7 s at 1,000; p95 ≤ 1.8 s; catch-up after a 60 s outage 0.65 s | None needed: production runs a cycle a minute |
| 6 | Sales-line snapshot size | 58 % of storage growth; indexes 2.4× data | Index review (D6) |
| 7 | Long analytics ranges | Live 90 days 5 s, 400 days 22 s | 31-day live limit (existing); daily summaries when needed (D4) |

### 11.2 Recommended production limits (initial; confirm on the server in Phase 7)

| Limit | Value | Why |
|---|---|---|
| Kitchen screens at once | **≤ 16** to start, of which **≤ 6 whole-kitchen** (Supervisor, Expo, collection, runner) | Station screens are cheap (0.1–0.2 s a build at 500 active); whole-kitchen screens carry the cost |
| Accounts | **One account per screen**, or ≤ 20 screens per account at a 5 s refresh | 240 polls a minute per account (`feed_per_minute`); `shared25` lost 18 % of its polls |
| Refresh | 5 s (`monitor.refresh_seconds`). On a day with more than about 500 active sends, consider 10 s | Halves the whole-kitchen load. The setting applies to every screen |
| Active sends | Plan for **≤ 500 at once** with 5 workers; 500–1,000 only with a 10 s refresh or more workers after measurement | At 1,000 active and 25 screens, the screens alone keep about 80 % of 5 workers busy on this PC |
| Interactive exports | ≤ 31 days (existing), ≤ 60,000 rows a table (`max_rows`). At more than about 800 sends a day, keep the Order Journey to ≤ 14 days until background exports exist | About 10 s per 25,000 rows |
| Analytics ranges | ≤ 31 days live (existing) | Section 6 |
| Memory | 128 MB per request, unchanged | Every measured request ≤ 84 MB (exports at stress) and ≤ 65 MB (boards at 1,000 active) |

None of these limits is a production measurement. The production CPU, MySQL 8 in Docker and the network were not measured. The Phase 7 checklist repeats the peak simulation on the server.

---

## 12. Files

**New**

- `app/Services/Kitchen/Exports/XlsxStream.php`: streaming XLSX writer.
- `app/Services/Kitchen/Exports/RowSpool.php`: rows on disk.
- `app/Services/Kitchen/Exports/MappedRows.php`: typed row mapping for the writer.
- `app/Services/Kitchen/Support/FeedChanges.php`: the change generation.
- `app/Services/Kitchen/Support/FeedGate.php`: tokens, scope and reuse.
- `tests/Feature/Kitchen/FeedGateTest.php` (14 tests).
- `docs/kitchen-operations/phase6d-implementation.md` (this document).

**Changed**

- `KitchenWorkbook.php` and `WorkbookTooLarge.php`: streaming, row-volume safety.
- `ReportWorkbook.php`, `ReportRequest.php` (export flag), `KitchenReports.php` (row store, spooled pages, timing projections).
- `ReportExportController.php`.
- `AckThresholds.php` (segment memo), `CohortState.php` (`timing()` projection), `KitchenMetrics.php` (group state factory).
- `OrderJourney.php` (Observation Only labels).
- `MonitorFeed.php` (deadline, pagination), `ExpoFeed.php`, `ServiceFeed.php` (pagination, totals).
- `MonitorController.php`, `ExpoController.php`, `ServiceController.php` (the gate).
- `KitchenServiceProvider.php` (listeners).
- `config/kitchen.php`: `exports.max_rows` 60,000, `monitor.feed_reuse_seconds` 30, `expo.feed_reuse_seconds` 10.
- `resources/js/pages/kitchen-monitor.js`, `kitchen-expo.js`, `kitchen-service.js` (page state, token).
- `monitor/_board`, `expo/_board`, `service/_collection` and `service/runner` views (pager and notices).
- Tests: `KitchenReportExportTest`, `KitchenReportsTest`, `AnalyticsAcceptanceTest`, `AnalyticsEligibilityTest`, `ServiceWorkflowTest` (the bounded-list test now asserts the pager and page 2).
- Documentation: `roadmap.md`, `testing.md`.

**Development database:** `kitchen_stations` #6 description (Part A) and its station event and audit row.

**Scratch evidence** (session scratchpad `p6d/`):

- `bench/`: generator, profile, export bench, reconcile, matrices.
- `index/`: SQLite index bench.
- `storage/`: `measure.php`, `projection.py`, JSON.
- `summary/`: `sumbench.php`.
- `peak/`: setup, worker, orchestrator, results.

---

## 13. Decisions that need approval

None of these was acted on in this phase.

| # | Decision | Recommendation | Needs |
|---|---|---|---|
| D1 | Apply `2026_12_31_000002` (four work-item indexes) | Yes, after the MariaDB benchmark (section 7.3) | An approved isolated MariaDB database, prepared as in 7.3; then `--path` apply after a verified backup |
| D2 | Build background exports (section 4) | Yes, before Kitchen Reports are used at holiday volume. At 1,650/day five reports take 14–22 s interactively | One migration (`kitchen_export_requests`), about 5.5 days |
| D3 | Export-file cleanup (24 h expiry, `.part` removal) | Yes, with D2. These files are copies, not evidence | Approval of an automatic file deletion |
| D4 | Daily summaries table (section 6) | Build it when ranges over 31 days are needed (90 days 5.1 → 0.2 s, 400 days 22 → 1.2 s, identical figures); not needed for the current 31-day screens | One migration, a build command; the schedule is a separate decision |
| D5 | Retention and archival (section 8.3) | Keep everything online for at least 400 days. Archive by month only after a decision; never delete evidence or audit automatically | A business decision on the period; an archive command reviewed separately |
| D6 | Sales-line snapshot `description` index | Measure on production-like data; a prefix index or removal could save about a third of the table | Measured plans and a migration |
| D7 | Production limits (section 11) | Apply the listed screen and export limits in the Phase 7 rollout plan | Operations sign-off |
| D8 | Gate reuse limits (`feed_reuse_seconds` 30/10) | Keep as default; shorten only if a missed-signal path is found | None (configuration) |

---

## 14. Phase 7 production-readiness checklist

Phase 7 has **not** started. Each item needs evidence from the production server or the Docker host, which was out of scope here.

**Gates and access**

- [ ] G1 read-only production checks (P1–P11, [production-verification.md](production-verification.md)) run outside 08:30–18:00 WIB, results recorded
- [ ] G2 configuration decision signed off (stations, printers, Gelato rules, the 72 pending routing decisions)
- [ ] G3 operator test on a non-production printer
- [ ] The Phase 2.3 host checklist run on the Docker server (Docker checks are still unverified) and the exposed database password rotated; no production work before that

**Database**

- [ ] Every kitchen migration applied in order on a production backup restore first, then on production, after a verified backup
- [ ] D1: indexes benchmarked on MariaDB (section 7.3) and applied, or removed from the plan
- [ ] Storage headroom on the MySQL volume for 400 days at the expected volume (section 8.2: 4.1–10.7 GB at 300–800 sends a day) plus backups
- [ ] Nightly backup includes the kitchen tables; a restore has been tested
- [ ] Retention decision (D5) recorded; no pruning beyond the existing 30-day collector-run prune

**Capacity**

- [ ] `docker stats` measured for a week on the server: app, scheduler and MySQL against their 2 GB / 1 GB / 2 GB caps
- [ ] The peak simulation (section 9) repeated on the Docker host against a disposable MySQL database: P95 of every screen, actions and the collector cycle at the expected screen count
- [ ] `pm.max_children` sized against the measured busy worker-seconds (section 11); the screen count limited accordingly
- [ ] Kitchen Reports export limits confirmed: interactive up to the limits in section 11; D2 built if holiday volume is expected

**Operation**

- [ ] Collector enabled with `KITCHEN_ALLOW_PRODUCTION_SOURCE=true` only after G1–G3
- [ ] Collector-outage drill: stop for 10 minutes during a quiet period, confirm provisional flags, catch-up, no duplicates, no missing lines
- [ ] Screens: one supervisor and one station screen in a pilot, then stations one at a time
- [ ] Permissions granted by the manager, per person, with station scope checked; `kitchen.analytics.export` granted only to named managers
- [ ] Rollback rehearsed: flags off, screens removed, paper unchanged throughout
- [ ] Deployment through `deploy-update.ps1` (OPcache, caches, maintenance mode)
