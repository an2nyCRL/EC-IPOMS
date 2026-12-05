[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot
. (Join-Path $PSScriptRoot 'deploy/remote/launch-common.ps1')
Assert-EcipomsRemoteHost
Read-EcipomsRemoteProfile
Assert-EcipomsSavedTunnel
Assert-EcipomsNode
Assert-EcipomsRoute
Invoke-EcipomsTailscale @('funnel','--bg','--https=443',$EcipomsTarget,'off')
$RouteJson = (Invoke-EcipomsTailscale @('funnel','status','--json')) -join "`n"
Invoke-EcipomsConfig -Mode 'mark-paused' -InputText $RouteJson
Write-Output 'The EC-IPOMS public route is paused. Database, accounts, saved profiles and tunnel identity were retained.'
Write-Output 'To share it again: .\start-remote.ps1'
