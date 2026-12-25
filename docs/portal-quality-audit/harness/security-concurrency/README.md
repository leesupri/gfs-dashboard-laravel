# Security concurrency harness (Phase 6E.3A, Part G; extended in Phase 6E.3B)

Process-level test of ticket numbering and the staff last-holder safeguards, with real PHP processes starting together.
Phase 6E.3B added numbering past 9,999, month rollover, a resend after an interrupted save, password-change races, the rate limiter (bound to the test database; the harness refuses otherwise) and simultaneous self-deactivation: 18 rounds in all.

- `sconc.php`: one worker process (and the `check`, `prepare`, `seed`, `hold`, `state`, `fingerprint` commands).
- `run.py`: the orchestrator.

Self-test (SQLite file in the output folder, no server needed):

```
SCONC_SELFTEST=1 SCONC_OUT=<new folder under storage/app/portal-quality-audit/phase6e3a/> python -I run.py all
SCONC_SELFTEST=1 SCONC_OUT=<another new folder> python -I run.py failclosed
```

MariaDB runs only against `gfs_portal_security_disposable` with the restricted account, after approval. Plan, guards, administrator SQL and run procedure: [`../../28-mariadb-security-concurrency-plan.md`](../../28-mariadb-security-concurrency-plan.md).
