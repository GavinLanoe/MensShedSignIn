# Registers the Windows scheduled tasks for the Men's Shed sign-in system.
# Run once, in PowerShell opened with "Run as administrator":
#
#   powershell -ExecutionPolicy Bypass -File windows\install-tasks.ps1 -PhpExe C:\php\php.exe
#
# Tasks (all run as SYSTEM, whether or not anyone is logged in):
#   Shed sign-in - reports   every 10 minutes   tools\cron.php    (sends due email reports)
#   Shed sign-in - backup copy  every 5 minutes, running for 5 minutes  tools\sync.php --loop 290
#                            (swaps changes with the second copy every few seconds; does nothing if none is set up)
#   Shed sign-in - backup    daily at 02:30     tools\backup.php  (safe copy of the database)
#   Shed sign-in - update    daily at 03:15     tools\update.php  (installs tested changes from GitHub)
# Output is written to logs\*.log in the app folder. Running this again replaces the tasks.

param(
    [string]$PhpExe = "C:\php\php.exe",
    [string]$AppDir = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path,
    [string]$BackupTime = "02:30",
    [string]$UpdateTime = "03:15",
    [switch]$NoUpdate
)

$ErrorActionPreference = "Stop"
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Please run PowerShell as administrator."
}
if (-not (Test-Path $PhpExe)) { throw "PHP not found at $PhpExe. Use -PhpExe to give its location." }
if (-not (Test-Path (Join-Path $AppDir "tools\cron.php"))) { throw "$AppDir does not look like the sign-in system folder." }

$logs = Join-Path $AppDir "logs"
New-Item -ItemType Directory -Force -Path $logs | Out-Null

function Add-ShedTask([string]$Name, [string]$Script, $Trigger, [int]$LimitMinutes, [string]$ScriptArgs = "") {
    $scriptPath = Join-Path $AppDir "tools\$Script"
    $log = Join-Path $logs ($Script -replace '\.php$', '.log')
    $cmd = "/c `"`"$PhpExe`" `"$scriptPath`" $ScriptArgs >> `"$log`" 2>&1`""
    $action = New-ScheduledTaskAction -Execute "cmd.exe" -Argument $cmd -WorkingDirectory $AppDir
    $principal = New-ScheduledTaskPrincipal -UserId "SYSTEM" -LogonType ServiceAccount -RunLevel Highest
    $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -DontStopIfGoingOnBatteries -AllowStartIfOnBatteries `
        -ExecutionTimeLimit (New-TimeSpan -Minutes $LimitMinutes) -MultipleInstances IgnoreNew
    Register-ScheduledTask -TaskName $Name -Action $action -Trigger $Trigger -Principal $principal -Settings $settings -Force | Out-Null
    Write-Host "Registered: $Name"
}

$every10 = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 10)
Add-ShedTask "Shed sign-in - reports" "cron.php" $every10 5
Add-ShedTask "Shed sign-in - backup" "backup.php" (New-ScheduledTaskTrigger -Daily -At $BackupTime) 15
$every5 = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 5)
Add-ShedTask "Shed sign-in - backup copy" "sync.php" $every5 6 "--loop 290"

if (-not $NoUpdate) {
    # The update runs as SYSTEM, which has its own Git settings. The repository's own settings
    # (core.sshCommand pointing at the deploy key) travel with the folder, so nothing else is needed here.
    if (-not (Get-Command git -ErrorAction SilentlyContinue)) {
        Write-Warning "Git is not installed or not on the PATH: the update task will fail until Git for Windows is installed."
    }
    Add-ShedTask "Shed sign-in - update" "update.php" (New-ScheduledTaskTrigger -Daily -At $UpdateTime) 30
}

Write-Host ""
Write-Host "Done. To test now:  Start-ScheduledTask 'Shed sign-in - update'   then look at $logs\update.log"
