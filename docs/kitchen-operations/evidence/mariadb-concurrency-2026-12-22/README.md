# MariaDB concurrency evidence (2026-12-22, final verification 2026-12-23)

These are the regression records of the isolated MariaDB concurrency test for Phases 4 and 5.

## Which run is which

| Run | Date (WIB) | Database state | Result | Files |
|---|---|---|---|---|
| **Original, before fix** | 2026-12-22 | prepared once | FAIL: 23 deadlocks in P5 R1 (recovery request defect, fixed) | `*-before-fix*` |
| **Original, after fix** | 2026-12-22 | same database | concurrency clean; one data comparison difference (the user's confirmed Security Settings save) | `report-after-fix.json`, `run-log-after-fix.txt`, `rounds/*.json` without a suffix, `revalidation-after-fix.txt` |
| **Final run 1 (refined code)** | 2026-12-23 00:41–00:46 | reset and re-prepared (approval 1) | FAIL: 1 deadlock in P4 R5 (settings defect, fixed) | `*-final*` |
| **Targeted retest of P4 R5, first pass** | 2026-12-23 00:53 | no reset | rounds clean; compared against an older baseline (page visits in between) | `*-retest-p4r5-run1*`, `rounds/*-run1.json` |
| **Targeted retest of P4 R5** | 2026-12-23 00:56 | no reset | PASS | `*-retest-p4r5.*`, `rounds/p4-r5-*-retest{1..5}.json` |
| **Final complete run (with the settings fix and the named-lock rounds)** | 2026-12-23 01:30–01:35 | reset and re-prepared (approval 2) | **PASS** | `*-complete*`, `harness-check-*` |
 The run is described in [phase5-implementation.md](../../phase5-implementation.md), section 10.4, and reviewed in [phase5a-integration-acceptance.md](../../phase5a-integration-acceptance.md), section 7.

| File | What it is |
|---|---|
| `report-before-fix.json` | Summary of the run that found the Phase 5 request deadlock: 93 calls, 23 deadlocks (`p5-r1`) |
| `report-after-fix.json` | Summary of the run after the fix (`RecoveryService::request` locks the send row first): 164 calls, 0 deadlocks, 3 expected lock timeouts |
| `run-log-before-fix.txt`, `run-log-after-fix.txt` | Console output of the two runs |
| `rounds/*.json` | One row per worker call: user, action, result, duration and start lag. `*-before-fix.json` are the rounds of the first run. |
| `failclosed-selftest.txt` | Phase 5A self-test: sabotaged workers, an empty round and missing rounds each make the run fail |
| `harness/revalidate.py` | Phase 5A refinements: re-checks the stored reports and per-call rows against the fail-closed rules, without database access (`python -I harness/revalidate.py after-fix`) |
| `revalidation-after-fix.txt`, `revalidation-before-fix.txt` | Its output for the two runs (see below) |
| `selftest-phase5a-refinements.txt`, `failclosed-phase5a-refinements.txt` | Phase 5A refinements: the harness self-test (SQLite scratch copy) and the fail-closed self-test, run against the refined code (workflow-mode migration, cooldown) |
| `report-final.json`, `run-log-final.txt`, `rounds/*-final.json`, `revalidation-final.txt` | **Final Phase 5A verification, 2026-12-23**: the complete refined harness on a freshly reset and re-prepared disposable database (see below) |
| `report-retest-p4r5.json`, `run-log-retest-p4r5.txt`, `rounds/p4-r5-*-retest{1..5}.json`, `revalidation-retest-p4r5.txt` | The targeted retest of the one failed round after its fix (no reset) |
| `report-retest-p4r5-run1.json`, `run-log-retest-p4r5-run1.txt`, `rounds/*-run1.json`, `revalidation-retest-p4r5-run1.txt` | The first pass of that retest, kept as recorded (see below) |
| `selftest-final.txt`, `failclosed-final.txt` | The harness self-test and the fail-closed self-test before the named-lock rounds |
| `report-complete.json`, `run-log-complete.txt`, `rounds/*-complete.json`, `revalidation-complete.txt` | **The final complete run**: the 18 rounds plus 4 named-lock rounds on a freshly reset database |
| `selftest-complete.txt`, `failclosed-complete.txt` | The self-test and fail-closed self-test of the harness used for the complete run |
| `harness-check-nl-dryrun.txt`, `harness-check-nl-mutation-no-release.txt` | Harness checks made before the second reset, on the used database (not evidence of the code): the named-lock rounds as written, and the same rounds against a deliberately broken build without the release, which fails 27 expectations |
| `harness/kconc.php`, `harness/run.py` | **Archive copy** of the harness as used for the final complete run (fail-closed version, refinement rounds, named-lock rounds, `inventory`, `reset`, `retest-p4r5`). It contains no hostname: the expected server hostname must be supplied as `KCONC_EXPECTED_HOST` at run time; without it every MariaDB command refuses, and the comparison is exact. The working copy is in `storage/app/kitchen-acceptance/mariadb-concurrency/`, which is git-ignored, and it must be run from there. |

What is deliberately **not** here:

- the restricted account's credentials, which are kept outside the repository and never read into output;
- privilege (grant) lines, which are parsed by the harness and never printed;
- the inventory output before the reset beyond the summary below (it is the harness's console output only);
- the database fingerprints. They hold table names, row counts and checksums of the application database and the Quinos copy, and they stay in the git-ignored `out/` folder.

## Notes for reading the reports

- `existing_data.tables_changed` in the after-fix report lists `db_gfs_dashboard.security_permissions` and `db_gfs_dashboard.user_page_logs`. These match a Security Settings save at 22:47:30 WIB during the run, followed by page visits. That save added `kitchen.recovery.confirm`, `kitchen.recovery.handoff`, `print.test`, `print.summarySales`, `print.itemSales` and `print.receipt` for one staff user. The harness did not make it: the harness has no write access to that database. **Confirmed by the user on 2026-12-23: the save was theirs.**
- The before-fix report has no failed expectations, even though it records 23 deadlocks. At that time the harness had no per-round "no unexpected database errors" expectation. The deadlocks were found by reading the totals. The expectation was added before the after-fix run, and Phase 5A makes the harness fail closed (see the self-test).
- The MariaDB server counter `Innodb_deadlocks` did not move, although the workers received error 1213. The per-call results are the evidence.

## Re-validation with the corrected rules (Phase 5A refinements, 2026-12-23)

`harness/revalidate.py` re-derives every rule from the stored per-call rows instead of trusting the summaries: every required round present and run; no worker failure; one result row per worker item (worker completeness); no deadlock; no database error other than the lock timeouts the two lock-timeout rounds provoke; the stored rows equal the summary; the per-round outcomes (exactly one apply per item or attempt, no lost unversioned update, a repeated request id returns the same attempt, no work item in two attempts); every audit count 0; no lost work-item update; `.env` unchanged; application and Quinos databases unchanged.

| Run | Rules | Failed | Reading |
|---|---|---|---|
| after-fix | 180 | 1 | The one failure is `application and Quinos databases unchanged` (`security_permissions`, `user_page_logs`). This is the user-confirmed Security Settings save above, not the harness. Every concurrency rule passes: 0 deadlocks, 0 unexpected database errors, 0 missing worker results, 0 lost updates, 0 duplicate records. |
| before-fix | 153 | 8 | Fails, as it must: 23 deadlocks in `p5-r1` (the defect that was fixed), and the Phase 4 per-call rows of that run were never stored. It is kept only as the record of the defect. |

Limits of this evidence, stated plainly:

- The after-fix run predates the Phase 5A refinements. The refinements add no lock and no new concurrent write path to the rounds: the cooldown is checked inside the existing send-row lock, and the workflow mode is written when a work item is created, which is not a concurrent round. The SQLite self-test of the refined code passes (104 calls, 0 errors), and the fail-closed self-test still detects 6 of 6 sabotaged cases. **A fresh MariaDB run of the refined code has not been made.** It needs the disposable database re-prepared with the new migration, and that needs the user's approval first.
- A self-test on SQLite checks the harness and the application logic. It is not evidence of MariaDB locking behaviour.


That fresh run has now been made: see the next section.

## Final Phase 5A verification (2026-12-23)

Approved by the user: reset and re-prepare **only** `gfs_kitchen_conc_disposable`. Times are WIB (the application clock).

**Before the reset** (`kconc.php inventory`, read-only): development server confirmed and the same server as the application database; MariaDB 10.5.6, REPEATABLE-READ; the database name exact; the restricted account with USAGE globally and privileges on the disposable database only, no grant option, no other database visible except the default empty `test` schema (accepted earlier, proven unchanged); 69 tables, every one a copy of the simulation schema or a harness table (`migrations`, `zz_kconc_prepared`, `zz_kconc_picks`); no views, routines, triggers or events; the preparation record from 2026-12-22 present; 8 staff accounts, all synthetic (`sim_*`), no reference to any other staff id; `users` empty. Result: `harness_owned: true`, no problems. All earlier evidence was archived first (git-ignored `archive-2026-12-22/`, checksums verified). The reset dropped the 69 tables of that one database by fully qualified name and checked it empty afterwards. No other database, account privilege or `.env` was touched.

**The final run** (`python run.py all 6`, 00:41:54–00:46:29): 18 rounds, 228 concurrent calls, 0 worker failures. It added two synthetic shift leads, `sim_lead1` and `sim_lead2`, which exist only in the disposable database and are the only holders of `kitchen.recovery.override` anywhere. No real staff account was given it.

| Round | Calls | Outcome |
|---|---|---|
| P4 R1-R4 (duplicates, overlaps, partial quantities with and without a version) | 48 | each item applied exactly once; unversioned partial updates all counted |
| P4 R5 mode switch during active preparation | 8 | **failed**: one of the two concurrent switches hit a deadlock (below). Every Ready applied; modes kept; no lost update |
| P4 F1 lock timeout, F2 injected failure | 4 | 2 deliberate lock timeouts, nothing saved; rollback complete; retries succeed |
| P5 R1-R5 (duplicate and overlapping requests, concurrent authorisations, stale decisions, simultaneous handoffs and receipts) | 109 | one attempt per request id, no work item in two attempts, one decision, one handoff and one receipt per attempt |
| P5 R6 two-minute cooldown | 18 | 12 refused `cooldown`, 6 overrides without the permission refused `not_permitted`; no copy created |
| P5 R7 concurrent cooldown overrides | 20 | exactly one override copy per delivered copy; the duplicate request id returned the same attempt; short reasons refused |
| P5 R8 self-authorisation race | 15 | the requesting lead refused `self_authorise`, including with the override permission; exactly one authorisation per copy, never by the requester |
| P5 C1 cooldown expiry | 1 | after 120 s a repeat is accepted without an override |
| P5 F3 lock timeout, F4/F5 injected failures | 5 | 1 deliberate lock timeout; rollback complete |

Audit (every count 0): duplicated cases, request ids, events and work-item events; work items in two attempts; attempt version vs event count; case attempt counts; orphan attempts and cases; rows left by injected failures and lock timeouts; self-authorised attempts; override events duplicated, without audit row, or audit rows without event; copies inside the cooldown without an override; picked items whose mode changed; no lost work-item update. `.env` unchanged; application and Quinos databases unchanged (separate read-only fingerprint processes, without the test credentials).

**Defects found**

1. *Override version invariant* (found by the SQLite self-test before the MariaDB run). An override request writes two attempt events (`requested`, `cooldown_overridden`) but the attempt started at version 1. Fix: an overridden attempt starts at version 2 (`RecoveryService::request`); a regression assertion in `IntegrationAcceptanceTest`.
2. *Settings deadlock* (P4 R5). Both configurers changed HOT's preparation tracking for the first time: there was no station row yet (the winner's change record has old value *null*). `KitchenSettings::write()` reads the row with `FOR UPDATE`; on REPEATABLE-READ a locking read that finds nothing takes a gap lock, both transactions held one, and both inserts then waited on each other (error 1213). The loser got a database error instead of "changed by someone else". The same class as the Phase 5 `caseFor` defect. Fix: setting changes take turns on one named lock (`GET_LOCK`, scoped to the database name, 10 s, MySQL/MariaDB only; SQLite already admits one writer). The transaction starts after the lock, so it reads every change committed before it. The cached settings are also discarded inside the transaction, so a value read earlier in the same request can no longer pass the stale check (regression test `test_a_setting_change_is_judged_against_the_stored_value_not_one_read_earlier`, which fails without the fix).

**The retest** (`python run.py retest-p4r5 5 4`, no reset, on the database the final run left). Each of 5 iterations first resets HOT to the system default, so both concurrent switches again meet a missing station row, then runs the full P4 R5 round. Result: PASS, 30 calls, 0 deadlocks, 0 database errors, every switch race `changed` + `refused:stale`, one change record each, every Ready applied, modes kept, the whole-database audit 0, application and Quinos databases unchanged.

The first pass of the retest (`-run1`) passed every round too: 30 calls, 0 deadlocks. Its comparison used the final run's baseline and listed `db_gfs_dashboard.user_page_logs`. That table gained two rows at 00:50:13 and 00:50:15: GET visits to Security Settings on `127.0.0.1:8000` by a signed-in staff account, 3.5 minutes after the final run ended and before the retest started. The harness makes no HTTP requests and its account has no access to that database. The retest then takes its own baseline just before it, as the full run does, and keeps the comparison with the older baseline in the report (`existing_data_since_final_run_baseline`) for reading by hand.

**Re-validation** (`python -I harness/revalidate.py <run>`):

| Run | Rules | Failed | Reading |
|---|---|---|---|
| final | 290 | 5 | all five are the P4 R5 deadlock (the defect above). Every other rule passes |
| retest-p4r5 | 145 | 0 | |
| retest-p4r5-run1 | 145 | 1 | the comparison with the older baseline (the page visits above) |
| after-fix, before-fix | 180, 153 | 1, 8 | unchanged from the earlier re-validation |

*At the time:* a second complete run of the whole harness with the settings fix was not yet done. It was approved and made next (below).

The disposable database is kept (not dropped): `drop_check` lists 69 tables to drop by hand after review.

## Final complete run (2026-12-23, second approval)

Approved by the user: reset and re-prepare **only** `gfs_kitchen_conc_disposable` once more, then run every round against the refined code including the `KitchenSettings` fix, with named-lock regression scenarios.

**Before the reset.** All evidence was archived (git-ignored `archive-2026-12-23-before-complete-run/`, 131 files including a copy of this folder, checksums verified). The two earlier archives were verified again. The inventory was repeated, with the same result: the development server, and the same server as the application database. Only the disposable database is granted, with no grant option. There are 69 harness tables and no views, routines, triggers or events. All 10 staff accounts are synthetic (8 simulation accounts and the 2 synthetic leads), with no foreign references. `harness_owned: true`, no problems. The reset dropped 69 tables of that one database and found it empty. No account privilege, `.env` or other database was touched.

**The run** (`python run.py all 6`, 01:30:38–01:35:39): **PASS.** 22 rounds and 253 calls: 0 deadlocks; 3 lock timeouts and 3 injected failures, all deliberate and all rolled back; 0 other database errors; 0 worker failures. All 170 harness expectations passed, every audit count is 0, there was no lost update, `.env` is unchanged, and the application and Quinos databases are unchanged.

The named-lock rounds:

| Round | What it proves | Result |
|---|---|---|
| `nl-r1` first changes at different stations | 7 first-time rows (HOT, BAR, PASTRY × 2 keys, plus a system key) at the same instant, by three configurers. This is the situation that deadlocked, now across stations. | 7 × `changed`, one change record each. The calls took turns: 16 ms to 113 ms, the slowest waited 113 ms. No session holds the lock afterwards. |
| `nl-r2` lock held elsewhere | Another session holds this database's lock. Each change waits the bounded time (2 s in this round), is refused and writes nothing. After the release, each succeeds. | 3 × `refused:busy` at 2.0 s, values and change records unchanged; 3 retries `changed` |
| `nl-r3` other namespace | A lock with the same purpose for another database name does not block this database | 3 × `changed`, 14–44 ms |
| `nl-s1` every path, one connection | success; early returns (same value; reset without a row); stale refusal; validation rollback; exception rollback; a call inside an open transaction (refused before any lock); a lock held by another session (refused after the bounded 1 s); the same connection reused afterwards; restore. After each step: no lock held on this or another session, the same connection, no open transaction. GET_LOCK and RELEASE_LOCK ran outside any transaction, and the lock was held by this session during every write. | all 10 paths as expected; free for another session at the end; name scoped to the database |

**Re-validation:** `python -I harness/revalidate.py complete`: **406 rules, 0 failed.**
