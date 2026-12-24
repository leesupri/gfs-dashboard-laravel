# 08. Permission regression

## Scope and method

The checks ran in two isolated environments. No production, no populated database writes, no Quinos.

- **Portal pages:** `PortalAuditTest`, outside the repository. It uses in-memory SQLite and the synthetic Quinos fixture `QuinosSalesFixture`, and requests every portal GET route as four accounts:
  - an administrator with the full permission catalogue;
  - an account with no permissions (`none`);
  - an account under the today restriction;
  - an anonymous visitor.

  Writes were exercised by `WorkflowAuditTest` on the same throwaway database.
- **Kitchen Operations:** `render-6e.php` on a masked SQLite copy of the kitchen tables. Every other connection was pointed at an empty file, so a stray query fails instead of reading real data.

  Ten persona bundles were used: Administrator, Manager, Supervisor, Cashier, Waiter, Kitchen (MAIN, PIZZA), Bar (BAR), Expo, Runner and Restricted. **The portal has no roles**, so these bundles are realistic grant sets, not roles. Every page, feed and export was requested per persona.

  The result was compared with what the route middleware (`route:list`) says each persona should reach.
- **Full test suite:** 1,109 tests, 28,247 assertions, OK. It includes `NavigationTest`, `KitchenSafetyTest`, `FeedGateTest`, `EmployeePrivacyTest`, `SensitivePathsTest` and `LoginSecurityTest`.

## Results

### Portal (P-checks)

| Check | Result | Evidence |
|---|---|---|
| Account with no permissions | **PASS.** 403 on all 64 permissioned GET routes. 200 only on Welcome, Change Password and the two public ticket pages. | `hits.jsonl` (`none`) |
| Anonymous visitor | **PASS.** 302 to `/login` on 67 routes. 200 only on login and the two public ticket pages. | `hits.jsonl` (`anon`) |
| Today restriction | **PASS.** Dashboard, Sales, Summary Sales and Item Sales redirect to the last closed business day (2026-12-09 in the fixture). | `hits.jsonl` (`restrictedtoday`) |
| A grant takes effect immediately | **PASS.** The new staff member gets 403 on Sales, is granted `sales.index`, then gets 200. | `workflows.jsonl` |
| Unknown permission names are dropped | **PASS.** Granting `sales.index` together with a made-up name stores only `sales.index`. | `workflows.jsonl` |
| Self-escalation without `settings.security` | **PASS.** 403, and the grants are unchanged. | `workflows.jsonl` |
| Inactive or deleted account mid-session | **PASS.** The next request redirects to login. | `session.jsonl` |
| Self-lockout | **FINDING SEC-03.** An administrator can remove their own `settings.security` grant and then gets 403 on Security. They can also deactivate their own account through the edit form (deleting yourself is refused). | `workflows.jsonl` |
| Permission update atomicity | **FINDING SEC-07.** `SecuritySettingController@update` deletes and then inserts without a transaction. A failure between the two leaves the account with no permissions. | code reading |
| Audit of permission and staff changes | **FINDING SEC-02.** 0 `staff_audit_logs` rows after staff creation, update, deletion and permission changes. | `workflows.jsonl` |
| Catalogue entries with no route check | **FINDING SEC-06.** `welcome`, `sales.receipt`, `print.receipt`, `print.itemSales`, `print.summarySales` and `print.test` are offered as grants but never checked by `CheckRoutePermission` (the routes are mapped to their parent report). Revoking them changes nothing, which is misleading. | `01`, permission model |
| Stock count API | **FINDING SEC-04.** `api/stock-counts*` checks only for an active account with a bearer token. No permission is checked. Tokens are stored in plain text and never expire. | code reading |
| Public ticket status | **FINDING SEC-05.** `tickets/status?number=TKT-YYYYMM-NNNN` shows the subject, category and dates to anyone. Numbers are sequential. | `session.jsonl`, code reading |

### Kitchen Operations (K-checks)

The pages each persona reached on the copy were:

| Persona | Admin | Manager | Supervisor | Cashier | Waiter | Kitchen | Bar | Expo | Runner | Restricted |
|---|---|---|---|---|---|---|---|---|---|---|
| Pages reached | 58 | 56 | 36 | 12 | 5 | 5 | 3 | 5 | 3 | 0 |

- **Looser than the middleware:** **0 pages.** No persona reached a page its grants should not open.
- **Stricter than a naive reading, all correct:**
  - Cashier and Waiter get 403 on the exception detail. It needs `kitchen.exceptions.view`, which their bundles leave out.
  - Kitchen and Bar staff are scoped to their own stations: 403 on other stations, and `/kitchen/monitor` returns 302 to their station.

**Feeds:**

| Feed | Allowed (200) | Refused (403) |
|---|---|---|
| monitor-all | Administrator, Manager, Supervisor | the other seven |
| monitor-MAIN | the above, plus Kitchen | others |
| monitor-BAR | the above, plus Bar | others |
| expo | Administrator, Manager, Supervisor, Expo | others |
| collection, runner | Administrator, Manager, Supervisor, Waiter, Expo, Runner | Cashier, Kitchen, Bar, Restricted |

- Anonymous requests to `/kitchen`, a bill investigation, the monitor feed and an export all got 302 to login.

**Exports (report workbook and per-bill workbook):**

- Administrator and Manager: 200 XLSX.
- The other eight personas: 403.

**Restricted data:**

- **Employee names:** 0 leaks of real staff names in 58 pages and 60 feed responses across all personas. The scan read each whole response body, so it covered HTML, inline JSON, `data-*` attributes, chart payloads and tooltip text.
- **Customer names:** they appear in the monitor and expo feeds for Administrator, Manager, Supervisor and station staff (counts of customer fields: monitor-all 137, MAIN 8, BAR 5, expo 11). They are absent for the Expo persona.

  This matches the P8 implementation. **Whether wall screens should show customer names is still your open P8 decision**; it is not a regression.
- **Raw evidence:** behind `kitchen.investigation.raw`, and audited.
  - Searching by sender name needs the same permission. Without it, the search accepts only the numeric Quinos employee id, with the message "Search by the Quinos employee id…".
- **Error responses:** a thrown exception containing a marker, "SQLSTATE", a password-like string and a server path rendered the 500 page with none of them present (`app.debug=false`).

### P1–P8 preservation

All P1–P8 tests in the suite pass, including:

- `EmployeePrivacyTest` (8);
- `NoPreparationCategoryTest`;
- `InvestigationAccuracyTest`;
- `ChristmasEveRegressionTest`;
- `RealFixtureRegressionTest`.

The simulator `verify` passed 169 of 169 checks, and analytics passed 57 of 57. **No permission change was made in this audit.**

## Findings

| ID | Route / module | Evidence | Current | Expected | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|
| SEC-01 | `POST tickets` (public) | 25 submissions in one minute accepted, 50 mails queued | No throttle or CAPTCHA. A confirmation mail goes to any address typed in. | Rate-limited, and abuse cannot turn the portal into a mail relay | `throttle:` middleware on the route (for example 5 per 10 minutes per IP), plus optionally a honeypot field. No mail to unverified addresses beyond one per window. | **P1** | S | Low |
| SEC-02 | Staff and Security settings | 0 audit rows | Creating staff, changing passwords, deleting staff and granting or revoking permissions leave no trace | Every change recorded with who, when, which account and which permission (without passwords) | Write `staff_audit_logs` rows in `StaffSettingController` and `SecuritySettingController` | P2 | S–M | Low |
| SEC-03 | Security, Staff | `workflows.jsonl` | An admin can revoke their own `settings.security` and deactivate their own account | The last holder of `settings.security` cannot remove it; nobody can deactivate themselves | Guard in both controllers, with a clear validation message | P2 | S | Low |
| SEC-04 | `api/stock-counts*` | code | Any active staff account with a token can create, submit and delete counts | The API requires a stock permission; tokens expire and are stored hashed | Add a permission check (for example `stock.counts.create`). Hash tokens (Sanctum-style) with an expiry. The mobile app may need a re-login. | P2 | M | Medium (mobile client) |
| SEC-05 | `tickets/status` | `session.jsonl` | A sequential number shows the ticket subject | The lookup needs the number plus the submitter's email, or a random token | Add an email or token check | P3 | S | Low |
| SEC-06 | Permission catalogue | `01` | Six grants are never checked | Either checked or removed from the catalogue, with a note | Remove them from `$availableRoutes`, or map them | P4 | S | Low |
| SEC-07 | `settings/security/{id}` | code | Delete-then-insert outside a transaction | Atomic | Wrap it in `DB::transaction` | P3 | S | Low |
| SEC-08 | `settings/printer` | `workflows.jsonl`: stored `example.invalid; rm -rf` | `ip_address` accepts any text; `sendCut` opens `fsockopen(ip, 9100)` | IPv4 or hostname validation | `ip` or a hostname regex rule on store and update. (`fsockopen` does not run a shell, so this is data hygiene and SSRF reduction, not command injection.) | P3 | S | Low |

**Not verified, and why**

- **Real browser sessions with CSRF (419):** the PHPUnit environment disables CSRF verification, so a real 419 could not be produced. The 419 page itself was rendered with `abort(419)` (see `10`).
- **`log-viewer`:** it is gated by `log-viewer.index`. It was not rendered, because it reads `storage/logs`, which may contain real data.
- **Production grant sets:** this audit read no real permission rows, so whether real accounts match the persona bundles is unknown.
