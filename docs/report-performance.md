# Report performance: Sales, Summary Sales (v1.1.2) and Dashboard (v1.1.3, v1.1.4)

Sections 1–8 cover v1.1.2 (Sales and Summary Sales). The Dashboard (v1.1.3) is section 9; it reuses the
same methods, data and production checks. The Dashboard visual hotfix (v1.1.4) is section 10.

v1.1.2 does two things:

1. **Performance.** It changes **how** the Sales and Summary Sales reports read Quinos. Every
   figure, column, filter, sort, export column, route and permission stays the same as in v1.1.1,
   except for the payments (point 2). Reconciliation: section 5.1.
2. **Payment accuracy.** The optimisation revealed that Sales calculated payments wrongly. The
   following now use the bill's recorded payments (received minus change; voided payments excluded):
   * Paid Total and Diff;
   * the payment cards;
   * the receipt popup;
   * the printed receipt.

   The route `/sales/{invoiceId}` works again. Rules: section 2.1. Corrections, with old and new
   values: section 5.3. Decisions: section 6.

Where the numbers come from:

* **Data**: the development PC's copy of `db_gundaling` (MariaDB 10.5.6 on 127.0.0.1, account
  `gfs_read`, SELECT only). The copy holds data up to 2026-12-07: 185,098 bills and 1,400,284 sales
  lines. Production is MySQL 5.0.21 (latin1) and was not queried.
* **Method**: the original v1.1.1 code was copied into a scratch folder and run side by side with
  v1.1.2, on the same data and filters. Timings are medians: 5 runs for v1.1.2, 3 for v1.1.1, and a
  single run when one run took over 60 s.
* **MySQL 5.0 emulation**: some rows are marked "MySQL 5.0 emulation". In those runs the session
  switched off MariaDB's derived-table optimisations (`derived_merge`, `derived_with_keys`,
  `split_materialized`, `condition_pushdown_for_derived`), which MySQL 5.0 does not have. MySQL 5.0
  always builds a subquery in FROM as an unindexed temporary table. Only the session setting changed;
  nothing was written.

---

## 1. Root causes

The two reports had different problems.

### 1.1 Summary Sales (observed in production: about 158 s)

Measured per section, one day (2026-12-05), v1.1.1: **28.2 s in total**.

| Cause | Sections | Time (1 day) |
|---|---|---:|
| Quinos views read by date: `v_order_index` took about 4.7 s **whatever the period** (1 day or 1 year); the same joins written against the base tables take 0.08 s (1 day) to 0.8 s (1 year). Read 5 times. | Department, Category, Discount per Department, Profit, Item per Category | 23.3 s |
| Same for `v_void_order_index` | Void Items | 2.5 s |
| Full scan of the 1.4 M sales lines: no index on `tbl_sales_lines.created` or `voidPayment` | Void Payment | 2.5 s |
| Full scans of `tbl_sales`: no index on `tbl_sales.date` (12 queries) | Totals, first/last bill, types, shifts, payments, … | 0.07–0.4 s each |

* `gfs_read` cannot EXPLAIN a view (no SHOW VIEW privilege). The view definitions were therefore taken
  from the database dump. Written out with exactly the same joins, including the two LEFT JOINs, the
  query takes 77 ms. The cost lies in how the server runs the view under a date filter, not in the joins.
  The same views read by invoice number (receipt) are fast (2 ms).
* The original Quinos subreports use the same views (section 2), so the Quinos back office pays the same
  cost.
* Not a bottleneck locally, but one for MySQL 5.0: No Sales Cost totalled the item cost of **every**
  sale line ever recorded in a FROM subquery. MariaDB pushes the join into it; MySQL 5.0 builds it in
  full.

### 1.2 Sales (observed in production: about 60 s / HTTP 504)

v1.1.1 built the payment summary of each bill (bucket, methods, paid total) in a FROM subquery over
`v_payment_index`, grouped by invoice **with no date filter**: every payment ever recorded. The
subquery was joined to the page query, the count query, the payment-breakdown query and the export.

* Locally (MariaDB) one day took 1.0 s, because MariaDB pushes the join condition into the subquery.
* With MySQL 5.0 derived-table handling emulated, the same page took **13 s for one day**. MySQL 5.0
  rebuilds the whole-history subquery for each of the 3 queries per page and joins it without an
  index. This matches the 60 s / 504 seen on the slower production server.
* Also: no index on `tbl_sales.date` (KPI, count, list).

### 1.3 Other stages (v1.1.2, measured)

| Stage | Sales | Summary Sales |
|---|---|---|
| PHP processing | under 5 ms | under 25 ms (item totals grouped in PHP, 150–450 items) |
| Rendering and HTML size | about 20 ms; 124–126 KB (16 rows) | about 20 ms; 243 KB (1 day) to 619 KB (1 year) |
| Pagination | 16 bills; the payments of those 16 are read separately | — |
| Cache | not cached (live invoice lookup; unchanged) | Smart Report Cache unchanged; warm hit about 20 ms, 0 Quinos queries |
| Peak PHP memory (data) | 0.1 MB | 0.4–1.0 MB |
| Export | DB 5–100 ms; the rest is XLSX writing (PhpSpreadsheet), e.g. 90 days: 2.9 s, 47 MB | unchanged (same calculation as the page) |

---

## 2. Original Quinos report definitions (read-only reference)

Read from `F:\aab\Quinos 7 2020\Quinos 7 2026\report` (JRXML) and the view definitions in the database
dump. Nothing was executed or changed.

* **Summary Sales Report** (`report/sales/Summary Sales Report.jrxml` and its subreports
  `report/Subreport/Summary *.jrxml`):
  * header totals from `tbl_sales` (`invoice_id is not null and closed = 1`);
  * type and statistic from `v_sales_index`;
  * department, category and profit from `v_order_index`;
  * void items from `v_void_order_index`;
  * discounts from `v_discount_index`;
  * payments ("media") from `v_payment_index`, grouped by `name`;
  * no sales from `v_nosales` with `nosales is true … HAVING sum(amount) <> 0`.

  GFS mirrors these queries. One difference, kept as it is: the Quinos header query does **not**
  exclude voided checks, while GFS's Summary totals do (`voidCheck = 0`).
* **Views**:
  * `v_sales_index`: closed, non-void bills joined to `tbl_invoices` and the closing employee.
  * `v_order_index`: item lines with `quantity > 0 and (unitPrice > 0 or noReport = 0)`; quantity is
    `quantity - voidQuantity`.
  * `v_void_order_index`: `quantity < 0 and unitPrice > 0`.
  * `v_payment_index`: payment lines of closed, invoiced bills joined to their payment method and
    employee. It has no `voidPayment` or `voidCheck` condition, but voided payments (and the payments of
    voided checks) have no payment method, so the join leaves them out (section 2.1).
    `amount - changeAmount`; `total` is the **bill** total.
  * `v_discount_index`: lines with a `tbl_discounts` discount.
  * `v_nosales`: payment lines of closed, non-void bills whose method has `noSales`.
* **Invoice Detail / Receipt Detail**: header figures from `tbl_sales`; line price by type (1:
  quantity × unitPrice, 2: amount, 3: amount − change).
* **Media Collection By Receipt**: paid amount = `amount - changeAmount` on type 3 lines.
* **Payment reports in `Quinos7.jar`** (`com/quinos/view/report/sales`, extracted to read only):
  * Payment Summary, Payment Detail and Daily Payment Collection read `v_payment_index`.
  * Void Payment Report reads `tbl_sales_lines` with `voidPayment IS TRUE` and `voidTime` in the period.
  * No Quinos report adds a `voidPayment` condition of its own (also checked: the view scripts in
    `view/` and `Update/`).
* **Void Report**: `quantity < 0`, `(noReport <> 1 or unitPrice > 0)`.
* **Recorded values** (checked earlier on the copy, all 17,882 closed bills of 2026):
  * total = subtotal − discount + service + tax + rounding (+ delivery + extra);
  * subtotal = Σ (quantity − voidQuantity) × unitPrice of item lines;
  * Σ (amount − change) of the non-void payments = total.

### 2.1 Payments (verified on the copy, all closed bills since 2018)

| Kind | How Quinos records it | Effective payment |
|---|---|---|
| Active payment | Line of the bill (`sales_id`) with `type = 3`, `voidPayment = 0`, a payment method and an employee. `changeAmount` > 0 only on CASH lines (57,195 lines). | `amount − changeAmount` |
| Several methods | One line per method (1,281 bills); change on the cash line. | Each line in its own method |
| Voided payment | The same line with `voidPayment = 1`, `voidEmployee`, `voidTime`, and **`paymentMethod_id` cleared**: all 338 voided lines have no method. | None. Listed in VOID PAYMENT. |
| Replacement payment | A new active line after the voided one, e.g. bill 57768 (total 8,875,000): Transfer 4,000,000 + CASH 4,875,000 (change 25,000) voided, then Transfer 4,000,000 + CASH 4,875,000 (change 0). 301 bills have both voided and active lines. | The new line |
| Refund | Not supported: no payment line has a negative amount. One active CASH line has change > amount (50,000 received, 60,000 change), and is counted as recorded (−10,000). | — |
| Payment of a voided check | Its payment lines are voided (method cleared) when the check is voided. Two no-invoice void checks keep an active line. | None. The bill is listed in VOID CHECK. |
| Bill without an invoice number | No-sales bills only: COMPLIMENT, DUTY MEAL and "Replacement For:", all `noSales`, type OTHER. | Their own lines (OTHER) |
| Closed bill without a payment line | 10,598 bills, all with total 0. | 0 |

**Results**

* **Invoiced, non-void bills.** Effective payments equal the bill total for 166,342 of the 166,352.
  Counting the voided lines too, only 166,047 match, which confirms that voided payments are
  cancelled amounts.
* **The 10 exceptions** are real recorded differences, not calculation effects:
  * 9 overpaid: change not recorded (e.g. bill 391,000 paid 400,000, or 130,000 paid 200,000), or
    rounding (+40 or +50);
  * 1 outstanding: bill 93,000 paid 92,997.
* **No-invoice bills.** 7,114 of 7,115 match; the remaining one is overpaid by 50.

`v_payment_index` drops voided payments only through its join to `tbl_payment_methods` (the method is
cleared). It keeps `total`, the **bill** total, on every line.

---

## 3. SQL changes

All statements are plain SELECTs that MySQL 5.0 accepts: joins, derived tables, GROUP BY, CASE,
`GROUP_CONCAT`, `STRAIGHT_JOIN`. They use no CTEs, window functions, JSON, temporary tables, views,
procedures, indexes or migrations. `gfs_read` stays SELECT-only.

**Date bound.** Each period query on `tbl_sales` adds `dateIndex BETWEEN yyyymm(from) AND yyyymm(to)`
next to the unchanged `date BETWEEN from AND to`. `dateIndex` is indexed and equals yyyymm of `date`
for all 185,098 bills on the copy. The Void, Item Sales, Print and Sales Consumption reports already
rely on it in production. Production check: section 7.

### 3.1 Summary Sales (`app/Services/SummarySalesReport.php`)

| Section | v1.1.1 | v1.1.2 |
|---|---|---|
| Department, Category, Discount per Department, Profit, Item per Category | `v_order_index` read 5 times | One query: the `v_order_index` joins and conditions written out on the base tables, totalled per item (`STRAIGHT_JOIN`, starting from the period's bills). The 5 sections are sums of those item rows. |
| Void Items | `v_void_order_index` | Same joins written out, `quantity < 0 and unitPrice > 0` |
| Sales Type, Shift, Visitor Statistic, Section Revenue, Month to Date | `v_sales_index` | `tbl_sales` + `tbl_invoices` + closing employee, written out |
| Payment, Cashier | `v_payment_index` | Written out, with explicit `voidPayment` and `voidCheck` conditions (effective payments; section 6). On the copy the result is identical to the view in every period. |
| Discount | `v_discount_index` | Written out |
| No Sales | `v_nosales` | Written out (`voidCheck` NULL or 0, `noSales`, amount − change) |
| No Sales Cost | Item cost of **all** sales lines in a subquery | Item cost of the period's no-sales bills only (the outer query keeps no others) |
| Void Payment | Full scan of the lines by `created` | Bills dated from 31 days before the period, then `voidPayment = 1 and created` in the period |
| Totals, first/last, Void Check, Outstanding, AR | `tbl_sales` by `date` | Same, plus the `dateIndex` bound |

Why the results are the same:

* **LEFT JOINs left out.** The views' LEFT JOINs to `tbl_customers`, to the employee
  (`v_discount_index`, `v_nosales`) and to the discount line (`v_order_index`) read no column used here.
  A LEFT JOIN on a primary key cannot add or remove rows.
* **INNER JOINs kept.** They can drop rows (a missing invoice, employee, item, category or department),
  so every one of them is kept.
* **One item has one category and one department**, so totalling per item first counts no line twice.
* **Grouping by name.** Department and category are grouped by name as MySQL groups them: letter case
  and trailing spaces ignored. The copy has no names that collide this way; check 7.3 confirms it on
  production.
* **Equal-value groups** are listed in name order. In v1.1.1 their order was not fixed: two Rp 0
  categories swapped places between periods.
* **Void Payment margin.** On the copy, every one of the 338 voided payments was created 0–27 hours
  after its bill's date. The Void Payment report uses the same 31-day margin.

Queries per page: 25 (v1.1.1: 29).

### 3.2 Sales (`app/Http/Controllers/SalesController.php`)

| Part | v1.1.1 | v1.1.2 |
|---|---|---|
| Payment summary per bill | Subquery over `v_payment_index` for all history, joined by invoice | For the bills being shown only: `tbl_sales s LEFT JOIN tbl_sales_lines pl ON pl.sales_id = s.id AND pl.type = 3 AND pl.voidPayment is 0 or NULL LEFT JOIN tbl_payment_methods pm`, grouped per bill (`app/Services/Reports/SalesPayments.php`) |
| List, no payment filter and no search | Page query + count, both with the subquery | Page the bills on `tbl_sales` alone (16 rows), then read the payments of those 16 bills |
| List with payment type or search | Subquery joined | The period's bills with their payment summary (one subquery, no join to it), then filter, sort and page |
| Summary cards | `tbl_sales` | Unchanged (plus the `dateIndex` bound) |
| Payment breakdown | `tbl_sales` joined to the all-history subquery; one bucket per bill, amount = bill total | The period's bills joined to their payment lines, grouped by the **line's** bucket |
| Export | All-history subquery | As the filtered list, all rows |
| Receipt popup and printed receipt | `v_order_index` / `v_payment_index` by invoice; amount per method = bill total | Items: same rows, written out and shared by both. Payments: the bill's effective payment lines (`SalesPayments::forBill`) |

Payment rules since the correction (section 2.1):

* paid = Σ (`amount − changeAmount`) of the bill's own payment lines (`type = 3`), voided payments
  (`voidPayment = 1`) left out, each line counted once;
* Diff = paid − bill total: negative = **outstanding**, positive = **overpaid**, under half a cent =
  balanced;
* bucket CASH / QRIS / EDC / OTHER from the active lines, MIXED when they have more than one bucket,
  OTHER (method "-", paid 0) when there is none; the "Other" filter shows every row labelled OTHER or MIXED;
* payment cards: each line's amount in its own bucket. A card's count is the number of bills that used
  the bucket, so a split bill counts on each of its cards, and a bill without payments counts under
  Other. The four amounts add up to the paid total of the period;
* methods in alphabetical order, separated by ", "; the search matches the active methods.

Sorting is unchanged, plus a final bill-id order (see section 5).

Queries per page: 5 (KPI, breakdown, count, page, page payments). v1.1.1 had 4, each carrying the
whole-history subquery.

### 3.3 `/sales/{invoiceId}` (`sales.show`)

The route pointed at a method that did not exist (HTTP 500). It now renders the existing invoice page,
`resources/views/sales/receipt.blade.php`, which had no route using it. The page gets the same data as
the receipt popup (header, items, effective payments, Paid Total, Diff with Balanced / Outstanding /
Overpaid). No new interface was built.

* **Lookup.** Only `tbl_sales.invoice_id`, never the bill id. The number must be digits without leading
  zeros (`whereNumber` plus a check), so `0`, `007` or an empty value cannot reach a bill without an
  invoice number or another invoice. Void checks are excluded, as in the receipt.
* **Responses.** An unknown number returns 404. A user without `sales.index` gets 403 (the existing
  permission map).
* **Today restriction.** An invoice link carries no period, so `restrict.today.report` alone could not
  protect today's bills. The receipt JSON, the printed receipt (`print.receipt`, which is outside that
  middleware group) and `sales.show` now check the bill's own day with
  `RestrictTodayReport::isRestricted`: 403 until the day is closed.

---

## 4. Benchmarks

### 4.1 Report calculation, local copy (median)

Periods ending 2026-12-05. "q" = Quinos queries. The v1.1.2 figures were measured **after the payment
correction** (acceptance run, 14 Dec 2026). The performance pass before it measured the same within
run-to-run noise, except Sales, which is now somewhat faster: payments no longer join the invoice and
employee tables.

**Sales page** (first page, default sort):

| Period | v1.1.1 | v1.1.2 | q (old → new) |
|---|---:|---:|---|
| 1 day | 1,036 ms | 8 ms | 4 → 5 |
| 7 days | 1,064 ms | 24 ms | 4 → 5 |
| 30 days | 1,289 ms | 39 ms | 4 → 5 |
| 90 days | 1,815 ms | 90 ms | 4 → 5 |
| 1 year | 8,157 ms | 594 ms | 4 → 5 |

**Summary Sales** (all sections):

| Period | v1.1.1 | v1.1.2 | q (old → new) |
|---|---:|---:|---|
| 1 day | 27,490 ms | 70 ms | 29 → 25 |
| 7 days | 27,550 ms | 150 ms | 29 → 25 |
| 30 days | 27,992 ms | 294 ms | 29 → 25 |
| 90 days | 28,211 ms | 652 ms | 29 → 25 |
| 1 year | 30,672 ms | 4,281 ms | 29 → 25 |

**Sales export** (XLSX, 1 query):

| Period | v1.1.1 | v1.1.2 | DB part (old → new) |
|---|---:|---:|---|
| 1 day | 155 ms | 73 ms | 87 → 5 ms |
| 7 days | 382 ms | 275 ms | 118 → 13 ms |
| 30 days | 1,324 ms | 1,092 ms | 249 → 34 ms |
| 90 days | 3,248 ms | 2,785 ms | 493 → 84 ms |
| 1 year | 23,225 ms | 19,485 ms | 3,984 → 621 ms |

Most of the export time is PhpSpreadsheet writing the XLSX (unchanged format). A one-year export (21,110 bills) takes 19 s and 228 MB of PHP memory, before and after.

Receipt popup (JSON, 3 queries): 2 ms before and after.

### 4.2 With MySQL 5.0 derived-table handling emulated

Same data, with MariaDB's subquery optimisations switched off for the session, as MySQL 5.0 lacks them.
Values are medians; runs over 60 s were measured once.

| Period | Sales v1.1.1 | Sales v1.1.2 | Summary v1.1.1 | Summary v1.1.2 | Export v1.1.1 | Export v1.1.2 |
|---|---:|---:|---:|---:|---:|---:|
| 1 day | 13.0 s | 0.01 s | 29.6 s | 0.08 s | 4.3 s | 0.07 s |
| 7 days | 19.0 s | 0.02 s | 30.2 s | 0.15 s | 8.1 s | 0.28 s |
| 30 days | 46.2 s | 0.04 s | 30.4 s | 0.29 s | 22.2 s | 1.1 s |
| 90 days | 103.4 s | 0.09 s | 34.7 s | 0.66 s | 54.5 s | 2.8 s |
| 1 year | 637 s | 0.59 s | 45.7 s | 4.5 s | 341 s | 19.0 s |

The v1.1.1 Sales times grow with the period: the 30-day page passes 46 s, close to the 60 s / 504
reported in production. v1.1.2 is unaffected by the emulation because it no longer joins a
subquery.

### 4.3 Full HTTP response, v1.1.2

Local `php artisan`-style request: app database in-memory, Quinos = local copy.

| Period | Sales (uncached; never cached) | Summary Sales uncached | Summary Sales warm cache | HTML Sales / Summary |
|---|---:|---:|---:|---|
| 1 day | 27 ms | 93 ms | 19 ms | 124 KB / 243 KB |
| 7 days | 41 ms | 174 ms | 20 ms | 126 KB / 312 KB |
| 30 days | 56 ms | 311 ms | 21 ms | 126 KB / 360 KB |
| 90 days | 106 ms | 679 ms | 22 ms | 126 KB / 408 KB |
| 1 year | 705 ms | 4,300 ms | 22 ms | 126 KB / 619 KB |

Targets: Sales < 1 / 2 / 3 / 5 s and Summary Sales < 2 / 3 / 5 / 10 s for 1 / 7 / 30 / 90 days.
All are met locally. **Production is slower and must be measured there** (section 7).

At one year every Summary query reading a year of sales lines costs about 0.4 s. Payment and
Cashier could share one read, saving about another 0.45 s. This was not done: it would group
free-text payment names in PHP.

---

## 5. Financial reconciliation

### 5.1 Performance pass: v1.1.1 against v1.1.2 before the payment correction

This run checked the rewrite alone, with the v1.1.1 payment rules still in place. The payment
correction that followed is reconciled in 5.3.

**Periods:**

* 1 day (2026-12-05);
* a month's first day (2026-12-01);
* a day with void checks, a voided payment and 15 no-sales bills (2026-11-29);
* 7, 30 and 90 days;
* 1 year;
* an empty day;
* Apr–Jun 2025 (AR charges and settlements).

**Sales**: 16 variants per period:

* default sort; page 2; each sort;
* each payment type; each outlet;
* searches by method and by number; a combined filter.

Also 4 XLSX exports per period (read back cell by cell) and 4 receipts per period.

**Summary Sales**: all 26 sections.

Results:

* **Summary Sales**:
  * 233 of 234 sections are identical in order, keys and types, with numbers equal to within 1e-6.
  * The one exception is the order of two Rp 0 categories (see 3.1); their values are identical.
* **Totals**:
  * every KPI card, payment-breakdown card, row value, export cell and receipt is identical;
  * floating-point sums differ at most in the 17th significant digit (e.g. 16,495,651.516052255 against
    …257), because the server adds the same values in a different row order;
  * shown and exported amounts (whole rupiah) are identical.
* **Sales lists**:
  * all 144 pages compared have the same rows, or differ only inside groups of bills with the same sort
    key and no invoice number (for example 0-total no-sales bills, which share the business-day `date`);
  * v1.1.1 returned those in any order, so one could appear on two pages;
  * every export holds exactly the same rows.
* **Production settings**: the run was repeated with emulated prepares (as production's
  `DB_REPORTS_EMULATE_PREPARES=true`), with the same result.

### 5.3 Payment corrections (acceptance run, same nine periods)

The v1.1.1 output (`base`) was compared with v1.1.2 after the correction, and both with an independent
read of the recorded payment lines, using raw SQL written separately from the application code.

**How each figure was classified:**

* **Unchanged correct figures.** No difference at all, apart from the known tie orders of 5.1:
  * KPI cards (Gross, Service, Tax, Discount, Avg Order);
  * every Sales column except Payment Method, Paid Total and Diff;
  * the row set of every list without the "Other" filter;
  * every receipt header and item list;
  * all 26 Summary Sales sections, Payment and Cashier included.
* **Intentionally corrected figures.** Only Paid Total, Diff, Payment Method, the payment cards and the
  "Other" filter's rows changed. Across the 70,084 export rows (three exports per period), only those
  three columns changed.
* **Unexpected discrepancies: 0.**
  * In every period, every Sales row and export row has the paid total, bucket and methods that the
    recorded lines give.
  * The cards equal the recorded payments per bucket, and Summary Payment equals the effective
    payments of the invoiced bills.
  * The receipt popup's paid total, Diff, received and change match the recorded lines for all 196
    multi-payment or unequal bills of the 90-day and Apr–Jun 2025 periods.
  * With emulated prepares (production setting) the results are identical (4.2).

**Paid Total and Diff (Sales list, export, receipt)**

| Period | Bills | Gross | Paid v1.1.1 | Paid v1.1.2 | Rows with Diff ≠ 0, v1.1.1 → v1.1.2 | Σ Diff, v1.1.1 → v1.1.2 |
|---|---:|---:|---:|---:|---|---|
| 1 day | 70 | 18,961,250 | 18,921,250 | 18,961,250 | 2 → 0 | −40,000 → 0 |
| month's 1st day | 34 | 9,385,050 | 9,312,000 | 9,385,050 | 3 → 0 | −73,050 → 0 |
| day with voids | 122 | 38,449,200 | 42,056,000 | 38,449,200 | 3 → 0 | 3,606,800 → 0 |
| 7 days | 298 | 84,115,500 | 89,586,250 | 84,115,500 | 22 → 0 | 5,470,750 → 0 |
| 30 days | 1,199 | 355,566,750 | 373,932,950 | 355,566,750 | 97 → 0 | 18,366,200 → 0 |
| 90 days | 3,144 | 994,554,750 | 1,058,940,350 | 994,554,750 | 311 → 0 | 64,385,600 → 0 |
| 1 year | 21,110 | 6,781,276,600 | 7,099,632,650 | 6,781,276,600 | 1,479 → 0 | 318,356,050 → 0 |
| Apr–Jun 2025 | 7,963 | 2,495,702,450 | 2,604,607,200 | 2,495,702,540 | 375 → 2 | 108,904,750 → +90 |
| empty day | 0 | 0 | 0 | 0 | 0 → 0 | 0 → 0 |

The reasons for the corrected rows, using the 1-year period as the example:

| Reason | Rows | Paid v1.1.1 | Paid v1.1.2 | Difference |
|---|---:|---:|---:|---:|
| Bill paid with 2 lines: v1.1.1 showed 2 × the bill total | 415 | 703,496,800 | 351,748,400 | −351,748,400 |
| Bill paid with 3 lines: 3 × the bill total | 4 | 18,039,000 | 6,013,000 | −12,026,000 |
| No invoice number: v1.1.1 showed no payment (paid 0, Diff = −total); now its own no-sales payment | 1,060 | 0 | 45,418,350 | +45,418,350 |

In Apr–Jun 2025 two bills really were overpaid and are now shown as such:

* Invoice 136212: bill 20,375,000, three lines paying 20,375,040. v1.1.1 showed 61,125,000 (Diff
  40,750,000); v1.1.2 shows 20,375,040 (Diff **+40, Overpaid**).
* Invoice 136919: bill 11,948,150, paid 11,948,200. v1.1.1 showed 11,948,150 (Diff 0, which hid the
  overpayment); v1.1.2 shows Diff **+50, Overpaid**.

No bill in these periods was underpaid. The only outstanding bill in the history is invoice 16921
(2021): bill 93,000, paid 92,997, Diff −3.

**Payment cards** (count = bills using the method; amount)

| Period | Card | v1.1.1 | v1.1.2 | Difference |
|---|---|---:|---:|---:|
| 30 days | Cash | 330 / 72,865,900 | 358 / 74,273,900 | +28 / +1,408,000 |
| | EDC | 125 / 59,973,050 | 126 / 64,177,050 | +1 / +4,204,000 |
| | QRIS | 585 / 200,150,000 | 614 / 213,884,000 | +29 / +13,734,000 |
| | Other | 129 / 2,431,800 | 131 / 3,231,800 | +2 / +800,000 |
| | **Sum** | **335,420,750** | **355,566,750** | **+20,146,000** |
| 1 year | Sum | 6,478,001,200 | 6,781,276,600 | +303,275,400 |

* Reason: the 30 MIXED bills of the 30 days (Rp 20,146,000) were on no card. Their cash, card, QRIS and
  other lines now count in their own cards.
* In every period the four cards now add up to the paid total, which equals Gross Sales apart from
  real over- or underpayments (+90 in Apr–Jun 2025).
* The single-bucket bills are unchanged.

**"Other" filter (list and export):** it now includes the bills shown as OTHER that it used to leave
out. Those are bills without an invoice number (now carrying their own OTHER payment) and bills without
payment lines. Rows in the 30-day period: 31 → 159.

**Summary Sales:** no figure changed. Payment and Cashier now name the `voidPayment` and `voidCheck`
conditions explicitly. On the copy they give the same rows as `v_payment_index`, because no voided
line has a payment method. Their sum equals the effective payments of the invoiced bills, which equals
the Summary total apart from real over- or underpayments.

### 5.2 Against recorded Quinos values

`tests/Feature/SalesReportsTest.php` (SQLite stand-in) checks every section against hand-calculated
recorded values. The dataset covers:

* a bill with change given, discount, service, tax and rounding;
* a partial void with its negative void line;
* a paid modifier and a free "no report" modifier;
* split cash + QRIS; EDC after a voided cash payment; QRIS only;
* the worked example of the acceptance prompt (bill 500,000: cash received 300,000 with 50,000 change,
  plus debit 250,000, after a voided debit of 500,000 whose method Quinos cleared): paid 500,000,
  Diff 0, MIXED, Cash card 250,000, EDC card 250,000;
* an overpaid bill (391,000 paid 400,000, change not recorded: +9,000) and an underpaid one (93,000
  paid 92,997: −3);
* a duty meal without invoice number; a voided check; a Rp 0 compliment; an open bill;
* bills on another day and in another month.

The tests assert:

* Summary totals equal the bill values and satisfy subtotal − discount + service + tax + rounding = total.
* Department and Category add up to the Summary subtotal; Item per Category adds up to each category.
* Profit, Discount, Void Items, Void Check, Void Payment, No Sales (Rp 0 compliment left out), No Sales
  Cost, Payment, Cashier, Type, Shift, Section and Month to Date.
* Sales cards, rows, filters, search, sorting, paging, export columns and receipt; the cards add up to
  the paid total.
* Receipt popup and printed receipt: received, change and effective amount per method; balanced,
  outstanding and overpaid.
* `/sales/{invoiceId}`: the invoice page with the receipt's figures; 404 for unknown, `0`, zero-padded or
  non-numeric numbers; 403 without permission; the today restriction on the link, the receipt JSON and
  the printed receipt, lifted once the day is closed.
* Query efficiency: no Quinos views; item lines read once; the `dateIndex` bound; payments read for the
  page's bills only; at most 5 queries per Sales page and 26 for Summary Sales.

---

## 6. Findings and decisions

| # | Finding | Status |
|---|---|---|
| 1 | Sales Paid Total, Diff and receipt payment amounts were the **bill total** repeated per payment line | **Corrected**: recorded payments (section 3.2) |
| 2 | Payment cards: MIXED bills were written to Other, then replaced by the Other group, so they appeared on no card | **Corrected**: each payment line counts in its own card; the cards add up to the paid total |
| 3 | "Payment bucket includes voided payment lines" (reported in the performance pass) | **Not a defect on real data.** Quinos clears the method of a voided payment, so neither v1.1.1 nor v1.1.2 counted one (the earlier test data kept the method). The `voidPayment` condition is now explicit in Sales and Summary Sales. |
| 4 | "Summary Payment includes voided checks' payments" | **Same as 3.** The payments of a voided check are voided by Quinos. The `voidCheck` condition is now explicit in Summary Payment and Cashier; on the copy the sections are identical to before in every period. Production check: 7.7. |
| 5 | Quinos's Summary header query does not exclude voided checks; GFS does | **Kept** (GFS excludes them, and the Payment section now does too) |
| 6 | Route `sales.show` pointed to a missing method | **Corrected** (section 3.3) |
| 7 | Bills without an invoice number showed no payment ("-", paid 0, Diff = −total) and were missing from the "Other" filter | **Corrected**: their own no-sales payment (DUTY MEAL, COMPLIMENT, …) is shown; they are in the "Other" filter as shown |
| 8 | Invoice links (receipt JSON, printed receipt) bypassed the today restriction | **Corrected** (section 3.3) |

Unchanged on purpose:

* **Audit reports.** VOID PAYMENT (Summary Sales) and VOID CHECK still list every voided payment and
  voided check, with the same rows.
* **Bills on screen.** The Sales list and its cards still cover closed, non-void bills only.
* **Gross Sales** is still the sum of bill totals.

---

## 7. Production verification (read-only)

Run these outside operational hours (not between 08:30 and 18:00 WIB), as `gfs_read`. All are SELECTs.
Some scan `tbl_sales` or `tbl_sales_lines` once.

### 7.1 `dateIndex` matches `date`

Expected: `mismatches = 0`.

```sql
SELECT COUNT(*) AS bills,
       SUM(NOT (dateIndex <=> DATE_FORMAT(date, '%Y%m') + 0)) AS mismatches
FROM tbl_sales;
```

If it is not 0, **do not deploy v1.1.2**: bills with a wrong `dateIndex` would be missed without any
error. Report it. This check is a deployment blocker.

### 7.2 Voided payments are created within 31 days of the bill date

Expected: `outside = 0`.

```sql
SELECT COUNT(*) AS voided,
       SUM(sl.created < s.date OR sl.created > s.date + INTERVAL 31 DAY) AS outside
FROM tbl_sales_lines sl JOIN tbl_sales s ON s.id = sl.sales_id
WHERE sl.voidPayment = 1;
```

### 7.3 No department or category names that differ only in case or trailing spaces

Expected: no rows.

```sql
SELECT UPPER(TRIM(TRAILING ' ' FROM name)) k, COUNT(*) n FROM tbl_departments GROUP BY k HAVING n > 1;
SELECT UPPER(TRIM(TRAILING ' ' FROM name)) k, COUNT(*) n FROM tbl_categories  GROUP BY k HAVING n > 1;
```

### 7.4 Same figures before and after the update

1. **Before updating**, on v1.1.1, download for two closed past days and one past month:
   * the Summary Sales export;
   * the Sales export (default sort).
2. **After updating**, download the same files again and compare them cell by cell. Expected:
   * the Summary Sales exports are identical, apart from the "Generated" line;
   * in the Sales exports, the row set and order are the same, except that no-invoice bills with the
     same time may be ordered differently;
   * every column except **Payment Method, Paid Total and Diff** is identical;
   * those three columns change only for:
     * bills paid with more than one line: Paid Total = bill total, no longer 2 × or 3 ×;
     * bills without an invoice number: their DUTY MEAL / COMPLIMENT / … payment instead of "-" and 0;
   * in the new file, Σ Paid Total = Σ Total plus the overpaid and minus the outstanding rows; those rows
     are the ones check 7.8 lists.

### 7.5 Timings on production

* Open Sales and Summary Sales for 1, 7, 30 and 90 days, uncached: use a past period not opened before,
  or Refresh in Report Cache.
* Record the times against the targets in 4.3.
* Run this at a quiet time first: a 90-day Summary reads 90 days of sales lines.

### 7.6 Rollback

Redeploy v1.1.1. Nothing was changed in Quinos or the app database, and the cache keys are unchanged.

### 7.7 Voided payments and void checks carry no active payment

Expected: `voided_with_method = 0` and `active_on_void_checks = 0`, as on the copy.

```sql
SELECT COUNT(*) AS voided, SUM(paymentMethod_id IS NOT NULL) AS voided_with_method
FROM tbl_sales_lines WHERE type = 3 AND voidPayment = 1;

SELECT COUNT(*) AS active_on_void_checks, SUM(sl.amount - sl.changeAmount) AS amount
FROM tbl_sales s
JOIN tbl_sales_lines sl ON sl.sales_id = s.id AND sl.type = 3
JOIN tbl_payment_methods pm ON pm.id = sl.paymentMethod_id
WHERE s.closed = 1 AND s.voidCheck = 1 AND s.invoice_id IS NOT NULL
  AND (sl.voidPayment IS NULL OR sl.voidPayment = 0);

SELECT SUM(voidPayment IS NULL) AS flag_null FROM tbl_sales_lines WHERE type = 3;
```

* **If either expected value is not 0.**
  * Summary Payment and Cashier will be lower than the Quinos media report by exactly those cancelled
    amounts (intended).
  * Summary Sales periods already in the Smart Report Cache keep the earlier figure until refreshed.
    Use **Refresh** in Report Cache for those periods; do not clear the cache.
  * The Sales page is not cached.
* **`flag_null`** is informational: lines with no flag are counted as active, as Quinos does.

### 7.8 Payments against bill totals (one closed month)

Lists the bills whose recorded payments differ from their total. These are the rows the Sales page
labels Outstanding or Overpaid.

```sql
SELECT t.invoice_id, t.total, t.paid, t.paid - t.total AS diff
FROM (SELECT s.id, s.invoice_id, s.total, COALESCE(SUM(sl.amount - sl.changeAmount), 0) AS paid
      FROM tbl_sales s
      LEFT JOIN tbl_sales_lines sl ON sl.sales_id = s.id AND sl.type = 3
           AND (sl.voidPayment IS NULL OR sl.voidPayment = 0)
      WHERE s.closed = 1 AND s.voidCheck = 0
        AND s.dateIndex = 202611 AND s.date BETWEEN '2026-11-01 00:00:00' AND '2026-11-30 23:59:59'
      GROUP BY s.id, s.invoice_id, s.total) t
WHERE ABS(t.paid - t.total) >= 0.005;
```

Expected: a handful of rows at most; the copy has none for November 2026. Compare them with the
non-zero Diff rows of the Sales export for the same month.

### 7.9 Final production verification checklist

Outside operational hours (not 08:30–18:00 WIB), as `gfs_read`, SELECT only:

1. [ ] **7.1 `dateIndex`: mismatches = 0.** Blocker: if not 0, stop and do not deploy.
2. [ ] 7.2 voided payments within 31 days: outside = 0 (otherwise VOID PAYMENT could miss a row; report).
3. [ ] 7.3 no colliding department or category names.
4. [ ] 7.7 voided payments without a method and no active payment on void checks (or note the amounts,
   and refresh the affected Summary periods in Report Cache).
5. [ ] 7.8 run for one closed month and keep the result.
6. [ ] Before deploying: download the 7.4 "before" files.

After deploying with `deploy-update.ps1` (no `.env`, cache, Docker or Cloudflare change):

7. [ ] 7.4 "after" files: Summary identical; Sales differs only in Payment Method, Paid Total and Diff,
   as described, and the non-zero Diff rows match 7.8.
8. [ ] Sales page for a closed day:
   * the four cards add up to Gross Sales (apart from the 7.8 rows);
   * open a split-payment bill: one line per method, received and change shown, Diff 0 · Balanced.
9. [ ] `/sales/<invoice of a closed day>` shows the invoice page with the same figures as the popup;
   `/sales/<unknown number>` returns 404.
10. [ ] A user with "restrict today report": today's invoice link and `/print/receipt/<today's invoice>`
    return 403 before the day is closed.
11. [ ] Printed receipt of a cash bill with change: received amount and Change line.
12. [ ] 7.5 timings, 1 / 7 / 30 / 90 days, against the targets.
13. [ ] Mail (Microsoft Graph) and the scheduler run as before: see the deploy runbook.

---

## 8. Index limitations (documented, not changed)

Quinos was not modified. These indexes would help further, but adding them is a decision for the Quinos
database owner:

* `tbl_sales.date`: none. GFS uses the indexed `dateIndex` (month) instead; within a month the bills
  are still scanned.
* `tbl_sales_lines.created`, `voidPayment`, `voidTime`: none. Void Payment narrows the scan through
  the bill date instead.
* `tbl_ar_payments.date`: not checked; the table is small.

---

## 9. Dashboard (v1.1.3)

v1.1.3 changes **how** the Dashboard reads Quinos. Every card, filter, permission, the layout and the
theme stay as they were; on the local copy every amount is identical to v1.1.2 in all nine test
periods (9.4). Visual acceptance then corrected two charts (9.7): Top Selling Products gained a
Quantity / Revenue toggle, and Outlet Comparison colours follow the outlet. Data, method and MySQL 5.0
emulation are the same as in v1.1.2 (top of this document). v1.1.2 timings: 3 runs; v1.1.3: 5 runs;
medians, measured again after the visual acceptance changes.

### 9.1 Root causes (measured per component, v1.1.2)

| Component | Source in v1.1.2 | 1 day | 1 year |
|---|---|---:|---:|
| Cards (sales, transactions, average, discount, pax) | `tbl_sales`, `dateIndex` + date | 7 ms | 62 ms |
| Daily trend | `tbl_sales` | 1 ms | 86 ms |
| Hourly sales | `tbl_sales` | 1 ms | 83 ms |
| **Sales by department** | **`v_order_index` by date** | **4,893 ms** | **5,069 ms** |
| **Sales by category** | **`v_order_index` by date** | **4,707 ms** | **5,131 ms** |
| **Top products** | **`v_order_index` by date** | **4,934 ms** | **5,321 ms** |
| Payment breakdown | `v_payment_index` by date | 67 ms | 426 ms |
| Outlet comparison | `tbl_sales` | 2 ms | 91 ms |
| **Total** (8 queries) | | **14.6 s** | **16.3 s** |

* **Three full scans of the order view.** `v_order_index` joins every bill to its lines, items,
  categories, departments and employees. Filtered on `date` (no index), the view could not use the
  indexed `dateIndex`, so each of the three item charts read all 185,000 bills and 1.4 million lines,
  about 4.7 s whatever the period. Together they were 97 % of the time even for one day.
* **The payment view** had the same problem on a smaller scale (0.07–0.43 s).
* The bill queries were already bounded by `dateIndex` and fast.
* No repeated calculation in PHP; memory was small (< 1.1 MB). The payload was 2.6–32 KB.

The production slowness of the Dashboard recorded during the Phase 2 checks (14.4 s cold,
[report-cache.md](report-cache.md)) is this cost.

### 9.2 SQL and PHP changes (`app/Services/DashboardReport.php`)

* **Item charts: one query instead of three.** The `v_order_index` rows are written out on the base
  tables (`QuinosSql::orderIndexLines`: the view's joins and conditions, bills bounded by `dateIndex`
  and `date`), totalled in SQL per department, category and item description. The three charts are
  sums of those rows in PHP:
  * Department: all departments, by revenue; blank or missing name = `OTHER` (as before).
  * Category: the 10 largest by revenue; blank = `OTHER`.
  * Top products: the 10 largest by quantity (`topProducts`, as before) and, for the Revenue view,
    the 10 largest by revenue (`topRevenue`, new); blank names left out. Both are sums of the same
    rows: no extra query.
  * Grouping by name follows MySQL's `GROUP BY` on a name: letter case and trailing spaces are
    ignored (`QuinosSql::nameKey`), and the label is the first spelling met.
  * Quantity = quantity − voidQuantity; revenue = quantity × unit price (before discount), exactly the
    view's columns.
  * An item has one category and a category one department, so no line is counted twice. Rows
    returned: 154 for 1 day, 305 for 30 days, 436 for a year (under 1 MB of PHP memory).
* **Payments.** `v_payment_index` is written out on the base tables (`SalesPayments::invoicedLines`):
  closed, invoiced bills, payment lines with a payment method, amount = received − change. Two
  conditions are now explicit: voided payments (`voidPayment`) and void checks are left out. Quinos
  already clears the payment method of both, so the figures do not change (9.4). Summary Sales
  Payment and Cashier use the same builder.
* **Bill queries** (cards, daily, hourly, outlets) are unchanged.
* **Not used**, on purpose: the Summary Sales or Sales report classes (the Dashboard calls only the
  shared query builders), views, `WITH`, window functions, JSON functions, temporary tables. All SQL
  runs on MySQL 5.0.21: `STRAIGHT_JOIN` (MySQL only, omitted on SQLite), `CASE`, `COALESCE`, `NULLIF`,
  `SUM`, `GROUP BY`.

Access path (EXPLAIN on the copy): up to about 90 days, `tbl_sales` is read through the `dateIndex`
index, then lines by `sales_id`. For a year the optimiser scans `tbl_sales` once, because the year is
most of the table; the lines are still reached by `sales_id`.

### 9.3 Benchmarks (local copy, median)

Report calculation (`DashboardReport::all()`), uncached:

| Period | v1.1.2 | v1.1.3 | v1.1.3, MySQL 5.0 emulation + emulated prepares | Queries | Peak memory | Payload |
|---|---:|---:|---:|---|---:|---:|
| 1 day (5 Dec 2026) | 14,470 ms | 21 ms | 20 ms | 8 → 6 | 1.1 MB | 6.6 KB |
| 1 day, first of month | 14,433 ms | 11 ms | 10 ms | 8 → 6 | 0.2 MB | 6.6 KB |
| 7 days | 14,167 ms | 48 ms | 45 ms | 8 → 6 | 0.4 MB | 7.2 KB |
| 30 days | 14,320 ms | 103 ms | 100 ms | 8 → 6 | 0.5 MB | 9.0 KB |
| 90 days | 14,449 ms | 249 ms | 247 ms | 8 → 6 | 0.6 MB | 13.4 KB |
| 1 year | 16,038 ms | 1,742 ms | 1,728 ms | 8 → 6 | 0.9 MB | 33.6 KB |
| Empty day | 14,320 ms | 8 ms | 7 ms | 8 → 6 | 0.1 MB | 2.7 KB |
| Q2 2025 | 14,632 ms | 629 ms | 619 ms | 8 → 6 | 0.7 MB | 13.6 KB |

Database time is 95–99 % of each figure. The payload is about 1.1 KB larger than in v1.1.2: the
revenue top 10.

Full HTTP response (`GET /dashboard`, in-process, app database SQLite), 5 runs each:

| Period | Target | Uncached | DB time | Warm (cached) | HTML | Peak memory |
|---|---:|---:|---:|---:|---:|---:|
| 1 day | < 1 s | 31 ms | 12 ms | 14 ms | 69.0 KB | 0.4 MB |
| 7 days | < 1.5 s | 63 ms | 45 ms | 14 ms | 70.6 KB | 0.5 MB |
| 30 days | < 2 s | 120 ms | 101 ms | 14 ms | 71.6 KB | 0.6 MB |
| 90 days | < 5 s | 265 ms | 244 ms | 14 ms | 74.3 KB | 0.7 MB |
| 1 year | < 10 s | 1,778 ms | 1,749 ms | 14 ms | 86.5 KB | 1.0 MB |

With MySQL 5.0 emulation and emulated prepares: 30 / 64 / 120 / 267 / 1,755 ms. In-process, the time
to first byte equals the total (the page is sent in one piece). An uncached request makes 7 Quinos
queries: the 6 above plus the cache's own `SELECT CONNECTION_ID()` (in-flight marker). A warm request
makes none (warm target < 100 ms: met).

Production is slower than the copy and was not timed: heavy queries are not run there during operating
hours. Measure it with 9.8, step 6.

### 9.4 Financial reconciliation

**v1.1.2 against v1.1.3**, same data, nine periods (1 day, first of month, 7, 30, 90 days, 1 year,
an empty day, a day with partial voids, Q2 2025), every field compared:

* **Identical:** every card (transactions, Total Sales, Gross, discount, net, average ticket, pax,
  average per pax), daily trend, hourly sales, departments, categories, payments (bucket, count,
  amount) and outlets, in all nine periods. Also identical with MySQL 5.0 emulation and emulated
  prepares.
* **Top products:** the same quantities and revenue. Where items tie on quantity at the 10th place,
  v1.1.2 picked one arbitrarily (the order of rows MySQL happened to return); v1.1.3 takes them in name
  order. Seen in 4 of 9 periods (for example 1 day: "ICED KOPI GULA AREN" instead of "SOP IGA", both
  with the same quantity); in 3 more, tied items swapped places within the 10.
* **Name spellings:** no period on the copy had two spellings of one name in the same chart. If one
  occurs, the label is the first spelling met, as MySQL did.
* **Top products by revenue (new view):** checked against `v_order_index` ranked by revenue in SQL (the
  v1.1.2 query ordered by revenue): the same 10 items, quantities and revenue, in the same order, in all
  nine periods.

**Against Summary Sales, Sales and the recorded bills** (v1.1.3, eight non-empty periods):

| Check | Result |
|---|---|
| Cards = Summary Sales totals (transactions, subtotal, discount, total, pax) | equal in every period |
| Total Sales and Gross = Σ recorded invoiced bills (closed, not void) | equal |
| Σ departments = Σ categories (all) = Summary Department = Summary Category = Gross (subtotal) | equal |
| Σ payments = Summary Payment | equal |
| Σ payments − Total Sales = Σ (paid − total) of unbalanced bills | equal; 0 everywhere except Q2 2025: +90 from 2 overpaid bills |
| Σ outlets = Σ hourly = Σ daily = Total Sales | equal |
| Sales page Gross − Dashboard Total Sales = bills without an invoice number | equal (for example 1 day: 3 bills, 40,000) |

The tests (`tests/Feature/DashboardReportTest.php`) check the same rules on hand-checked bills:
discount, service, tax and rounding, partial voids, paid and free modifiers, a voided payment, a void
check, a compliment (Rp 0), a duty meal, split cash + QRIS, change given, an overpaid and an
outstanding bill.

### 9.5 Meaning of the figures (unchanged; documented, not corrected)

No calculation error was found. These are existing meanings, kept as they were:

1. **Total Sales** is the sum of bill totals (after discount, with service, tax and rounding).
   "Gross" under it is the sum of subtotals (before discount, without service and tax).
2. **Department, category and top products** are before discount and without service or tax, so they
   add up to Gross, not to Total Sales.
3. **Payment breakdown** is what was paid (received − change), not revenue. It equals Total Sales
   except for over- and underpaid bills (Q2 2025: +90). Its count (not shown on the chart) counts payment
   lines, so a split bill counts once per method.
4. **Hourly sales** use the time the bill was closed; the **daily trend** uses the business date.
   A bill closed after midnight counts in hour 00–03 of its business day.
5. **Top products by revenue** is quantity × unit price before discount, like the department and
   category charts; the chart's note says "before discount".
6. **Bills without an invoice number** (duty meal, compliment, replacement) are not in the Dashboard.
   The Sales page counts them, so its Gross is higher by their total (9.4).
7. Department and category revenue include lines whose item is excluded from reports (`noReport`)
   when they have a price, as `v_order_index` does.

### 9.6 Smart Report Cache

* **Unchanged:** enabled, adaptive, warming off; global scope, scheduled strategy, freshness, the
  permission check and today restriction. The report cache is not cleared.
* **Targeted version bump: `dashboard` `calc_version` 1 → 2** (`config/report_cache.php`). The cached
  data gained a key, `topRevenue` (the Revenue view). An entry cached by v1.1.2 does not have it, so it
  must not be served to the new page. The version is part of every Dashboard key
  (`…:dashboard:c2:…`), and the manager also rejects an entry whose stored version differs, so:
  * after the deploy every Dashboard period is calculated once more on its first visit (0.03–1.8 s,
    9.3); no other report is affected (Summary Sales and the Daily reports keep version 1 and their
    entries);
  * version-1 Dashboard entries are no longer read; they expire on their normal freshness (at most
    1 day) and the nightly safe prune removes them; nothing has to be cleared;
  * during a rolling deploy the old code reads only version-1 keys and the new code only version-2
    keys, so neither can read the other's data.
* Otherwise the payload has the same keys, row fields and values as v1.1.2. In the item rows, numbers
  are now always PHP floats (v1.1.2 on production stored numeric strings); the page and Chart.js read
  both.
* **Cold performance** was the problem; with an uncached 1-year Dashboard at 1.8 s and a day at
  31 ms, no further warming is needed.

### 9.7 Front end

**Performance pass** (no front-end change): checked on the rendered page with real data (1 day,
1 year, empty day), headless Edge, reduced motion, 204 views: widths 320, 390, 768, 1440, 1920 and
2560, light and dark, each of the 7 desktop layouts (768 px and up) and 3 mobile layouts (below
768 px).

* No horizontal overflow, no JavaScript errors, the chosen layout applied in every view.
* Each chart is created once (6 charts for one day, 7 with the daily trend), after the web font loads;
  the light/dark switch updates the existing charts without recreating them.
* Embedded chart data: 2.7–34 KB.

Two existing chart defects were found:

* **Top Selling Products**: the Qty bars did not show. On a horizontal bar chart `yAxisID` does not
  give Qty its own scale, so quantities (hundreds) shared the revenue axis (millions) and drew at about
  0 px. At 320–390 px long item names were cut at the left.
* **Outlet Comparison**: colours followed the bar's rank, not the outlet, so BALKON was green in one
  period and HALL in another.

**Visual acceptance changes** (`resources/views/dashboard/index.blade.php`, `resources/css/theme.css`):

* **Top Selling Products: Quantity / Revenue toggle.** One ranking at a time on its own axis:
  * Quantity (default): the 10 items sold most, as before; Revenue: the 10 items with the highest
    revenue (before discount). Each view is its own top 10, so an item can be in one and not the other.
  * The tooltip shows both figures for the item, the ranked one first, with the full name.
  * The x axis is shown with the metric's units; on charts narrower than 480 px, revenue ticks use the
    Indonesian short form ("100 jt") and names longer than 16 characters are shortened (full name in
    the tooltip).
  * The toggle is the theme's segmented control (`.gfs-tabs`, compact `.gfs-tabs-sm`), buttons with
    `aria-pressed` in a `fieldset`; the canvas has an `aria-label` listing the 10 items and values.
  * Switching does not reload the page or query anything: both lists are in the page.
* **Outlet Comparison: colour per outlet.** HALL green, BALKON amber, VIP blue, OTHER neutral grey,
  whatever their order. Steps of the theme's own hues, one set per theme, checked with the palette
  validator against the card surface (all pairs, since bars reorder): colour-vision separation
  ΔE ≥ 8.3, normal vision ≥ 15, contrast ≥ 3:1 in both themes. The grey is neutral on purpose. Bars keep
  their name labels, so colour is never the only cue. The theme switch recolours them.

  | Outlet | Light | Dark |
  |---|---|---|
  | HALL | `#416B25` | `#4AB074` |
  | BALKON | `#CC7200` | `#C28E24` |
  | VIP | `#06658E` | `#3EA3D7` |
  | OTHER | `#80857E` | `#7A7F78` |

* Nothing else changed: layout, other charts, filters, permissions and responsive behaviour.
  `npm run build`: CSS 148.26 kB (+0.36 kB, the compact toggle), JS 64.36 kB (unchanged).

**Visual acceptance check**: 162 views. It covered 3 pages, widths 320, 390, 768, 1440 and 2560, and
light and dark. Each mobile layout was checked below 768 px and each desktop layout from 768 px up.
For each view the check switched to Revenue and back on the live chart and verified:

* each ranking's order and that every bar with a value is drawn (≥ 1 px);
* the axis follows the metric;
* the pressed state and note;
* each outlet bar's colour against its identity for the current theme;
* the toggle fits in its card;
* no overflow, JavaScript error or duplicate chart;
* the layout applied.

Result: no problems; all charts drawn within 140 ms. Screenshots of both charts in both themes at
every width were reviewed.

### 9.8 Production verification and deployment

Outside operating hours (not 08:30–18:00 WIB), as `gfs_read`, SELECT only:

1. [ ] **7.1 `dateIndex` matches `date`: mismatches = 0. Blocker**: the Dashboard now relies on it for
   every chart, as Sales and Summary Sales do. If not 0, do not deploy. (The copy: 0.)
2. [ ] 7.3 no colliding department or category names.
3. [ ] 7.7 voided payments carry no method. If any do, the Dashboard's Payment chart (like Summary
   Payment) now leaves them out; refresh the affected Dashboard periods in Report Cache.
4. [ ] Before deploying, note for one closed day and one closed month: the four top cards, the
   department, category, payment and outlet values (hover), and the top-10 names.

The first visit of each Dashboard period after the deploy calculates it again (cache version 2, 9.6).
Prefer deploying outside operating hours anyway.

Deploy with `deploy-update.ps1` (code only: no `.env`, migration, cache clear, Docker, Cloudflare,
Graph or scheduler change). Then:

5. [ ] The same day and month show the same values. Top products (Quantity) may differ only where
   items tie on quantity at the 10th place. Revenue shows the 10 items with the highest revenue.
   Outlet colours: HALL green, BALKON amber, VIP blue, OTHER grey, in both themes.
6. [ ] Uncached timings, 1 / 7 / 30 / 90 days, against the targets in 9.3: choose a period not opened
   since the deploy, or use Refresh in Report Cache.
7. [ ] A user with "restrict today report" still gets yesterday before the day is closed.

**Rollback:** redeploy v1.1.2. Nothing changed in Quinos or the app database. v1.1.2 reads only
version-1 Dashboard keys; any still fresh are served, the others are calculated again on first visit.

---

## 10. Dashboard visual hotfix (v1.1.4)

Production acceptance of v1.1.3 reported:
* Top Selling Products blank;
* the Department and Payment doughnuts incomplete;
* an unexpected horizontal scrollbar;
* Sales / Day showing "—" for one day.

Browser console: `Uncaught TypeError: this._fn is not a function` (Chart.js animation `tick`). Figures,
filters, permissions, themes and navigation modes are unchanged.

### 10.1 Root cause: one Chart.js error froze every chart

* The page set `Chart.defaults.animation = { duration: 650, easing: 'easeOutQuart' }`, replacing
  Chart.js's default animation object.
* Chart.js takes the list of animation option names (`type`, `fn`, `from`, `to`, …) from the keys of
  that object, so every animation lost its `type`.
* Numbers still animated, because the interpolator falls back to `typeof from`, which is `'number'`.
  A colour animation found no interpolator (`'string'`) and threw.
* The exception escapes Chart.js's shared animation loop (one `requestAnimationFrame` loop for all
  charts), so the loop stops. Every chart freezes in the frame where it was, and later updates and
  resizes are never drawn.
* v1.1.3 made it happen on every load. The Top Products chart was created empty and then updated
  with its data and colour, which is a colour animation. Before v1.1.3 nothing changed colour while
  loading; a hover (which animates colours) could still have triggered it, but that was not reproduced.
* Reproduced headless with production-like data (emulated prepares) and normal motion. The earlier
  screenshot passes forced reduced motion, which turns Chart.js animation off, and so missed it.

Measured on the v1.1.3 page, after waiting for the animations:

| Chart | Drawn |
|---|---|
| Sales by Department (doughnut) | 28–56° of 360° |
| Payment Breakdown (doughnut) | 17–44° of 360° |
| Outlet Comparison, Daily trend | some bars missing (for example 2 of 3, 6 of 7) |
| Top Selling Products | 1–9 of 10 bars, most a few pixels long (blank in practice) |
| After a navigation change or a window resize to 940 px | canvases kept their old width (1,072 px in boxes of 1,248 / 588 px) |

The horizontal scrollbar follows from the last row:
* A canvas that is not resized stays wider than its card when the content area narrows. A
  vertical scrollbar appearing after load is enough, and the headless browser (overlay scrollbars)
  does not show that case.
* The other v1.1.3 changes (toggle, outlet colours) were not involved: the toggle fits its card at
  every width, and the colours are static.

### 10.2 Changes

`resources/views/dashboard/index.blade.php`, `resources/css/theme.css`, `app/Services/DashboardReport.php`,
`app/Http/Controllers/DashboardController.php`, `config/report_cache.php`:

* **Animation settings** are added to Chart.js's own object
  (`Object.assign(Chart.defaults.animation, {...})`); reduced motion still turns animation off. A test
  guards against replacing the object again.
* **Top Products** is created with its Quantity data; the toggle updates it afterwards.
* **Chart areas** (`.relative` wrappers of a canvas) get `min-width: 0; overflow: hidden`, so a canvas
  can never widen the page, even for the moment before Chart.js resizes it.
* **Sales / Day** (`DashboardReport::salesPerDay`, computed in the controller on each request):
  * Total Sales ÷ the calendar days of the period, both ends included, counted up to today.
  * One day divides by 1: v1.1.3 and earlier showed "—".
  * Today counts as a day although it is still trading; the card then says "Daily avg · today so far".
  * Days after today are not counted, since they cannot have sales yet.
  * No sales gives 0; a period that has not started shows "—" ("Period not started").
* **Hourly Sales** (`DashboardReport::activeHours`, computed in the controller on each request from the
  24 cached hourly rows, so there is no extra query):
  * The chart runs from the first to the last hour with sales (a bill closed in that hour, including
    Rp 0 bills), with empty hours in between kept.
  * Hours are treated as a 24-hour circle: the window starts after the longest run of hours without
    sales. So a late close (sales at 00:00–01:00) appears after 23:00 instead of stretching the chart
    over the whole day, and an early opening simply starts the window earlier.
  * No hour with sales is ever left out; the shown hours add up to Total Sales.
  * With no sales at all, the whole day is shown.
  * Monotone curve: the line never goes above the busiest hour or below zero (the old tension 0.4
    could). The axis starts at 0, amounts read "100 jt" on narrow charts, and the tooltip adds the
    bill count.
* **Top Selling Products leaves out modifiers** (requested during the hotfix):
  * Excluded: items Quinos flags as a modifier (`tbl_items.modifier = 1`), such as toppings,
    "no sugar" or cooking notes, sold with an item rather than on their own.
  * Kept: set-menu components (for example the dishes of "International Buffet Menu 1") are child
    lines but not modifiers.
  * The flag is read in the same item query (one more column, grouped with it). Departments and
    categories still include modifiers, so no total changes.
  * On the copy (past year), modifiers are 101 items and 44,048 lines with Rp 0.5 m of Rp 5.86 bn
    item revenue. They appeared in the Quantity top 10 of every non-empty test period
    ("T.Skip", "~ Spaghetti", "- Ayam Kuning", …).
* **Top Selling Products counts items sold by weight in 250 g packs** (requested during the hotfix):
  * Cheese (Gundaling Cheese, Mozzarela, the Tommes, …) and the Frozen Food cold cuts (Pepperoni,
    Beef Pastrami, Beef Mortadella, Chicken Meat Loaf) have the unit "Gram" in Quinos and a price per
    gram. They are rung up in grams, so 1 kg counted as 1,000 and put them at the top of the
    Quantity ranking.
  * On the copy, every one of their sale lines in the past year is a whole multiple of 250 g.
  * They now count one per pack: grams ÷ 250 (`DashboardReport::GRAMS_PER_PACK`). The item's unit
    (`tbl_items.uom` "Gram" or "gr") is read in the same item query. The chart note says
    "cheese and cold cuts: 1 = 250 g".
  * Revenue, departments and categories are unchanged. A weighed item in the Revenue list shows its
    packs too (for example, Tomme de Andaliman on 1 December: 2 instead of 500).

### 10.3 Verification

**Tests and build.** The full suite gives **495 passed (4,784 assertions)**, against the 490 baseline.
`npm run build` succeeds, with CSS and JS unchanged in size. New tests cover:
* Sales / Day for one day, several days, today and future days;
* the hourly window (early opening, closing after midnight, gaps, a single hour, no sales);
* the page itself;
* the animation-defaults guard;
* modifiers, and weighed items in packs;
* cache version 3.

**Charts, in a headless browser with normal motion, after the animations finished:**
* Pages: one day, 7 days, a year, an empty day, today, and month-to-date.
* Widths 320, 390, 768, 1440, 1920 and 2560 px, light and dark: 72 runs and 600 checks.
* Steps: load, hover, Revenue and Quantity toggle, theme switch; on desktop also the three
  navigation modes and window resizes from 768 to 2560 px.
* Result: no console error, every doughnut 360°, every bar drawn, every canvas inside its card, no
  horizontal overflow, and no animation still running. The longest wait was 1.0 s.
* After the packs change, 320–1440 px in both themes (48 runs, 360 checks) were checked again, with
  the same result.

**Figures, on the local copy, against v1.1.3 in 9 periods:**
* KPIs, departments, categories, payments, outlets, daily and hourly figures are identical, and so
  is the Revenue ranking.
* Only the Quantity top 10 differs: modifiers have left, and cheese and cold cuts now rank by packs.
* Both rankings equal an independent query on `v_order_index` with modifiers left out and weighed
  items ÷ 250: 0 differences (on 1 December, two items tie at rank 10).
* The cross-check against Summary Sales and the recorded bills shows 0 differences in 8 periods.

**Speed** (local copy, medians of 3–5 runs, uncached):

| Period | v1.1.3 | v1.1.4 |
|---|---|---|
| 1 day | 21 ms | 21 ms |
| 30 days | 103 ms | 107 ms |
| 90 days | 249 ms | 260 ms |
| 1 year | 1,742 ms | 1,792 ms |

* Still 6 Quinos queries, and memory is slightly lower.
* The extra item columns cost up to about 3 % on a full year.
* Through the page, uncached times are within 1–4 % of v1.1.3; a cached page is still about 15 ms
  with 0 Quinos queries.
* Emulated prepares (as on production) give the same picture.

### 10.4 Cache

* **Dashboard `calc_version` 2 → 3**, because Top Products changed (modifiers removed, weighed items in packs). This is a
  targeted change, as in 9.6:
  * Dashboard entries get new keys, and each period is calculated again on its first visit.
  * Version-2 entries expire and are pruned as usual; nothing is cleared.
  * Other reports and the cache settings are unchanged.
* **Sales / Day and the hourly window are not cached data.** They are derived on each request from
  the cached Total Sales and the 24 hourly rows, which keep their v1.1.3 shape.

### 10.5 Production checks after deploying

Deploy with `deploy-update.ps1` (code only). Then, in a normal desktop browser and on a phone, with
motion not reduced:

1. [ ] The browser console shows no `this._fn is not a function`.
2. [ ] Both doughnuts are complete circles, and Top Products shows 10 bars in Quantity and in Revenue.
3. [ ] Changing the navigation mode or resizing the window resizes the charts, with no horizontal
   scrollbar.
4. [ ] For one closed day, Sales / Day equals Total Sales; for 1–7 of a past month, it equals Total
   Sales ÷ 7.
5. [ ] Hourly Sales starts at the first and ends at the last trading hour of the day.
6. [ ] Top Products shows no modifiers (names such as "~ …", "- …", "T.Skip").
7. [ ] Cheese and cold cuts in the Quantity view count packs: Total grams ÷ 250 (compare one item
   with the Sales report, which shows grams).

Rollback: redeploy v1.1.3 (cache version 2 keys; any still fresh are served, the others are
calculated again).
