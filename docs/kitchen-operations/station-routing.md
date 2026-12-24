# Station routing

Status: **Phase 0 design; sections 3–5 implemented in Phase 2** (local development, awaiting review: [phase2-implementation.md](phase2-implementation.md)). Where the implementation differs, the "As implemented" notes below say so. Markers are defined in [architecture.md](architecture.md#1-evidence-markers).

---

## 1. How Quinos routes

| Path | Rule | Evidence |
|---|---|---|
| **Kitchen records** | Item **Printer 1–4** where the printer has `kitchenDisplay = 1`. `active` is ignored. All matching printer names are concatenated **with no separator** into `station` and `printerName` on the kitchen line. | [Code] |
| **Quinos station screen** | `station.contains(screenName)`: a case-sensitive substring match | [Code] |
| **Quinos order screen** | `station = screenName`: an exact match | [Code] |
| **Paper** | Item **Printer 1–6** equal to one of the terminal's Printer 1–10. Modifiers without printers follow their parent. The paper path never reads `kitchenDisplay`. | [Code] |

### 1.1 Local configuration [Local] (snapshot; production [Prod?])

| id | Printer | active | KDS | Terminal paper lists containing it | Item slot use (1 / 2 / 3 / 4) |
|---|---|---|---|---|---|
| 1 | `KITCHEN PRINTER` | 1 | 0 | all order terminals | 239 / 63 / – / – |
| 2 | `BILL PRINTER` | **0** | 0 | several | 80 / 2 / – / – |
| 5 | `BAR PRINTER` | 1 | 0 | most | 151 / 8 / 1 / – |
| 9 | `BILL PRINTER 2` | 1 | 0 | several | 5 / – / – / – |
| 10 | `Order 2 Printer` | 1 | 0 | checker only | 4 / – / – / – |
| 12 | `PIZZA PRINTER` | 1 | 0 | most | 31 / – / – / – |
| 14 | `cake printer ` (trailing space) | 1 | 0 | most | 54 / – / – / – |
| 16 | `Western Printer` | **0** | 0 | DESKTOP-RPCGCUD | – / 17 / 1 / 1 |
| 17 | `asian printer` | **0** | **1** | **none** | – / 26 / 2 / – |
| 6, 7, 11, 13, 15, 18 | TAX, Label, Order 3/4, test bar, test kitchen | mixed | 0 | – | – |

Summary:

- 28 active items route to the only KDS printer (17).
- Everything else reaches the kitchen **on paper only**, and no other printer produces kitchen records.
- Only one item has slots 1–4 all filled, so a free slot exists for nearly every item if a KDS printer is assigned later.

---

## 2. The problem with concatenated names

Station strings look like `asian printerKITCHEN PRINTER`. Splitting them is ambiguous in general:

| Hazard | Local example |
|---|---|
| One name is a substring of another | `BILL PRINTER` ⊂ `BILL PRINTER 2`. A Quinos station screen named `BILL PRINTER` would also show `BILL PRINTER 2` lines. |
| A concatenation equals another name | Not present locally, but possible: names `A`, `B` and `AB`. |
| Trailing or leading spaces | `cake printer ` |
| Case | `KITCHEN PRINTER` vs `test kitchen`. Java `contains` is case-sensitive, so these do not collide in Quinos. |
| Renamed printers | A kitchen line keeps the name **at send time**, so a later rename breaks the match. |
| Truncation | `station` is varchar(255), so many long names could be cut. |

---

## 3. Decomposition algorithm [Design]

Input: `station_raw` (or `printer_name_raw` when the station is empty), plus the set of printer names known **at send time**. That set is the `kitchen_printer_snapshots` rows valid at `source_created_at`; before the first snapshot, the current set is used and the result is marked lower confidence.

1. **Exact single match.** If `station_raw` equals one printer name byte for byte, the result is that printer. *Confidence: exact.*
2. **Full tiling.** Find every way to write `station_raw` as a concatenation of known names (dynamic programming over string positions; names compared byte for byte, case-sensitive, spaces kept). Only names with `kitchenDisplay = 1` at send time are candidates. If none were flagged then, all names are tried and the result is marked *config-mismatch*.
3. **Unique tiling.** The result is that printer list, in order. *Confidence: exact.*
4. **Several tilings.** Choose none. Record the exception `ROUTING_AMBIGUOUS` with every candidate list. The line goes to the **unassigned review queue** in the Exception Management Centre ([exception-management.md](exception-management.md)), not to any station.
5. **No tiling.** Record `ROUTING_UNKNOWN_PRINTER` with the raw string. The line goes to the review queue.

Quinos' own substring behaviour is **never** reproduced. Longest-match-first is used only as a tie-break **suggestion** shown to the supervisor, never automatically.

**As implemented (Phase 2, `StationStringDecomposer` + `StationResolver`, rule `STATION_RESOLVE@2`):**

- Step 1 is **dropped**. An exact match with one name is not preferred over another tiling: if `AB` is a printer and `A` + `B` also tile it, the result is `ambiguous` with both candidates. That exact match is the very hazard in section 2.
- Statuses: `exact`, `ambiguous`, `truncated` (255 bytes, ending inside a name), `config_mismatch` (tiled only by printers that were not Kitchen Display at send time), `unknown` (no tiling; the matched and unmatched **segments** are both returned, so no text is dropped), `empty`.
- `ROUTING_AMBIGUOUS` and `ROUTING_UNKNOWN_PRINTER` are not separate codes. Both are the Phase 1A code `ROUTING_STATION_UNRESOLVED` with the status, candidates and segments in its findings (one fingerprint per kitchen line). There is no separate review queue yet; the exception is the queue until Phase 3 work items exist.
- An ambiguous result is settled only when exactly one candidate equals the linked sales line's Kitchen Display printers **in the item routing in force at send time** (evidence class *inferred*). Current routing is shown as a hint and never settles it.
- Before the first configuration snapshot, the earliest observed names are used and the result is *uncertain*. Today's configuration is never presented as confirmed historical routing.
- The resolver runs when checks and pages run. Results are not written back to the kitchen line snapshots.

The raw strings (`station_raw`, `printer_name_raw`) are stored unchanged forever, together with the decomposition result and its confidence. The original Quinos routing information is therefore preserved even when the mapping changes.

---

## 4. Printer → portal station mapping [Design]

`kitchen_station_printers` maps a Quinos printer (by **id**, with the exact name kept for audit) to one or more portal stations, with validity dates.

| Case | Handling |
|---|---|
| One printer → one station | The normal case |
| One printer → several stations (for example "Asian" feeds both Wok and Garnish) | One work item per mapped station |
| Several printers → one station (for example `KITCHEN PRINTER` and `test kitchen`) | The station shows both; each work item records which printer token matched it |
| Printer mapped with role `ignore` | No work item. Used for expo and order-number printers if they are ever flagged. |
| Printer `expo = 1` | The order-level expo view, not a preparation station |
| Printer not mapped | Exception `ROUTING_UNMAPPED_PRINTER`. The line goes to the review queue. |

**Multi-station items.** An item whose kitchen line names two printers (for example `asian printerKITCHEN PRINTER`) produces **two work items**, one per station, with **independent status**. The order is complete for the expo only when every station's item is Ready (or Cancelled).

Mapping changes are versioned (`valid_from` / `valid_to`). Work items already created keep the station they were created with. A remap applies to new lines only, and to existing lines only through an explicit, audited "re-route" action.

**As implemented (Phase 2):**

- Station Management (`/kitchen/stations`) edits **drafts**. A manager reviews the proposed assignments, the warnings, and the exceptions the change would clear or raise, then applies them. Apply sets `valid_from`; removing an applied printer ends it with `valid_to`. Assignments are never deleted. Every action is in `kitchen_station_events` and `staff_audit_logs`.
- A line is mapped with the assignments **in force at its send time**. An assignment made later is shown separately as the current mapping.
- `ROUTING_UNMAPPED_PRINTER` is a configuration exception per Kitchen Display printer (any `prepare`, `expo` or `ignore` assignment counts as mapped).
- The role `paper_expectation` marks a paper printer whose items are expected at the station. It drives `CFG_NO_KDS_PRINTER` and `CFG_KDS_WRONG_STATION` without guessing from names.
- Work items, multi-station work items and the re-route action are **not built**; they belong to Phase 3.

**As implemented (Phase 3, [phase3-implementation.md](phase3-implementation.md), section 2.1):** `WorkItemBuilder` creates one work item per kitchen line per station whose `prepare` or `expo` assignment was in force at send time, so a shared line has one work item per station, each acknowledged separately. Ambiguous or unknown station text, printers with no station in force and mappings applied only later go to the unassigned queue (station 0) on the supervisor view; nothing is guessed. A work item never moves when the mapping changes. The re-route action is still not built.

**Phase 4:** each station's work item for a shared line has its own preparation progress, timings and cancellation notice ([phase4-implementation.md](phase4-implementation.md), section 3). Readiness at one station never marks the other station ready.

**Phase 6C.2C: routing rules** ([phase6c2c-implementation.md](phase6c2c-implementation.md), Part 3). Category and item rules sit over the printer mappings. They are portal-side only: Quinos is never changed.

- **Scopes and precedence.** item + printer > item + any printer > category + printer > category + any printer > printer mapping.
- **Actions.**
  - `station`: place at a station;
  - `exclude`: no station work, missing-record detection unchanged;
  - `follow_parent`: a modifier is placed with its parent;
  - `instruction`: a serving instruction is shown with its parent, at the parent's stations.
- **Evidence only.**
  - A rule applies only to a kitchen line whose item is known from a pass 1–2 or supervisor-confirmed link.
  - The category is the one at send time.
  - Same-table (pass 3) or unlinked lines keep the printer mapping. Nothing is classified by description.
- **Effective dating.**
  - Draft → applied → ended, with `valid_from` / `valid_to` set at apply time.
  - Existing work items never move.
  - A rule whose station is inactive, or a parent-following line with no placed parent, falls back to the printer mapping, with a note on the work item.
- **Preview and audit.**
  - `/kitchen/routing-rules/apply` replays the last 7 days (at most 5,000 lines) with the applied rules and with the drafts, and lists every change.
  - Applying needs the preview's hash.
  - Every action is in `kitchen_routing_rule_events` and `staff_audit_logs`.
- **Rule precedence over legacy.** A rule on a printer classified legacy is checked before the classification.
- **Tables** (migration `2027_01_01_000001`): `kitchen_routing_rules`, `kitchen_routing_rule_events`, and `kitchen_work_items.routing_rule_id`.
  - Until the migration is applied, the collector and the pages run without rules.
  - The rules page answers "not migrated".

---

## 5. Ambiguity and configuration reports

These are produced by the configuration integrity check ([order-integrity.md](order-integrity.md), section 2) and listed on the supervisor screen:

| Code | Meaning |
|---|---|
| `ROUTING_NAME_SUBSTRING` | Two printer names where one contains the other (`BILL PRINTER` / `BILL PRINTER 2`). Warning only. |
| `ROUTING_NAME_CONCAT_COLLISION` | A printer name equals a concatenation of others. Error. |
| `ROUTING_NAME_WHITESPACE` | A name with leading or trailing spaces. Info. |
| `ROUTING_DUPLICATE_NAME` | Two printers with the same name. Error. |
| `ROUTING_AMBIGUOUS` | A kitchen line with more than one valid tiling |
| `ROUTING_UNKNOWN_PRINTER` | A kitchen line naming no known printer (renamed or deleted) |
| `ROUTING_UNMAPPED_PRINTER` | A KDS printer with no portal station |
| `ROUTING_KDS_INACTIVE` | A KDS printer with `active = 0`. Quinos still routes to it (printer 17 locally). Info: explains, does not block. |

**As implemented (Phase 2):** these are raised by `ConfigIntegrityChecker` in `kitchen:check`. `ROUTING_NAME_SUBSTRING` and `ROUTING_NAME_CONCAT_COLLISION` are raised only when a Kitchen Display printer is involved, because only Kitchen Display routing uses the station text; `BILL PRINTER` / `BILL PRINTER 2` is shown on the printer page instead. `ROUTING_KDS_INACTIVE` also covers the `CFG_KDS_PRINTER_INACTIVE` of [order-integrity.md](order-integrity.md). `ROUTING_AMBIGUOUS` and `ROUTING_UNKNOWN_PRINTER` are statuses of `ROUTING_STATION_UNRESOLVED` (section 3). New in Phase 2: `CFG_PRINTER_UNKNOWN_REF`, `CFG_PRINTER_NO_TERMINAL`, `CFG_SNAPSHOT_STALE`, and the `ROUTING_CAUSE` group. The Printers & Routing pages (`/kitchen/printers`, `/kitchen/routing`) list the same conditions per printer, item, station text and terminal, with Kitchen Display and paper routing kept apart.

---

## 6. What this does not change

- No Quinos printer, item or terminal setting is changed by the portal. Mapping is portal-side only.
- Paper routing is untouched and is not inferred from KDS routing.
