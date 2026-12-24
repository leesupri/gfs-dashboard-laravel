# Phase 6C.2G: Routing migration and five-station configuration acceptance

Status: local development only, uncommitted, **awaiting review**.

What was done against the populated development database `db_gfs_dashboard`:

- The approved migration `2027_01_02_000001` was applied, on its own (Part 1).
- A fresh backup was taken first.

The MariaDB concurrency verification reset and migrated the disposable database `gfs_kitchen_conc_disposable` once, as
approved (2.3). Everything else in this phase ran on isolated SQLite copies, in the test suite or in scratch files. None
of the following was done against the populated database:

- no station, printer, rule or setting changed;
- no collector or integrity-check run;
- no other migration (the analytics index migration `2026_12_31_000002` is still pending);
- no permission granted;
- no `.env` change.

Quinos was only read (SELECT, local copy `db_gundaling`). Nothing was printed.

## Summary

| Part | Result |
|---|---|
| 1 Migration safety | Identities, switches and processes checked. A fresh backup was taken and verified (43 tables, 27,094 rows). Routing rules, stations and mappings were captured, and the `--pretend` SQL reviewed. `2027_01_02_000001` was applied alone (batch 29, 13 ms). Only the `migrations` table changed. Every kitchen table, rule, station, mapping, setting and work item is unchanged. |
| 2 Work-item concurrency | SQLite two-process test: 7 scenarios passed (2.2). **MariaDB** (approved single reset of `gfs_kitchen_conc_disposable`, 2.3): 65 rounds, 561 simultaneous calls, 588 expectations passed. 0 deadlocks, 0 unexpected errors, 0 duplicates, 0 lost responsibilities, 0 overwritten progress, 0 partial transactions, 0 leaked locks. **One defect found and fixed** (2.4): the builder recorded a station's old operating mode for up to one collector run after a change. |
| 3 Five-station preview | The approved structure was configured through the portal's own services on an isolated copy: five stations in Observation Only, the legacy printers, and the Gelato rules. The existing work items are unchanged. Applied prospectively, it leaves history alone. Back-dated, it places every 23 Dec line as intended. |
| 4 Decision workbook | An XLSX with 11 sheets (a Read Me plus the 10 requested), built with the portal's own `ExcelExport` (PhpSpreadsheet). Recommendations (blue) are kept separate from management decisions (amber, dropdown per station). Nothing is imported. |
| 5 Gelato rules | The bulk draft covers the **22** remaining Gelato modifiers plus the 3 already proposed: 25 follow-parent rules in one transaction. T.Skip is an instruction. Merchandise is excluded with its evidence kept. Snack, Frozen Food and Buffee Package B stay pending. The routing matrix now shows these modifiers as *Placed with parent line* instead of *Unassigned printer* (a display fix). |
| 6 Monitoring coverage UX | Overview and Analytics now show five separate things: collected data, live coverage, collector freshness, gaps and operating mode. The "1%" is explained as a share of **time**, not of orders. No calculation changed. |
| 7 Verification | Section 7. |

## Part 1. Migration safety (populated development database)

### 1.1 Before

The read-only snapshot was made with `p6c2g/mig.php snapshot`:

- **Identities and environment:** no identity problems; environment `local`; configuration not cached.
- **Safety switches:** collector, automatic detection, simulation and physical printing all **off**.
- **Last run:** collection run 39 (24 Dec 12:20:47). The 6C.2E second-check marker is present.
- **Pending migrations:** `2026_12_31_000002` (analytics indexes) and `2027_01_02_000001`.
- **Routing state:** 0 routing rules; 1 station (TEST-KDS, the acceptance test station); 3 station-printer rows; 0 printer settings.
- **Kitchen tables:** 42.
- **Processes:** no PHP process was running (no `artisan serve`, scheduler, collector or queue worker) and no scheduled
  artisan task. Only the user's Vite dev server was running. No process needed restarting, and none was started.

### 1.2 Backup

The backup is in `storage/app/kitchen-backups/20261224-phase6c2g-routing-responsibility/`:

- 42 kitchen tables plus `migrations`;
- 27,094 rows;
- SQL and JSON for each table, with a manifest (sha1 `3acd992b…`);
- verified with no problems.

### 1.3 Pretend SQL

```sql
-- five read-only guards: is this the application database, not a Quinos copy (tbl_sales, tbl_sales_lines, tbl_kitchen_orders, tbl_items, tbl_printers absent)?
alter table `kitchen_routing_rules` add `responsibility` varchar(12) null
alter table `kitchen_routing_rules` add `order_type` varchar(40) null
```

Both columns are added. Nothing is dropped or changed, and there is no backfill.

### 1.4 Column fit and NULL meaning

A new test, `RoutingResponsibilityTest::test_every_stored_responsibility_and_order_type_fits_its_column_and_null_keeps_its_meaning`,
checks:

- Every responsibility code the code can store fits `varchar(12)`. NULL means *preparation*; `information` (11
  characters) is the only non-null value stored. The test fails if a future code is longer than 12.
- An order type is cut to 40 characters.
- A preparation rule stores NULL in both columns, as every rule written before the migration does.

With the columns NULL, routing behaves exactly as it did before 6C.2F.

### 1.5 Apply and after

Command:

```text
php artisan migrate --database=mysql --path=database/migrations/kitchen/2027_01_02_000001_add_kitchen_routing_responsibility.php
```

Result: done in 13.07 ms, batch 29.

The comparison (`mig.php compare`) found:

- **Identities and switches:** identities, switches and runs are the same.
- **Pending:** only `2026_12_31_000002`; `2027_01_02_000001` is recorded in batch 29.
- **New columns:** `responsibility varchar(12) NULL` and `order_type varchar(40) NULL`.
- **Routing state:** routing rules (hash without the new columns), stations, station printers and settings are unchanged.
- **Kitchen tables:** no kitchen table content changed (`tables_changed: []`), so work-item snapshots are unchanged.
- **Backup check:** a verify run against the backup afterwards found only `migrations` different.
- **Activation:** no station or responsibility was activated.

The pending analytics index migration was left alone.

## Part 2. Work-item concurrency

### 2.1 What is tested

`WorkItemBuilder::sync()` runs as one transaction:

1. **Lock:** a locking read of the `kitchen_collector_state` row `work_items`, created if missing.
2. **Existence check:** a locking existence check of the pending lines in chunks of 500.
3. **Validation:** WorkItemIntegrity validates the rows.
4. **Insert:** plain INSERTs in chunks of 200.

Inside a collector cycle it is a savepoint.

### 2.2 Two-process round on isolated SQLite data (done)

**Setup.**

- Harness: `p6c2g/conc/worker.php` and `run.sh`.
- Each scenario starts from a fresh copy of a seed made from the post-migration copy of the populated database.
- The seed adds a GELATO station on printer 2 and maps asian #17 to MAIN.
- Cake is information-only at MAIN, and BAR is information-only at CAKE.
- 321 lines are left pending.

**Reference (one process).** 430 work items created (533 in all):

- 99 information-only;
- 23 with two printers on one station;
- 112 lines on several stations;
- 0 duplicates.

**Configuration.** WAL, `busy_timeout` 10 s, immediate transactions.

| Scenario | Result |
|---|---|
| R1 simultaneous first creation (2 builders) | a 430 / b 0. Equal to the reference row by row. |
| R2 interleaved, with a progress writer (gap 40 ms) | a 240 / b 190, in alternating cycles. Equal to the reference. 120 of 120 progress writes kept. |
| R3 failure half-way (injected before the second chunk) | Explicit `RuntimeException` and a full rollback. The waiting builder then created 430. Equal to the reference. |
| R3b state after the failure | Still 103 work items (no partial state). The next run is equal to the reference. |
| R4 lock timeout (lock held 6 s, `busy_timeout` 2 s) | Explicit `database is locked` PDOException after 2,254 ms. 0 rows added. The retry is equal to the reference. |
| R5 worker killed mid-transaction (after the first chunk) | The lock was released by the process exit. The waiting builder created 430. Equal to the reference. |
| R6 repeated requests after success (3 builders × 5) | 0 created. 90 of 90 progress writes kept. Equal to the reference. |

In every scenario:

- 0 duplicates (the unique key on line and station);
- 0 lost responsibilities (equal to the reference, including the information-only items and the multi-printer and multi-station lines);
- no partial state;
- no silent insert failure;
- no unexpected database error.

SQLite serialises writers, so this establishes the code's transaction discipline, **not** MariaDB's row locking.

### 2.3 MariaDB verification (approved and run 2026-12-24)

**Approval.** Exactly one reset and migration of `gfs_kitchen_conc_disposable` (option A). It was used once.

**Safety checks before the reset** (all passed; stop-on-failure in the harness):

| Check | Result |
|---|---|
| Earlier evidence | Archived to `archive-2026-12-24-before-phase6c2g/`: 106 files with a SHA-256 manifest, verified. `out/` is identical to its copy. |
| Server identity | `KCONC_EXPECTED_HOST` (supplied at run time, never printed) matches `@@hostname`. The same server, port, version and datadir as the development application database. |
| Database name | Exactly `gfs_kitchen_conc_disposable`. Other database names are refused in SQL. |
| Restricted account | USAGE globally. The privileges it needs on the disposable database only. No grant option, 0 grants elsewhere, 0 other databases visible. The MariaDB default `test` schema is the accepted exception: never used, refused in SQL, fingerprinted. The grant lines are parsed, never printed. |
| Objects | 71 tables, all made by the harness. 0 views, routines, triggers or events. |
| Data | Harness-owned (preparation record present). 18 staff accounts, all synthetic (`sim_*`). 0 references to other accounts. 0 `users` rows. |
| Fingerprints | Read-only, taken by a process without the test credentials: `db_gfs_dashboard` (74 tables), `db_gundaling` (133 tables and views), the `test` schema and `.env`. A second, independent snapshot of the application database was taken with `p6c2g/mig.php`. |

No account, privilege or other database was created, dropped or changed.

**Reset and preparation.**

- The inventory was repeated immediately before the reset: clean.
- `kconc.php reset` (with `KCONC_RESET_CONFIRM`) dropped the 71 tables. Afterwards there were 0 tables, views, routines, triggers or events; `check` confirmed the database was empty.
- `run.py all 6` then:
  - took its own baseline fingerprint;
  - created synthetic orders in the simulation's own SQLite files;
  - froze them (VACUUM INTO);
  - ran **every** application migration on the disposable connection only, including the kitchen folder, the pending analytics index migration and `2027_01_02_000001`;
  - copied the snapshot: 70 tables, 8,825 rows.
- No real customer or staff data was used. The builder rounds add synthetic lines cloned from the simulation's own lines:
  - description `WB synthetic <pattern>`;
  - Quinos ids from 95,000,000 up;
  - two synthetic printer assignments on the copy: PASTRY-KDS *information* at BAR, and GRILL-KDS *prepare* at HOT.

**Builder rounds** (new, `kconc-wb.php` and `phase_wb` in `run.py`).

- **Batches.** Each round appends a batch of 450 lines (630 placements, so four INSERT chunks) above the builder's cursor. The patterns run in turn:

  | Pattern | Placement |
  |---|---|
  | HOT | one required item |
  | BAR | one required item |
  | HOT+BAR | two required items |
  | PASTRY | required at PASTRY, information only at BAR |
  | HOT+GRILL | two printers, **one** required item at HOT |

- **Checks after every round.**
  - Every line is placed and nothing is missing.
  - There are no duplicates.
  - Each pattern is as configured.
  - Row by row, the batch equals the single-builder reference batch.
  - A lock probe (`FOR UPDATE NOWAIT` on the builder lock and on every work item of the round, plus the settings lock) confirms nothing is left locked.

| Round | What | Result (MariaDB) |
|---|---|---|
| R0 reference | One builder | 630 placed: 90 information only, 90 two-printers-one-station, 90 multi-station lines |
| R1 | 4 builders at once on the same new lines | One created 630, three created 0. Equal to the reference. |
| A1 | 8 builders at once on **one** new line | Created once (1 + 7 × 0) |
| R2 | 3 builders with limits 50/37/23 interleaving, and 2 stations recording progress on the R1 batch | 13 creating calls by 3 builders, together 630. 12/12 progress steps saved. R1 is unchanged. |
| R3 | The first builder fails before its 2nd INSERT chunk while a 2nd waits | Explicit injected failure, full rollback. The waiting builder created 630. |
| R3b | The same failure alone | 0 work items left (no partial transaction). The next run created 630. |
| R4 | The builder lock is held 8 s; the builder waits 2 s | Error 1205 after 3,025 ms (MariaDB checks each second). Nothing saved. The retry created 630. |
| R5 | A builder terminated (TerminateProcess) holding the lock, its first chunk written | The server rolled it back. The waiting builder finished 0.58 s after the kill and created 630. |
| R6 | 3 builders × 3 repeats after success, plus progress | 9 × 0 created. 6/6 progress steps saved. |
| A2 | Unrelated orders: 4 builders, 3 orders (9 lines) per call | 50 creating calls spread over all 4 builders. Every order placed once. |
| A6 | 4 collector cycles (lines collected and placed in **one** transaction, as `KitchenCollector::cycle`), 2 Monitor-feed builders and 2 stations at once | Every cycle saved its lines and work. 12/12 progress steps saved. Nothing duplicated. |
| A7 | BAR operating mode changed (Monitor Settings path, named settings lock) while 3 builders created work | One change saved. BAR work went *preparation* (132) → *acknowledgement* (48) exactly once in creation order. Every BAR item created after the change (fence: builder lock taken after the commit) has the new mode. HOT is unaffected. The restore recorded exactly 2 changes; existing work kept its mode. |
| A8 | A collector cycle reads first, then 6 s later places its lines from that older snapshot. Meanwhile another builder placed a batch and stations recorded progress on it. | The repeated collection re-placed the batch, **found all 84 existing placements and kept them**, and created only its own 14. 12/12 progress steps saved and untouched. |
| A13 | 6 simultaneous attempts to insert a second work item for one existing placement, while 3 builders create a batch | 6/6 refused by the unique key, no transaction left open. The batch was placed once. |
| S1 | One connection: lock timeout, then a failure halfway, then a success | 1205, then the injected error, then 630 created. The same connection, 0 open transactions, and session lock wait 2 s before and after every path. 450 lines still unbuilt after each failed path. |

**Earlier critical rounds** (rerun in the same run): Phase 4 preparation, Phase 5 recovery requests and authorisation,
the named settings lock, and Phase 6B collection, serving, idempotency, rollback and failures at commit. 50 rounds, all
passed.

**Totals.**

| Measure | Result |
|---|---|
| Rounds | 65 |
| Simultaneous worker calls | 561 |
| Timed results | 817 |
| Expectations | 588, all passed |
| Deadlocks | 0: per call (error 1213), retried, and `Innodb_deadlocks` |
| Lock timeouts | 5, every one in a round that provokes one (P4 F1 ×2, P5 F3, WB R4, WB S1) |
| Other database errors | 0 |
| Worker failures (missing, partial or late results) | 0 |
| Server lock counters, whole run | 430 row-lock waits, 51.4 s in total (about 120 ms each, mostly the deliberate holders) |
| Server lock counters, builder rounds | 158 waits, 18.9 s |
| Time, every timed call | median 55 ms, P95 180 ms, max 8.0 s (the 8 s holder) |
| Time, builder calls that ran | 233 calls: median 39 ms, P95 247 ms, max 6.1 s (A8's deliberate 6 s snapshot wait) |

**Audit** (all counters 0):

- work items duplicated: 0;
- lines without work: 0;
- pattern violations: 0;
- synthetic lines outside a registered batch: 0;
- orders without lines: 0;
- lost updates: 0 (375 progressed items checked);
- rows left by injected or timed-out transactions: 0;
- duplicate events (work items, recovery, service, overrides) and audit mismatches: 0.

The application's own read-only `kitchen:work-item-audit`, run on the disposable database, was **clean**: 8,520 work
items, 0 gaps, 0 malformed, 0 duplicates, 0 orphans.

**Before and after.**

- The run's own fingerprints and an independent pair taken around the whole task: `db_gfs_dashboard`, `db_gundaling`,
  `test` and `.env` are unchanged (`tables_changed []`).
- `mig.php`: the application database is identical to its state after the 6C.2G migration.
- The disposable database is **kept**: 74 tables, harness-owned, 25,518 rows.

**Self-tests.**

- The same rounds on a SQLite scratch copy: 408 calls, 512 expectations, PASS.
- The fail-closed self-test detected **16/16** sabotages (the 12 earlier plus 4 builder cases: a silent builder, a batch
  nobody placed, the audit counter, a missing required round).

### 2.4 Defect found and fixed: the builder used cached settings

**Found.** The A7 round, on its first SQLite self-test run, before the MariaDB run.

**What happened.** `WorkItemBuilder` took `KitchenSettings` from the container. That instance is scoped and caches its
rows for the life of the scope. In the scheduled collector, which runs its cycles in one process for about 50 s, a
station's operating mode changed by staff was therefore still recorded on new work until the process ended. This
contradicts the builder's own "fresh per run" rule.

**Evidence** (kept in `defect-builder-settings-cache/`): after the change was saved, 36 BAR items still recorded
*preparation*, and the mode flipped 7 times in creation order.

**Fix.** The builder reads a fresh `KitchenSettings` inside each run's transaction (one line).

**Regression test.** `WorkItemInsertionTest::test_a_long_running_builder_records_the_operating_mode_staff_changed_since_its_previous_run`.
It fails on the old line and passes with the fix.

**After the fix.** The self-test and then MariaDB showed exactly one transition, and every item after the fence has the
new mode. No second reset was needed.

**Not changed (for review).** Other collector-cycle services also read the scoped `KitchenSettings`, for example
detection thresholds. They may see a change up to one collector run late. This is outside the builder. It is noted as
a follow-up, not fixed here.

**Design boundary noted.** The builder's cursor (the highest placed line) assumes one writer of kitchen lines at a
time. The collector guarantees this with its run lock: `CollectorRunner`, `skipped_locked`. Two processes inserting
lines concurrently, each placing them in its own transaction, could leave a line below the cursor. The audit and
`kitchen:work-item-audit` would report it. This was not exercised, because it cannot happen with the run lock.

## Part 3. Five-station configuration preview (isolated copy)

The harness is `p6c2g/five.php <seed> <out> prospective|backdated`.

**Isolation.**

- The seed is a fresh read-only copy of the populated database taken after the migration: 42 tables, 27,052 rows,
  964 work items.
- Every connection is SQLite, and the script refuses otherwise.
- Queries to other connections: 0.
- Everything goes through the portal's own services (StationService, KitchenSettings, PrinterClassification,
  RoutingRuleService and the routing matrix bulk form), as a manager would use them.

**Steps on the copy.**

1. A reviewer account is created on the copy only.
2. The acceptance test station TEST-KDS is set inactive, with a reason.
3. The five stations are created, previewed and applied, and set to Observation Only one by one:

   | Station | Code | Printer (prepare) | Preview | Mode |
   |---|---|---|---|---|
   | Main Kitchen | MAIN | KITCHEN PRINTER #1 | resolves `ROUTING_UNMAPPED_PRINTER` #1; no warning | Observation only |
   | Pizza | PIZZA | PIZZA PRINTER #12 | resolves #12 | Observation only |
   | Beverage Bar | BAR | BAR PRINTER #5 | resolves #5 | Observation only |
   | Cake & Dessert | CAKE | cake printer #14 | resolves #14 | Observation only |
   | Gelato Bar | GELATO | none: routing rules on BILL PRINTER #2 | nothing raised | Observation only |

4. asian printer #17 and Western Printer #16 are classified **legacy**, with a reason. Their history is kept, and new
   activity on them is flagged (`ROUTING_LEGACY_PRINTER_ACTIVITY`).
5. The Gelato rules are applied (Part 5).

The existing 964 work items are **identical** before and after. Stations and rules act only on new work.

**Prospective** (configured 24 Dec 13:00): the 23 Dec lines keep their recorded placement (421 unassigned; 16 of them
also at TEST-KDS). The configuration starts at 13:00 and history is not remapped.

**Back-dated** (what-if copy, configured 1 Dec): all 421 lines of 23 Dec are placed as follows.

| Placement | Lines |
|---|---|
| MAIN preparation | 158 |
| BAR preparation | 147 |
| PIZZA preparation | 30 |
| CAKE preparation | 13 |
| GELATO preparation: portions by category rule | 38 |
| GELATO: T.Skip as instruction under its portion | 38 |
| GELATO: flavours and sauces following their portion | 8 |
| Excluded: merchandise (Tumbler Milk Cow, Gantungan Kunci Sapi) | 2 |
| Pending review on BILL PRINTER | 0 |

## Part 4. Management decision workbook

**File.** `storage/app/kitchen-acceptance/phase6c2g/kitchen-routing-decisions-draft.xlsx`:

- git-ignored;
- sha256 `0c435d20…8fd2`;
- 181 KB.

**How it is built.**

- Generator: the scratch script `p6c2g/wb/workbook.php`. It is not in the source tree.
- Layout: `App\Helpers\ExcelExport::downloadWorkbook`, the portal's own export style (PhpSpreadsheet, an existing
  dependency). The file is then reopened with PhpSpreadsheet to add dropdowns and colours. No new dependency.
- Routing data: the five-station preview copy (back-dated).
- Item code, category and department: a read-only extract from the local Quinos copy (`tbl_items` id, code,
  category_id and combo; `tbl_categories`; `tbl_departments`). Named columns only; never `image`. 0 non-SELECT
  statements.

**Columns** (every item sheet):

- Quinos item ID, item code, item name, type, department, category, active;
- Printers 1–6;
- Kitchen Display assignments, including *then: Gelato Bar by routing rule* where a rule decides;
- observed routing on 23 Dec (linked kitchen records by verbatim Quinos printer text);
- observed sales quantity on 23 Dec (net of voids);
- **Suggested** preparation station, additional required stations, information-only stations, exclusion, reason and
  confidence (blue);
- **DECISION** for each of the five stations, as a dropdown: Required / Information only / Excluded / Follow parent /
  Pending review. Blank means not decided (amber);
- management notes, decided by, decision date.

| Sheet | Rows |
|---|---|
| Read Me | what the colours and choices mean; nothing applied or imported |
| Station Summary | 5 stations + legacy, excluded, pending |
| All Active Menu Items | 929 (active and for sale) |
| Multiple Printer Items | 114 |
| Pastry (49 items) | 49: cake printer + KITCHEN PRINTER |
| Buffet Packages | 36 |
| Gelato and Modifiers | 108 (active, Gelato category + Take Away Gelato Cup) |
| Retail and Merchandise | 102 (Merchandise, Snack, Frozen Food, Freeze Food, Fresh Store) |
| Takeaway and Packing | 12 |
| Legacy Printer Assignments | 42 |
| Unresolved Routing | 72 |

**How the menu items are classified.**

| Status | Items |
|---|---|
| Suggested from configuration or a rule | 486 |
| Not monitored (no Kitchen Display printer) | 371 |
| Pending review | 72 |

The suggestions come from the same routing matrix the portal shows. The script checked its flag counts against the
matrix page's own counts and they are identical.

The confidence levels:

- *configuration*: one station after the legacy printers are set aside;
- *rule (preview)*: a Gelato rule decides;
- *category pattern (weak)*: Buffet packages, for example;
- *none*: Pastry, for example.

Printing at two stations is never presented as both stations preparing.

## Part 5. Gelato rules

**Draft (one bulk form).** Through `/kitchen/routing-matrix/draft` on the copy, all or nothing:

- 25 Gelato-category modifiers on BILL PRINTER, excluding T.Skip, get follow-parent rules. These are the 3 seen on 23 Dec
  (Coffee Gelato, G.Coffee, S.Martabe) and the **22 others**.
- The list is in `five.json` (`gelato_modifiers`).
- The snapshot holds 100 Gelato-category modifiers in all. The other 74 are not on BILL PRINTER and get no rule.

**Other rules.**

| Rule | Effect |
|---|---|
| Category Gelato (#41), printer 2 → station GELATO | Prepares the portions |
| Item T.Skip (#1989), printer 2 → instruction | On 23 Dec, 38 of 38 had a parent line; shown under the portion |
| Category Merchandise (#19), printer 2 → exclude | No task; evidence kept |

**Apply.** The 28 rules (station, instruction, exclude, 25 follow-parent) were previewed and applied with a reason.
The preview impact was:

- 86 lines affected;
- 84 newly *Gelato Bar · preparation*;
- 2 excluded;
- 0 conflicts.

**Confirmed.**

- **Flavours** create no task of their own: they are placed with their parent portion. Their quantity and price stay
  on the Quinos sales line, so paid modifiers keep their information.
- **T.Skip** is classified by its verified behaviour: always a child of a portion.
- **Retail merchandise** is excluded, with its Quinos evidence kept.
- **Evidence stays searchable:** the original Quinos description, printer text and parent line of every BILL PRINTER
  line are unchanged (`evidence_kept` in `five.json`).
- **Pending review:** Snack (#4), Frozen Food (#49) and Buffee Package B (Nusantara B, Oriental B) get **no rule**.
  They are flagged *Unassigned printer* in the matrix and are pending review in the workbook. So is the inactive Take
  Away Gelato Cup (category MODIFIER).
- BILL PRINTER keeps its `ROUTING_UNMAPPED_PRINTER` review finding, because it has no station mapping by design
  (option b).

**Display fix.** Before this phase, the matrix showed follow-parent and instruction modifiers as *Unassigned printer*,
because a modifier has no parent line until a kitchen record arrives. That made 26 correctly configured Gelato
modifiers look unresolved.

`RoutingMatrix` now flags them **Placed with parent line**. This applies only to modifiers; a non-modifier with such a
rule still falls back to the printer mapping, exactly as the builder does. A new filter value and a teal chip go with
it.

The work-item builder was **not** changed. Test:
`test_the_matrix_shows_follow_parent_and_instruction_modifiers_as_placed_with_their_parent_not_unassigned`.

## Part 6. Monitoring coverage on Overview and Analytics

### 6.1 The problem

**Overview** said "Kitchen lines monitored 1% of the last 24 h". On the populated database, 641 kitchen orders and 948
lines (15 Oct – 23 Dec) are collected, and 294 of those orders were read afterwards.

**Analytics for 23 Dec** (119 kitchen sends, all collected) said "Nothing was being monitored during the period:
missing records cannot be detected". Its Data quality section said "Monitoring interruptions 5 (120 h in all)" for a
24-hour day.

Coverage is a share of **time** in which the collector watched Quinos live. It is not a share of orders.

### 6.2 Overview

The Overview now shows separate cards:

| Card | Shows |
|---|---|
| Quinos connection | As before (state recorded by the collector) |
| Last successful collection | How long ago and when; whether automatic collection is switched on or off here; failures |
| Live monitoring coverage | Watching live / not watching live; "Kitchen lines watched live 1% of the last 24 h (8 min) · 5 gap(s). A share of time, not of orders." |
| Kitchen data collected | Kitchen orders and lines with their date range, how many were read from Quinos afterwards, and a link to gaps by period in Analytics |
| Operating mode | Observation only / Acknowledgement only / Full preparation workflow / Mixed, with the count of active stations in each |
| Recurred, awaiting review | As before |

When live coverage is below 100% and data exists, a short note explains what the percentage means:

- It is the share of time the portal watched as orders happened.
- Records from the other time are kept, investigated and counted.
- What cannot be done afterwards is an alert at the time, or acknowledging the order on the portal while it is live.

### 6.3 Analytics

| Element | Before | After |
|---|---|---|
| No-coverage state | "No monitoring coverage in this period" / "Nothing was being monitored…" | "Not watched live in this period": records were read afterwards (with the number of late sends) and are counted; changes before reading cannot be seen; no live alert or portal acknowledgement was possible |
| Interrupted state | "Monitoring coverage was incomplete" / "Orders sent then may be missing…" | "Live monitoring was interrupted": records from the gaps were read afterwards and are counted |
| Coverage chart | "Monitoring coverage" | "Live monitoring coverage", noted as a share of time, not of orders |
| Monitoring status | "Coverage in the selected period" | "Live coverage in the selected period" |
| Data quality: coverage row | — | Now also gives the kitchen-lines share |
| Data quality: new row | — | "Kitchen data collected": sends in the period, and how many were read afterwards |
| Data quality: interruptions | Summed over all streams | Interruptions per stream (time not watched live, not missing records) |
| Configuration stream | Raw key "config" | "Configuration" |

**Unchanged:**

- the coverage calculations (`KitchenOverview::coverage`, `KitchenMetrics::coverage` and interruptions);
- the `data-coverage-state` and `data-empty-state` values;
- what each permission level sees.

The overview summary only adds:

- `covered_seconds_24h` (the input the percentage was already computed from);
- `collected` (counts and date range);
- `collector_enabled` (configuration);
- `operating_mode` (the existing KitchenSettings resolution).

`KitchenSettings::MODE_LABELS` now holds the three names Monitor Settings already used.

## 7. Verification

| Check | Result |
|---|---|
| Full suite | **1014 (1013 passed, 1 optional skip), 12,781 assertions** (7.1); after the MariaDB verification fix **1015 (1014 passed, 1 optional skip), 12,789 assertions** |
| `kitchen:simulate verify` | **169 checks, 0 failed**, 36 s (again after the fix: 169, 0 failed, 35.8 s) |
| `kitchen:simulate analytics` | **57 checks, 0 failed** (again after the fix: 57, 0 failed) |
| MariaDB concurrency | **65 rounds, 561 calls, 588 expectations passed**; fail-closed 16/16 (2.3) |
| 23 Dec historical replay | **1,693 events, 2,461 cycles, 0 failures**; identical to 6C.2F (7.2) |
| Migration compatibility | `RoutingResponsibilityTest` (18 tests, incl. behaviour without the migration and the new column-fit test). The rollback-step tests in StationManagementTest, BusinessDateCollectorTest, NoPreparationCategoryTest and ServiceWorkflowTest are unchanged since 6C.2F and pass. |
| Routing and permissions regression | `RoutingResponsibilityTest`, `KitchenPagesTest`, `AnalyticsAcceptanceTest`: 42 tests, 614 assertions, passed |
| `npm run build` | Passed |
| Responsive screenshots | 80 screenshots: 8 pages × 390, 768, 1440, 1920 and 2560 px × light and dark. Pages: Overview, Analytics for 23 Dec, Analytics for the week, and five-station Stations, Routing Rules, Matrix (BILL PRINTER), Matrix (*Placed with parent line*) and Overview. They are in `storage/app/kitchen-acceptance/phase6c2g/screenshots/`, rendered from masked isolated copies. The scratch server was stopped afterwards. No `dark:` variant was used. |

The 6C.2F screenshot harness passed analytics dates without `preset=custom`, so its *Analytics* screenshots showed
"today" rather than 23 Dec. The 6C.2G harness passes the preset, and the reviewer account on the copy has all-station
analytics.

### 7.1 Full suite

| Run | Tests | Assertions | Duration |
|---|---|---|---|
| 6C.2F baseline | 1011 (1010 passed, 1 optional skip) | 12,727 | — |
| 6C.2G | **1014 (1013 passed, 1 optional skip)** | **12,781** | 5 min 28 s, run alone |
| 6C.2G after the MariaDB fix | **1015 (1014 passed, 1 optional skip)** | **12,789** | 5 min 27 s, run alone |

The three new tests are the column-fit test, the matrix *Placed with parent line* test, and the Overview explanation
of low live coverage. The migration's rollback-step tests needed no further change.

### 7.2 Replay

The 23 Dec replay used the real collector, matcher and check, with the legacy classification and the full workflow,
and was compared with `cmp2.php` against the 6C.2F run `b-f6c2f-065139`.

**Run:** 1,693 events, 2,461 cycles, 0 failures, 1,013 s.

**Compared with 6C.2F:**

- **Exceptions:** identical by code and status, including the genuine findings on 186094 and 186108.
- **Work items:** 434, equal row by row (348 mapped, 86 unassigned).
- **Line links:** 549, equal row by row.
- **Work-item events:** 11, equal row by row.

## 8. Decisions still open

1. **Settings read by other collector services** (2.4): refresh them per cycle too, or accept a lag of up to one
   collector run.
2. **Applying the five-station structure to the populated development database.** It is previewed on copies only.
   Applying it would also set TEST-KDS inactive and classify printers #17 and #16 as legacy.
3. **The workbook decisions:**
   - Pastry (49 items): who prepares, who is informed?
   - Buffet packages (11 multi-printer; weak MAIN suggestion).
   - Take Away Pizza, Take Away Food Pizza and ~ Ramadan Promo ~.
   - The 72 unresolved items in all.
4. **BILL PRINTER retail:** Snack, Frozen Food and Buffee Package B. Prepared at the Gelato Bar, or excluded as
   retail?
5. **Take Away Gelato Cup** (inactive, category MODIFIER): follow its parent if it is reactivated?
6. **The pending analytics index migration** `2026_12_31_000002` (not part of this phase).
7. **Supervisor review** of 186078 (move candidates) and of the five Asian records, after the next approved integrity
   check.

## Files

Code:

- `app/Services/Kitchen/Routing/RoutingMatrix.php`: *Placed with parent line* flag.
- `resources/views/kitchen/routing-rules/matrix.blade.php`: its chip.
- `app/Services/Kitchen/Health/KitchenOverview.php`: collected data, collector switch, operating modes, covered
  seconds.
- `app/Services/Kitchen/Monitor/KitchenSettings.php`: `MODE_LABELS`.
- `resources/views/kitchen/monitor/settings.blade.php`: uses `MODE_LABELS`.
- `resources/views/kitchen/overview.blade.php`: the separate monitoring cards and the explanation.
- `resources/views/kitchen/analytics/index.blade.php`: coverage wording, data-quality rows, stream label.
- `app/Services/Kitchen/Monitor/WorkItemBuilder.php`: fresh `KitchenSettings` per run (2.4).

Tests:

- `tests/Feature/Kitchen/RoutingResponsibilityTest.php`: column fit; *Placed with parent line*.
- `tests/Feature/Kitchen/KitchenPagesTest.php`: Overview cards; explanation of low live coverage.
- `tests/Feature/Kitchen/AnalyticsAcceptanceTest.php`: wording when nothing was watched live.
- `tests/Feature/Kitchen/WorkItemInsertionTest.php`: a long-running builder records the mode staff changed since its previous run.

Outside the source tree:

- Scratch harnesses: `mig.php`, `conc/`, `five.php`, `fivecheck.php`, `wb/`, `shots/`.
- Kept outputs (git-ignored): `storage/app/kitchen-backups/20261224-phase6c2g-routing-responsibility/` and
  `storage/app/kitchen-acceptance/phase6c2g/`.
- MariaDB harness (git-ignored): `storage/app/kitchen-acceptance/mariadb-concurrency/` (`kconc-wb.php` new; `kconc.php`
  and `run.py` extended; `summarise-p6c2g.py`). Sanitised evidence: `docs/kitchen-operations/evidence/mariadb-concurrency-2026-12-24-phase6c2g/`.
