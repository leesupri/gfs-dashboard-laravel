<#
.SYNOPSIS
    Writes the report-cache monitoring JSON to a file for the Zabbix agent (Phase 2.2).

.DESCRIPTION
    Runs, on the Docker host:
        docker compose exec -T gfs_app php artisan reports:cache-status --json
    which reads only the cache's own records plus "SELECT 1" / "SELECT VERSION()" / SHOW
    PROCESSLIST on Quinos (no report is calculated). The output is validated as JSON and only
    then replaces the previous file, atomically, so Zabbix never reads a half-written file.

    Files (default folder C:\ProgramData\GFS\report-cache):
      report-cache.json         last VALID metrics (left untouched when a collection fails)
      report-cache.status.json  result of the last collection: {"ok":1|0,"time_unix":..,"error":".."}

    Zabbix reads the files (vfs.file.contents / vfs.file.time); it never needs Docker access.
    Stale data is detected from time_unix inside the metrics (see docs/report-cache.md, Zabbix).

    Exit code 0 = metrics written, 1 = collection failed (previous metrics kept).

.EXAMPLE
    powershell -NoProfile -ExecutionPolicy Bypass -File F:\aab\app\gfs-dashboard-laravel\scripts\report-cache-monitor.ps1

    Register every 5 minutes with Windows Task Scheduler (run once, as administrator):
    $a = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "F:\aab\app\gfs-dashboard-laravel\scripts\report-cache-monitor.ps1"'
    $t = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 5)
    $s = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 4)
    Register-ScheduledTask -TaskName 'GFS report cache monitor' -Action $a -Trigger $t -Settings $s -User '<account that runs Docker Desktop>' -RunLevel Limited
#>
[CmdletBinding()]
param(
    [string]$OutDir = 'C:\ProgramData\GFS\report-cache',
    [int]$TimeoutSeconds = 60,
    [string]$ProjectDir = ''
)

$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'lib\gfs-common.ps1')
# $PSScriptRoot is not available in param() defaults on Windows PowerShell 5.1.
if (-not $ProjectDir) { $ProjectDir = Split-Path -Parent $PSScriptRoot }

$Utf8NoBom = New-Object System.Text.UTF8Encoding($false)
$MetricsFile = Join-Path $OutDir 'report-cache.json'
$StatusFile = Join-Path $OutDir 'report-cache.status.json'
$Required = @('time', 'time_unix', 'db_unavailable', 'scheduler_state', 'budget_used_pct')

# Writes text to a temporary file in the same folder, then swaps it in (no partial reads).
function Write-Atomic([string]$Path, [string]$Text) {
    $tmp = "$Path.tmp"
    [System.IO.File]::WriteAllText($tmp, $Text, $Utf8NoBom)
    if (Test-Path $Path) {
        [System.IO.File]::Replace($tmp, $Path, [NullString]::Value)
    } else {
        [System.IO.File]::Move($tmp, $Path)
    }
}

function Write-Status([int]$Ok, [string]$ErrorText) {
    $now = [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
    $err = $(if ($ErrorText) { '"' + ($ErrorText -replace '[\\"]', '' -replace '[\r\n\t]', ' ') + '"' } else { 'null' })
    Write-Atomic $StatusFile ('{"ok":' + $Ok + ',"time_unix":' + $now + ',"error":' + $err + '}')
}

if (-not (Test-Path $OutDir)) { New-Item -ItemType Directory -Path $OutDir -Force | Out-Null }

try {
    if (-not (Get-Command docker -ErrorAction SilentlyContinue)) { throw 'docker CLI not found' }
    $r = Invoke-GfsNative -File 'docker' -Arguments @('compose', 'exec', '-T', 'gfs_app', 'php', 'artisan', 'reports:cache-status', '--json') -WorkingDirectory $ProjectDir -TimeoutSeconds $TimeoutSeconds
    if ($r.TimedOut) { throw "timed out after $TimeoutSeconds s" }
    if ($r.Code -ne 0) { throw "docker compose exec exit code $($r.Code)" }

    $line = $r.Out -split "`n" | ForEach-Object { $_.Trim() } | Where-Object { $_.StartsWith('{') } | Select-Object -Last 1
    if (-not $line) { throw 'no JSON in the command output' }
    try { $json = $line | ConvertFrom-Json } catch { throw 'output is not valid JSON' }
    $names = @($json.PSObject.Properties | ForEach-Object { $_.Name })
    foreach ($k in $Required) {
        if ($names -notcontains $k) { throw "JSON is missing '$k'" }
    }

    Write-Atomic $MetricsFile $line
    Write-Status 1 $null
    exit 0
} catch {
    # Keep the previous metrics file: Zabbix detects the age through time_unix / vfs.file.time.
    try { Write-Status 0 ($_.Exception.Message) } catch { }
    Write-Error ("report-cache monitor: " + $_.Exception.Message) -ErrorAction Continue
    exit 1
}
