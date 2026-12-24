# Quinos integration: how kitchen records behave

Status: **Phase 0, verified by reading.** Markers ([Code], [Local], [Prod?]) are defined in [architecture.md](architecture.md#1-evidence-markers).

The Quinos installation (`F:\aab\Quinos 7 2020\Quinos 7 2026`) was used only as a read-only reference. Classes were copied out of `Quinos7.jar` and disassembled. Nothing in the installation was modified or run. Quinos 7 is a Java Swing application (Spring 2.5, Hibernate 3; main class `quinos.Main`).

---

## 1. Two kitchen subsystems

| Subsystem | Tables | Entry point | State |
|---|---|---|---|
| **Kitchen orders** (KDS) | `tbl_kitchen_orders`, `tbl_kitchen_order_lines` | `KitchenOrderService` | **In use.** 347 orders / 348 lines locally. **[Local]** |
| Old kitchen | `tbl_kitchen`, `tbl_kitchen_lines` | `KitchenService`, launcher mode `kitchen` (`kitchen.bat`) | 0 rows locally **[Local]**. Uses the item-level `tbl_items.kitchenDisplay` flag, which is 0 for every item **[Local]**. `Update/Clear_transaction_data.sql` empties these two tables. |

Everything below concerns the kitchen-order subsystem.

### 1.1 Launcher modes [Code]

| Mode | Main / frame | Behaviour |
|---|---|---|
| `kds` (`kds.bat`) | `KitchenOrderMain` / `KitchenOrderFrame` | Order screen for one printer. `refresh(station)` loads lines whose station **equals** the name (exact) and `completed IS NULL`. |
| `kds-station` | `KitchenStationMain` / `KitchenStationFrame` | Station screen. On start it calls `deleteBumped()` (section 6). `refreshKitchenStation(name)` loads every line with `completed IS NULL` and keeps those whose `station` **contains** the name: a **substring** match done in Java. |
| `kds-expo` (`quinoskds.bat`) | `KitchenExpoFrame` | Expo screen: bumps whole orders. |
| `kds-order-no` | `CustomerOrderNoMain` | Customer order-number display (receives "prepare" / "serving" messages). |

`config/properties.txt` sets `kitchen.host=localhost` and `kitchen.port=3000` and points at `db_gundaling`. Its credentials are deliberately not reproduced here.

---

## 2. Creation: `SalesService.save` → `KitchenOrderService.send`

### 2.1 Order of operations [Code]

`SalesService.save(Sales, Employee, boolean, boolean)` (also reached from `closeByApi`) does the following, in this order:

1. It collects the **new** lines: id null or 0, and type 1 (order) or type 4 (instruction).
2. It saves the bill (`DomainServiceImpl.save`) and the stock consumption.
3. It calls `KitchenOrderService.send(sales, newLines, employee)`.
4. It prints paper. The checker printer (section or terminal) and terminal printers 1–10 are handled by `OrderPrinterService.print`, with a connect-all-printers variant.

The paper step does not depend on kitchen records. **However, the `send` call at step 3 is not inside a try block**, while the later paper calls are. An exception inside `send` (for example a database error while saving the kitchen order) would therefore abort `save` before any paper is printed. The UDP broadcast inside `send` has its own handler: network errors are only logged. Spring's transaction boundaries were not verified, so whether such an exception would also roll back the bill save is unknown. **[Code], transaction scope [Prod?]**

### 2.2 What `send` writes [Code]

One `KitchenOrder` per send (per save of new lines):

| Field | Value |
|---|---|
| `salesId` | The bill's id **at send time** (`tbl_sales.id`). Not a foreign key. |
| `invoice_id` | The bill's invoice, usually **null** at send time. 297 of 347 local orders have it null. **[Local]** |
| `customerName`, `type`, `tableName`, `pax` | Copied from the bill at send time. They are **not updated** later (table changes, section 5). |
| `employee_id` | The sender. |
| `orderNo` | From the receipt order-number counter, when greater than 0. |
| `created` | Now (the sending terminal's clock). |
| `bumped`, `bumpedTime` | `true` and now **immediately** when no expo printer is configured (static `noexpo`). Otherwise `false`. |
| `station` | Empty on every local order. **[Local]** |

One `KitchenOrderLine` per new sales line whose `getKDSPrinters()` list is non-empty:

| Field | Value |
|---|---|
| (KDS printers) | Item **Printer 1–4** where `printer.kitchenDisplay = 1`. Slots 5–6 are ignored for KDS (paper uses 1–6). The printer's **`active` flag is not checked**. |
| `station`, `printerName` | The KDS printer names **concatenated with no separator**, for example `asian printerKITCHEN PRINTER`. |
| `description` | `salesLine.description` |
| `quantity` | `salesLine.getQuantityAfterVoid()` = `quantity − voidQuantity` at send time |
| `modifiers` | `Sales.getModifierSummary`: child line descriptions joined with `\|`, for example `Steak Condiment\|~ Rare\|- Mushroom` |
| `comboTitle` | true when the item is a combo or a modifier |
| `parent_id` | Set for child lines (self-reference) |
| `sentBy` | The line's employee name |
| `display` | Now, or now + item `prepTime`. All `prepTime` = 0 locally, so `display = created` on every line. **[Local]** |
| `completed`, `employee_id` | Null until bumped |
| `tableName`, `customerName`, `orderNo`, `type` | Copied from the order |
| `idx` | 0–1 locally **[Local]** |

The **sales-line id is not stored**: the entity has a `salesLine` field, but it is not mapped to a column. **[Code] [Local]**

A non-empty line **remark** becomes an extra kitchen line whose description is the remark text. **[Code]** The order is saved only if it has at least one line. **[Code]**

After saving, `send` broadcasts a UDP datagram `{quinos:'pos'}` to each KDS printer's `path` host on port `socket`. Order-number screens receive JSON "prepare" / "serving" messages instead. Screens then re-read the database. **[Code]**

### 2.3 Local evidence [Local]

| Fact | Value |
|---|---|
| KDS printers | One: id 17 `asian printer` (`active=0`, `kitchenDisplay=1`, `expo=1`, `orderNo=1`, `labelPrinter=1`, path `DESKTOP-5II0SE4`, socket 3000, bumper printer = 1 `KITCHEN PRINTER`) |
| Is printer 17 in any terminal's printer 1–10 list? | No: it produces no paper |
| Kitchen data | 2026-10-15 14:49:06 → 2026-12-07. 347 orders (346 open, 1 bumped), 348 lines (0 completed) |
| Lines | 313 of 348 are "Take Away Food" (item 101). 12 have modifiers. None has a negative quantity. |
| Order types | DINE IN 327, TAKE AWAY 20 |
| Lines still reaching KDS while `active=0` | Yes, until 2026-12-07. This is consistent with `active` not being checked. (When printer 17 became inactive is unknown.) |
| First test | Bill 182948, 2026-10-15, voided with reason "test system kitchen display". Its line "Gundaling Farm Steak" (item 28) is no longer routed to KDS: evidence that the routing has changed since. |
| `OPEN : printerMaintenance` in the activity log | 2026-10-15 14:16 and 15:14, 2026-11-08 00:05 (terminal `DESKTOP-5II0SE4`). These line up with the KDS test and later configuration changes. |

---

## 3. Updates on the kitchen screens [Code]

| Action | Effect |
|---|---|
| Bump line | `completed = now`, `employee_id` = bumper; save; broadcast |
| Recall line | `completed = null` |
| Bump order (expo) | `bumped = true`, `bumpedTime = now`; broadcast "serving" with the order number |
| Recall order | `bumped = false` |
| Bumper print | Prints the bumped order to the printer's `bumperPrinter_id` |

Quinos never changes a kitchen line's quantity, description or modifiers after creation. **[Code]**: no such update path was found in `KitchenOrderService`.

---

## 4. Voids

### 4.1 Item void of a saved line: `SalesService.voidOrder(sales, line, reason, qty, employee)` [Code]

1. It raises the original line's `voidQuantity` by `qty`.
2. It creates a **new sales line** (type 1) with the same description and parent, a **negative quantity** and `voidReason`.
3. It voids the saved modifier children with a positive quantity after void, in the same way: the full quantity for combo-detail children, otherwise `qty`.
4. It calls `save(...)`, which treats the negative line as a new line, so **`send` creates a new kitchen order containing a negative-quantity line** for routed items.

The original kitchen line is **not changed**: its quantity stays as sent.

**Local evidence:** no item voids since September 2026, before KDS activation, and no negative kitchen lines. **The negative kitchen line has not been observed. [Prod?]** Void history (type 1 lines with a void reason): May 4, June 2, July 3 (one partial), August 1, September–December 0. **[Local]**

### 4.2 Whole-bill void ("void check") [Code] [Local]

This sets `tbl_sales.voidCheck = 1` and `voidReason`. It adds **no** negative lines, and the kitchen order is **untouched**. Example: bill 182948, the KDS test.

### 4.3 Removing an unsaved line: `OrderController.doVoid` [Code]

For a line that was never saved, Quinos removes it from the in-memory bill (`Sales.removeSalesLine`). It then writes a `tbl_void_orders` row (date, description, employee name, modifier bit, quantity, `station` = terminal computer name, invoice null) and an activity-log entry "Void before done …".

**It never calls the kitchen service**, because the line was never sent. A user study (`quinos7_order_and_support_controllers_study.pdf`) says doVoid "cancels the pending kitchen order line". **This was not confirmed in the bytecode.** The local `tbl_void_orders` holds 73,906 rows since 2020 (about 300–600 a month, invoice always null). **[Local]** These are POS-only removals: context, never "unsent orders".

---

## 5. Bill operations that move lines [Code] [Local]

| Operation | Effect on sales lines | Effect on kitchen records |
|---|---|---|
| **Transfer item, full quantity** (`transferOrder` → `Sales.transfer`) | The **same line (same id)** moves to the target bill. `sales_id` changes and `arRemark` is set to `TRNS FROM <table> by <employee>`. Its children move with it. | None. `salesId` / `tableName` keep the **original** bill and table. |
| **Transfer item, partial quantity** | The original line's quantity is reduced, and a **new line (new id)** is created on the target bill with `arRemark` / `department` `Trans from TBL <table>-<type> by <employee>`. Children are copied with `Transfer from TBL …`. | None |

**Employee names in these remarks (Phase 6D reliability P8).** The `by <employee>` part is an employee name. Kitchen Operations never shows it on ordinary pages, feeds or exports: `App\Services\Kitchen\Privacy\QuinosText` rebuilds the description from the recognised template (movement type, table, order type) and withholds text it does not recognise; the stored snapshot keeps the original for `kitchen.investigation.raw` (audited). A transfer remark in `department` is "Department unavailable", never a department. `SAVE / UPDATE:` activity rows are also written for employee records, so only labels of observed printers and items are shown. Formats and counts: [phase6d-privacy-p8.md](phase6d-privacy-p8.md), section 2.
| **Merge check** (`mergeCheck` → `Sales.merge`) | Lines are added to the target bill, and the source bill's line list is cleared. | None |
| **Split check** (`createSalesBySplit`) | A new bill is created from the selected lines. | None (not traced line by line) |
| **Change table** (`changeTable`) | Changes the bill's table. Prints a change-table notice on paper (`printChangeTable`). | None: the kitchen record keeps the old table. |

Activity-log evidence **[Local]**:

- `Transfer 1  Carnivore Pizza to  SalesID 185028 from  SalesID 185006` (type 2, terminal order3).
- `Change table from Balkon B07 to Balkon B05`.
- 834 lines carry `TRNS FROM…`, 25 carry `Trans from…` and 13 carry `Transfer from…` since bill 182000.
- Bill 185028 holds lines 1399454 and 1399456, transferred with `TRNS FROM Balkon B07 by Widya`.

Consequences for the portal:

- `tbl_kitchen_orders.salesId` is "the bill at send time". The current bill must be found by following the sales line.
- Display the **current** table from `tbl_sales`, with the sent table kept as history.
- Bill 184182 has a kitchen line created at 12:13:12 but its only sales line was created at 12:51:51. So sales-line rows or timestamps can be replaced by bill operations not fully traced here. Matching must tolerate it (see [order-integrity.md](order-integrity.md)).

---

## 6. Removal: `KitchenOrderService.deleteBumped()` [Code]

`KitchenStationFrame` calls this method on start. With `from` = now − 7 days, it runs:

1. `UPDATE … SET kol.parent_id = NULL` for lines of orders with `bumped = true AND created < from`;
2. `DELETE` those lines;
3. `DELETE FROM tbl_kitchen_orders WHERE bumped IS TRUE AND created < from`.

**Unbumped orders are never deleted.** Locally the one bumped order (2026-10-15) still exists, so cleanup has not run on this copy. **[Local]** Whether a station screen runs, and therefore whether cleanup runs, on production is **[Prod?]**.

With `noexpo` (no expo printer), orders are bumped at creation, so cleanup would delete them 7 days after they are created. The collector must snapshot within that window, and in practice within minutes.

---

## 7. Reprint [Code]

`SalesService.reprintOrder(sales, line, employee, String, boolean)` reprints one line plus its children, or the whole bill, to the terminal printers. It goes through `OrderPrinterService.print` with the reprint flag, which prints a `*** REPRINT ***` header.

- It **creates no kitchen record**.
- The POS button needs the `REPRINT_ORDER` permission (`ButtonSettingService`).
- The activity log records `Reprint order 1 <item>` with `salesId` and terminal (for example salesId 184840, `DESKTOP-5UKMNV6`). **[Local]**

Details and ticket layout: [reprint-and-recovery.md](reprint-and-recovery.md).

---

## 8. Print activity and back-office saves

| Fact | Evidence |
|---|---|
| `OrderPrinterService` writes nothing to the database and never touches the activity log. **A kitchen paper ticket leaves no record in Quinos.** | [Code] |
| Logged print **requests** (the activity log, all type 0): `Print guest check …` (about 7,900 in recent history), `Print checker` (237), `REPRINT RECEIPT` (137), `Reprint order 1 <item>`. These show that a print was requested from a terminal, not that paper came out. | [Local] |
| `SAVE / UPDATE: <record name>-<code>` entries record back-office saves of master records (items, recipes, printers, for example `SAVE / UPDATE: KITCHEN …`, `SAVE / UPDATE: Asian P…`), with the employee and terminal. They show **when** a record was saved, not what changed. | [Local] |
| `OPEN : printerMaintenance` records opening the printer settings screen | [Local] |

## 9. Other source facts used by the design

| Fact | Evidence |
|---|---|
| `tbl_sales_lines.createdAt` is the **terminal name** (for example `order2`, `DESKTOP-5UKMNV6`), not a time. | [Local] |
| All datetimes come from the writing terminal's clock. Terminals can disagree, and the local MariaDB clock runs 1 hour ahead of WIB. | [Local] |
| `tbl_sales.version` is a Hibernate version counter, incremented on every save (1–22 on recent bills, never null). It is a cheap "bill changed" signal. | [Local] |
| `tbl_sales.closed` is indexed (`closed`, `tableName`), so open bills can be listed cheaply. | [Local], index [Prod?] |
| Two terminal names carry a trailing space (`DESKTOP-4FAQ0UR `, `DESKTOP-5UKMNV6 `), and `cake printer ` has one too. Names must be compared exactly, not trimmed silently. | [Local] |
| Paper routing (`Item.isValid(printer)`): item Printer 1–6 must equal a terminal printer. Modifiers without printers follow their parent. The paper path never reads `kitchenDisplay`. | [Code] |
| `tbl_employees` holds `pin`, `loginCard` and `attendanceCard`. The portal must never select them. | [Local] |
