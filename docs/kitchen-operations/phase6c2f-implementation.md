# Phase 6C.2F: Final data integrity and configurable station routing

Status: implemented locally, uncommitted, **awaiting review**. Local development only. The new migration
`2027_01_02_000001` is **not applied** to the populated development database (section H.4). No station, printer or
rule in that database was changed, no collector or integrity-check run was made against it, Quinos was only read
(SELECT, local copy) and nothing was printed. Every new write in this phase ran on isolated SQLite copies or in the
test suite.

Business decision recorded for this phase: some menu items at Gundaling Farmstead have two appointed printers because
more than one preparation area is involved. Station routing is therefore designed for configuration, not for one
fixed layout: unlimited stations, printers shared between stations, items needing several stations, and an explicit
responsibility for each station.

## Summary

| Part | Result |
|---|---|
| 1 Work-item insertion | `insertOrIgnore` replaced by locked existence checks and plain inserts in one transaction. An unexpected conflict rolls the cycle back. Read-only audit command `kitchen:work-item-audit`. Populated database audited read-only: clean (964 work items, 948 kitchen lines, 0 gaps, 0 malformed, 0 duplicates, 0 orphans). |
| 2 Investigation accuracy | A duplicate now needs positive evidence. Zero sales lines alone, or records hours apart, are no duplicate. Conservative historical reassessment of unlogged moves. On a copy: 185729, 186135 and 183828 are no longer duplicates; 186078 lines 551/552 become *possible move* candidates (never confirmed automatically); the five unresolved Asian records stay open. |
| 3 Integrity-check writes | The 2 work-item updates and 1 event of the 6C.2E check are explained. A new test shows that a check never advances or rewinds preparation or service progress. 44 findings and 4 auto-clearances broken down. |
| 4 / A–D Configurable routing | One routing engine extended. A printer can serve several stations, several printers can make one work item, and an item can need several stations. Responsibilities are *preparation*, *information only*, *excluded* or *unresolved*. Rules can add a station, replace the mapping or exclude, and match by printer, category, item and order type with a deterministic priority. Conflicts are never resolved silently. |
| 4G / 5 Gundaling proposal | Decision table of 114 items on two or more printers, and the Gelato Bar classification on BILL PRINTER. Proposals only; nothing applied. |
| 6 Reconciliation of 23 Dec | 421 physical kitchen lines = 373 items + 48 modifier/instruction lines; 371 unique customer items; 432 station assignments under the proposal. No inflation. |
| E / F Interface, preview and audit | Routing matrix (items × stations) with search, filters, bulk drafting and a mobile card view. Preview shows the impact. Apply needs a reason and an effective time, is prospective only and audited. |
| 7 Real-data visual acceptance | Section 7. |
| 8 Verification | Section 8. |

## Part 1. Work-item insertion

### 1.1 What changed

`WorkItemBuilder::sync()` used `insertOrIgnore`. On MariaDB that silently skips a row that hits *any* unique key, and
it also turns some invalid values into warnings. A skipped row would have looked like success.

The builder now does this:

1. It runs in one transaction that holds the builder's lock row (`kitchen_collector_locks`, stream `work_items`), so
   two builders never interleave.
2. It loads the existing `(source_line_id, station_key)` pairs for the lines it is about to place, with a locking read
   in chunks of 500.
3. A placement that already exists is left alone. Its progress, acknowledgements and decisions are never touched.
4. Every new row is validated by `WorkItemIntegrity::row()` (allowed assignment and timing values, string lengths,
   required columns). An invalid row throws `WorkItemIntegrityException`.
5. New rows are written with plain `INSERT` in chunks of 200.
6. If an insert still hits the unique key, which means something else wrote between the check and the insert, the
   exception rolls back the whole cycle and the cursor does not move. The next cycle starts from the same place.

The unique key `(source_line_id, station_key)` is kept. It is the last guarantee; the explicit check makes the normal
path never depend on it.

### 1.2 Audit

`php artisan kitchen:work-item-audit [--json] [--limit=200]` is read-only and reports:

- kitchen lines without work items;
- lines still waiting for the builder;
- malformed rows (the same rules as 1.1);
- duplicates and orphans;
- rows whose station no longer exists;
- counts by assignment, status, workflow mode and coordination role.

It never repairs. The populated database was audited read-only on 24 Dec: **clean**. It holds 964 work items for 948
kitchen lines, with the builder cursor at 948 and 0 gaps, 0 malformed rows, 0 duplicates and 0 orphans.

### 1.3 Tests

`WorkItemInsertionTest` has 9 tests:

- idempotent re-runs;
- preserved progress;
- existence checks in chunks;
- an invalid row rolls back;
- a conflicting concurrent insert rolls back and the next cycle completes;
- a locked builder waits;
- the audit's findings;
- the audit never writes;
- the audit is clean on a consistent database.

## Part 2. Investigation accuracy

### 2.1 Duplicate classification

`TXN_DUPLICATE` was raised for bill 185729 because its kitchen records had no matching sales lines. Zero sales lines
can mean a void, a transfer, a merge or a Quinos clean-up. It is not evidence of a duplicate send.

`IntegrityChecker::duplicateEvidence()` now requires positive evidence: two kitchen records of the same item on the
same bill, sent within `kitchen.integrity.duplicate_window_seconds` (300 s) of each other, with more sent than sold.
Records hours apart are separate rounds. `surplusExplanation()` first looks for a void, a transfer log or a
moved-out sales line. When one exists, the surplus is explained and no duplicate is raised. An open duplicate that
later gets an explanation is auto-cleared with the reason.

### 2.2 Historical reassessment

For lines in the window read past by every stream and older than `kitchen.integrity.cleanup_days` (7; 0 turns
reassessment off), a kitchen line with no remaining sales line is matched against the same item that appeared on
another bill at the same table after a gap. This covers moves Quinos did not log, merges and table changes. The
result is `TXN_UNLOGGED_MOVE_CANDIDATE` with a `HISTORICAL_ASSESSMENT` finding that names the other bill and any
competing candidate lines. It is a *candidate*. Nothing is confirmed automatically, and a supervisor decides.

Terminal clocks, missing configuration and incomplete collection are reported as context and lower the confidence.
They never become a conclusion.

### 2.3 Result on a copy of the populated database (now = 24 Dec 12:24)

| Bill | Before | After |
|---|---|---|
| 185729 | TXN_DUPLICATE #47 | auto-cleared: "Reassessed (a duplicate needs positive evidence)" |
| 186135 | TXN_DUPLICATE #51 | auto-cleared: transfer log 1094990 at 18:02:27 explains the surplus |
| 183828 | TXN_DUPLICATE #1 | auto-cleared, same reason |
| 186078 | kitchen lines 551 (Iced Cinnamon Coffee) and 552 (Hot Cinnamon Coffee) not assessed | #85, #86 TXN_UNLOGGED_MOVE_CANDIDATE, other bill 186076, no competing lines |
| 186076 | TXN_KITCHEN_LINE_UNLINKED #62, #63 | auto-cleared: "now reported as a possible move" (the same lines, seen from the other bill) |
| Asian records | #52, #58–#61 unresolved | unchanged, still open |

The copy read nothing but its own SQLite file. The populated database still shows the 6C.2E findings, because no
check may run there. The next approved check will produce the same result.

### 2.4 Tests

`InvestigationAccuracyTest` has 11 tests:

- zero sales lines are no duplicate;
- records hours apart are no duplicate;
- a void explains a surplus;
- a transfer explains a surplus;
- a twin within the window is a duplicate with evidence;
- a duplicate is auto-cleared when an explanation appears;
- a historical move candidate;
- no reassessment before the streams are past the line;
- no reassessment with `cleanup_days` 0;
- competing lines are named;
- repeated checks keep one finding.

## Part 3. What the 6C.2E integrity check wrote

### 3.1 The two work-item updates and one event

| Work item | Kitchen line | What changed | Why |
|---|---|---|---|
| #401 Take Away Food, bill 185403, asian printer, unassigned | 401 | `src_quantity_seen` null → 1 | Baseline only: no version change, no event. The sales link (line 1402801 on bill 185417, pass 2) was created at 12:15:29, after the work item's first baseline at 08:58:44. The reconciler recorded the quantity it now sees. |
| #950 Gundaling Hot Dog, bill 186135, KITCHEN PRINTER, unassigned | 934 | version 1 → 2, `qty_active_seen` 1 → 0, `cancel_notice` automatic, `cancel_notice_qty` 0; event #10 `source_cancelled`, pending → pending, stage before_ack, evidence bill_void, reason "Sold out item" | Linked at 12:15:29 to sales line 1409078 on bill 186136, which is voided. The collector runs the reconciler only when a cycle changed bills or lines (or every 20th cycle), so the check's `AcknowledgementChecker`, which runs it every time, compared first. |

The reconciler writes only:

- the quantity baseline;
- the cancel-notice columns;
- `needs_review` / `review_reason`;
- `source_note`.

It never writes status, quantities or progress. The rest of the check path makes no other work-item writes:

- the integrity and configuration checkers write exceptions only;
- `WorkflowChecker` raises alerts only;
- `RecoveryService::expireHandoffs` touches recovery attempts only;
- `CoordinationChecker` and `ServiceChecker` raise exceptions only.

New test `PreparationWorkflowTest::test_the_full_check_command_never_advances_or_rewinds_preparation_or_service_progress`:

1. Prepares work in progress with a void that needs a notice.
2. Snapshots every progress column and the service lines.
3. Runs `kitchen:check` twice.
4. Asserts nothing changed, and that every system event keeps from status = to status.

### 3.2 The 44 findings and 4 auto-clearances

| Group | Findings | Nature |
|---|---|---|
| Configuration | CFG_MODIFIER_OWN_ROUTING ×5 (info); ROUTING_KDS_INACTIVE (BILL PRINTER, info); ROUTING_NAME_SUBSTRING (BILL PRINTER inside BILL PRINTER 2, warning); ROUTING_UNMAPPED_PRINTER ×4 (BILL, BAR, PIZZA, cake; review) | Current state; resolved by the station decisions in Part 4 |
| Coverage | COL_COVERAGE_GAP (24 Dec 08:58–12:11, 3.2 h, warning) | Historical: the catch-up window |
| Routing | ROUTING_CAUSE ×4 (printers 14, 2, 5, 12; review) | Operational grouping of the unmapped printers |
| Transactions | TXN_DUPLICATE ×2 (#47, #51) | False positives; cleared by 2.1 |
| | TXN_KITCHEN_LINE_MOVED_OUT ×6 (info) | Historical moves, explained |
| | TXN_KITCHEN_LINE_UNLINKED ×8 (warning) | #52, #58–#61 are the five preserved Asian records; #62/#63 are 186076 (now move candidates) |
| | TXN_PROBABLE_NOT_OBSERVED ×9 (warning) | 186094 (2 cake desserts), 186108 (7 lines); actionable |
| | TXN_VOID_AFTER_SEND ×4 (info) | 185118, 185606, 185658, 186136; informational |

Auto-cleared, each with its reason:

- #14 COL_COLLECTOR_STALE: the collector caught up.
- #32 CFG_SLOTS_FULL and #35 CFG_SNAPSHOT_STALE: the snapshots were refreshed.
- #36 CFG_NO_KDS_PRINTER: the acceptance test station.

False positives: #47 and #51 (duplicates) and #62/#63 (lines that are really one move). The full list is in the
scratch output `p6c2f/r/findings44.txt`.

## Part 4 and Parts A–D. Configurable station routing

### 4.1 Model

```
 Quinos (read only)                       Application database
 ───────────────────                      ──────────────────────────────────────────────────────────────
 tbl_printers ──snapshot──► kitchen_printer_snapshots
 tbl_items (printer1..6) ─► kitchen_item_routing_snapshots ◄── category / item ──┐
 tbl_kitchen_orders/lines ► kitchen_source_orders / kitchen_source_lines         │
                                   │ (printer_name_raw: where Quinos sent it)    │
                                   ▼                                             │
 kitchen_stations ◄──── kitchen_station_printers ────► Quinos printer id          │
   (any number;       (many-to-many: no unique key;                               │
    status, kind)      role prepare | information | paper_expectation | expo | ignore;
                       valid_from / valid_to)                                     │
        ▲                                                                         │
        │              kitchen_routing_rules ─────────────────────────────────────┘
        │              (scope item | category; printer or any; order type or any;
        │               action station | add | exclude | follow_parent | instruction;
        │               station_id; responsibility preparation | information;
        │               draft → applied → ended; valid_from / valid_to; events)
        │
 kitchen_work_items  (one per kitchen line × station; unique (source_line_id, station_key);
   station_key 0 = unassigned / ignored; printer_ids = every printer that led to this station;
   routing_rule_id; workflow_mode / basis; coord_role / basis)
```

Nothing new is stored in Quinos, and the original Quinos routing (`printer_name_raw`, the snapshots) is kept as it
was received. A rule says where the portal expects work. It never claims that a ticket was printed or shown.

### 4.2 Responsibilities

| Responsibility | Where it comes from | Effect |
|---|---|---|
| Preparation required | printer role `prepare`, or a `station` / `add` rule (responsibility empty or preparation) | A work item in the station's mode. It counts in Expo readiness and records its own acknowledgement and preparation. |
| Information only | printer role `information`, or a `station` / `add` rule with responsibility information | A work item in Observation mode, basis `information_only`, coordination role observer. Visible on the station view with "For information: prepared at another station". It cannot be acknowledged or changed, raises no overdue alert, never blocks Expo, and is not counted as preparation in analytics or investigation. |
| Excluded | an `exclude` rule | An `ignored` work item that records the rule. No task; the evidence is kept. |
| Unresolved | no station, or conflicting rules | An unassigned work item (`routing_status` such as `rule_conflict`). Supervisor review; never ready, never guessed. |

When one station receives a line by several routes, for example two printers or a printer and a rule, **preparation
wins** and the station still gets **one** work item, whose `printer_ids` lists every printer. No double counting.

Information-only needs no work-item migration: it uses the existing workflow and coordination columns. That keeps
the largest table unaltered.

### 4.3 Rule resolution

For each kitchen line and each printer Quinos sent it to:

```
 1. Rules that match the line ── item rule for this printer + order type   rank 0
                                  item rule for this printer, any type      rank 1
                                  item rule, any printer + order type       rank 2
                                  item rule, any printer, any type          rank 3
                                  category rule (same order)                rank 4–7
 2. Keep every rule at the best rank (RoutingRules::matchAll, deterministic order by id).
 3. Conflict?  exclude + anything, or follow_parent / instruction mixed with station / add
               → unresolved (rule_conflict); the preview lists it and apply refuses it.
 4. exclude            → ignored (excluded), evidence kept
    follow_parent      → the parent line's stations, with their responsibilities
    instruction        → the parent's stations, as an instruction
    station            → these stations replace the printer's mapping
    add                → the printer's mapping stays and these stations are added
 5. No rule            → the printer's station mapping (kitchen_station_printers, roles prepare / information)
 6. Nothing            → legacy printer (history kept) or unresolved
 7. Merge all printers per station: one work item, preparation over information.
```

Several `station` or `add` rules at the same rank are allowed, and each adds a station. The same action and station
twice is refused, and so is any other combination ("cannot be combined"). An order-type rule matches only when the
kitchen order's `type` is recorded and equal (trimmed, case-insensitive). A line whose order type is unknown is
never matched by one. Rules only act on printers Quinos actually used for the line: a rule never invents a send.

Placement and every preview share one function, `WorkItemBuilder::decidePrinter()`. There is no second routing
engine.

### 4.4 Coordination, quantities, cancellations

- Each station has its own work item, acknowledgement and progress. Expo readiness waits only for
  preparation-required stations (`Coordination` lists information items as excluded, reason "information").
- Shared work and components: two stations preparing the same kitchen line (for example a dessert both cake and
  kitchen print) are two preparation work items for one customer item. Analytics counts the customer item once.
  Quantities per station come from the kitchen line. The portal does not assume that components have identical
  quantities beyond what Quinos sent.
- Partial quantities, voids, transfers and corrections reach each station's work item through the existing
  reconciler and notices, unchanged.
- Legacy printers (asian #17, Western #16): their history is kept. New records sent to a legacy printer after its
  classification time raise `ROUTING_LEGACY_PRINTER_ACTIVITY` (review), one per printer and send date, unless that
  printer has a station in force again.

### 4.5 Tests

`RoutingResponsibilityTest` has 16 tests:

- one printer serves several stations;
- several printers make one work item;
- preparation wins;
- add rules at the same priority;
- a station rule plus an add rule;
- an item rule beats a category rule;
- an exclude and station conflict is refused, listed and placed unresolved;
- order-type rules;
- rules act only on actual printers;
- information never blocks Expo and counts once;
- the preview impact;
- apply is prospective, with a reason and effective time;
- deterministic matching;
- the routing matrix content and filters;
- matrix permissions and all-or-nothing bulk drafts;
- behaviour without the migration.

`CollectorReliabilityTest` adds the legacy-printer activity test.

## Part E and Part F. Interface, preview and audit

- **Station management** (existing): stations, printer assignment with roles (now including *Information only*),
  workflow settings per station, staff, history and diagnostics.
- **Routing rules** (extended): actions *Route to station*, *Also route to station*, *Exclude*, *Follow parent*,
  *Instruction*. Each rule takes an optional responsibility, printer and order type. Responsibility and order type
  are disabled with a note until the migration is applied.
- **Routing matrix** (new, `/kitchen/routing-matrix`):
  - one row per item and one column per station (active and draft, plus any inactive station a rule names);
  - each cell shows *prepares*, *information* or *excluded*, and whether it comes from a printer or a rule.
  - Search and filters cover category/department, printer, station and flags: on several stations, on several
    printers, unassigned, conflict, legacy printer, excluded, information, no Kitchen Display printer. A mode switch
    shows applied or proposed rules, and modifiers can be included.
  - Bulk selection (up to 200 items) drafts one rule per item in one transaction, all or nothing, then opens the
    preview.
  - Below the md breakpoint each item becomes a card.
- **Preview**, before anything is applied:
  - affected items;
  - current and proposed routing for each item;
  - responsibilities added and removed;
  - changes to the set of stations Expo waits for;
  - conflicts and unassigned/excluded counts before → after;
  - open exceptions on the affected kitchen lines.

  A conflict hides the apply form.
- **Apply** needs confirmation, a reason (at least 5 characters) and an optional effective time. A time in the past
  is refused: rules are prospective. Rules in force at apply time are ended at the same moment. The audit event
  records the reason, impact, valid from and applied at. Existing work items are never remapped; history keeps the
  routing in force when it was created.

## Part 4G. Items on two or more printers (decision table; not applied)

From the local Quinos copy (`kitchen_item_routing_snapshots`, current rows), with paper printers 1–6 and Kitchen
Display printers 1–4:

- 114 items have two or more printers: 99 on two or more Kitchen Display printers, 74 that would reach two or more
  of the proposed stations.
- The confidence of each suggestion:

  | Confidence | Items | Meaning |
  |---|---|---|
  | configuration | 40 | Only one station is proposed once legacy printers are set aside (for example KITCHEN + asian → MAIN) |
  | rule | 10 | Modifiers: follow the parent |
  | category pattern (weak) | 13 | The category's other items suggest a station |
  | none | 51 | No evidence of who prepares: a business decision |

| Group | Items | Quinos printers | Suggestion | Confidence |
|---|---|---|---|---|
| Pastry (whole and sliced cakes, desserts) | 49 | cake + KITCHEN | none: who prepares, who is informed? | none |
| Additional: extras on main dishes | 38 | KITCHEN + asian (23), KITCHEN + Western (14), KITCHEN + asian + Western (1) | MAIN prepares (asian and Western are legacy) | configuration |
| Additional: Extra Cheese Moza | 1 | PIZZA + Western | PIZZA prepares (Western is legacy) | configuration |
| Pizza extras (modifiers) | 10 | PIZZA + KITCHEN | follow the parent pizza | rule |
| Take Away Pizza (packaging) | 1 | PIZZA + KITCHEN | MAIN prepares, PIZZA informed ("Additional": 17 of 31 single-printer items are MAIN) | category pattern (weak) |
| Buffet packages | 11 | KITCHEN + BAR (9), KITCHEN + BILL (2: Nusantara B, Oriental B) | MAIN prepares; BAR or GELATO informed (21 of 25 single-printer packages are MAIN) | category pattern (weak) |
| Buffet package Cipera Ayam Jagung Muda | 1 | KITCHEN + asian | MAIN prepares | configuration |
| Gulai Labu Kuta - Kuta (Taste of Karo) | 1 | KITCHEN + BAR | MAIN prepares, BAR informed (17 of 17 single-printer items are MAIN) | category pattern (weak) |
| Take Away Food Pizza, ~ Ramadan Promo ~ (category MODIFIER) | 2 | PIZZA + KITCHEN; KITCHEN + BAR | none | none |

The full table lists, for each item, its name, category, Quinos printers, observed routing, suggested responsible
station, suggested information stations, reason and confidence. It is in the scratch output
`p6c2f/r/analysis/analysis.json` (`decision_table`). Nothing in it is applied, and dual printing is never taken to
mean that both stations prepare.

## Part 5. Gelato Bar on BILL PRINTER (classification preview; not applied)

BILL PRINTER (#2) stays the Gelato source. The classification is by category and item id from the snapshots,
with no hardcoded names:

| Category | Items | Proposed treatment |
|---|---|---|
| Gelato | 7 active portions (+5 inactive) | GELATO prepares |
| Gelato modifiers | 26 (flavours, toppings T.*, T.Skip, sauces S. / SP.) | follow the parent (flavours, sauces); T.Skip is an instruction |
| Merchandise | 15 items + 25 size modifiers | exclude (evidence kept) |
| Snack | 3 | decision needed (retail?) |
| Frozen Food | 5 | decision needed (retail?) |
| Buffee Package B | 2 | decision needed |
| MODIFIER | Take Away Gelato Cup (inactive) | follow the parent |

FRESH STORE (category 28) has no printer.

On 23 Dec, BILL PRINTER received:

- 38 portions (21 Single, 17 flavours);
- 38 T.Skip instructions, each with its parent line;
- 8 flavour or sauce modifiers with their parents;
- 2 merchandise lines, excluded under the proposal.

Modifier relationships come from `quinos_parent_line_id` and are preserved: follow-parent and instruction lines go
wherever their parent goes. The preview only has item rules for modifiers seen in the data. The other 22 Gelato
modifiers would be selected in the routing matrix (printer = BILL PRINTER, include modifiers) and drafted as
*Follow parent* in one bulk action.

## Part 6. Reconciliation of 23 Dec (421 kitchen lines)

Under the five-station proposal, with every printer route preparing:

| Measure | Count |
|---|---|
| Physical kitchen lines | 421 |
| Top-level lines / child lines (modifiers, instructions) | 373 / 48 |
| Unique customer items (top-level lines with preparation) | 371 (373 − 2 merchandise) |
| Station assignments | 432 = 384 preparation + 10 modifier + 38 instruction |
| Lines prepared at two stations (shared work) | 13 (12 desserts on cake + KITCHEN; 1 Take Away Food Pizza on PIZZA + KITCHEN) |
| Excluded | 2 (merchandise) |
| Legacy without work / unassigned / conflict | 0 / 0 / 0 |

| Station | Preparation | Modifier | Instruction |
|---|---|---|---|
| BAR | 147 | | |
| CAKE | 13 | | |
| GELATO | 38 | 8 | 38 |
| MAIN | 156 | 2 | |
| PIZZA | 30 | | |

Station assignments (432) are higher than customer items (371) because of shared work and child lines. Analytics and
investigation count customer items once: no inflation.

**Illustration (a business choice, not a recommendation):** "Pastry: CAKE prepares, MAIN is informed".

- Preparation tasks fall to 372, information routes become 13, station assignments become 433, and the only
  remaining shared-preparation line is the Take Away Food Pizza.
- The 13 information routes are 12 dual-printed desserts plus Fruit Pie Sliced, which printed only on the cake
  printer. A *category* `add` rule adds MAIN to every item of the category, including items Quinos sends to one
  printer only.
- Responsibilities that differ between items of one category should therefore be drafted as **item rules** from
  the routing matrix (filter: printer = cake printer, on several printers), not as one category rule.

## Part H. Architecture

### H.1 What was reused

- `kitchen_station_printers` already had no unique key, so a printer can be assigned to several stations and a
  station can have several printers.
- `kitchen_work_items` already has one row per kitchen line and station, `printer_ids`, `routing_rule_id` and the
  workflow and coordination columns that express information-only.
- The rule lifecycle (draft → applied → ended, hash-confirmed preview, events) is unchanged; only its matching and
  actions were extended.

### H.2 Changes

| Area | Change |
|---|---|
| `WorkItemBuilder` | Existence checks and plain inserts (Part 1); `decidePrinter()` shared by placement and previews; several stations per printer; responsibility per placement; conflicts → unresolved; order types loaded only when an order-type rule exists. |
| `RoutingRules` | `matchAll()` (every rule at the best rank), `conflict()`, order-type matching, `responsibilityReady()`. |
| `RoutingRule` | action `add`; responsibility; order type; labels. |
| `StationPrinter` | role `information`. |
| `RoutingRuleService` | responsibility / order-type validation; several station rules at one rank; impact and conflicts in the preview; reason and effective time on apply. |
| `RoutingMatrix` + view | New. |
| `MonitorFeed`, board, `Coordination`, `RecoveryEvidence`, `StationService` | Information-only display, Expo exclusion, recovery and warnings. |
| `IntegrityChecker`, `ExceptionCatalogue` | Part 2 and `ROUTING_LEGACY_PRINTER_ACTIVITY`. |
| `config/kitchen.php` | `integrity.duplicate_window_seconds` 300, `integrity.cleanup_days` 7. |

### H.3 Migration `2027_01_02_000001_add_kitchen_routing_responsibility` (for approval)

The migration adds two nullable columns to `kitchen_routing_rules`, a table of a few dozen rows. No existing row,
column or index changes.

SQL on MySQL / MariaDB, generated from the migration's schema blueprint by the MySQL grammar without opening a
connection:

```sql
-- up
alter table `kitchen_routing_rules` add `responsibility` varchar(12) null;
alter table `kitchen_routing_rules` add `order_type` varchar(40) null;
-- down (refused once a rule with an order type or the information responsibility was applied)
alter table `kitchen_routing_rules` drop `responsibility`, drop `order_type`;
```

On a copy of the populated database: 8–9 ms; the 964 work items were unchanged.

### H.4 Backward compatibility

- Without the migration, everything works as before. Rules mean preparation; the information printer role works
  (it needs no column). Information and order-type rules are refused with "needs the routing responsibility
  migration (2027_01_02_000001)", and the form fields are disabled.
- Rules written before the migration keep their meaning: responsibility empty = preparation, order type empty =
  any.
- `KitchenSchema` caches the column check per process. After the migration is applied, restart the
  `php artisan serve` process and any collector or scheduler process.
- The migration has **not** been applied to the populated development database. Applying it is a separate, approved
  step: `php artisan migrate --path=database/migrations/kitchen/2027_01_02_000001_add_kitchen_routing_responsibility.php`.

### H.5 Performance

- Rule matching is in memory over the rules loaded once per cycle.
- Order types are loaded only when an order-type rule is in force (one query per cycle, keyed by kitchen order).
- The routing matrix pages 50 items, and each row uses the in-memory snapshots and rules.

Measured figures are in section 8.

### H.6 Historical protection

- Rules and printer assignments are prospective. A past effective time is refused, and work items keep the routing
  in force when they were created.
- Moving an item to another station never moves its existing work.
- Legacy printers keep their history. New activity on one is reported, never silently mapped.
- Quinos routing evidence (`printer_name_raw`, the snapshots) is never rewritten.

## 7. Real-data visual acceptance

### 7.1 How

- **Data.** Pages were rendered in-process from an isolated SQLite copy of the populated database after the 6C.2F
  reassessment (Part 2.3), with time frozen at 24 Dec 12:24. Every other connection pointed at a blocked empty file;
  no Quinos or MariaDB statement was made, and every page returned 200.
- **Masking, on the copy only.** Staff names became "Staff n", "sent by" became "Operator", customer names were
  removed, and " by <name>" in transfer remarks and activity text became " by [staff]". The rendered HTML was
  scanned afterwards and no name remained.
- **Reviewer account.** One account with the Kitchen permissions was created in the copy. No permission was granted
  in the populated database.
- **Shooting.** Headless Edge with reduced motion and the production build (`npm run build`; the dev server's
  `public/hot` was left in place and ignored for the render). The 390 px views render inside an iframe.
- **Coverage.** Each page at 1440, 2560, tablet 820 and 390 px, light and dark. Long pages are capped at 4,000 px, so
  the bill pages were also shot by section (kitchen records, routing, findings, movements).
- **Five-station preview.** A second copy with the migration applied, the five proposed stations in force from the
  frozen time in Observation Only, asian and Western classified legacy, and the base Gelato rules. The previous test
  station was set inactive in that copy.

Screenshots (git-ignored) are in `storage/app/kitchen-acceptance/phase6c2f/`:

| Folder | Count | Contents |
|---|---|---|
| `current/` | 120 | Overview, Exception Centre, bills 186108, 186094, 186101, 186078 and 185729, exception KEX-000085, Stations, Printer inventory, Printer #2, Routing diagnostics, Routing matrix, Analytics (23 Dec), System Health |
| `sections/` | 44 | The five bills by section, at 1440 light and dark and at 390 |
| `five-station-preview/` | 69 | Stations, routing matrix (several stations; BILL PRINTER), routing rules, printers and overview with the proposal in Observation Only, plus the pages fixed in 7.3 |

The full-page 186078 and matrix shots in `current/` were taken before the fixes in 7.3. Their replacements are in
`five-station-preview/` (`p7-matrix-*`, `p7-stations-*`, `sec-186078-*-v2`).

### 7.2 Can a manager investigate a missing paper ticket without the database?

**Yes, for the cases tested.** For bill 186108 (seven lines without a kitchen record):

- The Exception Centre lists each line as "Probable missing kitchen record", with its printer and POS terminal.
- The bill page's *Kitchen records* section shows every record Quinos wrote: printer, "sent by", time, routing and
  match, and its monitor state. It states that a kitchen record is not proof of a printed ticket.
- *Findings* explains each missing line in words: which printer, why it was expected (kitchen records for that
  printer exist during the outage), and the evidence class. *Movements*, *Print activity* and *Exceptions* complete
  the picture.

Bill 186094 shows the two cake desserts the same way. Bill 185729 shows its two Take Away Food records as unlinked,
with the duplicate auto-cleared and its reason kept. Bill 186101 shows its pizzas linked at pass 2, medium
confidence.

The portal never claims that paper was or was not printed. It shows the Quinos records and the expected routing; the
ticket itself is confirmed by staff (incident report).

### 7.3 Problems found and fixed during the review

| Problem | Fix |
|---|---|
| Bill 186078: the findings said "probable missing kitchen record" for the two Cinnamon Coffee lines while the Exceptions section said "possible move from bill 186076". Two stories for one line. | The bill page now reads the integrity check's active move candidate: "no kitchen record is linked. Kitchen line 551 on bill 186076 may be this line, moved without a transfer record (KEX-000085, Open, for a supervisor to decide)…". Covered by `InvestigationAccuracyTest`. |
| Routing matrix and routing rules pages showed "Dashboard" in the header, and the sidebar did not highlight Printers & Routing. | Header titles and the navigation's related routes added (Routing Rules, Apply Routing Rules, Routing Matrix). |
| Matrix bulk form: Responsibility looked enabled without the migration. | Disabled style and the same note as the rules page. |

### 7.4 Observations (not changed)

- The Overview's "Kitchen lines monitored 1 % of the last 24 h" follows from the catch-up: rows read late do not
  count as live coverage. That is correct, but it looks alarming on the first day after a catch-up.
- Overview "Open exceptions 67" against Exception Centre "Active 48": the centre hides exceptions grouped under a
  burst or cause unless asked. This is existing behaviour.
- Trailing spaces in Quinos printer names are shown as "·" (for example "cake printer·"), on purpose.
- The five-station matrix on BILL PRINTER shows the open retail question: Frozen Food and Snack items would be
  *prepared* at Gelato Bar unless excluded (decision 5).

## 8. Verification

| Check | Before (6C.2D/6C.2E) | After (6C.2F) |
|---|---|---|
| Full suite | 973 (972 passed, 1 optional skip), 12,363 assertions | **1011 (1010 passed, 1 optional skip), 12,727 assertions**, 5 min 22 s. The first run, before the step changes, failed 5 tests: four rollback tests step back by count and now meet the new migration first, and the migration count was 18. Steps were raised by one, with a note, and the count set to 19, as in 6C.2C. |
| Operational simulator `kitchen:simulate verify` | 169 checks, 0 failed | **169 checks, 0 failed**, 35 s |
| Analytics profile `kitchen:simulate analytics` | 57 checks, 0 failed | **57 checks, 0 failed** |
| 23 Dec replay (real collector, matcher and check; legacy classification; full workflow) | 1,693 events, 2,461 cycles, 0 failures | **1,693 events, 2,461 cycles, 0 failures**. Work items, work-item events and links identical row by row (434 / 11 / 549). Exceptions identical by code, status and bill, plus one new `ROUTING_LEGACY_PRINTER_ACTIVITY`: 16 records sent to the legacy asian printer on 23 Dec (Quinos still routes those items to KITCHEN and asian). Cycle p50 / p95 / max 46 / 157 / 398 ms (44 / 151 / 380); check p50 1.65 s (1.30 s); peak 88 MB (86); wall 1,004 s (809). The test suite ran for part of the replay, which explains some of the slower timings. |
| Isolated catch-up (same seed, quarter batches, 2 empty cycles, frozen start 24 Dec 12:11:59) | 33 cycles, 5,322 statements, 13.4 s, 504 Quinos, 43.2 MB | **33 cycles, 5,359 statements, 13.9 s, 504 Quinos, 43.4 MB**. Equal row by row to the 6C.2E isolated run in all 42 tables, except the real Quinos clock offset in run rows and one new, empty `kitchen_collector_state` row `work_items` (the builder's lock row, Part 1). The 37 extra statements are the builder's locking existence checks. |
| Work-item audit | populated database (read-only): clean, 964 / 948 | Clean on three copies (catch-up, recheck, replay), 0 writes, no other connection |
| Integrity recheck on a copy | — | Part 2.3 |
| Asset build `npm run build` | — | Passed (Vite 7.3.1) |
| Migration on a copy | — | 8–9 ms; work items unchanged; SQL preview in H.3 |

Not run in this phase:

- **The two-process concurrency test of the builder lock (SQLite, then MariaDB).** It is covered by single-process
  tests that simulate the conflicting insert and the held lock. The MariaDB round stays pending, as before.
- **Anything against the populated database** apart from the read-only audit in Part 1.2: no collection, no check,
  no migration.

When the next collection cycle runs on the populated database, the builder creates its lock row (`work_items`) in
`kitchen_collector_state`. This is the only new row the code itself adds there.

## 9. Business decisions still open

1. **Apply the migration** `2027_01_02_000001` to the populated development database (H.3).
2. **The five stations**: names, codes and the printer for each (MAIN 1, PIZZA 12, BAR 5, CAKE 14, GELATO 2), all
   starting in Observation Only. Asian #17 and Western #16 classified as legacy.
3. **Pastry (49 items, cake + KITCHEN)**: who prepares, and who is only informed?
4. **Buffet packages (11) and Gulai Labu Kuta**: MAIN prepares with BAR / GELATO informed, or do both prepare a
   component? Also Take Away Pizza, Take Away Food Pizza and ~ Ramadan Promo ~.
5. **BILL PRINTER retail**: Snack, Frozen Food and Buffee Package B: prepared at Gelato Bar, or excluded as retail?
6. **Merchandise** excluded (proposed).
7. **The 22 remaining Gelato modifiers**: follow the parent (proposed, one bulk draft).
8. **Supervisor review** of 186078 (move candidates #85/#86) and of the five Asian records once the next approved
   check has run.
9. **The next integrity check** on the populated database, which needs approval (2.3).

## Files

New:

- `app/Services/Kitchen/Monitor/WorkItemIntegrity.php`
- `app/Services/Kitchen/Monitor/WorkItemIntegrityException.php`
- `app/Console/Commands/KitchenWorkItemAudit.php`
- `app/Services/Kitchen/Routing/RoutingMatrix.php`
- `resources/views/kitchen/routing-rules/matrix.blade.php`
- `database/migrations/kitchen/2027_01_02_000001_add_kitchen_routing_responsibility.php`
- Tests: `tests/Feature/Kitchen/WorkItemInsertionTest.php`, `InvestigationAccuracyTest.php`, `RoutingResponsibilityTest.php`

Changed:

- `WorkItemBuilder`, `RoutingRules`, `RoutingRule`, `StationPrinter`, `WorkItem`, `RoutingRuleService`,
  `RoutingRuleController`
- `IntegrityChecker`, `ExceptionCatalogue`, `MonitorFeed`, `Coordination`, `RecoveryEvidence`, `StationService`
- `config/kitchen.php`, `routes/web.php`
- Views: `routing-rules/index`, `routing-rules/preview`, `routing/_nav`, `monitor/_board`
- Tests: `PreparationWorkflowTest`, `CollectorReliabilityTest`, `RoutingRulesTest`
