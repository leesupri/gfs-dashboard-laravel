# Sales and Summary Sales performance (v1.1.2)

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
