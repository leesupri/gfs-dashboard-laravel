# Current implementation review

What exists today, read from the source on 2026-12-25 (Phase 6E.3A). Nothing was run against production. The Flutter app was read, not built or run.

## Server: `routes/api.php` (Laravel)

| Area | As built |
|---|---|
| Routes | `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/auth/me`, `GET /api/warehouses`, `GET /api/items`, `GET /api/items/{id}`, stock counts: list, create, show, delete, submit, add line, update line, remove line |
| Authentication | Custom bearer token (`StaffApiAuth`): the active staff row whose `api_token` equals the token. Not Sanctum |
| Token | `Str::random(64)`, stored in plain text in `staff_users.api_token` (meant to be). No expiry, one token per account, no administrator revocation |
| Permissions | None on any route until Phase 6E.3A. Stock counts are scoped to their creator only |
| Data | Warehouses and items read from Quinos (`reports_mysql`, read-only). Stock counts and lines written to the portal database |
| Audit | None for API sign-in or API stock count changes |
| Rate limits | Login only |

### Defects (not fixed, on purpose)

| ID | Defect | Effect |
|---|---|---|
| **D1** | The login's token is never saved: `api_token` is not in `StaffUser::$fillable`, so `update(['api_token' => ...])` is silently ignored. | A fresh login cannot reach any protected route. The API does not work as written. |
| **D2** | No permission check: any active account with a stored token could list, create, change, submit and delete its own counts and read every warehouse and item. | Hidden today only by D1. A token written by some other means would have worked. |
| D3 | `api_token` was visible when a staff record was serialised. | Fixed in Phase 6E.3 (`$hidden`). |

Fixing D1 on its own would make D2 reachable. Neither is fixed.

### Containment (Phase 6E.3A)

- `config/mobile_api.php`: `enabled` comes from `MOBILE_API_ENABLED` and defaults to **false**.
- `MobileApiGate`: when switched off, every `/api` route returns `404 {"message":"Not found."}`. It is placed ahead of the rate limiters in the middleware priority list, so requests to the closed API do not count against the web sign-in limits of a shared address.
- `MobileApiPermission`: when switched on, the warehouse, item and stock count routes need `stock.counts.index`. Login, logout and `me` do not.
- Tests: `tests/Feature/MobileApiContainmentTest.php`.

## Client: `../gfs_mobile` (Flutter, `version: 1.0.0+1`)

Consumers found: `lib/services/stock_count_service.dart` and `lib/screens/dashboard/dashboard_screen.dart`. No other client was found in the workspace. Sibling projects were searched by file name only; `.env`, secret and credential files were not opened. That an older build or a script is still in use **cannot be ruled out from here**. Only the owner can confirm it.

### Contract mismatches (independent of D1)

| The app expects | The server does | Result |
|---|---|---|
| Login JSON with `success: true` and `user` | `{token, staff_user}`, no `success` | The app reports "Login failed" |
| `GET /auth/me` returns `permissions` | Returns `id`, `name`, `title` | Empty permission list in the app |
| `PUT /stock-counts/{id}` to edit notes, date or type | No such route (405) | Editing fails |
| `POST /stock-counts/{id}/lines` with a batch `{lines: [...]}` | Accepts one line (`item_id`, `item_name`, `item_uom`, `qty_entered`, `uom_entered`) | Line upload fails validation (422) |
| Sends `device_name`, `platform` at login | Ignored | No device record |
| Token in `FlutterSecureStorage`, user in `SharedPreferences` | Not applicable | Appropriate on the device |

**Conclusion:** there is no working installed base. The future design does not have to stay compatible with this API or this app build.

## Web stock counts (unchanged)

`/stock/counts` (list, show, approve, reject) uses the staff session, `route.permission` and the portal database. It does not call the API. Local data (read-only count, 2026-12-25): 4 stock counts (1 draft, 2 submitted, 1 approved) and 5 lines, all kept.
