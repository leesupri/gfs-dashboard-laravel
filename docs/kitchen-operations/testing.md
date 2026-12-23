# Kitchen Operations: testing

How Kitchen Operations is verified, and where the evidence of each phase is kept. Created in Phase 6C.1 (2026-12-23); earlier phases record their own verification in their implementation documents.

---

## 1. Layers

| Layer | What it proves | Command | Databases |
|---|---|---|---|
| **Automated tests** | Behaviour, permissions, safety rules, reconciliation | `php artisan test` (whole portal) or `--filter=Kitchen` | Isolated SQLite test databases (`IsolatedReportDatabases`); the kitchen migrations are run on them. Never the local MariaDB, never Quinos. |
| **Simulator** | End-to-end workflow on synthetic Quinos data through the real collector, router, monitor, Expo and service code (scenarios S1–S57) | `KITCHEN_SIMULATION=1 php artisan kitchen:simulate verify` | Separate simulation databases only (`SimulationMode`); refuses to run otherwise |
| **Browser screenshots** | Layout, themes, navigation modes, widths, scaling | Headless Edge over CDP against the simulation server (`php -S 127.0.0.1:8095` from `public/` with `KITCHEN_SIMULATION=1`), after `npm run build` | Simulation databases |
| **MariaDB concurrency harness** | Locking, deadlocks, lock waits under real concurrency | Phase 5A/6B harness ([evidence/](evidence/)) | A disposable MariaDB database; **each reset needs explicit approval** |
| **Benchmarks** | Latency, queries, memory, scaling | Phase-specific scripts (Phase 6C.1: [evidence/phase6c1-analytics-benchmark/](evidence/phase6c1-analytics-benchmark/); Phase 6C.1A, reference against optimised, indexes, summaries: [evidence/phase6c1a-analytics-benchmark/](evidence/phase6c1a-analytics-benchmark/)) | Simulation databases or a generated SQLite file |

## 2. Test files

`tests/Feature/Kitchen/` and `tests/Unit/Kitchen/`:

| File | Tests | Area |
|---|---|---|
| `CollectorMatchingTest`, `CollectorResilienceTest`, `FailureClassifierTest`, `BillMovementTest` | 15, 11, 2, 8 | Collector, matching, outages, bill movements |
| `ExceptionDetectionTest`, `ExceptionWorkflowTest`, `WorkflowCodesTest`, `OrderInvestigationTest` | 17, 11, 12, 17 | Integrity findings, exception lifecycle, investigation |
| `StationManagementTest`, `StationRoutingTest`, `NoPreparationCategoryTest` | 8, 16, 3 | Stations, printers, routing, rules |
| `KitchenMonitorTest`, `PreparationWorkflowTest`, `SettingsWriteLockTest` | 17, 28, 3 | Live Kitchen Monitor, preparation, settings |
| `RecoveryCentreTest` | 29 | Recovery tickets |
| `ExpoCoordinationTest` | 36 | Expo Display and multi-station readiness |
| `ServiceWorkflowTest`, `ServiceTransactionTest` | 47, 4 | Collection, runner and serving |
| `IntegrationAcceptanceTest`, `KitchenSafetyTest`, `KitchenPagesTest`, `KitchenSimulationTest`, `LocalQuinosCopyTest` | 18, 19, 11, 4, 1 | Integration, safety rules, pages, simulator guard |
| **`WelcomeKitchenSectionTest`** (Phase 6C.1) | 8 | Welcome page Kitchen Operations section: cards per role, permissions, order, query cost |
| **`AnalyticsReconciliationTest`** (Phase 6C.1) | 16 | Analytics reconciliation on synthetic fixtures ([analytics-reconciliation.md](analytics-reconciliation.md)); from 6C.1A each scenario is also compared with the frozen 6C.1 calculation |
| **`AnalyticsEquivalenceTest`** (Phase 6C.1A) | 1 (84 cohort, 12 activity, 12 oversight comparisons) | Optimised calculation = frozen Phase 6C.1 calculation on a seeded mixed history; per-day states merge exactly |
| **`BusinessDateCollectorTest`**, **`BusinessDateAnalyticsTest`** (Phase 6C.1A) | 6, 7 | Quinos business date: collected, history, never inferred, migration rollback; business cohorts, disclosure, as-of replay, labels |
| `tests/Unit/Kitchen/KitchenParsingTest` | 7 | Parsing |

Fixture builders in `tests/Support/`: `KitchenQuinosFixture` (synthetic Quinos tables; from 6C.1A bills carry `date`), `KitchenStaff` (staff and permissions), `KitchenAnalyticsFixture` (Phase 6C.1: sends, lines, work, service events, exceptions, coverage, clocks and recovery written directly to the kitchen tables; 6C.1A: business dates and their changes). `AnalyticsEquivalence` and `AnalyticsReference/` (6C.1A): the frozen 6C.1 calculation and the strict comparison. **Never edit the reference** except to keep it running.

## 3. Rules for kitchen tests

- No test connects to Quinos or the local MariaDB. Analytics tests assert that every query is a `SELECT` on the application connection.
- Expected values are written by hand from the fixture (with the arithmetic in a comment), never copied from the implementation's output.
- Permission tests check both sides: the permitted page answers 200, and every other kitchen URL is absent from the HTML and answers 403.
- No test grants a permission outside its own isolated database.
- A test that depends on time freezes it or passes an explicit `asOf`.
- A rollback test of an older kitchen migration rolls back every newer one first. The business-date migration refuses while dates are recorded, so such tests call `clearBusinessDates()` first, and the guard they test is their own. When a migration is added, the `--step` of these tests moves up by one.

## 4. Baselines

| Phase | Tests | Simulator checks | Notes |
|---|---|---|---|
| 6B final acceptance | 848 (847 passed, 1 optional skip) | 159 | MariaDB: 511 calls, 0 deadlocks |
| 6C.1 | 872 (871 passed, 1 optional skip), 10,353 assertions | 159, 0 failed | No MariaDB run (no locking change, no reset allowed) |
| **6C.1A** | **886 (885 passed, 1 optional skip), 10,704 assertions** | **159, 0 failed** | Analytics equal to the frozen 6C.1 reference; no MariaDB run; `tests/TestCase.php` resets the PHP time limit after each test |

## 5. Evidence locations

- `docs/kitchen-operations/evidence/` (in the repository): harness definitions and summaries, without passwords, host names or databases.
- `storage/app/kitchen-acceptance/` (git-ignored, local only): screenshots, measurement JSON and logs per phase. Phase 6C.1: `phase6c1/welcome-before.json`, `welcome-after.json`, `screenshots/` (22 PNG and the capture logs), `bench/`.
- Synthetic account passwords live only in `storage/app/kitchen-simulation/accounts.txt` (git-ignored) and are never printed in logs or documents.
