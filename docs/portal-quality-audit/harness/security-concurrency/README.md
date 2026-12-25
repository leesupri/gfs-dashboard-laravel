# Security concurrency harness (Phase 6E.3A, Part G; extended in Phase 6E.3B and 6E.3C)

Process-level test of ticket numbering and the staff last-holder safeguards, with real PHP processes starting together.
Phase 6E.3B added numbering past 9,999, month rollover, a resend after an interrupted save, password-change races, the rate limiter (bound to the test database; the harness refuses otherwise) and simultaneous self-deactivation: 18 rounds in all.
Phase 6E.3C added late resends with the durable submission key, session revocation under concurrency, route, staff and sign-in limit enforcement, a forced deadlock, audit completeness over the whole run and the Audit History index benchmark (`bench-audit`): 27 rounds in all.

After MariaDB run 1 (doc 37): the limiter is the application's `ExactRateLimiter`; `l1` holds its lock past the service's three tries; `bench-audit` puts back foreign-key indexes InnoDB dropped and compares the table's whole schema before and after; an uncaught exception exits 1. A separate `limiter` command (checks `l1` to `l8`) runs the prepared `limiter` store after `all`, on the same preparation: exact limits, independent counters, window expiry under load, clean-up during traffic, sign-in release, an unreachable limiter database, general cache rows, latency and growth.

- `sconc.php`: one worker process (and the `check`, `prepare`, `seed`, `hold`, `state`, `audit`, `bench-audit`, `fingerprint`, `lim-seed`, `lim-state` commands).
- `run.py`: the orchestrator.

Self-test (SQLite file in the output folder, no server needed):

```
SCONC_SELFTEST=1 SCONC_OUT=<new folder under storage/app/portal-quality-audit/phase6e3a/> python -I run.py all
SCONC_SELFTEST=1 SCONC_OUT=<another new folder> python -I run.py failclosed
SCONC_SELFTEST=1 SCONC_OUT=<the folder used for all> python -I run.py limiter
```

MariaDB runs only against `gfs_portal_security_disposable` with the restricted account, after approval. Plan, guards, administrator SQL and run procedure: [`../../28-mariadb-security-concurrency-plan.md`](../../28-mariadb-security-concurrency-plan.md).
