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
