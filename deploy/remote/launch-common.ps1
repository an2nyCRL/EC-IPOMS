# Shared Windows host functions. Client laptops only need a browser.
$EcipomsProject = 'ec-ipoms-fresh-063'
$EcipomsTarget = 'http://127.0.0.1:9080'
$EcipomsSocket = '/var/run/tailscale/tailscaled.sock'
$OutputEncoding = New-Object System.Text.UTF8Encoding($false)

function Assert-EcipomsRegular([string]$FilePath) {
    if (-not (Test-Path -LiteralPath $FilePath -PathType Leaf)) { throw "Missing file: $FilePath. Preserve the installation and read REMOTE_ACCESS.md." }
    $Item = Get-Item -LiteralPath $FilePath -Force
    if (($Item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) { throw "Linked file is not accepted: $FilePath" }
}
function Invoke-EcipomsDocker {
    param([string[]]$DockerArguments, [AllowNull()][AllowEmptyString()][string]$InputText = $null)
    # Native stderr may contain Compose progress/warnings. The native exit status,
    # rather than PowerShell's stderr preference, decides whether the call failed.
    $SavedPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        if ($null -ne $InputText) { $InputText | & docker @DockerArguments }
        else { & docker @DockerArguments }
        $Code = $LASTEXITCODE
    } finally { $ErrorActionPreference = $SavedPreference }
    if ($Code -ne 0) { throw "Docker command failed (exit $Code). Preserve the folder, database and tunnel state; review the preceding error." }
}
function Assert-EcipomsRemoteHost {
    foreach ($Directory in @('storage','storage/private')) {
        if (Test-Path -LiteralPath $Directory) {
            $Item = Get-Item -LiteralPath $Directory -Force
            if (($Item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) { throw 'Linked private storage is not accepted.' }
        }
    }
    foreach ($FilePath in @('storage/private/fresh-install.complete','storage/private/fresh-install.started','deploy/remote/configure.php','deploy/remote/tunnel-bootstrap.yaml','compose.remote.yaml','deploy/fresh/bootstrap.yaml')) { Assert-EcipomsRegular $FilePath }
    if ((Get-Content -LiteralPath 'storage/private/fresh-install.complete' -Raw).Trim() -ne $EcipomsProject) { throw 'This is not the completed fresh teaching installation. Nothing was reset.' }
    if (-not (Get-Command docker -ErrorAction SilentlyContinue)) { throw 'Open Docker Desktop on the hosting laptop first.' }
    Invoke-EcipomsDocker -DockerArguments @('info') | Out-Null
    Invoke-EcipomsDocker -DockerArguments @('compose','version') | Out-Null
    Invoke-EcipomsDocker -DockerArguments @('volume','inspect',"${EcipomsProject}_ec_ipoms_mysql") | Out-Null
}
function Invoke-EcipomsConfig {
    param([string]$Mode, [AllowNull()][AllowEmptyString()][string]$InputText = $null)
    # Docker Desktop Linux containers create the private files in its shared
    # project folder. No Windows PHP/Python or WSL shell is required.
    Invoke-EcipomsDocker -DockerArguments @('compose','-p',$EcipomsProject,'-f','deploy/fresh/bootstrap.yaml','run','--rm','--no-deps','-T','setup','php','deploy/remote/configure.php',$Mode) -InputText $InputText
}
function Invoke-EcipomsTunnelCompose([string[]]$CommandArguments) {
    Invoke-EcipomsDocker -DockerArguments (@('compose','-p',$EcipomsProject,'-f','deploy/remote/tunnel-bootstrap.yaml') + $CommandArguments)
}
function Invoke-EcipomsTailscale([string[]]$CommandArguments) {
    Invoke-EcipomsTunnelCompose (@('exec','-T','remote-tunnel','tailscale',"--socket=$EcipomsSocket") + $CommandArguments)
}
function Read-EcipomsRemoteProfile {
    foreach ($FilePath in @('storage/private/remote-compose.env','storage/private/remote-app.env','storage/private/remote.prepared.json')) { Assert-EcipomsRegular $FilePath }
    Invoke-EcipomsConfig -Mode 'validate' | Out-Null
    $HostLines = @(Get-Content -LiteralPath 'storage/private/remote-compose.env' | Where-Object { $_ -match '^ECIPOMS_REMOTE_HOST=' })
    if ($HostLines.Count -ne 1) { throw 'The saved remote address is missing or duplicated.' }
    $script:EcipomsRemoteHost = $HostLines[0].Substring('ECIPOMS_REMOTE_HOST='.Length)
    $script:EcipomsRemoteUrl = "https://$EcipomsRemoteHost"
}
function Invoke-EcipomsRemoteCompose([string[]]$CommandArguments) {
    $ComposeArguments = @('compose','-p',$EcipomsProject,'--env-file','storage/private/remote-compose.env','-f','compose.remote.yaml')
    $OldRemoteHost = [Environment]::GetEnvironmentVariable('ECIPOMS_REMOTE_HOST','Process')
    try {
        $env:ECIPOMS_REMOTE_HOST = $EcipomsRemoteHost
        Invoke-EcipomsDocker -DockerArguments ($ComposeArguments + $CommandArguments)
    } finally {
        [Environment]::SetEnvironmentVariable('ECIPOMS_REMOTE_HOST',$OldRemoteHost,'Process')
    }
}
function Assert-EcipomsSavedTunnel {
    Invoke-EcipomsDocker -DockerArguments @('volume','inspect',"${EcipomsProject}_ec_ipoms_remote_tailscale") | Out-Null
}
function Assert-EcipomsNode {
    $NodeJson = (Invoke-EcipomsTailscale @('status','--json')) -join "`n"
    Invoke-EcipomsConfig -Mode 'check-node' -InputText $NodeJson | Out-Null
}
function Assert-EcipomsRoute {
    $script:EcipomsRouteJson = (Invoke-EcipomsTailscale @('funnel','status','--json')) -join "`n"
    Invoke-EcipomsConfig -Mode 'check-route' -InputText $EcipomsRouteJson | Out-Null
}
function Enable-EcipomsSharing {
    Assert-EcipomsNode
    Assert-EcipomsRoute
    Write-Output 'Enabling this EC-IPOMS public HTTPS route. If Tailscale prints an approval link, approve Funnel in your browser, then run start-remote.ps1 again.'
    Invoke-EcipomsTailscale @('funnel','--bg','--https=443',$EcipomsTarget)
    $RouteJson = (Invoke-EcipomsTailscale @('funnel','status','--json')) -join "`n"
    Invoke-EcipomsConfig -Mode 'mark-active' -InputText $RouteJson
    Write-Output "Shared EC-IPOMS address: $EcipomsRemoteUrl"
    Write-Output 'Funnel reports this route enabled. Ask a classmate on another internet connection to open it and sign in.'
    Write-Output 'Clients only need a browser. Keep this hosting laptop, Docker and internet running.'
}
