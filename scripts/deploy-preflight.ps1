<#
.SYNOPSIS
    Read-only deployment check for GFS Portal on Docker Desktop (Phase 2.2 / 2.3).

.DESCRIPTION
    Changes nothing: no git merge, no build, no restart, no migration, no cache clear.
    It only reads (git status/refs, docker compose config/ps, artisan preflight and migrate:status
    inside the running containers, http://localhost:8090/up).
    Phase 2.3 security checks: .env passwords compared (in memory, never printed) with values in the
    git history; the image gfs_app runs inspected in a throw-away container (--rm, --network none,
    no volumes) for .env/.git/backups/dumps, and its build history for secrets; sensitive paths
    requested over HTTP without following redirects; pilot cache switches compared in both containers.
    With -Fetch it also runs `git fetch`, which only updates remote-tracking refs.

    Exit code 1 when any check FAILs, 0 otherwise.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1
    powershell -ExecutionPolicy Bypass -File scripts\deploy-preflight.ps1 -Fetch
#>
[CmdletBinding()]
param(
    [switch]$Fetch,
    [string]$AppUrl = 'http://localhost:8090/up'
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root

Write-Host "GFS deploy preflight (read-only) - $Root" -ForegroundColor Cyan
Write-Host ''

# --- Repository and secrets ---------------------------------------------------------------
if (-not (Test-Path (Join-Path $Root '.env'))) {
    Add-GfsCheck '.env present' 'FAIL' 'No .env in the project folder. Restore it from the protected backup (never commit it).'
} else {
    Add-GfsCheck '.env present' 'PASS' 'Found (values are only compared in memory, never printed).'
}

$git = Invoke-GfsNative -File 'git' -Arguments @('ls-files', '--', '.env', '.env.*', 'docker/secrets', 'backups', '*.sql') -WorkingDirectory $Root -TimeoutSeconds 30
$tracked = @($git.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ -and $_ -ne '.env.example' -and $_ -ne 'docker/secrets/README.md' })
if ($git.Code -ne 0) {
    Add-GfsCheck 'Secret files tracked by git' 'NOT VERIFIED' 'git is not available here.'
} elseif ($tracked.Count -gt 0) {
    Add-GfsCheck 'Secret files tracked by git' 'FAIL' ('Tracked: ' + ($tracked -join ', ') + '. Remove them from git (git rm --cached) and rotate the exposed credentials.')
} else {
    Add-GfsCheck 'Secret files tracked by git' 'PASS' '.env, secrets, backups and SQL dumps are not tracked.'
}

$compose = Get-Content -Raw -Path (Join-Path $Root 'docker-compose.yml')
$literal = [regex]::Matches($compose, '(?m)^\s*(MYSQL_[A-Z_]*PASSWORD|[A-Z_]*PASSWORD)\s*:\s*(?!\$\{)(\S+)')
if ($literal.Count -gt 0) {
    Add-GfsCheck 'Credentials in docker-compose.yml' 'FAIL' ('Literal value for: ' + (($literal | ForEach-Object { $_.Groups[1].Value }) -join ', ') + ' (values not shown). Move them to .env.')
} else {
    Add-GfsCheck 'Credentials in docker-compose.yml' 'PASS' 'Passwords come from .env (${...}), none written in the file.'
}
Test-GfsHistorySecrets $Root
if ($compose -match '(?m)^\s*-\s*"?(0\.0\.0\.0:)?8080:') {
    Add-GfsCheck 'Zabbix port 8080' 'FAIL' 'docker-compose.yml publishes 8080, which belongs to Zabbix.'
} else {
    Add-GfsCheck 'Zabbix port 8080' 'PASS' 'Not used by this project (app stays on 8090).'
}

if ($Fetch) {
    $f = Invoke-GfsNative -File 'git' -Arguments @('fetch', '--quiet') -WorkingDirectory $Root -TimeoutSeconds 120
    if ($f.Code -ne 0) { Add-GfsCheck 'git fetch' 'WARN' 'Fetch failed; ahead/behind below uses the last fetched state.' }
}
$st = Invoke-GfsNative -File 'git' -Arguments @('status', '--porcelain', '--untracked-files=no') -WorkingDirectory $Root -TimeoutSeconds 30
$dirty = @($st.Out -split "`n" | Where-Object { $_.Trim() })
if ($dirty.Count -gt 0) {
    Add-GfsCheck 'Working tree' 'WARN' "$($dirty.Count) modified tracked file(s). deploy-update.ps1 will refuse to merge until they are committed or stashed by a person."
} else {
    Add-GfsCheck 'Working tree' 'PASS' 'No uncommitted changes to tracked files.'
}
$ab = Invoke-GfsNative -File 'git' -Arguments @('rev-list', '--left-right', '--count', 'HEAD...@{u}') -WorkingDirectory $Root -TimeoutSeconds 30
if ($ab.Code -ne 0) {
    Add-GfsCheck 'Branch vs upstream' 'NOT VERIFIED' 'No upstream branch configured.'
} else {
    $parts = $ab.Out.Trim() -split '\s+'
    $ahead = [int]$parts[0]; $behind = [int]$parts[1]
    if ($ahead -gt 0 -and $behind -gt 0) {
        Add-GfsCheck 'Branch vs upstream' 'FAIL' "Diverged ($ahead local, $behind remote commits). A fast-forward update is impossible; resolve manually."
    } elseif ($behind -gt 0) {
        Add-GfsCheck 'Branch vs upstream' 'PASS' "$behind commit(s) to fast-forward."
    } elseif ($ahead -gt 0) {
        Add-GfsCheck 'Branch vs upstream' 'WARN' "$ahead local commit(s) not on the remote."
    } else {
        Add-GfsCheck 'Branch vs upstream' 'PASS' 'Up to date with the last fetched remote state.'
    }
}

# --- Tools on the host ---------------------------------------------------------------------
if (Get-Command npm -ErrorAction SilentlyContinue) {
    Add-GfsCheck 'Node/npm (asset build)' 'PASS' 'npm found (public/build is built on this host).'
} else {
    Add-GfsCheck 'Node/npm (asset build)' 'WARN' 'npm not found: deploy-update.ps1 cannot rebuild public/build.'
}

# --- Docker ----------------------------------------------------------------------------------
if (Test-GfsDocker) {
    $cfg = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'config', '--quiet') -WorkingDirectory $Root -TimeoutSeconds 60
    if ($cfg.Code -eq 0) {
        Add-GfsCheck 'Compose file valid' 'PASS' 'docker compose config --quiet succeeded (resolved values not printed).'
    } else {
        Add-GfsCheck 'Compose file valid' 'FAIL' 'docker compose config reported an error (details hidden because they may contain resolved values).'
    }

    $ps = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'ps', '--status', 'running', '--services') -WorkingDirectory $Root -TimeoutSeconds 60
    $running = @($ps.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    foreach ($svc in @('gfs_app', 'gfs_nginx', 'gfs_mysql', 'gfs_scheduler')) {
        if ($running -contains $svc) { Add-GfsCheck "Service $svc" 'PASS' 'running' }
        else { Add-GfsCheck "Service $svc" 'FAIL' 'not running (docker compose ps / docker compose logs --tail=50 <service>)' }
    }

    $port = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'port', 'gfs_mysql', '3306') -WorkingDirectory $Root -TimeoutSeconds 30
    $bind = $port.Out.Trim()
    if ($port.Code -ne 0 -or -not $bind) {
        Add-GfsCheck 'MySQL host port' 'PASS' 'Not published (internal network only).'
    } elseif ($bind -like '127.0.0.1:*') {
        Add-GfsCheck 'MySQL host port' 'PASS' "$bind (this machine only)."
    } else {
        Add-GfsCheck 'MySQL host port' 'WARN' "$bind is reachable from the LAN. Recreate gfs_mysql with the new compose file (deploy-update.ps1 -RecreateMysql) to bind 127.0.0.1."
    }

    $appJson = $null; $schedJson = $null
    if ($running -contains 'gfs_app') {
        $appJson = Test-GfsContainerPreflight $Root 'gfs_app'
        $ms = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate:status', '--pending') -WorkingDirectory $Root -TimeoutSeconds 120
        if ($ms.Code -ne 0) {
            $ms = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate:status') -WorkingDirectory $Root -TimeoutSeconds 120
        }
        $pending = @($ms.Out -split "`n" | Where-Object { $_ -match 'Pending' })
        if ($ms.Code -ne 0) { Add-GfsCheck 'Migrations (app DB)' 'NOT VERIFIED' 'migrate:status did not run.' }
        elseif ($pending.Count -gt 0) { Add-GfsCheck 'Migrations (app DB)' 'WARN' "$($pending.Count) pending. Back up first; run only with explicit approval (deploy-update.ps1 -ApproveMigrations)." }
        else { Add-GfsCheck 'Migrations (app DB)' 'PASS' 'Nothing pending.' }
    }
    if ($running -contains 'gfs_scheduler') {
        $schedJson = Test-GfsContainerPreflight $Root 'gfs_scheduler'
    }
    Test-GfsPilotSettings $appJson $schedJson
    $runningImage = Get-GfsAppImage $Root
    Test-GfsImageContents $Root $runningImage
    # OPcache as built into the image gfs_app runs, runtime overrides, and as the RUNNING
    # PHP-FPM workers see it (FastCGI probe; it writes and deletes one empty file per folder).
    $null = Test-GfsImageOpcache $runningImage
    Test-GfsComposeOpcache
    if ($running -contains 'gfs_app') { $null = Test-GfsFpm }
}

if (Test-GfsHttp $AppUrl 2) {
    Add-GfsCheck 'App health URL' 'PASS' "$AppUrl answered 200."
} else {
    Add-GfsCheck 'App health URL' 'FAIL' "$AppUrl did not answer 200."
}
Test-GfsSensitivePaths ([regex]::Replace($AppUrl, '^(https?://[^/]+).*$', '$1'))

Write-Host ''
$fails = Get-GfsFailCount
if ($fails -gt 0) {
    Write-Host "$fails check(s) FAILED - do not deploy until resolved." -ForegroundColor Red
    exit 1
}
Write-Host 'No blocking failure. Nothing was changed.' -ForegroundColor Green
exit 0
