# Workflow and statuses

Status: **Phase 0, design.** Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

Workflow is tracked **per station work item**: one source kitchen line at one station (see [station-routing.md](station-routing.md), section 4). An item routed to two stations has two independent workflows.

All workflow data is stored in `db_gfs_dashboard` (`kitchen_work_items`, `kitchen_work_item_events`). **Nothing is written back to Quinos**: no acknowledgement, no completion, no cancellation, no bump.

---

## 1. Two separate status axes

| Axis | Owner | Values | Changes when |
|---|---|---|---|
| **Local status** (`status`) | Portal staff and portal rules | The nine statuses in section 2 | Staff act on a screen, or a cancellation rule applies |
| **Source status** (`source_status`) | Quinos, as observed | Section 3 | The collector sees a Quinos change |

Source changes **never move the local status forward**. A bump on a Quinos screen does not make a portal item Ready. Source changes can only reduce work: a cancellation or a quantity reduction, under the rules in section 4. Both axes are shown on the screen.

---

## 2. Local statuses

| # | Status | Meaning | Set by |
|---|---|---|---|
| 1 | **Detected** | The collector observed the kitchen line and routed it to this station | collector |
| 2 | **Awaiting Display** | Not yet shown on a screen of this station: the display time (`display`, created + prepTime) is in the future, or no screen of the station is online (heartbeat older than 60 s) | system |
| 3 | **Pending Acknowledgement** | Delivered to at least one station screen (the screen confirmed it received it), not yet acknowledged | system |
| 4 | **Acknowledged** | A staff member at the station has accepted the item | staff |
| 5 | **Preparing** | Work started | staff |
| 6 | **Ready** | Finished at the station, waiting at the pass | staff |
| 7 | **Collected** | Picked up from the pass by a runner or the expo | staff (expo or runner) |
| 8 | **Served** | Delivered to the guest | staff (runner or expo) |
| 9 | **Cancelled** | No longer to be made. This status ends the workflow. | rule (section 4) or supervisor |

### 2.1 Transitions

```mermaid
stateDiagram-v2
    [*] --> Detected
    Detected --> AwaitingDisplay : display time in future / no screen online
    Detected --> PendingAck : delivered to screen
    AwaitingDisplay --> PendingAck : delivered to screen
    PendingAck --> Acknowledged : staff
    Acknowledged --> Preparing : staff
    PendingAck --> Preparing : staff (skip allowed per station)
    Preparing --> Ready : staff
    Acknowledged --> Ready : staff (skip allowed per station)
    Ready --> Collected : expo / runner
    Collected --> Served : runner
    Ready --> Served : runner (no pass step)

    Detected --> Cancelled : full void before ack
    AwaitingDisplay --> Cancelled : full void before ack
    PendingAck --> Cancelled : full void before ack
    Acknowledged --> Cancelled : void confirmed by station
    Preparing --> Cancelled : void confirmed by station
    Cancelled --> [*]
    Served --> [*]
```

Rules:

- **Skips** (for example Pending → Preparing) are allowed per station configuration, and each skipped step is recorded with the same timestamp.
- **Undo** of the last staff step is allowed for 2 minutes by the same user, or later by a supervisor. Every undo is an event with a reason. Ready, Collected and Served can be undone; Cancelled can be undone only by a supervisor.
- Each transition writes one row to `kitchen_work_item_events`, with the actor, time, previous status and reason. Updates use an optimistic lock (`version`), so two screens cannot both apply a transition. The second one sees the new state.
- Timings (acknowledgement, preparation, ready to served) are measured from the **portal** clock. The Quinos `created` time is shown for reference only, because terminal clocks can drift.

**As implemented (Phase 3, [phase3-implementation.md](phase3-implementation.md), sections 2–4):**

- Only **Acknowledged** is a staff step. A work item (one per kitchen line per station) stores `pending` or `acknowledged`; Preparing, Ready, Collected and Served are not built.
- **Detected** is the work item's creation. **Awaiting Display** is not stored: an item whose display eligibility (`eligible_at`) is in the future is shown as *scheduled*. **Pending Acknowledgement** starts at display eligibility, not at delivery to a screen. Delivery is not recorded; a cache-only heartbeat shows whether a station screen is connected.
- **Cancelled** is derived at read time from Quinos void evidence (`voidQuantity`, voided bill), so a later un-void is reflected. A fully cancelled item cannot be acknowledged.
- Acknowledgement is a conditional update of the pending row (first staff member wins, repeated requests are idempotent), not an optimistic-lock version. Each acknowledgement writes one `kitchen_work_item_events` row with the actor, station, request id and a source snapshot.
- Timing is measured on the portal clock from display eligibility = first observed + (Quinos `display` − `created`). Items first seen outside monitoring coverage, or with no send time, get no threshold.
- Overdue acknowledgement raises `WF_ACK_OVERDUE` in the Exception Centre (one per send and station).

---

## 3. Source status

The source status is shown as a badge. It is stored on the work item, and its history is kept in events.

| Value | Source evidence |
|---|---|
| `open` | `completed IS NULL` and the order is not bumped |
| `quinos_line_bumped` | `completed` is set on a Quinos screen |
| `quinos_order_bumped` | `bumped = 1`. Without an expo printer Quinos sets this at creation **[Code]**, so it carries no meaning there. |
| `removed_by_quinos` | Observed before, now gone (cleanup) |
| `partially_voided` | The linked sales line's `voidQuantity` > 0, and the effective quantity is still > 0 |
| `fully_voided` | Effective quantity = 0 |
| `bill_voided` | The bill has `voidCheck = 1` |
| `moved` | The linked sales line now belongs to a different bill (a transfer or merge). The current table is shown. |
| `unverified` | No sales-line link, or only a low-confidence one. Voids cannot be detected. |

---

## 4. Cancellations and quantity changes

### 4.1 Effective quantity

`quantity_effective = salesLine.quantity − salesLine.voidQuantity`, taken from the **linked** sales line on every collector cycle. This uses Quinos' own recorded `voidQuantity` on a stable sales-line id **[Code] [Local]**. The negative void line that Quinos adds is evidence only; it is never subtracted a second time.

Without a reliable link, the quantity stays as sent and the item is marked `unverified` and `needs_review`. **The portal does not guess.**

### 4.2 Matrix

| Event | Before acknowledgement (Detected / Awaiting / Pending) | After Acknowledged or Preparing | After Ready / Collected / Served |
|---|---|---|---|
| **Full item void** (effective quantity 0) | Automatically **Cancelled** by the system. The screen shows it struck through with "VOID" for 60 s. | Stays in its status with a red **"VOID: STOP"** alert. Becomes **Cancelled** only when station staff confirm the alert (the confirmation is recorded). | No status change. Marked `voided_after_ready` and raises `WF_VOID_AFTER_COMPLETION` for a supervisor (waste or comp review). |
| **Partial void** (effective quantity reduced, still > 0) | The quantity is updated and shown as "3 → 2" until it is seen. The status is unchanged. | The quantity is updated with an amber **"QTY CHANGED 3 → 2"** alert that staff must confirm | The quantity history is recorded and `WF_VOID_AFTER_COMPLETION` (partial) raised |
| **Modifier void** (a child sales line voided) | The modifier is shown struck through, if the child line is linked exactly (section 4.3) | The same, plus an alert that must be confirmed | Recorded, plus a supervisor exception |
| **Whole-bill void** (`voidCheck`) | Every work item on the bill follows the full-void column. `TXN_BILL_VOIDED_OPEN_WORK` is raised for any item still open. | Same | Same |
| **Negative kitchen line** (Quinos' void send) | Never a new work item. It is linked to the void sales line as evidence. If it cannot be tied to an original line, `TXN_KITCHEN_LINE_UNLINKED` is raised. | Same | Same |
| **Supervisor cancel** (for example the guest left) | Allowed, with a reason, at any status before Served | Same | Not allowed; a correction note is used instead |

A void on a line routed to several stations applies to **each** station's work item, independently, under the column for that item's status.

### 4.3 When the relationship is not exact

Here the portal **creates an exception instead of acting**:

| Situation | Exception |
|---|---|
| The work item has no link or only a low-confidence link, and the bill shows voids | `WF_VOID_UNATTRIBUTED` |
| The voided modifier description appears more than once on the parent (for example two "Extra Cheese") | `WF_MODIFIER_AMBIGUOUS` |
| The `modifiers` text was truncated at 255 characters and the voided modifier is beyond the cut | `WF_MODIFIER_TRUNCATED` |
| The sales line disappeared (`presence = removed`) without a transfer or merge event | `TXN_SOURCE_REMOVED_UNEXPECTEDLY` |
| The quantity rose on an already-sent line (not expected by code; not verified) | `WF_QUANTITY_INCREASED` |

Exceptions appear in the Exception Management Centre ([exception-management.md](exception-management.md)), and the work item carries `needs_review` until a supervisor resolves them. Work-item status events also appear on the Order Investigation timeline as **confirmed** portal records.

### 4.4 Removed by Quinos is not cancelled

`removed_by_quinos` changes nothing locally. Quinos deletes bumped orders after 7 days ([quinos-integration.md](quinos-integration.md), section 6), and the local item keeps its status and history.

---

## 5. Observed behaviour still to verify

The following come from code and need the operator test in [production-verification.md](production-verification.md) (tests T5–T9): the negative kitchen line on a void, partial voids, a modifier void, a void after the line was bumped in Quinos, and transfers after sending. Locally there were no item voids after KDS activation **[Local]**.
