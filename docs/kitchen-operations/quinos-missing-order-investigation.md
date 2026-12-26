# Saved orders without Kitchen Display records: 23 and 25 Dec 2026

For: Quinos technical support, and Gundaling Farmstead management
From: Gundaling Farmstead kitchen operations (portal team)
Status: investigation request (Phase 6E.4B, Part A). It extends the 23 Dec report ([vendor-report-kds-send-failure-2026-12-23.md](vendor-report-kds-send-failure-2026-12-23.md)) with a third bill, 186259 on 25 Dec, and compares the three.
We have not changed any Quinos configuration, terminal or printer because of this report.

## 1. Summary

On three occasions an order was saved on a POS terminal, but Quinos wrote no kitchen order (`tbl_kitchen_orders` and `tbl_kitchen_order_lines`) for it.

| Bill (`tbl_sales.id`) | Day | Terminal | Item lines without a kitchen record | Kitchen Display printers expected | What staff did next |
|---|---|---|---|---|---|
| 186108 | 23 Dec | `order4` | 7 of the first batch of 10 lines (1408825 to 1408834) | KITCHEN PRINTER #1, PIZZA PRINTER #12, cake printer #14 | Print checker, then reprinted both pizzas |
| 186094 | 23 Dec | `order3` | 2 (1408820, 1408821) | cake printer #14 and KITCHEN PRINTER #1 | Back button; no checker, no send, no reprint |
| 186259 | 25 Dec | `order3` | 3 (1410265, 1410268, 1410269) | KITCHEN PRINTER #1, BAR PRINTER #5 | Print checker on `order3`, twice more on `order2` |

- The sales lines exist, were charged and were paid. No bill has a void.
- Other orders on the same terminals, minutes before and after, produced kitchen records normally.
- We do not know whether paper tickets printed for these orders. Quinos does not record printing results. This report never says that paper printed or failed to print.

We ask for help to find out why no kitchen order was written for these three saves.

## 2. How to read this report

Every statement carries one of these labels.

| Label | Meaning |
|---|---|
| **Confirmed** | Read directly from the Quinos database (local read-only copy, SELECT only). |
| **Strong inference** | Follows from confirmed facts, with no other reading we could find. |
| **Possible explanation** | Consistent with the facts, but other explanations are also consistent. |
| **Unknown** | Could be known, but not from the database. |
| **Evidence unavailable** | Quinos does not record it at all. |

- Employees are shown as stable codes (E01, E02 and so on) used only in this report. No customer or employee name appears.
- Bills, sales lines, kitchen orders and activity rows are given by id, so support can read the rows directly.

### 2.1 Terminal clocks

Each terminal stamps rows with its own clock. We estimated each offset from commit order (ids follow commit order) against `DESKTOP-5UKMNV6`, the cashier PC, which is close to server time.

| Terminal | 23 Dec | 24 Dec | 25 Dec |
|---|---|---|---|
| `DESKTOP-5UKMNV6` | reference | reference | reference |
| `order4` | 12 min 19 s behind | 12 min 17 s behind | 12 min 18 s behind |
| `order3` | 9 min 25 s behind | 9 min 27 s behind | 9 min 28 s behind |
| `order2` | 3 min 0 s behind | 3 min 0 s behind | 3 min 0 s behind |

- Confirmed: the offsets are stable to within 2 seconds over three days, so they come from unsynchronised clocks, not from delays.
- Below, "terminal" means the time stamped by the terminal and "corrected" means terminal time plus its offset.
- Please synchronise terminal clocks (NTP). It would make incident timelines much easier to read.

## 3. Bill 186108 (23 Dec, terminal `order4`)

Table Balkon A06, 10 guests. Opened 13:52:37 terminal (14:04:56 corrected) by E05. One bill throughout: no transfer, merge or split names it.

| Terminal | Corrected | Event | Label |
|---|---|---|---|
| 13:52:34 | 14:04:53 | Login on `order4` (activity 1094880) | Confirmed |
| 13:52:55 to 13:53:19 | 14:05:14 to 14:05:38 | 10 lines entered by E05 (1408825 to 1408834): steak with condiment, mushroom soup ×3, two pizzas, chicken wings, Sliced Klepon Cake, and three modifiers | Confirmed |
| 13:54:15 | 14:06:34 | **Print checker** (1094883) | Confirmed |
| 13:54:18 | 14:06:37 | Back button | Confirmed |
| 13:54:58 and 13:55:00 | 14:07:17 and 14:07:19 | **Reprint order** for Pepperoni Pizza and Chicken and Mushroom Pizza (1094885, 1094886) | Confirmed |
| 13:55:11 to 13:56:06 | 14:07:30 to 14:08:25 | 17 more lines entered (1408835 to 1408851) | Confirmed |
| 13:56:09 | 14:08:28 | Kitchen order **597**, 12 lines: only the second batch | Confirmed |
| 13:56:23 | 14:08:42 | Print checker again (1094889) | Confirmed |
| 14:11:16 and 14:17:37 | | Kitchen orders 600 and 602 from `order3`: one more soup, one more rice dish and others | Confirmed |
| 15:00:00 | 15:00:00 | Guest check printed (DESKTOP-5UKMNV6) | Confirmed |
| 15:01:37 | 15:01:37 | Paid, invoice 167540 | Confirmed |

- Confirmed: no kitchen record exists for the first batch, on this bill or on any other.
- Confirmed: the two reprint requests are for exactly the two pizzas of the first batch. Their kitchen lines do not exist, so the reprints had no kitchen record to reprint.
- Strong inference: as we read the client code, Print checker refuses while the order has unsent lines, and it writes its activity row only when it succeeds. So by 13:54:15 the first batch was saved and treated as sent.
- Possible explanation: the pizza reprints 43 seconds later suggest the pizza station noticed something missing. They do not show whether paper printed.

## 4. Bill 186094 (23 Dec, terminal `order3`)

Table Balkon B02 (changed from HALL C03 at 13:18:33), 3 guests. Opened 13:03:06 terminal by E03. One bill throughout.

| Terminal | Corrected | Event | Label |
|---|---|---|---|
| 13:03 to 13:52 | | Four earlier sends for this bill: kitchen orders 573, 578, 586 and 590, all written | Confirmed |
| 13:54:49 and 13:54:55 | 14:04:14 and 14:04:20 | Avocado Mouse and Sliced Pineapple Cake entered by E03 (1408820, 1408821) | Confirmed |
| 13:55:31 | 14:04:56 | Back button in order view for this bill (1094881) | Confirmed |
| | 14:04:18 to 14:04:36 server | Sales lines committed between DESKTOP-5UKMNV6 rows 1408819 and 1408822 | Confirmed |
| 13:55:45 and 13:56:08 | 14:05:10 and 14:05:33 | Next two saves on `order3` (bills 186105 and 186107) wrote kitchen orders 595 and 596 | Confirmed |
| 14:19:08 | 14:19:08 | Guest check printed | Confirmed |
| 14:19:37 | 14:19:37 | Paid, invoice 167533 | Confirmed |

- Confirmed: no kitchen record exists for 1408820 or 1408821. There was no Print checker, no reprint and no void for this bill.
- Unknown: whether the Back button left the order view before a send was attempted. The save itself happened (the lines are committed).

## 5. Bill 186259 (25 Dec, terminal `order3`)

Table Balkon A05, 2 guests. Opened 12:22:33 terminal (12:32:02 corrected) by E03. One bill throughout: no transfer, merge or split names it.

| Terminal | Corrected | Event | Label |
|---|---|---|---|
| 12:22:28 | 12:31:57 | Login on `order3` | Confirmed |
| 12:22:56 | 12:32:25 | Gundaling Fried Rice with two modifiers (1410265 to 1410267), by E03 | Confirmed |
| 12:23:02 | 12:32:31 | Milo Dino Brownies (1410268) | Confirmed |
| 12:23:10 | 12:32:39 | Iced Kopi Gula Aren (1410269) | Confirmed |
| 12:23:44 | 12:33:13 | **Print checker** on `order3` (1095681) | Confirmed |
| 12:32:21 and 12:32:22 | 12:35:21 and 12:35:22 | **Print checker** twice on `order2` (1095684, 1095685), same employee | Confirmed |
| 12:32:28 | 12:35:28 | Back button on `order2` | Confirmed |
| 13:27:57 | 13:27:57 | Guest check printed | Confirmed |
| 13:28:20 | 13:28:20 | Paid by QRIS, invoice 167674 | Confirmed |

- Confirmed: no kitchen order exists for this bill at all.
- Confirmed: these are the only three Print checker uses on 25 Dec, and all three are on this bill.
- Strong inference: Print checker succeeded three times, so the three items were saved and treated as sent, yet Quinos wrote no kitchen order.
- Possible explanation: running Print checker again from a second terminal two minutes later suggests staff looked for a ticket that had not arrived. It does not show whether paper printed.

### 5.1 Follow-up with staff (added 26 Dec, Phase 6E.4B.1)

After Christmas service, management contacted the staff who worked the shift. Nobody remembers bill 186259: the restaurant was extremely busy and the order did not stand out.

| Question | Status |
|---|---|
| Technical evidence (sections 5 and 9) | Unchanged. The sales lines, the three Print checker uses and the absence of any kitchen order stand as recorded. |
| Operational outcome (was the order prepared, served, remade or compensated?) | Unknown. No staff report either way. This report does not infer that the order was or was not served. |
| Root cause | Undetermined. |
| Responsibility | Not assigned to any employee. Nothing here points to a person; the open question is why Quinos wrote no kitchen order. |
| Vendor investigation (section 10) | Still open. |

No record in any populated database was changed for this follow-up. When the portal's staff-observation table is available ([phase6e4b1-incident-memory.md](phase6e4b1-incident-memory.md)), a supervisor may record "Unable to verify" against the bill and, if they choose, close the exception as "Inconclusive: insufficient evidence". That closure keeps the finding, its evidence and the missing-record count, and it is not a recovery or a rejection. It is a supervisor's decision, not something this document does.

## 6. The three incidents side by side

| Question | 186108 | 186094 | 186259 |
|---|---|---|---|
| Lines saved and committed | Yes | Yes | Yes |
| Kitchen order written for them | No | No | No |
| Earlier sends on the same bill | None (first save of the bill) | 4, all written | None (first save of the bill) |
| Print checker after the save | Yes, twice | No | Yes, three times on two terminals |
| Reprint requested | Yes, both pizzas | No | No |
| Item routed to two Kitchen Display printers (cake #14 and KITCHEN #1) | Yes (Sliced Klepon Cake) | Yes (both items) | No |
| First use of that printer set on the terminal that day | Yes: no cake-and-KITCHEN item had been sent from `order4` before | Yes: none from `order3` before | No: KITCHEN items were sent 41 times and BAR items 41 times from `order3` earlier that day |
| Neighbouring sends on the same terminal | Written normally | Written normally | Written normally |
| Kitchen order or line id gaps | None | None | None |
| Busiest hour of the expected station | Inside Pizza's busiest hour | Not inside any station's busiest hour | Inside both Main Kitchen's and the Beverage Bar's busiest hour |
| Configuration saved that day before the save | Modifier items saved in Back Office 12:44 to 12:48 | Same | Only "SAVE DEVICE MANAGER FROM POS" at 09:53:20 |
| Payment | Paid, invoice 167540 | Paid, invoice 167533 | QRIS, invoice 167674 |

What this comparison supports:

- Confirmed: all three are saves that produced sales lines and no kitchen order, on terminals that otherwise sent normally.
- Strong inference: the 23 Dec pair share a feature that 186259 does not have. Both contain an item routed to two Kitchen Display printers, and both were the first such save of the day on their terminal. 186259 contains only items whose printer set the terminal had sent dozens of times that day.
- Not supported: a common root cause. We do not assume one. The 23 Dec pattern could explain the 23 Dec pair, but it cannot explain 186259.
- Not supported: load as the cause. 186259 and 186108 fall in a busy hour for their stations, but 186094 does not, and many orders in the same busy hours were written normally. Timing alone does not show causation.

## 7. Was there a wider disruption?

- Confirmed: on each day the kitchen order ids and kitchen line ids have no gaps (23 Dec: orders 523 to 641; 25 Dec: orders 797 to 1084). If the ids are AUTO_INCREMENT, no kitchen insert was attempted and rolled back for these saves, and nothing was written and deleted later. Please confirm how these ids are generated.
- Confirmed: on `order3`, 25 Dec, kitchen orders 877, 878 and 879 were written in the 7 minutes before 186259's save (corrected 12:25:29 to 12:29:30), and 881, 883 and 885 in the 10 minutes after (12:37:45 to 12:42:59).
- Confirmed: on `order4`, 23 Dec, kitchen order 593 was written about 5 minutes before 186108's first batch and 597, 598 and 606 after it. On `order3`, 595 and 596 were written within 40 seconds after 186094's save.
- Confirmed: in the 23 to 25 Dec activity log, every "Print checker" or "Back" event that was followed by no kitchen record for the lines just keyed is on one of these three bills or on 186154 (section 8). No other bill shows the pattern.
- Confirmed: the independent reconciliation of every sales line on the three days found no other missing record, beyond the comparison bills below.

We found no sign of a wider disruption. The three incidents are isolated saves.

## 8. Comparison bills

| Bill | Day | What happened | Conclusion |
|---|---|---|---|
| 186154 | 24 Dec | Two Gelato portions and two T.Skip modifiers keyed on the cashier PC at 12:46:47 to 12:46:52, no send, guest check 12:47:00, paid 12:47:35 | Confirmed absence of kitchen records. Consistent with the Gelato counter's direct-payment practice (served at the counter, paid at once). It is not presented as a send failure; the procedure should be confirmed |
| 186326 | 25 Dec | Helper bill opened 14:58:08 on `order2` after an item transfer; one zero-value Take Away Food line at 15:00:01, paid 0 | Confirmed absence, low significance: a packaging line on a helper bill. The portal shows it as a finding with that context |
| 186101 | 23 Dec | Every routed line has a kitchen record | No finding |
| 186078 | 23 Dec | Lines sent under another bill and moved later by merge | Not missing: possible movements for a supervisor to decide |
| 185729 | 19 Dec | Two kitchen orders with no sales lines on the bill (a duplicate record that cleared, and two unlinked kitchen lines) | Not missing |

## 9. Findings by evidence class

| Class | Finding |
|---|---|
| Confirmed | Three saves (186108 first batch, 186094 second visit, 186259) produced sales lines and no kitchen order. |
| Confirmed | Print checker ran after the save for 186108 and 186259. Staff reprinted the 186108 pizzas. |
| Confirmed | Neighbouring saves on the same terminals wrote kitchen orders normally. No id gaps. |
| Confirmed | Terminal clocks are 3 to 12 minutes behind and stable. |
| Strong inference | For 186108 and 186259 the lines were saved and treated as sent when Print checker ran. |
| Strong inference | The 23 Dec pair share "first two-printer (cake and KITCHEN) save of the day on the terminal"; 186259 does not. |
| Possible explanation | An error in the kitchen send that is not shown to the user and leaves the lines marked as sent. |
| Possible explanation | For 23 Dec: something cached per terminal at start-up that fails the first time an item routed to two Kitchen Display printers is sent. |
| Unknown | Whether `KitchenOrderService.send` was called for these saves, and whether it threw. Needs the POS client logs. |
| Unknown | Whether `order3` or `order4` was restarted on those days, and when. |
| Unknown | Database server errors at those times (lock waits, deadlocks, dropped connections). |
| Evidence unavailable | Whether paper kitchen tickets printed. Quinos does not record printing results. |
| Evidence unavailable | Lines removed on a terminal before saving are not in the database. |

## 10. Questions for Quinos

1. In `SalesService.save`, if `KitchenOrderService.send` throws after the sales lines are committed, is the user told? Is the paper print skipped? Are the lines still treated as sent, so that Print checker succeeds?
2. For 186259: what could stop `send` for a plain order (one KITCHEN item, two BAR items) on a terminal that had sent the same printer sets dozens of times that day?
3. For 186108 and 186094: what could fail only for an order with an item routed to two Kitchen Display printers, and only the first time on a terminal since start-up?
4. Where does the POS client write its log on Windows, and how long is it kept? We would like the `order3` log for 23 Dec about 14:04 and 25 Dec about 12:32 (server time), and the `order4` log for 23 Dec about 14:05 to 14:08.
5. Is there a supported way to make a failed kitchen send visible to staff (an error message, or a retry on the next save)?

## 11. Data references

| Bill | Sales lines | Activity rows | Nearby kitchen orders |
|---|---|---|---|
| 186108 | 1408825 to 1408851 | 1094880 to 1094890 | 593, 597, 598, 600, 602, 606 |
| 186094 | 1408722 to 1408821 | 1094842, 1094852, 1094881, 1094898 | 573, 578, 586, 590, 595, 596 |
| 186259 | 1410265 to 1410269 | 1095678 to 1095686, 1095767 | 877 to 879, 881, 883, 885 |
| 186154 | 1409223 to 1409329 | 1095140 to 1095145 | 668 |
| 186326 | 1410794 | 1095919 to 1096002 | none |

- Windows (server time): 23 Dec 14:04 to 14:08; 25 Dec 12:32 to 12:36.
- Method notes: the reconstruction used the local read-only copy of the Quinos database (SELECT only), with every terminal time corrected by the offsets in section 2.1. A scratch summary that picked the wrong first line for 186094 was found during review and not used; the 186094 neighbourhood above comes from the 23 Dec report and the raw rows.
