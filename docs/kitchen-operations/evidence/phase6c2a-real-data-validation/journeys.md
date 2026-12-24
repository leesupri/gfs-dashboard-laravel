# Phase 6C.2A evidence: chronological bill journeys (23 Dec 2026)

Rendered read-only from the local `db_gundaling` import by a scratch script (`journey.php`, not part of the application). Times are each terminal's own clock: `order3` and `order4` run about 9–13 minutes behind `DESKTOP-5UKMNV6`, `order2` about 2.5 minutes. The "Expected KDS" column uses the **current** item configuration, so items whose routing was edited at 12:44–12:48 (Take Away Food, ~ Cabe Pisah, ~ Cabe Dikit, Steak Condiment, Take Away Cup Soup) show the post-edit expectation. Staff names in `arRemark` are masked as `[staff]`; customer names are not shown.

## 186108: Missed send: 7 routed lines saved with no kitchen record, reprint requested (complaint candidate)

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 13:52:37 | order4 | Bill | **Bill 186108 opened** — table Balkon A06, DINE IN, closed |  |  |
| 13:52:55 | order4 | Sales line | line 1408825: Gundaling Farm Steak × 1 | KITCHEN PRINTER | **none** |
| 13:52:56 | order4 | Sales line | ↳ line 1408826: Steak Condiment × 1 | KITCHEN PRINTER | **none** |
| 13:52:57 | order4 | Sales line | ↳ line 1408827: ~ Medium Rare × 1 | no KDS printer | — |
| 13:52:59 | order4 | Sales line | ↳ line 1408828: - Mushroom × 1 | no KDS printer | — |
| 13:53:00 | order4 | Sales line | ↳ line 1408829: ~ Potato Wedges × 1 | no KDS printer | — |
| 13:53:05 | order4 | Sales line | line 1408830: Mushroom Cream Soup × 3 | KITCHEN PRINTER | **none** |
| 13:53:11 | order4 | Sales line | line 1408831: Chicken and Mushroom Pizza × 1 | PIZZA PRINTER | **none** |
| 13:53:12 | order4 | Sales line | line 1408832: Pepperoni Pizza × 1 | PIZZA PRINTER | **none** |
| 13:53:16 | order4 | Sales line | line 1408833: BBQ Chicken Wings × 1 | KITCHEN PRINTER | **none** |
| 13:53:19 | order4 | Sales line | line 1408834: Sliced Klepon Cake × 1 | cake printer  + KITCHEN PRINTER | **none** |
| 13:54:15 | order4 | Activity | Print checker |  |  |
| 13:54:18 | order4 | Activity | POS Back Button in order view |  |  |
| 13:54:58 | order4 | Activity | Reprint order 1 Pepperoni Pizza |  |  |
| 13:55:00 | order4 | Activity | Reprint order 1 Chicken and Mushroom Pizza |  |  |
| 13:55:01 | order4 | Activity | POS Back Button in order view |  |  |
| 13:55:11 | order4 | Sales line | line 1408835: Gundaling Cheese Platter × 1 | KITCHEN PRINTER | k-line 776 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:55:16 | order4 | Sales line | line 1408836: Nasi Ayam Bakar Arsik × 2 | KITCHEN PRINTER | k-line 777 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:55:20 | order4 | Sales line | line 1408837: Tasak Telu × 1 | KITCHEN PRINTER | k-line 778 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:55:27 | order4 | Sales line | line 1408838: Nasi Putih × 1 | KITCHEN PRINTER | k-line 779 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:55:33 | order4 | Sales line | line 1408839: Warm Milo Fresh Milk × 1 | BAR PRINTER | k-line 780 in send 597 at 13:56:09 `[BAR PRINTER]` |
| 13:55:35 | order4 | Sales line | line 1408840: Iced Milo Fresh Milk × 1 | BAR PRINTER | k-line 781 in send 597 at 13:56:09 `[BAR PRINTER]` |
| 13:55:38 | order4 | Sales line | line 1408841: Mineral Water Medium × 4 | BAR PRINTER | k-line 782 in send 597 at 13:56:09 `[BAR PRINTER]` |
| 13:55:45 | order4 | Sales line | line 1408842: Hot Tea Markisa × 1 | BAR PRINTER | k-line 783 in send 597 at 13:56:09 `[BAR PRINTER]` |
| 13:55:47 | order4 | Sales line | line 1408843: Hot Tea × 1 | BAR PRINTER | k-line 784 in send 597 at 13:56:09 `[BAR PRINTER]` |
| 13:55:48 | order4 | Sales line | ↳ line 1408844: ~ Jangan Pake Gula × 1 | no KDS printer | — |
| 13:55:52 | order4 | Sales line | line 1408845: Nasi Goreng Arsik × 1 | KITCHEN PRINTER | k-line 785 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:55:53 | order4 | Sales line | ↳ line 1408846: - Ayam Kuning × 1 | no KDS printer | — |
| 13:56:01 | order4 | Sales line | line 1408847: Gundaling Farm Steak × 1 | KITCHEN PRINTER | k-line 786 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:56:02 | order4 | Sales line | ↳ line 1408848: Steak Condiment × 1 | KITCHEN PRINTER | k-line 787 in send 597 at 13:56:09 `[KITCHEN PRINTER]` |
| 13:56:03 | order4 | Sales line | ↳ line 1408849: ~ Medium Well × 1 | no KDS printer | — |
| 13:56:04 | order4 | Sales line | ↳ line 1408850: - Bbq × 1 | no KDS printer | — |
| 13:56:06 | order4 | Sales line | ↳ line 1408851: ~ Potato Wedges × 1 | no KDS printer | — |
| 13:56:09 |  | Kitchen order | **Send 597** (salesId 186108, table at send Balkon A06) — 12 line(s): `[KITCHEN PRINTER]`×7, `[BAR PRINTER]`×5 — bumped 0, completed 0 |  |  |
| 13:56:23 | order4 | Activity | Print checker |  |  |
| 13:56:24 | order4 | Activity | POS Back Button in order view |  |  |
| 14:00:56 | order3 | Activity | POS Back Button in order view |  |  |
| 14:11:00 | order3 | Sales line | line 1408864: Mushroom Cream Soup × 1 | KITCHEN PRINTER | k-line 794 in send 600 at 14:11:16 `[KITCHEN PRINTER]` |
| 14:11:05 | order3 | Sales line | line 1408865: Tasak Telu × 1 | KITCHEN PRINTER | k-line 795 in send 600 at 14:11:16 `[KITCHEN PRINTER]` |
| 14:11:06 | order3 | Sales line | ↳ line 1408866: - Paha × 1 | no KDS printer | — |
| 14:11:11 | order3 | Sales line | line 1408867: Mineral Water Medium × 1 | BAR PRINTER | k-line 796 in send 600 at 14:11:16 `[BAR PRINTER]` |
| 14:11:16 |  | Kitchen order | **Send 600** (salesId 186108, table at send Balkon A06) — 3 line(s): `[KITCHEN PRINTER]`×2, `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 14:17:35 | order3 | Sales line | line 1408870: Nasi Ayam Bakar Arsik × 1 | KITCHEN PRINTER | k-line 798 in send 602 at 14:17:37 `[KITCHEN PRINTER]` |
| 14:17:37 |  | Kitchen order | **Send 602** (salesId 186108, table at send Balkon A06) — 1 line(s): `[KITCHEN PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 15:00:00 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 2,056,000 |  |  |
| 15:01:37 | DESKTOP-5UKMNV6 | Payment | Payment QRIS Mandiri (bill 186108) |  |  |

## 186094: Missed send: 2 cake lines saved with no kitchen record, no reprint

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 13:03:06 | order3 | Bill | **Bill 186094 opened** — table Balkon B02, DINE IN, closed |  |  |
| 13:03:24 | order3 | Sales line | line 1408722: Gundaling Fried Rice × 1 | KITCHEN PRINTER | k-line 709 in send 573 at 13:03:58 `[KITCHEN PRINTER]` |
| 13:03:32 | order3 | Sales line | ↳ line 1408723: - Ayam Kuning × 1 | no KDS printer | — |
| 13:03:33 | order3 | Sales line | ↳ line 1408724: - Minute Steak × 1 | no KDS printer | — |
| 13:03:42 | order3 | Sales line | line 1408725: Carnivore Pizza × 1 | PIZZA PRINTER | k-line 710 in send 573 at 13:03:58 `[PIZZA PRINTER]` |
| 13:03:50 | order3 | Sales line | line 1408726: Mineral Water Medium × 1 | BAR PRINTER | k-line 711 in send 573 at 13:03:58 `[BAR PRINTER]` |
| 13:03:51 | order3 | Sales line | line 1408727: Extra Ice Cube × 1 | BAR PRINTER | k-line 712 in send 573 at 13:03:58 `[BAR PRINTER]` |
| 13:03:58 |  | Kitchen order | **Send 573** (salesId 186094, table at send HALL C03) — 4 line(s): `[KITCHEN PRINTER]`×1, `[PIZZA PRINTER]`×1, `[BAR PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 13:18:33 | DESKTOP-5UKMNV6 | Activity | Change table from HALL C03 to Balkon B02 |  |  |
| 13:22:38 | DESKTOP-5UKMNV6 | Sales line | line 1408750: French Fries × 1 | KITCHEN PRINTER | k-line 724 in send 578 at 13:23:04 `[KITCHEN PRINTER]` |
| 13:22:43 | DESKTOP-5UKMNV6 | Sales line | line 1408751: Popcorn Chicken × 1 | KITCHEN PRINTER | k-line 725 in send 578 at 13:23:04 `[KITCHEN PRINTER]` |
| 13:22:52 | DESKTOP-5UKMNV6 | Sales line | line 1408752: Hot Coffee Latte × 1 | BAR PRINTER | k-line 726 in send 578 at 13:23:04 `[BAR PRINTER]` |
| 13:22:56 | DESKTOP-5UKMNV6 | Sales line | line 1408753: Mineral Water Medium × 1 | BAR PRINTER | k-line 727 in send 578 at 13:23:04 `[BAR PRINTER]` |
| 13:23:02 | DESKTOP-5UKMNV6 | Sales line | line 1408754: Aglio E Olio Chicken × 1 | KITCHEN PRINTER | k-line 728 in send 578 at 13:23:04 `[KITCHEN PRINTER]` |
| 13:23:03 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408755: ~ Spaghetti × 1 | no KDS printer | — |
| 13:23:04 |  | Kitchen order | **Send 578** (salesId 186094, table at send Balkon B02) — 5 line(s): `[KITCHEN PRINTER]`×3, `[BAR PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 13:30:42 | DESKTOP-5UKMNV6 | Activity | Change PAX 3 |  |  |
| 13:46:45 | DESKTOP-5UKMNV6 | Sales line | line 1408796: Oreo Blended × 1 | BAR PRINTER | k-line 756 in send 586 at 13:46:47 `[BAR PRINTER]` |
| 13:46:47 |  | Kitchen order | **Send 586** (salesId 186094, table at send Balkon B02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 13:52:11 | DESKTOP-5UKMNV6 | Sales line | line 1408807: Hot Coffee Milk × 1 | BAR PRINTER | k-line 767 in send 590 at 13:52:13 `[BAR PRINTER]` |
| 13:52:13 |  | Kitchen order | **Send 590** (salesId 186094, table at send Balkon B02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 13:54:49 | order3 | Sales line | line 1408820: Avocado Mouse × 1 | cake printer  + KITCHEN PRINTER | **none** |
| 13:54:55 | order3 | Sales line | line 1408821: Sliced Pineapple Cake × 1 | cake printer  + KITCHEN PRINTER | **none** |
| 13:55:31 | order3 | Activity | POS Back Button in order view |  |  |
| 14:19:08 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 607,000 |  |  |
| 14:19:37 | DESKTOP-5UKMNV6 | Payment | Payment QRIS Mandiri (bill 186094) |  |  |

## 186111: Bar only

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 14:25:10 | DESKTOP-5UKMNV6 | Bill | **Bill 186111 opened** — table Balkon B07, DINE IN, closed |  |  |
| 14:25:17 | DESKTOP-5UKMNV6 | Sales line | line 1408869: Hot Americano × 1 | BAR PRINTER | k-line 797 in send 601 at 14:25:30 `[BAR PRINTER]` |
| 14:25:30 |  | Kitchen order | **Send 601** (salesId 186111, table at send Balkon B07) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 18:25:15 | DESKTOP-5UKMNV6 | Payment | Payment DUTY MEAL (bill 186111) |  |  |

## 186119: Pizza only

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 15:17:38 | DESKTOP-5UKMNV6 | Bill | **Bill 186119 opened** — table Balkon A02, DINE IN, closed |  |  |
| 15:17:47 | DESKTOP-5UKMNV6 | Sales line | line 1408942: Chicken Sausage & Mushroom Pizza × 1 | PIZZA PRINTER | k-line 847 in send 617 at 15:17:50 `[PIZZA PRINTER]` |
| 15:17:50 |  | Kitchen order | **Send 617** (salesId 186119, table at send Balkon A02) — 1 line(s): `[PIZZA PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 15:38:03 | DESKTOP-5UKMNV6 | Activity | POS Back Button in order view |  |  |
| 15:39:14 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 120,000 |  |  |
| 15:39:44 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186119) |  |  |

## 186071: Cake (shared with KITCHEN PRINTER)

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 10:27:25 | DESKTOP-5UKMNV6 | Bill | **Bill 186071 opened** — table Balkon B01, DINE IN, closed |  |  |
| 10:27:34 | DESKTOP-5UKMNV6 | Sales line | line 1408453: Sliced Klepon Cake × 2 | cake printer  + KITCHEN PRINTER | k-line 530 in send 525 at 10:27:56 `[cake printer KITCHEN PRINTER]` |
| 10:27:43 | DESKTOP-5UKMNV6 | Sales line | line 1408454: Fruit Pie Sliced × 1 | cake printer  | k-line 531 in send 525 at 10:27:56 `[cake printer ]` |
| 10:27:56 |  | Kitchen order | **Send 525** (salesId 186071, table at send Balkon B01) — 2 line(s): `[cake printer KITCHEN PRINTER]`×1, `[cake printer ]`×1 — bumped 0, completed 0 |  |  |
| 10:28:02 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 129,000 |  |  |
| 10:28:25 | DESKTOP-5UKMNV6 | Payment | Payment QRIS Mandiri (bill 186071) |  |  |

## 186083: Kitchen only, with modifier

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 12:00:40 | order3 | Bill | **Bill 186083 opened** — table HALL B01, DINE IN, closed |  |  |
| 12:00:55 | order3 | Sales line | line 1408562: Ayam Rica Kemangi × 1 | KITCHEN PRINTER | k-line 608 in send 543 at 12:01:06 `[KITCHEN PRINTER]` |
| 12:00:59 | order3 | Sales line | line 1408563: Nasi Goreng Arsik × 1 | KITCHEN PRINTER | k-line 609 in send 543 at 12:01:06 `[KITCHEN PRINTER]` |
| 12:01:00 | order3 | Sales line | ↳ line 1408564: - Ayam Kuning × 1 | no KDS printer | — |
| 12:01:06 |  | Kitchen order | **Send 543** (salesId 186083, table at send HALL B01) — 2 line(s): `[KITCHEN PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 13:18:41 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 140,000 |  |  |
| 13:19:06 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186083) |  |  |

## 186106: Gelato on BILL PRINTER (unexpected KDS printer)

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 14:04:09 | DESKTOP-5UKMNV6 | Bill | **Bill 186106 opened** — table Balkon B08, DINE IN, closed |  |  |
| 14:04:16 | DESKTOP-5UKMNV6 | Sales line | line 1408817: Gelato Single - 120 Gr × 1 | BILL PRINTER | k-line 772 in send 594 at 14:04:19 `[BILL PRINTER]` |
| 14:04:17 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408818: Strawberry Gelato × 1 | no KDS printer | — |
| 14:04:18 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408819: T.Skip × 1 | BILL PRINTER | k-line 773 in send 594 at 14:04:19 `[BILL PRINTER]` |
| 14:04:19 |  | Kitchen order | **Send 594** (salesId 186106, table at send Balkon B08) — 2 line(s): `[BILL PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 14:04:20 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 40,000 |  |  |
| 14:04:36 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186106) |  |  |

## 186122: Multi-station in one send (BAR + KITCHEN + PIZZA)

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 15:38:11 | order3 | Bill | **Bill 186122 opened** — table HALL C02, DINE IN, closed |  |  |
| 15:38:22 | order3 | Sales line | line 1408961: Hot Caramel Machiato × 1 | BAR PRINTER | k-line 860 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:38:25 | order3 | Sales line | line 1408962: Choco Chip Frappucino × 1 | BAR PRINTER | k-line 861 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:38:51 | order3 | Sales line | line 1408963: Iced Choco Latte × 2 | BAR PRINTER | k-line 862 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:38:55 | order3 | Sales line | line 1408964: Hot Sanger Espresso × 1 | BAR PRINTER | k-line 863 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:39:02 | order3 | Sales line | line 1408965: Hot Choco Latte × 1 | BAR PRINTER | k-line 864 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:39:05 | order3 | Sales line | line 1408966: Iced Taro Latte × 1 | BAR PRINTER | k-line 865 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:39:08 | order3 | Sales line | line 1408967: Mushroom Cream Soup × 2 | KITCHEN PRINTER | k-line 866 in send 624 at 15:39:31 `[KITCHEN PRINTER]` |
| 15:39:18 | order3 | Sales line | line 1408968: Chicken Ham and Cheese Pizza × 1 | PIZZA PRINTER | k-line 867 in send 624 at 15:39:31 `[PIZZA PRINTER]` |
| 15:39:22 | order3 | Sales line | line 1408969: Air Hangat × 1 | BAR PRINTER | k-line 868 in send 624 at 15:39:31 `[BAR PRINTER]` |
| 15:39:30 | order3 | Sales line | ↳ line 1408970: MENDIDIH BUAT SUSU × 1 | no KDS printer | — |
| 15:39:31 |  | Kitchen order | **Send 624** (salesId 186122, table at send HALL C02) — 9 line(s): `[BAR PRINTER]`×7, `[KITCHEN PRINTER]`×1, `[PIZZA PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 17:07:09 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 475,000 |  |  |
| 17:07:13 | DESKTOP-5UKMNV6 | Payment | Payment QRIS Mandiri (bill 186122) |  |  |

## 186084: Additional orders, free-text instructions, void before done, unrouted retail cheese

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 12:12:38 | order4 | Bill | **Bill 186084 opened** — table HALL C04, DINE IN, closed |  |  |
| 12:12:46 | order4 | Sales line | line 1408577: Beef and Mushroom Pizza × 1 | PIZZA PRINTER | k-line 619 in send 548 at 12:13:33 `[PIZZA PRINTER]` |
| 12:12:49 | order4 | Sales line | line 1408578: Creamy Chicken × 1 | KITCHEN PRINTER | k-line 620 in send 548 at 12:13:33 `[KITCHEN PRINTER]` |
| 12:12:50 | order4 | Sales line | ↳ line 1408579: ~ Spaghetti × 1 | no KDS printer | — |
| 12:13:10 | order4 | Sales line | line 1408580: Hot Kopi Gula Aren × 1 | BAR PRINTER | k-line 621 in send 548 at 12:13:33 `[BAR PRINTER]` |
| 12:13:18 | order4 | Sales line | ↳ line 1408581: AREN NYA 5ML AJA × 1 | no KDS printer | — |
| 12:13:23 | order4 | Sales line | line 1408582: Hot Cinnamon Coffee × 1 | BAR PRINTER | k-line 622 in send 548 at 12:13:33 `[BAR PRINTER]` |
| 12:13:28 | order4 | Sales line | ↳ line 1408583: JGN MANIS KALI × 1 | no KDS printer | — |
| 12:13:33 |  | Kitchen order | **Send 548** (salesId 186084, table at send HALL C04) — 4 line(s): `[PIZZA PRINTER]`×1, `[KITCHEN PRINTER]`×1, `[BAR PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 12:14:54 | order4 | Sales line | line 1408599: Potato Wedges × 1 | KITCHEN PRINTER | k-line 630 in send 551 at 12:15:00 `[KITCHEN PRINTER]` |
| 12:14:59 | order4 | Sales line | ↳ line 1408600: JGN ASIN KALI × 1 | no KDS printer | — |
| 12:15:00 |  | Kitchen order | **Send 551** (salesId 186084, table at send HALL C04) — 1 line(s): `[KITCHEN PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 12:24:18 | order4 | Activity | Void before done 1 Hot Coffee Milk |  |  |
| 12:24:23 | order4 | Sales line | line 1408628: Hot Coffee Latte × 1 | BAR PRINTER | k-line 649 in send 559 at 12:24:29 `[BAR PRINTER]` |
| 12:24:28 | order4 | Sales line | line 1408629: Take Away Hot Drink × 1 | BAR PRINTER | k-line 650 in send 559 at 12:24:29 `[BAR PRINTER]` |
| 12:24:29 |  | Kitchen order | **Send 559** (salesId 186084, table at send HALL C04) — 2 line(s): `[BAR PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 12:28:06 | DESKTOP-5UKMNV6 | Activity | Change PAX 2 |  |  |
| 13:12:36 | DESKTOP-5UKMNV6 | Activity | Change PAX 3 |  |  |
| 13:14:55 | DESKTOP-5UKMNV6 | Activity | POS Back Button in order view |  |  |
| 13:15:09 | DESKTOP-5UKMNV6 | Sales line | line 1408729: Beef Sausage Pack × 1 | KITCHEN PRINTER | k-line 713 in send 574 at 13:15:17 `[KITCHEN PRINTER]` |
| 13:15:11 | DESKTOP-5UKMNV6 | Sales line | line 1408730: Chicken Sausage Pack × 1 | KITCHEN PRINTER | k-line 714 in send 574 at 13:15:17 `[KITCHEN PRINTER]` |
| 13:15:16 | DESKTOP-5UKMNV6 | Sales line | line 1408731: Tomme de Sinabung × 25 | no KDS printer | — |
| 13:15:17 |  | Kitchen order | **Send 574** (salesId 186084, table at send HALL C04) — 2 line(s): `[KITCHEN PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 13:15:17 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 657,000 |  |  |
| 13:15:59 | DESKTOP-5UKMNV6 | Payment | Payment QRIS Mandiri (bill 186084) |  |  |

## 186101,186102: Table change and item transfers between two bills

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 13:32:42 | order4 | Bill | **Bill 186102 opened** — table Balkon B05, DINE IN, closed |  |  |
| 13:32:53 | order4 | Sales line | line 1408794: Three Cheese Pizza × 1 — arRemark `TRNS FROM Balkon B05 by [staff]` | PIZZA PRINTER | k-line 754 in send 585 at 13:33:00 `[PIZZA PRINTER]` |
| 13:32:56 | order4 | Sales line | line 1408795: Pepperoni Pizza × 1 — arRemark `TRNS FROM Balkon B05 by [staff]` | PIZZA PRINTER | k-line 755 in send 585 at 13:33:00 `[PIZZA PRINTER]` |
| 13:33:00 |  | Kitchen order | **Send 585** (salesId 186102, table at send HALL C04) — 2 line(s): `[PIZZA PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 13:33:01 | order3 | Bill | **Bill 186101 opened** — table Balkon B05, DINE IN, closed |  |  |
| 13:33:09 | order3 | Sales line | line 1408786: Chicken Ham and Cheese Pizza × 1 | PIZZA PRINTER | k-line 748 in send 584 at 13:33:51 `[PIZZA PRINTER]` |
| 13:33:17 | order3 | Sales line | line 1408787: Creamy Salmon × 1 | KITCHEN PRINTER | k-line 749 in send 584 at 13:33:51 `[KITCHEN PRINTER]` |
| 13:33:18 | order3 | Sales line | ↳ line 1408788: ~ Fettuccine × 1 | no KDS printer | — |
| 13:33:25 | order3 | Sales line | line 1408789: Bakaran Karo × 1 | KITCHEN PRINTER | k-line 750 in send 584 at 13:33:51 `[KITCHEN PRINTER]` |
| 13:33:26 | order3 | Sales line | ↳ line 1408790: - Minute Steak × 1 | no KDS printer | — |
| 13:33:36 | order3 | Sales line | line 1408791: Iced Caramel Machiato × 1 | BAR PRINTER | k-line 751 in send 584 at 13:33:51 `[BAR PRINTER]` |
| 13:33:40 | order3 | Sales line | line 1408792: Warm Milo Fresh Milk × 1 | BAR PRINTER | k-line 752 in send 584 at 13:33:51 `[BAR PRINTER]` |
| 13:33:44 | order3 | Sales line | line 1408793: Hot Tea Rosemary × 1 | BAR PRINTER | k-line 753 in send 584 at 13:33:51 `[BAR PRINTER]` |
| 13:33:51 |  | Kitchen order | **Send 584** (salesId 186101, table at send Balkon A04) — 6 line(s): `[PIZZA PRINTER]`×1, `[KITCHEN PRINTER]`×2, `[BAR PRINTER]`×3 — bumped 0, completed 0 |  |  |
| 14:28:30 | order2 | Sales line | line 1408879: Take Away Food × 1 | KITCHEN PRINTER | k-line 806 in send 604 at 14:28:31 `[KITCHEN PRINTERasian printer]` |
| 14:28:31 |  | Kitchen order | **Send 604** (salesId 186101, table at send Balkon A04) — 1 line(s): `[KITCHEN PRINTERasian printer]`×1 — bumped 0, completed 0 |  |  |
| 14:33:31 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 396,000 |  |  |
| 14:33:42 | DESKTOP-5UKMNV6 | Activity | Change table from Balkon A04 to Balkon B05 |  |  |
| 14:34:08 | DESKTOP-5UKMNV6 | Activity | POS Back Button in order view |  |  |
| 14:38:12 | order2 | Sales line | line 1408892: Take Away Food × 1 — arRemark `TRNS FROM Balkon B05 by [staff]` | KITCHEN PRINTER | k-line 817 in send 607 at 14:38:13 `[KITCHEN PRINTERasian printer]` |
| 14:38:13 |  | Kitchen order | **Send 607** (salesId 186102, table at send HALL C04) — 1 line(s): `[KITCHEN PRINTERasian printer]`×1 — bumped 0, completed 0 |  |  |
| 14:49:45 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 230,000 |  |  |
| 14:50:07 | DESKTOP-5UKMNV6 | Activity | Change table from HALL C04 to Balkon B05 |  |  |
| 15:55:24 | DESKTOP-5UKMNV6 | Activity | Transfer 1  Three Cheese Pizza to TBL Balkon B05 from TBL Balkon B05 |  |  |
| 15:55:25 | DESKTOP-5UKMNV6 | Activity | Transfer 1  Pepperoni Pizza to TBL Balkon B05 from TBL Balkon B05 |  |  |
| 15:55:27 | DESKTOP-5UKMNV6 | Activity | Transfer 1  Take Away Food to TBL Balkon B05 from TBL Balkon B05 |  |  |
| 15:55:33 | DESKTOP-5UKMNV6 | Activity | Change PAX 0 |  |  |
| 15:55:36 | DESKTOP-5UKMNV6 | Sales line | line 1408973: Take Away Food × 1 (now on bill 186102) | KITCHEN PRINTER | k-line 869 in send 625 at 15:55:38 `[KITCHEN PRINTERasian printer]` |
| 15:55:38 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186102) |  |  |
| 15:55:38 |  | Kitchen order | **Send 625** (salesId 186102, table at send Balkon B05) — 1 line(s): `[KITCHEN PRINTERasian printer]`×1 — bumped 0, completed 0 |  |  |
| 15:55:58 | DESKTOP-5UKMNV6 | Activity | POS Back Button in order view |  |  |
| 16:59:59 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186101) |  |  |

## 186135,186136,186138: Transfer chain, both target bills voided after send

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 17:37:26 | order4 | Bill | **Bill 186135 opened** — table HALL D03, DINE IN, closed |  |  |
| 17:37:34 | order4 | Sales line | line 1409052: Tasak Telu × 1 | KITCHEN PRINTER | k-line 915 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:37:38 | order4 | Sales line | line 1409053: Laksa Karo × 1 | KITCHEN PRINTER | k-line 916 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:37:43 | order4 | Sales line | ↳ line 1409054: ganti ayam × 1 | no KDS printer | — |
| 17:37:47 | order4 | Sales line | line 1409055: Grilled Salmon Fried Rice × 1 | KITCHEN PRINTER | k-line 917 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:37:53 | order4 | Sales line | line 1409056: Aglio E Olio Chicken × 1 | KITCHEN PRINTER | k-line 918 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:37:54 | order4 | Sales line | ↳ line 1409057: ~ Spaghetti × 1 | no KDS printer | — |
| 17:37:57 | order4 | Sales line | line 1409058: Air Hangat × 6 | BAR PRINTER | k-line 919 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:38:02 | order4 | Sales line | line 1409059: Extra Ice Cube × 1 | BAR PRINTER | k-line 920 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:38:07 | order4 | Sales line | ↳ line 1409060: pake air × 1 | no KDS printer | — |
| 17:38:10 | order4 | Sales line | line 1409061: BBQ Chicken Wings × 2 | KITCHEN PRINTER | k-line 921 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:16 | order4 | Sales line | line 1409062: Beef Kecombrang Fried Rice × 1 | KITCHEN PRINTER | k-line 922 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:21 | order4 | Sales line | line 1409063: Gundaling Fried Rice × 1 | KITCHEN PRINTER | k-line 923 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:22 | order4 | Sales line | ↳ line 1409064: - Minute Steak × 1 | no KDS printer | — |
| 17:38:24 | order4 | Sales line | ↳ line 1409065: - Ayam Kuning × 1 | no KDS printer | — |
| 17:38:30 | order4 | Sales line | line 1409066: Nasi Goreng Arsik × 1 | KITCHEN PRINTER | k-line 929 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:31 | order4 | Sales line | ↳ line 1409067: - Ayam Kuning × 1 | no KDS printer | — |
| 17:38:36 | order4 | Sales line | line 1409068: Nasi Campur Karo × 1 | KITCHEN PRINTER | k-line 925 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:43 | order4 | Sales line | line 1409069: Nasi Putih × 1 | KITCHEN PRINTER | k-line 926 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:45 | order4 | Sales line | line 1409070: Telur Mata Sapi × 3 | KITCHEN PRINTER + asian printer | k-line 927 in send 639 at 17:40:00 `[KITCHEN PRINTERasian printer]` |
| 17:38:52 | order4 | Sales line | line 1409071: Ikan Arsik × 1 | KITCHEN PRINTER | k-line 928 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:56 | order4 | Sales line | line 1409072: Nasi Goreng Arsik × 1 (now on bill 186138) — arRemark `TRNS FROM Balkon B08 by [staff]` | KITCHEN PRINTER | k-line 924 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:38:57 | order4 | Sales line | ↳ line 1409073: - Ayam Kuning × 1 (now on bill 186138) — arRemark `TRNS FROM Balkon B08by [staff]` | no KDS printer | — |
| 17:39:03 | order4 | Sales line | line 1409074: Iced Coffee Latte × 1 | BAR PRINTER | k-line 930 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:09 | order4 | Sales line | line 1409075: Cold Brew × 1 | BAR PRINTER | k-line 931 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:13 | order4 | Sales line | line 1409076: Warm Fresh Milk × 1 | BAR PRINTER | k-line 932 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:15 | order4 | Sales line | line 1409077: Warm Honey Ginger Fresh Milk × 1 | BAR PRINTER | k-line 933 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:22 | order4 | Sales line | line 1409078: Gundaling Hot Dog × 1 (now on bill 186136) — arRemark `TRNS FROM HALL F02 by [staff]` | KITCHEN PRINTER | k-line 934 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:39:26 | order4 | Sales line | line 1409079: Mixed Platter × 1 | KITCHEN PRINTER | k-line 935 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:39:31 | order4 | Sales line | line 1409080: Aglio E Olio Salmon × 1 | KITCHEN PRINTER | k-line 936 in send 639 at 17:40:00 `[KITCHEN PRINTER]` |
| 17:39:32 | order4 | Sales line | ↳ line 1409081: ~ Spaghetti × 1 | no KDS printer | — |
| 17:39:39 | order4 | Sales line | line 1409082: Iced Tea Daun Sirih × 1 | BAR PRINTER | k-line 937 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:44 | order4 | Sales line | ↳ line 1409083: jngn manis kali × 1 | no KDS printer | — |
| 17:39:48 | order4 | Sales line | line 1409084: Iced Tea Cikala × 1 | BAR PRINTER | k-line 938 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:53 | order4 | Sales line | ↳ line 1409085: jgn manis kali × 1 | no KDS printer | — |
| 17:39:56 | order4 | Sales line | line 1409086: Iced Tea × 1 | BAR PRINTER | k-line 939 in send 639 at 17:40:00 `[BAR PRINTER]` |
| 17:39:57 | order4 | Sales line | ↳ line 1409087: ~ Jangan Pake Gula × 1 | no KDS printer | — |
| 17:40:00 |  | Kitchen order | **Send 639** (salesId 186135, table at send HALL F02) — 25 line(s): `[KITCHEN PRINTER]`×15, `[BAR PRINTER]`×9, `[KITCHEN PRINTERasian printer]`×1 — bumped 0, completed 0 |  |  |
| 17:55:50 | DESKTOP-5UKMNV6 | Bill | **Bill 186136 opened** — table Balkon B08, DINE IN, **void check** (Sold out item), closed |  |  |
| 17:55:55 | DESKTOP-5UKMNV6 | Activity | Transfer 1  Gundaling Hot Dog to TBL HALL F02 from TBL HALL F02 |  |  |
| 17:56:18 | DESKTOP-5UKMNV6 | Activity | Change table from HALL F02 to Balkon B08 |  |  |
| 18:02:10 | order2 | Activity | Change PAX 10 |  |  |
| 18:02:27 | DESKTOP-5UKMNV6 | Activity | Transfer 1  Nasi Goreng Arsik to TBL HALL F02 from TBL HALL F02 |  |  |
| 18:02:36 | DESKTOP-5UKMNV6 | Sales line | line 1409089: Nasi Ayam Bakar Arsik × 1 | KITCHEN PRINTER | k-line 940 in send 640 at 18:02:37 `[KITCHEN PRINTER]` |
| 18:02:37 |  | Kitchen order | **Send 640** (salesId 186135, table at send HALL F02) — 1 line(s): `[KITCHEN PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 18:03:06 | DESKTOP-5UKMNV6 | Bill | **Bill 186138 opened** — table Balkon B08, DINE IN, **void check** (Wrong input), closed |  |  |
| 18:03:07 | DESKTOP-5UKMNV6 | Activity | Transfer 1  - Ayam Kuning  to TBL Balkon B08 from TBL Balkon B08 |  |  |
| 18:19:18 | DESKTOP-5UKMNV6 | Activity | Change table from HALL F02 to HALL D03 |  |  |
| 18:25:34 | DESKTOP-5UKMNV6 | Activity | Change PAX 0 |  |  |
| 18:26:04 | DESKTOP-5UKMNV6 | Activity | Change PAX 0 |  |  |
| 18:27:25 | DESKTOP-5UKMNV6 | Activity | Change PAX 9 |  |  |
| 19:00:52 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 1,472,000 |  |  |
| 19:04:36 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186135) |  |  |

## 186076,186078: Unlogged merge (cinnamon coffees) and twelve sends on one bill

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 11:17:26 | order2 | Bill | **Bill 186076 opened** — table Balkon B02, DINE IN, closed |  |  |
| 11:17:38 | order2 | Sales line | line 1408483: Iced Cinnamon Coffee × 3 (now on bill 186078) | BAR PRINTER | **none** |
| 11:17:52 | order2 | Sales line | line 1408484: Hot Cinnamon Coffee × 1 (now on bill 186078) | BAR PRINTER | **none** |
| 11:17:55 |  | Kitchen order | **Send 531** (salesId 186076, table at send Balkon B02) — 2 line(s): `[BAR PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 11:24:17 | order2 | Bill | **Bill 186078 opened** — table HALL F02, DINE IN, closed |  |  |
| 11:24:36 | order2 | Sales line | line 1408487: Creamy Chicken × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 555 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:24:37 | order2 | Sales line | ↳ line 1408488: ~ Fettuccine × 1 (now on bill 186078) | no KDS printer | — |
| 11:24:38 | order2 | Sales line | line 1408489: Creamy Chicken × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 554 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:24:38 | order2 | Sales line | ↳ line 1408490: ~ Spaghetti × 1 (now on bill 186078) | no KDS printer | — |
| 11:24:40 | order2 | Sales line | line 1408491: Creamy Salmon × 2 (now on bill 186078) | KITCHEN PRINTER | k-line 556 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:24:41 | order2 | Sales line | ↳ line 1408492: ~ Fettuccine × 2 (now on bill 186078) | no KDS printer | — |
| 11:24:44 | order2 | Sales line | line 1408493: Italian Meat Ball Pasta × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 557 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:24:45 | order2 | Sales line | ↳ line 1408494: ~ Spaghetti × 1 (now on bill 186078) | no KDS printer | — |
| 11:24:50 | order2 | Sales line | line 1408495: Aglio E Olio Chicken × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 558 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:24:50 | order2 | Sales line | ↳ line 1408496: ~ Spaghetti × 1 (now on bill 186078) | no KDS printer | — |
| 11:24:51 | order2 | Sales line | ↳ line 1408497: ~ Cabe Pisah × 1 (now on bill 186078) | KITCHEN PRINTER | **none** |
| 11:24:59 | order2 | Sales line | line 1408498: Sapi Panggang Karo Pasta × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 559 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:24:59 | order2 | Sales line | ↳ line 1408499: ~ Spaghetti × 1 (now on bill 186078) | no KDS printer | — |
| 11:25:04 | order2 | Sales line | line 1408500: Iga Bakar Karo × 2 (now on bill 186078) | KITCHEN PRINTER | k-line 560 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:13 | order2 | Sales line | line 1408501: Gundaling Hot Dog × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 561 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:19 | order2 | Sales line | line 1408502: Bbq Beef Ribs × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 562 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:25 | order2 | Sales line | line 1408503: French Fries × 2 (now on bill 186078) | KITCHEN PRINTER | k-line 563 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:29 | order2 | Sales line | line 1408504: Mixed Platter × 2 (now on bill 186078) | KITCHEN PRINTER | k-line 564 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:37 | order2 | Sales line | line 1408505: Grilled Salmon Fried Rice × 4 (now on bill 186078) | KITCHEN PRINTER | k-line 565 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:38 | order2 | Sales line | ↳ line 1408506: ~ Cabe Pisah × 4 (now on bill 186078) | KITCHEN PRINTER | **none** |
| 11:25:47 | order2 | Sales line | line 1408507: Chicken Parmigiana × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 566 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:25:59 | order2 | Sales line | line 1408508: Cold Brew × 1 (now on bill 186078) | BAR PRINTER | k-line 567 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:01 | order2 | Sales line | line 1408509: Iced Sanger Espresso × 1 (now on bill 186078) | BAR PRINTER | k-line 568 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:11 | order2 | Sales line | line 1408510: Iced Kopi Gula Aren × 3 (now on bill 186078) | BAR PRINTER | k-line 569 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:17 | order2 | Sales line | line 1408511: Hot Kopi Gula Aren × 1 (now on bill 186078) | BAR PRINTER | k-line 570 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:22 | order2 | Sales line | line 1408512: Iced Milo Fresh Milk × 1 (now on bill 186078) | BAR PRINTER | k-line 571 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:28 | order2 | Sales line | line 1408513: Hot Choco Latte × 6 (now on bill 186078) | BAR PRINTER | k-line 572 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:38 | order2 | Sales line | line 1408514: Hot Caramel Latte × 1 (now on bill 186078) | BAR PRINTER | k-line 573 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:26:44 | order2 | Sales line | line 1408515: Iced Choco Latte × 2 (now on bill 186078) | BAR PRINTER | k-line 574 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:27:02 | order2 | Sales line | line 1408516: Iced Caramel Latte × 1 (now on bill 186078) | BAR PRINTER | k-line 575 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:27:06 | order2 | Sales line | line 1408517: Hot Coffee Latte × 1 (now on bill 186078) | BAR PRINTER | k-line 576 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:27:08 | order2 | Sales line | line 1408518: Hot Tea × 1 (now on bill 186078) | BAR PRINTER | k-line 577 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:27:10 | order2 | Sales line | line 1408519: Iced Tea Markisa × 1 (now on bill 186078) | BAR PRINTER | k-line 578 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:27:17 | order2 | Sales line | line 1408520: Iced Tea × 1 (now on bill 186078) | BAR PRINTER | k-line 579 in send 533 at 11:30:00 `[BAR PRINTER]` |
| 11:27:18 | order2 | Sales line | ↳ line 1408521: ~ Jangan Pake Gula × 1 (now on bill 186078) | no KDS printer | — |
| 11:27:28 | order2 | Sales line | line 1408522: Creme Brulee × 2 (now on bill 186078) | cake printer  + KITCHEN PRINTER | k-line 580 in send 533 at 11:30:00 `[cake printer KITCHEN PRINTER]` |
| 11:27:39 | order2 | Sales line | line 1408523: Mushroom Cream Soup × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 581 in send 533 at 11:30:00 `[KITCHEN PRINTER]` |
| 11:30:00 |  | Kitchen order | **Send 533** (salesId 186078, table at send HALL F02) — 28 line(s): `[KITCHEN PRINTER]`×14, `[BAR PRINTER]`×13, `[cake printer KITCHEN PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 11:40:12 | order2 | Sales line | line 1408524: Iced Tea Markisa × 1 (now on bill 186078) | BAR PRINTER | k-line 582 in send 534 at 11:40:14 `[BAR PRINTER]` |
| 11:40:14 |  | Kitchen order | **Send 534** (salesId 186078, table at send HALL F02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 11:45:43 | order2 | Sales line | line 1408525: Creamy Chicken × 1 (now on bill 186078) | KITCHEN PRINTER | k-line 583 in send 535 at 11:45:45 `[KITCHEN PRINTER]` |
| 11:45:43 | order2 | Sales line | ↳ line 1408526: ~ Spaghetti × 1 (now on bill 186078) | no KDS printer | — |
| 11:45:45 |  | Kitchen order | **Send 535** (salesId 186078, table at send HALL F02) — 1 line(s): `[KITCHEN PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 11:49:24 | order2 | Sales line | line 1408528: Extra Cabe Bakso × 1 (now on bill 186078) | KITCHEN PRINTER + asian printer | k-line 584 in send 536 at 11:49:25 `[KITCHEN PRINTERasian printer]` |
| 11:49:25 |  | Kitchen order | **Send 536** (salesId 186078, table at send HALL F02) — 1 line(s): `[KITCHEN PRINTERasian printer]`×1 — bumped 0, completed 0 |  |  |
| 11:55:04 | order2 | Activity | POS Back Button in order view |  |  |
| 11:57:44 | order2 | Sales line | line 1408535: Hot Americano × 1 (now on bill 186078) | BAR PRINTER | k-line 589 in send 538 at 11:57:47 `[BAR PRINTER]` |
| 11:57:47 |  | Kitchen order | **Send 538** (salesId 186078, table at send HALL F02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 12:01:17 | order2 | Sales line | line 1408550: Mineral Water Medium × 1 (now on bill 186078) | BAR PRINTER | k-line 600 in send 540 at 12:01:19 `[BAR PRINTER]` |
| 12:01:19 |  | Kitchen order | **Send 540** (salesId 186078, table at send HALL F02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 12:09:05 | order4 | Sales line | line 1408568: Hot Tea × 1 (now on bill 186078) | BAR PRINTER | k-line 612 in send 546 at 12:09:07 `[BAR PRINTER]` |
| 12:09:07 |  | Kitchen order | **Send 546** (salesId 186078, table at send HALL F02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 12:09:44 | order2 | Sales line | line 1408566: Hot Americano × 1 (now on bill 186078) | BAR PRINTER | k-line 611 in send 545 at 12:09:59 `[BAR PRINTER]` |
| 12:09:58 | order2 | Sales line | ↳ line 1408567: DIBAGI 2 JADI 2 GELAS × 1 (now on bill 186078) | no KDS printer | — |
| 12:09:59 |  | Kitchen order | **Send 545** (salesId 186078, table at send HALL F02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 12:24:32 | DESKTOP-5UKMNV6 | Sales line | line 1408569: Gelato Flavours - 120 Gr × 1 (now on bill 186078) | BILL PRINTER | k-line 616 in send 547 at 12:24:50 `[BILL PRINTER]` |
| 12:24:34 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408570: G. Strawberry × 1 (now on bill 186078) | no KDS printer | — |
| 12:24:36 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408571: G.Coffee × 1 (now on bill 186078) | BILL PRINTER | k-line 617 in send 547 at 12:24:50 `[BILL PRINTER]` |
| 12:24:38 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408572: T.Skip × 1 (now on bill 186078) | BILL PRINTER | k-line 618 in send 547 at 12:24:50 `[BILL PRINTER]` |
| 12:24:40 | DESKTOP-5UKMNV6 | Sales line | line 1408573: Gelato Flavours - 120 Gr × 1 (now on bill 186078) | BILL PRINTER | k-line 613 in send 547 at 12:24:50 `[BILL PRINTER]` |
| 12:24:43 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408574: G.Coffee × 1 (now on bill 186078) | BILL PRINTER | k-line 614 in send 547 at 12:24:50 `[BILL PRINTER]` |
| 12:24:47 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408575: S.Strawberry × 1 (now on bill 186078) | no KDS printer | — |
| 12:24:48 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408576: T.Skip × 1 (now on bill 186078) | BILL PRINTER | k-line 615 in send 547 at 12:24:50 `[BILL PRINTER]` |
| 12:24:50 |  | Kitchen order | **Send 547** (salesId 186078, table at send HALL F02) — 6 line(s): `[BILL PRINTER]`×6 — bumped 0, completed 0 |  |  |
| 12:26:12 | DESKTOP-5UKMNV6 | Sales line | line 1408584: Gelato Single - 120 Gr × 1 (now on bill 186078) | BILL PRINTER | k-line 623 in send 549 at 12:26:17 `[BILL PRINTER]` |
| 12:26:14 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408585: Strawberry Gelato × 1 (now on bill 186078) | no KDS printer | — |
| 12:26:15 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408586: T.Skip × 1 (now on bill 186078) | BILL PRINTER | k-line 624 in send 549 at 12:26:17 `[BILL PRINTER]` |
| 12:26:17 |  | Kitchen order | **Send 549** (salesId 186078, table at send HALL F02) — 2 line(s): `[BILL PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 12:27:14 | DESKTOP-5UKMNV6 | Activity | Change PAX 20 |  |  |
| 12:27:49 | DESKTOP-5UKMNV6 | Activity | Change PAX 25 |  |  |
| 12:29:13 | DESKTOP-5UKMNV6 | Sales line | line 1408601: Gelato Single - 120 Gr × 1 (now on bill 186078) | BILL PRINTER | k-line 631 in send 552 at 12:29:21 `[BILL PRINTER]` |
| 12:29:19 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408602: Sweet Potato Gelato × 1 (now on bill 186078) | no KDS printer | — |
| 12:29:20 | DESKTOP-5UKMNV6 | Sales line | ↳ line 1408603: T.Skip × 1 (now on bill 186078) | BILL PRINTER | k-line 632 in send 552 at 12:29:21 `[BILL PRINTER]` |
| 12:29:21 |  | Kitchen order | **Send 552** (salesId 186078, table at send HALL F02) — 2 line(s): `[BILL PRINTER]`×2 — bumped 0, completed 0 |  |  |
| 12:46:10 | order2 | Activity | POS Back Button in order view |  |  |
| 13:05:30 | DESKTOP-5UKMNV6 | Activity | Change PAX 21 |  |  |
| 13:44:19 | DESKTOP-5UKMNV6 | Activity | POS Back Button in order view |  |  |
| 13:51:01 | order2 | Sales line | line 1408812: Iced Tea × 1 (now on bill 186078) | BAR PRINTER | k-line 770 in send 592 at 13:51:06 `[BAR PRINTER]` |
| 13:51:03 | order2 | Sales line | ↳ line 1408813: ~ Gula Pisah × 1 (now on bill 186078) | no KDS printer | — |
| 13:51:06 |  | Kitchen order | **Send 592** (salesId 186078, table at send HALL F02) — 1 line(s): `[BAR PRINTER]`×1 — bumped 0, completed 0 |  |  |
| 14:09:55 | DESKTOP-5UKMNV6 | Activity | Print guest check with total of 3,550,000 |  |  |
| 14:09:56 | DESKTOP-5UKMNV6 | Activity | POS Back Button in order view |  |  |
| 14:14:55 | DESKTOP-5UKMNV6 | Payment | Payment Mandiri EDC (bill 186078) |  |  |

## 186072: Take Away Food routed to legacy asian printer

| Time (terminal clock) | Terminal | Source | Event | Expected KDS (current config) | Kitchen record |
|---|---|---|---|---|---|
| 10:28:51 | DESKTOP-5UKMNV6 | Bill | **Bill 186072 opened** — table Balkon B01, DINE IN, closed |  |  |
| 10:29:06 | DESKTOP-5UKMNV6 | Sales line | line 1408461: Take Away Food × 3 | KITCHEN PRINTER | k-line 536 in send 527 at 10:29:09 `[KITCHEN PRINTERasian printer]` |
| 10:29:09 | DESKTOP-5UKMNV6 | Payment | Payment CASH (bill 186072) |  |  |
| 10:29:09 |  | Kitchen order | **Send 527** (salesId 186072, table at send Balkon B01) — 1 line(s): `[KITCHEN PRINTERasian printer]`×1 — bumped 0, completed 0 |  |  |

