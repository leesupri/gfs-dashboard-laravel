# Changelog

All notable changes to GFS Portal. The version shown in the app (footer, System Health) comes from
`config/brand.php` (`version`); bump it there and add an entry here with each release.

## [1.1.4] - unreleased

### Dashboard visual hotfix

Corrects the Dashboard display problems found in production acceptance of v1.1.3. Figures, filters,
permissions, themes and navigation modes are unchanged, and so are the v1.1.3 load times. Details:
[docs/report-performance.md](docs/report-performance.md), section 10.

- **Charts froze, and Top Selling Products appeared blank.** The page replaced Chart.js's default
  animation settings with its own object. That dropped the setting Chart.js uses to animate colours,
  so the first colour animation failed with `this._fn is not a function` and stopped every chart's
  animation:
  - the Department and Payment doughnuts stopped part-way, for example at 17–56° of 360°;
  - the bars of Top Products, Outlets and the daily trend stayed short or empty;
  - charts no longer resized after a navigation change or window resize, so a canvas could stay
    wider than its card and cause a horizontal scrollbar.

  v1.1.3 triggered it on every load, because the Top Products chart changed colour right after being
  drawn. The settings are now added to Chart.js's own defaults, and Top Products is drawn with its
  data from the start. Chart areas are also kept inside their cards, so a canvas cannot widen the page
  while it is being resized.
- **Sales / Day** showed "—" for a one-day period. It is now Total Sales divided by the period's
  calendar days, both ends included:
  - Days after today are not counted.
  - A period that includes today says "today so far".
  - A period with no sales shows 0; one that has not started yet shows "—".
- **Hourly Sales** shows only the trading hours: from the first hour with sales to the last, with any
  empty hours in between.
  - Early openings and closes after midnight are followed automatically; after-midnight hours appear
    after 23:00.
  - The figures per hour are unchanged and there is no extra query.
  - The line no longer swings above the busiest hour or below zero.
  - The tooltip also shows the number of bills.
- **Top Selling Products leaves out modifiers**: the items Quinos flags as modifiers, such as toppings,
  "no sugar" and cooking notes. They still count in Sales by Department and Sales by Category.
  Set-menu components are not modifiers and stay.
- **Top Selling Products counts cheese and cold cuts in packs.** These items (unit "Gram" in Quinos:
  the Cheese category and the Frozen Food cold cuts) are rung up in grams, so 1 kg of cheese counted
  as 1,000 and pushed them to the top of the Quantity ranking. They now count one per 250 g pack, and
  the chart note says so. Revenue and the department and category figures are unchanged.
- **Smart Report Cache.** Because the top-10 lists changed, the Dashboard's `calc_version` went from
  2 to 3. Only Dashboard entries are affected: each period is calculated again on its first visit, and
  nothing needs clearing. Sales / Day and the hourly window are worked out from the cached figures on
  every page view.

## [1.1.3] - unreleased

### Dashboard performance

The Dashboard opens in a fraction of the time when not cached; every card, chart, filter and permission
is unchanged, apart from the two chart corrections below. Details, measurements and production checks:
[docs/report-performance.md](docs/report-performance.md), section 9.

- **Speed.** The department, category and top products charts each read a Quinos view over the whole
  history, about 4.7 s each, whatever the period. They now share one read of the period's own
  lines. The payment chart reads the payment lines directly instead of the payment view.
  - Uncached calculation, local copy: 1 day 14.5 s → 0.02 s; 30 days 14.3 s → 0.10 s; 90 days
    14.4 s → 0.25 s; 1 year 16.0 s → 1.8 s. Whole page uncached 0.03–1.8 s; cached 0.014 s.
  - Quinos queries: 8 → 6. PHP memory stays under 1 MB.
- **Same figures.** In nine test periods every card, chart value and total is identical to v1.1.2, and
  matches Summary Sales and the recorded bills. In Top Products, items that tie on quantity at the
  10th place are now chosen in name order; before, the choice was arbitrary.
- **Payments.** Voided payments and the payments of voided checks are now excluded explicitly. Quinos
  already removes their payment method, so the figures do not change.
- **Top Selling Products: Quantity / Revenue toggle.** The chart showed quantity and revenue on one
  axis, so the quantity bars were invisible. It now shows one ranking at a time on its own axis:
  - **Quantity** (default) is the 10 items sold most, as before.
  - **Revenue** is the 10 items with the highest revenue before discount. It is its own top 10,
    calculated from the same data with no extra query.
  - The tooltip shows both figures and the full item name.
  - On phones, long names are shortened and revenue ticks read "100 jt".
- **Outlet Comparison colours** now follow the outlet, not its rank: HALL green, BALKON amber, VIP
  blue, OTHER grey. These are theme steps for light and dark, checked for colour-vision separation and
  contrast.
- **Smart Report Cache.** The Dashboard's cached data gained the revenue ranking, so its
  `calc_version` went from 1 to 2. This targeted change affects Dashboard entries only: each period
  is calculated again on its first visit, and old entries expire and are pruned as usual. Do not clear
  the cache. Other reports are unaffected; settings and warming (off) are unchanged.
- **Shared code.** Sales, Summary Sales and the Dashboard now share the order-line and payment-line
  queries (`QuinosSql`, `SalesPayments`). Summary Sales figures are unchanged.
- **Tests.** Dashboard reconciliation tests on hand-checked bills, including both top-10 rankings and
  the cache version. A regression test checks 6 queries, no Quinos views, and every query bounded by
  `dateIndex`.
- **Production requirement.** Check 7.1 in docs/report-performance.md (`dateIndex` matches the bill
  date) must pass before deploying, as for v1.1.2.

## [1.1.2] - unreleased

### Sales payment accuracy

The paid amounts on the Sales page now come from the payments recorded in Quinos: the amount received
minus change, with voided payments left out. Rules, old and new values per period, and production
checks: [docs/report-performance.md](docs/report-performance.md), sections 2.1, 5.3, 6 and 7.

- **Paid Total and Diff** (Sales export, receipt popup):
  - The paid total used to be the bill total repeated once per payment line, so a bill paid by cash
    plus card showed twice its total. It is now the sum of the bill's own payment lines.
  - Diff = paid − bill total. A negative Diff is shown as **Outstanding**, a positive one as
    **Overpaid**, otherwise Balanced.
  - Example: bill 500,000; cash received 300,000, change 50,000; debit 250,000. Paid 500,000, Diff 0.
  - In the local data for the year to 5 Dec 2026, 1,479 of 21,110 bills had a wrong Paid Total. Now no
    bill shows a difference that was not recorded.
- **Payment cards** (Cash, EDC, QRIS, Other):
  - Each payment line now counts in its own card: the cash part of a cash + card bill in Cash, the card
    part in EDC. MIXED bills used to appear on no card.
  - The four cards add up to the paid total of the period. For example, 30 days went from
    Rp 335,420,750 to Rp 355,566,750, which equals Gross Sales.
  - A card's count is the number of bills that used that method.
- **Voided payments** pay nothing. They still appear, unchanged, in Summary Sales VOID PAYMENT, and void
  checks in VOID CHECK. Summary Sales Payment and Cashier now exclude voided payments and the payments of
  voided checks explicitly. Quinos already clears their payment method, so the figures are unchanged
  locally.
- **Bills without an invoice number** (duty meal, compliment) show their own recorded payment, no longer
  "-" with paid 0. Every row shown as OTHER is included in the "Other" payment filter.
- **Receipt popup**: amount per method (received minus change, with received and change shown when change
  was given), Paid, and Diff with Balanced / Outstanding / Overpaid.
- **Printed receipt**: amount received per method and the change recorded. Its item lines are the
  popup's.
- **`/sales/{invoiceId}`** (route `sales.show`) works again. It shows the existing invoice page with the
  popup's figures. It returns 404 for an unknown invoice number, and `0` or zero-padded numbers never
  match a bill without an invoice number.
- **Today restriction**: users restricted from today's figures can no longer open today's invoices through
  the invoice link, the receipt or the printed receipt (403 until the day is closed).
- Same XLSX columns (Paid Total and Diff keep their places); no Quinos, database, cache, `.env`, Docker or
  Cloudflare change.

### Sales and Summary Sales performance

Same figures, columns, filters, exports, routes and permissions, apart from the payment corrections
above. Only how the data is read changed. Details, measurements and production checks:
[docs/report-performance.md](docs/report-performance.md).

- **Summary Sales**: the sections no longer read the Quinos views (`v_order_index`,
  `v_void_order_index`, `v_sales_index`, `v_payment_index`, `v_discount_index`, `v_nosales`). Read with a
  date filter, `v_order_index` took about 4.7 s whatever the period and was read five times. The same
  joins and conditions are now written out on the base tables. Department, Category, Discount per
  Department, Profit and Item per Category share one read of the item lines. Locally, one day went from
  27.5 s to 0.07 s and 90 days from 28.2 s to 0.66 s.
- **Sales**: the payment summary of each bill (bucket, methods, paid total) used to be calculated for
  every invoice in the sales history, on every page and export query. It is now calculated only for the
  bills of the period, and without a payment filter or search only for the 16 bills on the page.
  Summary cards and the payment breakdown still cover every bill of the period. Locally, one day went
  from 1.0 s to 0.01 s and one year from 8.2 s to 0.6 s.
- Bills of a period are also bounded by `tbl_sales.dateIndex` (indexed, yyyymm of the bill date), as the
  Void, Item Sales and Sales Consumption reports already do. `tbl_sales.date` has no index.
- Void Payment in Summary Sales narrows its scan by bill date with the 31-day margin of the Void
  Payment report. No-sales cost totals only the period's no-sales bills.
- Sales list order: bills with the same time (or total) and no invoice number used to come back in
  any order, so one could appear on two pages. They are now ordered by bill id after the existing
  order.
- Equal-value groups in Department and Category (for example two Rp 0 categories) are listed in
  name order. Before, their order was not fixed.
- No new indexes, views, procedures or migrations on Quinos; read-only SELECTs that MySQL 5.0 accepts.
  Smart Report Cache settings, keys and invalidation are unchanged.

### Version

- 1.1.1 → 1.1.2 (`config/brand.php`).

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
