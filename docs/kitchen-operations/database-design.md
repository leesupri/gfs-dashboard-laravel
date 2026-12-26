# Database design

Status: **Phase 0, design only. No migration exists or may be written in this phase.** Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

Two databases are involved:

| Connection | Database | Role |
|---|---|---|
| `reports_mysql` | Quinos `db_gundaling` | **Source, read-only.** Production runs MySQL 5.0.21 with latin1 tables; the local copy is MariaDB 10.5.6 with utf8. Account `gfs_read`, SELECT only. No index, view, table or temporary table is ever created there. |
| `mysql` | `db_gfs_dashboard` (container `gfs_mysql`) | **All kitchen-operations data:** snapshots, workflow, exceptions, collector state, audit. The existing migrations already use `json` columns here. |

---

## 1. Quinos source tables

Types and nullability are from `SHOW CREATE TABLE` on the local copy **[Local]**. Production column types, character sets and indexes are **[Prod?]**: check them with [production-verification.md](production-verification.md), check P1.

### 1.1 `tbl_kitchen_orders`

| Column | Type | Null | Notes |
|---|---|---|---|
| `id` | bigint AI | NO | PK. Local AUTO_INCREMENT 348. |
| `bumped` | bit(1) | NO | Read with `bumped+0` / `CAST` to get 0/1. |
| `bumpedTime` | datetime | yes | |
| `created` | datetime | yes | Sending terminal's clock |
| `customerName`, `notes`, `station`, `tableName`, `type` | varchar(255) | yes | `station` is empty locally |
| `orderNo` | bigint | yes | Receipt order-number counter |
| `pax` | int | NO | |
| `salesId` | bigint | NO | Bill **at send time**; **not a foreign key, not indexed** |
| `employee_id` | bigint | yes | FK `tbl_employees` |
| `invoice_id` | bigint | yes | FK `tbl_invoices`, mostly null |

Indexes: **PK, `invoice_id`, `employee_id` only.** There is no index on `salesId`, `created` or `bumped`, so reads must use primary-key ranges or PK lists.

### 1.2 `tbl_kitchen_order_lines`

| Column | Type | Null | Notes |
|---|---|---|---|
| `id` | bigint AI | NO | PK |
| `kitchen_order_id` | bigint | yes | FK, indexed |
| `parent_id` | bigint | yes | Self FK, indexed. Cleared by `deleteBumped` before deleting. |
| `employee_id` | bigint | yes | Bumper; FK, indexed |
| `comboTitle` | bit(1) | yes | |
| `completed` | datetime | yes | Null = open on the Quinos screen |
| `created`, `display` | datetime | yes | `display` = created + item prepTime |
| `description`, `modifiers`, `printerName`, `station`, `sentBy`, `customerName`, `tableName`, `type` | varchar(255) | yes | `modifiers` is pipe-separated and may be **truncated at 255**. `station` = concatenated KDS printer names. |
| `orderNo` | bigint | yes | |
| `quantity` | double | yes | Quantity after void at send time |
| `idx` | int | yes | |

**There is no sales-line column.**

### 1.3 `tbl_sales` (columns used)

Columns used: `id` (PK), `closed` bit NOT NULL, `created`, `date` (the business date; the collector reads it from Phase 6C.1A, production check P11 in [production-verification.md](production-verification.md)), `tableName`, `type`, `pax`, `status`, **`version` int NOT NULL** (Hibernate version, changes on every save), `voidCheck` bit, `voidReason`, `invoice_id`, `dateIndex` bigint.

Indexes include PK, `dateIndex`, `closed`(`closed`, `tableName`) and FKs. 185,098 rows locally.

### 1.4 `tbl_sales_lines` (columns used)

Columns used: `id` (PK), `sales_id`, `item_id`, `parent_id`, `type` int NOT NULL, `quantity` double NOT NULL, **`voidQuantity` double NOT NULL**, `voidReason`, `voidTime`, `remark`, `arRemark` (transfer marks), `department`, `description`, `created`, `createdAt` (terminal name), `employee_id`, `idx`, `comboDetail` bit, `interchangeParent_id`, `mode`.

Indexes include PK, `sales_id`, `item_id`, `parent_id`, `type`, `mode`, `description`, `employee_id` and `interchangeParent_id`. **There is no index on `created`.** About 1.4 M rows locally.

Line types used here: 1 = order line (and negative void lines), 4 = instruction, 3 = payment (ignored).

### 1.5 `tbl_items` (columns used, never `image`)

Columns used: `id`, `name`, `active`, `sales`, `modifier`, `combo`, `printer1_id` … `printer6_id`, `prepTime`, `courseSeparator`, `zeroPriceModifier`, `noReport`, `kitchenDisplay` (old path only).

Locally: 928 active sales items, 564 with any printer and 364 without; 230 modifiers and 44 combos. One item has slots 1–4 all filled, and no item uses slots 5–6. **[Local]**

### 1.6 `tbl_printers`

Columns used: `id`, `name`, **`active` bit NOT NULL**, `kitchenDisplay` bit, `expo` bit, `orderNo` bit, `kitchenStation`, `path`, `socket`, `mode`, `backup_id`, `bumperPrinter_id`, `labelPrinter`, `timer1`, `timer2`, `printerManagerHost`. 15 rows locally.

### 1.7 `tbl_stations` (POS terminals)

Columns used: `id`, `name`, `printer1_id` … `printer10_id`, `checkerPrinter_id`, `connectAllPrinter`. 14 rows locally.

### 1.8 `tbl_employees`

**Allowed columns only:** `id`, `code`, `name`, `shortName`, `active`. **Never select `pin`, `loginCard`, `attendanceCard` or `image`.** Personal fields (address, phones, email, birthday) are not needed and are not read either. Their index `pin(pin, loginCard, attendanceCard)` must not be used.

### 1.9 Context tables

| Table | Use | Indexes |
|---|---|---|
| `tbl_activity_logs` (`id`, `date`, `description`, `salesId`, `employee_id`, `location`, `type`) | Transfers, table changes, reprints, "Void before done", printer maintenance | PK + `employee_id` only, so read by PK range |
| `tbl_void_orders` (`id`, `date`, `description`, `employee`, `modifier`, `quantity`, `station`, `invoice_id`) | POS-only removals (context) | PK + `invoice_id` |

---

## 2. Proposed local tables [Design]

All tables live in `db_gfs_dashboard`, with the prefix `kitchen_`. Quinos identifiers are stored as `unsignedBigInteger` columns named `quinos_*_id`, with **no foreign key to Quinos**. Timestamps are stored twice where it matters: the **source** time (the Quinos terminal clock) and the **observed** time (the portal clock, WIB).

### 2.1 Configuration

> **As implemented in Phase 2** ([phase2-implementation.md](phase2-implementation.md)), migrations `2026_12_24_000001` and `2026_12_24_000002`:
>
> - `kitchen_stations`: `id`, `code` (unique, fixed once published), `name`, `description`, `kind`, `status` (`draft` / `active` / `inactive`), `sort_order`, `version` (optimistic lock), `created_by`, `updated_by`, `published_at`, `published_by`, timestamps. No `is_active`, grace or target columns (targets belong to Phase 3 work items).
> - `kitchen_station_printers`: as designed, plus `state` (`draft` / `applied` / `ended` / `discarded`), `end_pending`, `note`, `applied_by`, `ended_by`. `valid_from` is null while a draft. Foreign key `kitchen_station_printers_station_fk` (restrict). Indexes (`station_id`, `state`) and (`quinos_printer_id`, `valid_from`). No unique key: a nullable `valid_from` cannot carry one; duplicates are refused in the service.
> - New `kitchen_station_events`: `id`, `station_id`, `event`, `summary`, `details` (json), `actor_id`, `created_at`. Append-only station configuration history.
> - `kitchen_exception_findings.suggested_steps` (json, nullable).
> - Not created: `kitchen_station_categories`. `kitchen_no_preparation_rules` is unchanged from Phase 1A (no category rules).
> - Both `down()` methods refuse while the tables hold rows (or findings hold steps), so a rollback never deletes configuration or audit.

**`kitchen_stations`**: portal preparation stations.

`id`, `code` (unique), `name`, `kind` (`preparation` / `expo` / `pass`), `is_active`, `sort_order`, `grace_seconds` (nullable override), `ack_target_seconds`, `ready_target_seconds`, timestamps.

**`kitchen_station_printers`**: Quinos printer → portal station.

`id`, `station_id`, `quinos_printer_id`, `quinos_printer_name` (the exact name, including trailing spaces; binary compare), `role` (`prepare` / `expo` / `ignore` / `paper_expectation`: a paper printer whose items are expected at this station, used by the configuration check), `valid_from`, `valid_to` (nullable), `created_by`, timestamps. A printer may map to several stations, and a station may have several printers. The unique key is (`quinos_printer_id`, `station_id`, `valid_from`).

**`kitchen_printer_snapshots`**: observed printer configuration history.

`id`, `quinos_printer_id`, `name`, `active`, `kitchen_display`, `expo`, `order_no`, `path`, `socket`, `bumper_printer_id`, `config_hash`, `observed_from`, `observed_to` (null = current). A new row is written only when the hash changes. **This is the only "configuration at time of sending" evidence the portal can have**, and it covers only the period after the first snapshot.

**`kitchen_item_routing_snapshots`**: the same pattern for items.

`id`, `quinos_item_id`, `name`, `active`, `is_modifier`, `is_combo`, `printer1_id` … `printer6_id`, `prep_time`, `routing_hash`, `observed_from`, `observed_to`.

**`kitchen_terminal_snapshots`**: the same pattern for POS terminals (`tbl_stations`). It gives the **expected paper printers** shown on the investigation page.

`id`, `quinos_station_id`, `name` (exact, trailing spaces kept), `printer1_id` … `printer10_id`, `checker_printer_id`, `connect_all_printer`, `config_hash`, `observed_from`, `observed_to`.

**`kitchen_station_categories`**: optional category → station expectation for items with no printer. `id`, `station_id`, `quinos_category_id`, timestamps.

**`kitchen_no_preparation_rules`**: intentional exclusions (see [order-integrity.md](order-integrity.md), section 2.2).

`id`, `rule_type` (`item` / `category` / `description_prefix`), `value`, `reason`, `created_by`, `is_active`, timestamps.

### 2.2 Source snapshots

**`kitchen_source_orders`**

`id`, `quinos_kitchen_order_id` (unique), `quinos_sales_id_at_send`, `quinos_invoice_id`, `order_no`, `table_name_at_send`, `type`, `customer_name`, `pax`, `quinos_employee_id`, `source_created_at`, `source_bumped`, `source_bumped_at`, `presence` (`present` / `removed`), `first_seen_at`, `last_seen_at`, `removed_detected_at`, `row_hash`, timestamps.

**`kitchen_source_lines`**

`id`, `quinos_kitchen_order_line_id` (unique), `source_order_id`, `parent_source_line_id`, `description`, `modifiers_raw`, `quantity_sent`, `station_raw`, `printer_name_raw`, `sent_by`, `combo_title`, `idx`, `source_display_at`, `source_completed_at`, `quinos_completed_by_employee_id`, `presence`, `first_seen_at`, `last_seen_at`, `removed_detected_at`, `row_hash`, timestamps.

**`kitchen_sales_line_snapshots`**: every order and instruction line (types 1 and 4 and their children, including items with no KDS routing) on bills active since collection started. The Order Investigation page needs the whole bill, not only the KDS-routed lines. Payment lines (type 3) are not stored.

`id`, `quinos_sales_line_id` (unique), `quinos_sales_id` (current), `quinos_sales_id_first_seen`, `quinos_item_id`, `quinos_parent_id`, `type`, `description`, `quantity`, `void_quantity`, `void_reason`, `remark`, `ar_remark`, `terminal` (`createdAt`), `source_created_at`, `presence`, `first_seen_at`, `last_seen_at`, `row_hash`, timestamps.

**`kitchen_sales_line_history`**: append-only changes to a snapshot (quantity, `voidQuantity`, bill, presence).

`id`, `sales_line_snapshot_id`, `field`, `old_value`, `new_value`, `observed_at`.

**`kitchen_bill_snapshots`**: open-bill tracking and bill identity.

`id`, `quinos_sales_id` (unique), `table_name` (current), `table_name_first_seen`, `type`, `pax`, `opening_terminal` (`createdAt`), `source_opened_at` (`created`), `closed`, `void_check`, `void_reason`, `version`, `quinos_invoice_id`, `invoice_no` (after closing), `first_seen_at`, `last_seen_at`, `closed_seen_at`.

Phase 6C.1A (migration `2026_12_31_000001`, applied by hand; not yet applied to the local application database) adds:

- `source_business_date` (date, nullable): `DATE(tbl_sales.date)`, the Quinos business date. It is the field the portal's sales reports already group by (dashboard daily trend, Summary Sales, Daily Hour). It is never derived from `source_opened_at`, a send time or a closing time; `NULL` = not recorded.
- `business_date_seen_at` (datetime, nullable): when the collector first recorded the date, so an as-of report does not use a date the portal did not know yet.
- index `kitchen_bill_snapshots_business_date_index` (`source_business_date`), 42 characters.

There is no backfill. Existing rows stay `NULL` until the collector reads the bill again, which happens on every cycle for open bills. Later changes go to `kitchen_bill_history` (field `source_business_date`). A date that was known, cleared and set again is a change. Only the first value is first evidence. `down()` refuses while any date is recorded ([phase6c1a-implementation.md](phase6c1a-implementation.md), section 3).

**`kitchen_bill_history`**: append-only changes to a bill snapshot (table, type, pax, closed, void check, invoice id; Phase 6C.1A adds the Quinos business date).

`id`, `bill_snapshot_id`, `field`, `old_value`, `new_value`, `observed_at`, `activity_event_id` (nullable: the activity entry that explains it, for example `Change table from … to …`).

**`kitchen_bill_relations`**: links between bills, for transfers, merges and splits.

`id`, `from_quinos_sales_id`, `to_quinos_sales_id` (Quinos bill ids, each nullable: a transfer to a new bill or a table-only transfer names one end), `from_table`, `to_table`, `relation` (`transfer_full` / `transfer_partial` / `merge` / `split`), `sales_line_snapshot_id` (nullable), `evidence` (`activity_log` / `ar_remark` / `line_moved` / `inferred`), `activity_event_id`, `observed_at`. Phase 1 keys relations by the Quinos bill id rather than the snapshot id, because a relation can name a bill that has no snapshot yet ([phase1-implementation.md](phase1-implementation.md), section 4).

**`kitchen_activity_events`**: parsed activity-log rows of interest.

`id`, `quinos_activity_log_id` (unique), `event_type` (`transfer` / `change_table` / `reprint_order` / `reprint_receipt` / `print_checker` / `print_guest_check` / `void_before_done` / `printer_maintenance` / `backoffice_save` / `other`), `quinos_sales_id`, `target_sales_id` (parsed), `from_table`, `to_table`, `quantity`, `item_description` (parsed), `description_raw`, `terminal`, `quinos_employee_id`, `activity_type`, `source_at`, `observed_at`, `observed_late`. Print events are **requests**: Quinos records no print result ([exception-management.md](exception-management.md), section 6).

### 2.3 Linking and workflow

**`kitchen_line_links`**: kitchen line ↔ sales line.

`id`, `source_line_id`, `sales_line_snapshot_id`, `link_kind` (`item` / `remark` / `void` / `modifier`), `pass` (1–3; 0 for modifier coverage), `confidence` (`high` / `medium` / `low`), `match_group_id` (nullable), `interchangeable` (bool: another sales line of the group was equally close, so which one it is cannot be told), `quantity_matches` (bool), `criteria` (json: the criteria that held, and notes such as `outside_pass1_window` or `group_short`), `rule_version`, `time_delta_seconds`, `state` (`auto` / `confirmed` / `rejected`), `reviewed_by`, `reviewed_at`, timestamps. A kitchen line has at most one item, remark or void link whose state is not `rejected`; this is enforced in code, because MySQL has no partial unique index. Modifier links are additional.

**`kitchen_match_groups`**: duplicate-item groups ([exception-management.md](exception-management.md), section 3.3).

`id`, `quinos_sales_id`, `group_key` (quantity sign and exact description), `sales_line_count`, `kitchen_line_count`, `sales_quantity_total`, `kitchen_quantity_total`, `outcome` (`matched` / `short` / `surplus` / `quantity_differs`), `state` (`auto` / `confirmed` / `split_by_supervisor`), `reviewed_by`, `reviewed_at`, timestamps.

**`kitchen_work_items`**: one row per source line **per station**.

`id`, `source_line_id`, `station_id`, `routing_token` (the printer name that matched), `description`, `modifiers`, `quantity_sent`, `quantity_effective`, `status` (see [workflow-and-statuses.md](workflow-and-statuses.md)), `status_changed_at`, `source_status`, `acknowledged_at`, `acknowledged_by`, `preparing_at`, `ready_at`, `collected_at`, `served_at`, `cancelled_at`, `cancel_reason`, `needs_review` (bool), `version` (optimistic lock), timestamps. The unique key is (`source_line_id`, `station_id`).

**`kitchen_work_item_events`**: append-only history.

`id`, `work_item_id`, `from_status`, `to_status`, `actor_type` (`staff` / `collector` / `system`), `staff_user_id`, `reason`, `details` (json), `created_at`. Nothing is updated or deleted in this table.

> **As implemented in Phase 3** ([phase3-implementation.md](phase3-implementation.md)), migration `2026_12_25_000002`:
>
> - `kitchen_work_items`: `source_line_id`, `source_order_id`, `station_key` (station id, or 0 = unassigned queue), `station_id`, `printer_ids` (json), `assignment` (`mapped` / `unassigned`), `routing_status`, `routing_class`, `routing_note`, `eligible_at` (display eligibility, portal clock), `timing_basis` (`observed` / `scheduled` / `outside_coverage` / `unavailable`), `prep_delay_seconds`, `status` (`pending` / `acknowledged`), `acknowledged_at`, `acknowledged_by`, timestamps. Unique (`source_line_id`, `station_key`) as `kitchen_work_items_line_station_unique`; indexes (`station_key`, `status`, `eligible_at`) and (`status`, `eligible_at`). Description, modifiers and quantities are read from the source snapshots, not copied; cancellation is derived, not stored.
> - `kitchen_work_item_events`: `work_item_id`, `event` (`acknowledged`), `station_id`, `actor_id`, `request_id` (idempotency key), `source_snapshot` (json: the kitchen line as acted on), `details`, `created_at`. Append-only.
> - `kitchen_settings` (`scope` `system`/`station`, `scope_id`, `key`, `value`, `updated_by`; unique scope+id+key) and `kitchen_setting_changes` (old/new value, reason, actor, append-only): monitor thresholds, refresh and the configuration freshness windows.
> - `kitchen_station_staff`: station ↔ staff assignments for the station view (`active`, `assigned_by`, `removed_by`, `removed_at`); never deleted.
> - Migration `2026_12_25_000001` adds `kitchen_no_preparation_rules.effect` (`exclude` / `include` item override).
> - Both `down()` methods refuse while supervisor data exists (acknowledgements, settings, staff assignments, category rules or overrides).
>
> **As implemented in Phase 4** ([phase4-implementation.md](phase4-implementation.md), section 11), migrations `2026_12_26_000001` and `2026_12_26_000002`:
>
> - `kitchen_category_snapshots` (new): `quinos_category_id`, `code`, `name`, `config_hash`, `observed_from`, `observed_to`. Versioned like the other configuration snapshots, so exclusion rules can show category names.
> - `kitchen_work_items` gains `qty_started`, `qty_ready` (decimal 12,3, default 0), `qty_active_seen`, `src_quantity_seen`, `src_void_seen` (the source quantities at the last reconciliation), `screen_seen_at` / `screen_seen_by` (first screen receipt), `prep_started_at` / `prep_started_by`, `first_ready_at`, `ready_at` / `ready_by`, `cancel_notice` (`automatic` / `required` / `acknowledged`), `cancel_observed_at`, `cancel_notice_qty`, `cancel_ack_at` / `cancel_ack_by`, `needs_review`, `review_reason`, `source_note`. `status` adds `preparing` and `ready`. New indexes (`station_key`, `ready_at`) and (`eligible_at`).
> - `kitchen_work_item_events` gains `actor_type` (`staff` / `system` / `screen`), `from_status`, `to_status`, `quantity`, `source_version`, `reason`, `corrects_event_id`, and unique (`work_item_id`, `request_id`) as `kitchen_work_item_events_item_request_unique`. Still append-only; corrections add rows.
> - Every new column is nullable or defaults to 0, so existing acknowledgements are unchanged. `up()` refuses if existing events repeat a request id. `down()` refuses while any progress, cancellation notice, review, screen receipt or Phase 4 event exists. The longest new identifier is 44 characters.

> **As implemented in Phase 5** ([phase5-implementation.md](phase5-implementation.md), section 9), migration `2026_12_27_000001`:
>
> - `kitchen_recovery_cases`: one per send × station (unique `source_order_id`, `station_key`), reference `RCV-000001`, attempt count, version.
> - `kitchen_recovery_attempts`: reference `RCV-000001-01`, unique `request_id`, method (`portal_ticket` / `quinos_reprint`), status, reason, repeat link, review reasons, evidence hash and summary, authorised hash, frozen `document` (JSON), paper width, destination station, optional exception and Quinos activity links, every actor and time, `version`.
> - `kitchen_recovery_attempt_lines`: the lines as requested (role, sent, active, started, ready, status at request).
> - `kitchen_recovery_events`: append-only history with `evidence_class` (`system_observed`, `inferred`, `human_reported`, `decision`), unique (`attempt_id`, `request_id`).
> - The longest identifier is 46 characters. `down()` refuses while any recovery row exists.

> **As implemented in Phase 5A** ([phase5a-integration-acceptance.md](phase5a-integration-acceptance.md), section 13.1), migration `2026_12_28_000001`: `kitchen_work_items` gains `workflow_mode` (`preparation` / `acknowledgement`) and `workflow_mode_basis`, recorded when the work item is created.

> **As implemented in Phase 6A** ([phase6a-implementation.md](phase6a-implementation.md), section 9), migration `2026_12_29_000001`:
>
> - `kitchen_work_items` gains the Expo coordination policy in force when the work was created: `coord_role` (`requirement` / `observer`), `release_mode` (`together` / `independent`), `ack_completes` (bool) and `coordination_basis` (`configured_at_creation`; null on older work). All nullable, no backfill, no index; the longest new identifier is 18 characters.
> - **No Expo status is stored.** Readiness and coordination groups are derived at read time from the work items, so they cannot drift from station progress.
> - `down()` refuses while recorded policies exist.

> **As implemented in Phase 6B** ([phase6b-implementation.md](phase6b-implementation.md), section 10), migration `2026_12_30_000001`:
>
> - `kitchen_work_items` gains `service_mode` (`full` / `direct` / `takeaway`) and `service_basis` (`configured_at_creation`; null on older work), recorded when the work is created.
> - `kitchen_service_lines`: one per logical item (unique `source_line_id`), with `source_order_id`, `quinos_sales_id_at_send`, the workflow and its basis, `workflow_version`, decimal(10,3) counters `qty_collected`, `qty_served`, `qty_direct`, `qty_returned`, `qty_released`, `qty_withdrawn`, `qty_settled_excess`, `needs_review`, `review_reason`, `first_collected_at`, `last_event_at` and `version`.
> - `kitchen_service_events`: append-only, one per item per action: event, quantity, actor and handler staff ids, handler basis, stations, send and bill at send and at the action, tables at send and at the action, workflow and source versions, `request_id`, reason, `corrects_event_id`, `details` (json). Unique (`service_line_id`, `request_id`).
> - Holdings per person are replayed from the events, not stored. The longest identifier is 51 characters. `down()` refuses while any service event or recorded service workflow exists.

> **Proposed in Phase 6C.1A** ([phase6c1a-implementation.md](phase6c1a-implementation.md), section 6), migration `2026_12_31_000002`, **not applied to the local application database**:
>
> - Four single-column indexes on `kitchen_work_items`: `kitchen_work_items_acknowledged_at_index`, `kitchen_work_items_prep_started_at_index`, `kitchen_work_items_first_ready_at_index` and `kitchen_work_items_ready_at_index` (at most 40 characters).
> - They serve the analytics activity counts by event time (A1–A4), which otherwise scan the table. `(station_key, ready_at)` cannot serve a range on `ready_at` alone.
> - Measured on SQLite with 325,871 rows: each count 340 → 17 ms for 30 days; about 9 MB per index; +15 µs per insert.
> - Guarded by `KitchenMigrationGuard`. `down()` drops the four indexes; no data is involved.

### 2.4 Exceptions and incidents

These tables serve the Exception Management Centre. Rules: [exception-management.md](exception-management.md), section 7.

**`kitchen_exceptions`**: one row per real problem, whether detected by the system or reported by staff.

`id`, `origin` (`integrity_check` / `workflow` / `collector` / `manual`), `check_type` (`configuration` / `transaction` / `routing` / `workflow` / `coverage` / `incident`), `code` (for example `TXN_EXPECTED_NOT_OBSERVED`, or `INCIDENT_MISSING_ITEM`), `severity`, `fingerprint` (unique; a manual incident gets a generated one), `title`, `status` (`open` / `investigating` / `confirmed` / `rejected` / `resolved` / `auto_cleared`), `parent_exception_id` (cause or burst grouping), `merged_into_id`, `assigned_to` (staff user), `observation_count`, `first_observed_at`, `last_observed_at`, `recurred_at`, `auto_cleared_at`, `resolution_code`, `resolution_note`, `decided_by`, `decided_at`, `incident_category`, `incident_from`, `incident_to`, `reported_by`, `reported_at`, `description`, timestamps.

**`kitchen_exception_subjects`**: what an exception is about. An exception can have many subjects.

`id`, `exception_id`, `subject_type` (`bill` / `sales_line` / `source_line` / `source_order` / `work_item` / `item` / `printer` / `station` / `terminal` / `match_group`), `subject_id` (local id, or the Quinos id for items, printers and terminals), `role` (`primary` / `related`), `linked_by` (`system` / staff user), `created_at`.

**`kitchen_exception_observations`**: repeated detections of the same fingerprint. They are grouped, never duplicated as exceptions.

`id`, `exception_id`, `collector_run_id` (nullable), `observed_at`, `details_hash`, `details` (json, only when the hash changes).

**`kitchen_exception_findings`**: diagnostic findings, each with its evidence class and source ([exception-management.md](exception-management.md), section 4).

`id`, `exception_id` (nullable: findings can also belong to an investigation view only), `bill_snapshot_id`, `finding_code`, `summary`, `evidence_class` (`confirmed` / `inferred` / `uncertain` / `outside_coverage` / `unavailable`), `source_kind` (`quinos_snapshot` / `quinos_live_lookup` / `portal_record` / `rule` / `staff_statement` / `printer_monitor`), `source_table`, `source_id`, `snapshot_id`, `source_at`, `source_terminal`, `observed_at`, `rule_code`, `rule_version`, `statement_by`, `created_at`. Append-only. A superseded finding is marked with `superseded_by_id`, not deleted.

**`kitchen_exception_notes`**: append-only investigation notes.

`id`, `exception_id`, `author_id`, `body`, `corrects_note_id` (nullable), `created_at`.

**`kitchen_exception_events`**: full audit history of an exception.

`id`, `exception_id`, `event` (`created` / `observed_again` / `status_changed` / `assigned` / `note_added` / `subject_linked` / `subject_unlinked` / `merged` / `split` / `recurred` / `auto_cleared` / `reopened`), `from_value`, `to_value`, `reason`, `actor_type` (`staff` / `system`), `actor_id`, `created_at`. Decisions are also written to `staff_audit_logs`.

**As implemented in Phase 1A** ([phase1a-implementation.md](phase1a-implementation.md)), migration `2026_12_23_000001`:

- `kitchen_exceptions` adds:
  - `reference` (`KEX-000123` / `KIN-000045`);
  - `condition_cleared_at`, `recurrence_count` and `recurrence_reviewed`;
  - `quinos_sales_id`, `station`, `terminal` and `subject_at` (for filters);
  - `incident_bill_ref`, `incident_table_ref` and `incident_item_ref`;
  - `details` (json) and `version` (optimistic lock for staff actions).

  The incident description is not a column. It is stored as a `STAFF_STATEMENT` finding, so the statement stays apart from verified evidence.
- `kitchen_exception_findings` uses `quinos_sales_id` in place of `bill_snapshot_id` / `snapshot_id`.
- `kitchen_exception_subjects` adds `linked_by_staff_id`.
- `kitchen_exception_observations` uses `check_run` (the check run's id) in place of `collector_run_id`.
- New table `kitchen_incident_suggestions`: `exception_id`, `subject_type`, `subject_id`, `label`, `reason`, `evidence_class`, `state` (`suggested` / `accepted` / `rejected`), `decided_by`, `decided_at`. Unique per exception and subject.
- New table `kitchen_no_preparation_rules`: `match_type` (`item_id` / `description_prefix`), `match_value`, `reason`, `active`, `created_by`, `deactivated_by`, `deactivated_at`.
- New table `kitchen_staff_observations` (Phase 6E.4B.1, migration `2027_01_03_000001`): `request_id` (unique), `quinos_sales_id`, `exception_id`, `source_order_id`, `quinos_kitchen_order_id`, `station_id`, `station_label`, `sales_line_snapshot_id`, `item_label`, `kind`, `note` (500), `context` (`exception` / `incident` / `investigation`), `evidence_class` (always `human_reported`), `recorded_by`, `recorded_at`. Append-only; indexed by bill and by exception. Staff statements, never technical findings ([phase6e4b1-incident-memory.md](phase6e4b1-incident-memory.md), 4.5).
- Not created yet: `kitchen_live_lookups` (no live lookup exists).

### 2.5 Monitoring coverage and clocks

**`kitchen_coverage_periods`**: when each stream was monitored successfully ([exception-management.md](exception-management.md), section 10).

`id`, `stream`, `covered_from`, `covered_to` (null = ongoing), `ended_reason` (`collector_disabled` / `quinos_unreachable` / `deploy` / `lag_exceeded` / `unknown`), timestamps. Gaps are the spaces between rows.

**`kitchen_terminal_clocks`**: known clock discrepancies per POS terminal ([exception-management.md](exception-management.md), section 5.3).

`id`, `terminal` (exact name), `method` (`collector_bound` / `operator_check` / `db_server`), `offset_min_seconds`, `offset_max_seconds`, `sample_count`, `measured_by` (staff, for operator checks), `measured_at`, `valid_from`, `valid_to`, timestamps.

### 2.6 Collector and recovery

**`kitchen_collector_state`**: one row per stream.

`stream` (PK: `kitchen_orders`, `kitchen_lines`, `sales_lines`, `activity_logs`, `config`), `watermark_id`, `last_success_at`, `last_attempt_at`, `consecutive_failures`, `backoff_until`, `last_error_code`.

**`kitchen_collector_runs`**

`id`, `started_at`, `finished_at`, `status` (`ok` / `partial` / `failed` / `skipped_locked`), `mode` (`fast` / `slow`), `queries`, `rows_read` (json per table), `duration_ms`, `lag_seconds`, `db_clock_offset_seconds`, `error_code`, `error_message` (short, never a stack trace).

**`kitchen_live_lookups`**: audit of bounded live Quinos lookups ([exception-management.md](exception-management.md), section 9.2).

`id`, `requested_by`, `quinos_sales_id`, `reason`, `queries`, `duration_ms`, `status`, `created_at`.

**`kitchen_reprint_requests`**

`id`, `work_item_id` (nullable), `source_order_id`, `station_id`, `exception_id` (nullable: the exception that led to it), `requested_by`, `reason_code`, `reason_text`, `confirmed_at`, `channel` (`browser` / `escpos`), `printer_station_id` (existing `printer_stations`), `copy_number`, `ticket_snapshot` (text), `status` (`requested` / `sent` / `failed` / `cancelled`), `sent_at`, `error_message`, timestamps. `sent` means the portal handed the ticket to the browser print dialog or the printer socket. It does **not** mean that paper came out. The table is append-only apart from `status`, and every change is also written to `staff_audit_logs`.

**Future, not designed:** `kitchen_printer_monitor_events` for the optional Windows Printer Monitor ([exception-management.md](exception-management.md), section 11).

### 2.7 Indexes for historical search (app DB)

The Order Investigation page searches local tables only. Proposed indexes:

- `kitchen_bill_snapshots`: (`source_opened_at`), (`table_name`), (`table_name_first_seen`), (`invoice_no`)
- `kitchen_bill_history`: (`field`, `new_value`) and (`field`, `old_value`), for "which bill was ever on table B07"
- `kitchen_sales_line_snapshots`: (`quinos_sales_id`), (`quinos_sales_id_first_seen`), (`quinos_item_id`, `source_created_at`), (`terminal`, `source_created_at`), (`description`)
- `kitchen_source_orders`: (`quinos_sales_id_at_send`), (`order_no`), (`source_created_at`)
- `kitchen_source_lines`: (`source_order_id`), (`description`)
- `kitchen_activity_events`: (`quinos_sales_id`, `source_at`), (`event_type`, `source_at`)
- `kitchen_exceptions`: (`status`, `last_observed_at`), (`assigned_to`, `status`), (`code`, `status`)
- `kitchen_exception_subjects`: (`subject_type`, `subject_id`)

These indexes are created only in the **application** database. Quinos indexes are never changed.

**As implemented:**

- Phase 1 already created the per-bill and per-order indexes.
- Migration `2026_12_23_000002` adds:
  - sales lines: (`source_created_at`), (`quinos_employee_id`, `source_created_at`);
  - kitchen lines: (`source_created_at`), (`sent_by`, `source_created_at`);
  - kitchen orders: (`table_name_at_send`), (`quinos_invoice_id`);
  - activity events: (`target_sales_id`), (`source_at`);
  - bills: (`opening_terminal`, `source_opened_at`);
  - coverage periods: (`stream`, `covered_to`).
- `kitchen_exceptions` also has (`origin`, `status`), (`station`, `subject_at`), (`terminal`, `subject_at`), (`subject_at`) and (`code`, `first_observed_at`).
- Item and table searches are bounded by date range, so `description` and `table_name` need no separate index.

### 2.8 Retention

Source snapshots, history, events, exceptions, findings, notes and reprints are kept for at least 400 days. Collector runs are kept for 30 days and then aggregated, while coverage periods are kept for as long as the snapshots they describe. Nothing is deleted because Quinos deleted it.

Phase 1A measures growth (`php artisan kitchen:storage`, also on System Health) and projects it to 400 days. Pruning is **not implemented**; it needs a separate decision once real growth has been measured.

**Phase 3:** retention stays provisional at 400 days and nothing is pruned. System Health also measures the work item, work item event and setting change tables, and states what any later pruning must keep regardless of age: unresolved exception and open incident evidence, configuration history, and supervisor decisions, notes and acknowledgements ([phase3-implementation.md](phase3-implementation.md), section 1.3).

---

## 3. ER diagram [Design]

The diagram is split in two for readability. Collector state, runs, live lookups, `kitchen_no_preparation_rules` and `kitchen_station_categories` (which belongs to `kitchen_stations`) are omitted.

### 3.1 Source snapshots, routing and workflow

```mermaid
erDiagram
    kitchen_stations ||--o{ kitchen_station_printers : "mapped from"
    kitchen_printer_snapshots }o--|| kitchen_station_printers : "quinos_printer_id"
    kitchen_item_routing_snapshots }o--o{ kitchen_printer_snapshots : "printer1..6_id"
    kitchen_terminal_snapshots }o--o{ kitchen_printer_snapshots : "printer1..10_id"

    kitchen_bill_snapshots ||--o{ kitchen_bill_history : changes
    kitchen_bill_snapshots ||--o{ kitchen_bill_relations : "from / to"
    kitchen_bill_snapshots ||--o{ kitchen_sales_line_snapshots : "current bill"
    kitchen_sales_line_snapshots ||--o{ kitchen_sales_line_history : changes
    kitchen_activity_events }o--o| kitchen_bill_snapshots : "salesId"
    kitchen_activity_events |o--o{ kitchen_bill_relations : explains

    kitchen_source_orders ||--|{ kitchen_source_lines : contains
    kitchen_source_lines ||--o{ kitchen_source_lines : parent
    kitchen_source_lines ||--o{ kitchen_line_links : "linked by"
    kitchen_sales_line_snapshots ||--o{ kitchen_line_links : "linked to"
    kitchen_match_groups |o--o{ kitchen_line_links : groups
    kitchen_bill_snapshots ||--o{ kitchen_match_groups : "duplicate items"

    kitchen_source_lines ||--o{ kitchen_work_items : "one per station"
    kitchen_stations ||--o{ kitchen_work_items : "works on"
    kitchen_work_items ||--o{ kitchen_work_item_events : history
    kitchen_work_items ||--o{ kitchen_reprint_requests : "recovery copies"

    kitchen_bill_snapshots {
        bigint id PK
        bigint quinos_sales_id UK
        string table_name
        string table_name_first_seen
        string opening_terminal
        int version
        date source_business_date "6C.1A, nullable"
        datetime business_date_seen_at "6C.1A, nullable"
    }
    kitchen_sales_line_snapshots {
        bigint id PK
        bigint quinos_sales_line_id UK
        bigint quinos_sales_id
        bigint quinos_sales_id_first_seen
        string terminal
        double quantity
        double void_quantity
    }
    kitchen_source_orders {
        bigint id PK
        bigint quinos_kitchen_order_id UK
        bigint quinos_sales_id_at_send
        string table_name_at_send
        string presence
    }
    kitchen_source_lines {
        bigint id PK
        bigint quinos_kitchen_order_line_id UK
        bigint source_order_id FK
        string station_raw
        double quantity_sent
        string presence
    }
    kitchen_line_links {
        bigint id PK
        bigint source_line_id FK
        bigint sales_line_snapshot_id FK
        bigint match_group_id FK
        string confidence
        bool interchangeable
        string state
    }
    kitchen_match_groups {
        bigint id PK
        bigint quinos_sales_id
        string group_key
        string outcome
        string state
    }
    kitchen_bill_relations {
        bigint id PK
        bigint from_quinos_sales_id
        bigint to_quinos_sales_id
        string relation
        string evidence
    }
    kitchen_work_items {
        bigint id PK
        bigint source_line_id FK
        bigint station_id FK
        string status
        string source_status
        double quantity_effective
    }
```

### 3.2 Exception Management and investigation

```mermaid
erDiagram
    kitchen_exceptions ||--o{ kitchen_exception_subjects : "is about"
    kitchen_exceptions ||--o{ kitchen_exception_observations : "observed"
    kitchen_exceptions ||--o{ kitchen_exception_findings : evidence
    kitchen_exceptions ||--o{ kitchen_exception_notes : notes
    kitchen_exceptions ||--o{ kitchen_exception_events : audit
    kitchen_exceptions |o--o{ kitchen_exceptions : "parent / merged"
    kitchen_exceptions |o--o{ kitchen_reprint_requests : "led to"
    kitchen_collector_runs |o--o{ kitchen_exception_observations : "detected in"

    kitchen_exception_subjects }o--o| kitchen_bill_snapshots : bill
    kitchen_exception_subjects }o--o| kitchen_sales_line_snapshots : sales_line
    kitchen_exception_subjects }o--o| kitchen_source_lines : source_line
    kitchen_exception_subjects }o--o| kitchen_work_items : work_item
    kitchen_exception_subjects }o--o| kitchen_match_groups : match_group
    kitchen_exception_subjects }o--o| kitchen_stations : station

    kitchen_exception_findings }o--o| kitchen_bill_snapshots : "for bill"
    kitchen_terminal_clocks }o--o{ kitchen_exception_findings : "corrects source_at"
    kitchen_coverage_periods }o--o{ kitchen_exception_findings : "coverage class"

    kitchen_exceptions {
        bigint id PK
        string origin
        string code
        string fingerprint UK
        string status
        bigint parent_exception_id FK
        bigint assigned_to
        int observation_count
        datetime last_observed_at
        datetime recurred_at
        string resolution_code
    }
    kitchen_exception_subjects {
        bigint id PK
        bigint exception_id FK
        string subject_type
        bigint subject_id
        string role
    }
    kitchen_exception_observations {
        bigint id PK
        bigint exception_id FK
        bigint collector_run_id FK
        datetime observed_at
    }
    kitchen_exception_findings {
        bigint id PK
        bigint exception_id FK
        string evidence_class
        string source_kind
        string source_table
        bigint source_id
        datetime source_at
        string source_terminal
        datetime observed_at
        string rule_code
    }
    kitchen_exception_notes {
        bigint id PK
        bigint exception_id FK
        bigint author_id
        bigint corrects_note_id
    }
    kitchen_exception_events {
        bigint id PK
        bigint exception_id FK
        string event
        string actor_type
        bigint actor_id
    }
    kitchen_coverage_periods {
        bigint id PK
        string stream
        datetime covered_from
        datetime covered_to
    }
    kitchen_terminal_clocks {
        bigint id PK
        string terminal
        string method
        int offset_min_seconds
        int offset_max_seconds
    }
```

---

## 4. Character set

Production Quinos text is latin1 **[Prod?]**. Values are read through `reports_mysql` with the existing `DB_REPORTS_*` compatibility settings and stored in utf8mb4 locally. Comparisons of printer and station names are made **in PHP on the bytes as received**, never in SQL with a cross-charset join. See [performance-and-safety.md](performance-and-safety.md), section 5.
