# Menu Engineering Cost Alerts

Status: **validated, not deployed** (cost-integrity correction of 9 Dec 2026 included: section 2.5). Two migrations belong to this feature (`2026_12_09_000001` creates the tables, `2026_12_09_000002` adds the `cost_source` columns). Neither has been applied to production. On the development PC both were applied to the local app database by manual `php artisan migrate` runs on 9 Dec 2026. The cost-integrity correction needs no further migration. Every automatic feature **and e-mail delivery** is **off** until an authorised administrator turns it on. No permission is granted to anyone automatically.

This feature extends the existing **Menu Engineering** report (`reports.itemEngineering`). Staff can flag menu items whose **current calculated recipe cost** is too high compared with the selling price, send that information to the right people, and track what was done about it. All alert data lives in the application database (`db_gfs_dashboard`). The Quinos database (`db_gundaling`) is only ever **read**.

> **What the numbers mean.** "Recipe cost" is what the item's recipe costs **now**, built from the current ingredient costs and recursive sub-recipes with UOM conversion, exactly as the Menu Engineering report calculates it. It is **not** the historical cost of goods sold for the reporting period. Quantities and sales come from the chosen period. Emails, pages and exports all say this.

---

## 1. What did not change

| Area | Status |
|---|---|
| Menu Engineering calculations: Price 2 with Price 1 fallback, recursive sub-recipes, UOM conversion, quantity, Star/Plowhorse/Puzzle/Dog (70 % popularity rule), category and overall modes | Cost **values** unchanged (identical on every synthetic benchmark). **Changed on 9 Dec 2026** (section 2.5): an incomplete sub-recipe now makes every parent incomplete, and cost %, margin, contribution, classes and averages use **verified** costs only. Alerts use the same report rows. |
| Report name, route names, existing permission `reports.itemEngineering`, filters, purchasing view, Excel export | Unchanged. The export also accepts the new optional `cost_alert` filter. |
| Theme, dark mode, responsive layout, Alpine animations | Unchanged. New UI uses the existing components and classes. No GSAP. |
| **Daily Cost Alert** (`cost:check-daily`, `COST_ALERT_EMAIL`, `cost_alert_sent_{date}` guard) | Untouched and independent. It still runs every 30 minutes, and its schedule is checked by a test. |
| Smart Report Cache, Phase 2.3 scope, Zabbix | Untouched. Alerts **reuse** its protections and add no Zabbix integration. No Phase 3 SQL optimisation. |

---

## 2. How severity is decided

Each sales item is evaluated against the thresholds that apply to it:

| Severity | Rule |
|---|---|
| **Critical** | Recipe cost is above the selling price, so every sale loses money (negative margin). |
| **High** | Cost % ≥ the high threshold (default **60 %**). |
| **Warning** | Cost % ≥ the warning threshold (default **45 %**). |
| **Data issue** | The cost cannot be verified: no recipe, an ingredient without a cost or unit conversion **at any sub-recipe level**, an invalid quantity or yield, a recipe loop, a calculation limit, or no selling price. **Never treated as zero cost**, never given a cost %, never compared with older values, and costs are shown with a `*` (partial or reference). |
| Below thresholds | Below the warning threshold. |

These labels are deliberately **not** called "target": see 2.2.

**Price 1 fallback.** When Price 2 is empty, Price 1 is used, as in the report. Such items are marked "Price 1 fallback" everywhere: page badge, filter, email and stored alert.

**Cost increase** (default **10 %**) is reported against the last *verified* snapshot taken before today (section 5). It is shown as an extra reason, not as a severity of its own.

### 2.1 Threshold precedence

Thresholds can be set globally and overridden per department, category or item. Each value is resolved separately, so an item policy can override only the high threshold while the category's warning threshold still applies:

```
Item  >  Category  >  Department  >  Global default
```

The alert stores which level each threshold came from, for example "Category: Mains".

### 2.2 Report target ≠ alert thresholds

There are two different limits, and they never influence each other:

| | **Cost % target** (report) | **Alert thresholds** (this feature) |
|---|---|---|
| Where | Filter on the Menu Engineering page | Settings → Menu Cost Alerts, per department / category / item |
| Default | 35 % | warning 45 %, high 60 %; critical = cost above price |
| Effect | Colours the cost % column and counts the "Above target" card | Decides alert **severity**, the badge, *Select all flagged*, and what automatic detection reports |
| Creates or changes alerts | **Never** | Yes |

The page says this in a note under its cards, the badge tooltip shows each item's thresholds and where they came from, and the settings page explains it next to the threshold fields. The card for alerts is called **"At/above alert threshold"**. The report's own target logic and every financial calculation are unchanged.

### 2.3 Boundaries

- Cost % is compared **at one decimal**, exactly as it is displayed: 44,96 % shows as 45,0 % and counts as 45 % (warning). What the user sees is what is evaluated.
- Thresholds are stored and validated with **at most one decimal** (`45`, `45.5`); a second decimal is rejected with a validation message.
- "At or above" is inclusive: 45,0 % with a 45 % warning threshold is a warning; 60,0 % with a 60 % high threshold is high.
- **Critical** needs the recipe cost to be above the price by more than Rp 0,005, so rounding noise cannot create a critical alert; cost = price is high, not critical.
- Precedence is resolved per value (2.1), and a stored global "high" that is not above "warning" falls back to the defaults on read.

### 2.4 Cost sources

Every evaluated item records **where its cost came from**. The source is stored on alert items and snapshots (`cost_source`) and shown under each cost on the page, in the preview, on the alert detail and in the e-mail:

| `cost_source` | Shown as | Verified cost? |
|---|---|---|
| `recipe` | recipe cost | **Yes**: the only verified source |
| `recipe_incomplete` | recipe incomplete | No (data issue) |
| `inventory_average` | avg cost · reference | No: item without a recipe, Quinos average cost |
| `purchase_price` | purchase price · reference | No: purchase price ÷ purchase-to-inventory conversion |
| `last_purchase` | last purchase · reference | No (last-purchase cost basis only) |
| `unknown` | no cost data | No |

An item **without a recipe stays a data issue**, even when it has a reference cost. The reference cost is shown (marked `*`) so people can judge it, but it is never used to decide warning / high / critical, and the application never silently falls back to `purchasePrice` or `averageCost` as if they were a recipe cost.

**Why resale items are not assessed automatically (yet).** A read-only profile of the local Quinos copy (aggregates only) found 127 active sales items without a recipe:
- 74 are neither purchased nor stocked and have no cost at all (services, open items and similar); Quinos itself recorded a unit cost of 0 when they were sold.
- 53 are purchased and stocked with an inventory unit equal to the purchase unit (conversion 1). 25 of them have an average cost, which for 23 is within 20 % of the purchase price. Only 2 were sold in the last 60 days, and for both the unit cost Quinos recorded at sale was within 5 % of the average cost.

That is too little evidence to decide automatically which items are true resale items. "No recipe" does **not** mean "resale item".

In the Menu Engineering report these items show their reference cost and an indicative "x % ref." under the empty Cost % column, but get **no** verified cost %, margin, contribution or menu engineering class, and do not count in the averages.

**Requirements for a future validated inventory-cost method** (not built):
1. An explicit, audited "confirmed resale item" decision per item, stored in the app database and made by an authorised person (Accounting with Store), never inferred from "no recipe".
2. A cost freshness rule (for example: average cost updated, or a purchase received, within N days) and a plausibility check against the last purchase price (for example within 20 %), both configurable.
3. A defined inventory unit = selling unit (conversion 1), or a validated conversion.
4. Its own cost source label (`validated_inventory`), shown everywhere, and kept separate from recipe costs in snapshots and comparisons.
5. A periodic review list of confirmed items whose cost failed the freshness or plausibility check.

**Proposed model (future, not implemented):** a costing source per item, `recipe` / `inventory average` / `validated purchase` / `unknown`, where `inventory average` or `validated purchase` is only used for items that an authorised person has **confirmed as resale items** (for example a per-item flag in the app database, never in Quinos), and only while the cost is fresh and plausible. Until that confirmation exists, these items remain data issues with their reference cost visible.

### 2.5 Recipe cost completeness (nested sub-recipes)

**Root cause of the old gap.** A parent recipe asked each sub-recipe only for its cost per unit and its loop flag. The sub-recipe's own count of missing lines was not passed up, so a sub-recipe with one uncosted ingredient (but a positive partial cost) looked complete to every recipe that used it.

**Now:** a recipe is **complete** only when every line, at every level, has a verified cost. Anything below makes the line, its recipe and **every parent above it** incomplete:

| Issue | Meaning | Suggested department |
|---|---|---|
| Ingredient has no cost | no average cost, purchase price (or last purchase) and no recipe | Purchasing / Inventory (Store) |
| Sub-recipe has no recipe lines and no cost | an item with a yield above 1 but no recipe and no cost | Kitchen (recipe owner) |
| Ingredient or sub-recipe not found | the recipe line points to an item missing from the item master | Kitchen (recipe owner) with IT / Support |
| No inventory → recipe unit conversion | conversion 0 or empty | Inventory (Store) |
| Ingredient quantity is zero or negative | invalid recipe quantity (the line is not costed) | Kitchen (recipe owner) |
| Recipe yield is zero or negative | invalid production (a yield of 1 is used for the partial cost) | Kitchen (recipe owner) |
| Recipe loop | a recipe uses itself through its sub-recipes | Kitchen (recipe owner) with IT / Support |
| Calculation limit | sub-recipes nested deeper than `MENU_COST_RECIPE_MAX_DEPTH` (12), or more than `MENU_COST_RECIPE_MAX_LINES` (250 000) lines in one run | IT / Support |

The department is a **suggestion** printed with the evidence; nothing is routed automatically.

- **Partial cost is kept** and shown as "partial · not verified" (a lower bound: the missing parts can only add cost). The Cost % column stays empty, with an indicative "≥ x % partial" underneath. Missing parts are **never** replaced by zero or by a guessed cost.
- **Verified figures only.** Cost %, margin, contribution, the Star/Plowhorse/Puzzle/Dog class, the "Above target" and "Cost above price" flags, the cost % filters, the summary averages, alert severity (warning / high / critical), cost-increase comparisons and verified snapshots use complete recipe costs only. Incomplete items still produce **data-quality alerts**.
- **Comparison population.** Popularity (menu mix, the 0.7 ÷ N rule) still counts **every item on the menu**, because it only needs sales. The profitability benchmark (sales-weighted average contribution) is computed over **verified items only**, so a partial cost cannot move another item's class. An unverified item shows its mix but no class. The summary's "Sold cost %" and "Total contribution" are over verified items; "Cost not verified" counts the rest.
- **Evidence** for each incomplete item: the sub-recipe path from the sales item down, the affected ingredient or sub-recipe, the problem, the partial cost, the price source, the costing time and the suggested department. It is shown in the item detail, in the preview, on the alert page and in the e-mail, and **stored inside the alert's immutable item snapshot** (`ingredients[].issues`), so later Quinos changes never alter sent evidence. At most 20 issues are listed per recipe (all are counted) and 5 per ingredient in a stored alert.

**Effect on the local Quinos copy (read-only check, 9 Dec 2026):** of 869 sales items with a recipe, 858 are verified and 11 incomplete; 1 of those was counted as complete before this correction. 54 sales items without a recipe now show a reference cost only.

**Calculation.** The recipe graph is analysed once per run (loops and nesting depth found up front, without recursion), then every recipe is costed **once** and reused by all its parents within that run. A run never mixes cost bases, price levels or calculation times: everything is recalculated for each run and request. Sub-recipe ingredient trees are built only for the single item opened in the detail view.

---

## 3. Using it

### 3.1 On the Menu Engineering page

For staff with `reports.menuCostAlerts.create`, the page adds:

- A **checkbox per item**, plus *Select page*, *Select all flagged* (every flagged item matching the current filters, across all pages; the scope is shown in the toolbar), *Clear* and a selection counter. The selection survives paging within the browser tab.
- A per-row **Alert** button (single-item alert) and a **Batch cost alert** button for the selection (up to 200 items).
- A **severity badge**, a **cost-increase badge** and the **latest alert reference** on each row.
- A **Cost alert** filter: High cost, Critical, Missing recipe, Missing cost, Price 1 fallback, Cost increased.
- Six cards: sales items, **at/above alert threshold**, negative margin, missing cost data, cost increased (only shown once snapshot history exists) and unresolved alerts. A note under the cards explains the difference with the report's Cost % target (2.2).
- Under each cost of an item without a recipe, its source (avg cost / purchase price / last purchase / no cost).

Staff without the create permission still see the badges, filter and cards, but no checkboxes or send buttons.

### 3.2 Preview and send

1. **Alert** or **Batch cost alert** opens a preview. The preview is calculated once from the page's current filters and kept for 30 minutes for the person who opened it.
2. The preview shows the subject, reference format, severity, period, costing time, KPIs, the item table, the price source, data issues and recommended actions.
3. Choose **recipient groups** (only active groups with at least one address are offered) and add optional notes.
4. **Save draft** (create permission) or **Send** (also needs `reports.menuCostAlerts.send`). Sending asks for a final confirmation, which lists the **final recipients, each address once**, however many chosen groups contain it (the server de-duplicates too). Addresses are shown only to staff who may send. While **e-mail delivery is switched off** (the default, section 7) the preview says so and only *Save draft* is possible; a send request is refused by the server too.
5. The result screen gives the reference, for example `MCA-261031-00012`, and the number of recipients **accepted by the mail server**.

**One preview, one alert.** A preview can be saved or sent only once: repeated clicks, a second tab or a double submit get "already saved" with the existing reference (HTTP 409), protected by a lock on the preview and a used-marker. Every send, retry and resend of an existing alert takes a per-alert lock, so two people (or a person and the scheduler) can never mail the same alert at the same time; the second gets "busy, try again".

Sending re-uses the preview, so Quinos is not queried again. The email itself is always rendered from the **stored snapshot** of the alert: changes made in Quinos later do not alter an alert that was already created.

### 3.3 Alert history: *Reports → Menu & Recipes → Menu Cost Alerts*

The **history list** can be filtered by reference, item, severity, type, delivery status and workflow status.

The **detail page** shows:
- the facts of the alert, its items with reasons and thresholds, and each item's ingredient cost lines at the time;
- every recipient with status, attempts and the last error (sanitised);
- a timeline from the audit log;
- the item's snapshot history.

**Actions on the detail page:**

| Action | Permission | Notes |
|---|---|---|
| View email | view | Renders the stored email |
| Send draft | send | Confirmation required |
| Retry failed recipients | send | Only recipients whose delivery **failed**; accepted ones are never mailed again. **Outcome unknown** deliveries (see 6) are left out: they may have arrived, so only a confirmed *Resend* sends them again |
| Resend to everyone | send | Confirmation required; audited as a resend |
| *(all three)* | | Disabled with a notice while e-mail delivery is off |
| Acknowledge / Under review / Resolve / Dismiss / Reopen | manage | Resolve and Dismiss require notes |
| Assign to a staff member | manage | Active staff only |

### 3.4 Two separate statuses

The **notification** status and the **investigation** status are kept apart on purpose. A failed email does not close an investigation, and resolving an issue does not hide a delivery failure.

| Delivery status | Meaning |
|---|---|
| Draft | Saved, not sent |
| Queued | Waiting to be handed to the mail server |
| Sent | Every recipient was **accepted by the mail server** |
| Partially sent | Some recipients accepted, some failed |
| Failed | No recipient accepted |

| Workflow status | Allowed from |
|---|---|
| Open | Initial state; also Reopen from Resolved or Dismissed |
| Acknowledged | Open |
| Under review | Open, Acknowledged |
| Resolved (notes required) | Open, Acknowledged, Under review |
| Dismissed (notes required) | Open, Acknowledged, Under review |

> **"Accepted by the mail server" is not "delivered to the inbox".** SMTP acceptance is the last thing the application can see. Spam filtering, mailbox rules or a later bounce cannot be detected here.

---

## 4. Email

- Table-based HTML with Outlook (MSO) conditionals, inline styles and no flex or grid. It is built for Outlook desktop and Microsoft 365 and follows the existing Daily Cost Alert look. **It has not been opened in Outlook itself yet** (see 11).
- Brand look: forest-green header, cream surfaces, severity badges; every text colour pair is at least 5:1. A `prefers-color-scheme: dark` style (Apple Mail, iOS, Outlook for Mac) switches to dark surfaces; clients that invert colours themselves (Gmail apps, Outlook) were not tested. The button has an Outlook (VML) version.
- **One item:** a detail card with name, code, category, severity badge, alert thresholds, class and quantity, then the four figures as a labelled 2 × 2 block (selling price with its price source, recipe cost with its source, cost %, margin), then *Why this alert*, cost drivers and data-issue evidence.
- **Several items:** one five-column table, *Item · Selling Price · Recipe Cost · Cost % · Margin*. Name, code, category and severity sit in the Item column with the figures on the same line under their headers. Thresholds, reasons, cost drivers and evidence follow on a full-width line, then a thin separator. A negative margin is bold red with "loss per portion".
- Unverified costs are never shown as verified: they carry `*` and their source ("Recipe incomplete: partial cost, a lower bound", "avg cost · reference: no recipe, not verified"), and cost % and margin show "—" / "not verified".
- Phone friendly without relying on media queries: the item column keeps a minimum width, figures wrap between "Rp" and the number, long names, codes and notes wrap. A small media query only tightens padding and figure size where it is supported. Checked in a browser at 1440, 768, 600, 390 and 320 px, and again at 390 and 320 px with all `<style>` removed: no horizontal scrolling.
- Links start from `APP_URL`, never from the current request, so an alert sent from the LAN does not contain a LAN address. If `APP_URL` is a private or local address the links are left out and the pages are named in words (see `docs/https-cloudflare.md`).
- Contents:
  - reference, severity, creation time (WIB), sender (or **System** for scheduled alerts), reporting period, costing time and price rule;
  - KPI row (items, critical, high cost, warning, data issues, average cost %);
  - per item: name, code, category, **alert thresholds** ("Alert warning 45% · high 60%"), class, quantity sold, severity and reasons, price (with a Price 1 fallback mark), recipe cost with its **cost source** underneath, cost %, margin;
  - the "current calculated recipe cost" note, sender notes, recommended actions based on the reasons;
  - links to the alert and to Menu Engineering, which require sign-in and the permission.
- Numbers use the Indonesian format: `Rp 39.130`, `-Rp 19.331`, `149,4%`.
- Subject: `[GFS] Critical · Menu cost alert · Bread · MCA-261031-00012`. A batch subject names the item count instead of the item.
- Unresolved-alert **reminders** use a short separate email in the same look that lists the open alerts (reference, date, severity badge, status, items). It points to the alert pages for prices, sources, thresholds and costing times, and repeats that recipe costs are not historical cost.
- Nothing is e-mailed while **e-mail delivery** is off: manual sends, scheduled alerts, retries, reminders and already queued deliveries all check the switch at the moment of sending.

---

## 5. Snapshots and change detection

When **snapshots are enabled**, the daily run stores one snapshot per item. A snapshot holds price, price source, cost, cost %, margin, severity, completeness, the ingredient lines and the time of calculation.

- **Deduplicated:** a snapshot is only written when the item's state differs from its latest snapshot.
- **Immutable:** snapshots and alert items cannot be changed after they are written; the models refuse updates.
- **Retention:** snapshots older than *snapshot retention days* (default 180) are pruned after each snapshot run, and at most *snapshot max per item* (default 60) are kept per item, newest first.
- **Comparison** uses the latest **complete** snapshot taken before today, and only when today's calculation is complete too. Incomplete calculations are never compared. Detected changes:
  - cost increase ≥ the increase threshold, with the ingredient lines that drove it (largest first, up to five);
  - threshold crossing (for example warning → high);
  - price decrease;
  - margin deterioration;
  - newly negative margin.
- Missing data is reported as a data issue in its own right.

Without snapshots, nothing is compared. The "Cost increased" card and filter then say that no history exists yet.

---

## 6. Scheduled alerts

`menu-cost:run` is scheduled every 10 minutes at :03, :13, :23 and so on (`3-53/10 * * * *`, `withoutOverlapping(60)`), so it never starts together with `cost:check-daily` or `reports:warm-cache`.

Each run does the following:

1. **Deliveries** (app DB only; runs even when everything else is off):
   - a delivery stuck in "sending" for 15 minutes is marked failed with **"Outcome unknown"**. It is **never** retried automatically or by *Retry failed*, because it may already have arrived; only a confirmed *Resend* on the alert page sends it again;
   - queued deliveries older than 2 minutes are processed, but only while **e-mail delivery is on**; otherwise they are marked failed with "Not sent: e-mail delivery is switched off" and are not retried by themselves;
   - failed deliveries are retried with back-off (5, 10, 20 … minutes) up to *max delivery attempts* (default 3) **only when both e-mail delivery and automatic retries are on**.
2. **Stop here if automatic detection, both digests, snapshots and reminders are all off. This is the default.** No Quinos query is made.
3. Take a run lock (`gfs:menu-cost:run`). A second scheduler or a manual run started at the same time is skipped.
4. **Reminders** for alerts unresolved for *reminder days*, at most once a day (app DB only), and only while e-mail delivery is on.
5. Work out which tasks are due:
   - **daily** at the daily time (default 21:00 WIB), once per day, and only after End of Day is closed when *require EOD* is on (the default);
   - **weekly** on the chosen day and time (default Monday 07:00 WIB), once per ISO week.
6. **Report-cache protections:** these are the same checks as Smart Report Cache warming. Any one of them skips the run until the next one:
   - the run must fall inside a processing window that allows heavy work: pre-open 06:00–08:30, or after EOD 18:00–23:30 with EOD closed. **Operating hours 08:30–18:00 are never used.**
   - Quinos must answer the ping, must not be in the slow state, and must pass background admission (no long-running queries, verifiable process list).
   - a **heavy background slot** must be free in the shared concurrency gate.
   - after 3 consecutive calculation failures, the run cools down for 1 hour.
7. **One calculation:** active sales items, Price 2, average cost basis, the last *digest period days* (default 7) ending today if EOD is closed, otherwise yesterday. The result is used for every task in the run.
8. Snapshots (if enabled), then **detections** (only when automatic detection is on; new flagged, new critical and cost increase, each optional), the **daily digest** and the **weekly digest** (each with its own switch).

Scheduled alerts are sent to active groups ticked *receives daily* or *receives weekly*. If no such group has addresses, or e-mail delivery is off, the alert is still stored as a **draft** ("draft: no recipient group" / "draft: e-mail delivery off"), so nothing is lost and nothing is sent.

**Dry run** (`--dry-run`) calculates and evaluates, then stops: no snapshot, alert, fingerprint, delivery or e-mail, and it does not count towards the failure cooldown. Like every run it is held back outside the processing windows, also with `--force` (which only skips waiting for the task's time of day). Do not work around this against production Quinos between 08:30 and 18:00.

### 6.1 Duplicate prevention

Each detected issue gets a **fingerprint**: item, reason, threshold, severity, price level and cost basis. Claiming a fingerprint is a single conditional database write, so two concurrent runs cannot both alert the same issue. A new alert for the same issue is only sent when one of these holds:

- the issue is new;
- it crosses a different threshold or reaches a higher severity (a new fingerprint);
- the cost changed by at least *significant change %* (default 5 %) **and** the cooldown (default 24 h) has passed;
- the issue was cleared and has now **reappeared**.

Manual alerts are never blocked by the deduplicator. A manual **resend** asks for confirmation and is audited.

---

## 7. Settings

**Settings → Menu Cost Alerts** (`settings.menuCostAlert`):

| Setting | Default | Range |
|---|---|---|
| Warning / high / cost-increase thresholds | 45 % / 60 % / 10 % | high must be above warning; at most one decimal |
| **E-mail delivery** (master switch for every menu cost e-mail) | **off** | |
| Automatic retries of failed e-mails | **off** | needs e-mail delivery |
| Automatic detection (new flagged / new critical / cost increase) | **off** | |
| Snapshots | **off** | |
| Daily digest, time | off, 21:00 | HH:MM |
| Wait for End of Day | on | |
| Weekly digest, day, time | off, Monday, 07:00 | |
| Detection options: new flagged / new critical / cost increase | off | used only when automatic detection is on |
| Reminders, after days | off, 3 | 1–60; need e-mail delivery |
| Digest period days / max items | 7 / 100 | 1–31 / 10–300 |
| Cooldown hours / significant change % | 24 / 5 | 1–720 / 0.5–1000 |
| Max automatic delivery attempts | 3 | 1–10 |
| Snapshot retention days / max per item | 180 / 60 | 14–1095 / 5–1000 |

The switches are grouped on the page as *E-mail delivery*, *Automatic detection*, *Scheduled digests* and *Cost snapshots and reminders*; each works on its own. With e-mail delivery off, alerts can still be created, detected and stored, but nothing is sent.

Further notes:
- Values are validated on save and limited again on read. A bad stored value cannot remove a limit.
- **Threshold policies** are kept per department, category or item. An item is found by its Quinos code (read-only lookup). At least one threshold is required.
- The page also shows the result of the last scheduled run.

**Settings → Menu Cost Alert Recipients** (`settings.menuCostAlert.recipients`):
- Six standard groups exist: Finance / Accounting, Purchasing, Kitchen, Beverage / Bar, Inventory / Store and Management. All start **empty and active**.
- Custom groups can be added.
- Rules:
  - standard groups cannot be renamed or deleted;
  - addresses are validated, lower-cased and de-duplicated, with at most 50 per group;
  - each group can be switched off.
- Each group can be ticked to receive daily and/or weekly scheduled alerts and reminders.
- Recipients can **only** come from these groups. A manual alert cannot be sent to a typed address.
- An address in several chosen groups receives **one** e-mail per alert.

**Setting up the recipients (manual procedure).** Addresses are never put in code, migrations, tests or configuration files; they live only in the app database and are edited on this page.
1. Sign in as a person with `settings.menuCostAlert.recipients` (grant it in Settings → Security first if needed; nothing is granted automatically).
2. Open **Settings → Menu Cost Alert Recipients** and reuse the standard groups. Suggested mapping by role: *IT / Support* → a custom group "IT / Support" (no standard group fits); *Accounting Manager* and *Finance* → **Finance / Accounting**; *Store / Inventory* → **Inventory / Store**; *Purchasing* → **Purchasing**. Put an address whose department is not confirmed **only** in the optional team group until it is confirmed.
3. Optionally add a custom group **All Cost Control Team** with every address. Ticking it together with another group does not send twice.
4. Leave *daily* and *weekly* unticked at first, so scheduled alerts do not go to everyone. Groups are chosen per alert; nothing adds every recipient to every alert.
5. Check each group's address count, then send one manual test alert while **E-mail delivery** is on (section 10, step 8). E-mail delivery is **not** switched on by saving recipients.

The `.env` switches are `MENU_COST_ALERT_QUEUE` (default `false`) and the recipe calculation limits `MENU_COST_RECIPE_MAX_DEPTH` (default 12 levels) and `MENU_COST_RECIPE_MAX_LINES` (default 250 000 lines per run), in `config/menu_cost.php`. The defaults need no change: the deepest local menu item has 6 levels. Keep it false: the Docker stack has no queue worker, so queued deliveries would wait for the next `menu-cost:run`.

---

## 8. Permissions

The existing convention applies: route name = permission key, managed in **Settings → Security**. **None is granted automatically**, and a test checks this.

| Key | Allows |
|---|---|
| `reports.menuCostAlerts` | View alert history and alert details |
| `reports.menuCostAlerts.create` | Select items, preview, save drafts |
| `reports.menuCostAlerts.send` | Send, retry failed recipients, resend |
| `reports.menuCostAlerts.manage` | Acknowledge, review, resolve, dismiss, reopen, assign |
| `settings.menuCostAlert` | Thresholds, policies, automatic schedule |
| `settings.menuCostAlert.recipients` | Recipient groups and addresses |

The Menu Engineering page itself still needs only `reports.itemEngineering`. Preview, create, send, retry and resend are also rate-limited to 20 requests a minute per user.

**Audit log** (`staff_audit_logs`; actor empty = System), action `menu_cost_alert.*`:
- create, send, retry, resend;
- acknowledge, review, resolve, dismiss, reopen, assign;
- policy (settings and threshold changes, with old → new values);
- recipients (group changes, recording address **counts** only).

Scheduled alerts are logged as `create` with System as the actor.

---

## 9. Data model (application database only)

| Table | Purpose |
|---|---|
| `menu_cost_policies` | Department / category / item threshold overrides |
| `menu_cost_recipient_groups` | Recipient groups and their addresses |
| `menu_cost_alerts` | One row per alert, with reference, type, source, severity, sender, period, costing time, summary, recipient snapshot, notes, **delivery status**, **workflow status**, assignee, acknowledgement, resolution, send count |
| `menu_cost_alert_items` | Immutable item snapshot per alert, including reasons, thresholds, price and **cost source**, previous values and ingredient lines (with the **issues** of each unverified ingredient: path, item, problem, suggested department; JSON, no schema change) |
| `menu_cost_alert_deliveries` | One row per alert × channel × recipient: status, attempts, sanitised last error, next attempt |
| `menu_cost_snapshots` | Deduplicated, immutable cost history per item |
| `menu_cost_alert_events` | Fingerprints for duplicate prevention |

Global settings and run state are stored in the existing `app_settings` table under the `menu_cost.` prefix.

Both migrations use the `mysql` (app) connection explicitly and **refuse to run**, changing nothing, when:
- the run was started on the Quinos connection (`--database=reports_mysql`);
- the app database is named `db_gundaling` (any case or spacing);
- the app database has the same name as the Quinos connection's database, on any host.

`000002` only adds the nullable `cost_source` column to `menu_cost_alert_items` and `menu_cost_snapshots` (skipped where it already exists); no alert or snapshot rows existed when it was introduced (the development tables were empty). Rolling back `000002` drops only those two columns.

---

## 10. Deployment

Do these steps on the server, after review and with a backup, during a quiet period (not 08:30–18:00):

1. Back up `db_gfs_dashboard`.
2. Deploy the code and rebuild the front-end assets (`npm run build`): new Tailwind classes are used by the pages.
3. `php artisan migrate --pretend` **without** `--database`. Check that only `2026_12_09_000001_create_menu_cost_alert_tables` and `2026_12_09_000002_add_cost_source_to_menu_cost_tables` are pending, that the SQL only creates the seven `menu_cost_*` tables, inserts the six empty groups and adds the two `cost_source` columns, and that the target database is `db_gfs_dashboard`. **Never** run any migration with `--database=reports_mysql`; the migrations refuse it, but do not rely on that.
4. `php artisan migrate`. It is additive; nothing existing is altered.
5. `php artisan view:clear` and `php artisan route:clear` (not `optimize:clear` or `cache:clear`).
6. In **Settings → Security**, grant the new permissions to the people who need them.
7. In **Settings → Menu Cost Alert Recipients**, enter real addresses for the groups that should receive alerts.
8. Switch **E-mail delivery** on in **Settings → Menu Cost Alerts** only after steps 6 and 7 (recipient procedure in section 7). Send one manual test alert to an internal group and check it in **Outlook desktop, Outlook on the web and a phone** (this has not been done yet). Leave automatic retries off until the first sends look right.
9. Only then, if wanted, an administrator enables snapshots, detection, digests or reminders. Run `php artisan menu-cost:run --dry-run --force` **after 18:00 with EOD closed** first: it calculates and evaluates, but stores and sends nothing.
10. After deploying, open Menu Engineering once and note the **Cost not verified** count: items with an incomplete sub-recipe are now data issues instead of a cost %, so cost % averages and classes can differ from before (they now cover verified items only). Use the *Missing cost data* filter and the item detail to see the causes.
11. Recommended: give the Quinos connection (`DB_REPORTS_*`) a database user with **SELECT only** on `db_gundaling`, so no code path can ever write there.

**Rollback:** switch e-mail delivery and the automatic switches off (immediate effect). To remove the columns only: `php artisan migrate:rollback --step=1`. To remove everything: `--step=2`, which drops only the `menu_cost_*` tables. Nothing else depends on them.

Commands:

```bash
php artisan menu-cost:run              # what the scheduler runs; does nothing on Quinos while everything is off
php artisan menu-cost:run --dry-run    # calculate and evaluate only: no snapshot, alert or email
php artisan menu-cost:run --force      # run today's tasks now instead of waiting for their time (protections still apply)
```

---

## 11. Known limitations

- **Production timing is unmeasured.** The calculation is the existing Menu Engineering report run for all active sales items. Synthetic in-memory benchmark (same datasets before and after the 9 Dec 2026 correction; peak memory above the starting point): 1 000 items 0,17–0,19 s and +42–48 MB at 1, 2 or 4 nesting levels (before: +44 / +86 / +568 MB); 2 000 items 0,23–0,24 s and +66–77 MB (before: +72 / +151 / +1 086 MB); a dense loop through 4 levels 0,17 s (before: not finished in 240 s). Every case now runs under PHP's default 128 MB. The local Quinos copy (no sales period): 0,12 s, +36,5 MB, 3 read queries.
- **"No recipe" counts as a data issue**, with the reference cost and its source shown (2.4). Use the *Missing recipe* filter to review them.
- **"Sub-recipe has no recipe lines"** is inferred from a yield above 1 on an uncosted item without a recipe; other uncosted items are reported as "no cost". Both make the parent incomplete either way.
- **Issue lists are capped** (20 per recipe on screen, 5 per ingredient in a stored alert); the total count is always shown.
- **History starts when snapshots are switched on.** Before that, cost increases cannot be detected.
- **Email delivery is not confirmed.** SMTP acceptance is the only delivery confirmation, and bounces are not processed.
- **No queue worker** in the Docker stack. Delivery happens in the request (manual) or in `menu-cost:run` (scheduled and retries).
- **Browser checks are headless only.** The pages were checked in headless Microsoft Edge at 1920, 1440, 768 and 390 px in light and dark mode, with synthetic data (layout overflow, unlabelled controls, console errors, the select / preview / confirm / send flow, permissions); the cost-integrity screens (partial costs, issue list, final-recipient confirmation) again at 1440 light and 390 dark. Real Outlook rendering is **not verified**.

---

## 12. Future phase (optional): osTicket integration

**Not implemented.** No osTicket fields, credentials, settings or UI exist. Laravel does not connect to the osTicket database, and nothing in osTicket was changed. The design leaves room for it:

- **Generation is separate from delivery.** An alert is created once and stored immutably, with its reference and item snapshots. Delivery is a separate step through a **channel** interface (`App\Services\MenuCost\Channels\AlertChannel`); email is the only channel today. A future `OsTicketChannel` would implement the same interface and be added to `config/menu_cost.php`. Delivery rows already carry a `channel` column, so per-channel status, retries and errors work unchanged.
- **Stable references** (`MCA-yymmdd-nnnnn`) can be quoted in a ticket subject and searched in both systems.
- **Notification and investigation statuses are separate.** A ticket's lifecycle could later drive or mirror the workflow status without touching delivery status.
- **External ticket links** would be added by a **future migration**, for example `external_system` and `external_id` on `menu_cost_alerts`. Nothing is reserved for them now.
- The recommended route is the **osTicket HTTP API** (API key, created by the osTicket administrator, stored in `.env`), or email piping to an osTicket address, which needs no code at all: add that address to a recipient group.

This needs no new infrastructure or dependencies. It would be scoped and approved as its own phase.
