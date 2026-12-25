# Stock opname (mobile stock counting): postponed feature

**Status:** postponed. Not part of Kitchen Operations or the current GFS Portal work. Nothing here is approved for building.

**Recorded:** Phase 6E.3A, 2026-12-25 (development only).

## Why this folder exists

The portal has an unfinished stock count API (`routes/api.php`) that was built for a Flutter app (`../gfs_mobile`). Neither works today:

- the API's login returns a token it never saves (D1);
- the API checks no permission (D2);
- the Flutter app expects a different contract.

The business decision (Phase 6E.3A) is:

1. **Contain now.** The API is switched off by default (`config/mobile_api.php`, `MOBILE_API_ENABLED`, default false). Every `/api` route answers 404 before any token lookup, rate limiter or database query. If someone switches it on, its data routes still need the web permission `stock.counts.index`.
2. **Do not repair the old API.** D1 and D2 stay as they are. Fixing D1 alone would open D2.
3. **Plan properly later.** Stock opname will be designed as its own project, with the requirements in this folder as the starting point.

The web Stock Counts pages (Stock, Stock Counts: list, detail, approve, reject) do not use the API and are unchanged.

## Files

| File | What it holds |
|---|---|
| [current-implementation-review.md](current-implementation-review.md) | The API and the Flutter app as they are, with D1, D2 and every contract mismatch found |
| [future-requirements.md](future-requirements.md) | What the business wants from stock opname, at headline level |
| [security-and-api-backlog.md](security-and-api-backlog.md) | Security and API work the future project must include, and the conditions for switching anything on |

Related audit documents: `docs/portal-quality-audit/22-stock-api-security-review.md` (Phase 6E.3 review) and `docs/portal-quality-audit/27-stock-mobile-api-architecture.md` (Phase 6E.3A containment).

## Rules until the project starts

- Keep `MOBILE_API_ENABLED` unset or false on every server.
- Do not make `api_token` fillable, and do not otherwise "fix" D1 on its own.
- Do not delete the API code, the Flutter project or any stock count data. They are the reference for the future design.
- Do not invalidate or change any existing token. None was found locally (0 non-null `api_token` rows in the local database, 2026-12-25). Production was not checked.
- Kitchen Operations and the existing portal remain the priority.
