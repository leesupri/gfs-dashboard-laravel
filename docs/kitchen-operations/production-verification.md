# Production verification

Status: **Phase 0. Nothing in this document has been run on production.** Together with gates G2 and G3 it must pass **before the collector connects to production Quinos or the module is activated in production** ([roadmap.md](roadmap.md)). It does not block local development. Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

The document has two parts:

- **Part A**: read-only queries against the production Quinos database.
- **Part B**: a supervised operator test on the POS, carried out by staff.

Both parts need approval before they run.

---

## Part A: read-only production checks

### A.0 Rules

- Use the `gfs_read` account (SELECT only) through the usual read-only access. **Never** use a Quinos administrator account.
- Run everything **outside 08:30–18:00 WIB**. The checks are light, but this is the standing rule.
- Run one statement at a time. All statements are MySQL 5.0.21 compatible.
- Save the outputs in a file kept off the repository, with no credentials, PINs or card numbers. None of the queries select them.
- If any result differs from the local copy, **stop and update these documents before any production connection**.

### P1: version, grants, schema and character set

```sql
SELECT VERSION(), NOW(), CURRENT_USER();
SHOW GRANTS FOR CURRENT_USER();
SHOW TABLE STATUS LIKE 'tbl_kitchen%';
SHOW CREATE TABLE tbl_kitchen_orders;
SHOW CREATE TABLE tbl_kitchen_order_lines;
SHOW CREATE TABLE tbl_printers;
SHOW CREATE TABLE tbl_activity_logs;
SHOW CREATE TABLE tbl_void_orders;
SHOW INDEX FROM tbl_sales;
SHOW INDEX FROM tbl_sales_lines;
SHOW COLUMNS FROM tbl_items;
SHOW COLUMNS FROM tbl_stations;
```

Expected:

- Version 5.0.21. The grants are SELECT only.
- `NOW()` shows how far the DB clock is from WIB (the local copy is +1 h).
- latin1 tables. Columns and nullability as in [database-design.md](database-design.md), section 1, and **no `salesLine_id` column** on the kitchen lines.
- `tbl_sales` has the indexes `closed`(`closed`, `tableName`) and `dateIndex`.
- `tbl_sales_lines` has the indexes `sales_id`, `type` and `parent_id`.

The Report Cache production check 7.1 (`dateIndex`) is still a separate deploy blocker. Record its result here too.

### P2: printer configuration (the routing source)

```sql
SELECT id, CONCAT('[', name, ']') AS name_exact, active+0 AS active,
       kitchenDisplay+0 AS kds, expo+0 AS expo, orderNo+0 AS order_no,
       labelPrinter+0 AS label, kitchenStation, path, socket,
       bumperPrinter_id, backup_id
FROM tbl_printers ORDER BY id;

SELECT id, CONCAT('[', name, ']') AS name_exact, printer1_id, printer2_id, printer3_id,
       printer4_id, printer5_id, printer6_id, printer7_id, printer8_id, printer9_id,
       printer10_id, checkerPrinter_id, connectAllPrinter+0 AS connect_all
FROM tbl_stations ORDER BY id;
```

Record:

- Which printers have `kds = 1` (locally only id 17 `asian printer`, inactive), and their `active`, `expo`, `path` and `socket`.
- Whether any KDS printer appears in a terminal's Printer 1–10 list (locally none).
- Names with trailing spaces, and names contained in other names.

### P3: kitchen record volume, age and state

```sql
SELECT COUNT(*) AS orders, MIN(id), MAX(id), MIN(created), MAX(created),
       SUM(bumped+0) AS bumped, SUM(invoice_id IS NULL) AS no_invoice
FROM tbl_kitchen_orders;

SELECT COUNT(*) AS lines_total, SUM(completed IS NOT NULL) AS completed,
       SUM(quantity < 0) AS negative, MIN(created), MAX(created),
       COUNT(DISTINCT station) AS stations
FROM tbl_kitchen_order_lines;

SELECT station, printerName, COUNT(*) AS n, MIN(created), MAX(created)
FROM tbl_kitchen_order_lines GROUP BY station, printerName;
```

Local reference: 347 orders (1 bumped), 348 lines (0 completed, 0 negative), one station value, `asian printer`.

### P4: cleanup evidence

```sql
SELECT COUNT(*) AS old_bumped FROM tbl_kitchen_orders
WHERE bumped = 1 AND created < DATE_SUB(NOW(), INTERVAL 7 DAY);
```

Then compare `SHOW TABLE STATUS LIKE 'tbl_kitchen_orders'` (`Auto_increment`) with `COUNT(*)` and `MAX(id)`. A gap means rows were deleted, which is consistent with `deleteBumped`. Also ask staff whether a Quinos `kds-station` screen runs anywhere and on which PC (locally the evidence points to `DESKTOP-5II0SE4`).

### P5: item routing to KDS and paper printers

```sql
SELECT p.id, CONCAT('[', p.name, ']') AS name_exact, p.kitchenDisplay+0 AS kds, p.active+0 AS active,
       SUM(i.printer1_id = p.id) AS s1, SUM(i.printer2_id = p.id) AS s2,
       SUM(i.printer3_id = p.id) AS s3, SUM(i.printer4_id = p.id) AS s4,
       SUM(i.printer5_id = p.id) AS s5, SUM(i.printer6_id = p.id) AS s6
FROM tbl_printers p
JOIN tbl_items i ON i.active = 1 AND i.sales = 1
 AND p.id IN (i.printer1_id, i.printer2_id, i.printer3_id, i.printer4_id, i.printer5_id, i.printer6_id)
GROUP BY p.id, p.name, p.kitchenDisplay, p.active ORDER BY p.id;

SELECT i.id, i.name, i.category_id, i.printer1_id, i.printer2_id, i.printer3_id, i.printer4_id
FROM tbl_items i JOIN tbl_printers p ON p.kitchenDisplay = 1
 AND p.id IN (i.printer1_id, i.printer2_id, i.printer3_id, i.printer4_id)
WHERE i.active = 1 ORDER BY i.id;
```

Local reference: 28 items route to printer 17, and 80 items have only inactive printers in slots 1–4.

### P6: timing from sales line to kitchen line

This uses the last 2,000 kitchen lines. It touches `tbl_sales_lines` only through the `sales_id` index.

```sql
SELECT kol.id AS kol_id, ko.salesId, kol.description, kol.quantity, kol.created AS k_created,
       sl.id AS sl_id, sl.quantity, sl.voidQuantity, sl.created AS s_created,
       TIMESTAMPDIFF(SECOND, sl.created, kol.created) AS delta_s
FROM tbl_kitchen_order_lines kol
JOIN tbl_kitchen_orders ko ON ko.id = kol.kitchen_order_id
LEFT JOIN tbl_sales_lines sl ON sl.sales_id = ko.salesId AND sl.type = 1
 AND sl.description = kol.description
WHERE kol.id > (SELECT MAX(id) - 2000 FROM tbl_kitchen_order_lines)
ORDER BY kol.id;
```

A kitchen line can return several rows when the bill has the same item more than once (locally 395 rows for 348 lines). Keep the nearest `delta_s` per `kol_id`. Export the result and compute the median, the 95th percentile and the unmatched lines off-line. These numbers set the grace period ([order-integrity.md](order-integrity.md), section 3.3). The local reference is a median of 2 s and a 95th percentile of 23 s.

### P7: collector query timings

Run each stream query from [performance-and-safety.md](performance-and-safety.md), section 2.2, **once**, with `SQL_NO_CACHE`. Use the watermark `MAX(id) − 1000` (or `− 500` for kitchen orders). Record the times. Each should stay under 50 ms. If one does not, revise the design before any production connection.

Also time the bounded live lookup for one bill ([exception-management.md](exception-management.md), section 9.2): the bill by PK, its lines by `sales_id`, and its activity entries and kitchen orders within the bounded id ranges. It stays disabled until these timings are recorded.

### P8: voids, transfers, reprints and void-before-done since KDS activation

```sql
SELECT MIN(id) FROM tbl_sales_lines WHERE created >= '<first kitchen order created>';
-- then, with :from = that id:
SELECT SUM(type = 1 AND quantity < 0) AS void_lines, SUM(type = 1 AND voidQuantity > 0) AS voided,
       SUM(arRemark LIKE 'TRNS FROM%') AS full_transfers, SUM(arRemark LIKE 'Trans from%') AS part_transfers
FROM tbl_sales_lines WHERE id >= :from;

SELECT type, LEFT(description, 18) AS kind, COUNT(*) AS n
FROM tbl_activity_logs WHERE id > (SELECT MAX(id) - 50000 FROM tbl_activity_logs)
GROUP BY type, LEFT(description, 18) ORDER BY n DESC;
```

`MIN(id) … WHERE created` has no index on `created`. Instead, use the bill's `dateIndex` to find the first sales id, or run it outside hours on a small range. Record whether any **negative kitchen line** exists (P3), which would confirm the void behaviour in [quinos-integration.md](quinos-integration.md), section 4.1.

### P9: terminal clocks

```sql
SELECT createdAt AS terminal, MAX(created) AS latest_line, COUNT(*) AS n
FROM tbl_sales_lines WHERE id > (SELECT MAX(id) - 5000 FROM tbl_sales_lines)
GROUP BY createdAt;

SELECT location AS terminal, MAX(date) AS latest_event, COUNT(*) AS n
FROM tbl_activity_logs WHERE id > (SELECT MAX(id) - 5000 FROM tbl_activity_logs)
GROUP BY location;
```

Run outside 08:30–18:00 WIB while the terminals are on, right after a staff member has logged in on each terminal. A login writes a `LOGIN` activity entry stamped with that terminal's clock, so no test transaction is needed. Note the reference time of each login (a phone with network time). A terminal whose latest time is **ahead** of the reference is certainly fast. The rest give bounds only. The results seed `kitchen_terminal_clocks` ([exception-management.md](exception-management.md), section 5.3). Also record whether the terminals synchronise their clocks (NTP or domain time).

### P10: category table (Phase 5 addition)

The collector reads category names for readable no-preparation rules (`SELECT id, code, name FROM tbl_categories ORDER BY id`, slow configuration cycle). A missing table is reported, not fatal. Check on production:

```sql
SHOW CREATE TABLE tbl_categories;                         -- columns id, code, name exist; engine; DEFAULT CHARSET (latin1 expected)
SELECT COUNT(*) AS n, MAX(CHAR_LENGTH(name)) AS longest_name, MAX(CHAR_LENGTH(code)) AS longest_code FROM tbl_categories;
SELECT id, code, name FROM tbl_categories ORDER BY id LIMIT 5;   -- as gfs_read: confirms the SELECT grant
```

Record the row count (about 60 locally), the longest name and code (the snapshot columns hold 255 characters) and whether any name holds characters outside latin1. If the table or a column is missing, record it: category rules then fall back to category ids.

### P11: Quinos business date (Phase 6C.1A addition)

From Phase 6C.1A the collector reads `tbl_sales.date` with each bill and stores `DATE(date)` as the bill's business date (`kitchen_bill_snapshots.source_business_date`). The portal's sales reports already group by this field. The local copy (MariaDB 10.5) has it, and the synthetic tests assume a `datetime` whose time part is `00:00:00`. **Nothing here has been checked on production (MySQL 5.0.21).** Check before the business-date reports are used:

```sql
SHOW CREATE TABLE tbl_sales;   -- type of `date` (datetime expected), NULL allowed?, an index on date or dateIndex?

-- Time part, NULLs and range on recent bills
SELECT COUNT(*) AS n, SUM(date IS NULL) AS null_date, SUM(date IS NOT NULL AND TIME(date) <> '00:00:00') AS with_time_part,
       MIN(date) AS first_date, MAX(date) AS last_date
FROM tbl_sales WHERE id > (SELECT MAX(id) - 20000 FROM tbl_sales);

-- Is the date set while a bill is open?
SELECT closed, COUNT(*) AS n, SUM(date IS NULL) AS null_date
FROM tbl_sales WHERE id > (SELECT MAX(id) - 2000 FROM tbl_sales) GROUP BY closed;

-- Overnight trading: business date against creation time (days apart, hour of creation)
SELECT DATEDIFF(created, date) AS days_after_business_date, HOUR(created) AS created_hour, COUNT(*) AS n
FROM tbl_sales WHERE id > (SELECT MAX(id) - 20000 FROM tbl_sales) AND date IS NOT NULL
GROUP BY DATEDIFF(created, date), HOUR(created) ORDER BY 1, 2;

-- dateIndex consistency (yyyymm of date, as the Report Cache check 7.1 expects)
SELECT COUNT(*) AS n, SUM(dateIndex <> DATE_FORMAT(date, '%Y%m') + 0) AS mismatched
FROM tbl_sales WHERE id > (SELECT MAX(id) - 20000 FROM tbl_sales) AND date IS NOT NULL;
```

Record:

1. the column type;
2. how many recent bills have a time part, how many have NULL, and whether open bills have a date;
3. the overnight distribution: bills created after midnight that still carry the previous date are the overnight service;
4. any `dateIndex` mismatch.

**Does the date change after end-of-day processing?** Note five bills that are open across midnight. Run `SELECT id, date, closed FROM tbl_sales WHERE id IN (…)` before the end-of-day procedure and again the next morning. The collector records every change in `kitchen_bill_history`, so a change is never lost, but the reports must say whether such changes are normal.

Results that differ from these assumptions (a time part, NULL on open bills, routine changes after closing) must be written into [analytics-metric-dictionary.md](analytics-metric-dictionary.md), section 1.1, before the business basis is used. **The 04:00 portal operational day is not a substitute for this check** ([phase6c1a-implementation.md](phase6c1a-implementation.md), section 4).

---

## Part B: operator test checklist

**Purpose:** observe real Quinos behaviour for each case the design depends on, **without changing any Quinos setting** and while confirming that paper printing is unaffected.

### B.0 Preconditions

| # | Item | ✔ |
|---|---|---|
| 0.1 | Written approval from management for test transactions on the live POS. They will appear as voided test bills, as on 2026-10-15. | ☐ |
| 0.2 | Run outside trading peaks, with a manager present, on a dedicated test table (for example `TEST KDS`) | ☐ |
| 0.3 | **No printer, item or terminal setting is changed for the test.** If P2 / P5 show that no item routes to an active KDS path, tests T2–T9 wait for the configuration decision in [roadmap.md](roadmap.md), gate G2. | ☐ |
| 0.4 | Note the starting `MAX(id)` of `tbl_kitchen_orders`, `tbl_kitchen_order_lines`, `tbl_sales_lines`, `tbl_activity_logs` and `tbl_void_orders` (read-only) | ☐ |
| 0.5 | Kitchen printers have paper. Someone stands at the kitchen pass to collect and label every test ticket. | ☐ |
| 0.6 | Agree the test items: one KDS-routed item (P5), one with modifiers, and one paper-only item | ☐ |

After each step, record the new rows with read-only queries on the ids above the starting watermarks, plus the paper ticket (photo).

### B.1 Tests

| # | Action on the POS | Expected (from code) | Observe and record | Pass |
|---|---|---|---|---|
| T1 | Send 1 × KDS-routed item | 1 kitchen order + 1 line. `station` = concatenated KDS names; quantity 1; `display = created`. **The paper ticket prints as normal.** | ids, station string, time delta, paper | ☐ |
| T2 | Send an item with 2–3 modifiers | 1 line with `modifiers` pipe-joined. Children have their own lines only if routed themselves. | modifiers text, child lines | ☐ |
| T3 | Send an item with a line remark | An extra kitchen line whose description is the remark | | ☐ |
| T4 | Add a second item to the same bill and send again | A **second** kitchen order on the same `salesId` | | ☐ |
| T5 | Partial void: send quantity 2, then void 1 | The original line gets `voidQuantity` 1; a new sales line with quantity −1; **a new kitchen order with a −1 line** (not yet observed anywhere). Paper void ticket? | all four, plus paper | ☐ |
| T6 | Full void of a sent line | `voidQuantity` = quantity; a negative sales line; a negative kitchen line | | ☐ |
| T7 | Void one modifier only | The child line's `voidQuantity`. Kitchen side? | | ☐ |
| T8 | Bump the line on the Quinos KDS screen (only if one runs), then void it | `completed` set; the void still creates a negative line | | ☐ |
| T9 | Transfer the item to another table (full), then a partial transfer of a quantity-2 line | Full: same `tbl_sales_lines.id`, `sales_id` changed, `arRemark` `TRNS FROM …`. Partial: a new line id. **Kitchen records unchanged.** | ids before and after | ☐ |
| T10 | Change the test bill's table | The kitchen `tableName` keeps the old table. Paper change-table notice. | | ☐ |
| T11 | Merge two test bills; split one | Line moves; kitchen unchanged | ids | ☐ |
| T12 | Quinos reprint of one line | `*** REPRINT ***` paper; **no** kitchen record; activity log `Reprint order …` | | ☐ |
| T13 | Add a line and remove it **before** saving | A `tbl_void_orders` row and a "Void before done" activity entry; **no** sales line and **no** kitchen record | | ☐ |
| T14 | Void the whole test bill (reason `test kitchen operations`) | `voidCheck = 1`; no negative lines; kitchen records untouched | | ☐ |
| T15 | Throughout | Every paper ticket printed on the right printer, **confirmed by the person at the printer** (Quinos records no print result), and no POS error or slowdown | photo or initials per ticket | ☐ |
| T16 | At each POS action above | Write down the terminal's clock time and a reference time (a phone with network time) | terminal name, both times, offset | ☐ |

### B.2 After the test

- Compare every "Expected" with "Observed". Update [quinos-integration.md](quinos-integration.md) and [workflow-and-statuses.md](workflow-and-statuses.md) wherever they differ, and change the markers from **[Code]** to **[Prod]**.
- Record the test bill ids so later reports can identify the test bills.
- Do not delete anything from Quinos. Test bills stay voided, as normal.

---

## Sign-off

| Check | Result | By | Date |
|---|---|---|---|
| Part A (P1–P11) | | | |
| Part B (T1–T16) | | | |
| Report Cache check 7.1 (`dateIndex`) | | | |
| Documents updated | | | |
