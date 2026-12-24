# 04. AntiSlop design audit (review / after mode)

## About this audit

- **Mode:** `after`, as the session override in the brief.
- **Location:** this file replaces AntiSlop's default `anti-slop/audit-001-YYYY-MM-DD.md`, because you asked for `docs/portal-quality-audit/04-antislop-audit.md`.
- **Nothing was changed.** In after mode every fix waits for you to approve specific numbers.

**Direction used**

- The existing "Natural Frost" design, reconstructed from the code in `03-original-design-reference.md`, with the proposal in `proposed-DESIGN.md`.
- AntiSlop is applied **on top of** that identity, not instead of it.
- Where the brand itself uses a pattern AntiSlop names (glass on many surfaces), it is listed as an **owner decision (R-37)**, not a defect.

**Design Read:** Reading this as an internal operations portal for restaurant managers and floor and kitchen staff, in the "Natural Frost" farmhouse language, dial ENERGY 1 / RHYTHM 1 / MOTION 1.

- Calm, uniform and hover-level motion is correct for people reading numbers under time pressure.
- The portal mostly holds these dials. The exceptions are the error pages (ENERGY 3, MOTION 3) and the Welcome greeting card (ENERGY 2, which is acceptable as the one focal moment).

**Evidence**

- **Headless Edge, 405 screenshots plus 15 wall-display screenshots.** Light and dark; 13 widths from 320 to 3440 px; 125% and 150% scaling emulated by device pixel ratio; every navigation mode.
- **In-page probe:** contrast, overflow, touch targets, names and labels, headings, landmarks, and keyboard focus over 209 Tab steps. Console events were recorded.
- **Files:**
  - screenshots: `storage/app/portal-quality-audit/screenshots/`;
  - wall displays: `screenshots-display/`;
  - contact sheets: `contact-sheets/`;
  - probe data: `screenshots/report.json`.
- **Masking:** names in the rendered pages are masked ("Audit Admin", "Staff #n"). Bills and items are real, from the masked kitchen copy, or synthetic, from the Quinos fixture.

**Usability vs preference:** each finding is marked **U** (usability or accessibility: a person is affected) or **P** (preference or consistency: nobody is blocked).

## What works and must be kept

These are strengths of the original design. A remediation must not remove them.

- **A real identity, not a template.**
  - Forest, sage and cream tokens. The Tailwind scales are re-tuned so even ad-hoc classes land on the brand.
  - Sora type, the cow mascot, and farmhouse light pools behind the content.
  - Swap the logo and it is still recognisably GFS (R-20 PASS).
- **Dark mode is a remap, not a bolt-on.**
  - `html.dark` re-points tokens and palette scales.
  - No page carries `dark:` variants. Print stays light.
  - It works across every page photographed, apart from the items in AS-11 (R-21/R-34 mostly PASS).
- **Navigation is a single component** with seven desktop layouts, three organisations and three phone layouts, saved per browser and account. All 24 navigation shots rendered correctly, including open states, the rail at 1024 and the dark drawer.
- **No page-level horizontal overflow in any of the 405 shots**, from 320 px to 3440 px and at 125% and 150% scaling. Wide tables scroll inside their own cards (R-03 overflow PASS).
- **Keyboard:** a visible focus indicator on all 209 Tab steps tested across 29 pages. Inputs replace the outline with a green border and ring (R-32 PASS).
- **No console errors** in any shot (R-35 console PASS).
- **Kitchen status vocabulary:** status is always text plus colour, and evidence badges add a shape mark (● ◆ ? ○ —). The separations between "sale recorded / kitchen record observed / paper not observable / acknowledged / ready" are kept in the UI (C-5 PASS).
- **Honest operational copy.** Examples:
  - "Quinos does not record paper printing";
  - "A screen receiving an order is not an acknowledgement. Paper tickets remain the production system";
  - "Bill closed in Quinos, not a collection confirmation".

  This is the opposite of slop and must not be "simplified" away.
- **Wall displays** (`?display=1`) are calm, large and legible at 1920×1080 and 1024×768: one focal row of counts, then cards.

## Findings

Priority follows the AntiSlop tier, adjusted by real impact:

- Hard Gate maps to P1–P2.
- Purpose-Gate maps to P3.
- Quality Locks map to P3–P4.

Shared-component findings are grouped in `11`.

| # | Rule | U/P | Module / route | Evidence | Current | Expected | Original design reference | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|---|---|---|
| AS-01 | R-25 | U | **Token `--text-muted`, every page** | `report.json`: 27,565 instances on white at 3.61:1; on cream and tinted surfaces 3.16–3.53:1; dark `#8E9B8B` on panels 4.01–4.32:1. It is used for labels ("From", "Type"), table headers, KPI captions, the footer and "Calculated just now". | Muted text below WCAG AA (4.5:1) in both themes | AA on every surface | `theme.css :root --text-muted #7F8A7A`; dark `#8E9B8B` | Darken the light token to about `#646F60` (about 5:1 on white, about 4.6:1 on `#EFF1E8`) and lighten the dark token to about `#9DAA99`. Check `gray-400`/`gray-500` (re-tuned) on the same pass. One token change fixes about 38,000 flagged elements. | **P1** | XS | Low: the colour is slightly darker everywhere |
| AS-02 | R-25 | U | Dashboard KPI highlight card | "Total Sales" label `#84A275` on forest 2.99:1; "Gross: 440.000" `#839989` 2.77:1 | Captions on the forest card too faint | ≥ 4.5:1 (text is 10 px) | `--sidebar-bg` highlight card | Use `--gfs-cream` at about 80% opacity for captions on forest | P2 | XS | None |
| AS-03 | R-25 | U | Sales detail (`sales/{id}`) | Labels `#9AA294` on white 2.63:1; table header 2.47:1; empty "—" 1.68:1 | `gray-400` used for labels | ≥ 4.5:1 | – | Use `text-gray-500` or the muted token after AS-01 | P2 | XS | None |
| AS-04 | R-25 | U | Today-restriction dialog and warning toast | "Got it" white on `amber-500 #C4953E` 2.72:1 | Button text unreadable for low vision | ≥ 4.5:1 | warning `#B88632` | Use `amber-700` for the button fill, or dark text on amber | P2 | XS | None |
| AS-05 | R-02 | P | Page `<title>`, Welcome greeting, date-range lines, Hourly Sales subtitle, Expo badges, 419 and 503 copy, kitchen display titles | 384 em-dash characters in 102 Blade files (some are in comments). Visible examples: "GFS Portal — Gundaling Farmstead Portal", "Gundaling Farmstead Portal — select a module below to get started", "09 Dec 2026 — 09 Dec 2026", "Bill closed in Quinos — not a collection confirmation", "MAIN monitor — GFS Portal" | Em dashes in UI text | Comma, colon, "to" or "·" | – | Copy pass over visible strings only. Date ranges become "09 Dec 2026 to 09 Dec 2026" or use an en dash. Blade comments can stay. | P3 | S | None (text only; check tests that assert exact strings) |
| AS-06 | R-10 (R-37) | P | Shell | `theme.css`: backdrop-filter on the header (10 px), every `.gfs-card` (8 px), tabs, modal scrims and the loading overlay | Glass on header, cards and modals at the same time exceeds the R-10 dose cap (1–2 elements) | Owner decides | `03` §4: "Natural Frost" is the theme's name; the sidebar is deliberately unblurred; glass switches off under reduced transparency | **Owner decision.** Keep it (record the override) or reduce glass to the header and scrims, with solid cream cards (cards over tables already go 96% opaque). The recommendation is to keep it: it is the brand, the background is soft, and readability is not harmed. | P3 (decision) | – / S | Low |
| AS-07 | R-40 | U | All layouts (`app`, `error`, login) | `<link href="https://fonts.googleapis.com/css2?family=Sora…">` in `<head>` | Render-blocking third-party CSS. On the LAN without internet, first paint waits for the request to fail. | Self-hosted font, `font-display: swap` | `03` §3 | Self-host Sora woff2 (no package needed). Same as PERF-04. | P3 | S | Low |
| AS-08 | R-39 | U | `layouts/app`, `layouts/error`, the static pages | `<html lang="id">` on English pages | Wrong language for screen readers | `lang="en"` | – | Same as A11Y-01 | P2 | XS | None |
| AS-09 | R-36, C-5 | U | `errors/500` | "Our team has been notified" | Claim without a mechanism | True statement | – | Same as ERR-02 | P2 | XS | None |
| AS-10 | R-07, R-01, R-13, R-19, R-39 | P | `layouts/error` (403, 404, 419, 500, 504) | Dot-grid background, two radial glow orbs, a gradient number with infinite glow pulse, a floating mascot loop, slide-up entrance, on a dark-only page | Trend stack on the error pages, unlike the calm portal; infinite motion with no pause (reduced motion is honoured) | The 503 page's calm brand pattern, with the mascot kept | `03` §10 | Same as ERR-04 and ERR-05 | P3 | S | Low |
| AS-11 | R-34 | U | Dark theme: report cache, summary sales, exceptions pagination | `#B85A43` danger text on dark 2.98:1 ("Clear all entries"), 2.65:1 (error text); `#527C42` "34%" badge on dark 2.45:1; exceptions "Next »" `#3C4B3A` on `#263126` 1.46:1 (check whether it is a disabled state; if so it is exempt) | A few `text-red-600/700` and `text-green-600` uses keep their light-mode shade in dark | Remapped like the rest of the palette | `theme-dark.css` remaps tints and text shades | Add the missing shades to the dark remap, or switch those views to the shades already remapped | P2 | S | Low |
| AS-12 | R-24, C-2 | U | Shell header on 12 Kitchen pages | Header title says **"Dashboard"** on Expo, Expo coordination, Pass collection, Runner, Recovery Centre, Kitchen Reports and its four reports, Order Journey, Station history (`partials/header.blade.php:88` falls back to "Dashboard" for routes missing from its title map) | The page header names a page you are not on | The header shows the page's name | `03` §5 | Add the missing routes to `$routeTitleMap`, or fall back to the view's `$title` before "Dashboard" | P3 | XS | None |
| AS-13 | R-06, R-20 | P | Page titles | 30 portal pages use `h1 text-2xl bold` (26 px), 12 use `text-xl`, about 40 Kitchen pages use `text-lg semibold` (18 px) with an icon tile | Three title scales for the same role | One title scale | `03` §3 | Owner picks one scale (open decision in `proposed-DESIGN.md`) and applies it in the two shared components (`x-kitchen.page-head` and a new portal page head) | P3 | M | Low |
| AS-14 | R-06, R-03 | U | 804 uses of `text-[10px]` and `text-[11px]` | KPI captions, table meta, badges, evidence lines | Text at 10 px is hard to read on phones and kitchen tablets, and is where most contrast failures sit | 11 px minimum for badges, 12 px for everything else | `03` §3 | Raise `text-[10px]` to `text-[11px]` in badges and to `text-xs` elsewhere, over several passes; most fixes are in shared components | P3 | M | Low (denser tables grow slightly) |
| AS-15 | R-14, R-11 | P | Cards | `.gfs-card` (glass, 12–18 px radius) vs `x-kitchen.section` (white, `rounded-2xl`, own border) | Two card implementations, visually close but not the same | One card family | `03` §4 | Owner decision: merge, or document the Kitchen variant | P4 | M | Low |
| AS-16 | R-04 | P | Sidebar | The same envelope icon is used for Email Reports, Scheduled Report Emails, Menu Cost Alerts and related items | Several items look alike | Distinct icons where the items differ | `x-nav-icon` | Add 2–3 glyphs to the existing inline set | P4 | S | None |
| AS-17 | R-15, R-16 | P | Welcome, brand description | "select a module below to get started"; "Integrated Business Management & Intelligence" | Generic launcher phrase; marketing-style tagline | A plain statement | – | For example "Your modules, grouped by area." The tagline is a brand line, so it is your decision. | P4 | XS | None |
| AS-18 | R-03 | U | Phones: filter inputs, quick-range chips, card links, investigation section tabs | 3,167 targets under 44 px across 126 phone shots. Typical: date inputs 38 px high; quick-range chips about 30 px; "Investigate bill / Exceptions / Recovery" links 15–20 px high; investigation section chips 26 px; the header menu button 34 × 34 | Many touch targets below 44 px | ≥ 44 × 44 px, or 24 px with spacing as the minimum (WCAG 2.2 AA 2.5.8) | – | Raise the shared input and chip heights to `min-h-11` on phones only (`sm:` keeps desktop density). Give card footer links padding. See `05`. | P2 | M | Low |
| AS-19 | C-3 | U | Bill investigation | Every line repeats three evidence sentences (21 repeats on 186154, 32 on 186108). HTML is 0.4–1.1 MB. | The essential answer is buried | One verdict per item first, with the shared caveats stated once | `07` | Same as KUX-02 | P2 | M | Low |
| AS-20 | R-29 | P | Dashboard charts | Payment and department donuts use forest, sage, earth, lake and ochre, plus the categorical hues | Within a clear system (re-tuned palette plus categorical scales) | – | `app.css @theme` | **No change.** Recorded as PASS with reason: a categorical palette for categorical data is the purpose. | – | – | – |

### R-37 owner questions (named patterns in the existing direction)

1. **Glass on header, cards, tabs and scrims (R-10).** Keep it as the "Natural Frost" identity, or reduce it to the header and scrims? Recommendation: keep it.
2. **Error page style (R-07, R-01, R-13, R-19).** Keep the dark, animated mascot pages, or rebuild them on the calm 503 pattern? Recommendation: rebuild, keep the mascot.
3. **The untracked static error set** (Indonesian visitor-site style, ERR-01). Adopt it or remove it?

## Delivery Gate report (full, after-mode audit of the existing portal)

This is an audit, not a delivery, so a FAIL here describes the current state. In after mode, FAIL items become the findings above. Nothing was fixed.

### Block 1: Hard Gate

| Rule | Status | Evidence |
|---|---|---|
| R-02 em dash | **FAIL** | AS-05: visible em dashes in titles, greeting, date ranges, badges, 419 and 503 |
| R-03 mobile | **FAIL (targets only)** | Overflow PASS: 0 of 405 shots, 320–3440 px. Touch targets FAIL: AS-18. Navigation PASS on drawer, bottom bar and pill. |
| R-17 data | PASS | Every number is a computed report value or a count; no marketing statistics |
| R-18 testimonials | PASS (N/A) | None |
| R-23 assets | PASS | The logo, mascot and login photo are existing brand assets; nothing was generated |
| R-24 navigation | **FAIL (label)** | Every menu item has a real destination (`NavigationTest`). AS-12: the header names the wrong page on 12 Kitchen pages. |
| R-25 contrast | **FAIL** | AS-01 (token), AS-02, AS-03, AS-04, AS-11 |
| R-26 interactive | PASS (with note) | Controls exercised in tests and the 6E workflows behave. Note: physical printing and auto-cut are disabled by design and labelled ("Physical printing is disabled"); that is not a placebo. |
| R-27 states | PASS | Empty states seen ("No bills in the local snapshots match this search", "No orders waiting.", "Nothing waiting at the pass."); loading overlay and skeletons; error banners ("Connection problem… Retry now", "Kitchen data is not current") |
| R-28 FAQ | PASS (N/A) | None |
| R-32 keyboard | PASS | 209 of 209 Tab steps had a visible focus indicator; dialogs close with Escape (native `<dialog>`). Note: no skip link (A11Y-03). |
| R-33 patch scripts | PASS | None found |
| R-34 themes | **FAIL (minor)** | AS-11. Otherwise dark mode holds on every page photographed. |
| R-35 verify | PASS for this audit | Build OK; 1,109 tests OK; both simulators OK; pages photographed; 0 console errors. Click-through: navigation open and close in all 13 modes (24 shots); theme in light and dark; filters toggle; Tab order. Writes were verified through `WorkflowAuditTest`, not by clicking. |
| R-36 claims | **FAIL** | AS-09 / ERR-02 "Our team has been notified" |
| R-37 direction | PASS | Direction reconstructed from the code (`03`); three owner questions raised above |
| R-38 content | PASS | No fabricated content |
| R-39 semantics | **FAIL** | `lang="id"` (AS-08); login and public ticket fields have visible labels that are not tied to the inputs; staff, security and ticket search fields have only placeholders; 3 pages with no `h1`; one heading skip (routing matrix h1 to h3); infinite motion on error pages. See `06`. |
| R-40 performance | **FAIL** | AS-07, the render-blocking font. Images: brand images have dimensions in the shell. No Web Vitals number is reported, because none was measured. |

### Block 2: Purpose-Gate

| Rule | Status | Reason, or finding |
|---|---|---|
| R-01 gradients | PASS on portal / FAIL on error pages | The body light pools are brand (written in `theme.css`). The glow orbs on error pages fail (AS-10). |
| R-04 icons | PASS (note AS-16) | Own inline 2 px set matched to content; one reused glyph |
| R-06 typography | PASS (note AS-13, AS-14) | Sora was chosen for a written reason ("geometric, farmstead-premium") |
| R-07 background | FAIL on error pages | Dot grid on `layouts/error` (AS-10) |
| R-08 arrows | PASS | Arrows only on back links ("← All stations") and "Investigate bill →", where direction is the meaning |
| R-09 badges | PASS | Badges carry real states (Open, Inferred, Observation only, Routing uncertain) |
| R-10 glass | **Owner decision** | AS-06 |
| R-12 shadow | PASS | Low forest-tinted elevation, with stronger shadows only on dialogs and dropdowns |
| R-13 glow | FAIL on error pages | Glow pulse on the error number (AS-10) |
| R-14 cards | PASS | Welcome module cards are deliberately uniform, as a launcher grid (RHYTHM 1). KPI cards vary: the forest highlight card is the focal point. |
| R-19 animation | PASS on portal / FAIL on error pages | Portal: hover, sidebar, a single page fade, KPI count-up, all stopped by reduced motion. Error pages: AS-10. |
| R-22 illustrations | PASS | The cow mascot is the brand's own asset |

### Block 3: Liveliness

| Check | Status |
|---|---|
| Dials declared | Yes: ENERGY 1 / RHYTHM 1 / MOTION 1 (this audit; proposed for `DESIGN.md`) |
| Output matches dials | Yes on the portal and kitchen; no on the error pages (AS-10) |
| One focal point per screen | Yes: the forest KPI card (Dashboard), the greeting card (Welcome), the counts row (wall displays), the bill header (investigation). The exception is the investigation page, whose answer is buried (AS-19). |
| Structural whitespace | Yes |
| One deliberate accent | Yes: forest on cream; sage for the active state |
| Identity motif | Yes: forest icon tile and title, glass shell over field-colour light pools, the mascot |
| Design Read declared | Yes (top of this file) |

### Block 4: Craftsmanship and Quality Locks

| Check | Status |
|---|---|
| C-1 intentionality | PASS, apart from the error-page trend stack |
| C-2 functional completeness | PASS (AS-12 is a wrong label, not a dead control) |
| C-3 content-driven | **FAIL**: investigation verbosity (AS-19) |
| C-4 resilience | **FAIL**: contrast (AS-01) and phone targets (AS-18) |
| C-5 evidence | **FAIL**: AS-09 |
| R-05 layout | PASS: the layouts follow the content (filters, KPIs, tables) |
| R-11 radius | PASS: an 8/12/18 system; pills only for badges and chips |
| R-15 CTA | PASS (note AS-17): actions are specific ("Export XLSX", "Investigate bill", "Report an incident") |
| R-16 buzzwords | PASS (note AS-17) |
| R-20 identity | PASS |
| R-21 dark mode | PASS: light default, working toggle |
| R-29 palette | PASS (AS-20) |
| R-30 clone | PASS |
| R-31 reasons | PASS: reasons are written in `theme.css` comments and in `03` |

**Gate result for the current portal: not clean.**

- **Hard Gate FAIL:** R-02, R-03 (targets), R-24 (label), R-25, R-34 (minor), R-36, R-39, R-40.
- **Purpose-Gate:** fails only on the error layout; one owner decision (R-10).

Every FAIL maps to a numbered finding above. Approve numbers to fix; numbers you do not mention will not be touched.
