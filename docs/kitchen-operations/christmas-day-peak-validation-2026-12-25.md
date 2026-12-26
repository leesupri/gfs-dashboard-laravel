# Christmas Day 2026 real-world peak validation (Phase 6E.4A)

Status: **validation complete (2026-12-25), local development only, uncommitted, awaiting review.** Investigation and measurement only. No application code was changed and nothing was activated. Phase 6E.5 is paused; Phase 7 has not started.

**Later note (2026-12-26, Phase 6E.4B).** This report is kept as written, as the accepted baseline. Seven corrections to it (C1 to C7: legacy printer #17 on 23 Dec, Gelato line counts, 80 of 81 Gelato parents assigned, the two separate load runs, the kinds of transient alert, the full contrast list, and bills against invoices) are listed in [phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md), section 11. The two collector findings of section 7 are fixed there.

This document follows the earlier [christmas-peak-validation-2026.md](christmas-peak-validation-2026.md), which covered 23 and 24 December before the 25 December data existed, and the fixes from [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md).

What was and was not done:

- **Data.** The user imported the latest Quinos backup, which includes 25 December 2026, into the local `db_gundaling`. Before reading, its identity was confirmed: localhost, MariaDB 10.5.6, database `db_gundaling`. Every connection ran as a read-only session. No staff PIN, card, image, customer name, cashier or server name, note or void-employee column was selected.
- **Application database.** The populated local application database was not changed. `kitchen:collect` and `kitchen:check` never ran against it.
- **Where things ran.** Every collector run, integrity check, replay, page render and export ran on isolated SQLite copies in the session scratchpad. The load tests ran on the simulator's synthetic databases.
- **Not done.** No production access, Quinos write, migration, scheduler run, printer or terminal change, physical printing, mail, `.env` or permission change, commit or push. The two disposable MariaDB databases were not touched.
- **Privacy.** Employee names appear as "Staff N", customer names are removed, and remarks and void reasons are replaced. A whole-word scan of every rendered page, script block and export found no personal name.

Evidence is in `storage/app/kitchen-acceptance/christmas-day-2026/` (git-ignored). The management workbook there is `GFS-Christmas-Peak-Validation-2026-12-25.xlsx` (17 sheets, see section 11).

Times are each Quinos terminal's own clock (WIB) unless a value is marked "corrected". Terminal clocks differ by up to about 12 minutes (section 2.3).

Contents:

1. Summary
2. Import verification (Part 1)
3. Traffic, 23 to 25 December (Part 2)
4. Station workload (Part 3)
5. Missing kitchen records (Part 4)
6. Gelato and direct payment (Part 5)
7. Collector reliability (Part 6)
8. Performance simulation (Part 7)
9. Real-data visual validation (Part 8)
10. Answers to the 13 questions (Part 10)
11. Files

---

## 1. Summary

| Topic | Result |
|---|---|
| Import | Complete for 25 Dec. The business day opened at 09:40:16 and closed at 20:06:24: 179 bills, all closed, none open at backup. The 23 and 24 Dec rows are identical to the earlier evidence, apart from 2 Back Office activity rows logged on 24 Dec after close |
| Traffic | Compared with 24 Dec: 2.3 times the bills (179 vs 79), 1.9 times the sends (288 vs 155) and 2.0 times the kitchen lines (980 vs 489). Sales were IDR 57,571,000 |
| Busiest period | 20 sends in 15 minutes (14:05:26 to 14:20:22). 73 kitchen lines in 15 minutes (11:57:53 to 12:12:31). 180 kitchen lines in 60 minutes (13:46:50 to 14:46:19). The four busiest hours (11:20 to 15:19) had 157 sends |
| Highest workload | Main Kitchen (printer #1): 170 sends and 374 lines. Quantity is 628, or 444 without the single bulk Frozen Food sale at 17:54. Beverage Bar is close behind: 162 sends, 364 lines, quantity 445 |
| Missing kitchen records | **4 lines on 2 of 168 bills: 0.41% of 984 assessable lines.** That is lower than 23 Dec (2.07%) and 24 Dec (0.81%) |
| Bill to investigate | **186259** (Balkon A05, 12:22). Print checker ran three times, so the 3 items were saved, yet Quinos wrote no kitchen order. This is the same pattern as 186108 and 186094 on 23 Dec |
| Peak effect | The data do not show one. No missing line fell inside the busiest 60 minutes (0 of 172). Busy 15-minute buckets: 0.26%; other buckets: 0.50% |
| Routing | All 980 kitchen lines match Quinos printer names exactly. No configuration change, and no use of the legacy printers #16 and #17 |
| Gelato | All 81 Gelato portions reached printer #2. None of the 4 missing lines matches the direct-payment pattern |
| Collector | Every isolated scenario and the full-day live-style replay, including the outage, delay and configuration-change variants, gave the same records: no duplicates and no losses. The portal flagged exactly the 4 lines the independent reconciliation found (precision 4/4, recall 4/4) |
| Two reliability findings | (1) A collector stop that began more than 24 hours earlier is not reported as a coverage gap once collection resumes. (2) A late edit to a bill closed hours earlier is not picked up |
| Load (local, synthetic) | Up to 5 times the Christmas peak with 25 screens, and a burst at 15 times the rate: 0 errors, 0 rate-limit refusals, 0 duplicates, 0 missing work. Screens answered within their 5 s refresh (p95 at most 2.3 s). The limit was not reached. Local synthetic capacity is not production capacity |
| Visual | All 59 pages rendered with real data (HTTP 200, no page overflow). Contrast, label, small-text and slow-page issues are documented; none was fixed |

---

## 2. Import verification (Part 1)

### 2.1 Identity and safety

- Before the first query, the session confirmed the server version (10.5.6-MariaDB), the database name (`db_gundaling`) and a localhost connection. It then set `SET SESSION TRANSACTION READ ONLY`.
- A statement listener refused anything other than SELECT, SHOW and SET, and any query naming a forbidden personal column.
- The backup's data files were written on 25 Dec 2026 from 20:31:50 to 20:37:47 WIB, after the day closed in Quinos at 20:06:24.

### 2.2 Completeness and comparison with the earlier evidence

| Check | Result |
|---|---|
| Latest records | First bill 09:52:57, last bill 19:52:28, last close 19:58:55, last send 19:35:21 |
| 25 Dec complete or partial | Complete: 179 bills, 179 closed, 0 open |
| 23 and 24 Dec rows | 0 changed, 0 removed, 0 added, except 2 activity rows on 24 Dec after close (a Back Office login and employee maintenance) |
| New id ranges | Kitchen orders 797 to 1084; kitchen lines 1438 to 2417; sales lines 1409892 to 1411389; bills 186219 to 186397; activity 1095479 to 1096310 |
| Consistency | 8 sales lines without a bill (4 on 25 Dec, re-keyed onto bills within 35 s); 9 bills with no lines; 11 closed bills without an invoice (merge sources and zero bills) |
| Printer or item routing changes | None on 25 Dec |
| Terminal events | "SAVE DEVICE MANAGER FROM POS" at 09:53:20 on the cashier PC. A new terminal, Store-PC, appeared with a Back Office login at 11:58:49. No restart events |
| Late or changed records | None found for earlier days |

Collector state on the populated application database (read only): watermarks 641 / 948 / 1409104 / 1095008. The last run was #39 at 24 Dec 12:20:47. Nothing has been collected since; this is expected, because the collector is not active.

### 2.3 Terminal clocks

The offsets were measured from the activity log's write order on 25 Dec. Corrected = raw minus offset.

| Terminal | Offset vs cashier (s) | Note |
|---|---|---|
| DESKTOP-5UKMNV6 (cashier) | 0 | Reference |
| order2 | -179.5 | 55 / 46 pairs |
| order3 | -568.5 | 65 / 72 pairs |
| order4 | -738 | 25 / 28 pairs |
| Store-PC | not measured | Back Office only |

Sales lines by terminal on 25 Dec: cashier 507, order2 248, order3 452, order4 291. Original timestamps are kept everywhere; corrected values appear only where marked.

---

## 3. Traffic, 23 to 25 December (Part 2)

### 3.1 Daily comparison

| Measure | 23 Dec | 24 Dec | 25 Dec |
|---|---|---|---|
| Bills opened (all closed) | 72 | 79 | 179 |
| Transactions with invoice | 66 | 70 | 166 |
| Sales (IDR) | 24,469,000 | 26,495,000 | 57,571,000 |
| Average bill (IDR) | 370,742 | 378,500 | 346,813 |
| Guests | 151 | 179 | 415 |
| Distinct tables | 35 | 35 | 56 |
| Order types | 67 dine-in, 5 takeaway | 77 dine-in, 2 takeaway | 179 dine-in |
| Item lines, parent / modifier | 385 / 205 | 427 / 277 | 891 / 438 |
| Kitchen sends | 119 | 155 | 288 |
| Kitchen lines (parent / modifier) | 421 (373 / 48) | 489 (420 / 69) | 980 (882 / 98) |
| Kitchen parent quantity | 455 | 541 | 1,234 (1,043 without Frozen Food) |
| Modifier entries carried in kitchen text | 201 | 270 | 432 |
| Additional sends (2nd or later on a bill) | 53 | 77 | 124, on 61 bills |
| Most sends on one bill | 12 (186078) | 16 (186166) | 8 (186234) |
| Average lines per send | 3.54 | 3.15 | 3.40 |
| Largest single send | 28 lines (186078) | 17 lines (186176) | 19 lines, quantity 31 (186319, 14:44:21) |
| Largest bill by kitchen lines | 186078, 46 | 186166, 39 | 186222, 30 lines in 7 sends |
| Void before done | 12 | 31 | 51 (16 of them Gelato) |
| Void order rows | 14 | 32 | 54 |
| Lines with a void quantity | 0 | 0 | 0 |
| Transfers counted / transfer item | 7 / 0 | 25 / 4 | 35 / 5 |
| Table changes / join table | 8 / 0 | 14 / 1 | 17 / 0 |
| Order / receipt reprints | 2 / 0 | 0 / 1 | 1 / 1 |
| Guest checks | 61 | 69 | 168 |

Notes for 25 Dec:

- Bill 186234 has the most item lines on one bill (50). It is the result of an unlogged merge of 4 bills (section 5.3).
- Delay from a line being keyed to its send (same terminal clock): p50 18 s, p95 84 s, maximum 172 s. This is send delay, not preparation time.
- At most 29 bills were open at the same time (15:02).
- Quinos recorded no completed lines and no bumped orders. Quinos holds no kitchen completion timing.

### 3.2 Busiest rolling windows, 25 Dec (raw terminal clock)

| Measure | 1 min | 5 min | 15 min | 30 min | 60 min |
|---|---|---|---|---|---|
| Bills opened | 3 (12:32:36 to 12:33:19) | 7 (14:05:12 to 14:10:11) | 15 (13:56:26 to 14:10:45) | 26 (13:46:22 to 14:15:47) | 39 (13:21:02 to 14:20:21) |
| Kitchen sends | 4 (10:00:14 to 10:01:11) | 9 (10:00:14 to 10:05:03) | 20 (14:05:26 to 14:20:22) | 33 (13:50:39 to 14:20:35) | 48 (13:21:53 to 14:20:35) |
| Kitchen lines | 22 (14:43:44 to 14:44:21) | 36 (12:07:35 to 12:12:31) | 73 (11:57:53 to 12:12:31) | 111 (13:46:50 to 14:16:22) | 180 (13:46:50 to 14:46:19) |
| Quantity without Frozen Food | 37 | 49 | 76 | 111 | 179 |
| Revenue at close (IDR) | 5,517,000 (17:54:41, the bulk Frozen Food bill) | 6,825,000 | 9,085,000 (17:42:23 to 17:56:03) | 9,401,000 | 11,964,000 (16:55:28 to 17:54:41) |

- Corrected-clock variants are in workbook sheet 04. They move individual windows by up to a few minutes but do not change the picture: kitchen traffic peaks from late morning to mid-afternoon, and revenue at close peaks late afternoon.
- Hourly and 15-minute distributions for all three days are in sheets 03 and 04.

---

## 4. Station workload (Part 3)

### 4.1 Quinos observed, 25 Dec

| Printer | Portal station | Sends | Lines | Parent quantity | Modifier entries in text | Lines also on another printer | Missing | Peaks (kitchen lines) |
|---|---|---|---|---|---|---|---|---|
| #1 KITCHEN | Main Kitchen | 170 | 374 | 628 (444 without the bulk Frozen Food sale) | 165 | 51 | 2 | 18 in 5 min; 34 in 15 min; 76 in 60 min (11:58:42 to 12:57:51); 12 sends in 15 min |
| #5 BAR | Beverage Bar | 162 | 364 | 445 | 40 | none | 2 | 17 in 5 min; 33 in 15 min (09:56:40 to 10:10:57); 69 in 60 min; 15 sends in 15 min |
| #2 BILL | Gelato Bar (rule #28) | 52 | 167 (82 parent, 85 modifier) | 88 | 223 | none | 0 | 34 in 15 min (13:46:50 to 14:00:33); 64 in 60 min |
| #12 PIZZA | Pizza | 67 | 76 | 75 | 4 | 4 | 0 | 11 in 15 min |
| #14 cake | Cake & Dessert | 41 | 50 | 56 | 7 | 47 | 0 | 14 sends in 60 min (14:09:50 to 15:08:52) |
| #16 Western, #17 asian | legacy | 0 | 0 | 0 | 0 | 0 | 0 | No use on 23, 24 or 25 Dec |

Other observations:

- Distinct items per printer: KITCHEN 81, BAR 88, BILL 8, PIZZA 14, cake 15.
- All 980 kitchen lines decompose exactly into printer names. Route strings: BAR 364, KITCHEN 323, BILL 167, PIZZA 72, cake and KITCHEN together 47, PIZZA and KITCHEN together 4, cake alone 3.
- 136 sends went to more than one printer.
- Shared items (one line printed on two printers): 13 cake items that also print on KITCHEN, and 2 pizza items that also print on KITCHEN.
- Top items by quantity:
  - KITCHEN: the Frozen Food retail packs on one bill (Bakso Jualan 101, Risoles 4pcs 83), Take Away Food 57, Gundaling Fried Rice 34.
  - BAR: Hot Tea 36, Mineral Water 33, Air Hangat 33.
  - PIZZA: Beef and Mushroom 17.
  - cake: Sliced Klepon Cake 11.
  - Full top-20 lists per printer and day are in sheet 06.

### 4.2 Portal configured view (isolated copy, Observation Only)

| Portal station | Work items | Parent lines | Quantity | Evidence class |
|---|---|---|---|---|
| Main Kitchen | 374 | 363 | 639 | Portal configured |
| Beverage Bar | 364 | 364 | 445 | Portal configured |
| Gelato Bar | 164 | 80 | 176 | Inferred by rule #28 (category 41 on printer #2) |
| Pizza | 76 | 75 | 76 | Portal configured |
| Cake & Dessert | 50 | 48 | 58 | Portal configured |
| Unassigned | 2 | 1 | 2 | **Pending decision**: bill 186289, Gelato at 13:55:50. Printer #2 had no portal station at that send time |
| Ignored by rule #2 | 1 | 1 | 1 | Merchandise (category 19) on 186314 |

- 51 lines map to 2 stations, 926 to one and 3 to none. All work items stayed pending, which is correct in Observation Only. No retrospective configuration change was made.
- "Quinos observed" means what Quinos wrote. "Portal configured" means what the copy's current configuration maps. "Inferred" means a rule-based mapping. "Pending decision" items need a management or configuration decision.

---

## 5. Missing kitchen records (Part 4)

### 5.1 Method

- An independent reconciliation script, separate from the portal code, applied the P1 to P8 rules to every sales line.
- A line is **assessable** when its item routes to at least one KDS printer and it has a bill.
- It is **missing** when no kitchen line for it exists on its bill, or on a bill it was moved to by a logged or inferred transfer, split or merge.
- A missing record means Quinos has no kitchen order line. It does not say whether paper printed or whether the guest was served.

| Day | Assessable | Observed as expected | Other found outcomes | Missing | Rate | Bills affected |
|---|---|---|---|---|---|---|
| 23 Dec | 434 | 403 | 16 other route, 4 in parent record, 2 on merged source bill | 9 | 2.07% | 2 of 67 |
| 24 Dec | 496 | 455 | 34 on merged source bill, 3 split quantity | 4 | 0.81% | 1 of 72 |
| 25 Dec | 984 | 949 | 31 on merged source bill (6 bills) | 4 | 0.41% | 2 of 168 |

- 25 Dec also had 341 lines that route to no KDS printer and 4 orphan lines without a bill. Neither is assessable.
- The 23 and 24 Dec outcomes reproduce the earlier baseline exactly.

### 5.2 Bills with missing lines

| Bill | Facts from the records | Confidence | Conclusion | Suggested action |
|---|---|---|---|---|
| **186259**, 25 Dec, Balkon A05, 2 guests, opened 12:22:33 on order3 | Gundaling Fried Rice with 2 modifiers (12:22:56, expected KITCHEN #1). Milo Dino Brownies (12:23:02) and Iced Kopi Gula Aren (12:23:10), expected BAR #5. "Print checker" on order3 at 12:23:44 (about 12:33:12 on the cashier clock), then twice on order2 at 12:32:21 to 12:32:22, then POS Back. No kitchen order. Guest check 13:27:57; QRIS 155,000 at 13:28:20; invoice 167674 | Confirmed absence | Print checker works only on saved lines, so the lines were saved before 12:23:44, yet Quinos wrote no kitchen order. This is the pattern of 186108 and 186094 on 23 Dec. The records do not show the cause | Ask the floor team whether the table received the three items and how. Review on order3 whether staff used "print checker" in place of "send" |
| **186326**, 25 Dec, opened 14:58:08 on order2, 0 guests | 14:59:56 "Transfer item Hot Coffee Latte to SalesID 186325". 15:00:01 Take Away Food ×1 (Rp 0, category MODIFIER, expected KITCHEN #1). 15:00:10 table changed from A02 to B04. Closed CASH at 15:47:49, total 0 | Confirmed absence, low significance | A helper bill holding one zero-value packaging line after a transfer | Awareness only. Decide whether zero-value packaging lines should route to a KDS printer |
| 186154, 24 Dec (reference) | 2 Gelato portions and 2 T.Skip, no send, paid directly | Confirmed absence | Matches the direct-payment pattern (section 6) | Confirm the Gelato counter procedure |
| 186108, 186094, 23 Dec (reference) | 7 and 2 lines without records | Confirmed (unchanged) | Same family as 186259. The vendor report covers them ([vendor-report-kds-send-failure-2026-12-23.md](vendor-report-kds-send-failure-2026-12-23.md)) | Already under review |

### 5.3 Related bills reviewed (records present, no missing claim)

- **Unlogged merges.**
  - 186227, 186229, 186236 and 186240 each printed a guest check with a total (216,000 / 339,000 / 343,000 / 175,000), then closed at 0 with no invoice. Their items are now on 186234 (Balkon B05, 8 guests, IDR 1,418,000).
  - 186281 and 186324 moved to 186314 (Balkon B04, 11 guests, IDR 1,274,000) and to 186345.
  - 186236 also moved to 186266 (voided, total 180,000).
  - Kitchen records exist on the source bills. Quinos logged none of these merges.
- **Reprint.** 186354 has "Reprint order 1 Carnivore Pizza" at 16:29:24 on order3. The pizza came from 186314 through "Transfer ... to SalesID 000000" at 16:28:30; its record is on 186314. Bill 186282 had a receipt reprint at 15:51:29.
- **Orphans.**
  - Iced Tea at 16:01:22 was re-keyed on 186344 at 16:01:57.
  - Potato Wedges, Warm Milo Fresh Milk and Warm Ginger Fresh Milk at 18:33:54 to 18:34:03 were re-keyed on 186384 at 18:34:23 to 18:34:36.
  - The re-keyed lines were sent. None is assessable.

### 5.4 Peak and non-peak rates

| Day | Segment | Missing / assessable | Rate | Bills affected / bills |
|---|---|---|---|---|
| 25 Dec | Busy 15-min buckets (more than 32 lines; 9 of 41 buckets) | 1 / 386 | 0.26% | 1 / 80 |
| 25 Dec | Other 15-min buckets | 3 / 598 | 0.50% | 1 / 114 |
| 25 Dec | Inside the busiest 60 min (13:46:50 to 14:46:19) | 0 / 172 | 0.00% | 0 / 41 |
| 25 Dec | Outside it | 4 / 812 | 0.49% | 2 / 143 |
| 23 Dec | Busy 15-min buckets (more than 20 lines) | 9 / 194 | 4.64% | 2 / 30 |
| 23 Dec | Other buckets | 0 / 240 | 0.00% | 0 / 54 |
| 24 Dec | Busy 15-min buckets (more than 20 lines) | 0 / 264 | 0.00% | 0 / 43 |
| 24 Dec | Other buckets | 4 / 232 | 1.72% | 1 / 49 |

The incidents are too few to establish a relationship with traffic, and the three days point in different directions. 186259 (12:22) fell in a quieter bucket on 25 Dec. Coincidence in time is not a cause.

---

## 6. Gelato and direct payment (Part 5)

| Item | 23 Dec | 24 Dec | 25 Dec |
|---|---|---|---|
| Gelato parents on #2, observed / missing | 38 / 0 | 2 missing (186154); 8 on merged source bills | 81 / 0 |
| Gelato child lines observed on #2 | 46 | 11 on merged source bills | 85 |
| Gelato child lines not routed (flavours carried in the parent text) | | | 138 |
| T.Skip lines | | | 81 |
| Merchandise on #2 | 2 | | 1 |
| Snack on KITCHEN #1, observed / missing | 27 / 1 | 21 / 0 | 58 / 0 (plus 1 orphan, 1 on a merged source bill) |
| Frozen Food on KITCHEN #1, observed | 2 | 5 | 3 |
| Buffet Menu B, Take Away Gelato Cup | not sold | not sold | not sold |
| Items outside the rules on #2 | 0 | 0 | 0 |

- **25 Dec details.**
  - The first Gelato send was at 11:10:06.
  - Parents by terminal: cashier 77, order3 4, order2 1.
  - Parent items: Gelato Flavours 120 Gr 40, Gelato Flavours 45K 21, Gelato Single 120 Gr 19, Gelato Single 45K 1.
- **Rules.**
  - Rule #28 (category 41 on printer #2 maps to the Gelato station) placed all 80 linked Gelato parents correctly.
  - The modifier rules kept flavours with their parent.
  - One Gelato send (186289, 13:55:50) is unassigned on the copy. The station mapping for printer #2 had no effective time covering that send.
- **DirectPaymentPattern (display-time rule).**
  - Of all expected-not-observed findings on the copy, only 186154 (24 Dec, exceptions 91 and 92) is direct-payment-compatible.
  - 186259 (exceptions 120 to 122), 186326 (132), 186094 and 186108 are not.
- **The two figures for 25 Dec.**
  - Figure 1, all technical findings: **4 lines on 2 bills**.
  - Figure 2, remaining after the direct-payment-compatible cases: **4 lines on 2 bills**. None of the 25 Dec lines is direct-payment-compatible.
  - On 24 Dec the 2 lines of 186154 are compatible. They are shown with the annotation, not suppressed.

---

## 7. Collector reliability (Part 6)

All runs used isolated copies: SQLite seeds of the application database and, for the live replay, a masked SQLite build of the Quinos rows.

### 7.1 Catch-up scenarios (start 25 Dec 21:00, 20 s cycles)

| Scenario | Cycles (ok) | Wall | Peak memory | Result |
|---|---|---|---|---|
| Default batches | 19 (19) | 18.7 s | 53.2 MB | Reference. Cycle 1: 9.9 s, 11,118 rows. Check: 7.3 s, 65 detections. Second check: 0 writes |
| Quarter batches | 25 (25) | 22.8 s | 43.6 MB | Identical by natural key, except 2 detail hashes that contain an internal id |
| Fault (failure at sales line 700) | 20 (19) | 23.1 s | 53.8 MB | Cycle 1 rolled back; recovered on the next cycle. Identical, except run-clock texts and 5 coverage periods ending "unknown" instead of "collector stopped" (correct after an error) |
| Restart after 1 cycle | 1 + 18 | | 57.4 MB | Identical to default (0 differences) |
| Repeated cycles on a caught-up copy | 10 (10) | 3.3 s | | 1 insert per cycle (the run row). One new, real coverage gap (21:06 to 21:30). Second check idempotent |

### 7.2 Live-style chronological replay (25 Dec 09:30 to 20:15, 10 s cycles, check every 5 min)

| Variant | Injected condition | Cycles (failed) | Cycle p50 / p95 / p99 / max (ms) | Open missing-record exceptions | Transient ones (auto-cleared) |
|---|---|---|---|---|---|
| base | none | 3,871 (0) | 88 / 527 / 681 / 7,030 | 6 | 2 |
| outage | collector stopped 13:30 to 14:15 | 3,601 (0) | 60 / 538 / 808 / 6,982 | 6 | 1 |
| delay | kitchen records 12:00 to 13:00 visible 7 min late | 3,871 (0) | 90 / 520 / 682 / 6,991 | 6 | 77 |
| change | item 101 moved from #1 to #14 at 15:00; late edit at 16:30 | 3,871 (0) | 86 / 522 / 687 / 6,909 | 5 + 1 routing uncertain | 2 |

Notes on the replay timings:

- The maximum cycle in each variant is the first catch-up cycle (8,344 rows).
- Peak hour, base variant: 357 cycles, p50 77 ms, p95 472 ms, maximum 723 ms.
- `kitchen:check`: 129 runs, p50 5.5 s, maximum 8.1 s, while four replays shared one PC.

Results:

- **The 6 open missing-record exceptions are the real ones:** 186154 ×2, 186259 ×3 and 186326 ×1. In the live replay 186259 was raised at the 12:40 check. Its lines were keyed at 12:22:56 on order3, which is 12:32:24 on the cashier clock.
- **Outage.** A second coverage gap was opened for 13:30 to 14:15. No false missing claim fell inside the outage window.
- **Delay.** A 7-minute writer stall (longer than the 300 s grace) produced 77 transient missing-record exceptions, 12 bill incidents and 3 group-short findings. All cleared by themselves within 5 to 20 minutes (median 5), and the final state equals base. **Staff would see temporary false alerts during such a stall.**
- **Configuration change.**
  - The logged Back Office save was recognised.
  - 186326 became "routing uncertain (configuration changed near send)" instead of missing.
  - ROUTING_PREVIOUS_IN_USE was raised for 11 records still sent to the previous printer from four terminals (15:10:20 to 19:28:29; terminal cache 43,200 s).
- **Transients in base.** These involve mostly the 186234 merge sources:
  - 2 Gelato missing-record exceptions, open 5 and 20 minutes;
  - 20 unlinked kitchen lines, median 10 minutes;
  - 12 orphaned lines, median 40 minutes;
  - 1 moved-out line.
  They are likely replay artifacts: the backup holds final bill ids, and void-before-done lines are absent.
- **Source identity.** 2 WF_SOURCE_IDENTITY_UNCERTAIN findings appeared, in the live replay only: 186319 (quantity 4 to 2 without a recorded void) and 186355. These are also replay artifacts of final-state data.
- **Observation Only.** All 2,485 work items stayed pending. No WF_ACK_OVERDUE was raised.

### 7.3 Verification

| Check | Result |
|---|---|
| No duplicate records | Pass |
| No lost records | Pass |
| No incorrect watermarks | Pass (restart and fault copies reach the default state) |
| No overwritten evidence | Pass |
| No unsupported routing | Pass |
| No false acknowledgement-overdue | Pass |
| No false compliance failures | Pass at steady state; transient false alerts during a 7-minute writer stall (above) |
| Observation Only | Pass |
| **Coverage gap older than 24 h reported** | **Finding.** The 32-hour stop (24 Dec 12:20:47 to the 25 Dec 21:00 catch-up) was not raised as COL_COVERAGE_GAP and is absent from System Health. `CoverageTracker::gaps($stream, $since)` returns only periods with `covered_to >= now - 24 h`, so a stop that began more than a day earlier disappears once collection resumes. A 21-hour gap and a 24-minute gap were raised correctly |
| **Late edit on an old closed bill** | **Finding.** A quantity change from 1 to 2 on the first line of bill 186219 (closed in the morning) at 16:30 was not detected. Reconciliation looks back 200 ids and does not re-read closed bills outside that window |

### 7.4 Reference bills

| Bill | After the 25 Dec import |
|---|---|
| 186108 | 7 probable-not-observed (Steak Condiment auto-cleared after rematch) and a bill incident "6 items (+1 modifier)". Unchanged |
| 186094 | 2 probable-not-observed and a bill incident. Unchanged |
| 186101 | No finding. Unchanged |
| 186078 | 2 unlogged-move candidates from 186076 after the historical rematch (new; review candidates only) |
| 185729 | Duplicate auto-cleared; 2 unlinked kitchen lines (asian printer, Take Away Food). Unchanged |
| 186154 | 2 expected-not-observed and a bill incident "2 items (+2 modifiers)", direct-payment-compatible |

**Precision and recall for 25 Dec:** the portal raised exactly the 4 lines on 2 bills that the reconciliation found: precision 4/4, recall 4/4. The limitations:

- The reference reads the same Quinos tables. It is independent code, not independent data.
- The sample is small.

---

## 8. Performance simulation (Part 7)

Load ran on the simulator's synthetic databases (SQLite, `KITCHEN_SIMULATION=1`) on one local PC (Intel i9-9900K, 8 cores). Each screen, the staff actions, the collector and the supervisor are separate PHP processes. Every request goes through the full HTTP kernel: middleware, permissions, rate limits and JSON.

**Local synthetic capacity is not production capacity. Send frequency is not concurrency and not preparation time.**

### 8.1 Load profile

- **Arrival rate.** The busiest 15 minutes of 25 Dec had 20 sends, which is 1.33 sends a minute. Runs used 1, 2, 3 and 5 times that rate for 180 s each, plus a burst at 20 sends a minute (15 times) for 120 s.
- **Active work.** Before each run, active orders were grown to the busiest four hours of sends (157) times the multiplier: 157, 314, 471, then 785. This is far more open work than 25 Dec ever had; at most 29 bills were open at once.
- **Send profile.** Each synthetic send copies the 25 Dec distributions:
  - quantity, modifiers, printer sets;
  - shared stations (cake and KITCHEN together, PIZZA and KITCHEN together);
  - additional sends on recent bills (124 of 288 sends).
- **Screens.**
  - The 11-screen set: 5 station displays, 1 Expo, 1 supervisor (all-stations monitor), 2 runners and 2 management dashboards. The management dashboards are Kitchen Analytics and the Overview, polled every 30 s; the other screens poll every 5 s.
  - The 15-screen set adds collection and further station screens. The 25-screen set is the full simulator set.
  - In every run, staff actions ran once a second and a supervisor process requested investigation searches, a bill, the Order Journey report and its export.

### 8.2 Results

| Run | Screens | Screen p50 / p95 / p99 / max (ms) | Payload p50 | Non-200 / 429 | Actions p50 / p95 (ms) | Collector p50 / p95 / max (ms) | Busy worker-seconds per second |
|---|---|---|---|---|---|---|---|
| 1x (157 active) | 11 | 149 / 318 / 583 / 887 | 175 KB | 0 / 0 | 12 / 71 | 30 / 414 / 913 | 0.37 |
| 2x (314) | 11 | 310 / 709 / 1,041 / 1,497 | 312 KB | 0 / 0 | 13 / 88 | 70 / 1,245 / 1,587 | 0.74 |
| 3x (471) | 11 | 457 / 1,121 / 1,192 / 1,232 | 401 KB | 0 / 0 | 15 / 126 | 88 / 792 / 968 | 1.10 |
| 5x (785) | 11 | 784 / 1,908 / 2,018 / 2,617 | 460 KB | 0 / 0 | 16 / 559 | 733 / 1,085 / 1,087 | 1.97 |
| 5x | 15 | 854 / 2,065 / 2,346 / 2,891 | 757 KB | 0 / 0 | 15 / 455 | 722 / 1,127 / 1,433 | 3.06 |
| 5x | 25 | 803 / 2,312 / 2,581 / 2,944 | 710 KB | 0 / 0 | 17 / 737 | 934 / 1,701 / 2,471 | 5.06 |
| 5x, 3 supervisors | 11 | 686 / 1,865 / 2,134 / 2,499 | 580 KB | 0 / 0 | 18 / 474 | 763 / 1,555 / 1,977 | 2.06 |
| Burst, 20 sends a minute | 11 | 539 / 1,820 / 1,922 / 2,010 | 458 KB | 0 / 0 | 17 / 878 | 913 / 1,270 / 1,507 | 1.98 |
| 5x with a 60 s collector outage | 11 | 499 / 1,869 / 2,091 / 2,435 | 459 KB | 0 / 0 | 18 / 560 | 798 / 1,462 / 1,510 (catch-up 1,380 and 1,120) | 1.86 |

Per role:

- **Station displays.** p95 stays at or under about 1 s in every run (0.16 s at 1x; 1.0 s at 5x with 25 screens).
- **Expo, runner, collection and all-stations supervisor screens.** These carry the whole board, so they are slowest and largest: p50 about 1.5 to 2.3 s and payloads 0.45 to 0.94 MB at 5x.
- **Management dashboards.** p95 under 0.65 s.
- **Order Journey export.** Up to 1.7 s at 5x with 25 screens.
- **Queries and memory.** The median screen request used 26 queries. Peak request memory grew from 16 MB at 1x to 82 MB at 5x.

Integrity, checked after every run on the simulation databases:

- 0 duplicate work items and 0 duplicate service lines.
- No unplaced lines.
- Quinos lines equal stored lines at every check (407 at the start; 2,863 after the last run), so no work went missing.
- The action refusals (409) are the simulator's deliberate conflicting actions (an item already collected or served), not failures.

### 8.3 Maximum sustainable load (local)

- **Highest tested load.** 5 times the Christmas peak send rate, with 785 to 892 active sends, 25 screens and 3 supervisors. A burst of 15 times the rate was also sustained, with no errors, no 429s, no duplicates and no missing work.
- **Refresh delay.** The slowest screens' p95 (2.3 s) stayed under their 5 s polling interval, so every refresh completed before the next one started. The worst case, interval plus response, is about 8 s.
- **Collector.** Cycles stayed under 2.5 s against the 5 s active interval.
- **Limit not reached.** Response time grows roughly in line with the amount of open work, because the Expo, runner and supervisor boards carry every open item. The polling interval would be the first limit. The second would be worker capacity: at 25 screens the processes were busy 5 worker-seconds per second, so a server needs at least 6 PHP workers free for the kitchen screens alone, plus headroom for reports.
- **For 25 Dec itself** (1x, about 160 open sends, which is still more than the day really had): every screen answered within 0.9 s, with 0.37 worker-seconds per second.
- **On a production server**, these figures must be measured again (gate G3 and the server peak simulation in the Phase 7 list).

---

## 9. Real-data visual validation (Part 8)

### 9.1 How it ran

- A masked copy of the application database was served to the HTTP kernel, with a read-only Quinos session whose result rows were masked before rendering.
- A synthetic reviewer account had every page permission. The clock was set to 26 Dec 10:00.
- 59 pages and 11 Excel exports were requested with 25 Dec data. 141 Quinos queries ran and 540 values were masked. Headless Edge captured 118 screenshots at 1440 px and 390 px.
- The internal ticket detail page was rendered with a synthetic ticket.
- There is no separate Payment report route. Payments are covered by Summary Sales, the Dashboard and the receipt view.

### 9.2 Results

- **All 59 pages returned HTTP 200.** Page overflow was 0 at both widths. Long item names, IDR amounts above 10 million, the 50-line bill 186234 and multi-station items all rendered without breaking the layout. No mojibake.
- **Exports.**
  - All 11 opened.
  - No formula cells and no formula-shaped text. The only text starting with "-" is the single "-" placeholder in the Payment Method column.
  - Numbers stored as text are identifiers only (invoice, recipe, bill and line ids), which is correct.
- **Slow pages (single user, local).** consumption-di 17.4 s, consumption-wh 9.5 s, activity-log 5.7 s, sales-forecast 0.6 s. All others 0.1 to 0.6 s.
- **Contrast failures** (WCAG AA, probe-measured):

  | Page | Elements | Colours (ratio) |
  |---|---|---|
  | item-sales | 74 | amber cost-percentage cells #f0b100 on cream (1.87:1); #839989 on forest (2.77:1) |
  | sales-forecast | 69 | #9aa294 on cream (2.58:1); #c4953e (2.6:1) |
  | recipe-board | 41 | "no purchase" badge #9aa294 on #f7f8f3 at 10 px (2.47:1) |
  | no-sales | 6 | #5f636d on #1a1f2e (2.72:1) |
  | no-sales-receipt-detail | 2 | indigo #6366f1 at 10 px (4.37:1) |
  | daily-item-count | 1 | #d4a654 on forest (3.77:1) |
  | recipe | 1 | #cc7660 on forest (2.55:1, 20 px) |

  The 3 failures the probe reported on sale-detail are a measurement artifact: on visual review the white text sits on the forest header image.
- **Unlabeled fields.** daily-item-count has 4 filter inputs without labels; the ticket detail page has 3 (the reply textarea and 2 selects).
- **Text below 11 px.** This covers the 21 report pages not rendered with real data before and the remaining 10 px uses:
  - recipe 19,948 elements, purchase-detail-partner 3,094, consumption-di 1,991, purchase-detail 512, sales-forecast 389, daily-item-count 307, order-board 240, activity-log 210, pre-order-void 180, recipe-board 101.
  - The remaining report pages have under 60 each.
  - The Kitchen pages have none.
- **Small targets at 390 px.** investigation-186234 224, kr-order-journey 63, kr-missing-records 62, investigation-186259 32, kitchen-overview 20. kitchen-overview also has 12 to 13 truncated texts, such as "#186266 Cancelled after ...".

These are documented against DESIGN.md (type scale, palette) and AntiSlop (R-03 touch targets, R-25 contrast, R-39 labels). None was fixed in this phase. Per-page measurements are in sheet 15.

---

## 10. Answers to the 13 questions (Part 10)

Labels: **Fact** = confirmed from the records. **Inferred** = a reasoned reading of the records. **Possible cause** = not proven. **Recommendation** = for management review.

**1. How busy was Christmas Day compared with 23 to 24 Dec?**
- Fact: 25 Dec had 179 bills against 72 and 79, 288 kitchen sends against 119 and 155, and 980 kitchen lines against 421 and 489. Sales were IDR 57.6 million against 24.5 and 26.5 million.
- Fact: Guests were 415 against 151 and 179; distinct tables 56 against 35.
- In short, roughly twice the kitchen work of Christmas Eve.

**2. What was the busiest period?**
- Fact: early to mid-afternoon. 39 bills were opened and 48 sends made from about 13:21 to 14:20. The busiest hour of kitchen lines was 13:46:50 to 14:46:19 (180 lines). The busiest 15 minutes of sends was 14:05:26 to 14:20:22 (20 sends).
- Fact: a shorter burst of kitchen lines came around noon (73 lines from 11:57:53 to 12:12:31).
- Fact: revenue at close peaked late afternoon (16:55 to 17:55), lifted by one bulk Frozen Food sale.

**3. Which station experienced the highest workload?**
- Fact: Main Kitchen (printer #1): 170 sends, 374 lines and quantity 628 (444 without the single bulk retail sale), with the most modifier detail in its text (165 entries).
- Fact: Beverage Bar was a close second: 162 sends, 364 lines, quantity 445.
- Not claimed: preparation effort and staffing efficiency are not measurable from these records.

**4. Were there missing kitchen records?**
- Fact: yes, 4 lines on 2 bills, 0.41% of 984 assessable lines. 3 are on bill 186259; 1 is a zero-value packaging line on helper bill 186326.
- Not claimed: whether paper printed or whether the guests were served is not recorded.

**5. Which bills deserve immediate investigation?**
- Fact: 186259 (Balkon A05, 12:22 to 13:28, order3): saved lines, Print checker used, no kitchen order.
- Recommendation: also keep 186108 and 186094 (23 Dec) under the existing vendor review.
- Recommendation: 186326 needs no urgent action. 186154 (24 Dec) needs a procedure confirmation, not an investigation.

**6. Did missing records become more frequent at peak?**
- Fact: no increase is visible on 25 Dec. 0 of 172 lines were missing inside the busiest hour; busy 15-minute buckets were 0.26% against 0.50% elsewhere.
- Inferred: across three days the pattern is mixed (23 Dec busy buckets were higher, 24 Dec lower). There are too few incidents to link them to traffic.

**7. Were any items routed incorrectly?**
- Fact: no. All 980 kitchen lines match the configured Quinos printers exactly, with no configuration change on the day and no use of the legacy printers.
- Fact: on the portal side, 2 Gelato lines (186289) are unassigned because printer #2 had no station mapping in effect at 13:55:50. That is a portal configuration gap on the copy, not a Quinos routing error.

**8. Did the Gelato configuration behave as expected?**
- Fact: yes. All 81 Gelato portions reached printer #2, and rule #28 placed the linked ones on the Gelato station with their flavours.
- Fact: no Gelato line was missing on 25 Dec, and the direct-payment annotation correctly applies only to 186154 on 24 Dec.

**9. Can the collector handle the observed workload?**
- Fact: yes, on local copies. The live-style replay of the full day ran 3,871 cycles with 0 failures. In the busiest hour the median cycle was 77 ms and the 95th percentile 472 ms, against a 5 s cycle interval.
- Fact: the integrity check took 5.5 s at the median while sharing the PC with three other replays.
- Fact: two gaps remain: old coverage gaps are not reported, and late edits to old closed bills are not seen.
- Recommendation: confirm the timings on the production server read-only before any pilot.

**10. Can the proposed number of screens handle it?**
- Fact: yes, locally. The proposed 11 screens (5 stations, Expo, supervisor, 2 runners, 2 management) at the Christmas rate answered with p95 0.32 s and no errors.
- Fact: at 5 times the rate with 11, 15 and 25 screens, the p95 stayed between 1.9 and 2.3 s, under the 5 s refresh, with no errors, rate-limit refusals, duplicates or missing work.
- Inferred: the Expo, runner and supervisor boards are the heaviest (up to about 0.9 MB a refresh at 5x). A production server should give the kitchen screens at least 6 free PHP workers.
- Inferred: these figures apply to this local PC and synthetic data only. Production capacity needs its own measurement.

**11. What should management change operationally?**
- Recommendation: confirm with the floor team how order3 staff send orders. On 186259 "print checker" was used and no kitchen order was written; staff should check that the kitchen received a ticket whenever they print a checker without a send.
- Recommendation: confirm the Gelato counter's direct-payment procedure (186154).
- Recommendation: note that Quinos does not log bill merges. The kitchen records follow the source bills, so audits should use the merge signature (guest check with a total, then closed at 0).
- Recommendation: decide whether zero-value packaging lines (Take Away Food at Rp 0) should go to a KDS printer at all.

**12. What software defects remain?**
- Fact: coverage gaps that started more than 24 hours earlier are not reported after collection resumes.
- Fact: late edits to bills closed outside the 200-id lookback are not detected.
- Fact: a kitchen writer stall longer than 300 s produces temporary false missing-record alerts (they clear by themselves).
- Fact, on the copy: an unassigned Gelato send where the printer #2 mapping lacked an effective time.
- Fact: report-page contrast and label issues, three slow report pages and dense 10 px tables (section 9).
- Possible cause (not a portal defect): the missing kitchen orders themselves (186259, 186108, 186094) originate in Quinos.

**13. Is the current design suitable for a controlled production observation-only pilot?**
- Inferred: technically yes, as observation only, subject to the conditions below. The collector and check reproduced the independent reconciliation exactly on the busiest day, survived outage, delay, restart and configuration change without losing or duplicating records, and never pushed a station action in Observation Only.
- Recommendation: before the pilot, complete the existing gates G1 to G3 and the Phase 2.3 server checklist. Measure on the production server read-only.
- Recommendation: decide how to treat the two reliability findings (old coverage gaps, late edits), either fixed in an approved phase or accepted as documented limits.
- Recommendation: decide the delay grace for writer stalls. Make sure the printer #2 station mapping covers the whole service day.
- Recommendation: management should treat pilot alerts as evidence for review, not as proof of a missed ticket.

---

## 11. Files

**Repository (this phase):**

- this document;
- the roadmap row and the testing.md row and evidence line;
- a cross-reference in [christmas-peak-validation-2026.md](christmas-peak-validation-2026.md).

No application code, test, migration, configuration or `.env` change.

**Evidence** (git-ignored), `storage/app/kitchen-acceptance/christmas-day-2026/`:

- `GFS-Christmas-Peak-Validation-2026-12-25.xlsx`: the management workbook, 17 sheets with 5 charts and conditional formatting. No formulas, identifiers stored as text, no names.
- `evidence/`: masked JSON.
  - Analysis, reconciliation summaries, bill timelines and the direct-payment evaluation.
  - Collector scenario and live replay summaries.
  - Load summaries and the integrity states.
  - Render and probe reports and the export scan.
- `screenshots/`: the 118 real-data screenshots (masked) and `report.json`.

The harnesses stayed in the session scratchpad. They are listed here so the runs can be repeated:

- `d25/part1.php`, `recon.php`, `analyse.py`, `bills.php`: import verification, reconciliation, analysis, bill timelines.
- `d25/live.php`: masked SQLite source and live replay.
- `keydiff.py`: natural-key comparison.
- `dp.php`: direct-payment evaluation.
- `realrender.php`, `leakwhich.php`: real-data render and leak scan.
- `workbook.php`: the workbook builder.
- `sim/peak25.py`, `sim/run25.sh`, `d25/orders25.php`: the Christmas-profile load.
