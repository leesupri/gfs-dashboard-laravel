# Order integrity

Status: **Phase 0, design, with a local trial of the matcher.** Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

There are two independent checks. Neither one blocks the POS, changes Quinos or prints anything. Each produces **exceptions for review** in the Exception Management Centre (`kitchen_exceptions`; see [exception-management.md](exception-management.md), section 7, and [database-design.md](database-design.md), section 2.4). The same issue updates one exception, identified by its fingerprint and counted as a repeated observation, instead of creating duplicates. Exceptions explained by a known configuration problem are grouped under it.

**Wording rule.** Exceptions say "expected kitchen record **not observed**". They never say "unsent order". Lines that exist only on a POS terminal (unsaved, or removed before saving, `tbl_void_orders`) are not in the database. The portal cannot see them and never reports them as missing.

---

## 1. Inputs

| Input | Source |
|---|---|
| Item routing over time | `kitchen_item_routing_snapshots` (from the first collector run onward) |
| Printer flags over time | `kitchen_printer_snapshots` |
| Station mapping and expectations | `kitchen_station_printers` |
| Intentional exclusions | `kitchen_no_preparation_rules` |
| Saved sales lines | `kitchen_sales_line_snapshots` and their history |
| Kitchen records | `kitchen_source_orders` and `kitchen_source_lines`, including rows Quinos later removed |
| Context | `kitchen_activity_events` (transfers, table changes, reprints, void before done) |

---

## 2. Configuration integrity

The question: *which active items are expected at a preparation station, but cannot produce a valid kitchen record?*

### 2.1 Expectation

An item is **expected at station S** when any of these holds:

- Its item Printer 1–6 contains a **paper** printer that the supervisor has mapped to S with role `paper_expectation`. For example, `KITCHEN PRINTER` is expected at Kitchen and `PIZZA PRINTER` at Pizza. This is portal configuration; Quinos is not changed.
- Its category is mapped to S (optional, for items with no printer).

### 2.2 Exclusions (intentionally not prepared)

Items matching an active `kitchen_no_preparation_rules` row are skipped. Rules can match by item id, by category, or by description prefix. Suggested starting rules, for the supervisor to confirm:

- Instruction modifiers that mean "do not make", for example item 102 `"Sudah Keluar,Jangan Dibuat"` ("already served, do not make"). **[Local]**
- Retail and packaged goods, service or fee items, and drinks served from the counter, if the bar is not a station.
- Items marked `noReport`, if the supervisor confirms they are never prepared.

An exclusion is a **decision**. It is stored with who made it and why, and listed on the supervisor screen.

**As implemented (Phase 3, [phase3-implementation.md](phase3-implementation.md), section 1.1):** item, category and description-prefix rules, plus **item overrides** (`effect = include`) that keep one item expected inside an excluded category. Precedence: override, item rule, category rule (using the item's category in force at the time), description prefix. A category rule is applied only from a preview of every affected item, bound to that list by a hash; it needs a reason and the `kitchen.exceptions.rules` permission, and is written to `staff_audit_logs` with the preview counts. No rule is created automatically for unrouted items. Category names are not collected yet, so rules show category ids. *Phase 4: category names are collected into `kitchen_category_snapshots` and shown with the id.*

### 2.3 Checks

| Code | Severity | Condition |
|---|---|---|
| `CFG_NO_KDS_PRINTER` | error | Expected at S, but no printer in **slots 1–4** has `kitchenDisplay = 1` and maps to S |
| `CFG_KDS_ONLY_SLOT_5_6` | error | A KDS printer for S sits only in slot 5 or 6, which Quinos ignores for KDS |
| `CFG_KDS_WRONG_STATION` | warning | The item reaches a KDS printer, but one that maps to a different station than expected |
| `CFG_KDS_PRINTER_INACTIVE` | info | A KDS printer has `active = 0`. Quinos still creates records for it (printer 17 locally). |
| `CFG_ONLY_INACTIVE_PRINTERS` | warning | Every printer in the item's slots 1–4 is inactive. Locally 80 active sales items use only `BILL PRINTER` / `Label` / `Western Printer`. **[Local]** Whether paper skips inactive printers was not verified; production behaviour is **[Prod?]**. |
| `CFG_NO_PRINTER_NOT_EXCLUDED` | info | An active sales item with no printer, no category expectation and no exclusion. Locally 364 items have no printer at all **[Local]**; most are expected to be excluded. |
| `CFG_MODIFIER_OWN_ROUTING` | info | A modifier with its own KDS printer. It produces a separate kitchen line instead of appearing in the parent's `modifiers`. |
| `CFG_SLOTS_FULL` | info | Slots 1–4 are all used, so no KDS printer can be added without replacing one (1 item locally) |
| `ROUTING_*` | see [station-routing.md](station-routing.md), section 5 | Name collisions and unmapped or ambiguous printers |

The check runs on each configuration snapshot change and nightly. It reads **only snapshots**, never Quinos directly.

---

## 3. Transaction integrity

The question: *for each eligible saved sales line, did a matching kitchen record appear?* And the reverse: *is every kitchen record explained by a sales line?*

### 3.1 Coverage window

A line is evaluated only if **both** of these hold:

- It was created **after** the collector's first successful run for that stream, so Quinos' 7-day cleanup cannot have removed its kitchen record before the portal could see it.
- It was created after the first snapshot showing a KDS printer for its routing. Before that, there is no evidence of the configuration at send time.

Lines outside the window are counted as `out_of_coverage` and never raised.

### 3.2 Eligibility

A sales line is **eligible** when all of these hold:

1. It is saved: type 1 with quantity > 0, or type 4 (instruction).
2. Its item had a KDS printer in slots 1–4 **at `source_created_at`**, according to the routing snapshot valid at that time. If the snapshot data is ambiguous (the configuration changed within ±2 minutes), the result is `TXN_ROUTING_UNCERTAIN` (info), not a missing-record exception.
3. It is not excluded (section 2.2).
4. The bill was not void-checked **before** the grace period ended. A bill voided after sending still has its kitchen record; that case is handled as a cancellation.

**Modifiers and instructions.** A child line without its own KDS printer is covered when its description appears in the parent kitchen line's `modifiers` (pipe-separated). The comparison allows for truncation at 255 characters: a description cut off at the end counts as present, with a note. A child with its own KDS printer needs its own kitchen line (with `parent_id`). A line remark is covered by a kitchen line whose description equals the remark.

**Negative void lines** (type 1, quantity < 0) are **void evidence**, not new work. By code they produce a negative kitchen line (see [quinos-integration.md](quinos-integration.md), section 4.1), but this has not been observed **[Prod?]**. If it is not observed, the result is `TXN_VOID_NOT_OBSERVED` (info). The cancellation is driven by `voidQuantity` regardless.

### 3.3 Grace period

`KITCHEN_INTEGRITY_GRACE_SECONDS` is configurable, with a per-station override. **Proposed default: 300 seconds.**

Locally, the kitchen line follows its sales line by a median of 2 s and a 95th percentile of 23 s **[Local]**. The default must be tuned on production timings (check P6). An eligible line without a link after the grace period raises `TXN_EXPECTED_NOT_OBSERVED`. If a link appears later, the exception moves to **AutoCleared** with the delay recorded. Sync delays are therefore visible, not silent.

### 3.3a Evidence still being read (Phase 6C.2D)

A finding is judged only on evidence that has been read. While a stream that supplies a finding's evidence has a backlog, the check neither raises the finding nor clears an existing one on that subject. The subject is held, the check report counts it (`held_evidence_pending`, `evidence_pending`), and it is judged again when the evidence arrives.

| Finding | Evidence streams |
|---|---|
| Missing kitchen record, group shortfall, quantity | kitchen records, activity log |
| Surplus | activity log |
| Unlinked kitchen record | activity log, sales lines |

- **Scope:** if a held subject is older than the usual 24 h scope, the check widens its scope to include it (`scope_widened`). A long catch-up cannot push a subject out of reach.
- **Reassessment:** when the condition no longer holds, the finding is cleared with what changed. For example: "A kitchen record is now linked: …"; "Reassessed: not expected …" (a Back Office save read late); "Reassessed with the evidence collected since: now reported as CODE …" (reclassified; the new class is a new finding).
- **Kept:** the original finding, its details, its observations and its events. Only `open` findings are cleared automatically; a finding a supervisor has taken keeps its status and gets a `condition_cleared` event. Configuration snapshots and first observations are never rewritten.
- **Configuration:** missing-record findings show three facts apart (`details.configuration`): when the change was **saved** in Back Office, when the collector **observed** it, and what can be said about the routing **effective at the terminal**, which is never observed directly.
- **After a catch-up:** when the sales or activity stream catches up, bills that still have unlinked or ambiguous kitchen lines in scope are matched again. Only automatic links can change; links a supervisor confirmed are never touched.

See [phase6c2d-implementation.md](phase6c2d-implementation.md), Part 3.

### 3.4 Multiple sends per bill

Every save creates its own kitchen order **[Code]**, so matching is **per line**, never per bill. A bill with five sends has five kitchen orders, and each line is matched on its own.

### 3.5 Quinos cleanup and previously observed records

- A kitchen line that was observed and later disappears is marked `presence = removed`. **It stays observed.** Its link and work items remain.
- Cleanup removes only bumped orders older than 7 days **[Code]**. A disappearance that does not fit that rule (an unbumped order, or one younger than 7 days) raises `TXN_SOURCE_REMOVED_UNEXPECTEDLY` (warning).
- A sales line that disappears (for example the source of a merge) is kept with `presence = removed`. If its kitchen record is linked, the link stays and is re-evaluated against the moved line (section 4, pass 2).

### 3.6 Exception codes

| Code | Severity | Meaning |
|---|---|---|
| `TXN_EXPECTED_NOT_OBSERVED` | warning | Eligible, saved and routed, but no kitchen record observed after the grace period |
| `TXN_KITCHEN_LINE_UNLINKED` | warning | A kitchen line with no sales line candidate (for example a test record) |
| `TXN_GROUP_SHORT` | warning | A duplicate-item group has fewer kitchen lines than sales lines; which line is missing cannot be determined ([exception-management.md](exception-management.md), section 3.3) |
| `TXN_DUPLICATE_KITCHEN_RECORD` | warning | More kitchen lines than sales lines in a group: possible duplicate preparation |
| `TXN_LINK_LOW_CONFIDENCE` | review | Linked only by pass 3 |
| `TXN_QUANTITY_MISMATCH` | review | Linked, but the sent quantity differs from the line quantity at send time |
| `TXN_VOID_AFTER_SEND` | info | `voidQuantity` rose after the kitchen record was observed. Drives the cancellation in [workflow-and-statuses.md](workflow-and-statuses.md). |
| `TXN_VOID_NOT_OBSERVED` | info | A negative void line with no negative kitchen line |
| `TXN_BILL_VOIDED_OPEN_WORK` | warning | A void-checked bill that still has open work items |
| `TXN_SOURCE_REMOVED_UNEXPECTEDLY` | warning | Section 3.5 |
| `TXN_ROUTING_UNCERTAIN` | info | Section 3.2, rule 2 |
| `TXN_BEFORE_DONE_CONTEXT` | info | Not an exception: "Void before done" events near a bill are shown as context only |
| `TXN_PROBABLE_NOT_OBSERVED` | warning | Phase 6C.2B. The routing at send time is known only by inference: the configuration changed while it was not observed, and kitchen records narrowed the candidates. Every remaining candidate routes the line, but no kitchen record was observed. Group form: "n of m not observed" with level probable. |
| `TXN_POSSIBLE_NOT_OBSERVED` | review | Phase 6C.2B. The configuration changed while it was not observed, and some candidate states route the line to a Kitchen Display printer while others do not. The candidates are listed. This is never presented as a confirmed failure. |
| `TXN_UNLOGGED_MOVE_CANDIDATE` | review | Phase 6C.2B. A matching unlinked kitchen record exists on another bill with no such sales line, and no transfer was logged. Shown instead of "missing" plus "unlinked"; nothing is linked by guessing. |
| `TXN_KITCHEN_LINE_MOVED_OUT` | info | Phase 6C.2C. An unlinked kitchen line whose item left its bill by a logged transfer to a bill the log does not name. Each transfer explains at most its quantity, and never a line already explained by a linked kitchen record. It is not a link: the destination is unknown. Replaces `TXN_KITCHEN_LINE_UNLINKED` for that line. |
| `ROUTING_PREVIOUS_IN_USE` | info | Phase 6C.2B. Kitchen records still follow an item's previous routing after an observed change (the terminal keeps its routing until it restarts). Reported once per item and change. |
| `CFG_LEGACY_PRINTER_ROUTED` | info | Phase 6C.2B. Items still route to a printer classified legacy on the portal, with no station assignment. Replaces `ROUTING_UNMAPPED_PRINTER` for that printer. |

Levels and rules: [phase6c2b-implementation.md](phase6c2b-implementation.md), A.3 and B.

**As implemented (Phase 4, [phase4-implementation.md](phase4-implementation.md), section 5):** `TXN_VOID_AFTER_SEND` is raised per kitchen line whose active quantity fell below the sent quantity, counting `voidQuantity` once whatever other void evidence exists. `TXN_BILL_VOIDED_OPEN_WORK` is folded into it (a bill void sets the active quantity to 0). Station-level consequences are the workflow codes in [exception-management.md](exception-management.md). ~~`TXN_VOID_NOT_OBSERVED` and `TXN_SOURCE_REMOVED_UNEXPECTEDLY` are still not built.~~ `TXN_SOURCE_REMOVED_UNEXPECTEDLY` was built in Phase 1A.

**As implemented (Phase 5A refinements, [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 13.4):**

- `TXN_VOID_NOT_OBSERVED` (info) is raised per bill and item when all of these hold:
  - a negative sales line was recorded for an item that had been sent to the kitchen display;
  - fewer negative kitchen lines than voided portions were collected within the grace period;
  - kitchen-line monitoring covered the whole grace period.
- Its finding `NO_VOID_SEND_COLLECTED` (unavailable) states that this does **not** show the station was not told, since a paper void slip, the screen or a spoken message cannot be observed.
- The cancellation itself is still taken from `voidQuantity` only, once.
- It is not raised in a coverage gap or while collection is stale. It clears when the void send is collected.

---

## 4. Linking kitchen lines to sales lines

Kitchen lines carry no sales-line id **[Code]**, so links come from evidence. The passes run in order, and each line is linked at most once.

| Pass | Rule | Confidence |
|---|---|---|
| 1 | Same bill (`salesId` at send = the sales line's first-seen or current `sales_id`), the same description, and the nearest creation time within ±120 s. The sent quantity is compared, and a mismatch is linked but flagged. | high |
| 2 | Different bill linked by evidence: a transfer activity event between the two bills, an `arRemark` starting `TRNS FROM` / `Trans from`, or a merged bill. Same item and effective quantity, and the nearest time within ±60 s. | medium |
| 3 | A single candidate on the same table and description within ±10 min, with nothing else competing | low, so it goes for review |
| — | More than one candidate in any pass | no link: `TXN_LINK_LOW_CONFIDENCE` with the candidates listed |

A supervisor can confirm or reject a link. That decision is stored on `kitchen_line_links` and is never overwritten by the matcher.

### 4.1 Local trial [Local]

The trial used a scratch script with no portal code. Scope: lines of items currently routed to printer 17 in slots 1–4, type 1, from 2026-10-15 14:00 to 2026-12-08. **It uses the current routing, so it only approximates the routing at send time.**

| Result | Count |
|---|---|
| Eligible sales lines | 352 |
| Kitchen lines | 348 |
| Linked by pass 1 (same bill) | 336, including 2 quantity differences |
| Linked by pass 2 (moved bill; same item and quantity within 60 s) | 10. The original bills are closed at Rp 0 with the same open time and table, consistent with transfer or change table. |
| Sales lines without a kitchen line | 6, all item 101 "Take Away Food". 1 was created before KDS activation (14:08 < 14:49). The other 5 are on bills 182949, 184181, 184324, 184903 and 185006, and 5 of those 6 bills have no kitchen order at all. |
| Kitchen lines without a sales line | 2: kol 1 (the steak test) and kol 173 |
| Time from sales line to kitchen line (pass 1) | median 2 s, 95th percentile 23 s, maximum 21,107 s (an outlier: bill operations can replace or re-time sales lines, as on bill 184182) |

Item 101 reached the KDS on 303 of 319 bills that had it. The remaining cases are what the check exists for: each one goes to review, with its context (transfers, timing, terminal), and nothing is concluded automatically.

---

## 5. Review in the Exception Management Centre [Design]

Exceptions from both checks are reviewed in the Exception Management Centre and investigated on the Order Investigation page ([exception-management.md](exception-management.md)):

- Fingerprint grouping, cause grouping (for example every "not observed" line under one `CFG_NO_KDS_PRINTER`), burst grouping, and recurrence after closing (section 7.3).
- Lifecycle: Open, Investigating, Confirmed, Rejected, Resolved, AutoCleared, and reopening by a supervisor with a reason (section 7.2).
- Each finding carries an evidence class (confirmed, inferred, uncertain, outside coverage, unavailable) and its source (section 4). A missing kitchen record inside coverage is "not observed"; outside coverage it is "cannot be assessed".
- Link decisions (confirm, reject, split a duplicate group) and exclusion rules are supervisor actions.
- **No conclusion about paper printing is drawn from kitchen records** (section 6).
- Every action is audited (`kitchen_exception_events` and `staff_audit_logs`). No action changes Quinos or prints anything.
