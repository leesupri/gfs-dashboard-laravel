# GFS Portal: Quinos connection settings per environment

The Quinos POS database (`reports_mysql`, read-only) runs different MySQL versions in development and production. Four `.env` values describe the connection, so the same `config/database.php` works for both. The defaults work with any server that knows utf8mb4 (MySQL 5.5.3 or later, MariaDB 5.5 or later). No database, table or schema is changed by any of them.

## 1. Settings

| `.env` variable | Default (development: MySQL 5.7.44 or a MariaDB copy, utf8mb4) | Production Quinos (MySQL 5.0.21, latin1) | Effect |
|---|---|---|---|
| `DB_REPORTS_CHARSET` | `utf8mb4` | `latin1` | Connection character set, sent as `SET NAMES` after connecting. Empty or unset: `utf8mb4`. |
| `DB_REPORTS_COLLATION` | `utf8mb4_unicode_ci` | `latin1_swedish_ci` | Sent with `SET NAMES … COLLATE`. Empty or unset: `utf8mb4_unicode_ci` with utf8mb4; with another charset there is no `COLLATE`, so the server uses that charset's default (`latin1_swedish_ci` for latin1). |
| `DB_REPORTS_STRICT` | `true` | `false` | `true`: Laravel's strict `sql_mode`. `false`: `sql_mode='NO_ENGINE_SUBSTITUTION'`. `null`: the session keeps the server's own `sql_mode`. |
| `DB_REPORTS_EMULATE_PREPARES` | `false` | `true` | `true`: PDO inserts the bound values on the client and sends plain SQL, so the server never prepares statements. `false`: server-side prepared statements (Laravel's default). |

* Only `reports_mysql` reads these four variables. The app database (`mysql`, `DB_*`) keeps its own settings.
* The optional `MYSQL_ATTR_SSL_CA` still works as before; it is added next to the prepare setting.
* With the development defaults, MySQL 5.0 refuses the connection (`QueryException 42000 (MySQL 1115)`: unknown character set; `utf8mb4` exists only from MySQL 5.5.3). The failure is visible immediately, and `reports:cache-preflight` then says which values to set.
* `config/database.php` is the only place that reads them. `config:cache` stores the resolved values, so changing them requires a rebuild of the cache (section 2).

The production values in this table are the expected ones. Section 4, step 3 confirms them against what production runs today before anything changes.

## 2. Changing a value on the server

A person edits `.env`, then applies it with the usual safety steps (scheduler stopped, maintenance mode, caches rebuilt as `www-data`, PHP-FPM restarted, checks):

```powershell
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -ConfigOnly           # dry run
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly
```

Never run `config:cache` or `config:clear` by hand: OPcache keeps the old files until PHP-FPM restarts (see [opcache-deployment.md](opcache-deployment.md), section 3).

## 3. Checking what is in use

```powershell
docker compose exec -T gfs_app php artisan reports:cache-preflight
docker compose exec -T gfs_scheduler php artisan reports:cache-preflight
```

On production, the **Quinos version** line should read:

```
Server reports 5.0.21-…; connected with charset latin1, collation latin1_swedish_ci, strict sql_mode off, emulated prepares on.
```

Both containers read the same cached configuration. The preflight runs light queries only (`SELECT 1`, `SELECT VERSION()`, `SHOW PROCESSLIST`, `SHOW VARIABLES`).

## 4. Synchronizing the production working tree (one time)

Before this change, `config/database.php` hard-coded utf8mb4 and strict mode for `reports_mysql`. Production therefore has to keep its compatibility values somewhere else: most likely as an uncommitted edit of `config/database.php` in the server's working tree. The deploy scripts refuse to run while a tracked file has uncommitted changes, and they never reset or clean.

These steps move the values into `.env` first, then set the old edit aside where it can be recovered, then deploy. Run them in the project folder on the server, **outside 08:30–18:00**, in one sitting. Nothing here touches Quinos, the app database or its volume.

**Step 1: look (read-only).**

```powershell
git fetch --quiet
git status --short --branch     # "## main...origin/main [behind N]" and the changed files
git stash list                  # note any earlier entries, so this procedure's entry is clear later
```

* Only ` M config/database.php` and `[behind N]`: continue.
* Other tracked files listed as changed: **stop**. This procedure covers `config/database.php` only. Review the other changes first, because the deploy would refuse them and a stash would take them out of the running code.
* `[ahead N]` or `[ahead N, behind M]`: the change was committed on the server. **Stop.** `deploy-update.ps1` refuses a diverged branch, and fixing that needs a separate, reviewed plan (do not use `git reset --hard`).
* Clean (no `M` line): the values are not in the working tree. Step 2 still shows what production uses; then continue at step 4.

**Step 2: record what production runs now (read-only, no secrets printed).** The running app and the scheduler use the cached configuration. This prints only the four settings from it:

```powershell
@'
<?php
$f = 'bootstrap/cache/config.php';
if (!is_file($f)) { exit("No config cache: the app reads config/database.php and .env directly.\n"); }
$c = (require $f)['database']['connections']['reports_mysql'];
foreach (['charset', 'collation', 'strict'] as $k) { echo $k, ' = ', var_export($c[$k] ?? null, true), PHP_EOL; }
echo 'emulate_prepares = ', var_export($c['options'][PDO::ATTR_EMULATE_PREPARES] ?? 'not set (Laravel default: false)', true), PHP_EOL;
'@ | docker compose exec -T gfs_app php
```

Write the four values down.

**Step 3: save the local edit outside the repository, and compare.**

```powershell
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$keep  = "$env:USERPROFILE\gfs-protected\working-tree-$stamp"   # outside the repository; not shared
New-Item -ItemType Directory -Force $keep | Out-Null
git diff --output="$keep\local-changes.patch"
Copy-Item config\database.php "$keep\database.php.production"
git diff -- config/database.php
```

`git diff --output` writes a patch that `git apply` can read later. PowerShell's `>` would not: it writes UTF-16.

Read the diff and map each changed line of the **`reports_mysql`** block to `.env`:

| Line in the production edit | `.env` line |
|---|---|
| `'charset' => 'latin1'` | `DB_REPORTS_CHARSET=latin1` |
| `'collation' => 'latin1_swedish_ci'` | `DB_REPORTS_COLLATION=latin1_swedish_ci` |
| `'collation'` removed or `null` | `DB_REPORTS_COLLATION=` (empty: server default) |
| `'strict' => false` | `DB_REPORTS_STRICT=false` |
| `'strict'` removed or `null` | `DB_REPORTS_STRICT=null` |
| `PDO::ATTR_EMULATE_PREPARES => true` in `'options'` | `DB_REPORTS_EMULATE_PREPARES=true` |
| no prepare setting | `DB_REPORTS_EMULATE_PREPARES=false` |

The `.env` values must give the same four values as step 2. When step 2 found a config cache, its values win, because they are what runs today.

**Stop** and keep the edit in place if the diff changes anything else, for example:
- `'modes'`, `'timezone'`, `'isolation_level'` or other options in `reports_mysql`;
- a hard-coded host, user or password;
- another connection, such as `mysql`.

Those have no `.env` variable yet and would be lost. A hard-coded password also belongs in `.env`, not in a tracked file.

**Step 4: add the values to the production `.env`** (a person edits it; keep the existing protected backup of `.env`). For the expected values:

```
DB_REPORTS_CHARSET=latin1
DB_REPORTS_COLLATION=latin1_swedish_ci
DB_REPORTS_STRICT=false
DB_REPORTS_EMULATE_PREPARES=true
```

Check each name appears exactly once (prints names and values only, no secrets):

```powershell
Select-String -Path .env -Pattern '^DB_REPORTS_(CHARSET|COLLATION|STRICT|EMULATE_PREPARES)='
```

This is harmless before the update. The current `config/database.php` ignores these names, and the running app uses its cached configuration.

**Step 5: set the edit aside (recoverable), then deploy straight away.**

```powershell
git stash push -m "production Quinos compatibility edit $stamp" -- config/database.php
git status --short --untracked-files=no      # must print nothing
powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1 -Fetch
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1          # dry run: "Working tree clean", N commit(s) to fast-forward
powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply
```

Between the stash and the deploy, the file on disk briefly holds the old committed values (`utf8mb4`). While `bootstrap\cache\config.php` exists (step 2 printed values), the site and the scheduler keep using the cached values, so nothing changes for them. Without a config cache, Quinos reports may fail until the deploy finishes, so run these lines without a pause.

`deploy-update.ps1 -Apply` fast-forwards the code. It then rebuilds the configuration cache from the new `config/database.php` and the `.env` values, and restarts PHP-FPM in maintenance mode.

**Step 6: verify.**
- Run the step 2 snippet again: the four values must be the same as before.
- Run the preflight (section 3) in both containers: **Quinos connection** PASS, and **Quinos version** lists the same four values.
- Open a report with accented or special item names and compare it with how it looked before.

**Step 7: keep the backup.**
- Keep the stash entry and the `$keep` folder at least until the next deployment.
- Do **not** run `git stash pop` or `git stash apply` on the new code. That would bring the hard-coded values back and make the working tree dirty again.
- Later, remove the entry with `git stash list`, then `git stash drop stash@{N}` for the entry named "production Quinos compatibility edit".

**If something fails.**
- **Step 5 stops before the code update** (checks, backup, scheduler, maintenance): the script reopens the site itself. The stash is intact. To return exactly to the old state, run `git stash pop`; HEAD has not moved.
- **It stops after the code update:** follow the message the script prints. The `.env` values are already right for the new code; usually the fix is to correct the cause and run the script again.
- **The preflight shows wrong values:** correct `.env`, then run `deploy-update.ps1 -Apply -ConfigOnly`.

## 5. Rollback

`scripts\deploy-rollback.ps1` protects the Quinos connection. Right after it has resolved the target commit, before the backup, the scheduler stop, maintenance mode or any checkout, it:

1. reads the target commit's `config/database.php` (`git show <target>:config/database.php`);
2. evaluates it, in a throw-away `gfs_app` container (`docker compose run --rm --no-deps -T --user www-data gfs_app php scripts/lib/quinos-compat.php`), with the current `.env`, exactly as Laravel would;
3. compares the settings it gives `reports_mysql` with what the current code gives with the same `.env`, and with the running configuration cache (`bootstrap/cache/config.php`) when there is one. The settings compared are charset, collation, strict mode, prepare emulation, and any `modes`, `timezone` or `isolation_level`.

The decision comes from evaluating the files, not from commit dates, tags or version numbers. The dry run performs the same check.

| Result | What happens |
|---|---|
| **compatible**: the target gives the same settings | `[PASS] Quinos connection settings`. The rollback continues as before. Standard environments (utf8mb4 defaults) are unaffected, because older commits hard-code those same values. |
| **incompatible**: the target gives other settings, for example utf8mb4 while production needs latin1 for MySQL 5.0 | `[FAIL]` with the current and target values side by side, then `STOPPED: Rollback blocked by the Quinos connection check.` |
| **cannot be established** | Also blocked. Causes: the check could not run (Docker down, no image), the target has no or an unreadable `config/database.php`, `.env` is missing, or the running cache and `.env` disagree (`.env` edited without `-ConfigOnly`). |

When blocked, **nothing has changed**: no backup was taken, the scheduler and the site keep running. The script prints the safe ways forward:

1. **Pick a newer target** whose `config/database.php` reads the `DB_REPORTS_*` values. The commit that introduced them is shown by `git log --oneline -S DB_REPORTS_CHARSET -- config/database.php`. Every target is checked again in the dry run.
2. **Fix forward:** `git revert <faulty commit>`, then `scripts\deploy-update.ps1 -Apply`.
3. **Only a Quinos setting is wrong:** correct `DB_REPORTS_*` in `.env`, then `scripts\deploy-update.ps1 -Apply -ConfigOnly`. If the running cache and `.env` disagree, first make `.env` give the values that work today (the "Running" line), run `-ConfigOnly`, then retry the rollback.

There is no switch to skip the check. Do not edit `config/database.php` on the server to get past it: the deploy scripts refuse a dirty working tree, and the next deployment would lose the edit. The saved patch and the stash entry (section 4, steps 3 and 5) still record the old hand edit.

## 6. Verified and not verified

**Verified on the development PC** (tests, no database reached):
- Both value sets resolve as in the table, including empty values and `null`.
- `MYSQL_ATTR_SSL_CA` is kept, and the app database connection is not affected.
- Laravel's MySQL connector sends `SET NAMES 'latin1' COLLATE 'latin1_swedish_ci', SESSION sql_mode='NO_ENGINE_SUBSTITUTION'` with emulated prepares for production. For development it sends `SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci'` and the strict `sql_mode`.
- A real `php artisan config:cache`, in a disposable copy of the app with its own `.env`, stores each set. After that, the cache wins over `.env` and the process environment.
- A refused charset is reported as `QueryException 42000 (MySQL 1115)` with the hint.
- The rollback guard (`tests/Feature/QuinosRollbackGuardTest.php`):
  - With production values, the real pre-change `config/database.php` (commit `7893ca6`) is refused and the current one accepted.
  - With the development defaults, both are accepted.
  - A target that only adds an `sql_mode` override is refused.
  - Unreadable targets, a missing `.env`, and a running cache that disagrees with `.env` all block.
  - The PowerShell guard blocks in dry-run and apply mode alike and prints the recovery steps; nothing reaches the backup step.
  - `deploy-rollback.ps1` calls it before the backup, the scheduler stop and maintenance mode.
  - No host, user or password is ever printed.
- The whole `deploy-rollback.ps1` against a simulated Docker CLI and a real Laravel app in maintenance mode:
  - production values with an older target: blocked in the dry run and with `-Apply`, with only read-only Docker calls;
  - a compatible target: rollback finished and verified;
  - development values with an older target: the dry run continues as before.

**Not verified:**
- A connection to a real MySQL 5.0.21 or 5.7.44 server with these values.
- Report results on production with emulated prepares.
- The production working tree's actual edit (section 4 checks it on the server).
- The steps in section 4 themselves, which need the server.
- The guard inside the real `gfs_app` image on the server (PHP 8.4, `www-data` reading `.env` through the bind mount, `docker compose run` on Windows).
