# MariaDB concurrency evidence: Phase 6B acceptance (2026-12-23)

These are the records of the Phase 6B acceptance verification, described in [phase6b-implementation.md](../../phase6b-implementation.md), section 20.

- **Database:** the isolated disposable MariaDB database `gfs_kitchen_conc_disposable`, after the one approved reset and re-preparation.
- **Sanitised:** no hostname, credentials, grant lines or fingerprints of the existing databases.
- **Earlier evidence:** the Phase 4/5 rounds have their own records in [../mariadb-concurrency-2026-12-22/](../mariadb-concurrency-2026-12-22/README.md).

## Which run is which

| Run | Time (harness clock) | Database state | Result | Files |
|---|---|---|---|---|
| **Acceptance run** | 11:46–11:54 | reset and re-prepared (the one approval) | The 22 earlier rounds passed: 274 calls, 0 deadlocks, the 3 deliberate lock timeouts only. **P6B R1/R2: 13 deadlocks**, the first-collection gap-lock defect. The harness then stopped on its own fault (an empty holdings map) before R3, so this run has no audit or compare of its own | `*-acceptance*` |
| Rerun 1 | 11:57–12:01 | no reset, lock-order fix applied | all 19 Phase 6B rounds ran, 196 calls, 0 deadlocks. F1 failed **as a test**: the 12 s hold was shorter than the request's three lock waits, so it applied once, legitimately | `*-run1*` |
| **Rerun 2** | 12:02–12:06 | no reset | **all 19 Phase 6B rounds passed**: 192 calls, 0 deadlocks, the one deliberate lock timeout. The only failure was the audit counter `service_audit_mismatch` = 5: it counted distinct request ids, and the harness reuses a few ids across runs. Re-audited with the corrected counter (request id, actor and time): every counter 0 | `*-run2*`, `audit-retest-p6b-run2.json` |
| Rerun 3 | 12:38–12:40 | no reset | R1–R6, F1 and F2 passed again: 108 calls, 0 deadlocks. It stopped at R7: the synthetic orders that fit the rounds (one ready item per order) were used up, and more would need another reset (not requested). Whole-database audit afterwards: every counter 0, 648 picked work items checked, no lost update. Compare from the acceptance baseline: unchanged | `*-run3*`, `audit-retest-p6b-run3.json`, `compare-retest-p6b-run3.json` |

## Files

| File | What it is |
|---|---|
| `report-<run>.json` | The run's report: every round's summary, the expectations, the audit, the existing-data compare (when the run reached it) |
| `rounds/<round>-<run>.json` | One row per worker result: user, action, request id, item, result (with the refusal cause where one applies), duration and start lag. Bulk requests print one row per item; the F2/F3 injected failures have no row file (sequential steps) |
| `run-log-<run>.txt` | Console output |
| `audit-retest-p6b-run2.json`, `audit-retest-p6b-run3.json` | Whole-database audit with the corrected counter, after rerun 2 and after rerun 3 |
| `compare-retest-p6b-run3.json` | Read-only compare (taken without the test account) from the fingerprint before the acceptance run's preparation to the end: `.env`, application database (72 tables) and Quinos (133 tables) unchanged |
| `revalidation-<run>.txt` | Output of `python -I -B harness/revalidate.py <run>` |
| `harness/kconc.php`, `harness/run.py` | The harness as it ran last (the server identity comes from `KCONC_EXPECTED_HOST` on the command line; nothing identifying is stored) |
| `harness/revalidate.py` | Re-derives every fail-closed rule from the stored rows and reports, without database access. Phase 4/5/named-lock rules are as in the 2026-12-22 folder, plus the Phase 6B rounds and audit counters, and the "re-audit" rules for the audit and compare files |
| `selftest-phase6b-acceptance.txt`, `failclosed-phase6b-acceptance.txt` | The harness self-test on a scratch SQLite copy with the final harness (all rounds, PASS, 199 expectations) and the fail-closed self-test (7 sabotage cases, each detected) |
| `performance-summary.json` | Section 20.7: the mixed restaurant workload at the configured rate limits (realistic data, and the heavy-pass stress run) |

## Revalidation results

| Run | Rules | Failed | Why |
|---|---|---|---|
| acceptance | 430 | 46 | the P6B R1/R2 deadlocks, the missing rounds and the missing audit/compare after the harness stopped. **Every rule of the 22 earlier rounds passes** |
| retest-p6b-run1 | 300 | 5 | F1 held too briefly, and its consequences |
| retest-p6b-run2 | 327 | 2 | the recorded old audit counter only; the 27 re-audit rules all pass |
| retest-p6b-run3 | 147 | 14 | the rounds it could not reach and the in-run audit it did not take; the re-audit rules all pass |

No single report is fully green: the acceptance run found a defect, and each rerun caught one harness fault. The evidence that the fix holds is reruns 2 and 3 together with the re-audits. Each harness correction is listed in section 20.6 of the Phase 6B document.
