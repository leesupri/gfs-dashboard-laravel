# 41. Phase 6E.4: public ticket and print acceptance

**Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, uncommitted, on top of `b3b5d7c`. **Status:** ready for owner review.

Nothing was printed. No printer, spooler or print queue was opened. Print views were checked with Chromium print emulation (`Emulation.setEmulatedMedia`, media `print`) and `Page.printToPDF` in headless Edge. A PDF shows page layout. It is not proof of how a thermal printer renders the roll. No mail was sent: ticket pages were rendered on isolated SQLite with the array mailer.

## 1. Public ticket pages (RM-17)

### 1.1 States covered

| State | Page rendered | Notes |
|---|---|---|
| Submission form | `tickets/create` | Every field labelled; "Every field is required" stated once |
| Validation errors on submission | `tickets/create` after an invalid post | `role="alert"` summary naming each field, `aria-invalid` on each failing field, red border plus text |
| Confirmation | redirect after a valid submission | Ticket number and next step |
| Lookup form | `tickets/status` | Number and email together |
| Validation errors on lookup | `tickets/status` after an invalid post | Message under each field, `role="alert"` |
| Status found | `tickets/status?number=…` after a matching lookup | Status, replies, "Forget this ticket on this computer" |
| No match (wrong email, unknown number, access no longer held) | `tickets/status` after a mismatched lookup | One neutral answer for every case, unchanged from 6E.3 |
| Forgotten on this computer | redirect after "Forget this ticket" | "The ticket is no longer shown on this computer. Enter its number and email address to see it again." |
| Rate-limit refusal | the 429 response from 25 submissions in a minute | Calm wording, no retry loop |
| Unavailable | 500 and 503 through the public error frame | Light Farmstead frame, no internal navigation |

There is no separate "email verification" step: the lookup asks for the ticket number and the submitter's email together, as before. The empty state is the lookup form on its own.

### 1.2 What changed and what did not

**Changed (templates only):**
- `layouts/error`: light public frame, no infinite motion.
- `tickets/create`, `tickets/status`: design tokens, 44 px fields and buttons, copy rewritten in plain words, error summary bullets with a hanging indent.

**Not changed:**
- `TicketController`, its routes and validation rules.
- The honeypot, the durable submission key and the `notified_at` claim.
- The rate limits, mail, privacy note and forget behaviour.

The 6E.1 to 6E.3C ticket tests pass unchanged in the full suite (§3 of `38`).

### 1.3 Measurements

Six ticket pages are in the main 771-shot set (54 shots from 320 to 1920 px, light and dark, scaling and zoom): the form, the confirmation, the lookup, a found ticket, the no-match answer and the 429 refusal. The three states added in this phase (submission errors, lookup errors, forgotten) were shot separately at 320, 390 and 1440 px light and 1440 px dark (12 shots), on the final build.

| Measure | Before (54 shots) | After (54 + 12 shots) |
|---|---|---|
| Text flagged below AA contrast | 219 | **0** |
| Phone targets under 44 px | 87 | **0** |
| Text below 12 px | 0 | 0 |
| Pages with horizontal overflow | 0 | 0 |
| Fields without a label | 0 | 0 |
| Exactly one h1, no skipped heading level | yes | yes |
| JavaScript errors | 0 | 0 |

## 2. Print views

### 2.1 Results

| View | Paper | Colour in print (elements) | Text below 10 px | Controls printed | Clipped | Pages (PDF) |
|---|---|---|---|---|---|---|
| Receipt (`print/receipt`) | 80 mm | 19 → **0** | 22 → **0** | 0 | 0 | 1 |
| Summary Sales (`print/summary-sales`) | 80 mm | 37 → **0** | 84 → **0** | 0 | 0 | 2 * |
| Item Sales (`print/item-sales`) | 80 mm | 16 → **0** | 93 → **0** | 0 | 0 | 2 * |
| Recovery ticket | 58 mm | 0 | 6 → 6 (exception) | 0 | 0 | 1 |
| Recovery ticket | 80 mm | 0 | 0 | 0 | 0 | 1 |
| Sales receipt (`sales/{id}/receipt`) | A4 portrait | 59 → **0** | 0 | 0 | 0 | 2 |
| Sales receipt | A4 landscape | 59 → **0** | 0 | 0 | 0 | 2 |
| Report preparing | A4 | 10 → 8 (dark token inks, ≥ 5.27:1 on white) | 0 | 3 → **1** | 0 | 1 |

\* The PDF is cut into Letter pages because the thermal layout asks for `size: 80mm auto`. A roll printer feeds continuously, so this page break does not exist on paper.

"Colour in print" counts text elements whose printed colour is not black. Every thermal and A4 print is now solid black on white, which is the black-and-white case.

### 2.2 Defects fixed

| Defect | Before | After |
|---|---|---|
| Grey and coloured thermal text (#555, #444, #666, green, red): a thermal head prints a single density, so grey text can come out dithered or faint (not verified on paper) | 72 elements across three views | All black in print. The screen preview keeps its colours; its green moved from #16A34A (3.30:1) to #15803D (5.02:1) |
| Item Sales quantity and revenue columns touched | "384" and "33.191.095.260" printed as "38433.191.095.260" | 2 mm gap: "384  33.191.095.260" |
| A4 sales receipt header | White on forest. Browsers drop backgrounds in print, so it printed white on white | Black on white with a rule, logo in its own colours |
| A4 totals split across pages | Landscape: payments and totals split over two pages. Portrait: "Balanced 0" alone on page 2 | The summary block (subtotal to balance) is kept together on one page in both orientations |
| Report preparing printed its buttons | "Check now" and "Back to portal" on paper | Hidden in print. The brand link remains as text |
| Thermal toolbar | "🖨 Print" and a decorative arrow | "Open print dialog", 44 px buttons, never printed |

### 2.3 Recovery tickets

Both widths open with **REPRINT / DUPLICATE · NOT A NEW ORDER** in a ruled box. The same line, the reference and "page n/m" repeat at the foot. Station, table, order number, bill, original send and terminal time come first, then the item lines with modifiers, then the "check with the station" instruction and the reason, requester and authoriser. The ticket is one page at both widths and nothing is split.

The 58 mm ticket prints its metadata (`.muted`) at 9 px Courier: 6 elements, recorded as an exception. At 10 px body size a 58 mm roll holds about 30 characters a line, and the metadata is not needed to cook.

### 2.4 Remaining

| Item | Status |
|---|---|
| The portal's thermal views (receipt, Summary Sales, Item Sales) are 80 mm only | At 58 mm width they overflow by 53 px, before and after. Only the recovery ticket has a 58 mm layout. Owner question: is any 58 mm printer used for portal reports? |
| Paper | Not verified. Needs one test print on each printer model by the owner |
| Long descriptions | Wrap inside their column on every view (Item Sales with long Indonesian names verified) |
| Repeated table headings | `thead` repeats on A4 (`display: table-header-group`) |
