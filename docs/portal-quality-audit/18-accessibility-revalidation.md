# 18. Accessibility revalidation (Phase 6E.2: RM-10, RM-11, RM-12, RM-15)

**What this covers:**

- the component contrast fixes (RM-12);
- the layout and form fixes (RM-10, RM-11);
- the header titles (RM-15);
- the repeated 627-shot probe and the 405-shot comparison;
- the reconciliation of the doc 15 totals.

The historical documents `06` and `15` are unchanged.

- **Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, HEAD `124e9d5`, uncommitted.
- **Method:** the same headless Edge harness as `15` (`shoot6e.mjs`, isolated renders served by a scratch router), with the probe extended in three ways:
  - it lists up to 80 failing pairs per shot instead of 8, so totals reconcile without truncation;
  - it records computed font sizes;
  - it counts top-level `header` landmarks and the skip link.

  Emulation only: no real devices and no real screen readers.

## 1. RM-12: component contrast

Ratios computed with the WCAG formula (`qa/cr.py`), on the colours the probe measured. "Both themes" means the class is remapped in `theme-dark.css`, or the surface keeps one colour in both themes.

| `15` §4 case | Before | Fix | After |
|---|---|---|---|
| Info-blue method badge (Page Logs "GET") | `#427B91` on `#F1F7F9`, 10 px: 4.34 | `text-[11px] text-blue-700` | 5.82 |
| Ochre status badge (Page Logs "403") | `#946A27` on `#F7ECD3`, 10 px: 4.11 | `text-[11px] text-amber-800` | 5.85 |
| Red "Logout" in the sidebar | `#B4533C` on `#EFF1E8`: 4.34 | `#A64B36` (= `--gfs-status-bad`) in `navigation.css`; dark `#E39A86` unchanged | 5.00 light; 6.62 dark |
| Captions on the forest KPI card | `text-green-400/70` (`#84A275`) on `#30553A`: 2.99; white at 40–60 %: 2.77–4.22 | Labels `text-green-200`; small values `text-green-300`; negatives on the card `text-red-200`; sub-captions white at 70–80 % | 6.08; 5.20; 5.23; 5.11–6.11 (forest stays forest in dark) |
| QRIS and other ochre badges on `amber-100` | `#946A27` on `#F7ECD3`: 4.11 | `text-amber-800` on every `bg-amber-100` badge (views, `Ticket` and `StockCount` badge maps) | 5.85 |
| Red negative amounts (`text-red-500`) | `#B85A43` on cream 4.39–4.49; dark `#CC7660` 3.66–4.12 | `text-red-600` on text (icons unchanged) | light 5.59 on `#FEFDF6`, 4.99 on `#EEF1E7`; dark `#E09E8C` 6.09 / 5.46 |
| `gray-400` labels and `gray-300` dashes (sales detail) | `#9AA294` on white: 2.63 | `text-gray-500` (`sales/receipt.blade.php`) | 5.18 on white, 4.85 on `#F7F8F3`; dark `#9DAA99` |
| White on the amber dialog button ("Got it") | `#FFFFFF` on `#C4953E`: 2.72 | Fixed dark ink `#1F2A1F` (the fill stays amber in dark) | 5.48; 4.61 on hover |
| Mobile pill label | Probe: `#FFFFFF` on `#F5F7EF`, 1.08 | **Not a defect: a probe limitation.** The active pill is drawn by a `::before` pseudo-element (`#30553A`) that the probe cannot see. The screenshot shows white on forest. | 8.45 as rendered |
| Ochre 18 px figure on Support Tickets | `#B88632` on `#FCF7EC`: 3.03; blue `#427B91` on `#F1F7F9` 18 px bold: 4.34 | `text-amber-800`, `text-blue-700` | 6.42; 5.82 |

**Also fixed (same components, found while fixing):**

- **Dark pagination links (new defect, reclassified).** `15` listed 37 "disabled pagination" elements as exempt. Only one of them ("« Previous") was disabled. The other 36 were active links ("2", "Next »") and the current page.
  - The cause: Laravel's stock pagination view uses `dark:text-gray-300`, and the portal's inverted dark scale turns that into dark text on a dark card (1.46–1.87:1).
  - Fix: a project copy of the view (`resources/views/vendor/pagination/tailwind.blade.php`) without `dark:` variants. The project's remap now applies: links `#B9C5B6` on `#263126` 7.57; current page 5.19.
  - The light-mode hover colour `gray-400` (2.63) became `gray-700`.
- **Other small text on the forest card** in the same reports: `text-green-400` values at 14–16 px bold (4.37, not large text) → `text-green-300`; `text-red-400` (2.55) → `text-red-200`. The cases with 20 px+ bold values stay `text-green-400` (large text, 4.37 > 3).
- **Ochre amounts (`text-amber-600`, new in the rescan).** `#B88632` is 3.10 on `#FCFAF5` and 3.23 on white. The rescan caught it on Summary Sales (No-sales amounts and total: 4 elements, 2 shots); `15` most likely held these among its 13 unlisted pairs. The class was also a text colour on 11 other views whose renders did not trigger it: Daily Item Count, Item Engineering (summary pills and lines), Menu Cost Alerts (detail and preview), Opening Day, Sales (overpaid balance), Report Schedule, Stock stats, and the Summary Sales AR figures. All became `text-amber-800`: 6.58 on `#FCFAF5`, 6.00 on `#EEF1E7`, dark `#EFD9A9` 9.79 on the card. Icons keep `amber-600` (graphics, not text).
- `text-red-400` on light surfaces in the same reports was left for RM-19: it appears only at 9–10 px with a sign, inside rows that already carry the amount. It is listed in §5.

**Manual review** (the probe cannot judge text over an image or a gradient):

| Case | Judgement |
|---|---|
| Welcome greeting card (forest gradient) | **Failed, fixed.** Measured from the screenshot pixels: "Logged in as" and the role at white 40 % were 2.57:1 on the lighter corner of the gradient (`#365E41`); the subtitle at white 50 % was 4.2:1; the date at `green-400` 80 % was 4.63:1. Now the date is `text-green-300` and the subtitle, "Logged in as" and role are white 80 %: **5.29–7.47:1** measured after the change, light and dark (the card is the same in both). The greeting name stays `green-400` (26 px, large text, 5.7:1). |
| Login page over the photo | **Failed, fixed.** The card tint was cream at 13 % over a bright photo: every line measured **1.4–2.2:1**, including the white "Username" label (1.64) and "GFS Portal" (2.24). The tint is now dark forest at 72 % (the blur still shows the photo), labels are white 85 %, secondary lines white 70–80 %, placeholders white 75 %. Measured after: **5.05–9.62:1** at 1440 px; the phone layout reads the same. The `prefers-reduced-transparency` fallback is unchanged. |
| "Send Email" and "Create Schedule" gradient buttons | **Pass.** One gradient on seven buttons (Send Email, Create Schedule, Save Settings on Cost Alert, Upload and Add Station on Printer Settings): `#527C42` → `#30553A`. White measures **5.05:1** at the lighter end and 8.45:1 at the darker, from the pixels. **Found beside them and fixed:** the logo file picker on Printer Settings had a white "Choose File" label with no fill (1.0:1, invisible): its inline `file:background` rule is not valid CSS. It now has a forest fill: 8.45:1, light and dark. |
| Frosted (glass) surfaces | **Pass after the login fix.** The login card was the only frosted surface with text over a photo (above). The header and dialog surfaces are frosted over the portal's own flat backgrounds, and the probe measures them (no failures). **Also fixed, same family:** the receipt page header (`sales/receipt`) over its forest gradient. "Official Sales Receipt" at white 50 % measured 4.01:1 and the "Invoice #…" pill (`#A8C38E` on its tint) 3.63:1. Now white 85 % (8.21) and `#E5EEDB` (5.88). |

## 2. RM-10 and RM-11: layouts and forms

| Item | Before | After | Evidence |
|---|---|---|---|
| Page language | `lang="id"` on `layouts/app` and `layouts/error` | `lang="en"`; login was already English | `NavigationTest`, `InvestigationSummaryPageTest` |
| Header date | `id-ID` ("Kam, 10 Des 2026, 10.00.00") | `en-GB` in `Asia/Jakarta` ("Thu, 10 Dec 2026, 10:00:00"), "WIB · Asia/Jakarta" label kept. Currency and numbers stay Indonesian (`id-ID`). | Node check of the formatter |
| Skip link | None; content after 10+ Tab stops | "Skip to main content" is the first Tab stop, visible on focus (white on forest, 8.45 / 6.78), and goes to `main#main-content` | `InvestigationSummaryPageTest`; probe `skip_link` |
| Header landmark | A `header` inside a `header` (two banners) | One: the wrapper is a `div`. The first rescan still counted two: the navigation dialog's head was a `header`, which becomes a second banner while the dialog is open. It is now a `div` too. | Probe `banners` |
| Page heading | Change Password had no `h1` (its title was an `h2`) | `h1`, same style | Probe `h1` count |
| Navigation panel heading (A11Y-07) | `h2` "Navigation appearance" in the outline | Already inside a closed native `<dialog>`, so not in the page outline. No change needed. | Probe heading lists |
| Login | Labels without `for`; inputs without `id`; error not announced | `for`/`id`; the error is `role="alert"`; after a refused sign-in, focus is on the username with `aria-invalid` and `aria-describedby`; `main` landmark; decorative icons `aria-hidden` | `FormAccessibilityTest` |
| Public ticket form | Labels not tied to fields; **no visible focus indicator** (`focus:outline-none` overrode the global ring) | `for`/`id` on all six fields; a visible focus ring (`#A8C38E`, 7.14:1 on the card); after a refused submission the error list is `role="alert"` and focus goes to the first invalid field | `FormAccessibilityTest` |
| Ticket status lookup | Labelled; errors not tied to fields; no focus ring | Errors in `#status-errors`, tied by `aria-describedby`; focus returns to the field to change; visible focus ring | `TicketRateLimitTest` (unchanged, passing) |
| Search and filter fields | Placeholder only (Staff, Security, Support Tickets, Stock) | `sr-only` labels on search fields; `aria-label` on filter selects; `type="search"` | Probe `unlabeled` |
| Settings and report forms | Visible labels not tied (Email Reports, Cost Alert, Printer) | `for`/`id` on every field, including the logo upload | Probe `unlabeled` |
| Focus rings removed | `focus:outline-none` with no replacement on Support Tickets and Stock filters | Removed, so the global ring applies | Code inspection |
| Kitchen search | Find bill: label, hint, error and focus (see `17`) | – | `InvestigationSummaryPageTest` |

**Keyboard and zoom** (headless Edge, real Tab key presses; no screen reader):

- **Keyboard:** on 29 shots (portal shell, Welcome, Sales, a bill investigation, the Monitor, the Exception Centre, Missing Records, Security settings, Email Reports, login, both public ticket pages, a station screen, and every error page), the probe pressed Tab through the first focusable elements and read the focus indicator. **191 of 191 focus stops showed a visible indicator.** On the portal shell the first stop is "Skip to main content"; on the error pages it is "Back to portal". After a refused login or ticket submission, focus is on the first invalid field (`FormAccessibilityTest`).
- **200 % zoom and reflow:** a 1440 px window at 200 % is a 720 CSS px viewport; 1280 px at 400 % is 320 CSS px. The rescan covers 320 (28 shots), 360, 390, 430, 768 and 1024 px. **No horizontal page overflow at any width.** Navigation becomes the drawer or bottom bar below 768 px. Wide tables scroll inside their own container: 56 such elements, the same as 6E.1. Zoom is not blocked (no `user-scalable=no` or `maximum-scale=1` on any page).
- **Not tested:** real screen readers; browser zoom in a desktop window, as opposed to emulated widths.

## 3. RM-15: header and tab titles

- **Fallback order:**
  1. the route's entry in `partials/header.blade.php`;
  2. the controller's `$title`;
  3. the page's own heading, published by `<x-kitchen.page-head>`.
- The tab title follows the same order.
- **Before:** Kitchen pages missing from the route map showed "Dashboard" in the header, because the header read only that map (19 rendered pages, listed under Evidence). So did the new Find bill page. Those whose controller passes no `$title` (Recovery Centre, Station history, Find bill) also had the generic portal name as the tab title.
- **After:** each shows its own heading. No route was added to the map, so there is still one map.
- **Sidebar:** "Find bill" results keep Order Investigation active (`NavigationMenu` `also` list).
- **Evidence:**
  - the test `test_a_page_without_a_route_title_takes_its_own_heading_in_the_header_and_the_tab`;
  - the rendered Kitchen pages (66 per set, the same masked copy). In the 6E.1 set, 19 pages showed "Dashboard" in the header: Expo and Expo screen, Pass collection and its screen, Expo coordination, Runner, Station history, Recovery Centre, Kitchen Reports, its four report pages, and six Order Journey detail pages. Station history and Recovery Centre also had the generic tab title "GFS Portal — Gundaling Farmstead Portal". **In the 6E.2 set: none.** Every page shows its own heading, and its tab title is "<heading> — GFS Portal".
  - On the portal set (63 pages), only the Dashboard says "Dashboard", which is its real title.
- **Restricted accounts:** a station-restricted monitor account gets 403 on both the summary and Find bill (`test_a_station_restricted_monitor_account_reaches_neither_the_summary_nor_find_bill`); the sidebar shows only what the account can open (`NavigationTest`, unchanged).

## 4. The 627-shot rescan and the 405-shot comparison

**Shots:** the same 627-shot list as `15`:

- 14 widths, 320 to 3440 px;
- light (519) and dark (108);
- the default and every desktop navigation layout, the drawer and the bottom bar;
- the wall displays at 1024 × 768 and 1920 × 1080.

They were rendered from the 6E.2 code on the same masked copy and taken in four parallel runs. The first run was discarded because of a harness fault (`16` Part L), and the figures below come from the second. Six shots (receipt and Printer Settings) were retaken after the last two fixes and replace their earlier entries.

**Totals:**

| Measure | 6E (before) | 6E.1 | 6E.2 |
|---|---|---|---|
| Same 405 shots: text elements below AA | 38,770 of 137,970 (28.1 %) | 967 of 154,852 (0.62 %) | **227 of 146,403 (0.16 %)** |
| All 627 shots: text elements below AA | – | 1,142 of 168,775 (0.68 %) | **392 of 160,274 (0.24 %)** |
| Form fields without a label (627) | – | 147 | **0** |
| Controls without an accessible name | 0 | 0 | 0 |
| Images without `alt` | 0 | 0 | 0 |
| Horizontal page overflow | 0 | 0 | 0 |
| Shots with two banner landmarks | – | not measured | **0** (1 on all 429 shots with a header) |
| Shell shots with the skip link | 0 | 0 | **353 of 353** |
| `lang` | `id` on the shell | `id` on the shell | `en` on 621 shots; `id` only on the 6 print-view shots |

Every failing pair is listed this time (at most 80 per shot, and no shot reached 80), so 392 is the exact sum of the listed elements.

The number of checked elements is lower than in 6E.1 only on the bill investigation pages (−24 to −4,620 per page): the evidence and badge markup is now one element where it used to be several. Every other page differs by fewer than 120.

**The 392, by cause.** Repeated screenshots of one component count once.

| Classification | Elements | Shots | Components | Details |
|---|---|---|---|---|
| **Confirmed failures in the 6E.2 scope (RM-12)** | **0** | 0 | 0 | Every `15` §4 component case and the cases found during 6E.2 pass. |
| **Confirmed failures, future work** | 284 | 62 | 2 | 1) The `layouts/error` dark frame on the public ticket pages and the 503 footer: 191 elements, 56 shots, 10 colour pairs (2.64–4.39:1). **RM-17.** 2) The print views (receipt print, print summary): 93 elements, 6 shots, 6 pairs (`#777`, `#999`, `#AAA` at 8–10 px, and the green print button 2.28:1). **The print pass.** Both counts equal `15` after the §5 correction (191 and 93). |
| **Manual review (the probe cannot see the background)** | 108 | 29 | 5 | Welcome greeting card (78 elements), receipt header (9), login card (9; the probe guesses the photo as one flat colour), the forest gradient button on four pages (10), the mobile pill (2; a `::before` pseudo-element). **All five measured from the pixels and pass** (table in §1). |
| **Exempt inactive controls** | 0 | 0 | 0 | The probe skips disabled elements. The 37 "disabled pagination" elements in `15` were mostly active links. They are fixed and no longer fail. |

**By component, all 627 shots** (the `15` §4 rows, 6E.1 → 6E.2): info badge 202 → 0; Logout 151 → 0; forest card captions 93 → 0; ochre badges 77 → 0; red amounts 68 → 0; grey sales labels 66 → 0; dark pagination 37 → 0; "Got it" 17 → 0; single cases 4 → 2 (the 2 left are the mobile pill, a probe limitation). The `layouts/error` frame and the print views are unchanged (RM-17, print pass). The over-image cases are reclassified from "manual review, unverified" to "measured, pass".

## 5. Reconciling the doc 15 totals

`15` reported **1,142** elements below AA across 627 shots, while the rows of its §4 table sum to **1,127**. The 15 elements are explained as follows, without changing `15`:

| Part | Elements | Explanation |
|---|---|---|
| §4 rows as published | 1,127 | – |
| Under-count in the `layouts/error` row | 2 | Classifying every stored entry with explicit rules gives 191 elements in 56 shots for that row; `15` printed 189 in 54. Every other row matches exactly (info badge 202, Logout 151, over-image 106, forest 93, print 93, ochre 77, red 68, gray 66, pagination 37, login 24, "Got it" 17, single cases 4). |
| Not listed in the stored report | 13 | The 6E.1 probe kept only the 8 most frequent failing pairs per shot. Six shots had more (summary-sales 1440 light, 390 light, 1440 dark; sales-3001 1440 light, 390 light, 1440 dark): 13 pair kinds, 13 elements, were counted in the total but never listed. From the pages, they are most likely more red amounts and grey labels, but the stored data cannot prove it. |
| **Total** | **1,142** | 1,127 + 2 + 13 |

The 6E.2 probe lists up to 80 pairs per shot, so the 6E.2 totals in §4 reconcile exactly.

## 6. Remaining accessibility findings

Open after 6E.2. None is in the 6E.2 scope, and each needs its own approval.

| Finding | Evidence | Belongs to |
|---|---|---|
| `layouts/error` dark frame (public ticket pages, ticket confirmation, the 503 footer): 10 colour pairs at 2.64–4.39:1 | 191 elements, 56 shots (§4) | **RM-17** |
| Print views: fixed print greys at 8–10 px, the green print button (2.28:1), `lang="id"`, no `h1` | 93 elements, 6 shots | **Print pass** (P3) |
| Monitor cards and wall displays jump from `h1` to `h3` (card titles with no `h2` between) | 19 shots; the same 19 in 6E.1 | RM-10 follow-up (P3) |
| Text below 12 px: 53.6 % of all text, mostly 11 px Kitchen tables; 10 px sidebar counts and captions; `text-red-400` signs at 9–10 px | `DESIGN.md`, measured typography | **RM-19** |
| Phone touch targets below 44 px: 3,916 in the phone shots (3,846 in 6E.1). The difference is on the bill pages: the summary's section links and the direct-payment badges. | Probe `small_targets` | **RM-09** |
| Colour-only status dots without a text label, as counted by the probe (516; mostly Page Logs and Report Cache). The probe cannot tell whether a text label sits next to the dot, so this count is not a confirmed defect. | Probe `colour_only_dots` | Review with RM-09 |
| Login: the "Sign in" button's forest fill now sits on a dark card, so its edge is less distinct. Its label is 8.45:1 and it keeps its light border, so it is still identifiable. A visual change for the owner to look at. | Screenshots `D-x-login-*` | Owner review |
| Not tested: real screen readers, real phones and tablets, browser zoom in a desktop window | – | – |

**WCAG 2.2 AA compliance is not claimed.** The probe checks contrast, names, labels, landmarks, headings, overflow and focus visibility. It does not check everything AA requires.
