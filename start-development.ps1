$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
function Invoke-Docker { & docker @args; if ($LASTEXITCODE -ne 0) { throw 'Docker command failed. Read the error above before continuing.' } }
Write-Host 'EC-IPOMS local DEVELOPMENT setup. This is not a production deployment.'
if (-not (Test-Path '.env')) {
    & docker volume inspect ec-ipoms-development_ec_ipoms_mysql *> $null
    if ($LASTEXITCODE -eq 0) { throw 'Existing database volume but missing .env. Restore the matching .env and storage/private files. Do not regenerate keys or delete data.' }
}
Invoke-Docker compose build app
Invoke-Docker compose run --rm app composer install --no-interaction --prefer-dist
if (-not (Test-Path '.env')) { Invoke-Docker compose run --rm app php bin/console.php keys }
Invoke-Docker compose run --rm app php bin/console.php migrate
Write-Host 'To create synthetic demo accounts once: docker compose run --rm app php bin/console.php seed-demo'
Invoke-Docker compose up -d app
Write-Host 'Open http://localhost:8088. Follow START_HERE.md for employee password/PIN access or the protected owner setup.'
