# 40. Phase 6E.4: mobile and touch-target acceptance (RM-09)

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `b3b5d7c`. **Status:** ready for owner review.

All results here come from emulation in headless Edge: viewport widths, device scale, `pointer: coarse` touch emulation, Windows scaling as device scale factor, and browser zoom as a narrower CSS viewport. No real phone or tablet was used. A short real-device pass is listed as an owner step in §5.

## 1. The rule

DESIGN.md asks for 44 px phone controls. The icon and the hit area are kept apart: icons keep their 16 to 20 px drawing, and the control box around them is what grows.

| Where | Rule | Source |
|---|---|---|
| Phones (below 640 px) and any touch screen | Every button and `role="button"` in the page content is at least 44 × 44 px. Fields and selects are 44 px tall. Button-styled links (rounded, with a display class) and page tabs (`gfs-tab`) are 44 px tall | `app.css`, components layer |
| Same | Button-styled links written as plain inline anchors (rounded and padded, no display class) become `inline-flex`, 44 px tall. A display utility on the element still wins | `app.css`, components layer |
| Touch screens of any width | A link or button that sets a compact desktop height (`min-h-9`, `sm:min-h-9`, `sm:min-h-0`) gets 44 px. This rule is unlayered so it beats those utilities. It only raises controls that already declare a minimum height | `app.css`, unlayered |
| Kitchen boards | Actions, tabs and the Investigate bill, Recovery, Exceptions and Order Investigation links are 44 px at every width, and 48 px on wall screens | `_board` partials |
| Desktop with a mouse | Compact sizes kept. Tables are not inflated | – |

Checkboxes, radios and switches keep their drawn size. Where they sit inside a `<label>`, the label is the target.

## 2. Phone measurements (179 shots at 320 to 430 px)

"Small" means narrower or shorter than 44 px. Links written inline inside a sentence, list item or table cell are not counted (WCAG 2.5.8 inline exception). "Crowded" is the WCAG 2.5.8 spacing test: a 24 px circle on an undersized target touches another target.

| Measure | Before | After |
|---|---|---|
| Targets measured | 6,564 | 6,569 |
| Small targets | 3,916 | **1,900** |
| Crowded pairs | 4 | 4 (routing overview, the same 4 mono code links) |
| Pages with horizontal overflow | 4 shots | **0** |

By page group, small targets before and after: Kitchen boards 590 → **2**, public tickets 87 → **0**, error pages 4 → **0**, portal pages 410 → 72, Kitchen pages 2,818 → 1,824, print previews 6 → 2, sign-in 1 → **0**.

What the 1,900 remaining are:

| Kind (by element class) | Count | Where | Decision |
|---|---|---|---|
| Green name links in lists and table rows (`font-medium text-green-700`) | 1,215 | Analytics, Exception Centre, investigations (9 pages) | Kept: desk lists; each row also has a 44 px action or a linked first cell |
| Small green row links (`text-xs font-medium text-green-700`) | 285 | Exception detail, Kitchen overview | Kept, same reason |
| Sortable column headers | 89 | Kitchen reports | Kept: table headers |
| Checkboxes drawn at 13 to 16 px | 114 | Email Reports and report schedule (56, inside labels), routing matrix rows (50, `aria-label`), Exception Centre and incident filters (8) | Kept: the label is the target where there is one; matrix: D-6E4-4 |
| Investigation evidence and fact links (mono codes, "raw", fact links 44 px tall but narrower) | 68 | Investigations | D-6E4-4 |
| Mono station code links | 54 | Routing overview | Kept; the 4 crowded pairs are here |
| Kitchen overview card links, exception row titles | 37 | Kitchen overview, exception detail | Kept |
| Rounded links 44 px tall but narrower than 44 px | 7 | Kitchen report pages | Kept |
| Sidebar logo link in the open drawer | 4 | Drawer | Kept: the Dashboard item below it is 44 px |
| Others, fewer than 4 each | 27 | Various | Kept |

Fixed in the last round (before this table was taken): Monitor settings threshold fields (26 to 55 px wide at every width, a pre-existing defect that cut off three-digit values; now 80 px, 128 px for selects; the table grows from 1,713 to 2,338 px and still scrolls inside its card), Report Cache tabs (34 → 44 px) and "Open report" links (16 → 44 px), Expo coordination exception links (16 → 44 px), the drawer's close button (36 → 44 px), the "Got it" button of the today's-report dialog (36 → 44 px), the 503 page buttons (38 → 44 px) and the sign-in page's "Need help? Submit a Support Ticket" link (15 → 44 px).

Overlapping boxes: 581 before, 667 after. All but one involve the fixed navigation chrome (sidebar, bottom bar) over scrolled content. The last one is the open "Today's report not yet available" dialog over the Summary Sales date field: a modal over its page, by design. The growth comes from the taller 44 px controls passing under the fixed bars; the bars reserve their own space, so nothing is hidden at the end of a page.

## 3. Touch tablets (`pointer: coarse`)

The headless shooter does not report `pointer: coarse`, so the touch rule was measured separately. Each page was loaded twice at a tablet width, once with a mouse and once with touch emulation. "Small" means under 44 px tall or under 24 px wide.

| Page | Width | Mouse: small / targets | Touch: small / targets | What remains on touch |
|---|---|---|---|---|
| Live Kitchen Monitor | 1024 | 15 / 313 | **0** / 313 | – |
| Expo | 1024 | 3 / 30 | **0** / 30 | – |
| Runner | 820 | 1 / 2 | **0** / 2 | – |
| Pass Collection | 820 | 2 / 10 | **0** / 10 | – |
| Recovery Centre | 1024 | 7 / 7 | **0** / 7 | – |
| Exception Centre | 820 | 52 / 56 | 29 / 56 | 28 links inside table cells, 1 checkbox inside its label |
| Order Investigation (186108) | 1024 | 173 / 173 | 148 / 173 | 108 "raw" evidence links, 32 links in table cells, 8 inline links in sentences |
| Routing matrix | 820 | 73 / 73 | 53 / 73 | 50 row checkboxes (`aria-label`), 3 checkboxes inside labels |
| Dashboard | 1024 | 13 / 13 | **0** / 13 | – |
| Sales | 820 | 5 / 6 | **0** / 6 | – |
| Email Reports | 1024 | 48 / 48 | 28 / 48 | 28 checkboxes inside their labels |
| Ticket submission | 820 | 1 / 9 | 1 / 9 | the off-screen honeypot field (not a control: `aria-hidden`, `tabindex="-1"`) |
| Monitor settings | 820 | 298 / 298 | **0** / 298 | – |
| Expo coordination | 820 | 10 / 35 | **0** / 35 | – |
| Report Cache | 1024 | 43 / 43 | 10 / 43 | 10 "policy" links inside sentences |

The last three rows were added with the final fixes (§2); the first twelve were measured again on the final build with identical results. Before the final touch fixes, the same probe found 14 small targets on Monitor, 13 on Expo, 2 on Runner, 2 on Pass Collection and 6 on Dashboard. Overlapping hit areas: 0 on every page, with a mouse and with touch. Horizontal page overflow: 0.

## 4. Priority controls

| Control (brief) | Result |
|---|---|
| Navigation | Header menu and theme buttons 44 × 44 below 1024 px (they were 36). Drawer close button 44 × 44 (was 36). Bottom bar items 60 px tall, pill items about 50 px. The pill's active surface now holds the whole label at 320 to 390 px (it used to cut "Dashboard") |
| Sidebar controls | Section toggles 32 px tall in the desktop sidebar (mouse). In the phone sheet the rows are 44 px |
| Dropdowns, date selection, filters, search | Fields, selects and buttons 44 px on phones and touch. The dashboard presets (Today to Last Month) and Reset were inline links of 26 to 38 px and are now 44 px |
| Pagination | Kitchen report pagination links are 44 px on phones and touch (new inline-link rule) |
| Table actions | Links in table cells keep their text size (WCAG 2.5.8 inline exception). Row action buttons are 44 px |
| Modal close | Covered by the button rule (44 × 44) |
| Export and print | Export buttons 44 px. Thermal toolbar 44 px |
| Kitchen acknowledgement, preparation, completion | 44 px (48 px on wall screens), unchanged sizes, now with readable labels |
| Collection and serving | 44 px. The Expo and Pass Collection "Order Investigation" link went from 20 to 44 px |
| Recovery | Recovery Centre actions 44 px, recovery document toolbar 44 px |
| Supervisor corrections | Supervisor tabs 44 px on phones and touch (36 px with a mouse on wide screens). Retry now 40 → 44 px |

## 5. Not verified, and owner steps

- **Real devices.** Ten minutes on one phone and one kitchen tablet: Monitor, Expo, Runner, Recovery, a dashboard filter, and the ticket form with the on-screen keyboard open.
- **On-screen keyboard.** Emulation cannot open it. The ticket form fields scroll normally and nothing is fixed over them (the phone bottom bar is not shown on the public pages).
- **Hidden controls.** None were found: page overflow is 0 and every control measured has a visible box. Controls that are hidden on purpose by breakpoint were not counted.
