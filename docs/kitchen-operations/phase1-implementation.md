# Phase 1 implementation: read-only shadow collector

Status: **implemented for local development (2026-12-22), awaiting review.** Not committed, not deployed. Nothing in this phase has run against production Quinos. Gates G1–G3 ([roadmap.md](roadmap.md)) remain mandatory before the collector connects to production Quinos or the module is activated in production.

This note records what was built, where it differs from the design documents, what the local trial showed, and what is still open. The design documents remain the reference for intent; where this note differs, this note describes the code.

---

## 1. What exists

| Area | Files |
|---|---|
| Configuration | `config/kitchen.php` (every automatic feature off by default) |
| Migrations (app DB only, never auto-loaded) | `database/migrations/kitchen/` (3 files, 17 tables) |
| Models | `app/Models/Kitchen/` |
| Repositories | `app/Repositories/Kitchen/` (snapshots, history, relations, collector state) |
| Source access | `app/Services/Kitchen/Source/` (`ReadOnlyQuery`, `SourceGuard`, `SourceConnectionFactory`, `QuinosKitchenSource`) |
| Collector | `app/Services/Kitchen/Collector/` (cycle, runner, polling policy, failure classifier) and `app/Services/Kitchen/Sync/` (config, activity log, kitchen records, sales lines and bills) |
| Matching, routing, coverage, clocks | `app/Services/Kitchen/{Matching,Routing,Coverage,Clock}/` |
| Diagnostics and report | `app/Services/Kitchen/Health/CollectorHealth.php`, `app/Services/Kitchen/Reports/ShadowComparison.php` |
| Commands | `kitchen:collect`, `kitchen:dry-run`, `kitchen:health`, `kitchen:compare` |
| Wiring | `app/Providers/KitchenServiceProvider.php` (registered in `bootstrap/providers.php`) |
| Schedule | `routes/console.php`: a block registered only when `KITCHEN_COLLECTOR_ENABLED=true` |
| Tests | `tests/Feature/Kitchen/`, `tests/Unit/Kitchen/`, fixture `tests/Support/KitchenQuinosFixture.php` |

Existing files changed: `bootstrap/providers.php` (one line), `routes/console.php` (the conditional block). No existing report, the Report Cache, Recipe Studio, Docker, nginx or `.env` was changed.

## 2. Flags

| Variable | Default | Effect |
|---|---|---|
| `KITCHEN_COLLECTOR_ENABLED` | `false` | Registers the every-minute `kitchen:collect --scheduled` entry and the daily run-record prune. `--scheduled` does nothing while it is false. |
| `KITCHEN_ALLOW_PRODUCTION_SOURCE` | `false` | With `APP_ENV=production` the collector refuses to read Quinos unless this is true. Set only after G1–G3. |
| `KITCHEN_ALLOWED_SOURCE_HOSTS` | `127.0.0.1,localhost,::1` | Outside production the Quinos host must be one of these, so a development `.env` can never poll production. |
| `KITCHEN_ALLOW_PRODUCTION_MIGRATIONS` | `false` | The kitchen migrations refuse `APP_ENV=production` unless this is true. |
| `KITCHEN_FORBIDDEN_MIGRATION_HOSTS` | `gfs_mysql` | App-database hosts the kitchen migrations refuse (the production container). |

## 3. How a cycle runs

One cycle (`KitchenCollector::cycle`) reads Quinos with SELECT only and commits everything it writes, watermarks included, in **one application-database transaction**. A failed cycle leaves nothing behind, and the next cycle reads the same rows again; every write is keyed by the Quinos id, so re-reading is harmless.

1. Open the collector's own connection (a clone of `reports_mysql` with a 3 s connect timeout), pass the source guard, and read the database clock (`SELECT NOW()`) as a cheap first query.
2. On a stream's first cycle, start at the current maximum id (no history backfill).
3. Configuration (printers, item routing, terminals): every 5 minutes, full read of the small tables, with a new snapshot row only when a hash changes.
4. Activity log, kitchen orders, kitchen lines and sales lines (types 1 and 4): `id > watermark`, one batch per stream. A full batch marks the stream as catching up, and the next cycle follows without waiting.
5. Bounded reconciliation: re-read `(watermark − 200, watermark]` of each stream and process only ids not stored yet, as **observed late**. A kitchen line whose order is not stored yet fetches the order by key.
6. Bills: the open bills (`closed = 0`), bills that closed since the last cycle, and touched bills not stored yet. A bill whose version or values changed has its lines re-read (`sales_id IN`). A stored line its bill no longer returns is read by key: if it is on another bill it **moved**, and if it is not returned at all it was **removed**.
7. Kitchen-record re-check by primary key, in tiers by first-seen age: under 24 h and not bumped, every 30 s; bumped or older, every 15 min up to 14 days; older, daily. A record Quinos no longer returns is marked removed; `removal_expected` is set when it was bumped and older than 7 days (Quinos' own cleanup).
8. Matching for every bill touched in the cycle.
9. Clock samples are flushed. Coverage periods and collector state are updated.

The runner (`CollectorRunner`) takes the `kitchen-collector` cache lock (one collector at a time) and records a run. On failure it drops the connection and sets a backoff of 5, 10, 20 and 40 s. After 5 consecutive failures the circuit opens: one attempt per 60 s until a cycle succeeds. In scheduled mode it keeps cycling for 50 s at 5 s while orders flow, 15 s when idle and 60 s outside 07:00–23:00, and stops early rather than overlap the next minute.

## 4. Decisions and differences from the design

- **Bills are referenced by Quinos id.** `kitchen_bill_relations` (`from_quinos_sales_id`, `to_quinos_sales_id`, plus `from_table` / `to_table`) and `kitchen_match_groups` (`quinos_sales_id`) use the Quinos bill id instead of a snapshot id. A relation can name a bill that has no snapshot yet: an activity-log transfer to a bill opened and closed between reads, or a table-only transfer. [database-design.md](database-design.md) is updated to match.
- **Relation kinds.** An activity-log transfer is recorded as `transfer_partial` (evidence `activity_log`). A new line whose `arRemark` is `Trans from TBL …` is `transfer_partial` (evidence `ar_remark`, from table only). A stored line that moved to another bill with `arRemark` `TRNS FROM …` is `transfer_full`. A line that moved without that mark is recorded as `merge` with evidence `line_moved`. That label is an inference: Quinos' split behaviour has not been observed, so a split may also appear as `merge`.
- **The transfer activity row's `salesId` is the source bill** (verified on the local copy). The TBL form is written on both bills, so it is stored with one end only.
- **Pass 1 pairs closest first.** Within a group (bill, sign, exact description), every kitchen/sales pair within 30 minutes is sorted by time difference and taken while both lines are free. The first version took kitchen lines in time order. On the local copy that let an early kitchen line whose sales line had since moved away claim, at −760 s, the sales line that a later kitchen line matched at 2 s (bill 184901). This is now a regression test.
- **A group's outcome is decided after passes 2 and 3.** A kitchen line of the group that pass 2 linked to a moved line on another bill no longer counts as surplus. Only groups still short or surplus after that get low, interchangeable links.
- **Interchangeable** means another sales line of the group was within the same window of the kitchen line, so which one it is cannot be told from the records.
- **Remarks.** A kitchen line whose text equals a sales line's `remark` on the same bill gets a `remark` link. Instruction lines (type 4) match by description in pass 1.
- **Modifiers.** A child sales line (`parent_id`) named in the parent kitchen line's pipe-separated `modifiers` text gets a `modifier` link (pass 0) with the parent's confidence. When the text is cut at 250 characters or more, a prefix match on the last name gets `low` confidence.
- **Clock evidence.** Samples are taken only from rows newly read in a continuous cycle: the previous success was within 300 s, the stream was neither catching up nor first initialised, and the previous cycle was not catching up. Activity-log rows give the certain lower bound and the estimated upper bound. Sales lines give the lower bound only, because they are stamped when added on the POS, before they are saved.
- **Coverage** is tracked for activity logs, kitchen orders, kitchen lines, sales lines and bills. A gap over 300 s closes the period. The reason is `quinos_unreachable` for connection failures, `app_db_error`, `unknown` for other errors, or `collector_stopped`.
- **Re-check tiers use `first_seen_at`** (portal clock), not the Quinos time, so a record with an empty or wrong terminal time is still re-checked.
- **Development look-back.** `--init-lookback-ids=N` starts a stream's first cycle N ids below the end. It is refused in production, by both commands and by the collector.

## 5. Safety layers

1. **Migrations**: the files sit in a subfolder that `migrate` never loads by default. Every `up()`/`down()` calls `KitchenMigrationGuard::assertSafe()`, which refuses:
   - production without the flag;
   - the Quinos connection, by name or clone;
   - a target with the same database name or account as Quinos;
   - a forbidden host;
   - a database that already holds `tbl_sales`, `tbl_sales_lines`, `tbl_kitchen_orders`, `tbl_items` or `tbl_printers`;
   - a run whose `--database` is not the kitchen connection.

   An in-memory SQLite database (dry run, tests) is always allowed.
2. **No migrate command against Quinos**: a `CommandStarting` listener refuses any `migrate*` command with `--database` set to the Quinos connection, before Laravel creates its `migrations` table there. This applies to all migrations, not only the kitchen ones. The tests found that gap: without the listener, Laravel's bookkeeping table would have been created on the Quinos connection, where the SELECT-only grant was the only protection.
3. **Source guard**:
   - production is refused without `KITCHEN_ALLOW_PRODUCTION_SOURCE`;
   - outside production, only the allowed hosts are accepted;
   - on MySQL, `SHOW GRANTS FOR CURRENT_USER()` must show only read-only privileges, and grant lines are never printed.
4. **Read-only SQL**: `ReadOnlyQuery` accepts only a single SELECT (or SHOW for the grant check) with explicit columns. It refuses `SELECT *`, `FOR UPDATE`, `SLEEP`, `INTO OUTFILE` and any statement naming `image`, `pin`, `loginCard` or `attendanceCard`. The fixture contains those columns, and a test asserts that every statement sent to Quinos is a SELECT.
5. **Connection isolation**: the collector uses its own clone connection (`kitchen_quinos`). After a failure only the clone is dropped, never the reports' `reports_mysql`.
6. **Run records** keep a short code and a fixed message, never SQL, hosts, credentials or a stack trace.

MySQL 5.0.21: single SELECTs, explicit columns, `col+0` for bit columns, literal `LIMIT`, primary-key ranges or PK lists of at most 500, and the existing `tbl_sales.closed` and `tbl_sales_lines.sales_id` indexes. No CTEs, window functions, JSON SQL, temporary tables or subqueries with LIMIT. Latin1 bytes are converted from Windows-1252 into UTF-8 before storage.

## 6. Local trial (local Quinos copy, read-only, results in memory)

`php artisan kitchen:dry-run --init-lookback-ids=2000 --cycles=3`:

| | |
|---|---|
| Kitchen orders / lines | 347 / 348 (all kitchen records in the copy) |
| Station strings | 348 exact (no ambiguous, unknown or mismatch) |
| Kitchen lines linked | 341 (98 %). Links by confidence: 354 high, 5 medium, 2 low |
| Unlinked | 7, all `Take Away Food`. Each bill's matching line moved to a bill outside the 2,000-id window (bill 183150 has no lines left at all) |
| Sales lines / bills / activity events / relations | 5,807 / 642 / 711 / 33 |
| Cycle cost | First cycle: 21 queries, about 13.6 s. That includes 3,420 item snapshots and re-reading 5,183 lines of 553 bills brought in by the look-back, and has not been profiled. Second cycle: 12 queries, 1.7 s. Steady cycle with nothing new: 10 queries, 19 ms. |

`Take Away Food` is item 101 on the local copy. On the bills checked, it appears as a separate kitchen line sent again after the bill was transferred. This is worth checking with staff during G3.

## 7. Tests

The full suite is **565 passed, 1 skipped**: the 495-test v1.1.4 baseline plus 71 new tests (one of them opt-in). The scenarios asked for map to these test files:

| Scenario | Test |
|---|---|
| Normal kitchen orders | `CollectorMatchingTest::test_normal_order_…`, `test_a_second_cycle_changes_nothing…` |
| Missing kitchen records | `test_missing_kitchen_record_is_reported_only_after_the_grace_period`, `test_a_missing_line_outside_coverage_is_not_counted_as_missing` |
| Multiple preparation stations | `test_item_on_two_preparation_stations` |
| Duplicate items | `test_duplicate_items_with_equal_counts…`, `…_short_get_low_confidence`, `test_pairs_are_assigned_closest_first_within_a_group`, `test_supervisor_decisions_are_never_overwritten` |
| Modifiers and instructions | `test_modifiers_are_linked_through_the_modifiers_text`, `test_instruction_lines_and_remarks_are_linked` |
| Partial and full cancellations | `test_full_cancellation_after_sending…`, `test_partial_cancellation` |
| Transfers, merges, table changes | `BillMovementTest` (full / partial / new-bill transfer, merge, table change, same-table fallback, ambiguity) |
| Reprint activity | `BillMovementTest::test_reprint_and_print_requests_are_recorded_as_requests_only` |
| Delayed database records | `CollectorResilienceTest::test_a_record_committed_out_of_id_order…`, `test_a_kitchen_line_visible_before_its_order…` |
| Interruption and recovery | `test_a_failed_cycle_writes_nothing…`, `test_connection_failures_back_off_open_the_circuit_and_recover`, `test_an_outage_longer_than_the_lag_limit…`, `test_only_one_collector_runs_at_a_time`, `test_the_loop_adapts_its_interval…` |
| Quinos cleanup | `test_quinos_cleanup_of_bumped_orders_is_expected…`, `test_deleted_sales_line_is_kept_as_removed`, `test_bump_and_completion…` |
| Printer-routing ambiguity | `KitchenParsingTest::test_printer_routing_ambiguity_is_never_guessed`, `test_station_strings_are_tiled_byte_for_byte` |
| Terminal clocks | `CollectorResilienceTest::test_terminal_clock_bounds_come_from_continuous_reads_only` |
| Safety | `KitchenSafetyTest` (migration guards, no migrate on Quinos, production refusals, grants, read-only SQL, off by default, schedule when enabled, pruning, dry run writes nothing, health) |
| Local copy (opt-in) | `LocalQuinosCopyTest`: `KITCHEN_LOCAL_QUINOS=1 php artisan test tests/Feature/Kitchen/LocalQuinosCopyTest.php` |

## 8. Trying it locally

```bash
php artisan kitchen:dry-run --init-lookback-ids=2000 --cycles=3   # nothing written anywhere
php artisan kitchen:health --probe                                # flags, state, guarded probe

# Writing to the local app database (run by hand):
php artisan migrate --path=database/migrations/kitchen
php artisan kitchen:collect --init-lookback-ids=2000              # one manual cycle
php artisan kitchen:collect --loop                                # 50 s of cycles
php artisan kitchen:compare --from=2026-12-07 --to=2026-12-07
```

To remove the tables: `php artisan migrate:rollback --path=database/migrations/kitchen`.

## 9. Open items for review

1. **Production query budget (P7) is unverified.** Steady state per cycle is about 10 SELECTs plus re-checks: open bills, four `id >` reads, four 200-id reconciliation reads, and PK lists. Measure on production outside 08:30–18:00 during G1 before enabling.
2. **Reconciliation window of 200 ids** is a guess. Confirm it from the `observed_late` counts during shadow running (and the P6 timings in G1); widen it if late rows arrive further below the watermark.
3. **Merge or split**: moved lines without `TRNS FROM` are labelled `merge`. Split behaviour needs an operator test (G3).
4. **Table-change link**: a bill's table change is linked to its `Change table` activity entry only when that entry has been read by the same cycle or earlier.
5. **Storage growth**: sales-line snapshots grow at about the rate of `tbl_sales_lines` (types 1 and 4). Run records are pruned after 30 days. A retention policy for snapshots is a Phase 1A decision.
6. **Deployment** (when approved): `bootstrap/providers.php` and `config/kitchen.php` are new code, so the OPcache and config-cache rules apply (`deploy-update.ps1`). The kitchen migrations run separately, by hand, with `--path=database/migrations/kitchen`.
