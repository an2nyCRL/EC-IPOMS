[CmdletBinding()]
param([switch]$Build, [switch]$Status)
$ErrorActionPreference = 'Stop'
if ($Build -and $Status) { throw 'Choose either -Build or -Status, not both.' }
Set-Location -LiteralPath $PSScriptRoot
. (Join-Path $PSScriptRoot 'deploy/remote/launch-common.ps1')
Assert-EcipomsRemoteHost
Read-EcipomsRemoteProfile
Assert-EcipomsSavedTunnel
if ($Status) {
    Invoke-EcipomsRemoteCompose @('ps')
    Assert-EcipomsNode
    Assert-EcipomsRoute
    Write-Output $EcipomsRouteJson
    Write-Output "Configured shared address: $EcipomsRemoteUrl"
    Write-Output 'Status is read-only. A configured address does not prove public internet reachability.'
    exit 0
}
# The full model below reconciles the proxy's shared network namespace. Do not
# replace its owning tunnel from this reduced bootstrap model.
Invoke-EcipomsTunnelCompose @('up','-d','--no-build','--no-recreate','--wait','--wait-timeout','90','remote-tunnel')
Assert-EcipomsNode
Assert-EcipomsRoute
if ($Build) { Invoke-EcipomsRemoteCompose @('up','-d','--build','--wait','--wait-timeout','180') }
else { Invoke-EcipomsRemoteCompose @('up','-d','--no-build','--wait','--wait-timeout','180') }
Enable-EcipomsSharing
