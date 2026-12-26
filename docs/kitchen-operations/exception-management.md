# Exception Management Centre and Order Investigation

Status: **Phase 0, design only. This is the primary operational deliverable of the kitchen operations work.** It is planned as Phase 1A, immediately after the read-only collector ([roadmap.md](roadmap.md)). Markers ([Code], [Local], [Prod?], [Design]) are defined in [architecture.md](architecture.md#1-evidence-markers).

It has two parts:

- **Exception Management Centre**: one place where system-detected exceptions and staff-reported incidents are grouped, assigned, investigated, decided and audited.
- **Order Investigation**: a searchable page that assembles every piece of evidence about a bill, an item or a kitchen record, in one chronological timeline, and states for each finding where it came from and how certain it is.

Both read **only** `db_gfs_dashboard` snapshots by default. Neither writes to Quinos, changes a printer or prints anything.

---

## 1. Principles

1. **Evidence, not verdicts.** The page shows what was recorded, what was inferred, and what cannot be known. A person decides.
2. **Every finding names its source**: the table and record, the snapshot and its observation time, or the rule (code and version) that produced it.
3. **Five evidence classes, always visible** (section 4). Confirmed evidence is never mixed with inference without a label.
4. **Paper printing is not observable.** Quinos records nothing when it prints a kitchen ticket **[Code]**, and a kitchen record is written *before* paper printing starts **[Code]**. A kitchen record therefore never means "paper printed". Section 6 has the exact wording.
5. **One problem, one exception.** Repeated observations of the same condition are grouped (section 7.3).
6. **History is permanent.** Status changes, notes, assignments and decisions are append-only and audited.
7. **Local data first.** Historical searches use the application database. A live Quinos lookup is an explicit, bounded, labelled action (section 9).

---

## 2. Users and permissions [Design]

Route permissions follow the portal's existing `SecurityPermission` / `CheckRoutePermission` model. **They are granted manually per staff user and never assigned automatically.**

| Permission (route name) | Allows |
|---|---|
| `kitchen.investigation.view` | Search and open the Order Investigation page |
| `kitchen.investigation.liveLookup` | Run a bounded live Quinos lookup (section 9.2) |
| `kitchen.exceptions.view` | View the Exception Management Centre |
| `kitchen.incidents.create` | Report a manual incident |
| `kitchen.exceptions.work` | Add notes, attach evidence, assign or take an exception, mark it Investigating |
| `kitchen.exceptions.decide` | **Supervisor:** confirm, reject, resolve, reopen, merge or split exceptions; confirm or reject an item match |
| `kitchen.exceptions.rules` | Supervisor: manage the no-preparation rules and grouping thresholds |
| `kitchen.stations.view` | (Phase 2) Station Management read-only, Printers & Routing, printer pages |
| `kitchen.stations.manage` | (Phase 2) Create and edit stations, change status, edit draft printer assignments, review and apply. Implies view. |
| `kitchen.monitor.station` | (Phase 3) Live Kitchen Monitor for the stations the user is assigned to |
| `kitchen.monitor.all` | (Phase 3) Live Kitchen Monitor for every active station, the supervisor view and the unassigned queue |
| `kitchen.monitor.acknowledge` | (Phase 3) Acknowledge items at stations the user may view (portal record only) |
| `kitchen.monitor.configure` | (Phase 3) Monitor Settings: thresholds, refresh, configuration windows, station staff |
| `kitchen.expo.view` | (Phase 6A) Expo Display, operational and full-screen, for the user's assigned stations (every station with `kitchen.monitor.all`); read only |
| `kitchen.expo.supervise` | (Phase 6A) Everything in `expo.view` for every active station, plus Supervisor Coordination Mode |
| `kitchen.service.view` | (Phase 6B) Collection view and runner page for the user's stations; display only on its own |
| `kitchen.service.collect` / `serve` / `handover` / `return` | (Phase 6B) Collect from the pass; confirm served (and direct service where the workflow is direct); confirm a takeaway handover; return to the pass, report a problem, an incorrect delivery or a complaint |
| `kitchen.service.history` | (Phase 6B) Everyone's service history at the stations in scope |
| `kitchen.service.view_all` | (Phase 6B) See and serve portions collected by other people |
| `kitchen.service.correct` | (Phase 6B) Supervisor: decide on returns, correct records, resolve service reviews, record on behalf of someone (reason required); every station |
| `kitchen.service.shared_screen` | (Phase 6B) Marks a shared pass sign-in: every action names the handler, chosen from active staff assigned to the item's station who hold the action's permission (recorded as selected, not verified); no decisions |
| `kitchen.service.direct_override` | (Phase 6B acceptance, 2026-12-23) Supervisor direct service of a full-service or takeaway item. Works only while `service.direct_override_enabled` is on (off by default), never from a shared screen, with a reason of at least 10 characters and its own audit entry. Granted to nobody |

| `kitchen.analytics.view` / `.performance` / `.diagnostics` | **(Phase 6C.2, implemented; granted to nobody automatically.)** The Kitchen Analytics Dashboard: `.view` opens it (volume, quality, live attention, within the viewer's station scope); `.performance` adds timing figures and duration charts; `.diagnostics` adds coverage, interruptions and data-quality detail. Exception and incident figures on it also need whole-kitchen scope and `kitchen.exceptions.view`; recovery figures need `kitchen.recovery.view` ([analytics-architecture.md](analytics-architecture.md), section 15.3) |
| `kitchen.analytics.allStations` | **(Phase 6C.2 acceptance, implemented; granted to nobody.)** Whole-kitchen analytics scope: every station and the whole-kitchen figures, with `.view`. Without it, analytics shows only the viewer's active station assignments (no monitor permission needed); `kitchen.monitor.all` no longer widens analytics. Grants **no** operational action, monitor, Expo, service, investigation, recovery, exception, health, station-management, export or staff access ([phase6c2-implementation.md](phase6c2-implementation.md), section 15.1) |
| `kitchen.analytics.export` / `.staff` | **(Phase 6C.1A design; not implemented, granted to nobody.)** Kitchen analytics: reports, duration distributions, data-quality figures, XLSX export of what the viewer can see, and (reserved, needs a privacy review) figures about named staff. No permission ever allows staff rankings. Boundaries and the no-inference rules: [analytics-architecture.md](analytics-architecture.md), section 8.1 |

Every decision and every live lookup is also written to `staff_audit_logs`.

**Welcome page (Phase 6C.1).** The Welcome page shows a Kitchen Operations section with one card per kitchen page the staff member may open. It is built from the same navigation definition as the sidebar (`NavigationMenu`, group `kitchen-ops`), so a card exists exactly when the sidebar entry does: the same permissions (any one of a list), filtered on the server, never present in the HTML otherwise. An entry may carry a `feature` key: while that configuration value is off the entry is hidden, and a feature flag never grants access. With no kitchen permission the section is not rendered. The Welcome page grants nothing and changes no route protection: every kitchen URL still answers 403 without its permission ([phase6c1-implementation.md](phase6c1-implementation.md), section 2.3).

---

## 3. Order Investigation page

### 3.1 Search

The search runs on application-database snapshots ([database-design.md](database-design.md), section 2), so no search reaches Quinos.

| Search by | Notes |
|---|---|
| Bill id | Matches the current bill **and** any earlier bill the lines came from (transfers, merges) |
| Invoice number | Taken from the bill snapshot after closing. Kitchen orders usually have no invoice at send time **[Local]**. |
| Table | Matches the current table, the table at send time and earlier tables (table-change history) |
| Order number | Kitchen order `orderNo` |
| Date and time range | Required for broad searches; local data only |
| Item or description | Exact item, or text in the description or modifiers |
| Station or printer | Portal station, Quinos printer, or raw station string |
| Terminal | `createdAt` terminal of the sales line, or the activity-log location |
| Staff | Sender (`sentBy`), line employee, or the portal user who acted |
| Kitchen order or line id, sales line id | Direct |
| Exception or incident id | Direct |

The results list one row per bill. Each row shows badges for open exceptions, incidents, transfers, voids, reprints and coverage gaps.

### 3.2 Page layout

| Panel | Contents |
|---|---|
| **A. Identity** | The current bill id and every earlier bill id involved (with the evidence for each link). The table at first observation, at each send and now. Type, pax, status (open, closed, void-checked), invoice number, opening terminal. A **coverage badge** for the bill's time span (section 4). |
| **B. Items** | One row per sales line: id, item, type (order, instruction, void), parent and modifiers, quantity, `voidQuantity`, effective quantity, created (source time and terminal), employee, current bill, routing **at send time** (KDS printers in slots 1–4 and expected paper printers, each with evidence class), linked kitchen records, match confidence, and flags |
| **C. Kitchen records** | Every observed kitchen order and line for these bills, **including unlinked ones**: ids, station string and its decomposition, quantity sent, modifiers text, display, completed, bumped, presence (present, or removed by Quinos) |
| **D. Paper and print activity** | Expected paper printers (inferred) and Quinos print requests from the activity log (`Print checker`, `Reprint order …`, `Print guest check …`, `REPRINT RECEIPT`) as **print requested**. The physical result is always shown as **Not observable** (section 6). |
| **E. Timeline** | Chronological evidence (section 5) |
| **F. Findings** | Diagnostic findings, each with an evidence class and a source (section 4) |
| **G. Exceptions and incidents** | Linked exceptions with their status, assignee, notes and decision history. Actions according to permission. |
| **H. Related records** | Linked bills, `tbl_void_orders` entries near the bill (POS-only removals, context), and configuration changes around the send times |

### 3.3 Item matching and duplicate items

Matches come from the matcher in [order-integrity.md](order-integrity.md), section 4, extended with group matching for duplicates.

**Confidence levels**

| Level | Meaning | Shown as |
|---|---|---|
| Confirmed | A supervisor confirmed the link | Inferred, confirmed by a person (the confirmer is shown) |
| High | Pass 1: same bill, description and quantity, nearest time within 120 s, unique candidate. Supporting signals: `sentBy` equals the line employee's name, and the terminal matches. | Inferred |
| Medium | Pass 2: the bill changed with recorded evidence (transfer, merge, `arRemark`) | Inferred |
| Low | Pass 3: same table and description within 10 min, single candidate | Uncertain |
| None | No candidate, or several equally good candidates | Uncertain (several candidates) or Not observed |

Each link stores **why** it matched: which criteria held, the time difference, and which candidates were rejected. The page shows this reasoning on demand.

**Duplicate items.** The same item on the same bill more than once (for example two separate "Nasi Putih" lines, or two sends of the same item) is handled as a **group**:

| Case | Handling |
|---|---|
| Group counts equal (n sales lines, n kitchen lines), quantities equal, times in consistent order | The **group** is matched with high confidence. The individual pairings (by creation order) are marked **interchangeable**: the page says "2 of 2 matched; individual pairing not determinable". |
| More sales lines than kitchen lines | The group is short by k. One exception is raised at **group level** (`TXN_GROUP_SHORT`, "k of n not observed"). Individual lines are marked Uncertain, because which line is missing cannot be known. |
| More kitchen lines than sales lines | `TXN_DUPLICATE_KITCHEN_RECORD` (possible duplicate preparation). Raised once for the group. |
| Quantities differ inside the group | The sums are compared. If the totals agree, the group is matched with the note "split differently"; otherwise `TXN_QUANTITY_MISMATCH` at group level. |
| Same item added twice on the POS by mistake | Not a kitchen issue. Shown as context only. |

A supervisor can confirm a group or split it into explicit pairings. Either decision is stored on the links and never overwritten by the matcher.

---

## 4. Evidence classes and finding sources

### 4.1 Classes

| Class | Definition | Examples |
|---|---|---|
| **Confirmed** | Read directly from a recorded source: a Quinos row as snapshotted, a portal record, or a staff action recorded by the portal | "Sales line 1399454 on bill 185028, quantity 1, created 13:42:20 at order3"; "Kitchen line 348 created 16:23:05"; "Acknowledged by Rina at 16:24:10" |
| **Inferred** | Derived from confirmed facts by a deterministic, versioned rule with a single result | "Line moved from bill 185006 to 185028" (`arRemark` `TRNS FROM` plus activity log); "Routing at send time: asian printer" (routing snapshot covering the send time); a high-confidence match |
| **Uncertain** | A rule produced more than one result, or a low-confidence one | A pass 3 match; interchangeable pairings; an ambiguous station decomposition; cross-terminal ordering within the clock tolerance |
| **Outside coverage** | The time in question falls outside a monitoring coverage period, so absence proves nothing | A bill from before the collector started; a gap while the collector was down; a kitchen record that Quinos may have deleted before it was observed |
| **Unavailable** | Quinos does not record it, or the portal cannot observe it | Physical paper printing; unsaved POS lines; printer queue and spooler state; who picked up a paper ticket; the sales-line id on a kitchen line; routing before the first configuration snapshot |

"Not observed" is used only **inside** coverage, after the grace period. Outside coverage, the page says "Outside coverage: cannot be assessed".

### 4.2 Source of each finding

Every finding (`kitchen_exception_findings`, [database-design.md](database-design.md), section 2.4) stores:

| Field | Meaning |
|---|---|
| `evidence_class` | One of the five classes |
| `source_kind` | `quinos_snapshot`, `quinos_live_lookup`, `portal_record`, `rule`, `staff_statement`, or (future) `printer_monitor` |
| `source_table`, `source_id` | For example `tbl_sales_lines` / 1399454, or `kitchen_work_item_events` / 9812 |
| `snapshot_id`, `observed_at` | Which snapshot row it came from and when the collector saw it |
| `source_at`, `source_terminal` | The time as recorded by Quinos, and the terminal whose clock produced it |
| `rule_code`, `rule_version` | For inferred and uncertain findings, for example `MATCH_PASS2@1` |
| `statement_by` | For staff statements in incidents |

The page renders the source next to each finding, for example *"Confirmed · tbl_kitchen_order_lines #348 · observed 16:23:11"*, and links it to the raw snapshot.

---

## 5. Evidence timeline

### 5.1 Events

The timeline merges, for the bill and every linked bill:

- **Bill:** opened (`tbl_sales.created`); table changes (activity log, and the table difference between snapshots); pax changes; closed; void-checked.
- **Lines:** created; quantity or `voidQuantity` changes (the observation time, plus `voidTime` where recorded); negative void lines; transfers in and out.
- **Kitchen records:** kitchen order and line created; line completed and order bumped in Quinos; removed by Quinos cleanup (as observed).
- **Print activity:** print requests (checker prints, reprints, guest check). Always labelled "requested".
- **POS-only context:** "Void before done" and `tbl_void_orders` entries on the same terminal around the time. Context only.
- **Configuration:** routing and printer snapshot changes, and Quinos back-office saves (`SAVE / UPDATE: <record>` and `OPEN : printerMaintenance` activity entries) around the send times. These show **when** a record was saved, not **what** changed **[Local]**.
- **Portal:** work-item status changes, exceptions raised, grouped, decided and reopened, notes, assignments, and recovery tickets.
- **Monitoring:** coverage gaps and collector outages overlapping the bill.

### 5.2 Timestamps and clocks

Each event shows up to three times:

| Time | Source |
|---|---|
| **Source time** | As recorded by Quinos. This comes from the writing terminal's clock **[Code]**, with the terminal shown. |
| **Observed time** | When the collector first saw the change (portal clock, WIB) |
| **Estimated true time** | The source time corrected by the terminal's known clock offset, when one is known (section 5.3) |

The order is by estimated true time. Without an offset, the source time is used and the event is marked with the terminal.

When two events from **different** terminals are closer together than the combined clock tolerance, their order is marked **Uncertain** ("order between these events not determinable"). Events from the same terminal keep their recorded order.

Events with no source time, such as a removal by Quinos, a voidQuantity rise without `voidTime`, or a configuration change seen only between snapshots, are placed at their observation time, labelled "observed at / between", and shown as a bracket from the previous observation to this one.

### 5.3 Terminal clock discrepancies [Design]

Quinos timestamps come from each terminal's own clock, and terminals can disagree (the local MariaDB clock alone runs 1 h ahead of WIB **[Local]**). `kitchen_terminal_clocks` keeps one record per terminal:

| Method | How | Result |
|---|---|---|
| Collector bound (automatic) | A row first seen at observed time *o*, with the previous cycle at *p*, was written between *p* and *o*. So the terminal offset lies between `source − o` and `source − p`. Many samples narrow the band. | A bounded offset per terminal, for example "+62 s to +67 s", with the sample count |
| Operator check (manual) | During the operator test (T16) or a later check, staff read the terminal clock against a reference | A measured offset, with who measured it and when |
| Database server clock | `SELECT NOW()` once per slow cycle compared with the portal clock. This affects only server-side times. | Server offset |

An offset counts as **known** when its band excludes zero by more than 5 s. The timeline then shows "terminal order3 clock +65 s (measured 2026-12-20, collector bound, 412 samples)". Offsets have validity periods, because a clock can be corrected later.

---

## 6. Paper printing: the required wording

| Situation | Shown as |
|---|---|
| Any line | **Paper ticket: Not observable.** Quinos does not record kitchen ticket printing results. |
| The item's routing and the terminal's printer list point at a paper printer | "Expected paper printer: KITCHEN PRINTER" · **Inferred** (routing snapshot plus terminal snapshot) |
| A kitchen record exists | "Kitchen display record written" · **Confirmed**. **Never** "printed". Quinos writes this record *before* it starts printing paper **[Code]**. |
| A checker print or reprint appears in the activity log | "Print requested at 12:41 from order2 (activity log #…)" · **Confirmed request**, with the result Not observable |
| A staff member states that the ticket came out (or did not) | "Staff statement by …" · Confirmed statement. It is the person's statement, not a system fact. |
| (Future) spooler event from the Windows Printer Monitor | "Spooler reported job sent to the printer port" · Confirmed spooler event, and still not proof of paper (section 11) |

Phrases such as "printed successfully", "ticket delivered" or "kitchen received the ticket" never appear without a staff statement as their source.

---

## 7. Exception Management Centre

### 7.1 Exception sources

| Origin | Examples |
|---|---|
| Integrity check | The `CFG_*`, `TXN_*` and `ROUTING_*` codes in [order-integrity.md](order-integrity.md) and [station-routing.md](station-routing.md). Configuration codes and `TXN_ROUTING_UNCERTAIN` are implemented in Phase 2 ([phase2-implementation.md](phase2-implementation.md), sections 1.4–1.5). Phase 6C.2B separates confirmed from uncertain missing records: `TXN_EXPECTED_NOT_OBSERVED` (routing known), `TXN_PROBABLE_NOT_OBSERVED` (warning, routing inferred), `TXN_POSSIBLE_NOT_OBSERVED` (review, routing unknown), plus `TXN_UNLOGGED_MOVE_CANDIDATE`, `ROUTING_PREVIOUS_IN_USE` and `CFG_LEGACY_PRINTER_ROUTED` ([phase6c2b-implementation.md](phase6c2b-implementation.md)). Phase 6C.2C adds `TXN_KITCHEN_LINE_MOVED_OUT`, and reassesses possible missing records with logged Back Office save times: a finding that no longer holds keeps its evidence and is cleared with the reason "Reassessed: not expected" ([phase6c2c-implementation.md](phase6c2c-implementation.md), 1.4). Phase 6C.2D holds findings whose evidence is still being read, neither raising nor clearing them, and reassesses them with a reason when it arrives; a reclassified subject becomes a new finding and the original is kept ([order-integrity.md](order-integrity.md), 3.3a). Phase 6D reliability adds `TXN_SALES_LINE_ORPHANED` (a sales line without an identifiable bill: not assessable, never a missing send), `BILL_INCIDENT`, modifiers that follow their parent, and the `CONFIG_ACROSS_OUTAGE` finding ([phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md)). |
| Workflow | `WF_*` codes in [workflow-and-statuses.md](workflow-and-statuses.md) |
| Collector | `COL_COVERAGE_GAP` (collector down longer than the grace period), `COL_SOURCE_REMOVED_UNEXPECTEDLY`. Phase 6E.4B adds `COL_KITCHEN_STREAM_DELAYED` (warning): kitchen records arriving late for all orders, one system finding listing the item lines awaiting verification (section 7.6) |
| Bill changes (Phase 6E.4B) | `TXN_CHANGED_AFTER_CLOSE` (review): a bill reopened, or its lines changed, after the portal saw it close. Found by the bounded closed-bill re-read; never cleared automatically; nothing is backdated ([collector-reconciliation-policy.md](collector-reconciliation-policy.md)) |
| Expo coordination (Phase 6A) | `EXPO_PROGRESS_UNAVAILABLE`, `EXPO_READINESS_CONFLICT`, `EXPO_COORDINATION_INCOMPLETE` ([phase6a-implementation.md](phase6a-implementation.md), section 7) |
| Collection and service (Phase 6B) | `SERVICE_AWAITING_COLLECTION`, `SERVICE_AWAITING_DELIVERY`, `SERVICE_CANCELLED_AFTER_COLLECTION`, `SERVICE_CANCELLED_AFTER_SERVICE`, `SERVICE_DESTINATION_CONFLICT`, `SERVICE_INCORRECT_DELIVERY`, `SERVICE_RETURN_REVIEW`, `SERVICE_QUANTITY_INCONSISTENT`, `SERVICE_PROVISIONAL_RECORD` ([phase6b-implementation.md](phase6b-implementation.md), sections 12 and 20) |
| **Manual incident** | Reported by staff (section 8) |

### 7.2 Lifecycle

```mermaid
stateDiagram-v2
    [*] --> Open : detected or reported
    Open --> Investigating : assigned / taken
    Open --> AutoCleared : condition no longer holds
    Investigating --> Confirmed : supervisor
    Investigating --> Rejected : supervisor
    Open --> Rejected : supervisor
    Confirmed --> Resolved : supervisor + reason
    Investigating --> Resolved : supervisor + reason
    Resolved --> Open : supervisor reopen + reason
    Rejected --> Open : supervisor reopen + reason
    AutoCleared --> Open : supervisor reopen + reason
```

| Status | Meaning |
|---|---|
| **Open** | New, not yet worked |
| **Investigating** | Assigned to a staff member, who adds notes and evidence |
| **Confirmed** | A supervisor confirms that the problem is real, for example the item really was not prepared, or the configuration really is wrong |
| **Rejected** | A supervisor decides that it is not a problem (a false positive). A reason is required. |
| **Resolved** | Closed with a resolution reason and a note. It may follow Confirmed or Investigating. |
| **AutoCleared** | The system condition stopped holding before anyone acted, for example a late kitchen record arrived. The delay is recorded. Shown in a separate "Auto-cleared" filter, so late syncs stay visible. |

Confirm, reject, resolve and reopen need `kitchen.exceptions.decide`. Reopening needs a reason. Every transition writes a `kitchen_exception_events` row (who, when, from, to, reason) and a `staff_audit_logs` entry.

**Resolution reasons** (a code plus a note; the note is required for `other`, `recovered` and `inconclusive`):

`late_sync`, `prepared_from_paper`, `not_required`, `config_corrected`, `config_intended`, `pos_operator_error`, `printer_fault`, `paper_ticket_lost`, `item_voided`, `duplicate_prepared`, `test_transaction`, `removed_by_quinos_cleanup`, `recovered`, `inconclusive`, `other`.

Phase 6E.4B.1: `inconclusive` ("Inconclusive: insufficient evidence") replaces `cannot_determine` for new closures; older closures keep `cannot_determine` and its label. Each reason is grouped by what it says (root cause, operational outcome, finding reviewed, no determination, other), and the exception page shows the technical finding, the staff-reported outcome, the root cause and the closure as four separate facts. An inconclusive closure is Resolved, not Rejected: the finding, its evidence and the missing-record count stay as they are, and it is not a recovery. See [phase6e4b1-incident-memory.md](phase6e4b1-incident-memory.md), sections 2 and 3.

### 7.3 Grouping repeated observations

- **Fingerprint.** Each detection computes a fingerprint from the code and its subject, for example `TXN_EXPECTED_NOT_OBSERVED|sales_line:1392816`, `CFG_NO_KDS_PRINTER|item:28|station:kitchen` or `COL_COVERAGE_GAP|2026-12-20`. A new detection with an existing fingerprint adds a row to `kitchen_exception_observations` (time, run, details hash) and updates `last_observed_at` and `observation_count` on the **same** exception. No new exception and no new alert are created.
- **Cause grouping.** Transaction exceptions explained by a known configuration exception are linked to it (`parent_exception_id`). For example, every "not observed" line for item 28 is caused by `CFG_NO_KDS_PRINTER` on item 28. They are listed under the parent with a count, and resolving the parent offers to resolve the children with the same reason.
- **As implemented (Phase 2): cause grouping.** Exceptions carry a probable configuration cause in `details.cause_key` (for example `printer:17`, `station:3`, `rule:no_printer`, `config_change:item:28@<time>`, `item_routing:item:28`, `station_text:<hash>`). Two or more exceptions with one cause, at least one still holding, are folded under a `ROUTING_CAUSE` parent, **across codes** ("N exceptions with one probable cause: …"). The parent clears when no child holds. Resolving the parent does **not** offer to resolve the children; each child keeps its own decision. Applying a station change never resolves exceptions directly: the next check clears what no longer holds, only while Open.
- **As implemented (Phase 3): `WF_ACK_OVERDUE` and `MONITOR_CAUSE`** ([phase3-implementation.md](phase3-implementation.md), section 5). One exception per kitchen order (send) per station that passed its overdue threshold from display eligibility without a portal acknowledgement. Findings `KITCHEN_RECORD_OBSERVED` and `ACK_NOT_RECORDED` keep it distinct from a missing kitchen record. Not raised for scheduled items before display, items outside coverage or without timing, voided quantities, or while the collector is stale (then `COL_COLLECTOR_STALE` is the only finding). It clears when every item is acknowledged or voided; a closed decision is kept on re-observation. Two or more at one station in the same clock hour are grouped under `MONITOR_CAUSE`.
- **As implemented (Phase 4): workflow findings** ([phase4-implementation.md](phase4-implementation.md), section 9). `WF_VOID_AFTER_PREP_START` (per work item, stage `during_prep` or `after_ready`; folds in `WF_VOID_AFTER_COMPLETION`), `WF_CANCEL_NOTICE_UNACKNOWLEDGED` (a required notice unconfirmed after `monitor.cancel_ack_overdue_seconds`, default 120 s), `WF_PREP_OVERDUE` (only when a station has a preparation overdue threshold; default none), `WF_PROGRESS_QUANTITY_INCONSISTENT` (recorded progress above the active quantity) and `WF_SOURCE_IDENTITY_UNCERTAIN` (a bill movement whose identity is not reliable), plus `WF_VOID_UNATTRIBUTED` per bill. They reuse fingerprint deduplication, burst grouping and the supervisor decision flow. The station-cause grouping is now a rolling window (`monitor.cause_window_minutes`, default 15) instead of a clock hour. Every finding about waste carries `WASTE_NOT_CLASSIFIED`: preparation progress alone never classifies food waste or financial loss. Workflow findings are not paused during a collector outage, because they rest on evidence already collected.
- **As implemented (Phase 5): evidence basis and recovery** ([phase5-implementation.md](phase5-implementation.md), sections 1.1 and 8).
  - Every workflow finding carries an `EVIDENCE_BASIS` finding: `quinos_snapshot` for `TXN_VOID_AFTER_SEND`, `WF_VOID_AFTER_PREP_START`, `WF_PROGRESS_QUANTITY_INCONSISTENT` and `WF_VOID_UNATTRIBUTED`, or `portal_record` for the local codes.
  - While collection is stale, source-based findings are neither raised nor cleared, and open ones are marked "Provisional: Quinos evidence not current".
  - Exception pages list linked recovery attempts and offer "Start a recovery". Authorising or handing off a recovery never changes an exception.
  - The new resolution reason **`recovered`** (note required) is accepted only after a human confirmation of operational recovery. The linked recovery attempt must have been really handed off (browser print dialog or Quinos reprint release, never a simulated handoff), staff must have reported the physical receipt, and the supervisor must confirm on the attempt page that the station made and handed over the order. It is refused from the Exception Centre's own form ([phase5-implementation.md](phase5-implementation.md), section 8).
- **As implemented (Phase 6A): Expo coordination findings** ([phase6a-implementation.md](phase6a-implementation.md), section 7). `CoordinationChecker` runs in `kitchen:check` after the workflow checks and reuses fingerprints, deduplication, burst grouping and the decision flow.
  - `EXPO_PROGRESS_UNAVAILABLE` (per send: a counted line with no station or an inactive one) and `EXPO_READINESS_CONFLICT` (per kitchen line: portions ready while the line is under review) rest on portal records. They clear only when their own cause is gone.
  - `EXPO_COORDINATION_INCOMPLETE` (per send: bill closed in Quinos with kitchen work open) is **informational** (severity `info`). It needs current Quinos evidence, so it is suspended while collection is stale. It is off by default (`expo.closed_bill_check`), waits for a grace period (`expo.closed_bill_grace_minutes`, 15), ignores closures first seen when collection started or resumed and imported historical records, and is never cleared automatically. Payment and closure never mark anything ready, collected or served ([phase6a-implementation.md](phase6a-implementation.md), section 16.3).
  - **No collection-overdue finding is raised by default.** Phase 6B adds collection tracking and the `SERVICE_AWAITING_COLLECTION` / `SERVICE_AWAITING_DELIVERY` findings, but both stay off (threshold 0) until thresholds are approved.
  - **No incident is resolved because an order became ready.** Cancellations needing attention stay the existing `WF_CANCEL_NOTICE_UNACKNOWLEDGED` and `WF_VOID_AFTER_PREP_START` findings. No timing alert exists, because no Expo standard is approved.
- **As implemented (Phase 6B): service findings** ([phase6b-implementation.md](phase6b-implementation.md), section 12). `ServiceChecker` runs in `kitchen:check` and reuses fingerprints (`CODE|source_line:ID`), deduplication, burst grouping, assignment, evidence and the decision flow.
  - The two time-based findings are off until `service.collection_exception_minutes` / `service.delivery_exception_minutes` are set above 0.
  - Cancellation-after-collection, cancellation-after-service and destination findings need current Quinos evidence and are suspended while collection is stale.
  - `SERVICE_INCORRECT_DELIVERY` (incorrect delivery or guest complaint) is **never cleared automatically**.
  - **Serving food never resolves a missing-kitchen-record (`TXN_*`) exception**: service is not proof that the kitchen record existed.
  - `SERVICE_PROVISIONAL_RECORD` (acceptance refinement, 2026-12-23; severity `review`): food was recorded as already taken while collection from Quinos was stale. The record stays labelled provisional; it is raised whatever the collector state and clears only when a supervisor resolves the review, after checking the bill in Order Investigation once collection is current.
- **Suggested investigation steps** (Phase 2). Every finding stores its steps (`suggested_steps`), defaulting per code; the exception page lists them with links to the printer, station and routing pages.
- **Burst grouping.** More than N exceptions of one code in M minutes (configurable, default 10 in 15 min) are folded under a `BURST` parent ("27 lines not observed between 12:05 and 12:20"). This usually means a collector or Quinos problem, not 27 separate failures.
  - *Phase 6D reliability:* the M minutes are measured on **event time** (the line's source time, corrected to one clock only where the terminal offset is measured), not on when the findings were discovered. Lines found in one catch-up cycle but saved hours apart are not a burst. Each child keeps its source time, first observation, corrected time and offset confidence (`details.event_times`) ([phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), section 6).
- **Bill incidents** (Phase 6D reliability, `BILL_INCIDENT`). Missing-record findings on one bill within `related_window_minutes` (30) of one another by event time are shown as one incident, with the items, their modifiers and the save batches. A new incident needs two findings that still hold; separate incidents on the same bill stay separate; resolving an incident never changes its children, and a cleared child is shown as "(no longer holds)". The title uses terminal times.
- **Recurrence after closing.** If a Resolved or Rejected exception's condition is observed again, the exception is **not** reopened automatically and no duplicate is created. It gets `recurred_at` and appears in the "Recurred" queue for a supervisor, who may reopen it. An exception resolved as `config_intended` or `not_required` records recurrences silently.
- **Alerts** are sent only on creation, on a burst and on recurrence, each rate-limited per fingerprint. Alerting is off by default.
- **Merge and split.** A supervisor can merge two exceptions about the same real problem, or split one. Both actions are audited, and the observations follow. *Not built; deferred explicitly with acceptance requirements in [backlog.md](backlog.md), section 1.*

### 7.4 Assignment and notes

- An exception has one **assignee** at a time. Each assignment change is an event (who assigned whom, and when). "Take" self-assigns.
- **Notes** are append-only. A correction is a new note referring to the old one, and the original stays visible.
- **Attachments** are limited to text references (for example "photo of paper ticket kept in the shift folder") at this stage. File uploads would be a later decision.
- The Centre's queues are: Open, Mine, Investigating, Recurred, Auto-cleared, plus filters by code, station, date and origin.

---

### 7.5 Accepted direct payment (annotation, Phase 6D reliability)

At some counters (Gelato, category 41 by default: `kitchen.exceptions.direct_payment_category_ids`) the cashier may take payment without a separate Send Order. A `TXN_EXPECTED_NOT_OBSERVED` or `TXN_PROBABLE_NOT_OBSERVED` finding is annotated **"Consistent with accepted direct payment"** (inferred) when its item's category at the time is configured, the bill was observed closed, and no kitchen send is recorded on the bill at or after the item was keyed. The annotation is computed when the page or report is read; it stores nothing, never resolves, clears, excludes or re-codes the finding, and is not a printer failure. Modifiers such as T.Skip are not evidence. The Missing Kitchen Records report shows it in a Context column and in the card "Of which: accepted direct payment pattern" (Q6d), a subset of Q6. See [phase6d-privacy-p8.md](phase6d-privacy-p8.md), section 6.

### 7.6 Verification pending while kitchen records arrive late (Phase 6E.4B)

On Christmas Day a 7-minute stall of the kitchen-record writer (replayed) raised 77 temporary missing-record alerts on 12 bills, all of which cleared when the records arrived. The check now tells these conditions apart:

| Condition | Evidence | What the manager sees |
|---|---|---|
| One item without a kitchen record while records for other orders keep arriving | Normal traffic, grace period passed | `TXN_EXPECTED_NOT_OBSERVED` (or probable / possible), after the 5-minute grace period, as before |
| Kitchen records late for all orders | Linked records read later than their sales lines (lag), or no kitchen record read while orders continued on two or more bills (silence). Silence alone in a quiet period proves nothing | One `COL_KITCHEN_STREAM_DELAYED` warning listing the item lines awaiting verification and the time each will be raised. No per-item alert |
| A genuine send failure during that delay | Still no record after grace + the measured delay, capped at 15 minutes (`stream_delay_escalation_seconds`) | The item is raised as missing with the note that records were arriving late at the time, so it is never hidden for more than about 20 minutes |
| Collector stopped, Quinos unreachable or portal database error | No successful cycle | Coverage gap, shown as a monitoring interruption; no missing-record finding inside it |
| Collector paused by configuration | `kitchen.collector.enabled` off | "Paused by configuration" on System Health. Recorded as an information-level `COL_COVERAGE_GAP` titled "Monitoring paused by configuration", never as an outage |
| Records read after an interruption (catch-up) | Stored as observed late | Assessed as retrospective; never held as a live delay. The investigation says "records from then were collected afterwards, not live" |

The pending state is held, never cleared: a finding already open or being worked keeps its status. The warning clears by itself when the delay ends. While the delay lasts it stays open, even when no item is waiting at that moment ("no item awaiting verification now"), so one delay gives one warning. The Investigation summary shows "Verification pending" with the count and the time the lines will be raised, and lines awaiting verification are not counted as missing.

### 7.6a Staff observations (Phase 6E.4B.1)

Exception, incident and Order Investigation pages have a "Staff observations" section: what staff said about a bill (ticket received, ticket not received, communicated verbally, reprint requested, already preparing, already served, unable to verify), with item, kitchen order, station and an optional note. Observations are append-only statements with evidence class `human_reported`, stored in `kitchen_staff_observations`, never in findings. They change no status, version, work item, recovery or Quinos record; conflicting reports stay visible and marked; a closure made from a page opened before a newer report is refused. Recording needs `kitchen.exceptions.work`, or being the reporter of that incident (limited to their stations). See [phase6e4b1-incident-memory.md](phase6e4b1-incident-memory.md), section 4.

### 7.7 Monitoring interruptions (Phase 6E.4B)

System Health lists every monitoring interruption, current or recovered, however old, with a search by date, state (current or recovered) and minimum length, 10 per page. Each shows its start, end, length and recorded cause (collector stopped, Quinos unreachable, portal database error, collector not running, paused by configuration, cause not recorded). One `COL_COVERAGE_GAP` per interruption, never one per check. A current interruption is shown as current on every page that reports coverage. An intentional pause is listed as a pause (information severity), never as an outage.

## 8. Manual incident reporting

Staff report what they saw, such as "Table B05 says their Nasi Goreng never came", even when no system exception exists.

| Field | Required | Notes |
|---|---|---|
| Reported by, reported at | yes (automatic) | The portal user and time |
| Incident time | yes | An estimate. Stored as a window (from–to). |
| Category | yes | `missing_item`, `late_item`, `wrong_item`, `duplicate_prepared`, `wrong_station`, `paper_ticket_missing`, `paper_ticket_unreadable`, `printer_fault`, `screen_fault`, `other` |
| Table, bill, item, station | at least one | Picked from search results where possible, otherwise free text |
| Description | yes | Free text. Stored as a `staff_statement` finding. |
| Who else was involved | no | Free text: names as given. No employee PINs or cards are ever involved. |

On saving, the incident becomes an exception with origin `manual`, status Open. The system then **suggests** related records, without linking them automatically: matching bills and lines in the incident window, existing exceptions on them, and coverage gaps. The person accepts or rejects each suggestion, and accepted links become findings with source `staff_statement` plus the record reference.

Incidents follow the same lifecycle, notes, assignment, resolution reasons and audit as system exceptions.

---

## 9. Data access for investigations

### 9.1 Local snapshots first

| Need | Answered from |
|---|---|
| Bills, lines, quantities, voids, transfers, tables | `kitchen_bill_snapshots`, `kitchen_bill_history`, `kitchen_sales_line_snapshots`, `kitchen_sales_line_history`, `kitchen_activity_events` |
| Kitchen records, including those Quinos deleted | `kitchen_source_orders`, `kitchen_source_lines` |
| Routing at send time | `kitchen_item_routing_snapshots`, `kitchen_printer_snapshots`, `kitchen_terminal_snapshots` |
| Coverage | `kitchen_coverage_periods` |
| Clocks | `kitchen_terminal_clocks` |

Local indexes support every search key in section 3.1. Searches are paginated and need a date range, except for direct id lookups.

### 9.2 Bounded live Quinos lookup

A live lookup is only for records **outside coverage**, for example a bill from before the collector started. It is an explicit button with permission `kitchen.investigation.liveLookup`.

- It is limited to **one bill** (by PK, or by `sales_id` for its lines) and the kitchen orders known to reference it. Kitchen orders have no index on `salesId` **[Local]**, so they are searched only inside a bounded id range estimated from the snapshots, never by full scan.
- It uses the same read-only connection, the same column exclusions, and the MySQL 5.0 constraints of [performance-and-safety.md](performance-and-safety.md).
- Rate limit: 10 lookups per user per hour. Range or multi-bill lookups are not offered.
- Results are labelled **"Live Quinos lookup at <time>, outside monitoring coverage"**. They are stored as findings with `source_kind = quinos_live_lookup` and **do not** extend coverage. Kitchen records may already have been deleted by Quinos, so their absence is reported as Outside coverage, never as Not observed.
- **Not available in Phase 0.** In later phases it stays off until production check P7 confirms the query costs.

---

## 10. Coverage

`kitchen_coverage_periods` records, per stream, the time spans in which the collector was running successfully, with a lag below the grace period. Gaps are recorded with their cause (`collector_disabled`, `quinos_unreachable`, `deploy`, `unknown`).

- The transaction check evaluates only lines inside coverage ([order-integrity.md](order-integrity.md), section 3.1).
- The investigation page shows a coverage strip for the bill's time span. From Phase 6E.4B the summary also names any interruption in that span (times, length, cause) and says that records from then were collected afterwards, not live.
- Gaps of any age stay visible in the System Health interruption history (section 7.7).
- A kitchen record that Quinos could have deleted before first observation (bumped and older than 7 days at first sight) is outside coverage.
- Routing before the first configuration snapshot is **Unavailable**. Back-office save times from the activity log can be shown as context, but they do not show what changed.

---

## 11. Optional future: Windows Printer Monitor

**Not part of any current phase.** It would need a separate approval, because it is a new production component installed on Windows PCs and it needs a Windows logging setting changed.

### 11.1 Purpose

To add evidence the portal cannot otherwise see: whether a print job reached the Windows spooler and the printer port, and the queue and printer state around an incident.

### 11.2 Possible design

| Aspect | Proposal |
|---|---|
| Where | A small read-only agent on each Windows PC that hosts a kitchen printer queue. Locally the Quinos printer paths are Windows queue names such as `EPSON TM-T82 Kitchen` **[Local]**, so jobs pass through the local spooler of the printing terminal. Production is **[Prod?]**. |
| Sources | The Windows event log `Microsoft-Windows-PrintService/Operational`, which must first be **enabled** (it is off by default): event 307 (document printed, meaning sent to the port), plus job failure and deletion events. Queue and job state via WMI (`Win32_PrintJob`, `Win32_Printer` `PrinterStatus` / `DetectedErrorState`). Spooler service state. |
| Transport | Outbound HTTPS only, to an authenticated portal endpoint with a per-agent token. No inbound port on the POS PCs. |
| Data | Printer queue name, job id, document name, owner, size, time, status. No document contents. |
| Storage | `kitchen_printer_monitor_events` (future table; not in the ER diagram). Findings with `source_kind = printer_monitor`. |

### 11.3 Limits (to be stated on the page)

- Event 307 means the spooler handed the job to the port. It is **not** proof that paper came out.
- Raw ESC/POS printers often report no paper-out or cover-open state through Windows, so "no error" is not "printed".
- Whether Quinos' Java printing produces normal spooler jobs, and what document names it uses, must be checked before any design work.
- The Windows logging change and the agent installation are changes to production PCs, made only with approval and outside trading hours. Quinos and its printer settings are not touched.

---

## 12. What this document does not change

- Gates G1–G3 and every production safety requirement in [performance-and-safety.md](performance-and-safety.md) stay in force.
- No deployment, migration, printer configuration change or continuous production polling in Phase 0.
- The existing reports, the Report Cache and Recipe Studio are untouched.
