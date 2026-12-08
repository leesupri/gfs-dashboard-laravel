<#
.SYNOPSIS
    Cross-process / cross-container integration test of the report cache (Phase 2.3).

.DESCRIPTION
    Runs tests/Integration/cache-worker.php as two independent workers, A and B, at the same time:
      -Mode Local   two PHP processes on this machine, sharing a disposable SQLite file in
                    storage/framework/testing (cross-PROCESS, not cross-container).
      -Mode Docker  A in gfs_app and B in gfs_scheduler of the ISOLATED Compose project "gfs_it"
                    (docker-compose.integration.yml): its own containers, network, empty MySQL
                    database and volume, no published ports. The production containers, the
                    production volume, Quinos and Zabbix are not touched. Docker mode also checks
                    the built image (PHP, extensions, OPcache, php-fpm -t, FPM env expansion,
                    no .env/.git/dumps inside, file owners) and the scheduler loop in the image,
                    restarts gfs_app mid-calculation, and removes the gfs_it project afterwards
                    (unless -KeepEnvironment).

    Reports are fake (they sleep); Quinos is never contacted. Exit code 1 if any check FAILs.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\test-cache-integration.ps1                # Local
    powershell -ExecutionPolicy Bypass -File scripts\test-cache-integration.ps1 -Mode Docker   # on the Docker host
#>
[CmdletBinding()]
param(
    [ValidateSet('Local', 'Docker')][string]$Mode = 'Local',
    [switch]$KeepEnvironment,
    [switch]$SkipSchedulerLoop
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root
$Run = 'r' + (Get-Date -Format 'yyyyMMddHHmmss')
$Tmp = Join-Path $Root "storage\framework\testing\gfs-it-$Run-out"
New-Item -ItemType Directory -Force -Path $Tmp | Out-Null
$ComposeArgs = @('compose', '-p', 'gfs_it', '-f', 'docker-compose.yml', '-f', 'docker-compose.integration.yml')
$Password = $null

function Assert-It([string]$Name, [bool]$Ok, [string]$Detail) {
    Add-GfsCheck $Name $(if ($Ok) { 'PASS' } else { 'FAIL' }) $Detail
}

function Invoke-Compose([string[]]$Arguments, [int]$TimeoutSeconds = 600) {
    return Invoke-GfsNative -File 'docker' -Arguments ($ComposeArgs + $Arguments) -WorkingDirectory $Root -TimeoutSeconds $TimeoutSeconds
}

function Start-Worker {
    param([string]$Role, [string]$Action, [string[]]$More = @(), [hashtable]$WorkerEnv = @{})
    $workerArgs = @('tests/Integration/cache-worker.php', $Action, "run=$Run") + $More
    if ($Mode -eq 'Local') {
        $file = 'php'; $all = $workerArgs
    } else {
        $svc = $(if ($Role -eq 'A') { 'gfs_app' } else { 'gfs_scheduler' })
        $envs = @{ GFS_IT_DB_DRIVER = 'mysql'; GFS_IT_DB_HOST = 'gfs_mysql'; GFS_IT_DB_DATABASE = 'gfs_it_cache'; GFS_IT_DB_USERNAME = 'gfs_it'; GFS_IT_DB_PASSWORD = $Password }
        foreach ($k in $WorkerEnv.Keys) { $envs[$k] = $WorkerEnv[$k] }
        $flags = @(); foreach ($k in $envs.Keys) { $flags += '-e'; $flags += "$k=$($envs[$k])" }
        $file = 'docker'; $all = $ComposeArgs + @('exec', '-T') + $flags + @($svc, 'php') + $workerArgs
    }
    $id = [guid]::NewGuid().ToString('N').Substring(0, 8)
    $out = Join-Path $Tmp "$Role-$Action-$id.out"; $err = Join-Path $Tmp "$Role-$Action-$id.err"
    $argLine = ($all | ForEach-Object { ConvertTo-GfsArgument $_ }) -join ' '
    if (Test-GfsForbidden "$file $argLine") { throw "Refused: $file $Action" }
    $saved = @{}
    if ($Mode -eq 'Local') {
        foreach ($k in $WorkerEnv.Keys) { $saved[$k] = [Environment]::GetEnvironmentVariable($k); [Environment]::SetEnvironmentVariable($k, [string]$WorkerEnv[$k]) }
    }
    try {
        $p = Start-Process -FilePath $file -ArgumentList $argLine -NoNewWindow -PassThru -RedirectStandardOutput $out -RedirectStandardError $err -WorkingDirectory $Root
    } finally {
        foreach ($k in $saved.Keys) { [Environment]::SetEnvironmentVariable($k, $saved[$k]) }
    }
    return @{ Process = $p; Out = $out; Err = $err; Role = $Role; Action = $Action }
}

function Wait-Worker($Worker, [int]$TimeoutSeconds = 240) {
    if (-not $Worker.Process.WaitForExit($TimeoutSeconds * 1000)) {
        try { $Worker.Process.Kill() } catch { }
        Write-Host "  worker $($Worker.Role) $($Worker.Action) timed out" -ForegroundColor DarkYellow
        return $null
    }
    $line = Get-Content -Path $Worker.Out -ErrorAction SilentlyContinue | Where-Object { $_.Trim().StartsWith('{') } | Select-Object -Last 1
    if (-not $line) {
        $e = Get-Content -Path $Worker.Err -Raw -ErrorAction SilentlyContinue
        Write-Host "  worker $($Worker.Role) $($Worker.Action) gave no JSON: $e" -ForegroundColor DarkYellow
        return $null
    }
    return ($line | ConvertFrom-Json)
}

function Invoke-Worker {
    param([string]$Role, [string]$Action, [string[]]$More = @(), [hashtable]$WorkerEnv = @{})
    return Wait-Worker (Start-Worker -Role $Role -Action $Action -More $More -WorkerEnv $WorkerEnv)
}

function Get-Prop($Object, [string]$Name) {
    if ($null -eq $Object) { return $null }
    $p = $Object.PSObject.Properties[$Name]
    return $(if ($p) { $p.Value } else { $null })
}

Write-Host "Report cache integration test - mode $Mode - run $Run" -ForegroundColor Cyan
Write-Host ''

# =========================================================================== Docker preparation
if ($Mode -eq 'Docker') {
    if (-not (Test-GfsDocker)) {
        Add-GfsCheck 'Docker integration' 'NOT VERIFIED' 'Docker is not available; nothing was run.'
        exit 1
    }
    $ver = (Invoke-GfsNative -File 'docker' -Arguments @('compose', 'version', '--short') -TimeoutSeconds 30).Out.Trim().TrimStart('v')
    $parsed = $null
    if (-not [version]::TryParse(($ver -replace '[^0-9.].*$', ''), [ref]$parsed) -or $parsed -lt [version]'2.24.0') {
        Add-GfsCheck 'Compose version' 'FAIL' "Compose $ver; the isolated project needs 2.24+ (!reset). Nothing was started."
        exit 1
    }
    $chars = [char[]]'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'
    $Password = -join (1..24 | ForEach-Object { $chars[(Get-Random -Maximum $chars.Length)] })
    $env:GFS_IT_DB_PASSWORD = $Password

    $b = Invoke-Compose @('build', 'gfs_app', 'gfs_scheduler') 3600
    Assert-It 'Image build (gfs_it)' ($b.Code -eq 0) $(if ($b.Code -eq 0) { 'built from the current Dockerfile' } else { 'build failed: ' + ($b.Err -split "`n" | Select-Object -Last 3) -join ' ' })
    if ($b.Code -ne 0) { exit 1 }

    # ---- image contents and PHP runtime (throw-away containers, no network)
    $img = 'gfs_it-gfs_app'
    $probe = @'
cd /var/www/html
for f in .env .env.production .git backups node_modules auth.json; do [ -e "$f" ] && echo "PRESENT $f"; done
ls *.sql *.sql.gz 2>/dev/null | sed 's/^/PRESENT /'
echo "PHP $(php -r 'echo PHP_VERSION;')"
php -m | tr 'A-Z' 'a-z' | tr -d '\r' | sed 's/^/EXT /'
echo "OWNER storage=$(stat -c %U storage) cache=$(stat -c %U bootstrap/cache)"
php-fpm -t >/dev/null 2>&1 && echo "FPMTEST ok" || echo "FPMTEST fail"
echo "FPM_DEFAULT $(php-fpm -tt 2>&1 | grep -o 'pm.max_children = [0-9]*' | head -1)"
echo "FPM_ENV3 $(PHP_FPM_MAX_CHILDREN=3 php-fpm -tt 2>&1 | grep -o 'pm.max_children = [0-9]*' | head -1)"
echo "FPM_STATUS $(php-fpm -tt 2>&1 | grep -o 'pm.status_path = [^ ]*' | head -1)"
composer check-platform-reqs --no-dev --no-interaction >/dev/null 2>&1 && echo "PLATFORM ok" || echo "PLATFORM fail"
'@
    $r = Invoke-GfsNative -File 'docker' -Arguments @('run', '--rm', '--network', 'none', '--entrypoint', 'sh', $img, '-c', $probe) -TimeoutSeconds 300
    $o = $r.Out
    $present = @($o -split "`n" | Where-Object { $_ -like 'PRESENT *' } | ForEach-Object { $_.Substring(8).Trim() })
    Assert-It 'Image has no .env/.git/dumps/node_modules' ($present.Count -eq 0) $(if ($present.Count) { 'found: ' + ($present -join ', ') } else { 'none present' })
    $phpv = ([regex]::Match($o, 'PHP (\S+)')).Groups[1].Value
    Assert-It 'PHP version' ($phpv -like '8.4.*') "PHP $phpv in the image"
    $exts = @($o -split "`n" | Where-Object { $_ -like 'EXT *' } | ForEach-Object { $_.Substring(4).Trim() })
    $need = @('pdo_mysql', 'mbstring', 'zip', 'bcmath', 'gd', 'zend opcache', 'ctype', 'dom', 'fileinfo', 'iconv', 'simplexml', 'xml', 'xmlreader', 'xmlwriter', 'zlib', 'openssl', 'tokenizer', 'session')
    $missing = @($need | Where-Object { $exts -notcontains $_ })
    Assert-It 'Required PHP extensions incl. OPcache' ($missing.Count -eq 0) $(if ($missing.Count) { 'missing: ' + ($missing -join ', ') } else { "$($need.Count) required extensions present" })
    Assert-It 'composer check-platform-reqs (no-dev)' ($o -match 'PLATFORM ok') 'composer.lock vs the image PHP'
    Assert-It 'php-fpm -t in the image' ($o -match 'FPMTEST ok') 'configuration test of the real image'
    Assert-It 'FPM env expansion' (($o -match 'FPM_DEFAULT pm.max_children = 5') -and ($o -match 'FPM_ENV3 pm.max_children = 3')) ((($o -split "`n") | Where-Object { $_ -like 'FPM_*' }) -join '; ')
    Assert-It 'FPM status page configured' ($o -match 'FPM_STATUS pm.status_path = /fpm-status') 'pm.status_path'
    Assert-It 'Writable storage owned by www-data' ($o -match 'OWNER storage=www-data cache=www-data') ((($o -split "`n") | Where-Object { $_ -like 'OWNER*' }) -join '')
    $hist = (Invoke-GfsNative -File 'docker' -Arguments @('history', '--no-trunc', '--format', '{{.CreatedBy}}', $img) -TimeoutSeconds 60).Out
    Assert-It 'No secrets in build history' ($hist -notmatch '(?i)(password|secret|app_key)\s*=') 'docker history (names only checked)'

    if (-not $SkipSchedulerLoop) {
        $sl = Invoke-GfsNative -File 'docker' -Arguments @('run', '--rm', '--network', 'none', '-v', "${Root}:/var/www/html:ro", '--entrypoint', 'sh', 'gfs_it-gfs_scheduler', '/var/www/html/tests/Integration/scheduler-loop-test.sh', '190') -TimeoutSeconds 400
        foreach ($l in ($sl.Out -split "`n" | Where-Object { $_ -match '^(PASS|FAIL) ' })) {
            Add-GfsCheck ('Scheduler loop in image: ' + $l.Substring(5).Trim()) $(if ($l -like 'PASS*') { 'PASS' } else { 'FAIL' }) 'docker/php/scheduler.sh with a stub php'
        }
    }

    # ---- vendor/ for a separate clean clone (the containers use the bind-mounted folder's vendor/,
    # not the image's). Only when it is missing, and only inside this folder.
    if (-not (Test-Path (Join-Path $Root 'vendor\autoload.php'))) {
        $ci = Invoke-Compose @('run', '--rm', '--no-deps', '-T', 'gfs_app', 'composer', 'install', '--no-dev', '--no-interaction', '--optimize-autoloader') 1800
        Assert-It 'vendor/ installed for this clone' ($ci.Code -eq 0) 'composer install --no-dev in the gfs_it image (this folder only)'
        if ($ci.Code -ne 0) { exit 1 }
    }

    # ---- isolated stack
    $u = Invoke-Compose @('up', '-d', 'gfs_mysql', 'gfs_app', 'gfs_scheduler') 600
    Assert-It 'Isolated stack started' ($u.Code -eq 0) 'project gfs_it (no published ports)'
    if ($u.Code -ne 0) { exit 1 }
    $ready = $false
    for ($i = 0; $i -lt 60 -and -not $ready; $i++) {
        $ping = Invoke-Compose @('exec', '-T', 'gfs_mysql', 'mysqladmin', 'ping', '-h', '127.0.0.1', '--silent') 30
        $ready = $ping.Code -eq 0
        if (-not $ready) { Start-Sleep -Seconds 3 }
    }
    Assert-It 'Disposable MySQL ready' $ready 'gfs_it_cache on the isolated gfs_mysql'
    if (-not $ready) { exit 1 }
}

# =========================================================================== shared scenarios
$D = @{ shared = '2026-10-01'; dup = '2026-10-02'; bgA = '2026-10-03'; bgB = '2026-10-04'; fgA = '2026-10-05'; fgB = '2026-10-06'; crash = '2026-10-10' }

$s = Invoke-Worker A 'setup'
Assert-It 'Disposable app DB migrated' ([bool](Get-Prop $s 'tables')) "driver $(Get-Prop $s 'driver')"
if (-not (Get-Prop $s 'tables')) { exit 1 }

# 1. shared entries
$a = Invoke-Worker A 'fetch' @('report=it-light', "date=$($D.shared)")
$bb = Invoke-Worker B 'fetch' @('report=it-light', "date=$($D.shared)")
Assert-It 'Entry written by A is served to B' ((Get-Prop $a 'state') -eq 'computed' -and (Get-Prop $bb 'state') -eq 'fresh' -and (Get-Prop $bb 'by') -eq (Get-Prop $a 'by') -and (Get-Prop $bb 'calls_for_date') -eq 1) "A=$(Get-Prop $a 'state') B=$(Get-Prop $bb 'state') calcs=$(Get-Prop $bb 'calls_for_date')"

# 2. same entry at the same time: one calculation
$wa = Start-Worker A 'fetch' @('report=it-heavy', "date=$($D.dup)") @{ GFS_IT_SLEEP = '6' }
Start-Sleep -Seconds 2
$wb = Start-Worker B 'fetch' @('report=it-heavy', "date=$($D.dup)") @{ GFS_IT_SLEEP = '6' }
$a = Wait-Worker $wa; $bb = Wait-Worker $wb
$c = Invoke-Worker B 'inspect' @('report=it-heavy', "date=$($D.dup)")
Assert-It 'No duplicate calculation of one entry' ((Get-Prop $c 'calls_for_date') -eq 1 -and (Get-Prop $a 'state') -eq 'computed') "A=$(Get-Prop $a 'state') B=$(Get-Prop $bb 'state') calcs=$(Get-Prop $c 'calls_for_date')"

# 3. global background slot is shared
$wa = Start-Worker A 'refresh' @('report=it-heavy', "date=$($D.bgA)", 'trigger=schedule') @{ GFS_IT_SLEEP = '6' }
Start-Sleep -Seconds 2
$bb = Invoke-Worker B 'refresh' @('report=it-light', "date=$($D.bgB)", 'trigger=schedule')
$a = Wait-Worker $wa
Assert-It 'Global background slot shared (limit 1)' ((Get-Prop $a 'state') -eq 'computed' -and (Get-Prop $bb 'state') -eq 'skipped' -and (Get-Prop $bb 'calls_for_date') -eq 0) "A=$(Get-Prop $a 'state') B=$(Get-Prop $bb 'state'): $(Get-Prop $bb 'reason')"

# 4. foreground heavy slots are shared
$fg = @('limit.foreground_heavy_slots=1', 'limit.foreground_wait_seconds=2')
$wa = Start-Worker A 'fetch' (@('report=it-heavy', "date=$($D.fgA)") + $fg) @{ GFS_IT_SLEEP = '8' }
Start-Sleep -Seconds 2
$bb = Invoke-Worker B 'fetch' (@('report=it-heavy', "date=$($D.fgB)") + $fg)
$a = Wait-Worker $wa
$b2 = Invoke-Worker B 'fetch' (@('report=it-heavy', "date=$($D.fgB)") + $fg)
Assert-It 'Foreground heavy slot shared (limit 1)' ((Get-Prop $bb 'state') -eq 'exception:busy' -and (Get-Prop $bb 'calls_for_date') -eq 0 -and (Get-Prop $b2 'state') -eq 'computed') "B while A ran: $(Get-Prop $bb 'state'); B afterwards: $(Get-Prop $b2 'state')"

# 5. heartbeat
$null = Invoke-Worker B 'heartbeat-write'
$h = Invoke-Worker A 'heartbeat-read'
Assert-It 'Scheduler heartbeat shared' ((Get-Prop $h 'state') -eq 'ok' -and (Get-Prop $h 'command') -eq 'it:heartbeat') "A sees $(Get-Prop $h 'state') ($(Get-Prop $h 'command'))"

# 6. invalidation
$f = Invoke-Worker B 'forget' @('report=it-light', "date=$($D.shared)")
$i = Invoke-Worker A 'inspect' @('report=it-light', "date=$($D.shared)")
$a = Invoke-Worker A 'fetch' @('report=it-light', "date=$($D.shared)")
Assert-It 'Invalidation by B seen by A' ((Get-Prop $f 'removed') -eq $true -and (Get-Prop $i 'state') -ne 'fresh' -and (Get-Prop $a 'state') -eq 'computed' -and (Get-Prop $a 'calls_for_date') -eq 2) "after forget A saw '$(Get-Prop $i 'state')', then $(Get-Prop $a 'state')"

# 7. budget enforced across processes (16 MB, ~3 MB entries)
$bud = @('limit.budget_mb=16', 'limit.max_payload_kb=4096')
foreach ($n in 1..6) {
    $role = $(if ($n % 2) { 'A' } else { 'B' })
    $null = Invoke-Worker $role 'fetch' (@('report=it-light', ('date=2026-09-0' + $n)) + $bud) @{ GFS_IT_PAD_KB = '3000' }
}
$ua = Invoke-Worker A 'budget' $bud; $ub = Invoke-Worker B 'budget' $bud
$lim = 16MB
Assert-It 'Budget enforced across processes' ((Get-Prop $ua 'bytes') -le $lim -and (Get-Prop $ub 'bytes') -eq (Get-Prop $ua 'bytes') -and (Get-Prop $ua 'entries') -lt 6) ("{0:N1} MB in {1} entries (budget 16 MB), same view in A and B" -f ((Get-Prop $ua 'bytes') / 1MB), (Get-Prop $ua 'entries'))

# 8. adaptive classification from shared history
foreach ($n in 1..3) { $null = Invoke-Worker A 'fetch' @('report=it-adaptive', ('date=2026-08-0' + $n)) @{ GFS_IT_SLEEP = '1.3' } }
$cl = Invoke-Worker B 'classify' @('report=it-adaptive')
Assert-It 'Adaptive class shared (light -> moderate)' ((Get-Prop $cl 'effective') -eq 'moderate' -and (Get-Prop $cl 'samples') -ge 3) "B: configured $(Get-Prop $cl 'configured'), effective $(Get-Prop $cl 'effective'), typical $(Get-Prop $cl 'typical_ms') ms, $(Get-Prop $cl 'samples') samples"

# 9. process killed mid-calculation (Local) / container restarted (Docker); expired lock
$wa = Start-Worker A 'fetch' @('report=it-heavy', "date=$($D.crash)", 'limit.lock_seconds=60') @{ GFS_IT_SLEEP = '300' }
Start-Sleep -Seconds 4
if ($Mode -eq 'Local') {
    Stop-Process -Id $wa.Process.Id -Force
    $how = 'process killed'
} else {
    $rs = Invoke-Compose @('restart', 'gfs_app') 180
    try { $wa.Process.Kill() } catch { }
    $how = "gfs_app restarted (exit $($rs.Code))"
}
$g = Invoke-Worker B 'gate'
$x1 = Invoke-Worker B 'fetch' @('report=it-heavy', "date=$($D.crash)", 'limit.lock_seconds=60', 'limit.lock_wait_seconds=2')
Assert-It "After crash ($how): no duplicate" ((Get-Prop $x1 'state') -like 'exception:*' -and (Get-Prop $x1 'calls_for_date') -eq 1) "B got $(Get-Prop $x1 'state'); markers running: $(Get-Prop $g 'running')"
Write-Host '  waiting 65 s for the 60 s calculation lock to expire...' -ForegroundColor DarkGray
Start-Sleep -Seconds 65
$x2 = Invoke-Worker B 'fetch' @('report=it-heavy', "date=$($D.crash)", 'limit.lock_seconds=60', 'limit.lock_wait_seconds=2')
Assert-It 'Expired lock + query still running: no duplicate' ((Get-Prop $x2 'state') -like 'exception:*' -and (Get-Prop $x2 'calls_for_date') -eq 1) "B got $(Get-Prop $x2 'state')"
$null = Invoke-Worker B 'end-others'
$x3 = Invoke-Worker B 'fetch' @('report=it-heavy', "date=$($D.crash)", 'limit.lock_seconds=60', 'limit.lock_wait_seconds=2')
Assert-It 'Recovery once the query has ended' ((Get-Prop $x3 'state') -in @('computed', 'live') -and (Get-Prop $x3 'calls_for_date') -eq 2) "B got $(Get-Prop $x3 'state')"
if ($Mode -eq 'Docker') {
    $alive = Invoke-Compose @('exec', '-T', 'gfs_app', 'php', '-r', 'echo "ok";') 60
    Assert-It 'gfs_app serves PHP after restart' ($alive.Out -match 'ok') 'php in the restarted container'
}

# =========================================================================== cleanup
$null = Invoke-Worker A 'cleanup'
Remove-Item -Recurse -Force -Path $Tmp -ErrorAction SilentlyContinue
if ($Mode -eq 'Docker' -and -not $KeepEnvironment) {
    $d = Invoke-GfsNative -File 'docker' -Arguments ($ComposeArgs + @('down', '-v', '--remove-orphans')) -WorkingDirectory $Root -TimeoutSeconds 300
    Add-GfsCheck 'Isolated project removed' $(if ($d.Code -eq 0) { 'PASS' } else { 'WARN' }) 'docker compose -p gfs_it ... down -v (only the gfs_it project and its volume)'
    Remove-Item Env:\GFS_IT_DB_PASSWORD -ErrorAction SilentlyContinue
}

Write-Host ''
$fails = Get-GfsFailCount
Write-Host ("{0} checks, {1} failed" -f $script:GfsChecks.Count, $fails) -ForegroundColor $(if ($fails) { 'Red' } else { 'Green' })
exit $(if ($fails) { 1 } else { 0 })
