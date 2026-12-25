<?php

/*
 * Public support tickets (Phase 6E.1, RM-03): limits on submission and on the status lookup.
 *
 * A "visitor" is a verified client address (App\Helpers\ClientIp::verified): a tunnel visitor reported
 * by Cloudflare, or a direct connection. LAN browsers reach PHP through the Docker gateway and share one
 * address, so they are limited together per shared source with broader limits; the per-email limit still
 * applies to each of them. Page views (GET) are never limited here.
 */
return [

    'throttle' => [
        // Submission (POST /tickets)
        'per_ip_10min'               => (int) env('TICKET_MAX_PER_IP_10MIN', 5),
        'per_ip_hour'                => (int) env('TICKET_MAX_PER_IP_HOUR', 20),
        'per_email_10min'            => (int) env('TICKET_MAX_PER_EMAIL_10MIN', 3),
        'per_shared_source_10min'    => (int) env('TICKET_MAX_PER_SHARED_SOURCE_10MIN', 25),
        'per_shared_source_hour'     => (int) env('TICKET_MAX_PER_SHARED_SOURCE_HOUR', 60),

        // Status lookup (POST /tickets/status)
        'lookups_per_ip_10min'            => (int) env('TICKET_LOOKUPS_PER_IP_10MIN', 10),
        'lookups_per_shared_source_10min' => (int) env('TICKET_LOOKUPS_PER_SHARED_SOURCE_10MIN', 60),
        'lookups_per_ticket_10min'        => (int) env('TICKET_LOOKUPS_PER_TICKET_10MIN', 5),
    ],

    // Phase 6E.3 K-2: minutes a browser session may see a ticket after submitting it or looking it up with the
    // matching email. Afterwards the next person at a shared computer sees only the lookup form.
    'view_minutes' => (int) env('TICKET_VIEW_MINUTES', 15),

    // Phase 6E.3 K-1: how long a repeated form (double click, browser retry) waits for the first request to finish.
    'duplicate_wait_ms' => (int) env('TICKET_DUPLICATE_WAIT_MS', 5000),

];
