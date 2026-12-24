# 05. Responsive and navigation audit

## Method

- **Browser:** headless Microsoft Edge driven over the DevTools protocol (`shoot6e.mjs`, outside the repo). Pages were saved from the isolated renders and served by a scratch PHP server that answers no live requests; kitchen feeds were replayed from the recorded responses.
- **Phone widths:** pages under 600 px were loaded in an iframe of that width, because a headless window cannot be narrower than about 500 px. This is the method approved in earlier phases.
- **Motion:** reduced motion was emulated so captures are stable. One shot (`E-static-404-1440-motion`) has motion on.
- **Windows scaling:** emulated with device pixel ratio 1.25 and 1.5. The CSS widths match a 1366/1536/1920 screen at 125% and 150% (1093, 1229, 1280, 1536 CSS px).

**Not verified:** physical phones and tablets, real Windows scaling, touch input, Safari and Firefox, and Android Chrome's font scaling.

**Coverage: 405 portal shots plus 15 wall-display shots**

| Set | Pages | Widths and modes |
|---|---|---|
| A | Dashboard, Sales, Welcome, bill investigation 186154, station monitor (PIZZA), Exception Centre, Missing Records report | 320, 360, 390, 430, 768, 1024, 1280, 1366, 1440, 1536, 1920, 2560, 3440 (light); 390, 768, 1440, 1920 (dark) |
| B | Dashboard, investigation | 125% and 150% scaling |
| C | Navigation | 7 desktop layouts closed and open; Accordion and Two-level; Drawer, Bottom bar and Pill, closed and open; dark drawer; icon rail at 1024 |
| D | 18 portal pages, 40 Kitchen pages, login and public pages | 1440 light, 390 light, 1440 dark |
| E | Error pages (rendered and static) | 1440 light and dark, 390 |
| F/G | Kitchen wall displays (`?display=1`: MAIN, BAR, Expo, Pass collection) | 1920×1080, 1024×768, dark |

**Contact sheets:** `storage/app/portal-quality-audit/contact-sheets/` (`A-*-widths`, `B-scaling`, `C-navigation`, `D-*`, `E-*`, `F-kitchen-screens`).

## Results

| Check | Result | Evidence |
|---|---|---|
| Page-level horizontal overflow | **PASS: 0 of 405 shots** | `page_overflow = 0`, `body_overflow = 0` for every shot, 320 to 3440 px, both themes, both scalings |
| Wide tables | PASS | Sales, Summary, Page Logs, Routing and investigation tables scroll inside their cards at 320–768 |
| Text truncation | PASS with notes | 25 distinct truncations, all deliberate ellipses. Sidebar section names at 16 rem ("SALES OPERATIO…", "KITCHEN OPERAT…", "Operations Overvi…", "Live Kitchen Monit…"); long exception titles in lists; Page Log exception class names. The full text is in the title attribute or the detail page. See RESP-03. |
| Navigation: 7 desktop layouts | PASS | Docked, Overlay, Push, Reveal, Rail, Expanding and Floating all open and close; Overlay and Push dim and blur the page; the Rail at 1024 keeps the content width |
| Menu organisation | PASS | Grouped, Accordion and Two-level render as designed |
| Phone navigation | PASS | The Drawer opens over a blurred page with a close button; the Bottom bar shows five items (Home, Dashboard, Sales, Summary, More); the Pill shows the active item on a forest pill; light and dark |
| Bottom-bar labels | PASS with note | Short labels are defined per item. Some are abbreviated ("Item Cnt", "Mon. set"), which is readable but cryptic (RESP-05). |
| Dark mode at all widths | PASS, except the AS-11 shades | No component lost its surface or text in dark |
| 125% and 150% scaling | PASS | No overflow; the layout switches to the same breakpoints as the CSS width; text stays sharp (DPR) |
| Wall displays 1920×1080 and 1024×768 | PASS | Counts row, filter chips and cards stay legible; at 1024 the eight count tiles wrap their labels onto two lines ("Awaiting / ack") but fit (RESP-06) |
| Touch targets (phones, ≤ 430 px) | **FAIL** | 3,167 targets under 44 px across 126 shots. Details in RESP-01. |
| Very wide screens (2560, 3440) | PARTIAL | No overflow, but content stretches edge to edge: a 1,100 px wide date field and four KPI cards of about 570 px each at 3440 (RESP-02) |
| Investigation on phones | PARTIAL | Works, but 186154 is a very long page at 390 px (about 12,000 px captured, the cap) with 26 px section chips (see `07`) |

## Findings

| ID | Route / component | Evidence | Current | Expected | Original design reference | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|---|
| RESP-01 | **Shared:** filter inputs, quick-range chips, card footer links, section tab chips, header menu button | Dashboard at 390: menu button 34×34, date inputs 316×38, quick chips about 75×20 to 127×36; investigation: "Investigate bill"-style links 132×15, chips 96×26; station monitor links 81×15; Exception Centre filter chips 70–88×30 | Below the 44 px tap target (R-03), and some below WCAG 2.2's 24 px minimum (links 15–20 px high) | ≥ 44 px high on phones; links get padding | `03` §9 "Touch: controls on phones are at least 44 × 44 px" (proposed) | Phone-only height on the shared input, chip and link classes (`min-h-11 sm:min-h-0`); `py-2` on text links in card footers; 44 px menu button | P2 | M | Low (phone layouts only) |
| RESP-02 | `layouts/app` `main` | A-dash-2560, A-dash-3440 | No maximum content width; forms and KPI cards stretch to the full width at 2560 and up | A readable maximum (for example 1920 px, centred) for report pages; tables may stay full width | – | `max-w-[120rem] mx-auto` on the page container, or a per-page opt-out for wide tables | P4 | S | Low |
| RESP-03 | Sidebar labels | truncations listed above | Section names cut at 16 rem in Docked mode | Full names visible or shortened on purpose | `navigation.css` fixed widths (by design) | Shorter section labels ("Sales Ops", "Kitchen"), or allow two lines for section headers | P4 | XS | None |
| RESP-04 | `sales/{id}` invoice detail | D-p-sales-3001-1440-dark | Light card on a light page while the theme is dark (a standalone receipt view) | Either intentional (receipt) and documented, or remapped | `03` §2.3 | Owner decision: probably keep it as a receipt preview, and document it | P4 | XS | None |
| RESP-05 | Bottom bar short labels | `NavigationMenu` `short` values | "Item Cnt", "Mon. set" | Whole words that fit ("Counts", "Monitor") | – | Copy change in the menu definition | P4 | XS | None |
| RESP-06 | Wall display count tiles at 1024 | G-display-BAR-1024x768 | Labels wrap onto two lines in eight equal tiles | Fine as is. Optionally, four tiles per row below 1100 px. | – | Optional | P4 | XS | None |
| RESP-07 | Shell header on Kitchen pages | see AS-12 | The header title reads "Dashboard" on 12 Kitchen pages at every width | Correct page name | – | Same as AS-12 | P3 | XS | None |

**Theme implementation:** preserved. No `dark:` variants were added and nothing was changed.
