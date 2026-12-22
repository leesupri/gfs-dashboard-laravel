# Phase 2 implementation: station routing and configuration integrity

Status: **implemented for local development (2026-12-22), awaiting review.** Not committed, pushed, merged or deployed. Phase 3 does not start until this phase is reviewed.

| | |
|---|---|
| Branch | `feature/kitchen-operations` (Phase 1A at `feea00c`, plus the uncommitted Phase 1A local acceptance) |
| Environment | Development only. Local `db_gfs_dashboard` and the local Quinos copy. |
| Production gates | G1–G3 remain **open**. Nothing here connects to production Quinos. |
| Feature flags | All automatic flags stay **off** (collector schedule, live lookup, alerts). |
| Release version | Unchanged |
| Tests | **647 tests: 646 passed, 1 skipped** (the opt-in local-copy test). That is the 623 Phase 1A baseline plus 24 new tests. |

Design documents updated by this phase: [architecture.md](architecture.md), [database-design.md](database-design.md), [roadmap.md](roadmap.md), [station-routing.md](station-routing.md), [exception-management.md](exception-management.md). Section 11 lists every place where the implementation differs from the Phase 0 design.

---

## 1. What was built

### 1.1 Station Management (`/kitchen/stations`)

- **Stations** have a code, a name, a description, a kind (`preparation`, `expo`, `pass`), a sort order and a status: `draft`, `active` or `inactive`.
  - Codes are upper case: letters, digits, `_` and `-`. They must be unique and are fixed once the station is published.
  - Edits use an optimistic version number, so a stale form is refused instead of overwriting someone else's change.
- **Any number of printers per station**, and any number of stations per printer. Each assignment has a role:

  | Role | Meaning |
  |---|---|
  | `prepare` | The station prepares what this printer's Kitchen Display routing sends |
  | `paper_expectation` | Items on this paper printer are expected at this station. Used only by the configuration check: it is how the portal knows that "these items should reach station S on the Kitchen Display" without guessing from names. |
  | `expo` | An order-level expo view, not a preparation station |
  | `ignore` | Deliberately not a station (for example an order-number printer) |

- **Drafts.** Adding or removing a printer only creates a draft change. Nothing takes effect until a manager opens **Review and apply**. That page shows:
  - the assignments to add, the assignments to end, and whether the station will be published;
  - warnings, such as a printer that is inactive or not a Kitchen Display printer;
  - the exceptions this change would clear and the ones it would raise. These come from running the configuration check twice over the same local snapshots, once on the applied mapping and once on the proposed one.

  Apply checks a hash of the reviewed draft. If the draft changed since it was reviewed, the apply is refused. Applying sets `valid_from` on new rows and `valid_to` on ended rows. It also publishes a draft station.
- **History.** Assignments are never deleted. An applied assignment that is removed becomes `ended`, with `valid_to` set. A discarded draft row stays as `discarded`. The station page shows current, draft and historical assignments.
- **Audit.** Every action writes a `kitchen_station_events` row (shown on the station page) and a `staff_audit_logs` entry `kitchen_station.<event>`: created, updated, status changed, printer added, printer removed, drafts discarded, applied.
- **Deactivation** ends the station's applied assignments and discards its drafts. Reactivation does not restore them.
- **Nothing here changes Quinos.** The page says so. No station names are built in. The page asks managers to enter the real Gundaling Farmstead stations.

### 1.2 Printers and Routing (`/kitchen/printers`, `/kitchen/printers/{id}`, `/kitchen/routing`)

These pages read the configuration snapshots collected in Phase 1 only (printers, item routing, POS terminals).

**Printer inventory.** Each printer shows:

- its Quinos id and its exact name, with edge spaces shown as `·`;
- Active and Kitchen Display;
- expo and order-number flags;
- the number of items in slots 1–4 and in slots 5–6;
- the POS terminals that list it, with their slot numbers;
- the portal stations mapped to it, and draft mappings separately;
- name hazards;
- the time it was last observed.

Each printer's own page lists its items, by slot, with their routing.

**Routing diagnostics.** The page has three tabs.

- **Items.** Search and filters by item, category, department, printer, terminal, station and issue, with an "all items" switch. The default is active sales items. For each item the page shows:
  - **Kitchen Display routing:** slots 1–4 where the printer has `kitchenDisplay = 1`. The active flag is ignored, as in Quinos.
  - **Paper routing separately:** slots 1–6 that appear in a terminal's printers 1–10.
- **Station text.** The concatenated station strings found on kitchen lines, each with the resolver's result and the lines that carry it.
- **Terminals.** Configured POS terminals compared with the terminal names found on sales lines. This shows names that match only after trimming, and lines whose terminal has no configuration snapshot.

**Issues detected:**

| Issue | Meaning |
|---|---|
| `no_printer` | No printer in any slot, and no no-preparation rule |
| `no_kds` | Paper routing exists but no Kitchen Display printer. **Not** reported as a missing paper route. |
| `kds_slot56` | A Kitchen Display printer only in slot 5 or 6, which Quinos ignores for the display |
| `unknown_printer` | A slot refers to a printer id that is not in the snapshots |
| `inactive_printer` | Every printer in slots 1–6 is inactive. What paper does with an inactive printer is **not verified**. |
| `no_terminal` | A slot printer that no terminal lists, so no paper ticket is expected from it |
| `modifier_route` | A modifier with its own routing |
| `slots_full` | Slots 1–4 are all used |
| `unexpected_record` | A kitchen record was observed although the item routing at send time did not predict it (from `TXN_ROUTING_UNCERTAIN`) |

**Evidence freshness.** Every page shows a banner with the last successful configuration read and its age:

- **Fresh:** read within `kitchen.routing.stale_after_seconds`, default 3600.
- **Stale:** older than that.
- **Unavailable:** never read.

The banner says that inactive printers are **not** assumed to be excluded from Kitchen Display routing, and that physical printing is not observable.

### 1.3 Station resolution (`StationResolver`, rule `STATION_RESOLVE@2`)

The resolver is deterministic. It never reproduces Quinos' substring matching.

1. **Input.** The input text is `station`, or `printerName` when `station` is empty. It is kept unchanged, including spaces.
2. **Tiling.** The text is tiled byte for byte, case-sensitively, by the exact printer names **known at send time**, from the snapshots valid at `source_created_at`. Kitchen Display printers are tried first; if they cannot tile the text, all names are tried and the result is marked `config_mismatch`.
3. **Statuses:**

   | Status | Meaning |
   |---|---|
   | `exact` | One tiling |
   | `ambiguous` | Several tilings, all kept as candidates. An exact match with one name **does not** win over another tiling, because `AB` might be printer `AB` or printers `A` + `B`. |
   | `truncated` | The text is 255 bytes and ends part-way through a name |
   | `config_mismatch` | Tiled only by printers that were not Kitchen Display printers at send time |
   | `unknown` | No tiling. The known and unknown segments are both returned, so unmatched text is **preserved, never dropped**. |
   | `empty` | No station text |

4. **Settling ambiguity.** The only evidence allowed to settle an ambiguous result is the linked sales line's item routing **in force at send time**. If exactly one candidate equals that item's Kitchen Display printers, it is taken, with evidence class *inferred*. Today's routing is shown as a hint, never used to decide.
5. **Before the first snapshot,** the earliest observed names are used, and the result is *uncertain*. Today's configuration is never presented as confirmed historical routing.
6. **Station mapping.** Printers are mapped to portal stations by the assignments in force at send time (`in_force`). A later assignment is shown separately as `current_mapping`. Printers with no station are listed as unmapped.

### 1.4 Configuration integrity check (`ConfigIntegrityChecker`)

The check runs inside `php artisan kitchen:check`, after the transaction check, and only when the Phase 2 tables exist. It evaluates the **applied** mapping over the latest snapshots. Each item check covers active sales items only, and skips items excluded by a no-preparation rule.

| Code | Severity | Detected when |
|---|---|---|
| `ROUTING_NAME_SUBSTRING` | warning | A Kitchen Display printer's name contains another name, or is contained in one |
| `ROUTING_NAME_CONCAT_COLLISION` | error | A Kitchen Display printer's name equals a concatenation of other names |
| `ROUTING_NAME_WHITESPACE` | info | A printer name with leading or trailing spaces |
| `ROUTING_DUPLICATE_NAME` | error | Two printers with the same name |
| `ROUTING_KDS_INACTIVE` | info | A Kitchen Display printer with `active = 0`. Quinos still routes to it. |
| `ROUTING_UNMAPPED_PRINTER` | warning | A Kitchen Display printer with no `prepare`/`expo`/`ignore` assignment |
| `CFG_NO_KDS_PRINTER` | error | Items on a `paper_expectation` printer of station S reach no Kitchen Display printer mapped to S |
| `CFG_KDS_WRONG_STATION` | warning | Such items reach a Kitchen Display printer of a different station |
| `CFG_KDS_ONLY_SLOT_5_6` | error | A Kitchen Display printer only in slot 5 or 6 |
| `CFG_ONLY_INACTIVE_PRINTERS` | warning | Every slot printer is inactive |
| `CFG_NO_PRINTER_NOT_EXCLUDED` | info | Items with no printer and no exclusion, grouped **per category** (modifiers skipped) |
| `CFG_MODIFIER_OWN_ROUTING` | info | Modifiers with their own Kitchen Display printer |
| `CFG_SLOTS_FULL` | info | Slots 1–4 all used |
| `CFG_PRINTER_UNKNOWN_REF` | warning | A slot refers to a printer id that is not in the snapshots (**new code**) |
| `CFG_PRINTER_NO_TERMINAL` | warning | A slot printer that no POS terminal lists (**new code**) |
| `CFG_SNAPSHOT_STALE` | warning | The configuration evidence is stale or unavailable (**new code**) |

**One exception per configuration cause, not per item.** The subject of each exception is the printer, the station or the category. Affected items are attached as `related` subjects, so the item search finds them. Up to `max_detail_items` (200) items are also listed in the details. For example, the 13 categories with unexcluded no-printer items are 13 exceptions, not about 210.

**Clearing.**

- An exception clears automatically only while it is **Open**, and only when the evidence is available. If the snapshots are stale, only `CFG_SNAPSHOT_STALE` changes state.
- Applying a station change does **not** resolve anything directly. The next `kitchen:check` clears what no longer holds and raises what newly does. Exceptions with other codes are untouched, and supervisor decisions are never overwritten.

### 1.5 Exception Centre integration

- **`TXN_ROUTING_UNCERTAIN`**, the documented check ([order-integrity.md](order-integrity.md), 3.2 rule 2), is now raised in three cases:
  - **`config_changed_near_send`:** the item's or a printer's configuration changed within `change_window_seconds` (120) of the send, and no kitchen record was observed. This replaces the missing-record exception, because it is not known which routing applied.
  - **`record_without_route`:** a kitchen record was observed although the item routing at send time predicted none.
  - **`station_differs`:** a kitchen record's resolved printers differ from the item's Kitchen Display printers at send time.

  The fingerprint is `TXN_ROUTING_UNCERTAIN|source_line:<id>`. The exception clears when the condition stops holding, for example when the configuration snapshots resolve the change.
- **`ROUTING_STATION_UNRESOLVED`** (Phase 1A) now uses the resolver. It carries the status (`ambiguous`, `unknown`, `truncated`, `config_mismatch`), every candidate and the preserved segments.
- **Cause grouping.** Exceptions that share a probable configuration cause (`details.cause_key`) are folded under one `ROUTING_CAUSE` parent, across codes:
  - the parent is created only for 2 or more children with 1 or more still holding;
  - its title reads "N exceptions with one probable cause: …";
  - it clears when no child holds.

  Burst grouping is unchanged. Cause keys:
  - `printer:<id>`, `printers:<ids>` or `station:<id>` for configuration exceptions about printers and stations;
  - `rule:no_printer` for every `CFG_NO_PRINTER_NOT_EXCLUDED` category, because they share one cause: no exclusion rule;
  - `name:<hash>` for duplicate printer names;
  - `config_change:<entity>:<id>@<time>` for lines sent near a change;
  - `item_routing:item:<id>` for records without a route, and `station_differs:item:<id>:<expected>><observed>` for records at a different printer;
  - `station_text:<hash>` for unresolved station text.
- **Every finding** has an evidence class, its source records, the observation time, the reason and **suggested investigation steps**. Steps are stored per finding (the new `suggested_steps` column), with per-code defaults in `ExceptionCatalogue::STEPS`. The exception page lists them, with links to the printer, station and routing pages.
- **Unchanged:** fingerprint deduplication (at most one observation per 900 s), recurrence after closing (never reopened automatically), supervisor decisions, and append-only notes and events.
- The **Overview** shows grouped causes in a separate banner and excludes the grouping parents from the counts.

### 1.6 Order Investigation integration

For each bill line, the Routing section now shows four columns.

1. **Expected at send time.**
   - Kitchen Display printers from the item routing in force at `source_created_at`.
   - Paper printers from the same routing ∩ the terminal configuration at send time, with checker-printer and connect-all notes.
   - If no snapshot covered the send, the column says *unknown at send time* instead of using today's configuration.
2. **Observed kitchen records,** with the resolver's result for their station text, its status and its evidence class.
3. **Resolved stations,** in force at send time. Later mappings are labelled separately.
4. **Current configuration,** shown separately and labelled as current, never as evidence about the send.

A **discrepancies** list follows. Examples: a Kitchen Display printer was expected but no record was observed; a record names a different printer; the station text is ambiguous; the configuration changed near the send; the routing at send time is unknown.

**Physical paper printing remains "Not observable".** Nothing in this phase prints, reprints, acknowledges, bumps or completes anything.

---

## 2. Changed files

### 2.1 New

| File | Purpose |
|---|---|
| `database/migrations/kitchen/2026_12_24_000001_create_kitchen_station_tables.php` | `kitchen_stations`, `kitchen_station_printers`, `kitchen_station_events` |
| `database/migrations/kitchen/2026_12_24_000002_add_kitchen_finding_steps.php` | `kitchen_exception_findings.suggested_steps` (json, nullable) |
| `app/Models/Kitchen/Station.php`, `StationPrinter.php`, `StationEvent.php` | Models |
| `app/Services/Kitchen/Routing/ConfigTimeline.php` | The printer, item and terminal configuration **in force at a time**, from the snapshot history, plus evidence freshness and "changes near a time" |
| `app/Services/Kitchen/Routing/ItemRouting.php` | Kitchen Display and paper routing for an item at a time |
| `app/Services/Kitchen/Routing/StationMap.php` | Printer → station assignments in force, applied or proposed |
| `app/Services/Kitchen/Routing/StationResolver.php` | Section 1.3 |
| `app/Services/Kitchen/Routing/StationService.php` | Station actions, draft preview and apply, events and audit |
| `app/Services/Kitchen/Routing/RoutingDiagnostics.php` | Printer inventory, item diagnostics, station text, terminal mappings |
| `app/Services/Kitchen/Exceptions/ConfigIntegrityChecker.php` | Section 1.4 |
| `app/Http/Controllers/Kitchen/StationController.php`, `RoutingController.php` | Pages and actions |
| `resources/views/kitchen/stations/index`, `show`, `preview`; `resources/views/kitchen/routing/_nav`, `index`, `printers`, `printer` | Views |
| `tests/Feature/Kitchen/StationRoutingTest.php` (16 tests), `StationManagementTest.php` (8 tests) | Tests |
| `docs/kitchen-operations/phase2-implementation.md` | This document |

### 2.2 Modified for Phase 2

| File | Change |
|---|---|
| `app/Services/Kitchen/Routing/StationStringDecomposer.php` | Rewritten: all tilings, segments for unknown text, `truncated`, no exact-name shortcut |
| `app/Services/Kitchen/Exceptions/ExceptionCatalogue.php` | New codes, `ROUTING_CAUSE`, `GROUP_CODES`, `STEPS` |
| `app/Services/Kitchen/Exceptions/ExceptionRecorder.php` | `groupByCause()`, per-finding suggested steps |
| `app/Services/Kitchen/Exceptions/IntegrityChecker.php` | Resolver-based station checks, `TXN_ROUTING_UNCERTAIN`, cause grouping |
| `app/Services/Kitchen/Exceptions/IncidentService.php`, `app/Models/Kitchen/ExceptionFinding.php` | Suggested steps (written only when the column exists) |
| `app/Services/Kitchen/Investigation/OrderInvestigation.php`, `resources/views/kitchen/investigation/show.blade.php` | Section 1.6 |
| `app/Services/Kitchen/Health/KitchenOverview.php`, `resources/views/kitchen/overview.blade.php` | Cause banner; grouping parents excluded from counts |
| `app/Http/Controllers/Kitchen/ExceptionController.php`, `resources/views/kitchen/exceptions/show.blade.php` | Steps, printer, station and category subjects, links |
| `app/Console/Commands/KitchenCheck.php` | Runs the configuration check. The JSON output is `{transactions, configuration}`. |
| `app/Providers/KitchenServiceProvider.php` | Bindings |
| `app/Http/Controllers/Kitchen/KitchenController.php`, `app/Http/Controllers/SecuritySettingController.php` | The two new permissions |
| `app/Services/Navigation/NavigationMenu.php`, `resources/views/partials/header.blade.php` | "Stations" and "Printers & Routing" menu items and page titles |
| `routes/web.php` | Section 4 |
| `config/kitchen.php` | `routing` section: `stale_after_seconds` 3600, `change_window_seconds` 120, `max_detail_items` 200, `per_page` 50 |
| `tests/Unit/Kitchen/KitchenParsingTest.php`, `tests/Feature/Kitchen/KitchenSafetyTest.php`, `KitchenPagesTest.php`, `tests/Support/KitchenStaff.php` | Updated for the new statuses, menu items and permissions |
| The five design documents listed at the top | Implemented design and deviations |

### 2.3 Uncommitted from the Phase 1A local acceptance (not Phase 2)

These files carry changes from the Phase 1A local acceptance, made before Phase 2 started:

- `KitchenStorageReport.php`, `KitchenStorage.php` and `health.blade.php`: the storage projection waits for 7 days of collection.
- `incidents/create.blade.php`, `rules.blade.php` and `exceptions/index.blade.php`: mobile grid fixes.
- `ExceptionDetectionTest.php` and `OrderInvestigationTest.php`: backfill tests.
- `phase1a-implementation.md`: section 12.

Some files above also hold acceptance changes from that session.

---

## 3. Migration requirements

Kitchen migrations are **not** in the default path. They run by hand, on the application connection only:

```
php artisan migrate --database=mysql --path=database/migrations/kitchen --pretend   # review the SQL
php artisan migrate --database=mysql --path=database/migrations/kitchen
```

- **Guard.** Both migrations call `KitchenMigrationGuard::assertSafe()` first. It refuses to run against the Quinos connections, or when the target is not the application database.
- **SQL reviewed** with `--pretend` on MariaDB 10.5.6. Plain `CREATE TABLE` / `ALTER TABLE ... ADD`. The longest new identifier is 44 characters (limit 64). The foreign key is only between the two new local tables. Nothing touches Quinos.
- **Applied locally** as batch 20. The row counts of every evidence table were the same before and after.
- **Rollback safety.**
  - `2026_12_24_000001` refuses to roll back while any station table has rows.
  - `2026_12_24_000002` refuses while any finding holds recorded steps, or while `kitchen_stations` has rows. Rollback runs 000002 first, so without that refusal the column would have been dropped before 000001 refused.
  - Tested locally with `--step=2` on empty tables: both rolled back cleanly, the evidence was unchanged, and they were then re-applied. A test covers the refusal.
  - Never use `migrate:fresh`, `migrate:reset` or an unscoped rollback.
- **Code before migration.** The code works before the migration: `StationMap::tablesReady()` gates the configuration check and the resolver, the station pages say the tables are missing, and findings are written without steps.

---

## 4. Permissions

| Permission (route) | Allows |
|---|---|
| `kitchen.stations.view` | Station Management (read only), Printers & Routing, printer pages |
| `kitchen.stations.manage` | Implies view. Create and edit stations, change status, add and remove printers, discard drafts, **review and apply**. |

**Neither is granted automatically.** Both are listed under Security Settings and must be granted per user. Every POST route and the apply preview need `manage`, so a direct URL without the permission returns 403. The exception and investigation pages keep their Phase 1A permissions. They link to the station and routing pages only for users who hold `view`.

---

## 5. Local acceptance state

These are local development records only. Deactivate or keep them as you prefer.

- **Grants.** These were granted by hand to the local test accounts only:
  - `kitchen_test` (id 7): view and manage;
  - `kitchen_test_tech` (id 8): view only.

  `kitchen_test_waiter` and `kitchen_test_none` got nothing. No real staff account was given these permissions.
- **Test station.** `TEST-KDS`, "Acceptance test station (test data)", id 1, active. Its description says it is not a confirmed Gundaling Farmstead station.
  - It has printer 17 `asian printer` as `prepare` and printer 1 `KITCHEN PRINTER` as `paper_expectation`.
  - A screenshot draft that added printer 12 was discarded.
  - To remove its effect, open `/kitchen/stations/1` and choose **Deactivate**. Its history is kept.
- **Effect of applying it,** as the preview predicted:
  - `ROUTING_UNMAPPED_PRINTER` for printer 17 auto-cleared (KEX-000017);
  - `CFG_NO_KDS_PRINTER` was raised (KEX-000036, 274 items on `KITCHEN PRINTER` with no Kitchen Display route to the station).
- **Cause parents** on the populated database:
  - KEX-000033: printer 17, `ROUTING_KDS_INACTIVE` with `ROUTING_UNMAPPED_PRINTER`;
  - KEX-000034: the 13 `CFG_NO_PRINTER_NOT_EXCLUDED` categories.

  `CFG_SNAPSHOT_STALE` (KEX-000035) is open because the collector is not scheduled locally.
- **`kitchen:check`** on the populated database:
  - 1.1 s;
  - 18–19 configuration detections over 928 active sales items;
  - repeat runs create 0 new exceptions.
- **Quinos.** Checksums of the 9 Quinos tables the module reads are unchanged since the Phase 1A acceptance. No Quinos query was made by any page.

---

## 6. Tests

24 new tests. **Full suite: 647 tests, 646 passed, 1 skipped.**

| Area | Covered by |
|---|---|
| Single and multiple station mappings; several printers per station | Resolver and mapping tests; station apply with two printers |
| Overlapping names (`BILL PRINTER` / `BILL PRINTER 2`); concatenation collisions | Decomposer and name-hazard tests |
| Ambiguous concatenations; settled only by send-time routing, never by current routing | Resolver tests |
| Unknown text kept as segments; truncated text | Decomposer tests |
| Missing and inactive printers; inactive Kitchen Display printers still routed | Diagnostics and configuration check tests |
| Historical routing changes: the send-time configuration is used, a change near the send gives `TXN_ROUTING_UNCERTAIN`, and a send before the first snapshot is uncertain | Timeline and integrity tests |
| Paper-only and Kitchen-Display-only routing; `no_kds` not counted as a missing paper route | Item routing and diagnostics tests |
| No-preparation exclusions | Configuration check test |
| Repeated detection creates no duplicates; supervisor decisions preserved; a station change does not resolve unrelated exceptions | Recorder, cause-grouping and apply tests |
| Drafts, apply, stale hash, stale version, deactivation, history and audit | Station management tests |
| Permissions on every new route, including direct URLs, POSTs and unauthenticated access | Permission test |
| **Zero Quinos queries** on 13 pages (stations, station, preview, routing tabs and filters, printers, printer, exception, investigation, overview) | Query-listener test |
| Rollback refusal with data present | Migration test |

The production asset build (`npm run build`) passes. The developer's running Vite server and `public/hot` were left untouched.

---

## 7. Screenshots

There are 38 screenshots in `storage/app/kitchen-acceptance/phase2/`, which git ignores, with `report.json`.

- **Coverage:** widths 390, 768, 1440, 1920 and 2560 px, in light and dark, using the existing adaptive navigation. This includes the mobile drawer, the 403 pages for restricted accounts and the read-only view for `kitchen_test_tech`.
- **Overflow:** no page scrolls horizontally. Wide tables scroll inside their own frame.
- **Fix:** after the screenshots, station codes in the routing table were made non-wrapping.

---

## 8. Performance and storage

The pages were measured in-process as `kitchen_test` against the populated local database. Every query went to `mysql`, the application database, and **none to Quinos**.

| Page | Time | Queries | SQL time |
|---|---|---|---|
| `/kitchen/stations` | 90 ms | 8 | 8 ms |
| `/kitchen/stations/1` | 96 ms | 13 | 9 ms |
| `/kitchen/stations/1/apply` (preview, runs the check twice) | 214 ms | 24 | 24 ms |
| `/kitchen/routing` (items) | 162 ms | 16 | 16 ms |
| `/kitchen/routing?all=1&issue=no_printer` | 269 ms | 16 | 27 ms |
| `/kitchen/routing?tab=stations` | 94 ms | 12 | 9 ms |
| `/kitchen/routing?tab=terminals` | 95 ms | 10 | 10 ms |
| `/kitchen/printers` | 184 ms | 11 | 20 ms |
| `/kitchen/printers/1` | 195 ms | 15 | 26 ms |
| `/kitchen/exceptions/36` | 133 ms | 25 | 16 ms |
| `/kitchen/investigation/bills/184901` | 171 ms | 44 | 23 ms |
| `/kitchen` (overview) | 115 ms | 47 | 15 ms |

Changes made during measurement:

- The items page first took about 600 ms. Three changes brought the item analysis from 513 ms to 89 ms: memoising the current printers, precomputing terminal sets, and filtering active sales items in SQL.
- The apply preview first ran 88 queries. Caching item names within one evaluation brought it to 24.

**Additional storage:**

- **New tables:** about 128 KB, mostly empty-page allocation: 48 KB `kitchen_stations`, 48 KB `kitchen_station_printers`, 32 KB `kitchen_station_events`.
- **`suggested_steps`:** about 9 KB over 106 findings.
- **Related item subjects:** the largest growth. Exception subjects went from 23 to 607 rows, one per affected item: 276 under `CFG_NO_KDS_PRINTER`, 223 under `CFG_NO_PRINTER_NOT_EXCLUDED` and 81 under `CFG_ONLY_INACTIVE_PRINTERS`. Each item is added once per exception; later runs add only newly affected items.
- **Exceptions:** went from 13 to 36. Most come from the first configuration check, and they repeat as observations, not as new rows.

---

## 9. Unresolved business decisions

1. **The real stations.** Names, codes and which printers feed each. Nothing is hardcoded, and the test station is not a confirmed station.
2. **Whether to use `paper_expectation`,** and for which printers. It is the only way the check can raise `CFG_NO_KDS_PRINTER` / `CFG_KDS_WRONG_STATION` without guessing. Mapping `KITCHEN PRINTER` raises an error for 274 items while only `asian printer` is a Kitchen Display printer.
3. **About 210 active sales items with no printer** in 13 categories. Each needs a no-preparation rule, or routing in Quinos. The rules support only item and description-prefix: **category rules are not built** (Phase 0 listed them).
4. **`BILL PRINTER` is inactive and 80 active items use only inactive printers.** Whether paper skips an inactive printer is **not verified**, so these are warnings, not errors.
5. **Printer 17 `asian printer` is the only Kitchen Display printer and is inactive.** Quinos still creates kitchen records for it. Decide whether that is intended.
6. **Connect-all-printers terminals and the checker printer.** Their paper behaviour is not verified, and the page reports it as undetermined.
7. **The stale threshold** (1 hour) and the change window (2 minutes) need confirming against the production collector's slow cycle.
8. **Retention of related item subjects.** They grow with each configuration exception. Decide whether to keep them with the exception or prune them with the observations.
9. **Odd department values on sales lines,** for example "Trans from TBL -TAKE AWAY by Reza". The department filter shows them as found. Confirm whether Quinos uses that field for transfers.

---

## 10. Not built in Phase 2

- Station screens, work items, multi-station work items, local workflow, acknowledgement, bumping and completion. These are Phase 3.
- The audited **re-route** action for existing lines ([station-routing.md](station-routing.md), 4). There are no work items yet to re-route.
- `kitchen_station_categories` (the category → station expectation for items with no printer).
- Category no-preparation rules.
- Resolving a cause parent does not offer to resolve its children. Each child is decided on its own.
- Printing, reprinting, notifications, the live Quinos lookup, merge and split.

---

## 11. Deviations from the Phase 0 design

| Design | Implemented | Why |
|---|---|---|
| Decomposition step 1: an exact single name wins | No shortcut. All tilings are found; an exact name that is also a concatenation is `ambiguous`. | The exact match is exactly the `A`+`B` = `AB` hazard |
| `ROUTING_AMBIGUOUS`, `ROUTING_UNKNOWN_PRINTER` as separate codes | One code, `ROUTING_STATION_UNRESOLVED` (Phase 1A), with status `ambiguous` / `unknown` / `truncated` / `config_mismatch` | One fingerprint per kitchen line, not several; the status is in the findings |
| `CFG_KDS_PRINTER_INACTIVE` ([order-integrity.md](order-integrity.md)) | `ROUTING_KDS_INACTIVE` ([station-routing.md](station-routing.md)) | The two documents named the same check differently; one code kept |
| Name hazards for all printers | Raised only when a Kitchen Display printer is involved; whitespace is raised for any printer | Only Kitchen Display routing uses station text. `BILL PRINTER` / `BILL PRINTER 2` is shown on the printer page, not raised. |
| `kitchen_stations.is_active`, `grace_seconds`, `ack_target_seconds`, `ready_target_seconds` | `status` (draft / active / inactive), `description`, `version`, `published_at/by`, `created_by/updated_by` | Drafts and optimistic locking. Targets belong to Phase 3 work items. |
| `kitchen_station_printers` with `valid_from/valid_to`, unique (printer, station, valid_from) | Adds `state` (draft / applied / ended / discarded), `end_pending`, `note`, `applied_by`, `ended_by`. `valid_from` is null while a draft. No unique key; duplicates are refused in the service. | Draft configuration and history. A nullable `valid_from` cannot be in a useful unique key. |
| — | New `kitchen_station_events` table | Station configuration audit history on the page |
| `kitchen_station_categories` | Not built | Category names are not collected; items with no printer are grouped by category id instead |
| No-preparation rule types item / category / description prefix | Unchanged from Phase 1A (item and description prefix) | Business decision 9.3 |
| — | New codes `CFG_PRINTER_UNKNOWN_REF`, `CFG_PRINTER_NO_TERMINAL`, `CFG_SNAPSHOT_STALE`, `ROUTING_CAUSE` | Requested diagnostics with no code in the design |
| Cause grouping via `parent_exception_id` to a `CFG_*` parent | A `ROUTING_CAUSE` parent per `cause_key`, across codes. Resolving the parent does not offer to resolve the children. | One configuration cause often explains exceptions of several codes. Bulk resolution of children needs a separate review. |
| `TXN_ROUTING_UNCERTAIN` only for a change within ±2 minutes | Also for a record without a send-time route, and a record at a different station | Requested "kitchen records observed despite unexpected routing" |
| — | `kitchen_exception_findings.suggested_steps` | Requested per-finding investigation steps |
| Migrations are reversible | `down()` refuses while data exists | Rollback must never delete collected configuration or audit |
| Never edit a migration that has run | The `down()` of `2026_12_24_000002`, written in this phase, was edited after it had run locally, to add the refusal. `up()` is unchanged. | The half-rollback found in testing (section 3). The change only adds a refusal; no schema differs. |
| Re-route action | Not built | No work items exist before Phase 3 |
