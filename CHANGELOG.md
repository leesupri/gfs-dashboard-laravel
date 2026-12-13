# Changelog

All notable changes to GFS Portal. The version shown in the app (footer, System Health) comes from
`config/brand.php` (`version`); bump it there and add an entry here with each release.

## [1.0.1] - unreleased

### Production reports (hotfix, deployed before this release was numbered)

- Production Summary and Production Card reworked; new **Production Detail** report with advanced filters.
- Production exports standardised to XLSX.
- Today's production data protected for restricted staff; new permission `reports.productionDetail`
  (not assigned to anyone automatically).
- Production cost reconciliation improved.
- Custom 503 maintenance page; favicon standardised on all pages; error page mascot optimised;
  sidebar active label contrast fixed.
- No database migrations; Quinos stays read-only.

### Microsoft Graph mail transport

- New mailer `graph` (`MAIL_MAILER=graph`): e-mail is sent through Microsoft Graph `sendMail` as the
  one authorised mailbox (`GRAPH_MAIL_SENDER`), using the app registration's existing **Mail.Send**
  application permission and Exchange application RBAC scope. No new permission is requested.
- OAuth 2.0 client credentials. Access tokens are cached encrypted, renewed 5 minutes before expiry,
  and refreshed by one process at a time.
- Attachments are sent in the single sendMail request: under 3 MB each, and at most 4 000 000 bytes per
  request. A larger message is refused with a reason. Attachments are never dropped and reports are
  never cut.
- Failures are classified as retryable (429 throttling, connection failures verified to have happened
  before sending, Entra ID token errors), permanent (sender, size, permission, configuration) or
  **outcome unknown** (time-out after sending, sendMail HTTP 500/502/503/504). An unknown outcome is never
  resent automatically, because Graph may already have accepted the message. 503 is treated as unknown on
  purpose (conservative release decision); a 503 from the token endpoint stays retryable.
- Retry-After is read as seconds or as an HTTP date.
- HTTP 202 is recorded as "accepted by the mail service", not as delivered. The report e-mail history
  has a new status, **Outcome unknown**.
- Scheduled report e-mails:
  - Temporary failures (429, or verified no-connection before sending) are retried for the affected
    recipients only, at most 3 attempts a day, 15 then 30 minutes apart, or later when Retry-After asks
    for it. Retry-After is never shortened: a retry that would fall after midnight is not made.
  - Accepted recipients are not e-mailed again automatically, and unknown outcomes and permanent
    failures are never retried automatically.
  - Retry state is kept in the existing database-backed application cache, so it survives container
    restarts. A per-schedule lock stops overlapping sends.
  - If the retry state is missing after today's automatic send already ran, nobody is e-mailed again
    (fail safe; shown in "Last run").
  - Duplicates are avoided, but exactly-once delivery is not guaranteed (see the guide).
  - Previously a failure was retried every 5 minutes, without limit, rebuilding the reports each time.
  - "Last run" now reads Accepted, Partly accepted, Outcome unknown or Not accepted, per recipient.
  - "Send now" still sends to everyone on request.
- Menu cost alert deliveries:
  - Permanent failures are not retried automatically.
  - Unknown outcomes are recorded like a stale "sending" delivery, so neither retries nor "Retry failed"
    send them again.
  - Automatic retries never run before Retry-After; a Retry-After beyond 24 hours stops automatic retries
    instead of retrying early.
- Replies go to support: every e-mail without its own Reply-To gets `support@pimsgundaling.com`
  (`MAIL_REPLY_TO_ADDRESS`), with any mailer. A Mailable's own Reply-To wins. The support mailbox needs
  no Graph access.
- Daily Cost Alert, menu cost reminders and helpdesk ticket e-mails are still sent once and never retried.
  Their failures are now logged (outcome unknown / not accepted (permanent) / not accepted), with ticket
  numbers, not visitors' addresses.
- Helpdesk: a failed confirmation e-mail no longer skips the copy to the support inbox.
- The Cost Alert test e-mail reports each recipient's result.
- Report e-mail history shows "Accepted" instead of "Sent"; the stored status value is unchanged.
- The size check runs on the exact request body and names each attachment with its size.
- Access tokens and message bodies are marked `#[\SensitiveParameter]`, so they never appear in stack
  traces.
- New command `php artisan mail:graph-test`, with `--dry-run`, `--check-token`, `--to` and `--yes`.
- SMTP stays available (`MAIL_MAILER=smtp`). There is no automatic fallback between the two. SMTP
  authentication is blocked by Security Defaults, so switching back to SMTP does not guarantee delivery
  (see the guide, section 8).
- Guide: [docs/microsoft-graph-mail.md](docs/microsoft-graph-mail.md).

### Version

- One source of truth for the version: `config/brand.php`. `APP_VERSION` in `.env` is no longer read.
- No database migrations and no new dependencies.

## [1.0.0]

- First numbered release of GFS Portal.
