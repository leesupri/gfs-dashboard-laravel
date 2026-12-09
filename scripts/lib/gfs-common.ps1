# Shared helpers for the GFS deployment and monitoring scripts (Windows PowerShell 5.1+).
# Dot-source it:  . (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
#
# Every external command goes through Invoke-GfsNative, which refuses the destructive commands
# this project must never run automatically (volume deletion, hard resets, database wipes,
# global cache clears). Output is captured, never echoed with secrets: callers decide what to show.

Set-StrictMode -Version 2.0

$script:GfsForbidden = @(
    'down\s+(.*\s)?-v\b', 'down\s+(.*\s)?--volumes\b', 'volume\s+(rm|prune)\b', 'system\s+prune\b',
    'image\s+prune\s+(.*\s)?-a\b', 'reset\s+--hard\b', 'clean\s+(.*\s)?-[a-z]*[fdx]', 'migrate:fresh\b',
    'migrate:reset\b', 'migrate:rollback\b', 'db:wipe\b', 'cache:clear\b', 'optimize:clear\b',
    'schedule:clear-cache\b', 'key:generate\b', 'zabbix'
)

function ConvertTo-GfsArgument([string]$Value) {
    # Windows command-line quoting (CommandLineToArgvW rules).
    if ($Value -eq '') { return '""' }
    if ($Value -notmatch '[\s"]') { return $Value }
    $out = '"'; $slashes = 0
    foreach ($ch in $Value.ToCharArray()) {
        if ($ch -eq '\') { $slashes++; continue }
        if ($ch -eq '"') { $out += ('\' * ($slashes * 2 + 1)) + '"'; $slashes = 0; continue }
        $out += ('\' * $slashes) + $ch; $slashes = 0
    }
    return $out + ('\' * ($slashes * 2)) + '"'
}

function Test-GfsForbidden([string]$CommandLine) {
    # Single exception: removing the DISPOSABLE integration project (its own containers and the
    # gfs_it_gfs_mysql_data volume). It must name project gfs_it AND the integration override.
    if ($CommandLine -match '^docker compose -p gfs_it -f docker-compose\.yml -f docker-compose\.integration\.yml down -v --remove-orphans$') {
        return $false
    }
    foreach ($pattern in $script:GfsForbidden) {
        if ($CommandLine -match $pattern) { return $true }
    }
    return $false
}

# Runs a program and returns @{ Code; Out; Err; TimedOut }. Never throws for a non-zero exit.
function Invoke-GfsNative {
    param(
        [Parameter(Mandatory = $true)][string]$File,
        [string[]]$Arguments = @(),
        [int]$TimeoutSeconds = 600,
        [string]$WorkingDirectory = (Get-Location).Path
    )
    $argLine = ($Arguments | ForEach-Object { ConvertTo-GfsArgument $_ }) -join ' '
    if (Test-GfsForbidden "$File $argLine") {
        throw "Refused: '$File $argLine' is on the list of commands these scripts never run."
    }

    $psi = New-Object System.Diagnostics.ProcessStartInfo
    $psi.FileName = $File
    $psi.Arguments = $argLine
    $psi.WorkingDirectory = $WorkingDirectory
    $psi.UseShellExecute = $false
    $psi.RedirectStandardOutput = $true
    $psi.RedirectStandardError = $true
    $psi.CreateNoWindow = $true
    $psi.StandardOutputEncoding = [System.Text.Encoding]::UTF8
    $psi.StandardErrorEncoding = [System.Text.Encoding]::UTF8

    $p = New-Object System.Diagnostics.Process
    $p.StartInfo = $psi
    try {
        [void]$p.Start()
    } catch {
        return @{ Code = 127; Out = ''; Err = "Could not start ${File}: $($_.Exception.Message)"; TimedOut = $false }
    }
    $outTask = $p.StandardOutput.ReadToEndAsync()
    $errTask = $p.StandardError.ReadToEndAsync()
    $timedOut = -not $p.WaitForExit($TimeoutSeconds * 1000)
    if ($timedOut) {
        try { $p.Kill() } catch { }
        [void]$p.WaitForExit(5000)
    }
    return @{
        Code     = $(if ($timedOut) { 124 } else { $p.ExitCode })
        Out      = $outTask.Result
        Err      = $errTask.Result
        TimedOut = $timedOut
    }
}

# Checks collected by the preflight/verification steps.
$script:GfsChecks = New-Object System.Collections.ArrayList

function Add-GfsCheck {
    param(
        [string]$Name,
        [ValidateSet('PASS', 'WARN', 'FAIL', 'NOT VERIFIED', 'INFO')][string]$Status,
        [string]$Detail
    )
    [void]$script:GfsChecks.Add([pscustomobject]@{ Check = $Name; Result = $Status; Detail = $Detail })
    $color = switch ($Status) { 'PASS' { 'Green' } 'WARN' { 'Yellow' } 'FAIL' { 'Red' } default { 'Gray' } }
    Write-Host ('{0,-13} {1,-34} {2}' -f "[$Status]", $Name, $Detail) -ForegroundColor $color
}

function Get-GfsFailCount {
    return @($script:GfsChecks | Where-Object { $_.Result -eq 'FAIL' }).Count
}

function Test-GfsDocker {
    if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
        Add-GfsCheck 'Docker CLI' 'FAIL' 'docker.exe not found. Start Docker Desktop or install it; nothing was changed.'
        return $false
    }
    $v = Invoke-GfsNative -File 'docker' -Arguments @('version', '--format', '{{.Server.Version}}') -TimeoutSeconds 30
    if ($v.Code -ne 0) {
        Add-GfsCheck 'Docker engine' 'FAIL' 'Docker Desktop is not running or not reachable (docker version failed).'
        return $false
    }
    Add-GfsCheck 'Docker engine' 'PASS' ("Server " + $v.Out.Trim())
    $c = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'version', '--short') -TimeoutSeconds 30
    if ($c.Code -ne 0) {
        Add-GfsCheck 'Docker Compose' 'FAIL' 'docker compose (v2) is not available.'
        return $false
    }
    Add-GfsCheck 'Docker Compose' 'PASS' ("v" + $c.Out.Trim())
    return $true
}

# Runs `php artisan reports:cache-preflight --json` in a service and records the result.
function Test-GfsContainerPreflight([string]$Root, [string]$Service) {
    $r = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', $Service, 'php', 'artisan', 'reports:cache-preflight', '--json') -WorkingDirectory $Root -TimeoutSeconds 120
    $line = ($r.Out -split "`n" | Where-Object { $_.Trim().StartsWith('{') } | Select-Object -Last 1)
    if (-not $line) {
        Add-GfsCheck "Preflight in $Service" 'FAIL' "No result (exit $($r.Code)). Is the container running and is the new code deployed?"
        return $null
    }
    try { $j = $line | ConvertFrom-Json } catch {
        Add-GfsCheck "Preflight in $Service" 'FAIL' 'Output was not valid JSON.'
        return $null
    }
    $s = $j.summary
    $status = $(if ($s.fail -gt 0) { 'FAIL' } elseif ($s.warn -gt 0) { 'WARN' } else { 'PASS' })
    Add-GfsCheck "Preflight in $Service" $status ("{0} pass, {1} warn, {2} fail, {3} not verified" -f $s.pass, $s.warn, $s.fail, $s.not_verified)
    foreach ($c in $j.checks) {
        if ($c.status -eq 'FAIL' -or $c.status -eq 'WARN') {
            Write-Host ("              - {0} [{1}]: {2}" -f $c.check, $c.status, $c.detail) -ForegroundColor DarkYellow
        }
    }
    return $j
}

function Test-GfsHttp([string]$Url, [int]$Attempts = 6) {
    for ($i = 1; $i -le $Attempts; $i++) {
        try {
            $resp = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 10
            if ($resp.StatusCode -eq 200) { return $true }
        } catch { }
        Start-Sleep -Seconds 5
    }
    return $false
}

# =============================================================================================
# Deployment steps shared by deploy-update.ps1 and deploy-rollback.ps1 (Phase 2.3).
# They use $Root and $Apply from the calling script. In dry-run mode (-not $Apply) every
# changing step is only printed.
# =============================================================================================

# Set by a script once it has changed files on disk, so a later stop says how to get back.
$script:GfsRecoveryHint = ''
# Deployment state, so a stop can say (and, where safe, restore) what is paused.
$script:GfsMaintenanceOn = $false        # artisan down is active
$script:GfsBypassSecret = ''             # maintenance bypass for the deployment's own checks
$script:GfsSchedulerStopped = $false     # gfs_scheduler was stopped by this run
$script:GfsSchedulerWasRunning = $false
$script:GfsFilesChanged = $false         # code, caches, assets, schema or containers changed

function Stop-GfsDeploy([string]$Why) {
    Write-Host ''
    Write-Host "STOPPED: $Why" -ForegroundColor Red
    Write-Host 'Nothing after this point was done.' -ForegroundColor Red
    if (-not $script:GfsFilesChanged) {
        # Nothing on disk changed yet: put the service back exactly as it was.
        if ($script:GfsMaintenanceOn) {
            $u = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', '--user', 'www-data', 'gfs_app', 'php', 'artisan', 'up') -WorkingDirectory $Root -TimeoutSeconds 120
            if ($u.Code -eq 0) { Write-Host 'Maintenance mode is off again (no file had been changed).' -ForegroundColor Yellow }
            else { Write-Host 'Could not leave maintenance mode. Run: docker compose exec -T --user www-data gfs_app php artisan up' -ForegroundColor Yellow }
        }
        if ($script:GfsSchedulerStopped -and $script:GfsSchedulerWasRunning) {
            $st = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'start', 'gfs_scheduler') -WorkingDirectory $Root -TimeoutSeconds 120
            if ($st.Code -eq 0) { Write-Host 'gfs_scheduler is running again (no file had been changed).' -ForegroundColor Yellow }
            else { Write-Host 'Could not start gfs_scheduler. Run: docker compose start gfs_scheduler' -ForegroundColor Yellow }
        }
    } else {
        if ($script:GfsMaintenanceOn) {
            Write-Host 'The site stays in MAINTENANCE MODE (HTTP 503) on purpose: files changed on disk and the running PHP-FPM may not match them.' -ForegroundColor Yellow
            Write-Host '  Fix the cause and rerun, or roll back (both end maintenance). Only if the running version is known to be consistent: docker compose exec -T --user www-data gfs_app php artisan up' -ForegroundColor Yellow
        }
        if ($script:GfsSchedulerStopped) {
            Write-Host 'gfs_scheduler stays STOPPED (no scheduled task runs on half-updated code). The rerun or rollback starts it; by hand: docker compose up -d --no-deps --force-recreate gfs_scheduler' -ForegroundColor Yellow
        }
    }
    if ($script:GfsRecoveryHint) { Write-Host $script:GfsRecoveryHint -ForegroundColor Yellow }
    exit 1
}

function Invoke-GfsRead([string[]]$Arguments, [int]$TimeoutSeconds = 120) {
    return Invoke-GfsNative -File $Arguments[0] -Arguments $Arguments[1..($Arguments.Count - 1)] -WorkingDirectory $Root -TimeoutSeconds $TimeoutSeconds
}

# Runs a changing command (stops the deployment if it fails), or prints it in dry-run mode.
# The maintenance bypass secret never reaches the console or a saved deploy log
# ('artisan down --secret' prints the bypass URL).
function Hide-GfsBypassSecret([string]$Text) {
    if ($script:GfsBypassSecret) { return $Text.Replace($script:GfsBypassSecret, '<deploy-bypass-secret>') }
    return $Text
}

function Invoke-GfsStep([string]$Title, [string]$File, [string[]]$Arguments, [int]$TimeoutSeconds = 1800) {
    $shown = Hide-GfsBypassSecret ("$File " + (($Arguments | ForEach-Object { ConvertTo-GfsArgument $_ }) -join ' '))
    if (-not $Apply) {
        Write-Host "[dry-run] would run: $shown" -ForegroundColor DarkCyan
        return @{ Code = 0; Out = ''; Err = '' }
    }
    Write-Host "> $Title" -ForegroundColor Cyan
    $r = Invoke-GfsNative -File $File -Arguments $Arguments -WorkingDirectory $Root -TimeoutSeconds $TimeoutSeconds
    if ($r.Out) { Write-Host (Hide-GfsBypassSecret $r.Out.TrimEnd()) }
    if ($r.Code -ne 0) {
        if ($r.Err) { Write-Host (Hide-GfsBypassSecret $r.Err.TrimEnd()) -ForegroundColor DarkYellow }
        Stop-GfsDeploy "$Title failed (exit $($r.Code))."
    }
    return $r
}

function Assert-GfsBasics {
    if (-not (Test-GfsDocker)) { Stop-GfsDeploy 'Docker is not available.' }
    if (-not (Test-Path (Join-Path $Root '.env'))) { Stop-GfsDeploy '.env is missing. Restore it from the protected backup; it is never recreated by these scripts.' }
    $cfg = Invoke-GfsRead @('docker', 'compose', 'config', '--quiet') 60
    if ($cfg.Code -ne 0) { Stop-GfsDeploy 'docker compose config reported an error (details hidden: they may contain resolved credentials).' }
    Add-GfsCheck 'Compose file valid' 'PASS' 'validated without printing values'
    $dirty = @((Invoke-GfsRead @('git', 'status', '--porcelain', '--untracked-files=no')).Out -split "`n" | Where-Object { $_.Trim() })
    if ($dirty.Count -gt 0) { Stop-GfsDeploy "$($dirty.Count) tracked file(s) have uncommitted changes. Commit or stash them yourself (these scripts never reset or clean)." }
    Add-GfsCheck 'Working tree' 'PASS' 'clean'
}

# Rollback guard for the Quinos connection (reports_mysql). Production Quinos is MySQL 5.0 with
# latin1 and needs the DB_REPORTS_* compatibility values from .env; commits from before those
# values existed hard-code utf8mb4, which MySQL 5.0 refuses. scripts/lib/quinos-compat.php runs in
# a throw-away gfs_app container (read-only, also in dry-run mode): it evaluates the TARGET
# commit's config/database.php with the current .env and compares the resulting settings with the
# current code's and with the running config cache. The decision comes from evaluating the files,
# not from commit dates or version numbers. Anything other than a clear "compatible" stops here,
# before the backup, the scheduler stop or maintenance mode, so nothing has changed yet.
function Assert-GfsQuinosRollbackCompatible([string]$Target) {
    $name = 'Quinos connection settings'
    $res = $null
    $problem = ''
    $show = Invoke-GfsRead @('git', 'show', "${Target}:config/database.php")
    if ($show.Code -ne 0 -or -not ([string]$show.Out).Trim()) {
        $problem = 'The target commit has no readable config/database.php.'
    } else {
        $b64 = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes([string]$show.Out))
        $r = Invoke-GfsRead @('docker', 'compose', 'run', '--rm', '--no-deps', '-T', '--user', 'www-data', 'gfs_app', 'php', 'scripts/lib/quinos-compat.php', "--target-b64=$b64") 300
        $line = @(([string]$r.Out) -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_.StartsWith('{') }) | Select-Object -Last 1
        try { if ($line) { $res = $line | ConvertFrom-Json } } catch { $res = $null }
        if ($null -eq $res -or -not ($res.PSObject.Properties.Name -contains 'verdict')) {
            $res = $null
            $problem = "The check could not run in a throw-away gfs_app container (exit $($r.Code)). Is Docker running and the gfs_app image built?"
        } elseif ($res.verdict -eq 'unknown') {
            $problem = [string]$res.reason
        }
    }

    if ($null -ne $res -and $res.verdict -eq 'compatible') {
        $kind = $(if ($res.legacy) { 'legacy compatibility (MySQL 5.0) kept' } else { 'standard settings' })
        Add-GfsCheck $name 'PASS' "Target gives reports_mysql the same settings as now ($kind): $($res.current)."
        return
    }

    Write-Host ''
    if ($problem) {
        Add-GfsCheck $name 'FAIL' 'Compatibility of the target with the current Quinos connection could not be established.'
        Write-Host "  Reason: $problem" -ForegroundColor Red
    } else {
        Add-GfsCheck $name 'FAIL' 'The target commit would connect to Quinos with different settings than now.'
        if ($res.legacy) {
            Write-Host '  Production Quinos needs legacy compatibility (MySQL 5.0, latin1). The target commit does not' -ForegroundColor Red
            Write-Host '  give these settings: after the rollback, reports would fail (MySQL 5.0 refuses utf8mb4).' -ForegroundColor Red
        }
    }
    if ($null -ne $res) {
        if ($res.current) { Write-Host "  Now (current code + .env): $($res.current)" }
        if ($res.running) { Write-Host "  Running (config cache):    $($res.running)" }
        if ($res.target)  { Write-Host "  Target commit + .env:      $($res.target)" }
        foreach ($d in @($res.differences)) { if ($d) { Write-Host "    - $d" -ForegroundColor Yellow } }
    }
    Write-Host ''
    Write-Host 'Nothing was changed: no backup was taken, the scheduler and the site keep running as they are.' -ForegroundColor Yellow
    Write-Host 'Safe ways forward:' -ForegroundColor Yellow
    Write-Host '  1. Pick a newer rollback target whose config/database.php reads the DB_REPORTS_* values from .env.'
    Write-Host '     The commit that introduced them:  git log --oneline -S DB_REPORTS_CHARSET -- config/database.php'
    Write-Host '     Run the dry run again: every target is checked the same way.'
    Write-Host '  2. Fix forward instead: git revert <faulty commit>, then scripts\deploy-update.ps1 -Apply'
    Write-Host '  3. Only a Quinos setting is wrong: correct DB_REPORTS_* in .env, then scripts\deploy-update.ps1 -Apply -ConfigOnly'
    if ($problem -and $null -ne $res -and $res.running -and $res.current -and $res.running -ne $res.current) {
        Write-Host '  First align .env with the values that work today (the running ones above), then run'
        Write-Host '  scripts\deploy-update.ps1 -Apply -ConfigOnly, then retry.'
    }
    Write-Host '  Do not edit config/database.php on the server to get past this check. Details: docs/quinos-connection.md, section 5.'
    Stop-GfsDeploy 'Rollback blocked by the Quinos connection check.'
}

# Backup of the APP database inside gfs_mysql, copied to backups\ and validated:
# non-trivial size, "Dump completed" trailer, and one CREATE TABLE per table in the live DB.
# Credentials are read inside the container from its own environment and never printed.
function Invoke-GfsBackup([string]$Stamp, [string]$Note) {
    $backupDir = Join-Path $Root 'backups'
    $file = "db_gfs_dashboard-$Stamp.sql"
    if ($Apply -and -not (Test-Path $backupDir)) { New-Item -ItemType Directory -Path $backupDir | Out-Null }
    if ($Apply) { Set-Content -Path (Join-Path $backupDir "deploy-$Stamp.txt") -Value ($Note + "`r`nbackup=$file") -Encoding ASCII }
    $dump = 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysqldump -u"$MYSQL_USER" --single-transaction --quick --no-tablespaces --routines --triggers "$MYSQL_DATABASE" > /tmp/gfs-backup.sql'
    Invoke-GfsStep 'Back up the app database inside gfs_mysql' 'docker' @('compose', 'exec', '-T', 'gfs_mysql', 'sh', '-c', $dump) 1800 | Out-Null
    Invoke-GfsStep 'Copy the backup to backups\' 'docker' @('compose', 'cp', 'gfs_mysql:/tmp/gfs-backup.sql', "backups/$file") 600 | Out-Null
    Invoke-GfsStep 'Remove the temporary copy in the container' 'docker' @('compose', 'exec', '-T', 'gfs_mysql', 'rm', '-f', '/tmp/gfs-backup.sql') 60 | Out-Null
    if (-not $Apply) { return $file }

    $path = Join-Path $backupDir $file
    if (-not (Test-Path $path) -or (Get-Item $path).Length -lt 1024) { Stop-GfsDeploy "Backup $file is missing or too small; nothing was changed." }
    $tail = [string](Get-Content -Path $path -Tail 1)
    if ($tail -notmatch 'Dump completed') { Stop-GfsDeploy "Backup $file has no 'Dump completed' trailer; nothing was changed." }
    $creates = (Select-String -Path $path -Pattern '^CREATE TABLE ' -SimpleMatch:$false).Count
    $countSql = 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ''BASE TABLE''" "$MYSQL_DATABASE"'
    $live = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_mysql', 'sh', '-c', $countSql) 60
    $liveCount = -1; [void][int]::TryParse(($live.Out.Trim() -split "`n" | Select-Object -Last 1), [ref]$liveCount)
    if ($liveCount -lt 1 -or $creates -ne $liveCount) { Stop-GfsDeploy "Backup $file holds $creates tables but the database has $liveCount; nothing was changed." }
    Add-GfsCheck 'App DB backup' 'PASS' ("backups\$file, {0:N1} MB, {1} tables (matches the live DB)" -f ((Get-Item $path).Length / 1MB), $creates)
    return $file
}

function Invoke-GfsAssets {
    if (-not (Get-Command npm -ErrorAction SilentlyContinue)) { Stop-GfsDeploy 'npm is not installed on this host; use -SkipAssets only if public/build is already current.' }
    $npm = Get-Command npm.cmd -ErrorAction SilentlyContinue
    $npmFile = $(if ($npm) { $npm.Source } else { 'npm' })
    if ($Apply) { $script:GfsFilesChanged = $true }
    Invoke-GfsStep 'npm ci' $npmFile @('ci', '--no-audit', '--no-fund') 1800 | Out-Null
    Invoke-GfsStep 'npm run build' $npmFile @('run', 'build') 1800 | Out-Null
}

function Invoke-GfsImageBuild {
    Invoke-GfsStep 'Build the PHP image for gfs_app and gfs_scheduler' 'docker' @('compose', 'build', 'gfs_app', 'gfs_scheduler') 3600 | Out-Null
    Invoke-GfsStep 'Test the PHP-FPM configuration of the new image' 'docker' @('compose', 'run', '--rm', '--no-deps', '-T', 'gfs_app', 'php-fpm', '-t') 300 | Out-Null
}

# ---------------------------------------------------------------- scheduler
# Waits until gfs_scheduler runs no task, then STOPS the container, so no new task can start while
# files change: a task that loaded half-old, half-new code, or was killed by a recreate, could fail
# or leave its overlap lock behind (up to 24 h). scheduler.sh starts schedule:run at the start of
# a minute, so the stop is only issued between second 3 and 45 (container clock). The scheduler is
# started again (new image, new code) by Start-GfsScheduler at the end. Locks are never cleared.
function Stop-GfsScheduler([int]$Seconds) {
    if (-not $Apply) { Write-Host '[dry-run] would wait until gfs_scheduler runs no task (second 3-45 of a minute), then: docker compose stop -t 60 gfs_scheduler' -ForegroundColor DarkCyan; return }
    $ps = Invoke-GfsRead @('docker', 'compose', 'ps', '--status', 'running', '--services') 60
    if ($ps.Code -ne 0) { Stop-GfsDeploy 'docker compose ps failed.' }
    if (-not (@($ps.Out -split "`n" | ForEach-Object { $_.Trim() }) -contains 'gfs_scheduler')) {
        Add-GfsCheck 'Scheduler' 'INFO' 'gfs_scheduler was not running; it is started at the end of the update.'
        $script:GfsSchedulerStopped = $true
        return
    }
    $probe = 'n=0; for p in /proc/[0-9]*; do [ "$p" = "/proc/$$" ] && continue; c=$(tr "\000" " " < $p/cmdline 2>/dev/null); case "$c" in *artisan*schedule:run*|*artisan*schedule:work*|*artisan*reports:*|*artisan*cost:*|*artisan*menu-cost:*) n=$((n+1));; esac; done; echo "$n $(date +%S)"'
    $deadline = (Get-Date).AddSeconds($Seconds)
    do {
        $r = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_scheduler', 'sh', '-c', $probe) 30
        $parts = @((([string]$r.Out).Trim() -split "`n" | Select-Object -Last 1) -split '\s+')
        $n = -1; $sec = -1
        if ($r.Code -ne 0 -or $parts.Count -lt 2 -or -not [int]::TryParse($parts[0], [ref]$n) -or -not [int]::TryParse($parts[1], [ref]$sec)) {
            Stop-GfsDeploy "Could not inspect gfs_scheduler (exit $($r.Code))."
        }
        if ($n -eq 0 -and $sec -ge 3 -and $sec -le 45) {
            Invoke-GfsStep 'Stop gfs_scheduler: idle, and no new task may start during the update' 'docker' @('compose', 'stop', '-t', '60', 'gfs_scheduler') 180 | Out-Null
            $script:GfsSchedulerStopped = $true
            $script:GfsSchedulerWasRunning = $true
            Add-GfsCheck 'Scheduler' 'PASS' 'no task was running; stopped until the end of the update'
            return
        }
        if ($n -gt 0) { Write-Host "Scheduler busy ($n task process(es)); waiting..." -ForegroundColor DarkGray; Start-Sleep -Seconds 10 }
        else { Start-Sleep -Seconds 4 }
    } while ((Get-Date) -lt $deadline)
    Stop-GfsDeploy "Scheduler still running a task after $Seconds s. Try again later."
}

function Start-GfsScheduler {
    Invoke-GfsStep 'Start gfs_scheduler (new image and code)' 'docker' @('compose', 'up', '-d', '--no-deps', '--force-recreate', 'gfs_scheduler') 600 | Out-Null
    $script:GfsSchedulerStopped = $false
}

# ---------------------------------------------------------------- maintenance mode
# While files change, visitors get a 503 page that was rendered BEFORE the change (--render): the
# old PHP-FPM keeps compiled copies of old files (validate_timestamps=0) and would otherwise load
# a mix of old and new files. Laravel does not boot for them. The random bypass secret lets the
# deployment check the new code through nginx before the site opens (Test-GfsLogin).
# Run as www-data, the PHP-FPM user. Data, sessions, caches and locks are untouched.
function Enter-GfsMaintenance {
    $bytes = New-Object byte[] 24
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    $script:GfsBypassSecret = 'gfs-deploy-' + (($bytes | ForEach-Object { $_.ToString('x2') }) -join '')
    Invoke-GfsStep 'Maintenance mode on (prerendered 503 page; visitors run no application code)' 'docker' @('compose', 'run', '--rm', '--no-deps', '-T', '--user', 'www-data', 'gfs_app', 'php', 'artisan', 'down', '--render=errors::503', '--retry=60', "--secret=$($script:GfsBypassSecret)") 300 | Out-Null
    if ($Apply) { $script:GfsMaintenanceOn = $true }
}

function Exit-GfsMaintenance {
    Invoke-GfsStep 'Maintenance mode off' 'docker' @('compose', 'exec', '-T', '--user', 'www-data', 'gfs_app', 'php', 'artisan', 'up') 120 | Out-Null
    $script:GfsMaintenanceOn = $false
}

# ---------------------------------------------------------------- image and OPcache checks
# Image name compose uses for gfs_app (the one a recreate starts), or ''.
function Get-GfsComposeAppImage {
    $r = Invoke-GfsRead @('docker', 'compose', 'config', '--images') 60
    if ($r.Code -ne 0) { return '' }
    $img = @($r.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ -match '(^|[-_/])gfs_app(:[\w.-]+)?$' }) | Select-Object -First 1
    return $(if ($img) { [string]$img } else { '' })
}

# The image must contain docker/php/opcache.ini byte for byte, no other ini file may set
# opcache.validate_timestamps, and with PHP_OPCACHE_VALIDATE_TIMESTAMPS unset PHP must report
# validate_timestamps=0, memory 256 MB, OPcache on. Runs a throw-away container (--rm, no
# network, no volumes): independent of any runtime override. Returns $true on PASS.
function Test-GfsImageOpcache([string]$Image) {
    $name = 'OPcache ini in the image'
    if (-not $Image) { Add-GfsCheck $name 'NOT VERIFIED' 'No image to inspect.'; return $false }
    $probe = 'f=/usr/local/etc/php/conf.d/opcache.ini; [ -f "$f" ] && echo "SHA $(sha256sum "$f" | cut -d" " -f1)"; ' +
        'for x in /usr/local/etc/php/php.ini /usr/local/etc/php/conf.d/*.ini; do [ -f "$x" ] && grep -qiE "^[[:space:]]*opcache\.validate_timestamps[[:space:]]*=" "$x" && echo "SETS $x"; done; ' +
        'env -u PHP_OPCACHE_VALIDATE_TIMESTAMPS php -r ''echo "VALUES ", ini_get("opcache.validate_timestamps") ? 1 : 0, " ", (int) ini_get("opcache.memory_consumption"), " ", ini_get("opcache.enable") ? 1 : 0, PHP_EOL;''; echo DONE'
    $r = Invoke-GfsNative -File 'docker' -Arguments @('run', '--rm', '--network', 'none', '--entrypoint', 'sh', $Image, '-c', $probe) -WorkingDirectory $Root -TimeoutSeconds 120
    if ($r.Out -notmatch 'DONE') { Add-GfsCheck $name 'NOT VERIFIED' "Could not run a throw-away container of the image (exit $($r.Code))."; return $false }
    $lines = @($r.Out -split "`n" | ForEach-Object { $_.Trim() })
    $sha = @($lines | Where-Object { $_ -like 'SHA *' } | ForEach-Object { $_.Substring(4) }) | Select-Object -First 1
    $sets = @($lines | Where-Object { $_ -like 'SETS *' } | ForEach-Object { $_.Substring(5) })
    $values = @($lines | Where-Object { $_ -like 'VALUES *' } | ForEach-Object { $_.Substring(7) }) | Select-Object -First 1
    $want = (Get-FileHash -Algorithm SHA256 -Path (Join-Path $Root 'docker\php\opcache.ini')).Hash.ToLowerInvariant()
    $problems = @()
    if (-not $sha) { $problems += 'opcache.ini is missing' } elseif ($sha -ne $want) { $problems += 'opcache.ini differs from docker/php/opcache.ini (image built from older files)' }
    $extra = @($sets | Where-Object { $_ -ne '/usr/local/etc/php/conf.d/opcache.ini' })
    if ($extra.Count -gt 0) { $problems += ('also set by ' + ($extra -join ', ')) }
    if ($values -ne '0 256 1') { $problems += "PHP reports validate_timestamps/memory/enable = '$values', expected '0 256 1'" }
    if ($problems.Count -gt 0) { Add-GfsCheck $name 'FAIL' (($problems -join '; ') + '.'); return $false }
    Add-GfsCheck $name 'PASS' 'Matches docker/php/opcache.ini; only it sets validate_timestamps; default 0, 256 MB, enabled.'
    return $true
}

# Runtime overrides outside the image: an ini file mounted into the PHP containers, or
# PHP_OPCACHE_VALIDATE_TIMESTAMPS set in .env. The resolved compose file contains credentials:
# it is searched in memory and never printed.
function Test-GfsComposeOpcache {
    $name = 'OPcache overrides (compose/.env)'
    $r = Invoke-GfsRead @('docker', 'compose', 'config') 60
    if ($r.Code -ne 0) { Add-GfsCheck $name 'NOT VERIFIED' 'docker compose config failed (details hidden).'; return }
    $mounts = @([regex]::Matches($r.Out, '(?m)^\s*target:\s*(/usr/local/etc/php\S*)') | ForEach-Object { $_.Groups[1].Value } | Sort-Object -Unique)
    $vals = @([regex]::Matches($r.Out, '(?m)^\s*PHP_OPCACHE_VALIDATE_TIMESTAMPS:\s*"?([^"\s]*)"?') | ForEach-Object { $_.Groups[1].Value } | Sort-Object -Unique)
    if ($mounts.Count -gt 0) { Add-GfsCheck $name 'FAIL' ('PHP configuration mounted over the image: ' + ($mounts -join ', ') + '. Remove the mount (for example a benchmark override).'); return }
    if (@($vals | Where-Object { $_ -match '^(1|true|on|yes)$' }).Count -gt 0) { Add-GfsCheck $name 'WARN' 'PHP_OPCACHE_VALIDATE_TIMESTAMPS is on in .env (development setting): production should leave it unset or 0.'; return }
    if ($vals.Count -eq 0) { Add-GfsCheck $name 'WARN' 'docker-compose.yml does not pass PHP_OPCACHE_VALIDATE_TIMESTAMPS (older compose file?).'; return }
    Add-GfsCheck $name 'PASS' 'No PHP ini mounted into the containers; PHP_OPCACHE_VALIDATE_TIMESTAMPS is 0 or unset.'
}

# Asks the RUNNING PHP-FPM of gfs_app (docker/php/fpm-probe.php through FastCGI, not the CLI):
# OPcache as the workers see it, the ini files they loaded, file access as their user and,
# with -WarmUp, compiles the first-needed code into their OPcache. Returns $false when a
# blocking check failed (PHP-FPM unreachable or not restarted, files it cannot use).
function Test-GfsFpm([switch]$WarmUp, [long]$StartedAfter = 0, [switch]$Deploying) {
    $cmd = @('compose', 'exec', '-T', 'gfs_app', 'php', 'docker/php/fpm-probe.php')
    if ($WarmUp) { $cmd += @('--warm', '--seconds=120') }
    if ($StartedAfter -gt 0) { $cmd += "--started-after=$StartedAfter" }
    if ($Deploying -and -not $Apply) { Write-Host ("[dry-run] would run: docker " + ($cmd -join ' ')) -ForegroundColor DarkCyan; return $true }
    $r = Invoke-GfsNative -File 'docker' -Arguments $cmd -WorkingDirectory $Root -TimeoutSeconds 400
    $line = ($r.Out -split "`n" | Where-Object { $_.Trim().StartsWith('{') } | Select-Object -Last 1)
    if (-not $line) { Add-GfsCheck 'PHP-FPM probe' 'FAIL' "No result (exit $($r.Code)). Is gfs_app running with docker/php/fpm-probe.php?"; return $false }
    try { $j = $line | ConvertFrom-Json } catch { Add-GfsCheck 'PHP-FPM probe' 'FAIL' 'Output was not valid JSON.'; return $false }
    $ok = $true
    foreach ($c in $j.checks) {
        Add-GfsCheck $c.check $c.status $c.detail
        if ($c.blocking) { $ok = $false }
    }
    if ($Deploying -and $StartedAfter -le 0 -and $Apply) { Add-GfsCheck 'PHP-FPM restarted after the switch' 'NOT VERIFIED' 'The cache step reported no container time.' }
    return $ok
}

# ---------------------------------------------------------------- caches, restart, nginx
# Laravel's config, route and compiled-view caches are files in the bind-mounted project
# (bootstrap/cache, storage/framework/views): ONE set, shared by gfs_app and gfs_scheduler.
# Written ONCE, as www-data (the PHP-FPM user, so the files belong to the runtime user), by a
# throw-away container of the gfs_app image, while the scheduler is stopped and the site is in
# maintenance mode, and BEFORE PHP-FPM is recreated: with validate_timestamps=0 a running
# PHP-FPM keeps the copies it compiled, so it must start after the files are written.
# -Remove deletes them instead. Never cache:clear / optimize:clear (refused anyway).
# Returns the container clock (epoch) after writing, for the restart check; 0 in a dry run.
function Invoke-GfsLaravelCaches([switch]$Remove) {
    if ($Remove) {
        $title = 'Remove the Laravel config, route and view caches (shared by gfs_app and gfs_scheduler)'
        $artisanCmd = 'php artisan config:clear && php artisan route:clear && php artisan view:clear'
    } else {
        $title = 'Build the Laravel config, route and view caches as www-data (shared by gfs_app and gfs_scheduler)'
        $artisanCmd = 'php artisan config:cache && php artisan route:cache && php artisan view:cache'
    }
    if ($Apply) { $script:GfsFilesChanged = $true }
    $r = Invoke-GfsStep $title 'docker' @('compose', 'run', '--rm', '--no-deps', '-T', '--user', 'www-data', 'gfs_app', 'sh', '-c', "$artisanCmd && date +%s") 900
    $epoch = [long]0
    [void][long]::TryParse(([string](([string]$r.Out).Trim() -split "`n" | Select-Object -Last 1)).Trim(), [ref]$epoch)
    return $epoch
}

# Recreating gfs_app restarts PHP-FPM (graceful stop), which empties OPcache: the only way
# changed PHP files take effect with validate_timestamps=0.
function Invoke-GfsRecreate([string[]]$Services) {
    if ($Apply) { $script:GfsFilesChanged = $true }
    Invoke-GfsStep ('Recreate ' + ($Services -join ', ') + ' (volumes kept)') 'docker' (@('compose', 'up', '-d', '--no-deps', '--force-recreate') + $Services) 600 | Out-Null
}

# nginx resolves "gfs_app" (fastcgi_pass gfs_app:9000) only when it starts or reloads; a
# recreated gfs_app can get a new address on gfs_network. Test the configuration, then reload
# (graceful: open connections finish).
function Update-GfsNginx {
    Invoke-GfsStep 'Test the nginx configuration' 'docker' @('compose', 'exec', '-T', 'gfs_nginx', 'nginx', '-t') 120 | Out-Null
    Invoke-GfsStep 'Reload nginx so it resolves the recreated gfs_app' 'docker' @('compose', 'exec', '-T', 'gfs_nginx', 'nginx', '-s', 'reload') 120 | Out-Null
    if ($Apply) { Start-Sleep -Seconds 2 }
}

# Login health check through nginx (the LAN listener): /up 200, /login 200 with the login form,
# and a session cookie (the session store accepted a write). With a bypass secret it works while
# maintenance mode is on. Never submits credentials. Retries for about 30 s.
function Test-GfsLogin([string]$BaseUrl, [string]$Label, [string]$BypassSecret = '', [int]$Attempts = 6) {
    $base = $BaseUrl.TrimEnd('/')
    if (-not $Apply) { Write-Host "[dry-run] would check $base/up and $base/login ($Label)" -ForegroundColor DarkCyan; return $true }
    $why = 'no attempt'
    for ($i = 1; $i -le $Attempts; $i++) {
        try {
            $s = New-Object Microsoft.PowerShell.Commands.WebRequestSession
            if ($BypassSecret) { $null = Invoke-WebRequest -Uri "$base/$BypassSecret" -WebSession $s -UseBasicParsing -TimeoutSec 30 }
            $up = Invoke-WebRequest -Uri "$base/up" -WebSession $s -UseBasicParsing -TimeoutSec 30
            $sw = [System.Diagnostics.Stopwatch]::StartNew()
            $login = Invoke-WebRequest -Uri "$base/login" -WebSession $s -UseBasicParsing -TimeoutSec 30
            $ms = $sw.ElapsedMilliseconds
            $cookies = @($s.Cookies.GetCookies([Uri]"$base/login") | ForEach-Object { $_.Name })
            if ($up.StatusCode -ne 200) { $why = "/up answered $($up.StatusCode)" }
            elseif ($login.StatusCode -ne 200) { $why = "/login answered $($login.StatusCode)" }
            elseif ($login.Content -notmatch 'name="_token"' -or $login.Content -notmatch 'type="password"') { $why = '/login shows no login form' }
            elseif (@($cookies | Where-Object { $_ -ne 'XSRF-TOKEN' -and $_ -ne 'laravel_maintenance' }).Count -eq 0) { $why = '/login set no session cookie (session store not writable?)' }
            else {
                Add-GfsCheck "Login page ($Label)" 'PASS' "/up 200; /login 200 with form and session cookie in $ms ms"
                return $true
            }
        } catch {
            $code = 0
            try { $code = [int]$_.Exception.Response.StatusCode } catch { }
            $why = $(if ($code) { "HTTP $code" } else { $_.Exception.Message })
        }
        Start-Sleep -Seconds 5
    }
    Add-GfsCheck "Login page ($Label)" 'FAIL' "$base/login: $why"
    return $false
}

# The switch to the code on disk, after the scheduler was stopped and maintenance mode is on:
# caches -> recreate (PHP-FPM restart) -> nginx reload -> PHP-FPM probe + OPcache warm-up ->
# login check through the bypass -> open -> login check -> scheduler back. Any blocking
# failure stops with the site still in maintenance mode.
function Invoke-GfsActivate([string[]]$Services, [string]$AppUrl, [switch]$RemoveCaches) {
    $base = [regex]::Replace($AppUrl, '^(https?://[^/]+).*$', '$1')
    $written = Invoke-GfsLaravelCaches -Remove:$RemoveCaches
    Invoke-GfsRecreate $Services
    Update-GfsNginx
    if (-not (Test-GfsFpm -WarmUp -StartedAfter $written -Deploying)) {
        Stop-GfsDeploy 'The new PHP-FPM failed a blocking check (see above). The site was not opened.'
    }
    if (-not (Test-GfsLogin $base 'new code, before opening' $script:GfsBypassSecret)) {
        Stop-GfsDeploy 'The login page did not work with the new code (checked through the maintenance bypass). The site was not opened.'
    }
    Exit-GfsMaintenance
    $null = Test-GfsLogin $base 'open to visitors'
    Start-GfsScheduler
}

# Post-deployment verification; returns the number of FAILed checks.
function Test-GfsDeployed([string]$AppUrl) {
    Write-Host ''
    if (Test-GfsHttp $AppUrl 12) { Add-GfsCheck 'App health URL' 'PASS' "$AppUrl answered 200" }
    else { Add-GfsCheck 'App health URL' 'FAIL' "$AppUrl did not answer 200 within a minute" }
    $ps = Invoke-GfsRead @('docker', 'compose', 'ps', '--status', 'running', '--services') 60
    $running = @($ps.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    foreach ($svc in @('gfs_app', 'gfs_nginx', 'gfs_mysql', 'gfs_scheduler')) {
        if ($running -contains $svc) { Add-GfsCheck "Service $svc" 'PASS' 'running' } else { Add-GfsCheck "Service $svc" 'FAIL' 'not running' }
    }
    $list = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'list', '--raw') 120
    if ($list.Out -notmatch 'reports:cache-preflight') {
        Add-GfsCheck 'Preflight in containers' 'NOT VERIFIED' 'This code version has no reports:cache-preflight command.'
    } else {
        $app = Test-GfsContainerPreflight $Root 'gfs_app'
        $null = Test-GfsContainerPreflight $Root 'gfs_scheduler'
        if ($app) {
            $hb = $app.checks | Where-Object { $_.check -eq 'Scheduler heartbeat' }
            if ($hb) { Write-Host "Scheduler heartbeat: [$($hb.status)] $($hb.detail)" }
        }
    }
    Write-Host 'The scheduler heartbeat refreshes after the next scheduled task (within 5 minutes):'
    Write-Host '  docker compose exec -T gfs_app php artisan reports:cache-status --json'
    return (Get-GfsFailCount)
}

# =============================================================================================
# Security checks used by deploy-preflight.ps1 (Phase 2.3). They read only; the image check starts
# a throw-away container (--rm, no network, no volumes) of the image gfs_app runs.
# =============================================================================================

# Paths that must never be served. A redirect to /login, 403 and 404 are fine; 200 is not, and the
# body must not contain anything that looks like the file. Redirects are NOT followed.
function Test-GfsSensitivePaths([string]$BaseUrl) {
    $paths = @('/.env', '/.env.backup', '/.git/config', '/.git/HEAD', '/composer.json', '/composer.lock', '/docker-compose.yml',
        '/storage/logs/laravel.log', '/config/database.php', '/backups/', '/docker/secrets/', '/fpm-status', '/index.php/../.env')
    $markers = 'APP_KEY=|DB_PASSWORD|\[core\]|"require"|''connections''|ref: refs/|MYSQL_|pool:|accepted conn'
    $bad = @(); $answered = 0
    foreach ($p in $paths) {
        try {
            $req = [System.Net.HttpWebRequest]::Create($BaseUrl.TrimEnd('/') + $p)
            $req.AllowAutoRedirect = $false; $req.Timeout = 10000; $req.Method = 'GET'
            try { $resp = $req.GetResponse() } catch [System.Net.WebException] { $resp = $_.Exception.Response }
            if (-not $resp) { continue }
            $answered++
            $code = [int]$resp.StatusCode
            $reader = New-Object System.IO.StreamReader($resp.GetResponseStream())
            $body = $reader.ReadToEnd(); $reader.Close(); $resp.Close()
            if ($code -eq 200 -or $body -match $markers) { $bad += "$p ($code)" }
        } catch { }
    }
    if ($answered -eq 0) { Add-GfsCheck 'Sensitive paths (HTTP)' 'NOT VERIFIED' "$BaseUrl did not answer."; return }
    if ($bad.Count -gt 0) { Add-GfsCheck 'Sensitive paths (HTTP)' 'FAIL' ('Exposed: ' + ($bad -join ', ') + ' (contents not shown).') }
    else { Add-GfsCheck 'Sensitive paths (HTTP)' 'PASS' "$answered of $($paths.Count) probed paths answered; none served (redirect/403/404)." }
}

# Returns the image id gfs_app is running, or '' (prints nothing secret).
function Get-GfsAppImage([string]$Root) {
    $cid = (Invoke-GfsNative -File 'docker' -Arguments @('compose', 'ps', '-q', 'gfs_app') -WorkingDirectory $Root -TimeoutSeconds 30).Out.Trim()
    if (-not $cid) { return '' }
    $img = Invoke-GfsNative -File 'docker' -Arguments @('inspect', '--format', '{{.Image}}', ($cid -split "`n")[0].Trim()) -WorkingDirectory $Root -TimeoutSeconds 30
    return $img.Out.Trim()
}

# The image itself (not the bind mount) must not contain .env files, .git, backups or dumps, and
# its build history must not carry secrets. Only file NAMES / variable NAMES are reported.
function Test-GfsImageContents([string]$Root, [string]$Image) {
    if (-not $Image) { Add-GfsCheck 'Image contents' 'NOT VERIFIED' 'gfs_app is not running; no image to inspect.'; return }
    $probe = 'cd /var/www/html 2>/dev/null || { echo NOAPP; exit 0; }; ' +
        'for p in .env .env.backup .env.production .git backups; do [ -e "$p" ] && echo "PRESENT $p"; done; ' +
        'ls docker/secrets 2>/dev/null | grep -v -x README.md | sed "s|^|PRESENT docker/secrets/|"; ' +
        'find . -maxdepth 4 \( -name "*.sql" -o -name "*.sql.gz" -o -name "*.dump" -o -name ".env.*" \) ! -name .env.example ! -path "./vendor/*" ! -path "./node_modules/*" 2>/dev/null | head -n 20 | sed "s|^|PRESENT |"; echo DONE'
    $r = Invoke-GfsNative -File 'docker' -Arguments @('run', '--rm', '--network', 'none', '--entrypoint', 'sh', $Image, '-c', $probe) -WorkingDirectory $Root -TimeoutSeconds 120
    if ($r.Out -notmatch 'DONE') { Add-GfsCheck 'Image contents' 'NOT VERIFIED' "Could not run a throw-away container of the image (exit $($r.Code))."; return }
    $present = @($r.Out -split "`n" | Where-Object { $_ -match '^PRESENT ' } | ForEach-Object { $_.Substring(8).Trim() })
    if ($present.Count -gt 0) { Add-GfsCheck 'Image contents' 'FAIL' ('The image contains: ' + ($present -join ', ') + '. Rebuild with the current .dockerignore (deploy-update.ps1 -Apply -Rebuild) and rotate what it held.') }
    else { Add-GfsCheck 'Image contents' 'PASS' 'No .env*, .git, backups, secrets or SQL dumps inside the image.' }

    $h = Invoke-GfsNative -File 'docker' -Arguments @('history', '--no-trunc', '--format', '{{.CreatedBy}}', $Image) -WorkingDirectory $Root -TimeoutSeconds 60
    if ($h.Code -ne 0) { Add-GfsCheck 'Image build history' 'NOT VERIFIED' 'docker history failed.'; return }
    $names = @([regex]::Matches($h.Out, '(?i)\b([A-Z0-9_]*(PASSWORD|SECRET|TOKEN|APP_KEY)[A-Z0-9_]*)\s*=\s*[^\s$"]') | ForEach-Object { $_.Groups[1].Value } | Sort-Object -Unique)
    if ($names.Count -gt 0) { Add-GfsCheck 'Image build history' 'FAIL' ('Build steps set: ' + ($names -join ', ') + ' (values not shown). Never pass secrets as build args.') }
    else { Add-GfsCheck 'Image build history' 'PASS' 'No password, secret, token or APP_KEY value in the build steps.' }
}

# Pilot switches must be identical in gfs_app and gfs_scheduler (and match the pilot plan).
function Test-GfsPilotSettings($AppJson, $SchedulerJson) {
    if (-not $AppJson -or -not $SchedulerJson -or -not $AppJson.settings -or -not $SchedulerJson.settings) {
        Add-GfsCheck 'Cache settings (both containers)' 'NOT VERIFIED' 'Preflight JSON missing in one container, or this code version reports no settings.'
        return
    }
    $fmt = { param($s) "enabled=$($s.enabled) warming=$($s.warming) adaptive=$($s.adaptive)" }
    $a = & $fmt $AppJson.settings; $s = & $fmt $SchedulerJson.settings
    if ($a -ne $s) { Add-GfsCheck 'Cache settings (both containers)' 'FAIL' "gfs_app: $a / gfs_scheduler: $s. Apply .env edits with deploy-update.ps1 -Apply -ConfigOnly."; return }
    $pilot = ($AppJson.settings.enabled -eq $true) -and ($AppJson.settings.warming -eq $false) -and ($AppJson.settings.adaptive -eq $true)
    Add-GfsCheck 'Cache settings (both containers)' $(if ($pilot) { 'PASS' } else { 'WARN' }) ("$a in both" + $(if ($pilot) { ' (pilot settings).' } else { '; pilot plan is enabled=True warming=False adaptive=True.' }))
}

# .env passwords must not be values that were ever committed (compose files / .env.example). The
# values are compared in memory only and never printed.
function Test-GfsHistorySecrets([string]$Root) {
    $envFile = Join-Path $Root '.env'
    if (-not (Test-Path $envFile)) { Add-GfsCheck 'Credentials in git history' 'NOT VERIFIED' 'No .env to compare.'; return }
    $log = Invoke-GfsNative -File 'git' -Arguments @('log', '--all', '-p', '--format=', '--', 'docker-compose.yml', 'docker-compose.*.yml', '.env.example') -WorkingDirectory $Root -TimeoutSeconds 120
    if ($log.Code -ne 0) { Add-GfsCheck 'Credentials in git history' 'NOT VERIFIED' 'git log failed.'; return }
    $old = @{}
    foreach ($m in [regex]::Matches($log.Out, '(?m)^[+-]\s*-?\s*([A-Z_]*(PASSWORD|SECRET)[A-Z_]*)\s*[:=]\s*"?([^\s"$]+)"?\s*$')) {
        $v = $m.Groups[3].Value
        if ($v -notmatch '^(null|""|change[-_]?me.*|CHANGE.*|<.*>|your.*|secret|password|yes)$') { $old[$v] = $true }
    }
    $reused = @()
    foreach ($l in Get-Content $envFile) {
        if ($l -match '^\s*([A-Z_]*(PASSWORD|SECRET)[A-Z_]*)\s*=\s*"?([^"]*)"?\s*$' -and $Matches[3] -and $old.ContainsKey($Matches[3])) { $reused += $Matches[1] }
    }
    if ($reused.Count -gt 0) {
        Add-GfsCheck 'Credentials in git history' 'WARN' ('.env still uses a value that is in the git history (pushed copies may exist): ' + (($reused | Sort-Object -Unique) -join ', ') + '. Rotate them (docs/report-cache.md, "Credential rotation").')
    } elseif ($old.Count -gt 0) {
        Add-GfsCheck 'Credentials in git history' 'PASS' "$($old.Count) old literal value(s) are in the history, none of them is used in .env. Make sure no other system still uses them."
    } else {
        Add-GfsCheck 'Credentials in git history' 'PASS' 'No literal password in the history of the compose files or .env.example.'
    }
}
