# 36. Phase 6E.3C: final security reliability and MariaDB acceptance preparation

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, on top of `4fd8847` (Phase 6E.3B). **Status:** applied in the working tree, **uncommitted, awaiting owner review**. Development only. Nothing was done in production or Quinos. No populated-database writes, no permission changes, no real mail or printing, no `.env` change, no commit or deployment. No MariaDB database was created, reset or migrated. No Phase 6E.4 or Phase 7.

| Part | Result | Detail |
|---|---|---|
| A Session policy | Background polling no longer keeps a session alive. Genuine activity renews it. A Kitchen action after expiry now gets 401 "nothing was saved" (it used to look successful) | `33` |
| B Rate limiter | Plain staff limits are per staff member and route (were per address). Limits are exact under concurrency (Laravel's check-then-count let extra requests through). Sign-in failures are counted before the password check. A database limiter store is prepared, not active | `35` |
| C Ticket submission | Duplicate after an interrupted save confirmed. Durable submission key and once-only mail claim; migration prepared, **not applied** | `34` |
| D Mobile notifications | Below 1024 px the page moves down instead of being covered; the stack keeps to the page column and never clips a long message | §1 |
| E MariaDB preparation | Harness 18 → 27 rounds; SQLite self-test PASS; exact database and account requirements | `28` §7 |
| F Deferred | Stock Opname postponed; mobile API untouched; token revocation on password change recorded as mandatory | §2 |
| G Verification | §3 | §3 |

## 1. Part D: notifications on narrow screens

The remaining 6E.3B issue (D-6E3B-8): on phones the waiting line covered 33 to 45% of the first form field.

| Change | Where |
|---|---|
| Below 1024 px the stack sits right under the header, across the page column. Its top, left and right are measured (`--gfs-toast-top/left/right`), so it follows a taller header and a docked side navigation (768 to 1023 px) | `notifications.js` `reserveSpace()`, `theme.css` |
| A space between the header and `<main>` takes the stack's height (`--gfs-toast-space`), so the page moves down and nothing is covered; it returns to 0 when the last one closes | `layouts/app.blade.php` `.gfs-toast-space` |
| The stack keeps to 40% of the visible height (`40dvh`) and scrolls. A notification never shrinks inside it, so a long message is never clipped (found during this part) | `theme.css` |
| Desktop (1024 px and up) unchanged: top right, nothing reserved | |
| Unchanged: durations (4 / 6 / 10 s, errors until closed), pause on hover and focus, one shown below 1024 px with the waiting line, Close all, 44 px targets, alert and status roles, reduced motion | |

Evidence:
- Node policy tests 14 (4 new: reservation, release, column alignment, no observer).
- `NotificationPolicyTest` 5 (1 new: the space sits between the header and the page; CSS contract).
- Browser `k6e3c/browser/toasts3c.mjs`, **90 of 90**:
  - phone 360 x 740 and 390 x 844, landscape 844 x 390, tablet 820 x 1180 and desktop 1280 x 900, each in light and dark;
  - one run with motion allowed;
  - keyboard open (390 x 420 with the first field focused).
- In each case:
  - a real server validation error, a 230-character message and five notifications at once cover **no control**: 0 px of `<main>` covered, the header uncovered, no horizontal overflow, every close button on top;
  - the focused field stays visible below the stack with the keyboard open;
  - an error stays after 11 s and Escape closes it;
  - a success leaves after 4 s and gives the space back.

Found and fixed during this part:
1. At 768 to 1023 px the full-width stack covered the docked navigation links. It now keeps to the page column.
2. With the height capped, a long message clipped its own text. The stack now scrolls instead.

The Kitchen Monitor's own notices (bottom centre, Monitor page only) were not changed.

## 2. Part F: deferred

- Stock Opname stays postponed.
- The mobile API is untouched: still closed by default, contract and tokens unchanged.
- The sign-in limit change applies to its login path too, because both paths share `LoginThrottle`. Its answers are unchanged.
- **Token revocation on password change is recorded as a mandatory requirement** for any future mobile API (`docs/future-features/stock-opname/security-and-api-backlog.md`, item 3). Today's contained API does not clear its token on a password change.

## 3. Part G: verification

| Check | Result |
|---|---|
| Full suite | **1381 (1380 passed, 1 optional skip), 32,351 assertions**, 7 min 6 s (run alone, after the last change) |
| Kitchen simulators | **170 checks, 0 failed**; analytics profile **57, 0 failed** |
| New and changed tests | `SessionExpiryAndPollingTest` 9, `SessionPolicyProgressTest` 2, `TicketSubmissionReliabilityTest` 14, `RateLimiterPolicyTest` 11, `NotificationPolicyTest` 5 (Node 14), `ProxyConfigurationCheckTest` (limiter row) |
| Browser: session expiry (1-minute lifetime) | **17 of 17** (`33` §3) |
| Browser: notifications | **90 of 90** (§1), screenshots in both themes |
| Rate-limit enforcement, real parallel HTTP | Exact on the database store: 10/10, 60, 30 checked, 5 of 16 guesses, 240, 120, 10, 24; fail closed; prune (`35` §2, §3) |
| Concurrency harness (SQLite self-test) | `selftest-6e3c-1` **PASS, 27 rounds, 169 expectations**; `failclosed-6e3c-1` **PASS** (`28` §7) |
| Asset build | `npm run build` passed |
| AntiSlop Delivery Gate (scoped: notifications, session messages) | PASS, §5 |

Scratch kits (session scratchpad, `xmas/qa/k6e3c/`): `kit/boot6e3c.php`, `ratelimit/eval.php` + `orchestrate.py` (reports `report-c1.json` before the fix, `report-c2.json` and `report-c3.json` after), `browser/` (`toasts3c.mjs`, `expiry3c.mjs`, run folders `run1`, `run2` with `shots/`).

## 4. Acceptance matrix

| Item | Fix (6E.3C) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| D-6E3B-1 polling kept sessions alive | Idle rule on genuine activity; passive routes and header; activity heartbeat | 11 tests; browser 17/17 | A background Kitchen tab kept every tab signed in → signed out 120 min after the last real use | Untouched Kitchen displays now sign out (D-6E3C-1); display accounts designed only (D-6E3C-2) | Owner decision |
| Kitchen action after expiry | 401 JSON; handlers show "nothing was saved" | `SessionPolicyProgressTest` | Looked successful (200 sign-in page) → refused, state unchanged | | Ready for review |
| D-6E3B-2 address-keyed plain limits | `StaffThrottle` per staff member and route | `RateLimiterPolicyTest` | One counter per LAN address → one per person and route | | Ready for review |
| Limits under concurrency | `AtomicThrottle`; `LoginThrottle::reserve`; `ExactRateLimiter` (doc 37 D1) | Parallel HTTP (`35`); harness `c1` to `c4` and `l1` to `l8` on MariaDB | 15 of 10, 64 of 60, all guesses → exact; on MariaDB 65 of 50 → 50 | Exact only on an atomic store (database or Redis) | Ready for review |
| D-6E3B-3 limiter store | `limiter` store prepared; prune command; proxy-check row | Tests; scratch measurements | – | Not active: `.env` (D-6E3C-5) | Owner decision |
| D-6E3B-5 duplicate ticket after 120 s | Durable key, `notified_at` claim | 14 tests; harness `t7`, `t8` | Late resend saved a second ticket → never; mails once | Migration not applied (D-6E3C-4) | Owner decision |
| D-6E3B-8 notifications over form fields | Reserved space below 1024 px; column alignment; no clipping | Node 14, PHP 5, browser 90/90 | 33 to 45% of the first field covered → 0 | Monitor notices not changed | Ready for review |
| MariaDB acceptance | 9 rounds added; limiter suite `l1` to `l8` | MariaDB run 2 PASS (doc 37) | 18 → 27 rounds; run 1 FAIL → run 2 PASS | – | Ready for review |

## 5. AntiSlop Delivery Gate (scoped)

Scope: the notification layout (`layouts/app.blade.php`, `theme.css`, `notifications.js`) and the new user-facing messages (401 JSON, the Kitchen "nothing was saved" message). Untouched blocks (outside this edit): page structure, palette, typography, navigation.

| Rule | Result | Evidence |
|---|---|---|
| R-02 em dash | PASS | No em dash in any added line or new file (searched) |
| R-03 mobile | PASS | 360, 390, landscape 844 x 390, tablet, keyboard open: no horizontal overflow, nothing covered, 44 px close and Close all targets |
| R-25 contrast | PASS | Toast colours and inks unchanged from 6E.3B (checked then); the space element has no colour |
| R-26 / R-35 interaction, verified | PASS | Recorded in `toasts3c-results.json`: Close (each), Close all (empties and releases the space), Escape (closes the focused error), success auto-close at 4 s; console clean in every run |
| R-27 states | PASS | Empty (no space reserved), one, several with the waiting line, a capped and scrolling stack |
| R-32 keyboard | PASS | Escape closes, focus pauses the timer, close buttons focusable with the visible outline |
| R-34 themes | PASS | Light and dark at every viewport, screenshots |
| R-39 semantics and motion | PASS | Alert and status roles unchanged; the space is `aria-hidden`; no new motion (the space changes height instantly, so it never trails the stack); reduced motion unchanged |
| R-16 / R-36 copy and claims | PASS | Plain messages ("Your session has ended. Sign in again. Nothing was saved."); no claims |
| R-31 reasons | PASS | Reserved space: a notification must never cover a form; column alignment: never over navigation; 40% cap: leaves the focused field room above a keyboard |

## 6. Remaining security blockers (before production)

1. **MariaDB acceptance: done** (doc 37). Run 1 found lost rate-limit counts on the database store (fixed by `ExactRateLimiter`). Run 2 passed all 27 rounds and the 8-check limiter suite. What remains is the production configuration (items 2 and 3).
2. **Production cache and limiter store unknown.** On the `file` store, limits are not exact: increments are lost, and sign-in brute-force limits overshoot. Run `portal:proxy-check` on the server; activate the `limiter` store (D-6E3C-5).
3. **Submission-key migration not applied.** Until it is, a resend after an interrupted save can still create a second ticket (D-6E3C-4; deploy with `-ApproveMigrations`, together with the pending `2026_12_31_000002`).
4. **The server proxy checklist** (doc 23 §5) has not been run.
5. **Before any mobile API is enabled:** token revocation on password change (§2) plus the D1 and D2 items in the backlog. Not a blocker while the API stays off.
6. Carried over from earlier phases, not re-checked here: the infrastructure readiness items (container checks on the server, credential rotation) recorded before Phase 3.

## 7. Optional improvements (not blockers)

- (Withdrawn after the MariaDB run, doc 37 D2: `StaffAdministration` already retries each change 3 times on a deadlock or lock wait timeout.)
- The audit index, chosen from `b1` on MariaDB (doc 31 candidate: target + time). Or the no-migration alternative: an id lower bound for the session deactivation lookup.
- Dedicated Kitchen display accounts (`33` §5).
- A shorter idle limit for shared cashier PCs, and turning off browser session restore there (`33` §6).
- Kitchen Monitor notices: measure them on narrow screens like the global ones.

## 8. Decisions for the owner

| ID | Decision |
|---|---|
| D-6E3C-1 | Accept that Kitchen screens nobody touches for 120 min sign out, or enable display accounts first |
| D-6E3C-2 | Enable the dedicated Kitchen display account policy (migration, form, middleware) |
| D-6E3C-3 | `SESSION_EXPIRE_ON_CLOSE` and shared-PC idle limits (kept as they are) |
| D-6E3C-4 | Apply the submission-key migration (with `2026_12_31_000002`) |
| D-6E3C-5 | Activate the `limiter` store on the server (`CACHE_LIMITER_STORE=limiter`) |
| D-6E3A-8 | Run the MariaDB harness: create `gfs_portal_security_disposable` and `gfs_security_test` (doc 28 §4) |
