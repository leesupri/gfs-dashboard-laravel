# 28. MariaDB concurrency plan for ticket numbering and staff safeguards (Phase 6E.3A, Part G; extended in Phase 6E.3B)

**Status:** harness written, extended in Phase 6E.3B (§6) and **self-tested on SQLite only**. The MariaDB database and account are **not created**. Running against MariaDB **needs the owner's approval** (D-6E3A-8), then an administrator runs the SQL in §4.

SQLite results do not prove MariaDB behaviour: SQLite locks the whole file, MariaDB locks rows and gaps and can deadlock. The self-test proves the harness itself: that it runs every round, reads the outcome independently, and fails when a worker misbehaves.

## 1. The harness

`docs/portal-quality-audit/harness/security-concurrency/`:

- `sconc.php`: one PHP process per worker, booting the real application with its real services (`Ticket::createWithNumber()` through the HTTP kernel, `StaffAdministration`);
- `run.py`: the orchestrator. It starts all workers at one common instant, collects exactly one result row per worker, and reads the database state independently afterwards.

It follows the kitchen harness principles (`docs/kitchen-operations/evidence/mariadb-concurrency-2026-12-22/`).

| Principle | How |
|---|---|
| Exact server | `SCONC_EXPECTED_HOST` must equal the server's `@@hostname` (never printed). The app connection must be MySQL or MariaDB on this PC (`127.0.0.1`, `localhost`, `::1`) |
| Exact database | Only `gfs_portal_security_disposable`. `DATABASE()` is checked; every other connection is refused when opened; any statement naming `db_gfs_dashboard`, `db_gundaling`, `gfs_kitchen_conc_disposable`, `mysql`, `performance_schema` or `sys`, and any `USE`, `CREATE/DROP DATABASE`, `CREATE/DROP USER`, `GRANT` or `REVOKE`, is refused before it runs |
| Restricted account | Read from `information_schema` (never `SHOW GRANTS`): global `USAGE` only, privileges on the disposable database only, no grant option, no other database visible, and every privilege in §4 present. The account must differ from the application and Quinos accounts |
| Credentials | `SCONC_DB_USERNAME` and `SCONC_DB_PASSWORD` in the environment, or `SCONC_CREDENTIALS_FILE` outside the repository. Never on a command line, never in `.env`, never printed |
| Synthetic data | `prepare` runs only on an empty database (8 migrations, then a marker table); only `sconc_*` usernames may exist; earlier rounds' accounts are deactivated, nothing is deleted |
| Fail closed | A round passes only if every worker exits 0 and returns exactly one row for itself; a run passes only if all 18 rounds ran, every round has at least one expectation, and every expectation holds. Missing, extra, malformed, partial or late rows, and an empty round, fail |
| Independent check | After each round, `state` reads tickets, numbers, holders, permissions and audit rows from the database, not from what the workers said |
| Sanitised evidence | JSON reports under `storage/app/portal-quality-audit/phase6e3a/` only; no hostnames, grants or credentials |
| Refuses | `APP_ENV` other than local, `KITCHEN_SIMULATION` set, an output folder elsewhere |
| Never | Reset, drop or truncate; touch the kitchen concurrency database; read existing credential files |

## 2. Rounds

| Round | What happens | Must hold |
|---|---|---|
| `t1-distinct-forms` | 25 workers submit 25 different ticket forms at once | 25 tickets, 25 distinct numbers, no number used twice in the table, 2 mails each, all after saving |
| `t2-same-form` | 25 workers submit the **same** form (one key) | 1 ticket; 1 "saved", the rest "already submitted" or "still being sent"; 1 pair of mails |
| `t3-mail-failure` | 5 forms while mail fails | 5 tickets saved, none lost, no mail reported sent |
| `t4-ticket-rollback` | 5 forms while the ticket insert fails | 0 tickets, every worker told "not saved", no mail |
| `a1-parallel-replacements` | 10 administrators replace 10 permission sets at once | Every set applied in full, one audit row each |
| `a2-last-security-admin` | 5 security holders remove each other's access at once | At least 1 active holder remains; refusals give the last-security reason; one audit row per change or refusal |
| `a3-last-staff-admin` | The same for Staff Settings | At least 1 active staff holder remains |
| `a4-deactivate-holders` | 5 holders deactivate each other | Both permissions keep an active holder |
| `a5-separated-roles` | The sole security holder and the sole staff holder each try to strip the other | Both refused, nothing changed |
| `a6-audit-rollback` | 3 replacements while the audit insert fails | Each fails; permissions exactly as before |
| `l1-lock-timeout` | A holder keeps the lock for 6 s; 3 replacements run with a 1-second lock wait | Each fails with a lock timeout; nothing changed |
| `t5-number-after-9999` (6E.3B) | 12 forms at once when the month's last number is 9997 | 12 tickets, numbers unique and without gaps, five digits from 10000 |
| `t6-month-rollover` (6E.3B) | 6 forms dated the last second of a month and 6 the first second of the next, at once | Each month numbered on its own, unique and without gaps |
| `t7-retry-after-interruption` (6E.3B) | One worker dies right after its ticket commit; 3 resends of the same form follow | 1 ticket; the resends are told "still being sent" or "already submitted"; no mail |
| `p1-own-password-race` (6E.3B) | 6 sessions of one account change its password at once | One wins; the others are refused as stale sessions; the account has the winner's password |
| `p2-reset-and-own-change` (6E.3B) | An administrator reset races 3 self-service changes | The reset applies; at most one self-service change does; no earlier password works |
| `c1-rate-limiter` (6E.3B) | 8 workers hit one limiter key 100 times each | 800 counted, no lost increment, no zero or negative count (limiter bound to the test database, checked) |
| `a7-self-deactivation` (6E.3B) | 5 holders each try to deactivate their own account at once | All refused with the self-deactivation reason, one refusal row each, nobody deactivated |

`failclosed` (self-test only): six sabotaged workers (silent, crash, wrong row, hang, and since 6E.3B a partial worker that writes a row and then exits 3, and one that writes two rows) must each make the round fail, and a round with no workers must fail.

## 3. SQLite self-test results (2026-12-25)

| Run | Result |
|---|---|
| `selftest-1` | Two ticket rounds failed and `a6` crashed: harness defects. Rounds t3 and t4 reused t1's form keys, which the guard correctly answered "already submitted", and PHP encoded an empty audit summary as a list |
| `selftest-2` | 10 of 11 rounds passed; `l1` reported the SQLite lock as a generic `PDOException` (SQLite reports it from `beginTransaction`, unwrapped) |
| `selftest-3` | **PASS: 11 of 11 rounds, 62 of 62 expectations.** Final counts matched exactly: 31 tickets (25 + 1 + 5), 27 audit rows (10 + 5 + 5 + 5 + 2) |
| `selftest-4` | **PASS** after the required privileges were reduced to the minimum (DROP removed) |
| `failclosed-1` | **PASS: 4 of 4 sabotages detected** (no row, exit 3, a row for another worker, timeout) |

Every defect was in the harness, not the application. Reports: `storage/app/portal-quality-audit/phase6e3a/concurrency/`.

## 4. For the administrator (separate review; do not run without approval)

Minimum privileges: the harness runs eight migrations forward (`CREATE`, `ALTER`, `INDEX`, and `REFERENCES` for the foreign keys) and reads and writes synthetic rows. It never drops anything, so `DROP` is not granted.

```sql
-- Run as an administrator on the development MariaDB only. Choose the password yourself and do not share it in chat.
CREATE DATABASE `gfs_portal_security_disposable` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'gfs_security_test'@'localhost' IDENTIFIED BY '<set by the administrator>';

-- The underscores are escaped: in a database-level GRANT, "_" is a wildcard that would also match other names.
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
  ON `gfs\_portal\_security\_disposable`.* TO 'gfs_security_test'@'localhost';
-- No GRANT OPTION, no global privilege, nothing on any other database.
```

Notes:

- If the portal connects with `DB_HOST=127.0.0.1` and the server runs with `skip-name-resolve`, create the account as `'gfs_security_test'@'127.0.0.1'` instead (same grant).
- To remove everything afterwards (administrator, after the evidence is kept): `DROP DATABASE gfs_portal_security_disposable; DROP USER 'gfs_security_test'@'localhost';`

## 5. Run procedure (after approval)

From the repository root, in a shell where the operator sets the variables themselves:

1. `SCONC_EXPECTED_HOST=<the server's hostname>`, and either `SCONC_DB_USERNAME` with `SCONC_DB_PASSWORD`, or `SCONC_CREDENTIALS_FILE=<a file outside the repository: username on line 1, password on line 2>`.
2. A new, empty output folder: `SCONC_OUT=storage/app/portal-quality-audit/phase6e3a/concurrency/mariadb-1` (absolute path).
3. `python -I docs/portal-quality-audit/harness/security-concurrency/run.py check` (read-only): server, database and privilege checks.
4. `python -I docs/portal-quality-audit/harness/security-concurrency/run.py all`.
5. Keep `report-all.json` and `rounds/`. A FAIL is a finding to report, not something to retry until it passes.

Acceptance: `RESULT PASS`, 18 rounds, no worker failures, no unexpected error, and the `t1` and `a2` to `a4` invariants holding at 25 workers. Deadlocks that the application retries are allowed; a lost ticket, a duplicate number, a portal without an active holder of either permission, or an audit row without its change (or the reverse) is a failure.

## 6. Phase 6E.3B additions

Coverage against the Part G list:

| Item | Round |
|---|---|
| Number allocation, duplicates | `t1`, `t2` |
| Numbering after 9,999 | `t5` |
| Month rollover | `t6` |
| Retry after interruption | `t7` |
| Mail after commit | `t1` (mails counted after saving), `t3`, `t7` |
| Admin permission replacement | `a1` |
| Concurrent admin removal, last security admin, last staff admin | `a2`, `a3`, `a4` |
| Separate holders | `a5` |
| Self-deactivation | `a7` |
| Password change and reset, session invalidation | `p1`, `p2` (the session refusal itself: `PasswordSessionInvalidationTest`) |
| Audit consistency | every `a*` and `p*` round (one row per change and per refusal) |
| Rollback | `t4`, `a6` |
| Lock timeout | `l1` |
| Missing results, worker failure, partial execution, empty rounds | `failclosed` (silent, crash, hang, wrong, partial, double, empty) |
| Rate limiter | `c1` |

Harness defect found and fixed: the first `c1` run counted 155 of 800, because the application had bound its rate limiter to the file store at boot. The harness now rebuilds the limiter on the database store of the test connection, copies the named limits, and refuses to run unless the limiter's store is the database store (`limiter_store` in `check`).

| Run | Result |
|---|---|
| `selftest-6e3b-1` | 16 of 17 rounds; `c1` failed (the defect above) |
| `selftest-6e3b-2` | **PASS: 17 rounds, 113 expectations, 0 failed**. `t7`: 1 ticket, 3 "still being sent", 0 mails |
| `failclosed-6e3b-1` | **PASS: 6 of 6 sabotages and the empty round detected** |
| `selftest-6e3b-3` | **PASS: 18 rounds, 120 expectations, 0 failed** (adds `a7`: 5 refused as self-deactivation, 5 refusal rows, nobody deactivated) |

Finding (code reading): a resend more than 120 s after an interrupted save could create a second ticket (doc 29, §6, D-6E3B-5).

The administrator SQL in §4 is **final and unchanged**: the new rounds need no further privilege (no `DROP`, no `GRANT OPTION`, nothing outside `gfs_portal_security_disposable`). Before the MariaDB run, the administrator also needs: the server's hostname for `SCONC_EXPECTED_HOST`; the password set by the administrator, given to the operator outside chat; and a check that `gfs_kitchen_conc_disposable` is not used by this account (the grant above cannot reach it). **Not run; waiting for explicit approval (D-6E3A-8).**
