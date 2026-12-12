# Operator procedure: Q-09, Q-10 and Q-12 on production (read-only)

**Who this is for:** the person with administrator access to the production server who runs the checks. A reviewer then records the results in [production-verification.md](production-verification.md#sign-off).

**What it does:**
- copies two read-only PHP scripts into the running application container;
- runs them through the portal's existing Laravel configuration and its `reports_mysql` connection;
- records sanitized results;
- removes every temporary file.

**What it does not do:** it deploys nothing, changes no configuration, restarts nothing and writes nothing to Quinos.

**Status:** this procedure was tested on the development PC only (`GFS_BASE=. php …`). The Docker commands have **not** been run from the development PC, which has no Docker. Treat the first run on the server as the first real test, and stop at the first unexpected result.

## Production facts used

| Item | Value |
|---|---|
| Host | Windows 10, Docker Desktop, Windows PowerShell 5.1 |
| Project directory | `C:\docker-apps\gfs-dashboard-laravel` (mounted at `/var/www/html` in the container) |
| Application container | `gfs_app` (PHP 8.4-fpm, Laravel 12) |
| Application database | `db_gfs_dashboard`, not touched by this procedure |
| Quinos connection | `reports_mysql` → database `db_gundaling` on 192.168.2.78 |
| Quinos version (reported, not yet verified) | MySQL 5.0.21, latin1 |
| Domain | portal.pimsgundaling.com |

## 0. Before you start

**When:** outside 08:30–18:00 WIB. Allow about 30 minutes, plus the Q-09 hand calculation with someone who knows Quinos.

**Scripts and their fingerprints.** The SHA-256 hashes below identify the exact files to run; a test keeps them current. If a hash does not match, stop: you have a different file.

| File | SHA-256 |
|---|---|
| `quinos-readonly-check.php` | `7DB18D25F7AA834C0E258E89235EA7FB4ADCD9BDD23478AF714A133FCE58082D` |
| `q09-hand-costing.php` | `09B76F46B66C224D460F8CA47C80C7EBE62F5C93D32B1EAC302A8B74E5C654EC` |

**Never do any of the following during this procedure:**

| Category | Forbidden |
|---|---|
| Code and branches | `git checkout`, `git pull`, `git switch`, `git reset`, `git clean`, `deploy-update.ps1`, `deploy-rollback.ps1`. The feature branch is **not** deployed. |
| Database | `php artisan migrate` (any form), `db:wipe`, `db:seed`, `tinker`, any `mysql` client session against Quinos, any statement other than what the scripts run |
| Containers | `docker compose up`, `down`, `restart` or `build`, `docker restart`, `docker stop`, any `prune` |
| Configuration and caches | editing `.env`, `config:cache`, `config:clear`, `cache:clear`, `optimize`, `optimize:clear`, `key:generate`, `RECIPE_STUDIO_ENABLED=true` |
| Secrets | `php artisan config:show`, `printenv` or `env` in the container, `type .env` or `Get-Content .env` to the screen, `docker inspect` without `-f`. (Section 8 reads `.env` into memory without printing it.) |
| Access | granting any permission in Security Settings, or creating staff accounts |

All commands address the container by name (`docker exec`, `docker cp`). None of them needs `docker compose` or the project folder as the current directory.

## 1. Transfer only the two scripts (development PC)

The scripts are untracked files on the `feature/recipe-studio` branch. Copy them from the working tree to a transfer folder **outside** the repository, and write their hashes next to them:

```powershell
$Repo = 'F:\aab\app\gfs-dashboard-laravel'
$Out  = Join-Path $env:USERPROFILE 'gfs-verify-transfer'
New-Item -ItemType Directory -Force $Out | Out-Null
Copy-Item "$Repo\docs\recipe-studio\verify\quinos-readonly-check.php", "$Repo\docs\recipe-studio\verify\q09-hand-costing.php" -Destination $Out
Get-FileHash "$Out\*.php" -Algorithm SHA256 |
    ForEach-Object { '{0}  {1}' -f $_.Hash, (Split-Path $_.Path -Leaf) } |
    Set-Content -Encoding ascii "$Out\SHA256SUMS.txt"
Get-Content "$Out\SHA256SUMS.txt"
```

Check that both hashes equal the table in section 0. Then move **only these three files** to the server, using the means you normally use for administrative files (for example an RDP-redirected drive or a USB stick). No `git push`, no branch on the server and no deploy script are involved.

## 2. Receive and verify (server)

Use **one** PowerShell window for sections 2–9. Membership of `docker-users` is enough; administrator rights are not needed.

**Session variables.** Run this block again if the window is closed:

```powershell
$Project  = 'C:\docker-apps\gfs-dashboard-laravel'
$Work     = 'C:\gfs-verify'
$Stamp    = Get-Date -Format 'yyyyMMdd-HHmm'
$Expected = @{ 'quinos-readonly-check.php' = '7DB18D25F7AA834C0E258E89235EA7FB4ADCD9BDD23478AF714A133FCE58082D'; 'q09-hand-costing.php' = '09B76F46B66C224D460F8CA47C80C7EBE62F5C93D32B1EAC302A8B74E5C654EC' }
$Expect   = @('-e', 'RS_EXPECT_DB_HOST=192.168.2.78', '-e', 'RS_EXPECT_APP_HOST=portal.pimsgundaling.com')
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
```

**Off-peak check:**

```powershell
$Wib = [System.TimeZoneInfo]::ConvertTimeBySystemTimeZoneId((Get-Date), 'SE Asia Standard Time')
'Now (WIB): ' + $Wib.ToString('yyyy-MM-dd HH:mm')
if ($Wib.TimeOfDay -ge [TimeSpan]'08:30' -and $Wib.TimeOfDay -lt [TimeSpan]'18:00') { throw 'Inside 08:30-18:00 WIB. Stop and come back off-peak.' }
```

**Working folders** outside the project. `private` holds business data; `sanitized` holds what may be shared:

```powershell
New-Item -ItemType Directory -Force "$Work\scripts", "$Work\private", "$Work\sanitized" | Out-Null
icacls "$Work\private" /inheritance:r /grant:r "$($env:USERDOMAIN)\$($env:USERNAME):(OI)(CI)F" '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-18:(OI)(CI)F'
```

The `icacls` line limits `private` to you, the Administrators group and SYSTEM (SIDs are used, so it works on any Windows language). Now copy the three transferred files into `C:\gfs-verify\scripts\`, then verify them:

```powershell
foreach ($Name in $Expected.Keys) {
    $Hash = (Get-FileHash "$Work\scripts\$Name" -Algorithm SHA256).Hash
    if ($Hash -ne $Expected[$Name]) { throw "Hash mismatch for $Name. Stop: do not run this file." }
    "OK  $Name"
}
```

**Baseline:** record the container's start time and the working tree, to compare in section 9.

```powershell
docker ps --filter 'name=^gfs_app$' --format '{{.Names}} {{.Status}}'
docker inspect -f '{{.State.StartedAt}} restarts={{.RestartCount}}' gfs_app | Out-File -Encoding utf8 "$Work\private\container-before.txt"
Get-Content "$Work\private\container-before.txt"
if (Get-Command git -ErrorAction SilentlyContinue) {
    git -C $Project --no-optional-locks status --porcelain | Out-File -Encoding utf8 "$Work\private\git-before.txt"
    if ($LASTEXITCODE -ne 0) { 'git status failed: record "git: not checked"' } else { 'git baseline saved' }
} else { 'git is not installed: record "git: not checked"' }
```

- The first line must show `gfs_app Up …`. If it does not, **stop**: do not start or restart anything for this check.
- `--no-optional-locks` keeps `git status` from rewriting `.git/index`.

**Copy the scripts into the container.** They go to `/tmp`, which is not the project mount, so nothing is added to `C:\docker-apps\gfs-dashboard-laravel`:

```powershell
docker cp "$Work\scripts\quinos-readonly-check.php" gfs_app:/tmp/rs-check.php
docker cp "$Work\scripts\q09-hand-costing.php" gfs_app:/tmp/rs-q09.php
docker exec -u root gfs_app chmod 0644 /tmp/rs-check.php /tmp/rs-q09.php
$InContainer = (docker exec gfs_app sha256sum /tmp/rs-check.php /tmp/rs-q09.php) -join ' '
$InContainer
if ($InContainer -notmatch $Expected['quinos-readonly-check.php'] -or $InContainer -notmatch $Expected['q09-hand-costing.php']) { throw 'The container copy differs. Stop and go to section 9.' }
```

## 3. Confirm that the existing production configuration is used

Each script loads `/var/www/html/vendor/autoload.php` and `bootstrap/app.php`, the same files PHP-FPM serves. With the configuration cached, it reads `bootstrap/cache/config.php`, exactly as the portal does. It runs as `www-data`, like the existing artisan commands, so any log line it causes is owned by the web user. Confirm the configuration independently:

```powershell
docker exec -u www-data gfs_app php -v
docker exec -u www-data gfs_app php artisan --version
docker exec -u www-data gfs_app php artisan about --only=environment,cache
docker inspect -f '{{range .Mounts}}{{.Source}} -> {{.Destination}}{{println}}{{end}}' gfs_app
```

| Expect | Stop if |
|---|---|
| `PHP 8.4.x` | another major version |
| `Laravel Framework 12.x` | — |
| Environment `production`, Debug Mode `OFF`, URL `https://portal.pimsgundaling.com`, Config `CACHED` | any differs: the scripts would not see what the portal sees |
| Maintenance Mode `OFF` | `ENABLED`: the portal is down for staff. **Do not run `artisan up` as part of this check.** Find out who enabled it and why (an unfinished deployment leaves it on), and report it |
| a mount whose source is the project directory (Docker Desktop may show it as `C:\docker-apps\gfs-dashboard-laravel` or `/run/desktop/mnt/host/c/docker-apps/gfs-dashboard-laravel`) with destination `/var/www/html` | another folder |

The first line of every script run (check **C-00**) repeats this from inside the script. It compares the configured Quinos host with 192.168.2.78 and the APP_URL host with portal.pimsgundaling.com, and prints only `yes` or `no`, never the values. C-00 is PASS only when all of these hold:
- environment `production`;
- configuration cached;
- database `db_gundaling`;
- charset `latin1`;
- emulated prepares `true`;
- strict `false`;
- both hosts match.

## 4. Q-10: schema verification

```powershell
docker exec -u www-data @Expect gfs_app php /tmp/rs-check.php --section=q10 | Out-File -Encoding utf8 "$Work\sanitized\q10-$Stamp.txt"
"exit code: $LASTEXITCODE"
Get-Content "$Work\sanitized\q10-$Stamp.txt"
```

Exit code: `0` means no FAIL, `1` means at least one FAIL, `2` means wrong arguments. The statements it runs are listed in [production-verification.md](production-verification.md#q-10-production-schema-and-sql-compatibility).

| Check | Q-10 needs |
|---|---|
| C-00 | PASS. Anything else: stop and fix nothing; report it |
| C-01 | PASS (`5.0.x`); REVIEW for any other version, which the reviewer must accept in writing |
| C-02 to C-06, C-08 | PASS |
| C-07, C-09 | INFO: values recorded in the record |
| `ERROR` line | Q-10 is FAIL; copy the sanitized message into the record |

**Q-10 is PASS** when C-00, C-02 to C-06 and C-08 are PASS, and C-01 is PASS or a REVIEW accepted by the reviewer.

## 5. Q-12: read-only account verification

```powershell
docker exec -u www-data @Expect gfs_app php /tmp/rs-check.php --section=q12 | Out-File -Encoding utf8 "$Work\sanitized\q12-$Stamp.txt"
"exit code: $LASTEXITCODE"
Get-Content "$Work\sanitized\q12-$Stamp.txt"
```

The script runs only `SELECT CURRENT_USER()` and `SHOW GRANTS FOR CURRENT_USER()`, falling back to `SHOW GRANTS` on old servers. It **never** attempts a write to test a permission.

In the output:
- every account appears as `<account>`;
- password hashes appear as `'<redacted>'`;
- G-01 states only whether the account matches the configured reporting user and whether its host part is a wildcard.

| Check | Q-12 needs |
|---|---|
| G-01 | `matches the configured reporting user: yes` |
| G-02 | PASS (only USAGE, SELECT, SHOW VIEW). REVIEW (`SELECT ON *.*`) needs the reviewer's written acceptance. FAIL: see below |

**If G-02 is FAIL**, record it and stop. Do not try the privilege. The remedy is a separate, approved change, described in [production-verification.md](production-verification.md#q-12-select-only-rights-of-the-production-reporting-account).

## 6. Q-09: choose a suitable production item

```powershell
docker exec -u www-data gfs_app php /tmp/rs-q09.php --candidates | Out-File -Encoding utf8 "$Work\private\q09-candidates-$Stamp.txt"
"exit code: $LASTEXITCODE"
Get-Content "$Work\private\q09-candidates-$Stamp.txt"
```

This output is **private**: it contains item codes and names.

The list shows up to 15 stocked items that have a recipe, with `production` ≠ 1 and a conversion ≠ 1, so the three readings of `production` give different answers. The best candidates come first. Choose the first row that satisfies all of the following:

1. it is marked `SUITABLE`: complete batch cost, every ingredient a bought item (single level), at least one production record;
2. its last production is within about 90 days, so prices have not drifted far;
3. the kitchen produces it regularly and the Quinos operator knows how its production is entered.

If no row is `SUITABLE`, record Q-09 as **REVIEW: no suitable item** and continue with section 8. Do not pick a multi-level item on your own.

```powershell
$ItemId = 0   # replace 0 with the id (first column) of the chosen row
```

## 7. Q-09: produce the hand-costing worksheet

```powershell
docker exec -u www-data gfs_app php /tmp/rs-q09.php $ItemId | Out-File -Encoding utf8 "$Work\private\q09-worksheet-$Stamp.txt"
docker exec -u www-data gfs_app php /tmp/rs-q09.php $ItemId --summary --threshold=10 | Out-File -Encoding utf8 "$Work\sanitized\q09-summary-$Stamp.txt"
"exit code: $LASTEXITCODE"
notepad "$Work\private\q09-worksheet-$Stamp.txt"
Get-Content "$Work\sanitized\q09-summary-$Stamp.txt"
```

**The two outputs:**
- **Worksheet (private):** item, recipe lines, the batch cost B, the three hypotheses and the latest production record.
- **Summary (sanitized):**
  - a one-way item reference;
  - percentage differences;
  - flags;
  - no names, ids, quantities or money.

**The hand calculation**, done with the Quinos operator:

1. Fill in the worksheet table in [production-verification.md](production-verification.md#worksheet-fill-in-by-hand-one-item) **by hand**, on paper or in the private folder, from the private worksheet. Recalculate every line, B and H1; do not copy the script's totals (Q09-6).
   - Units: `production` is inventory units per run; every quantity on the production record is in recipe units. Never compare record quantities with `production` directly.
2. Ask the Quinos operator what the item's **production** field means on the Quinos item screen. Record the answer, without names.
3. **Menu Engineering (Q09-4).** In the portal, export the Item Engineering report to Excel: Cost basis **Average cost**, Items **Items with a recipe**, searched by the item's code, in the same session as the worksheet. On the sheet **Item Engineering**, find the row with that code and compare:
   - "Recipe batch cost" with your hand-calculated B;
   - "Cost / portion" with your hand-calculated H1.

   Detailed steps: [§11.7](#117-item-engineering-excel-export-q09-4).

   Do **not** compare either with `averageCost`: that is the cost of the last production, not today's recipe.
4. Decide Q09-1 to Q09-6 as defined in [production-verification.md](production-verification.md#checks-1). For Q09-3, apply the **Q-19 rule**:
   - the threshold is 10 %, and configurable;
   - a difference **within** it means no investigation is needed; it is **never proof** that the costing semantics are right;
   - a difference **above** it is not an automatic FAIL. Every decomposition part above the threshold needs a cause the Quinos operator confirms.

**Q-09 is PASS** only when all of the following hold:
- Q09-1 and Q09-2 are confirmed by the production data **and** by the Quinos operator;
- Q09-3: the decomposition is recorded, and the difference is within the threshold or every part above it is explained;
- Q09-4: both Menu Engineering values agree with the hand calculation within Rp 1;
- Q09-5 is recorded: same build, and the running program confirmed, yes or no. "No" does not fail Q-09, but the code conclusions are then recorded as unverified for production;
- Q09-6: the independent check agrees with the script, the inputs equal the Quinos screens, and the calculator checks agree ([§11.5–11.6](#115-independent-check-host-files-only)).

## 8. Record sanitized results

**Create the record** from this template. It fills in the script hashes and the run stamp. Then complete it in Notepad:

```powershell
$HashLines = Get-FileHash "$Work\scripts\*.php" -Algorithm SHA256 | ForEach-Object { '- ' + (Split-Path $_.Path -Leaf) + ': ' + $_.Hash }
$Template = @'
# Recipe Studio production verification record {{STAMP}}

Use roles or initials. Never write account names, passwords, IP addresses, item names, codes, ids, quantities or prices.

## Run
- Date and time (WIB):
- Operator (role or initials):
- Quinos operator consulted for Q-09 (role or initials):
- Off-peak (before 08:30 or after 18:00 WIB): yes / no
- Script hashes verified on the host and inside the container: yes / no
{{HASHES}}

## Configuration (section 3)
- PHP 8.4: yes / no. Laravel version:
- artisan about: Environment production yes / no; Debug OFF yes / no; URL host portal.pimsgundaling.com yes / no; Config CACHED yes / no
- Project directory mounted at /var/www/html: yes / no
- C-00:

## Q-10 (status column of q10-{{STAMP}}.txt)
| Check | Status | Note |
|---|---|---|
| C-00 | | |
| C-01 | | server version: |
| C-02 | | |
| C-03 | | |
| C-04 | | |
| C-05 | | |
| C-06 | | |
| C-07 | INFO | |
| C-08 | | FLOAT arrives in PHP as: |
| C-09 | INFO | engine / collation: |
- Q-10 result: PASS / FAIL / REVIEW (reason):

## Q-12 (q12-{{STAMP}}.txt)
| Check | Status | Note |
|---|---|---|
| G-01 | INFO | matches the configured reporting user: yes / no; host part: wildcard / specific |
| G-02 | | |
- Q-12 result: PASS / FAIL / REVIEW (reason):

## Q-09 (q09-summary-{{STAMP}}.txt)
- Item reference:
- Investigation threshold: 10 %
- Closest hypothesis and its difference:
- Q09-1 production is output in the inventory UOM per run; record quantities in recipe units (Quinos operator confirms; yield part not near (c - 1) x 100 points): PASS / FAIL
- Q09-2 averageCost vs product unitCost x conversion (%), and product unitCost recomputed vs stored (%): PASS / FAIL
- Q09-3 averageCost vs H1 (%):
- Q09-3 decomposition, points of H1: yield / quantities / prices / lines added or removed / conversion or record edited / averageCost changed later / total:
- Q09-3 cause of every part above 10 points (Quinos operator confirms), or "within threshold":
- Q09-4 Item Engineering export, "Recipe batch cost" = hand B and "Cost / portion" = hand H1 within Rp 1: PASS / FAIL
- Q09-5 Quinos7.jar same build as inspected, and the running program confirmed: yes / no (if no: class date only)
- Q09-6 hand calculation of B and H1 agrees with the script within Rp 1: PASS / FAIL
- Q09-6 largest line's price and quantity parts by hand agree with the summary within 0.1 points: PASS / FAIL
- Q-09 result: PASS / FAIL / REVIEW (reason):

## Safety
- Container start time and restart count unchanged: yes / no
- Git working tree unchanged: yes / no / not checked
- No .env, Docker, scheduler, Quinos or permission change made: yes / no
- Leak check: PASS / FAIL
- Temporary files removed from the container: yes / no
'@
$Template.Replace('{{STAMP}}', $Stamp).Replace('{{HASHES}}', ($HashLines -join "`r`n")) | Out-File -Encoding utf8 "$Work\sanitized\record-$Stamp.md"
notepad "$Work\sanitized\record-$Stamp.md"
```

**Leak check.** Run it after the record is saved. It reads secret values from `.env` into memory **without printing them**, then searches the `sanitized` folder for them and for known patterns. It prints only file names and line numbers:

```powershell
$SecretNames = 'DB_REPORTS_USERNAME', 'DB_REPORTS_PASSWORD', 'DB_PASSWORD', 'APP_KEY', 'GFS_MYSQL_ROOT_PASSWORD'
$Secrets = Get-Content (Join-Path $Project '.env') | ForEach-Object {
    if ($_ -match '^\s*([A-Z0-9_]+)\s*=\s*(.*)$' -and $SecretNames -contains $Matches[1]) { $Matches[2].Trim().Trim('"').Trim("'") }
} | Where-Object { $_.Length -ge 3 }
$Patterns = '\*[0-9A-Fa-f]{40}', 'IDENTIFIED', "PASSWORD '(?!<redacted>)", '\b\d{1,3}(\.\d{1,3}){3}\b', 'Connection:', '[\x27\x60]@[\x27\x60]'
$Files = Get-ChildItem "$Work\sanitized" -File
$Hits = @($Files | Select-String -Pattern $Patterns)
foreach ($S in $Secrets) { $Hits += @($Files | Select-String -SimpleMatch -Pattern $S) }
Remove-Variable Secrets, S -ErrorAction SilentlyContinue
if ($Hits.Count -gt 0) { $Hits | Select-Object Filename, LineNumber | Format-Table -AutoSize; 'LEAK CHECK: FAIL. Remove those lines, save, and run the check again.' } else { 'LEAK CHECK: PASS' }
```

A hit on an ordinary word is possible, for example when the account name is a common word. Open the file at that line and judge. Write `Leak check: PASS` into the record only when the check passes.

**What to send to the reviewer:** only the files in `C:\gfs-verify\sanitized\`:
- `q10-*.txt`;
- `q12-*.txt`;
- `q09-summary-*.txt`;
- `record-*.md`.

Never send the `private` folder or the paper worksheet.

## 9. Remove temporary files

**Container and safety comparison.** Do this immediately after section 8:

```powershell
docker exec -u root gfs_app rm -f /tmp/rs-check.php /tmp/rs-q09.php
docker exec gfs_app sh -c 'test -e /tmp/rs-check.php || test -e /tmp/rs-q09.php && echo STILL-PRESENT || echo none-left'
docker inspect -f '{{.State.StartedAt}} restarts={{.RestartCount}}' gfs_app | Out-File -Encoding utf8 "$Work\private\container-after.txt"
if ((Get-FileHash "$Work\private\container-before.txt").Hash -eq (Get-FileHash "$Work\private\container-after.txt").Hash) { 'container: not restarted' } else { 'container: START TIME OR RESTART COUNT CHANGED. Report it.' }
if (Test-Path "$Work\private\git-before.txt") {
    git -C $Project --no-optional-locks status --porcelain | Out-File -Encoding utf8 "$Work\private\git-after.txt"
    if ((Get-FileHash "$Work\private\git-before.txt").Hash -eq (Get-FileHash "$Work\private\git-after.txt").Hash) { 'git: working tree unchanged' } else { 'git: WORKING TREE CHANGED. Report it; do not reset anything.' }
}
```

- The second command must print `none-left`.
- Record both comparison results in the record, and run the leak check again if you edit it.

**Server folders.** Remove them only after the reviewer confirms receipt of the sanitized files and the sign-off is recorded. Preview the deletion first with `-WhatIf`:

```powershell
if ($Work -ne 'C:\gfs-verify') { throw 'Unexpected work folder. Stop.' }
Remove-Item "$Work\private", "$Work\scripts" -Recurse -WhatIf
Remove-Item "$Work\private", "$Work\scripts" -Recurse
Remove-Item $Work -Recurse -WhatIf      # the sanitized copies, once the reviewer has them
Remove-Item $Work -Recurse
```

- Destroy the paper worksheet as you would any internal cost document.
- These files are copies made for this check. No business data is deleted: nothing in Quinos, `db_gfs_dashboard` or the project directory is touched.

**Development PC.** Remove the transfer folder:

```powershell
$Out = Join-Path $env:USERPROFILE 'gfs-verify-transfer'
Remove-Item $Out -Recurse -WhatIf
Remove-Item $Out -Recurse
```

## 10. After the run

The reviewer copies the outcome of each question (PASS, FAIL or REVIEW, with date and checker initials) into the sign-off table of [production-verification.md](production-verification.md#sign-off). Phase 1 still requires all of the following:
- Q-09, Q-10 and Q-12 recorded as **PASS**;
- the development tester scope (Q-02) confirmed.

Recipe Studio stays disabled in production throughout (`RECIPE_STUDIO_ENABLED=false`).

## 11. Q-09 follow-up run (only the Q-09 script)

This run completes Q-09 after the full run of 2026-12-11. It repeats nothing from Q-10 or Q-12. It produces:
- **Q09-5:** confirmation of the Quinos program actually in use;
- **Q09-3:** the breakdown of the +29.1 %, per ingredient and per cause;
- **Q09-6:** an independent recalculation, plus checks by hand;
- **Q09-4:** the comparison with the Item Engineering Excel export.

**Time and people:** about 45 minutes, outside 08:30–18:00 WIB, with the Quinos operator for 11.6.

**Read-only throughout.** The script runs SELECT statements only. Every other step reads files, a Quinos screen without saving, or a portal export. Nothing is deployed, configured, restarted or granted. Recipe Studio stays disabled.

**What the corrected script adds** to the earlier output:
- **Summary (sanitized):**
  - ingredient line counts: negative (consumption), zero and positive. A positive line is a hand-entered addition: it adds stock and lowers the product cost, so check it;
  - the product unitCost recomputed with Quinos's own formula, against the stored value: should be ±0.0 %;
  - a line breakdown per recipe position. **Quantity** compares consumed per output with recipe ÷ production. **Price** compares the unit cost used then with today's average. **Gap** is the line's share of the difference, in points of H1;
  - a decomposition of averageCost against H1, in points of H1, whose parts add up exactly to the total:
    - **production yield:** the median consumed-to-recipe ratio over the consumed lines (at least 3, otherwise "not separable"). A value near (conversion − 1) × 100 points would mean the output was entered in inventory units;
    - **ingredient quantities:** consumption that differs from the recipe beyond the yield;
    - **ingredient prices:** unit costs used then against today's average costs;
    - **recipe lines added or removed:** recipe revised since, or an ingredient swapped;
    - **conversion factors changed or record edited:** the stored product unitCost against the recomputed one;
    - **averageCost changed after this production:** a later purchase invoice or edit.
- **Worksheet (private):** a block of `HC` lines with the raw database values, read by the independent check in 11.5.

### 11.1 Q09-5: confirm the Quinos program in use (Quinos machine, read-only)

**Already recorded (IT Support, 2026-12-11).** `C:\Quinos 7 2020\Quinos7.jar` has:
- SHA-256 `4F0691AF3FC9376A0FC801A505DFE9947ADF2D1F2ACC9B59A4C6F989247EFF0B`;
- a size of 14,194,242 bytes.

Both equal the build whose code was read. The folder name says nothing about the version: on the development PC, a folder of the same name holds an older build.

Q09-5 becomes PASS when this file is shown to be the one Quinos actually runs. Do this on every machine where productions or purchase invoices are entered, as the Windows user who runs Quinos, **with Quinos open**:

```powershell
# a) Which jar does the running Quinos use?
Get-CimInstance Win32_Process | Where-Object { $_.Name -match '^javaw?\.exe$' -and $_.CommandLine -match 'Quinos' } | ForEach-Object {
    if ($_.CommandLine -match '(?i)"([^"]*Quinos7\.jar)"|(\S*Quinos7\.jar)') { 'running jar: ' + $Matches[1] + $Matches[2] } else { 'Quinos runs, but its command line names no jar: use b)' }
}
# b) Which shortcuts start Quinos, and from which folder?
$Shell = New-Object -ComObject WScript.Shell
$Places = "$env:PUBLIC\Desktop", [Environment]::GetFolderPath('Desktop'), "$env:ProgramData\Microsoft\Windows\Start Menu", "$env:APPDATA\Microsoft\Windows\Start Menu"
Get-ChildItem $Places -Recurse -Filter *.lnk -ErrorAction SilentlyContinue | ForEach-Object {
    $Lnk = $Shell.CreateShortcut($_.FullName)
    if ("$($Lnk.TargetPath) $($Lnk.Arguments)" -match 'Quinos') { '{0}: {1} {2}  (start in: {3})' -f $_.Name, $Lnk.TargetPath, $Lnk.Arguments, $Lnk.WorkingDirectory }
}
```

How to read the result:
- **A full path in a):** it must be `C:\Quinos 7 2020\Quinos7.jar`.
- **A bare `Quinos7.jar`:** it is relative to the shortcut's "start in" folder from b).
- **A shortcut target that is a `.bat` or `.cmd` file:** show the line that starts Java, then apply the same reading:

  ```powershell
  Get-Content 'C:\path\to\the\file.bat' | Select-String 'Quinos7\.jar|java'
  ```
- **A different jar file:** check its hash and size:

  ```powershell
  $Jar = 'C:\path\to\Quinos7.jar'   # the path found above
  (Get-Item $Jar).Length
  (Get-FileHash $Jar -Algorithm SHA256).Hash
  ```
- **Started by an `.exe` launcher and no jar in a):** report it. A launcher may carry its own copy of the program, so the jar hash alone cannot confirm the build: Q09-5 is then "not confirmed".

Record:
- Q09-5 **PASS:** every machine runs `C:\Quinos 7 2020\Quinos7.jar`, or a file with the same SHA-256.
- Otherwise **"different build"**: the code conclusions stay unverified for production, and Q-09 rests on the production data and the operator.

Never paste the a) or b) output into the sanitized record; write only the result.

### 11.2 Server: session, script and baseline

1. **Development PC:** section 1. Only `q09-hand-costing.php` is needed. Its hash in section 0 has changed since the first run, so transfer the current file.
2. **Server:** in one PowerShell window, run the section 2 blocks for the session variables, the off-peak check and the working folders. Copy `q09-hand-costing.php` into `C:\gfs-verify\scripts\`, then:

```powershell
$Name = 'q09-hand-costing.php'
if ((Get-FileHash "$Work\scripts\$Name" -Algorithm SHA256).Hash -ne $Expected[$Name]) { throw "Hash mismatch for $Name. Stop: do not run this file." }
"OK  $Name"
docker ps --filter 'name=^gfs_app$' --format '{{.Names}} {{.Status}}'
docker inspect -f '{{.State.StartedAt}} restarts={{.RestartCount}}' gfs_app | Out-File -Encoding utf8 "$Work\private\container-before.txt"
if (Get-Command git -ErrorAction SilentlyContinue) {
    git -C $Project --no-optional-locks status --porcelain | Out-File -Encoding utf8 "$Work\private\git-before.txt"
}
docker cp "$Work\scripts\$Name" gfs_app:/tmp/rs-q09.php
docker exec -u root gfs_app chmod 0644 /tmp/rs-q09.php
$InContainer = (docker exec gfs_app sha256sum /tmp/rs-q09.php) -join ' '
if ($InContainer -notmatch $Expected[$Name]) { throw 'The container copy differs. Stop and go to 11.8.' }
'container copy OK'
```

The `docker ps` line must show `gfs_app Up …`. If it does not, **stop**: do not start or restart anything.

### 11.3 Find the item of the earlier run

The reference is a one-way hash of the item id, so compare it against the ids in the private candidates list. No database query is needed. If that list was deleted, run section 6 first.

```powershell
$Ref = 'd935cd8dee'   # "Q09 item reference" of the earlier run
$Sha = [System.Security.Cryptography.SHA256]::Create()
$Ids = Get-Content "$Work\private\q09-candidates-*.txt" | Where-Object { $_ -match '^\d+\s' } | ForEach-Object { ($_ -split '\s+')[0] }
$ItemId = $Ids | Where-Object { (-join ($Sha.ComputeHash([Text.Encoding]::UTF8.GetBytes("rs-q09:$_")) | ForEach-Object { $_.ToString('x2') })).Substring(0, 10) -eq $Ref } | Select-Object -First 1
if (-not $ItemId) { throw 'Reference not found in the candidates list. Run section 6 again, or choose a new item and record a new reference.' }
'item found'
```

### 11.4 Run the script: worksheet and summary

```powershell
$WsFile    = "$Work\private\q09-worksheet-$Stamp.txt"
$SumFile   = "$Work\sanitized\q09-summary-$Stamp.txt"
$HandFile  = "$Work\private\q09-independent-$Stamp.txt"
$IndepFile = "$Work\sanitized\q09-independent-$Stamp.txt"
docker exec -u www-data gfs_app php /tmp/rs-q09.php $ItemId | Out-File -Encoding utf8 $WsFile
"worksheet exit code: $LASTEXITCODE"
docker exec -u www-data gfs_app php /tmp/rs-q09.php $ItemId --summary --threshold=10 | Out-File -Encoding utf8 $SumFile
"summary exit code: $LASTEXITCODE"
Get-Content $SumFile
```

Check before going on:
- both exit codes are 0;
- the summary's first line shows the reference `d935cd8dee`;
- "batch cost complete: yes".

### 11.5 Independent check (host, files only)

This block is a separate implementation of the documented formulas in PowerShell, not the PHP script. It reads only the `HC` lines of the worksheet, with invariant number parsing (unaffected by the Windows language). It:
- recalculates B, H1, the production record and the decomposition;
- compares them with the PHP worksheet (Rp 1) and the summary (0.1 points);
- writes a private detail file and a sanitized result file.

It is independent of the PHP arithmetic, not of the database reads; 11.6 checks those against the Quinos screens.

```powershell
$Inv = [Globalization.CultureInfo]::InvariantCulture
function ConvertFrom-Q09Line([string]$Line) {
    $h = @{}
    foreach ($m in [regex]::Matches($Line, '(\w+)=(\S+)')) {
        $t = $m.Groups[2].Value
        $h[$m.Groups[1].Value] = if ($t -eq 'NULL') { 0.0 } else { [double]::Parse($t, [Globalization.NumberStyles]::Float, [Globalization.CultureInfo]::InvariantCulture) }
    }
    $h
}
function Format-Q09([double]$v, [string]$f) { [string]::Format([Globalization.CultureInfo]::InvariantCulture, $f, $v) }

# 1. Inputs: only the HC lines of the private worksheet
$Item = $null; $Out = $null; $Recipe = @(); $Rec = @()
foreach ($L in (Get-Content $WsFile -Encoding UTF8 | Where-Object { $_ -like 'HC *' })) {
    $v = ConvertFrom-Q09Line $L
    if ($L -like 'HC ITEM *') { $Item = $v } elseif ($L -like 'HC RECIPE *') { $Recipe += $v } elseif ($L -like 'HC OUTPUT *') { $Out = $v } elseif ($L -like 'HC LINE *') { $Rec += $v }
}
if (-not $Item -or $Recipe.Count -eq 0) { throw 'No HC ITEM or HC RECIPE lines: run the worksheet command again.' }
$P = $Item['production']; $c = $Item['conversion']; $A = $Item['average']

# 2. Today's recipe: B = sum(qty / ingredient conversion x ingredient averageCost); H1 = B / production
$B = 0.0
foreach ($r in $Recipe) { $B += $r['qty'] / $r['conversion'] * $r['average'] }
$H1 = $B / $P
$Priv = @("Independent check (PowerShell, from the HC lines only). PRIVATE.",
    ('B = {0}   H1 = B / production = {1}   averageCost = {2}   averageCost vs H1 = {3}%' -f $B.ToString('N4', $Inv), $H1.ToString('N4', $Inv), $A.ToString('N4', $Inv), (Format-Q09 (($A / $H1 - 1) * 100) '{0:+0.0;-0.0;+0.0}')))
$WsText = Get-Content $WsFile -Encoding UTF8
$WsB = [double]::Parse((($WsText | Select-String 'Batch cost B = ([\d,.\-]+)').Matches[0].Groups[1].Value -replace ',', ''), $Inv)
$WsH1 = [double]::Parse((($WsText | Select-String '^\s*H1 = ([\d,.\-]+)').Matches[0].Groups[1].Value -replace ',', ''), $Inv)
$SumText = Get-Content $SumFile -Encoding UTF8
$Ref = ($SumText | Select-String 'Q09 item reference: (\w+)').Matches[0].Groups[1].Value
$San = @("Q09-6 independent check (PowerShell, not the PHP script); item reference $Ref",
    ('Batch cost and H1 agree with the worksheet within Rp 1: ' + $(if ([math]::Abs($B - $WsB) -le 1 -and [math]::Abs($H1 - $WsH1) -le 1) { 'PASS' } else { 'FAIL' })))

# 3. The production record, valued as Quinos ProductionService.save does
if ($Out -and $Out['qty'] -gt 0 -and $Rec.Count -gt 0) {
    $Agg = @{}
    foreach ($l in $Rec) {
        $key = [string][int64]$l['item']
        $ci = if ($l['conversion'] -gt 0) { $l['conversion'] } else { 1.0 }
        if (-not $Agg.ContainsKey($key)) { $Agg[$key] = @{ consumed = 0.0; cost = 0.0 } }
        $Agg[$key].consumed += -$l['qty']
        $Agg[$key].cost += -$l['qty'] * $l['unitCost'] / $ci
    }
    $K = 0.0; foreach ($ag in $Agg.Values) { $K += $ag.cost }
    $Q = $Out['qty']; $U = $Out['unitCost']; $QInv = $Q / $c
    $Priv += ('K = {0}   K / output = {1}   stored unitCost U = {2}   U x conversion = {3}' -f $K.ToString('N4', $Inv), ($K / $Q).ToString('N4', $Inv), $U.ToString('N4', $Inv), ($U * $c).ToString('N4', $Inv))

    # 4. Per recipe position: x = plan per output, y = actual per output, pi = price today, rho = price then
    $Left = @{}; foreach ($k2 in $Agg.Keys) { $Left[$k2] = $true }
    $Matched = @(); $Parts = @{ yield = 0.0; quantity = 0.0; price = 0.0; lines = 0.0 }; $Gaps = @{}
    foreach ($r in $Recipe) {
        $ci = if ($r['conversion'] -gt 0) { $r['conversion'] } else { 1.0 }
        $x = $r['qty'] / $P; $pi = $r['average'] / $ci; $key = [string][int64]$r['item']; $pos = [int]$r['pos']
        if (-not $Left.ContainsKey($key)) { $Parts.lines -= $x * $pi; $Gaps[$pos] = -$x * $pi; continue }
        $Left.Remove($key)
        $y = $Agg[$key].consumed / $QInv; $yRho = $Agg[$key].cost / $QInv
        $rho = if ($Agg[$key].consumed -ne 0) { $Agg[$key].cost / $Agg[$key].consumed } else { $pi }
        $Matched += @{ pos = $pos; x = $x; y = $y; pi = $pi; rho = $rho; yRho = $yRho }
        $Gaps[$pos] = $yRho - $x * $pi
    }
    $Ratios = @($Matched | Where-Object { $_.x -gt 0 -and $_.y -gt 0 -and $_.pi -gt 0 } | ForEach-Object { $_.y / $_.x } | Sort-Object)
    $Separable = $Ratios.Count -ge 3
    $kf = 1.0
    if ($Separable) { $n = $Ratios.Count; $kf = if ($n % 2) { $Ratios[[math]::Floor($n / 2)] } else { ($Ratios[$n / 2 - 1] + $Ratios[$n / 2]) / 2 } }
    $Recomputed = 0.0
    foreach ($m in $Matched) {
        $Parts.yield += ($kf - 1) * $m.x * $m.pi
        $Parts.quantity += ($m.y - $kf * $m.x) * $m.pi
        $Parts.price += $m.yRho - $m.y * $m.pi
        $Recomputed += $m.yRho
    }
    $Extra = 0.0; foreach ($k2 in $Left.Keys) { $Extra += $Agg[$k2].cost / $QInv }
    $Parts.lines += $Extra; $Recomputed += $Extra
    $Parts.conversion = $U * $c - $Recomputed
    $Parts.later = $A - $U * $c
    $Parts.total = $Parts.yield + $Parts.quantity + $Parts.price + $Parts.lines + $Parts.conversion + $Parts.later
    $Pts = @{}; foreach ($k2 in $Parts.Keys) { $Pts[$k2] = $Parts[$k2] / $H1 * 100 }

    $Priv += 'Position: x (plan per output), y (actual per output), pi (price today), rho (price then), gap in points of H1'
    foreach ($m in $Matched) { $Priv += ('  {0}: x={1} y={2} pi={3} rho={4} gap={5}' -f $m.pos, $m.x.ToString('G6', $Inv), $m.y.ToString('G6', $Inv), $m.pi.ToString('G6', $Inv), $m.rho.ToString('G6', $Inv), (Format-Q09 ($Gaps[$m.pos] / $H1 * 100) '{0:+0.0;-0.0;+0.0}')) }

    # 5. The largest line, for the calculator check
    $Big = $Matched | Where-Object { $_.y -gt 0 } | Sort-Object { [math]::Abs($_.x * $_.pi) } -Descending | Select-Object -First 1
    if ($Big) {
        $Priv += ('Largest line, position {0}: x={1} y={2} pi={3} rho={4} k={5} H1={6}' -f $Big.pos, $Big.x.ToString('R', $Inv), $Big.y.ToString('R', $Inv), $Big.pi.ToString('R', $Inv), $Big.rho.ToString('R', $Inv), $kf.ToString('R', $Inv), $H1.ToString('R', $Inv))
        $Priv += ('  price part    = y x (rho - pi) / H1 x 100 = {0} pts' -f (Format-Q09 ($Big.y * ($Big.rho - $Big.pi) / $H1 * 100) '{0:+0.00;-0.00;+0.00}'))
        $Priv += ('  quantity part = (y - k x x) x pi / H1 x 100 = {0} pts' -f (Format-Q09 (($Big.y - $kf * $Big.x) * $Big.pi / $H1 * 100) '{0:+0.00;-0.00;+0.00}'))
    }

    # 6. Compare with the PHP script: worksheet totals (Rp 1) and summary points (0.1)
    $Labels = [ordered]@{ yield = 'production yield'; quantity = 'ingredient quantities'; price = 'ingredient prices'; lines = 'recipe lines added'; conversion = 'conversion factors'; later = 'averageCost changed'; total = 'total:' }
    $Bad = @(); $Checked = 0
    foreach ($k2 in $Labels.Keys) {
        $line = $SumText | Where-Object { $_.TrimStart().StartsWith($Labels[$k2]) } | Select-Object -First 1
        if ($k2 -eq 'yield' -and $line -match 'not separable') { if ($Separable) { $Bad += 'yield' }; $Checked++; continue }
        if ($line -notmatch '([+-]\d+\.\d) pts') { $Bad += "$k2 (not in the summary)"; continue }
        $Checked++
        if ([math]::Abs($Pts[$k2] - [double]::Parse($Matches[1], $Inv)) -gt 0.1) { $Bad += $k2 }
    }
    $GapBad = 0; $GapN = 0
    foreach ($line in ($SumText | Where-Object { $_ -match '^\s+position (\d+): .*gap ([+-]\d+\.\d) pts' })) {
        $null = $line -match '^\s+position (\d+): .*gap ([+-]\d+\.\d) pts'
        $GapN++
        if (-not $Gaps.ContainsKey([int]$Matches[1]) -or [math]::Abs($Gaps[[int]$Matches[1]] / $H1 * 100 - [double]::Parse($Matches[2], $Inv)) -gt 0.1) { $GapBad++ }
    }
    $San += "Decomposition parts agree with the summary within 0.1 pts: " + $(if ($Bad.Count -eq 0) { "PASS ($Checked of 7)" } else { 'FAIL: ' + ($Bad -join ', ') })
    $San += "Line gaps agree with the summary within 0.1 pts: " + $(if ($GapBad -eq 0 -and $GapN -gt 0) { "PASS ($GapN of $GapN)" } else { "FAIL ($GapBad of $GapN differ)" })
    $San += 'Q09-2 product unitCost recomputed vs stored: ' + (Format-Q09 (($U / ($K / $Q) - 1) * 100) '{0:+0.00;-0.00;+0.00}') + '%; averageCost vs unitCost x conversion: ' + (Format-Q09 (($A / ($U * $c) - 1) * 100) '{0:+0.00;-0.00;+0.00}') + '%'
    $San += 'Q09-1 common quantity factor k: ' + $(if ($Separable) { (Format-Q09 (($kf - 1) * 100) '{0:+0.0;-0.0;+0.0}') + '%; ' + $(if ($c -ge 2 -and $kf / $c -gt 0.5 -and $kf / $c -lt 2) { 'NEAR THE CONVERSION: the output may have been entered in inventory units. CHECK' } else { 'not near the conversion (output in recipe units)' }) } else { 'not separable (fewer than 3 consumed lines)' })
    $San += 'Decomposition (points of H1): ' + (($Labels.Keys | ForEach-Object { $_ + ' ' + $(if ($_ -eq 'yield' -and -not $Separable) { 'n/a' } else { Format-Q09 $Pts[$_] '{0:+0.0;-0.0;+0.0}' }) }) -join '; ')
} else {
    $San += 'No usable production record: only B and H1 were checked'
}
$Priv | Out-File -Encoding utf8 $HandFile
$San | Out-File -Encoding utf8 $IndepFile
$Priv; ''; $San
```

Expected in the sanitized result:
- three PASS lines (totals, decomposition parts, line gaps);
- Q09-2 values of about ±0.00 %;
- a factor k "not near the conversion" (Q09-1).

Any FAIL means the two implementations disagree on this item. Stop and send the sanitized files: do not adjust anything.

### 11.6 Checks by hand (with the Quinos operator)

Open `notepad $HandFile` and `notepad $WsFile`. Both are private.

1. **Inputs against Quinos (read-only).** Open the item in Quinos and **close without saving** (Cancel or Esc, never Save). Compare these against its `HC ITEM` line:
   - production;
   - inventory-to-recipe conversion;
   - average cost.

   Open its recipe and compare two ingredient quantities with their `HC RECIPE` lines. Display rounding is acceptable; any other difference is a FAIL.
2. **B and H1 with a calculator,** from the `HC RECIPE` lines. For each line, qty ÷ conversion × average; add them up to get B; then H1 = B ÷ production. Both must agree with the independent check's B and H1 within Rp 1.
3. **Largest line with a calculator.** The detail file's "Largest line" gives x, y, pi, rho, k and H1. Recalculate:
   - price part = y × (rho − pi) ÷ H1 × 100;
   - quantity part = (y − k × x) × pi ÷ H1 × 100.

   Both must agree with the detail file within 0.1 points.
4. **Causes (Q09-3).** For every decomposition part above 10 points, ask the Quinos operator for the cause, and record it without names or amounts. Typical causes:
   - ingredient prices: purchases since the production, under the moving average;
   - ingredient quantities: quantities edited on the production form, or actual usage entered;
   - yield: the output differed from the plan;
   - recipe lines added or removed: the recipe was revised since;
   - averageCost changed later: a purchase invoice or an edit for this item after the production.

### 11.7 Item Engineering Excel export (Q09-4)

Do this in the same session as 11.4, before anyone enters a purchase invoice or a production: either would change an average cost. The block below uses `$B` and `$H1` from 11.5, so keep the same PowerShell window.

1. Portal, **Reports → Item Engineering**:
   - Search: the item's code (from the `W2 ITEM` line);
   - Cost basis: **Average cost**;
   - Items: **Items with a recipe**;
   - apply, then **Export Excel**.
2. The downloaded file is **private**. Move it into `C:\gfs-verify\private\`, or delete it once read.
3. Open the sheet **Item Engineering** and find the row with exactly that code. Click each of these cells and read the full value in the formula bar:
   - **Recipe batch cost:** Menu Engineering's B;
   - **Cost / portion:** recipe ÷ yield, Menu Engineering's H1.

   "Cost source" should read "Recipe". If the item is used by another listed item, the **Sub-recipes** sheet shows the same two values as "Batch cost" and "Cost / yield unit".

Neither value is compared with averageCost. Type the two values below, as digits with `.` as the decimal point and no thousands separator:

```powershell
$MeBatch   = '0'   # "Recipe batch cost"
$MePortion = '0'   # "Cost / portion"
$MeB = [double]::Parse($MeBatch, [Globalization.CultureInfo]::InvariantCulture)
$MeH1 = [double]::Parse($MePortion, [Globalization.CultureInfo]::InvariantCulture)
'difference in batch cost: {0:N2}; in cost per unit: {1:N2} (PRIVATE, do not record)' -f ($MeB - $B), ($MeH1 - $H1)
$Q094 = if ([math]::Abs($MeB - $B) -le 1 -and [math]::Abs($MeH1 - $H1) -le 1) { 'PASS' } else { 'FAIL' }
"Q09-4 Item Engineering export (average basis): Recipe batch cost = B and Cost / portion = H1 within Rp 1: $Q094" | Out-File -Append -Encoding utf8 $IndepFile
Get-Content $IndepFile
```

A FAIL here, with 11.5 passing, means that Menu Engineering values this recipe differently from Quinos. Record it; do not change anything.

### 11.8 Record, leak check and clean-up

**Record.** Create it, then complete it in Notepad:

```powershell
$Template = @'
# Recipe Studio Q-09 follow-up record {{STAMP}}

Use roles or initials. Never write account names, item names, codes, ids, quantities, prices or file paths.

## Run
- Date and time (WIB):
- Operator (role or initials):
- Quinos operator consulted (role or initials):
- Off-peak: yes / no
- q09-hand-costing.php hash verified on the host and inside the container: yes / no

## Q-09 (q09-summary-{{STAMP}}.txt and q09-independent-{{STAMP}}.txt)
- Item reference:
- Q09-5 hash and size equal the inspected build: yes (2026-12-11). Running program confirmed on every production and purchasing machine: yes / no. Q09-5: PASS / different build
- Q09-1 production is output in the inventory UOM per run; record quantities in recipe units; k not near the conversion: PASS / FAIL
- Q09-2 product unitCost recomputed vs stored (%), averageCost vs unitCost x conversion (%): PASS / FAIL
- Q09-3 averageCost vs H1 (%):
- Q09-3 decomposition, points of H1: yield / quantities / prices / lines added or removed / conversion or record edited / averageCost changed later / total:
- Q09-3 cause of every part above 10 points (Quinos operator confirms), or "within threshold":
- Q09-4 Item Engineering export within Rp 1 of the independent B and H1: PASS / FAIL
- Q09-6 independent check, three comparisons: PASS / FAIL
- Q09-6 inputs equal the Quinos screens; B and H1 by calculator within Rp 1; largest line within 0.1 points: PASS / FAIL
- Q-09 result: PASS / FAIL / REVIEW (reason):

## Safety
- Container start time and restart count unchanged: yes / no
- Git working tree unchanged: yes / no / not checked
- Nothing saved in Quinos; no .env, Docker, scheduler or permission change: yes / no
- Leak check: PASS / FAIL
- Temporary file removed from the container: yes / no
'@
$Template.Replace('{{STAMP}}', $Stamp) | Out-File -Encoding utf8 "$Work\sanitized\record-q09-$Stamp.md"
notepad "$Work\sanitized\record-q09-$Stamp.md"
```

**Then:**
1. Run the **leak check** block of section 8 unchanged.
2. Run the **container and safety comparison** block of section 9 unchanged. It also removes `/tmp/rs-q09.php` and must print `none-left`.
3. Send the reviewer only:
   - `q09-summary-<stamp>.txt`;
   - `q09-independent-<stamp>.txt`;
   - `record-q09-<stamp>.md`.
4. Delete the downloaded Excel file if it is not in `C:\gfs-verify\private\`.
5. Remove the server folders as in section 9, once the reviewer confirms receipt.
