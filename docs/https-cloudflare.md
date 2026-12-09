# GFS Portal: HTTPS through the Cloudflare Tunnel, with LAN access kept

This doc explains how GFS Portal serves two kinds of access at once: the Cloudflare Tunnel (HTTPS, public hostname) and the LAN (plain HTTP, port 8090). It also covers how staff login is throttled, and how to deploy, check and roll back.

## 1. Architecture: two entry points, one application

```
Visitor ─HTTPS─▶ Cloudflare ─tunnel─▶ cloudflared (Windows service) ─HTTP─▶ 127.0.0.1:8091 ─▶ gfs_nginx :8081 "tunnel" ─FastCGI─▶ gfs_app
LAN browser ───────────────────────────────────────────────HTTP─▶ <LAN IP>:8090 ─▶ gfs_nginx :80   "lan"    ─FastCGI─▶ gfs_app
```

| | LAN listener | Tunnel listener |
|---|---|---|
| Published as (`docker-compose.yml`) | `8090:80`, on every host address | `127.0.0.1:8091:8081`, **loopback only** |
| Who can reach it | LAN browsers, and anyone who can reach port 8090 | Only programs on the Windows server itself (cloudflared) |
| Forwarding headers a client sends (`X-Forwarded-*`, `Forwarded`, `X-Real-IP`, `True-Client-IP`, `CF-Connecting-IP`, …) | **all removed** by Nginx | all removed, then Nginx sets its own values |
| Scheme PHP sees | `http` | `https` (Nginx sets `HTTPS=on` and `X-Forwarded-Proto: https`) |
| Client IP PHP sees | the Docker gateway (`172.19.0.1`) for everyone | the visitor's IP, taken only from `CF-Connecting-IP` (set by Cloudflare) |
| Marker passed to PHP | `GFS_ENTRY=lan` | `GFS_ENTRY=cloudflare-tunnel` |

* `GFS_ENTRY` is a FastCGI variable set by Nginx, not a header. A browser cannot send or forge it: client headers always reach PHP prefixed with `HTTP_`, and Nginx drops header names containing `_`.
* Laravel trusts forwarded headers (`X-Forwarded-Proto`, `X-Forwarded-For` only) under two conditions: the request carries the tunnel marker, **and** it comes from an address in `TRUSTED_PROXIES` (`app/Http/Middleware/TrustTunnelProxies.php`). `X-Forwarded-Host`, port and prefix are never trusted, so a forged header cannot change generated URLs.
* Even if `TRUSTED_PROXIES` is wrong, the tunnel listener's own `HTTPS=on` keeps tunnel pages on `https://`. Only the visitor IP then falls back to the gateway address.
* A direct request to PHP-FPM is impossible because port 9000 is not published.
* Why not trust by IP alone: on Docker Desktop every published-port request (LAN or tunnel) reaches PHP from the same gateway address. Address-based trust alone cannot tell them apart, so a LAN user could have claimed HTTPS or a fake visitor IP. The separate loopback-only listener closes that gap.

### What remains trusted (and why it is acceptable)

* A program running **on the Windows server itself** can connect to `127.0.0.1:8091` and claim any visitor IP. That needs local access to the server, which already means full control of the app.
* `CF-Connecting-IP` is trusted on the tunnel listener because only Cloudflare can deliver requests through the tunnel. The tunnel's own origin must therefore never be published beyond loopback.

## 2. What changed (all phases)

| Where | Change |
|---|---|
| `docker/nginx/default.conf` | Two server blocks: LAN (`listen 80`) strips forwarding headers; tunnel (`listen 8081`) sets HTTPS and the visitor IP from `CF-Connecting-IP`. `absolute_redirect off` on both. `/fpm-status` stays on the LAN block only (container-internal). |
| `docker-compose.yml` | Adds `127.0.0.1:${GFS_TUNNEL_PORT:-8091}:8081`. `8090:80` is unchanged. |
| `bootstrap/app.php`, `app/Http/Middleware/TrustTunnelProxies.php` (new) | Replaces Laravel's `TrustProxies`. Headers trusted: `X-Forwarded-Proto` and `X-Forwarded-For`, and only on tunnel-marked requests from `TRUSTED_PROXIES`. |
| `config/trustedproxy.php` | `TRUSTED_PROXIES` (default `172.19.0.1`, `none` = trust nothing) and `TRUSTED_TUNNEL_ENTRY` (default `cloudflare-tunnel`). |
| `app/Helpers/ClientIp.php` (new) | Says whether a request came through the tunnel, and returns a *verified* client IP. The gateway and other shared addresses never count as verified. |
| `app/Services/Auth/LoginThrottle.php` (new), `AuthController`, `Api/AuthApiController`, `config/auth.php`, `routes/web.php`, `routes/api.php` | Layered login throttling (section 4) for the web form and the JSON API login. Replaces `throttle:5,1` on the form, which counted every LAN user as one address. The API login (`POST /api/auth/login`, stock-count app) had no limit at all. |
| `bootstrap/app.php`, `config/app.php` | `TRUSTED_HOSTS`: exact, anchored host allow-list, applied outside `APP_ENV=local`. |
| `app/Http/Middleware/MatchCookieSecurityToScheme.php`, `config/session.php` | While `SESSION_SECURE_COOKIE` is unset, the session and `XSRF-TOKEN` cookies are Secure on HTTPS requests and not on LAN HTTP. |
| `app/Providers/AppServiceProvider.php` | `@vite` asset URLs are root-relative. In production a stray `public/hot` is ignored. Also defines the request-level `login` rate limiter. |
| `app/Helpers/PublicUrl.php`, `config/mail.php`, e-mail templates | E-mail links always start from `APP_URL`, never from the request. A private `APP_URL` leaves links out. |

No migration. No database change. No change to the Quinos database. `APP_KEY` and the credentials are untouched.

## 3. LAN and HTTPS together

| Access | URL the user opens | Links, forms, redirects | Session cookie |
|---|---|---|---|
| Cloudflare Tunnel | `https://<public host>` | `https://<public host>/...` | Secure |
| LAN | `http://<server LAN IP>:8090` | `http://<server LAN IP>:8090/...` | not Secure (required for HTTP) |
| Local development (`php artisan serve`) | `http://localhost:8000` | `http://localhost:8000/...` | not Secure |

* **LAN HTTP is unencrypted.** Passwords, session cookies and report data cross the LAN in clear text, so anyone able to capture LAN traffic can read them. HTTPS is not forced on the LAN listener: that would break LAN access. Use the tunnel address wherever possible, and keep the LAN listener off untrusted networks (guest Wi-Fi).
* A session started on one address is not valid on the other, because cookies belong to a host name.
* Do **not** set `SESSION_SECURE_COOKIE=true` while LAN HTTP access is needed: LAN login would fail.
* Local development is unchanged. Without Nginx there is no marker, so no forwarded header is trusted and the address `php artisan serve` sees is the real one.

## 4. Login throttling

Failed logins are counted in separate buckets (`config/auth.php` → `login_throttle`). A login is refused while any applicable bucket is full. The web form (`POST /login`) and the JSON API (`POST /api/auth/login`) share the same buckets, so neither can be used to get around the other. When refused, the API answers HTTP 429 with `Retry-After`; its 401 `Invalid credentials.` answer is unchanged.

| Bucket | Applies to | Default (per 60 s) | `.env` key |
|---|---|---|---|
| Username (normalised: trimmed, lower-case, Unicode NFKC) | every request | 5 failed | `LOGIN_MAX_PER_USERNAME` |
| Username + verified IP | tunnel visitors (verified IP) | 5 failed | `LOGIN_MAX_PER_USERNAME_IP` |
| Verified IP, all usernames | tunnel visitors | 30 failed | `LOGIN_MAX_PER_IP` |
| Shared source (the Docker gateway, i.e. all LAN users together) | LAN and any request without a verified IP | 60 failed | `LOGIN_MAX_PER_SHARED_SOURCE` |
| Every POST /login, valid or not (HTTP 429) | per verified IP / per shared source | 60 / 300 requests | `LOGIN_REQUESTS_PER_IP` / `LOGIN_REQUESTS_PER_SHARED_SOURCE` |

* Window: `LOGIN_DECAY_SECONDS` (60). Addresses treated as shared, never as a visitor: `LOGIN_SHARED_SOURCES` (default `172.16.0.0/12`, the Docker range) plus `TRUSTED_PROXIES`.
* Two staff behind one gateway do not lock each other out: each has their own username bucket. Only 60 failures in a minute from the whole LAN would block the LAN as a group.
* An attacker spreading guesses over many IPs still hits the username limit (5 per minute per account).
* **Accepted trade-off:** someone who knows a username can keep that account locked by sending 5 wrong passwords a minute. The lock lifts 60 s after the attempts stop. Each refusal is logged with the path (`web`/`api`), the username, the entry point (`lan`/`tunnel`), verified IP or "shared source", and the layers hit (`Staff login throttled` in the Laravel log). Passwords are never logged.
* A successful login clears only that account's buckets. Address and shared-source counters keep counting.
* No username enumeration: unknown, inactive and wrong-password logins get the same answer ("Invalid username or password." on the form, 401 `Invalid credentials.` on the API). Unknown usernames still run a full bcrypt check, so response times match. The lockout message is the same for real and unknown accounts.
* The limits use Laravel's cache store (`CACHE_STORE`). With `CACHE_STORE=array` they would reset on every request, so production must use the configured persistent store.

## 5. Settings (`.env` on the server; never commit it)

| Key | Production value | Notes |
|---|---|---|
| `APP_ENV` | `production` | Enables the stray-`public/hot` guard and `TRUSTED_HOSTS`. |
| `APP_DEBUG` | `false` | **Required before public access.** |
| `APP_URL` | `https://portal.pimsgundaling.com` (the tunnel's public hostname) | Used for e-mail links and by artisan and the scheduler. |
| `TRUSTED_PROXIES` | unset (default `172.19.0.1`) or the checked gateway | Comma-separated IPs or CIDRs. `none` = trust nothing. Never `*`. |
| `TRUSTED_HOSTS` | `portal.pimsgundaling.com,192.168.2.15,localhost,127.0.0.1` | Exact host names (no port). Any other Host header gets HTTP 400. Add any other name staff use for the server, or they will get errors. |
| `SESSION_SECURE_COOKIE` | **unset** | Automatic per request. |
| `GFS_TUNNEL_PORT` | unset (8091) | Only if 8091 is taken. Always loopback. |
| `LOGIN_*` | unset (defaults above) | Tune only if staff report lockouts. |
| `MAIL_ALLOW_PRIVATE_LINKS` | unset (`false`) | Local testing only. |

Local development: `APP_ENV=local`, `APP_URL=http://localhost:8000`, `TRUSTED_HOSTS` empty. The host allow-list is not applied in `local`.

## 6. Go / no-go before public access

Do **not** open the tunnel hostname to the public, and do not remove Cloudflare Access if it is in use, until all of these hold:

1. `APP_DEBUG=false` and `APP_ENV=production` on the server.
2. The database password that was exposed earlier has been rotated (`.env` and MySQL).
3. No staff account uses a default or shared administrator password.
4. No database port is reachable from the internet or tunnel: `gfs_mysql` (3307) is loopback-only, and Quinos (192.168.2.78) stays LAN-only. The tunnel has **no** public hostname for any database or other service.
5. The isolation checks in section 9 pass.

## 7. Cloudflare changes (manual: nothing here changes Cloudflare automatically)

In Cloudflare Zero Trust → Networks → Tunnels → *the tunnel* → Public Hostname:

1. Add (or edit) the public hostname for GFS Portal, `portal.pimsgundaling.com`. Set the service to **HTTP** and the URL to **`127.0.0.1:8091`**. Use `127.0.0.1`, not `localhost`: `localhost` may resolve to `::1`, where nothing listens.
2. Leave *HTTP Host Header* empty, so Laravel receives the public hostname and `TRUSTED_HOSTS` matches it.
3. Make sure no other public hostname points at `:8090`, `:3307` or any database or admin port.

In the Cloudflare dashboard for the zone:

4. SSL/TLS → Edge Certificates → **Always Use HTTPS**: on.
5. Optional, recommended: Zero Trust → Access → Applications → *Self-hosted* for `portal.pimsgundaling.com`, with a policy that allows only authorised staff. For example, *Emails* listing staff addresses, or an *Emails ending in* rule for the company domain, with one-time PIN or the company identity provider. Staff then pass Cloudflare Access and still log in to the app.

DNS records are untouched. Cloudflare creates the tunnel's CNAME when the public hostname is saved.

**Moving from the old hostname `quinos.pimsgundaling.com`** (if the tunnel still has it):

* It is not in `TRUSTED_HOSTS`, so the app answers it with HTTP 400 once production uses the list in section 5.
* Links in e-mails sent before the change still point to it. To keep them working, add a Cloudflare Redirect Rule (301) from `quinos.pimsgundaling.com/*` to `https://portal.pimsgundaling.com/${1}` (wildcard pattern, *Preserve query string* on) instead of deleting the hostname straight away.
* Cookies belong to a host name: staff sign in once more on the new address and update their bookmarks.
* Remove the old public hostname (and the redirect, later) by hand when it is no longer used.

**Order:** deploy the new Nginx and compose files first (section 8). Then change the tunnel URL straight away. Until it changes, tunnel traffic still arrives on 8090 and is treated as LAN HTTP: pages load, but with `http://` links and non-Secure cookies, like the situation before the HTTPS fix.

If cloudflared ever runs as a **container on `gfs_network`**, point it at `http://gfs_nginx:8081`, and add its container address to `TRUSTED_PROXIES`.

## 8. Deploy (on the Windows server, Docker Desktop)

**Not verified from the development PC: it has no Docker.** Do this outside 08:30–18:00.

```powershell
cd <project folder>
# 0. Port 8091 must be free on the server
Get-NetTCPConnection -LocalPort 8091 -ErrorAction SilentlyContinue   # expected: no output

# 1. Code in place, then the front-end build. Never ship public/hot.
npm ci
npm run build
if (Test-Path public\hot) { Remove-Item public\hot }
Test-Path public\build\manifest.json                                  # must be True

# 2. .env: section 5 (APP_URL, APP_DEBUG=false, TRUSTED_HOSTS; SESSION_SECURE_COOKIE unset)

# 3. Nginx and PHP in one script run (dry run first). It tests the new nginx configuration,
#    stops the scheduler, puts the site in maintenance mode, rebuilds the Laravel caches as
#    www-data, recreates gfs_nginx (this applies the new port) and gfs_app (PHP-FPM restart:
#    OPcache does not re-read changed files, validate_timestamps=0), checks PHP-FPM and /login,
#    reopens the site and starts the scheduler.
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -ConfigOnly -RecreateNginx
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly -RecreateNginx
```

4. Then change the tunnel service URL (section 7, step 1).

The configuration is cached, so after every `.env` change run `scripts\deploy-update.ps1 -Apply -ConfigOnly` ([opcache-deployment.md](opcache-deployment.md), section 6). Do not run `config:cache` or `config:clear` by hand: OPcache would keep serving the old configuration until PHP-FPM restarts. Never run `cache:clear`, `optimize:clear`, `migrate:fresh`, `docker compose down -v` or `key:generate`.

## 9. Check after deploying

### Origin isolation (the tunnel listener must be loopback-only)

On the server:

```powershell
netstat -ano | findstr ":8091"
#   expected: only  127.0.0.1:8091  LISTENING   (never 0.0.0.0:8091, [::]:8091 or 192.168.2.15:8091)
docker compose port gfs_nginx 8081
#   expected: 127.0.0.1:8091
Get-NetFirewallRule -Enabled True -Direction Inbound | Get-NetFirewallPortFilter | Where-Object LocalPort -in 8090,8091,3307
#   8090 may be allowed (Private profile only), 8091 and 3307 must not be opened to the network
```

From **another PC on the LAN**:

```powershell
Test-NetConnection 192.168.2.15 -Port 8091      # expected: TcpTestSucceeded : False
Test-NetConnection 192.168.2.15 -Port 3307      # expected: False
Test-NetConnection 192.168.2.15 -Port 8090      # expected: True (LAN access)
```

Windows firewall: allow inbound 8090 on the **Private** (domain/LAN) profile only, never on Public. No inbound rule is needed for 8091, because cloudflared connects outbound to Cloudflare and then to loopback. Docker Desktop may add its own rules for published ports. The binding to `127.0.0.1` is what keeps 8091 private, so the `netstat` and `Test-NetConnection` results above are the real test.

### LAN listener ignores forged headers

On the server (stands in for a LAN browser):

```powershell
curl.exe -s -H "X-Forwarded-Proto: https" -H "X-Forwarded-Host: evil.example" -H "CF-Connecting-IP: 203.0.113.9" http://localhost:8090/login | findstr "action="
#   expected: action="http://localhost:8090/login"   (still http, host unchanged)
curl.exe -s -o NUL -w "%{http_code}\n" http://localhost:8090/up        # expected: 200
curl.exe -s http://localhost:8090/login | findstr "5173"                # expected: no output
```

### Tunnel listener

```powershell
curl.exe -s -H "Host: portal.pimsgundaling.com" -H "CF-Connecting-IP: 198.51.100.7" http://127.0.0.1:8091/login | findstr "action="
#   expected: action="https://portal.pimsgundaling.com/login"
curl.exe -s -o NUL -w "%{http_code}\n" -H "Host: evil.example" http://127.0.0.1:8091/login
#   expected: 400 with TRUSTED_HOSTS set (APP_ENV=production)
```

### In a browser

Through `https://portal.pimsgundaling.com`:

1. DevTools → Console shows no "Mixed Content" messages. Form `action`s start with `https://`.
2. Log in and log out. You stay on `https://` with no 419 error. The session and `XSRF-TOKEN` cookies are **Secure**.
3. Enter a wrong password 5 times for a test account: the 6th attempt says "Too many login attempts…". Another account still logs in. The Laravel log has one `Staff login throttled` entry with your public IP and `entry: tunnel`.
4. Download an Excel export, and open a report at phone width.

On the LAN, at `http://192.168.2.15:8090`: log in, open a report, download an export, log out. The cookies are not Secure.

E-mail: preview an alert at `/reports/menu-cost-alerts/<id>/email` from the LAN. Every link must start with `https://portal.pimsgundaling.com/`. Send a real test e-mail only to an internal group, and only when you choose to.

## 10. Rollback

Nothing is stored differently, so rollback is configuration and code only.

* **Tunnel only, immediate:** in Cloudflare, point the public hostname back to `http://localhost:8090`. The site works again over the LAN listener, with the limitation described in section 7.
* **Proxy trust off, no code change:** set `TRUSTED_PROXIES=none`, then run `scripts\deploy-update.ps1 -Apply -ConfigOnly`. The tunnel listener still reports HTTPS through `HTTPS=on`, but visitor IPs are no longer trusted, so login throttling falls back to the shared-source limits.
* **Host allow-list:** if staff get HTTP 400 on a name that is not listed, empty `TRUSTED_HOSTS` and run `scripts\deploy-update.ps1 -Apply -ConfigOnly`.
* **Code:** point the tunnel back to `http://localhost:8090` first.
  * `scripts\deploy-rollback.ps1 -To <commit> -Apply` rolls back the application code. It rebuilds the caches and restarts PHP-FPM itself.
  * It keeps the current compose and nginx files, so port 8091 stays. To remove the port as well, revert those files in a commit, then run `scripts\deploy-update.ps1 -Apply -RecreateNginx`.
* Login counters live in the cache and expire within 60 s. Sent alerts and their frozen evidence are unaffected.

## 11. Verified so far, and what is not

* **Verified on the development PC** (no Docker, no real Cloudflare), with PHPUnit and in-memory SQLite:
  * `tests/Feature/HttpsProxyTest.php`:
    * LAN and tunnel handled independently;
    * forged tunnel marker;
    * forged forwarding and visitor-IP headers on the LAN;
    * Host allow-list;
    * cookies;
    * login and logout;
    * report links, pagination and downloads;
    * Vite tags;
    * e-mail links with a forged Host.
  * `tests/Feature/LoginSecurityTest.php`:
    * two staff behind one gateway;
    * distributed attempts against one account;
    * per-IP and shared-source limits;
    * success clears account counters only;
    * no enumeration;
    * request cap (429);
    * the API login shares the counters and answers 429;
    * lockout logging;
    * Secure versus LAN cookies;
    * CSRF enforced (419 without a token);
    * host allow-list in production mode.
  * Earlier, headless Edge behind a local TLS proxy: real login with CSRF, no mixed content, Secure cookies.
* **Not verified** (needs the server):
  * `nginx -t` on the new two-server configuration;
  * the 127.0.0.1 port binding on Docker Desktop;
  * that 8091 is unreachable from the LAN;
  * the real gateway address;
  * that cloudflared sends `CF-Connecting-IP` to the origin (Cloudflare documents it does);
  * the real tunnel after the URL change;
  * Windows firewall state;
  * Outlook rendering.
* Until section 9 has been run on the server, treat the architecture as designed and unit-tested, **not** as verified.
