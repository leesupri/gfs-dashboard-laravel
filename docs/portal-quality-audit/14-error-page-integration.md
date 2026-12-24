# 14. Error page integration (Phase 6E.1, RM-02)

**Scope:** RM-02 from `11`, with the owner's instruction to **keep the branded 3D error pages** and integrate them into the internal portal.

- **Not changed:** the global exception handling (`bootstrap/app.php`), nginx, Cloudflare and Docker.
- **Source inspection only:** nginx and Docker were inspected, not changed or run.
- **Not done:** no separate RM-17 restyle of `layouts/error`.

## 1. What was there before

| Set | Files | Tracked | Rendered for | Problems (from `10`) |
|---|---|---|---|---|
| Static 3D pages | `resources/views/errors/NNN.html`, 49 codes, plus `errors/assets/` (9 files: CSS, JS, two webp, three woff, two licences) | No (owner's own work) | 400, 401, 405, 429, 502 and every other code without a Blade file | Indonesian by default; visitor-site copy; assets under `resources/views`, which is **not served**, so the page appeared unstyled and without its logo; a "Hubungi Kami" link to the public site |
| Blade mascot pages | `403`, `404`, `419`, `500`, `504.blade.php` on `layouts/error` | Yes | Those five codes | Dark layout, Google Fonts plus the full Vite bundle, infinite motion, "Our team has been notified" (an unverifiable claim). 504 counted down and **reloaded itself**, which can repeat a POST. |
| Maintenance | `503.blade.php` | Yes | 503 | None blocking. Kept. |
| Report preparing | `report-preparing.blade.php` | Yes | Report cache warm-up | None. Kept. |
| Supplied candidate | `_gundaling-review/phase6e1-errors/`: `gfs-portal.blade.php`, 49 one-line code views, `4xx`/`5xx`, `public/assets/gfs-errors/` (CSS, two webp, 49 SVG numbers), a review preview | – | – | English internal copy, assets in `public/`. Its own 503 and 504 would have replaced the maintenance page. No hover or focus states on the action, no 3D tilt left, no 403 reason. |

## 2. Backup (before any change)

- **Location:** `F:\aab\app\_gundaling-review\phase6e1-backup-20261225\`, outside the web root and outside the repository.
- **Contents:** all 65 files of `resources/views/errors/`, tracked and untracked: 49 `.html`, 9 assets, 7 Blade.
  - Also `layouts/error.blade.php`.
  - Also `git status` and `git rev-parse HEAD` as they were.
- **Manifests:** `MANIFEST-errors.sha256` (65 lines) and `MANIFEST-layout.sha256`.
- **Verified:** `sha256sum -c` passes on every line. Run it from `resources/views/errors` inside the backup folder.

## 3. Duplicate decisions

The rule applied: one canonical implementation per code. The newest **verified** design wins, whatever its extraction date. Anything the older versions did that still matters is kept.

| Item | Candidate | Local | Decision | Why |
|---|---|---|---|---|
| Page template | `gfs-portal.blade.php` | Static `.html` (same artwork, Indonesian, broken assets) | **Candidate, extended** | Same 3D artwork and numbers, already English and internal, assets public. Extended with a still 3D tilt and one finite entrance (the static pages' 3D motion, without pointer tracking), hover, active and focus states, the 403 reason, the favicon, `forced-colors` and print rules. |
| Copy table (49 codes) | English, internal | Indonesian/English visitor copy | **Candidate** | Internal wording, no contact links, honest about whether an action completed |
| Per-code Blade files | 49 one-line includes | – | **Only 7 kept: 401, 402, 403, 404, 419, 429, 500** | Laravel ships its own `errors::` views for exactly these codes, and they would beat a `4xx`/`5xx` fallback. Every other code reaches `4xx`/`5xx` with its real status. 42 identical files would add nothing. |
| `4xx`, `5xx` | Present | – | **Candidate** | They read the real status from the exception, so one file serves all codes |
| 503 | Generic 3D page | Maintenance page with its own test suite (`MaintenancePageTest`) | **Local** | Maintenance mode needs the existing page and its retry-free copy. The candidate would have broken 9 tests. |
| 504 | Generic 3D page | Mascot page with a countdown reload | **Local file deleted**; `5xx` serves 504 | Automatic reload can repeat a POST, payment, collection or preparation action |
| 403, 404, 419, 500 Blade | Includes | Mascot layout | **Replaced by includes** | One design for every code. Old files are in the backup. |
| Static `.html` and `assets/` | – | 58 files | **Moved out of view lookup** (see §4) | `.html` in `resources/views/errors` wins Laravel's lookup and would serve the old pages |
| Fonts | System font, Sora if installed | Fraunces and Nunito woff | **Candidate** | No web font needed for one heading; the licences stay with the moved files |
| `layouts/error` | – | Used by tickets and report-preparing | **Kept, unchanged** | It is still in use; restyling it is RM-17 |

## 4. Moved out of active view resolution

- **Destination:** `F:\aab\app\_gundaling-review\phase6e1-removed-from-views-20261225\resources\views\errors\`.
- **Files moved:** 58 in all:
  - 49 `NNN.html`, for 400–451 and 500–530 (the 49 codes in the table in §5);
  - 9 files from `assets/`: `style.css`, `app.js`, `farmstead.webp`, `farmstead-logo.webp`, `Fraunces_700Bold.woff`, `Nunito_400Regular.woff`, `Nunito_700Bold.woff`, `fraunces-OFL.txt`, `nunito-OFL.txt`.
- **How they were moved:**
  1. Each live file was compared byte for byte with its backup copy (`cmp`).
  2. It was then moved with `mv -n`, which never overwrites anything.
  3. `MANIFEST-moved.sha256` (58 lines) records the result.
- **Restore** (a rollback of this step only):

  ```bash
  cd /f/aab/app/_gundaling-review/phase6e1-removed-from-views-20261225/resources/views/errors
  cp -n *.html /f/aab/app/gfs-dashboard-laravel/resources/views/errors/
  cp -rn assets /f/aab/app/gfs-dashboard-laravel/resources/views/errors/
  ```

  Restoring only these files brings back the old behaviour, including the broken assets.

## 5. Per-code inventory (after)

**Laravel lookup order:** `errors::{code}`, then `errors::{X}xx`. Every row below was rendered through the real exception handler with `app.debug=false`, by `ErrorPagesTest` and the portal render harness.

| Codes | Resolving file | Title (examples) | Action | Headers kept |
|---|---|---|---|---|
| 400, 405–418, 421–426, 428, 431, 451 | `4xx.blade.php`, using the exception's status | 400 Check the request · 405 Action unavailable · 408 Request timed out · 409 Changes conflict · 413 Upload too large · 422 Check your details | Back to portal (`/`) | 405 `Allow` (tested: `Allow: POST`) |
| 401 | `401.blade.php` | Sign in required | Sign in (`/login`) | – |
| 402 | `402.blade.php` | Payment required | Back to portal | – |
| 403 | `403.blade.php` | Access restricted, plus the application's own reason when it is 160 characters or fewer (escaped) | Back to portal | – |
| 404 | `404.blade.php` | Page not found | Back to portal | – |
| 419 | `419.blade.php` | Session expired | Sign in (`/login`) | – |
| 429 | `429.blade.php` | Too many requests | Back to portal | `Retry-After` (tested: 42) |
| 500 | `500.blade.php` | Something went wrong ("If you submitted a change, check the record before trying again.") | Back to portal | – |
| 501, 502, 504–511, 520–526, 530 | `5xx.blade.php` | 502 Service interrupted · 504 Response timed out ("Your action may have completed. Check the record before trying again.") | Back to portal | – |
| 503 | `503.blade.php` (maintenance page, unchanged; `MaintenancePageTest`) | – | – | Unchanged |
| Any other code (for example 460, 599) | `4xx`/`5xx` | Request unavailable / Service unavailable, with the digits as text instead of an SVG | Back to portal | – |

**Routes:** `/login` is the real `login` route. `/` redirects to `/welcome`, which sends a signed-out visitor to sign in. Both actions are therefore safe signed in or out.

**JSON:** requests that expect JSON keep Laravel's JSON errors. This was tested for 404, 403, 419, 429 and 500. An invalid JSON ticket submission still returns 422 with its validation errors (`TicketRateLimitTest`).

**No detail leaks:** a thrown exception containing a marker string, `SQLSTATE`, a table name, a Windows path and a password rendered the 500 page with none of them present.

## 6. Robustness

| Requirement | How it is met | Evidence |
|---|---|---|
| No database, session, Quinos, Vite or CDN | The template is plain PHP arrays and static links | `test_pages_render_without_the_database_session_or_vite`: 0 queries (`DB::listen`) for 403, 404, 419, 429, 500, 502, 504. Harness `nodb` route: 500 page with 0 queries. |
| Works with JavaScript off | No `<script>` anywhere | `assertSafe` on every code; the screenshot probe counted 0 scripts |
| Works with images missing | The logo has `alt="Gundaling Farmstead"`. The number image's `alt` is the code, so the digits show in forest bold if the SVG fails (its wrapper is `aria-hidden`, so screen readers read the code once, from the `h1`). Unknown codes use text digits. | Screenshots `phase6e1/error-missing-assets/`: `*-noimgcss-*` (images missing, CSS loaded) and `*-noimg-*` (images and CSS missing: plain HTML, still readable with a working link). The alt change was added after the first missing-image shot showed no digits; `ErrorPagesTest` asserts it. |
| No recursion | The template uses no layout, component, translation, route helper, auth or session | Inspection; the fallback tests render 418, 460, 507 and 599 |
| No automatic retry | No refresh, reload, countdown or `history.back` | `assertSafe` |
| Assets are public, never `resources/views` | `public/assets/gfs-errors/`: `portal.css`, `farmstead.webp`, `farmstead-logo.webp`, `numbers/*.svg` (49) | `assertAssetsExist` checks every `src` and `href` on every page; 49 SVGs checked for no `<script>` |
| Calm motion | One 0.7 s settle and a 0.45 s fade. Nothing infinite. All of it sits under `prefers-reduced-motion: no-preference`. | `test_the_stylesheet_is_local_finite_and_respects_reduced_motion` |
| Accessible | `lang="en"`; one `h1`, with the code as hidden text; the number inside `aria-hidden` (its `alt` is the code, a visible fallback only); a visible focus ring (3 px forest, 5 px offset); `cursor: pointer`; hover with underline; a 46 px minimum target; `forced-colors` support | Tests plus the probe (see `15`) |
| Portal branding rules | The title follows the portal format `404 · Page not found — GFS Portal`, and a footer carries `© <year> Gundaling Farmstead. All rights reserved.` Both come from `config('brand.*')`, with no database. Added after the first full-suite run, when the existing `BrandingTest::test_error_page_branding` failed on the new page. | `BrandingTest` passes. Final shots (`phase6e1/error-final-with-footer/`, 24 shots, 320 × 568 to 3440 × 1440 and 1366 × 500): 0 overflow, 0 contrast failures, 0 small targets; landmarks `header`, `main`, `footer`. |
| Real CSRF expiry | Tested through the full HTTP kernel, outside PHPUnit, because PHPUnit switches CSRF off | `csrf6e1.php` (scratch). A ticket POST without a token gave 419 "Session expired" with 0 tickets; JSON gave a 419 JSON body; a login POST gave 419 with "Sign in" to `/login`. |

## 7. Laravel-handled versus upstream errors

| Source | Who renders it | Verified here |
|---|---|---|
| Any status raised inside Laravel (abort, auth, CSRF, throttle, validation, uncaught exception) | `gfs-portal` through the handler | **Yes** (tests and harness) |
| nginx 502/504 when PHP-FPM is down or slow | nginx's built-in page. The nginx config in the repo has **no `error_page` directive**. | **No.** Not changed and not tested. To show the portal page here, nginx would need `error_page 502 504 /assets/gfs-errors/…` with a static HTML copy. That is an infrastructure change for separate approval. |
| Cloudflare 520–530 when the origin is unreachable | Cloudflare's own page | **No.** Laravel's 52x pages appear only if the application itself aborts with those codes. |
| Request rejected before PHP (body too large, header too large) | nginx | **No** |

## 8. Screenshots

**Location:** `storage/app/portal-quality-audit/phase6e1/` (git-ignored). All screenshots are emulation in headless Edge, not real devices.

The probe results and the full list are in `15`.

- **Codes:** 400, 401, 403, 404, 405, 408, 418, 419, 422, 429, 460, 500, 502, 503, 504, 507 and 599, plus a real 403 denial, a POST-only route, a thrown exception, the database-down case and an unknown URL.
- **Widths:** 320, 390, 768, 1024, 1280, 1366, 1440, 1920, 2560 and 3440, and a 1366 × 500 landscape.
- **Variants:**
  - light preference and dark preference (the page stays light by design);
  - reduced motion, and motion allowed;
  - images missing, and images plus CSS missing.
- **Visual check:** looked at 404 at 1440, at 1366 × 500 landscape, and 419 at 390, plus the missing-asset variants. Text sits on the cream side of the artwork at every width; on phones the artwork moves below the action.
- **Before:** the 6E audit set `screenshots/E-*`.

## 9. Limitations

- **503** still links Google Fonts and falls back to the system font when they cannot load. Self-hosting is RM-16.
- **Theme:** the error pages do not follow the portal's dark theme; they are light by design.
- **Sora** appears only where it is installed on the device. Otherwise the page uses the system font.
- **Missing images:** when the logo image fails, its alt text is clipped by the logo box.
- **Upstream:** 502/504 from nginx and Cloudflare 52x were not tested.
- **`layouts/error`**, the dark cow-mascot layout, still frames the public ticket pages and "report preparing". Its loops and fonts are RM-17 and RM-16.
- **Server behaviour is not implied.** Production behaviour depends on the deploy copying `public/assets/gfs-errors/` and not copying the moved `.html` files back.
