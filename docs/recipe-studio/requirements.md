# Requirements

Labels: **[CONFIRMED]** = stated by the business in the Phase 0 brief, or already true in the code. **[PROPOSED]** = design interpretation. **[UNRESOLVED]** = needs a business decision. See also [roadmap-and-decisions.md](roadmap-and-decisions.md#open-questions).

## 1. Business goals [CONFIRMED]

Recipe Studio must eventually support:

1. viewing current Quinos recipes;
2. importing them into editable simulation drafts;
3. new recipes;
4. revisions of existing recipes;
5. bulk production recipes;
6. ingredient conversion definitions;
7. reusable sub-recipes;
8. modifier and add-on recipes;
9. Quinos inventory items as ingredients;
10. custom simulation-only ingredients;
11. ingredient, batch and portion costs;
12. selling-price and profitability simulation;
13. current versus proposed comparison;
14. multi-level approval;
15. controlled printable documents;
16. physical and digital approval records;
17. tracking approved changes for *manual* entry into Quinos;
18. complete revision and audit history.

## 2. Hard constraints [CONFIRMED]

| # | Constraint |
|---|---|
| C1 | Quinos is strictly read-only: no INSERT/UPDATE/DELETE/DDL, no tables, migrations or foreign keys there |
| C2 | All Recipe Studio data lives in the GFS application database |
| C3 | Quinos queries must run on production MySQL 5.0.21 (latin1) |
| C4 | No required cross-database foreign key |
| C5 | Existing reports, Menu Engineering, alerts, exports and permissions keep their behaviour |
| C6 | The feature flag never grants authorisation; every route enforces staff permissions |
| C7 | No new heavyweight infrastructure (16 GB Windows host shared with Zabbix) |
| C8 | Proposals never replace the current Menu Engineering cost |
| C9 | No automatic acknowledgement, resolution or dismissal of Menu Cost Alerts |
| C10 | Scanned or on-screen approvals are not presented as cryptographic signatures |
| C11 | No silent fallback from average cost to purchase price; every fallback or override is explicit, permission-controlled and audited |

## 3. Functional requirements

### 3.1 Recipes

| ID | Requirement | Label |
|---|---|---|
| R1 | One shared recipe/version model for five types: main, sub-recipe, bulk production, ingredient conversion, modifier | PROPOSED (brief preferred it) |
| R2 | "Revision" is a *project* operation on an existing recipe, not a recipe type | PROPOSED, see [D-04](roadmap-and-decisions.md#decision-log) |
| R3 | A recipe can exist without a Quinos item (new dish) | CONFIRMED |
| R4 | A recipe has a unique GFS reference (for example `RS-2027-0042`), independent of the Quinos code | PROPOSED |
| R5 | Recipe attributes: name, optional item code, optional Quinos item, type, department and category, owner, reason, description, preparation, cooking, plating and storage instructions, equipment, durations, allergens, images and documents, batch yield, output UOM, portion size, portions, proposed price, target food cost | CONFIRMED (list); storage shape PROPOSED |
| R6 | Allergen information is free text plus an optional fixed checklist | UNRESOLVED: which allergen list (Q-07) |
| R7 | A parent references an *exact* sub-recipe version | CONFIRMED |
| R8 | Adopting a newer sub-recipe version means a new parent version, which needs approval when material | PROPOSED |

### 3.2 Ingredients and costs

| ID | Requirement | Label |
|---|---|---|
| I1 | Three ingredient sources: Quinos item, custom simulation ingredient, GFS sub-recipe version | CONFIRMED |
| I2 | Imported Quinos data keeps source system, item id, code, name, category, department, original UOM strings, original conversions, cost source, amount and retrieval time | CONFIRMED |
| I3 | Custom ingredients are labelled simulation-only and are never synced to Quinos | CONFIRMED |
| I4 | A version with unmapped custom ingredients can be approved as a *concept*, but its implementation request is blocked until each one is mapped to a real Quinos item | PROPOSED; Q-03 |
| I5 | Cost sources: Quinos average, Quinos purchase-price reference, Quinos last invoice, supplier quotation, verified manual, estimate, calculated sub-recipe, calculated conversion, missing | CONFIRMED list; "last invoice" added from the existing report |
| I6 | Every cost keeps original amount, original UOM, normalised unit cost, date, currency, source reference, verification status, verifier and time, and conversion evidence | CONFIRMED |
| I7 | Five cost states: live, stored development, estimated, verified approved, historical frozen | CONFIRMED |

### 3.3 Costing and pricing

| ID | Requirement | Label |
|---|---|---|
| P1 | Formulas as in [costing-and-uom.md §5](costing-and-uom.md#5-formulas) | CONFIRMED |
| P2 | Default selling price: Price 2, with an explicitly marked Price 1 fallback (existing rule) | CONFIRMED: code; `tbl_setting` sets level 2 for all order types (CONFIRMED-LOCAL) |
| P3 | Cost % is measured against the *net* selling price (before service and tax) | PROPOSED; matches how Quinos stores prices (`inclusive` = 0 for every item, CONFIRMED-LOCAL) |
| P4 | Guest price display adds service and tax using Quinos `tbl_setting` | PROPOSED |
| P5 | Contribution is called "gross contribution", never "profit" | CONFIRMED |
| P6 | Persisted money and quantities use fixed decimals; arithmetic in BCMath; rounding only for display | PROPOSED, [D-07](roadmap-and-decisions.md#decision-log) |
| P7 | Estimates are allowed in simulations but a version is "verified" only when every line is verified | CONFIRMED |

### 3.4 Workflow, approval, documents

| ID | Requirement | Label |
|---|---|---|
| W1 | Submitted versions are immutable; approved versions are never overwritten | CONFIRMED |
| W2 | Project, version, approval and implementation statuses are tracked separately | PROPOSED, [D-05](roadmap-and-decisions.md#decision-log) |
| W3 | No self-approval; server-side checks; transactional transitions; duplicate-click protection | CONFIRMED |
| W4 | A submission keeps the workflow definition it was submitted under | CONFIRMED |
| W5 | Approval stages and who signs each one | UNRESOLVED (Q-01, Q-02) |
| W6 | Uploading a signed sheet does not approve anything until a reviewer validates it against the exact version | CONFIRMED |
| W7 | Ten document types, each with operational (no cost) and financial variants where relevant | CONFIRMED |
| W8 | Attachments are private, type- and size-checked, and downloadable only after a permission check | CONFIRMED |
| W9 | Implementation is recorded manually; verification compares a read-back of Quinos with the approved version | PROPOSED |

### 3.5 Non-functional

| ID | Requirement | Label |
|---|---|---|
| N1 | Item search paginated, debounced and bounded; no bulk preload of Quinos | CONFIRMED |
| N2 | Works with Quinos offline: drafts and snapshots readable, freshness shown, no invented values | CONFIRMED |
| N3 | Concurrent edits never silently overwrite each other | CONFIRMED |
| N4 | Brand theme, dark mode, reduced glass, responsive, accessible; no GSAP | CONFIRMED |
| N5 | Replaceable POS source adapter | CONFIRMED (goal); interface PROPOSED |
