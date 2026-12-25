# DESIGN.md (proposed, awaiting owner approval)

> **Adopted (Phase 6E.2, 25 December 2026):** this proposal is now the project's `DESIGN.md` at the repository root, with the owner's clarifications. This file is kept unchanged below as the historical proposal.

> **Status:** proposal. It is **not adopted**: nothing at the project root has changed.
>
> - **Phase 6E** wrote the first version, using only conventions already in the code. The evidence for each line is in `03-original-design-reference.md`.
> - **Phase 6E.1** (25 December 2026) added the owner's decisions from the 6E.1 brief and the error-page note. The section "Where this differs from the original design" at the end lists every place this file departs from what the code did before 6E.1.
>
> Once approved, the file can move to the project root as `DESIGN.md`.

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
- **Language:** the portal is English. Copy and page language are English.
- **Formats kept as they are:**
  - Indonesian currency formatting (`Rp 1.234.567`, dot thousands);
  - times in WIB (`Asia/Jakarta`).

## Colour

- **Use the tokens and the re-tuned Tailwind scales only** (`theme.css`, `app.css @theme`). No raw hex in views.
  - A view that needs a status colour inline uses `var(--gfs-status-good|warn|bad)`.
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
- **Status text inks** (Phase 6E.1), for when the status colour is the text itself:

  | Token | Light | Dark |
  |---|---|---|
  | `--gfs-status-good` | `#386B43` | `#A8C38E` |
  | `--gfs-status-warn` | `#8A6424` | `#D9B86A` |
  | `--gfs-status-bad` | `#A64B36` | `#E09E8C` |

  Ochre `#B88632` measures 3.2:1 on white, so it is a fill, never small text.
- **Never colour alone:** status is always carried by a text label, and by a shape where the badge is small.
- **Categorical hues** (indigo, violet, purple, orange, teal) are for charts and station identity only.
- **Secondary text** (Phase 6E.1): `--text-muted` is
  - light `#646F60` (5.27:1 on white, 4.62:1 on the page background);
  - dark `#9DAA99` (5.0:1 or more on cards and content).

  The re-tuned `gray-500` and its aliases follow it: `#667061` light, `#9DAA99` dark.
- **Contrast** meets WCAG AA in both themes:
  - 4.5:1 for normal text;
  - 3:1 for large text and for non-text indicators.

  Text on coloured buttons, toasts, glass and translucent fills is measured as rendered, not assumed.

## Theme

- Light is the default. Dark is a user choice, stored in `localStorage['gfs-theme']` and applied before first paint as `html.dark`.
- Dark mode is the **token and palette remap** in `theme-dark.css`. **Never use Tailwind `dark:` variants.**
- Print always uses the light theme.
- **Error pages stay light in both themes.** They are standalone illustrations that load no portal CSS or script, so they cannot read the theme choice.

## Typography

- **Sora** 300–700. Tabular numbers in tables.
- **Scale** (owner decision, Phase 6E.1; settles D-D and D-E):

  | Role | Size and weight | Tailwind |
  |---|---|---|
  | Page title (`h1`, one per page), desktop | 24 px semibold | `text-2xl font-semibold` |
  | Page title, phone | 20 px semibold | `text-xl font-semibold` |
  | Section title | 14 px semibold | `text-sm font-semibold` |
  | Body | 14 px | `text-sm` |
  | Secondary text and meta | 12 px minimum | `text-xs` |
  | Badges only | 11 px | `text-[11px]` |

  Large display type is a documented exception for wall screens, the KPI hero number and the error pages.
- **Copy:**
  - plain English;
  - no em dashes in UI text;
  - no marketing words;
  - button labels name the action ("Export Excel", "Apply filters", "Save station").

## Shape, surface and elevation

- **Radius:** 8 / 12 / 18 px tokens.
  - Buttons and inputs `rounded-lg`/`rounded-xl`.
  - Badges `rounded-full`.
  - Cards 12–18 px.
- **Cards:** `.gfs-card` glass on screen, denser when holding tables or forms.
- **Dense Kitchen card** (owner decision, Phase 6E.1). `x-kitchen.section` is white `rounded-2xl` with tighter padding.
  - It is a **documented variant** for Kitchen pages, which are read at a distance and under time pressure.
  - It uses the same tokens, radius scale and contrast rules as `.gfs-card`.
- **Glass, restrained** (owner decision, Phase 6E.1):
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
- **Badges:** text plus colour. Kitchen evidence badges also carry a shape mark (● ◆ ? ○ —).
- **Toasts:** solid status colour, a title and body, a close button, and auto-dismiss with a progress bar.
- **Dialogs:** native `<dialog>`, closed with Escape, scrim blur.
- **States:** every data view has an empty state, a loading state (skeleton or overlay) and an error state.

## Kitchen Operations vocabulary (fixed)

- **Statuses:** keep every one distinct, with its documented wording:
  - sale recorded;
  - kitchen record observed or not observed;
  - reprint requested;
  - paper printing not observable;
  - acknowledged, preparing, ready, collected, served.
- **Observation only** is its own state (Phase 6E.1, RM-01).
  - A line at an observation station that was not voided in Quinos reads "Observation only". It is never struck through and never shown as "Cancelled".
  - Only a line voided in Quinos is "Cancelled", with strike-through.
- **Evidence classes:** Confirmed, Inferred, Uncertain, Outside coverage, Unavailable.
- **Direct payment:** the annotation "Consistent with accepted direct payment" is context only and never resolves a finding.
- **Privacy:** the P8 rules are unchanged (owner decision, Phase 6E.1).
  - Customer and staff names follow the P8 masking.
  - Raw investigation detail needs `kitchen.investigation.raw`.

## Motion

- **Timing:** easing `cubic-bezier(0.22, 1, 0.36, 1)`; durations 180–400 ms.
- **Scope:** only hover, feedback, the sidebar and a single page fade.
- **Calm:** no infinite loops. Every entrance finishes within a second.
- **Off switch:** everything stops under `prefers-reduced-motion` or the "Smooth animations" switch.

## Error pages (owner decision, Phase 6E.1)

- **Keep the branded 3D error pages:** the Farmstead artwork, the logo and a sculpted 3D number for each status, adapted for the internal portal.
- **One template:** `resources/views/errors/gfs-portal.blade.php` serves every status code.
  - `4xx` and `5xx` are the fallbacks.
  - An unknown code shows its digits.
- **Standalone:** static files from `public/assets/gfs-errors/`. No database, session, Vite, CDN or script.
- **Copy:**
  - English;
  - one short, honest explanation;
  - one internal action: "Back to portal", or "Sign in" for 401 and 419;
  - no visitor contact links;
  - no claims nobody can check.
- **Motion:** the number has a still 3D tilt and settles once, in 0.7 s. Nothing loops. The entrance is off under reduced motion.
- **No automatic retry and no reload button.** A 500 or 504 must never repeat a form, payment, collection or preparation action.
- **503 maintenance page:** keeps its own light page, unchanged.
- **3D on error pages only.** No 3D on operational pages.

## Where this differs from the original design

These are the places where the decisions above change what the code did before 6E.1. Each needs your approval before this file is adopted.

| # | Area | Original (before 6E.1) | This proposal | Status |
|---|---|---|---|---|
| C-1 | Page title | Portal `text-2xl font-bold`; Kitchen `text-lg font-semibold` | 24 px semibold desktop, 20 px semibold phone, one scale everywhere | Not applied (RM-19, P3) |
| C-2 | Smallest text | `text-[10px]` and `text-[11px]` used widely | 12 px minimum; 11 px for badges only | Not applied (RM-19) |
| C-3 | Page language | `lang="id"` in `layouts/app` and `layouts/error`, with English copy | English portal, `lang="en"` | Status-code error pages are English since 6E.1. The layouts are not changed (RM-10, P2). |
| C-4 | Secondary text colour | `#7F8A7A` light / `#8E9B8B` dark (3.2–3.6:1 on light surfaces) | `#646F60` / `#9DAA99` | **Applied in 6E.1** (RM-04) |
| C-5 | Status colours as text | Inline hex in three settings and report views; some failed AA in dark | `--gfs-status-*` text inks | **Applied in 6E.1** for those views |
| C-6 | Glass | Header, cards, tabs, scrims, overlay (over the R-10 cap) | Kept and restrained: no new glass surfaces | Kept; override recorded |
| C-7 | Kitchen card | `x-kitchen.section` listed as an inconsistency in the audit | A documented dense variant | Decision only |
| C-8 | Error pages, look | A dark forest layout with the cow mascot (403/404/419/500/504); untracked static Indonesian pages for the other codes | One light Farmstead 3D page for every code, keeping the cow mascot (as the chef-cow artwork) | **Applied in 6E.1** (RM-02). The dark cow-mascot `layouts/error` still frames the public ticket pages and "report preparing"; restyling it is RM-17. |
| C-9 | Error pages, type | Sora from Google Fonts plus the Vite bundle | Sora if installed on the device, otherwise the system font; no web font loaded | Applied. Self-hosting Sora is RM-16. |
| C-10 | Error pages, theme | Always dark | Always light, whatever the portal theme | Applied; recorded limitation |
| C-11 | 504 page | A countdown with automatic reload | No automatic retry | **Applied in 6E.1** |
| C-12 | Observation-only lines on Expo | Shown as "Cancelled" with strike-through (a defect) | "Observation only", no strike-through | **Applied in 6E.1** (RM-01) |
| C-13 | Motion | The error layout loops a float, a bounce and a glow | No infinite motion | Status-code pages are done. `layouts/error` (ticket pages) still loops (RM-17). |
| C-14 | 503 maintenance | Google Fonts link, system font fallback | Unchanged in 6E.1 | Open: move to local fonts with RM-16 |

**Open decision:** D-G, adopting this file at the project root.
