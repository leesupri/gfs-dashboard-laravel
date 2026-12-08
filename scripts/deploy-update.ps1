<#
.SYNOPSIS
    Updates the GFS dashboard on Docker Desktop safely (Phase 2.2 / 2.3). DRY RUN unless -Apply.

.DESCRIPTION
    In dry-run mode only read-only steps run (plus `git fetch`, which updates remote-tracking
    refs only); every changing step is printed instead.

    Order of work (each step stops the script on failure):
      1. Checks: Docker running, compose file valid, .env present, no uncommitted tracked changes,
         branch not diverged, and NEW migration files in the incoming commits (these need
         -ApproveMigrations; the script stops before changing anything otherwise).
      2. Backup of the APP database (db_gfs_dashboard) to backups\ via mysqldump inside gfs_mysql,
         using the container's own credentials (never printed), validated against the live
         table count. Taken BEFORE the code changes. Quinos is never touched.
      3. Fast-forward-only update from the upstream branch (git merge --ff-only).
      4. composer install (only when composer.lock changed) and npm ci + npm run build.
      5. Image rebuild of gfs_app + gfs_scheduler only (when docker/ or composer.lock changed, or
         -Rebuild), then `php-fpm -t` on the new image before anything is recreated.
      6. Migrations: shown, and run ONLY with -ApproveMigrations (after the backup).
      7. Waits until the scheduler is idle, then recreates gfs_app and gfs_scheduler only
         (restarting PHP-FPM is required: OPcache does not re-read changed files).
      8. php artisan config:clear and view:clear (never cache:clear / optimize:clear).
      9. Verification: http://localhost:8090/up, docker compose ps, reports:cache-preflight in
         both containers, scheduler heartbeat.

    Never run by this script: docker compose down -v, docker volume prune, docker system prune -a,
    git reset --hard, git clean -fd, migrate:fresh, db:wipe, cache:clear, optimize:clear,
    key:generate, or anything that touches the Zabbix containers. Docker volumes are preserved.

.PARAMETER Apply
    Execute. Without it, every changing step is only printed ("[dry-run] would run ...").
.PARAMETER ApproveMigrations
    Run pending app-database migrations (after the backup). Without it, pending migrations stop
    the deployment before containers are recreated.
.PARAMETER SkipBackup
    Skip the app-database backup (not recommended; refused together with -ApproveMigrations).
.PARAMETER Rebuild
    Rebuild the PHP image even if docker/ and composer.lock did not change.
.PARAMETER RecreateMysql
    Also recreate gfs_mysql (needed once to apply the 127.0.0.1 port binding). The data volume
    is kept; the database is unavailable for a few seconds.
.PARAMETER RecreateNginx
    Also recreate gfs_nginx (needed once for the Phase 2.3 read-only public/ mounts and deny rules,
    and whenever docker/nginx/ changes). Its configuration is tested with nginx -t first; the web
    page is unavailable for a few seconds.
.PARAMETER SkipAssets
    Do not run npm ci / npm run build.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1               # dry run
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ApproveMigrations
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -RecreateMysql -RecreateNginx   # first Phase 2.2/2.3 deploy
#>
[CmdletBinding()]
param(
    [switch]$Apply,
    [switch]$ApproveMigrations,
    [switch]$SkipBackup,
    [switch]$Rebuild,
    [switch]$RecreateMysql,
    [switch]$RecreateNginx,
    [switch]$SkipAssets,
    [string]$AppUrl = 'http://localhost:8090/up',
    [int]$SchedulerIdleWaitSeconds = 300
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root
$Stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$Mode = $(if ($Apply) { 'APPLY' } else { 'DRY RUN' })

Write-Host "GFS deploy update - $Mode - $Root" -ForegroundColor Cyan
if (-not $Apply) { Write-Host 'Dry run: read-only checks run (plus git fetch), every changing step is only printed. Add -Apply to execute.' -ForegroundColor DarkCyan }
if ($SkipBackup -and $ApproveMigrations) { Stop-GfsDeploy '-SkipBackup cannot be combined with -ApproveMigrations: migrations need a fresh backup.' }
Write-Host ''

# ---------------------------------------------------------------- 1. checks (nothing changed yet)
if (-not (Invoke-GfsRead @('git', 'symbolic-ref', '--short', '-q', 'HEAD')).Out.Trim()) {
    Stop-GfsDeploy 'HEAD is detached (for example after a rollback). Return first: scripts\deploy-rollback.ps1 -Return -Apply'
}
Assert-GfsBasics
$fetch = Invoke-GfsRead @('git', 'fetch', '--quiet') 180
if ($fetch.Code -ne 0) { Stop-GfsDeploy 'git fetch failed.' }
$ab = Invoke-GfsRead @('git', 'rev-list', '--left-right', '--count', 'HEAD...@{u}')
if ($ab.Code -ne 0) { Stop-GfsDeploy 'The current branch has no upstream branch.' }
$parts = $ab.Out.Trim() -split '\s+'
$ahead = [int]$parts[0]; $behind = [int]$parts[1]
if ($ahead -gt 0 -and $behind -gt 0) { Stop-GfsDeploy "Branch has diverged ($ahead local / $behind remote commits). Resolve manually; no reset is done here." }
$oldHead = (Invoke-GfsRead @('git', 'rev-parse', 'HEAD')).Out.Trim()
$branch = (Invoke-GfsRead @('git', 'symbolic-ref', '--short', '-q', 'HEAD')).Out.Trim()
if (-not $branch) { Stop-GfsDeploy 'HEAD is detached (for example after a rollback). Return first: scripts\deploy-rollback.ps1 -Return' }
Add-GfsCheck 'Branch' 'PASS' "$branch, $behind commit(s) to fast-forward, $ahead local; current $($oldHead.Substring(0, 10))"

$changed = @()
if ($behind -gt 0) {
    $changed = @((Invoke-GfsRead @('git', 'diff', '--name-only', 'HEAD', '@{u}')).Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    $newMigrations = @((Invoke-GfsRead @('git', 'diff', '--name-only', '--diff-filter=A', 'HEAD', '@{u}', '--', 'database/migrations')).Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    if ($newMigrations.Count -gt 0) {
        Write-Host "New migration files in the incoming commits ($($newMigrations.Count)):" -ForegroundColor Yellow
        $newMigrations | ForEach-Object { Write-Host "  $_" }
        if (-not $ApproveMigrations) { Stop-GfsDeploy 'New migrations need explicit approval: review them, then rerun with -ApproveMigrations (a backup is taken first). The code was NOT updated.' }
    }
}
$needComposer = [bool]($changed | Where-Object { $_ -eq 'composer.lock' })
$nginxChanged = [bool]($changed | Where-Object { $_ -like 'docker/nginx/*' -or $_ -eq 'docker-compose.yml' })
if ($nginxChanged -and -not $RecreateNginx) {
    Add-GfsCheck 'Nginx configuration' 'WARN' 'docker/nginx/ or docker-compose.yml changes: gfs_nginx keeps its old configuration until you rerun with -RecreateNginx.'
}
$needImage = $Rebuild -or [bool]($changed | Where-Object { $_ -like 'docker/*' -or $_ -eq 'composer.lock' -or $_ -eq '.dockerignore' })

# ---------------------------------------------------------------- 2. backup (app DB only, before any change)
if (-not $SkipBackup) {
    $null = Invoke-GfsBackup $Stamp "previous_commit=$oldHead`r`nbranch=$branch"
} else {
    Add-GfsCheck 'App DB backup' 'WARN' 'skipped (-SkipBackup)'
}

# ---------------------------------------------------------------- 3. code update
if ($behind -gt 0) {
    Invoke-GfsStep 'Fast-forward update' 'git' @('merge', '--ff-only', '@{u}') | Out-Null
    # The code is bind-mounted: from here the new files are on disk while the old containers run.
    $script:GfsRecoveryHint = "The code on disk is already updated but the containers were NOT recreated (OPcache may mix old and new files until they are). Fix the cause and rerun this script, or go back: scripts\deploy-rollback.ps1 -To $oldHead -Apply"
} else {
    Write-Host 'Code already up to date; continuing with build/restart/verification.'
}
Write-Host "Rollback point: commit $oldHead (backups\deploy-$Stamp.txt)" -ForegroundColor DarkGray

# ---------------------------------------------------------------- 4. dependencies and assets
if ($needComposer) {
    Invoke-GfsStep 'composer install (composer.lock changed)' 'docker' @('compose', 'exec', '-T', 'gfs_app', 'composer', 'install', '--no-dev', '--optimize-autoloader', '--no-interaction') 1800 | Out-Null
}
if (-not $SkipAssets) { Invoke-GfsAssets }

# ---------------------------------------------------------------- 5. image (app + scheduler only)
if ($needImage) { Invoke-GfsImageBuild }

# ---------------------------------------------------------------- 6. migrations
if ($Apply) {
    $ms = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate:status') 120
    $pending = @($ms.Out -split "`n" | Where-Object { $_ -match 'Pending' } | ForEach-Object { $_.Trim() })
    if ($pending.Count -gt 0) {
        Write-Host "Pending app-database migrations ($($pending.Count)):" -ForegroundColor Yellow
        $pending | ForEach-Object { Write-Host "  $_" }
        if (-not $ApproveMigrations) {
            Stop-GfsDeploy "Pending migrations need explicit approval. The code is already updated (rollback point $oldHead) but containers were not recreated; rerun with -ApproveMigrations."
        }
        # From the current container with the updated code on disk (CLI processes read the new
        # files), so the schema is ready before PHP-FPM restarts with the new code.
        Invoke-GfsStep 'Run approved app-database migrations' 'docker' @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate', '--force') 1800 | Out-Null
    }
} elseif ($ApproveMigrations) {
    Write-Host '[dry-run] would run approved migrations: docker compose exec -T gfs_app php artisan migrate --force' -ForegroundColor DarkCyan
}

# ---------------------------------------------------------------- 7. recreate app + scheduler (+ nginx / mysql when asked)
if ($RecreateNginx) {
    # Tests the NEW mounts and default.conf in a throw-away container before the real one is replaced.
    Invoke-GfsStep 'Test the nginx configuration' 'docker' @('compose', 'run', '--rm', '--no-deps', '-T', 'gfs_nginx', 'nginx', '-t') 300 | Out-Null
}
Wait-GfsSchedulerIdle $SchedulerIdleWaitSeconds
$services = @('gfs_app', 'gfs_scheduler')
if ($RecreateMysql) { $services += 'gfs_mysql' }
if ($RecreateNginx) { $services += 'gfs_nginx' }
Invoke-GfsRecreate $services

# ---------------------------------------------------------------- 8. verification
if ($Apply) {
    $fails = Test-GfsDeployed $AppUrl
    Write-Host "Rollback point: $oldHead - scripts\deploy-rollback.ps1 -To $oldHead (docs/report-cache.md, 'Secure rollback')." -ForegroundColor DarkGray
    if ($fails -gt 0) { Write-Host "$fails verification check(s) FAILED." -ForegroundColor Red; exit 1 }
    Write-Host 'Deployment finished and verified.' -ForegroundColor Green
} else {
    Write-Host ''
    Write-Host 'Dry run complete: nothing was changed. Rerun with -Apply to execute the steps above.' -ForegroundColor Green
}
exit 0
