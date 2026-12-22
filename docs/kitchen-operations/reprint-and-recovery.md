# Reprint and recovery tickets

Status: **Phase 0 options; Phase 5 built locally (awaiting review), see [phase5-implementation.md](phase5-implementation.md). No physical printing is enabled, and none is automatic in any phase.** Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

A recovery ticket is a **duplicate** paper ticket that a staff member deliberately prints when the original is lost, unreadable or went to the wrong place. It never replaces the normal Quinos paper flow, and it is never printed by the collector or the integrity engine.

---

## 1. Quinos' own reprint

| Aspect | Behaviour |
|---|---|
| Entry point | `SalesService.reprintOrder(sales, line, employee, String, boolean)`, from the POS order screen **[Code]** |
| Permission | POS button permission `REPRINT_ORDER` (`ButtonSettingService`) **[Code]** |
| Scope | One line and its children, or the whole bill **[Code]** |
| Where it prints | The terminal's printers 1–10, matched by item Printer 1–6 (the normal paper routing), through `OrderPrinterService.print` with the reprint flag **[Code]** |
| Marking | A `*** REPRINT ***` header **[Code]** |
| Kitchen records | **None created** **[Code]** |
| Audit | Activity log `Reprint order 1 <item>` with `salesId` and terminal, for example salesId 184840 at `DESKTOP-5UKMNV6` **[Local]** |

The Quinos reprint is the **first choice** for a lost ticket. It uses the configured printer, the paper routing staff already know, and Quinos' own permission and audit. The portal can **detect** the request (activity events of type `reprint_order`) and show "reprint requested in Quinos at 12:41 from DESKTOP-5UKMNV6" on the work item and on the Order Investigation timeline. It cannot start it. The activity entry shows that a reprint was **requested**, not that paper came out: Quinos records no print result **[Code]**.

### 1.1 Captured ticket format [Local]

The installation folder holds ESC/POS spool captures named after printers (`KITCHEN PRINTER`, `KITCHEN 1 PRINTER`, `Checker Printer`, `Order Printer`, `Kitchen Resto Printer`, …). With control codes stripped, a kitchen ticket reads:

```
KITCHEN PRINTER              Inv# 000513
TBL 26
Pax:2                             Quinos
----------------------------------------
1   Paket Test
    1 Nasi Putih
    2 Ayam Goreng Pa
    ket Seekor
 ** Printed Apr 26, 2019 4:50:22 PM **
```

The layout is the printer name, then `Inv#` / `Ord#`, the table, pax and employee, a 40-column rule, the quantity and item (wrapped), indented modifiers or children, and a printed timestamp.

---

**As implemented (Phase 5).** Method A, the Quinos reprint, is recorded, not invoked. After a supervisor authorises it, a staff member releases it with a statement saying who presses Reprint at which terminal (`released_for_quinos_reprint`, human reported). A collected `reprint_order` activity entry on the bill can then be linked as system evidence. Neither proves paper came out ([phase5-implementation.md](phase5-implementation.md), section 3.1).

---

## 2. Portal recovery-ticket options [Design]

| Option | How | Reaches the kitchen printer? | Assessment |
|---|---|---|---|
| **A. Quinos reprint** (operator at the POS) | The portal shows the work item with a prompt: "Reprint from POS: bill 185028, table B05" | Yes, via Quinos | **Preferred.** No new printing path. |
| **B. Browser thermal print** | A new view on the existing `layouts/thermal.blade.php` pattern (as used by `print.receipt`), printed from the station screen's PC to a printer installed on that PC | Only if the station PC has the printer installed | **Recommended portal option.** It adds no network path from the server to the printers. |
| C. Raw ESC/POS from the server | The existing `PrintController::sendCut` pattern: `fsockopen(ip, 9100)` to a `printer_stations` entry | Only if the kitchen printer is network-attached and reachable from the Docker host | **Not recommended initially.** Locally the Quinos printer paths are **Windows queue names** (`EPSON TM-T82 Kitchen`, `ppizza`, `Pcake`), not IP addresses **[Local]**. Reachability from the server is **[Prod?]**. It also sends output straight from the server without a person at the printer. |

Option C would only be considered after a separate approval, a network check, and a test on a non-production printer. **No option prints automatically.**

---

**As implemented (Phase 5).** Option B is built as a standalone 58 mm / 80 mm HTML thermal document, frozen at authorisation. With `KITCHEN_RECOVERY_PHYSICAL_PRINTING` off (default) the handoff is simulated. When it is on (after a supervised acceptance), a person opens the browser print dialog after the handoff is recorded. Option C (server ESC/POS) is not built ([phase5-implementation.md](phase5-implementation.md), sections 3.2 and 7).

---

## 3. Required controls (every portal option)

| Control | Rule |
|---|---|
| Permission | A new route permission (for example `kitchen.recovery.print`), granted explicitly per staff user in Security Permissions. **It is never assigned automatically.** |
| Confirmation | A two-step dialog that shows the exact ticket preview, the station and the target printer |
| Reason | Required. A code (`lost`, `illegible`, `wrong_station`, `printer_jam`, `other`), plus text when `other` |
| Station-specific content | Only the lines of **that station's** work items for the order, with modifiers. Other stations' items are not included. |
| Original reference | The Quinos kitchen order id, bill id at send and current bill id, the order number, the table at send and current table, the sent time, and the sender |
| Duplicate marking | A header **`*** RECOVERY COPY – NOT A NEW ORDER ***`** and `Copy #n` at the top and bottom, distinct from Quinos' `*** REPRINT ***` |
| Void awareness | Voided quantities are shown as `VOID` and fully voided lines are excluded. If the work item is `needs_review`, printing is blocked until a supervisor resolves it. |
| Rate limit | One copy per work-item set per 2 minutes. Further copies need a supervisor. |
| Audit | A `kitchen_reprint_requests` row (requester, reason, preview snapshot, channel, printer, copy number, status) plus a `staff_audit_logs` entry. The work item's timeline and the Order Investigation timeline show it. |
| Result wording | Status `sent` means the portal handed the ticket to the browser print dialog or the printer socket. It is **never** shown as "printed". Physical output is confirmed only by a staff statement ("copy received at the station"), recorded as such. |
| No Quinos write | Nothing is recorded in Quinos. A portal recovery copy is invisible to Quinos reports. |

**As implemented (Phase 5)**, with the changes in [phase5-implementation.md](phase5-implementation.md), section 12:

- six permissions (`kitchen.recovery.view`, `.request`, `.review`, `.authorise`, `.handoff`, `.confirm`), never assigned in code;
- the header `REPRINT / DUPLICATE · NOT A NEW ORDER` on every page with the attempt reference;
- cancelled lines, unconfirmed cancellation notices and review flags **block** a request;
- overlap refusal and explicit repeat authorisation instead of a time-based limit. *Phase 5A refinement:* the **two-minute limit is restored** on top of them. Within 120 s of the last copy of any selected line, a request is refused (`cooldown`). A supervisor with `kitchen.recovery.override` may override it with a reason; the override is audited and reviewed, and is never self-authorised ([phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 13.5);
- case, attempt, line and event tables instead of `kitchen_reprint_requests`;
- statuses that never call a handoff "printed". A physical receipt is a named staff statement;
- *Phase 5A refinement:* the request can also be started from a Live Monitor card and is shown in the station history, for holders of `kitchen.recovery.view`. These are links to the Recovery Centre, never a print shortcut (section 13.2 of the acceptance report).

### 3.1 Recovery ticket template [Design]

```
*** RECOVERY COPY – NOT A NEW ORDER ***
Station: WOK              Copy #1
Ord# 0412   Inv# 000513   KO# 347
TBL B05 (sent: B07)       Pax 2
Sent 13:42:20 by Widya
----------------------------------------
1   Carnivore Pizza
    - Mushroom
    ~ Well done
2   Nasi Goreng            (VOID 1 -> 1)
----------------------------------------
Reason: lost
Printed 13:55:02 by <portal user>
*** RECOVERY COPY – NOT A NEW ORDER ***
```

The width is 40 columns, matching the captured tickets. The text is plain ASCII. Characters outside latin1 are transliterated so they print correctly on code page 437/858 printers.

---

## 4. Out of scope

- Any automatic reprint: on an integrity exception, a timeout, or a printer error.
- Printing to Quinos printers by changing Quinos printer settings.
- Bumper prints (`bumperPrinter_id`). These are Quinos screen features and are not reproduced.
