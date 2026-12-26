# 43. Phase 6E.4: accessibility and AntiSlop revalidation

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `b3b5d7c`. **Status:** ready for owner review.

This is a revalidation of the existing Farmstead design (DESIGN.md) after Phase 6E.4, not a new design. It does not claim WCAG conformance. Automated screenshots and DOM probes find many defects, but they are not acceptance on their own: the owner steps in doc 40 §5 and §6 below still apply.

## 1. Method

- **Set:** 771 shots before and after, the same list both times: 627 base pages (portal, Kitchen pages and boards, wall displays, sign-in, public tickets, error pages, print previews) plus dark theme, landscape, 125% and 150% Windows scaling (device scale), and 200% browser zoom variants. Widths 320, 360, 390, 430, 720, 768, 820, 844, 1024, 1093, 1280, 1366, 1440, 1536, 1920, 2560 and 3440 px. Navigation: the seven desktop modes (classic, expanding, floating, overlay, push, rail, reveal) closed and open, the three phone modes (drawer, bottom bar, pill), and both menu layouts (accordion, two-level).
- **Browser:** headless Edge (Chromium), `--force-prefers-reduced-motion`. Emulation only: no real device, no screen reader.
- **Probe per shot:** computed font sizes by role, page overflow, element overflow and truncation, hit-area sizes on phones, overlapping and crowded targets, text contrast against the resolved background, heading order, a single h1, landmarks, `lang`, accessible names of controls, labels of fields, `alt` on images, duplicate ids, zoom blocking, colour-only status dots, and JavaScript errors. On 29 shots the probe also pressed Tab through the page and recorded each focus stop.
- **Separate probes:** touch emulation (`pointer: coarse`, doc 40 §3) and print emulation (doc 41).
- **Data:** synthetic seed, rendered on isolated SQLite. Long Indonesian item and staff names, large currency values, empty and populated tables, restricted accounts and validation errors are in the seed or the render list.

## 2. Results

| Check (771 shots) | Before | After |
|---|---|---|
| Pages with horizontal overflow | 4 shots | **0** |
| Text below 12 px | 52.9% | **12.9%** |
| Text below 11 px | 8,060 elements | **317** (doc 39 §3) |
| Text flagged below AA contrast | 668 elements | **129**, all verified false positives (§4) |
| Phone targets under 44 px | 3,916 of 6,564 | **1,900** of 6,569 (doc 40 §2) |
| Crowded phone target pairs (WCAG 2.5.8 spacing) | 4 | 4 |
| Overlapping boxes | 581 | 667 (§6) |
| Heading levels skipped | 32 shots | **0** |
| Not exactly one h1 | 18 shots | **0** |
| Controls without an accessible name | 0 | 0 |
| Fields without a label | 0 | 0 |
| Images without `alt` | 0 | 0 |
| Duplicate ids, zoom blocked, missing `lang` | 0 | 0 |
| JavaScript errors | 0 | 0 |
| Colour-only status dots (probe flag) | 516 | 510 (§6) |
| Truncated text elements | 1,219 | 943 |

By condition, after: dark theme 131 shots, overflow 0, contrast flags 0; landscape, 125% and 150% scaling and 200% zoom, 24 to 25 shots each, overflow 0. Their 6 contrast flags each are the welcome hero (§4).

## 3. AntiSlop rule-by-rule (scoped to this phase)

Direction: DESIGN.md (Farmstead identity: forest, sage and cream, Sora, restrained glass, the navigation modes). Dials as declared there: ENERGY 1, RHYTHM 1, MOTION 1 for working screens.

| Rule | Result | Evidence |
|---|---|---|
| R-02 em dash | PASS for new copy | No em dash in new UI copy or these documents. 19 changed lines still carry a pre-existing em-dash character (U+2014): 14 placeholders for empty values, the simulation banner ("SIMULATION", 4 views) and the board's "VOID" cancellation line. Only classes changed on those lines; the same 19 appear on the removed side. Rewording them is a copy change left for a later pass |
| R-03 mobile | PASS on the measured set | Page overflow 0 of 771 shots (4 before); phone targets in doc 40; navigation reflows into drawer, bottom bar or pill |
| R-17, R-36, R-38 numbers and claims | PASS | No figures added. All numbers in docs 38 to 43 are measured; unmeasured items say so |
| R-23 assets | PASS | No new logo, image or person. Brand assets unchanged |
| R-24 navigation | PASS | No navigation item added or removed |
| R-25 contrast | PASS on the measured set, with verified probe false positives | §4 |
| R-26 controls | PASS | No control added or removed. The thermal "Open print dialog" button opens the print dialog; report-preparing "Check now" reloads; ticket forms post as before |
| R-27 states | PASS | Empty, loading and error states unchanged; ticket refusal, mismatch, forgotten and unavailable states rendered (doc 41 §1.1) |
| R-32 keyboard | PASS on the 29 recorded pages | §5 |
| R-33 patch scripts | PASS | Every UI change was made in the source with the editor. The scratch probe tools are not UI source |
| R-34 themes | PASS | 131 dark shots: overflow 0, contrast flags 0, below-12 share as in light. No `dark:` utility added |
| R-35 verify | PASS | Build, suite, simulators, renders and probes run (doc 38 §3). Browser-only: no real device |
| R-39 semantics and affordances | PASS on the measured set | Unnamed controls 0, unlabeled fields 0, images without `alt` 0, duplicate ids 0, zoom blocked 0, `lang` on every page, exactly one h1 on every page, heading skips 0 |
| R-40 media | PASS for changed media | The report-preparing mascot, the 503 mascot and the sidebar logo now carry `width` and `height` |
| R-01 gradients | Kept, purpose recorded | Welcome hero and the gradient action buttons are pre-existing brand treatments (DESIGN.md). The report-preparing button became the solid forest button |
| R-10 glass | Kept, purpose recorded | Header, sidebar, bottom bar and the login card only (DESIGN.md glass override). No glass added |
| R-11 radius | Changed once | Pill navigation active item: 18 px radius instead of a capsule, so a bold label fits |
| R-12 shadow | Reduced | One `shadow-lg` fewer and the report-preparing mascot's large drop shadow removed. No shadow added |
| R-19 motion | PASS for the pages changed, one pre-existing exception | The report-preparing mascot float and the error-frame loops removed; no new motion. **Exception:** the self-contained 503 maintenance page still floats its mascot and spins two gears without end. Both stop under reduced motion, but there is no pause control (R-39 asks for one past 5 s). Not changed here: D-6E4-10 |
| R-04 icons and emoji | PASS | Decorative emoji removed from the thermal toolbar ("🖨 Print" → "Open print dialog") and the sign-in help link ("🎫 Need help?" → "Need help?"). No icon added. The ticket-assigned email keeps its emoji: mail templates were out of scope |
| R-06 typography | PASS | Sora kept; type scale per DESIGN.md (doc 39). Uppercase labels kept at 11 px with existing tracking; no new monospace headings |
| R-09 badges | PASS | Badges carry real status (count, state, source). 10 px badges raised to 11 px |
| R-29 palette | PASS | No new colour. One green moved to a darker existing shade (#15803D) for contrast |

Liveliness and identity are DESIGN.md's and unchanged: one focal point per screen (the page title or the live board), forest as the single accent, the Farmstead brand mark.

## 4. Contrast

| Measure | Before | After |
|---|---|---|
| Text elements flagged below AA | 668 | 129 |
| Sign-in | 27 | 0 |
| Public tickets | 219 | 0 |
| Error pages | 14 | 0 |
| Print previews (screen) | 288 | 9 |
| Dark theme | 0 | 0 |

The 129 remaining flags were each checked. They are probe false positives: the probe resolves the background to the nearest solid colour and does not see gradient or pseudo-element backgrounds (it reports white text "on" the cream page behind the button).

| Where | Flags | Real pair | Ratio |
|---|---|---|---|
| Welcome hero (gradient on forest) | 108 | date #BDD2A7 on #30553A; large heading #A8C38E on #30553A | 5.20; 3.51 (large text) |
| A4 sales receipt banner (screen only; print is black on white) | 9 | #E5EEDB on #30553A | 7.07 |
| Gradient action buttons (Email Reports, printer settings, cost alert settings, new report schedule) | 10 | white on #527C42 (lightest stop) | 4.86 |
| Pill navigation active label | 2 | white on the forest `::before` surface | ≥ 6.1 |

New and changed pairs are listed with their ratios in doc 39 §7.

## 5. Keyboard and focus

On the 29 recorded pages (dashboard, sales, welcome, Monitor, Exception Centre, an investigation, a Kitchen report, Email Reports, Security, sign-in, the public ticket form and status page, and every error page), the probe pressed Tab from the top:

- 191 focus stops recorded. **191 of 191** were visible and showed a focus indicator (outline or ring) under `:focus-visible`.
- On the 11 staff pages with navigation, the first stop is "Skip to main content". The public and error frames have only a few links and no skip link, as before.
- The 37 empty records are the tab cycle running out on short pages (error pages have one or two links), not lost focus.
- No page trapped focus: on every recorded page Tab either moved on or reached the end of the page.

Not checked here: whether the focus order matches the visual order on every page (spot checks only), Escape on dialogs (no dialog changed in this phase), and screen reader output.

## 6. Remaining findings and exceptions

| Item | Status |
|---|---|
| Badges and chips at 11 px | Exception by design (DESIGN.md floor) |
| Phone bottom bar labels at 11 px, about 10.4 px below 360 px | Exception, recorded in `navigation.css` (five labels across; the link carries the name) |
| 58 mm recovery ticket metadata at 9 px | Exception (doc 41 §2.3) |
| Compact touch exceptions: investigation "raw" links, routing matrix row checkboxes, links in table cells | Recorded (doc 40 §3, doc 42 §5, D-6E4-4) |
| Overlapping boxes (667 after, 581 before) | 439 of the 440 recorded examples involve the fixed navigation chrome (sidebar or bottom bar) over scrolled content, which is how a fixed bar works; taller 44 px controls pass under it more often. The other one is the open "Today's report not yet available" dialog over the Summary Sales date field: a modal over its page, by design |
| Colour-only status dots (516 → 510) | The probe flags every small coloured dot without its own text; it cannot see a word or count placed beside the dot. Not checked one by one. Recorded, unchanged by this phase |
| Truncated text (1,219 → 943) | Mostly long names in fixed-width table cells, chips and sidebar items. Not checked one by one. Sidebar items: D-6E4-5 |
| 503 maintenance page: endless mascot float and spinning gears | Pre-existing; stops under reduced motion; no pause control (D-6E4-10). The `.float` animation class in `app.css` is not used by any page |
| Report views that need Quinos data | Not measured (D-6E4-6) |
| Real devices, iOS field zoom, on-screen keyboard, screen readers, paper | Not verified (doc 38 §9) |

## 7. Screenshots

Before and after pairs are in `storage/app/portal-quality-audit/phase6e4/screenshots/` (git-ignored), named `<shot>-before.png` and `<shot>-after.png`: dashboard, Expo, sign-in, the public ticket form, the welcome page, the pill navigation, Monitor settings and Report Cache at 390 px; the Live Kitchen Monitor at 1024 px; and the 80 mm receipt in print emulation (`print-receipt-80mm-*`). The full before and after probe reports (771 shots each) are in `data/`.
