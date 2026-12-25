# 24. Phase 6E.3A: security hardening, shared-workstation privacy and API containment

**Date:** 2026-12-25. **Status:** applied in the working tree, **uncommitted, awaiting owner review**. Development only: no production access, no Quinos connection, no populated-database writes, no migrations, no `.env` change, no real permission or token change, no package installed, no mail sent.

**Approved inputs:** D-RM05-1 (last-holder protection for Staff Settings), D-RM05-2 (audit self-service password changes), D-RM05-3 (audit history viewer), and the business clarification for Part E (containment only, no repair of the old API).

Details by topic:

| Doc | Topic |
|---|---|
| [25](25-shared-workstation-acceptance.md) | Part A: shared-workstation privacy, browser acceptance and performance |
| [26](26-audit-history-implementation.md) | Parts C and D: password-change audit and the Audit History page |
| [27](27-stock-mobile-api-architecture.md) | Part E: stock and mobile API containment (brief, see the note there) |
| [28](28-mariadb-security-concurrency-plan.md) | Part G: MariaDB concurrency harness, SQLite self-test, administrator SQL |
| [`docs/future-features/stock-opname/`](../future-features/stock-opname/README.md) | The postponed stock opname project: current review, requirements, backlog |

## 1. What changed, by part

| Part | Change | Main files |
|---|---|---|
| **A** shared workstation | Every response behind `staff.auth` (pages, feeds, exports, 403s) carries `Cache-Control: no-store, private`. A read-only session check (`GET /session/status`, no session start, no page-visit row, never extends the session) is asked by a small guard on every signed-in page: when the page returns from the back-forward cache, when its tab becomes visible, when another tab signs in or out, and every 60 s while visible. If the session ended, belongs to another sign-in, or no longer allows the page, the page is hidden and reloaded with a plain GET. | `PreventSensitiveCaching`, `StaffAuth`, `SessionStatusController`, `partials/session-guard.blade.php`, `layouts/app`, `layouts/thermal`, `auth/login` (sign-out notice to other tabs, no visual change) |
| **B** D-RM05-1 | `settings.staff` is protected like `settings.security`: at least one active account must keep each. Both are locked and checked independently in every staff change (deactivate, delete, permission replace or remove, preset). Role separation kept: the two permissions may be held by different people. No super-administrator exists, and no username or id is special-cased. | `StaffAdministration` (`PROTECTED`, `holders()`, `staffAdmins()`), `StaffChangeRefused::LAST_STAFF_ADMIN` |
| **C** D-RM05-2 | A successful self-service password change writes `staff.password_changed` (actor = target = the account holder, `by: self`) in the same transaction as the new hash. An administrator reset is now marked `by: administrator`. Nothing secret is recorded. A wrong current password changes nothing and writes nothing. | `StaffAdministration::changeOwnPassword()`, `AuthController::changePassword` |
| **D** D-RM05-3 | Settings, **Audit History** (`/settings/audit-history`): read-only view of `staff_audit_logs` with date, actor, account, event, module, outcome and search filters, 50 per page. Opened with the existing `settings.security` permission. Safe values only. Linked from the sidebar, Welcome and each account on Security Settings. | `AuditHistory`, `AuditHistoryController`, `settings/audit-history.blade.php`, `NavigationMenu`, `welcome/index`, `partials/header`, `settings/security` |
| **E** API containment | The stock count mobile API is **off by default** (`MOBILE_API_ENABLED`, default false): every `/api` route answers 404 before any token lookup, rate limiter or query. Switched on, its data routes need `stock.counts.index`. D1 and D2 not fixed, on purpose. No consumer found besides the unfinished Flutter app; the web Stock Counts pages do not use the API. | `config/mobile_api.php`, `MobileApiGate`, `MobileApiPermission`, `routes/api.php`, `bootstrap/app.php` |
| **F** proxy safety | `php artisan portal:proxy-check [--json]`: reviews `TRUSTED_PROXIES`, the tunnel marker, the shared login sources, the cache store and the session driver, and reports OK, WARN or FAIL per setting. Read-only, never run at start-up; exit code 1 on FAIL only. `*` is reported as FAIL. | `ProxyConfigurationCheck`, `ProxyCheck` command |
| **G** MariaDB preparation | A process-level harness for ticket numbering and staff safeguards (11 rounds), with fail-closed guards and a sabotage self-test. **SQLite self-test only**; MariaDB needs a new database and account, not created. | `docs/portal-quality-audit/harness/security-concurrency/` |
| **H** amber toast | Warning toasts use a semantic ink, `--gfs-on-warning` (`#1F2A1F`) on the unchanged amber `#C4953E`: 2.72:1 → **5.48:1**. Every toast now inherits its ink (icons, title, body, progress, close). Close buttons grew from 20 × 20 to 44 × 44 px with a visible focus ring; long words wrap. | `resources/css/theme.css`, `layouts/app.blade.php` |

### Found and fixed during the phase

| Finding | Fix |
|---|---|
| The closed API still counted requests against the `login` rate limiter, which the web sign-in shares per address or per shared LAN source. Repeated calls to the closed API could have used up the web sign-in allowance of a whole LAN. | `MobileApiGate` placed ahead of the throttle middleware in the priority list; test proves no limiter entry is written while closed, and that it counts again when switched on. |
| Audit search over free text could confirm a hidden email address (search "owner" finds a row whose text holds `owner@…`). | Rows whose text holds an email address are matched only on their event and on the staff names, never on their text. Search also matches staff names and usernames. |
| Audit filter fields were 38 px tall on phones. | 44 px minimum. |
| The session guard could keep a page hidden while a slow check hung. | 5-second limit; a slow check counts as a network failure (page kept). |
| Welcome used the Security Settings shield for Audit History. | Archive-box icon, as in the sidebar. |
| The sidebar hid Audit History from Security Settings holders: the Settings menu checked a permission named after the route and ignored the entry's `permission` key. Found by the browser click-through; the navigation test had missed it because its account held every route name. | `NavigationMenu::settings()` checks the entry's permission; new test `test_audit_history_follows_the_permission_that_opens_it`. |

## 2. Tests

| File | Tests | Covers |
|---|---|---|
| `SharedWorkstationPrivacyTest` (new) | 20 | `no-store` on pages, 403s, kitchen feed, streamed export and JSON; every sensitive route behind `staff.auth`; public pages unchanged; no remember-me cookie; status endpoint (signed in, signed out, invalid id, after sign-out, expiry not extended, no page-visit row, account switch, two tabs, deactivation, revoked permission, kitchen any-of permissions, unknown route, sessions from before this change); guard present on both layouts; sign-in page tells other tabs |
| `StaffPermissionSafeguardsTest` (extended) | 25 (+10) | Last Staff Settings holder (security page, deactivation, deletion, preset, remove all); separated roles and handover; inactive holders; rollback; no exempt account; password change audited without secrets; wrong current password; self vs administrator vs creation vs permissions; failed audit row rolls the password back |
| `AuditHistoryTest` (new) | 16 | Access (holder, non-holders, signed out, inactive); no write, delete or export route; safe before/after; no password, hash, token, email or raw JSON in the page; refused rows with reason; deleted account and console rows; every filter; inclusive dates; invalid values ignored; LIKE wildcards literal; search cannot confirm a hidden email; paging; links for holders only; no staff email in the page |
| `MobileApiContainmentTest` (new) | 8 | Off by default; every API route inside the gate; 404 with zero queries for every route with and without a token; rate limiter untouched while closed; permission floor when on; contract unchanged with the permission; D1 left as it is; web pages independent |
| `ProxyConfigurationCheckTest` (new, unit) | 22 | 14 proxy fixtures, mixed lists, marker, shared sources, cache store, session driver, command output and exit codes, JSON, never at start-up |
| `LoginSecurityTest` (changed) | | The API helper switches the API on for its own login-limit tests |
| `NavigationTest` (changed) | 14 (+1) | The expected Settings menu includes Audit History; the entry follows `settings.security`, not a permission named after the route |

## 3. Verification

| Check | Result |
|---|---|
| Full suite, run alone (final, after the last fix) | **1,322 tests: 1,321 passed, 1 optional skip, 30,484 assertions, 6 min 52 s** (baseline 1,245 / 29,975) |
| Operational simulator | **170 checks, 0 failed** |
| Analytics simulator | **57 checks, 0 failed** |
| Targeted regressions (auth, proxy, staff and permissions, tickets, audit history, shared workstation, API, P8 privacy, navigation, errors, sales, production and dashboard reports) | **271 tests, 3,433 assertions, all passed** |
| Asset build | `npm run build` passed |
| Browser acceptance (headless Edge, live disposable copy) | **45 of 45 checks** ([25](25-shared-workstation-acceptance.md)) |
| Click-through of the new and changed controls (same copy) | **15 of 15**: Welcome card, sidebar entry, Filters (mouse and keyboard), Apply, empty search, Clear, Page Activity Log link, Security Settings per-account link, close on all four toasts (44 × 44, one by keyboard), no script errors |
| Concurrency harness, SQLite self-test | **11 rounds, 62 of 62 expectations**; fail-closed sabotage **4 of 4 detected** ([28](28-mariadb-security-concurrency-plan.md)) |
| Screenshots | 9 before, 21 after (390 and 1440 px, light and dark), synthetic data; probe: 0 overflow, 0 unnamed controls, 0 unlabeled fields, 0 contrast failures on the changed parts |

Evidence (git-ignored): `storage/app/portal-quality-audit/phase6e3a/`: `screenshots/before`, `screenshots/after` (with `report.json`), `browser-final/` (acceptance, click-through and performance JSON), `browser-kit/` (the scripts), `concurrency/` (self-test and fail-closed reports), `render/`. The first browser run (`browser/`, 37 of 45) failed on a wrong check of mine (it judged the public sign-in page that Back lands on); it is kept with the corrected re-run (`browser-a1-rerun/`) and the clean final run.

### Not covered, honestly

- **MariaDB:** the harness has not run against MariaDB (needs approval, [28](28-mariadb-security-concurrency-plan.md)). SQLite results do not prove MariaDB locking.
- **Browsers:** Edge (Chromium) headless only. Firefox, Safari and real phones were not tested. Safari's back-forward cache rules differ; the guard's `pageshow` check is the safeguard there but was not exercised.
- **Financial reports and Kitchen pages with data:** checked at HTTP level (headers, permissions) and, for Kitchen, empty in the browser. The disposable copy has no Quinos data by design.
- **Production:** session driver, cache store and proxy values are unknown from here. Run `php artisan portal:proxy-check` on the server.

## 4. Pre-existing items seen, not changed

- The browser-tab title suffix (before "GFS Portal") and the Welcome subtitle (after "Gundaling Farmstead Portal") use an em dash.
- Header menu and theme buttons are 34 × 34 px on phones; Change Password and Security Settings fields are 38 px tall.
- Security Settings: the selected account's 10 px lines in the list measure 3.5 to 3.8:1.
- Local `.env` uses `CACHE_STORE=file` (proxy check WARN: not atomic across processes).

## 5. Owner decisions

| ID | Decision | Recommendation |
|---|---|---|
| D-6E3A-1 | A dedicated `settings.auditHistory` permission instead of reusing `settings.security` | Keep `settings.security` for now; add a dedicated permission when someone needs the history without Security Settings |
| D-6E3A-2 | An index on `staff_audit_logs (created_at)` (and `action`) for the history page | Approve as a later migration; not applied (no migrations in this phase) |
| D-6E3A-3 | Audit retention: how long rows are kept | Owner choice; nothing deletes rows today |
| D-6E3A-4 | Sign out other sessions after a self-service password change | Recommended; not done (changes session behaviour) |
| D-6E3A-5 | The 60-second check interval | Keep; shorter costs one request per visible tab per interval |
| D-6E3A-6 | `TRUSTED_PROXIES=*`: refuse at start-up, or keep the read-only report | Keep the report (the brief forbids blocking start-up); fix the value on the server |
| D-6E3A-7 | Switch production cache to `database` if it is `file` | Recommended after the proxy check on the server |
| D-6E3A-8 | Run the harness against MariaDB (new database and account, [28](28-mariadb-security-concurrency-plan.md)) | Approve, then an administrator runs the SQL |
| D-6E3A-9 | Stock opname: confirm no older app or script uses the old API | Owner confirmation |
| D-6E3A-10 | Error toast auto-dismiss: keep or make errors stay until closed | Make errors stay; not changed in this phase |
| Carried | D-H (P8); D-K2-1, D-K2-2; the `23` §5 server checklist | Unchanged |
