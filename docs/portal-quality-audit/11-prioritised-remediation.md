# 11. Prioritised remediation

This register merges the findings of documents 02 to 10.

- One defect found by several checks appears once here, with every source ID.
- Items are grouped by the **shared component** that causes them, because one fix there clears many pages.
- **Phase 6E (audit):** nothing was applied.
- **Phase 6E.1 (2026-12-25):** RM-01 to RM-04 were applied, uncommitted and awaiting review. See "Phase 6E.1 acceptance matrix" below and `13`.
- **Phase 6E.2 (2026-12-25):** RM-07, RM-08, RM-10, RM-11, RM-12 and RM-15 were applied, and `DESIGN.md` was adopted (D-G). All uncommitted and awaiting review. See "Phase 6E.2 acceptance matrix" below and `16` to `18`.
- Every other item is untouched. Approve item numbers to start one.

**Priority scale:**

- **P0:** stop-ship. None found.
- **P1:** fix before Phase 7 starts or before the next deploy.
- **P2:** next iteration.
- **P3:** planned.
- **P4:** nice to have.

**Effort:** XS < 1 h, S < ½ day, M 1–2 days.

## Step 0: decisions only you can make (no code)

| # | Decision | Context | Recommendation |
|---|---|---|---|
| D-A | **(Decided in 6E.1: keep the 3D design, integrate it as Blade; see `14`.)** **Untracked static error pages** (`resources/views/errors/*.html`, `assets/`): adopt or remove? | ERR-01. Laravel already serves them for 400, 401, 405, 429, 502 and 30+ other codes; they are Indonesian, visitor-site branded, with broken assets and an external link | Remove them from `resources/views/errors` (keep a copy elsewhere if wanted). Add three Blade pages (401, 405, 429). |
| D-B | **(Decided in 6E.1: keep, restrained, no new glass surfaces.)** Glass on header, cards, tabs and scrims (R-10) | AS-06; the brand's "Natural Frost" | Keep it, and record the override |
| D-C | **(Decided in 6E.1: the light Farmstead 3D page for every status code. `layouts/error` restyle remains RM-17.)** Error-page style: keep the dark animated layout, or rebuild on the calm 503 pattern? | AS-10, ERR-04, ERR-05 | Rebuild, keep the mascot |
| D-D | **(Decided in 6E.1, not applied: 24 px semibold desktop, 20 px phone; see `proposed-DESIGN.md`.)** One page-title scale (26 px bold or 18 px semibold) | AS-13 | One scale for portal and kitchen |
| D-E | **(Decided in 6E.1, not applied: 12 px minimum, 11 px badges only.)** Minimum text size | AS-14, A11Y-08 | 11 px for badges only, 12 px elsewhere |
| D-F | **(Decided in 6E.1: English portal. Error pages done; `layouts/app` and `layouts/error` are RM-10.)** Page language (`lang`, header date locale) | A11Y-01 | English (`lang="en"`, English date) unless Indonesian copy is planned |
| D-G | Approve `proposed-DESIGN.md` as the project's `DESIGN.md` | `03` | Approve after D-B to D-F are settled |
| D-H | Still-open P8 decisions: customer names on Monitor and Expo, the direct-payment category list, who gets `kitchen.investigation.raw` | `08` | Unchanged from P8 |

**Also verify on the server before any fix:** FUNC-06 (the `noSalesController` case), with the command given in `02`.

## Register (by shared component)

| RM | Component (shared) | Source findings | Fix | Priority | Effort | Regression risk |
|---|---|---|---|---|---|---|
| **RM-01** (done 6E.1) | **Expo coordination** (`Expo/Coordination.php:388`) | KUX-01 | Add `observation` to the item-level exclusion reasons, with a label. Add a regression scenario to the simulator and a test. No calculation changes: releasable stays 0. | **P1** | XS | Low |
| **RM-02** (done 6E.1) | **Error pages** (`resources/views/errors`) | ERR-01, ERR-07 (with D-A) | Remove or relocate the untracked static set. Add 401, 405 and 429 Blade pages on the error layout. | **P1** | S | Low |
| **RM-03** (done 6E.1) | **Public tickets** (`tickets.store`, `tickets.status`) | SEC-01, SEC-05 | Throttle the store route. Add a honeypot field. Lookup by number plus email. | **P1** | S | Low |
| **RM-04** (done 6E.1) | **Theme tokens** (`theme.css`, `theme-dark.css`) | AS-01, AS-11, A11Y-04 (about 38,000 contrast flags) | `--text-muted` light `#646F60` (5.27:1 on white, 4.62:1 on the background); dark `#9DAA99` (4.8–5.1:1). Remap the missing red and green text shades in dark. | **P1** | XS–S | Low (slightly darker secondary text) |
| RM-05 | Staff and Security settings controllers | SEC-02, SEC-03, SEC-07 | Audit rows for staff and permission changes; last-security-holder and self-deactivation guards; a transaction around the grant update | P2 | S–M | Low |
| RM-06 | Stock count API | SEC-04 | Permission check on the API; hashed, expiring tokens | P2 | M | Medium (mobile client re-login) |
| RM-07 | **Bill investigation view** | KUX-02, KUX-03, KUX-04, PERF-02, AS-19 | Verdict strip at the top; caveats once per section; the direct-payment annotation on items and findings; redirect on a single exact reference; "Find bill" box on Overview and Exception Centre | P2 | M | Low (view only; check string assertions in tests) |
| RM-08 | Monitor board script | KUX-05, KUX-08, A11Y-09, KUX-07 | Three-way workflow note; a plain connection-error message; muted zero tiles | P2 | XS–S | None |
| RM-09 | **Shared form controls, chips and card links** | RESP-01, AS-18, KUX-10 | Phone-only `min-h-11` on inputs, selects and chips; padding on card footer links; 44 px menu button | P2 | M | Low (phones only) |
| RM-10 | **Layouts** (`app`, `error`, login) | A11Y-01, AS-08, ERR-03, A11Y-03, A11Y-07 (with D-F) | `lang`; skip link; navigation panel out of the heading outline | P2 | XS | None |
| RM-11 | Form labels | A11Y-02 | `for`/`id` on login and the public ticket form; `sr-only` labels on search fields | P2 | S | None |
| RM-12 | Contrast on specific components | AS-02, AS-03, AS-04 | Captions on the forest card; `gray-400` labels on sales detail; button fill on the amber dialog | P2 | XS | None |
| RM-13 | 500-page copy | ERR-02, AS-09 | Replace "Our team has been notified". **Resolved by RM-02 in 6E.1:** the new 500 page has no such claim. | P2 | XS | None |
| RM-14 | Server verification | FUNC-06 | Run the check on the server; fix the import case if it fails | P2 | XS | None |
| RM-15 | Header partial (`partials/header.blade.php`) | AS-12, RESP-07, KUX-09 | Add the 12 Kitchen routes to `$routeTitleMap`; fall back to the view `$title` | P3 | XS | None |
| RM-16 | Fonts | AS-07, PERF-04, ERR-06 | Self-host Sora woff2; error pages load only CSS | P3 | S | Low |
| RM-17 | Error layout restyle (with D-C) | AS-10, ERR-04, ERR-05, ERR-08 | Calm brand layout; finite motion; 419 copy | P3 | S | Low |
| RM-18 | Copy pass | AS-05, AS-17, RESP-05, RESP-03 | Remove em dashes from visible strings; plainer Welcome line; whole-word bottom-bar labels; shorter section names | P3 | S | None (check tests asserting exact strings) |
| RM-19 | Typography system (with D-D, D-E) | AS-13, AS-14, A11Y-08 | One page-head component for portal and kitchen; raise 10 px text | P3 | M | Low |
| RM-20 | Date-range validation | FUNC-07 | Message on a reversed or invalid range | P3 | S | Low |
| RM-21 | Printer station validation | SEC-08 | IP or hostname rule | P3 | XS | None |
| RM-22 | Query hygiene | PERF-01, PERF-03 | Batch the report-cache reads; memoise `collector_state` and the per-station permission check | P3 | S | Low |
| RM-23 | nginx gzip for JSON (infrastructure) | PERF-05 | Needs approval (6D item 2) | P3 | S | Low |
| RM-24 | Cards, icons, wide screens, receipt dark view | AS-15, AS-16, RESP-02, RESP-04, RESP-06 | Owner decisions and small polish | P4 | S–M | Low |
| RM-25 | Cleanup | FUNC-08, SEC-06, KUX-06, A11Y-05, A11Y-06 | Dead views and controller; no-effect catalogue entries; route/controller rule alignment; missing `h1`; heading skip | P4 | S | None |

## Suggested sequence

1. **Decisions D-A to D-H**, and the **FUNC-06 server check** (RM-14).
2. **P1 batch:** RM-01 (Expo label), RM-02 (error pages), RM-03 (ticket throttle), RM-04 (tokens).
   - All are small, independent and low-risk.
   - Run the full suite and both simulators after the batch.
   - Repeat the 6E screenshot probe to confirm the contrast count drops.
3. **P2 batch, security and kitchen:** RM-05, RM-06 (coordinate with the mobile app), RM-07, RM-08.
4. **P2 batch, accessibility:** RM-09 to RM-13, then a re-run of the probe at 320–430 px.
5. **P3, then P4**, as time allows. RM-17 to RM-19 should wait for `DESIGN.md` approval (D-G).

**Phase 7 dependency:** the brief keeps Phase 7 closed. If you open it later, RM-01 (the Expo status label) and RM-07 (investigation verdict) are the items that matter for shadow monitoring. Fix them first.

**Not to change, by any item above:**

- business calculations;
- permissions themselves (RM-05 and RM-06 add checks, but only after approval);
- the theme mechanism (no `dark:` variants);
- P1–P8 behaviour;
- release version 1.1.4, which is unchanged by this audit.

## Phase 6E.1 acceptance matrix (2026-12-25)

Every change is applied in the working tree only, **uncommitted and awaiting owner review**. Details are in `13` (all items), `14` (RM-02) and `15` (RM-04). The original findings above are kept unchanged as history.

| Issue | Evidence (6E) | Fix (6E.1) | Regression test | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|---|
| **KUX-01** (RM-01) | 25 live observation lines shown as "Cancelled", struck through, on the masked copy | `'observation'` item reason; strike-through only for real cancellations; "Observation only" label; observation group label | `ExpoCoordinationTest` (+2), `ServiceWorkflowTest` (+1), simulator S59 check (169 → 170) | Mixed order T120: Es Teh "Cancelled", struck → "Observation only"; Sate Ayam and Jus Alpukat stay "Cancelled". Real copy: 25 → 0 mislabelled lines. Screenshots `phase6e1/mixed-order-before` and `-after`. | Faded-but-not-struck is now also used for "no preparation", "observer" and "ignored" lines | Ready for review |
| **ERR-01** (RM-02) | Untracked static pages served for 400, 401, 405, 429, 502 and more: Indonesian, broken assets, external link | One Blade template `gfs-portal` on public assets; static set moved out after a verified backup | `ErrorPagesTest` (10 tests), `MaintenancePageTest` | 49 codes → one branded English page; 0 scripts, 0 external URLs; assets load | nginx 502/504 and Cloudflare 52x untested; error pages always light | Ready for review |
| **ERR-07** (RM-02) | No Blade page for 401, 405, 429 | Covered by `401.blade.php`, `4xx`, `429.blade.php`; `Allow` and `Retry-After` kept | `test_status_headers_are_preserved` | Static or framework page → portal page with headers | – | Ready for review |
| **ERR-02** (RM-13) | "Our team has been notified" (unverifiable) | Replaced in passing by the new 500 copy | `ErrorPagesTest` titles | Claim removed | – | Resolved with RM-02 |
| ERR-04 (part) | Infinite float and glow on status pages | Status pages: one 0.7 s settle, reduced-motion aware | `test_the_stylesheet_is_local_finite_and_respects_reduced_motion` | Infinite → finite | `layouts/error` (ticket pages) still loops: RM-17 | Partly resolved |
| **SEC-01** (RM-03) | 25 submissions in a minute accepted, 50 mails queued | Per-IP, per-email and shared-source limits; honeypot; checked before create and mail | `TicketRateLimitTest` (21 tests) | Flood: 25 accepted / 50 mails → 5 / 10 (25 emails) and 3 / 6 (one email) | LAN users share one source (25 per 10 min, 60 per hour); concurrency relies on atomic cache increments | Ready for review |
| **SEC-05** (RM-03) | Any ticket visible by number alone | Number plus matching email, separate lookup limits, generic failures | `TicketRateLimitTest` lookup tests | Number alone → nothing shown (old links prefill the form) | Earlier e-mailed status links now need the email | Ready for review |
| **AS-01 / A11Y-04** (RM-04) | 38,770 of 137,970 text elements below AA, 37,583 of them on the muted shades | `--text-muted` and the 500 shades re-tuned in both themes | Probe rescan (no unit test pins colours) | Same 405 shots: 38,770 → 967 below AA; muted shades 37,583 → 0 | The remaining 967 are component colours (RM-12), `layouts/error` (RM-17) and probe limits | Ready for review |
| **AS-11** (RM-04) | Dark red and green status text below AA | Reclassified: inline hex in three views, replaced by `--gfs-status-*` tokens | Probe rescan | Dark 2.5–2.96 → 5.46–7.11 | – | Ready for review |

**Checks run for 6E.1:** listed in `13` § Regression (full suite, both simulators, build, browser regression at 14 widths, accessibility rescan).

## Remaining findings after 6E.1

Unchanged unless noted:

- **P2:** RM-05, RM-06, RM-07, RM-08, RM-09, RM-10, RM-11, RM-12 and RM-14.
  - RM-12 is now precisely scoped by `15` §4.
  - RM-13 is resolved.
- **P3:** RM-15 to RM-23.
  - RM-17 now covers only `layouts/error` (the public ticket pages and "report preparing").
  - One new P3 item: the print-view greys (`15` §4).
- **P4:** RM-24 and RM-25.
- **Decisions:** D-A to D-F settled in 6E.1 (see the Step 0 table). D-G (adopt `proposed-DESIGN.md`) and D-H (P8) are still open.

## Proposed Phase 6E.2 scope (not implemented)

This is a proposal for approval. Nothing below has been started.

**1. RM-07, Investigation Summary on the bill page.** This is the item that matters most for managers and for any later Phase 7 shadow monitoring.

- **A summary block at the top** of `kitchen/investigation/bills/{id}`, before every section. For example, for bill 186154: "21 items · 19 kitchen records observed · 2 not observed (expected: accepted direct payment, Gelato) · 0 reprints · paper printing not observable".
  - Then Findings, then the detail sections.
- **Gelato direct-payment context on the bill page.** The existing annotation "Consistent with accepted direct payment" goes beside the affected items and findings.
  - It also appears as a small flag on the Exception Centre row (KUX-03).
  - It stays context only and never resolves a finding.
- **Caveats** stated once per section, with a short per-line marker (KUX-02).
- **An exact reference with one result opens the bill directly.** Add a "Find bill" box on Overview and the Exception Centre (KUX-04).
- **Constraints:**
  - view only;
  - no calculation, evidence-class or finding logic changes;
  - P8 privacy and `kitchen.investigation.raw` unchanged;
  - `InvestigationAccuracyTest` string assertions reviewed;
  - page size measured against 6E (0.4–1.09 MB today).

**2. RM-12, component contrast,** from the list in `15` §4:

- captions on the forest KPI card;
- `gray-400` labels on sales detail;
- the amber dialog button;
- the red Logout label;
- the info and ochre badges;
- the red amount remap.

**3. RM-10 and RM-11, layouts and labels:**

- `lang="en"` in `layouts/app`, `layouts/error` and login, with the header date locale decided together;
- a skip link;
- `for`/`id` on the login and public ticket forms;
- `sr-only` labels on search fields.

**4. RM-08, Monitor board copy:** a plain connection-error message instead of the raw JavaScript text (A11Y-09), and muted zero tiles.

**Kept for separate approval:**

- **RM-05 and RM-06** (staff and security audit rows, stock count API). These are security changes; RM-06 needs coordination with the mobile app.
- **RM-09** (phone touch targets, wide visual change).
- **RM-17** (`layouts/error` restyle) and **RM-19** (typography), after `proposed-DESIGN.md` is adopted (D-G).

**Still pending, outside 6E.2:**

- the Linux class-name check (FUNC-06, RM-14), on an approved isolated Linux checkout or the server;
- the nginx `error_page` for upstream 502/504 (infrastructure approval).

## Phase 6E.2 acceptance matrix (2026-12-25)

The proposal above was approved with changes (see `16` Part A) and is applied in the working tree. Everything is **uncommitted and awaiting owner review**. The proposal text above is kept unchanged as history.

| Item | Fix (6E.2) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| **D-G** | `DESIGN.md` adopted at the repository root with the 14 clarifications; `proposed-DESIGN.md` kept, with a pointer | Document review | Proposal → adopted design | RM-19 typography is still a target, not applied | Ready for review |
| **RM-07** (KUX-02, KUX-03, KUX-04, PERF-02) | Investigation Summary first on the bill page, in four states; Gelato direct-payment context on items, findings and Exception Centre rows; "Find a bill" on Overview and the Exception Centre | `InvestigationSummaryTest` (22), `InvestigationSummaryPageTest` (13); the six bills reconciled (`17` §5) | No stated conclusion → state and headline in the first screen. Find bill from Overview: 3 actions → 1. Server time unchanged; HTML 12–15 % smaller | Depends on the integrity check having run; paper is never observable | Ready for review |
| **RM-08** (KUX-05, KUX-07, KUX-08, A11Y-09) | Station mode label, six distinct connection situations, muted zero tiles; orders kept on a temporary failure, cleared on sign-out or access removal | `rm08/monitor-states.mjs`: 18 of 18 checks | Raw messages → plain causes with the next retry time | Mocked responses; no real network loss on a wall screen | Ready for review |
| **RM-10** (A11Y-01, A11Y-03, AS-08) | `lang="en"`, English header clock (WIB kept), skip link, one header landmark, `h1` on Change Password | `NavigationTest`, `InvestigationSummaryPageTest`, probe | `lang="id"` → `en`; 0 → 1 skip link on every shell page; 2 → 1 banners | Print views keep `lang="id"` (print pass) | Ready for review |
| **RM-11** (A11Y-02) | `for`/`id` on every form field reviewed; `sr-only` search labels; focus to the first invalid field after a refused login or ticket submission; visible focus rings restored | `FormAccessibilityTest` (2), probe `unlabeled` | 147 unlabeled fields in the 627 shots → 0 | No real screen reader used | Ready for review |
| **RM-12** (AS-02, AS-03, AS-04) | Every `15` §4 component case, plus dark pagination, the Welcome card, the login card and ochre amounts found during 6E.2 | Probe rescan, pixel measurement for image cases (`18`) | Same 405 shots: 967 → 227 below AA; all 627 shots: 1,142 → 392, with 0 left in the RM-12 scope (284 are RM-17 and print, 108 are image cases measured as passing) | `layouts/error` (RM-17) and print views remain | Ready for review |
| **RM-15** (AS-12, RESP-07, KUX-09) | Header and tab title fall back to `$title`, then the page's own heading; no second map | `test_a_page_without_a_route_title_takes_its_own_heading_in_the_header_and_the_tab` | 19 rendered Kitchen pages showing "Dashboard" → 0 | – | Ready for review |
| Part K (security check, no change) | Recorded only: K-1 ticket-number race, K-2 session kept at sign-in, K-3 no 403 allow-list, K-4 proxy dependency | Isolated probes (`16` Part K) | – | Fixes need approval | Owner decision |

**Remaining after 6E.2:**

- **P2:** RM-05, RM-06, RM-09, RM-14, and the K-1 to K-3 fixes (on approval).
- **P3:** RM-16, RM-17, RM-19 to RM-23, and the print-view greys.
- **P4:** RM-24 and RM-25.
- **Decisions:** D-H (P8) is still open.

## Phase 6E.3 acceptance matrix (2026-12-25)

K-1 to K-4, RM-05 and RM-06 were approved as Phase 6E.3 and are applied in the working tree. Everything is **uncommitted and awaiting owner review**. Details are in `19` (summary, K-3, tests, performance, verification status) and `20` to `23`. The rows above are kept unchanged as history.

| Item | Fix (6E.3) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| **K-1** ticket numbers | `Ticket::createWithNumber()`: one transaction per try, retry on a unique clash or a lock conflict (40 tries), highest numeric tail plus one; per-form key saves a repeated form once; mail only after the ticket is saved | `TicketNumberingTest` (20); SQLite process harness (`20` §4) | Simultaneous submissions: possible duplicate number and 500 after mail → 0 duplicates in every run; 25 copies of one form → 1 ticket, 2 mails. Past 9,999 a month: always a taken number → next free number | **SQLite only.** MariaDB procedure prepared, not run (`20` §6) | Ready for review (MariaDB pending) |
| **K-2** shared computers | New session and token at sign-in; session cleared for an inactive or missing account; public ticket views 15 minutes, 10 at most, Forget button; `no-store` on ticket and helpdesk pages | `TicketSessionSafetyTest` (14); screenshots (`19` §4) | Session id kept at sign-in → replaced; ticket visible for the whole session → 15 minutes or until forgotten | Staff pages still cacheable after sign-out (D-K2-2) | Ready for review |
| **K-3** 403 reasons | `ForbiddenReason` allow-list of 8 sentences for the page and JSON | `ForbiddenReasonTest` (7, including a scan of every 403 text in `app/`), `ErrorPagesTest` (1 changed) | Any message of 160 characters or fewer shown → only approved sentences; 10 of 10 existing texts approved | A new 403 text must be added to the list | Ready for review |
| **K-4** proxy identity | No code change; fixtures and a server checklist | `ClientIdentityTest` (9) | Behaviour unpinned → pinned for LAN, tunnel, spoofed headers, unmarked proxy | **Server unverified** (`23` §5); `TRUSTED_PROXIES=*` not refused (owner decision) | Ready for review (server pending) |
| **RM-05** (SEC-02, SEC-03, SEC-07) | `StaffAdministration`: transactions with locks on the security holders, last-administrator and self-lockout refusals, audit rows with masked name and email | `StaffPermissionSafeguardsTest` (15); SQLite admin-race harness (`21` §6) | No audit, no guard, unguarded delete and re-insert → audited, guarded, atomic; at least 1 active security administrator in every race run | **SQLite only** for the races; D-RM05-1 to 3 open | Ready for review (MariaDB pending) |
| **RM-06** (SEC-04) | `api_token` hidden from serialisation (non-breaking). Design, rollout and compatibility written (`22`) | Full suite; `LoginSecurityTest` API tests unchanged | – | **D1** (token not stored at API login) and **D2** (no permission check on the API) confirmed, **not fixed**: separate approval (D-RM06-0) | Defects flagged |
| Found during 6E.3 | Staff card username shown as template text (`settings/staff.blade.php`); toast body contrast 3.64:1 → 5.7:1 | Screenshots `19` §2 | Fixed | Amber warning toast 2.72:1, older, not fixed | Ready for review |

**Remaining after 6E.3:**

- **P2:** RM-06 D1 and D2 (on approval), RM-09, RM-14; MariaDB acceptance of K-1 and RM-05; the `23` §5 server checklist.
- **P3:** RM-16, RM-17, RM-19 to RM-23, the print-view greys, and the amber warning toast contrast.
- **P4:** RM-24 and RM-25.
- **Decisions:** D-H (P8); D-K2-1, D-K2-2, D-RM05-1 to 3, D-RM06-0 to 4, and `TRUSTED_PROXIES=*` (`19` §8).

## Phase 6E.3A acceptance matrix (2026-12-25)

D-RM05-1 to D-RM05-3 were approved, Part E was limited to containment by the business clarification, and the rest of the 6E.3A brief was applied in the working tree. Everything is **uncommitted and awaiting owner review**. Details are in `24` (summary, tests, verification, decisions) and `25` to `28`. The rows above are kept unchanged as history.

| Item | Fix (6E.3A) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| **Part A** shared workstation | `no-store, private` on every `staff.auth` response; read-only `/session/status`; session guard on every signed-in page (back-forward restore, tab visible, sign-in or sign-out in another tab, every 60 s) reloads with GET | `SharedWorkstationPrivacyTest` (20); browser acceptance 45 of 45 (`25`) | Back after sign-out could show a stored page → server asked again, sign-in page shown; open tabs closed on account switch at once, on revocation, deactivation or expiry within 60 s | Edge only; up to 60 s for revocation on an open tab; screenshots, prints and downloads out of scope | Ready for review |
| **D-RM05-1** last staff administrator | `settings.staff` protected like `settings.security`, both locked and checked independently; roles may be held by different people; no exempt account | `StaffPermissionSafeguardsTest` (+6); SQLite harness rounds a3 to a5 (`28`) | Staff Settings could lose its last holder → refused with a reason, audited | MariaDB not run | Ready for review (MariaDB pending) |
| **D-RM05-2** password change audit | `staff.password_changed` (by self) in the same transaction as the hash; resets marked by administrator | `StaffPermissionSafeguardsTest` (+4) | Not audited → audited, no secret recorded | Other sessions stay signed in (D-6E3A-4) | Ready for review |
| **D-RM05-3** audit history | Settings, Audit History: read-only, 7 filters plus search, 50 per page, safe values only, `settings.security` | `AuditHistoryTest` (16); screenshots 390 and 1440, light and dark | No viewer → viewer; email and token masking; search cannot confirm a hidden email | No index on `created_at` (D-6E3A-2) | Ready for review |
| **Part E** (RM-06) API containment | Mobile API off by default (404 before token, limiter or query); permission floor when on; D1 and D2 not fixed; `docs/future-features/stock-opname/` | `MobileApiContainmentTest` (8) | Open, broken API → closed; switching on cannot restore unrestricted access | No consumer found; an older client cannot be ruled out (D-6E3A-9) | Ready for review |
| **Part F** (K-4) proxy safety | `portal:proxy-check`: OK, WARN or FAIL per setting, read-only, never at start-up; `*` reported as FAIL | `ProxyConfigurationCheckTest` (22) | No check → report; local run WARN (`file` cache) | Production values unknown | Ready for review (server run pending) |
| **Part G** MariaDB preparation | Harness for K-1 and RM-05, fail-closed, sabotage self-test; administrator SQL with minimum privileges | SQLite self-test 11 of 11 rounds, 62 of 62; fail-closed 4 of 4 (`28`) | – | **SQLite only**; database and account not created | Owner decision (D-6E3A-8) |
| **Part H** amber warning toast | Semantic ink `--gfs-on-warning` on the same amber; every toast inherits its ink; 44 px close buttons; long words wrap | Screenshots, probe | 2.72:1 → 5.48:1; close 20 × 20 → 44 × 44 px | – | Ready for review |
| Found during 6E.3A | Closed API counted against the shared login limiter; audit search could confirm hidden emails; 38 px filter fields; a slow check could keep a page hidden; the sidebar hid Audit History from its holders | Tests in the rows above; `NavigationTest` (+1); browser click-through 15 of 15 | Fixed | – | Ready for review |

**Remaining after 6E.3A:**

- **P2:** MariaDB acceptance of K-1 and RM-05 (`28`, on approval); the `23` §5 server checklist with `portal:proxy-check`; RM-09, RM-14.
- **P3:** RM-16, RM-17, RM-19 to RM-23, the print-view greys, and the pre-existing items in `24` §4.
- **P4:** RM-24 and RM-25.
- **Decisions:** D-6E3A-1 to D-6E3A-10 (`24` §5); D-H (P8); D-K2-1, D-K2-2.

## Phase 6E.3B acceptance matrix (2026-12-25)

D-6E3A-1 to D-6E3A-10 were decided by the owner and recorded in `29` §1; the 6E.3B brief was applied in the working tree. Everything is **uncommitted and awaiting owner review**. Details are in `29` (summary, decisions, regression) and `30` to `32`; `28` §6 for the harness. The rows above are kept unchanged as history.

| Item | Fix (6E.3B) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| **D-6E3A-4** sessions after a password change | Credential fingerprint in the session (Laravel's `AuthenticateSession` design, no migration); refused on mismatch, deactivation, deletion; no return after reactivation | `PasswordSessionInvalidationTest` (17); browser 32 of 32 (two browsers, phone, tablet, tabs, Back and Forward, reset, deactivation, reactivation) | Other sessions stayed signed in → signed out on their next request | Everyone signed out once at release (D-6E3B-6); API tokens not revoked, API off (D-6E3B-7) | Ready for review |
| **Part C** polling and expiry | Pass Collection and Runner polls no longer write page-visit rows; authentication runs before every rate limiter | `SessionExpiryAndPollingTest` (8); browser with a 1-minute lifetime, populated screens 15 of 15 | Signed-out polls got 429 → 302 to sign-in, no counter used | Kitchen polls keep a session alive (by design; D-6E3B-1); address-keyed plain limits (D-6E3B-2) | Owner decision |
| **D-6E3A-10** notifications | One policy module: 4 / 6 / 10 s, errors until closed; pause on hover and focus; no duplicates; 3 shown (1 below 1024 px), the rest counted; Close all; 44 px; reduced motion; Monitor notices on the same policy | Node 10 tests; `NotificationPolicyTest` (4); browser 123 of 123 (3 widths, 2 themes) | Fixed 5 s for all → per type; errors persistent | Waiting line can cover part of a form field on narrow screens (D-6E3B-8) | Ready for review |
| **Part E** audit benchmark | None (recommendation only) | 1k to 500k rows, 6 index variants (`31`) | – | SQLite only; index choice after MariaDB (D-6E3B-4) | Owner decision |
| **Part F** cache and limits | None (recommendation only) | 8 workers, 3 store set-ups (`32`) | – | File store loses limiter increments; server store unknown (D-6E3B-3) | Owner decision |
| **Part G** MariaDB harness | 7 rounds added, 3 fail-closed probes; limiter isolation defect fixed | SQLite self-test and fail-closed (`28` §6) | 11 → 18 rounds | **SQLite only**; not run on MariaDB | Owner decision (D-6E3A-8) |
| **Part H** API containment | Warning in `config/mobile_api.php`; new test | `MobileApiContainmentTest` (9) | – | – | Ready for review |

**Remaining after 6E.3B:**

- **P2:** MariaDB acceptance of K-1, RM-05 and the 6E.3B rounds (`28`, on approval); the `23` §5 server checklist with `portal:proxy-check`; RM-09, RM-14.
- **P3:** RM-16, RM-17, RM-19 to RM-23, the print-view greys, and the pre-existing items in `24` §4.
- **P4:** RM-24 and RM-25.
- **Decisions:** D-6E3B-1 to D-6E3B-9 (`29` §8); D-H (P8); D-K2-1, D-K2-2.

## Phase 6E.3C acceptance matrix (2026-12-25)

6E.3 to 6E.3B were committed as `4fd8847`. The 6E.3C brief was applied in the working tree. Everything is **uncommitted and awaiting owner review**. Details are in `36` (summary, verification, decisions) and `33` to `35`; `28` holds the MariaDB plan and requirements.

| Item | Fix (6E.3C) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| D-6E3B-1 polling kept sessions alive | Idle rule on genuine activity; passive routes and header; activity heartbeat | 11 tests; browser 17/17 | A background Kitchen tab kept every tab signed in → signed out 120 min after the last real use | Untouched Kitchen displays now sign out (D-6E3C-1); display accounts designed only (D-6E3C-2) | Owner decision |
| Kitchen action after expiry | 401 JSON; handlers show "nothing was saved" | `SessionPolicyProgressTest` | Looked successful → refused, state unchanged | – | Ready for review |
| D-6E3B-2 address-keyed plain limits | `StaffThrottle` per staff member and route | `RateLimiterPolicyTest` | One counter per LAN address → one per person and route | – | Ready for review |
| Limits under concurrency | `AtomicThrottle`; `LoginThrottle::reserve` | Parallel HTTP (`35`); harness `c2` to `c4` | 15 of 10, 64 of 60, all guesses → exact | Exact only on an atomic store (database or Redis) | Ready for review |
| D-6E3B-3 limiter store | `limiter` store prepared; prune command; proxy-check row | Tests; scratch measurements | – | Not active: `.env` (D-6E3C-5) | Owner decision |
| D-6E3B-5 duplicate ticket after 120 s | Durable submission key, `notified_at` claim | 14 tests; harness `t7`, `t8` | Late resend saved a second ticket → never; mails once | Migration not applied (D-6E3C-4) | Owner decision |
| D-6E3B-8 notifications over form fields | Reserved space below 1024 px; column alignment; no clipping | Node 14, PHP 5, browser 90/90 | 33 to 45% of the first field covered → 0 | Monitor notices not changed | Ready for review |
| MariaDB acceptance | 9 rounds added; limiter suite `l1` to `l8`; `ExactRateLimiter` after run 1 found lost counts | MariaDB run 2 PASS: 27 rounds, 171 expectations; limiter 35 (`37`) | 18 → 27 rounds; run 1 FAIL → run 2 PASS | – | Ready for review |

**Remaining after 6E.3C:**

- **Security blockers (`37` §12):** the production limiter store (D-6E3C-5); the submission-key migration (D-6E3C-4); the `23` §5 server checklist with `portal:proxy-check`; token revocation before any mobile API is enabled.
- **P2:** RM-09, RM-14.
- **P3:** RM-16, RM-17, RM-19 to RM-23, the print-view greys, and the pre-existing items in `24` §4.
- **P4:** RM-24 and RM-25.
- **Decisions:** D-6E3C-1 to D-6E3C-5 (`36` §8); D-6E3B-4 and D-6E3B-6 (`29` §8; D-6E3B-7 is now a recorded requirement, D-6E3B-9 continues as D-6E3C-3); D-H (P8); D-K2-1, D-K2-2.

## Phase 6E.4 acceptance matrix (2026-12-25)

6E.3C and its MariaDB fix were committed as `fcf3ecc` and `b3b5d7c`; MariaDB run 2 is accepted. The 6E.4 brief (design, typography, accessibility and mobile usability) was applied in the working tree. Everything is **uncommitted and awaiting owner review**. Details are in `38` (summary, verification, decisions) and `39` to `43`. No file in `app/`, `routes/`, `config/`, `database/`, `bootstrap/` or `lang/` changed.

| Item | Fix (6E.4) | Regression evidence | Before → after | Limitations | Acceptance |
|---|---|---|---|---|---|
| Part A connection marker | Editor marker removed from `errors/report-preparing` | `TemplateHygieneTest` (3); source scan | Marker printed on the page → none | The marker is in pushed commit `b3b5d7c` (D-6E4-9) | Ready for review |
| RF-6E4-1 limiter unavailable | Recorded only (`37` §12) | – | – | Generic 500 after about 8 s remains | Later phase |
| **RM-19** typography | DESIGN.md scale: h1 20 / 24 px semibold, secondary 12 px, badges 11 px, Kitchen card sizes (`39`) | 771 shots before and after | Text below 12 px 52.9% → 12.9%; below 11 px 8,060 → 317 elements | Report views that need Quinos data not measured (D-6E4-6); section heading size (D-6E4-1) | Ready for review |
| **RM-09** touch targets | 44 px controls on phones and touch screens; Kitchen actions 44 px everywhere (`40`) | Phone probe; touch probe 15 pages | Phone small targets 3,916 → 1,900; touch: 0 on the Kitchen boards, Recovery, dashboard and sales | Compact exceptions recorded (D-6E4-4); no real device | Ready for review |
| **RM-17** public tickets and error frame | Tokens, 44 px fields, plain copy, error summary; light error frame without loops (`41`) | Ticket tests unchanged in the suite; 54 ticket shots | Contrast flags 219 → 0; phone small targets 87 → 0 | – | Ready for review |
| Print-view greys and print layout | Black print ink; column gap; totals kept on one page; controls never printed (`41`) | Print emulation and PDF on 8 views | Non-black print text: 72 on the thermal views and 59 on the A4 receipt (each orientation) → 0 | Paper not verified; 58 mm portal layouts (D-6E4-3) | Ready for review |
| Contrast | Login card, 503 footer, ticket reply time, thermal preview green, internal ticket header | Probe; computed pairs (`39` §7) | Flagged elements 668 → 129 (all remaining verified false positives, `43` §4) | – | Ready for review |
| Kitchen usability | Type, 44 px actions, readable chips, sr-only captions (`42`) | Kitchen simulator 170 / 0; analytics 57 / 0; visible-text diff | Kitchen boards below 11 px 1,234 → 5; heading skips 30 → 0 | No routing, matching, evidence, timing or permission change | Ready for review |
| Accessibility revalidation | – (`43`) | 29 keyboard records; DOM checks on 771 shots | Focus indicator visible on 191 of 191 stops; page overflow 4 → 0 shots; JS errors 0 → 0 | No screen reader, no real device; no WCAG conformance claim | Ready for review |

**Remaining after 6E.4:**

- **Security blockers (`37` §12):** unchanged from 6E.3C.
- **P2:** RM-14; a real-device pass on one phone and one kitchen tablet (`40` §5).
- **P3:** RM-16, RM-20 to RM-23, the 10 px text in unrendered report views (D-6E4-6), and the pre-existing items in `24` §4.
- **P4:** RM-24 and RM-25.
- **Decisions:** D-6E4-1 to D-6E4-10 (`38` §7); D-6E3C-1 to D-6E3C-5 (`36` §8); D-6E3B-4 and D-6E3B-6; D-H (P8); D-K2-1, D-K2-2.
