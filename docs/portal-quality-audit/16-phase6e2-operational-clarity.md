# 16. Phase 6E.2: operational clarity, accessibility and design-system adoption

**What this phase did:**

- adopted `DESIGN.md`;
- added the Investigation Summary, the Gelato direct-payment annotation and "Find bill" (RM-07);
- made the Kitchen Monitor's connection and mode states explicit (RM-08);
- fixed the remaining component contrast cases (RM-12);
- fixed the layout and form accessibility items (RM-10, RM-11) and the header titles (RM-15);
- verified four security questions without changing security code.

- **Date:** 2026-12-25.
- **Branch:** `feature/kitchen-operations`. HEAD is `124e9d5` ("Phase 6E.1"), and every change below is uncommitted.
- **Related documents:**
  - `17-investigation-summary-acceptance.md`: RM-07, direct payment, Find bill, the six-bill reconciliation and the bill-page performance.
  - `18-accessibility-revalidation.md`: RM-10, RM-11, RM-12, RM-15, the 627-shot rescan and the doc 15 reconciliation.
  - `DESIGN.md` (repository root): the adopted design system.

**Restrictions honoured:**

- Development and isolated test databases only. No production access, no Quinos connection, no writes to a populated database, no database reset, no migration on any real database, no `.env` change.
- No permission change, no credential-file access, no package installed, no real mail, no printing, no scheduler, no production collector.
- No business calculation and no P1–P8 evidence rule changed. Release version unchanged.
- Nothing committed, pushed or deployed. The user's Vite dev server and `public/hot` were not touched.
- Phase 6E.3 and Phase 7 were not started.

## Part A: acceptance and pre-flight

**The owner's 6E.1 decisions are recorded as accepted:**

1. Strike-through only for genuine cancellations.
2. Existing ticket status links need the matching email.
3. Shared LAN rate limits, provisionally.
4. Keep the branded 3D error pages.
5. Keep the dedicated 503 page.
6. Never restore automatic 504 reloads.
7. Keep the shared colour corrections.

**Git state at the start:**

- HEAD `124e9d5` "Phase 6E.1" with a clean working tree.
- `08e5509` "Phase 6D reliability" already contains the P8 work: `DirectPaymentPattern`, `QuinosText`, `EmployeePrivacyTest`, `QuinosTextTest`, `docs/kitchen-operations/phase6d-privacy-p8.md`, and the related controller and investigation changes.
- The note in `12` that P8 was "uncommitted" was true when written. It was overtaken by the user's commit, so there is no conflict between the documents and the tree. Those P8 files exist, and their tests pass in the full suite (Part L).
- Nothing was reset, reverted, stashed, discarded or overwritten.

## Part B: DESIGN.md adopted

- `DESIGN.md` is at the repository root.
- `docs/portal-quality-audit/proposed-DESIGN.md` is kept as the historical proposal. One line at its top points to the adopted file.
- **Clarifications added**, as the brief listed them:
  - accessibility requirements are design requirements, not a claim of compliance;
  - 503 is an exception to the shared 3D template;
  - errors produced by nginx or Cloudflare before Laravel answers are outside the error-page guarantee;
  - typography sizes are recorded as measured (from the 627-shot probe);
  - standalone error pages follow the operating system's reduced-motion setting only; the portal's "Smooth animations" switch cannot reach them (recorded limitation);
  - customer names appear only where already authorised and operationally required;
  - the P8 employee-name protection is preserved;
  - Gelato category 41 is the only accepted direct-payment category;
  - raw evidence stays restricted to `kitchen.investigation.raw`;
  - no new glass surfaces;
  - the dense Kitchen card is a documented variant;
  - secondary text is 12 px minimum, and badges are 11 px minimum, preferably 12 px;
  - important operational information never uses decorative or very small type.
- **Not implemented:** the typography migration (RM-19). `DESIGN.md` marks the scale as a target and records today's measured sizes.

## Part C to F: RM-07

The full write-up is in `17`. In short:

- the bill page opens with a summary in one of four states;
- the Gelato direct-payment annotation appears in five places and never changes a finding;
- "Find bill" opens an exact single match in one submission;
- all six bills reconcile as required.

## Part G: RM-08, Kitchen Monitor clarity

**Files:** `resources/js/pages/kitchen-monitor.js`, `resources/views/kitchen/monitor/_board.blade.php`.

| Situation | Before (6E.1) | After (6E.2) |
|---|---|---|
| Station mode | Not stated on the board (KUX-05) | The status strip reads "Mode: Observation only", "Acknowledgement only" or "Preparation tracking", with a one-line explanation for screen readers |
| Network loss | "Connection problem." followed by the browser's raw error text (for example "Failed to fetch", A11Y-09) | "Screen connection lost. This screen cannot reach the portal." A retry countdown, and a 44 px "Retry now" button (was a small button). The cards stay on screen. |
| Timeout | "The portal did not answer within 10 s." | "The portal did not answer within 10 seconds." (wording only) |
| Server error | "The portal answered 500." | "The portal could not prepare the orders (error 500)." The cards stay on screen. |
| Session expired (401, 419 or a redirect to sign-in) | A plain message, but **the cards stayed on screen** under a generic "Connection problem" banner | "Session expired." "Your session has ended. Sign in again to continue monitoring. The orders are hidden until you do." A Sign in link. **The cards and station list are cleared.** |
| Access removed (403) | "Access to this station was removed.", but **the cards stayed on screen** | "Access denied." "This account no longer has access to this station. The orders are hidden." **Cleared.** |
| Collector unavailable | A red "Kitchen data is not current" banner (kept), but the empty state still said "No orders need action." | The banner stays. The empty state says "No orders shown: kitchen data is not current." It is not treated as a screen failure. |
| No monitoring coverage | Not distinguished: an empty board read "No orders need action." | "Monitoring coverage interrupted." "… an empty board does not mean nothing was sent." |
| No active orders | "No orders need action." in every mode | Wording by mode (for example, observation: "Orders appear here when Quinos sends them; none needs action.") |
| Zero tiles | Same weight as non-zero | Muted: normal weight, `--text-muted` |
| Connection label | Live, Not current, Offline | Live, Connecting, Reconnecting, Not current, Signed out, No access |

**Unchanged:**

- the 5 s polling interval and the 10 s / 20 s back-off;
- the rate limits, paging, version checks and every workflow calculation.

**Evidence:** `rm08/monitor-states.mjs` drives the real script with mocked responses. All 18 checks pass, including "polling interval kept (5 s)", "network loss: cards stay visible", "access removed: cards and stations cleared" and "session expired (419): cleared".

## Part H to J: contrast, accessibility, titles

The full write-up is in `18`. In short:

- **RM-12:** every case in `15` §4 is resolved or reclassified with evidence.
  - Two new defects were found and fixed: dark pagination links at 1.87:1, and focus rings removed on the public ticket form.
  - The manual review measured the image and gradient cases from the rendered pixels. Two failed and were fixed:
    - the Welcome greeting card captions (2.57:1 and 4.2:1);
    - every line on the login card over the photo (1.4–2.2:1). The card tint is now dark forest at 72 %, so the photo still shows through the blur.
  - The rescan found ochre amounts (`text-amber-600`, about 3.1:1) on Summary Sales. The same class was used as a text colour on 11 other views, so it was replaced there too. Icons are unchanged.
  - The doc 15 count is reconciled: 1,142 = 1,127 + 2 under-counted + 13 not listed.
- **RM-10 / RM-11:**
  - `lang="en"`;
  - an English header clock (WIB kept);
  - a skip link;
  - one header landmark (the shell wrapper and the navigation dialog's head are now `div`s);
  - an `h1` on Change Password (its title was an `h2`);
  - labelled fields on login, tickets, staff, security, stock, Email Reports, Cost Alert and Printer settings;
  - focus moves to the first invalid field after a refused login or ticket submission.
- **RM-15:**
  - the header and the tab title fall back to the controller's `$title`, then to the page's own heading;
  - every Kitchen page now has a title;
  - "Find bill" keeps Order Investigation active in the sidebar.

## Part K: security verification (no RM-05 or RM-06 work)

Each item was checked by source inspection and isolated tests only: in-memory fixtures, and disposable SQLite files in the session scratchpad. Defects are recorded here. **None is fixed**: each needs approval.

| # | Question | Method | Finding |
|---|---|---|---|
| K-1 | Ticket throttle under concurrent submissions | 6 runs of 6–30 parallel PHP processes posting through the real HTTP kernel, against a disposable SQLite database and database cache store, with a start barrier | **The limits held.** 8 parallel submissions for one email: exactly 3 accepted (limit 3). 12 parallel from one visitor: 4 saved (limit 5), none over. **Defect K-1 (confirmed):** `Ticket::generateNumber()` reads the highest number and adds one, so two visitors submitting at the same moment can get the same number. The second insert fails on the unique index: the visitor sees a 500, the ticket is not saved, and their throttle slot is used. Seen with 6 distinct visitors in parallel: 5 saved, 1 failed. **Proposed fix (needs approval):** retry the insert on a unique-number collision, or derive the number from the inserted row id. |
| K-1b | Same, representativeness | Source: Laravel `DatabaseStore::increment` uses a transaction with `SELECT … FOR UPDATE` | On MySQL/InnoDB the counter increments are atomic. SQLite produced extra "database is locked" errors under 30 parallel writers. That is a property of SQLite, not of the portal, and the shared-LAN run (30 parallel) is not representative for that reason. The production cache store is assumed to be `database` (the config default); `.env` was not read. |
| K-2 | Public ticket session after logout and account switching | A scratch HTTP test: submit a ticket, then sign in and out as two staff accounts on the same session | **Logout is safe:** it invalidates the session, and the ticket details are no longer shown. **Defect K-2 (confirmed, low):** signing in does not clear the session. A staff member who signs in on a browser where a visitor just submitted a ticket can open that ticket's details. So can a second staff member who signs in over the first without logging out. The session keeps `tickets.viewable` until logout. **Proposed fix (needs approval):** invalidate the session (or forget `tickets.viewable`) before setting `staff_user_id` at sign-in. |
| K-3 | The 403 reason on the error page | Inspection of `errors/gfs-portal.blade.php` and every `abort(403, …)` / `HttpException(403, …)` in `app/` and the installed vendor packages | **No exposure today.** Every reachable 403 message is a fixed application string: "You do not have permission to access this page.", "… approve / reject stock counts.", "… refresh this report.", "Today's sales are not available until the day is closed.", "Today's production is not available until the day is closed.", "You may save drafts but not send alerts.", "That station is outside your analytics scope.", plus Laravel's "Your email address is not verified." (unused here). **Design gap K-3:** the template displays *any* 403 message of 160 characters or fewer. It is escaped and length-limited, but it is not an allow-list. A future `abort(403, $variable)` or an authorisation message carrying record details would be shown. **Proposed fix (needs approval):** show the message only if it is in an approved list (the strings above), otherwise the generic text. |
| K-4 | Shared LAN versus external visitor classification | Inspection of `ClientIp`, `TrustTunnelProxies`, `TicketThrottle`, `LoginThrottle`; the existing 57 tests (`HttpsProxyTest`, `TicketRateLimitTest`, `LoginSecurityTest`) pass; a scratch probe of 7 request shapes | **As designed.** LAN through the Docker gateway is "shared"; forged `CF-Connecting-IP` or `X-Forwarded-For` from the LAN is ignored; a client cannot forge the tunnel marker (it is a FastCGI variable, not a header); a tunnel visitor through the trusted proxy is classified by the Cloudflare-reported address. **Configuration dependency:** if `TRUSTED_PROXIES` does not include the proxy on the server, every tunnel visitor falls into the shared LAN bucket (25 submissions per 10 minutes), so an external visitor could use up the LAN's allowance. This is the provisionally accepted decision 3; the server configuration remains unverified from here. |

**Scratch evidence** (outside the repository): `qa/k6e2/conc.php`, `run.sh`, `*.out`, `TicketSessionProbeTest.php`, `ClassificationProbeTest.php`.

## Part L: verification

All checks ran on the development PC against isolated data: in-memory test databases and the masked SQLite copy in the session scratchpad. None touched production, Quinos or the populated database.

| Check | Result |
|---|---|
| Full PHPUnit suite, run alone | **1,180 tests: 1,179 passed, 1 optional skip, 29,355 assertions**, 6 min 20 s (final run, after the last view fix). Baseline 1,143 (1,142 passed, 1 skip), 29,090 assertions; +37 tests (22 summary, 13 summary page, 2 form accessibility). |
| Simulator `kitchen:simulate verify` | **170 checks, 0 failed** (baseline 170) |
| Simulator, analytics profile | **57 checks, 0 failed** (baseline 57) |
| Asset build (`npm run build`) | OK; CSS 159.34 kB (29.15 kB gzip). `public/hot` untouched. |
| Permission regression | In the suite: `NavigationTest`, `KitchenPagesTest`, `AnalyticsAcceptanceTest`, `KitchenReportsTest` and the new restricted-account tests (Find bill 403 without `kitchen.investigation.view`; exception references hidden without exception access; station-restricted monitor account 403 on the summary and Find bill). No permission was granted outside test databases. |
| P8 privacy regression | `EmployeePrivacyTest` (8) and `QuinosTextTest` (4) pass. The summary and Find bill read only the existing view model; the Find bill results show bill number, table and time, never a staff or customer name. |
| Financial and kitchen reconciliation | No business calculation changed. The analytics reference tests (`AnalyticsEquivalenceTest`, `AnalyticsReconciliationTest`) and both simulators pass unchanged. The six bills reconcile as required (`17` §5). |
| Monitor states (RM-08) | `rm08/monitor-states.mjs`: 18 of 18 checks |
| Server benchmark | `17` §7: time unchanged, HTML 12–15 % smaller, +5 queries on three bills |
| Responsive and accessibility rescan | 627 shots at 14 widths, light and dark, every navigation layout and the wall displays: **392 text elements below AA (1,142 in 6E.1); 0 in the 6E.2 scope.** 284 belong to RM-17 and the print views; 108 are image or gradient cases measured from the pixels, all passing. 0 unlabeled fields (147 before), 0 overflow, 0 double banners, skip link on every shell page, 191 of 191 keyboard focus stops visible (`18` §4). |
| AntiSlop review | Scoped Delivery Gate in the handover report. New UI copy has no em dashes (checked on the added lines). |

**A harness fault found and corrected during the rescan.** The first 627-shot run used four routers on ports 8124–8127, to run in parallel. The rendered pages embed the feed URL as escaped JSON (`http:\/\/127.0.0.1:8124\/…`), which the router did not rewrite. So on three of the four ports the Monitor, Expo, Collection and Runner pages polled a different origin, and the browser blocked the requests (77 `net::ERR_FAILED` events, none on port 8124).

- The Monitor showed "Screen connection lost … No orders have been received yet" with a retry countdown. That is the correct RM-08 behaviour for an unreachable portal, but it is not the state the 6E.1 shots photographed.
- The router now rewrites every form of the origin to its own port. The full 627 shots were run again after the follow-up fixes. The figures in `18` come from that second run.

**Evidence** (git-ignored, local only): `storage/app/portal-quality-audit/phase6e2/`.

- `screenshots/`: 627 PNG and `report.json`, the final probe data.
- `manual-review/`: before and after crops of the Welcome card, login, receipt header, file picker and bill page, plus the Monitor screenshot from the harness fault.
- `bench/`: server benchmark before and after, and the position measurements.
- `logs/`: suite, simulators, build, rescan analysis.

The masked copy shows no real staff or customer names. The harness scripts stayed in the session scratchpad.

## Owner decisions needed

1. **K-1:** approve a fix for the ticket-number race (retry on collision, or number from the row id).
2. **K-2:** approve clearing the session at sign-in.
3. **K-3:** approve a 403 message allow-list.
4. **K-4:** verify `TRUSTED_PROXIES` on the server; keep or change the shared-LAN allowance.
5. **Typography migration (RM-19):** approve when to raise the remaining 10 px captions (measured in `18`).
6. **Print views** (`15` §4, 93 elements): approve a print stylesheet pass separately.
7. **RM-17** (`layouts/error` frame for the public ticket pages): still waiting; its contrast failures are listed in `18`.

## Remaining work, not started

- RM-05 and RM-06 (security changes), RM-09 (phone touch targets), RM-16 (self-hosted fonts), RM-17, RM-19, and the print stylesheet.
- The FUNC-06 server check (RM-14) and the nginx upstream error pages (infrastructure).
- K-1 to K-3 fixes, after approval.

## Untested

- Real screen readers (NVDA, JAWS, VoiceOver, TalkBack): not used. Markup was checked by tests and the probe.
- Real phones and tablets: emulation only.
- MySQL concurrency for K-1: tested on SQLite; the MySQL behaviour is from source inspection.
- Production data: none. The reconciliation used the masked local copy.
- The server's proxy and cache configuration (`.env` not read).
