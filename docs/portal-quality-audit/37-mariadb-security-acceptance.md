# 37. Phase 6E.3C: MariaDB security acceptance

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `4fd8847`. **Status:** run 1 **FAILED** (4 of 166 expectations, 1 round crashed); its causes were fixed (§3). The owner recreated the disposable database, and **run 2 PASSED**: all 27 rounds (171 expectations) and the 8 checks of the new limiter suite (35 expectations), 0 failed, both exiting 0 (§4 to §6). Everything is uncommitted, awaiting owner review.

Nothing ran in production or Quinos. The populated database, `gfs_kitchen_conc_disposable`, `.env`, real accounts and permissions were not touched. No mail was sent (array mailer) and nothing was printed. The mobile API stays off.

## 1. Setup and safeguards

| Item | Result |
|---|---|
| Database and account | `gfs_portal_security_disposable`, `gfs_security_test`, created by the owner with the doc 28 §4 statements |
| Credentials | The harness read one file named by the owner (`SCONC_CREDENTIALS_FILE`). It was not opened, printed or measured by hand. The account differs from the application and Quinos accounts (checked by the harness) |
| Server identity | `@@hostname` equal to this PC's name; MariaDB **10.5.6**, port 3306, `REPEATABLE-READ`, `innodb_lock_wait_timeout` 50 s |
| Database identity | `DATABASE()` = `gfs_portal_security_disposable`; **0 tables** before `prepare` |
| Effective privileges (from `information_schema`) | Global USAGE only; 0 grants elsewhere; no GRANT OPTION; 0 other databases visible; the 8 required privileges all present |
| Isolation | One allowed connection, rewired to the disposable database; statements naming another database, `USE`, `CREATE/DROP DATABASE/USER`, `GRANT` and `REVOKE` refused before they run. Mail `array`, queue `sync`, session `array`, log `null`, limiter on the database store of the same connection |
| Data | Synthetic only (`sconc_*` accounts, `example.test` addresses) |
| Not verified | Free connection capacity (the test account cannot read the process list). A shortage would have shown as missing worker results: there were none |

## 2. Run 1 results (`mariadb-1`, 18:14 to 18:16)

26 of 27 rounds ran; 162 of 166 expectations passed.

| Area | Rounds | Result on MariaDB |
|---|---|---|
| Ticket numbering | `t1` 25 at once, `t5` past 9,999, `t6` month rollover | **PASS**: 25, 12, 12 saved, numbers unique and contiguous, five digits after 9999 |
| Duplicate submissions | `t2` same form x 25, `t7` retry after an interrupted save, `t8` late resends (10 min, 1 h, 2 h) | **PASS**: 1 ticket each; resends told "already submitted"; the two mails sent once (`notified_at` claim) |
| Rollback | `t3` mail failure, `t4` ticket rollback, `a6` audit failure | **PASS**: tickets kept on mail failure; nothing saved on rollback; a failed audit row rolls the whole change back |
| Administrator changes | `a1` 10 parallel replacements, `a4` deactivations, `a7` self-deactivation | **PASS**: one holder of each protected permission always remains |
| Last Security Settings administrator | `a2`, `a5` | **PASS**: exactly one refusal (`last_security_admin`) |
| Last Staff Settings administrator | `a3`, `a5` | **PASS**: exactly one refusal (`last_staff_admin`) |
| Password changes and sessions | `p1`, `p2`, `s1`, `s2` | **PASS**: one change wins, the rest refused as stale; 12 of 12 sessions revoked after a reset and after a deactivation, 0 accepted after the commit |
| Deliberate deadlock | `d1` | **PASS**: one change done, one deadlock victim reported (not hung), the victim's change and audit row rolled back |
| Audit completeness | `z1` | **PASS**: 41 rows in the table, 41 found by the rounds; every row has an actor, event and time; synthetic accounts only; no password data |
| Sign-in reservations | `c4` 16 attempts at one account | **PASS**: exactly 5 reach the password check, 11 refused |
| Rate-limit counter | `c1` 8 x 100 hits | **FAIL**: 793 counted, 793 distinct of 800 |
| Route limit | `c2` 160 requests, limit 50 | **FAIL**: **65** let through |
| Per-staff limits | `c3` two accounts, limit 10 each | **FAIL**: **17** each |
| Lock timeout | `l1` | **FAIL**: 3 changes done after ~3 s instead of 3 timeouts |
| Audit index benchmark | `b1` | **Crashed** (no result row) |

Worker failures: **0**. Missing worker results: **0**. Unexpected database errors: **0** (the only database errors were the expected deadlock victim and the injected failures). Duplicate tickets: **0**. Lost updates outside the limiter: **0**. Partial transactions: **0**.

## 3. Defects found and fixed

### D1. Rate-limit counts lost on the database store (application defect, fixed)

Laravel's `RateLimiter::increment()` does `add($key, 0)`, then `increment()`, then **`put($key, 1)` when its own `add()` did not create the row but the count came back as 1**. That repair is meant for a key that expired in between. Under concurrency on InnoDB:

1. Request A's `add()` creates the row at 0.
2. Request B's `add()` finds it, so B "did not add".
3. B increments first and gets 1.
4. A increments to 2.
5. B's `put()` sets the counter back to 1.

A's hit is gone, and the next requests see a low count and pass. SQLite serialises every write, so the self-test and the earlier SQLite measurements (doc 35: 2,000 of 2,000) never showed it.

Impact: every route limit and the sign-in limits overshoot as soon as the `limiter` database store is switched on (D-6E3C-5). It is not active today, so production is not affected yet.

Fix: `App\Support\RateLimiting\ExactRateLimiter`, applied with `extend()` in `AppServiceProvider`. The cache provider is deferred and would overwrite a plain `singleton()`.
- On the database store it only ever increments, and recreates and counts a row that vanished between `add()` and `increment()`.
- If the row keeps vanishing (three tries), it refuses rather than allows.
- Other stores keep Laravel's behaviour.
- The harness builds its limiter with the same class and refuses to run otherwise.

Regression tests, in `RateLimiterPolicyTest` (14 tests):
- `test_a_counter_another_request_created_is_never_reset_by_a_concurrent_hit` replays the exact interleaving. Laravel's class ends at 1, the fix at 2.
- `test_a_counter_that_vanished_between_add_and_increment_is_counted_again`.
- `test_the_application_uses_the_exact_limiter_everywhere_and_keeps_other_stores_unchanged`.

MariaDB recheck after the fix (`mariadb-1-diag/limiter-recheck.json`, three tries each, a fresh window each time):

| Round | Run 1 | After the fix |
|---|---|---|
| `c1` 8 x 100 hits on one counter | 793 counted | **800, 800, 800** counted, all distinct, contiguous |
| `c2` 160 requests, limit 50 | 65 let through | **50, 50, 50** (110 refused each time) |

### D2. `l1` expected a timeout that the application retries (harness expectation, fixed)

`StaffAdministration` runs each change with `DB::transaction(..., 3)`. Laravel retries on a deadlock and on "Lock wait timeout exceeded". With a 1 s lock wait, each worker timed out twice, and the third try succeeded once the holder let go (6 s hold, workers starting 3 s in).

The evidence still shows the right outcome: 3 changes, 3 audit rows, none duplicated by the retries. The round now holds the lock for 12 s, beyond 3 x 1 s, so it tests the timeout path itself.

### D3. The benchmark could not remove its candidate index (harness defect; MariaDB behaviour to note)

Adding `(actor_staff_user_id, created_at)` made InnoDB silently drop the index it had created for the `actor_staff_user_id` foreign key, because the new index can enforce the key. Dropping the candidate was then refused (error 1553), and the candidate stayed in the disposable database.

The benchmark now puts back any index that disappeared, with its name and columns, before removing the candidate.

**For a future audit index migration (D-6E3B-4):** its `down()` must recreate the foreign-key index before it drops a composite index that starts with a foreign-key column.

### D4. An uncaught exception exited with code 0 (harness hardening, fixed)

Laravel's console handler renders the exception and exits 0. The orchestrator still failed closed, because it requires one result row, but the cause was hidden. Any uncaught exception now exits 1 with its class and message on stderr. `out()` refuses to print an empty line (`JSON_THROW_ON_ERROR`).

**Verification after the fixes:** full suite **1384 (1383 passed, 1 optional skip), 32,365 assertions**, 7 min 13 s, run alone; `RateLimiterPolicyTest` 14; harness SQLite self-test `selftest-6e3c-mdb-1` **PASS (27 rounds)** and `failclosed-6e3c-mdb-1` **PASS**.

## 4. Run 2 (`mariadb-2`, one preparation)

The owner recreated `gfs_portal_security_disposable` (doc 28 statements). Before anything was written:

| Check | Result |
|---|---|
| Run 1 evidence | `mariadb-1` and `mariadb-1-evidence-preserved`: SHA-256 of all 27 files identical (`mariadb-1.sha256.txt`, `mariadb-1-evidence-preserved.sha256.txt`); rechecked after run 2, unchanged |
| Server identity | `@@hostname` equal to this PC; MariaDB 10.5.6, port 3306, `REPEATABLE-READ`, lock wait 50 s |
| Database | exact name; **0 tables**; not prepared |
| Account | USAGE only globally; 0 grants elsewhere; no GRANT OPTION; 0 other databases visible; the 8 privileges present |
| Isolation | as in §1. The limiter suite's prepared store points at the same disposable connection, in the harness's processes only (`.env` and the application's configuration unchanged, the limiter not activated) |
| Migrations | the 9 listed migrations, applied by `prepare` to the disposable database only |

Commands: `run.py all` (exit **0**), then `run.py limiter` on the same preparation (exit **0**).

### 4.1 The 27 rounds

**RESULT PASS: 27 of 27 rounds, 171 of 171 expectations, 0 worker failures, 0 missing results.**

| Area | Rounds | Result |
|---|---|---|
| Ticket numbering | `t1`, `t5`, `t6` | 25, 12, 12 saved; numbers unique, contiguous, five digits after 9999 |
| Duplicates and retries | `t2`, `t7`, `t8` | one ticket each (24 and 3 and 4 resends refused as repeated); two mails each, sent once |
| Rollback | `t3`, `t4`, `a6` | tickets kept when mail fails; 0 saved on rollback; an audit failure rolls back the whole change (3 injected) |
| Administrator changes | `a1`, `a4`, `a7` | 10 parallel replacements; one holder of each protected permission always left |
| Last Security Settings holder | `a2`, `a5` | exactly 1 refusal each |
| Last Staff Settings holder | `a3`, `a5` | exactly 1 refusal each |
| Passwords and sessions | `p1`, `p2`, `s1`, `s2` | one change wins, the others refused as stale; 12 of 12 sessions revoked after a reset and after a deactivation, 0 accepted after the commit |
| Rate limits | `c1` to `c4` | **800 of 800** counted, all distinct; **50 of 160**; **10 and 10**; **5 of 16** sign-in checks |
| Lock timeout | `l1` | **3 timeouts** after the service's three tries, nothing changed |
| Deliberate deadlock | `d1` | 1 done, 1 victim reported and fully rolled back |
| Audit completeness | `z1` | **38 rows in the table, 38 found by the rounds**; all with actor, event and time; synthetic accounts only; no password data |
| Audit index benchmark | `b1` | all 5 variants measured; schema identical before and after; 0 orphan rows (§6) |

Database errors in the run, all deliberate and expected by their rounds: 3 injected failures (`a6`), 3 lock timeouts (`l1`), 1 deadlock victim (`d1`). **0 unexpected errors, 0 unexpected deadlocks, 0 duplicate tickets, 0 lost updates, 0 partial transactions, 0 administrator-protection violations.** Fingerprint: 0 rows in every table before; after, 58 tickets, 86 accounts, 120 permission rows, 100,538 audit rows (38 from the rounds, 100,000 benchmark rows, 5 x 100 timed inserts), 281 cache rows.

## 5. Limiter suite (`run.py limiter`, checks `l1` to `l8`)

`ExactRateLimiter` on the prepared `limiter` store (prefix `gfs-limiter:`), as production would run it once activated. **RESULT PASS: 8 of 8 checks, 35 of 35 expectations.**

| Requirement | Check | Result on MariaDB |
|---|---|---|
| 1. Exact enforcement under simultaneous requests | `l1`: 24 processes x 10 requests at a limit of 60, through `AtomicThrottle` | **60 let through, 180 refused** |
| 2. Independent counters for users, routes and addresses | `l2`: one burst of 36 processes: two staff members on one route, one of them on a second route, two client addresses on a public route (limit 10 each), two accounts signing in (limit 5 each) | **10, 10, 10, 10, 10, 5, 5**: no counter took from another |
| 3. Requests during expiry and a new window | `l3`: 16 processes, one counter, a request every 20 ms for 7 s, 2-second windows | **4 windows** expired and were recreated under load (3,575 requests); counts 1 to 12 each appeared exactly 4 times (none lost or repeated); **exactly 10 let through per window** (40) |
| 4. Clean-up cannot delete active counters | `l4`: 8 processes count on a live counter while `portal:limiter-prune` runs 36 times; 300 expired counters and 40 general cache rows (20 expired) seeded | live counter **800 of 800**; the **600** seeded expired rows removed (median 1.2 ms a run); every general row kept, expired ones too |
| 5. Sign-in reservations released | `l5`: 16 attempts at once from one address: 8 succeed (released), 8 fail at one account | 8 released; the failing account got **exactly 5** checks (3 refused); the address bucket keeps **exactly the 8 failures**; every successful account back to **0** |
| 6. Limiter database unavailable | `l6`: the store pointed at a port where nothing listens; a whole sign-in through the HTTP kernel, a reservation and a route request | control on the working store: right password **signs in** (302 to `/welcome`). Unreachable: right password **does not sign in** (500, no session); reservation and route request fail with error 2002; **nothing let through**. Each refusal took about 8 s (the connection timeout) |
| 7. General caching unaffected | `l7`: cache rows outside the prefix after all limiter traffic and clean-ups | other rows **281 → 281**; the 40 seeded general rows intact; every new row is a limiter row or a seeded row |
| 8. Latency, contention, growth | `l8`: 1, 4, 8, 16 processes x 100 hits on one counter | every level exact (§8) |

## 6. Audit index benchmark (`b1`, 100,000 synthetic rows)

Schema before and after (`audit-index-benchmark.json`): `PRIMARY(id)`, `staff_audit_logs_actor_staff_user_id_foreign(actor_staff_user_id)`, `staff_audit_logs_target_staff_user_id_foreign(target_staff_user_id)`, and both foreign keys to `staff_users(id)`: **identical**. InnoDB dropped both foreign-key indexes again when the `actor+created_at` and `target+created_at` candidates were added; the benchmark put them back (same names and columns) before removing each candidate, as recorded in `foreign_key_indexes_put_back`. Orphan rows: **0** for both foreign keys.

Median of 5 timed runs (ms):

| Query | Current | +created_at | +action, created_at | +actor, created_at | +target, created_at |
|---|---|---|---|---|---|
| Initial page (7 days) | 2.20 | 2.13 | 2.09 | 2.14 | 1.92 |
| Page 20 (7 days) | 62.68 | 62.15 | 63.35 | 2.96 | 2.78 |
| Date range 366 days, page 50 | 3.88 | 3.93 | 3.77 | 4.02 | 3.87 |
| Actor (366 days) | 2.30 | 2.32 | 2.43 | 2.48 | 2.07 |
| Target (366 days) | 2.03 | 2.42 | 2.16 | 2.10 | 2.26 |
| Event (366 days) | 4.90 | 4.96 | 2.90 | 5.08 | 5.00 |
| Combined target and outcome (90 days) | 5.02 | 5.15 | 5.19 | 5.64 | 2.84 |
| Search, no match (366 days) | 93.25 | 85.62 | 93.46 | 94.91 | 94.97 |
| Session deactivation lookup | 2.50 | 0.82 | 0.48 | 2.43 | 1.01 |
| Insert, per row | 1.64 | 1.80 | 1.47 | 1.52 | 1.58 |

**Recommendation: no new index (D-6E3B-4).**
- Every Audit History query stays at or under about 5 ms on the current indexes at 100,000 rows.
- The slowest, a search that matches nothing (about 93 ms), is a text scan, and no candidate changes it.
- "Page 20" dropped from about 62 to about 3 ms only for the last two variants, with the **same plan** (primary key) in all five. So the change follows the order of the runs, not the index, and is not evidence for one.
- The best gains are 2 ms on the session lookup and 2 ms on two filters, against a heavier write path and a migration whose `down()` must recreate the foreign-key indexes (D3).
- Revisit if the table passes about 1 million rows, or the no-match search passes 500 ms.

## 7. Run 1 and run 2 compared

| Item | Run 1 | Run 2 |
|---|---|---|
| Rounds completed | 26 of 27 (`b1` crashed) | **27 of 27** |
| Expectations | 162 of 166 | **171 of 171** (5 new: schema, foreign keys) + limiter suite **35 of 35** |
| `c1` counter, 800 hits | 793 counted | **800** |
| `c2` limit 50 | 65 let through | **50** |
| `c3` limit 10 per account | 17 and 17 | **10 and 10** |
| `c4` sign-in checks | 5 of 16 | 5 of 16 |
| `l1` lock timeout | 3 done after retries (hold too short) | **3 timeouts, nothing changed** |
| `b1` benchmark | crashed; candidate index left, foreign-key index lost | **measured; schema identical; 0 orphans** |
| Ticket, administrator, session, deadlock and audit rounds | PASS | PASS (same results) |
| Audit rows reconciled | 41 of 41 | 38 of 38 (run 1's `l1` saved 3 changes with their 3 audit rows; run 2 correctly refused them) |
| Exit code | 1 | **0 and 0** |

## 8. Performance (MariaDB, `ExactRateLimiter`, database store)

| Load on one counter | Time per hit (mean) | Hits a second | Exact |
|---|---|---|---|
| 1 process x 100 | 2.38 ms | about 420 | yes |
| 4 processes x 100 | 3.11 ms | about 1,280 | yes |
| 8 processes x 100 | 3.29 ms | about 2,390 | yes |
| 16 processes x 100 | 7.47 ms | about 2,120 | yes |

Compared with the earlier stores:
- The `file` store (today's default) lost 1,591 of 2,000 increments.
- The SQLite database store took about 45 ms a hit with 8 processes.
- Laravel's limiter on MariaDB lost counts (run 1).

**Contention:** one counter saturates at about 2,000 to 2,400 hits a second. The Kitchen polls (240 a minute per staff member) and the sign-in limits are orders of magnitude below that.

**Growth:** two rows per counter (the counter and its timer). The suite left 140 rows: 100 limiter rows and 40 seeded rows. InnoDB reported data 112 KiB → 128 KiB (approximate statistics). Expired counters stay until `portal:limiter-prune` (hourly) removes them, at about 1.2 ms a run for 600 rows.

**Clean-up and failure:** an unreachable limiter database makes each limited request wait for the connection timeout (about 8 s here) before it is refused.

## 9. Harness exit codes (SQLite self-test, `exitcodes-6e3c-run2/exitcodes.json`)

| Case | Exit / result |
|---|---|
| A worker crashes in every round | exit **1** (RESULT FAIL, 48 failed expectations) |
| A worker returns two rows in every round | exit **1** |
| An uncaught exception in a PHP process | exit **1**, no result row, the exception on stderr |
| A required round missing from a clean report | RESULT **FAIL** (`missing_rounds: d1-forced-deadlock`), so the run exits 1 |
| A limiter check missing | RESULT **FAIL** (`l8` missing) |
| Clean runs | exit **0** (`all`, `limiter`, `failclosed`) |

## 10. Evidence (all under `storage/app/portal-quality-audit/phase6e3a/concurrency/`, git-ignored)

| Folder | Content |
|---|---|
| `mariadb-1/`, `mariadb-1-evidence-preserved/` | Run 1, with SHA-256 manifests (`*.sha256.txt`), identical |
| `mariadb-1-diag/` | Run 1 diagnosis: fingerprints, the 1,000-row benchmark reproduction, the limiter recheck |
| `mariadb-2/` | Run 2: `report-all.json`, `report-limiter.json`, `rounds/` (27 rounds and 8 checks), `audit-index-benchmark.json`, consoles, `exit-codes.txt`; manifest `mariadb-2.sha256.txt` (37 files) |
| `selftest-6e3c-mdb-1/`, `failclosed-6e3c-mdb-1/`, `selftest-6e3c-run2-dev2/`, `exitcodes-6e3c-run2/` | SQLite self-tests of the harness after each change |

Sanitised: a search of `mariadb-2` and `mariadb-1-diag` found 0 occurrences of the server's hostname, the credentials file's path or the test account's name; there are no passwords other than the synthetic `sconc-pass-*` test values, and no real names.

## 11. Recommended production configuration

1. **Activate the database limiter store** (D-6E3C-5): `CACHE_LIMITER_STORE=limiter` in the server's `.env`, deployed with `deploy-update.ps1 -ConfigOnly`.
   - The `cache` table comes from the base migration `0001_01_01_000001`. Its presence on the production database was not checked from here (no production access): confirm it before switching.
   - `ExactRateLimiter` and the hourly `portal:limiter-prune` (at :17) take effect with it.
   - Keep the general cache store as it is.
   - Check afterwards with `php artisan portal:proxy-check`, whose limiter row turns OK.
2. **Apply the submission-key migration** `2026_12_25_000001` with the pending `2026_12_31_000002`, using `-ApproveMigrations`, outside service hours (D-6E3C-4).
3. **No audit index** (§6).
4. Keep `StaffAdministration`'s three tries on a deadlock or lock wait timeout, and the server's `innodb_lock_wait_timeout` as configured (50 s).

## 12. Remaining blockers

1. **Limiter store not active in production.** Until it is, limits run on the `file` store and overshoot under bursts (D-6E3C-5).
2. **Submission-key migration not applied.** A resend after an interrupted save can still create a second ticket until it is (D-6E3C-4).
3. **The server proxy checklist** (doc 23 §5) with `portal:proxy-check` has not been run on the server.
4. **Before any mobile API is enabled:** token revocation on password change, plus the D1 and D2 backlog items.
5. Carried over: the infrastructure readiness items recorded before Phase 3 (container checks on the server, credential rotation).

No security blocker remains in the code paths tested here: MariaDB acceptance is complete for them.

**Reliability follow-up RF-6E4-1 (recorded in Phase 6E.4, not implemented):** when the limiter store cannot be reached, sign-in is refused correctly (`l6`), but the person sees the generic 500 page after about 8 s. The intended behaviour, for a later phase:
- Authentication stays blocked. Nothing is let through when the limiter cannot count.
- The response is a generic, branded HTTP 503 ("sign-in is temporarily unavailable, try again in a few minutes").
- No host, port, driver, error number or exception text is shown. The detail stays in the log.
- No automatic retry or reload on that page.
- Authentication and rate-limit policy (limits, buckets, keys, reservations) are not changed by this follow-up.

Phase 6E.4 is a visual phase, so it changes none of this.

**Optional:**
- Shorten the unreachable-limiter wait with a connection timeout on the cache connection, so a refusal comes in about 2 s instead of 8 s.
- Measure the audit table again past 1 million rows.

## 13. Updated acceptance (MariaDB)

| Item | Before | After run 2 | Acceptance |
|---|---|---|---|
| K-1 ticket numbering, duplicates, late resends | SQLite only | **MariaDB PASS** (`t1` to `t8`) | Ready for review |
| RM-05 last-administrator protection, parallel changes | SQLite only | **MariaDB PASS** (`a1` to `a7`) | Ready for review |
| Session revocation after a password change, reset or deactivation | SQLite only | **MariaDB PASS** (`p1`, `p2`, `s1`, `s2`) | Ready for review |
| Deadlock, lock timeout and rollback | SQLite only | **MariaDB PASS** (`d1`, `l1`, `a6`, `t3`, `t4`) | Ready for review |
| Rate limits under concurrency | SQLite exact; MariaDB run 1 lost counts | **MariaDB exact** (`c1` to `c4`, `l1` to `l8`) with `ExactRateLimiter` | Ready for review; activation is D-6E3C-5 |
| Audit completeness | SQLite only | **MariaDB PASS** (`z1`, 38 of 38) | Ready for review |
| Audit index (D-6E3B-4) | SQLite: no index helps | **MariaDB: no index justified** (§6) | Owner decision |
| D-6E3A-8 MariaDB acceptance | Not run | **Done** (run 2) | Ready for review |

**Verification after run 2:** full suite **1384 (1383 passed, 1 optional skip), 32,365 assertions**, 7 min 2 s, run alone; Kitchen simulators **170 checks, 0 failed** and analytics **57, 0 failed**; `npm run build` passed.
