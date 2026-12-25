# 19. Phase 6E.3: security, access control and shared-workstation safety

**What this phase did:**

- K-1: ticket numbers that stay unique under simultaneous submissions, a form sent twice saved once, and mail only after a saved ticket;
- K-2: a new session at sign-in, a cleared session when an account stops being valid, a time limit and a Forget button for public ticket views, and no browser caching of ticket and helpdesk pages;
- K-3: an allow-list of the reasons a 403 may show, on the branded page and in JSON;
- K-4: a review of how the client address is decided behind the proxies, with fixtures and a server checklist (no infrastructure change);
- RM-05: audit rows for staff and permission changes, protection of the last security administrator and against self-lockout, and permission saves in one locked transaction;
- RM-06: a security review of the stock count API, one non-breaking fix, and two confirmed defects flagged for separate approval.

- **Date:** 2026-12-25.
- **Branch:** `feature/kitchen-operations`. HEAD is `7bf1d16` ("Phase 6E.2 — Operational Clarity, Accessibility and Design System Adoption"). Every change below is uncommitted.
- **Related documents:**
  - `20-ticket-concurrency-and-session-safety.md`: K-1 and K-2 in full, with the process harness and the MariaDB procedure.
  - `21-staff-permission-safeguards.md`: RM-05 in full.
  - `22-stock-api-security-review.md`: RM-06, the defects and the proposed design.
  - `23-proxy-verification-checklist.md`: K-4 and the server checklist.
  - `11-prioritised-remediation.md`: the Phase 6E.3 acceptance matrix.

**Restrictions honoured:**

- Development and isolated test databases only: in-memory SQLite for the suite, new disposable SQLite files for the harnesses. No production access, no Quinos connection, no write to a populated database, no database reset, no migration on any existing database, no `.env` change.
- No real account's permissions changed and no real token invalidated: synthetic accounts only. No credential-file access, no package installed, no real mail (the `array` transport or a transport that always fails), no printing, no scheduler, no infrastructure change.
- Release version unchanged. Nothing committed, pushed or merged. The user's Vite dev server and `public/hot` were not touched.
- Phase 6E.4 and Phase 7 were not started.

## Part A: pre-flight

| Check | Result |
|---|---|
| Branch and HEAD | `feature/kitchen-operations` at `7bf1d16`; working tree clean at the start |
| 6E.1 committed | Yes, `124e9d5` |
| `DESIGN.md` adopted | Yes. It is at the repository root and is part of `7bf1d16`. `proposed-DESIGN.md` is kept, with a pointer to the adopted file |
| P8 files | `QuinosText.php`, `EmployeePrivacyTest`, `QuinosTextTest` and `phase6d-privacy-p8.md` unchanged since `08e5509` |
| Doc 11 line endings | **Unexpected difference.** The working copy is CRLF on all 188 lines, with no BOM. The committed blob in `7bf1d16` is LF, because `.gitattributes` (`eol=lf`) normalises it on commit. Git shows no change. The working copy stays CRLF, as the brief asks; the 6E.3 update below was written with CRLF and checked for bare LF |

## Part B to G: summary

| Item | Root cause | Change | Tests | Detail |
|---|---|---|---|---|
| **K-1** ticket numbers | The next number came from the latest row by text order, outside any retry. Two simultaneous submissions could read the same number; the second failed with a 500 after the first mail could already be queued. Past 9,999 tickets in a month, text order proposed a taken number every time | `Ticket::createWithNumber()`: each try is one transaction; a unique-index clash or a recognised lock conflict is retried up to 40 times with a short random wait; the number is the highest numeric tail plus one. A per-form key (`SubmissionGuard`) saves a form sent twice only once. Mail is sent only after the ticket is saved, and a failed mail never removes the ticket | `TicketNumberingTest` (20), with `TicketRateLimitTest` unchanged | `20` Part B |
| **K-2** shared computers | Sign-in kept the old session id and token. A deactivated account's session was only redirected, not cleared. A public ticket stayed viewable for the whole session, and its page could be cached by the browser | Sign-in invalidates the session and issues a new token; `StaffAuth` does the same for an inactive or missing account. Public ticket views expire after 15 minutes (`TICKET_VIEW_MINUTES`), at most 10 are kept, and a "Forget this ticket on this computer" button removes one. Ticket and helpdesk pages send `Cache-Control: no-store, private` | `TicketSessionSafetyTest` (14), `LoginSecurityTest` unchanged | `20` Part C |
| **K-3** 403 reasons | The branded page and JSON showed any 403 message of 160 characters or fewer. A future `abort(403, $text)` could carry a name, a path or an exception text to the screen | `App\Support\Http\ForbiddenReason`: eight approved sentences. Any other message shows the page's generic text, and in JSON `You do not have permission to access this page.` | `ForbiddenReasonTest` (7), `ErrorPagesTest` (one test changed) | §1 below |
| **K-4** proxy and client identity | The portal's rate limits depend on the client address, which depends on nginx, Docker's gateway address and the tunnel marker. None of that was pinned by tests | No code change. Fixtures pin the current behaviour for LAN, tunnel, spoofed headers and an unmarked trusted proxy. A server checklist covers what only the host can prove | `ClientIdentityTest` (9) | `23` |
| **RM-05** staff and permissions | No audit rows for staff or permission changes. Nothing stopped an administrator from deactivating or deleting themselves, removing their own security access, or removing the last security administrator. Permission saves deleted and re-inserted rows outside a transaction | `App\Services\Staff\StaffAdministration`: create, update, delete and permission replacement each run in one transaction, lock the security holders, and check afterwards that one active security administrator remains. Refusals have fixed messages and their own audit rows. Name and email are recorded only as "changed" | `StaffPermissionSafeguardsTest` (15) | `21` |
| **RM-06** stock count API | The API has its own token check but no permission check, and the login path does not store the token it returns | `StaffUser::$hidden` now includes `api_token` (non-breaking). D1 and D2 are flagged, not fixed | Full suite, `LoginSecurityTest` API tests unchanged | `22` |

### Defects confirmed in RM-06 (need separate approval)

- **D1:** `api_token` is not in `StaffUser::$fillable`. The API login answers 200 with a token, but stores NULL, so `/auth/me` answers 401 with that token. The API login does not work today.
- **D2:** a token stored by any other route reaches `GET /api/stock-counts` and the other stock routes with no permission check: 200 for an account with no permissions at all.
- Fixing D1 alone would make D2 reachable by every active account. The two must be fixed together (D-RM06-0). The Flutter client `gfs_mobile` 1.0.0+1 does not match the server's contract either (`22` §3).

## 1. K-3: approved 403 reasons

**Root cause.** The branded page showed the exception message of any 403 when it was 160 characters or fewer, and JSON showed it in every case. A length limit does not stop a name, a path or a query from reaching the screen. Every message written today is safe, but nothing kept it so.

**The list** (`app/Support/Http/ForbiddenReason.php`). A message is shown only when it matches one of these sentences exactly, ignoring surrounding spaces:

| Code | Sentence |
|---|---|
| `no_permission` | You do not have permission to access this page. |
| `stock_approve` | You do not have permission to approve stock counts. |
| `stock_reject` | You do not have permission to reject stock counts. |
| `report_refresh` | You do not have permission to refresh this report. |
| `today_sales_locked` | Today's sales are not available until the day is closed. |
| `today_production_locked` | Today's production is not available until the day is closed. |
| `cost_alert_drafts_only` | You may save drafts but not send alerts. |
| `analytics_station_scope` | That station is outside your analytics scope. |

**Behaviour:**

- **Page** (`errors/gfs-portal.blade.php`): an approved sentence is shown, escaped. Any other message, including an empty or long one, is not shown; the page keeps its generic 403 text.
- **JSON** (render callback in `bootstrap/app.php`, for requests that expect JSON): `{"message": <approved sentence or the generic sentence>}` with status 403 and the original headers. Debug mode does not add detail.
- **Logs:** unchanged. Page logs still record the original message for staff.
- **Other statuses:** unchanged.

**Files:** `app/Support/Http/ForbiddenReason.php` (new), `bootstrap/app.php`, `resources/views/errors/gfs-portal.blade.php`, `tests/Feature/ErrorPagesTest.php`.

**Tests** (`ForbiddenReasonTest`, 7):

1. Every approved reason is shown on the page and in JSON.
2. The generic reason is kept.
3. Unknown, empty and long reasons fall back to the generic text.
4. Sensitive messages (a path, a query, an email address, an exception text) never reach the page or JSON, even with debug on.
5. Status, headers, escaping and the artwork are kept.
6. Other JSON errors are unchanged.
7. **A scan of `app/`:** every `abort(403, '...')` literal and every `HttpException(403, ...)` message in the application, including class constants, must be on the list. Comments are ignored. It finds all 10 places today, and every one is approved. A new 403 text fails this test until it is added to the list.

**Changed test.** `ErrorPagesTest::test_a_403_shows_the_applications_short_reason_only` became `test_a_403_shows_an_approved_reason_only`. It checks that an approved sentence is shown, that "Today&#039;s" is escaped, that a long text is hidden, and that `<b>x</b>` is shown neither raw nor escaped while the page keeps its default text.

**Compatibility.** Every message the application writes today is on the list, so no visible text changes. A future 403 message must be added to the list in the same change.

**Rollback.** Revert `gfs-portal.blade.php`, `bootstrap/app.php` and `ErrorPagesTest.php`, and remove `ForbiddenReason.php` and `ForbiddenReasonTest.php`. No data involved.

## 2. Found and fixed during the phase

| Finding | Where | Fix | Evidence |
|---|---|---|---|
| The staff detail card showed the literal text `{{ $selectedStaff->username }}` instead of the username. An escaped Blade echo (`@{{`), introduced in `c7d10fc` | `resources/views/settings/staff.blade.php` line 209 | `@{{ … }}` → `{{ … }}` | Screenshot `settings-staff-refused-1440-light-v3.png` now shows "admin · Test account" |
| The toast body text (`text-white/70`) measured 3.64:1 on the error red. The refusal messages of RM-05 appear in this toast | `resources/views/layouts/app.blade.php` | `text-white`: 5.7:1 on the error red, 4.7:1 on the info blue | Reshot in `screenshots-v2` |
| `api_token` was part of `StaffUser::toArray()` and `toJson()` | `app/Models/StaffUser.php` | Added to `$hidden` (RM-06) | `22` §5 |

**Not fixed, older than 6E.3:** the amber warning toast keeps white text at 2.72:1. It needs a dark text colour on amber, which is a design-token change outside this scope (RM-12 follow-up).

## 3. Login page (Part H)

The login page was shot at 390 px and 1440 px, light and dark, and was not redesigned.

- **Light and dark are identical, byte for byte.** The login page has one fixed design and does not follow the portal theme. This is how it was before 6E.3; recorded as found, not changed.
- The only change behind the page is server-side: a new session id and token at sign-in (K-2).
- Its small texts below AA are the existing RM-12 and RM-17 items, unchanged.

## 4. Screenshots and evidence

Synthetic data only: synthetic accounts, synthetic tickets on `203.0.113.x`. Staff and customer names masked. Headless Edge, `--force-prefers-reduced-motion`, after `npm run build`.

Copied to `storage/app/portal-quality-audit/phase6e3/` (git-ignored, local only):

- `screenshots/` (31 PNG and `report.json`): ticket form, the 409 "still being sent" state, ticket status shown, forgotten and looked up again, keyboard focus on the Forget button, approved and unknown 403 pages, Staff and Security refusals, login.
- `screenshots-v2/` (10 PNG and `report.json`): the refusal pages after the toast fix, and the full-height ticket status pages.
- `screenshots-v3/` (2 PNG and `report.json`): the staff card after the username fix.
- `evidence/`: the probe detail and the build log.

**Probe results on the changed elements:**

- The Forget note and button pass AA contrast. The button is 44 px high, reachable with Tab, and shows a visible focus ring.
- The refusal toast passes after the fix.
- No console errors. The only overflowing element is the existing fixed decorative layer of the public ticket pages.
- The remaining contrast failures on the ticket pages, Settings and the login small text all predate 6E.3 (RM-12, RM-17).

The harness (render test, router, shooter, concurrency and bench scripts) stayed in the session scratchpad and is not part of the repository.

## 5. Tests

| Run | Result |
|---|---|
| New test files | `TicketNumberingTest` 20, `TicketSessionSafetyTest` 14, `ForbiddenReasonTest` 7, `StaffPermissionSafeguardsTest` 15, `ClientIdentityTest` 9: **65 new tests** |
| Full suite | **1,245 tests: 1,244 passed, 1 skipped** (the optional one, as before), 29,975 assertions, 6 min 19 s. Run alone, after the last code change |
| Kitchen simulator | `kitchen:simulate verify`: **170 checks, 0 failed** |
| Analytics simulation | analytics profile: **57 checks, 0 failed** |
| Targeted regressions | Tickets, login, staff and security, 403 and error pages, client identity, P8 privacy (`EmployeePrivacyTest`, `QuinosTextTest`), Expo, Investigation Summary, sales, production, dashboard and cost-alert reports: **302 passed**. Permissions and access (navigation, HTTPS proxy, feed gate, kitchen safety, report cache admin and HTTP, Order Board): **113 passed** |
| Asset build | `npm run build`: passed. The new classes are in the built stylesheet; `public/hot` untouched |

Baseline before 6E.3: 1,180 tests (1,179 passed, 1 skipped), 29,355 assertions; simulators 170 and 57.

## 6. Performance

Measured on a new SQLite file with the full migration (`bench6e3.php`, scratchpad). Medians of repeated runs.

| Measure | Before | After |
|---|---|---|
| Next ticket number, 12,000 tickets in one month | 0.22 ms, proposing `TKT-202612-10000` (already taken) | 2.35 ms, proposing `TKT-202612-12001` |
| `POST /tickets`, no form key | – | 22.7 ms, 16 queries |
| `POST /tickets`, with a form key | – | 32.2 ms, 20 queries (4 cache queries for the key) |
| The same form sent again | – | 1.09 ms, 2 queries |
| Sign-in | – | 203 ms, 16 queries (bcrypt is most of it) |
| `PUT /settings/security`, 20 permission changes | – | 14.8 ms, 52 queries, 20 audit rows |

At a realistic monthly ticket volume the number query difference is negligible. The extra work in RM-05 is bounded by the size of one administrator change. K-2 and K-3 add no queries.

## 7. Verification status

**Fully verified here (local, automated):**

- Ticket numbering logic, retries, the past-9,999 case, the duplicate-form guard, mail ordering, the "could not be saved" path.
- Session behaviour at sign-in, sign-out and deactivation; ticket view expiry, the 10-entry cap and Forget; `no-store` headers.
- The 403 allow-list on the page and in JSON, and the scan of every 403 text in `app/`.
- Staff and permission rules, refusals, audit rows and their masking, and the delete of a referenced account.
- Client identity fixtures for LAN, tunnel, spoofed headers and an unmarked trusted proxy.
- The changed screens: render, contrast, keyboard, 390 px and 1440 px, both themes.

**SQLite only (not accepted for MariaDB or MySQL):**

- Simultaneous submissions and simultaneous administrator changes (process harness, `20` §4 and `21` §6). No duplicate number and no lost security administrator in any run. SQLite allows one writer per file, so lock errors and some 500s in the rate limiter appear that MariaDB should turn into waits. That is a claim to verify, not a result.

**Needs MariaDB (approval for a new, isolated database):**

- The `20` §6 procedure for K-1, and the RM-05 admin races on the same database. `gfs_kitchen_conc_disposable` is not used and was not touched.

**Needs the server or infrastructure (approval):**

- `23` §5: topology, `TRUSTED_PROXIES`, the Docker gateway, the cache and session drivers, concurrent rate limiting on the real cache store, cloudflared ingress.
- The production cache store must be `database`, `redis` or `memcached` for the duplicate-form guard and the rate limits to be atomic across processes.

## 8. Owner decisions

| Decision | Question | Detail |
|---|---|---|
| **D-K2-1** | Keep 15 minutes for a public ticket view (it was the 120-minute session), or choose another value through `TICKET_VIEW_MINUTES` (a `.env` change, deployed with `deploy-update.ps1 -ConfigOnly`) | `20` §8 |
| **D-K2-2** | Send `no-store` on every signed-in staff page? Today Back can still show a stored staff page after sign-out until it is reloaded. One line, but Back would then re-run report queries; needs a measurement on the real reports | `20` §8 |
| **D-RM05-1** | Protect `settings.staff` on the last holder too? Today only `settings.security` is protected | `21` §8 |
| **D-RM05-2** | Audit a password change made by the staff member themselves? | `21` §8 |
| **D-RM05-3** | Add a screen that lists staff audit rows? | `21` §8 |
| **D-RM06-0** | Approve fixing D1 and D2 together, as a separate change | `22` §8 |
| **D-RM06-1 to 3** | API permission names, token expiry, device limit | `22` §6 |
| **D-RM06-4** | Align the server to the Flutter contract, or the Flutter app to the server | `22` §8 |
| **K-4 `TRUSTED_PROXIES=*`** | Should the code refuse `*`? A one-line change, not made because the production value is unknown | `23` §4 |
| **MariaDB check** | Approve a new, isolated database for the K-1 and RM-05 concurrency procedure | `20` §6 |
| **Server checklist** | Approve running `23` §5 on the host | `23` §5 |
