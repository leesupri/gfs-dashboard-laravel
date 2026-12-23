# MariaDB concurrency evidence: Phase 6B final acceptance (2026-12-23)

The complete run after the one additional approved reset of `gfs_kitchen_conc_disposable`, the development MariaDB 10.5.6 server
(REPEATABLE READ), section 21 of `../../phase6b-implementation.md`. Synthetic data only. Sanitised: no hostname, account name, password,
grant line or e-mail address appears in any file. Times are the harness clock (one hour ahead of the application's WIB clock).

## The run

| | |
|---|---|
| Preparation | one reset, then one fresh preparation (68 tables, 11,506 synthetic rows) from the simulator's synthetic orders |
| Run | 14:08–14:26 (harness clock), `run.py all 6`: all 22 earlier rounds, all 19 Phase 6B rounds and the 8 final rounds, 50 round records, 511 calls |
| Contention | 0 deadlocks (also none retried by the application), 0 worker failures, 0 unexpected database errors. The 3 lock timeouts are the deliberate ones of P4 F1 (2) and P5 F3 (1). 276 row-lock waits in all |
| Fixtures | checked before the first Phase 6B round: needed (sends) min3 20, min2 55, min1 107, shared 3, ×1.25 margin; available 371 / 519 / 546 / 43 |
| Audit | every counter 0, 348 picked work items checked, no lost update, no row left by an injected failure or a lock timeout, one audit entry per applied request |
| Existing data | `.env` unchanged; the application database (72 tables) and Quinos (133 tables) unchanged (separate read-only fingerprint processes, without the test account's credentials) |
| Harness verdict | **FAIL on 3 of 370 expectations**: P6B F1 and P6B S1 expected exactly two attempts when busy (see below) |
| Offline revalidation | `revalidation-final.txt`: **930 rules, 0 failed**, with the corrected rule for F1 and S1 re-derived from the stored rows |

### The three failed expectations (harness defect, not an application defect)

The harness assumed that a 2 s lock wait ends after 2 s. MariaDB 10.5 checks lock waits once a second, so it ends after 2–3 s. Every lock
timeout in this run took 3.03–3.04 s, including the Phase 4 and 5 rounds that do not use the new code. After a 3.03 s first attempt a
second one could not finish inside the 5 s budget, so the application (correctly, by its own rule) did not start it and answered `busy`
after 3.04 s, nothing saved. The harness had required exactly two attempts. Corrected rule (`run.py` `busy_ok`, `revalidate.py`): one or
two attempts, a single one only when a second could not fit the budget, at least one full lock wait, under 5 s. The session results were
all correct: the session value was 7 before and after every path (success, refusal, exception, busy, unknown outcome, reuse), the global
value (50) was never changed, all six actions ran on one connection, and no transaction was left open.

A run whose own report says PASS would need another reset. That was not done: the instructions say to stop before any further reset.

## Files

| File | What it is |
|---|---|
| `report-final.json` | the harness report (all expectations, the audit, the fixture capacity, the fingerprint compare) |
| `rounds/*-final.json` | the per-call rows of every concurrent round |
| `run-log-final.txt` | the console log of the run |
| `revalidation-final.txt` | `python harness/revalidate.py final`: re-derives every rule from the rows, without database access |
| `selftest-final.txt` | the harness self-test on a SQLite scratch copy before the reset: PASS, 300 checks |
| `selftest-final-corrected-harness.txt` | the self-test again after the F1/S1 rule correction: PASS |
| `failclosed-final.txt` | the fail-closed check before the reset: 12/12 sabotaged cases detected (worker exit, crash, partial result, hang, empty round, a missing round, a deadlock the application retried, an unexpected busy, an unrelated database error, short fixtures, a deleted audit entry, a missing final round); positive control (one request id reused on two items) counted 0 |
| `harness/` | `kconc.php`, `run.py`, `revalidate.py` as run (with the corrected F1 and S1 rule) |
| `performance-scale-summary.json`, `harness/perfscale.php` | the feed profile at 25–500 active orders on the simulation databases (section 21.6) |

The previous evidence (the Phase 6B acceptance run and reruns 1–3) was archived before the reset in the harness directory,
`archive-2026-12-23-before-phase6b-final/` (191 files, SHA-256 verified), and stays in `../mariadb-concurrency-2026-12-23-phase6b/`.
