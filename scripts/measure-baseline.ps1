<#
.SYNOPSIS
    Read-only resource baseline for the GFS dashboard on the Docker host (Phase 2.3, pilot).

.DESCRIPTION
    Collects measurements only; changes nothing (no restart, no limit, no cache action, no load).
    Each sample appends one row to <OutDir>\baseline-<yyyyMMdd>.csv:

      host            CPU load %, available RAM / total RAM (MB), free disk on the project drive
      containers      CPU %, memory used MB and % of limit for gfs_app, gfs_nginx, gfs_mysql,
                      gfs_scheduler (docker stats --no-stream; Zabbix containers are not read)
      PHP-FPM         active / idle / total workers, max active, "max children reached" (since
                      FPM start), listen queue, slow requests (pm.status_path via gfs_nginx, local only)
      nginx           requests in the window, 4xx, 5xx, 502, 503, 504, response time p50/p95/max of
                      PHP requests (rt= in the gfs_timed log format; static /build/ files excluded)
      app DB          schema size MB, connected / running threads (gfs_mysql, read-only queries)
      report cache    entries, bytes, hit and miss ratio today, background / foreground running,
                      protection mode (reports:cache-status --json)
      docker disk     images / build cache / volumes size and reclaimable (docker system df)

    Quinos is never queried by this script (the cache status reads the app DB; its health ping
    is the same SELECT 1 the monitor already runs).

.PARAMETER Samples
    Number of samples (default 1). Use with -IntervalSeconds for a series, or schedule the script
    every 5 minutes with Task Scheduler (-Samples 1 -IntervalSeconds 300).
.PARAMETER IntervalSeconds
    Pause between samples, and the nginx log window of each sample (default 300).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\measure-baseline.ps1
    powershell -ExecutionPolicy Bypass -File scripts\measure-baseline.ps1 -Samples 12 -IntervalSeconds 300
#>
[CmdletBinding()]
param(
    [int]$Samples = 1,
    [int]$IntervalSeconds = 300,
    [string]$OutDir = 'C:\ProgramData\GFS\baseline'
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root
# Decimal points in the CSV regardless of the Windows region setting (id-ID uses commas).
[System.Threading.Thread]::CurrentThread.CurrentCulture = [System.Globalization.CultureInfo]::InvariantCulture
if (-not (Test-GfsDocker)) { Write-Host 'Docker is not available: no baseline taken.' -ForegroundColor Red; exit 1 }
if (-not (Test-Path $OutDir)) { New-Item -ItemType Directory -Path $OutDir -Force | Out-Null }
$Services = @('gfs_app', 'gfs_nginx', 'gfs_mysql', 'gfs_scheduler')

function Get-Read([string[]]$a, [int]$t = 60) { return Invoke-GfsNative -File 'docker' -Arguments $a -WorkingDirectory $Root -TimeoutSeconds $t }
function ConvertTo-Mb([string]$v) {
    if ($v -match '^\s*([\d.]+)\s*([KMGT]?i?B)') {
        $n = [double]$Matches[1]
        switch -regex ($Matches[2]) { '^K' { return [math]::Round($n / 1024, 1) } '^M' { return [math]::Round($n, 1) } '^G' { return [math]::Round($n * 1024, 1) } '^T' { return [math]::Round($n * 1048576, 1) } default { return [math]::Round($n / 1048576, 3) } }
    }
    return $null
}
function Get-Pct([double[]]$xs, [double]$p) {
    if (-not $xs -or $xs.Count -eq 0) { return $null }
    $s = @($xs | Sort-Object); $i = [math]::Ceiling($p / 100 * $s.Count) - 1
    return $s[[math]::Max(0, [math]::Min($s.Count - 1, $i))]
}

$rows = @()
for ($n = 1; $n -le $Samples; $n++) {
    $row = [ordered]@{ time = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss'); window_s = $IntervalSeconds }

    # ---- host
    $os = Get-CimInstance Win32_OperatingSystem
    $row.host_cpu_pct = [math]::Round((Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average, 0)
    $row.host_ram_total_mb = [math]::Round($os.TotalVisibleMemorySize / 1024, 0)
    $row.host_ram_available_mb = [math]::Round($os.FreePhysicalMemory / 1024, 0)
    $drive = (Get-Item $Root).PSDrive
    $row.host_disk_free_gb = [math]::Round($drive.Free / 1GB, 1)

    # ---- containers
    $st = Get-Read (@('stats', '--no-stream', '--format', '{{.Name}};{{.CPUPerc}};{{.MemUsage}};{{.MemPerc}}') + $Services) 90
    foreach ($line in ($st.Out -split "`n" | Where-Object { $_.Trim() })) {
        $f = $line.Trim() -split ';'
        if ($f.Count -lt 4) { continue }
        $k = $f[0]
        $row["${k}_cpu_pct"] = ($f[1] -replace '%', '')
        $row["${k}_mem_mb"] = ConvertTo-Mb (($f[2] -split '/')[0])
        $row["${k}_mem_limit_mb"] = ConvertTo-Mb (($f[2] -split '/')[1])
        $row["${k}_mem_pct"] = ($f[3] -replace '%', '')
    }

    # ---- PHP-FPM pool status (allowed for 127.0.0.1 inside gfs_nginx only)
    $fpm = Get-Read @('compose', 'exec', '-T', 'gfs_nginx', 'wget', '-qO-', 'http://127.0.0.1/fpm-status?json') 30
    try {
        $j = $fpm.Out | ConvertFrom-Json
        $row.fpm_active = $j.'active processes'; $row.fpm_idle = $j.'idle processes'; $row.fpm_total = $j.'total processes'
        $row.fpm_max_active = $j.'max active processes'; $row.fpm_max_children_reached = $j.'max children reached'
        $row.fpm_listen_queue = $j.'listen queue'; $row.fpm_max_listen_queue = $j.'max listen queue'; $row.fpm_slow_requests = $j.'slow requests'
    } catch { $row.fpm_active = 'n/a' }

    # ---- nginx access log of the window (gfs_timed format)
    $lg = Get-Read @('compose', 'logs', '--no-log-prefix', '--since', "${IntervalSeconds}s", 'gfs_nginx') 120
    $req = 0; $c4 = 0; $c5 = 0; $c502 = 0; $c503 = 0; $c504 = 0; $times = New-Object System.Collections.Generic.List[double]
    foreach ($m in [regex]::Matches($lg.Out, '"(\w+) ([^"]*)" (\d{3}) \d+ rt=([\d.]+)')) {
        $req++; $code = [int]$m.Groups[3].Value; $uri = $m.Groups[2].Value
        if ($code -ge 400 -and $code -lt 500) { $c4++ }
        if ($code -ge 500) { $c5++ }
        if ($code -eq 502) { $c502++ } elseif ($code -eq 503) { $c503++ } elseif ($code -eq 504) { $c504++ }
        if ($uri -notmatch '^/(build/|favicon|storage/|robots)') { $times.Add([double]$m.Groups[4].Value) }
    }
    $row.http_requests = $req; $row.http_4xx = $c4; $row.http_5xx = $c5; $row.http_502 = $c502; $row.http_503 = $c503; $row.http_504 = $c504
    $row.php_rt_p50_s = Get-Pct $times.ToArray() 50; $row.php_rt_p95_s = Get-Pct $times.ToArray() 95
    $row.php_rt_max_s = $(if ($times.Count) { ($times | Measure-Object -Maximum).Maximum } else { $null })

    # ---- app DB (read-only)
    $sql = 'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -u"$MYSQL_USER" -N -B -e "SELECT ROUND(SUM(data_length+index_length)/1048576,1) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE(); SHOW GLOBAL STATUS WHERE Variable_name IN (''Threads_connected'',''Threads_running'')" "$MYSQL_DATABASE"'
    $db = Get-Read @('compose', 'exec', '-T', 'gfs_mysql', 'sh', '-c', $sql) 60
    $dbl = @($db.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_ })
    if ($dbl.Count -ge 1) { $row.appdb_size_mb = $dbl[0] }
    foreach ($l in $dbl) { if ($l -match '^Threads_connected\s+(\d+)') { $row.appdb_threads_connected = $Matches[1] } elseif ($l -match '^Threads_running\s+(\d+)') { $row.appdb_threads_running = $Matches[1] } }

    # ---- report cache
    $cs = Get-Read @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'reports:cache-status', '--json') 120
    try {
        $c = (($cs.Out -split "`n" | Where-Object { $_.Trim().StartsWith('{') } | Select-Object -Last 1) | ConvertFrom-Json)
        $row.cache_entries = $c.entries; $row.cache_mb = $(if ($null -ne $c.bytes) { [math]::Round($c.bytes / 1MB, 2) } else { $null })
        $row.cache_hit_ratio_today = $c.hit_ratio_today; $row.cache_miss_ratio_today = $c.miss_ratio_today
        $row.cache_background_active = $c.background_active; $row.cache_foreground_active = $c.foreground_active
        $row.cache_protection_mode = $c.protection_mode; $row.cache_enabled = $c.enabled; $row.cache_warming = $c.warming
    } catch { $row.cache_entries = 'n/a' }

    # ---- docker disk
    $df = Get-Read @('system', 'df', '--format', '{{.Type}};{{.Size}};{{.Reclaimable}}') 120
    foreach ($l in ($df.Out -split "`n" | Where-Object { $_.Trim() })) {
        $f = $l.Trim() -split ';'
        $k = ($f[0] -replace '[^A-Za-z]', '').ToLower()
        $row["docker_${k}_mb"] = ConvertTo-Mb $f[1]
        $row["docker_${k}_reclaimable_mb"] = ConvertTo-Mb (($f[2] -split '\s')[0])
    }

    $obj = [pscustomobject]$row
    $file = Join-Path $OutDir ('baseline-' + (Get-Date -Format 'yyyyMMdd') + '.csv')
    $obj | Export-Csv -Path $file -NoTypeInformation -Append -Force
    $rows += $obj
    Write-Host ("[{0}] host cpu {1}% ram avail {2} MB | app {3} MB | fpm active {4}/{5} queue {6} | req {7} 5xx {8} p95 {9}s | cache hit {10}" -f
        $row['time'], $row['host_cpu_pct'], $row['host_ram_available_mb'], $row['gfs_app_mem_mb'], $row['fpm_active'], $row['fpm_total'],
        $row['fpm_listen_queue'], $row['http_requests'], $row['http_5xx'], $row['php_rt_p95_s'], $row['cache_hit_ratio_today'])
    if ($n -lt $Samples) { Start-Sleep -Seconds $IntervalSeconds }
}
Write-Host "Saved to $file (nothing was changed)." -ForegroundColor Green
exit 0
