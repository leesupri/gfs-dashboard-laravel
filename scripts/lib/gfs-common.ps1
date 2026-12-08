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

function Stop-GfsDeploy([string]$Why) {
    Write-Host ''
    Write-Host "STOPPED: $Why" -ForegroundColor Red
    Write-Host 'Nothing after this point was done.' -ForegroundColor Red
    if ($script:GfsRecoveryHint) { Write-Host $script:GfsRecoveryHint -ForegroundColor Yellow }
    exit 1
}

function Invoke-GfsRead([string[]]$Arguments, [int]$TimeoutSeconds = 120) {
    return Invoke-GfsNative -File $Arguments[0] -Arguments $Arguments[1..($Arguments.Count - 1)] -WorkingDirectory $Root -TimeoutSeconds $TimeoutSeconds
}

# Runs a changing command (stops the deployment if it fails), or prints it in dry-run mode.
function Invoke-GfsStep([string]$Title, [string]$File, [string[]]$Arguments, [int]$TimeoutSeconds = 1800) {
    $shown = "$File " + (($Arguments | ForEach-Object { ConvertTo-GfsArgument $_ }) -join ' ')
    if (-not $Apply) {
        Write-Host "[dry-run] would run: $shown" -ForegroundColor DarkCyan
        return @{ Code = 0; Out = ''; Err = '' }
    }
    Write-Host "> $Title" -ForegroundColor Cyan
    $r = Invoke-GfsNative -File $File -Arguments $Arguments -WorkingDirectory $Root -TimeoutSeconds $TimeoutSeconds
    if ($r.Out) { Write-Host $r.Out.TrimEnd() }
    if ($r.Code -ne 0) {
        if ($r.Err) { Write-Host $r.Err.TrimEnd() -ForegroundColor DarkYellow }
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
    Invoke-GfsStep 'npm ci' $npmFile @('ci', '--no-audit', '--no-fund') 1800 | Out-Null
    Invoke-GfsStep 'npm run build' $npmFile @('run', 'build') 1800 | Out-Null
}

function Invoke-GfsImageBuild {
    Invoke-GfsStep 'Build the PHP image for gfs_app and gfs_scheduler' 'docker' @('compose', 'build', 'gfs_app', 'gfs_scheduler') 3600 | Out-Null
    Invoke-GfsStep 'Test the PHP-FPM configuration of the new image' 'docker' @('compose', 'run', '--rm', '--no-deps', '-T', 'gfs_app', 'php-fpm', '-t') 300 | Out-Null
}

# Let a running scheduled task finish: stopping it mid-run would leave its overlap lock behind
# (up to 24 h for some tasks). Scheduler mutexes are never cleared by these scripts.
function Wait-GfsSchedulerIdle([int]$Seconds) {
    if (-not $Apply) { Write-Host '[dry-run] would wait until gfs_scheduler runs no task' -ForegroundColor DarkCyan; return }
    $probe = 'n=0; for p in /proc/[0-9]*; do [ "$p" = "/proc/$$" ] && continue; c=$(tr "\000" " " < $p/cmdline 2>/dev/null); case "$c" in *artisan*schedule:run*|*artisan*reports:*|*artisan*cost:*) n=$((n+1));; esac; done; echo $n'
    $deadline = (Get-Date).AddSeconds($Seconds)
    do {
        $busy = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_scheduler', 'sh', '-c', $probe) 30
        $n = 0; [void][int]::TryParse(($busy.Out.Trim() -split "`n" | Select-Object -Last 1), [ref]$n)
        if ($busy.Code -ne 0 -or $n -eq 0) { return }
        Write-Host "Scheduler busy ($n task process(es)); waiting..." -ForegroundColor DarkGray
        Start-Sleep -Seconds 10
    } while ((Get-Date) -lt $deadline)
    Stop-GfsDeploy "Scheduler still running a task after $Seconds s. Try again later."
}

function Invoke-GfsRecreate([string[]]$Services) {
    Invoke-GfsStep ('Recreate ' + ($Services -join ', ') + ' (volumes kept)') 'docker' (@('compose', 'up', '-d', '--no-deps', '--force-recreate') + $Services) 600 | Out-Null
    foreach ($svc in @('gfs_app', 'gfs_scheduler')) {
        Invoke-GfsStep "config:clear in $svc" 'docker' @('compose', 'exec', '-T', $svc, 'php', 'artisan', 'config:clear') 120 | Out-Null
    }
    Invoke-GfsStep 'view:clear' 'docker' @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'view:clear') 120 | Out-Null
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
    if ($a -ne $s) { Add-GfsCheck 'Cache settings (both containers)' 'FAIL' "gfs_app: $a / gfs_scheduler: $s. Recreate both after editing .env (config:clear runs in both)."; return }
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
