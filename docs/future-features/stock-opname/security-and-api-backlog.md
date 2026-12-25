# Security and API backlog

Work the future stock opname project must include. Nothing here is approved or started.

## Must be true before any mobile API is switched on

1. **D1 and D2 are solved together, never D1 alone.** The permission model comes first, then a token that can be stored. In the new API, both are replaced rather than repaired: see items 3 and 4.
2. **Switching off stays safe.** Turning the feature flag off must always return the API to "closed" (404 before authentication), never to an older open state. A rollback must not restore unrestricted access.
3. **Tokens:** hashed at rest, an expiry, one record per device with a name, revocation by an administrator, and revocation when the account is deactivated.
   - **Mandatory (recorded in Phase 6E.3C, doc 33):** every token of an account is revoked when its password changes, by the account itself or by an administrator reset, exactly as web sessions are refused today (session fingerprint, doc 29). The same applies to a permission change that removes API access. A token that survives a password change is a release blocker for any mobile API. Today's contained API does not do this (its single `api_token` is not cleared on a password change); it stays closed by default, and its tokens are not changed here.
4. **Permissions on every data route:** counting, reviewing and approving as separate permissions, plus warehouse assignment. Checked on every request.
5. **Audit:** API sign-in (success and refusal), device registration and revocation, count submission, review, send-back and approval. Same rules as the portal's audit (no password, token or session id is recorded).
6. **Rate limits** on the data routes as well as login, kept separate from the web sign-in limits.
7. **Versioned routes** (`/api/v1`), with the current unversioned routes left closed and then removed by a separate approval.
8. **Quinos read-only**, enforced by the database account the API uses, not only by the code.

## Existing decisions carried over from Phase 6E.3 (doc 22)

| ID | Question | Status |
|---|---|---|
| D-RM06-0 | Fix D1 and D2 together | Replaced: the old API is contained, not fixed |
| D-RM06-1 to 3 | Hashed tokens, expiry, device records for the old API | Moved into items 3 and 7 above for the new API |
| D-RM06-4 | Align the server to the Flutter contract or the app to the server | Not needed: the new API defines the contract and the app follows it |

## Clean-up for later (each needs its own approval)

- Remove the unversioned `/api` routes and `AuthApiController`, `StockCountApiController`, `ItemApiController` and `WarehouseApiController` once the new API exists.
- Drop or migrate `staff_users.api_token` (no non-null values locally on 2026-12-25; production not checked).
- Decide what happens to the current Flutter project (`../gfs_mobile`): reuse its screens or start again. It is kept until then.

## Open question for the owner

- Is any older app build or script still using the old API on any device? The workspace shows none, but that cannot prove there is none. If one exists, it will receive 404 once the containment is deployed (it is local and uncommitted on 2026-12-25).
