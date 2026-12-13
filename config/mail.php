<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        /*
        | Microsoft Graph sendMail (App\Mail\Graph\GraphMailTransport), MAIL_MAILER=graph. Sends only as
        | GRAPH_MAIL_SENDER (must equal MAIL_FROM_ADDRESS), with the app registration's existing Mail.Send
        | application permission and Exchange RBAC scope. No automatic fallback to SMTP: switch back with
        | MAIL_MAILER=smtp. See docs/microsoft-graph-mail.md.
        */
        'graph' => [
            'transport' => 'graph',
            'tenant_id' => env('GRAPH_MAIL_TENANT_ID'),
            'client_id' => env('GRAPH_MAIL_CLIENT_ID'),
            'client_secret' => env('GRAPH_MAIL_CLIENT_SECRET'),
            'sender' => env('GRAPH_MAIL_SENDER', env('MAIL_FROM_ADDRESS')),
            'connect_timeout' => (int) env('GRAPH_MAIL_CONNECT_TIMEOUT', 10),
            'timeout' => (int) env('GRAPH_MAIL_TIMEOUT', 30),
            'save_to_sent_items' => (bool) env('GRAPH_MAIL_SAVE_TO_SENT_ITEMS', true),
            // Request and attachment limits (bytes); see GraphMessageBuilder. Lower them, never raise them.
            'max_request_bytes' => (int) env('GRAPH_MAIL_MAX_REQUEST_BYTES', 4000000),
            'max_attachment_bytes' => 3145728,
            // Cache store for the encrypted access token (null: the default store).
            'cache_store' => env('GRAPH_MAIL_CACHE_STORE'),
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            'transport' => 'resend',
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', 'Example'),
    ],

    /*
    | Reply-To for every message that sets none itself (App\Mail\DefaultReplyTo): replies to
    | noreply@ reach the support mailbox. A Mailable's own Reply-To wins. Deliberately not named
    | "reply_to": Laravel would add that one next to a Mailable's own Reply-To instead of replacing it.
    | Only a header: the sending app gets no access to the support mailbox. Empty = no default.
    */
    'default_reply_to' => [
        'address' => env('MAIL_REPLY_TO_ADDRESS', 'support@pimsgundaling.com'),
        'name' => env('MAIL_REPLY_TO_NAME'),
    ],

    /*
    | Support inbox that receives a CC of every new ticket submission.
    | Set SUPPORT_NOTIFY_EMAIL in .env to a team inbox address.
    */
    'support_notify_email' => env('SUPPORT_NOTIFY_EMAIL'),

    /*
    | Links in e-mails start from APP_URL (App\Helpers\PublicUrl). When APP_URL is a private or
    | local address they are left out, so no LAN or localhost address reaches a recipient.
    | true allows them: local testing only, never in production.
    */
    'allow_private_links' => (bool) env('MAIL_ALLOW_PRIVATE_LINKS', false),

];
