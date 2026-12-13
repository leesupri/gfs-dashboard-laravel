# GFS Portal: e-mail through Microsoft Graph

This doc explains how GFS Portal sends e-mail through Microsoft Graph instead of SMTP. It covers configuration, size limits, error handling, the test command, deployment and rollback.

Graph and SMTP are two separate transports, selected with `MAIL_MAILER`. The app uses exactly one at a time. If the chosen transport fails, it never switches to the other.

## 1. Architecture

```
Mailable (unchanged view, subject, attachments)
  └─ Laravel Mail  ── MAIL_MAILER=graph ──▶ GraphMailTransport (app/Mail/Graph)
                                              ├─ GraphMessageBuilder: sender check, size check, JSON body
                                              ├─ GraphTokenProvider:  OAuth 2.0 client credentials, encrypted token cache
                                              └─ POST https://graph.microsoft.com/v1.0/users/{GRAPH_MAIL_SENDER}/sendMail
                   ── MAIL_MAILER=smtp  ──▶ SMTP (smtp.office365.com), as before
```

* **What stays the same:** every e-mail is still a Laravel Mailable. Templates, subjects, recipients, attachments, permissions, delivery records and duplicate protection are unchanged. Only the last step changes: the message is handed to Graph instead of an SMTP server.
* **Registration:** the transport is registered in `AppServiceProvider` (`Mail::extend('graph', …)`). `config/mail.php` holds only plain values, so `php artisan config:cache` works.
* **One request per e-mail:** the message goes as JSON in a single `sendMail` request. That uses less space for attachments than MIME, which is base64-encoded and runs about 1.8 times the file size.
* **Sent Items:** a copy is saved to the sender mailbox's Sent Items. This is Graph's default (`GRAPH_MAIL_SAVE_TO_SENT_ITEMS=true`).
* **Reply-To:** every message that sets no Reply-To of its own gets `support@pimsgundaling.com` (`MAIL_REPLY_TO_ADDRESS`), so replies to `noreply@` reach support.
  * A Reply-To set by the Mailable always wins and is never combined with the default.
  * This applies to every mailer (Graph and SMTP), through `App\Mail\DefaultReplyTo` on Laravel's `MessageSending` event.
  * Laravel's own global `mail.reply_to` is deliberately not used: Laravel adds it next to a Mailable's own Reply-To instead of replacing it.
  * Reply-To is only a header. The app needs no access to the support mailbox and gets none.
* **Message fields:** To, CC, BCC and Reply-To are mapped one to one. Envelope-only recipients (rare) are added as BCC.
  * Subjects, display names, bodies and attachment file names are sent as UTF-8 JSON, unchanged (no MIME encoding).
* **HTML and plain text:**
  * A Graph message has **one** body, either HTML or Text.
  * An HTML-only message is sent as HTML, and a text-only message as Text.
  * A message with both (multipart/alternative) is sent with its **HTML** part. The plain-text part is an alternative view of the same content, so dropping it loses no information.
  * Every GFS Portal e-mail is HTML-only today.
* **Attachments:** every file is sent as a `fileAttachment` with its own file name and MIME type (XLSX: `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`), in order, byte for byte.
* **No new dependency:** the transport uses Laravel's HTTP client (Guzzle) and Symfony Mailer, both already installed.

### Token lifecycle

1. **Request.** On the first e-mail, the app gets an access token from `https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token`.
   * Grant type: `client_credentials`.
   * Scope: `https://graph.microsoft.com/.default`, which means "the permissions already granted". Nothing new is requested.
2. **Cache.** The token is stored in the application cache (`CACHE_STORE`, the app database in production), **encrypted with `APP_KEY`**.
   * It stays there until **5 minutes before it expires**. Tokens last about an hour, so Entra ID is called about once an hour.
   * `gfs_app` and `gfs_scheduler` share the same token.
3. **One refresh at a time.** A process that finds no valid token takes a short cache lock and checks the cache again before asking Entra ID. Other processes wait up to 15 seconds and then use its token.
4. **Rotated secret.** The cache key includes a hash of tenant, client ID and secret, so a new secret never reuses an old token.
5. **Rejected token.** If Graph rejects a token (401), the app gets a new token and retries **once**. This is the only automatic repeat (section 5).
6. **What is never written anywhere:** tokens and the client secret. They do not appear in logs, messages, the history, command output or exception text. Error text from Microsoft passes through `SecretRedactor`, which now also knows `GRAPH_MAIL_CLIENT_SECRET`.

## 2. Configuration

Set these in the server's `.env`. Production `.env` changes are made by the administrator; this release does not change any `.env` file.

```dotenv
MAIL_MAILER=graph
MAIL_FROM_ADDRESS=noreply@pimsgundaling.com
MAIL_FROM_NAME="GFS Portal"          # display name; the current production value may differ, keep it or change it

GRAPH_MAIL_TENANT_ID=<directory (tenant) ID>
GRAPH_MAIL_CLIENT_ID=<application (client) ID>
GRAPH_MAIL_CLIENT_SECRET=<client secret value>
GRAPH_MAIL_SENDER=noreply@pimsgundaling.com
GRAPH_MAIL_CONNECT_TIMEOUT=10        # seconds to connect
GRAPH_MAIL_TIMEOUT=30                # seconds for the whole request
```

Optional settings (defaults shown):

| Variable | Default | Meaning |
|---|---|---|
| `GRAPH_MAIL_SAVE_TO_SENT_ITEMS` | `true` | Keep a copy in the sender mailbox's Sent Items |
| `GRAPH_MAIL_MAX_REQUEST_BYTES` | `4000000` | Request size limit. It can be set lower, never higher. |
| `GRAPH_MAIL_CACHE_STORE` | `CACHE_STORE` | Cache store for the encrypted token |
| `MAIL_REPLY_TO_ADDRESS` | `support@pimsgundaling.com` | Default Reply-To (any mailer). Set it empty for none. |
| `MAIL_REPLY_TO_NAME` | none | Display name for the default Reply-To |

* **Authorised sender.** `MAIL_FROM_ADDRESS` must equal `GRAPH_MAIL_SENDER`.
  * Every message's From address, and any Sender header, is checked against `GRAPH_MAIL_SENDER` before anything is sent.
  * A different address is refused (`sender`) and no request is made.
  * The app only ever calls `/users/{GRAPH_MAIL_SENDER}/sendMail`.
* **`GRAPH_MAIL_SENDER` fallback.** If it is not set, it defaults to `MAIL_FROM_ADDRESS`. Set it explicitly anyway.
* **SMTP settings.** `MAIL_HOST`, `MAIL_USERNAME` and `MAIL_PASSWORD` stay in `.env` for rollback. With `MAIL_MAILER=graph` they are not used.
* **After any `.env` edit,** apply it with `scripts\deploy-update.ps1 -Apply -ConfigOnly` ([opcache-deployment.md](opcache-deployment.md)). Never run `config:cache` or `config:clear` by hand on the server.

### Mailbox permission scope (unchanged)

The app registration keeps its existing setup. **Nothing is added:**

* the **Mail.Send** application permission, with admin consent;
* an **Exchange application RBAC** scope that limits Mail.Send to the sending mailbox;
* Microsoft Entra **Security Defaults** stay as they are.

The transport never asks for:

* Mail.ReadWrite or any other permission;
* SharePoint or OneDrive;
* other mailboxes.

## 3. Attachment and size limits

From Microsoft's documentation:

* [Attach large files to Outlook messages](https://learn.microsoft.com/en-us/graph/outlook-large-attachments): a file attachment **under 3 MB** can be sent in a single request. A file of **3 MB to 150 MB** needs a draft message plus an upload session, and creating the draft needs **Mail.ReadWrite**. This app does not have that permission and does not request it.
* **Request size:** Microsoft reports a request limit of about **4 MB** for `sendMail` ([Microsoft Q&A](https://learn.microsoft.com/en-in/answers/questions/1824204/graph-api-user-sendmail-request-size-limit); bigger requests get HTTP 413). This figure comes from Microsoft's Q&A forum, not the API reference.

What the transport enforces before sending:

| Check | Limit | Result when exceeded |
|---|---|---|
| Each attachment | under 3 MiB (3 145 728 bytes) | refused, kind `too_large`; the message names the file and its size |
| Whole request (JSON, attachments base64) | 4 000 000 bytes, or `GRAPH_MAIL_MAX_REQUEST_BYTES` if lower | refused, kind `too_large` |

* **In practice:** base64 adds a third, so attachments can total about **2.9 MB** per e-mail.
* **Report XLSX files:**
  * Typical files are tens to a few hundred KB.
  * A month of the largest detail reports can come near the limit.
  * Microsoft Graph itself has no row limit.
* **When an e-mail is too large:**
  * it is **not sent**; attachments are never removed and reports are never shortened;
  * the reason is shown to the person who sent it (Send Report by E-mail) and recorded in the e-mail history and the schedule's "Last send";
  * the fix is a shorter period, fewer reports per e-mail, or separate e-mails.
* **Why there is no workaround:** an upload session would need Mail.ReadWrite, and SharePoint or OneDrive links are out of scope.

## 4. Accepted is not delivered

Graph answers a successful `sendMail` with **HTTP 202 Accepted** and no body. Microsoft says this "doesn't indicate that the request processing has completed" ([user: sendMail](https://learn.microsoft.com/en-us/graph/api/user-sendmail?view=graph-rest-1.0)). The message can still bounce, be quarantined or land in junk.

How the app reports a 202:

* **History and screens:** "Sent" and "accepted by the mail service". The e-mail history explains that this does not mean it reached the inbox.
* **Menu cost alerts:** status `accepted`, as before.
* **Message ID:** the Graph `request-id` is kept as the message ID. Use it to look the message up with Microsoft support.
* **To confirm delivery:** check the recipient's inbox, or run an **Exchange admin center message trace**.

## 5. Error handling

| What happened | Kind | Sent? | Automatic retry? |
|---|---|---|---|
| HTTP 202 | accepted | accepted for processing | n/a |
| 429 throttled | `throttled` | no | yes, bounded, never before `Retry-After` |
| No connection: DNS, TCP or TLS failed before the request left | `unavailable` | no | yes |
| Entra ID (token request) unreachable, 429 or 5xx, 503 included | `throttled` / `unavailable` | no: only a token request, no message involved | yes |
| Sign-in refused (wrong ID, expired secret) | `auth` | no | no |
| 401 twice (after one token renewal) | `auth` | no | no |
| 403 (Mail.Send consent or RBAC scope) | `permission` | no | no |
| 404 sending mailbox not found | `mailbox` | no | no |
| 413, attachment or request over the limit | `too_large` | no | no |
| 400 / other 4xx | `invalid` | no | no |
| From is not the authorised sender | `sender` | no | no |
| Setting missing | `config` | no | no |
| **Time-out or dropped connection after the request was sent; sendMail 500, 502, 503, 504** | **unknown** | **maybe** | **never** |

* **Outcome unknown** means Graph may already have accepted the message, so the app never sends it again automatically.
  * The transport works out whether the request left the server from cURL's own report (connect error codes, pretransfer time).
  * When it cannot tell, it treats the outcome as unknown.
  * Everything shows it as **Outcome unknown**, with the advice to check with the recipient before sending again.
* **Why 503 from sendMail is treated as unknown (release decision for v1.0.1):**
  * Microsoft's [error reference](https://learn.microsoft.com/en-us/graph/errors) says of 503: "You can repeat the request after a delay, the length of which can be specified in a Retry-After header."
  * Nothing guarantees, though, that the message was not taken in before the service answered 503. The conservative choice is to send nothing twice automatically: a 503 on sendMail is **Outcome unknown**, like 500, 502 and 504.
  * A 503 from the **token endpoint** (Entra ID) stays retryable: that request carries no message.
* **Retryable on sendMail:** only 429 (throttled) and connection failures **verified** to have happened before the request left the server (DNS, TCP connect or TLS handshake errors with no data sent). Everything else is permanent or unknown.
* **Retry-After:** for 429, Microsoft says the client "shouldn't attempt to repeat the request until an amount of time has elapsed" ([errors](https://learn.microsoft.com/en-us/graph/errors), [throttling](https://learn.microsoft.com/en-us/graph/throttling)).
  * The header is kept on the exception (`RetryAfterHint`).
  * It is read both as seconds and as an HTTP date.
  * Scheduled report e-mails and menu cost alerts never retry earlier than it asks.
  * When the requested delay goes beyond the retry window, the retry is **not made**; the delay is never shortened. The window is midnight for scheduled reports and 24 hours for menu cost alerts. The failure stays visible, with the reason.
* **Classes in code:**
  * `GraphMailException`: retryable;
  * `GraphMailPermanentException`: implements `App\Mail\Transport\PermanentDeliveryFailure`;
  * `GraphMailOutcomeUnknownException`: implements `App\Mail\Transport\DeliveryOutcomeUnknown`.
* **Safe to show:** every message is suitable for staff. It includes the HTTP status, Graph's error code and the request-id, but never credentials, tokens or message content.

### Each e-mail feature

| Feature | Before | With Graph |
|---|---|---|
| Scheduled report e-mails (`reports:email-scheduled`, every 5 min) | the day was marked done only when something was sent, so a failure was retried every 5 minutes, without limit, rebuilding the reports each time | See "Scheduled report e-mails" below: bounded retries for temporary failures only, and only to the recipients that had one. |
| Send Report by E-mail (on demand) | sent / failed | accepted ("accepted by the mail service"), failed (with the reason) or outcome unknown; nothing is retried |
| Report e-mail history | sent / failed | statuses shown as **Accepted** (stored as `sent`), **Failed** and the new **Outcome unknown** (filter and amber badge); the schedule list counts each separately |
| Menu cost alerts (dispatcher, optional queue job with `tries=1`) | failures retried with backoff when automatic retries are on | Permanent failures are not retried automatically. Unknown outcomes are recorded like a stale "sending" delivery ("Outcome unknown…"), so neither retries nor "Retry failed" send them. Only a confirmed **Resend** sends again. Temporary failures: bounded by `max_delivery_attempts` (default 3), 5, 10, 20 … minutes apart, or later when `Retry-After` asks for it. A `Retry-After` beyond 24 hours stops automatic retries ("Retry failed" remains available) instead of retrying early. |
| Daily Cost Alert (`cost:check-daily`) | sent once a day (the day's guard is set either way); a failure was printed to the scheduler output only | Still sent once and never retried, so there are no duplicates. A missed alert can be sent with `cost:check-daily --force`. Each failure is now **logged** ("Daily cost alert e-mail: outcome unknown / not accepted (permanent) / not accepted"). |
| Menu cost reminders | once a day; state saved before sending; failures ignored silently | unchanged (once a day, no retry); failures are now **logged** |
| Helpdesk ticket e-mails (new ticket, reply, status, assignment) | sent once; failures ignored silently. A failed confirmation also skipped the support-inbox copy. | Sent once, never retried. The confirmation and the support copy are now sent independently. Failures are **logged** with the ticket number, never the visitor's address. The ticket is saved either way. |
| Test e-mail (Settings → Cost Alert) | stopped at the first failure: "Failed to send test email" | each recipient reported: accepted by the mail service / not accepted / outcome unknown, with the reason |

### Scheduled report e-mails

Each recipient gets its own e-mail, and each recipient's result is one of these:

| Result | What happens next |
|---|---|
| **Accepted** | not e-mailed again automatically that day |
| **Outcome unknown** (time-out after sending, 500, 502, 503, 504) | not e-mailed again automatically; check with them, then use **Send now** if needed |
| **Failed, permanent** (too large, sender, permission, configuration) | not retried; the reason is in the history and in "Last run" |
| **Failed, temporary** (429, verified no-connection, Entra ID unavailable) | retried for **that recipient only**, at most **3 attempts a day in total**: 15 minutes, then 30 minutes later, or later if `Retry-After` asks. A retry that would fall after midnight is not made. |

* **Partial failures.** When one recipient fails temporarily and the others are accepted, the retry goes to the failed recipient only. Accepted recipients are not e-mailed again automatically.
* **Where the retry state lives:** in the existing application cache. In production that is the database store (`CACHE_STORE=database`, table `cache` in the app database), so no migration is needed.
  * Key: `report-schedule:{id}:{date}:retry`, kept until midnight.
  * It holds the attempt number, the recipients still pending and the earliest retry time.
  * It survives restarts of `gfs_app` and `gfs_scheduler` (tested with the database store).
  * The next day starts fresh.
* **No overlapping sends:**
  * The scheduler runs `reports:email-scheduled` with `withoutOverlapping()`.
  * Each schedule also takes its own cache lock (`report-schedule:{id}:sending`, at most 30 minutes) while it sends, so a scheduler run, a retry and **Send now** never send the same schedule at the same time.
  * After taking the lock, the command checks again that the schedule is still due.
  * A second run is skipped with a message. A Send now that finds the lock held reports a failure, and nothing is sent.
* **Missing retry state fails safe.** If today's automatic send already ran (it wrote history rows) but the retry state is gone, nobody is e-mailed again. The state can be lost when the cache is emptied, for example by `cache:clear`, which must never be run in production.
  * Which recipients were accepted is then unknown to the command, so the day is closed.
  * "Last run" says "Not sent again: … retry information is missing … use Send now if needed".
  * The price is that a recipient with a pending temporary failure may not get that day's e-mail. That recipient is visible as **Failed** in the history.
* **Not exactly-once.** These rules avoid automatic duplicates; they do not guarantee that each recipient gets exactly one e-mail. Duplicates remain possible in these cases:
  * **Send now** and menu cost **Resend** (deliberate extra copies);
  * a recipient listed twice under different spellings;
  * Exchange itself;
  * a process that ends between Graph's 202 and the history row being written. The 202 means sent, but no record says so: a later automatic run may then treat the day as not yet attempted, or close it through the missing-state rule.

  Missed e-mails are possible too, after the missing-state rule or when retries run out. Both cases show in the history.
* **"Finished for today" means attempted, not delivered.** When nothing is left to retry, the schedule is marked done for the day (`last_sent_on`).
  * "Last run" on the schedule list spells out each recipient group: "Accepted", "Partly accepted", "Outcome unknown" or "Not accepted".
  * The history keeps one row per recipient and attempt. Failed attempts stay visible as **Failed**.
* **Send now** always sends to every recipient, as an extra copy. Recipients it settles are taken off the day's automatic retry list, so the retry does not send them a third copy.
* **A report that cannot be built** (data error) still finishes the day at once, as before.

* **Nothing bypasses Laravel Mail.**
  * There are no Notification classes.
  * The only raw socket in the code is the receipt printer (port 9100).
  * Every Mailable uses the global From address, HTML views and file attachments, with no embedded images.

## 6. Test command

`mail:graph-test` checks Microsoft Graph mail in three steps that are kept apart. It prints which settings are set, never their values.

| Step | Network | E-mail | Option |
|---|---|---|---|
| Configuration: settings present, sender matches From, test message passes the sender and size checks | none | none | `--dry-run` stops here |
| 1. Access token from Entra ID | Entra ID only | none | `--check-token` (or no `--to`) stops here |
| 2. One test e-mail through the Graph transport | Graph | **one** | `--to=address`; asks for confirmation, or `--yes` |

Run it inside the container. The `-T` flag means there is no terminal for the question, so step 2 needs `--yes`:

```powershell
docker compose exec -T --user www-data gfs_app php artisan mail:graph-test --dry-run
docker compose exec -T --user www-data gfs_app php artisan mail:graph-test --check-token
# Sends ONE e-mail: only to an agreed test address, with approval
docker compose exec -T --user www-data gfs_app php artisan mail:graph-test --to=<test address> --yes
```

* **On success, step 2 prints** `ACCEPTED for processing by Microsoft Graph (HTTP 202), request-id …`, followed by a reminder that accepted is not delivered.
* **The command uses the Graph transport directly,** so it works before `MAIL_MAILER=graph` is switched on.
* **Automated tests** fake every HTTP call (`Http::fake`, `Http::preventStrayRequests`). They never contact Microsoft or send e-mail.

## 7. Deployment

There are no migrations and no new packages. The code works with any `MAIL_MAILER`: until it is set to `graph`, mail goes through the current SMTP settings, with the same result as today (see section 8: SMTP authentication is blocked).

**How settings reach the app and the scheduler.**
* Both containers read `.env` from the bind-mounted project folder; `docker-compose.yml` has no `env_file`.
* `deploy-update.ps1 -Apply -ConfigOnly` builds the Laravel config cache **once**, as `www-data`, in that shared folder. It then force-recreates **`gfs_app`** (PHP-FPM restart) and **`gfs_scheduler`**, so both use the same new settings.
* It runs no `git`, `composer`, `npm`, migration, `cache:clear` or `optimize:clear`. The Smart Report Cache settings and data, sessions, scheduler locks and the encrypted Graph token are kept.
* The final verification compares the report cache switches in both containers ("Cache settings (both containers)").


1. **Before you start:** the app registration has Mail.Send (admin consent) and the RBAC scope covers `noreply@pimsgundaling.com`. This is already in place, so nothing changes in Entra ID or Exchange.
2. **Deploy the code** with `scripts\deploy-update.ps1 -Apply` ([opcache-deployment.md](opcache-deployment.md)). `MAIL_MAILER` is still `smtp` at this point.
3. **Add the Graph settings** to the server's `.env` (section 2), keeping `MAIL_MAILER=smtp` for now. Apply them with `scripts\deploy-update.ps1 -Apply -ConfigOnly`.
4. **Check without sending:** run `mail:graph-test --dry-run`, then `mail:graph-test --check-token`. Fix anything reported.
   * Run `--dry-run` in **both** containers, to confirm the scheduler sees the same settings:
     `docker compose exec -T --user www-data gfs_scheduler php artisan mail:graph-test --dry-run`.
5. **Send one test e-mail,** with approval and to an agreed address: `mail:graph-test --to=<address> --yes`. Confirm it arrived. A message trace confirms the sender too.
6. **Switch over:** set `MAIL_MAILER=graph` and apply it with `-ConfigOnly`.
7. **Watch the first real e-mails:**
   * Settings → Scheduled Report Emails → History;
   * the menu cost alert deliveries;
   * `storage/logs` (or Log Viewer) for "Report email failed", "Report email outcome unknown", "Daily cost alert e-mail: …", "Menu cost reminder e-mail: …" and "Ticket … e-mail: …".

The `APP_VERSION` line in production `.env`, if there is one, can stay: it is ignored. The version comes from `config/brand.php`.

## 8. Rollback to SMTP

1. Set `MAIL_MAILER=smtp`. The SMTP settings are still in `.env`.
2. Run `scripts\deploy-update.ps1 -Apply -ConfigOnly`.

> **SMTP rollback does not guarantee delivery.** SMTP authentication (`smtp.office365.com:587` with a username and password) is blocked for this tenant: Security Defaults stay enabled, and they disable this legacy authentication. After a rollback, e-mails will most likely be refused at sign-in. They then show as **Failed** in the history and logs, and are not delivered.
>
> Rollback only switches the transport back; it is not a working fallback. When Graph has a problem, the usual fix is on the Graph side:
> * an expired client secret;
> * consent or the RBAC scope;
> * a Microsoft service incident.
>
> Do not turn off Security Defaults or re-enable SMTP AUTH to make the rollback work.

* **What rollback keeps:**
  * the `graph` mailer stays in the code, unused;
  * the encrypted token stays in the cache until it expires;
  * history rows marked **Outcome unknown** stay as a record.
* **Full code rollback:** use `scripts\deploy-rollback.ps1 -To <commit> -Apply`. The new code added no migrations, and the earlier code ignores the `GRAPH_MAIL_*` settings.

## 9. Known limitations

* **Delivery is not confirmed.** A 202 means accepted, not delivered (section 4).
* **Attachments are under 3 MB each and about 4 MB per request.** Larger reports must be split or sent for a shorter period.
* **The request limit is not in the API reference.** If Microsoft documents a lower one, set `GRAPH_MAIL_MAX_REQUEST_BYTES` to match.
* **Throttling is handled by later retries, not by waiting.** Microsoft gives Outlook limits per app and mailbox of 10 000 requests per 10 minutes and 4 concurrent requests ([throttling limits](https://learn.microsoft.com/en-us/graph/throttling-limits)). That is far above this app's volume.
  * A 429 is never waited out inside a request.
  * Scheduled reports and menu cost alerts retry later (bounded, after `Retry-After`).
  * Daily Cost Alert, reminders and ticket e-mails are sent once only. A failure there is logged, not retried.
* **Retry tracking is cache-based (v1.0.1).** It uses the existing database-backed application cache, so no migration was needed. Its limits:
  * Emptying the cache loses pending retries. The fail-safe rule then closes the day without sending, and the recipient may miss that day's report.
  * State is only kept until midnight.
  * Locks expire after 30 minutes if a process dies.
  * The rules prevent automatic duplicates in the cases above but are **not an exactly-once guarantee**.
  * A dedicated database table would make the state durable and auditable; it is left for a later release because it needs a migration.
* **503 is never retried automatically on sendMail.** A short Graph outage therefore leaves "Outcome unknown" entries that a person must check, even though most of them were probably not delivered. This is the conservative choice: a missed copy is preferred to a duplicate.
* **The client secret expires.** Renew it in Entra ID before it does, update `GRAPH_MAIL_CLIENT_SECRET` and apply it with `-ConfigOnly`. An expired secret shows as `auth` ("an expired client secret is the usual cause").
* **Outcome unknown needs a person to check.** Ask the recipient, or check the message trace, then use Resend or Send now.
