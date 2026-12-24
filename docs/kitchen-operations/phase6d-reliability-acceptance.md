# Phase 6D reliability acceptance: transfers, splits, orphans, incidents, configuration across outages, terminal clocks

Status: **implemented locally (2026-12-25), uncommitted, awaiting review.** Development only. This is the Phase 6D reliability acceptance work approved after the Christmas Eve validation ([christmas-peak-validation-2026.md](christmas-peak-validation-2026.md), findings P1–P7). Phase 7 has not started.

What was and was not done:

- **Where things ran.** Everything ran on isolated SQLite copies in the session scratchpad. The local Quinos copy (`db_gundaling`) was only read (`SELECT`); the harnesses refuse any other statement on it.
- **The populated application database** was not written, and no collector cycle or integrity check ran against it.
- **Not done:** no production access, no POS terminal or clock change, no printer or routing change, no physical printing, no database reset, no migration applied (`2026_12_31_000002` is still pending), no permission change, no `.env` change, no commit or push.

Contents:

1. Summary
2. Transfers, item transfers and table joins (P1, P2)
3. Quantity-aware split matching (P3)
4. Lines without a bill (P4)
5. Modifiers follow their parent (P5)
6. Incidents and bursts by event time (P6)
7. Configuration across a monitoring outage (P7)
8. Terminal clocks (Part E)
9. Bill 186154 (Part F)
10. Regression acceptance on 23 and 24 December (Part G)
11. Performance and verification (Part H)
12. Limitations and open items
13. Files

---

## 1. Summary

| # | Change | Result on the real 23–24 Dec data (isolated copies) |
|---|---|---|
| P1 | The parser reads "Transfer item X to SalesID n \| TBL t \| Invoice n" (activity type 0) and "Join table A with B", plus the Invoice/INV forms of the counted transfer. The original text is kept on every event | 24 Dec: 4 item transfers and 1 table join stored and related. A join is kept as ambiguous evidence only; it never confirms a move |
| P2 | Transfers between bills on the same table are resolved from bill ids, sales-line ids, activity records and quantities, not from table names | 186190/186168 → 186181: 0 missing, 0 duplicates, 0 group-short (before: 7 + 1 + 1) |
| P3 | Split matching conserves quantity: one kitchen record covers same-text lines on the bills it was split into, only when split evidence holds | Hot Tea Markisa 2 = 1 + 1, Singkong Goreng 3 = 2 + 1, Tasak Telu: linked, quantity conserved. An uncertain relation stays a candidate |
| P4 | A line with no identifiable bill becomes `TXN_SALES_LINE_ORPHANED` (not assessable), never a missing kitchen send | 2 lines (exceptions 91, 92) reclassified; preserved with their evidence |
| P5 | A modifier follows its parent: moved, split or missing with it. A modifier's own group can still show a genuine modifier discrepancy | 0 separate modifier alerts where the parent explains them; 186108's Steak Condiment is counted in its bill incident |
| P6 | Missing-record incidents are grouped per bill by event time (corrected only where the terminal offset is measured); bursts likewise; lines found in one cycle but saved hours apart are not one burst | 3 bill incidents (186094, 186108, 186154); 0 catch-up bursts (before: 3, all "23:35–23:35") |
| P7 | A printer configuration is not taken as confirmed across a monitoring outage when a Back Office save inside the outage may have changed it | No 23–24 Dec line was affected (0 findings). Covered by 7 synthetic tests |
| E | Terminal clock offsets measured from the activity-log write order; a System Health section compares terminals | order3 −570 s (measured, ±14 s); order4 −709 s (bounded, ±104 s) on 23 Dec. Analytics were already safe (section 8) |
| F | Bill 186154 compared with every 23–24 Dec gelato line and with the Quinos 7 code | No POS checkout path saves new order lines without calling the kitchen send. The cause stays undetermined; no gelato exclusion |
| G | Re-validation of 23 and 24 Dec on isolated copies | 13 of 13 lines the independent reconciliation finds missing are reported, and nothing else is reported as missing (section 10) |

**Rates, verified** (section 10.4): 23 Dec 9 of 434 assessable lines (2.07%); 24 Dec 4 of 496 (0.81%). Split into parent items, modifiers and bills below.

---

## 2. Transfers, item transfers and table joins (P1, P2)

**Forms recognised** (`ActivityLogParser`; every stored event keeps `description_raw`):

| Quinos text (activity type) | Stored as | Used as |
|---|---|---|
| "Transfer N item to SalesID x from …" (2) | `transfer`, quantity N, source = the row's bill | Counted, partial transfer evidence |
| "Transfer N item to TBL t / # n from …" (2) | `transfer`, target table | Same; the target bill is resolved, not assumed |
| "Transfer N item to Invoice n / INV n from …" (2) | `transfer`, `target_invoice_id` | An invoice id is never used as a bill id |
| "Transfer item X to SalesID n \| TBL t \| Invoice n" (0) | `transfer_item`, target bill n, no quantity | Whole-line transfer evidence (Quinos moves the line) |
| "Join table A with B" | `join_table` | **Ambiguous evidence only.** It is shown in investigations as "Table join (activity log, ambiguous)" and never confirms a move |

Variants seen in the local data: type-2 counted transfers (7 on 23 Dec, 25 on 24 Dec); type-0 item transfers (4, all 24 Dec); joins (1, 24 Dec). The Invoice/INV form is supported but was not observed on 22–24 Dec.

**Bill relations** (`ActivitySync`): an item transfer relates its source and target bills (`transfer_item`, evidence `activity_log`); a join relates its bills as `join_table`. When the target bill is not identified, the relation is stored with a null target and investigations label it "uncertain: target bill not identified".

**Same-table transfers (P2).** "to TBL A15 from TBL A15" names no bill. The matcher no longer relies on the table: a kitchen record on a bill is linked to a line on another bill only with bill-id evidence (an `ar_remark` naming the origin, a bill relation, or an activity transfer of that item and quantity), the same description and quantity, and, for identical items, the modifier signature. The timing is taken from the last modifier when a gelato line was keyed before its flavours (`timed_from_last_modifier`).

---

## 3. Quantity-aware split matching (P3)

A split part keeps the original line's created second and terminal. The matcher's split pass links one kitchen record to several same-text lines on the bills it was split into when:

- the parts' quantities add up exactly to the record's quantity (`split_quantity_conserved`);
- each part has the same origin second and terminal;
- split evidence holds: an `ar_remark`, a bill relation or an activity transfer.

Multi-hop transfers are followed through the relations (24 Dec: Singkong Goreng 186192 → 186198 → 186201; Hot Tea Markisa from 186148, one portion via 186159 to 186207). A partly voided line counts its remaining quantity. Without split evidence, or when the quantities do not conserve, nothing is linked: the line stays a candidate or a finding.

Cases covered by tests: full and partial transfers, one item split across bills, several identical items, different quantities, transfer then void, modifiers and instructions, multi-hop (`ChristmasEveRegressionTest`, `BillMovementTest`, `CollectorMatchingTest`).

---

## 4. Lines without a bill (P4)

A sales line whose bill id is 0 (Quinos wrote `sales_id = 0`), or whose bill was never observed, is classified `TXN_SALES_LINE_ORPHANED`: "Sales line without an identifiable bill". It is preserved with its terminal, time, item, quantity and routing, and never becomes a missing kitchen send.

The orphan rule runs **after** every other gate (no routing, grace, exclusions, short group, voids, coverage, evidence pending). An earlier placement raised 57 orphans on the 24 Dec copy, 55 of them historical lines outside monitoring; with the gates first it raises exactly the 2 real ones.

On 24 Dec: Chocolate Brownie (1409201) and Take Away Cold Drink (1409203), keyed on order3 at 11:36:37–39 and re-keyed on 186151.

---

## 5. Modifiers follow their parent (P5)

- A modifier group whose parent is linked, moved, split or missing takes the outcome `follows_parent`. It raises no exception of its own; the parent's exception lists the modifiers (`details.modifiers`, with `routed_to_kds`).
- A modifier routed to a Kitchen Display printer whose parent is missing is a missing kitchen line too. It is counted in the bill incident ("+1 modifier"), not as a separate alert.
- A genuine modifier discrepancy (the parent observed, its modifier group short) is still reported on its own.
- A short parent group whose missing lines all have possible-move candidates on another bill raises the move candidates instead of a group-short (`short_group_move_candidate`).

---

## 6. Incidents and bursts by event time (P6)

**Event time.** Each finding's time is its source time (the terminal clock), corrected to the reference terminal only when that terminal's offset on that day is `measured` (section 8). Every incident and burst keeps, per line: the source time, the first observation, the corrected time (or "not corrected"), the offset and its confidence.

**Bill incidents** (`BILL_INCIDENT`). Missing-record findings on one bill that happened within 30 minutes of one another become one incident. The incident page shows the items, their modifiers and the save batches. Rules:

- a new incident needs two findings that still hold;
- two incidents on the same bill 45 minutes apart stay separate;
- resolving an incident changes none of its children; each line keeps its own finding, evidence and status;
- the title shows terminal times (as Quinos and the POS show them); the summary adds the one-clock range when a time was corrected.

**Bursts.** More than 10 findings of one code within 15 minutes of **event time** form a burst. Lines found in the same cycle but saved hours apart are not a burst (the catch-up case). Historical imports therefore no longer fold into one "23:35–23:35" burst.

---

## 7. Configuration across a monitoring outage (P7)

`ExpectedRouting` keeps its evidence classes; no second engine was added. It now distinguishes, and the exception page shows (`across_outage`):

| Shown as | Meaning |
|---|---|
| Last confirmed configuration | The configuration read before the outage |
| Back Office save | A save logged in the activity log. **Not proof that a terminal loaded it** |
| First observed new configuration | The first read after the outage that shows the change |
| Routing evidence | Kitchen records showing which configuration a terminal actually used |
| Effective configuration | Earlier (inferred from kitchen records), or **unknown** |

Cases:

- **(a)** An item or printer was saved inside an outage at or before the send, and the change was first observed at the end of a later outage with no save in between. The send's expectation is no longer confirmed: `TXN_EXPECTED_NOT_OBSERVED` becomes `TXN_POSSIBLE_NOT_OBSERVED`, with an uncertain `CONFIG_ACROSS_OUTAGE` finding. If kitchen records show the terminal still routing the earlier way, the finding is inferred and the line stays probable.
- **(b)** A change first observed at the end of an outage is dated by the last save inside the outage (or by its first observation); until a terminal is shown to use it, the earlier routing is labelled "last confirmed routing … terminal not yet shown to use the change".
- **(c)** An entity saved two or more times inside one outage, the first save at or before the send: the effective configuration is unknown.

A logged save before the change, or a terminal shown to adopt the change, keeps the line confirmed. Genuine possible failures are not hidden: they become possible or probable, never cleared.

**On the real data** no 23–24 Dec line meets (a)–(c): the #17 change on 23 Dec at 21:44 is logged before its observation. Behaviour is covered by `ConfigAcrossOutageTest` (7 tests). As a negative control, the same tests against the previous `ExpectedRouting` fail the 4 outage cases and pass the 3 controls.

---

## 8. Terminal clocks (Part E)

**Method** (`TerminalOffsets`). Quinos writes activity-log ids in commit order, while each row carries its terminal's clock. For consecutive rows i < j from terminals A and B, `offset_B − offset_A ≤ s_j − s_i`. Many such pairs bound each terminal's offset relative to a reference terminal (the busiest one). Confidence:

- **measured:** range ≤ 120 s, with at least 5 pairs each way;
- **bounded:** both bounds, but wider or with fewer pairs;
- **one_sided**, **inconsistent** or **unknown** otherwise.

Times are corrected only when the offset is measured.

**23 Dec** (reference: the cashier DESKTOP-5UKMNV6; 116 activity rows on the live copy, 122 on the combined copy, with the same offsets):

| Terminal | Offset | Range | Pairs below / above | Confidence |
|---|---|---|---|---|
| order3 | −570 s | −584 … −556 | 75 / 6 | measured |
| order4 | −709 s | −812 … −605 | 68 / 10 | bounded |
| order2 | −79 s | −340 … +183 | 42 / 1 | bounded |
| DESKTOP-5II0SE4 | −9 s | −17 … 0 | 68 / 18 | measured |

These agree with the earlier independent estimate from consecutive sales-line ids (order2 178–182 s, order3 566–568 s, order4 734–741 s behind the cashier). The activity log alone gives a wider band for order2 and order4 on this day: they log fewer activity rows.

**Effect review:**

| Area | Effect | Protection |
|---|---|---|
| Matching | Kitchen and sales times come from the same terminal (Quinos sends from the terminal that saves), so the offset cancels. Moved lines keep their original terminal and time | No change needed. The historical move tolerance (900 s) exceeds the largest offset (≈ 741 s) |
| Transfers | Activity rows are written by the acting terminal; ordering uses ids, not times | No change needed |
| Missing detection | Grace is measured from the portal's first observation, not the terminal time | No change needed |
| Bursts and incidents | Cross-terminal grouping would merge or split wrongly by up to 12 minutes | Corrected times only where measured (P6) |
| Acknowledgement and preparation | T2+ use portal timestamps only | Unaffected |
| Analytics T1 (send → portal) | Compares a terminal time with a portal time | Already counted only with a known collector bound within tolerance (`clock_unverified` otherwise); negative intervals are excluded, never clamped (`negative_interval`) |

**System Health** now has "Terminal clocks compared": per terminal the offset, range, pairs, rows, confidence and the collector bound against the portal clock, for a chosen date. Nothing is written; no POS clock, Windows setting or Quinos time is changed.

**Recommendation (operational, unchanged):** synchronise order2, order3 and order4 to the cashier. The portal does not need it to stay correct, but it removes the uncertainty for order2 and order4.

---

## 9. Bill 186154 (Part F)

**Facts.**

- **Bill:** HALL B02, dine-in; opened on order3; the first send (#668, 11:45:36) was normal.
- **12:46:25** "POS Back Button in order view" (cashier DESKTOP-5UKMNV6).
- **12:46:46** "Void before done" of 1 Gelato Flavours - 120 Gr.
- **12:46:47–52** Gelato Flavours - 45K ×1 and Gelato Flavours - 120 Gr ×1 keyed at the cashier, each with flavours and a T.Skip. Expected on BILL PRINTER (#2, Kitchen Display).
- **12:47:00** Print guest check.
- **12:47:35** QRIS payment.
- No kitchen record for these lines; no reprint.

**Comparison with every comparable 23–24 Dec gelato line** (103 gelato-routed lines, 102 keyed at the cashier):

| | 23 Dec | 24 Dec |
|---|---|---|
| Cashier gelato lines | 40 | 62 |
| With a kitchen record | 40 | 45 |
| Without, explained by a move, transfer or move candidate | 0 | 15 (186141, 186181, 186205 and others) |
| Without, unexplained | 0 | 2 (186154) |

- Quick payments: 23 Dec had cashier gelato paid 3–50 s after keying, all sent. On 24 Dec about 30 bills were paid within 120 s; 186154 is the only one with an unsent line.
- Of the 48 cashier gelato bills not involved in a move, 44 had every line sent.
- The cashier sent gelato at 12:25:47 (186160, paid 2 s later) and again from 14:24.
- Back-button and void-before-done sequences also occur on bills where everything was sent (186144, 186166, 186074).
- T.Skip is on every gelato line, so it does not distinguish 186154.

**Quinos 7 code** (bytecode of the installed `Quinos7.jar`, read with `javap` from a copy; the installation was not touched):

- `SalesService.save(Sales, Employee, boolean, boolean)` saves the bill, then calls `KitchenOrderService.send` unconditionally. The flags gate only stock consumption. Every `save` overload delegates to it.
- Callers that save: close (print on close), `OrderController.doPay` (pay, then save), done, void.
- Paths that save without a send:
  - `saveCheck` (used only by the bill-split screen);
  - `SalesImportService` (import, close fix).

  Neither is a checkout path.
- `doGuestCheck` only logs "Print guest check"; it saves nothing.
- `doBack` with unsaved lines writes VoidOrder rows and logs the back button; it does not save.
- `KitchenOrderService.send` writes a kitchen order only when a line has a non-empty Kitchen Display printer list. That list comes from the terminal's cached item and printer configuration.

**Conclusion.** No POS checkout path saves new order lines without calling the kitchen send. Remaining code-level possibilities, which the data cannot tell apart:

1. the cashier's cached configuration gave the gelato items no Kitchen Display printer at that moment (printer #2 is inactive but a KDS printer; gelato routing changed during the 22–24 Dec outages);
2. an exception inside the send after the bill was saved (whether the save and the send share a transaction was not verified).

The earlier statement in the Christmas validation, "saved through the guest-check print without a kitchen send", is **withdrawn**: the guest check does not save. **The operational cause is not classified** (neither intentional nor technical). No gelato exclusion was added. The portal reports the two portions as expected-not-observed with their two T.Skip modifiers, under one bill incident, with no cause wording.

**Business clarification (25 Dec 2026).** The cashier may take payment for Gelato directly, without a separate Send Order; this is accepted operational behaviour for now. The original transaction and kitchen evidence are kept, the finding stays open for investigation, it is not a confirmed printer failure, Gelato is not excluded and the Gelato Bar stays in Observation Only. T.Skip is not taken as evidence of a skipped send. The portal now annotates such findings "Consistent with accepted direct payment" without resolving them ([phase6d-privacy-p8.md](phase6d-privacy-p8.md), section 6).

---

## 10. Regression acceptance on 23 and 24 December (Part G)

### 10.1 Runs (isolated copies)

| Run | Seed | What | Clock |
|---|---|---|---|
| `r/base` | live copy, 24 Dec 12:20 | 24 Dec catch-up and check with the **previous** code | 24 Dec 23:30 + cycles |
| `r/p6d2` | same | Same with the new code | same |
| `r/g23-live2` | live copy | 23 Dec bills rematched (71 bills, 421 kitchen lines) with the new matcher, then 2 checks | 24 Dec 12:30 |
| `r/g-both` | `r/p6d2` result | 23 Dec rematch on top of the 24 Dec run: the combined final state | 24 Dec 23:45 |

Every run: app connection = the copy, other connections blocked, 0 Quinos writes (the harness throws on any non-`SELECT`).

### 10.2 Required bills

| Bill | Required | Result (`r/g-both`) |
|---|---|---|
| 186108 | 7 probable missing kitchen lines | 6 item findings (4 lines, Gundaling Farm Steak 1 of 2, Mushroom Cream Soup 1 of 2) + Steak Condiment following its parent. Incident: "6 items without a kitchen record (+1 modifier)". The Condiment's old separate finding (49) auto-cleared ("follows_parent") |
| 186094 | 2 probable missing kitchen lines | 2 probable (Avocado Mouse, Sliced Pineapple Cake), one incident |
| 186101 | No false short-group | Take Away Food group matched; 0 open exceptions |
| 186078 | Consistent possible-move explanation | 2 `TXN_UNLOGGED_MOVE_CANDIDATE` from 186076 (Iced and Hot Cinnamon Coffee); the 2 unlinked records on 186076 auto-cleared as "now reported with a sales line on another bill". Nothing linked automatically |
| 185729 | No unsupported duplicate | Duplicate 47 auto-cleared ("a duplicate needs positive evidence"); the 2 Take Away Food records stay unlinked, reported one by one |
| 186154 | Correct missing-send evidence, cause uncertain | 2 expected-not-observed + 2 T.Skip in one incident ("+2 modifiers"); no cause wording |

Also cleared for lack of positive evidence: duplicate 1 (183828, 22 Dec) and duplicate 51 (186135, where a logged transfer explains the second record).

### 10.3 The 15 original 24 Dec missing-record exceptions

Original classification: all 15 were `TXN_EXPECTED_NOT_OBSERVED` (`r/base`, previous code).

| Bill | Item (sales line) | Root cause | Corrected classification | Supporting evidence | Remaining uncertainty |
|---|---|---|---|---|---|
| none (0) | Chocolate Brownie (1409201) | Quinos wrote `sales_id = 0`; the line was re-keyed on 186151 | `TXN_SALES_LINE_ORPHANED` (not assessable) | Bill id 0; same item, terminal and minute on 186151 | Which bill it belonged to |
| none (0) | Take Away Cold Drink (1409203) | Same | `TXN_SALES_LINE_ORPHANED` | Same | Same |
| 186207 | Hot Tea Markisa (1409279) | Split of a 2-portion record across bills, multi-hop (186148, then 186159 → 186207); not quantity-aware before | Linked to kitchen line 1073 (split) | Record qty 2 = 1 + 1; same origin second and terminal; activity transfer (12:21:26) and item transfer (17:05:55) | None material |
| 186166 | Hot Tea Markisa (1409368) | Other half of the same split | Linked to 1073 (split) | `ar_remark` naming 186148; quantity conserved | None material |
| 186154 | Gelato Flavours - 45K (1409319) | No kitchen record | **Expected, not observed** (incident with its T.Skip) | No record on any bill; no move candidate; normal send earlier on the bill | Operational cause (section 9) |
| 186154 | Gelato Flavours - 120 Gr (1409323) | Same | **Expected, not observed** | Same | Same |
| 186181 | Gelato Flavours - 120 Gr (1409389) | Moved from 186168 (logged transfer, same table); the line was timed from its creation, not from its last flavour | Linked to 1136 on 186168 (`timed_from_last_modifier`) | Activity transfer 16:01:44; `ar_remark`; same item and quantity | None material |
| 186181 | Gelato Flavours - 120 Gr (1409588) | Six identical gelato lines moved from 186190 without an item transfer log | Linked to 1262 on 186190 (modifier signature) | `ar_remark`; same flavours (modifier signature); same quantity | Which of the six identical records is which: the reconciliation pairs them in time order, the portal by flavours. Both account for all six |
| 186181 | Gelato Flavours - 120 Gr (1409592) | Same | Linked to 1264 (signature) | Same | Same |
| 186181 | Gelato Flavours - 120 Gr (1409599) | Same | Linked to 1268 (signature) | Same | Same |
| 186181 | Gelato Flavours - 120 Gr (1409603) | Same | Linked to 1271 (signature) | Same | Same |
| 186181 | Gelato Flavours - 120 Gr (1409607) | Same | Linked to 1274 (signature) | Same | Same |
| 186181 | Gelato Flavours - 120 Gr (1409611) | Same | Linked to 1276 (last remaining; no signature) | `ar_remark`; same item and quantity | Same |
| 186181 | Singkong Goreng ×2 (1409641) | 3-portion record split 2 + 1, multi-hop (186192 → 186198 → 186201) | Linked to 1293 (split) | Record qty 3 = 2 + 1; activity transfers 16:19:28 and 16:24:13; item transfer 16:20:38 | None material |
| 186201 | Singkong Goreng ×1 (1409689) | Other part of the split | Linked to 1293 (split) | Same | None material |

The 7 further 24 Dec findings of the previous code: their lines are now linked, follow their parent or are move candidates. These were group-short 116, 117, 119–122 and duplicate 118 (8 T.Skip records for 1 line on 186190).

### 10.4 Rates, verified

The reference is the independent reconciliation `recon.php` (scratchpad), written separately from the portal and read-only on Quinos.

**Denominator: assessable lines.** These are type-1 sales lines of the day that have an expected Kitchen Display printer or a kitchen record. Lines without a bill are excluded; modifiers count as lines. No type-1 line on either day had a void quantity, so no void exclusion applied. Excluded from the outcomes were 68 and 73 instruction lines (type 3) plus 1 and 3 type-2 lines.

| Day | Assessable | Composition | Missing | Rate |
|---|---|---|---|---|
| 23 Dec | 434 | 403 as expected + 16 other route + 4 carried in parent record + 2 on merged source bill + 9 missing | 9 | **2.07%** (doc: 2.1%) |
| 24 Dec | 496 | 455 as expected + 34 on merged source bill + 3 split quantity + 4 missing (2 lines without a bill excluded) | 4 | **0.81%** (doc: 0.8%) |

**Kept separate:**

| Day | Missing parent items | Missing modifiers | Affected bills |
|---|---|---|---|
| 23 Dec | 8 of 381 (2.10%); 10 of 465 portions | 1 of 53 (1.89%): Steak Condiment | 2 of 67 (2.99%): 186108, 186094 |
| 24 Dec | 2 of 425 (0.47%); 2 of 543 portions | 2 of 71 (2.82%): both T.Skip | 1 of 72 (1.39%): 186154 |

### 10.5 True and false positives

The unit is the missing kitchen line, compared with the reconciliation.

| | Previous code | New code |
|---|---|---|
| 23 Dec TP / FP / FN | 9 / 0 / 0, plus 2 unsupported duplicates (47, 51) | 9 / 0 / 0; duplicates 0 |
| 24 Dec TP / FP / FN | 2 / 13 / 2 (the two T.Skip were not reported), plus 6 group-short findings (all FP, counted as one claim each) and 1 FP duplicate | 4 / 0 / 0 (2 parents + 2 modifiers in the incident) |
| 24 Dec unresolved (not counted either way) | — | 2 orphaned lines; 19 move candidates (8 bills); 4 low-confidence links (186200 → 186201, same table) |
| Precision / recall, both days | 11 of 30 claims (37%) / 11 of 13 (85%) | 13 of 13 (100%) / 13 of 13 (100%) |

**How far these figures go:**

- **Not ground truth.** The reconciliation is an independent heuristic, not a kitchen-confirmed record of what was prepared. Whether paper printed is not observable.
- **Small sample.** With 13 positives over two days, 100% is a point estimate, not a guarantee.
- **How FP fell.** No valid incident was suppressed: every former false positive was resolved by positive evidence (a split, a transfer, a signature, a missing bill id), not by a threshold. Move candidates and low-confidence links stay visible for review.

---

## 11. Performance and verification (Part H)

**24 Dec catch-up** (19 vs 17 cycles; the 2 extra empty cycles add about 104 queries):

| Metric | Previous code (`r/base`) | New code (`r/p6d2`) |
|---|---|---|
| Wall time | 7,893 ms | 7,839 ms |
| App queries | 1,761 | 2,106 |
| Quinos queries | 217 | 279 |
| Peak memory | 47.1 MB | 43.2 MB |
| Longest transaction | 4,846 ms | 2,775 ms |
| Check 1 (first) | 4,094 ms, 1,937 queries | 3,794 ms, 1,260 queries |
| Check 2 (steady) | 3,507 ms, 932 queries | 3,478 ms, 758 queries |

**23 Dec rematch** (71 bills, 421 kitchen lines, 418 linked, 0 ambiguous, 3 unlinked): 476 ms, 71 queries, 27.7 MB peak, 0 Quinos queries. The checks on the combined copy took 3.7 s and 0.84k queries each, with a 68.6 MB peak.

**Verification:**

| Check | Result |
|---|---|
| Full suite | **1,097 tests (1,096 passed, 1 optional skip), 27,684 assertions, 6 min 8 s** (6D baseline 1,078; +19 new tests), after every change above |
| Simulator (`kitchen:simulate verify`) | 169 checks, 0 failed (37 s) |
| Analytics simulator | 57 checks, 0 failed |
| Incremental replay, default batches (`r/n-default`) vs quarter batches (`r/p6d2`) | Identical by Quinos key: 14,329 sales lines, 1,736 bills, 796 orders, 1,437 kitchen lines, 1,700 links, 1,454 work items, 146 relations, 133 groups; the same 98 open exceptions by code and bill. Row ids differ only by insertion order |
| Replay with a failing cycle (`fault=sales:300`) | One cycle failed and rolled back, the next completed. Result equal to `r/p6d2` apart from the coverage start (20 s later, reason "unknown") and the incident-title fix below |
| Replay across a restart (2 cycles, then a new process) | Equal to `r/p6d2` apart from the check-run ids and the incident-title fix |
| Missing Records export (23–24 Dec) vs exceptions | 32 workbook rows = 32 exceptions by reference and status (31 open + 1 auto-cleared, the Steak Condiment). Bill incidents are not rows, so no line is counted twice. Q6 = 1 bill (186154); uncertain = 8 bills |
| Pages and exports on a masked copy of the final state | 40 pages and 21 workbooks answered 200; 0 formulas; 0 paper claims; 0 queries outside the copy; refusals unchanged (403/403/404/403/403, over-31-days redirected with a message). Slowest: routing matrix 1.77 s, routing 1.66 s, investigation 186176 1.38 s |
| Browser regression | 22 headless Edge screenshots (incident 186108 and 186154, an orphaned line, Health clocks, investigation 186181, Exception Centre; 1440 and 390 px; light and dark): 0 page or content overflow |
| Asset build | `npm run build` passed |

**Fixes made during verification:**
- **Incident title clock.** The 186094 title showed the corrected time 14:04 while Quinos shows 13:54. The title now uses terminal times; the summary adds the one-clock range, and `details` keeps `source_from`/`source_to` and `event_from`/`event_to`.
- **Join row label.** An investigation's activity row for "Join table" was labelled confirmed (the row exists). It is now uncertain, with the reason. A regression assertion was added to `ChristmasEveRegressionTest`.

---

## 12. Limitations and open items

- **P8 (privacy): implemented 25 Dec 2026, see [phase6d-privacy-p8.md](phase6d-privacy-p8.md).** The original finding, for the record:
  - **What:** Quinos writes the transfer remark ("Trans from TBL … by <employee>", "TRNS FROM <table>by <employee>") into a sales line's remark and, on some transfer-copied lines, into its `department` field.
  - **Extent:** 19 sales lines from 5–24 Dec (13 distinct values) have it in `department`.
  - **Where it shows:** the Analytics department filter, the routing page's department list, and the investigation pages that show the line remark.
  - **Not affected:** exports (their only name matches are the synthetic reviewer accounts).
  - **Status:** present in the earlier Christmas copy as well, so not introduced here. The earlier Christmas statement "no real staff or customer name appears" holds for the workbooks only.
  - **Proposal (for review):** strip the `by …` suffix on display, and do not offer transfer-remark text as a department. *Implemented as whole-template recognition (never a broad "by" removal), with the sender field also removed from ordinary views.*

- **Not ground truth.** The 13 true positives are compared with an independent reconciliation, not with kitchen staff confirmation.
- **186154** cause undetermined (section 9). Two possibilities remain, cached configuration or a send exception; neither can be checked without terminal logs.
- **Clocks.** order2 and order4 offsets are only bounded from the activity log on 23 Dec, so their times are not corrected. Incidents across those terminals keep terminal times.
- **P7** is verified on synthetic data only; no real outage case occurred on 23–24 Dec.
- **186181 identical gelato pairing** depends on the modifier signature. The reconciliation pairs differently; both account for all lines.
- **Migration** `2026_12_31_000002` is still pending; nothing in this work needs it.
- **Phase 7** not started; MariaDB benchmarks from 6D are still outstanding.

---

## 13. Files

| Kind | Files |
|---|---|
| Parser, sync, repositories | `ActivityLogParser`, `ActivitySync`, `ActivityEventRepository`, `SalesSnapshotRepository` |
| Matching | `KitchenLineMatcher` (split, signature, children, `follows_parent`, external links, follow-up rematch) |
| Exceptions | `IntegrityChecker` (P4, P5, P7 findings, `groupMoveCandidates`), `ExceptionRecorder` (`groupBursts`, `groupBillIncidents`), `ExceptionCatalogue` (`TXN_SALES_LINE_ORPHANED`, `BILL_INCIDENT`) |
| Routing | `ExpectedRouting` (P7 cases a–c, `across_outage`) |
| Clocks | `app/Services/Kitchen/Clock/TerminalOffsets.php` (new); `HealthController`, `kitchen/health.blade.php` (Terminal clocks compared) |
| Investigation | `OrderInvestigation::movements()` (item transfer, table join labels) |
| Views | `kitchen/exceptions/show.blade.php` (incident items, modifiers, save batches, "(no longer holds)") |
| Tests | `ChristmasEveRegressionTest` (3), `ConfigAcrossOutageTest` (7), `IncidentGroupingTest` (4), `TerminalOffsetsTest` (4), `KitchenParsingTest` (+1), `RealFixtureRegressionTest` (186108/186094 updated) |
| Fixtures | `tests/Fixtures/kitchen-real/xmas-eve-transfers.json` (16 bills), `xmas-eve-186154.json`, `xmas-eve-orphans.json`. All anonymised, with terminals CASHIER-1, BACKOFFICE-1 and TERMINAL-1 |
| Evidence | `docs/kitchen-operations/evidence/phase6d-fixture-extractor.php` (read-only fixture extractor) |
| Scratchpad (not in the repository) | `h.php`, `h2.php` (isolated catch-up and rematch harnesses), `recon.php`, `recon.py`, `trace15.py`, `r/` (copies and `run.json`) |
