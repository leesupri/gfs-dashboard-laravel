# 07. Kitchen Operations: operational UX

## Method

**Data**

- Pages were rendered from a masked SQLite copy of the kitchen tables (Christmas trade up to 24 Dec 23:40).
- All other connections were blocked. No collector or integrity check was run, and nothing was written to the populated database.

**Personas:** ten permission bundles (Administrator, Manager, Supervisor, Cashier, Waiter, Kitchen, Bar, Expo, Runner, Restricted). The portal has no roles, so these are realistic grant sets.

**Station modes on the copy**

| Station | Mode |
|---|---|
| BAR | Acknowledgement only |
| PIZZA | Full (preparation tracking) |
| MAIN, GELATO, CAKE and the rest | Observation only |

**Wall displays**

- The `?display=1` pages were photographed at 1920×1080 and 1024×768, light and dark, with the recorded feed responses replayed (`screenshots-display/`).
- **Note:** the earlier "monitor-screen" shots used `?screen=1`, which is the polling flag, not the display layout. Those are the station page inside the shell.
- In the replays the clock and "Last refresh" disagree, because the feed was recorded at 23:40 and photographed later. This is an artefact, not an application issue.

## The key question

> *"When someone says the kitchen ticket did not come out, can a manager investigate without opening the database?"*

**Answer: yes, with friction. PARTIAL.**

### The path a manager follows today (verified on the copy)

1. Open **Order Investigation** and type the bill number. The default reference type is "Sales ID (bill)".
   - A reference search ignores the date range ("A reference needs no dates"), so yesterday's bill is found even though the form shows today's dates.
2. Press **Search**. This gives a one-row result (bill, table, opened, lines, kitchen orders, flags such as "3 exception(s) · print requests · closed").
3. Click the bill. The bill page gives, without SQL:
   - Bill identity, with original and current table and movements;
   - **Sales items**, each line with its kitchen-record evidence;
   - **Station routing**: where each item should go and why;
   - **Kitchen records**: what Quinos' kitchen table holds;
   - **Print activity**: reprint and print requests;
   - Recovery, bill movements, cancellation history;
   - the **evidence timeline** (42 events on 186154);
   - **Investigation findings** (16) and **Exceptions and incidents** (3).
4. From there: the Order Journey report, the exception detail, an Excel workbook (Administrator and Manager) and raw snapshots (with `kitchen.investigation.raw`).

Station staff with the permission also have an **Investigate bill** link on every monitor card.

**What the manager can conclude**

- Whether the sale reached Quinos' kitchen table: observed, or not observed.
- Which station the routing points to.
- Whether a reprint was requested.
- That paper printing itself cannot be observed: "Quinos does not record paper printing". This is stated honestly.

### Friction

| # | Friction | Evidence |
|---|---|---|
| 1 | **The answer is at the bottom.** The page opens with identity and the full item list. Findings and Exceptions come after the 42-event timeline. There is no one-line verdict per item at the top ("2 of 21 items: no kitchen record observed"). | Headings of `investigation-186154` |
| 2 | **Each line repeats three caveats**: "Configuration not observed… treated as known" (21×), "connect-all-printers variant… not verified" (13×), "Quinos does not record paper printing" (21×). The page is 423 KB for 186154, and 1.09 MB for 186078. | `07` / `09` |
| 3 | **The direct-payment context is not on the bill page.** "Consistent with accepted direct payment" appears on the exception detail (KEX-000115) and the Missing Records report. It does not appear on Order Investigation or the Exception Centre list. A manager who starts from the bill does not see why 186154's Gelato lines are expected to have no kitchen record. | `grep` of the rendered pages: investigation-186154 0, exception-186154 1, missing-records 3, exceptions list 0 |
| 4 | **Three interactions to reach a bill:** type, search, click. A single exact reference does not open the bill directly. There is no bill box on the Overview or Exception Centre. | `InvestigationController@index` (no redirect) |
| 5 | Evidence chips and section tabs are small on phones (26 px chips, 15 px links). | `05`, RESP-01 |

## Six bills rechecked (masked copy; no recalculation run)

| Bill | Sales lines (snapshot) | Kitchen sends | Exceptions on the copy | Investigation page | Remarks |
|---|---|---|---|---|---|
| 186108 | 32 | 3 | 7 × TXN_PROBABLE_NOT_OBSERVED, 1 BILL_INCIDENT | 200, 482 ms, 604 KB | "Probable missing kitchen record" stays *probable*, not confirmed; incident grouping intact |
| 186094 | 16 | 4 | 2 × TXN_PROBABLE_NOT_OBSERVED, 1 BILL_INCIDENT | 200, 300 ms | as above |
| 186101 | 12 | 2 | none | 200, 275 ms | Clean bill shown as clean, with no invented finding |
| 186078 | 64 | 12 | 2 × TXN_UNLOGGED_MOVE_CANDIDATE | 200, 806 ms, 1.09 MB | Movement *candidate* (not asserted); the largest page |
| 185729 | 0 (outside sales coverage) | 2 | TXN_DUPLICATE_KITCHEN_RECORD, TXN_KITCHEN_LINE_UNLINKED (3 rows) | 200, 117 ms | "Partly outside coverage" shown; duplicate kitchen record kept distinct from a missing one |
| 186154 | 21 | 1 | 2 × TXN_EXPECTED_NOT_OBSERVED, 1 BILL_INCIDENT | 200, 362 ms | Gelato direct payment: the annotation is on the exception detail and Missing Records; **missing on the bill page** (KUX-03) |

**Status distinctions kept on every page:**

- sale recorded / kitchen record observed / not observed / reprint requested / paper not observable;
- acknowledged / preparing / ready / collected / served.

**0 paper-printed claims** were found.

**One distinction is broken on Expo** (KUX-01, below).

## Persona experience

| Persona | Pages reached | What works | Notes |
|---|---|---|---|
| Administrator | 58 | Everything | – |
| Manager | 56 | Investigation, reports, exports, exception decisions | Can answer the key question alone |
| Supervisor | 36 | Investigation, exceptions, monitor, expo | No exports (403), by design |
| Cashier (`investigation.view`, `incidents.create`) | 12 | Order Investigation (search and all six bills), incident reports | 403 on the Exception Centre and exception detail, which is correct. The bill page hides exception reference links from them (`show.blade.php:390`), so they meet no dead link. |
| Waiter | 5 | Pass collection, runner | – |
| Kitchen (MAIN, PIZZA) | 5 | Own stations only; `/kitchen/monitor` redirects to the own station | Correct scoping |
| Bar (BAR) | 3 | Own station | Correct scoping |
| Expo | 5 | Expo, pass, runner | Customer names hidden for this persona (P8) |
| Runner | 3 | Runner, pass | – |
| Restricted | 0 | – | 403 everywhere, as expected |

**Station modes on the wall display**

- **Observation only (MAIN):** cards show "Observation only", no action buttons, "Waiting · time unknown", plus the badges "Routing uncertain" and "sent while monitoring was interrupted". Calm and honest.
- **Acknowledgement only (BAR):** cards show **both "Observation only" and "Kept: acknowledgement only (as created)"** (KUX-05).
- **Full (PIZZA):** "Ack + start", "Start", "Ready" and "Correct…" controls are in the template.
  - No live PIZZA cards existed at the copy's time, so the action flow was verified by the suite (`PreparationWorkflowTest`, 30 tests) and by the simulator, not on screen.

## Findings

| ID | Route / module | Evidence | Current | Expected | Original design reference | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|---|
| **KUX-01** | Expo display and board (`kitchen/expo`, `?display=1`), service gate | `feed-expo.json` bill 186213, line 1406 "Moo Roll Pandan Cake": both requirements have `exclusion: "observation"`, the bill is not void and the effective quantity is 1, but the item has `exclusion: "cancelled"`. The board shows **"Cancelled" with strike-through**, while the MAIN display shows the same line as **Waiting**. Code: `app/Services/Kitchen/Expo/Coordination.php:388` lists `['cancelled', 'no_preparation', 'observer', 'information', 'ignored']` and omits `'observation'`, so line 394 falls back to `'cancelled'`. `ServiceLedger::releasable` (line 255) then gates the item as `cancelled` instead of `not_counted`. | Every item whose stations are all in Observation Only is presented as **cancelled** on Expo. Observation is the default mode. | "Not counted: station in observation only". Never "Cancelled" unless a cancellation was observed. | `docs/kitchen-operations/workflow-and-statuses.md` (observation is not a cancellation); the brief: preserve status distinctions | Add `'observation'` to the item-level reason list (after `cancelled`), and give it a label. Add a regression test (simulator scenario: all-observation item on Expo). **Business calculations unchanged:** releasable stays 0; only the label and gate name change. | **P1** | XS | Low |
| KUX-02 | `kitchen/investigation/bills/{id}` | Headings; 21×, 13× and 21× repeated caveats; 0.4–1.09 MB HTML | Long, repetitive page; verdict at the bottom | A **verdict strip** at the top ("21 items · 19 kitchen records observed · 2 not observed (expected: direct payment) · 0 reprints · paper not observable"), then Findings, then detail. Caveats stated once per section with a short per-line marker. | `03` §7 vocabulary | Restructure the view only; no calculation change | P2 | M | Low (view only; `InvestigationAccuracyTest` asserts some strings) |
| KUX-03 | Order Investigation and Exception Centre list | grep counts above | The direct-payment annotation appears only on the exception detail and Missing Records | The same annotation beside the affected items and findings on the bill page, and as a small "direct payment" flag in the Exception Centre row | P8 (Gelato direct payment) | Reuse the existing annotation component on the two views | P2 | S | Low |
| KUX-04 | `kitchen/investigation` | `InvestigationController@index` | A single exact reference shows a one-row list | An exact bill or exception reference with exactly one result opens the bill directly; a "Find bill" box on Overview and Exception Centre | – | Redirect when the reference search returns 1 bill | P3 | XS | Low |
| KUX-05 | Station monitor and display cards | G-display-BAR-1024x768; `resources/js/pages/kitchen-monitor.js:218` | `workflowNote()` only knows "preparation" versus everything else. A card created in observation, on a station now in acknowledgement mode, shows "Observation only" **and** "Kept: acknowledgement only (as created)". | One truthful badge: "Kept: observation only (as created)", or nothing extra when the observation badge already shows | P1–P7 mode-per-item rule | Three-way branch in `workflowNote`, and skip it when `observation_only` | P2 | XS | None |
| KUX-06 | `kitchen/exceptions/{id}` route vs controller | `routes/web.php:273` allows `kitchen.exceptions.view` **or** `kitchen.incidents.create`; the controller then refuses incident-only accounts (403 for Cashier on the copy) | The route and controller disagree (not user-visible: links are hidden) | One source of truth | – | Align the route middleware with the controller rule, or document why incident reporters pass the route. Permission behaviour is unchanged. | P4 | XS | None |
| KUX-07 | Wall display count tiles | G-display-MAIN-1920x1080 | Zero counts are coloured (orange "Waiting long 0", purple "Preparing 0") | Colour only when the count is above 0, so the eye goes to real problems | ENERGY 1, one accent | Mute tiles whose value is 0 | P4 | XS | None |
| KUX-08 | Kitchen boards | "Connection problem. Unexpected end of JSON input" | A raw JS error is shown | Plain message | – | Same as A11Y-09 | P3 | XS | None |
| KUX-09 | Header title on Kitchen pages | AS-12 | "Dashboard" on Expo, Runner, Recovery, Reports and others | The page name | – | Same as AS-12 | P3 | XS | None |
| KUX-10 | Shared monitor, expo and investigation links | RESP-01 | "Investigate bill / Exceptions / Recovery" links 15–20 px high | ≥ 24 px (44 on tablets) | – | Padding on card footer links | P2 | XS | None |

**Preserved and verified:**

- status distinctions (except KUX-01);
- the Gelato direct-payment annotation, where it exists;
- P8 employee privacy (0 leaks);
- station scoping;
- the "paper tickets remain the production system" copy;
- recovery printing disabled and labelled;
- all P1–P8 tests and both simulators pass.
