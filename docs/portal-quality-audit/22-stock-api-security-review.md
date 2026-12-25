# 22. Stock count API security review (Phase 6E.3, RM-06)

**What this covers:** Part G of the Phase 6E.3 brief. It reviews the stock count API in `routes/api.php` and the mobile client that uses it, and proposes a design. Only one change was made: `api_token` is now hidden when a staff record is serialised (§5). The API contract, the tokens and the mobile behaviour are unchanged, and no migration was written.

- **Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, HEAD `7bf1d16`. All 6E.3 changes are uncommitted.
- **Evidence:**
  - source reading of `routes/api.php`, `app/Http/Controllers/Api/*`, `StaffApiAuth`, `StaffUser`, and the add-token migration;
  - a read-only reading of the Flutter client in `../gfs_mobile/lib`;
  - one isolated probe test, run once on an in-memory SQLite database with a synthetic account, then deleted (§2).
- **Not done:** no production access, and no token was read, issued or revoked on a real database.

## 1. How the API works today

| Area | Current behaviour | Source |
|---|---|---|
| Sign-in | `POST /api/auth/login` (`throttle:login` plus the web login's failed-attempt counters). A valid active account gets `Str::random(64)`, written to `staff_users.api_token` (meant to be written, see D1). | `AuthApiController::login` |
| Token check | `staff.api.auth` (`StaffApiAuth`) finds the active staff row whose `api_token` equals the bearer token. An inactive account is refused (401). | `StaffApiAuth` |
| Storage | Plain text in `staff_users.api_token` (`string(80)`, unique, nullable). | `2026_07_09_000001_add_api_token_to_staff_users.php` |
| Expiry | None. The token is valid until the next login or a logout. | – |
| Devices | One token per account. A new login on a second device replaces the first device's token, which then gets 401. | `AuthApiController::login` |
| Revocation | `POST /api/auth/logout` sets the token to null. An administrator has no way to revoke it, except deactivating the account. | `AuthApiController::logout` |
| Disabled accounts | Refused on the next request (`is_active = true` in the lookup). Probe: 401 after deactivation. | `StaffApiAuth` |
| Permissions | **None on any API route.** `routes/api.php` has no `route.permission`. The controllers only scope stock counts to `created_by` = the caller. | `routes/api.php`, `StockCountApiController` |
| Permission changes while signed in | Not applicable, because no permission is checked. Removing `stock.counts.index` in Security Settings does not affect the API. | – |
| Data returned | Warehouses and items from `reports_mysql` (ids, code, name, units, conversions, category; no costs). The caller's own stock counts and lines. | `ItemApiController`, `WarehouseApiController` |
| Rate limits | The login route only. The data routes are not limited. | `routes/api.php` |
| Audit | None for API sign-in or stock count changes made through the API. | – |

## 2. Confirmed defects (each needs a separate approval)

These were confirmed by the probe below, on a synthetic account in an in-memory database. They are **not fixed**: fixing D1 alone would make D2 reachable.

| ID | Defect | Evidence | Effect today |
|---|---|---|---|
| **D1** | **The login token is never saved.** `StaffUser::$fillable` does not list `api_token`. `$staffUser->update(['api_token' => $token])` is therefore silently ignored: the response carries a token, but the database keeps NULL. | Probe: login 200, token length 64, `staff_users.api_token` = NULL. `GET /api/auth/me` with the returned token: **401**. `git log -S api_token -- app/Models/StaffUser.php`: the field was never fillable. The current test (`test_api_login_does_not_reveal_accounts_and_still_works`) checks only the token's length. | A fresh API login cannot reach any protected route, so the mobile API does not work against this code. A token written to the database by some other means would still work, with no expiry. |
| **D2** | **No permission check on the stock count API.** Any active account with a stored token can list, create, edit, submit and delete its own stock counts, and read every warehouse and item, without `stock.counts.index` or any other permission. | Probe: an account with **no permissions** and a stored token got **200** on `GET /api/stock-counts`. | Not reachable through a fresh login today, only because of D1. Reachable by any token already stored, which cannot be verified from here. |
| **D3** | **`api_token` was not hidden** when a staff record was serialised (`toArray`/JSON). | Probe: `toArray()` contained `api_token`. No current view or response serialises a staff record (`@json`, `toJson`, `Js::from` searched: none). | Latent. **Fixed in 6E.3** (non-breaking, §5). |

**Recommendation:** treat D1 and D2 as one change. Add the permission check first, then make the token storable, then re-issue tokens (§4). Do not fix D1 on its own.

## 3. Existing clients and compatibility

The only client in the workspace is `../gfs_mobile` (Flutter, `version: 1.0.0+1`). It was read, not run. It already disagrees with the server in several places, independently of D1:

| Client expects | Server does | Result |
|---|---|---|
| Login JSON with `success: true` and `user` | `{token, staff_user}`, no `success` | The client throws "Login failed" |
| `GET /auth/me` returns `permissions` | Returns `id`, `name`, `title` | The client gets an empty permission list |
| `PUT /stock-counts/{id}` (edit the notes, date or type) | No such route (405) | Edit fails |
| `POST /stock-counts/{id}/lines` with `{lines: [...]}` (a batch) | Expects a single line (`item_id`, `item_name`, `item_uom`, `qty_entered`, `uom_entered`) | Line upload fails validation (422) |
| Sends `device_name`, `platform` at login | Ignored | No device record |
| Token in `FlutterSecureStorage` (`auth_token`), user JSON in `SharedPreferences` | – | Token storage on the device is appropriate |

**Conclusion:** no working mobile client exists for this API as written. That lowers the cost of a breaking redesign, because there is no working installed base to keep compatible. It needs the owner's confirmation that no other client (an older app build, a script) is in use. That **cannot be verified from here**.

## 4. Recommended design

| Topic | Recommendation |
|---|---|
| Permissions | Add `route.permission` (or a dedicated `api.permission` middleware) to every API route. Map `api.stock-counts.*` to `stock.counts.index`, and approval actions (if added later) to `stock.approve`. Warehouses and items need `stock.counts.index` too: they exist only to support counting. A refusal returns 403 JSON with an approved reason (K-3 list). |
| Permission changes while signed in | Check the permission on every request, which the middleware does automatically, as on the web. A revoked permission takes effect on the next call with no re-login. |
| Token storage | Store only `hash('sha256', $token)` in a new `staff_api_tokens` table and compare with `hash_equals`. The plain token is shown once, in the login response. |
| Token table | `id, staff_user_id, token_hash (unique), name (device), platform, created_at, last_used_at, expires_at, revoked_at, revoked_by`. |
| Expiry | 30 days absolute, plus 7 days idle (refreshed `last_used_at`, written at most once an hour). Owner decision: the counting cadence (daily or monthly) sets how long a phone may stay signed in. |
| Devices | One row per device login, so a second phone no longer signs the first one out. Optional limit: 3 active devices per account, oldest revoked first. |
| Revocation | Logout revokes the current row. Deactivating an account, or an administrator password reset (both audited by RM-05), revokes every row for that account. Security Settings shows the account's devices with a "Sign out this device" action. |
| Audit | `staff_audit_logs`: `api.login`, `api.login.refused` (throttled only, no username guessing), `api.logout`, `api.token.revoked`, and the stock count create, submit and delete actions with the count id and warehouse id. Never the token or its hash. |
| Rate limits | A per-token limit on the data routes, for example 120 requests a minute, keyed by token id, not by address. |
| Transport | HTTPS only for the public URL: the tunnel already provides it. A LAN-only HTTP API is acceptable only on the private network. |

## 5. Change made in 6E.3 (non-breaking)

`StaffUser::$hidden` now includes `api_token`. The login response builds its JSON explicitly (`token`, `staff_user` with id, name and title), so nothing a client receives changes. Covered by the full suite. `LoginSecurityTest`'s API tests pass unchanged.

## 6. Rollout plan (for approval, not started)

1. **Decide:** D-RM06-1 (permission names), D-RM06-2 (expiry), D-RM06-3 (device limit). Confirm that no client other than `gfs_mobile` is in use.
2. **Server, behind a flag** (`API_TOKENS_V2=false`):
   - migration `staff_api_tokens`, prepared with an impact report and applied only on approval;
   - the new guard, permission middleware and audit;
   - tests for every row of §4.
3. **Client:**
   - align `gfs_mobile` with the contract (login keys, `/auth/me` permissions, line batch or single line, edit route);
   - handle 401 as "signed out, sign in again";
   - handle 403 with the server's message.
4. **Switch:**
   - set the flag;
   - every existing plain token stops working, which affects at most the tokens written outside the login path (D1);
   - users sign in again on the new app build;
   - clear the old `staff_users.api_token` column (data change, approved separately);
   - drop the column in a later release.
5. **Rollback:** set the flag back to false. The old column stays until step 4's clean-up is approved. A rollback re-opens D2 unless the permission middleware is kept, which it should be.

## 7. Compatibility matrix

| Change | Breaks current server contract | Affects the current Flutter build | Needs re-login |
|---|---|---|---|
| `api_token` hidden (done) | No | No | No |
| Permission middleware on API routes | Only for accounts without `stock.counts.index` | No, because the build cannot sign in today | No |
| Make the token storable (D1) | No | No, the build fails earlier | No |
| Hashed tokens, new table | No (same `Authorization: Bearer`) | No | Yes, once |
| Expiry, idle timeout | No | Needs 401 handling | When expired |
| Multi-device tokens | No | No | No |
| Contract alignment (login keys, `/auth/me`, lines) | Additive if done on the server; breaking if done on the client only | Yes, the fix | No |

## 8. Owner decisions

- **D-RM06-0:** approve fixing D1 and D2 together (separate approval, as the brief asks).
- **D-RM06-1 to D-RM06-3:** as in §6.
- **D-RM06-4:** align the server to the Flutter contract (additive) or the Flutter app to the server.
