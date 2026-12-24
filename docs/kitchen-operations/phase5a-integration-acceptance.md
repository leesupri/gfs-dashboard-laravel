# Phase 5A: architecture reconciliation and end-to-end integration acceptance

Status: **local development only, 2026-12-23. Uncommitted, awaiting review.** Branch `feature/kitchen-operations`. This is an acceptance phase, not Phase 6: no new module was built. The approved **final refinements** (2026-12-23) are in [section 13](#13-final-refinements-2026-12-23); where they change an earlier section, that section says so.

| | |
|---|---|
| Baseline | 726 tests: 725 passed, 1 optional skip |
| After Phase 5A | 742 tests: 741 passed, 1 optional skip, 7,919 assertions, 185 s. The 16 new tests are all in `IntegrationAcceptanceTest`. |
| After the final refinements | **757 tests: 756 passed, 1 optional skip, 8,238 assertions.** The 15 new tests: `WorkflowCodesTest` 12, `IntegrationAcceptanceTest` +2 (now 18), `KitchenMonitorTest` +1. |
| After the final MariaDB verification | 758 tests: 757 passed, 1 optional skip, 8,244 assertions (+1 settings regression test; section 14) |
| After the final complete run | **761 tests: 760 passed, 1 optional skip, 8,299 assertions** (+3 `SettingsWriteLockTest`; section 15) |
| Simulator | `kitchen:simulate verify`: 97 checks, 0 failed (run before and after the Phase 5A fixes); **98 checks, 0 failed** after the refinements (S29 now checks the cooldown) |
| Asset build | `npm run build` succeeded; `public/hot` unchanged (again after the refinements) |
| MariaDB harness | Fail-closed self-test: 6 of 6 sabotage cases detected (section 7). **Final verification on MariaDB (sections 14–15):** the refined harness found one defect (a settings deadlock), fixed and retested; the **final complete run** with the fix and named-lock rounds **passed** (253 calls, 0 deadlocks, 406 re-validation rules, 0 failed) |
| Restrictions kept | No production access, no Quinos writes, no physical printing, `.env` unchanged, no automatic activation, no database cleanup (the disposable database is kept), no commit, release version unchanged. The refinements add one guarded kitchen migration, approved in the refinement brief (section 13.8). |

Contents:

1. Method
2. Requirements traceability matrix
3. Missing-paper-ticket investigation, scenarios A–I
4. Recovery duplicate protection
5. Completion rules for acknowledgement-only stations (for Phase 6)
6. Consolidated permission matrix
7. MariaDB concurrency evidence and the fail-closed harness
8. Storage, indexing, retention, polling and logging
9. Remaining discrepancies between the roadmap and the implementation
10. Defects fixed in Phase 5A
11. Decisions and approvals needed
12. Files
13. Final refinements (2026-12-23)
14. Final MariaDB concurrency verification (2026-12-23)
15. Final complete MariaDB run and the named settings lock (2026-12-23)

---

## 1. Method

- Read the Phase 0 documents (architecture, roadmap, database design, exception management, order integrity, station routing, workflow, reprint and recovery, performance and safety, production verification). Read every phase report (1, 1A, 2, 3, 4, 5).
- Checked each claim against the code: routes, `StationAccess`, `RecoveryService`, `RecoveryEvidence`, `ExceptionWorkflow`, `ExceptionCatalogue`, `IntegrityChecker`, `MonitorFeed`, `Preparation`, `KitchenSettings`, `KitchenStorage`, `LogPageVisit`, `config/kitchen.php` and the kitchen migrations.
- Compared the exception codes named in the design documents with `ExceptionCatalogue` (36 codes implemented).
- Wrote `tests/Feature/Kitchen/IntegrationAcceptanceTest.php` (16 tests). It runs the original missing-paper-ticket workflow end to end over HTTP and services, on the synthetic Quinos fixture.
- Read the local application database only through `information_schema` and `kitchen:storage`, for the storage review. Nothing was written to it outside the test suite's in-memory database.

---

## 2. Requirements traceability matrix

Legend:

- **V** = implemented and verified: automated tests, simulator, or the local acceptance run.
- **O** = implemented but not operationally verified. It works locally, but it needs production timings, real stations, hardware or gates G1–G3.
- **P** = partially implemented.
- **D** = deferred, by design or by instruction.
- **M** = missing: in a design document, not built, and not explicitly deferred.
- **S** = superseded by a later design decision.

### 2.1 Collection and evidence (Phase 1)

| Requirement | Source | State | Evidence or note |
|---|---|---|---|
| Read-only collector, Quinos SELECT-only, MySQL 5.0 syntax, latin1 | architecture, performance-and-safety | V | Read-only guard tests; grants check `require_select_only_grants` |
| Watermarks, crash re-read, reconciliation window, coverage periods | Phase 1 | V | `CollectorResilienceTest`; coverage labelling in scenario H |
| Removed-by-Quinos handling (expected cleanup vs unexpected removal) | Phase 1, exception-management | V | Collector test; scenario I (new) covers the exception and recovery |
| Adaptive polling (5 / 15 / 60 s by activity and trading hours) | performance-and-safety | O | Built. Trading hours (open question 5) are not confirmed, and the query budget P7 is not measured on production. |
| Daily shadow comparison | roadmap Phase 1 | V | `kitchen:compare` |
| 2 weeks of shadow running, lag p95 < 15 s, ≥ 95 % high-confidence links | roadmap Phase 1 exit | O | Needs gates G1–G3. Locally 341 of 348 kitchen lines linked. |
| Collector run-record prune (30 days) | Phase 1 | O | Scheduled only while `KITCHEN_COLLECTOR_ENABLED` is true |

### 2.2 Exception Management Centre and Order Investigation (Phase 1A)

| Requirement | Source | State | Evidence or note |
|---|---|---|---|
| Investigation from local snapshots: search by bill, invoice, table, item | exception-management 3–6 | V | Scenario B: a paper-only bill is found by sales id, invoice, table and item |
| Paper printing is always "Not observable" | Phase 1A rules | V | Every scenario asserts `PAPER_NOT_OBSERVABLE@1` (class unavailable) and the absence of "printed" |
| Exceptions: fingerprints, observations, cause and burst grouping, recurrence, lifecycle, notes, audit | exception-management 7 | V | Phase 1A tests |
| Manual incidents | exception-management 8 | V | Scenarios B and D |
| `TXN_VOID_AFTER_SEND` | exception-management | V | Built in Phase 4 |
| `TXN_ROUTING_UNCERTAIN` | exception-management | V | Built in Phase 2 |
| `TXN_SOURCE_REMOVED_UNEXPECTEDLY` (the design's `COL_SOURCE_REMOVED_UNEXPECTEDLY`) | exception-management 7 | V | Built in Phase 1A, but had **no test** until Phase 5A (scenario I). The Phase 4 report listed it as not built; corrected. |
| `TXN_BEFORE_DONE_CONTEXT` | order-integrity | S | Context only, as designed: "Void before done (context only)" rows in the investigation, not an exception |
| Bounded live Quinos lookup | exception-management 9.2 | D | `investigation.live_lookup_enabled` fixed to false, pending P7 |
| Notifications (email for creation, burst, recurrence) | open question 8 | D | `notifications_enabled` false |
| Exception merge and split | exception-management | D | Deferred explicitly in the refinements, with an owner and acceptance requirements: [backlog.md](backlog.md), 1. `merged_into_id` exists; no staff action uses it. |
| Bulk resolution of a cause group's children | Phase 2 | D | Deliberately not offered; each child is decided on its own |
| Snapshot retention and pruning | database-design 2.8 | D | 400 days is a proposal only; nothing is pruned (section 8) |

### 2.3 Routing and configuration (Phase 2)

| Requirement | Source | State | Evidence or note |
|---|---|---|---|
| Stations, printer assignments, drafts, apply, history | station-routing | V | Phase 2 tests |
| Deterministic decomposition (no exact-name shortcut) | station-routing 3 | V | Superseded detail: an exact name that is also a concatenation is `ambiguous` |
| `ROUTING_AMBIGUOUS`, `ROUTING_UNKNOWN_PRINTER` | station-routing | S | One code, `ROUTING_STATION_UNRESOLVED`, with a status |
| `CFG_KDS_PRINTER_INACTIVE` | order-integrity | S | `ROUTING_KDS_INACTIVE` |
| No-preparation rules: item, description prefix, category | Phase 0, Phase 2 decision 9.3 | V | Category rules with item overrides were added in Phase 3 |
| `kitchen_station_categories` (category → station for items with no printer) | station-routing | D | Deferred explicitly: [backlog.md](backlog.md), 2. Items with no printer are reported, not routed. |
| Audited re-route of existing lines | station-routing 4 | D | Deferred explicitly: [backlog.md](backlog.md), 3. Recovery never redirects (by design), so nothing depends on it. |
| The real stations and their printers | G2, open question 1 | O | Business decision; the local test station is not a confirmed station |

### 2.4 Monitoring and preparation (Phases 3 and 4)

| Requirement | Source | State | Evidence or note |
|---|---|---|---|
| Work items per kitchen line per station; eligibility and timing basis | workflow-and-statuses | V | Phase 3 tests, simulator |
| Station acknowledgement: idempotent, first wins, portal only | Phase 3 | V | Tests; MariaDB rounds P4 R1–R4 |
| Preparing and Ready, partial quantities, version checks | workflow-and-statuses | V | Phase 4 tests; MariaDB |
| Acknowledgement-only stations | Phase 4 | V | Section 5 defines the completion rules. **Refinement:** the mode is now stored on each work item (section 13.1). |
| Cancellation notices at every stage, station confirmation | order-integrity | V | Scenario F |
| Bill movements: exact moves keep progress, uncertain ones go to review | Phase 4 | V | Scenario G |
| Screen receipts separate from acknowledgement | Phase 4 | V | Stored once per item. Per-device receipts are not built (one account on several screens cannot be told apart). |
| The link-delay banner | roadmap Phase 3 | S | Coverage and collection state are shown instead |
| ETag / HTTP 304 for an unchanged feed | Phase 0 | S | A short `unchanged` JSON body |
| 3-second refresh | Phase 0 | S | 5 s default, configurable 3–60 s; 60 s for a hidden tab |
| `WF_MODIFIER_AMBIGUOUS`, `WF_MODIFIER_TRUNCATED`, `WF_QUANTITY_INCREASED` (as an exception), `TXN_VOID_NOT_OBSERVED` | workflow-and-statuses, order-integrity | V | Built in the refinements (section 13.4), `WorkflowCodesTest` (12 tests). Quantities are never increased; a missing void send is information only. |
| `WF_VOID_AFTER_COMPLETION`, `TXN_BILL_VOIDED_OPEN_WORK` | workflow-and-statuses | S | Folded into `WF_VOID_AFTER_PREP_START` (stage after_ready) and `TXN_VOID_AFTER_SEND` |
| Grace period and burst thresholds tuned on production timings | roadmap Phase 4 build | O | Not possible before gates G1–G3 |
| Approved preparation standards | Phase 4 decision | O | Thresholds 0, so `WF_PREP_OVERDUE` never fires without a standard |

### 2.5 Recovery (Phase 5)

| Requirement | Source | State | Evidence or note |
|---|---|---|---|
| Option A, the Quinos native reprint, preferred | reprint-and-recovery 2 | V | Scenario D; default method |
| Option B, the browser thermal ticket | reprint-and-recovery 2 | P | Document, preview, lifecycle and simulated handoff are built and tested. Physical printing is off and has not been tried on a station printer (open question 6). |
| Option C, server-side ESC/POS | reprint-and-recovery 2 | D | Needs a separate approval and a network check |
| Permission `kitchen.recovery.print` | reprint-and-recovery 3 | S | Six permissions (section 6) |
| Header `*** RECOVERY COPY – NOT A NEW ORDER ***` | reprint-and-recovery 3 | S | `REPRINT / DUPLICATE · NOT A NEW ORDER`, as the Phase 5 brief required |
| 40-column ASCII with transliteration | reprint-and-recovery 3.1 | S | HTML at 58 mm (32 columns) or 80 mm (42 columns), printed by the browser |
| Partial voids printed as `VOID`, fully voided lines excluded | reprint-and-recovery 3 | S | Cancelled lines block the request; a partial cancellation must first be confirmed at the station |
| One copy per 2 minutes | reprint-and-recovery 3 | V | **Restored in the refinements** (section 13.5), on top of supervisor authorisation, the overlap refusal and the repeat approval. An override needs `kitchen.recovery.override`, a reason and an audit event. |
| `kitchen_reprint_requests` | reprint-and-recovery 3 | S | Case, attempt, line and event tables |
| Startable from an exception or a work item | roadmap Phase 5 | V | From the Exception Centre, Order Investigation, and (refinement, section 13.2) each Live Monitor card, for holders of `kitchen.recovery.view` |
| Shown on the work item's timeline and the Order Investigation timeline | reprint-and-recovery 3 | V | Order Investigation has a Recovery section. **Refinement:** monitor cards and the station history show each item's attempts and their state (section 13.2). |
| "Recovered" only with a real handoff, a receipt statement and a supervisor confirmation | Phase 5 decision 2026-12-22 | V | Scenario D, simulated-handoff test |
| No self-authorisation | Phase 5 decision | V | Fixed false in config; 403 `self_authorise` |
| Outcome unknown after a configurable time, default 10 minutes | Phase 5 decision | V | `KITCHEN_RECOVERY_OUTCOME_UNKNOWN_MINUTES`; unknown-outcome test |
| Audited test prints on a non-production printer, then a supervised trial | roadmap Phase 5 exit | O | Not done; physical printing is off |

### 2.6 Phase 6 and the optional extension

| Requirement | Source | State |
|---|---|---|
| Expo and pass view, order complete when every station is Ready | roadmap Phase 6 | D (completion rules defined in section 5) |
| Collected and Served steps | architecture goals, roadmap Phase 6 | D |
| Performance metrics, further stations, per-station rollout sign-off | roadmap Phase 6 | D |
| Windows Printer Monitor | roadmap, optional | D |
| Gates G1–G3, P1–P10 | production-verification | O: all open |

---

## 3. Missing-paper-ticket investigation (scenarios A–I)

All scenarios run in `IntegrationAcceptanceTest`. The setup uses the synthetic fixture:

- POS-1 prints to KITCHEN, a Kitchen Display printer mapped to station HOT, and to CASHIER, a paper-only printer.
- There are two supervisors and one cook assigned to HOT.

Three assertions hold in every scenario:

- Paper is "Not observable".
- No page says "printed".
- No kitchen work is made from sales lines.

| | Scenario | Result | What the test proves |
|---|---|---|---|
| A | Paper printer with a kitchen display record | V | Routing shows both the Kitchen Display and the paper printer. Paper is unavailable as evidence. The work item is pending and recovery can be requested. |
| B | Paper printer without Kitchen Display configuration (paper-only item) | V | The bill is found by sales id, invoice, table and item. The investigation shows expected paper CASHIER, no Kitchen Display. No `TXN_*` exception, send, work item or recovery is created. An incident becomes a manual exception only. |
| C | Expected kitchen record missing | V | `TXN_EXPECTED_NOT_OBSERVED` (inferred, never "unsent") after the grace period. No work item or send is invented. The Recovery Centre says no collected send matches. |
| D | Kitchen record present, paper reported missing | V | A cook cannot create the incident (403). The supervisor reports `paper_ticket_missing` and requests a Quinos reprint linked to it. The reprint is released and the receipt reported. Resolving as Recovered is refused while the incident is open (422, no confirmation event). After the move to investigating it resolves with a confirmation. Preparation is unchanged. |
| E | Already acknowledged or preparing | V | Acknowledged only: no review. Started: a `preparation_recorded` review, and authorisation before it answers 409 `review_required`. |
| F | Partially cancelled | V | Blocked until the station confirms the cancellation notice. Then the copy shows sent 2 and active 1. |
| G | Transferred, split or merged bill | V | Whole transfer: allowed and shown. Merge: allowed. Same-table fallback without certainty: blocked (`uncertain_link`). |
| H | Collector outage or incomplete coverage | V | After 400 s without collection, recovery is blocked (`stale_source`). An unknown bill is "Outside coverage", never "missing". Recovery resumes after collection. |
| I | Kitchen record removed in Quinos (new) | V after fix | `TXN_SOURCE_REMOVED_UNEXPECTEDLY` is raised, and the local copy stays investigable. **Defect found and fixed:** recovery ignored the removal (section 10.1). Now it requires a supervisor review, and a preview taken before the removal is stale. |

Insufficient evidence never becomes a ticket. A copy is refused in each of these cases:

- no collected send;
- an unassigned or inactive station;
- ambiguous routing;
- an uncertain sales-line link;
- an uncertain bill movement;
- a cancelled line;
- an unconfirmed cancellation notice;
- a source conflict;
- stale collection.

The one sales-snapshot-only path is investigation and manual incidents (scenario B). It never produces a work item or a recovery.

---

## 4. Recovery duplicate protection

| Rule | Result | Test |
|---|---|---|
| Original two-minute restriction | **Restored in the refinements** (section 13.5). Within 120 s of the last copy handed off or authorised for any of the selected lines, a request is refused (`cooldown`, 409, with the seconds left). After that, the repeat rules below apply. Every copy still needs supervisor authorisation; self-authorisation is 403. | `test_the_two_minute_cooldown_applies_to_overlapping_copies_and_an_override_is_explicit_and_audited` (replaces the earlier superseded-rule test) |
| Cooldown override | Only with `kitchen.recovery.override`, `override_cooldown` set and a reason of at least 10 characters. It records a `cooldown_overridden` event, a `kitchen_recovery.cooldown_override` audit row and a review. The overrider still cannot authorise their own request. No automatic retry exists anywhere. | same |
| Overlapping line selections | Refused (`overlapping`) while an attempt is requested, under review, authorised or document-generated. A line not in an open attempt is independent. | `test_overlapping_line_selections_are_refused_while_an_attempt_is_open` |
| Previous unknown print outcome | Counts as an earlier copy. The next request is refused with `repeat_requires_confirmation`. A repeat needs a new reason and a review, then `confirm_repeat` by another supervisor. It gets copy number 2. | `test_a_previous_copy_with_an_unknown_outcome_makes_the_next_one_a_supervised_repeat` |
| Repeated recovery needs explicit approval | As above. The repeat also gets its own reference (`-02`) and a `repeat_of_id`. | same |
| Simulated handoffs never count as physical recovery | `recoveredBlocker` refuses even when linked to an exception: "simulated handoff never counts". No page says "printed successfully". | `test_simulated_handoffs_never_qualify_as_physical_recovery` |
| Concurrent duplicates on MariaDB | One case per send and station, one attempt per request id, no line in two active attempts | MariaDB rounds P5 R1–R5 (section 7) |

---

## 5. Completion rules for acknowledgement-only stations (definition for Phase 6, not built)

**Current behaviour.** Verified at first by `test_an_acknowledgement_only_station_never_reports_ready_and_a_switch_mid_preparation_needs_a_supervisor`. After the refinements it is verified by `test_each_work_item_keeps_the_workflow_mode_it_was_created_with` and `test_work_without_a_recorded_mode_is_labelled_and_follows_the_current_setting`.

- `monitor.track_preparation` = 0 for a station makes it acknowledgement-only. The system default is 1.
- Start and Ready answer `not_tracking`. Acknowledgement is the station's last step.
- An acknowledged item leaves the screen after `acknowledged_visible_minutes`.
- Nothing stores or reports Ready for such a station (`ready_at` stays null).
- ~~The mode is read live, per station.~~ **Refinement (section 13.1):** the mode is stored on each work item when it is created (`workflow_mode`, `workflow_mode_basis`). A station switch applies to new work only, so an item that is Preparing can still be finished. Work created before the migration has no recorded mode; it follows the current setting and says so on the card.

**Rules for Phase 6:**

1. **Two kinds of station completion.**
   - At a tracking station, a line is station-complete when every active portion is Ready.
   - At an acknowledgement-only station, a line is "acknowledged, preparation not tracked". This is a separate state. It is never counted, shown or reported as Ready.
2. **Order readiness at Expo.**
   - An order is **Ready at tracked stations** when every active line at tracking stations is Ready.
   - Lines at acknowledgement-only stations are listed as "Not tracked: check at the pass".
   - The order is **complete** only when Expo staff confirm those lines at the pass. That confirmation is a staff statement, recorded with name and time. It is never inferred from acknowledgement, elapsed time or a Quinos bump.
3. **What blocks completion** at any station:
   - an unacknowledged line;
   - an unconfirmed cancellation notice;
   - a source conflict (`needs_review`);
   - an uncertain bill movement;
   - a line with no station assignment.

   Each of these is shown as needing attention. None of them is skipped.
4. **What does not count.** A fully cancelled line (active 0) is excluded, and so is a line ignored by a no-preparation rule.
5. **The mode belongs to the item.** **Done in the refinements** (section 13.1): recorded at creation, and a later switch applies to new items only. Phase 6 completion rules use the item's recorded mode. For items without one, they use the current setting and show "mode not recorded".
6. **Timing.** Acknowledgement-only stations report acknowledgement time only. They have no preparation durations, and `WF_PREP_OVERDUE` never applies to them.
7. **Collected and Served** are separate staff actions in Phase 6. They are never derived from Ready or acknowledgement.
8. **Recovery is unaffected.** Acknowledgement alone never triggers a recovery review; recorded preparation does.
9. **Quinos is not written.** No bump or status is sent to Quinos at any stage.

---

## 6. Consolidated permission matrix

**Nothing here was granted.** These are suggestions for the security owner. Permissions are granted by hand in Security Settings (`settings.security`), and code never assigns them. The simulator's synthetic accounts are the only exception.

How access is enforced:

- **Pages.** The route middleware `kitchen.permission` lets a person in with any one of the listed permissions.
- **Actions.** Each action checks its own permission again in the service.
- **Station scope.**
  - `monitor.all` covers every active station.
  - `monitor.station` covers the stations assigned in `kitchen_station_staff`.
  - Preparation actions need the action permission **and** a viewable station (`StationAccess::canAt`).
  - For recovery, holders of `recovery.review` or `recovery.authorise` act at any station. Everyone else acts only at viewable stations. The scope is checked at request, generate, handoff, outcome unknown and receipt.
- **Incidents.** A reporter without `exceptions.view` sees only their own reports and exceptions.

Columns: **Wtr** = Waiter, **Kit** = Kitchen staff, **Csh** = Cashier, **Sup** = Supervisor, **Mgr** = Manager, **IT** = IT administrator, **Dsp** = Display-only account.

Legend: ✓ = suggested; (✓) = optional, by decision; – = not suggested.

| Permission | Allows | Wtr | Kit | Csh | Sup | Mgr | IT | Dsp |
|---|---|---|---|---|---|---|---|---|
| `kitchen.incidents.create` | Report incidents, see own reports | ✓ | ✓ | ✓ | ✓ | ✓ | – | – |
| `kitchen.exceptions.view` | Overview, Exception Centre, all incidents | – | – | – | ✓ | ✓ | (✓) | – |
| `kitchen.exceptions.work` | Assign, take, investigate, notes | – | – | – | ✓ | ✓ | – | – |
| `kitchen.exceptions.decide` | Confirm, reject, resolve, reopen, link | – | – | – | ✓ | ✓ | – | – |
| `kitchen.exceptions.rules` | No-preparation rules | – | – | – | – | ✓ | – | – |
| `kitchen.investigation.view` | Order Investigation | – | – | (✓) | ✓ | ✓ | ✓ | – |
| `kitchen.investigation.raw` | Raw snapshot evidence (audited) | – | – | – | – | (✓) | ✓ | – |
| `kitchen.health.view` | Collector System Health | – | – | – | ✓ | ✓ | ✓ | – |
| `kitchen.stations.view` | Stations, printers, routing diagnostics | – | – | – | ✓ | ✓ | ✓ | – |
| `kitchen.stations.manage` | Draft and apply station mappings | – | – | – | – | (✓) | ✓ | – |
| `kitchen.monitor.station` | Monitor of assigned stations | – | ✓ | – | – | – | – | ✓ |
| `kitchen.monitor.all` | Monitor of all stations, unassigned queue | – | – | – | ✓ | ✓ | (✓) | – |
| `kitchen.monitor.acknowledge` | Acknowledge at viewable stations | – | ✓ | – | (✓) | – | – | – |
| `kitchen.monitor.prepare` | Start preparation | – | ✓ | – | – | – | – | – |
| `kitchen.monitor.complete` | Mark ready | – | ✓ | – | – | – | – | – |
| `kitchen.monitor.cancel_ack` | Confirm cancellation notices | – | ✓ | – | ✓ | – | – | – |
| `kitchen.monitor.correct` | Reopen or correct progress, resolve source reviews | – | – | – | ✓ | (✓) | – | – |
| `kitchen.monitor.configure` | Thresholds, refresh, station staff | – | – | – | – | ✓ | ✓ | – |
| `kitchen.recovery.view` | Recovery Centre pages | – | ✓ | (✓) | ✓ | ✓ | – | – |
| `kitchen.recovery.request` | Request a recovery (station scope) | – | ✓ | – | ✓ | – | – | – |
| `kitchen.recovery.review` | Review, reject, close; any station | – | – | – | ✓ | ✓ | – | – |
| `kitchen.recovery.authorise` | Authorise (never own request); any station | – | – | – | ✓ | ✓ | – | – |
| `kitchen.recovery.handoff` | Generate, hand off, release a Quinos reprint | – | – | – | ✓ | – | – | – |
| `kitchen.recovery.confirm` | Report receipt or unknown outcome | – | ✓ | – | ✓ | – | – | – |
| `kitchen.recovery.override` | Override the two-minute cooldown (refinement; reason and audit required) | – | – | – | (✓) | (✓) | – | – |
| `kitchen.expo.view` | (Phase 6A) Expo Display, operational and full-screen, read only; assigned stations, or all with `monitor.all` | (✓) | (✓) | – | – | – | – | ✓ |
| `kitchen.expo.supervise` | (Phase 6A) Expo for every station plus Supervisor Coordination Mode | – | – | – | ✓ | ✓ | – | – |
| `kitchen.analytics.allStations` | (6C.2 acceptance, **implemented**, not granted) Whole-kitchen analytics scope only; replaces `monitor.all` for analytics; no operational, investigation, recovery, exception, health or export access | – | – | – | ✓ | ✓ | – | – |
| `kitchen.analytics.view` | (Phase 6C.2, **implemented**, not granted) Kitchen Analytics Dashboard and the earlier-work view for the viewer's station scope (assigned stations, or all with `kitchen.analytics.allStations`): volume, quality, live attention, basic data-quality states | – | – | – | ✓ | ✓ | – | – |
| `kitchen.analytics.performance` | (6C.2, implemented, not granted) Timing KPIs, statistics control and duration charts on the dashboard | – | – | – | ✓ | ✓ | – | – |
| `kitchen.analytics.diagnostics` | (6C.2, implemented, not granted) Coverage, interruptions and data-quality detail on the dashboard (coverage also with `kitchen.health.view`) | – | – | – | (✓) | ✓ | ✓ | – |
| `kitchen.analytics.export` | (6C.1A design, not implemented) XLSX export of what the viewer can open | – | – | – | (✓) | ✓ | – | – |
| `kitchen.analytics.staff` | (6C.1A, **reserved**) Figures about named staff; privacy review first; never rankings | – | – | – | – | – | – | – |

Notes:

- **Separation of duties.**
  - The requester can never authorise their own request. Each shift therefore needs two people holding authorise, or a requester who is not a supervisor.
  - IT administrators get configuration and diagnostics, not decisions: no `decide`, `authorise` or `correct`.
  - Whoever can open Security Settings can grant any of these, including to themselves. That permission should stay with the owner or the security owner.
- **Cashier.** The Quinos native reprint is performed at the POS, often by a cashier. The portal records it through `recovery.handoff` (release) and `recovery.confirm` (receipt), normally held by the supervisor. Whether cashiers get investigation or recovery view is a business decision.
- **Display-only account.**
  - It has `monitor.station` only, plus a station assignment, and it can take no action (`test_display_only_and_restricted_accounts_cannot_change_progress`).
  - It may send screen receipts, which are not staff actions (Phase 4 decision). Use one account per screen, because receipts are per item and not per device.
- **Kitchen staff** at an acknowledgement-only station need only `monitor.station`, `monitor.acknowledge` and `monitor.cancel_ack`.
- **Expo (Phase 6A).** A pass screen needs `expo.view` plus a station assignment for each station it should judge; with fewer, its cards show **Partial view** and never a whole-order Ready. The `expo.*` settings stay with `monitor.configure`. Details: [phase6a-implementation.md](phase6a-implementation.md), section 8. Nothing was granted.
- **Manager.** `exceptions.rules` and `monitor.configure` are business configuration. The manager approves them, even where IT applies them.
- **Locally granted today.** The Phase 1A test accounts (`kitchen_test*`), and one staff user changed in the Security Settings save at 22:47:30 WIB on 2026-12-22. **The user confirmed on 2026-12-23 that this save was theirs** (section 11). `kitchen.recovery.override` is granted to no one.
- **Override.** `kitchen.recovery.override` is proposed for the duty manager or shift lead only, at most one or two people. It is never proposed for cooks or cashiers. It is separate from `authorise`, so an override never authorises its own copy.

---

## 7. MariaDB concurrency evidence and the fail-closed harness

### 7.1 Evidence preserved

`docs/kitchen-operations/evidence/mariadb-concurrency-2026-12-22/` holds:

- the summary reports before and after the deadlock fix;
- both console logs;
- every round's per-call rows;
- the fail-closed self-test output;
- an archive copy of the harness.

Credentials, grant lines and database fingerprints are deliberately left out (see the README there).

| Run | Calls | Deadlocks | Lock timeouts | Other errors | Audit |
|---|---|---|---|---|---|
| Before the fix | 93 | 23 (P5 R1) | 3 (expected) | 0 | clean |
| After the fix | 164 | 0 | 3 (expected, in the lock-timeout rounds) | 0 | clean: no duplicate cases, request ids, events or active lines; no lost updates |

A new test makes the fix regression-safe without MariaDB: `test_a_recovery_request_locks_the_send_row_first_and_never_locks_a_case_row_that_does_not_exist`.

- It swaps in an SQLite grammar that writes `FOR UPDATE` as a comment, then checks the order of statements in the query log.
- The first statement after the transaction begins must lock the send row.
- A recovery case row may be locked only by its id, and only after it exists.
- Both mutations were tried, and the test failed on each:
  - a locking read in `caseFor`;
  - removing the send-row lock.

  `RecoveryService.php` was restored byte for byte afterwards.

### 7.2 The harness now fails closed

Before Phase 5A, three weaknesses could let a run look clean when it was not:

- A worker that printed nothing became one `error:process` row. Its exit code and the number of its results were not checked.
- A round with no calls passed its `all()` checks without testing anything.
- A run that stopped part-way wrote no report.

Also, the before-fix run had no per-round "no unexpected database errors" expectation: its report lists 23 deadlocks but no failed expectation.

What changed in `run.py` and `kconc.php`:

| Failure | Now |
|---|---|
| Worker exits non-zero | `error:worker_exit` row; the round's "every worker completed" expectation fails |
| Worker prints no result | `error:worker_no_result` |
| Worker returns fewer results than items given | `error:worker_incomplete` per missing result |
| Worker hangs | Killed after `KCONC_WORKER_TIMEOUT` (180 s), `error:worker_timeout` |
| Round with no calls | "the round ran" fails |
| A required round never ran (13 rounds listed) | "required round … completed" fails |
| A stage stops (no rows from a check call, an exception) | The report is still written with `completed: false`, `stopped` and `result: FAIL` |
| Any failed expectation | `result: FAIL` and exit code 1 |
| Database errors in a round | Fail, except lock timeouts in the lock-timeout rounds |

Self-test (`KCONC_SELFTEST=1 python run.py failclosed`, SQLite only):

- sabotaged workers: silent exit, crash with exit 3, partial result, hang;
- an empty round;
- the missing required rounds.

**6 of 6 detected; the run fails with exit code 1.** A stop part-way (simulated: `p5setup` returning nothing) wrote `completed: false`, `result: FAIL` and exit 1. The normal self-test (`run.py all 3`) still passes: 94 calls and all expectations, exit 0. The MariaDB disposable database was not used in Phase 5A.

### 7.3 How fingerprints are taken, separately from the restricted workers

- **Separate processes.** `fingerprint` and `compare` run as their own processes. They are never workers.
  - `run.py` strips `KCONC_DB_USERNAME`, `KCONC_DB_PASSWORD` and `KCONC_CREDENTIALS_FILE` from their environment.
  - `kconc.php fingerprint` refuses to run if any of them is present. This was checked: exit 2, no file written.
- **Existing accounts, read-only.** The fingerprint uses the existing connections:
  - the application account (`mysql`), for `db_gfs_dashboard` and the default `test` schema;
  - the read-only Quinos account (`reports_mysql`), for `db_gundaling`.

  The connection guard allows only SELECT, CHECKSUM, SHOW and two PRAGMAs, and refuses a connection that points at the disposable database.
- **Content per table.**
  - Row count and InnoDB `update_time`.
  - `CHECKSUM TABLE` for tables up to 64 MB. Larger Quinos tables get count and update time only, to keep the run light.
  - A hash of each view definition.
  - The SHA-256 of `.env`.
- **When.** Taken before preparation and after the last round. The two are compared by table.
- **Workers are restricted the other way round.**
  - They connect only with the restricted account, to `gfs_kitchen_conc_disposable`.
  - The read-write guard refuses any statement that names `db_gfs_dashboard`, `db_gundaling`, `reports_mysql` or `test.`.
  - The privilege check, run before any work, requires grants on the disposable database only, and never prints the grant lines.
- **Limit.** For tables over 64 MB, a change that keeps the row count and happens after a server restart would show only through `update_time`, which InnoDB keeps in memory. The restricted account has no grant on those databases, so the risk is theoretical. It is still written down.

---

## 8. Storage, indexing, retention, polling and logging

### 8.1 Storage today (local, `kitchen:storage`, information_schema estimates)

There are 38 kitchen tables, about 13,000 rows and 7 MB. Most of that is the one-time look-back of 2,000 bills. No growth rate is projected yet: fewer than 7 days of collection.

| Table | Rows | Size | Growth driver |
|---|---|---|---|
| `kitchen_sales_line_snapshots` | 5,792 | 3.5 MB (636 bytes/row; indexes > data, 10 indexes) | Every sales line of types 1 and 4, so roughly the rate of `tbl_sales_lines` |
| `kitchen_item_routing_snapshots` | 3,385 | 608 KB | Versioned on change (`observed_to`); grows only when item routing changes |
| `kitchen_activity_events` | 711 | 304 KB | Quinos activity log entries of the kinds collected |
| `kitchen_bill_snapshots`, `kitchen_source_orders`, `kitchen_source_lines`, `kitchen_work_items` | 340–650 each | about 200–300 KB each | Bills and kitchen sends |
| Exceptions (6 tables) | about 1,000 | about 700 KB | Configuration exceptions dominate today (615 subjects) |
| Recovery (4 tables) | 0 | 256 KB (empty pages) | Low volume, by design (deliberate staff actions) |

A rough guide is about 0.65 KB per sales line in total. For each 1,000 sales lines a day, the 400-day proposal holds about 260 MB of sales-line snapshots, before bills, sends and work items. The real production volume is a gate G1 measurement.

### 8.2 Indexing

- Every query path used by the monitor, the Recovery Centre and the checkers has a covering or leading index:
  - work items by station, status and eligibility;
  - recovery cases unique by (send, station);
  - attempts unique by request id;
  - exceptions by fingerprint and status.
- The monitor caps a reply at `max_cards` 200.
- Observations:
  - `kitchen_item_routing_snapshots` has one index, (`quinos_item_id`, `observed_to`). The current-routing reads filter on `observed_to IS NULL` without an item id, so they scan the table. That is harmless at 3,385 rows growing only on configuration change. An index on `observed_to` would help only if the table grew by orders of magnitude. **No change made.**
  - `kitchen_sales_line_snapshots` carries 10 indexes, larger than its data. They serve investigation search (table, item, invoice, time). Review them after production search patterns are known. **No change made.**
- No index, view or table is added to Quinos (rule kept).

### 8.3 Retention

- Nothing is pruned except collector run records (30 days, and only while the collector schedule is enabled).
- The 400-day target is a proposal shown on System Health. `KitchenStorage::ALWAYS_KEPT` names what must survive any future pruning:
  - evidence of unresolved exceptions;
  - configuration history;
  - supervisor decisions.
- Recovery documents are stored JSON snapshots and are part of the audit: they should be kept with their case.
- **Fixed in 5A:** `kitchen:storage` and System Health did not measure the Phase 2, 4 and 5 tables (station events, category snapshots, the four recovery tables). They do now (section 10.2).

### 8.4 Polling frequency

| Poller | Interval | Reaches Quinos | Cost |
|---|---|---|---|
| Collector | 5 s active, 15 s idle, 60 s off-hours (trading hours 07:00–23:00, not confirmed) | Yes, SELECT only | About 10–15 SELECTs per cycle in steady state. The P7 budget is unmeasured on production. |
| Station or supervisor monitor | 5 s visible, 60 s hidden (configurable 3–60 s) | No | About 24–26 application queries per poll, about 10 of them framework or session |
| Screen receipts | Once per newly seen item batch, not per poll | No | One row per item, once |
| Integrity and workflow checks (`kitchen:check --scheduled`) | Scheduled; off by default | No (application data only) | — |

Example: 4 station screens and 1 supervisor screen at 5 s make 60 polls a minute, about 1,500 queries a minute on the application database, and none on Quinos. The rate limits are 240 feed calls and 120 actions a minute per staff member, and 30 recovery actions a minute.

### 8.5 Application logging

- **`user_page_logs`.** The 5-second feed poll is excluded while successful (`LogPageVisit::SKIP_WHEN_OK`), and refusals and errors are still logged. Staff actions are logged once each: acknowledge, progress, correct, recovery actions. ~~Screen-receipt posts are logged.~~ **Refinement (section 13.3):** successful screen-receipt posts are no longer page-logged (`kitchen.monitor.receipts` is in `SKIP_WHEN_OK`). Refused (403) and invalid (422) posts still are. The receipt itself is still recorded in `kitchen_work_items` (first receipt time and account), so the screen-observation history is unchanged.
- **`staff_audit_logs`.** One row per staff decision:
  - acknowledgement, each preparation action and correction;
  - each recovery action, rule or station change, and setting change;
  - each raw-evidence view.

  These duplicate the domain event tables (`kitchen_work_item_events`, `kitchen_recovery_events`) on purpose, for the portal-wide audit view. Growth is proportional to staff actions, not to polling.
- **Laravel log.** Only collector cycle failures are logged (`Log::warning` with the error code and exception class, no message or SQL). No stack trace or credential reaches the log from kitchen code.

---

## 9. Remaining discrepancies between the roadmap and the implementation

1. **Roadmap status line** said "Phase 3 is implemented locally, uncommitted". Phase 3 is committed (`fcc336d`); Phases 4, 5 and 5A are local and uncommitted. **Corrected** in the roadmap.
2. **Phase 4 report** listed `TXN_SOURCE_REMOVED_UNEXPECTEDLY` as not built. It was built in Phase 1A. **Corrected.**
3. **Recovery entry points.** ~~The roadmap says recovery starts "from an exception or a work item"; there was no Live Monitor link.~~ **Resolved in the refinements** (section 13.2).
4. **Mode switch mid-preparation.** ~~A station switched to acknowledgement-only left Preparing items that only a supervisor could close.~~ **Resolved in the refinements** (section 13.1).
5. **Missing, not explicitly deferred:**
   - exception merge and split;
   - `kitchen_station_categories`;
   - the audited re-route action;
   - `WF_MODIFIER_AMBIGUOUS`, `WF_MODIFIER_TRUNCATED`, `WF_QUANTITY_INCREASED` (as an exception), `TXN_VOID_NOT_OBSERVED`.

   Each is listed in its phase report, but none has an owner or a target phase. **Decision needed:** defer explicitly to Phase 6+, or drop.

   **Refinements:** the four codes are built (section 13.4). The other three are deferred explicitly, with proposed owners and acceptance requirements, in [backlog.md](backlog.md).
6. **Superseded designs** (2-minute rule, `kitchen.recovery.print`, ASCII 40 columns, `kitchen_reprint_requests`, the link-delay banner, ETag/304, the 3 s refresh, merged codes) are recorded in the phase reports. Phase 0 documents keep the original text, with "as implemented" notes. Those notes are now present in reprint-and-recovery.md, section 3.
7. **Every exit criterion** in the roadmap from Phase 1 onwards (shadow weeks, supervisor use, pilots, test prints) depends on gates G1–G3. None is met; none can be met locally.

---

## 10. Defects fixed in Phase 5A (within the accepted scope)

### 10.1 Recovery ignored a kitchen record removed in Quinos

- **Found by:** scenario I.
- **The defect:**
  - After Quinos deleted a kitchen order, unexpectedly or by cleanup, `RecoveryEvidence` still assessed the send as fully normal: no review, the same hash.
  - A supervisor could authorise a copy without the page saying that Quinos no longer holds the record.
  - The preview hash ignored the line's presence, so a preview taken before the removal stayed valid.
- **The fix** (`app/Services/Kitchen/Recovery/RecoveryEvidence.php`):
  - A new review reason, `source_removed`: "Quinos no longer holds this kitchen record (it was removed after the send). The copy is made from the local snapshot: a supervisor confirms with the station before it is authorised."
  - The line's presence is now part of the evidence hash.
- **What this does not change:**
  - The removal does not block recovery, because the sale is still active and the local copy is the evidence.
  - Nothing changes for present lines. All 348 local lines are `present`, and the column defaults to `present`.
  - Previews open at deployment time become stale once, because the hash changed.

### 10.2 The storage report missed six tables

- **The defect:** `KitchenStorage::TABLES` stopped at Phase 3. Station events, category snapshots and the four recovery tables were not measured on System Health or by `kitchen:storage`.
- **The fix:** they are added.

### 10.3 The harness could pass without testing

The fail-closed changes are described in section 7.2. The harness is a development tool, git-ignored, and it is not application code.

---

## 11. Decisions and approvals needed

1. **Confirm the Security Settings save at 22:47:30 WIB on 2026-12-22.** It is the reason the after-run fingerprint differs in `db_gfs_dashboard.security_permissions` (+6 rows) and `user_page_logs` (+7). It added these for one staff user:
   - `kitchen.recovery.confirm` and `kitchen.recovery.handoff`;
   - `print.test`, `print.summarySales`, `print.itemSales` and `print.receipt`.

   The concurrency correction is accepted subject to this confirmation.

   **Confirmed by the user on 2026-12-23: the save was theirs.**
2. **Approve or defer** the Phase 6 items proposed here. *(Approved and built in the refinements, section 13. The settings warning is no longer needed: a switch now applies to new work only.)*
   - store the station mode on each work item (a migration);
   - warn on a mode switch while items are Preparing;
   - a recovery link from monitor cards;
   - recovery events in the station history.
3. **Optional, small:** add `kitchen.monitor.receipts` to the page-log skip list (section 8.5). *(Done in the refinements.)*
4. **Assign owners or drop** the missing items in section 9.5. *(Codes built; the rest deferred in [backlog.md](backlog.md).)*
5. **The permission matrix** (section 6), for the security owner to adopt or amend. Nothing was granted.
6. **Still open from Phase 5:**
   - when to drop `gfs_kitchen_conc_disposable` and its account (both kept);
   - physical-printing acceptance;
   - gates G1–G3.

---

## 12. Files

Application (within the Phase 5 scope):

- `app/Services/Kitchen/Recovery/RecoveryEvidence.php`: the `source_removed` review, and presence in the hash.
- `app/Services/Kitchen/Health/KitchenStorage.php`: six more tables measured.

Tests:

- `tests/Feature/Kitchen/IntegrationAcceptanceTest.php` (new, 16 tests): scenarios A–I, duplicate protection, the lock-order regression, acknowledgement-only completion, and no Quinos connection.

Documents:

- this file;
- `evidence/mariadb-concurrency-2026-12-22/` (new);
- `phase5-implementation.md` (section 5: the new review and hash field);
- `phase4-implementation.md` (section 16.9 correction);
- `roadmap.md` (status line).

Development harness (git-ignored): `storage/app/kitchen-acceptance/mariadb-concurrency/run.py` and `kconc.php` (fail closed, fingerprint separation, self-test).

Not changed:

- `.env`, Quinos, Docker, nginx and Cloudflare;
- the release version;
- migrations (none added or edited);
- modules unrelated to kitchen operations.

---

## 13. Final refinements (2026-12-23)

The approved refinement brief had eight items. Each is listed below with what was built, how it was verified, and what was not done. The restrictions were the same as for Phase 5A: no production access, no Quinos writes, no physical printing, no deployment or commit, no `.env` change, no automatic activation, no release version change. One guarded kitchen migration was approved in the brief.

### 13.1 The workflow mode is stored on each station work item

**What it does:**

- `kitchen_work_items` gains `workflow_mode` (`preparation` or `acknowledgement`) and `workflow_mode_basis`.
- `WorkItemBuilder` records the station's `monitor.track_preparation` setting **when it creates the item**, with basis `configured_at_creation`. Unassigned items (station 0) get no mode.
- A later change to the station setting applies to **new work only**. An item created under preparation can still be started and finished after its station is switched to acknowledgement-only. The reverse also holds: an acknowledgement-only item stays acknowledgement-only.
- Monitor Settings says so: "A change applies to new work only: each item keeps the mode it was created with."
- A Start or Ready on an acknowledgement-only item is refused (`not_tracking`) with "This item records acknowledgement only (the workflow of its station when it was created)."

**Existing work (no silent inference):**

- The migration fills in a mode only where recorded preparation proves it: status preparing or ready, a preparation start, or started or ready portions. Those rows get `preparation` with basis `progress_recorded`.
- Every other existing row keeps **null, "not recorded"**. `WorkItem::resolveMode()` then uses the station's current setting, never writes it back, and reports `recorded: false`. The card shows "Mode not recorded: follows the current station setting".
- When the local migration ran, none of the 348 local rows had recorded preparation, so all stayed null. Nothing was inferred.
- No status, quantity, timing or event was changed. Preparation history and quantities are untouched.

**Tests:**

- `IntegrationAcceptanceTest::test_each_work_item_keeps_the_workflow_mode_it_was_created_with` (switch both ways, history and quantities kept);
- `IntegrationAcceptanceTest::test_work_without_a_recorded_mode_is_labelled_and_follows_the_current_setting`;
- `PreparationWorkflowTest` and `RecoveryCentreTest` were adjusted: they now change the setting **before** creating work, which is the approved behaviour.

### 13.2 Permission-controlled recovery entry points

**Live Monitor cards.**

- For holders of `kitchen.recovery.view` only, each card shows:
  - a **Recovery** link to the Recovery Centre page for that send and station;
  - a chip summarising that send's attempts, for example "Recovery: 1 authorised · 1 outcome unknown". It links to the latest attempt.
- The chip is amber when something needs attention: a pending request, an authorised copy, or an unknown outcome.
- Groups: pending, authorised, handed off, outcome unknown, receipt reported, recovery confirmed (an `operational_recovery_confirmed` event), closed (`RecoverySummary`).

**Station history** (`/kitchen/monitor/history`).

- A Recovery column lists each item's attempts with their state and a link to the Recovery Centre.
- A filter, "With a recovery attempt", shows only items with an attempt. It returns 403 without `kitchen.recovery.view`.

**No shortcut.**

- Both entry points only link to the existing Recovery Centre pages. Every request still goes through `RecoveryService`, with its preview hash, overlap refusal, cooldown, repeat review, supervisor authorisation (never one's own) and station scope.
- No card or history row can print, generate, hand off or authorise.
- Accounts without recovery view see neither the link nor the chip, and the feed carries no recovery data for them.

**Test:** `IntegrationAcceptanceTest::test_monitor_cards_and_station_history_show_recovery_state_and_link_only_to_the_recovery_centre`.

### 13.3 Logging optimisation

- `kitchen.monitor.receipts` is added to `LogPageVisit::SKIP_WHEN_OK`, next to the feed. A successful routine screen-receipt post is no longer written to `user_page_logs`.
- Refusals (403), invalid requests (422) and errors are still logged. Security events, staff actions, `staff_audit_logs` and the domain event tables are unchanged.
- The screen-observation history is not affected, because it never came from page logs: the first receipt time and account are stored on the work item.

**Test:** `KitchenMonitorTest::test_successful_screen_receipts_are_not_page_logged_and_the_receipt_history_stays_exact`. It checks: no page log on success; the receipt time and account are exact and not overwritten by a later receipt; no staff event; the status is unchanged; and the 403 and 422 posts are both logged.

### 13.4 The four outstanding exception codes

All four are raised by `WorkflowChecker`. They use the existing fingerprinting, observations, recurrence, burst grouping and supervisor decisions. All four are Quinos-evidence codes (`SOURCE_CODES`): while collection is stale they are neither raised nor cleared, and open ones are marked provisional. Each carries the paper finding (`PAPER_NOT_OBSERVABLE`). None changes a work item, a quantity or a card.

| Code | Severity | Raised when | Findings (evidence class) | Never |
|---|---|---|---|---|
| `WF_QUANTITY_INCREASED` | review | The linked sales line's quantity rose **after** the send, and Quinos now shows more (quantity − voidQuantity) than **all** kitchen lines linked to that sales line sent. The link must be confirmed (not weak). | `QUANTITY_ROSE` (confirmed, snapshot), `NO_AUTOMATIC_INCREASE` (rule) | Increases a preparation quantity. A difference already present at the first reconciliation is the matcher's `TXN_QUANTITY_MISMATCH`, not a rise. |
| `WF_MODIFIER_AMBIGUOUS` | review | A modifier sales line (child of the item's sales line, with no kitchen line of its own) is voided, its description is listed more than once in the kitchen line's `modifiers` text, and fewer of those listed modifiers are voided than are listed. | `MODIFIER_VOIDED` (confirmed), `MODIFIER_REPEATED` (uncertain) | Guesses which listed modifier was cancelled |
| `WF_MODIFIER_TRUNCATED` | review | A voided modifier is not among the complete names in a `modifiers` text cut at 255 characters. The last, possibly cut, part does not count as a name. | `MODIFIER_VOIDED` (confirmed), `MODIFIERS_TRUNCATED` (unavailable) | Assumes the station saw or did not see the modifier. A missing modifier in short (uncut) text is not called truncated. |
| `TXN_VOID_NOT_OBSERVED` | **info** | A negative sales line (a void) for an item that **had been sent** to the kitchen display, with fewer negative kitchen lines collected than voided, after the grace period, and only where kitchen-line monitoring covered the whole grace period. | `VOID_LINE_RECORDED` (confirmed), `SENT_TO_KITCHEN` (confirmed), `NO_VOID_SEND_COLLECTED` (unavailable, rule `NO_CANCEL_COMMUNICATION_INFERENCE`) | Concludes that staff were not told. The finding says: "This does NOT show that the station was not told … a paper void slip, the screen or a spoken message cannot be observed … The cancellation itself is taken from voidQuantity; nothing was changed." |

**Support in `WorkItemReconciler`.** A rise above what was sent is recorded as the work-item event `source_quantity_exceeds_sent`, with details `progress_changed: false` and the quantities unchanged. The checker then judges it against every send linked to the same sales line. A later send of the extra portions, once linked, therefore clears it.

**Clearing:**

- the quantity returns to what was sent;
- both ambiguous modifiers are voided;
- the void send is collected.

A cut in coverage means a void cannot be assessed, so it is not raised.

**Tests:** `WorkflowCodesTest`, 12 tests, including stale suspension, the coverage gap, an item never sent, a void with its void send, and a voidQuantity cancellation that is counted exactly once.

### 13.5 Recovery duplicate protection: the two-minute cooldown is restored

**The rule** (`RecoveryService::request`, inside the existing lock on the send row):

- Overlapping attempts that are still active are refused first (`overlapping`), as before.
- Otherwise, if a copy of any selected line was handed off (or, failing that, authorised) less than `kitchen.recovery.cooldown_seconds` ago, the request is refused (`cooldown`, 409, `retry_after_seconds`). The default is 120, and it is fixed in config, not `.env`.
- After the cooldown, the existing repeat rules apply unchanged: explicit repeat confirmation, a new reason, a supervisor review, then `confirm_repeat` by another supervisor.

**The override:**

- It needs the new permission `kitchen.recovery.override`, `override_cooldown=1` and a reason of at least 10 characters. A missing permission gets 403; a missing or short reason gets 422.
- It records a `cooldown_overridden` recovery event (class decision), a `kitchen_recovery.cooldown_override` audit row and a review requirement.
- The overrider still cannot authorise their own request.

**Retries.** No code path retries a request, a generation or a handoff automatically. A repeated handoff is answered `already_handed_off` and produces no second copy.

**Interface.** The Recovery Centre send page shows the cooldown and the seconds left. The override checkbox and its reason field are shown only to holders of the override permission, and only during the cooldown.

**Verification:**

- `IntegrationAcceptanceTest::test_the_two_minute_cooldown_applies_to_overlapping_copies_and_an_override_is_explicit_and_audited`;
- `RecoveryCentreTest`;
- simulator scenario S29, which now checks the refusal inside the cooldown.

### 13.6 MariaDB concurrency evidence, re-validated

`evidence/mariadb-concurrency-2026-12-22/harness/revalidate.py` re-derives every fail-closed rule from the stored per-call rows, without database access. The rules: every required round present and run; no worker failure; one result row per worker item; no deadlock; no database error except the provoked lock timeouts; rows equal the summaries; exactly one apply per item or attempt; no lost unversioned update; a repeated request id returns the same attempt; no item in two attempts; all audit duplicate counts 0; no lost work-item update; `.env` and the existing databases unchanged.

| Run | Rules | Failed | Reading |
|---|---|---|---|
| after-fix (2026-12-22) | 180 | 1 | Every concurrency rule passes: 0 deadlocks, 0 unexpected database errors, 0 missing worker results, 0 lost updates, 0 duplicate records. The one failure is "application and Quinos databases unchanged" (`security_permissions`, `user_page_logs`), which is the **user-confirmed** Security Settings save, not the harness. |
| before-fix | 153 | 8 | Fails, as it must: 23 deadlocks (the fixed defect), and Phase 4 rows not stored for that run |

With the refined code:

- the harness self-test on a SQLite scratch copy passes: 104 calls, 0 deadlocks, 0 database errors, 0 worker failures, all audits 0, existing data unchanged;
- the fail-closed self-test still detects 6 of 6 sabotaged cases.

Outputs: `selftest-phase5a-refinements.txt`, `failclosed-phase5a-refinements.txt` and `revalidation-*.txt` in the evidence folder.

**Superseded by section 14:** the fresh MariaDB run of the refined code was approved and made. What follows is the state before it.

*Not done at the time: a fresh MariaDB run of the refined code.*

- It needs `gfs_kitchen_conc_disposable` re-prepared with the new migration, and the brief requires approval before any reset of the disposable database.
- The refinements add no new concurrent write path to the tested rounds. The cooldown check runs inside the existing send-row lock, and the mode is written when a work item is created.
- No existing application or Quinos database was reset or written.

### 13.7 Deferred items

Exception merge and split, `kitchen_station_categories` and manual station re-routing are recorded in [backlog.md](backlog.md). Each entry has the reason for deferral, a proposed decision owner, dependencies, an earliest phase and numbered acceptance requirements.

### 13.8 Migration requirements

| | |
|---|---|
| File | `database/migrations/kitchen/2026_12_28_000001_add_kitchen_work_item_workflow_mode.php` |
| Guard | `KitchenMigrationGuard::assertSafe()`. It refuses unless the Phase 4 column `qty_started` exists (checked on real runs; `--pretend` runs no query). |
| Changes | Two nullable columns on `kitchen_work_items`: `workflow_mode` varchar(16) and `workflow_mode_basis` varchar(24). One `UPDATE` backfills only rows with recorded preparation. No index, no Quinos object. |
| Run | By hand: `php artisan migrate --database=mysql --path=database/migrations/kitchen --pretend` first, then without `--pretend`. Locally it ran as **batch 24**, after the pretend output was reviewed. |
| Rollback | `down()` refuses while any row has basis `configured_at_creation`, because dropping the column would make open work follow the current setting. Before any such row exists, it drops both columns. Never run an unscoped rollback. |
| Order | After `2026_12_27_000001` (Phase 5 recovery tables). The code checks `WorkItem::modeReady()` and works without the columns (mode "not recorded"), so code deployed before the migration is safe. |
| Production | Not run. Part of the kitchen migrations reviewed at deployment; gates G1–G3 still apply. |

### 13.9 Verification

| Check | Result |
|---|---|
| Full suite | **757 tests: 756 passed, 1 optional skip, 8,238 assertions** (baseline 742) |
| Simulator | `KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`: **98 checks, 0 failed** |
| Asset build | `npm run build` succeeded, run again after the two view fixes below; `public/hot` unchanged (SHA-1 compared before and after) |
| Browser | Headless Edge against the simulation server (synthetic data only), as the synthetic supervisor and cook. Pages: the monitor board with recovery chips at 1280, 768 and 390 px; the station history recovery filter and column, at 1280 px light and dark, scrolled, and at 390 px; the recovery send page during the cooldown (supervisor with override at 1280 and 390 px; cook without override at 768 px). Result: no console errors and no page-level horizontal scroll. Wide tables scroll inside their own container, as designed. |

Two display flaws found by the browser checks were fixed:

- **Station history:** a recovery reference wrapped at its hyphen ("RCV-" / "000008-01"). The reference and the Recovery Centre link now stay on one line.
- **Monitor card at 768 px** (pre-existing, Phase 3/4): the chip "sent while monitoring was interrupted" was clipped by the card edge. It now wraps.

Also fixed: a stray space before the full stop in the "Already recovered" notice (pre-existing, Phase 5).

### 13.10 Decisions still open

1. **Who receives `kitchen.recovery.override`.** The proposal is the duty manager or shift lead only, and no grant until the user decides. Nothing is granted.
2. ~~Approval for a fresh MariaDB run of the refined code.~~ Approved and made (section 14).
3. **Whether the cooldown length should stay fixed at 120 s** or become a Monitor Setting. Today it is in config only, so changing it needs a deployment.
4. **Owners and timing of the backlog items** ([backlog.md](backlog.md)).
5. Still open from earlier: dropping the disposable database and its account, physical-printing acceptance, gates G1–G3.

### 13.11 Files (refinements)

**Application:**

- `app/Models/Kitchen/WorkItem.php`, `app/Services/Kitchen/Monitor/WorkItemBuilder.php`, `MonitorFeed.php`, `Preparation.php`, `KitchenSettings.php`: the workflow mode.
- `app/Services/Kitchen/Recovery/RecoverySummary.php` (new), `app/Http/Controllers/Kitchen/MonitorController.php`, `resources/views/kitchen/monitor/_board.blade.php`, `resources/views/kitchen/monitor/history.blade.php`, `resources/js/pages/kitchen-monitor.js`: the entry points.
- `app/Http/Middleware/LogPageVisit.php`: logging.
- `app/Services/Kitchen/Monitor/WorkflowChecker.php`, `WorkItemReconciler.php`, `app/Services/Kitchen/Exceptions/ExceptionCatalogue.php`: the four codes.
- `app/Services/Kitchen/Recovery/RecoveryService.php`, `app/Http/Controllers/Kitchen/RecoveryController.php`, `resources/views/kitchen/recovery/show.blade.php`, `app/Http/Controllers/SecuritySettingController.php` (permission label), `config/kitchen.php`: the cooldown.
- `app/Services/Kitchen/Simulation/KitchenSimulator.php`: S29 cooldown check.
- `database/migrations/kitchen/2026_12_28_000001_add_kitchen_work_item_workflow_mode.php` (new).

**Tests:** `WorkflowCodesTest` (new), `IntegrationAcceptanceTest`, `KitchenMonitorTest`, `PreparationWorkflowTest`, `RecoveryCentreTest`, `NoPreparationCategoryTest` (migration step count), `KitchenSafetyTest` (migration file count).

**Documents:**

- this section;
- [backlog.md](backlog.md) (new);
- the evidence folder (re-validation and self-tests);
- "as implemented" notes in `reprint-and-recovery.md`, `workflow-and-statuses.md`, `order-integrity.md` and `phase5-implementation.md`;
- the roadmap status.

**Not changed:** `.env`, Quinos, Docker, nginx and Cloudflare, the release version, and modules unrelated to kitchen operations.

## 14. Final MariaDB concurrency verification (2026-12-23)

Approved by the user: reset and re-prepare **only** `gfs_kitchen_conc_disposable`, then run the complete refined harness. The evidence and its re-validation are in [evidence/mariadb-concurrency-2026-12-22/](evidence/mariadb-concurrency-2026-12-22/README.md) (section "Final Phase 5A verification").

### 14.1 Before the reset

The new read-only `kconc.php inventory` checked, and found no problem:

- **Server.** The development server; the same server as the application database; MariaDB 10.5.6, REPEATABLE-READ.
- **Database and account.** The database name is exact. The restricted account has USAGE globally and privileges on the disposable database only. It has no grant option and sees no other database except the empty default `test` schema, which was accepted earlier and is proven unchanged. Grant lines are parsed, never printed.
- **Objects.** 69 tables, each a copy of the simulation schema or a harness table. No views, routines, triggers or events.
- **Data.** The 2026-12-22 preparation record is present. All 8 staff accounts are synthetic (`sim_*`), with no reference to another staff id. `users` is empty.

All earlier evidence was archived first (git-ignored `archive-2026-12-22/`, 21 checksums verified). `kconc.php reset` refuses without `KCONC_RESET_CONFIRM=gfs_kitchen_conc_disposable` and a clean inventory. It dropped the 69 tables by fully qualified name and checked that the database was empty. No other database, no account privilege and no `.env` was touched.

### 14.2 The run

Run `python run.py all 6`, 00:41:54–00:46:29 WIB: 18 rounds, 228 concurrent calls.

| Area (brief) | Rounds | Result |
|---|---|---|
| Phase 4 preparation concurrency; partial quantity updates | P4 R1–R4 | Passed. Each item applied once; every unversioned partial update counted. |
| Workflow mode changes during active preparation | P4 R5 | **Failed: one deadlock** (14.3). Every Ready applied, each item kept its recorded mode, no lost update. |
| Duplicate and overlapping recovery requests; concurrent supervisor authorisations; simultaneous handoffs and receipt confirmations | P5 R1–R5 | Passed |
| Two-minute cooldown enforcement | P5 R6, C1 | Passed. 12 refused `cooldown`; 6 overrides without the permission refused `not_permitted`; a repeat after 120 s accepted without override. |
| Concurrent cooldown override requests | P5 R7 | Passed. Exactly one override copy per delivered copy; a duplicate request id returned the same attempt; short reasons refused. |
| Self-authorisation rejection, including override users | P5 R8 | Passed. The requesting lead was refused `self_authorise` despite holding the override permission. One authorisation per copy, never by the requester. |
| Transaction rollback and controlled lock timeouts | P4 F1–F2, P5 F3–F5 | Passed. 3 deliberate lock timeouts and 3 injected failures; nothing left behind; retries succeed. |
| Fail-closed harness validation | self-test | Passed. 6 of 6 sabotage cases detected; the run fails with exit 1. |

`kitchen.recovery.override` was held only by two synthetic shift leads, `sim_lead1` and `sim_lead2`. The harness creates them in the disposable database for R7 and R8. **No real staff account was given the permission.** The cooldown stayed at 120 s from configuration (`cfg` was checked before R6).

### 14.3 Defects found and fixed

1. **The override version invariant was broken.**
   - Found by the SQLite self-test of the new rounds, before the MariaDB run.
   - Root cause: an override request writes two attempt events (`requested`, `cooldown_overridden`), but the attempt started at version 1. Phase 5 requires one event per version step.
   - Fix: an overridden attempt starts at version 2 (`RecoveryService::request`).
   - Regression: an assertion in the `IntegrationAcceptanceTest` cooldown test.
2. **Settings deadlock (P4 R5).**
   - What happened: two configurers switched HOT's preparation tracking at the same instant, the first change for that station. The winner's change record has old value *null*, so there was no station row.
   - Root cause: `KitchenSettings::write()` reads the row with `FOR UPDATE`. Under REPEATABLE-READ, a locking read that finds no row takes a gap lock. Both transactions held one, so both inserts waited on each other (error 1213). The loser saw a database error instead of "changed by someone else". This is the same class as the Phase 5 `caseFor` defect (section 7.1).
   - Fix: setting changes now take turns on one named lock: `GET_LOCK('<database>.kitchen_settings', 10)` on MySQL/MariaDB, released in `finally`. *Hardened in section 15.1: its own class, the name `gfs_kitchen_settings:<database>`, explicit checks and tests.* SQLite already admits one writer. The transaction starts after the lock, so it reads every change committed before it. A change that waits more than 10 s is refused as "being saved by someone else", which the Monitor Settings form already shows.
   - Also fixed: the cached settings are now discarded inside the transaction. Before, a value read earlier in the same request could pass the stale check: a lost update this race could not show, because the loser deadlocked.
   - Regression test: `KitchenMonitorTest::test_a_setting_change_is_judged_against_the_stored_value_not_one_read_earlier`. It fails without the fix.
   - The only caller is `MonitorController::updateSetting`, with no outer transaction.

### 14.4 Retest of the affected round (no reset)

`python run.py retest-p4r5 5 4` runs on the database the final run left. In each of 5 iterations, HOT is first reset to the system default, so both concurrent switches again meet a missing station row. Then the whole P4 R5 round runs.

**Result: PASS.**

- 30 calls: 0 deadlocks, 0 database errors, 0 worker failures.
- Every switch race ended `changed` + `refused:stale`, with one change record.
- Every Ready applied and the modes were kept.
- The whole-database audit is 0.
- Application and Quinos databases are unchanged against a baseline taken just before the retest.

The first pass also passed every round (30 calls, 0 deadlocks). It compared against the final run's baseline, and that comparison listed `user_page_logs`: two Security Settings visits on `127.0.0.1:8000` by a signed-in staff account at 00:50:13–15 WIB. That was between the two runs, while no harness was running. The harness makes no HTTP requests and its account cannot reach that database. The retest now takes its own baseline. The comparison with the older baseline stays in the report, to be read by hand.

### 14.5 Acceptance criteria

| Criterion | Final run | After the fix |
|---|---|---|
| Zero unexpected deadlocks | 1 (P4 R5, the settings defect) | **0** (retest; every other round of the final run 0) |
| Zero unexpected database errors | 1 (the same deadlock); the 3 lock timeouts were deliberate | **0** |
| Zero duplicate records | 0 (all audit duplicate counts) | 0 |
| Zero lost updates | 0 | 0 |
| Zero missing worker results | 0 | 0 |
| All deliberate failures handled correctly | yes: 3 lock timeouts, 3 injected failures, all rolled back | not rerun (unchanged code path) |
| Existing application and Quinos data unchanged | yes | yes (own baseline) |
| All expected validation rules pass | 290 rules, 5 failed (all the P4 R5 deadlock) | retest 145 rules, 0 failed |

*At the time:* a second complete run with the settings fix had not been made. It was approved and made next: see section 15, which also hardens the lock described in 14.3 (its own class, explicit checks, tests).

### 14.6 Verification

| Check | Result |
|---|---|
| Full suite | **758 tests: 757 passed, 1 optional skip, 8,244 assertions** (757 before; +1 regression test) |
| Simulator | `KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`: **98 checks, 0 failed** |
| Asset build | `npm run build` succeeded; `public/hot` unchanged (SHA-1 compared before and after) |
| Harness self-test (SQLite scratch copy) | PASS: 128 calls, 0 errors, all audits 0 |
| Fail-closed self-test | 6 of 6 sabotage cases detected; exit 1 as required |
| Offline re-validation | final 290 rules / 5 failed (the deadlock); retest 145 / 0; the earlier runs unchanged |

### 14.7 Files

- `app/Services/Kitchen/Monitor/KitchenSettings.php`: the named write lock, and the cache discarded inside the transaction.
- `app/Services/Kitchen/Recovery/RecoveryService.php`: an override attempt starts at version 2.
- `tests/Feature/Kitchen/KitchenMonitorTest.php` (+1 test), `tests/Feature/Kitchen/IntegrationAcceptanceTest.php` (+1 assertion).
- The harness (git-ignored working copy, archive copy in the evidence folder). New commands: `inventory`, `reset`, `p4setting`, `p4settingstate`, `p4settinghistory`, `p4available`, `p5delivered`, `p5who`, `cfg`. New rounds: P4 R5 and P5 R6–R8, C1. New mode: `retest-p4r5`. Audit additions.
- `evidence/mariadb-concurrency-2026-12-22/`: final, retest and first-pass reports, logs, per-call rows, re-validation outputs; `harness/revalidate.py` with the modes `final`, `retest-p4r5` and `retest-p4r5-run1`.

**Not changed:** `.env`, account privileges, any database other than `gfs_kitchen_conc_disposable`, Quinos, the cooldown (120 s, configuration), the grant of `kitchen.recovery.override` (nobody real), physical printing, the release version. No commit. Phase 6 not started.

## 15. Final complete MariaDB run and the named settings lock (2026-12-23)

Approved by the user: reset and re-prepare **only** `gfs_kitchen_conc_disposable` once more. Then run every round against the refined code, including the settings fix, and add named-lock regression scenarios. Evidence: [evidence/mariadb-concurrency-2026-12-22/](evidence/mariadb-concurrency-2026-12-22/README.md), section "Final complete run", and its "Which run is which" table.

### 15.1 The named lock, hardened

The lock from 14.3 is now its own class, `app/Services/Kitchen/Monitor/SettingsWriteLock.php`, used by `KitchenSettings::set`:

| Requirement | How it is met |
|---|---|
| Acquisition checked explicitly | `acquire()` returns true only when `GET_LOCK` returned exactly 1. A 0 (wait ran out) or NULL (error) means nothing is written: `SettingBusy`. It is a `StaleSetting`, so Monitor Settings shows "Another change … is being saved. Review it and try again." |
| Bounded wait | `kitchen.monitor.settings_lock_seconds = 10` in `config/kitchen.php` (fixed, no `.env` key), clamped to 1–30 s |
| Failed acquisition prevents the update | the refusal is thrown before the transaction; no release is attempted for a lock that was not taken |
| Held while writing | inside the transaction, before the first read, `holds()` checks `IS_USED_LOCK(name) = CONNECTION_ID()`. Laravel reconnects at `BEGIN` on a lost connection; a connection re-opened after the lock was taken is refused and rolled back. |
| Released on the same connection, after the transaction | `release()` runs in `set()`'s `finally`, on the same connection object, after `transaction()` has committed or rolled back. It never throws, so it cannot hide the original error. Two cases are logged as a warning: a release that finds the lock not held, and a lost connection (the server then frees the session's locks). |
| Not inside a caller's transaction | `acquire()` refuses (`LogicException`) when a transaction is already open, because the snapshot could predate the lock. The only caller, `MonitorController::updateSetting`, opens none. |
| Namespaced | the name is `gfs_kitchen_settings:<database>`. Above 64 characters it keeps a prefix and a SHA-256 fragment of the whole name. The application database and the disposable database never share a lock. |
| SQLite | no named lock (one writer at a time already); tests and the simulation are unchanged |

**Tests:** `tests/Feature/Kitchen/SettingsWriteLockTest.php`, 3 tests, 55 assertions.
- A recording lock proves the order on one connection: acquire (outside the transaction), holds (inside it), release (after it).
- That order is checked on every path: success; same value; reset without a row; stale; validation rollback; injected error rollback; a later change on the reused connection.
- A turn that is not granted writes nothing and releases nothing.
- A turn lost inside the transaction is refused and rolled back.
- Name scoping and the clamp are also covered.

The real `GET_LOCK` is exercised on MariaDB (15.3).

### 15.2 Harness: server identity without a hostname in the repository

The development PC hostname is removed from the harness. Every MariaDB command needs `KCONC_EXPECTED_HOST`, supplied by the operator at run time:
- there is no default and no fallback;
- the comparison with `@@hostname` is exact, and surrounding spaces are refused;
- the value is never printed.

Checked: missing → refused; blank → refused; wrong → refused ("hostname is not the development server"); right → passes. The other server checks are unchanged: same server as the application database, database name, account, privileges. The repository now contains no hostname (tracked and unignored files searched).

### 15.3 Before the reset, the reset, and the run

- **Archive.** Everything was archived (git-ignored `archive-2026-12-23-before-complete-run/`, 131 files including a copy of the evidence folder, checksums verified). The two earlier archives were verified again.
- **Inventory.** Repeated, with no problem found. The development server, and the same as the application server. Only the disposable database is granted, with no grant option. 69 harness tables; no views, routines, triggers or events. All 10 staff accounts are synthetic, with no foreign references.
- **Reset.** It dropped those 69 tables only and found the database empty. No privilege, `.env` or other database was touched.
- **Harness checks before the reset.** These ran on the used database and are not evidence. The new named-lock rounds were dry-run once. They were then run against a deliberately broken build (release removed): 27 expectations failed, so the rounds detect a leaked lock. The file was restored and its checksum verified.
- **The run.** `python run.py all 6`, 01:30:38–01:35:39 WIB: **PASS.**

| Area | Rounds | Result |
|---|---|---|
| Phase 4 preparation, partial quantities | P4 R1–R4 | each item applied once; unversioned partial updates all counted |
| Mode switch during active preparation (the earlier failure) | P4 R5 | **one `changed`, one `refused:stale`, no deadlock**; every Ready applied; modes kept |
| Duplicate and overlapping requests; authorisations; handoffs; receipts | P5 R1–R5 | one attempt per request id; no item in two attempts; one decision, handoff and receipt per attempt |
| Cooldown and its expiry | P5 R6, C1 | 12 `cooldown`, 6 `not_permitted`; a repeat after 120 s accepted |
| Concurrent overrides | P5 R7 | one override copy per delivered copy; 2 short reasons refused |
| Self-authorisation, including override holders | P5 R8 | `self_authorise` refused; one authorisation per copy, never by the requester |
| Rollback and lock timeouts | P4 F1–F2, P5 F3–F5 | 3 deliberate lock timeouts, 3 injected failures; nothing left behind |
| First changes at different stations | NL R1 | 7 first-time rows at once: 7 `changed`, serialised, slowest 113 ms |
| Lock held elsewhere | NL R2 | 3 `refused:busy` after the bounded 2 s, nothing written; retries succeed |
| Other database namespace | NL R3 | not blocked: 3 `changed`, 14–44 ms |
| Every path on one connection | NL S1 | all 10 paths as expected; no lock left on this or another session after each; GET_LOCK and RELEASE_LOCK outside transactions; lock held while writing |

### 15.4 Acceptance

| Requirement | Result |
|---|---|
| Zero unexpected deadlocks | **0** (253 calls) |
| Zero unexpected database errors | **0** (the 3 lock timeouts are the deliberate F rounds) |
| Zero missing worker results | **0** |
| Zero duplicate records | **0** (every audit duplicate count) |
| Zero lost updates | **0** |
| All intentional failures handled | yes: lock timeouts, injected failures, busy refusals, validation and exception rollbacks, all without residue |
| All expected validation rules pass | **170 of 170** harness expectations; offline re-validation **406 rules, 0 failed** |
| Existing application and Quinos data unchanged | yes (separate read-only fingerprint processes) |

The fail-closed self-test still detects 6 of 6 sabotage cases. The SQLite self-test passes (145 calls).

`kitchen.recovery.override` is held only by the synthetic `sim_lead1` and `sim_lead2` in the disposable database. **No real account was given it.** The cooldown stays at 120 s in configuration. The disposable database is kept (69 tables), to be dropped by hand after review. **Another reset needs a new approval.**

### 15.5 Verification

| Check | Result |
|---|---|
| Full suite | **761 tests: 760 passed, 1 optional skip, 8,299 assertions** (758 before; +3 `SettingsWriteLockTest`) |
| Simulator | `KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify`: **98 checks, 0 failed** |
| Asset build | `npm run build` succeeded; `public/hot` unchanged (SHA-1 compared before and after) |
| MariaDB complete run | PASS: 253 calls, 0 deadlocks, 170/170 expectations |
| Offline re-validation | complete 406 rules / 0 failed; the earlier runs unchanged (final 290/5, retest 145/0, retest run 1 145/1, after-fix 180/1, before-fix 153/8) |
| Harness self-tests | SQLite self-test PASS (145 calls); fail-closed 6 of 6 detected |

### 15.6 Files

- `app/Services/Kitchen/Monitor/`:
  - `SettingsWriteLock.php` and `SettingBusy.php` (new);
  - `StaleSetting.php` (no longer final, so `SettingBusy` extends it);
  - `KitchenSettings.php` (uses the lock; the docblock of `DEFINITIONS` is back in place).
- `config/kitchen.php`: `monitor.settings_lock_seconds`.
- `tests/Feature/Kitchen/SettingsWriteLockTest.php` (new).
- The harness: `KCONC_EXPECTED_HOST`, the named-lock commands (`nlsetting`, `nlsettingstate`, `nlhold`, `nlsequence`), the rounds `nl-r1`–`nl-r3` and `nl-s1`, and the `nl-dryrun` mode. The archive copy is in the evidence folder.
- Evidence: `*-complete*`, `harness-check-*`, `revalidate.py complete`, README "Which run is which".

**Not changed:** `.env`, account privileges, any database other than `gfs_kitchen_conc_disposable`, Quinos, production, physical printing, the release version. No commit. Phase 6 not started.
