# 34. Ticket submission reliability: durable submission key (Phase 6E.3C, Part C)

**Date:** 2026-12-25. **Status:** defect confirmed and fixed in code. The fix needs migration `2026_12_25_000001_add_submission_key_to_tickets_table.php`. It was tested on isolated SQLite copies and in the disposable harness database (self-test). **It is NOT applied to the populated development database.** Until it is applied, the application keeps the 6E.3B behaviour (cache claim only), unchanged.

Closes D-6E3B-5 (doc 29, §6).

## 1. The defect (confirmed)

Each form carries a one-time `submission_key`. In 6E.3B the key was protected only by a cache claim: "pending" for 120 s, "done" for 2 hours.

| Case | What happened |
|---|---|
| The request committed its ticket and died before marking the claim "done" (connection dropped, PHP worker killed) | After 120 s the claim counted as abandoned. A resend of the same form saved a **second ticket** and sent its mails |
| The cache was cleared or lost (deploy, cache store change, file cache on another worker) | Any resend saved a second ticket |
| The resend arrived more than 2 hours later | Second ticket |

Reproduced in tests on the 6E.3B code path (the fallback test below runs it with the columns removed).

## 2. The fix

| Part | How |
|---|---|
| `tickets.submission_key` | `char(64)`, nullable, **unique**. It holds an HMAC of the form key (app key as secret), never the key itself and nothing personal. It is written in the **same transaction** as the ticket, so a saved form can never be saved again. A second insert with the same key fails on the unique index, and `Ticket::createWithNumber` turns that into `TicketAlreadySubmitted` (never retried as a numbering collision) |
| Lookup first | `TicketController::store` looks the key up before anything else. A saved form gets "This ticket was already submitted. Reference number: X" (JSON 200 with the number), however late the resend comes |
| `tickets.notified_at` | Set by a conditional update (`whereNull('notified_at')->update(...) === 1`) when the "ticket created" mails are claimed. Only one request can win it, so the mails go out **once**. A resend of a form whose request died before mailing sends the never-sent mails; no resend can send them twice |
| Viewing the ticket | A resend shows the ticket page only to the session that saved it (as before). Others get the reference number in the message only |
| Cache claim | Kept for what it does well: simultaneous sends wait for the first instead of racing to the unique index |
| Before the migration | `SubmissionGuard::durable()` checks for both columns. Without them, everything runs exactly as in 6E.3B. The application works with and without the migration |

The migration is additive and nullable, so existing tickets stay valid. `down()` removes both columns. Guards: it refuses `reports_mysql`, `db_gundaling`, and a connection pointing at the Quinos database.

## 3. Tests

`tests/Feature/TicketSubmissionReliabilityTest.php`, 14 tests:

| Scenario | Result |
|---|---|
| Interrupted response after a successful commit, then a resend after **121 s, 10 min, 1 h and 3 h** (data provider) | 1 ticket. The 2 mails are sent once, by the first resend; `notified_at` is set. A further resend sends nothing |
| Resend while the first request still holds its claim | Waits and is told "already submitted" |
| Double click (two sends, one key) | 1 ticket, 1 pair of mails |
| Refresh and resend after success | "Already submitted" with the number, no mail |
| Two forms with identical text (different keys) | 2 tickets, both mailed: legitimate separate tickets are never merged |
| A second insert with the same key | `TicketAlreadySubmitted`; no second row |
| Both requests win the claim (cache race) | Still 1 ticket: the unique index decides |
| Transaction rollback (ticket insert fails) | Nothing saved, "not saved" shown; the same form then succeeds once |
| Mail claim | `claimNotification` succeeds once per ticket |
| Stored value | An HMAC, not the form key |
| Before the migration (columns dropped) | 6E.3B behaviour: the cache guard alone |
| Migration | `down`, `up`, `up` again (idempotent) |

Existing ticket tests unchanged and passing: TicketNumbering, TicketRateLimit, TicketSessionSafety, MailFailureVisibility and FormAccessibility (60 tests).

Process-level, in the harness (doc 28, §7):

- `t7`: an interrupted request plus 3 resends gives 1 ticket and the mails sent once.
- `t8`: 4 resends 10 min, 1 h and 2 h later, two of them simultaneous, give 1 ticket, 4 "already submitted" answers and exactly one pair of mails.
- `t2`: 25 simultaneous copies give 1 ticket and 1 pair of mails.

## 4. To apply (owner approval needed, D-6E3C-4)

1. Back up the application database.
2. Deploy with `scripts/deploy-update.ps1 -ApproveMigrations`. The script refuses pending migrations without it. Note that `2026_12_31_000002` is also pending and would run in the same deploy. Decide on both together.
3. No data change is needed. Tickets created before the migration have `submission_key` and `notified_at` NULL, which is correct: their protection was the cache claim.

Not done here: applying it to the populated development database, or to any other database except the harness's disposable SQLite copies.
