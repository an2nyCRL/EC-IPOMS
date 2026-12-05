#!/bin/sh
# Run locally, or through an already-authorized SSH session on the running host.
set -eu
ecipoms_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
cd "$ecipoms_dir"
if [ "$#" -gt 1 ]; then printf '%s\n' 'Usage: ./start-lan.sh [--build|--status]' >&2; exit 2; fi
case "${1:-}" in ''|--build|--status) ;; *) printf '%s\n' 'Usage: ./start-lan.sh [--build|--status]'; exit 2 ;; esac
ecipoms_mode=${1:-}
if ! command -v docker >/dev/null 2>&1; then printf '%s\n' 'Install Docker Desktop / Docker Engine on this server first.' >&2; exit 1; fi
if ! docker info >/dev/null 2>&1; then printf '%s\n' 'Start Docker Desktop or Docker Engine on this already-running server, then retry.' >&2; exit 1; fi
if [ ! -f storage/private/lan-compose.env ] || [ ! -f storage/private/lan-app.env ]; then
  printf '%s\n' 'Complete the data-preserving upgrade and configure-lan first. See docs/DEFENSE_START.md.' >&2; exit 1
fi
ecipoms_project=$(sed -n 's/^COMPOSE_PROJECT_NAME=//p' storage/private/lan-compose.env)
case "$ecipoms_project" in ''|*[!a-z0-9_-]*) printf '%s\n' 'Review the existing Compose project identity in the private LAN profile.' >&2; exit 1 ;; esac
case "$ecipoms_project" in [a-z0-9]*) ;; *) printf '%s\n' 'The Compose project name must begin with a lowercase letter or number.' >&2; exit 1 ;; esac
if [ "${#ecipoms_project}" -gt 63 ]; then printf '%s\n' 'The Compose project name must be at most 63 characters.' >&2; exit 1; fi
if ! docker volume inspect "${ecipoms_project}_ec_ipoms_mysql" >/dev/null 2>&1; then
  printf '%s\n' 'The existing MySQL volume for this project was not found. Stopped to avoid opening an empty replacement database. Review docs/UPGRADE_0.5.1.md.' >&2; exit 1
fi
set -- -p "$ecipoms_project" --env-file storage/private/lan-compose.env -f compose.lan.yaml
if [ "$ecipoms_mode" != '--status' ]; then
  if [ "$ecipoms_mode" = '--build' ]; then
    docker compose "$@" up -d --build
  else
    docker compose "$@" up -d --no-build
  fi
fi
docker compose "$@" ps
ecipoms_url=$(sed -n 's/^APP_ORIGIN=//p' storage/private/lan-app.env)
printf 'Open the configured address on the same network: %s\n' "$ecipoms_url"
printf '%s\n' 'Trust the local HTTPS certificate, enroll the tablet browser, then use an individual employee PIN.' 'This script starts the stack; it does not turn on a powered-off computer or prove device reachability.'
