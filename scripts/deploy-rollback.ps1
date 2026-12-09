<#
.SYNOPSIS
    Security-safe rollback of the GFS Portal APPLICATION CODE (Phase 2.3). DRY RUN unless -Apply.

.DESCRIPTION
    Runs an earlier application version WITHOUT bringing back anything that was made secure later:

      kept from the current version (never rolled back)    taken from the earlier commit
      -------------------------------------------------    ------------------------------
      docker-compose*.yml, .dockerignore, .gitignore,      application code (app/, routes/,
      docker/ (Dockerfile, FPM pool, scheduler, nginx),    resources/, config/, database/, ...)
      scripts/, the protected .env (never touched), the
      gfs_mysql_data volume, rotated credentials

    So a rollback can never restore the old plain-text passwords, the LAN-wide MySQL port, an
    image with .env inside, or the old scheduler loop. Images are always REBUILT (with the current
    Dockerfile and .dockerignore) and tested with php-fpm -t before anything is recreated.

    Steps: checks (Docker, .env, clean tree, target is an ancestor of HEAD, target keeps the
    current Quinos connection settings - see below) -> app DB backup ->
    gfs_scheduler stopped once idle -> maintenance mode on -> git checkout --detach <target> ->
    current deployment files restored on top -> composer install if composer.lock differs ->
    npm ci + build -> image rebuild + php-fpm -t + OPcache ini check -> Laravel caches rebuilt for
    the earlier code as www-data (or removed with -SkipLaravelCaches) -> gfs_app recreated
    (PHP-FPM restart, empty OPcache), nginx reloaded, PHP-FPM probed and warmed up, /login checked
    through the maintenance bypass -> maintenance off -> gfs_scheduler started -> verification.
    gfs_mysql and its volume are untouched. No migration is run or rolled back. On a failure after
    the checkout the site stays in maintenance mode and the scheduler stays stopped (see
    deploy-update.ps1, "On failure").

    Quinos guard: the target commit's config/database.php is evaluated with the current .env in a
    throw-away gfs_app container (scripts/lib/quinos-compat.php). Unless it gives reports_mysql the
    same charset, collation, strict mode and prepare emulation as now (production Quinos is MySQL
    5.0 with latin1), or if that cannot be established, the rollback stops before anything changes.
    -Return goes back to the branch afterwards (git switch <branch>); then run deploy-update.ps1.

    Never run: git reset --hard, git clean, force push, history rewrite, down -v, prune, migrate:*.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -To 1a2b3c4            # dry run
    powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -To 1a2b3c4 -Apply
    powershell -ExecutionPolicy Bypass -File scripts\deploy-rollback.ps1 -Return -Apply
#>
[CmdletBinding()]
param(
    [string]$To,
    [switch]$Return,
    [string]$Branch = '',
    [switch]$Apply,
    [switch]$SkipBackup,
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
$Mode = $(if ($Apply) { 'APPLY' } else { 'DRY RUN' })

# Deployment configuration that always stays at the CURRENT (secure) version.
$Overlay = @('docker-compose.yml', 'docker-compose.resources.yml', 'docker-compose.integration.yml', '.dockerignore', '.gitignore', 'docker', 'scripts')
$StateFile = Join-Path $Root 'backups\rollback-state.txt'

Write-Host "GFS secure rollback - $Mode - $Root" -ForegroundColor Cyan
if (-not $Apply) { Write-Host 'Dry run: read-only checks run, every changing step is only printed. Add -Apply to execute.' -ForegroundColor DarkCyan }
Write-Host ''

# ======================================================================== -Return
if ($Return) {
    $state = @{}
    if (Test-Path $StateFile) {
        foreach ($l in Get-Content $StateFile) { if ($l -match '^(\w+)=(.*)$') { $state[$Matches[1]] = $Matches[2] } }
    }
    $target = $(if ($Branch) { $Branch } elseif ($state['branch']) { $state['branch'] } else { 'main' })
    $cur = (Invoke-GfsRead @('git', 'symbolic-ref', '--short', '-q', 'HEAD')).Out.Trim()
    if ($cur) { Stop-GfsDeploy "Not in a rollback: HEAD is on branch '$cur'." }
    # Only the restored deployment files may differ from the rolled-back commit.
    $changedPaths = @((Invoke-GfsRead @('git', 'status', '--porcelain', '--untracked-files=no')).Out -split "`n" | Where-Object { $_.Trim() } | ForEach-Object { $_.Substring(3).Trim() })
    $foreign = @($changedPaths | Where-Object { $p = $_; -not ($Overlay | Where-Object { $p -eq $_ -or $p.StartsWith("$_/") }) })
    if ($foreign.Count -gt 0) { Stop-GfsDeploy ('Other files changed during the rollback: ' + ($foreign -join ', ') + '. Commit or stash them yourself first.') }
    Invoke-GfsStep "Return to branch $target" 'git' @('switch', $target) | Out-Null
    if ($Apply) {
        $after = @((Invoke-GfsRead @('git', 'status', '--porcelain', '--untracked-files=no')).Out -split "`n" | Where-Object { $_.Trim() })
        Add-GfsCheck 'Back on branch' $(if ($after.Count -eq 0) { 'PASS' } else { 'WARN' }) "$target; tracked changes: $($after.Count)"
        Remove-Item $StateFile -ErrorAction SilentlyContinue
        Write-Host 'Now deploy the branch again: powershell -ExecutionPolicy Bypass -File scripts\deploy-update.ps1 -Apply -Rebuild' -ForegroundColor Green
    }
    exit 0
}

# ======================================================================== rollback
if (-not $To) { Stop-GfsDeploy 'Give the commit to roll back to: -To <commit> (see backups\deploy-*.txt, previous_commit=...).' }
$branchNow = (Invoke-GfsRead @('git', 'symbolic-ref', '--short', '-q', 'HEAD')).Out.Trim()
if (-not $branchNow) { Stop-GfsDeploy 'HEAD is already detached (a rollback is active). Use -Return -Apply first.' }
Assert-GfsBasics
$current = (Invoke-GfsRead @('git', 'rev-parse', 'HEAD')).Out.Trim()
$tv = Invoke-GfsRead @('git', 'rev-parse', '--verify', '--quiet', "$To^{commit}")
if ($tv.Code -ne 0) { Stop-GfsDeploy "Unknown commit '$To'." }
$target = $tv.Out.Trim()
if ($target -eq $current) { Stop-GfsDeploy 'The target is the current commit.' }
$anc = Invoke-GfsRead @('git', 'merge-base', '--is-ancestor', $target, $current)
if ($anc.Code -ne 0) { Stop-GfsDeploy 'The target is not an earlier commit of the current branch.' }
Add-GfsCheck 'Rollback target' 'PASS' "$($target.Substring(0, 10)) (from $($current.Substring(0, 10)) on $branchNow)"
# The target must keep the current Quinos connection settings (production: MySQL 5.0, latin1).
# Read-only, the same in dry-run mode, and before the backup, scheduler stop or maintenance mode.
Assert-GfsQuinosRollbackCompatible $target

$overlayNow = @($Overlay | Where-Object { (Invoke-GfsRead @('git', 'cat-file', '-e', "${current}:$_")).Code -eq 0 })
# Deployment files that only the OLD commit has (for example an old init script with a password):
# they would come back with the checkout, so they are removed from the working tree again.
$overlayOld = @((Invoke-GfsRead (@('git', 'diff', '--name-only', '--diff-filter=D', $target, $current, '--') + $Overlay)).Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
$composerDiffers = (Invoke-GfsRead @('git', 'diff', '--quiet', $target, $current, '--', 'composer.lock')).Code -ne 0
$migrationsRemoved = @((Invoke-GfsRead @('git', 'diff', '--name-only', '--diff-filter=A', $target, $current, '--', 'database/migrations')).Out -split "`n" | Where-Object { $_.Trim() })
if ($migrationsRemoved.Count -gt 0) {
    Add-GfsCheck 'Newer migrations' 'WARN' ("$($migrationsRemoved.Count) migration(s) added after the target stay applied (not rolled back). The older code must tolerate them; see docs 'Secure rollback'.")
}

if (-not $SkipBackup) { $null = Invoke-GfsBackup $Stamp "rollback_from=$current`r`nrollback_to=$target`r`nbranch=$branchNow" }
else { Add-GfsCheck 'App DB backup' 'WARN' 'skipped (-SkipBackup)' }

Stop-GfsScheduler $SchedulerIdleWaitSeconds
Enter-GfsMaintenance
if ($Apply) { $script:GfsFilesChanged = $true }

Invoke-GfsStep "Check out the earlier application code ($($target.Substring(0, 10)))" 'git' @('checkout', '--detach', $target) | Out-Null
$script:GfsRecoveryHint = "The earlier code is checked out but the containers were NOT recreated. Fix the cause and rerun, or go back: scripts\deploy-rollback.ps1 -Return -Apply"
Invoke-GfsStep 'Keep the current secure deployment files' 'git' (@('checkout', $current, '--') + $overlayNow) | Out-Null
if ($overlayOld.Count -gt 0) {
    Invoke-GfsStep 'Remove deployment files that only the earlier version had' 'git' (@('rm', '-q', '--') + $overlayOld) | Out-Null
}
if ($Apply) {
    if (-not (Test-Path (Join-Path $Root 'backups'))) { New-Item -ItemType Directory -Path (Join-Path $Root 'backups') | Out-Null }
    Set-Content -Path $StateFile -Value "branch=$branchNow`r`nfrom=$current`r`nto=$target`r`nat=$Stamp" -Encoding ASCII
    $compose = Get-Content -Raw (Join-Path $Root 'docker-compose.yml')
    $literal = [regex]::Matches($compose, '(?m)^\s*[A-Z_]*PASSWORD\s*:\s*(?!\$\{)(?!"")\S+')
    if ($literal.Count -gt 0) { Stop-GfsDeploy 'docker-compose.yml contains a literal password after the overlay. Containers were not touched; run -Return.' }
    Add-GfsCheck 'Secure deployment files kept' 'PASS' ($overlayNow -join ', ')
}

if ($composerDiffers) {
    Invoke-GfsStep 'composer install (composer.lock differs)' 'docker' @('compose', 'exec', '-T', 'gfs_app', 'composer', 'install', '--no-dev', '--optimize-autoloader', '--no-interaction') 1800 | Out-Null
}
if (-not $SkipAssets) { Invoke-GfsAssets }
Invoke-GfsImageBuild
if ($Apply -and -not (Test-GfsImageOpcache (Get-GfsComposeAppImage))) { Stop-GfsDeploy 'The rebuilt image does not hold the intended OPcache configuration (see above).' }
Test-GfsComposeOpcache
Invoke-GfsActivate @('gfs_app') $AppUrl -RemoveCaches:$SkipLaravelCaches

if ($Apply) {
    $fails = Test-GfsDeployed $AppUrl
    Write-Host "Rolled back to $target. Return later with: scripts\deploy-rollback.ps1 -Return -Apply" -ForegroundColor DarkGray
    if ($fails -gt 0) { Write-Host "$fails verification check(s) FAILED." -ForegroundColor Red; exit 1 }
    Write-Host 'Rollback finished and verified.' -ForegroundColor Green
} else {
    Write-Host ''
    Write-Host 'Dry run complete: nothing was changed.' -ForegroundColor Green
}
exit 0
