# 17. Investigation Summary acceptance (Phase 6E.2: RM-07, Gelato direct payment, Find bill)

**What this covers:** Parts C to F of the Phase 6E.2 brief:

- the summary at the top of the bill investigation page;
- the Gelato direct-payment annotation;
- the "Find bill" box;
- the reconciliation of six bills on the isolated masked copy.

The performance figures (Part L) for these pages are in §7.

- **Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, HEAD `124e9d5`. Every change is uncommitted.
- **Data:** synthetic test fixtures, plus an isolated, masked SQLite copy of the local Kitchen tables (`render-6e*.php`, `bench-6e2.php`). Every other connection was pointed at an empty file. No MariaDB, Quinos or production access.

## 1. What changed on the bill page

| Before (6E.1) | After (6E.2) |
|---|---|
| The page opened with a row of coverage chips, then eleven sections. The conclusion had to be assembled from Findings, near the end of the page. | The first section is **Investigation summary**: one headline in one of four states, a one-line reason, then only the facts that apply to this bill. Each fact links to its section. |
| Each routing row repeated the full paper-evidence block. | A one-line note per row: "Paper ticket: not observable." The page states the limit once in the summary ("Paper printing: not observable. Quinos does not record printing results"). |
| The evidence line split its source and its observed time into two spans, repeated on every row. | One span: `· source X · observed Y`, using the shared `.k-ev` and `.k-badge` component classes. |
| The direct-payment context existed only in the Exception Centre detail. | The same annotation appears on the summary, the affected items, the affected findings, the incident list and the Exception Centre rows (§3). |

**Files:**

- `app/Services/Kitchen/Investigation/InvestigationSummary.php` (new): a read-only presenter over what `OrderInvestigation::build()` already returns.
- `resources/views/kitchen/investigation/_summary.blade.php` (new).
- `OrderInvestigation.php`: each finding now carries metadata only (`kind`, `line_id`), and the output includes the collector's last success (`freshness`). No rule or classification changed.
- `ExceptionRecorder.php`: the two counting rules used by the bill incident (`missingLines`, `routedModifiers`) became public static helpers. The incident uses them exactly as before. The summary calls the same two functions, so the counts cannot drift apart. A test pins this (`test_the_summary_counts_missing_lines_exactly_as_the_bill_incident_does`).

## 2. The four states and how one is chosen

The summary never subtracts kitchen lines from sales lines. Missing counts come from the **stored exceptions** for the bill, which already handle parents and modifiers, split quantities, partial voids, duplicates, moved and merged bills, multi-station routing and historical imports. The page's own line view is used only when no exception has been stored yet (before the integrity check has run).

The checks run in this order; the first that applies sets the state, which is the headline. A one-line reason follows it.

| # | Condition | State (the headline) | Reason line, example |
|---|---|---|---|
| 1 | The bill was never observed by the collector | **Not assessable** | "The collector never observed this bill, so its kitchen records cannot be assessed." |
| 2 | Any open reason: missing records not explained by direct payment, possible movements, unlinked or ambiguous kitchen records, an active duplicate, any other open non-informational finding | **Investigation required** | "7 probable missing kitchen records (6 items, 1 modifier)." |
| 3 | Every open missing record is explained by the accepted direct-payment pattern | **Consistent with accepted operational practice** | "2 items (+2 modifiers) without a kitchen record are consistent with accepted direct payment (category 41 · Gelato)." |
| 4 | Lines that cannot be assessed (outside coverage, historical import, unknown routing, inside the grace period), or a monitoring gap or partial coverage with no line assessed | **Not assessable** | "Nothing is open, but not every record can be assessed: …" followed by the reasons that apply |
| 5 | None of the above | **No issue detected** | "Every item line routed to a Kitchen Display has a kitchen record." Always followed by "Paper printing is not observable." |

**Wording rules held by tests:**

- A missing kitchen record is never called a printer failure. Where records are missing, the reason line says "A missing kitchen record is not a confirmed printer failure."
- A print request is "Requested only. Whether paper printed is not observable."
- An unknown recovery outcome says so.
- Absence of evidence is never "No issue detected": an interrupted or empty assessment is "Not assessable".
- No fact uses an em dash.

**Facts shown, only when they apply:** bill and invoice, business date (or "not recorded"), original and current table, linked bills, sales items and effective quantity, kitchen sends and records, expected / probable / possible missing records, possible bill movements, unlinked records, active duplicates, lines not assessable, cancelled quantities, print requests, recovery activity, monitoring coverage with span and collector freshness ("(not current)" past the lag), operational context (late catch-up, closed earlier findings), and paper printing.

## 3. Gelato direct payment (Part D)

- **Source:** the existing `DirectPaymentPattern::assess()`. No new rule; nothing inferred from a modifier named "T.Skip"; the category list is unchanged (`kitchen.exceptions.direct_payment_category_ids` = 41, Gelato).
- **Wording:** exactly "Consistent with accepted direct payment", with the pattern's existing hint as the tooltip.
- **Where it shows:**
  - the summary (state 3 when it explains every open missing record);
  - the item rows of the matched lines;
  - the matched findings (expected and probable missing);
  - the incident list, including "N grouped finding(s) match; they stay open" on a bill incident;
  - the Exception Centre rows, with "N of M grouped findings" where a group is only partly matched (one query and one `assess()` call per page).
- **What it never does:** close, resolve, hide or exclude a finding; change Q6d, analytics, evidence classes or reconciliation. The tests assert the finding is still `open` after the page renders.

## 4. Find bill (Part E)

A "Find a bill" box on the Operations Overview and the Exception Centre, shown only to accounts with `kitchen.investigation.view`. It submits to `GET /kitchen/investigation/find?bill=…` (`throttle:60,1`). The existing Order Investigation search is unchanged.

| Input | Result |
|---|---|
| Exact bill number with a local snapshot, exact invoice, or exact kitchen order number, one match | Redirects straight to the bill page: **one submission** |
| One number that matches two bills (for example, one bill's number is another bill's order number) | A choice: "“301” matches 2 bills. Choose one.", each with "matched as bill number / order number". Never a guess. |
| Partial number, unknown number, or a bill the collector never observed | The same answer: "No bill found for “…”", with a link to the full search. Nothing reveals whether the record exists. |
| Exception reference (`KEX-…`, `KIN-…`) | Only for accounts that can view exceptions; for others, the same "No bill found" answer. |
| Text, or an empty box | Refused with "Enter a bill, invoice or order number, or an exception reference." The message is `role="alert"`, the field has `aria-invalid`, and focus returns to it. |
| Account without `kitchen.investigation.view` | 403; the box is not rendered. |

Searches use only the local snapshot tables. **No Quinos connection** is opened.

## 5. Reconciliation on the isolated masked copy (Part F)

Rendered through the real controller on the masked copy (`render-6e.php`, `bench-6e2.php`). The bill numbers appear only in tests and this document, never in production logic.

| Bill | Required | Summary state and headline | Result |
|---|---|---|---|
| 186108 | 7 probable missing (6 parents, 1 modifier); 1 incident; reprint shown as requested only | **Investigation required.** "7 probable missing kitchen records (6 items, 1 modifier)." Print requests: "Kitchen order reprint requested ×2 … Requested only." 1 AutoCleared finding listed as context | Pass |
| 186094 | 2 probable missing; 1 incident | **Investigation required.** "2 probable missing kitchen records." | Pass |
| 186101 | No false positive, no short-group finding | **No issue detected.** "Every item line routed to a Kitchen Display has a kitchen record (monitoring was not continuous over the bill, but every line was assessed)." | Pass |
| 186078 | 2 possible movements; no false missing conclusion | **Investigation required.** "2 possible bill movements for a supervisor to decide. Not counted as missing kitchen records." | Pass |
| 185729 | No unsupported duplicate conclusion; unresolved unlinked records kept | **Investigation required.** "2 kitchen records not linked to a sales line." The cleared duplicate appears only as "1 earlier finding no longer open (1 AutoCleared)". | Pass |
| 186154 | 2 Gelato items and their 2 T.Skip modifiers; direct-payment context; findings stay open and counted; no printer-failure claim | **Consistent with accepted operational practice.** "2 items (+2 modifiers) … consistent with accepted direct payment (category 41 · Gelato). Not a confirmed printer or technical failure; the findings stay open and counted." Expected, not observed: 4 kitchen records (2 items, 2 modifiers) | Pass |

## 6. Synthetic tests

`tests/Feature/Kitchen/InvestigationSummaryTest.php` (22 tests) builds each scenario with fixtures and checks the state, the headline and the facts. `InvestigationSummaryPageTest.php` (13 tests) renders the pages through HTTP.

| Brief scenario | Test |
|---|---|
| The six reconciled bills | one test per bill, plus `the_summary_counts_missing_lines_exactly_as_the_bill_incident_does` |
| No kitchen records | `no_kitchen_records_before_the_integrity_check_ran_counts_the_pages_own_findings` |
| No eligible items | `no_eligible_items_is_no_issue` |
| Fully cancelled bill | `a_fully_cancelled_bill_is_no_issue_and_shows_the_cancelled_quantity` |
| Historical import | `a_historical_import_is_not_assessable` |
| Interrupted monitoring | `interrupted_monitoring_is_not_assessable_and_never_no_issue`, `a_monitoring_gap_with_nothing_assessed_is_not_assessable` |
| Multiple stations | `multiple_stations_count_each_kitchen_record_once` |
| Multiple reprints | `multiple_reprints_are_requests_only` |
| Unknown recovery outcome | `an_unknown_recovery_outcome_says_so` |
| Restricted visibility | `a_viewer_without_exception_access_sees_the_summary_but_no_exception_links`, `a_station_restricted_monitor_account_reaches_neither_the_summary_nor_find_bill` |
| Missing business date | `a_missing_business_date_is_shown_as_not_recorded` |
| Also | stored findings over the page's line view; grace period; bill never observed; stale collector; informational findings; only relevant facts and no em dash; direct payment in every place; T.Skip never the evidence; every Find bill case in §4; header and tab title |

## 7. Performance and the route to the conclusion (Part L)

**Server side.** `bench-6e2.php` renders each bill page through the real controller on the isolated masked copy (SQLite, PHP 8.5, local PC). It reports the median of repeated requests. Before = HEAD `124e9d5`; after = this phase. Both runs used the same seed and had no other load.

| Bill | Time (ms) | Queries | Peak memory (MB) | HTML (bytes) | Gzip (bytes) | DOM elements |
|---|---|---|---|---|---|---|
| 186108 | 352 → 349 | 72 → 77 | 10.23 → 10.75 | 532,989 → 460,906 | 28,673 → 28,166 | 4,831 → 4,427 |
| 186094 | 235 → 228 | 64 → 69 | 2.26 → 2.27 | 346,473 → 305,237 | 23,918 → 23,905 | 3,130 → 2,914 |
| 186101 | 206 → 204 | 66 → 66 | 2.10 → 1.99 | 340,350 → 300,291 | 24,026 → 23,974 | 3,077 → 2,876 |
| 186078 | 719 → 694 | 63 → 63 | 5.83 → 5.23 | 1,000,880 → 850,267 | 38,373 → 36,652 | 9,098 → 8,238 |
| 185729 | 61 → 60 | 50 → 50 | 1.35 → 1.35 | 113,677 → 110,879 | 16,364 → 16,867 | 972 → 981 |
| 186154 | 280 → 275 | 67 → 72 | 8.98 → 8.98 | 356,934 → 315,848 | 23,881 → 24,215 | 3,282 → 3,053 |

- **Time:** unchanged within noise (−1 % to −3 %).
- **Queries:** +5 on the three bills with open missing-record findings (186108, 186094, 186154). The summary runs the existing `DirectPaymentPattern::assess` on those findings. The other three bills have none, and their counts are unchanged. The cost is a fixed number of queries per bill, not per line.
- **HTML:** 12–15 % smaller on the larger bills, mainly because the repeated evidence and badge markup now uses the `k-ev` and `k-badge` component classes. Gzip size changes by −4 % to +3 %.
- **No other database connection** was opened in either run (`other_connections: []`).

**Browser side** (headless Edge, 1440 × 900 and 390 × 844, the same rendered pages; one sample each, so indicative only): layout 4–55 ms before and 6–35 ms after; style recalculation 2–14 ms and 4–12 ms. No meaningful difference.

**Where the conclusion is.**

| | Before | After |
|---|---|---|
| A stated conclusion on the page | None. The reader had to read the Findings section and judge for themselves. | The summary is the first section: its state and headline start 209 px from the top on a 1440 × 900 screen and 271 px on a 390 × 844 phone. That is inside the first screen for all six bills, with no scrolling. |
| The Findings section | 3.3–53 screen heights below the first section on desktop, 4.8–98 on a phone (185729 the shortest, 186078 the longest) | Unchanged. It sits 0.6–3 screens lower because the summary is above it. The summary links to it. |

Measured from the rendered pages: the summary position by its offset from the top of the viewport (confirmed in the screenshots), and the Findings distance as the layout distance from the first section.

**Actions to reach the conclusion.**

| Route | Before | After |
|---|---|---|
| From Operations Overview or the Exception Centre, with a bill number | Open Order Investigation, type the number, search, open the result: 3 actions and 3 page loads | Type the number in "Find a bill" and submit: 1 action, straight to the bill page (exact single match) |
| On the bill page | Scroll 3–98 screens, or use the "Findings" chip, then count and weigh the findings | None: the state and headline are visible on load |

## 8. Limitations

- The summary describes what the local snapshots show. It cannot see paper, and it does not decide a finding: deciding stays in the Exception Centre workflow.
- The states depend on the integrity check having run. Before it runs, the page's own findings are used and the summary says so through its facts.
- The reconciliation used the masked local copy as of 24 December. It is not production data.
- Screen-reader output was not tested with a real screen reader; the markup (`aria-labelledby`, heading order, linked labels) was checked in tests and the probe.
