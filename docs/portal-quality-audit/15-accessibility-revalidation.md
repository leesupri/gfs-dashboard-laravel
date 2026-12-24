# 15. Accessibility revalidation (Phase 6E.1, RM-04)

**Scope:**

- **RM-04:** the shared contrast tokens, plus the three views whose inline status colours failed in dark mode (AS-11).
- **Rescan:** contrast was rescanned with the same probe as `06`, on the same pages plus the new 6E.1 pages.
- **Not changed:** typography, structure and every other token. No `dark:` variants were added.

**This is not a claim of full WCAG compliance.** The remaining failures are listed in §4. Screen readers, 200% zoom, forced colours on the portal and real devices were not tested.

## 1. Token changes

All values were computed with the WCAG 2.x relative-luminance formula against the effective surface colour.

| Token | Theme | Before | After | On white / card | On page `#EFF1E8` / content | Before (same surfaces) |
|---|---|---|---|---|---|---|
| `--text-muted` | light | `#7F8A7A` | **`#646F60`** | 5.27 / 5.18 | 4.62 / 4.61 | 3.61 / 3.55 · 3.17 / 3.16 |
| `--text-muted` | dark | `#8E9B8B` | **`#9DAA99`** | page 6.73, card 5.58 | content 5.00, gray-100 4.51 | 5.62, 4.65, 4.17, 3.77 |
| `gray/slate/zinc/neutral/stone-500` (`app.css @theme`) | light | `#737D6E` | **`#667061`** | 5.18 | 4.54 | 4.30 · 3.77 |
| `gray/slate/zinc/neutral/stone-500` (`theme-dark.css`) | dark | `#8E9B8B` | **`#9DAA99`** | as `--text-muted` dark | | |

**New status text inks.** These replace inline hex in `settings/report-cache`, `summary_sales` and `settings/printer`.

| Token | Light | Ratio on white | Dark | Ratio on dark card / content | Replaced (worst ratio before) |
|---|---|---|---|---|---|
| `--gfs-status-good` | `#386B43` | 6.26 | `#A8C38E` | 7.01 | `#527C42` (dark 2.50), `#7FA36B` (light 2.86) |
| `--gfs-status-warn` | `#8A6424` | 5.34 | `#D9B86A` | 7.11 | `#C9A24A` (2.40), `#C4953E` (2.72) |
| `--gfs-status-bad` | `#A64B36` | 5.70 | `#E09E8C` | 6.09 / 5.46 | `#B85A43` (dark 2.65) |

**Brand palette preserved.** Forest, sage, cream, earth and the status fill colours are unchanged. Only secondary text became slightly darker in light mode and slightly lighter in dark mode.

**Dark overrides.** None conflict: each changed value is set once per theme, and no test pinned the old values.

**AS-11 reclassified.** The audit attributed the dark-mode red and green text failures to missing Tailwind remaps. They were **inline hex colours in three views**, and the views now use the status tokens.

## 2. Method

- **Probe:** `probe6e.js` in headless Edge, the same as `06`. Each text element's colour is compared with its composited background, walking up through transparent and glass ancestors and applying opacity.
- **What the probe cannot judge:** text over images and gradients is flagged `over_image` and listed separately for manual review.
- **Shots:** 627 in 6E.1, against 405 in 6E.
  - The 405 shots that exist in both runs are compared like for like.
  - The extra 222 shots cover the error designs at nine widths, the ticket pages, Expo observation states, dark mode on more pages and wall displays.
- **Widths:** 320, 360, 390, 430, 768, 1024, 1093, 1280, 1366, 1440, 1536, 1920, 2560 and 3440, plus 1366 × 500 landscape and the wall sizes 1024 × 768 and 1920 × 1080. Each width has light and dark, with desktop and mobile navigation modes and reduced motion.
- **Emulation only.** These are not real devices.

**Evidence:** `storage/app/portal-quality-audit/phase6e1/screenshots/` (PNGs and `report-merged.json`; git-ignored).

**Before:** `storage/app/portal-quality-audit/screenshots/report.json`.

## 3. Results

| Measure | 6E (before) | 6E.1 (after), same 405 shots | 6E.1, all 627 shots |
|---|---|---|---|
| Text elements checked | 137,970 | 154,852 | 168,775 |
| Below AA | **38,770 (28.1%)** | **967 (0.62%)** | 1,142 (0.68%) |
| Of which use a muted or 500 shade (`#7F8A7A`, `#8E9B8B`, `#737D6E` and their replacements) | 37,583 | **0** | 0 |
| Light theme, below AA (same shots) | 36,741 | 875 | – |
| Dark theme, below AA (same shots) | 1,762 | 79 | – |
| Kitchen pages, below AA | 33,312 of 119,310 | – | 132 of 149,279 |
| Portal pages, below AA | 5,458 of 18,565 | – | 1,010 of 19,496 |
| Branded error pages (169 shots, 400–599) | – | – | **0 of 516** |
| Page horizontal overflow | 0 | 0 | 0 |
| Unnamed controls · images without `alt` | 0 · 0 | 0 · 0 | 0 · 0 |

**Notes on the counts:**

- The number of checked elements is higher in 6E.1 because the masked Kitchen copy rendered more cards and the error pages changed.
- The theme split is summed from the per-shot failure lists, which list pairs, not every element, so it is slightly below the total.
- `overflow_count` flags decorative fixed elements (`pointer-events-none` glow orbs on `layouts/error`) that the page does not scroll to. `page_overflow` is 0 on every shot.

## 4. Remaining failures (all 627 shots), separated by cause

None of these come from the shared tokens. Each is a component colour (RM-12), a different layout, or a probe limitation.

| Cause | Elements | Shots | Example | Ratio | Belongs to |
|---|---|---|---|---|---|
| Info-blue method badge on its tint (Page Logs "GET") | 202 | 4 | `#427B91` on `#F1F7F9`, 10 px | 4.34 | **RM-12** (component) |
| `layouts/error` dark frame: public ticket pages, the 503 footer | 189 | 54 | `#5E655E` on `#192219` (footer) · `#888D88` on `#272F27` | 2.6–4.4 | **RM-17** (layout restyle) |
| Red "Logout" label in the sidebar | 151 | 151 | `#B4533C` on `#EFF1E8` | 4.34 | **RM-12** |
| Over an image or gradient (Welcome greeting card, report email button) | 106 | 30 | – | – | **Manual review.** In 6E the Welcome forest card was checked by eye and passed. |
| Captions on the forest KPI card | 93 | 48 | `#84A275` on `#30553A`, 10 px | 2.99 | **RM-12** (AS-02) |
| Print views (receipt, print summary): fixed print greys | 93 | 6 | `#777777` on white, 9 px | 4.48 | Print stylesheet (new finding, P3) |
| Ochre payment badge ("QRIS") on its tint | 77 | 17 | `#946A27` on `#F7ECD3` | 4.11 | **RM-12** |
| Red negative amounts (`red-500` remap) | 68 | 10 | `#B85A43` on cream | 4.39–4.49 light; dark `#CC7660` 3.66–4.12 | **RM-12** (one remap step darker in light, lighter in dark) |
| `gray-400` labels and `gray-300` dashes (sales detail) | 66 | 3 | `#9AA294` on white, 10 px | 2.63 | **RM-12** (AS-03) |
| Disabled pagination, dark | 37 | 10 | `#4B5B49` on `#263126` | 1.87 | Inactive control. WCAG 1.4.3 exempts it; listed for completeness. |
| Login page over the photo | 24 | 3 | – | – | Manual review (probe limitation, as in 6E) |
| White on the amber dialog button ("Got it") | 17 | 17 | `#FFFFFF` on `#C4953E` | 2.72 | **RM-12** (AS-04) |
| Single cases: mobile pill label over the shell, an 18 px ochre heading on Support Tickets | 4 | 4 | `#B88632` on `#FCF7EC`, 18 px | 3.0 | RM-12 |

## 5. Other checks in this pass

- **Error pages** (`14`):
  - 0 contrast failures, with dark ink on the cream gradient;
  - the action button has white on forest at 8.45:1, and 10.81:1 on hover;
  - the 3 px focus ring is visible;
  - 0 small targets, one `h1` each, `lang="en"`, no script.
- **Missing assets.** With images missing, the logo's `alt` text and the status digits (now the number image's `alt`) still show, along with the title and the action. With images and CSS both missing, the page is plain HTML with a heading reading "500. Something went wrong", the message and a "Back to portal" link.
  - Limitation: in the styled version, the logo's alt text is clipped by the logo box.
- **Reduced motion.** The error-page entrance runs only under `prefers-reduced-motion: no-preference`; the shots used the reduce setting, except the `-motion` ones. Nothing on the error pages is infinite.
- **Ticket pages:**
  - the throttle alert is a `role="alert"` block with a heading ("Ticket not submitted yet");
  - the new email field on the status page has a visible label and `autocomplete="email"`;
  - the honeypot is `aria-hidden`, has `tabindex="-1"`, and never takes focus.
- **Expo observation state.** "Observation only" is full-opacity text, not struck through. On the 39 Expo shots, the only contrast failures were the sidebar "Logout" label (11 elements, RM-12).

## 6. Manual-review cases

These were not decided by the probe:

1. Text over the Welcome greeting card's forest gradient, and over the login photo. In 6E these were checked by eye and passed; they are unchanged in 6E.1.
2. The report email "Send Email" button inside a gradient.
3. The colour of the 3D error numbers. They are decorative (`aria-hidden`), and the code is also in the `h1`.
4. The `layouts/error` dark frame for public ticket pages. It needs RM-17 before a meaningful check.

## 7. Status

| Item | Status |
|---|---|
| AS-01 / A11Y-04: muted text below AA | **Fixed.** 37,583 flagged elements before; 0 after. |
| AS-11: dark red and green status text | **Fixed** in the three views (status tokens) |
| AS-02, AS-03, AS-04 and the component cases in §4 | **Open, RM-12** (P2). Not token issues. |
| Ticket and maintenance `layouts/error` contrast | **Open, RM-17** |
| Print views | **New, P3**: darken the print greys to `#595959` or darker |
| Full WCAG 2.2 AA compliance | **Not claimed** |
