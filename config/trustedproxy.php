<?php

/*
 * Trusted reverse proxy (app/Http/Middleware/TrustTunnelProxies.php; trusted headers in
 * bootstrap/app.php: X-Forwarded-Proto and X-Forwarded-For).
 *
 * Docker Desktop shows PHP-FPM every request through a published port as coming from the
 * gfs_network gateway (172.19.0.1 on the production server), LAN browsers and the Cloudflare Tunnel
 * alike. The address alone therefore cannot tell them apart. Nginx does: its tunnel listener
 * (127.0.0.1:8091 only) sets the FastCGI variable GFS_ENTRY=cloudflare-tunnel, which no browser can
 * send. Forwarded headers are trusted only when BOTH hold:
 *   - GFS_ENTRY equals tunnel_entry (set by Nginx, never by a client), and
 *   - the connecting address is in TRUSTED_PROXIES.
 * The LAN listener removes forwarding headers as well, so they are ignored twice.
 *
 * TRUSTED_PROXIES: comma-separated IPs or CIDR ranges (default the gateway 172.19.0.1). "none" trusts
 * nothing. Check the gateway after the Docker network is recreated:
 *     docker network ls   (the name ends in _gfs_network), then
 *     docker network inspect <that name> --format "{{range .IPAM.Config}}{{.Gateway}}{{end}}"
 * Never "*".
 */
$proxies = trim((string) env('TRUSTED_PROXIES', '172.19.0.1'));

return [
    'proxies' => in_array(strtolower($proxies), ['', 'none'], true) ? null : $proxies,

    // Value of GFS_ENTRY that docker/nginx/default.conf sets on the tunnel listener.
    'tunnel_entry' => (string) env('TRUSTED_TUNNEL_ENTRY', 'cloudflare-tunnel'),
];
