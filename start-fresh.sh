#!/bin/sh
# The fresh bundle has its own project, volume and reviewed proxy subnet.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
if [ -e storage/private/remote.prepared.json ] || [ -L storage/private/remote.prepared.json ]; then
  printf '%s\n' 'This installation has a shared remote address. Use sh start-remote.sh (or --status) to retain its origin and tunnel identity.' >&2
  exit 1
fi
case "${1:-}" in ''|--build|--status) ;; *) printf '%s\n' 'Usage: sh start-fresh.sh [--build|--status]' >&2; exit 2 ;; esac
if [ "$#" -gt 1 ]; then printf '%s\n' 'Only one option is accepted.' >&2; exit 2; fi
ecipoms_mode=${1:-}
if [ -L storage ] || [ -L storage/private ]; then printf '%s\n' 'Linked private storage is not accepted by this fresh-bundle launcher.' >&2; exit 1; fi
if ! command -v docker >/dev/null 2>&1 || ! docker info >/dev/null 2>&1; then
  printf '%s\n' 'Start Docker Desktop / Docker Engine on this laptop, then retry.' >&2; exit 1
fi
for ecipoms_file in storage/private/fresh-install.started storage/private/lan-app.env storage/private/lan-compose.env storage/private/worker.env; do
  if [ ! -f "$ecipoms_file" ] || [ -L "$ecipoms_file" ]; then printf '%s\n' 'Fresh configuration is missing or linked. Preserve existing files and review FRESH_START.md.' >&2; exit 1; fi
done
if [ "$(cat storage/private/fresh-install.started)" != 'ec-ipoms-fresh-063' ] ||
   [ "$(sed -n 's/^COMPOSE_PROJECT_NAME=//p' storage/private/lan-compose.env)" != 'ec-ipoms-fresh-063' ] ||
   [ "$(sed -n 's/^TRUSTED_PROXY_IPS=//p' storage/private/lan-app.env)" != '172.30.91.2' ]; then
  printf '%s\n' 'The saved project/proxy does not match this fresh bundle. No services were started.' >&2; exit 1
fi
if ! docker volume inspect ec-ipoms-fresh-063_ec_ipoms_mysql >/dev/null 2>&1; then
  printf '%s\n' 'The existing fresh-demo database volume is missing. Stopped to avoid creating an empty replacement.' >&2; exit 1
fi
set -- -p ec-ipoms-fresh-063 --env-file storage/private/lan-compose.env -f compose.fresh.yaml
ecipoms_host=$(sed -n 's/^ECIPOMS_LAN_HOST=//p' storage/private/lan-compose.env)
ecipoms_port=$(sed -n 's/^ECIPOMS_HTTPS_PORT=//p' storage/private/lan-compose.env)
ecipoms_compose() { ECIPOMS_LAN_HOST="$ecipoms_host" ECIPOMS_HTTPS_PORT="$ecipoms_port" docker compose "$@"; }
if [ "$ecipoms_mode" = '--build' ]; then
  ecipoms_compose "$@" up -d --build --wait --wait-timeout 180
elif [ "$ecipoms_mode" != '--status' ]; then
  ecipoms_compose "$@" up -d --no-build --wait --wait-timeout 180
fi
ecipoms_compose "$@" ps
ecipoms_url=$(sed -n 's/^APP_ORIGIN=//p' storage/private/lan-app.env)
printf 'Open on the laptop and phone: %s\n' "$ecipoms_url"
printf '%s\n' 'Use the same network and install the exported public CA certificate on each device.'
