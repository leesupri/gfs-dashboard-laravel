# Quinos integration (read-only)

Quinos is the point-of-sale and inventory system. Recipe Studio **reads** it through one adapter and never writes to it.

## 1. Where the facts come from

| Source | Label |
|---|---|
| Code in this repository that already queries Quinos | **[CONFIRMED]** |
| Read-only `SHOW COLUMNS` and aggregate `COUNT`/`SUM` queries run on 2026-12-10 against the **local copy** (MariaDB 10.5.6, 133 tables and views). No item names, prices or staff data were read | **[CONFIRMED-LOCAL]** |
| Production Quinos (MySQL 5.0.21, latin1): read-only checks run by the operator on 2026-12-11. Schema and SELECT-only account **PASS** (Q-10, Q-12); Q-09 in progress ([production-verification.md](production-verification.md)) | **[PROD]** |
| Quinos 7 application code: `Quinos7.jar` on the development PC (SHA-256 `4F0691AF…EFF0B`, classes dated 2025-10-15), bytecode read with `javap` on 2026-12-11 | **[CODE]**: true for that build. Production's `C:\Quinos 7 2020\Quinos7.jar` has the same SHA-256 and size (2026-12-11); confirmation that Quinos runs that file is pending (Q09-5) |
| Answers from the Quinos operator (2026-12-11) | **[OPERATOR]** |

## 2. Verified schema

Only the columns Recipe Studio needs are listed.

### 2.1 Tables and views

| Object | Columns used | Label |
|---|---|---|
| `tbl_items` (107 columns) | `id` bigint, `code`, `name`, `name2`, `category_id`, `active`, `sales`, `purchased`, `stocked`, `uom`, `recipeUom`, `purchaseUom` (varchar), `inventoryToRecipeConversion` float, `purchaseToInventoryConversion` float, `purchasePrice` float, `averageCost` float, `price1`…`price6` double, `production` float, `inclusive` bit, `tax1` tinyint, `tax2`/`tax3` bit, `serviceCharge` tinyint, `modifier` bit, `combo` bit, `modifier1_id`…`modifier4_id`, `page_id`, `partner_id`, `saved`, `updated` datetime | CONFIRMED-LOCAL; costing columns CONFIRMED in code |
| `tbl_items.image` | longblob | **Never selected** (performance) |
| `tbl_items` `overhead`, `waste`, `variance`, `tolerance` (float); `cookingInstruction`, `notes` (longtext); `prepTime`, `duration` (float) | Present | Meaning **[UNRESOLVED]**; not used for costing |
| `tbl_recipes` | `id`, `recipe_item_id` (owner), `item_id` (ingredient), `quantity` float (in the ingredient's **recipe UOM**), `idx` (order) | CONFIRMED |
| `tbl_categories` | `id`, `code`, `name`, `department_id`, `type`, `priority` | CONFIRMED-LOCAL |
| `tbl_departments` | `id`, `code`, `name` | CONFIRMED-LOCAL |
| `tbl_pages` | `id`, `code`, `name`, `parent_id`, `forcedModifier`, `active` | CONFIRMED (modifier use in `ItemEngineeringReport`) |
| `tbl_purchase_invoice_lines` | `item_id`, `purchase_invoice_id`, `quantity`, `unitPrice` float (per purchase unit), `purchaseUom`, `purchaseConversion` float, `waste` | CONFIRMED |
| `tbl_purchase_invoices` | `id`, `date`, `partner_id`, `warehouse_id`, `currency`, `taxAmount`, `taxRate`, `discount` | CONFIRMED |
| `tbl_partners` | `id`, `name`, `code`, `supplier` bit | CONFIRMED |
| `tbl_productions` / `tbl_production_lines` | `date`, `warehouse_id`; lines `item_id`, `quantity`, `unitCost`, `parent_id`, `production_id` | CONFIRMED (Production Card) |
| `tbl_setting` (1 row) | `dineInPriceLevel`, `takeAwayPriceLevel`, `deliveryPriceLevel`, `tabPriceLevel`, the matching `*ServiceChargeRate`, `tax1Rate`…`tax3Rate`, `compoundTax`, `taxOnServiceCharge`, `taxBeforeDiscount`, `serviceChargeBeforeDiscount`, `rounding`, `decimalCurrency` | CONFIRMED-LOCAL (new in this audit) |
| `v_average_cost` (view) | `item_id`, `quantity` double, `unitCost` double | CONFIRMED-LOCAL; definition not read; **not used** ([Q-11](roadmap-and-decisions.md#open-questions)) |
| `v_production_card` (view) | production lines with item, category, UOM, `unitCost`, warehouse | CONFIRMED-LOCAL |

### 2.2 Conversion semantics

| Fact | Evidence | Label |
|---|---|---|
| `inventory qty = purchase qty × purchaseToInventoryConversion` | `ItemEngineeringReport` (`invQty = quantity × purchaseConversion`); data `Kg → Gram 1000`, `Lsn → Pcs 12`, `Bks → Kg 0.5` | CONFIRMED |
| `cost per inventory unit = purchasePrice ÷ purchaseToInventoryConversion` | `purchaseUnit()` | CONFIRMED |
| `cost per inventory unit (invoice) = line.unitPrice ÷ line.purchaseConversion` | `inventoryUnitPrice()` | CONFIRMED |
| `recipe qty = inventory qty × inventoryToRecipeConversion` | `recipeCost()` divides recipe qty by it; data `Kg → Gram 1000`, `Liter → ML 1000`, `Whole → Slice 8` | CONFIRMED |
| `tbl_recipes.quantity` is in the ingredient's recipe UOM | `recipeCost()` | CONFIRMED |
| `production` on an owner item = inventory units produced by one run of its recipe lines | `ItemEngineeringReport`; Quinos `Item.buildProductionRecipes` ([§2.5](#25-field-semantics-matrix-quinos-7)) | CONFIRMED in this repository and in the Quinos code; production data consistent (Q-09 in progress) |
| `averageCost` is per inventory unit; for a stocked produced item, it is the **last production's** cost | Quinos `ItemService.updateLastProductionCost` ([§2.5](#25-field-semantics-matrix-quinos-7)) | CODE; production data −0.0 % (Q-09) |
| Production records are in **recipe** units (product and ingredient lines); ingredient lines are stored negative; line `unitCost` is per **inventory** unit for ingredients and per **recipe** unit for the product | Quinos `ProductionService`, `StockService` ([§2.5](#25-field-semantics-matrix-quinos-7)) | CODE; local revaluation ±0.0004 %. *Supersedes the Phase 0.1 note that the product line's quantity was in inventory units* |

### 2.3 Prices, tax and service

| Fact | Label |
|---|---|
| All four order types use price level **2** (`tbl_setting`) | CONFIRMED-LOCAL |
| Service charge **5 %** for every order type; `tax1Rate` **10 %**; tax2 and tax3 0 % | CONFIRMED-LOCAL |
| `taxOnServiceCharge = 0`, `compoundTax = 0`, `taxBeforeDiscount = 0`, `serviceChargeBeforeDiscount = 0` | CONFIRMED-LOCAL |
| `rounding = 50` (bill rounding), `decimalCurrency = 0` | CONFIRMED-LOCAL |
| No item has `inclusive = 1`, so stored prices exclude tax and service | CONFIRMED-LOCAL |
| Sold items: 988 with tax1 and service, 61 with tax1 only, 5 with neither | CONFIRMED-LOCAL |

### 2.4 Observed data shape (aggregates only)

| Measure | Local copy |
|---|---|
| Items / sold / purchased / stocked | 3,420 / 1,054 / 2,093 / 2,166 |
| Items with `modifier` flag / `combo` flag | 254 / 46 |
| Recipe lines / owning items / lines with qty ≤ 0 | 6,086 / 1,192 / 2 |
| Owners: sold only / stocked only / neither / sold and stocked / purchased and stocked / all three | 820 / 260 / 56 / 48 / 7 / 1 |
| `production ≠ 1` / `production ≤ 0` | 484 / 0 |
| `purchaseToInventoryConversion ≠ 1` / `≤ 0` | 11 / 0 |
| `inventoryToRecipeConversion ≠ 1` / `≤ 0 or NULL` | 762 / **14** |
| Items with blank `uom`, `recipeUom` and `purchaseUom` | 708 (each) |
| `overhead ≠ 0` / `waste ≠ 0` / cooking instructions present / `prepTime ≠ 0` | 36 / 0 / 0 / 0 |
| Purchase invoice lines / conversion ≠ 1 / UOM differs from the item master / **conversion differs from the item master** | 58,819 / 1,007 / 691 / **285** |

Consequences:
1. **UOM strings are free text.** They vary in case and spelling: `Kg`, `Gram`, `gr`, `Liter`, `Ltr`, `L`, `ML`, `Ml`, `Pcs`, `Piece`, `Btl`, `BTL`, `Botol`, `Lembar`, `Lmbr`, `Porsi`, `porsi`, `slice`, `Sliced`, plus local units such as `Ikat`, `Sisir`, `Gantang`, `Loyang`. Recipe Studio needs a controlled alias map (see [costing-and-uom.md §2](costing-and-uom.md#2-units-of-measure)).
2. **The invoice line's own conversion must be used for invoice prices.** It differs from the item master on 285 lines.
3. **Quinos stores no preparation yield.** `waste` is 0 everywhere and there are no instructions, so trim loss and method data live only in Recipe Studio.
4. 14 items cannot convert from inventory to recipe units. Any recipe using them is incomplete, as in Menu Engineering today (`no_conversion`).

### 2.5 Field-semantics matrix (Quinos 7)

**Notation:**
- `c_p` = `tbl_items.purchaseToInventoryConversion`;
- `c_r` = `tbl_items.inventoryToRecipeConversion`;
- `P` = `tbl_items.production`;
- "inv" = the item's inventory UOM (`uom`); "rec" = its recipe UOM (`recipeUom`); "pur" = its purchase UOM.

**Status labels** (see §1):
- **CODE:** read in the bytecode of the local build (method named).
- **LOCAL:** consistent on the local data copy.
- **PROD:** consistent in the production run of 2026-12-11.
- **OPERATOR:** confirmed by the Quinos operator.
- **PENDING:** not yet verified.

Production's `Quinos7.jar` has the inspected build's SHA-256 (2026-12-11). Every CODE row counts as verified for production once Q09-5 confirms that Quinos runs that file.

**`tbl_items.production` and production transactions are different fields with different units.** `production` is master data: inventory units per recipe run. Production-line quantities are transaction data in recipe units. The product line bridges them: its quantity = planned inventory units × `c_r`.

| Field | Unit basis | Conversion direction | Formula (as Quinos computes it) | Evidence | Status |
|---|---|---|---|---|---|
| `tbl_items.production` (`P`) | **inv** units of the owner item produced by **one run** of its recipe | none (a count per run) | Plan: each stocked ingredient needs `n_inv × recipe qty ÷ P` (rec units of the ingredient) for `n_inv` inv units of output. Non-stocked sub-recipes are expanded with `n_inv ÷ P × recipe qty ÷ c_r(sub)`, which is inv units of the sub-recipe. Fallback cost `= Σ recipe-line cost × (100 + overhead) ÷ 100 ÷ P` (`P = 0` treated as 1 there, unguarded in the plan). Menu Engineering: portion `= batch ÷ P` (no overhead) | `Item.buildProductionRecipes`, `Item.getAverageUnitCost`, `getTotalProductionCostOverhead`; `ItemEngineeringReport::recipeCost` | CODE; LOCAL (closest to `averageCost` on 30 of 82 within 10 %, H2 never); PROD (H1 closest: +29.1 % vs −99.9 % and −87.1 %); OPERATOR (productions built from the plan) |
| `tbl_items.averageCost` | currency per **inv** unit | — | Read: `getAverageUnitCost` returns it when > 0, else the fallbacks (purchased: `purchasePrice ÷ c_p × 100 ÷ (100 − waste)`; produced: the line above). **Written by:**<br>(1) production save: `:= product-line unitCost × c_r` (overwrite, last production wins);<br>(2) purchase-invoice save. Per line, **unless** the Quinos setting `fixed_cost` is present: `last_purchase` set → `:= unitPrice ÷ purchaseConversion`; otherwise, with moving average on, the stock-weighted moving average with the waste-reduced quantity. After the save, **only when moving average is off**, every line's item gets `:= Σ(q × unitCost) ÷ Σ q` from view `v_average_cost` (`q > 0`, `unitCost > 0`), whatever `fixed_cost` or `last_purchase` say. This site has moving average on (operator), so a purchase invoice blends the value into the moving average, unless `last_purchase` or `fixed_cost` is set (neither has been read);<br>(3) Inventory report, **non-stocked** items only: `Σ flattened ingredient qty ÷ P × recipe cost` (B ÷ P, no overhead) | `ItemService.updateLastProductionCost`, `PurchaseInvoiceService.save`, `ItemService.updateCostPriceMovingAverage` / `updateCostPrice` / `calculateAverageCost` | CODE; PROD (equals product unitCost × `c_r`, −0.0 %); OPERATOR (moving average). The `v_average_cost` definition is unreadable with the SELECT-only account (Q-11) |
| Purchase invoice `quantity` | **pur** units (`line.purchaseUom`) | pur → inv: `inv qty = quantity × purchaseConversion` | Stock `+= quantity × purchaseConversion` | `StockService.update(PurchaseInvoice)` | CODE; this repository uses the same rule |
| Purchase invoice `unitPrice` | currency per **pur** unit | pur → inv: `÷ purchaseConversion` | `subtotal = quantity × unitPrice`; per inv unit `= unitPrice ÷ purchaseConversion` | `PurchaseInvoiceLine.getSubtotal`, `PurchaseInvoiceService.save`; `ItemEngineeringReport::inventoryUnitPrice` | CODE; LOCAL |
| Purchase invoice `purchaseConversion` | inv units per 1 pur unit, **on the line** | pur → inv | Copied from the item's `c_p` when the item is chosen; may be edited per line | `PurchaseInvoiceLine.setItem` | CODE |
| `tbl_items.purchaseToInventoryConversion` (`c_p`) | inv units per 1 pur unit | pur → inv: `× c_p` (quantities), `÷ c_p` (prices) | Default for invoice lines; purchase-price fallback `purchasePrice ÷ c_p` | `PurchaseInvoiceLine.setItem`, `Item.getAverageUnitCost`; `ItemEngineeringReport::purchaseUnit` | CODE; LOCAL (`Kg → Gram 1000`, `Lsn → Pcs 12`) |
| `tbl_items.inventoryToRecipeConversion` (`c_r`) | rec units per 1 inv unit | inv → rec: `× c_r` (quantities), `÷ c_r` (prices) | Recipe cost per rec unit `= getAverageUnitCost ÷ c_r` (`c_r = 0` treated as 1 there); stock posting divides by it unguarded | `Item.getRecipeCost`, `StockService.update(Production)` | CODE; LOCAL |
| `tbl_recipes.quantity` | **rec** units of the **ingredient**, per run of the owner (one run yields `P` inv units of the owner) | rec → inv of the ingredient: `÷ c_r(ingredient)` | Line cost `= quantity × averageCost(ingredient) ÷ c_r(ingredient)`; batch cost B = Σ line costs; H1 = B ÷ P | `Recipe.getTotalCost`, `Item.getTotalProductionCost`; `ItemEngineeringReport::recipeCost` | CODE; LOCAL; PROD consistent (H1) |
| Production **ingredient** line `quantity` (`parent_id` set) | **rec** units of the ingredient; **negative = consumption** | rec → inv: stock `+= quantity ÷ c_r(ingredient)` | Built from the plan: `−(n_inv × recipe qty ÷ P)`, flattened to stocked ingredients; may be edited by hand on the form. A positive line adds stock and lowers the product cost | `ProductionService.buildProduction`, `StockService.update(Production)` | CODE; LOCAL (revaluation ±0.0004 % on 6 items); OPERATOR (built from the plan, checked by the storekeeper); PROD **PENDING** (follow-up run) |
| Production **ingredient** line `unitCost` | currency per **inv** unit of the ingredient, a **snapshot** taken when the item is chosen | inv → rec: `÷ c_r(ingredient)` | `:= getAverageUnitCost()` at that moment; line value `= −quantity × unitCost ÷ c_r(ingredient)` | `ProductionLine.setItem`, `ProductionService.save` | CODE; LOCAL; PROD **PENDING** |
| Production **output** line `quantity` (`parent_id` null) | **rec** units of the product | rec → inv: stock `+= quantity ÷ c_r` | Built: `planned inv units × c_r`; the operator enters it in the recipe UOM shown | `ProductionService.buildProduction`, `ProductionLine.getUom` | CODE; OPERATOR (entered in the recipe unit); PROD **PENDING**: if the output had been entered in inventory units, consumed per output would be about `c_r` times the recipe, and the follow-up decomposition would show a yield part near `(c_r − 1) × 100` points |
| Production **output** line `unitCost` | currency per **rec** unit of the product | rec → inv: `× c_r` | `:= Σ −(qty × unitCost ÷ c_r(ingredient)) ÷ output quantity` over the ingredient lines; then `averageCost := unitCost × c_r` | `ProductionService.save`, `ItemService.updateLastProductionCost` | CODE; LOCAL; PROD (averageCost = unitCost × `c_r`, −0.0 %) |

**Consequences** (no automatic change follows from them; Menu Engineering is unchanged):
1. H1 = B ÷ P and `averageCost` are both per inventory unit. They are comparable, but they answer different questions: today's recipe at today's prices against the cost of the last production. Their difference is decomposed by the Q-09 helper ([production-verification.md](production-verification.md#q-09-meaning-of-production-and-the-basis-of-averagecost)).
2. Production-line quantities must never be compared with `P` directly. Compare consumed per output in recipe units (`consumed ÷ (output ÷ c_r)`) with `recipe qty ÷ P`.
3. Menu Engineering differs from Quinos's own *fallback* in two places. It applies no `overhead` uplift, and its purchase-price fallback has no `waste` uplift. Both matter only when an ingredient's `averageCost` is 0 or the item has an overhead. They are recorded as legacy behaviour and are not changed.

## 3. The read-only adapter [PROPOSED]

- **One class** (`QuinosSourceAdapter`) behind a `SourceAdapter` interface. It is the only Recipe Studio code allowed to use `DB::connection('reports_mysql')`, and only `select()` and the query builder's `get()`, `first()` and `pluck()`.
- **Enforcement:**
  - A unit test scans `app/` for `reports_mysql` used together with `insert`, `update`, `delete`, `statement`, `unprepared` or `Schema::connection('reports_mysql')` and fails on any match.
  - Production keeps relying on the Quinos database account having SELECT-only rights. Whether it does is Q-12, checked with `SHOW GRANTS FOR CURRENT_USER()` through the portal's own connection, never by testing writes ([production-verification.md](production-verification.md#q-12-select-only-rights-of-the-production-reporting-account)).
- **Every value it returns carries provenance:** `source = 'quinos'`, `source_item_id`, `code`, `name`, category and department, the original UOM strings, the original conversion floats, the cost field used and `retrieved_at`.
- **Item search:**
  - 20 rows per page with explicit columns;
  - `active = 1` by default;
  - filters for purchased / stocked / sold;
  - no `image`, no `cookingInstruction`, `notes` or other longtext columns.
- **Tree import:** breadth-first by `recipe_item_id IN (…)`, chunks of 200, at most `menu_cost.recipe_max_depth` rounds; a cycle or limit is reported, not followed.
- **Imported recipes are snapshots.** After import, a GFS draft never changes when Quinos changes. "Refresh from Quinos" is an explicit action that writes a *new* draft or a new cost snapshot.

### 3.1 Quinos offline

| Situation | Behaviour |
|---|---|
| Ping fails (`ReportQueryProbe`) | Banner: "Live Quinos data unavailable since HH:MM. Showing stored values." Search, import and refresh buttons are disabled with that reason |
| Opening drafts, snapshots, approvals, documents | Works; these use only the app database |
| Costing | Uses stored costs and custom ingredients. Every Quinos-sourced line shows its `retrieved_at`; lines older than `recipe_studio.stale_after_days` (proposed: 30) show a "stale" badge |
| Missing live value | Stays missing (`no_cost`). It is never replaced by another source without the explicit, audited fallback |

### 3.2 Future POS adapters

The interface returns neutral DTOs: an item, a recipe line, a price set, tax settings and a modifier group. All of them carry the generic `source`, `source_item_id` and `uom` fields. Nothing in costing or workflow code may read a Quinos column name. A second POS needs only a new adapter plus a UOM alias set.

## 4. SQL compatibility

Production is MySQL 5.0.21. Adapter queries must use only:

- `SELECT` with `JOIN`, `WHERE`, `GROUP BY`, `ORDER BY`, `LIMIT n` / `LIMIT n OFFSET m`, `IN (…)`, `LIKE`, `COALESCE`, `IFNULL`, `CASE`, ordinary aggregates. Prefer `JOIN` to `IN (SELECT …)`: MySQL 5.0 rewrites `IN (SELECT …)` as a *dependent* subquery and runs it once per outer row;
- named bindings handled by PDO with emulated prepares, as configured by `DB_REPORTS_EMULATE_PREPARES=true` in production.

They must **not** use:

- CTEs (`WITH`) or window functions (MySQL 8.0+);
- JSON functions (5.7+);
- `->`/`->>`;
- generated columns;
- `utf8mb4` literals or collations (production is latin1);
- `GROUP_CONCAT` results relied on beyond 1,024 bytes;
- `INSERT … ON DUPLICATE KEY` (no writes at all).

Reserved words used as aliases are quoted or avoided. During this audit, `lines` failed as an alias on MariaDB.

FLOAT values arrive as PHP floats in both environments, but not with the same value. Production (emulated prepares, confirmed by C-08 on 2026-12-11) parses the server's shortened text, so `0.1` stays `0.1`. Local development (native prepares) receives the raw single-precision value, `0.100000001490116`. Strict-mode reads therefore add `CAST(col AS DECIMAL(30,10))`, checked by C-08; see [costing-and-uom.md §4.4](costing-and-uom.md#44-original-source-values-as-evidence). `SHOW … LIKE` statements cannot take bound parameters under native prepares, so identifiers are inlined only from fixed, validated lists.

A test helper may run each adapter query through a list of forbidden tokens. The real guarantee is running the Phase 1 adapter against a MySQL 5.0-compatible instance before release ([Q-10](roadmap-and-decisions.md#open-questions)).
