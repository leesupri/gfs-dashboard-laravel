# Phase 6E.4B.1: Operational incident memory and investigation closure

Status: implemented for local development, uncommitted, awaiting review. Builds on Phase 6E.4B ([phase6e4b-christmas-reliability.md](phase6e4b-christmas-reliability.md)), committed as f1c4d7a.

This is a targeted refinement of three existing pages: the Exception Centre, Incident Reports and Order Investigation. It adds no new module, no new permission and no new menu entry.

Background: management contacted the staff who worked Christmas Day. Nobody remembers bill 186259 because the restaurant was extremely busy. The portal had no honest way to record "we asked and nobody knows", and no place to keep what staff say about a bill without that statement turning into evidence. This phase adds both.

## 1. What changed, in short

| Part | Change | Where |
|---|---|---|
| A | New resolution reason "Inconclusive: insufficient evidence"; "Cannot determine" retired for new closures; every reason grouped by what it says; an "Investigation outcome" block with four separate facts | Exception and incident pages |
| B | Staff observations: seven quick statements, append-only, stored apart from technical findings | Exception, incident and Order Investigation pages |
| C | Inside the 300 s grace period, the Order Investigation page says "normal processing" (under 2 min) or "awaiting kitchen record" (2 to 5 min) | Order Investigation page only |
| D | 186259 follow-up recorded in the investigation report | [quinos-missing-order-investigation.md, section 5.1](quinos-missing-order-investigation.md) |

## 2. Resolution reasons reviewed (Part A)

Every closure still uses the existing mechanism: status Resolved plus one reason code, or status Rejected. A reason is now also tagged with what it says, so the page can keep four questions apart instead of reading one reason as the answer to all of them.

| Reason | Says | Note required |
|---|---|---|
| Late sync (record arrived later) | Finding reviewed | no |
| Not required (no preparation) | Finding reviewed | no |
| Configuration is intended | Finding reviewed | no |
| Item voided | Finding reviewed | no |
| Test transaction | Finding reviewed | no |
| Removed by Quinos cleanup | Finding reviewed | no |
| Configuration corrected | Root cause identified | no |
| POS operator error | Root cause identified | no |
| Printer fault | Root cause identified | no |
| Paper ticket lost | Root cause identified | no |
| Prepared from the paper ticket | Operational outcome | no |
| Duplicate prepared | Operational outcome | no |
| Recovered (cites a handed-off recovery attempt) | Operational outcome | yes |
| **Inconclusive: insufficient evidence** (new) | No determination | yes |
| Cannot determine (retired) | No determination | yes |
| Other | Other | yes |

Why a new code instead of renaming `cannot_determine`: the new reason comes with stricter rules (section 3). Closures made before this phase were not made under those rules, so they keep their own reason and label. The old reason is refused for new closures with the message "Cannot determine is no longer offered. Use Inconclusive: insufficient evidence."

### 2.1 What an inconclusive closure does not do

Tested in `StaffObservationTest`:

| Must not | How it holds |
|---|---|
| Delete evidence | Findings and subjects are compared row for row before and after the closure. |
| Turn a missing record into an observed one | No line link is written; the finding text and its evidence class are unchanged. |
| Count as a successful recovery | No recovery case or attempt is written. Recovery figures come from the recovery tables, not from reasons. |
| Count as a rejected or false-positive finding | Status is Resolved, not Rejected. |
| Change historical missing-record statistics | Analytics Q6 counts every status except Rejected and AutoCleared; the test measures Q6 before and after (2 stays 2; a rejection in the same test moves it to 1, so the measure is not blind). |
| Claim physical printing | No wording about paper is added; the page never says printed. |

Permissions, history and recurrence are unchanged: closing still needs `kitchen.exceptions.decide`, every closure writes an event and an audit line, and an inconclusive closure is not a silent-recurrence reason, so a returning condition is flagged for review.

## 3. The four facts on the exception page

A new first section, "Investigation outcome", shows four separate rows. None is derived from another.

| Fact | Source | Example: staff recorded Unable to verify, then a supervisor closed it as inconclusive |
|---|---|---|
| Technical finding | The integrity check's code, its evidence classes and whether the condition still holds | Expected kitchen record not observed. Condition still held when last checked. |
| Operational outcome (staff reported) | Staff observations only (section 4) | Unknown: staff unable to verify |
| Root cause | The closure reason, only when it names a cause | Undetermined |
| Investigation | Status, reason, who closed it and when | Resolved: Inconclusive: insufficient evidence. Not a recovery, not a rejection, and the missing-record count is unchanged. |

The closure's history line repeats all four, so the audit trail reads on its own, for example: "Inconclusive: insufficient evidence. Technical finding unchanged: Expected kitchen record not observed. Operational outcome (staff reported): Unknown: staff unable to verify. Root cause: undetermined. Note: ..."

An incident report with no linked records reads "None: a staff report is not technical evidence" as its technical finding.

## 4. Staff observations (Part B)

### 4.1 What staff can record

Staff reports ticket received, Staff reports ticket not received, Communicated verbally, Reprint requested, Already preparing, Already served, Unable to verify.

The portal fills in the bill, the staff account and the time. The form pre-selects the item, kitchen order and station where the exception names them (the station only when exactly one active station prepares from that line's printer); staff can change or clear each. A note of up to 500 characters is optional. Every row is stored with evidence class `human_reported` and labelled "Reported by staff".

### 4.2 Who can record

| Page | Needs |
|---|---|
| Exception page | `kitchen.exceptions.work` |
| Incident page | `kitchen.exceptions.work`, or the person who reported that incident (holding `kitchen.incidents.create`) |
| Order Investigation page | `kitchen.exceptions.work` (viewing needs `kitchen.investigation.view`, as before) |

A reporter who has no whole-kitchen access is limited to the stations they work at (`kitchen.monitor.station` plus a station assignment). Choosing another station is refused with 403, and observations about other stations are hidden from them, with a count of how many are hidden. The exception history line names only the kind and the observation number, so the history does not reveal another station's details either. No permission was added or granted.

### 4.3 What an observation never does

It does not resolve or change an exception (status and version stay as they are; only a history line is added), confirm printing, start or authorise a recovery, create a ticket, change preparation quantities, mark anything collected or served, or touch Quinos. "Reprint requested" only records that someone asked; the form says a copy goes through the Recovery Centre and links there for staff who hold the recovery permission.

### 4.4 Conflicts, duplicates and closing over a new report

- Append-only: there is no edit or delete. "Ticket received" and "ticket not received" about the same bill (and overlapping send, station and item) are both kept and both marked "Disagrees with another report"; the outcome reads "Conflicting staff reports".
- Duplicates: each form carries a request id (unique in the table), the submit button disables itself, and the same person submitting the same content for the same bill within 120 s (`kitchen.exceptions.staff_observation_repeat_seconds`) gets the first row back. Requests for one bill take turns on its bill snapshot row (a record lock on an existing row). A different person, different content or a later repeat is stored.
- Closing over a report: the resolve and reject forms send the newest observation id the supervisor saw. If a newer one was recorded since, the closure is refused with "A staff observation was recorded after you opened this page. Review it, then close again." The exception's version is not used for this, so recording an observation never breaks someone else's open form for other actions.

### 4.5 Storage

New table `kitchen_staff_observations` (migration `database/migrations/kitchen/2027_01_03_000001_create_kitchen_staff_observations.php`): request id (unique), bill, optional exception, optional kitchen order (portal id and Quinos id), optional station (id and name at the time), optional sales line (id and item text at the time), kind, note, context (exception, incident or investigation), evidence class, recorded by, recorded at. Indexed by bill and by exception. Its `down()` refuses while any row exists.

Why a new table and not `kitchen_exception_findings`: findings are technical evidence; the incident statement there is classed "confirmed", findings carry no station, item or request id, and observations on the Order Investigation page belong to a bill, not to an exception.

The migration was tested on SQLite test databases and on an isolated copy only. It is **not applied** to any populated database. Until it is, every page renders and shows "Staff observations are not available in this database yet: migration 2027_01_03_000001 is not applied", recording is refused, and closures work as before.

## 5. Early visibility (Part C)

### 5.1 Measured against 23 to 25 Dec

Replayed from the isolated staging copy (every Quinos row with the time the portal could first have seen it). For each routed sales line that did get a kitchen record, how long after the portal first saw the sale did the record become visible, at the collector's 10 s cadence:

| Day | Lines linked | Under 2 min | 2 to 5 min | Over 5 min | Never linked |
|---|---|---|---|---|---|
| 23 Dec | 370 | 338 | 32 (all bill 186078, an unlogged merge, 150 s) | 0 | 11 |
| 24 Dec | 406 | 406 | 0 | 0 | 21 |
| 25 Dec | 852 | 849 | 0 | 3 (bill 186234, 310 to 570 s) | 38 |

At 50 s and 60 s cadences the 2 to 5 min band holds 31 and 2 lines on 23 Dec and at most 1 on 25 Dec. The 25 Dec live replay gives the same 849 / 3 split.

Of the never-linked lines on 25 Dec, only 4 are genuine expected-not-observed findings (186259 and 186326); 29 are unlogged moves, 4 are orphaned and 1 has no finding. On 24 Dec: 2 genuine, 17 moves, 2 orphaned. On 23 Dec: 8 probable, 3 without a finding.

### 5.2 What was implemented

Not shown in the screenshots: the copy holds no bill inside its grace period. `StaffObservationTest` covers both states and the delay wording.


On the Order Investigation page only, a line still inside the 300 s grace period now reads:

- under 120 s (`kitchen.integrity.awaiting_after_seconds`, capped at the grace period): "normal processing. No kitchen record yet, N after the portal first saw the sale; nothing is assessed during the 300 s grace period."
- 120 to 300 s: "awaiting kitchen record. None yet, N after the portal first saw the sale. Informational: if it is still missing at HH:MM:SS, the integrity check assesses it." When the stream-delay finding is active, it adds that kitchen records are arriving late for every bill and names that finding.

Both are evidence class "uncertain". The summary adds a muted "Awaiting kitchen record" fact and "(N awaiting a kitchen record)" to the not-assessable count. No exception, alert or escalation is created, the integrity rules and grace period are unchanged, the stream-delay detector is unchanged, and the page makes no new Quinos query (at most one extra app-database read for the delay finding, once per page).

### 5.3 Not implemented: a live list (design recommendation)

A live "awaiting" marker on the Expo or Monitor list would have been misleading on 25 Dec: most lines with no record by 5 min were moves or orphans, not missing tickets, and the 2 to 5 min band was nearly empty on the two quiet days. If wanted later: show it per bill, never per item; only after 120 s; never in an alert colour; drop it the moment a record on any bill matches the line; and suppress it while the stream-delay finding is active. Measure against 26 Dec before building it, and keep 26 Dec out of any tuning until then.

## 6. Verification

| Check | Result |
|---|---|
| New tests `tests/Feature/Kitchen/StaffObservationTest.php` | 16 tests, 299 assertions, pass |
| Full suite, run alone | 1,457 tests (1,456 passed, 1 optional skip), 35,753 assertions, 9 min 19 s. Baseline 1,441 + 16 new |
| Kitchen simulator (`kitchen:simulate verify`) | 170 checks, 0 failed (baseline 170) |
| Analytics simulator | 57 checks, 0 failed (baseline 57) |
| `npm run build` | built, no warnings |
| Browser check | 18 shots in headless Edge of the four changed pages, rendered from an isolated copy of the accepted 23 to 25 Dec state with the migration applied to the copy only: 186259 after one "Unable to verify" observation and an inconclusive closure, and 186326 with labelled `[Sample]` reports that disagree. 390 and 1440 px, light and dark. 0 horizontal overflow, 0 contrast failures (16,934 text elements checked), 0 unnamed controls, 0 unlabelled fields, 0 console errors, 0 Quinos queries from the pages. Keyboard: 89 Tab stops in each theme reach the radio group, the three selects, the note and the submit button in order, each with a visible focus indicator. Shots in `storage/app/kitchen-acceptance/staff-observations-2026-12-26/` (git-ignored) |
| Privacy | The masked render's name scan matched no staff or guest name as a whole word; the only whole-word matches are generic words that are also Quinos account names (Quinos, server, cashier) in page text and navigation. The new pages read no Quinos employee field |

What the new tests prove (Part E): missing-record count unchanged by an inconclusive closure; no recovery case or attempt from a closure or a reprint request; observations never become findings and the technical fact is unchanged; conflicting reports kept and marked; same request id and same-content repeats store one row, a later or different report stores another; a closure after an unseen report is refused; a reporter is limited to their own incident and their stations, and other stations' details stay hidden in the list and the history; only a supervisor can close; the bill page records only with the work permission; pages render before the migration; no query reaches a Quinos connection while recording, closing or reading. The P8 employee-privacy tests are part of the full suite.

Every kitchen migration rollback test steps back one more migration, and the migration-count test expects 20. Two inventory tests changed on purpose: `RateLimiterPolicyTest` counts 16 staff-keyed limits (the two observation routes, 30 a minute each), and `ForbiddenReasonTest` checks the new approved 403 sentence "You can record observations only for the stations you work at." (`App\Support\Http\ForbiddenReason`, code `observation_station_scope`).

Defects found and fixed during this phase: the exception history copied the observation note and station, which a station-restricted reporter could read (now the history names only the kind and the observation number); "Go to Recovery" could point at a section that was not on the page (now offered only when it is); the kitchen-order select was cut off at desktop width; an open case read "Open: Open".

## 7. Open items

- Apply migration 2027_01_03_000001 to a populated database only after review, with the deployment steps in [phase6-readiness.md](phase6-readiness.md). Migrations 2026_12_31_000002 and 2026_12_25_000001 remain pending as before.
- The Quinos vendor investigation for 186094, 186108 and 186259 stays open.
- 26 December remains untouched holdout data.
- Phase 6E.4C has not started.
