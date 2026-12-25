# 21. Staff and permission safeguards (Phase 6E.3, RM-05)

**What this covers:** Part F of the Phase 6E.3 brief: audit history for staff and permission changes, the last-security-administrator rule, self-lockout protection, and atomic permission replacement. Permission names, presets and screens are unchanged. Only synthetic accounts were used, in in-memory or disposable SQLite databases. No real account was read or changed.

- **Date:** 2026-12-25. **Branch:** `feature/kitchen-operations`, HEAD `7bf1d16`. All changes are uncommitted. **No migration:** the existing `staff_audit_logs` table is used.

## 1. Root cause

`StaffSettingController` and `SecuritySettingController` wrote directly to `staff_users` and `security_permissions`:

- no audit row;
- no transaction: the permission update deleted every row, then inserted the new ones one by one, so a failure in between left the account with fewer permissions;
- no rule protecting the last account with Security Settings access;
- an administrator could deactivate their own account through the edit form. Only self-deletion was refused.

## 2. What changed

| File | Change |
|---|---|
| `app/Services/Staff/StaffAdministration.php` (new) | Every staff and permission change: `create`, `update` (including activate, deactivate and password reset), `delete`, `replacePermissions`. |
| `app/Services/Staff/StaffChangeRefused.php` (new) | Refusal reasons with fixed messages: `self_deactivate`, `self_delete`, `self_security`, `last_security_admin`, `referenced`. |
| `StaffSettingController`, `SecuritySettingController` | Validation unchanged. They call the service and show a refusal as the existing error notice (`session('error')`). |
| `StaffUser` | `api_token` hidden (RM-06, `22` §5). |

## 3. Audit history

Each change writes `staff_audit_logs` rows **in the same transaction** as the change. Both are kept or rolled back together.

| Action | Written when | `description` (JSON) |
|---|---|---|
| `staff.created` | An account is created | `after`: username, title, is_active, restrict_today_report; name and email as `set` / `not set` |
| `staff.updated` | Any of username, title, restrict_today_report, name or email changes | `before` / `after` of the changed fields only; name and email as `changed` |
| `staff.activated`, `staff.deactivated` | `is_active` changes | `before` / `after` of `is_active` |
| `staff.password_reset` | An administrator sets a new password | Nothing but the outcome |
| `staff.deleted` | An account is deleted | `before`: the account snapshot and its permission names. Written before the delete: `target_staff_user_id` is nulled by the foreign key, and the log keeps the username in `target`. |
| `permissions.updated` | The permission set changes | `added`, `removed`, `count` |
| `<action>.refused` | A change is refused | `outcome: refused`, `reason` (a code from §4) |

Every row has `actor_staff_user_id`, `target_staff_user_id`, `action`, `created_at`, `outcome` and `target` (the username).

**Never written:** passwords, password hashes, session ids, CSRF or API tokens, email addresses, display names. `StaffPermissionSafeguardsTest::assertNoSecretsInAudit()` searches every audit row for each of these.

**Not audited:** a save that changes nothing ("No permission changes to save."); an unexpected database failure (the change is rolled back and an error page is shown; writing an audit row through a failing database is not attempted).

## 4. Rules

| Rule | Refused when | Message |
|---|---|---|
| Last security administrator | The change leaves **no active account with `settings.security`**: by deactivation, deletion, removing that permission, or replacing the whole set (a preset). Inactive holders do not count. If no active holder exists already, other changes are not blocked. | "At least one active account must keep Security Settings access. Give that access to another active account first." |
| Self-deactivation | The actor deactivates their own account | "You cannot deactivate your own account. Ask another administrator." |
| Self-deletion (kept) | The actor deletes their own account | "You cannot delete your own account." |
| Self-removal of Security Settings | The actor removes `settings.security` from their own set. Other changes to their own permissions are allowed. | "You cannot remove your own Security Settings access. Ask another administrator." |
| Referenced account | A record that must keep its author refers to the account (for example `stock_counts.created_by`, restrict on delete) | "This account cannot be deleted because other records refer to it. Deactivate it instead." |

There is no emergency account and no bypass. Recovery from a locked-out portal goes through another administrator. If every holder is gone, it takes a database change by the server owner, as today.

**Bulk changes:** the portal has no bulk staff action. A preset in Security Settings fills the checkboxes in the browser, and the result is one `replacePermissions` call, covered by the rule. A future bulk action must call the service once per account. The rule then applies to each call.

### Simultaneous changes

Every change, inside its transaction:

1. reads, with `SELECT … FOR UPDATE`, the `security_permissions` rows that grant `settings.security` and the active accounts that hold them;
2. locks the target account row;
3. makes the change;
4. counts the active holders again before committing, and rolls back if the change took the last one away.

On MySQL and MariaDB, two simultaneous changes to these rows wait for each other, and the second one sees the first one's result. If they deadlock, InnoDB aborts one, and Laravel retries it up to 3 times (`DB::transaction(..., 3)`). SQLite ignores `FOR UPDATE` and allows one writer at a time.

**Note:** without an index on `security_permissions.route_name`, InnoDB's locking read locks every scanned row of that small table. Simultaneous permission edits are therefore serialised. That is intended, and harmless at the volume of administrator changes.

## 5. Tests (`tests/Feature/StaffPermissionSafeguardsTest.php`, 15 tests)

- Create, update, activate and deactivate, password reset, delete: rows, fields, actor, target, time, and no secrets.
- Permission add and remove lists; "no change" writes nothing.
- The last holder cannot be deactivated, deleted, have the permission removed, or have it replaced by a preset (three presets tried). A refusal writes one `.refused` row and no `done` row.
- Inactive holders do not count; a sequence of deactivations stops at the last holder.
- Another holder may remove the permission while one remains. Unrelated changes still work when no holder exists.
- Self-lockout: deactivate, delete and remove own Security Settings are refused; other own changes are allowed.
- Atomic replacement: a failure on the second insert keeps the previous set and writes no audit row.
- A referenced account is not deleted; its permissions and account are kept.
- The settings routes still need `settings.staff` / `settings.security` (403, nothing changed, no audit).

## 6. Simultaneous changes: process harness (local, SQLite)

Separate PHP processes, started at the same instant. Each run uses a new disposable SQLite file, migrated from scratch, with synthetic accounts (`manager` with `settings.staff`, `holderN` with `settings.security`). Harness: `…/scratchpad/xmas/qa/k6e3/conc.php` and `run-admins.sh`. It is not part of the repository.

| Run | Mode | What happened | Holders left |
|---|---|---|---|
| a2cross | SQLite default (deferred) | 2 holders remove each other's access: 1 done, 1 refused `last_security_admin` | **1** |
| i5deact | SQLite IMMEDIATE | Manager deactivates 5 holders at once: 4 done, 1 refused | **1** |
| i5strip | IMMEDIATE | Manager removes access from 5 holders at once: 4 done, 1 refused | **1** |
| i5cross | IMMEDIATE | 5 holders each remove the next one's access: 4 done, 1 refused | **1** |
| a5deact, a5strip, a5cross, b5* | Deferred | 1 or 2 done; the rest failed with "database is locked" (nothing applied) | 3 or 4 |

In every run at least one active holder remained, and the audit rows matched the applied changes exactly. In SQLite's default mode the rule holds, but some simultaneous changes fail with a lock error instead of waiting: SQLite cannot upgrade a read to a write while another writer holds the file. MariaDB waits on row locks instead. **The MariaDB behaviour is not verified here** (procedure in `20` §6, the same disposable-database approach).

## 7. Compatibility, database, performance, rollback

- **Compatibility:** the same routes, fields, validation, messages on success, permission names and presets. New refusal messages appear only for the refused cases.
- **Database:** no schema change. One to five extra audit rows per change. Row locks are held only for the length of one administrator change.
- **Performance:** a staff save or permission save runs up to 4 extra small queries (2 locked reads before, 2 after). Measured in `19` §6.
- **Rollback:** revert the two controllers and remove the two service files. Audit rows already written stay; they are plain JSON text.

## 8. Limitations and owner decisions

- **D-RM05-1:** should removing `settings.staff` from the last active holder also be protected? Today only `settings.security` is, because a security holder can grant `settings.staff` back.
- **D-RM05-2:** should the password a staff member changes themselves (Change Password) be audited as `staff.password_changed`? It is out of scope here, and not audited today.
- **D-RM05-3:** an audit viewer page. The rows are written, but no screen lists staff audit rows yet.
- The API (RM-06) does not change staff or permissions, so it is not affected.
