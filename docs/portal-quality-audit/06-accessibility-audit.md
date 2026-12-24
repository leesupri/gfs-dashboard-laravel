# 06. Accessibility audit

**Method:**

- the in-browser probe (`probe6e.js`) on all 405 shots;
- a Tab-key walk of 6–10 steps on 29 pages (209 steps);
- code reading of the shared layouts and components.

**Contrast:** each text element's colour was compared with its composited background, following transparent and glass ancestors.

- Gradients and photos are not evaluated. Text over the forest greeting card, the login photo and the forest mobile pill was checked by eye instead; it passes, and the probe's flags there are false positives.

**Not covered:**

- screen readers (NVDA, VoiceOver), which were not run;
- Windows High Contrast and forced colours;
- 200% browser zoom;
- real touch devices.

Permission enforcement is in `08`.

## Summary

| Area | Result |
|---|---|
| Contrast | **FAIL.** 38,770 of 137,970 text elements checked are below AA. Almost all come from one token (`--text-muted`) and from 10–11 px text. See `04`, AS-01 to AS-04 and AS-11. |
| Keyboard focus | **PASS.** 209 of 209 steps visible (outline or ring) |
| Focus order | PASS. It follows the visual order: sidebar, header, content |
| Skip link | **Missing** (A11Y-03) |
| Landmarks | PASS. `header`, `nav`, `main` and `footer` are on every shell page |
| Headings | PASS with exceptions. One `h1` on every page except three; one level skip (A11Y-05). The navigation appearance panel adds an `h2` "Navigation appearance" to every page. |
| Control names | PASS. 0 unnamed buttons or links in the probe |
| Images | PASS. 0 images without `alt` |
| Form labels | **FAIL** on 21 fields (A11Y-02) |
| Zoom | PASS. No `user-scalable=no` |
| Language | **FAIL.** `lang="id"` on English pages (A11Y-01) |
| Colour-only meaning | PASS with notes. Status dots sit beside text labels; the "Live" or "Offline" dot has the word next to it; Page Logs method colours carry text (GET, POST). Kitchen evidence badges use shape marks. |
| Motion | PASS on the portal (reduced motion stops everything, `theme.css`); error pages loop indefinitely when motion is allowed (ERR-04) |
| Touch targets | **FAIL** on phones (RESP-01) |
| Live regions | PASS. Toasts and the static error pages use `aria-live`; kitchen boards announce connection problems as text |

## Findings

| ID | Route / component | Evidence | Current | Expected | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|
| A11Y-01 | `layouts/app`, `layouts/error`, login | `<html lang="id">`; the copy is English | Screen readers read English with Indonesian rules | `lang="en"` | Change the attribute in the three layouts. If Indonesian copy is planned, set it per locale. The header date ("Jum, 25 Des 2026") is also Indonesian: decide the locale together. | P2 | XS | None |
| A11Y-02 | Login; public ticket form and status; Staff and Security search; Support Tickets filter; Email Reports; Cost Alert settings; Printer logo upload | Probe "unlabeled": 21 fields. Login has visible `<label>` elements without `for`, and inputs without `id` (`auth/login`, lines 155 and 176). Search fields have only placeholders. | Fields have no programmatic name, or only a placeholder | Every field has a tied label (`for`/`id`, or the label wraps the input); search fields get a visible or `sr-only` label | Add `for`/`id` pairs and `sr-only` labels | P2 | S | None |
| A11Y-03 | `layouts/app` | First Tab stop is the sidebar logo; reaching the page content takes 10+ Tabs | No "Skip to content" link | The first focusable element is a skip link to `main` | One visually hidden link that appears on focus | P2 | XS | None |
| A11Y-04 | Contrast (shared) | `04`, AS-01 to AS-04 and AS-11 | – | – | See `04` | P1–P2 | XS–S | Low |
| A11Y-05 | Print receipt and print summary pages; Change Password | Probe: no `h1` | No `h1` | One `h1` (it may be visually hidden on print views) | Add one | P4 | XS | None |
| A11Y-06 | Routing matrix | Heading skip from `h1` to `h3` | Skipped level | Sequential headings | Change the `h3` to `h2` | P4 | XS | None |
| A11Y-07 | Shell | `h2` "Navigation appearance" on every page, before the content headings in DOM order | Screen-reader heading lists start with a settings panel | Panel heading inside a `dialog` or `aside` with `aria-labelledby`, not in the page outline | Make the panel a `<dialog>`, or label the region without a heading | P4 | XS | None |
| A11Y-08 | Text size (shared) | 804 uses of 10–11 px text | Small text, often muted | 12 px minimum outside badges | See AS-14 | P3 | M | Low |
| A11Y-09 | Kitchen boards | "Connection problem. Unexpected end of JSON input" | A raw JavaScript error message is shown to staff when a feed answers with an empty body. Seen in the replayed shots, where the scratch server returned 204; a real outage gives the same text. | "Can't reach the portal. Retrying…" with the technical detail in the console | Map fetch and parse errors to plain text in the board script | P3 | XS | None |
| A11Y-10 | Error pages | `layouts/error` | Infinite float and glow animation (allowed motion) | Ends within 5 s, or has a pause | ERR-04 | P3 | XS | None |

## Accessibility of restricted data

Restricted data is covered in `08`.

- **Employee names:** 0 leaks in HTML, JSON, `data-*`, chart payloads or tooltips.
- **Exports:** limited to Administrator and Manager.
- **Raw evidence and sender-name search:** behind `kitchen.investigation.raw`.
- **Error pages:** they leak nothing.
