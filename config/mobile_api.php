<?php

/*
 * Phase 6E.3A: containment of the unfinished stock count mobile API (routes/api.php, the postponed gfs_mobile app).
 * See docs/future-features/stock-opname/ and docs/portal-quality-audit/27-stock-mobile-api-architecture.md.
 *
 * Off by default: every /api route answers 404 before any token is looked up, so neither the broken login (D1) nor
 * the missing permission check (D2) can be reached. The web Stock Counts pages do not use this API and are unchanged.
 *
 * Turning it on (MOBILE_API_ENABLED=true) is not a fix: the login still stores no token (D1, unchanged on purpose).
 * Even then, the warehouse, item and stock count routes require the web permission stock.counts.index, so switching
 * the API on can never restore the unrestricted access of before (D2). The future API is a separate project.
 *
 * WARNING (Phase 6E.3B, D-6E3A-9): switching the legacy API on is NOT APPROVED. Leave MOBILE_API_ENABLED unset until
 * the authentication defect (D1) and the permission defect (D2) are resolved in the separate, approved project.
 */
return [
    'enabled' => filter_var(env('MOBILE_API_ENABLED', false), FILTER_VALIDATE_BOOL),

    // The minimum permission for the data routes while the legacy API is switched on (containment floor only).
    'minimum_permission' => 'stock.counts.index',
];
