# Phase 6C.2B Part C: BILL PRINTER kitchen lines and configurable station routing (design)

Status: **design only, for approval.** Nothing in this document is implemented. No printer, item or terminal was changed.

Source: read-only queries on the local `db_gundaling` copy, 23 Dec 2026 (00:00 to 24 Dec 06:00, terminal clocks).

Business decisions this design follows:

- BILL PRINTER (#2) keeps Kitchen Display on. It is meant for a future **Gelato Bar** monitor.
- Planned stations: 1 Main Kitchen, 2 Pizza, 3 Beverage Bar, 4 Cake & Dessert, 5 Gelato Bar (future).
- Asian printer (#17) and Western Printer (#16) are legacy.

This replaces the Phase 6C.2A suggestion to switch BILL PRINTER's Kitchen Display off. That suggestion is withdrawn.

---

## 1. What reached BILL PRINTER on 23 Dec

86 kitchen lines (102 portions) in 26 sends on 22 bills, 12:09–16:37.

| Kitchen line | Lines | Qty | Bills | What it is | Category | Own line because |
|---|---|---|---|---|---|---|
| T.Skip | 38 | 46 | 21 | "no topping" instruction (modifier) | Gelato | the modifier item itself is routed to printer #2 |
| Gelato Single - 120 Gr | 21 | 27 | 11 | gelato cup, one flavour (in `modifiers`) | Gelato | item |
| Gelato Flavours - 120 Gr | 17 | 19 | 11 | gelato cup, two flavours (in `modifiers`) | Gelato | item |
| G.Coffee | 4 | 4 | 3 | flavour (modifier) | Gelato | modifier routed to #2 |
| S.Martabe | 3 | 3 | 3 | flavour (modifier) | Gelato | modifier routed to #2 |
| Coffee Gelato | 1 | 1 | 1 | flavour (modifier) | Gelato | modifier routed to #2 |
| Tumbler Milk Cow | 1 | 1 | 1 | merchandise (retail) | Merchandise | item |
| Gantungan Kunci Sapi | 1 | 1 | 1 | merchandise (retail) | Merchandise | item |

What this shows:

- **Gelato preparation: 38 lines (46 portions)**, the two cup items. Their flavours and toppings arrive in the `modifiers` text, for example "Strawberry Gelato|T.Skip" or "G. Strawberry|G.Milk Honey|T.Skip". The text is complete, so the station has what it needs.
- **Modifier lines that duplicate the cup's text: 46 lines.**
  - T.Skip (38), G.Coffee, S.Martabe and Coffee Gelato are modifiers whose own item is routed to printer #2.
  - Quinos therefore writes them both as their own kitchen line and inside the parent's `modifiers`.
  - Of the 101 active gelato modifiers, 75 have no printer, so they appear only in the text. The other 26 are routed to #2 (11 toppings T.*, and 15 flavours and take-home packs), which is inconsistent with the rest.
  - T.Skip is an instruction, not something to prepare.
- **Retail: 2 lines.**
  - Merchandise (39 active items, all routed to #2).
  - Frozen Food (5), Snack (3, cookies) and Buffet Package (2) are routed to #2 too.
  - None needs station preparation (the buffet packages need a business decision).
- **Modifier text and instructions:** 38 parent lines carry flavours and toppings in `modifiers`. No free-text remarks were sent to BILL PRINTER.

Recommended to the Quinos administrator (a Quinos change, outside the portal, not made by us):

- remove printer #2 from T.Skip, G.Coffee, S.Martabe, Coffee Gelato and the other T.* and routed flavour modifiers, so flavours and toppings arrive only in the cup's text;
- decide whether retail items should keep printer #2.

The portal design below works whether or not this is done.

---

## 2. Proposed portal routing: printer, category and item overrides

Today a kitchen line belongs to the stations its **printer** is assigned to (station printer roles: prepare, paper expectation, expo, ignore). Phase 6C.2B adds a printer **classification** (legacy).

Proposal: optional **routing rules** on top of the printer mapping, evaluated per kitchen line at the time it was sent.

1. **Item override** (Quinos item id). The most specific rule wins. Actions:
   - *station S*: route to a named station;
   - *exclude*: create no station work;
   - *follow parent*: a modifier line joins its parent's station work as a modifier, not as a separate item;
   - *instruction*: shown, but not counted as an item.
2. **Category rule** (Quinos category id, optionally restricted to one printer). For example, "category Gelato on printer #2 → Gelato Bar", "category Merchandise on printer #2 → exclude".
3. **Printer mapping** (today's station printer assignments), when no rule matches.

Properties, consistent with the rest of the portal:

- **No hard-coded names, ids or categories.** Rules are rows created on the portal, keyed by Quinos ids, with names shown for reference. Printer names stay exact (`cake printer ` keeps its trailing space).
- **Effective-dated and audited.** Rules are effective-dated (draft, then applied from a time, then ended), like station printer assignments. Each change has a reason and an audit entry. Routing is judged with the rule in force when the line was sent.
- **Preview before apply.** The apply page shows the lines of the last N days that a draft would move, using the existing station preview.
- **Excluded is not missing.**
  - *Exclude* changes where work appears. It does not change missing-record detection: the item's Quinos routing still says a kitchen record is expected.
  - A retail item that should never reach the kitchen is excluded from that check by the existing **no-preparation rules** (category or item), which already work.
- **Modifier lines** (*follow parent*) are matched to the parent's kitchen line by Quinos `parent_id`. They never create their own work item or Expo requirement.
- **Unclassified lines** (no rule, no station) stay "no station determined", as today. They are never guessed.

Data model (when approved): `kitchen_routing_rules`

- `id`, `scope` (item | category), `quinos_item_id` | `quinos_category_id`, `quinos_printer_id` (nullable);
- `action` (station | exclude | follow_parent | instruction), `station_id` (nullable);
- `state`, `valid_from`, `valid_to`, `reason`, `created_by`, `applied_by`, `version`.

One migration, additive. Rules are resolved in the work item builder (`WorkItemBuilder::place`) and the routing diagnostics.

---

## 3. Gelato Bar: observation first, then direct service

**Evidence (26 gelato sends on 23 Dec):**

| Pattern | Sends | Terminal | Bill |
|---|---|---|---|
| Counter sale | 16 | DESKTOP-5UKMNV6 (cashier) | no other send on the bill; bill closed 0–1 minute after the send (paid at the counter) |
| Table order | 10 | order2, order3, order4 | dine-in table with other sends; bill closed 16–110 minutes later |

**Recommendation:**

1. Create station **5 Gelato Bar** with BILL PRINTER (#2) as *prepare*, in **operating mode 1 (observation only)**, the Phase 6C.2B default. The portal then shows gelato work and still investigates missing records, with no acknowledgement, Expo or collection alerts.
2. Add the rules from section 2:
   - Gelato modifiers routed to #2 → *follow parent*; T.Skip → *instruction*;
   - Merchandise, Frozen Food and Snack on #2 → *exclude*, plus a no-preparation category rule.
3. When the Gelato Bar gets a monitor, switch it to acknowledgement only (mode 2), then to full workflow (mode 3).
4. **Direct service** (`service.workflow` = 2, already implemented in Phase 6B) fits the counter pattern: the gelato server hands the cup over, and no runner collects it.
   - Table orders (10 of 26) would also be recorded as served by the Gelato Bar.
   - Whether a runner carries gelato to tables is a **business decision** to confirm. If runners do, a later option could choose the service mode by the sending terminal (counter terminal → direct, waiter terminal → full service). That is not proposed now.

Nothing of this section changes Quinos.

---

## 4. Decisions needed

1. Approve the routing-rule design (section 2), or keep printer-only routing.
2. Gelato Bar: create now in observation only?
3. Direct service for the Gelato Bar: yes, or full service for table orders?
4. Retail on BILL PRINTER: exclude on the portal and add a no-preparation rule? Ask the Quinos administrator to remove printer #2 from these items?
5. Buffet Package items: prepared at a station or not?
