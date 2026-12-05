[CmdletBinding()]
param([string]$Address = '', [string]$Port = '8447', [string]$OwnerEmail = '', [switch]$NoControls, [switch]$Help)
# NoControls remains accepted for older instructions; no installation creates POS Controls.
# New, isolated installation only. Never resets a database.
# Run with Windows PowerShell 5.1+ and Docker Desktop using Linux containers.
Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'
if ($Help) {
    Write-Output '.\setup-fresh.ps1 -Address LAPTOP_PRIVATE_IPV4 -OwnerEmail OWNER_EMAIL [-Port 8447]'
    Write-Output 'Creates a separate database and selects the first-owner mailbox. The owner completes an email link on the sign-in page. Gmail is not configured.'
    return
}
Push-Location -LiteralPath $PSScriptRoot
try {
    function Get-EcipomsItem([string]$ItemPath) {
        return Get-Item -LiteralPath $ItemPath -Force -ErrorAction SilentlyContinue
    }
    function Assert-EcipomsRegularFile([string]$ItemPath) {
        $Item = Get-EcipomsItem $ItemPath
        if ($null -eq $Item -or $Item.PSIsContainer -or ($Item.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
            throw "Required bundle/configuration file is missing or linked: $ItemPath"
        }
    }
    function Convert-EcipomsIpv4([string]$Value) {
        $Parts = $Value.Split('.')
        if ($Parts.Count -ne 4) { return -1 }
        [double]$Number = 0
        foreach ($Part in $Parts) {
            if ($Part -notmatch '^(0|[1-9][0-9]{0,2})$' -or [int]$Part -gt 255) { return -1 }
            $Number = $Number * 256 + [int]$Part
        }
        return $Number
    }
    function Protect-EcipomsPrivateDirectory([string]$DirectoryPath) {
        # NTFS does not implement the PHP file mode checks used on Unix hosts.
        # Restrict this new private directory to its Windows owner and system admins.
        if ([Environment]::OSVersion.Platform -eq [PlatformID]::Win32NT) {
            $Acl = New-Object System.Security.AccessControl.DirectorySecurity
            $Acl.SetAccessRuleProtection($true, $false)
            $CurrentSid = [Security.Principal.WindowsIdentity]::GetCurrent().User
            foreach ($Sid in @($CurrentSid, (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')), (New-Object Security.Principal.SecurityIdentifier('S-1-5-32-544')))) {
                $Rule = New-Object Security.AccessControl.FileSystemAccessRule($Sid, 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
                $Acl.AddAccessRule($Rule)
            }
            Set-Acl -LiteralPath $DirectoryPath -AclObject $Acl
        }
    }
    $IpNumber = Convert-EcipomsIpv4 $Address
    $Parts = $Address.Split('.')
    if ($IpNumber -lt 0 -or -not ($Parts[0] -eq '10' -or ($Parts[0] -eq '172' -and [int]$Parts[1] -ge 16 -and [int]$Parts[1] -le 31) -or ($Parts[0] -eq '192' -and $Parts[1] -eq '168'))) {
        throw 'Use this laptop''s actual private IPv4 address, for example -Address 192.168.1.50. Do not include https:// or a port.'
    }
    if ($Port -notmatch '^[1-9][0-9]{3,4}$' -or [int]$Port -lt 1024 -or [int]$Port -gt 65535) {
        throw 'Port must be an integer from 1024 to 65535, without a leading zero.'
    }
    foreach ($Directory in @('storage', 'storage/private')) {
        $Item = Get-EcipomsItem $Directory
        if ($null -ne $Item -and ($Item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Linked private storage is not accepted.' }
    }
    if ($null -ne (Get-EcipomsItem 'storage/private/fresh-install.complete')) {
        foreach ($FilePath in @('storage/private/fresh-install.complete', 'storage/private/lan-app.env', 'storage/private/lan-compose.env', 'storage/private/worker.env')) {
            Assert-EcipomsRegularFile $FilePath
        }
        if (([IO.File]::ReadAllText((Join-Path $PSScriptRoot 'storage/private/fresh-install.complete'))).Trim() -ne 'ec-ipoms-fresh-063') {
            throw 'The completion marker does not match this bundle. No setup was attempted.'
        }
        Write-Output 'Fresh setup was already completed. No keys, accounts, data or configuration were changed.'
        if ($null -ne (Get-EcipomsItem 'storage/private/remote.prepared.json')) { Write-Output 'Use .\start-remote.ps1 for the prepared shared HTTPS address.' }
        else { Write-Output 'Use .\start-fresh.ps1. Changing -Address here does not reconfigure an existing installation.' }
        return
    }
    if ($OwnerEmail.Length -gt 254 -or $OwnerEmail -match '[\r\n]' -or $OwnerEmail -cnotmatch '^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z][A-Za-z]+$') {
        throw 'Provide the Business Owner mailbox explicitly with -OwnerEmail. No owner account is created until its email link is confirmed.'
    }
    if ($null -ne (Get-EcipomsItem '.env') -or $null -ne (Get-EcipomsItem 'storage/private')) {
        throw 'This folder already contains private configuration or an incomplete setup. Nothing was reset. Preserve the folder and review FRESH_START.md.'
    }
    foreach ($FilePath in @('compose.fresh.yaml', 'deploy/fresh/bootstrap.yaml', 'deploy/fresh/configure.php', 'start-fresh.ps1')) {
        Assert-EcipomsRegularFile $FilePath
    }
    $DockerCommand = Get-Command docker -CommandType Application -ErrorAction SilentlyContinue
    if ($null -eq $DockerCommand) { throw 'Install and open Docker Desktop, select Linux containers, then retry.' }
    $EcipomsDocker = $DockerCommand.Source
    function Invoke-EcipomsDocker([string[]]$DockerArguments) {
        # Compose writes progress/warnings to stderr even when it succeeds.
        # Preserve PowerShell 5.1 compatibility and decide by native exit status.
        $SavedPreference = $ErrorActionPreference
        try {
            $ErrorActionPreference = 'Continue'
            & $EcipomsDocker @DockerArguments
            $Code = $LASTEXITCODE
        }
        finally { $ErrorActionPreference = $SavedPreference }
        if ($Code -ne 0) { throw 'Docker operation failed. Preserve the files/database and review the error above; do not reseed.' }
    }
    $EngineType = @(Invoke-EcipomsDocker @('info', '--format', '{{.OSType}}'))
    if (($EngineType -join '').Trim() -ne 'linux') { throw 'Use Docker Desktop with Linux containers for this system.' }
    Invoke-EcipomsDocker @('compose', 'version') | Out-Null
    $Containers = @(Invoke-EcipomsDocker @('ps', '-aq', '--filter', 'label=com.docker.compose.project=ec-ipoms-fresh-063'))
    $Volumes = @(Invoke-EcipomsDocker @('volume', 'ls', '--format', '{{.Name}}'))
    $Networks = @(Invoke-EcipomsDocker @('network', 'ls', '--format', '{{.Name}}'))
    if (($Containers -join '').Trim() -ne '' -or (($Volumes + $Networks) -join "`n") -match '(?m)^ec-ipoms-fresh-063(_|$)') {
        throw 'The ec-ipoms-fresh-063 project, volume or network already exists. It was not changed. Return to its original folder and use start-fresh.ps1.'
    }
    $NetworkIds = @(Invoke-EcipomsDocker @('network', 'ls', '-q') | Where-Object { $_.Trim() -ne '' })
    if ($NetworkIds.Count -gt 0) {
        $Subnets = @(Invoke-EcipomsDocker (@('network', 'inspect', '--format', '{{range .IPAM.Config}}{{println .Subnet}}{{end}}') + $NetworkIds))
        $FreshStart = Convert-EcipomsIpv4 '172.30.91.0'
        foreach ($Subnet in $Subnets) {
            foreach ($Line in ($Subnet -split "`n")) {
                $Cidr = $Line.Trim().Split('/')
                if ($Cidr.Count -ne 2 -or $Cidr[1] -notmatch '^[0-9]{1,2}$') { continue }
                $Prefix = [int]$Cidr[1]
                $Start = Convert-EcipomsIpv4 $Cidr[0]
                if ($Start -lt 0 -or $Prefix -gt 32) { continue }
                $Size = [Math]::Pow(2, 32 - $Prefix)
                $Start = [Math]::Floor($Start / $Size) * $Size
                if ($Start -le ($FreshStart + 255) -and ($Start + $Size - 1) -ge $FreshStart) {
                    throw 'Docker network 172.30.91.0/24 overlaps an existing network. No setup was started.'
                }
            }
        }
    }
    $Published = @(Invoke-EcipomsDocker @('ps', '--format', '{{.Ports}}'))
    if (($Published -join "`n").Contains(':' + $Port + '->')) { throw "Port $Port is already published by a container. Choose another -Port value." }
    $Listeners = [Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners()
    if (@($Listeners | Where-Object { $_.Port -eq [int]$Port }).Count -gt 0) { throw "Port $Port already has a host listener. Choose another -Port value." }

    # Only now create state. Interrupted runs preserve every existing file/volume.
    $PrivateDirectory = Join-Path $PSScriptRoot 'storage/private'
    [IO.Directory]::CreateDirectory($PrivateDirectory) | Out-Null
    Protect-EcipomsPrivateDirectory $PrivateDirectory
    $Utf8 = New-Object Text.UTF8Encoding($false)
    [IO.File]::WriteAllText((Join-Path $PrivateDirectory 'fresh-install.started'), "ec-ipoms-fresh-063`n", $Utf8)
    $BootstrapArguments = @('compose', '-p', 'ec-ipoms-fresh-063', '-f', 'deploy/fresh/bootstrap.yaml')
    function Invoke-EcipomsBootstrap([string[]]$CommandArguments) { Invoke-EcipomsDocker ($BootstrapArguments + $CommandArguments) }
    function Invoke-EcipomsSetup([string[]]$CommandArguments) {
        # Docker Desktop's Linux container writes through its Windows bind mount.
        # Do not invent a Windows UID or require Unix id/sh on the host.
        Invoke-EcipomsBootstrap (@('run', '--rm', '--no-deps', '-T', 'setup') + $CommandArguments)
    }
    Write-Output 'Building isolated teaching tools. Internet is needed for Docker images and pinned dependencies.'
    Invoke-EcipomsBootstrap @('build', 'setup')
    Invoke-EcipomsBootstrap @('up', '-d', '--wait', '--wait-timeout', '180', 'db')
    Invoke-EcipomsSetup @('composer', 'install', '--no-dev', '--no-interaction', '--prefer-dist')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'keys')
    Invoke-EcipomsSetup @('php', 'deploy/fresh/configure.php', 'prepare')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'migrate', '--config=/app/.env')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'configure-owner', '--config=/app/.env', ('--email=' + $OwnerEmail))
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'prepare-cafe', '--fresh=1', '--config=/app/.env')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'configure-lan', '--config=/app/.env', ('--host=' + $Address), ('--port=' + $Port), '--project=ec-ipoms-fresh-063', '--demo=1')
    Invoke-EcipomsSetup @('php', 'deploy/fresh/configure.php', 'network')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'doctor', '--config=/app/storage/private/lan-app.env')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'audit-check', '--config=/app/storage/private/lan-app.env')
    Invoke-EcipomsSetup @('php', 'bin/console.php', 'mail-check', '--worker=/app/storage/private/worker.env')
    & (Join-Path $PSScriptRoot 'start-fresh.ps1') -Build
    $Copied = $false
    for ($Attempt = 0; $Attempt -lt 15; $Attempt++) {
        $SavedPreference = $ErrorActionPreference
        try {
            $ErrorActionPreference = 'Continue'
            & $EcipomsDocker compose -p ec-ipoms-fresh-063 --env-file storage/private/lan-compose.env -f compose.fresh.yaml cp proxy:/data/caddy/pki/authorities/local/root.crt ./ecipoms-local-ca.crt *> $null
            $Code = $LASTEXITCODE
        }
        finally { $ErrorActionPreference = $SavedPreference }
        if ($Code -eq 0) { $Copied = $true; break }
        Start-Sleep -Seconds 2
    }
    if (-not $Copied) { throw 'The stack started but certificate export is not ready. Preserve the installation and use the recovery step in FRESH_START.md.' }
    [IO.File]::WriteAllText((Join-Path $PrivateDirectory 'fresh-install.complete'), "ec-ipoms-fresh-063`n", $Utf8)
    Write-Output "Fresh teaching setup completed. Open: https://${Address}:$Port"
    Write-Output 'Public CA: ecipoms-local-ca.crt; install it on the laptop and phone.'
    Write-Output 'Open Set up Business Owner on the sign-in page using the selected mailbox. Confirm its email link and choose your password.'
    Write-Output 'Employees register with their own email links and wait for the owner to approve their roles.'
    Write-Output 'The supplied 91-item cafe menu was prepared automatically. Review Menu and receive your actual stock in Inventory. See FRESH_START.md.'
    Write-Output 'Email uses private local files. Real Gmail needs your sender settings and a separate delivery check.'
    Write-Output 'Later starts: .\start-fresh.ps1'
}
finally { Pop-Location }
