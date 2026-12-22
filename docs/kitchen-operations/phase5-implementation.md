# Phase 5 implementation: Recovery Management Centre

Status: **built locally, awaiting review. Not committed, not deployed.** Development only: no production Quinos connection, no Quinos write, no printer, spooler, driver or terminal change, no print job sent anywhere. Automatic feature flags stay off. Production gates G1–G3 stay open. Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

Phase 5 lets staff recover a missing or unusable kitchen ticket under supervisor control. There are two methods: a Quinos native reprint that staff perform and the portal records, and a GFS Portal recovery ticket rendered as a thermal document. A recovery never creates a Quinos order, never changes preparation quantities or progress, never redirects work to another station and never resolves an exception by itself.

| | |
|---|---|
| Baseline | 697 tests (696 passed, 1 optional skip) |
| After Phase 5 | **726 tests: 725 passed, 1 optional skip** (7630 assertions, 175 s), after the review changes and the MariaDB deadlock fix of 2026-12-22. `RecoveryCentreTest` adds 29 tests. |
| Simulation | `kitchen:simulate verify`: **97 checks, 0 failed**, 14.5 s (Phase 4: 72). Recovery scenarios S23–S30 add 25 checks. |
| Asset build | `npm run build` passes. `public/hot` is untouched. |
| Local migration | `2026_12_27_000001_create_kitchen_recovery_tables`, batch 23. Row counts of every existing table are unchanged. |

---

## 1. Phase 4 acceptance refinements

### 1.1 Evidence basis of workflow findings

`WorkflowChecker` now separates findings by the evidence they rest on:

| Basis | Codes | During a collector outage |
|---|---|---|
| **Current Quinos evidence** (`SOURCE_CODES`) | `TXN_VOID_AFTER_SEND`, `WF_VOID_AFTER_PREP_START`, `WF_PROGRESS_QUANTITY_INCONSISTENT`, `WF_VOID_UNATTRIBUTED` | **Suspended.** They are neither raised nor cleared, because the subject is not re-evaluated. A missing cancellation or a restored quantity may simply not have been collected yet. |
| **Confirmed local records** (`LOCAL_CODES`) | `WF_CANCEL_NOTICE_UNACKNOWLEDGED`, `WF_PREP_OVERDUE`, `WF_SOURCE_IDENTITY_UNCERTAIN` | Evaluated as usual. They rest on a notice already observed, a recorded preparation start or a review flag. |

- Every detection carries an `EVIDENCE_BASIS` finding: `quinos_snapshot` for source codes, `portal_record` for local codes.
- The check result reports `source_evidence: current|stale` and the list of `suspended` codes.
- "Stale" means the global collector's `last_success_at` is older than `kitchen.collector.coverage_max_lag_seconds` (300 s). This is the same rule as the monitor's stale-data banner (`WorkflowChecker::sourceStale`).
- While the source is stale, the Exception Centre list and detail pages mark open source-based findings **"Provisional: Quinos evidence not current"** (`<x-kitchen.provisional>`).
- An outage changes no notice and no progress. Cancellation notices already observed and recorded preparation progress are kept as they are.
- Test: `test_workflow_findings_that_need_current_quinos_evidence_are_suspended_during_an_outage`.

### 1.2 Preparation tracking per station

The `monitor.track_preparation` setting can be overridden per station (as before). The settings page now shows each 0/1 switch as a labelled select ("Track preparation (Preparing, Ready)" or "Acknowledgement only"), both system-wide and per station. An acknowledgement-only station shows an "Acknowledgement only" chip on its cards, and its Start and Ready actions answer `not_tracking`.

Preparation standards stay unset: `monitor.prep_warning_seconds` and `monitor.prep_overdue_seconds` default to 0, so `WF_PREP_OVERDUE` never fires without an approved threshold.

### 1.3 Production category table in gate G1

[production-verification.md](production-verification.md) adds **P10** (`tbl_categories`): table and columns, character set, SELECT grant, row count and longest name. The roadmap's G1 work row includes it. The collector already treats a missing `tbl_categories` as reported, not fatal (Phase 4).

### 1.4 MariaDB concurrency (run 2026-12-22)

Concurrency was tested on the isolated simulation database (SQLite, section 10.3) and then on MariaDB, in the disposable database `gfs_kitchen_conc_disposable` with a restricted account (section 10.4).

- **Phase 4:** every round held.
- **Phase 5:** concurrent recovery requests **deadlocked** (23 of 24 calls). The request now serialises on the send's own row; the re-run had 0 deadlocks and 0 unexpected errors.
- **Existing data:** `.env` and `db_gundaling` were unchanged. In `db_gfs_dashboard`, only two tables changed, both written by the running application's own page activity.

### 1.5 Historical false positives

- Review flags (`needs_review`) are cleared only by an audited supervisor correction with `resolve_review` (`Preparation::correct`). The earlier work-item events stay.
- Recovery never clears a flag, and blocks any line that still has one (section 5).
- Exceptions keep their observations and findings. A condition is cleared only after its subject is re-evaluated with current evidence (section 1.1).

### 1.6 Phase 3 refinements: confirmed and remaining gaps

| Refinement | State |
|---|---|
| Rolling station-cause grouping | **Complete.** `StationCause::assign` (rolling `monitor.cause_window_minutes`, default 15) is used by both `AcknowledgementChecker` and `WorkflowChecker`. Test S21 and `test_station_alerts_group_by_a_rolling_window_not_the_clock_hour`. |
| Screen-observation semantics | **Complete.** A screen receipt (`screen_seen_at`) is stored once per item, is not an acknowledgement, adds no event and does not change the item's version. Recovery evidence does not use it. |
| Remaining gaps | Receipts are per item, not per device: several screens signed in as one account cannot be told apart. Cause grouping is per station: a fault shared by two stations (for example one printer server) shows as two causes. Neither affects recovery. Both are left for the Phase 6 review. |

---

## 2. Recovery Management Centre

| Page | Route | Permission |
|---|---|---|
| Centre: search, review / handoff / outcome queues, recent attempts | `GET /kitchen/recovery` (`kitchen.recovery`) | `kitchen.recovery.view` |
| One send at one station: evidence, line selection, preview, request form | `GET /kitchen/recovery/orders/{order}/stations/{station}` | `kitchen.recovery.view` |
| Live preview document (watermarked) | `…/preview?lines[]=…&width=58\|80` | `kitchen.recovery.view` |
| Request | `POST /kitchen/recovery/orders/{order}/stations/{station}` | `kitchen.recovery.request` and station scope |
| Attempt: lifecycle, evidence, actions, history | `GET /kitchen/recovery/attempts/{attempt}` | `kitchen.recovery.view` |
| Frozen document | `GET /kitchen/recovery/attempts/{attempt}/document?width=58\|80` | `kitchen.recovery.view` |
| Actions | `POST /kitchen/recovery/attempts/{attempt}/{action}` | each action's own permission (section 6) |

**Search.** Search covers the original bill, including a bill the send's lines were later transferred to, by collected sales-line evidence. It also covers invoice, table, order number, station and recovery reference (`RCV-000012` for a case, `RCV-000012-02` for an attempt). Searches by table, order number or station alone are bounded to `kitchen.recovery.search_days` (14).

**The send page** shows:

- the send events on the bill;
- each line's original quantity, active quantity now and recorded progress (who acknowledged, started and completed, and when);
- modifiers, paid modifier lines and instructions under their item;
- cancellation notices and transfers;
- the routing at send next to the current printer mapping;
- other stations on the same send;
- existing attempts with their status;
- related exceptions and incidents;
- observed Quinos "Reprint order" entries for the bill.

**Integration.**

- **Order Investigation** (`/kitchen/investigation/bills/{id}`) has a Recovery section: every send × station with its case and attempts, and a "Start a recovery" link.
- **Exception and incident detail** pages list attempts linked to them and offer "Start a recovery" for the related sends, with the exception pre-selected.
- **Navigation:** the menu entry "Recovery Centre" (printer icon) shows only with `kitchen.recovery.view`.
- **No fabricated incident:** a request needs no exception or incident. The link is optional ("None — not needed to request a recovery").

---

## 3. Recovery methods

The Quinos native reprint is the **preferred method** (`RecoveryService::PREFERRED_METHOD`). It is listed first and selected by default on the send page. Staff choose the portal ticket only when a reprint at the POS is not possible.

### 3.1 A. Quinos native reprint, recorded by staff (preferred)

1. A supervisor authorises it.
2. The handoff is a **release**. A staff statement says who will press Reprint at which POS terminal. The event is `released_for_quinos_reprint`, class `human_reported`, channel `quinos_pos`.
3. The portal **never invokes Quinos**.
4. When the collector later sees a Quinos activity entry `Reprint order <qty> <item>` on the case's bill (`kitchen_activity_events.event_type = reprint_order`), a supervisor can link it (`quinos_activity_linked`, class `system_observed`).

Neither the release nor the linked entry is proof that paper came out. Quinos records no print result.

### 3.2 B. GFS Portal recovery ticket

A standalone thermal document (`resources/views/kitchen/recovery/document.blade.php`) in **58 mm** (32 columns) and **80 mm** (42 columns) layouts. Every page carries:

- **REPRINT / DUPLICATE · NOT A NEW ORDER** at the top and the foot;
- the unique attempt reference and the copy number (with "REPEAT" on a repeat);
- page x/n;
- the station and the table.

The first page has the original send reference: Quinos kitchen order id, order number, send number on the bill, sent time on the POS clock, sent by, table and bill at send and now, invoice, pax and type.

Each item shows:

- the active quantity and description, with modifiers, paid modifier lines and instructions;
- "sent X · active Y (part cancelled in Quinos)";
- "recorded: S started, R ready (status)".

The last page has:

- the note "Check with the station what still has to be made. This copy does not say how many portions to cook.";
- the reason;
- requested by and when, authorised by and when;
- the destination: the station at send.

Items are split across pages (`kitchen.recovery.items_per_page`, 8).

The document is **frozen at authorisation** (`kitchen_recovery_attempts.document`) and never modified afterwards. A live preview of the current evidence carries the watermark "PREVIEW · NOT AUTHORISED · DO NOT USE".

Existing receipt printing (`print.receipt`, `layouts/thermal.blade.php`) is unchanged.

---

## 4. Lifecycle

| Status | Set by | Evidence class of the event |
|---|---|---|
| Requested | requester (`request`) | decision |
| Under review | supervisor (`review`, note required) | decision |
| Rejected | supervisor (`reject`, reason required) | decision |
| Authorised | supervisor (`authorise`); the document is frozen | decision |
| Document generated | handoff role (`generate`, 58 or 80 mm) | system observed |
| Handed off | handoff role (`handoff`): simulated, browser dialog, or Quinos reprint release | system observed (portal) or human reported (Quinos release) |
| Outcome unknown | the system after `outcome_unknown_after_minutes` via `kitchen:check`, or staff. Default 10 minutes, set by `KITCHEN_RECOVERY_OUTCOME_UNKNOWN_MINUTES` (minimum 1) | inferred (system) or human reported |
| Physical receipt reported | staff (`receipt`): a statement of at least 10 characters, recorded with their name and the time | human reported |
| Superseded | the system, when revalidation before document or handoff fails | inferred |
| Closed | supervisor (`close`, reason required) | decision |

- **Separate axes.** Recovery status is separate from acknowledgement, preparation, physical printing and exception or incident resolution; the page says so.
- **Print dialogs.** A completed browser print dialog is never recorded as printed. "Handed off" means the document was handed to the dialog or simulated.
- **Append-only history.** `kitchen_recovery_events` holds every step with actor, statement, details, request id and evidence class (`system_observed`, `inferred`, `human_reported`, `decision`). Each step also writes a `staff_audit_logs` entry (`kitchen_recovery.*`).
- **Never automatic.** Nothing is printed, retried or resolved automatically.
- **Operational recovery is a human confirmation, not a status.** When a supervisor resolves a linked exception as Recovered, the attempt gets the event `operational_recovery_confirmed` (class `human_reported`, the supervisor's statement, and who reported the receipt and when). An `exception_resolved` event (class `decision`) follows. The attempt's status stays Physical receipt reported (section 8).

---

## 5. Safety rules

The evidence (`RecoveryEvidence::assess`) is computed from application data only, on preview, on request, at authorisation and before document or handoff.

| Rule | Implementation |
|---|---|
| Scope | One send (`kitchen_source_orders` row), one station, selected top-level lines. Modifiers and instructions follow their item (`WorkItemGroups`). A line of another station or send is refused (`not_on_send`). |
| Quantities kept apart | Sent (original), active (now) and recorded progress (started, ready). The portions to cook are never inferred. |
| **Blocked** | Stale source evidence; unassigned station (`no_station`); inactive station; ambiguous routing (assignment not mapped, routing note, or routing class other than inferred); cancelled (active 0); unconfirmed cancellation notice; source conflict (`needs_review`); uncertain sales-line association (not linked, or low confidence); uncertain bill movement |
| **Supervisor review** | Preparation already recorded (started or ready > 0); current routing no longer maps the line to the original station; repeat; the kitchen record is no longer in Quinos (`source_removed`, added in Phase 5A) |
| No redirect | The destination is always the station at send (`destination_station_id`). The current routing is shown beside the historical routing, never used to choose a station. |
| Revalidation | At authorisation, evidence that changed since the request is refused (`source_changed`); the requester refreshes the preview (`refresh`), which re-captures the evidence and resets the review if one is needed. Before document or handoff, a change **supersedes** the attempt: the authorised ticket is unchanged and cannot be handed off, and a new request is needed. |
| Stale previews | The request carries the preview's evidence hash. Any change since then (Quinos row hash, work-item version, progress, cancellation, review, link, movement, station version) refuses it (`stale_preview`). |
| No silent change | The authorised document is a stored JSON snapshot. Nothing updates it. |

The evidence hash (SHA-256) covers:

- the order row hash and the station's status and version;
- for each selected line: the work-item version, status, started and ready quantities, cancellation notice, review flag, assignment, routing note, line row hash, line presence in Quinos (added in Phase 5A), active and sent quantities, sales quantity and void, link confidence, and movement state and bill;
- for each follower: its version, row hash and active quantity.

---

## 6. Authorisation and duplicate protection

| Permission | Allows |
|---|---|
| `kitchen.recovery.view` | The Centre, send, attempt and document pages |
| `kitchen.recovery.request` | Request (station scope) and refresh a request after the evidence changed |
| `kitchen.recovery.review` | Review, reject, refresh, close, link Quinos activity; acts at any station |
| `kitchen.recovery.authorise` | Authorise, reject; acts at any station |
| `kitchen.recovery.handoff` | Generate the document, hand off or release, link Quinos activity (station scope) |
| `kitchen.recovery.confirm` | Report the physical receipt or an unknown outcome (station scope) |

Resolving an exception from an attempt needs `kitchen.exceptions.decide` as well.

- **Assignment.** Permissions are granted by hand in Security Permissions; nothing assigns them in code. The simulator's synthetic accounts are the only exception.
- **Station scope.** Without review or authorise, a person acts only at stations they can view (`StationAccess::canView`).
- **Self-authorisation.** The requester cannot authorise their own request. `kitchen.recovery.allow_self_authorise` is fixed to false in `config/kitchen.php`: it is not an environment setting, so a deployment cannot switch it on.
- **Overlaps.** While an attempt for the same lines is requested, under review, authorised or document-generated, another request is refused (`overlapping`). A rejected attempt frees the lines.
- **Earlier copies.**
  - If a copy was already authorised or handed off (not superseded), a new request is refused with the earlier references (`repeat_requires_confirmation`).
  - A deliberate repeat needs `repeat`, a reason different from the earlier ones (`repeat_reason`), a supervisor review and an explicit `confirm_repeat` at authorisation.
  - It gets its own reference (`-02`, `-03` …), `repeat_of_id` and the next copy number.
- **Idempotency and concurrency.**
  - Every request and action carries a `request_id`. A repeated submission returns the same attempt, or `duplicate` for the same action.
  - Every action checks the attempt's `version`: a stale screen is refused with the current status and the last actor.
  - Case creation is protected by a unique (order, station) index; a simultaneous first request is refused as stale.
  - Requests and actions are rate-limited to 30 a minute per staff member (`throttle:kitchen-recovery`).
- **No automatic retry.** A second handoff is refused (`already_handed_off`).
- **Phase 5A refinement: the two-minute cooldown.**
  - Within `kitchen.recovery.cooldown_seconds` (120, fixed in config) of the last copy of any selected line, a request is refused with `cooldown` (409, `retry_after_seconds`). This check comes after the overlap check and before the repeat rules above.
  - An override needs `kitchen.recovery.override`, `override_cooldown` and a reason of at least 10 characters. It records a `cooldown_overridden` event and a `kitchen_recovery.cooldown_override` audit row, and requires review.
  - See [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 13.5.
- **Quinos and preparation untouched.** No Quinos order is created, and no preparation quantity changes. The tests compare every work item before and after a full lifecycle.

---

## 7. Print document and preview

- **Previews.** Both widths are available from the send page (the embedded 80 mm preview, with links to 58 and 80 mm) and from the attempt page (the frozen copy).
- **Local behaviour.** Document rendering and a **simulated handoff** only.
- **Physical printing flag.** Physical printing is a separate switch, `KITCHEN_RECOVERY_PHYSICAL_PRINTING` (`kitchen.recovery.physical_printing`, default **false**).
  - **Off:** the handoff channel is `simulated` and the document has no print button.
  - **On:** after a supervised acceptance, the handoff channel becomes `browser_dialog`, and the document shows "Open print dialog" only after the handoff has been recorded. A person opens the dialog.
- **Never.** No network printer command, raw ESC/POS, spooler command or unattended job, in any setting.
- **Content tested.** Long names, several modifiers, an instruction, multi-page tickets (nine items), a quantity of 120 and Indonesian text. The warning and reference appear on every page at both widths (`test_thermal_documents_repeat_the_duplicate_warning_on_every_page_at_both_widths`).

---

## 8. Exception integration

- An attempt may link one exception or incident. It is optional, and the link is validated.
- Authorising, generating or handing off never changes the exception (tested).
- **Resolving as Recovered needs four things.** A supervisor with `kitchen.exceptions.decide` resolves a linked exception from the attempt page (`resolve_exception`) only when all of these hold:
  1. the attempt is linked to that exception;
  2. it was **really handed off**: channel `browser_dialog` (physical printing on) or `quinos_pos` (Quinos reprint release);
  3. staff have **reported the physical receipt** (`receipt_reported_at`);
  4. the supervisor **confirms operational recovery** on the form. A required checkbox states that the station made and handed over the order, and names who reported the receipt and when.
- **Simulated handoffs never qualify.** With physical printing off, the handoff is `simulated` and nothing reached a printer. The page then says "Not possible yet" with the reason, and the service refuses with `not_recovered` (409). A missing confirmation is refused with `confirmation_required` (422).
- **Order of writes.** The resolution uses the Exception Centre's own transition, with the resolution reason **`recovered`** (note required) and a note naming the attempt. In one transaction the attempt gets `operational_recovery_confirmed` (class `human_reported`), then `exception_resolved` (class `decision`). If the exception changed meanwhile (stale version), both are rolled back. A repeated submission (same request id) does not record a second confirmation.
- **No back door.** `ExceptionWorkflow` refuses `recovered` everywhere else, including the Exception Centre's own form, unless such a confirmed, really handed-off, receipt-reported attempt exists for that exception.

---

## 9. Data model

Migration `database/migrations/kitchen/2026_12_27_000001_create_kitchen_recovery_tables.php` (guarded by `KitchenMigrationGuard::assertSafe`):

| Table | Purpose | Key constraints |
|---|---|---|
| `kitchen_recovery_cases` | One per send × station; reference `RCV-000001` | unique (`source_order_id`, `station_key`) `kitchen_recovery_cases_order_station_unique`; unique `reference`; bill index |
| `kitchen_recovery_attempts` | One per attempt; status, method, reason, review, evidence hash and summary, authorised hash, frozen document, paper width, destination, exception link, Quinos activity link, every actor and time, `version` | unique `reference`; unique `request_id` `kitchen_recovery_attempts_request_unique`; (case, status), (status, requested_at), exception indexes |
| `kitchen_recovery_attempt_lines` | Lines as requested: role (item, modifier, instruction), description, modifiers, sent, active, started, ready, status at request | attempt and work-item indexes |
| `kitchen_recovery_events` | Append-only history with evidence class | unique (`attempt_id`, `request_id`) `kitchen_recovery_events_attempt_request_unique` (46 characters, the longest identifier); case index |

- `down()` refuses while any of the four tables has rows (tested).
- Every identifier is ≤ 64 characters. The `--pretend` output was checked before the local run.
- Local run: `php artisan migrate --database=mysql --path=database/migrations/kitchen` gave **batch 23**, with 0 rows in the new tables and every other `kitchen_*` row count unchanged (before and after compared).
- **Production requirement:** the same command, run by hand after review. Existing data needs no change.

**Configuration** (`config/kitchen.php`, `recovery`):

| Key | Value |
|---|---|
| `physical_printing` | env, default false |
| `allow_self_authorise` | false |
| `outcome_unknown_after_minutes` | 10 |
| `items_per_page` | 8 |
| `per_page` | 25 |
| `search_days` | 14 |

---

## 10. Simulation and acceptance

### 10.1 Simulator scenarios (S23–S30)

`KitchenSimulator` now has a `GRILL-KDS` printer that no station maps (`Sate Ayam`, unassigned), and simulation-only recovery permissions: `sim_supervisor`, a second supervisor `sim_manager`, recovery rights for the cooks, and view-only for `sim_viewer`.

| Scenario | Checks |
|---|---|
| S23 missing ticket with valid evidence, several items and modifiers | Request with modifier and instruction; the cook cannot authorise; the frozen 58 mm copy; simulated handoff; receipt statement; no work item changed |
| S24 one send at two stations | A copy per station; another station's line or scope refused; destination never redirected |
| S25 partial preparation, cancelled and partially cancelled | Cancelled line blocked; review required, then authorised; sent, active and recorded progress kept apart; partial cancellation waits for the station's confirmation, then 1 active of 2 sent |
| S26 stale collector data and uncertain routing | Stale evidence blocks; an unassigned line is never recovered |
| S27 source change | Stale preview refused; blocked during an unconfirmed notice; `source_changed` until refreshed; superseded before handoff with the ticket unchanged |
| S28 duplicates and concurrent supervisors | One attempt for a repeated submission; overlap refused; one of two simultaneous decisions applies; a repeated action saved once; no handoff retry |
| S29 unknown outcome and repeat | Outcome unknown (inferred); a repeat needs confirmation, a new reason and a review; copy 2 · REPEAT |
| S30 restricted accounts and Quinos reprint | View-only and acknowledge-only accounts refused; the cook cannot authorise or hand off; Quinos reprint released and its collected activity linked; BAR cannot confirm a HOT copy; **0 queries on any connection other than the application database during all recovery calls** |

### 10.2 Tests (`tests/Feature/Kitchen/RecoveryCentreTest.php`, 29)

- **Lifecycle and history:** the full lifecycle with evidence classes; no incident needed; self-authorisation; per-station copies.
- **Blocks:** cancelled lines and cancellation notices; source conflicts; stale data and inactive stations; unassigned lines.
- **Revalidation:** partial preparation review; stale preview; source change before authorisation, before handoff and before the document.
- **Duplicates and concurrency:** overlaps; repeated submissions; concurrent supervisors; repeats.
- **Quinos reprint and outcomes:** Quinos reprint and activity link; unknown outcome via the service and via `kitchen:check`.
- **Recovered needs a human confirmation** (`test_an_exception_is_resolved_as_recovered_only_after_a_real_handoff_a_receipt_and_a_supervisor_confirmation`). A simulated handoff with a receipt is refused. A Quinos release without a receipt is refused. A direct Exception Centre transition is refused. A submission without the checkbox is refused. A supervisor without the exception permission gets 403. A stale exception version leaves no confirmation event. The success path records the two events in order.
- **Defaults** (`test_recovery_defaults_prefer_the_quinos_reprint_and_keep_safeguards`). The Quinos reprint is listed first and selected. Self-authorisation and physical printing are off. The unknown-outcome threshold is 10 minutes, and a configured 3 minutes expires a handoff after 190 s with "within 3 minutes" in the statement.
- **Access and pages:** permissions and station scope on **every page and action**, including direct requests by restricted users and an unknown action; search by every key; page content; documents at both widths.
- **Safety:** the physical-printing flag; zero Quinos queries across pages and actions (`DB::listen`); rollback refusal with identifier lengths.
- **Phase 4 refinements:** outage suspension; per-station tracking.

Existing tests changed only for the new migration: rollback `--step` counts +1 and the kitchen migration file count 11 → 12.

### 10.3 Concurrency on the isolated simulation database

The script fires parallel PHP processes at the same instant against the simulation's SQLite database (six fresh sends):

| Round | Calls | Result |
|---|---|---|
| Requests: same request id twice, a second request by the same cook, one by another cook, per send | 24 | **1 attempt per send.** 10 `requested` (6 created, 4 repeated submissions returning the same attempt); 14 refused `overlapping` |
| Decisions: two authorisations and one rejection on the same version, per attempt | 18 | **Exactly one decision per attempt** (2 authorised, 4 rejected); 12 refused `stale` |
| Handoffs: two simultaneous handoffs, per attempt | 12 | **1 handoff per authorised attempt** (2), 2 refused `stale`; the rejected attempts refuse every step (`invalid_status`) |

No call failed with a database error. The longest call took 1.6 s while 24 processes started at once.

### 10.4 MariaDB concurrency (run 2026-12-22)

The isolated run took place on the development MariaDB server (10.5.6, REPEATABLE READ), in `gfs_kitchen_conc_disposable`, with the restricted account `gfs_kconc`. **It found one fault: concurrent recovery requests deadlocked. That is fixed and re-tested.** SQLite has no row locks, so only MariaDB can show this. *As implemented (2026-12-23):* the final Phase 5A verification ran the refined harness on a reset disposable database; see [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 14.

**Harness** (development only, ignored by git and the image build): `storage/app/kitchen-acceptance/mariadb-concurrency/`

| File | Purpose |
|---|---|
| `run.py` | The orchestrator. It fires parallel PHP processes at the same instant and checks every expectation. Output: `out/report.json` and one JSON file per round. |
| `kconc.php` | One guarded action per process: checks, prepare, Phase 4 and Phase 5 actions, lock holder, audit and fingerprints |

**Credentials** are read from a file outside the project (`KCONC_CREDENTIALS_FILE`) or from the process environment. They are never taken from `.env` or a command line, never read into the conversation and never printed.

**Pre-run verification** (`run.py check`; every process repeats it):

| Check | Result |
|---|---|
| Server identity | `@@hostname` is the development server. Hostname, port 3306, version and data directory equal those of the development application server, on this PC. |
| Database | `DATABASE()` = `gfs_kitchen_conc_disposable` |
| Emptiness before preparation | 0 tables or views, 0 routines, 0 triggers, 0 events |
| Account | Separate from the application and Quinos accounts; the server authenticated exactly this account. `SHOW GRANTS` (2 lines, parsed and **never printed**): USAGE only globally, the nine required privileges on the disposable database, no grant option, no grants elsewhere. |
| Visible databases | Only the disposable database, plus `test` (see below) |

**The `test` database.** MariaDB's default install lets every account use `test` through an anonymous grant in `mysql.db`; it is not one of this account's grants. Accepted as the only exception (decided 2026-12-22):
- the harness never uses it, and refuses any statement that names it;
- it is included in the before-and-after fingerprint (it holds no tables).

**Isolation in each process.**
- Only the disposable database is reachable: any other connection is refused when it opens.
- A statement naming `db_gfs_dashboard`, `db_gundaling`, `reports_mysql` or `test` is refused before it runs.
- Cache, mail and queue are in memory.
- Five application migrations hard-code `Schema::connection('mysql')`. So the process points its own in-memory `mysql` definition at the disposable database with the test account. The configuration files, `.env` and the running application are untouched.

**Data.**
- Synthetic only: 32 fresh HOT orders of 3 items each, made in the simulation's own SQLite files.
- A consistent snapshot (`VACUUM INTO`) was migrated into the disposable database: 34 migrations, 66 tables, 1,618 rows.
- The migrations had seeded six `menu_cost_recipient_groups` rows. These were replaced by the snapshot's identical rows.

**Results.** One row per round, before and after the fix.

| Round | Before the fix (93 calls) | After the fix (164 calls) |
|---|---|---|
| P4 R1: same request id twice, a second request by the same cook, one by another cook (`ack_start`, same version), 6 items | 6 applied, 18 stale | 6 applied, 2 duplicate, 16 stale |
| P4 R2: overlapping selections (a,b), (b,c), (c,a), 9 items | 9 applied, 9 stale | 9 applied, 9 stale |
| P4 R3: partial ready on the same version | 3 partial, 3 stale | 3 partial, 3 stale |
| P4 R4: quantity + 1 unversioned partial readies | every portion counted; 3 refused `already_ready` | the same |
| P4 F1: row held by another transaction, 2 s lock wait | 2 lock timeouts (3.0 s); item unchanged; retry succeeded | the same |
| P4 F2: failure injected between the work-item update and its event | rolled back; the next call succeeded | the same |
| **P5 R1: same request id twice, another cook's request for a different line, a request covering both lines, 6 sends** | **23 of 24 calls failed with a deadlock (error 1213); 1 attempt created** | **0 errors.** 12 `requested` and 12 refused `overlapping`. Where the first request won, its repeat returned the same attempt. Where the combined request won, both single-line requests were refused. |
| P5 R2: two authorisations and a rejection on the same version | 1 authorised, 2 stale (1 attempt) | 9 attempts: exactly one decision each (7 authorised, 2 rejected), 18 stale |
| P5 R3: decisions on the previous version | 2 stale | 18 stale; no attempt changed |
| P5 R4: two handoffs and a repeated submission | 1 handoff, 2 stale | 7 attempts: exactly one handoff each, 14 stale |
| P5 R5: two cooks report the receipt | 1 statement, 1 stale | 7 attempts: exactly one statement each, 7 stale |
| P5 F3: attempt row held, 2 s lock wait | lock timeout; attempt unchanged; retry succeeded | the same |
| P5 F4, F5: failure injected while snapshotting request lines, and while recording a decision event | nothing left behind; status unchanged; the next call succeeded | the same |

- **Deadlocks:**
  - before the fix, 23 (all in P5 R1);
  - after the fix, **0**.
  - The server counter `Innodb_deadlocks` did not move in either run. The per-call error codes are the reliable signal. The account has no PROCESS privilege, so `SHOW ENGINE INNODB STATUS` could not confirm the lock graph.
- **Lock timeouts:** only the three that were provoked deliberately (F1, F3). Each was refused after 2 s and left no rows, and each retry succeeded.
- **Other database errors:** none.
- **Audit after both runs:** every invariant held:
  - no duplicate cases, attempt request ids, recovery events or work-item events;
  - no line in two active attempts, and none in two delivered attempts without a repeat;
  - no mismatch between attempt versions and events, or between case attempt counts and attempts;
  - no attempt without lines and no case without attempts;
  - 34 work items: version and quantities equal the sums of their events, so **no lost updates**;
  - 0 rows left by injected failures or lock timeouts.
- **Server row-lock counters** over the second run: 92 waits, 13.3 s in total. These are server-wide.

**The fault and the fix** (`RecoveryService::request` and `caseFor`).
- **Before.** `caseFor` looked for the case with `SELECT … FOR UPDATE`. For a send's first request no row exists, so InnoDB took a **gap lock**. New cases are appended at the end of the (order, station) index, so concurrent first requests, even for **different** sends, took the same gap and then blocked each other's inserts. The service reported the deadlock as an error.
- **After.**
  - The request transaction first locks the send's own `kitchen_source_orders` row. That row exists, so this is a record lock, not a gap lock, and requests for one send take turns.
  - It is the first statement, so the transaction's snapshot is taken after the wait and sees what an earlier request committed.
  - `caseFor` then checks for the case with a plain read, and locks it by id only when it exists.
- The SQLite test suite cannot reproduce gap locks. The MariaDB re-run above is the evidence.

**Existing data, compared before and after, read-only:**
- **`.env`:** unchanged (SHA-256).
- **`db_gundaling`** (local Quinos copy, 133 tables and views): unchanged. Each table was compared by exact row count, InnoDB update time and `CHECKSUM TABLE` up to 64 MB; each view by a hash of its definition.
- **`test`:** unchanged (no tables).
- **`db_gfs_dashboard`** (70 tables): 68 unchanged. Two changed during the run, both because of activity in the running application on port 8000, not the test:
  - `security_permissions`: 6 rows, created at 22:47:30 by a Security Settings save;
  - `user_page_logs`: 7 rows from page visits 22:47–22:50.

  The test account has no privilege on `db_gfs_dashboard`, so it could not have written them.

**Notes.**
- **Harness fixes during the run:**
  - the read-only guard first refused the SQLite snapshot's `PRAGMA` statements;
  - the runner took that silent stop as success;
  - the migrations' seed rows needed replacing.
- **Resume.** The run resumed with `prepare-copy` and `run.py rounds`, keeping the baseline fingerprint taken before preparation.

**Kept, not dropped.** The disposable database is left as it is for review, to be dropped by hand: 69 tables, the synthetic data, and both runs' attempts and events. The harness never creates or drops a database.

**Re-run** (in a terminal, with the credentials file outside the project): `python storage/app/kitchen-acceptance/mariadb-concurrency/run.py rounds 6`. On an empty database, use `run.py all 6`.

### 10.5 Performance (simulation, in-process, median of 10)

| Page or action | Median | Queries |
|---|---|---|
| Recovery Centre (queues and recent) | 38 ms | 23 |
| Search by bill or reference | 39 ms | 31 |
| Send page with preview | 33 ms | 40 |
| Attempt page | 29 ms | 18 |
| Frozen document (58 or 80 mm) | 4 ms | 6 |
| Live preview | 9 ms | 27 |
| Order Investigation with the Recovery section | 52 ms | 55 |
| Request / authorise / generate / handoff / receipt / close | 28 / 18 / 14 / 14 / 26 / 6 ms | 51 / 38 / 35 / 35 / 16 / 11 |

Every query is on the application connection. Quinos: **0**.

### 10.6 Screenshots

`storage/app/kitchen-acceptance/phase5/` (21 PNG files, `report.json`), from the simulation server on 127.0.0.1:8095 with synthetic accounts, headless Edge. No JavaScript errors and no page-level horizontal scroll. Wide tables scroll inside their own container.

| Group | Files |
|---|---|
| Thermal | `p5-thermal-58mm-multipage`, `p5-thermal-80mm-multipage` (nine items, long Indonesian names, modifiers, instruction, 120 portions), `p5-thermal-80mm-single`, `p5-thermal-58mm-single-darkpref`, `p5-thermal-80mm-preview`, `p5-thermal-58mm-preview` |
| Centre | `p5-centre-1280-light`, `p5-centre-768-dark`, `p5-centre-390-light`, `p5-search-bill-1280-dark` |
| Send page | `p5-send-preview-cook-1280-light`, `p5-send-preview-cook-390-dark`, `p5-send-already-requested-768-light` |
| Attempt page | `p5-attempt-review-1280-dark`, `p5-attempt-review-390-light`, `p5-attempt-generated-1280-light`, `p5-attempt-handed-off-768-dark`, `p5-attempt-viewer-390-dark` |
| Integration | `p5-investigation-recovery-1280-light`, `p5-exception-recovery-1280-dark`, `p5-settings-tracking-1280-light` |

Fixed after the screenshot review:

- the solid action buttons in dark mode, which now use theme-safe fills;
- status labels in the history;
- the height of the embedded preview;
- the screen-only page label overlapping the page separator on page 2.

---

## 11. Files

**New**

- `database/migrations/kitchen/2026_12_27_000001_create_kitchen_recovery_tables.php`
- `app/Models/Kitchen/RecoveryCase.php`, `RecoveryAttempt.php`, `RecoveryAttemptLine.php`, `RecoveryEvent.php`
- `app/Services/Kitchen/Recovery/RecoveryEvidence.php`, `RecoveryService.php`, `RecoveryDocument.php`, `RecoveryRefused.php`
- `app/Http/Controllers/Kitchen/RecoveryController.php`
- `resources/views/kitchen/recovery/index.blade.php`, `show.blade.php`, `attempt.blade.php`, `document.blade.php`, `_status.blade.php`
- `resources/views/components/kitchen/provisional.blade.php`
- `tests/Feature/Kitchen/RecoveryCentreTest.php`
- `docs/kitchen-operations/phase5-implementation.md`
- Development only, not in git: `storage/app/kitchen-acceptance/mariadb-concurrency/run.py` and `kconc.php` (the MariaDB concurrency harness, section 10.4)

**Changed**

- **Workflow checks:** `app/Services/Kitchen/Monitor/WorkflowChecker.php` (evidence basis, outage suspension).
- **Exceptions:**
  - `app/Services/Kitchen/Exceptions/ExceptionCatalogue.php` (`recovered`);
  - `app/Services/Kitchen/Exceptions/ExceptionWorkflow.php` (`recovered` needs a real handoff, a receipt and a supervisor's confirmation).
- **Controllers:** `app/Http/Controllers/Kitchen/ExceptionController.php`, `InvestigationController.php` (Recovery sections).
- **Console:**
  - `app/Console/Commands/KitchenCheck.php` (outcome-unknown expiry);
  - `app/Services/Kitchen/Simulation/KitchenSimulator.php` (S23–S30, GRILL printer, simulation permissions).
- **Recovery requests:** `app/Services/Kitchen/Recovery/RecoveryService.php`. Requests serialise on the send's row, and the case lookup takes no gap lock (MariaDB deadlock fix, section 10.4).
- **Wiring:** `app/Providers/KitchenServiceProvider.php` (rate limiter), `app/Services/Navigation/NavigationMenu.php` (menu entry), `app/Http/Controllers/SecuritySettingController.php` (permission labels), `routes/web.php`, `config/kitchen.php` (`recovery`).
- **Views:** `resources/views/kitchen/exceptions/index.blade.php`, `exceptions/show.blade.php`, `investigation/show.blade.php`, `monitor/settings.blade.php`, `monitor/_board.blade.php`.
- **Tests:** `KitchenMonitorTest`, `NoPreparationCategoryTest`, `PreparationWorkflowTest`, `StationManagementTest` (rollback steps), `KitchenSafetyTest` (migration count), `KitchenSimulationTest` (check count, scenarios).
- **Docs:** [architecture.md](architecture.md), [reprint-and-recovery.md](reprint-and-recovery.md), [performance-and-safety.md](performance-and-safety.md), [roadmap.md](roadmap.md), [production-verification.md](production-verification.md), [database-design.md](database-design.md), [exception-management.md](exception-management.md), [workflow-and-statuses.md](workflow-and-statuses.md).

No application version change. No change to unrelated modules, receipt printing, Docker, nginx or Cloudflare.

---

## 12. Deviations from the Phase 0 design

| Phase 0 ([reprint-and-recovery.md](reprint-and-recovery.md)) | Phase 5 |
|---|---|
| Permission `kitchen.recovery.print` | Six permissions: view, request, review, authorise, handoff, confirm |
| Header `*** RECOVERY COPY – NOT A NEW ORDER ***` | `REPRINT / DUPLICATE · NOT A NEW ORDER`, as the Phase 5 brief requires, distinct from Quinos' `*** REPRINT ***` |
| A rate limit of one copy per 2 minutes | Overlap refusal plus explicit repeat authorisation; 30 actions a minute per person |
| `kitchen_reprint_requests` table | Case, attempt, line and event tables (section 9) |
| Fully voided lines excluded, partial voids shown as `VOID` | Cancelled lines **block** the request; a partial cancellation must be confirmed at the station, then the copy shows sent and active |
| 40-column ASCII with transliteration | HTML at 58 mm (32 columns) or 80 mm (42 columns) through the browser. No server-side ESC/POS, so no code-page transliteration. Indonesian text is plain Latin. |

---

## 13. Outstanding operational decisions

1. **Who receives each recovery permission.** Suggested: cooks request and confirm; shift supervisors review, authorise and hand off. Grants are made by hand.
2. **Self-authorisation** stays disabled (decided 2026-12-22). It is fixed in `config/kitchen.php`, so changing it would be a code change with review, not a setting.
3. **Outcome-unknown timeout:** configurable, default 10 minutes (decided 2026-12-22). `KITCHEN_RECOVERY_OUTCOME_UNKNOWN_MINUTES` changes it per installation.
4. **Physical printing acceptance.** Which station PCs have a local thermal printer, the paper width per station, and a supervised test before `KITCHEN_RECOVERY_PHYSICAL_PRINTING` is turned on. Quinos printers and terminals are not changed.
5. **Preference between methods:** the Quinos native reprint is preferred and the default (decided 2026-12-22). The portal ticket is for when a POS reprint is not possible.
6. **Reason codes** (lost, not received, illegible, wrong station, printer fault, other), and items per page (8).
7. **MariaDB concurrency run:** done on 2026-12-22 (section 10.4). Decide when to drop `gfs_kitchen_conc_disposable` and the `gfs_kconc` account; both are kept for review. Optionally, remove MariaDB's default anonymous access to `test` on the development server.
8. **Gate G1 P10** on production, with gates G1–G3 before any production use.
9. **Recovered requires human confirmation** (decided 2026-12-22): a real handoff, a staff receipt statement and a supervisor confirmation. Simulated handoffs never qualify (section 8).
