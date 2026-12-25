# DESIGN.md

> **Status:** adopted in Phase 6E.2 (25 December 2026), on the owner's approval of "Natural Frost" and the 14 decisions C-1 to C-14 listed at the end.
>
> - History: the proposal it came from is kept unchanged at `docs/portal-quality-audit/proposed-DESIGN.md`. The evidence for each convention is in `docs/portal-quality-audit/03-original-design-reference.md`.
> - The accessibility requirements below are **design requirements**. They are not a claim of WCAG compliance or of any certification.
> - The typography migration (RM-19) is **not implemented**. The scale below is the target. "Measured typography" records what the pages actually render today.

Dial: ENERGY 1 / RHYTHM 1 / MOTION 1

Reading this as: an internal operations portal for restaurant management and floor/kitchen staff, in the "Natural Frost" farmhouse language (forest, sage, cream, earth, frosted shell). The dials are calm, uniform and hover-level, because people read numbers here under time pressure.

## Identity

- **Name:** GFS Portal (Gundaling Farmstead Portal). Owner: Gundaling Farmstead.
- **Character:** calm, warm and factual. It is a farm-to-table business tool, not a tech product.
- **Identity motifs:**
  - forest-green primary on cream;
  - frosted shell surfaces over soft field-colour light pools;
  - the Sora typeface;
  - the Farmstead 3D error artwork, with the chef-cow mascot, the logo and sculpted 3D numbers (error pages only).
- **Priority order when goals conflict:** operational readability first, then identity, then decoration.
  - A number someone must act on is never made harder to read for the sake of a surface effect.
  - Important operational information (a missing record, a delayed order, a connection loss, an access change) is never set in decorative type, never below 12 px, and never carried by colour alone.
- **Language:** the portal is English. Copy and page language are English (`lang="en"` on every layout).
- **Formats kept as they are:**
  - Indonesian currency and number formatting (`Rp 1.234.567`, dot thousands);
  - times in WIB (`Asia/Jakarta`). The header clock reads in English with the WIB label (`Thu, 10 Dec 2026, 10:00:00`).

## Colour

- **Use the tokens and the re-tuned Tailwind scales only** (`theme.css`, `app.css @theme`). No raw hex in views.
  - A view that needs a status colour inline uses `var(--gfs-status-good|warn|bad)`.
  - Exception: text on a surface that keeps one colour in both themes (the forest KPI card, the amber dialog button) may use a fixed ink. The ratio is written next to it in a comment.
- **Core colours:**
  - forest `#30553A` (primary action, active state, the main KPI);
  - sage `#A8C38E` (selection, active pill);
  - cream `#FFFDF7` / background `#EFF1E8`.
- **Accent:** earth/ochre, used for warnings and highlights.
- **Status fills** (badges, bars, icons):
  - success forest `#386B43`;
  - warning ochre `#B88632`;
  - danger terracotta `#A64B36`;
  - info lake `#427B91`.
- **Status text inks**, for when the status colour is the text itself:

  | Token | Light | Dark |
  |---|---|---|
  | `--gfs-status-good` | `#386B43` | `#A8C38E` |
  | `--gfs-status-warn` | `#8A6424` | `#D9B86A` |
  | `--gfs-status-bad` | `#A64B36` | `#E09E8C` |

  Ochre `#B88632` measures 3.2:1 on white, so it is a fill, never small text.
- **Component text shades** (Phase 6E.2, RM-12). These are the measured choices for text that sits on a tint:

  | Use | Class | Light | Dark |
  |---|---|---|---|
  | Negative amounts, error text | `text-red-600` | 5.59:1 on cream | 6.09:1 |
  | Text on an amber-100 badge | `text-amber-800` | 5.85:1 | remapped |
  | Text on a blue-50 tint | `text-blue-700` | 5.82:1 | remapped |
  | Text on an amber-50 tint | `text-amber-800` | 6.42:1 | remapped |
  | Captions on the forest card | `text-green-200` | 6.08:1 | same (forest stays forest) |
  | Values on the forest card | `text-green-300` | 5.20:1 | same |
  | Negatives on the forest card | `text-red-200` | 5.23:1 | same |
  | Ink on the amber dialog button | `#1F2A1F` | 5.48:1 (4.61:1 on hover) | same (fill stays amber) |

  `text-red-500`, `text-amber-700` on amber-100, `text-gray-400` and `text-green-400` are not used for small text: each measured below 4.5:1 on its surface.
- **Never colour alone:** status is always carried by a text label, and by a shape where the badge is small. Negative amounts keep their minus sign.
- **Categorical hues** (indigo, violet, purple, orange, teal) are for charts and station identity only.
- **Secondary text:** `--text-muted` is
  - light `#646F60` (5.27:1 on white, 4.62:1 on the page background);
  - dark `#9DAA99` (5.0:1 or more on cards and content).

  The re-tuned `gray-500` and its aliases follow it: `#667061` light, `#9DAA99` dark.
- **Contrast** in both themes:
  - 4.5:1 for normal text;
  - 3:1 for large text and for non-text indicators (focus rings, input borders that carry meaning).

  Text on coloured buttons, toasts, glass and translucent fills is measured as rendered, not assumed. Text over a photo or a gradient is checked by eye across the whole area it crosses; the probe cannot judge it.

## Theme

- Light is the default. Dark is a user choice, stored in `localStorage['gfs-theme']` and applied before first paint as `html.dark`.
- Dark mode is the **token and palette remap** in `theme-dark.css`. **Never use Tailwind `dark:` variants**, in project views or in published vendor views (the pagination view in `resources/views/vendor/pagination` has none).
- Print always uses the light theme.
- **Error pages stay light in both themes.** They are standalone illustrations that load no portal CSS or script, so they cannot read the theme choice.

## Typography

- **Sora** 300–700. Tabular numbers in tables.
- **Target scale** (owner decision; the migration is RM-19 and not yet applied):

  | Role | Size and weight | Tailwind |
  |---|---|---|
  | Page title (`h1`, one per page), desktop | 24 px semibold | `text-2xl font-semibold` |
  | Page title, phone | 20 px semibold | `text-xl font-semibold` |
  | Section title | 14 px semibold | `text-sm font-semibold` |
  | Body | 14 px | `text-sm` |
  | Secondary text and meta | **12 px minimum** | `text-xs` |
  | Badges | **11 px minimum, 12 px preferred** | `text-[11px]` or `text-xs` |

  Large display type is a documented exception for wall screens, the KPI hero number and the error pages.
- **No new text below 12 px**, except badges at 11 px. Existing 10 px captions are recorded under "Measured typography" and move with RM-19.
- **Copy:**
  - plain English;
  - no em dashes in new UI text;
  - no marketing words;
  - button labels name the action ("Export Excel", "Apply filters", "Find bill").

### Measured typography (Phase 6E.2)

Computed font sizes of every visible text element in the 627-shot probe (138,430 elements; 377 portal shots, 250 Kitchen shots). This is the starting point for RM-19, not a target.

| Size | Share of all text | Where it is used |
|---|---|---|
| 14 px | 20.7 % | Body text, table cells on portal pages, buttons |
| 12 px | 22.6 % | Secondary text, captions, most portal tables |
| 11 px | 47.8 % | Kitchen evidence and journey tables (55 % of Kitchen text), badges, timestamps |
| 10 px | 5.3 % | Sidebar counts (`gfs-nav-count`), KPI captions, dashboard chart labels, Missing Kitchen Records detail |
| 8–9.5 px | 0.4 % | Print views (receipt, print summary) and one Page Logs element |
| 16 px and larger | 3.2 % | Headings, KPI values, wall displays |

- **Below 12 px:** 53.6 % of all text: 27.8 % on portal pages, 57.9 % on Kitchen pages. Nearly all of it is 11 px, which the target scale allows for badges only.
- **Below 10 px:** only the print views and one Page Logs element.
- **Page titles (`h1`):** 18 px semibold on most portal and Kitchen pages; 26 px bold on Welcome; 40–45 px bold on wall displays; 23–24 px bold on error pages. One `h1` per page. Change Password had none (its title was an `h2`); fixed in 6E.2. The print views have none (print layouts, kept with the print pass).
- **Typeface:** Sora on every portal and error page. The login page uses Inter; the print views use Courier New and the system sans-serif.
- **RM-19 is still not applied.** The 11 px Kitchen tables are the largest single move.

## Shape, surface and elevation

- **Radius:** 8 / 12 / 18 px tokens.
  - Buttons and inputs `rounded-lg`/`rounded-xl`.
  - Badges `rounded-full`.
  - Cards 12–18 px.
- **Cards:** `.gfs-card` glass on screen, denser when holding tables or forms.
- **Dense Kitchen card:** `x-kitchen.section` is white `rounded-2xl` with tighter padding.
  - It is a **documented variant** for Kitchen pages, which are read at a distance and under time pressure.
  - It uses the same tokens, radius scale and contrast rules as `.gfs-card`.
- **Glass, restrained:**
  - "Natural Frost" and the existing glass stay: header, cards, tabs, modal scrims and the loading overlay.
  - This exceeds the AntiSlop R-10 dose cap. The override is recorded: the glass is the brand's identity.
  - **No new glass surfaces.** Never put glass behind dense numbers.
  - Text on glass is measured against what shows through it.
  - The sidebar stays unblurred.
  - Glass switches off under `prefers-reduced-transparency`.
- **Shadow:** a low forest-tinted elevation for cards, and a stronger one for dialogs and dropdowns only.
- **Background:** cream with soft radial light pools. No photo behind data; the photo is used on the login page only.

## Layout and navigation

- **One sidebar component.** The setting is stored per browser and account.
  - Desktop modes: Docked (default), Overlay, Push, Reveal, Icon rail, Expanding, Floating.
  - Menu organisation: Grouped (default), Accordion, Two-level.
  - Phone modes: Drawer (default), Bottom bar, Floating pill.
- **Shell landmarks:** one skip link ("Skip to main content") as the first Tab stop, one `header` landmark, the sidebar `nav`, `main#main-content`, one `footer`.
- **Header title:** the route's entry in `partials/header.blade.php`; otherwise the controller's `$title`; otherwise the page's own heading from `<x-kitchen.page-head>`. The browser tab title follows the same fallback. No second route map.
- **Page pattern:**
  - a header row, with the title and a one-line description on the left and the actions on the right;
  - a collapsible filter card with visible labels;
  - then the KPIs, then the tables.
- **Wide tables** scroll inside their card. The page never scrolls horizontally.
- **Kitchen wall screens** (`?screen=1`) have no shell, use large type and are readable at 1024×768 and up.
- **Touch:** controls on phones are at least 44 × 44 px.

## Components

- **Primary button:** `bg-green-600` (forest), white text, forest shadow.
- **Secondary button:** white with a hairline border.
- **Destructive button:** terracotta.
- **Badges:** text plus colour (`.k-badge` in Kitchen). Kitchen evidence badges also carry a shape mark (● ◆ ? ○ —).
- **Toasts:** solid status colour, a title and body, a close button, and auto-dismiss with a progress bar.
- **Dialogs:** native `<dialog>`, closed with Escape, scrim blur.
- **Forms:** every field has a visible `<label for>`, or an `sr-only` label where the design shows only a search icon. After a refused submission the message is a `role="alert"` block, the fields that need a change carry `aria-invalid` and `aria-describedby`, and focus starts on the first of them. Fields keep the global focus ring; `focus:outline-none` is never used without a replacement.
- **States:** every data view has an empty state, a loading state (skeleton or overlay) and an error state.
- **Investigation summary** (Phase 6E.2, RM-07): the first section of the bill page. One headline in one of four states, then only the facts that apply, each linked to its section. No KPI card wall.

## Kitchen Operations vocabulary (fixed)

- **Statuses:** keep every one distinct, with its documented wording:
  - sale recorded;
  - kitchen record observed or not observed;
  - reprint requested (a request, never proof that paper printed);
  - paper printing not observable;
  - acknowledged, preparing, ready, collected, served.
- **Investigation summary states:** "No issue detected", "Not assessable", "Investigation required", "Consistent with accepted operational practice". A missing kitchen record is never called a printer failure, and absence of evidence is never called success.
- **Station operating modes:** "Observation only", "Acknowledgement only", "Preparation tracking", always as text.
- **Observation only** is its own state.
  - A line at an observation station that was not voided in Quinos reads "Observation only". It is never struck through and never shown as "Cancelled".
  - Only a line voided in Quinos is "Cancelled", with strike-through.
- **Evidence classes:** Confirmed, Inferred, Uncertain, Outside coverage, Unavailable.
- **Direct payment:** the annotation "Consistent with accepted direct payment" is context only and never resolves, closes or excludes a finding.
  - **Gelato, category 41, is the only accepted direct-payment category.** Adding another is an owner decision, not a design change.
  - It is never inferred from a modifier named "T.Skip".
- **Privacy:**
  - The P8 employee-name protection is unchanged: Quinos text that can carry an employee name is shown sanitised.
  - Customer names are shown only where they are already authorised and operationally required.
  - Raw investigation evidence stays restricted to `kitchen.investigation.raw`.

## Motion

- **Timing:** easing `cubic-bezier(0.22, 1, 0.36, 1)`; durations 180–400 ms.
- **Scope:** only hover, feedback, the sidebar and a single page fade.
- **Calm:** no infinite loops. Every entrance finishes within a second.
- **Off switch:** inside the portal, everything stops under `prefers-reduced-motion` or the "Smooth animations" switch.
- **Standalone error pages** follow the operating system's reduced-motion setting only. They load no portal script or storage, so the portal's "Smooth animations" switch cannot reach them. This is a recorded limitation.

## Error pages

- **Keep the branded 3D error pages:** the Farmstead artwork, the logo and a sculpted 3D number for each status, adapted for the internal portal.
- **One template:** `resources/views/errors/gfs-portal.blade.php` serves every status code.
  - `4xx` and `5xx` are the fallbacks.
  - An unknown code shows its digits.
  - **Exception: 503.** The maintenance page keeps its own light page (`errors/503.blade.php`), not the shared 3D template.
- **Standalone:** static files from `public/assets/gfs-errors/`. No database, session, Vite, CDN or script.
- **Copy:**
  - English;
  - one short, honest explanation;
  - one internal action: "Back to portal", or "Sign in" for 401 and 419;
  - no visitor contact links;
  - no claims nobody can check.
- **403 detail:** only a short explanation written by the application. (Phase 6E.2 found that the template shows any message up to 160 characters; an allow-list is proposed in `docs/portal-quality-audit/16-phase6e2-operational-clarity.md` and awaits approval.)
- **Motion:** the number has a still 3D tilt and settles once, in 0.7 s. Nothing loops. The entrance is off under reduced motion.
- **No automatic retry and no reload button.** A 500 or 504 must never repeat a form, payment, collection or preparation action. Automatic 504 reloads are never restored.
- **Scope of the guarantee:** these pages cover errors Laravel renders. Errors produced upstream (nginx before PHP answers, Cloudflare when the tunnel or origin is down) are outside it and show those services' own pages.
- **3D on error pages only.** No 3D on operational pages.

## Decisions adopted (C-1 to C-14)

Approved in Phase 6E.2. "Applied" means in the code today; "Target" means adopted as the rule but not yet migrated.

| # | Area | Decision | State |
|---|---|---|---|
| C-1 | Page title | 24 px semibold desktop, 20 px semibold phone, one scale everywhere | Target (RM-19) |
| C-2 | Smallest text | 12 px minimum; 11 px for badges, 12 px preferred | Target (RM-19); no new text below it |
| C-3 | Page language | English portal, `lang="en"` | Applied in 6E.2 (layouts and login) |
| C-4 | Secondary text colour | `#646F60` / `#9DAA99` | Applied in 6E.1 |
| C-5 | Status colours as text | `--gfs-status-*` text inks | Applied in 6E.1 |
| C-6 | Glass | Kept and restrained; no new glass surfaces | Applied; override recorded |
| C-7 | Kitchen card | Documented dense variant | Applied |
| C-8 | Error pages, look | One light Farmstead 3D page for every code except 503 | Applied in 6E.1; `layouts/error` (ticket pages) is RM-17 |
| C-9 | Error pages, type | Sora if installed, else the system font; no web font | Applied; self-hosting Sora is RM-16 |
| C-10 | Error pages, theme | Always light | Applied; recorded limitation |
| C-11 | 504 page | No automatic retry | Applied in 6E.1 |
| C-12 | Observation-only lines | "Observation only", no strike-through | Applied in 6E.1 |
| C-13 | Motion | No infinite motion | Status pages applied; `layouts/error` still loops (RM-17) |
| C-14 | 503 maintenance | Its own page; move to local fonts with RM-16 | Open (RM-16) |
