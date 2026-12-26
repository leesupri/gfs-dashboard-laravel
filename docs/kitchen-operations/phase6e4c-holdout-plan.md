# Phase 6E.4C: independent holdout validation of 26 December (plan, written before the data)

Status: **prepared, not run.** This plan was written on 26 Dec 2026, before any 26 December transaction content was read. The run waits for the user's confirmation that the complete 26 December backup has been imported into the local Quinos copy (`db_gundaling`).

Development only. No production access, no Quinos writes, nothing written to the populated application database.

## 1. Why a holdout

The matching, detection and reconciliation rules were developed and corrected against 23, 24 and 25 December. A result on those days can no longer show whether the rules generalise, because the rules were shaped by them. 26 December was kept out of every phase since 6E.4A and is the first day that can test the rules as they stand.

## 2. What is frozen

### 2.1 Code and rules

The freeze manifest is `storage/app/kitchen-acceptance/holdout-2026-12-26/freeze.json` (git-ignored). It records:

- the Git commit (`fdbe797` at the time of writing) and branch;
- a working-tree fingerprint: the SHA-256 of `git diff HEAD --binary`, plus the SHA-256 of every untracked, non-ignored file;
- a **rule fingerprint**: one SHA-256 over the sorted list of per-file hashes of every file that decides what is matched, detected or reported:
  - `app/Services/Kitchen/**`
  - `app/Models/Kitchen/**`
  - `app/Console/Commands/Kitchen*.php`
  - `config/kitchen.php`
  - `database/migrations/kitchen/**`
- the per-file hashes behind the rule fingerprint, so a difference names the file;
- the hashes of the validation tools (section 2.2) and of the seed (section 2.3).

The documentation is not part of the rule fingerprint, so writing the results does not change it.

### 2.2 Validation tools

These are copied, unchanged, into `storage/app/kitchen-acceptance/holdout-2026-12-26/tools/` and hashed:

| Tool | Role |
|---|---|
| `boot.php` | Read-only bootstrap. Both MariaDB sessions run READ ONLY, and any statement that is not SELECT, SHOW or SET SESSION aborts the process. Forbidden Quinos columns are refused in the SQL text |
| `h.php` | Catch-up harness. The application database is an isolated SQLite copy, Quinos is the local copy (SELECT only), and every other connection is blocked |
| `d25/recon.php` | Independent reconciliation of one trading day from Quinos rows alone. It shares no code with the portal's matcher or detector |
| `d25/dayrecon.py` | Per-day comparison of portal findings with the reconciliation. The day list is a run parameter |
| `d25/live.php` | Chronological replay with a frozen clock (10-second cycles, check every 5 minutes) |
| `d25/analyse.py` | Terminal clock offsets per day, measured from the day's own records |
| `d25/holdout.php` | Counts only: does the copy hold 26 Dec rows? No row content is read |
| `d25/wbhelpers.php` | Formula-safe cell helpers for the workbook |

Changes allowed after the freeze: none to the rule fingerprint. A tool may get a date or window parameter if one is missing (`analyse.py` reads the three Christmas days today). That change is recorded with its before and after hash, and it may not change how a line is classified. The holdout workbook script is new. It only lays out the sheets of section 7.1 from the recorded outputs and classifies nothing.

### 2.3 Seed

The holdout starts from the accepted end-of-25-December state, the isolated copy `r/g4-default/app.sqlite` from the 6E.4B regression. At run time, migration `2027_01_03_000001` is applied **to a copy of that seed only**, and the staff observation table stays empty. The seed's SHA-256 is in the freeze manifest, so the run can show it started from the frozen state.

## 3. Order of the run (after the import is confirmed)

1. **Identity.** `db_gundaling` on 127.0.0.1, MariaDB 10.5.6, host as before; the application connection is never used for writing.
2. **Freeze check.** Recompute the rule fingerprint and the tool hashes. Any difference stops the run.
3. **Import check, counts only.** `holdout.php`: number of 26 Dec bills and sales lines, and the newest ids of each stream. Open bills at the end of the day are counted. If the day looks incomplete (for example, bills still open long after closing time, or a stream that ends early), the run stops and the user is asked.
4. **Reconciliation first.** `recon.php 2026-12-26`. Its output and summary are written, hashed and recorded **before** the portal reads 26 December. This is the expected side of the comparison. It is not edited after the portal result is known.
5. **Terminal clocks.** `analyse.py` measures the 26 Dec offsets with the frozen method. If an offset cannot be measured, it is taken as 0 and reported.
6. **Catch-up variants**, each into its own isolated copy of the seed:
   - default batches;
   - quarter batch size;
   - a fault after a fixed number of sales rows;
   - stop and resume;
   - a repeated run over the same copy.

   Then the integrity check (`kitchen:check`) runs, on the copy only.
7. **Per-day comparison.** `dayrecon.py <dir> <copy> 2026-12-26`, for every variant.
8. **Chronological replay** of 26 Dec trading hours (base variant only; window from the first to the last trading record plus 15 minutes).
9. **Performance** (section 6), measured on the same copies.
10. **Pages and privacy.** A real-data render of the Kitchen pages from the default copy, masked as in 6E.4B, with the name scan.
11. **Workbook and report** (section 7).
12. **Freeze check again.** The rule fingerprint must be unchanged at the end.

At no point are the portal's rules, thresholds or the reconciliation changed in response to 26 Dec results.

## 4. Reconciliation method

The reconciliation is the 6E.4A method used again in 6E.4B, unchanged:

- **Scope:** one trading day by send date on the terminal clock (Asia/Jakarta), 00:00 to 24:00 on 26 Dec.
- **Expected kitchen lines:** every item line on a bill whose item routes to a printer with Kitchen Display on, under the configuration in force when the line was sent. Configuration comes from the Quinos printer and item tables, corrected backwards for any Back Office save after the line (activity-log `SAVE / UPDATE` entries). A save during trading on 26 Dec is listed in the report. Lines sent before it are judged by the old configuration, lines after it by the new one.
- **Observed kitchen lines:** kitchen order lines matched to the sales line by bill, item and quantity, within the same rules of evidence as before (direct identity first, then description and time).
- **Missing:** an expected line with no observed kitchen line. Each one is classified by evidence (routing certain, inferred or possible) and context (direct payment, helper or packaging bill, merge or move, void).
- **Independence:** it reads Quinos rows only. It does not read the portal's tables or call its matcher, detector or routing code.

**No number of missing records is assumed.** Zero, one or many are all valid outcomes. The expected side is whatever the reconciliation finds, recorded before the portal result is seen.

## 5. Acceptance criteria

| # | Criterion | Pass when |
|---|---|---|
| H1 | Completeness | Every 26 Dec sales line, kitchen order, kitchen order line and activity log row in scope is stored exactly once: 0 missing, 0 duplicates, counts equal to the Quinos counts |
| H2 | Missing-record agreement | The set of bills (and line ids, where the finding names one line) with an open missing-record finding (`TXN_EXPECTED_NOT_OBSERVED`, `TXN_PROBABLE_NOT_OBSERVED`, `TXN_POSSIBLE_NOT_OBSERVED`, `TXN_GROUP_SHORT`) equals the set the reconciliation lists as missing. Every difference in either direction is a finding of this phase |
| H3 | No unsupported match | No automatic link or match the reconciliation does not support. No missing finding is cleared by a link the reconciliation rejects |
| H4 | Certainty and context | Each finding's certainty level agrees with the reconciliation's evidence class. Direct-payment, helper and packaging context is annotated as the frozen rules define |
| H5 | Robustness | Quarter batches, the fault, the restart and the repeated run give the same row counts and the same per-day result as the default run. Only time columns may differ |
| H6 | Replay | In the chronological replay, no duplicate kitchen record, work item or exception fingerprint. Every temporary alert is listed with its start, end and cause. The time each missing finding was first raised is reported |
| H7 | Performance | Within the limits of section 6 |
| H8 | Privacy and safety | 0 writes to MariaDB (application or Quinos), Quinos SELECT only, no forbidden column read, no person's name in the workbook or the render, 0 formulas and 0 formula-like text cells in the workbook |
| H9 | No tuning | The rule fingerprint at the end equals the frozen one |

**Outcomes.** Each criterion is reported as *Pass* or *Fail*. A difference with a cause shown in the data (for example, a Quinos record that is missing in the copy itself) is reported as *Fail, explained*. Only the user can accept it.

**If a criterion fails.** The failure is recorded, not fixed inside this phase. A fix becomes its own phase. 26 December cannot validate its own fix, so a later day is then needed as the next holdout.

## 6. Performance baseline

From Phase 6E.4B (measured on this PC, SQLite copies, local Quinos copy). The holdout reports the same measures for 26 Dec next to these, together with the day's volume (bills, sales lines, kitchen lines), because a different day has a different load.

| Measure | 6E.4B baseline | Holdout limit |
|---|---|---|
| Catch-up of 23 to 25 Dec | 246 Quinos queries, 20.5 s, 53.3 MB peak | Reported per 1,000 sales lines; flagged for review if more than 25% above the baseline rate |
| Live cycle, base replay of 25 Dec | median 87.2 ms, p95 503 ms | median at most 150 ms, p95 at most 1,000 ms |
| Integrity check, base replay | median 5.4 s, p95 7.4 s | median at most 10 s, p95 at most 15 s (the check runs every 5 minutes) |
| Lunchtime cycle with the closed-bill re-read | median 37.5 ms (36.1 ms without) | reported |
| Kitchen pages (26), real-data render | 4.5 s in all, slowest 530 ms | slowest page at most 2 s |
| System Health / exception detail / investigation | 134 / 120 / 189 ms | each at most 1 s |
| Quinos queries from Kitchen pages | 0 | 0 |

The limits are operating limits (well inside the 5-second screen refresh and the 5-minute check interval), not targets. They were set before the data was read.

## 7. Outputs

### 7.1 Workbook

`storage/app/kitchen-acceptance/holdout-2026-12-26/GFS-Holdout-Validation-2026-12-26.xlsx` (git-ignored). Every text cell is written as text, no formulas, no names.

| Sheet | Content |
|---|---|
| Summary | H1 to H9 with Pass or Fail and one line of evidence each |
| Freeze | Commit, working-tree fingerprint, rule fingerprint, tool and seed hashes, at the start and the end |
| Day volume | Bills, sales lines, kitchen orders and lines, activity rows; open bills at the end of the day |
| Configuration | Printers with Kitchen Display, stations, and any Back Office save on 26 Dec with its time |
| Reconciliation | The independent list of missing lines: bill, line, item, station, evidence class, context |
| Portal findings | Open missing-record findings: code, bill, line, certainty, context annotation |
| Agreement | One row per bill: in both, reconciliation only or portal only, with the explanation where there is one |
| Robustness | Each variant against the default run: row counts, per-day result, columns that differ |
| Replay | Temporary alerts and findings over the day: start, end, cause; first-raised time of each missing finding |
| Coverage | Collector coverage periods and gaps for the day |
| Performance | Section 6 measures next to the baseline, with the day's volume |
| Safety and privacy | Write guard result, Quinos statements by type, name scan, formula scan |
| Not measured | Anything that could not be measured, and why |

### 7.2 Report

`docs/kitchen-operations/phase6e4c-holdout-2026-12-26.md`:

1. Summary (H1 to H9).
2. Freeze and run log.
3. The day: volume and configuration.
4. Reconciliation against portal (the Agreement sheet, explained).
5. Robustness variants.
6. Replay.
7. Performance against the baseline.
8. Privacy and safety.
9. Findings and open items. A failed criterion is described there, with the cause where the data shows it, and without a fix.

## 8. What is not done in 6E.4C

- No change to the portal's rules, thresholds or the reconciliation.
- No live "awaiting" list on Expo or Monitor (the 6E.4B.1 design recommendation stays a recommendation).
- No migration, permission or configuration change on the populated application database.
- No collector or scheduler activation, no printing, no mail.
