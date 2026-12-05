#requires -RunAsAdministrator
[CmdletBinding()]
param([string]$TaskName = 'EC-IPOMS Mail Worker')
$ErrorActionPreference = 'Stop'
$task = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
if ($null -ne $task) {
    Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
}
Write-Output 'Mail task removed. Worker configuration, queue, keys, logs and business data were preserved.'
