#requires -RunAsAdministrator
# Installs only the EC-IPOMS mail task; does not create/replace secrets or database records.
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$PhpPath,
    [Parameter(Mandatory = $true)][string]$ProjectPath,
    [Parameter(Mandatory = $true)][string]$WorkerConfig,
    [Parameter(Mandatory = $true)][string]$LogDirectory,
    [string]$TaskName = 'EC-IPOMS Mail Worker',
    [switch]$Replace
)
$ErrorActionPreference = 'Stop'
function Absolute-ExistingPath([string]$Path, [string]$Kind) {
    if ($Path.Contains('"') -or $Path.Contains("`n") -or $Path.Contains("`r")) { throw 'Path contains unsupported characters.' }
    if (-not (Test-Path -LiteralPath $Path -PathType $Kind)) { throw 'A required local path does not exist.' }
    return (Resolve-Path -LiteralPath $Path).ProviderPath
}
$PhpPath = Absolute-ExistingPath $PhpPath 'Leaf'
$ProjectPath = Absolute-ExistingPath $ProjectPath 'Container'
$WorkerConfig = Absolute-ExistingPath $WorkerConfig 'Leaf'
$LogDirectory = Absolute-ExistingPath $LogDirectory 'Container'
$runner = Absolute-ExistingPath (Join-Path $ProjectPath 'deployment\run-mail-worker.ps1') 'Leaf'
$publicPath = [IO.Path]::GetFullPath((Join-Path $ProjectPath 'public')).TrimEnd('\') + '\'
if ($WorkerConfig.StartsWith($publicPath, [StringComparison]::OrdinalIgnoreCase) -or $LogDirectory.StartsWith($publicPath, [StringComparison]::OrdinalIgnoreCase) -or ($LogDirectory.TrimEnd('\') + '\') -eq $publicPath) {
    throw 'Worker configuration and logs must be outside the public web root.'
}
if ((Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) -and -not $Replace) { throw 'The named task exists. Inspect it; use -Replace only for an intentional update.' }
# Non-sending configuration check. Service-account file access is checked after installation.
& $PhpPath -d display_errors=0 -d log_errors=0 (Join-Path $ProjectPath 'bin\console.php') mail-check "--worker=$WorkerConfig"
if ($LASTEXITCODE -ne 0) { throw 'mail-check failed; no task was installed.' }
$arguments = '-NoProfile -NonInteractive -File "{0}" -PhpPath "{1}" -ProjectPath "{2}" -WorkerConfig "{3}" -LogDirectory "{4}"' -f $runner, $PhpPath, $ProjectPath, $WorkerConfig, $LogDirectory
$powershell = Absolute-ExistingPath (Join-Path $env:WINDIR 'System32\WindowsPowerShell\v1.0\powershell.exe') 'Leaf'
$action = New-ScheduledTaskAction -Execute $powershell -Argument $arguments -WorkingDirectory $ProjectPath
$triggers = @(
    (New-ScheduledTaskTrigger -AtStartup),
    (New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1))
)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 15) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$principal = New-ScheduledTaskPrincipal -UserId 'NT AUTHORITY\LOCAL SERVICE' -LogonType ServiceAccount -RunLevel Limited
$task = New-ScheduledTask -Action $action -Trigger $triggers -Settings $settings -Principal $principal -Description 'EC-IPOMS encrypted mail outbox; one batch each minute and on startup. Local Service needs restricted source/config access.'
Register-ScheduledTask -TaskName $TaskName -InputObject $task -Force:$Replace | Out-Null
Write-Output "Installed $TaskName. Grant the documented Local Service file permissions and verify it after reboot. Installation is not a delivery test."
