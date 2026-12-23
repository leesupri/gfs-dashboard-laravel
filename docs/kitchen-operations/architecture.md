# GFS Kitchen Operations Monitor: architecture (Phase 0)

Status: **Phase 0 (design only).** Nothing in this folder is built, migrated, scheduled or deployed. The portal is unchanged at the v1.1.4 baseline (commit 1103ca0, 495 tests).

**Implementation status (2026-12-23):** Phase 1 (collector), Phase 1A (Exception Management Centre and Order Investigation) and Phase 2 (station routing and configuration integrity, [phase2-implementation.md](phase2-implementation.md)) are committed. Phase 3 (Live Kitchen Monitor and station acknowledgement) is committed (`fcc336d`). Phases 4 and 5, the Phase 5A acceptance and Phase 6A (Expo Display and multi-station coordination, [phase6a-implementation.md](phase6a-implementation.md)) are committed (`f1c87f3`). Phase 6B (collection, runner and serving management, [phase6b-implementation.md](phase6b-implementation.md)) is committed (`7991c19`); its acceptance work is local. **Phase 6C.1 (the Welcome page Kitchen Operations section and the read-only analytics foundation, [phase6c1-implementation.md](phase6c1-implementation.md)) is implemented locally, uncommitted and awaiting review. Phase 6C.2 has not started.** Gates G1–G3 remain open; nothing connects to production Quinos.

This folder is the technical foundation for a kitchen operations monitor inside the GFS Portal (Laravel). **Paper kitchen tickets stay the production system and keep working unchanged.**

**The primary operational deliverable is the [Exception Management Centre and Order Investigation](exception-management.md)** (Phase 1A, immediately after the read-only collector). It lets supervisors find out what happened to an order, using evidence that states its source and certainty, and manage the resulting exceptions and staff-reported incidents. Station screens and local workflow come later and build on the same data.

| Document | Contents |
|---|---|
| [architecture.md](architecture.md) | This overview: goals, components, data flow, decisions, scope |
| [exception-management.md](exception-management.md) | **Primary deliverable.** Exception Management Centre, Order Investigation page, evidence classes, timeline, incidents, optional Windows Printer Monitor |
| [quinos-integration.md](quinos-integration.md) | How Quinos creates, updates, voids, completes and removes kitchen records (verified) |
| [database-design.md](database-design.md) | Quinos source schema, proposed local tables, ER diagram |
| [station-routing.md](station-routing.md) | Printer → station mapping, multi-station items, ambiguity detection |
| [order-integrity.md](order-integrity.md) | Configuration and transaction integrity checks |
| [workflow-and-statuses.md](workflow-and-statuses.md) | Local station statuses, source status, cancellations |
| [reprint-and-recovery.md](reprint-and-recovery.md) | Quinos reprint behaviour and portal recovery-ticket options |
| [performance-and-safety.md](performance-and-safety.md) | Collector design, query budget, read-only rules, MySQL 5.0 / latin1 |
| [production-verification.md](production-verification.md) | Read-only production checks and the operator test checklist |
| [roadmap.md](roadmap.md) | Staged implementation plan with entry and exit gates |
| [phase2-implementation.md](phase2-implementation.md) | Phase 2 as built: station management, printer inventory, routing diagnostics, resolver, configuration checks, deviations |
| [phase3-implementation.md](phase3-implementation.md) | Phase 3 as built: Live Kitchen Monitor, station acknowledgement, overdue detection, monitor settings, development simulation, performance, deviations |
| [phase4-implementation.md](phase4-implementation.md) | Phase 4 as built: preparation workflow, cancellation notices, bill movements, workflow findings |
| [phase5-implementation.md](phase5-implementation.md) | Phase 5 as built: Recovery Management Centre, recovery methods and lifecycle |
| [phase5a-integration-acceptance.md](phase5a-integration-acceptance.md) | Phase 5A integration acceptance, consolidated permission matrix, MariaDB concurrency verification |
| [phase6a-implementation.md](phase6a-implementation.md) | Phase 6A as built: Expo Display, derived readiness rules, coordination policies, `EXPO_*` findings, permissions, performance |
| [phase6b-implementation.md](phase6b-implementation.md) | Phase 6B as built: collection view, runner page, service workflows (full, direct, takeaway), service ledger and identity, returns and corrections, `SERVICE_*` findings, permissions, concurrency, performance |
| [phase6c1-implementation.md](phase6c1-implementation.md) | Phase 6C.1 as built: Welcome page Kitchen Operations section, analytics foundation, benchmark, verification |
| [analytics-architecture.md](analytics-architecture.md) | Kitchen analytics: sources, dates and windows, cohort vs activity, as-of replay, scope, limitations, future report specifications, Phase 6D recommendations |
| [analytics-metric-dictionary.md](analytics-metric-dictionary.md) | Every analytics metric (V, T, Q, A, R) with formula, rules, worked example and reliability |
| [analytics-reconciliation.md](analytics-reconciliation.md) | Reconciliation identities, synthetic scenarios, figures that cannot be calculated reliably |
| [testing.md](testing.md) | Test layers, test files, rules, baselines and evidence locations |

---

## 1. Evidence markers

Every factual statement in this folder is marked with where it was established.

| Marker | Meaning |
|---|---|
| **[Code]** | Verified in the Quinos 7 bytecode. Classes were copied from `F:\aab\Quinos 7 2020\Quinos 7 2026\Quinos7.jar` to a scratch folder and read with `javap`. The installation itself was not modified or run. |
| **[Local]** | Verified on the development PC's **copy** of `db_gundaling`: MariaDB 10.5.6 with utf8 tables. Kitchen data runs from 2026-10-15 to 2026-12-07 and sales data to 2026-12-08. Read through the `gfs_read` account with SELECT statements only. |
| **[Prod?]** | **Not verified on production** (MySQL 5.0.21, latin1 tables). It must be checked with [production-verification.md](production-verification.md) before the collector connects to production Quinos. |
| **[Design]** | Proposal. Nothing is built. |

The local copy is a snapshot. Its printer and item configuration may differ from production today. Every count here is a local count.

---

## 2. Goals and non-goals

**Goals**

1. **Investigate any order from evidence, and manage exceptions and incidents in one place** ([exception-management.md](exception-management.md)). Every finding states its source and is classed as confirmed, inferred, uncertain, outside coverage or unavailable.
2. Show each preparation station its open kitchen work, from Quinos data, without changing Quinos.
3. Track workflow per station and per item: acknowledged, preparing, ready, collected, served. All of it is stored in `db_gfs_dashboard`.
4. Detect configuration gaps: items that should reach a station but have no valid Kitchen Display printer.
5. Detect transaction gaps: saved sales lines that should have produced a kitchen record but have not been observed. Report them for review; never guess.
6. Provide a controlled, audited recovery ticket when staff decide one is needed.

**Non-goals (all phases unless a later decision changes them)**

- No writes to Quinos, ever. Acknowledgements, completions and cancellations stay local. `gfs_read` stays SELECT-only.
- No change to paper printing, to the Quinos printer settings, or to the POS workflow.
- No automatic printing.
- No claim of "unsent order" for anything that exists only on a POS terminal. Unsaved lines are not in the database and cannot be seen.
- No claim that a paper ticket printed. Quinos records nothing about kitchen ticket printing **[Code]**, and a kitchen record is written before paper printing starts **[Code]**.
- No change to the existing reports, the Report Cache, or Recipe Studio.

---

## 3. What Quinos already does (summary)

Details and evidence are in [quinos-integration.md](quinos-integration.md).

- When a POS operator saves ("sends") new lines, Quinos saves the bill, then writes a **kitchen order** (`tbl_kitchen_orders`) with one **kitchen order line** (`tbl_kitchen_order_lines`) per routed sales line, then prints paper. **[Code]**
- A sales line gets a kitchen order line only if its item has a printer flagged **Kitchen Display** in item Printer 1–4. The printer's `active` flag is **not** checked. **[Code]** Paper printing ignores the Kitchen Display flag and uses the terminal's own printer list instead. **[Code]** Kitchen records and paper are therefore independent.
- Kitchen order lines carry **no sales-line ID**. The kitchen order carries the bill ID at send time (`salesId`) and the station string, which is the routed printer names **concatenated with no separator**. **[Code] [Local]**
- Quinos' own station screen matches a station by **substring** (`station.contains(name)`), so similar printer names can collide. **[Code]**
- Quinos deletes **bumped** kitchen orders older than 7 days when its station screen starts. **[Code]**
- Locally there is one Kitchen Display printer (`asian printer`, id 17, `active=0`). It holds 347 kitchen orders and 348 lines (2026-10-15 to 2026-12-07); 346 orders are open, no line is completed, and the data is almost all "Take Away Food". **[Local]**

---

## 4. Components [Design]

```mermaid
flowchart LR
    subgraph Quinos["Quinos (read-only)"]
        POS[POS terminals] -->|save / send| QDB[(db_gundaling)]
        POS -->|paper tickets| PAPER[Kitchen printers]
    end

    subgraph Portal["GFS Portal (Laravel)"]
        COL[Kitchen collector<br/>one scheduled process]
        LDB[(db_gfs_dashboard<br/>kitchen_* tables)]
        ROUTE[Station router]
        INT[Integrity engine]
        EXC[Exception Management Centre<br/>and Order Investigation]
        UI[Station screens]
        REC[Recovery ticket<br/>manual, audited]
    end
    STAFF([Supervisors and staff]) -- "search, incidents,<br/>notes, decisions" --> EXC

    QDB -- "SELECT only<br/>reports_mysql" --> COL
    COL --> LDB
    COL --> ROUTE --> LDB
    INT --> LDB
    EXC -- reads / writes local --> LDB
    EXC -. "bounded live lookup<br/>(optional, SELECT only)" .-> QDB
    UI -- reads --> LDB
    UI -- staff actions --> LDB
    REC -- reads --> LDB
    REC -. "browser print or<br/>ESC/POS, after confirmation" .-> PAPER
```

| Component | Responsibility | Reads Quinos? |
|---|---|---|
| **Collector** | One scheduled process. It snapshots new and changed Quinos kitchen orders, kitchen lines, bill lines and activity logs into local tables. It is incremental by primary key, non-overlapping, and backs off when Quinos fails. See [performance-and-safety.md](performance-and-safety.md). | Yes, the only component that does |
| **Station router** | Splits each concatenated station string into known printers, maps printers to portal stations, and flags ambiguity. See [station-routing.md](station-routing.md). **Built in Phase 2** as `StationResolver` over `ConfigTimeline` (configuration in force at send time) and `StationMap` (assignments in force), with Station Management, Printers & Routing pages and the configuration integrity check ([phase2-implementation.md](phase2-implementation.md)). It runs at check and page time; it does not write routing results to the snapshots. | No |
| **Local store** | Source snapshots and their history (bills, lines, kitchen records, configuration), the station work items and their status history, exceptions with their observations, findings, notes and events, coverage periods, terminal clocks, collector runs, and the reprint audit. See [database-design.md](database-design.md). | No |
| **Station screens** | Read only the local store. Any number of screens add no Quinos load. Staff actions write local status only. | **No** |
| **Expo Display** (Phase 6A) | Order coordination across stations, **derived at read time** from the station work items: no second workflow, no stored Expo status, so readiness cannot drift from the stations. Operational, full-screen and supervisor modes; station scope enforced in the derivation. Station screens and the Expo share one readiness calculation (`Readiness`, section 16.1); an Active board and an Outstanding view, never dropping uncollected work for its age (section 16.2). See [phase6a-implementation.md](phase6a-implementation.md). | **No** |
| **Collection and service** (Phase 6B) | What happens after Ready, **recorded only by staff actions**: collected from the pass, served, handed over (takeaway), served directly, returned, released or withdrawn by a supervisor, corrected. One service line per logical item (kitchen line) with decimal counters and an optimistic version, and an append-only event per action recording actor, handler and basis (self reported, selected on a shared screen, supervisor recorded), tables, bill, send and workflow. Releasable quantities come from the Phase 6A coordination. One transaction per request, all or nothing; stale screens refused by version and fingerprint; repeated requests recognised by (line, request id). Never inferred from payment, closure, time, cleanup or bumps; never written to Quinos. See [phase6b-implementation.md](phase6b-implementation.md). | **No** |
| **Welcome page section** (Phase 6C.1) | The Kitchen Operations cards on the Welcome page, rendered from the same navigation definition as the sidebar (`NavigationMenu::group('kitchen-ops')`): one list of routes, permissions, feature flags and icons; permitted entries only, filtered on the server; no query added. See [phase6c1-implementation.md](phase6c1-implementation.md). | **No** |
| **Kitchen analytics** (Phase 6C.1, foundation only) | Read-only calculations over the local kitchen tables (`App\Services\Kitchen\Analytics`): one fact per logical item (the Expo's `LogicalItems` rule), cohort and activity bases, as-of replay of service events, recorded policies only, station scope. No page, export, table or cache yet. See [analytics-architecture.md](analytics-architecture.md). | **No** |
| **Integrity engine** | Configuration and transaction checks over the snapshots, with a grace period. Findings become grouped exceptions. See [order-integrity.md](order-integrity.md). | No (uses snapshots) |
| **Exception Management Centre and Order Investigation** | Searchable investigation of bills, items and kitchen records. A chronological evidence timeline with source, observed and clock-corrected times. Findings with evidence class and source. Grouped exceptions, manual incidents, assignment, notes, supervisor decisions, and an audit history. See [exception-management.md](exception-management.md). | Only through an explicit, bounded, permission-controlled live lookup of one bill outside coverage. Off until production check P7 passes. |
| **Recovery ticket** | Manual reprint with permission, confirmation, reason, duplicate marking and audit. Off by default. See [reprint-and-recovery.md](reprint-and-recovery.md). | No |

---

## 5. Key decisions

### 5.1 Source of truth for station work

| Option | What the station screens show | Quinos change needed | Verdict |
|---|---|---|---|
| **A. Kitchen order records** (`tbl_kitchen_order_lines`) | What Quinos itself routed to a Kitchen Display printer at send time | Each preparation station needs a printer flagged Kitchen Display, assigned in item Printer 1–4. This is a Quinos configuration change made by authorised staff, **not** by Laravel and **not** in Phase 0. | **Recommended target.** It reflects the routing at send time, which is the only routing evidence that survives later item edits. |
| B. Sales lines plus current item routing | What the portal thinks should be made | None | Fallback and integrity reference only. Current routing is not the routing at send time, so this would show food that was never sent to a station. |

**Recommendation: A for the station screens, B for integrity.** Sales lines supply the identity and effective quantity (`quantity − voidQuantity`) that kitchen lines lack. An expected item with no observed kitchen record never appears on a station screen automatically. It appears as an integrity exception for a supervisor to review.

Today only `asian printer` is flagged Kitchen Display (locally). Option A therefore needs a configuration decision, which is listed as a gate in [roadmap.md](roadmap.md). Paper is unaffected by the flag **[Code]**, but `send()` runs before paper printing and has no error handling around it **[Code]**: a failure while saving kitchen records could stop that order's paper ticket. This is why the operator test in [production-verification.md](production-verification.md) must pass before any configuration change.

### 5.2 Linking kitchen lines to sales lines

Kitchen lines have no sales-line ID, and the bill ID can change through transfers and merges. Links are therefore made by a **multi-pass matcher with a confidence level**, and anything below the threshold becomes a review exception. Rules and local results: [order-integrity.md](order-integrity.md), section 4.

### 5.3 Local history outlives Quinos

Quinos deletes bumped kitchen orders after 7 days, and orders can be bumped at creation when no expo printer exists. The collector must therefore snapshot early and keep everything locally. A record that disappears after it was observed is recorded as **removed by Quinos**, not as cancelled.

### 5.4 Screens and searches never query Quinos

Station screens poll the portal: a small JSON endpoint over local tables, with an ETag or a version counter. Quinos' UDP broadcast is not used, because receiving it would require pointing Quinos printer paths at the portal (a printer settings change).

**As implemented (Phase 3, [phase3-implementation.md](phase3-implementation.md)):** the Live Kitchen Monitor polls `GET /kitchen/monitor/feed` (version counter, JSON `unchanged` reply) over `kitchen_work_items` and the snapshots. Acknowledgement writes only the application database. A development-only simulation (`kitchen:simulate`, `KITCHEN_SIMULATION=1`) runs the whole flow against synthetic SQLite databases for local testing.

**As implemented (Phase 4, [phase4-implementation.md](phase4-implementation.md)):** preparation actions (`POST /kitchen/monitor/progress`), supervisor corrections (`/correct`) and screen receipts (`/receipts`) write the application database only. Source changes reach work items through a reconciler that runs after each collection over local snapshots; it records system events and never changes recorded progress.

**As implemented (Phase 5, [phase5-implementation.md](phase5-implementation.md)):**

- **Recovery Management Centre** (`/kitchen/recovery`, `RecoveryController`, `RecoveryService`, `RecoveryEvidence`, `RecoveryDocument`). It reads and writes the application database only.
- **Revalidation.** A request covers one send, one station and selected lines. It is revalidated against a hash of the local evidence on request, on authorisation and before document or handoff.
- **Frozen ticket.** The authorised ticket is a frozen JSON snapshot rendered as a 58/80 mm HTML document.
- **No printing path.** The handoff is simulated unless the separate physical-printing flag is on. There is never a server-side printer command.
- **Quinos reprints** are recorded and linked to collected activity, never invoked.
- **Evidence basis.** `WorkflowChecker` now marks findings by evidence basis and suspends source-based findings while collection is stale.

Historical searches on the Order Investigation page also run on application-database snapshots. The only exception is the explicit one-bill live lookup for records outside coverage ([exception-management.md](exception-management.md), section 9).

### 5.5 Evidence classes and sources

Every diagnostic finding is stored with its evidence class (**confirmed**, **inferred**, **uncertain**, **outside coverage**, **unavailable**) and its source: the table and record, the snapshot and observation time, or the rule and version. Kitchen records, print requests and staff statements are kept apart. **A kitchen record never counts as evidence that paper was printed.** Physical printing is shown as *Not observable* unless a staff statement (or, in future, the optional Windows Printer Monitor, which still cannot prove paper output) provides evidence.

### 5.6 One problem, one exception

Repeated detections of the same condition update one exception: identified by a fingerprint, with an observation count and a recurrence flag. Related exceptions are grouped under a cause or a burst. Only an authorised supervisor confirms, rejects, resolves or reopens. Details: [exception-management.md](exception-management.md), section 7.

### 5.7 Timestamps

Quinos times come from each terminal's own clock **[Code]**. The portal stores the **source time** (with terminal), the **observation time** (portal clock) and, where a terminal clock offset is known, an **estimated true time**. Ordering across terminals within the clock tolerance is shown as uncertain.

---

## 6. Data flow for one order [Design]

1. **The POS saves new lines.** Quinos writes the `tbl_sales_lines` rows, then a `tbl_kitchen_orders` row with its `tbl_kitchen_order_lines`, then prints paper.
2. **The collector notices.** On its next run it reads kitchen orders with `id >` watermark and their lines by `kitchen_order_id`. It also reads sales lines with `id >` watermark and changed open bills (`tbl_sales.version`).
3. **The router assigns stations.** It splits the line's `station` / `printerName` into printers and creates one **station work item** per station. Each starts as *Detected*, then becomes *Pending Acknowledgement* once its display time has arrived and a screen has fetched it.
4. **The matcher links** each kitchen line to a sales line and sets confidence. The effective quantity comes from the sales line.
5. **Staff work the item:** acknowledge, prepare, mark ready, collect, serve. Each step is a local status change with history.
6. **Later source changes are recorded separately as source status:** a void raising `voidQuantity`, a Quinos bump, a transfer, or removal by cleanup. Some change the local status (a full void cancels; a partial void reduces the quantity). Anything uncertain becomes an exception.
7. **The integrity engine** runs after the grace period and reports expected-but-not-observed lines and configuration gaps, as grouped exceptions.
8. **A supervisor investigates** in the Exception Management Centre: opens the Order Investigation page, reads the timeline and findings, adds notes, assigns, and confirms, rejects or resolves. Staff can also report an incident manually, for example a guest complaint, which follows the same lifecycle.

---

## 7. Scope of Phase 0

Done in Phase 0:

- Read-only investigation of the Quinos bytecode and the local database copy.
- These documents, including the Exception Management Centre and Order Investigation design, the ER diagram, the roadmap and the operator test checklist.

Not done in Phase 0, by instruction:

- No migrations, models, routes, jobs, scheduler entries, services or screens.
- No production queries and no production deployment.
- No continuous polling.
- No change to Quinos, printers, reports, the Report Cache or Recipe Studio.
- No printer monitor or other agent on POS or Windows PCs.

**Local development of Phase 1 may proceed** against the local Quinos copy and synthetic fixtures (implemented: [phase1-implementation.md](phase1-implementation.md); Phase 1A: [phase1a-implementation.md](phase1a-implementation.md); Phase 2: [phase2-implementation.md](phase2-implementation.md); Phase 3: [phase3-implementation.md](phase3-implementation.md); Phase 4, awaiting review: [phase4-implementation.md](phase4-implementation.md)). Gates G1–G3 are mandatory **before the collector connects to production Quinos or the module is activated in production** ([production-verification.md](production-verification.md), [roadmap.md](roadmap.md)).
