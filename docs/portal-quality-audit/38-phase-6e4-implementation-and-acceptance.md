# 38. Phase 6E.4: implementation and acceptance

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `b3b5d7c`. **Status:** ready for owner review. Phase 6E.5 and Phase 7 were not started.

Phase 6E.4 is a visual phase: typography (RM-19), touch targets (RM-09), public ticket pages and print views (RM-17), and a consistency, Kitchen usability and accessibility pass. Nothing in `app/`, `routes/`, `config/`, `database/`, `bootstrap/` or `lang/` changed. The details sit in five companion documents:

| Doc | Subject |
|---|---|
| `39` | Typography and token inventory, design baseline, contrast pairs |
| `40` | Mobile and touch-target acceptance |
| `41` | Public ticket pages and print views |
| `42` | Kitchen usability review |
| `43` | Accessibility and AntiSlop revalidation |

## 1. Boundaries kept

Development only, on isolated SQLite render copies built from the synthetic seed. No production, no Quinos, no populated database, no disposable MariaDB reset, no migration, no `.env` change, no permission change, no physical printing, no real mail (array mailer), no collector or scheduler, no API activation, no version change, no commit, push or deployment. The user's development servers and `public/hot` were not touched. Unrelated working-tree changes were preserved. The MariaDB concurrency harness was not run again (run 2 is accepted, doc 37).

No visual change needed a business-logic change, so no stop was required.

## 2. Part A: pre-commit hygiene

### 2.1 Connection marker

`errors/report-preparing.blade.php` began with an editor database-extension marker (`-- Active: <id>@@127.0.0.1@3306@gfs_portal_security_disposable`). Blade printed it as page text on the "report is being prepared" page. It is removed.

**Important for the owner:** the marker is in commit `b3b5d7c`, and that commit is on `origin/feature/kitchen-operations`. It names the loopback host, the port, the disposable database name and a connection id. It holds no password, user name or key. The removal reaches the remote with the next commit. Rewriting history is not proposed, because nothing secret is exposed; that is the owner's call.

### 2.2 Scan and regression test

- Scan of `app`, `bootstrap`, `config`, `database`, `docs`, `lang`, `resources`, `routes`, `tests`, `scripts` and `docker` for the marker formats: the only matches are the fixtures inside the new test. No other suspicious file was found, so nothing was reported for deletion.
- New `tests/Feature/TemplateHygieneTest.php` (3 tests): the pattern recognises the marker formats; no template or front-end source carries one; the report-preparing page renders without one.

### 2.3 MariaDB evidence

Doc 37 changed only by the appended RF-6E4-1 note (below). The run-2 evidence and the harness folder are untouched.

### 2.4 RF-6E4-1 (recorded, not implemented)

When the limiter store cannot be reached, sign-in is refused correctly, but the person sees the generic 500 page after about 8 s. Intended later: authentication stays blocked; a generic branded 503; no host, port, driver or exception text; no automatic retry; no change to authentication or rate-limit policy. Full text in doc 37 §12.

### 2.5 Harness note

The scratch render harness had to stamp the 6E.3 session fingerprint into its synthetic staff sessions, or every page rendered as a sign-in redirect. That change is in the scratch harness only, not in the project.

## 3. Verification

| Check | Result |
|---|---|
| Full suite, run alone, on the final code | **1,387 tests, 32,372 assertions, 0 failures, 1 skipped** (the optional skip carried from 6E.3C), 7 min 12 s. Baseline was 1,384; the 3 new tests are `TemplateHygieneTest`. An earlier run mid-phase gave the same totals |
| Kitchen simulator (`kitchen:simulate verify`), final code | **170 checks, 0 failed**, 35.9 s |
| Analytics simulator, final code | **57 checks, 0 failed** |
| `npm run build` | Passed. CSS `app-D4Gy-W_M.css` 163,020 bytes (29,917 gzip), was 162,036 (29,581): +984 bytes, +336 gzip. JavaScript unchanged (same hash `app-Ctkg-zqV.js`) |
| Security and permission regressions | In the full suite: ticket limits and session safety, staff session revocation, last-administrator protection, Kitchen permission matrix, investigation and recovery permissions, rate-limit tests. All pass |
| Kitchen render permission matrix | 278 pages 200, 2 redirects, 444 refusals (403), identical before and after |
| Visible text, before and after | Kitchen (66 pages): identical except screen-reader text ("Orders", "Items") and the "Calculated in N ms" timings. Portal: only the intended ticket copy, the thermal toolbar wording and the sign-in help link (emoji removed) changed |
| Page weight | Portal HTML on the 64 common pages 4,304,159 → 4,282,909 bytes (-0.5%). Kitchen HTML 11,766,334 → 11,780,722 bytes (+0.1%) |
| Browser checks | 771 shots before and after at 320 to 3440 px, light and dark, all navigation modes, landscape, 125% and 150% scaling, 200% zoom; touch probe on 15 pages; print emulation and PDF on 8 views; 12 extra ticket-state shots (§5, docs 40, 41, 43) |
| JavaScript errors | 0 before, 0 after, on every shot |

All browser results come from headless Edge emulation. No real phone, tablet, Mac or iOS device was used (§9).

## 4. What changed

87 tracked files (81 views, 2 stylesheets, 4 existing documents) plus the new test and the six new documents. By area:

| Area | Files | Change |
|---|---|---|
| Shared CSS | `app.css`, `navigation.css` | h1 20 px phone / 24 px from 640 px, semibold; Kitchen evidence line 12 px; 44 px phone and touch rule (components layer) and a touch rule for compact `min-h-*` links (unlayered); nav count 11 px, phone footer 12 px, pill active item, wrapping group labels |
| Shell | `layouts/app`, `partials/header`, `partials/sidebar`, `layouts/error` | 44 px header toggles below 1024 px and 44 px drawer close button; brand line 11 px; logo dimensions; the today's-report dialog's "Got it" button 44 px; simulation banner 11 → 12 px; light public error frame with no looping motion |
| Sign-in and errors | `auth/login`, `errors/503`, `errors/report-preparing` | Contrast of the login card and 503 footer; sign-in help link 44 px without its emoji; 503 buttons 44 px and mascot dimensions; marker removed; report-preparing tokens and print rules |
| Public tickets | `tickets/create`, `tickets/status` | Tokens, 44 px fields and buttons, plain copy, error summary (doc 41) |
| Internal tickets | `tickets/show` | Header labels, metadata and reply time contrast; 10 px labels to 11 px (computed, page not rendered) |
| Print | `layouts/thermal`, `print/receipt`, `print/summary-sales`, `print/item-sales`, `sales/receipt`, `kitchen/recovery/document` | Black print ink, sizes, column gap, totals kept on one page, 44 px toolbars never printed (doc 41) |
| Kitchen | 46 views under `kitchen/` and the two `components/kitchen` components | Type scale on boards and pages, 44 px actions and links, readable chips and evidence lines, screen-reader table captions, routing matrix scroll card |
| Portal pages | dashboard, sales, summary sales, menu cost alerts, Report Cache tabs, report schedule, security, staff, page logs, welcome | 10 → 11 px badges and headers, 11 → 12 px secondary text, inline links made 44 px on touch |
| Tests | `tests/Feature/TemplateHygieneTest.php` | New (§2.2) |
| Docs | `37` (RF-6E4-1 appended), `38` to `43` (new), `11` (matrix), `docs/kitchen-operations/testing.md` (baseline), `docs/kitchen-operations/roadmap.md` (one 6E row) | |

No new dependency, token, colour, typeface, shadow or radius. No `dark:` utility was added; the light and dark mechanism is unchanged.

## 5. Measured results

From the same 771-shot set before and after (627 base pages plus dark, landscape, 125% and 150% scaling and 200% zoom variants), at widths from 320 to 3440 px:

| Measure | Before | After |
|---|---|---|
| Text below 12 px | 52.9% (84,859 of 160,338 elements) | **12.9%** (20,690 of 160,269) |
| Text below 11 px | 8,060 | **317** (thermal print previews on screen, and the phone bar labels below 360 px) |
| Phone targets under 44 px (179 shots) | 3,916 of 6,564 | **1,900** of 6,569 |
| Touch tablets (`pointer: coarse`): small targets on Monitor, Expo, Runner, Pass Collection, Recovery, dashboard, sales, Monitor settings, Expo coordination | 1 to 298 per page with a mouse | **0** with touch (doc 40 §3) |
| Text flagged below AA contrast | 668 | **129**, all verified false positives |
| Pages with horizontal overflow | 4 shots | **0** |
| Heading levels skipped | 32 shots | **0** |
| Not exactly one h1 | 18 shots | **0** |
| Unnamed controls, unlabeled fields, images without `alt` | 0 | 0 |
| Keyboard focus stops with a visible indicator (29 pages) | – | 191 of 191 |
| JavaScript errors | 0 | 0 |
| Kitchen boards: order cards fully in view | 1.63 | 1.57 |
| Kitchen boards: average page height | 1,204 px | 1,245 px (+3.4%) |
| Print: non-black text in thermal and A4 print | 72 thermal, 59 A4 | **0** |

Dark theme (131 shots): overflow 0, contrast flags 0, text below 12 px 13.6% (light 13.4%).

Details: typography in doc 39, touch targets in doc 40, print in doc 41, Kitchen in doc 42, accessibility and contrast in doc 43.

## 6. Navigation changes

| Change | Why |
|---|---|
| Section count badge 10 → 11 px, padding kept | DESIGN.md 11 px floor for compact badges |
| Section group labels wrap instead of being cut | The wider badge pushed "Sales Operations" into an ellipsis at 768 px. Long section names now wrap to a second line |
| Phone page footer (copyright line, in bottom bar and pill modes) 11 → 12 px | DESIGN.md 12 px secondary floor |
| Phone bottom bar labels kept at 11 px, about 10.4 px below 360 px | Recorded exception: five labels must fit across, each sits under its icon, and the link carries the full name |
| Pill nav active item: 18 px radius and a 3 px wider surface | The bold active label ("Dashboard") was cut at 320 to 360 px. Pre-existing |
| Header menu and theme buttons 36 → 44 px below 1024 px | RM-09 |
| Sidebar item labels can still be cut in the desktop sidebar at 1440 px ("Live Kitchen Monit...") | Recorded, not changed. Pre-existing; the link keeps its full accessible name |

The seven desktop and three phone navigation modes, their defaults and their persistence are unchanged; every mode was shot closed and open (doc 43 §1).

## 7. Decisions for the owner

| ID | Question | Recommendation |
|---|---|---|
| D-6E4-1 | Section heading size: DESIGN.md says 14 px semibold, the brief proposes 16 to 18 px | Keep 14 px and update the brief, or change DESIGN.md first. It affects every section on every page, so it should be a design decision, not a side effect |
| D-6E4-2 | Form fields at 16 px on phones (iOS Safari zooms the page when a field under 16 px gets focus) | Recommended if staff use iPhones. Not verified, because no iOS device was available |
| D-6E4-3 | Is any 58 mm printer used for portal reports? Only the recovery ticket has a 58 mm layout; the portal thermal views overflow a 58 mm roll by 53 px | Owner answer needed before any 58 mm layout work |
| D-6E4-4 | Investigation "raw" evidence links (18 px) and routing matrix row checkboxes (13 px) stay compact on touch screens | Keep for desk use; revisit if investigators or routing editors work on tablets (doc 42 §5) |
| D-6E4-5 | Long sidebar item labels are cut with an ellipsis | Wrap them like the group labels, or widen the sidebar. Both change the sidebar's look |
| D-6E4-6 | 286 uses of 10 px text remain in report views the harness cannot render without Quinos data | Measure on a masked report copy in a later phase, then raise (doc 39 §5) |
| D-6E4-7 | DESIGN.md "Measured typography (6E.2)" still says RM-19 is not applied | Update DESIGN.md from doc 39 §2 and §3. DESIGN.md was not edited in this phase |
| D-6E4-8 | Two page-head implementations (portal `h1.text-2xl` and `x-kitchen.page-head`) now match in size | Merge into one component in a later refactor phase |
| D-6E4-9 | The marker in pushed commit `b3b5d7c` (§2.1) | Leave history as is; the next commit removes it |
| D-6E4-10 | The 503 maintenance page loops its mascot float and two gears (stopped under reduced motion, no pause control) | Make the motion finite, like the other error pages. It is the page shown during deployments, so it is left for the owner to approve |

## 8. Roadmap status

| Item | Before | After |
|---|---|---|
| RM-19 typography | Not applied | **Applied** on every rendered page. Remaining: unrendered report views (D-6E4-6), D-6E4-1, D-6E4-2 |
| RM-09 touch targets | Partial | **Applied** on phones and touch screens. Remaining: recorded compact exceptions (D-6E4-4), real-device check |
| RM-17 public ticket pages | Partial | **Applied**. Safeguards unchanged (doc 41 §1.2) |
| Print views | Not reviewed | **Reviewed in print emulation**. Paper not verified |

## 9. Not verified

- Real phones, tablets, Mac and iOS devices, and the on-screen keyboard. A short owner pass is listed in doc 40 §5.
- Screen readers. Names, roles and headings were checked in the DOM, not with a screen reader.
- Paper. Nothing was printed (doc 41).
- Report views that need Quinos data.
- Full WCAG conformance is not claimed (doc 43).

## 10. Evidence

Copied to `storage/app/portal-quality-audit/phase6e4/` (git-ignored): the before and after aggregates, per-group metrics, touch probe, print probes and PDFs, source inventories, and selected screenshots. The render copies, screenshots and scratch tools stay in the session scratch area and are not part of the project.
