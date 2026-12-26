# Kitchen Operations: Phase 6 readiness report

Status: **2026-12-25. Phase 6 is complete for local development, including the Phase 6D reliability work (P1–P8).**

Phase 7 (production rollout) has **not** started and nothing in this report starts it. Nothing has connected to production Quinos or the production server. Every result below comes from the local development environment, isolated SQLite copies or synthetic fixtures.

**Commit state:**

- Committed on `feature/kitchen-operations`: 0–6D, the Christmas validation and the reliability work P1–P7, last commit `d3823f1`.
- Uncommitted: P8 ([phase6d-privacy-p8.md](phase6d-privacy-p8.md)) and this report.

**Update 2026-12-26 (Phase 6E.4B, uncommitted, awaiting review).** The two collector findings of the Christmas Day validation are fixed: monitoring interruptions of any age stay visible and searchable, and late changes to recently closed bills are found by a bounded primary-key re-read. False alerts while kitchen records arrive late are replaced by one warning with verification pending. See [phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md). Items R10 to R14 and M6 below are new, and G1 now includes M6. Verified locally: 1,440 tests passed and 1 skipped, simulator 170 of 170 and analytics 57 of 57, the 23 to 25 Dec regression and four full-day 25 Dec replays on isolated copies; the collector cycle median is unchanged (87.2 ms against 87.9 ms). Nothing is activated, scheduled or verified on the production host.

**Update 2026-12-26 (Phase 6E.4B.1, committed as `fdbe797`; final acceptance changes uncommitted).** Investigation closure "Inconclusive: insufficient evidence" and staff observations, see [phase6e4b1-incident-memory.md](phase6e4b1-incident-memory.md). Adds migration `2027_01_03_000001` (section 4), applied to the local development database only (batch 30, after a verified backup); no permission added. Final acceptance verified locally: 1,465 tests passed and 1 skipped, simulator 170 of 170, analytics 57 of 57.

---

## 1. Completed functionality

| Area | What exists | Document |
|---|---|---|
| Collector | Read-only Quinos collection: sales, kitchen orders, activity log, configuration snapshots. Coverage periods, catch-up, single writer, batch writes, business date | [phase1-implementation.md](phase1-implementation.md), [phase6c2d-implementation.md](phase6c2d-implementation.md) |
| Integrity and exceptions | Exception Centre and Order Investigation; missing, duplicate, ambiguous, moved and orphaned records; bill incidents; bursts by event time; configuration across outages; terminal clock offsets; accepted direct-payment annotation | [exception-management.md](exception-management.md), [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md) |
| Routing | Station management, configurable multi-station routing rules, routing matrix, printer diagnostics, configuration change log | [station-routing.md](station-routing.md), [phase6c2f-implementation.md](phase6c2f-implementation.md) |
| Stations | Live Monitor (acknowledge, prepare, ready); Observation Only, acknowledgement-only and full modes; five local stations | [phase3-implementation.md](phase3-implementation.md), [phase4-implementation.md](phase4-implementation.md) |
| Expo and service | Expo coordination, collection, runner and serving, with concurrency safeguards | [phase6a-implementation.md](phase6a-implementation.md), [phase6b-implementation.md](phase6b-implementation.md) |
| Recovery | Recovery Centre: portal ticket, authorisation, document. Never redirected automatically; paper never claimed | [reprint-and-recovery.md](reprint-and-recovery.md) |
| Analytics and reports | Analytics dashboard, 12 Kitchen Reports, Order Journey, streaming XLSX exports, Welcome page section | [phase6c2-implementation.md](phase6c2-implementation.md), [phase6c3-implementation.md](phase6c3-implementation.md), [phase6c4-implementation.md](phase6c4-implementation.md) |
| Scalability | Performance, storage and peak simulation on SQLite; export memory bounds; production limits proposed | [phase6d-implementation.md](phase6d-implementation.md) |
| Real-data validation | 23–24 Dec peak: 930 eligible lines; 13 missing records (10 parents, 3 modifiers) on 3 bills, 13/13 against the independent reconciliation. 25 Dec: 4 lines on 2 bills (0.41%), 4/4. 23 to 25 Dec re-run after Phase 6E.4B with the same results | [christmas-peak-validation-2026.md](christmas-peak-validation-2026.md), [phase6d-reliability-acceptance.md](phase6d-reliability-acceptance.md), [christmas-day-peak-validation-2026-12-25.md](christmas-day-peak-validation-2026-12-25.md), [phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md) |
| Reliability (Phase 6E.4B) | Monitoring interruption history; closed-bill re-read and `TXN_CHANGED_AFTER_CLOSE`; verification pending during delayed kitchen records (`COL_KITCHEN_STREAM_DELAYED`); manager-facing summary of each incident | [phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md), [collector-reconciliation-policy.md](collector-reconciliation-policy.md) |
| Privacy | Employee names in Quinos free text and the sender field kept out of ordinary views, feeds and exports; departments classified | [phase6d-privacy-p8.md](phase6d-privacy-p8.md) |

---

## 2. Remaining defects and limitations

None is a known wrong figure. Each is a limit of evidence or of testing.

| # | Item | Effect | Next step |
|---|---|---|---|
| R1 | **186154 cause not established.** The business accepts direct payment for Gelato; the code-level cause (cached configuration or a send exception) is unverified | The finding stays open, annotated "consistent with accepted direct payment" | Terminal logs, if ever needed |
| R2 | **order2 and order4 clock offsets** are only bounded (23 Dec activity log) | Their incident times stay terminal times, uncorrected | G3 step T16 (measure terminal clocks) |
| R3 | **P7 (configuration across an outage)** verified on synthetic data only | No real outage case existed on 23–24 Dec | Collector-outage drill (section 7) |
| R4 | **186181 identical gelato pairing** depends on the modifier signature; the independent reconciliation pairs them differently | Both account for all six lines | None |
| R5 | **Phase 6B MariaDB acceptance report** failed 3 expectations on a harness timing assumption (6B, section 21); every concurrency round passed | Harness only | Fix the harness expectation in Phase 7 preparation |
| R6 | **The fault replay** started coverage 20 s later than the clean replay; reason not found | No effect on findings or counts | Investigate if it recurs on the server |
| R7 | **No genuine department** in the current Quinos data | The Analytics department filter offers no choices | None (P8, section 4) |
| R8 | **Stored findings written before P8** are not rewritten (they are evidence) | None contain a name on the 23–24 Dec copy | None |
| R9 | **Unrecognised future Quinos text formats** are withheld, not interpreted | A new format appears as "withheld" until a rule and a test are added | Review after Quinos upgrades |
| R10 | **Cause of 186108, 186094 and 186259 unknown** (no kitchen order written for a save). No common root cause assumed | Each stays a finding; the portal raises such saves about 5 to 10 minutes after the save | Quinos support: the questions in [quinos-missing-order-investigation.md](quinos-missing-order-investigation.md), section 10; POS client logs |
| R11 | **Changes more than 24 hours after closing**, a change reverted between two re-reads, and changes to a bill first stored already closed (by a catch-up) that opened more than 24 hours earlier, are not seen | A very late correction is not reported | Review the lookback after the pilot ([collector-reconciliation-policy.md](collector-reconciliation-policy.md), section 7) |
| R12 | **Closed-bill re-read cost on MySQL 5.0.21 not measured**; the indexes it relies on are verified on the local copy only | Expected small (about 1,250 primary-key queries a day at the 25 Dec volume) | G1 / M6 |
| R13 | **A shared delay of more than 15 minutes** still raises per-item alerts after the cap, by design (they clear by themselves) | Temporary alerts during a long stall, each saying records were late at the time | None; the cap stops a real failure being hidden |
| R14 | **Check interval and worker count not measured on the server** (alert delay up to about 10 minutes at the 5-minute check; 5 vs 6 workers estimated) | Capacity margins are model estimates | M2 |

---

## 3. Pending business decisions

| # | Decision | Owner | Blocks |
|---|---|---|---|
| B1 | **G2 configuration:** which stations exist, the Kitchen Display printers, the Gelato rules, the **72 pending routing decisions** (Snack, Frozen Food and Buffee B among them) | Kitchen manager and Quinos administrator | Production collection (G2) |
| B2 | **Customer names on station and Expo screens:** keep them, or show only the table and order number (P8, section 5) | Operations manager | Nothing technical |
| B3 | **Direct-payment categories:** only Gelato (category 41) is configured. Confirm, or add other counters | Operations manager | Nothing (annotation only) |
| B4 | **Who receives `kitchen.investigation.raw`** (stored Quinos text, including employee names; audited) and `kitchen.analytics.details` and `kitchen.analytics.export` | Manager, per person | Production permissions |
| B5 | **D5 retention:** keep at least 400 days online; archival period | Business | Archival work only |
| B6 | **D2/D3 background exports and their file cleanup** | Business and engineering | Holiday-volume reporting |
| B7 | **D4 daily summaries** (only for ranges over 31 days) | Business | Long-range analytics |
| B8 | **D7 production limits** (screens, export sizes) | Operations | Phase 7 rollout plan |

---

## 4. Pending migrations

- **Local development database:** every kitchen migration is applied except `2026_12_31_000002` (four work-item indexes).
  - That migration stays pending until the MariaDB benchmark (section 5).
  - `2027_01_02_000001` was applied in 6C.2G (batch 29).
  - `2027_01_03_000001` (Phase 6E.4B.1, `kitchen_staff_observations`) was applied alone on 26 Dec (batch 30, 59 ms) after a verified backup. Only the `migrations` table changed; the new table is empty. It is not applied anywhere else. Where it is missing, pages say staff observations are not available and closures work as before.
  - The ticket submission-key migration `2026_12_25_000001` is also still pending locally.
- **Production:** no kitchen migration has been applied or verified. The rollout plan must apply them in order:
  1. on a restored production backup first;
  2. then on production, after a verified backup.
- **P8 needs no migration.** It adds no column and stores nothing.

---

## 5. MariaDB benchmarks still required

All Phase 6D measurements ran on SQLite, except one read-only storage pass on the development MariaDB.

| # | Benchmark | Where | Needed for |
|---|---|---|---|
| M1 | The four work-item indexes (`2026_12_31_000002`): plans and write overhead | An approved isolated MariaDB database (6D, section 7.3; credentials file, never `.env`) | Applying D1 |
| M2 | The peak simulation (6D, section 9): P95 of every screen, action and collector cycle at the expected screen count | Docker host, disposable MySQL | Screen count, `pm.max_children` |
| M3 | Export timings at holiday volume on MySQL (five reports took 14–22 s on SQLite at 1,650 sends a day) | Same | D2 decision |
| M4 | Production query budget (collector and live lookup) | Production, read-only, outside 08:30–18:00 WIB | G1 |
| M5 | Sales-line `description` index (D6) | Production-like data | D6 |
| M6 | Closed-bill re-read (Phase 6E.4B): `tbl_sales` PRIMARY and `tbl_sales_lines.sales_id` present, and the query cost per hour | Production, read-only, outside 08:30–18:00 WIB (part of G1) | Enabling `KITCHEN_CLOSED_BILL_RECHECK` in production |

P8 adds one cached set of observed table names per request. A known-item lookup runs only for a description ending in "by <word>". Page timings on the audit copy were unchanged within noise.

---

## 6. Production gates G1–G3

**All three gates are open.** The collector refuses a production source unless `KITCHEN_ALLOW_PRODUCTION_SOURCE=true`, which is set only after G1–G3 are signed off.

| Gate | Work | Status |
|---|---|---|
| G1 | Production read-only checks P1–P11 ([production-verification.md](production-verification.md)) outside 08:30–18:00 WIB, the Report Cache check, the terminal clock spread and M6 (closed-bill re-read indexes) | **Open** |
| G2 | Configuration decision (B1), made in Quinos by the Quinos administrator, with date and time recorded | **Open** |
| G3 | Operator test T1–T16 on a non-production printer; paper confirmed unaffected by a person at the printer | **Open** |

Also before any production work: the **Phase 2.3 host checklist** on the Docker server. The Docker checks are unverified, and the exposed database password must be rotated first.

---

## 7. Backup, restore, monitoring and rollback

**Backup and restore: not ready.**

- [ ] The nightly backup includes the kitchen tables.
- [ ] A restore has been tested.
- [ ] The production migration rehearsal has been done on a restored backup.
- [ ] There is storage headroom for 400 days: 4.1–10.7 GB at 300–800 sends a day, plus backups.

**Monitoring.**

- [ ] The Health page (collector freshness, coverage, terminal clocks) checked daily in the pilot.
- [ ] `docker stats` for a week: app, scheduler and MySQL against their 2 GB / 1 GB / 2 GB caps.
- [ ] Collector stale and outage exceptions reviewed.
- [ ] The staff audit log reviewed for `kitchen_investigation.raw` and the export entries.

**Rollback (rehearsed before activation).**

- Turn the flags off: `KITCHEN_COLLECTOR_ENABLED=false`, `KITCHEN_ALLOW_PRODUCTION_SOURCE=false`.
- Remove the screens.
- Paper printing is unchanged throughout: Kitchen Operations never writes to Quinos.
- Deploy through `deploy-update.ps1` (OPcache, caches, maintenance mode).

**Operation.**

- [ ] Collector-outage drill: stop for 10 minutes in a quiet period, confirm the provisional flags, catch-up, no duplicates and no missing lines.
- [ ] Pilot with one supervisor and one station screen, then add stations one at a time.

---

## 8. Remaining production activation blockers

1. Phase 2.3 host checklist on the Docker server, including the database password rotation.
2. G1 read-only production checks.
3. G2 configuration decision (B1).
4. G3 operator test.
5. Backup and restore verified, including the kitchen tables (section 7).
6. Kitchen migrations rehearsed on a restored backup; the M1 decision on `2026_12_31_000002`.
7. MariaDB/MySQL capacity measured on the Docker host (M2, M3).
8. Permissions decided per person (B4), and B2 on customer names.
9. Review and commit of P8 and Phase 6E.4B; the Phase 7 rollout plan written and approved.
10. The 26 Dec holdout run (Phase 6E.4B, section 12), once 26 Dec has been imported.

**Phase 7 has not been started.**
