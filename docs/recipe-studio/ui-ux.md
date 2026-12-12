# UI/UX [PROPOSED]

The brand, tokens and dark mode already exist. Recipe Studio adds pages, not a new design language.

## 1. Design tokens to reuse [CONFIRMED in `resources/css/theme.css`]

| Use | Token |
|---|---|
| Primary actions, active nav | `--gfs-primary` #30553A, hover `--gfs-primary-hover` #527C42 |
| Secondary accents, chips | `--gfs-secondary` #A8C38E, `--gfs-olive` #789369 |
| Surfaces | `--gfs-cream` #FFFDF7, `--gfs-background` #EFF1E8, glass surface tokens (`--gfs-glass-surface`, `--gfs-glass-dense`) with reduced blur (4–12 px) |
| Earth accents (documents, print headers) | `--gfs-earth` #795B3C, `--gfs-beige` #BBA57D |
| Text | `--gfs-text` #27352A |
| Status | success #386B43, warning #B88632, danger #A64B36, info #427B91. Always with an icon and a label, never colour alone |
| Motion | `--ease-gfs`, existing CSS transitions, Alpine `x-transition` and `x-collapse`. **No GSAP** |
| Font | Sora (already loaded) |

Dark mode uses `theme-dark.css` and the `dark:` variant from `app.css`. No new colours are introduced, except possibly one hatched "simulation" pattern built from the existing warning colour at low opacity.

## 2. Simulation versus approved

Every recipe surface carries a **provenance badge** next to its title, in one consistent position:

| Badge | Meaning | Style |
|---|---|---|
| `Quinos · current` | Read from Quinos now (or as of a time) | info, with a clock and the time |
| `Draft · simulation` | Editable GFS draft | warning, hatched background strip |
| `Submitted · in review (stage)` | Locked | neutral, lock icon |
| `Approved · not yet in Quinos` | Approved, implementation pending | success outline |
| `In Quinos · verified` | Implementation verified | success solid |
| `Superseded` / `Rejected` / `Withdrawn` | Historical | muted |

Cost figures carry their own status chip: `Verified`, `Estimated`, `Partial (n missing)` or `Unavailable`. An estimated or partial total is never shown in the same weight as a verified one.

## 3. Navigation

- A new sidebar group, **"Recipe Studio"**, is added to `$allGroups` in `resources/views/partials/sidebar.blade.php`.
- It is rendered only when `config('recipe_studio.enabled')` is true, and each entry only when `hasAccess()` allows it.
- Existing groups are untouched.

The brief listed twelve pages. Six of them are views of a single **Recipe Library**, which avoids duplication:

| Entry | Covers the brief's | Permission |
|---|---|---|
| Overview | Development Dashboard | `recipeStudio.index` |
| Recipe Library | Recipe Library, Sub-Recipes, Ingredient Conversions, Modifiers, Version History. One list with type tabs and filters; history is a tab on each recipe | `recipeStudio.index` |
| Workspace (opened from the library or a project) | Recipe Development, Cost Simulator (a panel inside the workspace, plus a "what-if" mode that never saves) | `recipeStudio.edit` (read-only without it) |
| Ingredients | Ingredient Library: Quinos search, custom ingredients, quotes, UOM aliases | `recipeStudio.index`; editing needs `recipeStudio.manageIngredients`; costs need `recipeStudio.costs`. **Delivered in Phase 1** (development only while the flag stays off in production) |
| Approvals | Approval Center: "Waiting for me", "My submissions", "All" | `recipeStudio.review` / `submit` |
| Documents | Recipe Documents: register of issued documents and printing | `recipeStudio.documents` |
| Implementation | Implementation Tracker | `recipeStudio.implement` |

Menu Engineering gains actions on its item detail page (Phase 6), each shown only with the right permission:
- "View current recipe";
- "Start revision" (also on a Menu Cost Alert row);
- "Open project";
- "Compare";
- "History".

Its numbers and filters do not change.

## 4. Page specifications and wireframes

### 4.1 Recipe Library

```
┌ Recipe Library ─────────────────────────────────────────────── [ + New project ] ┐
│ [All] [Main] [Sub-recipe] [Bulk] [Conversion] [Modifier]     Search name / code ⌕ │
│ Status ▾  Department ▾  Category ▾  Source: (GFS) (Quinos)  Owner ▾               │
├───────────────────────────────────────────────────────────────────────────────────┤
│ RS-2027-0042  Beef Rendang           Main      v3  Submitted · Cost Review  ⏱ 2d  │
│ RS-2027-0031  Sambal Matah           Sub       v2  Approved · not in Quinos       │
│ Q 10423       Nasi Goreng (Quinos)   Main      —   Quinos · current   [Revise]    │
│ … 20 per page, server-side pagination                                             │
└───────────────────────────────────────────────────────────────────────────────────┘
```

On mobile the rows become cards: title, badge, then type and version. Filters collapse into a sheet.

### 4.2 Workspace (desktop ≥ 1280 px; tablet stacks the right panel under the lines)

```
┌ RS-2027-0042 · Beef Rendang · v3 [Draft · simulation]  Dept Kitchen · Main ─ [Save] [Submit ▸] ┐
│ Tabs: Ingredients | Method | Yield & portion | Modifiers | Compare | Files | History              │
├──────────────────────────────────────────────────────────────┬───────────────────────────────────┤
│ + Add ingredient  ⌕ (Quinos · Custom · Sub-recipe)          │ COST SUMMARY        [Estimated]   │
│ # Ingredient          Qty    Unit  Yield  Source      Cost   │ Batch       Rp 412,300            │
│ 1 Beef (Q 2231)       1.200  Kg    100%   Avg ●      198,000 │ Output      8.000 portion         │
│ 2 Rendang paste v2    0.300  Kg    100%   GFS v2      41,800 │ Portion     Rp 51,538             │
│ 3 Coconut milk (new)  0.800  L     100%   Quote ◐     24,000 │ Price 2     Rp 145,000 (net)      │
│   ⚠ Custom ingredient: simulation only                       │ Food cost   35.54 %  target 32 %  │
│ 4 Galangal            0.050  Kg     85%   — missing   ⚠      │ Contribution Rp 93,463            │
│                                                              │ Guest price Rp 166,750            │
│ … 6 more lines · Data quality: 1 missing · 1 estimate        │ Live data as of 10:42 ⟳           │
├──────────────────────────────────────────────────────────────┤ READINESS                         │
│ Current (Quinos) vs proposed:  Portion Rp 47,210 → 51,538    │ ✓ Lines valid  ✗ 1 cost missing   │
│ (+9.2 %)                                                     │ ✓ No cycles    ◐ 1 estimate (ack) │
└──────────────────────────────────────────────────────────────┴───────────────────────────────────┘
```

- **Quantity inputs** use `inputmode="decimal"` and a visible unit select limited to units that are valid for that ingredient.
- **Ingredient search:** 300 ms debounce, at least 2 characters, 20 results, keyboard navigable (`role="listbox"`).
- **Cost column and summary** are omitted on the server without `recipeStudio.costs`.
- **Recalculation** is local for edits that need no new source data; "⟳" fetches live costs on request.
- **Saving** sends `lock_version`. A conflict opens a dialog: "Changed by NAME at HH:MM: Reload and compare".

### 4.3 Approvals

```
┌ Approvals ─ [Waiting for me (3)] [My submissions] [All] ───────────────────────┐
│ APR-118 RS-2027-0042 v3 Beef Rendang   Stage 2/3 Cost Review   submitted 2d ago│
│   Portion +9.2 % · price unchanged · 1 estimate acknowledged   [Open]          │
└────────────────────────────────────────────────────────────────────────────────┘
Open → read-only version, comparison, snapshot hash (short), history,
       [Approve] [Request revision…] [Reject…]   (reason required except Approve)
```

Buttons for an action the server would refuse (self-approval, not assigned, stage closed) are not rendered. The server checks again anyway.

## 5. Accessibility and responsiveness

- Every input has a `<label>`. Errors are linked with `aria-describedby`. Status badges carry text; icons are `aria-hidden`.
- Contrast target is WCAG AA on cream and dark surfaces with the existing tokens. Every new badge colour pair is to be checked in Phase 2 (not yet measured).
- Tables scroll horizontally on small screens with a sticky first column. Primary actions sit in a sticky footer on mobile.
- Motion respects `prefers-reduced-motion`, as the theme already does.

## 6. Loading and waiting states

Every wait uses the **existing** loading treatment:
- the blurred backdrop `.loading-overlay` (`backdrop-filter: blur(var(--gfs-blur-lg))`);
- the Gundaling mascot `images/brand/62.png` with its `gfs-breathe` animation and the three `loading-dots`;
- all defined in `resources/views/layouts/app.blade.php` and `resources/css/theme.css`.

No new spinner style, image or animation library is introduced.

| Wait | Treatment | Mechanism |
|---|---|---|
| Filter, sort, tab or pagination that reloads the page (GET form or same-page link) | Full-page overlay: blur and mascot | **Automatic** through `resources/js/loading.js`. Recipe Studio filter forms must be ordinary GET forms or same-page links so it applies. Downloads and exports carry `data-no-loading` or an `/export` URL, as today |
| Saving a form (POST, PUT), "Refresh live costs", verifying a cost | Full-page overlay: blur and mascot | `loading.js` deliberately skips POST, so these forms set the body's Alpine flag themselves (`@submit="loading = true"`). The overlay clears on `pageshow` and on Escape, as today |
| Ingredient search (debounced fetch) | **Scoped** overlay over the results panel only: same blur, same mascot at about 48 px, same dots | New modifier class (Phase 1), for example `.loading-overlay--inline`: `position:absolute; inset:0` inside the results container, reusing the overlay and card styles. Shown only if the request takes longer than 150 ms, to avoid flicker. The input stays usable; `aria-busy="true"` on the results region; `role="status"` on the card |
| Quinos unavailable | No overlay. An inline banner ("Live Quinos data unavailable since HH:MM") replaces the results | Avoids an overlay that never ends |

Further rules:
- **Reduced motion:** the existing `@media (prefers-reduced-motion: reduce)` rules in `theme.css` already stop the breathing and dot animations. The inline variant inherits them.
- **Theme:** dark mode uses the same overlay, which is already dark-tinted.
- **Animation budget:** only the CSS and Alpine transitions the theme already uses (`--ease-gfs`, `x-transition`, `x-collapse`); no GSAP and no new JavaScript animation dependency.

## 7. Shell and theme requirements (all phases)

- **Shell:**
  - the header, the sidebar (desktop collapse and mobile drawer) and the footer (`partials/footer`) stay exactly as they are;
  - Recipe Studio pages extend `layouts/app.blade.php`;
  - its sidebar group is added to `$allGroups` and filtered by `hasAccess()`, like every other group.
- **Theme:** the Gundaling Farmstead tokens (§1), Sora typography, the existing card, table, chip and form styles, reduced glass, and dark mode through `theme-dark.css`.
- **Layout:** desktop at 1280 px and above, tablet (stacked side panels), mobile (cards, filter sheet, sticky actions).
- **Financial information** is omitted on the server without `recipeStudio.costs`; it is never hidden with CSS only.
- **Ingredient search** is debounced, paginated and bounded (see [phase-1-spec.md §4](phase-1-spec.md#4-paginated-item-search)). The Quinos item catalogue is never loaded whole.
