# Costing, UOM, yield, recursion and modifiers

Quinos facts referenced here are listed with evidence in [quinos-integration.md](quinos-integration.md). Numbers in the worked examples are **synthetic**, but each uses a UOM pattern that exists in the local Quinos copy.

## 1. Cost sources

### 1.1 Source types [PROPOSED; list CONFIRMED by the brief]

| Code | Meaning | Unit it arrives in | Status it can carry |
|---|---|---|---|
| `quinos_average` | `tbl_items.averageCost` | per inventory unit | live / stored |
| `quinos_purchase` | `purchasePrice ÷ purchaseToInventoryConversion` (the master "purchase-price reference") | per inventory unit | live / stored, labelled *reference* |
| `quinos_last_invoice` | Latest invoice line in the look-back window (180 days, as in Menu Engineering), `unitPrice ÷ line.purchaseConversion` | per inventory unit | live / stored, with invoice date and supplier |
| `quinos_recipe` | Quinos recipe of a Quinos item, rolled up by the shared engine | per inventory unit | live / stored, completeness inherited |
| `supplier_quote` | Quotation for a custom ingredient | per stated package | estimated until verified |
| `manual_verified` | Cost typed in and verified by a second person with the permission | per stated unit | verified |
| `estimate` | Cost typed in without evidence | per stated unit | estimated |
| `gfs_recipe` | Calculated cost of a pinned GFS sub-recipe or conversion version | per output unit | inherits the child's status |
| `zero_cost` | Deliberately free (tap water, garnish from waste) | — | `estimated` until a second person verifies it; stored as `0` **only** with this source, a reason and (for approval) a verification |
| `missing` | No usable cost | — | unavailable. Stored as `NULL`, never `0` |

A **missing** cost and a **verified zero** cost are different states everywhere:
- in storage, `NULL` versus `0` with `zero_cost`;
- in the UI, a "Missing" chip versus "Free (verified): reason";
- in totals, a missing line makes the total partial, while a verified zero line keeps it complete.

### 1.2 Cost states [CONFIRMED by the brief; mechanics PROPOSED]

| State | Where it lives |
|---|---|
| **Current live** | Fetched through the adapter now; shown with "as of HH:MM"; never stored implicitly |
| **Stored development** | Copied into a draft's line when staff press "Use this cost" or "Refresh"; carries `retrieved_at` |
| **Estimated simulation** | `estimate` or unverified `supplier_quote`; the version total is labelled *Estimated* |
| **Verified approved** | The cost snapshot attached to an approval decision; frozen |
| **Historical frozen** | Every earlier snapshot; never edited, only superseded |

### 1.3 Resolution rules

1. Every line has a **requested source** (the policy default is `quinos_average`, which matches Menu Engineering's default basis) and a **used source**.
2. If the requested source has no positive value, the line is `missing`. **No silent substitution in any direction** (C11) between:
   - average cost;
   - purchase-price reference;
   - last invoice;
   - estimate;
   - a quote;
   - the recursive recipe cost of a produced item.

   The resolver returns exactly the requested source or nothing. The UI lists the available alternatives with their values and dates as *information*.
3. Choosing an alternative is a **fallback**:
   - it requires `recipeStudio.costOverride`;
   - it records requested source, used source, reason, staff and time;
   - the line gets the flag `fallback_used`;
   - the approval checklist lists every fallback.
4. Manual entry of a cost on a Quinos item is an **override**, with the same permission, the same audit and the flag `manual_override`.
5. A produced Quinos item, one with both `averageCost` and its own recipe, offers two **separate** sources, `quinos_average` and `quinos_recipe`. Staff choose one per line. Neither replaces the other automatically (finding A2).

### 1.4 Two calculation modes, one engine

| | **Legacy mode** | **Strict mode** |
|---|---|---|
| Used by | Menu Engineering (`ItemEngineeringReport`), Menu Cost Alerts, and Recipe Studio's "current Quinos cost" comparison column | Every Recipe Studio draft, snapshot, approval and document |
| Arithmetic | PHP float, **unchanged** | BCMath, fixed scales (§4) |
| Source order | Existing automatic order (average → purchase → recipe; `last` basis as today) | Explicit per line; no fallback without §1.3 rule 3 |
| Units | Quinos factors as stored; unknown UOM handling unchanged | Validated (§2); contradictions and unknown units are issues |
| Output label | "Menu Engineering (current)" | "Recipe Studio (strict)" with status |

**Shared between the modes:**
- graph building, iterative SCC cycle detection, and the depth and line limits;
- the issue taxonomy and readable explanations;
- completeness propagation;
- per-run memoisation.

**Not shared:** arithmetic and source policy, which are injected.

**Extraction order:**
1. **Characterisation tests first.** A golden-master test records the *full* `ItemEngineeringReport` output (every row, cost, source, flag and issue) for the existing fixtures, for every basis and price level. The tests must pass on the unmodified code before any extraction starts.
2. Extract the shared parts.
3. The same golden-master tests must pass again, with byte-identical output.

A difference between the two modes for the same recipe is expected wherever a fallback, a float rounding or a unit issue exists. The comparison view shows both values and the reason; it never "corrects" either one.

## 2. Units of measure

### 2.1 Model [PROPOSED]

- **Controlled unit list** (`rs_units`):

  | Dimension | Base unit | Units |
  |---|---|---|
  | `mass` | g | mg = 0.001, g = 1, kg = 1000 |
  | `volume` | ml | ml = 1, cl = 10, L = 1000 |
  | `count` | — | pcs, portion, serving |
  | `package` | — | pack, bottle, carton, box, sack… |
  | `production` | — | batch, tray, loyang… |

  Count, package and production units have **no universal factor**. Their factor always comes from the ingredient.
- **Alias map** (`rs_uom_aliases`): each raw source string, trimmed and case-folded, maps to one unit code. For example `gram`, `gr`, `g` → g; `kg` → kg; `liter`, `ltr`, `l` → L; `ml` → ml; `pcs`, `piece`, `biji`, `buah` → pcs. An administrator maintains the map. An unmapped string stays an **opaque item-specific unit**; that is allowed, see the next point.
- **The item's own factors win.** For a Quinos item, `purchaseToInventoryConversion` and `inventoryToRecipeConversion` define how *its* units relate, even when they are opaque (`Whole → Slice 8`, `Papan → Butir 30`). The alias map is only used to:
  - check plausibility (`Kg → Gram` should be 1000; anything else is flagged `unit_mismatch` for review, not silently corrected);
  - let a line be entered in another unit of the same dimension (0.2 kg instead of 200 g);
  - compute yield % across ingredients.
- **Density** (g per ml) is per ingredient, entered with evidence and verified by a second person. Without it, mass and volume are never mixed. g and ml are **not** interchangeable.
- **Direction is written once, one way:** a factor row means `1 from_unit = factor × to_unit`. Quinos `purchaseToInventoryConversion` is `1 purchaseUom = f × uom`; `inventoryToRecipeConversion` is `1 uom = f × recipeUom`. The original floats and strings are stored next to the normalised values.
- **Rejected:** missing, zero or negative factors; a mass or volume pair whose factor contradicts the unit list; a line unit that cannot reach the cost unit.

### 2.3 Strict-mode unit validation rules

| # | Situation | Result |
|---|---|---|
| U1 | Both units map to known units of the **same dimension** (for example `Kg → Gram`) and the stated factor equals the unit-list ratio exactly (1000) | Valid |
| U2 | Same situation, but the factor **contradicts** the unit list (for example `Kg → Gram 100`) | `unit_contradiction`: the line is unusable in strict mode. Legacy mode is unaffected |
| U3 | Known units of **different dimensions** (`Kg → Liter`) | Valid only through a verified density row for that ingredient (verified with `recipeStudio.verifyMeasurement`, D-25); otherwise `unit_contradiction` |
| U4 | One or both units are **opaque** (unmapped, for example `Whole`, `Papan`, `Loyang`) | Valid **only** with explicit evidence of a positive factor: a Quinos item-master factor (source, item id, column and `retrieved_at` recorded) or a verified `rs_unit_factors` row. A factor that is not verified makes the line *estimated* |
| U5 | The line unit equals the ingredient unit (same raw string after trimming and case folding) | Identity, factor 1 by definition. This is the only implicit 1:1 |
| U6 | A unit with **no path** to the cost unit, or a **blank** UOM (708 items in the local copy have blank UOMs) | `no_conversion` / `unit_missing`. **Never treated as 1:1** (unlike `UomConversionService`) |
| U7 | A Quinos factor of 1 between two *different* raw strings (for example `Bks → Pack 1`) | Allowed under U4 because it is explicit evidence, but shown with an "explicit 1:1 from Quinos" note |

### 2.2 The five conversions, kept separate

| # | Concept | Defined on | Changes |
|---|---|---|---|
| 1 | Purchase → inventory | Ingredient (Quinos item master, invoice line, or custom ingredient package) | units only |
| 2 | Inventory → recipe | Ingredient | units only |
| 3 | **Preparation yield** (trim, peel, bone) | The *recipe line*, as an edible-portion %, or a separate ingredient-conversion recipe | quantity of purchased product needed |
| 4 | **Production yield** | The *recipe version*: output quantity and unit of one batch | cost per output unit |
| 5 | Portion | The *recipe version*: portion quantity in the output unit | cost per portion |

**No double counting:**
- a line whose ingredient is a GFS *ingredient-conversion* recipe (whose output already reflects the trim) must have a preparation yield of 100 %;
- cooking loss belongs to production yield (4), never to the line (3).

The validator enforces both.

## 3. Worked conversion examples

### Example 1: purchase → inventory → recipe (pattern `Bks → Kg 0.5`, `Kg → Gram 1000`)

Butter is bought in packs (`Bks`) of 0.5 kg, stocked in `Kg` and used in `Gram`. An invoice line reads: 4 Bks at Rp 42,000 per Bks, `purchaseConversion` 0.5.

| Step | Calculation | Result |
|---|---|---|
| Inventory quantity received | 4 × 0.5 | 2 Kg |
| Cost per inventory unit | 42,000 ÷ 0.5 | Rp 84,000 per Kg |
| A recipe line asks for 125 Gram | 125 ÷ 1000 | 0.125 Kg |
| Line cost | 0.125 × 84,000 | **Rp 10,500** |

The wrong direction (125 × 1000 × 84,000, or 42,000 × 0.5) is off by a factor of a million or four. Phase 1 tests pin this example.

### Example 2: preparation yield on a line

Shallots at Rp 30,000 per Kg (`Kg → Gram 1000`). The dish needs **90 g peeled**, and peeling keeps 90 % (an edible-portion yield the chef enters; Quinos holds no such value).

| Step | Calculation | Result |
|---|---|---|
| As-purchased quantity | 90 ÷ 0.90 | 100 g |
| In inventory units | 100 ÷ 1000 | 0.1 Kg |
| Line cost | 0.1 × 30,000 | **Rp 3,000** (Rp 2,700 if the loss were ignored) |

### Example 3: bulk production with an explicit output

A dough batch (inventory `Kg`, recipe `Gram`, factor 1000):

| Line | Quantity | Unit cost | Cost |
|---|---|---|---|
| Flour | 1,000 g → 1 Kg | 12,000 / Kg | 12,000 |
| Butter | 250 g → 0.25 Kg | 84,000 / Kg | 21,000 |
| Water | 600 ml | `zero_cost` (reason: tap water) | 0 |
| **Batch cost** | | | **33,000** |

- Measured output: **1.7 Kg** (Quinos `production` = 1.7 for an imported item).
- Output unit cost: 33,000 ÷ 1.7 = Rp 19,411.7647 per Kg, stored at full precision.
- A pizza base uses 200 g: 0.2 × 19,411.7647 = Rp 3,882.3529, **displayed as Rp 3,882**.
- Yield % with the basis "all weighed inputs": 1.7 ÷ 1.85 × 100 = 91.89 %. The basis can be counted here only because the water is in ml and 1 ml of water = 1 g by a *verified density*. Without that density, the yield % shows "n/a: mixed units", while the cost is still exact.

### Example 4: portion conversion through recipe units (pattern `Whole → Slice 8`)

- A cake recipe produces 1 Whole for Rp 160,000.
- A dessert uses 1 Slice: 1 ÷ 8 = 0.125 Whole, so the cost is 0.125 × 160,000 = **Rp 20,000**.

### Example 5: portions from a bulk batch

- A soup batch costs Rp 150,000 for 5 L of output; the portion is 300 ml.
- Output unit cost: Rp 30,000 per L. Portion cost: 0.3 × 30,000 = **Rp 9,000**.
- Full portions: floor(5,000 ÷ 300) = 16. Remainder: 200 ml (value Rp 6,000), shown as "remaining production" and **not** loaded onto the 16 portions.

### Example 6: production that gains weight

- 1 kg rice and 1.5 L water give 2.4 kg cooked rice.
- Yield against rice only is 240 %; against all inputs (with density) 96 %.
- Both are legitimate. The version stores which basis it uses, and there is **no universal maximum yield**.
- Each category may have *warning* bands (for example, flag over 150 % against the principal ingredient) that ask for a confirmation and never block.

## 4. Decimal arithmetic, precision and range

[PROPOSED, D-07, revised in 0.1] Strict mode only. Legacy mode keeps its float arithmetic untouched (§1.4).

### 4.1 Field-specific precision

| Field family | Type | Largest value | Smallest non-zero | Examples |
|---|---|---|---|---|
| Quantities (line, output, portion, measured output) | `DECIMAL(18,6)` | 999,999,999,999.999999 | 0.000001 | 125 g, 1.7 Kg |
| Conversion factors, density | `DECIMAL(18,8)` | 9,999,999,999.99999999 | 0.00000001 | 1000, 0.5, 397 |
| Unit costs (per inventory, recipe or package unit) | `DECIMAL(20,8)` | 999,999,999,999.99999999 | 0.00000001 | Rp 84,000 / Kg, Rp 12.5 / g |
| Ingredient amounts (quotes) | `DECIMAL(20,8)` | as above | as above | Rp 42,000 per pack |
| Line, batch, portion, priced costs; contribution | `DECIMAL(18,4)` | 99,999,999,999,999.9999 | 0.0001 | Rp 10,500.0000 |
| Selling prices | `DECIMAL(16,2)` | 99,999,999,999,999.99 | 0.01 | Rp 50,000.00 |
| Percentages (food cost, yield, edible yield, target) | `DECIMAL(9,4)` | 99,999.9999 | 0.0001 | 33.0000 %, 240.0000 % |

### 4.2 Arithmetic

- BCMath string functions (`bcadd`, `bcsub`, `bcmul`, `bcdiv`, `bccomp`). The extension is installed in `docker/php/Dockerfile` and present locally.
- Intermediate scale is **20**. BCMath truncates, so values are rounded half away from zero with a small helper only when they are *stored* or *displayed*.
- Plain `bc*` functions are used, not `bcround()` or the `BcMath\Number` class from PHP 8.4, because `composer.json` still allows PHP 8.2. No package is needed.
- Divisors are validated to be greater than 0 before division (factors, output, price). A zero divisor is an issue (`invalid_yield`, `no_conversion`, `no_price`), never an exception at runtime.

### 4.3 Range and precision checks, run before anything is stored

| Check | Rule | Issue | Effect |
|---|---|---|---|
| Overflow | The rounded value exceeds the column's largest value | `out_of_range` | Never truncated or clamped; the snapshot status is `unavailable` and the version cannot be submitted |
| Underflow | A non-zero value rounds to 0 at the column scale | `underflow` | The line cannot be `verified`; the UI suggests a larger unit (per kg instead of per mg) |
| Precision loss | Rounding to the column scale changes the value by more than 1 part in 10⁶ (relative) | `precision_loss` | As underflow |
| Sum consistency | \|Σ stored line costs − stored batch cost\| ≤ lines × 0.00005 | `integrity_error` | The snapshot is refused; this indicates a defect |

### 4.4 Original source values as evidence

Quinos `FLOAT` columns are single precision. How they reach PHP depends on the PDO mode:
- **Production** uses emulated prepares (`DB_REPORTS_EMULATE_PREPARES=true`). The server sends text, possibly already shortened by MySQL 5.0, and PHP 8.1+ converts it to a PHP float. **Confirmed on production 2026-12-11 (C-08): FLOAT arrives as `double`.** The value is the parsed server text (for example `0.1`), not the raw single-precision value.
- **Local development** uses native prepares, so values arrive as PHP floats such as `0.100000001490116`.

To make strict mode identical in both:
1. The adapter's strict queries read each needed `FLOAT` column twice: as itself, and as `CAST(col AS DECIMAL(30,10))`. That cast is MySQL 5.0.8+ syntax, so it is available on 5.0.21; Q-10 check C-08 confirms it on production.
2. The **cast value** is normalised to the *shortest decimal string that round-trips to the same single-precision float* (try 6 to 9 significant digits). For example, the stored float of `0.1` gives `"0.1"`, and `12345678` stays `"12345678"`. `DOUBLE` columns (`price1`…`price6`) use the double-precision equivalent (15 to 17 digits).
3. The evidence JSON keeps the raw value as received, the cast value and the normalised value, plus `source`, the item id, the column and `retrieved_at`.

### 4.5 Rounding for display

Rounding happens only at presentation and at the persisted scale above, half away from zero:
  - Rupiah totals are shown with 0 decimals, because `decimalCurrency = 0`;
  - unit costs below Rp 100 show up to 4 decimals;
  - percentages show 2.

  Nothing is rounded between lines. Totals are sums of unrounded line values.
- **Bill rounding** (`tbl_setting.rounding = 50`) applies to Quinos bills. It is mentioned on documents but never applied to item cost or price calculations.

## 5. Formulas

| Quantity | Formula |
|---|---|
| Line inventory quantity | `line_qty_in_recipe_unit ÷ inventoryToRecipe` (or through the unit list for compatible units) ÷ `edible_yield` |
| **Ingredient line cost** | inventory quantity × cost per inventory unit |
| **Total batch cost** | Σ line costs of the version (modifier lines excluded) |
| **Yield %** | usable output ÷ comparable input × 100, with the basis stated |
| **Output unit cost** | batch cost ÷ usable production output |
| **Portion cost** | output unit cost × portion quantity |
| **Food cost %** | portion cost ÷ net selling price × 100 |
| **Gross contribution** | net selling price − portion cost |
| **Gross contribution %** | gross contribution ÷ net selling price × 100 |
| **Suggested selling price (net)** | portion cost ÷ target food-cost ratio, then rounded *up* to the configured price step (proposed Rp 500; [Q-06](roadmap-and-decisions.md#open-questions)) |

"Gross contribution" is never labelled profit. It excludes labour, overheads, tax and service.

### 5.1 Selling-price basis

- **Net selling price** is the Quinos price at the chosen level, Price 2 by default, with an explicitly marked Price 1 fallback (`priceOf()`). Stored prices exclude tax and service (`inclusive = 0` for every item), so the stored price *is* the net price.
- The **guest price** shown in the simulator is built from `tbl_setting` as read through the adapter:

```
service = net × serviceChargeRate(order type)                              (item.serviceCharge = 1)
tax1    = (net + (taxOnServiceCharge ? service : 0)) × tax1Rate            (item.tax1 = 1)
          tax2 and tax3 the same; compounded only if compoundTax = 1
guest   = net + service + tax1 + tax2 + tax3
```

- For a new recipe with no Quinos item, the simulator uses the dine-in rates and the flags the recipe declares.
- If the item is ever `inclusive = 1`, the net price is backed out of the stored price instead. No such item exists today, and that path is [UNRESOLVED] until one does.

### Example 7: price simulation (local-copy settings: service 5 %, tax1 10 %, tax not on service)

| | Value |
|---|---|
| Price 2 (net) | Rp 50,000 |
| Portion cost | Rp 16,500 |
| Food cost % | 16,500 ÷ 50,000 = **33.00 %** |
| Gross contribution | Rp 33,500 (67.00 %) |
| Service 5 % | Rp 2,500 |
| Tax1 10 % on net | Rp 5,000 (Rp 5,250 if `taxOnServiceCharge` were 1) |
| Guest price | **Rp 57,500** |
| Suggested net price at 30 % target | 16,500 ÷ 0.30 = Rp 55,000 |

### Example 8: Price 1 fallback

Price 2 is 0 and Price 1 is Rp 45,000. The simulator uses Rp 45,000 and shows "Price 1 (fallback: no Price 2)", the same label as `MenuCostAlertService::priceSourceLabel()`. The fallback is listed on the approval checklist.

## 6. Recursion and integrity

| Rule | How |
|---|---|
| Cycles, direct or indirect | Checked when a line is saved and again at submit: SCC over the graph of **recipe identities**, not just versions. A recipe may not appear among its own descendants even through older versions |
| Depth and size | `menu_cost.recipe_max_depth` (12) and `menu_cost.recipe_max_lines` (250,000), shared with Menu Engineering; overridable later by `recipe_studio.*` keys if needed |
| Pinning | A line referencing a GFS recipe stores the exact `recipe_version_id`. Drafts may reference another draft only within the same project; everything else must be submitted or approved |
| Completeness | Ported unchanged: any incomplete child makes **every** ancestor incomplete, through any number of levels. New: any *estimated* child (estimate, unverified quote, unverified factor or zero cost, unverified multi-output allocation) makes every ancestor *estimated*. The reason travels with the path ("estimated because Sauce v2 → Coconut milk quote is unverified") |
| Status of a version total | Ordered worst first: `unavailable` (no line priced, or a range or integrity error) › `partial` (some lines missing; the total is `NULL` and only `priced_cost` is shown, as "at least Rp X") › `estimated` › `verified` (every line verified, every factor verified, every fallback and override acknowledged). The worst status found anywhere in the tree wins. Incomplete or estimated totals are never labelled or stored as verified |
| Memoisation | Per calculation run, keyed by `recipe_version_id` or `quinos_item_id + retrieved_at`. Never shared across requests |
| Explanations | Every issue keeps the existing readable format: type, item, code, and the path from the root |

**Imported Quinos trees without duplication:**
- An imported recipe copies only its **own** lines into a GFS draft.
- A Quinos sub-recipe ingredient stays a *Quinos item reference* with source `quinos_recipe`. Its rolled-up child tree is stored once per `(quinos_item_id, content hash)` in `rs_source_recipe_snapshots` and referenced from every cost snapshot line that uses it.
- Staff who want to change that sub-recipe choose "Adopt into Recipe Studio", which creates a GFS sub-recipe from it and repoints the line, explicitly.

## 7. Bulk production and co-products

- A version declares:
  - the output quantity and unit;
  - an optional yield basis (`all_weighed_inputs`, `principal_ingredient`, `none`);
  - the measured output, with the date and the staff member who measured it, when it was test-cooked. It is verified by a holder of `recipeStudio.verifyMeasurement` other than the person who measured it (D-25).
- Scaling multiplies line quantities by `target_output ÷ output`; costs are recomputed, never scaled after rounding.
- **Co-products and by-products** (for example stock and picked meat from one batch of bones) [PROPOSED, Phase 3, table `rs_version_outputs`]:
  - A version may declare several outputs, each with a quantity, a unit and an **allocation basis**: relative sales value, weight, or fixed %.
  - Batch cost is split by that basis; the allocated shares must sum to exactly 100 % (BCMath, checked).
  - **Simulation is allowed** with an unverified allocation. Every figure is labelled "Provisional allocation", and the version status is at best `estimated`.
  - **Approval is blocked** until a person with `recipeStudio.verifyCost` (not the author) marks the allocation `verified` for that version. Submit is permitted, so the review can discuss it, but the final approval stage refuses while any allocation is unverified.
  - Before Phase 3, a multi-output process cannot be approved at all. A single-output model with by-products ignored is shown with the warning `multi_output_unallocated`. It is never split silently.

## 8. Modifiers [PROPOSED]

- A **modifier group** belongs to a main recipe version. It has:
  - `min_select` and `max_select`; `forced` corresponds to Quinos `tbl_pages.forcedModifier`;
  - options.
- Each **option** has:
  - one or more operations (`add`, `remove`, `replace`) and an optional `scale` factor (§8.1);
  - an additional **net price** (nullable: unknown is not zero) and `is_default`;
  - compatibility rules: `excludes` other options, `requires` other options.
- **Costs:**
  - **Base recipe cost** has no optional modifiers.
  - **Incremental cost** of an option:
    - `add`: cost of its lines;
    - `remove`: − cost of the removed base lines;
    - `replace`: cost of the new lines − cost of the replaced lines;
    - `scale`: base cost × (factor − 1).
  - **Selected variation cost** = base + Σ incremental costs of one valid selection.
  - **Final configured item cost** is shown for the default selection and as the min–max range over valid selections. For forced groups, the base alone is never shown as the sellable cost.
- Optional modifiers are **never** included in the base recipe cost. Structurally, option operations live in `rs_modifier_option_lines`, a separate table from the base lines, so the base total cannot include them by accident.

### 8.1 Operations, order of application and conflicts (revised in 0.1)

An option is a list of operations:
- **add** (ingredient, qty);
- **remove** (target base line, qty or all);
- **replace** (target base line → ingredient, qty);
- an optional **scale** factor on the option.

They are applied to a *copy* of the base lines in a fixed order:
1. `remove` and `replace` on base lines;
2. `scale` on the resulting base lines only, never on other options' added lines;
3. `add`.

| Conflict in one selection | Rule |
|---|---|
| Two operations from different options target the **same base line** with remove or replace | **Invalid selection**, refused. The group rules must make such options mutually exclusive |
| Remove of more than the target line's quantity | Invalid (quantity would be negative) |
| More than one `scale` in a selection | Invalid. Size variations belong to one forced group with `max_select = 1` |
| `scale` together with a remove or replace of the same line | The line is removed or replaced first, and the scale applies to what remains |
| An option targets a line of **another version** | Refused when saved (app check; the database cannot express it) |
| `requires` or `excludes` violated; group min or max violated | Invalid selection |
| An `add` of an ingredient already in the base (extra cheese) | Allowed, since it is intended, and shown as "+40 g on top of base 60 g" |
| A **forced** option adds an ingredient that is also a base line (for example a sauce choice while the base already contains sauce) | Warning `possible_double_count`; requires acknowledgement before submit |
| An option uses a GFS recipe whose tree contains this main recipe | Cycle (§6), refused |

**No double counting:**
- a removed or replaced base line's cost is subtracted exactly once;
- each option is costed once per selection, even if two groups offer the same item;
- modifier lines never enter `batch_cost`.

The configured-item cost is: base, plus Σ the increments of the operations of the selected options, after validation.

- **Import:**
  - Quinos options are items on the modifier page. Their own recipe or average cost gives the incremental `add` cost, and their price at the chosen level gives the add-on price.
  - Remove and replace semantics do not exist in Quinos; they are GFS-only.
  - Sales-mix weighting (child sales lines via `parent_id`) is a later, cached, off-peak calculation.
- **Combo items** (46 in the local copy) are out of scope until [Q-08](roadmap-and-decisions.md#open-questions) is answered.
