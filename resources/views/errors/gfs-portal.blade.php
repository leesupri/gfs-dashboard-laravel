@php
    /*
     * GFS Portal error page (Phase 6E.1, RM-02): one standalone template for every status code.
     * Built from the supplied Farmstead adaptation (review package phase6e1-errors) and the original
     * 3D error pages (backup: _gundaling-review/phase6e1-backup-20261225).
     *
     * Safe while the application is failing: no account, session, translation, routing, database, Quinos,
     * Vite or CDN. Static files only, from /assets/gfs-errors (public). No script: the artwork, copy and
     * action work with JavaScript off. No automatic retry and no reload button: a 500 or 504 must never
     * repeat a form, payment, collection or preparation action. Nothing from the exception is shown
     * except the message of a 403 (written by the application, escaped, short).
     */
    $gfsMessages = [
        400 => ['Check the request', 'Check the link or the form details, then open the page again.'],
        401 => ['Sign in required', 'Sign in with an account that has access to this page.'],
        402 => ['Payment required', 'Check the payment status before taking any further action.'],
        403 => ['Access restricted', 'Your account cannot open this page. Ask your manager if you need access.'],
        404 => ['Page not found', 'The link may be out of date. Open the portal to find the page you need.'],
        405 => ['Action unavailable', 'This page does not support that action. Open it from the portal menu.'],
        406 => ['Format unavailable', 'The portal cannot return this information in the requested format.'],
        407 => ['Network sign-in required', 'Sign in to your network proxy before opening the portal.'],
        408 => ['Request timed out', 'Check your connection. If you submitted a change, check its status before trying again.'],
        409 => ['Changes conflict', 'Open the latest record and compare it with your changes before saving.'],
        410 => ['Page no longer available', 'This link is no longer in use. Find the current page in the portal.'],
        411 => ['Incomplete request', 'The server needs the size of the request. If the problem continues, contact IT.'],
        412 => ['Details have changed', 'Review the latest record before continuing.'],
        413 => ['Upload too large', 'Choose a smaller file or split the upload into smaller parts.'],
        414 => ['Link too long', 'Open the page from the portal and select fewer filters.'],
        415 => ['Unsupported format', 'Check which file types the form accepts.'],
        416 => ['Download interrupted', 'The requested part of the file is unavailable. Start the download from the beginning.'],
        417 => ['Request not accepted', 'The server cannot handle this request. Contact IT if the problem continues.'],
        418 => ['Request unavailable', 'This action is not available here. Use the portal menu to continue.'],
        419 => ['Session expired', 'Sign in again and check your latest changes before submitting the form again.'],
        421 => ['Wrong destination', 'Check the address or open the page from the portal.'],
        422 => ['Check your details', 'Review the required fields and use the format shown on the form.'],
        423 => ['Record locked', 'Wait until the record is available, then review the latest details.'],
        424 => ['Previous step failed', 'Check the previous step before continuing.'],
        425 => ['Request sent too early', 'Wait for the connection to finish, then check the record before trying again.'],
        426 => ['Connection upgrade needed', 'Use a supported browser and a secure connection to open the portal.'],
        428 => ['Latest version required', 'Open the latest record before making changes.'],
        429 => ['Too many requests', 'Please wait before trying again. If you submitted a form, check its status first.'],
        431 => ['Request headers too large', 'Open the portal in a private browser window. If the problem continues, contact IT.'],
        451 => ['Page restricted', 'This page is unavailable for legal reasons.'],
        500 => ['Something went wrong', 'If you submitted a change, check the record before trying again.'],
        501 => ['Action not supported', 'This server does not support the requested action.'],
        502 => ['Service interrupted', 'The portal did not get a valid response. Check the record before repeating an action.'],
        503 => ['Portal unavailable', 'Please come back shortly. Check any recent changes before submitting them again.'],
        504 => ['Response timed out', 'Your action may have completed. Check the record before trying again.'],
        505 => ['Connection not supported', 'Open the portal in a supported browser. Contact IT if the problem continues.'],
        506 => ['Configuration error', 'The server cannot display this page. Please contact IT.'],
        507 => ['Server storage full', 'Contact IT. Check your latest changes before submitting them again.'],
        508 => ['Request could not finish', 'The server detected a loop. Please report this page to IT.'],
        510 => ['Request not supported', 'The server needs additional information to handle this request. Please contact IT.'],
        511 => ['Network sign-in required', 'Complete your network sign-in before opening the portal.'],
        520 => ['Unexpected response', 'The portal received an unexpected response. Check any recent changes before trying again.'],
        521 => ['Server unavailable', 'The portal could not connect to the server. Please check back shortly.'],
        522 => ['Connection timed out', 'The server did not connect in time. Check any recent actions before trying again.'],
        523 => ['Server unreachable', 'The portal cannot reach the server. Please check back shortly.'],
        524 => ['Response timed out', 'Your action may have completed. Check the record before trying again.'],
        525 => ['Secure connection failed', 'A secure connection could not be established. Please contact IT.'],
        526 => ['Certificate not verified', 'The server certificate could not be verified. Please contact IT.'],
        530 => ['Connection problem', 'The portal cannot connect to the service. Please check back shortly.'],
    ];
    $gfsCode = (int) ($gfsCode ?? 500);
    $gfsKnown = isset($gfsMessages[$gfsCode]);
    [$gfsTitle, $gfsMessage] = $gfsMessages[$gfsCode] ?? ($gfsCode >= 500
        ? ['Service unavailable', 'Check any recent changes before trying again.']
        : ['Request unavailable', 'Open the portal to find the page you need.']);
    $gfsSignIn = in_array($gfsCode, [401, 419], true);
    $gfsUrl = $gfsSignIn ? '/login' : '/';
    $gfsAction = $gfsSignIn ? 'Sign in' : 'Back to portal';

    // 403 only: the application's own reason (for example "You do not have permission to approve stock counts.").
    $gfsDetail = null;
    if ($gfsCode === 403 && isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
        $gfsReason = trim((string) $exception->getMessage());
        $gfsDetail = $gfsReason !== '' && mb_strlen($gfsReason) <= 160 ? $gfsReason : null;
    }
    // Portal branding convention (BrandingTest): "<page> — GFS Portal" titles and the owner's copyright line. Config only, no database.
    $gfsBrand = (string) config('brand.name', 'GFS Portal');
    $gfsOwner = (string) config('brand.owner', 'Gundaling Farmstead');
    $gfsAssets = '/assets/gfs-errors';
    $gfsCss = @filemtime(public_path('assets/gfs-errors/portal.css')) ?: '1';
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex,nofollow">
    <title>{{ $gfsCode }} · {{ $gfsTitle }} — {{ $gfsBrand }}</title>
    @include('partials.favicon')
    <link rel="stylesheet" href="{{ $gfsAssets }}/portal.css?v={{ $gfsCss }}">
</head>
<body>
    <main>
        <header>
            <img src="{{ $gfsAssets }}/farmstead-logo.webp" alt="Gundaling Farmstead" width="120" height="80" fetchpriority="high">
        </header>
        <section aria-labelledby="heading">
            <div class="number" aria-hidden="true">
                @if ($gfsKnown)
                    {{-- alt shows the digits if the SVG cannot load; the wrapper is aria-hidden, so screen readers use the h1. --}}
                    <img src="{{ $gfsAssets }}/numbers/{{ $gfsCode }}.svg" alt="{{ $gfsCode }}" width="362" height="160" fetchpriority="high">
                @else
                    <span>{{ $gfsCode }}</span>
                @endif
            </div>
            <h1 id="heading"><span class="sr">{{ $gfsCode }}. </span>{{ $gfsTitle }}</h1>
            <p>{{ $gfsMessage }}</p>
            @if ($gfsDetail !== null)
                <p class="detail">{{ $gfsDetail }}</p>
            @endif
            <a class="action" href="{{ $gfsUrl }}">{{ $gfsAction }}</a>
        </section>
        <footer>© {{ date('Y') }} {{ $gfsOwner }}. All rights reserved.</footer>
    </main>
    <div class="scene" aria-hidden="true"></div>
</body>
</html>
