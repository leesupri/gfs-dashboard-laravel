# Phase 6D reliability P8: employee privacy and operational data classification

Status: **implemented for local development (2026-12-25), awaiting review.** Uncommitted. Isolated testing only: no populated-database writes, no collector or integrity runs on the populated database, no migrations, no production access, no Quinos writes, no permission grants, no `.env` change. Phase 7 has not started.

This document is the sanitised audit report. It contains no real employee or customer name. Real names were checked by index only and never printed.

---

## 1. Summary

**The problem (P8 in [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), section 12).** Quinos writes the name of the employee who moved a line into free text. Three places carry it:

- `tbl_sales_lines.arRemark`, on every transfer.
- `tbl_sales_lines.department`, on some partial transfers.
- The structured sender field `tbl_kitchen_order_lines.sentBy`.

Before P8, Kitchen Operations showed these to ordinary users:

- the Order Investigation item list showed the remark;
- the Analytics department filter and the Routing department list showed the department column;
- Order Investigation and the recovery docket showed the sender;
- the sender name was searchable by anyone with Order Investigation.

**What changed.** Everything is presentation-layer. Nothing stored was changed: snapshots, activity events, findings and audit rows are untouched.

- **Shared sanitiser** (`App\Services\Kitchen\Privacy\QuinosText`). It recognises the verified Quinos remark and activity formats as a whole and rebuilds the description from its parts: movement type, table, order type. Unrecognised text is withheld with a generic description. The stored text stays available on the audited raw-evidence page to users with `kitchen.investigation.raw`.
- **Department classification.** A transfer remark in the department column is "Department unavailable". It is never a filter choice, list entry or echo of a URL value, and it stays in every unfiltered total.
- **The sender name.** No longer shown on any ordinary page or docket. Searching by it needs `kitchen.investigation.raw`.
- **The accepted direct-payment pattern** (business clarification on bill 186154). This is an annotation. It is not a resolution and not an exclusion.

**Audit result.** The audit ran on an isolated copy holding the real Quinos texts, with no masking of remarks, departments, sender or activity:

- 10 real employee names were checked, whole-word.
- 773 page renders (348 pages × 3 user types), 10 polling feeds and 38 Excel workbooks were scanned.
- Result: **0 hits**.
- The raw-evidence page still shows the stored text to an authorised user, and each view is audited.

---

## 2. Verified Quinos formats (local copy, 5–24 Dec 2026, names masked)

| Field | Template (name = `<employee>`) | Lines | Rebuilt description |
|---|---|---|---|
| `arRemark` | `TRNS FROM <table> by <employee>` | 400 | Whole bill moved here from table *T* |
| `arRemark` | `TRNS FROM <table>by <employee>` (no space before "by") | 233 | Same |
| `arRemark` | `TRNS FROM  by <employee>`, `TRNS FROM by <employee>` (no table) | 5 | Whole bill moved here from another table (table not recorded) |
| `arRemark` | `Trans from TBL <table>-<ORDER TYPE> by <employee>` (partial transfer, new line; the table may be empty) | 14 | Moved here from table *T* (Dine in) |
| `arRemark` | `Transfer from TBL <table>-<ORDER TYPE>` (modifier of a partial transfer, no name) | 7 | Moved here with its item from table *T* (Dine in) |
| `department` | `Trans from TBL …-DINE IN/TAKE AWAY by <employee>` | 19 | Department unavailable |
| `department` | `Transfer from TBL …` (no name) | 8 | Department unavailable |
| `remark` (sales line) | none: empty on every line | 0 | Shown as recorded (kitchen instruction field) |
| Activity descriptions | Transfer, Transfer item, Join table, Change table, Reprint order, Void before done, Print guest check, Print checker, REPRINT RECEIPT, OPEN : printerMaintenance / itemMaintenance, LOGIN to Back Office, SAVE / UPDATE | 3,000 rows | Shown as recorded when the whole text matches its event type's verified template |
| Activity `SAVE / UPDATE:` | also used by the Back Office for **employee records** | 5 of 119 | Withheld unless the label is a printer or item Kitchen Operations has observed |
| Activity `Void before done 1` (no item) | malformed | 1 | Withheld |

The `arRemark` results over all 659 non-empty values:

- 633 rebuilt with their table;
- 5 with no table;
- 14 partial transfers;
- 7 modifier marks;
- 0 withheld.

All 633 tables were found against the table names the portal has observed. This handles "TRNS FROM VIP Aby `<name>`" (no space) and names that contain "by", such as Bobby, Ruby or Debby.

**Never a broad "by" replacement.**

- A remark is recognised only as a whole, against these templates.
- In an activity text, a free slot (item, table) is checked for a trailing `by <word>` or `oleh <word>` only. Where it has one, the text is still shown when the slot equals a known table or a recorded item name, so "Baby Spinach Salad", "Pizza by the Slice" and "Lobby 2" stay as they are. A department called "Drinks by the Glass" stays a department.

---

## 3. Where the sanitiser applies

| Surface | Before | After |
|---|---|---|
| Order Investigation, sales items | `arRemark` as stored | Rebuilt description. A withheld remark adds a "raw evidence" link for `kitchen.investigation.raw` |
| Order Investigation, kitchen records | "sent by `<employee>`" | Removed. The Quinos employee id stays on the sales line ("emp 7") |
| Order Investigation, print activity, timeline, movements, voids | `description_raw` and parsed item | Sanitised activity text and item. The same data feeds the bill workbook |
| Order Investigation search | Sender-name search for everyone | Employee **id** for everyone. Sender name needs `kitchen.investigation.raw`; otherwise a validation message |
| Recovery Centre: reprint list, attempt form | Parsed reprint item | Sanitised |
| Recovery docket (screen and print) | "Sent by `<employee>`" | Removed |
| Analytics department filter (choices, chips, URL values, embedded JSON) | Every non-empty department value | Genuine departments only. A URL value that is not a department is dropped, never echoed |
| Analytics item filter | `trim(department)` | A remark in the column matches no department filter; unfiltered totals unchanged |
| Kitchen Reports (`ReportContext::departmentOf`) | Raw value | Genuine department or null |
| Routing page (list, filter, item rows) | Every value, including remarks | Genuine departments. An item whose only value was a remark shows "Department unavailable" |
| Exception findings written from now on (`MOVED_BY_TRANSFER`) | Quotes `description_raw` | Quotes the sanitised text. Verified formats are unchanged, so fingerprints and summaries are identical on replay |
| Stored findings, snapshots, audit history | — | **Unchanged** (evidence). None of the 116 stored exceptions or their 347 findings on the 23–24 Dec copy contains an employee name (whole-word check) |

**Not changed, by design:**

- Portal staff attribution: who acknowledged, prepared, collected, served, reported or decided, and every audit and history row. These are authenticated portal actions.
- The raw-evidence page (`kitchen.investigation.raw`, audited as `kitchen_investigation.raw`).

---

## 4. Department classification (Part 2)

**The records.** On the local copy, 27 of 14,329 sales lines have a non-empty `department`, all transfer text:

- 19 with an employee name;
- 8 without a name (modifier marks).

They date from 5–24 Dec: 3 on 5 Dec, 1 on 10 Dec, 1 on 11 Dec, 4 on 14 Dec, 5 on 16 Dec, 2 on 19 Dec, 6 on 20 Dec, 3 on 21 Dec and 2 on 24 Dec.

- 24 of them have no Kitchen Display route (`kds=[]`) and no kitchen record.
- 3 are linked to a kitchen record:
  - 1398587 (Take Away Food);
  - 1409368 (Hot Tea Markisa, 186166);
  - 1409689 (Singkong Goreng, 186201).

**Genuine department evidence: none.**

- No sales line anywhere carries a genuine department (0 of 14,329).
- The portal's category snapshots have no department column.
- Quinos `tbl_categories.department_id` describes the current configuration only, so using it would assign the current department to a historical sale. The requirement forbids that, so it is not used.

Every one of the 27 is therefore **"Department unavailable"**.

**Effect.**

- The records stay in every unfiltered total. Analytics, reports and exports count them exactly as before; the equivalence and reconciliation suites pass unchanged.
- They are never a department choice, chart label, grouping heading or list entry.
- A department filter excludes them, as it already excluded lines with no department.
- Because no genuine department exists in this data, the Analytics department filter currently offers no choices.

---

## 5. Customer names (pending decision, not changed)

`kitchen_source_orders.customer_name` (364 distinct values on the copy) is shown as `customer` in the Live Monitor and Expo feeds, so staff can call the guest. It is customer data, not employee data, so it is outside P8's scope.

**Decision needed:** keep it on station and Expo screens, or show only the table and order number. The audit copy masked it (511 orders), so the scan covers employee names only.

---

## 6. Accepted direct payment (bill 186154 clarification)

**Business clarification (25 Dec 2026).**

- The cashier may take payment for Gelato without a separate Send Order.
- The original evidence and the finding are kept.
- It is not a printer failure, and Gelato is not excluded.
- The Gelato Bar stays in Observation Only.
- T.Skip is not evidence.

**Implementation** (`App\Services\Kitchen\Exceptions\DirectPaymentPattern`). Read-time only. A finding is annotated **"Consistent with accepted direct payment"** (evidence class *inferred*) only when all four hold:

1. It is `TXN_EXPECTED_NOT_OBSERVED` or `TXN_PROBABLE_NOT_OBSERVED` and names its sales line.
2. The item's category at the time (its routing snapshot) is configured. The setting is `kitchen.exceptions.direct_payment_category_ids`, default `41` (Gelato), and can be emptied in configuration. No `.env` change was made.
3. The bill was observed closed.
4. No kitchen send is recorded on the bill at or after the time the item was keyed.

**What the annotation does not do.**

- It does not change the code, status, evidence or counts.
- It does not resolve or auto-clear anything.
- It uses nothing from T.Skip or any modifier.

**Where it shows.**

- **Exception page:** a section on the finding and on its bill incident, for example "2 of 2 grouped findings match".
- **Missing Kitchen Records report:** a **Context** column, and the card **"Of which: accepted direct payment pattern" (Q6d)**. The card says it is included in "Bills with missing records", not a confirmed printer failure, and still open for investigation.
- **Excel workbook:** the same column and card.

**186154 on the copy.** Both Gelato findings (KEX-93, KEX-94) and the incident KEX-115 match:

- keyed at 12:46:47 and 12:46:49;
- last send on the bill at 11:45:36;
- bill closed;
- the 23–24 Dec Missing Records report shows Q6d = 1.

No other finding on 23–24 Dec matches.

---

## 7. Privacy audit (Part 3)

**Setup.** Harness `render-p8.php` in the scratchpad, on an isolated SQLite copy of the 23–24 Dec state, with every other connection blocked and 0 other-connection queries.

- **Masked on the copy:** portal staff names (legitimate attribution) and customer names (pending decision).
- **Not masked:** the Quinos texts that carry employee names. P8 must suppress those itself.
- **Names checked:** the 10 distinct senders plus every name after "by" in the remarks and departments (10 distinct). Matching is whole-word and case-insensitive. The check covers HTML text, attributes, embedded JSON, feed JSON, workbook cells, sheet titles and document properties.

**Users.**

| User | Permissions |
|---|---|
| Reviewer | Every kitchen permission, including `kitchen.investigation.raw` |
| Investigator without raw | Every kitchen permission except `kitchen.investigation.raw` |
| Station-scoped restricted viewer | MAIN only; analytics, details and export |
| Anonymous | None |

**Surfaces rendered** (348 pages; reviewer and investigator on every page, the station-scoped user on analytics and reports):

- Overview.
- Analytics:
  - 24 Dec;
  - 23–24 Dec;
  - the "earlier" panel;
  - a URL carrying a department remark.
- The reports hub and all 12 reports.
- The Exception Centre (open, all) and all 116 exception pages.
- Incidents.
- Routing:
  - the page;
  - the full list;
  - a URL carrying a department remark;
  - the routing matrix and routing rules.
- Printers and 3 printer pages.
- Stations and 6 station pages.
- Health.
- Live Monitor and its history.
- Expo, Expo coordination, Collection and Runner.
- The Recovery Centre.
- Order Investigation:
  - search by item, employee id and table;
  - all 124 bills whose lines carry a transfer remark or department remark, plus the Christmas bills.
- 60 Order Journey pages.

| Check | Result |
|---|---|
| Page renders | 773: 705 × 200; 68 expected refusals (60 journeys outside the station scope 404, 6 timing reports without the performance permission 403, Expo coordination 403 ×2) |
| Employee-name hits in pages | **0** |
| Polling feeds (Monitor all and per station, Expo, Collection, Runner) | 9 × 200 + TEST-KDS 403 (inactive station); **0** hits |
| Workbooks (12 reports for 23–24 Dec, 25 bill workbooks, 1 station-scoped) | 38 × 200, 0 formulas; **0** hits |
| Anonymous: Overview, a bill, 3 feeds, an export, a raw page | 302 to login, no data, **0** hits |
| Raw page, authorised | 200, stored text shown, **1 audit row per view** |
| Raw page, without the permission | 403, 0 hits |
| Sender-name search without the permission | Refused (validation redirect) |
| "Department unavailable" shown | Routing (page, full list, remark URL) |

**For comparison, the same check before P8** (Christmas validation copy, section 12 of the reliability document): employee names on the Analytics department filter, the Routing page and Order Investigation. Exports were clean then as well.

---

## 8. Accuracy (Part 4): before and after

P8 changes no detection, matching or counting. On isolated copies:

**Incremental collector replay of 24 Dec** (`h.php run new`, seed = live copy, batch default, 17 cycles), compared by key with the accepted run (`r/n-default`):

- identical: 14,329 sales lines, 1,736 bills, 796 orders, 1,437 kitchen lines, 1,700 links, 1,454 work items, 146 relations, 133 groups;
- 115 exceptions: same fingerprints, codes, statuses, titles, details and **every finding summary identical**;
- 97 open.

**23 Dec rematch on top** (`h2.php`): 71 bills, 421 kitchen lines, 418 linked, 3 unlinked, 0 Quinos queries.

Compared with the accepted combined state (`r/g-both`): every code count is equal.

| Code | Count |
|---|---|
| BILL_INCIDENT | 3 |
| EXPECTED | 2 |
| PROBABLE | 8 |
| MOVED_OUT | 6 |
| UNLINKED | 12 |
| LOW_CONFIDENCE | 4 |
| ORPHANED | 2 |
| MOVE_CANDIDATE | 19 |
| VOID_AFTER_SEND | 8 |

The only text differences are not from P8:

- the P1–P7 "(terminal times)" incident wording, which `r/g-both` predates;
- the collector-stale timestamp, which follows the harness clock.

**Independent reconciliation** (`recon.php`, SELECT only on the local Quinos copy). Re-run for both days, the output is **byte-identical** to the accepted output.

| Measure | 23 Dec | 24 Dec | Total |
|---|---|---|---|
| Eligible (assessable) lines | 434 | 496 | **930** |
| Missing kitchen records (lines) | 9 | 4 | **13** |
| of which parent items | 8 | 2 | **10** (12 portions) |
| of which modifiers | 1 (Steak Condiment) | 2 (T.Skip) | **3** |
| Affected bills | 2 (186108, 186094) | 1 (186154) | **3** |
| Rate | 2.07% | 0.81% | 1.40% |

**The 15 original 24 Dec exceptions:** unchanged from the accepted mapping (reliability document, 10.3).

| Original exceptions | Outcome |
|---|---|
| 2 | Orphaned (no bill) |
| 2 | Hot Tea Markisa split |
| 2 | 186154, genuine |
| 1 | Moved from 186168 |
| 6 | Gelato moved from 186190 (signature) |
| 2 | Singkong split |

The only P8 addition is the direct-payment annotation on the two genuine 186154 findings. They stay open and stay counted.

**The 19 (+8) department records:** section 4. All are "Department unavailable" and all stay in totals. The two on 24 Dec (1409368, 1409689) are linked kitchen lines, counted among the 496 assessable lines as before.

**Why the Missing Records export shows 32 rows for 23–24 Dec when 13 lines are missing.** The difference is the counting unit and scope:

- **Unit.** The export lists **findings** (one row per exception, by reference and status). The 13 are **missing kitchen lines** from the independent reconciliation.
- **Scope.** The export includes findings that are not missing records:
  - 19 `TXN_UNLOGGED_MOVE_CANDIDATE` (uncertain, unresolved moves on 8 bills);
  - 2 `TXN_SALES_LINE_ORPHANED` (lines without a bill, not assessable);
  - 1 auto-cleared row: KEX-49, the Steak Condiment, which now follows its parent.
- **What remains.** 8 `PROBABLE` + 2 `EXPECTED` = **10 open missing-record findings = the 10 missing parent lines**. Two of them are group findings, "1 of 2 not observed" (KEX-48 Gundaling Farm Steak, KEX-50 Mushroom Cream Soup). Each counts as one finding and one line, which is why the 10 parent lines are 12 portions.
- **Modifiers.** The 3 missing modifiers have no rows of their own. They follow their parent: "+1 modifier" on the 186108 incident and "+2 modifiers" on the 186154 incident.
- **Not rows.** BILL_INCIDENT parents (3) are grouping rows, not export rows.
- **The sum.** 8 + 2 + 19 + 2 + 1 = 32 rows. 10 parent lines + 3 modifiers = 13 missing lines.

**Terminology.** The same units are used on the dashboards, reports, Exception Centre and Excel:

| Term | Unit |
|---|---|
| Bills with missing records (Q6) | bills |
| Findings | exceptions, one row each |
| Items | sales lines named by a finding |
| Modifiers that follow | not raised separately |
| Uncertain | inferred, never counted as a failure |
| Physical printing | not observable; never reported as printed |

The new card Q6d is a subset of Q6 and is never subtracted from it.

---

## 9. Tests (Part 5)

**New tests.**

- `tests/Unit/Kitchen/QuinosTextTest.php` (4 tests, 393 assertions):
  - every verified remark template;
  - multi-word, upper-case, lower-case and punctuated names, Indonesian names, names containing "by";
  - item and department names containing "by";
  - missing, empty and malformed remarks;
  - unknown formats;
  - every activity type, shown and withheld.
- `tests/Feature/Kitchen/EmployeePrivacyTest.php` (8 tests):
  - stored text unchanged;
  - the investigation page for a restricted and a raw-authorised user;
  - the raw page (authorised and audited, restricted 403, anonymous redirect);
  - sender-name search gated;
  - Analytics department choices, filters and remark URLs;
  - the routing page;
  - the filter drop;
  - direct payment: annotated and still open, the report card and column;
  - direct payment negatives: a later send, an open bill, no configured category.

**Re-runs.**

- **Full suite:** 1,109 tests (1,108 passed, 1 optional skip), 28,189 assertions, 6 min 12 s ([testing.md](testing.md)).
- **Simulators:** `kitchen:simulate verify` 169 checks, 0 failed; analytics simulation 57, 0 failed.
- **Asset build:** `npm run build` OK.
- **Browser screenshots:** 15 (investigation 186166, exception 115, Missing Records, routing, analytics; 1440 px light and dark, 390 px), 0 overflow. A second audit render against the new build gave the same result.
- **On isolated copies:** the collector replay, the 23 Dec rematch, both reconciliations and the export and page privacy audit (sections 7–8).

---

## 10. Limitations

- **Unrecognised future formats** are withheld, not interpreted. A new Quinos template needs a rule and a test before it is shown.
- **Stored finding summaries** written before P8 are evidence and are not rewritten. On the 23–24 Dec copy none contains a name: the quoted texts are verified transfer formats.
- **The raw-evidence page** shows stored text by design (permission plus audit). `kitchen.investigation.raw` must stay a named-person grant.
- **The Quinos employee id** (a number) is still shown on sales lines and is searchable. It is a pseudonymous identifier, not a name.
- **Customer names** on station and Expo screens: decision pending (section 5).
- **The direct-payment pattern** relies on the closed flag and the send times the portal observed. A bill closed while the collector was down is still annotated only if its send history was collected.

---

## 11. Files

| Kind | Files |
|---|---|
| New | `app/Services/Kitchen/Privacy/QuinosText.php`, `app/Services/Kitchen/Exceptions/DirectPaymentPattern.php` |
| Changed | `OrderInvestigation`, `IntegrityChecker` (`MOVED_BY_TRANSFER` summary), `AnalyticsDataset`, `AnalyticsFilter`, `AnalyticsQuery`, `ReportContext`, `KitchenReports` (Missing Records), `RoutingDiagnostics`, `RecoveryDocument`, `InvestigationController`, `RoutingController`, `ExceptionController`, `KitchenServiceProvider` (scoped binding), `config/kitchen.php` (`direct_payment_category_ids`) |
| Views | `investigation/show`, `investigation/index`, `routing/index`, `recovery/document`, `recovery/show`, `recovery/attempt`, `exceptions/show` |
| Tests | `tests/Unit/Kitchen/QuinosTextTest.php`, `tests/Feature/Kitchen/EmployeePrivacyTest.php` |
| Scratchpad (not in the repository) | `formats.py`, `p8survey.php`, `render-p8.php`, `render-p8-body.php`, `cmpexc.py`; copies `r/p8s`, `r/p8r`, `r/p8-n`, `r/p8-g` |
