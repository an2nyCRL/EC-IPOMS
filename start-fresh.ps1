[CmdletBinding()]
param([switch]$Build, [switch]$Status)
# Native Windows launcher for the separate fresh teaching installation.
# Compatible with Windows PowerShell 5.1; no host PHP/Python is required.
Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'
if ($Build -and $Status) { throw 'Choose -Build or -Status, not both.' }
Push-Location -LiteralPath $PSScriptRoot
try {
    function Get-EcipomsItem([string]$ItemPath) {
        return Get-Item -LiteralPath $ItemPath -Force -ErrorAction SilentlyContinue
    }
    function Assert-EcipomsRegularFile([string]$ItemPath) {
        $Item = Get-EcipomsItem $ItemPath
        if ($null -eq $Item -or $Item.PSIsContainer -or ($Item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw 'Fresh configuration is missing or linked. Preserve the existing files and review FRESH_START.md.'
        }
    }
    function Get-EcipomsSetting([string]$FilePath, [string]$Name) {
        $Lines = @(Get-Content -LiteralPath $FilePath -Encoding UTF8 | Where-Object { $_.StartsWith($Name + '=') })
        if ($Lines.Count -ne 1) { throw 'A saved configuration field is missing or duplicated. Preserve the existing files.' }
        return $Lines[0].Substring($Name.Length + 1)
    }
    foreach ($Directory in @('storage', 'storage/private')) {
        $Item = Get-EcipomsItem $Directory
        if ($null -ne $Item -and ($Item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw 'Linked private storage is not accepted by this launcher.'
        }
    }
    if ($null -ne (Get-EcipomsItem 'storage/private/remote.prepared.json')) {
        throw 'Remote access is prepared for this installation. Use .\start-remote.ps1 to preserve its shared HTTPS origin.'
    }
    $DockerCommand = Get-Command docker -CommandType Application -ErrorAction SilentlyContinue
    if ($null -eq $DockerCommand) { throw 'Install and open Docker Desktop, select Linux containers, then retry.' }
    $EcipomsDocker = $DockerCommand.Source
    function Invoke-EcipomsDocker([string[]]$DockerArguments) {
        # Compose progress on stderr is not a failure; check its native status.
        $SavedPreference = $ErrorActionPreference
        try {
            $ErrorActionPreference = 'Continue'
            & $EcipomsDocker @DockerArguments
            $Code = $LASTEXITCODE
        }
        finally { $ErrorActionPreference = $SavedPreference }
        if ($Code -ne 0) { throw 'Docker operation failed. Preserve the current database and review the error above.' }
    }
    $EngineType = @(Invoke-EcipomsDocker @('info', '--format', '{{.OSType}}'))
    if (($EngineType -join '').Trim() -ne 'linux') { throw 'Use Docker Desktop with Linux containers for this system.' }
    foreach ($FilePath in @('storage/private/fresh-install.started', 'storage/private/lan-app.env', 'storage/private/lan-compose.env', 'storage/private/worker.env')) {
        Assert-EcipomsRegularFile $FilePath
    }
    $Started = ([IO.File]::ReadAllText((Join-Path $PSScriptRoot 'storage/private/fresh-install.started'))).Trim()
    if ($Started -ne 'ec-ipoms-fresh-063' -or
        (Get-EcipomsSetting 'storage/private/lan-compose.env' 'COMPOSE_PROJECT_NAME') -ne 'ec-ipoms-fresh-063' -or
        (Get-EcipomsSetting 'storage/private/lan-app.env' 'TRUSTED_PROXY_IPS') -ne '172.30.91.2') {
        throw 'The saved project/proxy does not match this fresh bundle. No services were started.'
    }
    & $EcipomsDocker volume inspect ec-ipoms-fresh-063_ec_ipoms_mysql *> $null
    if ($LASTEXITCODE -ne 0) { throw 'The existing fresh-demo database volume is missing. Stopped to avoid creating an empty replacement.' }
    $ComposeArguments = @('compose', '-p', 'ec-ipoms-fresh-063', '--env-file', 'storage/private/lan-compose.env', '-f', 'compose.fresh.yaml')
    $OldLanHost = [Environment]::GetEnvironmentVariable('ECIPOMS_LAN_HOST', 'Process')
    $OldHttpsPort = [Environment]::GetEnvironmentVariable('ECIPOMS_HTTPS_PORT', 'Process')
    try {
        $env:ECIPOMS_LAN_HOST = Get-EcipomsSetting 'storage/private/lan-compose.env' 'ECIPOMS_LAN_HOST'
        $env:ECIPOMS_HTTPS_PORT = Get-EcipomsSetting 'storage/private/lan-compose.env' 'ECIPOMS_HTTPS_PORT'
        if (-not $Status) {
            $StartArguments = @('up', '-d', '--no-build', '--wait', '--wait-timeout', '180')
            if ($Build) { $StartArguments = @('up', '-d', '--build', '--wait', '--wait-timeout', '180') }
            Invoke-EcipomsDocker ($ComposeArguments + $StartArguments)
        }
        Invoke-EcipomsDocker ($ComposeArguments + @('ps'))
    }
    finally {
        [Environment]::SetEnvironmentVariable('ECIPOMS_LAN_HOST', $OldLanHost, 'Process')
        [Environment]::SetEnvironmentVariable('ECIPOMS_HTTPS_PORT', $OldHttpsPort, 'Process')
    }
    $EcipomsUrl = Get-EcipomsSetting 'storage/private/lan-app.env' 'APP_ORIGIN'
    Write-Output "Open on the laptop and phone: $EcipomsUrl"
    Write-Output 'Use the same network and install the exported public CA certificate on each device.'
    Write-Output 'Keep the host computer and Docker running while people use EC-IPOMS.'
}
finally { Pop-Location }
