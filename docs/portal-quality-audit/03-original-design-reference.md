# 03. Original GFS design reference

This document reconstructs the design the portal already has, so the AntiSlop review (`04`) can measure pages against it rather than against a generic style.

**Every statement below comes from the code.** File paths are given so each one can be checked.

There is no `DESIGN.md`, `CLAUDE.md` or `AGENTS.md` in the repository. A proposed `DESIGN.md`, built only from these verified conventions, is in [`proposed-DESIGN.md`](proposed-DESIGN.md) for your approval. It is not placed at the project root.

**Sources read:**

- `resources/css/app.css` (palette re-tuning), `theme.css` ("Natural Frost" tokens, glass, shell, motion), `theme-dark.css` (dark remap) and `navigation.css` (adaptive navigation);
- `layouts/app.blade.php`, `layouts/error.blade.php`, `partials/header`, `partials/sidebar`, `partials/navigation/*`;
- `welcome/index`, `dashboard/index`, `sales/index`;
- `components/kitchen/*`, `config/brand.php`;
- the Kitchen Operations docs (`docs/kitchen-operations/*`, especially `workflow-and-statuses.md` and `exception-management.md`);
- the existing approved screenshots process (memory: headless Edge, 390 px via iframe, reduced motion).

## 1. Identity

| Element | Verified value | Source |
|---|---|---|
| Product name | **GFS Portal**, "Gundaling Farmstead Portal", owner Gundaling Farmstead | `config/brand.php` |
| Public address | `https://portal.pimsgundaling.com` (Cloudflare tunnel), LAN on port 8090 | `config/brand.php` comment, `docs/https-cloudflare.md` |
| Theme name | **"Natural Frost"**: a farmhouse palette (forest, sage, cream, earth) with frosted-glass shell surfaces | `theme.css` header |
| Audience | Restaurant management, cashiers, kitchen and service staff; LAN PCs, phones, kitchen displays | Navigation, Kitchen screen modes |
| Voice | Plain, factual English UI copy; Indonesian only in the untracked static error pages (ERR-01) | Views |
| Mascot | A farmstead cow on the Blade error pages | `errors/*.blade.php`, `public/images/brand/53*.png` |

## 2. Colour

### 2.1 Brand tokens (`theme.css :root`)

| Token | Light | Role |
|---|---|---|
| `--gfs-primary` | `#30553A` forest green | Primary buttons, active navigation, KPI highlight surface (`--sidebar-bg`) |
| `--gfs-primary-hover` | `#527C42` | Hover, focus outline colour |
| `--gfs-secondary` | `#A8C38E` sage | Active navigation pill, selection, table hover tint |
| `--gfs-olive`, `--gfs-earth`, `--gfs-beige` | `#789369`, `#795B3C`, `#BBA57D` | Background light pools, accents |
| `--gfs-cream` / `--card-bg` | `#FFFDF7` | Solid panels, modals, dropdowns |
| `--gfs-background` | `#EFF1E8` | App background |
| `--text-primary` / `--text-secondary` / `--text-muted` | `#27352A` / `#606B5C` / `#7F8A7A` | Text |
| Status | success `#386B43`, warning `#B88632`, danger `#A64B36`, info `#427B91` | Badges, toasts |

### 2.2 Tailwind palette re-tuning (`app.css @theme`)

Pages use plain Tailwind colour classes. The theme re-points the scales so those classes land on the brand:

- green and emerald: forest and sage;
- gray, slate, zinc, neutral and stone: warm sage neutrals;
- red: terracotta;
- amber: harvest ochre;
- blue: lake blue.

Indigo, violet, purple, orange and teal are left untouched as categorical hues.

**Convention:** write `bg-green-600`, `text-gray-500` and so on. Never write raw hex for brand colours on a page.

### 2.3 Dark theme (`theme-dark.css`)

- **Switch:** the `dark` class on `<html>`, set before first paint from `localStorage['gfs-theme']`. Light is the default.
- **Tokens:** they get dark values. The neutral scales are inverted. Colour tints (`-50`…`-300`) become dark tints of their hue, and text shades (`-500`…`-950`) become light ones. A page's `bg-red-50 text-red-700` badge therefore stays a red badge in both themes.
- **Exceptions:** solid fills that carry white text (`bg-green-600` buttons, forest KPI cards) keep their light colours.
- **Print:** everything is inside `@media screen`, so printing in dark mode still prints light.
- **Rule:** do not use Tailwind `dark:` variants. The remap does the work. `app.css` declares a `dark` custom variant "for new markup", but no page view uses it. The only `dark:` classes are in the unused stock `welcome.blade.php` (D-11).

## 3. Typography

| Element | Verified value | Source |
|---|---|---|
| Family | **Sora** 300–700 from Google Fonts. The comment says it was chosen as "geometric, farmstead-premium. Pairs with the glassmorphism login" | `layouts/app.blade.php` |
| Numbers | `font-variant-numeric: tabular-nums` on every table in `.main-content` | `theme.css` base |
| Portal page title | `h1.text-2xl font-bold`, enlarged to 26 px by `app.css` (30 pages). Others use `text-xl font-semibold/bold` (12 pages, e.g. Sales) | survey of 118 views |
| Kitchen page title | `h1 text-lg font-semibold` (18 px) with a forest icon tile, via `x-kitchen.page-head` (about 40 pages) | `components/kitchen/page-head` |
| Section title | `text-sm font-semibold` (`x-kitchen.section`, Welcome groups) | components |
| Small print | `text-xs`, with 404 uses of `text-[10px]` and 400 of `text-[11px]` (badges, evidence lines, table meta) | survey |

## 4. Surfaces, shape and elevation

| Element | Verified value |
|---|---|
| Card | `.gfs-card`: glass surface `rgba(255,253,247,.80)` with an 8 px backdrop blur. It becomes the denser `rgba(…,.96)` when it holds a table, form or select. The `--gfs-glass-border` is a hairline. It lifts on hover only when it has no interactive content. |
| Kitchen section | `x-kitchen.section`: `rounded-2xl border bg-white shadow-sm` with a header strip. It is visually close to `.gfs-card` but a separate implementation. |
| Radius | `--gfs-radius-sm/md/lg` = 8 / 12 / 18 px. Buttons and inputs are `rounded-lg` or `rounded-xl`. Badges are `rounded-full`. |
| Shadow | `--gfs-shadow-sm/md/lg`, a low-alpha forest tint. Primary buttons carry `--gfs-shadow-primary`. |
| Glass | Header (10 px blur), cards (8 px), tabs (8 px), modal scrims and the loading overlay (12 px). The **sidebar is deliberately unblurred**. Glass is switched off under `prefers-reduced-transparency` and without backdrop-filter support. |
| Background | Warm cream base with four soft radial light pools (sage, beige, olive, cream), `background-attachment: fixed`. "No photo behind data." The photo background is used only on login. |

## 5. App shell and navigation

- **One sidebar for every layout** (`navigation.css`, `navigation.js`, `partials/sidebar`).
  - Desktop (768 px and wider): **Docked** (classic), **Overlay**, **Push**, **Reveal**, **Icon rail**, **Expanding**, **Floating**.
  - Menu organisation: **Grouped**, **Accordion**, **Two-level**.
  - Phone: **Drawer**, **Bottom bar**, **Floating pill**.
- **Persistence:** stored per browser and account (`gfs-nav:v1:<hash>`), applied before first paint by `partials/navigation/prepaint`.
- **Fixed widths:** 16 rem expanded, 5 rem as icons, plus the safe-area inset. Widths never scale with the screen.
- **Motion:** only transform, opacity, width and margin animate (180–300 ms). Motion stops under `prefers-reduced-motion` or the "Smooth animations" switch.
- **Header:** glass. It holds the menu button, page title, timezone ("WIB · Asia/Jakarta"), theme toggle and user menu.
- **Footer:** © line, the attribution "Designed & Developed In-House by Gundaling Farmstead" and the version.
- **Menu content:** 13 sections, each item with an icon from `x-nav-icon` (own inline SVG set, 2 px stroke). Bottom-bar short labels are defined per item (`short`).

## 6. Components and patterns

| Pattern | Convention | Example |
|---|---|---|
| Page header | Title + one-line description on the left; actions on the right (Export Excel as a white bordered button, Email, a primary Filters toggle) | `sales/index` |
| Filters | Collapsible `.gfs-card` form, grid 1→6 columns, visible `<label>` above every field, focus shown by green border + ring | `sales/index` |
| KPI | Forest `--sidebar-bg` highlight card for the primary figure, glass cards for the rest; count-up and fit-to-width in `theme.js` | Dashboard |
| Tables | Tabular numbers, sage-tinted header, row hover tint, horizontal scroll inside the card; sticky heads use the opaque `--content-bg` | reports |
| Tabs | `.gfs-tabs` glass segmented bar, `aria-current`/`aria-pressed` state | Report Cache, Kitchen Reports |
| Badges | `rounded-full px-2 py-0.5 text-[11px] ring-1 ring-inset`, colour + text label; evidence badges add a shape mark (● ◆ ? ○ —) so the class never depends on colour alone | `components/kitchen/*` |
| Toasts | Top-right, solid status colour, title + body, auto-dismiss with a progress bar, close button | `layouts/app` |
| Dialogs | Native `<dialog>` with scrim blur, Escape closes | today-restriction dialog |
| Loading | Full-page overlay with the logo and three dots on filter submit | `layouts/app`, `loading.js` |
| Skeleton | `.gfs-skeleton` and chart placeholders until `.gfs-chart-ready` | `theme.css` |
| Evidence line (Kitchen) | class badge · source table #id · "source" time · "observed" time · optional raw link | `x-kitchen.evidence` |

## 7. Kitchen Operations vocabulary

The vocabulary is fixed by `docs/kitchen-operations/workflow-and-statuses.md` and `exception-management.md`, and it must be preserved. The following are all distinct states, with distinct wording:

- sale recorded;
- kitchen record observed or not observed;
- reprint requested;
- paper printing not observable ("Quinos does not record paper printing");
- acknowledged;
- preparing;
- ready;
- collected;
- served.

Evidence classes are Confirmed, Inferred, Uncertain, Outside coverage and Unavailable.

The Gelato direct-payment annotation reads "Consistent with accepted direct payment". It is shown only as context, and never resolves a finding.

## 8. Motion

| Rule | Value |
|---|---|
| Easing | `--gfs-ease: cubic-bezier(0.22, 1, 0.36, 1)` (Tailwind `ease-gfs`) |
| Durations | buttons and inputs 180 ms, cards 250 ms, dropdowns 200 ms, sidebar 300 ms, modal 300/200 ms, page entrance 400 ms, stagger 50 ms |
| Page entrance | `.page-animate` fade-in of `main` |
| Reduced motion | `theme.css` stops transitions, hover lifts and nav animations; the error pages and the 503 page have their own rules |

## 9. Responsive rules (as built)

- `viewport-fit=cover`, safe-area insets on the shell, no zoom blocking.
- Desktop navigation layouts from 768 px; the phone layouts below.
- Tables scroll inside their own card; the page itself must not scroll horizontally.
- Kitchen screens (`?screen=1`) are full-screen layouts without the shell for wall displays.

## 10. What is intentionally NOT part of the design

- A photo behind data (only on login).
- A dark default (light is the default; dark is a user choice).
- Tailwind `dark:` variants.
- 3D effects on operational pages (none exist; the cow mascot is a flat illustration).
- Generic SaaS layouts: the Welcome page is a module launcher built from the user's actual permissions, not a marketing hero.
