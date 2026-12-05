#!/bin/sh
set -eu
cd "$(dirname "$0")"
printf '%s\n' 'EC-IPOMS local DEVELOPMENT setup. Not a production deployment.'
# Do not generate replacement keys against an existing named database volume.
if [ ! -f .env ] && docker volume inspect ec-ipoms-development_ec_ipoms_mysql >/dev/null 2>&1; then
    printf '%s\n' 'Existing EC-IPOMS database volume detected but .env is missing. Restore the matching .env and storage/private files before continuing. Do not regenerate keys or delete the database to bypass this guard.' >&2
    exit 1
fi
docker compose build app
docker compose run --rm app composer install --no-interaction --prefer-dist
if [ ! -f .env ]; then docker compose run --rm app php bin/console.php keys; fi
docker compose run --rm app php bin/console.php migrate
docker compose up -d app
printf '%s\n' 'Open http://localhost:8088. Follow START_HERE.md. Demo seed is a separate, explicit operation.'
