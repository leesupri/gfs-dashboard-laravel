# Testing strategy

## 1. Baseline and Phase 0 results [CONFIRMED]

| Run | Tests | Assertions | Result |
|---|---|---|---|
| Before Phase 0 changes (`php artisan test`, local) | 303 | 2,878 | all passed |
| `RecipeStudioFoundationTest` alone | 8 | 712 (mostly one assertion per route, per flag value) | all passed |
| After Phase 0 changes (full suite, 2026-12-10) | 311 | 3,590 | all passed |
| Before Phase 0.1 changes (full suite, 2026-12-10) | 311 | 3,590 | all passed |
| `RecipeStudioVerificationScriptsTest` alone (Phase 0.1) | 15 | 58 | all passed |
| After Phase 0.1 changes (full suite, 2026-12-10) | 326 | 3,648 | all passed; no regression, no unexpected change (+15 tests, +58 assertions, all from the new unit test) |

Local runs use in-memory SQLite for both connections. They prove nothing about production Quinos (MySQL 5.0.21) or the Docker stack, which cannot run on the development PC.

## 2. Implemented in Phase 0

`tests/Feature/RecipeStudioFoundationTest.php`:

| Test | Proves |
|---|---|
| `test_flag_is_off_by_default_and_is_a_plain_boolean` | Config has only `enabled`; it is a bool; its default is `false`; it serialises (config cache safe) |
| `test_env_example_documents_the_flag_as_off` | `.env.example` ships `RECIPE_STUDIO_ENABLED=false` |
| `test_no_routes_exist_with_the_flag_off_or_on` | No route URI contains `recipe-studio` and no route name contains `recipeStudio`, for either flag value |
| `test_no_permission_is_offered_or_mapped` | The Security Settings catalogue and `CheckRoutePermission` contain no `recipeStudio` entry |
| `test_enabling_the_flag_grants_nobody_access` | A user holding *every* existing permission still fails `hasAccess('recipeStudio.index')` with the flag on |
| `test_sidebar_is_unchanged_with_the_flag_off_or_on` | The rendered app shell for that user has no Recipe Studio entry, and Item Engineering is still present |
| `test_unknown_recipe_studio_address_is_not_found_even_when_enabled` | `/recipe-studio` is 404 |
| `test_no_tables_or_migrations_are_added_in_phase_0` | No migration mentions `recipe_studio`, `rs_projects` or `rs_recipe` |

Phase 0 has no Quinos access, scheduler, mail or report change, so the existing suite is the regression proof for those: Menu Engineering, Menu Cost Alerts, Report Cache, Quinos connection, rollback guard, branding and security tests.

**Phase 1 must adapt the first three tests** (corrected in 0.1; Phase 1 now ships the Ingredients routes). They become "routes exist but return 404 with the flag off, return 403 without permission, and enabling the flag grants nothing".

### Added in Phase 0.1

`tests/Unit/RecipeStudioVerificationScriptsTest.php` (no database; the script's pure helpers are loaded without booting Laravel):

| Test | Proves |
|---|---|
| `test_grants_are_classified` (12 cases) | USAGE, SELECT, SHOW VIEW and column-level SELECT → PASS; INSERT, UPDATE, ALL PRIVILEGES, CREATE TEMPORARY TABLES and WITH GRANT OPTION → FAIL; SELECT on `*.*` and unparsable lines → REVIEW; a FAIL is never downgraded |
| `test_password_hashes_and_account_names_never_appear` | The 41-character MySQL hash is redacted; every account in both `'user'@'host'` and `` `user`@`host` `` styles becomes `<account>`, with no fragment of the name or host left |
| `test_database_errors_are_sanitized` (2 cases) | Both scripts' error messages lose Laravel's `(Connection: …, Host: …, SQL: …)` suffix, the account from "Access denied for user …" and any IP address |
| `test_q09_hypotheses_read_production_three_ways` | H1 = B ÷ P, H2 = B ÷ (P ÷ c), H3 = B; unusable inputs give null, not zero |
| `test_q09_summary_is_sanitized_and_never_claims_proof` | The `--summary` output has no id, quantity or money, only a one-way reference; it applies the configurable threshold (Q-19) and always states that agreement is not proof |
| `test_q09_breakdown_decomposes_the_difference_exactly` | Production records are valued as `ProductionService.save` does (recipe-unit quantities, unitCost per inventory unit, ÷ conversion, signed). averageCost against H1 is split into yield, ingredient quantities, ingredient prices, recipe lines added or removed, conversion or record edits, and later changes. The parts add up exactly to the total. Yield is "not separable" below 3 consumed lines. Missing, zero, positive and extra lines are covered, and no ids, quantities or money appear |
| `test_q09_hand_inputs_are_raw_and_fixed_format` | The worksheet's `HC` lines carry raw values (no grouping, `.` decimal point, full precision, NULL visible) in the fixed format that the independent check in operator-procedure.md §11.5 parses |
| `test_operator_procedure_lists_the_current_script_hashes` | The SHA-256 values in [operator-procedure.md](operator-procedure.md) match the scripts, so a stale procedure cannot pass |
| `test_scripts_only_read` | Both scripts use the database handle only through `select()`; contain no `statement`, `unprepared`, `insert`, `update`, `delete`, `Schema::` or `DB::table(`; pass only SELECT or SHOW to `$run`; and keep the runtime guard that refuses anything else |
| `test_library_mode_does_not_boot_the_application` | Including the script for tests does not connect anywhere |

The two scripts were also run by hand against the **local** copy (results in [production-verification.md](production-verification.md)). That run found and fixed three defects:
- `SHOW … LIKE ?` cannot be bound under native prepares;
- backtick-quoted account names were not masked;
- a column-level `SELECT (a, b)` was misread as two privileges.

**They have not been run on production.**

## 3. Future test cases (not implemented, not claimed)

Fixtures are synthetic, built on `tests/Support/SeedsMenuEngineering.php` (SQLite Quinos tables) plus factories for `rs_*` tables.

### Phase 1: ingredients, cost sources, UOM

- **Conversion direction:** Example 1 in [costing-and-uom.md](costing-and-uom.md#3-worked-conversion-examples) gives exactly Rp 10,500. Inverted factors fail.
- **Invoice conversion:** an invoice line conversion that differs from the item master uses the line's value.
- **Invalid factors:** zero, negative, NULL and missing factors are rejected, with a `no_conversion` issue. Unknown units are rejected, not passed through (unlike `UomConversionService`).
- **Units:** a mass/volume mix without a verified density is refused; with one, it converts.
- **Alias map:** `gr`, `Gram` and `GRAM` map to `g`. A conflicting `Kg → Gram 100` is flagged `unit_mismatch`.
- **No silent fallback:** average cost 0 with a purchase price present gives `missing`. A fallback without `costOverride` is 403; with it, it is recorded with a reason and audited.
- **Decimals:** BCMath results equal hand-computed values. A 1,000-line sum carries no float drift. Rounding happens only at presentation.
- **Custom ingredients** never cause a Quinos query or write.
- **Read-only guard:** a static scan of `app/` finds no write call on `reports_mysql`. The adapter's SQL contains no forbidden MySQL 5.0 tokens (`WITH`, `OVER(`, `JSON_`, `->>`).
- **Search:** limited to 20 rows and selects no `image` column, asserted with a query log.

### Phase 2: recipes

- **Reconciliation:** shared-engine characterisation leaves `ItemEngineeringTest` and `MenuCostIntegrityTest` numbers unchanged after the refactor. Recipe Studio's "Quinos-equivalent" cost equals Menu Engineering within Rp 0.01 per portion on the fixtures.
- **Recursion:**
  - direct and indirect cycles are refused at save and at submit;
  - recipe-identity cycles through older versions are refused;
  - depth 13 gives `depth_limit`;
  - the line limit gives `complexity_limit`.
- **Completeness:** an incomplete or estimated child propagates to every ancestor.
- **Yield and portions:**
  - preparation yield combined with a conversion-recipe ingredient is refused (no double counting);
  - a yield above 100 % is accepted (rice example);
  - portions and remainder are as in Example 5.
- **Modifiers:**
  - optional modifiers are excluded from the base cost;
  - the add, remove, replace and scale increments are correct;
  - a forced group shows a range;
  - invalid selections are refused.
- **Concurrency:** a stale `lock_version` gives 409, and both edits are preserved.
- **Import:** loads only the reachable closure (query count bounded) and produces a frozen baseline version.

### Phase 3: simulation

- **Price basis:** Price 2 with the Price 1 fallback label. Guest price with and without `taxOnServiceCharge` matches Example 7.
- **Formulas:** suggested price at a target %, and price-step rounding up.
- **Comparison:** current against proposed uses the same price level and basis.

### Phase 4: lifecycle and approval

- **Transitions:** every allowed transition succeeds; every other pair returns 409 (table-driven test over the state matrix).
- **Immutability:** a submitted version, its lines and its snapshot reject updates through the service *and* through the model.
- **Self-approval:** the author, the submitter and any editor get 403 at every stage, even with `review` and an assignment.
- **Stages:** an unassigned reviewer gets 403; a closed stage gives 409; stage order is enforced.
- **Duplicates:** a double-click and two parallel requests produce one decision row (unique key and lock).
- **Reasons:** reject and request-revision without a reason fail validation.
- **Frozen workflow:** changing the policy after submit leaves the request's stages unchanged.
- **Notifications:** `Mail::fake()` asserts queueing only; no real mail.
- **Permissions:** no migration or seeder inserts `security_permissions` rows.

### Phase 5: documents and attachments

- **Variants:** an operational variant contains no cost figures, asserted on the HTML; a financial variant without `costs` is 403.
- **Attachment access:** download without permission is 403; a guessed path is 404; there is no public URL; the `Content-Disposition` header is safe.
- **Upload validation:**
  - an SVG or HTML disguised as a JPG is rejected;
  - a size limit violation is rejected;
  - the stored name is server-generated.
- **Signed forms:** an upload alone changes no status; the uploader cannot validate their own upload.
- **Watermark** follows the version status; the QR verify page requires login.

### Phase 6: integration

- **Menu Engineering unchanged:** output is byte-identical, with Recipe Studio on or off, for a user without Recipe Studio permissions.
- **Alerts:** starting a revision from an alert leaves the alert's `workflow_status` untouched.
- **Implementation:** verification diff detects quantity, ingredient and production mismatches, and reads Quinos only.

### Phase 7: release

- Full suite, plus migrations applied on a scratch MySQL 8.0 and on a MariaDB copy.
- The adapter run against a MySQL 5.0-compatible instance or a production read replica, off-peak and read-only.
- Staff acceptance scripts per role. A production smoke test with the flag on for named testers only.

## 4. Additional cases from Phase 0.1 (future; not implemented, not claimed)

Each case names the phase whose code it tests.

### 4.1 Database dependencies and migrations

| Case | Phase |
|---|---|
| Each phase's migration runs `up` on an empty database **in order**, and `down` in exactly the reverse order of [database-design.md §7](database-design.md#7-migration-sequence), on SQLite and on scratch MySQL 8.0 or MariaDB | 1–6 |
| Phase 1 creates `rs_events.project_id` **without** a foreign key; Phase 2 adds it; Phase 2 `down` removes the key before dropping `rs_projects` | 1, 2 |
| Phase 5 adds `rs_approval_decisions.attachment_id`; Phase 5 `down` removes it before dropping `rs_attachments` | 5 |
| **Seed-aware rollback:** right after `up()`, `down()` succeeds although `rs_units` and `rs_uom_aliases` hold their seed rows; up → down → up works | 1 |
| `down()` throws and drops nothing (every table and row still present) when: an admin alias exists; a seed unit's name or `to_base` was edited by a raw query; a row claims `origin = seed` but is not in the migration's seed list; any row exists in `rs_custom_ingredients`, `rs_unit_factors`, `rs_ingredient_costs` or `rs_events` | 1 |
| The refusal message names tables and counts only, never row values | 1 |
| A deleted seed row does not block `down()` | 1 |
| No `down()` contains `DELETE`, `->delete(`, `truncate` or `TRUNCATE` (static scan of the Recipe Studio migrations) | 1–6 |
| The `Unit` and `UomAlias` models throw on updating or deleting a seed row; admin rows can be edited | 1 |
| Tables without seeds: `down()` throws when any of them holds a row | 2–6 |
| `guardAppDatabase()` refuses `reports_mysql` and `db_gundaling` in both `up` and `down` | 1–6 |
| No migration or seeder inserts `security_permissions` rows | 1–6 |
| No circular FK: create and drop order succeed with FK checks enabled on MySQL | 2 |
| At most one `current_approved` version per recipe (unique key with NULLs); approving a second version supersedes the first in the same transaction | 4 |
| Exactly-one-reference rules: the app rejects zero or two references for factors, costs, lines, option lines and attachments; on MySQL the CHECK constraint rejects a raw insert too | 1, 2, 5 |
| Verification permissions (D-25): `verifyCost` verifies cost rows and `purchase_to_inventory` / `package` factors only; `verifyMeasurement` verifies `density`, `inventory_to_recipe` and `portion` factors only; the wrong route for a kind returns 403; nobody verifies their own entry | 1 |
| Staff deletion through the existing `StaffSettingController::destroy` still succeeds for a staff member who created ingredients, costs or events; their `*_name` remains and the id becomes NULL | 1 |
| `restrict` FKs: deleting a referenced custom ingredient, a version pinned by a parent, or a snapshot referenced by an approval fails at the database | 1–4 |
| Draft deletion: only `draft` with `submitted_at IS NULL`; refused when pinned; children removed in the transaction; an event is left behind; a model-level `delete()` on a submitted version throws | 2 |

### 4.2 Decimal precision and range

| Case | Phase |
|---|---|
| Field-specific scales are stored exactly; half-away-from-zero rounding at storage only (for example 19,411.76470588… → 19,411.76470588 at unit-cost scale; 3,882.35294… → 3,882.3529 at cost scale) | 1, 3 |
| Overflow: a value above the column maximum gives `out_of_range` and is never truncated or clamped; the snapshot is `unavailable` | 1, 3 |
| Underflow: a non-zero unit cost that rounds to 0 at scale 8 gives `underflow` and is not `verified` | 1 |
| Precision loss above 1 part in 10⁶ gives `precision_loss` | 1 |
| A 1,000-line sum equals the hand total exactly (no float drift); stored line sum vs total within lines × 0.00005, otherwise `integrity_error` | 3 |
| A zero or negative divisor gives an issue, never an exception or `INF` | 1 |
| Float normalisation: the same Quinos FLOAT gives the same decimal string whether it arrives as the raw single-precision value (native prepares) or as the server's shortened text parsed into a float (emulated prepares, production); single-precision `0.1` gives `"0.1"`, and `12345678` gives `"12345678"` | 1 |
| Legacy mode stays float: the golden master is byte-identical before and after extraction | 1, 2 |

### 4.3 UOM validation

| Case | Phase |
|---|---|
| U1: `Kg → Gram 1000` is valid. U2: `Kg → Gram 100` gives `unit_contradiction` (strict), while legacy keeps Menu Engineering's number | 1 |
| U3: mass ↔ volume only with a verified density; an unverified density gives *estimated*; no density gives `unit_contradiction` | 1 |
| U4: an opaque unit (`Whole → Slice 8`) is accepted with Quinos item-master evidence recorded (item, column, `retrieved_at`), or with a verified factor; an unverified custom factor gives *estimated* | 1 |
| U5: identical raw strings (after trimming and case folding) are an identity; U7: an explicit Quinos `Bks → Pack 1` is accepted and labelled | 1 |
| U6: an unknown or blank unit is **never** 1:1; it gives `no_conversion` or `unit_missing` (contrast with `UomConversionService`) | 1 |
| Aliases: `gr`, `Gram` and `GRAM` give `g`; a duplicate `(source, raw)` alias is rejected | 1 |
| Preparation yield is refused on a line whose ingredient is a conversion recipe; cooking loss is only on the version (no double counting) | 2 |

### 4.4 Cost provenance

| Case | Phase |
|---|---|
| The resolver returns **exactly** the requested source or `no_cost`; average 0 with a purchase price present still gives `no_cost` (all source pairs, both directions, including estimate ↔ quote and average ↔ recipe for a produced item) | 1 |
| Every resolved cost carries the raw value as received, the cast value, the normalised value, source, item id, column, `retrieved_at`, and for invoices the invoice id, date, supplier and line conversion | 1 |
| A missing cost is stored as `NULL`; `0` is accepted only with `zero_cost`, a reason, and (for verified) a different verifier | 1 |
| Verification by the person who entered the value gives 403; verification is transactional and a second click gives one row | 1 |
| Costs and factors are append-only: corrections create a `supersedes_id` row, and updating a saved row throws | 1 |
| Every ingredient, cost, factor and alias change writes one `rs_events` row with actor id and name | 1 |
| Without `recipeStudio.costs`, the HTML and JSON contain no cost figures (asserted on the body) | 1 |
| Fallbacks on recipe lines need `costOverride`, record requested and used source and a reason, and appear on the readiness checklist | 2 |

### 4.5 Snapshot integrity

| Case | Phase |
|---|---|
| `content_hash` changes when any content field, line, option operation or output changes, and is stable under key reordering | 2 |
| `snapshot_hash` includes the child snapshot hashes (a nested change changes the parent hash) | 3 |
| `rs_approval_request_versions` stores both hashes; a decision is refused if a hash recomputed in the transaction differs | 4 |
| Preview pruning never deletes a snapshot referenced as a child, by an approval request or by a document (`NOT EXISTS` plus restrict FK); `nested` and `submission` snapshots are never pruned | 3 |
| A submitted version's snapshot rows reject update and delete through the service and the model | 3 |
| Incomplete or estimated status propagates through every ancestor level, with the reason path; a partial total is stored as `NULL` with `priced_cost` and `missing_lines` | 2, 3 |
| Multi-output: an unverified allocation gives *estimated*; the final approval stage refuses; shares not summing to 100 % are rejected | 3, 4 |
| Modifier conflicts: two options removing or replacing the same base line, a remove beyond the quantity, two scales, or a cross-version target → invalid selection; base cost never includes option lines | 2 |
