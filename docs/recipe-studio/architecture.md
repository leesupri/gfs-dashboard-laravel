# Architecture

## 1. Repository audit (branch `feature/recipe-studio`, base `caafb02`)

### 1.1 Stack [CONFIRMED]

| Area | Found |
|---|---|
| Framework | Laravel 12 (v12.47.0); `composer.json` requires PHP ^8.2; local PHP 8.5.2; production image `php:8.4-fpm` |
| PHP extensions | `docker/php/Dockerfile` installs `pdo_mysql mbstring zip bcmath gd` plus OPcache. **BCMath is available in production and locally** |
| Packages | `laravel/framework`, `laravel/tinker`, `opcodesio/log-viewer`, `phpoffice/phpspreadsheet ^5.7`. **No PDF library** |
| Frontend | Blade, Alpine 3.15 with `@alpinejs/collapse`, Tailwind 4.1, Vite 7. No GSAP |
| App database | `mysql` connection → `db_gfs_dashboard`; `mysql:8.0` in `docker-compose.yml`; locally the MariaDB server |
| Quinos | `reports_mysql` → `db_gundaling`. Local copy MariaDB 10.5.6; production MySQL 5.0.21 latin1 (see [docs/quinos-connection.md](../quinos-connection.md)) |
| Tests | PHPUnit 11; in-memory SQLite for both connections (`IsolatedReportDatabases`); Quinos tables built per test |
| Baseline | **303 tests, 2,878 assertions, all passing** before Phase 0 (the brief quoted 267, which is out of date) |

### 1.2 Reusable services and patterns

| Asset | Where | Reuse in Recipe Studio |
|---|---|---|
| Recursive costing engine | `app/Services/Reports/ItemEngineeringReport.php` | Rules, issue taxonomy and safeguards become the shared core (§3). Not copied |
| Cycle detection | Same file: iterative Tarjan SCC, per-recipe height, `menu_cost.recipe_max_depth` (12), `recipe_max_lines` (250,000) | Same limits, read from `config/menu_cost.php` |
| Issue taxonomy | `ISSUES`: `no_cost`, `missing_sub_recipe`, `unknown_item`, `no_conversion`, `invalid_qty`, `invalid_yield`, `cycle`, `depth_limit`, `complexity_limit` | Kept verbatim; Recipe Studio adds `estimated_cost`, `unmapped_custom`, `unit_mismatch`, `fallback_used`, `stale_cost` |
| Completeness propagation | `complete` flag carried up through parents; statuses verified / partial / reference / none | Same meaning; adds "estimated" |
| Price-level rule | `priceOf()`: Price 2 default, flagged Price 1 fallback (`price1_fallback`) | Reused as-is |
| Last-invoice unit price | `inventoryUnitPrice()`: `unitPrice ÷ line.purchaseConversion`, falling back to the item's conversion | Reused. Line conversion is the right one; see [quinos-integration.md §2.4](quinos-integration.md#24-observed-data-shape-aggregates-only) |
| Snapshot pattern | `menu_cost_snapshots`: `decimal(16,4)` cost, JSON in `text`, `state_hash` de-duplication, `complete`, `cost_source` | Pattern for `rs_cost_snapshots` |
| Migration guard | `guardAppDatabase()` in the menu-cost migrations refuses `reports_mysql` / `db_gundaling` | Copied into every Recipe Studio migration |
| Permissions | `security_permissions` (staff, route_name, can_view); `StaffUser::hasAccess()`; `CheckRoutePermission::$permissionMap`; catalogue `SecuritySettingController::$availableRoutes` | Same mechanism, `recipeStudio.*` names |
| Audit log | `StaffAuditLog` (actor, target, action, description) | For permission and administrative events; recipe events get their own table |
| Mail | `MenuCostAlertDispatcher` (queue, retries, channel abstraction), `ReportMailer` | Approval notifications in Phase 4 |
| Excel | `App\Helpers\ExcelExport` over PhpSpreadsheet | Costing sheet exports |
| Print | `layouts/thermal.blade.php`, `reports/production-card.blade.php`, `sales/receipt.blade.php` with `@media print` | Base for A4 print layouts |
| Report Cache | `app/Services/Reports/ReportCache*` (gate, budget, probe, adaptive) | Guards expensive Quinos reads (import of a full tree, sales-mix queries) |
| Fixtures | `tests/Support/SeedsMenuEngineering.php` | Seed for costing tests |
| Theme | `resources/css/theme.css`, `theme-dark.css` | All tokens reused ([ui-ux.md](ui-ux.md)) |

### 1.3 Existing relationships [CONFIRMED]

- App database: `security_permissions.staff_user_id → staff_users`. Menu cost tables hold the Quinos `item_id` as `unsignedBigInteger` **without** a foreign key; Recipe Studio follows the same rule.
- Quinos (no declared foreign keys are relied on):
  - `tbl_recipes.recipe_item_id` is the owning item and `item_id` is the ingredient;
  - `tbl_items.category_id → tbl_categories.department_id → tbl_departments`;
  - `tbl_items.modifier1..4_id → tbl_pages`; modifier options are items with that `page_id`;
  - `tbl_production_lines.production_id → tbl_productions`, and ingredient lines point at their product line via `parent_id`.

### 1.4 Naming conventions [CONFIRMED]

- Route names: dotted, camelCase segments (`reports.menuCostAlerts.sendAlert`), with a few kebab ones (`reports.recipe-board`). URLs are kebab-case.
- Status columns: `string(20)` with the allowed values in a comment, not database enums. JSON goes in `text` columns.
- Services live in `app/Services/<Area>/`; report controllers in `app/Http/Controllers/Reports/`.
- Config: one file per feature (`menu_cost.php`, `cost_alert.php`, `report_cache.php`) read through `config()` so `config:cache` works.

### 1.5 Duplication and calculation inconsistencies found

| # | Finding | Impact on Recipe Studio |
|---|---|---|
| A1 | `ItemEngineeringReport` basis `average` falls back silently: average → purchase master → own recipe. The source is recorded per line but nobody acknowledges the substitution | Forbidden by C11. Recipe Studio records *requested* and *used* source and requires an acknowledged fallback |
| A2 | For an item with both a Quinos average cost and its own recipe, the `average` basis uses the **average cost**, not the rolled-up recipe | Recipe Studio shows both values and makes the choice explicit per line |
| A3 | `RecipeReportController` is single-level and uses a different cost pair (expected = purchase price, actual = average cost) | Not reused. Documented so staff are not surprised by differing numbers |
| A4 | `UomConversionService::convertToBase()` returns the quantity **unchanged** when the UOM is unknown | Not reused for costing. Recipe Studio rejects unknown units |
| A5 | All existing costing is binary float | Recipe Studio uses BCMath and fixed decimals ([D-07](roadmap-and-decisions.md#decision-log)) |
| A6 | Menu Engineering ignores the item `tax*`, `serviceCharge` and `inclusive` flags | Correct today, because no item is `inclusive` (CONFIRMED-LOCAL). Recipe Studio states the basis explicitly |
| A7 | `RecipeBoardController` treats items that are stocked but neither sold nor purchased as "Conversi" (conversion) sub-recipes | A heuristic, not a Quinos field. Used only as an import *hint* |

### 1.6 Must remain untouched

- Menu Engineering calculations, filters, exports and permissions; the Menu Cost Alert workflow and automation schedule.
- Daily Cost Alert, Report Cache behaviour, scheduler (`routes/console.php`), mail configuration.
- The sidebar structure for existing groups, and every existing route name.
- `reports_mysql` settings and the rollback guard from v1.0.x.

## 2. Service boundaries [PROPOSED]

```
                    ┌──────────────────────── GFS application (Laravel) ───────────────────────┐
  Staff (browser) ─▶│ Controllers (recipeStudio.*)  ─▶  Application services (transactions)     │
                    │                                    │                                      │
                    │      ┌─────────────────────────────┼───────────────────────────┐          │
                    │      ▼                             ▼                           ▼          │
                    │  Recipe repository        Costing core (shared)        Workflow/approval  │
                    │  (GFS tables)             ├ CostSourceResolver          (state machines)  │
                    │                           ├ UnitConverter                                 │
                    │                           ├ YieldCalculator                               │
                    │                           ├ RecipeGraph (cycles, limits)                  │
                    │                           └ CostSnapshotWriter                            │
                    │      ▲                             ▲                                      │
                    │      │                ┌────────────┴─────────────┐                        │
                    │      │                │ SourceAdapter (interface) │                        │
                    │      │                └────────────┬─────────────┘                        │
                    │      │                  QuinosSourceAdapter (read-only, MySQL 5.0 SQL)    │
                    └──────┼─────────────────────────────┼──────────────────────────────────────┘
                           ▼                             ▼
                 db_gfs_dashboard (rs_* tables)   db_gundaling (SELECT only)
```

| Responsibility | Notes |
|---|---|
| **SourceAdapter** (interface) | `searchItems()`, `items(ids)`, `recipeLines(ownerIds)`, `lastInvoicePrices(ids, since)`, `priceLevels()`, `taxSettings()`, `modifierPages(ids)`. Returns plain DTOs with source metadata and a retrieval time. The Quinos implementation is the only class that touches `reports_mysql` |
| **CostSourceResolver** | Given a line and a policy, returns `{requested, used, amount, uom, evidence, status}`. Never falls back unless the policy says so, and then flags it |
| **UnitConverter** | Purchase → inventory → recipe factors per ingredient, plus a controlled alias map and dimension checks. Rejects zero, negative, missing or cross-dimension conversions |
| **YieldCalculator** | Preparation yield per line, production output per version, portions |
| **RecipeGraph** | Builds the dependency graph over GFS versions and imported Quinos trees. SCC cycle detection and depth and line limits, ported from `ItemEngineeringReport` |
| **Cost calculator** | Recursive and memoised per run. Propagates completeness and estimate status |
| **CostSnapshotWriter** | Writes immutable `rs_cost_snapshots` and `rs_cost_snapshot_lines`; hash de-duplication |
| **PriceSimulator** | Net and guest price, cost %, contribution, suggested price |
| **Workflow** | Transitions for project, version, approval and implementation, each in one DB transaction with row locks |

**One engine, two modes** (revised in 0.1, D-13 and D-14).
- **Characterisation first.** A golden-master test of the full `ItemEngineeringReport` output is committed and green before any code moves.
- **Phase 1** moves only the leaf cost primitives. **Phase 2** moves graph building, SCC, depth and line limits, the issue taxonomy and completeness propagation into a shared core. After each move the golden master must be byte-identical.
- **Legacy mode** (float, automatic source order) remains what Menu Engineering and the alerts use.
- **Strict mode** (BCMath, explicit sources, unit validation) is what Recipe Studio approvals use.
- The modes share structure and issue handling, not arithmetic or source policy. Where they differ for the same recipe, the comparison view shows both values and the reason ([costing-and-uom.md §1.4](costing-and-uom.md#14-two-calculation-modes-one-engine)).

## 3. Domain model [PROPOSED]

```
RecipeProject ──< Recipe ──< RecipeVersion ──< VersionLine ──▶ (QuinosItemRef | CustomIngredient | RecipeVersion)
     │                             │                │
     │                             │                └──▶ ModifierOption (for type = modifier)
     │                             ├──< CostSnapshot ──< CostSnapshotLine
     │                             └──< Implementation
     ├──< ApprovalRequest ──< ApprovalRequestVersion
     │          └──< ApprovalDecision / PhysicalApproval
     ├──< Attachment
     └──< Event (audit)
```

- **Recipe**: a stable identity (`RS-YYYY-NNNN`), its `type` (`main`, `sub_recipe`, `bulk_production`, `ingredient_conversion`, `modifier`) and an optional `quinos_item_id`. The type does not change after the first submission.
- **RecipeVersion**: numbered 1, 2, 3… per recipe. It holds every content field (instructions, yield, output UOM, portion, proposed price, target cost %) and the lines. Editable only while `draft`.
- **Project**: the unit of work and approval: *new recipe*, *revision* (based on a Quinos item or an approved GFS version) or *simulation only*. A project can change several recipes together, for example a new sauce sub-recipe and the main dish that uses it, so they are approved together.
- **Revision is a project kind, not a recipe type** ([D-04](roadmap-and-decisions.md#decision-log)). A revision of a Quinos item first imports the current Quinos recipe as version 1 with `origin = quinos_import`. That version is a frozen baseline, never submitted. The proposal is version 2.
- **Ingredient conversion** (for example "whole chicken → deboned breast") is a recipe whose output is an ingredient. It is costed like a bulk production with explicit preparation yield, and can be used as a line in other recipes.

## 4. Menu Engineering integration (Phase 6) [PROPOSED]

Five states are always labelled differently, and only the first and last ever feed Menu Engineering numbers, because Menu Engineering reads Quinos:

| State | Source | Shown in Menu Engineering as |
|---|---|---|
| Current Quinos recipe | Quinos | the existing figures, unchanged |
| GFS draft proposal | `rs_recipe_versions` (draft or submitted) | link "Proposal in progress (v3)", no figures in the report table |
| GFS approved, not implemented | approved version, implementation `pending` | badge "Approved change pending in Quinos" |
| Manually implemented in Quinos | implementation `entered` | badge "Entered in Quinos, awaiting verification" |
| Verified implementation | implementation `verified` | normal figures (from Quinos); history link |

Actions on the item detail page, each permission-gated: View current recipe · Start revision · Start revision from alert · Open project · Compare current vs proposed · Simulate price · Approved history · Implementation status.

Starting a revision from a Menu Cost Alert stores the optional `menu_cost_alert_id` on the project. It **does not** acknowledge, resolve or dismiss the alert; the alert workflow stays manual. Menu Engineering's queries, filters, exports, permissions and `menu-cost:run` automation do not change. A regression test compares its output with the flag on and off.

## 5. Performance [PROPOSED]

| Risk | Mitigation | Measured in phase |
|---|---|---|
| Item search over 3,420 items on MySQL 5.0 | `LIKE 'term%'` on `code` and `name` first, then `%term%` only when the first returns under 20; `LIMIT 20`; at least 2 characters; 300 ms debounce; explicit column list (**never `image`**) | 1: p95 latency at 20 concurrent searches |
| Importing a deep Quinos tree | Load only the reachable closure: breadth-first by owner id in chunks of 200, at most `recipe_max_depth` rounds; reuse items already loaded in the run | 2: rows and queries per import |
| Recalculating a version | Pure PHP over already-loaded data; memoised per run; no Quinos call when stored costs are chosen | 3: ms per recalculation at 250 lines |
| "Live" cost refresh | Explicit button, never on every keystroke; rate-limited (`throttle`); through the Report Cache gate when it fans out | 3 |
| Sales-mix weights for modifiers | Bounded date range, run only off-peak or from cache; never per page view | 6 |
| Attachments | 10 MB per file, 50 files per project, images re-encoded by GD to cap size | 5 |
| No new Quinos background jobs in Phase 0 | None added. Any later job must pass the same admission check as `MenuCostAutomation::admission()`: the `ReportCacheWarmer` "heavy" processing window (outside operating hours, End of Day closed), a `ReportQueryProbe` ping, the adaptive "slow" state and the gate's `backgroundAdmission()` | 0 (done) |

Authorisation decisions and approval states are **never** cached. Only Quinos read results are cached, keyed by item ids and retrieval time.
