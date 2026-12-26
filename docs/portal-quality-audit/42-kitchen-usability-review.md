# 42. Phase 6E.4: Kitchen usability review

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `b3b5d7c`. **Status:** ready for owner review.

This review covers every Kitchen page in the brief, read from seven roles. Phase 6E.4 is visual only. It changed no routing, matching, evidence, readiness, timing, permission or historical rule, and no PHP outside Blade templates (`git diff --stat -- app routes config database` is empty).

## 1. Method

- **Pages:** 72 rendered Kitchen pages (58 page routes plus the station and wall displays) from the synthetic seed database, with the 6E.3B session fingerprint stamped by the harness. Every page returned 200, except the 16 deliberate 403 checks of the restricted accounts.
- **Baseline:** the same pages rendered from the committed `HEAD` views (`VIEW_OVERRIDE`), so before and after differ only by the 6E.4 template and CSS changes.
- **Measurement:** 340 Kitchen screenshots in the 771-shot set (widths 320 to 3440 px, both themes, every navigation mode, 125% and 150% scaling, 200% zoom), plus a touch probe with `pointer: coarse` emulation at tablet widths. All of this is emulation in headless Edge, not real devices.
- **Content check:** the visible text of all 72 Kitchen pages was compared, before against after. The only differences are two added screen-reader headings ("Orders" on the boards, "Items" in the mobile routing matrix) and the "Calculated in N ms" timings. Every state label, count, evidence class and note is word for word the same.

## 2. The supervisor question

*"The kitchen ticket did not come out. Can a supervisor investigate it immediately, without opening the database?"*

Yes. The supervisor's route has not changed, and each step is now easier to read and to tap:

1. From the Live Kitchen Monitor, Expo, Pass Collection or Exception Centre card, **Investigate bill** opens Order Investigation for that bill. On boards the link is now 44 px tall at every width. It was 16 to 20 px, and on the Expo and Pass Collection cards it was an underlined word.
2. Order Investigation opens on the summary. Its fact labels (Bill, Table, Sales items, Kitchen records, Probable missing, Print requests) jump to their sections, and they are now 44 px tall on phones and touch screens.
3. Each line still shows the evidence chain in its own words: sale recorded, kitchen record observed, station acknowledgement, preparation, collection, serving, reprint requested, and "physical printing is not observable" (54 occurrences on bill 186108, unchanged).
4. Recovery, from the same card, still opens the Recovery Centre with the duplicate warning first. See `41` §3 for the printed ticket.

## 3. Roles

| Role | What they need | Result after 6E.4 |
|---|---|---|
| **Cook** (station display, wall screen) | Item and quantity first, modifiers readable, table and waiting time distinct | Card heads (table) 18 px (20 to 24 px on wall screens), item lines 16 px (18 to 20 px), modifiers and instructions 13 px (16 px), metadata 12 px (14 px). Text below 11 px on the boards: **1,234 → 5** elements. Status tabs 44 px (48 px on wall screens). The active tab now shows its border and weight (the inline style had hidden both). |
| **Supervisor** (Monitor, Expo coordination, Exception Centre) | Find the late or missing order, open it, act | Station filter tabs, Monitor settings and the station-view links are 44 px on phones and touch screens. Exception codes stay at 11 px (mono identifiers, recorded exception) and the rest of the exception text is 12 px. |
| **Runner** (Runner page, phone) | Collect and serve without mis-taps | Every runner action was already 44 px or more. Retry now went from 40 to 44 px, and the Pass collection link went from 36 to 44 px on touch. Overlapping targets: 0. |
| **Cashier** (Pass collection, display) | See what is ready and released | Group-by and state buttons are 44 px. "Investigate bill" and "Order Investigation" are 44 px. Released and not-released wording unchanged. |
| **Manager** (Overview, Analytics, Reports) | Read the figures and the definitions | KPI labels, hints and table text 12 px (were 10 to 11 px). Badges 11 px. Figures, definitions and charts unchanged. |
| **Investigator** (Order Investigation, raw evidence) | Read every evidence line and open raw rows | Evidence lines (`.k-ev`) went from 11 to 12 px. The "raw" links stay 18 px tall (recorded exception, §5). |
| **Display-only user** (wall screens) | Read from across the kitchen, no controls to hit by accident | Counts grid 4 × 2 below 1024 px (it was 8 across, and "Cancellations" was cut on 720 px screens at 200% zoom). Page overflow on displays: 1 → 0 shots. |

## 4. Distinctions kept

| Distinction | Where it shows | Changed in 6E.4? |
|---|---|---|
| Sale recorded / kitchen record observed / station acknowledgement / preparation / collection / serving | Investigation timeline, journey, board chips | Text unchanged; sizes only |
| Reprint requested vs physical printing not observable | Investigation, recovery documents | Unchanged |
| **Observation only** vs **cancelled** | Observation only is a labelled grey chip on each card and a mode in the page header. Cancelled is a separate tab, count and line state with "VOID" in words | Unchanged. The chip stays 11 px; the line text around it is larger |
| Routing uncertain / sent while monitoring was interrupted | Amber and grey chips with words | Unchanged |
| Not assigned to a station | Red chip with words | Unchanged |

No colour carries meaning alone on these pages: every chip has its word. The probe also counts small unlabelled round dots (516 → 510 across all 771 shots). It does not check whether a word sits beside a dot. In the Kitchen screenshots reviewed by eye, the dots are the station filter dots beside each station name and the indicator beside "Live".

## 5. Exceptions and remaining findings

| Item | Decision | Reason |
|---|---|---|
| Status chips, count badges and exception codes at 11 px | Kept | DESIGN.md allows 11 px for compact badges. Each sits beside larger text that carries the same fact |
| Investigation "raw" links (108 on bill 186108) 18 px tall | Kept, recorded | Permission-restricted desk tool inside dense evidence lines. 44 px would add about 2,800 px of scroll on a touch screen, and 24 px would overlap the neighbouring line. Revisit if investigators work on tablets |
| Routing matrix row checkboxes 13 px (50, `aria-label`) | Kept, recorded | Bulk drafting is desk work. Each row is about 40 px tall, which meets the WCAG 2.5.8 spacing alternative. Wrapping them in labels is a markup change for a later phase |
| Exception and investigation links inside table cells | Kept | WCAG 2.5.8 inline exception. Each row's first cell also links |
| Sidebar item labels can be cut at 1440 px ("Live Kitchen Monit...") | Recorded, not changed | Pre-existing. The link keeps its full accessible name. Group labels now wrap (§6 of `38`); item labels need the same decision for the rail width |

## 6. Density

Measured on the same shots before and after (Kitchen boards: Monitor, Expo, Pass Collection, Runner and the wall displays, 139 shots; other Kitchen pages, 201 shots):

| Measure | Kitchen boards before | after | Kitchen pages before | after |
|---|---|---|---|---|
| Text below 12 px | 48.6% | **16.8%** | 60.1% | **12.5%** |
| Text below 11 px (elements) | 1,234 | **5** | 3,731 | **15** |
| Phone targets under 44 px | 590 | **2** | 2,818 | 1,824 |
| Order cards fully in view (average per screen) | 1.63 | 1.57 | – | – |
| Page height (average, px) | 1,204 | 1,245 (+3.4%) | 1,112 | 995 (-11%) |
| Truncated text elements | 174 | 87 | 409 | 267 |
| Pages with horizontal overflow | 1 | 0 | 3 | 0 |
| Heading levels skipped | 30 | 0 | 2 | 0 |

The boards show slightly fewer complete order cards per screen (1.63 to 1.57) because item names, quantities and modifiers are larger; boards grew 3.4% taller on average. Kitchen pages became 11% shorter on average; the cause was not isolated page by page. Cut-off text fell by half on the boards and by a third on the other pages. The remaining text below 12 px on the boards is the 11 px chips on the order cards (status, workflow mode, observation only, instruction), the navigation count badges and the phone bottom bar labels (11 px, about 10.4 px below 360 px). Nothing was shrunk to fit more orders.
