# Phase 6C.2E: Controlled historical catch-up and local database acceptance

Status: completed on the populated local development database (24 Dec 2026). Stopped for review. Uncommitted.

What you approved and what was done:

- the Part 8 catch-up procedure of [phase6c2d-implementation.md](phase6c2d-implementation.md), with your safeguards;
- two grace cycles after the boundaries (your answer to question 1);
- after the first stop, resuming with `SHOW GRANTS FOR CURRENT_USER()` allowed on Quinos (your answer to question 2, Part 2.2).

The catch-up used **33 cycles** (runs 7–39): 31 to catch up and 2 grace cycles. The limit was 35. **One** `kitchen:check` ran after the catch-up.

Not done:

- no production access;
- Quinos (local copy `db_gundaling`) was read with SELECT only, plus the read-only privilege check `SHOW GRANTS FOR CURRENT_USER()` (Part 2.2);
- no new migration; `2026_12_31_000002` (analytics indexes) is still pending;
- no database reset, restore or retry;
- no change to stations, printers, routing rules, permissions or `.env`;
- no scheduling, no `--loop`, no continuous collection;
- no notifications, emails or physical printing;
- no second integrity check;
- no code change: the two Part 6 reviews are recommendations only;
- no commit or push.

Phase 6C.3 has not started.

Related documents:

- [phase6c2d-implementation.md](phase6c2d-implementation.md): Part 8 has the procedure followed here, and Parts 5–7 the isolated acceptance compared in Part 4;
- [phase6c2a-real-data-validation.md](phase6c2a-real-data-validation.md): first analysis of bills 186076/186078, 186108, 186094 and 186101;
- [station-routing.md](station-routing.md) and [phase6c2b-station-routing-design.md](phase6c2b-station-routing-design.md): the routing model used in Part 7.

---

## Summary

| Question | Answer |
|---|---|
| Prerequisites | **All passed** (Part 1). Fresh backup verified, 43 tables, 16,468 rows. |
| Catch-up complete? | **Yes.** All four streams reached the boundaries captured before the catch-up. Backlog empty. |
| Cycles | **33 of 35:** 31 catch-up plus 2 grace. All `ok`. |
| Stops | **One.** It came after run 7: the collector's read-only privilege check `SHOW GRANTS FOR CURRENT_USER()` broke the "SELECT only" rule. Run 7 had committed cleanly. A read-only check found nothing wrong. You chose to allow exactly that statement and resume; nothing was reset or retried. |
| Quinos | Unchanged during the run: same fingerprint before and after, and no Quinos file modified. The app made 422 Quinos statements, all SELECT apart from the privilege check and the read-only session setting. |
| Writes outside the kitchen tables | **None**, in the catch-up or the check. |
| Duplicates | **0**, in every key checked. |
| Watermarks | Never went backwards; every cycle made progress. |
| Evidence | Nothing lost. No protected column changed on an existing row. No supervisor-confirmed link or group changed. |
| Configuration | Unchanged: stations, printer assignments, routing rules, settings, no-preparation rules. |
| Memory | Peak 49.6 MB, against a 128 MB limit. |
| Performance | Wall time per cycle: median 342 ms, P95 800 ms, max 1,978 ms (the first cycle). Total 12.9 s. 5,354 app statements. Close to the 6C.2D SQLite results (Part 3). |
| Matches the isolated acceptance? | **Yes.** After the catch-up, the live database equals an isolated rerun of the same catch-up row for row (time columns aside). After the check, every reconciliation section equals the 6C.2D isolated acceptance (Part 4.6). |
| Integrity check | One run. Exit 0, 2.4 s. It wrote only exception tables plus 2 work-item updates and 1 work-item event. No mail, no other connection. Supervisor-managed cases unchanged. 44 new findings; 4 earlier findings auto-cleared, each with a recorded reason (Part 5). |
| Bills asked about | 186108: 7 probable missing kitchen records. 186094: 2. 186101: none (no false positive). 186078: 2 lines not assessed (coverage limit, Part 4.5). Kitchen line 401: linked as intended. The 5 asian-printer records: still unlinked, with no new evidence. |
| Five-station proposal | Previewed on an isolated copy only (Part 7). Every one of the 421 kitchen lines of 23 Dec would get a station; none would stay unassigned. **Nothing was applied.** |

---

## Part 1. Backup and safety

Checked by a script before any collection. It would have stopped at the first failure; none failed.

| Check | Result |
|---|---|
| Environment | `local`. App connection `mysql` → `db_gfs_dashboard`; Quinos connection `reports_mysql` → `db_gundaling`. Both MariaDB 10.5.6 on the development PC. |
| Switches | Collector off; exception detection off; simulation off; physical printing off. No `KITCHEN_` key in `.env`. |
| Scheduling | `schedule:list` shows no kitchen entry. No scheduler process and no scheduled task. |
| Last run | Run 6 (24 Dec 08:58:44, ok). 6 runs in total. |
| Starting watermarks | kitchen orders 472, kitchen lines 598, sales lines 1,400,548, activity logs 1,089,878. Backlog open. |
| Source boundaries | kitchen orders **641**, kitchen lines **948**, sales lines **1,409,104** (types 1 and 4; overall maximum 1,409,106), activity logs **1,095,008**. |
| Quinos unchanged since the isolated acceptance | Same fingerprint (counts, maximum id, and CRC32 sums over the non-personal columns of 8 tables). Quinos data files were last modified 23 Dec 19:56–20:02 (the import). |
| App DB unchanged since run 6 | Equal to the 6C.2D seed `live-now` (counts, row hashes and first-seen times). |
| Backup | `storage/app/kitchen-backups/20261224-phase6c2e-catch-up/`: 43 tables, 16,468 rows, 4,654,561 bytes. Manifest sha1 `e0f88c08…`. Verify mode: 43 of 43 tables verified (counts and hashes). |
| Earlier backups and fixtures | The pre-run-6 backup `20261224-routing-rules-migration/` is unchanged (manifest sha1 `26c125c9…`, 41 tables, 13,164 rows). The 5 real-data fixtures in `tests/Fixtures/kitchen-real/` and the 6C.2D seeds were hashed before and after; all unchanged. |
| Operating mode | Observation only: default 1, station 1 = 1. |
| Stations | Only TEST-KDS (#1). Printer 17 has role prepare and printer 1 paper expectation, both applied; printer 12 is a discarded draft. No routing rules, no settings rows. |
| Migrations | Highest batch 28. `2026_12_31_000002` not applied. |
| Duplicates | 0. |

---

## Part 2. Controlled catch-up

### 2.1 How it ran

- **Driver:** a guarded scratch script ran `kitchen:collect --json` once per cycle, with no `--loop`.
- **Batches:** quarter size, set in memory only: kitchen orders 125, lines 250, sales lines 250, activity logs 250. The configuration files were not changed.
- **Between cycles:** no exception detection.
- **Monitoring:** the script listened to every statement on both connections. After each cycle it checked every stop condition below before starting the next.

| Stop condition | Limit or test |
|---|---|
| Cycles | 35. You asked for a stop and a question if the catch-up needed more than 33. |
| Run status | Every run `ok`, exit code 0. |
| Database identity or source change | Identity rechecked; Quinos fingerprint rechecked. |
| Writes outside the kitchen scope | Any app write to a table not starting with `kitchen_`; any Quinos statement other than SELECT. |
| Failed transaction or database error | Run error code or exception. |
| Duplicates | Unique business keys of orders, lines, sales lines, bills, activity events, and work items per line and station. |
| Watermark regression | Any stream lower than in the previous cycle. |
| No progress | Two cycles in a row with no watermark movement while backlog remains. |
| Beyond the boundary | Any watermark past its captured boundary. |
| Memory | 96 MB peak (the limit is 128 MB). |
| Cycle time | 15 s. |
| Quinos statements per cycle | 23. |
| Evidence | Compared with the backup after each cycle. A stored row may not disappear. A row may not change outside its allowed columns (seen times, recheck times, match status). Non-automatic links and groups may not change. |
| Completeness | Every Quinos record up to each watermark is stored. |
| Configuration | Hash of stations, station printers, station staff, routing rules, settings and no-preparation rules. |

Station assignments and routing rules were preserved: the configuration hash matched after every cycle.

### 2.2 The stop after run 7

Run 7 (12:11:59, the first cycle) committed with status `ok`. The script then stopped with the reason "a non-SELECT statement on Quinos", for the statement `SHOW GRANTS FOR CURRENT_USER()`.

That statement is the collector's own SourceGuard check, which runs every cycle. It reads the Quinos account's privileges and refuses to collect unless they are read-only. It changes nothing. My script's rule was "SELECT only", so it stopped, as you asked: no reset, restore or retry.

A read-only post-check after run 7 compared the database with the backup:

- no duplicates;
- no evidence problems;
- configuration unchanged;
- all stored records complete up to the watermarks.

You chose "Resume, allow SHOW GRANTS". Exactly that statement was added to the allowed list; any other non-SELECT statement still stopped. The resume refused to start unless the previous stop was that one case. It started from run 7's watermarks, under the same limits, with run 7 counted toward the 35.

The pause between run 7 (12:12:01) and run 8 (12:15:09) was about 190 s. That is under the 300 s coverage lag, so the coverage period that opened at 12:11:59 continued: **the stop created no coverage gap.**

### 2.3 Grace cycles

- **Boundaries:** run 37 (12:15:36) brought all four streams to their boundaries with an empty backlog.
- **Grace runs:** run 38 (12:18:07) and run 39 (12:20:47) were empty. The gap after the last catch-up cycle never exceeded 300 s.

They matter. A line is assessed for a missing kitchen record only if a successful cycle ran at least 300 s after its first sight.

- The lines of bills 186108 and 186094 were first seen at 12:11:59, so run 38 made them assessable.
- The last lines read (12:15:36) became assessable at run 39.

Without the grace cycles, the 9 probable findings of Part 4.4 would have been "outside coverage", and so would every line first read during the catch-up.

### 2.4 Final state

| | Boundary | Watermark |
|---|---|---|
| Kitchen orders | 641 | 641 |
| Kitchen lines | 948 | 948 |
| Sales lines | 1,409,104 | 1,409,104 |
| Activity logs | 1,095,008 | 1,095,008 |

Every stop-condition check passed after the last cycle:

- the Quinos fingerprint matched the one taken at the start;
- duplicates 0;
- configuration unchanged;
- evidence problems: none;
- process peak 49.6 MB.

---

## Part 3. MariaDB performance

Notes on the columns:

- **App statements:** S/I/U/D are SELECT / INSERT / UPDATE / DELETE on the app database.
- **Quinos:** the statement count the collector reported.
- **Peak:** the process's peak memory after the cycle.
- **Streams:** in the order kitchen orders / kitchen lines / sales lines / activity logs.
- **Remaining:** records left to the boundary, after the cycle.

| # | Run | Phase | Wall ms | Peak MB | Quinos | S | I | U | D | Rows read | Watermarks after | Remaining |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | 7 | catch-up | 1,978 | 46.7 | 22 | 156 | 72 | 288 | 1 | 125/250/250/250 | 597/848/1,400,828/1,090,128 | 44/100/8,276/4,880 |
| 2 | 8 | catch-up | 1,172 | 42.4 | 17 | 163 | 54 | 124 | 1 | 44/100/250/250 | 641/948/1,401,107/1,090,378 | 0/0/7,997/4,630 |
| 3 | 9 | catch-up | 435 | 41.1 | 18 | 142 | 45 | 13 | 1 | 0/0/250/250 | 641/948/1,401,389/1,090,628 | 0/0/7,715/4,380 |
| 4 | 10 | catch-up | 363 | 36.7 | 12 | 107 | 39 | 11 | 1 | 0/0/250/250 | …/1,401,667/1,090,878 | 0/0/7,437/4,130 |
| 5 | 11 | catch-up | 364 | 36.5 | 12 | 135 | 44 | 11 | 1 | 0/0/250/250 | …/1,401,951/1,091,128 | 0/0/7,153/3,880 |
| 6 | 12 | catch-up | 397 | 36.5 | 12 | 194 | 76 | 11 | 1 | 0/0/250/250 | …/1,402,237/1,091,378 | 0/0/6,867/3,630 |
| 7 | 13 | catch-up | 477 | 35.8 | 12 | 170 | 52 | 11 | 1 | 0/0/250/250 | …/1,402,508/1,091,628 | 0/0/6,596/3,380 |
| 8 | 14 | catch-up | 365 | 36.4 | 12 | 125 | 44 | 11 | 1 | 0/0/250/250 | …/1,402,805/1,091,878 | 0/0/6,299/3,130 |
| 9 | 15 | catch-up | 327 | 36.0 | 12 | 142 | 42 | 11 | 1 | 0/0/250/250 | …/1,403,095/1,092,128 | 0/0/6,009/2,880 |
| 10 | 16 | catch-up | 320 | 35.9 | 12 | 163 | 50 | 11 | 1 | 0/0/250/250 | …/1,403,384/1,092,378 | 0/0/5,720/2,630 |
| 11 | 17 | catch-up | 387 | 36.4 | 12 | 142 | 71 | 11 | 1 | 0/0/250/250 | …/1,403,667/1,092,628 | 0/0/5,437/2,380 |
| 12 | 18 | catch-up | 372 | 36.9 | 12 | 106 | 37 | 11 | 1 | 0/0/250/250 | …/1,403,947/1,092,878 | 0/0/5,157/2,130 |
| 13 | 19 | catch-up | 307 | 36.9 | 12 | 110 | 42 | 11 | 1 | 0/0/250/250 | …/1,404,248/1,093,128 | 0/0/4,856/1,880 |
| 14 | 20 | catch-up | 551 | 42.4 | 12 | 201 | 56 | 11 | 1 | 0/0/250/250 | …/1,404,520/1,093,378 | 0/0/4,584/1,630 |
| 15 | 21 | catch-up | 476 | 37.6 | 12 | 114 | 51 | 11 | 1 | 0/0/250/250 | …/1,404,804/1,093,628 | 0/0/4,300/1,380 |
| 16 | 22 | catch-up | 341 | 36.1 | 12 | 114 | 30 | 11 | 1 | 0/0/250/250 | …/1,405,092/1,093,878 | 0/0/4,012/1,130 |
| 17 | 23 | catch-up | 436 | 37.9 | 12 | 116 | 49 | 11 | 1 | 0/0/250/250 | …/1,405,361/1,094,128 | 0/0/3,743/880 |
| 18 | 24 | catch-up | 409 | 36.6 | 12 | 137 | 45 | 11 | 1 | 0/0/250/250 | …/1,405,631/1,094,378 | 0/0/3,473/630 |
| 19 | 25 | catch-up | 405 | 37.0 | 12 | 102 | 38 | 11 | 1 | 0/0/250/250 | …/1,405,914/1,094,628 | 0/0/3,190/380 |
| 20 | 26 | catch-up | 342 | 38.7 | 12 | 84 | 21 | 11 | 1 | 0/0/250/250 | …/1,406,201/1,094,878 | 0/0/2,903/130 |
| 21 | 27 | catch-up | 472 | 42.4 | 12 | 106 | 29 | 13 | 1 | 0/0/250/130 | …/1,406,474/**1,095,008** | 0/0/2,630/0 |
| 22 | 28 | catch-up | 124 | 34.9 | 12 | 64 | 3 | 11 | 1 | 0/0/250/0 | …/1,406,753/… | 0/0/2,351/0 |
| 23 | 29 | catch-up | 157 | 35.2 | 12 | 65 | 3 | 11 | 1 | 0/0/250/0 | …/1,407,052/… | 0/0/2,052/0 |
| 24 | 30 | catch-up | 131 | 35.0 | 12 | 64 | 3 | 11 | 1 | 0/0/250/0 | …/1,407,338/… | 0/0/1,766/0 |
| 25 | 31 | catch-up | 334 | 35.0 | 12 | 61 | 3 | 11 | 1 | 0/0/250/0 | …/1,407,621/… | 0/0/1,483/0 |
| 26 | 32 | catch-up | 131 | 35.0 | 12 | 64 | 3 | 11 | 1 | 0/0/250/0 | …/1,407,905/… | 0/0/1,199/0 |
| 27 | 33 | catch-up | 127 | 34.9 | 12 | 64 | 3 | 11 | 1 | 0/0/250/0 | …/1,408,172/… | 0/0/932/0 |
| 28 | 34 | catch-up | 156 | 35.3 | 12 | 63 | 3 | 11 | 1 | 0/0/250/0 | …/1,408,472/… | 0/0/632/0 |
| 29 | 35 | catch-up | 245 | 37.2 | 10 | 57 | 1 | 10 | 1 | 0/0/250/0 | …/1,408,737/… | 0/0/367/0 |
| 30 | 36 | catch-up | 285 | 38.2 | 10 | 57 | 1 | 10 | 1 | 0/0/250/0 | …/1,409,023/… | 0/0/81/0 |
| 31 | 37 | catch-up | 167 | 35.7 | 12 | 68 | 3 | 12 | 1 | 0/0/68/0 | 641/948/**1,409,104**/1,095,008 | 0/0/0/0 |
| 32 | 38 | grace | 202 | 48.5 | 17 | 52 | 1 | 12 | 0 | 0/0/0/0 | unchanged | 0/0/0/0 |
| 33 | 39 | grace | 126 | 38.8 | 14 | 43 | 1 | 11 | 0 | 0/0/0/0 | unchanged | 0/0/0/0 |

**Sales lines.** A cycle advances the watermark by about 280 although it reads 250 rows. The watermark counts every sales-line id, while the collector reads only types 1 and 4.

**Cycle 1 work.** Besides the four streams, cycle 1 also:

- read 513 sales lines of 55 bills through their bills;
- reconciled 200 rows per stream;
- rechecked 250 kitchen orders and 254 kitchen lines.

**Deletes.** The single DELETE in each catch-up cycle is the matcher's cleanup of stale *automatic* match groups. Supervisor-confirmed groups are never touched, and the evidence check confirmed none changed.

### 3.1 Summary

| | Median | P95 | Max | Total |
|---|---|---|---|---|
| Wall time per cycle, all 33 (ms) | 342 | 800 | 1,978 | 12,880 |
| Catch-up cycles only, 31 (ms) | 363 | 862 | 1,978 | 12,550 |
| App statements per cycle | 156 | 306 | 517 | 5,354 |
| Quinos statements per cycle | 12 | 17 | 22 | 420 (as reported by the collector; the statement listener counted 422, including the read-only session setting) |
| Peak memory per cycle (MB) | 36.6 | 44.1 | 48.5 | process peak 49.6 |

**Statement mix over all cycles:** SELECT 3,551, INSERT 1,015, UPDATE 757, DELETE 31.

**Database time.** App database time totalled 3.33 s. The longest single statement was 26.7 ms, an update of `kitchen_collector_runs`.

**Memory.** 24.6 MB before cycle 1, about 33 MB at the end. No growth across cycles.

**Write statements by table:**

| Table | Statements |
|---|---|
| activity_events | 742 |
| work_items | 368 |
| collector_state | 270 |
| sales_line_snapshots | 119 |
| bill_relations | 95 |
| match_groups | 73 |
| collector_runs | 66 |
| bill_snapshots | 29 |
| coverage_periods | 12 |
| source_lines | 11 |
| source_orders | 10 |
| line_links | 8 |

### 3.2 Compared with the 6C.2D SQLite results

| | 6C.2D on SQLite (isolated, quarter batches) | 6C.2E on MariaDB (live) |
|---|---|---|
| Catch-up cycles | 31 | 31 (+2 grace) |
| Catch-up wall time | 13.0 s | 12.55 s |
| App statements, catch-up cycles | 5,220 | 5,234 |
| Quinos statements, catch-up cycles | 478 | 389 |
| First cycle | 1,908 ms, 530 statements | 1,978 ms, 517 statements |

The isolated rerun of *this* catch-up (same seed, same batches, 2 empty cycles at the end; Part 4.6) gave 33 cycles, 5,322 statements, 13.4 s and 503 Quinos statements.

**Why MariaDB used fewer Quinos statements.** The kitchen recheck is throttled by wall-clock time:

- the real cycles ran about 1 s apart, so the recheck ran less often;
- the isolated harnesses step the clock 20 s per cycle, so they trigger it more often.

The data written is identical (Part 4.6).

**Optimisation opportunity (not changed).** Activity events took 742 insert statements for about 2,050 events. The batch writer groups only consecutive rows with the same columns, and events of different types carry different columns. Batching them would mean either:

- padding every row to the full column set; or
- grouping by column set before inserting.

The same happens on SQLite.

---

## Part 4. Final reconciliation

### 4.1 Completeness

| | Quinos up to the boundary | Stored |
|---|---|---|
| Kitchen orders | 641 | 641 |
| Kitchen lines | 948 | 948 |
| Sales lines of types 1 and 4 after 1,400,281 | 7,818 | 7,818 |
| Sales-line snapshots | | 13,625 |
| Activity events | all events of the classified types | stored once each (distinct Quinos ids) |

**Missing:** 0. **Duplicates:** 0. **Work items:** every kitchen line with a quantity has at least one; 964 in total, 17 mapped to TEST-KDS and 947 unassigned. **Kitchen matching:** 928 lines linked, 20 unlinked.

### 4.2 The 152 Back Office records

**All 152 are present** on the live database, between 9 Dec 10:46 and 23 Dec 15:10. They are the same records as on the 6C.2D copy.

| Event type | In the window | All time |
|---|---|---|
| `backoffice_save` | 99 | 115 |
| `item_maintenance` | 51 | 56 |
| `printer_maintenance` | 2 | 2 |
| **Total** | **152** | 173 |

They are kept as configuration evidence: a save is a recorded fact. They are not treated as an observed effective configuration (order-integrity.md, 3.3a).

### 4.3 Historical configuration uncertainty

**Preserved.** The configuration stream has coverage periods:

- 22 Dec 15:32 (one point);
- 24 Dec 08:58 (run 6, one point);
- from 24 Dec 12:11:59, open.

Between 22 Dec 15:32 and 24 Dec 08:58 no configuration was read. Lines sent in that gap keep the routing basis `config_unobserved` and are never promoted to confirmed.

| Routing basis of sales-line snapshots | Count |
|---|---|
| current_config | 12,870 |
| config_unobserved | 546 |
| snapshot_bracketed | 180 |
| snapshot_at_send | 29 |

Missing kitchen records found in the gap are therefore classed **probable**, not confirmed (Part 4.4), with the configuration explanation attached.

**Evidence preserved:**

- after every cycle and at the end, no stored row was lost or changed outside its allowed columns;
- no supervisor-confirmed link or match group changed;
- the one supervisor-managed case (finding #12, `INCIDENT_PAPER_TICKET_MISSING`: decided, assigned, 1 note) was hashed before and after the check and is unchanged.

**No acknowledgement or preparation alert from historical imports:**

- no monitor exception and no acknowledgement or preparation event;
- the check skipped 17 lines as observation-only;
- the 947 unassigned work items stay `pending` with no workflow.

### 4.4 Bills asked about

**Bill 186108: 7 probable missing kitchen records**, all `TXN_PROBABLE_NOT_OBSERVED`, level probable, reason `config_unobserved`:

| Finding | Item |
|---|---|
| #43 | Chicken and Mushroom Pizza |
| #44 | Pepperoni Pizza |
| #45 | BBQ Chicken Wings |
| #46 | Sliced Klepon Cake |
| #48 | Gundaling Farm Steak, 1 of 2 |
| #49 | Steak Condiment, 1 of 2 |
| #50 | Mushroom Cream Soup, 1 of 2 |

Each finding carries the printer slots in force and the configuration gap. They are probable, not confirmed, because the configuration at send time (23 Dec 13:52–14:17) was not observed.

**Bill 186094: 2 probable**, same code, level and reason:

| Finding | Item |
|---|---|
| #41 | Avocado Mouse, sales line 1,408,820 |
| #42 | Sliced Pineapple Cake |

**Bill 186101: no finding.** The Take Away Food group is matched. Earlier phases had reported it as short after a logged transfer (6C.2B, F.3); that false positive is gone.

**Bill 186078: two lines not assessed. A coverage limitation, not a missing record.** See Part 4.5.

**Kitchen line 401: linked as intended.**

- **The kitchen record:** Take Away Food, 13 Dec 16:22, bill 185403.
- **The link:** sales line 1,402,801 on bill 185417, pass 2, medium confidence.
- **Criteria:** moved bill, transfer remark (`TRNS FROM … by` a staff name), same description, same quantity.

**The five asian-printer records: still unresolved.** Records 370, 472, 477, 513 and 516 stay `TXN_KITCHEN_LINE_UNLINKED` (#52, #58–#61). No new evidence exists: no transfer log, remark or sales line explains them. Also on the asian printer:

- records 412 and 433–436 are `TXN_KITCHEN_LINE_MOVED_OUT` (#53–#57);
- line 929 (bill 186135) is `MOVED_OUT` (#64).

### 4.5 Bill 186078: why two lines were not assessed

**What Quinos shows** (SELECT only):

- 23 Dec 11:17:26: bill 186076 (Balkon B02) opened.
- 11:17:38 and 11:17:52: Iced Cinnamon Coffee ×3 and Hot Cinnamon Coffee ×1 rung up.
- 11:17:55: both sent to the BAR PRINTER as kitchen records 551 and 552.
- 11:24:17: bill 186078 (HALL F02) opened.
- Later: the two coffee lines (1,408,483 and 1,408,484) moved to bill 186078. They kept their ids and creation times. There is **no** transfer log, no table-change log and no `TRNS FROM` remark.
- Bill 186076 closed with total 0.

This is the unlogged merge first described in 6C.2A.

**Why the lines were not assessed.** The portal first saw both coffee lines in run 6 (24 Dec 08:58:44), already on bill 186078. Run 6 was a single cycle, and the next cycle came 3.2 hours later. A line is assessed only when collection covered both its first sight and the 300 s after it. The coverage period of run 6 ended with the collector stopped, so 08:58:44 + 300 s is not covered.

The check counted exactly these two lines as `outside_coverage`. They are the only lines of bill 186078 with a kitchen printer and no link; the bill's other 48 such lines are linked.

**Consequence.** Neither a "probable missing" finding nor an "unlogged move candidate" was raised. The two kitchen records 551 and 552 on bill 186076 show as `TXN_KITCHEN_LINE_UNLINKED` instead. That is true but less helpful.

In the 6C.2B replay, where collection was continuous, the same case produced 2 `TXN_UNLOGGED_MOVE_CANDIDATE` (review) and cleared the unlinked findings. The proposed rule change in Part 6.2 would restore that result.

### 4.6 Compared with the isolated acceptance

**Two comparisons:**

1. **The live database after the catch-up** against an isolated rerun of the same catch-up, run from the same seed with the same batches and 2 empty cycles: **identical**, 0 rows differing, time and run-id columns ignored.
2. **The live database after the check** against the 6C.2D isolated acceptance (`v-live-new-q2`), using the same verification script. **Every section is identical:**
   - completeness;
   - bills;
   - asian-printer records;
   - work items and their events;
   - legacy settings;
   - monitor exceptions;
   - paper;
   - open and cleared exceptions;
   - links and kitchen matching;
   - routing basis;
   - coverage.

**Differences, all explained:**

| Difference | Why |
|---|---|
| First-seen and run times; run ids 7–39 | Real time instead of the harness clock |
| 33 cycles here, 31 in 6C.2D | The 2 grace cycles you approved. They read nothing. |
| Fewer Quinos statements (389 vs 478 for the catch-up) | Wall-clock recheck throttle (Part 3.2) |
| Check run names | Generated per run |
| Order of codes in 4 grouped `ROUTING_CAUSE` summaries | The grouping reads children without an `ORDER BY`. Cosmetic. |
| Ids of the 3 auto-clear events written in the same second | Same reason. Recommendation: sort both by id. |

---

## Part 5. Integrity check

### 5.1 Write scope, confirmed before running

The real check was preceded by the same check on an isolated SQLite copy of the caught-up database, with every other connection blocked. It wrote only:

- exceptions (44 inserts, 77 updates);
- subjects (159);
- observations (62);
- findings (120 inserts, 1 update);
- exception events (59);
- 2 work-item updates and 1 work-item event: the acknowledgement reconciler recorded that one line's sales line was cancelled, so `source_cancelled` events went from 7 to 8. The work item stays `pending`, with no workflow.

It read and wrote the app database only: no Quinos access, no mail.

**Safeguards on the real check:**

- refused to run if a marker of an earlier real check existed, and wrote the marker first, so a second check cannot run by mistake;
- required run 39 to be the last run, all runs ok, no backlog, streams at the boundaries, observation mode;
- hashed supervisor-managed exceptions, notes, recovery, service and configuration rows before and after;
- set mail to the in-memory `array` transport.

**Result:**

| | |
|---|---|
| Exit | 0 |
| Time | 2.44 s |
| Peak memory | 55.2 MB |
| SELECTs | 521 |
| Writes | **the same tables and counts as the copy** |
| Writes outside that scope | none |
| Other connections | none |
| Mail | 0 |
| Supervisor-managed rows | unchanged |
| Exceptions | 40 before, **84 after** |

### 5.2 Findings by severity

| Severity | Open | Auto-cleared | Resolved |
|---|---|---|---|
| warning | 31 | 2 | 1 |
| review | 10 | 1 | 0 |
| info | 35 | 1 | 0 |
| error | 0 | 3 | 0 |
| **Total** | **76** | **7** | **1** |

### 5.3 Open findings by type

| Code | Severity | Open | What it is |
|---|---|---|---|
| `TXN_KITCHEN_LINE_UNLINKED` | warning | 14 | See 5.5 |
| `CFG_NO_PRINTER_NOT_EXCLUDED` | info | 13 | Active items with no printer and no no-preparation rule (grouped under one `ROUTING_CAUSE`) |
| `TXN_PROBABLE_NOT_OBSERVED` | warning | 9 | Probable missing kitchen records (186108 ×7, 186094 ×2) |
| `TXN_VOID_AFTER_SEND` | info | 8 | Lines voided after they were sent (4 new) |
| `ROUTING_CAUSE` | review | 6 | Groups: printers #17, #14, #2, #5, #12; no-printer items |
| `TXN_KITCHEN_LINE_MOVED_OUT` | info | 6 | Kitchen records whose sales line left the bill (asian 412, 433–436; line 929) |
| `CFG_MODIFIER_OWN_ROUTING` | info | 5 | Modifiers with their own printer slots |
| `ROUTING_UNMAPPED_PRINTER` | review | 4 | Kitchen printers #2, #5, #12 and #14 have no portal station |
| `COL_COVERAGE_GAP` | warning | 3 | 22 Dec 15:07–15:14 and 15:14–15:32; 24 Dec 08:58–12:11 (3.2 h, run 6 to the catch-up) |
| `TXN_DUPLICATE_KITCHEN_RECORD` | warning | 3 | Bills 183828, 185729 and 186135; see 5.6 |
| `ROUTING_KDS_INACTIVE` | info | 2 | Printers #17 (asian) and #2 (BILL PRINTER) are inactive in Quinos but still Kitchen Display |
| `CFG_ONLY_INACTIVE_PRINTERS` | warning | 1 | 80 items print only to the inactive BILL PRINTER #2 (the gelato counter) |
| `ROUTING_NAME_SUBSTRING` | warning | 1 | "BILL PRINTER" (#2) is part of "BILL PRINTER 2" (#9) |
| `ROUTING_NAME_WHITESPACE` | info | 1 | "cake printer " (#14) has a trailing space |

### 5.4 Classifications

**Missing kitchen records:**

| Level | Count |
|---|---|
| confirmed | 0 |
| probable | **9** (186108 ×7, 186094 ×2) |
| uncertain / possible | 0 |

None can be confirmed: every one falls in the configuration gap of 22–24 Dec.

**Evidence classes on finding rows:**

| Class | Rows |
|---|---|
| confirmed | 106 |
| inferred | 91 |
| uncertain | 27 |
| unavailable | 8 |
| outside_coverage | 6 |

**Lines the check skipped instead of judging:**

| Reason | Lines | Meaning |
|---|---|---|
| `routing_basis_unavailable` | 4,427 | Lines older than the first item snapshot (Oct–Nov): their routing is unknown |
| `not_routed_before_logged_change` | 97 | No kitchen printer before a logged item change |
| `not_routed` | 16 | No kitchen printer |
| `outside_coverage` | 2 | Bill 186078's coffees (Part 4.5) |
| `in_short_group` | 2 | Part of a short match group, judged as a group |
| `bill_voided` | 1 | |

**Transaction detection:**

- 25 detections, 25 created, 1 cleared, 0 held;
- scope since 23 Dec 12:23:51, not widened.

**Configuration detection:**

- 27 detections: 11 created, 16 observed again, 3 cleared;
- 11 grouped under causes.

**Possible transfers.** The 6 `MOVED_OUT` findings, and kitchen line 401 linked through its moved bill. No `TXN_UNLOGGED_MOVE_CANDIDATE` was raised; see Part 4.5 for why 186076 → 186078 did not produce one.

**Legacy routing:**

- No printer is classified legacy on the live database, and there are no legacy `kitchen_settings` rows.
- Printer #17 (asian) is mapped to TEST-KDS. Its records therefore count as mapped, and the two findings under printer #17's `ROUTING_CAUSE` group explain it.
- Part 7 proposes classifying it legacy.

**Paper:**

- 0 claims that paper was printed: a kitchen record is never reported as paper;
- 6 `PAPER_NOT_OBSERVABLE`.

### 5.5 The 14 unlinked kitchen records

| Records | Bill / period | Assessment |
|---|---|---|
| 370, 472, 477, 513, 516 | asian printer | Unresolved; no new evidence (Part 4.4) |
| 551, 552 | 186076, 23 Dec, cinnamon coffee | **Real records whose sales lines moved to 186078 without a log.** The finding is true, but the better classification (unlogged move candidate) needs the coverage change of Part 6.2. |
| 38, 139, 147, 273, 276, 286, 289 | Take Away Food, Oct–Nov | From earlier phases. Before the first item snapshot; the matcher cannot prove a link. |

### 5.6 False positives

| Finding | Verdict |
|---|---|
| 186101 (earlier "short after transfer") | **Gone.** No finding. |
| 186076 records 551/552 unlinked | **Not false.** The records really have no sales line on their bill. It is the weaker of two true descriptions (Part 4.5). |
| `TXN_DUPLICATE_KITCHEN_RECORD` on 185729, "2 kitchen records for 0 sales lines" (Take Away Food, quantity 4) | **Probably a misclassification.** With no sales line on the bill, "duplicate" is the wrong word; the records look moved out or unlinked. Recommend a review in 6C.3 planning: a group with 0 sales lines should be reported as unlinked or moved out, not as a duplicate. Not changed. |
| Duplicates on 183828 and 186135 | Plausible true surpluses: 2 kitchen records for 1 sales line, quantity 2 against 1. Already reported for 183828 in Phase 1A. |
| `ROUTING_NAME_SUBSTRING` on BILL PRINTER / BILL PRINTER 2 | True configuration risk; no items use #9 today |

### 5.7 Auto-cleared findings

Four findings that were open before the check moved to `auto_cleared`. Auto-clear applies only to `open` findings, never to decided cases.

| Finding | Code | Reason recorded |
|---|---|---|
| #14 | `COL_COLLECTOR_STALE` | Collection resumed |
| #32 | `CFG_SLOTS_FULL` | The current configuration no longer shows this condition |
| #35 | `CFG_SNAPSHOT_STALE` | The configuration was read again |
| #36 | `CFG_NO_KDS_PRINTER` | The current configuration no longer shows this condition |

The 3 earlier auto-cleared findings stay as they were. The one resolved, supervisor-managed case (#12) was not touched.

---

## Part 6. Technical review (recommendations only; nothing changed)

### 6.1 `insertOrIgnore` in the work-item builder

**Where.** `WorkItemBuilder::sync()` inserts work items in chunks of 200 with `insertOrIgnore` (`app/Services/Kitchen/Monitor/WorkItemBuilder.php`, around line 149).

**How the builder finds new lines.** Its cursor is `max(source_line_id)` of existing work items: lines with a higher id are processed.

**Why IGNORE was used.** The unique key `(source_line_id, station_key)` makes a repeated or concurrent run harmless.

**What else IGNORE suppresses.**

On MariaDB, `INSERT IGNORE` turns more than duplicate-key errors into warnings, even in strict mode (the app connection is strict):

- **Too-long strings are truncated.** For example a routing note over 255 characters; today `mb_substr` prevents this.
- **NULL into a NOT NULL column** is stored as the implicit default (`''`, `0`, or a zero date) instead of failing. Examples: `assignment`, `timing_basis`, `status`.
- **Out-of-range numbers are clipped.**
- **Rows that fail a check are skipped**, for example the `json_valid` check MariaDB attaches to JSON columns such as `printer_ids`.

On SQLite, `INSERT OR IGNORE` **skips the whole row** on a NOT NULL, CHECK, PRIMARY KEY or UNIQUE violation.

**Can it cause incomplete work items? Yes, in two ways, both silent:**

1. **A missing work item.** If a row is skipped and a later line in the same batch is inserted, the cursor moves past the skipped line. It never gets a work item, and nothing reports the gap. The method returns `created` but nobody compares it with the number of rows planned.
2. **A wrong work item.** On MariaDB a row with a NULL in a required column is stored with an empty or zero value. For example, a work item with an empty assignment or timing basis.

Neither happens today: every value is built in code, and the tests and this acceptance found 0 gaps. But nothing would detect it if a future change introduced a bad value.

The collector lock and the cycle transaction make concurrent builders unlikely. So in practice the duplicate case IGNORE was meant for does not arise inside a cycle.

**Recommendation:**

1. Replace `insertOrIgnore` with the 6C.2D pattern:
   - read the existing `(source_line_id, station_key)` pairs for the batch's lines;
   - drop the rows that already exist;
   - insert the rest with a plain chunked INSERT.

   A real conflict or invalid value then fails the cycle, which rolls back and is retried by the next cycle, as everywhere else in the collector.
2. If a smaller change is preferred first, assert `created === count(rows planned)` and fail the cycle otherwise. That catches skipped rows on both databases. It does not catch MariaDB's silently defaulted values.
3. Add a completeness invariant to `kitchen:check` or the health page: every kitchen line with a quantity above the cursor's floor has at least one work item, or a recorded reason for none (legacy, excluded).

**Regression tests to require:**

| Test | Expectation |
|---|---|
| A work item planted for a line in the batch | The cycle fails and rolls back; the next cycle completes. Or, with the preload, the planted row is skipped knowingly and the rest are inserted. |
| A NULL in a NOT NULL column (forced through a test seam) | The cycle fails. Never a skipped row, never an empty value. |
| A routing note over 255 characters | Cut by the code, not by the database |
| Completeness after `sync()` | Every eligible line has a work item, or a reason for none; a planted gap is detected |
| Two `sync()` calls in a row | The second creates nothing (idempotent) |
| Two builders at once on MariaDB (the existing concurrency harness) | No duplicate, no gap, no deadlock left unhandled |
| MariaDB strict mode | A truncation or invalid-JSON case fails instead of producing a warning |

### 6.2 Bill 186078: the proposed coverage-rule change

**Today.** A line is assessed only when collection covered its first sight and the 300 s after. Records collected during a long gap, or read once and then not again for hours, are never assessed, however complete the data later becomes.

**Proposal.** Judge a late row by how far the **kitchen stream** has been read in source time, not by wall-clock coverage at first sight.

A sales line sent at time T can be judged once the kitchen-orders stream has been read to source time T plus a terminal-skew tolerance. The tolerance would be about 900 s, to be confirmed from terminal clock measurements; none are recorded on the local database yet.

If no kitchen record has appeared by then, the line is "not observed after the fact".

**Safeguards the change needs:**

1. **Quinos cleanup window.** Quinos deletes bumped kitchen orders after about 7 days. Only assess when the range was read within 7 days of its source time; otherwise the absence proves nothing.
2. **Label and severity.** Mark the result as a historical assessment, made after the fact, with lower severity than a live finding. It must not raise an acknowledgement or preparation alert.
3. **Hold while behind.** Hold the line while the kitchen stream is behind T plus the tolerance; never judge from a partial read.
4. **Ids are not time-ordered.** Kitchen-order ids are not in time order across terminals. Progress must be the source time *reached*, with the tolerance, not the id watermark.
5. **Move candidates first.** Before declaring a line not observed, run the unlogged-move search. For 186078 that would pair kitchen records 551/552 (bill 186076, same description and quantity, 3–17 s after the sales lines, source bill closed at total 0) with sales lines 1,408,483/4. It would then raise `TXN_UNLOGGED_MOVE_CANDIDATE` (review), as the continuous 6C.2B replay did, instead of 2 probable-missing findings plus 2 unlinked.

**Regression tests to require:**

| Test | Expectation |
|---|---|
| 186078 fixture (lines first seen in a one-cycle run followed by a long gap) | 2 `TXN_UNLOGGED_MOVE_CANDIDATE`; records 551/552 no longer unlinked; no `TXN_PROBABLE_NOT_OBSERVED` |
| Range read more than 7 days after its source time | Not assessed (reason recorded) |
| Kitchen record arriving inside the skew tolerance | No finding |
| Kitchen stream behind T plus tolerance | Line held, not judged |
| Line already judged by the live rule | No second finding (no duplicate with the live rule) |
| 186108 / 186094 | Unchanged: the same 9 probable findings |

---

## Part 7. Proposed five-station configuration (preview only; not applied)

### 7.1 Proposal

All five stations would be in **observation only** at first, the current default, so nobody is alerted until each station is signed off.

| Station | Code | Quinos printer (role prepare) | Notes |
|---|---|---|---|
| Main Kitchen | MAIN | KITCHEN PRINTER (#1) | |
| Pizza | PIZZA | PIZZA PRINTER (#12) | |
| Beverage Bar | BAR | BAR PRINTER (#5) | |
| Cake & Dessert | CAKE | cake printer (#14) | Quinos name has a trailing space (`ROUTING_NAME_WHITESPACE`) |
| Gelato Bar | GELATO | BILL PRINTER (#2) | Inactive in Quinos but still Kitchen Display. This is how the gelato counter receives orders; leave it on. |

**Other changes, also proposals only:**

- **TEST-KDS (#1):** end its assignments. It is acceptance test data, not a Gundaling station.
- **asian printer (#17):** classify as **legacy**. The kitchen no longer works from it, but Quinos still writes kitchen records for it next to the KITCHEN PRINTER. A legacy printer with no station creates no work; missing records are still investigated. Never inferred from the inactive flag, so this needs your confirmation.

**Routing rules, all on printer #2 (BILL PRINTER), using only items seen there:**

| Subject | Action | Why |
|---|---|---|
| Item T.Skip (#1989) | instruction | A topping instruction: shown with its gelato, not separate work |
| Item G.Coffee (#2636) | follow parent | A flavour of its gelato |
| Item S.Martabe (#2637) | follow parent | A sauce of its gelato |
| Item Coffee Gelato (#2634) | follow parent | A flavour of its gelato |
| Category Merchandise (#19) | exclude | The tumbler and key ring sold at the gelato counter need no preparation |

### 7.2 How the preview was made

- **Isolation:** a SQLite copy of the live database after the check, with every other connection blocked. No other connection was used.
- **The proposal:** inserted into the copy only, back-dated to 1 Oct so it is in force for every historical line.
- **Placement:** `WorkItemBuilder::simulate()` placed all 948 kitchen lines before and after. It is the same preview path the routing-rule screen uses, and it writes nothing.
- **Sanity check:** the "before" placements equal the work items stored on the live database for every line (0 differences).

This is a *what-if over history*. If applied for real, assignments and rules take effect from the time they are applied. Existing work items keep their station; rules never move existing work.

### 7.3 Impact

**Work items per station** (a line can create more than one):

| Window | Before | After |
|---|---|---|
| 23 Dec service day (421 lines) | unassigned 421, TEST-KDS 16 | MAIN 158, BAR 147, GELATO 84, PIZZA 30, CAKE 13. **Unassigned 0.** 2 excluded. |
| Since TEST-KDS was set up (22 Dec 16:34, 422 lines) | unassigned 421, TEST-KDS 17 | Same as above. 1 asian-only line gets no work (legacy). |
| All history (948 lines) | unassigned 947, TEST-KDS 17 | The above, plus 527 asian-printer lines from Oct–Nov with no work (legacy) |

**Moves:**

| Before → after | Lines | Printers | Examples |
|---|---|---|---|
| unassigned → no work (legacy #17) | 526 | asian printer | Gundaling Farm Steak, Take Away Food (Oct) |
| unassigned → BAR | 147 | BAR PRINTER | Hot Kopi Gula Aren, Hot Americano |
| unassigned → MAIN | 129 | KITCHEN PRINTER | Popcorn Chicken, Gundaling Fried Rice |
| unassigned → GELATO | 84 | BILL PRINTER | Gelato Single 120 Gr, T.Skip, G.Coffee |
| unassigned → PIZZA | 29 | PIZZA PRINTER | Mushroom Pizza |
| TEST-KDS + unassigned → MAIN | 16 | KITCHEN + asian | Extra Cabe Bakso, Take Away Food |
| unassigned → CAKE + MAIN | 12 | cake + KITCHEN | Creme Brulee, Sliced Klepon Cake |
| unassigned → excluded | 2 | BILL PRINTER | Tumbler Milk Cow, Gantungan Kunci Sapi |
| TEST-KDS → no work (legacy #17) | 1 | asian printer | Take Away Food (22 Dec) |
| unassigned → CAKE | 1 | cake printer | Fruit Pie Sliced |
| unassigned → MAIN + PIZZA | 1 | PIZZA + KITCHEN | Take Away Food Pizza |

**Rules used:**

- T.Skip instruction: 38 lines;
- G.Coffee: 4;
- S.Martabe: 3;
- Coffee Gelato: 1;
- Merchandise exclude: 2.

Every gelato modifier was placed with its parent at GELATO.

**Expected effect on findings.** This was not checked: that would need a second check, which this phase does not allow.

- `ROUTING_UNMAPPED_PRINTER` for #2, #5, #12 and #14 should clear, because each would have a station.
- Printer #17 would report `CFG_LEGACY_PRINTER_ROUTED` (information) instead of `ROUTING_UNMAPPED_PRINTER`.
- `ROUTING_KDS_INACTIVE` for #2 and #17 stays, by design: both are inactive in Quinos with Kitchen Display on, which should stay visible.

### 7.4 Decisions for you before any of this is applied

1. **Five stations.** Confirm the stations and their names, and that each starts in observation only.
2. **Printer #17.** Confirm it is a legacy printer. The alternative is to map it to Main Kitchen. Either way, 16 lines on 23 Dec printed on both #1 and #17 and land at Main Kitchen once.
3. **Dual-printed desserts.** 12 lines on 23 Dec (Creme Brulee, cakes) print on both the cake printer and the KITCHEN PRINTER, so they create work at both CAKE and MAIN. Is that how the kitchen works (Main plates them)? If not, add a category rule excluding desserts on printer #1.
4. **The four gelato modifier rules and the merchandise exclusion.** Confirm them. An exclusion creates no station work but still detects a missing kitchen record; the rule screen warns about this and suggests a no-preparation rule for items that never reach the kitchen.
5. **TEST-KDS.** End its two assignments when the real stations are applied.

Applying them is done on the station and routing-rule screens (preview, then apply), by someone with the permission. It is not part of this phase.

---

## Files

**Repository:**

- `docs/kitchen-operations/phase6c2e-implementation.md`: this document (new);
- `docs/kitchen-operations/roadmap.md`: status and a "Done: Phase 6C.2E" row.

No application code, test, migration or configuration file changed in this phase.

**Data:**

- `storage/app/kitchen-backups/20261224-phase6c2e-catch-up/`: the backup taken before the catch-up (43 tables, 16,468 rows, verified).
- Local database `db_gfs_dashboard`:
  - collector runs 7–39;
  - the caught-up records;
  - the results of the one integrity check (exceptions 41–84 and their findings, subjects, observations and events);
  - 2 work-item updates and 1 work-item event.

Scratch scripts and outputs (not in the repository) are in the session scratchpad, folder `p6c2e`:

- the safety, backup, catch-up, post-check, check and preview scripts;
- per-cycle JSON lines;
- SQLite copies taken after the catch-up and after the check;
- the copy check and the five-station preview.
