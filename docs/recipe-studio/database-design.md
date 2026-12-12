# Database design [PROPOSED, revised in Phase 0.1]

**Nothing in this document has been created.** No migration exists and none has been run.

Phase 0.1 corrected the Phase 0 draft. The full list is in [§8 Change log](#8-phase-01-change-log). The main changes:
- the real table count is **26**; the Phase 0 report said 23, which was a counting error, and the draft actually listed 24;
- no circular foreign keys;
- no cascade deletes of frozen content;
- explicit hashes on approval links;
- staff references that survive staff deletion.

## 1. Conventions

- **Database.** All tables are in the GFS application database (`mysql` connection, `db_gfs_dashboard`). Production runs MySQL 8.0 in Docker and the development PC runs MariaDB. The MySQL 5.0.21 limit applies **only to Quinos queries**, never to these tables.
- **Migration guard.** Every migration calls the same `guardAppDatabase()` as the menu-cost migrations, so it refuses `reports_mysql` and `db_gundaling`.
- **Prefix `rs_`** (D-08).
- **Quinos ids** (`quinos_item_id`, `department_id`, `category_id`, `partner_id`, `quinos_page_id`) are `unsignedBigInteger`, indexed, **without** foreign keys.
- **Statuses** are `string(20)` with the allowed values in a comment. JSON goes in `text`, cast in the model.
- **Decimal scales** are listed per field in [costing-and-uom.md §4](costing-and-uom.md#4-decimal-arithmetic-precision-and-range).
- **Missing financial values are `NULL`, never `0`.** Every cost, price, total and percentage column whose value can be unknown is nullable with **no default**. A real zero is only stored together with an explicit `zero_cost` source and a verification.
- **Staff references and identity.** Every staff reference is `foreignId(...)->nullable()->constrained('staff_users')->nullOnDelete()`, paired with a `*_name` `string(120)` column holding the name *at the time of the action*.
  - **Why `nullOnDelete`.** Staff accounts are hard-deleted today (`StaffSettingController::destroy`). A `restrict` key would make that existing action fail for anyone who ever touched a recipe; `stock_counts.created_by` already behaves that way, which is a pre-existing issue outside this scope.
  - **What survives.** Inactive accounts keep their id. Deleted accounts lose the id link, but their recorded name and every event stay.
  - **Enforcement.** The application requires the actor on insert. Only the database column is nullable.
- **Delete rules.**
  - No `cascadeOnDelete` on any table that can hold submitted, approved or snapshot content. Foreign keys are `restrictOnDelete`, apart from staff references (above).
  - Deleting a draft is an application operation in a transaction (§4). Cascading is not used.
- **Immutability.** Rows that are part of a submitted version or a frozen snapshot are never updated or deleted. The only exceptions are status columns, the `current_approved` marker and `lock_version`. A model guard (`updating` and `deleting`) and tests enforce this.

## 2. Tables

**PK** = `id` bigIncrements. **FK** = app-database foreign key, `restrictOnDelete` unless marked. **Staff** = nullable FK to `staff_users` with `nullOnDelete` and a `*_name` column. **Q** = Quinos id, indexed, no FK.

### 2.1 Phase 1: units, ingredients, events (6 tables)

| # | Table | Key columns | Constraints and indexes |
|---|---|---|---|
| 1 | `rs_units` | `code` string(16), `name` string(40), `dimension` string(16) (mass, volume, count, package, production), `to_base` decimal(18,8) **nullable** (null for count, package and production), **`origin` string(10)** (`seed`, `admin`) | unique `code`; seeded by the migration with the controlled list only (`origin = seed`); seed rows immutable (model guard) |
| 2 | `rs_uom_aliases` | `source` string(20), `raw` string(40) (trimmed, case-folded), `unit_id` FK → `rs_units`, **`origin` string(10)** (`seed`, `admin`), `created_by` Staff | unique (`source`, `raw`); unambiguous metric aliases seeded (`origin = seed`), all others `admin`; seed rows immutable |
| 3 | `rs_custom_ingredients` | `reference` string(20), `name` string(160), `category` string(80) nullable, `partner_id` Q nullable, `supplier_name` string(160) nullable, `inventory_unit` string(40), `recipe_unit` string(40), `mapped_quinos_item_id` Q nullable, `status` string(20) (draft, active, retired), `notes` text, `created_by` Staff | unique `reference`; index `status`, `mapped_quinos_item_id`. **No conversion columns here**: all factors live in `rs_unit_factors` (one source of truth) |
| 4 | `rs_unit_factors` | `subject_kind` string(20) (`quinos_item`, `custom_ingredient`), `quinos_item_id` Q nullable, `custom_ingredient_id` FK nullable, `kind` string(20) (purchase_to_inventory, inventory_to_recipe, package, density, portion), `from_unit` / `to_unit` string(40) (raw strings kept), `from_unit_id` / `to_unit_id` FK → `rs_units` nullable (null = opaque item unit), `factor` decimal(18,8) (meaning: **1 from = factor × to**), `evidence` text **required**, `status` string(20) (pending, verified, rejected, superseded), `supersedes_id` FK self nullable, `entered_by` / `verified_by` Staff, `verified_at` | **exactly one subject** (§3); `factor > 0`; index (`quinos_item_id`, `kind`, `status`), (`custom_ingredient_id`, `kind`, `status`); rows never edited (a correction is a new row with `supersedes_id`) |
| 5 | `rs_ingredient_costs` | `subject_kind` string(20), `quinos_item_id` Q nullable, `custom_ingredient_id` FK nullable, `source` string(30) (supplier_quote, manual_verified, estimate, zero_cost), `amount` decimal(20,8) **not null**, `currency` char(3) default `IDR`, `per_qty` decimal(18,6) (> 0), `per_unit` string(40), `unit_cost` decimal(20,8) **nullable** (null until the unit is resolved to the ingredient's inventory unit), `quoted_at` date, `valid_until` date nullable, `reference` string(80) nullable, `zero_reason` string(160) nullable (required when `source = zero_cost`), `status` string(20) (estimated, verified, rejected, superseded), `supersedes_id` FK self nullable, `entered_by` / `verified_by` Staff, `verified_at` | **exactly one subject** (§3); index (`custom_ingredient_id`, `quoted_at`), (`quinos_item_id`, `quoted_at`); rows never edited |
| 6 | `rs_events` | `project_id` unsignedBigInteger **nullable, no FK in Phase 1** (indexed), `subject_type` string(40), `subject_id` unsignedBigInteger, `action` string(40), `staff_user_id` Staff + `staff_name`, `data` text JSON, `created_at` (no `updated_at`) | index (`subject_type`, `subject_id`, `created_at`), (`project_id`, `created_at`); append-only. **The Phase 2 migration adds the FK** `project_id → rs_projects` (restrict; projects are never hard-deleted) |

Order inside the Phase 1 migration: `rs_units` → `rs_uom_aliases` → `rs_custom_ingredients` → `rs_unit_factors` → `rs_ingredient_costs` → `rs_events`. Factors and costs come after custom ingredients, which resolves question 2.

### 2.2 Phase 2: recipes and modifiers (9 tables + 1 foreign key)

| # | Table | Key columns | Constraints and indexes |
|---|---|---|---|
| 7 | `rs_projects` | `reference` string(20), `kind` string(20) (new, revision, simulation), `title`, `reason` text, `quinos_item_id` / `department_id` / `category_id` Q nullable, `owner_staff_user_id` Staff, `status` string(20) (open, on_hold, completed, cancelled, archived), `archived_at` | unique `reference`; index `status`. **Never hard-deleted**: cancel or archive |
| 8 | `rs_recipes` | `reference` string(20), `type` string(30), `name` string(160), `code` string(40) nullable, `quinos_item_id` / `department_id` / `category_id` Q nullable, `origin_project_id` FK → `rs_projects` | unique `reference`; index `type`, `quinos_item_id`. **No pointer to a version** (removes the circular key, question 3) |
| 9 | `rs_recipe_versions` | `recipe_id` FK, `project_id` FK, `version_no` unsigned int, `origin` string(20), `based_on_version_id` FK self nullable, `status` string(20), **`current_approved` unsigned tinyint nullable** (1 or NULL), `lock_version` unsigned int default 0, content fields (text), `output_qty` decimal(18,6) nullable, `output_unit` string(40) nullable, `yield_basis` string(30) nullable, `measured_output` decimal(18,6) nullable, `measured_by` Staff, `measured_at`, `portion_qty` decimal(18,6) nullable, `portion_unit` string(40) nullable, `price_level` unsigned tinyint nullable, `proposed_price` decimal(16,2) nullable, `target_cost_pct` decimal(9,4) nullable, `tax_flags` text JSON, **`content_hash` char(64) nullable** (set at submit), `created_by` / `submitted_by` Staff, `submitted_at` | unique (`recipe_id`, `version_no`); **unique (`recipe_id`, `current_approved`)**, which allows at most one current approved version per recipe because NULLs do not collide on MySQL, MariaDB or SQLite; index (`project_id`), (`recipe_id`, `status`) |
| 10 | `rs_version_lines` | `recipe_version_id` FK, `position` unsigned smallint, `ingredient_kind` string(20) (quinos_item, custom, recipe_version), `quinos_item_id` Q nullable, `custom_ingredient_id` FK nullable, `child_version_id` FK → `rs_recipe_versions` nullable, `qty` decimal(18,6), `unit_raw` string(40), `edible_yield_pct` decimal(9,4) default 100, `requested_source` string(30), `used_source` string(30) nullable, `stored_unit_cost` decimal(20,8) **nullable**, `stored_cost_unit` string(40) nullable, `cost_retrieved_at` nullable, `fallback_reason` text nullable, `override_by` Staff, `notes` text | **exactly one ingredient reference** matching `ingredient_kind` (§3); `qty > 0`; `0 < edible_yield_pct ≤ 100`; index (`recipe_version_id`, `position`), `quinos_item_id`, `child_version_id`, `custom_ingredient_id`. **Base lines only**: modifier lines live in their own table, so they can never leak into the base cost |
| 11 | `rs_modifier_groups` | `recipe_version_id` FK, `name`, `min_select` / `max_select` unsigned tinyint, `forced` bool, `quinos_page_id` Q nullable, `position` | index `recipe_version_id`; `min ≤ max` |
| 12 | `rs_modifier_options` | `modifier_group_id` FK, `name`, `scale_factor` decimal(9,4) nullable, `price` decimal(16,2) **nullable**, `is_default` bool, `rules` text JSON (requires, excludes), `quinos_item_id` Q nullable, `position` | index `modifier_group_id` |
| 13 | `rs_modifier_option_lines` | `modifier_option_id` FK, `operation` string(10) (add, remove, replace), `target_line_id` FK → `rs_version_lines` nullable (required for remove and replace, and must belong to the same version, checked by the app), the same ingredient reference columns and rules as `rs_version_lines` (not used for `remove`), `qty` decimal(18,6) nullable (for `remove`: the quantity removed, ≤ target qty; null = all) | index `modifier_option_id`, `target_line_id` |
| 14 | `rs_source_recipe_snapshots` | `source` string(20), `source_item_id` Q, `content_hash` char(64), `tree` longText JSON, `retrieved_at` | unique (`source`, `source_item_id`, `content_hash`) |
| 15 | `rs_comments` | `project_id` FK, `recipe_version_id` FK nullable, `staff_user_id` Staff, `body` text | index (`project_id`, `created_at`) |
| — | `rs_events.project_id` | adds FK → `rs_projects` (restrict) | existing Phase 1 rows have NULL, so adding the key is safe |

Order inside the Phase 2 migration: `rs_projects` → `rs_recipes` → `rs_recipe_versions` → `rs_version_lines` → `rs_modifier_groups` → `rs_modifier_options` → `rs_modifier_option_lines` → `rs_source_recipe_snapshots` → `rs_comments` → events FK. Groups need versions, options need groups, and option lines need both options and base lines, which resolves question 4.

### 2.3 Phase 3: outputs and cost snapshots (3 tables)

| # | Table | Key columns | Constraints and indexes |
|---|---|---|---|
| 16 | `rs_version_outputs` | `recipe_version_id` FK, `position`, `role` string(20) (primary, co_product, by_product), `qty` decimal(18,6), `unit` string(40), `allocation_basis` string(20) nullable (sales_value, weight, fixed_pct), `allocation_value` decimal(18,6) nullable, `allocation_status` string(20) (unverified, verified), `verified_by` Staff, `verified_at` | index `recipe_version_id`; at most one `primary` (app rule). Only for multi-output versions; single-output versions keep the version's output columns |
| 17 | `rs_cost_snapshots` | `recipe_version_id` FK, `purpose` string(20) (preview, nested, submission, comparison, verification), `mode` string(10) (strict, legacy), `policy` text JSON, `price_level` tinyint nullable, `net_price` decimal(16,2) **nullable**, `price_source` string(20) nullable, `batch_cost` decimal(18,4) **nullable** (null unless every line is priced), `priced_cost` decimal(18,4) **nullable** (sum of the priced lines, labelled "at least"), `missing_lines` unsigned int, `output_qty` decimal(18,6) nullable, `output_unit_cost` decimal(20,8) nullable, `portion_cost` decimal(18,4) nullable, `food_cost_pct` decimal(9,4) nullable, `contribution` decimal(18,4) nullable, `status` string(20) (verified, estimated, partial, unavailable), `issues` text JSON, `price_settings` text JSON, `oldest_source_at` nullable, **`snapshot_hash` char(64)**, `calculated_by` Staff, `calculated_at` | index (`recipe_version_id`, `purpose`, `calculated_at`); unique (`recipe_version_id`, `purpose`, `snapshot_hash`) |
| 18 | `rs_cost_snapshot_lines` | `cost_snapshot_id` FK, `version_line_id` FK nullable, `option_line_id` FK nullable, `position`, `ingredient_kind`, references (`quinos_item_id` Q, `custom_ingredient_id` FK, `child_version_id` FK), **`child_snapshot_id` FK → `rs_cost_snapshots`** (the exact child calculation used), `source_recipe_snapshot_id` FK nullable, `unit_factor_ids` text JSON, `ingredient_cost_id` FK nullable, copied identity and original UOM strings and factors, `qty` decimal(18,6), `inventory_qty` decimal(18,6) nullable, `requested_source` / `used_source`, `unit_cost` decimal(20,8) **nullable**, `cost_unit` string(40) nullable, `line_cost` decimal(18,4) **nullable**, `status`, `flags` text JSON, `evidence` text JSON (raw source values as received, `retrieved_at`, invoice id and date) | index (`cost_snapshot_id`, `position`), `child_snapshot_id`, `quinos_item_id` |

### 2.4 Phase 4: approval (5 tables)

| # | Table | Key columns | Constraints and indexes |
|---|---|---|---|
| 19 | `rs_approval_policies` | `name`, `priority` smallint, `conditions` text JSON, `active` bool, `updated_by` Staff | index (`active`, `priority`) |
| 20 | `rs_approval_policy_stages` | `policy_id` FK, `stage_no` tinyint, `name`, `required` bool, `quorum` tinyint, `assignees` text JSON | unique (`policy_id`, `stage_no`) |
| 21 | `rs_approval_requests` | `project_id` FK, `status`, `current_stage` tinyint, `policy_id` FK nullable, `workflow_snapshot` text JSON (frozen), **`request_hash` char(64)** (SHA-256 of the sorted list of version and snapshot hash pairs), `submitted_by` Staff, `submitted_at`, `closed_at` | index (`status`, `current_stage`), `project_id` |
| 22 | `rs_approval_request_versions` | `approval_request_id` FK, `recipe_version_id` FK, **`version_content_hash` char(64)**, `cost_snapshot_id` FK, **`cost_snapshot_hash` char(64)** | unique (`approval_request_id`, `recipe_version_id`); all four reference columns NOT NULL |
| 23 | `rs_approval_decisions` | `approval_request_id` FK, `stage_no`, `stage_name`, `staff_user_id` Staff + `staff_name`, `decision` string(20), `method` string(10) (`digital` until Phase 5), `comment` text, **`request_hash` char(64)** (the hash the decider saw), `ip_address` string(45), `user_agent_hash` char(64), `decided_at` | unique (`approval_request_id`, `stage_no`, `staff_user_id`). **No attachment column yet**; Phase 5 adds it (question 5) |

### 2.5 Phase 5: documents and attachments (2 tables + 1 column)

| # | Table | Key columns | Constraints and indexes |
|---|---|---|---|
| 24 | `rs_attachments` | `owner_kind` string(20) (project, custom_ingredient, ingredient_cost), `project_id` FK nullable, `recipe_version_id` FK nullable (only with `owner_kind = project`), `custom_ingredient_id` FK nullable, `ingredient_cost_id` FK nullable, `kind` string(30), `disk`, `path` string(255), `original_name`, `mime`, `size_bytes`, `sha256` char(64), `claimed_signer` nullable, `signature_date` nullable, `review_status` nullable, `review_notes`, `uploaded_by` / `reviewed_by` Staff, `reviewed_at`, `deleted_at` (soft) | **exactly one owner** matching `owner_kind` (§3). **Quote attachments need no project** (question 13); unique `path` |
| 25 | `rs_documents` | `reference` string(30), `type`, `variant`, `recipe_version_id` FK, `cost_snapshot_id` FK nullable, `approval_request_id` FK nullable, `watermark`, `content_hash` char(64), `generated_by` Staff, `generated_at` | unique `reference` |
| — | `rs_approval_decisions.attachment_id` | added: FK → `rs_attachments` nullable; `method` may now be `physical` | index |

### 2.6 Phase 6: implementation (1 table + 1 column)

| # | Table | Key columns | Constraints and indexes |
|---|---|---|---|
| 26 | `rs_implementations` | `recipe_version_id` FK unique, `quinos_item_id` Q, `status`, `entered_by` / `verified_by` Staff, `entered_at`, `verified_at`, `notes`, `readback` longText JSON, `diff` text JSON | index `status`, `quinos_item_id` |
| — | `rs_projects.menu_cost_alert_id` | added: FK → `menu_cost_alerts` nullable, `nullOnDelete` | index |

## 3. Exactly-one-reference rules

These apply to `rs_unit_factors` and `rs_ingredient_costs` (subjects), `rs_version_lines` and `rs_modifier_option_lines` (ingredients), and `rs_attachments` (owners). They are enforced in two layers:

1. **Application (primary).** A model `saving` hook validates the discriminator against the reference columns. For example, `subject_kind = quinos_item` requires `quinos_item_id` set and `custom_ingredient_id` NULL. Requests are validated the same way.
2. **Database (second line, MySQL 8.0.16+ and MariaDB 10.2+).** A named `CHECK` constraint is added with `DB::statement(...)`, guarded by the driver name and skipped on SQLite. Example:

   ```sql
   CONSTRAINT rs_ingredient_costs_one_subject CHECK (
     (subject_kind = 'quinos_item' AND quinos_item_id IS NOT NULL AND custom_ingredient_id IS NULL) OR
     (subject_kind = 'custom_ingredient' AND custom_ingredient_id IS NOT NULL AND quinos_item_id IS NULL))
   ```

   Laravel 12's schema builder has no fluent `check()`, so the raw statement is required. Tests on SQLite cover layer 1. A MySQL-only test, run when the testing connection is MySQL, covers layer 2.

## 4. Deletion

- **Draft-only deletion.** A `DraftVersionDeletion` service runs in `DB::connection('mysql')->transaction()`:
  1. Lock the version row (`lockForUpdate`).
  2. Refuse unless `status = draft` **and** `submitted_at IS NULL`.
  3. Refuse if any other version's line pins it (`child_version_id`), or if any non-preview snapshot or document references it.
  4. Delete explicitly, children first: its preview snapshots' lines, the preview snapshots, option lines, options, groups, base lines, then the version.
  5. Detach its attachments to the project, setting `recipe_version_id` to NULL.
  6. Write an `rs_events` row. Events have no FK to versions, so the record survives.

  A model `deleting` guard throws for any other status, so a stray `->delete()` cannot remove frozen content. The DB foreign keys are `restrict`, so the database refuses too.
- **Projects** are never hard-deleted. **Custom ingredients** may be deleted only while unreferenced and without verified costs; otherwise they are `retired`. **Factors and costs** are append-only (`supersedes_id`).
- **Preview pruning** (question 14): a scheduled task, added only when Phase 3 needs it, deletes `purpose = preview` snapshots older than 30 days `WHERE NOT EXISTS` any reference from `rs_cost_snapshot_lines.child_snapshot_id`, `rs_approval_request_versions.cost_snapshot_id` or `rs_documents.cost_snapshot_id`. It runs in a transaction, and the `restrict` foreign keys make the database refuse anyway. Snapshots made for submission use the purpose `nested` or `submission`, never `preview`, so they are outside the pruning set entirely.

## 5. Hashes and frozen evidence

| Hash | Covers | Stored on |
|---|---|---|
| `content_hash` (version) | Canonical JSON of the version's content fields, base lines, modifier groups, options, option lines and outputs (sorted keys; decimals as fixed-scale strings; ingredient references by id and pinned child version id) | `rs_recipe_versions`, copied to `rs_approval_request_versions.version_content_hash` |
| `snapshot_hash` | Snapshot totals, policy, price settings, every snapshot line including raw evidence, plus the **child snapshots' hashes** (a Merkle chain, so a nested change shows at the top) | `rs_cost_snapshots`, copied to `rs_approval_request_versions.cost_snapshot_hash` |
| `request_hash` | SHA-256 of the sorted list of `version_content_hash:cost_snapshot_hash` pairs in the request | `rs_approval_requests`, and on every decision (the hash the decider saw) |

A decision is refused, and the attempt logged, if the version, snapshot or request hash recomputed inside the transaction differs from the stored value.

## 6. ER diagram

```mermaid
erDiagram
    rs_units ||--o{ rs_uom_aliases : "known as"
    rs_units ||--o{ rs_unit_factors : "from/to (optional)"
    rs_custom_ingredients ||--o{ rs_unit_factors : "subject (or Quinos item)"
    rs_custom_ingredients ||--o{ rs_ingredient_costs : "subject (or Quinos item)"
    rs_unit_factors |o--o{ rs_unit_factors : supersedes
    rs_ingredient_costs |o--o{ rs_ingredient_costs : supersedes

    rs_projects ||--o{ rs_recipes : originates
    rs_projects ||--o{ rs_recipe_versions : "changed in"
    rs_recipes ||--o{ rs_recipe_versions : has
    rs_recipe_versions |o--o{ rs_recipe_versions : "based on"
    rs_recipe_versions ||--o{ rs_version_lines : "base lines"
    rs_version_lines }o--o| rs_recipe_versions : "pinned child"
    rs_version_lines }o--o| rs_custom_ingredients : uses
    rs_recipe_versions ||--o{ rs_modifier_groups : has
    rs_modifier_groups ||--o{ rs_modifier_options : has
    rs_modifier_options ||--o{ rs_modifier_option_lines : operations
    rs_modifier_option_lines }o--o| rs_version_lines : targets
    rs_recipe_versions ||--o{ rs_version_outputs : outputs
    rs_projects ||--o{ rs_comments : discussion
    rs_projects |o--o{ rs_events : "audit (FK from Phase 2)"

    rs_recipe_versions ||--o{ rs_cost_snapshots : costed
    rs_cost_snapshots ||--o{ rs_cost_snapshot_lines : evidence
    rs_cost_snapshot_lines }o--o| rs_cost_snapshots : "child snapshot"
    rs_cost_snapshot_lines }o--o| rs_source_recipe_snapshots : "Quinos subtree"
    rs_cost_snapshot_lines }o--o| rs_ingredient_costs : "cost used"

    rs_approval_policies ||--o{ rs_approval_policy_stages : stages
    rs_projects ||--o{ rs_approval_requests : submits
    rs_approval_requests ||--o{ rs_approval_request_versions : "version + hashes"
    rs_approval_request_versions }o--|| rs_recipe_versions : version
    rs_approval_request_versions }o--|| rs_cost_snapshots : snapshot
    rs_approval_requests ||--o{ rs_approval_decisions : decided
    rs_approval_decisions }o--o| rs_attachments : "signed form (Phase 5)"

    rs_projects |o--o{ rs_attachments : "owner"
    rs_custom_ingredients |o--o{ rs_attachments : "owner"
    rs_ingredient_costs |o--o{ rs_attachments : "quote (owner)"
    rs_recipe_versions ||--o{ rs_documents : issued
    rs_recipe_versions ||--o| rs_implementations : implemented
    rs_projects }o--o| menu_cost_alerts : "optional (Phase 6)"
    staff_users |o--o{ rs_events : "actor (nullOnDelete + name)"
```

Every Recipe Studio staff column points to `staff_users` with `nullOnDelete` and a stored name; only one such edge is drawn. Quinos ids are plain columns and have no edges.

## 7. Migration sequence

| Phase | File (proposed name) | `up()` order | `down()` order |
|---|---|---|---|
| 0 | none | — | — |
| 1 | `…_create_recipe_studio_ingredient_tables` | units → uom_aliases → custom_ingredients → unit_factors → ingredient_costs → events (+ CHECKs) | events → ingredient_costs → unit_factors → custom_ingredients → uom_aliases → units |
| 2 | `…_create_recipe_studio_recipe_tables` | projects → recipes → recipe_versions → version_lines → modifier_groups → modifier_options → modifier_option_lines → source_recipe_snapshots → comments → **FK events.project_id** | drop FK events.project_id → comments → source_recipe_snapshots → modifier_option_lines → modifier_options → modifier_groups → version_lines → recipe_versions → recipes → projects |
| 3 | `…_create_recipe_studio_costing_tables` | version_outputs → cost_snapshots → cost_snapshot_lines | cost_snapshot_lines → cost_snapshots → version_outputs |
| 4 | `…_create_recipe_studio_approval_tables` | approval_policies → policy_stages → approval_requests → request_versions → decisions | decisions → request_versions → approval_requests → policy_stages → approval_policies |
| 5 | `…_create_recipe_studio_document_tables` | attachments → documents → **add** decisions.attachment_id + FK | drop decisions.attachment_id FK + column → documents → attachments |
| 6 | `…_create_recipe_studio_implementation_tables` | implementations → **add** projects.menu_cost_alert_id + FK | drop projects.menu_cost_alert_id FK + column → implementations |

**Whole-module rollback order:** 6 → 5 → 4 → 3 → 2 → 1. A phase can only be rolled back after every later phase.

Safety rules for every migration:
1. `guardAppDatabase()` runs first in **both** `up()` and `down()`.
2. **`down()` refuses to drop a table that holds business data, and never deletes rows.**
   - *Business data* is every row except the migration's own seed rows. A seed row counts as such only when it has `origin = seed` **and** matches, field by field, the seed list defined inside that migration file. An edited seed row, or a row that merely claims `origin = seed`, is business data.
   - `down()` runs all checks before changing anything. On failure it throws, naming each table and its count of business rows (no values), and tells the operator to back up and decide deliberately. Nothing is dropped.
   - When only unchanged seed rows remain, it drops the tables; the seed rows go with them. There is no `DELETE` or `TRUNCATE` in any `down()`.
   - So seed rows never block the rollback of an otherwise unused migration, and rolling back code never destroys recipe history.
3. No data is copied from Quinos, and no `security_permissions` rows are inserted.
4. Seed rows exist only in `rs_units` (the controlled list) and `rs_uom_aliases` (unambiguous metric aliases), both marked `origin = seed`. Other aliases are entered by an administrator (`origin = admin`). A later migration that seeds a table follows the same pattern: an `origin` column, the seed list inside the migration, and a seed-aware `down()`.
5. Each migration is tested:
   - up, down, and up again on SQLite (suite) and on a scratch MySQL 8.0 or MariaDB schema;
   - FK and CHECK behaviour on MySQL.
6. Production applies migrations only through `deploy-update.ps1`, with a backup, and never automatically from this branch.

## 8. Phase 0.1 change log

| # | Requested correction | Resolution |
|---|---|---|
| 1 | `rs_events` before `rs_projects` | Phase 1 column without FK; the FK is added at the end of Phase 2 (§2.1, §2.2) |
| 2 | Custom ingredients and factors order | Custom ingredients first; factors moved out of `rs_custom_ingredients` into `rs_unit_factors` only |
| 3 | `rs_recipes.approved_version_id` ↔ versions cycle | Pointer removed; `current_approved` marker with unique (`recipe_id`, `current_approved`) |
| 4 | Option and line order | Base lines and option lines are separate tables; order lines → groups → options → option lines |
| 5 | Decision → attachment FK | Column and FK added in Phase 5 |
| 6 | Reverse order | §7 table, plus the whole-module order |
| 7 | No unconditional cascade | All `restrict` except staff references (`nullOnDelete`) and the alert link |
| 8 | Draft-only deletion in a transaction | §4 service and model guard |
| 9 | Exactly-one-source | §3 discriminator plus app rule plus CHECK |
| 10 | Missing ≠ zero | Nullable, no defaults; `priced_cost` and `missing_lines` instead of a fake total |
| 11 | Staff identity | `nullOnDelete` plus `*_name` columns; reason documented (§1) |
| 12 | Hashes on approval links | `version_content_hash`, `cost_snapshot_hash`, `request_hash` (§5) |
| 13 | Quote attachments | `rs_attachments.owner_kind = ingredient_cost`, no project needed |
| 14 | Pruning safety | Distinct purposes, `NOT EXISTS` filter and `restrict` FKs (§4) |
| — | New in 0.1 | `rs_modifier_option_lines`, `rs_version_outputs` (multi-output), `current_approved`, `priced_cost`, `missing_lines`, `mode` on snapshots, `supersedes_id` histories, `down()` refuses tables holding business data (seed-aware, revised after the 0.1 review) |
