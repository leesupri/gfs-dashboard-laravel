# Smart Report Cache

Status: **Phase 2** (concurrency protection, resource limits, management console, health monitoring). Six reports are cached: Dashboard, Summary Sales, and the four Daily Reports (Daily Category, Daily Hour Sales, Daily Item Count, Activity Logs). Every other report behaves exactly as before.

The cache stores the *calculated data* of a report: the arrays the controller passes to the view. It never stores rendered HTML, and it does not touch exports or print. Entries, locks and run history live in the **application database** (`db_gfs_dashboard`). Nothing is ever written to the Quinos database, which remains read-only.

---

## 1. Report inventory and classification

### 1.1 Performance

Measured on 8 Dec 2026 against the real Quinos database (read-only). The app DB was replaced by in-memory SQLite. "Day" means 2026-10-31 and "month" means October 2026. The times are full HTTP render times. **Quinos q** is the number of queries sent to Quinos per page.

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

### 1.2 Access frequency

Source: the app's own page log (`user_page_logs`), read with a read-only, aggregate-only query (counts per route; no names or URLs).

**The local database is not representative.** It holds one staff account, and all its visits are in the last 7 days: that is development and testing traffic. Locally the most visited routes were `reports.void` (79), `settings.reportSchedule` (53), `sales.index` (44), `summarySales.index` (44) and `dashboard` (29).

Run this on production before changing what is cached. It is read-only and returns counts only:

```sql
SET SESSION TRANSACTION READ ONLY;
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
| `dashboard` | medium | 8 aggregate queries | minutes | `dashboard` | **Cached**, light, the most visited; warming every 10 min when switched on |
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

### 2.1 Concurrency (Phase 2)

There are five entry points. All of them go through `ReportCacheManager::computeLocked()`:

| Entry point | Trigger | Waits? | Needs a background slot? |
|---|---|---|---|
| Cold page visit | `request` | yes, up to `lock_wait_seconds` for the same entry | no: a visitor is never refused |
| Stale refresh after the response | `stale-refresh` | no | **yes** |
| Manual Refresh button | `manual` | yes, for the same entry | **yes** |
| Scheduled warming | `schedule` | no | **yes** |
| `reports:warm-cache` by hand, with or without `--force` | `console` | no | **yes** |

Four layers, all in the app DB so they hold across the `gfs_app` and `gfs_scheduler` containers:

1. **Per-entry lock** (`{key}:lock`, lease `lock_seconds`). It stops two calculations of the same entry.
2. **In-flight marker** (`{key}:running`). It records the Quinos connection id (`CONNECTION_ID()`), host, pid and start time.

   A lock lease can run out while a MySQL 5.0 query is still running, because that version cannot cancel queries. **An expired lock is therefore not taken as proof that the query stopped.** Before calculating, the process checks the marker and asks Quinos (`SHOW PROCESSLIST`, this database user's own connections only) whether that connection still exists:
   * the connection still exists: background work skips; a visitor gets the previous figures marked stale, or a live answer that is not stored;
   * the connection is gone: the marker is dead and is removed;
   * Quinos cannot be asked: the marker is trusted until `max_query_seconds` (30 min).
3. **Background slots.** Background work needs a slot:
   * heavy reports have **one** slot (`gfs:report:slot:heavy`), so only one heavy background calculation runs at a time anywhere;
   * light reports have `background_light_slots` (default 2).

   No free slot means the work is **skipped and logged**, never queued: a refresh cannot pile up on Quinos. Each slot's holder records its Quinos connection id:
   * a slot whose holder's connection is gone (a crashed process) is reclaimed at once;
   * a slot whose lease expired while Quinos still shows the holder's connection stays busy.
4. **Warming-run lock** (`gfs:report:warm:global`, lease `warm_lock_seconds`). It allows one warming run at a time.

Repeated "skipped" stale refreshes of one entry are logged at most once a minute.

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
| `max_query_seconds` | 1800 | 300–7200 | slot lease; how long an unverifiable marker is trusted |
| `background_light_slots` | 2 | 1–4 | light background calculations at once (heavy: always 1) |
| `budget_lock_wait` | 5 s | 1–30 | how long a write waits for the budget check |
| `manual_cooldown` | 60 s | 10–3600 | between manual refreshes of one entry |
| `stats_retention_days` | 14 | 1–90 | hit / miss counters |
| `run_retention_days` | 30 | 7–90 | execution history |

How the budget is enforced (`ReportCacheBudget`):
* Accounting uses the small `:meta` record of each entry, never the stored values.
* The check and the write happen under one short lock (`gfs:report:budget`), so two containers writing at once cannot both pass the check and overshoot.
* If the lock cannot be taken within `budget_lock_wait`, the result is shown but not stored (run status `skipped`, "Budget check busy").
* A single result larger than the whole budget gets the run status `over-budget`.

With the defaults, the worst-case cache size is 128 MB of app-DB rows. Docker memory limits were not changed. Redis is not required.

### Files

| Area | Files |
|---|---|
| Config | `config/report_cache.php`, `config/cache.php` (store `reports`) |
| Core | `app/Services/Reports/` (`ReportCacheManager`, `ReportCacheRegistry`, `ReportCachePolicy`, `ReportCacheKey`, `ReportCacheResult`, `ReportCacheWarmer`, `Contracts/CacheableReport`, `Sources/*`) |
| Phase 2 core | `ReportCacheGate` (slots, markers), `ReportQueryProbe` (`CONNECTION_ID`, `SHOW PROCESSLIST`, `SELECT 1`), `ReportCacheBudget`, `ReportCacheLimits`, `ReportCacheTable`, `ReportCachePruner`, `ReportCacheOverrides`, `ReportCacheHealth` |
| Calculations moved out of controllers (unchanged logic) | `app/Services/{DashboardReport, DailyCategoryReport, DailyHourReport, DailyItemCountReport, ActivityLogReport}.php` |
| Controllers | `DashboardController`, `SummarySalesController::index`, `Daily*Controller`, `ReportController::activityLog` (exports unchanged), `ReportCacheController` (management page and actions) |
| Commands | `app/Console/Commands/{WarmReportCache, ReportCacheStatus, PruneReportCache, PauseReportCacheWarming}.php` |
| UI | `resources/views/components/report-cache-status.blade.php` (status line on report pages), `resources/views/settings/report-cache/index.blade.php` + `tabs/*.blade.php`, `.gfs-tabs` / `.gfs-meter` in `resources/css/theme.css` |
| Monitoring | `ReportCacheMonitor` (page, `reports:cache-status`, `--json`), `ReportCacheHealth`; the scheduler heartbeat listener is in `AppServiceProvider` |
| DB | `database/migrations/2026_12_08_000002_create_report_cache_tables.php`, `app/Models/ReportCacheRun.php`. Phase 2 adds **no** migration; its policy overrides use the existing `app_settings` table |
| Tests | `tests/Feature/ReportCache/*`, `tests/Support/*` |

---

## 3. Commands

| Command | What it does |
|---|---|
| `php artisan reports:cache-status` | Switches, store reachability, which report weights may warm now, and per report: today's entry, size, calculation time, hit / stale / miss counts, last run. Calculates nothing. |
| `php artisan reports:cache-status --json` | One line of JSON for external monitoring (section 4c). |
| `php artisan reports:warm-cache --dry-run` | Shows what a warming run would do and why. Executes nothing. |
| `php artisan reports:warm-cache` | Warms due reports, one at a time, within the processing windows and slots. Options: `--report=dashboard`, `--date=YYYY-MM-DD` (not in the future), `--force` (recalculate even if fresh, section 2.2), `--allow-peak` (audited operating-hour override, needs `--report`). Naming a report with `--report` also works when its scheduled warming is off. |
| `php artisan reports:prune-cache [--dry-run]` | Safe prune (`ReportCachePruner`): <br>• expired records and locks under the report-cache prefix;<br>• entries over `max_entries` or the budget;<br>• meta records without an entry;<br>• run history older than `run_retention_days`.<br>Never touches live locks, running markers, slot holders, Laravel's own `cache` table, sessions, the Cost Alert duplicate guard or the scheduler's overlap records. |
| `php artisan reports:cache-pause` / `--resume` | Pauses or resumes *scheduled* warming. Caching on page visits continues. Audited. |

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
| **Overview** | Tiles: caching on/off with the count of cached reports; scheduled warming with Pause / Resume; cache budget used, with a meter; the processing window now. One card per report: today and yesterday entries with state, age, calculation time and size, and Refresh / Clear; served-from-cache share today and the last 7 days; calculations in the last 24 h with average / max time; last successful calculation; last failure (links to history); Clear all entries of that report. |
| **Report Policies** | Per report: caching on/off; `current` and `history` fresh / max-stale (seconds, shown in min/h as you type); scheduled warming on/off and interval. Values changed from the configured default are highlighted, and **Reset to defaults** removes the override. Saving stores only the differences from config, in `app_settings` (`report_cache.overrides`), and audits old → new. Source, permission, scope and weight cannot be changed here. |
| **Cache Entries** | Every stored entry, newest first, filterable by report, 25 per page: filters, calculated at, state (fresh / stale / expired), calculation time, size, expires in. **Refresh** (same checks as the report page) and **Remove** for one entry (accepted only for a data key of that report; the audit log names it by a short hash). |
| **Execution History** | `report_cache_runs` filtered by report, status (success, failed, skipped, too large, over budget) and trigger. Failed runs expand to show the error, start time, filter-scope id and how it recovers. |
| **Configuration** | Effective limits with default and allowed range; **Safe prune** with a live preview and a Prune now button (audited); processing windows; environment switches. |
| **System Health** | Scheduler (last successful task and its age; "not seen" after 30 min); Quinos and app DB connection (`SELECT 1` round trip, or the error class and code); active calculations (live markers); payload usage per report against the budget; served-from-cache today; calculations in the last 24 h per report (count, average, max); the latest failed refreshes; Zabbix instructions. |

**Extending it.** Data comes from:
* `ReportCacheMonitor`: `overview()`, `reports()`, `entries()`, `metrics()`;
* `ReportCacheHealth::snapshot()`;
* `ReportCachePruner::plan()`.

Add the data there and render it in a tab partial (`resources/views/settings/report-cache/tabs/`). A newly registered report appears on every tab automatically.

## 4c. Health monitoring and Zabbix

`php artisan reports:cache-status --json` returns one line. It holds counts, timings and states only: no credentials, hosts, staff names or report figures (a test checks this). Example from the Phase 2 check, with `reports` trimmed:

```json
{"time":"2026-12-08T09:29:59+07:00","enabled":1,"warming":0,"paused":0,"store_reachable":1,"entries":3,"bytes":6216,
 "budget_bytes":134217728,"budget_used_pct":0,"scheduler_last_success_age":0,"quinos_ok":1,"quinos_ping_ms":0,
 "app_db_ok":1,"active_refreshes":0,"failed_24h":1,"hit_ratio_today":0.4,"reports":{…}}
```

Zabbix (not configured by this change):

```
UserParameter=gfs.reportcache.status,docker exec gfs_app php artisan reports:cache-status --json
```

The Zabbix agent user must be allowed to run `docker exec`. Suggested dependent items (JSONPath) and triggers:

| Item | Trigger |
|---|---|
| `$.scheduler_last_success_age` | > 1800 s: the scheduler has stopped |
| `$.quinos_ok`, `$.app_db_ok` | = 0: connection lost |
| `$.store_reachable` | = 0 |
| `$.failed_24h` | > 0: review Execution History |
| `$.budget_used_pct` | > 90: review entries or raise `budget_mb` |
| `$.active_refreshes`, `$.hit_ratio_today`, `$.reports.<key>.runs_24h_max_ms` | informational |

* **Polling.** Poll every 5 minutes or less often. Each call sends `SELECT 1` to both databases, plus `SHOW PROCESSLIST` only while a calculation marker exists. It never reads a Quinos report table.
* **Scheduler heartbeat.** A `ScheduledTaskFinished` listener stores the last task and its exit code. The command name is stripped of the PHP binary path.

---

## 5. Deployment

Nothing was migrated, committed or deployed automatically.

**Phase 2 on an installation that already has Phase 1** (migration `2026_12_08_000002` already run):

1. Deploy the code. **No new migration.** Overrides use the existing `app_settings` table.
2. Build the front-end assets (the tab bar CSS): `npm run build`, or deploy the built `public/build`.
3. In both containers run `php artisan config:clear`, then `php artisan view:clear`. **Not** `cache:clear`.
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
   Then `php artisan config:clear`.
5. Continue with steps 2–4 of the Phase 2 list above.

Until the migration has run, the cache store is unreachable and every report calculates live; a test covers this. Each visit then logs a short `Report cache … failed` warning without SQL. To deploy before migrating, set `REPORT_CACHE_ENABLED=false`.

## 6. Rollback

* **Instant, no deploy:** set `REPORT_CACHE_ENABLED=false` and run `php artisan config:clear`. Every report calculates live and the status line disappears.
* **One report:** Report Policies → switch caching off, or **Reset to defaults**. It is audited and takes effect on the next request.
* **Stop background work only:** Pause on the Overview tab, `php artisan reports:cache-pause`, or `REPORT_CACHE_WARMING=false`.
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

**Automated tests:** `php artisan test tests/Feature/ReportCache` runs **68 tests, 470 assertions, all passing** (8 Dec 2026, about 8 s). Both DB connections are in-memory SQLite: the tests refuse to run otherwise, send no mail, and use a fake Quinos probe (`tests/Support/FakeQueryProbe`). The whole project suite has 70 tests: 69 pass. The one failure is Laravel's stock `ExampleTest`, which expects `/` to return 200; `/` has always redirected to `/welcome`, so the failure is unrelated.

| Area | Tests |
|---|---|
| Correctness | cached data equals live data; ranges get distinct keys; input normalised; a `calc_version` bump invalidates |
| Scope and permissions | staff scope never shared; HTTP permission and "restrict today" apply with a warm cache; refresh needs both permissions; every management action needs `settings.reportCache`; guests are redirected |
| Lifecycle | stale refresh after the response; a failed refresh keeps the old data; failure recovery clears the notice; nothing shown past `max_stale`; history windows; freshness indicator on the page |
| **Global concurrency** | heavy background work one at a time across entries; light work limited to its slots; visitors never wait for slots; deferred stale refresh skips while heavy work runs and is logged once |
| **Lock expiry** | an expired lock with the query still running on Quinos does not start a duplicate (visitors get stale data); an unverifiable marker is trusted until `max_query_seconds`; an expired slot stays busy while its query runs; a crashed holder's slot is reclaimed |
| **--force** | bypasses freshness only; windows and slots still apply; `--allow-peak` needs `--report`, is refused with `--scheduled`, is audited, and the scheduler can never use it |
| **Limits** | payload limit (clamped minimum); per-report entry limit evicts the oldest; global budget shared across reports; over-budget; a held budget lock is respected; prune enforces limits but keeps live locks and markers; out-of-bounds config clamped |
| **Management** | every tab renders without calculating; per-report disable serves live and is audited, reset restores; policy bounds validated, only differences stored, tampered overrides still clamped; single-entry removal only within its report; safe prune audited and rate limited; no global clear; manual refresh explains a skip; cooldown; pause / resume |
| **Health** | Quinos down shown with error class only; the scheduler heartbeat; JSON counters with no hosts, credentials or names |
| **Preservation** | every report and export route keeps its name and URL; CSV exports never read the cache; bookkeeping sends no query to Quinos |
| Daily Reports, commands | as in Phase 1 (filters in keys, windows, EOD, pause, dry run, argument validation, prune scope) |

**Against real Quinos (read-only session, app DB in-memory), Phase 2 run on 8 Dec 2026 at 09:29 WIB:**

* Every Quinos statement was logged: 20 `SELECT`, 1 `SHOW` (PROCESSLIST), **0 others**. The session was also set `READ ONLY`.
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

* **Queries cannot be cancelled.** MySQL 5.0 cannot cancel a running query. The in-flight markers stop *duplicates*, but a slow query still runs to completion.
* **Connection ids.** Liveness is based on the Quinos connection id:
  * if Laravel reconnects in the middle of a calculation, the marker holds the old id;
  * MySQL can reuse ids after a restart.

  In both cases the worst outcome is one skipped background refresh, or one refresh started early. If `SHOW PROCESSLIST` is unavailable, the time limit decides.
* **Visitors are not slot-limited.** Cold visits to different entries calculate in parallel, exactly as before caching. The cache removes repeats; it does not queue visitors.
* **Stale refreshes use a worker.** A stale refresh occupies one PHP-FPM worker after the response, for as long as the calculation takes.
* **Budget accounting needs `:meta`.** Entries written before Phase 2 have no meta record. They are not counted (shown as "older" on Overview) and expire within their stale window.
* **Rate limits elsewhere.** The other `throttle:N,1` routes in the app (login, change password, email report, run schedule) still share one counter per IP address. That is outside this change.
* **Not built yet:**
  * snapshots for closed periods;
  * the Zabbix template and agent configuration;
  * Summary Sales `voidPayments` optimisation (1.6);
  * Activity Log query profiling;
  * a `sales.index` decision (1.4).
