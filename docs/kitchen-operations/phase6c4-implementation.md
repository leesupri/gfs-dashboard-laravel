# Phase 6C.4: Gelato portion routing and Kitchen Operations Excel reporting

Status: **implemented locally (2026-12-24), uncommitted, awaiting review.** Development only. The approved Gelato portion rule is the only change made to the populated local application database. Nothing else was written there: no export ran against it, and no permission was granted. There was no production access and no Quinos write. No collector or integrity check ran on the populated database. No email, scheduled delivery or physical printing. No database reset and no new migration (`2026_12_31_000002` is still pending). No `.env` or infrastructure change, no release version change, no commit. **Phase 6D has not started.**

Contents:

1. Gelato portion routing (Part A)
2. Analytics eligibility correction (Part B)
3. Excel exports of the twelve Kitchen Reports (Parts C–D)
4. Per-bill investigation workbook (Part E)
5. Permissions, security and audit (Part F)
6. Performance (Part G)
7. Verification (Part H)
8. Files
9. Limitations, recommendations and open decisions

---

## 1. Gelato portion routing (Part A)

The approved rule was applied once, through the portal's own services (`RoutingRuleService` draft → preview → apply, then `KitchenSettings::set`), with their audit history. Script: scratch `p6c4/gelato.php`, modelled on the 6C.3 five-station script. It never re-applies: the `p6c4/APPLIED` marker exists.

| Check before applying | Result |
|---|---|
| Database identity | `db_gfs_dashboard`, environment `local`, application connection `mysql` (the 6C.2E identity guard) |
| Printer | #2 `BILL PRINTER`, active |
| Category | #41 `Gelato` |
| Station | #6 `GELATO` Gelato Bar, active, Observation Only |
| Conflicting rules | none: no category-41 rule and no open draft |
| Backup | `storage/app/kitchen-backups/20261224-phase6c4-gelato-portion/`: 44 tables, 27,280 rows, manifest sha1 `5347a626…d5030ac0d6ab`. Verified before the apply |
| Preview on an isolated SQLite copy | 86 lines in the 7-day preview window. 84 move from unassigned to Gelato Bar (preparation). 2 merchandise lines show as unassigned → excluded: the 6C.3 merchandise rule already excludes them, and the preview compares each line with the routing in force at its send time. No other move, no conflict, 0 open exceptions. Unassigned 421 → 335, Expo changes 84. Examples: Gelato Single 120 Gr with T.Skip and the flavour modifiers, which follow their parent |
| Match with the reviewed proposal (6C.2G) | yes: the same 84 portion lines |

**Applied 2026-12-24 19:22:14.** Rule #28: scope category, category 41, printer 2, action station, station 6. Its responsibility is stored as `null`, which the routing service uses for "preparation required"; only `information` is stored explicitly. The reason is recorded. The station's service workflow is now `2` (direct service). It applies to new work only.

| Check after applying | Result |
|---|---|
| Writes | `kitchen_routing_rules` 2, `kitchen_routing_rule_events` 2, `staff_audit_logs` 3, `kitchen_settings` 1, `kitchen_setting_changes` 1; nothing else |
| Backup re-verify | only those five tables differ |
| History tables | unchanged (work items, events, kitchen lines and orders, sales snapshots, assignments) |
| Work items | 964 in total, 0 at Gelato Bar. The 84 historical preparation responsibilities were **not** generated retrospectively |
| Operating mode | Observation Only (unchanged) |
| Rules in force | instruction 1, exclude 1, follow-parent 25, station 1 |
| Quinos queries | 0 |

Preserved: existing work items and historical assignments, the 25 modifier follow-parent rules (T.Skip excluded as reviewed), the instruction rule and the merchandise exclusion. The other management decisions stay open (section 9).

The Gelato Bar station description still reads "the routing of Gelato portions is a pending management decision". It was left unchanged on purpose, because only the rule was approved. Update it in Station settings when this phase is reviewed.

## 2. Analytics eligibility correction (Part B)

Approved rule: historical imports and Observation Only work never enter operational compliance. Volumes and routing figures keep them. Code: `CohortState` (`requirementTimes`, `addFact`, `itemTimes`, `orderOutcome`, and new public helpers `serviceIneligible()`, `actedOn()` and `observedLive()`). Definitions: [analytics-metric-dictionary.md](analytics-metric-dictionary.md), sections 5 and 6.

| Figure | Who is eligible (6C.4) | Excluded as |
|---|---|---|
| T2, Q1 acknowledgement | unchanged from 6C.3: work observed live, not Observation Only | `not_observed_live`, `observation_only` |
| Q2 preparation completion | tracked requirements observed live, or acted on by staff (acknowledgement, start or readiness recorded) | `excluded.not_observed_live` |
| T3–T5 preparation times | unchanged: a sample needs its own portal timestamps | `missing_timestamp`, `corrected` |
| Q3 collection, Q4 serving | fully visible items with a recorded workflow, except Observation Only work and historical items that no one acted on | `excluded.observation_only`, `excluded.not_observed_live` |
| T6–T11 pass and service times | same items as Q3/Q4 | by the same reasons |
| T12 end to end | the item needs a live first observation | `observed_late` (or the reason above) |
| V10 send completion | an ineligible item makes the send *not determinable*, never *outstanding* | — |

Rules that hold throughout:

- A missing timestamp is excluded with its reason, never counted as zero.
- Zero eligible records give a `null` rate, shown as N/A ("Not available"), never 0 % or 100 %.
- The operating mode recorded on the work item decides, not the current station setting.
- A mixed historical/live period merges exactly, because the per-day states add up.
- **Late-observed work that staff did act on stays in every figure.** A first version excluded all non-live work. That broke the planned samples of the analytics scenario (T5, T7 and T9), because portal times recorded live on a late-collected line are live evidence. The rule was narrowed to "no staff action and no service event ever recorded".

Frozen reference: `tests/Support/AnalyticsReference` is unchanged. `tests/Support/AnalyticsEquivalence.php::refinedReference()` restates the 6C.4 rule independently from the raw records (prep: tracked, not live, never acted on; item: fully visible, observed late, no action, no service timeline). It adjusts the reference's Q2–Q4 numerators and denominators exactly and adds the `excluded` maps. The 6C.3 T2/Q1 shift is kept. Three exact-shape assertions in `AnalyticsReconciliationTest` ignore the new `excluded` key.

New `AnalyticsEligibilityTest` (7 tests):

- historical imports leave the denominators and keep their volumes;
- zero eligible gives `null` rates;
- late work that staff acted on is judged and timed;
- Observation Only work is outside compliance;
- the recorded mode decides, not the current setting;
- missing timestamps are excluded;
- a mixed period merges exactly.

## 3. Excel exports of the twelve Kitchen Reports (Parts C–D)

Every report has **Export XLSX** next to Refresh, for a viewer with the export permission and a valid selection. The route is `GET /kitchen/reports/{report}/export` (`kitchen.reports.export`), with the page's own query: period, basis, stations, filters and sort.

The workbook is the report's own view model: `KitchenReports::build()` for the same selection, with every authorised matching row. `ReportRequest::forExport()` gives page 1 with unlimited rows. Nothing is recalculated, so the exported figures are the page's figures. The format is XLSX only, built with PhpSpreadsheet (already a dependency). No CSV.

| Sheet | Content |
|---|---|
| **Summary** | Title, the report's purpose, period (provisional when still running), date basis, day definition, stations, applied filters, ignored filters, generated date and time (Asia/Jakarta), generated by (the viewer's own name), source. Monitoring coverage by stream (with coverage permission). Management summary: every card with its typed value, detail and metric id |
| **Details** | The main table, every row, sorted as on the page |
| One sheet per breakdown | Each non-empty secondary table (by station, day, hour…). Empty breakdowns get no sheet and are listed in Data Quality |
| **Data Quality** | How to read the figures, what is not included with the viewer's permissions, ignored filters, empty breakdowns, evidence rules (N/A, historical and Observation Only, durations, multi-station items, paper never observable) |
| **Definitions** | Terms, then every column of every sheet with its kind of value |

Formatting: `App\Services\Kitchen\Exports\KitchenWorkbook`, with the GFS Portal palette of `App\Helpers\ExcelExport` (the Item Engineering style; its colour constants are now public, with no behaviour change).

- **Layout:**
  - row 1 is a dark heading;
  - row 2 reads "Gundaling Farmstead · GFS Portal · period";
  - green section headings;
  - widths come from the first 300 rows (9–60 characters), long text wraps.
- **Main table:** a frozen header, filter arrows, and the header row repeated on every printed page.
- **Print:** A4, fit to width; landscape for tables, portrait for Summary, Data Quality and Definitions; page numbers in the footer.
- **Types are explicit per column, never guessed:**
  - counts `#,##0`;
  - quantities with their decimals (2.5 portions stays 2.5);
  - rates as fractions in `0.0%`;
  - durations as Excel time in `[h]:mm:ss`, so periods over 24 hours stay correct;
  - date-times and dates as Excel dates (Asia/Jakarta);
  - bill, invoice and order numbers as text;
  - Yes/No.
- **Unavailable values:** N/A (italic, grey) in a number column. Never 0, and never an empty cell that a sum would read as 0.
- **Values only:** no formula anywhere; the writer pre-calculates nothing.

## 4. Per-bill investigation workbook (Part E)

**Export XLSX** on the Order Journey page and on the Order Investigation page of a bill. The route is `GET /kitchen/reports/journey/{bill}/export` (`kitchen.reports.journey.export`), with the journey's optional `stations` scope. The service is `App\Services\Kitchen\Exports\InvestigationWorkbook`. It takes the Order Journey view model (station-scoped). For a whole-kitchen viewer with Order Investigation access, it also takes `OrderInvestigation::build(bill, 1, fullTimeline: true)`.

| Sheet | Source | Shown to |
|---|---|---|
| Investigation Summary | bill, invoice, table, business date, opened, state, sends (live or historical), stations, monitoring coverage, generated, findings by kind of evidence, the meaning of each kind, what is not included | every exporter |
| Bill and Table History | bills involved, tables observed, movements and table changes with their evidence | whole kitchen + `kitchen.investigation.view` |
| Sales Items and Modifiers | every sales line with modifiers and instructions under their item, voids and reasons, moves, evidence. Without investigation access: the items as the kitchen records show them | every exporter |
| Kitchen Records | one row per kitchen item: sale recorded, kitchen record, **paper printed: Not observable**, observed routing, collected, served, workflow | every exporter (stations in scope) |
| Station Routing | one row per item and station: assignment, counted, role, operating mode at the time, status, screen observation, acknowledgement, start, ready, cancellation notice. With investigation access, also the expected routing at send time with its evidence and discrepancies | every exporter (stations in scope) |
| Event Timeline | every event in time order: estimated time, recorded time, clock, order uncertain, evidence, source, times | whole kitchen + `kitchen.investigation.view` |
| Exceptions and Findings | investigation findings with their evidence class and rule; exceptions and incidents (reference, title, kind, severity, status, origin); sales lines with no kitchen record | findings: investigation access; exceptions: `AnalyticsAccess::exceptions()`; unrecorded lines: whole kitchen |
| Recovery and Reprint History | print and reprint requests in Quinos ("a request, not a confirmation that paper was printed"; paper Not observable); portal recovery attempts | requests: whole kitchen; recovery: `kitchen.recovery.view` |

Each row names its kind of evidence: **recorded fact**, **inferred finding**, **uncertain finding**, **outside monitoring coverage** or **unavailable evidence**. Source references (`tbl_sales_lines #…`, `kitchen_line_links #…`) and their source and observation times are included.

What is left out, by design:

- **Staff names.** Staff appear as "staff #id". `OrderInvestigation` timeline events now carry a `plain` label without names or Quinos free text, and a `private_note` flag for staff-written exception reasons, which are dropped.
- **Free text and case notes.** Quinos activity descriptions, exception case notes and reasons are not exported.
- **Raw evidence.** No raw snapshot and no raw-evidence link.
- **Customer and payment details.** They are never read.

A sheet the viewer may not see is not built (no hidden sheet), and the Summary lists what was left out.

## 5. Permissions, security and audit (Part F)

New permission **`kitchen.analytics.export`** (`KitchenReports::PERM_EXPORT`). It is listed in Security Settings, granted to nobody, and grants nothing on its own: no report, no station and no detail.

| Export | Needs, all of them, checked on every request |
|---|---|
| A report | `kitchen.analytics.view` + `kitchen.analytics.export` + the report's own permissions (`KitchenReports::blocked`: performance, details, exceptions with the whole kitchen, recovery, coverage) + the station scope (`AnalyticsAccess::scope`) |
| A bill | `kitchen.analytics.view` + `kitchen.analytics.export` + `kitchen.analytics.details` + the station scope. Each sheet then follows its own permission (section 4) |

- **Authorisation.** `ReportExportController` re-authorises from the session's staff member on every request. A station ID, report name or filter typed into the URL is checked again: a station outside the scope gives 403, an unknown report 404, a bill with nothing visible 404. The checks run in the controller rather than in route middleware, so refusals are audited too.
- **Audit.** Existing `staff_audit_logs`:
  - `kitchen_reports.export`: report, period, basis, stations, filters, detail rows, file name, bytes and milliseconds;
  - `kitchen_reports.export_refused`: the reason (missing permission, station outside scope, unknown report, invalid selection, too large).
- **Formula injection.** Every text cell is written as an explicit string. A value starting with `=`, `+`, `-`, `@`, tab or carriage return also gets Excel's quote prefix, so it stays text when edited. Control characters are stripped and cells are capped at 32,767 characters.
- **Rate limit.** `kitchen-export`: 10 exports a minute per staff member (tested: the 11th returns 429).
- **Files.** Written to a private temporary file (`tempnam`), sent with `Cache-Control: no-store, private`, deleted after sending. Nothing is stored or emailed.
- **No credentials or personal data.** No password, PIN, card, credential, customer name or payment detail is read.

## 6. Performance (Part G)

Application database only: 0 Quinos queries and 0 kitchen-table writes in every run. Every row is loaded in bounded queries; queries grow with the number of days (the per-day cohort), not with rows (tested). The 31-day limit is kept.

**Memory.** PHP's own `memory_limit` is never raised; production PHP-FPM uses 128 MB.

- `KitchenWorkbook::cellBudget()` works out how many cells this request can still hold: (limit − memory in use − 32 MB headroom) ÷ 1,600 bytes a cell. The 1,600 bytes come from measuring PhpSpreadsheet 5 with typed, styled report rows: about 700 bytes held by the sheet plus the writer's peak, 1,200–2,700 bytes in all.
- A workbook over the budget, or over the optional ceiling `kitchen.exports.max_cells` (default `null`), is **refused whole before anything is written**. The viewer is sent back to the report with "too large to export in one file … Nothing was exported". No partial file is ever produced.
- Each sheet's rows are released as soon as they are written, and the view model is not kept while the file is written.

**Synthetic benchmark** (SQLite, generated with the 6C.1 generator: 40 days, 300 sends a day, 12,000 sends; one PHP process per request, 128 MB; full HTTP request; times are the first and second run):

| Window | Reports (ms) | Peak MB | Queries | Notes |
|---|---|---|---|---|
| 1 day | 51–463 | ≤ 32.6 | 25–39 | Order Journey 300 rows, 29 KB |
| 7 days | 57–2,061 | ≤ 45.9 | 25–119 | Order Journey 2,100 rows in 2.0 s, 118 KB |
| 30 days | 80–3,556 | ≤ 58.5 | 25–382 | Coordination 1,903 rows 2.7 s, 76 KB. **Order Journey refused (9,000 rows)** |
| 31 days | 82–3,712 | ≤ 58.5 | 25–399 | Coordination 1,959 rows 2.8 s, 78 KB. **Order Journey refused** |
| Bill workbook | 156–280 | 32.5 | 80 | 23 KB |

At about the real busiest observed day (120 sends a day; 23 Dec had 119), the Order Journey exports up to 21 days: 7 days is 840 rows in 0.9 s (37 MB), 14 days 1,680 rows in 1.7 s, 21 days 2,520 rows in 2.4 s (48 MB, 140 KB). 31 days (3,720 rows) is refused at 128 MB. Every other report exports 31 days.

Real data (masked copy of the local database, 23 Dec, one long-running process): reports 50–586 ms, files 14–23 KB. Bill workbooks: 109–797 ms, 23–50 KB (186078 has 12 sends and 40 items: 797 ms).

Results: `storage/app/kitchen-acceptance/phase6c4/evidence/export-bench.jsonl`, `export-bench-120.jsonl`. MariaDB and production MySQL were not measured.

## 7. Verification (Part H)

New **`KitchenReportExportTest`** (16 tests). Every workbook is downloaded through its route, reopened with PhpSpreadsheet and compared with the report service's view model for the same selection:

- **Every report, every row, every type.** All 12 reports: sheet names, headings, the branding line, generated time and generated by. Every column header and every row of every table, including breakdown sheets, with value and cell type: numbers numeric, IDs and text strings, durations ÷ 86,400 in `[h]:mm:ss`, rates in `0.0%`, dates as Excel dates, N/A for null. Every summary card, with filters on every table. All rows, not one page.
- **Bounded loading.** Page 2 of 25 asked, every row exported (8 → 68 rows), and the query count does not grow with rows.
- **No Quinos, no writes.** No Quinos query; the only writes are the audit row and the portal's existing page log.
- **Permissions.** The export permission is needed and grants nothing alone (7 refusals, each audited); report, details, exceptions and timing permissions; unknown report 404; the button appears only where allowed.
- **Station isolation.** A station-restricted viewer gets their stations only. A station typed into the URL gives 403. The bill workbook keeps only that viewer's stations and builds no whole-bill sheets (no hidden sheet).
- **Bill workbook content.** All eight sheets and every evidence class; paper always Not observable; a multi-station item is one kitchen row and two station rows; missing records named; reprint requests are requests; no staff name and no raw-evidence link. Without investigation access, the journey sheets are kept and the omissions are stated.
- **Untrusted and long text.** Formula-like text (`=`, `+`, `-`, `@`, and a `=HYPERLINK` table name) stays text with the quote prefix, and no formula appears anywhere. A long Indonesian description is kept whole and wrapped.
- **Empty and invalid selections.** An empty selection says so, with N/A rather than 0. An invalid selection or one over 31 days exports nothing and is audited.
- **Budget refusal.** A workbook over budget is refused whole; the budget arithmetic is unit-tested and the limit is never changed.
- **Rate limit.** 10 exports a minute per staff member.
- **Quantities and eligibility.** Partial quantities keep their decimals. Historical and Observation Only work are explained, and a multi-station item is one row of customer quantity.

The Kitchen Reports fixture moved to `tests/Support/KitchenReportsFixture.php`, unchanged, so the export tests use exactly the data the reports are reconciled on.

**Samples and acceptance on the real data (masked copy).** Script: scratch `p6c4/samples.php`. It ran on an isolated SQLite copy of the local database after the Gelato rule, with every other connection blocked. Staff, operator and guest names were masked on the copy, and a reviewer, a Main Kitchen viewer and a viewer without export were created there. 21 workbooks are in `storage/app/kitchen-acceptance/phase6c4/samples/`:

- the 12 reports for 23 Dec;
- the Order Journey week (page 2 asked, every row);
- Item Preparation on the business-date basis;
- an Order Journey bill filter;
- the five bills;
- the Main Kitchen viewer's Station Activity.

Results are in `evidence/samples.json`:

- **Clean files.** Every file reopened: 0 formulas and 0 "paper printed" claims; every sheet visible.
- **No names.** The check covered 302 staff, user, operator and guest names collected before masking. 0 staff, user or operator names were found. Four short guest strings occur only inside longer, unrelated words, never as a word or a cell. Customer names are never read.
- **The five bills.** Each gives 8 sheets, every evidence class, and paper Not observable on every kitchen row:

| Bill | Workbook | Evidence rows (recorded / inferred / uncertain / outside coverage / unavailable) |
|---|---|---|
| 186108 | 437 ms, 36 KB | 118 / 44 / 77 / 4 / 9. Three historical sends; probable missing kitchen records named; checker print and reprint requests as requests |
| 186094 | 298 ms, 30 KB | 72 / 25 / 28 / 4 / 20 |
| 186101 | 255 ms, 30 KB | 76 / 21 / 31 / 4 / 13. TEST-KDS Observation Only placement |
| 186078 | 797 ms, 50 KB | 244 / 92 / 157 / 4 / 18. 12 sends |
| 185729 | 109 ms, 23 KB | 15 / 2 / 4 / 7 / 4. Mostly outside coverage |

- **Refusals.** Another station: 403. A timing report without performance: 403. No export permission: 403. Over 31 days: redirect. Each was audited.
- **Main Kitchen viewer and bill 186108.** 404: all the five bills' work is unassigned or on the inactive test station, so nothing is at Main Kitchen (correct).
- **Isolation.** 0 queries on any other connection.

Read-only checks on the local database afterwards:

- 0 export audit rows;
- 0 grants of `kitchen.analytics.export`;
- 964 work items, 0 at Gelato Bar;
- `2026_12_31_000002` still pending.

**Suite and builds:**

| Check | Result |
|---|---|
| Full suite | **1,061 tests: 1,060 passed, 1 optional skip; 26,347 assertions; 342 s** (baseline 1,038 + 7 eligibility + 16 export) |
| Simulator `kitchen:simulate verify` | **169 checks, 0 failed** |
| Simulator analytics profile | **57 checks, 0 failed** |
| `npm run build` | built (no new CSS classes: the button reuses existing ones) |
| Browser regression | 10 pages (four reports, two journeys, one investigation, a station-restricted report, two pages without the export permission) at 390, 768, 1440, 1920 and 2560 px, light and dark: **100 screenshots, 0 page or content overflow**. Buttons on the eight permitted pages, none on the two without. `storage/app/kitchen-acceptance/phase6c4/screenshots/` |

## 8. Files

| File | Change |
|---|---|
| `app/Services/Kitchen/Analytics/CohortState.php` | Part B eligibility rule |
| `app/Services/Kitchen/Exports/KitchenWorkbook.php` | new: typed, styled, budgeted workbook writer |
| `app/Services/Kitchen/Exports/ReportWorkbook.php` | new: a Kitchen Report as a workbook |
| `app/Services/Kitchen/Exports/InvestigationWorkbook.php` | new: the per-bill workbook |
| `app/Services/Kitchen/Exports/WorkbookTooLarge.php` | new |
| `app/Http/Controllers/Kitchen/ReportExportController.php` | new: authorisation, audit, download |
| `app/Services/Kitchen/Investigation/OrderInvestigation.php` | `build(…, fullTimeline)`; timeline `plain` labels and `private_note` |
| `app/Services/Kitchen/Reports/ReportRequest.php` | `forExport()` |
| `app/Services/Kitchen/Reports/KitchenReports.php` | `PERM_EXPORT` |
| `app/Http/Controllers/Kitchen/ReportController.php`, `InvestigationController.php` | `canExport` / `can.export` for the buttons |
| `app/Http/Controllers/SecuritySettingController.php` | label for `kitchen.analytics.export` |
| `app/Helpers/ExcelExport.php` | palette constants public (no behaviour change) |
| `app/Providers/KitchenServiceProvider.php` | `kitchen-export` rate limiter |
| `config/kitchen.php` | `exports.max_cells` (default `null`) |
| `routes/web.php` | two export routes |
| `resources/views/kitchen/reports/show.blade.php`, `journey.blade.php`, `investigation/show.blade.php` | Export XLSX buttons |
| `tests/Feature/Kitchen/KitchenReportExportTest.php`, `AnalyticsEligibilityTest.php`, `tests/Support/KitchenReportsFixture.php` | new |
| `tests/Feature/Kitchen/KitchenReportsTest.php`, `AnalyticsReconciliationTest.php`, `tests/Support/AnalyticsEquivalence.php` | fixture moved; `excluded` keys; refined reference |

## 9. Limitations, recommendations and open decisions

1. **Order Journey over about three weeks at 128 MB.** The export is refused cleanly when it would not fit, and nothing partial is sent. At about 120 sends a day the limit is about 21 days; at 300 sends a day, 7 days fits and 30 days does not. Options, for decision:
   - **(a)** Raise the memory for the export request only, as the existing Item Engineering exports already do (`ExcelExport` raises to 1024 MB). For example 256 MB, which covers 31 days at 120 sends a day. This needs approval, because Phase 6C.4 forbids raising memory limits.
   - **(b)** *Recommended for production:* **background generation.** A queued job writes the workbook to private storage and notifies the requester; the download is audited, the file has a short expiry, and the same authorisation applies at download time. This removes the request-time limit and the 10-per-minute counter becomes a queue. Recommendation only: not built.
   - **(c)** A streaming XLSX writer, which keeps memory constant. It is a larger change to the Excel infrastructure.
2. **Times.** Export times grow with the number of days (2–3.7 s at 30–31 days on SQLite, synthetic 300 a day). MariaDB and production MySQL were not measured.
3. **Station-restricted bill workbooks** were verified on synthetic data only: no real bill has work at an active assigned station locally.
4. **Gelato Bar station description** is outdated (section 1); it was not changed without approval.
5. **Still open:** every management decision listed in 6C.3 (72 pending, other than the approved Gelato portion rule); granting `kitchen.analytics.export` and `kitchen.analytics.details` to real staff; the pending analytics index migration `2026_12_31_000002`.
