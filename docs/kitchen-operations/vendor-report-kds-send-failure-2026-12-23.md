# Kitchen Display records not written for two saved orders (23 Dec 2026)

For: Quinos technical support
From: Gundaling Farmstead kitchen operations (portal team)
Status: investigation request. We have not changed any Quinos configuration, terminal or printer because of this report.

## 1. Summary

On 23 Dec 2026, between about 14:04 and 14:08 (server time), two orders were saved on two different POS terminals but produced no Kitchen Display record (`tbl_kitchen_orders` / `tbl_kitchen_order_lines`):

| Bill (`tbl_sales.id`) | Terminal | Lines saved without a kitchen record | Sales line ids |
|---|---|---|---|
| 186094 | `order3` | 2 (Avocado Mouse, Sliced Pineapple Cake) | 1408820–1408821 |
| 186108 | `order4` | 10 item lines, 7 of them routed to a Kitchen Display printer (steak and condiment, mushroom soup ×3, two pizzas, chicken wings, Sliced Klepon Cake) | 1408825–1408834 |

- The sales lines are in the database and were charged and paid. Neither bill has a void.
- Other orders saved on the same terminals seconds to minutes later produced kitchen records normally.

We ask for help to find out why `KitchenOrderService.send` produced no kitchen order for these two saves, and whether the paper tickets printed.

## 2. How we read the evidence

- **Confirmed**: read directly from the Quinos database.
- **Inferred**: follows from confirmed facts plus our reading of the Quinos client code. Please correct us where it is wrong.
- **Unknown**: we cannot see it from the database.

Each terminal stamps rows with its own clock. `created` and `date` values below are terminal clocks unless marked "server". We estimated each offset from commit order (ids are assigned in commit order) against `DESKTOP-5UKMNV6`, which is close to server time:

| Terminal | Offset (behind server time) | How |
|---|---|---|
| `DESKTOP-5UKMNV6` | about 0 | reference |
| `order3` | 8 min 45 s – 9 min 31 s | its activity-log rows fall between DESKTOP-5UKMNV6 rows |
| `order4` | 11 min 46 s – 13 min 25 s | the same, plus sales-line commit order |

Please synchronise terminal clocks (NTP). It would make incident timelines much easier to read.

## 3. Bill 186094 (terminal `order3`)

**Confirmed:**

- Earlier sends for this bill were normal. Kitchen orders 573 (13:03:58), 578 (13:23:04), 586 (13:46:47) and 590 (13:52:13) were all written.
- 13:54:49 and 13:54:55 (`order3` clock): Avocado Mouse (item 2341) and Sliced Pineapple Cake (item 190) were entered.
- 13:55:31 (`order3` clock): activity log 1094881, "POS Back Button in order view" for bill 186094.
- Sales lines 1408820–1408821 were committed between DESKTOP-5UKMNV6 rows stamped 14:04:18 (1408819) and 14:04:36 (1408822). So the save happened at about **14:04:18–14:04:36 server time**, which agrees with the Back button at 13:55:31 on `order3`'s clock.
- No kitchen order or kitchen line exists for these two lines, on this bill or on any other.
- The next two saves on the same terminal worked:
  - kitchen order 595: bill 186105, 13:55:45 `order3` clock, about 12 seconds later;
  - kitchen order 596: bill 186107, 13:56:08 `order3` clock.
- There was no "Print checker" and no reprint for this bill. The guest check was printed at 14:19:08 and the bill was paid at 14:19:37 (DESKTOP-5UKMNV6).

## 4. Bill 186108 (terminal `order4`)

**Confirmed (`order4` clock):**

| Time | Event |
|---|---|
| 13:52:34 | Login (activity 1094880) |
| 13:52:55–13:53:19 | 10 lines entered (1408825–1408834) |
| 13:54:15 | **Print checker** (activity 1094883) |
| 13:54:18 | Back button |
| 13:54:58 and 13:55:00 | **Reprint order 1 Pepperoni Pizza**, **Reprint order 1 Chicken and Mushroom Pizza** (1094885–1094886) |
| 13:55:11–13:56:06 | 17 more lines entered (1408835–1408851) |
| 13:56:09 | Kitchen order **597** written with 12 lines: only the second batch |
| 14:11:16 and 14:17:37 | Kitchen orders 600 and 602 (terminal `order3`), including one more Mushroom Cream Soup and one more rice dish |

- No kitchen record exists for the first batch (1408825–1408834) on any bill.
- The first-batch and second-batch sales-line ids are contiguous. No other terminal committed a sales line between them, so commit order cannot tell when the first batch was saved.
- Using the activity-log order and the offset in section 2, the Print checker ran at about **14:06:00–14:07:45 server time**.

**Inferred:**

- From the client code (`SalesService` / `OrderController`), "Print checker" refuses while the order has unsent lines, and it writes the activity log only when it succeeds.
- The reprint refuses lines that are not saved.
- So by 13:54:15 the first batch had been saved and was treated as sent, yet no kitchen order was written for it.
- Staff reprinted exactly the two pizzas 43 seconds later. That suggests the pizza station did not receive its paper ticket.

## 5. What else we checked

**Confirmed:**

- **No other order was affected on 23 Dec.** Every sales line routed (current configuration) to a Kitchen Display printer has a kitchen record, except:
  - the 9 lines above;
  - lines that were sent under another bill and moved later by a logged transfer or a merge (bills 186078, 186082, 186101, 186136, 186138);
  - modifiers carried in the parent's `modifiers` text.
- **No id gaps.** `tbl_kitchen_orders`, `tbl_kitchen_order_lines` (all of 23 Dec) and `tbl_sales_lines` (1408600–1408950) have no gaps.
  - If ids are AUTO_INCREMENT, no kitchen order or line insert was attempted and rolled back for these saves.
  - Nothing was written and later deleted either.
  - Please confirm how these ids are generated.
- **Cake printer pattern.**
  - Every sales line routed to `cake printer ` (#14, Printer 1 slot, with KITCHEN PRINTER #1 in Printer 2) saved between 12:55 and 14:17 is one of the failed lines (3 lines, in the two saves above).
  - Cake-routed saves before that window worked: DESKTOP-5UKMNV6 at 10:27 and `order2` at 11:30 and 12:54.
  - Cake-routed saves after it also worked: DESKTOP-5UKMNV6 at 14:18, `order2` at 14:26 and 14:44, `order3` at 14:39.
  - The failed saves were the first cake-routed saves of the day on `order3` and `order4`.
  - This is a small sample (two failed saves) and may be coincidence.
- **Configuration changes.**
  - Back Office (DESKTOP-5II0SE4) saved BAR, BILL, `cake printer `, KITCHEN and PIZZA PRINTER at 22 Dec 23:02–23:03. That is when Kitchen Display was switched on.
  - It also saved 13 modifier items at 23 Dec 12:44–12:48, including Steak Condiment and ~ Potato Wedges, which are in the failed first batch of bill 186108.
  - The same two modifiers were sent successfully at 13:56:09 in kitchen order 597.
  - No printer or item was saved in Back Office between 12:48 and 15:08.
- **Item fields read by `KitchenOrderService.send`.** `prepTime` and `combo` are not NULL for any item involved today. We cannot see the values cached on the terminals at the time.
- **The UDP broadcast** (`KitchenOrderService.broadcast`) runs after `Dao.save` of the kitchen order and catches its own exceptions. As we read it, an unreachable Kitchen Display device cannot stop the kitchen order from being written.
- **No `tbl_void_orders` rows** for the window, and no voids on either bill.

## 6. Unknown (needs Quinos)

- The client log and any exception (stack trace) on `order3` at about 14:04 server time and on `order4` at about 14:05–14:08 server time.
- Whether `KitchenOrderService.send` was called for these saves, and whether it threw.
- Whether the paper kitchen tickets printed. Paper printing is not recorded in the database.
- Whether `order3` or `order4` was restarted on 23 Dec, and when. `KitchenOrderService.build()` caches printers and items until restart.
- Database server errors at that time (lock waits, deadlocks, dropped connections).

## 7. Questions

1. In `SalesService.save`, the database save, `KitchenOrderService.send` and the paper print run in sequence, and `send` is not inside a try block. If `send` throws after the sales lines are committed, is the user told? Is the paper print skipped? Are the lines still treated as sent, so "Print checker" succeeds?
2. What, in `send` or in the code before it, could fail only for an order that contains an item routed to two Kitchen Display printers (`cake printer ` and KITCHEN PRINTER), and only on terminals that had not sent such an item since start-up?
3. Where does the POS client write its log on Windows, and how long is it kept? We would like to collect the `order3` and `order4` logs for 23 Dec.
4. Is there a supported way to make a failed kitchen send visible to the cashier (an error message, or a retry on the next save)?

## 8. Data references

- Bills: 186094, 186108 (and 186105, 186107 and 186109 as normal saves nearby).
- Sales lines: 1408817–1408851. Activity logs: 1094874–1094891. Kitchen orders: 586–602.
- Window: 23 Dec 2026, 14:04–14:08 server time (13:54–13:56 on `order3` and `order4` clocks).

No customer or staff names are included in this report. Employee ids can be read from the rows listed.
