# 09. Performance regression

**Method**

- All timings are in-process: Laravel's HTTP kernel, PHP 8 on this development PC, with no web server, OPcache or network involved.
- **Portal pages** ran on in-memory SQLite with the synthetic Quinos fixture, which holds about 10 bills. Their absolute numbers are therefore much lower than production. What they show is query counts, page weight and shape, not real latency.
- **Kitchen pages** ran on the masked copy of the kitchen tables (about 6 days of Christmas trade). That makes them comparable with the Phase 6D acceptance numbers, which were taken the same way.
- No index, migration or optimisation was applied.

## Results

### Kitchen Operations against the accepted Phase 6D benchmark

| Page | Phase 6D accepted (`phase6d-reliability-acceptance.md`, line 343) | 6E | Change |
|---|---|---|---|
| Routing matrix | 1.77 s | 1.78 s (25 queries, DB 10 ms) | none |
| Routing diagnostics | 1.66 s | 1.75 s (27 queries, DB 31 ms) | +5%, within run-to-run noise |
| Slowest bill investigation | 1.38 s (186176) | 0.81 s (186078, 64 queries, 1.09 MB HTML) | not the same bill; within range |
| Order Journey report | – | 225 ms | – |
| Analytics | – | 182 ms, 65 queries | – |
| Overview | – | 153 ms, 56 queries | – |
| Health | – | 99 ms, **128 queries** | – |
| All other kitchen pages | – | 75–160 ms | – |

**No regression.**

**Known costs, already recorded in Phase 6D:**

- Routing and the routing matrix are PHP-bound: 1.7 s, of which the database is only 10–30 ms.
- The whole-kitchen monitor feed is 746 KB per poll (467 ms). The expo feed takes 485 ms and 32 KB.
- nginx has no gzip for JSON (6D item 2, an infrastructure decision).

### Six bills

| Bill | Time (repeat) | Queries | HTML | Repeated queries (top) |
|---|---|---|---|---|
| 186108 | 482 ms (423) | 73 | 604 KB | coverage-period lookup ×8 |
| 186094 | 300 ms (303) | 65 | 410 KB | coverage-period lookup ×4 |
| 186101 | 275 ms | 67 | 405 KB | ×3 |
| 186078 | 806 ms | 64 | **1.09 MB** | ×3 |
| 185729 | 117 ms | 51 | 167 KB | ×3 |
| 186154 | 362 ms | 68 | 423 KB | ×4 |

The investigation HTML is heavy because every sales line repeats the same three evidence sentences (see `07`, KUX-02). On a phone over the tunnel, 1 MB of HTML is a slow first paint. This is a UX and payload finding, not a server-time regression.

### Portal pages (synthetic Quinos, shape only)

| Page | Time | App + Quinos queries | HTML |
|---|---|---|---|
| Dashboard | 93 ms | 27 + 6 | 133 KB |
| Sales | 77 ms | 5 + 5 | 150 KB |
| Summary Sales | 89 ms | 33 + 24 | – |
| Welcome | 108 ms | 5 + 0 | 213 KB |
| **Settings → Report Cache** | 116 ms | **204 + 0** | – |
| Page Logs | 86 ms | 8 | 427 KB |
| Other settings and support pages | 70–90 ms | 5–10 | 107–133 KB |

**Shell weight:** an empty portal page is about 105 KB of HTML.

- Most of it is the navigation, rendered once per page with every section, plus its appearance panel and the inline SVG icons.
- The appearance panel's `h2` "Navigation appearance" is on every page.

### Duplicate queries worth noting (not regressions)

| Page | Duplicate | Count |
|---|---|---|
| Report Cache settings | per-entry policy and state lookups | 204 queries for one page |
| Kitchen Overview | `collector_state` read | ×11 |
| Monitor settings | permission check per station or staff row | ×14 |
| Health | per-stream checks | 128 queries in total |
| Bill investigation | `kitchen_coverage_periods` exists check per line | up to ×8 |

### Front-end assets

`npm run build` was run into `public/build`. The user's dev server and `public/hot` were left untouched; `public/hot` is still dated 24 Dec 12:59.

| Asset | Size | Gzip |
|---|---|---|
| `app.css` | 157.63 kB | 28.83 kB |
| `app.js` (one bundle containing every page module) | 113.73 kB | 36.10 kB |
| Sora font | Google Fonts CDN, render-blocking `<link>` in `<head>` | – |

- There is no earlier recorded asset size to compare with, so these figures are the new baseline.
- The single bundle means every page downloads every page's code. At 36 kB gzipped this is acceptable.
- **The external font is a risk on the LAN.** When the PC cannot reach Google, first paint waits for the CSS request to time out (R-40; see `04`, AS-07).

## Findings

| ID | Route | Evidence | Current | Expected | Correction | Priority | Effort | Risk |
|---|---|---|---|---|---|---|---|---|
| PERF-01 | `settings/report-cache` | 204 queries | One query or more per cache entry and policy | Under 30 | Eager-load or batch the entry and policy reads in the monitor tab | P3 | S | Low |
| PERF-02 | `kitchen/investigation/bills/*` | 0.4–1.09 MB HTML | Three evidence sentences repeated on every line | Stated once per section, with a short per-line marker | See `07`, KUX-02 | P2 (with KUX-02) | M | Low |
| PERF-03 | `kitchen` overview, `kitchen/health`, `kitchen/monitor/settings` | duplicate query counts above | Repeated small reads | Memoised per request | Memoise `collector_state` and the per-station permission check | P4 | S | Low |
| PERF-04 | Shell | `<link>` to fonts.googleapis.com | Render-blocking third-party CSS | Self-hosted Sora (woff2 in `public/fonts`) with `font-display: swap` | Self-host. No new package is needed: the files can be downloaded once and committed. | P3 | S | Low |
| PERF-05 | `kitchen/monitor/feed?station=all` | 746 KB per poll | Already recorded in 6D (item 2) | gzip for JSON at nginx | Infrastructure change, needs approval | P3 | S | Low |

**Not measured**

- Real browser timings: LCP, INP and CLS.
- Production database latency, and the Docker or OPcache stack (no Docker on this PC).
- Concurrency, and portal report timings on real Quinos volumes (Quinos access was not allowed).

No Lighthouse or Web Vitals number is reported, because none was measured.
