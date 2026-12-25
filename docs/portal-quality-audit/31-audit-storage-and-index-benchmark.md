# 31. Audit History storage and index benchmark (Phase 6E.3B, Part E)

**Date:** 2026-12-25. **Status:** recommendations only. No migration written or applied, no index added, nothing deleted, pruned or archived (D-6E3A-2, D-6E3A-3). Measured on **SQLite 3.49.2** with synthetic rows in scratch files; MariaDB will plan these queries differently (§5).

## 1. Method

- `staff_audit_logs` built by the real migrations in a new SQLite file per size: **1k, 10k, 50k, 100k and 500k rows**, spread over three years, realistic mix of events, modules, outcomes, 30 actors and 200 targets, average description 83 bytes. Synthetic only.
- Each query is the one `AuditHistory::search()` sends (`created_at BETWEEN`, `ORDER BY id DESC`, `simplePaginate(50)`), run 7 times; the median is reported.
- Six variants per size: the current indexes (primary key, `actor_staff_user_id`, `target_staff_user_id`), each candidate alone, and all four together. Candidates: `created_at`; `(action, created_at)`; `(actor_staff_user_id, created_at)`; `(target_staff_user_id, created_at)`.
- Also measured: file size, index size over the current one, insert time per row (one transaction per row, as the application writes), and the session deactivation lookup added in Part B (`target`, `action = staff.deactivated`, `created_at >=` sign-in time).

Scripts and raw results: `C:\Users\S'Lee Photography\AppData\Local\Temp\claude\s\596810235953\scratchpad\xmas\qa\k6e3b\bench\` (`audit_bench.php`, `r<rows>.json`).

## 2. Results at 500,000 rows (median ms)

| Query | Current | + created_at | + (action, ts) | + (actor, ts) | + (target, ts) | All four |
|---|---|---|---|---|---|---|
| Initial page (7 days) | **1.76** | 4.10 | 2.60 | 2.58 | 3.48 | 4.05 |
| Page 2 (7 days) | **1.67** | 6.10 | 3.08 | 2.92 | 4.56 | 6.12 |
| 90-day range | **1.73** | 40.4 | 18.4 | 18.1 | 30.0 | 40.5 |
| 366-day range | **1.70** | 162 | 66.0 | 64.9 | 114 | 160 |
| 366 days, page 50 | **1.97** | 301 | 97.7 | 99.8 | 208 | 301 |
| Actor (366 days) | 1.79 | 61.2 | 1.66 | 46.9 | 1.75 | 45.5 |
| Target (366 days) | 1.62 | 1.62 | 1.60 | 1.66 | 12.2 | 11.9 |
| Event (366 days) | **2.27** | 51.5 | 16.4 | 217 | 255 | 16.2 |
| Actor + event | **1.92** | 47.9 | 46.9 | 32.8 | 1.92 | 32.6 |
| Target + outcome (90 days) | 22.7 | 22.8 | 22.4 | 22.4 | **1.75** | **1.73** |
| Search, staff name | **2.46** | 165 | 362 | 323 | 379 | 166 |
| Search, text | **2.01** | 162 | 381 | 336 | 386 | 161 |
| Search, **no match** (worst case) | 209 | **136** | 354 | 315 | 359 | **136** |
| Session deactivation lookup | 20.1 | 20.7 | **0.18** | 20.5 | **0.18** | **0.18** |
| File size | 90.7 MB | +14.0 MB | +25.0 MB | +15.0 MB | +14.8 MB | +68.8 MB |
| Insert per row | 4.7 ms | 4.9 ms | 5.1 ms | 4.8 ms | 4.9 ms | 5.0 ms |

Smaller sizes follow the same pattern. With the current indexes every common query stays at about 2 ms at every size. The exception is a request for a page past the end of a short window: at 100k rows, page 20 of a 7-day window costs 21 ms because the scan reads the whole table before it can say "no more rows". The session lookup grows linearly with the table: 0.19 ms at 1k, 4.1 ms at 100k, 20 ms at 500k.

**Why the candidates are slower here:** the page asks for the newest rows, and the current plan walks the primary key backwards and stops after 51 matches. With a `created_at` index SQLite's planner prefers the range scan and then sorts every row in the range by id (a temporary B-tree), so a 366-day window becomes a sort of about 170,000 rows. Only the narrow lookups benefit: target with outcome, and the session lookup.

Insert overhead is small. The 4.7 ms per row is almost all the per-transaction disk flush; the extra index work is under 10% at 500k (up to about 30% at small sizes, where the absolute numbers are tiny).

## 3. Storage estimates

Measured on SQLite with the current indexes: **about 181 bytes per row** (90.7 MB at 500k). InnoDB stores rows and secondary indexes differently and usually needs more; **about 300 bytes per row is an estimate, not a measurement**. The real event rate is not known (no production access). Running `SELECT DATE(created_at), COUNT(*) FROM staff_audit_logs GROUP BY 1` on the server would give it.

| Events per day | 30 days | 1 year | 3 years | 5 years |
|---|---|---|---|---|
| 20 | 600 rows · 0.1 / 0.2 MB | 7,300 · 1.3 / 2.2 MB | 21,900 · 4.0 / 6.6 MB | 36,500 · 6.6 / 11 MB |
| 100 | 3,000 · 0.5 / 0.9 MB | 36,500 · 6.6 / 11 MB | 109,500 · 20 / 33 MB | 182,500 · 33 / 55 MB |
| 500 | 15,000 · 2.7 / 4.5 MB | 182,500 · 33 / 55 MB | 547,500 · 99 / 164 MB | 912,500 · 165 / 274 MB |

The sizes are given as SQLite measured / InnoDB estimated. At the proposed three-year retention (D-6E3A-3, subject to business and legal review), even 500 events a day stays under about 170 MB. Storage is not a reason to delete history.

## 4. Recommendations

1. **No index now.** On SQLite none of the candidates helps the page people use; each slows the common queries down. A migration should follow a MariaDB measurement, not this one.
2. **The one candidate worth measuring on MariaDB is `(target_staff_user_id, created_at)`.** It is the only one that helps both the target filters and the session deactivation lookup, which runs on requests after an account change (the lookup is skipped when the account has not changed since sign-in).
3. **Alternative without an index:** have the session lookup start from a known id lower bound (the newest audit id at sign-in, stored in the session), so it scans only rows written since sign-in. This needs no migration; it is a code change to review separately.
4. **The no-match text search** (209 ms at 500k) is the slowest query. It stays bounded by the 366-day limit. A full-text index is a separate decision and is not proposed now.
5. **Pages past the end:** the page already shows no Next link when there is no next page. A hand-typed `?page=` past the end costs one scan; acceptable.
6. Retention: three years proposed, subject to business and legal review (D-6E3A-3). No automatic deletion, pruning or archival is written.

## 5. What MariaDB changes (unverified)

- MariaDB creates an index for every foreign key automatically. `actor_staff_user_id` and `target_staff_user_id` are already indexed there; SQLite has them only because the migration declares them.
- The InnoDB primary key is the clustered row order, so "newest first by id" is a backwards walk of the table on MariaDB too. Its planner may still choose a `created_at` range plus a filesort, as SQLite did; only an `EXPLAIN` on the server can say.
- The MariaDB run belongs with the security harness (doc 28) after approval (D-6E3A-8). It needs no production data: the benchmark builds its own rows.
