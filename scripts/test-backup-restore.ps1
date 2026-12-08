<#
.SYNOPSIS
    Proves that an app-database backup can actually be restored (Phase 2.3). Run it on the Docker host.

.DESCRIPTION
    A backup file on disk is not proof of a working restore, so this script restores it into a
    DISPOSABLE MySQL container and compares the result:

      1. Validates the file: size, "Dump completed" trailer, CREATE TABLE count.
      2. Starts a throw-away container from the same image as gfs_mysql (docker-compose.yml):
         name gfs_restore_test_<time>, --network none, data on tmpfs (no volume is created),
         random root password generated here and never printed.
      3. Imports the dump into database restore_check and waits for MySQL's own completion.
      4. Compares: table names with the live app DB (read-only query in gfs_mysql), and the row
         count of `migrations` (stable). Other tables' row counts are listed for information
         (the live DB keeps changing after the backup).
      5. Removes ONLY that container (docker rm -f <its name>); its tmpfs data disappears with it.

    Never touches gfs_mysql's data or volume, never runs prune, never connects to Quinos.

.PARAMETER Backup
    The .sql file to test. Default: the newest backups\db_gfs_dashboard-*.sql.
.PARAMETER KeepContainer
    Leave the test container running for manual inspection (remove it yourself afterwards with
    docker rm -f <name>; the name is printed).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\test-backup-restore.ps1
    powershell -ExecutionPolicy Bypass -File scripts\test-backup-restore.ps1 -Backup backups\db_gfs_dashboard-20261208-140000.sql
#>
[CmdletBinding()]
param(
    [string]$Backup = '',
    [switch]$KeepContainer,
    [int]$StartTimeoutSeconds = 180
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root
Write-Host "GFS backup restore test - $Root" -ForegroundColor Cyan
Write-Host ''

if (-not (Test-GfsDocker)) { Stop-GfsDeploy 'Docker is not available: restore NOT VERIFIED.' }

# ---------------------------------------------------------------- 1. the file
if (-not $Backup) {
    $newest = Get-ChildItem (Join-Path $Root 'backups') -Filter 'db_gfs_dashboard-*.sql' -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    if (-not $newest) { Stop-GfsDeploy 'No backups\db_gfs_dashboard-*.sql found. Take one with deploy-update.ps1 -Apply (or pass -Backup).' }
    $Backup = $newest.FullName
}
$Backup = (Resolve-Path $Backup).Path
$size = (Get-Item $Backup).Length
$trailer = [string](Get-Content -Path $Backup -Tail 1) -match 'Dump completed'
$creates = @(Select-String -Path $Backup -Pattern '^CREATE TABLE `([^`]+)`' | ForEach-Object { $_.Matches[0].Groups[1].Value })
if ($size -lt 1024 -or -not $trailer -or $creates.Count -eq 0) {
    Add-GfsCheck 'Backup file' 'FAIL' ("{0}: {1:N0} bytes, trailer {2}, {3} CREATE TABLE" -f (Split-Path -Leaf $Backup), $size, $trailer, $creates.Count)
    exit 1
}
Add-GfsCheck 'Backup file' 'PASS' ("{0}: {1:N1} MB, trailer ok, {2} tables" -f (Split-Path -Leaf $Backup), ($size / 1MB), $creates.Count)

# ---------------------------------------------------------------- 2. disposable container
$compose = Get-Content -Raw (Join-Path $Root 'docker-compose.yml')
$image = $(if ($compose -match '(?m)^\s*image:\s*(mysql:\S+)') { $Matches[1] } else { 'mysql:8.0' })
$name = 'gfs_restore_test_' + (Get-Date -Format 'yyyyMMddHHmmss')
$bytes = New-Object byte[] 24; [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$pw = ([Convert]::ToBase64String($bytes) -replace '[^A-Za-z0-9]', 'x')

function Invoke-InTest([string[]]$Cmd, [int]$Timeout = 120) {
    # MYSQL_PWD is passed by NAME only (-e MYSQL_PWD): the value comes from this process's
    # environment, so it is not on any command line.
    return Invoke-GfsNative -File 'docker' -Arguments (@('exec', '-e', 'MYSQL_PWD', $name) + $Cmd) -WorkingDirectory $Root -TimeoutSeconds $Timeout
}

$env:MYSQL_ROOT_PASSWORD = $pw; $env:MYSQL_PWD = $pw
try {
    $run = Invoke-GfsNative -File 'docker' -Arguments @('run', '-d', '--name', $name, '--network', 'none',
        '--tmpfs', '/var/lib/mysql:rw,size=4g', '-e', 'MYSQL_ROOT_PASSWORD', '-e', 'MYSQL_DATABASE=restore_check',
        '--label', 'gfs.purpose=restore-test', $image) -WorkingDirectory $Root -TimeoutSeconds 600
    if ($run.Code -ne 0) { Add-GfsCheck 'Test container' 'FAIL' "docker run failed (exit $($run.Code))."; exit 1 }
    Add-GfsCheck 'Test container' 'PASS' "$name from $image (no network, tmpfs data)"

    # The image's entrypoint first runs a temporary server (port: 0) to initialise; the real one
    # logs "ready for connections ... port: 3306".
    $deadline = (Get-Date).AddSeconds($StartTimeoutSeconds); $ready = $false
    while ((Get-Date) -lt $deadline) {
        $logs = Invoke-GfsNative -File 'docker' -Arguments @('logs', $name) -WorkingDirectory $Root -TimeoutSeconds 30
        if (($logs.Out + $logs.Err) -match 'ready for connections.*port: 3306') { $ready = $true; break }
        Start-Sleep -Seconds 3
    }
    if (-not $ready) { Add-GfsCheck 'Test server start' 'FAIL' "Not ready within $StartTimeoutSeconds s."; exit 1 }

    # ---------------------------------------------------------------- 3. import
    $cp = Invoke-GfsNative -File 'docker' -Arguments @('cp', $Backup, "${name}:/tmp/restore.sql") -WorkingDirectory $Root -TimeoutSeconds 600
    if ($cp.Code -ne 0) { Add-GfsCheck 'Restore' 'FAIL' 'docker cp of the backup failed.'; exit 1 }
    $t0 = Get-Date
    $imp = Invoke-InTest @('sh', '-c', 'mysql -uroot restore_check < /tmp/restore.sql') 3600
    $secs = [int]((Get-Date) - $t0).TotalSeconds
    if ($imp.Code -ne 0) {
        $err = ($imp.Err -split "`n" | Where-Object { $_ -match 'ERROR' } | Select-Object -First 1)
        Add-GfsCheck 'Restore' 'FAIL' ("mysql import failed (exit $($imp.Code)) " + $err)
        exit 1
    }
    Add-GfsCheck 'Restore' 'PASS' "Imported in $secs s."

    # ---------------------------------------------------------------- 4. compare
    $q = "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='restore_check' AND TABLE_TYPE='BASE TABLE' ORDER BY 1"
    $restored = @((Invoke-InTest @('mysql', '-uroot', '-N', '-B', '-e', $q)).Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    $liveSql = 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -N -B -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ''BASE TABLE'' ORDER BY 1" "$MYSQL_DATABASE"'
    $liveR = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', 'gfs_mysql', 'sh', '-c', $liveSql) -WorkingDirectory $Root -TimeoutSeconds 60
    $live = @($liveR.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })

    $missingFromRestore = @($creates | Where-Object { $restored -notcontains $_ })
    Add-GfsCheck 'Tables restored' $(if ($missingFromRestore.Count -eq 0 -and $restored.Count -eq $creates.Count) { 'PASS' } else { 'FAIL' }) ("{0} of {1} tables from the file{2}" -f $restored.Count, $creates.Count, $(if ($missingFromRestore) { '; missing: ' + ($missingFromRestore -join ', ') } else { '' }))
    if ($liveR.Code -ne 0 -or $live.Count -eq 0) {
        Add-GfsCheck 'Tables vs live app DB' 'NOT VERIFIED' 'gfs_mysql not reachable for the read-only comparison.'
    } else {
        $onlyLive = @($live | Where-Object { $restored -notcontains $_ }); $onlyBackup = @($restored | Where-Object { $live -notcontains $_ })
        $st = $(if ($onlyLive.Count -eq 0 -and $onlyBackup.Count -eq 0) { 'PASS' } else { 'WARN' })
        Add-GfsCheck 'Tables vs live app DB' $st ("{0} live / {1} restored{2}{3}" -f $live.Count, $restored.Count, $(if ($onlyLive) { '; only live: ' + ($onlyLive -join ', ') } else { '' }), $(if ($onlyBackup) { '; only in backup: ' + ($onlyBackup -join ', ') } else { '' }))
    }

    $migR = (Invoke-InTest @('mysql', '-uroot', '-N', '-B', '-e', 'SELECT COUNT(*) FROM restore_check.migrations')).Out.Trim()
    $migLiveSql = 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -N -B -e "SELECT COUNT(*) FROM migrations" "$MYSQL_DATABASE"'
    $migL = (Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', 'gfs_mysql', 'sh', '-c', $migLiveSql) -WorkingDirectory $Root -TimeoutSeconds 60).Out.Trim()
    if (-not $migL) { Add-GfsCheck 'Migrations rows' 'NOT VERIFIED' "restored $migR; live not readable" }
    else { Add-GfsCheck 'Migrations rows' $(if ($migR -eq $migL -and [int]$migR -gt 0) { 'PASS' } else { 'WARN' }) "restored $migR / live $migL" }

    $rows = (Invoke-InTest @('mysql', '-uroot', '-N', '-B', '-e', "SELECT CONCAT(TABLE_NAME, '=', TABLE_ROWS) FROM information_schema.TABLES WHERE TABLE_SCHEMA='restore_check' AND TABLE_TYPE='BASE TABLE' ORDER BY 1")).Out
    Write-Host ('Approximate restored row counts (information only): ' + (($rows -split "`n" | Where-Object { $_.Trim() }) -join ', ')) -ForegroundColor DarkGray
} finally {
    Remove-Item Env:\MYSQL_ROOT_PASSWORD, Env:\MYSQL_PWD -ErrorAction SilentlyContinue
    if ($KeepContainer) {
        Write-Host "Container kept: $name (remove it with: docker rm -f $name)" -ForegroundColor Yellow
    } else {
        $rm = Invoke-GfsNative -File 'docker' -Arguments @('rm', '-f', $name) -WorkingDirectory $Root -TimeoutSeconds 120
        if ($rm.Code -eq 0) { Write-Host "Test container $name removed (its tmpfs data with it)." -ForegroundColor DarkGray }
    }
}

Write-Host ''
$fails = Get-GfsFailCount
if ($fails -gt 0) { Write-Host "$fails check(s) FAILED: this backup is NOT proven restorable." -ForegroundColor Red; exit 1 }
Write-Host 'Restore verified in a disposable container. gfs_mysql and its volume were not touched.' -ForegroundColor Green
exit 0
