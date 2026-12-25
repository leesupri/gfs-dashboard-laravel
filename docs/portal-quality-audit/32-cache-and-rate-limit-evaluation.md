# 32. Cache store and rate-limit evaluation (Phase 6E.3B, Part F)

**Date:** 2026-12-25. **Status:** measured on a scratch copy of the portal (SQLite file, synthetic tickets, mail to the array transport). **No production cache change, no `.env` change** (D-6E3A-7). Findings that need MariaDB or the server are listed in §5.

## 1. What uses which store

| Use | Store | Notes |
|---|---|---|
| Rate limiter (sign-in, tickets, Kitchen feeds and actions, plain `throttle:N,1`) | `cache.default`, unless `cache.limiter` names another store | `cache.limiter` is a Laravel setting this portal does not set today |
| Ticket submission guard (`SubmissionGuard`) | `cache.default` | Needs an atomic `add` |
| Kitchen feed change generation (`FeedChanges`), Monitor seen-markers | `cache.default` | |
| Production report options (`Cache::remember`, 10 min) | `cache.default` | |
| **Smart Report Cache** | Its own `reports` store: database tables `report_cache` and `report_cache_locks` | **Not affected** by `cache.default` or `cache.limiter` |
| Sessions | `session.driver` (separate setting) | |

Locally `cache.default` is `file`; `.env.example` ships `database`. Which one the server uses is **not verified from here**.

## 2. Method

8 worker processes started at one instant, each booting the real application on one scratch SQLite file. Three configurations: everything on the **file** store; everything on the **database** store; **file** for the default cache with the limiter on a separate **database** store (`cache.limiter`).

| Experiment | What happens |
|---|---|
| E1 | 2,000 `RateLimiter::hit` calls on one key (250 per worker) |
| E2 | The same ticket form (one submission key) sent 8 times at once |
| E3 | 16 different forms from one address, limit 5 per minute |
| E4 | 40 forms from the shared LAN source, limit 25 per minute |
| E5 | 24 ticket lookups from one address (10 per address, 5 per ticket) |
| E6 | Sign-in from the same address and the same shared source after E3 to E5 used their limits |
| E7 | A counter with a 3 s decay: hits, expiry, a new hit after expiry |

## 3. Results

| | File store | Database store | File + database limiter |
|---|---|---|---|
| E1 counted of 2,000 hits | **403** (1,597 lost) | 2,000 | 2,000 |
| E1 negative counters | 0 | 0 | 0 |
| E2 tickets from 8 identical sends | 1 ticket, 2 mails | 1 ticket, 2 mails | 1 ticket, 2 mails |
| E3 accepted with limit 5 | **9** (limit overshot) | 5 | 5 |
| E4 accepted with limit 25 | **32** (limit overshot) | 25 | 25 |
| E5 lookups allowed | **8** | 5 | 5 |
| E6 sign-in after the ticket limits were used | 302 (allowed) | 302 | 302 |
| E7 expiry and restart | Correct | Correct | Correct |
| Ticket numbers unique (E3, E4) | Yes | Yes | Yes |
| Time for 250 hits per worker | about 0.37 s | 2.3 to 11.4 s | 6.1 to 12.2 s |

Readings:

- **The file store loses rate-limit increments under concurrency.** Laravel's `FileStore::increment` reads, adds one and writes back without a lock, so simultaneous requests overwrite each other. The limits are soft on the file store: under a burst, more requests get through than configured. Ticket numbers stayed unique and the duplicate-form guard held in every configuration, because `SubmissionGuard` uses `add`, which the file store does atomically with a file lock.
- **The database store counts exactly.** Each increment is a transaction. On SQLite that serialises on the whole file and was slow under contention (up to 11 s for 250 hits per worker). MariaDB locks rows, so this cost is expected to be far lower there, but it is **not measured**.
- **A separate limiter store** (`cache.limiter = database`, default cache left on file) gives exact limits without moving the rest of the cache.
- The sign-in limiter is independent of the ticket and lookup limiters (E6), in all three configurations.
- The Smart Report Cache was not touched by any configuration: its rows stayed in its own tables.

## 4. Recommendation (not applied)

1. If the server runs `CACHE_STORE=file`, set the limiter to the database store (`cache.limiter`), or move the default cache to `database` as `.env.example` already does. Either makes the limits exact. The limiter-only change is the smaller one: it does not move the Kitchen feed generation or the submission guard.
2. If the server already runs `CACHE_STORE=database`, nothing is needed: these results show it counts exactly.
3. `php artisan portal:proxy-check` already reports the cache store (Phase 6E.3A). It can be read on the server to answer which case applies.
4. Either change is a `.env` and configuration change on the server, so it goes through `deploy-update.ps1 -ConfigOnly` and needs the owner's approval (D-6E3A-7).

## 5. Needs MariaDB or the server

| Question | Why it is not answered here |
|---|---|
| Which cache store the server uses | No server access; `.env` was not read |
| Database-store throughput on MariaDB | SQLite serialises writers; MariaDB row locking is not measured |
| Cache-table growth and the lock lottery on MariaDB | The database store prunes expired rows lazily; measure on the server |
| The LAN shared-source counter under real traffic | Depends on the proxy and tunnel set-up (docs 23, 30 §4) |

Scripts and raw report: `C:\Users\S'Lee Photography\AppData\Local\Temp\claude\s\596810235953\scratchpad\xmas\qa\k6e3b\ratelimit\` (`eval.php`, `orchestrate.py`, `report-r1.json`).
