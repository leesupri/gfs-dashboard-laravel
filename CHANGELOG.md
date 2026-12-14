# Changelog

All notable changes to GFS Portal. The version shown in the app (footer, System Health) comes from
`config/brand.php` (`version`); bump it there and add an entry here with each release.

## [1.1.1] - unreleased

### Order Board accuracy

- Bill totals are the values Quinos recorded for the transaction (as in the Quinos Invoice Detail
  report): **Bill Total**, with Subtotal, Discount, Service, Tax and, when present, Rounding, Delivery
  and Extra. The old "Net Total" was the item subtotal less line discounts, without service charge or
  tax; "Gross" is now labelled Subtotal. Payments and change are not shown as sales. Filters never
  change a bill's totals.
- Items are read from the sales lines themselves instead of `v_order_all`, which dropped free modifiers
  flagged "no report" and lines whose item is missing from the item master. Lines follow the invoice
  order; each modifier (paid or free, by `parent_id`) sits beneath its item, indented. A modifier whose
  item is not on the bill keeps its own row and is marked; lines missing from the item master are kept.
- Badge counts items and modifiers separately ("5 items · 3 modifiers"); the quantities are in its
  tooltip. Voided lines are not shown and are counted in a note.
- A department, category or search filter shows a matching item together with all its modifiers, and
  says how many of the bill's lines are shown.
- Every recorded invoice is listed, Rp 0 invoices included: bills without an invoice number are no
  longer merged into one card, and bills whose only lines the view used to drop (e.g. a Rp 0 "Take
  Away Food") are listed. "Ordered by / at / station" now see those lines too.
- Partially voided lines (items and modifiers) show the remaining quantity and amount. A modifier
  whose item was voided keeps its row, marked "item voided"; one whose item is not on the bill is
  marked "item not on this bill".
- Faster: 4 queries per page whatever the number of bills (5 with a line filter); no query per bill.

### Production Summary on phones

- The page no longer zooms out on phones. The screen-reader label of the warnings column was
  positioned outside the table's horizontal scroller and widened the page to about 760 px; the table
  scrollers now contain it. Layout only: no calculation, filter or export changed.

### Version

- 1.1.0 → 1.1.1 (`config/brand.php`).

## [1.1.0] - unreleased

### Adaptive navigation

- New **Navigation appearance** panel in the user menu. Each staff member chooses the menu layout on
  their own device; **Docked stays the default**, so nobody's layout changes until they choose.
- Desktop layouts: Docked, Overlay, Push, Reveal, Icon rail, Expanding (hover or click, with pin) and
  Floating. The header menu button is kept in every layout.
- Menu organisation: Grouped, Accordion or Two-level.
- Phones: Drawer (default), Bottom bar or Floating pill. The bars show Home and up to three permitted
  pages plus More, with short labels sized for 320 px screens; the full menu name stays the accessible
  name. In these modes the bar sits above a compact footer at the bottom of the screen (copyright,
  version and in-house credit kept), so neither covers page content, pagination or action buttons.
  The desktop and drawer footers are unchanged.
- One permission-filtered menu (`App\Services\Navigation\NavigationMenu`) feeds every layout: no
  unauthorised links, the menu is built per request and per staff member, and there are no extra
  queries per menu item. Route permissions are unchanged.
- Preferences are stored in the browser (`localStorage`, one entry per staff member per device; key
  `gfs-nav:v1:<hash>`). No database table, no migration. **Reset to default** in the panel restores
  the production layout; invalid stored values fall back to it.
- Accessibility: keyboard operation, tooltips on icon-only menus, focus kept inside modal menus and
  returned to the menu button, `aria-current` on the open page (detail pages included), reduced
  motion honoured, plus a Motion switch in the panel.
- Safe-area insets (notch, home indicator) respected in every phone and landscape layout.
- Layering: phone bars sit below page dialogs, receipt popup, dropdowns and the loading overlay.
- QHD and large screens: fixed sidebar widths; the Welcome page grid grows to 6 columns on wide screens.
- Menu icons: ticket icon fixed; new receipt, card, tag and gauge icons.
- No new dependencies. No changes to reports, report cache, XLSX exports, mail, Docker or Quinos access.

## [1.0.1] - unreleased

### Production reports (hotfix, deployed before this release was numbered)

- Production Summary and Production Card reworked; new **Production Detail** report with advanced filters.
- Production exports standardised to XLSX.
- Today's production data protected for restricted staff; new permission `reports.productionDetail`
  (not assigned to anyone automatically).
- Production cost reconciliation improved.
- Custom 503 maintenance page; favicon standardised on all pages; error page mascot optimised;
  sidebar active label contrast fixed.
- No database migrations; Quinos stays read-only.

### Microsoft Graph mail transport

- New mailer `graph` (`MAIL_MAILER=graph`): e-mail is sent through Microsoft Graph `sendMail` as the
  one authorised mailbox (`GRAPH_MAIL_SENDER`), using the app registration's existing **Mail.Send**
  application permission and Exchange application RBAC scope. No new permission is requested.
- OAuth 2.0 client credentials. Access tokens are cached encrypted, renewed 5 minutes before expiry,
  and refreshed by one process at a time.
- Attachments are sent in the single sendMail request: under 3 MB each, and at most 4 000 000 bytes per
  request. A larger message is refused with a reason. Attachments are never dropped and reports are
  never cut.
- Failures are classified as retryable (429 throttling, connection failures verified to have happened
  before sending, Entra ID token errors), permanent (sender, size, permission, configuration) or
  **outcome unknown** (time-out after sending, sendMail HTTP 500/502/503/504). An unknown outcome is never
  resent automatically, because Graph may already have accepted the message. 503 is treated as unknown on
  purpose (conservative release decision); a 503 from the token endpoint stays retryable.
- Retry-After is read as seconds or as an HTTP date.
- HTTP 202 is recorded as "accepted by the mail service", not as delivered. The report e-mail history
  has a new status, **Outcome unknown**.
- Scheduled report e-mails:
  - Temporary failures (429, or verified no-connection before sending) are retried for the affected
    recipients only, at most 3 attempts a day, 15 then 30 minutes apart, or later when Retry-After asks
    for it. Retry-After is never shortened: a retry that would fall after midnight is not made.
  - Accepted recipients are not e-mailed again automatically, and unknown outcomes and permanent
    failures are never retried automatically.
  - Retry state is kept in the existing database-backed application cache, so it survives container
    restarts. A per-schedule lock stops overlapping sends.
  - If the retry state is missing after today's automatic send already ran, nobody is e-mailed again
    (fail safe; shown in "Last run").
  - Duplicates are avoided, but exactly-once delivery is not guaranteed (see the guide).
  - Previously a failure was retried every 5 minutes, without limit, rebuilding the reports each time.
  - "Last run" now reads Accepted, Partly accepted, Outcome unknown or Not accepted, per recipient.
  - "Send now" still sends to everyone on request.
- Menu cost alert deliveries:
  - Permanent failures are not retried automatically.
  - Unknown outcomes are recorded like a stale "sending" delivery, so neither retries nor "Retry failed"
    send them again.
  - Automatic retries never run before Retry-After; a Retry-After beyond 24 hours stops automatic retries
    instead of retrying early.
- Replies go to support: every e-mail without its own Reply-To gets `support@pimsgundaling.com`
  (`MAIL_REPLY_TO_ADDRESS`), with any mailer. A Mailable's own Reply-To wins. The support mailbox needs
  no Graph access.
- Daily Cost Alert, menu cost reminders and helpdesk ticket e-mails are still sent once and never retried.
  Their failures are now logged (outcome unknown / not accepted (permanent) / not accepted), with ticket
  numbers, not visitors' addresses.
- Helpdesk: a failed confirmation e-mail no longer skips the copy to the support inbox.
- The Cost Alert test e-mail reports each recipient's result.
- Report e-mail history shows "Accepted" instead of "Sent"; the stored status value is unchanged.
- The size check runs on the exact request body and names each attachment with its size.
- Access tokens and message bodies are marked `#[\SensitiveParameter]`, so they never appear in stack
  traces.
- New command `php artisan mail:graph-test`, with `--dry-run`, `--check-token`, `--to` and `--yes`.
- SMTP stays available (`MAIL_MAILER=smtp`). There is no automatic fallback between the two. SMTP
  authentication is blocked by Security Defaults, so switching back to SMTP does not guarantee delivery
  (see the guide, section 8).
- Guide: [docs/microsoft-graph-mail.md](docs/microsoft-graph-mail.md).

### Version

- One source of truth for the version: `config/brand.php`. `APP_VERSION` in `.env` is no longer read.
- No database migrations and no new dependencies.

## [1.0.0]

- First numbered release of GFS Portal.
