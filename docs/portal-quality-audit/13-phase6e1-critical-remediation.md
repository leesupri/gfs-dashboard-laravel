# 13. Phase 6E.1: critical remediation

**What this phase did:** fixed the four P1 items from `11` (RM-01 to RM-04) and integrated the owner's branded 3D error pages.

- **Date:** 2026-12-25.
- **Branch:** `feature/kitchen-operations`. HEAD is `08e5509`, and every change is uncommitted.
- **Clean start:** before this phase, `git status` showed no tracked modifications; the only untracked items were the audit docs and the static error pages (`_gundaling-review/phase6e1-backup-20261225/git-status-before.txt`). Every tracked change listed below is therefore from 6E.1.
- **Out of scope:** RM-05 onward, including the RM-07 bill summary. Phase 6E.2 and Phase 7 were not started.

**Restrictions honoured:**

- Development and isolated test databases only. No production access, no Quinos connection, no writes to a populated database, and no collector or integrity runs on a populated database.
- No migration and no `.env` change. No permission granted.
- No real mail (the tests fake mail and queue). No printing. No scheduler. No new package. No version change.
- Nothing was committed, pushed or deployed.
- The user's Vite dev server (npm 33204, node 11540) and `public/hot` were not touched.

Related documents:

- `14-error-page-integration.md`: RM-02 in full, including the per-code inventory.
- `15-accessibility-revalidation.md`: RM-04 and the contrast rescan.
- `11-prioritised-remediation.md`: the register, now with acceptance status.
- `proposed-DESIGN.md`: the owner's design decisions. Still not adopted.

## RM-01: Expo shows observation-only lines as "Cancelled" (KUX-01)

**Defect.** In `Coordination::item()` the list of item-level exclusion reasons lacked `'observation'`.

- A live line at an observation-only station fell through to the last reason, `'cancelled'`.
- The board then drew it struck through, faded, and labelled "Cancelled".
- A group made only of such lines read "Nothing to collect".

On the masked real-data copy, **25 live observation lines** were shown as cancelled, including bill 186213 (Moo Roll).

**Fix** (presentation and labels only; no calculation changed):

| File | Change |
|---|---|
| `app/Services/Kitchen/Expo/Coordination.php` | `'observation'` added to the item reason list. The requirement match states explicitly that a line voided in Quinos at an observation station is `cancelled`, and a live one is `observation`. An all-excluded group containing an observation or information item is labelled "Observation only: preparation not tracked" (`OBSERVATION_GROUP_LABEL`). `historical()` is untouched. |
| `app/Services/Kitchen/Service/ServiceLedger.php` | The `not_counted` gate message now includes "observation only" |
| `resources/js/pages/kitchen-expo.js` | `exclusionText()`: Cancelled / Observation only / Information only / Not counted. `isObservation()`. |
| `resources/views/kitchen/expo/_board.blade.php` | Strike-through **only** for `cancelled`. No fading for observation or information lines. The right-hand label comes from `exclusionText()`. |
| `app/Services/Kitchen/Simulation/KitchenSimulator.php` | Scenario S59 gains a check that the observation item reads `observation`, never `cancelled`. The simulator now has 170 checks. |

**Behaviour after the fix:**

- **Unchanged:**
  - readiness and release safeguards (an observation line is still excluded from readiness, and releasable stays 0);
  - no new acknowledgement or preparation requirement;
  - historical imports still read "Historical";
  - service gates and analytics.
- **Changed, by design:**
  - "no preparation", "observer" and "ignored" lines are still faded and read "Not counted", but they are **no longer struck through**. Strike-through now means a real cancellation only;
  - a real cancellation (a line voided in Quinos, at any station) still reads "Cancelled", struck through.

**Cross-check of the other screens:**

| Screen | Source of its "cancelled" state | Affected? |
|---|---|---|
| Station Monitor, Supervisor Monitor | The Quinos void state of the line | No |
| Expo board and Coordination | The item exclusion (fixed) | **Fixed** |
| Collection, Runner | The service state (effective quantity); runner JS does not read `coordination.exclusion` | No. A scoped runner gets `outside_scope` for an observation line. An all-stations user gets `nothing_to_collect` with the "observation only" wording. |
| Station History, Order Investigation | Void state and work items | No |
| Analytics | Its own observation-mode handling | No |

**Tests** (each one failed on the HEAD code, then passed with the fix):

- `ExpoCoordinationTest::test_an_observation_only_line_is_never_presented_as_cancelled_in_a_mixed_order` covers a mixed order of five lines:
  - a live BAR observation line;
  - a HOT line;
  - a voided HOT line;
  - a voided BAR observation line;
  - a KITCHENBAR line.

  It checks exclusions, labels, counts, `historical`, the BAR acknowledgement (`observation_only`) and readiness once HOT is ready.
- `ExpoCoordinationTest::test_an_all_observation_send_is_labelled_observation_only`.
- `ServiceWorkflowTest::test_an_observation_only_line_is_not_counted_and_never_refused_as_a_cancellation`: no pass entry; 403 `outside_scope` for a scoped runner; 409 `nothing_to_collect` for an all-stations user; `cancellation_conflict` only for the voided line; zero service events.

**Real-data render** (masked copy, read only; 6E against 6E.1):

- the 25 live observation items changed from `cancelled` to `observation`;
- 11 "Nothing to collect" groups became 10 "Observation only: preparation not tracked" and 1 "Nothing to collect";
- real cancellations were unchanged.

## RM-02: branded error pages (ERR-01, ERR-07, and ERR-02 in passing)

See `14` for the full record. In short:

- **One template:** `errors/gfs-portal.blade.php`, standalone, with assets in `public/assets/gfs-errors/`.
- **Per-code files:** seven one-line includes (401, 402, 403, 404, 419, 429, 500), only where Laravel's own view would otherwise win, plus `4xx`/`5xx` for every other code.
- **Kept:** the 503 maintenance page.
- **Deleted:** the auto-reloading 504.
- **Moved:** the 58 untracked static files, out of view lookup, after a verified backup.
- **Missing-image fallback:** found by the 6E.1 screenshots and fixed. The number image's `alt` is now the code, so the digits still show when the SVG fails.
- **Portal branding:** the first full-suite run caught the page breaking the existing branding rule (`BrandingTest`), and it was fixed. The title now uses "… — GFS Portal", and the page has the owner's copyright footer.
- **ERR-02 resolved as a side effect:** the 500 page no longer claims "Our team has been notified".

## RM-03: public ticket throttling and private status (SEC-01, SEC-05)

**Order of checks in `TicketController::store`:**

1. **Source already over its limit:** respond 429 before validation.
2. **Validation:** unchanged.
3. **Honeypot filled:** generic refusal, counted against the source.
4. **Count the attempt** on the source and on the HMAC of the normalised email. Over a limit: respond 429.
5. **Create the ticket and send mail:** unchanged.
6. **Redirect** to the status page, which this session may now see.

Nothing is created or mailed when a request is refused.

**Limits** (`config/tickets.php`, each with an `env()` override; `.env` is unchanged):

| Limit | Value | Window |
|---|---|---|
| Submissions per verified client IP | 5 | 10 min |
| Submissions per verified client IP | 20 | 1 hour |
| Submissions per normalised email (lower case, trimmed) | 3 | 10 min |
| Submissions per **shared source** (LAN, see below) | 25 | 10 min |
| Submissions per shared source | 60 | 1 hour |
| Status lookups per verified IP | 10 | 10 min |
| Status lookups per shared source | 60 | 10 min |
| Status lookups per ticket number | 5 | 10 min |

**Shared-office implications:**

- **Who counts as one visitor.** `ClientIp::verified()` identifies a tunnel visitor (through the Cloudflare marker) or a direct connection.
- **Why LAN users share a limit.** Every LAN browser reaches PHP through the Docker gateway (172.16.0.0/12), so all of them appear as **one address**.
  - Limiting them per IP would block the whole office after five tickets.
  - They are therefore counted as one shared source, with the broader limits above.
  - The per-email limit (3 in 10 minutes) still applies to each person.
- **The result.** One person cannot flood the form. Twenty-five legitimate LAN tickets in 10 minutes, or 60 in an hour, are possible before the office is asked to wait.
- **If the office regularly exceeds that**, raise `TICKET_MAX_PER_SHARED_SOURCE_*` in `.env` (owner approval) and redeploy with `deploy-update.ps1 -ConfigOnly`.
- **Global settings are unchanged:** trusted proxies, global limits and Kitchen polling.

**Refusal:**

- **HTML:** status **429** with `Retry-After`, showing the form again with the user's input. The message reads "Too many requests in a short time. Please wait about N minutes and try again." It never says whether an email is known.
- **JSON:** `{message, retry_after}`.
- **Unchanged:** validation errors (422 for JSON) and CSRF (419).

**Status lookup** (SEC-05):

- **What it needs:** the ticket number **and the email** used to submit it, compared with `hash_equals` on normalised values.
- **One answer for every failure:** an unknown number and a wrong email get the same message.
- **Lookups are rate-limited separately**, including per ticket number.
- **Old status links still work, with an extra step.** `/tickets/status?number=…` links in earlier emails still open the page, with the number filled in, and ask for the email. A number alone shows nothing.
- **Who sees a ticket.** The browser session that submitted it, or that looked it up correctly, sees it directly (the last 10 tickets per session).

**Privacy:**

- Cache keys use the HMAC-SHA256 of the address, email or number, keyed with the app key. No raw email or IP is stored; a test inspects the array store.
- No email appears in any URL. The page log records URLs only for signed-in staff, so it cannot contain one either.
- The throttle itself writes no log line.

**Honeypot:**

- The field `ticket_hp`, labelled "Leave this field empty", sits off-screen, `aria-hidden`, with `tabindex="-1"` and `autocomplete="off"`.
- Its name matches no autofill category, so browsers do not fill it.

**Schema:** `tickets.submitter_email` already exists. **No migration needed.**

**Tests:**

- `TicketRateLimitTest`: 21 tests, 245 assertions.
- With `MailFailureVisibilityTest`: 24 tests, 254 assertions.

**The 25-submission check repeated** (portal harness, one client):

| Scenario | Accepted | Refused (429) | Tickets | Mails |
|---|---|---|---|---|
| 6E audit, before (25 different emails) | 25 | 0 | 25 | 50 |
| 6E.1, 25 different emails | 5 | 20 | 5 | 10 |
| 6E.1, one email | 3 | 22 | 3 | 6 |

No queued job was pushed in either 6E.1 run.

**Real CSRF** (full HTTP kernel outside PHPUnit, isolated SQLite; `csrf6e1.php`):

| Request | Result |
|---|---|
| Ticket POST without a token | 419 "Session expired", 0 tickets |
| The same, as JSON | 419 JSON |
| Login POST without a token | 419 with "Sign in" to `/login` |
| Ticket POST with a token | 302 to its status page, 1 ticket, 2 mails (faked) |
| Same session, status page | Sees its ticket |

## RM-04: contrast tokens (AS-01, AS-11, A11Y-04)

See `15`.

- `--text-muted` is now `#646F60` light and `#9DAA99` dark.
- The re-tuned `gray`, `slate`, `zinc`, `neutral` and `stone` 500 shades follow it: `#667061` light, `#9DAA99` dark.
- New status text inks `--gfs-status-good|warn|bad` (light and dark) replace the inline hex in three views.
- **AS-11 is reclassified.** The dark-mode red and green text failures came from **inline hex in views**, not from missing Tailwind remaps.

## Changed files

**Modified (tracked):**

| File | RM | Change |
|---|---|---|
| `app/Http/Controllers/TicketController.php` | 03 | Throttle, honeypot, private status lookup |
| `app/Services/Kitchen/Expo/Coordination.php` | 01 | Observation reason and group label |
| `app/Services/Kitchen/Service/ServiceLedger.php` | 01 | `not_counted` message |
| `app/Services/Kitchen/Simulation/KitchenSimulator.php` | 01 | S59 regression check |
| `resources/css/app.css` | 04 | Light 500 shades `#737d6e` → `#667061` |
| `resources/css/theme.css` | 04 | `--text-muted` light; `--gfs-status-*` light |
| `resources/css/theme-dark.css` (CRLF kept) | 04 | `--text-muted` dark; `--gfs-status-*` dark; dark 500 shades |
| `resources/js/pages/kitchen-expo.js` | 01 | `exclusionText()`, `isObservation()` |
| `resources/views/kitchen/expo/_board.blade.php` | 01 | Strike-through only for cancellations |
| `resources/views/errors/403`, `404`, `419`, `500.blade.php` | 02 | One-line includes of `gfs-portal` |
| `resources/views/errors/504.blade.php` | 02 | **Deleted** (auto-reload); `5xx` serves 504 |
| `resources/views/settings/printer/index.blade.php` | 04 | Inline colours → status tokens |
| `resources/views/settings/report-cache/index.blade.php` (CRLF kept) | 04 | Inline colours → status tokens |
| `resources/views/summary_sales/index.blade.php` (CRLF kept) | 04 | Cost colour → status tokens, `color-mix` tint |
| `resources/views/tickets/create.blade.php` | 03 | Throttle alert, honeypot |
| `resources/views/tickets/status.blade.php` | 03 | Number plus email form, generic errors, honeypot |
| `tests/Feature/Kitchen/ExpoCoordinationTest.php` | 01 | +2 tests |
| `tests/Feature/Kitchen/ServiceWorkflowTest.php` | 01 | +1 test |
| `tests/Feature/MaintenancePageTest.php` | 02 | The 500 title is now sentence case ("Something went wrong") |

**New (untracked):**

| File | RM |
|---|---|
| `app/Services/Tickets/TicketThrottle.php` | 03 |
| `config/tickets.php` | 03 |
| `resources/views/tickets/_honeypot.blade.php` | 03 |
| `resources/views/errors/gfs-portal.blade.php` | 02 |
| `resources/views/errors/401.blade.php`, `402.blade.php`, `429.blade.php` | 02 |
| `resources/views/errors/4xx.blade.php`, `5xx.blade.php` | 02 |
| `public/assets/gfs-errors/portal.css`, `farmstead.webp`, `farmstead-logo.webp`, `numbers/*.svg` (49) | 02 |
| `tests/Feature/ErrorPagesTest.php` (10 tests) | 02 |
| `tests/Feature/TicketRateLimitTest.php` (21 tests) | 03 |
| `docs/portal-quality-audit/13`, `14`, `15` | – |

**Moved out of the repository working tree:** the 58 untracked files under `resources/views/errors/` (49 `.html` and `assets/`), listed in `14` §4.

**`public/build`** was rebuilt by `npm run build`.

## Duplicate decisions

The full table is in `14` §3:

- The candidate template was extended and adopted.
- Per-code files were kept only where Laravel's own view would win.
- The local 503 was kept.
- The local 504 was deleted.
- The static set was moved.

## Restored behaviour

- **The owner's 3D artwork displays.** Under the old set it rendered unstyled, because its assets sat under `resources/views`. It now loads from `public/`.
- **401, 405 and 429 are branded again,** and in English, instead of the broken static page.
- **No retired behaviour was brought back.** In particular, not the 504 auto-reload or the 500 "team notified" line.
- **Temporary swaps during verification:**
  - To prove the new RM-01 tests fail on the old code, and to render the "before" mixed fixture, the HEAD versions of `Coordination.php`, `ServiceLedger.php` and `_board.blade.php` were put back briefly.
  - Each time, the fixed versions were restored from scratch copies and checked with `git diff --stat` and `grep`.

## Regression

All runs used isolated fixtures only: SQLite test databases, synthetic simulator databases, and the masked SQLite copy for renders.

| Check | 6E baseline | 6E.1 result |
|---|---|---|
| Full suite (run alone, final code) | 1,109 tests (1 skipped), 28,247 assertions | **1,142 passed, 1 skipped (1,143), 29,090 assertions**, 373.6 s. The +34 tests are the new ones: ExpoCoordination +2, ServiceWorkflow +1, TicketRateLimit +21, ErrorPages +10. The skip is the same pre-existing one. |
| First full run (before the branding fix) | – | 1 failure: `BrandingTest::test_error_page_branding`. Fixed in the template and re-run as above. |
| `kitchen:simulate verify` | 169 checks | **170 checks, 0 failed**, 38.3 s (the S59 RM-01 check is new) |
| Analytics simulator (`KITCHEN_SIMULATION_PROFILE=analytics`) | 57 checks | **57 checks, 0 failed** |
| `npm run build` | OK | **OK.** The bundle contains the new tokens and `exclusionText`. The build is newer than every changed source. The user's Vite dev server and `public/hot` were not touched. |
| New and affected tests | – | ErrorPages, Maintenance, Branding, Favicon: 28 passed. TicketRateLimit with MailFailureVisibility: 24 passed. Expo, Service, Monitor and Collector: 120 passed. |
| Permission and privacy tests | Pass | Pass, inside the full suite. Ticket throttle keys hold no raw email or IP (tested); staff routes still require sign-in (tested). |
| Browser regression (headless Edge, emulation) | 405 shots | **627 shots** at 14 widths (320–3440), light and dark, desktop and phone navigation, reduced motion. Plus mixed-order Expo before and after (16), error pages with missing assets (8), and the final error design with footer (24). |
| Horizontal page overflow | 0 | **0** on every shot |
| Console or HTTP errors | – | 0, after re-rendering the wall displays. The only HTTP 404s are the deliberate missing-asset tests. |
| Contrast rescan | 38,770 of 137,970 below AA | **967 of 154,852** on the same shots; muted-token failures 37,583 → 0 (see `15`) |
| Ticket flood (25 submissions) | 25 accepted, 50 mails | 5 accepted / 20 refused / 5 tickets / 10 mails (25 emails); 3 / 22 / 3 / 6 (one email) |
| Real CSRF expiry | Not testable in PHPUnit | 419 page, JSON 419, 0 tickets created (isolated full HTTP kernel) |

**Screenshots,** all under `storage/app/portal-quality-audit/phase6e1/` (git-ignored):

- `screenshots/` (627 shots plus `report-merged.json`);
- `mixed-order-before/` and `mixed-order-after/`;
- `error-missing-assets/`;
- `error-final-with-footer/`.

**Logs:** `fullsuite-6e1.log`, `sim-verify-6e1-final.log`, `sim-analytics-6e1.log`.

**Before shots** are the 6E set in `storage/app/portal-quality-audit/screenshots/`.

**What the screenshots show** (emulation, not real devices):

- **Expo, mixed order T120.** Es Teh changes from struck-through "Cancelled" to "Observation only". Sate Ayam and Jus Alpukat stay "Cancelled". The "3 not counted" total is unchanged.
- **Error designs:** the 3D number, the chef-cow artwork, English copy, one action and the footer, from 320 px to 3440 px and at 1366 × 500.
- **Tickets:** the confirmation; the 429 refusal with input kept; the lookup mismatch with a generic message.
  - In the 429 shot, the "submitted" banner above the refusal is a harness artifact. The flood does not follow redirects, so the previous success flash carries over; a browser uses it up on the status page.
- **Contrast:** secondary text is visibly darker in light mode and lighter in dark mode. Layout is unchanged.

## Rollback

Nothing is committed, so each item can be undone independently. **Run these yourself.** They were written down, not run.

**RM-01:**

```bash
git checkout -- app/Services/Kitchen/Expo/Coordination.php app/Services/Kitchen/Service/ServiceLedger.php \
  app/Services/Kitchen/Simulation/KitchenSimulator.php resources/js/pages/kitchen-expo.js \
  resources/views/kitchen/expo/_board.blade.php tests/Feature/Kitchen/ExpoCoordinationTest.php \
  tests/Feature/Kitchen/ServiceWorkflowTest.php
npm run build
```

**RM-03:** revert the tracked files, then delete the new ones:

```bash
git checkout -- app/Http/Controllers/TicketController.php resources/views/tickets/create.blade.php resources/views/tickets/status.blade.php
```

Then delete `app/Services/Tickets/TicketThrottle.php`, `config/tickets.php`, `resources/views/tickets/_honeypot.blade.php` and `tests/Feature/TicketRateLimitTest.php`.

**RM-04:**

```bash
git checkout -- resources/css/app.css resources/css/theme.css resources/css/theme-dark.css \
  resources/views/settings/printer/index.blade.php resources/views/settings/report-cache/index.blade.php \
  resources/views/summary_sales/index.blade.php
npm run build
```

**RM-02:**

1. Revert the tracked files:

   ```bash
   git checkout -- resources/views/errors/403.blade.php resources/views/errors/404.blade.php \
     resources/views/errors/419.blade.php resources/views/errors/500.blade.php \
     resources/views/errors/504.blade.php tests/Feature/MaintenancePageTest.php
   ```

2. Delete the new error views listed above, `public/assets/gfs-errors/` and `tests/Feature/ErrorPagesTest.php`.
3. Optionally restore the static set with the commands in `14` §4.
4. The complete pre-6E.1 state of `resources/views/errors/` is in `_gundaling-review/phase6e1-backup-20261225/`. Check it with its manifest.

**On the server:** any of these reaches production only through `deploy-update.ps1`. OPcache does not revalidate timestamps.

## Blockers and pending items

- **Linux class-name check (FUNC-06, RM-14):** pending. It needs an approved isolated Linux checkout or the server.
- **Upstream errors:** the nginx 502/504 and Cloudflare 52x pages are not the portal page and were not tested. Changing that is an infrastructure item for separate approval (see `14` §7).
- **Phase 2.3 readiness** items (Docker checks, DB password rotation) are unchanged and still open.
- **Production behaviour has not been verified.** It is not inferred from these local results.
