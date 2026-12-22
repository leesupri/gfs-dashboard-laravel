# Phase 1A implementation: Exception Management Centre and Order Investigation

Status: **implemented for local development (2026-12-22), awaiting review.** Not committed, not deployed, not migrated anywhere by the code. Gates G1–G3 ([roadmap.md](roadmap.md)) still apply before anything reads production Quinos or runs in production. Phase 2 does not start until this phase is reviewed.

Phase 1A lets technical support and supervisors find out why a kitchen ticket is missing without searching Quinos tables by hand. It works only from the snapshots the Phase 1 collector has already stored in the application database (`db_gfs_dashboard`). No page, search or check reads Quinos.

The design documents remain the reference for intent ([exception-management.md](exception-management.md), [workflow-and-statuses.md](workflow-and-statuses.md), [database-design.md](database-design.md)). Where this note differs from them, this note describes the code.

---

## 1. What exists

| Area | Files |
|---|---|
| Configuration | `config/kitchen.php`: new `exceptions`, `investigation` and `retention` sections. Every automatic feature is off by default. |
| Migrations (app DB only, guarded, run by hand) | `database/migrations/kitchen/2026_12_23_000001_create_kitchen_exception_tables.php` (8 tables), `…_000002_add_kitchen_investigation_indexes.php` (12 indexes on Phase 1 tables) |
| Models | `app/Models/Kitchen/`: `ExceptionCase` (table `kitchen_exceptions`; named so it is not confused with PHP exceptions), `ExceptionSubject`, `ExceptionObservation`, `ExceptionFinding`, `ExceptionNote`, `ExceptionEvent`, `IncidentSuggestion`, `NoPreparationRule` |
| Detection | `app/Services/Kitchen/Exceptions/`: `IntegrityChecker` (checks), `ExceptionRecorder` (fingerprints, observations, recurrence, clearing, bursts), `ExceptionCatalogue` (codes, statuses, transitions, reasons) |
| Staff workflow | `ExceptionWorkflow` (transitions, assignment, notes, match decisions, audit), `StaleExceptionVersion`, `IncidentService` (reports and suggestions) |
| Investigation | `app/Services/Kitchen/Investigation/`: `OrderSearch`, `OrderInvestigation` |
| Overview and health | `app/Services/Kitchen/Health/KitchenOverview.php`, `KitchenStorage.php` |
| Commands | `kitchen:check {--scheduled} {--json}`, `kitchen:storage {--json}` |
| HTTP | `app/Http/Controllers/Kitchen/` (6 controllers), `app/Http/Middleware/KitchenPermission.php` (alias `kitchen.permission`), 20 routes under `/kitchen` in `routes/web.php` |
| Views | `resources/views/kitchen/` (11 pages), `resources/views/components/kitchen/` (6 components) |
| Tests | `tests/Feature/Kitchen/ExceptionDetectionTest.php`, `ExceptionWorkflowTest.php`, `OrderInvestigationTest.php`, `KitchenPagesTest.php`; helper `tests/Support/KitchenStaff.php` |

Existing files changed, each with a small addition:

- `bootstrap/app.php`: the middleware alias.
- `routes/web.php`: the kitchen route group.
- `routes/console.php`: a `kitchen:check` schedule entry, registered only when the detection flag is on.
- `app/Providers/KitchenServiceProvider.php`: bindings.
- `app/Http/Controllers/SecuritySettingController.php`: 8 permission entries.
- `app/Services/Navigation/NavigationMenu.php`: the Kitchen Operations group; `can()` accepts any-of permission lists.
- `resources/views/components/nav-icon.blade.php`: 2 icons.
- `resources/views/partials/header.blade.php`: page titles.
- `tests/Feature/Kitchen/KitchenSafetyTest.php`: the migration count is now 5, and every kitchen migration must call the guard.

No report, the Report Cache, Microsoft Graph mail, Recipe Studio, Docker, nginx or `.env` was changed.

## 2. Flags

| Config / variable | Default | Effect |
|---|---|---|
| `KITCHEN_EXCEPTION_DETECTION_ENABLED` | `false` | Registers `kitchen:check --scheduled` every minute (without overlapping). `--scheduled` does nothing while this is false. `kitchen:check` without `--scheduled` runs one check on demand. |
| `kitchen.exceptions.notifications_enabled` | `false` | No notification code exists yet. Email stays off. |
| `kitchen.investigation.live_lookup_enabled` | `false` | No live Quinos lookup exists; the page states that it is disabled. |
| `kitchen.exceptions.burst` | 10 in 15 min | Burst grouping threshold. |
| `kitchen.exceptions.observation_interval_seconds` | 900 | A condition that still holds is recorded at most every 15 min, or sooner when its details change. |
| `kitchen.investigation.max_range_days` | 31 | Text searches need a date range of at most 31 days; reference searches need none. |
| `kitchen.retention.proposed_days` | 400 | Used only for the storage projection. Nothing is pruned. |

## 3. Pages and permissions

No permission is granted automatically. Each key is assigned in Security & Permissions, like any other page. The kitchen pages sit under the staff login (`staff.auth`), so existing restrictions still apply.

| Page | Route | Permission (any of) |
|---|---|---|
| Operations Overview | `kitchen.overview` | `kitchen.exceptions.view` |
| Exception Centre, detail | `kitchen.exceptions`, `kitchen.exceptions.show` | `kitchen.exceptions.view`. A reporter with only `kitchen.incidents.create` can open **their own** incidents, read-only. |
| Take, assign, note, accept/reject suggestion | POST | `kitchen.exceptions.work` or `.decide` |
| Confirm, reject, resolve, reopen; review recurrence; kitchen-match decision | POST | `kitchen.exceptions.decide` |
| Rules (no-preparation rules) | `kitchen.rules` | `kitchen.exceptions.rules` |
| Order Investigation, bill report | `kitchen.investigation`, `kitchen.investigation.show` | `kitchen.investigation.view` |
| Raw evidence (one stored row, whitelisted tables) | `kitchen.investigation.raw` | `kitchen.investigation.raw`; every view is audited as `kitchen_investigation.raw` |
| Incident Reports, report form | `kitchen.incidents`, `kitchen.incidents.create` | `kitchen.incidents.create` or `kitchen.exceptions.view` (reporters see only their own) |
| System Health | `kitchen.health` | `kitchen.health.view` |

**Differences from the design.**

- `kitchen.investigation.liveLookup` is not created, because no live lookup exists.
- Two keys were added: `kitchen.investigation.raw` (protects raw rows) and `kitchen.health.view` (collector health).

The navigation group "Kitchen Operations" shows only the pages a user may open. It works in every desktop and mobile navigation mode. The short labels for the mobile bar are Kitchen, Exception, Order Inv, Incidents and Health.

## 4. Detection (`kitchen:check`)

One run reads only application tables, inside one app-DB transaction. The default look-back is 24 hours.

| Check | Code | Fingerprint |
|---|---|---|
| A saved line routed to a Kitchen Display printer, with no kitchen record after the grace period, inside coverage | `TXN_EXPECTED_NOT_OBSERVED` | `…\|sales_line:<Quinos id>` |
| Duplicate-item group short, surplus kitchen record, quantity mismatch | `TXN_GROUP_SHORT`, `TXN_DUPLICATE_KITCHEN_RECORD`, `TXN_QUANTITY_MISMATCH` | `<code>\|match_group:<id>` |
| Ambiguous or low-confidence link; unlinked kitchen line; kitchen line removed from Quinos unexpectedly | `TXN_LINK_LOW_CONFIDENCE`, `TXN_KITCHEN_LINE_UNLINKED`, `TXN_SOURCE_REMOVED_UNEXPECTEDLY` | `<code>\|source_line:<id>` |
| Station string ambiguous, unknown or mismatched | `ROUTING_STATION_UNRESOLVED` | `…\|<status>\|sha1(station)` |
| Coverage gap; collector stale | `COL_COVERAGE_GAP`, `COL_COLLECTOR_STALE` | `…\|<from>`, `…\|<last success>` |

Not raised: lines outside coverage, lines inside the grace period, fully voided lines, lines matched by an active no-preparation rule, and lines without routing evidence. Each of these is counted in the run's `skipped` totals.

**One exception per condition.** A repeat detection adds an observation, never a second exception.

**Clearing.** When the condition no longer holds, an **Open** exception becomes **AutoCleared**, with a message that names the delay. An exception someone is working on keeps its status and only gets `condition_cleared_at`.

**Recurrence.** A closed exception whose condition comes back gets `recurred_at`, `recurrence_count + 1` and "awaiting review". It is **never reopened automatically**. When the earlier resolution was "intended by configuration" or "not required", the recurrence is recorded silently.

**Bursts.** Ten or more exceptions of one code within 15 minutes get a `BURST` parent. The children keep their own status. Resolving the parent changes none of them, and the page says so.

## 5. Staff workflow

| From | To | Who | Needs |
|---|---|---|---|
| Open | Investigating | work | (Take, or assign) |
| Investigating | Confirmed | decide | |
| Open, Investigating | Rejected | decide | a reason |
| Investigating, Confirmed | Resolved | decide | a resolution reason; a note for "other" and "cannot determine" |
| Resolved, Rejected, AutoCleared | Open (reopen) | decide | a reason |

**Concurrent actions.** Every form posts the version the user saw. The action locks the row and compares versions. If anyone changed the exception since then, including the system, the action is refused and the page shows "changed by someone else". Nothing is overwritten. `ExceptionWorkflowTest::test_concurrent_supervisor_actions_never_overwrite_each_other` covers this.

**Audit.** Every action writes a `kitchen_exception_events` row (who, when, from, to, reason) and a `staff_audit_logs` row (`kitchen_exception.*`, `kitchen_incident.*`, `kitchen_rule.*`, `kitchen_investigation.raw`).

**Notes are append-only.** A correction is a new note that refers to the original, and both stay visible.

**Kitchen match decision.** For ambiguous or low-confidence links, a supervisor confirms or rejects a candidate. The matcher then re-runs for that bill from local snapshots and keeps the decision.

## 6. Incidents

The report form asks for:

- **category**;
- **time window**: at most 24 hours, and not in the future;
- **table, bill, item and station**: all optional;
- **description**.

The result is an exception with origin `manual`, a `KIN-` reference and status Open.

- **The statement is kept apart from the evidence.** The description is stored as a `STAFF_STATEMENT` finding, with source `staff_statement` and the reporter's name. The page shows it in its own "Staff statement" box, never among the technical findings.
- **Suggestions are only suggestions.** Matching bills, lines, existing exceptions and coverage gaps are stored in `kitchen_incident_suggestions` as `suggested`, each with its evidence class, usually Uncertain. Nothing is attached until someone with the work permission accepts a suggestion. Accepting adds a `related` subject linked by staff, plus a `STAFF_LINK` finding, and is audited. Rejecting keeps the record marked as not related.

## 7. Order Investigation

**Search.** The search reads local snapshots only.

- **By reference:** Sales ID, invoice, order number, kitchen order ID, kitchen line ID, sales line ID, or exception/incident reference. A reference search needs no dates.
- **By text:** current or original table (including table history), item description, POS terminal, or employee (id or sender name), within at most 31 days. Text filters intersect.
- Candidate sets are capped at 500, with a "narrowed" notice. Results are paginated, one row per bill, with flags for moved, voids, exceptions and incidents.

**Bill report.** It includes the requested bill and the bills linked to it by recorded movements (two steps out, at most 20). It has ten sections:

1. Bill identity
2. Sales items
3. Station routing
4. Kitchen records
5. Print activity
6. Bill movements
7. Cancellation history
8. Evidence timeline (paginated)
9. Investigation findings
10. Related exceptions and incidents

Rules that hold throughout:

- **Every row shows its evidence class, source and observation time** (Confirmed, Inferred, Uncertain, Outside coverage or Unavailable), and the rule version where a rule produced it.
- **Paper printing is always "Not observable"** (Unavailable). A kitchen record is never shown as proof that a ticket printed. Reprints are confirmed *requests*, with the result "Not observable".
- **Removed records stay visible.** Records Quinos removed are shown from the local copy, marked "removed … local copy kept".
- **Unknown bills are labelled.** A bill the collector never observed gets an "Outside coverage" page, not an error.
- **Duplicate line moves are hidden.** A line move that Quinos also recorded as a transfer between the same two bills is shown once, as the recorded transfer. Otherwise a moved line is shown as an "uncertain movement". The stored relation is unchanged.

## 8. Performance and storage

- **No Quinos queries.** Exception Centre, Overview, Investigation, Incidents, Rules and Health query only the `mysql` connection. Each page test asserts this with `DB::listen`. System Health shows the collector's last recorded state and runs no probe.
- **Bounded queries.** Lists are paginated: 25 exceptions, 20 bills, 50 timeline entries, 15 runs. Exception Centre date filters are limited to 366 days, Investigation text searches to 31, and a bill report to 400 lines and 500 activity entries.
- **App-DB indexes.** Phase 1A adds indexes on:
  - sales-line, kitchen-line and activity times;
  - employee and sender;
  - table at send;
  - invoice;
  - activity target bill;
  - bill opening terminal;
  - coverage by stream.

  `kitchen_exceptions` has its own (status, assignee, code, origin, station and terminal by time). No Quinos index was touched.
- **Storage.** `php artisan kitchen:storage` (also on System Health) reports:
  - rows and, on MySQL, bytes per kitchen table;
  - the observed rows per day;
  - a projection to the proposed **400-day** retention.

  **No pruning is implemented.** Only collector run records are pruned, after 30 days, as in Phase 1.

  The local application database holds no collected rows yet (measured 2026-12-22: 0 rows, 496 KB of empty tables). Real growth can be measured only after a period of shadow collection. The expected order of magnitude is the rate of `tbl_sales_lines` plus the kitchen lines, plus a few exception rows per problem.

## 9. Tests

The full suite is **617 tests: 616 passed, 1 skipped** (the opt-in local-copy test). That is the 565 + 1 Phase 1 baseline plus 51 new tests. The one PHPUnit deprecation comes from a doc-comment in the committed Phase 1 `KitchenSafetyTest`.

| Requirement | Tests |
|---|---|
| Missing kitchen records, grace, late record | `ExceptionDetectionTest` (missing record findings, late record auto-clears, worked exception keeps its status) |
| Duplicate items, ambiguous matches | `…test_group_short…`, `…surplus_duplicate…`, `…ambiguous_and_unlinked…`; `ExceptionWorkflowTest::test_supervisor_confirms_an_ambiguous_kitchen_match` |
| Original vs current bill | `OrderInvestigationTest::test_original_and_current_bill_after_a_transfer` |
| Multiple sends | `ExceptionDetectionTest::…multiple_sends…`, `OrderInvestigationTest::test_multiple_sends_are_listed…` |
| Partial and full voids | `ExceptionDetectionTest::…fully_voided…`, `OrderInvestigationTest::test_partial_and_full_voids…` |
| Reprint activity | `OrderInvestigationTest::test_reprint_is_a_request_whose_result_is_not_observable` |
| Unavailable and outside-coverage evidence | `…test_a_line_from_before_coverage_is_outside_coverage_not_missing`, `…test_an_unknown_bill…`, `…test_every_finding_has_a_source_and_an_observation_time` |
| Collector outages | `ExceptionDetectionTest` (coverage gap raised, missing line not raised; collector stale, then auto-cleared) |
| Deduplication and recurrence | `ExceptionDetectionTest` (observation interval, closed never reopened, silent recurrence, burst); `ExceptionWorkflowTest::test_recurrence_is_reviewed…` |
| Permission restrictions | `ExceptionWorkflowTest` (no permission, viewer, investigator vs supervisor); `KitchenPagesTest` (rules, health, reporters, menu); `OrderInvestigationTest::test_raw_evidence…` |
| Incident assignment and resolution | `ExceptionWorkflowTest::test_supervisor_lifecycle…`, `KitchenPagesTest::test_incident_statement…` |
| Audit history | `ExceptionWorkflowTest::test_supervisor_lifecycle…`, `…notes_are_append_only…` |
| Concurrent supervisor actions | `ExceptionWorkflowTest::test_concurrent_supervisor_actions…`, `…system_change…stale_page` |
| Group not auto-resolved | `ExceptionWorkflowTest::test_resolving_a_burst_parent_leaves_every_child_open` |
| No Quinos queries | `KitchenPagesTest::test_every_page_renders_from_the_app_database_only`, `ExceptionDetectionTest::…only_the_mysql_connection` |
| Layouts, themes, navigation modes | Screenshots (desktop 1440, tablet 820, phone 390; light and dark; classic, rail, floating, drawer, bottom and pill), rendered from a synthetic scenario |

## 10. Trying it locally

```bash
# Run by hand against the local app database:
php artisan migrate --database=mysql --path=database/migrations/kitchen   # adds the two Phase 1A migrations
php artisan kitchen:collect --init-lookback-ids=2000                       # Phase 1 collector, local Quinos copy
php artisan kitchen:check                                                  # one detection run
php artisan kitchen:storage
```

Then grant the `kitchen.*` permissions to a test user in Security & Permissions and open `/kitchen`.

### MySQL identifier limit (fixed 2026-12-22)

The first local run stopped half-way through `2026_12_22_000002` on MariaDB 10.5. Laravel's default name for the (`quinos_item_id`, `source_created_at`) index on `kitchen_sales_line_snapshots` is 67 characters, and MySQL/MariaDB refuse identifiers longer than 64 (error 1059). SQLite, used by the tests, has no such limit.

Four default names were over the limit. They now have explicit names:

- `kitchen_sales_lines_item_created_index`
- `kitchen_sales_lines_employee_created_index`
- `kitchen_exception_subjects_subject_unique`
- `kitchen_incident_suggestions_subject_unique`

`KitchenSafetyTest::test_kitchen_identifiers_fit_the_mysql_64_character_limit_and_migrations_roll_back` now fails on any identifier over 64 characters, and checks that every `down()` works.

Locally, the cleanup dropped only the seven empty tables left behind, after a backup in `storage/app/kitchen-migration-backup/`. The remaining migrations then ran as batch 19, and the schema matched the reference.

## 11. Limitations and open items

1. **Cause grouping is not built.** Under `CFG_*`, grouping waits for the Phase 2 station mapping; only burst grouping exists. There is no bulk resolution of a group's children, by design.
2. **Merge and split of exceptions are not built.** The `merged_into_id` column exists, but no staff action uses it yet.
3. **Two codes from the design ([exception-management.md](exception-management.md)) are not implemented:** `TXN_VOID_AFTER_SEND` and `TXN_ROUTING_UNCERTAIN`. Voids after sending are shown in the investigation, but no exception is raised for them.
4. **The live Quinos lookup and notifications do not exist** (flags off).
5. **No snapshot pruning.** The 400-day retention is a proposal, shown only as a projection.
6. **Storage sizes need MySQL.** The size columns need `information_schema` (MySQL/MariaDB). On SQLite only row counts are shown.
7. **The kitchen-match decision** handles one kitchen line at a time.
8. **The migrations must be run by hand** locally, as above. They are not run automatically.
9. **Production:** gates G1–G3 and P7 (query budget, `dateIndex`) remain open. Nothing here has touched production.
