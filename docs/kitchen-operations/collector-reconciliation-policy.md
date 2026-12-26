# Collector reconciliation policy: late changes to closed bills

Phase 6E.4B, Part C. Applies to the kitchen-record collector (`App\Services\Kitchen\Sync\SalesSync`) and the integrity check (`IntegrityChecker::changedAfterClose`).

## 1. The defect

- In the Christmas Day replay (Phase 6E.4A), a sales line on bill 186219 had its quantity changed from 1 to 2 at 16:30, after the bill had closed at 11:26.
- The portal never saw the change. The collector read only open bills every cycle; a closed bill was read once more when it closed, then never again.
- A quantity change, a cancellation, a reopen, or a line moved off a closed bill was therefore invisible to the portal.

## 2. What Quinos offers to detect a change

| Indicator | Usable? | Why |
|---|---|---|
| `updated_at` or a modification time on `tbl_sales` / `tbl_sales_lines` | No | There is none we can rely on. |
| `tbl_sales.version` | Partly | Quinos increases it when the bill is saved. A line edit is not guaranteed to change the bill row, so a stable version does not prove the lines are unchanged. |
| `tbl_activity_logs` naming the bill (void, transfer, reprint, change table) | Yes, as a trigger | Read every cycle already. When new activity names a closed bill, that bill is read again at once. Not every change writes an activity row, so it is not enough alone. |
| Row values | Yes | The collector stores each row's values and compares them. A re-read shows any difference. |

Conclusion: re-read closed bills by primary key on a schedule, and immediately when new activity names them. Compare the values. Never scan a table.

## 3. Policy

| Setting (`kitchen.collector.closed_bill_recheck`) | Default | Meaning |
|---|---|---|
| `enabled` | true (`KITCHEN_CLOSED_BILL_RECHECK`) | Turns the recheck on. |
| `lookback_hours` | 24 | A bill is rechecked for 24 hours after it was seen closed, then never again. |
| `min_interval_seconds` | 300 | Never re-read a bill more often than every 5 minutes. |
| `max_interval_seconds` | 3600 | Never leave more than an hour between reads inside the lookback. |
| (interval rule) | age ÷ 4 | The interval widens with age: about every 5 minutes in the first 20 minutes after closing, every 15 minutes after an hour, hourly after 4 hours. |
| `per_cycle` | 25 | At most 25 recently closed bills re-read in one cycle. They go into the by-id bill read the collector already makes for bills that just closed, so they often add no query of their own. |
| `coalesce_seconds` | 60 | When one bill is due, bills due within the next minute come in the same query. |
| `lines_within_seconds` | 3600 | In the first hour after closing, the bill's lines are re-read too, because a line edit need not change the bill row. |
| `id_span` | 2000 | Candidates are chosen from the newest 2,000 stored bills (an index range), never the whole table. |

Also:

- A closed bill named by a new activity row or kitchen record in this cycle is re-read at once, with its lines.
- A bill whose version or values changed has its lines re-read, as before.
- A bill not returned by Quinos is marked removed (Quinos clean-up). Removal is recorded, never treated as a change by staff.
- **A bill first stored already closed** (read by a catch-up, or opened and closed while the collector was stopped) has no observed close time: the time it was seen closed is only when the collector first read it. Its age is taken from when it opened in Quinos, and it is left out once it opened before the lookback. Without this rule, every bill a long catch-up stored would count as just closed and be swept again every cycle (found in the 25 Dec replay: 896 bills, about 100 ms a cycle).
- **A scheduled re-read is a check, not new evidence.** An unchanged bill read by the rotation is not matched again; it goes back to the matcher only if a line is new, changed or gone. Matching it again hours later, against bills that arrived since, could change a first-observed link.

## 4. What is detected, and how it is shown

The integrity check compares what the collector observed after the bill was seen closed.

| Change | Detected as | Finding |
|---|---|---|
| Quantity changed on a line | line history `quantity` | `TXN_CHANGED_AFTER_CLOSE`, "quantity changed" |
| Cancellation (void) on a line | line history `void_quantity` | "cancellation" |
| A line moved to another bill (transfer or merge) | line history `quinos_sales_id` | "line moved", counted against both bills |
| Bill reopened | bill history `closed` 1 to 0 | "reopened" |
| Other line or bill fields (description, parent, invoice, table) | history of that field | named after the field |

Rules:

- **First observed, never backdated.** Each change carries the time the portal first read it. When it was made in Quinos is not recorded, and the finding says so.
- **One finding per bill and close.** The fingerprint is the bill and the time it was seen closed (or the reopen time). Later changes update the same finding.
- **Supervisor review.** Severity is `review`. There are two findings: the confirmed change, and an uncertain one ("correction, late addition or cancellation is for a supervisor to decide").
- **Not auto-resolved.** The code is not in the auto-clearable list. A supervisor's decision (resolved, rejected) is never overwritten by a later run.
- **Completed work is not changed.** Kitchen records and work items already recorded stay as they are. A changed quantity is evidence for review, not an instruction.
- **Other findings re-evaluate safely.** A line moved or voided after closing is seen by the existing checks (missing records, voids after send) on the next run, under their own rules.

Where it shows:

- The Exception Centre detail lists each change with its first-observed time ("Changes after closing").
- The Investigation summary says "The bill changed after it closed, for a supervisor to review", with a "Changed after closing" fact and the catalogue's first next step.

## 5. Query cost (estimated from the measured 25 Dec close times)

Method: the real 25 Dec close times (179 bills, 8.3 sales lines per bill on average) replayed through the recheck rule, on the isolated replay source (SQLite, read-only). The figures count the recheck's reads as if each were a query of its own. In the collector they share the by-id read when one is made anyway, so these are upper bounds. They do not include the queries the collector already makes.

### 5.1 Windows compared (60 s cycle, before coalescing)

| Lookback | Reads per bill | Extra bill queries a day | Bills read a day | Line rows read a day | Max bills in one query |
|---|---|---|---|---|---|
| 6 h | 14 | 706 | 2,506 | 10,430 | 12 |
| **24 h (default)** | 32 | 1,723 | 5,728 | 10,430 | 12 |
| 48 h | 51 | 2,707 | 9,129 | 10,430 | 12 |
| 24 h, fixed 5-minute interval (no widening) | 220 | 1,928 | 39,469 | 15,783 | 79 |

- A fixed 5-minute interval reads 7 times as many bill rows as the widening rule for the same coverage, so it was rejected.
- 6 hours misses an evening correction to a lunch bill; 48 hours adds 58% more reads for changes that are very rare after a day. 24 hours covers the trading day and the following morning's corrections.

### 5.2 Cycle interval and coalescing (24 h lookback)

| Collector cycle | Coalescing | Extra bill queries a day | Bill rows a day | In the busiest hour | Line queries a day | Line rows a day |
|---|---|---|---|---|---|---|
| 5 s (active) | none | 5,039 | 5,728 | 262 | 1,155 | 10,430 |
| **5 s (active)** | **60 s (default)** | **1,251** | **5,879** | **41** | **370** | **11,888** |
| 60 s | none | 1,723 | 5,728 | 60 | 493 | 10,430 |
| 60 s | 60 s | 920 | 5,891 | 29 | 271 | 11,829 |

"A day" is one trading day of bills: the 179 bills closed on 25 Dec, each followed for its full 24 hours (into 26 Dec). In steady state the bills of two days are coalesced together, so these are upper bounds. Recomputed on 26 Dec (`recheckcost2.json`); an earlier run that stopped 24 hours after the first close, so that bills closed late were not followed for their full 24 hours, gave 951 for the default and is superseded.

- Per minute: about one bill query at most (a primary-key `IN` list of up to 25 ids) and one line query (`sales_id IN`, indexed).
- Per hour on the busiest hour of 25 Dec: 41 bill queries reading 334 bills, and line queries reading about 1,500 rows.
- Per trading day: about 1,250 bill queries reading about 5,900 bill rows, and 370 line queries reading about 11,900 line rows.

### 5.3 Indexes

| Table | Index used | Checked |
|---|---|---|
| `tbl_sales` | `PRIMARY (id)` | Local copy (information_schema) |
| `tbl_sales_lines` | `sales_id` (two foreign-key indexes) | Local copy |
| `kitchen_bill_snapshots` (portal) | unique `quinos_sales_id` | Portal schema |

- The production schema (MySQL 5.0.21) was not inspected. It is expected to match, because the local copy is a copy of it, but this is **not verified**. Check it in the production verification before enabling the recheck there.
- No migration was needed. The recheck uses existing columns (`closed_seen_at`, `last_seen_at`).

### 5.4 Measured on the full 23 to 25 Dec catch-up

| Run | Quinos queries | App queries | Wall time | Peak memory |
|---|---|---|---|---|
| Phase 6E.4A (no recheck) | 244 | 3,728 | 18.7 s | 53.2 MB |
| Phase 6E.4B (recheck on, final) | 246 | 3,781 | 20.5 s | 53.3 MB |

### 5.5 Measured in the live-style replay

25 Dec 11:00 to 12:30, a cycle every 10 seconds (541 cycles), same seed, isolated copies:

| Run | Cycle median / p95 | Quinos queries | Extra | Bills re-read after closing |
|---|---|---|---|---|
| Re-read off | 36.1 / 429 ms | 6,638 | | 1 |
| Re-read on, before the first-stored-closed rule | 139.1 / 516 ms | 6,814 | +176 | 99 |
| **Re-read on, final** | **37.5 / 424 ms** | **6,709** | **+71** | **81** |

About 0.8 extra Quinos queries a minute at lunchtime, and no measurable cycle cost. Over the full 25 Dec replay (09:30 to 20:15) the cycle median is 87.2 ms with the re-read, against 87.9 ms in Phase 6E.4A without it.

## 6. Verified behaviour

Tests: `tests/Feature/Kitchen/ClosedBillRecheckTest.php` (10 tests).

- A quantity change on a bill closed an hour earlier is found within the widening interval, recorded with its first-observed time, and raised once for review.
- A cancellation and a line moved off a closed bill are each recorded.
- A reopened bill is recorded.
- Activity naming a closed bill re-reads it and its lines at once.
- At most `per_cycle` bills are read in one primary-key query, with no other `tbl_sales` query; after the lookback a bill is never read again.
- Two bills due within a minute are read in one query.
- An unchanged bill is read about 13 times in 6 hours, never closer than 5 minutes or further than an hour apart.
- A supervisor's decision is kept when more changes arrive.
- Bills a catch-up first stores already closed are aged from when they opened: 30 bills opened 3 days earlier are never swept; one opened 2 hours earlier is.
- A scheduled re-read of an unchanged closed bill does not match it again; a real change still does.

The live-style replay of 25 Dec with the late edit is in [phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md) (section 8.4). There the edit at 16:30 to a bill closed at 11:26 was first observed at 17:03, within the 60-minute maximum interval.

## 7. Not covered

- Changes made more than 24 hours after closing.
- Changes to a bill first stored already closed that opened more than 24 hours before (its close time is unknown).
- A line edited and changed back between two reads.
- Changes to fields the collector does not store.
- Quinos clean-up of closed bills after 7 days: removed rows are recorded as removed, never as a change.
