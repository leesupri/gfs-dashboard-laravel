# Phase 6E.4B: Christmas reliability remediation and missing-order investigation

Status: 2026-12-26, local development only, uncommitted, awaiting review. Phase 6E.5 and Phase 7 have not started.

Builds on the Phase 6E.4A Christmas Day validation ([christmas-day-peak-validation-2026-12-25.md](christmas-day-peak-validation-2026-12-25.md)), accepted as the real-world baseline. That report is kept unchanged; its corrections are in section 11.

**Measured or estimated.** Every figure is marked. *Measured* means run on this machine: local read-only Quinos copy (`db_gundaling`, MariaDB 10.5.6), isolated SQLite copies of the application database, or the test suite. *Estimated* means calculated from measured inputs by a model that is described next to it. Nothing ran against production, and no MySQL 5.0.21 figure is measured.

## 1. Summary

| Part | Result |
|---|---|
| A. Missing orders | Three saves with sales lines and no kitchen order: 186108 and 186094 (23 Dec), 186259 (25 Dec). The 23 Dec pair share a feature 186259 does not have, so **no common root cause is assumed**. No wider disruption: no id gaps, and neighbouring sends were written normally. A vendor-ready request is in [quinos-missing-order-investigation.md](quinos-missing-order-investigation.md) |
| B. Monitoring gaps | Gaps of any age stay visible and searchable on System Health, current or recovered, with their cause. One exception per gap. A configuration pause is not an outage. 11 tests from 5 minutes to 7 days, across midnight and with repeated restarts |
| C. Late changes to closed bills | Fixed. Recently closed bills are re-read by primary key on a widening schedule for 24 hours, and at once when new activity names them. A change is a supervisor review (`TXN_CHANGED_AFTER_CLOSE`), first observed, never backdated. Estimated from the real 25 Dec close times: about 1,250 extra bill queries and 370 line queries a day, at most 41 in the busiest hour. [collector-reconciliation-policy.md](collector-reconciliation-policy.md) |
| D. Delayed kitchen records | The 7-minute stall that raised 77 temporary alerts now raises one system warning (`COL_KITCHEN_STREAM_DELAYED`) and no per-item alert. A genuine missing record is still raised within about 20 minutes. Tested from 0 s to 60 min |
| E. Manager experience | The Investigation summary and the exception page now say: sale recorded, kitchen record observed or not, verification pending, monitoring interrupted, expected station, reprint, direct-payment context, paper not observable, and the next action |
| F. Historical regression 23 to 25 Dec | Expected results reproduced on isolated copies (23 Dec 9 lines on 2 bills, 24 Dec 4 on 1, 25 Dec 4 on 2). Four defects found by the regression and fixed, plus two touch and focus defects found by the browser check (section 8.2). No duplicates, losses, unsupported matches or overwritten supervisor decisions |
| G. Performance | Catch-up of the three days: 246 Quinos queries (244 before), 20.5 s (18.7 s), 53.3 MB (53.2 MB). Live cycle median 87.2 ms (87.9 ms before) with the re-read on. Worker model: 5 workers are enough at the Christmas peak; 6 add margin when two managers open slow reports together (estimate) |
| H. Verification | 1,441 tests (1,440 passed, 1 skip), simulator 170 of 170, analytics 57 of 57, build clean, 42 browser shots with 0 overflow and 0 contrast failures (section 13) |

## 2. Safety and scope

- Local `db_gundaling` read with SELECT only, through a guard that refuses any other statement (EXPLAIN included). Database identity checked before every read.
- No production access, no Quinos write, no write to the populated application database, no migration, no `.env` change, no permission change, no printer or terminal change, no physical printing, no mail, no scheduling, no permanent collector activation, no commit.
- Every replay ran on an isolated SQLite copy in the session scratch area.
- No new permission. No migration: the new behaviour uses existing columns.
- Employee and customer names are not shown. The vendor report uses stable pseudonymous codes.

## 3. Part A: missing-order investigation

Full report: [quinos-missing-order-investigation.md](quinos-missing-order-investigation.md) (vendor-ready, no names).

| Bill | Day, terminal | Lines without a kitchen record | What followed |
|---|---|---|---|
| 186108 | 23 Dec, `order4` | 7 of the first batch of 10 | Print checker twice, both pizzas reprinted |
| 186094 | 23 Dec, `order3` | 2 | Back; no checker, send or reprint |
| 186259 | 25 Dec, `order3` | 3 | Print checker three times on two terminals |

Comparison bills:

- 186154 (24 Dec) is consistent with Gelato direct payment.
- 186326 (25 Dec) is a zero-value packaging line on a helper bill.
- 186101 has every record.
- 186078 has possible movements.
- 185729 (19 Dec) is not missing.

### 3.1 Station-specific peaks (corrected clocks)

Times use the terminal offsets of section 2.1 of the vendor report. "Busier" is the share of the day's 15-minute windows with more lines for that station.

| Bill | Corrected save time | Expected station | Its lines in the 15 min around the save | Station's busiest 15 min | Share of windows busier | Inside the station's busiest hour |
|---|---|---|---|---|---|---|
| 186108 | 23 Dec 14:05:14 | KITCHEN | 9 | 20 (from 13:01) | 17.7% | No |
| | | PIZZA | 1 | 5 (from 13:42) | 33.8% | Yes (13:07 to 14:07) |
| | | cake | 0 | 4 (from 14:18) | 27.5% | No |
| 186094 | 23 Dec 14:04:14 | KITCHEN | 9 | 20 (from 13:01) | 17.7% | No |
| | | cake | 0 | 4 (from 14:18) | 27.5% | No |
| 186259 | 25 Dec 12:32:24 | KITCHEN | 14 | 29 (from 12:11) | 18.6% | Yes (12:03 to 13:03) |
| | | BAR | 15 | 27 (from 12:10) | 17.5% | Yes (11:59 to 12:59) |
| 186326 | 25 Dec 15:03:00 | KITCHEN | 6 | 29 (from 12:11) | 61.7% | No |
| 186154 | 24 Dec 12:46:47 | BILL (Gelato) | 0 | 17 (from 14:17) | 51.4% | No |

- Measured: none of the saves was in its station's busiest 15 minutes. Two of three incidents (186108 for Pizza, 186259 for both stations) fell inside the station's busiest hour; 186094 did not.
- Not supported: load as the cause. Many orders in the same hours were written normally, and timing alone does not show causation.

### 3.2 Gelato 186289: why no station was mapped (Additional B)

- Measured: the Gelato line on 186289 has a kitchen record on printer #2, but the record is linked to its sales line only by the third matching pass (same table, 138 s apart). That is a low-confidence link.
- Rule #28 (category 41 on printer #2 maps to the Gelato station) is applied only to confidently linked records, so the portal correctly did not assign a station from that link.
- The cause is the weak link, not the effective time of the rule (the rule was in force).
- This is why 80 of the 81 Gelato parents were assigned (correction C3, section 11).

## 4. Part B: monitoring gaps stay visible

What changed:

- `CoverageTracker::gaps()` returns every gap that ended in the window with its original start, however long ago it began. A 32-hour stop is one gap of 32 hours, not a gap that starts at the window edge.
- `CoverageTracker::current()` reports an interruption in progress. System Health, the Overview and Analytics show it as current.
- A scheduled collector switched off by configuration (`kitchen.collector.enabled` off) is recorded as `collector_disabled`. It shows as "Paused by configuration", at information severity, never as an outage. A stopped manual run is still a stopped collector.
- New `CoverageHistory` service: the interruption list, detail and cause labels.
- System Health has a new "Monitoring interruptions" section with a search by date, state (current or recovered) and minimum length, 10 per page. Each row shows start, end, length, cause, the kitchen and sales lines read afterwards by catch-up, and its exception.
- One `COL_COVERAGE_GAP` per interruption, with the start as its fingerprint, so a gap is never raised twice.
- The Investigation summary names any interruption over the bill's time span: "Monitoring interrupted 25 Dec 13:30 to 25 Dec 14:15 (45 min, collector stopped); records from then were collected afterwards, not live."

Tests (`CoverageHistoryTest`, 11 tests, 7 durations):

| Test | Shows |
|---|---|
| Original start, end and length kept after collection resumes | 5 min, 30 min, 2 h, 24 h, 32 h, 48 h and 7 days |
| One exception however often it is checked | No repeated exceptions |
| A gap older than the check window | Not raised again, still searchable |
| Spanning midnight | Both dates shown |
| Repeated stops and restarts | Separate interruptions, each with its own times |
| A current outage | Shown as current; records read later are catch-up |
| Configuration pause | A pause, not an outage |
| Stopped manual run | Still a stopped collector |
| System Health list and search | Filters work, and the list is paginated |
| Search usable by touch and keyboard | Fields, button and links at least 44 px on a phone; date fields show the focus outline |
| Investigation of a bill under an old gap | The interruption is named |

Consistency across pages: System Health, the Overview, Analytics coverage (Q10 and Q10b), the Kitchen Reports and the Investigation summary all read the same `kitchen_coverage_periods` rows. Q10b computes interruptions from those rows directly, so it cannot disagree with System Health. The check is in section 13.

## 5. Part C: late changes to closed bills

Policy, measurements and limits: [collector-reconciliation-policy.md](collector-reconciliation-policy.md).

- **Defect.** The 25 Dec replay changed line 1409892 on bill 186219 (closed at 11:26) from quantity 1 to 2 at 16:30. The portal never saw it, because closed bills were not read again.
- **Fix.** Recently closed bills are re-read by primary key:
  - on a widening schedule (age ÷ 4, between 5 and 60 minutes) for 24 hours;
  - at most 25 bills per cycle;
  - bills due within a minute are read together in one query;
  - lines are re-read in the first hour, or at once when new activity or a kitchen record names the bill;
  - a bill first stored already closed (by a catch-up) is aged from when it opened, and left out once it opened before the lookback;
  - a scheduled re-read of an unchanged bill is not matched again.
- **Finding.** `TXN_CHANGED_AFTER_CLOSE` (review):
  - each change carries the time it was first observed;
  - one finding per bill and close;
  - never cleared automatically;
  - a supervisor's decision is kept;
  - kitchen work already recorded is not changed.
- **Cost (estimated from the measured 25 Dec close times).** At the active 5-second cycle:
  - 1,251 bill queries a day reading about 5,900 rows;
  - 370 line queries reading about 11,900 rows;
  - 41 bill queries in the busiest hour;
  - at most one query of each kind per minute.
- **Indexes.** PRIMARY on `tbl_sales`, the `sales_id` index on `tbl_sales_lines`. Verified on the local copy only. The production schema must be checked in G1.
- **Measured in the replay.** Section 8.4: the late edit was first observed 33 minutes after it was made. Cycle median 37.5 ms with the re-read and 36.1 ms without (25 Dec 11:00 to 12:30), 0.8 extra Quinos queries a minute.

## 6. Part D: delayed kitchen-record arrival

### 6.1 The six conditions

| # | Condition | How it is told apart | Result |
|---|---|---|---|
| 1 | One item without a record, while other orders flow | Kitchen records keep arriving for others | Missing-record finding after the 5-minute grace, as before |
| 2 | Kitchen records late for everyone | Lag (linked records read later than their sales lines; terminal clocks cancel) or silence (no kitchen record while orders continue on two or more bills) | One system warning; item lines held as "verification pending" |
| 3 | A genuine failure during a delay | Still missing after grace + the measured delay, capped at 15 minutes | Raised, with the note that records were late at the time |
| 4 | Collector stopped, Quinos unreachable, portal database error | No successful cycle | Coverage gap; nothing inside it is a missing record |
| 5 | Paused by configuration | Configuration flag | Pause, information severity |
| 6 | Catch-up after an interruption | Rows stored as observed late | Retrospective; never held as a live delay |

Silence alone in a quiet period proves nothing and is not used. Settings: `stream_delay_min_seconds` 60, `stream_delay_escalation_seconds` 900, `stream_delay_window_seconds` 1200.

### 6.2 Delay matrix (measured, `KitchenStreamDelayTest`)

Each run has 40 bills. 5 are sent normally, then 20 have their kitchen records written late by the delay, then 15 are sent normally. A cycle runs every minute and a check every 5 minutes. In the "some never arrive" runs, 4 of the delayed bills get no record at all.

| Delay | False item alerts (all arrive) | Most lines held at once (all arrive) | System warnings | Genuine missing detected (some never arrive) | Detection time after the sales line |
|---|---|---|---|---|---|
| 0 s | 0 | 0 | 0 | 4 of 4 | 5 min |
| 30 s | 0 | 0 | 0 | 4 of 4 | 5 min |
| 2 min | 0 | 0 | 0 (1 when some never arrive) | 4 of 4 | 5 to 10 min |
| 5 min | 0 | 1 | 1 | 4 of 4 | 10 to 15 min |
| 7 min | 0 | 3 | 1 | 4 of 4 | 10 to 15 min |
| 10 min | 0 | 6 | 1 | 4 of 4 | 10 to 20 min |
| 15 min | 0 | 11 | 1 | 4 of 4 | 15 to 20 min |
| 30 min | 30, all auto-cleared | 15 | 1 | 4 of 4 | 20 min |
| 60 min | 35, all auto-cleared | 15 | 1 | 4 of 4 | 20 min |

- Measured: up to 15 minutes of delay, no item alert at all. Past the cap, items are raised so a real failure is never hidden longer than about 20 minutes. Those alerts clear by themselves when the late records arrive, and each says the stream was late at the time.
- Before this phase the same test at 7 minutes raised 3 false item alerts (`dm420.jsonl`).
- Further tests:
  - normal traffic never holds an individual missing record;
  - a finding already being worked keeps its status;
  - the manager sees one warning, and each bill shows its pending lines;
  - lines read by catch-up after an outage are never held (section 8.2).

### 6.3 Christmas Day replay with the 7-minute stall

Section 8.4.

## 7. Part E: manager-facing incident experience

No new permission and no unrelated redesign. Built in the existing components, following DESIGN.md and AntiSlop.

**Investigation summary** (`InvestigationSummary`, presenter only, no queries):

| Fact | Example |
|---|---|
| Sale recorded | Sales lines with the items and quantities, as before |
| Kitchen record observed or not | "No kitchen record for 3 item lines" |
| Expected at | The station of each open missing finding, noted as "the Kitchen Display routing in force when the items were sent" |
| Prints | Print checker and reprints from the activity log, by terminal, as before |
| Verification pending | "3 item lines awaiting a kitchen record". Note: "Kitchen records are arriving about 7 min late for every bill. Checked again automatically; still missing at 12:52, it is raised as a finding." Pending lines are not counted as missing |
| Monitoring interrupted | The interruption over the bill, with its times, length and cause |
| Changed after closing | The changes with their first-observed time, "for a supervisor to review; nothing is backdated" |
| Direct payment | "Consistent with accepted direct payment", as before (Phase 6D) |
| Paper | "Paper printing is not observable", as before |
| Next action | The catalogue's first step for an open finding, "None required" for accepted practice, or "Nothing yet: the bill is checked again automatically. Ask the station only if a ticket is reported missing." while verification is pending |

**Exception Centre detail:**

- `COL_KITCHEN_STREAM_DELAYED`: an "Awaiting verification" table. It lists each bill (linked to its investigation), item, lines, when the sales line was first seen and when it will be raised if still missing. The note reads "A late kitchen record is not a missing one, and silence alone does not show an outage. Paper printing is not observable."
- `TXN_CHANGED_AFTER_CLOSE`: a "Changes after closing" list, each change with its first-observed time, plus the time the bill was seen closed and "Kitchen work already recorded is not changed."

Tests: 4 new `InvestigationSummaryTest` cases (186259 expected stations, prints and next step; pending lines not counted as missing; change after closing; interruption note), plus page renders in `ClosedBillRecheckTest` and `KitchenStreamDelayTest`. Browser checks in section 13.

## 8. Part F: historical regression, 23 to 25 Dec

### 8.1 Method

- Catch-up harness (read-only against the local Quinos copy) into a fresh isolated SQLite application database, then the integrity check.
- Each day is compared with the independent reconciliation (`recon-2026-12-2x.json`). The reconciliation is built from Quinos rows alone and shares no code with the portal. Nothing is hardcoded.
- Variants:
  - default batches;
  - quarter batch size;
  - a fault after 700 sales rows;
  - restart (stop and resume);
  - repeated run over the same copy.
- Chronological 25 Dec replays (09:30 to 20:15, 10-second cycles, check every 5 minutes) for base, delay, outage and change. The combined case runs the catch-up after the stop.

### 8.2 Defects found by the regression and fixed

The regression found four defects in the first 6E.4B code, and the browser check found two on the new System Health search. Each has a regression test that fails without its fix.

**1. Catch-up held as a live delay.** In the first 6E.4B catch-up run, the stream-delay detector held the genuine missing records of 186154, 186259 and 186326 as "6 items on 3 bills awaiting verification".

- **Cause.** Catch-up reads three days of sales lines at once, after the kitchen backlog. That looks like silence of the kitchen stream.
- **Fix.** Lines stored as observed late (catch-up or reconciliation) are not live evidence. They are left out of the measurement and are never held.
- **Test.** `test_lines_read_by_catch_up_after_an_outage_are_never_held_as_a_stream_delay`.

**2. Two warnings for one delay.** In the delay replay the 7-minute stall gave two `COL_KITCHEN_STREAM_DELAYED` warnings, 12:10 to 12:50 and 12:55 to 13:10.

- **Cause.** The warning ended whenever no item happened to be waiting, although the records were still late, and the next held item opened a new one.
- **Fix.** While the delay itself lasts, the open warning stays, saying "no item awaiting verification now". It ends when the delay ends.
- **Test.** `test_one_delay_with_a_pause_between_two_waves_of_orders_is_one_warning` (2 warnings without the fix, 1 with it).

**3. A scheduled re-read matched the bill again.** Re-reading an unchanged closed bill also sent it back to the matcher. Hours later, matched against bills that had arrived since, the first-observed link of a Gelato line on 186289 became "ambiguous" and a low-confidence finding cleared by itself.

- **Fix.** A scheduled re-read of an unchanged bill is a check, not new evidence: the bill goes to the matcher only if a line is new, changed or gone.
- **Test.** `test_a_scheduled_reread_of_an_unchanged_closed_bill_does_not_match_it_again` (1 match without the fix, 0 with it; a real change still matches).

**4. Bills stored by the catch-up counted as just closed.** With the re-read on, the collector cycle took about 100 ms longer (median 139 ms against 35 ms off, measured).

- **Cause.** A bill first stored already closed has no observed close time: its closed time is when the collector first saw it. The 896 bills the seed catch-up stored on 24 Dec, some opened as early as 8 Dec, all looked closed "now" and were swept again every cycle.
- **Fix.** A bill never seen open is aged from when it opened in Quinos, and left out once it opened before the 24-hour lookback. The candidates are read as plain rows, not models. Bills that opened and closed during an outage are still followed.
- **Test.** `test_bills_a_catch_up_first_stores_already_closed_are_not_treated_as_just_closed` (25 bills swept without the fix, only the recent one with it).
- **After the fix, measured** (25 Dec 11:00 to 12:30, 541 cycles): cycle median 37.5 ms with the re-read, 36.1 ms without; 71 extra Quinos queries in 90 minutes (0.8 a minute); 81 bills re-read after closing.

**5 and 6. System Health search (browser check).** At 390 px, the Search button of the new "Monitoring interruptions" form was 36 px tall and the exception links in its list were 16 px. When tabbing into a date field, no focus outline showed, because Chromium focuses a part of the field.

- **Fix.** The form fields, the button and the links are at least 44 px tall on phones (they shrink from the small breakpoint up). Date and time fields get the portal focus outline through `:focus-within`, in both themes (contrast 4.86:1 light, 7.01:1 dark).
- **Test.** `test_the_interruption_search_is_usable_by_touch_and_keyboard` (its assertions reject the earlier markup and CSS).

### 8.3 Catch-up results (measured)

| Day | Expected | 6E.4B | Bills | Duplicates |
|---|---|---|---|---|
| 23 Dec | 9 lines on 2 bills | 9 lines on 2 bills (186108 ×7, 186094 ×2; probable, routing inferred) | Matches the reconciliation | 0 |
| 24 Dec | 4 lines on 1 bill, Gelato direct-payment context | 186154: 2 Gelato items + 2 routed T.Skip modifiers = 4, annotated "consistent with accepted direct payment" | Matches | 0 |
| 25 Dec | 4 lines on 2 bills | 186259 ×3, 186326 ×1 (zero-value packaging line on a helper bill) | Matches | 0 |

- Exceptions: 155 in 6E.4A, 156 now. The only addition is the intended Part B result: `COL_COVERAGE_GAP` "24 Dec 12:20 to 25 Dec 21:00 (32.7 h)", the gap between the two imported copies. Before, it was cut at the window edge.
- Quarter batches, the fault replay, the restart and the repeated run: identical row counts, only time columns differ, and identical per-day results. The repeated run also shows the real 24-minute pause between its two runs as a fifth gap, as intended.
- No line lost, no duplicate kitchen record or work item, no match the reconciliation does not support.
- Re-run with every fix in place (runs `g4-*`): identical to the runs above. Same exceptions (156, none only in one run, no finding differs), same per-day results, and for quarter batches, fault, restart and repeated run the same differences against the default run, all in time columns.

### 8.4 Chronological 25 Dec replays

Real 25 Dec rows made visible at their commit time on an isolated copy, a cycle every 10 seconds, a check every 5 minutes, 09:30 to 20:15. 6E.4A runs `live-*`, final 6E.4B runs `f4-*`, same seed and same rows. Measured.

| Variant | Code | Cycle median / p95 | Check median | Temporary item alerts | Temporary bill incidents | Temporary group-short | 186259 raised | Duplicates |
|---|---|---|---|---|---|---|---|---|
| Base | 6E.4A | 87.9 / 526 ms | 5.5 s | 2 | 0 | 0 | 12:40 | 0 |
| | 6E.4B | 87.2 / 503 ms | 5.4 s | 2 | 0 | 0 | 12:40 | 0 |
| Kitchen records 7 min late, 12:00 to 13:00 | 6E.4A | 89.5 / 520 ms | 5.6 s | **77** | **12** | **3** | 12:40 | 0 |
| | 6E.4B | 89.0 / 502 ms | 5.3 s | **2** (the same 2 as base) | **0** | **0** | 12:45 | 0 |
| Collector stopped 13:30 to 14:15 | 6E.4A | 59.8 / 538 ms | 5.7 s | 1 | 0 | 0 | 12:40 | 0 |
| | 6E.4B | 60.5 / 513 ms | 5.5 s | 1 | 0 | 0 | 12:40 | 0 |
| Configuration change 15:00, late edit 16:30 | 6E.4A | 86.2 / 522 ms | 5.4 s | 2 | 0 | 0 | 12:40 | 0 |
| | 6E.4B | 85.7 / 505 ms | 5.4 s | 2 | 0 | 0 | 12:40 | 0 |

- **Delay.** One `COL_KITCHEN_STREAM_DELAYED` warning, 12:10 to 13:15, cleared by itself. 186259 is raised at 12:45 instead of 12:40: it was saved during the stall, so it waited for the measured delay before being raised. This is the intended trade.
- **Outage.** Identical findings: one coverage gap, 25 Dec 13:29 to 14:15 (45 min), recovered and shown as collected afterwards by catch-up.
- **Late edit.** Line 1409892 on 186219 (seen closed at 11:26:10) went from quantity 1 to 2 at 16:30. First observed at 17:03:00, 33 minutes later, raised at the 17:05 check as `TXN_CHANGED_AFTER_CLOSE` (review). The bill had closed more than 4 hours earlier, so its re-read interval is the 60-minute maximum. 6E.4A never saw the change. The existing work finding for the quantity increase (`WF_QUANTITY_INCREASED`) is unchanged.
- **At the end of every run.** Open missing records 186154 ×2, 186259 ×3, 186326 ×1 (the change run has no 186326, as in 6E.4A). No duplicate sales line, kitchen line or fingerprint. The seeded supervisor decision on 186259 (resolved, paper ticket lost) is kept in every run.

## 9. Part G: performance and server sizing

### 9.1 Catch-up of 23 to 25 Dec (measured, SQLite, local Quinos copy)

| | 6E.4A | 6E.4B |
|---|---|---|
| Quinos queries | 244 | 246 |
| Application queries | 3,728 | 3,781 |
| Wall time | 18.7 s | 20.5 s |
| Peak memory | 53.2 MB | 53.3 MB |

Final code (run `g4-default`). The 2 extra Quinos queries are closed-bill re-reads. The first 6E.4B run (254 queries) still had defect 4 of section 8.2.

### 9.2 Live cycle, check and pages

**Collector cycle and check (measured, 25 Dec live-style replays, SQLite).** Full table in section 8.4.

| | 6E.4A | 6E.4B (final) |
|---|---|---|
| Cycle median, base replay (3,871 cycles) | 87.9 ms | 87.2 ms |
| Cycle p95 / max, base replay | 526 / 7,030 ms | 503 / 7,089 ms |
| Check median / p95, base replay (129 checks) | 5.5 / 7.5 s | 5.4 / 7.4 s |
| Cycle median at lunchtime, re-read off / on (11:00 to 12:30) | not run | 36.1 / 37.5 ms |
| Extra Quinos queries of the re-read at lunchtime | | 71 in 90 min |

The cycle maximum (about 7 s) is the first cycle of each replay, which reads the backlog; it is the same before and after.

**Pages (measured, real-data render).** The 59 pages of the 6E.4A render, rendered again from the final catch-up state through the full HTTP kernel, masked, with the local Quinos copy read-only:

| | 6E.4A | 6E.4B |
|---|---|---|
| All 59 pages, status 200 | 59 | 59 |
| Sum of the 59 render times | 43.3 s | 36.5 s |
| The 26 Kitchen pages | 5.2 s (slowest 561 ms) | 4.5 s (slowest 530 ms) |
| System Health | 129 ms | 134 ms |
| Exception detail of 186259 | 131 ms | 120 ms |
| Investigation of 186259 | 209 ms | 189 ms |
| System Health, interruption search (new) | | 134 ms |
| Exception detail of a coverage gap (new) | | 109 ms |

- The three slow report pages are unchanged code: 15.0 s, 7.8 s and 4.6 s this time (17.4 s, 9.5 s and 5.7 s in 6E.4A). The difference is run-to-run variation on this PC, not an improvement.
- The interruption list costs about 5 ms on System Health. It reads the coverage periods only, never Quinos (0 Quinos queries on every Kitchen page, as before).

**Load (measured, simulator, synthetic data).**

The 6E.4A Christmas-profile load (`sim/run25.sh`, 25 Dec send profile, 3 minutes per run, every screen and the collector a separate PHP process through the full HTTP kernel) repeated with the final 6E.4B code. Same machine, same accounts and stations, synthetic simulation databases only.

| Run | Code | Screen requests | Screen median / p95 / max | Peak memory | Busy workers | Collector median / p95 | Staff actions median / p95 |
|---|---|---|---|---|---|---|---|
| 1× peak, 11 screens | 6E.4A | 336, all 200 | 149 / 318 / 887 ms | 16.2 MB | 0.37 | 30 / 414 ms | 12 / 71 ms |
| | 6E.4B | 333, all 200 | 137 / 307 / 351 ms | 15.6 MB | 0.34 | 34 / 190 ms | 12 / 34 ms |
| 2× peak, 11 screens | 6E.4A | 335, all 200 | 310 / 709 / 1,497 ms | 29.1 MB | 0.74 | 70 / 1,245 ms | 13 / 88 ms |
| | 6E.4B | 335, all 200 | 294 / 739 / 1,214 ms | 29.6 MB | 0.76 | 111 / 537 ms | 12 / 145 ms |
| 5× peak, 11 screens | 6E.4A | 336, all 200 | 784 / 1,908 / 2,617 ms | 71.2 MB | 1.97 | 733 / 1,085 ms | 16 / 559 ms |
| | 6E.4B | 336, all 200 | 800 / 2,033 / 2,527 ms | 73.9 MB | 2.08 | 781 / 1,069 ms | 15 / 603 ms |
| 5× peak, 25 screens | 6E.4A | 840, all 200 | 803 / 2,312 / 2,944 ms | 74.3 MB | 5.06 | 934 / 1,701 ms | 17 / 737 ms |
| | 6E.4B | 837, all 200 | 923 / 2,476 / 3,422 ms | 75.4 MB | 5.34 | 920 / 1,504 ms | 17 / 786 ms |

- Every screen request answered 200, no process error, and every screen p95 is inside the 5-second refresh. The 409 answers to staff actions (25 to 36 a run) are the expected conflicts of two people acting on the same item, as in 6E.4A.
- After the runs: 824 active sends, 0 duplicate work items, 0 duplicate service lines, 2,625 of 2,625 Quinos lines stored, 0 missing.
- Differences are within run-to-run variation, in both directions; at 5× with 25 screens the medians are about 15% higher and the collector p95 lower. One run each, so no trend is claimed. The screen and action paths were not changed in this phase.
- Local synthetic capacity is not production capacity (M2).

### 9.3 Alert latency chain (Additional E)

For 186259 (measured times, corrected clock):

| Step | Time | After the save |
|---|---|---|
| Saved on `order3` | 12:32:25 | 0 |
| Sales lines read by the collector | 12:32:40 | 15 s |
| Grace period ends (300 s) | 12:37:40 | 5 min 15 s |
| Next scheduled check | 12:40:00 | 7 min 35 s |

How the check interval changes the delay (estimate; the check duration is measured in section 9.2):

| Check every | Alert after the save | Checks a day (09:00 to 21:00) |
|---|---|---|
| 5 min (current) | 5 min 15 s to 10 min 15 s, about 7 min 45 s on average | 144 |
| 2 min | 5 min 15 s to 7 min 15 s | 360 |
| 1 min | 5 min 15 s to 6 min 15 s | 720 |

- The grace period is the larger part of the delay, and it protects against slow writes.
- A shorter interval mainly trims the waiting time. It costs one full check each time, which reads only the application database, never Quinos.
- Not measured under the scheduler or production load. Recommendation: keep 5 minutes for the pilot, then measure the check on the Docker host (M2) before considering 2 minutes.

### 9.4 Worker contention (Additional F, estimate)

The model replays the measured screen requests of the 6E.4A load runs through N PHP workers, first in, first out. Managers start the three slow report pages, as measured on the real-data render: consumption-di 17.4 s, consumption-wh 9.5 s, activity-log 5.7 s. Exports are also modelled: consumption-di.xlsx 10.9 s, consumption-wh.xlsx 8.9 s, recipe.xlsx 5.5 s, recipe-board.xlsx 4.5 s. The model is open-loop and does not include CPU contention. Nothing was changed: the worker count stays as configured.

| Load | Scenario | 5 workers | 6 workers | 8 workers |
|---|---|---|---|---|
| 1× peak, 11 screens (0.32 busy workers) | No reports | 0 polls over 5 s | 0 | 0 |
| | 3 slow reports, one manager | 0 | 0 | 0 |
| | 3 slow reports, two managers | 2 polls over 5 s, worst wait 5.6 s | 0, worst 4.6 s | 0 |
| | Reports and exports | 0, worst wait 3.8 s | 0, worst 2.8 s | 0 |
| 5× peak, 11 screens (1.77) | 3 slow reports, one manager | 0, worst wait 0.9 s | 0 | 0 |
| | 3 slow reports, two managers | 18 over 5 s | 7 | 0 |
| | Reports and exports | 18 | 4 | 0 |
| 5× peak, 25 screens (4.82) | No reports | 0, but wait p95 1.5 s | 0, p95 0.7 s | 0, p95 0.1 s |
| | 3 slow reports, one manager | 269 over 5 s | 2 | 0 |
| | 3 slow reports, two managers | 688 | 140 | 7 |

- At the Christmas peak with the expected screen count, 5 workers are enough.
- The risk is two managers opening the slow consumption reports during service: with 5 workers a few screen polls miss their 5-second refresh.
- 6 workers remove that at 1× and reduce it at 5×. At 5× with 25 screens, 5 workers are already saturated without reports.
- Recommendation for the Phase 7 plan, not applied: 6 workers if memory allows (peak request memory 16 MB at 1×, 82 MB at 5×, measured in 6E.4A), and keep the slow consumption reports out of service hours until they are optimised. Confirm on the Docker host (M2).

### 9.5 The three slow report pages

| Page | Single user, local (6E.4A, measured) | Note |
|---|---|---|
| consumption-di | 17.4 s | Financial report, not optimised in this phase (out of scope) |
| consumption-wh | 9.5 s | Same |
| activity-log | 5.7 s | Same |

These are documented for capacity only. They block one worker each while they run (section 9.4).

## 10. Workload classes (Additional D)

Item lines (parents) by class. *Adjusted* leaves out packaging and helper items, retail merchandise and bulk frozen food, which are not prepared at a station. The clock is corrected where the terminal offset is known.

| | 23 Dec | 24 Dec | 25 Dec |
|---|---|---|---|
| Restaurant food | 133 | 136 | 304 |
| Beverage | 142 | 151 | 353 |
| Gelato | 38 | 61 | 81 (quantity 87) |
| Pizza | 31 | 33 | 72 |
| Cake and dessert | 16 | 18 | 48 |
| Packaging and helper | 17 | 21 | 29 |
| Retail merchandise | 6 | 2 | 1 |
| Bulk frozen food | 2 | 5 | 3 |
| **Raw parent lines** | 385 | 427 | 891 |
| **Adjusted parent lines** | 360 | 399 | 858 |
| Raw quantity | 1,465 | 545 | 1,243 |
| Adjusted quantity | 435 | 458 | 979 |
| Busiest 15 min, raw / adjusted | 36 / 36 (12:58) | 59 / 56 (11:43) | 59 / 58 (12:09) |
| Busiest 60 min, raw / adjusted | 101 / 94 (12:23) | 111 / 110 (13:28) | 157 / 154 (11:55) |
| Busiest 60 min, food and pizza | 53 (12:48) | 55 (13:17) | 82 (11:55) |

- The 23 Dec raw quantity (1,465) is inflated by retail merchandise (1,002 units on 6 lines). The 25 Dec raw quantity is inflated by bulk frozen food (191 units on 3 lines). Adjusted figures are the ones to use for kitchen workload.

## 11. Corrections to the Phase 6E.4A report (Additional C)

The 6E.4A report is kept as written. These corrections apply to it.

| # | 6E.4A said | Correction |
|---|---|---|
| C1 | Legacy printers #16 and #17: "No use on 23, 24 or 25 Dec" (section 4.1 table) | #17 (asian printer) **was** used on 23 Dec: 16 kitchen lines in 16 sends. It was not used on 24 or 25 Dec. #16 was not used on any of the three days. The 25 Dec statements ("no use of the legacy printers") are right for that day |
| C2 | Gelato: "167 (82 parent, 85 modifier)" on #2 and "All 81 Gelato portions" | Both are right but count different things. 25 Dec had 81 Gelato item lines (quantity 87). Printer #2 received 82 kitchen parent lines: the 81 Gelato lines plus 1 merchandise item |
| C3 | "Rule #28 placed all 80 linked Gelato parents correctly" | 80 of the 81 Gelato parents were assigned to the Gelato station. The 81st (186289) has only a low-confidence link, so no station was assigned from it (section 3.2) |
| C4 | Summary: "Up to 5 times the Christmas peak with 25 screens"; section 8.3: "25 screens and 3 supervisors" | Two separate runs: 5× with 25 screens and 1 supervisor, and 5× with 11 screens and 3 supervisors. No run had 25 screens and 3 supervisors together |
| C5 | "77 transient missing-record exceptions, 12 bill incidents and 3 group-short findings" | Three different kinds: 77 line-level missing-record exceptions, 12 bill-level incident findings over the same bills, and 3 group-short findings. They are not 92 separate problems. Part D removes the 77 (section 6) |
| C6 | Section 9.2 contrast table gave one or two example colours per page | Full list below |
| C7 | 179 bills (section 3.1) and 166 transactions with invoice | 179 bills = 166 invoiced + 13 without an invoice. Of the 13: 9 have no item lines (6 merge sources and 3 empty bills), 2 were voided and 2 closed with items but no invoice |

**C6: every contrast failure measured in 6E.4A section 9.2** (WCAG AA, probe-measured, same at 1440 and 390 px; not fixed in this phase, outside Kitchen Operations):

| Page | Text on background | Size | Ratio | Elements |
|---|---|---|---|---|
| item-sales | #f0b100 on #fefdf6 | 12 px | 1.87 | 45 |
| | #f0b100 on #fafaf1 | 12 px | 1.82 | 10 |
| | #839989 on #30553a | 12 px | 2.77 | 7 |
| | #acbbb0 on #30553a | 12 px | 4.22 | 7 |
| | #30553a on #1a1f2e | 12 px | 1.94 | 3 |
| | #a64b36 on #1a1f2e | 12 px | 2.88 | 1 |
| | #30553a on #30553a | 12 px | 1.00 | 1 |
| sales-forecast | #9aa294 on #fefdf6 | 12 px | 2.58 | 19 |
| | #9aa294 on #fefdf6 | 10 px | 2.58 | 19 |
| | #c4953e on #fcfaf5 | 10 px | 2.60 | 6 |
| | #c4953e on #fefdf6 | 12 px | 2.66 | 6 |
| | #c4953e on #fefdf6 | 10 px | 2.66 | 6 |
| | #81848c on #1a1f2e | 12 px | 4.39 | 5 |
| | #427b91 on #fcfaf5 | 10 px | 4.49 | 4 |
| | #9aa294 on #eef1e7 | 12 px | 2.31 | 2 |
| | #527c42 on #eef1e7 | 12 px | 4.25 | 1 |
| | #c4953e on #eef1e7 | 12 px | 2.38 | 1 |
| recipe-board | #9aa294 on #f7f8f3 | 10 px | 2.47 | 41 |
| no-sales | #5f636d on #1a1f2e | 12 px | 2.72 | 3 |
| | #f0b100 on #fefdf6 | 12 px | 1.87 | 1 |
| | #f0b100 on #fafaf1 | 12 px | 1.82 | 1 |
| | #a8c38e on #30553a | 14 px | 4.37 | 1 |
| no-sales-receipt-detail | #6366f1 on #fefdf6 | 10 px | 4.37 | 2 |
| daily-item-count | #d4a654 on #30553a | 14 px | 3.77 | 1 |
| recipe | #cc7660 on #30553a | 20 px | 2.55 | 1 |

Totals per page match 6E.4A: item-sales 74, sales-forecast 69, recipe-board 41, no-sales 6, no-sales-receipt-detail 2, daily-item-count 1, recipe 1. The 3 sale-detail reports are over the header image and are a measurement artifact, as 6E.4A said.

## 12. Holdout (Additional G)

26 Dec is reserved as the acceptance holdout. It was not used to tune anything in this phase. `db_gundaling` has no 26 Dec rows yet: measured on 26 Dec, 0 bills and 0 sales lines created on or after 26 Dec 00:00 (SELECT counts only, no row content); the newest bill is 186397. The holdout run waits for an import of 26 Dec. It is the 6E.4A method, unchanged: catch-up into an isolated copy, per-day comparison with the independent reconciliation, and the expected-result table written before the run.

## 13. Verification (Part H)

All measured on this PC on 26 Dec.

| Check | Result |
|---|---|
| Full test suite, run alone | **1,441 tests: 1,440 passed, 1 optional skip, 0 failed, 35,434 assertions**, 9 min 18 s. Run alone three times; this is the last run, after the last template, CSS and test change. Baseline before this phase: 1,387 (1,386 passed, 1 skip) |
| New and extended tests | `CoverageHistoryTest` 11, `ClosedBillRecheckTest` 10, `KitchenStreamDelayTest` 6 (23 cases), `InvestigationSummaryTest` +4. Each defect of section 8.2 has a regression test that fails without its fix (checked by removing the fix) |
| Kitchen simulator (`kitchen:simulate verify`) | **170 of 170**, 0 failed |
| Analytics simulation profile | **57 of 57**, 0 failed |
| `npm run build` | Built without error (after the last CSS change) |
| 23 to 25 Dec regression | Section 8.3: expected per-day results, 0 duplicates, identical with every fix in place |
| 25 Dec replays | Section 8.4: base, delay, outage, change; the supervisor decision kept in every run |
| Real-data render | 59 of 59 pages status 200 (section 9.2). Name scan: the only matches are the menu word "Cashier", the word "Quinos" and one common 4-letter word, which are also employee records, as in 6E.4A. No person's name |
| Browser check | 42 shots of the changed pages in headless Edge: the live delay warning (Awaiting verification), the bill under verification, the change after closing and its bill, System Health with the interruption list, and a coverage-gap exception. 390, 768 and 1440 px, light and dark. **0 horizontal overflow, 0 contrast failures (14,894 text elements checked), 0 unnamed controls, 0 unlabelled fields, 0 console errors.** Keyboard: 44 to 45 Tab stops on three pages in both themes, every stop with a visible focus outline |
| Touch targets at 390 px | The new System Health form and links: all at least 44 px after fix 5 (section 8.2). Remaining small targets are inline links that were already there in 6E.4A (breadcrumb and table links on the investigation and exception pages: 17 and 43 on the two bills, 3 on the exception page, against 32 to 224 and 8 in 6E.4A) |
| Workbook | 13 sheets, 0 formulas, 0 text cells that could be read as a formula, no person's name |
| Q10b against System Health | On the outage replay copy (25 Dec, as of 20:20), both list 00:00 to 09:30 (the overnight gap, clipped to the day) and 13:29:50 to 14:15 for every stream. Q10b also shows the configuration stream (read every 5 minutes, so its gap starts at its last read, 13:25) and the 5 minutes after the last cycle, still inside the coverage grace; System Health lists neither, by design |
| Holdout | 26 Dec not used (section 12) |
| MariaDB locking plan | Not needed: no locking or transaction behaviour changed |

Not done: nothing ran on the Docker host or against production, so the MySQL 5.0.21 cost of the re-read (M6) and the worker count on the server (M2) remain unmeasured.

## 14. Files

| File | What |
|---|---|
| `app/Services/Kitchen/Coverage/CoverageTracker.php`, `CoverageHistory.php` (new) | Part B |
| `app/Services/Kitchen/Health/CollectorHealth.php`, `KitchenOverview.php`, `Analytics/AnalyticsDashboard.php`, `Http/Controllers/Kitchen/HealthController.php`, `resources/views/kitchen/health.blade.php` | Part B pages |
| `app/Services/Kitchen/Sync/SalesSync.php`, `config/kitchen.php` (`collector.closed_bill_recheck`, `integrity.stream_delay_*`) | Parts C and D |
| `app/Services/Kitchen/Exceptions/IntegrityChecker.php`, `ExceptionCatalogue.php` | Parts B, C, D |
| `app/Services/Kitchen/Investigation/OrderInvestigation.php`, `InvestigationSummary.php`, `resources/views/kitchen/exceptions/show.blade.php` | Part E |
| `resources/css/theme.css`, `resources/css/theme-dark.css` | Focus outline for date and time fields (fix 6) |
| `tests/Feature/Kitchen/CoverageHistoryTest.php`, `ClosedBillRecheckTest.php`, `KitchenStreamDelayTest.php` (new), `InvestigationSummaryTest.php` | Tests |
| [quinos-missing-order-investigation.md](quinos-missing-order-investigation.md), [collector-reconciliation-policy.md](collector-reconciliation-policy.md), this report | Documents |
| `storage/app/kitchen-acceptance/christmas-day-2026/GFS-Christmas-Reliability-Before-After-2026-12-23-25.xlsx` (git-ignored) | Management workbook, before and after for 23 to 25 Dec |

## 15. Acceptance report

| Requirement | Status | Evidence |
|---|---|---|
| A. Cross-bill forensics, evidence classes, vendor-ready, no common cause assumed, no claim about paper | Done | Section 3, [quinos-missing-order-investigation.md](quinos-missing-order-investigation.md) |
| B. Gaps older than 24 h stay visible; current or recovered; catch-up retrospective; searchable; one exception; a pause is not an outage; 5 min to 7 days, midnight, restarts; same on every page | Done | Section 4, 11 tests, Q10b check (section 13), System Health shots |
| C. Bounded re-read of closed bills, primary key only, first observed, never backdated, supervisor review, cost per minute, hour and day | Done | Section 5, [collector-reconciliation-policy.md](collector-reconciliation-policy.md), late edit seen 33 min after it was made (section 8.4) |
| D. No false alerts during delayed kitchen records; one warning; bounded escalation; 30 s to 60 min | Done | Section 6; 25 Dec stall 77 alerts to 0 extra (section 8.4) |
| E. Manager-facing summary and exception page, no new permission, no unrelated redesign | Done | Section 7, shots in section 13 |
| F. 23 to 25 Dec regression on isolated copies, no hardcoding, all scenarios | Done | Sections 8.3 and 8.4: 9/2, 4/1, 4/2 reproduced; 0 duplicates, 0 losses, 0 unsupported matches, supervisor decision kept |
| G. Performance before and after, 1×, 2×, 5×, 6 vs 5 workers (not changed), measured vs estimated, slow pages documented | Done | Section 9; worker count unchanged; financial reports not optimised |
| H. Full suite alone, regression test per defect, simulators, build, browser checks | Done | Section 13 |
| I. Documents and workbook; the original Christmas report kept | Done | Section 14; the 6E.4A report has only a pointer note added at the top |
| Additional A to G | Done | Sections 3.1, 3.2, 11, 10, 9.3, 9.4, 12 |

**Recommendation:** accept Phase 6E.4B for local development. It is not ready for production on its own. Before the pilot:

1. Run the production read-only checks with M6 (closed-bill re-read indexes and cost on MySQL 5.0.21), as part of G1.
2. Measure the check duration and the worker count on the Docker host (M2).
3. Run the 26 Dec holdout once `db_gundaling` has 26 Dec rows, with the expected results written before the run.
4. Send the vendor request for 186108, 186094 and 186259.

**Open items carried forward** (risks R10 to R14 in [phase6-readiness.md](phase6-readiness.md)):

- the cause of the three missing kitchen orders;
- changes made more than 24 hours after closing;
- per-item alerts after the 15-minute cap during a very long stall, by design;
- server sizing figures that are still estimates.

**Not done in this phase, as instructed.** No commit or push, no production access, no Quinos write, no write to the populated application database, no migration, no collector activation or scheduling, no printer, terminal, `.env`, permission or version change, no mail, no printing. Phase 6E.5 and Phase 7 have not started.
