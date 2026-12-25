# 23. Proxy and client identity: review and deployment checklist (Phase 6E.3, K-4)

**What this covers:** Part E of the Phase 6E.3 brief: how the portal decides who a visitor is, for the ticket limits, the login limits and the logs. The code was reviewed against the repository's own configuration, with controlled fixtures. Section 4 is the checklist for the server. **The production configuration is not verified**: nothing was read from or run on the server, Cloudflare, Docker or `.env`.

- **Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, HEAD `7bf1d16`. No code change in K-4. Fixtures were added in `tests/Feature/ClientIdentityTest.php`.

## 1. Topology, as the repository describes it

```
Browser on the LAN ──HTTP──► <LAN IP>:8090 ──► nginx :80  (GFS_ENTRY=lan, every forwarding header blanked)
                                                    │
Browser on the internet ──HTTPS──► Cloudflare edge ──► cloudflared (Windows host)
                                                    └► 127.0.0.1:8091 ──► nginx :8081
                                                          (GFS_ENTRY=cloudflare-tunnel,
                                                           X-Forwarded-For = CF-Connecting-IP,
                                                           X-Forwarded-Proto = https, every other forwarding header blanked)
                                                    │
                                nginx ──FastCGI──► php-fpm (sees REMOTE_ADDR = the gfs_network gateway for both)
```

Sources: `docker/nginx/default.conf`, `docker-compose.yml` (ports `8090:80` and `127.0.0.1:${GFS_TUNNEL_PORT:-8091}:8081`), `config/trustedproxy.php`, `bootstrap/app.php`.

## 2. How the identity is decided (source review)

| Step | Rule | Where |
|---|---|---|
| 1 | Forwarded headers are trusted only when **both** hold: the FastCGI variable `GFS_ENTRY` equals `trustedproxy.tunnel_entry` (`cloudflare-tunnel`), and `REMOTE_ADDR` is in `TRUSTED_PROXIES` (default `172.19.0.1`). Only `X-Forwarded-For` and `X-Forwarded-Proto` are trusted; Host, Port and Prefix never are. | `TrustTunnelProxies`, `bootstrap/app.php` |
| 2 | `GFS_ENTRY` is a FastCGI parameter set by nginx. A browser header `GFS-ENTRY` arrives as `HTTP_GFS_ENTRY`, a different name, and is never read. | `ClientIp::viaTunnel` |
| 3 | `ClientIp::verified()` returns `$request->ip()` unless it is in the shared list: `LOGIN_SHARED_SOURCES` (default `172.16.0.0/12`, the Docker range) plus `TRUSTED_PROXIES`. Shared addresses identify no single visitor. | `ClientIp::verified`, `sharedSources` |
| 4 | `CF-Connecting-IP`, `X-Real-IP`, `True-Client-IP` and `Forwarded` are never read by PHP. nginx blanks them on both listeners. | `default.conf`, `ClientIp` |
| 5 | Ticket submission and lookup limits use the verified address, or the shared source with broader limits plus the per-email or per-ticket limit. | `TicketThrottle::source` |
| 6 | Login limits do the same (`login` limiter, plus `LoginThrottle`'s per-account and per-account-and-address counters). | `AppServiceProvider`, `LoginThrottle` |
| 7 | The API login uses the same `throttle:login` limiter and `LoginThrottle` counters. The other API routes have no limit (see `22` §4). | `routes/api.php` |

**Private ranges are not assumed to be proxies.** Only the exact `TRUSTED_PROXIES` entries can supply a forwarded address. A direct peer on `192.168.x.x` or `10.x.x.x` is treated as that visitor, and its forwarded headers are ignored. The Docker range `172.16.0.0/12` is classed as *shared*, never as *trusted*.

## 3. Fixtures (`ClientIdentityTest`, 9 tests)

| Fixture | Result |
|---|---|
| Tunnel marker, from the trusted gateway, XFF = visitor | Verified visitor; HTTPS |
| Tunnel marker, XFF chain `spoofed, visitor` | The proxy's own addition (rightmost) is used, not the spoofed first entry |
| Tunnel marker from `172.20.0.9` (not a trusted proxy), with XFF, X-Real-IP, CF-Connecting-IP, True-Client-IP and Forwarded set | Shared (null), HTTP; none of the forged values is used |
| LAN marker from the gateway with the same forged headers | Shared (null), entry `lan` |
| Marker sent as a browser header | Ignored, entry `direct` |
| Direct peers `192.168.1.50`, `10.0.0.5`, `172.15.255.1` with forged headers | Each is the verified visitor itself |
| `TRUSTED_PROXIES=none` | A tunnel visitor is not believed (shared) |
| Tunnel reports the gateway, another Docker address or a non-address as the visitor | Shared (null) |
| IPv6 visitor through the tunnel, and a direct IPv6 peer | Verified |

`HttpsProxyTest`, `LoginSecurityTest` and `TicketRateLimitTest` already cover the scheme, cookies, host allow-list, login limits and ticket limits. All of them pass.

## 4. Known dependencies and limits

1. **The gateway address.** If Docker recreates `gfs_network` with another gateway, `TRUSTED_PROXIES` no longer matches. Tunnel visitors then count as one shared source (broader limits, plus the per-email and per-account limits). This fails safe: it is never trust of a wrong address.
2. **Loopback is the boundary.** Any process on the Windows host can connect to `127.0.0.1:8091` and send its own `CF-Connecting-IP`. That needs access to the host, which is outside the portal's threat model, but it should be stated.
3. **`TRUSTED_PROXIES=*`** is not refused by the code. With `*`, a request marked by the tunnel listener would accept any peer as a proxy. The marker is still required, so a LAN browser still cannot use it. The config comment says "Never `*`". An owner decision is needed on whether to make the code refuse it (a one-line change; not made, because production's value is unknown).
4. **Rate-limit atomicity depends on the cache store.** `RateLimiter::hit` is an atomic increment on `database`, `redis` and `memcached`. On `file` it is not atomic across processes. The 6E.3 duplicate-form guard (`Cache::add`) needs the same property. The default is `CACHE_STORE=database`. The production value is **unverified**.
5. **SQLite harness observation (local only):** with 25 simultaneous processes on one SQLite file, the database cache store sometimes answered "database is locked" inside `RateLimiter::hit`. The request then failed with a 500 before anything was saved. MariaDB uses row locks with waits instead. See check C-6.

## 5. Deployment checklist (run on the server, with approval; nothing here was run)

Write each result as PASS, FAIL or N/A, with the date, in the release notes. Print no secret: check presence or format, never values.

**Topology**

- [ ] **T-1** `docker compose ps` shows nginx publishing `0.0.0.0:8090->80` (or the LAN address) and `127.0.0.1:8091->8081`. **8091 must not be bound to a LAN or public address.**
- [ ] **T-2** `netstat -ano | findstr 8091` on the host shows only `127.0.0.1:8091` listening.
- [ ] **T-3** The cloudflared ingress for the portal hostname points to `http://127.0.0.1:8091` (`cloudflared tunnel ingress validate`, or read the tunnel config). It must not point to 8090.

**Configuration (presence and format only)**

- [ ] **C-1** Gateway: `docker network inspect <name ending _gfs_network> --format "{{range .IPAM.Config}}{{.Gateway}}{{end}}"`. Record the address.
- [ ] **C-2** `php artisan tinker --execute="echo json_encode(config('trustedproxy'));"` inside the app container: `proxies` equals the C-1 gateway (not `*`, not a range), and `tunnel_entry` is `cloudflare-tunnel`.
- [ ] **C-3** `config('auth.login_throttle.shared_sources')` contains the Docker range. If the LAN uses `172.16.0.0/12` addresses itself, decide whether LAN hosts should be shared (the current default) or narrowed.
- [ ] **C-4** `config('cache.default')`: `database` or `redis`, not `file` or `array`.
- [ ] **C-5** `config('session.driver')` is `database` and `config('session.lifetime')` is the approved value (120 minutes today).
- [ ] **C-6** Rate limit atomicity on the real store. On a staging copy, or with approval in a quiet period, send 30 simultaneous `POST /tickets/status` requests with a nonexistent number from one test machine on the LAN. Expect at most the configured shared-source limit (60 per 10 minutes) to be counted, with no 500. Clear the test keys afterwards (`tickets:lookup:*` digests only).

**Cloudflare behaviour**

- [ ] **CF-1** From an outside network, open `/up`, then the login page: the response is HTTPS, and the session cookie has `Secure`.
- [ ] **CF-2** Use a test account created for this check, never a real one. From outside, send six wrong passwords for it with a forged `X-Forwarded-For: 203.0.113.1` and a forged `CF-Connecting-IP`. The sixth is refused ("Too many login attempts"). The `Staff login throttled` log line (the only line that records the entry point) shows `entry: tunnel` and `ip` = your real public address, not a forged one, because Cloudflare overwrites `CF-Connecting-IP` at the edge.
- [ ] **CF-3** While CF-2's account is blocked, a LAN login for another test account still works.

**LAN behaviour**

- [ ] **L-1** From a LAN browser, the login page is HTTP on `:8090` and the cookie has no `Secure` flag.
- [ ] **L-2** A LAN request with a forged `X-Forwarded-For` or `X-Forwarded-Proto: https` is still HTTP, and its log entry says `lan`.
- [ ] **L-3** Two staff on two LAN PCs fail one login each: neither is blocked (shared source limits are broad).

**After any Docker network change**

- [ ] Repeat C-1 and C-2. On a mismatch, update `TRUSTED_PROXIES` through `deploy-update.ps1 -ConfigOnly`.

## 6. Verification status

| Item | Status |
|---|---|
| Source and configuration logic | Reviewed; fixtures pass (local, SQLite and in-memory) |
| Production topology, ports, cloudflared ingress | **Unverified** (checklist T-1 to T-3) |
| Production `TRUSTED_PROXIES`, cache and session drivers | **Unverified** (C-1 to C-5) |
| Concurrent rate limiting on the real cache store | **Unverified** (C-6) |
