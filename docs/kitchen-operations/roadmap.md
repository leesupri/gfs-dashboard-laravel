# Roadmap: staged implementation

Status: **Phase 0 documentation approved for local development (2026-12-22). Phase 1, Phase 1A and Phase 2 are committed (Phase 2 accepted with refinements, delivered in Phase 3). Phase 3 is implemented locally, uncommitted, awaiting review.** Gates G1–G3 are mandatory **before the collector connects to production Quinos or the module is activated in production**. They do not block local development against the local Quinos copy and synthetic fixtures. The collector refuses a production source unless `KITCHEN_ALLOW_PRODUCTION_SOURCE=true` is set, and that is set only after G1–G3 are signed off.

**The primary operational deliverable is Phase 1A, the Exception Management Centre and Order Investigation** ([exception-management.md](exception-management.md)). It follows directly on the read-only collector. Everything after it (routing, station screens, recovery tickets) feeds the same exception and evidence model.

Principles for every phase:

- Paper kitchen tickets stay the production system and stay unchanged. Replacing paper is **not** part of this roadmap, and it would need a separate business decision.
- Quinos is read-only from Laravel. No Quinos schema change is made at any phase.
- No physical paper printing is ever reported as successful because a kitchen record exists.
- Each phase ships on its own branch with tests, is reviewed, and is committed by the user. It is deployed only after approval, through `deploy-update.ps1`.
- Each feature sits behind a flag that is off by default, with an explicit rollback.
- The v1.1.4 baseline (495 tests) stays green, and the existing reports, the Report Cache and Recipe Studio are untouched.

---

## Overview

```mermaid
flowchart LR
    P0[Phase 0<br/>Docs] --> G1{G1<br/>Prod read-only<br/>checks}
    G1 --> G2{G2<br/>Configuration<br/>decision}
    G2 --> G3{G3<br/>Operator test}
    G3 --> P1[Phase 1<br/>Shadow collector]
    P1 --> P1A[["Phase 1A<br/>Exception Management Centre<br/>and Order Investigation"]]
    P1A --> P2[Phase 2<br/>Routing and<br/>config integrity]
    P2 --> P3[Phase 3<br/>Station screens<br/>pilot]
    P3 --> P4[Phase 4<br/>Cancellations and<br/>integrity tuning]
    P4 --> P5[Phase 5<br/>Recovery tickets]
    P5 --> P6[Phase 6<br/>Expo, served,<br/>rollout]
    P1A -.-> F1[(Future, optional:<br/>Windows Printer Monitor)]
```

---

## Phase 0: technical foundation (this folder)

| | |
|---|---|
| Deliverables | The eleven documents, including the Exception Management Centre and Order Investigation design ([exception-management.md](exception-management.md)), the ER diagram ([database-design.md](database-design.md), section 3), this roadmap, and the operator test checklist ([production-verification.md](production-verification.md), Part B) |
| Changes | Documentation only. No code, migration, service, printer configuration change, polling or deployment. |
| Exit | The documents are reviewed and accepted, and open questions are assigned |

## Gate G1: production read-only checks

| | |
|---|---|
| Work | Run Part A (P1–P9) of [production-verification.md](production-verification.md) outside 08:30–18:00 WIB, plus the Report Cache check 7.1 |
| Exit | Results recorded. Every difference from the local copy is reflected in the documents (markers **[Prod?]** → **[Prod]**). Collector and live-lookup query timings are within budget. Terminal clock spread recorded. |

## Gate G2: configuration decision (business plus Quinos administrator)

| | |
|---|---|
| Decide | Which preparation stations exist. Whether each one gets a Kitchen Display printer in Quinos, assigned in item Printer 1–4 (option A in [architecture.md](architecture.md), section 5.1). Which items are intentionally not prepared. |
| Who changes Quinos | The Quinos administrator, in Quinos itself, **not** Laravel. Not part of any portal release. |
| Risk to accept | `send()` runs before paper printing without error handling around it ([quinos-integration.md](quinos-integration.md), section 2.1). Start with **one** item and one station, during a quiet period, with paper printing watched. |
| Rollback | Clear the item's KDS printer slot, or unset `kitchenDisplay`. Paper is unaffected either way. |
| Exit | A written decision. Changes, if any, made and noted with date and time, so the routing snapshots can be checked against them. |

Phase 1A does not depend on the outcome of G2: investigation and incidents work with whatever routing exists. G2 must still be **decided** (including "no change for now") before the collector connects to production Quinos, so that the configuration snapshots have a known baseline.

## Gate G3: operator test

| | |
|---|---|
| Work | Part B (T1–T16) of [production-verification.md](production-verification.md), supervised |
| Exit | Every expected behaviour confirmed or the documents corrected. Paper unaffected in every test (T15), confirmed by a person at the printer. Terminal clock offsets noted (T16). |

---

## Phase 1: read-only collector, shadow mode

Status: implemented for local development (2026-12-22), awaiting review. See [phase1-implementation.md](phase1-implementation.md). Shadow running against production starts only after G1–G3 and approval.

| | |
|---|---|
| Build | Migrations for the snapshot, history, bill relation, collector, coverage, terminal clock and link tables (app DB only). The `kitchen:collect` command, per [performance-and-safety.md](performance-and-safety.md), section 2. The matcher, including duplicate-item groups. Coverage periods and collector clock bounds. A daily comparison report for supervisors. |
| Not built | User-facing investigation pages, exceptions UI, station screens, workflow and printing |
| Flags | `KITCHEN_COLLECTOR_ENABLED=false` and `KITCHEN_ALLOW_PRODUCTION_SOURCE=false` by default. Local development uses the local Quinos copy and synthetic fixtures. Connecting to production Quinos, or activating the module in production, requires gates G1–G3 and approval. |
| Tests | A read-only guard (no write SQL), MySQL 5.0 syntax constraints, latin1 fixtures, watermark and crash re-read, removed-by-Quinos handling, coverage gap recording, backoff and circuit, the lock against overlap, and the matcher passes and duplicate groups with the local trial cases |
| Exit | 2 weeks of shadow running. Collector lag p95 < 15 s. Quinos query times within the P7 budget, with no POS slowdown reported. At least 95 % of kitchen lines linked with high confidence. Coverage periods continuous apart from explained gaps. |

## Phase 1A: Exception Management Centre and Order Investigation (primary deliverable)

Status: implemented and accepted for local development (2026-12-22, commit `feea00c` plus the uncommitted local acceptance). See [phase1a-implementation.md](phase1a-implementation.md). The live Quinos lookup, notifications and exception merge/split are not built. Cause grouping was added in Phase 2 (`ROUTING_CAUSE`).

| | |
|---|---|
| Build | The Order Investigation page: search on local snapshots, identity, items, kitchen records, paper and print activity, timeline, findings, related records ([exception-management.md](exception-management.md), sections 3–6). The Exception Management Centre: the exception tables, fingerprint grouping, observations, cause and burst grouping, recurrence, lifecycle, assignment, notes, resolution reasons and audit (section 7). Manual incident reporting (section 8). The transaction integrity exceptions that need no station mapping (`TXN_*`, `ROUTING_NAME_*`, `COL_*`). The route permissions in section 2, **granted manually**. |
| Not built | The bounded live Quinos lookup stays **off** (behind its own flag) until P7 confirms its query costs and a supervisor approves it. Station screens. Printing. |
| Rules | Every finding has an evidence class and a source. Paper printing is always "Not observable" unless a staff statement exists. Historical searches use local snapshots only. |
| Tests | Evidence-class assignment for each finding type, the paper-wording rule (a kitchen record never produces "printed"), fingerprint grouping with no duplicate exceptions, recurrence after closing, permission checks for every decision, append-only notes and events, clock correction and uncertain ordering, duplicate-item groups, coverage labelling, and the search indexes |
| Exit | 2–4 weeks of supervisor use. Every exception from Phase 1 shadow data reviewed through the Centre. At least one manual incident fully investigated end to end. No duplicate alerts for one condition. Supervisors agree that the evidence classes are understandable. |

## Phase 2: station routing and configuration integrity

Status: implemented for local development (2026-12-22), committed (`63ca19a`), accepted subject to refinements that were delivered in Phase 3 (category no-preparation rules with item overrides, configurable freshness and change window, unverified configuration findings). See [phase2-implementation.md](phase2-implementation.md). Not built: the re-route action, `kitchen_station_categories`, bulk resolution of a cause group's children.

| | |
|---|---|
| Build | `kitchen_stations` and `kitchen_station_printers` with a supervisor UI. The decomposition algorithm ([station-routing.md](station-routing.md), section 3). The no-preparation rules. The configuration integrity checks ([order-integrity.md](order-integrity.md), section 2), raising exceptions in the Centre. |
| Built | Station Management with drafts, review-and-apply, assignment history and audit (`kitchen.stations.view` / `kitchen.stations.manage`, granted manually). Printers & Routing: printer inventory, item routing diagnostics (Kitchen Display and paper kept apart), station text, terminal mappings, evidence freshness. The deterministic resolver. The configuration check in `kitchen:check`. `TXN_ROUTING_UNCERTAIN`. `ROUTING_CAUSE` cause grouping. Suggested investigation steps per finding. Send-time vs current routing on the investigation page. |
| Exit | The supervisor confirms the mapping and exclusions. No unexplained `ROUTING_*` or `CFG_*` exceptions. Open business decisions: [phase2-implementation.md](phase2-implementation.md), section 9. |

## Phase 3: station screens (pilot)

| | |
|---|---|
| Build | Work items. The local workflow and status history ([workflow-and-statuses.md](workflow-and-statuses.md)). The station feed endpoint and screens. The link-delay banner. `WF_*` exceptions go to the Centre. |
| Built (local, awaiting review) | Live Kitchen Monitor: work items per kitchen line per station with display eligibility and timing basis; supervisor view, station view and full-screen display; per-station acknowledgement (idempotent, first wins, portal only); configurable thresholds per station; `WF_ACK_OVERDUE` and `MONITOR_CAUSE` in the Exception Centre; Monitor Settings with history; four `kitchen.monitor.*` permissions (granted manually); isolated development simulation (`kitchen:simulate`). See [phase3-implementation.md](phase3-implementation.md). 669 tests (668 passed, 1 skipped). Not built: Preparing / Ready / bumping, expo, reprint, sound or email alerts, the link-delay banner as a separate element (coverage and collection state are shown instead). |
| Pilot | One station, with **paper still used as the primary ticket**. The screen is an addition. |
| Exit | 2–4 weeks of pilot with staff feedback. No missed items attributable to the screen. Timings available. |

## Phase 4: cancellations and integrity tuning

| | |
|---|---|
| Build | The cancellation matrix and alerts on the station screens. Grace-period and burst-threshold tuning on production timings. |
| Exit | Exceptions are reviewed daily for 2 weeks. False-positive rate agreed acceptable. Grace period tuned on the P6 timings. |

## Phase 5: recovery tickets

| | |
|---|---|
| Build | Option B (browser thermal print) from [reprint-and-recovery.md](reprint-and-recovery.md), with every control in section 3, startable from an exception or a work item. Option C only after a separate approval and network check. |
| Exit | Audited test prints on a non-production printer, then a supervised trial |

## Phase 6: expo, served and rollout

| | |
|---|---|
| Build | Expo and pass view (order complete when every station is Ready), Collected and Served steps, performance metrics, and further stations |
| Exit | Per-station rollout sign-off |

## Future, optional: Windows Printer Monitor

| | |
|---|---|
| What | A read-only agent on the Windows PCs that host kitchen printer queues. It reports spooler, queue and print-event diagnostics as `printer_monitor` findings ([exception-management.md](exception-management.md), section 11). |
| Not before | Phase 1A is in use. A separate approval, because it is a new production component and needs the Windows `PrintService/Operational` log enabled on those PCs. A feasibility check that Quinos printing produces normal spooler jobs. |
| Limit | Spooler events show that a job reached the printer port, not that paper came out. |

---

## Open questions (owners to be assigned at Phase 0 review)

1. Which preparation stations exist, and which paper printer corresponds to each (G2)?
2. Is any Quinos KDS screen (`kds`, `kds-station`, `kds-expo`) in use on production, and where? Its use affects cleanup and the source statuses.
3. Is "Take Away Food" (item 101, the bulk of the local KDS lines) meant to be a kitchen work item, or a packing signal?
4. Which items or categories are intentionally not prepared?
5. The trading hours for adaptive polling.
6. Can the station PCs print to their local thermal printers from a browser (recovery option B)?
7. Who are the supervisors that receive `kitchen.exceptions.decide`, and who may report incidents?
8. Should exception alerts (creation, burst, recurrence) be sent by email, and to whom? They are off by default.
9. Are terminal clocks synchronised (NTP or domain time)? This decides how often clock offsets need re-measuring.
