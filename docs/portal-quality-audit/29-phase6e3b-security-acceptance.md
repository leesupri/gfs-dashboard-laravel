# 29. Phase 6E.3B: final security refinement and concurrency readiness

**Date:** 2026-12-25. **Status:** applied in the working tree, **uncommitted, awaiting owner review**. Development only: no production access, no Quinos connection, no populated-database writes, no migration, no `.env` change, no package, no real account, permission or token change, no real mail, no printing. **MariaDB not run** (stops before execution). Phase 6E.4 and Phase 7 not started.

| Doc | Topic |
|---|---|
| this doc | Decisions, Part B (sessions after a password change), Part D (notifications), Parts G and H, regression, open decisions |
| [30](30-session-expiry-and-polling.md) | Part C: what polling does to sessions, real-expiry measurements, workstation policies |
| [31](31-audit-storage-and-index-benchmark.md) | Part E: Audit History benchmark, storage estimates, index recommendation |
| [32](32-cache-and-rate-limit-evaluation.md) | Part F: file and database cache stores under concurrency |
| [28](28-mariadb-security-concurrency-plan.md) | Part G: harness rounds added in this phase, final administrator SQL |

## 1. Owner decisions recorded (Part A)

| Id | Decision | Where it shows |
|---|---|---|
| D-6E3A-1 | Audit History stays under Security Settings (`settings.security`). A read-only `security.audit.view` permission is a possible later step, not built | Unchanged code; noted here |
| D-6E3A-2 | No audit index migration; benchmark first | Doc 31 (no migration written) |
| D-6E3A-3 | Retention proposed at **three years**, subject to business and legal review. No automatic deletion, pruning or archival | Doc 31 §3 to §4; nothing deletes |
| D-6E3A-4 | Sign other sessions out after a password change | §2 below |
| D-6E3A-5 | Keep the 60 s session check | Unchanged; doc 30 |
| D-6E3A-6 | `TRUSTED_PROXIES=*` stays a diagnostic FAIL in `portal:proxy-check`, never a start-up block | Unchanged |
| D-6E3A-7 | No production cache driver change; benchmark and recommend only | Doc 32 |
| D-6E3A-8 | MariaDB testing approved in principle; needs its own database preparation and an explicit go | Doc 28; not run |
| D-6E3A-9 | Mobile stock-count app postponed; API stays off; no API or Flutter work | §6 below |
| D-6E3A-10 | Error notifications stay until dismissed | §4 below |
| Carried over | Public ticket visibility 15 min; browser privacy safeguards; Gelato the only direct-payment category; P8 privacy; no automatic raw-evidence grants | Unchanged; regression tests still pass |

## 2. Part B: sessions after a password change, reset, deactivation or deletion

### Mechanism (no migration, no global session change)

It follows Laravel's own `AuthenticateSession` design, adapted to the portal's staff session (the portal does not use a Laravel guard):

- At sign-in the session stores a **credential fingerprint**, an HMAC-SHA256 of the account id and its current password hash keyed with `APP_KEY`, plus the sign-in time (`App\Services\Auth\StaffSession`).
- Every request behind `staff.auth`, and the session status check, recomputes the fingerprint from the account row it already loads. If the password changed anywhere, the fingerprint no longer matches and the session is refused (signed out, sent to sign-in).
- Deactivation: an inactive account is refused at once. To stop an old session from coming back after **reactivation**, a session is also refused if the account was deactivated after that session signed in (one indexed audit lookup, only when the account row changed since sign-in; the same second counts as "after", so it fails closed).
- Deletion: the account row is gone, so the session is refused; a new account that later gets the same id does not match the old fingerprint.
- The fingerprint is not stored anywhere but the session; no column, no migration. Remember-me does not exist in this portal (no cookie is set or honoured; tested).

### Behaviour

| Event | Initiating session | Other sessions of the account | Other accounts |
|---|---|---|---|
| Self-service change | Stays signed in; new session id; new fingerprint | Signed out on their next request or status check | Untouched |
| Change with a wrong current password, or an invalid form | Nothing changes | Nothing changes | |
| Change that fails while saving (audit insert fails) | Rolled back; still signed in with the old password | Nothing changes | |
| Two simultaneous changes of one account | One wins; the other is told its session is stale and must sign in with the new password (`STALE_SESSION`) | Signed out | |
| Administrator reset of another account | The administrator stays signed in everywhere | The target is signed out on every device | Untouched |
| Administrator reset of their own account | Stays signed in on this device | Their other devices signed out | |
| Edit without a password | | Unchanged (sessions kept) | |
| Deactivation | | Refused on the next request, including a polling Kitchen screen | |
| Reactivation | | Old sessions **stay refused**; a fresh sign-in works | |
| Deletion | | Refused | |

Audit: the existing `staff.password_changed` rows (`by: self` or `by: administrator`) are kept; nothing new is recorded and nothing secret is stored.

### Evidence

- `tests/Feature/PasswordSessionInvalidationTest.php`, **17 tests**: three sessions plus another account, previously opened pages, feeds and form posts, wrong current password, rollback, simultaneous changes, a race between reading and saving, administrator reset (other and own), edit without a password, deactivation, reactivation, same-second deactivation, deletion and id reuse, forged and missing fingerprints, remember-me, query count (no extra query while nothing changed), a new tag on each sign-in.
- **Real browser, 32 checks, 0 failed** (headless Edge, synthetic accounts on a scratch copy): a desktop browser with two tabs (start page and Kitchen Monitor), a phone (390 × 844), a third browser on another account; wrong current password; the change; the phone signed out; Back and Forward on the phone settle on the sign-in page; the old password refused and the new one accepted; administrator reset from the Staff Settings page with the administrator on a desktop and a tablet (820 × 1180): the cook signed out on all three screens, the administrator still signed in on both; the open Monitor tab stops showing orders by itself ("Session expired … The orders are hidden until you do"); deactivation while the Monitor polls; reactivation keeps the old session out; a fresh sign-in works. No script errors.

### Effect at release

- **Everyone is signed out once** when this version is deployed: sessions created before it have no fingerprint and are refused (fail closed). Deploy outside service hours or announce it (D-6E3B-6).
- Mobile API tokens (`staff_users.api_token`) are **not** revoked by a password change. The API is off (D-6E3A-9), so no token can be used today; revoking tokens on a password change must be part of any future decision to switch it on (D-6E3B-7).

## 3. Part C: polling and expiry

Summary (details in doc 30): the session status check never extends a session; every Kitchen poll does, so a populated Monitor, Expo, Pass Collection or Runner left untouched stayed signed in for 3.5 min against a 1-minute lifetime, while a plain page signed out at its first check. Two defects fixed: Pass Collection and Runner polls wrote a page-visit row each time; a signed-out poll got 429 instead of a sign-in redirect because the rate limiter ran before authentication. Lifetime, polling intervals and the 60 s check are unchanged.

## 4. Part D: notifications

### Policy (D-6E3A-10)

| Type | On screen |
|---|---|
| Success | 4 s |
| Information | 6 s |
| Warning | 10 s |
| Error | Until closed; says "Stays until you close it." |

One module, `resources/js/notifications.js`, used by the global toasts (`layouts/app.blade.php`) and the Kitchen Monitor notices (`kitchen-monitor.js`, `_board.blade.php`); the Runner's success notice reads the same success duration. Hovering or focusing a toast pauses its time; it resumes with the time it had left. The same notification is never shown twice (a repeat restarts the one on screen). At most three show at once, **one below 1024 px**; the others wait in order, counted on screen ("2 more notifications waiting"), with **Close all**. Closing never retries anything. Errors are announced as alerts, the rest as status. Close buttons are 44 × 44 with a name ("Close notification: …"); Escape inside a toast closes it. Reduced motion removes the progress bar and transitions.

Kitchen exception lifecycle and supervisor acknowledgement are **unchanged**. An operational alert is never only a toast: the Monitor's session, access and collection banners and the card states stay on the board whether or not a notice is closed (the session-ended banner is in the screenshot `b2-monitor-after-reset.png`).

### Found and fixed during the browser pass

Three toasts at once covered up to **96%** of a password field on a phone and 71% on a tablet, and an error stays until closed. Below 1024 px only one toast now shows at a time; widening the screen brings the waiting ones in. One toast covers no control on any tested page and width. **Remaining:** while notifications are waiting, the "waiting / Close all" line sits under the toast and covered 33% (tablet) and 45% (phone) of the first field of the centred Change Password card; at 1280 px three toasts cover the right 6 to 15% of the same fields. Both stay operable (the fields keep most of their width; every toast closes). Left as it is (owner may prefer a different placement, D-6E3B-8).

### Evidence

- Node policy test on a fake clock: **10 passed** (`tests/js/notifications.test.mjs`, also run from `tests/Feature/NotificationPolicyTest.php`, 4 tests).
- **Real browser, 123 checks, 0 failed**: each duration (visible just before, gone just after), error still there after 16 s, hover and keyboard focus pausing past 4 s and resuming, Escape and Enter, the close button's name, duplicates, the cap and the waiting line, Close all, no request sent by closing, Monitor notices (information gone after 6 s, error kept, 44 × 44 close), and at desktop 1280, tablet 820 × 1180 and phone 390 × 844, in light and dark, on two pages: theme applied, no horizontal overflow, toasts inside the viewport and below the header, buttons at least 44 px, progress bar hidden under reduced motion and shown when motion is allowed, text contrast success 8.45:1, warning 5.48:1, error 5.70:1 on opaque backgrounds in both themes.

## 5. Parts E and F

- **E:** with the current indexes the Audit History page stays at about 2 ms up to 500,000 rows on SQLite; every candidate index slowed the common queries. No index now; measure `(target_staff_user_id, created_at)` on MariaDB. Three years at 500 events a day stays under about 170 MB. Doc 31.
- **F:** the file cache store lost 1,597 of 2,000 concurrent rate-limit increments and let 9 forms through a limit of 5; the database store, or a separate database limiter store, counted exactly. The ticket duplicate guard and ticket numbering held on every store. No change made; recommendation and server questions in doc 32.

## 6. Parts G and H

**G, MariaDB harness** (doc 28): new rounds for numbering past 9,999, month rollover, a resend after a worker died just after its commit, simultaneous self-service password changes, a reset racing self-service changes, the rate limiter under 8 workers, and simultaneous self-deactivation; new sabotage checks for a partial worker, a worker writing two rows, and an empty round. A harness defect was found and fixed: the limiter round used the application's file store instead of the test database; the harness now binds the limiter to the database store and refuses to run otherwise. The earlier self-tests (6E.3A `selftest-1` to `-4`, 6E.3B `selftest-6e3b-1`) wrote short-lived synthetic limiter keys into the local file cache (`storage/framework/cache`); they expire on their own and were not deleted. The harness was **not run against MariaDB**; the database and account do not exist.

**Finding from G (by reading the code; not run):** the submission guard holds a "still being sent" claim for 120 s. If a request dies after saving the ticket but before marking the claim done (the `t7` case), the ticket exists and no mail was sent; a resend within 120 s is told "still being sent", but a resend **after** 120 s could save a second ticket. Proposal: record the claim as done in the same transaction as the ticket, or look the key up in the tickets table before saving (D-6E3B-5).

**H, mobile API containment:** off by default; every `/api` route answers 404 before any token lookup, rate limiter or query; a correct sign-in through the API issues no token and no data route returns stock (new test); the web Stock Counts pages are unchanged. `config/mobile_api.php` now carries the warning that switching the legacy API on is not approved. `MobileApiContainmentTest`: 9 tests.

## 7. Regression

| Check | Result |
|---|---|
| Full suite (run alone) | **1,352 tests: 1,351 passed, 1 skipped, 31,466 assertions** (baseline 1,322 / 1,321 / 1 / 30,484; +30 new tests) |
| Kitchen simulator `verify` | **170 checks, 0 failed** |
| Analytics simulation | **57 checks, 0 failed** |
| Security harness self-test (SQLite) | `selftest-6e3b-3` **PASS: 18 rounds, 120 expectations, 0 failed**; `failclosed-6e3b-1` PASS |
| `npm run build` | Built (after the last JS change) |
| Browser: sessions / notifications / expiry (kit) / expiry (populated simulation) | 32 / 123 / 4 / 15 checks, 0 failed |

Masked screenshots and the browser scripts: `C:\Users\S'Lee Photography\AppData\Local\Temp\claude\s\596810235953\scratchpad\xmas\qa\k6e3b\browser\` (`sessions.mjs`, `toasts.mjs`, `expiry.mjs`, `simexpiry.mjs`, `shots\`). Names and usernames are masked in every screenshot.

## 8. New decisions for the owner

| Id | Question | Options |
|---|---|---|
| D-6E3B-1 | Kitchen polls keep a session alive indefinitely, and keep the browser's other tabs signed in | Doc 30 §5 (per workstation type) |
| D-6E3B-2 | Plain `throttle:N,1` limits are shared by everyone behind one LAN address | Key them on the staff id when signed in |
| D-6E3B-3 | File cache store makes rate limits soft under bursts | `cache.limiter = database`, or `CACHE_STORE=database`, after checking the server (doc 32) |
| D-6E3B-4 | Audit index | Measure `(target_staff_user_id, created_at)` on MariaDB, or bound the session lookup by id in code (doc 31) |
| D-6E3B-5 | A resend more than 120 s after an interrupted save could create a second ticket | §6 |
| D-6E3B-6 | Everyone is signed out once at release | Deploy outside service hours or announce |
| D-6E3B-7 | API tokens survive a password change | Required before any decision to switch the API on |
| D-6E3B-8 | The waiting line can sit over the first form field on narrow screens | Keep, or move the stack (for example to the bottom on phones) |
| D-6E3B-9 | The session cookie outlives a closed browser | `SESSION_EXPIRE_ON_CLOSE=true` on shared PCs |

## 9. Not verified (production assumptions)

- The server's cache store, session driver and `APP_KEY` stability (rotating `APP_KEY` would sign everyone out under this mechanism, as it already invalidates encrypted cookies).
- MariaDB behaviour of every harness round, the audit queries and the database cache store.
- The proxy and tunnel set-up that decides how many people share one rate-limit address (docs 23, 30).
- Real audit volume per day (doc 31 §3).
