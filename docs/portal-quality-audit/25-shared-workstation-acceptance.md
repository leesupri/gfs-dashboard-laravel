# 25. Shared-workstation acceptance (Phase 6E.3A, Part A)

**Goal:** on a computer shared by several staff, nothing non-public stays readable after a confirmed sign-out, an account switch, a deactivation, a permission removal or an expired session. This covers open tabs and restored pages, not only the HTTP headers.

**Kept as approved:** public ticket visibility stays 15 minutes, the Forget button stays, server-side report caching is untouched, static assets keep their normal caching (served by Nginx in production, not by Laravel).

## 1. Design

Two layers, because a header alone cannot close a page that is already on screen.

| Layer | What it does | Where |
|---|---|---|
| **No browser storage** | Every response that passes `staff.auth` gets `Cache-Control: no-store, private` and `Pragma: no-cache`: pages, JSON feeds, CSV and XLSX exports, and 403 pages for signed-in accounts. The browser must ask the server again on Back and Forward, and Chromium refuses its back-forward cache for these pages. | `StaffAuth` → `PreventSensitiveCaching::apply()` |
| **The open page checks itself** | A small script on every signed-in page asks `GET /session/status?route=<this page>` when the page is restored from the back-forward cache (hidden while it checks), when its tab becomes visible, when another tab signs in or out (`storage` event and `BroadcastChannel`), and every 60 s while visible. If the answer is signed out, a different sign-in, or not allowed, the page is hidden and reopened with `location.replace(location.href)`: a plain GET that shows the sign-in page or the 403 page. | `partials/session-guard.blade.php` (in `layouts/app` and `layouts/thermal`) |
| **The check is read-only** | The status route runs without `StartSession`, CSRF or the page-visit log. It reads the session file once and never saves it, so an idle session still expires, and no `user_page_logs` row is written. It answers only `{signed_in, session, allowed}`. `session` is a random tag set at each sign-in (not the session id). `allowed` uses the same rules as `route.permission` and `kitchen.permission` (any one of the listed permissions), and is `null` for an unknown route. | `SessionStatusController` |

What the guard never does: send a form again, keep typed data, or act on a failed check. A network failure or a check slower than 5 seconds leaves the page as it is; the server still refuses any action from it.

**Remember-me:** staff sign-in has none. The login form has no such option, and a sign-in sets only the session and XSRF cookies (tested).

## 2. Browser acceptance (real browser, live disposable copy)

**Set-up:** Microsoft Edge (Chromium), headless, driven over the DevTools protocol. The portal ran under `php -S` from a scratch front controller that rewires every database connection before any opens: the application database is a new SQLite file in the session scratchpad, every other connection (Quinos included) points to a file that does not exist, sessions and cache live in the scratch folder, mail goes to the array transport. Synthetic accounts only. `.env` was neither read nor changed by the kit. A second server with a 1-minute session lifetime was used for the expiry case. Final run: fresh database `run2`, 2026-12-25.

| # | Scenario | Result |
|---|---|---|
| A1 | Sign out, then **Back** and **Forward**, on 7 pages: Audit History, Staff Settings, Security Settings, Page Activity Log, Live Kitchen Monitor, Kitchen Investigation, Change Password | **28 of 28.** Each page showed its content while signed in. After sign-out, Back asked the server for the page again (1 GET per page, logged) and landed on the sign-in page; no staff name, entry or kitchen content was on screen. Forward the same. The public sign-in page itself may come from the browser cache; it holds nothing private. |
| A1 | Back-forward cache | Refused for signed-in pages. Reasons reported by the browser: `MainResourceHasCacheControlNoStore`, `CacheControlNoStoreHTTPOnlyCookieModified`, `JsNetworkRequestReceivedCacheControlNoStoreResource`, and `BroadcastChannelOnMessage` (the guard's own listener). |
| A1 | Script errors | None |
| A2 | Leave a signed-in page and come back while still signed in | Reloaded from the server (not restored from memory) |
| A3 | **Account switch:** alpha's tab is open; charlie signs in from another tab | Alpha's tab reloaded at once and showed the sign-in page, no alpha content. Exactly 2 POSTs (sign-out and sign-in): nothing was resubmitted |
| A4 | **Two tabs, same account:** work in tab 2 | Tab 1 was not reloaded |
| A5 | Sign out in another tab | The open Staff Settings tab switched to the sign-in page immediately |
| A6 | **Permission revoked** while Audit History is open | Replaced after 59.4 s by "403 · Access restricted"; no audit entry left on screen |
| A7 | **Account deactivated** while Staff Settings is open | Signed out on screen after 59.7 s; no staff list left |
| A8 | **Session expired** (1-minute lifetime) while a page is open | Hidden and replaced by the sign-in page at the next check (59.9 s) |
| A9 | **No resubmission:** a page reached after a form POST (Change Password, wrong current password) is reloaded by an account switch | Reloaded with GET; the POST count did not change |

**45 of 45 checks passed.** Results: `storage/app/portal-quality-audit/phase6e3a/browser-final/browser-acceptance.json`. The first run (37 of 45) failed only on a wrong check of mine: it looked at the public sign-in page that Back lands on, which the browser may take from its cache. The check was corrected to "the server was asked for the protected page again", and the whole run was repeated on a fresh database.

### Previously viewed tickets, financial reports

- **Tickets:** public ticket pages were made `no-store` with the 15-minute view and Forget in 6E.3 (`TicketSessionSafetyTest`, 14 tests, unchanged and passing). Not repeated in the browser.
- **Financial reports** (sales, summary sales, production) need Quinos data, which the disposable copy has none of by design. They pass through `staff.auth`, so they get the same header; `test_every_sensitive_route_requires_a_signed_in_staff_account` fails if any `reports.*`, `sales.*`, `settings.*`, `kitchen.*`, `stock.*`, `print.*` or dashboard route is outside `staff.auth`.
- **Live Kitchen Monitor and Expo:** the monitor page and feed were checked (headers in tests, page in the browser, empty). Their JSON feeds carry `no-store`. The kitchen screens' own order clearing on sign-out or access removal (6E.2 RM-08) is unchanged.

## 3. HTTP-level tests

`tests/Feature/SharedWorkstationPrivacyTest.php`, 20 tests (listed in [24](24-phase6e3a-security-hardening.md) §2), on synthetic accounts in an in-memory database. They drive the real sign-in form, so the session cookie and session store behave as in a browser.

## 4. Performance

| Measure | Result (local, single-threaded `php -S`) |
|---|---|
| Status check round trip, 30 requests from the page | median **20 ms**, p95 21.7 ms, max 40 ms |
| Work per check | 1 session file read, 2 queries (account and its permissions), no write |
| Load | 1 request per visible signed-in tab per minute, plus one on each tab switch or sign-in elsewhere. Hidden tabs do not poll. 30 visible tabs ≈ 0.5 requests per second |
| Back to a signed-in page (now always refetched) | 39 ms to the response, 71 ms to load, against 41 ms and 76 ms for a normal visit: the same cost as opening the page |
| `no-store` header | Set in the existing middleware; no measurable cost |

Trade-off: Back and Forward between signed-in pages always reload from the server instead of showing a stored copy. On the measured pages that is the cost of a normal visit. Heavy report pages reload their (server-cached) results the same way.

## 5. Limits that remain

- **Up to 60 seconds:** a revoked permission, deactivation or expiry is shown on an open, visible tab at the next minute check. A sign-out or sign-in in the same browser is immediate. Any action from a stale page is refused by the server at once.
- **Not a guard against:** screenshots, printed pages, downloaded files (exports stay on the disk where they were saved), or a person reading the screen before the check runs.
- **Offline:** a page that cannot reach the server stays as it is (by design, to avoid hiding work on a network blip).
- **Other browsers:** see [24](24-phase6e3a-security-hardening.md) §3. Safari may keep `no-store` pages in its back-forward cache; the `pageshow` check then hides and re-checks the page.
- **Password change:** other sessions of the same account stay signed in (D-6E3A-4).
