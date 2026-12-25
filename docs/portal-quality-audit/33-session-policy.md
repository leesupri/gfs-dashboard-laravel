# 33. Session policy: background polling no longer keeps a session alive (Phase 6E.3C, Part A)

**Date:** 2026-12-25. **Status:** implemented and tested on synthetic data (PHPUnit and real browsers against scratch copies). The session lifetime (120 min), the Kitchen polling intervals and the 60 s session check are **unchanged**. The dedicated Kitchen display policy (§5) is **designed only, not enabled**. Browser-close behaviour (§6) is **documented, not changed**.

Closes D-6E3B-1 (doc 30, §2: "polling extends the session").

## 1. The rule

A staff session ends after **`session.lifetime` minutes (120) without genuine activity**. Requests a page sends by itself do not count.

| Counts as activity (renews) | Does not count (never renews) |
|---|---|
| Opening or reloading any page | `GET /session/status` (the minute check) |
| Any form or Kitchen action (acknowledge, start, ready, collect, correct, settings) | Kitchen Monitor feed and screen receipts |
| A person using an open page: tap, click, key press or wheel, reported by `POST /session/activity` at most every 5 min (a quarter of a shorter lifetime) | Expo feed, Pass Collection feed, Runner feed and outcome |
| | Any request with the header `X-GFS-Background: 1` |

How it works:

- `StaffSession` stores `staff_last_active_at` when someone signs in and on every genuine request. `StaffSession::user()` refuses the session once `now - last_active >= lifetime`.
- The passive routes are listed in `StaffSession::PASSIVE_ROUTES`. The header can only make a request passive; no request can make itself active by sending it.
- The scripts mark their automatic requests. The Monitor feed and receipts, the Expo feed and the Runner feed and outcome send `X-GFS-Background: 1`.
- The session guard (`partials/session-guard.blade.php`) reports real input events, then waits at least 5 minutes before the next report. If a report is refused (401), the page checks its session at once.
- An ended session gets the sign-in redirect for page requests. Script requests that expect JSON get **401** `{"message": "Your session has ended. Sign in again. Nothing was saved.", "signed_in": false}`.

The Laravel session itself (cookie and file) is still kept alive by any request. Only the staff identity in it expires. Nothing permanent or non-expiring was added.

## 2. Defect found and fixed: a Kitchen action after expiry looked successful

Before this phase, a Kitchen action sent after the session ended followed the redirect to the sign-in page and got **200** (the sign-in page HTML). The Monitor's acknowledgement handler treated that as success, so the card could look acknowledged while nothing was saved.

Now the action gets 401 JSON. The Monitor and Runner (Pass Collection) action handlers check for 401 and 419, and show "Signed out or the page expired: nothing was saved. Reload and sign in again." They never retry the action. The Expo screen sends no actions; its feed already treated 401 as "Signed out".

Test: `tests/Feature/Kitchen/SessionPolicyProgressTest.php`.
1. A cook acknowledges, starts and readies items.
2. The screen polls every 5 min for 125 min.
3. The next progress POST gets the exact 401 JSON. The work item's state and its event count are unchanged, and the feed answers 401 with no cards.
4. After signing in again, the same "ready" is accepted.

A second test polls every 5 min with an activity report every 30 min for 3 hours. The session stays signed in and the next action is accepted.

## 3. Verification

### PHPUnit

`SessionExpiryAndPollingTest`, 9 tests:
- expiry at 120 min;
- status checks never extend a session;
- every background request (all feeds, receipts and outcome, plus a header-marked request) leaves `last_active` unchanged, while a page load, an activity report and a Kitchen action move it;
- a Monitor polling every 5 s on a manager's PC still expires;
- several tabs polling together cannot prevent expiry;
- polls write no page-visit rows and touch no sign-in counter;
- a deactivated account is refused (401);
- route sweep: every one of the 150+ `staff.auth` routes answers 302 to sign-in for a page request and 401 for a script request.

Unchanged and passing: password-change and administrator revocation (`PasswordSessionInvalidationTest`, 17), shared workstations (`SharedWorkstationPrivacyTest`).

### Real browsers

Headless Edge against a scratch copy with `B_LIFETIME=1`: idle limit 60 s, activity report every 15 s, status check every 60 s. Script `k6e3c/browser/expiry3c.mjs`, **17 of 17 checks passed**.

| Scenario | Result |
|---|---|
| A1 Kitchen Monitor left open on a manager's PC | Signed out at 56 s, despite 12 feed polls; reopened as the sign-in page |
| A2 one browser, three tabs (Monitor, Expo, a filled change-password form) left open | Every tab at the sign-in page by 62 s |
| A3 a page in use (a key press every 5 s, no page load) | Still signed in after 175 s; 11 activity reports |
| A4 ended screens | Sign-in page only: no `<main>`, no staff name |
| A5 no resubmission | The filled form was never sent; the typed values are not on the reopened page; no Kitchen action was sent |
| Console | No script errors in any tab |

Revocation under concurrency on real processes is in the harness: rounds `s1` (password reset) and `s2` (deactivation) in doc 28, §7.

## 4. What changes for people

| Who | Before | Now |
|---|---|---|
| Manager with a Kitchen tab open in the background | Every tab of that browser stayed signed in indefinitely, Settings included | Signed out 120 min after they last used any page |
| Cook working the Monitor (tapping actions) | Signed in | Signed in: every action is activity |
| **A Kitchen screen nobody touches** (a pass or wall display) | Signed in indefinitely | **Signed out after 120 min without a tap** |
| Someone reading one long report page | Signed in while the minute check ran | Signed in while they scroll, click or type (reported every 5 min); signed out after 120 min of no input |

**One-time effect at release:** sessions from before this release have no `staff_last_active_at`, so their sign-in time is used instead. Anyone who signed in more than 120 minutes before the release is signed out once, at their next request.

**Owner decision before release (D-6E3C-1):** untouched Kitchen displays will now sign out. Either accept this (staff tap the screen or sign in again), or approve the display-account policy in §5 first.

## 5. Dedicated Kitchen display accounts (designed, not enabled)

**Goal:** a wall display stays on for a service without any person's account, and without any permission beyond the display.

| Part | Design |
|---|---|
| Account | One account per physical display. It is flagged `display_only` (a new column, nullable, default false; **migration not written**). Kitchen view permissions only: the screen's station or Expo or Runner view. No Settings, reports, exports or actions. The administration form refuses any other permission for a display account. |
| Sign-in | Normal sign-in by an administrator at the display. The display account cannot open any page outside its Kitchen screen; others answer 403. |
| Idle rule | Its passive polls renew the session, so it does not expire while the screen is on. |
| Forced end | Every display session ends at a fixed daily time (proposed: closing, `kitchen.display.session_ends_at`), and on any password reset, deactivation or permission change (already true for every account). |
| Actions | Refused with 403 even if a permission were added by mistake. A cook who needs to act signs in with their own account on a working screen. |
| Audit | The display's sign-in and sign-out are audited like any other account. |
| Not included | Device binding (certificates or IP pinning) is a later decision. |

Enabling it needs a migration, an administration-form change and a new middleware rule: separate approval (D-6E3C-2).

## 6. Browser close on shared computers (reviewed, not changed)

| Fact | Detail |
|---|---|
| Setting | `SESSION_EXPIRE_ON_CLOSE=false` (`config/session.php`). The session cookie has an expiry, so it outlives a closed browser until the session expires. |
| With `true` | The cookie becomes a browser-session cookie. Most browsers drop it on close. |
| Limitation 1 | Chrome and Edge **"Continue where you left off"** (session restore) keep browser-session cookies across a restart, so `true` does not sign out on those browsers. |
| Limitation 2 | Closing one tab or window does not close the browser; background apps (Edge "startup boost") can keep it running. |
| Limitation 3 | It never helps with an open, unattended browser. The idle rule (§1) and the explicit sign-out are what protect a shared PC. |
| Today's protection | Idle expiry after 120 min of no input; sign-out clears the session and broadcasts it to other tabs (doc 25); the back-forward cache is checked on return. |
| Recommendation | Keep `false` until the owner decides (D-6E3C-3). If shared cashier PCs need more, the better lever is a shorter idle limit for those PCs and turning off session restore in the browser policy, not this setting alone. Any change to the global lifetime or this setting is an `.env` change: not made. |
