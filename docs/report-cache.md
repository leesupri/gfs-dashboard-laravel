# Smart Report Cache

Status: **pilot**. Six reports are cached: Dashboard, Summary Sales, and the four Daily Reports (Daily Category, Daily Hour Sales, Daily Item Count, Activity Logs). Every other report behaves exactly as before.

The cache stores the *calculated data* of a report: the arrays the controller passes to the view. It never stores rendered HTML, and it does not touch exports or print. Entries, locks and run history live in the **application database** (`db_gfs_dashboard`). Nothing is ever written to the Quinos database, which remains read-only.

---

## 1. Report inventory and classification

Measured on 8 Dec 2026 against the real Quinos database (read-only). The app DB was replaced by in-memory SQLite. "Day" means 2026-10-31 and "month" means October 2026. The times are full HTTP render times. **Quinos q** is the number of queries sent to Quinos per page.

| Route | Day | Month | Quinos q | Classification |
|---|---:|---:|---:|---|
| `summarySales.index` | 5.8 s | 5.9 s | 29 | **Cached (pilot)**: heavy |
| `reports.activityLog` | 4.5 s | 4.5 s | 3 | **Cached**: on-demand, heavy (per filter and page) |
| `sales.index` | 1.1 s | 1.6 s | 4 | Candidate: needs review (invoice list, drill-down) |
| `dashboard` | 1.0 s | 1.1 s | 8 | **Cached (pilot)**: light, most visited |
| `reports.orderBoard` | 0.66 s | 0.78 s | 3 | Live: operational board, must be current |
| `reports.physicalStockCountSummary` | 0.09 s | 0.58 s | 2 | Live |
| `reports.consumptionDetailInvoice` | 0.11 s | 0.44 s | 1 | Live |
| `reports.salesForecast` | 0.35 s | 0.37 s | 3 | Live |
| `reports.consumptionWarehouse` | 0.10 s | 0.24 s | 1 | Live |
| `reports.recipe` / `reports.recipe-board` | 0.23 s / 0.17 s | same | 1 / 8 | Live (large HTML, fast query) |
| `reports.dailyHour`, `dailyCategory`, `dailyItemCount` | ≤0.17 s | ≤0.22 s | 1–2 | **Cached**: on-demand, light (Daily Reports group) |
| `itemSales.index`, `noSales.index`, `reports.noSalesReceiptDetail` | ≤0.16 s | ≤0.16 s | 1–3 | Live |
| Void reports (`void`, `voidCheck`, `voidCheckDetail`, `voidPayment`, `preOrderVoid`) | ≤0.11 s | ≤0.12 s | 1 | Live |
| Purchase, transfer, waste, production, market list, cashier shift, opening day | ≤0.09 s | ≤0.09 s | 1–3 | Live |
| All `*.export`, `print.*` routes | — | — | — | **Never cached**: must reproduce the exact current figures |
| Settings, staff, security, stock counts, tickets, page log, report schedule, cost alert | — | — | — | **Never cached**: not report calculations / have writes |

Why these: Dashboard is the most visited and Summary Sales the heaviest. The Daily Reports group was added on request (8 Dec 2026). Its Activity Log is slow (4.5 s), but Daily Category, Daily Hour and Daily Item Count already take only about 0.1–0.2 s. For those three, caching mainly removes repeat queries on Quinos; the page is not noticeably faster. Every report under about 0.4 s gains little, and each registration adds risk.

The four Daily Reports use the `on-demand` strategy: they are cached when visited and never pre-loaded.
* **Daily Item Count**: the category and item-search filters are part of the key.
* **Activity Log**: each filter combination and each page of 100 rows is a separate entry, and the paginator is rebuilt for the current request.
* **Excel exports** of these reports always calculate live.

Summary Sales bottleneck: `voidPayments` takes about 2.8 s of the 5.8 s, and `sectionRevenue` about 0.5 s. A SQL optimisation of `voidPayments` would help every Summary Sales visit, including exports and the emailed report. It is a separate change and is **not** part of this work.

---

## 2. How it works

```
Controller → ReportCacheManager::fetch(report, filters, staffId)
              │
              ├─ cache off / report not registered → calculate live (exactly the old behaviour)
              ├─ entry fresh       → return it (no Quinos queries)
              ├─ entry stale       → return it marked "stale", refresh after the response is sent
              ├─ entry missing / past max_stale
              │                    → per-key lock → calculate once → store → return
              └─ store unreachable → calculate live (the page still works)
```

* **Registry** (`config/report_cache.php` → `ReportCacheRegistry`). Only reports listed there are cached. Each one names a *source* class implementing `App\Services\Reports\Contracts\CacheableReport`. The source must call the same calculation code the page uses.
* **Keys** (`ReportCacheKey`):

  ```
  gfs:report:v{schema}:{report}:c{calc_version}:{sha256(report, calc, schema, scope, timezone, normalised filters)}
  ```

  Raw filter values never appear in a key. Filters are normalised the same way the controller parses them, so `2026-10-31` and `2026-10-31 00:00` share one entry.
* **Scope**. `global` is safe for these two reports because the route permission and the "restrict today" rule run *before* the controller, on every request, whether or not the data is cached. A report whose figures differ per staff member must use `scope: staff`, which keeps a separate entry per staff ID.
* **Freshness windows**. A range that includes today uses `current`: Dashboard is fresh for 10 min and may be shown stale up to 30 min after that; Summary Sales 15 / 45 min; the Daily Reports 5 / 15 min. A range entirely in the past uses `history`: 6 h fresh, 24 h stale.
* **Stale refresh** uses Laravel's `defer()`. The response is sent first and the PHP-FPM worker then recalculates. No queue worker is needed, because this app runs with `QUEUE_CONNECTION=sync`.
* **Locks**:
  * Each key has a calculation lock. Concurrent requests for the same uncached report wait up to 30 s for the first one's result instead of all querying Quinos.
  * Scheduled warming holds a global lock, so only one report is warmed at a time across both containers.
  * Manual refresh has a 60 s cooldown per entry.
* **Failures**. If a refresh fails, the previous result keeps being shown with a "Refresh failed" notice until it passes `max_stale`. The error saved in run history is only "Database error {code}" or the exception class, never SQL, bindings or report contents.
* **Limits**. A result over 1 MB is returned but not stored. Pruning keeps at most 200 entries per report.

### Files

| Area | Files |
|---|---|
| Config | `config/report_cache.php`, `config/cache.php` (store `reports`) |
| Core | `app/Services/Reports/` (`ReportCacheManager`, `ReportCacheRegistry`, `ReportCachePolicy`, `ReportCacheKey`, `ReportCacheResult`, `ReportCacheWarmer`, `Contracts/CacheableReport`, `Sources/*`) |
| Calculation moved out of controller (unchanged logic) | `app/Services/DashboardReport.php` |
| Controllers | `DashboardController`, `SummarySalesController::index` (export unchanged), `ReportCacheController` (manual refresh) |
| Commands | `app/Console/Commands/{WarmReportCache, ReportCacheStatus, PruneReportCache, PauseReportCacheWarming}.php` |
| UI | `resources/views/components/report-cache-status.blade.php` (status line on the two report pages), `resources/views/settings/report-cache/index.blade.php` (management page) |
| Monitoring | `app/Services/Reports/ReportCacheMonitor.php` (page, `reports:cache-status`, `--json`) |
| DB | `database/migrations/2026_12_08_000002_create_report_cache_tables.php`, `app/Models/ReportCacheRun.php` |
| Tests | `tests/Feature/ReportCache/*`, `tests/Support/*` |

---

## 3. Commands

| Command | What it does |
|---|---|
| `php artisan reports:cache-status` | Switches, store reachability, which report weights may warm right now, and per report: state of today's entry, size, calc time, today's hit / stale / miss counts, last run. Calculates nothing. |
| `php artisan reports:cache-status --json` | The same as one line of JSON counters, for external monitoring (see section 4b). |
| `php artisan reports:warm-cache --dry-run` | Shows what a warming run would do and why. Executes nothing. |
| `php artisan reports:warm-cache` | Warms the reports that are due, one at a time. Options: `--report=dashboard`, `--date=YYYY-MM-DD` (not in the future), `--force` (ignore "due" and processing windows; still one at a time). Naming a report with `--report` also works when its scheduled warming is off. |
| `php artisan reports:prune-cache [--dry-run]` | Deletes expired entries and locks from `report_cache*`, enforces the per-report entry limit, and removes run history older than 30 days. It never touches Laravel's own `cache` table, sessions, the Cost Alert duplicate guard or the scheduler's overlap records. |
| `php artisan reports:cache-pause` / `--resume` | Pauses or resumes *scheduled* warming. Caching on page visits continues. Each change is written to the staff audit log. |

`reports:refresh-snapshots` is **not built yet**: snapshots are a later phase.

### Schedule (`routes/console.php`)

```php
Schedule::command('reports:warm-cache --scheduled')->cron('5-55/10 * * * *')->withoutOverlapping(20);
Schedule::command('reports:prune-cache')->dailyAt('03:40')->withoutOverlapping();
```

With `REPORT_CACHE_WARMING=false` (the default), the warm entry starts, logs "warming off", and does nothing.

Processing windows (Asia/Jakarta):

| Window | Time | Light reports | Heavy reports |
|---|---|---|---|
| pre_open | 06:00–08:30 | yes | yes |
| operating | 08:30–18:00 | yes | no |
| evening | 18:00–23:30 | yes | only once today's EOD is closed in Quinos (`tbl_daily_procedures.closedBy_id`) |
| other hours | 23:30–06:00 | no | no |

Summary Sales (heavy) has scheduled warming switched **off** in the pilot. Its pages are still cached when visited.

---

## 4. Permissions

* Viewing a cached report needs exactly the same permission as before (`dashboard`, `summarySales.index`). The "restrict today" rule still applies.
* The **Report Cache Management** page, its Clear and Pause actions, the **Refresh** button and `POST /reports/cache/refresh` all need the new permission **`settings.reportCache`**. Refresh also needs permission for the report itself. No one is granted it automatically: grant it in Security Settings to the few people who need it.
* Every refresh, clear, pause and resume is written to the staff audit log (`report_cache.refresh`, `.clear`, `.pause`, `.resume`). The actions are rate-limited to 10 requests per minute.

---

## 4b. Report Cache Management page (monitoring)

**Settings → Report Cache** (`/settings/report-cache`). It needs the `settings.reportCache` permission.

* **Status tiles**:
  * caching on/off;
  * scheduled warming on/off/paused, with a Pause / Resume button. The button is shown only when warming is on or paused, and each change is audited;
  * cache store reachability, with the number and size of stored entries;
  * the processing window right now and which report weights may warm in it.
* **One card per registered report**:
  * **Today and yesterday entries.** Each shows its state: Fresh, Stale, Expired, Not cached, or Refresh failed with the error. Also when it was calculated, how long the calculation took, its size, and the fresh/stale window.
    * **Refresh** recalculates now. It needs the report's own permission, has the 60 s cooldown and is audited.
    * **Clear** removes that entry; it is recalculated on the next visit, and the action is audited.
  * **Served from cache today**: the share of visits served from the cache, with the fresh, stale and calculated counts.
  * **Last 7 days**: the same counts per day.
  * **Last 24 hours**: calculations (ok / failed), average and maximum calculation time, the last failure, and stored entries.
  * **Clear all entries**: removes every stored date range of that report, after a confirmation. It is audited. Usage counters and history are kept.
* **Calculation history**: every calculation, skip and failure from `report_cache_runs`, filterable by report, status and trigger, 25 per page. Triggers: page visit, background refresh, manual refresh, scheduled warm, console.

The page never calculates a report. Before the migration is run, it still opens and says the store is unreachable.

**Extending it.** All numbers come from `App\Services\Reports\ReportCacheMonitor`:

| Method | Gives | Used by |
|---|---|---|
| `overview()` | the system-wide switches and store status | the page, the command |
| `report()` / `reports()` | everything per report | the page, the command |
| `metrics()` | the flat JSON | `--json` |

To show something new, add it to the monitor, then render it in `resources/views/settings/report-cache/index.blade.php`. The CLI and JSON can use it without further changes. A newly registered report (section 7) gets its card automatically.

**External monitoring (Zabbix).** Example of the `--json` output:

```json
{"time":"2026-12-08T07:46:00+07:00","enabled":1,"warming":0,"paused":0,"store_reachable":1,"entries":2,"bytes":11264,
 "reports":{"dashboard":{"state":"fresh","age_seconds":42,"calc_ms":14300,"bytes":2765,"refresh_failed":0,
   "hit":2,"stale":0,"miss":2,"cache_ratio":0.5,"runs_24h_success":2,"runs_24h_failed":0,"runs_24h_avg_ms":14350,"runs_24h_max_ms":14400}}}
```

A Zabbix agent can read it with:

```
UserParameter=gfs.reportcache,docker exec gfs_app php artisan reports:cache-status --json
```

Use dependent items with JSONPath, for example `$.store_reachable` or `$.reports.dashboard.runs_24h_failed`. The output holds counts and timings only, never report figures. No Zabbix configuration was changed.

## 5. Deployment

Nothing here was migrated, committed or deployed automatically.

1. Deploy the code.
2. **Check the migration target before migrating.** The migration uses `Schema::connection('mysql')` and refuses to run if that connection points at the same host and database as `reports_mysql`. Check in the app container:
   ```bash
   docker exec gfs_app php artisan tinker --execute="echo config('database.connections.mysql.database');"   # expect db_gfs_dashboard
   docker exec gfs_app php artisan migrate --pretend
   ```
3. Run the migration yourself: `docker exec gfs_app php artisan migrate`. It creates `report_cache`, `report_cache_locks` and `report_cache_runs` in `db_gfs_dashboard`.
4. `.env` (both containers share it):
   ```
   REPORT_CACHE_ENABLED=true
   REPORT_CACHE_WARMING=false     # turn on after reviewing a few days of reports:cache-status
   ```
   Then run `php artisan config:clear`. That clears only the config cache, **not** `cache:clear`.
5. Check with `php artisan reports:cache-status` and `php artisan reports:warm-cache --dry-run`.

Until step 3 is done, the cache store is unreachable and both reports calculate live. This is covered by a test. Each visit to the two pages then writes a few `Report cache … failed: QueryException: Database error …` warnings to `laravel.log`, without SQL text. To deploy the code before migrating, set `REPORT_CACHE_ENABLED=false` until the migration is done.

## 6. Rollback

* **Instant, no deploy:** set `REPORT_CACHE_ENABLED=false` and run `php artisan config:clear`. Both reports calculate live and the status line disappears.
* **Stop background work only:** `php artisan reports:cache-pause`, or `REPORT_CACHE_WARMING=false`.
* **Remove the tables:** `php artisan migrate:rollback --step=1`. Do this only if this migration was the last batch; check with `php artisan migrate:status`. Never use `migrate:fresh`, `db:wipe` or `cache:clear`.
* **Full code revert:** revert the files listed in section 2. `DashboardReport` holds the exact calculation that used to be in `DashboardController`.

---

## 7. Registering another report

1. **Measure first.** Only register a report that is slow (more than about 1 s) *and* visited often enough to get cache hits.
2. Move the calculation out of the controller into a service, without changing it. The page, the export and the cache source must all call the same code.
3. Create `app/Services/Reports/Sources/YourReportSource.php`. Extend `DateRangeSource` for start/end filters, or implement `CacheableReport` yourself if the report has more filters:
   * `normalize()` must parse filters exactly as the controller does and return only what affects the figures;
   * `compute()` calls the service and must return plain arrays, collections or `stdClass`.
4. Add an entry under `reports` in `config/report_cache.php`. Choose:
   * `scope: staff` if anything in the result depends on who is looking;
   * `weight: heavy` if a run takes more than a couple of seconds;
   * `warm.enabled: false` until reviewed.
5. In the controller:
   ```php
   $report = $cache->fetch('your-key', $filters, app('currentStaffUser')?->id);
   ```
   Add `<x-report-cache-status :meta="$cacheMeta ?? null" />` to the view.
6. Leave exports, print and email on the live calculation.
7. Add a test comparing the cached result with the direct calculation. Run it once against real data, read-only, the same way as the verification in section 8.
8. When the calculation logic changes later, bump `calc_version`. Old entries are then ignored and age out.

---

## 8. Verification done for the pilot

**Automated tests:** `php artisan test tests/Feature/ReportCache` runs 40 tests. They use in-memory SQLite for both connections, refuse to run otherwise, and never send mail.

| Area | Tests |
|---|---|
| Correctness | cached data equals live data; different ranges get different keys; input is normalised; a `calc_version` bump invalidates entries |
| Scope and permissions | staff scope is never shared; the HTTP permission check still applies with a warm cache; "restrict today" still applies; the refresh route needs both permissions and is audited; the Refresh button is hidden without permission |
| Lifecycle | stale entries are refreshed after the response; a failed refresh keeps the old data with a notice; nothing is shown past `max_stale`; history windows are used for past ranges |
| Concurrency | a request waits for a running calculation and does not store a duplicate; warming takes one report at a time; a second warming run waits for the global lock |
| Limits and safety | oversized results are not stored; incompatible entries are dropped; an unavailable store falls back to live figures; run history holds timings only |
| Management page | needs its own permission and never calculates; shows entries, usage and history; works before the migration; clearing one or all entries is audited and keeps counters; pause/resume is audited; `--json` holds no report figures |
| Daily Reports | all four registered on-demand with their page permission; filters normalised as the controllers do and part of the key; one calculation per filter combination; Refresh keeps the entry's filters and ignores unknown ones |
| Commands | windows and EOD; heavy reports skipped during operating hours; pause; master switch; dry-run executes nothing; argument validation; prune removes only report-cache records (the Cost Alert guard, app settings and Laravel's cache table survive); status calculates nothing |

**Against real Quinos (read-only, app DB in-memory):**

* The old `DashboardController` output and the cached output (both just calculated and read back from the store) are identical for a day and a month. Summary Sales `all()` output and the cached output are identical for a day and a month.
* A query listener on `reports_mysql` saw zero non-SELECT statements during page visits, cache fills, a stale refresh and the warm command.
* Timings on 8 Dec 2026, same run, same machine. Quinos was much slower that morning than during the baseline, so compare within the run only:

  | | Dashboard | Summary Sales |
  |---|---|---|
  | Cold (miss: calculate + store) | 14.4 s, 8 queries | 28.6 s, 29 queries; the same as calculating directly (28.6 s), so storing adds no measurable cost |
  | Fresh hit | about 1 ms, 0 queries | about 1 ms, 0 queries |
  | Stale hit | — | about 2 ms, 0 queries before the response; the refresh after it took 29 s |

  Stored entry sizes: Dashboard 4–11 KB; Summary Sales 54 KB (day) and 116 KB (month).

  The page itself still renders its HTML on a hit (roughly 0.1 s for a typical page in the baseline). These numbers cover the data part only.

* **Daily Reports**: each old controller (taken from git) was compared with the new cached controller on real data, both just calculated and read back from the store. Cases:
  * Daily Category and Daily Hour, for a day and a month;
  * Daily Item Count, for a day, a month, and a month with a category and search filter;
  * Activity Log, for page 1, page 2, a search on page 3, and an employee filter with an invalid page number.

  All 11 cases produced identical view data, including the Activity Log pagination links. The Excel sheets of the three exported reports were byte-identical. There were 0 non-SELECT statements. Calculation time was the same as before (Activity Log about 4.5 s; the others 0.08–0.15 s). A cache hit takes about 1–2 ms with 0 Quinos queries.

**Not yet measured:** production hit rates. Use the hit / stale / miss counts in `reports:cache-status` after a few days.

---

## 9. Known limitations and next phases

* **Queries cannot be cancelled.** The Quinos MySQL version (5.0) has no per-query timeout, so a slow calculation keeps running even after the lock lease expires.
* **Stale refreshes use a worker.** A stale refresh occupies one PHP-FPM worker after the response, for as long as the calculation takes (around 6 s for Summary Sales normally).
* **Cache size.** The first visit to a new date range is never faster. Arbitrary ranges are capped by the 200-per-report entry limit and `max_stale`.
* **Exports and print stay live.** Excel and print still calculate live. This is intentional, so their figures are always current.
* **Not built yet (later phases):**
  * snapshots for closed periods, with `reports:refresh-snapshots`;
  * a Zabbix template and the agent configuration (the `--json` output is ready for it, see section 4b);
  * a faster Activity Log query: the first visit to each page and filter still takes about 4.5 s, and it has not been profiled which of its queries is slow.
