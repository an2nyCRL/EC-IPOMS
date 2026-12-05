[CmdletBinding()]
param()
$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot
. (Join-Path $PSScriptRoot 'deploy/remote/launch-common.ps1')
Assert-EcipomsRemoteHost
if (Test-Path -LiteralPath 'storage/private/remote.prepared.json') {
    Read-EcipomsRemoteProfile
    Write-Output 'Remote configuration already exists. No account, profile, database or tunnel was changed.'
    Write-Output 'Use: .\start-remote.ps1'
    exit 0
}
Invoke-EcipomsConfig -Mode 'preflight'
Invoke-EcipomsTunnelCompose @('up','-d','--wait','--wait-timeout','90','remote-tunnel')
Write-Output 'Sign into your own Tailscale account using the URL printed below. This registers only the dedicated EC-IPOMS tunnel.'
Write-Output 'If sign-in times out, keep this folder and rerun this command after completing the browser sign-in.'
Invoke-EcipomsTailscale @('up','--hostname=ec-ipoms-fresh-host','--accept-dns=false','--timeout=120s')
$NodeJson = (Invoke-EcipomsTailscale @('status','--json')) -join "`n"
Invoke-EcipomsConfig -Mode 'prepare' -InputText $NodeJson
Read-EcipomsRemoteProfile
Assert-EcipomsSavedTunnel
Assert-EcipomsNode
Assert-EcipomsRoute
Invoke-EcipomsRemoteCompose @('up','-d','--build','--wait','--wait-timeout','180')
Enable-EcipomsSharing
