# 10. Error pages and 3D

**Scope:** no error page was changed and no 3D library was installed.

**How the pages were checked:**

- Error pages were produced by test-only routes registered inside `PortalAuditTest`, with `app.debug=false`: `abort(code)`, a thrown exception, and a database failure. Unknown URLs were also requested.
- Each page was then photographed in headless Edge at 1440 px and 390 px. Screenshots are in `storage/app/portal-quality-audit/screenshots/E-*`.
- The untracked static pages were also photographed as their author intended, with `/errors/assets/*` served, to judge them fairly. **The real application does not serve that path** (see ERR-01).

## What answers each status today

| Status | Template that renders | Language | Look | Notes |
|---|---|---|---|---|
| 400, 401, 405, 429, 502 (and 402, 406–418, 421–426, 428, 431, 451, 501, 505–511, 520–530) | **Untracked** `resources/views/errors/NNN.html` | Indonesian (`lang="id"`), with an English toggle that is hidden until JS runs | "Gundaling Farmstead" visitor site: `data-mode="visitor"`, logo, a billboard number, Fraunces and Nunito fonts | Loads `/errors/assets/style.css`, `app.js` and `farmstead-logo.webp`. **Those URLs are not served by the portal** (the files sit under `resources/views/errors/assets/`, not `public/`), so the page shows unstyled and without its logo. Its "Hubungi Kami" button links to `https://pimsgundaling.com/contact.html`. |
| 403, 404, 419, 500, 504 | Tracked Blade, `layouts.error` with the cow mascot | English copy, but `lang="id"` | Dark forest page (#192219): dot-grid background, two radial glow orbs, a floating and wiggling mascot, a glowing gradient error number, slide-up entrance | Loads Google Fonts and the full app bundle (`app.css` and `app.js`; 504 loads two scripts) |
| 503 (maintenance and unavailable) | Tracked Blade, self-contained | English | Light brand page, logo and mascot, no JavaScript | Has its own reduced-motion rule; no bypass secret shown. `MaintenancePageTest` covers it (9 tests). |
| "Report preparing" | Tracked Blade (`errors/report-preparing`) | English | Portal style | Shown while a cached report is built |
| Offline (no network) | **None.** There is no service worker or offline page. The browser's own offline page appears. | – | – | Expected for a LAN portal; listed for completeness |
| Unknown URL | 404 Blade mascot | – | – | 200 ms or less, no queries |

### Safety

- A thrown exception containing a marker string, "SQLSTATE", a password-like value and a server path rendered the 500 page with **none of them present**.
- With the database unavailable, the 500 page still rendered: 0 queries, 7.8 KB.
- **PASS** on both.

### Honesty

- The 500 page says **"Our team has been notified."**
- There is no notification: errors are only written to the log and the page activity log.
- This is an unverifiable claim (AntiSlop R-36, Craftsmanship C-5).

## Findings

| ID | Route / module | Evidence | Current | Expected | Original design reference | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|---|
| ERR-01 | Exception handler; untracked `resources/views/errors/*.html` and `assets/` | `errors.jsonl`: 400, 401, 405, 429 and 502 render `untracked-static-html`; `git status` shows the files as untracked | 46 untracked files already change live responses on this PC. On a deploy that copies the working tree, they would change production too. Visitors get an Indonesian marketing-site page with broken CSS and logo and an external contact link. | A portal error is a portal page: GFS Portal branding, the portal's language, working assets, a way back into the portal | `03` §1 and §10; `layouts/error` | **Owner decision (R-37).** (a) Remove or move the static set out of `resources/views/errors` so Laravel falls back to its own pages, and add Blade pages for 401, 405 and 429 on `layouts.error`; or (b) adopt the set: move its assets to `public/errors/assets`, make English the default, drop the external link and add the portal's name. Either way, decide before the next deploy. | **P1** | S (a) / M (b) | Low (a) / Medium (b) |
| ERR-02 | `errors/500.blade.php` | page text | "Our team has been notified" | A true statement | C-5, R-36 | "The error has been logged. Please try again, or tell your manager if it keeps happening." | P2 | XS | None |
| ERR-03 | `layouts/error.blade.php` | `<html lang="id">`, English copy | Screen readers pronounce English text with Indonesian rules | `lang="en"` (or the language actually used) | R-39 | Change the attribute, together with the same change in `layouts/app` (see `06`, A11Y-01) | P2 | XS | None |
| ERR-04 | `layouts/error.blade.php` | layout CSS | Infinite float, question-mark bounce and glow pulse, with no pause control. They stop only under `prefers-reduced-motion` (through `theme.css`). | Motion ends within 5 s, or does not loop | R-19, R-39 | Run the mascot float a few times (as `mascot-wiggle` already does), and drop the glow pulse | P3 | XS | None |
| ERR-05 | `layouts/error.blade.php` | layout CSS | Dot-grid background, glow orbs, a gradient-clipped glowing number and a dark-only page, which differ from the light "Natural Frost" portal | The portal's own surfaces (the 503 page already does this well) | R-07, R-01, R-13, R-21; `03` §4 | Rebuild the 403/404/419/500/504 layout on the 503 page's light brand pattern, keeping the mascot. Purpose is identity: one mascot, one accent. | P3 | S | Low |
| ERR-06 | `layouts/error.blade.php` | `@vite(['…app.css', '…app.js'])` | An error page downloads the whole portal script bundle and Google Fonts | Only the CSS it needs; no third-party blocking font | R-40 | Load only `app.css` (or inline CSS as the 503 page does) | P4 | XS | Low |
| ERR-07 | 401, 405, 429 | no Blade template | Fall through to the static set (ERR-01), or to Laravel's minimal page once that set is removed | Brand pages with honest copy: "Please sign in", "That action isn't available here", "Too many attempts, wait N minutes" | – | Three Blade pages on the revised layout | P2 (with ERR-01) | S | None |
| ERR-08 | 419 | `abort(419)` renders "Session Expired … Your session has timed out — please go back and try again." | The copy is right, but it has an em dash (R-02), and "go back" re-posts an expired form. | "Your session expired. Reload the page and sign in again." with a button that reloads or goes to login | R-02 | Copy edit only. A real 419 could not be produced in tests (CSRF is off in PHPUnit). | P3 | XS | None |

**Contrast** on the Blade error pages is in `06`.

## 3D

- **No 3D design skill is installed.** There is no 3D library in `package.json`, and no operational page uses 3D.
- The cow mascot is a flat PNG illustration with a CSS drop shadow. **Keep it that way on operational pages**, as the brief says.

**Where 3D could fit, if you want it** (proposal only, nothing installed):

- **Error and empty states only.** For example, a gently tilting mascot card on the 404 page, made with CSS `transform: perspective()` on pointer move. That needs no library, and it is switched off under reduced motion and on touch devices.
- **Rule:**
  - it is never used on a page that shows data;
  - it adds no package;
  - its size stays under 5 kB;
  - it honours reduced motion;
  - and it is decided after ERR-01 and ERR-05, because 3D on a page that is not yet consistent would multiply the inconsistency.

**Recommendation: no 3D in Phase 7.** The error-page work that matters is ERR-01 and ERR-02.

**Not verified**

- The behaviour behind the production nginx and Cloudflare. Cloudflare serves its own 52x pages when the origin is down, so 520–530 from Laravel are rarely seen.
- The production deploy method, which decides whether untracked files reach the server.
- A real CSRF expiry.
