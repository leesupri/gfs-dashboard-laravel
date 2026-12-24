# Phase 6C.2B: Collector reliability and real-world routing refinements

Status: implemented locally, uncommitted, awaiting review.

Not done in this phase:

- no migration created or applied (no schema change is needed);
- no write to the populated application database;
- the local collector was not restarted;
- Quinos was read with SELECT only;
- no `.env`, printer or terminal change; no physical printing;
- no MariaDB benchmark database.

Phase 6C.3 has not started.

Related documents:

- [phase6c2b-station-routing-design.md](phase6c2b-station-routing-design.md): Part C, design only;
- [vendor-report-kds-send-failure-2026-12-23.md](vendor-report-kds-send-failure-2026-12-23.md): Part E report for Quinos support;
- [phase6c2a-real-data-validation.md](phase6c2a-real-data-validation.md): the findings this phase fixes.

**Correction to 6C.2A.** BILL PRINTER (#2) keeps Kitchen Display on. It is intended for a future Gelato Bar monitor. The 6C.2A recommendation to switch it off is withdrawn. The new path is a Gelato Bar station in observation only (Part C).

---

## A. Collector reliability (P1-1, P1-2, P1-3)

### A.1 P1-1: never assume the last known configuration stayed valid

**Problem (6C.2A).**

- After the 22 Dec outage, the Back Office changed printers (22 Dec 23:03) and items (23 Dec 12:44) while nothing was observing.
- On resume, lines of 23 Dec were attributed to the 22 Dec snapshot with basis `snapshot_at_send`. Some got no Kitchen Display printer (`[]`).
- Result: 0 missing-record findings, 402 routing-uncertain findings, 293 false Expo warnings.

**Fix.**

- **Configuration observation is a coverage stream (`config`).**
  - `ConfigSync` records each successful configuration read in `kitchen_coverage_periods`, with lag = slow cycle + coverage lag (300 + 300 s).
  - A collector stop longer than that closes the period with reason `collector_stopped`.
  - The time between two periods is a **configuration gap**.
  - On the first run after deployment, the period starts at the last known configuration success, so an outage before the deployment is still a gap.
- **Gap-aware attribution** (`ConfigObservation`, `ConfigTimeline`, `RoutingResolver`). A line sent inside a gap gets one of these bases:

  | Basis | Meaning | Treated as |
  |---|---|---|
  | `snapshot_at_send` | observed at the time (unchanged) | known |
  | `snapshot_bracketed` | inside a gap, but the snapshot is the same before and after it | known |
  | `unobserved_agreed` | changed during the gap, but every candidate gives the same Kitchen Display printers | known |
  | `config_unobserved` | changed during the gap and the candidates differ | **uncertain** |

  `ConfigObservation::confirmed()` is the single rule for "known". Every consumer uses it: station resolver, work item builder, integrity check, shadow comparison, Order Investigation.
- **Explicit uncertainty.**
  - For `config_unobserved` the stored printers are the later configuration's.
  - The candidates (before and after) are evaluated by `ExpectedRouting`, never by picking one.
  - A printer's Kitchen Display flag counts as on if it was on in any candidate state. Renamed printers keep both names.

### A.2 P1-2: live, late, catch-up and history are different

- **Catch-up rows.** The collector marks rows whose source time is earlier than the start of the current kitchen coverage (or now, if coverage is not continuous) minus `collector.catch_up_tolerance_seconds` (900 s). Applies to kitchen orders, kitchen lines, sales lines and activity events.
  - They are stored with `observed_late = true`. New counters: `*_catch_up`.
  - No migration: the arrival class is derived (live, late, catch-up, history import).
- **No live alert from history.**
  - Work items of late or caught-up lines get timing `outside_coverage`, so acknowledgement and Expo timing are not derived from them.
  - The Expo `EXPO_PROGRESS_UNAVAILABLE` check skips sends that are history (outside coverage, untouched).
- **Evidence is kept.** Every row is stored. Order Investigation says "Observed late (reconciliation, collector catch-up after an outage, or history): no live timing is derived from it".

### A.3 P1-3: possible missing records are found, never discarded

`ExpectedRouting::evaluate()` gives each sales line a **level**:

| Level | When | Exception | Severity |
|---|---|---|---|
| confirmed | every candidate routes it to a Kitchen Display printer, without inference | `TXN_EXPECTED_NOT_OBSERVED` | (unchanged) |
| probable | the same, only after narrowing by kitchen-record evidence | `TXN_PROBABLE_NOT_OBSERVED` | warning |
| possible | some candidates route it, some do not | `TXN_POSSIBLE_NOT_OBSERVED` | review |
| none | no candidate routes it | none | — |

- **Kitchen-record evidence.**
  - A kitchen line naming printer P inside the gap proves P's Kitchen Display flag was on when it was written.
  - We assume at most one transition per gap. A record therefore narrows the candidates before or after it.
  - Terminal clocks differ, so a record counts only when it is more than `routing.evidence_tolerance_seconds` (900 s) away.
- **Confirmed failures and uncertain findings are separate.** Group checks (short / quantity) use the same levels. Possible and probable findings are listed with their candidates, never as confirmed failures.
- **Bursts of uncertain findings stay uncertain.** When many findings are caught up at once they are grouped under a `BURST` parent. For the uncertain codes (`TXN_PROBABLE_NOT_OBSERVED`, `TXN_POSSIBLE_NOT_OBSERVED`, `TXN_UNLOGGED_MOVE_CANDIDATE`) the parent keeps the child severity, not `error`. Its summary says the findings are uncertain, not confirmed failures. Every burst title now names the send-time range next to the detection range, for example "97 × Possible missing kitchen record (routing unknown) between 22:18 and 22:18 (sent 22 Dec 15:32–22 Dec 19:51)". Found by the resume replay (F).
- **Backlog guard.** Missing-record detection is skipped while the kitchen-lines stream still has a backlog, so a catch-up in progress is never reported as missing.
- **Idempotent recovery.**
  - Fingerprints are unchanged (`…|sales_line:<id>`).
  - Repeating a collector cycle or a check at the same time creates nothing new (tests, and replay F8).
  - Existing snapshots and audit records are never rewritten.

## B. Real-world routing

- **Terminals keeping older routing (P2-1).** `KitchenOrderService.build()` caches printers and items until the terminal restarts.
  - After an observed item change at time C, the previous routing remains a candidate for sends in (C + change window, C + `routing.terminal_cache_seconds` (43,200 s)].
  - This stops as soon as the sending terminal has shown the new routing: a record from that terminal and item after C that matches the new routing and not the old.
  - Kitchen records that follow the previous routing are reported once per item and change as `ROUTING_PREVIOUS_IN_USE` (info), not as routing errors.
  - A missing record is still confirmed when every candidate routes the line.
- **Bill movement without a transfer record (P2-2).**
  - Conditions:
    - an unlinked kitchen line with the same description and quantity, sent between the sale −5 s and +`pass1_extended_window_seconds`;
    - on another bill that has no such sales line;
    - for a sales line first seen on its current bill.
  - Result: `TXN_UNLOGGED_MOVE_CANDIDATE` (review) instead of "missing" plus "unlinked". Nothing is linked by guessing.
- **Exact printer names.** Names are compared exactly; trailing spaces are part of the name. Test: `cake printer `.
- **Legacy printers.**
  - New portal classification on the printer page: Legacy printer / Not classified.
  - Permission `kitchen.stations.manage`; reason required; stale-form protection; audited in `kitchen_setting_changes` (scope `printer`) and the staff audit log; no migration.
  - Effects, when no station assignment is in force for the printer:
    - lines naming only legacy (or Ignore) printers get assignment `ignored`, with the note "Legacy printer #n …";
    - they are not "no station determined", so the Expo is not held back;
    - configuration integrity reports `CFG_LEGACY_PRINTER_ROUTED` (info, per printer, with the items) instead of `ROUTING_UNMAPPED_PRINTER`;
    - missing records are still investigated.
  - The classification is never inferred from a name, the active flag or use.
  - The classification is read at most once per application instance (request, test or command) and for at most 30 seconds in a long-running process. The first version cached it for the whole PHP process, so one test's legacy printer leaked into later tests. The full Kitchen test run found this, and a regression test covers it.
- **Inactive is not "Kitchen Display off".**
  - Routing reads `kitchenDisplay` only. Quinos does not check `active`.
  - `CFG_ONLY_INACTIVE_PRINTERS` now says so explicitly.

## D. Station operating modes

New setting `monitor.operating_mode`, per station or system-wide:

| Mode | Meaning |
|---|---|
| 1 Observation only (**default**) | Work is shown and investigated. No acknowledgement, preparation, collection or Expo workflow. |
| 2 Acknowledgement only | Staff acknowledge (the former "track preparation = 0"). |
| 3 Full workflow | Acknowledge, prepare, ready, service. |

- **Resolution order.** At each scope (station, then system), an explicit operating mode wins. Otherwise a stored former `monitor.track_preparation` row counts (0 → 2, 1 → 3). Otherwise the configuration `kitchen.monitor.operating_mode` (env `KITCHEN_MONITOR_OPERATING_MODE`, default 1).
  - The settings page offers a select and shows the source ("former preparation switch").
  - `track_preparation` is no longer offered (`KitchenSettings::LEGACY`), but stored rows keep working.
- **Recorded on the work item when it is created** (`workflow_mode = observation`), like the Phase 5A modes. Observation work also gets `coord_role = observer`.
- **Effects of observation only:**
  - acknowledge, start and ready are refused (`observation_only`);
  - the monitor shows "Observation only", no timer, no urgency, no actions;
  - no `WF_ACK_OVERDUE`, and open ones are cleared with the reason;
  - the Expo excludes the item ("Station in observation only");
  - no `EXPO_PROGRESS_UNAVAILABLE` for a send with no station that records a workflow;
  - service and collection need ready work, so none arises;
  - analytics count it as excluded (observer).
- **Unaffected in any mode:** missing-record, routing and source-integrity investigations.
- **Local development database.** It has no operating-mode row, so its one station (TEST-KDS) becomes observation only for new work. Existing work keeps its recorded mode.
- **Tests and simulator.** `phpunit.xml` sets `KITCHEN_MONITOR_OPERATING_MODE=3`, so the existing tests keep full-workflow behaviour. The simulator's setup writes a system operating-mode row (3) in the simulation database. New scenario S59 covers observation only.

## E. Forensics of bills 186108 and 186094

Full report: [vendor-report-kds-send-failure-2026-12-23.md](vendor-report-kds-send-failure-2026-12-23.md).

**Confirmed:**

- Only these two saves lost their Kitchen Display records on 23 Dec. Every other unrecorded routed line was sent under another bill and moved.
- The saves happened at about 14:04:18–14:04:36 (order3) and 14:05–14:08 (order4) server time.
- The same terminals sent normally seconds to minutes later.
- No id gaps in kitchen orders, kitchen lines or sales lines. Nothing was inserted and rolled back, or deleted.
- Every sale routed to `cake printer ` between 12:55 and 14:17 is in these two saves. Cake sends before and after worked, from other terminals and later from order3.

**Inferred:**

- The lines were saved and treated as sent: "Print checker" succeeded and the reprint accepted the lines.
- Paper tickets probably did not print: Quinos prints after the kitchen send, and staff reprinted exactly the two pizzas.
- The UDP display broadcast cannot have caused it: it runs after the save and catches its own errors.

**Unknown:** the client logs and exception, terminal restarts, paper output, database errors. These are requested from the vendor.

## F. Replay of 23 Dec in isolated databases

All runs use isolated SQLite copies, in the same way as 6C.2A (section 7.1 of [phase6c2a-real-data-validation.md](phase6c2a-real-data-validation.md)):

- Quinos is read with SELECT only.
- The application database is only read, in a read-only session.
- Nothing was written to MariaDB.
- The harness scripts are in the session scratchpad (`replay2.php`, `resume2.php`, `resume-post.php`, `cmp2.php`).

### F.1 Runs and scenarios

| Scenario (request) | Run | What it does |
|---|---|---|
| 1 Normal operation | **f1**: replay r1, operating mode 3, no stations | The day of 23 Dec fed in timestamp order: 2,461 cycles every 15 s, checks every 60 s |
| 7 Multiple stations | **f7**: replay r2, mode 3 | As f1, with stations Kitchen #1, Pizza #12, Bar #5 and Cake #14 (`cake printer `) |
| 4 Observation-only stations | **f4**: replay r2, mode 1 (the new default) | As f7, every station in observation only |
| 6 Legacy printers | **f6**: replay r2, mode 3, asian (#17) and Western (#16) classified legacy | As f7 |
| 8 Duplicate collector runs | **f8**: replay r1, every cycle and every check run twice | 4,922 cycles; compared with f1 |
| 2 Restart after the 22 Dec outage, 3 configuration changed during it | **resume**: the application's kitchen tables as stopped on 22 Dec 15:32, then the real collector until the backlog is gone, then `kitchen:check` twice. Rerun after the 5-minute grace on a copy | The printers changed (22 Dec 23:03) and items changed (23 Dec 12:44) while nothing observed |
| 5 Terminal caching | f1, f7 (Take Away Food after the 12:44 edit) | — |

Every run: 0 cycle failures.

### F.2 Genuine missing records (186108, 186094)

| Run | Before (6C.2A) | After |
|---|---|---|
| Live replays (f1, f4, f6, f7, f8) | 186108: 5 not observed + 3 group short; 186094: 2 not observed | **identical** in every run and mode (`TXN_EXPECTED_NOT_OBSERVED`, confirmed) |
| Resume after the outage | **0 (false negative)**: the stale 22 Dec configuration gave the lines no route | **186108 ×7 and 186094 ×2 as `TXN_PROBABLE_NOT_OBSERVED`** (warning). The kitchen records of the same printers inside the gap prove their Kitchen Display flags were on. |

No incident is missed in any scenario.

### F.3 False positives and noise

| Finding | Before | After | Why |
|---|---|---|---|
| Resume: `TXN_ROUTING_UNCERTAIN` (+ 75 `ROUTING_CAUSE` for 23 Dec) | 402 (+75) | **0** | Gap-aware routing (A.1). The 7 remaining `ROUTING_CAUSE` group valid configuration findings. |
| Resume: `EXPO_PROGRESS_UNAVAILABLE` | 293 | **0** | Catch-up rows are history (A.2); stations in observation only |
| Resume: `ROUTING_STATION_UNRESOLVED` | 8 | **0** | |
| Cinnamon coffee, unlogged merge 186076 → 186078: not observed + unlinked | 2 + 2 | **2 `TXN_UNLOGGED_MOVE_CANDIDATE`** (review) | B, P2-2. The two kitchen lines are raised once as unlinked and cleared when the move candidate is found |
| Take Away Food on the asian printer after the 12:44 edit: `TXN_ROUTING_UNCERTAIN` | 11 (+1 cause) | **1 `ROUTING_PREVIOUS_IN_USE`** (info: 11 records, 4 terminals, 13:47–16:03) | B, P2-1 |
| `EXPO_PROGRESS_UNAVAILABLE`, no stations (f1) | 119 | **0** | No station of the send records a workflow |
| `EXPO_PROGRESS_UNAVAILABLE`, four stations (f7) | 42 | **16** | The 16 sends that hold asian printer lines next to Kitchen work. BILL PRINTER sends hold no workflow station |
| The same, asian classified legacy (f6) | 42 | **0** | Asian lines create no work (assignment from the Kitchen printer only) |
| `WF_ACK_OVERDUE` (+16 `MONITOR_CAUSE`, bursts) with nobody on the screens | 157 | 157 in mode 3 (by design); **0 in observation only** (f4) | D |
| Take Away Food group short after a logged transfer (186101 / 186102) | 1 | 1, unchanged | P2-5 was not in scope |

### F.4 Uncertain findings (new)

These appear only in the resume run, which is the only one with a configuration gap.

- **`TXN_POSSIBLE_NOT_OBSERVED`: 97 lines on 19 bills** (review), grouped under one burst of severity review.
  - All were sent on 22 Dec, 15:32–19:51, routed to Kitchen, Pizza, Bar, Cake and BILL PRINTER.
  - Kitchen Display was switched on only at 23:03: the Back Office "SAVE / UPDATE: <printer>" activity rows show the saves. So none of them was really expected.
  - The portal does not use those activity rows. With one before state and one after state and no kitchen record of those printers before 23:03, both states stay candidates, and the finding says so with both candidates.
  - This is the deliberate, conservative cost of never assuming. A proposed refinement, **not implemented**: treat a Back Office save of the printer or item by exact name as the change time inside the gap. It needs your decision, because the activity description format for printers (`cake printer -Cake Printer`) is not fully verified.
- **`TXN_PROBABLE_NOT_OBSERVED`: 10 lines on 3 bills.** These are the 9 genuine misses, plus 186101 Take Away Food (the known P2-5 false positive, now worded as probable).
- **Basis distribution** of the 23 Dec catch-up in the resume run (sales lines of type 1):

  | Basis | Lines |
  |---|---|
  | `config_unobserved` | 546 |
  | `snapshot_bracketed` | 180 |
  | `snapshot_at_send` | 29 |

  Lines with basis `current_config` (12,870, all from before the 22 Dec start) are counted as `routing_basis_unavailable`: that basis was never a send-time observation.

### F.5 Duplicate and repeated runs

- **f8 against f1:** identical. 57 exceptions, the same codes and counts, 421 work items, 549 links. No duplicate exception in any run.
- **Resume, the check run twice at the same time:** second run created 0 and observed every detection again (123 → 0 new; configuration 27 → 0 new; workflow 4 → 0 new).

### F.6 Performance

| | Before (6C.2A) | After |
|---|---|---|
| Replay r1, wall time | 1,236 s (2 runs in parallel) | 1,327 s (5 runs in parallel) |
| Replay r2, wall time | 1,468 s (2 in parallel) | 1,633 s (f7, 5 in parallel) |
| Cycle p50 / p95 / max | not measured | 297–304 / 590–610 / 910–1,160 ms |
| Check p50 / p95 / max | not measured | 1.0–1.6 / 1.3–2.2 / 1.7–2.9 s (higher with stations: the monitor, Expo and service checks have work) |
| Replay peak memory | — | 86 MB |
| Resume: 8 catch-up cycles | 96 s, memory 56 → 126 MB | 115 s (+20 %), memory 56 → 126 MB (unchanged) |
| Resume: `kitchen:check` | — | 2.2 s in the same process (126 → 130 MB); **3.0 s and 52 MB in a fresh process** |

**Like-for-like timing.** r1 and r2 were rerun as a pair, as in 6C.2A, with the final code (mode 3):

| | Before | After |
|---|---|---|
| r1 | 1,236 s | **1,119 s** |
| r2 | 1,468 s | **1,396 s** |
| Cycle p50 / p95 / max | — | 254 / 501 / 824 ms |
| Check p50 / p95 / max, r1 | — | 0.9 / 1.2 / 1.3 s |
| Check p50 / p95 / max, r2 | — | 1.4 / 1.9 / 2.0 s |

The findings of the pair are identical to f1 and f7. The extra rules cost no measurable time on a live-like day. Wall times are within machine noise, so they are not presented as a speed-up.

**Memory note.** The harness ran 8 catch-up cycles and the check in one PHP process at 128 MB and ran out of memory in the check. Memory grows across cycles inside one process, in the same way before and after this phase. In production every scheduled command is its own process, and the check alone peaks at 52 MB, so this is not a production risk. If a catch-up is ever run as one long command, use `-d memory_limit=512M`.

### F.7 Open points from the replay

- The proposed Back Office save refinement (F.4).
- P2-5 (group short across a transfer) still gives one false positive (186101).
- Eleven history kitchen lines from 11–21 Dec (asian printer) are raised as "kitchen record without a sales line" after the resume: the same lines as in 6C.2A, whose check ran inside the grace. For 6 of them the bill has no collected sales lines. The data cannot tell whether Quinos had none or they were never fetched, so they are left visible, not suppressed.

## Tests

| Check | Result |
|---|---|
| Full suite (run alone) | **937 tests: 936 passed, 1 optional skip; 11,462 assertions**, 5 min 21 s. Before: 923 tests, 11,316 assertions |
| New `CollectorReliabilityTest` | 14 tests, 145 assertions |
| Operational simulator `kitchen:simulate verify` | **166 checks, 0 failed** (S59 observation-only station adds 2) |
| Analytics simulator (`KITCHEN_SIMULATION_PROFILE=analytics`) | **57 checks, 0 failed** |
| Asset build `npm run build` | OK; `public/hot` unchanged |

**Defects found by these checks and fixed:**

- **Printer classification cache.** The full Kitchen run failed simulator scenarios S26 and S38 only when run after `CollectorReliabilityTest`: a process-wide cache kept that test's legacy printer. Fixed (B), with a regression test.
- **Burst severity.** The resume replay grouped 97 review-level findings under a burst of severity `error`. Fixed (A.3), with a regression test.

Changed tests: `RecoveryCentreTest` (the settings page now shows the operating-mode labels). `phpunit.xml` sets `KITCHEN_MONITOR_OPERATING_MODE=3`.
