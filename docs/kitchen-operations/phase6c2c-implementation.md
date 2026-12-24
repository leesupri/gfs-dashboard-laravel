# Phase 6C.2C: Final collector reliability, routing implementation and controlled local acceptance

Status: implemented and verified locally (Part 6), uncommitted. Controlled local acceptance done on 24 Dec 2026 with your approval (Part 7): stopped for review.

With your approval, and only this:

- migration `2027_01_01_000001_create_kitchen_routing_rules` was applied locally (batch 28);
- **one** manual `kitchen:collect` cycle was run against the populated local application database, with quarter-sized batches set in memory for that process only.

Not done:

- no further cycle, no `--loop`, no scheduler; the collector stays disabled (`KITCHEN_COLLECTOR_ENABLED` unset);
- `kitchen:check` (exception detection) was not run;
- migration `2026_12_31_000002` (analytics indexes) is still pending;
- Quinos (local copy `db_gundaling`) was read with SELECT only;
- no `.env`, printer, terminal or permission change; no physical printing; no MariaDB benchmark database; no release version change.

Phase 6C.3 has not started.

Related documents:

- [phase6c2b-implementation.md](phase6c2b-implementation.md) and [phase6c2b-station-routing-design.md](phase6c2b-station-routing-design.md): the design approved for Part 3;
- [station-routing.md](station-routing.md): how routing works now, including routing rules;
- [order-integrity.md](order-integrity.md) and [exception-management.md](exception-management.md): new finding codes;
- [testing.md](testing.md): baseline and new tests.

---

## Part 1. Configuration change evidence

### 1.1 Three different facts

A Back Office change is evidence of three different things. They are kept apart everywhere (integrity check, Order Investigation, routing timeline).

| Fact | Evidence available | How it is used |
|---|---|---|
| **Saved**: the change was written in the Back Office | `tbl_activity_logs` "SAVE / UPDATE: <label>" rows, with time and Back Office terminal | the earliest time the new routing could be in force |
| **Potentially loaded**: a terminal could have picked it up | **none**. No restart, reload or configuration-refresh event exists in the log. Staff POS logins (29–45 per terminal per day) are sign-ins, not restarts | never used as a load time |
| **Observed in use**: a terminal actually routed with it | kitchen records (`tbl_kitchen_order_lines.printerName`) of the item after the save, per terminal | the only proof that a terminal used the new routing |

The collector's own configuration snapshots add a fourth fact: **read by the collector** (the 300 s slow cycle). That is when the portal saw it, not when Quinos used it.

### 1.2 Activity-log formats, validated on the local copy

Validated on every Back Office row of 22–23 Dec (66 rows) and on the November–December history before the parser relied on them.

| Row | Format | Example (local copy) | Parsed as |
|---|---|---|---|
| Back Office login | `LOGIN to Back Office` | 22 Dec 23:02:16, Back Office PC | `backoffice_login` |
| Screen opened | `OPEN : printerMaintenance` / `OPEN : itemMaintenance` | 22 Dec 23:02:50 | `printer_maintenance` / `item_maintenance` |
| Printer save | `SAVE / UPDATE: <name>` or `<name> -<code>` | `BAR PRINTER`, `cake printer -Cake Printer` | `backoffice_save` |
| Item save | `SAVE / UPDATE: <name>-<code>` | `Take Away Food-MF-15`, `- BlackPepper-MF0007`, `~ Cabe Dikit-MF-18` | `backoffice_save` |
| Generic save | `SAVE com.quinos.view.MasterListEditor$8` | paired with most labelled saves | context only |

Points checked before relying on them:

- **Names can start with "- " or "~ ", and codes contain hyphens** (`MF-15`). `ConfigChangeLog` therefore matches a label against the snapshot's exact `name-code` and `name` (printers also `name -code`). It never splits on the first hyphen.
- **A save names no field.** "SAVE / UPDATE: French Fries-SN0026" is logged four times in 5 minutes. The log does not say what changed, so a save only narrows *when* routing may have changed. *What* changed comes from the configuration snapshots.
- **The terminal is the Back Office PC.** It says nothing about the POS terminals that route orders.

### 1.3 Terminals keep the routing they loaded

Measured on bill 186101 and the terminal-cache fixture:

- Take Away Food (item 101) was saved at **23 Dec 12:44:24**, with printers 16 and 17 removed.
- **Every** POS terminal (cashier, order2, order3, order4) kept sending it to KITCHEN PRINTER + asian printer until at least **16:03**, more than three hours after the save.

So a save is not a load, and the old routing can stay in use for hours. The integrity check raises `ROUTING_PREVIOUS_IN_USE` once for that item (records 3, previous "KITCHEN PRINTER, asian printer", current "KITCHEN PRINTER"). It does not raise missing or unexpected records.

### 1.4 Reassessment of the 97 possible missing records of 22 Dec

**Situation.**

- The collector was down from 22 Dec 17:49 to 23 Dec 10:46.
- Kitchen Display was switched on for the printers at 22 Dec 23:03, inside the outage.
- 97 sales lines sent 15:32–19:51 were "possible missing record" (review level), because the configuration in force at their send time was not observed.

**Rule** (`ExpectedRouting`, basis `backoffice_save_after_send`):

- inside a configuration gap, a line sent **more than 900 s before the first logged save** in that gap keeps the routing observed before the gap;
- the 900 s margin absorbs clock differences between the Back Office PC and the terminals;
- lines sent after the first save stay uncertain. A save does not show when terminals loaded it (1.3).

**Result** on the replay copy:

| Classification | Lines | Evidence |
|---|---|---|
| `not_routed_before_logged_change` (cleared) | **97** | sent 15:32–19:51; first printer save 23:03:11 (more than 3 h later); the routing before the gap had no Kitchen Display on these printers |
| still possible | 0 | |

**What happens to the findings.**

- The original findings are **kept**. Their condition is cleared with the reason "Reassessed: not expected. <evidence> The original finding and its evidence are kept.", and their evidence stays attached.
- Order Investigation now explains each of these lines:
  - "no kitchen record expected: the routing in force when it was sent had no Kitchen Display";
  - "first saved inside the outage";
  - "A save does not show when terminals loaded the change".

None was downgraded without evidence. The rule only applies when a logged save inside the gap is later than the send.

---

## Part 2. Remaining investigation

### 2.1 Bill 186101 (Take Away Food transfer)

**Finding.**

- Kitchen line 817 was sent on bill 186102.
- Its sales line 1408892 was later moved to 186101 by a logged transfer.
- The matcher linked it correctly (pass 1, through the first-seen bill).
- The bill's group check then also counted that sales line in 186102's group, which gave a short/surplus group and a routing-uncertain finding.

**Fix.** `KitchenLineMatcher::finaliseGroups` no longer counts a sales line in a group when it is linked to a kitchen line outside that group.

**Fixture result** (`bill-186101`): no missing, unlinked or routing-uncertain findings; 11 kitchen lines linked.

### 2.2 The 11 unmatched asian-printer records (11–21 Dec)

Classified one by one. No automatic match by similar description, quantity or time was made.

| Kitchen lines | Classification | Evidence |
|---|---|---|
| 401, 412, 433, 434, 435, 436 | `TXN_KITCHEN_LINE_MOVED_OUT` (info) | a logged transfer of that item from the kitchen order's bill, at or after the send (less the evidence tolerance), to a bill the log does not name; quantity covers the kitchen line |
| 370, 472, 477, 513, 516 | still `TXN_KITCHEN_LINE_UNLINKED` | no sales line candidate and no logged transfer from the bill: these remain open for review |

Line 929 (23 Dec, bill 186135, HALL F02) has the same pattern and is also `MOVED_OUT`.

**New finding `TXN_KITCHEN_LINE_MOVED_OUT`.**

- It is raised only for an unlinked kitchen line, past the grace period, with a transfer event from its bill whose target is not named.
- Descriptions are compared trimmed (line 435 has a trailing space).
- Each transfer can explain only as many kitchen lines as its quantity and the bill's same-item records allow. A transfer already explained by a **linked** kitchen line is not used again.
- It is never a link: the kitchen line stays unlinked, because the destination bill is unknown.

### 2.3 The 16 remaining Expo warnings

**Cause.**

- All 16 are items still routed to the asian printer, which keeps Kitchen Display on in Quinos.
- No station prepares from the asian printer, so Expo expected a station that does not exist.

**With the 6C.2B legacy classification** (asian and western printers marked legacy, observation only): **0 warnings**. The printers' historical evidence (kitchen records, links, findings) is unchanged.

### 2.4 Permanent anonymised regression fixtures

**Extractor.** `docs/kitchen-operations/evidence/phase6c2c-fixture-extractor.php`.

- Read-only. It refuses anything but the local `db_gundaling` and `db_gfs_dashboard`.
- Anonymisation:
  - staff become "Staff" / employee 7;
  - customer names are not selected;
  - " by <name>" becomes " by Staff";
  - other remarks are replaced;
  - terminals become CASHIER-1, BACKOFFICE-1, TERMINAL-n (orderN kept);
  - no invoice ids, no prices.
- Leak check: no staff name appears in any fixture.

**Fixtures.** Stored in `tests/Fixtures/kitchen-real/` (5 files, about 240 KB). They are replayed minute by minute by `tests/Support/KitchenRealFixture.php`, skipping the recorded outage window, and the integrity check runs every 5 cycles.

| Fixture | Window | Regression asserted (`RealFixtureRegressionTest`) |
|---|---|---|
| `bill-186108` | 23 Dec 13:50–15:05 | exactly 4 expected-record findings (BBQ Chicken Wings, Chicken and Mushroom Pizza, Pepperoni Pizza, Sliced Klepon Cake) and 3 group-short (Gundaling Farm Steak, Mushroom Cream Soup, Steak Condiment); 16 kitchen lines linked; no paper claim; 2 reprint events |
| `bill-186094` | 23 Dec | 2 expected-record findings (Avocado Mouse, Sliced Pineapple Cake); kitchen order table HALL C03 at send; 11 linked |
| `bill-186101` | 23 Dec from 12:40 | no missing, unlinked or routing-uncertain finding; line 817 linked to sales line 1408892 (first seen on 186102), pass 1 |
| `terminal-cache` | 23 Dec from 12:40 | only `ROUTING_PREVIOUS_IN_USE` for item 101 (3 records); 4 linked |
| `outage-config-change` | 22 Dec 17:40 to 23 Dec | only the coverage gap "22 Dec 17:49 – 23 Dec 10:46 (17 h)"; lines reassessed `not_routed_before_logged_change`; Order Investigation wording as in 1.4; 9 linked |

---

## Part 3. Station routing implementation

The 6C.2B design is implemented. Its migration requirements are in Part 5; the migration is **not applied**.

### 3.1 What a routing rule is

A rule says what a kitchen line becomes at the portal's stations. It never changes Quinos. Quinos printers, items and terminals are read-only and unchanged.

| Scope | Matches | Example |
|---|---|---|
| Printer mapping (existing) | every line sent to a printer mapped to a station | KITCHEN PRINTER → Main Kitchen |
| Category, any printer / on one printer | the item's category at send time | category "Gelato" on BILL PRINTER → Gelato Bar |
| Item, any printer / on one printer | one item | "Gelato Merchandise" on BILL PRINTER → excluded |

**Actions.**

| Action | Effect |
|---|---|
| `station` | placed at the rule's station (assignment `mapped`, with `routing_rule_id`) |
| `exclude` | no work item at any station (assignment `ignored`); the line is still collected and still checked for missing records |
| `follow_parent` | a modifier line (for example a flavour) is placed with its parent line's work item |
| `instruction` | a serving instruction is shown with its parent line, at the parent's stations |

**Precedence** (most specific wins): item + printer > item + any > category + printer > category + any > printer mapping.

**When a rule does not apply** (the printer mapping applies, with a note on the work item):

- its station is inactive;
- a `follow_parent` / `instruction` line has no placed parent.

### 3.2 No classification without evidence

- **Subjects come from evidence only.** The item and category come from a kitchen line's item link of pass 1–2, or from a supervisor-confirmed link.
- A same-table (pass 3, low confidence) link or an unlinked line is **never** classified by description.
- The category is the one in the sales line's routing snapshot at send time (fallback: the configuration timeline's item at send time). Today's category is never used.
- Gelato Bar: no item is excluded or classified until a rule for it is drafted, previewed and applied.

### 3.3 Effective dating, preview and audit

**States.** Draft → applied → ended (or discarded).

**Applying.**

- `valid_from` / `valid_to` are set at apply time.
- Work items already created are **never moved**. A rule affects lines placed after it is applied.

**Preview** (required before applying).

- It replays the last 7 days (at most 5,000 lines) through the work-item builder twice: once with the applied rules, once with applied + drafts (minus pending ends).
- It lists every line that would move, gain or lose a station.
- Warnings:
  - a rule on a printer without Kitchen Display;
  - an inactive station;
  - "exclude does not change missing-record detection";
  - `follow_parent` / `instruction` on an item that is not a modifier.
- The preview has a hash. Applying requires that hash, so the set applied is exactly the set previewed.

**Audit.** Every draft, removal, discard, apply and end writes a `kitchen_routing_rule_events` row and a `StaffAuditLog` entry (`kitchen_routing_rule.<event>`).

**Permissions.** Viewing needs station view rights. Drafting, previewing and applying need station manage rights. No permission was granted in this phase.

### 3.4 Planned stations and the Gelato Bar

- Main Kitchen, Pizza, Beverage Bar, Cake & Dessert and Gelato Bar are ordinary stations created in the portal.
- No station name or Quinos id is hard-coded.
- The simulator scenario S60 builds the Gelato Bar this way (synthetic data):
  - a station with **no printer mapping**, in **observation only**;
  - a category rule "Gelato" on the bill printer → Gelato Bar;
  - an item rule `instruction` for the topping (T.Skip);
  - a category rule excluding retail (Tumbler) on the bill printer;
  - a bill with a Gelato Cup, its T.Skip child line, a Tumbler and an Es Teh Manis.

  The cup and its topping are placed at Gelato Bar together. The Tumbler is excluded, and the Es Teh Manis stays at the Bar through the printer mapping. The Gelato Bar records observation only (no workflow, never an Expo requirement), nothing is duplicated, and Quinos item routing is unchanged.
- **Modifiers, flavours and serving instructions are preserved.** Child lines (`quinos_parent_line_id`) follow their parent on the same send and station. On the local copy every T.Skip / G.Coffee / S.Martabe / Coffee Gelato line has its parent cup on BILL PRINTER.
- **Future direct service.** Gelato Bar uses the station operating modes from 6B/6C.1 (observation now; direct service later is a station setting, not a routing change).

### 3.5 Legacy printers

- Asian and western printers stay **legacy**, listed on the routing-rules page as "legacy route, creates no station work".
- Their kitchen records, links and findings are preserved.
- A rule naming a legacy printer takes precedence over the legacy classification (the rule is checked first). It would go through the same draft, preview (which lists every line it moves) and apply. No such rule exists.

### 3.6 Where to see it

- **Kitchen → Printers & Routing → Routing rules** (`/kitchen/routing-rules`): drafts, rules in force, past rules, the event history, item search, legacy printers.
- **Apply (preview)** (`/kitchen/routing-rules/apply`): the preview and the confirmation.
- **Routing → Items** now lists "rule #n: Action" next to the stations an item would reach.

---

## Part 4. Collector memory and performance

**Summary.** The 128 MB exhaustion had **three causes**, all fixed without raising any memory limit:

1. state kept between cycles in one process;
2. same-table matching that grew with the history of busy tables;
3. a reconciliation that loaded every catch-up work item at once.

A fourth finding, the per-row recheck, was a query and time cost rather than a memory one; it is fixed too.

**Harnesses** (scratch, not in the repository):

- `mem.php`: the populated application database's kitchen tables (13,123 rows) copied read-only into SQLite, with the local Quinos copy read-only;
- `synth.php`: a synthetic Quinos and application database, both SQLite. It generates:
  - bills with 1–3 sends, modifiers, duplicates and a two-printer item;
  - 3% voids, 4% table changes and 2% transfers;
  - closes after 60–80 min and unbumped kitchen orders (as on the local copy);
  - one Back Office item change that terminals adopt 20 minutes later.

Both run the real `CollectorRunner` in one process. They measure per cycle:

- memory in use after GC, and the peak during the cycle (`memory_reset_peak_usage`);
- duration;
- queries on both connections and rows read.

Query logging was off on every connection (it was not a cause). PHP 8.5.2, `memory_limit` 128M, baseline 30 MB.

### 4.1 Causes and fixes

| # | Cause | Evidence | Fix |
|---|---|---|---|
| 1 | **The matcher and the work-item builder kept the last cycle's data.** Both live as long as the collector (a whole `--loop`). | After one catch-up cycle the matcher still held 8,192 sales-line models, 600 kitchen lines, 719 desired and 585 used links. The builder held 600 placements. 40.4 MB was retained. | `KitchenLineMatcher::matchBills()` releases its state in `finally`. `WorkItemBuilder::sync()` releases its rules, subjects and placements. **Retained: 40.4 MB → 3.7 MB** (class loading and bounded caches), then about 1 KB per cycle. |
| 2 | **Same-table candidates were every line of every bill ever on the batch's tables.** A busy table (hall, take-away) brings its whole history. | The 8,192 models of one catch-up cycle; cycle 6 of the replay read 1,540 Quinos rows but peaked at 81.8 MB and took 19.7 s. | Lines of other bills are loaded only inside each kitchen line's widest matching window (±1,800 s, merged; at most 100 windows). Their modifier children and already-linked lines are added explicitly. This gives the same candidates: pass 3 accepts only within 600 s, and pass 2 within 60 s. `billsForTables` (unbounded) is removed. |
| 3 | **The work-item reconciliation loaded every work item in its 12 h window at once.** Catch-up items have no eligible time, so after a long outage **every** catch-up item is in the window by its creation time. | The synthetic three-day catch-up exhausted 128 MB in `WorkItemReconciler` → `SourceEvidence::forLines`, with default and with quarter batch sizes. | Reconciled in chunks of 500 work items (`kitchen.monitor.reconcile_chunk`), in id order. The items and the result are the same. |
| 4 | **Per-row recheck** (time and queries, not memory). Every unchanged kitchen order, kitchen line and open bill was read with its own SELECT and saved with its own UPDATE. The routing decomposition, used only on creation, was recomputed for every rechecked line. | A late peak-hour cycle: 947–1,577 queries and 0.7–1.2 s, of which SQL was 60–85 ms (SQLite) and the rest PHP. On MariaDB every query is a round trip, and every UPDATE a commit. | Stored records are loaded in one query per batch. The routing is decomposed only for new lines. Unchanged records get their seen times in **one** UPDATE per class (`deferSeen` / `flushSeen`); a changed record is still saved with its history. **Same cycle: 230 queries, 0.2–0.26 s.** |

**Not causes.**

- Query logging (off).
- Static caches: `RoutingResolver` items (bounded by the number of items), the printer classification (30 s), `KitchenSchema` (per connection).
- The configuration timeline (reloaded per cycle).
- The integrity check: 5.3 MB on its first run (class loading), then flat over 10 runs.

**What stays bounded by configuration.**

- Each cycle reads at most the batch sizes.
- The recheck reads at most `pk_list` (500) orders per tier. 500 orders and their lines due at once take about 19 MB for that cycle.

### 4.2 Measurements (after the fixes)

**Real data** (`mem.php`; the populated database's state of 22 Dec 15:32 against the local copy of 23 Dec):

| Scenario | Cycles | Peak | After GC | Retained | Time | Queries (Quinos) |
|---|---|---|---|---|---|---|
| Single catch-up cycle, before fixes 1–2 | 1 | 81.5 MB | 70.3 MB | 40.4 MB | 28.0 s | 18 |
| Single catch-up cycle, after | 1 | 53.0 MB | 34.4 MB | 3.6 MB | 14.9 s | 18 |
| Repeated cycles in one process | 40 | 53.0 MB (cycle 1); 39–47 MB (catch-up cycles 2–8); 35 MB idle | 34.43 → 34.57 MB | about 1 KB per cycle | 1.1–4.8 s catch-up; 17–22 ms idle | 10–15 |
| `--loop` for 3,600 s (fake sleeper) | 67 | 53.0 MB | 34.5 → 33.6 MB (steady) | none | 1.9–2.1 s per idle cycle (recheck of 294 unbumped orders) | 13 |
| Integrity check ×10 in one process | 10 | 57.7 MB | 39.6 MB, flat after the first | 5.3 MB once, then 0 | 1.3–1.4 s | |

**Equivalence.** The 40-cycle replay gives **identical** results before and after fix 2: 1,081 links, 948 match statuses, 80 groups and 964 work items, with no difference in either direction.

With all four fixes it is again identical, compared with the run after fix 2:

| Compared | Rows |
|---|---|
| links | 1,081 |
| kitchen lines | 948 (status, candidates, routing, hashes) |
| orders | 641 |
| sales lines | 13,625 |
| bills | 1,657 |
| work items | 964 (with notes) |
| work-item events | 10 |
| groups | 80 |
| findings | 60 |

After the fixes: cycle 1 peaks at 52.4 MB (14.4 s); the catch-up cycles 2–8 peak at 41–48 MB.

**Synthetic workload** (`synth.php`; every Quinos row compared with what was observed):

| Scenario | Workload | Cycles | Peak | After GC (first → last) | Cycle time p50 / p95 / max | Queries p50 / max | Missing / duplicate observations | Findings |
|---|---|---|---|---|---|---|---|---|
| **Peak hour** | 10:30–14:00, 2 h at 120 bills/h; 261 bills, 2,360 sales lines, 1,030 kitchen orders, 1,546 kitchen lines; a check every 5 min (43) | 2,521 (5 s) | 65.9 MB (a full recheck of 500 orders) | 34.5 → 37.4 MB | 82 / 576 / 828 ms | 64 / 237 | **0 / 0** in every stream; 13 voids, 7 transfers, 181 closes all observed | `ROUTING_PREVIOUS_IN_USE` ×1 (terminals kept the old routing for 20 min: correct). **No false positive** |
| **Outage + configuration refresh** | the same day, collector down 12:00–14:00 with the item change inside it, resumed until 15:00 | 1,801 | 65.4 MB | 34.5 → 36.9 MB | 31 / 426 ms; resume cycle 21.4 s | 64 / 12,007 (resume) | **0 / 0**; 1,095 lines marked late | `COL_COVERAGE_GAP` ×1 only |
| **Large catch-up**, default batches | three trading days (26–28 Dec), collector down from 26 Dec 10:05 to 29 Dec 10:00; 963 bills, 8,453 sales lines, 3,693 orders, 5,529 kitchen lines | 9 with backlog | **79.3 MB** (first resume cycle) | 35.6 → 39.0 MB | resume cycles 46.5, 23.8, 28.5, 30.2, 35.9, 23.3, 6.0, 6.6, 2.1 s | 25,872 (first) | **0 / 0**; all 5,529 linked; 5,672 work items, 0 duplicates | **none** |
| **Large catch-up**, quarter batches | the same | 33 with backlog | **59.1 MB** | 35.6 → 38.9 MB | 5.4–12.3 s each | 7,054 (max) | **0 / 0** | **none** |

Before the fixes, the same peak-hour day ran at 416 / 1,157 / 1,554 ms with 561 / 1,297 queries per cycle (per-row recheck). Both three-day catch-ups exhausted 128 MB (reconciliation).

The after-GC growth (about 1 KB per cycle) is per process. The runner exits after `loop_seconds` (50 s) and is started again by the scheduler, so it does not accumulate in production.

### 4.3 Catch-up in smaller batches

**Yes, without missing or duplicate observations.** The same three-day catch-up was run with the default batch sizes and with a quarter of them (kitchen orders 125, kitchen lines 250, sales lines 250, activity 250, `pk_list` 125).

**The final states are identical**, compared row by row on natural keys:

| Table | Rows |
|---|---|
| links | 8,024 |
| kitchen lines | 5,529 (match and routing status, late flag) |
| kitchen orders | 3,693 |
| sales lines | 8,453 (bills, first-seen bills, voids, transfer remarks) |
| bills | 963 |
| bill history | 1 |
| bill relations | 24 |
| work items | 5,672 (station, assignment, status, cancellation) |
| match groups | 337 |
| activity events | 1,042 |

**Why the results cannot differ.**

- Each stream advances by id watermark and records its own backlog.
- The matcher runs on the bills touched in the cycle, and its candidates are now bounded by time windows, not by the batch.
- Reconciliation is chunked by work-item id.

So a smaller batch only spreads the same work over more cycles.

**Trade-off.**

| Batches | Peak | Longest cycle | Cycles to clear |
|---|---|---|---|
| Default | 79 MB | 46 s | 9 |
| Quarter | 59 MB | 12 s | 33 |

Both are well inside 128 MB and inside the 120 s collector lock. Per-cycle memory is bounded by the batch sizes, not by the length of the outage.

**Recommendation.** Keep the defaults for now; no configuration was changed. Consider halving `sales_lines` and `kitchen_lines` before production if a single catch-up cycle longer than `loop_seconds` matters operationally.

### 4.4 Tests added

- `CollectorReliabilityTest`:
  - a long-running collector keeps no matching or placement state between cycles;
  - a recheck of unchanged records writes their seen times in bulk and still finds a bump (no per-row query, every seen time moved, routing kept).
- `BillMovementTest`:
  - same-table candidates include a bill seen on the table only in its history;
  - same-table matching never loads the old history of a busy table (40 bills two days earlier are never loaded; the pass-3 link and its modifier are unchanged). Verified to fail without the bound.
- `PreparationWorkflowTest`: reconciliation in chunks of one records the same cancellations, once.

---

## Part 5. Controlled local acceptance

**Stopped for approval.** A new migration is required (`2027_01_01_000001_create_kitchen_routing_rules`). As instructed, neither the migration nor the actual collector was run. Everything below up to 5.6 is done; 5.7 is the procedure proposed for approval.

### 5.1 Dry run on the local Quinos copy

Two dry runs were made. Neither wrote to the application database: the backup in 5.5 verified unchanged afterwards.

**1. The resume from the populated database's real watermarks** (the run that one manual cycle would perform).

- How: `mem.php`, Part 4.2. The 40 kitchen tables (13,123 rows) were copied read-only into SQLite, then the real collector ran against the local Quinos copy (read-only).
- Result:
  - 8 cycles cleared the backlog (294 kitchen orders, 600 kitchen lines, about 8,800 sales lines, about 5,400 activity rows);
  - cycle 1: 14.4 s, peak 52.4 MB;
  - afterwards, idle cycles of 10 Quinos queries.
- Final state:
  - 948 kitchen lines, 1,081 links, 964 work items, 80 groups;
  - 60 findings, including the reassessed 22 Dec findings (1.4);
  - identical across three runs (before and after the Part 4 fixes).

**2. `php artisan kitchen:dry-run --cycles=3 --init-lookback-ids=1000 --json`** (the shipped command: an in-memory SQLite application database, Quinos read with SELECT only).

| Cycle | Queries | Duration | Rows read | Backlog after |
|---|---|---|---|---|
| 1 | 23 | 36.1 s | 14,648 | activity, kitchen orders |
| 2 | 13 | 0.2 s | 1,914 | none |
| 3 | 10 | 0.02 s | 770 | none |

- Recorded: 641 kitchen orders, 948 kitchen lines (all "observed late": the empty database has no coverage), 6,389 sales lines, 652 bills, 365 activity events, 10 bill relations, 1,077 links.
- Routing: 948 exact.
- Matching: 923 linked, 25 unlinked.
- Link confidence: 998 high, 63 medium, 16 low.

The dry run has none of the stored history, so its findings are not comparable. The first dry run is the reference.

### 5.2 Database identities (read-only session)

| Connection | Database | Server | Version | Host in config |
|---|---|---|---|---|
| `mysql` (application) | `db_gfs_dashboard` | this PC | MariaDB 10.5.6 | 127.0.0.1:3306 |
| `reports_mysql` (Quinos copy) | `db_gundaling` | this PC | MariaDB 10.5.6 | 127.0.0.1:3306 |

- Both identities matched the expected names.
- Every configured connection points at 127.0.0.1. No production host is configured, and the collector refuses a production source unless `KITCHEN_ALLOW_PRODUCTION_SOURCE=true` (not set).
- `APP_ENV=local`. Passwords and user names were not printed.

### 5.3 No automatic workflow

| Check | Result |
|---|---|
| `kitchen.collector.enabled` | false |
| `php artisan schedule:list` | 6 portal report and cost tasks; **no kitchen task** |
| Windows Task Scheduler | no task runs PHP or artisan |
| Running PHP processes | your `php artisan serve` (left untouched) and my benchmark only; no collector, no `schedule:work` |
| Simulation mode | off |

### 5.4 Collector watermarks before any write

The last collector run was **22 Dec 15:32:20** (run 5 of 5, status ok, all manual). State per stream:

| Stream | Watermark (Quinos id) | Last success | Quinos end now (local copy) |
|---|---|---|---|
| `kitchen_orders` | 347 | 22 Dec 15:32:20 | 641 (23 Dec 18:35:12) |
| `kitchen_lines` | 348 | 22 Dec 15:32:20 | 948 (23 Dec 18:35:12) |
| `sales_lines` | 1,400,281 | 22 Dec 15:32:20 | 1,409,106 (23 Dec 19:22:33) |
| `activity_logs` | 1,089,628 | 22 Dec 15:32:20 | 1,095,008 (23 Dec 19:22:03) |
| `bills`, `config`, `kitchen_recheck`, `collector` | (no id watermark) | 22 Dec 15:32:20 | bills up to 186,139 |

No stream has failures or a backlog flag. One manual cycle would therefore catch up 294 kitchen orders, 600 kitchen lines, about 8,800 sales lines and 5,400 activity rows. That is the same catch-up the isolated replays ran (Part 4: 8 cycles to clear the backlog on default batch sizes).

### 5.5 Backup

- **Location (git-ignored):** `storage/app/kitchen-backups/20261224-routing-rules-migration/`.
- **Contents:** every `kitchen_*` table (40) and `migrations`: 41 tables, 13,164 rows, 3.6 MB of SQL.
  - Per table: `<table>.sql` (`SHOW CREATE TABLE` plus INSERT statements) and `<table>.json` (rows).
  - `manifest.json` (sha1 `26c125c9…`) holds row counts, a content hash of the ordered rows, `CHECKSUM TABLE`, and the file hashes.
- **Script:** `backup.php backup|verify` (scratch), read-only session. It refuses anything but the local `db_gfs_dashboard`.
- **Verification**, run twice (after the backup, and again after the dry run). No problem in any of the 41 tables, and no kitchen table missing from the backup:
  - files unchanged;
  - JSON rows equal to the manifest hash;
  - SQL row count equal;
  - the table itself unchanged since the backup (rows, content hash and `CHECKSUM TABLE`).
- **Not rehearsed:** a restore into a second database. Creating a database is not allowed in this phase; the SQL is plain `CREATE TABLE` and `INSERT`.

### 5.6 Proposed migration SQL (`php artisan migrate --pretend`, single file)

Command: `php artisan migrate --pretend --database=mysql --path=database/migrations/kitchen/2027_01_01_000001_create_kitchen_routing_rules.php`. Use the single-file path: the folder path would also apply the pending `2026_12_31_000002_add_kitchen_analytics_activity_indexes`, which is not approved.

```sql
-- KitchenMigrationGuard: refuses if the target has Quinos tables (tbl_sales, tbl_sales_lines, tbl_kitchen_orders, tbl_items, tbl_printers)
create table `kitchen_routing_rules` (`id` bigint unsigned not null auto_increment primary key, `scope` varchar(10) not null,
  `quinos_item_id` bigint unsigned null, `quinos_category_id` bigint unsigned null, `quinos_printer_id` bigint unsigned null,
  `subject_name` varchar(255) null, `printer_name` varchar(255) null, `action` varchar(16) not null, `station_id` bigint unsigned null,
  `state` varchar(10) not null default 'draft', `end_pending` tinyint(1) not null default '0', `valid_from` datetime null, `valid_to` datetime null,
  `reason` varchar(500) not null, `created_by` bigint unsigned not null, `applied_by` bigint unsigned null, `ended_by` bigint unsigned null,
  `version` int unsigned not null default '1', `created_at` timestamp null, `updated_at` timestamp null)
  default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `kitchen_routing_rules` add index `kitchen_routing_rules_item_index`(`scope`, `quinos_item_id`, `state`);
alter table `kitchen_routing_rules` add index `kitchen_routing_rules_category_index`(`scope`, `quinos_category_id`, `state`);
create table `kitchen_routing_rule_events` (`id` bigint unsigned not null auto_increment primary key, `routing_rule_id` bigint unsigned null,
  `event` varchar(30) not null, `summary` varchar(500) not null, `details` json null, `actor_id` bigint unsigned not null, `created_at` datetime not null)
  default character set utf8mb4 collate 'utf8mb4_unicode_ci';
alter table `kitchen_routing_rule_events` add index `kitchen_routing_rule_events_routing_rule_id_index`(`routing_rule_id`);
alter table `kitchen_work_items` add `routing_rule_id` bigint unsigned null;
```

**Requirements.**

- **Existing rows.** Two new empty tables, plus one nullable column on `kitchen_work_items` (an instant ALTER on MariaDB 10.5; 964 work items locally). No existing row changes.
- **Names.** The longest index name is 49 characters, within MariaDB's 64.
- **Rollback.** `down()` drops the column and both tables. It **refuses** if any rule was ever applied (`valid_from` set) or any work item carries a `routing_rule_id`. Rule history is never destroyed by a rollback.
- **Without it.** The collector, the work-item builder and the routing pages run unchanged without the migration, and the rules page answers "not migrated". The rollback tests exercise this: they roll the migration back and then run the collector.
- **Batch.** It would be applied as batch 28.

### 5.7 Procedure proposed for approval

**For approval: apply the migration, then run one manual local cycle.** Nothing below has been run.

1. **Re-check, read-only:**
   - `php p6c2c/safety.php`: identities, collector disabled, no kitchen schedule, watermarks unchanged since 5.4;
   - `php p6c2c/backup.php verify <backup>`: tables unchanged since the backup.

   If anything changed, take a new backup first.
2. **Apply only this migration:**

   ```
   php artisan migrate --database=mysql --path=database/migrations/kitchen/2027_01_01_000001_create_kitchen_routing_rules.php
   ```

   It should give batch 28 and two empty tables. `kitchen_work_items.routing_rule_id` should be all NULL.
3. **One manual collection cycle:** `php artisan kitchen:collect` (single run, no `--loop`). Do not enable `KITCHEN_COLLECTOR_ENABLED` and do not start the scheduler. Expected:
   - the 22 Dec 15:32 → now catch-up in several cycles (one run reads up to the batch sizes; the replay needed 8 cycles);
   - *correction, 24 Dec (Part 7.1):* the stored records actually ended at 7 Dec, not 22 Dec. 22 Dec 15:32 was when the last run took place, so the catch-up covers 8–23 Dec;
   - so either repeat `kitchen:collect` until the backlog flags clear, or accept a partial catch-up (both need your go).
4. **`php artisan kitchen:check`** once.
5. **Compare with the replay** (5.1, first dry run):
   - row counts per table before and after;
   - historical evidence unchanged (the content hashes of the backed-up rows that existed before);
   - coverage periods: one gap 22 Dec 15:32 → now;
   - missing-record findings: the 22 Dec reassessment and the 23 Dec findings as in the fixtures;
   - false positives, routing confidence, observation-only behaviour, duplicates (none expected);
   - storage growth (MB per table from `information_schema`).

**Rollback.**

- Migration only (no rule applied): `php artisan migrate:rollback --database=mysql --path=database/migrations/kitchen/2027_01_01_000001_create_kitchen_routing_rules.php`. `down()` refuses once a rule was applied or a work item records one.
- Collector data: the collected rows are additive.
  - To return to the backed-up state, restore the affected tables from the backup's `.sql` files (DROP TABLE + run the file), for every `kitchen_*` table and the kitchen rows of `migrations`.
  - This is a destructive step and needs its own approval.
  - The collector watermarks are part of `kitchen_collector_state` in the backup.
- `.env`, Quinos, printers and terminals are not touched by any of these steps.

---

## Part 6. Verification

All results below are from 24 Dec 2026, on the final code.

### 6.1 Results

| Check | Result |
|---|---|
| Full test suite (`php artisan test`, run alone) | **960 tests: 959 passed, 1 optional skip; 12,192 assertions**, 332 s. 6C.2B was 937 / 11,462. |
| Operational simulator (`kitchen:simulate verify`) | **169 checks, 0 failed**, 38.4 s. S60 adds 3: Gelato Bar placed by rules, observation only, Quinos item routing unchanged. |
| Analytics simulator (`kitchen:simulate analytics`) | **57 checks, 0 failed**. |
| Real-data isolated replay (23 Dec, SQLite copies, legacy classification) | **1,693 events, 2,461 cycles, 0 failures**, 902 s. See 6.2. |
| Asset build (`npm run build`) | Passed. `public/hot` unchanged (the user's dev server). |
| Browser checks (headless Edge, simulation server, synthetic data) | 18 screenshots of the rules page, the apply page and the routing diagnostics, at 390, 768, 1440 and 1920 px, light and dark. No page scrolls sideways at any width. See 6.3. |

New and changed tests in this phase:

- `RealFixtureRegressionTest` (5);
- `RoutingRulesTest` (11);
- `CollectorReliabilityTest` (+2);
- `BillMovementTest` (+2);
- `ExceptionDetectionTest` (+2);
- `PreparationWorkflowTest` (+1).

The busy-table test was confirmed to fail without the bound on table history. [testing.md](testing.md) has the baseline row.

### 6.2 Real-data replay compared with Phase 6C.2B

The same 23 Dec replay as 6C.2B (`b-f6-legacy-150256`), rerun on the final code.

| | 6C.2B | 6C.2C |
|---|---|---|
| Orders / lines / links / work items / bills | 119 / 421 / 549 / 434 / 72 | identical |
| Exceptions | 228 | 227 |
| `TXN_GROUP_SHORT` | 4 | 3 |
| Low-confidence item links | 4 | 3 |
| Last check: transaction detections | 15 | 14 |
| Last check: monitor detections | 157 | 157 |
| Cycle time p50 / p95 / max | 295 / 600 / 1,162 ms | **51 / 174 / 473 ms** |
| Check time p50 | 1,622 ms | 1,410 ms |
| Peak memory | 86 MB | 84 MB |

Every difference is accounted for:

- **Bill 186101** (Part 2.1): its false short group (match group 35) is gone, and kitchen line 287 links with high instead of low confidence. That is the one exception and the one transaction detection fewer.
- **Activity events:** 8 more rows, 5 `backoffice_login` and 3 `item_maintenance`. These are the Back Office formats validated in Part 1.2; they were ignored before.
- Every other code, count, link, routing basis, late flag and coverage period is the same.

### 6.3 Browser checks

The pages were captured on the operational simulation server with the synthetic `sim_supervisor` account. One draft rule was added in the simulation database only, so that the apply page has something to show.

- **Routing rules:** the draft, the rules in force (route to station, instruction, exclude), the add form, rule history, item search, legacy printers and the append-only audit.
  - At 390 px everything stacks in one column, and the tab strip scrolls inside itself.
- **Apply routing rules:**
  - the "In force from now" chip;
  - "What would have moved": 106 records over 7 days, none moved;
  - the exclude warning, the confirmation checkbox, and Back / Apply.
- **Routing diagnostics:** unchanged layout. The item table scrolls inside its card at 390 and 768 px, as before this phase.

Found and fixed during the checks:

- The two new pages showed the generic tab title and "Dashboard" in the header. They now pass their titles ("Routing rules", "Apply routing rules"), and a test checks this.
- The "rule #N" note on the diagnostics page was only tested in the service, so the end-to-end test now also checks the page.

Notes, not defects:

- The simulation applies its rules at its anchor time (24 Dec 17:49), which was later than the server clock during the capture. The diagnostics page therefore correctly treated them as not yet in force. Real rules start when they are applied. The test covers the page with a rule in force.
- The existing routing diagnostics pages (items, printers, printer detail) still had no page title. This predates this phase; fixed afterwards on request (Part 9).

Evidence (git-ignored, local only): `storage/app/kitchen-acceptance/phase6c2c/`, with `screenshots/` (18 PNG and `report.json`) and `replay-23dec-meta.json`.

### 6.4 Remaining limitations

- **Migration not applied; collector not run** at the end of Part 6. Both were done afterwards with your approval: see Part 7.
- **Restore not rehearsed.** The backup is verified (content hashes per table), but restoring it into MariaDB was not tried, because that would need a write to the populated database or a new database. Neither is allowed in this phase.
- **Catch-up batch sizes.** With the default sizes the 22 Dec → now catch-up runs as a few long cycles: the 3-day synthetic catch-up peaked at 79 MB with a 46 s longest cycle. Quarter sizes keep it under 60 MB and 13 s, with identical results. The default stays until you choose (see 4.3).
- **Resume cycle after an outage.** It still writes the sales lines it has not seen one row at a time (12,007 queries, 21 s in the outage test). This is bounded and correct, but not batched.
- **Five unlinked asian-printer records** (370, 472, 477, 513, 516) stay unlinked. They show no evidence of a move, and matching on description, quantity or time alone is not allowed.
- **Configuration timing.** No terminal restart or reload is logged in Quinos. When a terminal picked up a change is known only from the kitchen records it sends afterwards ("observed in actual use"), never from a log line.
- **Routing rules apply only to linked lines.** A kitchen line not linked to its sales line keeps its printer's station. A rule never classifies a line by its description.
- **No MariaDB benchmark** was run. All replay and performance figures are from SQLite copies.

### 6.5 Next steps (each needs your approval)

1. Apply migration `2027_01_01_000001` and run one manual local collection cycle, as in 5.7.
2. Decide whether the backlog is caught up by repeating `kitchen:collect` or left partial. Optionally choose smaller catch-up batch sizes for the first run.
3. Draft the Gelato Bar rules on the real configuration (category and printer from the local snapshots), review the preview, and apply them in observation only.
4. Later, and separately: a restore rehearsal into a disposable database, and the MariaDB benchmark.
5. Phase 6C.3 only after review.

---

## Part 7. Controlled local acceptance: results (24 Dec 2026)

Approved by you: migration `2027_01_01_000001` only, then **one** manual `kitchen:collect` cycle with the quarter-sized batches tested in 4.3. Scripts (scratch, read-only unless stated): `safety.php`, `backup.php verify`, `snap.php` (schema, row count and CHECKSUM TABLE of all 72 app tables), `collect1.php` (the cycle), `analyse.php`.

### 7.1 Before the migration

| Check | Result |
|---|---|
| Identities | `mysql` = `db_gfs_dashboard`, `reports_mysql` = `db_gundaling`, both MariaDB 10.5.6 on 127.0.0.1:3306, server `SLee-Photography`. Environment `local`; collector disabled; simulation off. |
| State since 5.4 | Watermarks, runs, kitchen migrations, max batch (27) and the local Quinos ends all unchanged. |
| Backup | `verify` passed on all 41 tables: row count, row-content SHA-1 and CHECKSUM TABLE equal to the manifest; files re-hashed unchanged. |
| SQL | `migrate --pretend` for the single file: identical to 5.6. |
| Other pending migration | `2026_12_31_000002` (analytics indexes) pending, left pending. |
| Baseline | Two snapshots of all 72 app tables, 6 s apart: identical. |

**Finding: where the stored data really ended.** The rows stored before this cycle came from one historical load on 22 Dec 15:07, which reached Quinos kitchen order 347, sent 7 Dec 16:23. "22 Dec 15:32" is when the last run happened, not where the data ended.

So the catch-up covers kitchen records **from 8 Dec**, not from 22 Dec as 5.7 assumed. Ids are almost in time order in Quinos (66 small inversions in 641 orders). The 22 Dec reassessment and the three bills of 23 Dec are therefore still ahead of the watermark.

### 7.2 Migration

```
php artisan migrate --database=mysql --path=database/migrations/kitchen/2027_01_01_000001_create_kitchen_routing_rules.php
```

DONE in 63 ms, **batch 28**. Snapshot before vs after, all tables:

| | Result |
|---|---|
| Tables added | `kitchen_routing_rules`, `kitchen_routing_rule_events` (0 rows each; indexes as in 5.6) |
| Schema changed | `kitchen_work_items`: column `routing_rule_id bigint unsigned NULL` added; no index change |
| Data changed | `migrations` +1 row (`2027_01_01_000001`, batch 28) |
| Unchanged | the other **70 tables**, byte-identical by CHECKSUM TABLE and row count |
| Existing work items | all 348 equal to the backup apart from the new column; `routing_rule_id` NULL on every row |
| Station mappings | `kitchen_stations` (1: TEST-KDS) and `kitchen_station_printers` (3) unchanged; **0 routing rules**, so nothing was activated |

### 7.3 The cycle

`collect1.php` refuses unless every safety condition holds:

- local environment and the expected database identities;
- the collector disabled and no simulation;
- no routing rules;
- operating mode 1 (observation) resolved for the default and for every station.

It then sets `kitchen.collector.batch` for this process only and calls `kitchen:collect --json` once (no `--loop`):

| Batch | `kitchen_orders` | `kitchen_lines` | `sales_lines` | `activity_logs` | `pk_list` |
|---|---|---|---|---|---|
| Used in this run | 125 | 250 | 250 | 250 | 125 |
| `config/kitchen.php` (unchanged) | 500 | 1000 | 1000 | 1000 | 500 |

The run was **run 6, manual, status ok, 1 cycle**. `kitchen:check` was not run, and the cycle recorded no finding: `kitchen_exceptions` and every other exception table are unchanged.

### 7.4 Results

**Execution:**

| | |
|---|---|
| Time | 7.05 s (cycle 6.83 s) |
| Memory | 22.6 MB before, **peak 44.7 MB** (52 MB allocated), 8.2 MB retained after; `memory_limit` 128M unchanged |
| Quinos queries | 21, SELECT only |
| App statements | **5,971**: 2,477 SELECT, 2,968 INSERT, 525 UPDATE, 1 DELETE |
| Database clock offset | 3,600 s, the known +1 h local MariaDB clock |

The single DELETE is the matcher removing outdated automatic match groups for the bills it re-matched. It removed nothing: all 27 earlier groups are still present.

**Table counts** (after the migration → after the cycle; 58 tables unchanged):

| Table | Before | After | |
|---|---|---|---|
| `kitchen_source_orders` | 347 | 539 | +192 |
| `kitchen_source_lines` | 348 | 598 | +250 |
| `kitchen_sales_line_snapshots` | 5,807 | 7,759 | +1,952 |
| `kitchen_bill_snapshots` | 642 | 841 | +199 |
| `kitchen_line_links` | 361 | 623 | +262 |
| `kitchen_match_groups` | 27 | 41 | +14 |
| `kitchen_work_items` | 348 | 600 | +252 |
| `kitchen_work_item_events` | 6 | 9 | +3 (`source_cancelled`) |
| `kitchen_activity_events` | 711 | 791 | +80 |
| `kitchen_bill_relations` | 33 | 36 | +3 (partial transfers from the activity log) |
| `kitchen_coverage_periods` | 15 | 22 | +7 |
| `kitchen_printer_snapshots` | 15 | 20 | +5 |
| `kitchen_item_routing_snapshots` | 3,420 | 3,442 | +22 |
| `kitchen_category_snapshots` | 0 | 61 | +61 (first recording of categories) |
| `kitchen_collector_runs` | 5 | 6 | +1 |
| `kitchen_collector_state` | 8 | 8 | updated |

That is 3,303 new rows in all. By the logical size of the backup (sales lines about 318 bytes per row), that is roughly **+1 MB**. The kitchen tables are 9.7 MB on disk (InnoDB estimate, which includes allocated pages).

**Collector watermarks:**

| Stream | Before | After | Backlog flag |
|---|---|---|---|
| `kitchen_orders` | 347 | 472 | yes |
| `kitchen_lines` | 348 | 598 | yes |
| `sales_lines` | 1,400,281 | 1,400,548 | yes |
| `activity_logs` | 1,089,628 | 1,089,878 | yes |

Last success moved from 22 Dec 15:32:20 to 24 Dec 08:58:44. Kitchen orders 473–539 are stored too, because they were read by id for the new kitchen lines that belong to them. The orders stream re-reads them later as unchanged rows; their Quinos ids are unique.

**Records collected, by source and station.** All are **historical** catch-up, sent 8–23 Dec, and every one is `observed_late`.

- **Kitchen lines (250)**, by the station named in the Quinos record:

  | Station | Lines |
  |---|---|
  | asian printer | 179 |
  | BAR PRINTER | 37 |
  | KITCHEN PRINTER | 26 |
  | PIZZA PRINTER | 3 |
  | cake printer + KITCHEN PRINTER | 2 |
  | KITCHEN PRINTER + asian printer | 2 |
  | cake printer | 1 |

  179 were sent 8–22 Dec and 71 on 23 Dec.
- **Kitchen orders (192):** Quinos ids 348–539, sent 8 Dec 11:16 to 23 Dec 11:57.
- **Sales lines (1,952) on 194 bills,** 8 Dec 10:26 to 23 Dec 13:51. 250 came from the stream and the rest from re-reading the bills of the new kitchen orders.
- **Bills (199):** 185099–186080, all closed.
- **Activity events (80),** 7 Dec 23:55 to 9 Dec 08:23: 33 guest-check prints, 15 Back Office saves, 12 voids before done, 8 Back Office logins, 5 item maintenance, 3 transfers, 3 table changes, 1 checker print.
- **Work items (252):**
  - 249 unassigned (station key 0), because no portal station maps their printers: the only station, TEST-KDS, maps 3 printers;
  - 3 on TEST-KDS in **observation** mode (`configured_at_creation`);
  - all pending; none acknowledged, started or ready; none with a routing rule.

  Observation-only behaviour held.

**Historical and late observations.** Every new order, kitchen line, sales line and activity event is late, so none has live timing. Coverage recorded the gap:

- the previous periods closed at 22 Dec 15:32 with `collector_stopped`;
- new periods are open from 24 Dec 08:58 for all six streams;
- the gap is 149,184 s.

**Configuration uncertainty.**

- **When the configuration was seen:** only on 22 Dec at 15:07 (first snapshots) and 15:32, and now on 24 Dec at 08:58.
- **What changed in between:** 5 printers (Quinos #1, #2, #5, #12, #14; #2 is now inactive) and the routing of 18 items. There are also 4 new item snapshots, and categories are recorded for the first time.
- **New sales lines, by routing basis:**

  | Basis | Lines | Meaning |
  |---|---|---|
  | `current_config` | 1,820 | sent before the first snapshot: uncertain |
  | `config_unobserved` | 101 | sent in the gap, and the item's routing changed across it |
  | `snapshot_bracketed` | 30 | sent in the gap, routing unchanged across it |
  | `snapshot_at_send` | 1 | a snapshot covered the send time |

- **New kitchen lines:** routing status `exact` for all 250 (each kitchen record names its printers). Their basis is `current_config` for 177 and `config_unobserved` for 73.
- So **every new work item is routing class "uncertain"**, which is correct: the configuration at send time was not observed.
- **When the changes were made in Back Office:** the activity stream stops at 9 Dec 08:23, so this is not known yet. 152 Back Office save and maintenance rows (9 Dec 10:46 – 23 Dec 15:09) are still unread. Until they are read, the 5 printer and 18 item changes are dated only by the snapshots.

**Matching confidence** (250 new kitchen lines: 236 linked, 14 unlinked, 0 ambiguous):

| Links (262) | High | Medium | Low |
|---|---|---|---|
| Item (236) | 202 (4 interchangeable) | 27 (3 interchangeable, 1 pass 2) | 7 (interchangeable) |
| Modifier (26) | 19 | 6 | 1 |

There are 14 new match groups: 9 matched, 4 short and 1 surplus.

The 14 unlinked lines:

- 11 are the asian-printer records of Part 2.2 (370, 401, 412, 433–436, 472, 477, 513, 516);
- 356 is asian printer, 8 Dec, on bill 185116, which also has a partial transfer recorded in this cycle;
- 551 and 552 are BAR PRINTER, 23 Dec, on bill 186076.

These matches are **provisional**. Transfers are known only up to 9 Dec, the classification of moved-out records belongs to `kitchen:check` (not run), and the sales-line backlog is still open.

**Duplicates: 0** on all ten checks:

- Quinos ids of orders, lines, sales lines, bills and activity events;
- work items per line and station;
- links per pair;
- open printer and item snapshots;
- match groups per key.

**Bills 186108, 186094 and 186101: not reached.** No portal record of any of them exists yet.

| Bill | Quinos kitchen orders | Kitchen lines | Sales lines |
|---|---|---|---|
| 186108 | 597, 600, 602 | 16 | 33 (ids from 1,408,825) |
| 186094 | 573, 578, 586, 590 | 11 | 17 (ids from 1,408,722) |
| 186101 | 584, 604 | 7 | 13 (ids from 1,408,786) |

Their kitchen orders are above the highest stored order (539), and their sales lines are above the sales watermark (1,400,548). They will arrive once the kitchen-order stream passes 604: about two more quarter-size cycles. Their sales lines arrive with them, through the bill re-read.

**Remaining catch-up backlog** (the local Quinos copy is not refreshing, so its ends are fixed):

| Stream | Rows left | Cycles at quarter size | Cycles at default size |
|---|---|---|---|
| `kitchen_orders` | 169 ids (67 already stored) | 2 | 1 |
| `kitchen_lines` | 350 | 2 | 1 |
| `sales_lines` | 8,558 (oldest unread 8 Dec 13:30) | **35** | 9 |
| `activity_logs` | 5,130 | 21 | 6 |

**Existing evidence.** Every backed-up row was compared with the current row, column by column.

- **No row is missing** in any table.
- **Unchanged rows:** every finding, observation, note, subject, incident suggestion, link, match group, bill, sales line, activity event, work item, station and station printer.
- **The only changed columns are bookkeeping:**
  - `last_seen_at` / `last_rechecked_at` on 125 orders and 125 lines (the recheck, written in bulk as in 4.1);
  - `covered_to` / `ended_reason` on the 5 coverage periods closed at the gap;
  - `observed_to` on the 5 printer and 18 item snapshots replaced by newer observations.

The populated database can still be returned to its pre-migration state from the backup (5.7, rollback). That step is destructive and needs its own approval.

---

## Part 8. Proposal: bounded batch writes for catch-up and outage recovery (not implemented)

### 8.1 Where the statements go

There are two measurements:

- the real cycle in 7.4: 5,971 app statements for about 3,300 new rows;
- one `kitchen:dry-run` cycle (in-memory SQLite, the same collector code, quarter batches), grouped by statement shape:

| Statements | Shape |
|---|---|
| 3,540 | `select * from kitchen_sales_line_snapshots where quinos_sales_line_id = ? limit 1` |
| 3,290 | `insert into kitchen_sales_line_snapshots …` (one row) |
| 311 | `insert into kitchen_bill_snapshots …` (one row) |
| 264 | `insert into kitchen_line_links …` (one row) |
| 250 + 250 | `insert into kitchen_source_lines …`; `update kitchen_source_lines set match_status = ? where id = ?` |
| 249 + 124 | `insert into kitchen_source_orders …`; `select … where quinos_kitchen_order_id = ?` (order lookups by id, one per order; the caller is to be traced) |
| 246 | `update kitchen_work_items set qty_active_seen = ?, src_quantity_seen = ?, … where id = ?` |
| 99 + 95 | `kitchen_activity_events`: lookup by log id, then insert |
| 9,182 in all | Sales lines alone are **74%** |

The 12,007 queries of the outage-recovery cycle (4.2) have the same cause: `SalesSync::saveLines()` → `SalesSnapshotRepository::upsertLine()` costs one SELECT and one INSERT or UPDATE per sales line. Kitchen orders and lines were already given a preload and bulk "seen" updates in 4.1. Sales lines, bills, links and activity events were not.

### 8.2 Design

The same pattern as 4.1, extended to inserts. Rows still arrive in Quinos id order, and nothing about *what* is written changes, only *how many statements*.

1. **Sales lines** (`SalesSync::saveLines`, `SalesSnapshotRepository`):
   1. **Remove duplicates within the call**, by Quinos line id: the last row read wins, as it does now.
   2. **Preload** the stored snapshots for the call's ids with `whereIn` in chunks of 1,000: one SELECT per 1,000 instead of one per row.
   3. **Classify** each row as new, unchanged, changed (row hash differs) or reappeared (presence was `removed`).
   4. **New rows:**
      - build the attributes exactly as today: `mapLine`, the routing closure, and `observed_late` from the same `$missed` / `$catchUp` logic, computed per row before batching;
      - apply the model casts (`forceFill()->getAttributes()`) and set the timestamps;
      - insert in chunks of 250 rows;
      - read the new ids back with one SELECT per chunk, keyed by Quinos id.

      The ids are needed for partial-transfer relations and for the matcher.
   5. **Unchanged rows:** a deferred `last_seen_at` bulk update, like `deferSeen()`.
   6. **Changed and reappeared rows:** they **stay on the existing per-row path**, because they write history rows and move or merge relations. They are rare, and they are evidence.
2. **Bills:** chunked insert for new bills (they are already preloaded). Changed bills keep the per-row path, which writes history.
3. **Kitchen orders and lines:** chunked insert for new rows. The per-order lookups are traced first and moved onto the existing preload.
4. **Match status:** group the lines by their new status and issue one `UPDATE … WHERE id IN (…)` per status and chunk.
5. **Links:** chunked insert per matched set. The stale-link cleanup is unchanged.
6. **Activity events:** preload by log id, chunked insert.
7. **Work-item "seen" quantities** (246 updates): to be investigated before deciding. These rows carry an optimistic-lock `version`, so batching must not change when the version moves. This may stay per row.

The chunk size is a new `config('kitchen.collector.write_chunk', 250)` in `config/kitchen.php`, with no `.env` key. 250 rows × about 30 columns is about 7,500 bound values: well inside MariaDB's limit of 65,535 and the bundled SQLite's 32,766.

**Estimated effect** (an estimate, to be measured): of the 9,182 profiled statements, about 8,300 would become about 50, so roughly 90% fewer. The outage-recovery cycle should fall from 12,007 to around 1,500 queries, and its 21 s should fall in proportion.

### 8.3 Safeguards

- **Transaction safety:** unchanged. The whole cycle already runs in one application-database transaction. A failure in any chunk rolls back everything, watermarks included, and the next cycle repeats from the same watermark.
- **Idempotency:** every write path preloads first, so an existing row is never inserted again. The unique indexes stay as the backstop: Quinos ids, and work item per line and station. An unexpected duplicate **fails the cycle** instead of being skipped or overwritten. No `insertOrIgnore`, no `upsert`.
- **Historical evidence:** bulk statements only insert new rows or touch `last_seen_at` on unchanged ones. Every change to stored evidence (history rows, presence, moves, merges) keeps the per-row code. `first_seen_at`, `quinos_sales_id_first_seen` and `observed_late` are still set only on insert.
- **Late records:** the late and catch-up flags are computed per row from the same inputs as today, before any batching. Coverage and timing logic are untouched.
- **Order:** inserts follow Quinos id order, so the order of auto ids, and any tie-break that relies on it, stays as today.
- **Memory:** bounded by the batch sizes, as now. Each chunk's arrays are released after it is written.

### 8.4 How it would be verified

- **Equivalence:** the same runs as Part 4 (the real 23 Dec replay, synthetic peak, outage and catch-up, default and quarter batches), compared before and after. The content of every kitchen table must be identical.
- **New tests:**
  - the same sales line twice in one batch;
  - the same line from the stream and from a bill re-read in one cycle;
  - a changed line still writes its history;
  - a removed line that reappears;
  - a partial-transfer relation on a bulk-inserted line;
  - a forced failure in the second chunk rolls back the whole cycle, watermark included, and the next cycle produces exactly the same result;
  - a statement-count regression test for the recovery cycle.
- **Measurement:** query count, time and peak memory of the outage-recovery and catch-up cycles, before and after.

No code has been changed for this proposal.

---

## Part 9. Routing diagnostics page titles

The routing diagnostics pages now pass `title` to the layout, as other portal pages do (`'title' => …`; the layout renders `<title>{title} — GFS Portal</title>`):

| Page | Title |
|---|---|
| `/kitchen/routing` | Routing diagnostics |
| `/kitchen/routing?tab=stations` | Routing diagnostics: Station text |
| `/kitchen/routing?tab=terminals` | Routing diagnostics: Terminals |
| `/kitchen/printers` | Printer inventory |
| `/kitchen/printers/{id}` | Printer #{id} · {name}, following `Stock Count #{id}` |

The two routing-rule pages were titled in Part 6.3. The regression test is `StationManagementTest::test_every_routing_diagnostics_page_has_its_own_title`; the Part 6.3 tests cover the rules pages. Only `RoutingController` and the test changed; no view or route changed.
