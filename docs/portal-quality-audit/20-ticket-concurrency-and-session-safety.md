# 20. Ticket numbering, repeated forms and shared-computer privacy (Phase 6E.3, K-1 and K-2)

**What this covers:**

- **Part B (K-1), ticket numbers:**
  - ticket numbers under simultaneous submissions;
  - a form sent twice;
  - mail ordering.
- **Part C (K-2), sessions:**
  - what a browser session keeps at the sign-in and sign-out boundaries;
  - how long a public visitor's ticket stays visible;
  - browser caching.

- **Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, HEAD `7bf1d16`. All changes are uncommitted.
- **No migration:** the existing unique index on `tickets.ticket_number` is the database guarantee.
- **Verified:** on SQLite only, in-memory for the suite and disposable files for the process harness. **MariaDB acceptance is pending** (§6).

## Part B: K-1 ticket numbering

### 1. Root cause

`Ticket::generateNumber()` read the highest `TKT-YYYYMM-NNNN` and added one. Two requests could read the same highest number. The unique index then refused the second insert, and that request ended in a 500 error page, after the visitor had filled in the form. Two further defects:

- **Text ordering past 9999.** `TKT-202612-10000` sorts before `TKT-202612-9999`. After the 10,000th ticket of a month, every submission would propose `…-10000` again and fail. Bench: with 12,000 tickets the old query proposed `TKT-202612-10000`, a number already taken (`19` §6).
- **No protection against a form sent twice.** A double click, or a browser resending after a slow response, created two tickets and four mails.

### 2. What changed

| Where | Change |
|---|---|
| `Ticket::generateNumber()` | The highest number is found by length, then text, among the first 20 candidates. Only numeric sequences of the current month count. The format is unchanged: four digits, then five after 9999 (the column is 20 characters; the longest realistic number is 16). |
| `Ticket::createWithNumber()` (new) | A short transaction holds the insert only. A unique violation, or a database lock conflict (deadlock, lock wait timeout, SQLite busy), rolls it back. The next try waits 2 to 10 ms × try (at most 5×), reads again, and retries, up to **40 tries**. Anything else is not retried. After 40 tries it raises `TicketNumberUnavailable`, and nothing is saved. |
| `App\Services\Tickets\SubmissionGuard` (new) | One ticket per submitted form. The form carries a random UUID (`submission_key`). The first request claims it with `Cache::add`. A repeat waits up to `tickets.duplicate_wait_ms` (5 s) for the first one, then redirects to that ticket. It never creates, counts or mails anything. A failure releases the key, so the same form can be sent again. The cache holds HMACs and the ticket number only. |
| `TicketController::store` | Order: repeated form? → source blocked? → validation → honeypot → claim key → count against the limits → save → record the key → mail → redirect. On a save failure, it shows "Your ticket could not be saved. Nothing was sent. Please try again in a moment." (JSON 503). A failure to record the key after the save is logged and does not hide the saved ticket. |
| `tickets/create.blade.php` | Hidden `submission_key`, kept across a validation error (`old()`), and new on every fresh page. |
| `config/tickets.php` | `duplicate_wait_ms` (`TICKET_DUPLICATE_WAIT_MS`, default 5000). |

**Mail** is sent only after the ticket is committed, once per ticket. A repeated form never mails. A mail failure is logged (`MailFailureLog`), and the ticket stays saved and is reported as submitted. Both mails are still attempted: a failed confirmation does not stop the support copy.

**Throttle rules** are unchanged (`TicketRateLimitTest`, 21 tests, unchanged and passing). A repeated form is answered before the limits are counted. A refused (429) submission releases its key.

**Old links and numbers.** Existing numbers are never rewritten. `GET /tickets/status?number=` behaves as before: a number alone only fills the form. A request without a key (an old cached page, a script) still creates its own ticket, with a unique number.

### 3. Tests

`tests/Feature/TicketNumberingTest.php`, 20 tests:

| Case | Test |
|---|---|
| Normal submission | first number of the month, two mails |
| Past 9999 | `…-9999` → `…-10000` → `…-10001`; fits the column |
| Only numeric sequences of this month | `12AB`, other months and a longer prefix ignored |
| Period transitions | 31 Dec 23:59:59 → `TKT-202612-0001/2`; 1 Jan 00:00 → `TKT-202701-0001` |
| A lost race | the insert is given a number another ticket holds, 3 times: the 4th try takes the next number; the other ticket is untouched |
| Every try lost | nothing saved, nothing mailed, a clear message, no success notice; the key is released and the form then succeeds |
| Bounded tries | gives up after the given number; the message names no submitter |
| Transaction rollback | a failure after the insert removes the ticket |
| Database failure during submission | nothing saved or mailed; the key is released; JSON gets 503 with no exception detail |
| Mail failure | ticket saved, success shown, both mails attempted |
| Duplicate form submission (sequential) | one ticket, one pair of mails, the same redirect, and the submitter still sees the ticket |
| Request retry | 6 resends count once against the limits |
| Replay from another browser | redirected to the number, but the ticket is not shown |
| Form still being sent | 409, nothing created |
| Retry after a 429 | the key is released; the same form succeeds after the window |
| No key or invalid key | old behaviour, unique numbers |
| Form key | present, kept after a validation error |
| Cache contents | no key, email, name or text |
| Existing numbers and old links | `TKT-202605-0007` still looks up; a new ticket gets `TKT-202612-0001` |

### 4. Simultaneous submissions: process harness (SQLite)

Separate PHP processes, all released at the same instant against a new disposable SQLite file. The full migration ran on it; the database cache store was used, as in production's default. Every connection pointed at that file. Limits were raised to 100,000, so every request reached ticket creation rather than the rate limits. Mail was the `array` transport, or a transport that always fails. Synthetic visitors only, `203.0.113.x`. Harness: `…/scratchpad/xmas/qa/k6e3/conc.php` and `run-tickets.sh`, not in the repository.

| Run | SQLite mode | Requests | Saved | Distinct numbers | Duplicate numbers | Success notices | Mails | Other answers |
|---|---|---|---|---|---|---|---|---|
| t2a | default | 2 | 2 | 2 | 0 | 2 | 4 | – |
| t5a (before the lock-conflict retry) | default | 5 | 2 | 2 | 0 | 2 | 4 | 3 × "could not be saved" |
| t25a (before) | default | 25 | 10 | 10 | 0 | 10 | 20 | 13 × "could not be saved", 2 × 500 |
| t25b, t25c (after) | default | 25 | 22 | 22 | 0 | 22 | 44 | 3 × 500 in `TicketThrottle` (nothing saved) |
| i2a | IMMEDIATE | 2 | 2 | 2 | 0 | 2 | 4 | – |
| i5a | IMMEDIATE | 5 | 4 | 4 | 0 | 4 | 8 | 1 × 500 in `TicketThrottle` |
| i25a | IMMEDIATE | 25 | 24 | 24 | 0 | 24 | 48 | 1 × 500 in `TicketThrottle` |
| **i25same** (one form sent 25 times at once) | IMMEDIATE | 25 | **1** | 1 | 0 | 1 + 24 "already submitted" | **2** | – |
| **i5mail** (every mail fails) | IMMEDIATE | 5 | 5 | 5 | 0 | 5 | 0 | – |
| i25nokey (no form keys) | IMMEDIATE | 25 | 24 | 24 | 0 | 24 | 48 | 1 × 500 in `TicketThrottle` |

**What this shows:**

- No two tickets shared a number in any run.
- No success notice appeared without a saved ticket.
- No duplicate mail was sent.
- One form sent 25 times at once made one ticket and one pair of mails.
- A mail failure never removed a ticket.

The first runs (t5a, t25a) found that SQLite's "database is locked" was not retried. `createWithNumber()` now retries Laravel's recognised lock conflicts too. This also matters on MariaDB, for deadlocks.

The remaining 500s come from the **rate limiter's counter** (`RateLimiter::hit` on the database cache store, `TicketThrottle.php:123`). They happen before anything is saved. They come from SQLite allowing one writer per file, under 25 processes. The throttle code (6E.1) is unchanged. MariaDB row locks wait instead of failing, but that needs §6 to confirm, together with `23` check C-6.

### 5. Compatibility, database, performance, rollback

- **Compatibility:**
  - same visible number format, routes, fields, success text and limits;
  - new texts appear only for "already submitted", "still being sent" and "could not be saved".
- **Database:** no schema change; it relies on the existing `tickets_ticket_number_unique` index.
- **Performance** (bench, `19` §6, SQLite file):
  - `POST /tickets` with a key: about 32 ms against 23 ms without one, from 4 more cache queries;
  - a replayed form: about 1 ms;
  - the number query at 12,000 tickets in a month: 2.4 ms (it was 0.2 ms, but proposed a taken number); at a realistic monthly volume the difference is negligible.
- **Rollback:**
  - revert `Ticket.php`, `TicketController.php` and `tickets/create.blade.php`;
  - remove `SubmissionGuard.php` and `TicketNumberUnavailable.php`;
  - no data to undo; cache entries expire within 2 hours.

### 6. MariaDB verification procedure (prepared, not run)

**Approval needed:** create a **new** database for this check only. Never `gfs_kitchen_conc_disposable` or any existing database; it must not be reset or modified without approval.

1. Create a new empty database, for example `gfs_k1_verify_<date>`, and a user limited to it, on the local MariaDB 10.5 copy. That needs the server owner: the local account cannot `CREATE DATABASE`.
2. Copy `conc.php` and point every connection at that database through environment variables only:
   - `DB_CONNECTION=mysql`;
   - `DB_DATABASE=gfs_k1_verify_<date>`;
   - `DB_REPORTS_*` at a second new, empty database, because the migration guard refuses a shared one;
   - `CACHE_STORE=database`.
   Never `.env`.
3. `migrate` on it, then run `run-tickets.sh` with n = 2, 5 and 25, distinct, same, mail-fail and no-key. Run each twice.
4. **Pass when, in every run:**
   - `SELECT ticket_number, COUNT(*) FROM tickets GROUP BY 1 HAVING COUNT(*) > 1` returns nothing;
   - saved = success notices;
   - mails = 2 × saved, or 0 with the failing transport;
   - the same-form run gives 1 ticket and 2 mails;
   - no 500.
5. Also run the RM-05 admin races (`21` §6) on the same database.
6. Drop both verification databases afterwards (approval), and record the result in `19`.

**Repeatable-read note:** `createWithNumber()` must not run inside an outer transaction. Each try is its own transaction, so it reads the latest committed number. The controller calls it outside any transaction.

## Part C: K-2 sessions at a shared computer

### 7. Root cause

- **Sign-in:** `AuthController::login` regenerated the session id but kept its contents. A public visitor's `tickets.viewable` list survived a staff sign-in. When a second person signed in without signing out, the previous account's session data, such as Kitchen filters, carried over.
- **Ticket visibility:** the list kept the last 10 tickets for the whole session (120 minutes). The next person at the same browser could open a previous visitor's ticket from the history.
- **Deactivation:** a deactivated account only lost `staff_user_id`; the rest of its session stayed.
- **Browser caching:** ticket pages and the staff helpdesk used Laravel's default `no-cache, private`. That still lets a browser show the stored page with the Back button.

### 8. What changed

| Boundary | Behaviour now |
|---|---|
| Sign-in (`AuthController::login`) | `invalidate()`, which empties the session and gives it a new id, then a new CSRF token, then `staff_user_id`. Nothing from before the sign-in survives. This covers the account change at a shared computer, and fixation. |
| Sign-out (`logout`) | Unchanged in effect: `invalidate()` and `regenerateToken()`. The redundant `forget` was removed. |
| Account deactivated or deleted (`StaffAuth`) | The whole session is invalidated, as on sign-out, on the next request. |
| Session expiry | Unchanged: 120 minutes, database driver. There is **no remember-me** (checked: the login page has no such option). |
| Public ticket visibility | Each permission is stored with an expiry: `tickets.view_minutes` (`TICKET_VIEW_MINUTES`, **default 15**) from the submission or the email lookup. After that, the status page shows only the lookup form. Entries in the old format (from before 6E.3) are dropped. |
| "Forget this ticket on this computer" | A button on the status page (`POST /tickets/status/forget`, CSRF-protected). It removes the ticket from the session at once. The page also says the ticket is removed automatically after 15 minutes. |
| Browser caching | `Cache-Control: no-store, private` and `Pragma: no-cache` on every public ticket route and on the staff helpdesk (`support.tickets.*`), through the new `no.store` middleware (`PreventSensitiveCaching`). |
| URLs | No email address in any URL or redirect (tested). The ticket number stays in the status URL, as before. A number alone never shows a ticket. |
| CSRF, fixation, staff permissions | Unchanged, and covered by tests. |

**Workflow change, documented:** a visitor who comes back more than 15 minutes after submitting must type the email address again to see the ticket, which was 120 minutes before. Staff who sign in on a computer where they had looked at a public ticket also lose that view. This is deliberate. **Owner decision D-K2-1:** keep 15 minutes, or choose another value through `TICKET_VIEW_MINUTES` (a `.env` change, through `deploy-update.ps1 -ConfigOnly`).

**Recommendation, not implemented (D-K2-2):** `no-store` on every signed-in staff page. Today, after signing out on a shared computer, Back can still show a stored staff page until it is reloaded. The data is not reachable, but it is visible on screen. Applying `no.store` to the whole `staff.auth` group is one line, but it changes caching for every page (Back then reloads report pages from the server, which re-runs their queries). It needs the owner's decision and a measurement on the real reports.

### 9. Tests

`tests/Feature/TicketSessionSafetyTest.php`, 14 tests:

- submitter visibility ends after 15 minutes (shown at 14, hidden at 16);
- the email lookup grants the same 15 minutes;
- Forget removes one ticket and keeps the others; Back does not bring it back; no email in the redirect;
- old-format entries are dropped;
- Forget needs the CSRF token (419 without it);
- sign-in: new session id, new CSRF token, ticket permission and other data cleared;
- account change without sign-out: nothing carried over;
- sign-out clears everything;
- a deactivated account loses the whole session on its next request;
- an expired session shows no ticket;
- the login page has no remember-me option;
- `no-store, private` on create, status (with and without a ticket) and lookup;
- `no-store` on the helpdesk list and detail, which still need `support.tickets.index` (403 without it, redirect to login signed out);
- no email address in any redirect.

`LoginSecurityTest` (CSRF and the session regenerated at login), `HttpsProxyTest` (login and logout through the tunnel) and `TicketRateLimitTest` pass unchanged.

### 10. Compatibility, performance, rollback

- **Compatibility:** sign-in still lands on Welcome. The one visible addition is the Forget button and its note.
- **Performance:** no extra query. The session holds at most 10 entries of number and expiry.
- **Rollback:**
  - revert `AuthController.php`, `StaffAuth.php`, `TicketController.php`, `tickets/status.blade.php`, `routes/web.php` (the `no.store` group) and `bootstrap/app.php` (alias);
  - remove `PreventSensitiveCaching.php`;
  - existing sessions keep working; the new-format entries are ignored by the old code and expire with the session.
