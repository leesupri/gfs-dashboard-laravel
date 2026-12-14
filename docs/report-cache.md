# Smart Report Cache

Status: **Phase 2** (concurrency protection, resource limits, management console, health monitoring). Six reports are cached: Dashboard, Summary Sales, and the four Daily Reports (Daily Category, Daily Hour Sales, Daily Item Count, Activity Logs). Every other report behaves exactly as before.

The cache stores the *calculated data* of a report: the arrays the controller passes to the view. It never stores rendered HTML, and it does not touch exports or print. Entries, locks and run history live in the **application database** (`db_gfs_dashboard`). Nothing is ever written to the Quinos database, which remains read-only.

---

## 1. Report inventory and classification

### 1.1 Performance

Measured on 8 Dec 2026 through the `reports_mysql` connection of the **development PC**, which points at a local loopback **copy** of `db_gundaling` (MariaDB 10.5.6 on 127.0.0.1), **not** the production Quinos server (reported by staff as MySQL 5.0; not verified from the development PC). Production timings will differ. The app DB was replaced by in-memory SQLite. "Day" means 2026-10-31 and "month" means October 2026. The times are full HTTP render times. **Quinos q** is the number of queries sent to Quinos per page.

| Route | Day | Month | Quinos q |
|---|---:|---:|---:|
| `summarySales.index` | 5.8 s | 5.9 s | 29 |
| `reports.activityLog` | 4.5 s | 4.5 s | 3 |
| `sales.index` | 1.1 s | 1.6 s | 4 |
| `dashboard` | 1.0 s | 1.1 s | 8 |
| `reports.orderBoard` | 0.66 s | 0.78 s | 3 |
| `reports.physicalStockCountSummary` | 0.09 s | 0.58 s | 2 |
| `reports.consumptionDetailInvoice` | 0.11 s | 0.44 s | 1 |
| `reports.salesForecast` | 0.35 s | 0.37 s | 3 |
| `reports.consumptionWarehouse` | 0.10 s | 0.24 s | 1 |
| `reports.recipe` / `reports.recipe-board` | 0.23 s / 0.17 s | same | 1 / 8 |
| `reports.dailyHour`, `dailyCategory`, `dailyItemCount` | ≤0.17 s | ≤0.22 s | 1–2 |
| `itemSales.index`, `noSales.index`, `reports.noSalesReceiptDetail` | ≤0.16 s | ≤0.16 s | 1–3 |
| `reports.void`, `voidCheck`, `voidCheckDetail`, `voidPayment`, `preOrderVoid` | ≤0.11 s | ≤0.12 s | 1 |
| `reports.purchaseSummary`, `purchaseDetail`, `purchaseDetailPartner`, `transferDetail`, `wasteSummary`, `productionSummary`, `productionCard.index`, `marketList`, `cashierShift`, `openingDay` | ≤0.09 s | ≤0.09 s | 1–3 |

Quinos was much slower on the morning of the Phase 2 checks: Dashboard 14.4 s cold, Summary Sales 28.6 s cold. Compare timings only within one run.

**v1.1.2 (14 Dec 2026):** Summary Sales and Sales were rewritten for speed. Summary Sales now takes 0.07 s (1 day) to 0.7 s (90 days) when not cached; Sales takes 0.01–0.12 s. The Summary Sales figures are unchanged on the local copy, Payment and Cashier included, so the cache registration (`calc_version`, keys, freshness, warming off) is unchanged. The Sales payment corrections (paid total, Diff, payment cards) do not involve the cache, because Sales is not cached. If production check 7.7 in [report-performance.md](report-performance.md) finds voided payments that still carry a payment method, refresh the affected Summary Sales periods in Report Cache. Do not clear the cache. Measurements and production checks: [report-performance.md](report-performance.md).

**v1.1.3 (14 Dec 2026):** the Dashboard now reads the base tables instead of the order and payment views (8 queries → 6). Uncached, it takes 0.03 s (1 day) to 0.27 s (90 days) and 1.8 s for a year, against 14–16 s before; a cached view takes 0.014 s. The figures are identical on the local copy. The cached data gained one key (`topRevenue`, the Revenue view of Top Selling Products), so the Dashboard's `calc_version` went from 1 to 2: a targeted invalidation of Dashboard entries only. Each period is calculated once more on its first visit, version-1 entries expire and are pruned as usual, and nothing is cleared. Freshness and warming (off) are unchanged. Details: [report-performance.md](report-performance.md), section 9.

**v1.1.4:** Top Selling Products leaves out modifiers and counts items sold by weight in 250 g packs, so the Dashboard's `calc_version` went from 2 to 3. Like the v1.1.3 change, this is targeted: only Dashboard entries get new keys and are calculated again on their first visit, and nothing is cleared. Sales / Day and the trading-hours window of Hourly Sales are derived from the cached figures on each request and are not part of the cached data. Details: [report-performance.md](report-performance.md), section 10.

### 1.2 Access frequency

Source: the app's own page log (`user_page_logs`), read with a read-only, aggregate-only query (counts per route; no names or URLs).

**The local database is not representative.** It holds one staff account, and all its visits are in the last 7 days: that is development and testing traffic. Locally the most visited routes were `reports.void` (79), `settings.reportSchedule` (53), `sales.index` (44), `summarySales.index` (44) and `dashboard` (29).

Run this on production before changing what is cached. It is read-only and returns counts only:

```sql
SET SESSION TRANSACTION READ ONLY;   -- accepted by MariaDB 10.5; drop this line if the server rejects it
SELECT route_name,
       SUM(created_at >= NOW() - INTERVAL 30 DAY) AS visits_30d,
       SUM(created_at >= NOW() - INTERVAL 7 DAY)  AS visits_7d,
       COUNT(DISTINCT staff_user_id)              AS staff
FROM user_page_logs
WHERE method = 'GET' AND route_name IS NOT NULL AND created_at >= NOW() - INTERVAL 30 DAY
GROUP BY route_name ORDER BY visits_30d DESC;
```

### 1.3 Classification

Criteria:
* **Perf**: the time measured above.
* **Freq**: access frequency. Locally Dashboard and Summary Sales are high, but see 1.2.
* **Complexity**: query complexity.
* **Fresh**: how current the figures must be.
* **Perm**: the route permission, which runs before the controller on every request, cached or not.
* **Decision**: whether the report is suitable for caching.

| Route | Perf | Complexity | Fresh | Perm | Decision |
|---|---|---|---|---|---|
| `summarySales.index` | heavy | 29 queries; `voidPayments` alone about 2.8 s | minutes | `summarySales.index` | **Cached**, heavy, on visit; scheduled warming off |
| `reports.activityLog` | heavy | 3 queries on `tbl_activity_logs`; paginated, free-text search | audit trail: near-live | `reports.activityLog` | **Cached**, heavy, on demand, 2 min fresh / 5 min stale (see 1.5) |
| `dashboard` | medium | 6 aggregate queries (8 before v1.1.3) | minutes | `dashboard` | **Cached**, light, the most visited; warming every 10 min when switched on |
| `reports.dailyHour`, `dailyCategory`, `dailyItemCount` | fast | 1–2 queries | minutes | own route | **Cached**, light, on demand. Requested; saves repeated Quinos queries, not visible time |
| `sales.index` | medium | 4 queries; filters, pagination, drill-down | high: staff look up invoices just rung up | `sales.index` | **Future candidate**, not cached (see 1.4) |
| `reports.orderBoard` | fast | 3 queries | **live**: operational board | own route | **Live** |
| Void reports | fast | 1 query | high: checked right after a void | own route | **Live** |
| All other report pages (table in 1.1, from `physicalStockCountSummary` down) | fast (<0.6 s) | 1–8 queries | varies | own route | **Live**: caching gains little and each registration adds risk |
| All `*.export`, `print.*`, email reports | — | — | must equal the current figures | own route | **Never cached** |
| Settings, staff, security, stock counts, tickets, page log, report schedule, cost alert | — | — | — | own route | **Never cached**: not report calculations, or they write |

A newly registered report keeps `warm.enabled: false` until its cached output has been compared with the live output on real data (section 7). It can then be switched on in **Report Policies**.

### 1.4 `sales.index`: future candidate, not cached

* **For:** medium cost (1.1–1.6 s), frequently visited locally.
* **Against:**
  * It is an invoice lookup, so staff expect an invoice they have just rung up to appear at once. A 5–10 min fresh window would hide it.
  * Its filters and pagination make many distinct keys with few repeat hits.
  * It links to `sales.show` and receipts, which must stay live.
* **What to do instead:** profile its 4 queries first. If caching is still wanted, cache only past-date ranges (the `history` window), never ranges that include today.
* **v1.1.2:** profiled and fixed without caching (see [report-performance.md](report-performance.md)): the payment summary was built for the whole sales history on every query. It is still not cached.

### 1.5 Activity Log: scope and freshness review

* **Scope:** the data is Quinos' own activity log (`tbl_activity_logs`). It is the same for every viewer; nothing is filtered by who is looking. So `scope: global` is correct: access is controlled by the `reports.activityLog` route permission, which is checked on every request before the cache is read.
* **Freshness:** it is used to investigate events that have just happened, such as a void. Phase 2 therefore shortens the window for ranges that include today from 5 min fresh / 15 min stale to **2 min fresh / 5 min stale**. The page's status line always shows the age of the data. Staff with `settings.reportCache` can press Refresh.
* **Cost:** a cold page costs 4–4.6 s.

### 1.6 Summary Sales: SQL optimisation (future task, not done)

`voidPayments` takes about 2.8 s of the 5.8 s baseline, and `sectionRevenue` about 0.5 s. Optimising the `voidPayments` query would speed up every Summary Sales visit, including exports and the emailed report. It is a separate change to report logic and is **not** part of this work.

---

## 2. How it works

```
Controller → ReportCacheManager::fetch(report, filters, staffId)
              │
              ├─ cache off / report not registered or disabled → calculate live (the old behaviour)
              ├─ entry fresh       → return it (no Quinos queries)
              ├─ entry stale       → return it marked "stale", refresh after the response is sent
              ├─ entry missing / past max_stale
              │                    → per-key lock → calculate once → store (within limits) → return
              ├─ same entry already being calculated elsewhere (Phase 2.1, section 2.1)
              │                    → a fresh result if it appeared; else the previous result if within
              │                      max_stale; else wait briefly for it; else a "being prepared" page
              └─ store unreachable → calculate live (the page still works)
```

* **Registry** (`config/report_cache.php`, then any overrides from the Report Policies tab, then `ReportCacheRegistry`). Only reports listed there are cached. Each names a *source* class implementing `App\Services\Reports\Contracts\CacheableReport`, which must call the same calculation code as the page.
* **Keys** (`ReportCacheKey`):

  ```
  gfs:report:v{schema}:{report}:c{calc_version}:{sha256(report, calc, schema, scope, timezone, normalised filters)}
  ```

  Raw filter values never appear in a key. Each entry has companion records with the same key plus a suffix:
  * `:meta`: report, filters, size, calculation time, computed at;
  * `:fail`: the last refresh failure;
  * `:running`: an in-flight marker;
  * `:lock`: the calculation lock;
  * `:cooldown`: the manual-refresh cooldown.
* **Scope.** `global` is safe for these reports because the route permission and the "restrict today" rule run *before* the controller on every request. A report whose figures differ per staff member must use `scope: staff`.
* **Freshness windows.** A range that includes today uses `current`:

  | Report | Fresh | Stale up to |
  |---|---|---|
  | Dashboard | 10 min | 30 min |
  | Summary Sales | 15 min | 45 min |
  | Daily Category, Daily Hour, Daily Item Count | 5 min | 15 min |
  | Activity Log | 2 min | 5 min |

  A range entirely in the past uses `history`: 6 h fresh, 24 h stale. All of these can be changed per report in **Report Policies** (section 4b), within the bounds of `ReportCachePolicy`.
* **Stale refresh** uses Laravel's `defer()`: the response is sent first, then the PHP-FPM worker recalculates. No queue worker is needed (`QUEUE_CONNECTION=sync`).
* **Failures.** A failed refresh keeps the previous result, shown with a "Refresh failed" notice until it passes `max_stale`. Run history stores only "Database error {code}" or the exception class: never SQL, bindings or report contents.

### 2.1 Concurrency (Phase 2, extended in 2.1)

There are five entry points. All of them go through `ReportCacheManager::computeLocked()`:

| Entry point | Trigger | Waits? | Needs background slots? | Adaptive checks? |
|---|---|---|---|---|
| Cold page visit | `request` | yes, up to `lock_wait_seconds` for the same entry | no background slot. Heavy/critical reports need one of `foreground_heavy_slots` (Phase 2.2): the visitor waits up to `foreground_wait_seconds`, then gets "busy, retry" | no |
| Stale refresh after the response | `stale-refresh` | no | **global + weight** | cooldown, slow source, critical |
| Manual Refresh button | `manual` | yes, for the same entry | **global + weight** | critical only |
| Scheduled warming | `schedule` | no | **global + weight** | cooldown, slow source, critical |
| `reports:warm-cache` by hand, with or without `--force` | `console` | no | **global + weight** | processing windows (`--allow-peak` audited) |

Layers, all in the app DB so they hold across the `gfs_app` and `gfs_scheduler` containers:

1. **Per-entry lock** (`{key}:lock`, lease `lock_seconds`). It stops two calculations of the same entry.
2. **In-flight marker** (`{key}:running`). It records the Quinos connection id (`CONNECTION_ID()`), the Quinos server start time (now − `SHOW STATUS LIKE 'Uptime'`), host, pid and start time.

   A lock lease can run out while a query is still running: the app never cancels queries (no `KILL`; the read-only account has no such privilege and none is requested). **An expired lock is therefore never taken as proof that the query stopped.** The marker's liveness (`ReportCacheGate::state()`) is one of:

   | State | When | Background work | Page visit |
   |---|---|---|---|
   | `running` | Quinos lists the connection (`SHOW PROCESSLIST`, this account's own connections) | skipped | previous result if within `max_stale`, else bounded wait, else "being prepared" |
   | `uncertain` | the process list cannot be read, or the marker has no connection id | **skipped (fails closed)** until the record expires (4 × `max_query_seconds`) | as `running` while younger than `max_query_seconds`; after that it calculates live **without storing** |
   | `ended` | Quinos answered and the connection is gone, or the Quinos server restarted since the marker was written (start time moved by > 120 s) | marker removed, work continues | marker removed, calculates normally |

   * **Reused connection ids.** An id that Quinos lists is always treated as running, even if it might have been reused by another session: this can only delay work, never duplicate it. After a server restart every old id is `ended` regardless of reuse, because the start time changed.
   * **Reconnects.** If Laravel re-establishes the Quinos connection while this process owns a marker or slot (it retries a query after a lost connection), a `ConnectionEstablished` listener (`AppServiceProvider`) rewrites the records with the new connection id, so the retried query is not mistaken for a finished one.
   * **The process list is cached for 5 s** per process, so a health page or a burst of checks sends at most one `SHOW PROCESSLIST` per 5 s.
3. **Background slots.** Background work needs **two** slots:
   * one of `background_global_slots` (`gfs:report:slot:global:N`, **default 1**: one background calculation at a time in the whole installation, whatever its weight or trigger);
   * one slot of its effective weight: heavy has one (`gfs:report:slot:heavy`), light has `background_light_slots` (default 2, effectively bounded by the global limit).

   No free slot means the work is **skipped and logged**, never queued, so nothing piles up on Quinos. Each slot's holder record stores the lock owner token and the Quinos connection:
   * a slot whose holder is verifiably `ended` (a crashed process) is reclaimed at once. The reclaim is a conditional `DELETE … WHERE key = ? AND owner = ?`, so two processes can never both take it over;
   * a slot whose lease expired while its holder is `running` or `uncertain` stays busy.
4. **Warming-run lock** (`gfs:report:warm:global`, lease `warm_lock_seconds`). It allows one warming run at a time.

**"Being prepared" page.** When a visitor asks for figures that another process is calculating and no earlier result within `max_stale` exists, the visit first polls for the result for up to `lock_wait_seconds` (every 0.5 s). If the result appears it is shown at once. Otherwise the visitor gets `ReportBeingPreparedException`: HTTP 503 with `Retry-After` (5–30 s, from the report's typical time), a short page that reloads itself, and JSON for `Accept: application/json`. The page contains no figures, parameters or error details. Data older than `max_stale` is never shown.

Repeated skips of one entry (stale refresh, or visitors waiting on a preparation) are logged at most once a minute.

### 2.2 `--force` and processing windows

* `--force` skips **only** the "still fresh / not due yet" check. Processing windows, the per-entry lock, background slots, the in-flight check, payload and budget limits, and the report's approved classification all still apply.
* Processing windows now apply to **every** warming run, scheduled or by hand.
* **The only operating-hour override** is `reports:warm-cache --report=<key> --allow-peak`:
  * it covers exactly one report;
  * it is refused together with `--scheduled`, so the scheduler can never use it;
  * it needs shell access to the app container;
  * each use writes a `report_cache.peak_override` row to the staff audit log (no staff actor, because it is a console action) and a log notice.

### 2.3 Resource limits (Phase 2)

Configured in `config/report_cache.php` → `limits`. Every value is clamped by `ReportCacheLimits` to the bounds below, so a typo cannot remove a limit. The Configuration tab shows the effective values.

| Limit | Default | Bounds | Meaning |
|---|---:|---|---|
| `max_payload_kb` | 1024 (1 MB) | 64–4096 | larger results are shown but not stored |
| `max_entries` | 200 | 10–1000 | per report; the oldest entry of that report is evicted when a new one is stored |
| `budget_mb` | 128 | 16–1024 | all reports together; the oldest entries overall are evicted to make room |
| `lock_seconds` | 300 | 60–1800 | lease of the per-entry lock |
| `lock_wait_seconds` | 30 | 1–60 | how long a visitor waits for a calculation already running |
| `warm_lock_seconds` | 3600 | 300–7200 | lease of the warming-run lock |
| `max_query_seconds` | 1800 | 300–7200 | slot lease; a visitor stops waiting for an *unconfirmed* in-flight record older than this; background work waits 4 × this for it |
| `background_global_slots` | 1 | 1–4 | background calculations at once in the whole installation (Phase 2.1) |
| `background_light_slots` | 2 | 1–4 | light background calculations at once (heavy: always 1) |
| `budget_lock_wait` | 5 s | 1–30 | how long a write waits for the budget check |
| `manual_cooldown` | 60 s | 10–3600 | between manual refreshes of one entry |
| `stats_retention_days` | 14 | 1–90 | hit / miss counters |
| `run_retention_days` | 30 | 7–90 | execution history |
| `heartbeat_max_age` | 1800 s | 600–7200 | scheduler heartbeat older than this is "expired" (Phase 2.1) |

How the budget is enforced (`ReportCacheBudget`):
* Accounting uses the small `:meta` record of each entry, never the stored values.
* The check and the write happen under one short lock (`gfs:report:budget`), so two containers writing at once cannot both pass the check and overshoot.
* If the lock cannot be taken within `budget_lock_wait`, the result is shown but not stored (run status `skipped`, "Budget check busy").
* A single result larger than the whole budget gets the run status `over-budget`.
* **Legacy entries (Phase 2.1).** Entries written before Phase 2, or whose meta record was lost, have no `:meta`. `ReportCacheBudget::reconcile()` (run by the nightly prune and the "Prune now" button) adopts them: it writes a meta record marked `legacy` with the stored size (`LENGTH(value)`; the payload is never read) and the row's own expiry, then enforces the budget. Their calculation time is unknown, so they are evicted **first**. Until the next prune they are shown as "not yet counted".

What is reported as storage (`ReportCacheBudget::storage()`, System Health, JSON):

| Figure | Source |
|---|---|
| Cached results counted in the budget | Σ `bytes` of `:meta` records (serialized size of each stored value) |
| Older results adopted into the budget | the same, for `legacy` meta records |
| Older results not yet counted | live data rows without `:meta`: count and `LENGTH(value)` |
| Bookkeeping records | `LENGTH(value)` of every other report-cache row (meta, failure notes, markers, counters, health keys) |
| `report_cache` table on disk | `DATA_LENGTH + INDEX_LENGTH` from `information_schema.TABLES` on the **app** DB (MySQL/MariaDB only; "not measurable" elsewhere; InnoDB figures are approximate) |

These are sizes of the report cache table only. They are **not** the RAM or disk usage of the server, and the app does not know those. With the defaults, the budgeted payload is at most 128 MB of app-DB rows, plus bookkeeping. Docker memory limits were not changed. Redis is not required.

### 2.4 Adaptive protection (Phase 2.1)

`ReportCacheAdaptive` protects Quinos from **background** work using the cache's own execution history. It never changes a calculation, never makes a report lighter than configured, and never blocks a visitor's page. Settings: `config/report_cache.php` → `adaptive` (switch: `REPORT_CACHE_ADAPTIVE`), clamped by `ReportCacheLimits::adaptive()`, shown on the Configuration tab.

* **Classification.** The typical time is the **median** of the report's most recent measured calculations (`samples` = 10, within `window_hours` = 72; statuses success, too-large and over-budget). With fewer than `min_samples` (3) the configured class is used. One isolated slow run therefore changes nothing.

  | Class | Typical time | Background behaviour |
  |---|---|---|
  | light | < 1 s (`moderate_ms`) | light slot, light windows |
  | moderate | 1–5 s | heavy slot, heavy windows |
  | heavy | 5–30 s (`heavy_ms`–`critical_ms`) | heavy slot, heavy windows |
  | critical | ≥ 30 s | as heavy, and **no** background calculation (stale refresh, schedule, manual) while heavy reports may not warm (operating hours); console only with `--allow-peak` |

  Effective = the stricter of configured and measured. Overview, Report Policies and System Health show both, e.g. "light → ● heavy (measured)". Classes are recalculated per process from the history; when a report gets faster again it returns to its configured class once its slow runs leave the sample.
* **Failure cooldown.** After `failure_threshold` (3) consecutive failed calculations of a report, scheduled warming and stale refreshes of it pause for `failure_cooldown` (30 min) after the last failure. A manual refresh may still try; one success ends the streak.
* **Slow source.** A "slow sign" is either three warming pings (`SELECT 1`, one per warming run) in a row of ≥ `slow_ping_ms` (1 s), or 3 of the last 5 calculations in the past 30 min taking ≥ `slow_factor` (3) × their report's typical time and ≥ 1 s. Then:
  * **slow** for `slow_hold` (15 min) after the last sign: scheduled warming is skipped as a whole (one row: "warming paused automatically"); stale refreshes of non-light reports are skipped;
  * **recovering** for `recovery_seconds` (30 min) after that: scheduled warming resumes with light reports only, **one per run**;
  * then normal. Signs are dated when they happened and never re-dated, so the state always returns to normal by itself.
* **What it does not know.** Host RAM, CPU or Docker resource use are not measured or claimed; the only inputs are calculation times and `SELECT 1` round trips. A ping in a new scheduler process includes connection set-up (a few ms on the measured network).

### 2.5 Database compatibility (Phase 2.1)

**Correction (Phase 2.2).** The Phase 2.1 figures were taken through the `reports_mysql` connection of the **development PC**, which points at a loopback (127.0.0.1) **copy** of `db_gundaling`: `SELECT VERSION()` = `10.5.6-MariaDB`, `@@read_only` = 0, and the account has only `GRANT SELECT ON db_gundaling.*`. That is **not** the production Quinos server, which staff report as **MySQL 5.0**. That report was not verified from the development PC. The earlier sentence here saying the MySQL 5.0 notes were wrong was itself wrong.

For production:

* **Check the real server.** On the Docker host, `docker compose exec -T gfs_app php artisan reports:cache-preflight --check-grants` shows its version and privileges. System Health shows the version too.
* **A real 5.0 contradicts the configuration.** `config/database.php` sets `charset utf8mb4` and `strict` for `reports_mysql`, and MySQL 5.0 has no `utf8mb4` (added in 5.5.3). A real 5.0 server would therefore refuse the connection. Reports load in production today, so either the server is newer than 5.0, or the production connection is configured differently. Verify this before changing anything. Phase 2.2 did **not** change the connection settings. Legacy SQL and latin1 data must stay supported.
* **The cache's own statements are compatible.** Every statement the cache sends (table below) is valid on MySQL 5.0 and later and on MariaDB.

Statements the cache sends to Quinos, all valid on MariaDB 10.x and on MySQL 5.0 and later:

| Statement | Used by | When |
|---|---|---|
| report `SELECT`s | the report services (unchanged) | calculations |
| `SELECT 1` | `ReportQueryProbe::ping` | System Health, JSON, once per warming run |
| `SELECT VERSION()` | `ReportQueryProbe::version` | System Health / JSON, at most once an hour |
| `SELECT CONNECTION_ID()` | markers, slot holders | before each calculation |
| `SHOW PROCESSLIST` | liveness of markers / slots; background admission (Phase 2.2) | while a marker or slot holder exists, and before each background calculation; cached 5 s per process |
| `SHOW GRANTS FOR CURRENT_USER()` | `reports:cache-preflight --check-grants` | only when an operator asks for it |
| `SHOW VARIABLES LIKE 'character_set_%'` / `'collation_%'`, `SELECT … FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()` | `ReportQueryProbe::charsets` (Phase 2.3) | `reports:cache-preflight` only |
| `SHOW STATUS LIKE 'Uptime'` | server restart detection | with markers; cached per process |
| `SELECT … FROM tbl_daily_procedures` (exists) | EOD check | after 18:00, for the after-EOD window |

* **Read-only guarantee:** the account's privileges (SELECT only). The app does **not** rely on `SET SESSION TRANSACTION READ ONLY` (not supported before MySQL 5.6.5) and does not use it. Scratch verification scripts used it as an extra guard on MariaDB.
* `SHOW PROCESSLIST` without the `PROCESS` privilege lists only the account's own connections, which is all the gate needs. If it fails, liveness is `uncertain` and **all background work is paused** until it answers again (fail closed, Phase 2.2).
* **Production check (Phase 2.3):** the read-only procedure for the version, grants and character sets is in section 5.2, "Production database compatibility". Phase 2.3 also reads `SHOW VARIABLES LIKE 'character_set_%'` / `'collation_%'` and the schema default from `information_schema.SCHEMATA` (preflight only).
* `information_schema.TABLES` is read only on the **app** DB (MySQL 8.0 in `docker-compose.yml`), never on Quinos.
* No `KILL`, no DDL, no writes, no new privileges.

### Files

| Area | Files |
|---|---|
| Config | `config/report_cache.php`, `config/cache.php` (store `reports`) |
| Core | `app/Services/Reports/` (`ReportCacheManager`, `ReportCacheRegistry`, `ReportCachePolicy`, `ReportCacheKey`, `ReportCacheResult`, `ReportCacheWarmer`, `Contracts/CacheableReport`, `Sources/*`) |
| Phase 2 core | `ReportCacheGate` (slots, markers), `ReportQueryProbe` (`CONNECTION_ID`, `SHOW PROCESSLIST`, `SELECT 1`), `ReportCacheBudget`, `ReportCacheLimits`, `ReportCacheTable`, `ReportCachePruner`, `ReportCacheOverrides`, `ReportCacheHealth` |
| Phase 2.1 | `ReportCacheAdaptive` (classes, cooldown, slow source); `ReportBeingPreparedException` + `resources/views/errors/report-preparing.blade.php`; global slots and three-state liveness in `ReportCacheGate`; `VERSION()` / `Uptime` in `ReportQueryProbe`; `reconcile()` / `storage()` in `ReportCacheBudget`; `peek()` in `ReportCacheManager`; `resources/views/settings/report-cache/partials/class.blade.php` |
| Calculations moved out of controllers (unchanged logic) | `app/Services/{DashboardReport, DailyCategoryReport, DailyHourReport, DailyItemCountReport, ActivityLogReport}.php` |
| Controllers | `DashboardController`, `SummarySalesController::index`, `Daily*Controller`, `ReportController::activityLog` (exports unchanged), `ReportCacheController` (management page and actions) |
| Commands | `app/Console/Commands/{WarmReportCache, ReportCacheStatus, PruneReportCache, PauseReportCacheWarming}.php` |
| UI | `resources/views/components/report-cache-status.blade.php` (status line on report pages), `resources/views/settings/report-cache/index.blade.php` + `tabs/*.blade.php`, `.gfs-tabs` / `.gfs-meter` in `resources/css/theme.css` |
| Monitoring | `ReportCacheMonitor` (page, `reports:cache-status`, `--json`), `ReportCacheHealth`; the scheduler heartbeat listener is in `AppServiceProvider` |
| DB | `database/migrations/2026_12_08_000002_create_report_cache_tables.php`, `app/Models/ReportCacheRun.php`. Phases 2 and 2.1 add **no** migration; policy overrides use the existing `app_settings` table |
| Phase 2.2 | `ReportCacheRuntime` (PHP, OPcache, FPM pool), `SecretRedactor`, `app/Console/Commands/ReportCachePreflight.php`; foreground slots and background admission in `ReportCacheGate` / `ReportCacheManager`; bounded retries in `ReportBeingPreparedException` and `errors/report-preparing.blade.php` |
| Docker and operations | `docker-compose.yml`, `.dockerignore`, `docker/php/{Dockerfile, zz-gfs-pool.conf, scheduler.sh}`, `docker-compose.resources.yml` (optional), `docker/secrets/README.md`, `scripts/{deploy-preflight, deploy-update, deploy-rollback, measure-baseline, test-backup-restore, test-cache-integration}.ps1`, `scripts/lib/gfs-common.ps1`, `scripts/lib/quinos-compat.php` (rollback guard), `docker/nginx/default.conf` |
| Integration tests (Phase 2.3) | `docker-compose.integration.yml` (isolated project `gfs_it`), `tests/Integration/{cache-worker.php, scheduler-loop-test.sh}`, `tests/Feature/SensitivePathsTest.php` |
| Tests | `tests/Feature/ReportCache/*` (Phase 2.2: `ReportCacheSafetyTest`), `tests/Support/*` |

---

## 3. Commands

| Command | What it does |
|---|---|
| `php artisan reports:cache-status` | Switches, store reachability, which report weights may warm now, and per report: today's entry, size, calculation time, hit / stale / miss counts, last run. Calculates nothing. |
| `php artisan reports:cache-status --json` | One line of generic JSON health output, for a person or any script (section 4c). No external monitoring service is needed. |
| `php artisan reports:warm-cache --dry-run` | Shows what a warming run would do and why. Executes nothing. |
| `php artisan reports:warm-cache` | Warms due reports, one at a time, within the processing windows and slots. Options: `--report=dashboard`, `--date=YYYY-MM-DD` (not in the future), `--force` (recalculate even if fresh, section 2.2), `--allow-peak` (audited operating-hour override, needs `--report`). Naming a report with `--report` also works when its scheduled warming is off. |
| `php artisan reports:prune-cache [--dry-run]` | Safe prune (`ReportCachePruner`): <br>• first adopts legacy entries into the budget (this step removes nothing; section 2.3);<br>• expired records and locks under the report-cache prefix;<br>• entries over `max_entries` or the budget;<br>• meta records without an entry;<br>• run history older than `run_retention_days`.<br>Never touches live locks, running markers, slot holders, Laravel's own `cache` table, sessions, the Cost Alert duplicate guard or the scheduler's overlap records. |
| `php artisan reports:cache-pause` / `--resume` | Pauses or resumes *scheduled* warming. Caching on page visits continues. Audited. |
| `php artisan reports:cache-preflight [--json] [--check-grants]` | **Read-only** deployment check (Phase 2.2). Each check is PASS, WARN, FAIL or NOT VERIFIED:<br>• configuration, APP_KEY presence and debug mode;<br>• the store is on the app DB, not Quinos;<br>• app DB `SELECT 1`, cache tables and pending migrations;<br>• Quinos `SELECT 1` and version, process list readable, and with `--check-grants` the privileges;<br>• shared locks, scheduler heartbeat and storage budget;<br>• warming off, limits within bounds, duplicate `.env` keys (names only);<br>• PHP, OPcache and the FPM pool.<br>Exits 1 on any FAIL. It never generates keys, migrates, clears, calculates, sends mail or writes a record. Secrets are removed from its output. It sees only its own container, so run it in `gfs_app` and in `gfs_scheduler`. |

There is deliberately **no command or button that clears the whole cache**. Snapshots (`reports:refresh-snapshots`) are not built.

### Schedule (`routes/console.php`)

```php
Schedule::command('reports:warm-cache --scheduled')->cron('5-55/10 * * * *')->withoutOverlapping(20);
Schedule::command('reports:prune-cache')->dailyAt('03:40')->withoutOverlapping();
```

With `REPORT_CACHE_WARMING=false` (the default) the warm entry starts, logs "warming off", and does nothing.

Processing windows (Asia/Jakarta). They apply to every warming run:

| Window | Time | Light reports | Heavy reports |
|---|---|---|---|
| pre_open | 06:00–08:30 | yes | yes |
| operating | 08:30–18:00 | yes | no (only `--allow-peak`, audited) |
| evening | 18:00–23:30 | yes | only once today's EOD is closed in Quinos (`tbl_daily_procedures.closedBy_id`) |
| other hours | 23:30–06:00 | no | no |

---

## 4. Permissions

* Viewing a cached report needs exactly the same permission as before. The "restrict today" rule still applies.
* The **Report Cache Management** page and all of its actions need **`settings.reportCache`**:
  * the Policies, Entries, Prune, Clear, Pause and Resume actions;
  * the **Refresh** button and `POST /reports/cache/refresh`, which also need the report's own permission.

  No one is granted it automatically: grant it in Security Settings to the few people who need it.
* Every change is written to the staff audit log: `report_cache.refresh`, `.clear`, `.pause`, `.resume`, `.policy` (old → new values), `.prune`, and `.peak_override` (console).
* **Rate limits** are counted per staff account, not per IP address, so staff behind the restaurant's one network do not share a limit:
  * named limiter `report-cache`: 10 requests per minute across the refresh, clear, warming and policy actions;
  * named limiter `report-cache-prune`: 3 per minute.

  Manual refresh also has the per-entry cooldown.

---

## 4b. Report Cache Management page

**Settings → Report Cache** (`/settings/report-cache`). It needs `settings.reportCache`. The page uses a Natural Frost glass tab bar.

* Each tab is its own request (`?tab=…`), so only the open tab's data is loaded, and the health checks run only when **System Health** is opened.
* The page never calculates a report.
* Every figure is measured or configured; nothing is estimated.

| Tab | Contents |
|---|---|
| **Overview** | Configured and effective class per report, and any active cooldown. Tiles: caching on/off with the count of cached reports; scheduled warming with Pause / Resume; cache budget used, with a meter; the processing window now. One card per report: today and yesterday entries with state, age, calculation time and size, and Refresh / Clear; served-from-cache share today and the last 7 days; calculations in the last 24 h with average / max time; last successful calculation; last failure (links to history); Clear all entries of that report. |
| **Report Policies** | Per report: caching on/off; `current` and `history` fresh / max-stale (seconds, shown in min/h as you type); scheduled warming on/off and interval. Values changed from the configured default are highlighted, and **Reset to defaults** removes the override. Saving stores only the differences from config, in `app_settings` (`report_cache.overrides`), and audits old → new. Source, permission, scope and weight cannot be changed here. |
| **Cache Entries** | Every stored entry, newest first, filterable by report, 25 per page: filters, calculated at, state (fresh / stale / expired), calculation time, size, expires in. **Refresh** (same checks as the report page) and **Remove** for one entry (accepted only for a data key of that report; the audit log names it by a short hash). |
| **Execution History** | `report_cache_runs` filtered by report, status (success, failed, skipped, too large, over budget) and trigger. Failed runs expand to show the error, start time, filter-scope id and how it recovers. |
| **Configuration** | Effective limits with default and allowed range (including the **global background limit** and the heartbeat age); **Adaptive protection** thresholds; **Safe prune** with a live preview (including legacy entries to adopt) and a Prune now button (audited); processing windows; environment switches. |
| **System Health** | Scheduler: running, **expired** (older than `heartbeat_max_age`) or **not observed yet** (never confused with age 0). Quinos (`SELECT 1` round trip and **server version**) and app DB connection. Active calculations with **global background usage** (used of limit) and "unconfirmed" markers. **Quinos response state** (normal / slow / recovering, last pings, reason). **Processing window now**, and whether critical reports may run. **Skipped warming today** and skipped calculations in 24 h. **Hit / miss** rates today. Payload usage per report plus the **storage breakdown** (section 2.3). Calculations in the last 24 h per report. **Report classification** (configured, effective, typical time, samples, cooldown). **Slow calculations** (≥ `heavy_ms`, 24 h). The latest failed refreshes. **JSON health output**: the `reports:cache-status --json` command and when to act on its keys. Every figure is a real measurement or a count from the cache's own records. |

**Extending it.** Data comes from:
* `ReportCacheMonitor`: `overview()`, `reports()`, `entries()`, `metrics()`;
* `ReportCacheHealth::snapshot()`;
* `ReportCachePruner::plan()`.

Add the data there and render it in a tab partial (`resources/views/settings/report-cache/tabs/`). A newly registered report appears on every tab automatically.

## 4c. Health monitoring

The app is monitored from inside itself: **System Health** (section 4b), `reports:cache-status --json` and `reports:cache-preflight`. No external monitoring service is required, and none is configured by this project (scope change of 9 Dec 2026, section 9).

`php artisan reports:cache-status --json` returns one line. It holds counts, timings and states only: no credentials, hosts, connection ids, staff names or report figures (tests check this). Per-report states come from the small meta records and an existence check, never from reading cached payloads. Example from the Phase 2.1 check on the development PC (8 Dec 2026, 10:14 WIB; its Quinos is the local loopback copy; `reports` trimmed). Phase 2.2 adds the keys listed after the table.

```json
{"time":"2026-12-08T10:14:26+07:00","enabled":1,"warming":0,"paused":0,"store_reachable":1,"entries":0,"bytes":0,
 "budget_bytes":134217728,"budget_used_pct":0,"scheduler_state":"not_seen","scheduler_seen":0,"scheduler_expired":0,
 "scheduler_last_success_age":null,"scheduler_max_age":1800,"quinos_ok":1,"db_unavailable":0,"quinos_ping_ms":0,
 "quinos_version":"10.5.6-MariaDB","app_db_ok":1,"source_state":"normal","source_slow":0,"warming_paused":0,
 "warming_paused_reason":null,"active_refreshes":0,"background_active":0,"background_limit":1,
 "background_limit_reached":0,"failed_24h":0,"skipped_24h":0,"skipped_warming_today":0,"slow_runs_24h":5,
 "hit_ratio_today":0.563,"miss_ratio_today":0.438,"untracked_entries":2,"untracked_bytes":25361,"overhead_bytes":28,
 "table_bytes":98304,"reports":{…}}
```

Indicators (the 0/1 flags can be read directly by a person or a script):

| Key | Meaning |
|---|---|
| `scheduler_state` / `scheduler_seen` / `scheduler_expired` | `not_seen` (never observed: `scheduler_last_success_age` is **null**, not 0) · `ok` · `expired` (older than `heartbeat_max_age`) |
| `db_unavailable`, `quinos_ok`, `app_db_ok` | connection checks (`SELECT 1`) |
| `quinos_version` | `SELECT VERSION()`, cached for 1 h; null if Quinos was never reachable |
| `source_state`, `source_slow` | adaptive source state (section 2.4) |
| `warming_paused`, `warming_paused_reason` | 1 when paused by hand (`manual`) or by a slow source (`slow_source`) |
| `background_active`, `background_limit`, `background_limit_reached` | global background slots in use |
| `failed_24h`, `skipped_24h`, `skipped_warming_today`, `slow_runs_24h` | counts from the cache's own records |
| `hit_ratio_today`, `miss_ratio_today` | all cached reports |
| `untracked_entries`, `untracked_bytes`, `overhead_bytes`, `table_bytes` | storage breakdown (section 2.3); `table_bytes` is null where it cannot be measured |
| `reports.<key>.class_configured`, `class_effective`, `cooldown` | adaptive classification per report |

Phase 2.2 keys:

| Key | Meaning |
|---|---|
| `time_unix` | when the JSON was produced (seconds); use it for staleness |
| `protection_mode` | `normal`, `recovering`, `slow` or `paused`. `paused` means background work is stopped because Quinos cannot be verified or a long query of the account is still running |
| `background_paused`, `verification_ok` | 1 / 0 flags for the same |
| `foreground_active`, `foreground_limit` | cold page calculations of heavy/critical reports running now, out of `foreground_heavy_slots` |
| `runs_24h_success`, `runs_24h_failed`, `failure_rate_24h` | finished calculations in 24 h; `failure_rate_24h` = failed / (success + failed), 0 when there were none |
| `slow_runs_24h` | calculations in 24 h at or above `heavy_ms` (a proper count, not capped at 5) |
| `cooldown_reports` | reports in a failure cooldown |
| `last_success_age` | seconds since the last successful calculation; null if none recorded |
| `warming_paused_reason` | `manual`, `protection` or `slow_source` |

**How to check.**

* **In the browser:** Settings → Report Cache Management → **System Health**. Everything below is shown there with labels.
* **On the Docker host:**
  ```powershell
  docker compose exec -T gfs_app php artisan reports:cache-status --json      # one line of JSON
  docker compose exec -T gfs_app php artisan reports:cache-status             # the same as a table
  docker compose exec -T gfs_app php artisan reports:cache-preflight          # read-only PASS / WARN / FAIL checks
  ```
  Outside Docker, run the same `php artisan …` commands in the project folder. Any script can read the JSON; nothing in the app depends on one.

**When to act.** Starting thresholds; tune them after the pilot.

| Problem | Key(s) | Act when | Severity |
|---|---|---|---|
| Quinos unavailable | `db_unavailable` | `= 1` on two checks in a row | High |
| App DB / cache store unavailable | `app_db_ok`, `store_reachable` | either `= 0` | High |
| Scheduler heartbeat missing | `scheduler_expired`, `scheduler_seen` | `scheduler_expired = 1`; or, 30 min after a deployment, `scheduler_seen = 0` | High |
| High failure rate | `failure_rate_24h`, `runs_24h_failed` | `failure_rate_24h > 0.2` and `runs_24h_failed >= 3` | Average |
| Excessive slow calculations | `slow_runs_24h` | `> 30` | Warning |
| Background protection pause | `background_paused` | `= 1` for 30 min | Warning |
| Extended cooldown | `cooldown_reports` | `> 0` for 2 h | Warning |
| Cache storage above 80 % | `budget_used_pct` | `> 80` | Warning |
| Cache storage above 95 % | `budget_used_pct` | `> 95` | Average |

The command never calculates a report: each call reads the cache's own records, sends `SELECT 1`, sends `SELECT VERSION()` at most once an hour, and sends `SHOW PROCESSLIST` (cached 5 s). Do **not** mount the Docker socket into any container to read it.

* **Polling.** Every 5 minutes or less often. Each call sends:
  * `SELECT 1` to both databases;
  * `SELECT VERSION()` at most once an hour;
  * `SHOW PROCESSLIST` and `SHOW STATUS LIKE 'Uptime'`, only while a marker or slot holder exists.

  It never reads a Quinos report table. Measured on the development PC: `metrics()` took 56 ms (Phase 2.1). The whole command, `php artisan reports:cache-status --json`, took 0.58–0.61 s with a PHP peak of 30.0 MB (Phase 2.2, Windows PHP 8.5.2, 3 runs).
* **Scheduler heartbeat.** A `ScheduledTaskFinished` listener stores the last task and its exit code. The command name is stripped of the PHP binary path.

---

## 5. Deployment

Nothing was migrated, committed or deployed automatically.

### 5.3 Final Phase 2.3 scope adjustment (9 Dec 2026)

Zabbix integration is no longer required. The app is **independently monitorable**: System Health, `reports:cache-status --json` and `reports:cache-preflight` need no external service (section 4c). The standalone Zabbix installation on port 8080 is a separate system and was **not** touched: no container, network, volume, database or setting of it was changed, stopped or restarted.

* **Removed:** `scripts/report-cache-monitor.ps1` (it only wrote the JSON to a file for the Zabbix agent); the "Zabbix integration" card on System Health; the Zabbix collector, items, triggers and setup steps in these docs; the Zabbix template from the roadmap (section 9).
* **Replaced by:** a "JSON health output" card on System Health and a "when to act" table in 4c, both on the same `reports:cache-status --json` keys.
* **Kept as safeguards:**
  * the preflight check that this project does not publish port 8080;
  * `zabbix` in the deploy scripts' forbidden-command list;
  * the post-deploy check that `http://localhost:8080` still answers.
* **Unchanged:** every route, permission key, report calculation, export, setting and Docker or deployment script other than the one removed. No migration, no new dependency. Quinos (`db_gundaling`) stays read-only.
* **Tests:** `php artisan test`: 148 passed, 1018 assertions (9 Dec 2026, development PC, in-memory SQLite). The count includes the Item Engineering and Excel export tests added after 5.2 was written.

**Updated deployment checklist.** The 5.2 readiness checklist applies unchanged. It never had a monitoring-agent step, so there is no collector task to register. The health check after step 7 is now:

| # | Step | Command / where | Must show |
|---|---|---|---|
| 7a | Internal health check | System Health page; `docker compose exec -T gfs_app php artisan reports:cache-status --json` | no row of the 4c "when to act" table applies; `scheduler_seen = 1` within 30 min of the deploy |
| 7b | Ports | `curl.exe` lines in "Exact commands" (5.2) | the app answers on 8090; 8080 (Zabbix) answers as before |

If an older server still has the scheduled task `GFS report cache monitor` from Phase 2.2, it now fails because the script is gone. Removing that task (`Unregister-ScheduledTask -TaskName 'GFS report cache monitor'`) and any Zabbix items that read `C:\ProgramData\GFS\report-cache\` is a host decision. No script does it.

### 5.2 Phase 2.3: readiness, verification and controlled rollout (read this first)

Phase 2.3 was prepared on the development PC on 8 Dec 2026. **That PC has no Docker**, so every container check is **NOT VERIFIED** until it is run on the Windows Docker host. The checks are scripted (below). Nothing was deployed, committed, pushed or rotated.

#### Results by area

| Area | Result | Evidence (8 Dec 2026) |
|---|---|---|
| Local automated tests | **PASS** | `php artisan test`: 130 tests, 818 assertions (Phase 2.2's 116, plus 11 sensitive-path tests and 3 preflight tests) |
| Cross-process cache (two PHP processes, one app DB) | **PASS** | `test-cache-integration.ps1 -Mode Local`, 12/12, run twice. Shared entry, no duplicate calculation, global and foreground slots, heartbeat, invalidation, budget, adaptive class, killed process, lock expiry while the "query" still runs, recovery. Uses SQLite, not MySQL, and processes, not containers |
| Scheduler loop (`docker/php/scheduler.sh`) | **PASS** outside the image | `tests/Integration/scheduler-loop-test.sh` under dash (WSL) with a stub `php`. No overlap, at most one run per minute, immediate run after an overrun, prompt SIGTERM exit |
| **Docker integration** | **NOT VERIFIED** | Not run: image build, PHP and extension versions vs `composer.lock`, OPcache, `php-fpm -t`, FPM `${VAR:-default}` expansion, file owners, scheduler in the image, cache shared across `gfs_app` / `gfs_scheduler`, restart recovery, nginx |
| Security: repository | **WARNING** | No secret file is tracked. `docker-compose.yml` has no literal password. **The old passwords are still in git history** (finding S1) |
| Security: images and build history | **NOT VERIFIED** | Needs Docker. Checked by `deploy-preflight.ps1` and `test-cache-integration.ps1 -Mode Docker` |
| Security: HTTP exposure | **PASS** (app layer); **NOT VERIFIED** (nginx) | 11 PHPUnit cases and 13 live probes against `php artisan serve` (redirects not followed): nothing served. Through nginx on 8090, not tested |
| Security: output redaction | **PASS** | Tests: preflight and status JSON never contain APP_KEY, DB, Quinos or SMTP passwords |
| APP_KEY | **PASS** | Not touched. `key:generate` is refused by the script guard |
| Production debug off, default admin | **NOT VERIFIED** (production) | Preflight checks both. Development PC: `APP_ENV=local`, debug on (expected), and `admin` still accepts the documented password (**WARN**) |
| DB compatibility (production Quinos) | **NOT VERIFIED** | Procedure below. Local copy: MariaDB 10.5.6; database default `latin1`, connection `utf8mb4` (**WARNING**, informational, nothing changed) |
| Deploy, update and rollback scripts | **PASS** (logic) | 87/87 checks: real git and Windows PowerShell 5.1, with a **stub** `docker.exe`. Not proof that Docker steps work |
| Backup | **PASS** (development PC); **NOT VERIFIED** (production container) | `mysqldump` 8.0.40 of the local app DB, same flags and validation as the script: 25 `CREATE TABLE` = 25 live tables, trailer present |
| Restore | **PASS** (development PC); **NOT VERIFIED** (production backup) | Restored into a disposable MySQL 8.0.40 server process (scratch data directory, removed afterwards): 25/25 tables with identical names, 23 migrations, exact row counts equal in all 25 tables (1,646 rows) |
| Production verification | **NOT VERIFIED** | Nothing was deployed |
| **Production readiness** | **NOT READY** | Blocked until the Docker integration, image and nginx checks have run on the host, and the exposed credentials are rotated |

#### Readiness checklist (Docker host, in order)

| # | Step | Command / where | Must show |
|---|---|---|---|
| 1 | Code reviewed, committed and pushed by a person | your git client | `git status` clean on the server after `git fetch` |
| 2 | Isolated container test of the **new** commit, before production changes | separate clean clone (below): `scripts\test-cache-integration.ps1 -Mode Docker` | `0 failed`; `gfs_it` project removed afterwards |
| 3 | Read-only preflight | `scripts\deploy-preflight.ps1 -Fetch` | no FAIL. "Credentials in git history" is WARN until rotation |
| 4 | Dry run | `scripts\deploy-update.ps1` | only `[dry-run] would run …` lines, ending in "nothing was changed" |
| 5 | Deploy | `scripts\deploy-update.ps1 -Apply -Rebuild -RecreateMysql -RecreateNginx` | "Deployment finished and verified." |
| 6 | Restore test of the backup just taken | `scripts\test-backup-restore.ps1` | "Restore verified in a disposable container" |
| 7 | Post-deploy preflight, both containers, image and HTTP | `scripts\deploy-preflight.ps1` | Image contents PASS, Image build history PASS, Sensitive paths PASS, Cache settings PASS (pilot) |
| 8 | Remove superseded images (they contain `.env`) | "Old images, build cache, archives" below | only the new image IDs remain |
| 9 | Rotate exposed credentials | "Credential rotation" (5.0, with the additions below) | preflight "Credentials in git history" PASS |
| 10 | Baseline before warming | `scripts\measure-baseline.ps1 -Samples 12 -IntervalSeconds 300` at 10:00, 13:00 and 19:00 | CSV under `C:\ProgramData\GFS\baseline` |
| 11 | Pilot for 3 to 7 days | "Pilot" below | no POS slowness, no 5xx growth |

#### Exact commands

**Step 2: container integration test in a separate clone.** It does not touch the production folder, containers or volume. It needs no `.env`; it creates `vendor/` inside the clone if it is missing.

```powershell
git clone <your origin URL> C:\gfs-it\gfs-dashboard-laravel
cd C:\gfs-it\gfs-dashboard-laravel
git checkout <commit to deploy>
powershell -ExecutionPolicy Bypass -File scripts\test-cache-integration.ps1 -Mode Docker
# afterwards: cd \ ; Remove-Item -Recurse C:\gfs-it   (only this test clone)
```

The isolated project `gfs_it` uses its own containers, network, empty MySQL database and volume, with no published ports. A random database password is generated for the run. The image checks cover:

* no `.env`, `.git`, dumps or `node_modules` inside;
* the PHP version, extensions and OPcache, and `composer check-platform-reqs`;
* `php-fpm -t` and `-tt` (the effective `max_children`) and the status path;
* storage owners, and the build history;
* the scheduler loop inside the image.

It then runs the nine shared-cache scenarios with worker A in `gfs_app` and worker B in `gfs_scheduler`, including `docker compose restart gfs_app` mid-calculation and lock expiry. Reports are fake (they sleep); Quinos is never contacted. At the end it runs `docker compose -p gfs_it … down -v`, which only that project can do: the script guard allows `down -v` for `gfs_it` alone.

**Steps 3–7: production folder** (`cd` to the server's project folder first):

```powershell
powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1 -Fetch
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -Rebuild -RecreateMysql -RecreateNginx
powershell -ExecutionPolicy Bypass -File scripts\test-backup-restore.ps1
powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1
```

What `deploy-update.ps1 -Apply` does, in order:

1. Checks: not detached, Docker, `.env` present, compose valid, no uncommitted tracked change, not diverged. **New migration files in the incoming commits stop it here** unless `-ApproveMigrations` is given; nothing is changed yet.
2. Backup of the app DB, validated against the live table count, **before** the code changes.
3. Waits until the scheduler runs no task, then **stops** `gfs_scheduler`. Then maintenance mode goes on (a prerendered 503 page), so the running PHP-FPM, whose OPcache keeps old files (`validate_timestamps=0`), never serves a mix of old and new code.
4. `git merge --ff-only`, then `composer install` (only if `composer.lock` changed), `npm ci` and `npm run build`.
5. Image build, then `php-fpm -t` in the new image. The image must contain `docker/php/opcache.ini` byte for byte; a stale image is rebuilt once.
6. Approved migrations (`migrate:status` already stopped the run in step 1 if migrations were pending without `-ApproveMigrations`).
7. `nginx -t` with the new mounts (with `-RecreateNginx`).
8. Builds the Laravel config, route and view caches once, as `www-data` (shared by both containers; `-SkipLaravelCaches` removes them instead). Then recreates `gfs_app`, which restarts PHP-FPM, and reloads nginx. The volume is kept.
9. Probes the running PHP-FPM over FastCGI (OPcache settings, restart after the caches were written, file access as `www-data`), warms OPcache up and checks `/login` through the maintenance bypass. Then maintenance mode goes off, `/login` is checked again and `gfs_scheduler` starts. A failure after the first file change leaves the site in maintenance mode and the scheduler stopped. See [opcache-deployment.md](opcache-deployment.md).
10. Verification: `/up`, `docker compose ps`, the preflight in both containers, and the heartbeat.

After an `.env` edit run `scripts\deploy-update.ps1 -Apply -ConfigOnly`: the same steps without the code update.

`-RecreateMysql` and `-RecreateNginx` are needed **once**: for the 127.0.0.1 MySQL binding, and for the nginx mounts (`./public` and `./storage/app/public` only, read-only) with the new deny rules. Each makes its service unavailable for a few seconds.

**Step 7 extras (preflight).** These run without printing values:

* the `.env` passwords are compared in memory with every literal ever committed in the compose files or `.env.example`;
* the image `gfs_app` runs is inspected in a throw-away container (`--rm --network none`, no volumes);
* `docker history` is searched for secret variable names;
* `/.env`, `/.git/config`, `/composer.json`, `/storage/logs/laravel.log`, `/config/database.php`, `/fpm-status` and others are requested on 8090 without following redirects: 302 to login, 403 or 404 pass, 200 fails;
* the cache switches are compared between `gfs_app` and `gfs_scheduler`.

#### Verification commands (by hand)

```powershell
docker compose ps
docker compose exec -T gfs_app php artisan reports:cache-preflight
docker compose exec -T gfs_scheduler php artisan reports:cache-preflight
docker compose exec -T gfs_app php artisan reports:cache-status --json
docker compose exec -T gfs_app php artisan schedule:list
docker compose logs --tail=50 gfs_scheduler
docker compose port gfs_mysql 3306                 # 127.0.0.1:3307
docker compose exec -T gfs_nginx nginx -t
foreach ($p in '/.env','/.git/config','/composer.json','/storage/logs/laravel.log','/config/database.php') {
  curl.exe -s -o NUL -w "%{http_code} $p`n" "http://localhost:8090$p" }   # expect 302/403/404, never 200 (redirects not followed)
curl.exe -s -o NUL -w "%{http_code} zabbix`n" http://localhost:8080      # Zabbix still answers (not touched)
```

#### Remaining security concerns

| # | Concern | Action (by a person) |
|---|---|---|
| S1 | One password value sits in `docker-compose.yml` in **19 of 54 commits**, as both the app DB password and the MySQL root password. **16** of those commits are on `origin/main` (GitHub). The repository's visibility was not checked (`gh` is not installed). | Rotate (below). If the repository is or was public, treat the value as known to anyone. |
| S2 | On the development PC, `.env` uses that **same value** for `DB_PASSWORD`, `DB_REPORTS_PASSWORD` and `MAIL_PASSWORD`. Production's `.env` was not read. | The preflight check "Credentials in git history" names the affected keys on the server (names only). |
| S3 | Images built before Phase 2.2 contain `.env`, as do the build-cache layers of their `COPY . .` step. | Rebuild (`-Rebuild`), then remove the old images (below). |
| S4 | The `admin` account accepts the documented default password on the development PC. Production is unknown. | Change it at `/settings/change-password`. The preflight FAILs in production while it is active. |
| S5 | `.env` is in the folder that is bind-mounted into `gfs_app` and `gfs_scheduler` (the app needs it). Since Phase 2.3, nginx mounts only `public/` and `storage/app/public` read-only. | Treat Docker access on the host as administrator access. |
| S6 | Backups contain staff password hashes and logs. | Keep `backups\` off shared drives; copy to protected storage. |

#### Credential rotation: additions to 5.0

* Rotation order is unchanged:
  1. app DB user and MySQL root (inside `gfs_mysql`);
  2. `.env`;
  3. `scripts\deploy-update.ps1 -Apply -ConfigOnly -RecreateMysql` (recreates `gfs_mysql`, rebuilds the cached configuration and restarts PHP-FPM; a recreate alone does not pick up `.env` while the configuration is cached);
  4. preflight.
* **Quinos read-only account (`DB_REPORTS_*`).** Only the dashboard's **own** read-only account may be rotated, and only by the Quinos administrator. **First confirm** that no other system uses it.
  * If production's `DB_REPORTS_USERNAME` is an account the **Quinos application itself** uses, do **not** change its password: that would break the POS.
  * Instead, ask for a new dedicated `SELECT`-only account for the dashboard, switch `DB_REPORTS_USERNAME` / `DB_REPORTS_PASSWORD` to it, and verify with `reports:cache-preflight --check-grants`.
  * The operational Quinos application credentials are never changed by this project.
* **SMTP.** If the preflight lists `MAIL_PASSWORD` on the server, rotate it at the mail provider, then update `.env`.
* After rotation, the preflight check "Credentials in git history" must show **PASS**. History is not rewritten; rotation makes the old value useless. A history rewrite (`git filter-repo` plus a forced push) is a separate decision, never made by these scripts.

#### Old images, build cache, archives (targeted; no prune command is run by any script)

```powershell
docker image ls --format "{{.ID}}  {{.Repository}}:{{.Tag}}  {{.CreatedSince}}" | Select-String gfs
docker compose images                                   # the IDs in use now: keep these
docker ps -a --filter "ancestor=<OLD IMAGE ID>"         # must list nothing
docker image rm <OLD IMAGE ID>                          # one at a time, only superseded gfs images
docker builder du                                       # size of the build cache (read-only)
```

* The build cache of the old `COPY . .` step also holds `.env`. `docker builder prune` removes only the build cache: not images, containers or volumes. But it removes it **for every project on this host**, and the next builds become slower. Running it is a decision for a person.
* Never use `docker system prune` or `docker volume prune`.
* Delete any `docker save` / `docker export` archives or copied image tarballs of `gfs` images made before Phase 2.2, and any old `.env` copies outside the password manager.

#### Production database compatibility (read-only procedure)

Run outside 08:30–18:00 WIB. All of these are metadata queries.

```powershell
docker compose exec -T gfs_app php artisan reports:cache-preflight --check-grants
```

The output shows the Quinos version, the account privileges and the character sets ("Quinos character sets": connection vs database default). If the Quinos administrator prefers to run SQL themselves, with the dashboard's read-only account:

```sql
SELECT VERSION();
SHOW GRANTS FOR CURRENT_USER();
SHOW VARIABLES LIKE 'character_set_%';
SHOW VARIABLES LIKE 'collation_%';
SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE();
SELECT TABLE_COLLATION, COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() GROUP BY TABLE_COLLATION;
```

* If the connection works, reports load, and accented names display correctly, keep the configuration as it is.
* The connection's charset, collation, strict mode and prepare emulation come from `.env` (`DB_REPORTS_CHARSET`, `_COLLATION`, `_STRICT`, `_EMULATE_PREPARES`; defaults utf8mb4 and strict for development). Production Quinos (MySQL 5.0.21) uses latin1: see [quinos-connection.md](quinos-connection.md). **Nothing converts latin1 to utf8mb4.** A refused charset shows as `QueryException 42000 (MySQL 1115)` in the preflight, with a hint. Never change Quinos tables, indexes, views or data.

#### Backup and restore

* **Backup:** `deploy-update.ps1` and `deploy-rollback.ps1` take one before changing anything. The manual commands are in 5.0.
* **Proof of restore:** `scripts\test-backup-restore.ps1 [-Backup backups\<file>.sql]`.
  * It starts a disposable container from the same `mysql:8.0` image: `gfs_restore_test_<time>`, no network, data on tmpfs, random root password that is never printed.
  * It imports the backup and compares table names with the live app DB (read-only) and the `migrations` rows.
  * It then removes **only** that container.
  * `gfs_mysql` and `gfs_mysql_data` are not touched.
* **Restoring into production** replaces the app data and is a decision for a person:
  * the commands are in 5.0;
  * take a fresh backup first;
  * stop `gfs_scheduler` during the restore, then start it again.

#### Secure rollback

`scripts\deploy-rollback.ps1` replaces the earlier `git checkout --detach` procedure, which would have restored the plain-text passwords.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -To <commit>          # dry run
powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -To <commit> -Apply
powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -Return -Apply        # back to the branch
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -Rebuild         # then redeploy
```

The `<commit>` is the `previous_commit=` line in `backups\deploy-<time>.txt`, or the "Rollback point" printed by the update.

The script:

1. Refuses a target that is not an earlier commit of the current branch, a detached HEAD, or uncommitted changes.
   It also refuses a target that would connect to Quinos with other settings than now. The target's `config/database.php` is evaluated with the current `.env` in a throw-away `gfs_app` container, also in dry-run mode. For example, production (MySQL 5.0, latin1) refuses commits from before the `DB_REPORTS_*` variables. It refuses as well when this cannot be established. See [quinos-connection.md](quinos-connection.md), section 5.
2. Takes a backup, then stops `gfs_scheduler` once no task runs and puts the site in maintenance mode.
3. Checks out the earlier **application** code, then restores the **current** deployment files on top: `docker-compose*.yml`, `.dockerignore`, `.gitignore`, `docker/` and `scripts/`. Deployment files that only the old commit had are removed from the working tree.
4. Refuses to continue if `docker-compose.yml` then contains a literal password.
5. Always **rebuilds** the image with the current `Dockerfile` and `.dockerignore`, runs `php-fpm -t` and checks the image's `opcache.ini`.
6. Builds the Laravel caches for the earlier code as `www-data`, recreates `gfs_app` (PHP-FPM restart), reloads nginx, probes and warms up PHP-FPM and checks `/login` through the bypass. Then it ends maintenance mode and starts `gfs_scheduler`. A failure in between leaves the site in maintenance mode, as in the update ([opcache-deployment.md](opcache-deployment.md), section 5).

It never touches `.env`, `gfs_mysql`, the volume, migrations or git history. No force-push, no reset.

So a rollback cannot bring back:

* exposed credentials;
* the LAN-wide MySQL port;
* an image containing `.env`;
* the whole-project nginx mount;
* the old scheduler loop;
* any other insecure default.

Limitations:

* **Migrations are not rolled back.** If newer migrations exist, the script warns. The older code must tolerate the newer schema; otherwise restore the backup taken before that migration, which is a person's decision.
* **The deployment files must suit the old code.** If the old code needs a different PHP version or extension than the current `Dockerfile` provides, the rebuild or `php-fpm -t` fails and nothing is recreated. Return with `-Return -Apply`.
* While a rollback is active, HEAD is detached and `deploy-update.ps1` refuses to run until `-Return`.

#### Resource baseline (measure before any warming)

`scripts\measure-baseline.ps1` is read-only. Each sample appends one CSV row to `C:\ProgramData\GFS\baseline\baseline-<date>.csv`:

* host: CPU and available RAM;
* per container (gfs_* only): CPU, memory and percentage of limit;
* PHP-FPM: active, idle and total workers, "max children reached" and the listen queue (via `/fpm-status`, allowed only from inside `gfs_nginx`);
* nginx: requests, 4xx, 5xx, 502, 503 and 504, and PHP response time p50 / p95 / max (`rt=` in the `gfs_timed` log format);
* app DB: size and threads;
* report cache: entries, MB, hit and miss ratio today, background and foreground activity, protection mode;
* Docker disk use.

```powershell
powershell -ExecutionPolicy Bypass -File scripts\measure-baseline.ps1 -Samples 12 -IntervalSeconds 300   # one hour
```

Take it for at least 3 days at 10:00, 13:00 and 19:00, **before** any warming is enabled. No stress test, and no load against Quinos.

Change `PHP_FPM_MAX_CHILDREN` only when the data shows both of these:

* a listen queue above 0, or "max children reached" growing;
* host RAM available.

Set memory caps (`docker-compose.resources.yml`) only from the measured peaks plus headroom.

#### Pilot (3–7 days)

1. `.env` on the server:
   ```
   REPORT_CACHE_ENABLED=true
   REPORT_CACHE_WARMING=false
   REPORT_CACHE_ADAPTIVE=true
   ```
   Then run `scripts\deploy-update.ps1 -Apply -ConfigOnly` (the cached configuration is shared, and a recreate alone does **not** pick up `.env` changes while it is cached; never `config:clear` or `config:cache` alone, because OPcache keeps the old configuration until PHP-FPM restarts: [opcache-deployment.md](opcache-deployment.md), section 6). `deploy-preflight.ps1` must show "Cache settings (both containers)" **PASS (pilot settings)**.
2. No historical preload and no `--force` warming. Reports are cached when visited.
3. Every day:
   * System Health (protection mode, failures, slow runs, heartbeat, storage);
   * `measure-baseline.ps1` at 10:00, 13:00 and 19:00;
   * `reports:cache-status --json` against the "when to act" table in 4c;
   * POS staff feedback.
4. Stop at once (`php artisan reports:cache-pause`, or `REPORT_CACHE_ENABLED=false` + `scripts\deploy-update.ps1 -Apply -ConfigOnly`) on any of these:
   * POS slowness that coincides with report use;
   * growing 502, 503 or 504 counts;
   * a listen queue;
   * the scheduler heartbeat expiring.
5. After the pilot, review the CSVs and System Health. Recommend **light** warming (light reports only, outside 08:30–18:00) only if all of these hold:
   * hit ratio and response times improved;
   * no 5xx growth;
   * FPM never saturated;
   * Quinos was never reported slow.

   Phase 3 is not started automatically.

#### Limitations of Phase 2.3

* **Container results are missing.** Every Docker, nginx and image result above is NOT VERIFIED until the readiness checklist has run on the host.
* **The deploy scripts were tested with a stub.** A stand-in for the Docker CLI was used, so the order and stop behaviour is proven, not the real Docker commands.
* **Restore was proven on the development PC.** It used a MariaDB 10.5 app DB dumped with `mysqldump` 8.0 and restored into MySQL 8.0.40. The production backup must be proven with `test-backup-restore.ps1`.
* **Maintenance window instead of mixed code.** The project is bind-mounted and OPcache does not re-check files (`validate_timestamps=0`), so between the merge and the PHP-FPM restart the old workers could serve a mix of old and new files. The deploy scripts therefore keep the site in maintenance mode (503) from before the merge until the new PHP-FPM has passed its checks. If a step fails in that window, the site stays in maintenance mode and the script prints the rerun or rollback command.
* **Cross-process integration ran on SQLite.** The local run used SQLite WAL as the shared app DB. Only the Docker mode covers the shared entries and locks on MySQL across containers.

### 5.0 Phase 2.2: Docker security, resources and safe deployment

Docker is **not installed** on the development PC where Phase 2.2 was built. Every container step below is therefore **NOT VERIFIED**. The scripts were syntax-checked with the PowerShell 5.1 parser. Their Docker-free paths were run on this PC: the Docker checks fail safely, and the monitor's validation and atomic-write logic was exercised. (That monitor script only fed an external monitoring agent; it was removed on 9 Dec 2026, see section 9.)

**Prerequisites on the Windows server:**
* Docker Desktop with Compose v2, Git, Node.js/npm (`public/build` is built on the host), and Windows PowerShell 5.1.
* The protected `.env` in the project folder. Keep a copy in the password manager; it is never committed.
* Zabbix stays on port 8080 and is not touched. The app stays on 8090.

#### What changed in the Docker setup

| File | Change | Why |
|---|---|---|
| `docker-compose.yml` | MySQL credentials now come from `.env`: `MYSQL_DATABASE`/`USER`/`PASSWORD` from `DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD`, root from `GFS_MYSQL_ROOT_PASSWORD` (may be empty for an existing volume) | no password in a tracked file |
| `docker-compose.yml` | MySQL port `${GFS_MYSQL_BIND:-127.0.0.1}:${GFS_MYSQL_HOST_PORT:-3307}:3306` (was every interface) | the app DB was reachable from the LAN |
| `docker-compose.yml` | scheduler runs `docker/php/scheduler.sh` | exactly one `schedule:run` at a time, aligned to the minute; the old `sleep 60` loop drifted and could skip a minute |
| `docker-compose.yml` | `PHP_FPM_MAX_CHILDREN` passed to `gfs_app` (default 5, as before) | configurable after measuring |
| `.dockerignore` (new) | excludes `.env*`, `docker/secrets`, backups, `*.sql`, `.git`, `vendor`, `node_modules` and runtime storage | `COPY . .` had baked `.env` into the image layers |
| `docker/php/Dockerfile` | copies `zz-gfs-pool.conf` | FPM pool limits under version control |
| `docker/php/zz-gfs-pool.conf` (new) | `pm.max_children = ${PHP_FPM_MAX_CHILDREN:-5}`, `pm.max_requests = 500` | explicit worker limit; workers are recycled. Needs PHP 8.3+ ini syntax; the deploy script runs `php-fpm -t` first |
| `docker-compose.resources.yml` (new, optional) | memory caps, opted into via `COMPOSE_FILE` | only after measuring |
| `.gitignore`, `.env.example`, `docker/secrets/README.md` | secrets, backups and dumps cannot be committed; safe placeholders | |

Unchanged: the services, the volume `gfs_mysql_data`, the network, port 8090, the Docker socket (not mounted), Zabbix, and the Quinos connection.

**Before the first deployment of these files**, the server's `.env` must contain `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` (Compose now reads them) and `DB_HOST=gfs_mysql`. The preflight warns about a loopback `DB_HOST` inside a container. Tools on **other** machines that used port 3307 stop working; tools on the server itself keep working.

#### Security findings

| # | Finding | Status |
|---|---|---|
| 1 | `docker-compose.yml` has been tracked in git since commit `3e36b39`. It held the app DB password and the MySQL root password in plain text, and both are the **same value**. *(Corrected in Phase 2.3: the value is in the `docker-compose.yml` of 19 of 54 commits, 16 of them on GitHub; see 5.2, S1.)* | Removed from the file. **Still in git history: rotate (below).** |
| 2 | On the development PC, the effective (second) `DB_REPORTS_PASSWORD` in `.env` is that same value. If production's `.env` matches, the Quinos read-only password is exposed through git history too. | **Coordinate a rotation with the Quinos administrator.** No privilege change is requested. |
| 3 | There was no `.dockerignore`, so `COPY . .` put `.env` (APP_KEY, every DB and SMTP password) into the `gfs_app` / `gfs_scheduler` image layers. | Fixed for new builds. Old images still contain it: remove them after the rebuild (below). If an image was ever pushed or exported, treat its secrets as exposed. |
| 4 | MySQL was published on `0.0.0.0:3307`, so the LAN could reach the app DB, with the exposed password. | Now `127.0.0.1` (after `gfs_mysql` is recreated). For internal-only access, delete the two `ports` lines. |
| 5 | `.env` on the development PC defines `DB_REPORTS_USERNAME` and `DB_REPORTS_PASSWORD` twice; the last one wins. | Reported by the preflight (names only). Clean it up by hand. |
| 6 | The README documents the default login `admin` / `admin123`. | Confirm it has been changed in production (not checked). |
| 7 | The whole project, including `.env`, is mounted into `gfs_nginx`. Nginx serves only `public/` and denies dotfiles, so `.env` is not served. | **Applied in Phase 2.3:** `gfs_nginx` mounts only `./public` and `./storage/app/public` (read-only) and its config. It takes effect with `deploy-update.ps1 -RecreateNginx`. Not verified in a container. |
| 8 | Anyone who can run `docker` on the host can read resolved passwords (`docker compose config`, `docker inspect`). | Inherent. Treat Docker access as administrator access. The scripts never print resolved values. |
| 9 | APP_KEY and the SMTP password were **not** found in any tracked file or commit. *(Phase 2.3: but on the development PC `MAIL_PASSWORD` equals the exposed DB value; see 5.2, S2.)* | **Do not regenerate APP_KEY.** Rotate SMTP if the server's preflight lists it. |

#### Credential rotation (by a person; nothing was rotated automatically)

The `MYSQL_*` variables are read **only when the data volume is first created**. Changing `DB_PASSWORD` in `.env` or Compose does **not** change the password inside the existing database. Rotate in this order, in a quiet period:

1. App DB user. Connect as root: `docker compose exec gfs_mysql mysql -uroot -p` (type the current root password at the prompt). Then:
   ```sql
   SELECT user, host FROM mysql.user WHERE user IN ('gfs_app','root');
   ALTER USER 'gfs_app'@'%' IDENTIFIED BY '<new app password>';     -- use the host(s) listed
   ALTER USER 'root'@'%' IDENTIFIED BY '<new root password>';       -- and 'root'@'localhost'
   ```
2. Put the new app password in `.env` as `DB_PASSWORD`. Use single quotes if it contains `$`. Keep the root password in the password manager only; `GFS_MYSQL_ROOT_PASSWORD` may stay empty.
3. Apply the new values (the volume is kept): `scripts\deploy-update.ps1 -Apply -ConfigOnly -RecreateMysql`.
   `gfs_mysql` must be recreated too: the backup step uses its `MYSQL_PASSWORD`. The script rebuilds the cached configuration and restarts PHP-FPM, which a recreate alone would not do correctly while the configuration is cached.
4. Verify with `reports:cache-preflight` in both containers (the script already runs it).
5. **Quinos read-only account:** the Quinos administrator changes its password on the Quinos server. Then update `DB_REPORTS_PASSWORD` in `.env` and run `scripts\deploy-update.ps1 -Apply -ConfigOnly`. Request no new privileges.
6. **SMTP:** rotate in Microsoft 365 only if exposure is suspected (it was not found in git). Then update `MAIL_PASSWORD` and run `scripts\deploy-update.ps1 -Apply -ConfigOnly`.
7. Optionally rewrite git history (`git filter-repo`). This needs every clone to be re-cloned. Rotation already makes the old values useless, so it is the priority.

#### Resources on the 16 GB host

**Limit-based ceilings, not measurements:**

| Component | Setting | Ceiling |
|---|---|---|
| PHP-FPM (`gfs_app`) | `pm = dynamic`, `max_children` 5 (image default, now explicit), `memory_limit` 128M | 5 × 128 MB = **640 MB** of PHP memory |
| Excel exports | `ExcelExport` raises its own request to `1024M` | **5 GB** if all five workers exported at once |
| OPcache | `opcache.memory_consumption` 256 MB, shared by the FPM workers of one container | 256 MB per container. The CLI also has OPcache on (`enable_cli=1`), and each artisan process maps its own segment, mostly unused |
| Scheduler | one `schedule:run` at a time, plus `cost:check-daily` in the background | about 2–3 PHP processes × 128 MB |
| Report cache `budget_mb` | 128 MB | **cached data in MySQL** (disk and buffer pool), **not** PHP memory |
| MySQL 8.0 | defaults (InnoDB buffer pool 128 MB) | not configured by this project |

**Measured (development PC, Windows PHP 8.5.2, not a container):** `reports:cache-preflight` and `reports:cache-status --json` each peak at **30.0 MB** of PHP memory and take 0.56–0.61 s (3 runs each).

Recommendation:
* Keep 5 workers and one background calculation (`background_global_slots` = 1) for the pilot.
* Measure `docker stats --no-stream` at about 10:00, 13:00 and 19:00 for a week.
* Raise `PHP_FPM_MAX_CHILDREN` only if visitors queue (slow responses while CPU and memory have room), in steps of 2. Then `docker compose up -d --no-deps --force-recreate gfs_app`.
* Memory caps (`docker-compose.resources.yml`) are optional and should come from those measurements.
* Docker Desktop's own memory allocation is not changed by anything here.

#### Scheduler verification

* `docker compose ps gfs_scheduler`: exactly one container, running.
* `docker compose logs --tail=50 gfs_scheduler`: one `schedule:run` output per minute. Minutes with no due task print "No scheduled commands are ready to run."
* `docker compose exec -T gfs_app php artisan schedule:list`: the tasks are unchanged, in Asia/Jakarta time:
  * `cost:check-daily` every 30 min, 18:00–23:59;
  * `reports:email-scheduled` every 5 min;
  * `model:prune` daily;
  * warming at :05, :15, …;
  * the prune at 03:40.
* Within about 5 minutes, `docker compose exec -T gfs_app php artisan reports:cache-status --json` shows `"scheduler_state":"ok"`. `reports:email-scheduled` runs every 5 minutes and records the heartbeat.
* Overlap: `scheduler.sh` never starts a second `schedule:run`, and `withoutOverlapping()` mutexes live in the shared app DB. Never run `schedule:clear-cache`, and never delete the `cost_alert_sent_{date}` guard.
* `deploy-update.ps1` waits until no scheduled task is running before it recreates the scheduler, so no overlap lock is left behind.

#### Backups (app DB only; Quinos is never backed up or written by this project)

`deploy-update.ps1 -Apply` writes `backups\db_gfs_dashboard-<time>.sql` before it changes anything. The folder is git-ignored and excluded from images. The manual equivalent, in PowerShell in the project folder:

```powershell
docker compose exec -T gfs_mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysqldump -u"$MYSQL_USER" --single-transaction --quick --no-tablespaces --routines --triggers "$MYSQL_DATABASE" > /tmp/gfs-backup.sql'
docker compose cp gfs_mysql:/tmp/gfs-backup.sql backups\db_gfs_dashboard-manual.sql
docker compose exec -T gfs_mysql rm -f /tmp/gfs-backup.sql
```

The credentials are read inside the container and never printed. Do not redirect `mysqldump` output through PowerShell 5.1 (`>`): it re-encodes the file. To restore, which is a decision for a person:

```powershell
docker compose cp backups\<file>.sql gfs_mysql:/tmp/restore.sql
docker compose exec -T gfs_mysql sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" < /tmp/restore.sql'
docker compose exec -T gfs_mysql rm -f /tmp/restore.sql
```

Backups contain staff accounts (password hashes) and logs: copy them off the machine and protect them. The volume `gfs_mysql_data` survives `up`, `stop`, `build` and `--force-recreate`; only `down -v` or a volume removal deletes it.

#### Deploying Phase 2.2: exact commands (PowerShell, in the project folder on the server)

```powershell
cd F:\path\to\gfs-dashboard-laravel                                   # the server's project folder
powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1 -Fetch   # read-only; must end without FAIL
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1             # dry run: review every printed step
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -RecreateMysql
```

The first `-Apply` after this change does the following:
* takes the backup;
* builds `public/build`;
* **rebuilds** the PHP image (because `docker/` changed) and tests it with `php-fpm -t`;
* waits for the scheduler to be idle;
* recreates `gfs_app`, `gfs_scheduler` and, once, `gfs_mysql`, which applies the 127.0.0.1 binding. The database is unavailable for a few seconds, and the volume is kept;
* clears the config and views, and verifies.

Phase 2.2 has **no migration**; the script stops if one is pending. Later deployments do not need `-RecreateMysql`.

Then:

```powershell
docker compose exec -T gfs_app php artisan reports:cache-preflight
docker compose exec -T gfs_scheduler php artisan reports:cache-preflight
docker compose exec -T gfs_app php artisan reports:cache-status --json
docker image ls        # remove superseded gfs images (they contain the old .env): docker image rm <IMAGE ID>
```

Monitoring: nothing to set up. Open **System Health** and run `reports:cache-status --json` (section 4c). No scheduled task, agent or external service is needed.

Without the scripts: the backup above, then the manual sequence in [opcache-deployment.md](opcache-deployment.md), section 5 (scheduler stopped, maintenance mode, update, caches as `www-data`, recreate, nginx reload, PHP-FPM probe, maintenance off, scheduler started), then the checks above.

#### Pilot procedure

1. **Week 1:** keep `REPORT_CACHE_WARMING=false` (no scheduled warming, no historical bulk warming). Reports are cached on visits only.
2. **Daily**, on System Health:
   * protection mode, and the foreground heavy slots ("busy, retry" visits appear in Execution History as skipped runs: "foreground heavy slots busy");
   * failures and the failure rate;
   * slow calculations;
   * the scheduler heartbeat and storage use.
3. Check `reports:cache-status --json` against the "when to act" table in section 4c.
4. Take `docker stats --no-stream` at 10:00, 13:00 and 19:00.
5. **Stop or roll back** if POS staff report slowness that matches report use:
   * `php artisan reports:cache-pause` stops scheduled work;
   * setting a report's policy off serves it live;
   * see Rollback.
6. **After a week:** decide on per-report warming (light reports first, outside operating hours), `foreground_heavy_slots` and `PHP_FPM_MAX_CHILDREN`, from the measurements.

**Phase 2.1 on an installation that already has Phase 2:**
1. Deploy the code. **No migration.**
2. `npm run build`, or deploy the built `public/build`.
3. Run `scripts\deploy-update.ps1 -Apply -ConfigOnly` (rebuilds the config, route and view caches and restarts PHP-FPM; with `validate_timestamps=0` a `config:clear` or `view:clear` alone is not enough). **Not** `cache:clear`.

The new config keys have safe defaults (`background_global_slots` = 1, `heartbeat_max_age` = 1800, `adaptive.*`), so nothing needs to be added to `.env`. Keep `REPORT_CACHE_WARMING=false` for the initial trial.

### 5.1 Docker deployment checklist (Phase 2.1)

Docker was **not available** in the environment where Phase 2.1 was built, so none of the container steps below has been verified. The last column says what was checked outside Docker.

| # | Check | Command (on the Docker host) | Expected | Checked outside Docker |
|---|---|---|---|---|
| 1 | Phase 1 migration has run on the app DB | `docker exec gfs_app php artisan migrate:status` | `2026_12_08_000002_create_report_cache_tables … Ran` | yes, on the local app DB |
| 2 | App DB connection | `docker exec gfs_app php artisan tinker --execute="echo DB::connection()->getDatabaseName();"` | `db_gfs_dashboard` | local app DB reachable (`SELECT 1` 12 ms) |
| 3 | Shared cache store and locks | `docker exec gfs_app php artisan tinker --execute="echo config('cache.stores.reports.driver');"`, and the same in `gfs_scheduler` | `database` in **both**, on the same app DB | config read locally; both containers mount the same project (`.:/var/www/html`), so they share `.env` and config |
| 4 | Shared config is current | `scripts\deploy-update.ps1 -Apply -ConfigOnly` (one cache shared by both containers, PHP-FPM restarted) | "Deployment finished and verified." | — |
| 5 | Quinos version and privileges | `docker exec gfs_app php artisan tinker --execute="echo DB::connection('reports_mysql')->selectOne('SELECT VERSION() v')->v;"`, then `SHOW GRANTS` as the read account | version shown; `SELECT` only | development PC's local copy only: `10.5.6-MariaDB`; `GRANT SELECT ON db_gundaling.*`. Production not checked |
| 6 | Scheduler runs and the heartbeat appears | wait at least 10 min, then `docker exec gfs_app php artisan reports:cache-status --json` | `scheduler_state` = `ok` | locally `not_seen`, as designed (no scheduler runs here) |
| 7 | Warming stays off for the trial | same JSON | `warming` = 0 | yes: `warming` = 0 |
| 8 | Front-end assets built | `ls public/build/manifest.json` (shared mount) | present, new hash | yes: `npm run build` succeeded |
| 9 | Permissions | in Security Settings, `settings.reportCache` only for the intended people; open `/settings/report-cache` as someone without it | 403 | covered by tests; not checked on production accounts |
| 10 | Management UI | open each tab, especially System Health and Configuration | renders, no errors | yes: all tabs render (in-memory app DB, local Quinos copy `SELECT 1` / `VERSION()` only), at desktop width and 390 px |
| 11 | Daily Cost Alert unaffected | `docker exec gfs_app php artisan schedule:list` | `cost:check-daily` (every 30 min) still listed; warming runs at :05, :15, … and never starts with it | yes: listed locally |
| 12 | Prune preview | `docker exec gfs_app php artisan reports:prune-cache --dry-run` | legacy entries listed as "adopted into the budget" | not run on production |
| 13 | Writable storage | `docker exec gfs_app ls -ld storage/framework/views bootstrap/cache` | writable by the PHP-FPM user | — |

Never run `cache:clear`, `migrate:fresh`, `db:wipe`, `docker compose down -v` or `docker system prune` as part of this.

**Phase 2 on an installation that already has Phase 1** (migration `2026_12_08_000002` already run):

1. Deploy the code. **No new migration.** Overrides use the existing `app_settings` table.
2. Build the front-end assets (the tab bar CSS): `npm run build`, or deploy the built `public/build`.
3. Run `scripts\deploy-update.ps1 -Apply -ConfigOnly` (rebuilds the config, route and view caches and restarts PHP-FPM). **Not** `cache:clear`.
4. Check:
   ```bash
   docker exec gfs_app php artisan reports:cache-status
   docker exec gfs_app php artisan reports:warm-cache --dry-run
   docker exec gfs_app php artisan reports:prune-cache --dry-run
   ```
   Then open Settings → Report Cache → System Health. The scheduler tile shows "Running" after the next scheduled task finishes.
5. Optional: adjust `limits` in `config/report_cache.php`. The defaults match the 16 GB server. Docker memory limits are unchanged.

**Fresh installation** (Phase 1 + 2):

1. Deploy the code.
2. **Check the migration target before migrating.** The migration uses `Schema::connection('mysql')` and refuses to run if that connection points at the same host and database as `reports_mysql`:
   ```bash
   docker exec gfs_app php artisan tinker --execute="echo config('database.connections.mysql.database');"   # expect db_gfs_dashboard
   docker exec gfs_app php artisan migrate --pretend
   ```
3. Run the migration yourself: `docker exec gfs_app php artisan migrate`. It creates `report_cache`, `report_cache_locks` and `report_cache_runs` in `db_gfs_dashboard`.
4. In `.env` (both containers share it):
   ```
   REPORT_CACHE_ENABLED=true
   REPORT_CACHE_WARMING=false     # turn on after reviewing a few days of reports:cache-status
   ```
   Then `scripts\deploy-update.ps1 -Apply -ConfigOnly`.
5. Continue with steps 2–4 of the Phase 2 list above.

Until the migration has run, the cache store is unreachable and every report calculates live; a test covers this. Each visit then logs a short `Report cache … failed` warning without SQL. To deploy before migrating, set `REPORT_CACHE_ENABLED=false`.

## 6. Rollback

* **Application code (Phase 2.3 and later): use `scripts\deploy-rollback.ps1 -To <commit>`** (section 5.2, "Secure rollback"). It keeps the current secure `docker-compose*.yml`, `.dockerignore`, `docker/` and `scripts/`, rebuilds the image, and never touches `.env`, the volume or migrations. The previous commit is recorded in `backups\deploy-<time>.txt`. **Do not** use a plain `git checkout --detach <commit>`: with commits before Phase 2.2 it restores `docker-compose.yml` with plain-text passwords and the LAN-wide MySQL port.
* **Phase 2.2 parts only:**
  * MySQL LAN access: `GFS_MYSQL_BIND=0.0.0.0` in `.env`, then `docker compose up -d --no-deps --force-recreate gfs_mysql`.
  * FPM pool: `PHP_FPM_MAX_CHILDREN` in `.env`, then `scripts\deploy-update.ps1 -Apply -ConfigOnly`.
  * Foreground admission: raise `foreground_heavy_slots` (up to 4) and `foreground_wait_seconds` (up to 30) in `config/report_cache.php`. That is a code change: commit it and deploy it with `scripts\deploy-update.ps1 -Apply` (the scripts refuse uncommitted tracked changes).
  * Restore the database only if a later migration requires it (section 5.0, Backups). Phase 2.2 has none.
* **No code change:** set `REPORT_CACHE_ENABLED=false` and run `scripts\deploy-update.ps1 -Apply -ConfigOnly` (about a minute of maintenance mode). Every report calculates live and the status line disappears. For an instant stop of background work use `php artisan reports:cache-pause`.
* **One report:** Report Policies → switch caching off, or **Reset to defaults**. It is audited and takes effect on the next request.
* **Stop background work only:** Pause on the Overview tab, `php artisan reports:cache-pause`, or `REPORT_CACHE_WARMING=false`.
* **Adaptive protection only:** set `REPORT_CACHE_ADAPTIVE=false` and run `scripts\deploy-update.ps1 -Apply -ConfigOnly`. Classification falls back to the configured weights, with no cooldowns and no slow-source pause. The global limit and the in-flight protection stay.
* **Phase 2.1 code only:** roll back to commit `b46dda2` (Phase 2) with `scripts\deploy-rollback.ps1 -To b46dda2 -Apply`, which rebuilds the caches and restarts PHP-FPM. On production this is refused: `b46dda2` predates the `DB_REPORTS_*` variables and would connect to the MySQL 5.0 Quinos with utf8mb4 ([quinos-connection.md](quinos-connection.md), section 5). Revert the Phase 2.1 commits instead, or switch the feature off through `.env`. No database change is needed. Leftover `adaptive:*` health keys, `legacy` meta records and global-slot records are ordinary report-cache rows: they expire on their own and the prune removes them.
* **Phase 2 code only:** revert to commit `95f70e5` (Phase 1). No database change is needed.
  * The `report_cache.overrides` row in `app_settings` is then ignored. Delete it if you like.
  * Leftover `:meta`, `:running` and slot records expire on their own; the Phase 1 prune removes them once they have expired.
* **Remove the tables:** `php artisan migrate:rollback --step=1`, only if that migration is the last batch (`php artisan migrate:status`). Never use `migrate:fresh`, `db:wipe` or `cache:clear`.

---

## 7. Registering another report

1. **Measure and classify first** (section 1.3). Only register a report that is slow (more than about 1 s), visited often enough to get hits, and whose freshness need allows minutes of delay.
2. Move the calculation out of the controller into a service, without changing it. The page, the export and the cache source must all call the same code.
3. Create `app/Services/Reports/Sources/YourReportSource.php`. Extend `DateRangeSource`, or implement `CacheableReport`:
   * `normalize()` must parse filters exactly as the controller does and return only what affects the figures;
   * `compute()` calls the service and returns plain arrays, collections or `stdClass`.
4. Add it under `reports` in `config/report_cache.php`:
   * `scope: staff` if anything in the result depends on the viewer;
   * `weight: heavy` if a run takes more than a couple of seconds;
   * **`warm.enabled: false`** until validated.
5. In the controller call `$cache->fetch('your-key', $filters, app('currentStaffUser')?->id)`, and add `<x-report-cache-status :meta="$cacheMeta ?? null" />` to the view.
6. Leave exports, print and email on the live calculation.
7. Add a test comparing the cached and live results. Run the comparison once against real data, read-only (section 8).
8. When the calculation logic changes later, bump `calc_version`.

---

## 8. Verification

**Phase 2.3 (8 Dec 2026):** `php artisan test` runs **130 tests, 818 assertions, all passing** (about 15 s). New since Phase 2.2:

* `SensitivePathsTest` (11 cases): `/.env`, `/.git/config`, `/composer.json`, `/storage/logs/laravel.log`, `/config/database.php`, private storage and traversal variants are never served, and no marker or secret text appears.
* 3 preflight tests: Quinos charsets WARN / PASS / NOT VERIFIED, with the connection settings unchanged; the default admin password (WARN outside production, FAIL when active in production, WARN when inactive, PASS once changed, password never printed); the `settings` object of the JSON.

The other Phase 2.3 results (cross-process integration, scheduler loop, deploy-script logic, backup and restore) and everything NOT VERIFIED are in section 5.2.

**Automated tests (Phase 2.2):** `php artisan test` runs **116 tests, 724 assertions, all passing** (8 Dec 2026, about 14 s). The new file is `ReportCacheSafetyTest` (15 tests). Every database is in-memory SQLite, the Quinos probe is a fake, and no Docker command is run:

| Area | What is tested |
|---|---|
| Fail-safe | a long-running own query pauses background work, visitors are still answered, and work resumes when it ends; a Quinos outage keeps background work paused even after every record has expired (24 h), and it resumes when Quinos returns; the monitoring JSON shows `paused` |
| Foreground admission | with every heavy slot held by another process, a cold heavy visit gets "busy, retry" and **no query starts**; light reports are unaffected; a freed slot lets the next visit calculate; a visitor waits briefly for a slot; the slot is released when the calculation fails |
| Bounded retries | `retryAfter` is clamped to 1–60 s; 3 automatic retries; JSON 503 with `Retry-After`; the page offers "Check now" and a manual message; `Cache-Control: no-store` |
| Preflight | PASS on a healthy setup and **no write or calculation**; FAIL and exit 1 for Quinos unreachable, missing APP_KEY, debug in production, or a store on Quinos; WARN only for an unreadable process list, extra privileges, warming on, or out-of-range limits; heartbeat never seen / ok / expired |
| Redaction | the preflight (JSON and table) and the status JSON never contain APP_KEY, the DB, Quinos or SMTP passwords, even when a misconfigured value holding one ends up in a check's text; unit tests of the redactor |
| Permissions | the extended System Health tab needs `settings.reportCache` and shows no secret |

**Not verified in Phase 2.2:**
* Docker: images, Compose, `php-fpm -t` with the `${VAR:-default}` pool syntax, `scheduler.sh` in the container, the 127.0.0.1 binding, and the deploy scripts against real containers.
* The production Quinos version and grants.
* Production resource use.

**Automated tests (Phase 2.1):** `php artisan test` runs **101 tests, 620 assertions, all passing** (8 Dec 2026, about 12 s). Of these, 99 are in `tests/Feature/ReportCache`. `ExampleTest` now asserts that `/` redirects to `/welcome`; the route itself is unchanged. Both DB connections are in-memory SQLite: the tests refuse to run otherwise, send no mail, and use a fake Quinos probe (`tests/Support/FakeQueryProbe`).

Phase 2.1 adds `ReportCacheAdaptiveTest` (31 tests):

| Area | What is tested |
|---|---|
| Global limit | applies across every background trigger; visitors are unaffected; usage figures are reported |
| Classification | an isolated slow run does not change the class; too few samples and old runs are ignored; a slow report is elevated and uses the heavy slot; a moderate report warms only in heavy windows; a report is never made lighter than configured; critical reports are blocked in operating hours and allowed at 06:30 |
| Cooldown | starts after repeated failures; a manual refresh may still try; a success ends the streak |
| Slow source | slow pings pause warming (one ping per run); stale refresh of slower reports is paused; recovery warms one light report per run, then returns to normal; slow calculations mark the source slow and the sign ages out |
| In-flight protection | no duplicate cold calculation (preparation state, bounded wait, logged once); a waiting visitor gets the result as soon as it is stored; nothing is shown beyond `max_stale`; a held lock with a running marker gives the preparation state; a held lock without a marker still answers; an ended marker lets the visitor calculate |
| Liveness | a reconnect moves records to the new connection id; a server restart ends old records even with a reused id; an unavailable process list keeps slots closed until the record expires; a reclaim is conditional on the owner |
| Preparation page | the 503 page and its JSON |
| Budget | legacy entries are reported, adopted, and subject to the budget |
| Monitoring | heartbeat never-seen vs age 0 vs expired; JSON flags with no confidential data; the JSON reads no payloads (this test was checked to fail when payloads are read) |
| Preservation | report and export routes unchanged |

**A bug found by these tests, and fixed.** An old run of slow pings could mark the source slow again on every plan. A paused run never pinged again, so warming could have stayed paused for good. Slow signs are now dated when they are measured and never re-dated.

| Area | Tests |
|---|---|
| Correctness | cached data equals live data; ranges get distinct keys; input normalised; a `calc_version` bump invalidates |
| Scope and permissions | staff scope never shared; HTTP permission and "restrict today" apply with a warm cache; refresh needs both permissions; every management action needs `settings.reportCache`; guests are redirected |
| Lifecycle | stale refresh after the response; a failed refresh keeps the old data; failure recovery clears the notice; nothing shown past `max_stale`; history windows; freshness indicator on the page |
| **Global concurrency** | heavy background work one at a time across entries; light work limited to its slots; visitors never wait for slots; deferred stale refresh skips while heavy work runs and is logged once |
| **Lock expiry** | an expired lock with the query still running on Quinos does not start a duplicate (visitors get stale data); an unverifiable marker fails closed for background work, and after `max_query_seconds` a visitor calculates live without storing; an expired slot stays busy while its query runs; a crashed holder's slot is reclaimed |
| **--force** | bypasses freshness only; windows and slots still apply; `--allow-peak` needs `--report`, is refused with `--scheduled`, is audited, and the scheduler can never use it |
| **Limits** | payload limit (clamped minimum); per-report entry limit evicts the oldest; global budget shared across reports; over-budget; a held budget lock is respected; prune enforces limits but keeps live locks and markers; out-of-bounds config clamped |
| **Management** | every tab renders without calculating; per-report disable serves live and is audited, reset restores; policy bounds validated, only differences stored, tampered overrides still clamped; single-entry removal only within its report; safe prune audited and rate limited; no global clear; manual refresh explains a skip; cooldown; pause / resume |
| **Health** | Quinos down shown with error class only; the scheduler heartbeat; JSON counters with no hosts, credentials or names |
| **Preservation** | every report and export route keeps its name and URL; CSV exports never read the cache; bookkeeping sends no query to Quinos |
| Daily Reports, commands | as in Phase 1 (filters in keys, windows, EOD, pause, dry run, argument validation, prune scope) |

**Phase 2.1 checks against the local Quinos copy (loopback MariaDB on the development PC, not production), 8 Dec 2026 around 10:14 WIB.** No report was calculated.

* Quinos answered:

  | Statement | Result |
  |---|---|
  | `SELECT VERSION()` | `10.5.6-MariaDB`, 2.9 ms including connect |
  | `SELECT 1` (×3) | 0 ms each |
  | `SHOW PROCESSLIST` | 0.1 ms, 1 own connection visible |
  | `SHOW STATUS LIKE 'Uptime'`, `CONNECTION_ID()` | answered |

  Every statement was logged: 7 `SELECT`, 2 `SHOW`, **0 others**.
* `metrics()` (the code behind `reports:cache-status --json`) ran on the local app DB in 56 ms; its output is in section 4c. It found 2 legacy entries (25,361 bytes) not yet counted in the budget. The prune was **not** run.
* The management tabs were rendered against an in-memory app DB with preview sample rows: Overview 0.10 s; Policies, Configuration and Health 0.02–0.03 s. Quinos received 2 `SELECT`s. Screenshots were checked at 1440 px and 390 px, with no horizontal overflow.

**Against the local Quinos copy (loopback MariaDB on the development PC, not production; read-only session, app DB in-memory), Phase 2 run on 8 Dec 2026 at 09:29 WIB:**

* Every Quinos statement was logged: 20 `SELECT`, 1 `SHOW` (PROCESSLIST), **0 others**. That scratch session was also set `READ ONLY`, which MariaDB 10.5 accepts. The app itself relies on the account's SELECT-only grant.
* `CONNECTION_ID()` was read; the heavy slot was taken and a second attempt was refused; a console refresh of Daily Hour went through the slot and left no marker behind.
* Timings in that run:

  | Report | Cold | Hit |
  |---|---|---|
  | Dashboard | 14.52 s | 0.02 s (full page) |
  | Daily Hour | 0.11 s | 0.02 s |
  | Daily Category | 0.10 s | — |

  All six management tabs rendered in 0.02–0.05 s.
* A regression run of every non-report page plus the light Daily Reports: 0 failures. Heavy report pages were **not** re-run during operating hours, to keep load off Quinos; Phase 2 changed no report controller. The Phase 1 checks (identical output, byte-identical Excel exports) still apply.
* Screenshots were checked: desktop, phone width (390 px), and dark mode. The Policies form was checked with Alpine running: toggle, live "= 2 min" label, interval disabled with its value kept. Before Alpine loads, the checkboxes are rendered server-side with their real state.

**Not measured:** production hit rates and access frequency (section 1.2), and a production-scale budget. Use System Health and `--json` after a few days.

---

## 9. Known limitations and next phases

* **Queries are never cancelled.** The app does not use `KILL`, and the read-only account cannot. The in-flight markers stop *duplicates*, but a slow query still runs to completion.
* **Connection ids.** An id that Quinos lists is always treated as running, even if another session of the same account reused it. This can delay background work (fail closed), never duplicate it. A server restart is detected through the server start time.
* **Process list unavailable.** Since Phase 2.2, **all** background work is paused until Quinos can be checked again; it no longer resumes when records expire. Visitors calculate live, without storing, once a record is older than `max_query_seconds`.
* **Process exit during a calculation.** If PHP dies mid-calculation (for example at the FPM `request_terminate_timeout`), the marker stays until Quinos no longer lists its connection, which normally happens at once.
* **Preparation page.** A visitor who opens an uncached range that another process is calculating sees "being prepared" (with auto-retry) instead of starting a duplicate query. This is new behaviour, on cold misses only.
* **Adaptive classification is history-based and per process.** It reacts after `min_samples` slow calculations, not instantly: a report that becomes slow is protected from its third slow run onwards. Visitors' cold calculations are not limited by it, as before caching.
* **Host resources are not measured.** There are no RAM, CPU or container metrics. System Health shows this request's PHP memory, OPcache and the FPM pool's limit-based ceiling, each labelled with its scope. Use `docker stats` for containers.
* **Visitors and slots.** Since Phase 2.2, cold visits to **heavy or critical** reports share `foreground_heavy_slots` (2). The next visitor waits up to `foreground_wait_seconds` (10 s), then gets the "busy, retry" page (3 automatic retries, then a manual "Check now"). Light and moderate reports are not limited. Stale data within `max_stale` is still shown at once.
* **Stale refreshes use a worker.** A stale refresh occupies one PHP-FPM worker after the response, for as long as the calculation takes.
* **Legacy entries until the next prune.** Entries without `:meta` are counted in the budget only after the next prune (nightly at 03:40, or Prune now). Until then they are shown as "not yet counted". Production has not been checked for them.
* **Docker not verified.** The checklists in 5.0 to 5.2 and the PowerShell scripts have not been run against containers. The deploy scripts' logic was tested with a stand-in for the Docker CLI only. Production readiness is **NOT READY** until the 5.2 checklist has run on the host.
* **Credentials in git history.** Phase 2.2 removed the passwords from `docker-compose.yml` and bound MySQL to 127.0.0.1. The old value stays in git history (19 commits, 16 pushed) until it is rotated (sections 5.0 and 5.2).
* **Maintenance window during a deployment.** Because of the bind mount and `validate_timestamps=0`, the deploy scripts keep the site in maintenance mode (503) from before the merge until the new PHP-FPM has passed its checks (section 5.2, [opcache-deployment.md](opcache-deployment.md)).
* **Rate limits elsewhere.** The other `throttle:N,1` routes in the app (login, change password, email report, run schedule) still share one counter per IP address. That is outside this change.
* **No Zabbix integration (scope change, 9 Dec 2026).** Zabbix integration is no longer part of this project or its roadmap. Removed: the collector script `scripts/report-cache-monitor.ps1`, its scheduled task and metrics file, the item and trigger definitions, the template plan and the setup steps. The app is monitored from inside itself (System Health, `reports:cache-status --json`, `reports:cache-preflight`, section 4c). The standalone Zabbix installation already on the server (port 8080) is a separate system: it was not changed. `deploy-preflight.ps1` still fails if `docker-compose.yml` publishes port 8080, and the post-deploy check in 5.2 still confirms that `http://localhost:8080` answers.
* **Not built yet:**
  * snapshots for closed periods;
  * Summary Sales `voidPayments` optimisation (1.6);
  * Activity Log query profiling;
  * a `sales.index` decision (1.4).
