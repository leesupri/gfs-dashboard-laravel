<?php

namespace App\Helpers;

/**
 * Links in e-mails. An e-mail is read outside the network, sometimes days later, and it may be
 * rendered in a staff member's LAN request (http://192.168.x.x:8090) or by the scheduler: links must
 * therefore never follow the current request. They always start from the configured public address
 * APP_URL (production: https://<public host name of the Cloudflare Tunnel>).
 *
 * When APP_URL is a private, loopback or local-only address (localhost, 127.0.0.1, 10.x, 172.16-31.x,
 * 192.168.x, 100.64.x, *.local, a host name without a dot ...), links are left out and the e-mail
 * names the page in words instead, so no private address reaches a recipient.
 * MAIL_ALLOW_PRIVATE_LINKS=true allows them (local testing only).
 */
final class PublicUrl
{
    private const LOCAL_SUFFIXES = ['localhost', 'local', 'lan', 'internal', 'intranet', 'home', 'corp', 'localdomain', 'home.arpa'];

    /** The configured base (APP_URL without a trailing slash) if links may be built from it, else null. */
    public static function base(): ?string
    {
        $base = rtrim(trim((string) config('app.url')), '/');

        if ($base === '' || !in_array(strtolower((string) parse_url($base, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return null;
        }

        return self::isPublic($base) || config('mail.allow_private_links') ? $base : null;
    }

    /** Absolute public URL of a named route, or null when no public base is configured. */
    public static function route(string $name, mixed $parameters = []): ?string
    {
        $base = self::base();

        return $base === null ? null : $base . route($name, $parameters, false);
    }

    /** Absolute public URL of an application path ("/item-sales"), or null. */
    public static function to(string $path): ?string
    {
        $base = self::base();

        return $base === null ? null : $base . '/' . ltrim($path, '/');
    }

    /** True when the URL's host can be reached from the internet (not private, loopback or local-only). */
    public static function isPublic(?string $url): bool
    {
        $host = strtolower(trim((string) parse_url((string) $url, PHP_URL_HOST), '[]'));

        if ($host === '') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            // Global addresses only: excludes private, loopback, link-local, CGNAT (100.64/10) and reserved ranges.
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
        }

        if (!str_contains($host, '.')) {
            return false;
        }

        foreach (self::LOCAL_SUFFIXES as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.' . $suffix)) {
                return false;
            }
        }

        return true;
    }
}
