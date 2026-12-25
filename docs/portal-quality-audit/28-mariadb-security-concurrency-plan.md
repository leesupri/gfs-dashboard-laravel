# 28. MariaDB concurrency plan for ticket numbering and staff safeguards (Phase 6E.3A, Part G; extended in Phase 6E.3B and 6E.3C)

**Status:** harness written, extended in Phase 6E.3B (§6) and Phase 6E.3C (§7: 27 rounds), and **self-tested on SQLite only**. The MariaDB database and account are **not created**. Running against MariaDB **needs the owner's approval** (D-6E3A-8), then an administrator runs the SQL in §4.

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
| Synthetic data | `prepare` runs only on an empty database (9 migrations since 6E.3C, then a marker table; a database prepared earlier gets the newer migration); only `sconc_*` usernames may exist; earlier rounds' accounts are deactivated, nothing is deleted |
| Fail closed | A round passes only if every worker exits 0 and returns exactly one row for itself; a run passes only if all 27 rounds ran, every round has at least one expectation, and every expectation holds. Missing, extra, malformed, partial or late rows, and an empty round, fail |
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
| `t8-late-resends-durable-key` (6E.3C) | One request saves and dies before mailing; 4 resends 10 min, 1 h and 2 h later (two at the same moment), after the cache claim expired | 1 ticket; all 4 told "already submitted"; the 2 mails sent exactly once; `notified_at` set |
| `s1-reset-revokes-sessions` (6E.3C) | 12 sessions of one account checked continuously while an administrator resets its password 1 s after the start | Every session ends refused; none accepted again; no check that began after the commit accepted it; 1 audit row |
| `s2-deactivation-revokes-sessions` (6E.3C) | The same with a deactivation | The same |
| `c2-route-limit-enforced` (6E.3C) | 16 processes x 10 requests at one route limit of 50 (`AtomicThrottle`) | Exactly 50 let through, 110 refused |
| `c3-staff-limits-separate` (6E.3C) | Two accounts, 8 processes each x 4 requests, limit 10 a minute each (`StaffThrottle`) | Exactly 10 each |
| `c4-sign-in-reservations` (6E.3C) | 16 sign-in attempts at one account at once (`LoginThrottle::reserve`) | Exactly 5 reach the password check, 11 refused |
| `d1-forced-deadlock` (6E.3C) | Two administrator changes take the same two account rows in reverse order | Each account fully changed or untouched; on MariaDB one completes and one is reported as the deadlock victim (rolled back with its audit row), never hung; on SQLite the second waits |
| `z1-audit-completeness` (6E.3C) | Reads the whole audit table after every round | Every row has an actor, an event and a time; synthetic accounts only; no password data; exactly the rows the rounds found |
| `b1-audit-index-benchmark` (6E.3C) | `bench-audit`: 100,000 synthetic audit rows (3,000 in the self-test), the Audit History queries timed with the current indexes and with each candidate from doc 31 (added with `ALTER TABLE ... ADD INDEX`, removed with `ALTER TABLE ... DROP INDEX`), plus `EXPLAIN` | Every variant measured; the table's own indexes restored; result in `audit-index-benchmark.json` |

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

Minimum privileges: the harness runs nine migrations forward (`CREATE`, `ALTER`, `INDEX`, and `REFERENCES` for the foreign keys) and reads and writes synthetic rows. It never drops a table or database and never truncates, so `DROP` is not granted. The audit benchmark removes its temporary index with `ALTER TABLE ... DROP INDEX`, which needs `INDEX`, not `DROP`. None of the nine migrations drops, renames or truncates anything in `up()` (checked 2026-12-25).

**Step 1, before creating anything (read-only).** Stop if either count is not 0. Note `@@skip_name_resolve` for the host part of the account (see the notes below).

```sql
SELECT @@hostname, @@version, @@port, @@skip_name_resolve;
SELECT COUNT(*) AS db_exists   FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'gfs_portal_security_disposable';  -- must be 0
SELECT COUNT(*) AS user_exists FROM mysql.user WHERE User = 'gfs_security_test';                                        -- must be 0
```

**Step 2, create (one statement at a time; stop at the first error).** Neither `CREATE` uses `IF NOT EXISTS`, so an existing database or account is an error, not a silent reuse.

```sql
-- Run as an administrator on the development MariaDB only. Choose the password yourself and do not share it in chat.
CREATE DATABASE `gfs_portal_security_disposable` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'gfs_security_test'@'localhost' IDENTIFIED BY '<set by the administrator>';

-- The underscores are escaped: in a database-level GRANT, "_" is a wildcard that would also match other names.
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
  ON `gfs\_portal\_security\_disposable`.* TO 'gfs_security_test'@'localhost';
-- No GRANT OPTION, no global privilege, nothing on any other database.
```

**Step 3, verify (read-only).** Replace `localhost` with `127.0.0.1` in the grantee if the account was created that way.

```sql
-- Only USAGE globally (USAGE means no privilege).
SELECT PRIVILEGE_TYPE FROM information_schema.USER_PRIVILEGES WHERE GRANTEE = '''gfs_security_test''@''localhost''';
-- Exactly 8 rows, all on gfs\_portal\_security\_disposable, IS_GRANTABLE = NO.
SELECT TABLE_SCHEMA, PRIVILEGE_TYPE, IS_GRANTABLE FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE = '''gfs_security_test''@''localhost''';
-- 0 and 0: no table or column grants.
SELECT (SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES  WHERE GRANTEE = '''gfs_security_test''@''localhost''') AS table_grants,
       (SELECT COUNT(*) FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE = '''gfs_security_test''@''localhost''') AS column_grants;
-- Underscores: the stored name must show the backslashes, gfs\_portal\_security\_disposable. Without them,
-- each "_" would match any character (for example gfsXportal...), which would widen the grant.
SELECT Host, Db FROM mysql.db WHERE User = 'gfs_security_test';
-- Anonymous accounts: both must be 0. A mysql.db row with an empty User applies to every account, so it could
-- give this account another database. If either is not 0, report it; do not change it for this run.
SELECT (SELECT COUNT(*) FROM mysql.user WHERE User = '') AS anonymous_users, (SELECT COUNT(*) FROM mysql.db WHERE User = '') AS anonymous_db_rows;
-- Empty database: must be 0.
SELECT COUNT(*) AS tables_in_db FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'gfs_portal_security_disposable';
-- Capacity: max_connections minus in_use must be at least 40.
SELECT @@max_connections AS max_connections, (SELECT COUNT(*) FROM information_schema.PROCESSLIST) AS in_use;
```

Notes:

- Host part: MariaDB treats a TCP connection from `127.0.0.1` as `localhost` unless the server runs with `skip-name-resolve`. So with `@@skip_name_resolve = 0` use `'gfs_security_test'@'localhost'` (as above); with `1`, create the account as `'gfs_security_test'@'127.0.0.1'` instead (same grant). Either way only this PC can connect.
- Password: unique to this account (not the Kitchen concurrency account's, not the application's), typed in the client interactively so it does not land in a command history. The harness reads it from `SCONC_CREDENTIALS_FILE`, a new file outside the repository that nobody prints.
- To remove everything afterwards (administrator, after the evidence is kept): `DROP DATABASE gfs_portal_security_disposable; DROP USER 'gfs_security_test'@'localhost';`

## 5. Run procedure (after approval)

From the repository root, in a shell where the operator sets the variables themselves:

1. `SCONC_EXPECTED_HOST=<the server's hostname>`, and either `SCONC_DB_USERNAME` with `SCONC_DB_PASSWORD`, or `SCONC_CREDENTIALS_FILE=<a file outside the repository: username on line 1, password on line 2>`.
2. A new, empty output folder: `SCONC_OUT=storage/app/portal-quality-audit/phase6e3a/concurrency/mariadb-1` (absolute path).
3. `python -I docs/portal-quality-audit/harness/security-concurrency/run.py check` (read-only): server, database and privilege checks.
4. `python -I docs/portal-quality-audit/harness/security-concurrency/run.py all`.
5. Keep `report-all.json` and `rounds/`. A FAIL is a finding to report, not something to retry until it passes.

Acceptance: `RESULT PASS`, 27 rounds, no worker failures, no unexpected error, and the `t1` and `a2` to `a4` invariants holding at 25 workers. A deadlock is allowed only where a round expects it (`d1`) and only when the victim's change rolled back completely; anywhere else it is a finding (the application does not retry deadlocks today); a lost ticket, a duplicate number, a portal without an active holder of either permission, or an audit row without its change (or the reverse) is a failure.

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

## 7. Phase 6E.3C additions

Coverage against the Part E list:

| Item | Round |
|---|---|
| Ticket concurrency, duplicate submission prevention | `t1`, `t2`, `t7`, `t8` (durable key, late and simultaneous resends, mails once) |
| Administrator concurrency, last-administrator protection | `a1` to `a5`, `a7` |
| Session revocation | `s1` (password reset), `s2` (deactivation) |
| Rate-limit enforcement | `c1` (counting), `c2` (route limit), `c3` (per staff member), `c4` (sign-in reservations) |
| Transaction failures and rollback | `t4`, `a6`, `d1` |
| Lock timeouts and deadlocks | `l1`, `d1` |
| Audit completeness | every `a*`, `p*`, `s*` and `d1` round, then `z1` over the whole table |
| Audit History index benchmark | `b1` |

Harness changes:
- `prepare` adds migration `2026_12_25_000001` (submission key) in the disposable database. It is never applied to the populated development database.
- `t7` now expects the never-sent mails to go out once (the 6E.3B expectation "no mail from a resend" described the defect fixed in doc 34).
- A deadlock is classified even when Laravel rethrows it from a nested transaction without an error code.
- New commands `audit` and `bench-audit`.
- New worker actions `session-check`, `throttle`, `staff-throttle`, `login-reserve` and `deadlock`.

| Run | Result |
|---|---|
| `selftest-6e3c-1` | **PASS: 27 rounds, 169 expectations, 0 failed.** `t7`: 1 ticket, 3 "already submitted", 2 mails, notified. `t8`: 4 "already submitted", 2 mails. `s1`/`s2`: 12 of 12 sessions revoked, 0 late acceptances. `c2`: 50 of 160. `c3`: 10 and 10. `c4`: 5 of 16. `d1`: both completed (SQLite waits). `z1`: 39 rows, 39 found. `b1`: 3,000 rows, indexes restored |
| `failclosed-6e3c-1` | **PASS: 6 of 6 sabotages and the empty round detected** |

### Harness changes after MariaDB run 1 (doc 37)

- The limiter is built as `App\Support\RateLimiting\ExactRateLimiter`, the application's class; the harness refuses to run on any other.
- `l1` holds the lock for 12 s (was 6 s), longer than `StaffAdministration`'s 3 tries x 1 s lock wait, so it tests the timeout itself.
- `bench-audit` puts back any foreign-key index InnoDB dropped when a candidate was added, before removing the candidate.
- An uncaught exception exits 1 (Laravel's console handler exited 0); `out()` refuses to print an empty line.

### Exact minimum requirements for the MariaDB run

| Requirement | Value |
|---|---|
| Server | The development MariaDB on this PC (10.5.6 locally; the harness records `@@version`), InnoDB, reachable at `127.0.0.1` / `localhost` |
| Database | `gfs_portal_security_disposable`, `utf8mb4` / `utf8mb4_unicode_ci`, **empty** at the first `prepare`. Separate from `gfs_kitchen_conc_disposable`, which the harness refuses to name and the grant below cannot reach |
| Account | `gfs_security_test`@`localhost` (or `@127.0.0.1` with `skip-name-resolve`). It must differ from the application and Quinos accounts |
| Privileges | `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES` on `gfs\_portal\_security\_disposable`.* only. No `DROP`, no `GRANT OPTION`, no global privilege, nothing elsewhere. The new rounds need nothing more: the submission-key migration and the benchmark's `ADD INDEX` / `DROP INDEX` use `ALTER` and `INDEX`; `DELETE` is the cache store's |
| Server settings, read, never changed | Isolation as configured (`@@tx_isolation`, recorded); `innodb_lock_wait_timeout` as configured (the `l1` round lowers it for its own session only, to 1 s); `max_connections` with at least **40 free** (25 workers + the lock holder + the orchestrator's commands) |
| Disk | Under **200 MB**: about 30 to 60 MB for the 100,000 benchmark rows (InnoDB estimate, doc 31) plus a few MB for the rounds. `SCONC_BENCH_ROWS` lowers it |
| Time | About 10 to 15 minutes |
| Operator inputs | `SCONC_EXPECTED_HOST` (the server's hostname), the account's password given outside chat (`SCONC_DB_USERNAME` + `SCONC_DB_PASSWORD`, or `SCONC_CREDENTIALS_FILE` outside the repository), and a new `SCONC_OUT` folder |

The administrator `CREATE` and `GRANT` statements in §4 are **unchanged**; the read-only checks before and after them (steps 1 and 3) were added when the run was approved in principle (2026-12-25). **Not run; no database created, reset or migrated; waiting for explicit approval (D-6E3A-8).**
