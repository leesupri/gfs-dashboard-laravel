# 26. Audit history and password-change audit (Phase 6E.3A, Parts C and D)

## 1. Self-service password change (D-RM05-2)

| Item | Behaviour |
|---|---|
| Event | `staff.password_changed` |
| Actor and target | Both the account holder |
| Stored detail | `{"outcome":"done","by":"self","target":"<username>"}` plus the row's timestamp |
| Never stored | Current, previous or new password; hash; token; session id; recovery data |
| Consistency | The new hash and the audit row are saved in one transaction. If the audit row cannot be written, the password is not changed (tested) |
| Wrong current password | Nothing changes, nothing is written |
| Told apart from | `staff.password_reset` (an administrator's reset, now `by: administrator`), `staff.created`, `permissions.updated` |

Code: `StaffAdministration::changeOwnPassword()`, called by `AuthController::changePassword`.

## 2. Audit History page (D-RM05-3)

**Where:** Settings, Audit History, `/settings/audit-history` (route `settings.auditHistory`). Also on the Welcome page and as "View this account's audit history" on each account in Security Settings (filtered to that account).

**Permission:** the existing `settings.security` (mapped in `CheckRoutePermission::MAP`). Nobody was granted anything. A dedicated permission is decision D-6E3A-1.

**One system, not a new one:** the page reads the existing `staff_audit_logs` table. It is kept separate from, and links to:

| Record | Where it stays |
|---|---|
| Page visits | Settings, Page Activity Log (`user_page_logs`), linked from the page header when the viewer may open it |
| Quinos activity | Reports, Activity Logs |
| Kitchen evidence | The Kitchen pages |
| Application errors | Log Viewer |

### Filters

From and To (inclusive, last 7 days by default, at most 366 days), Changed by, Staff account changed, Module (staff accounts, permissions, kitchen, menu cost alerts, report cache, stock counts), Event (known events; a refused attempt matches its event), Outcome (done or refused), Search. Every value is checked: anything unknown is ignored, never passed to the query. LIKE wildcards in the search are taken literally (`ESCAPE '!'`, the same on MariaDB and SQLite). 50 entries per page, newest first, "Newer entries" and "Older entries" (no total count, so no `COUNT(*)` over the table).

### What an entry shows

Time (WIB), Done or Refused (text and symbol, not colour alone), module, event in plain words, who made the change, which account it changed, and details:

| Stored as | Shown as |
|---|---|
| Staff and permission rows (JSON from `StaffAdministration`) | Only whitelisted fields: username, title, active, today's reports restricted; name and email only as "Changed (value not recorded)", "set" or "not set"; permissions added, removed, before, after (validated names only); count; the refusal reason as its fixed sentence; who changed a password |
| Other modules' rows (plain sentences) | The sentence, with email addresses replaced by "[email hidden]" and token-like strings (32+ characters) by "[hidden]" |
| A deleted account | Its username, and "Deleted account" for a deleted actor |
| A console or scheduled action | No actor shown |

Never in the page: raw JSON, passwords, hashes, tokens, email addresses (the staff filter lists names and usernames only).

**Search cannot confirm a hidden email:** a row whose text holds an email address is matched only by its event and the staff names, never by its text. Searching "owner" does not reveal that a hidden `owner@…` exists.

**No change, deletion or export:** the route answers GET only; POST and DELETE get 405. There is no export button.

### Design

`DESIGN.md` tokens and existing components (`gfs-card`, the green primary button, the shared field style). One entry per row rather than a wide table, because details vary from one line to a list of permissions; on phones each entry stacks, on desktop it is three columns (when and outcome, what and who, details). Filters fold away behind one button, open automatically when a filter is in use; every field has a visible label and is 44 px tall. States: entries, refused entries, and an empty state ("No audit entries match these filters."). Screenshots at 390 and 1440 px, light and dark: `storage/app/portal-quality-audit/phase6e3a/screenshots/after/after-audit-history-*.png`.

## 3. Tests

`AuditHistoryTest` (16) and the password cases in `StaffPermissionSafeguardsTest`, listed in [24](24-phase6e3a-security-hardening.md) §2.

## 4. Limits and decisions

- **No index on `created_at` or `action`** in `staff_audit_logs`. Fine at today's size; a later migration is proposed (D-6E3A-2), not applied.
- **Plain-text rows** from other modules are shown as written, masked for emails and tokens. A person's name typed into a free-text reason would be shown to Security Settings holders, as it is today in those modules.
- **Retention:** nothing deletes audit rows (D-6E3A-3).
- **Failed current-password attempts** are not audited (the login throttle and the route limit of 10 per minute apply).
