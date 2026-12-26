# 39. Phase 6E.4: typography and token inventory (RM-19)

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `b3b5d7c`. **Status:** ready for owner review.

`DESIGN.md` is the authority. Where the 6E.4 brief proposed a value that DESIGN.md already fixes, DESIGN.md was followed and the difference is listed as a decision (§2, D-6E4-1).

## 1. Method

- **Source inventory:** every Blade, CSS and JS file under `resources/` (199 files), counted by utility class before (`HEAD`) and after.
- **Rendered distribution:** the computed font size of every visible text element in the 771-shot set. The baseline is 627 base shots, without the zoom and scaling repeats. The same shots were measured before (committed views) and after.

## 2. Type scale

| Role | Brief proposal | DESIGN.md | Implemented |
|---|---|---|---|
| Page title (h1) | 24 px desktop, 20 px phone | 24 px semibold desktop, 20 px phone | Portal `h1.text-2xl` and Kitchen `page-head`: 20 px below 640 px, 24 px from 640 px, semibold. Measured after: 246 wide shots at 24 px 600, 112 phone shots at 20 px 600; every page has exactly one h1 |
| Section heading | 16 to 18 px | 14 px semibold | **14 px kept** (D-6E4-1: owner decision) |
| Body | 14 px | 14 px | 14 px (unchanged) |
| Form input | 14 to 16 px | Not fixed (body 14 px) | 14 px, unchanged. On iOS Safari a field under 16 px zooms the page when focused. Raising it is D-6E4-2 |
| Table body | 13 to 14 px | Not fixed (measured: 14 px portal, 12 px most portal tables, 11 px Kitchen) | 12 px for dense lists and Kitchen tables, 14 px for detail tables. Table cells measured after: 22,449 at 12 px, 4,719 at 14 px, 4,489 at 11 px (codes and chips inside cells), 138 at 10.5 px and 93 at 10 px (print only). Raising dense tables to 13 or 14 px is not done: it would widen tables that already scroll |
| Secondary text | 12 px minimum | 12 px minimum | 12 px. All 10 and 11 px secondary text on the measured pages raised |
| Compact badge | 11 px minimum | 11 px minimum, 12 preferred | 11 px (count badges, status chips, mono codes) |
| Kitchen card | Readable at operational distance | – | Table 18 px (20 to 24 px on wall screens), item 16 px (18 to 20), modifiers 13 px (16), metadata 12 px (14) |

## 3. Rendered distribution

Measured with the same 771-shot set before and after (627 base pages plus theme, scaling, zoom and landscape variants), counting every visible text element by computed font size.

| Measure | Before | After |
|---|---|---|
| Text elements below 12 px | 52.9% (84,859 of 160,338) | 12.9% (20,690 of 160,269) |
| Text elements below 11 px | 5.0% (8,060) | 0.2% (317) |
| Kitchen pages below 12 px | 56.5% | 12.7% |
| Kitchen pages below 11 px | 2.8% | 0.0% (20 elements) |
| Portal pages below 12 px | 27.6% | 14.3% |
| Portal pages below 11 px | 20.9% | 1.5% (297) |

By role, share below 12 px:

| Role | Before | After | Note |
|---|---|---|---|
| Running text | 60.5% | 2.3% | |
| Table cell | 40.0% | 14.8% | The rest are 11 px codes and chips in cells |
| Table header | 56.3% | 5.1% | |
| Control label | 30.8% | 13.0% | Compact chips and filter pills |
| Badge | 95.7% | 95.2% | 11 px by design (DESIGN.md floor) |
| Heading | 0.3% | 0.1% | |

By condition, below 12 px: light 53.7% to 13.4%, dark 51.7% to 13.6%, landscape 54.6% to 18.1%, 125% and 150% scaling 54.5% to 18.1%, 200% zoom 54.9% to 16.9%. Scaling does not change the share because scaling enlarges every size equally; the higher share in those rows reflects which pages were in that subset (Kitchen boards with 11 px chips), not a scaling defect.

The 317 elements still below 11 px: 282 are the on-screen previews of the thermal receipt and Summary Sales (10 and 10.5 px Courier, sized for the 80 mm roll; their print output is measured in doc 41), and 35 are the phone bottom bar labels at 320 px (about 10.4 px, the recorded navigation exception). The Report Cache tabs (138 elements at 10 px) were fixed in this phase.

## 4. Source inventory

| Class | Before | After | Note |
|---|---|---|---|
| `text-[8px]` | 1 | 1 | Unrendered report view (`no-sales-receipt-detail`) |
| `text-[9px]` | 13 | 12 | Avatar initial raised; the rest in unrendered report views and `modifier-page` |
| `text-[10px]` | 402 (60 files) | 286 (33 files) | The rest are in report views the harness cannot render without Quinos data, plus 4 small views (§5) |
| `text-[11px]` | 402 (74 files) | 165 (64 files) | Badges, chips, uppercase table headers, mono identifiers, the header brand line |
| `text-xs` (12 px) | 1,378 | 1,716 | |
| `text-sm` (14 px) | 1,356 | 1,360 | |
| `min-h-11` (44 px) | 30 | 64 | |
| `min-h-9` (36 px) | 11 | 9 | All now `sm:` or touch-raised |
| `tracking-widest` | 8 | 6 | |
| `tracking-wider` | 354 | 335 | Uppercase labels moved to `tracking-wide` where they became 12 px; 11 px uppercase table headers keep `tracking-wider` |
| `font-light` | 4 | 0 | Removed from the login card (thin text over a photograph) |
| Inline `style="…"` | 4,563 | 4,524 | The codebase convention for tokens (`color:var(--text-muted)`) |
| `dark:` utilities | 35 | 35 | All in `welcome.blade.php` (stock Laravel page, never rendered: the route renders `welcome/index`). Not deleted, not used |

Radii, shadows, gaps and background colours changed by fewer than 5 uses each. No new token, colour, typeface, shadow or radius was added.

## 5. Remaining small text (not changed)

These views keep their 10 px text because the harness cannot render them without a Quinos report database, and the brief asks for measured before-and-after changes, not blind edits:

| View | `text-[10px]` uses |
|---|---|
| `reports/recipe-board/index` | 27 |
| `reports/market-list` | 19 |
| `reports/production-card` | 17 |
| `reports/sales-forecast` | 17 |
| `reports/consumption_detail_invoice/index` | 15 |
| `reports/recipe/index` | 15 |
| `reports/purchase-detail-partner` | 14 |
| `reports/no-sales-receipt-detail` | 13 |
| `reports/daily-item-count` | 12 |
| 20 further report views | 125 |
| `stock/show`, `components/modifier-page`, `no_sales/index`, `item_sales/index` | 12 |

The report views need a masked report copy to measure. The four small views were not in the rendered set either. The internal ticket detail (`tickets/show`) was not rendered, but its header labels failed contrast by calculation (white 30% on forest, 2.19:1), so its 7 uses of 10 px became 11 px with the colour fix in §7.

The Report Cache settings tabs (overview, config, entries, health, history) were rendered and are fixed: their 21 uses of 10 px became 11 px for uppercase table headers and chips, and 12 px for secondary lines. That is a candidate for a later phase, not started.

## 6. Design baseline (Part B)

| Area | Inventory | Against DESIGN.md |
|---|---|---|
| Colour | Forest `--gfs-primary` #30553A, sage, cream surfaces, the text tokens (`--text-primary` #27352A, `--text-secondary` #606B5C, `--text-muted` #646F60) and the dark remap in `theme-dark.css` | Unchanged. New pairs checked (§7) |
| Typeface | Sora everywhere. Courier on thermal paper only | Unchanged |
| Surfaces | `gfs-card` (291 uses), `rounded-xl` cards, frosted glass on the header, sidebar, bottom bar and login card only | Unchanged (C-6 glass override) |
| Radii | `rounded-xl` 767, `rounded-full` 278, `rounded-lg` 178, `rounded-2xl` 112 | Unchanged, except the pill nav active item (18 px instead of a capsule, §4 of `40`) |
| Shadows | `shadow-sm` 94; larger shadows on 18 uses | One `shadow-lg` use fewer |
| Buttons | Existing button patterns | Unchanged look, 44 px on phones and touch |
| Badges | 11 px, rounded-full, word plus colour | Unchanged; 10 px badges raised to 11 |
| Tables | Local horizontal scroll inside the card | Unchanged; `relative` added to the routing matrix scroll card so screen-reader text cannot widen the page |
| Loading, empty, error states | Existing components | Unchanged; error frame restyled (`41`) |
| Navigation | Docked, floating, rail; drawer, bottom bar, pill | Unchanged modes. Count badge 10 → 11 px, phone footer 11 → 12 px, long section names wrap |
| Light and dark | `html.dark` plus `theme-dark.css` | Unchanged mechanism. No `dark:` utility added |

**Conflicts and duplicates found:**
1. Section heading size: DESIGN.md 14 px, brief 16 to 18 px (D-6E4-1).
2. Two page-head implementations: the portal `h1.text-2xl` and the Kitchen `x-kitchen.page-head` component. Their sizes now match. Merging them into one component is a refactor and was not done.
3. The unused stock `welcome.blade.php` carries the only `dark:` utilities and most raw hex values (#1B1B18, #FF750F: 43 each).
4. The welcome hero keeps a dot-grid overlay at 3% opacity. It is nearly invisible, and it is pre-existing brand texture (DESIGN.md), so it is recorded and not changed.

## 7. Contrast of new and changed pairs

| Pair | Ratio |
|---|---|
| White 80% on forest #30553A (Security, Staff selected item) | 6.11 (was 3.80 and 4.22) |
| White 80% on dark active #3B6446 | 5.03 |
| Login card subtitle, credit and copyright (white 90% on the glass card, measured #58615A) | 5.57 (was 4.10 and 4.45) |
| 503 footer white 60% on #192219 | 6.71 (was 3.18) |
| Ticket reply time, white 75% on forest #30553A | 5.61 (was white 35%, below 3:1) |
| Internal ticket detail header (not rendered; computed): field labels white 30% → 75%, metadata white 50% → 75%, ticket number white 45% → 75%, on forest #30553A | 5.57 (were 2.19, 3.45 and 3.11) |
| Internal ticket detail "Submitter" badge, gray-600 on gray-100 tokens | 4.90 light, 5.03 dark (gray-500 was 4.54 and 4.51) |
| Thermal preview green #15803D on white | 5.02 (was 3.30) |
| Muted #646F60 on #FFFDF7 and on #EEF1E7 | 5.18 and 4.61 |
| Dark muted #9DAA99 on #263126 | 5.58 |
| Print inks on white | #000 21.0; #27352A 12.89; #646F60 5.27 |
