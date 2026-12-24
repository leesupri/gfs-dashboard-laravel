# MariaDB concurrency verification, Phase 6C.2G (2026-12-24)

Sanitised evidence of the run described in [phase6c2g-implementation.md](../../phase6c2g-implementation.md), sections 2.3–2.4.
There are no credentials, hostnames or staff names; the only accounts named are the synthetic `sim_*` accounts.

| File | Content |
|---|---|
| `safety-checks.json` | Part 1: the inventories (before, immediately before the reset, after), the reset, the identity and privilege summary, and the independent before/after fingerprints (table counts and the `.env` hash) |
| `report.json` | The run's full report: rounds, expectations (588, all passed), audit, fingerprint compare, builder details |
| `performance-summary.json` | Per round: calls, results, deadlocks, lock timeouts, median / P95 / max; totals and server lock counters (`summarise-p6c2g.py`) |
| `rounds/` | Every worker result of every round (65 rounds) |
| `run-log.txt` | The MariaDB run's console output |
| `selftest-log.txt`, `failclosed-log.txt` | The same rounds on a SQLite scratch copy (PASS), and the fail-closed self-test (16/16 detected) |
| `harness/` | `kconc.php`, `kconc-wb.php`, `run.py`, `summarise-p6c2g.py` as run |
| `defect-builder-settings-cache/` | The failed self-test before the fix (36 BAR items with the old mode after a change), the harness and `WorkItemBuilder.php` as they were, and the self-test after the fix |

`SHA256SUMS.txt` covers every file. The disposable database `gfs_kitchen_conc_disposable` was kept: 74 tables,
harness-owned.
