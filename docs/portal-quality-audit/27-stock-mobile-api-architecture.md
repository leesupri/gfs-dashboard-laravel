# 27. Stock and mobile API: containment (Phase 6E.3A, Part E)

**Note on scope.** The brief named this document "stock and mobile API architecture". The business clarification that followed limits Part E to safe containment and says not to produce a full implementation architecture or a detailed mobile plan yet. This document therefore records the containment only. The future direction is in [`docs/future-features/stock-opname/`](../future-features/stock-opname/README.md).

## 1. Dependency check (done before disabling)

| Question | Finding |
|---|---|
| Who calls `/api`? | Only the unfinished Flutter app `../gfs_mobile` (`lib/services/stock_count_service.dart`, `lib/screens/dashboard/dashboard_screen.dart`) and the API helper in `LoginSecurityTest`. Sibling projects searched by file name only; `.env`, secret and credential files not opened. |
| Does the web portal use it? | No. The Stock Counts pages (`StockCountController`, `/stock/counts`) use the staff session and the portal database. No view, script or controller calls `/api`. |
| Does it work today? | No. D1: the login's token is never saved, so a fresh login reaches nothing. The Flutter app also disagrees with the server's contract. |
| Tokens in use? | 0 non-null `api_token` rows in the local database (read-only count). Production not checked. |
| Active dependency? | **None found.** An older app build or script cannot be ruled out from here (owner question D-6E3A-9). |

## 2. Containment applied

| Piece | Behaviour |
|---|---|
| `config/mobile_api.php` | `enabled` from `MOBILE_API_ENABLED`, **default false**. `minimum_permission` = `stock.counts.index` |
| `MobileApiGate` (`mobile.api`, wraps every `/api` route) | Off: `404 {"message":"Not found."}` before any token lookup, rate limiter or query. Placed ahead of the throttle middleware, so the closed API cannot use up the web sign-in limits it shares |
| `MobileApiPermission` (`mobile.api.permission`) | On: warehouses, items and stock counts need `stock.counts.index`, so switching on can never restore the old unrestricted access (D2 floor). Login, logout and `me` are not under it |
| D1 | **Not fixed, on purpose.** `api_token` stays out of `$fillable` and stays hidden |
| Kept | All API code, the Flutter project, every stock count and line, every token value. No migration, no Sanctum, no mobile change |

**Rollback:** remove the gate middleware from `routes/api.php`. Even then the permission floor stays. Setting `MOBILE_API_ENABLED=true` is not a fix: the API still cannot issue a working token.

**Tests:** `MobileApiContainmentTest` (8), listed in [24](24-phase6e3a-security-hardening.md) §2.

## 3. Pointer

Current implementation (with D1, D2 and the Flutter mismatches), headline requirements and the security backlog: [`docs/future-features/stock-opname/`](../future-features/stock-opname/README.md). Earlier review: [22](22-stock-api-security-review.md).
