# Phase 6C.2D: Collector batch optimisation and historical recovery integrity

Status: implemented and verified on isolated copies only (24 Dec 2026). Uncommitted. Stopped for review.

With your approval, and only this: implementation and isolated testing.

Not done:

- **no collection cycle against the populated local application database** (`db_gfs_dashboard`): the last cycle there is still run 6 (24 Dec 08:58:44, Phase 6C.2C Part 7);
- no `kitchen:check` against it; every exception detection in this document ran on a copy;
- no new migration; `2026_12_31_000002` (analytics indexes) is still pending;
- Quinos (local copy `db_gundaling`) was read with SELECT only, to build copies; no change to its query shape or load;
- no station mapping, `.env`, permission, printer or terminal change; no physical printing; no scheduler, no `--loop`;
- no database reset; no commit or push.

Phase 6C.3 has not started.

Related documents:

- [phase6c2c-implementation.md](phase6c2c-implementation.md), Part 8: the design this phase implements, and Part 7: run 6;
- [order-integrity.md](order-integrity.md) and [exception-management.md](exception-management.md): how findings are held and reassessed (updated);
- [testing.md](testing.md): baseline and new tests.

---

## Summary

| Question | Answer |
|---|---|
| Fewer statements? | **Yes.** Quarter-batch catch-up of the backlog behind run 6: **41,562 → 5,909 application statements (−86%)**. First catch-up cycle: 5,986 → 583 (−90%). Default batches: 38,214 → 3,874 (−90%). Synthetic outage resume cycle: 12,007 → 1,519 queries (−87%), 21.4 → 4.8 s (Part 6.3). |
| Same records? | **Yes.** Original and optimised collectors, run from identical copies, give identical business records, history, links, routing classes, coverage and watermarks in every scenario (Part 4). The two intended differences are listed there. |
| Quinos load | **Unchanged**: 534 Quinos queries for the quarter catch-up and 148 for default batches, before and after. Same statements, same order. |
| Watermarks | Run 6's figures are fully explained and correct (Part 2): nothing was skipped, nothing duplicated, nothing covered early. |
| Late evidence | Findings now wait for evidence that is still being read, and are reassessed when it arrives, with the original finding, its evidence and any supervisor decision kept (Part 3). |
| Complete catch-up on a copy | All four streams reach the Quinos boundary in 31 quarter cycles. Bill 186108: 7 missing, 186094: 2 missing, 186101: none. The five unmatched asian-printer records stay unresolved. No acknowledgement or preparation noise. No "printed" claim (Part 5). |
| Ready for the populated database? | A procedure is proposed in Part 8. It needs your approval. |

---

## Part 1. Batch writes

### 1.1 What changed

Every change is inside the existing cycle transaction. What is written is unchanged; only the number of statements is.

| Records | Before | After |
|---|---|---|
| **Sales lines** (`SalesSync::saveLines`, `SalesSnapshotRepository`) | One `SELECT … WHERE quinos_sales_line_id = ?` and one `INSERT` or `UPDATE` per line | Duplicates within the call removed (the last row read wins, as before). Stored snapshots preloaded with `whereIn` in chunks of 1,000. **New** lines inserted 250 to a statement. **Unchanged** lines: `last_seen_at` updated in bulk, 500 ids to a statement. **Changed and reappeared** lines: the existing per-row path, which writes history. |
| **Bills** | One `INSERT` per new bill | Chunked insert. Changed bills keep the per-row path (history). |
| **Kitchen orders and lines** (`KitchenRecordRepository`) | One `INSERT` per new row | Chunked insert per record class, flushed before any "seen" update. |
| **Missing-order lookups** (`KitchenSync::reconcile`) | One lookup per order id | Batched with the existing preload. |
| **Activity events** (`ActivityEventRepository`, `ActivitySync`) | Lookup by log id, then `INSERT`, per row | Preload, chunked insert; relations (transfers, moves) are handled after the flush, in log order. |
| **Match groups** (`KitchenLineMatcher::saveGroups`) | One lookup per group | Preloaded per bill. |
| **Links** (`KitchenLineMatcher::saveLinks`) | One `INSERT` per new link | Chunked insert in decision order. Changed links: per row. Stale automatic links: one delete, as before. |
| **Match status** | One `UPDATE` per kitchen line | One `UPDATE … WHERE id IN (…)` per status. Ambiguous lines (with candidates) stay per row. |

New pieces:

- `App\Services\Kitchen\Support\BulkInsert`: builds each row through the model (`fill()`, casts, timestamps), inserts in chunks of `config('kitchen.collector.write_chunk')` (250, no `.env` key), and reads the new ids back by source key. If an id is not found, the cycle fails.
- `config/kitchen.php`: `collector.write_chunk = 250`. 250 rows × about 30 columns is about 7,500 bound values: well inside the limits of MariaDB (65,535) and the bundled SQLite (32,766).

### 1.2 Safeguards kept

- **One transaction per cycle**, as before. A failure in any chunk rolls back the whole cycle, watermarks included. Tested (Part 4, fault run; `HistoricalRecoveryTest`).
- **Plain `INSERT` only.** No `INSERT IGNORE`, no `upsert`, no overwrite. Every unique constraint is unchanged. A row that already exists makes the cycle fail; it is never skipped or replaced. Tested by planting a conflicting row.
- `WorkItemBuilder` still uses `insertOrIgnore` in chunks of 200 for work items, exactly as since Phase 3. It was not touched: it is the guard against a concurrent manual placement, and it was out of scope.
- **History and evidence:** every change to a stored record (history rows, presence, moves, merges, supervisor states) keeps the per-row code. `first_seen_at`, `quinos_sales_id_first_seen` and `observed_late` are set only on insert, from the same per-row logic as before.
- **Collector lock and idempotency:** unchanged. Every write path preloads first, so a stored row is never inserted twice.
- **Order:** rows are inserted in Quinos id order, so auto ids, and any tie-break that relies on them, are as before.

### 1.3 Other costs found and fixed

- **Matcher CPU.** With the statements gone, the matcher was the largest cost: it filtered every candidate list linearly, 1.97 s of the first catch-up cycle. Candidates are now indexed by bill and by description. These indexes are only a pre-filter: the original predicates still run on every candidate. Cost: 99 ms.
- **Kitchen recheck order.** The recheck took `limit` present orders ordered by `last_rechecked_at` only. On ties, MariaDB and SQLite picked different rows. It now also orders by `id`. This changes which orders are rechecked on a tie, not what a recheck does.

### 1.4 Kept per row, on purpose

| What | Why |
|---|---|
| Changed and reappeared sales lines, bills, kitchen records | They write history rows. They are rare, and they are evidence. |
| Work-item reconciliation (about 250 `UPDATE`s in the first catch-up cycle) | Each row carries an optimistic-lock `version`. Batching would change when the version moves and could hide a concurrent supervisor action. |
| Ambiguous match status | Each line carries its own candidate list. |

---

## Part 2. Watermark integrity

### 2.1 Run 6, explained

All figures were checked against the local Quinos copy and the pre-run-6 backup.

| Figure in run 6 | Explanation | Verified |
|---|---|---|
| Kitchen order watermark 472, highest stored order 539 | The order stream read 125 orders (348–472) and stopped at its batch size, so the watermark is 472. The line stream read 250 lines (349–598). Their parent orders 473–539 were fetched by id so that each line has its order. | All 67 orders 473–539 have lines among the 250 read. |
| 192 new orders | 125 from the stream + 67 parents | ✓ |
| Sales watermark moved by 267 ids, 1,952 snapshots added | Quinos has 267 rows in (1,400,281, 1,400,548]: 250 of type 1, stored, and 17 of type 3, which the stream does not read (`type IN (1,4)`). The other 1,702 snapshots are lines **ahead** of the watermark, up to 1,408,813. They were read because their bills (194) were re-read in full (`sales_lines_by_bill` = 1,944). All 1,702 are flagged `observed_late`. | ✓, nothing skipped |

### 2.2 Records loaded ahead of a watermark

They cause no skip, no duplicate and no early coverage:

- **No duplicate:** when the stream reaches them, they are found by the preload and treated as unchanged, so only `last_seen_at` moves. `first_seen_at` and the late flag stay as first recorded.
- **No skip:** the watermark advances only by the stream's own reads. A record read through its bill never moves it.
- **No early coverage:** coverage periods are computed from the stream's progress, not from the newest record held.

Regression tests (`HistoricalRecoveryTest`):

- lines read ahead of the watermark through their bill are met again by the stream without a duplicate, without a new first observation and without a new late flag;
- kitchen orders stored as parents ahead of the order watermark are stored once, and the stream passes over them.

The type-3 rows were checked by query against the Quinos copy; they are excluded by the stream's existing `type IN (1,4)` filter, which is unchanged.

---

## Part 3. Historical evidence re-evaluation

### 3.1 The rule

A record collected before the evidence needed to judge it must be judged again when that evidence arrives. Until then, the check must neither report it nor clear it.

The integrity check (`IntegrityChecker`) now does three things.

1. **It holds a subject while its evidence is pending.** For each kind of finding, the check knows which streams supply its evidence:
   - missing kitchen record, group shortfall, quantity: kitchen records and activity;
   - surplus: activity;
   - unlinked kitchen record: activity and sales lines.

   While any of those streams has a backlog, it does not report the subject, and it does not clear an existing finding on it. The subject is "held" and remembered in a collector-state row (`integrity_check`: `pending_since`, `pending_subjects`).
2. **It looks back far enough.** The usual scope is records first seen in the last 24 hours. If a held subject is older, the next check widens its scope to cover it, so a long catch-up cannot push a held subject out of scope. The report shows `scope_since`, `scope_widened`, `held_evidence_pending` and `evidence_pending`.
3. **It reassesses with a reason.** When a finding's condition no longer holds, the reason now says what changed:
   - "A kitchen record is now linked: kitchen line 410";
   - "Reassessed: not expected …" when a Back Office save read late shows the item was not routed;
   - when the same subject is now reported under another code: *"Reassessed with the evidence collected since: now reported as CODE ("title"). The original finding and its evidence are kept."*

The collector does one new thing. **When a backlog clears, it rematches.** On the cycle where the sales or activity stream catches up, the bills that still have unlinked or ambiguous kitchen lines inside the check scope are matched again (`settleAfterCatchUp`). Transfer marks read late now also bring the kitchen orders sent from the source table back to the matcher (`SalesSync::touchSentFrom`).

### 3.2 What is kept

- **The original observation:** `first_seen_at`, the late flag and the configuration snapshots are never rewritten. A test asserts the snapshots are unchanged after a late Back Office save is read.
- **Earlier findings:** a finding is never deleted or edited. When it no longer holds, it is cleared with an event and a reason. When the subject is reclassified, the new finding is a new row and the old one stays with its details.
- **Supervisor decisions:** only `open` findings are cleared automatically, as before. A finding a supervisor has taken (for example `investigating`) keeps its status and gets a `condition_cleared` event. Tested.
- **Audit history:** every reassessment is an appended event.
- **Links:** a rematch can only change **automatic** links and groups, which are working conclusions and have always been recomputed when a bill is matched again. Links and groups a supervisor confirmed (`state` other than `auto`) are never touched. In the equivalence runs, the rematch added one link and removed none.

### 3.3 Saved, observed, effective

A configuration fact has three different times, and findings now show all three (`details.configuration`):

- **saved**: the Back Office log entry, if read, for example "printer #12 saved at 2026-12-22 23:03:43 on DESKTOP-…";
- **observed**: when the collector last read it, or the gap in which it changed, for example "Not observed: no read between 2026-12-22 15:32:20 and 2026-12-24 08:58:44";
- **effective at the terminal**: never observable directly, because a terminal routes with the configuration it loaded at start-up. The finding names the indirect evidence: the terminal-cache window, or kitchen records for that printer during the gap ("Kitchen records for printer #12 exist inside the outage from 2026-12-23 11:04:16 … so its Kitchen Display flag was already on").

### 3.4 Each case

| Case | What happens now | Test |
|---|---|---|
| **The 152 unread Back Office save and maintenance rows** (9 Dec 10:46 – 23 Dec 15:09) | While the activity stream is behind, no missing-record finding is raised on the strength of the snapshots alone. Once read, the saves date the changes. On the isolated catch-up all 152 were read (99 saves, 51 item maintenance, 2 printer maintenance), and findings cite them. | "a Back Office save still being read is used …": the line is reassessed `not_routed_before_logged_change`. |
| **Printer and item routing changes** | Changes are still observed only by snapshots; saves only date them. A late save can move a line from "possible" to "not expected", with a reason. | same |
| **Terminal configuration caching** | Unchanged rule (12 h window). Late kitchen records count as evidence of the routing in force. A "possible" finding becomes "probable" and is reported as a new finding; the old one is cleared with the reassessment reason. | "a finding reclassified by late evidence …" |
| **Late sales lines** | A kitchen record whose sales line has not been read yet is not reported unlinked while the sales stream is behind. It links when the line arrives. | "a kitchen record whose sales line is still being read …" |
| **Transfers and bill movements** | No missing record while the transfer is still being read. When the transfer mark arrives, the kitchen orders sent from the source table are matched again. | "a transfer still being read …": linked pass 2, medium. |
| **Missing kitchen records** | Held while the kitchen stream is behind. An open finding is held, not cleared, then cleared with "A kitchen record is now linked: …". | "no missing record is reported while …", "an open finding is held …" |
| **Records ahead of their watermark** | Part 2.2. | two tests |
| **Held beyond 24 h** | The scope widens to the oldest held subject. | "a finding deferred … is still evaluated after the look-back window" |

---

## Part 4. Before-and-after equivalence

### 4.1 Method

- **Copies:** two seeds, read-only from the local databases into SQLite files.
  - `pre-run6`: the application database as it was before run 6, rebuilt from the 6C.2C backup (13,123 rows);
  - `live-now`: the application database as it is now (16,426 rows).

  Quinos is the local copy, read with SELECT only and not modified. The application connection of every run points to its own SQLite file; MariaDB is never written to.
- **Code:** the collector as it was before this phase (snapshot of `app/`), and the final code, each run against its own copy of the same seed with the same frozen clock (24 Dec 12:00:00, then 20 s per cycle; 08:58:44 for the reproduction of run 6).
- **Comparison:** every `kitchen_*` table, row by row and column by column, after the runs. The only columns allowed to differ are the bookkeeping ones in 4.3.

### 4.2 Results

| Scenario | How | Result |
|---|---|---|
| Quarter batches, full history | pre-run6, 35 cycles (32 catch-up, 3 empty) | Identical |
| Default batches, full history | pre-run6, 11 cycles | Identical |
| Repeated cycles and empty cycles after catch-up | the same runs, plus 20 extra empty cycles | Identical. Empty cycles write only bookkeeping. |
| Chunk size | `write_chunk` 1, 7 and 250 | Identical databases |
| Interrupted transaction, failure half-way through a bulk insert | cycle 1 made to fail right after the third chunk of new sales lines (rows 501–750) was written | The copy after the failure equals the seed except the run row and the failure fields of the global state: the whole cycle was rolled back, watermarks included. |
| Restart after a failed cycle | the same copy, cycles continued | Final state equals the uninterrupted run, except the time shifts in 4.3. |
| Duplicate source records | an earlier version of sales line 1,400,300 planted in the copy before cycle 1 | One row. Updated through the per-row path, with history. `first_seen_at` (8 Dec) and `observed_late` kept. No duplicate. |
| Row conflict | a planted row with an id the cycle will insert | The cycle fails and rolls back. Nothing ignored, nothing overwritten (PHPUnit). |
| Late records | lines read ahead of the watermark (Part 2) | Covered by both catch-up runs. |
| Configuration changes during catch-up | PHPUnit (Part 3.4), the synthetic outage scenario (a printer change inside the outage, Part 6.3) and the real-data replay (item changes during the day, Part 7.2) | As expected. The local Quinos copy is static, so the catch-up copies themselves contain no change during the catch-up. |
| Original vs final on the current database | live-now, quarter batches, with the integrity check | Same findings except kitchen line 401 (below), and the new `details.configuration`. |

### 4.3 Expected differences

1. **Time bookkeeping:**
   - `created_at` and `updated_at` differ between the harness and a real run, because the harness clock is frozen within a cycle;
   - `db_clock_offset_seconds` in the run log reflects the real Quinos clock at the moment of each run.
2. **Recheck tie-break (1.3):** 3 orders differ in `last_rechecked_at` and `recheck_count` between the original and final code at quarter batches.
3. **Fault run:** the failed attempt moved the restart 20 s later. So the configuration snapshots' `observed_from`/`observed_to` and the coverage period's `covered_from` are 20 s later. The coverage period before it ends with `unknown` rather than `collector_stopped`. This is the existing behaviour after a failed cycle.
4. **One more link (the intended effect of Part 3):** quinos kitchen line 401 ("Take Away Food", asian printer, bill 185403) now links to sales line 1,402,801 on bill 185417. The link is pass 2, medium confidence, criteria `moved_bill` and `ar_remark`. The sales line carries "TRNS FROM … by …" and was created 2 s earlier. The link is made by the rematch after the catch-up. In 6C.2C this record was reported as `TXN_KITCHEN_LINE_MOVED_OUT`. It is not one of the five unmatched asian-printer records.

The harness also reproduces run 6 itself. From the pre-run6 seed, the original code's first quarter cycle wrote the same 1,952 sales lines with 5,986 statements; the real run 6 issued 5,971. The 15 extra statements are SELECTs from the harness's own checks.

---

## Part 5. Complete catch-up on copies

From `live-now` (the database as it is now) with the final code: quarter batches (31 catch-up cycles) and default batches (8), each followed by 20 empty cycles so every line is past the 300 s grace, then two integrity checks.

| Check | Result |
|---|---|
| Streams at the Quinos boundary | Kitchen orders 641, kitchen lines 948, sales lines 1,409,104, activity 1,095,008. No backlog. |
| Completeness | Orders 641 of 641, lines 948 of 948, no duplicate. 13,625 sales snapshots, no duplicate. |
| **Bill 186108** | **7 missing kitchen lines**: `TXN_PROBABLE_NOT_OBSERVED`, 4 single lines and 3 "1 of 2" group shortfalls. |
| **Bill 186094** | **2 missing**: `TXN_PROBABLE_NOT_OBSERVED`. |
| **Bill 186101** | **No finding.** The Take Away Food group is matched. 6C.2B had a false `TXN_GROUP_SHORT`; 6C.2C and 6C.2D have none. |
| **The five unmatched asian-printer records** (370, 472, 477, 513, 516) | Still unlinked (`TXN_KITCHEN_LINE_UNLINKED`): no new evidence supports a match. 412 and 433–436 stay `MOVED_OUT`. 401 is linked (4.3). |
| Legacy routing | Distinguishable. A legacy variant (printers 16 and 17 classed as legacy) differs only in its `kitchen_settings` rows: printer 17 is mapped explicitly to TEST-KDS, and an explicit mapping takes precedence over the legacy class by design. Station mappings were not changed. |
| Observation only | 947 work items unassigned, 17 on the mapped TEST-KDS station in observation mode. Events: only `identity_uncertain` (2) and `source_cancelled` (8). **No acknowledgement or preparation event, no monitor exception.** |
| Paper | **No "printed" claim.** 6 `PAPER_NOT_OBSERVABLE` findings. |
| Checks | Check 1: 25 detections, 1 cleared (`COL_COLLECTOR_STALE`, "Collection resumed"), 0 held. Check 2: 0 created, 25 observed (idempotent). About 2 s each, no Quinos query. |
| Quarter vs default | Identical in every section above. |

Open findings after the check: `TXN_KITCHEN_LINE_UNLINKED` 14, `TXN_PROBABLE_NOT_OBSERVED` 9, `TXN_VOID_AFTER_SEND` 8, `TXN_KITCHEN_LINE_MOVED_OUT` 6, `TXN_DUPLICATE_KITCHEN_RECORD` 3, `COL_COVERAGE_GAP` 3, and the configuration and routing findings.

**Why "probable" and not "expected" for 186108 and 186094.** The 6C.2B and 6C.2C replays reported these items as "expected" or as group shortfalls, because the replay observed the configuration through the day. These copies contain no configuration read between 22 Dec 15:32 and 24 Dec 08:58. So the routing in force is inferred from kitchen records for those printers during the gap, and the finding says so. This is the honest level for these copies.

**Limitation, not changed: 186078.** The coffee lines 1,408,483 and 1,408,484 (printer 5, routing probable) were first seen in run 6: a single cycle, then 3 hours without collection. Coverage for them starts after their send, so the check skips them as `outside_coverage`, which is the existing coverage rule. A possible refinement is to judge late rows by the coverage of the kitchen stream at their source time. It is not implemented, because it changes what counts as monitored.

---

## Part 6. Performance

### 6.1 Measurements

SQLite copies, one process, PHP 8.5, with the clock frozen as in Part 4. MariaDB was not benchmarked (no benchmark database allowed). Quinos queries go to the real local MariaDB copy, so they are real.

**Catch-up of the backlog behind run 6 (pre-run6 seed)**

| | Quarter, before | Quarter, after | Default, before | Default, after |
|---|---|---|---|---|
| Cycles to catch up | 32 | 32 | 8 | 8 |
| Application statements | 41,562 | **5,909** (−86%) | 38,214 | **3,874** (−90%) |
| SELECT / INSERT / UPDATE / DELETE | 20,554 / 12,783 / 8,193 / 32 | 3,697 / 1,082 / 1,098 / 32 | 18,977 / 12,757 / 6,472 / 8 | 2,103 / 992 / 771 / 8 |
| Quinos queries | 534 | **534** | 148 | **148** |
| Total time | 32.3 s | **15.9 s** | 35.4 s | **12.4 s** |
| First cycle: statements / time | 5,986 / 5.8 s | **583 / 2.65 s** | 11,330 / 14.1 s | **1,264 / 5.1 s** |
| Longest transaction | 5.8 s | 2.6 s | 14.1 s | 5.1 s |
| Longest single query | 20 ms | 21 ms | 25 ms | 26 ms |
| Peak memory | 42.5 MB | 43.0 MB | 44.7 MB | 47.4 MB |
| Memory above base after the run | 3.9 MB | 4.4 MB | 4.5 MB | 5.1 MB |

**Catch-up of the current database (live-now seed, quarter batches):** 35,640 → 5,390 statements, 26.6 → 13.4 s, Quinos 517 both.

**Steady state (empty cycles after catch-up):** about 50 statements, 93–234 ms, 13 Quinos queries; memory flat. Normal collection during service: Part 7.2 (real-data replay, cycle p50 44 ms, p95 151 ms, max 380 ms).

**Chunk size 1** (every other optimisation kept): 28,598 statements. The chunked inserts alone remove about 22,700 statements.

### 6.2 Against the targets

| Target | Result |
|---|---|
| ≥ 70% fewer statements | **86–90%** fewer for a catch-up, 87% for the outage resume cycle. |
| Quarter catch-up cycle < 5 s | **Met:** longest 2.65 s. |
| Default catch-up cycle < 15 s | **Met:** longest 5.1 s. |
| Normal collection < 500 ms | **Met:** empty cycles 93–234 ms; replay p95 151 ms, max 380 ms. |
| Peak memory < 96 MB | **Met:** 47 MB catch-up; 86 MB for the whole replay day. |
| Zero missing or duplicated records | **Met** (Part 4 and Part 5). |
| No increase in Quinos load | **Met:** identical query counts. |

### 6.3 From 12,007 to about 1,500

The 12,007 figure is the resume cycle of the 6C.2C synthetic outage scenario (6C.2C Part 4.2): collector down 12:00–14:00 during a peak, with a printer change inside the outage. On resume, a single cycle wrote every sales line it had not seen, one row at a time. The 6C.2C profile put 74% of all statements in `SalesSync::saveLines`, at one SELECT and one INSERT or UPDATE per line. Bills, links, kitchen records and activity events made up most of the rest, also one row at a time.

After the change, in the same cycle:

- the sales-line SELECTs become one preload per 1,000 lines;
- the INSERTs become one statement per 250 new lines, plus one id read-back per chunk;
- unchanged lines become one `UPDATE … last_seen_at` per 500;
- bills, links, kitchen records and activity events are batched the same way;
- what is left is the fixed work of a cycle (configuration, reads, coverage, state) and the work-item reconciliation, which stays per row (Part 1.4).

Measured with the same script, the same seed and the same events on the new code (`synth.php`, counts include both connections):

| Scenario | Heaviest cycle: queries | Heaviest cycle: time | Peak memory | Total time | Result vs 6C.2C |
|---|---|---|---|---|---|
| Outage, resume cycle | 12,007 → **1,519** (−87%) | 21.4 → **4.8 s** | 65.4 → 65.0 MB | 226 → 177 s | **Identical**: completeness, voids, moves, closures, link passes, work items, findings (`COL_COVERAGE_GAP` ×1 only), coverage periods, 1,095 late lines |
| Three-day catch-up, default batches | 25,872 → **1,724** (−93%) | 46.5 → **7.8 s** | 79.3 → 83.5 MB | 383 → 191 s | **Identical** (5,529 lines linked, 5,672 work items, no finding) |
| Three-day catch-up, quarter batches | 7,054 → **586** (−92%) | 12.3 → **2.5 s** | 59.1 → 61.2 MB | 273 → 143 s | **Identical** |

Peak memory rises by up to 4 MB in the large default-batch cycle, because each chunk's rows are held until they are inserted. It stays well below the 96 MB target and the 128 MB limit.

### 6.4 Where the time goes now

The statement count no longer drives the time. In the first quarter cycle, application database time is 132 ms of 2.6 s, and was 323 ms of 5.8 s before. The rest is PHP work:

- sales-line upsert and routing, about 0.95 s per 2,194 lines;
- work-item placement, about 0.3 s;
- matcher, 0.1 s.

On SQLite a statement costs a few microseconds. On MariaDB over TCP it costs a round trip: run 6 took 7.0 s on MariaDB for 5,971 statements, against 5.8 s in the harness. So the reduction should save more time on the real database than these figures show. That is an estimate, not a measurement.

---

## Part 7. Verification

### 7.1 Results

| Check | Result |
|---|---|
| Full test suite (`php artisan test`, run alone) | **973 tests: 972 passed, 1 optional skip; 12,363 assertions**, 293 s. 6C.2C was 961 / 12,204. |
| Operational simulator (`kitchen:simulate verify`) | **169 checks, 0 failed**, 34.2 s. |
| Analytics simulator (`kitchen:simulate analytics`) | **57 checks, 0 failed**. |
| Real-data replay (23 Dec, legacy classification) | **1,693 events, 2,461 cycles, 0 failures**, 809 s. Identical to 6C.2C except the new configuration details (7.2). |
| Synthetic scenarios (outage, three-day catch-up) | Three scenarios on synthetic Quinos (outage, three-day catch-up at default and quarter batches): **identical to 6C.2C**, with 87–93% fewer queries in the heaviest cycle (6.3). The peak scenario was not rerun, because it has no catch-up. |
| Isolated complete catch-up | Part 5 |
| Asset build (`npm run build`) | Passed. `public/hot` not touched. |

New tests: `HistoricalRecoveryTest`, 12 tests:

- chunked writes equal one-by-one writes, and repeats are idempotent;
- a failure in the second chunk rolls back the whole cycle, and the next cycle completes;
- a row that already exists fails the cycle instead of being ignored or overwritten;
- lines read ahead of the watermark;
- parent orders ahead of the order watermark;
- and the seven historical-evidence cases of Part 3.4.

### 7.2 Real-data replay compared with Phase 6C.2C

The same 23 Dec replay as 6C.2B and 6C.2C, rerun on the final code (`b-f6c2d2-031535`, legacy classification, full workflow mode).

**Input correction.** The replay rebuilds the morning's item routing from the application database's open item-routing snapshots. Since run 6, those snapshots show the routing *after* the 23 Dec edits, so a first rerun saw no item edit: 1,687 events instead of 1,693. It started from the edited routing, which gave 13 extra `TXN_ROUTING_UNCERTAIN` and small routing differences. That was an input difference, not a code difference. The replay now takes those snapshots from the pre-run-6 copy (`PREV_SQLITE`). With the same 1,693 events and the same six item edits, the comparison is:

| | 6C.2C | 6C.2D |
|---|---|---|
| Events / cycles / failures | 1,693 / 2,461 / 0 | identical |
| Every kitchen table, row by row (42 tables) | | **identical**, except below |
| Exceptions | 227 | 227, same codes, statuses and subjects |
| Last check: transaction / configuration / monitor detections | 14 / 25 / 157 | identical |
| Cycle time p50 / p95 / max | 51 / 174 / 473 ms | **44 / 151 / 380 ms** |
| Check time p50 | 1,410 ms | 1,300 ms |
| Peak memory | 84 MB | 86 MB |
| Wall time | 902 s | 809 s |

The only differences:

- `db_clock_offset_seconds` in every run row: the real Quinos clock at the time of each replay;
- the 7 `TXN_EXPECTED_NOT_OBSERVED` findings (bill 186094 and others) carry the new `details.configuration` block. Every other detail key is equal. So the 151 observations of them have a different `details_hash`.

During service, batched writes change nothing. They make a difference only when there is a lot to write.

### 7.3 Remaining limitations

- **Timing is from SQLite copies only.** No MariaDB benchmark database was allowed.
- **The catch-up copies' Quinos is static,** so a configuration change *during* a real catch-up is covered by PHPUnit, the synthetic outage and the replay, not by the catch-up copies themselves.
- **186078 coverage** (Part 5): an existing rule, with a proposal, not implemented.
- **TEST-KDS and legacy:** printer 17 is both on TEST-KDS and in the legacy class. The explicit mapping wins by design. Station mappings were not changed.
- **`WorkItemBuilder` keeps `insertOrIgnore`** (Part 1.2), unchanged since Phase 3.

---

## Part 8. Proposed controlled catch-up of the populated development database

**Needs your approval. Nothing below has been run.**

### 8.1 What it would do

Bring the local application database up to the Quinos copy's boundary with the final code: about 31 quarter-batch cycles. On the copy this took 13 s on SQLite, and should take less than a minute on MariaDB. Then wait out the grace period with empty cycles and run one integrity check.

### 8.2 Before

1. Confirm nothing has changed since this document:
   - migration batch 28 is the last applied, and `2026_12_31_000002` is pending;
   - run 6 is the last run;
   - the watermarks are kitchen orders 472, kitchen lines 598, sales 1,400,548, activity 1,089,878;
   - the collector is disabled; no scheduler is running; the operating mode is observation only for every station; there are no routing rules.
2. **Backup:** `backup.php backup` of every `kitchen_*` table and `migrations`, then `backup.php verify` (row counts, content hashes, `CHECKSUM TABLE`), as in 6C.2C Part 5.5. Stop if verification fails.
3. Record the Quinos boundary (max ids of the four streams) with a SELECT-only query.

### 8.3 Running it

- One guarded script, an extension of the 6C.2C `collect1.php`, with the same refusals: local environment, both database identities, the collector disabled, no simulation, observation only.
- Quarter batches set in memory for that process only. No `.env` or config file change.
- Cycles run **one at a time** through the normal `CollectorRunner` (lock, transaction, run log), until no stream has a backlog, **at most 40 cycles**.
- After every cycle the script prints and records:
  - the cycle status;
  - the four watermarks and backlog flags;
  - rows by stream;
  - application statements by type, and Quinos queries;
  - duration, transaction duration, peak memory.
- Then 20 empty cycles (grace), and one `kitchen:check` with the report saved.

### 8.4 Stop conditions (stop at once, run nothing more)

- a failed cycle, or a lock not obtained;
- a watermark that does not advance while its stream reports a backlog, or that moves backwards;
- a duplicate on any Quinos id, a sales snapshot count that disagrees with the rows read, or any unique-constraint error;
- more than 23 Quinos queries in a cycle: the most any quarter cycle needed on the copies (13–23);
- peak memory above 96 MB, or a cycle above 15 s;
- after the check: any acknowledgement or preparation event, any "printed" claim, a finding on bill 186101, or results for 186108 and 186094 that differ from Part 5.

### 8.5 Recovery

- **A failed cycle** rolls back on its own: the watermarks stay where they were, and the next attempt starts from the same place. Investigate before retrying.
- **A completed cycle with a wrong result:** restore the `kitchen_*` tables from the verified backup (DROP TABLE, then run the `.sql` files), as described in 6C.2C Part 5.7. The restore has not been rehearsed into a second database, because creating a database is not allowed.

### 8.6 After

Compare with Part 5, report, and stop for review. No `--loop`, no scheduler, and the collector stays disabled.

---

## Files

| File | Change |
|---|---|
| `app/Services/Kitchen/Support/BulkInsert.php` | New |
| `app/Repositories/Kitchen/SalesSnapshotRepository.php` | Preload, deferred inserts, bulk "seen" |
| `app/Repositories/Kitchen/KitchenRecordRepository.php` | Deferred inserts |
| `app/Repositories/Kitchen/ActivityEventRepository.php` | Preload, deferred inserts |
| `app/Services/Kitchen/Sync/SalesSync.php` | Batched `saveLines`; `touchSentFrom` |
| `app/Services/Kitchen/Sync/KitchenSync.php` | Batched reconcile; recheck tie-break |
| `app/Services/Kitchen/Sync/ActivitySync.php` | Relations after the flush |
| `app/Services/Kitchen/Matching/KitchenLineMatcher.php` | Group preload, chunked links, grouped status, candidate index |
| `app/Services/Kitchen/Collector/KitchenCollector.php` | Rematch after catch-up |
| `app/Services/Kitchen/Exceptions/IntegrityChecker.php` | Evidence pending, scope widening, reassessment reasons, configuration evidence |
| `config/kitchen.php` | `collector.write_chunk` |
| `tests/Feature/Kitchen/HistoricalRecoveryTest.php` | New, 12 tests |
