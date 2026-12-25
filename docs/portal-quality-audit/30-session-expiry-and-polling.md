# 30. Session expiry and polling (Phase 6E.3B, Part C)

**Date:** 2026-12-25. **Status:** measured in tests and in a real browser on synthetic data. Two defects fixed (§3). The session lifetime (120 min), the Kitchen polling intervals and the 60 s session check are **unchanged** (D-6E3A-5). The workstation policies in §5 are **proposals for the owner**; nothing in them is implemented.

## 1. What polls, and what each request does to the session

Defaults: `SESSION_LIFETIME=120`, session driver `file` locally (`database` in `.env.example`). Kitchen screens poll every 5 s while visible and every 60 s while hidden (`kitchen.monitor.refresh_seconds`, `hidden_refresh_seconds`; the Expo and Runner screens read the same settings from their feed). Failures back off up to 60 s.

| Request | Who sends it | Renews the session | Writes session data | Page-visit row | Rate limit used | Refused after deactivation, password change or lost permission |
|---|---|---|---|---|---|---|
| `GET /session/status` | Every signed-in page: every 60 s while visible, on tab focus, on return from the back-forward cache, when another tab signs in or out | **No** (no session start; reads the stored session only) | No | No | None | Answers `signed_in: false` or `allowed: false`; the page hides and reopens |
| `GET /kitchen/monitor/feed` | Kitchen Monitor | **Yes** | Yes (session last-activity) | No (on success) | `kitchen-monitor-feed`, per staff member (240/min) | Yes: 302 to sign-in, or 403 |
| `POST /kitchen/monitor/receipts` | Monitor, once per new batch of items on a station screen | Yes | Yes | No | `kitchen-monitor-receipts`, per staff member | Yes |
| `GET /kitchen/expo/feed` | Expo | Yes | Yes | No | `kitchen-expo-feed`, per staff member | Yes |
| `GET /kitchen/expo/collection/feed` | Pass Collection | Yes | Yes | No (**fixed**, §3) | `kitchen-service-feed`, per staff member (shared with Runner) | Yes |
| `GET /kitchen/service/feed` | Runner | Yes | Yes | No (**fixed**, §3) | `kitchen-service-feed`, per staff member | Yes |

No poll touches the sign-in limiter. A signed-out poll is refused **before** its rate limiter runs (§3), so it uses no counter. Nothing sets a remember-me cookie, and no request refreshes a sign-in time: `staff_signed_in_at` is written only at sign-in and at the initiating session's own password change.

Server-side checks do not depend on the browser's 60 s check. Every request behind `staff.auth` re-reads the account, compares the session's credential fingerprint and checks for a deactivation since sign-in (doc 29, §2). The sweep test sends every one of the 150+ `staff.auth` routes with an expired session and gets 302 to sign-in from each.

## 2. Measurements

### Tests (`tests/Feature/SessionExpiryAndPollingTest.php`, 8 tests)

| Check | Result |
|---|---|
| An idle session expires at 120 min | Yes |
| Session status every minute for 3 hours | Does **not** extend the session: it ends at 120 min |
| Each Kitchen poll | **Extends** the session (each one is a full signed-in request) |
| A Kitchen screen polling for a shift (60 polls, one every 10 min over 10 h) | Stays signed in for the whole shift |
| Page-visit rows from successful polls | 0 (all five feeds) |
| Sign-in counter after polling | Untouched |
| Signed-out poll | 302 to sign-in, **no** feed counter used |
| Permission removed while polling | Next poll 403; status `allowed: false` |
| Account deactivated while polling | Next poll 302 to sign-in; status `signed_in: false` |
| Every `staff.auth` route, expired session | 302 to sign-in (no 429, no 404, no 405) |

### Real browser (headless Edge, `SESSION_LIFETIME=1` in the process environment only)

Each screen in its own browser, left untouched for 3.5 minutes, i.e. 3.5 times the lifetime.

| Screen (synthetic data) | Data on screen | Result after 3.5 min |
|---|---|---|
| Kitchen Monitor, supervisor | 33 awaiting acknowledgement, 19 overdue, 24 ready, live orders from `kitchen:simulate live` | **Still signed in**, 47 polls |
| Expo | Populated | **Still signed in**, 46 polls |
| Pass Collection | Populated | **Still signed in**, 45 polls |
| Runner | 3 collected items | **Still signed in**, 43 polls |
| Start page (no polling, only the minute check) | n/a | **Signed out** at the first check after expiry (60 s); reopened as the sign-in page |

The same result on the scratch kit with an empty board: plain page signed out at 60 s, Monitor still signed in after 42 polls. Masked screenshots: `c-sim-*-start.png` and `c-sim-*-after.png` in the scratch kit (paths in doc 29, §7).

**Reported as required: polling extends the session.** This is not new; it is how every Laravel session works (each request renews it). A Kitchen screen left open never expires while it can reach the server. Because tabs share the browser's session, **a Kitchen tab left open in the background (polling every 60 s) keeps every other tab of that browser signed in too**, including Settings pages on a staff PC. No other unexpected extension was found: the status check, the sign-in page and static files do not extend the session.

## 3. Fixed during this part

| Finding | Fix | Test |
|---|---|---|
| Pass Collection and Runner feeds wrote a page-visit row on **every** poll (about 12 rows per minute per screen). Monitor and Expo feeds were already skipped. | `kitchen.expo.collection.feed` and `kitchen.service.feed` added to `LogPageVisit::SKIP_WHEN_OK`. | `test_successful_polls_write_no_page_visit_rows` |
| A signed-out poll got **429** once the route's limiter was used up, because Laravel runs throttle middleware before unprioritised middleware: a signed-out screen spent a staff member's (or a LAN address's) allowance and was told "too many requests" instead of "signed out". | `StaffAuth` is prepended to Laravel's middleware priority list (`bootstrap/app.php`), so authentication runs first everywhere. | `test_a_signed_out_poll_uses_no_feed_counter`, route sweep |

## 4. Still open (owner decisions)

| Item | Detail |
|---|---|
| D-6E3B-1 polling extension | §2. Options in §5. |
| D-6E3B-2 address-keyed limits | The 14 plain `throttle:N,1` routes (menu cost alerts, report exports and similar) key on the address. Behind the office LAN or the tunnel every staff member shares one counter, so one person's burst can lock out colleagues for a minute. Kitchen limiters already key on the staff member. Proposal: key the plain limits on the staff id when signed in. Not changed (it changes behaviour other people rely on). |

## 5. Proposed policies (not implemented)

| Workstation | Proposal | Why |
|---|---|---|
| **Staff and admin PCs** (Settings, reports) | Keep 120 min. Stop Kitchen polls from renewing a session that holds Settings permissions, or show a "still there?" prompt after 120 min without input on any non-Kitchen page. | A background Kitchen tab today keeps an admin's Settings pages open indefinitely. |
| **Shared cashier PCs** | Shorter idle limit for non-Kitchen pages (for example 30 min without input), measured by the page (input events), not by requests. Consider `SESSION_EXPIRE_ON_CLOSE=true` (today `false`: the session cookie outlives a closed browser for up to 120 min). | Several people use one browser; requests from an open tab are not a person at the keyboard. |
| **Kitchen wall displays** | Keep the polling renewal (a wall display must not drop to the sign-in page mid-service), but give these screens a dedicated account per display with Kitchen screen permissions only, and a daily forced sign-in (for example at closing). | Today a display stays signed in as whoever signed in, with all their permissions, until someone signs it out. |

Each option changes how long people stay signed in, so each needs the owner's decision. None of them needs permanent or non-expiring authentication, and none is in place.
