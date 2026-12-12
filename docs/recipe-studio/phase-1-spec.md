# Phase 1 implementation specification: ingredient library, cost sources, UOM [PROPOSED]

**Not started.** This is the specification Phase 1 will be built against.

**Entry criteria**, all required before any Phase 1 code is written:
1. Q-09, Q-10 and Q-12 recorded as **PASS** in [production-verification.md](production-verification.md), using [operator-procedure.md](operator-procedure.md). Failures must be resolved and recorded first.
2. The Phase 0 and 0.1 documents reviewed and accepted. **Done.**
3. The development tester scope confirmed: the four local test accounts and their permissions in §8.1 (Q-02, D-26). **Done (approved 2026-12-11).**

Phase 1 specifies only what Phase 1 needs. No placeholders for later phases: no recipe, snapshot, approval, document or implementation code, routes, tables or views.

## 1. Deliverables

| # | Deliverable | Summary |
|---|---|---|
| 1 | Read-only Quinos source adapter | Interface plus Quinos implementation, limited to the Phase 1 methods (§3) |
| 2 | Ingredient library page | Search Quinos items and custom ingredients; ingredient detail with sources and provenance |
| 3 | Paginated item search | Debounced, bounded, MySQL 5.0-safe (§4) |
| 4 | Custom ingredients and supplier quote history | Simulation-only ingredients; append-only cost history; verification by a second person |
| 5 | UOM catalogue and aliases | `rs_units` (seeded), `rs_uom_aliases` (administered), "unmapped Quinos UOM strings" list |
| 6 | Package conversions and verified density | `rs_unit_factors` for Quinos items and custom ingredients |
| 7 | Explicit cost-source resolver | Strict mode, no fallback (§6) |
| 8 | Shared costing primitives plus Menu Engineering characterisation | Golden master first, then extraction (§7) |
| 9 | Audit events | `rs_events` for every ingredient, cost, factor and alias change |
| 10 | Phase 1 permissions and server-side access control | 5 catalogue entries, map, middleware, object checks (§8) |
| 11 | First guarded migration | `create_recipe_studio_ingredient_tables` (§9) |

**Ingredients page availability (resolves the Phase 0 roadmap inconsistency).**
- Phase 1 delivers the Ingredients page.
- It is reachable only where `RECIPE_STUDIO_ENABLED=true` **and** the staff member holds `recipeStudio.index`.
- In **production the flag stays `false`**. Phase 1 is tested in development only.
- A production pilot happens only **after local acceptance** of Phase 1, as a separate approved change that names the pilot staff (Q-17, D-22). It is not part of Phase 1.
- Phase 2 adds the recipe pages; it does not "open" the Ingredients page.

## 2. Files (proposed names, following existing conventions)

| Area | Path |
|---|---|
| Config | `config/recipe_studio.php` gains only what Phase 1 reads: `search_page_size` (20), `search_min_chars` (2), `invoice_lookback_days` (180, same as Menu Engineering), `stale_after_days` (30) |
| Contract and DTO | `app/Services/RecipeStudio/Contracts/SourceAdapter.php`, `app/Services/RecipeStudio/Source/SourceItem.php` (readonly), `SourceCost.php` (readonly) |
| Adapter | `app/Services/RecipeStudio/Source/QuinosSourceAdapter.php`: the **only** Recipe Studio class that uses `reports_mysql` |
| Units | `app/Services/RecipeStudio/Units/UnitCatalogue.php`, `UnitConverter.php` (rules U1–U7) |
| Money and quantities | `app/Services/RecipeStudio/Support/Decimal.php` (BCMath wrapper: scale 20, half-up rounding, range checks) |
| Costs | `app/Services/RecipeStudio/Costs/CostSourceResolver.php` |
| Events | `app/Services/RecipeStudio/StudioEvents.php` |
| Shared costing primitives | `app/Services/Costing/InventoryUnitCost.php` (legacy float functions moved verbatim from `ItemEngineeringReport`) |
| Models | `app/Models/RecipeStudio/{Unit, UomAlias, CustomIngredient, UnitFactor, IngredientCost, StudioEvent}.php` |
| Middleware | `app/Http/Middleware/EnsureRecipeStudioEnabled.php`, alias `recipe.studio.enabled` |
| Controllers | `app/Http/Controllers/RecipeStudio/{IngredientController, CustomIngredientController, IngredientCostController, UnitFactorController, UnitController}.php` |
| Views and JS | `resources/views/recipe-studio/ingredients/{index,quinos,custom}.blade.php`, `resources/views/recipe-studio/units/index.blade.php`, `resources/js/pages/recipe-studio-ingredients.js` |
| Migration | `database/migrations/2027_xx_xx_000001_create_recipe_studio_ingredient_tables.php` |
| Tests | see §10 |

## 3. Source adapter (Phase 1 methods only)

```php
interface SourceAdapter
{
    public function available(): bool;                                    // ReportQueryProbe ping, cached ≤ 30 s
    public function searchItems(string $term, array $filters, int $page): SearchPage; // ≤ page size + 1 rows
    public function items(array $ids): array;                             // SourceItem[] by id, chunked by 200
    public function invoiceHistory(int $itemId, int $limit = 5): array;   // newest first, bounded
}
```

- **`SourceItem`** carries: `source` (`quinos`), `sourceItemId`, `code`, `name`, `categoryId`, `categoryName`, `departmentId`, `departmentName`, flags (active, sales, purchased, stocked), raw `uom`, `recipeUom`, `purchaseUom`, raw and normalised factors, raw and normalised `averageCost` and `purchasePrice`, and `retrievedAt`.
- **Selected columns:** explicit list only. **Never** `image`, `cookingInstruction`, `notes` or any other longtext or blob.
- **Floats:** each needed FLOAT is read with its `CAST(… AS DECIMAL(30,10))` companion and normalised as in [costing-and-uom.md §4.4](costing-and-uom.md#44-original-source-values-as-evidence).
- **Write protection:**
  - nothing in the adapter calls `insert`, `update`, `delete`, `statement`, `unprepared` or `Schema::connection`;
  - a static test scans `app/` for these against `reports_mysql`;
  - the class runs every query through a `select`-only helper that refuses anything not starting with `SELECT`.

## 4. Paginated item search

- **Input:** `q` is trimmed, 2–60 characters. LIKE wildcards (`%`, `_`, `\`) are escaped. Filters: `active` (default 1), `purchased`, `stocked`, `sales`, `source` (quinos, custom, all). `page` ≥ 1.
- **Query shape** (MySQL 5.0-safe, one statement, no `COUNT(*)`):

  ```sql
  SELECT i.id, i.code, i.name, i.category_id, i.uom, i.recipeUom, i.purchaseUom, i.active, i.purchased, i.stocked, i.sales
    FROM tbl_items i
   WHERE (i.code LIKE ? OR i.name LIKE ?) AND i.active = 1 [AND i.purchased = 1] [AND i.stocked = 1]
   ORDER BY CASE WHEN i.code LIKE ? THEN 0 WHEN i.name LIKE ? THEN 1 ELSE 2 END, i.name
   LIMIT 21 OFFSET ?
  ```

  The bindings are `%term%` for the filter and `term%` for the ranking. The 21st row only signals "next page". Categories are resolved with a second `IN (…)` query for the ≤ 20 category ids on the page.
- **Cost figures are not part of search results.** They load on the detail view, and only with `recipeStudio.costs`.
- **Throttling:**
  - **HTTP:** `throttle:60,1` per staff member.
  - **Client:** 300 ms debounce, minimum 2 characters, and an `AbortController` cancels the previous request.
  - **Server:** returns 503 with a clear message when `available()` is false. Custom ingredients remain searchable, because they live in the app database.
- **Character set (C-09, production):** Quinos tables are `latin1_swedish_ci` and the connection is latin1, unlike the local copy's utf8 tables. A search term with characters outside latin1 is answered with "no match" and a short note, never an error or a mangled query. Search tests run against latin1 tables, matching production.
- No preload of the Quinos catalogue, and no caching of authorisation. Search results are not cached in Phase 1, because a 3,420-row table with a `LIMIT` is cheap. This is re-measured in Phase 1 testing (p95 at 20 concurrent searches).

## 5. Ingredient library

**Quinos item detail**:
- provenance block: source, id, code, category and department, raw UOM strings and factors, retrieved time;
- unit validation result (U1–U7);
- three **separate** cost cards, never merged:
  - average cost;
  - purchase-price reference (purchase price ÷ purchase-to-inventory factor);
  - last invoice, with date, supplier and line conversion, plus the 5 most recent invoice lines;
- GFS-side factors (package, density) with their status;
- history (events).

The cost cards are rendered only with `recipeStudio.costs`.

**Custom ingredient**:
- create (draft) and edit while draft; `retire` instead of delete once referenced or priced;
- fields per [database-design.md §2.1](database-design.md#21-phase-1-units-ingredients-events-6-tables);
- quotes and estimates are appended to `rs_ingredient_costs` (`supersedes_id` for corrections);
- a quote **reference text** only. Quote file attachments arrive with `rs_attachments` in Phase 5, and attach to the cost row without needing a project.

**Verification** (Q-20, D-25):
- **Financial values** need `recipeStudio.verifyCost` (Purchasing, Finance / Cost Control):
  - cost rows: supplier quotes, manual costs, zero costs;
  - factors of kind `purchase_to_inventory` and `package`.
- **Measurements** need `recipeStudio.verifyMeasurement` (authorised operational staff): factors of kind `density`, `inventory_to_recipe` and `portion`.
- The server refuses (403) a verification through the wrong route for the factor's kind. A financial value is never verified with `verifyMeasurement`, nor a measurement with `verifyCost`.
- **Verifier ≠ the person who entered it**, checked on the server inside a transaction with `lockForUpdate`.
- `rejected` requires a reason.
- Approval-time measurements (edible yield, production yield, measured output, portions) arrive with recipes in Phase 2 and use the same permission.

## 6. Cost-source resolver (strict)

`resolve(ingredient, requestedSource, asOf)` returns `SourceCost{requested, used, amount, unit, normalisedUnitCost, status, evidence, issues}`.

- Exactly the requested source, or `used = null` with the issue `no_cost`. **No fallback** in Phase 1; fallbacks belong to recipe lines (Phase 2, `recipeStudio.costOverride`).
- Sources available in Phase 1:
  - Quinos: `quinos_average`, `quinos_purchase`, `quinos_last_invoice`;
  - custom ingredients: `supplier_quote`, `manual_verified`, `estimate`, `zero_cost`.
- `quinos_recipe` is Phase 2.
- Missing → `NULL`; zero only via `zero_cost`. Range, underflow and precision checks follow [costing-and-uom.md §4.3](costing-and-uom.md#43-range-and-precision-checks-run-before-anything-is-stored). Unit validation follows §2.3 of the same document.

## 7. Shared costing engine: Phase 1 part

1. **Characterisation first.**
   - Add `tests/Feature/ItemEngineeringCharacterizationTest.php`. It renders the complete `ItemEngineeringReport` result (rows, costs, sources, flags, issues, ingredient trees) as canonical JSON for every basis (`average`, `purchase`, `last`) and price levels 1 and 2.
   - It uses `SeedsMenuEngineering` plus extra fixtures for each issue type (cycle, depth, no conversion, invalid yield, Price 1 fallback, last invoice with a line conversion).
   - The result is compared with committed golden files in `tests/Fixtures/menu-engineering/`.
   - **These tests are committed and pass on the unmodified code before any extraction.**
2. **Extract only the leaf primitives Phase 1 needs** into `App\Services\Costing\InventoryUnitCost`:
   - purchase unit, invoice unit price, the price-level rule;
   - the code is moved verbatim (float);
   - `ItemEngineeringReport` delegates to it;
   - the golden files must match **byte for byte**.
3. **Strict counterparts** live in Recipe Studio (`CostSourceResolver` with `Decimal`). They share source *definitions* and labels, not float arithmetic.
4. **Deferred to Phase 2:** extracting graph, SCC, depth and line limits, and completeness propagation. Phase 1 has no recipes to traverse, so extracting them now would be speculative.

## 8. Permissions and access control (Phase 1)

| Catalogue key (Security Settings, "Recipe Studio" group) | Allows |
|---|---|
| `recipeStudio.index` | Open the Ingredients page; search; view non-financial details |
| `recipeStudio.costs` | See cost cards, invoice history and cost history |
| `recipeStudio.manageIngredients` | Create and edit custom ingredients; record quotes, estimates and zero costs; record factors and density; maintain aliases |
| `recipeStudio.verifyCost` | Verify or reject financial values entered by someone else: costs, quotes, zero costs, purchase and package factors |
| `recipeStudio.verifyMeasurement` | Verify or reject measurements entered by someone else: density, inventory-to-recipe and portion factors |

| Route name | Method, URL | Mapped permission (`$permissionMap`) | Object checks |
|---|---|---|---|
| `recipeStudio.ingredients.index` | GET `/recipe-studio/ingredients` | `recipeStudio.index` | — |
| `recipeStudio.ingredients.search` | GET `/recipe-studio/ingredients/search` | `recipeStudio.index` | throttle |
| `recipeStudio.ingredients.quinos` | GET `/recipe-studio/ingredients/quinos/{id}` | `recipeStudio.index` | cost cards only with `costs` |
| `recipeStudio.ingredients.custom.show` | GET `/recipe-studio/ingredients/custom/{ingredient}` | `recipeStudio.index` | as above |
| `recipeStudio.ingredients.custom.store` / `.update` / `.retire` | POST / PUT / POST | `recipeStudio.manageIngredients` | update only while draft |
| `recipeStudio.ingredients.costs.store` | POST `/recipe-studio/ingredients/costs` | `recipeStudio.manageIngredients` | also requires `costs` |
| `recipeStudio.ingredients.costs.verify` | POST `/recipe-studio/ingredients/costs/{cost}/verify` | `recipeStudio.verifyCost` | also `costs`; not own entry |
| `recipeStudio.ingredients.factors.store` | POST `/recipe-studio/ingredients/factors` | `recipeStudio.manageIngredients` | — |
| `recipeStudio.ingredients.factors.verify` | POST `/recipe-studio/ingredients/factors/{factor}/verify` | `recipeStudio.verifyCost` | kind `purchase_to_inventory` or `package` only; not own entry |
| `recipeStudio.ingredients.factors.verifyMeasurement` | POST `/recipe-studio/ingredients/factors/{factor}/verify-measurement` | `recipeStudio.verifyMeasurement` | kind `density`, `inventory_to_recipe` or `portion` only; not own entry |
| `recipeStudio.units.index` / `recipeStudio.units.aliases.store` | GET / POST `/recipe-studio/units` | `recipeStudio.index` / `recipeStudio.manageIngredients` | — |

- **Middleware order:** `staff.auth`, `route.permission`, `recipe.studio.enabled`. With the flag off, every route returns 404, even for permitted staff. With it on, the permission check still applies.
- **Sidebar:** a "Recipe Studio" group with one entry, "Ingredients", rendered only when the flag is on and `hasAccess('recipeStudio.index')`.
- **No grants:** no migration, seeder or command inserts `security_permissions` rows.
- **Financial data is removed on the server:** the JSON fields and Blade sections are not generated without `costs`. This is asserted on the response body.

### 8.1 Development test accounts (Q-02)

Four designated accounts, **in the local development environment only**:
- created by hand through Staff Settings and Security Settings at the start of Phase 1;
- generic names, `@example.invalid` e-mail addresses, and local passwords that are never committed;
- no migration, seeder or command creates them;
- nothing here is granted in production.

| Account | Represents | `index` | `costs` | `manageIngredients` | `verifyCost` | `verifyMeasurement` | Other |
|---|---|---|---|---|---|---|---|
| `rs-test-admin` | technical administration | ✓ | ✓ | ✓ | ✓ | ✓ | `settings.staff`, `settings.security` (to grant the others locally) |
| `rs-test-ingredients` | ingredient management | ✓ | ✓ | ✓ | — | — | — |
| `rs-test-costverify` | cost verification (Purchasing, Finance / Cost Control) | ✓ | ✓ | — | ✓ | — | — |
| `rs-test-viewer` | restricted viewing | ✓ | — | — | — | — | — |

What the accounts let Phase 1 exercise:
- **Separation of duties:** `rs-test-ingredients` enters a quote and a density; `rs-test-costverify` verifies the quote; `rs-test-admin` verifies the density as the measurement verifier. Each verifier is refused on their own entries and on the other kind of value.
- **Restricted viewing:** `rs-test-viewer` sees no financial field in any response body.
- **Feature tests** create equivalent staff in the in-memory database; they never depend on these accounts.

## 9. First migration

`create_recipe_studio_ingredient_tables` creates, in this order:
1. `rs_units`, seeded with g, kg, mg, ml, cl, L, pcs, portion, serving and pack (`origin = seed`);
2. `rs_uom_aliases`, seeded with unambiguous metric aliases only (`origin = seed`); administrators add others (`origin = admin`);
3. `rs_custom_ingredients`;
4. `rs_unit_factors`;
5. `rs_ingredient_costs`;
6. `rs_events`, with `project_id` and no FK;
7. the `CHECK` constraints, on MySQL and MariaDB only.

Rules:
- `guardAppDatabase()` runs first in `up()` and `down()`.
- **Seed definition:** the seed rows are a private constant **inside the migration file**. `up()` inserts exactly that list, and `down()` compares against the same list, so later code changes cannot alter what counts as "seed".
- **Seed rows are immutable** in the application: the `Unit` and `UomAlias` models throw on `updating` and `deleting` when `origin = seed`.
- **`down()` is seed-aware** ([database-design.md §7](database-design.md#7-migration-sequence)). It first checks, without changing anything:
  1. `rs_custom_ingredients`, `rs_unit_factors`, `rs_ingredient_costs` and `rs_events` are empty;
  2. every `rs_uom_aliases` row is a seed row: `origin = seed`, and `source`, `raw` and the unit code equal an entry of the seed list;
  3. every `rs_units` row is a seed row: `origin = seed`, and `code`, `name`, `dimension` and `to_base` (compared as decimal strings) equal an entry of the seed list.
- **If any check fails**, `down()` throws and drops nothing. The message names each table and its count of non-seed rows, with no values, and tells the operator to back up and decide deliberately.
- **If all checks pass**, only unchanged seed rows remain, so `down()` drops the tables in reverse order. It **never issues `DELETE` or `TRUNCATE`**: the seed rows disappear only with their table. A missing seed row does not block rollback, because no business data is lost.
- It is tested up, down and up on SQLite, and on a scratch MySQL 8.0 or MariaDB schema.
- It is **not** run on production in Phase 1.

## 10. Phase 1 definition of done

- **New tests** cover every case listed for Phase 1 in [testing-strategy.md §3](testing-strategy.md#3-future-test-cases-not-implemented-not-claimed), plus the database, decimal, UOM, provenance and integrity cases in §4 of that document that apply to Phase 1 tables, including the seed-aware rollback cases (§4.1) and the two verification permissions.
- **Manual separation-of-duties check** with the four development accounts (§8.1).
- **The golden-master tests pass before and after extraction** with identical output.
- **`RecipeStudioFoundationTest` is updated:** routes now exist but return 404 with the flag off, return 403 without permission, and enabling the flag still grants nothing.
- **Regression:** the full suite passes; Menu Engineering, Menu Cost Alert, Report Cache and branding tests are unchanged.
- **Manual check in development:**
  - search latency;
  - the Quinos-offline banner;
  - financial fields absent without `costs`;
  - the loading overlay ([ui-ux.md §6](ui-ux.md#6-loading-and-waiting-states)) on search, filters and saves;
  - dark mode;
  - mobile layout.
- **Nothing deployed to production, and the flag stays false there.**

## 11. Out of scope for Phase 1

- Recipes, lines, modifiers and imports (Phase 2); snapshots and price simulation (Phase 3); approval and notifications (Phase 4); attachments, documents, QR codes and PDF (Phase 5); Menu Engineering and alert integration (Phase 6).
- New scheduled jobs, emails, packages, nginx or PHP upload limits.
- Any change to Menu Engineering output: the golden master proves none.
