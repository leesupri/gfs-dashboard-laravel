# 35. Rate limiter reliability: separate policies, exact enforcement, prepared database store (Phase 6E.3C, Part B)

**Date:** 2026-12-25. **Status:** two enforcement defects found and fixed in code. The database-backed limiter store is **prepared, not active**: `.env` was not changed and no cache store was switched on the populated development database. Measured with real parallel HTTP requests on scratch SQLite copies only. MariaDB behaviour is unverified (harness rounds `c2` to `c4`, doc 28).

Builds on doc 32 (6E.3B: store evaluation) and closes D-6E3B-2 (address-keyed plain limits).

## 1. Policies and their counters

Every policy has its own key. The test `test_display_polling_actions_exports_and_public_limits_never_share_a_counter` resolves them all for one request and finds them distinct.

| Policy | Limit | Keyed on |
|---|---|---|
| Public sign-in requests (`throttle:login`) | 60/min per verified address, 300/min per shared LAN source | Address or source |
| Public sign-in failures (`LoginThrottle`) | 5/min per account, 5 per account + address, 30 per address, 60 per shared source | Hashed account and address |
| Public support tickets (`TicketThrottle`) | 5 per 10 min and 20 per hour per address; 25 per 10 min and 60 per hour per shared source; 3 per 10 min per email; lookups separately | Hashed address and email |
| Authenticated staff, plain limits (`staff.throttle:N,1`, 14 routes) | 5 to 60/min, per route | **Staff member + route** (was: the address, shared by everyone) |
| Kitchen display polling | Monitor feed and receipts 240/min; Expo and Runner feeds 240/min | Staff member + limiter |
| Kitchen operational actions | Acknowledge, progress and correct 120/min; Runner actions 120/min; recovery 30/min | Staff member + limiter |
| Downloads and exports | Kitchen exports 10/min; analytics 30/min; report cache 10/min | Staff member + limiter |
| Session status and activity | None (they do no work) | |

### Defect 1 (fixed): every plain staff limit shared one counter per address

Laravel's `throttle:N,1` keys on the address when there is no Laravel user, and the portal's staff sign-in is its own. So all 14 such routes shared one counter per address. Everyone behind the office LAN source or the tunnel shared one allowance, and one person's burst on one page refused colleagues on other pages.

`App\Http\Middleware\StaffThrottle` keys on the signed-in staff member and the route name. It is sorted after `StaffAuth`, so nothing public can reach it, and it cannot reach the public counters.

## 2. Defect 2 (fixed): limits let extra requests through under concurrency

Laravel's `ThrottleRequests` **checks** the count and **then** adds to it. Requests that arrive together all read the same count below the limit, and all pass. The sign-in failure counters were worse: the check came before the password hash (about 300 ms) and the count after it, so every guess sent in that window passed.

Measured: 8 to 16 parallel processes, real HTTP requests through the kernel, scratch SQLite copy, `file` default cache with the prepared `limiter` store.

| Check | Limit | Before | After |
|---|---|---|---|
| Change password, staff A and B at once, 32 requests each | 10 each | 15 and 15 | **10 and 10** |
| Sign-in requests, one address, 80 at once | 60 | 64 | **60** |
| Failed sign-ins reaching the password check (from those 60) | 30 per address | n/a | **30**, then 30 refused |
| 16 wrong passwords at one account at the same moment | 5 | all could pass (see text) | **5 checked**, 11 refused |
| Kitchen Monitor feed, 320 at once | 240 | 241 | **240** |
| Kitchen actions, the same member at the same time | 120 | 121 | **120** |
| Exports, 24 at once | 10 | 13 | **10** |
| Tickets from the shared source, 40 at once (1 used before) | 25 | 24 (already exact: `TicketThrottle` counted first) | 24 |

The fixes:

| Part | Fix |
|---|---|
| `App\Http\Middleware\AtomicThrottle` | Registered as the `throttle` alias, so it covers every named and plain route limit; `StaffThrottle` extends it. It counts first (`hit()`, an atomic increment) and refuses when the returned count passes the limit. Refused requests stay counted. The window is fixed from its first request, so this never lengthens a wait. Limits with an "after" callback keep Laravel's order. Responses, `Retry-After` and the 429 page are Laravel's own; `X-RateLimit-Remaining` never goes below 0 |
| `LoginThrottle::reserve()` / `release()` | The web and API sign-in reserve the attempt in every layer **before** the password check. A success hands it back: it clears the account's counters (as before) and takes 1 off the address counters, which count failures only. The mobile API is unchanged otherwise and stays off by default |

**MariaDB (doc 37, D1).** On InnoDB, Laravel's own `RateLimiter::increment()` lost counts on the database store: its `put($key, 1)` repair overwrote a concurrent increment (793 of 800 counted; 65 of 50 let through). `App\Support\RateLimiting\ExactRateLimiter` removes the overwrite on the database store; rechecked on MariaDB, 800 of 800 and 50 of 50. The SQLite figures below were not affected, because SQLite serialises writes.

**Store requirement.** The exact result needs a store whose increment is atomic: the database store (or Redis). On the `file` store, increments are lost under concurrency: 2,000 parallel hits counted 409 (doc 32 found the same). Limits there still overshoot: 13 of 10, 68 of 60, 251 of 240. This is why the database store is prepared (§3).

Tests:
- `tests/Feature/RateLimiterPolicyTest.php`, 11 tests: alias and subclassing; exactly 10 of 12 pass; remaining count never negative; a refused request does not extend the wait; sign-in reservations (8 at once: exactly 5 pass); a success gives back the LAN source count; the sixth failure is refused even with the right password; independence of the policies; the prepared store; pruning; fail closed.
- Proxy-check row: `ProxyConfigurationCheckTest`.
- Sign-in, API and Kitchen limit tests unchanged and passing: LoginSecurity, HttpsProxy, MobileApiContainment, TicketRateLimit, KitchenMonitor, PreparationWorkflow and KitchenReportExport (190 tests with the session tests).

## 3. The prepared database store (not active)

`config/cache.php`:
- `'limiter' => env('CACHE_LIMITER_STORE') ?: null`. Empty means the limiter uses the default store, as today.
- Store `limiter`: `driver=database`, the application connection, table `cache`, prefix `gfs-limiter:`.

The general cache store is not changed by it.

| Measured (scratch SQLite) | Result |
|---|---|
| Lost increments, 8 processes x 250 hits on one counter | **0**: 2,000 counted (file store: 409) |
| Queries per hit | 6 for the first hit of a window, then 4 (two existence reads, a read and an update); 1 for a check |
| Time per hit | 4.9 to 6.2 ms uncontended; about 45 ms when 8 processes hit one counter at once (SQLite has one writer; MariaDB locks per row: to be measured) |
| Extra load, estimate | A Kitchen screen polling every 5 s adds about 48 queries a minute; 20 screens about 16 queries a second. A sign-in adds about 16 (4 layers) |
| Public traffic cannot use staff limits | After the staff limits were used up, a sign-in and a ticket from the same LAN address were accepted; after the public limits were used up, staff feed and export requests from the same addresses were accepted |
| Expired counters | `DatabaseStore` deletes an expired row only when that key is read again, so counters of addresses and accounts that never return stay. 2,000 expired counters left 4,000 rows; `portal:limiter-prune` removed them in about 120 ms and left every unexpired row |
| Failure behaviour | The limiter's database unreachable: **every limited request fails closed with 500** (change password, feed, export, sign-in, ticket); nothing is let through and no ticket was saved. Unlimited requests (`/session/status`) still answer 200 |

`portal:limiter-prune [--dry-run]` deletes rows under the limiter store's prefix whose `expiration` has passed. It refuses an empty prefix and does nothing unless the limiter store is a database store. It is scheduled hourly at :17 only when the limiter store's driver is database. `portal:proxy-check` reports the limiter store on its own row (database or redis OK, file WARN, array or null FAIL).

Keep the limiter on the application connection. If it ran on a separate connection, an outage there alone would stop every sign-in (fail closed).

## 4. To activate (owner approval needed, D-6E3C-5)

1. On the server, confirm the `cache` table exists (migration `0001_01_01_000001`).
2. Set `CACHE_LIMITER_STORE=limiter` in the server `.env` (the owner's change, not made here).
3. Run `scripts/deploy-update.ps1 -ConfigOnly`, then `php artisan portal:proxy-check`: "Rate limiter store" should be OK.
4. Confirm the scheduler runs `portal:limiter-prune`.

At the switch, the counters start empty: every current limit window restarts once.
