param([switch]$Build, [switch]$Status)
$ErrorActionPreference = 'Stop'
if ($Build -and $Status) { throw 'Choose either -Build or -Status, not both.' }
Set-Location -LiteralPath $PSScriptRoot
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) { throw 'Install Docker Desktop or Docker Engine first.' }
docker info *> $null
if ($LASTEXITCODE -ne 0) { throw 'Start Docker Desktop / Engine on this running server, then retry.' }
foreach ($Path in @('storage/private/lan-compose.env','storage/private/lan-app.env')) {
    if (-not (Test-Path -LiteralPath $Path)) { throw 'Complete the upgrade and configure-lan first. See docs/DEFENSE_START.md.' }
}
$ProjectLine = Get-Content -LiteralPath 'storage/private/lan-compose.env' | Where-Object { $_ -match '^COMPOSE_PROJECT_NAME=' }
if (@($ProjectLine).Count -ne 1) { throw 'Review the existing Compose project identity.' }
$EcipomsProject = $ProjectLine.Substring('COMPOSE_PROJECT_NAME='.Length)
if ($EcipomsProject -notmatch '^[a-z0-9][a-z0-9_-]{0,62}$') { throw 'Invalid Compose project identity.' }
docker volume inspect "${EcipomsProject}_ec_ipoms_mysql" *> $null
if ($LASTEXITCODE -ne 0) { throw 'Existing MySQL volume not found. Stopped to avoid opening an empty replacement database.' }
$EcipomsComposeArgs = @('-p',$EcipomsProject,'--env-file','storage/private/lan-compose.env','-f','compose.lan.yaml')
if (-not $Status) {
    if ($Build) { docker compose @EcipomsComposeArgs up -d --build }
    else { docker compose @EcipomsComposeArgs up -d --no-build }
    if ($LASTEXITCODE -ne 0) { throw 'Stack startup failed. Keep the current volume and review the error.' }
}
docker compose @EcipomsComposeArgs ps
if ($LASTEXITCODE -ne 0) { throw 'Could not inspect the running stack.' }
$OriginLine = Get-Content -LiteralPath 'storage/private/lan-app.env' | Where-Object { $_ -match '^APP_ORIGIN=' }
$EcipomsUrl = $OriginLine -replace '^APP_ORIGIN=', ''
Write-Output "Open the configured address on the same network: $EcipomsUrl"
Write-Output 'Trust the local HTTPS certificate, enroll this tablet browser, then use an individual employee PIN.'
Write-Output 'This starts containers on a running host; it does not power on the computer or prove device reachability.'
