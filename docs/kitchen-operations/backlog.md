# Kitchen Operations: deferred items (backlog)

Recorded in the Phase 5A refinements (2026-12-23). These three items are **designed but deliberately not built**. Nothing in Phases 1–5A depends on them. Each entry gives the reason it was deferred, a proposed owner, what it depends on, and the acceptance requirements a future phase must meet before it is accepted.

Ownership is proposed by role, not by person. The user confirms or changes it when the item is scheduled.

| Item | Design reference | Decision owner (proposed) | Build and test | Earliest phase (proposed) |
|---|---|---|---|---|
| [Exception merge and split](#1-exception-merge-and-split) | [exception-management.md](exception-management.md), 7.3 | Operations manager | Development, then an acceptance review by a kitchen supervisor | After Phase 6, when real exception volumes are known |
| [`kitchen_station_categories`](#2-kitchen_station_categories) | [database-design.md](database-design.md), 2.1; [station-routing.md](station-routing.md) | Kitchen manager, with the Quinos administrator | Development | After production gate G2 (the routing evidence) |
| [Manual station re-routing](#3-manual-station-re-routing) | [station-routing.md](station-routing.md), 4 | Kitchen manager | Development, then an acceptance review by a kitchen supervisor | After Phase 6, before any station becomes paperless |

Rules that apply to all three:

- No Quinos write, no change to Quinos printers or terminals, and no printing. Paper stays the production system.
- A new permission is never assigned automatically. Only the simulator's synthetic accounts receive it.
- Every staff action needs a mandatory reason, an idempotent request id, an optimistic version check (a stale request gets 409), an event in the module's own event table and a `staff_audit_logs` row.
- Every schema change is a new guarded kitchen migration (`KitchenMigrationGuard`), run by hand with `--pretend` first, with identifiers of at most 64 characters. A migration that has already run is never edited.
- MariaDB concurrency evidence comes from the fail-closed harness on the disposable database, with approval first.

---

## 1. Exception merge and split

**What it is.** A supervisor merges two exceptions that describe the same real problem, or splits one that turned out to be two problems. The observations follow ([exception-management.md](exception-management.md), 7.3).

**Why it was deferred.** The common cases are already handled without staff action. Fingerprint deduplication keeps one exception per subject. `BURST`, `ROUTING_CAUSE` and `MONITOR_CAUSE` group many exceptions with one cause. Merging by hand without real production volumes would mean designing for a problem that has not been observed. The column `kitchen_exceptions.merged_into_id` exists since Phase 1A; no action uses it.

**Depends on:** Phase 1A exception workflow (versions, events, notes, decisions); the Phase 5 recovery links on exceptions; production exception volumes (Phase 6 pilot).

**Acceptance requirements:**

1. A new permission `kitchen.exceptions.merge`, separate from `kitchen.exceptions.decide`.
2. **Merge.**
   - Only open exceptions can be merged. A closed one is reopened first, through the existing flow.
   - The child becomes read-only with status `merged`, and points to its target. The child's findings, observations, notes, subjects and history stay where they are and remain visible from the target.
   - A later observation of the child's fingerprint is recorded on the target. No new exception is created and the child is not reopened.
   - Recovery attempts linked to the child are listed on the target. Merging never changes a recovery attempt.
   - Merging exceptions of different codes, bills or stations needs an explicit confirmation besides the reason.
3. **Split.**
   - A split moves chosen subjects and observations into a new exception, of the same code or a code the supervisor chooses from the catalogue.
   - Both exceptions keep a link to each other. A split can undo a merge.
4. Reports and counts count each real problem once: a merged child is not counted separately.
5. Two supervisors merging or splitting the same exceptions at the same time: exactly one action applies, the other gets 409. MariaDB evidence is required.
6. Tests cover recurrence after a merge, a merge with linked recovery, undo by split, the permissions and the audit trail.

---

## 2. `kitchen_station_categories`

**What it is.** An optional mapping from a Quinos category to the station expected to prepare items of that category, for **items that have no printer** ([database-design.md](database-design.md), 2.1).

**Why it was deferred.** Items with no printer are reported (`CFG_NO_PRINTER_NOT_EXCLUDED`) and can be excluded with no-preparation rules (Phase 3). Without a kitchen record, no work item can exist anyway. The mapping would only say *which station should have known*, and that needs the production routing evidence of gate G2 first. Category names have been collected since Phase 4, so the data dependency is met.

**Depends on:** gate G2 (production routing and printer evidence); Phase 2 station management (drafts, versions, `valid_from` / `valid_to`); Phase 3 no-preparation category rules.

**Acceptance requirements:**

1. It is an **expectation only**. It never creates a work item, never routes a line that has a printer, and never overrides a printer assignment. Where a category mapping and a printer assignment disagree, the printer wins and the conflict is reported.
2. Versioned like station printers: draft, review, apply (`valid_from`), end (`valid_to`), never deleted. A line is judged by the mapping in force at its send time.
3. Managed under the existing `kitchen.stations.manage` permission, or a new one if the user prefers. Every change is in `kitchen_station_events` and `staff_audit_logs`.
4. Configuration findings name the expected station, for example "no printer; category Dessert is expected at PASTRY". The finding's evidence class is `rule`, never `confirmed`.
5. A category with a no-preparation rule is not mapped. The rule wins, and the conflict is shown.
6. Tests cover the versioning, the conflict with a printer, the no-preparation interaction and the guarded migration.

---

## 3. Manual station re-routing

**What it is.** An explicit, audited action that moves existing work to another station after a mapping change or a mistake ([station-routing.md](station-routing.md), 4). Today a work item never moves: a remap applies to new lines only.

**Why it was deferred.** Phase 3 had no work items to re-route. Since then, recovery has been designed never to redirect (a copy goes to the station of the send), so nothing depends on re-routing. Re-routing touches progress, cancellation notices, recovery and the new per-item workflow mode at once. It should be designed against real pilot use, not guessed.

**Depends on:** Phase 4 progress and corrections; Phase 5 recovery; the Phase 5A per-item workflow mode; the Phase 6 pilot.

**Acceptance requirements:**

1. A new permission `kitchen.monitor.reroute`, separate from `kitchen.monitor.correct`.
2. Re-routing ends the original work item with a final status `rerouted` and creates a new work item at the target station that refers back to it. The original keeps its whole history: acknowledgement, progress, timings and events.
3. **Progress is never carried over silently.**
   - By default the new item starts pending.
   - Carrying over acknowledged or prepared quantities is a separate, explicit choice with its own reason.
4. The new item's workflow mode is the target station's setting **at re-route time**, with its own basis value. The original item keeps its recorded mode. Nothing is inferred for items whose mode was not recorded.
5. **Refusals.**
   - Cancelled or voided quantities are never re-routed.
   - An item in an active recovery attempt (requested, authorised or handed off with outcome pending) is not re-routed; the attempt is closed first.
   - A stale version gets 409.
6. Exceptions follow the new station.
   - An unacknowledged-order exception (`WF_ACK_OVERDUE`) at the old station clears with the reason "re-routed".
   - The new station's overdue clock starts at re-route time and is labelled as such.
7. No reprint and no Quinos change. The new station sees the item on the monitor only, and the action reminds the supervisor to tell the station in person.
8. Both stations' workflow history shows the re-route. MariaDB evidence is required for two supervisors re-routing the same item at the same time.
