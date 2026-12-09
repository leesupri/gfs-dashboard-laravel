<#
.SYNOPSIS
    Updates GFS Portal on Docker Desktop safely. DRY RUN unless -Apply.

.DESCRIPTION
    In dry-run mode only read-only steps run (plus `git fetch`, which updates remote-tracking
    refs only); every changing step is printed instead. Every step checks its exit code; a failure
    stops the script and says what is paused and how to recover (see "On failure" below).

    Order of work:
      1. Checks (nothing changed yet): Docker, compose file, .env present, clean tracked files,
         branch not diverged, NEW migration files in the incoming commits and migrations already
         pending (both need -ApproveMigrations).
      2. Backup of the APP database (db_gfs_dashboard) to backups\, validated against the live
         table count. Quinos is never touched.
      3. Scheduler: waits until gfs_scheduler runs no task, then STOPS it, so no task starts on
         half-updated files or is killed mid-run (its overlap lock would stay behind).
      4. Maintenance mode: visitors get a 503 page rendered before the change. The running
         PHP-FPM keeps compiled copies of old files (opcache.validate_timestamps=0) and would
         otherwise serve a mix of old and new code.
      5. Fast-forward-only code update (git merge --ff-only), composer install (when composer.lock
         changed), npm ci + npm run build.
      6. PHP image: rebuilt when docker/ or composer.lock changed (or -Rebuild) and tested with
         php-fpm -t; then the image must contain docker/php/opcache.ini byte for byte with no other
         ini setting validate_timestamps (a stale image is rebuilt once automatically).
      7. Approved migrations.
      8. Laravel config, route and view caches built ONCE as www-data (shared by gfs_app and
         gfs_scheduler through the bind mount); -SkipLaravelCaches removes them instead.
      9. gfs_app recreated (PHP-FPM restart = empty OPcache), nginx tested and reloaded (it resolves
         gfs_app only at start/reload), then the RUNNING PHP-FPM is probed (OPcache settings and
         ini source as the workers see them, file access as their user, restart after the switch)
         and warmed up, and /login is checked through the maintenance bypass.
     10. Maintenance mode off, /login checked again, gfs_scheduler started with the new image.
     11. Verification: /up, docker compose ps, reports:cache-preflight in both containers.

    -ConfigOnly applies .env or cache changes without a code update: steps 1 (no git), 3, 4, 6
    (check only), 8-11. Any change to .env must go this way while the configuration is cached.

    On failure: before any file changed, maintenance mode is ended and the scheduler restarted
    automatically. After that, the site STAYS in maintenance mode and the scheduler stays stopped
    on purpose; rerun after fixing the cause, or roll back (deploy-rollback.ps1).

    Never run by this script: docker compose down -v, docker volume prune, docker system prune -a,
    git reset --hard, git clean -fd, migrate:fresh, db:wipe, cache:clear, optimize:clear,
    key:generate, or anything that touches the Zabbix containers. Docker volumes, sessions, the
    Smart Report Cache and scheduler locks (all in the app database) are preserved.

.PARAMETER Apply
    Execute. Without it, every changing step is only printed ("[dry-run] would run ...").
.PARAMETER ConfigOnly
    No code update, backup, composer, npm or migrations: rebuild the caches and restart PHP-FPM
    with the same safety steps. Use it after every .env change.
.PARAMETER ApproveMigrations
    Run pending app-database migrations (after the backup). Without it, pending migrations stop
    the deployment before anything is changed.
.PARAMETER SkipBackup
    Skip the app-database backup (not recommended; refused together with -ApproveMigrations).
.PARAMETER Rebuild
    Rebuild the PHP image even if docker/ and composer.lock did not change.
.PARAMETER RecreateMysql
    Also recreate gfs_mysql (needed once to apply the 127.0.0.1 port binding). The data volume
    is kept; the database is unavailable for a few seconds.
.PARAMETER RecreateNginx
    Also recreate gfs_nginx (whenever docker/nginx/ changes). Its configuration is tested with
    nginx -t first.
.PARAMETER SkipAssets
    Do not run npm ci / npm run build.
.PARAMETER SkipLaravelCaches
    Do not cache config, routes and views: remove those caches instead (config:clear, route:clear,
    view:clear), still followed by the PHP-FPM restart. See docs/opcache-deployment.md.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1               # dry run
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ApproveMigrations
    powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -ConfigOnly   # after editing .env
#>
[CmdletBinding()]
param(
    [switch]$Apply,
    [switch]$ConfigOnly,
    [switch]$ApproveMigrations,
    [switch]$SkipBackup,
    [switch]$Rebuild,
    [switch]$RecreateMysql,
    [switch]$RecreateNginx,
    [switch]$SkipAssets,
    [switch]$SkipLaravelCaches,
    [string]$AppUrl = 'http://localhost:8090/up',
    [int]$SchedulerIdleWaitSeconds = 300
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root
$Stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$Mode = $(if ($Apply) { 'APPLY' } else { 'DRY RUN' }) + $(if ($ConfigOnly) { ' (config only)' } else { '' })

Write-Host "GFS deploy update - $Mode - $Root" -ForegroundColor Cyan
if (-not $Apply) { Write-Host 'Dry run: read-only checks run (plus git fetch), every changing step is only printed. Add -Apply to execute.' -ForegroundColor DarkCyan }
if ($SkipBackup -and $ApproveMigrations) { Stop-GfsDeploy '-SkipBackup cannot be combined with -ApproveMigrations: migrations need a fresh backup.' }
if ($ConfigOnly -and $ApproveMigrations) { Stop-GfsDeploy '-ConfigOnly runs no migrations.' }
Write-Host ''

# ---------------------------------------------------------------- 1. checks (nothing changed yet)
if (-not (Invoke-GfsRead @('git', 'symbolic-ref', '--short', '-q', 'HEAD')).Out.Trim()) {
    Stop-GfsDeploy 'HEAD is detached (for example after a rollback). Return first: scripts\deploy-rollback.ps1 -Return -Apply'
}
Assert-GfsBasics
$oldHead = (Invoke-GfsRead @('git', 'rev-parse', 'HEAD')).Out.Trim()
$branch = (Invoke-GfsRead @('git', 'symbolic-ref', '--short', '-q', 'HEAD')).Out.Trim()
$behind = 0
$changed = @()
if (-not $ConfigOnly) {
    $fetch = Invoke-GfsRead @('git', 'fetch', '--quiet') 180
    if ($fetch.Code -ne 0) { Stop-GfsDeploy 'git fetch failed.' }
    $ab = Invoke-GfsRead @('git', 'rev-list', '--left-right', '--count', 'HEAD...@{u}')
    if ($ab.Code -ne 0) { Stop-GfsDeploy 'The current branch has no upstream branch.' }
    $parts = $ab.Out.Trim() -split '\s+'
    $ahead = [int]$parts[0]; $behind = [int]$parts[1]
    if ($ahead -gt 0 -and $behind -gt 0) { Stop-GfsDeploy "Branch has diverged ($ahead local / $behind remote commits). Resolve manually; no reset is done here." }
    Add-GfsCheck 'Branch' 'PASS' "$branch, $behind commit(s) to fast-forward, $ahead local; current $($oldHead.Substring(0, 10))"

    if ($behind -gt 0) {
        $changed = @((Invoke-GfsRead @('git', 'diff', '--name-only', 'HEAD', '@{u}')).Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
        $newMigrations = @((Invoke-GfsRead @('git', 'diff', '--name-only', '--diff-filter=A', 'HEAD', '@{u}', '--', 'database/migrations')).Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
        if ($newMigrations.Count -gt 0) {
            Write-Host "New migration files in the incoming commits ($($newMigrations.Count)):" -ForegroundColor Yellow
            $newMigrations | ForEach-Object { Write-Host "  $_" }
            if (-not $ApproveMigrations) { Stop-GfsDeploy 'New migrations need explicit approval: review them, then rerun with -ApproveMigrations (a backup is taken first). The code was NOT updated.' }
        }
    }
    # Migrations already pending with the CURRENT code (read-only check, before anything changes).
    $ms = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate:status') 120
    if ($ms.Code -ne 0) { Stop-GfsDeploy 'migrate:status failed in gfs_app (is it running?). Nothing was changed.' }
    $pendingNow = @($ms.Out -split "`n" | Where-Object { $_ -match 'Pending' })
    if ($pendingNow.Count -gt 0 -and -not $ApproveMigrations) { Stop-GfsDeploy "$($pendingNow.Count) migration(s) are already pending. Review them (php artisan migrate:status), then rerun with -ApproveMigrations. Nothing was changed." }
} else {
    Add-GfsCheck 'Mode' 'INFO' "config only: no code update, backup, composer, npm or migrations; current $($oldHead.Substring(0, 10))"
}
$needComposer = [bool]($changed | Where-Object { $_ -eq 'composer.lock' })
$nginxChanged = [bool]($changed | Where-Object { $_ -like 'docker/nginx/*' -or $_ -eq 'docker-compose.yml' })
if ($nginxChanged -and -not $RecreateNginx) {
    Add-GfsCheck 'Nginx configuration' 'WARN' 'docker/nginx/ or docker-compose.yml changes: if the gfs_nginx part changed, rerun with -RecreateNginx (it is only reloaded otherwise).'
}
$needImage = $Rebuild -or [bool]($changed | Where-Object { $_ -like 'docker/*' -or $_ -eq 'composer.lock' -or $_ -eq '.dockerignore' })

# ---------------------------------------------------------------- 2. backup (app DB only, before any change)
if ($ConfigOnly) {
    # no schema or code change: no backup needed
} elseif (-not $SkipBackup) {
    $null = Invoke-GfsBackup $Stamp "previous_commit=$oldHead`r`nbranch=$branch"
} else {
    Add-GfsCheck 'App DB backup' 'WARN' 'skipped (-SkipBackup)'
}

# ---------------------------------------------------------------- 3-4. pause: scheduler stopped, maintenance mode on
Stop-GfsScheduler $SchedulerIdleWaitSeconds
Enter-GfsMaintenance

# ---------------------------------------------------------------- 5. code, dependencies, assets
if ($behind -gt 0) {
    if ($Apply) { $script:GfsFilesChanged = $true }
    Invoke-GfsStep 'Fast-forward update' 'git' @('merge', '--ff-only', '@{u}') | Out-Null
    $script:GfsRecoveryHint = "The code on disk is already updated. Fix the cause and rerun this script, or go back: scripts\deploy-rollback.ps1 -To $oldHead -Apply"
} elseif (-not $ConfigOnly) {
    Write-Host 'Code already up to date; continuing with caches/restart/verification.'
}
if (-not $ConfigOnly) { Write-Host "Rollback point: commit $oldHead (backups\deploy-$Stamp.txt)" -ForegroundColor DarkGray }
if ($needComposer) {
    if ($Apply) { $script:GfsFilesChanged = $true }
    Invoke-GfsStep 'composer install (composer.lock changed)' 'docker' @('compose', 'exec', '-T', 'gfs_app', 'composer', 'install', '--no-dev', '--optimize-autoloader', '--no-interaction') 1800 | Out-Null
}
if (-not $SkipAssets -and -not $ConfigOnly) { Invoke-GfsAssets }

# ---------------------------------------------------------------- 6. image (app + scheduler only) with the intended opcache.ini
if ($needImage) { Invoke-GfsImageBuild }
$image = Get-GfsComposeAppImage
if (-not (Test-GfsImageOpcache $image)) {
    if ($needImage) { Stop-GfsDeploy 'The freshly built image does not hold the intended OPcache configuration (see above).' }
    if (-not $Apply) {
        Write-Host '[dry-run] the image would be rebuilt now (it does not hold the current docker/php/opcache.ini)' -ForegroundColor DarkCyan
    } else {
        Invoke-GfsImageBuild
        if (-not (Test-GfsImageOpcache (Get-GfsComposeAppImage))) { Stop-GfsDeploy 'The rebuilt image still does not hold the intended OPcache configuration.' }
    }
}
Test-GfsComposeOpcache

# ---------------------------------------------------------------- 7. migrations (approved only)
if ($ApproveMigrations) {
    if ($Apply) {
        $ms = Invoke-GfsRead @('docker', 'compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate:status') 120
        if ($ms.Code -ne 0) { Stop-GfsDeploy 'migrate:status failed after the code update.' }
        $pending = @($ms.Out -split "`n" | Where-Object { $_ -match 'Pending' } | ForEach-Object { $_.Trim() })
        if ($pending.Count -gt 0) {
            Write-Host "Pending app-database migrations ($($pending.Count)):" -ForegroundColor Yellow
            $pending | ForEach-Object { Write-Host "  $_" }
            # CLI with the new code on disk, while the site is in maintenance mode.
            $script:GfsFilesChanged = $true
            Invoke-GfsStep 'Run approved app-database migrations' 'docker' @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'migrate', '--force') 1800 | Out-Null
        }
    } else {
        Write-Host '[dry-run] would run approved migrations: docker compose exec -T gfs_app php artisan migrate --force' -ForegroundColor DarkCyan
    }
}

# ---------------------------------------------------------------- 8-10. caches, PHP-FPM restart, nginx, probes, open
if ($RecreateNginx) {
    # Tests the NEW mounts and default.conf in a throw-away container before the real one is replaced.
    Invoke-GfsStep 'Test the new nginx configuration' 'docker' @('compose', 'run', '--rm', '--no-deps', '-T', 'gfs_nginx', 'nginx', '-t') 300 | Out-Null
}
$services = @('gfs_app')
if ($RecreateMysql) { $services += 'gfs_mysql' }
if ($RecreateNginx) { $services += 'gfs_nginx' }
Invoke-GfsActivate $services $AppUrl -RemoveCaches:$SkipLaravelCaches

# ---------------------------------------------------------------- 11. verification
if ($Apply) {
    $fails = Test-GfsDeployed $AppUrl
    if (-not $ConfigOnly) { Write-Host "Rollback point: $oldHead - scripts\deploy-rollback.ps1 -To $oldHead (docs/report-cache.md, 'Secure rollback')." -ForegroundColor DarkGray }
    if ($fails -gt 0) { Write-Host "$fails verification check(s) FAILED." -ForegroundColor Red; exit 1 }
    Write-Host 'Deployment finished and verified.' -ForegroundColor Green
} else {
    Write-Host ''
    Write-Host 'Dry run complete: nothing was changed. Rerun with -Apply to execute the steps above.' -ForegroundColor Green
}
exit 0
