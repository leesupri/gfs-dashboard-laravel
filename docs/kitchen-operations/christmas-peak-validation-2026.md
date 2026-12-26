# Christmas peak real-data validation 2026

Status: **validation complete (2026-12-25), local development only, uncommitted.** Findings P1–P7 were approved and are implemented in the Phase 6D reliability acceptance work, re-validated on isolated copies: [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md). The sections below describe the state **before** those fixes; corrections to this document are marked *Correction (6D reliability)*.

The 25 December data, which this document marks as not yet in the backup, are validated in [christmas-day-peak-validation-2026-12-25.md](christmas-day-peak-validation-2026-12-25.md) (Phase 6E.4A). The reliability fixes that followed it, and a 23 to 25 Dec regression with the same results, are in [phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md) (Phase 6E.4B).

What was and was not done:

- **Data.** A newer Quinos backup was imported by the user into the local `db_gundaling` on 24 Dec 2026 (data files written 21:08–21:14 WIB). Quinos was read only: a read-only session, and a statement filter that refused anything but SELECT, SHOW and SET. No staff, customer or credential column was selected.
- **Application database.** The populated local application database was read only. No collector run, integrity check, export, migration, permission change or reset ran against it.
- **Where things ran.** Every collector run, integrity check, page render and export ran on isolated SQLite copies in the session scratchpad, with a controlled clock and every other connection blocked. Load simulations ran on the simulator's own synthetic database. Accounts and stations were added to it; it was not wiped.
- **Not done.** No production connection, printer change, physical printing, new dependency, `.env` change, commit or Phase 7 work.

The management workbook is `storage/app/kitchen-acceptance/christmas-2026/christmas-peak-validation-2026.xlsx` (14 sheets, GFS Portal style, staff names masked). The investigation workbooks the portal produced are in the same folder.

Contents:

1. Summary
2. Import safety and verification (Part 1)
3. Day comparison (Part 2)
4. Station workload (Part 3)
5. Missing-ticket forensics (Part 4)
6. Actual peaks and simulation (Part 5)
7. Incremental collector validation (Part 6)
8. Phase 6D improvements on the Christmas data (Part 7)
9. Findings for review (P1–P7)
10. Recommendations (Part 9)
11. Files

---

## 1. Summary

| | Result |
|---|---|
| Import | Safe. The previous ID ranges are unchanged: their fingerprints are identical. All 13,625 stored sales-line IDs, 641 orders, 948 kitchen lines, 1,657 bills and 2,842 activity rows still exist. New rows are contiguous (0 gaps), and none predates the previous import end |
| 25 December | **Not in the backup.** The last records are from 24 Dec 19:13:51. Every 25 December figure is N/A, not zero |
| 24 December | Complete: all 78 business-date bills are closed, and the day was closed in Quinos at 19:18:10 |
| Workload | Compared with 23 Dec, 24 Dec had 30% more sends (155) and 16% more kitchen lines (489). Peaks: 3 sends in the busiest minute, 14 in 15 minutes and 35 in an hour. That is about one sixth of the Phase 6D synthetic arrival rate |
| Missing kitchen records | One new incident: **bill 186154**, with 2 gelato portions and 2 T.Skip modifiers, no kitchen send, paid 35 s later. The missing-record rate is 0.8% of assessable lines (2.1% on 23 Dec) |
| Portal integrity check (isolated copy) | It raised 15 "expected but not observed" exceptions for 24 Dec. **Only 2 are genuine.** The other 13, and most related warnings, come from transfer and merge patterns the portal does not yet interpret (P1–P6). *After the 6D reliability fixes: the 2 genuine ones remain, under one bill incident; the 13 are linked or reclassified individually ([phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), 10.3)* |
| Collector | A full-day catch-up took **one cycle of 4.9 s** (47 MB). Results were the same under quarter batches, a failure, a restart, repeated cycles and a late change. 0 duplicates; evidence preserved |
| Terminal clocks | order2, order3 and order4 run 3, 9.5 and 12 minutes behind the cashier terminal. Both days agree |
| Phase 7 | **Not yet.** Shadow monitoring is technically feasible, but P1–P6 must be fixed first, or staff will see false alarms. The outstanding MariaDB benchmarks are also still open |

## 2. Import safety and verification (Part 1)

**Server identity.** `db_gundaling` is on the local MariaDB 10.5.6 (loopback). The server clock read 25 Dec 00:17 while PHP read 24 Dec 23:17 WIB, which is the known +1 h MariaDB offset.

**Previous ranges.** I recomputed the 6C.2E fingerprint (count, XOR and sum of a CRC over each row's content), limited to the previous maximum ID. It is identical for kitchen orders (641), kitchen lines (948), sales lines (≤ 1409106), sales (≤ 186139), activity (≤ 1095008) and categories. Higher maximum IDs were not taken as proof on their own.

**New rows:**

| Table | IDs | Rows | Gaps | First time |
|---|---|---|---|---|
| Kitchen orders | 642–796 | 155 | 0 | 24 Dec 09:44:55 |
| Kitchen lines | 949–1437 | 489 | 0 | 24 Dec 09:44:55 |
| Sales lines | 1409107–1409891 | 785 | 0 | 24 Dec 09:44 |
| Sales | 186140–186218 | 79 | 0 | 24 Dec 09:43:59 |
| Activity | 1095009–1095478 | 470 | 0 | 23 Dec 21:43 (Back Office saves after close) |

No new line or send was added to an old bill.

**Consistency.** There are 0 kitchen lines without an order, 0 orders without lines and 0 orders without a bill. Some patterns are normal for this Quinos:

| Pattern | New range | Earlier range |
|---|---|---|
| Sales lines without a bill | 8 | 182 |
| Empty bills | 7 | 42 |
| Closed bills without an invoice | 9 | 5 |

**Configuration changed between imports.** All changes were made in Back Office on DESKTOP-5II0SE4:

- **23 Dec 21:44:05.** Printer #17 "asian printer" had Kitchen Display, expo and order number switched off.
- **23 Dec 23:11.** Take Away Food (#2796) and Take Away Soup (#2795) lost their #17/#16 printer slots.
- **24 Dec.** No Back Office saves.

**Collector watermarks.** The collector watermarks are 641 / 948 / 1409104 / 1095008, which are exactly the previous boundaries. The last local run was #39 at 24 Dec 12:20:47.

**Business date and send date.** `tbl_sales.date` is the time the Quinos day was opened. Bill 186142 was created on 24 Dec at 10:09, and it carries business date 23 Dec: it was closed at 10:13, before the 24 Dec day was opened at 11:21:41. It is a zero-value temporary bill from a merge.

## 3. Day comparison (Part 2)

Times are Asia/Jakarta. The full table is in the *Daily Comparison* sheet.

| | 23 Dec | 24 Dec | 25 Dec |
|---|---|---|---|
| Bills created / transactions | 72 / 66 | 79 / 70 | N/A |
| Sales (IDR) | 24,469,000 | 26,495,000 | N/A |
| Guests | 151 | 179 | N/A |
| Sales lines / item lines | 659 / 590 | 785 / 704 | N/A |
| Main / child lines | 385 / 205 | 427 / 277 | N/A |
| Unique preparation items | 133 | 142 | N/A |
| Kitchen sends / lines | 119 / 421 | 155 / 489 | N/A |
| Modifier entries in kitchen text | 201 | 270 | N/A |
| Instructions (remarks) | 0 | 0 | N/A |
| Void-before-done | 12 | 31 | N/A |
| Additional sends | 53 | 77 | N/A |
| Logged transfers / table changes | 7 / 8 | 29 (+4 "Transfer item", 1 "Join table") / 14 | N/A |
| Unlogged merges (merge signature) | 1 bill | 6 bills, 34 lines | N/A |
| Reprints | 2 order reprints (186108) | 1 receipt reprint | N/A |
| Printer routes / multi-printer sends | 8 / 57 | 7 / 60 | N/A |
| Terminals | 4 | 4 | N/A |

There is no 25 December data, so no equivalent-time comparison is possible.

**Seasonal context from sales lines.** These figures come from sales lines; kitchen records exist only from 22 Dec 23:03.

| Day | Bills | Main lines | Busiest hour (main lines) |
|---|---|---|---|
| 20 Dec 2026 | 136 | 639 | 171 |
| 25 Dec 2025 | 140 | 656 | 117 |
| 26 Dec 2025 | 135 | 872 | 223 |

The real holiday peak is therefore expected to be about **2.2× the 24 Dec hour peak** (102 main lines). This is an estimate.

## 4. Station workload (Part 3)

Raw Quinos routing is kept separate from portal stations. The portal stations were created on 24 Dec at 17:38:52–54 and Gelato rule #28 at 19:22:18. **Neither was applied to earlier sends.**

| Printer (portal station from 24 Dec evening) | 23 Dec sends / lines | 24 Dec sends / lines | 24 Dec first–last | Peak sends 5 / 15 / 60 min (24 Dec) |
|---|---|---|---|---|
| #1 KITCHEN PRINTER (Main Kitchen) | 63 / 158 | 82 / 170 | 09:44–18:22 | 6 / 9 / 18 |
| #5 BAR PRINTER (Beverage Bar) | 58 / 147 | 72 / 157 | 09:44–18:40 | 5 / 9 / 18 |
| #2 BILL PRINTER (Gelato, via rule #28 only) | 26 / 86 | 36 / 128 | 10:12–18:18 | 3 / 5 / 10 |
| #12 PIZZA PRINTER (Pizza) | 26 / 30 | 30 / 36 | 09:56–18:40 | 3 / 4 / 7 |
| #14 cake printer (Cake & Dessert) | 10 / 13 | 15 / 18 | 09:56–17:49 | 2 / 2 / 4 |
| #17 asian printer (legacy, no station) | 16 / 16 | 0 | route ended 23 Dec 21:44 | — |
| #16 Western printer (legacy) | 0 | 0 | inactive, not a KDS printer | — |

**Multi-station work.**
- On 24 Dec, 17 of 18 cake lines also print on KITCHEN PRINTER.
- On 23 Dec, all 16 #17 lines were Take Away Food extras also printing on #1.
- 60 of 155 sends on 24 Dec went to more than one printer.

**Gelato rule #28.** The rule puts category Gelato (41) on printer #2 into Gelato Bar. It is valid from 24 Dec 19:22:18, after the last 24 Dec send (18:40:25), so **0 sends were affected**, as designed. Printer #2 also carries other items that the rule does not cover. They would reach the unassigned queue; none was sent on 23 or 24 Dec:
- Snack (cookies, grissini);
- Frozen Food;
- Buffet Menu B;
- Take Away Gelato Cup.

## 5. Missing-ticket forensics (Part 4)

**Method.** An independent reconciliation, written for this validation, pairs every item line with kitchen records. It works through same and origin bills, cross-clock windows, split quantities, remark and void sends, possible unlogged moves and merge signatures. It applies the configuration history in force at send time: #17 was a KDS printer before 21:44:05 on 23 Dec, items 2795/2796 kept their old slots before 23:11, and items saved the same day are graded uncertain.

**Failure rate.** The denominator is assessable, eligible lines: lines with an expected KDS printer, excluding voided lines and lines without a bill.

| Day | Lines without a kitchen record | Rate |
|---|---|---|
| 23 Dec | 9 of 434 | 2.1% |
| 24 Dec | 4 of 496 | 0.8% |

**24 Dec outcomes:**

| Outcome | Lines |
|---|---|
| As expected | 455 |
| Record on a merged source bill | 34 |
| Covered by split quantity | 3 |
| Lines without a bill | 2 |
| Other route | 0 |
| Unexplained kitchen record | 0 |
| **Expected, not observed** | **4 (bill 186154)** |

**Incident 186154** (HALL B02; bill opened on order3, lines keyed at the cashier DESKTOP-5UKMNV6):

| Time | Event |
|---|---|
| 11:45:36 | First send on the bill (#668), normal |
| 12:46:38 / 12:46:46 | Gelato void-before-done entries |
| 12:46:47–52 | Gelato Flavours - 45K ×1 and Gelato Flavours - 120 Gr ×1 keyed, each with flavours and a T.Skip. Expected on BILL PRINTER (#2) |
| — | No kitchen record for these lines |
| 12:47:00 | Guest check printed |
| 12:47:35 | QRIS payment |
| — | No reprint |

- **Confidence.** The absence is confirmed for the two portions and probable for the two T.Skip modifiers: Quinos may carry a modifier only in its parent's ticket text.
- **Probable cause.** ~~The lines were saved through the guest-check print without a kitchen send.~~ *Correction (6D reliability): withdrawn. The Quinos 7 code shows the guest check saves nothing, and every checkout save calls the kitchen send. The cause is undetermined ([phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), section 9).*
- **Paper.** Whether paper printed is not observable.

**Known bills.** Bills 186108 (7 lines, two order reprints 1–2 minutes later), 186094 (2), 186101, 186078 (merge source 186076) and 185729 are unchanged in the new import.

**Similar incidents.** Nothing like 186108 happened on 24 Dec: no multi-printer send was left without records and no kitchen order was reprinted.

**Duplicates and caching.**
- **Duplicates:** none genuine.
- **Terminal caching:** no evidence. The longest gap between keying and send was 251 s, none over 10 minutes, and no bill was held long.

**Terminal clocks** (measured from consecutive Quinos IDs written by two terminals; both days agree):

| Terminal | Behind the cashier DESKTOP-5UKMNV6 |
|---|---|
| order2 | 178–182 s |
| order3 | 566–568 s |
| order4 | 734–741 s |

Same-terminal timings are unaffected: the line-to-send p50 is 14 s.

## 6. Actual peaks and simulation (Part 5)

**Measured on 24 Dec:**
- **Sends:** 3 in 1 min, 9 in 5 min, 14 in 15 min, 35 in 60 min.
- **Kitchen lines:** 22, 40, 62 and 120 in the same windows.
- **Terminals:** at most 4 active in 5 minutes.
- **Largest send:** 17 lines (186176).
- **Largest bill:** 57 item lines (186181).
- **Most sends on one bill:** 16 (186166), with a shortest gap of 2 s.
- **Sale to send (same terminal):** p50 14 s, p95 83 s, max 251 s.
- **Quinos completion:** Quinos recorded no completion or bump, so **preparation durations are not observable from Quinos.**

Daily totals are not concurrency. 155 sends in about 9 hours averages 0.29 per minute; the busiest 15 minutes reached 0.93 per minute.

**Compared with Phase 6D.** The 6D synthetic load was 6 new orders per minute, 100–1,000 active sends and up to 25 screens. The observed 24 Dec peak is about 1/6 of that arrival rate. The estimated holiday peak is about 1/3.

**Active sends by preparation time (estimates).** Little's law gives active sends = arrival rate × time in system.

| Arrival | 10 min | 15 min | 20 min | 30 min | 20 min + 15 min ready visibility |
|---|---|---|---|---|---|
| 1× (0.93 per min) | 9 | 14 | 19 | 28 | 33 |
| 2× | 19 | 28 | 37 | 56 | 65 |
| 3× | 28 | 42 | 56 | 84 | 98 |
| 5× (4.67 per min) | 47 | 70 | 93 | 140 | 163 |

**Simulation on the synthetic simulation database.** Development PC; 120 s per run; one request every 5 s per screen; staff actions every second.

| Run | Active sends at start | Screens | New sends per min | Screen p50 / p95 / max (ms) | Staff action p95 (ms) | Collector cycle p95 (ms) | Busy worker-s per s | Polls rebuilt |
|---|---|---|---|---|---|---|---|---|
| 1× | 77 | 10 | 0.93 | 70 / 239 / 785 | 288 | 88 | 0.24 | 89% |
| 2× | 100 | 10 | 1.87 | 66 / 184 / 789 | 86 | 105 | 0.23 | 69% |
| 3× | 150 | 10 | 2.8 | 122 / 298 / 882 | 115 | 161 | 0.36 | 100% |
| 5× | 250 | 10 | 4.67 | 195 / 418 / 1,803 | 199 | 465 | 0.55 | 100% |
| 5×, 16 screens | 257 | 16 | 4.67 | 175 / 434 / 1,204 | 58 | 358 | 0.76 | 100% |
| Burst: 5× the busiest minute | 266 | 10 | 15 | 207 / 501 / 975 | 135 | 480 | 0.61 | 100% |
| 5×, larger backlog | 300 | 10 | 4.67 | 216 / 504 / 1,300 | 172 | 524 | 0.62 | 100% |

**Results:**
- Every one of the 1,821 screen requests answered 200.
- After the runs the simulation database had 0 duplicate work items, 0 duplicate service lines and 0 missing lines.
- **Feed gate.** At 1× and 2× it skipped 11% and 31% of board rebuilds. From 3× a collector write lands every 5 s, so every poll rebuilds. That is still under 0.8 busy worker-seconds per second, about 15% of 5 PHP-FPM workers.

These are measurements on synthetic data on the development PC, not production measurements. The active backlogs in the table (77–300) are larger than the Little's-law estimates for the same arrival rates, so they are on the safe side.

## 7. Incremental collector validation (Part 6)

**Setup.**
- **Copy:** an isolated SQLite copy of the populated application's kitchen tables (42 tables, 27,151 rows; the approved collector state as of run #39).
- **Quinos:** the new import, read only.
- **Clock:** controlled, starting 24 Dec 23:30, so the grace period really elapsed. Coverage was not falsified: the 12:20–23:30 gap is recorded.

| Scenario | Cycles | Total time | First cycle | App statements | Quinos queries | Peak memory | Longest transaction | Duplicates |
|---|---|---|---|---|---|---|---|---|
| Default batches + integrity check | 17 | 7.9 s | 4.9 s | 1,761 | 217 | 47.1 MB | 4.85 s | 0 |
| Quarter batches | 19 | 7.9 s | 2.8 s | 1,986 | 279 | 43.1 MB | 2.77 s | 0 |
| Sales stream fails once | 20 (1 failed) | 8.8 s | failed, then recovered | 2,116 | 295 | 43.7 MB | 2.83 s | 0 |
| Stop after 2 cycles, restart | 2 + 17 | 5.3 s + 2.4 s | — | 1,070 + 923 | 39 + 241 | 41.8 MB | 2.76 s | 0 |
| Repeat on a caught-up copy | 6 | 1.4 s | 0.45 s | 332 | 77 | 45.6 MB | 0.42 s | 0 |
| Late change planted on an old bill and line | 17 | 7.7 s | 4.9 s | 1,770 | 217 | 47.2 MB | 4.85 s | 0 |

**Catch-up result.**
- **Watermarks:** 796 / 1437 / 1409886 / 1095478, equal to the Quinos maxima. The last five sales lines are payment lines.
- **Rows:** 796 orders, 1,437 lines, 14,329 sales-line snapshots, 1,736 bills, 2,995 activity events, 1,454 work items and 1,668 links.

**Equivalence.** Comparing rows keyed by Quinos IDs:
- base = quarter = fault = repeat = late (apart from the planted rows);
- quarter = restart2 row by row.

The fault run differs only in two places: the coverage end reason for periods that were open in the seed ("unknown" instead of "collector stopped"), and a configuration observation 20 s later.

**Late change.** The planted late change was recorded as history: bill closed 0 → 1, and line quantity 2 → 1.

**Placement on the copy (not retroactive).**
- 461 lines are unassigned, because they were sent before the stations existed.
- 28 were placed (MAIN 17, BAR 8, PIZZA 2, CAKE 1).
- 1 was excluded by rule #2.

**Observation Only.** Every 24 Dec work item has timing basis *outside coverage*, is Observation Only and pending, with 0 acknowledged.

**Integrity check on the copy.** Run 1 took 4.1 s: 97 detections, 76 created, 21 observed, 5 cleared, 0 Quinos queries. Run 2 made 0 writes (idempotent). The genuine-versus-false analysis is in section 9 and the *Routing Discrepancies* sheet.

**Link agreement for 24 Dec:**
- 442 of 489 kitchen lines are linked the same way by the portal and the independent reconciliation;
- 0 contradictions;
- 0 links only in the portal;
- 47 only in the reconciliation (merge, split and same-table cases).

## 8. Phase 6D improvements on the Christmas data (Part 7)

Everything ran on an isolated copy of the caught-up data, with the clock at 24 Dec 23:40:
- **Data:** the masked 6C.4 seed's staff, permission and settings tables, plus the Christmas kitchen tables.
- **Masking:** staff, operator and customer names masked on the copy.
- **Connections:** every other connection blocked; 0 queries outside the copy.

**Pages.** All 41 pages answered 200:
- the Overview;
- Analytics for 24 Dec and for 23–24 Dec (about 100 ms each);
- the reports hub and all 12 reports (26–171 ms);
- investigation search and six bill investigations (88–648 ms);
- six bill journeys;
- the Exception Centre and four exceptions;
- stations, routing, the routing matrix, Health, Monitor, Expo and Runner.

The slowest pages were:

| Page | Time | Size |
|---|---|---|
| Routing matrix | 1.76 s | — |
| Routing | 1.66 s | — |
| Investigation of the 186190/186181 gelato family | 0.65 s | 990 KB |

**Live feeds:**

| Feed | Time | Size | Cards |
|---|---|---|---|
| Station screens | 7–26 ms | 1–34 KB | — |
| Expo | 480 ms | — | 11 groups |
| Collection / runner | about 500 ms | — | — |
| Supervisor "all stations" | 437 ms | 748 KB | 137 |

The supervisor feed is the largest because 392 unassigned records fall inside its 12-hour window. Every feed reported the collector as *delayed*, which is correct for the copy: its last cycle was at 23:35.

**Streaming exports.** 21 workbooks answered 200:
- the 12 reports for 24 Dec;
- Order Journey and Missing Records for 23–24 Dec;
- six bill investigations;
- one restricted-scope report.

Each took 31–460 ms and peaked at 44–53 MB, against an unchanged 128 MB limit. They contain 0 formulas and 0 paper claims.

**Bill investigations.** These are masked investigation workbooks for real incidents: 186154, merge 186142 → 186141, the gelato family 186190/186181, and the largest send 186176. Each separates recorded facts, inferred and uncertain findings, outside-coverage items and unavailable evidence. For example, 186154 has 75 recorded facts, 39 inferred, 2 uncertain, 4 outside coverage and 25 unavailable.

**Name check.** The substring check flagged 218 matches. Every one is a false positive: menu words that contain a short customer-name value (for example "Sapi Panggang Karo"), ordinary words, or the synthetic reviewer accounts. No real staff or customer name appears. *Correction (6D reliability): this holds for the workbooks. A whole-word check of the pages found employee names inside Quinos transfer remarks shown on Analytics (department filter), Routing and Order Investigation pages: pre-existing, reported as P8 in [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), section 12.* The copy kept 0 customer names and 0 unmasked operators.

**Export permission isolation.** Every refusal is audited as `kitchen_reports.export_refused` with its reason:

| Attempt | Result |
|---|---|
| Restricted viewer, another station's report | 403 |
| Restricted viewer, timing report without the performance permission | 403 |
| Restricted viewer, a bill outside their stations | 404 |
| Export without `kitchen.analytics.export` (report or bill) | 403 |
| Range over 31 days | Refused with a message |

**Staff performance.** No misleading figure appears:
- **Timing reports:** acknowledgement median and on-time share show N/A (n 0), with all 155 sends labelled "Historical import, not live".
- **Coverage:** 1% of the day.
- **Dashboard:** "Insufficient timing evidence", 0 measured acknowledgements, 155 sends not determinable.

**Coverage explanations.** The dashboard names the interruption ("Configuration 24 Dec 12:18 – 24 Dec 23:30"). Its counts are 764 pending requirements outside monitoring coverage, never alerted, and 392 unassigned station records.

## 9. Findings for review (P1–P7)

*Implemented after review: [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), sections 2–7.*

| # | Finding | Evidence (24 Dec) | Proposed fix |
|---|---|---|---|
| P1 | `ActivityLogParser` does not recognise two new text forms: "Transfer item X to SalesID n \| TBL t" (activity type 0) and "Join table" | 4 + 1 rows. The split transfers of Hot Tea Markisa, Tasak Telu and Singkong Goreng look like missing records | Add both forms, with fixtures taken from the 24 Dec texts |
| P2 | A same-table transfer ("to TBL A15 from TBL A15") resolves no target bill | 186190/186168 → 186181: 7 missing, 1 duplicate (8 T.Skip), 19 low-confidence, 1 group-short | Resolve the target as the bill open on that table at the transfer time |
| P3 | Split coverage is not quantity-aware | 3 lines | Let a larger record's surplus cover same-text lines on its origin bills |
| P4 | Sales lines without a bill are treated as missing | Exceptions 91/92 (re-keyed on 186151 and sent 40 s later) | Classify them as not assessable |
| P5 | Modifiers of an unlogged-move candidate raise separate unlinked and group-short warnings | 17 unlinked, 6 group-short | Children inherit their parent's move-candidate classification |
| P6 | Bursts are grouped by detection time | After the catch-up, every burst reads "between 23:35 and 23:35" | Group by evidence time and label catch-up bursts |
| P7 | A configuration snapshot is treated as in force across a collector coverage gap | On the copy, #17 looked like a KDS printer until 23:30, although Quinos logged the change at 21:44 on 23 Dec | Design question. The check already used the logged change; the routing basis label should not say "bracketed" across a gap |

## 10. Recommendations (Part 9)

**Measured on this data:**
- **Collector batch sizes.** Keep the defaults. A whole Christmas Eve caught up in one 4.9 s cycle.
- **Polling.** Keep screen polling at 5 s with the feed gate. Arrival never exceeded 3 sends per minute.
- **Screens.** Start with 6–7: Main Kitchen, Beverage Bar, Pizza, Cake & Dessert, Gelato Bar, the Expo/pass, and one supervisor view.
- **Alerts.** Alert on missing records per bill, not per line: the genuine incident had 4 lines. Keep the burst threshold (10 in 15 min), grouped by evidence time (P6).
- **POS clocks.** Synchronise the clocks of order2, order3 and order4 (3–12 minutes behind the cashier). This is operational, not a portal change.
- **Station refinements.**
  - Decide where Snack, Frozen Food, Buffet Menu B and Take Away Gelato Cup go on printer #2.
  - Review cake items that also print on KITCHEN PRINTER.
- **Cashier gelato.** ~~Gelato added at payment must be sent before the guest check is printed.~~ *Correction (6D reliability): not supported. The guest check does not save; the cause of 186154 is undetermined. Watch for a repeat; no gelato exclusion.*

**Estimates:**
- **PHP workers.** Keep 5 PHP-FPM workers. Simulation demand peaked at 0.76 busy worker-seconds per second (5× the observed peak, 16 screens). Production hardware was not measured.
- **Storage.** About 2.3 MB a day at 24 Dec volume (measured rows × measured MariaDB bytes per row; exceptions are inflated by P1–P6), so about 0.9 GB over the proposed 400-day retention. Holiday peaks double the daily figure. No pruning is needed in the first year. The kitchen tables hold 18.6 MB today.
- **Holiday planning.** Plan for about 2.2× the 24 Dec hour peak on 25–26 Dec. This is still far inside the Phase 6D synthetic load.

**Phase 7 readiness.** Shadow monitoring is technically ready only after:
- P1–P6 are fixed and this validation is re-run (*done locally in the 6D reliability work, awaiting review*);
- the outstanding MariaDB benchmarks are done.

It must stay Observation Only. No staff-performance figure for 23–24 Dec is meaningful: stations were configured at 17:38 on 24 Dec and the work is outside coverage.

## 11. Files

| File | What |
|---|---|
| `storage/app/kitchen-acceptance/christmas-2026/christmas-peak-validation-2026.xlsx` | Management workbook (14 sheets) |
| `storage/app/kitchen-acceptance/christmas-2026/bill-*.xlsx`, `report-*.xlsx` | Masked workbooks produced by the portal on the isolated copy |
| This document | — |

No application code was changed by this validation. The later fixes are listed in [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), section 13.
