{{--
  The Gundaling favicon, for every page (app, error, maintenance, login, print and receipt pages).
  Root-relative, so it works on the LAN (http) and through Cloudflare (https) without APP_URL, and with no
  database query or storage link, so it also works on error pages and in maintenance mode (including the
  pre-rendered 503). The version is the file's modification time: replacing public/favicon.ico refreshes it.
  Not the receipt printer logo (Printer settings, AppSetting logo_path): that is a print asset.
--}}
@php($faviconVersion = @filemtime(public_path('favicon.ico')) ?: '1')
<link rel="icon" href="/favicon.ico?v={{ $faviconVersion }}" sizes="any">
<link rel="shortcut icon" href="/favicon.ico?v={{ $faviconVersion }}">
