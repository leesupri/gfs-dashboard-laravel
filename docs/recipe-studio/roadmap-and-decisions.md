# Roadmap, decision log and open questions

## Roadmap

The phase order is preserved from the brief. Details are adjusted to the audit.

| Phase | Scope | Entry condition | Main outputs |
|---|---|---|---|
| **0 — Architecture and technical foundation** | This document set; disabled flag; foundation tests | — | **Accepted; not committed** |
| **0.1 — Architecture review and Phase 1 readiness** | Corrected database staging; costing integrity rules (strict and legacy modes, precision, units, multi-output, modifier conflicts); production verification checklist and read-only scripts; Phase 1 specification | Phase 0 reviewed | **Accepted; not committed.** Operator procedure run on 2026-12-11: **Q-10 PASS, Q-12 PASS, Q-09 REVIEW** (follow-up run needed) |
| **1 — Ingredient library, cost sources and UOM** | `SourceAdapter` + `QuinosSourceAdapter`; item search; custom ingredients and quotes; units, aliases, factors and density; cost-source resolver; Menu Engineering golden-master characterisation, then extraction of the leaf cost primitives only; first migration (§7 of [database-design.md](database-design.md#7-migration-sequence)) | Q-09, Q-10, Q-12 **PASS** ([production-verification.md](production-verification.md)); Phase 0.1 accepted (done); development tester scope confirmed (Q-02, [phase-1-spec.md §8.1](phase-1-spec.md#81-development-test-accounts-q-02)) | Ingredients page, **development only**: the flag stays false in production; a production pilot only after local acceptance (D-22) |
| **2 — Recipes** | Main, sub-recipe, bulk production (single output), conversion, modifier; Quinos import; extraction of graph and SCC logic (golden master stays identical); versions with optimistic locking; recursion integrity; library and workspace UI | Phase 1 accepted | Workspace without approval |
| **3 — Cost simulation** | Snapshots, multi-output allocation (approval blocked until verified), price simulator (tax and service from `tbl_setting`), suggested price, substitution and impact comparison | Q-06 answered | Costing sheet (print and Excel) |
| **4 — Lifecycle and approval** | State machines, policies, stage assignments, digital decisions, notifications through the existing mail patterns | Q-01, Q-02, Q-04 answered | Approval center |
| **5 — Documents** | Ten documents, document register, QR verify page, private attachments, physical approvals; PDF decision (D-09) | Upload limits raised (deploy); Q-13 answered | Printable controlled documents |
| **6 — Integration** | Menu Engineering actions, optional alert link, implementation tracker with read-back verification | — | Revision from alert; verified implementation |
| **7 — Validation and release** | End-to-end tests, migration review on MySQL 8.0, adapter check against production-compatible Quinos, staff acceptance, release notes, production enablement for named staff | All open questions closed or accepted | v1.1.0 release |

Phase 1 has **not** been started. It may start only after Q-09, Q-10 and Q-12 are recorded as PASS **and** the development tester scope is confirmed (done: approved 2026-12-11). The Phase 1 implementation prompt is prepared from [phase-1-spec.md](phase-1-spec.md) only then.

## Decision log

| ID | Decision | Status | Why | Alternatives rejected |
|---|---|---|---|---|
| D-01 | Phase 0 adds only a flag, docs and tests: no models, tables, routes or services | Accepted (Phase 0) | Brief forbids speculative code; nothing yet needs it | Empty contracts or enums: no present use, and would fix names prematurely |
| D-02 | Quinos access through one read-only adapter with provenance on every value | Proposed | Isolation, auditability, future POS | Direct queries in controllers (today's report style) |
| D-03 | One costing engine: extract shared pure logic from `ItemEngineeringReport`, guarded by characterisation tests | Proposed | Brief forbids a second incompatible engine; Menu Engineering numbers must not change | Copy and modify (two engines drift); call `ItemEngineeringReport` as is (float, silent fallback, Quinos-only input) |
| D-04 | Revision is a project kind; recipe types are main, sub_recipe, bulk_production, ingredient_conversion, modifier | Proposed | A revision has the same content as any recipe; its difference is its origin and baseline | A sixth "revision" type (would duplicate every rule) |
| D-05 | Separate project, version, approval and implementation statuses | Proposed | Avoids impossible combined states; each has its own actor | One 14-value lifecycle field |
| D-06 | Recipe identity (`rs_recipes`) separate from versions; lines pin exact child versions | Proposed | Stable references, frozen evidence | Single versions table with a self-reference to "latest" |
| D-07 | BCMath with fixed-scale DECIMAL storage; rounding only at presentation | Proposed | Brief requires no binary float for persisted money; `bcmath` installed | Float (current reports); integer minor units (unit costs need sub-Rupiah precision); `brick/math` (new dependency) |
| D-08 | Table prefix `rs_` | Proposed | Groups the module; short index names; no confusion with Quinos `tbl_recipes` | `recipe_*` (brief's suggestion, ambiguous with "recipe" columns) |
| D-09 | Print views and Excel first; PDF library decided in Phase 5 | Proposed | Brief forbids installing PDF now; browser print covers the need; host is memory-constrained | Installing dompdf or Chromium in Phase 0 |
| D-10 | Cost % is against the **net** price; guest price derived from `tbl_setting` | Proposed | Quinos stores net prices (`inclusive` = 0 everywhere); matches Menu Engineering | Gross (guest) price basis |
| D-11 | No silent cost fallback; fallback and override need `recipeStudio.costOverride` and are audited | Proposed (brief requirement) | C11 | Menu Engineering's automatic order |
| D-12 | Flag returns 404 when off, but never authorises; permissions are separate and never auto-granted | Accepted (Phase 0, tested) | Brief | Using the flag as a role switch |
| D-13 | **Legacy and strict calculation modes** share graph, cycle, limit, issue and completeness logic; arithmetic and source policy are injected. Menu Engineering stays legacy (float, automatic order) | Proposed (0.1) | Keeps Menu Engineering byte-identical while Recipe Studio approvals are strict | Converting Menu Engineering to BCMath (changes the numbers users know) |
| D-14 | Golden-master characterisation of `ItemEngineeringReport` is committed and green **before** any extraction | Proposed (0.1) | Proves no behaviour change | Unit tests of the extracted parts only |
| D-15 | Staff references use `nullOnDelete` plus a stored `*_name`; never `restrict` | Proposed (0.1) | Staff are hard-deleted today; `restrict` would break that existing action | `restrict` (blocks deletion); soft-deleting staff (changes an existing feature) |
| D-16 | No circular foreign keys: the current approved version is a nullable marker with a unique key, not a pointer on `rs_recipes` | Proposed (0.1) | Clean create and drop order | Pointer column added in a later migration (still a cycle) |
| D-17 | Modifier operations in a separate `rs_modifier_option_lines` table | Proposed (0.1) | Base cost cannot include modifier lines by construction; no line ↔ option cycle | Shared lines table with a role column |
| D-18 | `down()` refuses when its tables hold **business data**; rows the migration seeded itself, still unchanged, do not count and disappear with the dropped table. `down()` never deletes rows | Proposed (0.1, revised after review) | Code rollback must never destroy recipe history, but an unused migration must stay reversible even though it seeds `rs_units` and the metric aliases | Refusing on any row (seeds would block every rollback); deleting rows before dropping (could remove business data) |
| D-19 | Strict reads of Quinos FLOAT use `CAST(… AS DECIMAL(30,10))` plus a shortest float32 round-trip | Proposed (0.1); C-08 must PASS | Identical values under emulated (production) and native (local) prepares | `round($v, 6)` (Phase 0 draft; lossy and protocol-dependent) |
| D-20 | Permission `recipeStudio.ingredients` renamed `recipeStudio.manageIngredients` | Accepted (0.1) | Avoids confusion with `recipeStudio.ingredients.*` route names in `$permissionMap` | — |
| D-21 | Phase 1 delivers the Ingredients page in development only; production keeps the flag off | Accepted (0.1) | Resolves the Phase 0 roadmap inconsistency; the user requires the flag to stay false | Production pilot inside Phase 1 |
| D-22 | **Q-17:** an Ingredient Library production pilot happens only after local acceptance of Phase 1, as a separate approved change naming the pilot staff | Accepted (business, 2026-12-10) | Production stays untouched until the module is proven locally | Pilot during Phase 1 |
| D-23 | **Q-18:** staff with historical records are deactivated (`is_active` = false in Staff Settings, which already blocks login) rather than deleted. Deletion keeps working (D-15) | Accepted (business, 2026-12-10) | Keeps the account link on history; uses an existing feature, so no code change. A hint on the delete confirmation would change an existing screen and needs its own approval | Blocking deletion in code (changes existing behaviour) |
| D-24 | **Q-19:** a configurable investigation threshold, default **10 %**, for differences between a calculated and a stored cost. Within it means "no investigation needed", never "correct". Matching average costs are never treated as proof of correct costing semantics | Accepted (business, 2026-12-10) | A close number can hide a wrong formula, for example when two errors cancel out | Fixed tolerance as a pass mark |
| D-25 | **Q-20:** two verification permissions. `recipeStudio.verifyCost` (Purchasing, Finance / Cost Control) verifies financial values: costs, quotes, zero costs, purchase and package conversions. `recipeStudio.verifyMeasurement` (authorised operational staff) verifies preparation and yield measurements: density, inventory-to-recipe and portion factors, and from Phase 2 edible yield, production yield, measured output and portions | Accepted (business, 2026-12-10) | Each value is verified by the people who can actually check it | One `verifyCost` for everything (Phase 0.1 default) |
| D-26 | **Q-02 (development):** four designated local test accounts for technical administration, ingredient management, cost verification and restricted viewing. They are created by hand in the development environment only; no seeder, and no production grants | Accepted (business, 2026-12-10); accounts and permission assignments approved 2026-12-11 | Lets Phase 1 test separation of duties without touching production permissions | Granting real staff in production |
| D-27 | Production verification transfers **only the two scripts**, verified by SHA-256, into the container's `/tmp`; the feature branch is not deployed | Accepted (2026-12-10) | Q-09, Q-10 and Q-12 need production evidence without changing production | Deploying the branch with the flag off |

## Open questions

Business decisions are marked **B**; technical verifications are marked **T**.

| ID | Kind | Question | Default proposed meanwhile |
|---|---|---|---|
| Q-01 | B | Which approval stages, in which order, for new recipes versus revisions, per department? | Department Review → Cost Review → Management Approval |
| Q-02 | B | Which named staff hold each `recipeStudio.*` permission and stage assignment? **Development: answered** with four local test accounts (D-26, [phase-1-spec.md §8.1](phase-1-spec.md#81-development-test-accounts-q-02)). Production holders: still open, decided before any pilot | None granted in production |
| Q-03 | B | May a concept with simulation-only ingredients be approved before those ingredients exist in Quinos? | Yes as a concept; implementation request blocked |
| Q-04 | B | Which changes are "material" (need full approval), and is there a short path for text-only edits? | All changes need approval |
| Q-05 | B | Retention period for archived projects, attachments and document registers | Indefinite |
| Q-06 | B | Price step for suggested prices (Rp 500? 1,000?), and target food-cost % per category | Rp 500; no default target |
| Q-07 | B | Allergen list to use (for example the 14 EU allergens, or a local list) | Free text only |
| Q-08 | B | Should combo items (46 in the local copy) be handled? | Out of scope |
| Q-09 | T | Confirm with a Quinos operator that `production` is the output in the item's *inventory* UOM and that `averageCost` is per inventory unit, using one hand-costed sample. **Status: REVIEW (2026-12-11)**: units resolved (`production` in inventory units per run; production-record quantities in recipe units; [field matrix](quinos-integration.md#25-field-semantics-matrix-quinos-7)); the meaning is supported by the production data and the operator, and by the code of the inspected build. Production `Quinos7.jar` hash and size match the inspected build (2026-12-11). Still open, in one follow-up run: confirmation that Quinos runs that file (Q09-5), the independent hand calculation (Q09-6), the decomposition of the +29.1 % (Q09-3), and Menu Engineering against the equivalent hand calculation (Q09-4) ([worksheet](production-verification.md#q-09-meaning-of-production-and-the-basis-of-averagecost)) | As implemented in Menu Engineering |
| Q-10 | T | Verify that the production Quinos schema, version, charset, indexes and FLOAT handling match the plan (checks C-01 to C-09). **Status: PASS (2026-12-11)** ([checklist](production-verification.md#q-10-production-schema-and-sql-compatibility)) | Assumed equal |
| Q-11 | T | What does `v_average_cost` compute, and does it differ from `tbl_items.averageCost`? | Not used |
| Q-12 | T | Does the production reporting account have SELECT-only rights (G-01, G-02 through the portal's own connection, never a test write)? **Status: PASS (2026-12-11)** ([checklist](production-verification.md#q-12-select-only-rights-of-the-production-reporting-account)) | Unknown; the application guard applies regardless |
| Q-13 | T | Is `storage/app/private` included in the server backup? | Unknown |
| Q-14 | B/T | Accept no malware scanning for staff uploads? | Accepted with type, size and re-encoding limits |
| Q-15 | B | Meaning and use of Quinos item `overhead` (non-zero on 36 items), `variance` and `tolerance` | Ignored for costing |
| Q-16 | B | Should "Quinos-equivalent" comparisons follow Menu Engineering in preferring average cost over a produced item's own recipe? *Evidence (Q-09, 2026-12-11): a stocked produced item's `averageCost` is the cost of its **last production**, overwritten each time, including any hand-edited quantities. It can therefore lag the current recipe and prices.* | Show both; the user picks per line |
| Q-17 | B | Will there be a production pilot of the Ingredients page before Phase 7, and for whom? **Answered:** only after local acceptance (D-22); pilot staff are named then | Flag stays false in production |
| Q-18 | B | Should staff who touched recipes be deactivated rather than deleted? **Answered:** prefer deactivation when historical records exist (D-23) | — |
| Q-19 | B | Tolerance for Q09-3 (current recipe cost vs stored average cost). **Answered:** configurable 10 % investigation threshold, never proof (D-24) | — |
| Q-20 | B | Who may verify a supplier quote, a density or a zero cost? **Answered:** Purchasing and Finance / Cost Control verify financial values; authorised operational staff verify preparation and yield measurements (D-25) | — |
