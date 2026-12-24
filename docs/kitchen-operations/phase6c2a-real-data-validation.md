# Phase 6C.2A: Real Quinos data validation (23 Dec 2026)

Status: findings for review. Nothing has been fixed. No application code, configuration, migration, permission or `.env` file was changed in this phase. Phase 6C.3 has not started, and the MariaDB benchmark database has not been created.

Evidence: [evidence/phase6c2a-real-data-validation/journeys.md](evidence/phase6c2a-real-data-validation/journeys.md) holds the full chronological journey of 13 real bills.

Times are WIB unless they are marked "DB clock" (the local MariaDB clock runs one hour ahead) or "terminal clock". Each Quinos terminal stamps rows with its own clock. Counted from commit order:

- `order3` and `order4` run about 9–13 minutes behind `DESKTOP-5UKMNV6`;
- `order2` runs about 2.5 minutes behind;
- `DESKTOP-5UKMNV6` is close to real time.

---

## 1. Executive summary

- **The import is safe to study and has not disturbed the collector's evidence.**
  - The local `db_gundaling` connection is local, SELECT-only and read-only.
  - The import covers kitchen records from 15 Oct to 23 Dec 2026 (Kitchen Display day: 09:56–18:35) and sales lines to 19:22.
  - The application's collector stopped at 22 Dec 15:32. All 347 kitchen orders, 348 kitchen lines, 5,807 sales lines and 642 bills it had already recorded hash identically in the new import, so the replacement changed none of that evidence.
- **Kitchen Display was effectively on for every terminal from opening on 23 Dec.**
  - The five Kitchen Display flags were switched on at 22 Dec 23:03 (Back Office, DESKTOP-5UKMNV6).
  - The first kitchen record is at 09:56:30. No routed sale on any terminal came before its terminal's first kitchen record.
  - So every routed sale of 23 Dec can be judged. No sale *before* 23 Dec can be: those were not missing, Kitchen Display was off.
- **Configuration is close to the intended four stations, with two leftovers and one surprise.**
  - KITCHEN PRINTER (#1), PIZZA PRINTER (#12), BAR PRINTER (#5) and `cake printer ` (#14, lowercase with a trailing space) all produce kitchen records.
  - The surprise: **BILL PRINTER (#2) is also Kitchen Display = 1** (while inactive) and produced 86 kitchen lines (gelato and merchandise).
  - The leftover: legacy **asian printer (#17) is still Kitchen Display = 1** and still in the item slots of 25 items. It produced 16 kitchen lines, always together with KITCHEN PRINTER. Western Printer (#16) produced nothing.
- **Reconciliation is very clean.**
  - Of 590 sales lines, 434 are routed. 419 of the 421 kitchen lines pair with a sales line, with no duplicates and no ambiguous pairings.
  - After removing three explained artefacts, **9 routed sales lines on 2 bills never produced a kitchen record**:
    - bill 186108: 7 lines, followed by a reprint request;
    - bill 186094: 2 cake lines.
  - Both happened in the same real-time window, about 14:03–14:05.
- **The Quinos bytecode and the activity log show that these lines were saved but never sent to Kitchen Display.** This matches the "paper ticket did not come out" complaint pattern: Quinos prints paper only after a successful kitchen send. The underlying cause (an exception inside Quinos' send) cannot be proven from the database.
- **Run live, the collector and checker detect both misses correctly. Started as-is from today's stopped state, they do not.**
  - A time-ordered replay of the day through the real collector and `kitchen:check` (in isolated SQLite) raised the right exceptions for both bills and linked the reprint to bill 186108.
  - Resuming the stopped collector as it stands attributes the 22 Dec config (Kitchen Display off) to every 23 Dec send. That produced 402 false routing warnings and 293 false expo warnings, and **missed both real problems**. This is the top-ranked fix (section 11).
- **Data sufficiency: today's data is enough to validate routing and matching, but not enough to tune exception noise or to accept the module for a peak.** Section 12 lists further backups: a complete day after the configuration clean-up, Christmas Eve / Christmas Day, and a weekend.

---

## 2. Environment and import verification (item 1)

| Check | Result |
|---|---|
| Connection used | `reports_mysql`, 127.0.0.1:3306, database `db_gundaling`, MariaDB 10.5.6, account `gfs_read@localhost` |
| Privileges | Global USAGE, plus SELECT on `db_gundaling` only. Every script session also ran `SET SESSION TRANSACTION READ ONLY`. |
| `.env` note | `DB_REPORTS_USERNAME` appears twice (root, then gfs_read). The later value wins and resolves to gfs_read. Reported only; `.env` was not touched. |
| Production | No production host was contacted. The scripts refuse any host that is not local. |
| Import time | Table UPDATE_TIME about 20:56 DB clock (≈ 19:56 WIB) |

**Period covered**

| Source | Rows | Latest |
|---|---|---|
| `tbl_sales` | 186,139 bills | created 2026-12-23 18:34:11; 0 open bills; every 23 Dec bill has business date 2026-12-23 09:51:34 |
| `tbl_sales_lines` | max id 1,409,106 | created 19:22:33 |
| `tbl_kitchen_orders` | 641 (ids 1–641) | 2026-10-15 → 2026-12-23 18:35:12; 23 Dec = 119 orders (ids 523–641) |
| `tbl_kitchen_order_lines` | 948 | 23 Dec = 421 lines (ids 528–948); none completed |
| `tbl_activity_logs` | max id 1,095,008 | 19:22:03 |
| `tbl_void_orders` | — | 18:35:04 |

Before 23 Dec, kitchen records were about 10 orders a day, all on asian printer. That was the previous implementation.

**Collector state in the application database (read only)**

| Item | Value |
|---|---|
| Last cycle | 2026-12-22 15:32:20 (stopped since) |
| Watermarks | kitchen_orders 347, kitchen_lines 348, sales_lines 1,400,281, activity_logs 1,089,628 |
| Coverage | periods 11–15 open (`covered_to` null) |

**Does the replacement affect evidence?** I recomputed each stored row hash from the new import, read only, and compared it with the stored snapshot:

| Snapshot | Compared | Changed |
|---|---|---|
| Kitchen orders | 347 | 0 |
| Kitchen lines | 348 | 0 |
| Sales lines | 5,807 | 0 |
| Bills | 642 | 0 (legacy hash) |

- The backup replacement did not alter any row the portal had already recorded. No collector data was reset or modified.
- One side effect to expect: once the collector runs again with the business-date column (6C.1A), all 642 bills will write one history row each on re-read, because the hash input now includes the business date. This is expected, not evidence tampering.

---

## 3. Printer configuration (item 2)

**Kitchen Display and active printers**

| id | Name (exact) | Kitchen Display | Active | Other flags | Kitchen lines on 23 Dec | Role |
|---|---|---|---|---|---|---|
| 1 | `KITCHEN PRINTER` | 1 | 1 | orderNo=1 | 158 | **Station: Kitchen** |
| 12 | `PIZZA PRINTER` | 1 | 1 | — | 30 | **Station: Pizza** |
| 5 | `BAR PRINTER` | 1 | 1 | — | 147 | **Station: Bar** |
| 14 | `cake printer ` (lowercase, **trailing space**) | 1 | 1 | — | 13 | **Station: Cake** |
| 2 | `BILL PRINTER` | **1** | 0 | slot 1 of 87 items (gelato, merchandise) | **86** | Unexpected fifth Kitchen Display printer |
| 17 | `asian printer` | **1** | 0 | expo=1, orderNo=1, label=1, host/port DESKTOP-5II0SE4:3000, bumper printer 1 | **16** | Legacy, still routing |
| 16 | `Western Printer` | 0 | 0 | shares path `ppizza` with PIZZA PRINTER | 0 | Legacy, silent |

**Ambiguous names and duplicates**

- `BILL PRINTER` is a substring of `BILL PRINTER 2` (#9). This matters because Quinos stores the station as concatenated printer names.
- `cake printer ` has a trailing space, and it appears in the station string as `cake printer KITCHEN PRINTER`. The application's station decomposer resolved every combination exactly (8 distinct station strings, all `exact`).
- `test bar` (#15) shares BAR PRINTER's Windows path, and `test kitchen` (#18) shares KITCHEN PRINTER's. Neither has Kitchen Display on, and neither produced records.

**Other findings**

- `kitchenStation` is empty on every printer.
- The four station printers have a Windows printer name as the path and no socket, so Quinos' UDP screen notification has no host to reach. Only asian printer has a host and port.
- Terminal record 39 is named `DESKTOP-5UKMNV6 ` (trailing space), while sales lines carry `DESKTOP-5UKMNV6` without it.

**Configuration changes found** (from the activity log and a comparison with the collector's 22 Dec snapshot)

| When | What | Who / where |
|---|---|---|
| 22 Dec 23:03:11–23:03:52 | SAVE/UPDATE of BAR, BILL (twice), cake, KITCHEN, PIZZA printers. All five Kitchen Display flags went 0 → 1. | Back Office, DESKTOP-5II0SE4, one employee |
| 23 Dec 12:44–12:48 | Take Away Food (101): printers 1,16,17 → 1. Take Away Cup Soup (2504): 1,17 → 1. Steak Condiment (2986): 1,16 → 1. Ramadan Promo (3331): 1,5,17,16 → 1,5. ~ Cabe Dikit (104) and ~ Cabe Pisah (107): none → 1. | Back Office |
| 23 Dec | New items 3441–3444 (Conv / sandwich items) | Back Office |

The 12:44 edit did not take effect on the terminals. Eleven Take Away Food lines sold *after* it still went to `KITCHEN PRINTERasian printer`. This matches the bytecode: `KitchenOrderService` caches item and printer entities until the terminal restarts.

Nothing was excluded, renamed or deleted. Asian and Western records are reported separately throughout.

---

## 4. Per-printer activity on 23 Dec (item 3)

A line counts for each printer named in its station string.

| Printer | Lines | Sends | Bills | Qty | First | Last | With modifiers | Shared lines |
|---|---|---|---|---|---|---|---|---|
| KITCHEN PRINTER | 158 | 63 | 41 | 189 | 10:27:56 | 18:35:12 | 55 | 29 |
| BAR PRINTER | 147 | 58 | 36 | 190 | 09:56:30 | 18:35:12 | 20 | 0 |
| PIZZA PRINTER | 30 | 26 | 26 | 30 | 11:04:16 | 16:05:45 | 1 | 1 |
| cake printer | 13 | 10 | 9 | 15 | 10:27:56 | 16:05:45 | 0 | 12 (with KITCHEN) |
| BILL PRINTER *(unexpected)* | 86 | 26 | 22 | 102 | 12:09:52 | 16:37:47 | 38 | 0 |
| asian printer *(legacy)* | 16 | 16 | 13 | 27 | 10:29:09 | 17:40:00 | 0 | 16 (always with KITCHEN) |
| Western Printer *(legacy)* | 0 | — | — | — | — | — | — | — |

**Item mix**

- **KITCHEN** (60 distinct items): Take Away Food 22, Gundaling Fried Rice 17, Grilled Salmon Fried Rice 8, Mushroom Cream Soup 8. Modifiers are mostly pasta and protein choices (`~ Spaghetti` 20, `- Ayam Kuning` 19, `- Minute Steak` 14). There are free-text instructions too, such as "pisah daging nya semua ya".
- **BAR** (59 items): Mineral Water Medium 19, Air Hangat 14, Hot Tea 13, Hot Choco Latte 11. Free text includes "antar ke balkon b1" and "DIBAGI 2 JADI 2 GELAS".
- **PIZZA** (9 items): Chicken Ham and Cheese 9, Carnivore 8.
- **cake** (7 items): Sliced Klepon Cake 6, Sliced Cheese Cake 3. 12 of 13 lines also route to KITCHEN.
- **BILL PRINTER**:
  - Items: gelato (Gelato Single / Flavours 120 Gr), T.Skip ×46 and two merchandise items.
  - All from DESKTOP-5UKMNV6.
  - 46 of its lines are child lines.
- **asian printer**: Take Away Food (13 lines, qty 22), Telur Mata Sapi, Extra Cabe Bakso, Extra Vegetable Soup.

**Quantities, negatives and completion**

| Measure | Value |
|---|---|
| Kitchen line quantity distribution | 1 ×361, 2 ×42, 3 ×12; 4, 5 and 6 ×2 each |
| Negative quantities | 0 |
| Completed lines | 0 |
| Bumped orders | 0 (one bumped order in all history) |
| `orderNo` | 0 on every order |
| `pax` | 1 on every order |

No one used Quinos' own Kitchen Display bump. Completion and acknowledgement are therefore unknown for the whole day.

**Cancellations**

- 14 "Void before done" entries in `tbl_void_orders`. All were lines removed before sending, so they never reached the kitchen.
- 2 bills were voided after sending: 186136 ("Sold out item") and 186138 ("Wrong input").
- No kitchen line was voided or reduced after sending.

**Hourly sends**

| Hour | 09 | 10 | 11 | 12 | 13 | 14 | 15 | 16 | 17 | 18 |
|---|---|---|---|---|---|---|---|---|---|---|
| KITCHEN | – | 3 | 7 | 15 | 11 | 11 | 9 | 3 | 2 | 2 |
| BAR | 1 | 3 | 9 | 16 | 13 | 6 | 6 | 1 | 2 | 1 |
| PIZZA | – | – | 4 | 6 | 9 | 3 | 3 | 1 | – | – |
| cake | – | 1 | 1 | 1 | – | 4 | 1 | 2 | – | – |
| BILL | – | – | – | 8 | 4 | 5 | 3 | 6 | – | – |
| asian | – | 1 | 1 | 2 | 2 | 3 | 5 | 1 | 1 | – |

The busiest period was 11:30–13:59. The busiest 15 minutes had 11 sends, starting 12:09:52.

**Multi-station orders**

- 57 of 119 sends (48%) and 42 of 66 bills with kitchen records involve more than one printer. The commonest sets are KITCHEN + BAR, KITCHEN + PIZZA + BAR, and KITCHEN + asian.
- Sends per bill: 1 ×36, 2 ×19, 3 ×7, 4 ×3. One bill (186078) had 12 sends.

**Shape of the data**

- The longest modifiers text is 85 characters and the longest station string is 28.
- Free-text notes are child lines (`Notes Keterangan`) whose text travels only inside the parent kitchen line's `modifiers`.
- 20 bill + description groups repeat within a single send, mostly gelato T.Skip. Matching must allow interchangeable lines, and it did.

---

## 5. Sales-to-kitchen reconciliation (item 4)

**Method**

- An independent script (not the application) paired each kitchen line with a same-bill type-1 sales line of the same description and sign.
- "Same bill" also covers the origin bill of a transferred line. Transfers were parsed from both log formats, "to SalesID … from SalesID" and the newer "to TBL x from TBL y", and transfer chains were followed.
- It took the nearest sales line created no more than 5 s after the send.

**Activation boundary per printer**

| Printer | First kitchen record | Routed sales before it on the same terminal |
|---|---|---|
| BAR | 09:56:30 (order3) | none |
| KITCHEN, cake | 10:27:56 (DESKTOP) | none |
| asian | 10:29:09 | none |
| PIZZA | 11:04:16 (order3) | none |
| BILL | 12:09:52 (DESKTOP) | none |

First sale per terminal: DESKTOP 09:42:41, order3 09:56:27, order2 10:24:51, order4 11:03:32. The boundary for every printer is therefore the start of trading on 23 Dec.

Sales from 1 to 22 Dec that the *current* config would route (BAR 2,025; KITCHEN 1,938; BILL 1,177; PIZZA 367; cake 189; asian 25) were sold while Kitchen Display was off. **They are not missing**, and no part of this analysis or the replays treats them as missing.

**Result**

| Outcome | Sales lines |
|---|---|
| Expected station = observed station | 406 |
| Observed, but station differs from current config | 13 (all Take Away Food with asian printer; 2 before and 11 after the 12:44 edit) |
| Not routed and not observed (modifiers, gelato children, retail cheese) | 156 |
| Observed but not expected | 0 |
| Expected but not observed | 15 (below) |
| **Total type-1 sales lines** | **590** |

**Expected but not observed: 15 lines**

| Bill | Lines | Verdict | Why |
|---|---|---|---|
| 186108 | Gundaling Farm Steak, Steak Condiment, Mushroom Cream Soup ×3, Chicken and Mushroom Pizza, Pepperoni Pizza, BBQ Chicken Wings, Sliced Klepon Cake | **Genuine** (7) | Section 6.1 |
| 186094 | Avocado Mouse, Sliced Pineapple Cake | **Genuine** (2) | Section 6.2 |
| 186078 | Iced Cinnamon Coffee ×3, Hot Cinnamon Coffee | False: merge artefact (2) | Sent at 11:17:55 as kitchen order 531 on bill 186076. Bill 186076's lines were later moved to 186078 with **no** transfer log or `TRNS FROM` remark. The kitchen record exists. |
| 186078, 186085 | ~ Cabe Pisah ×4 | False: config history (4) | Sold 11:24–12:16, before the 12:47 edit gave this modifier a printer. It had no route when sold. |

**Kitchen lines without a sales line**: 2, the two cinnamon lines above (same merge). No duplicate kitchen records and no ambiguous pairings.

**Timing**: kitchen send minus sales-line creation was p50 16 s, p95 185 s, max 324 s. That is typing time, because lines are created as they are keyed.

**Transfers, voids and table changes**

- 7 transfer log entries.
- `TRNS FROM <table> by <staff>` remarks on transferred lines.
- One chain: 186135 → 186136 → 186138. Both targets were voided after sending.
- 9 table changes, 2 reprint requests (both on bill 186108), 3 "Print checker" entries.

**Uncertainty**

- Terminal clocks differ by up to about 13 minutes. Cross-terminal ordering therefore uses commit order (row ids), not timestamps.
- An unlogged merge (186076 → 186078) can only be inferred.
- Physical paper is never recorded.

---

## 6. Investigation examples (item 5)

[evidence/phase6c2a-real-data-validation/journeys.md](evidence/phase6c2a-real-data-validation/journeys.md) has the full timelines:

| Kind | Bill(s) |
|---|---|
| Kitchen only | 186083 |
| Bar only | 186111 |
| Pizza only | 186119 |
| Cake (also to KITCHEN) | 186071 |
| Gelato on BILL PRINTER | 186106 |
| Multi-station in one send | 186122 |
| Additional orders, instructions, void before done, retail | 186084 |
| Table change and transfers between two bills | 186101 + 186102 |
| Transfer chain with voided targets | 186135 + 186136 + 186138 |
| Unlogged merge, 12 sends on one bill | 186076 + 186078 |
| Legacy asian routing | 186072 |
| **Missed sends** | **186108**, **186094** |

### 6.1 Bill 186108: seven lines saved, never sent, reprint requested

Terminal order4, about 9–13 minutes behind real time.

| Terminal time | Event |
|---|---|
| 13:52:37 | Bill opened, table Balkon A06 |
| 13:52:55–13:53:19 | 10 lines keyed, 7 of them routed: Steak + Condiment → KITCHEN; Mushroom Cream Soup ×3 → KITCHEN; Chicken and Mushroom Pizza and Pepperoni Pizza → PIZZA; BBQ Chicken Wings → KITCHEN; Sliced Klepon Cake → cake + KITCHEN |
| — | **No kitchen record for any of them** |
| 13:54:15 | Print checker (logged only on success) |
| 13:54:58, 13:55:00 | **Reprint order**: Pepperoni Pizza, then Chicken and Mushroom Pizza |
| 13:55:11–13:56:06 | 17 more lines keyed, including a second Steak + Condiment |
| 13:56:09 | Send 597: 12 lines (KITCHEN ×7, BAR ×5). None of the first batch is in it. |
| 14:11:16, 14:17:37 | Sends 600 and 602 (order3), including one more Mushroom Cream Soup |
| 15:01:37 | Paid (QRIS) |

**Why "saved but not sent"** (from the Quinos 7 bytecode, read only):

- `SalesService.save` persists the bill and its new lines, then calls `KitchenOrderService.send` with no surrounding try, and prints paper only after that.
- `doPrintChecker` refuses while unsent lines exist, and logs "Print checker" only when it succeeds.
- `doReprint` refuses lines that were never saved ("Order has not been sent").

The successful Print checker and the accepted reprints therefore mean the first batch had been saved. With no kitchen record, the send step did not complete. Because paper prints after the send, **no paper ticket would have printed either**. That is exactly the complaint scenario: the waiter's reprint of the two pizzas suggests the pizza tickets did not appear.

**What cannot be determined**:

- The underlying error: an exception inside send, or a save path without send, such as `saveCheck`.
- Whether the reprint produced paper.
- Whether the second steak was a re-entry of the first or a second dish (the doneness differs: Medium Rare vs Medium Well).

Commit-order ids cannot separate "saved at Print checker" from "saved together with send 597", because order4's clock offset is only bounded to 9–13 minutes. The bill total (2,056,000) includes the first batch.

### 6.2 Bill 186094: two cake lines saved, never sent

- Terminal order3. Sends 573, 578, 586 and 590 between 13:03 and 13:52 were all normal.
- At 13:54:49 and 13:54:55 (order3 clock), Avocado Mouse and Sliced Pineapple Cake (cake + KITCHEN) were keyed. Back was pressed at 13:55:31.
- There was no kitchen record and no reprint.
- Their ids (1408820–821) were committed between DESKTOP-5UKMNV6 rows stamped 14:04:18 and 14:04:36. That places the save at about **14:04 real time**, the same window as bill 186108 on a different terminal.
- Sends from order3 a minute later (595, 596) worked. Whatever went wrong was brief.

Two terminals failing within about two minutes points to a shared, transient cause around 14:03–14:05, such as the database, the network, or a Kitchen Display printer lookup. It is not a per-terminal setting. It still cannot be proven from the data.

### 6.3 Other behaviours observed

- **Additional orders** (186084, 186078): each send carries only the new lines. Earlier lines are never re-sent.
- **Transfers** (186101/186102):
  - Kitchen records keep the bill and table *at send* (`table at send HALL C04` while the bill's table is now Balkon B05).
  - Transferred sales lines carry `TRNS FROM … by …` and move to the target bill.
  - The kitchen record stays on the source bill.
- **Void after send** (186136, 186138): the target bill is voided after its lines were already sent on the origin bill. The kitchen records remain, with no cancellation record in Quinos.
- **Modifiers**: modifier child lines have no route of their own (except the 6 items edited at 12:44, which now do). They appear only in the parent line's `modifiers` text.

---

## 7. Implementation validation (item 6)

Every run below read MariaDB read-only and wrote only to scratch SQLite files outside the project:

- `C:\Users\S'Lee Photography\AppData\Local\Temp\claude\s\596810235953\scratchpad\p6c2a\resume-133645\app.sqlite`
- `C:\Users\S'Lee Photography\AppData\Local\Temp\claude\s\596810235953\scratchpad\p6c2a\replay-r1-132827\app.sqlite`
- `C:\Users\S'Lee Photography\AppData\Local\Temp\claude\s\596810235953\scratchpad\p6c2a\replay-r2-132827\app.sqlite`

The built-in `kitchen:dry-run` used memory only. **No exception, snapshot or watermark was written to the application database. Every exception counted here exists only in those scratch files.**

### 7.1 Runs

| Run | What it does |
|---|---|
| **Resume as-is** | Copies the application's `kitchen_*` tables, as stopped on 22 Dec, into SQLite (all kitchen migrations, including the pending 2026_12_31_000002, applied to the copy only). Runs the real `CollectorRunner` against the live import until there is no backlog, then runs `kitchen:check`. This is what would happen if the scheduler were simply restarted. |
| **Replay r1** | Starts at 09:30 with an empty portal. Feeds the day's rows into a synthetic Quinos in timestamp order, applies the 12:44 item edits at their logged times, and runs a collector cycle every 15 s and `kitchen:check` every 60 s until 20:30. No portal stations. 2,461 cycles, 0 failures. |
| **Replay r2** | Same as r1, with portal stations Kitchen (#1), Pizza (#12), Bar (#5) and Cake (#14 `cake printer `, exact name with the space) active from 09:00. 2,461 cycles, 0 failures. |
| **`kitchen:dry-run --cycles=4 --init-lookback-ids=450`** | The shipped dry-run command (in-memory). |

### 7.2 Results

**Resume as-is** (8 catch-up cycles, peak memory 126 MB):

- Ingested 294 orders and 600 lines, **all with `observed_late = 0`**.
- The printer snapshot kept Kitchen Display = 0 until the first new config read, so all 421 lines of 23 Dec were `config_mismatch` with basis `snapshot_at_send`.
- Exceptions:

| Code | Count | Verdict |
|---|---|---|
| TXN_ROUTING_UNCERTAIN | 402 | false: stale configuration |
| ROUTING_CAUSE (23 Dec) | 75 | false: stale configuration |
| EXPO_PROGRESS_UNAVAILABLE (+ BURST) | 293 | false: history |
| ROUTING_STATION_UNRESOLVED | 8 | false |
| TXN_VOID_AFTER_SEND | 4 | 186136 true; 3 are old bills |
| Configuration findings | — | CFG_MODIFIER_OWN_ROUTING 5, ROUTING_UNMAPPED_PRINTER 4, ROUTING_KDS_INACTIVE (BILL PRINTER), ROUTING_NAME_SUBSTRING (BILL PRINTER / BILL PRINTER 2); all valid |

- **TXN_EXPECTED_NOT_OBSERVED: 0.** The 9 genuine misses were stored with an expected route of `[]`, taken from the stale config, so the checker had nothing to compare. These are **false negatives**.

**Replay r1** (live-like):

- 419 kitchen lines linked and 2 unlinked (cinnamon). All routing exact, basis `snapshot_at_send`.
- Link confidence: high 372, medium 43, low 4. 130 modifier links.
- Exceptions:

| Code | Open | Verdict |
|---|---|---|
| TXN_EXPECTED_NOT_OBSERVED | 8 (+1 auto-cleared) | 186108 ×4 true (pizzas, wings, klepon); 186094 ×2 true; cinnamon ×2 false (unlogged merge). The soup auto-cleared into the group finding below. |
| TXN_GROUP_SHORT | 4 | 186108 Steak, Condiment and Soup true (a later identical item was sent); 186101 Take Away Food false (transfer between 186101 and 186102) |
| TXN_KITCHEN_LINE_UNLINKED | 2 | false: cinnamon merge |
| TXN_ROUTING_UNCERTAIN (+ ROUTING_CAUSE) | 11 | false: Take Away Food still went to asian printer after the 12:44 edit (terminal cache) |
| TXN_VOID_AFTER_SEND | 2 | true (info): 186136 Hot Dog, 186138 Nasi Goreng Arsik |
| EXPO_PROGRESS_UNAVAILABLE (+ 2 BURST) | 119 | noise: one per send, because no station is configured |
| Configuration findings | 29 | valid: CFG_NO_PRINTER_NOT_EXCLUDED 13, ROUTING_UNMAPPED_PRINTER 6, CFG_MODIFIER_OWN_ROUTING 5, KDS_INACTIVE 2, NAME_SUBSTRING 1, NAME_WHITESPACE 1, CFG_ONLY_INACTIVE_PRINTERS 1 |
| COL_COVERAGE_GAP | 2 | harness artefact (replay clock jumps after 19:45) |

- Activity events: reprint_order ×2 (linked to 186108), print_checker ×3, transfer ×7, change_table ×8, void_before_done ×12, print_guest_check ×61, backoffice_save ×15.
- Bill relations: 9 transfer_full (from remarks) and 4 transfer_partial (from the log).
- **All 9 genuine missing lines are covered**, either as TXN_EXPECTED_NOT_OBSERVED or as TXN_GROUP_SHORT, and the reprint is on the same bill timeline.

**Replay r2** (stations active, nobody using the screens):

| Code | Count | Verdict |
|---|---|---|
| WF_ACK_OVERDUE | 157 | Correct but useless today: exactly one per send per station (Kitchen 63, Bar 58, Pizza 26, Cake 10). Nobody acknowledges on the portal, so every send goes overdue. |
| MONITOR_CAUSE | 16 | "is its screen watched?". Groups the overdue warnings correctly. |
| BURST | 5 | Groups the overdue warnings correctly. |
| EXPO_PROGRESS_UNAVAILABLE | 42 | Reduced from 119 to the sends that contain BILL PRINTER or asian printer lines ("no station determined"). |

- Work items: 348 mapped to the four stations. The 102 unassigned are 86 BILL PRINTER and 16 asian printer lines.
- `cake printer ` with its trailing space mapped correctly by exact name.
- All transaction findings were identical to r1.

**`kitchen:dry-run`** (fresh in-memory start, last 450 ids of each stream):

- 450 orders and lines, all routing `exact`. 445 linked and 5 unlinked: the 2 cinnamon lines plus 3 older lines whose sales lines fell outside the lookback.
- Links: 506 high, 60 medium, 9 low.
- First cycle 12.3 s, then 15–20 ms per cycle.
- Its summary does not run `kitchen:check`, so it says nothing about exceptions.

### 7.3 Assumptions compared with real behaviour

| Assumption (Phases 1–6C.2) | Real data | Verdict |
|---|---|---|
| A kitchen line's station string is a concatenation of printer names, decomposable against the printer list | 8 strings, all decomposed exactly, including `cake printer KITCHEN PRINTER` | holds |
| One kitchen order per send; only new lines are sent | Holds on every bill (additional orders never re-send) | holds |
| Kitchen record keeps the bill/table at send; transfers move sales lines | Holds; both transfer log formats seen; `TRNS FROM` remarks present | holds, but the parser must know the "TBL" format |
| Every bill move is logged | **No.** 186076 → 186078 merge has neither log nor remark | gap |
| Item routing edits apply immediately | **No.** Terminals cache item entities until restart | gap |
| Config snapshot at observation time ≈ config at send | Holds live; **fails across a collector outage** | gap (P1) |
| Late rows are flagged `observed_late` | Only rows found by reconciliation; a catch-up after an outage is not flagged | gap (P1) |
| Quinos bump / completion indicates kitchen progress | Bumps 0, completed 0 all day | not usable at this site |
| Modifiers have no route of their own | True except 6 items edited today (CFG_MODIFIER_OWN_ROUTING) | holds; finding valid |
| Only active printers produce records | **No.** BILL PRINTER and asian printer are inactive but Kitchen Display = 1 and produce records | the existing finding fires correctly (ROUTING_KDS_INACTIVE) |
| Terminal names match `tbl_stations` | `DESKTOP-5UKMNV6 ` has a trailing space in `tbl_stations` | minor gap |
| Pax / orderNo meaningful | pax 1, orderNo 0 on every order | do not rely on them |

### 7.4 False positives and false negatives

| Kind | Case | Scenario | Count |
|---|---|---|---|
| False negative | Genuine missed sends not raised after resume | resume as-is | 9 lines / 2 bills |
| False positive | Routing uncertain / cause from stale config | resume | 402 + 75 |
| False positive | Expo progress unavailable for history | resume | 293 |
| False positive | Unlogged merge (cinnamon) | live | 2 not-observed + 2 unlinked |
| False positive | Take Away Food group short after transfer | live | 1 |
| False positive | Take Away Food station differs after edit (terminal cache) | live | 11 |
| Noise | EXPO_PROGRESS_UNAVAILABLE with no stations configured | live | 119 |
| Noise (by design) | WF_ACK_OVERDUE with stations active but screens unused | live r2 | 157 (+16 cause, +5 burst) |
| True positive | 186108 and 186094 missing records | live | 9 lines |
| True positive | Void after send, 186136 / 186138 | live | 2 |
| True positive | Configuration findings (BILL PRINTER, asian printer, whitespace, substring, modifier routing) | all | 29 |

---

## 8. "The paper ticket did not come out": what the portal can show (item 7)

| Question | Can the portal answer it? | Source | 23 Dec example |
|---|---|---|---|
| Was the sale recorded? | **Yes** | sales line snapshot, terminal and time | 186108: 10 lines at 13:52:55–13:53:19 |
| Was a kitchen record created? | **Yes** | kitchen order / line | none for the first batch; send 597 later |
| Which station was expected? | **Yes, live.** After an outage only once fix P1-1 is in (otherwise wrong) | config timeline at send | KITCHEN, PIZZA, cake |
| Was a reprint requested? | **Yes** | activity log `Reprint order` | 13:54:58 / 13:55:00, Pepperoni and Chicken & Mushroom |
| Did paper physically print? | **No.** Quinos records nothing about paper | — | unknowable |
| Did the kitchen acknowledge it? | **Not before the portal screens are used.** Quinos bump is unused (0 bumps) | portal acknowledgement (Phase 6) | unavailable |

**What an investigator can conclude:**

- **"Sales line saved, no kitchen record, reprint requested":** the order never reached Kitchen Display, and by Quinos' save → send → print order, paper did not print either. This is a POS-side failure, not a kitchen fault. The portal can show this with evidence (bill 186108).
- **"Kitchen record exists"**: Kitchen Display received it. A missing paper ticket would then be a printer or spooler fault that the portal cannot see.
- Before portal acknowledgement is in use, the portal cannot show whether anyone *saw* the order.

---

## 9. Discrepancies

1. Genuine missed sends: 186108 (7 lines) and 186094 (2 lines), about 14:03–14:05 real time, on two terminals.
2. BILL PRINTER (#2): inactive but Kitchen Display = 1, so gelato and merchandise produce kitchen records (86 lines).
3. asian printer (#17): inactive but Kitchen Display = 1, still in 25 items' slots, and expo/orderNo printer.
4. Item edits at 12:44 not effective on terminals (11 lines still to asian printer).
5. Unlogged bill merge 186076 → 186078.
6. `cake printer ` lowercase name with trailing space; `DESKTOP-5UKMNV6 ` trailing space in `tbl_stations`.
7. Test printers share production printer paths.
8. Terminal clocks differ by up to about 13 minutes (order3 / order4).
9. Quinos Kitchen Display bump unused, `orderNo` 0 and `pax` 1 on every kitchen order.
10. Two bills voided after send (186136, 186138), with kitchen records left on the origin bill.

---

## 10. Recommended station configuration

These are recommendations for the owner's decision. **None has been applied.** Quinos and printer configuration were not touched.

**Quinos side**

1. **BILL PRINTER (#2)**: decide whether gelato is a kitchen-display station.
   - If not, set its Kitchen Display flag to 0.
   - If yes, give it a proper name, make it active, and add a portal "Gelato" station.
2. **asian printer (#17)**: set Kitchen Display to 0 and remove it from the 25 items' printer slots.
   - It is also the **expo and orderNo printer**, and `KitchenOrderService` reads those roles at startup. Confirm with the Quinos vendor what should take those roles before changing those flags.
3. **Restart every POS terminal** after any item routing edit. The 12:44 edits were not effective until restart.
4. **Cake items to KITCHEN too?** 12 of 13 cake lines also route to KITCHEN PRINTER. Confirm whether that is intended (a kitchen copy) or left over from before.
5. **`cake printer ` name**: leave as-is for now. The portal maps it correctly by exact name.
   - If it is renamed (e.g. `CAKE PRINTER`), do it while closed, and update the portal station's printer mapping at the same moment.
   - The station string in every new kitchen line changes with the name.
6. **Test printers**: confirm `test bar` / `test kitchen` are not in any item slot, and consider removing them or changing their paths.
7. Fix the trailing space on terminal record 39 when convenient.
8. **Terminal clocks**: synchronise order2, order3 and order4 with the server clock (NTP). Cross-terminal timelines are otherwise misleading by up to about 13 minutes.

**Portal side** (when stations are activated; not now)

| Portal station | Printer (exact name) | Role |
|---|---|---|
| Kitchen | `KITCHEN PRINTER` (#1) | prepare |
| Pizza | `PIZZA PRINTER` (#12) | prepare |
| Bar | `BAR PRINTER` (#5) | prepare |
| Cake | `cake printer ` (#14, trailing space) | prepare |

**Do not activate portal stations until staff use the screens.** Replay r2 shows that active but unwatched stations raise one acknowledgement-overdue warning for every send (157 on a normal weekday).

---

## 11. Recommended fixes, ranked

These are proposals only, for review. Nothing has been implemented.

| Rank | Problem | Evidence | Proposed fix |
|---|---|---|---|
| **P1-1** | **Config observation gap.** After an outage, the last snapshot before the outage is used as the config "at send" for every row caught up. | Resume: 402 + 75 false routing warnings, **9 genuine misses not raised** (expected route `[]`) | Treat the period between the last config read before a gap and the first read after it as *unobserved*. Use Quinos `backoffice_save` log times to place changes where possible; otherwise give rows in the gap routing basis "uncertain" rather than `snapshot_at_send`. Re-evaluate expected routes for gap rows against the config actually in force. |
| **P1-2** | **Catch-up rows are not marked late.** Only reconciliation sets `observed_late`. | Resume: 294 orders / 600 lines with `observed_late = 0` | Mark rows whose source time precedes the previous successful cycle (beyond a tolerance) as observed late, and record the outage as a coverage gap. |
| **P1-3** | **Resume raises live-only detections on history.** | Resume: 293 EXPO_PROGRESS_UNAVAILABLE, plus TXN routing noise | When rows are observed late or inside a gap, suppress live-only checks (expo progress, acknowledgement timing) and keep the integrity checks (expected / not observed) once P1-1 gives them a correct route. A "resume from outage" report should list what was caught up. |
| **P2-1** | **Terminal config caching.** Item edits apply only after a terminal restart. | 11 Take Away Food lines still to asian printer | Around a `backoffice_save` of an item, accept both old and new routing for a tolerance window (configurable, e.g. until the next terminal restart or N hours), extending the existing `routing_changed_near_send` rule. |
| **P2-2** | **Unlogged merge.** A sales line's bill moved with no log or remark. | cinnamon: 2 not-observed + 2 unlinked | Allow linking a kitchen line to a sales line whose bill changed between snapshots (`quinos_sales_id_first_seen` differs from the current bill), even without a log. This works only if the collector saw the line before the move; flag it as "inferred merge". |
| **P2-3** | **EXPO_PROGRESS_UNAVAILABLE when no station is configured.** | r1: 119 (one per send) | Do not raise it while no portal station is active, or raise one configuration finding instead. |
| **P2-4** | **Acknowledgement overdue on unused stations.** | r2: 157 + 16 + 5 | Offer an "observe only" station state that maps printers and builds work items without acknowledgement deadlines, until a station is in use. |
| **P2-5** | **Group short across a transfer.** | 186101 Take Away Food | Evaluate groups by origin family (bill and its transfer partners), as the line pairing already does. |
| **P3-1** | Collector memory during catch-up | resume peak 126 MB (harness baseline 56 MB) | Chunk catch-up by id ranges; the PHP default limit of 128 MB was hit once. |
| **P3-2** | Terminal name trailing-space mismatch | `DESKTOP-5UKMNV6 ` | Trim when matching terminal names. |
| **P3-3** | Transfer log formats | "to SalesID … from SalesID" and "to TBL x from TBL y" (the row's salesId is the *source* bill) | Confirm the parser handles both forms and chains. The replay produced the expected relations, but there is no test for the TBL form. |

Not a fix: the cause of the two missed sends is inside Quinos. It should be raised with the Quinos vendor, with bills 186108 and 186094 and the 14:03–14:05 window as evidence.

---

## 12. Is today's data sufficient?

**Enough for:**

- routing decomposition;
- station mapping, including the trailing-space name;
- matching and pairing confidence;
- transfers;
- additional orders;
- modifiers and notes;
- the activation boundary;
- the core "did the order reach Kitchen Display" investigation.

**Not enough for:**

- **Peak load**: a normal Wednesday, 119 sends, at most 11 per 15 minutes.
- **Complete day**: the import ends at 19:22 sales / 18:35 kitchen. Whether trading continued after the backup is unknown.
- **Clean configuration**: BILL PRINTER and asian printer were still producing records, and the item edits never took effect.
- **Voids and reductions after send**: no negative lines at all, and only 2 bill voids.
- **Acknowledgement and completion**: nobody used any screen.

**Recommended additional backups (local import, same read-only method):**

1. A **complete trading day after the configuration clean-up** (BILL / asian Kitchen Display decision, terminals restarted), taken after closing.
2. **24 and 25 Dec** (Christmas Eve / Day), for peak volume, multi-station bursts and exception noise under load.
3. A **weekend day** (26 or 27 Dec).
4. If it happens naturally, a day with item voids after send and partial transfers.

A further check worth doing: whether the 14:03–14:05 failure recurs. A recurrence would strengthen the vendor case.

---

## 13. Limitations

- Replays insert rows in timestamp order. With terminal clocks up to about 13 minutes apart, that order differs from the real commit order. Replay `observed_late` counts (53 orders, 141 lines, 206 sales lines) are therefore an artefact of the replay, not a finding.
- Replay sales lines are inserted at their send time, or created + 20 s. The real Quinos commits lines at save time, which the database does not record.
- The 186076 → 186078 merge time is unknown. The replay applies it at the next send on the target bill.
- COL_COVERAGE_GAP ×2 in the replays comes from the harness clock jumping after 19:45.
- Physical printing is not observable anywhere in Quinos.
- One trading day; see section 12.

---

## 14. What was and was not touched

- **Read:**
  - local `db_gundaling` (SELECT only, read-only session);
  - the application database `kitchen_*` tables (SELECT only, read-only session);
  - `Quinos7.jar` bytecode (local copy).
- **Written:**
  - scratch files outside the project;
  - this document;
  - [evidence/phase6c2a-real-data-validation/journeys.md](evidence/phase6c2a-real-data-validation/journeys.md).
- **Not touched:**
  - Quinos data or configuration;
  - printers;
  - the application database;
  - collector watermarks and snapshots;
  - migrations and indexes;
  - `.env`;
  - permissions;
  - the MariaDB benchmark database (not created);
  - git (no commit, push or deployment).
