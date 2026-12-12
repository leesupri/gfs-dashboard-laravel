# Production verification: Q-09, Q-10, Q-12 (read-only)

Phase 1 may not start until all three are **PASS**, or a failure has been resolved and the outcome recorded in [roadmap-and-decisions.md](roadmap-and-decisions.md#open-questions).

**Status as of 2026-12-11: Q-10 PASS and Q-12 PASS on production (run 20261211-1546). Q-09 REVIEW: the unit question is resolved and the production `Quinos7.jar` hash matches the inspected build; still needed are the active-path confirmation (Q09-5), the independent calculation and checks by hand (Q09-6), the breakdown of the +29.1 % (Q09-3) and the Menu Engineering comparison (Q09-4) need a follow-up run ([operator-procedure.md §11](operator-procedure.md#11-q-09-follow-up-run-only-the-q-09-script)).** The local column shows a dry run on the development PC's MariaDB copy. It is evidence for planning only and **proves nothing about production** (MySQL 5.0.21, latin1).

Statuses:
- **PASS:** confirmed on production by the operator.
- **FAIL:** contradicts the assumption.
- **NOT VERIFIED:** not yet run on production.
- **REVIEW** and **INFO** are script outputs that a person turns into PASS or FAIL.

## 0. Rules for whoever runs this

1. **Only a person with server access runs these checks.** Claude does not connect to production.
2. Run **outside 08:30–18:00 WIB**. Every statement is a single-row or key lookup, or a schema query.
3. **Never perform a test write**, not even into a scratch table, to "prove" a permission. Grants are read with `SHOW GRANTS`.
4. Use the **application's own connection** (`reports_mysql` inside `gfs_app`). MySQL grants are per `user@host`; a desktop client may match a different account than the portal.
5. The scripts redact password hashes and show every account as `<account>`. Database errors lose host, account and connection details. **Read the output before sharing it**, and run the leak check in the operator procedure. Never paste `.env` values, passwords or hashes into tickets or chat.
6. Do not change `.env`, Docker, the scheduler, or anything in Quinos.

### Running the scripts on the server

Follow **[operator-procedure.md](operator-procedure.md)** step by step. It covers:
- the transfer of only the two scripts, verified by SHA-256 (the feature branch is not deployed);
- the configuration check;
- the Q-10, Q-12 and Q-09 runs;
- the sanitized record and leak check;
- removal of every temporary file.

It addresses the container by name (`docker exec`, `docker cp`) and runs as `www-data`. It was **first run on the server on 2026-12-11** (Q-10, Q-12 and the first Q-09 run); the results are below.

## Q-10: production schema and SQL compatibility

**Script:** `verify/quinos-readonly-check.php`. It runs only `SELECT` and `SHOW`; any other statement makes the script stop itself. These are the statements it runs:

```sql
SELECT VERSION();
SHOW VARIABLES LIKE 'character_set_%';   SHOW VARIABLES LIKE 'collation_%';
SHOW TABLES LIKE 'tbl_items';            -- and each table below
SHOW COLUMNS FROM `tbl_items`;           -- and each table below
SHOW INDEX FROM `tbl_recipes`;           -- recipes, invoice lines, invoices, production lines
SELECT COUNT(*) FROM tbl_setting;
SELECT dineInPriceLevel, takeAwayPriceLevel, deliveryPriceLevel, tabPriceLevel, dineInServiceChargeRate,
       tax1Rate, tax2Rate, tax3Rate, compoundTax+0, taxOnServiceCharge+0, rounding, decimalCurrency+0 FROM tbl_setting;
SELECT inventoryToRecipeConversion, CAST(inventoryToRecipeConversion AS DECIMAL(30,10))
  FROM tbl_items WHERE inventoryToRecipeConversion NOT IN (0, 1) ORDER BY id LIMIT 3;
SHOW TABLE STATUS LIKE 'tbl_items';      -- and tbl_recipes, tbl_purchase_invoice_lines
```

### Expected columns (from `SHOW COLUMNS` on the local copy)

| Table | Column: type |
|---|---|
| `tbl_items` | id bigint(20) PK · code, name varchar(255) · category_id bigint(20) · active bit(1) · sales, purchased tinyint(1) · stocked bit(1) · uom, recipeUom, purchaseUom varchar(255) · inventoryToRecipeConversion, purchaseToInventoryConversion, purchasePrice float NOT NULL · averageCost float NULL · price1, price2 double · production float · inclusive bit(1) · tax1 tinyint(1) · tax2, tax3 bit(1) · serviceCharge tinyint(1) · modifier, combo bit(1) · modifier1–4_id, page_id, partner_id bigint(20) · updated datetime |
| `tbl_recipes` | id bigint(20) · quantity float NULL · item_id, recipe_item_id bigint(20) · idx int(11) |
| `tbl_categories` | id bigint(20) · code, name varchar(255) · department_id bigint(20) |
| `tbl_departments` | id bigint(20) · code, name varchar(255) |
| `tbl_pages` | id bigint(20) · name varchar(255) · forcedModifier, active bit(1) |
| `tbl_purchase_invoice_lines` | id, item_id, purchase_invoice_id bigint(20) · quantity, unitPrice float · purchaseUom varchar(255) · purchaseConversion float NULL |
| `tbl_purchase_invoices` | id bigint(20) · date datetime · partner_id bigint(20) |
| `tbl_partners` | id bigint(20) · code, name varchar(255) · supplier bit(1) |
| `tbl_productions` | id bigint(20) · date datetime · warehouse_id bigint(20) |
| `tbl_production_lines` | id, item_id, production_id, parent_id bigint(20) · quantity, unitCost float |
| `tbl_setting` | dineInPriceLevel bigint(20) · dineInServiceChargeRate, tax1Rate, tax2Rate, tax3Rate, rounding float · compoundTax, taxOnServiceCharge, decimalCurrency bit(1) |

**Required indexes** (leading column): `tbl_recipes(recipe_item_id)`, `tbl_recipes(item_id)`, `tbl_purchase_invoice_lines(item_id)`, `tbl_purchase_invoice_lines(purchase_invoice_id)`, `tbl_purchase_invoices(date)`, `tbl_production_lines(parent_id)`, `tbl_production_lines(item_id)`.

### Checks

| ID | Check | Pass rule | Local copy (2026-12-10) | **Production** |
|---|---|---|---|---|
| C-00 | The portal's own configuration is in use | environment `production`, configuration cached, database `db_gundaling`, charset `latin1`, emulated prepares on, strict off; the configured Quinos host and the APP_URL host match the expected values (compared, never printed) | REVIEW: local environment, as expected | **PASS** (2026-12-11) |
| C-01 | Server version | starts with `5.0.` (expected 5.0.21) | REVIEW: 10.5.6-MariaDB, as expected locally | **PASS**: 5.0.21-community-nt |
| C-02 | Database charset | `latin1` / `latin1_swedish_ci` | PASS | **PASS**: latin1 / latin1_swedish_ci, connection latin1 |
| C-03 | Expected tables exist | all 11 | PASS | **PASS** |
| C-04 | Expected columns exist | all | PASS | **PASS** |
| C-05 | Column types match | identical (differences → REVIEW) | PASS | **PASS** |
| C-06 | Required indexes exist | all (missing → performance risk) | PASS | **PASS** |
| C-07 | `tbl_setting` row and values | exactly 1 row; record the values | INFO: levels 2/2/2/2, service 5, tax1 10, tax on service 0, rounding 50 | INFO: identical to the local copy (levels 2/2/2/2, service 5, tax1 10, tax2 and tax3 0, compound 0, tax on service 0, rounding 50, decimals 0) |
| C-08 | `CAST(float AS DECIMAL(30,10))` works; how FLOAT arrives in PHP | values match; record the type | PASS; arrives as PHP `double` (native prepares locally) | **PASS**; arrives as PHP `double` although prepares are emulated (PHP 8.1+ converts the server text), so the value is the server's shortened text, not the raw float |
| C-09 | Table engine and collation | record only | INFO: InnoDB, **utf8_general_ci** tables inside a latin1 database | INFO: InnoDB, **latin1_swedish_ci** tables (unlike the local copy); rows ~3,425 items, ~6,130 recipe lines, ~59,278 invoice lines |

The local copy does not count as evidence for production. **Confirmed difference (C-09, 2026-12-11):** production tables are `latin1_swedish_ci`, with a latin1 connection, while the local copy has `utf8_general_ci` tables. Phase 1 search must therefore be tested against latin1 tables and must handle search terms containing characters outside latin1 ([phase-1-spec.md §4](phase-1-spec.md#4-paginated-item-search)).

## Q-12: SELECT-only rights of the production reporting account

**Same script**, section G. It runs `SELECT CURRENT_USER()` and `SHOW GRANTS FOR CURRENT_USER()`. Both are available on MySQL 5.0 and need no extra privilege.

| ID | Check | Pass rule | Local copy | **Production** |
|---|---|---|---|---|
| G-01 | Which account the portal actually uses | shown only as `<account>`; PASS needs "matches the configured reporting user: yes" (the host part is reported as wildcard or specific) | INFO: matches | INFO: **matches the configured reporting user: yes**; host part specific |
| G-02 | Its privileges | every grant line is `USAGE`, `SELECT` or `SHOW VIEW` (column-level `SELECT (…)` allowed); **FAIL** on any other privilege (INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, CREATE TEMPORARY TABLES, LOCK TABLES, EXECUTE, FILE, SUPER, PROCESS, ALL PRIVILEGES) or `WITH GRANT OPTION`; **REVIEW** for `SELECT ON *.*` (read-only but broader than needed) | PASS (local account; says nothing about production) | **PASS**: USAGE on `*.*` and SELECT on `db_gundaling`.* only |

**If G-02 fails**, do not test the privilege. The database owner creates or uses a dedicated account with only `GRANT SELECT ON db_gundaling.* TO 'account'@'docker-host'`. The `.env` change then follows the normal `deploy-update.ps1 -ConfigOnly` procedure, which is a separate, approved change, not part of this check. Recipe Studio's application-level guard (one read-only adapter plus the static scan test) applies whatever the grant says, but it is not a substitute for the grant.

**Redaction:** MySQL 5.0 prints `IDENTIFIED BY PASSWORD '*<41-character hash>'` inside `SHOW GRANTS`. The script replaces it with `'<redacted>'` and replaces every `'user'@'host'` with `<account>`. A synthetic test covered both quoting styles: `'user'@'host'` (MySQL 5.0) and `` `user`@`host` `` (MariaDB). If anything hash-like remains, delete it from the result file before sharing.

## Q-09: meaning of `production` and the basis of `averageCost`

Q-09 needs a **human hand-calculation** with someone who knows how Quinos is used. The helper script only collects the numbers.

**Units (resolved 2026-12-11).** `tbl_items.production` and production-record quantities are **not** in the same unit:
- `production` (P) is master data: the owner item's output per recipe run, in its **inventory** UOM;
- every production-record line quantity, the output line and the ingredient lines alike, is in that line item's **recipe** UOM. The output line holds planned inventory units × `inventoryToRecipeConversion`;
- production-line `unitCost` is per inventory unit on ingredient lines and per recipe unit on the output line.

So a record's output in inventory units is output qty ÷ c, and record quantities are never compared with P directly. The earlier local note that the output line's quantity is in inventory units is **disproved** (see [observation 3](#local-observations-that-the-operator-should-explain)). Every field, with its unit, conversion direction, formula, evidence and status: [quinos-integration.md §2.5](quinos-integration.md#25-field-semantics-matrix-quinos-7).

**What Q-09 compares.** H1 (today's recipe at today's ingredient costs) and `averageCost` (the cost of the last production, at that day's costs and with that day's quantities) are both per inventory unit. They are **not required to be equal**. Q-09 requires the difference to be split into its causes (Q09-3), and requires recipe-derived values to be compared only with an equivalent recipe-derived hand calculation (Q09-4, Q09-6).

**Helper:** `verify/q09-hand-costing.php` (SELECT only, bounded, by key). Run it as described in [operator-procedure.md §6–7](operator-procedure.md#6-q-09-choose-a-suitable-production-item).

| Mode | Output | Contains |
|---|---|---|
| `--candidates` | up to 15 ranked produced items | **private**: codes and names |
| `ITEM_ID` | worksheet input | **private**: names, quantities, costs |
| `ITEM_ID --summary [--threshold=10]` | ratios, flags, a one-way item reference | sanitized: no names, ids, quantities or money |

Choose the first item marked `SUITABLE`: complete batch cost, every ingredient bought (single level), and a production record, preferably within about 90 days.

The statements it runs, with `:id` the chosen item:

```sql
-- candidates: produced items where the readings of `production` disagree (bounded)
SELECT DISTINCT i.id, i.code, i.name, i.production, i.uom, i.recipeUom, i.inventoryToRecipeConversion
  FROM tbl_items i JOIN tbl_recipes r ON r.recipe_item_id = i.id
 WHERE i.stocked = 1 AND i.averageCost > 0 AND i.production > 0 AND i.production <> 1
   AND i.inventoryToRecipeConversion > 0 AND i.inventoryToRecipeConversion <> 1
 ORDER BY i.id LIMIT 200;
SELECT r.recipe_item_id, r.idx, r.item_id, r.quantity, i.code, i.name, i.uom, i.recipeUom,
       i.inventoryToRecipeConversion, i.averageCost
  FROM tbl_recipes r LEFT JOIN tbl_items i ON i.id = r.item_id
 WHERE r.recipe_item_id IN (…≤ 200 ids…) ORDER BY r.recipe_item_id, r.idx;
SELECT DISTINCT recipe_item_id FROM tbl_recipes WHERE recipe_item_id IN (…ingredient ids…);   -- single level?
SELECT pl.item_id, MAX(p.date) FROM tbl_production_lines pl JOIN tbl_productions p ON p.id = pl.production_id
 WHERE pl.parent_id IS NULL AND pl.item_id IN (…≤ 200 ids…) GROUP BY pl.item_id;
-- W2 item
SELECT id, code, name, uom, recipeUom, inventoryToRecipeConversion, production, averageCost FROM tbl_items WHERE id = :id;
-- W3 recipe lines: the recipe-lines query above with one id, plus the single-level query
-- W4 latest production product lines
SELECT p.id, p.date, pl.id, pl.quantity, pl.unitCost FROM tbl_production_lines pl
  JOIN tbl_productions p ON p.id = pl.production_id
 WHERE pl.item_id = :id AND pl.parent_id IS NULL ORDER BY p.date DESC LIMIT 3;
-- W5 ingredient lines of the latest product line
SELECT item_id, quantity, unitCost FROM tbl_production_lines WHERE parent_id = :line_id;
```

### Worksheet (fill in by hand, one item)

| # | Ingredient | Recipe qty (recipe UOM) | ÷ ingredient i2r | = inventory qty (inv UOM) | × averageCost / inv unit | = line cost |
|---|---|---|---|---|---|---|
| 1 | | | | | | |
| 2 | | | | | | |
| | | | | | **Batch cost B** | |

| Value | Number |
|---|---|
| Item `production` P (inventory units per run), item i2r c, item `averageCost` A (per inventory unit) | |
| H1 = B ÷ P (production = output in **inventory** units per run; Menu Engineering's reading) | |
| H2 = B ÷ (P ÷ c) (production = output in **recipe** units) | |
| H3 = B (production ignored) | |
| Menu Engineering, Item Engineering Excel export (average basis, items with a recipe, same session), sheet "Item Engineering": "Recipe batch cost" and "Cost / portion" (Q09-4) | |
| Latest production, all quantities in **recipe** units: output qty Q, stored product `unitCost` U (per recipe unit) | |
| K = Σ −(ingredient qty × ingredient unitCost ÷ ingredient i2r) over the ingredient lines; K ÷ Q (should equal U); U × c (should equal A) | |
| Decomposition from the summary (points of H1): yield, ingredient quantities, ingredient prices, lines added or removed, conversion or record edited, averageCost changed later, total | |
| By hand, largest recipe line (Q09-6): x = recipe qty ÷ P; y = consumed ÷ (Q ÷ c); π = today's averageCost ÷ ingredient i2r; ρ = record unitCost ÷ ingredient i2r; price part y × (ρ − π) ÷ H1 × 100; quantity part (y − k × x) × π ÷ H1 × 100 | |
| Quinos operator's description of the "production" field on the item screen | |

### Checks

| ID | Check | Pass rule | Local evidence (dry run, ratios only) | **Production** |
|---|---|---|---|---|
| Q09-1 | `production` is the output per recipe run in the item's **inventory** UOM; production-record quantities are in **recipe** units | H1 is the closest hypothesis to A; the decomposition's yield part is not near (c − 1) × 100 points (which would mean the output was entered in inventory units); the Quinos operator confirms how productions are entered | Of 82 discriminating produced items, A was within 10 % of H1 for 30 (and within 25 % for 23 more), of H3 for 3, of H2 for 0 | **Data and operator: confirmed.** H1 is the closest reading (+29.1 %; H2 −99.9 %, H3 −87.1 %). Quinos operator (2026-12-11): productions are built from the plan and cross-checked by the storekeeper against the sheets from pastry, kitchen and butchery; the output is entered in the recipe unit the screen shows. **Code:** confirmed on the inspected build; unverified for production until Q09-5. **Yield check:** pending the follow-up run |
| Q09-2 | `averageCost` of a stocked produced item is the cost per **inventory** unit of its **latest production** | "averageCost vs product unitCost × conversion" within ±0.1 %, **and** "Product unitCost recomputed with the Quinos formula vs stored" within ±0.1 % | A = U × c within 10 % for 60 of 60 latest productions; recomputed U = stored U (±0.0004 %) on 6 of 6 | **Data: A = U × c (−0.0 %), run 20261211-1546.** The recomputation runs in the follow-up (the first run's helper did not divide by the ingredient conversion; see point 8 below). **Code:** `ItemService.updateLastProductionCost` overwrites it on each production; unverified for production until Q09-5. Purchase invoices also change it ([point 2](#evidence-from-the-quinos-7-code-added-2026-12-11)); the zero result shows that none did after this production |
| Q09-3 | The difference between A and today's recipe cost H1 is explained | Record \|A ÷ H1 − 1\| **and** the decomposition. **Q-19:** within the configurable threshold (10 %) no investigation is needed. Above it, every part larger than the threshold needs a cause the Quinos operator confirms:<br>- ingredient prices: ingredient `averageCost` moved since (purchases, moving average);<br>- ingredient quantities: quantities edited on the record or actual usage entered;<br>- yield: the output differed from the plan;<br>- lines added or removed: the recipe was revised since;<br>- conversion: a conversion factor changed since, or the record was edited;<br>- averageCost changed later: a purchase invoice or a manual edit after the production.<br>A historical average cost is **not** required to equal the current theoretical recipe cost. Agreement within the threshold is **never proof** of the costing semantics | Decomposition checked on 6 local items: the parts add up exactly, and an independent recomputation agrees | **ABOVE threshold: +29.1 %.** A is the cost of the production 47 days earlier. Decomposition: pending the follow-up run |
| Q09-4 | Menu Engineering's recipe-derived cost equals the **equivalent hand calculation** | Item Engineering Excel export, average basis, Items "Items with a recipe", searched by the item's code, in the same session as the worksheet. On the sheet "Item Engineering", the item's "Recipe batch cost" equals the independently calculated B, and its "Cost / portion" (recipe ÷ yield) equals H1, each within Rp 1. The Sub-recipes sheet shows the same values as "Batch cost" and "Cost / yield unit" when another listed item uses it. Menu Engineering's rules: ingredient `averageCost` (for a complete item every ingredient has one, so no fallback), no overhead, the same as H1. **Not** compared with `averageCost` | Local, 3 items: the report's own "Recipe batch cost" and "Cost / portion" equal the independent B and H1 (difference under Rp 0.01) | pending the follow-up run |
| Q09-5 | Production runs the Quinos build whose code was read | SHA-256 of `Quinos7.jar` on the back-office machine used for productions and purchase invoices = `4F0691AF3FC9376A0FC801A505DFE9947ADF2D1F2ACC9B59A4C6F989247EFF0B`. Either answer is recorded, not failed. If different, every CODE conclusion stays **unverified for production**, and Q09-1 and Q09-2 rest on the production data and the operator alone | Development PC: `Quinos 7 2026/Quinos7.jar`, classes dated 2025-10-15 | **Hash and size match** (IT Support, 2026-12-11): `C:\Quinos 7 2020\Quinos7.jar`, SHA-256 identical, 14,194,242 bytes. **PASS once the active application path is confirmed** on every machine where productions or purchase invoices are entered ([operator-procedure.md §11.1](operator-procedure.md#111-q09-5-confirm-the-quinos-program-in-use-quinos-machine-read-only)) |
| Q09-6 | Independent calculation and checks by hand | (a) The independent check, a separate PowerShell implementation of the documented formulas reading only the raw `HC` values, agrees with the PHP worksheet on B and H1 within Rp 1, and with the summary on every decomposition part and line gap within 0.1 points. (b) The `HC ITEM` values and two recipe quantities equal the Quinos screens (display rounding aside). (c) B and H1 recalculated with a calculator agree within Rp 1. (d) The largest line's price and quantity parts recalculated with a calculator agree within 0.1 points | An independent script reproduced H1 vs A, the price part and the total on 6 local items. The documented PowerShell check (§11.5, run from the procedure text) agreed on 3 local items, also with Windows set to Indonesian number format, and flagged a deliberately altered input | pending the follow-up run |

### Evidence from the Quinos 7 code (added 2026-12-11)

Source: `Quinos7.jar` dated 2025-10-15 on the development PC (the vendor's latest build), read with `javap`. No database was touched. This shows how Quinos itself **uses** the fields. It does not prove that the server runs the same build, or that staff enter data the way the screen expects.

| Code location | What it does |
|---|---|
| `Item.getAverageUnitCost()` | Returns `averageCost` if > 0. Otherwise: purchased item → `purchasePrice ÷ purchaseToInventoryConversion × 100 ÷ (100 − waste)`; produced item → `(Σ recipe-line cost + overhead) ÷ production` (`production` = 0 treated as 1). Per **inventory** unit. |
| `Item.getRecipeCost()` | `getAverageUnitCost() ÷ inventoryToRecipeConversion` (0 treated as 1). Per **recipe** unit. |
| `Recipe.getTotalCost()` | `quantity × ingredient.getRecipeCost()`, so `tbl_recipes.quantity` is in the **ingredient's recipe UOM**. |
| `Item.buildProductionRecipes(n)` | For `n` inventory units of output, each stocked ingredient needs `n × recipe qty ÷ production` recipe units. Non-stocked ingredients (sub-recipes) are expanded down to stocked items. The divisions by `production` and by a sub-recipe's `inventoryToRecipeConversion` are **not** guarded against 0 (gives Infinity; this caused the 2026-11-28 "Data truncated for column 'averageCost'" errors). |
| `ProductionService.buildProduction` | A production built from the plan gets a product line of `plan qty × inventoryToRecipeConversion` and one line per stocked ingredient of `−(plan qty × recipe qty ÷ production)`. |
| `ProductionLine.getUom()`, `setItem()` | Every production line shows the item's **recipe UOM**. Choosing the item sets the line's `unitCost` to that item's `getAverageUnitCost()` at that moment (per inventory unit). |
| `StockService.update(Production)` | Each line moves stock by `quantity ÷ inventoryToRecipeConversion`: all line quantities, product and ingredients, are in **recipe** units. |
| `ProductionService.save` | Product `unitCost` = `Σ −(ingredient qty × ingredient unitCost ÷ ingredient i2r) ÷ product qty`, per **recipe** unit. |
| `ItemService.updateLastProductionCost` | `UPDATE tbl_items SET averageCost = product unitCost × inventoryToRecipeConversion`. It **overwrites** the value with the latest production's cost; there is no averaging. |
| `PurchaseInvoiceService.save` (posting) | Per line, **unless** the Quinos setting `fixed_cost` is present: `last_purchase` present → `averageCost = unitPrice ÷ purchaseConversion` (overwrite); otherwise, if moving average is on → stock-weighted moving average (`updateCostPriceMovingAverage`). After saving, **if moving average is off**, every line's item is recalculated from view `v_average_cost` (`updateCostPrice`), whatever `fixed_cost` or `last_purchase` say. *(Corrected 2026-12-11: an earlier reading said `fixed_cost` and "none of these" left it unchanged.)* |
| `ItemService.calculateAverageCost` (Inventory report) | Non-stocked items only: `averageCost = B ÷ P` from the current recipe, without overhead. Stocked items are skipped. |

What follows:
1. **Q09-1.** For a production built from the plan, the code gives A = U × c = B ÷ P exactly, with the ingredient costs of that day. H2 and H3 cannot come out of Quinos's own arithmetic. As the code uses it, `production` is the output in the item's **inventory** UOM per recipe run.
2. **Q09-2.** For a stocked produced item, `averageCost` is the cost per inventory unit of the **most recent** production, overwritten each time. A later purchase invoice for the same item changes it too. With this site's moving-average setting (operator, 2026-12-11), the invoice blends it into a moving average, or overwrites it if `last_purchase` is set; `fixed_cost` skips that step. These two settings have not been read, and Q-09 does not need them: an item whose "averageCost vs product unitCost × conversion" is ±0.0 % had no such change after its latest production.
3. **Q09-3.** A is a snapshot of the latest production, so A ÷ H1 − 1 measures only what changed since then: ingredient `averageCost` (price drift), the recipe, and hand edits on the production form (ingredient quantities or output). The +29.1 % is explained once the follow-up run splits it into these parts.
4. **Hand calculation.** If an ingredient's `averageCost` is 0 or NULL, Quinos uses the fallback in `getAverageUnitCost()` (purchase price with the waste uplift). The worksheet must do the same.
5. **Quinos operator's answers (2026-12-11):**
   - (a) Productions are built **from the plan**, then cross-checked by the storekeeper against the sheets from pastry, kitchen and butchery.
   - (b) The output is entered in the **recipe unit** the screen shows.
   - (c) The cost setting is **moving average**. So purchase invoices move a purchased item's `averageCost`, while productions still overwrite a produced item's value. A produced item that is also bought on an invoice gets both: avoid such an item for Q-09.
6. **Build check (Q09-5).** The jar read is `Quinos 7 2026/Quinos7.jar` on the development PC: 14,194,242 bytes, classes dated 2025-10-15, SHA-256 `4F0691AF3FC9376A0FC801A505DFE9947ADF2D1F2ACC9B59A4C6F989247EFF0B`. The other local copy, `Quinos 7 2020/Quinos7.jar`, is a different build (5,070,335 bytes). **Production (IT Support, 2026-12-11):** `C:\Quinos 7 2020\Quinos7.jar` has the same SHA-256 and size, so folder names say nothing about the build. Still to confirm: that this file is the one Quinos runs ([operator-procedure.md §11.1](operator-procedure.md#111-q09-5-confirm-the-quinos-program-in-use-quinos-machine-read-only)). Until then the code conclusions are recorded as matching the production file, not yet as proven for the running program.
7. **Data check of the code reading (local copy, 2026-12-11).** On 6 local items, the helper revalued each production record with the `ProductionService.save` formula. The results:
   - the recomputed product unit cost equals the stored one (±0.0 %) on all six;
   - `averageCost` equals the last production's cost on all six;
   - the per-line gaps add up exactly to the H1 difference.
8. **Script correction.** The first production summary (run 20261211-1546) valued record lines as quantity × unitCost, without dividing by the ingredient's conversion. That is correct only when every ingredient has the product's conversion. H1, H2, H3 and "averageCost vs product unitCost × conversion" were not affected. The helper now values lines exactly as Quinos does and counts positive ingredient lines.

### Local observations that the operator should explain

These were confirmed on the local copy only, and are recorded for discussion, not as facts about production:

1. In 48 of 60 latest productions, the **ingredient lines have negative quantities**: consumption is stored with a minus sign. *Code (2026-12-11): this is by design; `buildProduction` stores consumption negative and `save` negates it again. A **positive** ingredient line entered by hand lowers the product's cost and adds stock to the ingredient, so the other 12 should be checked.*
2. Ingredient quantities on production records follow **no single formula** against the current recipe:
   - 12 of 60 match "recipe-unit qty × output ÷ production";
   - 10 match the inventory-unit equivalent;
   - 4 match "× output" alone;
   - 34 match none within 5 %.

   Recipes may have been edited after those productions, or actual usage was entered. **Production records are therefore not a reliable oracle for `production`**, and the hand-costing above is required.
   *Code (2026-12-11): the plan formula is ingredient qty = −recipe qty × (product qty ÷ c) ÷ P, all in recipe units, and multi-level recipes are flattened to stocked ingredients, so their lines do not match the item's own recipe. Re-test with this formula before treating the 34 as unexplained.*
3. The product line's `unitCost` appears to be per **recipe** unit while its quantity is in inventory units. Production-based reports should treat this with care. This changes nothing in the existing reports. *Corrected by the code (2026-12-11): the product line's quantity is also in **recipe** units (the form shows the recipe UOM and stock posting divides by the conversion), so U and K ÷ Q are both per recipe unit, and A = U × c.*

## Sign-off

| Question | Result | Checked by | Date | Notes |
|---|---|---|---|---|
| Q-09 | **REVIEW**. Done (2026-12-11): units resolved ([field-semantics matrix](quinos-integration.md#25-field-semantics-matrix-quinos-7)); Q09-1 and Q09-2 supported by the production data and the Quinos operator, and by the code of the inspected build. `Quinos7.jar` on production has the inspected build's SHA-256 and size. Open, all in the follow-up run: Q09-5 active-path confirmation, Q09-6 independent calculation and checks by hand, Q09-3 decomposition of the +29.1 %, Q09-4 Menu Engineering against the equivalent hand calculation | IT Support, with Quinos Admin | 2026-12-11 | Follow-up run: [operator-procedure.md §11](operator-procedure.md#11-q-09-follow-up-run-only-the-q-09-script) |
| Q-10 | **PASS** | IT Support | 2026-12-11 | Run 20261211-1546, at 15:46 WIB: inside the peak window with Maintenance Mode on (deviation from rule 2; see open point 1; no impact reported) |
| Q-12 | **PASS** | IT Support | 2026-12-11 | SELECT-only account confirmed through the portal's own connection; no write attempted |

**Open points from the 2026-12-11 run** (answered by the operator on 2026-12-11). They do not change the Q-10 and Q-12 evidence:
1. **Maintenance Mode ENABLED** in `artisan about`: the operator switched it on deliberately so the run could go ahead at 15:46 WIB instead of waiting for the off-peak window; nobody was using the portal at the time. This is a portal state change and a deviation from rule 2. The operator reports the portal is back live (2026-12-11), so Maintenance Mode is off.
2. The "no" was a misreading of the question: no `.env`, Docker, scheduler, Quinos or permission change was made, apart from the Maintenance Mode in point 1.
3. Temporary files were removed from the container.
