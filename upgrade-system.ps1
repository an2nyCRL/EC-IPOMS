[CmdletBinding()]
param([switch]$Check)
# Safe update of the existing ec-ipoms-fresh-063 project. Windows PowerShell 5.1 compatible.
Set-StrictMode -Version 2.0
$ErrorActionPreference = 'Stop'
$UpgradePhase = 'host checks'
$WritersQuieted = $false
$UpgradeComplete = $false
$LockAcquired = $false
$FailureCleanupAttempted = $false
$BackupDirectory = ''
$OldLanHost = [Environment]::GetEnvironmentVariable('ECIPOMS_LAN_HOST', 'Process')
$OldHttpsPort = [Environment]::GetEnvironmentVariable('ECIPOMS_HTTPS_PORT', 'Process')
$OldRemoteHost = [Environment]::GetEnvironmentVariable('ECIPOMS_REMOTE_HOST', 'Process')
Push-Location -LiteralPath $PSScriptRoot
try {
    function Get-UpgradeItem([string]$ItemPath) { return Get-Item -LiteralPath $ItemPath -Force -ErrorAction SilentlyContinue }
    function Assert-UpgradeFile([string]$ItemPath) {
        $Item = Get-UpgradeItem $ItemPath
        if ($null -eq $Item -or $Item.PSIsContainer -or ($Item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw "Missing or linked required file: $ItemPath. Nothing was reset." }
    }
    function Get-UpgradeSetting([string]$FilePath, [string]$Name) {
        $Lines = @(Get-Content -LiteralPath $FilePath -Encoding UTF8 | Where-Object { $_.StartsWith($Name + '=') })
        if ($Lines.Count -ne 1) { throw 'A saved profile field is missing or duplicated. Preserve the installation.' }
        return $Lines[0].Substring($Name.Length + 1)
    }
    foreach ($Directory in @('storage', 'storage/private')) {
        $Item = Get-UpgradeItem $Directory
        if ($null -eq $Item -or -not $Item.PSIsContainer -or ($Item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Use the existing installation folder with regular private storage.' }
    }
    foreach ($FilePath in @('VERSION', '.env', 'storage/private/fresh-install.started', 'storage/private/fresh-install.complete', 'storage/private/worker.env', 'storage/private/lan-app.env', 'storage/private/lan-compose.env', 'deploy/fresh/bootstrap.yaml', 'deploy/upgrade/host-files.php', 'deploy/upgrade/dump-database.sh')) { Assert-UpgradeFile $FilePath }
    $ReleaseVersion = ([IO.File]::ReadAllText((Join-Path $PSScriptRoot 'VERSION'))).Trim()
    if ($ReleaseVersion -notmatch '^[0-9]+\.[0-9]+\.[0-9]+$') { throw 'The release VERSION file is invalid. Re-extract the complete update source.' }
    foreach ($Marker in @('fresh-install.started', 'fresh-install.complete')) {
        if ([IO.File]::ReadAllText((Join-Path $PSScriptRoot "storage/private/$Marker")).Trim() -ne 'ec-ipoms-fresh-063') { throw 'This updater supports the completed ec-ipoms-fresh-063 installation only. Do not run a fresh installer over an existing database.' }
    }
    $Profile = 'lan'
    if ($null -ne (Get-UpgradeItem 'storage/private/remote.prepared.json')) { $Profile = 'remote' }
    $HasControls = $null -ne (Get-UpgradeItem 'storage/private/control.enabled')
    if ($HasControls) { Assert-UpgradeFile 'storage/private/control.enabled' }
    if ($Profile -eq 'remote') {
        foreach ($FilePath in @('storage/private/remote.prepared.json', 'storage/private/remote-compose.env', 'storage/private/remote-app.env', 'compose.remote.yaml')) { Assert-UpgradeFile $FilePath }
        if ((Get-UpgradeSetting 'storage/private/remote-compose.env' 'COMPOSE_PROJECT_NAME') -ne 'ec-ipoms-fresh-063') { throw 'The saved remote project does not match.' }
        $RemoteHost = Get-UpgradeSetting 'storage/private/remote-compose.env' 'ECIPOMS_REMOTE_HOST'
        if ($RemoteHost -notmatch '^[a-z0-9.-]{1,253}$') { throw 'The saved remote hostname is invalid.' }
        $env:ECIPOMS_REMOTE_HOST = $RemoteHost
        $ApplicationUrl = "https://$RemoteHost"
        $ComposeArguments = @('compose', '-p', 'ec-ipoms-fresh-063', '--env-file', 'storage/private/remote-compose.env', '-f', 'compose.remote.yaml')
        # The saved remote manifest validates any historical remote-control profile.
        # A retired local control marker does not require a remote-control file.
    }
    else {
        Assert-UpgradeFile 'compose.fresh.yaml'
        if ((Get-UpgradeSetting 'storage/private/lan-compose.env' 'COMPOSE_PROJECT_NAME') -ne 'ec-ipoms-fresh-063') { throw 'The saved LAN project does not match.' }
        $LanHost = Get-UpgradeSetting 'storage/private/lan-compose.env' 'ECIPOMS_LAN_HOST'
        $HttpsPort = Get-UpgradeSetting 'storage/private/lan-compose.env' 'ECIPOMS_HTTPS_PORT'
        if ($LanHost -notmatch '^[a-z0-9.-]{1,253}$' -or $HttpsPort -notmatch '^[0-9]{4,5}$') { throw 'The saved LAN address or HTTPS port is invalid.' }
        $env:ECIPOMS_LAN_HOST = $LanHost
        $env:ECIPOMS_HTTPS_PORT = $HttpsPort
        $ApplicationUrl = "https://${LanHost}:$HttpsPort"
        $ComposeArguments = @('compose', '-p', 'ec-ipoms-fresh-063', '--env-file', 'storage/private/lan-compose.env', '-f', 'compose.fresh.yaml')
        if ($HasControls) {
            foreach ($FilePath in @('storage/private/control-app.env', 'storage/private/control-worker.env')) { Assert-UpgradeFile $FilePath }
        }
    }
    $DockerCommand = Get-Command docker -CommandType Application -ErrorAction SilentlyContinue
    if ($null -eq $DockerCommand) { throw 'Open Docker Desktop on the hosting laptop, select Linux containers, then retry.' }
    $UpgradeDocker = $DockerCommand.Source
    function Invoke-UpgradeDocker([string[]]$DockerArguments) {
        $SavedPreference = $ErrorActionPreference
        try {
            $ErrorActionPreference = 'Continue'
            & $UpgradeDocker @DockerArguments
            $Code = $LASTEXITCODE
        }
        finally { $ErrorActionPreference = $SavedPreference }
        if ($Code -ne 0) { throw "Docker operation failed during $UpgradePhase. Preserve the database and review the preceding error." }
    }
    function Invoke-UpgradeCompose([string[]]$CommandArguments) { Invoke-UpgradeDocker ($ComposeArguments + $CommandArguments) }
    $BootstrapArguments = @('compose', '-p', 'ec-ipoms-fresh-063', '-f', 'deploy/fresh/bootstrap.yaml')
    function Invoke-UpgradeHelper([string[]]$HelperArguments) {
        Invoke-UpgradeDocker ($BootstrapArguments + @('run', '--rm', '--no-deps', '-T', 'setup', 'php', 'deploy/upgrade/host-files.php') + $HelperArguments)
    }
    function Invoke-UpgradeConsole([string]$Command) { Invoke-UpgradeCompose @('run', '--rm', '--no-deps', '-T', 'app', 'php', 'bin/console.php', $Command, '--config=/run/ecipoms/app.env') }
    function Assert-UpgradeIdle { Invoke-UpgradeCompose @('run', '--rm', '--no-deps', '-T', 'app', 'php', 'deploy/upgrade/host-files.php', 'check-database', '/run/ecipoms/app.env') }
    # Removed services are absent from the current Compose model. Select only
    # their existing containers in this saved project; never create replacements.
    function Get-UpgradeRetiredIds([string]$Service, [switch]$RunningOnly) {
        $Arguments = @('ps')
        if (-not $RunningOnly) { $Arguments += '-a' }
        $Arguments += @('--filter', 'label=com.docker.compose.project=ec-ipoms-fresh-063', '--filter', "label=com.docker.compose.service=$Service", '--format', '{{.ID}}')
        return @(Invoke-UpgradeDocker $Arguments | Where-Object { $_.Trim() -ne '' })
    }
    function Stop-UpgradeRetiredWriters {
        foreach ($Service in @('control-runner', 'control-web', 'sms-worker')) {
            foreach ($ContainerId in @(Get-UpgradeRetiredIds $Service)) {
                if ($ContainerId -notmatch '^[a-f0-9]+$') { throw 'An invalid retired writer container identity was returned.' }
                $Labels = ((@(Invoke-UpgradeDocker @('inspect', '--format', '{{json .Config.Labels}}', $ContainerId)) -join "`n") | ConvertFrom-Json)
                if ($Labels.'com.docker.compose.project' -ne 'ec-ipoms-fresh-063' -or $Labels.'com.docker.compose.service' -ne $Service) { throw 'A retired writer container does not match this installation.' }
                Invoke-UpgradeDocker @('update', '--restart=no', $ContainerId) | Out-Null
                Invoke-UpgradeDocker @('stop', '--timeout', '60', $ContainerId) | Out-Null
            }
        }
    }
    function Assert-UpgradeWritersStopped {
        $Running = @(Invoke-UpgradeCompose @('ps', '--status', 'running', '--services'))
        foreach ($Service in $Running) { if ($Service.Trim() -in @('app', 'mail-worker', 'sms-worker', 'control-web', 'control-runner')) { throw 'A writer is still running. No database backup or migration may start.' } }
        foreach ($Service in @('control-runner', 'control-web', 'sms-worker')) { if (@(Get-UpgradeRetiredIds $Service -RunningOnly).Count -ne 0) { throw 'A retired writer is still running.' } }
    }
    function Stop-UpgradeWriters {
        # Retire the privileged runner before app so it cannot restart it during backup.
        Stop-UpgradeRetiredWriters
        Invoke-UpgradeCompose @('stop', '--timeout', '60', 'app', 'mail-worker')
        Assert-UpgradeWritersStopped
    }
    $EngineType = (@(Invoke-UpgradeDocker @('info', '--format', '{{.OSType}}')) -join '').Trim()
    if ($EngineType -ne 'linux') { throw 'Use the existing Docker engine with Linux containers.' }
    Invoke-UpgradeDocker @('compose', 'version') | Out-Null
    Invoke-UpgradeDocker @('volume', 'inspect', 'ec-ipoms-fresh-063_ec_ipoms_mysql') | Out-Null
    if ($Profile -eq 'remote') { Invoke-UpgradeDocker @('volume', 'inspect', 'ec-ipoms-fresh-063_ec_ipoms_remote_tailscale') | Out-Null }
    Invoke-UpgradeCompose @('config', '--quiet')
    $DatabaseId = (@(Invoke-UpgradeCompose @('ps', '-aq', 'db')) -join "`n").Trim()
    if ($DatabaseId -notmatch '^[a-f0-9]+$') { throw 'An unambiguous existing db container is required. Start the saved installation before upgrading.' }
    # These templates contain no quoted field names, avoiding legacy native-argument escaping.
    $DatabaseRunning = (@(Invoke-UpgradeDocker @('inspect', '--format', '{{.State.Running}}', $DatabaseId)) -join '').Trim()
    $DatabaseLabels = ((@(Invoke-UpgradeDocker @('inspect', '--format', '{{json .Config.Labels}}', $DatabaseId)) -join "`n") | ConvertFrom-Json)
    $DatabaseMounts = @((@(Invoke-UpgradeDocker @('inspect', '--format', '{{json .Mounts}}', $DatabaseId)) -join "`n") | ConvertFrom-Json)
    $DataMount = @($DatabaseMounts | Where-Object { $_.Destination -eq '/var/lib/mysql' -and $_.Name -eq 'ec-ipoms-fresh-063_ec_ipoms_mysql' })
    if ($DatabaseRunning -ne 'true' -or $DatabaseLabels.'com.docker.compose.project' -ne 'ec-ipoms-fresh-063' -or $DataMount.Count -ne 1) { throw 'The running database container does not use the expected preserved project and volume.' }
    if ($Profile -eq 'remote') {
        $TunnelId = (@(Invoke-UpgradeCompose @('ps', '-aq', 'remote-tunnel')) -join "`n").Trim()
        if ($TunnelId -notmatch '^[a-f0-9]+$') { throw 'The saved remote-tunnel container is missing or ambiguous. Start the existing remote installation before upgrading.' }
        $TunnelRunning = (@(Invoke-UpgradeDocker @('inspect', '--format', '{{.State.Running}}', $TunnelId)) -join '').Trim()
        $TunnelLabels = ((@(Invoke-UpgradeDocker @('inspect', '--format', '{{json .Config.Labels}}', $TunnelId)) -join "`n") | ConvertFrom-Json)
        $TunnelMounts = @((@(Invoke-UpgradeDocker @('inspect', '--format', '{{json .Mounts}}', $TunnelId)) -join "`n") | ConvertFrom-Json)
        $TunnelData = @($TunnelMounts | Where-Object { $_.Destination -eq '/var/lib/tailscale' -and $_.Name -eq 'ec-ipoms-fresh-063_ec_ipoms_remote_tailscale' })
        if ($TunnelRunning -ne 'true' -or $TunnelLabels.'com.docker.compose.project' -ne 'ec-ipoms-fresh-063' -or $TunnelData.Count -ne 1) { throw 'The saved remote tunnel is stopped or uses another state volume. Start the existing remote installation and check its saved identity before upgrading.' }
    }
    New-Item -ItemType Directory -Path 'storage/private/upgrade.lock' -ErrorAction Stop | Out-Null
    $LockAcquired = $true
    $ControlValue = '0'; if ($HasControls) { $ControlValue = '1' }
    $UpgradePhase = 'building new images before downtime'
    Write-Output "Preparing v$ReleaseVersion for the saved $Profile profile. Current services remain running during the build."
    Invoke-UpgradeDocker ($BootstrapArguments + @('build', 'setup'))
    Invoke-UpgradeHelper @('check-files', $Profile, $ControlValue)
    $BuildServices = @('build', 'app', 'mail-worker')
    Invoke-UpgradeCompose $BuildServices
    $UpgradePhase = 'read-only checks'
    Invoke-UpgradeConsole 'upgrade-check'
    Assert-UpgradeIdle
    if ($Check) {
        Write-Output 'Read-only checks passed. Services, accounts, profiles and database contents were not changed.'
        $UpgradeComplete = $true
        return
    }
    $UpgradeRun = (Get-Date).ToUniversalTime().ToString('yyyyMMddTHHmmssZ') + '-' + [Guid]::NewGuid().ToString('N').Substring(0,8)
    $BackupDirectory = "storage/private/upgrade-backups/$UpgradeRun"
    $ContainerDump = "/tmp/ecipoms-upgrade-$UpgradeRun.sql"
    $ContainerScript = "/tmp/ecipoms-upgrade-$UpgradeRun.sh"
    $UpgradePhase = 'stopping writers for a coherent backup'
    $WritersQuieted = $true
    Stop-UpgradeWriters
    Assert-UpgradeIdle
    $UpgradePhase = 'copying preserved private configuration'
    Invoke-UpgradeHelper @('snapshot', $UpgradeRun, $Profile, $ControlValue)
    $UpgradePhase = 'creating and verifying database backup'
    Invoke-UpgradeCompose @('cp', 'deploy/upgrade/dump-database.sh', "db:$ContainerScript")
    Invoke-UpgradeCompose @('exec', '-T', 'db', 'sh', $ContainerScript, $ContainerDump)
    # Binary-safe file copy. Never use >, Out-File or text pipelines for SQL dumps.
    Invoke-UpgradeCompose @('cp', "db:$ContainerDump", "$BackupDirectory/database.sql")
    Invoke-UpgradeCompose @('cp', "db:${ContainerDump}.sha256", "$BackupDirectory/database.sha256")
    Invoke-UpgradeHelper @('verify-backup', $UpgradeRun)
    Invoke-UpgradeCompose @('exec', '-T', 'db', 'rm', '-f', $ContainerScript, $ContainerDump, "${ContainerDump}.sha256")
    Assert-UpgradeWritersStopped
    Invoke-UpgradeConsole 'upgrade-check'
    $UpgradePhase = 'applying additive migrations through 014'
    Invoke-UpgradeConsole 'migrate'
    $UpgradePhase = 'preparing supplied menu, draft stock definitions and customer summaries'
    Invoke-UpgradeConsole 'prepare-cafe'
    $UpgradePhase = 'verifying the audit chain'
    Invoke-UpgradeConsole 'audit-check'
    $UpgradePhase = 'restarting updated services in the saved profile'
    $StartServices = @('up', '-d', '--no-build', '--no-deps', '--force-recreate', '--wait', '--wait-timeout', '180', 'app', 'mail-worker')
    Invoke-UpgradeCompose $StartServices
    # Reload proxy routing without touching database or tunnel volumes.
    Invoke-UpgradeCompose @('up', '-d', '--no-build', '--no-deps', '--force-recreate', '--wait', '--wait-timeout', '180', 'proxy')
    Invoke-UpgradeHelper @('complete', $UpgradeRun)
    $UpgradeComplete = $true
    Invoke-UpgradeCompose @('ps')
    Write-Output "Updated v$ReleaseVersion at the existing address: $ApplicationUrl"
    Write-Output "Private database and configuration backup: $BackupDirectory"
    Write-Output 'Keep that backup private and copy it to protected off-device storage. Complete a restore drill separately.'
    Write-Output 'The saved Gmail settings and tunnel identity were retained. This upgrade does not test email delivery or remote-device access.'
    Write-Output 'POS Controls has been removed. Start Docker and the saved installation on the hosting laptop before using tablets or phones.'
}
catch {
    if ($WritersQuieted -and -not $UpgradeComplete) {
        $FailureCleanupAttempted = $true
        try { Stop-UpgradeWriters; Write-Warning 'Application, mail, SMS and control writers are stopped. The database and tunnel were retained.' }
        catch { Write-Warning 'Writer shutdown could not be confirmed. Keep users out and inspect Docker before any restart.' }
        Write-Warning "Upgrade stopped during: $UpgradePhase"
        if ($BackupDirectory -ne '') { Write-Warning "Retained private backup directory: $BackupDirectory" }
        Write-Warning 'Resolve the reported cause, then rerun: .\upgrade-system.ps1'
        Write-Warning 'Do not run setup-fresh, seed commands, or remove volumes. See the current release update guide for phase-specific recovery.'
    }
    throw
}
finally {
    # A user interruption can bypass catch; still attempt to close a partial restart.
    if ($WritersQuieted -and -not $UpgradeComplete -and -not $FailureCleanupAttempted) {
        try { Stop-UpgradeWriters; Write-Warning 'Upgrade interrupted; application writers are stopped. Preserve the backup and rerun after review.' }
        catch { Write-Warning 'Interrupted upgrade could not confirm writer shutdown. Inspect Docker before restarting services.' }
    }
    if ($LockAcquired) { Remove-Item -LiteralPath 'storage/private/upgrade.lock' -ErrorAction SilentlyContinue }
    [Environment]::SetEnvironmentVariable('ECIPOMS_LAN_HOST', $OldLanHost, 'Process')
    [Environment]::SetEnvironmentVariable('ECIPOMS_HTTPS_PORT', $OldHttpsPort, 'Process')
    [Environment]::SetEnvironmentVariable('ECIPOMS_REMOTE_HOST', $OldRemoteHost, 'Process')
    Pop-Location
}
